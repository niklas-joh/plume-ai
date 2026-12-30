import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Notice } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { Eye, Pencil, Trash2 } from 'lucide-react';
import ChangeList from './ChangeList';
import DraftDialogs from './DraftDialogs';
import DraftFrame from './DraftFrame';
import ReviewPreviewStatus from './ReviewPreviewStatus';
import { isGoodChange, markChanges, still, unpin } from './draftDocument';
import executePlan from './executePlan';
import usePlanActions from './usePlanActions';
import usePlanPreview from './usePlanPreview';
import './draft-pane.css';

/**
 * A waiting change to a post beside the chat: the post as the site's theme would
 * draw it, a line round each changed part, and the buttons that decide.
 *
 * A change the theme cannot show is listed instead. Apply stays off until the
 * version that would be saved is on screen.
 *
 * @example
 * <ChangePane plan={ plan } isBusy={ isLoading } isPhone={ false } onApplied={ done } onDiscarded={ close } onGone={ expired } />
 *
 * @param {Object}   props
 * @param {Object}   props.plan        The waiting plan of an update to a post.
 * @param {boolean}  props.isBusy      A reply is being written, so nothing may be saved yet.
 * @param {boolean}  props.isPhone     Whether the window is the size of a phone's.
 * @param {Function} props.onApplied   Called with what toAppliedPlanMessage() takes.
 * @param {Function} props.onDiscarded Called once the change is removed.
 * @param {Function} props.onGone      Called when the change is no longer kept.
 * @return {ReactElement}
 */
export default function ChangePane( {
	plan,
	isBusy,
	isPhone,
	onApplied,
	onDiscarded,
	onGone,
} ) {
	const {
		status,
		preview,
		error: previewError,
		httpStatus,
		canRetry,
		retry,
	} = usePlanPreview( plan );
	const { isSaving, error, setError, dialog, setDialog, run, discard } =
		usePlanActions( plan, onGone );
	// The last version the server answered for, which stays up while the next loads.
	const [ version, setVersion ] = useState( null );
	// Counts reloads, so that a change drawn again is loaded again.
	const [ look, setLook ] = useState( 0 );
	const [ drawn, setDrawn ] = useState( '' );
	const [ failed, setFailed ] = useState( '' );

	useEffect( () => {
		if ( ! preview ) {
			return;
		}
		if ( version && version.plan.id !== plan.id ) {
			speak( __( 'Change updated', 'plume' ) );
		}
		setVersion( { plan, preview, look } );
	}, [ preview ] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if ( httpStatus === 404 ) {
			onGone();
		}
	}, [ httpStatus ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const fail = useCallback( ( url ) => setFailed( url ), [] );

	// A version the server no longer answers for is not left on screen.
	const shown = status === 'error' ? null : version;
	const url = shown?.preview.draft_url
		? `${ shown.preview.draft_url }&plume_look=${ shown.look }`
		: '';
	const inTheme = Boolean( url ) && failed !== url;
	// Nothing is saved before the person has been shown it.
	const isShownNow =
		status === 'ready' &&
		version?.plan.id === plan.id &&
		( ! inTheme || drawn === url );
	const locked = isBusy || isSaving || ! isShownNow;
	const held = isBusy || isSaving;

	const parts = version?.preview.parts ?? 0;
	const kind = useMemo(
		() => ( {
			label: __( 'Changed post', 'plume' ),
			isGood: ( doc, frame ) => {
				// Nothing new may wait behind a folded section, so all are opened before the
				// check. Sections that share a name would close each other.
				doc?.querySelectorAll( 'details' ).forEach( ( section ) => {
					section.removeAttribute( 'name' );
					section.open = true;
				} );
				return isGoodChange( doc, frame.clientWidth, parts );
			},
			prepare: ( doc ) => {
				still( doc );
				unpin( doc );
			},
			mark: markChanges,
		} ),
		[ parts ]
	);
	const runs = useMemo(
		() => Array.from( { length: parts }, ( _, i ) => [ i, i ] ),
		[ parts ]
	);

	const publishes = shown?.preview.changes?.some(
		( change ) => change.field === 'status' && change.visibility === 'live'
	);
	const editUrl = version?.preview.edit_url;

	function apply() {
		run(
			() => executePlan( plan ),
			( res ) =>
				onApplied( {
					changes: plan.changes,
					editUrl: res.edit_url,
					postId: res.post_id,
					planType: 'update',
					postType: 'post',
					scheduledFor: '',
					notSaved: res.not_saved ?? '',
					postAction: res.post_action,
				} ),
			// The post may have changed meanwhile, so it is read and drawn again.
			() => {
				setLook( ( n ) => n + 1 );
				retry();
			}
		);
	}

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
				{ inTheme && (
					<Button
						variant="tertiary"
						href={ url }
						target="_blank"
						rel="noreferrer"
						icon={ isPhone ? <Eye size={ 20 } /> : undefined }
						label={ isPhone ? __( 'Preview', 'plume' ) : undefined }
					>
						{ isPhone ? null : __( 'Preview', 'plume' ) }
					</Button>
				) }
				{ editUrl && (
					<Button
						variant={ isPhone ? 'tertiary' : 'secondary' }
						href={ editUrl }
						target="_blank"
						rel="noreferrer"
						icon={ isPhone ? <Pencil size={ 20 } /> : undefined }
						label={
							isPhone
								? __( 'Edit in the editor', 'plume' )
								: undefined
						}
					>
						{ isPhone ? null : __( 'Edit in the editor', 'plume' ) }
					</Button>
				) }
				<Button
					variant="primary"
					isBusy={ isSaving }
					disabled={ locked }
					accessibleWhenDisabled
					onClick={ () =>
						publishes ? setDialog( 'publish' ) : apply()
					}
				>
					{ publishes
						? __( 'Apply and publish', 'plume' )
						: __( 'Apply update', 'plume' ) }
				</Button>
			</div>

			{ error && status !== 'error' && (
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

			{ inTheme && (
				<div className="plume-draft-pane__view">
					<DraftFrame
						src={ url }
						title={ shown.plan.new_title ?? '' }
						changed={ runs }
						kind={ kind }
						onDrawn={ setDrawn }
						onFail={ fail }
					/>
				</div>
			) }
			{ ! version && status === 'loading' && (
				<div className="plume-draft-pane__view">
					<ReviewPreviewStatus status="loading" />
				</div>
			) }

			{ shown && (
				<ChangeList
					key={ shown.plan.id }
					preview={ shown.preview }
					isDrawn={ inTheme }
				/>
			) }

			<DraftDialogs
				key={ `dialogs-${ plan.id }` }
				open={ dialog }
				onClose={ () => setDialog( null ) }
				onPublish={ apply }
				onDiscard={ () => discard( onDiscarded ) }
				discard={ {
					title: __( 'Discard this change?', 'plume' ),
					keep: __( 'Keep change', 'plume' ),
				} }
			/>
		</div>
	);
}
