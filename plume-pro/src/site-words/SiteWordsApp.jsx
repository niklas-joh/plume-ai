import { useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import { useFillScreen } from '../shared/frame';
import Ask from './Ask';
import Done, { Halfway } from './Done';
import Found from './Found';
import { useWords } from './useWords';
import { titleOf } from './words';

/**
 * The last change where no review is open: put back, or still able to be.
 *
 * @param {Object}   props
 * @param {Object}   props.record The record, as the view has it.
 * @param {string}   props.busy   What is running.
 * @param {Function} props.send   From useWords().
 * @return {?ReactElement} The lines.
 */
function Last( { record, busy, send } ) {
	if ( record.back ) {
		const left = !! record.held.length;

		return (
			<>
				<Notice
					status={ left ? 'warning' : 'success' }
					isDismissible={ false }
				>
					{ left
						? __( 'Only partly put back', 'plume-pro' )
						: __( 'Put back', 'plume-pro' ) }
				</Notice>
				{ left && (
					<div className="plume-words-last">
						<ul>
							{ record.held.map( ( one, index ) => (
								<li key={ index }>
									<strong>{ one.title }</strong>:{ ' ' }
									{ one.reason }
								</li>
							) ) }
						</ul>
						<Button
							variant="primary"
							isBusy={ 'put-back' === busy }
							disabled={ !! busy }
							onClick={ () =>
								send( 'put-back', { id: record.id } )
							}
						>
							{ __( 'Try again', 'plume-pro' ) }
						</Button>
					</div>
				) }
				{ !! record.kept.length && (
					<p>
						{ sprintf(
							/* translators: %s: page titles. */
							__(
								'Left as it is, because it was changed since: %s',
								'plume-pro'
							),
							record.kept.join( ', ' )
						) }
					</p>
				) }
			</>
		);
	}
	if ( ! record.canUndo ) {
		return null;
	}
	return (
		<div className="plume-words-last">
			<p>
				{ sprintf(
					/* translators: 1: old detail, 2: new detail. */
					__( 'Your last change: %1$s to %2$s', 'plume-pro' ),
					record.from,
					record.to
				) }
			</p>
			<Button
				variant="secondary"
				isBusy={ 'put-back' === busy }
				disabled={ !! busy }
				onClick={ () => send( 'put-back', { id: record.id } ) }
			>
				{ __( 'Put it back', 'plume-pro' ) }
			</Button>
		</div>
	);
}

/**
 * The step the change stands at.
 *
 * @param {Object}   props
 * @param {Object}   props.view The view.
 * @param {string}   props.busy What is running.
 * @param {Function} props.send From useWords().
 * @return {ReactElement} The panel, and the preview where there is one.
 */
function Step( { view, busy, send } ) {
	if (
		view.record &&
		( view.record.unfinished || 'changing' === view.step )
	) {
		return <Halfway view={ view } busy={ busy } send={ send } />;
	}
	if ( 'review' === view.step ) {
		return (
			<Found
				key={ `${ view.kind }|${ view.from }|${ view.to }` }
				view={ view }
				busy={ busy }
				send={ send }
			/>
		);
	}
	if ( 'done' === view.step ) {
		return <Done view={ view } busy={ busy } send={ send } />;
	}

	return (
		<div className="plume-words__panel is-alone">
			{ 'none' === view.step && view.record && (
				<Last record={ view.record } busy={ busy } send={ send } />
			) }
			{ 'other' === view.step && ! view.done && (
				<p>
					{ sprintf(
						/* translators: %s: a person's name. */
						__(
							'%s is changing a detail across the site.',
							'plume-pro'
						),
						view.who
					) }
				</p>
			) }
			{ ! view.blocked && ( 'other' !== view.step || view.done ) && (
				<>
					<h1>{ __( 'Change across the site', 'plume-pro' ) }</h1>
					<Ask
						key={ view.version ?? 0 }
						view={ view }
						busy={ 'find' === busy }
						onFind={ ( data ) => send( 'find', data ) }
					/>
				</>
			) }
		</div>
	);
}

/**
 * The screen that checks and changes an address, phone number or email address
 * across the site.
 *
 * @example
 * <SiteWordsApp />
 *
 * @return {ReactElement} The screen.
 */
export default function SiteWordsApp() {
	const { view, busy, error, send, clearError } = useWords();
	const root = useRef( null );
	useFillScreen( root, !! view, '--plume-words-top' );

	if ( ! view ) {
		return (
			<div className="plume-words is-loading">
				{ error ? (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) : (
					<Spinner />
				) }
			</div>
		);
	}

	const open = [ 'review', 'changing' ].includes( view.step );

	return (
		<div className="plume-words" ref={ root }>
			<header className="plume-words__header">
				<strong>{ titleOf( view.kind ) }</strong>
				{ 'review' === view.step && (
					<Button
						className="plume-words__again"
						variant="tertiary"
						disabled={ !! busy }
						onClick={ () => send( 'forget' ) }
					>
						{ __( 'Start again', 'plume-pro' ) }
					</Button>
				) }
				<Button variant="tertiary" href={ view.chat }>
					{ open
						? __( 'Finish later', 'plume-pro' )
						: __( 'Close', 'plume-pro' ) }
				</Button>
			</header>
			{ view.blocked && (
				<Notice status="warning" isDismissible={ false }>
					{ view.blocked.message }{ ' ' }
					{ view.blocked.url && (
						<a href={ view.blocked.url }>
							{ 'licence' === view.blocked.code
								? __( 'Renew your licence', 'plume-pro' )
								: __( 'Open settings', 'plume-pro' ) }
						</a>
					) }
				</Notice>
			) }
			{ error && (
				<Notice status="error" onRemove={ clearError }>
					{ error }
				</Notice>
			) }
			<div className="plume-words__main">
				<Step view={ view } busy={ busy } send={ send } />
			</div>
		</div>
	);
}
