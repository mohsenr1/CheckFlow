<?php
/**
 * Printable invoice shortcode and button.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders a theme-independent invoice for the current order.
 *
 * Place [checkflow_invoice] on a thank-you or order-received step. The invoice
 * reads its look from Checkflow → Settings → Invoice, so the same shortcode
 * works on any page builder without touching HTML.
 */
class Checkflow_Invoice {

	/**
	 * Register shortcodes.
	 *
	 * @return void
	 */
	public static function boot() {
		add_shortcode( 'checkflow_invoice', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'checkflow_invoice_button', array( __CLASS__, 'button_shortcode' ) );
	}

	/**
	 * Resolve an order from the shortcode, the URL or the current step.
	 *
	 * @param string $reference Order id, or "latest".
	 * @return WC_Order|null
	 */
	public static function order( $reference = '' ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = null;

		if ( 'latest' === $reference ) {
			$orders = wc_get_orders(
				array(
					'limit'   => 1,
					'orderby' => 'date',
					'order'   => 'DESC',
					'status'  => array_keys( wc_get_order_statuses() ),
				)
			);
			$order = $orders ? $orders[0] : null;
		} elseif ( $reference ) {
			$order = wc_get_order( absint( $reference ) );
		}

		if ( ! $order ) {
			$order = Checkflow_Steps::order_for_step( Checkflow_Resolver::step() );
		}

		if ( ! $order ) {
			foreach ( array( 'cf_order', 'order-received', 'order_id' ) as $param ) {
				if ( empty( $_GET[ $param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					continue;
				}
				$candidate = wc_get_order( absint( $_GET[ $param ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( ! $candidate ) {
					continue;
				}
				$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( self::can_view( $candidate, $key ) ) {
					$order = $candidate;
					break;
				}
			}
		}

		if ( ! $order || ! self::can_view( $order ) ) {
			return null;
		}

		return $order;
	}

	/**
	 * Whether the current visitor may see this order.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Order key from the URL.
	 * @return bool
	 */
	public static function can_view( $order, $key = '' ) {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return false;
		}
		$key = $key ? $key : ( isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $key && hash_equals( $order->get_order_key(), $key ) ) {
			return true;
		}
		$customer = get_current_user_id();
		return $customer && (int) $order->get_customer_id() === $customer;
	}

	/**
	 * [checkflow_invoice]
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'order'  => '',
				'title'  => '',
				'note'   => null,
				'button' => 'yes',
				'sku'    => '',
				'class'  => '',
			),
			$atts,
			'checkflow_invoice'
		);

		$order = self::order( $atts['order'] ? sanitize_text_field( $atts['order'] ) : '' );
		if ( ! $order ) {
			return '';
		}

		$settings = checkflow_settings();
		$accent   = isset( $settings['invoice_accent'] ) && $settings['invoice_accent'] ? $settings['invoice_accent'] : '#0b5cff';
		$heading  = $atts['title'] ? $atts['title'] : ( isset( $settings['invoice_heading'] ) && $settings['invoice_heading'] ? $settings['invoice_heading'] : __( 'Invoice', 'checkflow' ) );
		$note     = null === $atts['note'] ? ( isset( $settings['invoice_note'] ) ? (string) $settings['invoice_note'] : '' ) : (string) $atts['note'];
		$footer   = isset( $settings['invoice_footer'] ) ? (string) $settings['invoice_footer'] : '';
		$show_sku = '' === $atts['sku'] ? ! empty( $settings['invoice_show_sku'] ) : ! empty( $atts['sku'] );
		$logo     = ! empty( $settings['invoice_show_logo'] ) ? get_custom_logo() : '';

		wp_enqueue_script( 'checkflow-invoice', CHECKFLOW_URL . 'assets/js/invoice.js', array(), CHECKFLOW_VERSION, true );

		$order_number = $order->get_order_number();
		$billing      = $order->get_formatted_billing_address();
		$shipping     = $order->get_formatted_shipping_address();
		$email        = $order->get_billing_email();
		$phone        = $order->get_billing_phone();
		$date         = wc_format_datetime( $order->get_date_created() );
		$payment      = $order->get_payment_method_title();
		$status       = wc_get_order_status_name( $order->get_status() );

		ob_start();
		?>
		<div class="checkflow-invoice <?php echo esc_attr( $atts['class'] ); ?>" style="--checkflow-invoice-accent:<?php echo esc_attr( $accent ); ?>">
			<div class="checkflow-invoice__sheet">
				<header class="checkflow-invoice__head">
					<div class="checkflow-invoice__brand">
						<?php if ( $logo ) : ?>
							<div class="checkflow-invoice__logo"><?php echo wp_kses_post( $logo ); ?></div>
						<?php else : ?>
							<strong class="checkflow-invoice__store"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></strong>
						<?php endif; ?>
						<?php if ( $logo ) : ?>
							<span class="checkflow-invoice__store"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></span>
						<?php endif; ?>
					</div>
					<div class="checkflow-invoice__title">
						<h2><?php echo esc_html( $heading ); ?></h2>
						<p class="checkflow-invoice__number">
							<span><?php esc_html_e( 'Order', 'checkflow' ); ?></span>
							<strong>#<?php echo esc_html( $order_number ); ?></strong>
						</p>
					</div>
				</header>

				<div class="checkflow-invoice__meta">
					<div>
						<span class="checkflow-invoice__label"><?php esc_html_e( 'Date', 'checkflow' ); ?></span>
						<?php echo esc_html( $date ); ?>
					</div>
					<div>
						<span class="checkflow-invoice__label"><?php esc_html_e( 'Status', 'checkflow' ); ?></span>
						<?php echo esc_html( $status ); ?>
					</div>
					<?php if ( $payment ) : ?>
						<div>
							<span class="checkflow-invoice__label"><?php esc_html_e( 'Payment', 'checkflow' ); ?></span>
							<?php echo esc_html( $payment ); ?>
						</div>
					<?php endif; ?>
				</div>

				<div class="checkflow-invoice__parties">
					<div>
						<span class="checkflow-invoice__label"><?php esc_html_e( 'Billed to', 'checkflow' ); ?></span>
						<address>
							<?php echo wp_kses_post( $billing ? $billing : $order->get_formatted_billing_full_name() ); ?>
							<?php if ( $email ) : ?><br><a href="mailto:<?php echo esc_attr( $email ); ?>"><?php echo esc_html( $email ); ?></a><?php endif; ?>
							<?php if ( $phone ) : ?><br><span dir="ltr"><?php echo esc_html( $phone ); ?></span><?php endif; ?>
						</address>
					</div>
					<?php if ( $shipping && $shipping !== $billing ) : ?>
						<div>
							<span class="checkflow-invoice__label"><?php esc_html_e( 'Ship to', 'checkflow' ); ?></span>
							<address><?php echo wp_kses_post( $shipping ); ?></address>
						</div>
					<?php endif; ?>
				</div>

				<table class="checkflow-invoice__items">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Item', 'checkflow' ); ?></th>
							<?php if ( $show_sku ) : ?><th scope="col"><?php esc_html_e( 'SKU', 'checkflow' ); ?></th><?php endif; ?>
							<th scope="col" class="checkflow-invoice__num"><?php esc_html_e( 'Qty', 'checkflow' ); ?></th>
							<th scope="col" class="checkflow-invoice__num"><?php esc_html_e( 'Price', 'checkflow' ); ?></th>
							<th scope="col" class="checkflow-invoice__num"><?php esc_html_e( 'Total', 'checkflow' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $order->get_items() as $item ) : ?>
							<?php
							$product = $item->get_product();
							$sku     = $product ? $product->get_sku() : '';
							?>
							<tr>
								<td>
									<strong><?php echo esc_html( $item->get_name() ); ?></strong>
									<?php
									$meta = wc_display_item_meta( $item, array( 'echo' => false, 'before' => '<div class="checkflow-invoice__item-meta">', 'after' => '</div>' ) );
									echo wp_kses_post( $meta );
									?>
								</td>
								<?php if ( $show_sku ) : ?><td><?php echo esc_html( $sku ); ?></td><?php endif; ?>
								<td class="checkflow-invoice__num"><?php echo esc_html( (string) $item->get_quantity() ); ?></td>
								<td class="checkflow-invoice__num"><?php echo wp_kses_post( wc_price( $item->get_subtotal() / max( 1, $item->get_quantity() ), array( 'currency' => $order->get_currency() ) ) ); ?></td>
								<td class="checkflow-invoice__num"><?php echo wp_kses_post( wc_price( $item->get_total(), array( 'currency' => $order->get_currency() ) ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<div class="checkflow-invoice__totals">
					<table>
						<tr>
							<th scope="row"><?php esc_html_e( 'Subtotal', 'checkflow' ); ?></th>
							<td><?php echo wp_kses_post( $order->get_subtotal_to_display() ); ?></td>
						</tr>
						<?php if ( (float) $order->get_discount_total() > 0 ) : ?>
							<tr>
								<th scope="row"><?php esc_html_e( 'Discount', 'checkflow' ); ?></th>
								<td>&minus;<?php echo wp_kses_post( wc_price( $order->get_discount_total(), array( 'currency' => $order->get_currency() ) ) ); ?></td>
							</tr>
						<?php endif; ?>
						<?php foreach ( $order->get_shipping_methods() as $shipping_item ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $shipping_item->get_name() ); ?></th>
								<td><?php echo wp_kses_post( wc_price( $shipping_item->get_total(), array( 'currency' => $order->get_currency() ) ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						<?php foreach ( $order->get_tax_totals() as $tax ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $tax->label ); ?></th>
								<td><?php echo wp_kses_post( $tax->formatted_amount ); ?></td>
							</tr>
						<?php endforeach; ?>
						<tr class="checkflow-invoice__grand">
							<th scope="row"><?php esc_html_e( 'Total', 'checkflow' ); ?></th>
							<td><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></td>
						</tr>
					</table>
				</div>

				<?php if ( $note ) : ?>
					<p class="checkflow-invoice__note"><?php echo esc_html( $note ); ?></p>
				<?php endif; ?>

				<?php if ( $footer ) : ?>
					<footer class="checkflow-invoice__footer"><?php echo esc_html( $footer ); ?></footer>
				<?php endif; ?>
			</div>

			<?php if ( 'yes' === $atts['button'] ) : ?>
				<?php echo self::button_html( __( 'Download / print invoice', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Print button markup.
	 *
	 * @param string $label Button label.
	 * @param string $class Extra class.
	 * @return string
	 */
	public static function button_html( $label, $class = '' ) {
		return '<p class="checkflow-invoice__actions"><button type="button" class="checkflow-btn checkflow-btn--primary checkflow-invoice__print ' . esc_attr( $class ) . '" data-checkflow-invoice-print>' .
			'<span class="dashicons dashicons-download" aria-hidden="true"></span> ' . esc_html( $label ) .
			'</button></p>';
	}

	/**
	 * [checkflow_invoice_button]
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function button_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'label' => __( 'Download invoice', 'checkflow' ),
				'order' => '',
				'class' => '',
			),
			$atts,
			'checkflow_invoice_button'
		);
		if ( ! self::order( $atts['order'] ? sanitize_text_field( $atts['order'] ) : '' ) ) {
			return '';
		}
		wp_enqueue_script( 'checkflow-invoice', CHECKFLOW_URL . 'assets/js/invoice.js', array(), CHECKFLOW_VERSION, true );
		return self::button_html( $atts['label'], $atts['class'] );
	}
}
