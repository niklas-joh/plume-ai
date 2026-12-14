/**
 * Unit tests for PlanCard's status options.
 *
 * The publish option must only be offered to users the server would actually
 * let publish — a Contributor holds edit_posts but not publish_posts, so
 * offering them "Published" would only produce a 403 on confirmation.
 *
 * @see src/admin/components/Chat/PlanCard.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import PlanCard from '../../src/admin/components/Chat/PlanCard';

jest.mock( 'lucide-react', () =>
	new Proxy( {}, { get: () => () => <span /> } )
);

const plan = {
	id: 'abc12345',
	plan_type: 'create',
	title: 'Widgets',
	outline: 'An outline',
	content: 'Full body.',
	post_status: 'draft',
	post_type: 'post',
};

describe( 'PlanCard status options', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
		delete window.plumeData;
	} );

	/**
	 * Render the card and open its edit form, where the status select lives.
	 *
	 * @param {Object} planProps Plan object to render.
	 * @return {string[]} The values of the rendered status options.
	 */
	function statusOptions( planProps = plan ) {
		act( () => {
			root.render( <PlanCard plan={ planProps } onDismiss={ () => {} } /> );
		} );

		const editButton = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( button ) => /edit/i.test( button.textContent ) );

		act( () => {
			editButton.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		return Array.from(
			container.querySelectorAll( '#plume-plan-edit-status option' )
		).map( ( option ) => option.value );
	}

	it( 'offers every status when the user may publish', () => {
		window.plumeData = { publishCaps: { post: true, page: true } };

		expect( statusOptions() ).toEqual( [
			'draft',
			'publish',
			'future',
			'pending',
		] );
	} );

	it( 'hides publish when the user may not publish that post type', () => {
		window.plumeData = { publishCaps: { post: false, page: true } };

		expect( statusOptions() ).toEqual( [ 'draft', 'pending' ] );
	} );

	it( 'resolves the capability against the plan post type', () => {
		window.plumeData = { publishCaps: { post: true, page: false } };

		expect( statusOptions( { ...plan, post_type: 'page' } ) ).toEqual( [
			'draft',
			'pending',
		] );
	} );

	it( 'offers publish when no capability data is localised', () => {
		expect( statusOptions() ).toEqual( [
			'draft',
			'publish',
			'future',
			'pending',
		] );
	} );
} );

describe( 'PlanCard scheduling', () => {
	const apiFetch = require( '@wordpress/api-fetch' );
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {
			post_id: 7,
			edit_url: 'https://example.test/wp-admin/post.php?post=7&action=edit',
			status: 'future',
		} );
		window.plumeData = { publishCaps: { post: true } };
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
		delete window.plumeData;
	} );

	const button = ( label ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find( ( b ) =>
			b.textContent.includes( label )
		);

	async function setDate( value ) {
		const input = container.querySelector( '#plume-plan-edit-schedule' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( input, value );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
	}

	it( 'opens a date field from the Schedule button and blocks Create until it is filled', async () => {
		await act( async () => {
			root.render( <PlanCard plan={ plan } onDismiss={ () => {} } /> );
		} );
		expect(
			container.querySelector( '#plume-plan-edit-schedule' )
		).toBeNull();

		await act( async () => {
			button( 'Schedule' ).click();
		} );

		expect(
			container.querySelector( '#plume-plan-edit-schedule' )
		).not.toBeNull();
		expect( button( 'Create post' ).disabled ).toBe( true );

		await setDate( '2026-12-24T09:30' );
		expect( button( 'Create post' ).disabled ).toBe( false );
	} );

	it( 'sends status future with the chosen date and says the post is scheduled', async () => {
		await act( async () => {
			root.render( <PlanCard plan={ plan } onDismiss={ () => {} } /> );
		} );
		await act( async () => {
			button( 'Schedule' ).click();
		} );
		await setDate( '2026-12-24T09:30' );
		await act( async () => {
			button( 'Create post' ).click();
		} );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/plume/v1/plans/abc12345/execute',
				data: expect.objectContaining( {
					status: 'future',
					post_date: '2026-12-24T09:30',
				} ),
			} )
		);
		expect( container.textContent ).toContain(
			'Post scheduled for 2026-12-24 09:30.'
		);
	} );

	it( 'drops an unfinished schedule when the editor is closed', async () => {
		await act( async () => {
			root.render( <PlanCard plan={ plan } onDismiss={ () => {} } /> );
		} );
		await act( async () => {
			button( 'Schedule' ).click();
		} );
		await act( async () => {
			button( 'Cancel edit' ).click();
		} );

		expect( button( 'Create post' ).disabled ).toBe( false );
		await act( async () => {
			button( 'Create post' ).click();
		} );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data.status ).toBe( 'draft' );
	} );

	it( 'offers no way to schedule an update to an existing post', async () => {
		await act( async () => {
			root.render(
				<PlanCard
					plan={ {
						...plan,
						plan_type: 'update',
						post_id: 5,
						new_content: 'Body',
					} }
					onDismiss={ () => {} }
				/>
			);
		} );
		expect( button( 'Schedule' ) ).toBeUndefined();
		await act( async () => {
			button( 'Edit' ).click();
		} );
		expect(
			container.querySelector( '#plume-plan-edit-status option[value="future"]' )
		).toBeNull();
	} );

	it( 'offers no Schedule button to a user who may not publish', async () => {
		window.plumeData = { publishCaps: { post: false } };
		await act( async () => {
			root.render( <PlanCard plan={ plan } onDismiss={ () => {} } /> );
		} );
		expect( button( 'Schedule' ) ).toBeUndefined();
	} );
} );

describe( 'PlanCard next steps after creating a post', () => {
	const apiFetch = require( '@wordpress/api-fetch' );
	const FLOW_URLS = {
		seo: 'https://example.test/wp-admin/admin.php?page=plume-seo',
		images: 'https://example.test/wp-admin/admin.php?page=plume-images',
	};
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {
			post_id: 7,
			edit_url: 'https://example.test/wp-admin/post.php?post=7&action=edit',
		} );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
		delete window.plumeData;
	} );

	/**
	 * Render the card, confirm it, and return the next-step links.
	 *
	 * @param {Object} planProps Plan object to render.
	 * @return {HTMLAnchorElement[]} Links inside the next-steps group.
	 */
	async function createAndGetSteps( planProps = plan ) {
		const isUpdate = planProps.plan_type === 'update';
		await act( async () => {
			root.render( <PlanCard plan={ planProps } onDismiss={ () => {} } /> );
		} );
		const create = Array.from( container.querySelectorAll( 'button' ) ).find(
			( button ) =>
				button.textContent.includes(
					isUpdate ? 'Apply update' : 'Create post'
				)
		);
		await act( async () => {
			create.click();
		} );
		expect( container.textContent ).toContain(
			isUpdate ? 'Post updated.' : 'Post created.'
		);
		return Array.from(
			container.querySelectorAll( '.plume-next-steps a' )
		);
	}

	it( 'offers the editor and the SEO screen for the new post in new tabs', async () => {
		window.plumeData = { flowUrls: FLOW_URLS };
		const links = await createAndGetSteps();

		expect(
			links.map( ( a ) => [
				a.firstChild.textContent,
				a.getAttribute( 'href' ),
			] )
		).toEqual( [
			[ 'Open in editor', 'https://example.test/wp-admin/post.php?post=7&action=edit' ],
			[ 'Write SEO fields', `${ FLOW_URLS.seo }&post=7` ],
		] );
		links.forEach( ( a ) => {
			expect( a.getAttribute( 'target' ) ).toBe( '_blank' );
		} );
		expect( container.textContent ).not.toContain( 'featured image' );
	} );

	it( 'says "Post created." once, as a direct inline group of the card', async () => {
		window.plumeData = { flowUrls: FLOW_URLS };
		await createAndGetSteps();

		expect( container.textContent.split( 'Post created.' ) ).toHaveLength( 2 );
		expect(
			container.querySelector(
				'.plume-plan-card--done > .plume-next-steps--inline'
			)
		).not.toBeNull();
	} );

	it( 'shows only the editor link for a post type the screens do not list', async () => {
		window.plumeData = { flowUrls: FLOW_URLS };
		const links = await createAndGetSteps( { ...plan, post_type: 'product' } );

		expect( links.map( ( a ) => a.firstChild.textContent ) ).toEqual( [
			'Open in editor',
		] );
	} );

	it( 'shows no such links when the screens are unavailable', async () => {
		window.plumeData = { flowUrls: { seo: '', images: '' } };
		const links = await createAndGetSteps();

		expect( links.map( ( a ) => a.firstChild.textContent ) ).toEqual( [
			'Open in editor',
		] );
	} );

	it.each( [
		[ 'post_created', plan, 'Open in editor', 'open_editor' ],
		[
			'post_updated',
			{ ...plan, plan_type: 'update', new_title: 'Widgets', new_content: 'New body.' },
			'Write SEO fields',
			'seo',
		],
	] )( 'records a %s next-step click', async ( trigger, planProps, label, step ) => {
		window.plumeData = { flowUrls: FLOW_URLS };
		const links = await createAndGetSteps( planProps );
		apiFetch.mockClear();
		const stop = ( event ) => event.preventDefault();
		document.addEventListener( 'click', stop );
		act( () => {
			links.find( ( a ) => a.firstChild.textContent === label ).click();
		} );
		document.removeEventListener( 'click', stop );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			event: 'next_step_click',
			props: { surface: 'admin_chat', step, trigger },
		} );
	} );
} );

describe( 'PlanCard Always allow', () => {
	const apiFetch = require( '@wordpress/api-fetch' );
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {
			post_id: 7,
			edit_url: 'https://example.test/wp-admin/post.php?post=7&action=edit',
			status: 'draft',
			permissions: { create_post: 'allow' },
		} );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
	} );

	const button = ( label ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find( ( b ) =>
			b.textContent.includes( label )
		);

	it( 'does not offer Always allow unless the server says the user may', async () => {
		await act( async () => {
			root.render( <PlanCard plan={ plan } onDismiss={ () => {} } /> );
		} );

		expect( button( 'Always allow' ) ).toBeUndefined();
	} );

	it( 'approves with always_allow and says what changed', async () => {
		await act( async () => {
			root.render(
				<PlanCard
					plan={ { ...plan, can_always_allow: true } }
					onDismiss={ () => {} }
				/>
			);
		} );
		await act( async () => {
			button( 'Always allow' ).click();
		} );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/plume/v1/plans/abc12345/execute',
				data: expect.objectContaining( { always_allow: true } ),
			} )
		);
		expect( container.textContent ).toContain(
			'without asking. You can change that in Settings.'
		);
	} );

	it( 'does not send always_allow for a plain approval', async () => {
		await act( async () => {
			root.render(
				<PlanCard
					plan={ { ...plan, can_always_allow: true } }
					onDismiss={ () => {} }
				/>
			);
		} );
		await act( async () => {
			button( 'Create post' ).click();
		} );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].data.always_allow ).toBeUndefined();
		expect( container.textContent ).not.toContain( 'without asking' );
	} );

	it( 'does not claim a change the server did not confirm', async () => {
		apiFetch.mockResolvedValue( {
			post_id: 7,
			edit_url: 'https://example.test/wp-admin/post.php?post=7&action=edit',
			status: 'draft',
		} );
		await act( async () => {
			root.render(
				<PlanCard
					plan={ { ...plan, can_always_allow: true } }
					onDismiss={ () => {} }
				/>
			);
		} );
		await act( async () => {
			button( 'Always allow' ).click();
		} );

		expect( container.textContent ).toContain( 'Post created.' );
		expect( container.textContent ).not.toContain( 'without asking' );
	} );

	it( 'shows an error message when the network request fails', async () => {
		apiFetch.mockRejectedValue( { message: 'Network error' } );
		await act( async () => {
			root.render(
				<PlanCard
					plan={ { ...plan, can_always_allow: true } }
					onDismiss={ () => {} }
				/>
			);
		} );
		await act( async () => {
			button( 'Create post' ).click();
		} );

		expect(
			container.querySelector( '.plume-plan-card__error' )
		).not.toBeNull();
		expect( container.textContent ).toContain( 'Network error' );
	} );
} );

