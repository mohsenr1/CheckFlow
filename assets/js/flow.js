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
	var layoutInput = document.getElementById( 'checkflow-flow-layout' );
	if ( ! flow || ! layoutInput ) {
		return;
	}

	var SVG = 'http://www.w3.org/2000/svg';
	var i18n = ( window.CheckflowFlow && CheckflowFlow.i18n ) || {};
	var nodeW = 200;
	var nodeH = 88;
	// A card with both a rule line and a hook line grows by one line, so the
	// hook clears the rounded bottom corner instead of sitting on it.
	var nodeLine = 18;
	var gapX = 72;
	var gapY = 48;
	var padX = 28;
	var padY = 30;

	var layout = readLayout();
	var nodes = [];
	var ghost = null;
	var svgEl = null;
	var drag = null;
	var link = null;
	var lastDrag = 0;
	var choice = null;

	function readLayout() {
		try {
			var parsed = JSON.parse( layoutInput.value || '{}' );
			return parsed && 'object' === typeof parsed && ! Array.isArray( parsed ) ? parsed : {};
		} catch ( error ) {
			return {};
		}
	}

	function writeLayout() {
		layoutInput.value = JSON.stringify( layout );
	}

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

	// Webhook URLs read better without the scheme, and the diagram has room
	// for one line per hook.
	function prettyHook( url ) {
		return String( url || '' ).replace( /^https?:\/\//i, '' ).replace( /\/$/, '' );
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

			// Hooks that leave this step, whether or not they also redirect.
			var hooks = branches.filter( function ( branch ) {
				return branch.hook;
			} );
			var flag  = showRows.length > 0 || skipRows.length > 0;

			// The last line of text decides the card height: title and meta
			// always, the rule when there is one, then one line per hook.
			var lastLine = 46;
			if ( flag ) {
				lastLine = 62;
			}
			if ( hooks.length ) {
				lastLine = ( flag ? 80 : 62 ) + ( hooks.length - 1 ) * nodeLine;
			}

			return {
				card: card,
				id: String( card.getAttribute( 'data-index' ) || index ),
				index: index,
				key: key || 'step' + ( index + 1 ),
				title: title || key || 'Step ' + ( index + 1 ),
				type: value( card, '[type]' ) || 'custom',
				next: value( card, '[next_step]' ).trim(),
				branches: branches,
				hooks: hooks,
				conditions: showRows.length,
				conditionText: rowSummary( showRows[ 0 ] ),
				skips: skipRows.length,
				skipText: rowSummary( skipRows[ 0 ] ),
				// The card grows until every hook has a line of its own with
				// the same baseline-to-bottom room as the base card, so a hook
				// never sits on the rounded bottom edge.
				height: Math.max( nodeH, lastLine + 26 ),
				position: null
			};
		} );

		// Rows that hold a card with more hooks than another need the taller
		// pitch, or the next row would start inside a grown card.
		var rowH = nodeH;
		nodes.forEach( function ( node ) {
			rowH = Math.max( rowH, nodeHeight( node ) );
		} );

		nodes.forEach( function ( node, index ) {
			var stored = layout[ node.id ];
			if ( stored && 'number' === typeof stored.x ) {
				node.position = { x: stored.x, y: stored.y };
			} else {
				node.position = autoPosition( index, rowH );
			}
		} );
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

	function autoPosition( index, rowH ) {
		var width = flow.clientWidth || 900;
		var perRow = Math.max( 1, Math.floor( ( width - padX * 2 ) / ( nodeW + gapX ) ) );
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

		if ( Math.abs( dy ) >= Math.max( fh, th ) * 1.15 ) {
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
				y2: to.position.y + th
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
			x: geo.x2 - ( dx / length ) * 6,
			y: geo.y2 - ( dy / length ) * 6
		};
	}

	function edgePath( from, to ) {
		var geo = edgeGeometry( from, to );
		var end = edgeEnd( geo );
		return 'M' + geo.x1 + ',' + geo.y1 + ' C' + geo.c1x + ',' + geo.c1y + ' ' + geo.c2x + ',' + geo.c2y + ' ' + end.x + ',' + end.y;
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
		readModel();
		flow.innerHTML = '';
		svgEl = null;

		if ( ! nodes.length ) {
			var empty = document.createElement( 'p' );
			empty.className = 'checkflow-flow__empty';
			empty.textContent = i18n.empty || 'Add a step to start drawing the journey.';
			flow.appendChild( empty );
			return;
		}

		var maxX = 600;
		var maxY = 300;
		nodes.forEach( function ( node ) {
			maxX = Math.max( maxX, node.position.x + nodeW + padX );
			maxY = Math.max( maxY, node.position.y + nodeHeight( node ) + padY );
		} );
		// Back links loop below their row; leave room for the curve and its arrow.
		maxY += 40;

		svgEl = el( 'svg', {
			class: 'checkflow-flow__svg',
			viewBox: '0 0 ' + maxX + ' ' + maxY,
			preserveAspectRatio: 'xMidYMin meet',
			role: 'presentation'
		} );
		svgEl.style.height = Math.min( 520, Math.max( 220, maxY ) ) + 'px';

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

		nodes.forEach( function ( node, index ) {
			var target = node.next ? byKey( node.next ) : nodes[ index + 1 ];

			// A skip rule removes this step: draw the bypass from the step
			// before it to whatever would follow, so the false path is visible.
			if ( node.skips ) {
				var previous = null;
				nodes.forEach( function ( other ) {
					if ( other.next === node.key ) {
						previous = other;
					}
				} );
				if ( ! previous && index > 0 ) {
					previous = nodes[ index - 1 ];
				}
				if ( previous && target && target !== previous && target !== node ) {
					var skipPath = el( 'path', {
						d: edgePath( previous, target ),
						class: 'checkflow-flow__edge is-skip',
						'marker-end': 'url(#checkflow-flow-arrow-branch)'
					} );
					skipPath.setAttribute( 'data-kind', 'skip' );
					skips.appendChild( skipPath );
					var skipGeo = edgeGeometry( previous, target );
					var skipMid = edgeMidpoint( skipGeo );
					skips.appendChild( label( skipMid.x, skipMid.y - 6, repeat( node.skipText || i18n.skip || 'Skip', 22 ), 'checkflow-flow__edge-label is-skip' ) );
				}
			}

			if ( ! target || target === node ) {
				return;
			}
			var path = el( 'path', {
				d: edgePath( node, target ),
				class: 'checkflow-flow__edge' + ( node.next ? '' : ' is-implicit' ),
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

			node.branches.forEach( function ( branch ) {
				var branchTarget = byKey( branch.redirect );
				if ( ! branchTarget ) {
					return;
				}
				var branchPath = el( 'path', {
					d: edgePath( node, branchTarget ),
					class: 'checkflow-flow__edge is-branch',
					'marker-end': 'url(#checkflow-flow-arrow-branch)'
				} );
				branchPath.setAttribute( 'data-from', node.id );
				branchPath.setAttribute( 'data-branch', String( branch.index ) );
				branchPath.setAttribute( 'data-kind', 'branch' );
				branches.appendChild( branchPath );

				var branchGeo = edgeGeometry( node, branchTarget );
				var branchMid = edgeMidpoint( branchGeo );
				var upright    = Math.abs( branchGeo.x2 - branchGeo.x1 ) < 1;
				var labelX     = branchMid.x + ( upright ? 8 : 0 );
				var labelY     = branchMid.y + ( upright ? 4 : -6 );
				var branchText = label( labelX, labelY, repeat( branch.label || i18n.branch || 'Branch', 20 ), 'checkflow-flow__edge-label' );
				if ( upright ) {
					branchText.style.textAnchor = 'start';
				}
				branches.appendChild( branchText );

				// The hook this branch fires when the shopper leaves the step.
				if ( branch.hook ) {
					var hookText = label( labelX, labelY + 12, repeat( branch.method + ' ' + prettyHook( branch.hook ), 28 ), 'checkflow-flow__edge-hook' );
					if ( upright ) {
						hookText.style.textAnchor = 'start';
					}
					branches.appendChild( hookText );
				}
			} );
		} );

		svgEl.appendChild( implicit );
		svgEl.appendChild( skips );
		svgEl.appendChild( edges );
		svgEl.appendChild( branches );

		var group = el( 'g', { class: 'checkflow-flow__nodes' } );
		nodes.forEach( function ( node ) {
			var g = el( 'g', {
				class: 'checkflow-flow__node checkflow-flow__node--' + node.type + ( node.conditions || node.skips ? ' has-conditions' : '' ) + ( node.skips ? ' has-skips' : '' ),
				transform: 'translate(' + node.position.x + ',' + node.position.y + ')',
				'data-id': node.id,
				tabindex: '0',
				role: 'button',
				'aria-label': node.title + ' — ' + node.type + ', next: ' + ( node.next || 'none' ) +
					( node.conditionText ? '. Show when: ' + node.conditionText : '' ) +
					( node.skipText ? '. Skip when: ' + node.skipText : '' ) +
					( node.hooks.length ? '. Hooks: ' + node.hooks.length : '' )
			} );
			var height = nodeHeight( node );
			g.appendChild( el( 'rect', { width: nodeW, height: height, rx: 10, ry: 10 } ) );
			var title = el( 'title' );
			title.textContent = node.title + ( node.conditionText ? '\nShow when: ' + node.conditionText : '' ) + ( node.skipText ? '\nSkip when: ' + node.skipText : '' ) +
				( node.hooks.length ? '\nHooks: ' + node.hooks.map( function ( hook ) { return hook.method + ' ' + hook.hook; } ).join( ', ' ) : '' );
			g.appendChild( title );
			g.appendChild( label( 16, 26, repeat( node.title, 24 ), 'checkflow-flow__node-title' ) );
			g.appendChild( label( 16, 46, repeat( node.type + ' · ' + node.key, 30 ), 'checkflow-flow__node-meta' ) );
			var hasFlag = node.conditionText || node.skipText;
			if ( hasFlag ) {
				var flagText = node.skipText ? '⤼ ' + node.skipText : '◆ ' + node.conditionText;
				g.appendChild( label( 16, 62, repeat( flagText, 28 ), 'checkflow-flow__node-flag' ) );
			}
			// The hooks this step fires when a shopper leaves it: one line per
			// hook under the rule when there is one. The card grew for those
			// lines, so the last hook clears the rounded bottom corner.
			var hookY = hasFlag ? 80 : 62;
			node.hooks.forEach( function ( hook, index ) {
				var hookLine = hook.method + ' ' + prettyHook( hook.hook );
				g.appendChild( label( 16, hookY + index * nodeLine, repeat( hookLine, 30 ), 'checkflow-flow__node-hook' ) );
			} );
			g.appendChild( el( 'circle', { cx: nodeW, cy: height / 2, r: 7, class: 'checkflow-flow__port' } ) );
			group.appendChild( g );
		} );
		svgEl.appendChild( group );
		flow.appendChild( svgEl );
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

		var rect = flow.getBoundingClientRect();
		box.style.left = Math.max( 8, Math.min( rect.width - 280, point.clientX - rect.left ) ) + 'px';
		box.style.top = Math.max( 8, point.clientY - rect.top + 12 ) + 'px';
		flow.appendChild( box );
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
		layout[ drag.node.id ] = {
			x: Math.round( position.x ),
			y: Math.round( position.y )
		};
		writeLayout();
		drag = null;
		lastDrag = Date.now();
		render();
	} );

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
			layout = {};
			writeLayout();
			render();
		}
		if ( 'add' === action ) {
			var add = document.getElementById( 'checkflow-add-step' );
			if ( add ) {
				add.click();
			}
		}
	} );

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
