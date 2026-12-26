// Writes and guards test/contract/error-codes.json: every code a chat route
// refusal can carry. A PHPUnit test checks the plugin's list against it.
// Regenerate it with `npm run contract`.

import { describe, it, expect } from 'vitest';
import { ERROR_CODES } from '../src/errors';

describe( 'error codes contract', () => {
	it( 'matches the file the plugin is tested against', async () => {
		await expect(
			JSON.stringify( ERROR_CODES, null, '\t' ) + '\n'
		).toMatchFileSnapshot( './contract/error-codes.json' );
	} );
} );
