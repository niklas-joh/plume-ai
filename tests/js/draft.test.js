/**
 * Unit tests for the draft-state helpers in src/admin/settings/draft.js.
 *
 * @see src/admin/settings/draft.js
 */
import {
	applyPatch,
	pruneDraft,
	addToDraft,
} from '../../src/admin/settings/draft';

describe( 'applyPatch', () => {
	it( 'returns a new settings object with the patch spread over it', () => {
		const settings = { site_voice: 'formal', enabled_modules: [ 'chat' ] };
		const result = applyPatch( settings, { site_voice: 'casual' } );
		expect( result ).toEqual( {
			site_voice: 'casual',
			enabled_modules: [ 'chat' ],
		} );
	} );

	it( 'merges api_keys when both settings and patch carry them', () => {
		const settings = { api_keys: { openai: 'old', cohere: 'keep' } };
		const patch = { api_keys: { openai: 'new' } };
		expect( applyPatch( settings, patch ).api_keys ).toEqual( {
			openai: 'new',
			cohere: 'keep',
		} );
	} );

	it( 'does not merge api_keys when settings has none', () => {
		const settings = { site_voice: 'formal' };
		const patch = { api_keys: { openai: 'new' } };
		expect( applyPatch( settings, patch ).api_keys ).toEqual( {
			openai: 'new',
		} );
	} );

	it( 'updates only the rows named in the tool_permissions patch map', () => {
		const settings = {
			tool_permissions: [
				{ action: 'read', mode: 'auto' },
				{ action: 'write', mode: 'auto' },
			],
		};
		const patch = { tool_permissions: { read: 'manual' } };
		expect( applyPatch( settings, patch ).tool_permissions ).toEqual( [
			{ action: 'read', mode: 'manual' },
			{ action: 'write', mode: 'auto' },
		] );
	} );
} );

describe( 'pruneDraft', () => {
	it( 'keeps every change when saved is null', () => {
		const draft = { site_voice: 'casual', enabled_modules: [ 'chat' ] };
		expect( pruneDraft( draft, null ) ).toEqual( draft );
	} );

	it( 'keeps a key that saved does not have', () => {
		const draft = { site_voice: 'casual' };
		expect( pruneDraft( draft, {} ) ).toEqual( { site_voice: 'casual' } );
	} );

	it( 'drops a key that already matches the saved value', () => {
		const draft = { site_voice: 'formal' };
		const saved = { site_voice: 'formal' };
		expect( pruneDraft( draft, saved ) ).toEqual( {} );
	} );

	it( 'treats arrays as the same when only the order differs', () => {
		const draft = { enabled_modules: [ 'b', 'a' ] };
		const saved = { enabled_modules: [ 'a', 'b' ] };
		expect( pruneDraft( draft, saved ) ).toEqual( {} );
	} );

	it( 'treats arrays as different when an element differs', () => {
		const draft = { enabled_modules: [ 'a', 'c' ] };
		const saved = { enabled_modules: [ 'a', 'b' ] };
		expect( pruneDraft( draft, saved ) ).toEqual( {
			enabled_modules: [ 'a', 'c' ],
		} );
	} );

	it( 'keeps only the tool_permissions actions that differ from saved', () => {
		const draft = { tool_permissions: { read: 'auto', write: 'manual' } };
		const saved = {
			tool_permissions: [
				{ action: 'read', mode: 'auto' },
				{ action: 'write', mode: 'auto' },
			],
		};
		expect( pruneDraft( draft, saved ) ).toEqual( {
			tool_permissions: { write: 'manual' },
		} );
	} );

	it( 'removes tool_permissions entirely when all actions match saved', () => {
		const draft = { tool_permissions: { read: 'auto' } };
		const saved = {
			tool_permissions: [ { action: 'read', mode: 'auto' } ],
		};
		expect( pruneDraft( draft, saved ) ).toEqual( {} );
	} );
} );

describe( 'addToDraft', () => {
	it( 'merges two successive permission changes into one object', () => {
		const draft = { tool_permissions: { read: 'manual' } };
		const patch = { tool_permissions: { write: 'manual' } };
		const saved = {
			tool_permissions: [
				{ action: 'read', mode: 'auto' },
				{ action: 'write', mode: 'auto' },
			],
		};
		const result = addToDraft( draft, patch, saved );
		expect( result.tool_permissions ).toEqual( {
			read: 'manual',
			write: 'manual',
		} );
	} );

	it( 'removes a setting restored to its saved value', () => {
		const draft = { site_voice: 'casual' };
		const patch = { site_voice: 'formal' };
		const saved = { site_voice: 'formal' };
		expect( addToDraft( draft, patch, saved ) ).toEqual( {} );
	} );

	it( 'overwrites an earlier permission change when the later one matches saved', () => {
		const draft = { tool_permissions: { read: 'manual' } };
		const patch = { tool_permissions: { read: 'auto' } };
		const saved = {
			tool_permissions: [ { action: 'read', mode: 'auto' } ],
		};
		expect( addToDraft( draft, patch, saved ) ).toEqual( {} );
	} );
} );
