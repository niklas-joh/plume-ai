import { useContext, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { getErrorMessage } from '../../../shared/errors';
import scrollToEnd from '../../../shared/scrollToEnd';
import DesignButton from '../Design/DesignButton';
import DesignerModal from '../Design/DesignerModal';
import { designs } from '../Design/designs';
import PageDesignContext from '../Design/PageDesignContext';
import ProHint from '../../../shared/ProHint';
import { useChatHost } from './ChatHost';
import { editorLink } from './chatAddress';
import './page-card.css';

// The width the preview is laid out at before it is scaled to the card.
const PREVIEW_WIDTH = 1200;
const PREVIEW_HEIGHT = 280;

/**
 * The top of the page as it will look, scaled down. It scrolls, but nothing in
 * it runs or opens.
 *
 * @param {Object}  props
 * @param {string}  props.html   A whole HTML document from the server.
 * @param {boolean} [props.fill] Whether it takes the height of its place, not the card's.
 * @return {ReactElement}
 */
function Preview( { html, fill = false } ) {
	const boxRef = useRef( null );
	const [ { scale, height }, setSize ] = useState( {
		scale: 0.25,
		height: PREVIEW_HEIGHT,
	} );

	useEffect( () => {
		const box = boxRef.current;
		const measure = () => {
			if ( box.clientWidth ) {
				setSize( {
					scale: box.clientWidth / PREVIEW_WIDTH,
					height: ( fill && box.clientHeight ) || PREVIEW_HEIGHT,
				} );
			}
		};
		measure();
		if ( ! window.ResizeObserver ) {
			return undefined;
		}
		const observer = new window.ResizeObserver( measure );
		observer.observe( box );
		return () => observer.disconnect();
	}, [ fill ] );

	return (
		<div
			ref={ boxRef }
			className="plume-page-card__preview"
			style={ fill ? undefined : { height } }
		>
			{ /* Same origin so the theme's own fonts load. Never add
			     allow-scripts: together the two undo the sandbox. */ }
			<iframe
				title={ __( 'Preview of the page', 'plume' ) }
				sandbox="allow-same-origin"
				srcDoc={ html }
				style={ {
					width: PREVIEW_WIDTH,
					height: height / scale,
					transform: `scale(${ scale })`,
				} }
			/>
		</div>
	);
}

/**
 * What a card says for a page that cannot be opened.
 *
 * @param {Object}  info               What the server said.
 * @param {string}  info.state         binned, deleted, expired or unavailable.
 * @param {string}  [info.message]     The server's reason, for unavailable.
 * @param {boolean} [info.usesCredits] Whether asking again would use credits.
 * @return {string} One sentence or two.
 */
function closedNote( { state, message, usesCredits } ) {
	if ( 'binned' === state ) {
		return __(
			'This page is in the bin. Restore it under Pages to carry on with it.',
			'plume'
		);
	}
	if ( 'deleted' === state ) {
		return __( 'This page has been deleted.', 'plume' );
	}
	if ( 'expired' === state ) {
		return usesCredits
			? __(
					'This page is no longer kept. You can ask for it again in chat, and making it again uses credits.',
					'plume'
				)
			: __(
					'This page is no longer kept. You can ask for it again in chat.',
					'plume'
				);
	}
	return message ?? '';
}

/**
 * The card for a page chat has written: a preview, the design button, and one
 * button that saves it as a draft and opens it in the WordPress editor. Nothing
 * is made until that button is pressed. A page already made can be given another
 * design for as long as nobody has changed it.
 *
 * @example
 * <PageCard card={ message.page_card } />
 *
 * @param {Object} props
 * @param {Object} props.card            The reply's `page_card`.
 * @param {string} props.card.id         Kept page ID.
 * @param {string} props.card.title      Page title.
 * @param {number} props.card.sections   How many sections it has.
 * @param {string} [props.card.state]    Known once the page was made.
 * @param {string} [props.card.edit_url] Editor address of a made page.
 * @param {boolean} [props.inEditor]     Shown beside the block editor, where
 *                                       redrawing a made page would be undone
 *                                       by the next save.
 * @param {Function} [props.onCost]      Counts what designing the page used.
 * @return {ReactElement}
 */
export default function PageCard( { card, inEditor = false, onCost } ) {
	const { screen, isOpenPost } = useChatHost();
	const [ info, setInfo ] = useState( card.state ? card : null );
	const [ error, setError ] = useState( '' );
	const [ hintUrl, setHintUrl ] = useState( '' );
	const [ isOpening, setIsOpening ] = useState( false );
	// The design picked, as `{ look, name, swatch }`, before the server has
	// answered.
	const [ picked, setPicked ] = useState( null );
	const [ isRedrawing, setIsRedrawing ] = useState( false );
	const [ isChoosing, setIsChoosing ] = useState( false );
	const [ isDesigning, setIsDesigning ] = useState( false );
	const designUsed = useContext( PageDesignContext );
	const asked = useRef( 0 );
	const cardRef = useRef( null );
	const path = `/plume/v1/pages/${ card.id }`;

	function fail( e ) {
		if ( 'plume_page_gone' === e?.code ) {
			setInfo( {
				state: 'expired',
				usesCredits: Boolean( e.data?.uses_credits ),
			} );
			return;
		}
		setError(
			getErrorMessage(
				e,
				__( 'Something went wrong. Please try again.', 'plume' )
			)
		);
	}

	useEffect( () => {
		if ( ! card.state ) {
			apiFetch( { path } )
				.then( ( answer ) => {
					setInfo( answer );
					setHintUrl( answer?.pro_hint ?? '' );
				} )
				.catch( fail );
		} else if ( 'made' === card.state && ! inEditor ) {
			// Only asks whether its design can still be changed. The link to
			// the page stays as it is whatever the answer.
			apiFetch( { path } )
				.then( ( made ) => {
					setHintUrl( made?.pro_hint ?? '' );
					if ( made?.can_change ) {
						setInfo( made );
					}
				} )
				.catch( () => {} );
		}
		// Asked once for each card.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ card.id ] );

	// The preview arrives after the chat has scrolled to the reply, which
	// would leave the button below the fold.
	const hasPreview = Boolean( info?.preview );
	useEffect( () => {
		const list = cardRef.current?.closest( '.plume-messages' );
		if (
			hasPreview &&
			list &&
			list.scrollHeight - list.scrollTop - list.clientHeight <
				PREVIEW_HEIGHT * 2
		) {
			scrollToEnd( list );
		}
	}, [ hasPreview ] );

	async function open() {
		setIsOpening( true );
		setError( '' );
		try {
			const made = await apiFetch( {
				path,
				method: 'POST',
				...( look && { data: { look } } ),
			} );
			setInfo( made );
			if ( made.edit_url ) {
				window.location.assign( editorLink( made.edit_url ) );
			}
		} catch ( e ) {
			fail( e );
		} finally {
			setIsOpening( false );
		}
	}

	async function chooseLook( design ) {
		const next = design.look;
		const request = ++asked.current;
		const saves = 'made' === info.state;
		setPicked( design );
		setIsRedrawing( saves );
		setError( '' );
		try {
			const answer = await apiFetch(
				saves
					? {
							path: `${ path }/look`,
							method: 'POST',
							data: { look: next },
						}
					: { path: `${ path }?look=${ next }` }
			);
			// A slower answer never replaces a newer choice.
			if ( request === asked.current ) {
				setInfo( answer );
				setPicked( null );
			}
		} catch ( e ) {
			if ( request === asked.current ) {
				setPicked( null );
				if ( saves && 'plume_page_gone' === e?.code ) {
					// The page is still there, only the list it was drawn from has gone.
					setInfo( ( made ) => ( { ...made, can_change: false } ) );
					setError(
						__(
							'The design of this page can no longer be changed.',
							'plume'
						)
					);
				} else {
					fail( e );
				}
			}
		} finally {
			if ( request === asked.current ) {
				setIsRedrawing( false );
			}
		}
	}

	async function designForMe( style, keep, feel ) {
		++asked.current;
		setPicked( null );
		setIsDesigning( true );
		setError( '' );
		try {
			const answer = await apiFetch( {
				path: `${ path }/design`,
				method: 'POST',
				data: {
					style,
					feel,
					keep_colours: keep.colours,
					keep_fonts: keep.fonts,
					keep_header: keep.header,
				},
			} );
			setInfo( answer );
			onCost?.( answer );
		} catch ( e ) {
			// A host that stops waiting sends its own page. The design is still
			// being made, and is there on the next look.
			if ( 'invalid_json' === e?.code || 'fetch_error' === e?.code ) {
				setError(
					__(
						'This is taking longer than your host waits. Reload in a few minutes to see the design.',
						'plume'
					)
				);
			} else {
				fail( e );
				// A design that failed after the AI answered still used credits.
				const used = e?.data?.credits;
				if ( used > 0 ) {
					onCost?.( e.data );
					setError( ( message ) =>
						sprintf(
							/* translators: 1: what went wrong. 2: number of credits. */
							_n(
								'%1$s It used %2$d credit.',
								'%1$s It used %2$d credits.',
								used,
								'plume'
							),
							message,
							used
						)
					);
				}
			}
		} finally {
			setIsDesigning( false );
		}
	}

	const state = info?.state;
	// The page already open is not offered to be opened.
	const isHere =
		'made' === state &&
		!! info.edit_url &&
		isOpenPost(
			new URL( info.edit_url, window.location.href ).searchParams.get(
				'post'
			)
		);
	const shownDesign = picked ?? info;
	const look = shownDesign?.look;
	// The editor holds its own copy of the page, so a redraw is not offered beside it.
	const canRedraw = ! inEditor && info?.can_change === true;
	const canChoose = info?.look && ( 'ready' === state || canRedraw );

	const designButton = canChoose && (
		<DesignButton
			name={ shownDesign.name }
			swatch={ shownDesign.swatch }
			disabled={ isRedrawing || isOpening || isDesigning }
			onClick={ () => setIsChoosing( true ) }
		/>
	);

	return (
		<>
			<div className="plume-page-card" ref={ cardRef }>
				{ info?.preview && ( 'ready' === state || canRedraw ) && (
					<Preview html={ info.preview } />
				) }
				<div className="plume-page-card__body">
					<p className="plume-page-card__title">{ card.title }</p>
					{ card.from && (
						<p className="plume-page-card__note">
							{ sprintf(
								/* translators: %s: title of the page it was written from. */
								__(
									'A new version of “%s”. The original stays as it is.',
									'plume'
								),
								card.from
							) }
						</p>
					) }
					{ card.from_site && (
						<p className="plume-page-card__note">
							{ sprintf(
								/* translators: %s: a website's host, such as example.com. */
								__( 'Words from %s', 'plume' ),
								card.from_site
							) }
						</p>
					) }
					<p className="plume-page-card__note">
						{ sprintf(
							/* translators: %d: number of sections on the page. */
							_n(
								'%d section',
								'%d sections',
								card.sections,
								'plume'
							),
							card.sections
						) }
					</p>
					{ ! info && ! error && (
						<p className="plume-page-card__note">
							{ __( 'Loading the page…', 'plume' ) }
						</p>
					) }
					{ canChoose && 'made' === state && (
						<p className="plume-page-card__note" aria-live="polite">
							{ isRedrawing
								? __( 'Saving the new design…', 'plume' )
								: __(
										'Choosing a design changes the saved draft.',
										'plume'
									) }
						</p>
					) }
					{ 'ready' === state && (
						<p className="plume-page-card__note">
							{ __(
								'Saved as a draft when you open it. Kept here for 7 days.',
								'plume'
							) }
						</p>
					) }
					{ isDesigning && (
						<p className="plume-page-card__note" role="status">
							{ __(
								'Designing your page. This takes a minute or two.',
								'plume'
							) }
						</p>
					) }
					{ ( 'ready' === state ||
						( 'made' === state && info.edit_url && ! isHere ) ) && (
						<div className="plume-page-card__actions">
							{ 'ready' === state ? (
								<Button
									__next40pxDefaultSize
									variant="primary"
									isBusy={ isOpening }
									disabled={ isOpening || isDesigning }
									onClick={ open }
								>
									{ __( 'Open the page', 'plume' ) }
								</Button>
							) : (
								<Button
									__next40pxDefaultSize
									variant="primary"
									href={ editorLink( info.edit_url ) }
								>
									{ __( 'Open the page', 'plume' ) }
								</Button>
							) }
							{ designButton }
						</div>
					) }
					{ info && 'ready' !== state && 'made' !== state && (
						<p className="plume-page-card__note">
							{ closedNote( info ) }
						</p>
					) }
					{ info?.notice && (
						<p className="plume-page-card__note" role="status">
							{ info.notice }
						</p>
					) }
					{ error && (
						<p className="plume-page-card__error" role="alert">
							{ error }
						</p>
					) }
				</div>
				{ isChoosing && (
					<DesignerModal
						selected={ look }
						pageId={ card.id }
						changesDraft={ 'made' === state }
						ownDesign={ info.own_design }
						designForMe={ info.design_for_me }
						ownPreview={
							'ai' === info.look && info.preview ? (
								<Preview html={ info.preview } fill />
							) : null
						}
						onDesign={ designForMe }
						onUsed={ ( next, label ) => {
							// The page's own design is this card's alone, so
							// the message box does not take it up.
							if ( 'ai' !== next ) {
								designUsed( next, label );
							}
							// One of Plume's own designs, kept, needs nothing. A
							// saved one may have changed since the card was drawn.
							const builtIn = designs().some(
								( { value } ) => value === next
							);
							if (
								next !== look ||
								! builtIn ||
								'ready' === info.state
							) {
								chooseLook( { look: next, ...label } );
							}
						} }
						onChanged={ ( own, label ) => {
							designUsed( own, label );
							// A preview follows a saved design's changes; a saved
							// draft changes only when a design is chosen.
							if ( 'ready' === info.state ) {
								chooseLook( { ...shownDesign } );
							}
						} }
						onClose={ () => setIsChoosing( false ) }
					/>
				) }
			</div>
			{ hintUrl && ! inEditor && (
				<ProHint
					url={ hintUrl }
					text={
						// Plume Pro cannot write pages in a design of one page's own.
						'ai' === info?.look
							? __(
									'Making more pages? Plume Pro can write your main pages together.',
									'plume'
								)
							: __(
									'Making more pages? Plume Pro can write your main pages together, in this design.',
									'plume'
								)
					}
					placement="chat_pages"
					closePath="/plume/v1/pages/hint"
					screen={ screen }
				/>
			) }
		</>
	);
}
