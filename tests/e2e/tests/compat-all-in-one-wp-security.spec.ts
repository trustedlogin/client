/**
 * E2E compatibility: All In One WP Security (https://wordpress.org/plugins/all-in-one-wp-security-and-firewall/)
 * with its "Rename login page" feature on.
 *
 * The plugin answers /wp-login.php with a 404 from its wp_loaded handler and fires `aios_before_set_404` first.
 * The SDK sends a logged-in admin from the Grant Access URL to the renamed login page once, but only when the
 * request's `origin` is the vendor's website (client.php sets vendor/website to VENDOR_STATE.vendor_url).
 * Logged-out visitors and other origins keep the 404.
 */

import { execSync } from 'child_process';
import { test, expect, BrowserContext, Page } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';
import { wpCli, E2E_DIR, fillWpLogin, resetClientState } from './_helpers';

type VendorState = {
    form_page_url: string;
    namespace:     string;
    client_url:    string;
    vendor_url:    string;
};
const VENDOR_STATE: VendorState = JSON.parse(
    fs.readFileSync( path.join( __dirname, '..', 'fixtures', '.cache-vendor-state.json' ), 'utf-8' )
);

const AIOS_PLUGIN = 'all-in-one-wp-security-and-firewall';
const LOGIN_SLUG  = 'aios-login';

function wpCommand( args: string ): string {
    return execSync(
        `docker compose run --rm -T wp-cli-client wp ${ args }`,
        { cwd: E2E_DIR, encoding: 'utf8', timeout: 60_000, stdio: [ 'ignore', 'pipe', 'pipe' ] },
    ).toString().trim();
}

function setRenamedLogin( enabled: boolean ) {
    wpCli(
        'wp-cli-client',
        `$c = get_option( "aio_wp_security_configs" );`
        + `if ( ! is_array( $c ) ) { $c = array(); }`
        + `$c["aiowps_enable_rename_login_page"] = ${ enabled ? '"1"' : '""' };`
        + `$c["aiowps_login_page_slug"] = ${ JSON.stringify( LOGIN_SLUG ) };`
        + `update_option( "aio_wp_security_configs", $c );`
        + `echo "ok";`,
        'aios rename login',
    );
}

function grantPath( origin: string, extra: Record<string, string> = {} ): string {
    const params = new URLSearchParams( {
        action: 'trustedlogin',
        ns:     VENDOR_STATE.namespace,
        origin,
        ...extra,
    } );
    return `/wp-login.php?${ params.toString() }`;
}

async function loginClientAdmin( ctx: BrowserContext ) {
    const p = await ctx.newPage();
    await p.goto( `${ VENDOR_STATE.client_url }/${ LOGIN_SLUG }/`, { waitUntil: 'domcontentloaded' } );
    if ( ! /\/wp-admin\//.test( p.url() ) ) {
        await fillWpLogin( p );
        await Promise.all( [
            p.waitForURL( /\/wp-admin\//, { timeout: 15_000 } ),
            p.locator( '#wp-submit' ).click(),
        ] );
    }
    await p.close();
}

test.describe.configure( { mode: 'serial' } );

test.beforeAll( () => {
    resetClientState();

    const installed = wpCommand( `plugin is-installed ${ AIOS_PLUGIN } && echo yes || echo no` );
    if ( installed !== 'yes' ) {
        throw new Error( `${ AIOS_PLUGIN } is not installed; run fixtures/bootstrap-client.sh.` );
    }

    wpCommand( `plugin activate ${ AIOS_PLUGIN }` );
    setRenamedLogin( true );

    const probe = execSync(
        `curl -s -o /dev/null -w "%{http_code}" ${ VENDOR_STATE.client_url }/wp-login.php`,
        { encoding: 'utf8', timeout: 10_000 },
    ).toString().trim();
    if ( probe !== '404' ) {
        throw new Error( `All In One WP Security is not hiding the login page (expected 404 on /wp-login.php, got ${ probe }).` );
    }
} );

test.afterAll( () => {
    setRenamedLogin( false );
    wpCommand( `plugin deactivate ${ AIOS_PLUGIN }` );
} );

test( 'logged-out visitor on the grant URL gets a 404 and never sees the renamed login page', async ( { browser } ) => {
    const ctx  = await browser.newContext();
    const resp = await ctx.request.get( VENDOR_STATE.client_url + grantPath( VENDOR_STATE.vendor_url ), { maxRedirects: 0 } );
    expect( resp.status() ).toBe( 404 );
    expect( resp.headers()[ 'location' ] ?? '' ).toBe( '' );
    expect( await resp.text() ).not.toContain( LOGIN_SLUG );
    await ctx.close();
} );

test( 'logged-in admin from the vendor website is redirected once to the renamed login page', async ( { browser } ) => {
    const ctx = await browser.newContext();
    await loginClientAdmin( ctx );

    const first = await ctx.request.get(
        VENDOR_STATE.client_url + grantPath( VENDOR_STATE.vendor_url, { debug: '1' } ),
        { maxRedirects: 0 },
    );
    expect( first.status() ).toBe( 302 );
    expect( first.headers()[ 'cache-control' ] ?? '' ).toContain( 'no-store' );

    const location = new URL( first.headers()[ 'location' ] ?? '' );
    expect( location.origin ).toBe( new URL( VENDOR_STATE.client_url ).origin );
    expect( location.pathname ).toBe( `/${ LOGIN_SLUG }/` );
    expect( location.searchParams.get( 'origin' ) ).toBe( VENDOR_STATE.vendor_url );
    expect( location.searchParams.get( 'debug' ) ).toBe( '1' );
    expect( location.searchParams.get( 'tl_login_redirect' ) ).toBe( '1' );

    const second = await ctx.request.get( location.toString(), { maxRedirects: 0 } );
    expect( second.status(), 'the renamed login page renders without another redirect' ).toBe( 200 );
    expect( await second.text() ).toContain( 'button-trustedlogin-' + VENDOR_STATE.namespace );
    await ctx.close();
} );

test( 'logged-in admin opening the grant URL from another website keeps the 404', async ( { browser } ) => {
    const ctx = await browser.newContext();
    await loginClientAdmin( ctx );

    const resp = await ctx.request.get(
        VENDOR_STATE.client_url + grantPath( 'http://not-the-vendor.example.test' ),
        { maxRedirects: 0 },
    );
    expect( resp.status() ).toBe( 404 );
    expect( resp.headers()[ 'location' ] ?? '' ).toBe( '' );
    await ctx.close();
} );

test( 'vendor Grant Access popup reaches the grant screen and returns an access key', async ( { browser } ) => {
    const ctx = await browser.newContext();
    await loginClientAdmin( ctx );

    const vp = await ctx.newPage();
    await vp.goto( VENDOR_STATE.form_page_url, { waitUntil: 'domcontentloaded' } );
    await vp.locator( '.tl-grant-access' ).waitFor( { state: 'visible', timeout: 15_000 } );
    await vp.locator( '.tl-grant-access .tl-site-url' ).fill( VENDOR_STATE.client_url );
    await vp.locator( '.tl-grant-access .tl-site-url' ).press( 'Tab' );

    let popup: Page | undefined;
    const popupPromise = ctx.waitForEvent( 'page' ).then( p => { popup = p; } );
    await vp.locator( '.tl-grant-access input[type="submit"]' ).click();
    await popupPromise;

    await popup!.waitForLoadState( 'domcontentloaded' ).catch( ( e: Error ) => {
        console.warn( '[compat-aios] popup load did not settle (likely auto-closed):', e.message );
    } );
    expect( popup!.url(), 'popup lands on the renamed login page' ).toContain( `/${ LOGIN_SLUG }/` );
    await popup!
        .locator( '.button-trustedlogin-' + VENDOR_STATE.namespace )
        .first()
        .click()
        .catch( ( e: Error ) => {
            console.warn( '[compat-aios] grant button click skipped (likely auto-granted):', e.message );
        } );

    await vp.waitForFunction( () => {
        const el = document.querySelector( '.tl-site-key' );
        return el && el.textContent && el.textContent.length > 10;
    }, null, { timeout: 30_000 } );
    await vp.close();
    await ctx.close();
} );
