import {
	useCallback,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Spinner } from '@wordpress/components';
import Screen from '../../shared/Screen';
import PlumeLogo from '../../shared/PlumeLogo';
import { offersConnectionChoice } from '../../shared/ConnectionChoice';
import { PHONE_LAYOUT_QUERY, useMediaQuery } from '../utils/useMediaQuery';
import { looks } from '../components/Chat/PageCard';
import { PROMPT_PARAM } from '../components/Chat/promptFromUrl';
import { STARTER_PARAM, WRITE_POST } from '../components/Chat/starterFromUrl';
import ConnectScreen from './ConnectScreen';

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
 * Whether an element and everything around it can be seen. Some themes hide
 * content until a script reveals it, and no script runs in the sample.
 *
 * @param {Element} element Element inside the frame.
 * @return {boolean} False when it is hidden.
 */
function isShown( element ) {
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
 * @return {boolean} False to show the connection card instead.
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
 * The sample page in one look, scaled to its card. The card scrolls; nothing in
 * the page can be clicked, takes focus or runs a script.
 *
 * @param {Object}   props
 * @param {string}   props.look     Key of the look.
 * @param {string}   props.url      Address of the sample on the site's front end.
 * @param {string}   props.name     The look's name, empty where there is only one.
 * @param {boolean}  props.isPhone  Whether the window is the size of a phone's.
 * @param {Function} props.onLoaded Called with the look once it can be shown.
 * @param {Function} props.onFail   Called with the look when there is no good sample to show.
 * @return {ReactElement} The card.
 */
function SampleFrame( { look, url, name, isPhone, onLoaded, onFail } ) {
	const boxRef = useRef( null );
	const frameRef = useRef( null );
	const [ box, setBox ] = useState( { width: 0, height: 0 } );
	const [ loaded, setLoaded ] = useState( false );
	const [ height, setHeight ] = useState( MEASURE_HEIGHT );
	const width = isPhone ? PHONE_WIDTH : DESKTOP_WIDTH;
	const scale = box.width ? box.width / width : 1;
	// Only a card with more to see is a stop for the keyboard.
	const scrolls = loaded && height * scale > box.height + 1;

	useLayoutEffect( () => {
		const element = boxRef.current;
		const measure = () =>
			setBox( {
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
	}, [] );

	useEffect( () => {
		if ( loaded ) {
			return undefined;
		}
		const timer = window.setTimeout( () => onFail( look ), LOAD_TIMEOUT );
		return () => window.clearTimeout( timer );
	}, [ loaded, look, onFail ] );

	// Measured again when the layout width changes, as the page reflows.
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
	}, [ loaded, width ] );

	const onLoad = () => {
		let doc = null;
		try {
			doc = frameRef.current.contentDocument;
		} catch {
			// A frame the browser will not let us read is no sample.
		}
		if ( ! isGoodSample( doc, width ) ) {
			onFail( look );
			return;
		}
		setLoaded( true );
		onLoaded( look );
	};

	let title = __( 'Sample page', 'plume' );
	let label = scrolls
		? __( 'Sample page, scroll to see more', 'plume' )
		: title;
	if ( name ) {
		title = sprintf(
			/* translators: %s: name of a page look, such as Bold. */
			__( 'Sample page in the %s look', 'plume' ),
			name
		);
		label = scrolls
			? sprintf(
					/* translators: %s: name of a page look, such as Bold. */
					__(
						'Sample page in the %s look, scroll to see more',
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
						{ box.width > 0 && (
							<iframe
								ref={ frameRef }
								title={ title }
								src={ url }
								sandbox="allow-same-origin"
								tabIndex={ -1 }
								onLoad={ onLoad }
								style={ {
									width,
									height,
									transform: `scale(${ scale })`,
									visibility: loaded ? 'visible' : 'hidden',
								} }
							/>
						) }
					</div>
				</div>
			</div>
			{ name && <p className="plume-sample__name">{ name }</p> }
		</div>
	);
}

/**
 * Address of the connection card, keeping what the person asked to do next.
 * `connect` is what skips the sample.
 *
 * @param {Object} extra Arguments the chat screen reads once connected.
 * @return {string} Address.
 */
function connectUrl( extra ) {
	const url = new URL( 'admin.php', window.location.href );
	url.search = new URLSearchParams( {
		page: 'plume',
		connect: '1',
		...extra,
	} ).toString();
	return url.toString();
}

/**
 * What the next screen will ask.
 *
 * @param {Object} connection `plumeData.connection`.
 * @return {string} One sentence.
 */
export function nextStep( connection ) {
	if ( connection.paidPlan || connection.creditsRefused ) {
		return __( 'Next, you choose how Plume connects.', 'plume' );
	}
	return offersConnectionChoice( connection )
		? sprintf(
				/* translators: %d: number of free credits a month. */
				__(
					'Next, you choose how Plume connects: %d free credits a month, or your own Claude account.',
					'plume'
				),
				connection.freeCredits
			)
		: sprintf(
				/* translators: %d: number of free credits a month. */
				__(
					'Next, you connect Plume and get %d free credits a month.',
					'plume'
				),
				connection.freeCredits
			);
}

/**
 * The first screen of a new site where the sample is switched on: a sample page
 * in its own theme, in each page look, before anything is asked. A look that
 * cannot be shown well is left out, and where none can, the connection card
 * takes the screen's place. Sends and saves nothing.
 *
 * Reads `plumeData.samples` and `plumeData.connection`.
 *
 * @return {ReactElement} The screen.
 *
 * @example
 * <SampleScreen />
 */
export default function SampleScreen() {
	const { samples = [], connection = {} } = window.plumeData ?? {};
	const isPhone = useMediaQuery( PHONE_LAYOUT_QUERY );
	const [ failed, setFailed ] = useState( [] );
	const [ loaded, setLoaded ] = useState( [] );
	// Stable, so that a load timeout is not restarted by a render.
	const fail = useCallback(
		( look ) => setFailed( ( before ) => [ ...before, look ] ),
		[]
	);
	const done = useCallback(
		( look ) => setLoaded( ( before ) => [ ...before, look ] ),
		[]
	);
	const shown = samples.filter( ( { look } ) => ! failed.includes( look ) );

	if ( ! shown.length ) {
		return <ConnectScreen />;
	}

	const several = shown.length > 1;
	const names = looks();
	const drawing = shown.some( ( { look } ) => ! loaded.includes( look ) );

	return (
		<Screen
			className="plume-home-screen"
			header={
				<header className="plume-home-header">
					<PlumeLogo />
					{ /* Product name, deliberately not translated. */ }
					<h1 className="plume-home-header__title">Plume</h1>
				</header>
			}
		>
			<div
				className={ `plume-home-column plume-sample${
					several ? ' plume-sample--several' : ''
				}` }
			>
				<div className="plume-home-intro">
					<h2 className="plume-home-heading plume-sample__heading">
						{ __(
							'Here is what Plume could make for your site',
							'plume'
						) }
					</h2>
					<p>
						{ several
							? __(
									'The same sample home page in different looks, drawn in your own theme. Plume has sent nothing and saved nothing.',
									'plume'
								)
							: __(
									'A sample home page, drawn in your own theme. Plume has sent nothing and saved nothing.',
									'plume'
								) }
					</p>
				</div>

				<p className="screen-reader-text" role="status">
					{ drawing
						? _n(
								'Drawing your sample page…',
								'Drawing your sample pages…',
								shown.length,
								'plume'
							)
						: '' }
				</p>
				<div className="plume-sample__cards">
					{ shown.map( ( { look, url } ) => (
						<SampleFrame
							key={ look }
							look={ look }
							url={ url }
							name={
								several
									? names.find(
											( { value } ) => value === look
										)?.label
									: ''
							}
							isPhone={ isPhone }
							onLoaded={ done }
							onFail={ fail }
						/>
					) ) }
				</div>
				<p className="plume-home-muted">
					{ several
						? __(
								'The words and photo are examples. You can choose the look when Plume makes your page, and use pictures you have added to your media library.',
								'plume'
							)
						: __(
								'The words and photo are examples. Your own pages can use pictures you have added to your media library.',
								'plume'
							) }
				</p>

				<div className="plume-sample__actions">
					<Button
						variant="primary"
						href={ connectUrl( {
							[ PROMPT_PARAM ]: __(
								'Make a home page for my business.',
								'plume'
							),
						} ) }
					>
						{ __( 'Make one about my business', 'plume' ) }
					</Button>
					<Button
						variant="link"
						href={ connectUrl( {
							[ STARTER_PARAM ]: WRITE_POST,
						} ) }
					>
						{ __( 'I want to write a post first', 'plume' ) }
					</Button>
				</div>
				<p className="plume-home-muted">{ nextStep( connection ) }</p>
			</div>
		</Screen>
	);
}
