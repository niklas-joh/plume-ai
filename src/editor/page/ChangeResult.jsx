import { __, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import ChangeList from '../../shared/ChangeList';

/**
 * The answer to the last request: what was said, what changed, every address
 * that came or went, the way to undo it and what it cost.
 *
 * @example
 * <ChangeResult result={ state.result } />
 *
 * @param {Object}      props
 * @param {Object}      props.result
 * @param {string}      props.result.answer    What the model said.
 * @param {Array}       props.result.changes   What each change did.
 * @param {Object}      props.result.addresses `{added, removed}`.
 * @param {number|null} props.result.credits   Credits used, null when none were asked for.
 * @param {string|null} props.result.after     The page as the change left it.
 * @return {ReactElement}
 */
export default function ChangeResult( { result } ) {
	const { answer, changes, addresses, credits, after } = result;
	const content = useSelect(
		( select ) => select( 'core/editor' ).getEditedPostContent(),
		[]
	);
	const isUnsaved = useSelect(
		( select ) => select( 'core/editor' ).isEditedPostDirty(),
		[]
	);
	const { undo } = useDispatch( 'core/editor' );

	return (
		<div className="plume-page-change__result">
			{ answer && <p role="status">{ answer }</p> }
			<ChangeList changes={ changes } addresses={ addresses } />
			{ null !== after && (
				<>
					{ isUnsaved && (
						<p>
							{ __(
								'Nothing is live until you press Save.',
								'plume'
							) }
						</p>
					) }
					<Button
						__next40pxDefaultSize
						variant="secondary"
						onClick={ () => undo() }
						// Undo would take back whatever was done since, not this change.
						disabled={ content !== after }
						accessibleWhenDisabled
					>
						{ __( 'Undo', 'plume' ) }
					</Button>
				</>
			) }
			{ null !== credits && (
				<p className="plume-page-change__credits">
					{ sprintf(
						/* translators: %d: number of credits. */
						__( 'Credits used: %d', 'plume' ),
						credits
					) }
				</p>
			) }
		</div>
	);
}
