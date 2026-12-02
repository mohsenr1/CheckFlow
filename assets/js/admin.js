( function () {
	'use strict';

	var uid = 0;
	var dragging = null;
	var palette = [ '#0b5cff', '#12b76a', '#f79009', '#7a5af8', '#06aed4', '#f04438' ];

	function nextId( prefix ) {
		uid += 1;
		return prefix + uid;
	}

	function steps() {
		return Array.prototype.slice.call( document.querySelectorAll( '#checkflow-steps > .checkflow-step' ) );
	}

	function renumber() {
		steps().forEach( function ( card, index ) {
			var badge = card.querySelector( '.checkflow-step__index' );
			if ( badge ) {
				badge.textContent = String( index + 1 );
			}
		} );
	}

	function refreshVariants( card ) {
		if ( ! card ) {
			return;
		}
		var variants = Array.prototype.slice.call( card.querySelectorAll( '.checkflow-variant' ) ).filter( function ( variant ) {
			return ! variant.closest( '.checkflow-row-template' );
		} );
		var weights = variants.map( function ( variant ) {
			var field = variant.querySelector( '[data-variant-number]' );
			return field ? Math.max( 0, parseFloat( field.value ) || 0 ) : 0;
		} );
		var total = weights.reduce( function ( sum, weight ) {
			return sum + weight;
		}, 0 );

		variants.forEach( function ( variant, index ) {
			var share = variant.querySelector( '[data-share]' );
			if ( share ) {
				share.textContent = total > 0 ? Math.round( ( weights[ index ] / total ) * 100 ) + '%' : '—';
			}
			var dot = variant.querySelector( '.checkflow-variant__dot' );
			if ( dot ) {
				dot.style.background = palette[ index % palette.length ];
			}
		} );

		var count = card.querySelector( '[data-variant-count]' );
		if ( count ) {
			count.textContent = String( variants.length );
		}

		var split = card.querySelector( '[data-variant-split]' );
		if ( split ) {
			split.innerHTML = '';
			split.hidden = variants.length === 0 || total <= 0;
			variants.forEach( function ( variant, index ) {
				var segment = document.createElement( 'span' );
				var name = variant.querySelector( '.checkflow-variant__name' );
				segment.style.flex = String( weights[ index ] );
				segment.style.background = palette[ index % palette.length ];
				segment.title = ( name && name.value ? name.value : 'Variant ' + ( index + 1 ) ) + ' — ' + ( total > 0 ? Math.round( ( weights[ index ] / total ) * 100 ) : 0 ) + '%';
				split.appendChild( segment );
			} );
		}
	}

	function refreshAllVariants() {
		steps().forEach( refreshVariants );
	}

	function addStep() {
		var container = document.getElementById( 'checkflow-steps' );
		var template = document.querySelector( '.checkflow-hidden-template .checkflow-step' );
		if ( ! container || ! template ) {
			return;
		}
		var index = nextId( 's' );
		var html = template.outerHTML.replace( /__i__/g, index );
		container.insertAdjacentHTML( 'beforeend', html );
		var card = container.lastElementChild;
		renumber();
		refreshVariants( card );
		notifyFlow();
		card.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		var keyField = card.querySelector( '[name$="[key]"]' );
		if ( keyField ) {
			keyField.focus();
		}
	}

	function appendRow( card, templateSelector, targetSelector, placeholder, prefix ) {
		var template = card.querySelector( '.checkflow-row-template ' + templateSelector );
		var target = card.querySelector( targetSelector );
		if ( ! template || ! target ) {
			return null;
		}
		var key = nextId( prefix );
		var html = template.outerHTML.split( placeholder ).join( key );
		target.insertAdjacentHTML( 'beforeend', html );
		notifyFlow();
		return target.lastElementChild;
	}

	// Several rule repeaters share one row template markup, so the template is
	// read from the sibling that follows this container.
	function appendRuleRow( card, containerSelector, prefix ) {
		var target = card.querySelector( containerSelector );
		var template = target && target.nextElementSibling;
		if ( ! template || ! template.classList.contains( 'checkflow-row-template' ) ) {
			return null;
		}
		var rowTemplate = template.querySelector( '.checkflow-repeater-row' );
		if ( ! rowTemplate ) {
			return null;
		}
		var key = nextId( prefix );
		var html = rowTemplate.outerHTML.split( '{{r}}' ).join( key ).split( '{{fc}}' ).join( key );
		target.insertAdjacentHTML( 'beforeend', html );
		notifyFlow();
		return target.lastElementChild;
	}

	function notifyFlow() {
		document.dispatchEvent( new CustomEvent( 'checkflow:steps-changed' ) );
	}

	function duplicateVariant( button ) {
		var variant = button.closest( '.checkflow-variant' );
		var card = button.closest( '.checkflow-step' );
		if ( ! variant || ! card ) {
			return;
		}
		var html = variant.outerHTML.replace( /variants\]\[[^\]]+\]/g, 'variants][' + nextId( 'v' ) + ']' );
		variant.insertAdjacentHTML( 'afterend', html );
		var clone = variant.nextElementSibling;
		if ( ! clone ) {
			return;
		}
		var idField = clone.querySelector( '[name$="[id]"]' );
		if ( idField ) {
			idField.value = '';
		}
		var preview = clone.querySelector( '.checkflow-variant__actions a' );
		if ( preview ) {
			preview.remove();
		}
		var name = clone.querySelector( '.checkflow-variant__name' );
		if ( name && name.value ) {
			name.value = name.value + ' copy';
		}
		refreshVariants( card );
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target.closest( 'button, a' );
		if ( ! target ) {
			return;
		}

		if ( target.id === 'checkflow-add-step' ) {
			event.preventDefault();
			addStep();
			return;
		}

		if ( target.classList.contains( 'checkflow-remove-step' ) ) {
			event.preventDefault();
			var step = target.closest( '.checkflow-step' );
			if ( step && window.confirm( 'Remove this step?' ) ) {
				step.remove();
				renumber();
				notifyFlow();
			}
			return;
		}

		if ( target.classList.contains( 'checkflow-move-step' ) ) {
			event.preventDefault();
			var moving = target.closest( '.checkflow-step' );
			if ( ! moving ) {
				return;
			}
			if ( 'up' === target.getAttribute( 'data-direction' ) && moving.previousElementSibling ) {
				moving.parentNode.insertBefore( moving, moving.previousElementSibling );
			} else if ( 'down' === target.getAttribute( 'data-direction' ) && moving.nextElementSibling ) {
				moving.parentNode.insertBefore( moving.nextElementSibling, moving );
			}
			renumber();
			refreshVariants( moving );
			notifyFlow();
			var head = moving.querySelector( '.checkflow-step__head' );
			if ( head ) {
				head.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
			}
			return;
		}

		if ( target.classList.contains( 'checkflow-remove-row' ) ) {
			event.preventDefault();
			var row = target.closest( '.checkflow-repeater-row, .checkflow-variant' );
			if ( row ) {
				var owner = row.closest( '.checkflow-step' );
				row.remove();
				refreshVariants( owner );
				notifyFlow();
			}
			return;
		}

		var card = target.closest( '.checkflow-step' );
		if ( ! card ) {
			return;
		}

		if ( target.classList.contains( 'checkflow-add-variant' ) ) {
			event.preventDefault();
			appendRow( card, '.checkflow-variant', '.checkflow-variants-rows', '{{v}}', 'v' );
			refreshVariants( card );
		}
		if ( target.classList.contains( 'checkflow-duplicate-variant' ) ) {
			event.preventDefault();
			duplicateVariant( target );
		}
		if ( target.classList.contains( 'checkflow-add-bump' ) ) {
			event.preventDefault();
			appendRow( card, '.checkflow-bump-row', '.checkflow-bumps-rows', '{{b}}', 'b' );
		}
		if ( target.classList.contains( 'checkflow-add-offer' ) ) {
			event.preventDefault();
			appendRow( card, '.checkflow-offer-row', '.checkflow-offers-rows', '{{o}}', 'o' );
		}
		if ( target.classList.contains( 'checkflow-add-fieldmap' ) ) {
			event.preventDefault();
			appendRow( card, '.checkflow-fieldmap-row', '.checkflow-fieldmap-rows', '{{f}}', 'f' );
		}
		if ( target.classList.contains( 'checkflow-add-formfield' ) ) {
			event.preventDefault();
			appendRow( card, '.checkflow-formfield-row', '.checkflow-formfields-rows', '{{ff}}', 'ff' );
		}
		if ( target.classList.contains( 'checkflow-add-prefill' ) ) {
			event.preventDefault();
			appendRow( card, '.checkflow-prefill-row', '.checkflow-prefill-rows', '{{p}}', 'p' );
		}
		if ( target.classList.contains( 'checkflow-add-branch' ) ) {
			event.preventDefault();
			appendRow( card, '.checkflow-branch-row', '.checkflow-branch-rows', '{{br}}', 'br' );
		}
		if ( target.classList.contains( 'checkflow-add-fieldcond' ) ) {
			event.preventDefault();
			appendRuleRow( card, '.checkflow-fieldcond-rows', 'fc' );
		}
		if ( target.classList.contains( 'checkflow-add-paymentrule' ) ) {
			event.preventDefault();
			appendRuleRow( card, '.checkflow-paymentrule-rows', 'pr' );
		}
		if ( target.classList.contains( 'checkflow-add-shippingrule' ) ) {
			event.preventDefault();
			appendRuleRow( card, '.checkflow-shippingrule-rows', 'sr' );
		}
		if ( target.classList.contains( 'checkflow-add-stepcond' ) ) {
			event.preventDefault();
			appendRuleRow( card, '.checkflow-stepcond-rows', 'sc' );
		}
		if ( target.classList.contains( 'checkflow-add-couponrule' ) ) {
			event.preventDefault();
			appendRuleRow( card, '.checkflow-couponrule-rows', 'cr' );
		}
	} );

	document.addEventListener( 'input', function ( event ) {
		if ( event.target.matches( '[data-checkflow-step-name]' ) ) {
			var card = event.target.closest( '.checkflow-step' );
			var heading = card && card.querySelector( '.checkflow-step__name' );
			if ( heading ) {
				heading.textContent = event.target.value || 'New step';
			}
			return;
		}

		if ( event.target.matches( '[data-variant-range], [data-variant-number]' ) ) {
			var variant = event.target.closest( '.checkflow-variant' );
			if ( ! variant ) {
				return;
			}
			var range = variant.querySelector( '[data-variant-range]' );
			var number = variant.querySelector( '[data-variant-number]' );
			if ( 'range' === event.target.type && number ) {
				number.value = event.target.value;
			} else if ( 'number' === event.target.type && range ) {
				range.value = event.target.value;
			}
			refreshVariants( event.target.closest( '.checkflow-step' ) );
			return;
		}

		if ( event.target.matches( '.checkflow-variant__name' ) ) {
			refreshVariants( event.target.closest( '.checkflow-step' ) );
		}
	} );

	function clearDropMarkers() {
		document.querySelectorAll( '.checkflow-step.is-drop-before, .checkflow-step.is-drop-after' ).forEach( function ( card ) {
			card.classList.remove( 'is-drop-before', 'is-drop-after' );
		} );
	}

	function endDrag() {
		if ( dragging ) {
			dragging.classList.remove( 'is-dragging' );
		}
		dragging = null;
		clearDropMarkers();
	}

	document.addEventListener( 'dragstart', function ( event ) {
		var handle = event.target.closest && event.target.closest( '.checkflow-drag' );
		if ( ! handle ) {
			return;
		}
		dragging = handle.closest( '.checkflow-step' );
		if ( ! dragging ) {
			return;
		}
		dragging.classList.add( 'is-dragging' );
		event.dataTransfer.effectAllowed = 'move';
		try {
			event.dataTransfer.setData( 'text/plain', 'checkflow-step' );
		} catch ( error ) {}
	} );

	document.addEventListener( 'dragover', function ( event ) {
		if ( ! dragging ) {
			return;
		}
		var card = event.target.closest( '#checkflow-steps > .checkflow-step' );
		if ( ! card ) {
			return;
		}
		event.preventDefault();
		event.dataTransfer.dropEffect = 'move';
		var rect = card.getBoundingClientRect();
		var after = event.clientY - rect.top > rect.height / 2;
		clearDropMarkers();
		if ( card !== dragging ) {
			card.classList.add( after ? 'is-drop-after' : 'is-drop-before' );
		}
	} );

	document.addEventListener( 'drop', function ( event ) {
		if ( ! dragging ) {
			return;
		}
		var card = event.target.closest( '#checkflow-steps > .checkflow-step' );
		if ( ! card ) {
			return;
		}
		event.preventDefault();
		if ( card !== dragging ) {
			if ( card.classList.contains( 'is-drop-after' ) ) {
				card.parentNode.insertBefore( dragging, card.nextElementSibling );
			} else {
				card.parentNode.insertBefore( dragging, card );
			}
			renumber();
			refreshVariants( dragging );
			dragging.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
		}
		endDrag();
	} );

	document.addEventListener( 'dragend', endDrag );

	document.addEventListener( 'DOMContentLoaded', function () {
		renumber();
		refreshAllVariants();
		notifyFlow();
	} );
} )();
