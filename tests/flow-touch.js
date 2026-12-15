/**
 * Flow diagram touch-action checks.
 *
 * A card and its port must keep `touch-action: none` so a finger drags them,
 * while the drawing keeps `touch-action: pan-x pan-y` so the empty canvas can
 * still be panned on a phone. This file reads assets/css/admin.css and checks
 * those rules, so a future CSS change cannot silently break card dragging.
 *
 * Run it with `node tests/flow-touch.js`, or as part of `bin/run-tests.sh`.
 */

'use strict';

const fs = require( 'fs' );
const path = require( 'path' );

const SOURCE = process.env.CHECKFLOW_CSS || path.join( __dirname, '..', 'assets', 'css', 'admin.css' );

const css = fs.readFileSync( SOURCE, 'utf8' ).replace( /\/\*[\s\S]*?\*\//g, '' );

const results = [];

function check( label, ok, detail ) {
	results.push( { label, ok: Boolean( ok ), detail: detail || '' } );
}

/**
 * Return the declarations inside the first rule block whose selector matches
 * the given regular expression.
 *
 * @param {RegExp} selectorPattern Pattern for the selector.
 * @return {string|null} The declarations, or null when no block matches.
 */
function declarations( selectorPattern ) {
	const match = selectorPattern.exec( css );
	return match ? match[ 1 ] : null;
}

/**
 * Read the value of `touch-action` from a block of declarations.
 *
 * @param {string|null} block Declarations.
 * @return {string|null} The value, or null when it is missing.
 */
function touchAction( block ) {
	if ( ! block ) {
		return null;
	}
	const match = /touch-action\s*:\s*([^;]+);/.exec( block );
	return match ? match[ 1 ].trim() : null;
}

const svgBlock = declarations( /\.checkflow-flow__svg\s*\{([^}]*)\}/ );
const nodeBlock = declarations( /\.checkflow-flow__node,\s*\n?\s*\.checkflow-flow__node \*\s*\{([^}]*)\}/ );
const portBlock = declarations( /\.checkflow-flow__port\s*\{([^}]*)\}/ );

check(
	'the drawing keeps pan-x pan-y',
	touchAction( svgBlock ) === 'pan-x pan-y',
	'got=' + ( touchAction( svgBlock ) || 'missing' )
);

check(
	'a card keeps touch-action none',
	touchAction( nodeBlock ) === 'none',
	'got=' + ( touchAction( nodeBlock ) || 'missing' )
);

check(
	'a port keeps touch-action none',
	touchAction( portBlock ) === 'none',
	'got=' + ( touchAction( portBlock ) || 'missing' )
);

let failed = 0;
results.forEach( ( result ) => {
	if ( ! result.ok ) {
		failed++;
	}
	console.log( ( result.ok ? 'PASS ' : 'FAIL ' ) + result.label + ( result.ok ? '' : '  → ' + result.detail ) );
} );
console.log( `\n${ results.length - failed } passed, ${ failed } failed (flow touch)` );
process.exit( failed ? 1 : 0 );