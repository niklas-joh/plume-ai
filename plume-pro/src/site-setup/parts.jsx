import { useRef, useState } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import { isGoodSample } from '../../../src/admin/components/Design/SampleFrame';
import { documentOf, frameSrc } from './frames';
import SiteFrame, { DESKTOP, PHONE, useWidth } from './SiteFrame';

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
 * The pages of the set, one at a time in a frame, with a button for each. A link
 * to another of them switches to it, and any other opens in a new tab.
 *
 * @param {Object}   props
 * @param {Array}    props.pages      `{ name, title, url, openUrl, path, hash }` of each.
 * @param {string}   props.shown      Name of the page shown.
 * @param {Function} props.onShow     Called with a name.
 * @param {boolean}  props.sameOrigin Whether a frame of the site can be read.
 * @param {boolean}  [props.plain]    Published pages, shown as they are.
 * @return {ReactElement} The side.
 */
export function SiteStage( { pages, shown, onShow, sameOrigin, plain } ) {
	const [ width, setWidth ] = useState( deviceWidth );
	const page = pages.find( ( one ) => one.name === shown ) ?? pages[ 0 ];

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
					{ pages.length > 1 &&
						pages.map( ( one ) => (
							<Button
								key={ one.name }
								isPressed={ one.name === page?.name }
								onClick={ () => onShow( one.name ) }
							>
								{ one.title }
							</Button>
						) ) }
					<Device width={ width } onChange={ setWidth } />
					{ page?.openUrl && (
						<Button
							icon="external"
							label={ __( 'Open in a new tab', 'plume-pro' ) }
							href={ page.openUrl }
							target="_blank"
							rel="noopener"
						/>
					) }
				</>
			}
		>
			{ page && (
				<SiteFrame
					key={ page.url + page.hash }
					url={ page.url }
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
 * design on their own site, blurred so that nobody reads it as theirs. Grey
 * lines where there is no example to show.
 *
 * @example
 * <Shape sample={ state.sample } sameOrigin text="Your homepage takes shape here" />
 *
 * @param {Object}  props
 * @param {string}  [props.text]       Said over it.
 * @param {boolean} [props.busy]       Whether the page is being written.
 * @param {string}  [props.sample]     Address of the example page.
 * @param {boolean} [props.sameOrigin] Whether the screen may read a frame of the site.
 * @return {ReactElement} The picture.
 */
export function Shape( { text, busy, sample, sameOrigin } ) {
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
					title={ __( 'Example page', 'plume-pro' ) }
					aria-hidden="true"
					src={ frameSrc( sample, device ) }
					// Never add allow-scripts: together the two undo the sandbox.
					sandbox="allow-same-origin"
					tabIndex={ -1 }
					onLoad={ ( { currentTarget } ) => {
						if (
							isGoodSample( documentOf( currentTarget ), device )
						) {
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
