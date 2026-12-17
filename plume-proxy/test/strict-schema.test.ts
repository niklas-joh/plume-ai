import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { strictForms } from '../src/strictSchema';
import { sanitiseStrictTools, withStrictTools } from '../src/index';
import { buildClaudeRequest, buildGeminiRequest } from '../src/providers';
import { makeCfg } from './helpers/model-config';
import type { Env, ProxyRequest } from '../src/types';

// The same file backs tests/Unit/Tools/StrictSchemaTest.php in the plugin, so
// the PHP and TypeScript forms cannot drift apart. Change both together.
const fixture = JSON.parse(
	readFileSync(
		new URL( '../../tests/fixtures/strict-tools.json', import.meta.url ),
		'utf8'
	)
) as {
	cases: Array< {
		name: string;
		tools: Array< { name: string; parameters: unknown } >;
		expected?: Array< unknown | null >;
		strict_indexes?: number[];
	} >;
};

const env = { ANTHROPIC_API_KEY: 'k' } as unknown as Env;

describe( 'strict tool schemas (shared fixture)', () => {
	for ( const c of fixture.cases ) {
		it( c.name, () => {
			const forms = strictForms( c.tools );
			if ( c.expected ) {
				c.expected.forEach( ( expected, i ) => {
					if ( expected === null ) {
						expect( forms.has( i ) ).toBe( false );
					} else {
						expect( forms.get( i ) ).toEqual( expected );
					}
				} );
			} else {
				expect( [ ...forms.keys() ].sort( ( a, b ) => a - b ) ).toEqual(
					c.strict_indexes
				);
			}
		} );
	}
} );

describe( 'managed Claude request', () => {
	const tools = fixture.cases[ 0 ].tools.map( ( t ) => ( {
		name: t.name,
		description: 'd',
		parameters: t.parameters,
	} ) ) as ProxyRequest[ 'tools' ];
	const body = { messages: [], tools } as unknown as ProxyRequest;

	it( 'sends strict beside eager_input_streaming when streaming', () => {
		const { init } = buildClaudeRequest( body, 'claude-sonnet-4-6', 100, env, { stream: true } );
		const sent = JSON.parse( init.body as string ).tools[ 0 ];
		expect( sent.strict ).toBe( true );
		expect( sent.eager_input_streaming ).toBe( true );
		expect( sent.input_schema.additionalProperties ).toBe( false );
		expect( sent.input_schema.properties.count ).not.toHaveProperty( 'maximum' );
	} );

	it( 'sends plain definitions when the switch is off', () => {
		const off = withStrictTools( body, { ...makeCfg(), strictTools: false } );
		const { init } = buildClaudeRequest( off, 'claude-sonnet-4-6', 100, env );
		const sent = JSON.parse( init.body as string ).tools[ 0 ];
		expect( sent ).not.toHaveProperty( 'strict' );
		expect( sent.input_schema.properties.count.maximum ).toBe( 20 );
	} );

	it( 'never reads a strict flag the client sent as on', () => {
		const sneaky = {
			...body,
			tools: [ { ...tools![ 0 ], strict: true, parameters: { properties: { m: { type: 'object', additionalProperties: { type: 'string' } } } } } ],
		} as unknown as ProxyRequest;
		const decided = withStrictTools( sneaky, makeCfg() );
		expect( decided.tools![ 0 ] ).not.toHaveProperty( 'strict' );
		const { init } = buildClaudeRequest( decided, 'claude-sonnet-4-6', 100, env );
		expect( JSON.parse( init.body as string ).tools[ 0 ] ).not.toHaveProperty( 'strict' );
	} );

	it( 'leaves a request without tools alone', () => {
		const none = { messages: [] } as unknown as ProxyRequest;
		expect( withStrictTools( none, makeCfg() ) ).toBe( none );
	} );
} );

describe( 'strict_tools switch', () => {
	it( 'is on when absent or exactly true, off for anything else', () => {
		expect( sanitiseStrictTools( undefined ) ).toBe( true );
		expect( sanitiseStrictTools( true ) ).toBe( true );
		for ( const v of [ false, null, 'true', 1, 0, {} ] ) {
			expect( sanitiseStrictTools( v ) ).toBe( false );
		}
	} );
} );

describe( 'meta_fields as key and value pairs on other providers', () => {
	const pairsTool = fixture.cases[ 0 ].tools[ 0 ];
	const body = {
		messages: [ { role: 'user', content: 'hi' } ],
		tools: [ { name: pairsTool.name, description: 'd', parameters: pairsTool.parameters } ],
	} as unknown as ProxyRequest;

	it( 'Gemini keeps the pair fields and drops only additionalProperties', () => {
		const { init } = buildGeminiRequest( body, 'gemini-3.1-flash-lite', 100, {
			GEMINI_API_KEY: 'k',
		} as unknown as Env );
		const sent = JSON.parse( init.body as string );
		const meta =
			sent.tools[ 0 ].functionDeclarations[ 0 ].parameters.properties.meta_fields;
		expect( Object.keys( meta.items.properties ).sort() ).toEqual( [ 'key', 'value' ] );
		expect( meta.items.required ).toEqual( [ 'key', 'value' ] );
		expect( JSON.stringify( sent.tools ) ).not.toContain( 'additionalProperties' );
	} );
} );
