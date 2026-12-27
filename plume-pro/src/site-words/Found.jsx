/* The places found, to check and change. */

import { useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import Preview from './Preview';
import Row from './Row';
import { isTicked, newWords } from './words';

const Notes = ( { notes } ) =>
	notes.map( ( note ) => (
		<p key={ note } className="plume-words-note">
			{ note }
		</p>
	) );

/**
 * Before the sentences are checked: what was found, and the press that sends them.
 *
 * @param {Object}   props
 * @param {Object}   props.view The view.
 * @param {string}   props.busy What is running.
 * @param {Function} props.send From useWords().
 * @return {ReactElement} The panel.
 */
function Check( { view, busy, send } ) {
	const count = view.rows.length;
	const checking = 'judge' === busy || view.judging;
	const cost = view.estimate
		? sprintf(
				/* translators: %d: a number of credits. */
				_n(
					'About %d credit',
					'About %d credits',
					view.estimate,
					'plume-pro'
				),
				view.estimate
			)
		: '';

	return (
		<div className="plume-words__panel">
			<h1>
				{ sprintf(
					/* translators: %d: a number of places. */
					_n(
						'%d place found',
						'%d places found',
						count,
						'plume-pro'
					),
					count
				) }
			</h1>
			{ view.stopped && (
				<Notice status="warning" isDismissible={ false }>
					{ view.stopped }
				</Notice>
			) }
			{ checking ? (
				<p className="plume-words-busy">
					<Spinner />
					{ __( 'Reading each sentence…', 'plume-pro' ) }
				</p>
			) : (
				<>
					<p>
						{ __(
							'Some may mention your address in passing. To tell which should change, Plume sends the AI each place’s page title, date and nearby sentences, drafts and private posts included.',
							'plume-pro'
						) }
					</p>
					{ null !== view.balance && view.estimate > view.balance && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'That may be more than you have left. You can tick the places yourself instead.',
								'plume-pro'
							) }
						</Notice>
					) }
					<div className="plume-words__foot">
						<Button
							variant="primary"
							disabled={ !! busy || !! view.blocked }
							onClick={ () =>
								send( 'judge', { version: view.version } )
							}
						>
							{ __( 'Check the sentences', 'plume-pro' ) }
						</Button>
						<Button
							variant="link"
							disabled={ !! busy || !! view.blocked }
							onClick={ () =>
								send( 'judge', {
									version: view.version,
									skip: true,
								} )
							}
						>
							{ __( 'I’ll tick them myself', 'plume-pro' ) }
						</Button>
						{ cost && (
							<p className="plume-words__cost">
								{ null === view.balance
									? cost
									: sprintf(
											/* translators: 1: "About 5 credits", 2: a number of credits. */
											__(
												'%1$s. You have %2$d.',
												'plume-pro'
											),
											cost,
											view.balance
										) }
							</p>
						) }
					</div>
				</>
			) }
		</div>
	);
}

/**
 * The list to tick, with the page beside it.
 *
 * @example
 * <Found key={ view.from } view={ view } busy="" send={ send } />
 *
 * @param {Object}   props
 * @param {Object}   props.view The view, at the step `review`.
 * @param {string}   props.busy What is running.
 * @param {Function} props.send From useWords().
 * @return {ReactElement} The panel and the preview.
 */
export default function Found( { view, busy, send } ) {
	const [ choices, setChoices ] = useState( {} );
	const [ chosen, setChosen ] = useState( '' );
	const you = useRef( null );

	const rows = view.rows;
	const ticked = rows.filter( ( row ) => isTicked( row, choices ) );
	const ticks = ticked.map( ( row ) => row.key );
	const row =
		rows.find( ( one ) => one.key === chosen && one.view ) ??
		ticked.find( ( one ) => one.view ) ??
		rows.find( ( one ) => one.view );
	const preview = row && (
		<Preview
			base={ view.preview }
			row={ row }
			ticks={ ticks }
			words={ newWords( ticked ) }
		/>
	);

	if ( view.unjudged > 0 ) {
		return (
			<>
				<Check view={ view } busy={ busy } send={ send } />
				{ preview }
			</>
		);
	}

	// `tick` rows are the person's to choose, where the sentences were not checked.
	const [ changes, own, person, left ] = [
		'change',
		'tick',
		'you',
		'left',
	].map( ( group ) => rows.filter( ( one ) => one.group === group ) );
	const list = ( some ) => (
		<ul className="plume-words-rows">
			{ some.map( ( one ) => (
				<Row
					key={ one.key }
					row={ one }
					ticked={ isTicked( one, choices ) }
					onTick={
						one.tickable
							? ( value ) =>
									setChoices( ( now ) => ( {
										...now,
										[ one.key ]: value,
									} ) )
							: undefined
					}
					chosen={ one.key === row?.key }
					onChoose={ () => setChosen( one.key ) }
				/>
			) ) }
		</ul>
	);

	const nothing = own.length
		? __( 'Tick what to change', 'plume-pro' )
		: __( 'Nothing ticked', 'plume-pro' );

	return (
		<>
			<div className="plume-words__panel">
				<h1>
					{ ticks.length
						? sprintf(
								/* translators: %d: a number of places. */
								_n(
									'%d place to change',
									'%d places to change',
									ticks.length,
									'plume-pro'
								),
								ticks.length
							)
						: nothing }
				</h1>
				{ view.stopped && (
					<Notice status="warning" isDismissible={ false }>
						{ view.stopped }
					</Notice>
				) }
				{ list( [ ...changes, ...own ] ) }
				{ !! person.length && (
					<>
						<h2 ref={ you } tabIndex={ -1 }>
							{ __( 'For you to finish', 'plume-pro' ) }
						</h2>
						{ list( person ) }
					</>
				) }
				{ !! left.length && (
					<>
						<h2>{ __( 'Left as they are', 'plume-pro' ) }</h2>
						{ list( left ) }
					</>
				) }
				<Notes notes={ view.notes } />
				<div className="plume-words__foot">
					<Button
						variant="primary"
						isBusy={ 'change' === busy }
						disabled={
							! ticks.length || !! busy || !! view.blocked
						}
						onClick={ () =>
							send( 'change', {
								version: view.version,
								ticks,
							} )
						}
					>
						{ sprintf(
							/* translators: %d: a number of places. */
							_n(
								'Change %d place',
								'Change %d places',
								ticks.length,
								'plume-pro'
							),
							ticks.length
						) }
					</Button>
					{ !! person.length && (
						<Button
							variant="link"
							onClick={ () => {
								you.current.scrollIntoView( {
									block: 'start',
								} );
								you.current.focus( { preventScroll: true } );
							} }
						>
							{ sprintf(
								/* translators: %d: a number of places. */
								_n(
									'%d more needs you',
									'%d more need you',
									person.length,
									'plume-pro'
								),
								person.length
							) }
						</Button>
					) }
				</div>
			</div>
			{ preview }
		</>
	);
}
