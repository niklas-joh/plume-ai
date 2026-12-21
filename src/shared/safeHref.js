/**
 * Whether a link may be rendered. Server data is trusted today; this guards a
 * later feed of actions. Script and data URLs and scheme relative forms (`//host`,
 * `/\host`, and the same with a tab or newline, which browsers strip) are dropped.
 * The host is not checked.
 *
 * @param {string|undefined} url Value of an action `url`.
 * @return {boolean} True when the link is safe to render.
 *
 * @example
 * isSafeHref( '/wp-admin/admin.php?page=plume-seo' ); // true
 * isSafeHref( '//evil.test' ); // false
 */
export function isSafeHref( url ) {
	return (
		typeof url === 'string' && /^(https?:\/\/|\/(?![/\\\s]))/i.test( url )
	);
}
