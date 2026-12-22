/**
 * The script of the agent box (Screen::SCRIPT), in a browser with WordPress's jQuery.
 *
 * The client site here has no agent access, which needs HTTPS and a vendor with a signing key.
 * So the page holds only the parts of the box the script works with, and admin-ajax.php is
 * answered by the test. tests/test-agent-add-later.php tests what the site does with the request.
 */

import { test, expect, type Page } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';

const SITE   = 'http://localhost:8002';
const SOURCE = fs.readFileSync( path.resolve( __dirname, '../../../src/Agent/Screen.php' ), 'utf8' );
const SCRIPT = SOURCE.match( /<<<'JS'\n([\s\S]*?)\nJS;/ )![ 1 ];

const BOX = `<!doctype html><title>Agent box</title>
<div class="tl-agent-option" data-tl-namespace="acme" data-ajaxurl="${ SITE }/wp-admin/admin-ajax.php" data-nonce="n1"
	data-page="${ SITE }/agent-box?allowed" data-choose="Choose at least one action" data-busy="Busy" data-failed="Failed"
	data-sizes='{"tl-environment":600,"tl-plugins":401}' data-room="1000" data-too-large="Untick one or more">
	<label><input type="checkbox" name="tl_agent[enabled]" value="1"> Let Acme use an AI agent</label>
	<div class="tl-agent-option__details" hidden>
		<label><input type="checkbox" name="tl_agent[operations][]" value="tl-environment"> Environment</label>
		<label><input type="checkbox" name="tl_agent[operations][]" value="tl-plugins"> Plugins</label>
		<select name="tl_agent[inactivity]"><option value="3600">1 hour</option><option value="86400" selected>1 day</option></select>
		<button type="button" class="tl-agent-allow">Allow AI agent access</button>
		<p class="tl-agent-option__status" role="alert"></p>
	</div>
</div>
<div class="tl-agent tl-agent-acme tl-agent-code">
	<input type="text" readonly class="tl-agent-code__field" value="ABCDE-FGHJK">
	<button type="button" class="tl-agent-code__copy" data-copied="Copied">Copy the agent code</button> <span role="status"></span>
</div>
<script src="/wp-includes/js/jquery/jquery.min.js"></script>
<script>( ${ SCRIPT } )( jQuery, 'acme' );</script>`;

/**
 * Opens the box, ticked, and collects the requests its button sends.
 */
async function openBox( page: Page, status: number, answer: object ): Promise<URLSearchParams[]> {
	const sent: URLSearchParams[] = [];

	await page.route( `${ SITE }/agent-box**`, ( route ) => route.fulfill( { contentType: 'text/html', body: BOX } ) );
	await page.route( '**/wp-admin/admin-ajax.php', ( route ) => {
		sent.push( new URLSearchParams( route.request().postData() ?? '' ) );
		return route.fulfill( { status, json: answer } );
	} );
	await page.goto( `${ SITE }/agent-box` );
	await page.getByLabel( 'Let Acme use an AI agent' ).check();

	return sent;
}

test( 'the request to choose an action goes away when one is ticked', async ( { page } ) => {
	const sent = await openBox( page, 200, { success: true } );
	const text = page.getByRole( 'alert' );

	await page.getByRole( 'button', { name: 'Allow AI agent access' } ).click();
	await expect( text ).toHaveText( 'Choose at least one action' );

	await page.getByLabel( 'Environment' ).check();
	await expect( text ).toHaveText( '' );
	expect( sent ).toHaveLength( 0 );
} );

test( 'actions that are too large together are not sent', async ( { page } ) => {
	const sent = await openBox( page, 201, { success: true } );
	const text = page.getByRole( 'alert' );

	await page.getByLabel( 'Environment' ).check();
	await page.getByLabel( 'Plugins' ).check();
	await page.getByRole( 'button', { name: 'Allow AI agent access' } ).click();
	await expect( text ).toHaveText( 'Untick one or more' );

	await page.getByLabel( 'Plugins' ).uncheck();
	await expect( text ).toHaveText( '' );
	expect( sent ).toHaveLength( 0 );

	await page.getByRole( 'button', { name: 'Allow AI agent access' } ).click();
	await page.waitForURL( `${ SITE }/agent-box?allowed` );
	expect( sent[ 0 ].getAll( 'tl_agent[operations][]' ) ).toEqual( [ 'tl-environment' ] );
} );

test( 'the button sends the ticked actions to an action of its own', async ( { page } ) => {
	const sent = await openBox( page, 201, { success: true } );

	await page.getByLabel( 'Plugins' ).check();
	await page.getByRole( 'button', { name: 'Allow AI agent access' } ).click();
	await page.waitForURL( `${ SITE }/agent-box?allowed` );

	expect( sent.map( ( request ) => [ ...request ] ) ).toEqual( [ [
		[ 'action', 'tl_acme_allow_agent' ],
		[ '_nonce', 'n1' ],
		[ 'tl_agent[enabled]', '1' ],
		[ 'tl_agent[operations][]', 'tl-plugins' ],
		[ 'tl_agent[inactivity]', '86400' ],
		[ '_wp_http_referer', '/agent-box' ],
	] ] );
} );

test( 'an error is shown as text and the button works again', async ( { page } ) => {
	await openBox( page, 503, { success: false, data: { message: 'The team\'s site is <b>busy</b>.' } } );

	await page.getByLabel( 'Plugins' ).check();
	await page.getByRole( 'button', { name: 'Allow AI agent access' } ).click();

	await expect( page.getByRole( 'alert' ) ).toHaveText( 'The team\'s site is <b>busy</b>.' );
	await expect( page.getByRole( 'button', { name: 'Allow AI agent access' } ) ).toBeEnabled();
} );

test( 'the agent code is copied', async ( { page } ) => {
	await openBox( page, 200, {} );
	await page.evaluate( () => document.addEventListener( 'copy', () => {
		( window as any ).copied = document.getSelection()!.toString();
	} ) );

	await page.getByRole( 'button', { name: 'Copy the agent code' } ).click();

	await expect( page.getByRole( 'status' ) ).toHaveText( 'Copied' );
	expect( await page.evaluate( () => ( window as any ).copied ) ).toBe( 'ABCDE-FGHJK' );
} );

test( 'the Grant button sends the box along with its own request', async ( { page } ) => {
	const sent = await openBox( page, 201, { success: true } );

	await page.getByLabel( 'Environment' ).check();
	await page.evaluate( ( url ) => ( window as any ).jQuery.post( url, { action: 'tl_acme_gen_support', vendor: 'acme' } ), `${ SITE }/wp-admin/admin-ajax.php` );

	expect( sent[ 0 ].get( 'action' ) ).toBe( 'tl_acme_gen_support' );
	expect( sent[ 0 ].getAll( 'tl_agent[operations][]' ) ).toEqual( [ 'tl-environment' ] );
} );
