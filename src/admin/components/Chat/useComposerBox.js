import { useState, useRef } from '@wordpress/element';
import { consumePromptFromUrl } from './promptFromUrl';
import { consumeStarterFromUrl } from './starterFromUrl';

/**
 * What is in the box and goes with the next message: its words, the attached
 * post, and the starter that filled it.
 *
 * Starters only fill the box; sending stays with the caller.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.fromUrl] Read a starter or a prompt handed over in the address.
 * @param {?Object} [options.post]    Post attached from the start, `{ id, title }`.
 * @return {Object} The box's state and the ways to change it.
 */
export default function useComposerBox( {
	fromUrl = true,
	post: startWith = null,
} = {} ) {
	// The starter a link chose. Read before the prompt, which it overrides.
	const [ linked ] = useState( () =>
		fromUrl
			? consumeStarterFromUrl(
					Boolean( window.plumeData?.canDraftPosts )
				)
			: null
	);
	// Text handed over in the address: it fills the box and is never sent.
	const [ initialPrompt, setInitialPrompt ] = useState( () =>
		fromUrl ? consumePromptFromUrl() : ''
	);
	const [ attachedPost, setAttachedPost ] = useState( startWith );
	// Words a starter put in the box, and the ones waiting for a post first.
	const [ fill, setFill ] = useState( null );
	// The starter the next message is sent with, `{ name, date }`, or null for
	// ordinary chat. A date comes only from a link.
	const [ starter, setStarter ] = useState( null );
	const [ pendingFill, setPendingFill ] = useState( null );
	const fillCountRef = useRef( 0 );
	const [ forcePickerOpen, setForcePickerOpen ] = useState( false );

	// What was put in the box belongs to the view it was put in.
	function clearBox() {
		setInitialPrompt( '' );
		setFill( null );
		setPendingFill( null );
		setForcePickerOpen( false );
		setStarter( null );
	}

	function fillBox( text ) {
		fillCountRef.current++;
		setFill( { text, id: fillCountRef.current } );
	}

	function handleAttach( post ) {
		setAttachedPost( post );
		// A new post has no source post.
		setStarter( null );
		setForcePickerOpen( false );
		if ( pendingFill ) {
			fillBox( pendingFill );
			setPendingFill( null );
		}
	}

	// A starter fills the box and never sends. One that is about a post asks
	// for the post first.
	function chooseStarter( row ) {
		setStarter(
			row.starter ? { name: row.starter, date: row.date ?? '' } : null
		);
		if ( row.starter ) {
			setAttachedPost( null );
		}
		if ( row.post ) {
			setAttachedPost( row.post );
		} else if ( row.needsPost && ! attachedPost ) {
			setPendingFill( row.text );
			setForcePickerOpen( true );
			return;
		}
		fillBox( row.text );
	}

	function handlePickerClose() {
		setForcePickerOpen( false );
		setPendingFill( null );
	}

	return {
		linked,
		initialPrompt,
		fill,
		fillBox,
		starter,
		setStarter,
		attachedPost,
		setAttachedPost,
		forcePickerOpen,
		clearBox,
		handleAttach,
		chooseStarter,
		handlePickerClose,
	};
}
