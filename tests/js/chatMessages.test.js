/**
 * Unit tests for the pure message helpers in chatMessages.js.
 *
 * @see src/admin/components/Chat/chatMessages.js
 */
import {
	withFailedSend,
	findStoredSend,
	newRequestId,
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

describe( 'findStoredSend', () => {
	const rows = [
		{ id: 10, role: 'user', content: 'Question', request_id: 'first-send' },
		{ id: 11, role: 'assistant', content: 'Answer' },
		{ id: 12, role: 'user', content: 'Follow up', request_id: 'follow-up' },
		{ id: 13, role: 'user', content: 'Another', request_id: 'another-one' },
		{ id: 14, role: 'assistant', content: 'Its answer' },
	];

	it( 'finds the question by its id and the answer after it', () => {
		expect( findStoredSend( rows, 'first-send' ) ).toEqual( {
			asked: true,
			reply: rows[ 1 ],
		} );
	} );

	it( 'does not take the answer to a later question', () => {
		expect( findStoredSend( rows, 'follow-up' ) ).toEqual( {
			asked: true,
			reply: null,
		} );
	} );

	it( 'says when the question is not stored', () => {
		expect( findStoredSend( rows, 'never-sent' ) ).toEqual( {
			asked: false,
			reply: null,
		} );
	} );
} );

describe( 'newRequestId', () => {
	it( 'gives a different id the server accepts, without crypto.randomUUID', () => {
		const first = newRequestId();
		expect( first ).toMatch( /^[A-Za-z0-9-]{8,64}$/ );
		expect( newRequestId() ).not.toBe( first );
	} );
} );
