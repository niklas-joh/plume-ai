// src/freemius/webhook.ts

import type { Env } from '../types';
import { jsonResponse } from '../http';
import {
	getInstall,
	getLicense,
	normaliseFreemiusId,
	type FreemiusApiResult,
} from './api';
import { MAX_INSTALLS_PER_EVENT, makeLicenceReader, readLicenceIndex, reconcileInstall, type ReconcileResult } from './link';
import { pushTierUpdate } from '../tierSync';
import { verifyHmac } from '../signature';

/** Largest webhook body accepted, in bytes. Freemius events are a few KB. */
export const MAX_FREEMIUS_WEBHOOK_BYTES = 524_288;

/**
 * Event types Plume reacts to (plan section 3.4). Every other type is verified,
 * acknowledged with 200 and otherwise ignored.
 *
 * @since NEXT_VERSION
 */
export const FREEMIUS_HANDLED_EVENTS: ReadonlySet< string > = new Set( [
	'license.created',
	'license.activated',
	'license.updated',
	'install.plan.changed',
	'install.plan.downgraded',
	'license.quota.changed',
	'license.extended',
	'license.shortened',
	'license.deactivated',
	'license.expired',
	'license.cancelled',
	'license.deleted',
	'payment.created',
	'payment.refund',
	'payment.dispute.created',
	'payment.dispute.lost',
	'subscription.cancelled',
	'subscription.renewal.failed.last',
	'install.url.updated',
	'install.uninstalled',
	'install.deactivated',
] );

/**
 * Field names that might mark a sandbox object. Freemius documents only
 * `environment` (0 production, 1 sandbox) on License, Payment, Subscription,
 * Cart, Trial and Plugin objects, not on Install or the event itself. The other
 * keys are guesses, kept so the shadow log shows whether they ever appear.
 */
const SANDBOX_MARKER_KEYS = [ 'is_live', 'is_sandbox', 'sandbox', 'environment' ];

/** Key names safe to log: short identifiers only, never free text. */
const SAFE_KEY = /^[A-Za-z0-9_.-]{1,64}$/;
/** Short scalar marker token safe to log (for example a sandbox flag value). */
const SAFE_MARKER_VALUE = /^[A-Za-z0-9_-]{1,16}$/;
const MAX_LOGGED_KEYS = 100;

type Json = Record< string, unknown >;

function asObject( value: unknown ): Json | null {
	return value !== null && typeof value === 'object' && ! Array.isArray( value )
		? ( value as Json )
		: null;
}

/**
 * Key names of an object, sorted and filtered to safe identifiers.
 *
 * Only names are logged, never values: Freemius objects carry emails, names,
 * IP addresses and site URLs, and a key name is the one part that is not
 * personal data.
 *
 * @since NEXT_VERSION
 * @param {unknown} value Object whose keys to list.
 * @return {string[]} Safe key names (empty for a non-object).
 */
export function safeKeys( value: unknown ): string[] {
	const obj = asObject( value );
	if ( ! obj ) {
		return [];
	}
	return Object.keys( obj )
		.filter( ( k ) => SAFE_KEY.test( k ) )
		.sort()
		.slice( 0, MAX_LOGGED_KEYS );
}

function safeToken( value: unknown ): string | null {
	if ( typeof value === 'number' && Number.isSafeInteger( value ) ) {
		return String( value );
	}
	return typeof value === 'string' && SAFE_KEY.test( value ) ? value : null;
}

function markerValue( value: unknown ): boolean | number | string | null {
	if ( typeof value === 'boolean' || ( typeof value === 'number' && Number.isFinite( value ) ) ) {
		return value;
	}
	return typeof value === 'string' && SAFE_MARKER_VALUE.test( value ) ? value : null;
}

/**
 * Collect candidate sandbox markers from the event, its `data` and each entry of
 * `objects`, keyed by where they were found (for example `objects.license.environment`).
 *
 * @since NEXT_VERSION
 * @param {Json} event Parsed webhook event.
 * @return {Record<string, boolean|number|string>} Markers with scalar values only.
 */
export function collectSandboxMarkers( event: Json ): Record< string, boolean | number | string > {
	const sources: Array< [ string, Json | null ] > = [
		[ 'event', event ],
		[ 'data', asObject( event.data ) ],
	];
	const objects = asObject( event.objects );
	if ( objects ) {
		for ( const name of safeKeys( objects ) ) {
			sources.push( [ `objects.${ name }`, asObject( objects[ name ] ) ] );
		}
	}
	const markers: Record< string, boolean | number | string > = {};
	for ( const [ where, obj ] of sources ) {
		if ( ! obj ) {
			continue;
		}
		for ( const key of SANDBOX_MARKER_KEYS ) {
			if ( key in obj ) {
				const value = markerValue( obj[ key ] );
				if ( value !== null ) {
					markers[ `${ where }.${ key }` ] = value;
				}
			}
		}
	}
	return markers;
}

/**
 * Whether any collected marker says sandbox.
 *
 * The documented marker is `environment === 1`; `is_live`, `is_sandbox` and
 * `sandbox` are guesses that the shadow log records as evidence (plan section
 * 3.5). Install-only events carry no documented marker, so no marker means
 * "not known to be sandbox", not "live".
 *
 * @since NEXT_VERSION
 * @param {Record<string, boolean|number|string>} markers Output of collectSandboxMarkers().
 * @return {boolean} True when a marker indicates a sandbox object.
 */
export function looksLikeSandbox( markers: Record< string, boolean | number | string > ): boolean {
	return Object.entries( markers ).some( ( [ where, value ] ) => {
		const key = where.slice( where.lastIndexOf( '.' ) + 1 );
		const v = typeof value === 'string' ? value.toLowerCase() : value;
		if ( key === 'is_live' ) {
			return v === false || v === 0 || v === '0' || v === 'false';
		}
		if ( key === 'environment' ) {
			return v === 1 || v === '1' || v === 'sandbox' || v === 'test';
		}
		return v === true || v === 1 || v === '1' || v === 'true';
	} );
}

/**
 * Pull the licence id from where Freemius may put it, and record which place
 * held it, so the shadow log shows the real payload shape.
 */
function findLicenseId( event: Json ): { id: string | null; source: string | null } {
	const data = asObject( event.data );
	const objects = asObject( event.objects );
	const candidates: Array< [ string, unknown ] > = [
		[ 'data.license_id', data?.license_id ],
		[ 'objects.license.id', asObject( objects?.license )?.id ],
		[ 'objects.install.license_id', asObject( objects?.install )?.license_id ],
		[ 'event.license_id', event.license_id ],
	];
	for ( const [ source, value ] of candidates ) {
		const id = normaliseFreemiusId( value );
		if ( id ) {
			return { id, source };
		}
	}
	return { id: null, source: null };
}

function findInstallId( event: Json ): string | null {
	const objects = asObject( event.objects );
	return (
		normaliseFreemiusId( event.install_id ) ??
		normaliseFreemiusId( asObject( objects?.install )?.id )
	);
}

function findPlanId( event: Json ): string | null {
	const data = asObject( event.data );
	const objects = asObject( event.objects );
	return (
		normaliseFreemiusId( data?.plan_id ) ??
		normaliseFreemiusId( asObject( objects?.license )?.plan_id )
	);
}

function summariseApi( result: FreemiusApiResult | null ): Json | null {
	if ( ! result ) {
		return null;
	}
	return result.ok
		? { ok: true, status: result.status, keys: safeKeys( result.data ) }
		: { ok: false, status: result.status, error: result.error };
}

function reject( reason: string, status: number ): Response {
	console.warn( 'freemius_webhook_rejected', { reason, status } );
	return jsonResponse( { error: reason }, status );
}

/**
 * Handle `POST /webhooks/freemius`.
 *
 * Order matters: method, configuration and size first, then the signature over
 * the raw bytes, and only then is the body parsed. A verified event for another
 * product is refused. In shadow mode a handled event is logged as type, ids and key
 * names, one licence read and one install read prove the API token works, and nothing
 * is written to KV, so no site tier can change.
 *
 * In `link` mode (and only with `FREEMIUS_LINK_ENABLED` and the API token set) a handled
 * event makes the Worker re-check the sites that have linked the install or licence it
 * names, from fresh Freemius reads, and lower or raise them. The event only says where to
 * look; none of its contents decide anything.
 *
 * @since NEXT_VERSION
 * @param {Request}          request Incoming Worker request.
 * @param {Env}              env     Worker environment bindings.
 * @param {ExecutionContext} [ctx]   Runs the tell-the-site push after the response.
 * @return {Promise<Response>} JSON response.
 */
export async function handleFreemiusWebhook(
	request: Request,
	env: Env,
	ctx?: ExecutionContext
): Promise< Response > {
	if ( request.method !== 'POST' ) {
		return jsonResponse( { error: 'Method not allowed' }, 405 );
	}

	// 503, not 4xx, so Freemius retries once the Worker is configured.
	const mode = env.FREEMIUS_MODE?.trim() || 'shadow';
	if ( mode !== 'shadow' && mode !== 'link' ) {
		console.warn( 'freemius_webhook_rejected', { reason: 'mode_unsupported', status: 503 } );
		return jsonResponse( { error: 'mode_unsupported' }, 503 );
	}
	const productId = normaliseFreemiusId( env.FREEMIUS_PRODUCT_ID );
	if ( ! productId || ! env.FREEMIUS_SECRET_KEY ) {
		console.warn( 'freemius_webhook_rejected', { reason: 'not_configured', status: 503 } );
		return jsonResponse( { error: 'not_configured' }, 503 );
	}

	const contentLength = Number( request.headers.get( 'Content-Length' ) ?? 0 );
	if ( contentLength > MAX_FREEMIUS_WEBHOOK_BYTES ) {
		return reject( 'payload_too_large', 413 );
	}
	const body = new Uint8Array( await request.arrayBuffer() );
	if ( body.byteLength > MAX_FREEMIUS_WEBHOOK_BYTES ) {
		return reject( 'payload_too_large', 413 );
	}

	const signature = request.headers.get( 'X-Signature' ) ?? '';
	if ( ! signature ) {
		return reject( 'missing_signature', 401 );
	}
	// Verified over the exact bytes that arrived, never decoded text, so a body that
	// is not valid UTF-8 cannot be altered by decoding before it is checked.
	if ( ! ( await verifyHmac( body, signature.trim(), env.FREEMIUS_SECRET_KEY ) ) ) {
		return reject( 'invalid_signature', 401 );
	}

	let event: Json | null;
	try {
		event = asObject(
			JSON.parse( new TextDecoder( 'utf-8', { fatal: true, ignoreBOM: false } ).decode( body ) )
		);
	} catch {
		event = null;
	}
	const type = event ? safeToken( event.type ) : null;
	if ( ! event || ! type ) {
		return reject( 'invalid_payload', 400 );
	}

	// Freemius sends ids as numbers or strings depending on the endpoint.
	const pluginId = normaliseFreemiusId( event.plugin_id );
	if ( pluginId !== productId ) {
		return reject( 'product_mismatch', 403 );
	}

	const license = findLicenseId( event );
	const installId = findInstallId( event );
	const markers = collectSandboxMarkers( event );
	const sandbox = looksLikeSandbox( markers );
	const objects = asObject( event.objects );
	const summary: Json = {
		mode,
		event_id: safeToken( event.id ),
		type,
		handled: FREEMIUS_HANDLED_EVENTS.has( type ),
		plugin_id: pluginId,
		install_id: installId,
		license_id: license.id,
		license_id_source: license.source,
		plan_id: findPlanId( event ),
		sandbox,
		sandbox_markers: markers,
		event_keys: safeKeys( event ),
		data_keys: safeKeys( event.data ),
		objects: Object.fromEntries(
			safeKeys( objects ).map( ( name ) => [ name, safeKeys( objects?.[ name ] ) ] )
		),
	};

	if ( sandbox && env.FREEMIUS_ACCEPT_SANDBOX !== '1' ) {
		console.log( 'freemius_webhook', { ...summary, outcome: 'sandbox_ignored' } );
		return jsonResponse( { ok: true, ignored: 'sandbox' } );
	}
	if ( ! summary.handled ) {
		console.log( 'freemius_webhook', { ...summary, outcome: 'unknown_type' } );
		return jsonResponse( { ok: true, ignored: 'unknown_type' } );
	}

	if ( mode === 'link' ) {
		if ( env.FREEMIUS_LINK_ENABLED === '1' && env.FREEMIUS_API_TOKEN ) {
			return reconcileEvent( env, ctx, summary, installId, license.id );
		}
		// Link mode without the switch must not lower or raise anything. Fall back to shadow
		// and say so, so a half-set-up Worker is not mistaken for a working one.
		console.warn( 'freemius_webhook', { ...summary, outcome: 'link_not_enabled' } );
	}

	// One read of each object proves the Bearer token and records the real
	// response shape for the reconciliation PR. Failures are logged, not
	// retried by Freemius, because shadow mode decides nothing.
	const [ installResult, licenseResult ] = await Promise.all( [
		installId ? getInstall( installId, env ) : Promise.resolve( null ),
		license.id ? getLicense( license.id, env ) : Promise.resolve( null ),
	] );
	console.log( 'freemius_webhook', {
		...summary,
		outcome: 'shadow_logged',
		api: {
			install: summariseApi( installResult ),
			license: summariseApi( licenseResult ),
		},
	} );
	return jsonResponse( { ok: true, mode } );
}

/**
 * Link mode: re-check every site that linked the install or licence an event names.
 *
 * The first MAX_INSTALLS_PER_EVENT installs are checked here; the rest go to the licence's
 * LicenceReconcileQueue, which drains them by alarm.
 *
 * Answers 502 when Freemius (or storage) failed for some install, after checking the rest, so
 * Freemius retries the event (it is safe to repeat). A licence date that cannot be read is
 * counted and answered 200, because a retry would fail the same way. Nothing is logged but
 * ids, safe key names, the outcome and counts.
 *
 * @param {Env}                   env       Worker env.
 * @param {ExecutionContext|undefined} ctx  Execution context for the tier push.
 * @param {Json}                  summary   Redacted event summary, for the log line.
 * @param {string|null}           installId Install named by the event.
 * @param {string|null}           licenceId Licence named by the event.
 * @return {Promise<Response>} JSON response.
 */
async function reconcileEvent(
	env: Env,
	ctx: ExecutionContext | undefined,
	summary: Json,
	installId: string | null,
	licenceId: string | null
): Promise< Response > {
	const targets = new Set< string >();
	if ( installId ) {
		targets.add( installId );
	}
	if ( licenceId ) {
		// Newest first: the index only grows, so the oldest ids are the likeliest to be dead,
		// and a cut must never drop a live site in favour of an old one.
		for ( const id of ( await readLicenceIndex( env, licenceId ) ).reverse() ) {
			targets.add( id );
		}
	}
	const all = [ ...targets ];
	const ids = all.slice( 0, MAX_INSTALLS_PER_EVENT );
	const rest = all.slice( MAX_INSTALLS_PER_EVENT );

	// Hand the rest over before the inline work, so a crash during it still leaves them queued. A
	// failed hand-over does not stop the inline batch; the event then answers 502 so Freemius retries.
	let queued = 0;
	let enqueueFailed = false;
	if ( rest.length > 0 && licenceId && env.LICENCE_RECONCILE ) {
		try {
			await env.LICENCE_RECONCILE.get( env.LICENCE_RECONCILE.idFromName( licenceId ) ).enqueue( rest );
			queued = rest.length;
		} catch ( error ) {
			enqueueFailed = true;
			console.error( 'freemius_reconcile', { outcome: 'enqueue_failed', error: error instanceof Error ? error.name : 'unknown' } );
		}
	}
	// Without the queue binding the rest are cut, as before the queue existed.
	const truncated = rest.length > 0 && ! env.LICENCE_RECONCILE;

	// One licence is read once per event, however many of its installs are re-checked.
	const readLicence = makeLicenceReader( env );

	const counts = { raised: 0, lowered: 0, unchanged: 0, no_site: 0, failed: 0, unreadable: 0 };
	for ( const id of ids ) {
		let result: ReconcileResult;
		try {
			result = await reconcileInstall( env, id, Date.now(), readLicence );
		} catch ( error ) {
			// A KV failure (including its daily write limit) must not abandon the other sites.
			console.error( 'freemius_reconcile', { outcome: 'exception', install_id: id, error: error instanceof Error ? error.name : 'unknown' } );
			result = { status: 'failed', error: 'freemius_unavailable' };
		}
		if ( result.status === 'failed' && result.error === 'licence_unreadable' ) {
			// A licence date this code cannot read would fail the same way on every retry, so
			// Freemius is told 200. Nothing is lowered.
			counts.unreadable++;
			continue;
		}
		counts[ result.status ]++;
		if ( result.status !== 'failed' && result.status !== 'no_site' && result.push ) {
			if ( ctx ) {
				ctx.waitUntil( pushTierUpdate( result.push.site_url, result.push.secret, result.push.tier ) );
			}
		}
	}
	if ( truncated ) {
		// A live site may sit past the cut behind dead installs; the warning makes that visible.
		console.warn( 'freemius_webhook', { ...summary, outcome: 'installs_truncated', installs: targets.size, checked: ids.length } );
	} else if ( queued > 0 ) {
		console.log( 'freemius_webhook', { ...summary, outcome: 'installs_queued', installs: targets.size, checked: ids.length, queued } );
	}
	console.log( 'freemius_webhook', {
		...summary,
		outcome: 'link_reconciled',
		installs: ids.length,
		truncated,
		queued,
		...counts,
	} );
	if ( counts.failed > 0 || enqueueFailed ) {
		return jsonResponse( { error: 'freemius_unavailable' }, 502 );
	}
	return jsonResponse( { ok: true, mode: 'link', queued, ...counts } );
}
