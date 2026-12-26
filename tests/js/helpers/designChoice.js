/**
 * What the server says about designs, for the tests that open the designer.
 */

const NAMES = { clear: 'Clear', editorial: 'Editorial', bold: 'Bold' };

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
	designs: [ 'clear', 'editorial', 'bold' ].map( ( id ) => design( id ) ),
	own: '#111111',
	colours: [],
	styles: {
		clear: { spacing: 'roomy', headings: 'regular' },
		editorial: { spacing: 'compact', headings: 'regular' },
		bold: { spacing: 'compact', headings: 'regular' },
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
