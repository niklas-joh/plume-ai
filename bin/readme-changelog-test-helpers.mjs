// Shared set-up for the tests of the release summary scripts. Not a test file.
import { spawnSync } from 'node:child_process';
import {
	existsSync,
	mkdtempSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const DRAFT_SCRIPT = fileURLToPath(
	new URL( './readme-changelog-draft.mjs', import.meta.url )
);

/**
 * Runs the draft script's `apply` command on a throwaway readme and draft.
 *
 * @param {string}   readme Readme contents before the run.
 * @param {string}   draft  Draft contents.
 * @param {string[]} flags  Extra flags, for example `--pro`.
 * @return {{r: Object, readme: string, wording: string}} The process result, the
 * readme afterwards and what was written to WORDING_FILE.
 */
export function runApply( readme, draft, flags = [] ) {
	const dir = mkdtempSync( join( tmpdir(), 'apply-' ) );
	const readmePath = join( dir, 'readme.txt' );
	const draftPath = join( dir, 'draft.md' );
	const wordingPath = join( dir, 'wording.txt' );
	try {
		writeFileSync( readmePath, readme );
		writeFileSync( draftPath, draft );
		const r = spawnSync(
			process.execPath,
			[ DRAFT_SCRIPT, 'apply', ...flags, draftPath, readmePath ],
			{
				cwd: dir,
				encoding: 'utf8',
				env: { ...process.env, WORDING_FILE: wordingPath },
			}
		);
		return {
			r,
			readme: readFileSync( readmePath, 'utf8' ),
			wording: existsSync( wordingPath )
				? readFileSync( wordingPath, 'utf8' )
				: '',
		};
	} finally {
		rmSync( dir, { recursive: true, force: true } );
	}
}
