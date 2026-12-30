/**
 * The card an AI app draws under a suggested post. It is built into one page that
 * loads nothing, so it brings its own React and styles.
 */
import './words';
import { createRoot } from '@wordpress/element';
import { connect, notify, on } from './bridge';
import Card from './Card';
import '../styles/tokens.css';
import './card.css';

const setTheme = ( theme ) => {
	const dark = window.matchMedia?.( '(prefers-color-scheme: dark)' ).matches;
	document.documentElement.dataset.theme =
		theme ?? ( dark ? 'dark' : 'light' );
};

const root = createRoot( document.getElementById( 'plume-card' ) );

on( 'ui/notifications/tool-result', ( result ) => {
	const made = result?.structuredContent;
	if ( made?.suggestion && made.version ) {
		root.render(
			<Card
				key={ made.version }
				suggestion={ made.suggestion }
				version={ made.version }
				title={ made.title }
				reviewUrl={ made.review_url }
			/>
		);
	}
} );
on( 'ui/notifications/host-context-changed', ( context ) => {
	if ( context?.theme ) {
		setTheme( context.theme );
	}
} );

setTheme();
connect().then( ( host ) => {
	setTheme( host?.hostContext?.theme );
	new window.ResizeObserver( () =>
		notify( 'ui/notifications/size-changed', {
			height: Math.ceil(
				document.documentElement.getBoundingClientRect().height
			),
		} )
	).observe( document.body );
} );
