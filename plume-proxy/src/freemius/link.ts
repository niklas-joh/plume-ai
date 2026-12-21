// src/freemius/link.ts

import type { Env, SiteRecord } from '../types';
import { authenticateRequest } from '../auth';
import { jsonResponse } from '../http';
import { allowed } from '../rateLimit';
import { readTierSyncSecret } from '../tierSync';
import { getInstall, getLicense, normaliseFreemiusId, type FreemiusApiResult } from './api';

/** Install fields the link check needs. Asking for only these keeps the install's secret key out of the Worker. */
const INSTALL_FIELDS = [ 'id', 'plugin_id', 'url', 'license_id', 'is_active', 'is_uninstalled' ] as const;

/** Seconds a refused site is told to wait. The limiter allows one check a minute per site. */
const RETRY_AFTER_SECONDS = 60;

/** Largest request body accepted, in bytes. The body is two ids. */
const MAX_LINK_BODY_BYTES = 1_024;


type Json = Record< string, unknown >;

/**
 * Parse a Freemius date-time, which is UTC and written either `YYYY-MM-DD HH:MM:SS`
 * or as ISO 8601.
 *
 * @since NEXT_VERSION
 * @param {string} value Date-time text from a Freemius object.
 * @return {number|null} Milliseconds since the epoch, or null when it cannot be read.
 */
export function parseFreemiusDate( value: string ): number | null {
	const text = value.trim();
	if ( ! /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/.test( text ) ) {
		return null;
	}
	const iso = text.replace( ' ', 'T' );
	const ms = Date.parse( /(Z|[+-]\d{2}:?\d{2})$/.test( iso ) ? iso : `${ iso }Z` );
	return Number.isNaN( ms ) ? null : ms;
}

/**
 * Where a site lives, for comparing a registered site with a Freemius install: the host
 * (lower case, no trailing dot, no leading `www.`), the port when it is not the scheme's
 * default, and the path exactly as written but for a trailing slash. The scheme is ignored.
 * The path counts because registration allows subdirectory installs, so two owners can
 * share one host, and a path can be case sensitive. Anything looser than what registration
 * proved fails closed: the owner sees `site_mismatch` rather than someone else's licence.
 *
 * @since NEXT_VERSION
 * @param {unknown} url Site URL.
 * @return {string|null} For example `example.org/ClientA`, or null when the value is not a usable URL.
 */
export function comparableSite( url: unknown ): string | null {
	if ( typeof url !== 'string' ) {
		return null;
	}
	try {
		const parsed = new URL( url.trim() );
		const host = parsed.hostname.toLowerCase().replace( /\.+$/, '' ).replace( /^www\./, '' );
		return host === '' ? null : host + ( parsed.port ? `:${ parsed.port }` : '' ) + parsed.pathname.replace( /\/+$/, '' );
	} catch {
		return null;
	}
}

/**
 * Why a licence does not grant the Pro allowance, or null when it does.
 *
 * An expired licence grants nothing even when Freemius still lets the buyer use
 * the Pro code (`is_block_features` false): the managed service costs money to run.
 *
 * @since NEXT_VERSION
 * @param {Json}   licence   Freemius licence object.
 * @param {string} productId Plume Pro's Freemius product id.
 * @param {Env}    env       Worker env (reads FREEMIUS_ACCEPT_SANDBOX).
 * @param {number} now       Current time in milliseconds.
 * @return {string|null} A reason code, or null for a valid licence.
 */
export function licenceRefusal( licence: Json, productId: string, env: Env, now: number ): string | null {
	if ( normaliseFreemiusId( licence.plugin_id ) !== productId ) {
		return 'licence_other_product';
	}
	if ( licence.is_cancelled === true ) {
		return 'licence_cancelled';
	}
	// Documented: 0 production, 1 sandbox. Production must be stated, so a licence with no
	// marker never counts. Sandbox licences count on the dev Worker only.
	if ( env.FREEMIUS_ACCEPT_SANDBOX !== '1' && String( licence.environment ) !== '0' ) {
		return String( licence.environment ) === '1' ? 'licence_sandbox' : 'licence_environment_unknown';
	}
	// Documented: null is a lifetime licence. Anything else is a date. A date this code cannot
	// read is not treated as expired: that would lower every paying site if Freemius changed
	// its format. The caller answers 502 and changes nothing.
	if ( licence.expiration !== null && licence.expiration !== undefined ) {
		const expires = typeof licence.expiration === 'string' ? parseFreemiusDate( licence.expiration ) : null;
		if ( expires === null ) {
			// Not a refusal reason code: the caller turns this into a 502 rather than 200 { reason }.
			return 'licence_expiry_unreadable';
		}
		if ( expires <= now ) {
			return 'licence_expired';
		}
	}
	return null;
}

/** What reading an install's licence concluded: why it grants nothing (null when it does), or a failure to read. */
export type InstallVerdict = { reason: string | null } | { failure: 'freemius_unavailable' | 'licence_unreadable' };

/**
 * Decide whether an install, as Freemius describes it, currently grants the Pro allowance.
 * The route and the webhook both use this, so they cannot disagree about a licence.
 *
 * The caller has already matched the install to the product and to the registered site.
 *
 * @since NEXT_VERSION
 * @param {Json}        install     Install object from Freemius.
 * @param {string}      productId   Plume Pro's Freemius product id.
 * @param {Env}         env         Worker env.
 * @param {number}      now         Current time in milliseconds.
 * @param {Function}    readLicence Reads a licence by id. Defaults to one Freemius call; a webhook
 *                                  passes a memoised reader so one event reads each licence once.
 * @return {Promise<InstallVerdict>} A reason code (null for a valid licence) or a read failure.
 */
export async function installVerdict(
	install: Json,
	productId: string,
	env: Env,
	now: number,
	readLicence: ( id: string ) => Promise< FreemiusApiResult > = ( id ) => getLicense( id, env )
): Promise< InstallVerdict > {
	if ( install.is_uninstalled === true || install.is_active === false ) {
		return { reason: 'install_inactive' };
	}
	const licenceId = normaliseFreemiusId( install.license_id );
	if ( licenceId === null ) {
		return { reason: 'no_licence' };
	}
	const licenceResult = await readLicence( licenceId );
	if ( ! licenceResult.ok && licenceResult.status !== 404 ) {
		console.warn( 'freemius_link', { outcome: 'freemius_unavailable', status: licenceResult.status } );
		return { failure: 'freemius_unavailable' };
	}
	const reason = licenceResult.ok ? licenceRefusal( licenceResult.data, productId, env, now ) : 'licence_not_found';
	if ( reason === 'licence_expiry_unreadable' ) {
		console.warn( 'freemius_link', { outcome: reason } );
		return { failure: 'licence_unreadable' };
	}
	return { reason };
}

/**
 * The tier a site holds after a check, and whether this check is what raised it.
 * Only a free site is raised, and only a site this code raised is lowered, never one that
 * came by another route (such as `pro_byok`).
 *
 * @since NEXT_VERSION
 * @param {SiteRecord} current Site record as it is now.
 * @param {boolean}    linked  Whether the licence grants the Pro allowance.
 * @return {{ tier: SiteRecord['tier'], raised: boolean }} The tier to hold, and whether it was raised by Freemius.
 */
function decideTier( current: SiteRecord, linked: boolean ): { tier: SiteRecord[ 'tier' ]; raised: boolean } {
	let raised = current.freemius?.raised === true && current.tier === 'pro_managed';
	let tier = current.tier;
	if ( linked && tier === 'free' ) {
		tier = 'pro_managed';
		raised = true;
	} else if ( ! linked && raised ) {
		tier = 'free';
		raised = false;
	}
	return { tier, raised };
}

/**
 * Whether a site's stored Freemius state already matches what a fresh check found.
 * The route additionally requires `before.checked_at >= monthStart( now )`.
 *
 * @since NEXT_VERSION
 * @param {SiteRecord}         current    Site record as it is now.
 * @param {string}             installId  Computed install id.
 * @param {string|null}        licenceId  Computed licence id.
 * @param {boolean}            linked     Whether the licence grants Pro.
 * @param {boolean}            raised     Whether the site was raised by Freemius.
 * @param {SiteRecord['tier']} tier       Computed tier.
 * @return {boolean} True when the five core fields are unchanged and no write is needed.
 */
function freemiusUnchanged(
	current: SiteRecord,
	installId: string,
	licenceId: string | null,
	linked: boolean,
	raised: boolean,
	tier: SiteRecord[ 'tier' ]
): boolean {
	const before = current.freemius;
	return (
		before !== undefined &&
		before.install_id === installId &&
		before.license_id === licenceId &&
		before.linked === linked &&
		before.raised === raised &&
		current.tier === tier
	);
}

/**
 * Handle `POST /v1/licence/link`: a site says which Freemius install it is, and the
 * Worker confirms it with Freemius before the site holds the Pro tier.
 *
 * Nothing the site sends is trusted. The Worker reads the install and its licence
 * from Freemius, and the install's URL must be on the same host as the site's
 * registered URL, which registration proved the site controls. Without that check
 * any registered site could name someone else's install id, which are small integers.
 * A licence's other installs are unaffected; each site links on its own.
 *
 * Off unless `FREEMIUS_LINK_ENABLED` is `1`. Raises a free site to `pro_managed` and, on a
 * later check that finds the licence invalid, lowers a site this check raised. It never
 * touches a `pro_byok` site. A Freemius webhook (`reconcileInstall`)
 * lowers and raises it between checks.
 *
 * @since NEXT_VERSION
 * @param {Request} request Incoming Worker request.
 * @param {Env}     env     Worker environment bindings.
 * @return {Promise<Response>} JSON `{ linked, tier, reason? }`, or an error.
 */
export async function handleLicenceLink( request: Request, env: Env ): Promise< Response > {
	// 503, not 4xx: the plugin retries later, and nothing is lost while this is off.
	const productId = normaliseFreemiusId( env.FREEMIUS_PRODUCT_ID );
	if ( env.FREEMIUS_LINK_ENABLED !== '1' || ! productId || ! env.FREEMIUS_API_TOKEN ) {
		return jsonResponse( { error: 'not_enabled' }, 503 );
	}

	const auth = await authenticateRequest( request, env );
	if ( ! auth.authenticated || ! auth.site_token || ! auth.record ) {
		return jsonResponse( { error: 'Unauthorised' }, 401 );
	}

	const declared = Number( request.headers.get( 'Content-Length' ) ?? 0 );
	const raw = Number.isNaN( declared ) || declared > MAX_LINK_BODY_BYTES ? '' : await request.text();
	let body: Json | null = null;
	try {
		const parsed: unknown = new TextEncoder().encode( raw ).length <= MAX_LINK_BODY_BYTES ? JSON.parse( raw ) : null;
		body = parsed !== null && typeof parsed === 'object' && ! Array.isArray( parsed ) ? ( parsed as Json ) : null;
	} catch {
		body = null;
	}
	const installId = normaliseFreemiusId( body?.install_id );
	if ( ! body || ! installId ) {
		return jsonResponse( { error: 'invalid_install_id' }, 400 );
	}

	// One check a minute per site, whatever it asks about and however it ends, so a site cannot
	// spend the shared Freemius API token by trying one install id after another. The limiter is
	// in memory at the edge (the account has few KV writes a day) and per location.
	if ( ! ( await allowed( env.LICENCE_LINK_LIMITER, auth.site_token ) ) ) {
		return jsonResponse( { error: 'too_soon' }, 429, { 'Retry-After': String( RETRY_AFTER_SECONDS ) } );
	}

	const now = Date.now();
	const installResult = await getInstall( installId, env, INSTALL_FIELDS );
	if ( ! installResult.ok && installResult.status !== 404 ) {
		console.warn( 'freemius_link', { outcome: 'freemius_unavailable', status: installResult.status } );
		return jsonResponse( { error: 'freemius_unavailable' }, 502 );
	}
	// An install Freemius does not have answers like one on another site, so the route does
	// not tell a caller which install ids exist.
	const install = installResult.ok ? installResult.data : null;

	const siteKey = comparableSite( auth.record.site_url );
	if (
		install === null ||
		normaliseFreemiusId( install.plugin_id ) !== productId ||
		siteKey === null ||
		siteKey !== comparableSite( install.url )
	) {
		console.warn( 'freemius_link', { outcome: 'site_mismatch' } );
		return jsonResponse( { error: 'site_mismatch' }, 403 );
	}

	const licenceId = normaliseFreemiusId( install.license_id );
	const sentLicenceId = normaliseFreemiusId( body.license_id );
	if ( sentLicenceId !== null && licenceId !== null && sentLicenceId !== licenceId ) {
		// The plugin's copy of its Freemius data is stale. It should sync and ask again.
		return jsonResponse( { error: 'licence_mismatch' }, 409 );
	}

	const verdict = await installVerdict( install, productId, env, now );
	if ( 'failure' in verdict ) {
		return jsonResponse( { error: verdict.failure }, 502 );
	}
	const reason = verdict.reason;
	const linked = reason === null;

	const key = `site:${ auth.site_token }`;
	let current = auth.record;
	if ( linked ) {
		// Only a free site, or one this check raised, takes the install. Another tier gains nothing.
		const wantsInstall = current.tier === 'free' || current.freemius?.raised === true;
		if ( wantsInstall && ( await claimInstall( env, auth.site_token, installId, siteKey, now ) ) === 'held' ) {
			console.warn( 'freemius_link', { outcome: 'install_held' } );
			return jsonResponse( { error: 'install_held' }, 409 );
		}
		if ( wantsInstall && licenceId !== null ) {
			// A licence webhook names a licence, not its installs, so remember which installs it has.
			await indexLicence( env, licenceId, installId );
		}
	}

	// The Freemius reads and the claim took a while. Decide from the record as it is now, not as it
	// was at auth, so a tier change that landed meanwhile is not undone. KV has no
	// compare-and-set and a read can come from the edge cache for up to a minute, so an upgrade
	// from another location can still be missed: the route is a second writer of this record.
	current = ( await env.USAGE_KV.get< SiteRecord >( key, 'json' ) ) ?? current;
	const { tier, raised } = decideTier( current, linked );
	// The account has few KV writes a day, so an unchanged answer is written once a month (which
	// keeps `checked_at` fresh for claimInstall) rather than on every check.
	const unchanged =
		freemiusUnchanged( current, installId, licenceId, linked, raised, tier ) &&
		( current.freemius?.checked_at ?? 0 ) >= monthStart( now );
	if ( ! unchanged ) {
		const updated: SiteRecord = {
			...current,
			tier,
			freemius: { install_id: installId, license_id: licenceId, linked, raised, checked_at: now },
		};
		await env.USAGE_KV.put( key, JSON.stringify( updated ) );
	}

	console.log( 'freemius_link', { outcome: linked ? 'linked' : reason, tier } );
	return jsonResponse( linked ? { linked, tier } : { linked, tier, reason } );
}

/**
 * Start of the UTC month containing a time.
 *
 * @since NEXT_VERSION
 * @param {number} now Milliseconds since the epoch.
 * @return {number} Milliseconds since the epoch of 00:00 UTC on the first of that month.
 */
function monthStart( now: number ): number {
	const date = new Date( now );
	return Date.UTC( date.getUTCFullYear(), date.getUTCMonth(), 1 );
}

/**
 * Take the install for this site, so one install funds one registration.
 *
 * Credits are counted per site token, so an install linked from several registrations of
 * one site (http and https, with and without www) would hand out the allowance once for
 * each. The install is refused while another registration at the same address holds it
 * and checked in this UTC month. A registration at a different address is not the
 * install's site any more (the owner moved), and one that has not checked this month has
 * been replaced; both are lowered and the install moves. The claim is written before the
 * tier is granted, and two requests in the same instant can still both pass.
 *
 * @since NEXT_VERSION
 * @param {Env}    env       Worker env.
 * @param {string} token     Site token asking for the install.
 * @param {string} installId Freemius install id.
 * @param {string} siteKey   comparableSite() of the asking site, already matched to the install.
 * @param {number} now       Current time in milliseconds.
 * @return {Promise<'ok'|'held'>} `held` when another live registration has it.
 */
async function claimInstall(
	env: Env,
	token: string,
	installId: string,
	siteKey: string,
	now: number
): Promise< 'ok' | 'held' > {
	const installKey = `freemius:install:${ installId }`;
	const holder = await env.USAGE_KV.get( installKey );
	if ( holder === token ) {
		return 'ok';
	}
	const previous = holder ? await env.USAGE_KV.get< SiteRecord >( `site:${ holder }`, 'json' ) : null;
	if ( previous?.freemius?.install_id === installId && previous.freemius.raised ) {
		const sameAddress = comparableSite( previous.site_url ) === siteKey;
		if ( sameAddress && previous.freemius.checked_at >= monthStart( now ) ) {
			return 'held';
		}
		await env.USAGE_KV.put(
			`site:${ holder }`,
			JSON.stringify( {
				...previous,
				tier: previous.tier === 'pro_managed' ? 'free' : previous.tier,
				freemius: { ...previous.freemius, linked: false, raised: false },
			} )
		);
	}
	await env.USAGE_KV.put( installKey, token );
	return 'ok';
}

/**
 * Most installs one licence is remembered with. Plume Pro sells 1 site (annual and monthly), 5 sites
 * and 20 sites. 50 lets a 20 site licence keep its live sites through about 30 reinstalls or moves.
 * Dead ids are cheap to re-check (one or two KV reads, no Freemius call), so the larger list is
 * affordable. Sites past the newest 50 are only re-checked by their own daily link check.
 */
export const MAX_INDEXED_INSTALLS = 50;

/**
 * Most installs a single webhook invocation re-checks itself; the rest of a licence is handed to the
 * licence's reconcile queue. Workers Free allows 50 subrequests per invocation and KV calls count.
 * One install costs at most 12 in the worst case: 7 own KV calls, 2 Freemius reads (api.ts retries a
 * 5xx once) and 3 tier push attempts. Three installs plus the index read, the hand-over and two
 * licence reads come to 40, which leaves headroom. Plume Pro sells 1, 5 and 20 sites.
 */
export const MAX_INSTALLS_PER_EVENT = 3;

/**
 * A licence reader that asks Freemius once per licence id, however many installs share it. Callers
 * create one per event (or per queue batch), so a licence is read once and never held across events.
 *
 * @since NEXT_VERSION
 * @param {Env} env Worker env.
 * @return {Function} Reader that returns the same promise for the same licence id.
 */
export function makeLicenceReader( env: Env ): ( id: string ) => Promise< FreemiusApiResult > {
	const licences = new Map< string, Promise< FreemiusApiResult > >();
	return ( id: string ): Promise< FreemiusApiResult > => {
		let read = licences.get( id );
		if ( ! read ) {
			read = getLicense( id, env );
			licences.set( id, read );
		}
		return read;
	};
}

/**
 * Remember that an install belongs to a licence: `freemius:license:{id}` holds a JSON list of
 * install ids. A webhook for a licence reads it to find the sites to re-check. Written only
 * when the install is new to the list, so the daily checks cost no writes.
 *
 * @since NEXT_VERSION
 * @param {Env}    env       Worker env.
 * @param {string} licenceId Freemius licence id.
 * @param {string} installId Freemius install id.
 * @return {Promise<void>}
 */
async function indexLicence( env: Env, licenceId: string, installId: string ): Promise< void > {
	const known = await readLicenceIndex( env, licenceId );
	if ( known.includes( installId ) ) {
		return;
	}
	await env.USAGE_KV.put(
		`freemius:license:${ licenceId }`,
		JSON.stringify( [ ...known, installId ].slice( -MAX_INDEXED_INSTALLS ) )
	);
}

/**
 * Install ids remembered for a licence. A list that cannot be parsed counts as empty, so a bad
 * entry costs speed, not correctness: the licence's sites are still reached through an install
 * event, and through the link route when a site next checks. A storage failure is not hidden: it
 * throws, so the webhook answers 502 and Freemius retries.
 *
 * @since NEXT_VERSION
 * @param {Env}    env       Worker env.
 * @param {string} licenceId Freemius licence id.
 * @return {Promise<string[]>} Install ids.
 */
export async function readLicenceIndex( env: Env, licenceId: string ): Promise< string[] > {
	try {
		const raw: unknown = await env.USAGE_KV.get( `freemius:license:${ licenceId }`, 'json' );
		return Array.isArray( raw )
			? raw.map( ( id ) => normaliseFreemiusId( id ) ).filter( ( id ): id is string => id !== null )
			: [];
	} catch ( error ) {
		if ( error instanceof SyntaxError ) {
			return [];
		}
		throw error;
	}
}

/**
 * Read a site record for a webhook. A record that cannot be parsed is treated as absent, with the
 * error name logged: retrying the event would fail the same way, and a 502 for every later event
 * could make Freemius back off from the whole endpoint. Any other failure (a storage error or
 * limit) is rethrown, so the event is answered 502 and retried.
 *
 * @param {Env}    env Worker env.
 * @param {string} key KV key of the site record.
 * @return {Promise<SiteRecord|null>} The record, or null when absent or unreadable.
 */
async function readSiteRecord( env: Env, key: string ): Promise< SiteRecord | null > {
	try {
		return await env.USAGE_KV.get< SiteRecord >( key, 'json' );
	} catch ( error ) {
		if ( ! ( error instanceof SyntaxError ) ) {
			throw error;
		}
		console.warn( 'freemius_reconcile', { outcome: 'site_record_unreadable', error: error.name } );
		return null;
	}
}

/** What re-checking one install concluded. */
export type ReconcileResult =
	| { status: 'no_site' }
	| { status: 'failed'; error: 'freemius_unavailable' | 'licence_unreadable' }
	| {
			status: 'unchanged' | 'raised' | 'lowered';
			reason: string | null;
			/** Set when the tier changed and the site should be told. */
			push: { site_url: string; secret: string; tier: SiteRecord[ 'tier' ] } | null;
	  };

/**
 * Re-check one linked install from fresh Freemius reads, for a webhook. Nothing in the event is
 * trusted: the site, install and licence are all read again, and the same rules as the link
 * route decide, so the two cannot disagree.
 *
 * Only an install that a site has already claimed through the route is touched. A webhook
 * can lower such a site (licence expired, cancelled, refunded, install gone or moved) or
 * raise one again (a renewal) without waiting for a later check from the plugin, but it can never
 * give the allowance to a site that has not asked for it.
 *
 * @since NEXT_VERSION
 * @param {Env}      env         Worker env.
 * @param {string}   installId   Freemius install id.
 * @param {number}   now         Current time in milliseconds.
 * @param {Function} readLicence Licence reader, memoised per event by the caller.
 * @return {Promise<ReconcileResult>} The outcome.
 */
export async function reconcileInstall(
	env: Env,
	installId: string,
	now: number,
	readLicence: ( id: string ) => Promise< FreemiusApiResult >
): Promise< ReconcileResult > {
	const productId = normaliseFreemiusId( env.FREEMIUS_PRODUCT_ID );
	const holder = await env.USAGE_KV.get( `freemius:install:${ installId }` );
	if ( ! productId || ! holder ) {
		return { status: 'no_site' };
	}
	const key = `site:${ holder }`;
	const record = await readSiteRecord( env, key );
	if ( ! record || record.freemius?.install_id !== installId ) {
		return { status: 'no_site' };
	}

	const installResult = await getInstall( installId, env, INSTALL_FIELDS );
	if ( ! installResult.ok && installResult.status !== 404 ) {
		console.warn( 'freemius_reconcile', { outcome: 'freemius_unavailable', status: installResult.status } );
		return { status: 'failed', error: 'freemius_unavailable' };
	}
	const install = installResult.ok ? installResult.data : null;

	let reason: string | null;
	let licenceId = record.freemius.license_id;
	const siteKey = comparableSite( record.site_url );
	if ( install === null ) {
		reason = 'install_not_found';
	} else if (
		normaliseFreemiusId( install.plugin_id ) !== productId ||
		siteKey === null ||
		siteKey !== comparableSite( install.url )
	) {
		// The install now belongs to another product or address, so it is no longer this site's.
		reason = 'site_mismatch';
	} else {
		licenceId = normaliseFreemiusId( install.license_id );
		const verdict = await installVerdict( install, productId, env, now, readLicence );
		if ( 'failure' in verdict ) {
			return { status: 'failed', error: verdict.failure };
		}
		reason = verdict.reason;
	}
	const linked = reason === null;

	// Decide from the record as it is now: the Freemius reads took a while.
	const current = ( await readSiteRecord( env, key ) ) ?? record;
	const { tier, raised } = decideTier( current, linked );
	if ( freemiusUnchanged( current, installId, licenceId, linked, raised, tier ) ) {
		return { status: 'unchanged', reason, push: null };
	}
	// Read before the holder check, so nothing sits between that check and the write, and a failed
	// read leaves the record as it was for the retry.
	const changed = tier !== current.tier;
	const secret = changed && current.site_url ? await readTierSyncSecret( env, holder, current ) : null;
	// The Freemius reads took a while. If the install has since moved to another registration, this
	// record is no longer its holder and must not be raised again (two sites would share one install).
	// Also guard against the same site relinking to a different install between the two reads.
	if (
		( await env.USAGE_KV.get( `freemius:install:${ installId }` ) ) !== holder ||
		current.freemius?.install_id !== installId
	) {
		return { status: 'no_site' };
	}
	const updated: SiteRecord = {
		...current,
		tier,
		freemius: { install_id: installId, license_id: licenceId, linked, raised, checked_at: now },
	};
	await env.USAGE_KV.put( key, JSON.stringify( updated ) );

	return {
		status: ! changed ? 'unchanged' : linked ? 'raised' : 'lowered',
		reason,
		push: secret ? { site_url: current.site_url, secret, tier } : null,
	};
}
