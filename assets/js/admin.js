( function () {
	'use strict';

	// Keep the normal form POST as the fallback for browsers without dialogs.
	function setupTemplateReview() {
		var grid = document.querySelector( '.checkflow-template-grid' );
		var dialog = document.querySelector( '.checkflow-review' );
		if ( ! grid || ! dialog || ! dialog.showModal ) {
			return;
		}

		var input = dialog.querySelector( 'input' );
		var submit = dialog.querySelector( '[type="submit"]' );
		var list = dialog.querySelector( 'ol' );
		var label = submit.textContent;
		grid.querySelectorAll( '[name="checkflow_template"]' ).forEach( function ( button ) {
			button.setAttribute( 'aria-haspopup', 'dialog' );
			button.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				var card = button.closest( 'article' );
				dialog.querySelector( '[data-review-template]' ).textContent = card.querySelector( 'h2' ).textContent;
				list.textContent = '';
				card.querySelectorAll( '.checkflow-template-thumb li' ).forEach( function ( step ) {
					var item = step.cloneNode( true );
					var type = item.querySelector( '.checkflow-wireframe-tile__label' );
					var title = step.dataset.stepTitle;
					if ( title !== type.textContent ) {
						type.textContent = title + ' · ' + type.textContent;
					}
					list.appendChild( item );
				} );
				input.disabled = false;
				input.value = button.dataset.name;
				submit.disabled = false;
				submit.value = button.value;
				dialog.showModal();
				input.select();
			} );
		} );
		dialog.querySelectorAll( '[data-cancel]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				dialog.close();
			} );
		} );
		dialog.closest( 'form' ).addEventListener( 'submit', function ( event ) {
			if ( dialog.hasAttribute( 'aria-busy' ) ) {
				event.preventDefault();
				return;
			}
			dialog.setAttribute( 'aria-busy', 'true' );
			submit.textContent = submit.dataset.busy;
		} );
		window.addEventListener( 'pageshow', function () {
			dialog.removeAttribute( 'aria-busy' );
			submit.textContent = label;
			if ( dialog.open ) {
				dialog.close();
			}
		} );
	}

	function setupImport() {
		var form = document.querySelector( '.checkflow-import form' );
		if ( ! form ) {
			return;
		}
		var file = form.querySelector( 'input[type="file"]' );
		var json = form.querySelector( 'textarea' );
		var error = form.querySelector( '[role="alert"]' );
		form.addEventListener( 'input', function () {
			error.hidden = true;
		} );
		form.addEventListener( 'submit', function ( event ) {
			var text = json.value.trim();
			var selected = file.files[ 0 ];
			var message = '';
			if ( selected && text ) {
				message = CheckflowAdmin.importBoth;
			} else if ( selected && selected.size >= 1048576 ) {
				message = CheckflowAdmin.importLarge;
			} else if ( ! selected && ! text ) {
				message = CheckflowAdmin.importEmpty;
			} else if ( text ) {
				try {
					var data = JSON.parse( text );
					if ( ! data || ! data.funnel || typeof data.funnel !== 'object' ) {
						message = CheckflowAdmin.importShape;
					}
				} catch ( e ) {
					message = CheckflowAdmin.importInvalid;
				}
			}
			if ( message ) {
				event.preventDefault();
				error.hidden = false;
				error.textContent = message;
				( text ? json : file ).focus();
			}
		} );
	}

	setupTemplateReview();
	setupImport();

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
		markEdited();
		var card = container.lastElementChild;
		renumber();
		syncStepIcon( card );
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
		markEdited();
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
		markEdited();
		notifyFlow();
		return target.lastElementChild;
	}

	// ---------------------------------------------------------------------
	// Rule tester: evaluates the rules being edited against the current
	// request, so “plan is pro” can be checked before the funnel is saved.
	// Nothing is saved and nothing is sent; the funnel supplies its segments.
	// ---------------------------------------------------------------------
	function collectRuleRows( container ) {
		var rules = [];
		var rows = container ? container.querySelectorAll( '.checkflow-rule-row' ) : [];
		Array.prototype.forEach.call( rows, function ( row ) {
			var source = row.querySelector( '[data-condition-source]' );
			var operator = row.querySelector( '[data-condition-operator]' );
			var value = row.querySelector( '[data-condition-value]' );
			if ( ! source || ! source.value ) {
				return;
			}
			rules.push( {
				source: source.value,
				operator: operator ? operator.value : 'is',
				value: value ? value.value : '',
			} );
		} );
		return { all: rules };
	}

	function setRuleTest( card, selector, message ) {
		var output = card ? card.querySelector( '[data-rule-test="' + selector + '"]' ) : null;
		if ( output ) {
			output.hidden = false;
			output.textContent = message;
		}
	}

	function runRuleTest( button ) {
		var card = button.closest( '.checkflow-step' );
		var selector = button.getAttribute( 'data-test-rules' );
		var container = card ? card.querySelector( selector ) : null;
		if ( ! container ) {
			return;
		}
		var rules = collectRuleRows( container );
		var i18n = ( window.CheckflowAdmin && CheckflowAdmin.i18n ) || {};
		if ( ! rules.all.length ) {
			setRuleTest( card, selector, i18n.ruleEmpty || 'Add a rule first.' );
			return;
		}

		var data = new FormData();
		data.append( 'action', 'checkflow_test_rule' );
		data.append( 'nonce', CheckflowAdmin.testRuleNonce || '' );
		data.append( 'rules', JSON.stringify( rules ) );

		button.disabled = true;
		setRuleTest( card, selector, i18n.ruleTesting || 'Testing…' );
		window.fetch( CheckflowAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( result ) {
				if ( ! result || ! result.success ) {
					var payload = result && result.data ? result.data : {};
					setRuleTest( card, selector, payload.message || i18n.ruleFailed || 'Could not test these rules.' );
					return;
				}
				var matched = result.data && result.data.matched;
				setRuleTest( card, selector, matched ? ( i18n.ruleMatch || 'Matches.' ) : ( i18n.ruleMiss || 'Does not match.' ) );
			} )
			.catch( function () {
				setRuleTest( card, selector, i18n.ruleFailed || 'Could not test these rules.' );
			} )
			.then( function () { button.disabled = false; } );
	}

	// ---------------------------------------------------------------------
	// AI copy: the button sends the copy on screen to the configured model
	// and adds the answers as variant rows, so the normal save keeps them.
	// ---------------------------------------------------------------------
	function cardValue( card, suffix ) {
		var matches = Array.prototype.slice.call( card.querySelectorAll( '[name$="' + suffix + '"]' ) ).filter( function ( input ) {
			return ! input.closest( '.checkflow-row-template' );
		} );
		return matches.length ? String( matches[ 0 ].value || '' ) : '';
	}

	function runAiVariants( button ) {
		var card = button.closest( '.checkflow-step' );
		if ( ! card ) {
			return;
		}
		var i18n = ( window.CheckflowAdmin && CheckflowAdmin.i18n ) || {};
		var status = card.querySelector( '.checkflow-ai-status' );

		function say( message, isError ) {
			if ( ! status ) {
				return;
			}
			status.hidden = false;
			status.textContent = message;
			status.classList.toggle( 'is-error', !! isError );
		}

		var title = cardValue( card, '[title]' );
		var body = cardValue( card, '[content]' );
		if ( ! title && ! body ) {
			say( i18n.aiEmpty || 'Write a title or some content first.', true );
			return;
		}

		var data = new FormData();
		data.append( 'action', 'checkflow_ai_copy' );
		data.append( 'nonce', CheckflowAdmin.aiNonce || '' );
		data.append( 'title', title );
		data.append( 'body', body );
		data.append( 'type', cardValue( card, '[type]' ) );
		data.append( 'count', '2' );

		var label = button.getAttribute( 'data-label' ) || button.textContent;
		button.setAttribute( 'data-label', label );
		button.disabled = true;
		say( i18n.aiWriting || 'Writing variants…' );

		window.fetch( CheckflowAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( result ) {
				if ( ! result || ! result.success ) {
					var payload = result && result.data ? result.data : {};
					say( payload.message || i18n.aiFailed || 'Could not write variants.', true );
					return;
				}
				var variants = ( result.data && result.data.variants ) || [];
				if ( ! variants.length ) {
					say( i18n.aiFailed || 'Could not write variants.', true );
					return;
				}

				var rows = card.querySelector( '.checkflow-variants-rows' );
				var add = card.querySelector( '.checkflow-add-variant' );
				variants.forEach( function ( copy, index ) {
					if ( add ) {
						add.click();
					}
					var row = rows ? rows.lastElementChild : null;
					if ( ! row ) {
						return;
					}
					var name = row.querySelector( '[name$="[label]"]' );
					if ( name ) {
						name.value = ( i18n.aiLabel || 'AI variant %d' ).replace( '%d', String( index + 1 ) );
					}
					var field = row.querySelector( '[name$="[body]"]' );
					if ( field ) {
						field.value = copy;
						field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
					}
				} );
				refreshVariants( card );
				say( i18n.aiAdded || 'Variants added. Read the copy, then save the funnel.' );
			} )
			.catch( function () {
				say( i18n.aiFailed || 'Could not write variants.', true );
			} )
			.then( function () {
				button.disabled = false;
			} );
	}

	function notifyFlow() {
		document.dispatchEvent( new CustomEvent( 'checkflow:steps-changed' ) );
	}

	// The save state lives in the journey workspace script, so a structural
	// change here tells it to show “Unsaved changes” and guard the page.
	function markEdited() {
		document.dispatchEvent( new CustomEvent( 'checkflow:dirty' ) );
	}

	// ---------------------------------------------------------------------
	// Audience segments: the editor lives on Settings, so a funnel's rule
	// pickers are rendered by PHP with the current segments. Typing a name
	// here only refreshes the id shown next to it until the card is saved.
	// ---------------------------------------------------------------------
	function refreshSegmentSlug( field ) {
		var segment = field.closest( '.checkflow-segment' );
		var idField = segment && segment.querySelector( '[data-segment-id]' );
		var slug = segment && segment.querySelector( '[data-segment-slug]' );
		if ( slug && idField ) {
			slug.textContent = idField.value ? 'segment.' + idField.value : '';
		}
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

		var isSegment = 0 === String( source.value ).indexOf( 'segment.' );
		if ( operator ) {
			Array.prototype.slice.call( operator.options ).forEach( function ( option ) {
				option.hidden = isSegment && 'is' !== option.value && 'is_not' !== option.value;
			} );
			if ( isSegment && 'is' !== operator.value && 'is_not' !== operator.value ) {
				operator.value = 'is';
			}
		}
		if ( isSegment ) {
			// A segment names the rule set, so a value box or a numeric
			// operator would only produce a rule that cannot match.
			wrap.hidden = true;
			updateSummary( row );
			return;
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
		var bounds = 'between' === operatorValue;
		var current = wrap.querySelector( '[data-condition-value]' );
		var value = current ? current.value : '';
		var keepText = multiple || ! options || ! Object.keys( options ).length;

		if ( keepText && current && 'INPUT' === current.tagName ) {
			current.placeholder = multiple ? 'Value 1, Value 2' : ( bounds ? 'Min, Max' : 'Value' );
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
			control.placeholder = multiple ? 'Value 1, Value 2' : ( bounds ? 'Min, Max' : 'Value' );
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
		if ( 0 === String( source.value ).indexOf( 'segment.' ) ) {
			var segmentText = 'If shopper is ' + ( operator && 'is_not' === operator.value ? 'not in ' : 'in ' ) + optionLabel( source );
			out.textContent = segmentText;
			out.hidden = false;
			row.setAttribute( 'data-condition-summary-text', segmentText );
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

	function syncPageActions( root ) {
		if ( ! root ) {
			return;
		}
		var admin = window.CheckflowAdmin || {};
		var i18n = admin.i18n || {};
		var fields = [];
		if ( root.classList && root.classList.contains( 'checkflow-page-field' ) ) {
			fields = [ root ];
		} else if ( root.querySelectorAll ) {
			fields = Array.prototype.slice.call( root.querySelectorAll( '.checkflow-page-field' ) );
		}
		fields.forEach( function ( field ) {
			var select = field.querySelector( '[data-builder-page-select]' );
			var link = field.querySelector( '[data-open-builder]' );
			if ( ! select || ! link ) {
				return;
			}
			var option = select.selectedIndex >= 0 ? select.options[ select.selectedIndex ] : null;
			var url = option ? ( option.getAttribute( 'data-builder-url' ) || '' ) : '';
			var state = option ? ( option.getAttribute( 'data-builder-state' ) || '' ) : '';
			var render = option ? ( option.getAttribute( 'data-builder-render' ) || '' ) : '';
			var step = field.closest( '.checkflow-step' );
			var stepType = step ? ( step.getAttribute( 'data-step-type' ) || '' ) : '';
			if ( select.value && select.value !== '0' && url ) {
				link.href = url;
				link.hidden = false;
			} else {
				link.href = '#';
				link.hidden = true;
			}
			var badge = field.querySelector( '[data-page-state]' );
			if ( badge ) {
				if ( select.value && select.value !== '0' && ( state === 'draft' || state === 'published' ) ) {
					badge.textContent = state === 'published' ? ( i18n.pageStatePublished || 'Published' ) : ( i18n.pageStateDraft || 'Draft' );
					badge.classList.toggle( 'checkflow-page-state--draft', state === 'draft' );
					badge.classList.toggle( 'checkflow-page-state--published', state === 'published' );
					badge.hidden = false;
				} else {
					badge.textContent = '';
					badge.classList.remove( 'checkflow-page-state--draft', 'checkflow-page-state--published' );
					badge.hidden = true;
				}
			}
			var publish = field.querySelector( '[data-publish-page]' );
			if ( publish ) {
				publish.hidden = ! ( select.value && select.value !== '0' && state === 'draft' );
			}
			var warning = field.querySelector( '[data-page-warning]' );
			if ( warning ) {
				var hasPage = select.value && select.value !== '0';
				var canRender = render === 'step' || ( stepType === 'checkout' && render === 'checkout' );
				if ( hasPage && render && ! canRender ) {
					warning.textContent = stepType === 'checkout' ? ( i18n.pageMissingCheckout || 'This page contains neither [checkflow_step] nor the WooCommerce checkout form, so the step will not render on it.' ) : ( i18n.pageMissingStep || 'This page does not contain [checkflow_step], so the step will not render on it.' );
					warning.hidden = false;
				} else {
					warning.textContent = '';
					warning.hidden = true;
				}
			}
		} );
	}

	var pageStateBusy = false;
	var pageStateTimer = 0;

	// Ask the server for the current status and render mode of the pages the
	// editor shows. Runs when the tab regains focus, so a page published or
	// edited in another tab updates its badge, Publish button and warning.
	function refreshPageStates() {
		var admin = window.CheckflowAdmin || {};
		if ( pageStateBusy || ! admin.ajaxUrl || ! steps().length ) {
			return;
		}
		var ids = [];
		steps().forEach( function ( step ) {
			Array.prototype.slice.call( step.querySelectorAll( '[data-builder-page-select]' ) ).forEach( function ( select ) {
				var value = String( select.value || '' );
				if ( value && value !== '0' && ids.indexOf( value ) === -1 ) {
					ids.push( value );
				}
			} );
		} );
		if ( ! ids.length ) {
			return;
		}
		pageStateBusy = true;
		var data = new FormData();
		data.append( 'action', 'checkflow_page_states' );
		data.append( 'nonce', admin.pageStatesNonce || '' );
		data.append( 'page_ids', ids.join( ',' ) );
		window.fetch( admin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( result ) {
				if ( ! result || ! result.success || ! result.data || ! result.data.pages ) {
					return;
				}
				var states = {};
				result.data.pages.forEach( function ( page ) {
					if ( page && page.id ) {
						states[ String( page.id ) ] = page;
					}
				} );
				steps().forEach( function ( step ) {
					Array.prototype.slice.call( step.querySelectorAll( '[data-builder-page-select]' ) ).forEach( function ( select ) {
						Array.prototype.slice.call( select.options ).forEach( function ( option ) {
							var page = states[ String( option.value || '' ) ];
							if ( ! page ) {
								return;
							}
							option.setAttribute( 'data-builder-state', page.state || '' );
							option.setAttribute( 'data-builder-render', page.render || '' );
						} );
					} );
					syncPageActions( step );
				} );
			} )
			.catch( function () {} )
			.then( function () { pageStateBusy = false; } );
	}

	function schedulePageStateRefresh() {
		if ( document.visibilityState && 'hidden' === document.visibilityState ) {
			return;
		}
		window.clearTimeout( pageStateTimer );
		pageStateTimer = window.setTimeout( refreshPageStates, 150 );
	}

	function createPage( button ) {
		var field = button.closest( '.checkflow-page-field' );
		var card = button.closest( '.checkflow-step' );
		var select = field && field.querySelector( '[data-builder-page-select]' );
		var admin = window.CheckflowAdmin || {};
		if ( ! card || ! field || ! select || ! admin.ajaxUrl ) {
			return;
		}
		var i18n = admin.i18n || {};
		var status = field.querySelector( '[data-page-status]' );
		var titleField = card.querySelector( '[data-checkflow-step-name]' );
		var title = titleField && titleField.value ? titleField.value : '';
		var variantRow = button.closest( '.checkflow-variant' );
		if ( variantRow ) {
			var variantField = variantRow.querySelector( '.checkflow-variant__name' );
			if ( variantField && variantField.value ) {
				title = title ? title + ' — ' + variantField.value : variantField.value;
			}
		}
		var sourceId = '';
		if ( variantRow ) {
			if ( select.value && select.value !== '0' ) {
				sourceId = select.value;
			} else {
				var pageSelects = card.querySelectorAll( '[data-builder-page-select]' );
				for ( var pageIndex = 0; pageIndex < pageSelects.length; pageIndex++ ) {
					if ( pageSelects[ pageIndex ].closest( '.checkflow-variant' ) ) {
						continue;
					}
					if ( pageSelects[ pageIndex ].value && pageSelects[ pageIndex ].value !== '0' ) {
						sourceId = pageSelects[ pageIndex ].value;
						break;
					}
				}
			}
		}
		var data = new FormData();
		data.append( 'action', 'checkflow_create_page' );
		data.append( 'nonce', admin.createPageNonce || '' );
		data.append( 'title', title );
		if ( sourceId ) {
			data.append( 'source_id', sourceId );
		}
		button.disabled = true;
		if ( status ) {
			status.textContent = i18n.pageCreating || 'Creating draft page…';
		}
		window.fetch( admin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( result ) {
				if ( ! result || ! result.success ) {
					var payload = result && result.data ? result.data : {};
					if ( status ) {
						status.textContent = payload.message || i18n.pageFailed || 'Could not create the draft page.';
					}
					return;
				}
				var page = result.data || {};
				var option = document.createElement( 'option' );
				option.value = String( page.id || '' );
				option.textContent = page.title || i18n.pageUntitled || 'Draft page';
				option.setAttribute( 'data-builder-url', page.editUrl || '' );
				option.setAttribute( 'data-builder-state', page.state || 'draft' );
				option.setAttribute( 'data-builder-render', page.render || 'step' );
				select.appendChild( option );
				select.value = option.value;
				syncPageActions( field );
				select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				if ( status ) {
					status.textContent = i18n.pageCreated || 'Draft page created and selected. Save the funnel.';
				}
			} )
			.catch( function () {
				if ( status ) {
					status.textContent = i18n.pageFailed || 'Could not create the draft page.';
				}
			} )
			.then( function () { button.disabled = false; } );
	}

	function publishPage( button ) {
		var field = button.closest( '.checkflow-page-field' );
		var admin = window.CheckflowAdmin || {};
		var select = field && field.querySelector( '[data-builder-page-select]' );
		var pageId = select && select.value ? String( select.value ) : '';
		if ( ! field || ! select || ! pageId || pageId === '0' || ! admin.ajaxUrl ) {
			return;
		}
		var i18n = admin.i18n || {};
		var status = field.querySelector( '[data-page-status]' );
		var data = new FormData();
		data.append( 'action', 'checkflow_publish_page' );
		data.append( 'nonce', admin.publishPageNonce || '' );
		data.append( 'page_id', pageId );
		button.disabled = true;
		if ( status ) {
			status.textContent = i18n.pagePublishing || 'Publishing page…';
		}
		window.fetch( admin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( result ) {
				if ( ! result || ! result.success ) {
					var payload = result && result.data ? result.data : {};
					if ( status ) {
						status.textContent = payload.message || i18n.pagePublishFailed || 'Could not publish the page.';
					}
					return;
				}
				var page = result.data || {};
				if ( select.selectedIndex >= 0 && select.options[ select.selectedIndex ] ) {
					select.options[ select.selectedIndex ].setAttribute( 'data-builder-state', page.state || 'published' );
				}
				syncPageActions( field );
				if ( status ) {
					status.textContent = page.message || i18n.pagePublished || 'Page published. Visitors can see it now.';
				}
			} )
			.catch( function () {
				if ( status ) {
					status.textContent = i18n.pagePublishFailed || 'Could not publish the page.';
				}
			} )
			.then( function () { button.disabled = false; } );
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
		Array.prototype.slice.call( variant.querySelectorAll( 'select' ) ).forEach( function ( select, index ) {
			var copy = clone.querySelectorAll( 'select' )[ index ];
			if ( copy ) {
				copy.value = select.value;
			}
		} );
		var preview = clone.querySelector( '.checkflow-variant__actions a' );
		if ( preview ) {
			preview.remove();
		}
		var name = clone.querySelector( '.checkflow-variant__name' );
		if ( name && name.value ) {
			name.value = name.value + ' copy';
		}
		var cloneStatus = clone.querySelector( '[data-page-status]' );
		if ( cloneStatus ) {
			cloneStatus.textContent = '';
		}
		syncPageActions( clone );
		refreshVariants( card );
		markEdited();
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
			var removeAsk = ( ( window.CheckflowAdmin && CheckflowAdmin.i18n ) || {} ).removeStep || 'Remove this step?';
			if ( step && window.confirm( removeAsk ) ) {
				step.remove();
				renumber();
				markEdited();
				notifyFlow();
			}
			return;
		}

		if ( target.classList.contains( 'checkflow-remove-row' ) ) {
			event.preventDefault();
			var row = target.closest( '.checkflow-repeater-row, .checkflow-variant' );
			if ( row ) {
				var owner = row.closest( '.checkflow-step' );
				if ( row.classList.contains( 'checkflow-segment' ) ) {
					var i18n = ( window.CheckflowAdmin && CheckflowAdmin.i18n ) || {};
					var nameField = row.querySelector( '[data-segment-name]' );
					var uses = target.getAttribute( 'data-segment-uses' );
					var isNotUses = target.getAttribute( 'data-segment-is-not-uses' );
					var name = nameField && nameField.value ? nameField.value : ( i18n.segmentUnknown || 'this segment' );
					var message = uses
						? ( i18n.removeSegment || 'Remove “%1$s”? These rules name it and would stop matching as soon as you save:\n\n%2$s' ).replace( '%1$s', name ).replace( '%2$s', uses )
						: ( i18n.removeSegmentUnused || 'Remove “%s”?' ).replace( '%s', name );
					if ( isNotUses ) {
						message += '\n\n' + ( i18n.removeSegmentIsNot || 'These use “is not” and would match everyone if this segment is removed:' ) + '\n' + isNotUses;
					}
					if ( ! window.confirm( message ) ) {
						return;
					}
				}
				row.remove();
				refreshVariants( owner );
				markEdited();
				notifyFlow();
			}
			return;
		}

		if ( target.classList.contains( 'checkflow-add-segment' ) ) {
			event.preventDefault();
			var panel = target.closest( '.checkflow-card' );
			var segment = panel && appendRow( panel, '.checkflow-segment', '.checkflow-segments', '{{s}}', 's' );
			if ( segment ) {
				var idField = segment.querySelector( '[data-segment-id]' );
				var match = idField && idField.name.match( /^segments\[([^\]]+)\]/ );
				if ( idField && match ) {
					idField.value = match[ 1 ];
				}
				refreshSegmentSlug( segment.querySelector( '[data-segment-name]' ) || segment );
				var nameField = segment.querySelector( '[data-segment-name]' );
				if ( nameField ) {
					nameField.focus();
				}
			}
			return;
		}

		if ( target.classList.contains( 'checkflow-add-segmentrule' ) ) {
			event.preventDefault();
			var segmentCard = target.closest( '.checkflow-segment' );
			var rows = segmentCard && segmentCard.querySelector( '.checkflow-segmentrule-rows' );
			var template = rows && rows.nextElementSibling;
			var rowTemplate = template && template.querySelector( '.checkflow-repeater-row' );
			if ( rowTemplate ) {
				rows.insertAdjacentHTML( 'beforeend', rowTemplate.outerHTML.split( '{{r}}' ).join( nextId( 'sr' ) ) );
				refreshAllConditions();
				markEdited();
				notifyFlow();
			}
			return;
		}

		var card = target.closest( '.checkflow-step' );
		if ( ! card ) {
			return;
		}

		if ( target.classList.contains( 'checkflow-create-page' ) ) {
			event.preventDefault();
			createPage( target );
			return;
		}
		if ( target.classList.contains( 'checkflow-publish-page' ) ) {
			event.preventDefault();
			publishPage( target );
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
		if ( target.classList.contains( 'checkflow-add-customfield' ) ) {
			event.preventDefault();
			appendRow( card, '.checkflow-customfield-row', '.checkflow-customfields-rows', '{{cf}}', 'cf' );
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
		if ( target.classList.contains( 'checkflow-test-rules' ) ) {
			event.preventDefault();
			runRuleTest( target );
		}
		if ( target.classList.contains( 'checkflow-ai-variants' ) ) {
			event.preventDefault();
			runAiVariants( target );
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

		if ( event.target.matches( '[data-segment-name]' ) ) {
			refreshSegmentSlug( event.target );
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
			markEdited();
			dragging.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
		}
		endDrag();
	} );

	document.addEventListener( 'dragend', endDrag );

	window.addEventListener( 'focus', schedulePageStateRefresh );
	document.addEventListener( 'visibilitychange', schedulePageStateRefresh );

	document.addEventListener( 'change', function ( event ) {
		if ( event.target.matches && event.target.matches( '[data-builder-page-select]' ) ) {
			syncPageActions( event.target.closest( '.checkflow-page-field' ) );
			return;
		}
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
		steps().forEach( syncPageActions );
		notifyFlow();
	} );
} )();
/* global CheckflowAdmin */
/**
 * Journey workspace: list ⇄ step, routing, save state and field summaries.
 *
 * The markup is usable without this script (every step is visible and the
 * form still saves), so everything here only refines the two-pane view.
 */
( function () {
	'use strict';

	var root = document.getElementById( 'checkflow-journey' );
	if ( ! root ) {
		return;
	}

	var form = document.getElementById( 'checkflow-editor' );
	var list = document.getElementById( 'checkflow-journeylist' );
	var stepsBox = document.getElementById( 'checkflow-steps' );
	var emptyNote = root.querySelector( '.checkflow-journey__empty' );
	var heading = root.querySelector( '[data-panel-heading]' );
	var errorBox = root.querySelector( '[data-journey-errors]' );
	var errorList = root.querySelector( '[data-journey-error-list]' );
	var admin = window.CheckflowAdmin || {};
	var i18n = admin.i18n || {};

	var dirty = false;
	var submitting = false;
	var lastCount = 0;

	document.addEventListener( 'checkflow:dirty', function () {
		markDirty();
	} );

	function t( key, fallback ) {
		return i18n[ key ] || fallback;
	}

	function fmt( template, args ) {
		return String( template || '' ).replace( /%(\d+)\$[sd]/g, function ( match, index ) {
			var position = parseInt( index, 10 ) - 1;
			return args[ position ] === undefined || args[ position ] === null ? '' : String( args[ position ] );
		} );
	}

	function panels() {
		return Array.prototype.slice.call( stepsBox.children ).filter( function ( element ) {
			return element.classList && element.classList.contains( 'checkflow-step' );
		} );
	}

	function panelByIndex( index ) {
		var found = null;
		panels().forEach( function ( panel ) {
			if ( panel.getAttribute( 'data-index' ) === String( index ) ) {
				found = panel;
			}
		} );
		return found;
	}

	function activePanel() {
		var active = null;
		panels().forEach( function ( panel ) {
			if ( panel.classList.contains( 'is-active' ) ) {
				active = panel;
			}
		} );
		return active || panels()[ 0 ] || null;
	}

	function inputFor( panel, suffix ) {
		if ( ! panel ) {
			return null;
		}
		if ( suffix === '[key]' ) {
			var direct = panel.querySelector( '[data-step-key]' );
			if ( direct ) {
				return direct;
			}
		}
		// Row templates carry placeholder names such as steps[0][prefill][{{p}}][key];
		// never let one stand in for the step's own field.
		var matches = Array.prototype.slice.call( panel.querySelectorAll( '[name$="' + suffix + '"]' ) ).filter( function ( input ) {
			return ! input.closest( '.checkflow-row-template' );
		} );
		return matches[ 0 ] || null;
	}

	function panelKey( panel ) {
		var input = inputFor( panel, '[key]' );
		return input ? String( input.value || '' ).trim() : '';
	}

	function panelName( panel ) {
		if ( ! panel ) {
			return t( 'newStep', 'New step' );
		}
		var input = panel.querySelector( '[data-checkflow-step-name]' );
		var value = input ? String( input.value || '' ).trim() : '';
		if ( value ) {
			return value;
		}
		return ( input && input.placeholder ) || t( 'newStep', 'New step' );
	}

	function panelTypeLabel( panel ) {
		var select = panel ? panel.querySelector( 'select[data-step-type]' ) : null;
		if ( ! select || select.selectedIndex < 0 ) {
			return '';
		}
		return String( select.options[ select.selectedIndex ].textContent ).trim();
	}

	function byKey( key ) {
		var found = null;
		panels().forEach( function ( panel ) {
			if ( panelKey( panel ) === key ) {
				found = panel;
			}
		} );
		return found;
	}

	function typeHelp() {
		return i18n.help || {};
	}

	// Steps whose route the journey list decides.
	function listOrderPanels() {
		var all = panels();
		return all.filter( function ( panel, position ) {
			return 'auto' === routeState( panel, position, all.length ).state;
		} );
	}

	// The step each list-order route follows, as the saved funnel has it.
	function listOrderRoutes() {
		var all = panels();
		var routes = {};
		all.forEach( function ( panel, position ) {
			if ( 'auto' !== routeState( panel, position, all.length ).state ) {
				return;
			}
			var following = all[ position + 1 ];
			routes[ panelKey( panel ) ] = following ? panelKey( following ) : '';
		} );
		return routes;
	}

	function routeState( panel, position, total ) {
		var select = panel.querySelector( '[data-step-next]' );
		var value = select ? String( select.value || '' ) : '';
		if ( value ) {
			if ( value === t( 'endRoute', 'end-here' ) ) {
				return { state: 'end', text: t( 'routeEnd', 'End of journey' ) };
			}
			var target = byKey( value );
			if ( target ) {
				return { state: 'explicit', text: fmt( t( 'routeExplicit', 'Always goes to %1$s' ), [ panelName( target ) ] ) };
			}
			return { state: 'broken', text: fmt( t( 'routeMissing', 'Goes to missing step “%1$s”' ), [ value ] ) };
		}
		if ( position < total - 1 ) {
			var following = panels()[ position + 1 ];
			var warning = 'thankyou' === panelType( panel )
				? fmt( t( 'routeWarnThanks', 'This thank-you page continues to “%1$s” because “Then go to” is empty. Most funnels end here. Pick a step, or move this step to the end of the list.' ), [ panelName( following ) ] )
				: fmt( t( 'routeWarnAuto', 'Goes to “%1$s” because the journey list decides. Reordering the list changes it. Pick a step in “Then go to” to keep it fixed.' ), [ panelName( following ) ] );
			return { state: 'auto', text: fmt( t( 'routeAuto', 'Next in order: %1$s' ), [ panelName( following ) ] ), warning: warning };
		}
		return { state: 'end', text: t( 'routeEnd', 'End of journey' ) };
	}

	function syncAutoOption( panel, position, total ) {
		var option = panel.querySelector( '[data-auto-option]' );
		if ( ! option ) {
			return;
		}
		option.textContent = position < total - 1
			? fmt( t( 'autoNext', 'Next step in order: %1$s' ), [ panelName( panels()[ position + 1 ] ) ] )
			: t( 'autoEnd', 'End of journey (last step)' );
	}

	// ---------------------------------------------------------------------
	// Journey list
	// ---------------------------------------------------------------------
	function railItems() {
		return Array.prototype.slice.call( list.children );
	}

	function createRailItem( index ) {
		var item = document.createElement( 'li' );
		item.className = 'checkflow-journeylist__item';

		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'checkflow-journeylist__button';
		button.setAttribute( 'data-step-select', index );

		var badge = '<span class="checkflow-journeylist__badge" hidden></span>';
		var warn = '<span class="dashicons dashicons-warning checkflow-journeylist__warn" aria-hidden="true" hidden></span>';
		var order = '<span class="checkflow-journeylist__order" hidden></span>';

		button.innerHTML =
			'<span class="checkflow-journeylist__index"></span>' +
			'<span class="checkflow-journeylist__text">' +
				'<span class="checkflow-journeylist__name"></span>' +
				'<span class="checkflow-journeylist__meta"></span>' +
			'</span>' + order + badge + warn;

		item.appendChild( button );
		return item;
	}

	function railItemFor( index ) {
		var found = null;
		railItems().forEach( function ( item ) {
			var button = item.querySelector( '[data-step-select]' );
			if ( button && button.getAttribute( 'data-step-select' ) === String( index ) ) {
				found = item;
			}
		} );
		return found;
	}

	function entryKey() {
		var select = form ? form.querySelector( '[name="entry_step"]' ) : null;
		return select ? String( select.value || '' ) : '';
	}

	function syncRail() {
		var all = panels();

		// Rebuild from the panels instead of reconciling indexes: a move
		// renumbers every step, and rebuilding keeps the list and the
		// journey in the same order without stale rows.
		list.innerHTML = '';

		var active = activePanel();
		var start = entryKey() ? byKey( entryKey() ) : all[ 0 ];

		all.forEach( function ( panel, position ) {
			var item = createRailItem( panel.getAttribute( 'data-index' ) );
			list.appendChild( item );

			var button = item.querySelector( '[data-step-select]' );
			var route = routeState( panel, position, all.length );

			item.querySelector( '.checkflow-journeylist__index' ).textContent = String( position + 1 );
			item.querySelector( '.checkflow-journeylist__name' ).textContent = panelName( panel );
			item.querySelector( '.checkflow-journeylist__meta' ).textContent = panelTypeLabel( panel ) + ' · ' + route.text;

			var badge = item.querySelector( '.checkflow-journeylist__badge' );
			badge.hidden = ! ( start && start === panel );
			badge.textContent = t( 'startBadge', 'Start' );

			var warn = item.querySelector( '.checkflow-journeylist__warn' );
			warn.hidden = route.state !== 'broken';
			warn.title = route.text;

			// The list-order route gets a badge, so a reorder reads as one.
			var order = item.querySelector( '.checkflow-journeylist__order' );
			order.hidden = ! route.warning;
			order.textContent = t( 'orderBadge', 'List order' );
			order.title = route.warning || '';

			button.classList.toggle( 'is-active', panel === active );
			if ( panel === active ) {
				button.setAttribute( 'aria-current', 'step' );
			} else {
				button.removeAttribute( 'aria-current' );
			}
		} );

		if ( emptyNote ) {
			emptyNote.hidden = all.length > 0;
		}
	}

	function syncPanel( panel, position ) {
		var all = panels();
		var route = routeState( panel, position, all.length );
		var state = panel.querySelector( '[data-route-state]' );
		if ( state ) {
			state.textContent = route.text;
			state.setAttribute( 'data-state', route.state );
		}

		// The list-order route is easy to change by accident, so the panel says
		// so as soon as the choice changes.
		var warning = panel.querySelector( '[data-route-warning]' );
		if ( warning ) {
			warning.textContent = route.warning || '';
			warning.hidden = ! route.warning;
		}
		syncAutoOption( panel, position, all.length );

		var pill = panel.querySelector( '[data-panel-type]' );
		if ( pill ) {
			pill.textContent = panelTypeLabel( panel );
		}
		var name = panel.querySelector( '[data-panel-name]' );
		if ( name ) {
			name.textContent = panelName( panel );
		}
		syncStepIcon( panel );
	}

	function syncStepIcon( panel ) {
		if ( ! panel ) {
			return;
		}
		var select = panel.querySelector( 'select[data-step-type]' );
		var thumb = panel.querySelector( '[data-step-thumb]' );
		if ( ! select || ! thumb ) {
			return;
		}
		var icons = ( window.CheckflowAdmin && window.CheckflowAdmin.stepIcons ) || {};
		var key = icons[ select.value ] || 'custom';
		thumb.setAttribute( 'data-wireframe', key );
		var use = thumb.querySelector( 'use' );
		if ( use ) {
			use.setAttribute( 'href', '#checkflow-wire-' + key );
		}
	}

	// ---------------------------------------------------------------------
	// Selection
	// ---------------------------------------------------------------------
	function selectPanel( panel, options ) {
		if ( ! panel ) {
			return;
		}
		options = options || {};
		panels().forEach( function ( other ) {
			other.classList.toggle( 'is-active', other === panel );
		} );

		if ( heading ) {
			heading.textContent = '· ' + panelName( panel );
		}

		// Keep the diagram in step with the list: the selected node is the
		// selected row, and clicking a node opens its step here.
		syncFlowSelection( panel );

		if ( options.detail ) {
			root.classList.add( 'is-step-view' );
		}

		syncRail();

		if ( options.focus ) {
			window.setTimeout( function () {
				options.focus.focus();
			}, 30 );
		}
	}

	function selectIndex( index, options ) {
		selectPanel( panelByIndex( index ), options );
	}

	function syncFlowSelection( panel ) {
		var flowEl = document.getElementById( 'checkflow-flow' );
		if ( ! flowEl || ! panel ) {
			return;
		}
		var index = panel.getAttribute( 'data-index' );
		Array.prototype.slice.call( flowEl.querySelectorAll( '.checkflow-flow__node' ) ).forEach( function ( node ) {
			node.classList.toggle( 'is-selected', node.getAttribute( 'data-id' ) === index );
		} );
	}

	( function () {
		var flowEl = document.getElementById( 'checkflow-flow' );
		if ( ! flowEl ) {
			return;
		}
		flowEl.addEventListener( 'click', function ( event ) {
			var node = event.target.closest ? event.target.closest( '.checkflow-flow__node' ) : null;
			if ( ! node ) {
				return;
			}
			var target = panelByIndex( node.getAttribute( 'data-id' ) );
			if ( target ) {
				selectPanel( target );
			}
		} );
	} )();

	// ---------------------------------------------------------------------
	// Add, reorder, remove
	// ---------------------------------------------------------------------
	function renumber() {
		panels().forEach( function ( panel, index ) {
			var badge = panel.querySelector( '.checkflow-step__index' );
			if ( badge ) {
				badge.textContent = String( index + 1 );
			}
			panel.setAttribute( 'data-index', String( index ) );
		} );
	}

	// Cart comes before Checkout, which comes before Thank you. Steps between
	// them are free, and a journey without one of the three simply has fewer
	// fixed points.
	var typedRank = { cart: 0, checkout: 1, thankyou: 2 };

	function panelType( panel ) {
		return panel ? String( panel.getAttribute( 'data-step-type' ) || '' ) : '';
	}

	function orderAllowed( panel, target ) {
		var all = panels();
		var from = all.indexOf( panel );
		if ( from < 0 || target < 0 || target >= all.length ) {
			return false;
		}
		var order = all.slice();
		order.splice( from, 1 );
		order.splice( target, 0, panel );
		var rank = -1;
		for ( var i = 0; i < order.length; i++ ) {
			var type = panelType( order[ i ] );
			if ( ! typedRank.hasOwnProperty( type ) ) {
				continue;
			}
			if ( typedRank[ type ] < rank ) {
				return false;
			}
			rank = typedRank[ type ];
		}
		return true;
	}

	function reorderNotice( message ) {
		var region = root.querySelector( '[data-journey-notice]' );
		if ( ! region ) {
			return;
		}
		region.textContent = message;
		region.hidden = false;
	}

	function clearReorderNotice() {
		var region = root.querySelector( '[data-journey-notice]' );
		if ( region ) {
			region.textContent = '';
			region.hidden = true;
		}
	}

	function blockedMove( panel ) {
		reorderNotice( t( 'reorderBlocked', 'Keep cart before checkout and before thank you. Other steps can go between them.' ) );
		selectPanel( panel, { detail: true } );
	}

	function nextKey( panel ) {
		var select = panel.querySelector( '[data-step-next]' );
		return select ? String( select.value || '' ) : '';
	}

	// The steps the walk from the start step arrives at, in this order. A step
	// with no route of its own goes to the next step in the list.
	function reachedIn( order ) {
		var reached = {};
		if ( ! order.length ) {
			return reached;
		}
		var keyed = {};
		order.forEach( function ( panel ) {
			keyed[ panelKey( panel ) ] = panel;
		} );
		var current = keyed[ entryKey() ] || order[ 0 ];
		var guard = 0;
		while ( current && guard++ < 500 ) {
			var key = panelKey( current );
			if ( ! key || reached[ key ] ) {
				break;
			}
			reached[ key ] = true;
			var next = nextKey( current );
			if ( next === t( 'endRoute', 'end-here' ) ) {
				break;
			}
			current = next ? keyed[ next ] || null : order[ order.indexOf( current ) + 1 ] || null;
		}
		return reached;
	}

	// Steps that the move would drop out of the journey.
	function wouldOrphan( panel, target ) {
		var all = panels();
		var from = all.indexOf( panel );
		if ( from < 0 ) {
			return [];
		}
		var before = reachedIn( all );
		var order = all.slice();
		order.splice( from, 1 );
		order.splice( target, 0, panel );
		var after = reachedIn( order );
		return all.filter( function ( item ) {
			var key = panelKey( item );
			return key && before[ key ] && ! after[ key ];
		} );
	}

	function placePanel( panel, target ) {
		var all = panels();
		var from = all.indexOf( panel );
		if ( from < 0 ) {
			return false;
		}
		// A step that nothing leads to any more would show as not reached, so
		// the list keeps its order and the notice says why.
		var lost = wouldOrphan( panel, target );
		if ( lost.length ) {
			reorderNotice( lost.length > 1
				? fmt( t( 'reorderOrphanMany', 'That move would leave %1$d steps out of the journey. Nothing would lead to them, so they would show as not reached.' ), [ lost.length ] )
				: fmt( t( 'reorderOrphan', 'That move would leave “%1$s” out of the journey. Nothing would lead to it, so it would show as not reached.' ), [ panelName( lost[ 0 ] ) ] ) );
			return false;
		}
		var order = all.slice();
		order.splice( from, 1 );
		order.splice( target, 0, panel );
		stepsBox.insertBefore( panel, order[ target + 1 ] || null );
		renumber();
		dirty = true;
		setState( 'dirty' );
		return true;
	}

	function movePanel( panel, delta, focusSelector ) {
		if ( ! panel ) {
			return;
		}
		var all = panels();
		var position = all.indexOf( panel );
		var target = position + delta;
		if ( position < 0 || target < 0 || target >= all.length ) {
			return;
		}
		if ( ! orderAllowed( panel, target ) ) {
			blockedMove( panel );
			return;
		}
		if ( ! placePanel( panel, target ) ) {
			return;
		}
		clearReorderNotice();
		if ( focusSelector ) {
			// Moving from the journey list or the drag handle keeps the keyboard
			// on the same control, so several moves in a row need no Tab trip.
			selectPanel( panel, {} );
			document.dispatchEvent( new CustomEvent( 'checkflow:steps-changed' ) );
			window.setTimeout( function () {
				var target = 'rail' === focusSelector
					? railItemFor( panel.getAttribute( 'data-index' ) )
					: panel;
				if ( target && 'rail' === focusSelector ) {
					target = target.querySelector( '[data-step-select]' );
				} else if ( target ) {
					target = target.querySelector( focusSelector );
				}
				if ( target ) {
					target.focus();
				}
			}, 30 );
			return;
		}
		selectPanel( panel, { detail: true, focus: panel.querySelector( '.checkflow-move-step[data-direction="' + ( delta < 0 ? 'up' : 'down' ) + '"]' ) } );
		document.dispatchEvent( new CustomEvent( 'checkflow:steps-changed' ) );
	}

	function movePanelTo( panel, target ) {
		var from = panels().indexOf( panel );
		if ( from < 0 || from === target ) {
			return;
		}
		if ( ! orderAllowed( panel, target ) ) {
			blockedMove( panel );
			return;
		}
		if ( ! placePanel( panel, target ) ) {
			return;
		}
		clearReorderNotice();
		selectPanel( panel, { detail: true } );
		document.dispatchEvent( new CustomEvent( 'checkflow:steps-changed' ) );
		window.setTimeout( function () {
			var item = railItemFor( panel.getAttribute( 'data-index' ) );
			var button = item ? item.querySelector( '[data-step-select]' ) : null;
			if ( button ) {
				button.focus();
			}
		}, 30 );
	}

	// A card dropped past another card in the flow diagram asks for its step to
	// move in the list. The list order decides every route that follows it.
	document.addEventListener( 'checkflow:move-step', function ( event ) {
		var detail = event.detail || {};
		var panel = panelByIndex( String( detail.from ) );
		if ( ! panel || 'number' !== typeof detail.to ) {
			return;
		}
		if ( panels().indexOf( panel ) === detail.to ) {
			return;
		}
		if ( ! orderAllowed( panel, detail.to ) ) {
			blockedMove( panel );
			document.dispatchEvent( new CustomEvent( 'checkflow:steps-changed' ) );
			return;
		}
		if ( ! placePanel( panel, detail.to ) ) {
			// The drop was refused, so the diagram redraws and the card snaps
			// back to the step it belongs to.
			document.dispatchEvent( new CustomEvent( 'checkflow:steps-changed' ) );
			return;
		}
		clearReorderNotice();
		document.dispatchEvent( new CustomEvent( 'checkflow:steps-changed' ) );
	} );

	function referencesTo( panel ) {
		var key = panelKey( panel );
		var routed = [];
		var branches = [];
		if ( ! key ) {
			return { routed: routed, branches: branches };
		}
		panels().forEach( function ( other ) {
			if ( other === panel ) {
				return;
			}
			var next = other.querySelector( '[data-step-next]' );
			if ( next && String( next.value || '' ) === key ) {
				routed.push( panelName( other ) );
			}
			Array.prototype.slice.call( other.querySelectorAll( '[name$="[redirect_step]"]' ) ).forEach( function ( redirect ) {
				if ( String( redirect.value || '' ) === key ) {
					var row = redirect.closest( '.checkflow-branch-row' );
					var label = row ? row.querySelector( '[name$="[label]"]' ) : null;
					branches.push( label && label.value ? label.value : panelName( other ) );
				}
			} );
		} );
		return { routed: routed, branches: branches };
	}

	function removePanel( panel ) {
		if ( ! panel ) {
			return;
		}

		var all = panels();
		var position = all.indexOf( panel );
		var lines = [];
		lines.push( fmt( t( 'removeTitle', 'Remove “%1$s”?' ), [ panelName( panel ) ] ) );

		if ( entryKey() === panelKey( panel ) && panelKey( panel ) ) {
			lines.push( t( 'removeEntry', 'This is where customers start.' ) );
		}

		var refs = referencesTo( panel );
		if ( refs.routed.length ) {
			lines.push( fmt( t( 'removeRefs', '%1$d step(s) go here by explicit routing: %2$s. They fall back to the next step in order.' ), [ refs.routed.length, refs.routed.join( ', ' ) ] ) );
		}
		if ( refs.branches.length ) {
			lines.push( fmt( t( 'removeBranches', '%1$d branch(es) redirect here: %2$s.' ), [ refs.branches.length, refs.branches.join( ', ' ) ] ) );
		}
		lines.push( t( 'removeAsk', 'Remove the step and its settings?' ) );

		if ( ! window.confirm( lines.join( '\n\n' ) ) ) {
			return;
		}

		panel.remove();
		renumber();

		var rest = panels();
		var next = rest[ position ] || rest[ position - 1 ] || null;
		if ( next ) {
			var nextItem = railItemFor( next.getAttribute( 'data-index' ) );
			selectPanel( next, { focus: nextItem ? nextItem.querySelector( '[data-step-select]' ) : next.querySelector( '.checkflow-step__title input' ) } );
		} else {
			var add = document.getElementById( 'checkflow-add-step' );
			if ( add ) {
				add.focus();
			}
		}
		if ( heading ) {
			heading.textContent = next ? '· ' + panelName( next ) : '';
		}

		dirty = true;
		setState( 'dirty' );
		document.dispatchEvent( new CustomEvent( 'checkflow:steps-changed' ) );
	}

	// ---------------------------------------------------------------------
	// Save state
	// ---------------------------------------------------------------------
	function setState( state ) {
		var badge = root.querySelector( '[data-save-state]' );
		if ( ! badge ) {
			return;
		}
		badge.setAttribute( 'data-state', state );
		if ( state === 'dirty' ) {
			badge.textContent = t( 'unsaved', 'Unsaved changes' );
		} else if ( state === 'saving' ) {
			badge.textContent = t( 'saving', 'Saving…' );
		} else if ( state === 'saved' ) {
			badge.textContent = t( 'saved', 'Saved' );
		}
	}

	function markDirty() {
		if ( ! dirty ) {
			dirty = true;
			setState( 'dirty' );
		}
	}

	// ---------------------------------------------------------------------
	// Checkout field summaries
	// ---------------------------------------------------------------------
	function fieldRows( panel ) {
		if ( ! panel ) {
			return [];
		}
		return Array.prototype.slice.call( panel.querySelectorAll( '[data-field]' ) );
	}

	function fieldStates( row ) {
		var states = [];
		var hide = row.querySelector( '[data-field-hide]' );
		var mode = row.querySelector( '[data-field-mode-input]' );
		var texts = Array.prototype.slice.call( row.querySelectorAll( '[data-field-text]' ) );
		var changedText = texts.some( function ( input ) {
			return String( input.value || '' ).trim() !== '';
		} );

		if ( hide && hide.checked ) {
			states.push( t( 'hidden', 'Hidden' ) );
		}
		if ( mode && mode.value === 'require' ) {
			states.push( t( 'required', 'Required' ) );
		} else if ( mode && mode.value === 'optional' ) {
			states.push( t( 'optional', 'Optional' ) );
		}
		if ( changedText ) {
			states.push( t( 'textChanged', 'Text changed' ) );
		}
		return states;
	}

	function syncField( row ) {
		var states = fieldStates( row );
		var label = row.querySelector( '[data-field-state-text]' );
		if ( label ) {
			label.textContent = states.length ? states.join( ' · ' ) : t( 'asSet', 'As set by WooCommerce' );
		}
		row.setAttribute( 'data-field-state', states.length ? 'custom' : 'default' );
		var hide = row.querySelector( '[data-field-hide]' );
		row.setAttribute( 'data-field-hidden', hide && hide.checked ? '1' : '0' );
		var mode = row.querySelector( '[data-field-mode-input]' );
		row.setAttribute( 'data-field-mode', mode ? mode.value : 'default' );
		syncFieldConflict( row, hide && hide.checked, mode ? mode.value : 'default' );
	}

	// Hiding a field never switches off WooCommerce validation. When the same
	// field is still required, checkout would reject every order because the
	// shopper cannot fill in what is not shown, so the row says so and links
	// straight to the requirement control.
	function syncFieldConflict( row, hidden, mode ) {
		var wrap = row.querySelector( '[data-field-conflict-wrap]' );
		if ( ! wrap ) {
			return;
		}
		var conflict = hidden && 'optional' !== mode;
		wrap.hidden = ! conflict;
		var text = row.querySelector( '[data-field-conflict-text]' );
		if ( text ) {
			text.textContent = conflict ? t( 'fieldConflictNote', 'Hidden, but still required: the checkout would reject every order. Set a default value or make the field optional.' ) : '';
		}
	}

	function syncFields( panel ) {
		var rows = fieldRows( panel );
		var changed = 0;
		rows.forEach( function ( row ) {
			syncField( row );
			if ( row.getAttribute( 'data-field-state' ) === 'custom' ) {
				changed++;
			}
		} );
		var count = panel.querySelector( '[data-field-count]' );
		if ( count ) {
			count.textContent = fmt( t( 'changedCount', '%1$d of %2$d changed' ), [ changed, rows.length ] );
		}
	}

	// ---------------------------------------------------------------------
	// Validation
	// ---------------------------------------------------------------------
	function controlLabel( control ) {
		var label = control.closest( 'label' );
		if ( ! label ) {
			return control.name || '';
		}
		var first = label.firstChild;
		var text = first && first.nodeType === 3 ? String( first.textContent || '' ).trim() : '';
		return text || ( control.name || '' );
	}

	function collectErrors() {
		var errors = [];
		var seen = {};
		var all = panels();

		all.forEach( function ( panel, position ) {
			var titleInput = panel.querySelector( '[data-checkflow-step-name]' );
			if ( titleInput && String( titleInput.value || '' ).trim() === '' ) {
				errors.push( { message: fmt( t( 'noTitle', 'Step %1$d has no customer-facing title.' ), [ position + 1 ] ), panel: panel, control: titleInput } );
			}

			var keyInput = inputFor( panel, '[key]' );
			var key = panelKey( panel );
			if ( ! key ) {
				errors.push( { message: fmt( t( 'noKey', 'Step %1$d has no key, so it would not be saved.' ), [ position + 1 ] ), panel: panel, control: keyInput } );
			} else {
				if ( ! /^[a-z0-9_-]+$/i.test( key ) ) {
					errors.push( { message: fmt( t( 'badKey', 'The key “%1$s” on step %2$d can only use letters, numbers, dashes and underscores.' ), [ key, position + 1 ] ), panel: panel, control: keyInput } );
				}
				if ( seen[ key ] ) {
					errors.push( { message: fmt( t( 'duplicateKey', 'Two steps use the key “%1$s”.' ), [ key ] ), panel: panel, control: keyInput } );
				}
				seen[ key ] = true;
			}

			var next = panel.querySelector( '[data-step-next]' );
			if ( next && String( next.value || '' ) !== '' && String( next.value ) !== t( 'endRoute', 'end-here' ) && ! byKey( String( next.value ) ) ) {
				errors.push( { message: fmt( t( 'missingNext', 'Step %1$d routes to “%2$s”, which is not in the journey.' ), [ position + 1, next.value ] ), panel: panel, control: next } );
			}

			Array.prototype.slice.call( panel.querySelectorAll( '[data-json]' ) ).forEach( function ( input ) {
				var raw = String( input.value || '' ).trim();
				if ( ! raw ) {
					return;
				}
				try {
					JSON.parse( raw );
				} catch ( error ) {
					errors.push( { message: fmt( t( 'invalidJson', 'Invalid JSON in “%1$s”.' ), [ controlLabel( input ) ] ), panel: panel, control: input } );
				}
			} );

			Array.prototype.slice.call( panel.querySelectorAll( '[data-field]' ) ).forEach( function ( row ) {
				var hide = row.querySelector( '[data-field-hide]' );
				var mode = row.querySelector( '[data-field-mode-input]' );
				var name = row.querySelector( '.checkflow-field__name' );
				if ( hide && hide.checked && mode && mode.value === 'require' ) {
					errors.push( {
						message: fmt( t( 'fieldConflict', '“%1$s” is hidden and required at the same time.' ), [ name ? name.textContent : row.getAttribute( 'data-field' ) ] ),
						panel: panel,
						control: row.querySelector( '[data-field-hide]' )
					} );
				}
			} );
		} );

		var takeover = root.querySelector( '[data-takeover]' );
		var hasCheckout = panels().some( function ( panel ) {
			var type = panel.querySelector( 'select[data-step-type]' );
			return type && 'checkout' === type.value;
		} );
		if ( takeover && takeover.checked && ! hasCheckout ) {
			errors.push( { message: t( 'takeoverNoStep', 'This funnel has no Checkout step, so it cannot replace the WooCommerce checkout. Add a Checkout step, or turn the takeover off.' ), pane: 'settings' } );
		}
		var confirmWrap = root.querySelector( '[data-takeover-confirm]' );
		if ( takeover && takeover.checked && confirmWrap && ! confirmWrap.hidden ) {
			var confirmInput = confirmWrap.querySelector( '[data-takeover-confirm-input]' );
			if ( confirmInput && ! confirmInput.checked ) {
				errors.push( { message: t( 'takeover', 'Tick the takeover confirmation in Funnel settings before replacing checkout.' ), control: takeover, pane: 'settings' } );
			}
		}
		var cartTakeover = root.querySelector( '[data-cart-takeover]' );
		var hasCart = panels().some( function ( panel ) {
			var type = panel.querySelector( 'select[data-step-type]' );
			return type && 'cart' === type.value;
		} );
		if ( cartTakeover && cartTakeover.checked && ! hasCart ) {
			errors.push( { message: t( 'takeoverCartNoStep', 'This funnel has no Cart step, so it cannot replace the WooCommerce cart. Add a Cart step, or turn the takeover off.' ), pane: 'settings' } );
		}
		var cartConfirmWrap = root.querySelector( '[data-cart-takeover-confirm]' );
		if ( cartTakeover && cartTakeover.checked && cartConfirmWrap && ! cartConfirmWrap.hidden ) {
			var cartConfirmInput = cartConfirmWrap.querySelector( '[data-cart-takeover-confirm-input]' );
			if ( cartConfirmInput && ! cartConfirmInput.checked ) {
				errors.push( { message: t( 'takeoverCart', 'Tick the takeover confirmation in Funnel settings before replacing the cart.' ), control: cartTakeover, pane: 'settings' } );
			}
		}

		return errors;
	}

	function showErrors( errors ) {
		if ( ! errorBox || ! errorList ) {
			return;
		}
		errorList.innerHTML = '';
		errors.forEach( function ( error ) {
			var item = document.createElement( 'li' );
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.textContent = error.message;
			button.addEventListener( 'click', function () {
				if ( error.pane === 'settings' ) {
					showPane( 'settings' );
				}
				if ( error.panel ) {
					selectPanel( error.panel );
				}
				var control = error.control;
				if ( control ) {
					var details = control.closest( 'details' );
					while ( details ) {
						details.open = true;
						details = details.parentElement ? details.parentElement.closest( 'details' ) : null;
					}
					control.focus();
					if ( control.scrollIntoView ) {
						control.scrollIntoView( { block: 'center' } );
					}
				}
			} );
			item.appendChild( button );
			errorList.appendChild( item );
		} );
		errorBox.hidden = errors.length === 0;
	}

	// ---------------------------------------------------------------------
	// Panes
	// ---------------------------------------------------------------------
	function showPane( name ) {
		Array.prototype.slice.call( root.querySelectorAll( '[data-journey-pane]' ) ).forEach( function ( pane ) {
			var isTarget = pane.getAttribute( 'data-journey-pane' ) === name;
			pane.hidden = ! isTarget;
			pane.classList.toggle( 'is-active', isTarget );
		} );

		Array.prototype.slice.call( root.querySelectorAll( '.checkflow-tabs__tab' ) ).forEach( function ( tab ) {
			var isTarget = tab.getAttribute( 'data-journey-nav' ) === name;
			tab.classList.toggle( 'is-active', isTarget );
			tab.setAttribute( 'aria-selected', isTarget ? 'true' : 'false' );
		} );

		Array.prototype.slice.call( root.querySelectorAll( '.checkflow-tabs__tab' ) ).forEach( function ( tab ) {
			var on = tab.getAttribute( 'data-journey-nav' ) === name;
			tab.classList.toggle( 'is-active', on );
			tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
		} );

		root.classList.toggle( 'checkflow-journey--settings', name === 'settings' );
		root.classList.toggle( 'checkflow-journey--flow', name === 'flow' );

		Array.prototype.slice.call( root.querySelectorAll( '[data-journey-nav="flow"]' ) ).forEach( function ( button ) {
			if ( button.tagName === 'BUTTON' && button.closest( '.checkflow-journey__tools' ) ) {
				button.setAttribute( 'aria-expanded', name === 'flow' ? 'true' : 'false' );
			}
		} );

		if ( name === 'flow' ) {
			document.dispatchEvent( new CustomEvent( 'checkflow:flow-refresh' ) );
			// The diagram is drawn after the pane opens, so restore the
			// selected node once it exists.
			window.setTimeout( function () {
				syncFlowSelection( activePanel() );
			}, 80 );
		}
	}

	// ---------------------------------------------------------------------
	// Counts in collapsed section summaries
	// ---------------------------------------------------------------------
	function setCount( panel, key, count, one, many ) {
		var section = panel.querySelector( '[data-section="' + key + '"]' );
		if ( ! section ) {
			return;
		}
		var summary = section.querySelector( 'summary' );
		var small = summary ? summary.querySelector( 'small' ) : null;
		if ( ! count ) {
			if ( small ) {
				small.remove();
			}
			return;
		}
		if ( ! small && summary ) {
			small = document.createElement( 'small' );
			summary.appendChild( small );
		}
		if ( small ) {
			small.textContent = fmt( t( count === 1 ? one : many, '%1$d' ), [ count ] );
		}
	}

	function syncCounts() {
		panels().forEach( function ( panel ) {
			setCount( panel, 'bumps', panel.querySelectorAll( '.checkflow-bumps-rows .checkflow-bump-row' ).length, 'bumpOne', 'bumpMany' );
			setCount( panel, 'offers', panel.querySelectorAll( '.checkflow-offers-rows .checkflow-offer-row' ).length, 'offerOne', 'offerMany' );
			// A step without variants still renders one blank row to start from,
			// so count only rows that name a variant.
			var configured = Array.prototype.slice.call( panel.querySelectorAll( '.checkflow-variants-rows .checkflow-variant' ) ).filter( function ( row ) {
				var id = row.querySelector( '[name$="[id]"]' );
				var label = row.querySelector( '.checkflow-variant__name' );
				return ( id && String( id.value || '' ).trim() !== '' ) || ( label && String( label.value || '' ).trim() !== '' );
			} ).length;
			setCount( panel, 'variants', configured, 'variantOne', 'variantMany' );
		} );
	}

	// ---------------------------------------------------------------------
	// Wiring
	// ---------------------------------------------------------------------
	root.addEventListener( 'click', function ( event ) {
		var conflictFocus = event.target.closest ? event.target.closest( '[data-field-conflict-focus]' ) : null;
		if ( conflictFocus ) {
			event.preventDefault();
			var conflictRow = conflictFocus.closest( '[data-field]' );
			var conflictMode = conflictRow ? conflictRow.querySelector( '[data-field-mode-input]' ) : null;
			if ( conflictMode ) {
				conflictMode.focus();
			}
			return;
		}

		var remove = event.target.closest ? event.target.closest( '.checkflow-remove-step' ) : null;
		if ( remove ) {
			event.preventDefault();
			event.stopPropagation();
			removePanel( remove.closest( '.checkflow-step' ) );
			return;
		}

		var move = event.target.closest ? event.target.closest( '.checkflow-move-step' ) : null;
		if ( move ) {
			// Steps move only here; there is no second document-level mover.
			event.preventDefault();
			event.stopPropagation();
			movePanel( move.closest( '.checkflow-step' ), 'up' === move.getAttribute( 'data-direction' ) ? -1 : 1 );
			return;
		}

		var rail = event.target.closest ? event.target.closest( '[data-step-select]' ) : null;
		if ( rail && list && list.contains( rail ) ) {
			event.preventDefault();
			// The click that follows a drag would select the row again.
			if ( Date.now() - lastRailDrag < 350 ) {
				return;
			}
			selectIndex( rail.getAttribute( 'data-step-select' ), { detail: true } );
			var current = railItemFor( rail.getAttribute( 'data-step-select' ) );
			if ( current ) {
				current.querySelector( '[data-step-select]' ).focus();
			}
			return;
		}

		var back = event.target.closest ? event.target.closest( '[data-journey-back]' ) : null;
		if ( back ) {
			event.preventDefault();
			root.classList.remove( 'is-step-view' );
			var active = activePanel();
			var button = active ? railItemFor( active.getAttribute( 'data-index' ) ) : null;
			if ( button ) {
				button.querySelector( '[data-step-select]' ).focus();
			}
			return;
		}

		var nav = event.target.closest ? event.target.closest( '[data-journey-nav]' ) : null;
		if ( nav && nav.tagName === 'A' ) {
			event.preventDefault();
		}
		if ( nav ) {
			showPane( nav.getAttribute( 'data-journey-nav' ) );
		}
	}, true );

	// Dragging a row in the list reorders the journey; the diagram redraws
	// from steps-changed, like the arrow buttons.
	var railDrag = null;
	var lastRailDrag = 0;

	function clearDropMarks() {
		railItems().forEach( function ( item ) {
			item.classList.remove( 'is-drop-before' );
			item.classList.remove( 'is-drop-after' );
		} );
	}

	function finishRailDrag() {
		if ( railDrag && railDrag.item ) {
			railDrag.item.classList.remove( 'is-dragging' );
		}
		root.classList.remove( 'is-reordering' );
		clearDropMarks();
		railDrag = null;
	}

	if ( list ) {
		list.addEventListener( 'pointerdown', function ( event ) {
			if ( event.button ) {
				return;
			}
			var button = event.target.closest ? event.target.closest( '[data-step-select]' ) : null;
			if ( ! button ) {
				return;
			}
			railDrag = {
				item: button.parentNode,
				panel: panelByIndex( button.getAttribute( 'data-step-select' ) ),
				x: event.clientX,
				y: event.clientY,
				active: false,
				over: null,
				before: false
			};
		} );
	}

	document.addEventListener( 'pointermove', function ( event ) {
		if ( ! railDrag ) {
			return;
		}
		if ( ! railDrag.active ) {
			if ( Math.abs( event.clientY - railDrag.y ) < 6 && Math.abs( event.clientX - railDrag.x ) < 6 ) {
				return;
			}
			railDrag.active = true;
			railDrag.item.classList.add( 'is-dragging' );
			root.classList.add( 'is-reordering' );
		}
		var over = null;
		var before = false;
		railItems().forEach( function ( item ) {
			if ( item === railDrag.item ) {
				return;
			}
			var rect = item.getBoundingClientRect();
			if ( event.clientY >= rect.top && event.clientY <= rect.bottom ) {
				over = item;
				before = event.clientY < rect.top + rect.height / 2;
			}
		} );
		railDrag.over = over;
		railDrag.before = before;
		clearDropMarks();
		if ( over ) {
			over.classList.add( before ? 'is-drop-before' : 'is-drop-after' );
		}
	} );

	document.addEventListener( 'pointerup', function () {
		if ( ! railDrag ) {
			return;
		}
		var state = railDrag;
		var dragged = state.active;
		finishRailDrag();
		if ( ! dragged || ! state.over || ! state.panel ) {
			return;
		}
		lastRailDrag = Date.now();
		var hovered = railItems().indexOf( state.over );
		var from = panels().indexOf( state.panel );
		if ( hovered < 0 || from < 0 ) {
			return;
		}
		movePanelTo( state.panel, hovered - ( hovered > from ? 1 : 0 ) + ( state.before ? 0 : 1 ) );
	} );

	document.addEventListener( 'pointercancel', finishRailDrag );

	root.addEventListener( 'keydown', function ( event ) {
		var rail = event.target.closest ? event.target.closest( '[data-step-select]' ) : null;
		if ( ! rail || ! list || ! list.contains( rail ) ) {
			return;
		}
		if ( ! event.altKey || ( event.key !== 'ArrowUp' && event.key !== 'ArrowDown' ) ) {
			return;
		}
		event.preventDefault();
		movePanel( panelByIndex( rail.getAttribute( 'data-step-select' ) ), event.key === 'ArrowUp' ? -1 : 1, 'rail' );
	} );

	// The drag handle is a button, so the arrow keys move the step from it too.
	root.addEventListener( 'keydown', function ( event ) {
		var handle = event.target.closest ? event.target.closest( '.checkflow-drag' ) : null;
		if ( ! handle || ( event.key !== 'ArrowUp' && event.key !== 'ArrowDown' ) ) {
			return;
		}
		event.preventDefault();
		movePanel( handle.closest( '.checkflow-step' ), event.key === 'ArrowUp' ? -1 : 1, '.checkflow-drag' );
	} );

	if ( form ) {
		form.addEventListener( 'input', function ( event ) {
			markDirty();
			var target = event.target;
			if ( target.matches && target.matches( '[data-checkflow-step-name]' ) ) {
				var panel = target.closest( '.checkflow-step' );
				if ( panel && heading && activePanel() === panel ) {
					heading.textContent = '· ' + panelName( panel );
				}
			}
			if ( target.matches && target.matches( '[data-field] input, [data-field] select' ) ) {
				var row = target.closest( '[data-field]' );
				if ( row ) {
					syncField( row );
					syncFields( row.closest( '.checkflow-step' ) );
				}
			}
		} );

		form.addEventListener( 'change', function ( event ) {
			markDirty();
			var target = event.target;

			if ( target.closest && target.closest( '[data-field]' ) ) {
				var changedField = target.closest( '[data-field]' );
				syncField( changedField );
				syncFields( target.closest( '.checkflow-step' ) );
			}

			if ( target.matches && target.matches( 'select[data-step-type]' ) ) {
				var panel = target.closest( '.checkflow-step' );
				if ( panel ) {
					panel.setAttribute( 'data-step-type', String( target.value || '' ) );
					var help = panel.querySelector( '[data-step-typehelp]' );
					var helpText = typeHelp()[ target.value ] || '';
					if ( help && helpText ) {
						help.textContent = helpText;
					}
					// The thankyou wording of the route warning depends on the type.
					var position = panels().indexOf( panel );
					if ( position >= 0 ) {
						syncPanel( panel, position );
					}
					// The page render warning depends on whether the step is Checkout.
					// The page fields are synced by the document change listener in
					// the page-actions script block.
					Array.prototype.slice.call( panel.querySelectorAll( '[data-builder-page-select]' ) ).forEach( function ( select ) {
						select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
					} );
				}
			}

			if ( target.matches && target.matches( '[data-step-next], [name="entry_step"]' ) ) {
				syncAll();
			}

			if ( target.matches && ( target.matches( '[data-step-next]' ) || target.matches( '[name$="[title]"]' ) || target.matches( '[name$="[key]"]' ) ) ) {
				syncAll();
			}

			if ( target.matches && target.matches( '[data-field-filter]' ) ) {
				filterFields();
			}

			if ( target.matches && ( target.matches( '[data-takeover]' ) || target.matches( '[data-cart-takeover]' ) ) ) {
				syncTakeover();
			}
		} );

		// The routes the saved funnel decides by list order. Only a change to
		// one of them is worth a question; the normal setup keeps the notice.
		var savedOrder = listOrderRoutes();

		form.addEventListener( 'submit', function ( event ) {
			var errors = collectErrors();
			if ( errors.length ) {
				event.preventDefault();
				applyFieldFilter( true );
				showErrors( errors );
				errorBox.scrollIntoView( { block: 'center' } );
				return;
			}

			// Only two cases ask: a thank-you page that continues to another
			// step, which costs an order, and a list-order route that now
			// follows a different step than it did when the funnel loaded.
			// A plain auto route keeps the notice and the badge, no question.
			var loose = listOrderPanels();
			var thanks = loose.filter( function ( panel ) {
				return 'thankyou' === panelType( panel );
			} );
			var moved = [];
			var now = listOrderRoutes();
			Object.keys( now ).forEach( function ( key ) {
				if ( savedOrder[ key ] !== now[ key ] ) {
					moved.push( key );
				}
			} );
			if ( thanks.length || moved.length ) {
				// Name the steps whose route moved, not every auto step.
				var named = thanks.length ? thanks : loose.filter( function ( panel ) {
					return moved.indexOf( panelKey( panel ) ) !== -1;
				} );
				if ( ! named.length ) {
					named = loose;
				}
				var question = thanks.length
					? fmt( t( 'saveThanksOrder', 'The thank-you page “%1$s” goes on to the next step in the list. Most funnels end after the order. Cancel and choose “End of journey here” in “Then go to”, or save anyway.' ), [ panelName( thanks[ 0 ] ) ] )
					: 1 === named.length
						? fmt( t( 'saveListOrderOne', '“%1$s” follows the journey list, so reordering the list changes where shoppers go. Save anyway?' ), [ panelName( named[ 0 ] ) ] )
						: fmt( t( 'saveListOrder', '%1$s follow the journey list, so reordering the list changes where shoppers go. Save anyway?' ), [ named.slice( 0, 3 ).map( panelName ).join( ', ' ) ] );
				if ( ! window.confirm( question ) ) {
					event.preventDefault();
					selectPanel( named[ 0 ] || loose[ 0 ] || panels()[ 0 ] );
					return;
				}
			}

			showErrors( [] );
			submitting = true;
			dirty = false;
			setState( 'saving' );
			Array.prototype.slice.call( root.querySelectorAll( '[data-save-button]' ) ).forEach( function ( button ) {
				button.disabled = true;
				button.textContent = t( 'saving', 'Saving…' );
			} );
		} );
	}

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( ! dirty || submitting ) {
			return;
		}
		event.preventDefault();
		event.returnValue = t( 'leave', 'You have unsaved changes to this funnel. Leave without saving?' );
		return event.returnValue;
	} );

	document.addEventListener( 'checkflow:steps-changed', function () {
		var all = panels();

		if ( all.length > lastCount && all.length ) {
			var added = all[ all.length - 1 ];
			selectPanel( added, { detail: true, focus: added.querySelector( '[data-checkflow-step-name]' ) } );
		} else {
			syncRail();
			syncAll();
		}

		lastCount = all.length;
	} );

	function filterFields() {
		applyFieldFilter( true );
	}

	function applyFieldFilter( forceShowAll ) {
		panels().forEach( function ( panel ) {
			var toggle = panel.querySelector( '[data-field-filter]' );
			var onlyCustom = ! forceShowAll && toggle && toggle.checked;
			fieldRows( panel ).forEach( function ( row ) {
				row.hidden = ! ! onlyCustom && row.getAttribute( 'data-field-state' ) !== 'custom';
			} );
		} );
	}

	function syncTakeover() {
		[ [ '[data-takeover]', '[data-takeover-confirm]', '[data-takeover-confirm-input]' ], [ '[data-cart-takeover]', '[data-cart-takeover-confirm]', '[data-cart-takeover-confirm-input]' ] ].forEach( function ( pair ) {
			var takeover = root.querySelector( pair[ 0 ] );
			var wrap = root.querySelector( pair[ 1 ] );
			if ( ! takeover || ! wrap ) {
				return;
			}
			wrap.hidden = ! takeover.checked;
			var input = wrap.querySelector( pair[ 2 ] );
			if ( input && ! takeover.checked ) {
				input.checked = false;
			}
		} );
	}

	function syncStartNote() {
		var note = root.querySelector( '[data-start-note]' );
		var target = root.querySelector( '[data-start-name]' );
		var start = entryKey() ? byKey( entryKey() ) : panels()[ 0 ];
		if ( ! note || ! target || ! start ) {
			return;
		}
		target.textContent = panelName( start );
	}

	function syncAll() {
		var all = panels();
		all.forEach( function ( panel, position ) {
			syncPanel( panel, position );
			syncFields( panel );
		} );
		syncCounts();
		syncStartNote();
		syncTakeover();
		syncRail();
	}

	root.classList.add( 'checkflow-journey--js' );
	lastCount = panels().length;
	if ( ! root.classList.contains( 'is-step-view' ) ) {
		root.classList.remove( 'is-step-view' );
	}

	showPane( 'journey' );
	syncAll();

	var opening = activePanel();
	if ( opening && heading ) {
		heading.textContent = '· ' + panelName( opening );
	}
} )();
