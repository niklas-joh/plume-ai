// src/pictures.ts
//
// Everything about the AI that draws pictures for POST /v1/images: what a request may ask for,
// the check of its words, and the drawing. The route itself, with sign-in, limits and credits, is
// handlePicture() in index.ts. Another AI means changing this file only.
//
// A description is never logged or stored, and neither is a picture. Of an error only the name is
// logged, because its message can repeat what was sent.

import { normaliseSurface } from './metrics';
import type { Env } from './types';

/** Who runs the picture AI, for the statistics. @since NEXT_VERSION */
export const PICTURE_PROVIDER = 'cloudflare';

/** The AI that draws. @since NEXT_VERSION */
export const PICTURE_MODEL = '@cf/black-forest-labs/flux-2-klein-4b';

/** The AI that reads the description first. */
const SAFETY_MODEL = '@cf/meta/llama-guard-3-8b';

/**
 * Time for the check and the drawing together. Cloudflare gives a request 30 seconds after its
 * caller hangs up, so this leaves room to take the credits or give them back.
 */
const PICTURE_TIMEOUT_MS = 20_000;

/** Longest description accepted: what the Images screen can send, look included. */
const MAX_PROMPT_CHARACTERS = 4_000;

/**
 * Largest request body in bytes. WordPress writes a letter outside ASCII as six.
 *
 * @since NEXT_VERSION
 */
export const PICTURE_MAX_BODY_BYTES = 32_768;

/** The shapes on offer, in pixels: both sides a multiple of 16, close to one megapixel at most. */
const SHAPES: ReadonlyMap< unknown, { width: number; height: number } > = new Map( [
	[ '16:9', { width: 1280, height: 720 } ],
	[ '9:16', { width: 720, height: 1280 } ],
	[ '4:3', { width: 1152, height: 864 } ],
	[ '1:1', { width: 1024, height: 1024 } ],
] );

/** A request that may be drawn. @since NEXT_VERSION */
export interface PictureRequest {
	prompt: string;
	width: number;
	height: number;
	/** Plugin screen it came from, for the statistics; '' when unknown. */
	surface: string;
}

/** What came of a request. `code` names the step that failed. @since NEXT_VERSION */
export type PictureResult =
	| { kind: 'drawn'; image: string }
	| { kind: 'refused' }
	| { kind: 'failed'; code: 'upstream_safety' | 'upstream_picture' };

/**
 * Read a request body. Fields it does not know, such as a model or a size, are ignored.
 *
 * @since NEXT_VERSION
 * @param {string} text Request body.
 * @return {PictureRequest|null} The request, or null when it cannot be drawn.
 */
export function parsePicture( text: string ): PictureRequest | null {
	let body: Record< string, unknown > | null;
	try {
		body = JSON.parse( text );
	} catch {
		// The message is dropped: it can quote the description.
		return null;
	}
	const shape = SHAPES.get( body?.aspect_ratio );
	const prompt = typeof body?.prompt === 'string' ? body.prompt.trim() : '';
	if ( ! shape || prompt === '' || prompt.length > MAX_PROMPT_CHARACTERS ) {
		return null;
	}
	return { prompt, ...shape, surface: normaliseSurface( body?.surface ) };
}

/**
 * Whether the words may be drawn. Throws on any answer that is neither yes nor no, so that a
 * change at the AI's end stops pictures instead of letting everything through or blaming the site.
 *
 * @param {Env}         env    Worker environment.
 * @param {string}      prompt The exact text that will be drawn.
 * @param {AbortSignal} signal Ends the call when time is up.
 * @return {Promise<boolean>} True when the check calls the text safe.
 */
async function wordsAreSafe( env: Env, prompt: string, signal: AbortSignal ): Promise< boolean > {
	const { response } = await env.AI.run(
		SAFETY_MODEL,
		{ messages: [ { role: 'user', content: prompt } ] },
		{ signal }
	);
	// "safe", or "unsafe" with the category on a line of its own, after blank lines.
	const verdict = typeof response === 'string' ? response.trim() : '';
	if ( verdict === 'safe' ) {
		return true;
	}
	if ( /^unsafe\b/.test( verdict ) ) {
		return false;
	}
	throw new TypeError( 'unreadable safety verdict' );
}

/**
 * Draw one picture.
 *
 * @param {Env}            env    Worker environment.
 * @param {PictureRequest} asked  The request.
 * @param {AbortSignal}    signal Ends the call when time is up.
 * @return {Promise<string>} The picture, a JPEG in base64.
 */
async function draw( env: Env, asked: PictureRequest, signal: AbortSignal ): Promise< string > {
	const form = new FormData();
	form.append( 'prompt', asked.prompt );
	form.append( 'width', String( asked.width ) );
	form.append( 'height', String( asked.height ) );
	// The binding takes the packed form and its boundary, not the form itself.
	const packed = new Response( form );
	const { image } = await env.AI.run(
		PICTURE_MODEL,
		{
			multipart: {
				body: packed.body ?? undefined,
				contentType: packed.headers.get( 'content-type' ) ?? undefined,
			},
		},
		{ signal }
	);
	if ( typeof image !== 'string' || image === '' ) {
		throw new TypeError( 'no picture in the answer' );
	}
	return image;
}

/**
 * Check the words and, only when they are safe, draw them. Never throws.
 *
 * @since NEXT_VERSION
 * @param {Env}            env   Worker environment.
 * @param {PictureRequest} asked The request.
 * @return {Promise<PictureResult>} The picture, a refusal, or the step that failed.
 */
export async function makePicture( env: Env, asked: PictureRequest ): Promise< PictureResult > {
	let code: 'upstream_safety' | 'upstream_picture' = 'upstream_safety';
	const clock = new AbortController();
	const { signal } = clock;
	const timer = setTimeout( () => clock.abort(), PICTURE_TIMEOUT_MS );
	// Raced as well as passed on, so that an AI call that ignores the signal cannot
	// outlast the limit.
	const timeUp = new Promise< never >( ( _resolve, reject ) => {
		signal.addEventListener( 'abort', () => reject( signal.reason ) );
	} );
	const checkAndDraw = async (): Promise< PictureResult > => {
		if ( ! ( await wordsAreSafe( env, asked.prompt, signal ) ) ) {
			return { kind: 'refused' };
		}
		signal.throwIfAborted();
		code = 'upstream_picture';
		return { kind: 'drawn', image: await draw( env, asked, signal ) };
	};
	try {
		return await Promise.race( [ checkAndDraw(), timeUp ] );
	} catch ( error ) {
		// eslint-disable-next-line no-console
		console.error( 'picture: failed', {
			code,
			name: ( error as { name?: unknown } )?.name,
		} );
		return { kind: 'failed', code };
	} finally {
		clearTimeout( timer );
	}
}
