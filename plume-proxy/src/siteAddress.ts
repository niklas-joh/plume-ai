// src/siteAddress.ts

/**
 * One form for the many ways a site address can be written, so that a site keeps
 * one registration. Used only for the `site_url:` KV key: `SiteRecord.site_url`
 * and the verification callback keep the address as the site sent it.
 *
 * @since NEXT_VERSION
 */

import { comparableSite } from './freemius/link';

/** Percent-encoded characters that mean the same written plainly (RFC 3986). */
const UNRESERVED = /^[A-Za-z0-9._~-]$/;

/**
 * The canonical address of a site: `comparableSite()` (no scheme, lower-case
 * host, no `www.`, no trailing dot or slash), then in the path plain spellings
 * for unreserved percent-encoding, single slashes and no `/index.php` ending.
 * Path letter case is kept: a server may treat two spellings as two sites, and
 * merging them would hand one site's token to the other.
 *
 * @since NEXT_VERSION
 * @param {string} url A parseable http(s) site URL.
 * @return {string} The address as an https URL.
 */
export function canonicalSiteUrl( url: string ): string {
	const address = comparableSite( url ) ?? url;
	const slash = address.indexOf( '/' );
	if ( slash === -1 ) {
		return `https://${ address }`;
	}
	const path = address
		.slice( slash )
		.replace( /%([0-9a-f]{2})/gi, ( match, hex: string ) => {
			const char = String.fromCharCode( parseInt( hex, 16 ) );
			return UNRESERVED.test( char ) ? char : match.toUpperCase();
		} )
		.replace( /\/{2,}/g, '/' )
		.replace( /\/+$/, '' )
		.replace( /(\/index\.php)+$/i, '' );
	return `https://${ address.slice( 0, slash ) }${ path }`;
}

/**
 * The addresses an existing registration may be stored under, in the order to
 * try them: as sent (so a site that matches today gets the same record), then
 * canonical, then the other forms older registrations used.
 *
 * @since NEXT_VERSION
 * @param {string} url A parseable http(s) site URL.
 * @return {string[]} Distinct addresses.
 */
export function siteUrlCandidates( url: string ): string[] {
	const canonical = canonicalSiteUrl( url );
	const address = canonical.slice( 'https://'.length );
	return [
		...new Set( [
			url,
			canonical,
			`https://www.${ address }`,
			`http://${ address }`,
			`http://www.${ address }`,
		] ),
	];
}
