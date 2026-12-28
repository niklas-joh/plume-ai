import { useEffect, useRef, useState } from '@wordpress/element';
import { isGoodSample } from '../../../src/admin/components/Design/SampleFrame';
import { usePreview, useTurn } from './frames';
import { DESKTOP, documentOf, frameSrc, useWidth } from '../shared/frame';

/**
 * The top of a page as a small picture. Decoration: the words beside it say
 * which page it is. Loads once it is in view and it is its turn.
 *
 * @example
 * <PageThumb key={ url } url={ url } name="p2" sameOrigin />
 *
 * @param {Object}  props
 * @param {string}  props.url        Address of the frame.
 * @param {string}  props.name       Page name.
 * @param {boolean} props.sameOrigin Whether the screen may read a frame of the site.
 * @return {ReactElement} The picture.
 */
export default function PageThumb( { url, name, sameOrigin } ) {
	const ref = useRef( null );
	const room = useWidth( ref );
	const [ seen, setSeen ] = useState( ! window.IntersectionObserver );
	const [ loaded, setLoaded ] = useState( false );
	const [ fallback, setFallback ] = useState( ! sameOrigin );
	const { granted, release } = useTurn( seen );
	const html = usePreview( name, url, fallback && granted );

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
	}, [ seen ] );

	// A page with no picture to be had gives its turn up.
	useEffect( () => {
		if ( '' === html ) {
			release();
		}
	}, [ html, release ] );

	const scale = room / DESKTOP;

	return (
		<span ref={ ref } className="plume-setup-thumb" aria-hidden="true">
			{ granted && room > 0 && ( ! fallback || html ) && (
				<iframe
					key={ fallback ? 'preview' : 'site' }
					title={ name }
					{ ...( fallback
						? { srcDoc: html }
						: { src: frameSrc( url, DESKTOP ) } ) }
					// Never add allow-scripts: together the two undo the sandbox.
					sandbox="allow-same-origin"
					tabIndex={ -1 }
					onLoad={ ( { currentTarget } ) => {
						if (
							! fallback &&
							! isGoodSample(
								documentOf( currentTarget ),
								DESKTOP
							)
						) {
							setFallback( true );
							return;
						}
						setLoaded( true );
						release();
					} }
					style={ {
						width: DESKTOP,
						height: ref.current.clientHeight / scale || DESKTOP,
						transform: `scale(${ scale })`,
						visibility: loaded ? 'visible' : 'hidden',
					} }
				/>
			) }
		</span>
	);
}
