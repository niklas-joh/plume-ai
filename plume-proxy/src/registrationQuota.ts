// src/registrationQuota.ts

/**
 * Durable Object that caps how many new sites can register: per client IP an
 * hour, and overall per UTC day. Two further objects of the class, `pictures` and
 * `cutouts`, count the pictures of a day (`takePicture()`) and the removed
 * backgrounds (`takeCutout()`); the three share no rows.
 *
 * Every new site costs two KV writes against the account's 1,000 a day, so
 * these caps are the exact guard on that budget. Rate limiting bindings cannot
 * do it (their period is 10 or 60 seconds, per location), and a KV counter
 * would cost a third write and could not increment atomically.
 *
 * One global object (`idFromName( 'global' )`): registration volume is low, so
 * about one call per new site in a single location is acceptable. The object
 * handles one request at a time, and `reserve()` never awaits between reading
 * and writing a row, so concurrent registrations cannot both take the last slot.
 * Rows for earlier hours and days are deleted on write, so no alarm is needed.
 *
 * The IP key is an HMAC of the client IP (or its IPv6 /48), so the raw address
 * is never stored, and an IPv4 address cannot be recovered without the secret.
 *
 * @since NEXT_VERSION
 */

import { DurableObject } from 'cloudflare:workers';
import { IPV4 } from './blocklist';
import { hmacSha256, toHex } from './signature';
import type { Env } from './types';

/** New sites one client IP (or IPv6 /48) may register in a UTC hour. @since NEXT_VERSION */
export const NEW_SITES_PER_IP_HOUR = 5;

/** Default for `REGISTRATION_DAILY_NEW_SITE_LIMIT`. @since NEXT_VERSION */
export const DEFAULT_DAILY_NEW_SITE_LIMIT = 200;

/**
 * Pictures `/v1/images` may start in a UTC day. Together with their safety checks they
 * stay within the daily Workers AI allocation, which the whole account shares.
 *
 * @since NEXT_VERSION
 */
export const PICTURE_LIMITS = {
	/** For all sites. */
	all: 60,
	/** For all Free sites together, which keeps the rest for Pro. */
	free: 40,
	/** For one site, by plan. */
	freeSite: 10,
	proSite: 30,
	/** Refused descriptions after which a site gets no more pictures that day. */
	refusalsPerSite: 5,
	/** Refused descriptions, across all sites, that give their place back. */
	refusalsReturned: 8,
} as const;

/**
 * Whether a picture may be started. The day goes back to `pictureRefused()`.
 *
 * @since NEXT_VERSION
 */
export type PicturePlace =
	| { ok: true; day: string }
	| { ok: false; reason: 'picture_limit_site' | 'picture_limit_all' };

/**
 * Photo backgrounds `/v1/images/background` may remove, the same for every plan. Cloudflare's
 * free Images plan allows 5,000 transformations a month for the whole account, so the overall
 * limits stay below that.
 *
 * @since NEXT_VERSION
 */
export const CUTOUT_LIMITS = {
	/** For one site, in a UTC calendar month. */
	siteMonth: 20,
	/** For all sites, in a UTC day. */
	allDay: 150,
	/** For all sites, in a UTC calendar month. */
	allMonth: 4000,
	/** Attempts of one site in a UTC day that have failed, or are still running. */
	unfinishedPerSite: 5,
} as const;

/**
 * Whether a background may be removed. The day and month go back to `cutoutFailed()`.
 *
 * @since NEXT_VERSION
 */
export type CutoutPlace =
	| { ok: true; day: string; month: string }
	| {
			ok: false;
			reason:
				| 'cutout_limit_site'
				| 'cutout_limit_day'
				| 'cutout_limit_month'
				| 'cutout_paused';
	  };

/**
 * Result of one reservation.
 *
 * @since NEXT_VERSION
 */
export type QuotaResult =
	| { ok: true }
	| { ok: false; reason: 'ip_hourly' | 'daily_cap' };

interface CountRow extends Record< string, SqlStorageValue > {
	count: number;
}

/**
 * The daily new-site limit from its var, or the default when it is missing or
 * not a positive integer.
 *
 * @since NEXT_VERSION
 * @param {string|undefined} raw `REGISTRATION_DAILY_NEW_SITE_LIMIT`.
 * @return {number} The limit.
 */
export function dailyNewSiteLimit( raw: string | undefined ): number {
	if ( typeof raw === 'string' && /^\d+$/.test( raw.trim() ) ) {
		const value = parseInt( raw.trim(), 10 );
		if ( value > 0 ) {
			return value;
		}
	}
	return DEFAULT_DAILY_NEW_SITE_LIMIT;
}

/**
 * The part of a client IP the caps count: the full address for IPv4, the /48
 * prefix for IPv6 (one customer can be given a whole /48). An IPv4-mapped
 * IPv6 address counts as its IPv4 address.
 *
 * @since NEXT_VERSION
 * @param {string} ip Client IP (`CF-Connecting-IP`), or 'unknown'.
 * @return {string} The address or prefix the caps count.
 */
export function ipBucket( ip: string ): string {
	const value = ip.trim().toLowerCase();
	if ( IPV4.test( value ) || ! value.includes( ':' ) ) {
		return value;
	}
	const hextets = expandIpv6( value.replace( /%.*$/, '' ) );
	if ( hextets === null ) {
		return value;
	}
	if (
		hextets.slice( 0, 5 ).every( ( h ) => h === 0 ) &&
		hextets[ 5 ] === 0xffff
	) {
		return [
			hextets[ 6 ] >> 8,
			hextets[ 6 ] & 0xff,
			hextets[ 7 ] >> 8,
			hextets[ 7 ] & 0xff,
		].join( '.' );
	}
	return (
		hextets
			.slice( 0, 3 )
			.map( ( h ) => h.toString( 16 ) )
			.join( ':' ) + '::/48'
	);
}

/**
 * Eight 16-bit groups of an IPv6 address, or null when it does not parse.
 *
 * @param {string} address Lower-case IPv6 address without a zone.
 * @return {number[]|null} The groups.
 */
function expandIpv6( address: string ): number[] | null {
	let text = address;
	const lastColon = text.lastIndexOf( ':' );
	const maybeV4 = text.slice( lastColon + 1 );
	if ( maybeV4.includes( '.' ) ) {
		if ( ! IPV4.test( maybeV4 ) ) {
			return null;
		}
		// A trailing dotted quad is two groups (`::ffff:1.2.3.4`).
		const [ a, b, c, d ] = maybeV4.split( '.' ).map( Number );
		text =
			text.slice( 0, lastColon + 1 ) +
			( ( a << 8 ) | b ).toString( 16 ) +
			':' +
			( ( c << 8 ) | d ).toString( 16 );
	}
	const halves = text.split( '::' );
	if ( halves.length > 2 ) {
		return null;
	}
	const parse = ( part: string ): number[] | null => {
		if ( part === '' ) {
			return [];
		}
		const groups = part.split( ':' );
		const out: number[] = [];
		for ( const group of groups ) {
			if ( ! /^[0-9a-f]{1,4}$/.test( group ) ) {
				return null;
			}
			out.push( parseInt( group, 16 ) );
		}
		return out;
	};
	const head = parse( halves[ 0 ] );
	const rest = halves.length === 2 ? parse( halves[ 1 ] ) : [];
	if ( head === null || rest === null ) {
		return null;
	}
	const given = head.length + rest.length;
	if ( halves.length === 1 ) {
		return given === 8 ? head : null;
	}
	if ( given > 7 ) {
		return null;
	}
	return [ ...head, ...new Array< number >( 8 - given ).fill( 0 ), ...rest ];
}

/**
 * The key the hourly cap counts a client under: the first 16 hex characters of
 * an HMAC of its IP bucket. The raw IP is never stored or logged.
 *
 * @since NEXT_VERSION
 * @param {string} ip     Client IP.
 * @param {string} secret `REGISTRATION_CHALLENGE_SECRET`.
 * @return {Promise<string>} 16 hex characters.
 */
export async function quotaIpKey( ip: string, secret: string ): Promise< string > {
	const mac = await hmacSha256(
		secret,
		new TextEncoder().encode( `reg-ip:${ ipBucket( ip ) }` )
	);
	return toHex( mac ).slice( 0, 16 );
}

/**
 * New-site caps. See the file header.
 *
 * @since NEXT_VERSION
 */
export class RegistrationQuota extends DurableObject< Env > {
	constructor( ctx: DurableObjectState, env: Env ) {
		super( ctx, env );
		ctx.storage.sql.exec(
			`CREATE TABLE IF NOT EXISTS quota (
				kind TEXT NOT NULL,
				bucket TEXT NOT NULL,
				key TEXT NOT NULL,
				count INTEGER NOT NULL,
				PRIMARY KEY (kind, bucket, key)
			)`
		);
	}

	/**
	 * Take one new-site slot if both caps allow it. Both counters are
	 * incremented together, or neither is.
	 *
	 * @since NEXT_VERSION
	 * @param {string} ipKey       From quotaIpKey().
	 * @param {number} nowSeconds  Current Unix time in seconds.
	 * @param {number} hourlyLimit New sites per IP key per UTC hour.
	 * @param {number} dailyLimit  New sites overall per UTC day.
	 * @return {Promise<QuotaResult>} Whether the slot was taken, and if not, why.
	 */
	async reserve(
		ipKey: string,
		nowSeconds: number,
		hourlyLimit: number,
		dailyLimit: number
	): Promise< QuotaResult > {
		// Synchronous from here to the end: nothing else can run in between.
		const iso = new Date( nowSeconds * 1000 ).toISOString();
		const day = iso.slice( 0, 10 );
		const hour = iso.slice( 0, 13 );

		if ( this.count( 'ip_hour', hour, ipKey ) >= hourlyLimit ) {
			return { ok: false, reason: 'ip_hourly' };
		}
		if ( this.count( 'day', day, '' ) >= dailyLimit ) {
			return { ok: false, reason: 'daily_cap' };
		}
		this.increment( 'ip_hour', hour, ipKey );
		this.increment( 'day', day, '' );
		this.ctx.storage.sql.exec(
			`DELETE FROM quota WHERE (kind = 'ip_hour' AND bucket < ?) OR (kind = 'day' AND bucket < ?)`,
			hour,
			day
		);
		return { ok: true };
	}

	/**
	 * Take a place for one picture, whatever comes of it, if every limit in
	 * `PICTURE_LIMITS` allows it.
	 *
	 * @since NEXT_VERSION
	 * @param {string}  siteKey    Stands for the site; never its token.
	 * @param {boolean} pro        Whether the site is on Pro.
	 * @param {number}  nowSeconds Current Unix time in seconds.
	 * @return {Promise<PicturePlace>} Whether a place was taken, and if not, why.
	 */
	async takePicture(
		siteKey: string,
		pro: boolean,
		nowSeconds: number
	): Promise< PicturePlace > {
		// Synchronous from here to the end: nothing else can run in between.
		const day = new Date( nowSeconds * 1000 ).toISOString().slice( 0, 10 );
		if (
			this.count( 'picture_site', day, siteKey ) >=
				( pro ? PICTURE_LIMITS.proSite : PICTURE_LIMITS.freeSite ) ||
			this.count( 'picture_refused_site', day, siteKey ) >=
				PICTURE_LIMITS.refusalsPerSite
		) {
			return { ok: false, reason: 'picture_limit_site' };
		}
		if (
			this.count( 'picture_all', day, '' ) >= PICTURE_LIMITS.all ||
			( ! pro &&
				this.count( 'picture_free', day, '' ) >= PICTURE_LIMITS.free )
		) {
			return { ok: false, reason: 'picture_limit_all' };
		}
		this.increment( 'picture_site', day, siteKey );
		this.increment( 'picture_all', day, '' );
		if ( ! pro ) {
			this.increment( 'picture_free', day, '' );
		}
		this.ctx.storage.sql.exec(
			`DELETE FROM quota WHERE kind LIKE 'picture%' AND bucket < ?`,
			day
		);
		return { ok: true, day };
	}

	/**
	 * Count a description the safety check refused. The first few of a day give their
	 * place back to the other sites, because nothing was drawn for them; the
	 * site itself never gets its own back.
	 *
	 * @since NEXT_VERSION
	 * @param {string}  siteKey As given to `takePicture()`.
	 * @param {boolean} pro     As given to `takePicture()`.
	 * @param {string}  day     From `takePicture()`.
	 * @return {Promise<void>}
	 */
	async pictureRefused(
		siteKey: string,
		pro: boolean,
		day: string
	): Promise< void > {
		this.increment( 'picture_refused_site', day, siteKey );
		if (
			this.count( 'picture_refused_all', day, '' ) >=
			PICTURE_LIMITS.refusalsReturned
		) {
			return;
		}
		this.increment( 'picture_refused_all', day, '' );
		this.increment( 'picture_all', day, '', -1 );
		if ( ! pro ) {
			this.increment( 'picture_free', day, '', -1 );
		}
	}

	/**
	 * Take a place for one removed background, if every limit in `CUTOUT_LIMITS` allows it.
	 * The attempt counts as unfinished until `cutoutDone()`, so requests sent side by side
	 * cannot all reach the AI before one of them has failed.
	 *
	 * @since NEXT_VERSION
	 * @param {string} siteKey    Stands for the site; never its token.
	 * @param {number} nowSeconds Current Unix time in seconds.
	 * @return {Promise<CutoutPlace>} Whether a place was taken, and if not, why.
	 */
	async takeCutout(
		siteKey: string,
		nowSeconds: number
	): Promise< CutoutPlace > {
		// Synchronous from here to the end: nothing else can run in between.
		const iso = new Date( nowSeconds * 1000 ).toISOString();
		const day = iso.slice( 0, 10 );
		const month = iso.slice( 0, 7 );

		if ( this.count( 'cutout_site', month, siteKey ) >= CUTOUT_LIMITS.siteMonth ) {
			return { ok: false, reason: 'cutout_limit_site' };
		}
		if (
			this.count( 'cutout_unfinished', day, siteKey ) >=
			CUTOUT_LIMITS.unfinishedPerSite
		) {
			return { ok: false, reason: 'cutout_paused' };
		}
		if ( this.count( 'cutout_month', month, '' ) >= CUTOUT_LIMITS.allMonth ) {
			return { ok: false, reason: 'cutout_limit_month' };
		}
		if ( this.count( 'cutout_day', day, '' ) >= CUTOUT_LIMITS.allDay ) {
			return { ok: false, reason: 'cutout_limit_day' };
		}
		this.increment( 'cutout_site', month, siteKey );
		this.increment( 'cutout_unfinished', day, siteKey );
		this.increment( 'cutout_month', month, '' );
		this.increment( 'cutout_day', day, '' );
		this.ctx.storage.sql.exec(
			`DELETE FROM quota WHERE (kind IN ('cutout_day', 'cutout_unfinished') AND bucket < ?)
				OR (kind IN ('cutout_site', 'cutout_month') AND bucket < ?)`,
			day,
			month
		);
		return { ok: true, day, month };
	}

	/**
	 * The background was removed: the attempt no longer counts towards the pause.
	 *
	 * @since NEXT_VERSION
	 * @param {string} siteKey As given to `takeCutout()`.
	 * @param {string} day     From `takeCutout()`.
	 * @return {Promise<void>}
	 */
	async cutoutDone( siteKey: string, day: string ): Promise< void > {
		this.increment( 'cutout_unfinished', day, siteKey, -1 );
	}

	/**
	 * Nothing was made: give the places in the limits back. The attempt stays counted as
	 * unfinished, so a photo that keeps failing is not sent again and again.
	 *
	 * @since NEXT_VERSION
	 * @param {string} siteKey As given to `takeCutout()`.
	 * @param {string} day     From `takeCutout()`.
	 * @param {string} month   From `takeCutout()`.
	 * @return {Promise<void>}
	 */
	async cutoutFailed(
		siteKey: string,
		day: string,
		month: string
	): Promise< void > {
		this.increment( 'cutout_site', month, siteKey, -1 );
		this.increment( 'cutout_month', month, '', -1 );
		this.increment( 'cutout_day', day, '', -1 );
	}

	private count( kind: string, bucket: string, key: string ): number {
		return (
			this.ctx.storage.sql
				.exec< CountRow >(
					'SELECT count FROM quota WHERE kind = ? AND bucket = ? AND key = ?',
					kind,
					bucket,
					key
				)
				.toArray()[ 0 ]?.count ?? 0
		);
	}

	private increment(
		kind: string,
		bucket: string,
		key: string,
		by = 1
	): void {
		this.ctx.storage.sql.exec(
			`INSERT INTO quota (kind, bucket, key, count) VALUES (?, ?, ?, ?)
			ON CONFLICT(kind, bucket, key) DO UPDATE SET count = count + excluded.count`,
			kind,
			bucket,
			key,
			by
		);
	}
}
