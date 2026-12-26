/**
 * Unit tests for the sample page first screen.
 *
 * @see src/admin/home/SampleScreen.jsx
 */
import React, { act } from 'react';
import SampleScreen, { nextStep } from '../../src/admin/home/SampleScreen';
import { isGoodSample } from '../../src/admin/components/Design/SampleFrame';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock( '@wordpress/components', () =>
	jest.requireActual( './__mocks__/components' )
);

jest.mock( '../../src/admin/home/ConnectScreen', () => () => (
	<p>connection card</p>
) );

const PAGE =
	'<meta name="plume-sample" content="1">' +
	'<h1 class="wp-block-heading">Good coffee</h1>';

/**
 * A document that reports styles, as a loaded frame's does.
 *
 * @param {string} body        Markup.
 * @param {number} scrollWidth Width the page takes up.
 * @return {Document} The document.
 */
function framed( body, scrollWidth = 0 ) {
	const holder = document.createElement( 'iframe' );
	document.body.appendChild( holder );
	const doc = holder.contentDocument;
	doc.body.innerHTML = body;
	Object.defineProperty( doc.documentElement, 'scrollWidth', {
		value: scrollWidth,
	} );
	return doc;
}

describe( 'nextStep', () => {
	it( 'says to choose when the plan has paid credits or refuses managed credits', () => {
		expect( nextStep( { paidPlan: true, freeCredits: 50 } ) ).toBe(
			'Next, you choose how Plume connects.'
		);
		expect( nextStep( { creditsRefused: true, freeCredits: 50 } ) ).toBe(
			'Next, you choose how Plume connects.'
		);
	} );

	it( 'names both options when a connection choice is offered', () => {
		expect( nextStep( { hasAiClient: true, freeCredits: 50 } ) ).toBe(
			'Next, you choose how Plume connects: 50 free credits a month, or your own Claude account.'
		);
	} );

	it( 'names only Plume credits when no connection choice is offered', () => {
		expect( nextStep( { freeCredits: 50 } ) ).toBe(
			'Next, you connect Plume and get 50 free credits a month.'
		);
	} );
} );

describe( 'isGoodSample', () => {
	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'accepts the sample with its heading in view', () => {
		expect( isGoodSample( framed( PAGE, 1200 ), 1200 ) ).toBe( true );
	} );

	it( 'refuses a frame it cannot read, or one that holds another page', () => {
		expect( isGoodSample( null, 1200 ) ).toBe( false );
		expect(
			isGoodSample( framed( '<h1 class="wp-block-heading">Log in</h1>' ), 1200 )
		).toBe( false );
	} );

	it( 'refuses a page wider than its window', () => {
		expect( isGoodSample( framed( PAGE, 1300 ), 1200 ) ).toBe( false );
	} );

	it( 'judges the words of the page, not a heading in the theme header', () => {
		const header = '<h2 class="wp-block-heading">Harbour Lane</h2>';
		const doc = framed(
			`${ header }<div class="entry-content" style="opacity:0">${ PAGE }</div>`
		);

		expect( isGoodSample( doc, 1200 ) ).toBe( false );
	} );

	it.each( [
		'display:none',
		'visibility:hidden',
		'opacity:0',
	] )( 'refuses a page whose theme keeps the words hidden (%s)', ( style ) => {
		const doc = framed( `<div style="${ style }">${ PAGE }</div>` );

		expect( isGoodSample( doc, 1200 ) ).toBe( false );
	} );
} );

describe( 'SampleScreen', () => {
	const LOOKS = [ 'clear', 'editorial', 'bold' ];
	const samplesFor = ( looks ) =>
		looks.map( ( look ) => ( {
			look,
			url: `/?plume_sample=${ look }&_wpnonce=abc`,
		} ) );
	let container;
	let root;
	let sizes;
	mountRoot( ( view ) => ( { container, root } = view ) );

	const show = ( looks = LOOKS ) => {
		window.plumeData = {
			samples: samplesFor( looks ),
			connection: { canChoose: true, freeCredits: 100 },
		};
		act( () => {
			root.render( <SampleScreen /> );
		} );
	};

	beforeEach( () => {
		sizes = [
			jest
				.spyOn( window.HTMLElement.prototype, 'clientWidth', 'get' )
				.mockReturnValue( 300 ),
			jest
				.spyOn( window.HTMLElement.prototype, 'clientHeight', 'get' )
				.mockReturnValue( 100 ),
		];
	} );

	afterEach( () => {
		sizes.forEach( ( size ) => size.mockRestore() );
		jest.useRealTimers();
		delete window.plumeData;
	} );

	const frames = () => [ ...container.querySelectorAll( 'iframe' ) ];
	const names = () =>
		[ ...container.querySelectorAll( '.plume-sample__name' ) ].map(
			( name ) => name.textContent
		);
	const load = ( frame, body = PAGE ) => {
		const doc = framed( body );
		Object.defineProperty( frame, 'contentDocument', { value: doc } );
		act( () => {
			frame.dispatchEvent( new window.Event( 'load' ) );
		} );
	};
	const link = ( text ) =>
		new URL(
			[ ...container.querySelectorAll( 'a' ) ].find(
				( a ) => a.textContent === text
			).href
		).searchParams;

	it( 'draws the sample in each design, in frames that run no script', () => {
		show();
		frames().forEach( ( frame ) => load( frame ) );

		expect( names() ).toEqual( [ 'Clear', 'Editorial', 'Bold' ] );
		expect( frames().map( ( frame ) => frame.title ) ).toEqual( [
			'Sample page in the Clear design',
			'Sample page in the Editorial design',
			'Sample page in the Bold design',
		] );
		frames().forEach( ( frame ) =>
			expect( frame.getAttribute( 'sandbox' ) ).toBe(
				'allow-same-origin'
			)
		);
		expect( container.textContent ).toContain(
			'Plume has sent nothing and saved nothing.'
		);
		expect( container.textContent ).toContain(
			'You can choose the design when Plume makes your page'
		);
	} );

	it( 'says it is drawing until every sample can be seen', () => {
		show();
		const status = () =>
			container.querySelector( '[role="status"]' ).textContent;
		const [ first, ...others ] = frames();
		load( first );

		expect( status() ).toBe( 'Drawing your sample pages…' );

		others.forEach( ( frame ) => load( frame ) );

		expect( status() ).toBe( '' );
	} );

	it( 'makes a card a stop for the keyboard only when there is more to see', () => {
		show( [ 'clear' ] );
		const region = () => container.querySelector( '[role="region"]' );

		expect( region().hasAttribute( 'tabindex' ) ).toBe( false );

		load( frames()[ 0 ] );

		expect( region().getAttribute( 'tabindex' ) ).toBe( '0' );
		expect( region().getAttribute( 'aria-label' ) ).toBe(
			'Sample page, scroll to see more'
		);
	} );

	it( 'shows one sample without a look name', () => {
		show( [ 'clear' ] );
		load( frames()[ 0 ] );

		expect( names() ).toEqual( [] );
		expect( container.textContent ).toContain( 'A sample home page' );
		expect( container.textContent ).not.toContain( 'choose the design' );
	} );

	it( 'leads to the connection choice, keeping what the person wants to do', () => {
		show();
		const page = link( 'Make one about my business' );
		const post = link( 'I want to write a post first' );

		expect( page.get( 'connect' ) ).toBe( '1' );
		expect( page.get( 'plume_prompt' ) ).toBe(
			'Make a home page for my business.'
		);
		expect( post.get( 'connect' ) ).toBe( '1' );
		expect( post.get( 'plume_starter' ) ).toBe( 'write_post' );
	} );

	it( "lays the samples out as a phone sees them in a phone's window", () => {
		window.matchMedia = () => ( {
			matches: true,
			addEventListener() {},
			removeEventListener() {},
		} );
		show();

		expect( frames().map( ( frame ) => frame.style.width ) ).toEqual( [
			'390px',
			'390px',
			'390px',
		] );
		delete window.matchMedia;
	} );

	it( 'leaves out a look that cannot be shown', () => {
		show();
		load( frames()[ 1 ], '<p>Please log in.</p>' );

		expect( names() ).toEqual( [ 'Clear', 'Bold' ] );
		expect( container.textContent ).not.toContain( 'connection card' );
	} );

	it( 'shows the connection card when no frame holds a good sample', () => {
		show();
		frames().forEach( ( frame ) => load( frame, '<p>Please log in.</p>' ) );

		expect( container.textContent ).toBe( 'connection card' );
	} );

	it( 'keeps the samples that arrived and drops the ones that never do', () => {
		jest.useFakeTimers();
		show();
		load( frames()[ 0 ] );

		act( () => {
			jest.advanceTimersByTime( 20000 );
		} );

		expect( frames() ).toHaveLength( 1 );
		expect( container.textContent ).not.toContain( 'connection card' );
	} );

	it( 'shows the connection card when no sample ever arrives', () => {
		jest.useFakeTimers();
		show();

		act( () => {
			jest.advanceTimersByTime( 20000 );
		} );

		expect( container.textContent ).toBe( 'connection card' );
	} );
} );
