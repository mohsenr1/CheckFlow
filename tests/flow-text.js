/**
 * Flow diagram text checks.
 *
 * `wrapText()` keeps a card's title, route, rule and branch text inside the
 * card. A rule that holds a long checkout value, or a word longer than the
 * card (an email address), must break at the card edge instead of running over
 * the next card. The function lives in assets/js/flow.js, which needs a DOM, so
 * this file reads its source and runs just the two helpers it needs.
 *
 * Run it with `node tests/flow-text.js`, or as part of `bin/run-tests.sh`.
 */

'use strict';

const fs = require( 'fs' );
const path = require( 'path' );

// CHECKFLOW_FLOW points the check at another copy, so a broken copy can be
// tried without touching the real file.
const SOURCE = process.env.CHECKFLOW_FLOW || path.join( __dirname, '..', 'assets', 'js', 'flow.js' );

/**
 * Return the source of a named function, from its `function` keyword to the
 * brace that closes it.
 *
 * @param {string} source Full file text.
 * @param {string} name   Function name.
 * @return {string} Function source.
 */
function functionSource( source, name ) {
	const start = source.indexOf( 'function ' + name + '(' );
	if ( start < 0 ) {
		throw new Error( 'function ' + name + '() not found in flow.js' );
	}
	let depth = 0;
	let quote = '';
	for ( let i = source.indexOf( '{', start ); i < source.length; i++ ) {
		const ch = source[ i ];
		if ( quote ) {
			if ( ch === '\\' ) {
				i++;
			} else if ( ch === quote ) {
				quote = '';
			}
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

const source = fs.readFileSync( SOURCE, 'utf8' );

/* eslint-disable no-new-func */
const repeat = new Function( 'return (' + functionSource( source, 'repeat' ) + ')' )();
const wrapText = new Function( 'repeat', 'return (' + functionSource( source, 'wrapText' ) + ')' )( repeat );
/* eslint-enable no-new-func */

const results = [];

/**
 * Record one check.
 *
 * @param {string}  label  What is checked.
 * @param {boolean} ok     Result.
 * @param {string}  detail Shown on failure.
 */
function check( label, ok, detail ) {
	results.push( { label, ok: Boolean( ok ), detail: detail || '' } );
}

const RULE_MAX = 34; // Characters that fit a rule line in a 216 px card.
const RULE_ROOM = 14; // Lines a rule may use before the text is cut.

// A word longer than the card: 120 characters with no space in it.
const longWord = 'x'.repeat( 120 );
const wordLines = wrapText( longWord, RULE_MAX, RULE_ROOM );
check(
	'a word longer than the card breaks at the card edge',
	wordLines.length > 1 && wordLines.every( ( line ) => line.length <= RULE_MAX ),
	'lines=' + JSON.stringify( wordLines )
);
check(
	'breaking a long word keeps every character',
	wordLines.join( '' ) === longWord,
	'joined=' + wordLines.join( '' ).length + ' chars, expected 120'
);

// A real email address from a skip rule: one token, far longer than a line.
const email = 'an-extraordinarily-long-customer-email-address@example-domain.test';
const emailRule = wrapText( '\u293c If Checkout fields · Billing: email contains ' + email, RULE_MAX, RULE_ROOM );
check(
	'a rule with an email address stays inside the rule width',
	emailRule.every( ( line ) => line.length <= RULE_MAX ),
	'longest=' + Math.max.apply( null, emailRule.map( ( line ) => line.length ) )
);
check(
	'a long rule keeps the whole email, not a cut one',
	// A hard break adds no space, so the address survives when spaces go.
	emailRule.join( '' ).replace( /\s+/g, '' ).indexOf( email ) >= 0,
	'lines=' + JSON.stringify( emailRule )
);

// A rule built from a long checkout value, as a funnel can hold.
const value = '1234 Some Very Long Street Name, Apartment 567, Building B, Rear Entrance';
const ruleLines = wrapText( '\u25c6 If Checkout fields · Billing: address line 1 contains ' + value, RULE_MAX, RULE_ROOM );
const widest = Math.max.apply( null, ruleLines.map( ( line ) => line.length ) );
check(
	'every line of a long rule fits the card',
	widest <= RULE_MAX,
	'widest=' + widest + ' limit=' + RULE_MAX + ' lines=' + JSON.stringify( ruleLines )
);
check(
	'a long rule fits inside the room of the card',
	ruleLines.length <= RULE_ROOM,
	'lines=' + ruleLines.length
);

// Text that needs more lines than the card has ends in an ellipsis.
const manyLines = wrapText( longWord, RULE_MAX, 3 );
check(
	'text longer than the room ends in an ellipsis on the last line',
	manyLines.length === 3 && manyLines[ 2 ].slice( -1 ) === '\u2026' && manyLines[ 2 ].length <= RULE_MAX,
	'lines=' + JSON.stringify( manyLines )
);

// Text that already fits is left alone.
check(
	'short text is not changed',
	JSON.stringify( wrapText( 'Checkout', RULE_MAX, RULE_ROOM ) ) === JSON.stringify( [ 'Checkout' ] ),
	'got=' + JSON.stringify( wrapText( 'Checkout', RULE_MAX, RULE_ROOM ) )
);

// A branch name has its own limits: 34 characters over six lines.
const branch = wrapText( 'Branch 1 \u2192 Big spenders get the survey with a very long name', 34, 6 );
check(
	'a branch name wraps inside the card over six lines',
	branch.length <= 6 && branch.every( ( line ) => line.length <= 34 ),
	'lines=' + JSON.stringify( branch )
);

let failed = 0;
results.forEach( ( result ) => {
	if ( ! result.ok ) {
		failed++;
	}
	console.log( ( result.ok ? 'PASS ' : 'FAIL ' ) + result.label + ( result.ok ? '' : '  → ' + result.detail ) );
} );
console.log( `\n${ results.length - failed } passed, ${ failed } failed (flow text)` );
process.exit( failed ? 1 : 0 );
