// Entry point — registers the Plume Gutenberg sidebar plugin.
import './components/EditorSidebar';
import './inline';
import watchPage from './pageGuard';

const pageChanges = window.plumeData?.pageChanges;
watchPage(
	Number( window.plumeData?.currentPostId ) || 0,
	pageChanges?.show ? pageChanges.latest : ''
);
