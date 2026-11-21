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

	it( 'interpolates no expression into any run script (values reach scripts only through env)', () => {
		let inRun = false;
		let runIndent = 0;
		for ( const line of lines ) {
			const indent = line.search( /\S/ );
			const runStart = line.match( /^(\s*)(- )?run:\s*(.*)$/ );
			if ( runStart ) {
				inRun = true;
				runIndent = runStart[ 1 ].length + ( runStart[ 2 ] ? 2 : 0 );
				expect( runStart[ 3 ] ).not.toMatch( /\$\{\{/ );
				continue;
			}
			if ( inRun && indent !== -1 && indent <= runIndent ) {
				inRun = false;
			}
			if ( inRun ) {
				expect( line ).not.toMatch( /\$\{\{/ );
			}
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
