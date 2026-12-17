// src/strictSchema.ts
//
// The strict form of a tool's parameter schema, for Anthropic's `strict: true`.
//
// A mirror of includes/Tools/StrictSchema.php and of the selection in
// ToolWireFormat::claude() in the plugin. Both are tested against
// tests/fixtures/strict-tools.json in the repo root, so change them together.

/** Most strict tools one request may carry (Anthropic's limit). */
export const MAX_STRICT_TOOLS = 20;

/** Deepest nesting of objects and arrays made strict. Deeper schemas are sent plain. */
export const MAX_STRICT_DEPTH = 8;

/** Most optional parameters across every strict tool in one request (Anthropic's limit). */
export const MAX_STRICT_OPTIONAL = 24;

/**
 * Tools made strict first when a request is near the limits, so a tool added by
 * someone else can never push a chat tool out. The same four tools as
 * EAGER_STREAM_TOOLS in providers.ts and PRIORITY_TOOLS in ToolWireFormat.php.
 */
const PRIORITY_TOOLS: readonly string[] = [
	'chat_response',
	'plan_post',
	'plan_update',
	'submit_post_content',
];

// Keywords the strict form keeps.
const ALLOWED = [
	'type',
	'properties',
	'required',
	'items',
	'enum',
	'description',
	'additionalProperties',
];

// Keywords strict does not enforce. Dropped from the strict form. The plugin's
// ToolGate still enforces the numeric ones from the canonical schema.
const STRIPPED = [
	'minimum',
	'maximum',
	'exclusiveMinimum',
	'exclusiveMaximum',
	'multipleOf',
	'minLength',
	'maxLength',
	'minItems',
	'maxItems',
	'default',
];

const TYPES = [ 'object', 'array', 'string', 'integer', 'number', 'boolean' ];

type Json = Record< string, unknown >;

function isObject( value: unknown ): value is Json {
	return typeof value === 'object' && value !== null && ! Array.isArray( value );
}

function shown( value: unknown ): string {
	return String( value );
}

function convert(
	node: unknown,
	count: { optional: number },
	depth: number
): Json | null {
	if (
		depth > MAX_STRICT_DEPTH ||
		! isObject( node ) ||
		typeof node.type !== 'string' ||
		! TYPES.includes( node.type )
	) {
		return null;
	}
	for ( const keyword of Object.keys( node ) ) {
		if ( ! ALLOWED.includes( keyword ) && ! STRIPPED.includes( keyword ) ) {
			return null;
		}
	}

	const out: Json = {};
	for ( const keyword of ALLOWED ) {
		if ( keyword in node ) {
			out[ keyword ] = node[ keyword ];
		}
	}
	delete out.properties;
	delete out.items;
	delete out.additionalProperties;

	const def = node.default;
	if (
		'default' in node &&
		( typeof def === 'string' ||
			typeof def === 'number' ||
			typeof def === 'boolean' )
	) {
		out.description = `${ typeof out.description === 'string' ? out.description : '' } Defaults to ${ shown( def ) }.`.trim();
	}

	if ( node.type === 'array' ) {
		const items = convert( node.items, count, depth + 1 );
		if ( items === null ) {
			return null;
		}
		out.items = items;
	}

	if ( node.type === 'object' ) {
		if (
			'additionalProperties' in node &&
			node.additionalProperties !== false
		) {
			return null;
		}
		// A null prototype keeps a property called __proto__ an ordinary key.
		const properties: Json = Object.create( null );
		const source = isObject( node.properties ) ? node.properties : {};
		for ( const [ name, property ] of Object.entries( source ) ) {
			const converted = convert( property, count, depth + 1 );
			if ( converted === null ) {
				return null;
			}
			properties[ name ] = converted;
		}
		const names = Object.keys( properties );
		const required = (
			Array.isArray( node.required ) ? node.required : []
		)
			.map( String )
			.filter( ( name ) => names.includes( name ) );
		count.optional += names.length - required.length;
		out.properties = properties;
		out.required = required;
		out.additionalProperties = false;
	}

	return out;
}

/**
 * The strict form of one tool's parameters.
 *
 * @param {unknown} parameters Canonical parameters (an object schema).
 * @return {{schema: Json, optional: number} | null} Null when the schema is outside the strict subset.
 */
export function deriveStrictSchema(
	parameters: unknown
): { schema: Json; optional: number } | null {
	const count = { optional: 0 };
	// Only these three keys go into the schema, as ToolWireFormat::schema() does.
	const schema = convert(
		isObject( parameters )
			? {
					type: 'object',
					properties: parameters.properties ?? {},
					required: parameters.required ?? [],
			  }
			: null,
		count,
		0
	);
	if ( schema === null || schema.type !== 'object' ) {
		return null;
	}
	return { schema, optional: count.optional };
}

/**
 * The strict schema for each tool that gets one, keyed by its position.
 *
 * @param {Array<{name: string, parameters: unknown}>} tools Canonical tools.
 * @return {Map<number, Json>} Strict schema by tool index.
 */
export function strictForms(
	tools: ReadonlyArray< { name: string; parameters: unknown } >
): Map< number, Json > {
	const forms = new Map< number, Json >();
	const priority: number[] = [];
	const rest: number[] = [];
	tools.forEach( ( tool, i ) =>
		( PRIORITY_TOOLS.includes( tool.name ) ? priority : rest ).push( i )
	);
	let optional = 0;
	for ( const i of [ ...priority, ...rest ] ) {
		if ( forms.size >= MAX_STRICT_TOOLS ) {
			break;
		}
		const derived = deriveStrictSchema( tools[ i ].parameters );
		if (
			derived === null ||
			optional + derived.optional > MAX_STRICT_OPTIONAL
		) {
			continue;
		}
		optional += derived.optional;
		forms.set( i, derived.schema );
	}
	return forms;
}
