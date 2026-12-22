// Browser check of agent access chosen on the Grant Support Access form.
// Usage: node sdk-agent-browser.mjs <legacy-link-url> <screenshot-dir> <since>
import { createRequire } from 'module';
import { execFileSync } from 'child_process';
import fs from 'fs';
const require = createRequire( import.meta.url );
// Set PLAYWRIGHT_CORE to a playwright-core folder when Node cannot find the package on its own.
const { chromium } = require( process.env.PLAYWRIGHT_CORE || 'playwright-core' );

const [ , , link, shots, since ] = process.argv;
const E2E = process.env.TL_AGENT_E2E_DIR || `${ process.env.HOME }/Local/dev/tl-agent-e2e`;
const IN = '/var/www/html/wp-content/plugins/acme-support/client/tests/agent-local';
const DEFAULT_ON = `${ E2E }/customer/wp-content/mu-plugins/sdk-agent-default-on.php`;
const PAGE = 'https://tl-customer.test/wp-admin/admin.php?page=grant-acme-support-access';
fs.mkdirSync( shots, { recursive: true } );

const results = [];
const check = ( name, ok, detail = '' ) => {
	results.push( ok );
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ name }${ ok || ! detail ? '' : '  -- ' + detail }` );
};
const state = ( action = '' ) => {
	const out = execFileSync( 'docker', [ 'compose', 'run', '--rm', '-T', '-e', `SDK_AGENT_SINCE=${ since }`, '-e', `SDK_AGENT_ACTION=${ action }`, 'cli-customer', 'wp', 'eval-file', `${ IN }/sdk-agent-browser-state.php` ], { cwd: E2E, stdio: [ 'ignore', 'pipe', 'ignore' ] } ).toString();
	return JSON.parse( out.trim().split( '\n' ).pop() );
};
const shot = async ( page, name ) => {
	for ( const [ label, width, height ] of [ [ 'desktop', 1280, 900 ], [ 'mobile-390', 390, 844 ] ] ) {
		await page.setViewportSize( { width, height } );
		const file = `${ shots }/${ label }-${ name }.png`;
		await page.screenshot( { path: file, fullPage: true } );
		console.log( `      screenshot: ${ file }` );
	}
	await page.setViewportSize( { width: 1280, height: 900 } );
};
const agentFits = ( page ) => page.evaluate( () => Math.max( 0, ...[ ...document.querySelectorAll( '.tl-agent, .tl-agent *' ) ].map( ( el ) => el.getBoundingClientRect().right ) ) <= window.innerWidth + 1 );

const browser = await chromium.launch( {
	headless: true,
	args: [ '--host-resolver-rules=MAP tl-customer.test:443 127.0.0.1:9443, MAP tl-vendor.test:443 127.0.0.1:9443', '--ignore-certificate-errors', '--remote-debugging-port=22681' ],
} );

try {
	const context = await browser.newContext( { ignoreHTTPSErrors: true, viewport: { width: 1280, height: 900 } } );
	const page = await context.newPage();
	page.on( 'pageerror', ( e ) => console.log( '      page error: ' + e.message ) );

	await page.goto( 'https://tl-customer.test/wp-login.php' );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await Promise.all( [ page.waitForLoadState( 'load' ), page.click( '#wp-submit' ) ] );

	// Built stylesheet for this namespace is the one on the page.
	await page.goto( PAGE );
	const css = await page.evaluate( () => [ ...document.styleSheets ].map( ( s ) => s.href || '' ).filter( ( h ) => h.includes( 'trustedlogin.css' ) ) );
	check( 'the namespace-built stylesheet is loaded', css.some( ( h ) => h.includes( '/acme-support/assets/trustedlogin.css' ) ), JSON.stringify( css ) );
	check( 'agent styles apply (option box has a border)', await page.evaluate( () => getComputedStyle( document.querySelector( '.tl-agent-option' ) ).borderTopStyle === 'solid' ) );

	// The option on the normal Grant form.
	const toggle = page.locator( '.tl-agent-option input[name="tl_agent[enabled]"]' );
	check( 'Grant form shows the agent option inside the form, above the Grant button', await page.evaluate( () => {
		const o = document.querySelector( '.tl-acme-support-auth .tl-agent-option' );
		const b = document.querySelector( 'button.button-trustedlogin-acme-support[data-access="grant"]' );
		return !! o && !! b && ( o.compareDocumentPosition( b ) & Node.DOCUMENT_POSITION_FOLLOWING ) > 0;
	} ) );
	check( 'option starts unticked', ! ( await toggle.isChecked() ) );
	const label = await page.locator( '.tl-agent-option__toggle' ).innerText();
	check( 'the tick box names who may use the access: the support team and the automated agent', label.includes( 'support team' ) && label.includes( 'automated' ), label );
	const intro = await page.locator( '.tl-agent-option__details' ).textContent();
	check( 'the Grant form promises only the allowed actions, for at most 72 hours, and no read-only access', intro.includes( 'only run the actions you allow' ) && intro.includes( '72 hours' ) && ! /read.only/i.test( await page.locator( '.tl-agent-option' ).textContent() ), intro );
	check( 'details hidden until ticked', ! ( await page.isVisible( '.tl-agent-option__details' ) ) );
	await shot( page, '1-grant-form' );
	await toggle.check();
	check( 'details shown when ticked; sensitive operation unchecked; inactivity defaults to 24 hours', await page.isVisible( '.tl-agent-option__details' ) && ! ( await page.isChecked( '.tl-agent-option input[value="tl-php-errors"]' ) ) && await page.isChecked( '.tl-agent-option input[value="tl-environment"]' ) && ( await page.inputValue( 'select[name="tl_agent[inactivity]"]' ) ) === '86400' );
	const options = await page.locator( 'select[name="tl_agent[inactivity]"] option' ).evaluateAll( ( os ) => os.map( ( o ) => o.value ) );
	check( 'inactivity choices 1 hour to 3 days', JSON.stringify( options ) === JSON.stringify( [ '3600', '14400', '28800', '86400', '259200' ] ), JSON.stringify( options ) );
	check( 'option fits 390px', await ( async () => { await page.setViewportSize( { width: 390, height: 844 } ); const ok = await agentFits( page ); await page.setViewportSize( { width: 1280, height: 900 } ); return ok; } )() );
	await shot( page, '2-grant-form-ticked' );

	// One Grant creates both.
	await page.click( 'button.button-trustedlogin-acme-support[data-access="grant"]' );
	await page.waitForSelector( '.tl-agent-item[data-access="support-login"]', { timeout: 30000 } );
	await page.waitForLoadState( 'load' );
	const labels = await page.locator( '#tl-agent-access-list .tl-agent-badge' ).allInnerTexts();
	check( 'one Grant created both; one list shows them labeled', labels.length === 2 && labels.includes( 'Support login' ) && labels.includes( 'AI agent' ), JSON.stringify( labels ) );
	let s = state();
	const linked = s.grants.filter( ( g ) => g.support_id !== '' );
	check( 'agent grant lives with the support login and lasts at most 72 hours', s.support.length === 1 && linked.length === 1 && linked[ 0 ].support_id === s.support[ 0 ].id && +linked[ 0 ].expires_at <= Math.floor( Date.now() / 1000 ) + 72 * 3600 + 5 && +linked[ 0 ].expires_at < s.support[ 0 ].expires_at && linked[ 0 ].request_id === null, JSON.stringify( s ) );
	const shownKey = await page.inputValue( '#tl-acme-support-access-key' ).catch( () => '' );
	check( 'access key on the page is the hashed value', shownKey !== '' && shownKey === s.access_key, `${ shownKey } vs ${ s.access_key }` );
	console.log( `      access key shown: ${ shownKey.length } characters` );
	check( 'agent row shows it ends with support access and has no separate Extend', ( await page.locator( '.tl-agent-item[data-access="agent"] .tl-agent-meta' ).first().innerText() ).includes( 'Ends with support access' ) && await page.locator( '.tl-agent-item[data-access="agent"] button[name="tl_agent_extend"]' ).count() === 0 );
	await page.locator( '.tl-agent-item[data-access="agent"] summary' ).click();
	await shot( page, '3-both' );

	// End, and allow the agent again while support access is active.
	const supportEnds = s.support[ 0 ].expires_at;
	await page.click( 'button[name="tl_agent_end"]' );
	await page.waitForSelector( '.tl-agent-item[data-access="agent"][data-status="ended"]' );
	check( 'End comes back to the page, which offers the agent again', page.url().startsWith( PAGE ) && await page.locator( '.tl-agent-allow' ).count() === 1, page.url() );
	await toggle.check();
	await shot( page, '3b-allow-again' );
	await page.click( '.tl-agent-allow' );
	await page.waitForSelector( '.tl-agent-item[data-access="agent"][data-status="active"]', { timeout: 30000 } );
	s = state();
	check( 'Allow AI agent access adds a grant and leaves support access alone', s.grants.filter( ( g ) => g.support_id !== '' && g.status === 'active' ).length === 1 && s.support[ 0 ].expires_at === supportEnds && await page.locator( '.tl-agent-option' ).count() === 0, JSON.stringify( s ) );

	// Extend support access leaves the agent expiry alone.
	s = state( 'shorten' );
	const before = +s.grants.find( ( g ) => g.support_id !== '' && g.status === 'active' ).expires_at;
	await page.reload();
	await page.click( '.tl-agent-item[data-access="support-login"] button.button-trustedlogin-acme-support' );
	await page.waitForLoadState( 'load' );
	await page.waitForTimeout( 1500 );
	await page.waitForLoadState( 'load' );
	s = state();
	const g = s.grants.find( ( x ) => x.support_id !== '' && x.status === 'active' );
	check( 'Extend support access leaves the agent expiry alone', +g.expires_at === before && s.support[ 0 ].expires_at > before + 3 * 86400 && g.status === 'active', JSON.stringify( { before, after: g.expires_at, support: s.support[ 0 ].expires_at } ) );

	// Revoke all ends both.
	await page.goto( PAGE );
	await Promise.all( [ page.waitForLoadState( 'load' ), page.click( 'a.tl-agent-revoke-all' ) ] );
	await page.goto( PAGE );
	s = state();
	check( 'Revoke all: support login deleted, agent grant ended (support access ended)', s.support.length === 0 && s.grants.every( ( x ) => x.status === 'ended' ) && s.grants.some( ( x ) => x.end_reason === 'support access ended' ), JSON.stringify( s.grants ) );
	check( 'page offers a fresh Grant with the agent option again', await page.isVisible( 'button.button-trustedlogin-acme-support[data-access="grant"]' ) && await page.locator( '.tl-agent-option' ).count() === 1 );
	await shot( page, '4-revoked' );

	// A vendor config that still sets agent.default_on cannot tick the box.
	fs.writeFileSync( DEFAULT_ON, "<?php\ndefine( 'ACME_SUPPORT_AGENT_DEFAULT_ON', true );\n" );
	try {
		await page.goto( PAGE );
		check( 'with agent.default_on true the option still starts unticked', ! ( await toggle.isChecked() ) && ! ( await page.isVisible( '.tl-agent-option__details' ) ) );
		await shot( page, '5-default-on' );
	} finally {
		fs.rmSync( DEFAULT_ON, { force: true } );
	}

	// Request link still works as a fallback.
	await page.goto( link );
	await page.waitForSelector( '#tl-agent-request' );
	await Promise.all( [ page.waitForLoadState( 'load' ), page.click( 'button[name="tl_agent_grant"]' ) ] );
	s = state();
	const fallback = s.grants.find( ( x ) => x.reference === 'SDK-AGENT-BROWSER' );
	check( 'request link fallback: grant created, 24 hours without support access', !! fallback && fallback.status === 'active' && fallback.support_id === '', JSON.stringify( fallback ) );
	await shot( page, '6-fallback' );
	await page.locator( '.tl-agent-item[data-access="agent"][data-status="active"] button[name="tl_agent_end"]' ).click();
	await page.waitForLoadState( 'load' );
} catch ( e ) {
	check( 'browser run completed', false, e.message );
} finally {
	fs.rmSync( DEFAULT_ON, { force: true } );
	await browser.close();
}

const failed = results.filter( ( r ) => ! r ).length;
console.log( `\n${ results.length - failed } passed, ${ failed } failed` );
process.exit( failed ? 1 : 0 );
