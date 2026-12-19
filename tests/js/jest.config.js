/**
 * Jest settings for the React screens. Run with: npm run test:js
 *
 * Built on the settings that @wordpress/scripts ships, with two additions:
 * the test setup file, and a rule that every import of React resolves to the
 * one copy in node_modules. Some WordPress packages bring their own copy, and
 * two copies of React in one test give "invalid hook call" errors.
 */
const preset = require( '@wordpress/scripts/config/jest-unit.config.js' );
const path = require( 'path' );

const root = path.resolve( __dirname, '../..' );

module.exports = {
	...preset,
	rootDir: root,
	roots: [ '<rootDir>/tests/js' ],
	testMatch: [ '<rootDir>/tests/js/**/*.test.js' ],
	setupFilesAfterEnv: [
		...( preset.setupFilesAfterEnv || [] ),
		'<rootDir>/tests/js/setup.js',
	],
	moduleNameMapper: {
		...( preset.moduleNameMapper || {} ),
		'^react$': '<rootDir>/node_modules/react',
		'^react/(.*)$': '<rootDir>/node_modules/react/$1',
		'^react-dom$': '<rootDir>/node_modules/react-dom',
		'^react-dom/(.*)$': '<rootDir>/node_modules/react-dom/$1',
	},
};