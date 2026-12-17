import { LicenceReconcileQueue } from '../../src/freemius/reconcileQueue';
import type { Env } from '../../src/types';
import { makeSqlStorage } from './sql-storage';

/** What {@link makeReconcileQueueMock} returns. */
export interface ReconcileQueueMock {
	/** Bind this as `LICENCE_RECONCILE`. */
	namespace: DurableObjectNamespace< LicenceReconcileQueue >;
	/** Give the objects the Env their alarms read from (call once the Env exists). */
	setEnv( env: Env ): void;
	/** Fire the object's alarm the way the runtime would: clear it, then call `alarm()`. */
	runAlarm( name: string ): Promise< void >;
	/** The time the object's alarm is set for, or null. */
	alarmAt( name: string ): number | null;
	/** Rows still queued for an object. */
	pendingCount( name: string ): Promise< number >;
	/** Every enqueue() call: object name and the ids it was given. */
	enqueueCalls: Array< { name: string; ids: string[] } >;
	/** Make the next enqueue() call throw. */
	failNextEnqueue(): void;
	/** Call a method on the real object, as an RPC stub would. */
	object( name: string ): LicenceReconcileQueue;
}

/**
 * In-process stand-in for the `LICENCE_RECONCILE` Durable Object namespace: runs the real
 * `LicenceReconcileQueue` over an in-memory SQLite database, one per object name, with an alarm
 * held in a variable that tests fire by hand (no real timers). Modelled on quota-mock.ts.
 *
 * @return {ReconcileQueueMock} Namespace and test controls.
 */
export function makeReconcileQueueMock(): ReconcileQueueMock {
	let env = {} as Env;
	let failNext = false;
	const alarms = new Map< string, number | null >();
	const objects = new Map< string, LicenceReconcileQueue >();
	const enqueueCalls: ReconcileQueueMock[ 'enqueueCalls' ] = [];

	const objectFor = ( name: string ): LicenceReconcileQueue => {
		let object = objects.get( name );
		if ( ! object ) {
			const sql = makeSqlStorage();
			const storage = {
				sql,
				getAlarm: async () => alarms.get( name ) ?? null,
				setAlarm: async ( at: number | Date ) => {
					alarms.set( name, typeof at === 'number' ? at : at.getTime() );
				},
				deleteAlarm: async () => {
					alarms.set( name, null );
				},
				transactionSync: < T >( fn: () => T ): T => {
					sql.exec( 'BEGIN' );
					try {
						const out = fn();
						sql.exec( 'COMMIT' );
						return out;
					} catch ( error ) {
						sql.exec( 'ROLLBACK' );
						throw error;
					}
				},
			};
			object = new LicenceReconcileQueue(
				{ storage, id: { name } } as unknown as DurableObjectState,
				// The Env is read lazily, so a test can build it after the namespace.
				new Proxy( {}, { get: ( _t, key ) => ( env as unknown as Record< string | symbol, unknown > )[ key ] } ) as Env
			);
			objects.set( name, object );
		}
		return object;
	};

	const stubFor = ( name: string ) =>
		new Proxy(
			{},
			{
				get( _target, method: string ) {
					return async ( ...args: unknown[] ) => {
						// Yield once, so concurrent callers overlap as they would across requests.
						await Promise.resolve();
						if ( method === 'enqueue' ) {
							enqueueCalls.push( { name, ids: args[ 0 ] as string[] } );
							if ( failNext ) {
								failNext = false;
								throw new Error( 'Durable Object unavailable' );
							}
						}
						return ( objectFor( name ) as unknown as Record< string, ( ...a: unknown[] ) => unknown > )[ method ]( ...args );
					};
				},
			}
		);

	return {
		namespace: {
			idFromName: ( name: string ) => ( { name } ),
			get: ( id: { name: string } ) => stubFor( id.name ),
		} as unknown as DurableObjectNamespace< LicenceReconcileQueue >,
		setEnv: ( next ) => {
			env = next;
		},
		runAlarm: async ( name ) => {
			alarms.set( name, null );
			await objectFor( name ).alarm();
		},
		alarmAt: ( name ) => alarms.get( name ) ?? null,
		pendingCount: ( name ) => objectFor( name ).pendingCount(),
		enqueueCalls,
		failNextEnqueue: () => {
			failNext = true;
		},
		object: objectFor,
	};
}
