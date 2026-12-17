// @ts-check
/**
 * BigQuery table definitions for the daily Analytics Engine export.
 *
 * Single source of truth for the mapping from Analytics Engine slots to BigQuery
 * columns. The slot layouts live in `src/metrics.ts` (plume_metrics) and
 * `src/events.ts` (plume_events); `test/analytics/columns-contract.test.mjs` checks
 * that every slot there is exported here under the lower-cased constant key.
 *
 * APPEND-ONLY, like the Analytics Engine layouts: never reorder or remove a column.
 * A new slot gets a new column at the end of its table's `slots` list (the `added`
 * argument of slotColumns()), after the doubles, so a table that already exists in
 * BigQuery only gains a column.
 */

/** @typedef {'STRING'|'INT64'} SlotType */
/** @typedef {{ name: string, slot: string, type: SlotType }} SlotColumn */
/**
 * @typedef {{
 *   table: string,
 *   aeDataset: string,
 *   timeColumn: string,
 *   dateColumn: string,
 *   clustering: string[],
 *   description: string,
 *   slots: SlotColumn[],
 * }} TableDef
 */
/** @typedef {{ name: string, type: string, mode: 'REQUIRED'|'NULLABLE' }} SchemaField */

/** BigQuery dataset that receives the copy. */
export const BQ_DATASET = 'plume_product';

/** Partition expiration: rows are kept 730 days (2 years) from the day Plume received them. */
export const PARTITION_EXPIRATION_SECONDS = 730 * 24 * 60 * 60;

/** The only Analytics Engine datasets the export may read (production only, never `*_dev`). */
export const ALLOWED_AE_DATASETS = Object.freeze( [ 'plume_metrics', 'plume_events' ] );

/**
 * Build the slot list for one table.
 *
 * @param {string}       index1  Column name for `index1`.
 * @param {string[]}     blobs   Column names for blob1..blobN, in slot order.
 * @param {string[]}     doubles Column names for double1..doubleN, in slot order.
 * @param {SlotColumn[]} added   Slots added after the table was first exported, in the
 *                               order they were added.
 * @return {SlotColumn[]} Slot columns: index, blobs, doubles, then the added slots.
 */
function slotColumns( index1, blobs, doubles, added = [] ) {
	return [
		{ name: index1, slot: 'index1', type: 'STRING' },
		...blobs.map( ( name, i ) => ( { name, slot: `blob${ i + 1 }`, type: /** @type {SlotType} */ ( 'STRING' ) } ) ),
		...doubles.map( ( name, i ) => ( { name, slot: `double${ i + 1 }`, type: /** @type {SlotType} */ ( 'INT64' ) } ) ),
		...added,
	];
}

/** @type {TableDef} */
export const PROXY_REQUESTS = Object.freeze( {
	table: 'proxy_requests',
	aeDataset: 'plume_metrics',
	timeColumn: 'request_at',
	dateColumn: 'request_date',
	clustering: [ 'event', 'site_key' ],
	description:
		'Managed-service request statistics, daily copy of Analytics Engine plume_metrics. Partitioned by request day.',
	slots: slotColumns(
		'site_key',
		[ 'event', 'feature', 'provider', 'model', 'tier', 'outcome', 'error_code', 'site_ref', 'requested_provider' ],
		[
			'http_status',
			'latency_ms',
			'upstream_ms',
			'credits_charged',
			'credits_used_after',
			'credit_limit',
			'input_tokens',
			'output_tokens',
			'cache_read_tokens',
			'cache_write_tokens',
			'tool_calls',
			'is_new',
		],
		[
			{ name: 'surface', slot: 'blob10', type: 'STRING' },
			{ name: 'upstream_error_type', slot: 'blob11', type: 'STRING' },
			{ name: 'country', slot: 'blob12', type: 'STRING' },
			{ name: 'lane', slot: 'blob13', type: 'STRING' },
		]
	),
} );

/** @type {TableDef} */
export const EVENTS = Object.freeze( {
	table: 'events',
	aeDataset: 'plume_events',
	timeColumn: 'received_at',
	dateColumn: 'received_date',
	clustering: [ 'event', 'install_id' ],
	description:
		'Plugin usage events (opt-in), daily copy of Analytics Engine plume_events. Partitioned by the day Plume received the batch; event time is client_ts.',
	slots: slotColumns(
		'install_id',
		[
			'event',
			'plugin_version',
			'feature',
			'provider',
			'model',
			'route',
			'outcome',
			'error_code',
			'first_error_code',
			'turn_id',
			'origin',
			'detail',
			'plan',
			'tier',
			'providers',
			'wp_version',
			'php_version',
			'locale',
			'site_key',
		],
		[
			'client_ts',
			'schema_version',
			'http_status',
			'latency_ms',
			'input_tokens',
			'output_tokens',
			'image_count',
			'attempts',
			'days_since_activation',
			'days_since_last_ai',
		]
	),
} );

/** Every exported table, in load order. */
export const TABLES = Object.freeze( [ PROXY_REQUESTS, EVENTS ] );

/**
 * Columns every table carries in addition to its slots.
 *
 * @param {TableDef} def Table definition.
 * @return {SchemaField[]} Time, date (partition), sample interval and load time.
 */
export function metaColumns( def ) {
	return [
		{ name: def.timeColumn, type: 'TIMESTAMP', mode: 'REQUIRED' },
		{ name: def.dateColumn, type: 'DATE', mode: 'REQUIRED' },
		{ name: '_sample_interval', type: 'FLOAT64', mode: 'REQUIRED' },
		{ name: 'loaded_at', type: 'TIMESTAMP', mode: 'REQUIRED' },
	];
}

/**
 * Full BigQuery schema (bq JSON schema format) for a table.
 *
 * @param {TableDef} def Table definition.
 * @return {SchemaField[]} Meta columns, then slot columns (all NULLABLE).
 */
export function bigQuerySchema( def ) {
	return [
		...metaColumns( def ),
		...def.slots.map( ( s ) => ( { name: s.name, type: s.type, mode: /** @type {'NULLABLE'} */ ( 'NULLABLE' ) } ) ),
	];
}

/**
 * Payload column names (the slot columns), in order. Used as the de-duplication key.
 *
 * @param {TableDef} def Table definition.
 * @return {string[]} Column names.
 */
export function payloadColumns( def ) {
	return def.slots.map( ( s ) => s.name );
}
