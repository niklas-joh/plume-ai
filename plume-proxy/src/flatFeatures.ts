// src/flatFeatures.ts
//
// SEO, Images and Generator requests have a fixed credit price, so the Worker
// only accepts the shape the plugin sends for them: one system text, one user
// message and, for SEO, the featured image. Chat is priced by its tokens and is
// never touched here.
//
// Every limit is at or above the largest value a released plugin version sends.
// A plugin change that needs more must raise the Worker's limit and be deployed
// first. Longer text is shortened rather than refused, so that no version ever
// meets an error it cannot explain to the person using it.

import type { MessageParam, ProxyRequest, SystemBlock } from './types';

/**
 * The features billed a fixed number of credits.
 *
 * @since NEXT_VERSION
 */
export type FlatFeature = Exclude< ProxyRequest[ 'feature' ], 'chat' >;

/**
 * Per feature limits. Text is measured in UTF-8 bytes after the JSON is decoded,
 * so how the sender escaped it makes no difference. `maxTokens` follows the
 * plugin: `SeoModule` asks for 512, `ImagesModule` for 400 and
 * `GeneratorModule::MAX_OUTPUT_TOKENS` is 4096.
 *
 * @since NEXT_VERSION
 */
export const FLAT_LIMITS: Record<
	FlatFeature,
	{ userBytes: number; systemBytes: number; maxTokens: number }
> = {
	seo: { userBytes: 32_768, systemBytes: 4_096, maxTokens: 512 },
	images: { userBytes: 32_768, systemBytes: 4_096, maxTokens: 512 },
	// The system prompt carries the site voice, whose fields have no length limit.
	generator: { userBytes: 32_768, systemBytes: 32_768, maxTokens: 4_096 },
};

/**
 * Credits' worth of replies with no text a site may receive in a month before
 * SEO and Generator pause. Such a reply is not charged, and each one counts the
 * fee it would have cost.
 *
 * @since NEXT_VERSION
 */
export const UNCHARGED_LIMIT = 100;

/**
 * How long a running call's fee counts towards `UNCHARGED_LIMIT` if the Worker
 * never says how it ended (an invocation the platform stopped, say). Longer
 * than any call takes, so a lost one cannot pause a site for the month.
 *
 * @since NEXT_VERSION
 */
export const UNCHARGED_HOLD_MS = 10 * 60 * 1000;

/**
 * What the person is told when the calls already running could take the site
 * to `UNCHARGED_LIMIT`, so this one has to wait for them.
 *
 * @since NEXT_VERSION
 */
export const UNCHARGED_BUSY_TEXT =
	'Several SEO or Generator requests are already running for this site. Please try again in a moment. Nothing was charged.';

/** Error code of the refusal above. @since NEXT_VERSION */
export const UNCHARGED_BUSY_CODE = 'requests_busy';

/**
 * What the person is told once `UNCHARGED_LIMIT` is reached. Plugin versions
 * show the Worker's text for this code, so it is written to be read.
 *
 * @since NEXT_VERSION
 */
export const UNCHARGED_LIMIT_TEXT =
	'The AI model has returned no text many times this month, so this feature is paused until next month. Nothing was charged. Chat still works, and so does your own API key.';

/** Error code of the refusal above. @since NEXT_VERSION */
export const UNCHARGED_LIMIT_CODE = 'empty_answer_limit';

/**
 * A byte allowance shared by several pieces of text, taken in order. The cut
 * never splits a character.
 */
function textBudget( maxBytes: number ) {
	const encoder = new TextEncoder();
	const buffer = new Uint8Array( maxBytes );
	let left = maxBytes;
	const budget = {
		clipped: false,
		take( text: string ): string {
			// encodeInto() stops before a character that does not fit.
			const { read, written } = encoder.encodeInto(
				text,
				buffer.subarray( 0, left )
			);
			left -= written ?? 0;
			const taken = read ?? 0;
			if ( taken < text.length ) {
				budget.clipped = true;
			}
			return text.slice( 0, taken );
		},
	};
	return budget;
}

function isRecord( value: unknown ): value is Record< string, unknown > {
	return !! value && typeof value === 'object' && ! Array.isArray( value );
}

function isImageData( mime: unknown, data: unknown ): boolean {
	return (
		typeof mime === 'string' &&
		mime.startsWith( 'image/' ) &&
		typeof data === 'string'
	);
}

/**
 * Rebuild an inline image in whichever of the plugin's three shapes it came in,
 * or return null for anything else (documents, remote addresses and so on).
 */
function inlineImage(
	block: Record< string, unknown >
): Record< string, unknown > | null {
	// Claude.
	const source = block.source;
	if (
		block.type === 'image' &&
		isRecord( source ) &&
		source.type === 'base64' &&
		isImageData( source.media_type, source.data )
	) {
		return {
			type: 'image',
			source: {
				type: 'base64',
				media_type: source.media_type,
				data: source.data,
			},
		};
	}
	// OpenAI.
	const imageUrl = block.image_url;
	if (
		block.type === 'image_url' &&
		isRecord( imageUrl ) &&
		typeof imageUrl.url === 'string' &&
		imageUrl.url.startsWith( 'data:image/' )
	) {
		// detail:'low' is intentional — fixed price features downgrade quality to control cost.
		return {
			type: 'image_url',
			image_url: { url: imageUrl.url, detail: 'low' },
		};
	}
	// Gemini.
	const inline = block.inline_data;
	if ( isRecord( inline ) && isImageData( inline.mime_type, inline.data ) ) {
		return {
			inline_data: { mime_type: inline.mime_type, data: inline.data },
		};
	}
	return null;
}

/** Keep the text blocks and, where allowed, the first inline image. */
function shapeBlocks(
	blocks: unknown[],
	budget: ReturnType< typeof textBudget >,
	allowImage: boolean
): Array< Record< string, unknown > > {
	const shaped: Array< Record< string, unknown > > = [];
	let hasImage = false;
	for ( const block of blocks ) {
		if ( ! isRecord( block ) ) {
			continue;
		}
		const isText = block.type === 'text' || block.type === undefined;
		if ( isText && typeof block.text === 'string' ) {
			const text = budget.take( block.text );
			if ( text ) {
				// A Gemini part has no type, and must keep none.
				shaped.push( block.type ? { type: 'text', text } : { text } );
			}
		} else if ( allowImage && ! hasImage ) {
			const image = inlineImage( block );
			if ( image ) {
				shaped.push( image );
				hasImage = true;
			}
		}
	}
	return shaped;
}

function userMessage(
	message: Record< string, unknown >,
	budget: ReturnType< typeof textBudget >,
	allowImage: boolean
): MessageParam {
	if ( Array.isArray( message.parts ) ) {
		return {
			role: 'user',
			parts: shapeBlocks( message.parts, budget, allowImage ),
		};
	}
	const { content } = message;
	if ( Array.isArray( content ) ) {
		return {
			role: 'user',
			content: shapeBlocks( content, budget, allowImage ),
		};
	}
	return {
		role: 'user',
		content: typeof content === 'string' ? budget.take( content ) : '',
	};
}

function systemPrompt(
	system: unknown,
	budget: ReturnType< typeof textBudget >
): ProxyRequest[ 'system' ] {
	if ( typeof system === 'string' ) {
		return budget.take( system );
	}
	if ( ! Array.isArray( system ) ) {
		return undefined;
	}
	const blocks = system.filter( isRecord );
	const text = budget.take(
		blocks
			.map( ( block ) =>
				typeof block.text === 'string' ? block.text : ''
			)
			.join( '' )
	);
	if ( ! text ) {
		return undefined;
	}
	const block: SystemBlock = { type: 'text', text };
	if ( blocks.some( ( b ) => b.cache_control ) ) {
		block.cache_control = { type: 'ephemeral' };
	}
	return [ block ];
}

/**
 * Reduce a fixed price request to what the plugin sends: one system text and
 * the last user message, with no tools and with text inside `FLAT_LIMITS`. A
 * request the plugin built comes out unchanged, and a chat request is returned
 * as it is.
 *
 * @since NEXT_VERSION
 * @param {ProxyRequest} body Request as received, with a validated `feature`.
 * @return {ProxyRequest} The request to serve.
 */
export function limitFlatRequest( body: ProxyRequest ): ProxyRequest {
	const { feature } = body;
	if ( feature === 'chat' ) {
		return body;
	}
	const limits = FLAT_LIMITS[ feature ];
	const userText = textBudget( limits.userBytes );
	const systemText = textBudget( limits.systemBytes );

	const history: unknown[] = Array.isArray( body.messages )
		? body.messages
		: [];
	const last = history
		.filter( isRecord )
		.filter( ( message ) => message.role === 'user' )
		.pop();

	const shaped: ProxyRequest = {
		...body,
		messages: last
			? [ userMessage( last, userText, feature === 'seo' ) ]
			: [],
	};
	delete shaped.tools;
	const system = systemPrompt( body.system, systemText );
	if ( system === undefined ) {
		delete shaped.system;
	} else {
		shaped.system = system;
	}

	for ( const [ part, budget ] of [
		[ 'user', userText ],
		[ 'system', systemText ],
	] as const ) {
		if ( budget.clipped ) {
			// eslint-disable-next-line no-console
			console.log( 'flat_request_clipped', { feature, part } );
		}
	}
	return shaped;
}
