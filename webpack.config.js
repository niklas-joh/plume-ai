const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );

const config = {
	...defaultConfig,
	// Keep in sync with bin/check-wporg-zip.sh (Check 0) and tests/shell/check-wporg-zip.bats setup().
	entry: {
		'admin/index': path.resolve( __dirname, 'src/admin/index.js' ),
		'settings/index': path.resolve(
			__dirname,
			'src/admin/settings/index.js'
		),
		'editor/index': path.resolve( __dirname, 'src/editor/index.js' ),
		'seo/index': path.resolve( __dirname, 'src/seo/index.js' ),
		'images/index': path.resolve( __dirname, 'src/images/index.js' ),
		'commands/index': path.resolve( __dirname, 'src/commands/index.js' ),
		'designer/index': path.resolve( __dirname, 'src/designer/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'assets' ),
		clean: {
			keep: /plume-admin-widgets\.css|fonts[\\/]OFL\.txt|samples[\\/]|card[\\/]/,
		},
	},
};

// The card an AI app draws runs where there is no WordPress to take React and the
// @wordpress packages from, so it carries its own.
const cardConfig = {
	...defaultConfig,
	entry: {
		'card/index': path.resolve( __dirname, 'src/card/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'assets' ),
		clean: false,
	},
	optimization: { ...defaultConfig.optimization, splitChunks: false },
	plugins: defaultConfig.plugins.filter(
		( plugin ) =>
			! [
				'DependencyExtractionWebpackPlugin',
				'RtlCssPlugin',
				'CopyPlugin',
				'BlocksManifestPlugin',
			].includes( plugin.constructor.name )
	),
};

module.exports = [ config, cardConfig ];
