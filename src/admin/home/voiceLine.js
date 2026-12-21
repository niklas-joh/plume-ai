import { __, sprintf } from '@wordpress/i18n';

/**
 * Name of a locale's language, in the language the admin screen is shown in.
 *
 * @param {string} locale WordPress locale, for example `en_GB`.
 * @return {string} For example "British English", or '' when it cannot be named.
 */
function languageName( locale ) {
	const tag = String( locale || '' )
		.split( '_' )
		.slice( 0, 2 )
		.join( '-' );
	try {
		return (
			new Intl.DisplayNames( [ document.documentElement.lang || 'en' ], {
				type: 'language',
				fallback: 'none',
			} ).of( tag ) ?? ''
		);
	} catch {
		return '';
	}
}

/**
 * The line that says which voice and language a chat writes in. The server
 * already puts both in every request; this only says so.
 *
 * @param {Object}  [voice]          `plumeData.voice`.
 * @param {boolean} [voice.saved]    Whether a voice is saved.
 * @param {string}  [voice.language] Language typed by the owner, or ''.
 * @param {string}  [voice.locale]   Site locale.
 * @return {string} The line, or '' when there is nothing to say.
 *
 * @example
 * voiceLine( { saved: false, language: '', locale: 'en_GB' } ); // 'Writing in British English.'
 */
export function voiceLine( voice ) {
	if ( ! voice ) {
		return '';
	}
	const language = voice.language || languageName( voice.locale );
	if ( voice.saved ) {
		return language
			? sprintf(
					/* translators: %s: language name, e.g. "British English". */
					__( 'Using your saved voice and %s.', 'plume' ),
					language
				)
			: __( 'Using your saved voice.', 'plume' );
	}
	return language
		? sprintf(
				/* translators: %s: language name, e.g. "British English". */
				__( 'Writing in %s.', 'plume' ),
				language
			)
		: '';
}
