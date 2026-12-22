import type { Env } from '../../src/types';
import { makeCounterNamespace } from './counter-mock';
import { makeQuotaNamespace } from './quota-mock';

/** A 64-character test value for REGISTRATION_CHALLENGE_SECRET. */
export const TEST_CHALLENGE_SECRET = 'c0ffee'.repeat( 10 ) + 'beef';

/** Cloudflare KV's limit on a key's serialised metadata. */
export const KV_METADATA_MAX_BYTES = 1024;

interface StoredEntry {
	value: string;
	metadata: unknown;
	options: KVNamespacePutOptions | undefined;
}

/**
 * Create an in-memory KVNamespace stub for unit tests.
 *
 * Models metadata like real KV: a `put` stores and replaces the value and its
 * metadata together (a `put` without `metadata` clears it), plain `get()` never
 * returns it, and `getWithMetadata()` returns both. Metadata over 1,024 bytes of
 * JSON is rejected. Count KV operations with `vi.spyOn()` on the returned object.
 *
 * @return {KVNamespace} Minimal KV implementation backed by a Map.
 */
export function makeKV(): KVNamespace {
	const store = new Map< string, StoredEntry >();
	const read = ( raw: string | null, opts?: unknown ): unknown =>
		raw !== null &&
		( opts === 'json' ||
			( typeof opts === 'object' &&
				opts !== null &&
				( opts as { type?: string } ).type === 'json' ) )
			? JSON.parse( raw )
			: raw;
	return {
		async get( key: string, opts?: unknown ): Promise< unknown > {
			return read( store.get( key )?.value ?? null, opts );
		},
		async put(
			key: string,
			value: string | object,
			options?: KVNamespacePutOptions
		): Promise< void > {
			const metadata = options?.metadata ?? null;
			if (
				metadata !== null &&
				new TextEncoder().encode( JSON.stringify( metadata ) ).length >
					KV_METADATA_MAX_BYTES
			) {
				throw new Error( 'KV metadata exceeds 1024 bytes' );
			}
			store.set( key, {
				value:
					typeof value === 'string' ? value : JSON.stringify( value ),
				metadata,
				options,
			} );
		},
		async delete( key: string ): Promise< void > {
			store.delete( key );
		},
		async list(): Promise< {
			keys: [];
			list_complete: true;
			cursor: string;
			cacheStatus: null;
		} > {
			return {
				keys: [],
				list_complete: true,
				cursor: '',
				cacheStatus: null,
			};
		},
		async getWithMetadata(
			key: string,
			opts?: unknown
		): Promise< {
			value: unknown;
			metadata: unknown;
			cacheStatus: null;
		} > {
			const entry = store.get( key );
			return {
				value: read( entry?.value ?? null, opts ),
				metadata: entry?.metadata ?? null,
				cacheStatus: null,
			};
		},
	} as unknown as KVNamespace;
}

/**
 * Build a test Env object with default stub values, including a registration
 * challenge secret, an in-memory RegistrationQuota namespace and a UsageCounter
 * namespace. The counter keeps this Env, so change `USAGE_KV` by writing to it,
 * not by replacing it, if the counter should see the change.
 *
 * @param {Partial<Env>} overrides Optional overrides for specific bindings.
 * @return {Env} Complete Env fixture.
 */
export function makeEnv( overrides: Partial< Env > = {} ): Env {
	const env = {
		USAGE_KV: makeKV(),
		ANTHROPIC_API_KEY: 'sk-test',
		OPENAI_API_KEY: 'sk-openai-test',
		GEMINI_API_KEY: 'gemini-test',
		REGISTRATION_CHALLENGE_SECRET: TEST_CHALLENGE_SECRET,
		REGISTRATION_QUOTA: makeQuotaNamespace(),
		...overrides,
	} as Env;
	if ( ! ( 'USAGE_COUNTER' in overrides ) ) {
		env.USAGE_COUNTER = makeCounterNamespace( env );
	}
	return env;
}

/**
 * Enable every managed provider in the KV `config:models` value, so a test can
 * exercise the native OpenAI/Gemini adapters despite the compiled Claude-only
 * default (#1020).
 *
 * Merges into any `config:models` value the test has already seeded, because a
 * KV put replaces the whole JSON value and would otherwise drop the test's own
 * `tier_models` / `model_token_weight` overrides.
 *
 * TEMPORARY(#1020): only needed while the compiled default is Claude only.
 * On removal: drop the calls if DEFAULT_ENABLED_PROVIDERS is all providers again.
 *
 * @since NEXT_VERSION
 * @param {Env} env Test Env whose USAGE_KV is updated in place.
 * @return {Promise<void>} Resolves once the merged value is stored.
 */
export async function enableAllProviders( env: Env ): Promise< void > {
	const raw = ( await env.USAGE_KV.get( 'config:models' ) ) as string | null;
	const existing = raw ? ( JSON.parse( raw ) as Record< string, unknown > ) : {};
	await env.USAGE_KV.put(
		'config:models',
		JSON.stringify( {
			...existing,
			enabled_providers: [ 'claude', 'openai', 'gemini' ],
		} )
	);
}
