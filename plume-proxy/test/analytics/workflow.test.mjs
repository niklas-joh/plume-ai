// Guards on .github/workflows/analytics-export.yml (public repository: run logs are public).
import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const workflow = fs.readFileSync( path.join( here, '../../../.github/workflows/analytics-export.yml' ), 'utf8' );
const lines = workflow.split( '\n' );

describe( 'analytics-export workflow', () => {
	it( 'never sets ANALYTICS_BQ_VERBOSE (bq errors can quote site addresses)', () => {
		expect( workflow ).not.toContain( 'ANALYTICS_BQ_VERBOSE' );
	} );

	it( 'interpolates no input into a run script except the fixed dry_run literal', () => {
		for ( const line of lines.filter( ( l ) => /^\s*(- )?run:/.test( l ) ) ) {
			const rest = line.replace( "${{ inputs.dry_run && '--dry-run' || '' }}", '' );
			expect( rest ).not.toMatch( /\$\{\{/ );
		}
	} );

	it( 'keeps permissions minimal and actions pinned to commit SHAs', () => {
		expect( workflow ).toMatch( /^permissions: \{\}$/m );
		expect( workflow ).toMatch( /^ {6}contents: read$/m );
		expect( workflow ).toMatch( /^ {6}id-token: write$/m );
		expect( workflow ).toMatch( /persist-credentials: false/ );
		expect( workflow ).toMatch( /environment: analytics/ );
		expect( workflow ).toMatch( /vars\.ANALYTICS_EXPORT_ENABLED == 'true'/ );
		for ( const line of lines.filter( ( l ) => /uses:/.test( l ) ) ) {
			expect( line ).toMatch( /@[0-9a-f]{40}\b/ );
		}
	} );

	it( 'uploads no artifact', () => {
		expect( workflow ).not.toMatch( /upload-artifact/ );
	} );

	it( 'gates the BigQuery load on a non-dry-run (a dry run must write nothing)', () => {
		expect( workflow ).toMatch( /Load into BigQuery[\s\S]*?if: \$\{\{ !inputs\.dry_run \}\}/ );
	} );
} );
