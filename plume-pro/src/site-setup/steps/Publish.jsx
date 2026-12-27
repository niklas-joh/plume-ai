import { useState } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import { Button, CheckboxControl } from '@wordpress/components';
import {
	address,
	inWords,
	isVersion,
	losses,
	missingDetails,
	Row,
	SiteStage,
	Slow,
	Why,
} from '../parts';
import { framed } from './Check';

/**
 * Names in bold, each with the titles of the pages it is on.
 *
 * @param {Object} props
 * @param {Map}    props.rows Name to a set of pages.
 * @return {ReactElement} The list.
 */
function OnPages( { rows } ) {
	return (
		<ul className="plume-setup-links">
			{ [ ...rows ].map( ( [ name, on ] ) => (
				<li key={ name }>
					<b>{ name }</b>
					<span>
						{ [ ...on ].map( ( page ) => page.title ).join( ', ' ) }
					</span>
				</li>
			) ) }
		</ul>
	);
}

/**
 * The old links a new version no longer has, by their words.
 *
 * @param {string[]} words Words of the links.
 * @return {string} A sentence, after three with a count of the rest.
 */
function noLinks( words ) {
	const more = words.length - 3;
	return sprintf(
		/* translators: %s: the words of links, such as "Price list and Our gardens". */
		__( 'No longer links to %s', 'plume-pro' ),
		inWords(
			more > 0
				? [
						...words.slice( 0, 3 ),
						sprintf(
							/* translators: %d: number of further links. */
							_n( '%d more', '%d more', more, 'plume-pro' ),
							more
						),
					]
				: words
		)
	);
}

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
	// A new version with a detail missing is never published.
	const gaps = pages.filter(
		( page ) => page.to_check.length && ! isVersion( page )
	);
	const existing = 'existing' === state.kind;
	const missing = missingDetails( gaps );
	// Links between the new pages are Plume's own. Any other address, and every
	// email address and phone number, is for the person to read.
	const own = state.pages
		.filter( ( page ) => page.path )
		.map( ( page ) => address( page.path )?.href );
	const inSet = ( url ) =>
		/^\/plume-page-[^/]+\/$/.test( url ) ||
		own.includes( address( url )?.href ?? url );
	const addresses = new Map();
	pages.forEach( ( page ) =>
		[
			...page.contacts,
			...page.links.filter( ( link ) => ! inSet( link.url ) ),
		].forEach( ( { url } ) => {
			const shownAs = url.replace( /^(mailto|tel):/i, '' );
			addresses.set(
				shownAs,
				( addresses.get( shownAs ) ?? new Set() ).add( page )
			);
		} )
	);
	// Published by an earlier press, or by the person in WordPress.
	const live = [
		...new Set(
			[
				...( state.record?.pages ?? [] ).filter( ( one ) => one.live ),
				...pages.filter( ( one ) => one.live ),
			].map( ( one ) => one.title )
		),
	];
	const due = pages.filter( ( page ) => ! live.includes( page.title ) );
	const titlesOf = ( list ) =>
		list.map( ( page ) => page.title ).join( ', ' );
	const titles = titlesOf( due.filter( ( page ) => ! isVersion( page ) ) );
	// Each lost link is named in a row of its own.
	const gone = ( page ) =>
		losses( page.loses.filter( ( code ) => 'links' !== code ) );
	const versions = due.filter( isVersion );
	// A new version keeps its place in the menu, so only new pages are added.
	const adds = pages.some( ( page ) => ! isVersion( page ) );
	const blocked = versions.some(
		( page ) => page.to_check.length || page.edited || page.problem
	);
	let menuNote =
		'adds' === state.menu?.status
			? ! state.can.menu &&
				__(
					'An administrator can add the pages to your menu.',
					'plume-pro'
				)
			: state.menu?.reason;
	if ( ! adds ) {
		menuNote = '';
	}

	// By this tab or another request.
	const running = busy.publish || state.publishing;
	const unfinished = state.record?.current && ! running;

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
				{ unfinished && (
					<p>{ __( 'Publishing did not finish.', 'plume-pro' ) }</p>
				) }
				<ul className="plume-setup-rows">
					{ versions.length > 0 && (
						<Row
							title={ titlesOf( versions ) }
							note={ __(
								'New version, same address',
								'plume-pro'
							) }
						/>
					) }
					{ versions.filter( gone ).map( ( page ) => (
						<Row
							key={ `lost-${ page.name }` }
							title={ page.title }
							note={ sprintf(
								/* translators: %s: what is lost, such as "a map and a video". */
								__( 'Will no longer have %s', 'plume-pro' ),
								gone( page )
							) }
						/>
					) ) }
					{ versions
						.filter( ( page ) => page.links_left?.length )
						.map( ( page ) => (
							<Row
								key={ `links-${ page.name }` }
								title={ page.title }
								note={ noLinks( page.links_left ) }
							/>
						) ) }
					{ versions.some( ( page ) => page.figures?.length ) && (
						<Row
							title={ __( 'Check these figures', 'plume-pro' ) }
							note={ versions
								.filter( ( page ) => page.figures?.length )
								.map( ( page ) =>
									sprintf(
										/* translators: 1: figures found on a new version. 2: page title. */
										__( '%1$s on %2$s', 'plume-pro' ),
										page.figures.join( ', ' ),
										page.title
									)
								)
								.join( '; ' ) }
						/>
					) }
					{ titles && (
						<Row
							title={ titles }
							note={ __( 'These pages go live', 'plume-pro' ) }
						/>
					) }
					{ live.length > 0 && (
						<Row
							title={ live.join( ', ' ) }
							note={ __( 'Already live', 'plume-pro' ) }
						/>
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
					{ state.front?.for_admin && (
						<Row
							note={ __(
								'An administrator can make Home your front page.',
								'plume-pro'
							) }
						/>
					) }
					{ adds &&
						'adds' === state.menu?.status &&
						state.can.menu && (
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
						<Row note={ menuNote }>
							{ state.menu.url && (
								<Button
									variant="link"
									href={ state.menu.url }
									target="_blank"
								>
									{ __( 'Open the menu', 'plume-pro' ) }
								</Button>
							) }
						</Row>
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
				{ state.language && (
					<p>
						{ sprintf(
							/* translators: %s: name of a language. */
							__( 'Only your %s pages change.', 'plume-pro' ),
							state.language
						) }
					</p>
				) }
				{ addresses.size > 0 && (
					<>
						<h2>
							{ __( 'Links and contact details', 'plume-pro' ) }
						</h2>
						<OnPages rows={ addresses } />
					</>
				) }
				{ gaps.length > 0 && (
					<>
						<h2>{ __( 'Still to fill in', 'plume-pro' ) }</h2>
						<OnPages rows={ missing } />
					</>
				) }
				{ state.record?.done && ! state.record.current && (
					<p>
						{ __(
							'Publishing again replaces what “Put everything back” can undo.',
							'plume-pro'
						) }
					</p>
				) }
				<Why refusal={ state.refusal } error={ error } />
				<div className="plume-setup__foot">
					{ existing && (
						<p className="plume-setup__cost">
							{ __(
								'You can put everything back afterwards.',
								'plume-pro'
							) }
						</p>
					) }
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
						isBusy={ running }
						disabled={
							running ||
							! state.can.publish ||
							( gaps.length > 0 && ! seen ) ||
							( blocked && ! unfinished )
						}
						accessibleWhenDisabled
						onClick={ publish }
					>
						{ running
							? __( 'Publishing…', 'plume-pro' )
							: __( 'Publish my site', 'plume-pro' ) }
					</Button>
					<Slow busy={ running || busy.undo } />
					{ ! running && ! unfinished && (
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							onClick={ onBack }
						>
							{ __( 'Back', 'plume-pro' ) }
						</Button>
					) }
					{ ! running && state.record && state.can.undo && (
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
