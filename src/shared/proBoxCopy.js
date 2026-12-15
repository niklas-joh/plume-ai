import { __ } from '@wordpress/i18n';

/**
 * The words of the "More with Plume Pro" box, for every screen that shows it.
 *
 * One source, so the Calendar and Home boxes cannot drift apart. It says only what
 * Plume Pro sells today: no price, no credit amount and no feature that is not built.
 *
 * @return {{heading: string, body: string, link: string}} Translated text.
 *
 * @example
 * const { heading, body, link } = proBoxCopy();
 */
export function proBoxCopy() {
	return {
		heading: __( 'More with Plume Pro', 'plume' ),
		body: __(
			'A larger monthly allowance, larger models and tools for working on many posts at once.',
			'plume'
		),
		link: __( 'See Plume Pro', 'plume' ),
	};
}
