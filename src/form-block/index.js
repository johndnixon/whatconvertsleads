/**
 * Registers the "WhatConverts Form" block in the editor. Its description is in
 * block.json, and the form is made on the server (see FormBlock.php), so
 * nothing is saved in the post except the block's two settings.
 */
// Supplied by WordPress when the editor loads (see Edit.js), so not installed here.
// eslint-disable-next-line import/no-unresolved
import { registerBlockType } from '@wordpress/blocks';
import metadata from './block.json';
import Edit from './Edit';

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => null,
} );
