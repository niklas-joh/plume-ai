import { __, sprintf } from '@wordpress/i18n';
import { getSettings } from '@wordpress/date';
import MarkdownContent from '../shared/MarkdownContent';
import { statusLabel } from '../shared/PostStatusBadge';
import { formatCivil } from '../calendar/dateMath';

// A constant, so the sanitised output is memoised. No `img`: a remote image would load when the
// panel opens, which a run that read other people's text could use to signal out.
export const ALLOWED_TAGS = [
	'p',
	'br',
	'strong',
	'em',
	'b',
	'i',
	'u',
	'ul',
	'ol',
	'li',
	'blockquote',
	'code',
	'pre',
	'h1',
	'h2',
	'h3',
	'h4',
	'h5',
	'h6',
	'a',
	'hr',
	'table',
	'thead',
	'tbody',
	'tr',
	'th',
	'td',
];

/**
 * What would change, in full.
 *
 * A new post shows the draft as it will read. An edit shows the post as it is now beside the
 * proposed text. Everything is run through MarkdownContent with a short tag list, because the text
 * can come from a run that read other people's writing.
 *
 * @param {Object} props
 * @param {Object} props.preview `preview` of a proposal from the inbox route.
 * @return {ReactElement|null} The preview.
 */
export default function Preview( { preview } ) {
	if ( ! preview || 'other' === preview.type ) {
		return (
			<p className="plume-inbox__note">
				{ __(
					'There is no preview for this kind of change.',
					'plume'
				) }
			</p>
		);
	}

	if ( 'new_post' === preview.type ) {
		const { formats } = getSettings();
		const meta = Object.entries( preview.meta ?? {} );
		return (
			<div className="plume-inbox__preview">
				<h4>{ preview.title }</h4>
				<p className="plume-inbox__note">
					{ preview.postType }, { statusLabel( preview.status ) }
					{ preview.scheduledFor &&
						' · ' +
							sprintf(
								/* translators: 1: date, 2: time, in the site's own format. */
								__( 'Scheduled for %1$s at %2$s', 'plume' ),
								formatCivil(
									preview.scheduledFor,
									formats.date
								),
								formatCivil(
									preview.scheduledFor,
									formats.time
								)
							) }
				</p>
				<MarkdownContent
					content={ preview.content }
					allowedTags={ ALLOWED_TAGS }
					className="plume-inbox__content"
				/>
				{ meta.length > 0 && (
					<dl className="plume-inbox__meta">
						{ meta.map( ( [ key, value ] ) => (
							<div key={ key }>
								<dt>{ key }</dt>
								<dd>{ value }</dd>
							</div>
						) ) }
					</dl>
				) }
			</div>
		);
	}

	return (
		<div className="plume-inbox__preview">
			{ preview.title && <h4>{ preview.title }</h4> }
			{ ! preview.visible && (
				<p className="plume-inbox__note">
					{ __(
						'You cannot edit this post, so its current text is not shown.',
						'plume'
					) }
				</p>
			) }
			{ preview.live && (
				<p className="plume-inbox__note">
					{ __( 'This post is live.', 'plume' ) }
				</p>
			) }
			<div className="plume-inbox__columns">
				{ preview.visible && (
					<section aria-labelledby="plume-inbox-before">
						<h5 id="plume-inbox-before">
							{ __( 'Now', 'plume' ) }
						</h5>
						<MarkdownContent
							content={ preview.before }
							allowedTags={ ALLOWED_TAGS }
							className="plume-inbox__content"
						/>
					</section>
				) }
				<section aria-labelledby="plume-inbox-after">
					<h5 id="plume-inbox-after">
						{ __( 'Proposed', 'plume' ) }
					</h5>
					<MarkdownContent
						content={ preview.after }
						allowedTags={ ALLOWED_TAGS }
						className="plume-inbox__content"
					/>
				</section>
			</div>
		</div>
	);
}
