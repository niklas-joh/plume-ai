/**
 * @see src/admin/components/Chat/streamingText.js
 */
import { splitStreamingText } from '../../src/admin/components/Chat/streamingText';

describe( 'splitStreamingText', () => {
	it( 'keeps everything as the tail until a paragraph is finished', () => {
		expect( splitStreamingText( 'Hello **wor' ) ).toEqual( {
			settled: '',
			tail: 'Hello **wor',
		} );
	} );

	it( 'settles everything up to the last blank line', () => {
		expect( splitStreamingText( 'One.\n\nTwo.\n\nThr' ) ).toEqual( {
			settled: 'One.\n\nTwo.',
			tail: 'Thr',
		} );
	} );

	it( 'never cuts inside an open code block', () => {
		const text = 'Intro.\n\n```\ncode\n\nmore code';
		expect( splitStreamingText( text ) ).toEqual( {
			settled: 'Intro.',
			tail: '```\ncode\n\nmore code',
		} );
	} );

	it( 'settles a closed code block', () => {
		const text = '```\na\n\nb\n```\n\nAfter';
		expect( splitStreamingText( text ) ).toEqual( {
			settled: '```\na\n\nb\n```',
			tail: 'After',
		} );
	} );

	it( 'copes with empty and missing text', () => {
		expect( splitStreamingText( '' ) ).toEqual( { settled: '', tail: '' } );
		expect( splitStreamingText( undefined ) ).toEqual( {
			settled: '',
			tail: '',
		} );
	} );
} );
