/* What the person has chosen, and what "Save" sends. */

import { __, _n, sprintf } from '@wordpress/i18n';

// Pages written in one press.
export const BATCH = 20;

/**
 * The choice a finding starts with: a certain fix arrives ticked.
 *
 * @param {Object}  row    The finding.
 * @param {?Object} chosen The person's own choice.
 * @return {?Object} `choice`, `address`, `title` and `ticked`, or null.
 */
export function choiceFor( row, chosen ) {
	if ( undefined !== chosen ) {
		return chosen;
	}
	return row.certain ? { choice: 'new', ticked: true, ...row.certain } : null;
}

/**
 * The description typed or written for a page.
 *
 * @param {Object}  page  The page.
 * @param {?Object} typed What the person has in the field.
 * @return {Object} `text` and `ticked`. Text written and not yet saved arrives ticked.
 */
export function textFor( page, typed ) {
	return typed ?? { text: page.draft, ticked: true };
}

/**
 * What "Save" sends.
 *
 * @param {Object[]} rows    Findings.
 * @param {Object[]} pages   Pages without a description.
 * @param {Object}   choices By finding key.
 * @param {Object}   texts   By page id.
 * @return {{choices: Object, descriptions: Object, count: number}} The request, and how many changes it holds.
 */
export function toSave( rows, pages, choices, texts ) {
	const out = { choices: {}, descriptions: {}, count: 0 };
	rows.forEach( ( row ) => {
		const chosen = choiceFor( row, choices[ row.key ] );
		if ( chosen?.ticked ) {
			out.choices[ row.key ] = {
				choice: chosen.choice,
				address: chosen.address ?? '',
			};
			out.count++;
		}
	} );
	pages.forEach( ( page ) => {
		const { text, ticked } = textFor( page, texts[ page.id ] );
		if ( ticked && text.trim() ) {
			out.descriptions[ page.id ] = text.trim();
			out.count++;
		}
	} );
	return out;
}

/**
 * The pages "Write the other" would write: those with words to write from and no text yet.
 *
 * @param {Object[]} pages Pages without a description.
 * @param {Object}   texts By page id.
 * @return {Object[]} All of them, not cut to one press.
 */
export function unwritten( pages, texts ) {
	return pages.filter(
		( page ) =>
			page.readable && ! textFor( page, texts[ page.id ] ).text.trim()
	);
}

/**
 * A number of credits, or nothing where writing costs none.
 *
 * @param {number} credits How many.
 * @return {string} "3 credits", or ''.
 */
export const costOf = ( credits ) =>
	credits
		? sprintf(
				/* translators: %d: a number of credits. */
				_n( '%d credit', '%d credits', credits, 'plume-pro' ),
				credits
			)
		: '';

/**
 * The label of the button that writes the pages still without text.
 *
 * @param {number} count How many there are.
 * @return {string} The label.
 */
export const writeAllLabel = ( count ) =>
	count > BATCH
		? sprintf(
				/* translators: 1: pages written in one press, 2: pages left. */
				__( 'Write %1$d of the %2$d', 'plume-pro' ),
				BATCH,
				count
			)
		: sprintf(
				/* translators: %d: a number of pages. */
				_n(
					'Write the other %d',
					'Write the other %d',
					count,
					'plume-pro'
				),
				count
			);
