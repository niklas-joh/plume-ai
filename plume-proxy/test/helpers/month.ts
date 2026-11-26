/**
 * Derives the current month key (`YYYY-MM`) used for usage KV keys, matching
 * getCurrentMonth() in src/index.ts (UTC, #1108). Extracted so tests do not re-inline the
 * same date-formatting snippet across suites.
 *
 * @return {string} Current month key in `YYYY-MM` form.
 */
export function currentMonthKey(): string {
	const now = new Date();
	return `${ now.getUTCFullYear() }-${ String( now.getUTCMonth() + 1 ).padStart(
		2,
		'0'
	) }`;
}
