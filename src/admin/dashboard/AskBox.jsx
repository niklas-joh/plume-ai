import { useId, useMemo, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { NEXT_STEP } from '../../shared/telemetry';
import {
	PROMPT_MAX_LENGTH,
	PROMPT_PARAM,
} from '../components/Chat/promptFromUrl';
import { isSafeHref, recordHomeClick } from './homeLinks';
import './home-ask.css';

/**
 * Where the ask box sends the person: Chat, with the text typed into its composer.
 *
 * @param {string} chatUrl Chat screen URL.
 * @param {string} text    What the person typed.
 * @return {string} The address to open.
 */
function chatAddress( chatUrl, text ) {
	const trimmed = text.trim().slice( 0, PROMPT_MAX_LENGTH );
	if ( ! trimmed ) {
		return chatUrl;
	}
	const joiner = chatUrl.includes( '?' ) ? '&' : '?';
	return `${ chatUrl }${ joiner }${ PROMPT_PARAM }=${ encodeURIComponent(
		trimmed
	) }`;
}

/**
 * "Tell Plume what you need": one box and three starters.
 *
 * Submitting opens Chat with the text already in the composer. Nothing is sent to an
 * AI from this page, so the person can still change the words before spending credits.
 * Shown only when the person may use Chat and its screen is available.
 *
 * @param {Object}  props
 * @param {boolean} props.canAsk  Whether Chat is on and the person may open it.
 * @param {string}  props.chatUrl Chat screen URL.
 * @param {Function} [props.navigate] Opens an address; the browser's own by default, replaceable in tests.
 * @return {ReactElement|null} The box, or nothing.
 *
 * @example
 * <AskBox canAsk chatUrl={ urls.chat } />
 */
export default function AskBox( {
	canAsk,
	chatUrl,
	navigate = ( address ) => window.location.assign( address ),
} ) {
	const inputId = useId();
	const inputRef = useRef( null );
	const [ text, setText ] = useState( '' );

	const starters = useMemo(
		() => [
			__( 'Write a post about…', 'plume' ),
			__( 'Improve the search listing of my latest post', 'plume' ),
			__( 'Plan my posts for next week', 'plume' ),
		],
		[]
	);

	if ( ! canAsk || ! isSafeHref( chatUrl ) ) {
		return null;
	}

	const submit = ( event ) => {
		event.preventDefault();
		recordHomeClick( NEXT_STEP.CHAT );
		navigate( chatAddress( chatUrl, text ) );
	};

	return (
		<section
			className="plume-home-ask"
			aria-label={ __( 'Ask Plume', 'plume' ) }
		>
			<form className="plume-home-ask__form" onSubmit={ submit }>
				<label className="screen-reader-text" htmlFor={ inputId }>
					{ __(
						'Tell Plume what you need, in your own words',
						'plume'
					) }
				</label>
				<input
					ref={ inputRef }
					id={ inputId }
					className="plume-home-ask__input"
					type="text"
					maxLength={ PROMPT_MAX_LENGTH }
					value={ text }
					placeholder={ __(
						'Tell Plume what you need, in your own words',
						'plume'
					) }
					onChange={ ( event ) => setText( event.target.value ) }
				/>
				<button
					type="submit"
					className="plume-dash-btn plume-dash-btn--primary plume-home-ask__submit"
				>
					{ __( 'Ask', 'plume' ) }
				</button>
			</form>
			<ul className="plume-home-ask__starters">
				{ starters.map( ( starter ) => (
					<li key={ starter }>
						<button
							type="button"
							className="plume-home-ask__starter"
							onClick={ () => {
								setText( starter );
								inputRef.current?.focus();
							} }
						>
							{ starter }
						</button>
					</li>
				) ) }
			</ul>
		</section>
	);
}
