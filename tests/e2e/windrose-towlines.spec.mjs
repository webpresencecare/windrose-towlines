/**
 * Windrose Towlines on a WordPress multisite with Advanced Query Loop: Playwright's baseURL is the main site, logged in
 * as a super admin, and WP-CLI reaches it (WordPress in /var/www/html/web). Both plugins must be active for the
 * network; the network needs a French site /fr/ and an Arabic site /ar/.
 *
 * The network screen: a reading group added (main site reads /fr/ and /ar/), shown in the list, accessibility (axe,
 * WCAG 2.2 AA). A page on the main site with an Advanced Query Loop reading that group: a visitor sees the French and
 * Arabic posts, with their language and direction, and a click opens the post on its own site. The editor offers the
 * group in the Query Loop's "Network content" control. Everything made here carries STAMP and is deleted at the end;
 * the groups are put back as they were and the index rebuilt.
 */
import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';

const SLUG = 'windrose-towlines';
const GROUPS = 'windrose_towlines_groups';
const SCREEN = `/wp-admin/network/settings.php?page=${ SLUG }`;
const STAMP = Date.now();
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa' ];

test.describe.configure( { mode: 'serial' } );

let root = '';
let saved = null;
const made = []; // [ site path, post ID ]
let pageId = 0;
let groupId = 0;

const wp = ( url, ...args ) =>
	execFileSync(
		'wp',
		[ ...args, '--path=/var/www/html/web', `--url=${ url }` ],
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] }
	).trim();
const tryWp = ( url, ...args ) => {
	try {
		return wp( url, ...args );
	} catch {
		return null;
	}
};
const post = ( path, title ) => {
	const id = Number(
		wp(
			`${ root }${ path }`,
			'post',
			'create',
			'--post_status=publish',
			`--post_title=${ title }`,
			'--porcelain'
		)
	);
	made.push( [ path, id ] );
	return id;
};

test.beforeAll( () => {
	root = test.info().project.use.baseURL.replace( /\/$/, '' );
	test.skip(
		null ===
			tryWp( `${ root }/`, 'plugin', 'is-active', SLUG, '--network' ) ||
			null ===
				tryWp(
					`${ root }/`,
					'plugin',
					'is-active',
					'advanced-query-loop',
					'--network'
				),
		'Windrose Towlines and Advanced Query Loop must be active for the network.'
	);
	saved = tryWp(
		`${ root }/`,
		'site',
		'option',
		'get',
		GROUPS,
		'--format=json'
	);
	post( '/fr/', `Bonjour ${ STAMP }` );
	post( '/ar/', `مرحبا ${ STAMP }` );
} );

test.afterAll( () => {
	for ( const [ path, id ] of made ) {
		tryWp(
			`${ root }${ path }`,
			'post',
			'delete',
			String( id ),
			'--force'
		);
	}
	if ( null === saved ) {
		tryWp( `${ root }/`, 'site', 'option', 'delete', GROUPS );
	} else {
		wp(
			`${ root }/`,
			'site',
			'option',
			'update',
			GROUPS,
			saved,
			'--format=json'
		);
	}
	wp( `${ root }/`, 'windrose-towlines', 'rebuild' );
} );

test( 'network screen: a reading group for the languages', async ( {
	page,
} ) => {
	await page.goto( SCREEN );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Windrose Towlines' } )
	).toBeVisible();
	await page.getByRole( 'button', { name: 'Add a reading group' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await dialog.getByLabel( 'Name' ).fill( `Languages ${ STAMP }` );

	const [ readers, shared ] = await dialog
		.getByRole( 'combobox', { name: 'Sites' } )
		.all();
	const host = new URL( root ).host;
	await readers.fill( host );
	await page
		.getByRole( 'option', { name: new RegExp( `^${ host }( |$)` ) } )
		.first()
		.click();
	for ( const path of [ 'fr', 'ar' ] ) {
		await shared.fill( `/${ path }` );
		await page
			.getByRole( 'option', {
				name: new RegExp( `^${ host }/${ path }` ),
			} )
			.first()
			.click();
	}
	await expectNoAxeViolations( page, '.components-modal__frame' );
	await dialog.getByRole( 'button', { name: 'Save' } ).click();
	await expect(
		page
			.locator( '.components-notice' )
			.getByText( `Languages ${ STAMP } saved.` )
	).toBeVisible();
	await expect( dialog ).toBeHidden();
	const row = page.getByRole( 'row', {
		name: new RegExp( `Languages ${ STAMP }` ),
	} );
	await expect( row ).toContainText( '2 sites' );
	await expect( row ).toContainText( 'post' );
	await expectNoAxeViolations( page, '#wpbody-content' );

	const groups = JSON.parse(
		wp( `${ root }/`, 'site', 'option', 'get', GROUPS, '--format=json' )
	);
	groupId = groups.find( ( g ) => g.label === `Languages ${ STAMP }` ).id;
	expect( groupId ).toBeGreaterThan( 0 );
} );

test( 'a visitor sees the French and Arabic posts on the main site', async ( {
	browser,
} ) => {
	test.skip( ! groupId, 'Needs the group of the first test.' );
	const attributes = {
		queryId: 31,
		query: {
			perPage: 10,
			postType: 'post',
			order: 'desc',
			orderBy: 'date',
			inherit: false,
			windroseTowlines: { groups: [ groupId ] },
		},
		namespace: 'advanced-query-loop',
	};
	const content =
		`<!-- wp:query ${ JSON.stringify( attributes ) } --><div class="wp-block-query">` +
		'<!-- wp:post-template --><!-- wp:post-title {"isLink":true} /--><!-- /wp:post-template -->' +
		'</div><!-- /wp:query -->';
	pageId = Number(
		wp(
			`${ root }/`,
			'post',
			'create',
			'--post_type=page',
			'--post_status=publish',
			`--post_title=Network ${ STAMP }`,
			`--post_content=${ content }`,
			'--porcelain'
		)
	);
	made.push( [ '/', pageId ] );
	const link = wp( `${ root }/`, 'post', 'url', String( pageId ) );

	const context = await browser.newContext( {
		storageState: { cookies: [], origins: [] },
		ignoreHTTPSErrors: true,
	} );
	const page = await context.newPage();
	await page.goto( link );
	const french = page.locator( 'li.windrose-towlines-item', {
		hasText: `Bonjour ${ STAMP }`,
	} );
	const arabic = page.locator( 'li.windrose-towlines-item', {
		hasText: `مرحبا ${ STAMP }`,
	} );
	await expect( french ).toHaveAttribute( 'lang', 'fr-FR' );
	await expect( arabic ).toHaveAttribute( 'lang', 'ar' );
	await expect( arabic ).toHaveAttribute( 'dir', 'rtl' );
	await expect( french.getByRole( 'link' ) ).toHaveAttribute(
		'hreflang',
		'fr-FR'
	);
	await french.getByRole( 'link' ).click();
	await expect( page ).toHaveURL( new RegExp( `^${ root }/fr/` ) );
	await expect(
		page.getByRole( 'heading', { name: `Bonjour ${ STAMP }` } )
	).toBeVisible();
	await context.close();
} );

test( 'the editor offers the group in the Query Loop', async ( { page } ) => {
	test.skip( ! pageId, 'Needs the page of the previous test.' );
	await page.goto( `/wp-admin/post.php?post=${ pageId }&action=edit` );
	// The editor shows this site's posts (its preview reads posts by ID from this site only). Select the Query Loop.
	await page.waitForFunction(
		() =>
			window.wp?.data
				?.select( 'core/block-editor' )
				.getBlocksByName( 'core/query' ).length > 0
	);
	await page.evaluate( () => {
		const [ id ] = window.wp.data
			.select( 'core/block-editor' )
			.getBlocksByName( 'core/query' );
		window.wp.data.dispatch( 'core/block-editor' ).selectBlock( id );
	} );
	const panel = page.getByRole( 'button', { name: /AQL: Extensions/ } );
	await expect( panel ).toBeVisible();
	if ( 'false' === ( await panel.getAttribute( 'aria-expanded' ) ) ) {
		await panel.click();
	}
	await expect(
		page.getByRole( 'checkbox', {
			name: new RegExp( `^Languages ${ STAMP } \\(2 sites\\)` ),
		} )
	).toBeChecked();
} );

async function expectNoAxeViolations( page, selector ) {
	const axe = await new AxeBuilder( { page } )
		.include( selector )
		.withTags( WCAG )
		.analyze();
	expect( axe.violations ).toEqual( [] );
}
