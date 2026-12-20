/* global CheckflowFlow */
/**
 * Flow diagram for the funnel editor.
 *
 * Reads the step cards that already exist in the form, draws them as a graph
 * and writes changes straight back into those inputs, so saving the funnel
 * persists the flow exactly as drawn.
 */
( function () {
	'use strict';

	var flow = document.getElementById( 'checkflow-flow' );
	if ( ! flow ) {
		return;
	}

	var SVG = 'http://www.w3.org/2000/svg';
	var i18n = ( window.CheckflowFlow && CheckflowFlow.i18n ) || {};
	var nodeW = 216;
	var nodeH = 88;
	var gapX = 48;
	var gapY = 48;
	var padX = 28;
	var padY = 30;
	// A link keeps this much space from a card: no line starts on a card it
	// does not belong to, and no card hides part of a line. Every link test
	// below uses this one number.
	var CLEARANCE = 14;
	// The arrowhead stops this far outside the card it points at.
	var ARROW_GAP = 6;
	// A branch number or a label sits this far from a card, so the text stays
	// readable. This is a label rule, not a link rule.
	var LABEL_GAP = 6;
	// The room a bow out of a column needs past the card: the number sits
	// 16 px beside the arc in its own 20 px box, and the label margins add
	// 20 px, so 46 px holds the arc and the number. The sheet ends the same
	// distance past the last card.
	var BOW_ROOM = 46;
	// A bow is a cubic whose two control points sit `out` px past the card;
	// at its widest point it reaches 3/4 of that distance.
	var BOW_SPREAD = 0.75;
	// A line keeps this far from the sheet edge, so the edge does not cut it.
	var EDGE_GAP = 8;
	// The canvas leaves this much after a label: the 8 px noteLabel() adds and
	// the 12 px the box keeps past it. A label never reaches past the sheet.
	var LABEL_EDGE = 20;
	// A branch number is a circle of this radius. Its place is tested with
	// BADGE_PAD px of clear space around the circle, so the number does not
	// sit on a card edge or a port dot.
	var BADGE_R = 8;
	var BADGE_PAD = 4;

	var nodes = [];
	var journey = { list: [], orphans: [], start: null };
	var ghost = null;
	var svgEl = null;
	var drag = null;
	var link = null;
	var lastDrag = 0;
	var choice = null;
	var labelBounds = { x: 0, y: 0 };
	// The right edge of the sheet, so a label can stay inside it.
	var sheetRight = 0;
	// Boxes already taken by a label or a branch number, so two of them never
	// land on each other.
	var labelSpots = [];

	function cards() {
		return Array.prototype.slice.call( document.querySelectorAll( '#checkflow-steps > .checkflow-step' ) );
	}

	function value( scope, suffix ) {
		if ( ! scope ) {
			return '';
		}
		var input = scope.querySelector( '[name$="' + suffix + '"]' );
		return input ? String( input.value || '' ) : '';
	}

	function inputFor( card, suffix ) {
		return card ? card.querySelector( '[name$="' + suffix + '"]' ) : null;
	}

	function repeat( text, max ) {
		text = String( text );
		return text.length > max ? text.slice( 0, max - 1 ) + '…' : text;
	}

	function readModel() {
		nodes = cards().map( function ( card, index ) {
			var key = value( card, '[key]' ).trim();
			var title = value( card, '[title]' ).trim();
			var branches = Array.prototype.slice.call( card.querySelectorAll( '.checkflow-branch-row' ) ).map( function ( row, branchIndex ) {
				return {
					row: row,
					index: branchIndex,
					label: value( row, '[label]' ).trim(),
					redirect: value( row, '[redirect_step]' ).trim(),
					hook: value( row, '[webhook_url]' ).trim(),
					method: ( value( row, '[webhook_method]' ).trim() || 'POST' ).toUpperCase()
				};
			} ).filter( function ( branch ) {
				return branch.redirect || branch.hook || branch.label;
			} );

			var showRows = Array.prototype.slice.call( card.querySelectorAll( '.checkflow-stepcond-rows .checkflow-rule-row' ) );
			var skipRows = Array.prototype.slice.call( card.querySelectorAll( '.checkflow-skipcond-rows .checkflow-rule-row' ) );

			return {
				card: card,
				id: String( card.getAttribute( 'data-index' ) || index ),
				index: index,
				key: key || 'step' + ( index + 1 ),
				title: title || key || 'Step ' + ( index + 1 ),
				type: value( card, '[type]' ) || 'custom',
				next: value( card, '[next_step]' ).trim(),
				branches: branches,
				hooks: branches.filter( function ( branch ) { return branch.hook; } ),
				conditions: showRows.length,
				conditionText: rowSummary( showRows[ 0 ] ),
				rules: showRows.length + skipRows.length,
				skips: skipRows.length,
				skipText: rowSummary( skipRows[ 0 ] ),
				order: 0,
				orphan: false,
				position: null,
				height: nodeH
			};
		} );

		// The diagram follows the journey, not the step list: start at the entry
		// step and walk the same chain the runtime walks. Steps the walk never
		// reaches are drawn apart and named, because they never reach a shopper.
		var entryKey = '';
		var entryInput = document.querySelector( '[name="settings[entry_step]"]' );
		if ( entryInput ) {
			entryKey = String( entryInput.value || '' ).trim();
		}
		var start = ( entryKey && byKey( entryKey ) ) || nodes[ 0 ] || null;
		var walked = [];
		var seen = {};
		var current = start;
		while ( current && ! seen[ current.id ] ) {
			seen[ current.id ] = true;
			walked.push( current );
			current = successor( current );
		}
		var orphans = nodes.filter( function ( node ) {
			return ! seen[ node.id ];
		} );

		walked.forEach( function ( node, index ) {
			node.order = index + 1;
			node.slot = index;
		} );
		// Orphans go after the last step, with one empty slot between.
		orphans.forEach( function ( node, index ) {
			node.orphan = true;
			node.slot = walked.length + 1 + index;
		} );
		journey = { list: walked, orphans: orphans, start: start };

		// A branch is drawn as a numbered link, and the card names each number
		// and where it goes. The number is the same on both, so the reader can
		// follow a branch without a label squeezed onto the curve.
		var branchNumber = 0;
		nodes.forEach( function ( node ) {
			node.branches.forEach( function ( branch ) {
				branch.number = ++branchNumber;
			} );
		} );

		// Cards wrap their title, route, rule and branch text when the sentence
		// is longer than the card, so the words stay readable instead of ending
		// in an ellipsis or running over the next card. The card grows by one
		// line for each extra line.
		nodes.forEach( function ( node ) {
			// The card is 216 wide, so 26 title characters, 32 route characters
			// and 34 rule characters sit inside it at the sizes the CSS sets. A
			// rule wraps over as many lines as it needs rather than ending in an
			// ellipsis, and every rule gets its own line group.
			node.titleLines = wrapText( ( node.order ? node.order + ' · ' : '' ) + node.title, 26, 4 );
			node.routeLines = wrapText( routeText( node ), 32, 3 );
			node.ruleLines = [];
			var shown = 0;
			if ( node.conditionText ) {
				node.ruleLines = node.ruleLines.concat( wrapText( '\u25c6 ' + node.conditionText, 34, 14 ) );
				shown++;
			}
			if ( node.skipText ) {
				node.ruleLines = node.ruleLines.concat( wrapText( '\u293c ' + node.skipText, 34, 14 ) );
				shown++;
			}
			// A rule whose words could not be read still counts, so the card
			// says how many rules it holds rather than hiding them.
			if ( node.rules > shown ) {
				node.ruleLines.push( '+' + ( node.rules - shown ) );
			}
			node.branchLines = [];
			node.branches.forEach( function ( branch ) {
				node.branchLines = node.branchLines.concat( wrapText( branchText( branch ), 34, 6 ) );
			} );
			node.height = 24 + ( node.titleLines.length + node.routeLines.length + node.ruleLines.length + node.branchLines.length ) * 20 + 10;
		} );

		// Rows that hold a taller card need the taller pitch, or the next row
		// would start inside a grown card.
		var rowH = nodeH;
		nodes.forEach( function ( node ) {
			rowH = Math.max( rowH, nodeHeight( node ) );
		} );

		// The diagram has one layout: the journey order. A card position stored
		// by an older version is never used, so every funnel opens the same way
		// and no card stays spread far from the step it belongs to.
		placeCards( nodes, rowH );

		// A walk that stops needs a visible stop: the card's route line alone
		// reads like missing information. The last reached step, and a step set
		// to end here, get an “End” mark beside or below the card.
		nodes.forEach( function ( node ) {
			node.endMark = null;
			if ( node.orphan ) {
				return;
			}
			var stops = node.next === i18n.endRoute || ( ! node.next && ! nodes[ node.index + 1 ] );
			if ( ! stops ) {
				return;
			}
			var markW = 76;
			var markH = 30;
			var right = {
				x: node.position.x + nodeW + 30,
				y: node.position.y + ( nodeHeight( node ) - markH ) / 2,
				w: markW,
				h: markH,
				side: 'right'
			};
			var below = {
				x: node.position.x + ( nodeW - markW ) / 2,
				y: node.position.y + nodeHeight( node ) + 26,
				w: markW,
				h: markH,
				side: 'below'
			};
			// Under the card reads the same at every width, and it never widens
			// the drawing, which would shrink the text on a phone. Beside the
			// card is the fallback when something already sits underneath.
			node.endMark = markFree( below ) ? below : ( markFree( right ) ? right : below );
		} );
	}

	// The end mark must not sit on a card, wherever the author dragged them.
	function markFree( mark ) {
		return ! nodes.some( function ( node ) {
			var top = node.position.y;
			var bottom = top + nodeHeight( node );
			return mark.x < node.position.x + nodeW + 8 &&
				mark.x + mark.w > node.position.x - 8 &&
				mark.y < bottom + 8 &&
				mark.y + mark.h > top - 8;
		} );
	}

	// Split a line into chunks that fit a card. A word longer than the card
	// (an email address, a URL) is broken at the edge instead of running over
	// the next card, and text past the line limit ends with an ellipsis.
	function wrapText( text, max, room ) {
		var words = String( text ).split( /\s+/ ).filter( Boolean );
		var pieces = [];
		words.forEach( function ( word ) {
			while ( word.length > max ) {
				pieces.push( word.slice( 0, max ) );
				word = word.slice( max );
			}
			if ( word ) {
				pieces.push( word );
			}
		} );
		var lines = [];
		var line = '';
		pieces.forEach( function ( word ) {
			var next = line ? line + ' ' + word : word;
			if ( next.length > max && line ) {
				lines.push( line );
				line = word;
				return;
			}
			line = next;
		} );
		if ( line ) {
			lines.push( line );
		}
		if ( lines.length > room ) {
			var rest = lines.slice( room - 1 ).join( ' ' );
			lines = lines.slice( 0, room - 1 );
			lines.push( repeat( rest, max ) );
		}
		return lines;
	}

	// The card names a branch by the number drawn on its link: “Branch 1 →
	// Thank you”. A missing target still gets a number, so the two stay paired.
	function branchText( branch ) {
		var target = byKey( branch.redirect );
		var template = i18n.branchTo || 'Branch %1$d → %2$s';
		return template.replace( '%1$d', String( branch.number || 0 ) ).replace( '%2$s', target ? target.title : ( branch.redirect || '?' ) );
	}

	function fill( pattern, value ) {
		return String( pattern ).replace( '%s', value ).replace( '%d', value );
	}

	// Fill numbered placeholders (%1$s, %2$s) for a sentence.
	function say( pattern, values ) {
		var text = String( pattern );
		values.forEach( function ( value, index ) {
			text = text.replace( '%' + ( index + 1 ) + '$s', value );
		} );
		return text;
	}

	// A step as a screen reader hears it: the number and title its card is
	// announced with.
	function spokenStep( node ) {
		return String( i18n.srStep || 'Step %1$s “%2$s”' )
			.replace( '%1$s', String( node.order || node.slot + 1 ) )
			.replace( '%2$s', node.title );
	}

	// Where a step sends the shopper, in plain words.
	function routeText( node ) {
		if ( node.orphan ) {
			return i18n.notReachedShort || 'Not reached from start';
		}
		if ( node.next ) {
			// The step ends the journey by choice, not because it is last.
			if ( i18n.endRoute && node.next === i18n.endRoute ) {
				return i18n.end || 'End of the journey';
			}
			var named = byKey( node.next );
			if ( named ) {
				return fill( i18n.nextSet || 'Next: %s', named.title );
			}
			return fill( i18n.missingNext || 'Next: missing step “%s”', node.next );
		}
		var after = successor( node );
		if ( after ) {
			return fill( i18n.nextList || 'Next in list: %s', after.title );
		}
		return i18n.end || 'End of the journey';
	}

	// The condition row writes a plain-English summary; read it so the
	// diagram shows the rule, not just a count.
	function rowSummary( row ) {
		if ( ! row ) {
			return '';
		}
		var stored = row.getAttribute( 'data-condition-summary-text' );
		if ( stored ) {
			return stored;
		}
		var source = row.querySelector( '[data-condition-source]' );
		var operator = row.querySelector( '[data-condition-operator]' );
		var input = row.querySelector( '[data-condition-value]' );
		if ( ! source || ! source.value ) {
			return '';
		}
		var label = source.options[ source.selectedIndex ] ? source.options[ source.selectedIndex ].textContent : source.value;
		var op = operator && operator.options[ operator.selectedIndex ] ? operator.options[ operator.selectedIndex ].textContent : '';
		var val = input ? input.value : '';
		return 'If ' + label + ' ' + op + ( val ? ' ' + val : '' );
	}

	// Place every card in its journey slot: left to right along a row, then the
	// next row down.
	function placeCards( all, rowH ) {
		all.forEach( function ( node ) {
			node.position = autoPosition( node.slot, rowH );
		} );
	}

	function autoPosition( index, rowH ) {
		var width = flow.clientWidth;
		// `padX` is the left and right gutter inside the canvas, not a box
		// around it, so only one gutter comes off the width. Subtracting two
		// dropped a column that still fitted and pushed the last card down.
		var perRow = Math.max( 1, Math.floor( ( width - padX ) / ( nodeW + gapX ) ) );
		// A desktop pane keeps four cards on one row: the journey reads left to
		// right, and a fourth card dropped to a second row split the walk. On a
		// narrower pane the drawing scales to the pane, as it already did.
		if ( width >= 860 ) {
			perRow = Math.max( perRow, Math.min( 4, nodes.length ) );
		}
		return {
			x: padX + ( index % perRow ) * ( nodeW + gapX ),
			y: padY + Math.floor( index / perRow ) * ( ( rowH || nodeH ) + gapY )
		};
	}

	function byKey( key ) {
		for ( var i = 0; i < nodes.length; i++ ) {
			if ( nodes[ i ].key === key ) {
				return nodes[ i ];
			}
		}
		return null;
	}

	function el( name, attrs ) {
		var element = document.createElementNS( SVG, name );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			element.setAttribute( key, attrs[ key ] );
		} );
		return element;
	}

	function label( x, y, text, className ) {
		var node = el( 'text', { x: x, y: y, class: className || '' } );
		node.textContent = text;
		return node;
	}

	// Card height of a node: the base card, plus a line when a rule and a
	// hook both need one (a hook alone fits under the meta line).
	function nodeHeight( node ) {
		return node.height || nodeH;
	}

	// Pick the side of each node the link should leave from and arrive at:
	// rows that sit above or below each other connect top-to-bottom, everything
	// else connects left-to-right. This keeps links out of the nodes and stops
	// them looping off the canvas.
	function edgeGeometry( from, to ) {
		var fh  = nodeHeight( from );
		var th  = nodeHeight( to );
		var fcx = from.position.x + nodeW / 2;
		var fcy = from.position.y + fh / 2;
		var tcx = to.position.x + nodeW / 2;
		var tcy = to.position.y + th / 2;
		var dx  = tcx - fcx;
		var dy  = tcy - fcy;
		var bend;

		// Cards in one column connect top-to-bottom even when the target card
		// is short: measuring only the distance let a short card send the link
		// out of the right port and back into the left side of the target.
		if ( Math.abs( from.position.x - to.position.x ) < nodeW * 0.9 && Math.abs( dy ) >= ( fh + th ) / 2 ) {
			var down = dy > 0;
			var y1 = down ? from.position.y + fh : from.position.y;
			var y2 = down ? to.position.y : to.position.y + th;
			bend = Math.max( 24, Math.abs( y2 - y1 ) / 2 );
			return {
				x1: fcx,
				y1: y1,
				c1x: fcx,
				c1y: down ? y1 + bend : y1 - bend,
				c2x: tcx,
				c2y: down ? y2 - bend : y2 + bend,
				x2: tcx,
				y2: y2
			};
		}

		// A link to the next card of a lower row points left, because a row
		// starts at the left edge. It is a forward link, not a back link: it
		// runs straight down into the top of its target.
		if ( dx < 0 && Math.abs( dy ) >= ( fh + th ) / 2 ) {
			var lower = dy > 0;
			var ya = lower ? from.position.y + fh : from.position.y;
			var yb = lower ? to.position.y : to.position.y + th;
			var downBend = Math.max( 24, Math.abs( yb - ya ) / 2 );
			return {
				x1: fcx,
				y1: ya,
				c1x: fcx,
				c1y: lower ? ya + downBend : ya - downBend,
				c2x: tcx,
				c2y: lower ? yb - downBend : yb + downBend,
				x2: tcx,
				y2: yb
			};
		}

		// A link that points back along the same row would cut through every
		// card in between, so it loops underneath the row instead. It leaves
		// from the port dot on the right edge, not the bottom edge, so the
		// dot the shopper drags from visibly connects to the loop.
		if ( dx < 0 ) {
			var dip = Math.max( 34, nodeH / 2 );
			var floor = Math.max( from.position.y + fh, to.position.y + th ) + dip;
			return {
				x1: from.position.x + nodeW,
				y1: from.position.y + fh / 2,
				c1x: from.position.x + nodeW + dip,
				c1y: floor,
				c2x: tcx,
				c2y: floor,
				x2: tcx,
				y2: to.position.y + th,
				back: true
			};
		}

		var x1 = from.position.x + nodeW;
		var x2 = to.position.x;
		bend = Math.max( 24, Math.abs( x2 - x1 ) / 2 );
		return {
			x1: x1,
			y1: fcy,
			c1x: x1 + bend,
			c1y: fcy,
			c2x: x2 - bend,
			c2y: tcy,
			x2: x2,
			y2: tcy
		};
	}

	// Stop short of the target so the arrowhead sits outside the card instead
	// of being clipped by it.
	function edgeEnd( geo ) {
		var dx = geo.x2 - geo.c2x;
		var dy = geo.y2 - geo.c2y;
		var length = Math.sqrt( dx * dx + dy * dy );
		if ( length < 0.5 ) {
			return { x: geo.x2, y: geo.y2 };
		}
		return {
			x: geo.x2 - ( dx / length ) * ARROW_GAP,
			y: geo.y2 - ( dy / length ) * ARROW_GAP
		};
	}

	function pathFrom( geo ) {
		var end = edgeEnd( geo );
		return 'M' + geo.x1 + ',' + geo.y1 + ' C' + geo.c1x + ',' + geo.c1y + ' ' + geo.c2x + ',' + geo.c2y + ' ' + end.x + ',' + end.y;
	}

	// The plain curve is the link unless another card sits on it. The two cards
	// it joins never block it: the line starts and ends on their edges by
	// design. A blocked link stays as short as it can, in this order: a dip
	// under the two cards of one row, a line under the cards between them, the
	// free band between two rows, and only then the way under the whole drawing.
	//
	// The caller needs more than the path text: the `is-back` class and the
	// “Back to …” label belong to the line that was drawn. A fallback can take a
	// shape the plain curve never had, so the plain curve is not a place to put
	// a label. `geo` is the curve that was drawn, or null for a line that runs
	// down and along; `mid` is a point on the drawn line either way; and `back`
	// says the target sits behind the source.
	function edgePath( from, to ) {
		var geo = edgeGeometry( from, to );
		// The shape changes with the pane width: one row bows under the cards,
		// while a phone stacks the cards and the same link is a straight rise.
		// The direction does not change, so it comes from the step order. A
		// merchant who hears or reads “Back to …” must get it at every width.
		var back = geo.back || ( from.order && to.order && to.order < from.order );
		if ( curveClear( geo, from, to ) ) {
			return drawnCurve( geo, back );
		}
		var sameRow = ! geo.back && Math.abs( to.position.y - from.position.y ) < 1;
		if ( sameRow ) {
			var dip = detourGeo( from, to, 40, 32 );
			if ( curveClear( dip, from, to ) ) {
				return drawnCurve( dip, back );
			}
			var short = shortUnderRoute( from, to );
			if ( short ) {
				return drawnLine( short, back );
			}
		}
		var gap = gapRoute( from, to );
		if ( gap ) {
			return drawnLine( gap, back );
		}
		return drawnLine( underRoute( from, to, 0 ), back );
	}

	// Every link returns this shape: its path, the curve it drew (null for a
	// line that runs down and along), a point on that line for a label, and
	// whether it goes back. `edgePath()`, `skipPath()` and `branchRoute()` all
	// use these two builders, so a caller never has to ask which shape it got.
	function drawnCurve( geo, back ) {
		return {
			d: pathFrom( geo ),
			geo: geo,
			mid: edgeMidpoint( geo ),
			back: Boolean( back )
		};
	}

	function drawnLine( route, back ) {
		return {
			d: route.d,
			geo: null,
			mid: route.mid,
			back: Boolean( back )
		};
	}

	// A link that must stay clear of the cards between its ends bows around
	// them: out of the right side when the cards sit in a column, under them
	// when they sit side by side.
	function detourGeo( from, to, out, drop ) {
		var fh = nodeHeight( from );
		var th = nodeHeight( to );
		if ( Math.abs( to.position.x - from.position.x ) < 1 ) {
			var y1 = from.position.y + fh / 2;
			var y2 = to.position.y + th / 2;
			var px = from.position.x + nodeW;
			var qx = to.position.x + nodeW;
			return {
				x1: px,
				y1: y1,
				c1x: px + out,
				c1y: y1,
				c2x: qx + out,
				c2y: y2,
				x2: qx,
				y2: y2
			};
		}
		var cx1 = from.position.x + nodeW / 2;
		var cx2 = to.position.x + nodeW / 2;
		var floor = Math.max( from.position.y + fh, to.position.y + th ) + drop;
		return {
			x1: cx1,
			y1: from.position.y + fh,
			c1x: cx1,
			c1y: floor,
			c2x: cx2,
			c2y: floor,
			x2: cx2,
			y2: to.position.y + th
		};
	}

	// A skip bypass bows out below the row, and under the tallest card rather
	// than the two it joins, so it does not cross a card in between. A bow out
	// of a column stops at the canvas edge, as a branch does: a bypass wider
	// than the pane made a phone scroll sideways.
	function skipPath( from, to, limit ) {
		var column = Math.abs( from.position.x - to.position.x ) < 1;
		var geo = detourGeo( from, to, column ? Math.min( 56, bowRoom( from, limit ) ) : 56, 44 );
		if ( curveClear( geo, from, to ) ) {
			return drawnCurve( geo );
		}
		var short = shortUnderRoute( from, to );
		if ( short ) {
			return drawnLine( short );
		}
		return drawnLine( underRoute( from, to, 0 ) );
	}

	// The widest bow a card may draw to the right inside the room the sheet
	// leaves past it, less EDGE_GAP so the arc stays off the edge. A branch
	// number does not need room here: noteSpot() keeps it inside the sheet.
	function bowRoom( from, limit ) {
		if ( ! limit ) {
			return Infinity;
		}
		return Math.max( 16, ( limit - ( from.position.x + nodeW ) - EDGE_GAP ) / BOW_SPREAD );
	}

	// A branch that goes where the step already goes would lie on top of the
	// route line, so it bows out. A branch that would run behind a card between
	// its ends travels under the row instead, so its line and its number stay
	// visible.
	function branchRoute( from, to, index, limit ) {
		// A bow out of a column stays inside the room the sheet leaves, so the
		// pane never scrolls sideways. A branch number that would pass the edge
		// is moved left instead (see noteSpot).
		var most = Math.abs( to.position.x - from.position.x ) < 1 ? bowRoom( from, limit ) : Infinity;
		var base = to === successor( from ) ? detourGeo( from, to, Math.min( 40, most ), 32 ) : edgeGeometry( from, to );
		if ( curveClear( base, from, to ) ) {
			return drawnCurve( base );
		}
		var wide = detourGeo( from, to, Math.min( 96, most ), 40 );
		if ( curveClear( wide, from, to ) ) {
			return drawnCurve( wide );
		}
		// A second branch from the same step takes its own line down, so the
		// two links and their numbers sit side by side.
		var short = shortUnderRoute( from, to );
		if ( short ) {
			return drawnLine( short );
		}
		return drawnLine( underRoute( from, to, 24, ( index || 0 ) * 16 ) );
	}

	// A link that must cross a row runs straight down to a floor, along it and up
	// into the target. The descent and the rise use a corridor with no card in
	// it: between two rows a card of the lower row can sit under the source, so
	// the nearest free gap beside the card is used instead. The last short step
	// enters the target on the side the rise is on, so it never crosses it.
	function underPath( from, to, floor, push ) {
		var y1 = from.position.y + nodeHeight( from );
		var y2 = to.position.y + nodeHeight( to ) / 2;
		var down = corridor( from.position.x + nodeW + 24 + ( push || 0 ), y1, floor );
		var up = corridor( to.position.x - 24, y2, floor );
		var endX = up > to.position.x + nodeW ? to.position.x + nodeW + 4 : to.position.x - 4;
		return {
			down: down,
			up: up,
			y1: y1,
			y2: y2,
			d: 'M' + down + ',' + y1 +
				' L' + down + ',' + floor +
				' L' + up + ',' + floor +
				' L' + up + ',' + y2 +
				' L' + endX + ',' + y2,
			mid: { x: ( down + up ) / 2, y: floor }
		};
	}

	// The route under every card, below even a tall card with rules.
	function underRoute( from, to, extra, push ) {
		var floor = 0;
		nodes.forEach( function ( node ) {
			floor = Math.max( floor, node.position.y + nodeHeight( node ) );
		} );
		return underPath( from, to, floor + 44 + ( extra || 0 ), push );
	}

	// A same-row link blocked by a taller card between its ends runs under just
	// those cards, not under the whole drawing. The floor is the tallest card
	// between the two ends, plus a small drop, so the line stays short. Null when
	// a part of that route is not clear, so the caller can go lower.
	function shortUnderRoute( from, to ) {
		var floor = from.position.y + nodeHeight( from );
		nodes.forEach( function ( node ) {
			if ( node.position.x + nodeW < from.position.x || node.position.x > to.position.x + nodeW ) {
				return;
			}
			floor = Math.max( floor, node.position.y + nodeHeight( node ) );
		} );
		floor += 32;
		var route = underPath( from, to, floor, 0 );
		// The last short step into the target touches that card by design, so it
		// is not tested.
		if ( ! lineFree( route.down, route.y1, route.down, floor ) ||
			! lineFree( route.down, floor, route.up, floor ) ||
			! lineFree( route.up, floor, route.up, route.y2 ) ) {
			return null;
		}
		return route;
	}

	// A link that enters a lower row drops into the free band between the two
	// rows, runs along it and comes down on the target. That is much shorter
	// than the route below the whole drawing, which is the only other way when
	// the plain curve is blocked. Null when no line in the band is clear.
	function gapRoute( from, to ) {
		var y1 = from.position.y + nodeHeight( from );
		var y2 = to.position.y;
		if ( y2 - y1 < 24 ) {
			return null;
		}
		// The band starts below every card of the upper row and stops above the
		// lower row, so it never runs over a card.
		var bandTop = y1;
		var bandBottom = y2;
		nodes.forEach( function ( node ) {
			var foot = node.position.y + nodeHeight( node );
			if ( node.position.y < y1 - 1 && foot > bandTop ) {
				bandTop = foot;
			}
			if ( node.position.y > y1 && node.position.y < bandBottom ) {
				bandBottom = node.position.y;
			}
		} );
		if ( bandBottom - bandTop < 18 ) {
			return null;
		}
		var startX = from.position.x + nodeW / 2;
		var endX = to.position.x + nodeW / 2;
		var band = [ bandBottom - 12, ( bandTop + bandBottom ) / 2, bandTop + 12 ];
		// The band keeps clear of the two cards it joins by leaving them out of
		// the test, so the run can start and stop on their edges.
		for ( var i = 0; i < band.length; i++ ) {
			var y = band[ i ];
			if ( ! lineFree( startX, y1, startX, y, from, to ) ||
				! lineFree( startX, y, endX, y, from, to ) ||
				! lineFree( endX, y, endX, y2, from, to ) ) {
				continue;
			}
			return {
				d: 'M' + startX + ',' + y1 +
					' L' + startX + ',' + y +
					' L' + endX + ',' + y +
					' L' + endX + ',' + ( y2 - ARROW_GAP ),
				mid: { x: ( startX + endX ) / 2, y: y }
			};
		}
		return null;
	}

	// The vertical line nearest `preferred` that no card sits on, checked the
	// whole way from `top` to `bottom`.
	function corridor( preferred, top, bottom ) {
		var tries = [ preferred ];
		nodes.forEach( function ( node ) {
			tries.push( node.position.x - 24 );
			tries.push( node.position.x + nodeW + 24 );
		} );
		tries.sort( function ( a, b ) {
			return Math.abs( a - preferred ) - Math.abs( b - preferred );
		} );
		for ( var i = 0; i < tries.length; i++ ) {
			var x = tries[ i ];
			if ( x >= 8 && lineFree( x, top, x, bottom ) ) {
				return x;
			}
		}
		return preferred;
	}

	// True when this point of a link keeps its distance from every card. The
	// two cards a link joins are handed in and left out: the line starts and
	// ends on their edges by design.
	function pointClear( x, y, from, to ) {
		return ! nodes.some( function ( node ) {
			if ( node === from || node === to ) {
				return false;
			}
			return x > node.position.x - CLEARANCE &&
				x < node.position.x + nodeW + CLEARANCE &&
				y > node.position.y - CLEARANCE &&
				y < node.position.y + nodeHeight( node ) + CLEARANCE;
		} );
	}

	// True when the straight line between two points keeps its distance from
	// every card. A horizontal run and a vertical run are the same test.
	function lineFree( x1, y1, x2, y2, from, to ) {
		var steps = Math.max( 1, Math.ceil( Math.sqrt( ( x2 - x1 ) * ( x2 - x1 ) + ( y2 - y1 ) * ( y2 - y1 ) ) / CLEARANCE ) );
		for ( var i = 0; i <= steps; i++ ) {
			var t = i / steps;
			if ( ! pointClear( x1 + ( x2 - x1 ) * t, y1 + ( y2 - y1 ) * t, from, to ) ) {
				return false;
			}
		}
		return true;
	}

	// True when the curve keeps its distance from every card, checked along its
	// length. The two cards it joins are always left out.
	function curveClear( geo, from, to ) {
		// Sampled closely: a wide curve can clip a card between two loose
		// samples, and the card then hides part of the line.
		var samples = 24;
		for ( var i = 1; i < samples; i++ ) {
			var point = pointOnEdge( geo, i / samples );
			if ( ! pointClear( point.x, point.y, from, to ) ) {
				return false;
			}
		}
		return true;
	}

	// A point on the curve where a small label is clear of every card, so a
	// branch number or a “Back to” line never lands on a box. A spot past the
	// right edge is moved in first, and the moved spot is tested like any
	// other.
	function edgeSpot( geo, dx, w, h ) {
		var tries = [ 0.5, 0.42, 0.58, 0.34, 0.66, 0.26, 0.74, 0.18, 0.82 ];
		for ( var i = 0; i < tries.length; i++ ) {
			var spot = pointOnEdge( geo, tries[ i ] );
			spot.x = fitX( spot.x + dx, w );
			if ( spotFree( spot.x, spot.y, w, h ) ) {
				return noteSpot( spot, w, h );
			}
		}
		var mid = edgeMidpoint( geo );
		return freeSpot( { x: mid.x + dx, y: mid.y }, w, h );
	}

	// The rightmost spot a label of width w may take: its margins stay inside
	// the sheet, so a label near the right edge never widens the drawing past
	// the pane.
	function fitX( x, w ) {
		return sheetRight ? Math.min( x, sheetRight - w / 2 - LABEL_EDGE ) : x;
	}

	// True when a label of this size at this place clears every card and every
	// label already placed.
	function spotFree( x, y, w, h ) {
		return labelFree( x, y, w, h ) && ! spotTaken( x, y, w, h );
	}

	// A box already used by a label, or too close to one to read apart.
	function spotTaken( x, y, w, h ) {
		for ( var i = 0; i < labelSpots.length; i++ ) {
			var other = labelSpots[ i ];
			if ( Math.abs( other.x - x ) < ( other.w + w ) / 2 + 4 && Math.abs( other.y - y ) < ( other.h + h ) / 2 + 4 ) {
				return true;
			}
		}
		return false;
	}

	// Record a label's place, and hand the spot back to its caller.
	function noteSpot( spot, w, h ) {
		labelSpots.push( { x: spot.x, y: spot.y, w: w, h: h } );
		noteLabel( spot, w, h );
		return spot;
	}

	// The first spot on or near the line that clears every card and every other
	// label: two branches can share one line, and their numbers then stacked.
	// A spot moved in from the right edge is tested like any other, and the
	// search steps left as well as up and down, so a label that cannot stay on
	// its line still finds a clear place.
	function freeSpot( point, w, h ) {
		var across = [ 0, -26, -52, -78, -104 ];
		var along = [ 0, -26, 26, -52, 52, -78, 78, -104, 104 ];
		var fitted = fitX( point.x, w );
		for ( var i = 0; i < across.length; i++ ) {
			for ( var j = 0; j < along.length; j++ ) {
				var spot = { x: fitted + across[ i ], y: point.y + along[ j ] };
				if ( spotFree( spot.x, spot.y, w, h ) ) {
					return noteSpot( spot, w, h );
				}
			}
		}
		return noteSpot( { x: fitted, y: point.y }, w, h );
	}

	function pointOnEdge( geo, t ) {
		var mt = 1 - t;
		return {
			x: mt * mt * mt * geo.x1 + 3 * mt * mt * t * geo.c1x + 3 * mt * t * t * geo.c2x + t * t * t * geo.x2,
			y: mt * mt * mt * geo.y1 + 3 * mt * mt * t * geo.c1y + 3 * mt * t * t * geo.c2y + t * t * t * geo.y2
		};
	}

	// True when a label of this size at this point clears every card.
	function labelFree( x, y, w, h ) {
		var left = x - w / 2;
		var top = y - h / 2;
		return ! nodes.some( function ( node ) {
			var nTop = node.position.y;
			var nBottom = nTop + nodeHeight( node );
			return left < node.position.x + nodeW + LABEL_GAP &&
				left + w > node.position.x - LABEL_GAP &&
				top < nBottom + LABEL_GAP &&
				top + h > nTop - LABEL_GAP;
		} );
	}

	// Labels can sit past the last card; the drawing grows to hold them.
	function noteLabel( spot, w, h ) {
		labelBounds.x = Math.max( labelBounds.x, spot.x + w / 2 + 8 );
		labelBounds.y = Math.max( labelBounds.y, spot.y + h / 2 + 8 );
	}

	// Midpoint of the curve, so a branch label sits on its own link instead of
	// halfway between the two nodes.
	function edgeMidpoint( geo ) {
		return {
			x: 0.125 * geo.x1 + 0.375 * geo.c1x + 0.375 * geo.c2x + 0.125 * geo.x2,
			y: 0.125 * geo.y1 + 0.375 * geo.c1y + 0.375 * geo.c2y + 0.125 * geo.y2
		};
	}

	function render() {
		closeChoice();
		// A closed flow tab has no width. A guess here would start the drawing
		// wider than the pane, so the drawing waits: the tab asks for a
		// refresh when it opens, and that render measures the real width.
		if ( ! flow.clientWidth ) {
			return;
		}
		readModel();
		flow.innerHTML = '';
		svgEl = null;

		if ( ! nodes.length ) {
			var empty = document.createElement( 'p' );
			empty.className = 'checkflow-flow__empty';
			empty.textContent = i18n.empty || 'Add a step to start drawing the journey.';
			flow.appendChild( empty );
			renderKey();
			return;
		}

		// The drawing is as big as its cards, not a fixed sheet: a wider
		// viewBox than the cards need made a phone scale the whole diagram
		// down, and 13 px text became 6 px. The canvas scrolls instead.
		// The sheet is as wide as its cards plus one room value: the gutter,
		// then the space a bow out of the last card may use. A narrower pane
		// stops the sheet at its edge, so the pane never scrolls, but the sheet
		// keeps the width of one card even on a very narrow phone.
		var cardRight = padX + nodeW;
		var maxY = padY + nodeH + padY;
		nodes.forEach( function ( node ) {
			cardRight = Math.max( cardRight, node.position.x + nodeW );
			maxY = Math.max( maxY, node.position.y + nodeHeight( node ) + padY );
			if ( node.endMark ) {
				cardRight = Math.max( cardRight, node.endMark.x + node.endMark.w );
				maxY = Math.max( maxY, node.endMark.y + node.endMark.h + padY );
			}
		} );
		// Back links and skip lines loop below their row; leave room for the
		// curve and its arrow.
		maxY += 70;
		var maxX = cardRight + padX + BOW_ROOM;
		if ( flow.clientWidth ) {
			maxX = Math.max( cardRight + padX, Math.min( maxX, flow.clientWidth ) );
		}
		sheetRight = maxX;

		labelBounds = { x: 0, y: 0 };
		labelSpots = [];
		svgEl = el( 'svg', {
			class: 'checkflow-flow__svg',
			preserveAspectRatio: 'xMidYMin meet',
			role: 'presentation'
		} );

		var defs = el( 'defs' );
		// Fixed-size arrowheads: the default marker units scale with the stroke,
		// which made the tip grow past the end of the line and tuck under the
		// target card.
		defs.innerHTML = '<marker id="checkflow-flow-arrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="9" markerHeight="9" markerUnits="userSpaceOnUse" orient="auto-start-reverse"><path d="M0,0 L10,5 L0,10 z"></path></marker>' +
			'<marker id="checkflow-flow-arrow-branch" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="9" markerHeight="9" markerUnits="userSpaceOnUse" orient="auto-start-reverse"><path d="M0,0 L10,5 L0,10 z"></path></marker>';
		svgEl.appendChild( defs );

		var edges = el( 'g', { class: 'checkflow-flow__edges' } );
		var branches = el( 'g', { class: 'checkflow-flow__edges checkflow-flow__edges--branch' } );
		var implicit = el( 'g', { class: 'checkflow-flow__edges checkflow-flow__edges--implicit' } );

		var skips = el( 'g', { class: 'checkflow-flow__edges checkflow-flow__edges--skip' } );

		// The same connections in words. The drawing is a picture to a screen
		// reader: its lines, branch numbers and back labels are not read, so the
		// journey is listed after it.
		var connections = [];

		nodes.forEach( function ( node, index ) {
			// An unreached step draws nothing leaving it: that link never runs.
			var target = node.orphan ? null : successor( node );

			// A skip rule removes this step: draw the bypass from the step
			// before it to whatever would follow, so the false path is visible.
			if ( node.skips ) {
				var previous = null;
				journey.list.forEach( function ( other ) {
					if ( other.next === node.key ) {
						previous = other;
					}
				} );
				// Only a step the journey reaches can be the one before this:
				// an unreached step that happens to point here draws a bypass
				// from a place no shopper ever stands.
				if ( ! previous ) {
					var reached = journey.list.indexOf( node );
					if ( reached > 0 ) {
						previous = journey.list[ reached - 1 ];
					}
				}
				if ( previous && target && target !== previous && target !== node ) {
					var skipLine = el( 'path', {
						d: skipPath( previous, target, maxX ).d,
						class: 'checkflow-flow__edge is-skip',
						'marker-end': 'url(#checkflow-flow-arrow-branch)'
					} );
					skipLine.setAttribute( 'data-kind', 'skip' );
					skips.appendChild( skipLine );
					connections.push( say( i18n.srSkip || '%1$s skips to %2$s when its skip rule matches.', [
						spokenStep( previous ),
						spokenStep( target )
					] ) );
				}
			}

			if ( target && target !== node ) {
				var drawn = edgePath( node, target );
				var path = el( 'path', {
					d: drawn.d,
					class: 'checkflow-flow__edge' + ( node.next ? '' : ' is-implicit' ) + ( drawn.back ? ' is-back' : '' ),
					'marker-end': 'url(#checkflow-flow-arrow)'
				} );
				if ( node.next ) {
					path.setAttribute( 'data-from', node.id );
					path.setAttribute( 'data-to', target.id );
					path.setAttribute( 'data-kind', 'next' );
					edges.appendChild( path );
				} else {
					implicit.appendChild( path );
				}

				// A back link and a link to the step after it in the list read the
				// same in the drawing, so the spoken line says which one it is.
				var linkText = drawn.back ? i18n.srBack || '%1$s goes back to %2$s.' :
					( node.next ? i18n.srGoesTo || '%1$s goes to %2$s.' : i18n.srFollows || '%1$s is followed by %2$s.' );
				connections.push( say( linkText, [ spokenStep( node ), spokenStep( target ) ] ) );

				// A line that runs back under the row would otherwise only say
				// “these two are connected”; the label says which way it goes.
				if ( drawn.back ) {
					var backText = fill( i18n.backTo || 'Back to %s', target.title );
					var backWidth = Math.max( 40, backText.length * 6 );
					// The label sits on the drawn line. A line that runs down and
					// along has no curve, so its own middle is used.
					var spot = drawn.geo ? edgeSpot( drawn.geo, 0, backWidth, 16 ) : freeSpot( drawn.mid, backWidth, 16 );
					( node.next ? edges : implicit ).appendChild(
						label( spot.x, spot.y + 14, backText, 'checkflow-flow__edge-label is-back' )
					);
				}
			}

			if ( node.orphan ) {
				return;
			}

			node.branches.forEach( function ( branch ) {
				var branchTarget = byKey( branch.redirect );
				if ( ! branchTarget ) {
					return;
				}
				var branchRun = branchRoute( node, branchTarget, branch.index, maxX );
				var branchGeo = branchRun.geo;
				var branchPath = el( 'path', {
					d: branchRun.d,
					class: 'checkflow-flow__edge is-branch',
					'marker-end': 'url(#checkflow-flow-arrow-branch)'
				} );
				branchPath.setAttribute( 'data-from', node.id );
				branchPath.setAttribute( 'data-branch', String( branch.index ) );
				branchPath.setAttribute( 'data-kind', 'branch' );
				branches.appendChild( branchPath );

				// The link carries its number, not its label: the gap between two
				// cards is too narrow for a sentence, and a cut-off sentence on
				// top of a card read worse than no sentence. The card and the
				// tooltip carry the words.
				// A branch between two cards in one column shares the mouse line
				// with the step's own route, so its number sits beside it.
				var upright = branchGeo ? Math.abs( branchGeo.x2 - branchGeo.x1 ) < 1 : false;
				var badgeSide = ( BADGE_R + BADGE_PAD ) * 2;
				var branchMid = branchGeo ? edgeSpot( branchGeo, upright ? 16 : 0, badgeSide, badgeSide ) : freeSpot( branchRun.mid, badgeSide, badgeSide );
				var badge = el( 'g', {
					class: 'checkflow-flow__branch-mark',
					transform: 'translate(' + branchMid.x + ',' + branchMid.y + ')'
				} );
				badge.appendChild( el( 'circle', { r: BADGE_R } ) );
				badge.appendChild( label( 0, 3.5, String( branch.number || branch.index + 1 ), 'checkflow-flow__branch-num' ) );
				var tip = el( 'title' );
				tip.textContent = ( branch.label || i18n.branch || 'Branch' ) + ' → ' + branchTarget.title +
					( branch.hook ? '\n' + branch.method + ' ' + branch.hook : '' );
				badge.appendChild( tip );
				branches.appendChild( badge );
				connections.push( say( i18n.srBranch || 'Branch %1$s: %2$s goes to %3$s.', [
					String( branch.number || branch.index + 1 ),
					spokenStep( node ),
					spokenStep( branchTarget )
				] ) );
			} );
		} );

		svgEl.appendChild( implicit );
		svgEl.appendChild( skips );
		svgEl.appendChild( edges );
		svgEl.appendChild( branches );

		var group = el( 'g', { class: 'checkflow-flow__nodes' } );
		nodes.forEach( function ( node ) {
			var route = routeText( node );
			var classes = 'checkflow-flow__node checkflow-flow__node--' + node.type +
				( node.conditions || node.skips ? ' has-conditions' : '' ) +
				( node.skips ? ' has-skips' : '' ) +
				( node.orphan ? ' is-orphan' : '' ) +
				( journey.start === node ? ' is-start' : '' );
			var g = el( 'g', {
				class: classes,
				transform: 'translate(' + node.position.x + ',' + node.position.y + ')',
				'data-id': node.id,
				tabindex: '0',
				role: 'button',
				'aria-label': ( node.order ? 'Step ' + node.order + ' of ' + journey.list.length + ': ' : '' ) + node.title + '. ' + route +
					( node.conditionText ? '. Show when: ' + node.conditionText : '' ) +
					( node.skipText ? '. Skip when: ' + node.skipText : '' ) +
					( node.branchLines.length ? '. ' + node.branchLines.join( '. ' ) : '' )
			} );
			var height = nodeHeight( node );
			g.appendChild( el( 'rect', { width: nodeW, height: height, rx: 10, ry: 10 } ) );
			var title = el( 'title' );
			title.textContent = node.title + '\n' + route +
				( node.conditionText ? '\nShow when: ' + node.conditionText : '' ) +
				( node.skipText ? '\nSkip when: ' + node.skipText : '' ) +
				( node.branchLines.length ? '\n' + node.branchLines.join( '\n' ) : '' );
			g.appendChild( title );
			var lineY = 24;
			node.titleLines.forEach( function ( text ) {
				g.appendChild( label( 16, lineY, text, 'checkflow-flow__node-title' ) );
				lineY += 20;
			} );
			node.routeLines.forEach( function ( text ) {
				g.appendChild( label( 16, lineY, text, 'checkflow-flow__node-route' + ( node.orphan ? ' is-orphan' : '' ) ) );
				lineY += 20;
			} );
			node.ruleLines.forEach( function ( text ) {
				g.appendChild( label( 16, lineY, text, 'checkflow-flow__node-flag' ) );
				lineY += 20;
			} );
			node.branchLines.forEach( function ( text ) {
				g.appendChild( label( 16, lineY, text, 'checkflow-flow__node-branch' ) );
				lineY += 20;
			} );
			g.appendChild( el( 'circle', { cx: nodeW, cy: height / 2, r: 7, class: 'checkflow-flow__port' } ) );
			group.appendChild( g );
		} );
		svgEl.appendChild( group );

		// The end mark: a short line from the card, then an “End” box, so the
		// journey visibly finishes at a place, not at the edge of the card.
		nodes.forEach( function ( node ) {
			var mark = node.endMark;
			if ( ! mark ) {
				return;
			}
			var height = nodeHeight( node );
			var start;
			var finish;
			if ( mark.side === 'below' ) {
				start = { x: node.position.x + nodeW / 2, y: node.position.y + height };
				finish = { x: mark.x + mark.w / 2, y: mark.y };
			} else {
				start = { x: node.position.x + nodeW, y: node.position.y + height / 2 };
				finish = { x: mark.x, y: mark.y + mark.h / 2 };
			}
			svgEl.appendChild( el( 'path', {
				d: 'M' + start.x + ',' + start.y + ' L' + finish.x + ',' + finish.y,
				class: 'checkflow-flow__end-link',
				'marker-end': 'url(#checkflow-flow-arrow)'
			} ) );

			var endGroup = el( 'g', {
				class: 'checkflow-flow__end',
				transform: 'translate(' + mark.x + ',' + mark.y + ')'
			} );
			var endTip = el( 'title' );
			endTip.textContent = i18n.endHint || 'The journey ends here.';
			endGroup.appendChild( endTip );
			endGroup.appendChild( el( 'rect', { width: mark.w, height: mark.h, rx: 15, ry: 15 } ) );
			endGroup.appendChild( label( mark.w / 2, 20, i18n.endShort || 'End', 'checkflow-flow__end-text' ) );
			svgEl.appendChild( endGroup );
		} );

		// The start step gets its own mark: the walk begins there, and a step
		// above it in the list can be one the journey never reaches.
		if ( journey.start ) {
			svgEl.appendChild(
				label( journey.start.position.x + 4, Math.max( 12, journey.start.position.y - 8 ), i18n.start || 'Start', 'checkflow-flow__entry-label' )
			);
		}

		// Labels drawn beside a link can reach past the last card, so the box
		// is sized once everything is placed. A label keeps its own 8 px gap
		// plus 12 px of canvas; adding the full card gutter here again made
		// the sheet wider than the pane.
		var boxW = Math.max( maxX, labelBounds.x + 12 );
		var boxH = Math.max( maxY, labelBounds.y + padY );
		svgEl.setAttribute( 'viewBox', '0 0 ' + boxW + ' ' + boxH );
		// The drawing keeps its natural size at every width: shrinking it to a
		// phone pane took 13 px card text down to about 4 px. A pane narrower
		// than the drawing scrolls sideways; a wider pane centres it.
		svgEl.style.maxWidth = 'none';
		svgEl.style.marginInline = 'auto';
		svgEl.style.width = boxW + 'px';
		svgEl.style.height = Math.max( 220, boxH ) + 'px';

		flow.appendChild( svgEl );

		// The connections in words, read out after the cards. `screen-reader-text`
		// is the WordPress admin class that hides text on screen only.
		if ( connections.length ) {
			var spokenBox = document.createElement( 'div' );
			spokenBox.className = 'checkflow-flow__spoken screen-reader-text';
			var spokenTitle = document.createElement( 'p' );
			spokenTitle.textContent = i18n.srTitle || 'How the steps connect';
			spokenBox.appendChild( spokenTitle );
			var spokenList = document.createElement( 'ul' );
			connections.forEach( function ( text ) {
				var item = document.createElement( 'li' );
				item.textContent = text;
				spokenList.appendChild( item );
			} );
			spokenBox.appendChild( spokenList );
			flow.appendChild( spokenBox );
		}

		renderKey();
	}

	// The summary and the warning lines under the canvas. They say what the
	// diagram adds up to and name anything that would surprise a shopper.
	function renderKey() {
		var summary = document.querySelector( '[data-flow-summary]' );
		var notes = document.querySelector( '[data-flow-notes]' );
		if ( ! summary || ! notes ) {
			return;
		}

		var rules = 0;
		var branches = 0;
		var skips = 0;
		nodes.forEach( function ( node ) {
			rules += node.rules || 0;
			branches += node.branches.length;
			skips += node.skips || 0;
		} );
		var parts = [
			fill( i18n.stepsCount || '%d steps', nodes.length ),
			fill( i18n.rulesCount || '%d rules', rules ),
			fill( i18n.branchesCount || '%d branches', branches ),
			fill( i18n.skipsCount || '%d skip rules', skips )
		];
		if ( journey.orphans.length ) {
			parts.push( fill( i18n.orphansCount || '%d not reached', journey.orphans.length ) );
		}
		summary.textContent = parts.join( ' · ' );

		notes.innerHTML = '';
		var messages = [];
		journey.orphans.forEach( function ( node ) {
			messages.push( fill( i18n.orphan || '“%s” is not reached from the start step.', node.title ) );
		} );
		nodes.forEach( function ( node ) {
			// An end-of-journey value is a route, not a step that went missing.
			if ( node.next && node.next !== i18n.endRoute && ! byKey( node.next ) ) {
				messages.push(
					String( i18n.missingLink || '“%1$s” points at a step that no longer exists (“%2$s”).' )
						.replace( '%1$s', node.title )
						.replace( '%2$s', node.next )
				);
			}
		} );
		messages.forEach( function ( text ) {
			var item = document.createElement( 'p' );
			item.className = 'checkflow-flow__note';
			item.textContent = text;
			notes.appendChild( item );
		} );
		notes.hidden = ! messages.length;
	}

	function svgPoint( event ) {
		if ( ! svgEl ) {
			return { x: 0, y: 0 };
		}
		var rect = svgEl.getBoundingClientRect();
		var box = svgEl.viewBox.baseVal;
		if ( ! box || ! box.width || ! box.height ) {
			return { x: 0, y: 0 };
		}
		var scale = Math.min( rect.width / box.width, rect.height / box.height );
		if ( ! scale || ! isFinite( scale ) ) {
			scale = 1;
		}
		// preserveAspectRatio is xMidYMin, so spare room is split left/right and
		// the drawing is pinned to the top; subtracting half the spare height
		// made drags drift once the diagram was taller than it was wide.
		return {
			x: ( event.clientX - rect.left - ( rect.width - box.width * scale ) / 2 ) / scale,
			y: ( event.clientY - rect.top ) / scale
		};
	}

	function nodeAt( event ) {
		var target = document.elementFromPoint( event.clientX, event.clientY );
		return target && target.closest ? target.closest( '.checkflow-flow__node' ) : null;
	}

	function startLink( event, node ) {
		link = {
			from: node,
			x: node.position.x + nodeW,
			y: node.position.y + nodeHeight( node ) / 2
		};
		ghost = el( 'path', { class: 'checkflow-flow__ghost' } );
		svgEl.appendChild( ghost );
	}

	function setNext( fromId, toId ) {
		var from = null;
		var to = null;
		nodes.forEach( function ( node ) {
			if ( node.id === fromId ) {
				from = node;
			}
			if ( node.id === toId ) {
				to = node;
			}
		} );
		if ( ! from || ! to || from === to ) {
			return;
		}
		var input = inputFor( from.card, '[next_step]' );
		if ( input ) {
			input.value = to.key;
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	// The step that follows a node: its saved next step, or the step after it
	// in the list when it has none. This is the path the runtime walks.
	function successor( node ) {
		if ( node.next ) {
			return byKey( node.next );
		}
		return nodes[ node.index + 1 ] || null;
	}

	// Steps the link would jump over. A link to a step that is not downstream
	// on the chain is a plain re-link, so nothing is skipped.
	function chainBetween( from, to ) {
		var between = [];
		var seen = {};
		var current = successor( from );
		while ( current && current !== to && ! seen[ current.id ] && between.length <= nodes.length ) {
			seen[ current.id ] = true;
			between.push( current );
			current = successor( current );
		}
		return current === to ? between : [];
	}

	function closeChoice( focusBack ) {
		var id = choice && choice.focusId;
		if ( choice && choice.parentNode ) {
			choice.parentNode.removeChild( choice );
		}
		choice = null;
		if ( focusBack && id ) {
			var node = flow.querySelector( '.checkflow-flow__node[data-id="' + id + '"]' );
			if ( node && node.focus ) {
				node.focus();
			}
		}
	}

	// A link that would orphan the steps between its ends asks which of the
	// two links the merchant means. The pointer drop and the keyboard link
	// both come here; `point` is where the box opens, `restore` is the node to
	// focus back on when the link is made from the keyboard.
	function offerChoice( point, from, to, between, restore ) {
		closeChoice();
		var skipped = between[ 0 ];
		var box = document.createElement( 'div' );
		box.className = 'checkflow-flow__choice';
		box.setAttribute( 'role', 'dialog' );
		box.setAttribute( 'aria-label', i18n.choiceLabel || 'Link options' );

		var text = document.createElement( 'p' );
		text.textContent = ( i18n.choiceTitle || 'This link would skip “%s”.' ).replace( '%s', skipped.title );
		box.appendChild( text );

		var direct = document.createElement( 'button' );
		direct.type = 'button';
		direct.className = 'button';
		direct.setAttribute( 'data-choice', 'next' );
		direct.textContent = i18n.choiceNext || 'Make it the next step';
		box.appendChild( direct );

		var skip = document.createElement( 'button' );
		skip.type = 'button';
		skip.className = 'button';
		skip.setAttribute( 'data-choice', 'skip' );
		skip.textContent = ( i18n.choiceSkip || 'Skip “%s” when a rule matches' ).replace( '%s', skipped.title );
		box.appendChild( skip );

		box.addEventListener( 'click', function ( click ) {
			var button = click.target.closest ? click.target.closest( '[data-choice]' ) : null;
			if ( ! button ) {
				return;
			}
			click.preventDefault();
			click.stopPropagation();
			var picked = button.getAttribute( 'data-choice' );
			closeChoice();
			if ( 'skip' === picked ) {
				addSkipRule( skipped );
				return;
			}
			setNext( from.id, to.id );
			render();
			if ( restore ) {
				var back = flow.querySelector( '.checkflow-flow__node[data-id="' + restore + '"]' );
				if ( back && back.focus ) {
					back.focus();
				}
				status( i18n.linked || 'Linked. Save the funnel to keep it.' );
			}
		} );

		flow.appendChild( box );
		// Place the box after it is in the page, so its real size is known. It
		// stays inside the visible part of the pane: a box placed past the
		// bottom edge made a phone pane scroll down, and the scroll bar then
		// took width from the drawing and made it scroll sideways too. A box
		// near the right edge shrinks to the room it has instead of passing it.
		var rect = flow.getBoundingClientRect();
		var x = point.clientX - rect.left - flow.clientLeft + flow.scrollLeft;
		var y = point.clientY - rect.top - flow.clientTop + flow.scrollTop;
		var viewTop = flow.scrollTop;
		var viewBottom = viewTop + flow.clientHeight;
		box.style.left = Math.max( 8, Math.min( x, flow.clientWidth - box.offsetWidth - 8 ) ) + 'px';
		var boxH = box.offsetHeight;
		var top = y + 12;
		if ( top + boxH > viewBottom - 8 ) {
			top = y - boxH - 12;
		}
		box.style.top = Math.max( viewTop + 8, Math.min( top, viewBottom - boxH - 8 ) ) + 'px';
		box.focusId = restore || null;
		choice = box;
		if ( direct.focus ) {
			direct.focus();
		}
	}

	// The rule the merchant still has to write: open the skipped step's
	// Conditions, add one skip row and put the cursor on its first choice.
	function addSkipRule( node ) {
		// Open the skipped step itself first: the diagram is its own pane and
		// the editor shows one step card at a time, so the new row has to be on
		// the card the merchant can see.
		var journey = document.querySelector( '.checkflow-tabs__tab[data-journey-nav="journey"]' );
		if ( journey ) {
			journey.click();
		}
		var rail = node.card.getAttribute( 'data-index' );
		var select = null === rail ? null : document.querySelector( '[data-step-select="' + rail + '"]' );
		if ( select ) {
			select.click();
		}
		var section = node.card.querySelector( 'details[data-section="conditions"]' );
		if ( section ) {
			// Conditions can sit inside “More settings”, and a closed details
			// renders nothing to scroll to or focus.
			section.open = true;
			var outer = section.parentElement ? section.parentElement.closest( 'details' ) : null;
			while ( outer ) {
				outer.open = true;
				outer = outer.parentElement ? outer.parentElement.closest( 'details' ) : null;
			}
		}
		var add = node.card.querySelector( '.checkflow-add-skipcond' );
		if ( add ) {
			add.click();
		}
		node.card.classList.add( 'is-highlighted' );
		window.setTimeout( function () {
			node.card.classList.remove( 'is-highlighted' );
		}, 1600 );
		node.card.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		var rows = node.card.querySelectorAll( '.checkflow-skipcond-rows .checkflow-rule-row' );
		var source = rows.length ? rows[ rows.length - 1 ].querySelector( '[data-condition-source]' ) : null;
		if ( source && source.focus ) {
			source.focus( { preventScroll: true } );
		}
		status( i18n.skipAdded || 'Skip rule added. Choose when it applies, then save the funnel.' );
	}

	flow.addEventListener( 'pointerdown', function ( event ) {
		var g = event.target.closest ? event.target.closest( '.checkflow-flow__node' ) : null;
		if ( ! g ) {
			return;
		}
		var node = null;
		nodes.forEach( function ( item ) {
			if ( item.id === g.getAttribute( 'data-id' ) ) {
				node = item;
			}
		} );
		if ( ! node ) {
			return;
		}

		if ( event.target.classList && event.target.classList.contains( 'checkflow-flow__port' ) ) {
			event.preventDefault();
			startLink( event, node );
			return;
		}

		event.preventDefault();
		drag = {
			node: node,
			start: node.position,
			pointer: svgPoint( event ),
			group: g
		};
		g.classList.add( 'is-dragging' );
	} );

	document.addEventListener( 'pointermove', function ( event ) {
		if ( link && ghost ) {
			var point = svgPoint( event );
			ghost.setAttribute( 'd', 'M' + link.x + ',' + link.y + ' L' + point.x + ',' + point.y );
			return;
		}
		if ( ! drag ) {
			return;
		}
		var current = svgPoint( event );
		var x = Math.max( 0, drag.start.x + ( current.x - drag.pointer.x ) );
		var y = Math.max( 0, drag.start.y + ( current.y - drag.pointer.y ) );
		drag.group.setAttribute( 'transform', 'translate(' + x + ',' + y + ')' );
		drag.position = { x: x, y: y };
	} );

	document.addEventListener( 'pointerup', function ( event ) {
		if ( link ) {
			var target = nodeAt( event );
			if ( ghost && ghost.parentNode ) {
				ghost.parentNode.removeChild( ghost );
			}
			ghost = null;
			if ( target ) {
				var to = null;
				nodes.forEach( function ( node ) {
					if ( node.id === target.getAttribute( 'data-id' ) ) {
						to = node;
					}
				} );
				var between = to ? chainBetween( link.from, to ) : [];
				if ( between.length ) {
					offerChoice( event, link.from, to, between );
				} else {
					setNext( link.from.id, to ? to.id : target.getAttribute( 'data-id' ) );
					render();
				}
			}
			link = null;
			return;
		}
		if ( ! drag ) {
			return;
		}
		var position = drag.position || drag.start;
		var dropped = drag.node;
		dropped.position = {
			x: Math.round( position.x ),
			y: Math.round( position.y )
		};
		// The canvas is the journey, so a drop places the card in the step order
		// rather than at a free spot; the drawing lays itself out from the order
		// and the list decides every route that follows the card.
		drag = null;
		lastDrag = Date.now();
		if ( reorderAfterDrop( dropped ) ) {
			return;
		}
		render();
	} );

	// A finger on the canvas pans the pane, and the browser then cancels any
	// gesture in progress. The half-made drag or link is dropped here, so no
	// ghost line stays on the drawing and no card stays stuck under the finger.
	document.addEventListener( 'pointercancel', function () {
		if ( ghost && ghost.parentNode ) {
			ghost.parentNode.removeChild( ghost );
		}
		ghost = null;
		link = null;
		if ( drag ) {
			if ( drag.group ) {
				drag.group.classList.remove( 'is-dragging' );
			}
			drag = null;
			render();
		}
		if ( choice ) {
			closeChoice();
		}
	} );

	// The step order is the reading order of the cards: left to right along a
	// row, then the next row down.
	function reorderAfterDrop( node ) {
		var order = nodes.slice().sort( function ( a, b ) {
			var rowA = Math.round( a.position.y / 60 );
			var rowB = Math.round( b.position.y / 60 );
			if ( rowA !== rowB ) {
				return rowA - rowB;
			}
			return a.position.x - b.position.x;
		} );
		var target = order.indexOf( node );
		if ( target < 0 || target === node.index ) {
			return false;
		}
		document.dispatchEvent( new CustomEvent( 'checkflow:move-step', {
			detail: { from: node.id, to: target }
		} ) );
		return true;
	}

	flow.addEventListener( 'dblclick', function ( event ) {
		var edge = event.target.closest ? event.target.closest( '.checkflow-flow__edge' ) : null;
		if ( ! edge || 'next' !== edge.getAttribute( 'data-kind' ) ) {
			if ( edge && 'branch' === edge.getAttribute( 'data-kind' ) ) {
				var branchNode = null;
				nodes.forEach( function ( node ) {
					if ( node.id === edge.getAttribute( 'data-from' ) ) {
						branchNode = node;
					}
				} );
				var index = parseInt( edge.getAttribute( 'data-branch' ), 10 );
				if ( branchNode && branchNode.branches[ index ] ) {
					branchNode.branches[ index ].row.remove();
					render();
				}
			}
			return;
		}
		event.preventDefault();
		if ( ! window.confirm( i18n.removeLink || 'Remove this link?' ) ) {
			return;
		}
		var id = edge.getAttribute( 'data-from' );
		nodes.forEach( function ( node ) {
			if ( node.id === id ) {
				var input = inputFor( node.card, '[next_step]' );
				if ( input ) {
					input.value = '';
					input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				}
			}
		} );
		render();
	} );

	function status( message ) {
		var region = document.getElementById( 'checkflow-flow-status' );
		if ( ! region ) {
			region = document.createElement( 'p' );
			region.id = 'checkflow-flow-status';
			region.className = 'description checkflow-flow__status';
			region.setAttribute( 'role', 'status' );
			region.setAttribute( 'aria-live', 'polite' );
			flow.parentNode.appendChild( region );
		}
		region.textContent = message;
	}

	// Keyboard path for the same actions the mouse has: links are made by
	// pressing Enter on a step and Enter on the target, and removed with
	// Delete. A target further down the chain opens the same choice the drop
	// does, so the keyboard cannot orphan the steps between either.
	var keyboardFrom = null;
	flow.addEventListener( 'keydown', function ( event ) {
		var g = event.target.closest ? event.target.closest( '.checkflow-flow__node' ) : null;
		if ( ! g ) {
			return;
		}
		var id = g.getAttribute( 'data-id' );

		// Alt + arrow moves the step in the journey list, the same move the
		// mouse makes by dragging the box onto another row.
		if ( event.altKey && ( 'ArrowUp' === event.key || 'ArrowDown' === event.key ) ) {
			event.preventDefault();
			var moving = null;
			nodes.forEach( function ( node ) {
				if ( node.id === id ) {
					moving = node;
				}
			} );
			if ( ! moving ) {
				return;
			}
			var target = moving.index + ( 'ArrowUp' === event.key ? -1 : 1 );
			if ( target < 0 || target >= cards().length ) {
				return;
			}
			document.dispatchEvent( new CustomEvent( 'checkflow:move-step', { detail: { from: id, to: target } } ) );
			window.setTimeout( function () {
				if ( String( moving.card.getAttribute( 'data-index' ) ) !== String( target ) ) {
					status( i18n.blocked || 'That move would break the journey order.' );
					var stayed = flow.querySelector( '.checkflow-flow__node[data-id="' + id + '"]' );
					if ( stayed ) {
						stayed.focus();
					}
					return;
				}
				status( i18n.moved || 'Step moved. Save the funnel to keep it.' );
				var moved = flow.querySelector( '.checkflow-flow__node[data-id="' + target + '"]' );
				if ( moved ) {
					moved.focus();
				}
			}, 60 );
			return;
		}

		if ( 'Escape' === event.key ) {
			if ( keyboardFrom && keyboardFrom.group ) {
				keyboardFrom.group.classList.remove( 'is-linking' );
			}
			keyboardFrom = null;
			status( '' );
			return;
		}

		if ( 'Delete' === event.key || 'Backspace' === event.key ) {
			event.preventDefault();
			nodes.forEach( function ( node ) {
				if ( node.id !== id ) {
					return;
				}
				var input = inputFor( node.card, '[next_step]' );
				if ( input ) {
					input.value = '';
					input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				}
			} );
			status( i18n.linkRemoved || 'Link removed.' );
			render();
			var afterRemove = flow.querySelector( '.checkflow-flow__node[data-id="' + id + '"]' );
			if ( afterRemove ) {
				afterRemove.focus();
			}
			return;
		}

		if ( 'Enter' !== event.key && ' ' !== event.key ) {
			return;
		}
		event.preventDefault();

		if ( ! keyboardFrom ) {
			keyboardFrom = { id: id, group: g };
			g.classList.add( 'is-linking' );
			status( i18n.linkStart || 'Choose the step that follows, then press Enter.' );
			return;
		}

		if ( keyboardFrom.id === id ) {
			keyboardFrom.group.classList.remove( 'is-linking' );
			keyboardFrom = null;
			status( '' );
			return;
		}

		var from = null;
		var to = null;
		nodes.forEach( function ( node ) {
			if ( node.id === keyboardFrom.id ) {
				from = node;
			}
			if ( node.id === id ) {
				to = node;
			}
		} );
		if ( keyboardFrom.group ) {
			keyboardFrom.group.classList.remove( 'is-linking' );
		}
		keyboardFrom = null;
		if ( ! from || ! to ) {
			return;
		}

		var between = chainBetween( from, to );
		if ( between.length ) {
			var rect = g.getBoundingClientRect();
			offerChoice( { clientX: rect.left + 24, clientY: rect.top + 16 }, from, to, between, to.id );
			return;
		}

		setNext( from.id, to.id );
		status( i18n.linked || 'Linked. Save the funnel to keep it.' );
		render();
		var afterLink = flow.querySelector( '.checkflow-flow__node[data-id="' + id + '"]' );
		if ( afterLink ) {
			afterLink.focus();
		}
	} );

	flow.addEventListener( 'click', function ( event ) {
		if ( Date.now() - lastDrag < 350 ) {
			return;
		}
		if ( event.target.closest && event.target.closest( '.checkflow-flow__edge' ) ) {
			return;
		}
		var g = event.target.closest ? event.target.closest( '.checkflow-flow__node' ) : null;
		if ( ! g ) {
			return;
		}
		var id = g.getAttribute( 'data-id' );
		nodes.forEach( function ( node ) {
			if ( node.id !== id ) {
				return;
			}
			node.card.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			node.card.classList.add( 'is-highlighted' );
			window.setTimeout( function () {
				node.card.classList.remove( 'is-highlighted' );
			}, 1600 );
		} );
	} );

	document.addEventListener( 'pointerdown', function ( event ) {
		if ( choice && ! choice.contains( event.target ) ) {
			closeChoice();
		}
	}, true );

	document.addEventListener( 'keydown', function ( event ) {
		if ( choice && 'Escape' === event.key ) {
			event.stopPropagation();
			closeChoice( true );
		}
	}, true );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '[data-flow-action]' ) : null;
		if ( ! button ) {
			return;
		}
		event.preventDefault();
		var action = button.getAttribute( 'data-flow-action' );
		if ( 'layout' === action ) {
			render();
		}
		if ( 'add' === action ) {
			var add = document.getElementById( 'checkflow-add-step' );
			if ( add ) {
				add.click();
			}
		}
	} );

	// The list can clear or rewrite the saved positions when its order changes,
	// so the diagram reads the field again before it draws.
	document.addEventListener( 'checkflow:steps-changed', render );
	document.addEventListener( 'checkflow:flow-refresh', render );
	document.addEventListener( 'input', function ( event ) {
		if ( ! event.target.name || ! event.target.closest ) {
			return;
		}
		if ( /\[(next_step|redirect_step|title|key|type|label)\]$/.test( event.target.name ) ) {
			window.clearTimeout( render.pending );
			render.pending = window.setTimeout( render, 250 );
		}
	} );

	window.addEventListener( 'resize', function () {
		window.clearTimeout( render.pending );
		render.pending = window.setTimeout( render, 200 );
	} );

	document.addEventListener( 'DOMContentLoaded', render );
	if ( 'loading' !== document.readyState ) {
		render();
	}
} )();
