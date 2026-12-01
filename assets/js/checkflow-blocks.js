/**
 * Order bumps inside the WooCommerce Checkout Block.
 *
 * The block checkout renders from React, so this mounts into WooCommerce's
 * order-summary slot and asks the Store API to add/remove the bump lines. If a
 * WooCommerce version no longer exposes that slot, this file does nothing and
 * the PHP-side Store API callback remains the contract for integrations.
 */
( function () {
	var config = window.CheckflowBlocks;
	var wc = window.wc;
	var blocks = wc && wc.blocksCheckout;

	if ( ! config || ! config.bumps || ! config.bumps.length ) {
		return;
	}
	if ( ! blocks || ! blocks.ExperimentalOrderMeta || ! window.wp || ! window.wp.element ) {
		return;
	}

	var el = window.wp.element.createElement;
	var useState = window.wp.element.useState;

	function Bumps() {
		var state = useState( config.selected || [] );
		var selected = state[ 0 ];
		var setSelected = state[ 1 ];

		function toggle( id ) {
			var next = selected.slice();
			var at = next.indexOf( id );
			if ( at === -1 ) {
				next.push( id );
			} else {
				next.splice( at, 1 );
			}
			setSelected( next );
			if ( typeof blocks.extensionCartUpdate === 'function' ) {
				blocks.extensionCartUpdate( {
					namespace: config.namespace,
					data: { bumps: next }
				} );
			}
		}

		return el(
			'div',
			{ className: 'checkflow-blocks-bumps' },
			el( 'p', { className: 'checkflow-blocks-bumps__title' }, config.title ),
			config.bumps.map( function ( bump ) {
				return el(
					'label',
					{ key: bump.id, className: 'checkflow-blocks-bump' },
					el( 'input', {
						type: 'checkbox',
						checked: selected.indexOf( bump.id ) !== -1,
						onChange: function () {
							toggle( bump.id );
						}
					} ),
					el(
						'span',
						{ className: 'checkflow-blocks-bump__body' },
						el( 'span', { className: 'checkflow-blocks-bump__name' }, bump.title ),
						bump.description ? el( 'span', { className: 'checkflow-blocks-bump__desc' }, bump.description ) : null
					),
					el( 'span', { className: 'checkflow-blocks-bump__price' }, bump.price )
				);
			} )
		);
	}

	function Slot() {
		return el( blocks.ExperimentalOrderMeta, null, el( Bumps ) );
	}

	if ( window.wp.plugins && typeof window.wp.plugins.registerPlugin === 'function' ) {
		window.wp.plugins.registerPlugin( 'checkflow-bumps', {
			render: Slot,
			scope: 'woocommerce-checkout'
		} );
	}
} )();
