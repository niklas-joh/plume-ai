import { vi } from 'vitest';
import { issueChallenge } from '../../src/challenge';
import { TEST_CHALLENGE_SECRET } from './kv-mock';

/**
 * A fresh callback response, as the plugin's activation-verify route answers.
 * Defaults to 200 `application/json` `{"verified":true}`.
 *
 * @param {string}                 body    Response body.
 * @param {number}                 status  HTTP status.
 * @param {Record<string, string>} headers Response headers.
 * @return {Response} The response.
 */
export function callbackResponse(
	body = '{"verified":true}',
	status = 200,
	headers: Record< string, string > = { 'Content-Type': 'application/json' }
): Response {
	return new Response( body, { status, headers } );
}

/**
 * Stub the global fetch with a callback that answers with a fresh response on
 * every call (a Response body can only be read once).
 *
 * @param {Function} make Builds each response; defaults to the verified callback.
 * @return {ReturnType<typeof vi.fn>} The fetch mock.
 */
export function stubVerifyFetch(
	make: ( url: string ) => Response | Promise< Response > = () =>
		callbackResponse()
) {
	const fetchMock = vi.fn( async ( input: RequestInfo | URL ) =>
		make( String( input ) )
	);
	vi.stubGlobal( 'fetch', fetchMock );
	return fetchMock;
}

/**
 * A valid challenge signed with the test secret that makeEnv() sets.
 *
 * @param {number} nowSeconds Issued-at time; defaults to now.
 * @return {Promise<string>} The token.
 */
export function testChallenge( nowSeconds?: number ): Promise< string > {
	return issueChallenge( TEST_CHALLENGE_SECRET, nowSeconds );
}
