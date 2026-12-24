/**
 * The "Write a post" starter: its pill, its price and what is sent.
 *
 * @see src/admin/components/Chat/ChatApp.jsx
 */
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import { frame, sseResponse } from './helpers/sseResponse';
import ChatApp from '../../src/admin/components/Chat/ChatApp';
import { resetContentGapsCache } from '../../src/shared/contentGaps';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);
// Choosing a post is the picker's own business; one click attaches it here.
jest.mock(
	'../../src/admin/components/Chat/ContextPicker',
	() =>
		( { onSelect } ) => (
			<button
				type="button"
				className="test-pick"
				onClick={ () => onSelect( { id: 9, title: 'Linen care' } ) }
			>
				pick
			</button>
		)
);

async function flush( times = 8 ) {
	for ( let i = 0; i < times; i++ ) {
		await Promise.resolve();
	}
}

describe( 'ChatApp, the Write a post starter', () => {
	let container;
	let root;
	let posted;
	let replies;

	beforeEach( () => {
		resetContentGapsCache();
		window.history.replaceState( {}, '', '/wp-admin/admin.php?page=plume' );
		window.plumeData = {
			defaultProvider: 'claude',
			canDraftPosts: '1',
			draftCredits: '10',
			connection: { usesPlume: true },
		};
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		posted = [];
		replies = [];
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( options ) => {
			if ( 'POST' === options.method ) {
				if ( options.path.endsWith( '/messages' ) ) {
					posted.push( options.data );
					const reply = replies.shift();
					return reply
						? reply()
						: Promise.resolve( { content: 'Done' } );
				}
				return Promise.resolve( { id: 3, title: 'New conversation' } );
			}
			return Promise.resolve( [] );
		} );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		delete window.plumeData;
	} );

	const mount = async () => {
		await act( async () => {
			root.render( <ChatApp /> );
			await flush();
		} );
	};

	const click = async ( el ) => {
		await act( async () => {
			el.click();
			await flush();
		} );
	};

	const button = ( text ) =>
		[
			...container.querySelectorAll( 'button, [role="menuitem"]' ),
		].find( ( el ) => el.textContent.trim() === text );

	const choose = async ( label ) => {
		if ( ! button( label ) ) {
			await click( button( 'Write' ) );
		}
		await click( button( label ) );
	};

	const pill = () =>
		container.querySelector( '.plume-composer__starter-pill' );

	const price = () => container.querySelector( '.plume-composer__price' );

	const send = () =>
		click( container.querySelector( '.plume-composer__send' ) );

	it( 'shows the pill and the fixed price, and sends the starter once', async () => {
		await mount();
		await choose( 'Write a post about a topic' );

		expect( pill().textContent ).toContain( 'Write a post' );
		expect( price().textContent ).toBe(
			'Fixed price, 10 credits for the draft.'
		);

		await send();
		expect( posted[ 0 ].starter ).toBe( 'write_post' );
		expect( posted[ 0 ].context_post_id ).toBe( 0 );
		expect( pill() ).toBeNull();
		expect( price() ).toBeNull();
	} );

	it( 'keeps the words and the starter when the provider is gone', async () => {
		window.plumeData.connection = {
			usesConnected: true,
			providerReady: true,
		};
		replies.push( () =>
			Promise.reject( { code: 'ai_client_unavailable', message: 'Gone' } )
		);
		await mount();
		await choose( 'Write a post about a topic' );
		const words = container.querySelector( 'textarea' ).value.trim();
		await send();

		expect( container.querySelector( 'textarea' ).value ).toBe( words );
		expect( pill() ).not.toBeNull();

		await send();
		expect( posted[ 1 ].starter ).toBe( 'write_post' );
	} );

	it( 'says what trying again costs when a connected provider goes while chat is on Plume credits', async () => {
		replies.push( () =>
			Promise.reject( {
				code: 'ai_client_unavailable',
				message: 'Gone. Trying again uses 10 Plume credits.',
			} )
		);
		await mount();
		await choose( 'Write a post about a topic' );
		await send();

		expect( container.textContent ).toContain(
			'Trying again uses 10 Plume credits.'
		);
		expect( container.textContent ).not.toContain(
			'Claude is not available through WordPress'
		);
		expect( button( 'Try again' ) ).toBeDefined();
	} );

	it( 'names no price when chat does not use Plume credits', async () => {
		window.plumeData.connection = { usesPlume: false };
		await mount();
		await choose( 'Turn my notes into a post' );

		expect( pill() ).not.toBeNull();
		expect( price() ).toBeNull();
	} );

	it( 'names no price when a connected provider writes the draft', async () => {
		window.plumeData.draftCredits = '0';
		await mount();
		await choose( 'Write a post about a topic' );

		expect( pill() ).not.toBeNull();
		expect( price() ).toBeNull();
	} );

	it( 'still sends a draft, and nothing else, when the service cannot reach the site', async () => {
		window.plumeData.connection = {
			usesPlume: true,
			problem: 'Your site cannot be reached.',
		};
		await mount();
		const sendButton = () =>
			container.querySelector( '.plume-composer__send' );

		await choose( 'Draft an outline' );
		expect( sendButton().disabled ).toBe( true );

		await choose( 'Write a post about a topic' );
		expect( sendButton().disabled ).toBe( false );
		await send();
		expect( posted[ 0 ].starter ).toBe( 'write_post' );
	} );

	it( 'does not report a connected provider limit as out of credits', async () => {
		window.plumeData.credits = { left: 40, limit: 100 };
		replies.push( () =>
			Promise.reject( {
				status: 429,
				code: 'prompt_client_error',
				message: 'The AI could not write this text.',
			} )
		);
		await mount();
		await choose( 'Write a post about a topic' );
		await send();

		expect( container.textContent ).toContain(
			'The AI could not write this text.'
		);
		expect( button( 'Try again' ) ).toBeDefined();
		expect( container.textContent ).toContain( '40' );
		expect( container.querySelector( '.plume-out-of-credits-banner' ) ).toBeNull();
	} );

	it( 'sends an ordinary message once the pill is removed', async () => {
		await mount();
		await choose( 'Write a post about a topic' );

		await click(
			container.querySelector( '[aria-label="Remove Write a post"]' )
		);
		expect( pill() ).toBeNull();

		await send();
		expect( posted[ 0 ] ).not.toHaveProperty( 'starter' );
	} );

	it( 'drops the pill when a post is added, and when the starter is chosen drops the post', async () => {
		await mount();
		await choose( 'Write a post about a topic' );
		await click( container.querySelector( '.plume-composer__add' ) );
		await click( container.querySelector( '.test-pick' ) );

		expect( pill() ).toBeNull();
		expect( container.textContent ).toContain( 'Linen care' );

		await choose( 'Write a post about a topic' );
		expect( pill() ).not.toBeNull();
		expect( container.textContent ).not.toContain( 'Linen care' );
	} );

	it( 'drops the pill when another starter is chosen', async () => {
		await mount();
		await choose( 'Write a post about a topic' );
		await choose( 'Draft an outline' );

		expect( pill() ).toBeNull();
	} );

	it( 'keeps the starter on Try again', async () => {
		replies.push( () => Promise.reject( { message: 'No luck' } ) );
		await mount();
		await choose( 'Write a post about a topic' );
		await send();

		expect( pill() ).toBeNull();
		await click( button( 'Try again' ) );

		expect( posted.map( ( data ) => data.starter ) ).toEqual( [
			'write_post',
			'write_post',
		] );
	} );

	it( 'does not offer to try again when a draft is not allowed', async () => {
		replies.push( () =>
			Promise.reject( {
				code: 'post_type_not_allowed',
				message: 'Not allowed here',
			} )
		);
		await mount();
		await choose( 'Write a post about a topic' );
		await send();

		expect( container.textContent ).toContain( 'Not allowed here' );
		expect( button( 'Try again' ) ).toBeUndefined();
	} );

	describe( 'from a Calendar link', () => {
		const DATE = '2026-12-24T09:00';

		beforeEach( () => {
			window.history.replaceState(
				{},
				'',
				`/wp-admin/admin.php?page=plume&plume_starter=write_post&schedule_at=${ encodeURIComponent(
					DATE
				) }`
			);
		} );

		const newPost = () =>
			Promise.resolve( {
				content: 'Here is a draft.',
				pending_plan: {
					id: 'abc12345',
					plan_type: 'create',
					title: 'Linen',
					content: 'Body',
					post_type: 'post',
				},
			} );

		const status = () =>
			container.querySelector( '#plume-draft-status' ).value;

		it( 'chooses the starter without sending, and dates the draft it produces', async () => {
			// A failed first try keeps the date for the second.
			replies.push(
				() => Promise.reject( { message: 'No luck' } ),
				newPost
			);
			await mount();

			expect( pill() ).not.toBeNull();
			expect( container.querySelector( 'textarea' ).value ).not.toBe( '' );
			expect( posted ).toHaveLength( 0 );

			await send();
			await click( button( 'Try again' ) );

			expect( status() ).toBe( 'future' );
			expect(
				container.querySelector( '#plume-draft-schedule' ).value
			).toBe( DATE );
		} );

		it( 'keeps the date when the reply is found again after a lost connection', async () => {
			jest.useFakeTimers();
			window.plumeData.streaming = {
				enabled: true,
				mode: 'auto',
				probe: false,
			};
			replies.push( () =>
				Promise.resolve(
					sseResponse( [
						frame( 'run.open', { run_id: 'r', user_message_id: 5 } ),
					] )
				)
			);
			const { pending_plan: plan } = await newPost();
			const answer = apiFetch.getMockImplementation();
			apiFetch.mockImplementation( ( options ) => {
				if ( 'POST' !== options.method && posted.length ) {
					if ( options.path.endsWith( '/pending-plan' ) ) {
						return Promise.resolve( { pending_plan: plan } );
					}
					if ( options.path.endsWith( '/messages' ) ) {
						return Promise.resolve( [
							{ id: 5, role: 'user', content: 'Write it' },
							{ id: 6, role: 'assistant', content: 'Done.' },
						] );
					}
				}
				return answer( options );
			} );
			try {
				await mount();
				await send();
				await act( async () => {
					jest.advanceTimersByTime( 5000 );
					await flush( 30 );
				} );

				expect( status() ).toBe( 'future' );
			} finally {
				jest.useRealTimers();
			}
		} );

		it( 'gives no date to a draft asked for after the pill was removed', async () => {
			// The new chat is on screen before a real reply arrives.
			let answer;
			replies.push(
				() => new Promise( ( resolve ) => ( answer = resolve ) )
			);
			await mount();
			await click(
				container.querySelector( '[aria-label="Remove Write a post"]' )
			);
			await send();
			await act( async () => {
				answer( await newPost() );
				await flush();
			} );

			expect( status() ).toBe( 'draft' );
		} );
	} );

	it( 'offers no writing rows when a post may not be drafted', async () => {
		window.plumeData.canDraftPosts = '';
		await mount();
		await click( button( 'Write' ) );

		expect( button( 'Write a post about a topic' ) ).toBeUndefined();
		expect( button( 'Turn my notes into a post' ) ).toBeUndefined();
		expect( button( 'Draft an outline' ) ).toBeDefined();
	} );
} );
