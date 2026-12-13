/**
 * Flow diagram layout checks.
 *
 * Two cards must never overlap, and a saved layout that no longer fits (a card
 * grew taller after a rule was added, so the card below now sits inside it)
 * must be dropped and replaced by the journey layout.
 *
 * The functions live in assets/js/flow.js, which needs a DOM. This file reads
 * its source and runs `autoPosition()`, `layoutClashes()` and `nodeHeight()`
 * with a plain node list, the same way `render()` uses them.
 *
 * Run it with `node tests/flow-layout.js`, or as part of `bin/run-tests.sh`.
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

/**
 * Read a number constant from flow.js, so the check follows the drawing when a
 * size changes instead of holding its own copy.
 *
 * @param {string} name Constant name.
 * @return {number} Its value.
 */
function constantValue( name ) {
	const match = new RegExp( 'var\\s+' + name + '\\s*=\\s*([0-9]+)' ).exec( source );
	if ( ! match ) {
		throw new Error( 'constant ' + name + ' not found in flow.js' );
	}
	return Number( match[ 1 ] );
}

const nodeW = constantValue( 'nodeW' );
const nodeH = constantValue( 'nodeH' );
const gapX = constantValue( 'gapX' );
const gapY = constantValue( 'gapY' );
const padX = constantValue( 'padX' );
const padY = constantValue( 'padY' );

/* eslint-disable no-new-func */
// The extracted functions close over the real names, so they are handed in.
const build = new Function(
	'nodes',
	'flow',
	'nodeW',
	'nodeH',
	'gapX',
	'gapY',
	'padX',
	'padY',
	'nodeHeight',
	'return {' +
		'layoutClashes: (' + functionSource( source, 'layoutClashes' ) + '),' +
		'autoPosition: (' + functionSource( source, 'autoPosition' ) + ')' +
	'};'
);
/* eslint-enable no-new-func */

/**
 * A fresh drawing state: the cards, the canvas and the two functions.
 *
 * @param {number}   width   Canvas width in px.
 * @param {number[]} heights Card heights, in journey order.
 * @return {Object} State.
 */
function drawing( width, heights ) {
	const nodes = heights.map( ( height ) => ( { position: null, height } ) );
	const flow = { clientWidth: width };
	const nodeHeight = ( node ) => node.height || nodeH;
	const api = build( nodes, flow, nodeW, nodeH, gapX, gapY, padX, padY, nodeHeight );
	const rowH = heights.reduce( ( tall, height ) => Math.max( tall, height ), nodeH );
	return { nodes, api, rowH };
}

/**
 * Place every card the way `render()` does: a saved position is used as it is,
 * and when the saved layout no longer fits it is dropped and the journey
 * layout is used.
 *
 * @param {Object} state  Drawing state.
 * @param {Object} layout Saved positions by index.
 * @return {boolean} True when the saved layout was dropped.
 */
function place( state, layout ) {
	state.nodes.forEach( ( node, index ) => {
		const saved = layout && layout[ index ];
		node.position = saved && 'number' === typeof saved.x
			? { x: saved.x, y: saved.y }
			: state.api.autoPosition( index, state.rowH );
	} );
	if ( ! state.api.layoutClashes() ) {
		return false;
	}
	state.nodes.forEach( ( node, index ) => {
		node.position = state.api.autoPosition( index, state.rowH );
	} );
	return true;
}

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

/**
 * Two cards that touch, or sit closer than one gap apart, are reported.
 *
 * @param {Object} state Drawing state.
 * @return {string} '' when every pair is clear.
 */
function describeOverlap( state ) {
	const nodes = state.nodes;
	for ( let i = 0; i < nodes.length; i++ ) {
		for ( let j = i + 1; j < nodes.length; j++ ) {
			const a = nodes[ i ].position;
			const b = nodes[ j ].position;
			const apartX = a.x + nodeW + gapX <= b.x || b.x + nodeW + gapX <= a.x;
			const apartY = a.y + nodes[ i ].height + gapY <= b.y || b.y + nodes[ j ].height + gapY <= a.y;
			if ( ! apartX && ! apartY ) {
				return 'cards ' + i + ' and ' + j + ' at ' + JSON.stringify( [ a, b ] );
			}
		}
	}
	return '';
}

// The journey layout keeps every card clear of every other card, at every
// width and every number of steps, including a card made tall by a rule.
const WIDTHS = [ 390, 600, 720, 860, 1024, 1440 ];
let worst = '';
WIDTHS.forEach( ( width ) => {
	for ( let count = 1; count <= 9; count++ ) {
		const heights = [];
		for ( let i = 0; i < count; i++ ) {
			// Every third card carries a rule or a wrapped title.
			heights.push( 0 === i % 3 ? 114 : nodeH );
		}
		const state = drawing( width, heights );
		const dropped = place( state, null );
		const overlap = describeOverlap( state );
		if ( dropped || overlap || state.api.layoutClashes() ) {
			worst = worst || ( 'width=' + width + ' cards=' + count + ' ' + ( overlap || 'clash reported' ) );
		}
		state.nodes.forEach( ( node ) => {
			if ( node.position.x < 0 || node.position.y < 0 ) {
				worst = worst || ( 'width=' + width + ' cards=' + count + ' negative position' );
			}
		} );
	}
} );
check(
	'auto-placed cards never overlap, at any width and any step count',
	'' === worst,
	worst
);

// A row pitches by its tallest card, so the next row starts below it.
const tallRow = drawing( 1024, [ 74, 134, 74, 74, 74 ] );
place( tallRow, null );
check(
	'a taller card pushes the next row down',
	tallRow.nodes[ 4 ].position.y === padY + 134 + gapY,
	'second row y=' + tallRow.nodes[ 4 ].position.y + ' expected=' + ( padY + 134 + gapY )
);
check(
	'the second row of a tall row is clear',
	'' === describeOverlap( tallRow ),
	describeOverlap( tallRow )
);

// A card that grew after a rule was added: the saved position below it now
// sits inside the taller card. The saved layout must be dropped.
const grown = [
	{ x: padX, y: padY },
	{ x: padX + nodeW + gapX, y: padY },
	{ x: padX, y: padY + nodeH + gapY },
	{ x: padX + nodeW + gapX, y: padY + nodeH + gapY },
	{ x: padX, y: padY + 2 * ( nodeH + gapY ) },
];
const grewState = drawing( 600, [ 140, 74, 74, 74, 74 ] );
grewState.nodes.forEach( ( node, index ) => {
	node.position = { x: grown[ index ].x, y: grown[ index ].y };
} );
const savedClashes = grewState.api.layoutClashes();
check(
	'a saved layout with a card inside a taller card is seen as broken',
	savedClashes,
	'layoutClashes() said the grown layout still fits'
);
const droppedGrown = place( grewState, grown );
check(
	'a saved layout that no longer fits is dropped',
	droppedGrown && ! grewState.api.layoutClashes() && '' === describeOverlap( grewState ),
	'dropped=' + droppedGrown + ' clash=' + grewState.api.layoutClashes() + ' ' + describeOverlap( grewState )
);
check(
	'the dropped layout is replaced by the journey layout',
	grewState.nodes[ 2 ].position.y === padY + 140 + gapY && grewState.nodes[ 2 ].position.x === padX,
	'card 2 at ' + JSON.stringify( grewState.nodes[ 2 ].position )
);

// The same saved layout still fits when no card grew: it must be kept.
const fitsState = drawing( 600, [ nodeH, nodeH, nodeH, nodeH, nodeH ] );
const droppedFits = place( fitsState, grown );
check(
	'a saved layout that still fits is kept as it is',
	! droppedFits &&
		fitsState.nodes[ 2 ].position.y === grown[ 2 ].y &&
		fitsState.nodes[ 0 ].position.x === grown[ 0 ].x,
	'dropped=' + droppedFits + ' card 2 at ' + JSON.stringify( fitsState.nodes[ 2 ].position )
);

// The clearance test needs one gap between two cards, and no less.
const exact = drawing( 1440, [ nodeH, nodeH ] );
exact.nodes[ 0 ].position = { x: padX, y: padY };
exact.nodes[ 1 ].position = { x: padX + nodeW + gapX, y: padY };
check(
	'two cards one gap apart do not clash',
	! exact.api.layoutClashes(),
	'clash reported for cards a full gap apart'
);
exact.nodes[ 1 ].position = { x: padX + nodeW + gapX - 1, y: padY };
check(
	'two cards one pixel nearer than a gap clash',
	exact.api.layoutClashes(),
	'clash missed for cards one pixel too near'
);

// A card stacked on another one is a clash even when the row is wide.
const stacked = drawing( 1440, [ nodeH, nodeH ] );
stacked.nodes[ 0 ].position = { x: padX, y: padY };
stacked.nodes[ 1 ].position = { x: padX, y: padY + nodeH - 1 };
check(
	'a card placed on top of another card clashes',
	stacked.api.layoutClashes(),
	'clash missed for two cards in the same spot'
);

let failed = 0;
results.forEach( ( result ) => {
	if ( ! result.ok ) {
		failed++;
	}
	console.log( ( result.ok ? 'PASS ' : 'FAIL ' ) + result.label + ( result.ok ? '' : '  → ' + result.detail ) );
} );
console.log( `\n${ results.length - failed } passed, ${ failed } failed (flow layout)` );
process.exit( failed ? 1 : 0 );
