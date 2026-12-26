/**
 * Changes made on the Voice and Features tabs that have not been saved yet.
 *
 * A draft holds only what differs from the saved settings, by setting name. For
 * `tool_permissions` it is a map of action to mode, the shape the server accepts.
 */

/**
 * Lay a partial change over the settings, the way the server applies it.
 *
 * @param {Object} settings Settings as the server reports them.
 * @param {Object} patch    Settings to change, as they are sent to the server.
 * @return {Object} New settings.
 */
export function applyPatch( settings, patch ) {
	const next = { ...settings, ...patch };
	if ( patch.api_keys && settings?.api_keys ) {
		next.api_keys = { ...settings.api_keys, ...patch.api_keys };
	}
	// The list is rows, the patch is one mode per action: update the rows.
	if (
		patch.tool_permissions &&
		Array.isArray( settings?.tool_permissions )
	) {
		next.tool_permissions = settings.tool_permissions.map( ( row ) => ( {
			...row,
			mode: patch.tool_permissions[ row.action ] ?? row.mode,
		} ) );
	}
	return next;
}

/**
 * Whether two values of a setting are the same. The order of a list does not matter.
 *
 * @param {string|boolean|string[]} first  One value.
 * @param {string|boolean|string[]} second The other.
 * @return {boolean} True when saving one over the other would change nothing.
 */
function isSame( first, second ) {
	if ( Array.isArray( first ) && Array.isArray( second ) ) {
		return (
			first.length === second.length &&
			JSON.stringify( [ ...first ].sort() ) ===
				JSON.stringify( [ ...second ].sort() )
		);
	}
	return first === second;
}

/**
 * Drop every change that the saved settings already hold.
 *
 * @param {Object} draft Unsaved changes.
 * @param {Object} saved Settings as the server reports them.
 * @return {Object} The changes that are still unsaved.
 */
export function pruneDraft( draft, saved ) {
	const next = {};
	Object.entries( draft ).forEach( ( [ name, value ] ) => {
		if ( name === 'tool_permissions' ) {
			const modes = Object.fromEntries(
				( saved?.tool_permissions ?? [] ).map( ( row ) => [
					row.action,
					row.mode,
				] )
			);
			const changed = Object.entries( value ).filter(
				( [ action, mode ] ) => modes[ action ] !== mode
			);
			if ( changed.length ) {
				next[ name ] = Object.fromEntries( changed );
			}
		} else if ( ! isSame( value, saved?.[ name ] ) ) {
			next[ name ] = value;
		}
	} );
	return next;
}

/**
 * Add a change to the draft. A setting put back to its saved value leaves it.
 *
 * @param {Object} draft Unsaved changes.
 * @param {Object} patch The new change.
 * @param {Object} saved Settings as the server reports them.
 * @return {Object} New draft.
 */
export function addToDraft( draft, patch, saved ) {
	const merged = { ...draft, ...patch };
	if ( patch.tool_permissions ) {
		merged.tool_permissions = {
			...draft.tool_permissions,
			...patch.tool_permissions,
		};
	}
	return pruneDraft( merged, saved );
}
