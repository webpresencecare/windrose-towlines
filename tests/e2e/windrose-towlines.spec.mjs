/**
 * Windrose Towlines on a WordPress multisite with Advanced Query Loop: Playwright's baseURL is the main site, logged in
 * as a super admin, and WP-CLI reaches it (WINDROSE_E2E_WP_PATH: the WordPress folder; without it WP-CLI finds
 * WordPress from the folder the tests run in). Both plugins must be active for the network; the network needs a French
 * site /fr/ and an Arabic site /ar/.
 *
 * The network screen: a reading group added (main site reads /fr/ and /ar/) with its RSS feed on, shown in the list,
 * accessibility (axe, WCAG 2.2 AA). A page on the main site with an Advanced Query Loop reading that group: a visitor
 * sees the French and Arabic posts, with their language and direction, and a click opens the post on its own site. A
 * taxonomy filter of the main site's category matches the French category with the same slug. The group's feed answers
 * with both posts. The editor offers the group in the Query Loop's "Network content" control. Everything made here
 * carries STAMP and is deleted at the end; the groups are put back as they were and the index rebuilt.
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
// True once the stored groups were read: only then may the clean-up put them back (or delete the option).
let ready = false;
const made = []; // [ site path, post ID ]
const terms = []; // [ site path, term ID ]
const TERM_SLUG = `towlines-${ STAMP }`;
let pageId = 0;
let groupId = 0;

const WP_ARGS = process.env.WINDROSE_E2E_WP_PATH
	? [ `--path=${ process.env.WINDROSE_E2E_WP_PATH }` ]
	: [];
const wp = ( url, ...args ) =>
	execFileSync( 'wp', [ ...args, ...WP_ARGS, `--url=${ url }` ], {
		encoding: 'utf8',
		stdio: [ 'ignore', 'pipe', 'pipe' ],
	} ).trim();
const tryWp = ( url, ...args ) => {
	try {
		return wp( url, ...args );
	} catch {
		return null;
	}
};
const post = ( path, title, ...extra ) => {
	const id = Number(
		wp(
			`${ root }${ path }`,
			'post',
			'create',
			'--post_status=publish',
			`--post_title=${ title }`,
			...extra,
			'--porcelain'
		)
	);
	made.push( [ path, id ] );
	return id;
};
const category = ( path, name ) => {
	const id = Number(
		wp(
			`${ root }${ path }`,
			'term',
			'create',
			'category',
			name,
			`--slug=${ TERM_SLUG }`,
			'--porcelain'
		)
	);
	terms.push( [ path, id ] );
	return id;
};
const listPage = ( title, query ) => {
	const attributes = {
		queryId: 31,
		query: {
			perPage: 10,
			postType: 'post',
			order: 'desc',
			orderBy: 'date',
			inherit: false,
			windroseTowlines: { groups: [ groupId ] },
			...query,
		},
		namespace: 'advanced-query-loop',
	};
	const content =
		`<!-- wp:query ${ JSON.stringify( attributes ) } --><div class="wp-block-query">` +
		'<!-- wp:post-template --><!-- wp:post-title {"isLink":true} /--><!-- /wp:post-template -->' +
		'</div><!-- /wp:query -->';
	const id = Number(
		wp(
			`${ root }/`,
			'post',
			'create',
			'--post_type=page',
			'--post_status=publish',
			`--post_title=${ title }`,
			`--post_content=${ content }`,
			'--porcelain'
		)
	);
	made.push( [ '/', id ] );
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
	ready = true;
	category( '/', `Network news ${ STAMP }` );
	post(
		'/fr/',
		`Bonjour ${ STAMP }`,
		`--post_category=${ category( '/fr/', `Actualités ${ STAMP }` ) }`
	);
	post( '/ar/', `مرحبا ${ STAMP }` );
} );

test.afterAll( () => {
	if ( ! ready ) {
		return;
	}
	for ( const [ path, id ] of made ) {
		tryWp(
			`${ root }${ path }`,
			'post',
			'delete',
			String( id ),
			'--force'
		);
	}
	for ( const [ path, id ] of terms ) {
		tryWp(
			`${ root }${ path }`,
			'term',
			'delete',
			'category',
			String( id )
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
	await dialog.getByRole( 'checkbox', { name: 'RSS feed' } ).check();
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
	const group = groups.find( ( g ) => g.label === `Languages ${ STAMP }` );
	groupId = group.id;
	expect( groupId ).toBeGreaterThan( 0 );
	expect( group.feed ).toBe( true );
	await expect( row ).toContainText( `feed/towlines/${ groupId }/` );
} );

test( 'a visitor sees the French and Arabic posts on the main site', async ( {
	browser,
} ) => {
	test.skip( ! groupId, 'Needs the group of the first test.' );
	pageId = listPage( `Network ${ STAMP }`, {} );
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

test( 'a taxonomy filter matches the category with the same slug on every site', async ( {
	browser,
} ) => {
	test.skip( ! groupId, 'Needs the group of the first test.' );
	const id = listPage( `Filtered ${ STAMP }`, {
		tax_query: {
			relation: 'AND',
			queries: [
				{
					id: 'q1',
					taxonomy: 'category',
					terms: [ `Network news ${ STAMP }` ],
					operator: 'IN',
					include_children: false,
				},
			],
		},
	} );
	const context = await browser.newContext( {
		storageState: { cookies: [], origins: [] },
		ignoreHTTPSErrors: true,
	} );
	const page = await context.newPage();
	await page.goto( wp( `${ root }/`, 'post', 'url', String( id ) ) );
	await expect(
		page.locator( 'li.windrose-towlines-item', {
			hasText: `Bonjour ${ STAMP }`,
		} )
	).toBeVisible();
	await expect(
		page.locator( 'li.windrose-towlines-item', {
			hasText: `مرحبا ${ STAMP }`,
		} )
	).toHaveCount( 0 );
	await context.close();
} );

test( "the group's RSS feed lists both posts", async ( { playwright } ) => {
	test.skip( ! groupId, 'Needs the group of the first test.' );
	const visitor = await playwright.request.newContext( {
		ignoreHTTPSErrors: true,
	} );
	const response = await visitor.get(
		`${ root }/feed/towlines/${ groupId }/`
	);
	expect( response.status() ).toBe( 200 );
	expect( response.headers()[ 'content-type' ] ).toContain(
		'application/rss+xml'
	);
	expect( response.headers()[ 'last-modified' ] ).toBeTruthy();
	const xml = await response.text();
	expect( xml ).toContain( '<rss version="2.0"' );
	expect( xml ).toContain( `Bonjour ${ STAMP }` );
	expect( xml ).toContain( `مرحبا ${ STAMP }` );
	expect( xml ).toContain( '<dc:language>fr-FR</dc:language>' );
	const missing = await visitor.get( `${ root }/feed/towlines/999999/` );
	expect( missing.status() ).toBe( 404 );
	await visitor.dispose();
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

test( 'deleting a reading group asks first', async ( { page } ) => {
	// Last: the group of the tests above goes (afterAll puts the stored groups back).
	await page.goto( SCREEN );
	const row = page.getByRole( 'row', {
		name: new RegExp( `Languages ${ STAMP }` ),
	} );
	await row.getByRole( 'button', { name: 'Actions' } ).click();
	await page.getByRole( 'menuitem', { name: 'Delete' } ).click();
	const confirm = page.getByRole( 'dialog', {
		name: 'Delete reading group',
	} );
	await expect( confirm ).toContainText( `Languages ${ STAMP }` );
	await expectNoAxeViolations( page, '[role="dialog"]' );
	await confirm.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( confirm ).toBeHidden();
	await expect( row ).toBeVisible();

	await row.getByRole( 'button', { name: 'Actions' } ).click();
	await page.getByRole( 'menuitem', { name: 'Delete' } ).click();
	await confirm.getByRole( 'button', { name: 'Delete' } ).click();
	await expect( confirm ).toBeHidden();
	await expect( row ).toHaveCount( 0 );
} );

async function expectNoAxeViolations( page, selector ) {
	const axe = await new AxeBuilder( { page } )
		.include( selector )
		.withTags( WCAG )
		.analyze();
	expect( axe.violations ).toEqual( [] );
}
