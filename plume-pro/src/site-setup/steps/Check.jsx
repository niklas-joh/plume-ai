import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Spinner, TextControl } from '@wordpress/components';
import {
	Cost,
	isVersion,
	missingDetails,
	OpenPage,
	Row,
	Shape,
	SiteStage,
	Why,
} from '../parts';

/**
 * The pages of the set as they are drawn, for the frames.
 *
 * @param {Object} state The set-up.
 * @return {Array} Those with a draft.
 */
export const framed = ( state ) =>
	state.pages
		.filter( ( page ) => page.wanted && page.frame_url && page.hash )
		.map( ( page ) => ( {
			name: page.name,
			title: page.title,
			url: page.frame_url,
			openUrl: page.open_url,
			path: page.path,
			hash: page.hash,
			today: page.today_url,
		} ) );

/**
 * What is left to fill in, with the real pages beside it.
 *
 * @param {Object}   props
 * @param {Object}   props.state     The set-up.
 * @param {Object}   props.busy      Requests running.
 * @param {string}   props.error     Message of the last failed request.
 * @param {string}   props.footerUrl WordPress's editor for the footer, '' without the right.
 * @param {Function} props.onNext    On to publishing.
 * @param {Function} props.onDesign  Back to the designs.
 * @param {Function} props.onRedraw  Draws the drafts.
 * @param {Object}   props.writing   From useWriting().
 * @param {Function} props.choose    Sends choices.
 * @param {Function} props.send      From useSetup().
 * @param {Function} props.onPages   Back to the pages.
 * @return {ReactElement} Both sides.
 */
export default function Check( {
	state,
	busy,
	error,
	footerUrl,
	onNext,
	onDesign,
	onRedraw,
	writing,
	choose,
	send,
	onPages,
} ) {
	const [ shown, setShown ] = useState( '' );
	const panel = useRef();
	// Saving a detail or leaving a page takes away what was pressed.
	useEffect( () => {
		const { activeElement, body } = panel.current.ownerDocument;
		if ( activeElement === body ) {
			panel.current.querySelector( 'h1' ).focus();
		}
	}, [ state.version ] );
	const pages = framed( state );
	const rows = state.pages.filter( ( page ) => page.wanted );
	const drawing = busy.drafts;
	const current = pages.find( ( page ) => page.name === shown ) ?? pages[ 0 ];
	const written = rows.filter( ( page ) => 'written' === page.state );
	// One row for each detail, with the pages that miss it.
	const details = missingDetails( written );
	// The editor is offered once, beside the page the frame shows.
	const openAt = [ ...details.keys() ].find( ( label ) =>
		[ ...details.get( label ) ].some(
			( page ) => page.name === current?.name && ! isVersion( page )
		)
	);
	const versions = written.filter( isVersion );
	const active = writing.queue.length > 0 && ! writing.halt;
	// A new version with something left to see to cannot be published.
	const waits = versions.some(
		( page ) => page.to_check.length || page.edited || page.problem
	);
	// One that was locked or refused has not been drawn. One that misses a detail
	// is drawn once the detail is saved.
	const undrawn = versions.some(
		( page ) => page.hash.startsWith( 'undrawn-' ) && ! page.to_check.length
	);
	const costs = versions.map( ( page ) => page.cost ).filter( Boolean );
	const leave = ( page ) => (
		<Button
			variant="link"
			aria-label={ sprintf(
				/* translators: %s: page title. */
				__( 'Leave as it is: %s', 'plume-pro' ),
				page.title
			) }
			onClick={ () => choose( { pages: { [ page.name ]: false } } ) }
		>
			{ __( 'Leave as it is', 'plume-pro' ) }
		</Button>
	);
	return (
		<>
			<section className="plume-setup__panel" ref={ panel }>
				<h1 tabIndex={ -1 }>
					{ __( 'Walk through your site', 'plume-pro' ) }
				</h1>
				<ul className="plume-setup-rows">
					{ [ ...details ].map( ( [ label, missing ] ) => {
						const asked = [ ...missing ].filter( isVersion );
						// New versions are named under the box, so they are not listed again.
						const others = [ ...missing ].filter(
							( page ) => ! isVersion( page )
						);
						return (
							<li key={ label }>
								{ asked.length > 0 && (
									<Detail
										label={ label }
										pages={ asked }
										state={ state }
										send={ send }
										busy={ busy.details }
										leave={ leave }
									/>
								) }
								{ others.length > 0 && (
									<span className="plume-setup-rows__text">
										{ ! asked.length && <b>{ label }</b> }
										<span className="plume-setup-rows__pages">
											{ others.map( ( page ) => (
												<Button
													key={ page.name }
													variant="link"
													aria-current={
														page.name ===
														current?.name
															? 'page'
															: undefined
													}
													onClick={ () =>
														setShown( page.name )
													}
												>
													{ page.title }
												</Button>
											) ) }
										</span>
									</span>
								) }
								{ label === openAt && (
									<OpenPage
										page={ written.find(
											( page ) =>
												page.name === current.name
										) }
									/>
								) }
							</li>
						);
					} ) }
					{ versions.map( ( page ) => (
						<li key={ page.name }>
							<span className="plume-setup-rows__text">
								<Button
									variant="link"
									aria-current={
										page.name === current?.name
											? 'page'
											: undefined
									}
									onClick={ () => setShown( page.name ) }
								>
									{ page.title }
								</Button>
								{ page.edited && (
									<small>
										{ sprintf(
											/* translators: %s: page title. */
											__(
												'%s has changed since Plume wrote it.',
												'plume-pro'
											),
											page.title
										) }
									</small>
								) }
								{ page.problem && (
									<small>{ page.problem }</small>
								) }
							</span>
							{ state.can.write && (
								<Button
									variant="link"
									disabled={ active || !! writing.current }
									accessibleWhenDisabled
									aria-label={ sprintf(
										/* translators: %s: page title. */
										__( 'Write %s again', 'plume-pro' ),
										page.title
									) }
									onClick={ () =>
										writing.write(
											page.name,
											true,
											page.hash
										)
									}
								>
									{ writing.current === page.name
										? __( 'Writing…', 'plume-pro' )
										: __( 'Write again', 'plume-pro' ) }
								</Button>
							) }
							{ ( page.edited || page.problem ) && leave( page ) }
						</li>
					) ) }
					{ rows
						.filter( ( page ) => 'written' !== page.state )
						.map( ( page ) => (
							<Row
								key={ page.name }
								title={ page.title }
								note={ __(
									'Not written, so it is not published',
									'plume-pro'
								) }
							/>
						) ) }
					{ written
						.filter(
							( page ) => page.edited && ! isVersion( page )
						)
						.map( ( page ) => (
							<Row
								key={ page.name }
								title={ page.title }
								note={ __(
									'Changed by you, so it is left as it is',
									'plume-pro'
								) }
							>
								<OpenPage page={ page } />
							</Row>
						) ) }
					{ state.footer_examples && footerUrl && (
						<Row
							title={ __( 'Look at your footer', 'plume-pro' ) }
							note={ __(
								'It still has your theme’s example links',
								'plume-pro'
							) }
						>
							<Button
								variant="link"
								href={ footerUrl }
								target="_blank"
							>
								{ __( 'Open', 'plume-pro' ) }
							</Button>
						</Row>
					) }
				</ul>
				{ costs.length > 0 && state.can.write && (
					<Cost
						state={ state }
						estimate={ {
							low: Math.min(
								...costs.map( ( cost ) => cost.low )
							),
							high: Math.max(
								...costs.map( ( cost ) => cost.high )
							),
						} }
						each
					/>
				) }
				<Why
					refusal={ writing.halt ?? state.refusal }
					error={ error }
				/>
				<div className="plume-setup__foot">
					{ drawing && (
						<p role="status">
							<Spinner />
							{ __( 'Drawing your pages…', 'plume-pro' ) }
						</p>
					) }
					{ ! drawing && state.drafts_stale && (
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ onRedraw }
						>
							{ __( 'Draw my pages', 'plume-pro' ) }
						</Button>
					) }
					{ ! drawing && ! state.drafts_stale && undrawn && (
						<Button
							__next40pxDefaultSize
							variant="secondary"
							onClick={ onRedraw }
						>
							{ __( 'Draw my pages', 'plume-pro' ) }
						</Button>
					) }
					{ ! drawing &&
						! state.drafts_stale &&
						!! written.length && (
							<Button
								__next40pxDefaultSize
								variant="primary"
								disabled={ waits }
								accessibleWhenDisabled
								onClick={ onNext }
							>
								{ __( 'Get ready to publish', 'plume-pro' ) }
							</Button>
						) }
					{ ! drawing && ! written.length && (
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ onPages }
						>
							{ __( 'Back', 'plume-pro' ) }
						</Button>
					) }
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={ onDesign }
					>
						{ __( 'Change the design', 'plume-pro' ) }
					</Button>
				</div>
			</section>
			{ pages.length ? (
				<SiteStage
					pages={ pages }
					shown={ current.name }
					onShow={ setShown }
					sameOrigin={ state.frame_same_origin }
				/>
			) : (
				<section className="plume-setup__stage">
					<div className="plume-setup__view">
						<Shape />
					</div>
				</section>
			) }
		</>
	);
}

/**
 * A detail the new versions miss: the box it is typed in, and for each page the
 * other way on.
 *
 * @param {Object}   props
 * @param {string}   props.label What is missing, such as "Phone number".
 * @param {Array}    props.pages New versions that miss it.
 * @param {Object}   props.state The set-up.
 * @param {Function} props.send  From useSetup().
 * @param {boolean}  props.busy  Whether it is being saved.
 * @param {Function} props.leave Draws "Leave as it is" for a page.
 * @return {ReactElement} The box.
 */
function Detail( { label, pages, state, send, busy, leave } ) {
	const [ value, setValue ] = useState( '' );
	return (
		<form
			className="plume-setup-detail"
			onSubmit={ ( event ) => {
				event.preventDefault();
				send( 'details', {
					path: `/pages/${ pages[ 0 ].name }/details`,
					data: {
						version: state.version,
						details: { [ label ]: value },
					},
				} );
			} }
		>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				className="plume-setup-field"
				label={ label }
				maxLength={ 200 }
				value={ value }
				onChange={ setValue }
			/>
			<Button
				__next40pxDefaultSize
				variant="secondary"
				type="submit"
				disabled={ ! value.trim() }
				accessibleWhenDisabled
				isBusy={ busy }
			>
				{ __( 'Save', 'plume-pro' ) }
			</Button>
			{ pages.map( ( page ) => (
				<p key={ page.name } className="plume-setup-detail__or">
					{ sprintf(
						/* translators: 1: what is missing, such as Phone number. 2: page title. */
						__(
							'Fill in %1$s, or leave %2$s as it is.',
							'plume-pro'
						),
						label,
						page.title
					) }{ ' ' }
					{ leave( page ) }
				</p>
			) ) }
		</form>
	);
}
