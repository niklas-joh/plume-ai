import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Spinner } from '@wordpress/components';
import { Shape, SiteStage, Why } from '../parts';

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
} ) {
	const [ shown, setShown ] = useState( '' );
	const pages = framed( state );
	const rows = state.pages.filter( ( page ) => page.wanted );
	const drawing = busy.drafts;
	const current = pages.find( ( page ) => page.name === shown ) ?? pages[ 0 ];
	const written = rows.filter( ( page ) => 'written' === page.state );
	// One row for each detail, with the pages that miss it.
	const details = new Map();
	written.forEach( ( page ) =>
		page.to_check.forEach( ( { label } ) =>
			details.set(
				label,
				( details.get( label ) ?? new Set() ).add( page )
			)
		)
	);
	// The editor is offered once, beside the page the frame shows.
	const openAt = [ ...details.keys() ].find( ( label ) =>
		[ ...details.get( label ) ].some(
			( page ) => page.name === current?.name
		)
	);
	const open = ( page ) =>
		page?.edit_url && (
			<Button
				variant="link"
				href={ page.edit_url }
				target="_blank"
				aria-label={ sprintf(
					/* translators: %s: page title. */
					__( 'Open page: %s', 'plume-pro' ),
					page.title
				) }
			>
				{ __( 'Open page', 'plume-pro' ) }
			</Button>
		);

	return (
		<>
			<section className="plume-setup__panel">
				<h1 tabIndex={ -1 }>
					{ __( 'Walk through your site', 'plume-pro' ) }
				</h1>
				<ul className="plume-setup-rows">
					{ [ ...details ].map( ( [ label, missing ] ) => (
						<li key={ label }>
							<span className="plume-setup-rows__text">
								<b>{ label }</b>
								<span className="plume-setup-rows__pages">
									{ [ ...missing ].map( ( page ) => (
										<Button
											key={ page.name }
											variant="link"
											aria-current={
												page.name === current?.name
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
							{ label === openAt &&
								open(
									written.find(
										( page ) => page.name === current.name
									)
								) }
						</li>
					) ) }
					{ rows
						.filter( ( page ) => 'written' !== page.state )
						.map( ( page ) => (
							<li key={ page.name }>
								<span className="plume-setup-rows__text">
									<b>{ page.title }</b>
									<small>
										{ __(
											'Not written, so it is not published',
											'plume-pro'
										) }
									</small>
								</span>
							</li>
						) ) }
					{ written
						.filter( ( page ) => page.edited )
						.map( ( page ) => (
							<li key={ page.name }>
								<span className="plume-setup-rows__text">
									<b>{ page.title }</b>
									<small>
										{ __(
											'Changed by you, so it is left as it is',
											'plume-pro'
										) }
									</small>
								</span>
								{ open( page ) }
							</li>
						) ) }
					{ state.footer_examples && footerUrl && (
						<li>
							<span className="plume-setup-rows__text">
								<b>
									{ __( 'Look at your footer', 'plume-pro' ) }
								</b>
								<small>
									{ __(
										'It still has your theme’s example links',
										'plume-pro'
									) }
								</small>
							</span>
							<Button
								variant="link"
								href={ footerUrl }
								target="_blank"
							>
								{ __( 'Open', 'plume-pro' ) }
							</Button>
						</li>
					) }
				</ul>
				<Why refusal={ state.refusal } error={ error } />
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
					{ ! drawing && ! state.drafts_stale && (
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ onNext }
						>
							{ __( 'Get ready to publish', 'plume-pro' ) }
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
