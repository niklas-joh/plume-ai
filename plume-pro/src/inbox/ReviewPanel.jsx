import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import { getErrorMessage } from '../../../src/shared/errors';
import Preview from './Preview';
import { usedText } from './activityText';

/**
 * The full proposal, beside the list: what would change, why the run proposed it and what it cost.
 *
 * Loads the proposal on its own, because the list carries no post text. Approve and edit applies the
 * change, then the parent opens the post in the editor.
 *
 * @param {Object}   props
 * @param {number}   props.id             Proposal id.
 * @param {Function} props.load           Loads one proposal: `( id ) => Promise<Object>`.
 * @param {boolean}  props.busy           Whether a decision is being made.
 * @param {Function} props.onApprove      Called with the id.
 * @param {Function} props.onApproveEdit  Called with the id.
 * @param {Function} props.onReject       Called with the id.
 * @param {Function} props.onClose        Called when the panel is closed.
 * @return {ReactElement} The panel.
 */
export default function ReviewPanel( {
	id,
	load,
	busy,
	onApprove,
	onApproveEdit,
	onReject,
	onClose,
} ) {
	const [ state, setState ] = useState( {
		item: null,
		error: null,
	} );
	const heading = useRef( null );

	useEffect( () => {
		let current = true;
		setState( { item: null, error: null } );
		load( id )
			.then( ( item ) => current && setState( { item, error: null } ) )
			.catch( ( error ) => current && setState( { item: null, error } ) );
		return () => {
			current = false;
		};
	}, [ id, load ] );

	useEffect( () => {
		heading.current?.focus();
	}, [ state.item ] );

	const { item, error } = state;
	const decidable = item?.canApply && ! busy;

	return (
		<aside
			className="plume-inbox__panel"
			aria-label={ __( 'Review this change', 'plume-pro' ) }
		>
			<div className="plume-inbox__panel-top">
				<h3 tabIndex={ -1 } ref={ heading }>
					{ item?.summary ?? __( 'Review this change', 'plume-pro' ) }
				</h3>
				<Button variant="tertiary" size="small" onClick={ onClose }>
					{ __( 'Close', 'plume-pro' ) }
				</Button>
			</div>
			{ ! item && ! error && <Spinner /> }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ getErrorMessage(
						error,
						__( 'Could not load this change.', 'plume-pro' )
					) }
				</Notice>
			) }
			{ item && (
				<>
					<p className="plume-inbox__meta-line">
						{ item.run.skill }
						{ item.run.spent > 0 &&
							' · ' + usedText( item.run.spent ) }
					</p>
					{ item.reason && (
						<p>
							<strong>{ __( 'Why:', 'plume-pro' ) }</strong>{ ' ' }
							{ item.reason }
						</p>
					) }
					{ item.run.tainted && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'This task read text written by other people, such as comments. Read the change before you approve it.',
								'plume-pro'
							) }
						</Notice>
					) }
					{ item.unverifiedBase && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'The post may have changed after Plume read it. Check the text before you approve.',
								'plume-pro'
							) }
						</Notice>
					) }
					{ ! item.canApply && item.blockedReason && (
						<Notice status="info" isDismissible={ false }>
							{ item.blockedReason }
						</Notice>
					) }
					<Preview preview={ item.preview } />
					<div className="plume-inbox__panel-actions">
						<Button
							variant="primary"
							disabled={ ! decidable }
							accessibleWhenDisabled
							onClick={ () => onApprove( item.id ) }
						>
							{ __( 'Approve', 'plume-pro' ) }
						</Button>
						<Button
							variant="secondary"
							disabled={ ! decidable }
							accessibleWhenDisabled
							onClick={ () => onApproveEdit( item.id ) }
						>
							{ __( 'Approve and edit', 'plume-pro' ) }
						</Button>
						<Button
							variant="tertiary"
							isDestructive
							disabled={ busy }
							accessibleWhenDisabled
							onClick={ () => onReject( item.id ) }
						>
							{ __( 'Reject', 'plume-pro' ) }
						</Button>
					</div>
				</>
			) }
		</aside>
	);
}
