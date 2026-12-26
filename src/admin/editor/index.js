/**
 * Windrose Towlines in the block editor: a "Network content" control in Advanced Query Loop's Extensions panel
 * (its AQLControls slot). It saves the groups to read, and optionally some of their sites, in the Query Loop's `query`
 * attribute. The editor keeps showing this site's posts (its preview reads posts by ID from this site only); the
 * page preview and the site show the network list.
 */
import { registerPlugin } from '@wordpress/plugins';
import {
	CheckboxControl,
	FormTokenField,
	Notice,
	BaseControl,
} from '@wordpress/components';
import { __, _nx, sprintf } from '@wordpress/i18n';

const config = window.windroseTowlinesEditor || { groups: [] };
const KEY = config.key || 'windroseTowlines';
const AQLControls = window.aql?.AQLControls;

/**
 * The control.
 *
 * @param {Object}                   props               Fill props (the Query Loop's).
 * @param {Object}                   props.attributes    Block attributes.
 * @param {(change: Object) => void} props.setAttributes Saves attributes.
 * @return {Element} Control.
 */
function NetworkControl( { attributes, setAttributes } ) {
	const query = attributes.query || {};
	const chosen = query[ KEY ] || { groups: [], sites: [] };
	const groups = chosen.groups || [];
	const sites = chosen.sites || [];
	const save = ( change ) => {
		const next = { ...chosen, groups, sites, ...change };
		const nextQuery = { ...query };
		if ( next.groups.length ) {
			nextQuery[ KEY ] = next;
		} else {
			delete nextQuery[ KEY ];
		}
		setAttributes( { query: nextQuery } );
	};
	const selected = config.groups.filter( ( group ) =>
		groups.includes( group.id )
	);
	const addresses = {};
	selected.forEach( ( group ) =>
		group.sites.forEach( ( site ) => {
			addresses[ site.address ] = site.id;
		} )
	);
	const byId = Object.fromEntries(
		Object.entries( addresses ).map( ( [ address, id ] ) => [
			id,
			address,
		] )
	);
	const allowed = [
		...new Set( selected.flatMap( ( group ) => group.postTypes ) ),
	];
	const wanted = [
		query.postType || 'post',
		...( query.multiple_posts || [] ),
	];
	const missing = selected.length
		? wanted.filter( ( type ) => ! allowed.includes( type ) )
		: [];

	return (
		<BaseControl
			__nextHasNoMarginBottom
			id="windrose-towlines-network-control"
			label={ __( 'Network content', 'windrose-towlines' ) }
			help={ __(
				'List posts of other sites (Windrose Towlines). The editor shows this site’s posts; preview the page to see the network list. Taxonomy filters apply on every site by term slug: create the same terms (same slugs) on this site to choose them.',
				'windrose-towlines'
			) }
		>
			{ config.groups.map( ( group ) => (
				<CheckboxControl
					__nextHasNoMarginBottom
					key={ group.id }
					label={ sprintf(
						/* translators: 1: reading group name, 2: number of sites. */
						_nx(
							'%1$s (%2$d site)',
							'%1$s (%2$d sites)',
							group.sites.length,
							'reading group name and its number of sites',
							'windrose-towlines'
						),
						group.label,
						group.sites.length
					) }
					checked={ groups.includes( group.id ) }
					onChange={ ( checked ) =>
						save( {
							groups: checked
								? [ ...groups, group.id ]
								: groups.filter( ( id ) => id !== group.id ),
						} )
					}
				/>
			) ) }
			{ selected.length > 0 && (
				<FormTokenField
					__next40pxDefaultSize
					label={ __(
						'Only these sites (optional)',
						'windrose-towlines'
					) }
					value={ sites
						.map( ( id ) => byId[ id ] )
						.filter( Boolean ) }
					suggestions={ Object.keys( addresses ) }
					onChange={ ( tokens ) =>
						save( {
							sites: tokens
								.map( ( token ) => addresses[ token ] )
								.filter( Boolean ),
						} )
					}
					__experimentalExpandOnFocus
					__experimentalShowHowTo={ false }
				/>
			) }
			{ missing.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: 1: post types the block lists, 2: post types the chosen groups share. */
						__(
							'The chosen groups do not share %1$s (they share %2$s): those posts are not listed.',
							'windrose-towlines'
						),
						missing.join( ', ' ),
						allowed.join( ', ' )
					) }
				</Notice>
			) }
		</BaseControl>
	);
}

if ( AQLControls && config.groups.length ) {
	registerPlugin( 'windrose-towlines', {
		render: () => (
			<AQLControls>
				{ ( props ) => <NetworkControl { ...props } /> }
			</AQLControls>
		),
	} );
}
