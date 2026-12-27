/**
 * Unit tests for DraftFrame's load handling and reload-retry logic.
 *
 * @see src/admin/components/Chat/DraftFrame.jsx
 */
import React, { act } from 'react';
import DraftFrame from '../../src/admin/components/Chat/DraftFrame';
import mountRoot from './helpers/mountRoot';

jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( 'react' ),
} ) );

jest.mock( '../../src/admin/components/Design/SampleFrame', () => ( {
	documentOf: jest.fn(),
} ) );

jest.mock( '../../src/admin/components/Chat/draftDocument', () => ( {
	isGoodDraft: jest.fn(),
	markChanges: jest.fn( () => null ),
	prepareDraft: jest.fn(),
	scrollToChange: jest.fn(),
} ) );

import { documentOf } from '../../src/admin/components/Design/SampleFrame';
import {
	isGoodDraft,
	markChanges,
	prepareDraft,
} from '../../src/admin/components/Chat/draftDocument';

const SRC = 'http://example.test/draft';

describe( 'DraftFrame', () => {
	let container, root;
	let onDrawn, onFail;

	mountRoot( ( view ) => ( { container, root } = view ) );

	beforeEach( () => {
		onDrawn = jest.fn();
		onFail = jest.fn();
		documentOf.mockReturnValue( {} );
		isGoodDraft.mockReset();
		markChanges.mockReturnValue( null );
		prepareDraft.mockReset();
	} );

	function render() {
		return act( async () => {
			root.render(
				<DraftFrame
					src={ SRC }
					title="Test Draft"
					changed={ [] }
					onDrawn={ onDrawn }
					onFail={ onFail }
				/>
			);
		} );
	}

	function getFrame() {
		return container.querySelector( 'iframe' );
	}

	function fireLoad( frame ) {
		return act( async () => {
			frame.dispatchEvent( new Event( 'load' ) );
		} );
	}

	it( 'calls onFail when the first load is not a good draft', async () => {
		isGoodDraft.mockReturnValue( false );
		await render();

		await fireLoad( getFrame() );

		expect( onFail ).toHaveBeenCalledWith( SRC );
		expect( onDrawn ).not.toHaveBeenCalled();
	} );

	it( 'calls onDrawn and prepareDraft when a good draft loads', async () => {
		isGoodDraft.mockReturnValue( true );
		await render();

		await fireLoad( getFrame() );

		expect( prepareDraft ).toHaveBeenCalled();
		expect( onDrawn ).toHaveBeenCalledWith( SRC );
		expect( onFail ).not.toHaveBeenCalled();
	} );

	it( 'calls onFail only after the frame is led away more than RETURNS times', async () => {
		isGoodDraft.mockReturnValue( false );
		await render();

		// Mark the frame as already drawn to exercise the reload-retry path.
		let frame = getFrame();
		frame.dataset.drawn = 'true';

		// Bad reload 1 — count becomes 1, below the RETURNS(2) limit.
		await fireLoad( frame );
		expect( onFail ).not.toHaveBeenCalled();

		// React re-renders with an incremented key; get the new iframe.
		frame = getFrame();
		frame.dataset.drawn = 'true';

		// Bad reload 2 — count becomes 2, still at the limit.
		await fireLoad( frame );
		expect( onFail ).not.toHaveBeenCalled();

		// React re-renders again; get the latest iframe.
		frame = getFrame();
		frame.dataset.drawn = 'true';

		// Bad reload 3 — count becomes 3, exceeds RETURNS(2) → onFail.
		await fireLoad( frame );
		expect( onFail ).toHaveBeenCalledWith( SRC );
	} );
} );
