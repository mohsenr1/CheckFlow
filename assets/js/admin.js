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

	// ---------------------------------------------------------------------
	// Condition rows: pick a field from a list, pick the value from the
	// field's own options, and read the rule back as a sentence.
	// ---------------------------------------------------------------------
	function optionLabel( select ) {
		if ( ! select || select.selectedIndex < 0 ) {
			return '';
		}
		var option = select.options[ select.selectedIndex ];
		var group = option.parentNode && 'OPTGROUP' === option.parentNode.tagName ? option.parentNode.label : '';
		return ( group ? group + ' · ' : '' ) + ( option.textContent || option.value );
	}

	function labelFor( select, value ) {
		if ( ! select ) {
			return value;
		}
		for ( var i = 0; i < select.options.length; i++ ) {
			if ( select.options[ i ].value === value ) {
				return select.options[ i ].textContent;
			}
		}
		return value;
	}

	function refreshValueControl( row ) {
		var source = row.querySelector( '[data-condition-source]' );
		var operator = row.querySelector( '[data-condition-operator]' );
		var wrap = row.querySelector( '[data-condition-value-wrap]' );
		if ( ! source || ! wrap ) {
			return;
		}

		var custom = row.querySelector( '.checkflow-condition__custom' );
		if ( custom ) {
			custom.hidden = source.value !== '__custom';
		}

		var operatorValue = operator ? operator.value : 'is';
		var valueLess = 'exists' === operatorValue || 'empty' === operatorValue;
		wrap.hidden = valueLess;
		if ( valueLess ) {
			updateSummary( row );
			return;
		}

		var option = source.selectedIndex >= 0 ? source.options[ source.selectedIndex ] : null;
		var options = {};
		if ( option && option.getAttribute( 'data-options' ) ) {
			try {
				options = JSON.parse( option.getAttribute( 'data-options' ) );
			} catch ( error ) {
				options = {};
			}
		}

		var multiple = 'in' === operatorValue || 'not_in' === operatorValue;
		var current = wrap.querySelector( '[data-condition-value]' );
		var value = current ? current.value : '';
		var keepText = multiple || ! options || ! Object.keys( options ).length;

		if ( keepText && current && 'INPUT' === current.tagName ) {
			current.placeholder = multiple ? 'Value 1, Value 2' : 'Value';
			updateSummary( row );
			return;
		}

		if ( ! keepText && current && 'SELECT' === current.tagName ) {
			updateSummary( row );
			return;
		}

		var fieldName = current ? current.name : '';
		var control = document.createElement( keepText ? 'input' : 'select' );
		control.name = fieldName;
		control.setAttribute( 'data-condition-value', '' );
		control.className = keepText ? '' : 'checkflow-condition__value-select';
		if ( keepText ) {
			control.type = 'text';
			control.placeholder = multiple ? 'Value 1, Value 2' : 'Value';
			control.value = value;
		} else {
			var blank = document.createElement( 'option' );
			blank.value = '';
			blank.textContent = '— Pick a value —';
			control.appendChild( blank );
			Object.keys( options ).forEach( function ( key ) {
				var item = document.createElement( 'option' );
				item.value = key;
				item.textContent = options[ key ];
				item.selected = String( value ) === String( key );
				control.appendChild( item );
			} );
			// Keep a value that is not in the field's list (an older rule, a pin
			// code, a country the store stopped selling to) instead of losing it.
			if ( value && ! Object.prototype.hasOwnProperty.call( options, value ) ) {
				var current = document.createElement( 'option' );
				current.value = value;
				current.textContent = value;
				current.selected = true;
				control.appendChild( current );
			}
		}
		if ( current && current.parentNode ) {
			current.parentNode.replaceChild( control, current );
		}
		updateSummary( row );
	}

	function updateSummary( row ) {
		var out = row.querySelector( '[data-condition-summary]' );
		if ( ! out ) {
			return;
		}
		var source = row.querySelector( '[data-condition-source]' );
		var operator = row.querySelector( '[data-condition-operator]' );
		var valueControl = row.querySelector( '[data-condition-value]' );
		var custom = row.querySelector( '.checkflow-condition__custom' );
		if ( ! source || ! source.value || ( '__custom' === source.value && custom && ! custom.value ) ) {
			out.textContent = '';
			out.hidden = true;
			row.setAttribute( 'data-condition-summary-text', '' );
			return;
		}
		var sourceLabel = '__custom' === source.value && custom ? custom.value : optionLabel( source );
		var operatorLabel = operator ? operator.options[ operator.selectedIndex ].textContent : '';
		var value = valueControl ? valueControl.value : '';
		if ( valueControl && 'SELECT' === valueControl.tagName && value ) {
			value = labelFor( valueControl, value );
		}
		var text = 'If ' + sourceLabel + ' ' + operatorLabel + ( value ? ' ' + value : '' );
		out.textContent = text;
		out.hidden = false;
		row.setAttribute( 'data-condition-summary-text', text );
	}

	function refreshAllConditions() {
		Array.prototype.slice.call( document.querySelectorAll( '.checkflow-condition-row' ) ).forEach( refreshValueControl );
	}

	function slugify( value ) {
		return String( value || '' )
			.toLowerCase()
			.replace( /[^a-z0-9]+/g, '-' )
			.replace( /^-+|-+$/g, '' )
			.substring( 0, 40 );
	}

	function insertShortcode( button ) {
		var card = button.closest( '.checkflow-step' );
		var body = card && card.querySelector( '[data-checkflow-body]' );
		if ( ! body ) {
			return;
		}
		var snippet = button.getAttribute( 'data-checkflow-insert' ) || '';
		var start = body.selectionStart || 0;
		var end = body.selectionEnd || 0;
		var before = body.value.slice( 0, start );
		var after = body.value.slice( end );
		var pad = before && ! /\s$/.test( before ) ? '\n' : '';
		body.value = before + pad + snippet + '\n' + after;
		body.focus();
		body.selectionStart = body.selectionEnd = ( before + pad + snippet ).length;
		body.dispatchEvent( new Event( 'input', { bubbles: true } ) );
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
		if ( target.classList.contains( 'checkflow-add-skipcond' ) ) {
			event.preventDefault();
			appendRuleRow( card, '.checkflow-skipcond-rows', 'sk' );
		}
		if ( target.classList.contains( 'checkflow-insert-shortcode' ) ) {
			event.preventDefault();
			insertShortcode( target );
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
			var keyField = card && card.querySelector( '[name$="[key]"]' );
			if ( keyField && ! keyField.getAttribute( 'data-manual' ) && ! keyField.value ) {
				keyField.value = slugify( event.target.value );
			}
			notifyFlow();
			return;
		}

		if ( event.target.matches( '[name$="[key]"]' ) ) {
			event.target.setAttribute( 'data-manual', '1' );
			notifyFlow();
			return;
		}

		if ( event.target.matches( '.checkflow-condition-row select, .checkflow-condition-row input' ) ) {
			var conditionRow = event.target.closest( '.checkflow-condition-row' );
			if ( conditionRow ) {
				if ( event.target.matches( '[data-condition-source], [data-condition-operator]' ) ) {
					refreshValueControl( conditionRow );
				} else {
					updateSummary( conditionRow );
				}
				notifyFlow();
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

	document.addEventListener( 'change', function ( event ) {
		if ( ! event.target.matches( '[data-condition-source], [data-condition-operator], [data-condition-value]' ) ) {
			return;
		}
		var row = event.target.closest( '.checkflow-condition-row' );
		if ( ! row ) {
			return;
		}
		if ( event.target.matches( '[data-condition-source], [data-condition-operator]' ) ) {
			refreshValueControl( row );
		} else {
			updateSummary( row );
		}
		notifyFlow();
	} );

	document.addEventListener( 'DOMContentLoaded', function () {
		renumber();
		refreshAllVariants();
		refreshAllConditions();
		notifyFlow();
	} );
} )();
