// In wp-admin the page's own address is the site's. The card an AI app draws has no
// site around it, so it says which site it shows, and it loads nothing from anywhere.
let outside = '';

/**
 * Say which site the content belongs to, for a view drawn outside wp-admin.
 *
 * @param {string} url Any address of the site.
 */
export function setOutsideAddress( url ) {
	outside = url;
}

/**
 * @return {boolean} Whether the view is outside wp-admin, so no picture or file may load.
 */
export function loadsNothing() {
	return outside !== '';
}

/**
 * @return {string} The address relative ones are read against.
 */
export function siteAddress() {
	return outside || `${ window.location.origin }/`;
}
