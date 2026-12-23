/**
 * Unit tests for the pure message helpers in chatMessages.js.
 *
 * @see src/admin/components/Chat/chatMessages.js
 */
import {
	withFailedSend,
	findStoredReply,
} from '../../src/admin/components/Chat/chatMessages';

describe( 'withFailedSend', () => {
	const stored = [
		{ id: 1, role: 'user', content: 'Hello' },
		{ id: 2, role: 'assistant', content: 'Hi there' },
	];
	const asked = { role: 'user', content: 'New question' };
	const error = { role: 'error', content: 'Failed' };

	it( 'returns stored unchanged when failed is undefined', () => {
		expect( withFailedSend( stored, undefined ) ).toBe( stored );
	} );

	it( 'returns stored unchanged when failed is null', () => {
		expect( withFailedSend( stored, null ) ).toBe( stored );
	} );

	it( 'appends both question and error when the last stored row is not a matching user message', () => {
		expect( withFailedSend( stored, [ asked, error ] ) ).toEqual( [
			...stored,
			asked,
			error,
		] );
	} );

	it( 'appends only the error when the last stored row already carries the question', () => {
		const storedWithQuestion = [
			...stored,
			{ id: 3, role: 'user', content: asked.content },
		];
		expect(
			withFailedSend( storedWithQuestion, [ asked, error ] )
		).toEqual( [ ...storedWithQuestion, error ] );
	} );
} );

describe( 'findStoredReply', () => {
	const rows = [
		{ id: 10, role: 'user', content: 'Question' },
		{ id: 11, role: 'assistant', content: 'Answer' },
		{ id: 12, role: 'user', content: 'Follow up' },
		{ id: 13, role: 'assistant', content: 'Follow up answer' },
	];

	describe( 'with userMessageId', () => {
		it( 'returns the first assistant row after the matched user message', () => {
			expect( findStoredReply( rows, 10, 0 ) ).toBe( rows[ 1 ] );
		} );

		it( 'returns the correct reply for a later user message', () => {
			expect( findStoredReply( rows, 12, 0 ) ).toBe( rows[ 3 ] );
		} );

		it( 'returns null when the user message id is not found', () => {
			expect( findStoredReply( rows, 99, 0 ) ).toBeNull();
		} );

		it( 'returns null when there is no assistant row after the user message', () => {
			const partial = [ { id: 10, role: 'user', content: 'Question' } ];
			expect( findStoredReply( partial, 10, 0 ) ).toBeNull();
		} );
	} );

	describe( 'without userMessageId (null)', () => {
		it( 'returns the last row when the list grew by at least 2 and it is an assistant row', () => {
			expect( findStoredReply( rows, null, rows.length - 2 ) ).toBe(
				rows[ rows.length - 1 ]
			);
		} );

		it( 'returns null when the list has not grown by 2', () => {
			expect( findStoredReply( rows, null, rows.length ) ).toBeNull();
		} );

		it( 'returns null when the last row is not an assistant row', () => {
			const userEnding = [
				...rows,
				{ id: 14, role: 'user', content: 'More' },
			];
			expect(
				findStoredReply( userEnding, null, rows.length - 1 )
			).toBeNull();
		} );
	} );
} );
