/**
 * Unit tests for GeneratorWizard's error handling.
 *
 * @see src/generator/components/GeneratorWizard.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import GeneratorWizard from '../../src/generator/components/GeneratorWizard';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

/**
 * Types a title and clicks Generate.
 *
 * @param {HTMLElement} container Rendered wizard root.
 */
async function submitBrief( container ) {
	const titleInput = container.querySelector( 'input' );
	const setter = Object.getOwnPropertyDescriptor(
		window.HTMLInputElement.prototype,
		'value'
	).set;
	await act( async () => {
		setter.call( titleInput, 'Ten tips for better sleep' );
		titleInput.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
	const generateButton = Array.from(
		container.querySelectorAll( 'button' )
	).find( ( b ) => b.textContent.includes( 'Generate Post' ) );
	await act( async () => {
		generateButton.click();
	} );
}

const LOW = {
	percent_used: 85,
	is_low: true,
	reset_at: '2026-12-01T00:00:00Z',
};

describe( 'GeneratorWizard — error handling', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		global.window.plumeData = {
			websiteUrl: 'https://wpaimind.com',
			settingsUrl: '',
		};
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
		delete global.window.plumeData;
		window.sessionStorage.clear();
	} );

	it( 'shows the server error text sent in the `error` field', async () => {
		// The shape /plume/v1/generate really sends on failure.
		apiFetch.mockRejectedValue( {
			error: 'No API key configured for Claude.',
		} );

		await act( async () => {
			root.render( <GeneratorWizard /> );
		} );
		await submitBrief( container );

		expect( container.textContent ).toContain(
			'No API key configured for Claude.'
		);
		expect( container.textContent ).not.toContain(
			'Generation failed. Please try again.'
		);
		const [ [ request ] ] = apiFetch.mock.calls;
		expect( request.data ).toEqual(
			expect.objectContaining( {
				title: 'Ten tips for better sleep',
				surface: 'admin_generator',
			} )
		);
	} );

	it( 'shows the out-of-credits notice when credits are exhausted', async () => {
		apiFetch.mockRejectedValue( {
			error: 'Monthly usage limit reached.',
			message: 'Monthly usage limit reached.',
			code: 'rate_limit_exceeded',
		} );

		await act( async () => {
			root.render( <GeneratorWizard /> );
		} );
		await submitBrief( container );

		expect(
			container.querySelector( '.plume-out-of-credits-banner' )
		).not.toBeNull();
	} );

	it( 'falls back to a generic message when the server sends none', async () => {
		apiFetch.mockRejectedValue( {} );

		await act( async () => {
			root.render( <GeneratorWizard /> );
		} );
		await submitBrief( container );

		expect( container.textContent ).toContain(
			'Generation failed. Please try again.'
		);
	} );

	it( 'shows one h1 and no inline styles on the brief and generating steps', async () => {
		// Never resolves: leaves the wizard on the generating step.
		apiFetch.mockReturnValue( new Promise( () => {} ) );

		await act( async () => {
			root.render( <GeneratorWizard /> );
		} );
		expect( container.querySelectorAll( 'h1' ) ).toHaveLength( 1 );
		expect( container.querySelectorAll( '[style]' ) ).toHaveLength( 0 );

		await submitBrief( container );
		expect(
			container.querySelector( '.plume-generator__status' )
		).not.toBeNull();
		expect( container.querySelectorAll( 'h1' ) ).toHaveLength( 1 );
		expect( container.querySelectorAll( '[style]' ) ).toHaveLength( 0 );
	} );

	it( 'shows one h1 and no inline styles on the done step', async () => {
		apiFetch.mockResolvedValue( {
			post_id: 7,
			edit_url: 'https://example.test/edit',
			content: '<p>Draft</p>',
			credits_used: 3,
		} );

		await act( async () => {
			root.render( <GeneratorWizard /> );
		} );
		await submitBrief( container );

		expect( container.textContent ).toContain( 'Post Generated!' );
		expect( container.querySelectorAll( 'h1' ) ).toHaveLength( 1 );
		expect( container.querySelectorAll( '[style]' ) ).toHaveLength( 0 );
	} );

	it( 'renders a generation error through the Notice component', async () => {
		apiFetch.mockRejectedValue( { error: 'Boom' } );

		await act( async () => {
			root.render( <GeneratorWizard /> );
		} );
		await submitBrief( container );

		expect(
			container.querySelector( '[role="alert"][data-status="error"]' )
				.textContent
		).toBe( 'Boom' );
	} );

	it( 'shows the low-credits hint above the brief form', async () => {
		window.plumeData.creditStatus = LOW;

		await act( async () => {
			root.render( <GeneratorWizard /> );
		} );

		const hint = container.querySelector( '.plume-low-credits' );
		expect( hint ).not.toBeNull();
		expect(
			hint.nextElementSibling.classList.contains(
				'plume-generator__card'
			)
		).toBe( true );
	} );

	it( 'hides the hint while the out-of-credits notice shows', async () => {
		window.plumeData.creditStatus = LOW;
		apiFetch.mockRejectedValue( { code: 'rate_limit_exceeded' } );

		await act( async () => {
			root.render( <GeneratorWizard /> );
		} );
		await submitBrief( container );

		expect(
			container.querySelector( '.plume-out-of-credits-banner' )
		).not.toBeNull();
		expect( container.querySelector( '.plume-low-credits' ) ).toBeNull();
	} );

	it( 'refreshes the hint from the generate response', async () => {
		apiFetch.mockResolvedValue( {
			post_id: 7,
			edit_url: 'https://example.test/edit',
			content: '<p>Draft</p>',
			credits_used: 3,
			credit_status: LOW,
		} );

		await act( async () => {
			root.render( <GeneratorWizard /> );
		} );
		expect( container.querySelector( '.plume-low-credits' ) ).toBeNull();
		await submitBrief( container );

		const again = Array.from( container.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent.includes( 'Generate another' )
		);
		await act( async () => {
			again.click();
		} );

		expect(
			container.querySelector( '.plume-low-credits' ).textContent
		).toContain( 'You’ve used 85% of this month’s credits.' );
	} );

	describe( 'next steps on the done step', () => {
		const DONE = {
			post_id: 7,
			edit_url: 'https://example.test/wp-admin/post.php?post=7&action=edit',
			content: '<p>Draft</p>',
			credits_used: 3,
		};

		/**
		 * Map each next-step label to its link target.
		 *
		 * @param {HTMLElement} el Rendered wizard root.
		 * @return {Object} Label => href.
		 */
		const stepLinks = ( el ) =>
			Object.fromEntries(
				Array.from( el.querySelectorAll( '.plume-next-steps a' ) ).map(
					( a ) => [ a.textContent, a.getAttribute( 'href' ) ]
				)
			);

		it( 'offers the editor, SEO and featured-image screens for the new post', async () => {
			global.window.plumeData.flowUrls = {
				seo: 'https://example.test/wp-admin/admin.php?page=plume-seo',
				images: 'https://example.test/wp-admin/admin.php?page=plume-images',
			};
			apiFetch.mockResolvedValue( DONE );

			await act( async () => {
				root.render( <GeneratorWizard /> );
			} );
			await submitBrief( container );

			expect( stepLinks( container ) ).toEqual( {
				'Open in editor': DONE.edit_url,
				'Write SEO fields':
					'https://example.test/wp-admin/admin.php?page=plume-seo&post=7',
				'Create featured image':
					'https://example.test/wp-admin/admin.php?page=plume-images&post=7',
			} );
			expect( container.textContent ).not.toContain( 'Edit in WordPress' );
			expect( container.textContent ).toContain( 'Generate another' );
		} );

		it.each( [
			[ 'absent', undefined ],
			[ 'empty', { seo: '', images: '' } ],
		] )( 'shows only the editor link when flowUrls is %s', async ( _label, flowUrls ) => {
			global.window.plumeData.flowUrls = flowUrls;
			apiFetch.mockResolvedValue( DONE );

			await act( async () => {
				root.render( <GeneratorWizard /> );
			} );
			await submitBrief( container );

			expect( stepLinks( container ) ).toEqual( {
				'Open in editor': DONE.edit_url,
			} );
		} );

		it( 'records a next-step click on "Write SEO fields"', async () => {
			global.window.plumeData.flowUrls = {
				seo: 'https://example.test/wp-admin/admin.php?page=plume-seo',
			};
			apiFetch.mockResolvedValue( DONE );

			await act( async () => {
				root.render( <GeneratorWizard /> );
			} );
			await submitBrief( container );
			apiFetch.mockClear();
			const stop = ( event ) => event.preventDefault();
			document.addEventListener( 'click', stop );
			act( () => {
				Array.from( container.querySelectorAll( '.plume-next-steps a' ) )
					.find( ( a ) => a.textContent === 'Write SEO fields' )
					.click();
			} );
			document.removeEventListener( 'click', stop );

			const events = apiFetch.mock.calls
				.map( ( [ request ] ) => request.data )
				.filter( ( data ) => data?.event === 'next_step_click' );
			expect( events ).toEqual( [
				{
					event: 'next_step_click',
					props: {
						surface: 'admin_generator',
						step: 'seo',
						trigger: 'post_created',
					},
				},
			] );
		} );
	} );
	describe( 'scheduling', () => {
		const SCHEDULED = {
			post_id: 7,
			edit_url: 'https://example.test/wp-admin/post.php?post=7&action=edit',
			content: '<p>Hello</p>',
			credits_used: 10,
			status: 'future',
			scheduled_for: '24 December 2026 9:30 am',
		};

		async function setInput( input, value ) {
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set;
			await act( async () => {
				setter.call( input, value );
				input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			} );
		}

		const whenSelect = ( el ) =>
			el.querySelector( 'select[aria-label="When should it go out?"]' );

		async function chooseSchedule() {
			await act( async () => {
				const select = whenSelect( container );
				const setter = Object.getOwnPropertyDescriptor(
					window.HTMLSelectElement.prototype,
					'value'
				).set;
				setter.call( select, 'schedule' );
				select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
		}

		it( 'shows no schedule choice to a user who may not publish', async () => {
			await act( async () => {
				root.render( <GeneratorWizard /> );
			} );
			expect( whenSelect( container ) ).toBeNull();
		} );

		it( 'sends schedule_at, and only once a date is chosen', async () => {
			global.window.plumeData.canSchedule = true;
			global.window.plumeData.siteTimezone = 'Europe/Luxembourg';
			apiFetch.mockResolvedValue( SCHEDULED );

			await act( async () => {
				root.render( <GeneratorWizard /> );
			} );
			await setInput(
				container.querySelector( 'input' ),
				'Ten tips for better sleep'
			);
			await chooseSchedule();

			const generate = Array.from(
				container.querySelectorAll( 'button' )
			).find( ( b ) => b.textContent.includes( 'Generate Post' ) );
			expect( generate.disabled ).toBe( true );
			expect( container.textContent ).toContain( 'Europe/Luxembourg' );

			await setInput(
				container.querySelector( 'input[type="datetime-local"]' ),
				'2026-12-24T09:30'
			);
			expect( generate.disabled ).toBe( false );
			await act( async () => {
				generate.click();
			} );

			expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual(
				expect.objectContaining( { schedule_at: '2026-12-24T09:30' } )
			);
			expect( container.textContent ).toContain( 'Post scheduled!' );
			expect( container.textContent ).toContain(
				'24 December 2026 9:30 am'
			);
		} );

		describe( 'a topic link from the Calendar', () => {
			const visit = ( search ) =>
				window.history.pushState( {}, '', `/?page=plume-generator${ search }` );
			const titleInput = () =>
				container.querySelector( 'input[type="text"]' );
			afterEach( () => window.history.pushState( {}, '', '/' ) );

			it( 'fills the title and starts nothing', async () => {
				visit( '&topic=' + encodeURIComponent( 'Five autumn soups' ) );

				await act( async () => {
					root.render( <GeneratorWizard /> );
				} );

				expect( titleInput().value ).toBe( 'Five autumn soups' );
				expect( apiFetch ).not.toHaveBeenCalled();
			} );

			it( 'leaves the title empty without a topic', async () => {
				visit( '' );

				await act( async () => {
					root.render( <GeneratorWizard /> );
				} );

				expect( titleInput().value ).toBe( '' );
			} );
		} );

		describe( 'a schedule_at link from the Calendar', () => {
			const visit = ( value ) =>
				window.history.pushState(
					{},
					'',
					`/?page=plume-generator&schedule_at=${ encodeURIComponent( value ) }`
				);
			afterEach( () => window.history.pushState( {}, '', '/' ) );

			it( 'selects "Schedule" and fills the date for a user who can schedule', async () => {
				global.window.plumeData.canSchedule = true;
				visit( '2026-12-24T09:00' );

				await act( async () => {
					root.render( <GeneratorWizard /> );
				} );

				expect( whenSelect( container ).value ).toBe( 'schedule' );
				expect(
					container.querySelector( 'input[type="datetime-local"]' ).value
				).toBe( '2026-12-24T09:00' );
			} );

			it( 'sends the preset time once a title is typed', async () => {
				global.window.plumeData.canSchedule = true;
				apiFetch.mockResolvedValue( SCHEDULED );
				visit( '2026-12-24T09:00' );

				await act( async () => {
					root.render( <GeneratorWizard /> );
				} );
				await submitBrief( container );

				expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual(
					expect.objectContaining( { schedule_at: '2026-12-24T09:00' } )
				);
			} );

			it.each( [
				[ 'malformed', '2026-13-40T99:99' ],
				[ 'text', '<script>alert(1)</script>' ],
				[ 'a date only', '2026-12-24' ],
			] )( 'ignores a %s value', async ( _, value ) => {
				global.window.plumeData.canSchedule = true;
				visit( value );

				await act( async () => {
					root.render( <GeneratorWizard /> );
				} );

				expect( whenSelect( container ).value ).toBe( 'draft' );
				expect(
					container.querySelector( 'input[type="datetime-local"]' )
				).toBeNull();
			} );

			it( 'is ignored when the user cannot schedule', async () => {
				apiFetch.mockResolvedValue( { ...SCHEDULED, status: 'draft' } );
				visit( '2026-12-24T09:00' );

				await act( async () => {
					root.render( <GeneratorWizard /> );
				} );
				expect( whenSelect( container ) ).toBeNull();
				await submitBrief( container );

				expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).not.toHaveProperty(
					'schedule_at'
				);
			} );
		} );

		it( 'sends no schedule_at when saving as a draft', async () => {
			global.window.plumeData.canSchedule = true;
			apiFetch.mockResolvedValue( { ...SCHEDULED, status: 'draft' } );

			await act( async () => {
				root.render( <GeneratorWizard /> );
			} );
			await submitBrief( container );

			expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).not.toHaveProperty(
				'schedule_at'
			);
			expect( container.textContent ).toContain( 'Post Generated!' );
		} );

		it( 'tells the user when the chosen time passed and a draft was saved', async () => {
			global.window.plumeData.canSchedule = true;
			apiFetch.mockResolvedValue( {
				...SCHEDULED,
				status: 'draft',
				schedule_missed: true,
			} );

			await act( async () => {
				root.render( <GeneratorWizard /> );
			} );
			await submitBrief( container );

			expect( container.textContent ).toContain( 'saved as a draft' );
		} );
	} );
} );
