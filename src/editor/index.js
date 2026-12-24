// Entry point — registers the Plume Gutenberg sidebar plugin.
import './components/EditorSidebar';
import './inline';
import watchPage from './pageGuard';

watchPage(
	Number( window.plumeData?.currentPostId ) || 0,
	window.plumeData?.pageChanges?.latest ?? ''
);
