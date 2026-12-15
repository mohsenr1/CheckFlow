/**
 * Reader for the flow diagram's source, shared by the Node flow checks.
 *
 * `assets/js/flow.js` needs a DOM, so the checks cannot load it. They read the
 * file and run single functions from it instead. Finding a function in that
 * text is fiddly: braces inside strings and comments must not be counted, and
 * a comment can hold an apostrophe (“the card's centre”) that looks like the
 * start of a string. One reader keeps that rule in one place, so a check
 * cannot be left behind with an older copy.
 *
 * Each check file finds this module with `require( './flow-source' )`.
 */

'use strict';

const fs = require( 'fs' );
const path = require( 'path' );

// CHECKFLOW_FLOW points the checks at another copy, so a broken copy can be
// tried without touching the real file.
const FILE = process.env.CHECKFLOW_FLOW || path.join( __dirname, '..', 'assets', 'js', 'flow.js' );
const text = fs.readFileSync( FILE, 'utf8' );

/**
 * Return the source of a named function, from its `function` keyword to the
 * brace that closes it. Comments and strings are skipped, so a brace or a
 * quote inside one is not read as code.
 *
 * @param {string} name Function name.
 * @param {string} body Text to search. Defaults to the flow.js source.
 * @return {string} Function source.
 */
function functionSource( name, body ) {
	const source = body || text;
	const start = source.indexOf( 'function ' + name + '(' );
	if ( start < 0 ) {
		throw new Error( 'function ' + name + '() not found in ' + path.basename( FILE ) );
	}
	let depth = 0;
	let quote = '';
	let lineComment = false;
	let blockComment = false;
	for ( let i = source.indexOf( '{', start ); i < source.length; i++ ) {
		const ch = source[ i ];
		const next = source[ i + 1 ];
		if ( lineComment ) {
			if ( '\n' === ch ) {
				lineComment = false;
			}
			continue;
		}
		if ( blockComment ) {
			if ( '*' === ch && '/' === next ) {
				blockComment = false;
				i++;
			}
			continue;
		}
		if ( quote ) {
			if ( ch === '\\' ) {
				i++;
			} else if ( ch === quote ) {
				quote = '';
			}
			continue;
		}
		if ( '/' === ch && '/' === next ) {
			lineComment = true;
			i++;
			continue;
		}
		if ( '/' === ch && '*' === next ) {
			blockComment = true;
			i++;
			continue;
		}
		if ( ch === '"' || ch === "'" ) {
			quote = ch;
		} else if ( ch === '{' ) {
			depth++;
		} else if ( ch === '}' ) {
			depth--;
			if ( depth === 0 ) {
				return source.slice( start, i + 1 );
			}
		}
	}
	throw new Error( 'function ' + name + '() has no closing brace' );
}

/**
 * Read a number constant from flow.js, so a check follows the drawing when a
 * size changes instead of holding its own copy.
 *
 * @param {string} name Constant name.
 * @return {number} Its value.
 */
function constantValue( name ) {
	const match = new RegExp( 'var\\s+' + name + '\\s*=\\s*([0-9]+(?:\\.[0-9]+)?)' ).exec( text );
	if ( ! match ) {
		throw new Error( 'constant ' + name + ' not found in ' + path.basename( FILE ) );
	}
	return Number( match[ 1 ] );
}

module.exports = {
	functionSource: functionSource,
	constantValue: constantValue,
};
