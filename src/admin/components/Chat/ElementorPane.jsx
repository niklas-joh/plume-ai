import {
	useCallback,
	useEffect,
	useLayoutEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import { Trash2 } from 'lucide-react';
import { recordOpenedInElementor } from '../../../shared/telemetry';
import DraftDialogs from './DraftDialogs';
import DraftFrame from './DraftFrame';
import { isGoodPage, markElements, preparePage } from './elementorDocument';
import './draft-pane.css';

// Narrower than this and Elementor draws its tablet or phone layout.
const LAPTOP = 1100;

/**
 * An Elementor page with a change in it, beside the chat, and the buttons that
 * decide what happens to it. Visitors see nothing until Publish.
 *
 * @example
 * <ElementorPane page={ pageChange } isBusy={ isLoading } isPhone={ false } onDone={ refresh } />
 *
 * @param {Object}   props
 * @param {Object}   props.page    From usePageChanges(), while its change waits.
 * @param {boolean}  props.isBusy  A reply is being written, so nothing may be published yet.
 * @param {boolean}  props.isPhone Whether the window is the size of a phone's.
 * @param {Function} props.onDone  Called once the change is published or discarded.
 * @return {ReactElement}
 */
export default function ElementorPane( { page, isBusy, isPhone, onDone } ) {
	const { card, off, state } = page;
	const [ which, setWhich ] = useState( 'new' );
	// The preview of the ticks it was last asked for.
	const [ preview, setPreview ] = useState( null );
	const [ drawn, setDrawn ] = useState( '' );
	const [ failed, setFailed ] = useState( '' );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	// Why Publish or Discard did not happen. The page is then drawn afresh.
	const [ refusal, setRefusal ] = useState( '' );
	const [ tries, setTries ] = useState( 0 );
	const [ dialog, setDialog ] = useState( null );
	const viewRef = useRef( null );
	const queue = useRef( Promise.resolve() );
	const ticks = off.join();
	const latest = useRef( ticks );
	latest.current = ticks;

	// A line ticked or unticked is shown as soon as it is drawn.
	useEffect( () => setWhich( 'new' ), [ ticks ] );

	// One at a time, since the server writes one copy of the page. A reply may
	// have taken that copy away, so it is written again after each one.
	useEffect( () => {
		if ( isBusy ) {
			setDrawn( '' );
			return;
		}
		setError( '' );
		queue.current = queue.current.then( async () => {
			if ( latest.current !== ticks ) {
				return;
			}
			try {
				const { url } = await page.call( 'show', {
					change: card.change,
					off,
				} );
				// The address stays the same, so the frame is told it is new.
				const address = new URL( url, window.location.href );
				address.searchParams.set( 'plume_shown', Date.now() );
				setPreview( { ticks, url: address.toString() } );
			} catch ( err ) {
				setPreview( null );
				setError( err.message );
			}
		} );
	}, [ card.change, ticks, isBusy, tries ] ); // eslint-disable-line react-hooks/exhaustive-deps

	useLayoutEffect( () => {
		const view = viewRef.current;
		const fit = () =>
			view.style.setProperty(
				'--plume-page-scale',
				Math.min( 1, view.clientWidth / LAPTOP ) || 1
			);
		fit();
		if ( ! window.ResizeObserver ) {
			return undefined;
		}
		const observer = new window.ResizeObserver( fit );
		observer.observe( view );
		return () => observer.disconnect();
	}, [] );

	const kind = useMemo(
		() => ( {
			label: __( 'Page preview', 'plume' ),
			isGood: ( doc ) => isGoodPage( doc, card.id ),
			prepare: preparePage,
			mark: ( doc, ids, frame ) => {
				// Before scrolls to the same parts, with no line round them.
				doc.documentElement.classList.toggle(
					'plume-page-before',
					'before' === which
				);
				return markElements( doc, ids, frame );
			},
		} ),
		[ card.id, which ]
	);
	const changed = useMemo(
		() =>
			card.preview.lines
				.filter( ( line, index ) => ! off.includes( index ) )
				.map( ( line ) => line.part ),
		[ ticks ] // eslint-disable-line react-hooks/exhaustive-deps
	);
	const src = 'new' === which ? preview?.url : state.before_url;
	const cannotDraw = Boolean( src ) && failed === src;
	const fail = useCallback( ( url ) => setFailed( url ), [] );
	// Nothing is published before the person has been shown it.
	const canPublish =
		! isBusy &&
		! isSaving &&
		! cannotDraw &&
		preview?.ticks === ticks &&
		drawn === preview.url &&
		off.length < card.preview.lines.length;

	async function act( action, data ) {
		setDialog( null );
		setRefusal( '' );
		setIsSaving( true );
		try {
			const answer = await page.call( action, data );
			// First: taking the pane away is what hands the focus to the message box.
			onDone();
			page.done( answer );
		} catch ( err ) {
			setRefusal( err.message );
			setIsSaving( false );
			setDrawn( '' );
			setTries( ( count ) => count + 1 );
		}
	}

	const needsElementor = cannotDraw || Boolean( error );

	return (
		<div className="plume-draft-pane">
			<div className="plume-draft-pane__actions">
				<Button
					className="plume-draft-pane__discard"
					variant="tertiary"
					icon={ isPhone ? <Trash2 size={ 20 } /> : undefined }
					label={ isPhone ? __( 'Discard', 'plume' ) : undefined }
					disabled={ isSaving }
					accessibleWhenDisabled
					onClick={ () => setDialog( 'discard' ) }
				>
					{ isPhone ? null : __( 'Discard', 'plume' ) }
				</Button>
				<div
					className="plume-page-pane__which"
					role="group"
					aria-label={ __( 'Which version to show', 'plume' ) }
				>
					{ [
						[ 'new', __( 'New', 'plume' ) ],
						[ 'before', __( 'Before', 'plume' ) ],
					].map( ( [ name, label ] ) => (
						<Button
							key={ name }
							isPressed={ which === name }
							onClick={ () => setWhich( name ) }
						>
							{ label }
						</Button>
					) ) }
				</div>
				{ ( ! isPhone || needsElementor ) && (
					<Button
						variant="secondary"
						href={ state.edit_url }
						onClick={ recordOpenedInElementor }
					>
						{ __( 'Edit in Elementor', 'plume' ) }
					</Button>
				) }
				{ state.may_save && ! needsElementor && (
					<Button
						variant="primary"
						isBusy={ isSaving }
						disabled={ ! canPublish }
						accessibleWhenDisabled
						onClick={ () =>
							act( 'publish', { change: card.change, off } )
						}
					>
						{ state.draft
							? __( 'Save draft', 'plume' )
							: __( 'Publish', 'plume' ) }
					</Button>
				) }
			</div>

			{ ( error || refusal ) && (
				<Notice status="error" isDismissible={ false }>
					{ error || refusal }
				</Notice>
			) }
			{ cannotDraw && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'The page cannot be shown beside the chat.',
						'plume'
					) }
				</Notice>
			) }

			<div
				ref={ viewRef }
				className={
					isPhone
						? 'plume-draft-pane__view'
						: 'plume-draft-pane__view is-laptop'
				}
			>
				{ src && ! cannotDraw && (
					<DraftFrame
						src={ src }
						title={ card.title }
						changed={ changed }
						// What was last seen of the change stays seen while Before is up.
						onDrawn={ ( url ) =>
							url !== state.before_url && setDrawn( url )
						}
						onFail={ fail }
						kind={ kind }
					/>
				) }
				{ ! src && ! error && (
					<div className="plume-draft-pane__loading">
						<Spinner />
					</div>
				) }
			</div>

			<DraftDialogs
				open={ dialog }
				onClose={ () => setDialog( null ) }
				onDiscard={ () => act( 'discard', { change: card.change } ) }
				discard={ {
					title: __( 'Discard these changes?', 'plume' ),
					keep: __( 'Keep them', 'plume' ),
				} }
			/>
		</div>
	);
}
