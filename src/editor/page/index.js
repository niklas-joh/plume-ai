import { registerPlugin } from '@wordpress/plugins';
import ChangeWatcher from './ChangeWatcher';
import PagePanel from './PagePanel';
import { registerStore } from './store';

// Sent for a page that may be changed by asking, and for a page Plume made when
// it is opened from its card.
const check = window.plumeData?.pageCheck;
// Sent only for a page that may be changed by asking.
const edit = window.plumeData?.pageEdit;

if ( check ) {
	registerPlugin( 'plume-page', {
		render: () => (
			<PagePanel check={ check } embedded={ Boolean( edit ) } />
		),
	} );
}

if ( edit ) {
	registerStore();
	registerPlugin( 'plume-change', {
		render: () => <ChangeWatcher postId={ edit.postId } />,
	} );
}
