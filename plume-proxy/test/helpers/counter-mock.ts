import { DatabaseSync } from 'node:sqlite';
import { UsageCounter } from '../../src/usageCounter';
import type { Env } from '../../src/types';

/**
 * In-process stand-in for a Durable Object namespace that runs the real
 * `UsageCounter` over a real SQLite database (`node:sqlite`), one database per
 * object name.
 *
 * It models the two Durable Object behaviours the counter relies on:
 * `blockConcurrencyWhile()` holds back calls that arrive while it runs (and a
 * throwing callback fails them, as an object reset does), and calls otherwise
 * overlap freely, so an `await` between a read and a write in
 * the counter would lose increments here as it would in production. It cannot
 * prove the platform's own guarantees, only that the counter never awaits
 * between its read and its write.
 *
 * @param {Env} env Env whose USAGE_KV the counter copies legacy totals from.
 *                  The returned namespace is not attached to it.
 * @return {DurableObjectNamespace<UsageCounter>} Namespace to bind as USAGE_COUNTER.
 */
export function makeCounterNamespace(
	env: Env
): DurableObjectNamespace< UsageCounter > {
	const objects = new Map< string, UsageCounter >();
	const gates = new Map< string, Promise< boolean > >();

	const create = ( name: string ): UsageCounter => {
		const db = new DatabaseSync( ':memory:' );
		const ctx = {
			storage: {
				sql: {
					exec( query: string, ...bindings: unknown[] ) {
						const statement = db.prepare( query );
						if ( /^\s*SELECT/i.test( query ) ) {
							const rows = statement.all(
								...( bindings as never[] )
							);
							return { toArray: () => rows };
						}
						statement.run( ...( bindings as never[] ) );
						return { toArray: () => [] };
					},
				},
			},
			async blockConcurrencyWhile< T >( callback: () => Promise< T > ) {
				const run = callback();
				// Resolves to true when the callback threw, which on the real
				// platform resets the object and fails every call in flight.
				gates.set(
					name,
					run.then(
						() => false,
						() => true
					)
				);
				return run;
			},
		};
		return new UsageCounter(
			ctx as unknown as DurableObjectState,
			env
		);
	};

	const stubFor = ( name: string ) =>
		new Proxy(
			{},
			{
				get( _target, method: string ) {
					return async ( ...args: unknown[] ) => {
						if ( ! objects.has( name ) ) {
							objects.set( name, create( name ) );
						}
						// Yield so concurrent callers genuinely overlap, then wait
						// out any seeding in progress, as the input gate would.
						await Promise.resolve();
						while ( gates.has( name ) ) {
							const gate = gates.get( name );
							if ( await gate ) {
								throw new Error( 'Durable Object reset' );
							}
							if ( gates.get( name ) === gate ) {
								gates.delete( name );
							}
						}
						return (
							objects.get( name ) as unknown as Record<
								string,
								( ...a: unknown[] ) => unknown
							>
						 )[ method ]( ...args );
					};
				},
			}
		);

	return {
		idFromName: ( name: string ) => ( { name } ),
		get: ( id: { name: string } ) => stubFor( id.name ),
	} as unknown as DurableObjectNamespace< UsageCounter >;
}
