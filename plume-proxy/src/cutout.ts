// src/cutout.ts
//
// Everything about taking the background away from a photo for POST /v1/images/background:
// which files are accepted and the Cloudflare Images call. The route itself, with sign-in, the
// switch and the limits, is handleCutout() in index.ts.
//
// A photo is never logged or stored, and neither is the result. Of an error only the name and
// Cloudflare's number are logged, because its message can repeat what was sent.

import type { Env } from './types';

/** Who takes the background away, for the statistics. @since NEXT_VERSION */
export const CUTOUT_PROVIDER = 'cloudflare';

/** What does it, for the statistics. @since NEXT_VERSION */
export const CUTOUT_MODEL = 'images-segment-foreground';

/** Largest photo accepted, in bytes. The Images binding takes up to 20 MB. @since NEXT_VERSION */
export const CUTOUT_MAX_BYTES = 10 * 1024 * 1024;

/** Cloudflare's number for "the free plan's transformations of this month are used". */
const MONTH_USED_UP = 9422;

/**
 * What came of a photo.
 *
 * @since NEXT_VERSION
 */
export type CutoutResult =
	| { kind: 'done'; image: ReadableStream }
	| { kind: 'failed'; monthUsedUp: boolean };

/**
 * Whether the bytes start as a JPEG, PNG or WebP file does. Checked before a place in the
 * limits is taken, so anything else costs nothing.
 *
 * @since NEXT_VERSION
 * @param {Uint8Array} bytes Request body.
 * @return {boolean} True for the three kinds accepted.
 */
export function isPhoto( bytes: Uint8Array ): boolean {
	const starts = ( signature: number[], at = 0 ) =>
		signature.every( ( byte, index ) => bytes[ at + index ] === byte );

	return (
		starts( [ 0xff, 0xd8, 0xff ] ) ||
		starts( [ 0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a ] ) ||
		// "RIFF", four bytes of length, then "WEBP".
		( starts( [ 0x52, 0x49, 0x46, 0x46 ] ) &&
			starts( [ 0x57, 0x45, 0x42, 0x50 ], 8 ) )
	);
}

/**
 * Have Cloudflare Images make the background transparent.
 *
 * @since NEXT_VERSION
 * @param {ImagesBinding} images The Images binding.
 * @param {Uint8Array}    bytes  The photo.
 * @return {Promise<CutoutResult>} A WebP with a transparent background, or the failure.
 */
export async function removeBackground(
	images: NonNullable< Env[ 'IMAGES' ] >,
	bytes: Uint8Array
): Promise< CutoutResult > {
	try {
		const result = await images
			.input( new Response( bytes ).body as ReadableStream< Uint8Array > )
			.transform( { segment: 'foreground' } )
			.output( { format: 'image/webp', quality: 90 } );
		const response = result.response();
		if ( response.ok && response.body ) {
			return { kind: 'done', image: response.body };
		}
		// eslint-disable-next-line no-console
		console.error( 'cutout: no picture came back', { status: response.status } );
		return { kind: 'failed', monthUsedUp: false };
	} catch ( error ) {
		const { name, code } = ( error ?? {} ) as { name?: unknown; code?: unknown };
		// eslint-disable-next-line no-console
		console.error( 'cutout: failed', { name, code } );
		return { kind: 'failed', monthUsedUp: code === MONTH_USED_UP };
	}
}
