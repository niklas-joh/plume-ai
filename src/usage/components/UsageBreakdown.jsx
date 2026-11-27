import { __, sprintf } from '@wordpress/i18n';
import {
	SHOWN_FEATURES,
	featureLabel,
	formatMonthLabel,
	formatProducedList,
	getFeatureUsage,
	getMonths,
	getShownCreditsTotal,
} from '../../shared/usageBreakdown';

/**
 * Site-wide credits and actions per feature, for this month and the two
 * before, on the Usage screen.
 *
 * The figures are for the whole site, like the credits used above, but they
 * are approximate and leave out hidden features (see `HIDDEN_FEATURES`, which
 * get no row), so the intro says they may not add up exactly.
 *
 * @param {Object}      props
 * @param {Object|null} props.breakdown `breakdown` from `/plume/v1/usage`; null when unavailable.
 * @param {boolean}     props.isByok    True on a site using its own API key (no managed credits): renders nothing.
 * @return {ReactElement|null}
 */
export default function UsageBreakdown( { breakdown, isByok } ) {
	if ( isByok ) {
		return null;
	}

	const months = getMonths( breakdown );

	return (
		<section
			className="plume-usage__breakdown"
			aria-labelledby="plume-usage-breakdown-title"
		>
			<h2
				id="plume-usage-breakdown-title"
				className="plume-usage__breakdown-title"
			>
				{ __( 'What your credits produced', 'plume' ) }
			</h2>
			{ months.length === 0 ? (
				<p className="plume-usage__breakdown-note">
					{ __(
						'A breakdown by feature isn’t available right now. Try again later.',
						'plume'
					) }
				</p>
			) : (
				<>
					<p className="plume-usage__breakdown-intro">
						{ __(
							'Credits and actions for the whole site, by feature, for this month and the two before. The figures are approximate, so they may not add up exactly to the credits used above.',
							'plume'
						) }
					</p>
					<div className="plume-usage__months">
						{ months.map( ( month, index ) => (
							<UsageMonth
								key={ month.month }
								month={ month }
								isCurrent={ 0 === index }
							/>
						) ) }
					</div>
				</>
			) }
		</section>
	);
}

/**
 * One month's card: a table of shown features, or a note when the month was
 * not recorded or (this month) nothing has been used yet.
 *
 * @param {Object}  props
 * @param {Object}  props.month     One entry of `breakdown.months`.
 * @param {boolean} props.isCurrent True for the newest month.
 * @return {ReactElement}
 */
function UsageMonth( { month, isCurrent } ) {
	const label = formatMonthLabel( month.month );
	const headingId = `plume-usage-month-${ month.month }`;
	const heading = isCurrent
		? sprintf(
				/* translators: %s: month and year, e.g. "November 2026". */
				__( '%s (this month)', 'plume' ),
				label
			)
		: label;

	let body;
	if ( true !== month.recorded ) {
		body = (
			<p className="plume-usage__breakdown-note">
				{ __(
					'Not recorded. Plume started keeping this breakdown after this month.',
					'plume'
				) }
			</p>
		);
	} else if ( isCurrent && ! formatProducedList( month ) ) {
		body = (
			<p className="plume-usage__breakdown-note">
				{ __( 'Nothing used yet this month.', 'plume' ) }
			</p>
		);
	} else {
		body = (
			<table className="plume-usage__table">
				<caption className="screen-reader-text">{ heading }</caption>
				<thead>
					<tr>
						<th scope="col">{ __( 'Feature', 'plume' ) }</th>
						<th scope="col">{ __( 'Actions', 'plume' ) }</th>
						<th scope="col">{ __( 'Credits', 'plume' ) }</th>
					</tr>
				</thead>
				<tbody>
					{ SHOWN_FEATURES.map( ( feature ) => {
						const { actions, credits } = getFeatureUsage(
							month,
							feature
						);
						return (
							<tr key={ feature }>
								<th scope="row">{ featureLabel( feature ) }</th>
								<td>{ actions.toLocaleString() }</td>
								<td>{ credits.toLocaleString() }</td>
							</tr>
						);
					} ) }
				</tbody>
				<tfoot>
					<tr>
						<th scope="row">{ __( 'Total', 'plume' ) }</th>
						<td>
							{ /* Actions are different units per feature
							     (drafts, suggestions, messages), so they
							     are not added up. */ }
							<span aria-hidden="true">—</span>
							<span className="screen-reader-text">
								{ __( 'Not added up', 'plume' ) }
							</span>
						</td>
						<td>
							{ getShownCreditsTotal( month ).toLocaleString() }
						</td>
					</tr>
				</tfoot>
			</table>
		);
	}

	return (
		<section className="plume-usage__month" aria-labelledby={ headingId }>
			<h3 id={ headingId } className="plume-usage__month-title">
				{ heading }
			</h3>
			{ body }
		</section>
	);
}
