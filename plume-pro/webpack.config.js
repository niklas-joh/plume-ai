const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );

// Plume Pro's own bundles. Shared components are imported from the free plugin's src/ and compiled in.
module.exports = {
	...defaultConfig,
	// Keep in sync with bin/build-pro.sh and tests/shell/build-pro.bats.
	entry: {
		'calendar/index': path.resolve( __dirname, 'src/calendar/index.js' ),
		'inbox/index': path.resolve( __dirname, 'src/inbox/index.js' ),
		'plan-week/index': path.resolve( __dirname, 'src/plan-week/index.js' ),
		'site-setup/index': path.resolve(
			__dirname,
			'src/site-setup/index.js'
		),
		'site-words/index': path.resolve(
			__dirname,
			'src/site-words/index.js'
		),
		'site-check/index': path.resolve(
			__dirname,
			'src/site-check/index.js'
		),
	},
	output: {
		...defaultConfig.output,
		// Only this folder is cleaned: assets/img/ beside it is committed.
		path: path.resolve( __dirname, 'assets/build' ),
		clean: true,
	},
};
