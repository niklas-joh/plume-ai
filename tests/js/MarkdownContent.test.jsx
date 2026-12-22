/**
 * Unit tests for MarkdownContent, including the restricted mode used for short
 * model replies in the block toolbar.
 *
 * @see src/shared/MarkdownContent.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import MarkdownContent from '../../src/shared/MarkdownContent';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

const TAGS = [ 'p', 'strong', 'em', 'ul', 'ol', 'li', 'code', 'a', 'br' ];

const PHONE_REPLY =
	'I can shorten your text, but I need clarification on a couple of points:\n\n1. **Which post are you editing?** I do not have access to your posts.\n2. **What picture would you like to add?** I cannot add images.';

describe( 'MarkdownContent', () => {
	let container;
	let root;

	const render = async ( props ) => {
		await act( async () => {
			root.render( <MarkdownContent { ...props } /> );
		} );
		return container.firstElementChild;
	};

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		document.body.removeChild( container );
	} );

	it( 'renders the phone clarification reply as a list with bold text', async () => {
		const el = await render( { content: PHONE_REPLY, allowedTags: TAGS } );
		expect( el.querySelectorAll( 'ol > li' ) ).toHaveLength( 2 );
		expect( el.querySelectorAll( 'li strong' ) ).toHaveLength( 2 );
		expect( el.textContent ).not.toContain( '**' );
	} );

	it( 'removes every hostile construct in restricted mode', async () => {
		const hostile =
			'Hi <script>alert(1)</script><img src=x onerror=alert(2)><svg onload=alert(3)><circle/></svg>' +
			'<style>body{display:none}</style><p style="color:red" class="x">Styled</p>' +
			'[click](javascript:alert(4)) [ok](https://example.test "t")';
		const el = await render( { content: hostile, allowedTags: TAGS } );
		expect( el.querySelector( 'script, img, svg, style' ) ).toBeNull();
		expect( el.innerHTML ).not.toMatch(
			/onerror|onload|style=|class=|javascript:/i
		);
		const links = Array.from( el.querySelectorAll( 'a' ) );
		links.forEach( ( a ) => {
			expect( a.getAttribute( 'rel' ) ).toBe( 'noopener noreferrer' );
			expect( a.hasAttribute( 'target' ) ).toBe( false );
		} );
		expect( links.map( ( a ) => a.getAttribute( 'href' ) ) ).toContain(
			'https://example.test'
		);
	} );

	it( 'strips target, src and srcset even when the tag is allowed', async () => {
		const el = await render( {
			content: '<a href="https://e.test" target="_blank">x</a>',
			allowedTags: TAGS,
		} );
		expect( el.querySelector( 'a' ).hasAttribute( 'target' ) ).toBe(
			false
		);
	} );

	it.each( [ [ undefined ], [ [] ] ] )(
		'keeps what Markdown produces when allowedTags is %p',
		async ( allowedTags ) => {
			const el = await render( {
				content:
					'## Title\n\n| a |\n|---|\n| b |\n\n3. three\n4. four\n\n[ok](https://example.test "t")',
				allowedTags,
			} );
			expect( el.querySelector( 'h2' ) ).not.toBeNull();
			expect( el.querySelector( 'table td' ) ).not.toBeNull();
			expect( el.querySelector( 'ol' ).getAttribute( 'start' ) ).toBe(
				'3'
			);
			expect( el.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
				'https://example.test'
			);
		}
	);

	it.each( [
		'<input type="image" src="https://elsewhere.test/a.png">',
		'<table background="https://elsewhere.test/a.png"><tbody><tr><td background="https://elsewhere.test/b.png">x</td></tr></tbody></table>',
		'![alt](https://elsewhere.test/a.png)',
		'<video poster="https://elsewhere.test/a.png"></video>',
		'<div style="background:url(https://elsewhere.test/a.png)">x</div>',
	] )(
		'never renders something that loads an address: %s',
		async ( content ) => {
			const el = await render( { content } );
			expect( el.innerHTML ).not.toContain( 'elsewhere.test' );
		}
	);
} );
