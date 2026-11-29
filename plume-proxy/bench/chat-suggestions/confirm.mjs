// @ts-check
/**
 * Shared terminal confirmation for the spend-guarded entry points (run.mjs live
 * mode, worker-check.mjs --spend).
 */

import readline from 'node:readline/promises';

/**
 * Ask on the terminal; refuses when stdin is not interactive.
 *
 * @param {string} question Question.
 * @return {Promise<boolean>} True when the answer is "yes"; false when stdin is not interactive.
 */
export async function terminalConfirm( question ) {
	if ( ! process.stdin.isTTY ) {
		return false;
	}
	const rl = readline.createInterface( { input: process.stdin, output: process.stdout } );
	try {
		return ( await rl.question( `${ question } Type "yes" to continue: ` ) ).trim().toLowerCase() === 'yes';
	} finally {
		rl.close();
	}
}
