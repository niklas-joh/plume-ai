import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Spinner } from '@wordpress/components';
import { documentOf } from '../Design/SampleFrame';
import {
	isGoodDraft,
	markChanges,
	prepareDraft,
	scrollToChange,
} from './draftDocument';

const LOAD_TIMEOUT = 20000;
// Times a frame that was led elsewhere is put back before it is given up on.
const RETURNS = 2;

/**
 * A waiting draft as the site's theme draws it. It can be read and scrolled;
 * nothing in it can be pressed or run.
 *
 * The version on screen stays until the next one has loaded.
 *
 * @example
 * <DraftFrame src={ preview.draft_url } title={ plan.title } changed={ [] } onDrawn={ done } onFail={ usePlainView } />
 *
 * @param {Object}          props
 * @param {string}          props.src     Address of the draft on the site's front end.
 * @param {string}          props.title   The draft's title.
 * @param {Array<number[]>} props.changed Runs of parts to mark, from changedRuns().
 * @param {Function}        props.onDrawn Called with the address once it is on screen.
 * @param {Function}        props.onFail  Called with the address when it cannot be shown.
 * @return {ReactElement}
 */
export default function DraftFrame( { src, title, changed, onDrawn, onFail } ) {
	const [ shown, setShown ] = useState( '' );
	// How often each address has been loaded afresh.
	const [ returns, setReturns ] = useState( {} );
	const frames = shown && shown !== src ? [ shown, src ] : [ src ];
	// The frame on screen and the runs marked in it, to draw them again when it changes size.
	const marked = useRef( { frame: null, runs: [] } );

	useEffect( () => {
		if ( shown === src ) {
			return undefined;
		}
		const timer = window.setTimeout( () => onFail( src ), LOAD_TIMEOUT );
		return () => window.clearTimeout( timer );
	}, [ shown, src, onFail ] );

	useEffect( () => {
		const { frame, runs } = marked.current;
		if ( ! frame || ! runs.length || ! window.ResizeObserver ) {
			return undefined;
		}
		const observer = new window.ResizeObserver( () => {
			const doc = documentOf( frame );
			if ( doc?.body ) {
				markChanges( doc, runs );
			}
		} );
		observer.observe( frame );
		return () => observer.disconnect();
	}, [ shown ] );

	function handleLoad( { currentTarget: frame } ) {
		const address = frame.getAttribute( 'src' );
		const isReload = Boolean( frame.dataset.drawn );
		if ( ! isReload && address !== src ) {
			return;
		}
		const doc = documentOf( frame );

		// A second load means something in the page led the frame away.
		if ( isReload ) {
			if ( isGoodDraft( doc, frame.clientWidth ) ) {
				prepareDraft( doc, title );
				markChanges( doc, marked.current.runs );
				return;
			}
			const count = ( returns[ address ] ?? 0 ) + 1;
			if ( count > RETURNS ) {
				onFail( address );
				return;
			}
			setReturns( { ...returns, [ address ]: count } );
			return;
		}
		if ( ! isGoodDraft( doc, frame.clientWidth ) ) {
			onFail( src );
			return;
		}
		frame.dataset.drawn = 'true';
		prepareDraft( doc, title );
		marked.current = { frame, runs: changed };
		const top = markChanges( doc, changed );
		if ( top !== null ) {
			scrollToChange( doc, top );
			// A late font moves the text the line was drawn round.
			doc.fonts?.ready.then( () => markChanges( doc, changed ) );
		}
		setShown( src );
		onDrawn( src );
	}

	return (
		<>
			{ ! shown && (
				<div className="plume-draft-pane__loading">
					<Spinner />
				</div>
			) }
			{ frames.map( ( address ) => (
				<iframe
					key={ `${ address }#${ returns[ address ] ?? 0 }` }
					title={ __( 'Draft preview', 'plume' ) }
					src={ address }
					// Never add allow-scripts: together the two undo the sandbox.
					sandbox="allow-same-origin"
					tabIndex={ address === shown ? 0 : -1 }
					aria-hidden={ address === shown ? undefined : true }
					className={
						address === shown
							? 'plume-draft-pane__frame'
							: 'plume-draft-pane__frame is-waiting'
					}
					onLoad={ handleLoad }
				/>
			) ) }
		</>
	);
}
