import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Spinner } from '@wordpress/components';
import { isGoodSample } from '../../../src/admin/components/Design/SampleFrame';
import { documentOf, frameSrc, usePreview } from './frames';

export const DESKTOP = 1280;
export const PHONE = 390;
const MEASURE = 600;
const MAX_HEIGHT = 12000;
const LOAD_TIMEOUT = 20000;

/**
 * The width of an element, kept up to date.
 *
 * @param {Object} ref Ref to the element.
 * @return {number} 0 until measured.
 */
export function useWidth( ref ) {
	const [ width, setWidth ] = useState( 0 );
	useLayoutEffect( () => {
		const element = ref.current;
		const measure = () => setWidth( element.clientWidth );
		measure();
		if ( ! window.ResizeObserver ) {
			return undefined;
		}
		const observer = new window.ResizeObserver( measure );
		observer.observe( element );
		return () => observer.disconnect();
	}, [ ref ] );
	return width;
}

/**
 * Takes the admin bar out of a framed page: a visitor has none.
 *
 * @param {?Document} doc The frame's document.
 */
export function withoutAdminBar( doc ) {
	const bar = doc?.getElementById( 'wpadminbar' );
	if ( bar ) {
		bar.remove();
		doc.documentElement.style.setProperty( 'margin-top', '0', 'important' );
	}
}

/**
 * One page of the site, as large as the room allows and as tall as it is. No
 * script runs in it. A layer on top finds the link under the pointer, because
 * Safari runs no listener inside a frame without scripts.
 *
 * @example
 * <SiteFrame key={ url } url={ url } name="p1" title="Home" width={ 1280 } sameOrigin onLink={ go } />
 *
 * @param {Object}   props
 * @param {string}   props.url        Address of the frame.
 * @param {string}   props.name       Page name.
 * @param {string}   props.title      Page title.
 * @param {number}   props.width      Width the page is laid out at.
 * @param {boolean}  props.sameOrigin Whether the screen may read a frame of the site.
 * @param {boolean}  [props.plain]    A published page: its own address, shown as it is.
 * @param {Function} props.onLink     Called with the address of a link that was pressed.
 * @return {ReactElement} The frame.
 */
export default function SiteFrame( {
	url,
	name,
	title,
	width,
	sameOrigin,
	plain = false,
	onLink,
} ) {
	const boxRef = useRef( null );
	const frameRef = useRef( null );
	const room = useWidth( boxRef );
	const scale = room ? Math.min( 1, room / width ) : 1;
	const [ fallback, setFallback ] = useState( ! plain && ! sameOrigin );
	const [ height, setHeight ] = useState( 0 );
	const html = usePreview( name, url, fallback );

	useEffect( () => {
		if ( height || fallback || plain ) {
			return undefined;
		}
		const timer = window.setTimeout(
			() => setFallback( true ),
			LOAD_TIMEOUT
		);
		return () => window.clearTimeout( timer );
	}, [ height, fallback, plain ] );

	const measure = () => {
		const frame = frameRef.current;
		const page = frame && documentOf( frame )?.documentElement;
		if ( ! page ) {
			setHeight( MEASURE * 3 );
			return;
		}
		frame.style.height = `${ MEASURE }px`;
		const full = Math.min(
			Math.max( page.scrollHeight, MEASURE ),
			MAX_HEIGHT
		);
		frame.style.height = `${ full }px`;
		setHeight( full );
	};

	// The page reflows when the layout width changes.
	useLayoutEffect( () => {
		if ( height ) {
			measure();
		}
	}, [ width ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const onLoad = () => {
		const doc = documentOf( frameRef.current );
		if ( ! fallback && ! plain && ! isGoodSample( doc, width ) ) {
			setHeight( 0 );
			setFallback( true );
			return;
		}
		if ( plain ) {
			withoutAdminBar( doc );
		}
		doc?.querySelectorAll(
			'a[href], area[href], button, input, select, textarea, summary, [tabindex]'
		).forEach( ( element ) => element.setAttribute( 'tabindex', '-1' ) );
		measure();
	};

	const linkAt = ( event ) => {
		const box = event.currentTarget.getBoundingClientRect();
		return documentOf( frameRef.current )
			?.elementFromPoint?.(
				( event.clientX - box.left ) / scale,
				( event.clientY - box.top ) / scale
			)
			?.closest( 'a[href]' );
	};

	const source = fallback
		? { srcDoc: html ?? undefined }
		: { src: plain ? url : frameSrc( url, width ) };
	const ready = height > 0;

	return (
		<div ref={ boxRef } className="plume-setup-frame">
			{ fallback && html !== '' && (
				<p className="plume-setup-frame__note">
					{ __(
						'Shown without your site’s header and footer',
						'plume-pro'
					) }
				</p>
			) }
			{ fallback && '' === html && (
				<p className="plume-setup-frame__note">
					{ __( 'This page cannot be shown here.', 'plume-pro' ) }
				</p>
			) }
			{ ! ready && '' !== html && (
				<div className="plume-setup-frame__loading">
					<Spinner />
				</div>
			) }
			{ ( ! fallback || html ) && (
				<div
					className="plume-setup-frame__page"
					style={ {
						width: width * scale,
						height: ( height || MEASURE ) * scale,
					} }
				>
					<iframe
						key={ fallback ? 'preview' : 'site' }
						ref={ frameRef }
						title={ title }
						{ ...source }
						// Never add allow-scripts: together the two undo the sandbox.
						sandbox="allow-same-origin"
						tabIndex={ -1 }
						onLoad={ onLoad }
						style={ {
							width,
							height: height || MEASURE,
							transform: `scale(${ scale })`,
							visibility: ready ? 'visible' : 'hidden',
						} }
					/>
					{ /* The page buttons above do the same for the keyboard. */ }
					{ /* eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions */ }
					<div
						className="plume-setup-frame__layer"
						onPointerMove={ ( event ) => {
							event.currentTarget.style.cursor = linkAt( event )
								? 'pointer'
								: '';
						} }
						onClick={ ( event ) => {
							const link = linkAt( event );
							if ( link ) {
								onLink(
									link.getAttribute( 'href' ),
									link.href
								);
							}
						} }
					/>
				</div>
			) }
		</div>
	);
}
