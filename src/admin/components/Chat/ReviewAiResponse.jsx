import { __ } from '@wordpress/i18n';
import { MessageSquare, ChevronDown, ChevronUp } from 'lucide-react';

/**
 * The assistant's answer to a revision request, in a strip that folds away.
 *
 * @param {Object}   props
 * @param {string}   props.summary  What the assistant said.
 * @param {boolean}  props.isOpen   Whether the answer is shown.
 * @param {Function} props.onToggle Called to open or close the strip.
 * @return {ReactElement}
 */
export default function ReviewAiResponse( { summary, isOpen, onToggle } ) {
	return (
		<div
			className={ `plume-review-drawer__ai-strip${
				isOpen ? '' : ' plume-review-drawer__ai-strip--collapsed'
			}` }
		>
			<div
				className="plume-review-drawer__ai-strip-header"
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
				<MessageSquare size={ 12 } />
				<span style={ { flex: 1 } }>
					{ __( 'AI response', 'plume' ) }
				</span>
				{ isOpen ? (
					<ChevronUp size={ 12 } />
				) : (
					<ChevronDown size={ 12 } />
				) }
			</div>
			{ isOpen && (
				<div className="plume-review-drawer__ai-strip-body">
					{ summary }
				</div>
			) }
		</div>
	);
}
