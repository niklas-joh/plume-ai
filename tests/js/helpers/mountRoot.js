/**
 * Gives each test its own container in the document and a React root in it, and
 * removes both afterwards.
 *
 * Call it inside a `describe` block, or at the top of a file. Its hooks run in
 * the order they are declared, so hooks declared after the call can rely on the
 * root, and their `afterEach` runs once it is unmounted.
 *
 * It removes the root it made. A test that unmounts that root and creates
 * another one should write its own hooks instead.
 *
 * @param {Function} assign Receives `{ container, root }` before each test.
 *
 * @example
 * let container;
 * let root;
 * mountRoot( ( view ) => ( { container, root } = view ) );
 */
const { act } = require( 'react' );
const { createRoot } = require( 'react-dom/client' );

function mountRoot( assign ) {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		assign( { container, root } );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		container.remove();
	} );
}

module.exports = mountRoot;
