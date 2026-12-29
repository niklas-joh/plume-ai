import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { recordUpgradeClick } from './telemetry';
import './pro-hint.css';

// Lines closed on this screen, by where their close is saved. Kept here because
// an older card or reply still holds the link it was given before the close.
const closed = new Set();
const CLOSED_EVENT = 'plume:pro-hint-closed';

/**
 * One line about Plume Pro, under a finished piece of work or above a list it
 * bears on, until it is closed for good.
 *
 * @param {Object} props
 * @param {string} props.url       Where "See how" leads, from the server.
 * @param {string} props.text      The line itself.
 * @param {string} props.placement Name the click is recorded under.
 * @param {string} props.closePath REST path that closes this line for good.
 * @param {string} [props.screen]  Screen the click is recorded on.
 * @return {?ReactElement} Nothing once closed.
 * @example
 * <ProHint url={ url } text={ text } placement="chat_pages" closePath="/plume/v1/pages/hint" />
 */
export default function ProHint( {
	url,
	text,
	placement,
	closePath,
	screen = 'chat',
} ) {
	// Only there to draw again when a line is closed elsewhere on the screen.
	const [ , setClosings ] = useState( 0 );

	useEffect( () => {
		const redraw = () => setClosings( ( count ) => count + 1 );
		window.addEventListener( CLOSED_EVENT, redraw );
		return () => window.removeEventListener( CLOSED_EVENT, redraw );
	}, [] );

	if ( closed.has( closePath ) ) {
		return null;
	}

	return (
		<div className="plume-pro-hint">
			<p>
				{ text }{ ' ' }
				<a
					href={ url }
					onClick={ () => recordUpgradeClick( placement, screen ) }
				>
					{ __( 'See how.', 'plume' ) }
				</a>
			</p>
			<Button
				size="small"
				icon="no-alt"
				label={ __( 'Close', 'plume' ) }
				onClick={ () => {
					closed.add( closePath );
					window.dispatchEvent( new window.Event( CLOSED_EVENT ) );
					// A request that fails only means the line comes back.
					apiFetch( { path: closePath, method: 'POST' } ).catch(
						() => {}
					);
				} }
			/>
		</div>
	);
}
