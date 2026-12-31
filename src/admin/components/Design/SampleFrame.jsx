import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Spinner } from '@wordpress/components';
import './sample-frame.css';

// The widths the sample is laid out at. In a phone sized window it is shown as
// a phone sees it, rather than shrunk until nothing can be read.
const DESKTOP_WIDTH = 1200;
const PHONE_WIDTH = 390;
// A page whose sections are as tall as their window grows with the frame.
const MAX_HEIGHT = 4000;
// Short enough that a longer page reports its own height.
const MEASURE_HEIGHT = 600;
const LOAD_TIMEOUT = 20000;
// The sample's first heading, inside the wrappers that themes put around content.
const CONTENT_HEADING = [
	'.wp-block-post-content',
	'.entry-content',
	'.page-content',
]
	.map( ( wrapper ) => `${ wrapper } .wp-block-heading` )
	.join();

/**
 * The sample's address for a frame laid out at a given width. A phone or tablet
 * would otherwise be sent some themes' small screen header inside a wide page.
 *
 * @param {string} url   Address of the sample on the site's front end.
 * @param {number} width Width the sample is laid out at.
 * @return {string} The address to load.
 */
function sampleSrc( url, width ) {
	return DESKTOP_WIDTH === width ? `${ url }&plume_wide=1` : url;
}

/**
 * Whether an element and everything around it can be seen. Some themes hide
 * content until a script reveals it, and no script runs in the sample.
 *
 * @param {Element} element Element inside the frame.
 * @return {boolean} False when it is hidden.
 */
export function isShown( element ) {
	const view = element.ownerDocument.defaultView;
	for ( let node = element; node; node = node.parentElement ) {
		const style = view.getComputedStyle( node );
		if (
			'none' === style.display ||
			'hidden' === style.visibility ||
			'0' === style.opacity
		) {
			return false;
		}
	}
	return true;
}

/**
 * Whether the frame holds a sample worth showing: the sample page itself, no
 * wider than its window, with a heading that can be seen.
 *
 * @param {?Document} doc   The frame's document, null when it cannot be read.
 * @param {number}    width Width the sample was laid out at.
 * @return {boolean} False to leave the sample out.
 */
export function isGoodSample( doc, width ) {
	if ( ! doc?.querySelector( 'meta[name="plume-sample"]' ) ) {
		return false;
	}
	// The page's own heading first, as a theme's header can hold headings too.
	const heading =
		doc.querySelector( CONTENT_HEADING ) ??
		doc.querySelector( '.wp-block-heading' );
	return (
		doc.documentElement.scrollWidth <= width + 1 &&
		Boolean( heading ) &&
		isShown( heading )
	);
}

/**
 * The frame's document, where the browser lets it be read.
 *
 * @param {HTMLIFrameElement} frame The frame.
 * @return {?Document} Null when it cannot be read.
 */
export function documentOf( frame ) {
	try {
		return frame.contentDocument;
	} catch {
		return null;
	}
}

/**
 * The size of an element, kept up to date.
 *
 * @param {Object} ref Ref to the element.
 * @return {{width: number, height: number}} Zero until measured.
 */
function useSize( ref ) {
	const [ size, setSize ] = useState( { width: 0, height: 0 } );
	useLayoutEffect( () => {
		const element = ref.current;
		const measure = () =>
			setSize( {
				width: element.clientWidth,
				height: element.clientHeight,
			} );
		measure();
		if ( ! window.ResizeObserver ) {
			return undefined;
		}
		const observer = new window.ResizeObserver( measure );
		observer.observe( element );
		return () => observer.disconnect();
	}, [ ref ] );
	return size;
}

/**
 * Gives up on a sample that does not load. The time only runs once the frame has
 * been on screen, so one waiting off to the side is not given up on.
 *
 * @param {Object}   ref    Ref to the frame's box.
 * @param {boolean}  loaded Whether the sample has arrived.
 * @param {string}   look   Passed to `onFail`.
 * @param {Function} onFail Called when the time is up. Keep it stable.
 */
function useLoadTimeout( ref, loaded, look, onFail ) {
	const [ seen, setSeen ] = useState( () => ! window.IntersectionObserver );

	useEffect( () => {
		if ( seen ) {
			return undefined;
		}
		const observer = new window.IntersectionObserver( ( entries ) => {
			if ( entries.some( ( entry ) => entry.isIntersecting ) ) {
				setSeen( true );
			}
		} );
		observer.observe( ref.current );
		return () => observer.disconnect();
	}, [ ref, seen ] );

	useEffect( () => {
		if ( loaded || ! seen ) {
			return undefined;
		}
		const timer = window.setTimeout( () => onFail( look ), LOAD_TIMEOUT );
		return () => window.clearTimeout( timer );
	}, [ loaded, seen, look, onFail ] );
}

/**
 * The top of the sample page in one design, as a small picture. Decoration: the
 * name beside it says which design it is.
 *
 * @example
 * <SampleThumbnail look="clear" url={ url } onFail={ hide } />
 *
 * @param {Object}   props
 * @param {string}   props.look   Design ID.
 * @param {string}   props.url    Address of the sample on the site's front end.
 * @param {Function} props.onFail Called with the design when there is no good sample to show.
 * @return {ReactElement} The picture.
 */
export function SampleThumbnail( { look, url, onFail } ) {
	const boxRef = useRef( null );
	const box = useSize( boxRef );
	const [ loaded, setLoaded ] = useState( false );
	const scale = box.width / DESKTOP_WIDTH;
	useLoadTimeout( boxRef, loaded, look, onFail );

	return (
		<span ref={ boxRef } className="plume-sample-thumb" aria-hidden="true">
			{ box.width > 0 && (
				<iframe
					title={ __( 'Sample page', 'plume' ) }
					src={ sampleSrc( url, DESKTOP_WIDTH ) }
					loading="lazy"
					// Never add allow-scripts: together the two undo the sandbox.
					sandbox="allow-same-origin"
					tabIndex={ -1 }
					onLoad={ ( { currentTarget } ) => {
						if (
							isGoodSample(
								documentOf( currentTarget ),
								DESKTOP_WIDTH
							)
						) {
							setLoaded( true );
						} else {
							onFail( look );
						}
					} }
					style={ {
						width: DESKTOP_WIDTH,
						height: box.height / scale,
						transform: `scale(${ scale })`,
						visibility: loaded ? 'visible' : 'hidden',
					} }
				/>
			) }
		</span>
	);
}

/**
 * The sample page in one design, scaled to its card. The card scrolls; nothing
 * in the page can be clicked, takes focus or runs a script.
 *
 * @example
 * <SampleFrame look="clear" url={ url } name="Clear" isPhone={ false } onLoaded={ done } onFail={ fail } />
 *
 * @param {Object}   props
 * @param {string}   props.look       Design ID.
 * @param {string}   props.url        Address of the sample on the site's front end.
 * @param {string}   props.name       The design's name, empty where there is only one.
 * @param {boolean}  [props.showName] Whether the name is written under the card.
 * @param {boolean}  props.isPhone    Whether the window is the size of a phone's.
 * @param {Function} props.onLoaded   Called with the design once it can be shown.
 * @param {Function} props.onFail     Called with the design when there is no good sample to show.
 * @return {ReactElement} The card.
 */
export default function SampleFrame( {
	look,
	url,
	name,
	showName = true,
	isPhone,
	onLoaded = () => {},
	onFail,
} ) {
	const boxRef = useRef( null );
	const frameRef = useRef( null );
	const box = useSize( boxRef );
	const [ loaded, setLoaded ] = useState( false );
	const [ height, setHeight ] = useState( MEASURE_HEIGHT );
	const width = isPhone ? PHONE_WIDTH : DESKTOP_WIDTH;
	const scale = box.width ? box.width / width : 1;
	const src = sampleSrc( url, width );
	// The page last shown stays until the next one has loaded. Each has a frame
	// of its own, which adds nothing to the browser's history.
	const [ shown, setShown ] = useState( '' );
	const frames = shown && shown !== src ? [ shown, src ] : [ src ];
	// Only a card with more to see is a stop for the keyboard.
	const scrolls = loaded && height * scale > box.height + 1;
	useLoadTimeout( boxRef, loaded, look, onFail );

	// Measured again for each new page, and when the layout width changes, as
	// the page reflows.
	useLayoutEffect( () => {
		const frame = frameRef.current;
		const page = frame?.contentDocument?.documentElement;
		if ( ! loaded || ! page ) {
			return;
		}
		frame.style.height = `${ MEASURE_HEIGHT }px`;
		const full = Math.min(
			Math.max( page.scrollHeight, MEASURE_HEIGHT ),
			MAX_HEIGHT
		);
		frame.style.height = `${ full }px`;
		setHeight( full );
	}, [ loaded, shown, width ] );

	const onLoad = ( { currentTarget } ) => {
		if ( currentTarget.getAttribute( 'src' ) !== src ) {
			return;
		}
		if ( ! isGoodSample( documentOf( currentTarget ), width ) ) {
			onFail( look );
			return;
		}
		frameRef.current = currentTarget;
		setShown( src );
		setLoaded( true );
		onLoaded( look );
	};

	let title = __( 'Sample page', 'plume' );
	let label = scrolls
		? __( 'Sample page, scroll to see more', 'plume' )
		: title;
	if ( name ) {
		title = sprintf(
			/* translators: %s: name of a page design, such as Mosaic. */
			__( 'Sample page in the %s design', 'plume' ),
			name
		);
		label = scrolls
			? sprintf(
					/* translators: %s: name of a page design, such as Mosaic. */
					__(
						'Sample page in the %s design, scroll to see more',
						'plume'
					),
					name
				)
			: title;
	}

	return (
		<div className="plume-sample__card">
			<div className="plume-sample__view">
				{ ! loaded && (
					<div className="plume-sample__loading" aria-hidden="true">
						<Spinner />
					</div>
				) }
				<div
					ref={ boxRef }
					className="plume-sample__scroll"
					role="region"
					aria-label={ label }
					tabIndex={ scrolls ? 0 : undefined }
					// A card that is partly off the side of the row is brought in whole.
					onFocus={ ( { currentTarget } ) =>
						currentTarget.scrollIntoView?.( {
							block: 'nearest',
							inline: 'nearest',
						} )
					}
				>
					<div
						className="plume-sample__page"
						style={ { height: height * scale } }
					>
						{ box.width > 0 &&
							frames.map( ( address ) => {
								const current =
									loaded && address === frames[ 0 ];
								return (
									<iframe
										key={ address }
										title={ title }
										src={ address }
										// Never add allow-scripts: together the two undo the sandbox.
										sandbox="allow-same-origin"
										tabIndex={ -1 }
										onLoad={ onLoad }
										aria-hidden={
											current ? undefined : true
										}
										style={ {
											width,
											height,
											transform: `scale(${ scale })`,
											visibility: current
												? 'visible'
												: 'hidden',
										} }
									/>
								);
							} ) }
					</div>
				</div>
			</div>
			{ name && showName && (
				<p className="plume-sample__name">{ name }</p>
			) }
		</div>
	);
}
