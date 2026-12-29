import { useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner, ToggleControl } from '@wordpress/components';
import { useFillScreen } from '../shared/frame';
import Findings from './Findings';
import { useCheck } from './useCheck';

/**
 * How far a running check is, in one line.
 *
 * @param {Object} progress `stage`, `done` and `total`, or nothing yet.
 * @return {string} The line.
 */
export const progressLine = ( progress ) => {
	const { stage, done, total } = progress ?? {};
	if ( 'again' === stage ) {
		return __( 'Looking again at links that seem dead…', 'plume-pro' );
	}
	if ( total && 'links' === stage ) {
		return sprintf(
			/* translators: 1: links checked, 2: links to check. */
			__( '%1$d of %2$d links', 'plume-pro' ),
			done,
			total
		);
	}
	if ( total && 'pages' === stage ) {
		return sprintf(
			/* translators: 1: pages read, 2: pages to read. */
			__( '%1$d of %2$d pages', 'plume-pro' ),
			done,
			total
		);
	}
	return __( 'Reading your site…', 'plume-pro' );
};

/**
 * Everything but the findings: no check yet, one running, or one that failed.
 *
 * @param {Object}   props
 * @param {Object}   props.view The view.
 * @param {string}   props.busy What is running.
 * @param {Function} props.send From useCheck().
 * @return {ReactElement} The panel.
 */
function Waiting( { view, busy, send } ) {
	const running = 'running' === view.status;

	return (
		<div className="plume-words__panel is-alone">
			{ running && (
				<p className="plume-words-busy" role="status">
					<Spinner />
					{ progressLine( view.progress ) }
				</p>
			) }
			{ 'failed' === view.status && (
				<h1>{ __( 'The check did not finish', 'plume-pro' ) }</h1>
			) }
			{ ! running && ! view.blocked && (
				<div className="plume-check-back">
					<Button
						variant="primary"
						isBusy={ 'start' === busy }
						disabled={ !! busy }
						onClick={ () => send( 'start' ) }
					>
						{ __( 'Check my site', 'plume-pro' ) }
					</Button>
				</div>
			) }
			{ view.changed.back && (
				<div className="plume-check-back">
					<Button
						variant="secondary"
						isBusy={ 'put-back' === busy }
						disabled={ !! busy }
						onClick={ () => send( 'put-back' ) }
					>
						{ __( 'Put everything back', 'plume-pro' ) }
					</Button>
				</div>
			) }
		</div>
	);
}

/**
 * Every month and Email me, for an administrator.
 *
 * @param {Object}   props
 * @param {Object}   props.view The view, with `switches` for an administrator.
 * @param {string}   props.busy What is running.
 * @param {Function} props.send From useCheck().
 * @return {?ReactElement} The two switches, or nothing.
 */
function Switches( { view, busy, send } ) {
	if ( ! view.switches ) {
		return null;
	}

	return [
		[ 'monthly', __( 'Every month', 'plume-pro' ) ],
		[ 'email', __( 'Email me', 'plume-pro' ) ],
	].map( ( [ name, label ] ) => (
		<ToggleControl
			key={ name }
			className="plume-check-switch"
			label={ label }
			checked={ view.switches[ name ] }
			// Switching off stays possible without a licence.
			disabled={
				!! busy || ( !! view.blocked && ! view.switches[ name ] )
			}
			onChange={ ( on ) => send( 'settings', { [ name ]: on } ) }
			__nextHasNoMarginBottom
		/>
	) );
}

/**
 * The screen that lists dead links and pages without a search description, and
 * puts them right.
 *
 * @example
 * <SiteCheckApp />
 *
 * @return {ReactElement} The screen.
 */
export default function SiteCheckApp() {
	const { view, busy, error, send, write, check, clearError } = useCheck();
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

	const ready = 'ready' === view.status;
	const notice = view.blocked ?? view.readOnly;

	return (
		<div className="plume-words plume-check" ref={ root }>
			<header className="plume-words__header">
				<strong>{ __( 'Site check', 'plume-pro' ) }</strong>
				<Switches view={ view } busy={ busy } send={ send } />
				{ ready && ! view.blocked && (
					<Button
						className="plume-words__again"
						variant="tertiary"
						disabled={ !! busy }
						onClick={ () => send( 'start' ) }
					>
						{ __( 'Check again', 'plume-pro' ) }
					</Button>
				) }
				<Button variant="tertiary" href={ view.chat }>
					{ __( 'Close', 'plume-pro' ) }
				</Button>
			</header>
			{ notice && (
				<Notice status="warning" isDismissible={ false }>
					{ notice.message }{ ' ' }
					{ notice.url && (
						<a href={ notice.url }>
							{ 'licence' === notice.code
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
				{ ready ? (
					<Findings
						key={ view.checked }
						view={ view }
						busy={ busy }
						send={ send }
						write={ write }
						check={ check }
					/>
				) : (
					<Waiting view={ view } busy={ busy } send={ send } />
				) }
			</div>
		</div>
	);
}
