// Browser check of the merged Grant Support Access page on the local
// customer site. Usage: node sdk-agent-browser.mjs <legacy-link-url> <screenshot-dir>
import { createRequire } from 'module';
const require = createRequire( import.meta.url );
// Set PLAYWRIGHT_CORE to a playwright-core folder when Node cannot find the package on its own.
const { chromium } = require( process.env.PLAYWRIGHT_CORE || 'playwright-core' );
import fs from 'fs';

const [ , , link, shots ] = process.argv;
fs.mkdirSync( shots, { recursive: true } );
const results = [];
const check = ( name, ok, detail = '' ) => {
	results.push( ok );
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ name }${ ok || ! detail ? '' : '  -- ' + detail }` );
};
const shot = async ( page, name ) => {
	const file = `${ shots }/${ name }.png`;
	await page.screenshot( { path: file, fullPage: true } );
	console.log( `      screenshot: ${ file }` );
};

const browser = await chromium.launch( {
	headless: true,
	args: [
		'--host-resolver-rules=MAP tl-customer.test:443 127.0.0.1:9443, MAP tl-vendor.test:443 127.0.0.1:9443',
		'--ignore-certificate-errors',
		'--remote-debugging-port=22671',
	],
} );

try {
	const context = await browser.newContext( { ignoreHTTPSErrors: true, viewport: { width: 1280, height: 900 } } );
	const page = await context.newPage();
	page.on( 'pageerror', ( e ) => console.log( '      page error: ' + e.message ) );

	// Old link form: logs in, then lands on the merged page with the request panel.
	await page.goto( link );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await Promise.all( [ page.waitForLoadState( 'load' ), page.click( '#wp-submit' ) ] );
	await page.waitForSelector( '#tl-agent-request' );
	const landed = new URL( page.url() );
	check( 'old link lands on the merged page with tl_req and tl_sig', landed.searchParams.get( 'page' ) === 'grant-acme-support-access' && !! landed.searchParams.get( 'tl_req' ) && !! landed.searchParams.get( 'tl_sig' ), page.url() );
	check( 'request panel shown above the support login form', await page.evaluate( () => {
		const p = document.querySelector( '#tl-agent-request' );
		const f = document.querySelector( '.tl-acme-support-auth' );
		return !! p && !! f && ( p.compareDocumentPosition( f ) & Node.DOCUMENT_POSITION_FOLLOWING ) > 0;
	} ) );
	check( 'sensitive operation unchecked, others checked', ! ( await page.isChecked( 'input[value="tl-php-errors"]' ) ) && await page.isChecked( 'input[value="tl-environment"]' ) );
	check( 'human Grant button present', await page.isVisible( 'button.button-trustedlogin-acme-support[data-access="grant"]' ) );
	await shot( page, 'desktop-1-request' );

	await page.setViewportSize( { width: 390, height: 844 } );
	const overflow = await page.evaluate( () => document.documentElement.scrollWidth - window.innerWidth );
	await shot( page, 'mobile-390-1-request' );
	check( 'request panel fits 390px without page side-scroll', overflow <= 0, `overflow ${ overflow }px` );
	await page.setViewportSize( { width: 1280, height: 900 } );

	// Grant the agent request.
	await Promise.all( [ page.waitForLoadState( 'load' ), page.click( 'button[name="tl_agent_grant"]' ) ] );
	await page.waitForSelector( '#tl-agent-access-list' );
	const agentRow = page.locator( '.tl-agent-item[data-access="agent"]' );
	check( 'after Grant: one list with the agent grant, active, labeled AI agent', await agentRow.count() === 1 && ( await agentRow.getAttribute( 'data-status' ) ) === 'active' && ( await agentRow.locator( '.tl-agent-badge' ).innerText() ) === 'AI agent' );
	check( 'request panel gone after Grant', await page.locator( '#tl-agent-request' ).count() === 0 );

	// Create a support login from the same page.
	await page.click( 'button.button-trustedlogin-acme-support[data-access="grant"]' );
	await page.waitForSelector( '.tl-agent-item[data-access="support-login"]', { timeout: 30000 } );
	await page.waitForLoadState( 'load' );
	const labels = await page.locator( '#tl-agent-access-list .tl-agent-badge' ).allInnerTexts();
	check( 'one list shows both, labeled', labels.includes( 'Support login' ) && labels.includes( 'AI agent' ) && await page.locator( '#tl-agent-access-list' ).count() === 1, JSON.stringify( labels ) );
	check( 'support login row has the existing Revoke Access link', await page.locator( '.tl-agent-item[data-access="support-login"] a.tl-client-revoke-button' ).count() === 1 );
	await page.locator( '.tl-agent-item[data-access="agent"] summary' ).click();
	await shot( page, 'desktop-2-both' );
	await page.setViewportSize( { width: 390, height: 844 } );
	const fit = await page.evaluate( () => {
		const right = ( sel ) => Math.max( 0, ...[ ...document.querySelectorAll( sel ) ].map( ( el ) => el.getBoundingClientRect().right ) );
		const wide = [ ...document.querySelectorAll( '#wpbody-content *' ) ].filter( ( el ) => el.getBoundingClientRect().right > window.innerWidth + 1 ).map( ( el ) => el.tagName.toLowerCase() + '.' + [ ...el.classList ].join( '.' ) + '#' + el.id );
		return { agent: right( '.tl-agent, .tl-agent *' ), vw: window.innerWidth, page: document.documentElement.scrollWidth - window.innerWidth, wide };
	} );
	await shot( page, 'mobile-390-2-both' );
	check( 'access list and request parts fit 390px', fit.agent <= fit.vw + 1, JSON.stringify( fit ) );
	console.log( `      page side-scroll at 390px: ${ fit.page }px, from: ${ fit.wide.join( ', ' ) || 'nothing' }` );
	await page.setViewportSize( { width: 1280, height: 900 } );

	// Revoke all.
	await Promise.all( [ page.waitForLoadState( 'load' ), page.click( 'a.tl-agent-revoke-all' ) ] );
	await page.goto( 'https://tl-customer.test/wp-admin/admin.php?page=grant-acme-support-access' );
	const supportLeft = await page.locator( '.tl-agent-item[data-access="support-login"]' ).count();
	const agentStatus = await page.locator( '.tl-agent-item[data-access="agent"]' ).getAttribute( 'data-status' );
	check( 'after Revoke all: no support login, agent grant ended', supportLeft === 0 && agentStatus === 'ended', `support=${ supportLeft } agent=${ agentStatus }` );
	check( 'after Revoke all: human Grant button offers a new grant', await page.isVisible( 'button.button-trustedlogin-acme-support[data-access="grant"]' ) );
	await shot( page, 'desktop-3-revoked' );
	await page.setViewportSize( { width: 390, height: 844 } );
	await shot( page, 'mobile-390-3-revoked' );
} catch ( e ) {
	check( 'browser run completed', false, e.message );
} finally {
	await browser.close();
}

const failed = results.filter( ( r ) => ! r ).length;
console.log( `\n${ results.length - failed } passed, ${ failed } failed` );
process.exit( failed ? 1 : 0 );
