#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: stdout carries workflow commands (::warning::) and logs. */
/* eslint-disable no-bitwise -- PNG decoding: CRC-32 and byte-wise filter arithmetic. */
/**
 * PR screenshots: publish, baseline and prune (review aid, never a check).
 *
 * Zero dependencies (node:* built-ins and global fetch only) so the job that
 * holds a write token runs no `npm ci`: the dependency surface stays in the
 * read-only `e2e` job that captures the PNGs.
 *
 * Subcommands:
 *   env               Print the capture environment fingerprint (JSON) to stdout.
 *   summary           Append a per-screen timing/status table to $GITHUB_STEP_SUMMARY.
 *   publish-pr        Push changed/new PNGs to the store branch, write the PR comment.
 *   publish-baseline  Replace `main/` in the store branch with this capture.
 *   prune             Delete closed PRs' folders, keeping the newest galleries.
 *
 * Store branch layout (`gh-pages`, served by GitHub Pages, never merged).
 * CI owns only the `screenshots/` folder, so the rest of the branch stays free
 * for a future site:
 *   screenshots/main/manifest.json, screenshots/main/<viewport>/<id>.png
 *   screenshots/pr-<n>/<headSha>/<viewport>/<id>.png   (only screens that differ from main)
 *   screenshots/pr-<n>/<headSha>/before/<viewport>/<id>.png  (their `main` images, so the
 *                                       gallery still compares after the baseline moves on)
 *   screenshots/pr-<n>/index.html, slides.json          (lightbox gallery)
 *   screenshots/gallery/viewer.{css,js}                 (shared viewer)
 *
 * Everything in the screenshot artefact is PR-controlled, so files are taken
 * only from an allow-list of paths, checked for PNG magic bytes and size, and
 * no file name or artefact text ever reaches the comment markdown.
 */

import { createHash } from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath, pathToFileURL } from 'node:url';
import zlib from 'node:zlib';

export const STORE_BRANCH = 'gh-pages';
/** Folder on the store branch that CI owns; nothing outside it is touched. */
export const STORE_ROOT = 'screenshots';
export const COMMENT_LIMIT = 60000;
export const MAX_PNG_BYTES = 8 * 1024 * 1024;
export const DEFAULT_SCREENS_FILE = 'tests/E2E/playwright/visual/screens.json';
export const MAX_PNG_DIMENSION = 16384;
/** Closed PRs whose gallery stays online, newest (highest number) first. */
export const KEEP_CLOSED_GALLERIES = 20;
// Changed files that can alter what a screen looks like. A PR touching one gets a
// comment even when no captured screen changed, so silence never means "unknown".
const SCREEN_FILE_RE =
	/^(?:src\/|assets\/|includes\/Admin\/|includes\/Modules\/.*Module\.php$|plume-pro\/(?:src|assets|includes\/Admin)\/|tests\/E2E\/playwright\/visual\/)/;
export const MAX_PNG_PIXELS = 32 * 1024 * 1024;

// Pixel comparison (#1120): a per-channel delta up to NOISE_DELTA is
// rendering noise; larger deltas pass only as a sub-pixel shift confined to
// bands of at most MAX_SHIFT_ROWS rows that conserve each column's intensity
// to within SHIFT_EPSILON (rounding in the band plus noise in the two rows
// around it).
export const NOISE_DELTA = 2;
export const MAX_SHIFT_ROWS = 3;
export const SHIFT_EPSILON = 2 * NOISE_DELTA + MAX_SHIFT_ROWS;

// Speckles: a cluster of at most SPECKLE_MAX_PIXELS touching pixels, none off
// by more than SPECKLE_MAX_DELTA levels (out of 255), is the antialiasing of a
// glyph or corner edge landing one pixel differently, not a change a person
// can see. If more than SPECKLE_BUDGET pixels are speckles the screen is not
// treated as noisy: that many faint dots together are a real, subtle change.
export const SPECKLE_MAX_PIXELS = 4;
export const SPECKLE_MAX_DELTA = 16;
export const SPECKLE_BUDGET = 32;

// Faint edges: antialiased curves (an icon's circle, a rounded corner) can land
// a little differently when the runner's processor differs from the baseline's
// (#1538: 93 pixels around the admin bar search icon, none off by more than 47
// levels, on a screen the PR could not touch). Such a cluster of changed pixels
// (pixels at most EDGE_RADIUS apart belong together) is ignored only if all of
// these hold, which together mean "a thin edge moved, nothing was added,
// removed or recoloured":
//  - it fits in an EDGE_MAX_BOX square and no pixel is off by more than
//    EDGE_MAX_DELTA levels;
//  - per colour channel the signed change nets out to at most EDGE_MAX_NET of
//    the total change (ink moved, none appeared or vanished);
//  - after averaging over a (2 * EDGE_BLUR_RADIUS + 1) square window no pixel
//    is still off by more than EDGE_MAX_BLURRED levels. A shifted edge averages
//    away (#1538: 8 levels); a swapped icon or a recoloured area does not
//    (a faint icon swapped for another: about 40 levels).
// Together the ignored clusters may cover at most EDGE_BUDGET pixels, else the
// screen is treated as really changed.
export const EDGE_RADIUS = 3;
export const EDGE_MAX_BOX = 48;
export const EDGE_MAX_DELTA = 64;
export const EDGE_MAX_NET = 0.35;
export const EDGE_BLUR_RADIUS = 2;
export const EDGE_MAX_BLURRED = 12;
export const EDGE_BUDGET = 400;
// Stops a hostile capture that differs everywhere from costing a long scan.
export const EDGE_MAX_CLUSTERS = 200;

// Highlight boxes (gallery): changed pixels less than about twice BOX_GAP
// pixels apart share one box, each box is padded by BOX_PAD, and a screen never
// carries more than MAX_BOXES (past that, all of them become one covering box).
export const BOX_GAP = 16;
export const BOX_PAD = 6;
export const MAX_BOXES = 12;

const PNG_MAGIC = Buffer.from( [
	0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a,
] );
const ID_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const SHA_RE = /^[0-9a-f]{40}$/;
const HASH_RE = /^[0-9a-f]{64}$/;
const REPO_RE = /^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/;
const ENV_KEYS = [ 'runnerImage', 'fonts', 'playwright', 'cpu' ];
const ENV_LABELS = {
	runnerImage: 'runner image',
	fonts: 'installed fonts',
	playwright: 'Playwright version',
	cpu: 'processor',
};
const CRC_TABLE = ( () => {
	const table = new Uint32Array( 256 );
	for ( let n = 0; n < 256; n++ ) {
		let c = n;
		for ( let k = 0; k < 8; k++ ) {
			c = c & 1 ? 0xedb88320 ^ ( c >>> 1 ) : c >>> 1;
		}
		table[ n ] = c >>> 0;
	}
	return table;
} )();
const STORE_README =
	'# screenshots\n\nCI-only storage for PR screenshots (see `.github/scripts/pr-screenshots.mjs`).\nThis folder is rewritten by CI; never edit it by hand.\n';

// ── Pure helpers (unit-tested) ──────────────────────────────────────────────

/**
 * Validates and normalises the screens.json definition.
 *
 * A screen may carry a `viewports` list of viewport ids to capture it at. A
 * screen without one is captured at every viewport.
 *
 * @param {unknown} def Parsed screens.json.
 * @return {{screens: Array<{id: string, title: string, viewports?: string[]}>, viewports: Array<{id: string, title: string, label: string}>}} Definition.
 * @throws {Error} When the definition is malformed.
 */
export function normaliseScreens( def ) {
	const text = ( v ) =>
		typeof v === 'string' && v.length > 0 && v.length <= 80;
	const screens = def?.screens;
	const viewports = def?.viewports;
	if ( ! Array.isArray( screens ) || ! Array.isArray( viewports ) ) {
		throw new Error(
			'screens.json needs "screens" and "viewports" arrays'
		);
	}
	const seen = new Set();
	for ( const item of [ ...screens, ...viewports ] ) {
		if ( ! ID_RE.test( item?.id ?? '' ) || ! text( item.title ) ) {
			throw new Error(
				`screens.json: invalid entry ${ JSON.stringify( item?.id ) }`
			);
		}
	}
	const known = new Set( viewports.map( ( v ) => v.id ) );
	for ( const s of screens ) {
		if ( seen.has( s.id ) ) {
			throw new Error( `screens.json: duplicate screen "${ s.id }"` );
		}
		seen.add( s.id );
		if (
			s.viewports !== undefined &&
			( ! Array.isArray( s.viewports ) ||
				! s.viewports.length ||
				! s.viewports.every( ( v ) => known.has( v ) ) )
		) {
			// A typo here would silently drop a viewport from the comparison.
			throw new Error(
				`screens.json: screen "${ s.id }" lists an unknown or empty "viewports"`
			);
		}
	}
	return {
		screens: screens.map( ( { id, title, viewports: only } ) =>
			only ? { id, title, viewports: [ ...only ] } : { id, title }
		),
		viewports: viewports.map( ( { id, title, label } ) => ( {
			id,
			title,
			label: text( label ) ? label : '',
		} ) ),
	};
}

/**
 * Whether a screen is captured at a viewport (see normaliseScreens()).
 *
 * @param {{viewports?: string[]}} screen   Screen definition.
 * @param {string}                 viewport Viewport id.
 * @return {boolean} True unless the screen lists viewports and omits this one.
 */
export function coversViewport( screen, viewport ) {
	return ! screen.viewports || screen.viewports.includes( viewport );
}

/**
 * Checks an artefact-relative path against the allow-list.
 *
 * Only `<viewport>/<screen>.png` for ids defined in screens.json is accepted,
 * which rules out traversal (`../`), absolute paths, and stray files such as
 * `.auth.json`.
 *
 * @param {string} rel  Relative path using `/` separators.
 * @param {{screens: Array<{id: string}>, viewports: Array<{id: string}>}} def Screens definition.
 * @return {?{viewport: string, id: string, key: string}} Parsed path, or null if rejected.
 */
export function parseShotPath( rel, def ) {
	const m = /^([a-z0-9-]+)\/([a-z0-9-]+)\.png$/.exec( rel );
	if ( ! m ) {
		return null;
	}
	const [ , viewport, id ] = m;
	if (
		! def.viewports.some( ( v ) => v.id === viewport ) ||
		! def.screens.some( ( s ) => s.id === id )
	) {
		return null;
	}
	return { viewport, id, key: `${ viewport }/${ id }.png` };
}

/**
 * Whether a buffer starts with the PNG signature.
 *
 * @param {Buffer} buf File contents (or at least its first 8 bytes).
 * @return {boolean} True for a PNG.
 */
export function isPng( buf ) {
	return buf.length >= 8 && buf.subarray( 0, 8 ).equals( PNG_MAGIC );
}

/**
 * CRC-32 as used by PNG chunks. Own table rather than zlib.crc32, which the
 * publish job's runner Node may predate.
 *
 * @param {Buffer} buf Bytes.
 * @return {number} Unsigned CRC.
 */
export function crc32( buf ) {
	let c = 0xffffffff;
	for ( let i = 0; i < buf.length; i++ ) {
		c = CRC_TABLE[ ( c ^ buf[ i ] ) & 0xff ] ^ ( c >>> 8 );
	}
	return ( c ^ 0xffffffff ) >>> 0;
}

/**
 * The PNG Paeth predictor.
 *
 * @param {number} a Left byte.
 * @param {number} b Byte above.
 * @param {number} c Byte above-left.
 * @return {number} Predicted byte.
 */
function paeth( a, b, c ) {
	const p = a + b - c;
	const pa = Math.abs( p - a );
	const pb = Math.abs( p - b );
	const pc = Math.abs( p - c );
	if ( pa <= pb && pa <= pc ) {
		return a;
	}
	return pb <= pc ? b : c;
}

/**
 * Decodes a PNG produced by a browser screenshot into RGBA pixels.
 *
 * Deliberately strict, because the PR artefact is untrusted: 8-bit RGB or
 * RGBA only, non-interlaced, every chunk CRC checked, dimensions capped, and
 * the pixel stream inflated with an output cap of exactly the size the
 * header declares (a decompression bomb fails instead of allocating).
 *
 * @param {Buffer} buf PNG file contents.
 * @return {{width: number, height: number, data: Buffer}} RGBA pixels, row-major.
 * @throws {Error} On anything that is not such a PNG.
 */
export function decodePng( buf ) {
	if ( ! isPng( buf ) || buf.length > MAX_PNG_BYTES ) {
		throw new Error( 'png: not a PNG or too large' );
	}
	let pos = 8;
	let header = null;
	const idat = [];
	let ended = false;
	while ( pos < buf.length ) {
		if ( pos + 12 > buf.length ) {
			throw new Error( 'png: truncated chunk' );
		}
		const len = buf.readUInt32BE( pos );
		if ( len > buf.length - pos - 12 ) {
			throw new Error( 'png: chunk overruns the file' );
		}
		const type = buf.toString( 'latin1', pos + 4, pos + 8 );
		const data = buf.subarray( pos + 8, pos + 8 + len );
		if (
			crc32( buf.subarray( pos + 4, pos + 8 + len ) ) !==
			buf.readUInt32BE( pos + 8 + len )
		) {
			throw new Error( `png: bad CRC in ${ type }` );
		}
		pos += 12 + len;
		if ( ! header && type !== 'IHDR' ) {
			throw new Error( 'png: IHDR must come first' );
		}
		if ( type === 'IHDR' ) {
			if ( header || len !== 13 ) {
				throw new Error( 'png: bad IHDR' );
			}
			header = {
				width: data.readUInt32BE( 0 ),
				height: data.readUInt32BE( 4 ),
				bitDepth: data[ 8 ],
				colourType: data[ 9 ],
				compression: data[ 10 ],
				filter: data[ 11 ],
				interlace: data[ 12 ],
			};
		} else if ( type === 'IDAT' ) {
			idat.push( data );
		} else if ( type === 'IEND' ) {
			ended = true;
			break;
		} else if ( type !== 'PLTE' && /^[A-Z]/.test( type ) ) {
			// Unknown critical chunk: the image cannot be decoded faithfully.
			throw new Error( `png: unsupported critical chunk ${ type }` );
		}
	}
	if ( ! header || ! ended || pos !== buf.length || ! idat.length ) {
		throw new Error( 'png: missing IHDR, IDAT or IEND, or trailing data' );
	}
	const { width, height, bitDepth, colourType } = header;
	if (
		width < 1 ||
		height < 1 ||
		width > MAX_PNG_DIMENSION ||
		height > MAX_PNG_DIMENSION ||
		width * height > MAX_PNG_PIXELS
	) {
		throw new Error( 'png: dimensions out of range' );
	}
	if (
		bitDepth !== 8 ||
		( colourType !== 2 && colourType !== 6 ) ||
		header.compression !== 0 ||
		header.filter !== 0 ||
		header.interlace !== 0
	) {
		throw new Error(
			'png: only 8-bit non-interlaced RGB/RGBA is supported'
		);
	}
	const bpp = colourType === 6 ? 4 : 3;
	const stride = width * bpp;
	const expected = height * ( stride + 1 );
	// Throws (RangeError) as soon as the stream inflates past `expected`.
	const raw = zlib.inflateSync( Buffer.concat( idat ), {
		maxOutputLength: expected,
	} );
	if ( raw.length !== expected ) {
		throw new Error( 'png: pixel data does not match the declared size' );
	}

	const out = Buffer.alloc( width * height * 4 );
	let prev = Buffer.alloc( stride );
	for ( let y = 0; y < height; y++ ) {
		const start = y * ( stride + 1 );
		const filter = raw[ start ];
		const row = Buffer.from(
			raw.subarray( start + 1, start + 1 + stride )
		);
		for ( let i = 0; i < stride; i++ ) {
			const a = i >= bpp ? row[ i - bpp ] : 0;
			const b = prev[ i ];
			const c = i >= bpp ? prev[ i - bpp ] : 0;
			let pred;
			switch ( filter ) {
				case 0:
					pred = 0;
					break;
				case 1:
					pred = a;
					break;
				case 2:
					pred = b;
					break;
				case 3:
					pred = ( a + b ) >> 1;
					break;
				case 4:
					pred = paeth( a, b, c );
					break;
				default:
					throw new Error( `png: bad filter type ${ filter }` );
			}
			row[ i ] = ( row[ i ] + pred ) & 0xff;
		}
		for ( let x = 0; x < width; x++ ) {
			const o = ( y * width + x ) * 4;
			out[ o ] = row[ x * bpp ];
			out[ o + 1 ] = row[ x * bpp + 1 ];
			out[ o + 2 ] = row[ x * bpp + 2 ];
			out[ o + 3 ] = bpp === 4 ? row[ x * bpp + 3 ] : 255;
		}
		prev = row;
	}
	return { width, height, data: out };
}

/**
 * Marks the speckles in a delta map: lone pixels (or a few touching ones)
 * that are faintly off, which is how an antialiased edge looks when one
 * pixel rounds the other way. See SPECKLE_* above for the rule.
 *
 * @param {Uint8Array} delta  Largest per-channel delta of each pixel.
 * @param {number}     width  Image width.
 * @param {number}     height Image height.
 * @return {Uint8Array} 1 for a speckle pixel, 0 otherwise (all 0 over budget).
 */
function findSpeckles( delta, width, height ) {
	const ignored = new Uint8Array( delta.length );
	const seen = new Uint8Array( delta.length );
	const found = [];
	let count = 0;
	// Each pixel is pushed at most once, so this never overflows, and a hostile
	// capture that differs everywhere cannot grow a plain array into gigabytes.
	const stack = new Int32Array( delta.length );
	for ( let start = 0; start < delta.length; start++ ) {
		if ( seen[ start ] || delta[ start ] <= NOISE_DELTA ) {
			continue;
		}
		// Flood fill over touching (8-way) significant pixels.
		const members = [];
		let size = 0;
		let strongest = 0;
		let top = 0;
		stack[ top++ ] = start;
		seen[ start ] = 1;
		while ( top > 0 ) {
			const p = stack[ --top ];
			size++;
			strongest = Math.max( strongest, delta[ p ] );
			if ( size <= SPECKLE_MAX_PIXELS ) {
				members.push( p );
			}
			const x = p % width;
			const y = ( p - x ) / width;
			for ( let dy = -1; dy <= 1; dy++ ) {
				for ( let dx = -1; dx <= 1; dx++ ) {
					const nx = x + dx;
					const ny = y + dy;
					if ( nx < 0 || ny < 0 || nx >= width || ny >= height ) {
						continue;
					}
					const q = ny * width + nx;
					if ( ! seen[ q ] && delta[ q ] > NOISE_DELTA ) {
						seen[ q ] = 1;
						stack[ top++ ] = q;
					}
				}
			}
		}
		if (
			size <= SPECKLE_MAX_PIXELS &&
			strongest <= SPECKLE_MAX_DELTA &&
			count <= SPECKLE_BUDGET
		) {
			found.push( ...members );
			count += size;
		}
	}
	if ( count <= SPECKLE_BUDGET ) {
		for ( const p of found ) {
			ignored[ p ] = 1;
		}
	}
	return ignored;
}

/**
 * Whether one cluster of changed pixels is the faint edge of a curve landing
 * differently (see EDGE_* above).
 *
 * @param {{width: number, height: number, data: Buffer}} a Baseline.
 * @param {{width: number, height: number, data: Buffer}} b PR capture.
 * @param {{x0: number, y0: number, x1: number, y1: number}} box Bounding box of the cluster (inclusive).
 * @return {boolean} True when the cluster is edge noise.
 */
function isFaintEdge( a, b, box ) {
	const { width, height } = a;
	const net = [ 0, 0, 0 ];
	const total = [ 0, 0, 0 ];
	for ( let y = box.y0; y <= box.y1; y++ ) {
		for ( let x = box.x0; x <= box.x1; x++ ) {
			const o = ( y * width + x ) * 4;
			if ( b.data[ o + 3 ] !== a.data[ o + 3 ] ) {
				// Screenshots are opaque, so a change in transparency is never edge noise.
				return false;
			}
			for ( let c = 0; c < 3; c++ ) {
				const d = b.data[ o + c ] - a.data[ o + c ];
				net[ c ] += d;
				total[ c ] += Math.abs( d );
			}
		}
	}
	for ( let c = 0; c < 3; c++ ) {
		if ( Math.abs( net[ c ] ) > EDGE_MAX_NET * total[ c ] ) {
			return false;
		}
	}
	// The mean of a window is the window of the mean, so averaging the signed
	// change is the same as comparing two blurred copies. At the image border
	// the window is cut off, and the mean is taken over the pixels that exist
	// (dividing by the full window would understate a change at the border).
	for ( let y = box.y0; y <= box.y1; y++ ) {
		for ( let x = box.x0; x <= box.x1; x++ ) {
			for ( let c = 0; c < 3; c++ ) {
				let sum = 0;
				let count = 0;
				for (
					let dy = -EDGE_BLUR_RADIUS;
					dy <= EDGE_BLUR_RADIUS;
					dy++
				) {
					const ny = y + dy;
					if ( ny < 0 || ny >= height ) {
						continue;
					}
					for (
						let dx = -EDGE_BLUR_RADIUS;
						dx <= EDGE_BLUR_RADIUS;
						dx++
					) {
						const nx = x + dx;
						if ( nx >= 0 && nx < width ) {
							const o = ( ny * width + nx ) * 4 + c;
							sum += b.data[ o ] - a.data[ o ];
							count++;
						}
					}
				}
				if ( Math.abs( sum ) / count > EDGE_MAX_BLURRED ) {
					return false;
				}
			}
		}
	}
	return true;
}

/**
 * Marks the pixels of faint edge clusters (see EDGE_* above).
 *
 * @param {{width: number, height: number, data: Buffer}} a Baseline.
 * @param {{width: number, height: number, data: Buffer}} b PR capture.
 * @param {Uint8Array} delta   Largest per-channel delta of each pixel.
 * @param {Uint8Array} ignored Speckle pixels, left out here and kept as they are.
 * @return {Uint8Array} 1 for a faint edge pixel, 0 otherwise (all 0 over budget).
 */
function findFaintEdges( a, b, delta, ignored ) {
	const { width, height } = a;
	const marked = new Uint8Array( delta.length );
	const seen = new Uint8Array( delta.length );
	const stack = new Int32Array( delta.length );
	const candidate = ( p ) => delta[ p ] > NOISE_DELTA && ! ignored[ p ];
	const kept = [];
	let covered = 0;
	let clusters = 0;
	for ( let start = 0; start < delta.length; start++ ) {
		if ( seen[ start ] || ! candidate( start ) ) {
			continue;
		}
		const box = { x0: width, y0: height, x1: 0, y1: 0 };
		const members = [];
		let size = 0;
		let strongest = 0;
		let top = 0;
		stack[ top++ ] = start;
		seen[ start ] = 1;
		while ( top > 0 ) {
			const p = stack[ --top ];
			const x = p % width;
			const y = ( p - x ) / width;
			size++;
			strongest = Math.max( strongest, delta[ p ] );
			box.x0 = Math.min( box.x0, x );
			box.x1 = Math.max( box.x1, x );
			box.y0 = Math.min( box.y0, y );
			box.y1 = Math.max( box.y1, y );
			if ( size <= EDGE_BUDGET ) {
				members.push( p );
			}
			for ( let dy = -EDGE_RADIUS; dy <= EDGE_RADIUS; dy++ ) {
				for ( let dx = -EDGE_RADIUS; dx <= EDGE_RADIUS; dx++ ) {
					const nx = x + dx;
					const ny = y + dy;
					if ( nx < 0 || ny < 0 || nx >= width || ny >= height ) {
						continue;
					}
					const q = ny * width + nx;
					if ( ! seen[ q ] && candidate( q ) ) {
						seen[ q ] = 1;
						stack[ top++ ] = q;
					}
				}
			}
		}
		clusters++;
		if (
			clusters <= EDGE_MAX_CLUSTERS &&
			size <= EDGE_BUDGET &&
			strongest <= EDGE_MAX_DELTA &&
			box.x1 - box.x0 < EDGE_MAX_BOX &&
			box.y1 - box.y0 < EDGE_MAX_BOX &&
			isFaintEdge( a, b, box )
		) {
			kept.push( ...members );
			covered += size;
		}
	}
	if ( covered <= EDGE_BUDGET ) {
		for ( const p of kept ) {
			marked[ p ] = 1;
		}
	}
	return marked;
}

/**
 * Turns a mask of changed pixels into a few boxes a person can look at.
 *
 * Pixels less than about twice BOX_GAP apart share a box, so a changed paragraph is
 * one box and not one per letter.
 *
 * @param {Uint8Array} mask   1 where a pixel changed.
 * @param {number}     width  Image width.
 * @param {number}     height Image height.
 * @return {Array<{x: number, y: number, w: number, h: number}>} Boxes in image pixels.
 */
function changeBoxes( mask, width, height ) {
	const cols = Math.ceil( width / BOX_GAP );
	const rows = Math.ceil( height / BOX_GAP );
	const cells = new Map();
	for ( let p = 0; p < mask.length; p++ ) {
		if ( ! mask[ p ] ) {
			continue;
		}
		const x = p % width;
		const y = ( p - x ) / width;
		const id = Math.floor( y / BOX_GAP ) * cols + Math.floor( x / BOX_GAP );
		const cell = cells.get( id );
		if ( cell ) {
			cell.x0 = Math.min( cell.x0, x );
			cell.y0 = Math.min( cell.y0, y );
			cell.x1 = Math.max( cell.x1, x );
			cell.y1 = Math.max( cell.y1, y );
		} else {
			cells.set( id, { x0: x, y0: y, x1: x, y1: y } );
		}
	}
	// Join neighbouring cells (8-way) into groups.
	const groups = [];
	const visited = new Set();
	for ( const id of cells.keys() ) {
		if ( visited.has( id ) ) {
			continue;
		}
		const box = { ...cells.get( id ) };
		visited.add( id );
		const stack = [ id ];
		while ( stack.length ) {
			const cur = stack.pop();
			const cx = cur % cols;
			const cy = ( cur - cx ) / cols;
			for ( let dy = -1; dy <= 1; dy++ ) {
				for ( let dx = -1; dx <= 1; dx++ ) {
					const nx = cx + dx;
					const ny = cy + dy;
					const next = ny * cols + nx;
					if (
						nx < 0 ||
						ny < 0 ||
						nx >= cols ||
						ny >= rows ||
						visited.has( next ) ||
						! cells.has( next )
					) {
						continue;
					}
					visited.add( next );
					const c = cells.get( next );
					box.x0 = Math.min( box.x0, c.x0 );
					box.y0 = Math.min( box.y0, c.y0 );
					box.x1 = Math.max( box.x1, c.x1 );
					box.y1 = Math.max( box.y1, c.y1 );
					stack.push( next );
				}
			}
		}
		groups.push( box );
	}
	let merged = groups;
	if ( groups.length > MAX_BOXES ) {
		// A loop, not Math.min( ...groups ): a hostile capture can make tens of
		// thousands of groups, and spreading that many arguments throws.
		merged = [
			groups.reduce(
				( all, g ) => ( {
					x0: Math.min( all.x0, g.x0 ),
					y0: Math.min( all.y0, g.y0 ),
					x1: Math.max( all.x1, g.x1 ),
					y1: Math.max( all.y1, g.y1 ),
				} ),
				{ x0: Infinity, y0: Infinity, x1: -Infinity, y1: -Infinity }
			),
		];
	}
	return merged
		.map( ( g ) => {
			const x = Math.max( 0, g.x0 - BOX_PAD );
			const y = Math.max( 0, g.y0 - BOX_PAD );
			return {
				x,
				y,
				w: Math.min( width, g.x1 + 1 + BOX_PAD ) - x,
				h: Math.min( height, g.y1 + 1 + BOX_PAD ) - y,
			};
		} )
		.sort( ( p, q ) => p.y - q.y || p.x - q.x );
}

/**
 * Compares two decoded screenshots and says where they differ visibly.
 *
 * Four things are noise, and everything else is a change:
 *  1. Per-channel deltas up to NOISE_DELTA.
 *  2. Speckles: clusters of at most SPECKLE_MAX_PIXELS touching pixels, none
 *     off by more than SPECKLE_MAX_DELTA, up to SPECKLE_BUDGET pixels in all.
 *     That is a glyph or corner edge antialiasing one pixel differently,
 *     seen on screens a PR could not have touched (#1534: one pixel at the
 *     edge of a heading, off by 7 levels).
 *  3. Faint edges: a small cluster of faintly changed pixels whose change
 *     nets out and averages away, such as the antialiased circle of an icon
 *     (see EDGE_* above for the full rule and the #1538 evidence).
 *  4. A sub-pixel vertical shift. Rows with larger deltas are grouped into
 *     bands of consecutive rows; each band must be at most MAX_SHIFT_ROWS
 *     tall and, per column and channel, the signed sum of deltas over the
 *     band (plus one row either side) must stay within SHIFT_EPSILON. That
 *     is what a sub-pixel shift of a thin border looks like: anti-aliased
 *     intensity moves between neighbouring rows, none is added or removed.
 *     So, in addition, every column and channel whose delta exceeds
 *     NOISE_DELTA must have an opposite-sign delta of at least (largest delta
 *     minus NOISE_DELTA) in the same window; a faint line added, removed or
 *     recoloured by a few levels fails that.
 *
 * Accepted limits: a small faint element (at most EDGE_MAX_DELTA levels off,
 * inside an EDGE_MAX_BOX square) that is nudged by a pixel or two, or swapped
 * for one with a near-identical outline, can pass as unchanged; a swap of a
 * visibly different shape does not (it fails the averaged check). An isolated
 * 1px line that moves by exactly one whole row is indistinguishable from
 * sub-pixel snapping noise and passes as unchanged, and a change of one to
 * four pixels that is no stronger than SPECKLE_MAX_DELTA
 * levels cannot be seen and passes as unchanged.
 *
 * @param {{width: number, height: number, data: Buffer}} a Baseline.
 * @param {{width: number, height: number, data: Buffer}} b PR capture.
 * @return {{same: boolean, sizeChanged: boolean, boxes: Array<{x: number, y: number, w: number, h: number}>}} `same` is true when nothing visible differs. `boxes` outline the changed areas in image pixels (empty when `same`, or when the size changed).
 */
export function compareImages( a, b ) {
	if ( a.width !== b.width || a.height !== b.height ) {
		return { same: false, sizeChanged: true, boxes: [] };
	}
	const { width, height } = a;
	const rowBytes = width * 4;
	const delta = new Uint8Array( width * height );
	let anySignificant = false;
	for ( let p = 0, o = 0; p < delta.length; p++, o += 4 ) {
		const d = Math.max(
			Math.abs( a.data[ o ] - b.data[ o ] ),
			Math.abs( a.data[ o + 1 ] - b.data[ o + 1 ] ),
			Math.abs( a.data[ o + 2 ] - b.data[ o + 2 ] ),
			Math.abs( a.data[ o + 3 ] - b.data[ o + 3 ] )
		);
		delta[ p ] = d;
		anySignificant ||= d > NOISE_DELTA;
	}
	if ( ! anySignificant ) {
		return { same: true, sizeChanged: false, boxes: [] };
	}
	const ignored = findSpeckles( delta, width, height );
	const faint = findFaintEdges( a, b, delta, ignored );
	for ( let p = 0; p < faint.length; p++ ) {
		if ( faint[ p ] ) {
			ignored[ p ] = 1;
		}
	}
	const significant = ( y ) => {
		for ( let x = 0; x < width; x++ ) {
			const p = y * width + x;
			if ( delta[ p ] > NOISE_DELTA && ! ignored[ p ] ) {
				return true;
			}
		}
		return false;
	};
	const bands = [];
	for ( let y = 0; y < height; y++ ) {
		if ( ! significant( y ) ) {
			continue;
		}
		const last = bands.at( -1 );
		if ( last && last.end === y - 1 ) {
			last.end = y;
		} else {
			bands.push( { start: y, end: y } );
		}
	}
	const changed = new Uint8Array( delta.length );
	let same = true;
	for ( const { start, end } of bands ) {
		if ( ! isSubPixelShift( a, b, ignored, start, end, rowBytes ) ) {
			same = false;
			for ( let y = start; y <= end; y++ ) {
				for ( let x = 0; x < width; x++ ) {
					const p = y * width + x;
					if ( delta[ p ] > NOISE_DELTA && ! ignored[ p ] ) {
						changed[ p ] = 1;
					}
				}
			}
		}
	}
	return {
		same,
		sizeChanged: false,
		boxes: same ? [] : changeBoxes( changed, width, height ),
	};
}

/**
 * Whether one band of changed rows is the signature of a sub-pixel shift
 * (see compareImages()).
 *
 * @param {{width: number, height: number, data: Buffer}} a Baseline.
 * @param {{width: number, height: number, data: Buffer}} b PR capture.
 * @param {Uint8Array} ignored Speckle pixels, counted as unchanged.
 * @param {number} start First row of the band.
 * @param {number} end   Last row of the band.
 * @param {number} rowBytes Bytes per row.
 * @return {boolean} True when the band is noise.
 */
function isSubPixelShift( a, b, ignored, start, end, rowBytes ) {
	if ( end - start + 1 > MAX_SHIFT_ROWS ) {
		return false;
	}
	const from = Math.max( 0, start - 1 );
	const to = Math.min( a.height - 1, end + 1 );
	for ( let i = 0; i < rowBytes; i++ ) {
		const column = i >> 2;
		let sum = 0;
		let up = 0; // largest positive delta in the window
		let down = 0; // largest negative delta, as a positive number
		for ( let y = from; y <= to; y++ ) {
			if ( ignored[ y * a.width + column ] ) {
				continue;
			}
			const o = y * rowBytes + i;
			const d = b.data[ o ] - a.data[ o ];
			sum += d;
			up = Math.max( up, d );
			down = Math.max( down, -d );
		}
		if ( Math.abs( sum ) > SHIFT_EPSILON ) {
			return false;
		}
		// Intensity that moved must have come from somewhere: a delta
		// above the noise floor needs an opposite one nearly as large.
		const peak = Math.max( up, down );
		if ( peak > NOISE_DELTA && Math.min( up, down ) < peak - NOISE_DELTA ) {
			return false;
		}
	}
	return true;
}

/**
 * Whether two decoded screenshots differ visibly (see compareImages()).
 *
 * @param {{width: number, height: number, data: Buffer}} a Baseline.
 * @param {{width: number, height: number, data: Buffer}} b PR capture.
 * @return {boolean} True when the images differ.
 */
export function pixelDiff( a, b ) {
	return ! compareImages( a, b ).same;
}

/**
 * Reads one screenshot with every check the untrusted inputs need.
 *
 * The key must be allow-listed by the screen definitions, its directory must
 * resolve inside `rootDir`, the file must be a regular file (lstat: no symlinks) of at most MAX_PNG_BYTES, start with the
 * PNG signature, and hash to `expectedHash` (the manifest's or the hash taken
 * when the artefact was collected).
 *
 * @param {string} rootDir      Directory holding `<viewport>/<id>.png`.
 * @param {string} key          `<viewport>/<id>.png`.
 * @param {string} expectedHash sha256 hex the contents must match.
 * @param {Object} def          Screens definition.
 * @return {?Buffer} File contents, or null when any check fails.
 */
export function readVerifiedPng( rootDir, key, expectedHash, def ) {
	const parsed = parseShotPath( key, def );
	if ( ! parsed || ! HASH_RE.test( String( expectedHash ) ) ) {
		return null;
	}
	const file = path.join( rootDir, parsed.viewport, `${ parsed.id }.png` );
	try {
		// The viewport directory itself must not be a symlink out of rootDir.
		if (
			fs.realpathSync( path.dirname( file ) ) !==
			path.join( fs.realpathSync( rootDir ), parsed.viewport )
		) {
			return null;
		}
		const st = fs.lstatSync( file );
		if ( ! st.isFile() || st.size > MAX_PNG_BYTES ) {
			return null;
		}
		const buf = fs.readFileSync( file );
		if (
			buf.length > MAX_PNG_BYTES ||
			! isPng( buf ) ||
			createHash( 'sha256' ).update( buf ).digest( 'hex' ) !==
				expectedHash
		) {
			return null;
		}
		return buf;
	} catch {
		return null;
	}
}

/**
 * Builds the `sameImage` callback for diffShots(): true only when both files
 * pass readVerifiedPng(), decode, and compareImages() finds no visible change.
 * Any failure counts as changed.
 *
 * The callback also records, in its `details` property, where each screen it
 * called changed differs (see buildSlides()), keyed by `<viewport>/<id>.png`.
 *
 * @param {Object} args
 * @param {string} args.prDir      PR capture directory.
 * @param {string} args.baseDir    Baseline directory (`main/` in the store).
 * @param {Record<string, string>} args.prHashes   PR hashes from collectShots().
 * @param {Record<string, string>} args.baseHashes Baseline manifest hashes.
 * @param {Object} args.def        Screens definition.
 * @return {((key: string) => boolean) & {details: Record<string, {width: number, height: number, sizeChanged: boolean, boxes: Array<{x: number, y: number, w: number, h: number}>}>}} Callback.
 */
export function makeShotComparer( {
	prDir,
	baseDir,
	prHashes,
	baseHashes,
	def,
} ) {
	const details = {};
	const compare = ( key ) => {
		const pr = readVerifiedPng( prDir, key, prHashes?.[ key ], def );
		const base = readVerifiedPng( baseDir, key, baseHashes?.[ key ], def );
		if ( ! pr || ! base ) {
			return false;
		}
		try {
			const after = decodePng( pr );
			const result = compareImages( decodePng( base ), after );
			if ( ! result.same ) {
				details[ key ] = {
					width: after.width,
					height: after.height,
					sizeChanged: result.sizeChanged,
					boxes: result.boxes,
				};
			}
			return result.same;
		} catch {
			return false;
		}
	};
	compare.details = details;
	return compare;
}

/**
 * Compares the PR capture with the baseline, per screen and viewport.
 *
 * States: `changed` (hash differs and `sameImage` does not clear it), `new`
 * (no baseline file), `unchanged`, `missing` (this capture produced no
 * file — the screen failed).
 *
 * @param {Record<string, string>}  prHashes   Map of `<viewport>/<id>.png` to sha256.
 * @param {?Record<string, string>} baseHashes Baseline map, or null when there is no baseline.
 * @param {{screens: Array<{id: string, title: string, viewports?: string[]}>, viewports: Array<{id: string}>}} def Screens definition.
 * @param {?(key: string) => boolean} [sameImage] Called only when the hashes differ; true when the pixels match within tolerance (see makeShotComparer()).
 * @return {Array<{id: string, title: string, cells: Record<string, string>}>} One row per screen, in screens.json order.
 */
export function diffShots( prHashes, baseHashes, def, sameImage = null ) {
	return def.screens.map( ( screen ) => {
		const { id, title } = screen;
		const cells = {};
		for ( const { id: viewport } of def.viewports ) {
			if ( ! coversViewport( screen, viewport ) ) {
				// Not captured on purpose: no cell, so it is never "missing".
				continue;
			}
			const key = `${ viewport }/${ id }.png`;
			const pr = prHashes[ key ];
			const base = baseHashes?.[ key ];
			if ( ! pr ) {
				cells[ viewport ] = 'missing';
			} else if ( ! base ) {
				cells[ viewport ] = 'new';
			} else {
				cells[ viewport ] =
					pr === base || sameImage?.( key ) ? 'unchanged' : 'changed';
			}
		}
		return { id, title, cells };
	} );
}

/**
 * Whether a diff row counts as a changed screen (any viewport changed or new).
 *
 * @param {{cells: Record<string, string>}} row Diff row.
 * @return {boolean} True when the screen gets a before/after table.
 */
export function isChangedRow( row ) {
	return Object.values( row.cells ).some(
		( s ) => s === 'changed' || s === 'new'
	);
}

/**
 * Counts the screens this capture failed to produce (viewports marked `missing`).
 *
 * A failed shot is a gap in the review aid, and it must reach the PR even when
 * nothing else changed, or a broken capture looks the same as "no visual changes".
 *
 * @param {Array<{cells: Record<string, string>}>} rows Diff rows.
 * @return {number} Number of missing shots.
 */
export function countMissing( rows ) {
	let missing = 0;
	for ( const row of rows ) {
		missing += Object.values( row.cells ).filter(
			( s ) => s === 'missing'
		).length;
	}
	return missing;
}

/**
 * Whether any changed file can alter what a screen looks like.
 *
 * @param {string[]} files Paths changed by the PR.
 * @return {boolean} True when the PR should hear what the capture saw.
 */
export function touchesScreens( files ) {
	return files.some( ( file ) => SCREEN_FILE_RE.test( file ) );
}

/**
 * Picks the PR folders to delete: every closed PR's, except the newest galleries
 * that carry their own "before" images.
 *
 * @param {string[]}                  names           Folder names in the store.
 * @param {Set<string>}               open            Folder names of open PRs.
 * @param {(name: string) => boolean} isSelfContained Whether a folder's gallery needs nothing outside it.
 * @param {number}                    [keep]          Closed galleries to keep.
 * @return {string[]} Folder names to delete.
 */
export function foldersToPrune(
	names,
	open,
	isSelfContained,
	keep = KEEP_CLOSED_GALLERIES
) {
	const number = ( name ) => Number( name.slice( 3 ) );
	const closed = names
		.filter( ( name ) => /^pr-\d+$/.test( name ) && ! open.has( name ) )
		.sort( ( a, b ) => number( b ) - number( a ) );
	const kept = new Set();
	for ( const name of closed ) {
		if ( kept.size >= keep ) {
			break;
		}
		if ( isSelfContained( name ) ) {
			kept.add( name );
		}
	}
	return closed.filter( ( name ) => ! kept.has( name ) );
}

/**
 * Lists the files the PR must push: only changed or new screens.
 *
 * @param {Array<{id: string, cells: Record<string, string>}>} rows Diff rows.
 * @return {string[]} Keys such as `phone/chat.png`.
 */
export function filesToPush( rows ) {
	const keys = [];
	for ( const row of rows ) {
		for ( const [ viewport, state ] of Object.entries( row.cells ) ) {
			if ( state === 'changed' || state === 'new' ) {
				keys.push( `${ viewport }/${ row.id }.png` );
			}
		}
	}
	return keys;
}

/**
 * Builds a raw image URL pinned to a store commit, so later pruning or
 * baseline updates never break an image in an already-posted comment.
 *
 * @param {string} repo     `owner/name`.
 * @param {string} sha      40-character store commit SHA.
 * @param {string} filePath Path inside the `screenshots/` folder.
 * @return {string} URL.
 * @throws {Error} On an invalid repo, SHA or path.
 */
export function rawUrl( repo, sha, filePath ) {
	if ( ! REPO_RE.test( repo ) || ! SHA_RE.test( sha ) ) {
		throw new Error( 'rawUrl: invalid repo or sha' );
	}
	if ( ! /^[a-z0-9-]+(?:\/[a-z0-9-]+)*\.png$/.test( filePath ) ) {
		throw new Error( `rawUrl: invalid path ${ filePath }` );
	}
	return `https://github.com/${ repo }/blob/${ sha }/${ STORE_ROOT }/${ filePath }?raw=true`;
}

/**
 * Escapes text for use inside markdown table cells and HTML attributes.
 *
 * @param {string} value Text.
 * @return {string} Escaped text.
 */
export function escapeText( value ) {
	return String( value )
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' )
		.replace( /"/g, '&quot;' )
		.replace( /\|/g, '&#124;' )
		.replace( /([\\`*_[\]])/g, '\\$1' );
}

/**
 * Escapes text for an HTML attribute value (no markdown escaping, which would
 * show up literally inside the attribute).
 *
 * @param {string} value Text.
 * @return {string} Escaped text.
 */
export function escapeAttr( value ) {
	return String( value )
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' )
		.replace( /"/g, '&quot;' )
		.replace( /\|/g, '&#124;' );
}

/**
 * Lists the fingerprint keys that differ between baseline and PR capture.
 *
 * @param {?Object} baseEnv Baseline capture environment.
 * @param {?Object} prEnv   PR capture environment.
 * @return {string[]} Keys from ENV_KEYS that differ (empty when either side is unknown).
 */
export function envDifferences( baseEnv, prEnv ) {
	if ( ! baseEnv || ! prEnv ) {
		return [];
	}
	// A baseline from before the processor was recorded has no `cpu`, so there
	// is nothing to compare for that key. Any other key is always compared.
	return ENV_KEYS.filter(
		( k ) =>
			baseEnv[ k ] !== prEnv[ k ] &&
			! (
				k === 'cpu' &&
				( baseEnv.cpu === 'unknown' || prEnv.cpu === 'unknown' )
			)
	);
}

const GALLERY_URL_RE = /^https:\/\/[\w.-]+(?::\d+)?\/[\w./-]*$/;

/**
 * Renders the sticky PR comment.
 *
 * With a baseline, no change and no failed shot, the comment is one short
 * paragraph. Otherwise: text overview first, then a before/after table per
 * changed screen (desktop and phone rows), then unchanged screens collapsed in a
 * <details>. When the text would exceed `limit`, the remaining changed screens
 * are replaced by one line pointing to the artefact.
 *
 * @param {Object}  args
 * @param {Array<{id: string, title: string, cells: Record<string, string>}>} args.rows Diff rows.
 * @param {{viewports: Array<{id: string, title: string, label: string}>}} args.def Screens definition.
 * @param {string}  args.repo        `owner/name`.
 * @param {string}  args.prNumber    PR number.
 * @param {string}  args.headSha     PR head SHA.
 * @param {?string} args.prStoreSha  Store commit holding this PR's PNGs (null when none were pushed).
 * @param {?string} args.baseStoreSha Store commit holding the baseline (null when there is none).
 * @param {?{sha: string, capturedAt: string}} args.baseline Baseline manifest summary.
 * @param {string[]} args.envDiff    Output of envDifferences().
 * @param {string}  args.runUrl      Workflow run URL.
 * @param {string}  [args.galleryUrl] Gallery page URL (see galleryPageUrl()); omitted when empty.
 * @param {number}  [args.limit]     Character budget.
 * @return {string} Markdown.
 */
export function renderComment( {
	rows,
	def,
	repo,
	prNumber,
	headSha,
	prStoreSha,
	baseStoreSha,
	baseline,
	envDiff,
	runUrl,
	galleryUrl = '',
	limit = COMMENT_LIMIT,
} ) {
	const short = ( sha ) =>
		SHA_RE.test( sha ?? '' ) ? sha.slice( 0, 7 ) : 'unknown';
	const run = /^https:\/\/github\.com\/[^\s()]+$/.test( runUrl )
		? runUrl
		: '';
	const runLink = run ? `[workflow run](${ run })` : 'workflow run';
	const changed = rows.filter( isChangedRow );
	const missing = [];
	for ( const row of rows ) {
		for ( const v of def.viewports ) {
			if ( row.cells[ v.id ] === 'missing' ) {
				missing.push(
					`${ escapeText( row.title ) } (${ escapeText( v.title.toLowerCase() ) })`
				);
			}
		}
	}
	const basePath = ( viewport, id ) => `main/${ viewport }/${ id }.png`;
	const prPath = ( viewport, id ) =>
		`pr-${ prNumber }/${ headSha }/${ viewport }/${ id }.png`;
	const baseUrl = ( viewport, id ) =>
		rawUrl( repo, baseStoreSha, basePath( viewport, id ) );
	const prUrl = ( viewport, id ) =>
		rawUrl( repo, prStoreSha, prPath( viewport, id ) );
	const img = ( url, alt, width ) =>
		`<img src="${ url }" width="${ width }" alt="${ escapeAttr( alt ) }">`;

	// ── Overview ────────────────────────────────────────────────────────────
	const head = [ '## Screenshots — review aid (not a pass/fail check)', '' ];
	if ( baseline && ! changed.length && ! missing.length ) {
		head.push(
			`**No captured screen changed** in \`${ short( headSha ) }\` (${ rows.length } screens compared with \`main@${ short( baseline.sha ) }\`). ` +
				'Only the states the capture sets up are pictured, so a change seen in another state has no picture until a screen is added in `tests/E2E/playwright/visual/`. ' +
				`See the ${ runLink }.`,
			''
		);
		return head.join( '\n' );
	}
	const unchanged = rows.filter(
		( r ) =>
			! isChangedRow( r ) &&
			Object.values( r.cells ).includes( 'unchanged' )
	);
	const viewportText = def.viewports
		.map( ( v ) =>
			escapeText( `${ v.title.toLowerCase() } ${ v.label }`.trim() )
		)
		.join( ' and ' );
	head.push(
		changed.length
			? `**${ changed.length } of ${ rows.length } screens changed:** ${ changed
					.map( ( r ) => escapeText( r.title ) )
					.join( ', ' ) }.`
			: `**No visual changes** in the screens that were captured (${ rows.length } screens, ${ def.viewports.length } viewports).`,
		''
	);
	head.push(
		`Captured at ${ viewportText } for \`${ short( headSha ) }\` (this PR merged into \`main\`). ` +
			( baseline
				? `Baseline: \`main@${ short( baseline.sha ) }\`, captured ${ escapeText(
						String( baseline.capturedAt ).slice( 0, 10 )
					) }. `
				: '' ) +
			`See the ${ runLink }.`
	);
	if ( ! baseline ) {
		head.push(
			'',
			'> [!NOTE]',
			'> No baseline from `main` yet, so every screen is shown without a "before". This is expected until the baseline workflow has run on `main`.'
		);
	}
	if ( envDiff.length ) {
		head.push(
			'',
			`> [!NOTE]\n> The baseline was captured with a different ${ envDiff
				.map( ( k ) => ENV_LABELS[ k ] )
				.join(
					', '
				) }, so some differences may be rendering noise rather than UI changes.`
		);
	}
	if ( missing.length ) {
		head.push(
			'',
			`> [!WARNING]\n> Could not capture: ${ missing.join( ', ' ) }. See the ${ runLink }.`
		);
	}
	if ( changed.length && galleryUrl && GALLERY_URL_RE.test( galleryUrl ) ) {
		head.push(
			'',
			`**[Open the gallery](${ galleryUrl })** to flip through every changed screen in a lightbox (arrow keys or swipe).`
		);
	}
	head.push( '' );

	// ── Changed screens ─────────────────────────────────────────────────────
	const sections = changed.map( ( row ) => {
		const lines = [
			`### ${ escapeText( row.title ) }`,
			'',
			'| | Before (`main`) | After (this PR) |',
			'|---|---|---|',
		];
		for ( const v of def.viewports ) {
			const width = v.id === 'phone' ? 200 : 420;
			const state = row.cells[ v.id ];
			if ( state === undefined ) {
				continue; // Not captured at this viewport on purpose.
			}
			const label = `${ row.title }, ${ v.title.toLowerCase() }`;
			let before;
			let after;
			if ( state === 'changed' ) {
				before = img(
					baseUrl( v.id, row.id ),
					`${ label }, before`,
					width
				);
				after = img(
					prUrl( v.id, row.id ),
					`${ label }, after`,
					width
				);
			} else if ( state === 'new' ) {
				before = '_no baseline_';
				after = img(
					prUrl( v.id, row.id ),
					`${ label }, after`,
					width
				);
			} else if ( state === 'unchanged' ) {
				before = '_unchanged_';
				after = `[view](${ baseUrl( v.id, row.id ) })`;
			} else {
				before =
					baseStoreSha && baseline
						? `[view](${ baseUrl( v.id, row.id ) })`
						: '—';
				after = '_not captured_';
			}
			lines.push(
				`| ${ escapeText( v.title ) } | ${ before } | ${ after } |`
			);
		}
		lines.push( '' );
		return lines.join( '\n' );
	} );

	// ── Unchanged screens ───────────────────────────────────────────────────
	const details = unchanged.length
		? [
				`<details><summary>Unchanged screens (${ unchanged.length })</summary>`,
				'',
				...unchanged.map(
					( row ) =>
						`- ${ escapeText( row.title ) }: ` +
						def.viewports
							.filter(
								( v ) => row.cells[ v.id ] === 'unchanged'
							)
							.map(
								( v ) =>
									`[${ escapeText( v.title.toLowerCase() ) }](${ baseUrl( v.id, row.id ) })`
							)
							.join( ' · ' )
				),
				'',
				'</details>',
				'',
			].join( '\n' )
		: '';

	const footer =
		'<sub>Screens hide site-level admin notices and mask version strings so diffs stay stable. ' +
		'Run locally with `npm run test:e2e:screens` (see CONTRIBUTING.md). ' +
		`Images live on the CI-only \`${ STORE_BRANCH }\` branch.</sub>\n`;

	// ── Budget: one fallback line instead of the screens that do not fit ──
	const fixed = head.join( '\n' ) + '\n' + details + footer;
	const out = [];
	let used = fixed.length;
	for ( let i = 0; i < sections.length; i++ ) {
		const remaining = sections.length - i - 1;
		const reserve = remaining ? 200 : 0;
		if ( used + sections[ i ].length + reserve > limit ) {
			out.push(
				`_…and ${ sections.length - i } more changed screens. Download the \`pr-screenshots\` artefact from the ${ runLink }._\n`
			);
			break;
		}
		out.push( sections[ i ] );
		used += sections[ i ].length + 1;
	}

	return [ head.join( '\n' ), ...out, details, footer ]
		.filter( Boolean )
		.join( '\n' );
}

/**
 * Builds the gallery page URL for a PR from the Pages base URL.
 *
 * @param {string} base     Pages root of the store branch, e.g. `https://owner.github.io/repo`. Empty disables the gallery.
 * @param {string} prNumber PR number.
 * @return {string} URL ending in `/` (`<base>/screenshots/pr-<n>/`), or '' when the base is unset or invalid.
 */
export function galleryPageUrl( base, prNumber ) {
	const root = String( base || '' ).replace( /\/+$/, '' );
	const url = `${ root }/${ STORE_ROOT }/pr-${ prNumber }/`;
	return root &&
		/^\d{1,7}$/.test( String( prNumber ) ) &&
		GALLERY_URL_RE.test( url )
		? url
		: '';
}

/**
 * Lists the slides for a PR's gallery: one per changed screen and viewport.
 * Paths are relative to the PR folder (`pr-N/`) on the store branch, so the
 * JSON needs no URL and no token, and nothing outside that folder. The viewer in
 * `.github/gallery/` is static and shared by every PR; only this file differs per
 * PR.
 *
 * A slide for a changed screen also carries `w` and `h` (the image size in
 * pixels) and `boxes` (changed areas in image pixels, see compareImages()), so
 * the viewer can outline them on both images; `sizeChanged` is true when the
 * two captures differ in size, in which case there are no boxes. Only whole
 * numbers within the image reach the file.
 *
 * @param {Object} args
 * @param {Array<{id: string, title: string, cells: Record<string, string>}>} args.rows Diff rows.
 * @param {Object} args.def     Screens definition.
 * @param {string} args.headSha PR head SHA (folder holding the "after" images).
 * @param {Record<string, {width: number, height: number, sizeChanged: boolean, boxes: Array<{x: number, y: number, w: number, h: number}>}>} [args.details] Where each changed screen differs, keyed by `<viewport>/<id>.png` (see makeShotComparer()).
 * @param {{has: (key: string) => boolean}} [args.befores] Keys whose `main` image was copied into the PR folder; other slides have no "before".
 * @return {Array<{title: string, before: string, after: string, w?: number, h?: number, boxes?: Array<{x: number, y: number, w: number, h: number}>, sizeChanged?: boolean}>} Slides.
 */
export function buildSlides( {
	rows,
	def,
	headSha,
	details = {},
	befores = new Map(),
} ) {
	const slides = [];
	for ( const row of rows ) {
		for ( const v of def.viewports ) {
			const state = row.cells[ v.id ];
			if ( state !== 'changed' && state !== 'new' ) {
				continue;
			}
			const slide = {
				title: `${ row.title } — ${ v.title.toLowerCase() }`,
				before:
					state === 'changed' &&
					befores.has( `${ v.id }/${ row.id }.png` )
						? `${ headSha }/before/${ v.id }/${ row.id }.png`
						: '',
				after: `${ headSha }/${ v.id }/${ row.id }.png`,
			};
			const detail =
				state === 'changed'
					? details[ `${ v.id }/${ row.id }.png` ]
					: null;
			if ( detail ) {
				const w = Math.trunc( detail.width );
				const h = Math.trunc( detail.height );
				slide.w = w;
				slide.h = h;
				slide.boxes = detail.boxes
					.map( ( b ) => ( {
						x: Math.trunc( b.x ),
						y: Math.trunc( b.y ),
						w: Math.trunc( b.w ),
						h: Math.trunc( b.h ),
					} ) )
					.filter(
						( b ) =>
							b.x >= 0 &&
							b.y >= 0 &&
							b.w > 0 &&
							b.h > 0 &&
							b.x + b.w <= w &&
							b.y + b.h <= h
					);
				if ( detail.sizeChanged ) {
					slide.sizeChanged = true;
				}
			}
			slides.push( slide );
		}
	}
	return slides;
}

const GALLERY_SRC = path.join(
	path.dirname( fileURLToPath( import.meta.url ) ),
	'..',
	'gallery'
);

/**
 * Copies the shared viewer into the store checkout, rewriting a file only when
 * its content changed so unchanged PR runs add nothing to the store history.
 *
 * @param {string} dir The `screenshots/` folder of the store working tree.
 * @return {void}
 */
export function installGalleryViewer( dir ) {
	for ( const name of fs.readdirSync( GALLERY_SRC ) ) {
		if ( name === 'index.html' ) {
			continue; // index.html is copied per-PR to pr-N/; no shared gallery/ copy needed
		}
		writeIfChanged(
			path.join( dir, 'gallery', name ),
			fs.readFileSync( path.join( GALLERY_SRC, name ) )
		);
	}
}

/**
 * Writes a file unless it already holds exactly this content.
 *
 * @param {string}        file    Target path.
 * @param {string|Buffer} content New content.
 * @return {void}
 */
function writeIfChanged( file, content ) {
	const next = Buffer.from( content );
	if ( fs.existsSync( file ) && fs.readFileSync( file ).equals( next ) ) {
		return;
	}
	fs.mkdirSync( path.dirname( file ), { recursive: true } );
	fs.writeFileSync( file, next );
}

/**
 * Validates a capture-environment fingerprint read from untrusted JSON.
 *
 * @param {unknown} value Parsed JSON.
 * @return {?Record<string, string>} Fingerprint with only safe string values, or null.
 */
export function normaliseEnv( value ) {
	if ( ! value || typeof value !== 'object' ) {
		return null;
	}
	const out = {};
	for ( const k of ENV_KEYS ) {
		const v = value[ k ];
		out[ k ] =
			typeof v === 'string' && /^[\w.\/-]{1,80}$/.test( v )
				? v
				: 'unknown';
	}
	return out;
}

/**
 * Validates a baseline manifest read from the store branch.
 *
 * @param {unknown} value Parsed manifest.json.
 * @param {Object}  def   Screens definition.
 * @return {?{sha: string, capturedAt: string, env: ?Object, files: Record<string, string>}} Manifest, or null when unusable.
 */
export function normaliseManifest( value, def ) {
	if (
		! value ||
		typeof value !== 'object' ||
		typeof value.files !== 'object'
	) {
		return null;
	}
	const files = {};
	for ( const [ key, hash ] of Object.entries( value.files ?? {} ) ) {
		if ( parseShotPath( key, def ) && HASH_RE.test( String( hash ) ) ) {
			files[ key ] = hash;
		}
	}
	return {
		sha: SHA_RE.test( value.sha ?? '' ) ? value.sha : '',
		capturedAt: /^\d{4}-\d{2}-\d{2}T[\d:.]+Z$/.test(
			value.capturedAt ?? ''
		)
			? value.capturedAt
			: '',
		env: normaliseEnv( value.env ),
		files,
	};
}

/**
 * Extracts per-screen results from Playwright's JSON reporter output.
 *
 * @param {Object} report Parsed results.json.
 * @return {Array<{project: string, id: string, status: string, durationMs: number, error: string}>} Results.
 */
export function readResults( report ) {
	const out = [];
	const walk = ( suite ) => {
		for ( const spec of suite.specs ?? [] ) {
			for ( const t of spec.tests ?? [] ) {
				const last = ( t.results ?? [] ).at( -1 ) ?? {};
				const message = String(
					last.error?.message ?? last.errors?.[ 0 ]?.message ?? ''
				)
					.replace( /\u001b\[[0-9;]*m/g, '' )
					.split( '\n' )[ 0 ]
					.slice( 0, 200 );
				out.push( {
					project: String( t.projectName ?? '' ),
					id: String( spec.title ?? '' ),
					status: String( last.status ?? t.status ?? 'unknown' ),
					durationMs: Number( last.duration ?? 0 ),
					error: message,
				} );
			}
		}
		for ( const child of suite.suites ?? [] ) {
			walk( child );
		}
	};
	for ( const suite of report?.suites ?? [] ) {
		walk( suite );
	}
	return out;
}

/**
 * Renders the step-summary table for the capture step.
 *
 * @param {ReturnType<typeof readResults>} results Per-screen results.
 * @return {string} Markdown.
 */
export function renderSummary( results ) {
	const total = results.reduce( ( n, r ) => n + r.durationMs, 0 );
	const failed = results.filter( ( r ) => r.status !== 'passed' );
	const lines = [
		'### PR screenshots — capture',
		'',
		`${ results.length - failed.length } of ${ results.length } shots captured; ` +
			`summed test time ${ ( total / 1000 ).toFixed( 1 ) }s (tests run in parallel).`,
		'',
		'| Viewport | Screen | Status | Time | Error |',
		'|---|---|---|---|---|',
		...results.map(
			( r ) =>
				`| ${ escapeText( r.project ) } | ${ escapeText( r.id ) } | ${ r.status === 'passed' ? 'ok' : escapeText( r.status ) } | ${ (
					r.durationMs / 1000
				).toFixed( 1 ) }s | ${ escapeText( r.error ) } |`
		),
		'',
	];
	return lines.join( '\n' );
}

// ── I/O helpers ─────────────────────────────────────────────────────────────

/**
 * Hashes every allow-listed PNG in a capture directory.
 *
 * Symlinks, oversize files, non-PNGs and paths outside the allow-list are
 * skipped and counted.
 *
 * @param {string} dir Capture directory.
 * @param {Object} def Screens definition.
 * @return {{hashes: Record<string, string>, rejected: number}} Result.
 */
export function collectShots( dir, def ) {
	const hashes = {};
	let rejected = 0;
	const walk = ( abs, rel ) => {
		let entries = [];
		try {
			entries = fs.readdirSync( abs, { withFileTypes: true } );
		} catch {
			return;
		}
		for ( const e of entries ) {
			const childAbs = path.join( abs, e.name );
			const childRel = rel ? `${ rel }/${ e.name }` : e.name;
			if ( e.isDirectory() ) {
				walk( childAbs, childRel );
				continue;
			}
			if ( ! e.isFile() || ! childRel.endsWith( '.png' ) ) {
				continue;
			}
			const parsed = parseShotPath( childRel, def );
			const size = fs.statSync( childAbs ).size;
			if ( ! parsed || size > MAX_PNG_BYTES ) {
				rejected++;
				continue;
			}
			const buf = fs.readFileSync( childAbs );
			if ( ! isPng( buf ) ) {
				rejected++;
				continue;
			}
			hashes[ parsed.key ] = createHash( 'sha256' )
				.update( buf )
				.digest( 'hex' );
		}
	};
	walk( dir, '' );
	return { hashes, rejected };
}

/**
 * Reads and validates a JSON file, returning null when absent or invalid.
 *
 * @param {string} file Path.
 * @return {unknown} Parsed JSON or null.
 */
function readJson( file ) {
	try {
		return JSON.parse( fs.readFileSync( file, 'utf8' ) );
	} catch {
		return null;
	}
}

/**
 * Runs git and returns its result; throws on failure unless `allowFail`.
 *
 * @param {string}   cwd  Working directory.
 * @param {string[]} args git arguments.
 * @param {Object}   [opts]
 * @param {Object}   [opts.env]       Extra environment.
 * @param {boolean}  [opts.allowFail] Return the failed result instead of throwing.
 * @return {{status: number, stdout: string, stderr: string}} Result.
 */
function git( cwd, args, { env = {}, allowFail = false } = {} ) {
	const res = spawnSync( 'git', args, {
		cwd,
		encoding: 'utf8',
		env: { ...process.env, GIT_TERMINAL_PROMPT: '0', ...env },
	} );
	if ( res.status !== 0 && ! allowFail ) {
		throw new Error(
			`git ${ args[ 0 ] } failed: ${ ( res.stderr || res.stdout || '' ).trim().split( '\n' ).pop() }`
		);
	}
	return {
		status: res.status ?? 1,
		stdout: res.stdout ?? '',
		stderr: res.stderr ?? '',
	};
}

/**
 * Sleeps for a number of milliseconds.
 *
 * @param {number} ms Milliseconds.
 * @return {Promise<void>}
 */
const sleep = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) );

/**
 * Opens the store branch in a fresh, standalone clone-like repository.
 *
 * A standalone `git init` (rather than a worktree of the job's checkout) keeps
 * the job's sparse-checkout settings and persisted credentials out of the
 * store. Auth is passed per process through GIT_CONFIG_* env vars, never in
 * argv or a config file.
 *
 * @param {Object}  args
 * @param {string}  args.dir     Directory to (re)create.
 * @param {string}  args.remote  Remote URL (GitHub HTTPS, or a local path in tests).
 * @param {string}  [args.token] GitHub token for HTTPS remotes.
 * @return {Object} Store handle: `{ dir, exists, head, read(rel), commitAndPush(apply, message) }`.
 */
export function openStore( { dir, remote, token = '' } ) {
	fs.rmSync( dir, { recursive: true, force: true } );
	fs.mkdirSync( dir, { recursive: true } );
	const env = {};
	if ( token && remote.startsWith( 'https://github.com/' ) ) {
		env.GIT_CONFIG_COUNT = '1';
		env.GIT_CONFIG_KEY_0 = 'http.https://github.com/.extraheader';
		env.GIT_CONFIG_VALUE_0 = `AUTHORIZATION: basic ${ Buffer.from(
			`x-access-token:${ token }`
		).toString( 'base64' ) }`;
	}
	const run = ( args, opts = {} ) => git( dir, args, { env, ...opts } );

	run( [ 'init', '-q' ] );
	run( [ 'remote', 'add', 'origin', remote ] );
	const probe = run(
		[
			'ls-remote',
			'--exit-code',
			'--heads',
			'origin',
			`refs/heads/${ STORE_BRANCH }`,
		],
		{ allowFail: true }
	);
	if ( probe.status !== 0 && probe.status !== 2 ) {
		throw new Error(
			`cannot reach the store remote: ${ probe.stderr.trim().split( '\n' ).pop() }`
		);
	}

	const store = {
		dir,
		root: path.join( dir, STORE_ROOT ),
		exists: probe.status === 0,
		head: null,
	};

	const sync = () => {
		run( [ 'fetch', '-q', '--depth=1', 'origin', STORE_BRANCH ] );
		run( [ 'checkout', '-q', '-B', 'store', 'FETCH_HEAD' ] );
		run( [ 'reset', '-q', '--hard', 'FETCH_HEAD' ] );
		run( [ 'clean', '-qfdx' ] );
		store.head = run( [ 'rev-parse', 'HEAD' ] ).stdout.trim();
	};
	if ( store.exists ) {
		sync();
	} else {
		run( [ 'symbolic-ref', 'HEAD', 'refs/heads/store' ] );
	}

	/**
	 * Reads a JSON file from the store's working tree.
	 *
	 * @param {string} rel Path relative to the `screenshots/` folder.
	 * @return {unknown} Parsed JSON or null.
	 */
	store.read = ( rel ) => readJson( path.join( store.root, rel ) );

	/**
	 * Applies a change, commits and pushes, re-applying on a rejected push.
	 *
	 * Re-apply rather than rebase: shallow rebases are fragile, and every
	 * writer owns disjoint paths (`main/`, `pr-<n>/`), so re-running an
	 * idempotent `apply` on the newer tip gives the same result. Never forces.
	 *
	 * @param {(root: string) => void} apply  Idempotent change to the `screenshots/` folder.
	 * @param {string}                message Commit message.
	 * @param {Object}                [opts]
	 * @param {number}                [opts.attempts] Push attempts.
	 * @param {number}                [opts.baseDelayMs] First backoff delay.
	 * @return {Promise<?string>} Store commit SHA after the push (or the unchanged head; null if the branch is still empty).
	 */
	store.commitAndPush = async (
		apply,
		message,
		{ attempts = 5, baseDelayMs = 2000 } = {}
	) => {
		for ( let attempt = 1; attempt <= attempts; attempt++ ) {
			fs.mkdirSync( store.root, { recursive: true } );
			apply( store.root );
			fs.writeFileSync(
				path.join( store.root, 'README.md' ),
				STORE_README
			);
			// Pages must not run Jekyll over the branch; only added when missing so
			// a file the owner manages is never rewritten.
			if ( ! fs.existsSync( path.join( dir, '.nojekyll' ) ) ) {
				fs.writeFileSync( path.join( dir, '.nojekyll' ), '' );
			}
			run( [ 'add', '-A' ] );
			const staged = run( [ 'diff', '--cached', '--quiet' ], {
				allowFail: true,
			} );
			if ( staged.status === 0 && store.head ) {
				return store.head;
			}
			if ( staged.status === 0 && ! store.exists ) {
				return null;
			}
			run( [
				'-c',
				'user.name=github-actions[bot]',
				'-c',
				'user.email=41898282+github-actions[bot]@users.noreply.github.com',
				'commit',
				'-q',
				'--no-verify',
				'-m',
				message,
			] );
			const push = run(
				[ 'push', '-q', 'origin', `HEAD:refs/heads/${ STORE_BRANCH }` ],
				{
					allowFail: true,
				}
			);
			if ( push.status === 0 ) {
				store.exists = true;
				store.head = run( [ 'rev-parse', 'HEAD' ] ).stdout.trim();
				return store.head;
			}
			if ( attempt === attempts ) {
				throw new Error(
					`push rejected after ${ attempts } attempts: ${ push.stderr.trim().split( '\n' ).pop() }`
				);
			}
			const delay = Math.min(
				baseDelayMs * 2 ** ( attempt - 1 ),
				baseDelayMs * 4
			);
			await sleep(
				delay + Math.floor( Math.random() * ( baseDelayMs / 2 ) )
			);
			// Someone else pushed (or created the branch): start again from the tip.
			store.exists = true;
			sync();
		}
		return store.head;
	};

	return store;
}

/**
 * Calls the GitHub REST API.
 *
 * @param {string} token GitHub token.
 * @param {string} route Path such as `/repos/o/r/pulls/1`.
 * @return {Promise<{data: Object, headers: Headers}>} Parsed response.
 * @throws {Error} On a non-2xx response.
 */
async function githubApi( token, route ) {
	const res = await fetch( `https://api.github.com${ route }`, {
		headers: {
			Accept: 'application/vnd.github+json',
			Authorization: `Bearer ${ token }`,
			'X-GitHub-Api-Version': '2022-11-28',
			'User-Agent': 'pr-screenshots-script',
		},
	} );
	if ( ! res.ok ) {
		throw new Error( `GitHub API ${ route } returned ${ res.status }` );
	}
	return { data: await res.json(), headers: res.headers };
}

/**
 * Reads required environment variables, validating their format.
 *
 * @param {Record<string, RegExp>} spec Variable name to pattern.
 * @return {Record<string, string>} Values.
 * @throws {Error} When a variable is missing or malformed.
 */
function requireEnv( spec ) {
	const out = {};
	for ( const [ name, re ] of Object.entries( spec ) ) {
		const value = process.env[ name ] ?? '';
		if ( ! re.test( value ) ) {
			throw new Error( `${ name } is missing or malformed` );
		}
		out[ name ] = value;
	}
	return out;
}

/**
 * Appends `key=value` lines to $GITHUB_OUTPUT (or prints them locally).
 *
 * @param {Record<string, string|number>} values Outputs.
 */
function setOutputs( values ) {
	const lines = Object.entries( values ).map(
		( [ k, v ] ) => `${ k }=${ v }`
	);
	if ( process.env.GITHUB_OUTPUT ) {
		fs.appendFileSync(
			process.env.GITHUB_OUTPUT,
			lines.join( '\n' ) + '\n'
		);
	} else {
		console.log( lines.join( '\n' ) );
	}
}

/**
 * Loads screens.json from the checkout.
 *
 * @return {ReturnType<typeof normaliseScreens>} Definition.
 */
function loadScreens() {
	const file = process.env.SCREENS_FILE || DEFAULT_SCREENS_FILE;
	return normaliseScreens( JSON.parse( fs.readFileSync( file, 'utf8' ) ) );
}

/**
 * Store remote and directory for this run.
 *
 * @param {string} repo `owner/name`.
 * @return {{remote: string, dir: string}} Location.
 */
function storeLocation( repo ) {
	return {
		remote: process.env.STORE_REMOTE || `https://github.com/${ repo }.git`,
		dir: path.resolve(
			process.env.STORE_DIR || '.artifacts/ci-screenshots-store'
		),
	};
}

// ── Subcommands ─────────────────────────────────────────────────────────────

/** Prints the capture environment fingerprint, recorded next to the PNGs. */
function cmdEnv() {
	let fonts = 'unknown';
	const fc = spawnSync( 'fc-list', [ '--format', '%{file}\\n' ], {
		encoding: 'utf8',
	} );
	if ( fc.status === 0 ) {
		const list = fc.stdout
			.split( '\n' )
			.filter( Boolean )
			.sort()
			.join( '\n' );
		fonts = createHash( 'sha256' )
			.update( list )
			.digest( 'hex' )
			.slice( 0, 16 );
	}
	const pw = readJson( 'node_modules/@playwright/test/package.json' );
	const image = [ process.env.ImageOS, process.env.ImageVersion ]
		.filter( Boolean )
		.join( '-' );
	// Software drawing can pick a code path by processor model, which may move
	// edge pixels between runners; recorded so a report can say so.
	const model = os.cpus()[ 0 ]?.model;
	const cpu = model
		? createHash( 'sha256' ).update( model ).digest( 'hex' ).slice( 0, 16 )
		: 'unknown';
	process.stdout.write(
		JSON.stringify(
			normaliseEnv( {
				runnerImage: image || 'local',
				fonts,
				playwright: pw?.version ?? 'unknown',
				cpu,
			} )
		) + '\n'
	);
}

/** Writes the per-screen capture table to the step summary and warns per failure. */
function cmdSummary() {
	const dir = process.env.SHOTS_DIR || '.artifacts/screenshots/ci';
	const report = readJson( path.join( dir, 'results.json' ) );
	if ( ! report ) {
		console.log(
			'::warning::PR screenshots: no results.json — the capture did not run.'
		);
		return;
	}
	const results = readResults( report );
	for ( const r of results.filter( ( x ) => x.status !== 'passed' ) ) {
		console.log(
			`::warning::PR screenshot "${ r.id }" (${ r.project }) not captured: ${ r.error || r.status }`
		);
	}
	const md = renderSummary( results );
	if ( process.env.GITHUB_STEP_SUMMARY ) {
		fs.appendFileSync( process.env.GITHUB_STEP_SUMMARY, md );
	} else {
		console.log( md );
	}
}

/** Publishes changed screens for a PR and writes the comment. */
async function cmdPublishPr() {
	const env = requireEnv( {
		REPO: REPO_RE,
		PR_NUMBER: /^\d{1,7}$/,
		HEAD_SHA: SHA_RE,
		GITHUB_TOKEN: /^\S+$/,
		RUN_URL: /^https:\/\/github\.com\/\S+$/,
	} );
	// A newer push supersedes this run; its own run will comment.
	const { data: pr } = await githubApi(
		env.GITHUB_TOKEN,
		`/repos/${ env.REPO }/pulls/${ env.PR_NUMBER }`
	);
	if ( pr?.head?.sha !== env.HEAD_SHA ) {
		console.log( 'PR head moved on since this run started; skipping.' );
		setOutputs( { skip: 'true', changed_count: 0 } );
		return;
	}

	const shotsDir = process.env.SHOTS_DIR || '.artifacts/screenshots/ci';
	const commentPath = path.resolve(
		process.env.COMMENT_PATH ||
			'.artifacts/reports/pr-screenshots-comment.md'
	);
	const def = loadScreens();
	const { hashes, rejected } = collectShots( shotsDir, def );
	if ( rejected ) {
		console.log(
			`::warning::PR screenshots: ignored ${ rejected } file(s) outside the allow-list.`
		);
	}
	if ( ! Object.keys( hashes ).length ) {
		throw new Error( 'no screenshots in the artefact' );
	}
	const prEnv = normaliseEnv( readJson( path.join( shotsDir, 'env.json' ) ) );

	const store = openStore( {
		...storeLocation( env.REPO ),
		token: env.GITHUB_TOKEN,
	} );
	const baseline = store.exists
		? normaliseManifest( store.read( 'main/manifest.json' ), def )
		: null;
	const baseStoreSha = baseline ? store.head : null;
	let noise = 0;
	const sameImage = makeShotComparer( {
		prDir: shotsDir,
		baseDir: path.join( store.root, 'main' ),
		prHashes: hashes,
		baseHashes: baseline?.files ?? {},
		def,
	} );
	const rows = diffShots( hashes, baseline?.files ?? null, def, ( key ) => {
		const same = sameImage( key );
		noise += same ? 1 : 0;
		return same;
	} );
	if ( noise ) {
		console.log(
			`PR screenshots: ${ noise } shot(s) differ from the baseline only by sub-pixel rendering noise; treated as unchanged.`
		);
	}
	const toPush = filesToPush( rows );
	const prDir = `pr-${ env.PR_NUMBER }`;

	const galleryUrl = galleryPageUrl(
		process.env.GALLERY_BASE_URL,
		env.PR_NUMBER
	);
	// Read now, not inside the commit: a retried push would see a newer `main/`
	// than the one this run compared against.
	const befores = new Map();
	if ( galleryUrl ) {
		for ( const key of toPush ) {
			const png = readVerifiedPng(
				path.join( store.root, 'main' ),
				key,
				baseline?.files[ key ],
				def
			);
			if ( png ) {
				befores.set( key, png );
			}
		}
	}
	const prStoreSha = await store.commitAndPush(
		( dir ) => {
			if ( galleryUrl && toPush.length ) {
				installGalleryViewer( dir );
			}
			// Older head-SHA folders go; comments pointing at them stay valid
			// because their URLs are pinned to older store commits.
			fs.rmSync( path.join( dir, prDir ), {
				recursive: true,
				force: true,
			} );
			for ( const key of toPush ) {
				const target = path.join( dir, prDir, env.HEAD_SHA, key );
				fs.mkdirSync( path.dirname( target ), { recursive: true } );
				fs.copyFileSync( path.join( shotsDir, key ), target );
			}
			if ( galleryUrl && toPush.length ) {
				const prPage = path.join( dir, prDir );
				for ( const [ key, png ] of befores ) {
					const target = path.join(
						prPage,
						env.HEAD_SHA,
						'before',
						key
					);
					fs.mkdirSync( path.dirname( target ), { recursive: true } );
					fs.writeFileSync( target, png );
				}
				fs.writeFileSync(
					path.join( prPage, 'slides.json' ),
					JSON.stringify( {
						pr: Number( env.PR_NUMBER ),
						slides: buildSlides( {
							rows,
							def,
							headSha: env.HEAD_SHA,
							details: sameImage.details,
							befores,
						} ),
					} )
				);
				fs.copyFileSync(
					path.join( GALLERY_SRC, 'index.html' ),
					path.join( prPage, 'index.html' )
				);
			}
		},
		`PR #${ env.PR_NUMBER } @ ${ env.HEAD_SHA.slice( 0, 7 ) }: ${ toPush.length } screenshot(s)`
	);

	const markdown = renderComment( {
		rows,
		def,
		repo: env.REPO,
		prNumber: env.PR_NUMBER,
		headSha: env.HEAD_SHA,
		prStoreSha,
		baseStoreSha,
		baseline,
		envDiff: envDifferences( baseline?.env, prEnv ),
		runUrl: env.RUN_URL,
		galleryUrl: toPush.length ? galleryUrl : '',
	} );
	fs.mkdirSync( path.dirname( commentPath ), { recursive: true } );
	fs.writeFileSync( commentPath, markdown );

	const changedCount = rows.filter( isChangedRow ).length;
	const missingCount = countMissing( rows );
	console.log(
		`PR screenshots: ${ changedCount } changed screen(s), ${ missingCount } not captured, ${ toPush.length } file(s) pushed.`
	);
	let needsComment = changedCount > 0 || missingCount > 0;
	if ( ! needsComment ) {
		try {
			needsComment = await prTouchesScreens(
				env.GITHUB_TOKEN,
				env.REPO,
				env.PR_NUMBER
			);
		} catch ( err ) {
			// A spare short comment is better than an unexplained silence.
			console.log(
				`::warning::PR screenshots: changed files unknown, so commenting anyway: ${ err.message }`
			);
			needsComment = true;
		}
	}
	setOutputs( {
		skip: 'false',
		changed_count: changedCount,
		missing_count: missingCount,
		// A comment is opened for a change, a failed shot, or a PR that edits
		// screen files. Otherwise only an existing comment is refreshed, so a PR
		// with no screen work stays quiet.
		needs_comment: needsComment ? 'true' : 'false',
		comment_path: commentPath,
	} );
}

/**
 * Whether a PR changes files behind a screen, reading its file list page by page.
 *
 * @param {string} token  GitHub token.
 * @param {string} repo   `owner/name`.
 * @param {string} number PR number.
 * @return {Promise<boolean>} True when it does.
 * @throws {Error} When the list cannot be read.
 */
async function prTouchesScreens( token, repo, number ) {
	// GitHub lists at most 3000 files of a PR.
	for ( let page = 1; page <= 30; page++ ) {
		const { data } = await githubApi(
			token,
			`/repos/${ repo }/pulls/${ number }/files?per_page=100&page=${ page }`
		);
		if ( touchesScreens( data.map( ( file ) => file.filename ) ) ) {
			return true;
		}
		if ( data.length < 100 ) {
			break;
		}
	}
	return false;
}

/** Replaces the baseline in the store with this capture (on `main`). */
async function cmdPublishBaseline() {
	const env = requireEnv( {
		REPO: REPO_RE,
		MAIN_SHA: SHA_RE,
		GITHUB_TOKEN: /^\S+$/,
	} );
	const shotsDir = process.env.SHOTS_DIR || '.artifacts/screenshots/ci';
	const def = loadScreens();
	const { hashes } = collectShots( shotsDir, def );
	if ( ! Object.keys( hashes ).length ) {
		throw new Error( 'no screenshots captured' );
	}
	const captureEnv = normaliseEnv(
		readJson( path.join( shotsDir, 'env.json' ) )
	);
	const store = openStore( {
		...storeLocation( env.REPO ),
		token: env.GITHUB_TOKEN,
	} );

	const sha = await store.commitAndPush(
		( dir ) => {
			const old = normaliseManifest(
				readJson( path.join( dir, 'main/manifest.json' ) ),
				def
			);
			const files = {};
			for ( const screen of def.screens ) {
				const { id } = screen;
				for ( const { id: viewport } of def.viewports ) {
					if ( ! coversViewport( screen, viewport ) ) {
						// Dropped from this screen: left out of the new manifest,
						// so the prune below removes its old image.
						continue;
					}
					const key = `${ viewport }/${ id }.png`;
					if ( hashes[ key ] ) {
						files[ key ] = hashes[ key ];
					} else if ( old?.files[ key ] ) {
						// A failed shot keeps its previous baseline instead of making
						// every later PR show the screen as new.
						console.log(
							`::warning::Baseline: ${ key } not captured; keeping the previous one.`
						);
						files[ key ] = old.files[ key ];
					}
				}
			}
			const same =
				old &&
				JSON.stringify( old.files ) === JSON.stringify( files ) &&
				JSON.stringify( old.env ) === JSON.stringify( captureEnv );
			if ( same ) {
				return; // Nothing visual changed: no commit, keep the old manifest.
			}
			const mainDir = path.join( dir, 'main' );
			for ( const vp of fs.existsSync( mainDir )
				? fs.readdirSync( mainDir )
				: [] ) {
				const vpDir = path.join( mainDir, vp );
				if ( ! fs.statSync( vpDir ).isDirectory() ) {
					continue;
				}
				for ( const f of fs.readdirSync( vpDir ) ) {
					if ( ! files[ `${ vp }/${ f }` ] ) {
						fs.rmSync( path.join( vpDir, f ), { force: true } );
					}
				}
			}
			for ( const key of Object.keys( hashes ) ) {
				const target = path.join( mainDir, key );
				fs.mkdirSync( path.dirname( target ), { recursive: true } );
				fs.copyFileSync( path.join( shotsDir, key ), target );
			}
			fs.writeFileSync(
				path.join( mainDir, 'manifest.json' ),
				JSON.stringify(
					{
						sha: env.MAIN_SHA,
						capturedAt: new Date().toISOString(),
						env: captureEnv,
						files,
					},
					null,
					2
				) + '\n'
			);
		},
		`Baseline from main @ ${ env.MAIN_SHA.slice( 0, 7 ) }`
	);
	console.log( `Baseline store commit: ${ sha }` );
}

/**
 * Whether a PR folder's gallery needs nothing outside the folder. Galleries made
 * before "before" images were copied point at `main/`, which moves on after a
 * merge, so they would compare the new screen with itself.
 *
 * @param {string} dir Path of the PR folder.
 * @return {boolean} True when it can stay online.
 */
function isSelfContainedGallery( dir ) {
	const slides = readJson( path.join( dir, 'slides.json' ) )?.slides;
	return (
		Array.isArray( slides ) &&
		slides.length > 0 &&
		slides.every(
			( s ) =>
				typeof s?.before === 'string' && ! s.before.startsWith( '..' )
		)
	);
}

/**
 * Deletes closed PRs' folders, keeping the newest galleries so their links still
 * work after a merge. The same sweep runs when a PR closes and by hand.
 */
async function cmdPrune() {
	const env = requireEnv( { REPO: REPO_RE, GITHUB_TOKEN: /^\S+$/ } );
	const store = openStore( {
		...storeLocation( env.REPO ),
		token: env.GITHUB_TOKEN,
	} );
	if ( ! store.exists ) {
		console.log( 'No store branch yet; nothing to prune.' );
		return;
	}

	// Listed before the open PRs, so a folder published in between is left alone.
	const listed = new Set(
		fs.existsSync( store.root ) ? fs.readdirSync( store.root ) : []
	);
	const open = new Set();
	for ( let page = 1; page <= 50; page++ ) {
		const { data } = await githubApi(
			env.GITHUB_TOKEN,
			`/repos/${ env.REPO }/pulls?state=open&per_page=100&page=${ page }`
		);
		for ( const p of data ) {
			open.add( `pr-${ p.number }` );
		}
		if ( data.length < 100 ) {
			break;
		}
	}

	let pruned = [];
	const sha = await store.commitAndPush( ( dir ) => {
		pruned = foldersToPrune(
			fs.readdirSync( dir ).filter( ( name ) => listed.has( name ) ),
			open,
			( name ) => isSelfContainedGallery( path.join( dir, name ) )
		);
		for ( const name of pruned ) {
			fs.rmSync( path.join( dir, name ), {
				recursive: true,
				force: true,
			} );
		}
	}, 'Prune closed PR screenshots' );
	console.log( `Pruned ${ pruned.length } folder(s); store at ${ sha }.` );
}

// ── Entry point ─────────────────────────────────────────────────────────────

const COMMANDS = {
	env: cmdEnv,
	summary: cmdSummary,
	'publish-pr': cmdPublishPr,
	'publish-baseline': cmdPublishBaseline,
	prune: cmdPrune,
};

/**
 * Runs a subcommand. Never exits non-zero: this is a review aid, so failures
 * become a workflow warning (and `skip=true` for publish-pr) instead.
 *
 * @param {string} name Subcommand.
 * @return {Promise<void>}
 */
export async function main( name ) {
	const command = COMMANDS[ name ];
	if ( ! command ) {
		console.log( `::warning::pr-screenshots: unknown command "${ name }"` );
		return;
	}
	try {
		await command();
	} catch ( err ) {
		console.log(
			`::warning::PR screenshots (${ name }) not published: ${ err.message }`
		);
		if ( name === 'publish-pr' ) {
			setOutputs( { skip: 'true', changed_count: 0 } );
		}
	}
}

if (
	process.argv[ 1 ] &&
	import.meta.url === pathToFileURL( process.argv[ 1 ] ).href
) {
	await main( process.argv[ 2 ] ?? '' );
}
