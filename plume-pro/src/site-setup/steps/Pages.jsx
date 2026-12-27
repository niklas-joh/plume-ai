import { useState } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import {
	Button,
	CheckboxControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import PageThumb from '../PageThumb';
import {
	Cost,
	costRange,
	isVersion,
	leadOf,
	losses,
	notWritten,
	OpenPage,
	Spent,
	Stage,
	Why,
} from '../parts';

/**
 * Which pages the site gets, and their writing.
 *
 * @param {Object}   props
 * @param {Object}   props.state   The set-up.
 * @param {Object}   props.busy    Requests running.
 * @param {string}   props.error   Message of the last failed request.
 * @param {Object}   props.writing From useWriting().
 * @param {Function} props.choose  Sends choices.
 * @param {Function} props.onBack  Back to the designs.
 * @param {Function} props.onCheck Makes the drafts and goes to the check.
 * @return {ReactElement} Both sides.
 */
export default function Pages( {
	state,
	busy,
	error,
	writing,
	choose,
	onBack,
	onCheck,
} ) {
	const wanted = state.pages.filter( ( page ) => page.wanted );
	const unwritten = wanted.filter( ( page ) => 'written' !== page.state );
	const isWriting = ( page ) =>
		writing.current === page.name || state.writing.includes( page.name );
	const active = writing.queue.length > 0 && ! writing.halt;
	const existing = 'existing' === state.kind;
	const lead = leadOf( state );
	const [ stopped, setStopped ] = useState( false );
	// Before anything has stopped or failed, writing what is ticked comes first.
	const halted =
		stopped ||
		! state.can.write ||
		!! writing.halt ||
		wanted.some( ( page ) => 'failed' === page.state ) ||
		( ! state.asked.length &&
			wanted.some(
				( page ) => page !== lead && 'written' === page.state
			) );
	const canCheck =
		! active &&
		wanted.some( ( page ) => 'written' === page.state ) &&
		( ! unwritten.length || halted );
	const estimated =
		! active &&
		state.can.write &&
		unwritten.length > 0 &&
		( ! state.uses_credits || !! state.estimate );

	const start = async () => {
		const got = await choose( { asked: true } );
		if ( got?.answer ) {
			writing.resume( got.answer.asked );
		}
	};

	// Nothing where the tick or the picture already says it.
	const status = ( page ) => {
		if ( isWriting( page ) ) {
			return __( 'Writing…', 'plume-pro' );
		}
		if ( page.problem ) {
			return page.problem;
		}
		if ( 'written' === page.state ) {
			if ( ! page.edited ) {
				return '';
			}
			return isVersion( page )
				? sprintf(
						/* translators: %s: page title. */
						__(
							'%s has changed since Plume wrote it.',
							'plume-pro'
						),
						page.title
					)
				: __( 'Changed by you', 'plume-pro' );
		}
		if ( 'failed' === page.state ) {
			return notWritten( page.title );
		}
		return '';
	};

	// The leading page is shown in the designs, so it is written without a tick too.
	const writable = ( page ) => page.wanted || page === lead;
	const mayRetry = ( page ) =>
		state.can.write &&
		writable( page ) &&
		'failed' === page.state &&
		! isWriting( page );
	const mayRewrite = ( page ) =>
		state.can.write &&
		! active &&
		writable( page ) &&
		'written' === page.state &&
		( ! page.edited || isVersion( page ) ) &&
		! page.live &&
		! isWriting( page );

	// What a row says under its title.
	const said = ( page ) => {
		if ( isVersion( page ) ) {
			const lost = losses( page.loses );
			return [
				page.wanted
					? status( page )
					: __( 'Stays as it is', 'plume-pro' ),
				lost &&
					sprintf(
						/* translators: %s: what would be lost, such as "a map and a video". */
						__(
							'Has %s that a new version would not have',
							'plume-pro'
						),
						lost
					),
				page.note,
			];
		}
		return [
			'failed' === page.state || 'written' === page.state
				? status( page )
				: page.purpose,
			page.takes_posts &&
				__( 'Would take the place of your latest posts', 'plume-pro' ),
			page.note,
		];
	};

	const row = ( page ) => {
		// A new site keeps its homepage. While pages are written no tick moves.
		const fixed = active || ( ! existing && page === lead );
		const done = 'written' === page.state;
		return (
			<li key={ page.name }>
				{ fixed ? (
					<>
						<span
							className={ `plume-setup-tick${
								done && page.wanted ? ' is-on' : ''
							}` }
							{ ...( done && page.wanted
								? {
										role: 'img',
										'aria-label': __(
											'Written',
											'plume-pro'
										),
									}
								: { 'aria-hidden': true } ) }
						>
							{ isWriting( page ) && <Spinner /> }
							{ done && page.wanted && '✓' }
						</span>
						<span className="plume-setup-rows__text">
							<b>{ page.title }</b>
							{ status( page ) && (
								<small>{ status( page ) }</small>
							) }
							{ page.note && <small>{ page.note }</small> }
						</span>
					</>
				) : (
					<CheckboxControl
						__nextHasNoMarginBottom
						className="plume-setup-rows__text"
						label={ page.title }
						help={
							// A line each: they are not sentences to run together.
							said( page ).some( Boolean )
								? said( page )
										.filter( Boolean )
										.map( ( line ) => (
											<span
												key={ line }
												className="plume-setup-line"
											>
												{ line }
											</span>
										) )
								: undefined
						}
						checked={ page.wanted }
						onChange={ ( ticked ) =>
							choose( { pages: { [ page.name ]: ticked } } )
						}
					/>
				) }
				{ mayRetry( page ) && (
					<Button
						variant="link"
						// A click while another page is being written would be lost.
						disabled={ !! writing.current }
						accessibleWhenDisabled
						aria-label={ sprintf(
							/* translators: %s: page title. */
							__( 'Try again: %s', 'plume-pro' ),
							page.title
						) }
						onClick={ () => writing.write( page.name ) }
					>
						{ __( 'Try again', 'plume-pro' ) }
					</Button>
				) }
				{ mayRewrite( page ) && (
					<Button
						variant="link"
						disabled={ !! writing.current }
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
								isVersion( page ) ? page.hash : ''
							)
						}
					>
						{ __( 'Write again', 'plume-pro' ) }
					</Button>
				) }
				{ page.edited && ! isVersion( page ) && (
					<OpenPage page={ page } />
				) }
			</li>
		);
	};

	const list = ( pages ) => (
		<ul className="plume-setup-rows">{ pages.map( row ) }</ul>
	);
	const versions = state.pages.filter( isVersion );
	const added = state.pages.filter( ( page ) => ! isVersion( page ) );
	const rewritable = state.pages.filter(
		( page ) => mayRetry( page ) || mayRewrite( page )
	);
	// Each new version has a price of its own, so the lines say the range.
	const costs = rewritable.map( ( page ) => page.cost ).filter( Boolean );
	const each = costs.length ? costRange( costs ) : state.page_estimate;
	// Today's picture, for a page that stays or is not written yet.
	const picture = ( page ) =>
		'written' === page.state && page.wanted
			? page.frame_url
			: page.today_url;

	let go = null;
	if ( ! active && state.can.write && unwritten.length ) {
		let label = sprintf(
			/* translators: %d: number of pages. */
			_n(
				'Write %d page',
				'Write %d pages',
				unwritten.length,
				'plume-pro'
			),
			unwritten.length
		);
		if ( writing.halt ) {
			label = __( 'Carry on with these pages', 'plume-pro' );
		}
		go = (
			<Button
				__next40pxDefaultSize
				variant="primary"
				isBusy={ busy.choose }
				onClick={ start }
			>
				{ label }
			</Button>
		);
	}

	return (
		<>
			<section className="plume-setup__panel">
				<h1 tabIndex={ -1 }>
					{ active
						? __( 'Writing your pages', 'plume-pro' )
						: __( 'Your pages', 'plume-pro' ) }
				</h1>
				{ existing ? (
					<>
						{ versions.length > 0 && (
							<>
								<h2>{ __( 'New versions', 'plume-pro' ) }</h2>
								{ list( versions ) }
							</>
						) }
						{ added.length > 0 && (
							<>
								<h2>{ __( 'New pages', 'plume-pro' ) }</h2>
								{ list( added ) }
							</>
						) }
					</>
				) : (
					list( state.pages )
				) }
				{ /* The price of one page only where no total is shown. */ }
				{ state.uses_credits &&
					! estimated &&
					rewritable.length > 0 && (
						<Cost state={ state } estimate={ each } each />
					) }
				{ ! active && (
					<AddPage choose={ choose } busy={ busy.choose } />
				) }
				<Others others={ state.others } />
				<Why
					refusal={ writing.halt ?? state.refusal }
					error={ error }
				/>
				<div className="plume-setup__foot">
					{ estimated && existing && ! state.read && (
						<p className="plume-setup__cost">
							{ __(
								'The words on these pages go to the AI you chose.',
								'plume-pro'
							) }
						</p>
					) }
					{ estimated ? (
						<Cost state={ state } estimate={ state.estimate } />
					) : (
						<Spent state={ state } />
					) }
					{ go }
					{ active && (
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ () => {
								setStopped( true );
								choose( { asked: false }, true );
							} }
						>
							{ __( 'Stop here', 'plume-pro' ) }
						</Button>
					) }
					{ canCheck && (
						<Button
							__next40pxDefaultSize
							variant={
								unwritten.length ? 'tertiary' : 'primary'
							}
							isBusy={ busy.drafts }
							onClick={ onCheck }
						>
							{ busy.drafts
								? __( 'Drawing your pages…', 'plume-pro' )
								: __( 'Check my pages', 'plume-pro' ) }
						</Button>
					) }
					{ ! active && (
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							onClick={ onBack }
						>
							{ __( 'Back', 'plume-pro' ) }
						</Button>
					) }
				</div>
			</section>
			<Stage
				label={ __( 'Your pages', 'plume-pro' ) }
				className="is-grid"
			>
				<ul className="plume-setup-tiles">
					{ state.pages
						// A new page that is not wanted has no picture at all.
						.filter( ( page ) => page.wanted || isVersion( page ) )
						.map( ( page ) => (
							<li key={ page.name }>
								{ picture( page ) ? (
									<PageThumb
										key={
											picture( page ) +
											state.design +
											page.hash
										}
										url={ picture( page ) }
										name={ page.name }
										sameOrigin={ state.frame_same_origin }
									/>
								) : (
									<span
										className="plume-setup-thumb is-todo"
										aria-hidden="true"
									>
										{ isWriting( page ) && <Spinner /> }
									</span>
								) }
								<b>{ page.title }</b>
								{ isVersion( page ) && ! page.wanted ? (
									<small>
										{ __( 'Stays as it is', 'plume-pro' ) }
									</small>
								) : (
									status( page ) && (
										<small>{ status( page ) }</small>
									)
								) }
							</li>
						) ) }
				</ul>
			</Stage>
		</>
	);
}

/**
 * The pages of the site that are not offered.
 *
 * @param {Object} props
 * @param {Object} [props.others] `{ count, builder }`, none on a new site.
 * @return {?ReactElement} The lines.
 */
function Others( { others } ) {
	const { count = 0, builder } = others ?? {};
	const rest = count - ( builder?.count ?? 0 );
	return (
		<>
			{ builder && (
				<p>
					{ builder.count > 1
						? sprintf(
								/* translators: 1: a page title. 2: how many further pages. 3: page builder, such as Elementor. */
								__(
									'%1$s and %2$d more are made with %3$s and stay as they are.',
									'plume-pro'
								),
								builder.title,
								builder.count - 1,
								builder.name
							)
						: sprintf(
								/* translators: 1: a page title. 2: page builder, such as Elementor. */
								__(
									'%1$s is made with %2$s and stays as it is.',
									'plume-pro'
								),
								builder.title,
								builder.name
							) }
				</p>
			) }
			{ rest > 0 && (
				<p>
					{ sprintf(
						/* translators: %d: number of pages. */
						_n(
							'%d other page stays as it is.',
							'%d other pages stay as they are.',
							rest,
							'plume-pro'
						),
						rest
					) }
				</p>
			) }
		</>
	);
}

function AddPage( { choose, busy } ) {
	const [ open, setOpen ] = useState( false );
	const [ title, setTitle ] = useState( '' );
	const [ purpose, setPurpose ] = useState( '' );

	if ( ! open ) {
		return (
			<Button
				className="plume-setup-add"
				variant="link"
				onClick={ () => setOpen( true ) }
			>
				{ __( 'Add another page', 'plume-pro' ) }
			</Button>
		);
	}

	return (
		<form
			onSubmit={ async ( event ) => {
				event.preventDefault();
				const got = await choose( { added: { title, purpose } } );
				if ( got?.answer ) {
					setTitle( '' );
					setPurpose( '' );
					setOpen( false );
				}
			} }
		>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				className="plume-setup-field"
				label={ __( 'Page title', 'plume-pro' ) }
				maxLength={ 60 }
				value={ title }
				onChange={ setTitle }
			/>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				className="plume-setup-field"
				label={ __( 'What is it for?', 'plume-pro' ) }
				maxLength={ 120 }
				value={ purpose }
				onChange={ setPurpose }
			/>
			<Button
				__next40pxDefaultSize
				variant="tertiary"
				type="submit"
				isBusy={ busy }
			>
				{ __( 'Add page', 'plume-pro' ) }
			</Button>
		</form>
	);
}
