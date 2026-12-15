/**
 * Flow diagram layout checks.
 *
 * The diagram has one layout: the journey order. These checks place 1 to 9
 * cards at every width from a phone to a desktop pane and require that two
 * cards never overlap, that no card gets a negative position, and that a
 * taller card pushes the next row down.
 *
 * The functions live in assets/js/flow.js, which needs a DOM. This file reads
 * its source and runs `autoPosition()` and `nodeHeight()` with a plain node
 * list, the same way `render()` uses them.
 *
 * Run it with `node tests/flow-layout.js`, or as part of `bin/run-tests.sh`.
 */

'use strict';

// The reader that finds a function in flow.js is shared with the other flow
// checks, so one rule serves all three.
const flowSource = require( './flow-source' );

const nodeW = flowSource.constantValue( 'nodeW' );
const nodeH = flowSource.constantValue( 'nodeH' );
const gapX = flowSource.constantValue( 'gapX' );
const gapY = flowSource.constantValue( 'gapY' );
const padX = flowSource.constantValue( 'padX' );
const padY = flowSource.constantValue( 'padY' );

/* eslint-disable no-new-func */
// The extracted function closes over the real names, so they are handed in.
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
		'autoPosition: (' + flowSource.functionSource( 'autoPosition' ) + ')' +
	'};'
);
/* eslint-enable no-new-func */

/**
 * A fresh drawing state: the cards, the canvas and the layout function.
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
	nodes.forEach( ( node, slot ) => {
		node.position = api.autoPosition( slot, rowH );
	} );
	return { nodes, api, rowH };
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
 * Name the first pair of cards that touches, or sits closer than one gap
 * apart.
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
		const overlap = describeOverlap( state );
		if ( overlap ) {
			worst = worst || ( 'width=' + width + ' cards=' + count + ' ' + overlap );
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

// At desktop width the journey reads left to right: four cards on one row.
const desktop = drawing( 1440, [ nodeH, nodeH, nodeH, nodeH, nodeH ] );
check(
	'a desktop pane keeps four cards on one row',
	desktop.nodes[ 3 ].position.y === padY &&
		desktop.nodes[ 3 ].position.x === padX + 3 * ( nodeW + gapX ),
	'card 4 at ' + JSON.stringify( desktop.nodes[ 3 ].position )
);

// On a phone the cards stack, so the drawing is read down the pane.
const phone = drawing( 390, [ nodeH, nodeH, nodeH ] );
check(
	'a phone pane places one card per row',
	phone.nodes[ 1 ].position.x === padX && phone.nodes[ 1 ].position.y === padY + nodeH + gapY,
	'card 2 at ' + JSON.stringify( phone.nodes[ 1 ].position )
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
