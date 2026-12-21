/**
 * Loads the editor afresh: at `url` when given, else the current address.
 *
 * In its own module so tests can stand in for the navigation.
 *
 * @param {string} [url] Address to open.
 */
export function leaveFor( url ) {
	if ( url ) {
		window.location.assign( url );
		return;
	}
	window.location.reload();
}
