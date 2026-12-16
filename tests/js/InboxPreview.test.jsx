/**
 * Unit tests for the review preview of a new post.
 *
 * @see src/inbox/Preview.jsx
 */
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import Preview from '../../src/inbox/Preview';

jest.mock( '../../src/shared/MarkdownContent', () => ( {
	__esModule: true,
	default: ( { content } ) => <div>{ content }</div>,
} ) );

describe( 'Preview of a new post', () => {
	let container;
	let root;

	const show = async ( preview ) => {
		await act( async () => {
			root.render( <Preview preview={ preview } /> );
		} );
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

	it( 'says when a scheduled post is proposed for, in the site clock', async () => {
		await show( {
			type: 'new_post',
			title: 'A post',
			content: 'Body',
			status: 'future',
			scheduledFor: '2026-03-20T09:30',
			postType: 'post',
		} );
		expect( container.textContent ).toContain(
			'Scheduled for 20 March 2026 at 09:30'
		);
	} );

	it( 'says nothing about a date for a post that has none', async () => {
		await show( {
			type: 'new_post',
			title: 'A post',
			content: 'Body',
			status: 'draft',
			scheduledFor: '',
			postType: 'post',
		} );
		expect( container.textContent ).not.toContain( 'Scheduled for' );
	} );
} );
