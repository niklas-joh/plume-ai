/**
 * ChatApp keeps a saved provider/model choice across a reload.
 *
 * Deliberately does NOT mock the storage utility: the bug these tests guard
 * against (the first render overwriting the saved choice with an empty string
 * before the providers had loaded) is invisible when storage is mocked.
 *
 * @see src/admin/components/Chat/ChatApp.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import ChatApp, {
	STORAGE_KEY_PROVIDER,
	STORAGE_KEY_MODEL,
} from '../../src/admin/components/Chat/ChatApp';
import { resetContentGapsCache } from '../../src/shared/contentGaps';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock(
	'lucide-react',
	() => new Proxy( {}, { get: () => () => <span /> } )
);

const PROVIDERS = [
	{
		slug: 'claude',
		is_available: true,
		models: { 'claude-sonnet-4-6': 'Sonnet' },
	},
	{
		slug: 'gemini',
		is_available: true,
		models: { 'gemini-3.6-flash': 'Gemini 3.6 Flash' },
	},
];

beforeAll( () => {
	global.window.plumeData = {
		defaultProvider: 'claude',
		restUrl: 'http://localhost/wp-json/plume/v1',
		nonce: 'test-nonce',
	};
	window.HTMLElement.prototype.scrollIntoView = jest.fn();
} );

afterAll( () => {
	delete global.window.plumeData;
} );

describe( 'ChatApp saved model choice (real localStorage)', () => {
	let container;
	let root;
	let posted;

	function mockApi( providers ) {
		const apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockImplementation( ( { path, method, data } ) => {
			if ( path === '/plume/v1/providers' ) {
				return Promise.resolve( providers );
			}
			if ( path === '/plume/v1/conversations' && method === 'POST' ) {
				return Promise.resolve( { id: 1, title: 'New conversation' } );
			}
			if (
				path === '/plume/v1/conversations/1/messages' &&
				method === 'POST'
			) {
				posted.push( data );
				return Promise.resolve( {
					content: 'Hello back',
					model: 'claude',
					credits: 1,
				} );
			}
			return Promise.resolve( [] );
		} );
	}

	async function mount() {
		await act( async () => {
			root.render( <ChatApp /> );
		} );
	}

	async function openAdvanced() {
		await act( async () => {
			container.querySelector( '.plume-model-advanced-toggle' ).click();
		} );
	}

	async function pick( select, value ) {
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLSelectElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( select, value );
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	}

	async function send( text ) {
		const textarea = container.querySelector( '.plume-composer__input' );
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLTextAreaElement.prototype,
			'value'
		).set;
		await act( async () => {
			setter.call( textarea, text );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			textarea.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
			);
		} );
	}

	beforeEach( () => {
		window.localStorage.clear();
		resetContentGapsCache();
		posted = [];
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => {
			root.unmount();
		} );
		document.body.removeChild( container );
		window.localStorage.clear();
	} );

	it( 'restores a saved provider and model after a reload and keeps them stored', async () => {
		window.localStorage.setItem( STORAGE_KEY_PROVIDER, 'gemini' );
		window.localStorage.setItem( STORAGE_KEY_MODEL, 'gemini-3.6-flash' );
		mockApi( PROVIDERS );

		await mount();
		await openAdvanced();

		expect(
			container.querySelector( 'select[aria-label="AI provider"]' ).value
		).toBe( 'gemini' );
		expect(
			container.querySelector( 'select[aria-label="Model"]' ).value
		).toBe( 'gemini-3.6-flash' );
		expect( window.localStorage.getItem( STORAGE_KEY_PROVIDER ) ).toBe( 'gemini' );
		expect( window.localStorage.getItem( STORAGE_KEY_MODEL ) ).toBe(
			'gemini-3.6-flash'
		);

		await send( 'Hi there' );
		expect( posted ).toHaveLength( 1 );
		expect( posted[ 0 ].provider ).toBe( 'gemini' );
		expect( posted[ 0 ].model ).toBe( 'gemini-3.6-flash' );
	} );

	it( 'keeps a saved model that is not offered, uses the default and sends no model', async () => {
		window.localStorage.setItem( STORAGE_KEY_PROVIDER, 'claude' );
		window.localStorage.setItem( STORAGE_KEY_MODEL, 'claude-haiku-4-5' );
		mockApi( PROVIDERS );

		await mount();
		await openAdvanced();

		expect(
			container.querySelector( 'select[aria-label="AI provider"]' ).value
		).toBe( 'claude' );
		expect(
			container.querySelector( 'select[aria-label="Model"]' ).value
		).toBe( '' );
		expect( window.localStorage.getItem( STORAGE_KEY_PROVIDER ) ).toBe( 'claude' );
		expect( window.localStorage.getItem( STORAGE_KEY_MODEL ) ).toBe(
			'claude-haiku-4-5'
		);

		await send( 'Hi there' );
		expect( posted ).toHaveLength( 1 );
		expect( posted[ 0 ].model ).toBe( '' );
	} );

	it( 'keeps a saved provider that is not offered and uses the plugin default', async () => {
		window.localStorage.setItem( STORAGE_KEY_PROVIDER, 'openai' );
		window.localStorage.setItem( STORAGE_KEY_MODEL, 'gpt-5' );
		mockApi( PROVIDERS );

		await mount();

		expect( window.localStorage.getItem( STORAGE_KEY_PROVIDER ) ).toBe( 'openai' );
		expect( window.localStorage.getItem( STORAGE_KEY_MODEL ) ).toBe( 'gpt-5' );

		await send( 'Hi there' );
		expect( posted[ 0 ].provider ).toBe( 'claude' );
		expect( posted[ 0 ].model ).toBe( '' );
	} );

	it( 'restores a saved model once it is offered again', async () => {
		window.localStorage.setItem( STORAGE_KEY_PROVIDER, 'claude' );
		window.localStorage.setItem( STORAGE_KEY_MODEL, 'claude-haiku-4-5' );
		mockApi( PROVIDERS );
		await mount();
		act( () => {
			root.unmount();
		} );

		root = createRoot( container );
		mockApi( [
			{
				...PROVIDERS[ 0 ],
				models: {
					'claude-haiku-4-5': 'Haiku',
					'claude-sonnet-4-6': 'Sonnet',
				},
			},
			PROVIDERS[ 1 ],
		] );
		await mount();
		await openAdvanced();

		expect(
			container.querySelector( 'select[aria-label="Model"]' ).value
		).toBe( 'claude-haiku-4-5' );
	} );

	it( 'stores a selection the user makes', async () => {
		mockApi( PROVIDERS );
		await mount();
		await openAdvanced();

		await pick(
			container.querySelector( 'select[aria-label="AI provider"]' ),
			'gemini'
		);
		await pick(
			container.querySelector( 'select[aria-label="Model"]' ),
			'gemini-3.6-flash'
		);

		expect( window.localStorage.getItem( STORAGE_KEY_PROVIDER ) ).toBe( 'gemini' );
		expect( window.localStorage.getItem( STORAGE_KEY_MODEL ) ).toBe(
			'gemini-3.6-flash'
		);
	} );
} );
