/**
 * Keeps a tab that was left open from saving over a change made to the page from chat.
 *
 * An approved or undone change happens on the review screen, so this tab does not
 * see it. Before every save and autosave, the newest earlier version the server
 * holds is compared with the one there was when this tab read the page.
 */
import apiFetch from '@wordpress/api-fetch';
import { select, dispatch, subscribe } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import { leaveFor } from './navigation';

const NOTICE = 'plume-page-stale';

// Post ID => the newest earlier version when this tab read it, or 'none'.
const seen = new Map();
let asked = 0;

const message = () =>
	__(
		'This page was changed from Plume after you opened it here. Reload before you save, or your save will undo that change. Copy anything you have not saved first.',
		'plume'
	);

const currentId = () =>
	Number( select( 'core/editor' )?.getCurrentPostId() ) || 0;

async function newest( postId ) {
	const page = await apiFetch( {
		path: `/plume/v1/pages/${ postId }/page-copies`,
	} );
	return page.copies[ 0 ]?.id ?? 'none';
}

function warn( postId, latest ) {
	dispatch( 'core/notices' ).createNotice( 'warning', message(), {
		id: NOTICE,
		isDismissible: false,
		actions: [
			{ label: __( 'Reload', 'plume' ), onClick: () => leaveFor() },
			{
				label: __( 'Keep my version', 'plume' ),
				onClick: () => {
					seen.set( postId, latest );
					dispatch( 'core/notices' ).removeNotice( NOTICE );
				},
			},
		],
	} );
}

/**
 * Says so when the open page has been changed since this tab read it.
 *
 * @return {Promise<boolean>} True when it has.
 */
async function isStale() {
	const postId = currentId();
	if ( ! seen.has( postId ) ) {
		return false;
	}
	let latest;
	try {
		latest = await newest( postId );
	} catch {
		// Without an answer the save itself will say what is wrong.
		return false;
	}
	if ( latest === seen.get( postId ) ) {
		return false;
	}
	warn( postId, latest );
	return true;
}

/**
 * Starts the check.
 *
 * @param {number} postId The post the page load was about, or 0.
 * @param {string} latest Its newest earlier version at load, or 'none'. Empty for
 *                        a post chat cannot change, which is then not asked about.
 */
export default function watchPage( postId, latest ) {
	if ( postId > 0 && latest ) {
		seen.set( postId, latest );
	}

	// A page opened without a page load, as in the site editor, or designed only
	// after it opened, is read as it opens. Ordinary posts are left alone.
	subscribe( () => {
		const id = currentId();
		if (
			! id ||
			id === asked ||
			seen.has( id ) ||
			select( 'core/editor' ).getCurrentPostType() !== 'page'
		) {
			return;
		}
		asked = id;
		newest( id ).then(
			( found ) => seen.has( id ) || seen.set( id, found ),
			() => {}
		);
	}, 'core/editor' );

	addFilter( 'editor.preSavePost', 'plume/page-stale', async ( edits ) => {
		if ( await isStale() ) {
			throw new Error( message() );
		}
		return edits;
	} );

	// Early notice on coming back to the tab, before anything is typed.
	const look = () => {
		if ( document.visibilityState === 'visible' ) {
			isStale();
		}
	};
	window.addEventListener( 'focus', look );
	document.addEventListener( 'visibilitychange', look );
}
