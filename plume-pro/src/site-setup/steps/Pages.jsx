import { useState } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import {
	Button,
	CheckboxControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import PageThumb from '../PageThumb';
import { Cost, Spent, Stage, Why } from '../parts';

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
	const design = state.designs.find( ( one ) => one.id === state.design );
	const [ stopped, setStopped ] = useState( false );
	// Before anything has stopped or failed, writing what is ticked comes first.
	const halted =
		stopped ||
		!! writing.halt ||
		wanted.some( ( page ) => 'failed' === page.state ) ||
		( ! state.asked.length &&
			wanted.some(
				( page ) =>
					page !== state.pages[ 0 ] && 'written' === page.state
			) );
	const canCheck =
		! active &&
		wanted.some( ( page ) => 'written' === page.state ) &&
		( ! unwritten.length || halted );
	const estimated =
		! active &&
		unwritten.length > 0 &&
		( ! state.uses_credits || !! state.estimate );

	const start = async () => {
		const got = await choose( { asked: true } );
		if ( got?.answer ) {
			writing.resume( got.answer.asked );
		}
	};

	const status = ( page ) => {
		if ( isWriting( page ) ) {
			return __( 'Writing…', 'plume-pro' );
		}
		if ( 'written' === page.state ) {
			return page.edited
				? __( 'Changed by you', 'plume-pro' )
				: __( 'Written', 'plume-pro' );
		}
		if ( 'failed' === page.state ) {
			return sprintf(
				/* translators: %s: page title. */
				__( '%s could not be written. Try again.', 'plume-pro' ),
				page.title
			);
		}
		return __( 'New page', 'plume-pro' );
	};

	let go = null;
	if ( ! active && unwritten.length ) {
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
				<ul className="plume-setup-rows">
					{ state.pages.map( ( page, index ) => (
						<li key={ page.name }>
							{ 0 === index ||
							'written' === page.state ||
							active ? (
								<span
									className={ `plume-setup-tick${
										'written' === page.state ? ' is-on' : ''
									}` }
									aria-hidden="true"
								>
									{ isWriting( page ) && <Spinner /> }
									{ 'written' === page.state && '✓' }
								</span>
							) : null }
							{ 0 === index ||
							'written' === page.state ||
							active ? (
								<span className="plume-setup-rows__text">
									<b>{ page.title }</b>
									<small>{ status( page ) }</small>
								</span>
							) : (
								<CheckboxControl
									__nextHasNoMarginBottom
									className="plume-setup-rows__text"
									label={ page.title }
									help={
										'failed' === page.state
											? status( page )
											: page.purpose
									}
									checked={ page.wanted }
									onChange={ ( ticked ) =>
										choose( {
											pages: { [ page.name ]: ticked },
										} )
									}
								/>
							) }
							{ page.wanted &&
								'failed' === page.state &&
								! isWriting( page ) && (
									<Button
										variant="link"
										// A click while another page is being written would be lost.
										disabled={ !! writing.current }
										accessibleWhenDisabled
										onClick={ () =>
											writing.write( page.name )
										}
									>
										{ __( 'Try again', 'plume-pro' ) }
									</Button>
								) }
							{ ! active &&
								'written' === page.state &&
								! page.edited &&
								! isWriting( page ) && (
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
											writing.write( page.name, true )
										}
									>
										{ __( 'Write again', 'plume-pro' ) }
									</Button>
								) }
							{ page.edited && page.edit_url && (
								<Button
									variant="link"
									href={ page.edit_url }
									target="_blank"
								>
									{ __( 'Open page', 'plume-pro' ) }
								</Button>
							) }
						</li>
					) ) }
				</ul>
				{ ! active && (
					<AddPage choose={ choose } busy={ busy.choose } />
				) }
				<Why
					refusal={ writing.halt ?? state.refusal }
					error={ error }
				/>
				<div className="plume-setup__foot">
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
				bar={
					design && (
						<span>
							{ sprintf(
								/* translators: %s: name of a page design, such as Bold. */
								__( '%s, on every page', 'plume-pro' ),
								design.name
							) }
						</span>
					)
				}
			>
				<ul className="plume-setup-tiles">
					{ wanted.map( ( page ) => (
						<li key={ page.name }>
							{ 'written' === page.state && page.frame_url ? (
								<PageThumb
									key={
										page.frame_url +
										state.design +
										page.hash
									}
									url={ page.frame_url }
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
							<small>{ status( page ) }</small>
						</li>
					) ) }
				</ul>
			</Stage>
		</>
	);
}

function AddPage( { choose, busy } ) {
	const [ open, setOpen ] = useState( false );
	const [ title, setTitle ] = useState( '' );
	const [ purpose, setPurpose ] = useState( '' );

	if ( ! open ) {
		return (
			<Button variant="link" onClick={ () => setOpen( true ) }>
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
				variant="secondary"
				type="submit"
				isBusy={ busy }
			>
				{ __( 'Add page', 'plume-pro' ) }
			</Button>
		</form>
	);
}
