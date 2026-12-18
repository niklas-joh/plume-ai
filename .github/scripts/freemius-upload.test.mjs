// Tests for freemius-upload.sh with a pretend curl, so nothing touches Freemius.
// Run: node --test .github/scripts/freemius-upload.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import {
	mkdtempSync,
	mkdirSync,
	writeFileSync,
	readFileSync,
	chmodSync,
	existsSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const SCRIPT = join(
	dirname( fileURLToPath( import.meta.url ) ),
	'freemius-upload.sh'
);
const TOKEN = 'tok_SECRET_VALUE_1234567890';

const FS_CLASS = (
	id = '47394',
	call = "fs_dynamic_init(\n\t\t[\n\t\t\t'id' => '47394',\n\t\t]\n\t);"
) =>
	`<?php\nclass Freemius {\n\tpublic const PRODUCT_ID = '${ id }';\n\tpublic const PUBLIC_KEY = 'pk_13a5ffff46c6804c7d02f772f9eeb';\n\t${ call }\n}\n`;

// Builds a zip like bin/build-pro.sh does. Options break one thing at a time.
function makeZip(
	dir,
	{
		version = '2.3.0',
		header = version,
		id = '47394',
		extra = {},
		sdk = true,
		rootDir = 'plume-pro',
		call,
	} = {}
) {
	const src = join( dir, 'src' );
	const root = join( src, rootDir );
	mkdirSync( join( root, 'includes/Licensing' ), { recursive: true } );
	writeFileSync(
		join( root, 'plume-pro.php' ),
		`<?php\n/**\n * Version:           ${ header }\n */\n`
	);
	writeFileSync(
		join( root, 'includes/Licensing/Freemius.php' ),
		FS_CLASS( id, call )
	);
	if ( sdk ) {
		mkdirSync( join( root, 'vendor/freemius/wordpress-sdk' ), {
			recursive: true,
		} );
		writeFileSync(
			join( root, 'vendor/freemius/wordpress-sdk/start.php' ),
			'<?php\n'
		);
	}
	for ( const [ name, body ] of Object.entries( extra ) ) {
		writeFileSync( join( root, name ), body );
	}
	const zip = join( dir, `plume-pro-${ version }.zip` );
	const r = spawnSync( 'zip', [ '-rq', zip, rootDir ], { cwd: src } );
	assert.equal( r.status, 0, 'zip fixture failed' );
	return zip;
}

// Puts a pretend curl first on PATH. It logs the arguments and the auth file it was given,
// then answers from a script: GET returns `list` (or `pages[offset]`), POST returns `post`,
// PUT returns `put`, and GET tags/latest.json?type=X returns `latest[X]` (a 404 when absent).
function setup( {
	list = { tags: [] },
	pages = {},
	listCode = 200,
	post = { id: 99, version: '2.3.0', release_mode: 'pending' },
	postCode = 200,
	put = { id: 99, version: '2.3.0', release_mode: 'released' },
	putCode = 200,
	latest = {},
} = {} ) {
	const dir = mkdtempSync( join( tmpdir(), 'fsup-' ) );
	const bin = join( dir, 'bin' );
	mkdirSync( bin );
	writeFileSync( join( dir, 'list.json' ), JSON.stringify( list ) );
	writeFileSync( join( dir, 'put.json' ), JSON.stringify( put ) );
	writeFileSync( join( dir, 'post.json' ), JSON.stringify( post ) );
	for ( const [ type, body ] of Object.entries( latest ) ) {
		writeFileSync(
			join( dir, `latest-${ type }.json` ),
			JSON.stringify( body )
		);
	}
	for ( const [ offset, body ] of Object.entries( pages ) ) {
		writeFileSync(
			join( dir, `list-${ offset }.json` ),
			JSON.stringify( body )
		);
	}
	writeFileSync(
		join( bin, 'curl' ),
		`#!/usr/bin/env bash
set -euo pipefail
out=""; method=GET; auth=""; url=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    -o) out="$2"; shift 2 ;;
    -w|--max-time) shift 2 ;;
    -H) case "$2" in @*) auth="\${2#@}" ;; *) echo "HEADER $2" >> "${ dir }/calls.log" ;; esac; shift 2 ;;
    --data) echo "DATA $2" >> "${ dir }/calls.log"; shift 2 ;;
    -X) method="$2"; shift 2 ;;
    -F) echo "FORM $2" >> "${ dir }/calls.log"; shift 2 ;;
    -sS) shift ;;
    *) url="$1"; shift ;;
  esac
done
echo "$method $url" >> "${ dir }/calls.log"
cat "$auth" > "${ dir }/auth.seen"
if [[ "$method" == POST ]]; then cp "${ dir }/post.json" "$out"; printf '${ postCode }'
elif [[ "$method" == PUT ]]; then cp "${ dir }/put.json" "$out"; printf '${ putCode }'
elif [[ "$url" == *tags/latest.json* ]]; then
  type="\${url##*type=}"
  if [[ -f "${ dir }/latest-$type.json" ]]; then cp "${ dir }/latest-$type.json" "$out"; printf '200'
  else echo '{"error":{"type":"NotFound","message":"No deployment","code":"not_found"}}' > "$out"; printf '404'; fi
else
  off="\${url##*offset=}"
  if [[ -f "${ dir }/list-$off.json" ]]; then cp "${ dir }/list-$off.json" "$out"; else cp "${ dir }/list.json" "$out"; fi
  printf '${ listCode }'
fi
`
	);
	chmodSync( join( bin, 'curl' ), 0o755 );
	return dir;
}

function run( dir, zip, { token = TOKEN, release } = {} ) {
	const summary = join( dir, 'summary.md' );
	const env = {
		...process.env,
		PATH: `${ join( dir, 'bin' ) }:${ process.env.PATH }`,
		GITHUB_STEP_SUMMARY: summary,
	};
	delete env.FREEMIUS_AUTO_RELEASE;
	if ( release !== undefined ) {
		env.FREEMIUS_AUTO_RELEASE = release;
	}
	if ( token === null ) {
		delete env.FREEMIUS_DEPLOY_TOKEN;
	} else {
		env.FREEMIUS_DEPLOY_TOKEN = token;
	}
	const r = spawnSync( 'bash', [ SCRIPT, zip ], { env, encoding: 'utf8' } );
	const calls = existsSync( join( dir, 'calls.log' ) )
		? readFileSync( join( dir, 'calls.log' ), 'utf8' ).trim().split( '\n' )
		: [];
	return {
		...r,
		calls,
		all: `${ r.stdout }${ r.stderr }`,
		summary: existsSync( summary ) ? readFileSync( summary, 'utf8' ) : '',
	};
}

test( 'uploads a good zip and then releases it', () => {
	const dir = setup();
	const r = run( dir, makeZip( dir ) );
	assert.equal( r.status, 0, r.all );
	assert.equal( r.calls.length, 6 );
	assert.match(
		r.calls[ 0 ],
		/^GET https:\/\/api\.freemius\.com\/v1\/products\/47394\/tags\.json\?count=50&offset=0$/
	);
	assert.match(
		r.calls[ 1 ],
		/^FORM file=@.*plume-pro-2\.3\.0\.zip;type=application\/zip$/
	);
	assert.equal(
		r.calls[ 2 ],
		'POST https://api.freemius.com/v1/products/47394/tags.json'
	);
	assert.equal( r.calls[ 3 ], 'HEADER Content-Type: application/json' );
	assert.equal( r.calls[ 4 ], 'DATA {"release_mode":"released"}' );
	assert.equal(
		r.calls[ 5 ],
		'PUT https://api.freemius.com/v1/products/47394/tags/99.json'
	);
	assert.match( r.summary, /set it to \*\*released\*\*/ );
} );

test( 'leaves the version pending when FREEMIUS_AUTO_RELEASE is false', () => {
	const dir = setup();
	const r = run( dir, makeZip( dir ), { release: 'false' } );
	assert.equal( r.status, 0, r.all );
	assert.ok( ! r.calls.some( ( c ) => c.startsWith( 'PUT' ) ) );
	assert.ok( r.calls.some( ( c ) => c.startsWith( 'POST' ) ) );
	assert.match( r.summary, /pending/ );
	assert.match( r.summary, /no buyer can see it/ );
} );

test( 'refuses a FREEMIUS_AUTO_RELEASE value that is not true or false', () => {
	const dir = setup();
	const r = run( dir, makeZip( dir ), { release: 'maybe' } );
	assert.notEqual( r.status, 0 );
	assert.match( r.all, /FREEMIUS_AUTO_RELEASE must be true or false/ );
	assert.equal( r.calls.length, 0 );
} );

test( 'releases a pending version left by an earlier run, without uploading again', () => {
	const dir = setup( {
		list: {
			tags: [ { id: 77, version: '2.3.0', release_mode: 'pending' } ],
		},
	} );
	const r = run( dir, makeZip( dir ) );
	assert.equal( r.status, 0, r.all );
	assert.ok( ! r.calls.some( ( c ) => c.startsWith( 'POST' ) ) );
	assert.ok(
		r.calls.includes(
			'PUT https://api.freemius.com/v1/products/47394/tags/77.json'
		)
	);
	assert.match( r.summary, /now \*\*released\*\*/ );
} );

test( 'leaves an earlier pending version alone when released is switched off', () => {
	const dir = setup( {
		list: {
			tags: [ { id: 77, version: '2.3.0', release_mode: 'pending' } ],
		},
	} );
	const r = run( dir, makeZip( dir ), { release: 'false' } );
	assert.equal( r.status, 0, r.all );
	assert.deepEqual(
		r.calls.map( ( c ) => c.split( ' ' )[ 0 ] ),
		[ 'GET' ]
	);
} );

test( 'never touches a beta version', () => {
	const dir = setup( {
		list: { tags: [ { id: 8, version: '2.3.0', release_mode: 'beta' } ] },
	} );
	const r = run( dir, makeZip( dir ) );
	assert.equal( r.status, 0, r.all );
	assert.deepEqual(
		r.calls.map( ( c ) => c.split( ' ' )[ 0 ] ),
		[ 'GET' ]
	);
} );

test( 'fails, and says the version stays pending, when the release call is refused', () => {
	const dir = setup( {
		putCode: 402,
		put: {
			error: {
				type: 'PaymentRequired',
				message: 'No',
				code: 'payment_required',
			},
		},
	} );
	const r = run( dir, makeZip( dir ) );
	assert.notEqual( r.status, 0 );
	assert.match( r.all, /releasing 2\.3\.0 failed with HTTP 402/ );
	assert.match( r.all, /stays pending/ );
} );

test( 'fails if Freemius does not confirm the release', () => {
	const dir = setup( {
		put: { id: 99, version: '2.3.0', release_mode: 'pending' },
	} );
	const r = run( dir, makeZip( dir ) );
	assert.notEqual( r.status, 0 );
	assert.match( r.all, /did not confirm the release/ );
} );

test( 'sends the token as a Bearer header and never prints it', () => {
	const dir = setup();
	const r = run( dir, makeZip( dir ) );
	assert.equal(
		readFileSync( join( dir, 'auth.seen' ), 'utf8' ),
		`Authorization: Bearer ${ TOKEN }\n`
	);
	assert.ok( ! r.all.includes( TOKEN ) );
	assert.ok( ! r.summary.includes( TOKEN ) );
} );

test( 'does nothing when the version is already on Freemius', () => {
	const dir = setup( {
		list: {
			tags: [ { id: 5, version: '2.3.0', release_mode: 'released' } ],
		},
	} );
	const r = run( dir, makeZip( dir ) );
	assert.equal( r.status, 0, r.all );
	assert.deepEqual(
		r.calls.map( ( c ) => c.split( ' ' )[ 0 ] ),
		[ 'GET' ]
	);
	assert.match( r.all, /already on Freemius/ );
} );

test( 'fails if Freemius does not say pending', () => {
	const dir = setup( {
		post: { id: 9, version: '2.3.0', release_mode: 'released' },
	} );
	const r = run( dir, makeZip( dir ) );
	assert.notEqual( r.status, 0 );
	assert.match( r.all, /not 'pending'/ );
} );

test( 'fails if Freemius answers with a different version', () => {
	const dir = setup( {
		post: { id: 9, version: '1.0.0', release_mode: 'pending' },
	} );
	const r = run( dir, makeZip( dir ) );
	assert.notEqual( r.status, 0 );
	assert.match( r.all, /reports version/ );
} );

test( 'fails with the Freemius message on an HTTP error and does not upload on a bad list', () => {
	const bad = setup( {
		listCode: 401,
		list: {
			error: {
				type: 'UnauthorizedAccess',
				message: 'Nope',
				code: 'unauthorized_access',
			},
		},
	} );
	const r = run( bad, makeZip( bad ) );
	assert.notEqual( r.status, 0 );
	assert.match(
		r.all,
		/HTTP 401: UnauthorizedAccess: Nope \(unauthorized_access\)/
	);
	assert.equal( r.calls.length, 1 );

	const odd = setup( { list: { something: 'else' } } );
	const r2 = run( odd, makeZip( odd ) );
	assert.notEqual( r2.status, 0 );
	assert.match( r2.all, /shape this script does not know/ );
	assert.equal( r2.calls.length, 1 );
} );

test( 'fails if the token is missing', () => {
	const dir = setup();
	const r = run( dir, makeZip( dir ), { token: null } );
	assert.notEqual( r.status, 0 );
	assert.match( r.all, /FREEMIUS_DEPLOY_TOKEN is not set/ );
	assert.equal( r.calls.length, 0 );
} );

test( 'refuses a zip that is not what the build makes, before any call', () => {
	const cases = [
		[ { header: '9.9.9' }, /plugin header says 9\.9\.9/ ],
		[ { header: '' }, /plugin header says nothing/ ],
		[ { id: '12345' }, /product id 47394/ ],
		[ { sdk: false }, /SDK is missing/ ],
		// Freemius rejects a zip whose init call is not given its settings array in place.
		[
			{ call: 'fs_dynamic_init( self::config() );' },
			/settings array written directly/,
		],
		[
			{
				extra: {
					'leak.php':
						"<?php $k = 'sk_abcdefghijklmnopqrstuvwxyz123';",
				},
			},
			/secret key/,
		],
		[ { rootDir: 'other' }, /sit inside plume-pro\// ],
	];
	for ( const [ opts, expected ] of cases ) {
		const dir = setup();
		const r = run( dir, makeZip( dir, opts ) );
		assert.notEqual( r.status, 0, JSON.stringify( opts ) );
		assert.match( r.all, expected, JSON.stringify( opts ) );
		assert.equal( r.calls.length, 0, JSON.stringify( opts ) );
	}
} );

test( 'refuses a file with the wrong name', () => {
	const dir = setup();
	const good = makeZip( dir );
	const bad = join( dir, 'something.zip' );
	writeFileSync( bad, readFileSync( good ) );
	const r = run( dir, bad );
	assert.notEqual( r.status, 0 );
	assert.match( r.all, /must be named plume-pro-X\.Y\.Z\.zip/ );
} );

const fullPage = ( start = 0 ) => ( {
	tags: Array.from( { length: 50 }, ( _, i ) => ( {
		id: start + i,
		version: `0.0.${ start + i }`,
		release_mode: 'released',
	} ) ),
} );

test( 'finds the version on a later page and does not upload', () => {
	const dir = setup( {
		pages: {
			0: fullPage( 0 ),
			50: {
				tags: [
					{ id: 77, version: '2.3.0', release_mode: 'released' },
				],
			},
		},
	} );
	const r = run( dir, makeZip( dir ) );
	assert.equal( r.status, 0, r.all );
	assert.deepEqual(
		r.calls.map( ( c ) => c.split( ' ' )[ 0 ] ),
		[ 'GET', 'GET' ]
	);
	assert.match( r.all, /already on Freemius \(release mode: released\)/ );
} );

test( 'fails closed when the list never ends, and does not upload', () => {
	const dir = setup( { list: fullPage( 0 ) } );
	const r = run( dir, makeZip( dir ) );
	assert.notEqual( r.status, 0 );
	assert.match( r.all, /more than 1000 versions/ );
	assert.ok( ! r.calls.some( ( c ) => c.startsWith( 'POST' ) ) );
} );

test( 'fails with the Freemius message when the upload itself is refused', () => {
	const dir = setup( {
		postCode: 402,
		post: {
			error: {
				type: 'PaymentRequired',
				message: 'Plan limit',
				code: 'payment_required',
			},
		},
	} );
	const r = run( dir, makeZip( dir ) );
	assert.notEqual( r.status, 0 );
	assert.match(
		r.all,
		/upload failed with HTTP 402: PaymentRequired: Plan limit \(payment_required\)/
	);
} );

test( 'treats a matching version with no release mode as already uploaded', () => {
	const dir = setup( { list: { tags: [ { id: 5, version: '2.3.0' } ] } } );
	const r = run( dir, makeZip( dir ) );
	assert.equal( r.status, 0, r.all );
	assert.deepEqual(
		r.calls.map( ( c ) => c.split( ' ' )[ 0 ] ),
		[ 'GET' ]
	);
	assert.match( r.all, /already on Freemius \(release mode: unknown\)/ );
} );

const DUPLICATE = {
	error: {
		type: 'invalid_parameter',
		message: 'Deployment: Product version 2.3.0 already exists.',
		code: 'duplicate_plugin_version',
	},
};

test( 'accepts HTTP 201 from Freemius as a good upload, then releases it', () => {
	const dir = setup( { postCode: 201 } );
	const r = run( dir, makeZip( dir ) );
	assert.equal( r.status, 0, r.all );
	assert.ok(
		r.calls.some( ( c ) => c.startsWith( 'PUT' ) ),
		r.all
	);
	assert.match( r.summary, /set it to \*\*released\*\*/ );
} );

test( 'finds a pending version the list missed after a duplicate error, and releases it', () => {
	const dir = setup( {
		postCode: 400,
		post: DUPLICATE,
		latest: { pending: { id: 77, version: '2.3.0' } },
	} );
	const r = run( dir, makeZip( dir ) );
	assert.equal( r.status, 0, r.all );
	assert.ok(
		r.calls.includes(
			'PUT https://api.freemius.com/v1/products/47394/tags/77.json'
		),
		r.all
	);
	assert.equal( r.calls.filter( ( c ) => c.startsWith( 'POST' ) ).length, 1 );
	assert.match( r.summary, /already uploaded and pending/ );
} );

test( 'leaves a duplicate pending version alone when released is switched off', () => {
	const dir = setup( {
		postCode: 400,
		post: DUPLICATE,
		latest: { pending: { id: 77, version: '2.3.0' } },
	} );
	const r = run( dir, makeZip( dir ), { release: 'false' } );
	assert.equal( r.status, 0, r.all );
	assert.ok( ! r.calls.some( ( c ) => c.startsWith( 'PUT' ) ) );
} );

test( 'does nothing to a duplicate version that is already released', () => {
	const dir = setup( {
		postCode: 400,
		post: DUPLICATE,
		latest: {
			all: { id: 77, version: '2.3.0', release_mode: 'released' },
		},
	} );
	const r = run( dir, makeZip( dir ) );
	assert.equal( r.status, 0, r.all );
	assert.ok( ! r.calls.some( ( c ) => c.startsWith( 'PUT' ) ) );
	assert.match( r.summary, /release mode \*\*released\*\*/ );
} );

test( 'fails with the dashboard step when a duplicate version cannot be found at all', () => {
	const dir = setup( {
		postCode: 400,
		post: DUPLICATE,
		latest: { all: { id: 80, version: '9.9.9', release_mode: 'released' } },
	} );
	const r = run( dir, makeZip( dir ) );
	assert.notEqual( r.status, 0 );
	assert.match( r.all, /set 2\.3\.0 to Released/ );
	assert.ok( ! r.calls.some( ( c ) => c.startsWith( 'PUT' ) ) );
} );

test( 'a different 400 from the upload is still a failure', () => {
	const dir = setup( {
		postCode: 400,
		post: {
			error: { type: 'invalid_parameter', message: 'Nope', code: 'bad' },
		},
	} );
	const r = run( dir, makeZip( dir ) );
	assert.notEqual( r.status, 0 );
	assert.match( r.all, /upload failed with HTTP 400/ );
	assert.ok( ! r.calls.some( ( c ) => c.includes( 'latest.json' ) ) );
} );

test( 'falls back to the latest of any kind when the latest pending is another version', () => {
	const dir = setup( {
		postCode: 400,
		post: DUPLICATE,
		latest: {
			pending: { id: 90, version: '9.9.9' },
			all: { id: 77, version: '2.3.0', release_mode: 'beta' },
		},
	} );
	const r = run( dir, makeZip( dir ) );
	assert.equal( r.status, 0, r.all );
	assert.ok( ! r.calls.some( ( c ) => c.startsWith( 'PUT' ) ) );
	assert.match( r.summary, /release mode \*\*beta\*\*/ );
} );

test( 'prints an odd release mode from the API as unknown', () => {
	const dir = setup( {
		postCode: 400,
		post: DUPLICATE,
		latest: {
			all: { id: 77, version: '2.3.0', release_mode: 'x\ny::error::z' },
		},
	} );
	const r = run( dir, makeZip( dir ) );
	assert.equal( r.status, 0, r.all );
	assert.match( r.summary, /release mode \*\*unknown\*\*/ );
} );
