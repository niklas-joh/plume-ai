/* After the change: what was changed, what is the person's, and the way back. */

import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Spinner } from '@wordpress/components';
import Preview from './Preview';
import Row from './Row';
import { shortOf } from './words';

/**
 * The heading, which never says more than was done.
 *
 * @param {number} changed Places changed.
 * @param {number} open    Places still the person's.
 * @param {string} to      The new detail, short.
 * @return {string} Heading.
 */
export const headingOf = ( changed, open, to ) => {
	if ( open && changed ) {
		return sprintf(
			/* translators: 1: places changed, 2: places left for the person. */
			_n(
				'%1$d place changed, %2$d for you',
				'%1$d places changed, %2$d for you',
				changed,
				'plume-pro'
			),
			changed,
			open
		);
	}
	if ( open ) {
		return sprintf(
			/* translators: %d: a number of places. */
			_n(
				'%d place for you to finish',
				'%d places for you to finish',
				open,
				'plume-pro'
			),
			open
		);
	}
	if ( changed ) {
		return sprintf(
			/* translators: 1: a number of places, 2: the new detail. */
			_n(
				'%1$d place now says %2$s',
				'%1$d places now say %2$s',
				changed,
				'plume-pro'
			),
			changed,
			to
		);
	}
	return __( 'Nothing was changed', 'plume-pro' );
};

/**
 * A change half made or half put back, found on arriving or under way.
 *
 * @example
 * <Halfway view={ view } busy="" send={ send } />
 *
 * @param {Object}   props
 * @param {Object}   props.view The view, with an unfinished record.
 * @param {string}   props.busy What is running.
 * @param {Function} props.send From useWords().
 * @return {ReactElement} The panel.
 */
export function Halfway( { view, busy, send } ) {
	const { id, back } = view.record;

	return (
		<div className="plume-words__panel is-alone">
			{ busy ? (
				<p className="plume-words-busy">
					<Spinner />
					{ 'put-back' === busy
						? __( 'Putting it back…', 'plume-pro' )
						: __( 'Changing…', 'plume-pro' ) }
				</p>
			) : (
				<>
					<h1>
						{ back
							? __( 'Only partly put back', 'plume-pro' )
							: __( 'Only partly changed', 'plume-pro' ) }
					</h1>
					<div className="plume-words__foot">
						{ ! back && 'changing' === view.step && (
							<Button
								variant="primary"
								disabled={ !! view.blocked }
								onClick={ () =>
									send( 'change', {
										version: view.version,
										ticks: [],
									} )
								}
							>
								{ __( 'Carry on', 'plume-pro' ) }
							</Button>
						) }
						<Button
							variant={ back ? 'primary' : 'secondary' }
							onClick={ () => send( 'put-back', { id } ) }
						>
							{ back
								? __( 'Carry on putting back', 'plume-pro' )
								: __( 'Put everything back', 'plume-pro' ) }
						</Button>
					</div>
				</>
			) }
		</div>
	);
}

/**
 * What was done, with the page as it now is beside it.
 *
 * @example
 * <Done view={ view } busy="" send={ send } />
 *
 * @param {Object}   props
 * @param {Object}   props.view The view, at the step `done`.
 * @param {string}   props.busy What is running.
 * @param {Function} props.send From useWords().
 * @return {ReactElement} The panel and the preview.
 */
export default function Done( { view, busy, send } ) {
	const [ chosen, setChosen ] = useState( '' );
	const changed = view.rows.filter( ( row ) => 'changed' === row.group );
	const person = view.rows.filter( ( row ) => 'you' === row.group );
	const open = person.filter( ( row ) => ! row.done ).length;
	// One line for each thing changed, however many places it holds.
	const items = [
		...new Map( changed.map( ( row ) => [ row.item, row ] ) ).values(),
	];
	const row =
		view.rows.find( ( one ) => one.key === chosen && one.view ) ??
		changed.find( ( one ) => one.view ) ??
		view.rows.find( ( one ) => one.view );

	return (
		<>
			<div className="plume-words__panel">
				<h1>
					{ headingOf(
						changed.length,
						open,
						shortOf( view.kind, view.to )
					) }
				</h1>
				<ul className="plume-words-rows is-done">
					{ items.map( ( one ) => (
						// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-noninteractive-element-interactions
						<li
							key={ one.key }
							className={ `plume-words-row is-changed${
								one.item === row?.item ? ' is-chosen' : ''
							}` }
							onClick={ () => setChosen( one.key ) }
						>
							<span
								className="plume-words-row__tick"
								aria-hidden="true"
							>
								✓
							</span>
							<p className="plume-words-row__title">
								<Button
									variant="link"
									onClick={ () => setChosen( one.key ) }
								>
									{ one.title }
								</Button>
								{ one.note && (
									<span className="plume-words-row__note">
										{ one.note }
									</span>
								) }
							</p>
						</li>
					) ) }
				</ul>
				{ !! person.length && (
					<>
						<h2>{ __( 'For you to finish', 'plume-pro' ) }</h2>
						<ul className="plume-words-rows">
							{ person.map( ( one ) => (
								<Row
									key={ one.key }
									row={ one }
									ticked={ one.done }
									onTick={ ( done ) =>
										send( 'done', {
											version: view.version,
											key: one.key,
											done,
										} )
									}
									label={ sprintf(
										/* translators: %s: page title. */
										__( 'Done: %s', 'plume-pro' ),
										one.title
									) }
									chosen={ one.key === row?.key }
									onChoose={ () => setChosen( one.key ) }
								/>
							) ) }
						</ul>
					</>
				) }
				{ view.notes.map( ( note ) => (
					<p key={ note } className="plume-words-note">
						{ note }
					</p>
				) ) }
				{ view.record?.canUndo && (
					<div className="plume-words__foot is-static">
						<Button
							variant="secondary"
							isBusy={ 'put-back' === busy }
							disabled={ !! busy }
							onClick={ () =>
								send( 'put-back', { id: view.record.id } )
							}
						>
							{ __( 'Put everything back', 'plume-pro' ) }
						</Button>
					</div>
				) }
			</div>
			{ row && (
				<Preview
					base={ view.preview }
					row={ row }
					ticks={ [] }
					words={ [] }
					done
				/>
			) }
		</>
	);
}
