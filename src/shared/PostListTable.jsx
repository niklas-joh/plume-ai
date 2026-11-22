import { useState, useEffect } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import { getErrorMessage } from './errors';
import DOMPurify from 'dompurify';

const PER_PAGE = 20;

/**
 * Shared data table with tab filtering, search, and pagination.
 *
 * Fetches all published posts and pages on mount (all pages, not just the
 * first REST page) and merges them into a single sorted list. Consumer
 * provides tab definitions, an expandable work area component, and optional
 * extra column definitions.
 *
 * @param {Object}   props
 * @param {Array}    props.tabs      Tab definitions: `[{ id, label, filter }]` where `filter` is a predicate on a post object.
 * @param {Function} props.WorkArea  Component rendered in the expanded work-area row; receives `{ post, onClose, onUpdate }`.
 * @param {Array}    [props.columns] Optional extra column definitions: `[{ label, render, className? }]`. `className` goes on the column's `<th>`; set the width in CSS.
 * @return {ReactElement}
 *
 * @example
 * <PostListTable tabs={ SEO_TABS } WorkArea={ SeoWorkArea } columns={ SEO_COLUMNS } />
 */
export default function PostListTable( { tabs, WorkArea, columns = [] } ) {
	const [ posts, setPosts ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const [ activeTab, setActiveTab ] = useState( tabs[ 0 ]?.id ?? 'all' );
	const [ search, setSearch ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ expandedId, setExpandedId ] = useState( null );

	useEffect( () => {
		const fetchAll = async () => {
			try {
				// Fetch all pages for a given post-type base path.
				// context=edit is required so WordPress includes fields
				// registered with schema context ['edit'], such as
				// plume_seo_status. Without it the default 'view' context
				// strips those fields and they arrive as undefined.
				const fetchAllPages = async ( base ) => {
					const firstResponse = await apiFetch( {
						path: `${ base }?per_page=100&_embed=1&context=edit&status=publish,draft,pending,future,private&page=1`,
						parse: false,
					} );
					const firstData = await firstResponse.json();
					const totalPages = parseInt(
						firstResponse.headers.get( 'X-WP-TotalPages' ) ?? '1',
						10
					);

					if ( totalPages <= 1 ) {
						return firstData;
					}

					const remainingRequests = [];
					for ( let p = 2; p <= totalPages; p++ ) {
						remainingRequests.push(
							apiFetch( {
								path: `${ base }?per_page=100&_embed=1&context=edit&status=publish,draft,pending,future,private&page=${ p }`,
								parse: false,
							} ).then( ( r ) => r.json() )
						);
					}
					const remainingData =
						await Promise.all( remainingRequests );
					return [ firstData, ...remainingData ].flat();
				};

				const [ allPosts, allPages ] = await Promise.all( [
					fetchAllPages( '/wp/v2/posts' ),
					fetchAllPages( '/wp/v2/pages' ),
				] );

				const merged = [ ...allPosts, ...allPages ].sort(
					( a, b ) => new Date( b.modified ) - new Date( a.modified )
				);
				setPosts( merged );
			} catch ( e ) {
				setError(
					getErrorMessage( e, __( 'Failed to load posts.', 'plume' ) )
				);
			} finally {
				setLoading( false );
			}
		};
		fetchAll();
	}, [] );

	const handlePostUpdate = ( updatedFields ) => {
		setPosts( ( prev ) =>
			prev.map( ( p ) =>
				p.id === updatedFields.id ? { ...p, ...updatedFields } : p
			)
		);
	};

	const activeFilter =
		tabs.find( ( t ) => t.id === activeTab )?.filter ?? ( () => true );
	const filtered = posts
		.filter( activeFilter )
		.filter( ( p ) =>
			p.title.rendered.toLowerCase().includes( search.toLowerCase() )
		);

	const totalPages = Math.ceil( filtered.length / PER_PAGE );
	const visible = filtered.slice( ( page - 1 ) * PER_PAGE, page * PER_PAGE );

	const handleExpand = ( id ) => {
		setExpandedId( ( prev ) => ( prev === id ? null : id ) );
	};

	const handleTabChange = ( id ) => {
		setActiveTab( id );
		setPage( 1 );
		setExpandedId( null );
	};

	const handleSearch = ( e ) => {
		setSearch( e.target.value );
		setPage( 1 );
		setExpandedId( null );
	};

	if ( loading ) {
		return (
			<div className="plume-list-loading">
				{ __( 'Loading posts…', 'plume' ) }
			</div>
		);
	}
	if ( error ) {
		return (
			<div className="plume-list-error">
				{ sprintf(
					/* translators: %s: error message. */
					__( 'Error: %s', 'plume' ),
					error
				) }
			</div>
		);
	}

	return (
		<div className="plume-post-list">
			<div className="plume-list-toolbar">
				<div className="plume-list-tabs">
					{ tabs.map( ( tab ) => (
						<button
							key={ tab.id }
							className={ `plume-tab${
								activeTab === tab.id ? ' is-active' : ''
							}` }
							onClick={ () => handleTabChange( tab.id ) }
						>
							{ tab.label }
						</button>
					) ) }
				</div>
				<input
					type="search"
					className="plume-list-search"
					placeholder={ __( 'Search posts…', 'plume' ) }
					value={ search }
					onChange={ handleSearch }
				/>
			</div>

			<table className="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th>{ __( 'Title', 'plume' ) }</th>
						<th className="plume-post-list__col--type">
							{ __( 'Type', 'plume' ) }
						</th>
						{ columns.map( ( col ) => (
							<th key={ col.label } className={ col.className }>
								{ col.label }
							</th>
						) ) }
						<th className="plume-post-list__col--updated">
							{ __( 'Updated', 'plume' ) }
						</th>
						<th className="plume-post-list__col--actions"></th>
					</tr>
				</thead>
				<tbody>
					{ visible.length === 0 && (
						<tr>
							<td
								colSpan={ 4 + columns.length }
								style={ {
									textAlign: 'center',
									color: 'var(--color-text-muted)',
									padding: '20px',
								} }
							>
								{ __( 'No posts found.', 'plume' ) }
							</td>
						</tr>
					) }
					{ visible.map( ( post ) => (
						<PostRow
							key={ post.id }
							post={ post }
							columns={ columns }
							expanded={ expandedId === post.id }
							onExpand={ () => handleExpand( post.id ) }
							onClose={ () => setExpandedId( null ) }
							onUpdate={ handlePostUpdate }
							WorkArea={ WorkArea }
						/>
					) ) }
				</tbody>
			</table>

			{ totalPages > 1 && (
				<div className="plume-list-pagination">
					<span className="plume-list-count">
						{ sprintf(
							/* translators: 1: number of posts shown on this page, 2: total number of posts and pages. */
							_n(
								'Showing %1$d of %2$d post or page',
								'Showing %1$d of %2$d posts and pages',
								filtered.length,
								'plume'
							),
							visible.length,
							filtered.length
						) }
					</span>
					<div className="plume-list-page-btns">
						<button
							className="button"
							onClick={ () => setPage( ( p ) => p - 1 ) }
							disabled={ page === 1 }
						>
							{ __( '← Prev', 'plume' ) }
						</button>
						<button
							className="button"
							onClick={ () => setPage( ( p ) => p + 1 ) }
							disabled={ page === totalPages }
						>
							{ __( 'Next →', 'plume' ) }
						</button>
					</div>
				</div>
			) }
		</div>
	);
}

/**
 * Single row in the post list table, with an optional expandable work area.
 *
 * @param {Object}   props
 * @param {Object}   props.post      WordPress post object from the REST API.
 * @param {Array}    props.columns   Extra column definitions: `[{ label, render }]`.
 * @param {boolean}  props.expanded  Whether the work-area row is currently open.
 * @param {Function} props.onExpand  Called when the expand/collapse button is clicked.
 * @param {Function} props.onClose   Called to close the work-area row without expanding another.
 * @param {Function} props.onUpdate  Called with partial post fields after an in-row update.
 * @param {Function} props.WorkArea  Component to render in the expanded row.
 * @return {ReactElement}
 */
function PostRow( {
	post,
	columns,
	expanded,
	onExpand,
	onClose,
	onUpdate,
	WorkArea,
} ) {
	const colSpan = 4 + columns.length;
	const updated = new Date( post.modified ).toLocaleDateString(
		navigator.language,
		{
			day: 'numeric',
			month: 'short',
		}
	);

	return (
		<>
			<tr className={ expanded ? 'is-expanded' : '' }>
				<td>
					<a
						className="plume-post-title-link"
						href={ post.link }
						target="_blank"
						rel="noopener noreferrer"
						dangerouslySetInnerHTML={ {
							__html: DOMPurify.sanitize( post.title.rendered ),
						} }
					/>
				</td>
				<td>
					<span className="plume-type-badge">{ post.type }</span>
				</td>
				{ columns.map( ( col ) => (
					<td key={ col.label }>{ col.render( post ) }</td>
				) ) }
				<td>{ updated }</td>
				<td>
					<button
						className="button button-small"
						onClick={ onExpand }
					>
						{ expanded
							? __( '▲ Close', 'plume' )
							: __( 'Generate ▼', 'plume' ) }
					</button>
				</td>
			</tr>
			{ expanded && (
				<tr className="plume-work-row">
					<td colSpan={ colSpan }>
						<WorkArea
							post={ post }
							onClose={ onClose }
							onUpdate={ onUpdate }
						/>
					</td>
				</tr>
			) }
		</>
	);
}
