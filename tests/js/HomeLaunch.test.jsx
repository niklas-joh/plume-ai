/**
 * The chat home: starters, links, the lines and notices around the box, and
 * the screen while chat is off.
 *
 * @see src/admin/home/HomeLaunch.jsx
 * @see src/admin/components/Chat/ChatApp.jsx
 */
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import ChatApp from '../../src/admin/components/Chat/ChatApp';
import CreditsBadge from '../../src/admin/home/CreditsBadge';
import { resetContentGapsCache } from '../../src/shared/contentGaps';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );
jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

const USAGE = '/wp-admin/admin.php?page=plume-settings&tab=usage';
const GAPS = {
	scope: 'site',
	total: 5,
	gaps: {
		seo_fields: {
			count: 2,
			screen: 'seo',
			first_post: {
				id: 42,
				type: 'post',
				title: 'Spring ideas',
				edit_url: '/wp-admin/post.php?post=42&action=edit',
			},
		},
	},
};

async function flush( times = 8 ) {
	for ( let i = 0; i < times; i++ ) {
		await Promise.resolve();
	}
}

describe( 'the chat home', () => {
	let container;
	let root;
	let routes;
	let posted;

	beforeEach( () => {
		resetContentGapsCache();
		window.history.replaceState( {}, '', '/wp-admin/admin.php?page=plume' );
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		window.plumeData = {
			defaultProvider: 'claude',
			flowUrls: { seo: '/wp-admin/admin.php?page=plume-seo' },
			links: {},
			connection: { usesPlume: true },
			canDraftPosts: '1',
		};
		posted = [];
		routes = {
			'/plume/v1/content-gaps': () => Promise.resolve( GAPS ),
			'/plume/v1/conversations': ( { method } ) =>
				Promise.resolve(
					'POST' === method ? { id: 1, title: 'New' } : []
				),
			'/plume/v1/conversations/1/messages': ( { data } ) => {
				posted.push( data );
				return Promise.resolve( { content: 'Done.', credits: 3 } );
			},
		};
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( options ) =>
			routes[ options.path ]
				? routes[ options.path ]( options )
				: Promise.resolve( [] )
		);
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
		delete window.plumeData;
		jest.useRealTimers();
	} );

	const mount = () =>
		act( async () => {
			root.render( <ChatApp /> );
			await flush();
		} );

	const click = ( element ) =>
		act( async () => {
			element.click();
			await flush();
		} );

	const byText = ( selector, text ) =>
		[ ...container.querySelectorAll( selector ) ].find(
			( el ) => el.textContent === text
		);
	const chip = ( label ) => byText( '.plume-home-chip', label );
	const rows = () =>
		[ ...container.querySelectorAll( '[role="menuitem"]' ) ].map(
			( el ) => el.textContent
		);
	const row = ( label ) => byText( '[role="menuitem"]', label );
	const box = () => container.querySelector( '.plume-composer__input' );
	const send = () => container.querySelector( '[aria-label="Send (Enter)"]' );
	const pill = () =>
		container.querySelector( '.plume-composer__attachment-pill' );

	const type = ( text ) =>
		act( async () => {
			Object.getOwnPropertyDescriptor(
				window.HTMLTextAreaElement.prototype,
				'value'
			).set.call( box(), text );
			box().dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );

	// The picker searches 300 ms after the last keystroke.
	const pickPost = async ( title ) => {
		routes[ '/plume/v1/search-posts?q=li' ] = () =>
			Promise.resolve( [ { id: 7, title, type_label: 'Post' } ] );
		jest.useFakeTimers();
		const input = container.querySelector( '.plume-context-picker__input' );
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set.call( input, 'li' );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await act( async () => {
			jest.advanceTimersByTime( 300 );
			await flush();
		} );
		jest.useRealTimers();
		await click( container.querySelector( '.plume-context-picker__item' ) );
	};

	it( 'keeps the lists closed until asked, and opens one at a time', async () => {
		await mount();
		expect( rows() ).toEqual( [] );
		expect( chip( 'Write' ).getAttribute( 'aria-expanded' ) ).toBe(
			'false'
		);

		await click( chip( 'Write' ) );
		expect( rows() ).toEqual( [
			'Write a post about a topic',
			'Draft an outline',
			'Turn my notes into a post',
		] );

		await click( chip( 'Improve' ) );
		expect( rows() ).toContain( 'Shorten a post' );
		expect( rows() ).not.toContain( 'Draft an outline' );
		expect( chip( 'Write' ).getAttribute( 'aria-expanded' ) ).toBe(
			'false'
		);

		await click( chip( 'Improve' ) );
		expect( rows() ).toEqual( [] );
	} );

	it( 'fills the box from a starter and sends nothing', async () => {
		await mount();
		await click( chip( 'Write' ) );
		await click( row( 'Draft an outline' ) );

		expect( box().value ).toBe( 'Draft an outline for a post about ' );
		expect( document.activeElement ).toBe( box() );
		expect( posted ).toHaveLength( 0 );
	} );

	it( 'asks for the post first when a starter is about one', async () => {
		await mount();
		await click( chip( 'Improve' ) );
		await click( row( 'Shorten a post' ) );

		expect( box().value ).toBe( '' );
		await pickPost( 'Linen care' );

		expect( box().value ).toBe( 'Shorten this post.' );
		expect( pill().textContent ).toContain( 'Linen care' );
		expect( posted ).toHaveLength( 0 );
	} );

	it( 'brings the post that lacks SEO details and sends it with the message', async () => {
		await mount();
		await click( chip( 'Check' ) );
		await click( row( 'Write SEO details for “Spring ideas”' ) );

		expect( pill().textContent ).toContain( 'Spring ideas' );
		expect( posted ).toHaveLength( 0 );
		await click( send() );

		expect( posted ).toHaveLength( 1 );
		expect( posted[ 0 ].context_post_id ).toBe( 42 );
		expect( posted[ 0 ].content ).toBe(
			'Write an SEO title and meta description for this post.'
		);
	} );

	it( 'opens writing by itself on a site with no posts', async () => {
		routes[ '/plume/v1/content-gaps' ] = () =>
			Promise.resolve( { ...GAPS, total: 0, gaps: {} } );
		await mount();

		expect( rows() ).toContain( 'Write a post about a topic' );
		expect( chip( 'Improve' ) ).toBeDefined();
		expect( container.querySelector( '.plume-home-recent' ) ).toBeNull();

		await click( container.querySelector( '.plume-composer__add' ) );
		expect( container.textContent ).toContain( 'There are no posts yet.' );
	} );

	it( 'lists three recent chats and leads to the rest', async () => {
		routes[ '/plume/v1/conversations' ] = () =>
			Promise.resolve(
				[ 1, 2, 3, 4 ].map( ( id ) => ( {
					id,
					title: `Chat ${ id }`,
				} ) )
			);
		await mount();

		expect(
			container.querySelectorAll( '.plume-home-recent__chat' )
		).toHaveLength( 3 );
		await click( byText( 'button', 'All chats' ) );
		expect(
			container.querySelector( '[role="dialog"]' ).textContent
		).toContain( 'Chat 4' );
	} );

	it( 'shows no links row and no notice when there is nothing to link', async () => {
		window.plumeData.links = { generator: '', extra: [], notice: null };
		await mount();

		expect( container.querySelector( '.plume-home-links' ) ).toBeNull();
		expect( container.querySelector( '.plume-home-waiting' ) ).toBeNull();
	} );

	const linkTexts = () =>
		[ ...container.querySelectorAll( '.plume-home-links a' ) ].map(
			( el ) => el.textContent
		);

	it( "makes an add-on's card one link under the starters, its picture decorative", async () => {
		window.plumeData.links = {
			card: {
				title: 'Set up my new site',
				text: 'Answer a few questions.',
				url: '/wp-admin/admin.php?page=plume-site-setup',
				image: '/wp-content/plugins/plume-pro/assets/setup.webp',
			},
		};
		await mount();

		const card = container.querySelector(
			'.plume-home-starters + a.plume-home-card'
		);
		expect( card.getAttribute( 'href' ) ).toBe(
			window.plumeData.links.card.url
		);
		expect( card.textContent ).toBe(
			'Set up my new siteAnswer a few questions.'
		);
		expect( card.querySelector( 'img' ).getAttribute( 'alt' ) ).toBe( '' );
	} );

	it( "makes an add-on's row with an address a link to that screen", async () => {
		const url = '/wp-admin/admin.php?page=plume-site-check';
		window.plumeData.links = {
			starters: [ { list: 'check', label: 'Find dead links', url } ],
		};
		await mount();
		await click( chip( 'Check' ) );

		expect( row( 'Find dead links' ).getAttribute( 'href' ) ).toBe( url );
	} );

	it( 'shows a card without a picture, and none that no add-on filled', async () => {
		window.plumeData.links = {
			card: {
				title: 'Title',
				text: 'Text',
				url: '/wp-admin/',
				image: '',
			},
		};
		await mount();

		expect( container.querySelector( '.plume-home-card' ) ).not.toBeNull();
		expect( container.querySelector( '.plume-home-card img' ) ).toBeNull();

		window.plumeData.links = { card: null };
		await mount();

		expect( container.querySelector( '.plume-home-card' ) ).toBeNull();
	} );

	it( 'leaves no empty line under a card that only has a title', async () => {
		window.plumeData.links = {
			card: { title: 'Title', text: '', url: '/wp-admin/', image: '' },
		};
		await mount();

		expect(
			container.querySelector( '.plume-home-card__words' ).children
		).toHaveLength( 1 );
	} );

	it( "shows an add-on's links in the same row, and its notice", async () => {
		window.plumeData.links = {
			extra: [
				{ label: 'One', url: '/one' },
				{ label: '<b>Two</b>', url: 'https://example.test/two' },
			],
			notice: { text: '3 things <em>wait</em>', url: '/waiting' },
		};
		await mount();

		expect( linkTexts() ).toEqual( [ 'One', '<b>Two</b>' ] );
		const notice = container.querySelector( '.plume-home-waiting' );
		expect( notice.textContent ).toBe( '3 things <em>wait</em>' );
		expect( notice.getAttribute( 'href' ) ).toBe( '/waiting' );
	} );

	it( 'leaves out unsafe links and adds at most four', async () => {
		window.plumeData.links = {
			extra: [
				{ label: 'Script', url: 'javascript:alert(1)' },
				{ label: 'Elsewhere', url: '//evil.test' },
				...[ 1, 2, 3, 4, 5 ].map( ( n ) => ( {
					label: `Link ${ n }`,
					url: `/link-${ n }`,
				} ) ),
			],
			notice: { text: 'Look', url: 'javascript:alert(1)' },
		};
		await mount();

		expect( linkTexts() ).toEqual( [
			'Link 1',
			'Link 2',
			'Link 3',
			'Link 4',
		] );
		expect( container.querySelector( '.plume-home-waiting' ) ).toBeNull();
	} );

	it.each( [
		[ true, true ],
		[ true, false ],
		[ false, true ],
	] )(
		'says chat spends credits only when it does despite a key (%s, %s)',
		async ( usesPlume, hasOwnKey ) => {
			window.plumeData.connection = { usesPlume, hasOwnKey };
			window.plumeData.settingsUrl = '/settings';
			await mount();

			const note = container.querySelector( '.plume-home-note' );
			if ( usesPlume && hasOwnKey ) {
				expect( note.textContent ).toContain(
					'Chat uses Plume credits.'
				);
				expect( note.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
					'/settings'
				);
			} else {
				expect( note ).toBeNull();
			}
		}
	);

	it( 'takes what a reply cost off the badge', async () => {
		window.plumeData.credits = { left: 64, limit: 100 };
		await mount();
		await type( 'Hi' );
		await click( send() );

		expect(
			container.querySelector( '.plume-home-badge' ).textContent
		).toBe( '61 of 100 credits left' );
	} );

	it( 'says why when the credits are gone and lets the service answer', async () => {
		window.plumeData.credits = { left: 0, limit: 100 };
		await mount();
		await type( 'Hi' );

		expect(
			container.querySelector( '.plume-out-of-credits-banner' )
		).not.toBeNull();
		expect( send().disabled ).toBe( false );
		expect( box().disabled ).toBe( false );
	} );

	it( 'offers another try when the service cannot reach the site', async () => {
		window.plumeData.connection = {
			usesPlume: true,
			canChoose: true,
			problem: 'Plume could not reach this site.',
		};
		routes[ '/plume/v1/connection' ] = ( options ) => {
			posted.push( options.data );
			return Promise.resolve( {
				status: 'unreachable',
				message: 'Still blocked by a login wall.',
			} );
		};
		await mount();
		await type( 'Hi' );
		expect( send().disabled ).toBe( true );
		expect( container.textContent ).toContain(
			'Plume could not reach this site.'
		);

		await click( byText( 'button', 'Try again' ) );

		expect( posted ).toEqual( [ { route: 'managed' } ] );
		expect( container.textContent ).toContain(
			'Still blocked by a login wall.'
		);
	} );

	it( 'gives no retry to someone who cannot connect the site', async () => {
		window.plumeData.connection = {
			usesPlume: true,
			canChoose: false,
			problem: 'Plume could not reach this site.',
		};
		await mount();

		expect( byText( 'button', 'Try again' ) ).toBeUndefined();
	} );

	it( 'shows the region message with the way to Settings', async () => {
		window.plumeData.connection = {
			usesPlume: true,
			regionBlocked: true,
			regionMessage: 'Not available in this region.',
		};
		window.plumeData.settingsUrl = '/settings';
		await mount();

		const notice = container.querySelector( '[role="alert"]' );
		expect( notice.textContent ).toContain(
			'Not available in this region.'
		);
		expect( notice.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'/settings'
		);
		expect( byText( 'button', 'Try again' ) ).toBeUndefined();
	} );

	it( 'asks for nothing while chat is off', async () => {
		window.plumeData.chatEnabled = false;
		window.plumeData.settingsUrl =
			'/wp-admin/admin.php?page=plume-settings';
		window.plumeData.links = {
			extra: [ { label: 'Extra', url: '/extra' } ],
		};
		await mount();

		expect( container.textContent ).toContain( 'Chat is turned off.' );
		expect( box() ).toBeNull();
		expect( apiFetch ).not.toHaveBeenCalled();
		expect(
			[ ...container.querySelectorAll( 'a' ) ].map( ( el ) =>
				el.getAttribute( 'href' )
			)
		).toEqual( [
			'/wp-admin/admin.php?page=plume-settings&tab=features',
			'/extra',
		] );
	} );
} );

describe( 'CreditsBadge', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		root = createRoot( container );
	} );

	afterEach( () => act( () => root.unmount() ) );

	const render = ( props ) =>
		act( () => {
			root.render(
				<CreditsBadge
					credits={ { left: 64, limit: 100 } }
					{ ...props }
				/>
			);
		} );
	const link = () => container.querySelector( 'a' )?.getAttribute( 'href' );

	it( 'takes an administrator on the free plan to the plans', () => {
		render( { usageUrl: USAGE, isPaid: false } );
		expect( link() ).toBe( `${ USAGE }#plume-plan` );
	} );

	it( 'takes an administrator on a paid plan to usage', () => {
		render( { usageUrl: USAGE, isPaid: true } );
		expect( link() ).toBe( USAGE );
	} );

	it( 'is plain text for anyone else', () => {
		render( { usageUrl: '' } );
		expect( link() ).toBeUndefined();
		expect( container.textContent ).toBe( '64 of 100 credits left' );
	} );

	it( 'is absent without credits to count', () => {
		render( { credits: null } );
		expect( container.textContent ).toBe( '' );
	} );
} );
