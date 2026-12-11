/**
 * E2E compatibility: wps-hide-login (https://wordpress.org/plugins/wps-hide-login/).
 *
 * wps-hide-login hides `wp-login.php` behind a custom slug (here:
 * `hidden-login`) and returns 404 to direct requests on the old URL.
 *
 * The Client SDK builds every login URL via `wp_login_url()`, which
 * wps-hide-login filters — so the failure-feedback redirect must end up
 * at the custom slug, and the feedback screen must render there.
 *
 * The vendor's Grant Access popup opens the client's
 * `/wp-login.php?action=trustedlogin&...` URL. With wps-hide-login active,
 * the SDK sends a logged-in admin from that URL to the hidden slug once,
 * so the grant screen still shows, but only when the request's `origin` is
 * the vendor's website (client.php sets vendor/website to
 * VENDOR_STATE.vendor_url). Logged-out visitors and other origins keep
 * getting the 404. beforeAll grants once before activating wps-hide-login so the
 * login tests below have a support user to work with; the popup tests
 * at the end grant again with wps-hide-login active.
 */

import { execSync } from 'child_process';
import { test, expect, BrowserContext, Page } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';
import { wpCli, E2E_DIR, fillWpLogin, resetClientState } from './_helpers';

type VendorState = {
    form_id:       string;
    form_page_url: string;
    namespace:     string;
    client_url:    string;
    vendor_url:    string;
};
const VENDOR_STATE: VendorState = JSON.parse(
    fs.readFileSync( path.join( __dirname, '..', 'fixtures', '.cache-vendor-state.json' ), 'utf-8' )
);

const HIDE_LOGIN_SLUG = 'hidden-login';

function wpCommand( container: 'wp-cli-client' | 'wp-cli-vendor', args: string ): string {
    return execSync(
        `docker compose run --rm -T ${ container } wp ${ args }`,
        { cwd: E2E_DIR, encoding: 'utf8', timeout: 30_000, stdio: [ 'ignore', 'pipe', 'pipe' ] },
    ).toString().trim();
}

async function loginClientAdmin( ctx: BrowserContext, loginPath = 'wp-login.php' ) {
    const p = await ctx.newPage();
    await p.goto( `${ VENDOR_STATE.client_url }/${ loginPath }`, { waitUntil: 'domcontentloaded' } );
    if ( ! /\/wp-admin\//.test( p.url() ) ) {
        await fillWpLogin( p );
        await Promise.all( [
            p.waitForURL( /\/wp-admin\//, { timeout: 15_000 } ),
            p.locator( '#wp-submit' ).click(),
        ] );
    }
    await p.close();
}

async function grantAndCaptureSecrets( ctx: BrowserContext, loginPath = 'wp-login.php' ): Promise<{
    endpoint: string; identifier: string;
}> {
    await loginClientAdmin( ctx, loginPath );
    const vp = await ctx.newPage();
    await vp.goto( VENDOR_STATE.form_page_url, { waitUntil: 'domcontentloaded' } );
    await vp.locator( '.tl-grant-access' ).waitFor( { state: 'visible', timeout: 15_000 } );
    await vp.locator( '.tl-grant-access .tl-site-url' ).fill( VENDOR_STATE.client_url );
    await vp.locator( '.tl-grant-access .tl-site-url' ).press( 'Tab' );

    let popup: Page | undefined;
    const popupPromise = ctx.waitForEvent( 'page' ).then( p => { popup = p; } );
    await vp.locator( '.tl-grant-access input[type="submit"]' ).click();
    await popupPromise;

    // Best-effort popup interactions: the popup may auto-grant and
    // close before we touch it. Surface real errors via console
    // warnings so a debug session shows them; the .tl-site-key
    // assertion below is the authoritative pass/fail signal.
    await popup!.waitForLoadState( 'domcontentloaded' ).catch( ( e: Error ) => {
        console.warn( '[compat-wps-hide-login] popup load did not settle (likely auto-closed):', e.message );
    } );
    await popup!
        .locator( '.button-trustedlogin-' + VENDOR_STATE.namespace )
        .first()
        .click()
        .catch( ( e: Error ) => {
            console.warn( '[compat-wps-hide-login] grant button click skipped (likely auto-granted):', e.message );
        } );

    await vp.waitForFunction( () => {
        const el = document.querySelector( '.tl-site-key' );
        return el && el.textContent && el.textContent.length > 10;
    }, null, { timeout: 30_000 } );
    const key = await vp.evaluate( () => document.querySelector( '.tl-site-key' )!.textContent! );
    await vp.close();

    const out = wpCli(
        'wp-cli-vendor',
        `wp_set_current_user( get_user_by( "login", "admin" )->ID );`
        + `$parts = ( new \\TrustedLogin\\Vendor\\AccessKeyLogin() )->handle( array(`
        + `  \\TrustedLogin\\Vendor\\AccessKeyLogin::ACCOUNT_ID_INPUT_NAME => "999",`
        + `  \\TrustedLogin\\Vendor\\AccessKeyLogin::ACCESS_KEY_INPUT_NAME => ${ JSON.stringify( key ) },`
        // Pass $trusted=true. Connector commit ca4e4b7 made the nonce
        // check unconditional unless the caller explicitly attests that
        // CSRF was verified upstream — this is a CLI invocation with no
        // $_REQUEST nonce, so without the flag handle() rejects with
        // no_access_key (now flowing through verifyGrantAccessRequest()).
        + `), true );`
        + `if ( is_wp_error( $parts ) ) { echo "ERR:" . $parts->get_error_code() . ":" . $parts->get_error_message(); exit; }`
        + `$first = reset( $parts );`
        + `echo $first["endpoint"] . "|" . $first["identifier"];`,
        'compat-whl:handle',
    );
    if ( out.startsWith( 'ERR:' ) ) { throw new Error( 'handle() failed: ' + out ); }
    const [ endpoint, identifier ] = out.split( '|' );
    return { endpoint, identifier };
}

test.describe.configure( { mode: 'serial' } );

// Captured once in beforeAll and reused by the login tests below.
let sharedEndpoint = '';
let sharedIdentifier = '';

test.beforeAll( async ( { browser } ) => {
    // Start from a clean client and fake SaaS so the grant below is the
    // only one the vendor can pick up when this spec runs on its own.
    resetClientState();

    // 1. Grant access before activating wps-hide-login, so the login
    //    tests below share one support user no matter how the popup
    //    tests at the end of this file go.
    const ctx = await browser.newContext();
    const secrets = await grantAndCaptureSecrets( ctx );
    await ctx.close();
    sharedEndpoint   = secrets.endpoint;
    sharedIdentifier = secrets.identifier;

    // 2. Activate wps-hide-login + set a known custom slug.
    wpCommand( 'wp-cli-client', 'plugin activate wps-hide-login' );
    wpCli(
        'wp-cli-client',
        `update_option( "whl_page", ${ JSON.stringify( HIDE_LOGIN_SLUG ) } ); echo "ok";`,
        'set whl_page',
    );

    // 3. Sanity check — wps-hide-login is genuinely blocking the old URL.
    //    If this passes but `/wp-login.php` still 200s, the assertions
    //    below would be meaningless. Fail early with a clear message.
    const probe = execSync(
        `curl -s -o /dev/null -w "%{http_code}" ${ VENDOR_STATE.client_url }/wp-login.php`,
        { encoding: 'utf8', timeout: 5_000 },
    ).toString().trim();
    if ( probe !== '404' ) {
        throw new Error( `wps-hide-login not active (expected 404 on /wp-login.php, got ${ probe }).` );
    }
} );

test.afterAll( () => {
    wpCli(
        'wp-cli-client',
        `delete_option( "whl_page" ); echo "ok";`,
        'clear whl_page',
    );
    wpCommand( 'wp-cli-client', 'plugin deactivate wps-hide-login' );
} );

// NOTE: No beforeEach resetClientState here — we need the granted support
// user + endpoint stored on the client site to stay alive across all tests.

// ---------------------------------------------------------------------------

test( 'direct /wp-login.php is 404 under wps-hide-login (sanity)', async ( { browser } ) => {
    const ctx = await browser.newContext();
    const resp = await ctx.request.get( `${ VENDOR_STATE.client_url }/wp-login.php`, {
        maxRedirects: 0,
    } );
    expect( resp.status() ).toBe( 404 );
    await ctx.close();
} );

test( 'successful grant → agent lands in wp-admin with the success notice', async ( { browser } ) => {
    // The login POST goes to the site root (NOT wp-login.php), so
    // wps-hide-login has no bearing on the POST itself. Success
    // redirects to admin_url(), which is also unaffected.
    const agentCtx = await browser.newContext();
    const p = await agentCtx.newPage();
    await p.goto( VENDOR_STATE.form_page_url, { waitUntil: 'domcontentloaded' } );
    await p.evaluate( ( { action, endpoint, identifier } ) => {
        const f = document.createElement( 'form' );
        f.method = 'POST'; f.action = action;
        for ( const [ n, v ] of Object.entries( { action: 'trustedlogin', endpoint, identifier } ) ) {
            const i = document.createElement( 'input' );
            i.name = n; i.value = v; f.appendChild( i );
        }
        document.body.appendChild( f ); f.submit();
    }, { action: VENDOR_STATE.client_url + '/', endpoint: sharedEndpoint, identifier: sharedIdentifier } );

    await p.waitForURL( /\/wp-admin\/.*tl_notice=logged_in/, { timeout: 15_000 } );
    await expect( p.locator( '.notice-success' ) ).toBeVisible();
    await agentCtx.close();
} );

test( 'failed login → standalone page (does not leak through /wp-login.php)', async ( { browser } ) => {
    // Random identifier triggers SecurityChecks::verify() failure, which
    // calls fail_login(security_check_failed, …, null). With a null
    // site_identifier_hash there's no secret_id, no SaaS POST, no
    // attempt id — the SDK intentionally renders the standalone page
    // (HTTP 200) instead of redirecting anywhere. That's the secure
    // default for unauthenticated probes; the wps-hide-login compat
    // claim is that nothing in this path leaks the legacy
    // /wp-login.php URL to the user.
    const unknownIdentifier = wpCli(
        'wp-cli-client', `echo bin2hex( random_bytes( 64 ) );`, 'rand ident',
    );

    const agentCtx = await browser.newContext();
    const resp = await agentCtx.request.post( VENDOR_STATE.client_url + '/', {
        maxRedirects: 0,
        form: { action: 'trustedlogin', endpoint: sharedEndpoint, identifier: unknownIdentifier },
    } );

    expect( resp.status() ).toBe( 200 );
    const body = await resp.text();
    expect( body ).not.toContain( 'wp-login.php' );
    expect( body ).toContain( 'Support login could not complete' );
    await agentCtx.close();
} );

test( 'revoke with tl_return=login → redirect uses wps-hide-login slug, NOT wp-login.php', async ( { browser } ) => {
    // wps-hide-login filters site_url / login_url to swap 'wp-login.php'
    // for the configured slug. The SDK's revoke handler is the ONLY
    // place that uses wp_login_url() (Endpoint.php:592 in the
    // tl_return=login branch — fired when an agent revokes from the
    // popup). fail_login uses $referer instead, so this revoke flow is
    // the only real test of "SDK respects wps-hide-login's filter".
    //
    // Reuse sharedIdentifier from beforeAll (which granted before
    // wps-hide-login was activated) so we don't have to log in via
    // /wp-login.php (now 404) to mint a new user.
    const ctx = await browser.newContext();
    await loginClientAdmin( ctx, HIDE_LOGIN_SLUG );

    // Scrape the revoke URL from the SDK's grant admin page rather
    // than minting a nonce ourselves. wp_create_nonce binds to the
    // current user_id AND wp_get_session_token(); wp-cli has no
    // session token, so a CLI-minted nonce can't match a browser
    // request's. The SDK already renders a working revoke link
    // server-side bound to the logged-in admin's session.
    const adminPage = await ctx.newPage();
    await adminPage.goto( `${ VENDOR_STATE.client_url }/wp-admin/admin.php?page=grant-${ VENDOR_STATE.namespace }-access`, { waitUntil: 'domcontentloaded' } );
    const baseRevokeUrl = await adminPage.locator( '.tl-client-revoke-button' ).first().getAttribute( 'href' );
    await adminPage.close();
    if ( ! baseRevokeUrl ) {
        throw new Error( 'Revoke link not found on grant admin page — sharedIdentifier may already be revoked.' );
    }

    // is_login_screen() is the SDK's gate for adding tl_return=login
    // (Form.php:289), which only fires in the popup flow. Append it
    // here so we exercise the wp_login_url() branch (Endpoint.php:570).
    const revokeUrl = baseRevokeUrl + '&tl_return=login';
    const resp = await ctx.request.get( revokeUrl, { maxRedirects: 0 } );

    expect( resp.status(), 'revoke handler should 302 to wp_login_url() with revoked=1' ).toBe( 302 );
    const location = resp.headers()[ 'location' ] ?? '';
    expect( location, 'redirect must NOT leak the legacy /wp-login.php path' ).not.toContain( 'wp-login.php' );
    expect( location, 'redirect must hit the wps-hide-login slug' ).toContain( HIDE_LOGIN_SLUG );
    expect( location, 'revoke marker for the popup postMessage handler' ).toContain( 'revoked=1' );

    await ctx.close();
} );

// ---------------------------------------------------------------------------
// Grant Access popup URL (/wp-login.php?action=trustedlogin…) under
// wps-hide-login. The SDK sends a logged-in admin from the blocked URL to
// the hidden slug once, keeping the request's host and only the params the
// grant screen reads. The default origin is VENDOR_STATE.vendor_url, which
// client.php also uses as vendor/website, so the SDK's origin check passes.

function grantPath( extra: Record<string, string> = {} ): string {
    const params = new URLSearchParams( {
        action: 'trustedlogin',
        ns:     VENDOR_STATE.namespace,
        origin: VENDOR_STATE.vendor_url,
        ...extra,
    } );
    return `/wp-login.php?${ params.toString() }`;
}

test( 'logged-out visitor on the grant URL still gets a 404 and never sees the hidden slug', async ( { browser } ) => {
    const ctx = await browser.newContext();
    const resp = await ctx.request.get( VENDOR_STATE.client_url + grantPath(), { maxRedirects: 0 } );
    expect( resp.status() ).toBe( 404 );
    expect( resp.headers()[ 'location' ] ?? '' ).toBe( '' );
    expect( await resp.text() ).not.toContain( HIDE_LOGIN_SLUG );
    await ctx.close();
} );

test( 'logged-in admin on the grant URL is redirected once to the hidden slug', async ( { browser } ) => {
    const ctx = await browser.newContext();
    await loginClientAdmin( ctx, HIDE_LOGIN_SLUG );

    const first = await ctx.request.get(
        VENDOR_STATE.client_url + grantPath( { redirect_to: 'https://evil.example/', ref: 'abc 123' } ),
        { maxRedirects: 0 },
    );
    expect( first.status() ).toBe( 302 );
    expect( first.headers()[ 'cache-control' ] ?? '' ).toContain( 'no-store' );

    const location = new URL( first.headers()[ 'location' ] ?? '' );
    expect( location.origin, 'keeps the host the request came in on' ).toBe( new URL( VENDOR_STATE.client_url ).origin );
    expect( location.pathname ).toBe( `/${ HIDE_LOGIN_SLUG }/` );
    expect( location.searchParams.get( 'action' ) ).toBe( 'trustedlogin' );
    expect( location.searchParams.get( 'ns' ) ).toBe( VENDOR_STATE.namespace );
    expect( location.searchParams.get( 'origin' ) ).toBe( VENDOR_STATE.vendor_url );
    expect( location.searchParams.get( 'ref' ) ).toBe( 'abc 123' );
    expect( location.searchParams.has( 'redirect_to' ) ).toBe( false );

    const second = await ctx.request.get( location.toString(), { maxRedirects: 0 } );
    expect( second.status(), 'the hidden slug renders without another redirect' ).toBe( 200 );
    expect( await second.text() ).toContain( 'button-trustedlogin-' + VENDOR_STATE.namespace );

    const page = await ctx.newPage();
    await page.goto( VENDOR_STATE.client_url + grantPath(), { waitUntil: 'domcontentloaded' } );
    expect( page.url() ).toContain( `/${ HIDE_LOGIN_SLUG }/` );
    await expect( page.locator( '.button-trustedlogin-' + VENDOR_STATE.namespace ).first() ).toBeVisible();
    await ctx.close();
} );

test( 'logged-in admin opening the grant URL from another website keeps the 404', async ( { browser } ) => {
    const ctx = await browser.newContext();
    await loginClientAdmin( ctx, HIDE_LOGIN_SLUG );

    for ( const origin of [ 'http://not-the-vendor.example.test', 'http://localhost.not-the-vendor.example.test:8001', 'http://localhost:8009' ] ) {
        const resp = await ctx.request.get(
            VENDOR_STATE.client_url + grantPath( { origin } ),
            { maxRedirects: 0 },
        );
        expect( resp.status(), origin ).toBe( 404 );
        expect( resp.headers()[ 'location' ] ?? '', origin ).toBe( '' );
    }

    const noOrigin = new URLSearchParams( { action: 'trustedlogin', ns: VENDOR_STATE.namespace } );
    const resp     = await ctx.request.get( `${ VENDOR_STATE.client_url }/wp-login.php?${ noOrigin.toString() }`, { maxRedirects: 0 } );
    expect( resp.status(), 'no origin' ).toBe( 404 );
    await ctx.close();
} );

test( 'vendor Grant Access popup reaches the grant screen and returns an access key', async ( { browser } ) => {
    const ctx = await browser.newContext();
    const secrets = await grantAndCaptureSecrets( ctx, HIDE_LOGIN_SLUG );
    expect( secrets.endpoint.length ).toBeGreaterThan( 10 );
    expect( secrets.identifier.length ).toBeGreaterThan( 10 );
    await ctx.close();
} );

test( 'revoke return through the grant URL redirects once and renders on the hidden slug', async ( { browser } ) => {
    const ctx = await browser.newContext();
    await loginClientAdmin( ctx, HIDE_LOGIN_SLUG );

    const first = await ctx.request.get(
        VENDOR_STATE.client_url + grantPath( { revoked: '1' } ),
        { maxRedirects: 0 },
    );
    expect( first.status() ).toBe( 302 );
    const location = new URL( first.headers()[ 'location' ] ?? '' );
    expect( location.pathname ).toBe( `/${ HIDE_LOGIN_SLUG }/` );
    expect( location.searchParams.get( 'revoked' ) ).toBe( '1' );

    const second = await ctx.request.get( location.toString(), { maxRedirects: 0 } );
    expect( second.status() ).toBe( 200 );

    // The SDK's own revoke handler already lands on the hidden slug; that page must not redirect again.
    const adminPage = await ctx.newPage();
    await adminPage.goto( `${ VENDOR_STATE.client_url }/wp-admin/admin.php?page=grant-${ VENDOR_STATE.namespace }-access`, { waitUntil: 'domcontentloaded' } );
    const baseRevokeUrl = await adminPage.locator( '.tl-client-revoke-button' ).first().getAttribute( 'href' );
    await adminPage.close();
    expect( baseRevokeUrl, 'the popup grant above leaves a support user to revoke' ).toBeTruthy();

    const revoke = await ctx.request.get( baseRevokeUrl + '&tl_return=login', { maxRedirects: 0 } );
    expect( revoke.status() ).toBe( 302 );
    const revokeLocation = revoke.headers()[ 'location' ] ?? '';
    expect( revokeLocation ).toContain( `/${ HIDE_LOGIN_SLUG }/` );
    expect( revokeLocation ).toContain( 'revoked=1' );

    const landed = await ctx.request.get( revokeLocation, { maxRedirects: 0 } );
    expect( landed.status(), 'no redirect loop after revoke' ).toBe( 200 );
    await ctx.close();
} );

test( 'plain site: the grant URL renders on wp-login.php with no redirect', async ( { browser } ) => {
    wpCommand( 'wp-cli-client', 'plugin deactivate wps-hide-login' );
    try {
        const ctx = await browser.newContext();
        await loginClientAdmin( ctx );
        const resp = await ctx.request.get( VENDOR_STATE.client_url + grantPath(), { maxRedirects: 0 } );
        expect( resp.status() ).toBe( 200 );
        expect( resp.headers()[ 'location' ] ?? '' ).toBe( '' );
        expect( await resp.text() ).toContain( 'button-trustedlogin-' + VENDOR_STATE.namespace );
        await ctx.close();
    } finally {
        wpCommand( 'wp-cli-client', 'plugin activate wps-hide-login' );
    }
} );
