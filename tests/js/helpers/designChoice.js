/**
 * What the server says about designs, for the tests that open the designer.
 */

const NAMES = {
	clear: 'Clear',
	magazine: 'Magazine',
	mosaic: 'Mosaic',
	showcase: 'Showcase',
	sidebar: 'Sidebar',
	poster: 'Poster',
};

export const design = ( id, parts = {} ) => ( {
	id,
	saved: false,
	name: NAMES[ id ],
	style: id,
	colour: '',
	corners: '',
	spacing: '',
	headings: '',
	swatch: '#111',
	...parts,
} );

export const designChoice = ( parts = {} ) => ( {
	design: 'clear',
	name: 'Clear',
	swatch: '#111',
	designs: Object.keys( NAMES ).map( ( id ) => design( id ) ),
	own: '#111111',
	colours: [],
	styles: {
		clear: { spacing: 'roomy', headings: 'regular' },
		magazine: { spacing: 'compact', headings: 'regular' },
		mosaic: { spacing: 'compact', headings: 'regular' },
		showcase: { spacing: 'roomy', headings: 'large' },
		sidebar: { spacing: 'compact', headings: 'regular' },
		poster: { spacing: 'roomy', headings: 'large' },
	},
	canSave: false,
	previews: {},
	...parts,
} );

// The answer to a design being chosen.
export const chosen = ( id ) => ( {
	design: id,
	name: NAMES[ id ],
	swatch: '#111',
} );
