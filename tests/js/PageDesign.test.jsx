/**
 * Changing the design of the open page: what is sent, what the page becomes, and
 * what the panel says, including after an undo.
 *
 * @see src/editor/page/DesignPanel.jsx
 * @see src/editor/page/useChangeDesign.js
 */
import React, { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import DesignPanel from '../../src/editor/page/DesignPanel';
import useChangeDesign from '../../src/editor/page/useChangeDesign';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

const block = ( clientId, markup, heading ) => ( {
	clientId,
	markup,
	name: 'core/group',
	isValid: true,
	attributes: {},
	innerBlocks: [
		{
			name: 'core/heading',
			attributes: { content: heading },
			innerBlocks: [],
		},
	],
} );

// The editor, as far as the panel uses it.
const mockEditor = {
	blocks: [],
	earlier: null,
	dirty: false,
	listeners: new Set(),
	set( blocks, dirty ) {
		this.earlier = this.blocks;
		this.blocks = blocks;
		this.dirty = dirty;
		this.listeners.forEach( ( tell ) => tell() );
	},
};
const mockSelect = () => ( {
	getBlocksByName: () => [],
	getBlocks: () => mockEditor.blocks,
	getEditedPostContent: () =>
		mockEditor.blocks.map( ( { markup } ) => markup ).join(),
	isEditedPostDirty: () => mockEditor.dirty,
} );
const mockRegistry = {
	select: mockSelect,
	dispatch: () => ( {
		replaceInnerBlocks: ( root, blocks ) => mockEditor.set( blocks, true ),
		undo: () => mockEditor.set( mockEditor.earlier, false ),
	} ),
};

jest.mock(
	'@wordpress/data',
	() => {
		const { useEffect, useReducer } = jest.requireActual( 'react' );
		return {
			useRegistry: () => mockRegistry,
			useSelect: ( callback ) => {
				const [ , again ] = useReducer( ( n ) => n + 1, 0 );
				useEffect( () => {
					mockEditor.listeners.add( again );
					return () => mockEditor.listeners.delete( again );
				}, [] );
				return callback( mockSelect );
			},
		};
	},
	{ virtual: true }
);
jest.mock(
	'@wordpress/blocks',
	() => ( {
		serialize: ( [ one ] ) => one.markup,
		parse: ( markup ) => [
			{ clientId: `new:${ markup }`, markup, innerBlocks: [] },
		],
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/components',
	() => ( {
		Button: ( { children, onClick } ) => (
			<button onClick={ onClick }>{ children }</button>
		),
	} ),
	{ virtual: true }
);
jest.mock(
	'../../src/admin/components/Design/DesignerModal',
	() =>
		( { page } ) => (
			<button onClick={ () => page.apply( 'mosaic' ) }>Choose Mosaic</button>
		)
);

const DATA = {
	postId: 7,
	kept: true,
	design: 'clear',
	name: 'Clear',
	swatch: '#111',
};

const Panel = ( { data } ) => (
	<DesignPanel data={ data } change={ useChangeDesign( data ) } />
);

describe( 'the design of the open page', () => {
	let container;
	let root;
	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		apiFetch.mockReset();
		mockEditor.blocks = [
			block( 'a', 'opening', 'Fresh bread' ),
			block( 'b', 'cards', 'What we bake' ),
		];
		mockEditor.dirty = false;
	} );

	const render = ( data = DATA ) =>
		act( () => root.render( <Panel data={ data } /> ) );
	const press = ( label ) =>
		act( async () =>
			[ ...container.querySelectorAll( 'button' ) ]
				.find( ( found ) => found.textContent.includes( label ) )
				.click()
		);
	const change = async () => {
		await press( 'Design:' );
		await press( 'Choose Mosaic' );
	};

	it( 'redraws the sections, names those it left and can be undone', async () => {
		apiFetch.mockResolvedValue( {
			sections: [
				{ from: 0, markup: 'mosaic opening' },
				{ from: 1, markup: null },
			],
			left: [ 1 ],
			design: 'mosaic',
			name: 'Mosaic',
			swatch: '#222',
		} );
		render();
		await change();

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/plume/v1/page-design/7',
			method: 'POST',
			data: { design: 'mosaic', sections: [ 'opening', 'cards' ] },
		} );
		expect( mockEditor.blocks.map( ( { markup } ) => markup ) ).toEqual( [
			'mosaic opening',
			'cards',
		] );
		expect( container.textContent ).toContain(
			'Changed to Mosaic. Not saved yet.'
		);
		expect( container.querySelector( 'li' ).textContent ).toBe(
			'What we bake'
		);
		expect( container.textContent ).toContain( 'Design:Mosaic' );

		await press( 'Undo' );

		expect( container.textContent ).toContain( 'Design:Clear' );
		expect( container.textContent ).not.toContain( 'Changed to' );
	} );

	it( 'still names the new design after the person adds or moves blocks', async () => {
		apiFetch.mockResolvedValue( {
			sections: [
				{ from: 0, markup: 'mosaic opening' },
				{ from: 1, markup: null },
			],
			left: [],
			design: 'mosaic',
			name: 'Mosaic',
			swatch: '#222',
		} );
		render();
		await change();

		const [ redrawn, kept ] = mockEditor.blocks;
		act( () =>
			mockEditor.set(
				[ block( 'c', 'mine', 'My note' ), kept, redrawn ],
				true
			)
		);

		expect( container.textContent ).toContain( 'Design:Mosaic' );
		expect( container.textContent ).toContain( 'Changed to Mosaic' );
		expect( container.textContent ).not.toContain( 'Undo' );
	} );

	it( 'lists each section it left, also where two share a heading', async () => {
		const complaint = jest.spyOn( console, 'error' );
		mockEditor.blocks = [
			block( 'a', 'first cards', 'What we bake' ),
			block( 'b', 'more cards', 'What we bake' ),
		];
		apiFetch.mockResolvedValue( {
			sections: null,
			left: [ 0, 1 ],
			message: 'The page stays as it is.',
		} );
		render();
		await change();

		expect(
			[ ...container.querySelectorAll( 'li' ) ].map(
				( item ) => item.textContent
			)
		).toEqual( [ 'What we bake', 'What we bake' ] );
		// React complains where two items of a list cannot be told apart.
		expect( complaint ).not.toHaveBeenCalled();
		complaint.mockRestore();
	} );

	it( 'says why nothing changed and leaves the page, also after a change', async () => {
		apiFetch.mockResolvedValueOnce( {
			sections: [
				{ from: 0, markup: 'mosaic opening' },
				{ from: 1, markup: null },
			],
			left: [],
			design: 'mosaic',
			name: 'Mosaic',
			swatch: '#222',
		} );
		apiFetch.mockResolvedValue( {
			sections: null,
			left: [],
			message: 'The page is already in this design.',
		} );
		render();
		await change();
		await change();

		expect( container.textContent ).toContain(
			'The page is already in this design.'
		);
		expect( mockEditor.blocks[ 0 ].markup ).toBe( 'mosaic opening' );
		expect( container.textContent ).toContain( 'Undo' );
	} );

	it( 'says so where Plume kept nothing of the page', () => {
		render( { postId: 7, kept: false } );

		expect( container.textContent ).toContain( 'cannot be changed here' );
		expect( container.querySelector( 'button' ) ).toBeNull();
	} );
} );
