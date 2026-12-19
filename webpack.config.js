/**
 * Webpack configuration: the @wordpress/scripts defaults plus one change.
 *
 * The change is the entry points. The defaults look for block.json files and,
 * when they find any, drop src/index.js (the admin screens). So the admin
 * screens are named here, and the block's script is still found from its
 * block.json.
 *
 * About JSX: the four files that contain it start with the comments
 * `@jsxRuntime classic`, `@jsx createElement` and `@jsxFrag Fragment`, and
 * import createElement from @wordpress/element. That makes the build call
 * WordPress's own createElement and never use React's "jsx-runtime". The
 * defaults would otherwise need that runtime from WordPress as a separate
 * script (`react-jsx-runtime`), which WordPress only registers from version
 * 6.6, while this plugin supports 6.4. Bundling a copy of it instead is what
 * Plugin Check rejects. Calling createElement needs neither, and every
 * WordPress version has it.
 */

const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

const defaultEntry = defaultConfig.entry;

module.exports = {
	...defaultConfig,
	entry: () => ( {
		index: './src/index.js',
		...( 'function' === typeof defaultEntry
			? defaultEntry()
			: defaultEntry ),
	} ),
};