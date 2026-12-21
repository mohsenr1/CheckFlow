/* global CheckflowData */
( function () {
	'use strict';

	var data = window.CheckflowData || {};
	var i18n = data.i18n || {};
	var fieldMapRows = [];
	var fieldMapBound = false;
	var fieldMapSyncing = false;
	var fieldMapDebug = null;
	var fieldMapStats = {};
	var fieldMapSources = [];

	function request( path, body ) {
		return fetch( data.rest + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': data.nonce || ''
			},
			body: JSON.stringify( body || {} )
		} ).then( function ( response ) {
			return response.json().then( function ( json ) {
				if ( ! response.ok ) {
					throw new Error( ( json && json.message ) || i18n.error );
				}
				return json;
			} );
		} );
	}

	function initAuth() {
		var root = document.querySelector( '[data-checkflow-auth]' );
		if ( ! root ) {
			return;
		}

		var message = root.querySelector( '.checkflow-auth__message' );
		var tabs = root.querySelectorAll( '[data-cf-tab]' );
		var panels = root.querySelectorAll( '[data-cf-panel]' );

		function say( text, isError ) {
			if ( ! message ) {
				return;
			}
			message.textContent = text || '';
			message.classList.toggle( 'is-error', !! isError );
		}

		tabs.forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				tabs.forEach( function ( item ) {
					item.classList.toggle( 'is-active', item === tab );
				} );
				panels.forEach( function ( panel ) {
					panel.classList.toggle( 'is-active', panel.getAttribute( 'data-cf-panel' ) === tab.getAttribute( 'data-cf-tab' ) );
				} );
				say( '' );
			} );
		} );

		panels.forEach( function ( panel ) {
			var provider = panel.getAttribute( 'data-cf-provider' );
			var send = panel.querySelector( '[data-cf-send]' );
			var resend = panel.querySelector( '[data-cf-resend]' );
			var phone = panel.querySelector( '[name="phone"]' );
			var codeWrap = panel.querySelector( '.checkflow-auth__code' );

			function sendCode( button ) {
				if ( ! phone || ! phone.value.trim() ) {
					say( 'Enter your phone number first.', true );
					phone && phone.focus();
					return;
				}
				var original = button.textContent;
				button.disabled = true;
				button.textContent = i18n.sending || 'Sending…';
				request( 'auth/otp', { phone: phone.value.trim(), funnel: data.funnel || '' } )
					.then( function ( json ) {
						if ( codeWrap ) {
							codeWrap.hidden = false;
						}
						var text = i18n.sent || 'We sent a code to your phone.';
						if ( json.debug_code ) {
							text += ' (development code: ' + json.debug_code + ')';
						}
						say( text );
						var code = panel.querySelector( '[name="code"]' );
						if ( code ) {
							code.focus();
						}
					} )
					.catch( function ( error ) {
						say( error.message, true );
					} )
					.finally( function () {
						button.disabled = false;
						button.textContent = original;
					} );
			}

			if ( send ) {
				send.addEventListener( 'click', function () {
					sendCode( send );
				} );
			}
			if ( resend ) {
				resend.addEventListener( 'click', function () {
					sendCode( send || resend );
				} );
			}

			panel.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				var submit = panel.querySelector( '[type="submit"]' );
				var body = { provider: provider, redirect: root.getAttribute( 'data-redirect' ) || '' };
				if ( 'phone_otp' === provider ) {
					body.phone = phone ? phone.value.trim() : '';
					var codeInput = panel.querySelector( '[name="code"]' );
					body.code = codeInput ? codeInput.value.trim() : '';
					if ( ! body.code ) {
						say( i18n.enterCode || 'Enter the code we sent you.', true );
						codeInput && codeInput.focus();
						return;
					}
				} else if ( 'password' === provider ) {
					body.login = ( panel.querySelector( '[name="login"]' ) || {} ).value || '';
					body.password = ( panel.querySelector( '[name="password"]' ) || {} ).value || '';
				} else {
					body.token = ( panel.querySelector( '[name="token"]' ) || {} ).value || '';
				}

				if ( submit ) {
					submit.disabled = true;
				}
				say( i18n.verifying || 'Verifying…' );
				request( 'auth/verify', body )
					.then( function ( json ) {
						window.location.href = json.redirect || window.location.href;
					} )
					.catch( function ( error ) {
						say( error.message, true );
					} )
					.finally( function () {
						if ( submit ) {
							submit.disabled = false;
						}
					} );
			} );
		} );
	}

	function initBumps() {
		// Delegated: WooCommerce replaces the review-order table after AJAX, so
		// listeners bound to the checkbox itself would be lost.
		document.addEventListener( 'change', function ( event ) {
			if ( ! event.target.matches || ! event.target.matches( '[data-checkflow-bump]' ) ) {
				return;
			}
			if ( window.jQuery ) {
				window.jQuery( document.body ).trigger( 'update_checkout' );
			}
		} );
	}

	function fieldValue( name ) {
		var field = document.querySelector( '[name="' + name + '"], [name="' + name + '[]"]' );
		if ( ! field ) {
			return '';
		}
		if ( field.type === 'checkbox' ) {
			return field.checked ? '1' : '0';
		}
		return field.value;
	}

	function compare( actual, operator, expected ) {
		var a = String( actual === undefined || actual === null ? '' : actual ).toLowerCase();
		var b = String( expected === undefined || expected === null ? '' : expected ).toLowerCase();
		var list = Array.isArray( expected ) ? expected.map( function ( item ) { return String( item ).toLowerCase(); } ) : [ b ];
		switch ( operator ) {
			case 'is':
				return a === b;
			case 'is_not':
				return a !== b;
			case 'in':
				return list.indexOf( a ) !== -1;
			case 'not_in':
				return list.indexOf( a ) === -1;
			case 'contains':
				return a.indexOf( b ) !== -1;
			case 'not_contains':
				return a.indexOf( b ) === -1;
			case 'starts_with':
				return a.indexOf( b ) === 0;
			case 'ends_with':
				return a.slice( -b.length ) === b;
			case 'gt':
				return parseFloat( a ) > parseFloat( b );
			case 'gte':
				return parseFloat( a ) >= parseFloat( b );
			case 'lt':
				return parseFloat( a ) < parseFloat( b );
			case 'lte':
				return parseFloat( a ) <= parseFloat( b );
			case 'exists':
				return a !== '';
			case 'empty':
				return a === '';
			case 'between':
				var bounds = Array.isArray( expected ) ? expected : String( expected === undefined || expected === null ? '' : expected ).split( ',' );
				var min = parseFloat( bounds[ 0 ] );
				var max = parseFloat( bounds[ 1 ] );
				return parseFloat( a ) >= min && parseFloat( a ) <= max;
			default:
				return true;
		}
	}

	function evaluate( rules ) {
		if ( ! rules || typeof rules !== 'object' ) {
			return true;
		}
		if ( Array.isArray( rules ) ) {
			return rules.every( evaluate );
		}
		if ( rules.all ) {
			return rules.all.every( evaluate );
		}
		if ( rules.any ) {
			return rules.any.some( evaluate );
		}
		if ( rules.none ) {
			return ! rules.none.some( evaluate );
		}
		if ( rules.source ) {
			var source = String( rules.source );
			var geo = /^geo\.(country|state|postcode|city)$/.exec( source );
			if ( geo ) {
				// The order uses the shipping address when the cart needs
				// shipping and that field is filled; an empty shipping field
				// falls back to billing, matching the server context.
				var geoValue = '';
				if ( data.fields && data.fields.needsShipping ) {
					geoValue = fieldValue( 'shipping_' + geo[ 1 ] );
				}
				if ( '' === geoValue ) {
					geoValue = fieldValue( 'billing_' + geo[ 1 ] );
				}
				return compare( geoValue, rules.operator, rules.value );
			}
			var prefixed = /^(field|data)\./.test( source );
			if ( prefixed ) {
				source = source.replace( /^(field|data)\./, '' );
			}
			// Checkout field keys (billing_company) and submitted names (plan)
			// are read straight from the form.
			if ( prefixed || /^[A-Za-z0-9_\-]+$/.test( source ) ) {
				return compare( fieldValue( source ), rules.operator, rules.value );
			}
			return true;
		}
		return true;
	}

	function initConditionalFields() {
		var config = ( data.fields && data.fields.conditional ) || [];
		if ( ! config.length ) {
			return;
		}

		function apply() {
			config.forEach( function ( entry ) {
				if ( ! entry.field || ! entry.rules ) {
					return;
				}
				var wrapper = document.getElementById( entry.field + '_field' );
				if ( ! wrapper ) {
					return;
				}
				var visible = evaluate( entry.rules );
				wrapper.style.display = visible ? '' : 'none';
				var inputs = wrapper.querySelectorAll( 'input, select, textarea' );
				inputs.forEach( function ( input ) {
					input.disabled = ! visible;
					if ( input.dataset.cfRequired === undefined ) {
						input.dataset.cfRequired = input.required ? '1' : '0';
					}
					input.required = visible && input.dataset.cfRequired === '1';
				} );
			} );
		}

		var form = document.querySelector( 'form.checkout, form.woocommerce-checkout' );
		if ( form ) {
			form.addEventListener( 'change', apply );
			form.addEventListener( 'input', apply );
		}
		apply();
	}

	function initFormConditions() {
		var rows = Array.prototype.slice.call( document.querySelectorAll( '[data-cf-show-if]' ) );
		if ( ! rows.length ) {
			return;
		}

		function apply() {
			rows.forEach( function ( row ) {
				var rules = null;
				try {
					rules = JSON.parse( row.getAttribute( 'data-cf-show-if' ) || 'null' );
				} catch ( error ) {
					rules = null;
				}
				if ( ! rules ) {
					return;
				}
				var visible = evaluate( rules );
				row.hidden = ! visible;
				Array.prototype.forEach.call( row.querySelectorAll( 'input, select, textarea' ), function ( input ) {
					input.disabled = ! visible;
				} );
			} );
		}

		document.addEventListener( 'input', apply, true );
		document.addEventListener( 'change', apply, true );
		apply();
	}

	function initFieldMap() {
		fieldMapRows = data.fieldMap || [];
		if ( ! fieldMapRows.length ) {
			return;
		}

		function inputIn( node ) {
			if ( ! node ) {
				return null;
			}
			if ( /^(INPUT|SELECT|TEXTAREA)$/.test( node.tagName ) ) {
				return node;
			}
			return node.querySelector ? node.querySelector( 'input, select, textarea' ) : null;
		}

		// A mapping's source may be the control itself or a wrapper around it.
		function valueOf( node ) {
			var input = inputIn( node );
			if ( ! input ) {
				return '';
			}
			if ( 'checkbox' === input.type ) {
				return input.checked ? ( input.value && 'on' !== input.value ? input.value : '1' ) : '';
			}
			if ( 'radio' === input.type ) {
				return input.checked ? input.value : '';
			}
			return input.value;
		}

		function targetFor( name ) {
			var selector = '[name="' + name + '"]';
			try {
				return document.querySelector( 'form.checkout ' + selector ) ||
					document.querySelector( 'form.woocommerce-checkout ' + selector ) ||
					document.querySelector( selector );
			} catch ( error ) {
				return null;
			}
		}

		// keepExisting is set for reveals and the submit pass: those are not the
		// shopper typing in the source, so they may only fill an empty target or
		// confirm the value already there, never replace a different one.
		function sync( row, keepExisting ) {
			if ( fieldMapSyncing ) {
				return;
			}
			var target = targetFor( row.target );
			if ( ! target ) {
				return;
			}
			var value = '';
			try {
				document.querySelectorAll( row.source ).forEach( function ( node ) {
					var input = inputIn( node );
					if ( ! input || input === target ) {
						return;
					}
					var candidate = valueOf( node );
					if ( '' !== candidate ) {
						value = candidate;
					}
				} );
			} catch ( error ) {
				return;
			}
			if ( '' === value ) {
				return;
			}
			if ( keepExisting && 'checkbox' !== target.type && '' !== target.value && target.value !== value ) {
				return;
			}

			fieldMapSyncing = true;
			try {
				if ( 'checkbox' === target.type ) {
					if ( target.checked === ( '0' !== value ) ) {
						return;
					}
					target.checked = '0' !== value;
				} else if ( 'SELECT' === target.tagName ) {
					var exists = Array.prototype.some.call( target.options, function ( option ) {
						return option.value === value;
					} );
					if ( ! exists ) {
						return;
					}
					target.value = value;
				} else {
					if ( target.value === value ) {
						return;
					}
					target.value = value;
				}
				target.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				target.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				recordDebug( row, value );
			} finally {
				fieldMapSyncing = false;
			}
		}

		if ( fieldMapBound ) {
			return;
		}
		fieldMapBound = true;

		if ( data.debug ) {
			renderDebug();
		}

		// Every source we know about, so a mutation can be judged without
		// scanning the page once per record.
		fieldMapSources = fieldMapRows.map( function ( row ) {
			var nodes = [];
			try {
				nodes = Array.prototype.slice.call( document.querySelectorAll( row.source ) );
			} catch ( error ) {
				nodes = [];
			}
			return { row: row, nodes: nodes };
		} );

		function holdsSource( entry, node ) {
			return entry.nodes.some( function ( source ) {
				return false !== source.isConnected && ( source === node || node.contains( source ) );
			} );
		}

		function absorb( node ) {
			var found = false;
			fieldMapSources.forEach( function ( entry ) {
				var matches = [];
				try {
					if ( node.matches( entry.row.source ) ) {
						matches.push( node );
					}
					matches = matches.concat( Array.prototype.slice.call( node.querySelectorAll( entry.row.source ) ) );
				} catch ( error ) {
					return;
				}
				matches.forEach( function ( source ) {
					found = true;
					if ( -1 === entry.nodes.indexOf( source ) ) {
						entry.nodes.push( source );
					}
				} );
			} );
			return found;
		}

		// Attribute records arrive constantly on a checkout (WooCommerce and
		// builders rewrite classes while they update), so they are collapsed into
		// one pass per task instead of one page scan per record.
		var pending = [];
		var pendingTimer = 0;

		function queue( node ) {
			if ( ! node || 1 !== node.nodeType ) {
				return;
			}
			if ( -1 === pending.indexOf( node ) ) {
				pending.push( node );
			}
			if ( ! pendingTimer ) {
				pendingTimer = window.setTimeout( flushPending, 0 );
			}
		}

		function flushPending() {
			pendingTimer = 0;
			var nodes = pending;
			pending = [];
			if ( ! nodes.length ) {
				return;
			}
			fieldMapSources.forEach( function ( entry ) {
				if ( nodes.some( function ( node ) {
					return holdsSource( entry, node );
				} ) ) {
					sync( entry.row, true );
				}
			} );
		}

		// Delegated and observed once on document, so fields rendered later are
		// covered without attaching a listener to each element.
		function onSourceEvent( event ) {
			if ( fieldMapSyncing || ! event.target.closest ) {
				return;
			}
			fieldMapRows.filter( function ( row ) {
				try {
					return event.target.closest( row.source );
				} catch ( error ) {
					return false;
				}
			} ).forEach( sync );
		}

		document.addEventListener( 'input', onSourceEvent, true );
		document.addEventListener( 'change', onSourceEvent, true );
		// A popup or modal can reveal a source that was already filled while it
		// was hidden (builder prefill, logged-in user, URL parameter). Focus is
		// the first thing a shopper gives it, so it counts as a sync trigger.
		document.addEventListener( 'focusin', onSourceEvent, true );
		document.addEventListener( 'submit', function ( event ) {
			if ( 'FORM' === event.target.tagName && event.target.matches( 'form.checkout, form.woocommerce-checkout' ) ) {
				fieldMapRows.forEach( function ( row ) {
					sync( row, true );
				} );
			}
		}, true );

		if ( window.MutationObserver && document.body ) {
			new MutationObserver( function ( mutations ) {
				mutations.forEach( function ( mutation ) {
					if ( 'attributes' === mutation.type ) {
						// A container was revealed or re-classed: queue it only when it
						// is one of the sources we know, or wraps one.
						var node = mutation.target;
						if ( node && 1 === node.nodeType && fieldMapSources.some( function ( entry ) {
							return holdsSource( entry, node );
						} ) ) {
							queue( node );
						}
						return;
					}
					mutation.addedNodes.forEach( function ( node ) {
						if ( node && 1 === node.nodeType && absorb( node ) ) {
							queue( node );
						}
					} );
				} );
			} ).observe( document.body, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'style', 'class', 'hidden' ] } );
		}

		// Builder popups are often rendered hidden at load and only revealed later.
		fieldMapRows.forEach( sync );

		if ( data.debug ) {
			renderDebug();
		}
	}

	/**
	 * Remember what the last mapping pass did, for the debug overlay.
	 */
	function recordDebug( row, value ) {
		if ( ! fieldMapDebug ) {
			return;
		}
		var key = row.source + '>' + row.target;
		var stat = fieldMapStats[ key ] || { syncs: 0, last: '', value: '' };
		stat.syncs += 1;
		stat.last = new Date().toLocaleTimeString();
		stat.value = value;
		fieldMapStats[ key ] = stat;
		renderDebug();
	}

	/**
	 * Diagnostic panel: append ?cf_debug=1 as an administrator.
	 */
	function renderDebug() {
		if ( ! data.debug ) {
			return;
		}
		if ( ! fieldMapDebug ) {
			fieldMapDebug = document.createElement( 'div' );
			fieldMapDebug.className = 'checkflow-debug';
			fieldMapDebug.setAttribute( 'role', 'status' );
			fieldMapDebug.setAttribute( 'aria-live', 'polite' );
			document.body.appendChild( fieldMapDebug );
		}

		var html = '<strong>Checkflow field map</strong>';
		if ( ! fieldMapRows.length ) {
			html += '<p>No mappings on this step.</p>';
		}
		fieldMapRows.forEach( function ( row ) {
			var entry = ( fieldMapSources || [] ).filter( function ( item ) {
				return item.row === row;
			} )[ 0 ];
			var sources = entry ? entry.nodes.length : 0;
			var target = targetFor( row.target );
			var stat = fieldMapStats[ row.source + '>' + row.target ] || null;
			html += '<p><code>' + row.source + '</code> → <code>' + row.target + '</code><br>' +
				'source elements: ' + sources + ' · target: ' + ( target ? 'found' : 'missing' ) +
				( target ? ' · value: “' + String( target.value ).slice( 0, 40 ) + '”' : '' ) +
				( stat ? '<br>last copy: ' + stat.value + ' at ' + stat.last + ' (passes: ' + stat.syncs + ')' : '<br>no copy yet' ) +
				'</p>';
		} );
		fieldMapDebug.innerHTML = html;
	}

	function setFieldValue( field, value ) {
		if ( ! field ) {
			return;
		}
		var type = ( field.type || '' ).toLowerCase();
		if ( 'checkbox' === type ) {
			var on = '' !== value && '0' !== value && 'false' !== value;
			if ( field.checked === on ) {
				return;
			}
			field.checked = on;
		} else if ( 'radio' === type ) {
			var match = String( field.value ) === String( value );
			if ( field.checked === match ) {
				return;
			}
			field.checked = match;
		} else if ( 'SELECT' === field.tagName ) {
			var exists = Array.prototype.some.call( field.options, function ( option ) {
				return option.value === String( value );
			} );
			if ( ! exists || field.value === String( value ) ) {
				return;
			}
			field.value = String( value );
		} else {
			if ( field.value === String( value ) ) {
				return;
			}
			field.value = String( value );
		}
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	// Values are computed server-side; the browser only types them into fields.
	function applyPrefill( rows ) {
		rows.forEach( function ( row ) {
			if ( ! row || ! row.target ) {
				return;
			}
			var nodes = [];
			try {
				nodes = Array.prototype.slice.call( document.querySelectorAll( row.target ) );
			} catch ( error ) {
				nodes = [];
			}
			if ( ! nodes.length && /^[A-Za-z0-9_\-]+$/.test( row.target ) ) {
				nodes = Array.prototype.slice.call( document.querySelectorAll( '[name="' + row.target + '"]' ) );
			}
			nodes.forEach( function ( node ) {
				var field = /^(INPUT|SELECT|TEXTAREA)$/.test( node.tagName ) ? node : node.querySelector( 'input, select, textarea' );
				setFieldValue( field, row.value );
			} );
		} );
	}

	function collectFrom( scope, out ) {
		Array.prototype.forEach.call( scope.querySelectorAll( 'input, select, textarea' ), function ( field ) {
			var name = field.name;
			if ( ! name || field.disabled ) {
				return;
			}
			var type = ( field.type || '' ).toLowerCase();
			if ( 'submit' === type || 'button' === type || 'file' === type ) {
				return;
			}
			var value;
			if ( 'checkbox' === type ) {
				if ( ! field.checked ) {
					return;
				}
				value = field.value && 'on' !== field.value ? field.value : '1';
			} else if ( 'radio' === type ) {
				if ( ! field.checked ) {
					return;
				}
				value = field.value;
			} else {
				value = field.value;
			}
			if ( out[ name ] === undefined ) {
				out[ name ] = value;
			} else if ( Array.isArray( out[ name ] ) ) {
				out[ name ].push( value );
			} else {
				out[ name ] = [ out[ name ], value ];
			}
		} );
	}

	function collectData( config, trigger ) {
		var out = {};
		var scopes = [];
		var selector = config && config.scope ? config.scope : '';
		if ( selector ) {
			try {
				scopes = Array.prototype.slice.call( document.querySelectorAll( selector ) );
			} catch ( error ) {
				scopes = [];
			}
		}
		if ( ! scopes.length && trigger && trigger.closest ) {
			var form = trigger.closest( 'form' );
			if ( form ) {
				scopes = [ form ];
			}
		}
		if ( ! scopes.length ) {
			scopes = [ document.querySelector( '.checkflow__content' ) || document.querySelector( '.checkflow' ) || document.body ];
		}
		scopes.forEach( function ( scope ) {
			collectFrom( scope, out );
		} );
		return out;
	}

	function navigate( url, method, data, from ) {
		if ( ! url ) {
			return;
		}
		var pairs = [];
		Object.keys( data || {} ).forEach( function ( name ) {
			var value = data[ name ];
			if ( Array.isArray( value ) ) {
				value.forEach( function ( item ) {
					pairs.push( [ name, item ] );
				} );
			} else {
				pairs.push( [ name, value ] );
			}
		} );

		// A step handoff marks the source step for both GET and POST, so the
		// receiving step can capture the data and run branches.
		if ( from ) {
			pairs.push( [ 'cf_from', from ] );
		}

		if ( 'get' === String( method ).toLowerCase() ) {
			var target;
			try {
				target = new URL( url, window.location.href );
			} catch ( error ) {
				window.location.href = url;
				return;
			}
			pairs.forEach( function ( pair ) {
				target.searchParams.append( pair[ 0 ], pair[ 1 ] );
			} );
			window.location.href = target.toString();
			return;
		}

		var form = document.createElement( 'form' );
		form.method = 'post';
		form.action = url;
		form.style.display = 'none';
		pairs.forEach( function ( pair ) {
			var input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = pair[ 0 ];
			input.value = pair[ 1 ];
			form.appendChild( input );
		} );
		document.body.appendChild( form );
		form.submit();
	}

	function initStepData() {
		var config = data.stepData || {};
		var button = config.button || null;

		if ( config.prefill && config.prefill.length ) {
			applyPrefill( config.prefill );
		}

		document.addEventListener( 'click', function ( event ) {
			if ( ! event.target.closest ) {
				return;
			}

			var own = event.target.closest( '[data-checkflow-next]' );
			if ( own ) {
				var target = own.getAttribute( 'data-target' ) || own.getAttribute( 'href' ) || ( button && button.next ) || '';
				if ( ! target ) {
					return;
				}
				event.preventDefault();
				var payload = collectData( button, own );
				if ( button && button.token ) {
					payload._cf_token = button.token;
				}
				if ( button && button.nonce ) {
					payload._cf_nonce = button.nonce;
				}
				navigate(
					target,
					own.getAttribute( 'data-method' ) || ( button && button.method ) || 'post',
					payload,
					own.getAttribute( 'data-from' ) || ( button && button.from ) || ''
				);
				return;
			}

			if ( ! button || ! button.selector ) {
				return;
			}
			var picked = null;
			try {
				picked = event.target.closest( button.selector );
			} catch ( error ) {
				picked = null;
			}
			if ( ! picked ) {
				return;
			}
			event.preventDefault();
			var pickedPayload = collectData( button, picked );
			if ( button.token ) {
				pickedPayload._cf_token = button.token;
			}
			if ( button.nonce ) {
				pickedPayload._cf_nonce = button.nonce;
			}
			navigate( button.next || '', button.method || 'post', pickedPayload, button.from || '' );
		} );
	}

	function initFormGuard() {
		document.addEventListener( 'submit', function ( event ) {
			var form = event.target;
			if ( ! form || 'FORM' !== form.tagName || ! form.matches( 'form.checkflow-form' ) ) {
				return;
			}
			if ( '1' === form.getAttribute( 'data-cf-submitting' ) ) {
				event.preventDefault();
				return;
			}
			form.setAttribute( 'data-cf-submitting', '1' );
			var submit = form.querySelector( '[type="submit"]' );
			if ( submit ) {
				submit.disabled = true;
			}
		} );
	}

	// Apple Pay, Google Pay, Link, PayPal and Amazon Pay buttons come from the
	// payment plugin and land wherever it hooks them: usually low in the
	// payment box, at whatever width the gateway picked. This moves the first
	// wallet block to the top of the checkout step, one full-width button per
	// row, so a phone shows them first and a long wallet name is not cut off.
	var expressSelectors = [
		'#wc-stripe-payment-request-wrapper',
		'#wc-stripe-express-checkout-element',
		'.wc-stripe-payment-request-wrapper',
		'.wc-stripe-express-checkout',
		'#wcpay-express-checkout-element',
		'.wcpay-express-checkout-wrapper',
		'#ppc-button-ppcp-gateway-container',
		'.ppc-button-wrapper',
		'#pay_with_amazon'
	].join( ',' );

	function initExpressLayout() {
		// A store can turn the layout off with the checkflow_express_layout
		// filter when its gateway misbehaves with the moved block.
		if ( ! data.isCheckout || 'no' === data.express ) {
			return;
		}
		var checkout = document.querySelector( '.checkflow-checkout' );
		if ( ! checkout ) {
			return;
		}
		var form = checkout.querySelector( 'form.checkout, form.woocommerce-checkout' );
		if ( ! form ) {
			return;
		}

		function slot() {
			return checkout.querySelector( '[data-checkflow-express]' );
		}

		// WooCommerce rebuilds the payment box after every checkout update, so
		// a fresh wallet block can arrive while an older one already sits on
		// top. The fresh one replaces it: it carries the current totals.
		function adopt() {
			var blocks = [];
			try {
				blocks = Array.prototype.slice.call( checkout.querySelectorAll( expressSelectors ) );
			} catch ( error ) {
				return;
			}

			var held = null;
			var fresh = null;
			blocks.forEach( function ( block ) {
				if ( block.closest( '[data-checkflow-express]' ) ) {
					held = held || block;
				} else if ( block.children.length ) {
					fresh = fresh || block;
				}
			} );

			// A gateway fills its container after the page loads; an empty box
			// would put the heading above nothing.
			if ( ! fresh || ! fresh.parentNode ) {
				return;
			}

			var box = slot();
			if ( ! box ) {
				box = document.createElement( 'div' );
				box.className = 'checkflow-express';
				box.setAttribute( 'data-checkflow-express', '' );

				var label = document.createElement( 'p' );
				label.className = 'checkflow-express__label';
				label.textContent = i18n.expressLabel || 'Express checkout';
				box.appendChild( label );

				var note = document.createElement( 'p' );
				note.className = 'checkflow-express__note';
				note.textContent = i18n.expressNote || 'Or enter your details below.';
				box.appendChild( note );
			}

			var note = box.querySelector( '.checkflow-express__note' );
			box.insertBefore( fresh, note );
			if ( held && held !== fresh && held.parentNode ) {
				held.parentNode.removeChild( held );
			}
			if ( box.parentNode !== checkout ) {
				// The shortcode nests the form in its own wrappers, so the block
				// goes before the top-level child that holds the form.
				var anchor = form;
				while ( anchor.parentNode && anchor.parentNode !== checkout ) {
					anchor = anchor.parentNode;
				}
				checkout.insertBefore( box, anchor.parentNode === checkout ? anchor : null );
			}
			checkout.classList.add( 'has-express' );
		}

		adopt();
		if ( 'MutationObserver' in window ) {
			var observer = new MutationObserver( adopt );
			observer.observe( checkout, { childList: true, subtree: true } );
		}
	}

	function trackCheckoutStart() {
		if ( ! data.isCheckout || ! data.rest ) {
			return;
		}
		if ( window.sessionStorage && sessionStorage.getItem( 'checkflow_started' ) ) {
			return;
		}
		request( 'events', { event: 'checkout_started' } ).then( function () {
			try {
				sessionStorage.setItem( 'checkflow_started', '1' );
			} catch ( e ) {}
		} ).catch( function () {} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		initAuth();
		initBumps();
		initConditionalFields();
		initFormConditions();
		initFormGuard();
		initFieldMap();
		initStepData();
		initExpressLayout();
		trackCheckoutStart();
	} );
} )();
