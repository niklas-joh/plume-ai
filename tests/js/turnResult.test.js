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
		tools_called: [ 'generate_seo_meta', 'plan_post' ],
		id: 41,
		steps: [
			{
				tool: 'generate_seo_meta',
				label: 'Writing SEO details',
				ok: true,
			},
		],
		post_actions: [ { action: 'seo_applied', post_id: 7 } ],
		// Extra keys of a streaming `done` payload are ignored.
		status: 'done',
		run_id: 'r1',
	};

	it( 'builds the message with its id, steps and post_actions', () => {
		expect( toAssistantMessage( body ) ).toEqual( {
			id: 41,
			localKey: expect.stringMatching( /^local-\d+$/ ),
			role: 'assistant',
			content: 'Done.',
			model: 'claude-x',
			model_label: 'Claude X',
			credits: 2,
			pending_plan: null,
			steps: [
				{
					tool: 'generate_seo_meta',
					label: 'Writing SEO details',
					ok: true,
				},
			],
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
		expect( message.steps ).toEqual( [] );
		expect( message.pending_plan ).toBeNull();
		expect( message ).not.toHaveProperty( 'id' );
	} );
} );

describe( 'toAssistantMessage tokens', () => {
	it( 'adds the prompt and completion tokens of a live reply', () => {
		expect(
			toAssistantMessage( {
				content: 'Hi',
				prompt_tokens: 1000,
				completion_tokens: '240',
			} ).tokens
		).toBe( 1240 );
	} );

	it( 'leaves tokens out when the reply has none', () => {
		expect( toAssistantMessage( { content: 'Hi' } ) ).not.toHaveProperty(
			'tokens'
		);
	} );
} );

it( 'keeps the page a reply wrote, so its card is shown', () => {
	const card = { id: 'abc', title: 'Contact us', sections: 3 };

	expect(
		toAssistantMessage( { content: 'Ready', page_card: card } ).page_card
	).toEqual( card );
	expect( toAssistantMessage( { content: 'Hi' } ) ).not.toHaveProperty(
		'page_card'
	);
} );

it( 'keeps the card that leads to another screen', () => {
	const card = { title: 'Found it', button: 'Look', url: '/wp-admin/' };

	expect(
		toAssistantMessage( { content: 'Found it', link_card: card } ).link_card
	).toEqual( card );
	expect( toAssistantMessage( { content: 'Hi' } ) ).not.toHaveProperty(
		'link_card'
	);
} );
