/**
 * The few messages of MCP Apps the card needs, to and from the app around it.
 */

const waiting = new Map();
// A Map, so that a message cannot name something every object has.
const handlers = new Map( [
	[ 'ping', () => {} ],
	[ 'ui/resource-teardown', () => {} ],
] );
let lastId = 0;

const send = ( message ) =>
	window.parent.postMessage( { jsonrpc: '2.0', ...message }, '*' );

/**
 * Tell the app something it does not answer.
 *
 * @param {string} method Message.
 * @param {Object} params What it carries.
 */
export function notify( method, params ) {
	send( { method, params } );
}

/**
 * Ask the app something.
 *
 * @param {string} method Message.
 * @param {Object} params What it carries.
 * @return {Promise<Object>} Its answer.
 */
export function request( method, params ) {
	const id = ++lastId;
	send( { id, method, params } );
	return new Promise( ( resolve, reject ) => {
		const timer = setTimeout( () => {
			waiting.delete( id );
			reject( new Error( 'Request timed out' ) );
		}, 30000 );
		waiting.set( id, {
			resolve: ( value ) => {
				clearTimeout( timer );
				resolve( value );
			},
			reject: ( reason ) => {
				clearTimeout( timer );
				reject( reason );
			},
		} );
	} );
}

/**
 * Say what to do when the app sends a message.
 *
 * @param {string}   method  Message.
 * @param {Function} handler Gets what it carries.
 */
export function on( method, handler ) {
	handlers.set( method, handler );
}

window.addEventListener( 'message', ( { source, data } ) => {
	if ( source !== window.parent || data?.jsonrpc !== '2.0' ) {
		return;
	}
	const { id, method, params, result, error } = data;
	if ( method ) {
		const handler = handlers.get( method );
		const handled = typeof handler === 'function';
		if ( handled ) {
			handler( params );
		}
		if ( id !== undefined ) {
			send(
				handled
					? { id, result: {} }
					: { id, error: { code: -32601, message: 'Not handled' } }
			);
		}
		return;
	}
	const reply = waiting.get( id );
	waiting.delete( id );
	if ( error ) {
		reply?.reject( new Error( error.message ) );
	} else {
		reply?.resolve( result );
	}
} );

/**
 * @return {Promise<Object>} What the app says about itself, its theme among it.
 */
export async function connect() {
	const host = await request( 'ui/initialize', {
		protocolVersion: '2026-01-26',
		appInfo: { name: 'Plume', version: '1' },
		appCapabilities: {},
	} );
	notify( 'ui/notifications/initialized', {} );
	return host;
}

/**
 * Call one of the site's tools. A busy site is asked once more.
 *
 * @param {string} name Tool.
 * @param {Object} args Arguments.
 * @return {Promise<Object>} What it answered.
 */
export async function callTool( name, args ) {
	for ( let attempt = 0; ; attempt++ ) {
		const result = await request( 'tools/call', {
			name,
			arguments: args,
		} );
		if ( ! result?.isError ) {
			return (
				result.structuredContent ??
				JSON.parse( result.content[ 0 ].text )
			);
		}
		if ( attempt > 0 ) {
			throw new Error( result.content?.[ 0 ]?.text );
		}
		await new Promise( ( resolve ) => setTimeout( resolve, 1500 ) );
	}
}
