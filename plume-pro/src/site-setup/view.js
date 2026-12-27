/**
 * Which screen the set-up is at. The state decides; `override` is where the
 * person has gone back to, or on to the last look before publishing.
 *
 * @param {Object} state    The set-up.
 * @param {string} override '', 'design', 'pages' or 'publish'.
 * @return {string} 'other', 'live', 'closed', 'business', 'design', 'pages', 'check' or 'publish'.
 */
export function viewOf( state, override ) {
	// A finished site is shown as live to anyone who may set one up.
	if ( ! state.mine ) {
		return 'live' === state.step && state.record ? 'live' : 'other';
	}
	if ( state.record && ( 'live' === state.step || ! state.sentence ) ) {
		return 'live';
	}
	// Publishing began and did not finish: only finishing it or putting it back
	// is left, and the person has to see what is live already.
	if ( state.record?.current ) {
		return state.record.undoing ? 'live' : 'publish';
	}
	// A reading that was refused is said on the screen that asked for it.
	const reading = 'existing' === state.kind && state.can?.write;
	if ( ! state.sentence && state.refusal && ! reading ) {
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
