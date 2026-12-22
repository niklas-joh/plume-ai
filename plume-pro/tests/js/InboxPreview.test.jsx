/**
 * Unit tests for the review preview.
 *
 * @see plume-pro/src/inbox/Preview.jsx
 */
import React from 'react';
import { act } from 'react';
import Preview from '../../src/inbox/Preview';
import mountRoot from '../../../tests/js/helpers/mountRoot';

jest.mock( '../../../src/shared/MarkdownContent', () => ( {
	__esModule: true,
	default: ( { content } ) => <div>{ content }</div>,
} ) );

describe( 'the proposal preview', () => {
	let container;
	let root;

	const show = async ( preview ) => {
		await act( async () => {
			root.render( <Preview preview={ preview } /> );
		} );
	};

	mountRoot( ( view ) => ( { container, root } = view ) );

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

	it( 'shows no text for a change that is not a new post', async () => {
		await show( { type: 'edit', title: 'Old post', after: 'New body' } );
		expect( container.textContent ).toBe(
			'There is no preview for this kind of change.'
		);
	} );
} );
