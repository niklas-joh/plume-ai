import { DatabaseSync } from 'node:sqlite';

/**
 * A Durable Object `ctx.storage.sql` stand-in over a fresh in-memory SQLite
 * database (`node:sqlite`). Supports the `exec( query, ...bindings )` and
 * `.toArray()` calls the Worker's Durable Objects use.
 *
 * @return {{ exec: Function }} The `sql` object to put on `ctx.storage`.
 */
export function makeSqlStorage(): {
	exec( query: string, ...bindings: unknown[] ): { toArray(): unknown[] };
} {
	const db = new DatabaseSync( ':memory:' );
	return {
		exec( query: string, ...bindings: unknown[] ) {
			const statement = db.prepare( query );
			if ( /^\s*SELECT/i.test( query ) ) {
				const rows = statement.all( ...( bindings as never[] ) );
				return { toArray: () => rows };
			}
			statement.run( ...( bindings as never[] ) );
			return { toArray: () => [] };
		},
	};
}
