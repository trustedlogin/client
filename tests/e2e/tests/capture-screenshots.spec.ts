/**
 * Screenshot capture for login-feedback documentation.
 *
 * Saves the images that docs/Client/login-feedback-flow.md shows, under the names it uses, into
 * the TrustedLogin docs site at
 *   <TL_DOCS_REPO>/static/img/client/login-feedback/
 *
 * Docs are maintained in the separate `trustedlogin-docs` repo (docusaurus).
 * This spec expects it checked out at ../../../../../../../../trustedlogin-docs
 * relative to this file — the layout on a standard local dev machine
 * (`~/Local/dev/app/public/wp-content/plugins/client` + `~/Local/trustedlogin-docs`).
 *
 * Override with the `TL_DOCS_STATIC_DIR` env var to point elsewhere.
 *
 * Run: `CAPTURE_SCREENSHOTS=1 npx playwright test capture-screenshots.spec.ts`
 */

import { test, BrowserContext, Page } from '@playwright/test';
import { execFileSync } from 'child_process';
import * as fs from 'fs';
import * as path from 'path';
import { wpCli, resetClientState as resetClientStateShared, fillWpLogin, exchangeAccessKey } from './_helpers';
import { GrantForm } from './helpers/grant-form';

const DEFAULT_DOCS_DIR = path.resolve(
    __dirname,
    // plugins/client/tests/e2e/tests → up 9 → ~/Local/
    '..', '..', '..', '..', '..', '..', '..', '..', '..',
    'trustedlogin-docs', 'static', 'img', 'client', 'login-feedback',
);
const OUT_DIR = process.env.TL_DOCS_STATIC_DIR || DEFAULT_DOCS_DIR;

// We check the PARENT of OUT_DIR because OUT_DIR itself is created
// on first run (fs.mkdirSync below) — but the parent (the checked-out
// docs repo's static/img/client tree) must already exist. Without it,
// we're either on the wrong machine layout or the docs repo isn't
// checked out at the expected sibling path.
if ( ! fs.existsSync( path.dirname( OUT_DIR ) ) ) {
    throw new Error(
        `trustedlogin-docs repo not found (expected the parent of ${ OUT_DIR } to exist). ` +
        `Set TL_DOCS_STATIC_DIR to override the output location.`,
    );
}

fs.mkdirSync( OUT_DIR, { recursive: true } );

/**
 * The build-sass script compiles SCSS with a `$namespace` variable
 * baked into every selector (`.tl-${ns}-auth`, `.button-trustedlogin-${ns}`).
 * If the compiled CSS doesn't carry the namespace the integrating plugin
 * uses, nothing matches and the screens render unstyled — turning
 * every screenshot into a PR-quality disaster without the spec failing.
 *
 * The `client.php` shipped with this repo uses `pro-block-builder`, so
 * we grep the compiled CSS for that selector and rebuild if missing.
 */
function ensureCssMatchesNamespace( namespace: string ): void {
    const repoRoot = path.resolve( __dirname, '..', '..', '..' );
    const cssPath  = path.join( repoRoot, 'src', 'assets', 'trustedlogin.css' );
    const marker   = `tl-${ namespace }-auth`;

    let compiled = '';
    try { compiled = fs.readFileSync( cssPath, 'utf-8' ); } catch {}

    if ( compiled.includes( marker ) ) {
        return;
    }

    console.log( `[capture] CSS missing '${ marker }' — rebuilding for namespace '${ namespace }'` );
    // execFileSync (not execSync) — argv array bypasses /bin/sh entirely so
    // repoRoot / namespace can't be interpreted as shell metacharacters.
    execFileSync(
        'docker',
        [ 'run', '--rm', '-v', `${ repoRoot }:/app`, '-w', '/app', 'php:8.2-cli', 'php', 'bin/build-sass', `--namespace=${ namespace }` ],
        { stdio: [ 'ignore', 'pipe', 'pipe' ], timeout: 60_000 },
    );
}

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

// Rebuild trustedlogin.css for the integrating plugin's namespace if the
// current compiled CSS doesn't already carry it. Cheap when cache is
// fresh (~30ms grep), transparent when it isn't (runs the build in
// Docker). Without this, a stale CSS from a different namespace silently
// turns every capture into an unstyled WP-admin screenshot.
ensureCssMatchesNamespace( VENDOR_STATE.namespace );

async function shot( p: Page, name: string ) {
    await p.screenshot( { path: path.join( OUT_DIR, name ), fullPage: false } );
}

async function loginClientAdmin( ctx: BrowserContext ) {
    const p = await ctx.newPage();
    await p.goto( `${ VENDOR_STATE.client_url }/wp-login.php`, { waitUntil: 'domcontentloaded' } );
    if ( ! p.url().includes( 'wp-login.php' ) ) { await p.close(); return; }
    await fillWpLogin( p );
    await Promise.all( [
        p.waitForURL( /\/wp-admin\//, { timeout: 15_000 } ),
        p.locator( '#wp-submit' ).click(),
    ] );
    await p.close();
}

async function grantAndCaptureSecrets( ctx: BrowserContext ): Promise<{
    key: string; endpoint: string; identifier: string;
}> {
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

    try { await popup!.waitForLoadState( 'domcontentloaded' ); } catch {}
    try { await popup!.locator( '.button-trustedlogin-' + VENDOR_STATE.namespace ).first().click(); } catch {}

    await vp.waitForFunction( () => {
        const el = document.querySelector( '.tl-site-key' );
        return el && el.textContent && el.textContent.length > 10;
    }, null, { timeout: 30_000 } );

    const key = await vp.evaluate( () => document.querySelector( '.tl-site-key' )!.textContent! );
    await vp.close();

    const { endpoint, identifier } = await exchangeAccessKey( ctx.browser()!, VENDOR_STATE.vendor_url, key );
    return { key, endpoint, identifier };
}

test.describe.configure( { mode: 'serial' } );
test.beforeEach( () => { resetClientStateShared(); } );

// Submit the trustedlogin POST from a real vendor URL so the browser
// sends a Referer, as it does in production.
async function submitFromVendor( p: Page, endpoint: string, identifier: string ) {
    // Land on a real vendor page first so the upcoming POST has an origin.
    await p.goto( VENDOR_STATE.form_page_url, { waitUntil: 'domcontentloaded' } );
    await p.evaluate( ( { action, endpoint, identifier } ) => {
        const f = document.createElement( 'form' );
        f.method = 'POST';
        f.action = action;
        for ( const [ n, v ] of Object.entries( { action: 'trustedlogin', endpoint, identifier } ) ) {
            const i = document.createElement( 'input' );
            i.name = n; i.value = v; f.appendChild( i );
        }
        document.body.appendChild( f );
        f.submit();
    }, { action: VENDOR_STATE.client_url + '/', endpoint, identifier } );
}

test( 'capture: success notice', async ( { browser } ) => {
    const grantCtx = await browser.newContext();
    const { endpoint, identifier } = await grantAndCaptureSecrets( grantCtx );
    await grantCtx.close();

    const agentCtx = await browser.newContext();
    const p = await agentCtx.newPage();
    await submitFromVendor( p, endpoint, identifier );
    await p.waitForURL( /\/wp-admin\/.*tl_notice=logged_in/, { timeout: 15_000 } );
    await p.locator( '.notice-success' ).filter( { hasText: 'You are logged in as' } ).waitFor( { state: 'visible', timeout: 10_000 } );
    await shot( p, '03-success-banner.png' );
    await agentCtx.close();
} );

test( 'capture: already-logged-in info notice', async ( { browser } ) => {
    const grantCtx = await browser.newContext();
    const { endpoint, identifier } = await grantAndCaptureSecrets( grantCtx );
    await grantCtx.close();

    const agentCtx = await browser.newContext();
    await loginClientAdmin( agentCtx );
    const p = await agentCtx.newPage();
    await submitFromVendor( p, endpoint, identifier );
    await p.waitForURL( /\/wp-admin\/.*tl_notice=already_logged_in/, { timeout: 15_000 } );
    await p.locator( '.notice-info' ).filter( { hasText: 'You were already signed in as' } ).waitFor( { state: 'visible', timeout: 10_000 } );
    await shot( p, '04-already-logged-in.png' );
    await agentCtx.close();
} );

test( 'capture: support login could not complete', async ( { browser } ) => {
    const grantCtx = await browser.newContext();
    const { endpoint } = await grantAndCaptureSecrets( grantCtx );
    await grantCtx.close();

    const unknownIdentifier = wpCli( 'wp-cli-client', `echo bin2hex( random_bytes( 64 ) );`, 'rand ident' );

    const agentCtx = await browser.newContext();
    const p = await agentCtx.newPage();
    await submitFromVendor( p, endpoint, unknownIdentifier );
    await p.getByRole( 'heading', { name: 'Support login could not complete' } ).waitFor( { timeout: 15_000 } );
    await shot( p, '05-support-login-could-not-complete.png' );
    await agentCtx.close();
} );

test( 'capture: Grant Support Access screen', async ( { browser } ) => {
    const ctx = await browser.newContext();
    await loginClientAdmin( ctx );
    const p = await ctx.newPage();
    const form = new GrantForm( p, VENDOR_STATE.client_url );
    await form.navigate();
    await form.grantButton().waitFor( { state: 'visible' } );
    await shot( p, '01-grant-support-access.png' );
    await ctx.close();
} );
