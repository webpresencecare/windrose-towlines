/**
 * Windrose Towlines network screen: reading groups (who reads whom), the index, and what deleting the plugin removes.
 */
import {
	createRoot,
	useCallback,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	FormTokenField,
	Modal,
	Notice,
	Spinner,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import { __, _n, _nx, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';

import './network.scss';

const config = window.windroseTowlinesNetwork || {};
const PATH = '/windrose-towlines/v1';
const LABEL_MAX = config.labelMax || 100;

const EMPTY_MEMBERS = { all: false, sites: [], languages: [], groups: [] };
const EMPTY_GROUP = {
	id: 0,
	label: '',
	readers: EMPTY_MEMBERS,
	sources: EMPTY_MEMBERS,
	post_types: [ 'post' ],
	feed: false,
};

const DEFAULT_VIEW = {
	type: 'table',
	search: '',
	filters: [],
	page: 1,
	perPage: 20,
	sort: { field: 'label', direction: 'asc' },
	titleField: 'label',
	fields: [ 'readers', 'sources', 'post_types', 'feed' ],
	layout: {},
};

/**
 * Members in a few words: every site, or the counts of sites, language groups and groups.
 *
 * @param {Object} members Members.
 * @param {number} count   Resolved number of sites.
 * @return {string} Summary.
 */
function summary( members, count ) {
	if ( members.all ) {
		/* translators: Shown when a reading group includes all sites of the network. */
		return __( 'Every site', 'windrose-towlines' );
	}
	const parts = [];
	if ( members.sites.length ) {
		parts.push(
			sprintf(
				/* translators: %d: number of sites. */
				_n(
					'%d site',
					'%d sites',
					members.sites.length,
					'windrose-towlines'
				),
				members.sites.length
			)
		);
	}
	if ( members.languages.length ) {
		parts.push(
			sprintf(
				/* translators: %d: number of language groups. */
				_n(
					'%d language group',
					'%d language groups',
					members.languages.length,
					'windrose-towlines'
				),
				members.languages.length
			)
		);
	}
	if ( members.groups?.length ) {
		parts.push(
			sprintf(
				/* translators: %d: number of reading groups. */
				_n(
					'%d group',
					'%d groups',
					members.groups.length,
					'windrose-towlines'
				),
				members.groups.length
			)
		);
	}
	if ( ! parts.length ) {
		return __( 'None', 'windrose-towlines' );
	}
	return sprintf(
		/* translators: 1: what was chosen (for example "2 sites, 1 language group"), 2: number of sites in the end. */
		_nx(
			'%1$s (%2$d site)',
			'%1$s (%2$d sites)',
			count,
			'what was chosen and the number of sites in the end',
			'windrose-towlines'
		),
		parts.join( ', ' ),
		count
	);
}

/**
 * Picks sites by address, searching the network (WordPress searches the sites' domain and path); each suggestion
 * shows the site's address and, in brackets, its name.
 *
 * @param {Object}                    props          Props.
 * @param {string}                    props.label    Label.
 * @param {number[]}                  props.value    Site IDs.
 * @param {Object}                    props.known    Site ID => site row.
 * @param {(sites: Object[]) => void} props.onKnow   Adds site rows to the known ones.
 * @param {(ids: number[]) => void}   props.onChange New site IDs.
 * @return {Element} Field.
 */
function SitePicker( { label, value, known, onKnow, onChange } ) {
	const [ found, setFound ] = useState( [] );
	const name = ( site ) =>
		site.name ? `${ site.address } (${ site.name })` : site.address;
	const search = useCallback(
		( text ) => {
			apiFetch( {
				path: `${ PATH }/sites?search=${ encodeURIComponent( text ) }`,
			} )
				.then( ( sites ) => {
					onKnow( sites );
					setFound( sites );
				} )
				.catch( () => setFound( [] ) );
		},
		[ onKnow ]
	);
	useEffect( () => search( '' ), [ search ] );
	const byName = {};
	[ ...Object.values( known ), ...found ].forEach( ( site ) => {
		byName[ name( site ) ] = site.id;
		byName[ site.address ] = site.id;
	} );
	return (
		<FormTokenField
			__next40pxDefaultSize
			label={ label }
			value={ value.map( ( id ) =>
				known[ id ] ? name( known[ id ] ) : String( id )
			) }
			suggestions={ found.map( name ) }
			onInputChange={ search }
			onChange={ ( tokens ) =>
				onChange(
					tokens.map( ( token ) => byName[ token ] ).filter( Boolean )
				)
			}
			__experimentalShowHowTo={ false }
		/>
	);
}

/**
 * Chooses members: every site, chosen sites, language groups (Windrose Sabir), other groups (shared sites only).
 *
 * @param {Object}                    props          Props.
 * @param {string}                    props.title    Section title.
 * @param {string}                    props.help     Section help.
 * @param {Object}                    props.members  Members.
 * @param {Object}                    props.state    Screen state.
 * @param {Object[]}                  props.others   Other groups (for shared sites), or null.
 * @param {Object}                    props.known    Known sites.
 * @param {(sites: Object[]) => void} props.onKnow   Adds known sites.
 * @param {(members: Object) => void} props.onChange New members.
 * @return {Element} Fieldset.
 */
function Members( {
	title,
	help,
	members,
	state,
	others,
	known,
	onKnow,
	onChange,
} ) {
	const set = ( change ) => onChange( { ...members, ...change } );
	const languageNames = Object.fromEntries(
		state.languages.map( ( language ) => [ language.id, language.label ] )
	);
	const groupNames = Object.fromEntries(
		( others || [] ).map( ( group ) => [ group.id, group.label ] )
	);
	const idOf = ( names, label ) =>
		Number( Object.keys( names ).find( ( id ) => names[ id ] === label ) );
	return (
		<fieldset className="windrose-towlines-members">
			<legend>{ title }</legend>
			<p className="description">{ help }</p>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __( 'Every site of the network', 'windrose-towlines' ) }
				help={ __(
					'New sites join on their own.',
					'windrose-towlines'
				) }
				checked={ members.all }
				onChange={ ( all ) => set( { all } ) }
			/>
			{ ! members.all && (
				<>
					<SitePicker
						label={ __( 'Sites', 'windrose-towlines' ) }
						value={ members.sites }
						known={ known }
						onKnow={ onKnow }
						onChange={ ( sites ) => set( { sites } ) }
					/>
					{ config.sabir && state.languages.length > 0 && (
						<FormTokenField
							__next40pxDefaultSize
							label={ __(
								'Language groups (Windrose Sabir)',
								'windrose-towlines'
							) }
							value={ members.languages.map(
								( id ) => languageNames[ id ] || String( id )
							) }
							suggestions={ Object.values( languageNames ) }
							onChange={ ( tokens ) =>
								set( {
									languages: tokens
										.map( ( token ) =>
											idOf( languageNames, token )
										)
										.filter( Boolean ),
								} )
							}
							__experimentalExpandOnFocus
							__experimentalShowHowTo={ false }
						/>
					) }
					{ others && others.length > 0 && (
						<FormTokenField
							__next40pxDefaultSize
							label={ __(
								'Shared sites of other groups',
								'windrose-towlines'
							) }
							value={ members.groups.map(
								( id ) => groupNames[ id ] || String( id )
							) }
							suggestions={ Object.values( groupNames ) }
							onChange={ ( tokens ) =>
								set( {
									groups: tokens
										.map( ( token ) =>
											idOf( groupNames, token )
										)
										.filter( Boolean ),
								} )
							}
							__experimentalExpandOnFocus
							__experimentalShowHowTo={ false }
						/>
					) }
				</>
			) }
		</fieldset>
	);
}

/**
 * Adds or edits one group.
 *
 * @param {Object}                     props         Props.
 * @param {Object}                     props.group   Group (id 0 for a new one).
 * @param {Object}                     props.state   Screen state.
 * @param {Object}                     props.known   Known sites.
 * @param {(sites: Object[]) => void}  props.onKnow  Adds known sites.
 * @param {(group: Object) => Promise} props.onSave  Saves the edited group.
 * @param {() => void}                 props.onClose Closes.
 * @return {Element} Modal.
 */
function GroupModal( { group, state, known, onKnow, onSave, onClose } ) {
	const [ draft, setDraft ] = useState( group );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const set = ( change ) => setDraft( { ...draft, ...change } );
	const others = state.groups.filter( ( other ) => other.id !== group.id );
	const submit = ( event ) => {
		event.preventDefault();
		setBusy( true );
		setError( '' );
		onSave( draft ).catch( ( failure ) => {
			setBusy( false );
			setError(
				failure?.message ||
					__( 'The group could not be saved.', 'windrose-towlines' )
			);
		} );
	};
	return (
		<Modal
			title={
				group.id
					? __( 'Edit reading group', 'windrose-towlines' )
					: __( 'Add a reading group', 'windrose-towlines' )
			}
			onRequestClose={ onClose }
			size="large"
		>
			<form onSubmit={ submit } className="windrose-towlines-form">
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Name', 'windrose-towlines' ) }
					value={ draft.label }
					maxLength={ LABEL_MAX }
					required
					onChange={ ( label ) => set( { label } ) }
				/>
				<Members
					title={ __( 'Reading sites', 'windrose-towlines' ) }
					help={ __(
						'These sites may list the posts of the shared sites, in a Query Loop of Advanced Query Loop.',
						'windrose-towlines'
					) }
					members={ draft.readers }
					state={ state }
					others={ null }
					known={ known }
					onKnow={ onKnow }
					onChange={ ( readers ) => set( { readers } ) }
				/>
				<Members
					title={ __( 'Shared sites', 'windrose-towlines' ) }
					help={ __(
						'Their published posts can be listed by the reading sites. The posts stay on their sites; a click opens them there.',
						'windrose-towlines'
					) }
					members={ draft.sources }
					state={ state }
					others={ others }
					known={ known }
					onKnow={ onKnow }
					onChange={ ( sources ) => set( { sources } ) }
				/>
				<fieldset className="windrose-towlines-members">
					<legend>{ __( 'Post types', 'windrose-towlines' ) }</legend>
					{ state.postTypes.map( ( type ) => (
						<CheckboxControl
							__nextHasNoMarginBottom
							key={ type.name }
							label={ `${ type.label } (${ type.name })` }
							checked={ draft.post_types.includes( type.name ) }
							onChange={ ( checked ) =>
								set( {
									post_types: checked
										? [ ...draft.post_types, type.name ]
										: draft.post_types.filter(
												( name ) => name !== type.name
											),
								} )
							}
						/>
					) ) }
				</fieldset>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'RSS feed', 'windrose-towlines' ) }
					help={
						draft.id
							? sprintf(
									/* translators: %s: the end of a feed address, for example feed/towlines/3/. */
									__(
										'Each reading site offers the newest posts of the shared sites (excerpts only) at its address followed by %s.',
										'windrose-towlines'
									),
									state.feedPath.replace(
										'%d',
										String( draft.id )
									)
								)
							: __(
									'Each reading site offers the newest posts of the shared sites (excerpts only); the address is shown once the group is saved.',
									'windrose-towlines'
								)
					}
					checked={ !! draft.feed }
					onChange={ ( feed ) => set( { feed } ) }
				/>
				<div className="windrose-towlines-form__actions">
					<Button variant="tertiary" onClick={ onClose }>
						{ __( 'Cancel', 'windrose-towlines' ) }
					</Button>
					<Button
						variant="primary"
						type="submit"
						isBusy={ busy }
						disabled={ busy }
						accessibleWhenDisabled
					>
						{ __( 'Save', 'windrose-towlines' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

/**
 * Asks before a reading group is deleted: nothing changes until "Delete" is chosen.
 *
 * @param {Object}        props
 * @param {Object}        props.group    Group.
 * @param {() => Promise} props.onDelete Deletes the group.
 * @param {() => void}    props.onClose  Closes.
 * @return {Element} Dialog content.
 */
function DeleteModal( { group, onDelete, onClose } ) {
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const remove = () => {
		setBusy( true );
		setError( '' );
		onDelete()
			.then( onClose )
			.catch( ( failure ) => {
				const text =
					failure?.message ||
					__(
						'The group could not be deleted.',
						'windrose-towlines'
					);
				setBusy( false );
				setError( text );
				speak( text, 'assertive' );
			} );
	};
	return (
		<div className="windrose-towlines-form">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<p>
				{ sprintf(
					/* translators: %s: group name. */
					__(
						'Delete the reading group “%s”? Its reading sites no longer list the posts of its shared sites through this group, its RSS feed stops, and groups that read it lose its shared sites. The posts stay on their sites.',
						'windrose-towlines'
					),
					group.label
				) }
			</p>
			<div className="windrose-towlines-form__actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'windrose-towlines' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
					onClick={ remove }
				>
					{ __( 'Delete', 'windrose-towlines' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * The screen.
 *
 * @return {Element} Screen.
 */
function NetworkScreen() {
	const [ state, setState ] = useState( null );
	const [ known, setKnown ] = useState( {} );
	const [ view, setView ] = useState( DEFAULT_VIEW );
	const [ editing, setEditing ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const onKnow = useCallback(
		( sites ) =>
			setKnown( ( before ) => {
				const next = { ...before };
				sites.forEach( ( site ) => {
					next[ site.id ] = { ...next[ site.id ], ...site };
				} );
				return next;
			} ),
		[]
	);
	const receive = useCallback(
		( next ) => {
			setState( next );
			onKnow( Object.values( next.sites || {} ) );
		},
		[ onKnow ]
	);
	useEffect( () => {
		apiFetch( { path: `${ PATH }/groups` } )
			.then( receive )
			.catch( ( failure ) =>
				setNotice( { status: 'error', text: failure.message } )
			);
	}, [ receive ] );

	const tell = ( status, text ) => {
		setNotice( { status, text } );
		speak( text );
	};
	const saveGroups = ( groups, text ) =>
		apiFetch( {
			path: `${ PATH }/groups`,
			method: 'POST',
			data: { groups },
		} ).then( ( next ) => {
			receive( next );
			tell( 'success', text );
		} );

	const fields = useMemo(
		() => [
			{
				id: 'label',
				label: __( 'Name', 'windrose-towlines' ),
				enableHiding: false,
				enableGlobalSearch: true,
			},
			{
				id: 'readers',
				label: __( 'Reading sites', 'windrose-towlines' ),
				enableSorting: false,
				getValue: ( { item } ) =>
					summary(
						item.readers,
						state?.counts?.[ item.id ]?.readers || 0
					),
			},
			{
				id: 'sources',
				label: __( 'Shared sites', 'windrose-towlines' ),
				enableSorting: false,
				getValue: ( { item } ) =>
					summary(
						item.sources,
						state?.counts?.[ item.id ]?.sources || 0
					),
			},
			{
				id: 'post_types',
				label: __( 'Post types', 'windrose-towlines' ),
				enableSorting: false,
				getValue: ( { item } ) => item.post_types.join( ', ' ),
			},
			{
				id: 'feed',
				label: __( 'RSS feed', 'windrose-towlines' ),
				enableSorting: false,
				getValue: ( { item } ) =>
					item.feed
						? state.feedPath.replace( '%d', String( item.id ) )
						: __( 'Off', 'windrose-towlines' ),
			},
		],
		[ state ]
	);

	if ( ! state ) {
		return notice ? (
			<Notice status={ notice.status } isDismissible={ false }>
				{ notice.text }
			</Notice>
		) : (
			<Spinner />
		);
	}

	const actions = [
		{
			id: 'edit',
			label: __( 'Edit', 'windrose-towlines' ),
			isPrimary: true,
			callback: ( [ item ] ) => setEditing( item ),
		},
		{
			id: 'delete',
			label: __( 'Delete', 'windrose-towlines' ),
			isDestructive: true,
			modalHeader: __( 'Delete reading group', 'windrose-towlines' ),
			RenderModal: ( { items: [ item ], closeModal } ) => (
				<DeleteModal
					group={ item }
					onClose={ closeModal }
					onDelete={ () =>
						saveGroups(
							state.groups.filter(
								( group ) => group.id !== item.id
							),
							sprintf(
								/* translators: %s: group name. */
								__( '%s deleted.', 'windrose-towlines' ),
								item.label
							)
						)
					}
				/>
			),
		},
	];
	const { data, paginationInfo } = filterSortAndPaginate(
		state.groups,
		view,
		fields
	);
	const rebuild = () => {
		setBusy( true );
		apiFetch( { path: `${ PATH }/index/rebuild`, method: 'POST' } )
			.then( ( next ) => {
				receive( next );
				tell(
					'success',
					__( 'The index is being rebuilt.', 'windrose-towlines' )
				);
			} )
			.catch( ( failure ) => tell( 'error', failure.message ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<div className="windrose-towlines-screen">
			{ notice && (
				<Notice
					status={ notice.status }
					onRemove={ () => setNotice( null ) }
				>
					{ notice.text }
				</Notice>
			) }
			<Card>
				<CardHeader>
					<h2>{ __( 'Reading groups', 'windrose-towlines' ) }</h2>
					<Button
						variant="primary"
						onClick={ () => setEditing( EMPTY_GROUP ) }
					>
						{ __( 'Add a reading group', 'windrose-towlines' ) }
					</Button>
				</CardHeader>
				<CardBody>
					<p>
						{ __(
							'A reading group lets its reading sites list the posts of its shared sites. A site may be in several groups.',
							'windrose-towlines'
						) }
					</p>
					<DataViews
						data={ data }
						fields={ fields }
						view={ view }
						onChangeView={ setView }
						actions={ actions }
						paginationInfo={ paginationInfo }
						getItemId={ ( item ) => String( item.id ) }
						defaultLayouts={ { table: {} } }
						empty={ __(
							'No reading group yet.',
							'windrose-towlines'
						) }
					/>
				</CardBody>
			</Card>
			<Card>
				<CardHeader>
					<h2>{ __( 'Index', 'windrose-towlines' ) }</h2>
				</CardHeader>
				<CardBody>
					<p>
						{ sprintf(
							/* translators: %d: number of posts. */
							_n(
								'%d post of the shared sites is in the index.',
								'%d posts of the shared sites are in the index.',
								state.index.rows,
								'windrose-towlines'
							),
							state.index.rows
						) }{ ' ' }
						{ state.index.queued > 0 &&
							sprintf(
								/* translators: %d: number of sites. */
								_n(
									'%d site is still being added.',
									'%d sites are still being added.',
									state.index.queued,
									'windrose-towlines'
								),
								state.index.queued
							) }
					</p>
					<p className="description">
						{ __(
							'For each published post the index holds its site, ID, type, dates and the slugs of its terms, never its content. It follows every change on its own; rebuild it after changes made outside WordPress (for example a database import).',
							'windrose-towlines'
						) }
					</p>
					<Button
						variant="secondary"
						onClick={ rebuild }
						isBusy={ busy }
						disabled={ busy }
						accessibleWhenDisabled
					>
						{ __( 'Rebuild the index', 'windrose-towlines' ) }
					</Button>
				</CardBody>
			</Card>
			<Card>
				<CardHeader>
					<h2>
						{ __(
							'When the plugin is deleted',
							'windrose-towlines'
						) }
					</h2>
				</CardHeader>
				<CardBody>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Also delete the reading groups',
							'windrose-towlines'
						) }
						help={ __(
							'The index is always deleted with the plugin.',
							'windrose-towlines'
						) }
						checked={ state.deleteData }
						onChange={ ( deleteData ) =>
							apiFetch( {
								path: `${ PATH }/settings`,
								method: 'POST',
								data: { delete_data: deleteData },
							} )
								.then( ( next ) => {
									receive( next );
									tell(
										'success',
										__(
											'Settings saved.',
											'windrose-towlines'
										)
									);
								} )
								.catch( ( failure ) =>
									tell( 'error', failure.message )
								)
						}
					/>
				</CardBody>
			</Card>
			{ editing && (
				<GroupModal
					group={ editing }
					state={ state }
					known={ known }
					onKnow={ onKnow }
					onClose={ () => setEditing( null ) }
					onSave={ ( draft ) =>
						saveGroups(
							draft.id
								? state.groups.map( ( group ) =>
										group.id === draft.id ? draft : group
									)
								: [ ...state.groups, draft ],
							sprintf(
								/* translators: %s: group name. */
								__( '%s saved.', 'windrose-towlines' ),
								draft.label
							)
						).then( () => setEditing( null ) )
					}
				/>
			) }
		</div>
	);
}

const container = document.getElementById( 'windrose-towlines-network' );
if ( container ) {
	createRoot( container ).render( <NetworkScreen /> );
}
