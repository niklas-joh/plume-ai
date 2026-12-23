import { __ } from '@wordpress/i18n';
import { ChevronDown, ChevronUp, FileText } from 'lucide-react';
import MarkdownContent from '../../../shared/MarkdownContent';

/**
 * The plan's prose summary of an update, a section that folds away above the diff.
 *
 * @param {Object}   props
 * @param {string}   props.changes  Summary of the proposed changes, in Markdown.
 * @param {boolean}  props.isOpen   Whether the summary is shown.
 * @param {Function} props.onToggle Called to open or close the section.
 * @return {ReactElement}
 */
export default function ReviewSummary( { changes, isOpen, onToggle } ) {
	return (
		<div
			className={ `plume-review-drawer__summary${
				isOpen ? '' : ' plume-review-drawer__summary--collapsed'
			}` }
		>
			<div
				className="plume-review-drawer__summary-header"
				onClick={ onToggle }
				role="button"
				tabIndex={ 0 }
				onKeyDown={ ( e ) => {
					if ( e.key === 'Enter' || e.key === ' ' ) {
						e.preventDefault();
						onToggle();
					}
				} }
				aria-expanded={ isOpen }
			>
				<FileText size={ 12 } />
				<span style={ { flex: 1 } }>
					{ __( 'Summary of changes', 'plume' ) }
				</span>
				{ isOpen ? (
					<ChevronUp size={ 12 } />
				) : (
					<ChevronDown size={ 12 } />
				) }
			</div>
			{ isOpen && (
				<MarkdownContent
					content={ changes }
					className="plume-plan-summary"
				/>
			) }
		</div>
	);
}
