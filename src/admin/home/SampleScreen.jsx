import {
	useCallback,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Spinner } from '@wordpress/components';
import Screen from '../../shared/Screen';
import PlumeLogo from '../../shared/PlumeLogo';
import { offersConnectionChoice } from '../../shared/ConnectionChoice';
import { PROMPT_PARAM } from '../components/Chat/promptFromUrl';
import { STARTER_PARAM, WRITE_POST } from '../components/Chat/starterFromUrl';
import ConnectScreen from './ConnectScreen';

// The widths the sample is laid out at, and the card width below which it is
// shown as a phone sees it rather than shrunk until nothing can be read.
const DESKTOP_WIDTH = 1200;
const PHONE_WIDTH = 390;
const NARROW_CARD = 600;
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
 * The sample page, scaled to the card. The card scrolls; nothing in the page
 * can be clicked, takes focus or runs a script.
 *
 * @param {Object}   props
 * @param {string}   props.url    Address of the sample on the site's front end.
 * @param {Function} props.onFail Called when there is no good sample to show.
 * @return {ReactElement} The card.
 */
function SampleFrame( { url, onFail } ) {
	const boxRef = useRef( null );
	const frameRef = useRef( null );
	const [ boxWidth, setBoxWidth ] = useState( 0 );
	const [ loaded, setLoaded ] = useState( false );
	const [ height, setHeight ] = useState( MEASURE_HEIGHT );
	const width =
		boxWidth && boxWidth < NARROW_CARD ? PHONE_WIDTH : DESKTOP_WIDTH;
	const scale = boxWidth ? boxWidth / width : 1;

	useLayoutEffect( () => {
		const box = boxRef.current;
		const measure = () => setBoxWidth( box.clientWidth );
		measure();
		if ( ! window.ResizeObserver ) {
			return undefined;
		}
		const observer = new window.ResizeObserver( measure );
		observer.observe( box );
		return () => observer.disconnect();
	}, [] );

	useEffect( () => {
		if ( loaded ) {
			return undefined;
		}
		const timer = window.setTimeout( onFail, LOAD_TIMEOUT );
		return () => window.clearTimeout( timer );
	}, [ loaded, onFail ] );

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
			onFail();
			return;
		}
		setLoaded( true );
	};

	return (
		<div className="plume-sample__card">
			{ ! loaded && (
				<p className="plume-sample__loading" role="status">
					<Spinner />
					{ __( 'Drawing your sample page…', 'plume' ) }
				</p>
			) }
			<div
				ref={ boxRef }
				className="plume-sample__scroll"
				role="region"
				aria-label={ __( 'Sample page, scroll to see more', 'plume' ) }
				tabIndex={ 0 }
			>
				<div
					className="plume-sample__page"
					style={ { height: height * scale } }
				>
					{ boxWidth > 0 && (
						<iframe
							ref={ frameRef }
							title={ __( 'Sample page', 'plume' ) }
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
 * The first screen of a new site: a sample page in its own theme, before
 * anything is asked. Where no good sample can be shown, the connection card
 * takes its place. Sends and saves nothing.
 *
 * Reads `plumeData.sampleUrl` and `plumeData.connection`.
 *
 * @return {ReactElement} The screen.
 *
 * @example
 * <SampleScreen />
 */
export default function SampleScreen() {
	const { sampleUrl, connection = {} } = window.plumeData ?? {};
	const [ failed, setFailed ] = useState( false );
	// Stable, so that the load timeout is not restarted by a render.
	const fail = useCallback( () => setFailed( true ), [] );

	if ( failed ) {
		return <ConnectScreen />;
	}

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
			<div className="plume-home-column plume-sample">
				<div className="plume-home-intro">
					<h2 className="plume-home-heading plume-sample__heading">
						{ __(
							'Here is what Plume could make for your site',
							'plume'
						) }
					</h2>
					<p>
						{ __(
							'A sample home page, drawn in your own theme. Plume has sent nothing and saved nothing.',
							'plume'
						) }
					</p>
				</div>

				<SampleFrame url={ sampleUrl } onFail={ fail } />
				<p className="plume-home-muted">
					{ __(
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
