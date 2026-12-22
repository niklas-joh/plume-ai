import { useState, useEffect, useRef, Fragment } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import { getErrorMessage } from './errors';
import DOMPurify from 'dompurify';
import NextSteps from './NextSteps';
import { buildFlowUrl, buildEditUrl } from './flowLinks';
import { findNextPost } from './nextPost';
import { statusLabel } from './PostStatusBadge';
import { toPlainText } from './toPlainText';

const PER_PAGE = 20;

/**
 * REST fields the table, cards, search, sorting, done panel and work areas read.
 * Asking only for these keeps content and excerpts, which WordPress renders for
 * every row, out of the list request.
 */
const BASE_FIELDS = [
	'id',
	'type',
	'status',
	'modified',
	'link',
	'title.rendered',
];

/**
 * Shared data table with tab filtering, search, and pagination.
 *
 * Fetches all published posts and pages on mount (all pages, not just the
 * first REST page) and merges them into a single sorted list. Consumer
 * provides tab definitions, an expandable work area component, and optional
 * extra column definitions.
 *
 * With `afterApply`, a finished post's row turns into a "done" panel of next
 * steps (the next post that needs the same work, a related screen for this
 * post, the editor) instead of just closing. `initialPostId` opens one post's
 * work area on load, on whichever list page it sits (deep links from other
 * screens).
 *
 * @param {Object}   props
 * @param {Array}    props.tabs            Tab definitions: `[{ id, label, filter }]` where `filter` is a predicate on a post object.
 * @param {Function} props.WorkArea        Component rendered in the expanded work-area row; receives `{ post, onClose, onUpdate, onDone }`.
 * @param {Array}    [props.columns]       Optional extra column definitions: `[{ label, render, className?, slot? }]`. `className` goes on the column's `<th>`; set the width in CSS. `slot` (`'thumb'` or `'meta'`, default `'meta'`) places the column in the cards layout and is ignored by the table.
 * @param {'table'|'cards'} [props.layout] `'table'` (default) lists posts in a table whose rows open a work area; `'cards'` lists full-width post cards that open their work area underneath.
 * @param {number}   [props.initialPostId] Post whose work area opens once the list has loaded; 0 for none.
 * @param {string[]} [props.fields]        Extra REST fields this screen reads, on top of the ones the list itself needs.
 * @param {Function} [props.preparePosts]  `async ( posts ) => posts`, run once on the merged list before it is shown.
 * @param {string}   [props.initialTab]    Id of the tab to show first (e.g. from a URL arg); an unknown id falls back to the first tab.
 * @param {Object}   [props.afterApply]    `{ message, needsWork, related? }`: the done-panel message, a `( post ) => boolean` for "needs this work", and an optional `{ screen, label }` link for the same post. Without it, finishing a post just closes its row.
 * @return {ReactElement}
 *
 * @example
 * <PostListTable
 *     tabs={ SEO_TABS }
 *     WorkArea={ SeoWorkArea }
 *     columns={ SEO_COLUMNS }
 *     fields={ SEO_FIELDS }
 *     initialPostId={ getPostIdFromLocation() }
 *     afterApply={ SEO_AFTER_APPLY }
 * />
 */
export default function PostListTable( {
	tabs,
	WorkArea,
	columns = [],
	initialPostId = 0,
	initialTab,
	afterApply,
	layout = 'table',
	fields,
	preparePosts,
} ) {
	const [ posts, setPosts ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const [ activeTab, setActiveTab ] = useState( () =>
		tabs.some( ( t ) => t.id === initialTab )
			? initialTab
			: ( tabs[ 0 ]?.id ?? 'all' )
	);
	const [ search, setSearch ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ expandedId, setExpandedId ] = useState( null );
	const [ doneId, setDoneId ] = useState( null );
	const [ deepLinkMissing, setDeepLinkMissing ] = useState( false );
	const [ focusTarget, setFocusTarget ] = useState( null ); // { id, kind: 'work' | 'done' }
	const [ announcement, setAnnouncement ] = useState( '' );

	useEffect( () => {
		const fetchAll = async () => {
			try {
				// Fetch all pages for a given post-type base path.
				// context=edit is required so WordPress includes fields
				// registered with schema context ['edit'], such as
				// plume_seo_status. Without it the default 'view' context
				// strips those fields and they arrive as undefined.
				const query = `per_page=100&context=edit&status=publish,draft,pending,future,private&_fields=${ [
					...BASE_FIELDS,
					...( fields ?? [] ),
				].join( ',' ) }`;
				const fetchAllPages = async ( base ) => {
					const firstResponse = await apiFetch( {
						path: `${ base }?${ query }&page=1`,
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
								path: `${ base }?${ query }&page=${ p }`,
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
				setPosts(
					preparePosts ? await preparePosts( merged ) : merged
				);
			} catch ( e ) {
				setError(
					getErrorMessage( e, __( 'Failed to load posts.', 'plume' ) )
				);
			} finally {
				setLoading( false );
			}
		};
		fetchAll();
		// Loads once on mount; `fields` and `preparePosts` are fixed for the life of a screen.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	useEffect( () => {
		if ( loading || ! initialPostId ) {
			return;
		}
		const firstTab = tabs[ 0 ];
		const list = posts.filter( firstTab?.filter ?? ( () => true ) );
		const index = list.findIndex( ( p ) => p.id === initialPostId );
		if ( index === -1 ) {
			setDeepLinkMissing( true );
			setAnnouncement(
				__(
					'The linked post could not be found in this list.',
					'plume'
				)
			);
			return;
		}
		setActiveTab( firstTab?.id ?? 'all' );
		setPage( Math.floor( index / PER_PAGE ) + 1 );
		setExpandedId( initialPostId );
		setFocusTarget( { id: initialPostId, kind: 'work' } );
		// Runs once, when the list first finishes loading; later tab, search or post changes must not re-open the linked row.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ loading ] );

	const handlePostUpdate = ( updatedFields ) => {
		setPosts( ( prev ) =>
			prev.map( ( p ) =>
				p.id === updatedFields.id ? { ...p, ...updatedFields } : p
			)
		);
	};

	const activeFilter =
		tabs.find( ( t ) => t.id === activeTab )?.filter ?? ( () => true );
	const matchesSearch = ( p ) =>
		p.title.rendered.toLowerCase().includes( search.toLowerCase() );
	const inView = ( p ) => activeFilter( p ) && matchesSearch( p );
	// The just-finished post stays listed even once it leaves the filter (it is
	// no longer "Missing", say), so its done panel does not vanish.
	const filtered = posts.filter( ( p ) => p.id === doneId || inView( p ) );

	// Count only posts still matching the filter: a pinned done row can linger
	// after leaving the filter and must not inflate the "of N" total or page count.
	const inViewCount = filtered.filter( inView ).length;
	const totalPages = Math.ceil( inViewCount / PER_PAGE );
	const visible = filtered.slice( ( page - 1 ) * PER_PAGE, page * PER_PAGE );

	const handleExpand = ( id ) => {
		setExpandedId( ( prev ) => ( prev === id ? null : id ) );
		setDoneId( null );
		setAnnouncement( '' );
	};

	const handleTabChange = ( id ) => {
		setActiveTab( id );
		setPage( 1 );
		setExpandedId( null );
		setDoneId( null );
		setAnnouncement( '' );
	};

	const handleSearch = ( e ) => {
		setSearch( e.target.value );
		setPage( 1 );
		setExpandedId( null );
		setDoneId( null );
		setAnnouncement( '' );
	};

	// Single source for the done-panel text, so the visible message and the
	// screen-reader announcement stay in sync whether or not a next post remains.
	const doneMessage = ( hasNext ) =>
		hasNext
			? afterApply.message
			: `${ afterApply.message } ${ __(
					'No other post in this view needs this.',
					'plume'
				) }`;

	const handleDone = ( id ) => {
		setExpandedId( null );
		if ( ! afterApply ) {
			return;
		}
		setDoneId( id );
		setFocusTarget( { id, kind: 'done' } );
		setAnnouncement( doneMessage( !! nextFor( id ) ) );
	};

	const goToNext = ( next ) => {
		// Index over the list as it renders once doneId is cleared (unpinned). The pinned done row
		// may have left the filter and would otherwise shift every later index by one, giving the wrong page at a boundary.
		const idx = posts
			.filter( inView )
			.findIndex( ( p ) => p.id === next.id );
		setDoneId( null );
		setAnnouncement( '' );
		setPage( Math.floor( idx / PER_PAGE ) + 1 );
		setExpandedId( next.id );
		setFocusTarget( { id: next.id, kind: 'work' } );
	};

	const nextFor = ( id ) =>
		afterApply
			? findNextPost(
					posts,
					id,
					( p ) => inView( p ) && afterApply.needsWork( p )
				)
			: null;

	const renderDone = ( post ) => {
		const next = nextFor( post.id );
		return (
			<NextSteps
				message={ doneMessage( !! next ) }
				steps={ [
					next && {
						key: 'next',
						label: __( 'Next post that needs this', 'plume' ),
						onClick: () => goToNext( next ),
						primary: true,
					},
					afterApply.related && {
						key: 'related',
						label: afterApply.related.label,
						href: buildFlowUrl(
							afterApply.related.screen,
							post.id,
							{
								postType: post.type,
							}
						),
					},
					{
						key: 'editor',
						label: __( 'Open in editor', 'plume' ),
						href: buildEditUrl( post.id ),
						newTab: true,
					},
				].filter( Boolean ) }
			/>
		);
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
			{ /* Always mounted and empty at first: a live region inserted together with its text is often not announced. */ }
			<div
				className="screen-reader-text"
				role="status"
				aria-live="polite"
			>
				{ announcement }
			</div>
			{ deepLinkMissing && (
				<p className="plume-list-notice">
					{ __(
						'The linked post could not be found in this list.',
						'plume'
					) }
				</p>
			) }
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

			{ 'cards' === layout ? (
				<>
					{ visible.length === 0 && (
						<p className="plume-post-cards__empty">
							{ __( 'No posts found.', 'plume' ) }
						</p>
					) }
					<ul className="plume-post-cards">
						{ visible.map( ( post ) => (
							<PostCard
								key={ post.id }
								post={ post }
								columns={ columns }
								expanded={ expandedId === post.id }
								onExpand={ () => handleExpand( post.id ) }
								onClose={ () => setExpandedId( null ) }
								onUpdate={ handlePostUpdate }
								onDone={ () => handleDone( post.id ) }
								done={ doneId === post.id }
								doneContent={
									doneId === post.id
										? renderDone( post )
										: null
								}
								focusKind={
									focusTarget?.id === post.id
										? focusTarget.kind
										: null
								}
								onFocused={ () => setFocusTarget( null ) }
								WorkArea={ WorkArea }
							/>
						) ) }
					</ul>
				</>
			) : (
				<table className="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th>{ __( 'Title', 'plume' ) }</th>
							<th className="plume-post-list__col--type">
								{ __( 'Type', 'plume' ) }
							</th>
							{ columns.map( ( col ) => (
								<th
									key={ col.label }
									className={ col.className }
								>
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
								onDone={ () => handleDone( post.id ) }
								done={ doneId === post.id }
								doneContent={
									doneId === post.id
										? renderDone( post )
										: null
								}
								focusKind={
									focusTarget?.id === post.id
										? focusTarget.kind
										: null
								}
								onFocused={ () => setFocusTarget( null ) }
								WorkArea={ WorkArea }
							/>
						) ) }
					</tbody>
				</table>
			) }

			{ totalPages > 1 && (
				<div className="plume-list-pagination">
					<span className="plume-list-count">
						{ sprintf(
							/* translators: 1: number of posts shown on this page, 2: total number of posts and pages. */
							_n(
								'Showing %1$d of %2$d post or page',
								'Showing %1$d of %2$d posts and pages',
								inViewCount,
								'plume'
							),
							visible.length,
							inViewCount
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
 * Single row in the post list table, with an optional expandable work area
 * and an optional done panel shown after the post was finished.
 *
 * Focus moves as described on useRowFocus.
 *
 * @param {Object}   props
 * @param {Object}   props.post        WordPress post object from the REST API.
 * @param {Array}    props.columns     Extra column definitions: `[{ label, render }]`.
 * @param {boolean}  props.expanded    Whether the work-area row is currently open.
 * @param {Function} props.onExpand    Called when the expand/collapse button is clicked.
 * @param {Function} props.onClose     Called to close the work-area row without expanding another.
 * @param {Function} props.onUpdate    Called with partial post fields after an in-row update.
 * @param {Function} props.onDone      Called by the work area after a successful apply.
 * @param {boolean}  props.done        Whether the done panel is shown for this post.
 * @param {?Element} props.doneContent Content of the done panel.
 * @param {?string}  props.focusKind   `'work'` or `'done'` when focus must move into this row, else null.
 * @param {Function} props.onFocused   Called once focus has moved, to clear the request.
 * @param {Function} props.WorkArea    Component to render in the expanded row.
 * @return {ReactElement}
 */
function PostRow( {
	post,
	columns,
	expanded,
	onExpand,
	onClose,
	onUpdate,
	onDone,
	done,
	doneContent,
	focusKind,
	onFocused,
	WorkArea,
} ) {
	const { workRef, doneRef } = useRowFocus( {
		focusKind,
		expanded,
		done,
		onFocused,
	} );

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
						<div
							className="plume-work-row__focus"
							ref={ workRef }
							tabIndex={ -1 }
							role="region"
							aria-label={ toPlainText( post.title.rendered ) }
						>
							<WorkArea
								post={ post }
								onClose={ onClose }
								onUpdate={ onUpdate }
								onDone={ onDone }
							/>
						</div>
					</td>
				</tr>
			) }
			{ done && ! expanded && (
				<tr className="plume-work-row plume-work-row--done">
					<td colSpan={ colSpan }>
						<div
							className="plume-work-row__done"
							ref={ doneRef }
							tabIndex={ -1 }
						>
							{ doneContent }
						</div>
					</td>
				</tr>
			) }
		</>
	);
}

/**
 * Moves focus into a row or card when the list asks for it.
 *
 * Focus follows the flow: it moves to the opened work area (after "Next" or a
 * deep link) and to the done panel's first action after an apply, because the
 * apply button that held focus has just unmounted.
 *
 * @param {Object}   args
 * @param {?string}  args.focusKind `'work'` or `'done'` when focus must move in, else null.
 * @param {boolean}  args.expanded  Whether the work area is open.
 * @param {boolean}  args.done      Whether the done panel is shown.
 * @param {Function} args.onFocused Called once focus has moved, to clear the request.
 * @return {{workRef: Object, doneRef: Object}} Refs for the work area and the done panel.
 */
function useRowFocus( { focusKind, expanded, done, onFocused } ) {
	const workRef = useRef( null );
	const doneRef = useRef( null );

	useEffect( () => {
		if ( focusKind === 'work' && expanded ) {
			// Optional call: jsdom has no scrollIntoView.
			workRef.current?.scrollIntoView?.( { block: 'nearest' } );
			workRef.current?.focus();
		} else if ( focusKind === 'done' && done ) {
			const target =
				doneRef.current?.querySelector( 'a[href], button' ) ??
				doneRef.current;
			target?.focus();
		} else {
			return;
		}
		onFocused();
		// onFocused is a new function on every render; the request is keyed on these three values.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ focusKind, expanded, done ] );

	return { workRef, doneRef };
}

/**
 * Full-width post card for the cards layout: a row with an optional thumbnail,
 * the title and meta line, and an Open button; the work area (or the done
 * panel) opens underneath inside the same list item.
 *
 * @param {Object}   props
 * @param {Object}   props.post        WordPress post object from the REST API.
 * @param {Array}    props.columns     Column definitions: `[{ label, render, slot? }]`; `slot: 'thumb'` columns sit beside the title, the rest after the status and date.
 * @param {boolean}  props.expanded    Whether the work area is open.
 * @param {Function} props.onExpand    Called when the Open/Close button is clicked.
 * @param {Function} props.onClose     Called to close the work area.
 * @param {Function} props.onUpdate    Called with partial post fields after an in-card update.
 * @param {Function} props.onDone      Called by the work area after a successful apply.
 * @param {boolean}  props.done        Whether the done panel is shown for this post.
 * @param {?Element} props.doneContent Content of the done panel.
 * @param {?string}  props.focusKind   `'work'` or `'done'` when focus must move into this card, else null.
 * @param {Function} props.onFocused   Called once focus has moved, to clear the request.
 * @param {Function} props.WorkArea    Component to render in the open card.
 * @return {ReactElement}
 */
function PostCard( {
	post,
	columns,
	expanded,
	onExpand,
	onClose,
	onUpdate,
	onDone,
	done,
	doneContent,
	focusKind,
	onFocused,
	WorkArea,
} ) {
	const { workRef, doneRef } = useRowFocus( {
		focusKind,
		expanded,
		done,
		onFocused,
	} );

	const title = toPlainText( post.title.rendered );
	const workId = `plume-work-${ post.id }`;
	const updated = new Date( post.modified ).toLocaleDateString(
		navigator.language,
		{
			day: 'numeric',
			month: 'short',
		}
	);
	const thumbColumns = columns.filter( ( col ) => 'thumb' === col.slot );
	const metaColumns = columns.filter( ( col ) => 'thumb' !== col.slot );

	return (
		<li className={ `plume-post-card${ expanded ? ' is-open' : '' }` }>
			<div className="plume-post-card__row">
				{ thumbColumns.length > 0 && (
					<div className="plume-post-card__thumb-slot">
						{ thumbColumns.map( ( col ) => (
							<Fragment key={ col.label }>
								{ col.render( post ) }
							</Fragment>
						) ) }
					</div>
				) }
				<div className="plume-post-card__text">
					<a
						className="plume-post-title-link"
						href={ post.link }
						target="_blank"
						rel="noopener noreferrer"
						dangerouslySetInnerHTML={ {
							__html: DOMPurify.sanitize( post.title.rendered ),
						} }
					/>
					<div className="plume-post-card__meta">
						<span>
							{ sprintf(
								/* translators: 1: post status, e.g. "Draft". 2: last-updated date. */
								__( '%1$s · %2$s', 'plume' ),
								statusLabel( post.status ),
								updated
							) }
						</span>
						{ metaColumns.map( ( col ) => (
							<Fragment key={ col.label }>
								{ col.render( post ) }
							</Fragment>
						) ) }
					</div>
				</div>
				<div className="plume-post-card__actions">
					{ expanded && (
						<a
							className="plume-action-link"
							href={ buildEditUrl( post.id ) }
							target="_blank"
							rel="noopener noreferrer"
						>
							{ __( 'Edit post →', 'plume' ) }{ ' ' }
							<span className="screen-reader-text">
								{ __( '(opens in a new tab)', 'plume' ) }
							</span>
						</a>
					) }
					<button
						type="button"
						className="button"
						aria-expanded={ expanded }
						aria-controls={ expanded ? workId : undefined }
						onClick={ onExpand }
					>
						{ expanded
							? __( 'Close', 'plume' )
							: __( 'Open', 'plume' ) }{ ' ' }
						<span className="screen-reader-text">
							{ expanded
								? sprintf(
										/* translators: %s: post title. */
										__( 'Close %s', 'plume' ),
										title
									)
								: sprintf(
										/* translators: %s: post title. */
										__( 'Open %s', 'plume' ),
										title
									) }
						</span>
					</button>
				</div>
			</div>
			{ expanded && (
				<div
					id={ workId }
					className="plume-work-row__focus plume-post-card__work"
					ref={ workRef }
					tabIndex={ -1 }
					role="region"
					aria-label={ title }
				>
					<WorkArea
						post={ post }
						onClose={ onClose }
						onUpdate={ onUpdate }
						onDone={ onDone }
					/>
				</div>
			) }
			{ done && ! expanded && (
				<div
					className="plume-work-row__done plume-post-card__work"
					ref={ doneRef }
					tabIndex={ -1 }
				>
					{ doneContent }
				</div>
			) }
		</li>
	);
}
