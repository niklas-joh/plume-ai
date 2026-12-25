import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	ExternalLink,
	Notice,
	Spinner,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import PageHeader from '../../shared/PageHeader';
import Screen from '../../shared/Screen';
import { getErrorMessage } from '../../shared/errors';
import { isSafeHref } from '../../shared/safeHref';
import { bringsNewFault } from './blockCheck';
import ChangeList from './ChangeList';
import PreviewFrame from './PreviewFrame';

/** Query key appended to the view URL to bust frame caches between rounds. */
const CACHE_BUST_KEY = 'plume_round';

/**
 * Why approving now would show the change to other people.
 *
 * @param {string} status Post status.
 * @return {?string} Warning, or null for a page nobody else sees yet.
 */
function liveWarning( status ) {
	return (
		{
			publish: __(
				'This page is live. Visitors see the change as soon as you approve it.',
				'plume'
			),
			private: __(
				'This page is private. People who can read it see the change as soon as you approve it.',
				'plume'
			),
			future: __(
				'This page is scheduled. It will be published with the change.',
				'plume'
			),
		}[ status ] ?? null
	);
}

/**
 * Two or more buttons of which one is pressed.
 *
 * @param {Object}   props
 * @param {string}   props.label    Name of the choice, for screen readers.
 * @param {Array}    props.options  `[ value, text ]` pairs.
 * @param {string}   props.value    Pressed value.
 * @param {Function} props.onChange Called with the value picked.
 * @return {ReactElement} The buttons.
 */
function Choice( { label, options, value, onChange } ) {
	return (
		<div className="plume-page-choice" role="group" aria-label={ label }>
			{ options.map( ( [ id, text ] ) => (
				<Button
					key={ id }
					size="compact"
					variant="secondary"
					isPressed={ value === id }
					onClick={ () => onChange( id ) }
				>
					{ text }
				</Button>
			) ) }
		</div>
	);
}

/**
 * The screen where a change to a page is seen, approved, dropped or undone.
 *
 * @param {Object} props
 * @param {number} props.postId   Page.
 * @param {string} props.changeId Waiting change, or empty.
 * @return {ReactElement} The screen.
 * @example
 * <PageViewApp postId={ 12 } changeId="a1b2c3d4" />
 */
export default function PageViewApp( { postId, changeId } ) {
	const [ page, setPage ] = useState( null );
	const [ change, setChange ] = useState( null );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ check, setCheck ] = useState( 'running' );
	const [ error, setError ] = useState( '' );
	const [ done, setDone ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ size, setSize ] = useState( () =>
		window.matchMedia?.( '(max-width: 600px)' ).matches ? 'phone' : 'laptop'
	);
	const [ side, setSide ] = useState( 'after' );
	// Makes the frame load the page again after it has been saved or put back.
	const [ round, setRound ] = useState( 0 );
	// The button pressed may be gone afterwards, so focus moves to what came of it.
	const outcome = useRef( null );

	useEffect( () => {
		if ( done || error ) {
			outcome.current?.focus();
		}
	}, [ done, error ] );

	const failed = ( e ) =>
		setError(
			getErrorMessage(
				e,
				__( 'Something went wrong. Please try again.', 'plume' )
			)
		);

	const loadPage = useCallback(
		() =>
			apiFetch( {
				path: `/plume/v1/pages/${ postId }/page-copies`,
			} ).then( setPage ),
		[ postId ]
	);

	useEffect( () => {
		const waiting = changeId
			? apiFetch( {
					path: `/plume/v1/page-edits/${ encodeURIComponent(
						changeId
					) }`,
				} ).then( ( found ) => {
					// The address names both; they have to agree.
					if ( found.post_id === postId ) {
						setChange( found );
					}
				} )
			: Promise.resolve();

		Promise.all( [
			loadPage(),
			// Switched off is said once, by the warning that comes with the page.
			waiting.catch( ( e ) => {
				if ( e?.code !== 'plume_page_switched_off' ) {
					failed( e );
				}
			} ),
		] )
			.catch( failed )
			.finally( () => setIsLoading( false ) );
	}, [ postId, changeId, loadPage ] );

	useEffect( () => {
		if ( ! change ) {
			return;
		}
		setCheck( 'running' );
		// After the screen has drawn, as reading a long page takes a moment.
		const timer = setTimeout( () => {
			try {
				setCheck(
					bringsNewFault( change.current, change.proposed )
						? 'fault'
						: 'ok'
				);
			} catch {
				setCheck( 'failed' );
			}
		}, 0 );
		return () => clearTimeout( timer );
	}, [ change ] );

	async function run( name, request, message ) {
		setBusy( name );
		setError( '' );
		try {
			const result = await apiFetch( request );
			setChange( null );
			setDone( { message, copyId: result?.copy_id ?? null } );
			setRound( ( n ) => n + 1 );
			await loadPage();
		} catch ( e ) {
			failed( e );
			// The server may have saved or refused for a reason the list shows.
			loadPage().catch( () => {} );
		} finally {
			setBusy( '' );
		}
	}

	const approve = () =>
		run(
			'approve',
			{
				path: `/plume/v1/page-edits/${ change.id }/apply`,
				method: 'POST',
			},
			__( 'Saved. The page now has the change.', 'plume' )
		);
	const discard = () =>
		run(
			'discard',
			{ path: `/plume/v1/page-edits/${ change.id }`, method: 'DELETE' },
			__( 'Discarded. Nothing on the page changed.', 'plume' )
		);
	const undo = ( copyId ) =>
		run(
			`undo-${ copyId }`,
			{
				path: `/plume/v1/pages/${ postId }/page-copies/${ copyId }/undo`,
				method: 'POST',
			},
			__( 'Undone. The page is back as it was before.', 'plume' )
		);

	const title = page?.title ?? '';
	let heading = __( 'Page changes', 'plume' );
	if ( page ) {
		heading = change
			? sprintf(
					/* translators: %s: title of a page. */
					__( 'Review changes to “%s”', 'plume' ),
					title
				)
			: sprintf(
					/* translators: %s: title of a page. */
					__( 'Page changes: “%s”', 'plume' ),
					title
				);
	}

	let frameUrl = page?.view_url ?? '';
	if ( change && side === 'after' ) {
		frameUrl = change.preview_url;
	} else if ( frameUrl && round ) {
		frameUrl = `${ frameUrl }&${ CACHE_BUST_KEY }=${ round }`;
	}

	const blocked = {
		fault: __(
			'The page would not open cleanly in the editor with this change, so it cannot be saved. Ask for the change again in other words, or make it in the editor.',
			'plume'
		),
		failed: __(
			'This screen could not check that the page will open cleanly in the editor, so the change cannot be saved here. Reload the screen to try again.',
			'plume'
		),
	}[ check ];

	const warnings = [
		page && ! page.enabled
			? __(
					'Changing pages from chat is switched off on this site. Earlier versions can still be put back.',
					'plume'
				)
			: null,
		change ? liveWarning( page?.status ) : null,
		change?.open_in_editor
			? __(
					'You have this page open in the editor, or had it open a moment ago. Copy any unsaved work there first, then reload that tab before you save in it.',
					'plume'
				)
			: null,
	].filter( Boolean );

	return (
		<Screen
			header={
				<PageHeader
					title={ heading }
					description={ __(
						'Only pages made in the WordPress editor (Gutenberg) for now.',
						'plume'
					) }
				/>
			}
		>
			<div
				ref={ outcome }
				className="plume-page-view__outcome"
				tabIndex={ -1 }
			>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ done && (
					<Notice status="success" isDismissible={ false }>
						<p>{ done.message }</p>
						{ done.copyId && (
							<Button
								variant="secondary"
								isBusy={ busy === `undo-${ done.copyId }` }
								disabled={ !! busy }
								accessibleWhenDisabled
								onClick={ () => undo( done.copyId ) }
							>
								{ __( 'Undo', 'plume' ) }
							</Button>
						) }
					</Notice>
				) }
			</div>
			{ warnings.map( ( warning ) => (
				<Notice
					key={ warning }
					status="warning"
					isDismissible={ false }
				>
					{ warning }
				</Notice>
			) ) }
			{ isLoading && <Spinner /> }
			{ ! isLoading && page && (
				<div className="plume-page-view">
					<div className="plume-page-view__preview">
						<div className="plume-page-view__toolbar">
							<Choice
								label={ __( 'Screen size', 'plume' ) }
								value={ size }
								onChange={ setSize }
								options={ [
									[ 'laptop', __( 'Laptop', 'plume' ) ],
									[ 'phone', __( 'Phone', 'plume' ) ],
								] }
							/>
							{ change && (
								<Choice
									label={ __( 'Version', 'plume' ) }
									value={ side }
									onChange={ setSide }
									options={ [
										[
											'after',
											__( 'With the change', 'plume' ),
										],
										[
											'now',
											__( 'As it is now', 'plume' ),
										],
									] }
								/>
							) }
							{ isSafeHref( frameUrl ) && (
								<ExternalLink href={ frameUrl }>
									{ __( 'Open in a new tab', 'plume' ) }
								</ExternalLink>
							) }
						</div>
						<PreviewFrame
							url={ frameUrl }
							size={ size }
							title={
								change && side === 'after'
									? __( 'The page with the change', 'plume' )
									: __( 'The page as it is now', 'plume' )
							}
						/>
					</div>
					<div className="plume-page-view__side">
						{ change && (
							<Card>
								<CardHeader>
									<h2>{ __( 'What changes', 'plume' ) }</h2>
								</CardHeader>
								<CardBody>
									<ChangeList changes={ change.changes } />
									{ check === 'running' && (
										<p role="status">
											<Spinner />
											{ __(
												'Checking that the page will open cleanly in the editor…',
												'plume'
											) }
										</p>
									) }
									{ blocked && (
										<Notice
											status="error"
											isDismissible={ false }
										>
											{ blocked }
										</Notice>
									) }
									<div className="plume-page-view__actions">
										<Button
											variant="primary"
											isBusy={ busy === 'approve' }
											disabled={
												check !== 'ok' ||
												!! busy ||
												! page.enabled
											}
											accessibleWhenDisabled
											onClick={ approve }
										>
											{ __(
												'Approve and save',
												'plume'
											) }
										</Button>
										<Button
											variant="tertiary"
											isBusy={ busy === 'discard' }
											disabled={ !! busy }
											accessibleWhenDisabled
											onClick={ discard }
										>
											{ __( 'Discard', 'plume' ) }
										</Button>
									</div>
								</CardBody>
							</Card>
						) }
						<Card>
							<CardHeader>
								<h2>{ __( 'Earlier versions', 'plume' ) }</h2>
							</CardHeader>
							<CardBody>
								{ page.copies.length === 0 ? (
									<p>
										{ __(
											'None yet. One is kept each time you approve a change.',
											'plume'
										) }
									</p>
								) : (
									<ul className="plume-page-copies">
										{ page.copies.map( ( copy ) => (
											<li key={ copy.id }>
												<span>
													{ sprintf(
														/* translators: 1: date and time, 2: name of a person. */
														__(
															'As it was before %1$s, changed by %2$s',
															'plume'
														),
														copy.created,
														copy.by
													) }
												</span>
												{ copy.can_undo && (
													<Button
														variant="secondary"
														size="compact"
														isBusy={
															busy ===
															`undo-${ copy.id }`
														}
														disabled={ !! busy }
														accessibleWhenDisabled
														onClick={ () =>
															undo( copy.id )
														}
													>
														{ __(
															'Undo',
															'plume'
														) }
													</Button>
												) }
											</li>
										) ) }
									</ul>
								) }
								{ page.copies.some(
									( copy ) => ! copy.can_undo
								) && (
									<p className="plume-page-view__hint">
										{ __(
											'Only a change that is still the last thing done to the page can be undone here. Older versions are in the page’s revisions.',
											'plume'
										) }
									</p>
								) }
								{ isSafeHref( page.edit_url ) && (
									<p>
										<a href={ page.edit_url }>
											{ __(
												'Edit this page in the WordPress editor',
												'plume'
											) }
										</a>
									</p>
								) }
							</CardBody>
						</Card>
					</div>
				</div>
			) }
		</Screen>
	);
}
