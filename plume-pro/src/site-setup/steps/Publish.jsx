import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, CheckboxControl } from '@wordpress/components';
import { address, SiteStage, Why } from '../parts';
import { framed } from './Check';

/**
 * Everything that changes when the site is published, and the one button.
 *
 * @param {Object}   props
 * @param {Object}   props.state     The set-up.
 * @param {Object}   props.busy      Requests running.
 * @param {string}   props.error     Message of the last failed request.
 * @param {Function} props.onPublish Called with `{ front, menu, sample_page, gaps_seen, hashes }`.
 * @param {Function} props.onBack    Back to the check.
 * @param {Function} props.onUndo    Opens "Put everything back".
 * @return {ReactElement} Both sides.
 */
export default function Publish( {
	state,
	busy,
	error,
	onPublish,
	onBack,
	onUndo,
} ) {
	const [ front, setFront ] = useState( !! state.front?.ticked );
	const [ menu, setMenu ] = useState( !! state.menu?.ticked );
	const [ sample, setSample ] = useState( state.sample_page.ticked );
	const [ seen, setSeen ] = useState( false );
	const [ shown, setShown ] = useState( '' );

	const pages = state.pages.filter(
		( page ) => page.wanted && 'written' === page.state
	);
	const gaps = pages.filter( ( page ) => page.to_check.length );
	const missing = new Map();
	gaps.forEach( ( page ) =>
		page.to_check.forEach( ( { label } ) =>
			missing.set(
				label,
				( missing.get( label ) ?? new Set() ).add( page.title )
			)
		)
	);
	// Links between the new pages are Plume's own. Any other address, and every
	// email address and phone number, is for the person to read.
	const own = state.pages
		.filter( ( page ) => page.path )
		.map( ( page ) => address( page.path )?.href );
	const inSet = ( url ) =>
		/^\/plume-page-[^/]+\/$/.test( url ) ||
		own.includes( address( url )?.href ?? url );
	const linked = pages
		.map( ( page ) => ( {
			...page,
			shown: [
				...page.contacts,
				...page.links.filter( ( link ) => ! inSet( link.url ) ),
			],
		} ) )
		.filter( ( page ) => page.shown.length );
	// Published by an earlier press, or by the person in WordPress.
	const live = [
		...new Set(
			[
				...( state.record?.pages ?? [] ).filter( ( one ) => one.live ),
				...pages.filter( ( one ) => one.live ),
			].map( ( one ) => one.title )
		),
	];
	const titles = pages
		.filter( ( page ) => ! live.includes( page.title ) )
		.map( ( page ) => page.title )
		.join( ', ' );
	const menuNote =
		'adds' === state.menu?.status
			? ! state.can.menu &&
				__(
					'An administrator can add the pages to your menu.',
					'plume-pro'
				)
			: state.menu?.reason;

	const publish = () =>
		onPublish( {
			hashes: Object.fromEntries(
				pages.map( ( page ) => [ page.name, page.hash ] )
			),
			front,
			menu,
			sample_page: sample,
			gaps_seen: seen,
		} );

	return (
		<>
			<section className="plume-setup__panel">
				<h1 tabIndex={ -1 }>
					{ __( 'What changes when you publish', 'plume-pro' ) }
				</h1>
				<ul className="plume-setup-rows">
					{ titles && (
						<li>
							<span className="plume-setup-rows__text">
								<b>{ titles }</b>
								<small>
									{ __( 'These pages go live', 'plume-pro' ) }
								</small>
							</span>
						</li>
					) }
					{ live.length > 0 && (
						<li>
							<span className="plume-setup-rows__text">
								<b>{ live.join( ', ' ) }</b>
								<small>
									{ __( 'Already live', 'plume-pro' ) }
								</small>
							</span>
						</li>
					) }
					{ state.front?.offer && (
						<li>
							<CheckboxControl
								__nextHasNoMarginBottom
								className="plume-setup-rows__text"
								label={ __(
									'Make Home your front page',
									'plume-pro'
								) }
								help={ state.front.warning || undefined }
								checked={ front }
								onChange={ setFront }
							/>
						</li>
					) }
					{ state.front && ! state.can.front && (
						<li>
							<span className="plume-setup-rows__text">
								<small>
									{ __(
										'An administrator can make Home your front page.',
										'plume-pro'
									) }
								</small>
							</span>
						</li>
					) }
					{ 'adds' === state.menu?.status && state.can.menu && (
						<li>
							<CheckboxControl
								__nextHasNoMarginBottom
								className="plume-setup-rows__text"
								label={ __(
									'Add the new pages to your menu',
									'plume-pro'
								) }
								checked={ menu }
								onChange={ setMenu }
							/>
						</li>
					) }
					{ menuNote && (
						<li>
							<span className="plume-setup-rows__text">
								<small>{ menuNote }</small>
							</span>
							{ state.menu.url && (
								<Button
									variant="link"
									href={ state.menu.url }
									target="_blank"
								>
									{ __( 'Open the menu', 'plume-pro' ) }
								</Button>
							) }
						</li>
					) }
					{ state.sample_page.offer && (
						<li>
							<CheckboxControl
								__nextHasNoMarginBottom
								className="plume-setup-rows__text"
								label={ __(
									'Take Sample Page offline',
									'plume-pro'
								) }
								checked={ sample }
								onChange={ setSample }
							/>
						</li>
					) }
				</ul>
				{ linked.length > 0 && (
					<>
						<h2>
							{ __( 'Links and contact details', 'plume-pro' ) }
						</h2>
						<ul className="plume-setup-links">
							{ linked.map( ( page ) => (
								<li key={ page.name }>
									<b>{ page.title }</b>
									{ page.shown.map( ( link, index ) => (
										<span key={ index }>
											{ sprintf(
												/* translators: 1: words of a link, 2: where it goes. */
												__( '%1$s: %2$s', 'plume-pro' ),
												link.words,
												link.url
											) }
										</span>
									) ) }
								</li>
							) ) }
						</ul>
					</>
				) }
				{ gaps.length > 0 && (
					<>
						<h2>{ __( 'Still to fill in', 'plume-pro' ) }</h2>
						<ul className="plume-setup-links">
							{ [ ...missing ].map( ( [ label, on ] ) => (
								<li key={ label }>
									<b>{ label }</b>
									<span>{ [ ...on ].join( ', ' ) }</span>
								</li>
							) ) }
						</ul>
					</>
				) }
				{ state.record?.done && (
					<p>
						{ __(
							'Publishing again replaces what “Put everything back” can undo.',
							'plume-pro'
						) }
					</p>
				) }
				<Why refusal={ state.refusal } error={ error } />
				<div className="plume-setup__foot">
					{ gaps.length > 0 && (
						<CheckboxControl
							__nextHasNoMarginBottom
							className="plume-setup__seen"
							label={ __(
								'Publish with these gaps',
								'plume-pro'
							) }
							checked={ seen }
							onChange={ setSeen }
						/>
					) }
					<Button
						__next40pxDefaultSize
						variant="primary"
						isBusy={ busy.publish }
						disabled={
							! state.can.publish || ( gaps.length > 0 && ! seen )
						}
						accessibleWhenDisabled
						onClick={ publish }
					>
						{ busy.publish
							? __( 'Publishing…', 'plume-pro' )
							: __( 'Publish my site', 'plume-pro' ) }
					</Button>
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={ onBack }
					>
						{ __( 'Back', 'plume-pro' ) }
					</Button>
					{ state.record && state.can.undo && (
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							onClick={ onUndo }
						>
							{ __( 'Put everything back', 'plume-pro' ) }
						</Button>
					) }
				</div>
			</section>
			<SiteStage
				pages={ framed( state ) }
				shown={ shown }
				onShow={ setShown }
				sameOrigin={ state.frame_same_origin }
			/>
		</>
	);
}
