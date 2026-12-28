import { useLayoutEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Spinner } from '@wordpress/components';
import {
	documentOf,
	frameSrc,
	useWidth,
	withoutAdminBar,
} from '../shared/frame';
import { markAt, markWords } from './words';

const MEASURE = 600;
const MAX_HEIGHT = 12000;

/**
 * One page of the site as large as the room allows, with the new words marked.
 * No script runs in it.
 *
 * @example
 * <PageView key={ src } url={ src } title="Find us" width={ 1280 } words={ [ '3 Station Road' ] } />
 *
 * @param {Object}   props
 * @param {string}   props.url   Address of the frame.
 * @param {string}   props.title Page title.
 * @param {number}   props.width Width the page is laid out at.
 * @param {string[]} props.words Words to mark, and to bring into view.
 * @param {string}   [props.spot] Where the chosen place stands: `content`, `end` or ''.
 * @param {Function} [props.mark] Marks the frame's document itself and returns the element to show.
 *                                The address is then loaded as it is.
 * @return {ReactElement} The frame.
 */
export default function PageView( { url, title, width, words, spot, mark } ) {
	const boxRef = useRef( null );
	const frameRef = useRef( null );
	const room = useWidth( boxRef );
	const scale = room ? Math.min( 1, room / width ) : 1;
	const [ height, setHeight ] = useState( 0 );
	const [ markedAt, setMarkedAt ] = useState( null );
	const [ broken, setBroken ] = useState( false );

	const measure = () => {
		const page = documentOf( frameRef.current )?.documentElement;
		if ( ! page ) {
			setBroken( true );
			return;
		}
		frameRef.current.style.height = `${ MEASURE }px`;
		const full = Math.min(
			Math.max( page.scrollHeight, MEASURE ),
			MAX_HEIGHT
		);
		frameRef.current.style.height = `${ full }px`;
		setHeight( full );
	};

	const onLoad = () => {
		const doc = documentOf( frameRef.current );
		withoutAdminBar( doc );
		doc?.querySelectorAll(
			'a[href], area[href], button, input, select, textarea, summary, [tabindex]'
		).forEach( ( element ) => element.setAttribute( 'tabindex', '-1' ) );
		if ( ! mark ) {
			markWords( doc, words );
		}
		const marked = mark?.( doc );
		measure();
		const found = mark ? marked : markAt( doc, spot );
		setMarkedAt( found ? found.getBoundingClientRect().top : null );
	};

	// Brings the first changed words into view, where they are further down.
	useLayoutEffect( () => {
		const box = boxRef.current;
		if ( height && null !== markedAt ) {
			const at = markedAt * scale;
			box.scrollTop = at > box.clientHeight - 40 ? at - 80 : 0;
		}
	}, [ height, markedAt ] ); // eslint-disable-line react-hooks/exhaustive-deps -- scale omitted: scroll fires once on load, not on every resize

	return (
		<div ref={ boxRef } className="plume-words-frame">
			{ broken && (
				<p className="plume-words-frame__note">
					{ __( 'This page cannot be shown here.', 'plume-pro' ) }
				</p>
			) }
			{ ! height && ! broken && (
				<div className="plume-words-frame__loading">
					<Spinner />
				</div>
			) }
			<div
				className="plume-words-frame__page"
				style={ {
					width: width * scale,
					height: ( height || MEASURE ) * scale,
				} }
			>
				<iframe
					ref={ frameRef }
					title={ title }
					src={ mark ? url : frameSrc( url, width ) }
					// Never add allow-scripts: together the two undo the sandbox.
					sandbox="allow-same-origin"
					tabIndex={ -1 }
					onLoad={ onLoad }
					style={ {
						width,
						height: height || MEASURE,
						transform: `scale(${ scale })`,
						visibility: height ? 'visible' : 'hidden',
					} }
				/>
				{ /* Keeps a press from following a link inside the page. */ }
				<div className="plume-words-frame__layer" aria-hidden="true" />
			</div>
		</div>
	);
}
