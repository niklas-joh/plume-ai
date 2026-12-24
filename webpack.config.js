const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );

module.exports = {
	...defaultConfig,
	// Keep in sync with bin/check-wporg-zip.sh (Check 0) and tests/shell/check-wporg-zip.bats setup().
	entry: {
		'admin/index': path.resolve( __dirname, 'src/admin/index.js' ),
		'settings/index': path.resolve(
			__dirname,
			'src/admin/settings/index.js'
		),
		'editor/index': path.resolve( __dirname, 'src/editor/index.js' ),
		'usage/index': path.resolve( __dirname, 'src/usage/index.js' ),
		'seo/index': path.resolve( __dirname, 'src/seo/index.js' ),
		'images/index': path.resolve( __dirname, 'src/images/index.js' ),
		'commands/index': path.resolve( __dirname, 'src/commands/index.js' ),
		'pages/index': path.resolve( __dirname, 'src/admin/pages/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'assets' ),
		clean: {
			keep: /plume-admin-widgets\.css/,
		},
	},
};
