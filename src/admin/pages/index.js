import { render } from '@wordpress/element';
import PageViewApp from './PageViewApp';
import '../../styles/tokens.css';
import './pages.css';

const root = document.getElementById( 'plume-page-view' );
if ( root ) {
	const query = new URLSearchParams( window.location.search );
	render(
		<PageViewApp
			postId={ Number( query.get( 'post' ) ) || 0 }
			changeId={ query.get( 'change' ) ?? '' }
		/>,
		root
	);
}
