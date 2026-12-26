import { createContext } from '@wordpress/element';

/**
 * How a page card tells the chat that another design was picked, so the
 * message box names the same one. Does nothing where there is no message box
 * to tell, as beside the block editor.
 *
 * @type {Object}
 */
const PageDesignContext = createContext( () => {} );

export default PageDesignContext;
