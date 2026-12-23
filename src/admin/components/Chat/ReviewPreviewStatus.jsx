import { __ } from '@wordpress/i18n';
import { Loader2 } from 'lucide-react';

/**
 * What stands in for the current version while it loads, or when it cannot be read.
 *
 * @param {Object}   props
 * @param {string}   props.status   'loading' or 'error'.
 * @param {string}   [props.error]  Why it could not be loaded.
 * @param {boolean}  props.canRetry Whether trying again can help.
 * @param {Function} props.onRetry  Called by the Try again button.
 * @return {ReactElement}
 */
export default function ReviewPreviewStatus( {
	status,
	error,
	canRetry,
	onRetry,
} ) {
	if ( status === 'error' ) {
		return (
			<div className="plume-review-drawer__error" role="alert">
				<span>
					{ error ||
						__(
							'The current version could not be loaded, so nothing can be applied.',
							'plume'
						) }
				</span>
				{ canRetry && (
					<button
						type="button"
						className="plume-btn plume-btn--ghost plume-btn--xs"
						onClick={ onRetry }
					>
						{ __( 'Try again', 'plume' ) }
					</button>
				) }
			</div>
		);
	}

	return (
		<div
			className="plume-review-drawer__loading"
			role="status"
			aria-live="polite"
		>
			<Loader2 size={ 20 } className="plume-spin" />
		</div>
	);
}
