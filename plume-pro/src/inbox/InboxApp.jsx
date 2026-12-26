import { useCallback, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { Button, Notice, Spinner } from '@wordpress/components';
import { getErrorMessage } from '../../../src/shared/errors';
import { isSafeHref } from '../../../src/shared/safeHref';
import ProposalCard from './ProposalCard';
import ReviewPanel from './ReviewPanel';
import { undoProposal } from './useInbox';

const HEADING_ID = 'plume-inbox-heading';

/**
 * The review inbox: the changes Plume's background work wants to make, waiting for a yes.
 *
 * This is the first tab, "Needs your review", of the Activity screen. Approving applies the change as
 * the person using the screen; the server checks everything again, so a button here never decides anything.
 * The tab's state is held by the screen above, so the list survives a visit to another tab, while the
 * ticked boxes and the open panel reset when the person leaves.
 *
 * @param {Object} props
 * @param {Object} props.inbox State and controls from `useInbox()`.
 * @return {ReactElement} The tab's content.
 */
export default function InboxApp( { inbox } ) {
	const bulkLimit = window.plumeData?.inbox?.bulkLimit ?? 10;
	const [ selected, setSelected ] = useState( [] );
	const [ openId, setOpenId ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	// The date each open panel showed, so approving never schedules a date moved since.
	const shownDates = useRef( {} );
	const load = useCallback(
		async ( id ) => {
			const item = await inbox.detail( id );
			shownDates.current[ id ] = item?.scheduledFor ?? '';
			return item;
		},
		[ inbox.detail ] // eslint-disable-line react-hooks/exhaustive-deps
	);

	const tell = useCallback( ( status, message, extra = {} ) => {
		setNotice( { status, message, ...extra } );
		speak( message, 'assertive' === status ? 'assertive' : 'polite' );
	}, [] );

	const toggle = ( id ) =>
		setSelected( ( previous ) =>
			previous.includes( id )
				? previous.filter( ( other ) => other !== id )
				: [ ...previous, id ]
		);

	const afterDecision = ( id ) => {
		setSelected( ( previous ) =>
			previous.filter( ( other ) => other !== id )
		);
		if ( openId === id ) {
			setOpenId( null );
			document.getElementById( HEADING_ID )?.focus();
		}
	};

	const approve = async ( id, thenEdit = false ) => {
		try {
			const shown =
				shownDates.current[ id ] ??
				inbox.items.find( ( item ) => item.id === id )?.scheduledFor ??
				'';
			const body = await inbox.approve( id, shown );
			if ( null === body ) {
				return;
			}
			afterDecision( id );
			if ( thenEdit && isSafeHref( body.editUrl ) ) {
				window.location.assign( body.editUrl );
				return;
			}
			tell(
				'success',
				__( 'Approved. The change has been made.', 'plume-pro' ),
				{
					...( isSafeHref( body.editUrl )
						? { editUrl: body.editUrl }
						: {} ),
					...( body.canUndo ? { undoId: id } : {} ),
				}
			);
		} catch ( error ) {
			tell(
				'error',
				getErrorMessage(
					error,
					__( 'Could not apply that change.', 'plume-pro' )
				)
			);
			inbox.reload();
		}
	};

	const reject = async ( id ) => {
		try {
			if ( null === ( await inbox.reject( id ) ) ) {
				return;
			}
			afterDecision( id );
			tell(
				'success',
				__( 'Rejected. Nothing was changed.', 'plume-pro' )
			);
		} catch ( error ) {
			tell(
				'error',
				getErrorMessage(
					error,
					__( 'Could not reject that change.', 'plume-pro' )
				)
			);
			inbox.reload();
		}
	};

	const undo = async ( id ) => {
		setNotice( null );
		try {
			await undoProposal( id );
			document.getElementById( HEADING_ID )?.focus();
			tell(
				'success',
				__(
					'Undone. The post is in the Trash and the change is waiting for your review again.',
					'plume-pro'
				)
			);
		} catch ( error ) {
			tell(
				'error',
				getErrorMessage(
					error,
					__( 'Could not undo that change.', 'plume-pro' )
				)
			);
		}
		inbox.reload();
	};

	const bulk = async ( action ) => {
		try {
			const results = await inbox.bulk( action, selected );
			setSelected( [] );
			const done = results.filter( ( r ) =>
				[ 'applied', 'rejected' ].includes( r.outcome )
			).length;
			const left = results.length - done;
			tell(
				left > 0 ? 'warning' : 'success',
				sprintf(
					/* translators: 1: number of proposals decided, 2: number left for you to look at. */
					__(
						'%1$d decided. %2$d still need your attention.',
						'plume-pro'
					),
					done,
					left
				)
			);
		} catch ( error ) {
			tell(
				'error',
				getErrorMessage(
					error,
					__( 'Could not decide those changes.', 'plume-pro' )
				)
			);
		}
	};

	const empty = ! inbox.loading && ! inbox.error && 0 === inbox.items.length;

	return (
		<div
			className={ `plume-inbox${ null !== openId ? ' has-panel' : '' }` }
		>
			<section aria-labelledby={ HEADING_ID }>
				<h2 id={ HEADING_ID } tabIndex={ -1 }>
					{ __( 'Needs your review', 'plume-pro' ) }
					{ inbox.total > 0 && (
						<span className="plume-inbox__count">
							{ inbox.total }
						</span>
					) }
				</h2>
				{ notice && (
					<Notice
						status={ notice.status }
						spokenMessage={ null }
						onRemove={ () => setNotice( null ) }
						actions={ [
							...( notice.editUrl
								? [
										{
											label: __(
												'Open the post',
												'plume-pro'
											),
											url: notice.editUrl,
										},
									]
								: [] ),
							...( notice.undoId
								? [
										{
											label: __( 'Undo', 'plume-pro' ),
											variant: 'secondary',
											onClick: () =>
												undo( notice.undoId ),
										},
									]
								: [] ),
						] }
					>
						{ notice.message }
					</Notice>
				) }
				{ inbox.error && (
					<Notice status="error" isDismissible={ false }>
						{ getErrorMessage(
							inbox.error,
							__( 'Could not load the changes.', 'plume-pro' )
						) }{ ' ' }
						<Button variant="link" onClick={ inbox.reload }>
							{ __( 'Try again', 'plume-pro' ) }
						</Button>
					</Notice>
				) }
				{ inbox.loading && <Spinner /> }
				{ empty && (
					<p className="plume-inbox__empty">
						{ __(
							'Nothing needs your review. When Plume works in the background, anything it wants to change waits here until you say yes.',
							'plume-pro'
						) }
					</p>
				) }
				{ selected.length > 0 && (
					<div
						className="plume-inbox__bulk"
						role="group"
						aria-label={ __( 'Selected changes', 'plume-pro' ) }
					>
						<span>
							{ sprintf(
								/* translators: %d: number of ticked changes. */
								_n(
									'%d selected',
									'%d selected',
									selected.length,
									'plume-pro'
								),
								selected.length
							) }
						</span>
						<Button
							variant="primary"
							size="small"
							onClick={ () => bulk( 'approve' ) }
						>
							{ __( 'Approve selected', 'plume-pro' ) }
						</Button>
						<Button
							variant="tertiary"
							size="small"
							isDestructive
							onClick={ () => bulk( 'reject' ) }
						>
							{ __( 'Reject selected', 'plume-pro' ) }
						</Button>
					</div>
				) }
				{ inbox.items.length > 0 && (
					<ul className="plume-inbox__list">
						{ inbox.items.map( ( item ) => (
							<ProposalCard
								key={ item.id }
								item={ item }
								selected={ selected.includes( item.id ) }
								canSelect={ selected.length < bulkLimit }
								busy={ Boolean( inbox.busy[ item.id ] ) }
								open={ openId === item.id }
								onSelect={ toggle }
								onOpen={ setOpenId }
								onApprove={ approve }
								onReject={ reject }
							/>
						) ) }
					</ul>
				) }
				{ inbox.total > inbox.items.length && (
					<p className="plume-inbox__more">
						{ sprintf(
							/* translators: 1: changes shown, 2: all changes waiting. */
							__(
								'Showing %1$d of %2$d changes. Decide some, then refresh to see the rest.',
								'plume-pro'
							),
							inbox.items.length,
							inbox.total
						) }{ ' ' }
						<Button variant="link" onClick={ inbox.reload }>
							{ __( 'Refresh', 'plume-pro' ) }
						</Button>
					</p>
				) }
			</section>
			{ null !== openId && (
				<ReviewPanel
					id={ openId }
					load={ load }
					busy={ Boolean( inbox.busy[ openId ] ) }
					onApprove={ approve }
					onApproveEdit={ ( id ) => approve( id, true ) }
					onReject={ reject }
					onClose={ () => {
						const id = openId;
						setOpenId( null );
						document
							.getElementById( `plume-inbox-open-${ id }` )
							?.focus();
					} }
				/>
			) }
		</div>
	);
}
