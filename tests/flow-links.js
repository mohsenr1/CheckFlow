/**
 * Flow diagram link checks.
 *
 * A link that joins two cards on one row, or two cards in one column, must be
 * a short straight line between them. `edgePath()` used to test that curve
 * against every card, including the two the link joins, so the first and last
 * sample always hit those two cards. Every short link then read as blocked and
 * fell back to the long detour under the row, and the port dot on each card
 * looked like a line to nowhere (§48).
 *
 * This file reads assets/js/flow.js, runs the real link functions with a plain
 * card list, and fails if a short link is not drawn straight. It also checks
 * the other side of the rule: a link with a taller card between its two ends
 * must still run under that card, not through it.
 *
 * The last part draws every link of 15 layouts — rows, columns, tall cards, an
 * unreached card, branches, skips, a back link — and samples each path. It
 * proves three things about every line: it starts on the card it leaves, it
 * ends at the card it points to, and no card sits under it. One hand-written
 * case can pass while another layout draws a line through a card.
 *
 * Run it with `node tests/flow-links.js`, or as part of `bin/run-tests.sh`.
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
const clearance = flowSource.constantValue( 'CLEARANCE' );
const arrowGap = flowSource.constantValue( 'ARROW_GAP' );
const bowRoom = flowSource.constantValue( 'BOW_ROOM' );
const bowSpread = flowSource.constantValue( 'BOW_SPREAD' );
const edgeRoom = flowSource.constantValue( 'EDGE_GAP' );

/* eslint-disable no-new-func */
// Every link function closes over the card list and the sizes, so they are
// handed in. Each function keeps its own name, so the calls inside them work.
const LINK_FUNCTIONS = [
	'nodeHeight',
	'edgeGeometry',
	'edgeEnd',
	'pathFrom',
	'edgePath',
	'drawnCurve',
	'edgeMidpoint',
	'detourGeo',
	'shortUnderRoute',
	'underPath',
	'gapRoute',
	'underRoute',
	'corridor',
	'lineFree',
	'pointClear',
	'curveClear',
	'pointOnEdge',
	'bowRoom',
	'drawnLine',
	'branchRoute',
	'skipPath',
];
const build = new Function(
	'nodes',
	'nodeW',
	'nodeH',
	'gapX',
	'gapY',
	'padX',
	'padY',
	'CLEARANCE',
	'ARROW_GAP',
	'BOW_ROOM',
	'BOW_SPREAD',
	'EDGE_GAP',
	LINK_FUNCTIONS.map( ( name ) => 'var ' + name + ' = (' + flowSource.functionSource( name ) + ');' ).join( '\n' ) +
		// The routing code asks `successor()` and `byKey()` for the step a card
		// points at. Here the card order is the chain, and a card's `next` key
		// can name another one.
		'\nvar byKey = function ( key ) { for ( var i = 0; i < nodes.length; i++ ) { if ( nodes[ i ].key === key ) { return nodes[ i ]; } } return null; };\n' +
		'var successor = function ( node ) { return byKey( node.next ) || nodes[ node.index + 1 ] || null; };\n' +
		'return { edgePath: edgePath, edgeGeometry: edgeGeometry, pathFrom: pathFrom, curveClear: curveClear, pointClear: pointClear, pointOnEdge: pointOnEdge, branchRoute: branchRoute, skipPath: skipPath, nodeHeight: nodeHeight };'
);
/* eslint-enable no-new-func */

/**
 * A drawing with the given cards, as `render()` builds it.
 *
 * @param {Array} cards Cards as `{x, y, height}`.
 * @return {Object} The cards and the link functions bound to them.
 */
function drawing( cards ) {
	const nodes = cards.map( ( card, index ) => ( {
		index: index,
		order: index + 1,
		key: card.key || 'step' + ( index + 1 ),
		next: card.next || '',
		position: { x: card.x, y: card.y },
		height: card.height || nodeH,
	} ) );
	const api = build( nodes, nodeW, nodeH, gapX, gapY, padX, padY, clearance, arrowGap, bowRoom, bowSpread, edgeRoom );
	return { nodes, api };
}

/**
 * The points of a path, in order: `M x,y C x,y x,y x,y` gives four points.
 *
 * @param {string} d Path data.
 * @return {Array} Points as `{x, y}`.
 */
function points( d ) {
	const numbers = ( d.match( /-?[0-9]+(?:\.[0-9]+)?/g ) || [] ).map( Number );
	const found = [];
	for ( let i = 0; i + 1 < numbers.length; i += 2 ) {
		found.push( { x: numbers[ i ], y: numbers[ i + 1 ] } );
	}
	return found;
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

// The reader skips comments, so an apostrophe in one (“the card's edge”) is not
// read as the start of a string, and a brace inside a string is not counted.
const sampleText = 'function sample() {\n\t// the card\'s edge\n\treturn "{ }";\n}';
check(
	'the shared function reader skips a comment and a string',
	flowSource.functionSource( 'sample', sampleText ) === sampleText,
	'got ' + JSON.stringify( flowSource.functionSource( 'sample', sampleText ) )
);

// Two cards on one row, one full gap apart: the link is the short line from
// the right edge of the first card into the left edge of the second.
const row = drawing( [
	{ x: padX, y: padY },
	{ x: padX + nodeW + gapX, y: padY },
] );
const rowFrom = row.nodes[ 0 ];
const rowTo = row.nodes[ 1 ];
const rowRoute = row.api.edgePath( rowFrom, rowTo );
const rowPath = rowRoute.d;
const rowPoints = points( rowPath );
const centreY = padY + nodeH / 2;
check(
	'a short link along one row is a straight line between the two cards',
	rowPoints.length === 4 && rowPoints.every( ( point ) => point.y === centreY ) && ! / L/.test( rowPath ),
	'got ' + rowPath + ' expected one curve at y=' + centreY
);

// The two cards a link joins are left out of its clearance test. This is the
// rule the bug broke: a point just inside the start card's edge reads as
// blocked on its own, and free once the two joined cards are left out.
const rowGeo = row.api.edgeGeometry( rowFrom, rowTo );
const nearStart = row.api.pointOnEdge( rowGeo, 1 / 24 );
const nearFree = row.api.pointClear( nearStart.x, nearStart.y, rowFrom, rowTo );
check(
	'the two cards a link joins are left out of its clearance test',
	! row.api.pointClear( nearStart.x, nearStart.y ) &&
		nearFree &&
		row.api.curveClear( rowGeo, rowFrom, rowTo ),
	'near the start card: alone=' + row.api.pointClear( nearStart.x, nearStart.y ) +
		' with the two cards left out=' + nearFree
);

// One number decides every link test. A point just inside the clearance is
// blocked by a card and a point just outside it is free.
const probe = { x: padX + nodeW + clearance - 1, y: padY + nodeH / 2 };
check(
	'one clearance number of ' + clearance + ' px decides every link test',
	! row.api.pointClear( probe.x, probe.y ) && row.api.pointClear( probe.x + 2, probe.y ),
	'near a card edge: ' + ( clearance - 1 ) + ' px=' + row.api.pointClear( probe.x, probe.y ) +
		' ' + ( clearance + 1 ) + ' px=' + row.api.pointClear( probe.x + 2, probe.y )
);

// Two cards in one column: the link runs straight down into the next card.
const column = drawing( [
	{ x: padX, y: padY },
	{ x: padX, y: padY + nodeH + gapY },
] );
const colPath = column.api.edgePath( column.nodes[ 0 ], column.nodes[ 1 ] ).d;
const colPoints = points( colPath );
const centreX = padX + nodeW / 2;
check(
	'a short link down one column is a straight line between the two cards',
	colPoints.length === 4 && colPoints.every( ( point ) => point.x === centreX ) && ! / L/.test( colPath ),
	'got ' + colPath + ' expected one curve at x=' + centreX
);

// A skip bypass that bows out of a column stops at the canvas edge, as a
// branch does. A phone shows a pane about one card wide, so an arc past that
// edge would be cut off, and a sheet wider than the pane would scroll.
const skipColumn = drawing( [
	{ x: padX, y: padY },
	{ x: padX, y: padY + nodeH + gapY },
	{ x: padX, y: padY + 2 * ( nodeH + gapY ) },
] );
const skipLimit = padX + nodeW + padX;
const skipD = skipColumn.api.skipPath( skipColumn.nodes[ 0 ], skipColumn.nodes[ 2 ], skipLimit ).d;
const skipX = points( skipD ).map( ( point ) => point.x );
check(
	'a skip bypass out of a column stays inside the canvas cap',
	Math.max.apply( null, skipX ) <= skipLimit && Math.min.apply( null, skipX ) >= 0,
	'limit=' + skipLimit + ' widest x=' + Math.max.apply( null, skipX ) + ' d=' + skipD
);

// A taller card between the two ends still blocks the straight line: the link
// must run under that card, never through it.
const blockedHeight = 150;
const blocked = drawing( [
	{ x: padX, y: padY },
	{ x: padX + nodeW + gapX, y: padY, height: blockedHeight },
	{ x: padX + 2 * ( nodeW + gapX ), y: padY },
] );
const blockedPath = blocked.api.edgePath( blocked.nodes[ 0 ], blocked.nodes[ 2 ] ).d;
const blockedPoints = points( blockedPath );
const runY = blockedPoints.length > 2 ? blockedPoints[ 1 ].y : null;
check(
	'a taller card between two cards still makes the link run under it',
	/ L/.test( blockedPath ) && runY !== null && runY > padY + blockedHeight,
	'got ' + blockedPath + ' expected a line below y=' + ( padY + blockedHeight )
);

// A link between two cards with a wide gap is a straight line too: the rule is
// about the two cards the link joins, not about how near they sit.
const wide = drawing( [
	{ x: padX, y: padY },
	{ x: padX + nodeW + gapX * 4, y: padY },
] );
const widePath = wide.api.edgePath( wide.nodes[ 0 ], wide.nodes[ 1 ] ).d;
check(
	'a link across a wide gap is a straight line as well',
	points( widePath ).every( ( point ) => point.y === centreY ) && ! / L/.test( widePath ),
	'got ' + widePath
);

// ---------------------------------------------------------------------------
// Every drawn link on many layouts.
//
// The cases above each look at one thing. A link also has to hold on every
// layout the editor makes: a row, a column, a wrap to the next row, a tall
// card, an unreached card, a branch, a skip and a back link. So this part
// draws all of them and samples each path about every 6 px.
//
// A path may start beside its card, not on it: the route under the cards
// leaves 24 px to the right of the card it comes from. A path may also stop a
// little short of its target: the arrowhead sits 6 px outside the card. Those
// two gaps are allowed; a line that starts anywhere else, ends anywhere else,
// or passes over a card is a failure.
// ---------------------------------------------------------------------------

const START_SLACK = 26;
const END_SLACK = 9;

/**
 * Split path data into line and curve segments.
 *
 * @param {string} d Path data, `M`, `L` and `C` only.
 * @return {Array} Segments as `{type, from, c1, c2, to}`.
 */
function pathSegments( d ) {
	const parts = d.match( /[MLC][^MLC]*/g ) || [];
	const segments = [];
	let cursor = null;
	parts.forEach( ( part ) => {
		const command = part.charAt( 0 );
		const numbers = ( part.slice( 1 ).match( /-?[0-9]+(?:\.[0-9]+)?/g ) || [] ).map( Number );
		if ( 'M' === command ) {
			cursor = { x: numbers[ 0 ], y: numbers[ 1 ] };
			return;
		}
		if ( 'L' === command ) {
			const to = { x: numbers[ 0 ], y: numbers[ 1 ] };
			segments.push( { type: 'L', from: cursor, c1: cursor, c2: to, to: to } );
			cursor = to;
			return;
		}
		const c1 = { x: numbers[ 0 ], y: numbers[ 1 ] };
		const c2 = { x: numbers[ 2 ], y: numbers[ 3 ] };
		const to = { x: numbers[ 4 ], y: numbers[ 5 ] };
		segments.push( { type: 'C', from: cursor, c1: c1, c2: c2, to: to } );
		cursor = to;
	} );
	return segments;
}

/**
 * A point along one segment.
 *
 * @param {Object} segment Segment from `pathSegments()`.
 * @param {number} t       Position, 0 to 1.
 * @return {Object} The point.
 */
function pointAt( segment, t ) {
	if ( 'L' === segment.type ) {
		return {
			x: segment.from.x + ( segment.to.x - segment.from.x ) * t,
			y: segment.from.y + ( segment.to.y - segment.from.y ) * t,
		};
	}
	const mt = 1 - t;
	return {
		x: mt * mt * mt * segment.from.x + 3 * mt * mt * t * segment.c1.x + 3 * mt * t * t * segment.c2.x + t * t * t * segment.to.x,
		y: mt * mt * mt * segment.from.y + 3 * mt * mt * t * segment.c1.y + 3 * mt * t * t * segment.c2.y + t * t * t * segment.to.y,
	};
}

/**
 * The two ends of a path and points along it, about every 6 px.
 *
 * @param {string} d Path data.
 * @return {Object} `{start, end, points}`.
 */
function sample( d ) {
	const segments = pathSegments( d );
	const points = [];
	let start = null;
	let end = null;
	segments.forEach( ( segment ) => {
		if ( ! start ) {
			start = segment.from;
		}
		end = segment.to;
		const length = segment.type === 'L'
			? Math.hypot( segment.to.x - segment.from.x, segment.to.y - segment.from.y )
			: Math.hypot( segment.c1.x - segment.from.x, segment.c1.y - segment.from.y ) +
				Math.hypot( segment.c2.x - segment.c1.x, segment.c2.y - segment.c1.y ) +
				Math.hypot( segment.to.x - segment.c2.x, segment.to.y - segment.c2.y );
		const steps = Math.max( 2, Math.ceil( length / 6 ) );
		for ( let i = 0; i <= steps; i++ ) {
			points.push( pointAt( segment, i / steps ) );
		}
	} );
	return { start: start, end: end, points: points };
}

/**
 * True when a point is inside a card, `inset` px in from its edges.
 *
 * @param {Object} card  Card as `{x, y, height}`.
 * @param {Object} point The point.
 * @param {number} inset How far inside the edges to start counting.
 * @return {boolean} Inside or not.
 */
function insideCard( card, point, inset ) {
	const height = card.height || nodeH;
	return point.x > card.x + inset && point.x < card.x + nodeW - inset &&
		point.y > card.y + inset && point.y < card.y + height - inset;
}

/**
 * How far a point is from a card's edge: the outside distance, or the
 * distance to the nearest edge when the point is inside the card.
 *
 * @param {Object} card  Card as `{x, y, height}`.
 * @param {Object} point The point.
 * @return {number} Distance in px.
 */
function edgeGap( card, point ) {
	const height = card.height || nodeH;
	const dx = Math.max( card.x - point.x, 0, point.x - card.x - nodeW );
	const dy = Math.max( card.y - point.y, 0, point.y - card.y - height );
	if ( dx > 0 || dy > 0 ) {
		return Math.hypot( dx, dy );
	}
	return Math.min( point.x - card.x, card.x + nodeW - point.x, point.y - card.y, card.y + height - point.y );
}

/**
 * Two points closer than a given distance.
 *
 * @param {Object} a First point.
 * @param {Object} b Second point.
 * @param {number} d Distance.
 * @return {boolean} Near or not.
 */
function within( a, b, d ) {
	return Math.hypot( a.x - b.x, a.y - b.y ) <= d;
}

/**
 * A card at a place. The height is the default card unless given.
 *
 * @param {number} x      Left edge.
 * @param {number} y      Top edge.
 * @param {number} height Card height.
 * @return {Object} The card.
 */
function cardAt( x, y, height ) {
	return { x: x, y: y, height: height || nodeH };
}

const pitch = nodeW + gapX;
const rowPitch = nodeH + gapY;
const LAYOUTS = [];

/**
 * Add one layout to the sweep.
 *
 * @param {string} name  What the layout shows.
 * @param {Array}  cards Cards as `{x, y, height}`.
 * @param {Array}  links Links as `[from, to, kind, branchIndex]`.
 */
function addLayout( name, cards, links ) {
	LAYOUTS.push( { name, cards, links } );
}

addLayout(
	'three cards on one row',
	[ cardAt( padX, padY ), cardAt( padX + pitch, padY ), cardAt( padX + 2 * pitch, padY ) ],
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ] ]
);

addLayout(
	'four cards on one row',
	[ 0, 1, 2, 3 ].map( ( i ) => cardAt( padX + i * pitch, padY ) ),
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ], [ 2, 3, 'next' ] ]
);

addLayout(
	'three cards in one column',
	[ 0, 1, 2 ].map( ( i ) => cardAt( padX, padY + i * rowPitch ) ),
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ] ]
);

addLayout(
	'two rows of two cards',
	[ cardAt( padX, padY ), cardAt( padX + pitch, padY ), cardAt( padX, padY + rowPitch ), cardAt( padX + pitch, padY + rowPitch ) ],
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ], [ 2, 3, 'next' ] ]
);

addLayout(
	'a tall card between two cards on one row',
	[ cardAt( padX, padY ), cardAt( padX + pitch, padY, 150 ), cardAt( padX + 2 * pitch, padY ) ],
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ], [ 0, 2, 'next' ] ]
);

addLayout(
	'tall cards in both rows',
	[ cardAt( padX, padY, 120 ), cardAt( padX + pitch, padY, 150 ), cardAt( padX, padY + 150 + gapY, 96 ), cardAt( padX + pitch, padY + 150 + gapY, 170 ) ],
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ], [ 2, 3, 'next' ] ]
);

addLayout(
	'a not-reached card beside the last row',
	[ cardAt( padX, padY ), cardAt( padX + pitch, padY ), cardAt( padX, padY + rowPitch ), cardAt( padX + 2 * pitch, padY + rowPitch ) ],
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ] ]
);

addLayout(
	'two branches from one step',
	[ cardAt( padX, padY ), cardAt( padX + pitch, padY ), cardAt( padX + 2 * pitch, padY ) ],
	[ [ 0, 1, 'next' ], [ 0, 2, 'branch', 0 ], [ 0, 2, 'branch', 1 ] ]
);

addLayout(
	'a branch down a column past a card',
	[ 0, 1, 2 ].map( ( i ) => cardAt( padX, padY + i * rowPitch ) ),
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ], [ 0, 2, 'branch', 0 ] ]
);

addLayout(
	'a link back along one row',
	[ cardAt( padX, padY ), cardAt( padX + pitch, padY ), cardAt( padX + 2 * pitch, padY ) ],
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ], [ 2, 0, 'next' ] ]
);

addLayout(
	'a back link blocked by a tall card',
	[ cardAt( padX, padY ), cardAt( padX + pitch, padY, 150 ), cardAt( padX + 2 * pitch, padY ) ],
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ], [ 2, 0, 'next' ] ]
);

addLayout(
	'a skip over one step',
	[ cardAt( padX, padY ), cardAt( padX + pitch, padY ), cardAt( padX + 2 * pitch, padY ) ],
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ], [ 0, 2, 'skip' ] ]
);

addLayout(
	'a branch down and across two rows',
	[ cardAt( padX, padY ), cardAt( padX + pitch, padY ), cardAt( padX, padY + rowPitch ), cardAt( padX + pitch, padY + rowPitch ) ],
	[ [ 0, 1, 'next' ], [ 2, 3, 'next' ], [ 0, 3, 'branch', 0 ] ]
);

addLayout(
	'one card in each of three rows',
	[ cardAt( padX, padY, 120 ), cardAt( padX, padY + 120 + gapY, 88 ), cardAt( padX + pitch, padY + 120 + 88 + 2 * gapY, 140 ) ],
	[ [ 0, 1, 'next' ], [ 1, 2, 'next' ] ]
);

addLayout(
	'a wide gap between two cards',
	[ cardAt( padX, padY ), cardAt( padX + nodeW + gapX * 4, padY ) ],
	[ [ 0, 1, 'next' ] ]
);

const startOff = [];
const endOff = [];
const crossing = [];
let linkCount = 0;
let pointCount = 0;

LAYOUTS.forEach( ( entry ) => {
	const { nodes, api } = drawing( entry.cards );
	entry.links.forEach( ( link ) => {
		const fromIndex = link[ 0 ];
		const toIndex = link[ 1 ];
		const kind = link[ 2 ];
		const from = nodes[ fromIndex ];
		const to = nodes[ toIndex ];
		const name = entry.name + ': ' + fromIndex + '\u2192' + toIndex + ( 'next' === kind ? '' : ' (' + kind + ')' );
		let d;
		if ( 'branch' === kind ) {
			d = api.branchRoute( from, to, link[ 3 ] || 0 ).d;
		} else if ( 'skip' === kind ) {
			d = api.skipPath( from, to ).d;
		} else {
			d = api.edgePath( from, to ).d;
		}
		linkCount++;

		const path = sample( d );
		pointCount += path.points.length;

		const startGap = edgeGap( entry.cards[ fromIndex ], path.start );
		if ( startGap > START_SLACK ) {
			startOff.push( name + ' starts ' + Math.round( startGap ) + ' px from card ' + fromIndex + ' (' + d + ')' );
		}
		const endGap = edgeGap( entry.cards[ toIndex ], path.end );
		if ( endGap > END_SLACK ) {
			endOff.push( name + ' ends ' + Math.round( endGap ) + ' px from card ' + toIndex + ' (' + d + ')' );
		}

		path.points.forEach( ( point ) => {
			// The line meets its own two cards at its ends by design, and the
			// cards are painted over it, so only the other cards are tested.
			// Points within 14 px of either end are left out as well: a card
			// next to the source can sit that close to where the line starts.
			if ( within( point, path.start, 14 ) || within( point, path.end, 14 ) ) {
				return;
			}
			nodes.forEach( ( node, index ) => {
				if ( node === from || node === to ) {
					return;
				}
				if ( insideCard( entry.cards[ index ], point, 2 ) ) {
					crossing.push( name + ' crosses card ' + index + ' at ' + Math.round( point.x ) + ',' + Math.round( point.y ) + ' (' + d + ')' );
				}
			} );
		} );
	} );
} );

/**
 * The first few failures, for the detail line.
 *
 * @param {Array} list Failures.
 * @return {string} Short text.
 */
function firstFew( list ) {
	return list.slice( 0, 3 ).join( '; ' ) + ( list.length > 3 ? '; …' : '' );
}

check(
	'every drawn link starts on the card it leaves, on all ' + LAYOUTS.length + ' layouts (' + linkCount + ' links)',
	! startOff.length,
	firstFew( startOff )
);
check(
	'every drawn link ends at the card it points to, on all ' + LAYOUTS.length + ' layouts',
	! endOff.length,
	firstFew( endOff )
);
check(
	'no drawn link crosses a card on any of the ' + LAYOUTS.length + ' layouts (' + pointCount + ' points)',
	! crossing.length,
	firstFew( crossing )
);

// A green crossing result means nothing unless the test can see a line drawn
// through a card. One is drawn on purpose and must be reported.
const control = sample(
	'M' + ( padX + nodeW / 2 ) + ',' + ( padY - 30 ) + ' L' + ( padX + nodeW / 2 ) + ',' + ( padY + nodeH + 30 )
);
const controlHit = control.points.some( ( point ) => insideCard( LAYOUTS[ 0 ].cards[ 0 ], point, 2 ) );
check(
	'the crossing test does see a line drawn through a card',
	controlHit,
	'the control line through card 0 was not reported, so the sampling misses a card'
);

// A “Back to …” label needs a point on the line that was drawn. A clear link
// reports its curve, so the label can sit on that curve; a link that falls
// back to a run down and along reports no curve and the middle of the run.
check(
	'a clear link reports the curve it drew, for its label',
	Boolean( rowRoute.geo ) && ! rowRoute.back,
	'row link reported geo=' + Boolean( rowRoute.geo ) + ' back=' + rowRoute.back
);

// A back link is decided by the step order, not by the shape of the line: a
// phone stacks the cards, so the same link is a straight rise up the column.
const upTreat = drawing( [
	cardAt( padX, padY ),
	cardAt( padX, padY + rowPitch ),
	cardAt( padX, padY + 2 * rowPitch ),
] );
const upRoute = upTreat.api.edgePath( upTreat.nodes[ 2 ], upTreat.nodes[ 1 ] );
check(
	'a link up a column is still reported as a back link',
	upRoute.back === true && null !== upRoute.geo,
	'up a column: back=' + upRoute.back + ' geo=' + Boolean( upRoute.geo ) + ' d=' + upRoute.d
);

// Three cards on one row with a tall card between the ends. The back link from
// the right card to the left one bows under the row, and the tall card blocks
// that bow, so the link is drawn as a run down and along.
const backCards = [
	cardAt( padX, padY ),
	cardAt( padX + pitch, padY, 150 ),
	cardAt( padX + 2 * pitch, padY ),
];
const backDrawing = drawing( backCards );
const backRoute = backDrawing.api.edgePath( backDrawing.nodes[ 2 ], backDrawing.nodes[ 0 ] );
const backPoints = sample( backRoute.d ).points;
check(
	'a back link that falls back reports the line it drew, not the refused curve',
	backRoute.back === true && backRoute.geo === null && / L/.test( backRoute.d ) &&
		backPoints.some( ( point ) => Math.hypot( point.x - backRoute.mid.x, point.y - backRoute.mid.y ) < 2 ),
	'back=' + backRoute.back + ' geo=' + Boolean( backRoute.geo ) + ' mid=' +
		Math.round( backRoute.mid.x ) + ',' + Math.round( backRoute.mid.y ) + ' d=' + backRoute.d
);

let failed = 0;
results.forEach( ( result ) => {
	if ( ! result.ok ) {
		failed++;
	}
	console.log( ( result.ok ? 'PASS ' : 'FAIL ' ) + result.label + ( result.ok ? '' : '  → ' + result.detail ) );
} );
console.log( `\n${ results.length - failed } passed, ${ failed } failed (flow links)` );
process.exit( failed ? 1 : 0 );
