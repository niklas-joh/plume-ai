/**
 * @see src/shared/stream/readEventStream.js
 */
import apiFetch from '@wordpress/api-fetch';
import {
	createSseParser,
	readEventStream,
} from '../../src/shared/stream/readEventStream';
import {
	frame,
	sseResponse,
	jsonResponse,
	TextEncoder,
} from './helpers/sseResponse';

async function collect( options = {} ) {
	const events = [];
	for await ( const event of readEventStream( {
		path: '/plume/v1/conversations/3/messages',
		data: { content: 'Hi' },
		...options,
	} ) ) {
		events.push( event );
	}
	return events;
}

describe( 'createSseParser', () => {
	it( 'handles frame boundaries anywhere, CRLF, multi-line data and comments', () => {
		const parser = createSseParser();
		const text =
			': padding\r\n\r\nid: 1\r\nevent: a\r\ndata: {"x":\r\ndata: 1}\r\n\r\n: ping\n\nevent: b\ndata: 2\n\n';
		const frames = [];
		for ( const ch of text ) {
			frames.push( ...parser.push( ch ) );
		}
		expect( frames ).toEqual( [
			{ event: 'a', data: '{"x":\n1}', id: '1' },
			{ event: 'b', data: '2', id: null },
		] );
	} );
} );

describe( 'readEventStream', () => {
	beforeEach( () => apiFetch.mockReset() );

	describe( 'an expired nonce', () => {
		const expired = () =>
			jsonResponse( 403, {
				code: 'rest_cookie_invalid_nonce',
				message: 'Cookie check failed',
				data: { status: 403 },
			} );

		beforeEach( () => {
			apiFetch.nonceEndpoint =
				'/wp-admin/admin-ajax.php?action=rest-nonce';
			apiFetch.nonceMiddleware = { nonce: 'old' };
		} );
		afterEach( () => {
			delete apiFetch.nonceEndpoint;
			delete apiFetch.nonceMiddleware;
			delete window.fetch;
		} );

		it( 'is renewed and the request sent once more', async () => {
			window.fetch = jest.fn().mockResolvedValue( {
				ok: true,
				text: async () => 'fresh',
			} );
			apiFetch
				.mockRejectedValueOnce( expired() )
				.mockResolvedValue(
					sseResponse( [ frame( 'done', { content: 'ok' } ) ] )
				);

			const events = await collect();

			expect( events.map( ( e ) => e.type ) ).toEqual( [ 'done' ] );
			expect( apiFetch.nonceMiddleware.nonce ).toBe( 'fresh' );
			expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		} );

		it( 'is reported when it cannot be renewed', async () => {
			window.fetch = jest.fn().mockResolvedValue( { ok: false } );
			apiFetch.mockRejectedValue( expired() );

			await expect( collect() ).rejects.toMatchObject( {
				code: 'rest_cookie_invalid_nonce',
			} );
			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		} );
	} );

	it( 'sends the stream Accept header through apiFetch without parsing', async () => {
		apiFetch.mockResolvedValue(
			sseResponse( [ frame( 'done', { content: 'ok' } ) ] )
		);
		await collect();
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				method: 'POST',
				parse: false,
				headers: { Accept: 'text/event-stream' },
				data: { content: 'Hi' },
			} )
		);
	} );

	it( 'yields events up to done, across split chunks and split UTF-8', async () => {
		const bytes = new TextEncoder().encode(
			frame( 'text.delta', { delta: 'Café 😀' }, 2 )
		);
		apiFetch.mockResolvedValue(
			sseResponse( [
				': ' + ' '.repeat( 2048 ) + '\n\n',
				frame( 'run.open', { run_id: 'r1' } ).slice( 0, 10 ),
				frame( 'run.open', { run_id: 'r1' } ).slice( 10 ),
				bytes.slice( 0, 40 ),
				bytes.slice( 40 ),
				'garbage line\n\n',
				frame( 'done', { content: 'Café 😀', status: 'complete' }, 3 ),
				frame( 'text.delta', { delta: 'after done' }, 4 ),
			] )
		);
		const events = await collect();
		expect( events.map( ( e ) => e.type ) ).toEqual( [
			'run.open',
			'text.delta',
			'done',
		] );
		expect( events[ 1 ].data.delta ).toBe( 'Café 😀' );
	} );

	it( 'turns a JSON 2xx reply into one done', async () => {
		apiFetch.mockResolvedValue(
			jsonResponse( 201, { content: 'Plain JSON' } )
		);
		expect( await collect() ).toEqual( [
			{ type: 'done', data: { content: 'Plain JSON' }, id: null },
		] );
	} );

	it( 'throws a non-2xx reply in the shape apiFetch throws', async () => {
		const body = { code: 'not_registered', message: 'Connecting…' };
		apiFetch.mockRejectedValue( jsonResponse( 503, body ) );
		await expect( collect() ).rejects.toEqual( body );
	} );

	it( 'passes other failures through', async () => {
		const abort = new Error( 'Aborted' );
		abort.name = 'AbortError';
		apiFetch.mockRejectedValue( abort );
		await expect( collect() ).rejects.toBe( abort );
	} );

	it( 'throws a mid-stream error event in the REST error shape', async () => {
		apiFetch.mockResolvedValue(
			sseResponse( [
				frame( 'run.open', { run_id: 'r1' } ),
				frame( 'error', {
					code: 'rate_limit_exceeded',
					message: 'Out of credits.',
					http_status: 429,
					retry_after: 60,
				} ),
			] )
		);
		await expect( collect() ).rejects.toEqual( {
			code: 'rate_limit_exceeded',
			message: 'Out of credits.',
			data: { status: 429, retry_after: 60 },
		} );
	} );

	it( 'yields lost, never done, when the stream ends without a terminal event', async () => {
		apiFetch.mockResolvedValue(
			sseResponse( [
				frame( 'run.open', { run_id: 'r1' } ),
				frame( 'text.delta', { delta: 'Half' } ),
			] )
		);
		const events = await collect();
		expect( events.map( ( e ) => e.type ) ).toEqual( [
			'run.open',
			'text.delta',
			'lost',
		] );
	} );

	it( 'yields lost when the connection drops mid stream', async () => {
		const gates = [
			null,
			() => Promise.reject( new TypeError( 'network' ) ),
		];
		apiFetch.mockResolvedValue(
			sseResponse( [ frame( 'run.open', {} ), 'unused' ], { gates } )
		);

		const events = await collect();

		expect( events.map( ( e ) => e.type ) ).toEqual( [
			'run.open',
			'lost',
		] );
	} );

	it( 'still throws when the caller aborts mid stream', async () => {
		const controller = new AbortController();
		apiFetch.mockResolvedValue(
			sseResponse( [], { hold: true, signal: controller.signal } )
		);

		const reading = collect( { signal: controller.signal } );
		await Promise.resolve();
		controller.abort();

		await expect( reading ).rejects.toMatchObject( { name: 'AbortError' } );
	} );
} );
