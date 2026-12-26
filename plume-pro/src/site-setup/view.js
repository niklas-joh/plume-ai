/**
 * Which screen the set-up is at. The state decides; `override` is where the
 * person has gone back to, or on to the last look before publishing.
 *
 * @param {Object} state    The set-up.
 * @param {string} override '', 'design', 'pages' or 'publish'.
 * @return {string} 'other', 'live', 'closed', 'business', 'design', 'pages', 'check' or 'publish'.
 */
export function viewOf( state, override ) {
	if ( ! state.mine ) {
		return 'other';
	}
	if ( state.record && ( 'live' === state.step || ! state.sentence ) ) {
		return 'live';
	}
	if ( ! state.sentence && state.refusal ) {
		return 'closed';
	}
	if ( ! state.pages.length || 'business' === state.step ) {
		return 'business';
	}
	if ( 'publish' === override ) {
		return 'check' === state.step ? 'publish' : state.step;
	}
	return override || state.step;
}
