/**
 * Unit tests for the editor.BlockEdit filter behind Ask Plume.
 *
 * @see src/editor/inline/index.js
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';

jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ), {
	virtual: true,
} );
jest.mock( '@wordpress/compose', () => ( {
	createHigherOrderComponent: ( fn ) => fn,
} ), { virtual: true } );
jest.mock( '@wordpress/blocks', () => ( { createBlock: jest.fn() } ), {
	virtual: true,
} );
jest.mock( '../../src/editor/inline/InlineRewrite', () => ( { blockProps } ) => (
	<div data-testid="inline-rewrite">{ blockProps.name }</div>
) );

import { addFilter } from '@wordpress/hooks';
import { withInlineRewrite } from '../../src/editor/inline';

describe( 'withInlineRewrite', () => {
	let container;
	let root;
	const Edit = () => <p data-testid="plain" />;
	const Wrapped = withInlineRewrite( Edit );
	const render = async ( name ) => {
		await act( async () => {
			root.render( <Wrapped name={ name } clientId="c" isSelected /> );
		} );
	};

	beforeEach( () => {
		delete window.plumeData;
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
	} );

	it( 'registers on editor.BlockEdit', () => {
		expect( addFilter ).toHaveBeenCalledWith(
			'editor.BlockEdit',
			'plume/inline-rewrite',
			withInlineRewrite
		);
	} );

	it.each( [ 'core/paragraph', 'core/heading', 'core/list' ] )(
		'wraps %s',
		async ( name ) => {
			await render( name );
			expect( container.querySelector( '[data-testid="inline-rewrite"]' ) ).not.toBeNull();
		}
	);

	it( 'leaves other blocks alone', async () => {
		await render( 'core/image' );
		expect( container.querySelector( '[data-testid="plain"]' ) ).not.toBeNull();
	} );

	it( 'honours plumeData.inlineRewrite === false', async () => {
		window.plumeData = { inlineRewrite: false };
		await render( 'core/paragraph' );
		expect( container.querySelector( '[data-testid="plain"]' ) ).not.toBeNull();
	} );
} );
