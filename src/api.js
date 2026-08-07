/**
 * Thin wrapper over the plugin's REST endpoints.
 *
 * Everything here hits the local mirror only; Crowdin is contacted by the server-side
 * push queue, never from the editor.
 */

import apiFetch from '@wordpress/api-fetch';

const NS = '/crowdin-l10n/v1';

export function fetchLocales() {
	return apiFetch( { path: `${ NS }/locales` } );
}

export function searchStrings( search = '', perPage = 20 ) {
	return apiFetch( {
		path: `${ NS }/strings?search=${ encodeURIComponent( search ) }&per_page=${ perPage }`,
	} );
}

export function fetchString( identifier ) {
	return apiFetch( { path: `${ NS }/strings/${ encodeURIComponent( identifier ) }` } );
}

export function saveString( data ) {
	return apiFetch( {
		path: `${ NS }/strings`,
		method: 'POST',
		data,
	} );
}

/**
 * Generate a collision-resistant identifier.
 *
 * Done client-side so the popover can prefill a key the moment it opens, without a
 * round trip. The server still enforces uniqueness.
 *
 * @return {string} A new identifier.
 */
export function generateIdentifier() {
	const bytes = new Uint8Array( 5 );
	window.crypto.getRandomValues( bytes );

	const hex = Array.from( bytes )
		.map( ( b ) => b.toString( 16 ).padStart( 2, '0' ) )
		.join( '' );

	return `inline.${ hex }`;
}
