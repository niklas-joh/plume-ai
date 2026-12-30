import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { dropAsk, keepAsk } from '../../../shared/askKey';
import { chatFromUrl } from './chatAddress';
import ChangeActions from './ChangeActions';
import ChangeList from './ChangeList';
import DraftDialogs from './DraftDialogs';
import DraftFrame from './DraftFrame';
import ReviewPreviewStatus from './ReviewPreviewStatus';
import { changeKind, eachPart } from './draftDocument';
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
	// Set once the post has been opened in the editor, where it may be saved.
	const wasSentToEditor = useRef( false );

	useEffect( () => {
		if ( ! preview ) {
			return;
		}
		if ( version && version.plan.id !== plan.id ) {
			speak( __( 'Change updated', 'plume' ) );
		}
		setVersion( { plan, preview, look } );
	}, [ preview ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const drop = () =>
		discard( () => {
			dropAsk( plan.post_id );
			onDiscarded();
		} );

	useEffect( () => {
		if ( httpStatus === 404 ) {
			onGone();
		}
		// Saved in the editor since, so this change can never be applied.
		if ( httpStatus === 409 && wasSentToEditor.current ) {
			drop();
		}
	}, [ httpStatus ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Coming back from the editor, the post is read again.
	useEffect( () => {
		const readAgain = () => wasSentToEditor.current && retry();
		window.addEventListener( 'focus', readAgain );
		return () => window.removeEventListener( 'focus', readAgain );
	}, [ retry ] );

	// The editor puts the change in, once, without saving.
	const keep = () => {
		wasSentToEditor.current = true;
		keepAsk( plan.post_id, '', { plan: plan.id }, chatFromUrl() );
	};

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
		() => changeKind( __( 'Changed post', 'plume' ), parts ),
		[ parts ]
	);
	const runs = useMemo( () => eachPart( parts ), [ parts ] );

	const publishes = shown?.preview.changes?.some(
		( change ) => change.field === 'status' && change.visibility === 'live'
	);
	const editUrl = version?.preview.edit_url;

	function apply() {
		run(
			() => executePlan( plan ),
			( res ) => {
				dropAsk( plan.post_id );
				onApplied( {
					changes: plan.changes,
					editUrl: res.edit_url,
					postId: res.post_id,
					planType: 'update',
					postType: 'post',
					scheduledFor: '',
					notSaved: res.not_saved ?? '',
					postAction: res.post_action,
				} );
			},
			// The post may have changed meanwhile, so it is read and drawn again.
			() => {
				setLook( ( n ) => n + 1 );
				retry();
			}
		);
	}

	return (
		<div className="plume-draft-pane">
			<ChangeActions
				isPhone={ isPhone }
				held={ held }
				locked={ locked }
				isSaving={ isSaving }
				previewUrl={ inTheme ? url : '' }
				editUrl={ editUrl }
				editProps={ { rel: 'opener', onClick: keep, onAuxClick: keep } }
				applyLabel={
					publishes
						? __( 'Apply and publish', 'plume' )
						: __( 'Apply update', 'plume' )
				}
				onDiscard={ () => setDialog( 'discard' ) }
				onApply={ () =>
					publishes ? setDialog( 'publish' ) : apply()
				}
			/>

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
				onDiscard={ drop }
				discard={ {
					title: __( 'Discard this change?', 'plume' ),
					keep: __( 'Keep change', 'plume' ),
				} }
			/>
		</div>
	);
}
