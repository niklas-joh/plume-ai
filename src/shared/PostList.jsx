import { useState, useEffect, useRef, Fragment } from '@wordpress/element';
import { Button, Notice, SearchControl, Spinner } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { getErrorMessage } from './errors';
import fetchAllPages from './fetchAllPages';
import DOMPurify from 'dompurify';
import NextSteps from './NextSteps';
import { buildFlowUrl, buildEditUrl } from './flowLinks';
import { findNextPost } from './nextPost';
import { statusLabel } from './PostStatusBadge';
import { toPlainText } from './toPlainText';

const PER_PAGE = 20;

/**
 * REST fields the rows, search, sorting, done panel and work areas read.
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
 * Shared post list with filters, search and paging.
 *
 * Fetches all posts, and pages for people who can edit them, on mount (every
 * REST page, not just the first) and merges them into one list, newest first.
 * The consumer provides filter definitions, the work area that opens under a
 * row, and optional extra columns.
 *
 * With `afterApply`, a finished post's row turns into a "done" panel of next
 * steps (the next post that needs the same work, a related screen for this
 * post, the editor) instead of just closing. `initialPostId` opens one post's
 * work area on load, on whichever list page it sits (deep links from other
 * screens).
 *
 * @param {Object}   props
 * @param {Array}    props.tabs            Filter definitions: `[{ id, label, filter }]` where `filter` is a predicate on a post object. The first one shows everything.
 * @param {Function} props.WorkArea        Component rendered under an open row; receives `{ post, onClose, onUpdate, onDone }`.
 * @param {Array}    [props.columns]       Optional extra column definitions: `[{ label, render, slot? }]`. `slot` (`'thumb'` or `'meta'`, default `'meta'`) places the column beside the title or on the status line.
 * @param {number}   [props.initialPostId] Post whose work area opens once the list has loaded; 0 for none.
 * @param {string[]} [props.fields]        Extra REST fields this screen reads, on top of the ones the list itself needs.
 * @param {Function} [props.preparePosts]  `async ( posts ) => posts`, run on the merged list before it is shown.
 * @param {Function} [props.notice]        `( { tab, posts } ) => element|null`, drawn between the filters and the list.
 * @param {string}   [props.initialTab]    Id of the filter to show first (e.g. from a URL arg); an unknown id falls back to the first.
 * @param {Object}   [props.afterApply]    `{ message, needsWork, related? }`: the done-panel message, a `( post ) => boolean` for "needs this work", and an optional `{ screen, label }` link for the same post. Without it, finishing a post just closes its row.
 * @return {ReactElement}
 *
 * @example
 * <PostList
 *     tabs={ SEO_TABS }
 *     WorkArea={ SeoWorkArea }
 *     columns={ SEO_COLUMNS }
 *     fields={ SEO_FIELDS }
 *     initialPostId={ getPostIdFromLocation() }
 *     afterApply={ SEO_AFTER_APPLY }
 * />
 */
export default function PostList( {
	tabs,
	WorkArea,
	columns = [],
	initialPostId = 0,
	initialTab,
	afterApply,
	fields,
	preparePosts,
	notice,
} ) {
	// REST bases to list. The server leaves out the types the person cannot
	// edit, because WordPress refuses those requests.
	const listTypes = window.plumeData?.listTypes ?? [ 'posts' ];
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

	const load = async () => {
		setLoading( true );
		setError( null );
		try {
			// context=edit is required so WordPress includes fields
			// registered with schema context ['edit'], such as
			// plume_seo_status. Without it the default 'view' context
			// strips those fields and they arrive as undefined.
			const query = `per_page=100&context=edit&status=publish,draft,pending,future,private&_fields=${ [
				...BASE_FIELDS,
				...( fields ?? [] ),
			].join( ',' ) }`;

			const lists = await Promise.all(
				listTypes.map( ( base ) =>
					fetchAllPages(
						( p ) => `/wp/v2/${ base }?${ query }&page=${ p }`
					)
				)
			);

			const merged = lists
				.flatMap( ( { items } ) => items )
				.sort(
					( a, b ) => new Date( b.modified ) - new Date( a.modified )
				);
			setPosts( preparePosts ? await preparePosts( merged ) : merged );
		} catch ( e ) {
			setError(
				getErrorMessage( e, __( 'Failed to load posts.', 'plume' ) )
			);
		} finally {
			setLoading( false );
		}
	};

	useEffect( () => {
		load();
		// Loads once on mount (and again from "Try again"); the props it reads are fixed for the life of a screen.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// "Try again" leaves the screen while loading, so focus is put back on
	// what replaces it rather than falling to the top of the page.
	const retried = useRef( false );
	const resultRef = useRef( null );
	const retry = () => {
		retried.current = true;
		load();
	};
	useEffect( () => {
		if ( ! loading && retried.current ) {
			retried.current = false;
			resultRef.current?.focus();
		}
	}, [ loading ] );

	const deepLinkHandled = useRef( false );

	useEffect( () => {
		// Waits for a load that worked, so "Try again" still opens the linked post.
		if ( loading || error || ! initialPostId || deepLinkHandled.current ) {
			return;
		}
		deepLinkHandled.current = true;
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
		// Runs once, when the list first loads; later tab, search or post changes must not re-open the linked row.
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
	// The open and the just-finished posts stay listed even once they leave the
	// filter (no longer "Missing", say), so neither the work area nor its done
	// panel vanishes under the person.
	const filtered = posts.filter(
		( p ) => p.id === doneId || p.id === expandedId || inView( p )
	);

	// Count only posts still matching the filter: a pinned row can linger
	// after leaving the filter and must not inflate the "of N" total or page count.
	const inViewCount = filtered.filter( inView ).length;
	const totalPages = Math.ceil( inViewCount / PER_PAGE );
	// Never past the last page, which can happen when a finished post leaves the filter.
	const currentPage = Math.min(
		page,
		Math.max( 1, Math.ceil( filtered.length / PER_PAGE ) )
	);
	const visible = filtered.slice(
		( currentPage - 1 ) * PER_PAGE,
		currentPage * PER_PAGE
	);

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

	const handleSearch = ( value ) => {
		setSearch( value );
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
				<Spinner />
				{ __( 'Loading posts…', 'plume' ) }
			</div>
		);
	}
	if ( error ) {
		return (
			<div ref={ resultRef } tabIndex="-1">
				<Notice
					status="error"
					isDismissible={ false }
					actions={ [
						{
							label: __( 'Try again', 'plume' ),
							onClick: retry,
							variant: 'secondary',
						},
					] }
				>
					{ error }
				</Notice>
			</div>
		);
	}

	const postsOnly = listTypes.length === 1 && listTypes[ 0 ] === 'posts';
	const searchLabel = postsOnly
		? __( 'Search posts', 'plume' )
		: __( 'Search posts and pages', 'plume' );
	const countText = postsOnly
		? /* translators: 1: number of posts shown on this page, 2: total number of posts. */
			_n(
				'Showing %1$d of %2$d post',
				'Showing %1$d of %2$d posts',
				inViewCount,
				'plume'
			)
		: /* translators: 1: number of posts and pages shown on this page, 2: total number of posts and pages. */
			_n(
				'Showing %1$d of %2$d post or page',
				'Showing %1$d of %2$d posts and pages',
				inViewCount,
				'plume'
			);

	return (
		<div className="plume-post-list" ref={ resultRef } tabIndex="-1">
			{ /* Always mounted and empty at first: a live region inserted together with its text is often not announced. */ }
			<div
				className="screen-reader-text"
				role="status"
				aria-live="polite"
			>
				{ announcement }
			</div>
			{ deepLinkMissing && (
				// Silent: the status region above already says it.
				<Notice
					status="warning"
					isDismissible={ false }
					spokenMessage={ null }
				>
					{ __(
						'The linked post could not be found in this list.',
						'plume'
					) }
				</Notice>
			) }
			{ posts.length > 0 && (
				<div className="plume-list-toolbar">
					<div
						className="plume-list-filters"
						role="group"
						aria-label={ __( 'Filter posts', 'plume' ) }
					>
						{ tabs.map( ( tab ) => (
							<Button
								key={ tab.id }
								size="compact"
								isPressed={ activeTab === tab.id }
								onClick={ () => handleTabChange( tab.id ) }
							>
								{ tab.label }
							</Button>
						) ) }
					</div>
					<SearchControl
						__nextHasNoMarginBottom
						className="plume-list-search"
						label={ searchLabel }
						placeholder={ searchLabel }
						value={ search }
						onChange={ handleSearch }
					/>
				</div>
			) }

			{ notice?.( { tab: activeTab, posts } ) }

			{ visible.length === 0 ? (
				<EmptyList
					hasPosts={ posts.length > 0 }
					hasSearch={ search !== '' }
					onClearSearch={ () => handleSearch( '' ) }
					onShowAll={ () => handleTabChange( tabs[ 0 ]?.id ) }
				/>
			) : (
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
								doneId === post.id ? renderDone( post ) : null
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
			) }

			{ totalPages > 1 && (
				<div className="plume-list-pagination">
					<span className="plume-list-count">
						{ sprintf( countText, visible.length, inViewCount ) }
					</span>
					<div className="plume-list-page-btns">
						<Button
							variant="secondary"
							size="compact"
							onClick={ () => setPage( currentPage - 1 ) }
							disabled={ currentPage === 1 }
							accessibleWhenDisabled
						>
							{ __( 'Previous', 'plume' ) }
						</Button>
						<Button
							variant="secondary"
							size="compact"
							onClick={ () => setPage( currentPage + 1 ) }
							disabled={ currentPage >= totalPages }
							accessibleWhenDisabled
						>
							{ __( 'Next', 'plume' ) }
						</Button>
					</div>
				</div>
			) }
		</div>
	);
}

/**
 * What an empty list says, always with a way on.
 *
 * @param {Object}   props
 * @param {boolean}  props.hasPosts      Whether the person has any post in this list at all.
 * @param {boolean}  props.hasSearch     Whether a search is narrowing the list.
 * @param {Function} props.onClearSearch Empties the search box.
 * @param {Function} props.onShowAll     Goes back to the first filter.
 * @return {ReactElement}
 */
function EmptyList( { hasPosts, hasSearch, onClearSearch, onShowAll } ) {
	const writeUrl = window.plumeData?.writeUrl;
	let message = __( 'Nothing to show here.', 'plume' );
	let action = (
		<Button variant="secondary" size="compact" onClick={ onShowAll }>
			{ __( 'Show all', 'plume' ) }
		</Button>
	);

	if ( ! hasPosts ) {
		message = __( 'You have no posts you can edit yet.', 'plume' );
		action = writeUrl ? (
			<Button variant="secondary" size="compact" href={ writeUrl }>
				{ __( 'Write a post', 'plume' ) }
			</Button>
		) : null;
	} else if ( hasSearch ) {
		message = __( 'Nothing matches your search.', 'plume' );
		action = (
			<Button
				variant="secondary"
				size="compact"
				onClick={ onClearSearch }
			>
				{ __( 'Clear search', 'plume' ) }
			</Button>
		);
	}

	return (
		<div className="plume-list-empty">
			<p>{ message }</p>
			{ action }
		</div>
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
 * The line under a title: what kind of post it is, its status and when it changed.
 *
 * @param {Object} post    WordPress post object from the REST API.
 * @param {string} updated Last-updated date, already formatted.
 * @return {string} For example "Page · Draft · 4 May".
 */
function rowMeta( post, updated ) {
	const status = statusLabel( post.status );
	if ( 'page' === post.type ) {
		/* translators: 1: post status, e.g. "Draft". 2: last-updated date. */
		return sprintf( __( 'Page · %1$s · %2$s', 'plume' ), status, updated );
	}
	/* translators: 1: post status, e.g. "Draft". 2: last-updated date. */
	return sprintf( __( '%1$s · %2$s', 'plume' ), status, updated );
}

/**
 * One post: a row with an optional thumbnail, the title and status line, and an
 * Open button. The work area (or the done panel) opens underneath, inside the
 * same list item.
 *
 * @param {Object}   props
 * @param {Object}   props.post        WordPress post object from the REST API.
 * @param {Array}    props.columns     Column definitions: `[{ label, render, slot? }]`; `slot: 'thumb'` columns sit beside the title, the rest after the status and date.
 * @param {boolean}  props.expanded    Whether the work area is open.
 * @param {Function} props.onExpand    Called when the Open/Close button is clicked.
 * @param {Function} props.onClose     Called to close the work area.
 * @param {Function} props.onUpdate    Called with partial post fields after an in-row update.
 * @param {Function} props.onDone      Called by the work area after a successful apply.
 * @param {boolean}  props.done        Whether the done panel is shown for this post.
 * @param {?Element} props.doneContent Content of the done panel.
 * @param {?string}  props.focusKind   `'work'` or `'done'` when focus must move into this row, else null.
 * @param {Function} props.onFocused   Called once focus has moved, to clear the request.
 * @param {Function} props.WorkArea    Component to render in the open row.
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
						<span>{ rowMeta( post, updated ) }</span>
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
							{ __( 'Edit post', 'plume' ) }{ ' ' }
							<span className="screen-reader-text">
								{ __( '(opens in a new tab)', 'plume' ) }
							</span>
						</a>
					) }
					<Button
						variant="secondary"
						size="compact"
						aria-expanded={ expanded }
						aria-controls={ expanded ? workId : undefined }
						label={
							expanded
								? sprintf(
										/* translators: %s: post title. */
										__( 'Close %s', 'plume' ),
										title
									)
								: sprintf(
										/* translators: %s: post title. */
										__( 'Open %s', 'plume' ),
										title
									)
						}
						onClick={ onExpand }
					>
						{ expanded
							? __( 'Close', 'plume' )
							: __( 'Open', 'plume' ) }
					</Button>
				</div>
			</div>
			{ expanded && (
				<div
					id={ workId }
					className="plume-post-card__work"
					ref={ workRef }
					tabIndex={ -1 }
					role="region"
					aria-label={ title }
				>
					{ /* Keyed, so a work area always starts from its own post's values. */ }
					<WorkArea
						key={ post.id }
						post={ post }
						onClose={ onClose }
						onUpdate={ onUpdate }
						onDone={ onDone }
					/>
				</div>
			) }
			{ done && ! expanded && (
				<div
					className="plume-post-card__done"
					ref={ doneRef }
					tabIndex={ -1 }
				>
					{ doneContent }
				</div>
			) }
		</li>
	);
}
