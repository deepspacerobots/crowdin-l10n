/**
 * Unit tests for format run detection.
 *
 * RichText values are plain objects ({ text, formats, start, end }), so these are
 * built by hand rather than pulling in @wordpress/rich-text — which is an external at
 * build time and not installed locally.
 */

import { getFormatRange, getFormatText } from '../text';

const FORMAT = 'crowdin-l10n/string';

/**
 * Build a RichText-shaped value.
 *
 * @param {string} text  Full text.
 * @param {number} from  Format run start (inclusive).
 * @param {number} to    Format run end (exclusive).
 * @param {number} caret Selection start.
 * @return {Object} Value.
 */
function value( text, from, to, caret ) {
	const formats = new Array( text.length );

	for ( let i = from; i < to; i++ ) {
		formats[ i ] = [ { type: FORMAT, attributes: { key: 'x.y' } } ];
	}

	return { text, formats, start: caret, end: caret };
}

describe( 'getFormatRange', () => {
	it( 'finds the run when the caret is inside it', () => {
		// "Hi <Join us> now" — run covers indices 3..10
		expect( getFormatRange( value( 'Hi Join us now', 3, 10, 6 ), FORMAT ) ).toEqual( {
			from: 3,
			to: 10,
		} );
	} );

	it( 'finds the run when the caret sits at its start', () => {
		expect( getFormatRange( value( 'Hi Join us now', 3, 10, 3 ), FORMAT ) ).toEqual( {
			from: 3,
			to: 10,
		} );
	} );

	it( 'finds the run when the caret sits just past its end', () => {
		expect( getFormatRange( value( 'Hi Join us now', 3, 10, 10 ), FORMAT ) ).toEqual( {
			from: 3,
			to: 10,
		} );
	} );

	it( 'returns null when the caret is outside any run', () => {
		expect( getFormatRange( value( 'Hi Join us now', 3, 10, 12 ), FORMAT ) ).toBeNull();
	} );

	it( 'returns null when there is no formatting at all', () => {
		expect( getFormatRange( { text: 'plain', formats: [], start: 2, end: 2 }, FORMAT ) ).toBeNull();
	} );

	it( 'returns null for empty text', () => {
		expect( getFormatRange( { text: '', formats: [], start: 0, end: 0 }, FORMAT ) ).toBeNull();
	} );

	it( 'stops at a character carrying only a different format', () => {
		const v = value( 'Hi Join us now', 3, 10, 4 );
		v.formats[ 6 ] = [ { type: 'core/bold' } ];

		// Index 6 no longer carries our format, so the run ends there rather than
		// running on to 10 — the check is per character, not per span.
		expect( getFormatRange( v, FORMAT ) ).toEqual( { from: 3, to: 6 } );
		expect( getFormatText( v, FORMAT ) ).toBe( 'Joi' );
	} );

	it( 'is not confused by other formats layered on the same characters', () => {
		const v = value( 'Hi Join us now', 3, 10, 6 );
		v.formats[ 6 ] = [ { type: FORMAT }, { type: 'core/bold' } ];

		expect( getFormatRange( v, FORMAT ) ).toEqual( { from: 3, to: 10 } );
	} );

	it( 'handles a run at the very start of the text', () => {
		expect( getFormatRange( value( 'Join us now', 0, 7, 0 ), FORMAT ) ).toEqual( { from: 0, to: 7 } );
	} );

	it( 'handles a run at the very end of the text', () => {
		const text = 'Hi Join us';
		expect( getFormatRange( value( text, 3, text.length, text.length ), FORMAT ) ).toEqual( {
			from: 3,
			to: text.length,
		} );
	} );

	it( 'does not merge two adjacent runs separated by plain text', () => {
		const text = 'AA BB CC';
		const v = value( text, 0, 2, 1 );
		// Add a second run at 6..8 which must not be absorbed.
		v.formats[ 6 ] = [ { type: FORMAT } ];
		v.formats[ 7 ] = [ { type: FORMAT } ];

		expect( getFormatRange( v, FORMAT ) ).toEqual( { from: 0, to: 2 } );
	} );
} );

describe( 'getFormatText', () => {
	it( 'returns the run text regardless of an empty selection', () => {
		expect( getFormatText( value( 'Hi Join us now', 3, 10, 6 ), FORMAT ) ).toBe( 'Join us' );
	} );

	it( 'returns an empty string when outside a run', () => {
		expect( getFormatText( value( 'Hi Join us now', 3, 10, 13 ), FORMAT ) ).toBe( '' );
	} );
} );
