import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Button,
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Notice,
} from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { ChevronDown, Trash2 } from 'lucide-react';
import DraftDialogs from './DraftDialogs';
import DraftExtras from './DraftExtras';
import DraftFrame from './DraftFrame';
import DraftText from './DraftText';
import ReviewPreviewStatus from './ReviewPreviewStatus';
import draftChoices, { STATUSES } from './draftChoices';
import { editorLink } from './chatAddress';
import { changedRuns } from './draftOutline';
import executePlan from './executePlan';
import usePlanActions from './usePlanActions';
import usePlanPreview from './usePlanPreview';
import './draft-pane.css';

/**
 * A new post draft beside the chat, in the site's own theme, with the buttons
 * that decide what happens to it. Nothing is saved before one of them is used.
 *
 * A draft that cannot be drawn by the theme is shown as plain writing. A new
 * version takes the place of the one on screen only once it can be shown, with
 * the changed parts marked.
 *
 * @example
 * <DraftPane plan={ plan } isBusy={ isLoading } isPhone={ false } onSaved={ done } onDiscarded={ close } onGone={ expired } />
 *
 * @param {Object}   props
 * @param {Object}   props.plan        The waiting plan of a new post.
 * @param {boolean}  props.isBusy      A reply is being written, so nothing may be saved yet.
 * @param {boolean}  props.isPhone     Whether the window is the size of a phone's.
 * @param {Function} props.onSaved     Called with what toAppliedPlanMessage() takes.
 * @param {Function} props.onDiscarded Called once the draft is removed.
 * @param {Function} props.onGone      Called when the draft is no longer kept.
 * @param {Function} [props.navigate]  Opens an address in this tab.
 * @return {ReactElement}
 */
export default function DraftPane( {
	plan,
	isBusy,
	isPhone,
	onSaved,
	onDiscarded,
	onGone,
	navigate = ( url ) => window.location.assign( url ),
} ) {
	const {
		status,
		preview,
		error: previewError,
		httpStatus,
		canRetry,
		retry,
	} = usePlanPreview( plan );
	// The last version that could be shown, with what it changed.
	const [ version, setVersion ] = useState( null );
	const [ drawn, setDrawn ] = useState( '' );
	const [ failed, setFailed ] = useState( '' );
	const { isSaving, error, setError, dialog, setDialog, run, discard } =
		usePlanActions( plan, onGone );
	useEffect( () => {
		if ( ! preview ) {
			return;
		}
		if ( version && version.plan.id !== plan.id ) {
			speak( __( 'Draft updated', 'plume' ) );
		}
		setVersion( {
			plan,
			preview,
			changed:
				version && version.plan.id !== plan.id
					? changedRuns(
							version.preview.parts ?? [],
							preview.parts ?? []
						)
					: ( version?.changed ?? [] ),
		} );
	}, [ preview ] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if ( httpStatus === 404 ) {
			onGone();
		}
	}, [ httpStatus ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const fail = useCallback( ( url ) => setFailed( url ), [] );

	const url = version?.preview.draft_url;
	const inTheme = Boolean( url ) && failed !== url;
	// Nothing is saved before the person has been shown it.
	const isShownNow =
		version?.plan.id === plan.id && ( ! inTheme || drawn === url );
	const locked = isBusy || isSaving || ! isShownNow;
	const { main, others } = draftChoices(
		plan,
		Boolean( window.plumeData?.draftPublish )
	);

	/**
	 * Save the draft the person is looking at.
	 *
	 * @param {string}  way      One of the keys of STATUSES.
	 * @param {string}  [date]   When to publish, for a schedule.
	 * @param {boolean} [toEdit] Open the saved draft in the editor.
	 * @return {Promise<void>} Settled once the answer is in.
	 */
	function save( way, date = '', toEdit = false ) {
		return run(
			() =>
				executePlan( plan, {
					status: STATUSES[ way ],
					...( date && { post_date: date } ),
				} ),
			( res ) => {
				if ( toEdit && res.edit_url ) {
					navigate( editorLink( res.edit_url ) );
					return;
				}
				onSaved( {
					changes: plan.outline ?? plan.title,
					editUrl: res.edit_url,
					postId: res.post_id,
					planType: 'create',
					postType: 'post',
					scheduledFor:
						res.status === 'future' ? date.slice( 0, 16 ) : '',
					notSaved: res.not_saved ?? '',
					postAction: res.post_action,
				} );
			}
		);
	}

	function choose( way, date = '' ) {
		if ( way === 'publish' ) {
			// The button that publishes changes its name, so it always asks.
			setDialog( 'publish' );
		} else if ( way === 'schedule' && ! date ) {
			setDialog( 'schedule' );
		} else {
			save( way, date );
		}
	}

	const held = isBusy || isSaving;

	return (
		<div className="plume-draft-pane">
			<div className="plume-draft-pane__actions">
				<Button
					className="plume-draft-pane__discard"
					variant="tertiary"
					icon={ isPhone ? <Trash2 size={ 20 } /> : undefined }
					label={ isPhone ? __( 'Discard', 'plume' ) : undefined }
					disabled={ held }
					accessibleWhenDisabled
					onClick={ () => setDialog( 'discard' ) }
				>
					{ isPhone ? null : __( 'Discard', 'plume' ) }
				</Button>
				<Button
					variant="secondary"
					disabled={ locked }
					accessibleWhenDisabled
					onClick={ () => save( 'draft', '', true ) }
				>
					{ __( 'Edit in WordPress', 'plume' ) }
				</Button>
				<div className="plume-draft-pane__split">
					<Button
						variant="primary"
						isBusy={ isSaving }
						disabled={ locked }
						accessibleWhenDisabled
						onClick={ () => choose( main.id, main.date ) }
					>
						{ main.label }
					</Button>
					<DropdownMenu
						icon={ <ChevronDown size={ 18 } /> }
						label={ __( 'More ways to save', 'plume' ) }
						popoverProps={ {
							placement: isPhone ? 'top-end' : 'bottom-end',
						} }
						toggleProps={ {
							variant: 'primary',
							disabled: locked,
							accessibleWhenDisabled: true,
						} }
					>
						{ ( { onClose } ) => (
							<MenuGroup>
								{ others.map( ( { id, label } ) => (
									<MenuItem
										key={ id }
										disabled={ locked }
										onClick={ () => {
											onClose();
											choose( id );
										} }
									>
										{ label }
									</MenuItem>
								) ) }
							</MenuGroup>
						) }
					</DropdownMenu>
				</div>
			</div>

			{ error && (
				<Notice status="error" onRemove={ () => setError( null ) }>
					{ error }
				</Notice>
			) }
			{ status === 'error' && (
				<ReviewPreviewStatus
					status={ status }
					error={ previewError }
					canRetry={ canRetry }
					onRetry={ retry }
				/>
			) }

			<div className="plume-draft-pane__view">
				{ inTheme && (
					<DraftFrame
						src={ url }
						title={ version.plan.title ?? '' }
						changed={ version.changed }
						onDrawn={ setDrawn }
						onFail={ fail }
					/>
				) }
				{ version && ! inTheme && (
					<div
						className="plume-draft-pane__plain plume-draft"
						role="region"
						aria-label={ __( 'Draft preview', 'plume' ) }
						// It scrolls, so the keyboard must reach it.
						tabIndex={ 0 }
					>
						<DraftText
							title={ version.plan.title ?? '' }
							content={ version.plan.content ?? '' }
							savedContent={ version.preview.proposed ?? null }
						/>
					</div>
				) }
				{ ! version && status === 'loading' && (
					<ReviewPreviewStatus status="loading" />
				) }
			</div>

			{ version && (
				<DraftExtras
					key={ `extras-${ version.plan.id }` }
					preview={ version.preview }
				/>
			) }

			<DraftDialogs
				key={ `dialogs-${ plan.id }` }
				open={ dialog }
				date={ plan.suggested_date }
				onClose={ () => setDialog( null ) }
				onPublish={ () => save( 'publish' ) }
				onSchedule={ ( date ) => save( 'schedule', date ) }
				onDiscard={ () => discard( onDiscarded ) }
			/>
		</div>
	);
}
