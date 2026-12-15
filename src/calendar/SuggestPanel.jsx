import { useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { getSettings } from '@wordpress/date';
import { Button, Notice, Spinner } from '@wordpress/components';
import Badge from '../shared/Badge';
import OutOfCreditsNotice from '../shared/OutOfCreditsNotice';
import { isOutOfCreditsError } from '../shared/credits';
import { getErrorMessage } from '../shared/errors';
import { buildScheduleUrl } from '../shared/scheduleLink';
import { DEFAULT_WRITE_TIME, formatCivil } from './dateMath';

const HEADING_ID = 'plume-calendar-suggest-heading';

/**
 * Ideas for the empty days: a topic for each, with "Write it" and "Skip".
 *
 * "Write it" opens the Generator in a new tab with the topic as its title and the day, at the
 * usual 09:00, as its schedule, so the other ideas stay here. Nothing is written until the person
 * presses Generate there.
 *
 * @param {Object}   props
 * @param {Object[]} props.ideas    `{ date, title, category, reason }` for each empty day.
 * @param {boolean}  props.loading  Whether the ideas are being fetched.
 * @param {?Object}  props.error    Request error, if any.
 * @param {boolean}  props.asked    Whether the person has asked since the screen opened.
 * @param {string}   props.writeUrl Generator URL.
 * @param {Function} props.onSkip   `( date ) => void`.
 * @param {Function} props.onClose  `() => void`, closes the panel.
 * @return {?ReactElement} The panel, or null before the first press.
 */
export default function SuggestPanel( {
	ideas,
	loading,
	error,
	asked,
	writeUrl,
	onSkip,
	onClose,
} ) {
	const heading = useRef( null );

	// Move focus to the panel when ideas arrive, and say how many.
	useEffect( () => {
		if ( asked && ! loading ) {
			heading.current?.focus();
			if ( ! error ) {
				speak(
					ideas.length
						? sprintf(
								/* translators: %d: number of post ideas. */
								__( '%d post ideas are ready.', 'plume' ),
								ideas.length
							)
						: __( 'No ideas were needed.', 'plume' )
				);
			}
		}
		// Only when a request finishes, not on every skip.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ asked, loading, error ] );

	if ( ! asked ) {
		return null;
	}
	const settings = getSettings();

	return (
		<section
			className="plume-calendar__tray plume-calendar__suggest"
			aria-labelledby={ HEADING_ID }
			aria-busy={ loading }
		>
			<h2 id={ HEADING_ID } tabIndex={ -1 } ref={ heading }>
				{ __( 'Ideas for the next two weeks', 'plume' ) }
			</h2>
			{ loading && (
				<p className="plume-calendar__empty">
					<Spinner /> { __( 'Looking for ideas…', 'plume' ) }
				</p>
			) }
			{ error &&
				( isOutOfCreditsError( error ) ? (
					<OutOfCreditsNotice
						websiteUrl={ window.plumeData?.websiteUrl ?? '' }
						screen="generator"
						settingsUrl={ window.plumeData?.settingsUrl ?? '' }
					/>
				) : (
					<Notice status="error" isDismissible={ false }>
						{ getErrorMessage(
							error,
							__( 'Could not get ideas.', 'plume' )
						) }
					</Notice>
				) ) }
			{ ! loading && ! error && ! ideas.length && (
				<p className="plume-calendar__empty">
					{ __(
						'Every day in the next two weeks already has a post, or you have skipped every idea. Press the button again for new ones.',
						'plume'
					) }
				</p>
			) }
			{ ideas.length > 0 && (
				<ul className="plume-calendar__posts">
					{ ideas.map( ( idea ) => {
						const day = formatCivil(
							idea.date,
							settings.formats.date
						);
						return (
							<li
								key={ idea.date }
								className="plume-calendar__post"
							>
								<span className="plume-calendar__time">
									{ day }
								</span>
								<span>{ idea.title }</span>
								{ idea.category && (
									<Badge variant="muted">
										{ idea.category }
									</Badge>
								) }
								{ idea.reason && (
									<span className="plume-calendar__note">
										{ idea.reason }
									</span>
								) }
								<Button
									variant="primary"
									size="small"
									href={ buildScheduleUrl(
										writeUrl,
										`${ idea.date }T${ DEFAULT_WRITE_TIME }`,
										idea.title
									) }
									target="_blank"
									rel="noopener"
								>
									{ __( 'Write it', 'plume' ) }
									<span className="screen-reader-text">
										{ ' ' }
										{ sprintf(
											/* translators: 1: day, 2: idea title. */
											__(
												'for %1$s: %2$s (opens in a new tab)',
												'plume'
											),
											day,
											idea.title
										) }
									</span>
								</Button>
								<Button
									variant="tertiary"
									size="small"
									onClick={ () => {
										onSkip( idea.date );
										speak( __( 'Idea skipped.', 'plume' ) );
										// The row is gone, so keep focus in the panel.
										heading.current?.focus();
									} }
								>
									{ __( 'Skip', 'plume' ) }
									<span className="screen-reader-text">
										{ ' ' }
										{ sprintf(
											/* translators: %s: idea title. */
											__( '"%s"', 'plume' ),
											idea.title
										) }
									</span>
								</Button>
							</li>
						);
					} ) }
				</ul>
			) }
			<Button variant="tertiary" onClick={ onClose }>
				{ __( 'Close', 'plume' ) }
			</Button>
		</section>
	);
}
