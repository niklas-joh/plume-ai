import { resolve } from 'node:path';
import { defineConfig } from 'vitest/config';
export default defineConfig( {
	resolve: {
		alias: {
			// The module only exists in the Workers runtime; see the shim.
			'cloudflare:workers': resolve(
				'test/helpers/cloudflare-workers-shim.ts'
			),
		},
	},
	test: {
		environment: 'node',
		globals: true,
		tsconfig: './tsconfig.test.json',
	},
} );
