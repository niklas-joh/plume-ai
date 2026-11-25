/**
 * Unit tests for the Chat turn-to-message hook point.
 *
 * @see src/admin/components/Chat/turnResult.js
 */
import { toAssistantMessage } from '../../src/admin/components/Chat/turnResult';

describe( 'toAssistantMessage', () => {
	const body = {
		content: 'Done.',
		model: 'claude-x',
		model_label: 'Claude X',
		credits: 2,
		pending_plan: null,
		tools_called: [ 'chat_response', 'generate_seo_meta', 'plan_post' ],
		post_actions: [ { action: 'seo_applied', post_id: 7 } ],
		// Extra keys of a streaming `done` payload are ignored.
		status: 'done',
		run_id: 'r1',
	};

	it( 'builds the same message as before, plus post_actions', () => {
		expect( toAssistantMessage( body ) ).toEqual( {
			role: 'assistant',
			content: 'Done.',
			model: 'claude-x',
			model_label: 'Claude X',
			credits: 2,
			pending_plan: null,
			tools_used: [ 'generate_seo_meta' ],
			post_actions: [ { action: 'seo_applied', post_id: 7 } ],
		} );
	} );

	it.each( [
		[ 'missing', undefined ],
		[ 'not an array', { action: 'seo_applied' } ],
	] )( 'gives no post actions when they are %s', ( _label, value ) => {
		const message = toAssistantMessage( {
			content: 'Hi',
			post_actions: value,
		} );
		expect( message.post_actions ).toEqual( [] );
		expect( message.tools_used ).toBeNull();
		expect( message.pending_plan ).toBeNull();
	} );
} );
