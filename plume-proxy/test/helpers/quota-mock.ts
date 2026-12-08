import { RegistrationQuota } from '../../src/registrationQuota';
import type { Env } from '../../src/types';
import { makeSqlStorage } from './sql-storage';

/**
 * In-process stand-in for the `REGISTRATION_QUOTA` Durable Object namespace:
 * runs the real `RegistrationQuota` over an in-memory SQLite database, one per
 * object name. Each call yields once first, so concurrent callers overlap as
 * they would across requests.
 *
 * @return {DurableObjectNamespace<RegistrationQuota>} Namespace to bind as REGISTRATION_QUOTA.
 */
export function makeQuotaNamespace(): DurableObjectNamespace< RegistrationQuota > {
	const objects = new Map< string, RegistrationQuota >();
	const stubFor = ( name: string ) =>
		new Proxy(
			{},
			{
				get( _target, method: string ) {
					return async ( ...args: unknown[] ) => {
						if ( ! objects.has( name ) ) {
							objects.set(
								name,
								new RegistrationQuota(
									{
										storage: { sql: makeSqlStorage() },
									} as unknown as DurableObjectState,
									{} as Env
								)
							);
						}
						await Promise.resolve();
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
	} as unknown as DurableObjectNamespace< RegistrationQuota >;
}
