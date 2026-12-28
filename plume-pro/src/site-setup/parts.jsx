import {
	useCallback,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import { isGoodSample } from '../../../src/admin/components/Design/SampleFrame';
import {
	DESKTOP,
	PHONE,
	documentOf,
	frameSrc,
	useWidth,
	withoutAdminBar,
} from '../shared/frame';
import SiteFrame from './SiteFrame';

/**
 * @param {Object[]} costs One `{ low, high }` or more.
 * @return {Object} The `{ low, high }` that holds them all.
 */
export const costRange = ( costs ) => ( {
	low: Math.min( ...costs.map( ( cost ) => cost.low ) ),
	high: Math.max( ...costs.map( ( cost ) => cost.high ) ),
} );

/**
 * What a button that spends is likely to cost.
 *
 * @param {Object}  props
 * @param {Object}  props.state    The set-up.
 * @param {?Object} props.estimate `{ low, high }`.
 * @param {boolean} [props.each]   Said of one page, under several buttons that write one.
 * @return {ReactElement} The line.
 */
export function Cost( { state, estimate, each } ) {
	if ( ! state.uses_credits ) {
		return (
			<p className="plume-setup__cost">
				{ __(
					'Uses your own AI account, no Plume credits',
					'plume-pro'
				) }
			</p>
		);
	}
	if ( ! estimate ) {
		return null;
	}
	const { low, high } = estimate;
	if ( each ) {
		return (
			<p className="plume-setup__cost">
				{ sprintf(
					/* translators: 1: fewest credits, 2: most credits. */
					__( 'About %1$d to %2$d credits a page.', 'plume-pro' ),
					low,
					high
				) }
			</p>
		);
	}
	const parts = [
		low === high
			? sprintf(
					/* translators: %d: number of credits. */
					_n(
						'About %d credit.',
						'About %d credits.',
						low,
						'plume-pro'
					),
					low
				)
			: sprintf(
					/* translators: 1: fewest credits, 2: most credits. */
					__( 'About %1$d to %2$d credits.', 'plume-pro' ),
					low,
					high
				),
	];
	if ( null !== state.credits_left ) {
		parts.push(
			sprintf(
				/* translators: %d: number of credits. */
				__( 'You have %d left this month.', 'plume-pro' ),
				state.credits_left
			)
		);
		if ( state.credits_left < high ) {
			parts.push(
				__( 'This may not be enough for all your pages.', 'plume-pro' )
			);
		}
	}
	return <p className="plume-setup__cost">{ parts.join( ' ' ) }</p>;
}

/**
 * What has been spent so far.
 *
 * @param {Object} props
 * @param {Object} props.state The set-up.
 * @return {?ReactElement} The line, where credits are used.
 */
export function Spent( { state } ) {
	if ( ! state.uses_credits || ! state.spent ) {
		return null;
	}
	const sentence = state.spent_at_least
		? /* translators: %d: number of credits. */
			__( 'At least %d credits used so far.', 'plume-pro' )
		: /* translators: %d: number of credits. */
			__( '%d credits used so far.', 'plume-pro' );
	return (
		<p className="plume-setup__cost">
			{ sprintf( sentence, state.spent ) }
		</p>
	);
}

// How long a busy button stands before something is said about it.
const SLOW_MS = 20000;

/**
 * A word for somebody watching a button that stays busy, as after a request the
 * server never finished.
 *
 * @example
 * <Slow busy={ running } />
 *
 * @param {Object}  props
 * @param {boolean} [props.busy] Whether the button is busy.
 * @return {?ReactElement} The line, after a while.
 */
export function Slow( { busy } ) {
	const [ slow, setSlow ] = useState( false );
	useEffect( () => {
		if ( ! busy ) {
			return undefined;
		}
		const timer = window.setTimeout( () => setSlow( true ), SLOW_MS );
		return () => {
			window.clearTimeout( timer );
			setSlow( false );
		};
	}, [ busy ] );
	return slow && busy ? (
		<p role="status">
			{ __(
				'If this stays, you can carry on from here in a few minutes.',
				'plume-pro'
			) }
		</p>
	) : null;
}

/**
 * An address as the browser reads it, or null for one it cannot, such as a
 * half typed one somebody left on a page.
 *
 * @param {string} url Address, whole or from the site's root.
 * @return {?URL} It.
 */
export function address( url ) {
	try {
		return new URL( url, window.location.href );
	} catch {
		return null;
	}
}

/**
 * Why something did not go through.
 *
 * @param {Object}  props
 * @param {?Object} props.refusal `{ code, message, url }`.
 * @param {string}  [props.error] A request's own message.
 * @return {?ReactElement} The notice.
 */
export function Why( { refusal, error } ) {
	const message = error || refusal?.message;
	if ( ! message ) {
		return null;
	}
	const url = ! error && refusal?.url;
	return (
		<Notice status="warning" isDismissible={ false }>
			{ message }
			{ url && (
				<>
					{ ' ' }
					<a href={ url }>{ __( 'Put it right', 'plume-pro' ) }</a>
				</>
			) }
		</Notice>
	);
}

// The width a page is laid out at first, as the person sees it on this device.
const deviceWidth = () =>
	window.matchMedia?.( '(max-width: 860px)' ).matches ? PHONE : DESKTOP;

/**
 * Computer or phone.
 *
 * @param {Object}   props
 * @param {number}   props.width    Chosen width.
 * @param {Function} props.onChange Called with a width.
 * @return {ReactElement} Two buttons.
 */
export function Device( { width, onChange } ) {
	return (
		<span className="plume-setup-bar__end">
			<Button
				isPressed={ DESKTOP === width }
				onClick={ () => onChange( DESKTOP ) }
			>
				{ __( 'Computer', 'plume-pro' ) }
			</Button>
			<Button
				isPressed={ PHONE === width }
				onClick={ () => onChange( PHONE ) }
			>
				{ __( 'Phone', 'plume-pro' ) }
			</Button>
		</span>
	);
}

/**
 * The right hand side: a bar over what the site looks like.
 *
 * @param {Object}  props
 * @param {Element} [props.bar]       Buttons above, none without them.
 * @param {string}  props.label       Names the scrolling area.
 * @param {string}  [props.className] Of the area.
 * @param {Element} props.children    What is shown.
 * @return {ReactElement} The side.
 */
export function Stage( { bar, label, className = '', children } ) {
	return (
		<section className="plume-setup__stage">
			{ bar && <div className="plume-setup-bar">{ bar }</div> }
			{ /* A scrolling area has to take focus to be scrolled by keyboard. */ }
			<div
				className={ `plume-setup__view ${ className }` }
				role="region"
				aria-label={ label }
				tabIndex={ 0 }
			>
				{ children }
			</div>
		</section>
	);
}

/**
 * What is said of a page whose writing failed.
 *
 * @param {string} title Page title.
 * @return {string} The words.
 */
export function notWritten( title ) {
	return sprintf(
		/* translators: %s: page title. */
		__( '%s could not be written. Try again.', 'plume-pro' ),
		title
	);
}

/**
 * The button to a page in WordPress's editor.
 *
 * @example
 * <OpenPage page={ page } />
 *
 * @param {Object}  props
 * @param {?Object} props.page `{ title, edit_url }`.
 * @return {?ReactElement} Nothing for a page the person cannot edit.
 */
export function OpenPage( { page } ) {
	if ( ! page?.edit_url ) {
		return null;
	}
	return (
		<Button
			variant="link"
			href={ page.edit_url }
			target="_blank"
			aria-label={ sprintf(
				/* translators: %s: page title. */
				__( 'Open page: %s', 'plume-pro' ),
				page.title
			) }
		>
			{ __( 'Open page', 'plume-pro' ) }
		</Button>
	);
}

/**
 * One line of a list: its words, and what can be done about it.
 *
 * @example
 * <Row title={ page.title } note={ __( 'Already live', 'plume-pro' ) } />
 *
 * @param {Object}  props
 * @param {string}  [props.title]    Said in bold.
 * @param {string}  [props.note]     Said under it.
 * @param {Element} [props.children] Beside the words.
 * @return {ReactElement} The line.
 */
export function Row( { title, note, children } ) {
	return (
		<li>
			<span className="plume-setup-rows__text">
				{ title && <b>{ title }</b> }
				{ note && <small>{ note }</small> }
			</span>
			{ children }
		</li>
	);
}

/**
 * The details pages still miss, each with the pages that miss it.
 *
 * @param {Array} pages Pages, each with its `to_check`.
 * @return {Map} Label to a set of pages.
 */
export function missingDetails( pages ) {
	const details = new Map();
	pages.forEach( ( page ) =>
		page.to_check.forEach( ( { label } ) =>
			details.set(
				label,
				( details.get( label ) ?? new Set() ).add( page )
			)
		)
	);
	return details;
}

/**
 * The page the designs are shown on, and the one written first: the homepage,
 * unless the site keeps its own.
 *
 * @param {Object} state The set-up.
 * @return {?Object} Page of the set-up.
 */
export const leadOf = ( state ) =>
	state.pages.find( ( page ) => page.name === state.lead ) ??
	state.pages[ 0 ];

/**
 * Whether a page is a new version of one that exists.
 *
 * @param {Object} page Page of the set-up or of the record.
 * @return {boolean} True for one that is written over.
 */
export const isVersion = ( page ) => 'replace' === page.mode;

/**
 * Words in a row, the last one joined by "and".
 *
 * @param {string[]} items Words.
 * @return {string} "a, b and c".
 */
export function inWords( items ) {
	if ( items.length < 2 ) {
		return items[ 0 ] ?? '';
	}
	return sprintf(
		/* translators: 1: words separated by commas. 2: the last one. */
		__( '%1$s and %2$s', 'plume-pro' ),
		items.slice( 0, -1 ).join( ', ' ),
		items[ items.length - 1 ]
	);
}

// What a new version would not have, by the codes of the server.
const LOSSES = {
	video: () => __( 'a video', 'plume-pro' ),
	map: () => __( 'a map', 'plume-pro' ),
	gallery: () => __( 'a gallery', 'plume-pro' ),
	sound: () => __( 'sound', 'plume-pro' ),
	download: () => __( 'a download', 'plume-pro' ),
	posts: () => __( 'a list of posts', 'plume-pro' ),
	table: () => __( 'a wider table', 'plume-pro' ),
	code: () => __( 'hand-written code', 'plume-pro' ),
	form: () => __( 'a form', 'plume-pro' ),
	shortcode: () => __( 'a shortcode', 'plume-pro' ),
	shared: () => __( 'a part shared with other pages', 'plume-pro' ),
	plugin: () => __( 'something another plugin adds', 'plume-pro' ),
	pictures: () =>
		__( 'pictures from outside your media library', 'plume-pro' ),
	links: () => __( 'links that cannot be kept', 'plume-pro' ),
	other: () => __( 'something else', 'plume-pro' ),
};

/**
 * What a new version would not have, in words.
 *
 * @param {string[]} [codes] Codes from the server.
 * @return {string} "a map and a video", '' when nothing is lost.
 */
export const losses = ( codes = [] ) =>
	inWords( codes.map( ( code ) => ( LOSSES[ code ] ?? LOSSES.other )() ) );

/**
 * Today's site in the frame, for the screens that only look at it. Any link to
 * the site changes the picture.
 *
 * @example
 * <TodayStage state={ state } url={ url } onGo={ setUrl } />
 *
 * @param {Object}   props
 * @param {Object}   props.state The set-up.
 * @param {string}   props.url   Page shown, '' for the homepage.
 * @param {Function} props.onGo  Called with another address of the site.
 * @return {ReactElement} The side.
 */
export function TodayStage( { state, url, onGo } ) {
	const [ width, setWidth ] = useState( deviceWidth );
	const shown = url || state.view_url;
	const follow = ( href, full ) => {
		const to = address( full );
		if ( ! to || href.startsWith( '#' ) ) {
			return;
		}
		if ( to.origin === address( state.view_url )?.origin ) {
			onGo( to.href );
		} else if ( [ 'http:', 'https:' ].includes( to.protocol ) ) {
			window.open( to.href, '_blank', 'noopener' );
		}
	};
	const label = __( 'Your site today', 'plume-pro' );

	return (
		<Stage
			label={ label }
			className={ PHONE === width ? 'is-phone' : '' }
			bar={
				<>
					<b className="plume-setup-bar__name">{ label }</b>
					<Device width={ width } onChange={ setWidth } />
				</>
			}
		>
			<SiteFrame
				key={ shown }
				url={ shown }
				name="today"
				title={ label }
				width={ width }
				sameOrigin={ state.frame_same_origin }
				plain
				onLink={ follow }
			/>
		</Stage>
	);
}

// How far the fade reaches over the row, which the chosen page stays clear of.
const FADE = 24;

/**
 * A button for each page, in one row that scrolls. The chosen one is brought
 * into view whole, and a faded edge says that there is more.
 *
 * @param {Object}   props
 * @param {Array}    props.pages  `{ name, title }` of each.
 * @param {string}   props.shown  Name of the page shown.
 * @param {Function} props.onShow Called with a name.
 * @return {ReactElement} The row.
 */
function PageRow( { pages, shown, onShow } ) {
	const ref = useRef( null );
	const [ more, setMore ] = useState( '' );

	const measure = useCallback( () => {
		const row = ref.current;
		// Negative where text runs from the right.
		const at = Math.abs( row.scrollLeft );
		setMore(
			( at > 1 ? ' is-more-before' : '' ) +
				( at < row.scrollWidth - row.clientWidth - 1
					? ' is-more-after'
					: '' )
		);
	}, [] );

	const reveal = useCallback( ( button ) => {
		const row = ref.current;
		if ( ! button ) {
			return;
		}
		const box = row.getBoundingClientRect();
		const at = button.getBoundingClientRect();
		// Only the row moves: scrollIntoView would move the screen as well.
		if ( at.left < box.left + FADE ) {
			row.scrollLeft -= box.left + FADE - at.left;
		} else if ( at.right > box.right - FADE ) {
			row.scrollLeft += at.right - box.right + FADE;
		}
	}, [] );

	useLayoutEffect( () => {
		reveal( ref.current.querySelector( '[aria-pressed="true"]' ) );
		measure();
	}, [ shown, pages.length, reveal, measure ] );

	useEffect( () => {
		if ( ! window.ResizeObserver ) {
			return undefined;
		}
		const sizes = new window.ResizeObserver( () => {
			reveal( ref.current.querySelector( '[aria-pressed="true"]' ) );
			measure();
		} );
		sizes.observe( ref.current );
		return () => sizes.disconnect();
	}, [ reveal, measure ] );

	return (
		<span
			ref={ ref }
			className={ `plume-setup-bar__pages${ more }` }
			onScroll={ measure }
		>
			{ pages.map( ( one ) => (
				<Button
					key={ one.name }
					isPressed={ one.name === shown }
					onFocus={ ( event ) => reveal( event.currentTarget ) }
					onClick={ () => onShow( one.name ) }
				>
					<span className="plume-setup-bar__title">
						{ one.title }
					</span>
				</Button>
			) ) }
		</span>
	);
}

/**
 * The pages of the set, one at a time in a frame, with a button for each. A link
 * to another of them switches to it, and any other opens in a new tab.
 *
 * @param {Object}   props
 * @param {Array}    props.pages      `{ name, title, url, openUrl, path, hash, today }` of each. `today`
 *                                    is the address of the page as it is, for one that gets a new version.
 * @param {string}   props.shown      Name of the page shown.
 * @param {Function} props.onShow     Called with a name.
 * @param {boolean}  props.sameOrigin Whether a frame of the site can be read.
 * @param {boolean}  [props.plain]    Published pages, shown as they are.
 * @return {ReactElement} The side.
 */
export function SiteStage( { pages, shown, onShow, sameOrigin, plain } ) {
	const [ width, setWidth ] = useState( deviceWidth );
	const [ today, setToday ] = useState( false );
	const page = pages.find( ( one ) => one.name === shown ) ?? pages[ 0 ];
	const old = today && !! page?.today;
	// A new version has no address of its own to open: that one shows today's.
	const openUrl = page?.today && ! old ? '' : page?.openUrl;

	const follow = ( href, full ) => {
		const to = address( full );
		if ( ! to ) {
			return;
		}
		const target = pages.find(
			( one ) =>
				href === `/plume-page-${ one.name }/` ||
				( one.path &&
					to.pathname + to.search ===
						new URL( one.path, window.location.href ).pathname +
							new URL( one.path, window.location.href ).search )
		);
		if ( target ) {
			onShow( target.name );
		} else if (
			[ 'http:', 'https:' ].includes( to.protocol ) &&
			! href.startsWith( '#' )
		) {
			window.open( to.href, '_blank', 'noopener' );
		}
	};

	return (
		<Stage
			label={ __( 'Your site', 'plume-pro' ) }
			className={ PHONE === width ? 'is-phone' : '' }
			bar={
				<>
					{ pages.length > 1 && (
						<PageRow
							pages={ pages }
							shown={ page?.name }
							onShow={ onShow }
						/>
					) }
					{ page?.today && (
						<span
							className="plume-setup-version"
							role="group"
							aria-label={ __( 'Version', 'plume-pro' ) }
						>
							<Button
								isPressed={ ! old }
								onClick={ () => setToday( false ) }
							>
								{ __( 'New', 'plume-pro' ) }
							</Button>
							<Button
								isPressed={ old }
								onClick={ () => setToday( true ) }
							>
								{ __( 'Today', 'plume-pro' ) }
							</Button>
						</span>
					) }
					<Device width={ width } onChange={ setWidth } />
					{ openUrl && (
						<Button
							icon="external"
							label={ __( 'Open in a new tab', 'plume-pro' ) }
							href={ openUrl }
							target="_blank"
							rel="noopener"
						/>
					) }
				</>
			}
		>
			{ page && (
				<SiteFrame
					key={ ( old ? page.today : page.url ) + page.hash }
					url={ old ? page.today : page.url }
					name={ page.name }
					title={ page.title }
					width={ width }
					sameOrigin={ sameOrigin }
					plain={ plain }
					onLink={ follow }
				/>
			) }
		</Stage>
	);
}

/**
 * Where a page will be, before there is one: an example page in the person's
 * design on their own site, or on a site that has pages its homepage as it is
 * today, blurred so that nobody reads it as the new one. Grey lines where there
 * is nothing to show.
 *
 * @example
 * <Shape sample={ state.sample } sameOrigin text="Your homepage takes shape here" />
 *
 * @param {Object}  props
 * @param {string}  [props.text]       Said over it.
 * @param {boolean} [props.busy]       Whether the page is being written.
 * @param {string}  [props.sample]     Address of the example page.
 * @param {boolean} [props.plain]      A published page, loaded by its own address.
 * @param {boolean} [props.sameOrigin] Whether the screen may read a frame of the site.
 * @return {ReactElement} The picture.
 */
export function Shape( { text, busy, sample, plain, sameOrigin } ) {
	const ref = useRef( null );
	const room = useWidth( ref );
	const [ device ] = useState( deviceWidth );
	// The address that could not be read, or has loaded.
	const [ failed, setFailed ] = useState( '' );
	const [ loaded, setLoaded ] = useState( '' );
	const wanted = sample && sameOrigin && failed !== sample;
	const ready = wanted && loaded === sample;
	const scale = room ? room / device : 0;

	return (
		<div
			ref={ ref }
			className={ `plume-setup-shape${ ready ? ' is-sample' : '' }` }
		>
			{ wanted && scale > 0 && (
				<iframe
					key={ sample }
					className="plume-setup-shape__page"
					title={
						plain
							? __( 'Your site today', 'plume-pro' )
							: __( 'Example page', 'plume-pro' )
					}
					aria-hidden="true"
					src={ plain ? sample : frameSrc( sample, device ) }
					// Never add allow-scripts: together the two undo the sandbox.
					sandbox="allow-same-origin"
					tabIndex={ -1 }
					onLoad={ ( { currentTarget } ) => {
						const doc = documentOf( currentTarget );
						if ( plain ? !! doc : isGoodSample( doc, device ) ) {
							if ( plain ) {
								withoutAdminBar( doc );
							}
							setLoaded( sample );
						} else {
							setFailed( sample );
						}
					} }
					style={ {
						width: device,
						height: ref.current.clientHeight / scale,
						transform: `scale(${ scale })`,
					} }
				/>
			) }
			<div className="plume-setup-shape__over">
				{ text && <p>{ text }</p> }
				{ busy && <Spinner /> }
			</div>
			{ ! ready && (
				<>
					<span />
					<span />
					<span />
					<span />
				</>
			) }
		</div>
	);
}
