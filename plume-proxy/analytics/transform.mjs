// @ts-check
/**
 * Analytics Engine row to BigQuery row. Error messages name the slot, never its value.
 */

/** @typedef {import('./columns.mjs').TableDef} TableDef */
/**
 * @typedef {{ rows: number, weightedRows: number, sampledRows: number,
 *             maxSampleInterval: number, roundedValues: number }} TransformStats
 */

/**
 * Fresh statistics for one table and day.
 *
 * @return {TransformStats} Zeroed counters.
 */
export function newStats() {
	return { rows: 0, weightedRows: 0, sampledRows: 0, maxSampleInterval: 0, roundedValues: 0 };
}

/**
 * Convert one Analytics Engine row.
 *
 * @param {TableDef}                def   Table definition.
 * @param {Record<string, unknown>} aeRow Row from the SQL API (JSONEachRow).
 * @param {Object}                  ctx
 * @param {string}                  ctx.day      Day being copied, `YYYY-MM-DD`.
 * @param {string}                  ctx.loadedAt Run start time (ISO), identical for every row of a run.
 * @param {TransformStats}          ctx.stats    Counters, updated in place.
 * @return {Record<string, string|number|null>} BigQuery row.
 */
export function toBigQueryRow( def, aeRow, { day, loadedAt, stats } ) {
	const ts = Number( aeRow.ts );
	if ( ! Number.isFinite( ts ) ) {
		throw new Error( `${ def.aeDataset }: row without a valid timestamp.` );
	}
	const at = new Date( ts * 1000 ).toISOString();
	const date = at.slice( 0, 10 );
	if ( date !== day ) {
		throw new Error( `${ def.aeDataset }: row dated ${ date } returned for ${ day } (time filter or time zone bug).` );
	}

	const interval = Number( aeRow._sample_interval );
	if ( ! Number.isFinite( interval ) || interval < 1 ) {
		throw new Error( `${ def.aeDataset }: invalid _sample_interval.` );
	}

	/** @type {Record<string, string|number|null>} */
	const row = {
		[ def.timeColumn ]: at,
		[ def.dateColumn ]: date,
		_sample_interval: interval,
		loaded_at: loadedAt,
	};

	for ( const col of def.slots ) {
		if ( ! Object.prototype.hasOwnProperty.call( aeRow, col.slot ) ) {
			throw new Error( `${ def.aeDataset }: slot ${ col.slot } missing from the response (schema drift).` );
		}
		const raw = aeRow[ col.slot ];
		if ( col.type === 'STRING' ) {
			const text = raw === null || raw === undefined ? '' : String( raw );
			row[ col.name ] = text === '' ? null : text;
			continue;
		}
		const n = Number( raw );
		if ( raw === null || raw === '' || ! Number.isFinite( n ) ) {
			throw new Error( `${ def.aeDataset }: slot ${ col.slot } is not a finite number.` );
		}
		const rounded = Math.round( n );
		if ( rounded !== n ) {
			stats.roundedValues++;
		}
		row[ col.name ] = rounded;
	}

	stats.rows++;
	stats.weightedRows += interval;
	if ( interval > 1 ) {
		stats.sampledRows++;
	}
	stats.maxSampleInterval = Math.max( stats.maxSampleInterval, interval );
	return row;
}
