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
	 * Family used for right-to-left text; DejaVu when the Arabic font is
	 * missing from the bundled library.
	 *
	 * @var string
	 */
	protected static $pdf_rtl_family = 'DejaVu';

	/**
	 * PDF being built, used to read the font's glyph coverage.
	 *
	 * @var \tFPDF|null
	 */
	protected static $pdf = null;

	/**
	 * Register shortcodes.
	 *
	 * @return void
	 */
	public static function boot() {
		add_shortcode( 'checkflow_invoice', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'checkflow_invoice_button', array( __CLASS__, 'button_shortcode' ) );
		add_action( 'admin_post_checkflow_invoice_pdf', array( __CLASS__, 'download_pdf' ) );
		add_action( 'admin_post_nopriv_checkflow_invoice_pdf', array( __CLASS__, 'download_pdf' ) );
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

				<?php $cf_invoice_rows = Checkflow_Fields::order_field_rows( $order ); ?>
				<?php if ( $cf_invoice_rows ) : ?>
					<div class="checkflow-invoice__fields">
						<span class="checkflow-invoice__label"><?php esc_html_e( 'Checkout fields', 'checkflow' ); ?></span>
						<?php foreach ( $cf_invoice_rows as $cf_invoice_row ) : ?>
							<div><strong><?php echo esc_html( $cf_invoice_row['label'] ); ?>:</strong> <?php echo esc_html( $cf_invoice_row['display'] ); ?></div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<?php if ( $note ) : ?>
					<p class="checkflow-invoice__note"><?php echo esc_html( $note ); ?></p>
				<?php endif; ?>

				<?php if ( $footer ) : ?>
					<footer class="checkflow-invoice__footer"><?php echo esc_html( $footer ); ?></footer>
				<?php endif; ?>
			</div>

			<?php if ( 'yes' === $atts['button'] ) : ?>
				<?php echo self::button_html( __( 'Download / print invoice', 'checkflow' ), '', $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Print button markup.
	 *
	 * @param string        $label Button label.
	 * @param string        $class Extra class.
	 * @param WC_Order|null $order Order for the server-side PDF link.
	 * @return string
	 */
	public static function button_html( $label, $class = '', $order = null ) {
		$html = '<p class="checkflow-invoice__actions"><button type="button" class="checkflow-btn checkflow-btn--primary checkflow-invoice__print ' . esc_attr( $class ) . '" data-checkflow-invoice-print>' .
			'<span class="dashicons dashicons-download" aria-hidden="true"></span> ' . esc_html( $label ) .
			'</button>';
		if ( $order ) {
			$html .= '<a class="checkflow-btn checkflow-btn--secondary checkflow-invoice__pdf" href="' . esc_url( self::pdf_url( $order ) ) . '">' .
				'<span class="dashicons dashicons-media-document" aria-hidden="true"></span> ' . esc_html__( 'Download PDF', 'checkflow' ) .
				'</a>';
		}
		return $html . '</p>';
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
		$order = self::order( $atts['order'] ? sanitize_text_field( $atts['order'] ) : '' );
		if ( ! $order ) {
			return '';
		}
		wp_enqueue_script( 'checkflow-invoice', CHECKFLOW_URL . 'assets/js/invoice.js', array(), CHECKFLOW_VERSION, true );
		return self::button_html( $atts['label'], $atts['class'], $order );
	}

	/**
	 * URL that generates the PDF for an order.
	 *
	 * The order key is the same secret WooCommerce uses for the thank-you and
	 * order-pay pages, so no extra login or nonce is needed for guests.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function pdf_url( $order ) {
		return add_query_arg(
			array(
				'action' => 'checkflow_invoice_pdf',
				'order'  => $order->get_id(),
				'key'    => $order->get_order_key(),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Stream an invoice PDF for the order in the request.
	 *
	 * @return void
	 */
	public static function download_pdf() {
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order    = $order_id ? wc_get_order( $order_id ) : null;

		if ( ! $order || ! self::can_view( $order, $key ) ) {
			wp_die(
				esc_html__( 'You do not have permission to view this invoice.', 'checkflow' ),
				'',
				array( 'response' => 403 )
			);
		}

		$pdf = self::pdf( $order );
		if ( is_wp_error( $pdf ) ) {
			wp_die( esc_html( $pdf->get_error_message() ), '', array( 'response' => 500 ) );
		}

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'invoice-' . $order->get_order_number() . '.pdf' ) . '"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF.
		exit;
	}

	/**
	 * Build a PDF invoice.
	 *
	 * tFPDF is bundled because it renders without GD or an HTML-to-PDF
	 * service; it only needs mbstring. The layout mirrors the shortcode
	 * invoice without depending on the active theme. Arabic and Persian text
	 * is shaped and reordered by Checkflow_PDF_Text and set in the bundled
	 * Vazirmatn font, because a left-to-right cell renderer cannot join or
	 * reverse those scripts on its own.
	 *
	 * @param WC_Order $order Order.
	 * @return string|WP_Error
	 */
	public static function pdf( $order ) {
		if ( ! is_a( $order, 'WC_Order' ) ) {
			return new WP_Error( 'checkflow_invoice_order', __( 'The order could not be found.', 'checkflow' ) );
		}

		$library = CHECKFLOW_DIR . 'includes/lib/tfpdf/';
		if ( ! file_exists( $library . 'tfpdf.php' ) || ! file_exists( $library . 'font/unifont/ttfonts.php' ) ) {
			return new WP_Error( 'checkflow_invoice_pdf', __( 'The PDF library is not available.', 'checkflow' ) );
		}
		require_once $library . 'font/unifont/ttfonts.php';
		require_once $library . 'tfpdf.php';
		if ( ! class_exists( 'tFPDF' ) ) {
			return new WP_Error( 'checkflow_invoice_pdf', __( 'The PDF library could not be loaded.', 'checkflow' ) );
		}
		if ( ! function_exists( 'mb_convert_encoding' ) ) {
			return new WP_Error( 'checkflow_invoice_pdf', __( 'The PDF library needs the mbstring PHP extension.', 'checkflow' ) );
		}

		$settings = checkflow_settings();
		$accent   = isset( $settings['invoice_accent'] ) && $settings['invoice_accent'] ? $settings['invoice_accent'] : '#0b5cff';
		$heading  = isset( $settings['invoice_heading'] ) && $settings['invoice_heading'] ? $settings['invoice_heading'] : __( 'Invoice', 'checkflow' );
		$note     = isset( $settings['invoice_note'] ) ? (string) $settings['invoice_note'] : '';
		$footer   = isset( $settings['invoice_footer'] ) ? (string) $settings['invoice_footer'] : '';
		$show_sku = ! empty( $settings['invoice_show_sku'] );
		$rgb      = self::pdf_color( $accent );

		try {
			$pdf = new \tFPDF( 'P', 'mm', 'A4' );
			self::$pdf = $pdf;
			$pdf->AddFont( 'DejaVu', '', 'DejaVuSans.ttf', true );
			$pdf->AddFont( 'DejaVu', 'B', 'DejaVuSans-Bold.ttf', true );
			self::$pdf_rtl_family = 'DejaVu';
			if ( file_exists( $library . 'font/unifont/Vazirmatn-Regular.ttf' ) && file_exists( $library . 'font/unifont/Vazirmatn-Bold.ttf' ) ) {
				$pdf->AddFont( 'Vazir', '', 'Vazirmatn-Regular.ttf', true );
				$pdf->AddFont( 'Vazir', 'B', 'Vazirmatn-Bold.ttf', true );
				self::$pdf_rtl_family = 'Vazir';
			}
			$pdf->SetMargins( 15, 15, 15 );
			$pdf->SetAutoPageBreak( true, 18 );
			$pdf->AddPage();

			$store = self::pdf_text( get_bloginfo( 'name' ) );
			$pdf->SetTextColor( 20, 24, 35 );
			self::pdf_font( $pdf, $store, 16, 'B' );
			$pdf->Cell( 125, 9, self::pdf_display( $store ), 0, 0, 'L' );
			$pdf->SetFont( 'DejaVu', '', 9 );
			$pdf->Cell( 55, 9, '#' . self::pdf_text( $order->get_order_number() ), 0, 1, 'R' );

			self::pdf_font( $pdf, $heading, 22, 'B' );
			$pdf->Cell( 0, 12, self::pdf_display( $heading ), 0, 1, 'L' );
			$pdf->SetDrawColor( $rgb[0], $rgb[1], $rgb[2] );
			$pdf->SetLineWidth( 0.8 );
			$pdf->Line( 15, $pdf->GetY(), 195, $pdf->GetY() );
			$pdf->Ln( 7 );

			$meta = array(
				array( __( 'Date', 'checkflow' ), wc_format_datetime( $order->get_date_created() ) ),
				array( __( 'Status', 'checkflow' ), wc_get_order_status_name( $order->get_status() ) ),
			);
			if ( $order->get_payment_method_title() ) {
				$meta[] = array( __( 'Payment', 'checkflow' ), $order->get_payment_method_title() );
			}
			$pdf->SetTextColor( 110, 118, 132 );
			foreach ( $meta as $column ) {
				$label = strtoupper( self::pdf_text( $column[0] ) );
				self::pdf_font( $pdf, $label, 7.5, 'B' );
				$pdf->Cell( 60, 4, self::pdf_display( $label ), 0, 0, 'L' );
			}
			$pdf->Ln( 4 );
			$pdf->SetTextColor( 20, 24, 35 );
			foreach ( $meta as $column ) {
				$value = self::pdf_cut( self::pdf_text( $column[1] ), 34 );
				self::pdf_font( $pdf, $value, 9 );
				$pdf->Cell( 60, 5, self::pdf_display( $value ), 0, 0, 'L' );
			}
			$pdf->Ln( 11 );

			$billing  = self::pdf_text( $order->get_formatted_billing_address() );
			$billing  = $billing ? $billing : self::pdf_text( $order->get_formatted_billing_full_name() );
			$billing .= $order->get_billing_email() ? "\n" . self::pdf_text( $order->get_billing_email() ) : '';
			$billing .= $order->get_billing_phone() ? "\n" . self::pdf_text( $order->get_billing_phone() ) : '';
			$shipping = self::pdf_text( $order->get_formatted_shipping_address() );

			$billed_label = strtoupper( __( 'Billed to', 'checkflow' ) );
			$pdf->SetTextColor( 110, 118, 132 );
			self::pdf_font( $pdf, $billed_label, 7.5, 'B' );
			$pdf->Cell( 85, 5, self::pdf_display( $billed_label ), 0, 0, 'L' );
			if ( $shipping ) {
				$ship_label = strtoupper( __( 'Ship to', 'checkflow' ) );
				self::pdf_font( $pdf, $ship_label, 7.5, 'B' );
				$pdf->SetX( 110 );
				$pdf->Cell( 85, 5, self::pdf_display( $ship_label ), 0, 0, 'L' );
			}
			$pdf->Ln( 5 );
			$pdf->SetTextColor( 20, 24, 35 );
			$parties_y = $pdf->GetY();
			self::pdf_block( $pdf, $billing, 85, 9, '', 5 );
			$billing_bottom = $pdf->GetY();
			if ( $shipping ) {
				$pdf->SetXY( 110, $parties_y );
				self::pdf_block( $pdf, $shipping, 85, 9, '', 5 );
				$billing_bottom = max( $billing_bottom, $pdf->GetY() );
			}
			$pdf->SetY( $billing_bottom + 8 );

			$pdf->SetFillColor( $rgb[0], $rgb[1], $rgb[2] );
			$pdf->SetTextColor( 255, 255, 255 );
			$widths = $show_sku ? array( 82, 25, 14, 29, 30 ) : array( 107, 14, 29, 30 );
			$labels = $show_sku
				? array( __( 'Item', 'checkflow' ), __( 'SKU', 'checkflow' ), __( 'Qty', 'checkflow' ), __( 'Price', 'checkflow' ), __( 'Total', 'checkflow' ) )
				: array( __( 'Item', 'checkflow' ), __( 'Qty', 'checkflow' ), __( 'Price', 'checkflow' ), __( 'Total', 'checkflow' ) );
			foreach ( $labels as $index => $label ) {
				self::pdf_font( $pdf, $label, 8, 'B' );
				$pdf->Cell( $widths[ $index ], 8, self::pdf_display( $label ), 0, 0, $index < ( $show_sku ? 2 : 1 ) ? 'L' : 'R', true );
			}
			$pdf->Ln( 8 );

			$pdf->SetDrawColor( 228, 231, 237 );
			$pdf->SetLineWidth( 0.2 );
			foreach ( $order->get_items() as $item ) {
				if ( $pdf->GetY() > 248 ) {
					$pdf->AddPage();
					$pdf->SetFillColor( $rgb[0], $rgb[1], $rgb[2] );
					$pdf->SetTextColor( 255, 255, 255 );
					foreach ( $labels as $index => $label ) {
						self::pdf_font( $pdf, $label, 8, 'B' );
						$pdf->Cell( $widths[ $index ], 8, self::pdf_display( $label ), 0, 0, $index < ( $show_sku ? 2 : 1 ) ? 'L' : 'R', true );
					}
					$pdf->Ln( 8 );
					$pdf->SetDrawColor( 228, 231, 237 );
				}

				$product = $item->get_product();
				$sku     = $product ? $product->get_sku() : '';
				$name    = self::pdf_cut( self::pdf_text( $item->get_name() ), $show_sku ? 36 : 52 );
				$qty     = max( 1, (int) $item->get_quantity() );
				$price   = (float) $item->get_subtotal() / $qty;
				$total   = (float) $item->get_total();

				$price_text = self::pdf_money( $price, $order );
				$total_text = self::pdf_money( $total, $order );
				self::pdf_font( $pdf, $name, 9 );
				$pdf->SetTextColor( 20, 24, 35 );
				$pdf->Cell( $widths[0], 7, self::pdf_display( $name ), 'B', 0, 'L' );
				$column = 1;
				if ( $show_sku ) {
					$sku = self::pdf_cut( self::pdf_text( $sku ), 12 );
					self::pdf_font( $pdf, $sku, 9 );
					$pdf->Cell( $widths[1], 7, self::pdf_display( $sku ), 'B', 0, 'L' );
					$column = 2;
				}
				$pdf->SetFont( 'DejaVu', '', 9 );
				$pdf->Cell( $widths[ $column ], 7, (string) $qty, 'B', 0, 'R' );
				self::pdf_font( $pdf, $price_text, 9 );
				$pdf->Cell( $widths[ $column + 1 ], 7, $price_text, 'B', 0, 'R' );
				self::pdf_font( $pdf, $total_text, 9 );
				$pdf->Cell( $widths[ $column + 2 ], 7, $total_text, 'B', 1, 'R' );

				$item_meta = str_replace( array( "\r", "\n" ), ' · ', self::pdf_text( wc_display_item_meta( $item, array( 'echo' => false ) ) ) );
				if ( $item_meta ) {
					$item_meta = self::pdf_cut( $item_meta, $show_sku ? 52 : 76 );
					self::pdf_font( $pdf, $item_meta, 7 );
					$pdf->SetTextColor( 110, 118, 132 );
					$pdf->Cell( $widths[0], 4, self::pdf_display( $item_meta ), 0, 1, 'L' );
				}
			}

			$pdf->Ln( 5 );
			$pdf->SetTextColor( 20, 24, 35 );
			$totals = array( array( __( 'Subtotal', 'checkflow' ), (float) $order->get_subtotal() ) );
			if ( (float) $order->get_discount_total() > 0 ) {
				$totals[] = array( __( 'Discount', 'checkflow' ), -1 * (float) $order->get_discount_total() );
			}
			foreach ( $order->get_shipping_methods() as $shipping_item ) {
				$totals[] = array( $shipping_item->get_name(), (float) $shipping_item->get_total() );
			}
			foreach ( $order->get_tax_totals() as $tax ) {
				$totals[] = array( $tax->label, (float) $tax->amount );
			}
			foreach ( $totals as $row ) {
				$label = self::pdf_cut( self::pdf_text( $row[0] ), 26 );
				$money = self::pdf_money( $row[1], $order );
				$pdf->SetX( 115 );
				self::pdf_font( $pdf, $label, 9 );
				$pdf->Cell( 45, 6, self::pdf_display( $label ), 0, 0, 'L' );
				self::pdf_font( $pdf, $money, 9 );
				$pdf->Cell( 35, 6, $money, 0, 1, 'R' );
			}
			$total_label = self::pdf_text( __( 'Total', 'checkflow' ) );
			$total_money = self::pdf_money( (float) $order->get_total(), $order );
			$pdf->SetX( 115 );
			$pdf->SetTextColor( $rgb[0], $rgb[1], $rgb[2] );
			self::pdf_font( $pdf, $total_label, 11, 'B' );
			$pdf->Cell( 45, 8, self::pdf_display( $total_label ), 0, 0, 'L' );
			self::pdf_font( $pdf, $total_money, 11, 'B' );
			$pdf->Cell( 35, 8, $total_money, 0, 1, 'R' );

			$cf_invoice_rows = Checkflow_Fields::order_field_rows( $order, true );
			if ( $cf_invoice_rows ) {
				$pdf->Ln( 6 );
				$pdf->SetTextColor( 110, 118, 132 );
				$fields_label = strtoupper( self::pdf_text( __( 'Checkout fields', 'checkflow' ) ) );
				self::pdf_font( $pdf, $fields_label, 7.5, 'B' );
				$pdf->Cell( 0, 5, self::pdf_display( $fields_label ), 0, 1, 'L' );
				$pdf->SetTextColor( 20, 24, 35 );
				foreach ( $cf_invoice_rows as $cf_invoice_row ) {
					$line = self::pdf_text( $cf_invoice_row['label'] . ': ' . $cf_invoice_row['display'] );
					self::pdf_font( $pdf, $line, 9 );
					self::pdf_block( $pdf, $line, 180, 9, '', 5 );
				}
			}

			if ( $note ) {
				$pdf->Ln( 7 );
				$pdf->SetTextColor( 60, 66, 80 );
				self::pdf_block( $pdf, $note, 180, 9, '', 5 );
			}
			if ( $footer ) {
				$pdf->Ln( 4 );
				$pdf->SetTextColor( 110, 118, 132 );
				self::pdf_block( $pdf, $footer, 180, 8, '', 4.5 );
			}

			return $pdf->Output( 'S' );
		} catch ( \Throwable $error ) {
			checkflow_log( 'Invoice PDF failed for order ' . $order->get_id() . ': ' . $error->getMessage(), 'error' );
			return new WP_Error( 'checkflow_invoice_pdf', __( 'The invoice PDF could not be generated.', 'checkflow' ) );
		}
	}

	/**
	 * Turn an accent colour into an RGB triplet.
	 *
	 * @param string $hex Hex colour.
	 * @return int[]
	 */
	protected static function pdf_color( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9a-f]{6}$/i', $hex ) ) {
			$hex = '0b5cff';
		}
		return array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
	}

	/**
	 * Set the font a string needs.
	 *
	 * Checkflow_PDF_Text only reorders text that contains Arabic, Persian or
	 * Hebrew, so only those strings are set in the wider bundled font.
	 *
	 * @param \tFPDF $pdf   PDF.
	 * @param string $text  Text about to be drawn.
	 * @param float  $size  Font size.
	 * @param string $style Font style.
	 * @return void
	 */
	protected static function pdf_font( $pdf, $text, $size, $style = '' ) {
		$family = ( 'DejaVu' !== self::$pdf_rtl_family && Checkflow_PDF_Text::is_rtl( $text ) ) ? self::$pdf_rtl_family : 'DejaVu';
		$pdf->SetFont( $family, $style, $size );
	}

	/**
	 * Shape and reorder a string for one PDF cell.
	 *
	 * @param string $value Text.
	 * @param int    $limit Character limit, 0 for none.
	 * @return string
	 */
	protected static function pdf_display( $value, $limit = 0 ) {
		$value = self::pdf_text( $value );
		if ( $limit ) {
			$value = self::pdf_cut( $value, $limit );
		}
		$support = self::pdf_support( self::pdf_family( $value ) );
		self::pdf_note_missing( $value, $support );
		return Checkflow_PDF_Text::display( $value, $support );
	}

	/**
	 * Family a string is drawn in.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	protected static function pdf_family( $text ) {
		return ( 'DejaVu' !== self::$pdf_rtl_family && Checkflow_PDF_Text::is_rtl( $text ) ) ? self::$pdf_rtl_family : 'DejaVu';
	}

	/**
	 * Whether a font can draw a codepoint.
	 *
	 * tFPDF keeps a two-byte width per codepoint and writes 0xFFFF for a
	 * character the font does not contain, which is also what makes an
	 * unprintable mark blow up the line width.
	 *
	 * @param string $family Font family.
	 * @return callable|null
	 */
	protected static function pdf_support( $family ) {
		static $cache = array();
		$key = strtolower( (string) $family );
		if ( array_key_exists( $key, $cache ) ) {
			return $cache[ $key ];
		}

		$widths = '';
		if ( self::$pdf ) {
			try {
				$property = new \ReflectionProperty( get_class( self::$pdf ), 'fonts' );
				$property->setAccessible( true );
				$fonts = $property->getValue( self::$pdf );
				if ( isset( $fonts[ $key ]['cw'] ) && is_string( $fonts[ $key ]['cw'] ) ) {
					$widths = $fonts[ $key ]['cw'];
				}
			} catch ( \Throwable $error ) {
				$widths = '';
			}
		}

		if ( '' === $widths ) {
			$cache[ $key ] = null;
			return null;
		}

		$cache[ $key ] = function ( $code ) use ( $widths ) {
			if ( $code > 0xFFFF ) {
				return false;
			}
			$offset = 2 * $code;
			if ( ! isset( $widths[ $offset ], $widths[ $offset + 1 ] ) ) {
				return false;
			}
			return 0xFFFF !== ( ( ord( $widths[ $offset ] ) << 8 ) + ord( $widths[ $offset + 1 ] ) );
		};

		return $cache[ $key ];
	}

	/**
	 * Note a PDF font gap once, so a store owner can see why a character
	 * printed as a question mark.
	 *
	 * @param string        $text    Text.
	 * @param callable|null $support Font coverage test.
	 * @return void
	 */
	protected static function pdf_note_missing( $text, $support ) {
		static $logged = array();
		$missing = Checkflow_PDF_Text::missing( $text, $support );
		if ( ! $missing ) {
			return;
		}
		$key = implode( ',', $missing );
		if ( isset( $logged[ $key ] ) ) {
			return;
		}
		$logged[ $key ] = true;
		checkflow_log( 'Invoice PDF: characters the PDF font cannot draw were printed as "?": ' . $key, 'warning' );
	}

	/**
	 * Draw a wrapped paragraph, right-aligned when it is right-to-left.
	 *
	 * @param \tFPDF $pdf         PDF.
	 * @param string $text        Text.
	 * @param float  $width       Column width.
	 * @param float  $size        Font size.
	 * @param string $style       Font style.
	 * @param float  $line_height Line height.
	 * @param string $align       Alignment for left-to-right text.
	 * @return void
	 */
	protected static function pdf_block( $pdf, $text, $width, $size, $style, $line_height, $align = 'L' ) {
		$text = self::pdf_text( $text );
		if ( '' === $text ) {
			return;
		}
		self::pdf_font( $pdf, $text, $size, $style );
		$support = self::pdf_support( self::pdf_family( $text ) );
		self::pdf_note_missing( $text, $support );
		$start = $pdf->GetX();
		$lines = Checkflow_PDF_Text::wrap( $text, array( $pdf, 'GetStringWidth' ), $width, $support );
		foreach ( $lines as $line ) {
			// Use the first strong character of each line as the base
			// direction. A Latin label with a Persian date stays left to
			// right, so the label does not split around the date.
			$rtl = 'rtl' === Checkflow_PDF_Text::direction( $line );
			// Cell() returns X to the left margin after every line, which would
			// pull a second column's second line under the first column.
			$pdf->SetX( $start );
			$pdf->Cell( $width, $line_height, Checkflow_PDF_Text::visual( $line, $rtl ? 'rtl' : 'ltr' ), 0, 1, $rtl ? 'R' : $align );
		}
	}

	/**
	 * Plain UTF-8 text for the PDF.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	protected static function pdf_text( $value ) {
		$value = preg_replace( '/<br\s*\/?>/i', "\n", (string) $value );
		$value = preg_replace( '/<\/(p|div|li|address|h[1-6])>/i', "\n", $value );
		// Keep the line breaks: an address is read line by line, and the RTL
		// wrapper needs them to order each line on its own.
		$value = wp_strip_all_tags( $value, false );
		$value = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
		$value = preg_replace( '/[^\S\n]+/u', ' ', $value );
		$value = preg_replace( '/\n\s*\n+/', "\n", $value );
		return trim( $value );
	}

	/**
	 * Truncate text to a character count.
	 *
	 * @param string $value Value.
	 * @param int    $limit Limit.
	 * @return string
	 */
	protected static function pdf_cut( $value, $limit ) {
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $value, 'UTF-8' ) > $limit ) {
			return mb_substr( $value, 0, max( 1, $limit - 1 ), 'UTF-8' ) . '…';
		}
		return $value;
	}

	/**
	 * Format an amount in the order currency.
	 *
	 * @param float    $amount Amount.
	 * @param WC_Order $order  Order.
	 * @return string
	 */
	protected static function pdf_money( $amount, $order ) {
		$currency = $order->get_currency();
		$formatted = self::pdf_text( wc_price( $amount, array( 'currency' => $currency ) ) );
		// DejaVu Sans has no glyph for some currency signs (rial, dirham,
		// rupee, ...), which would print as a box. Fall back to the ISO code
		// so every amount stays readable.
		$unsupported = array( 'IRR', 'IRT', 'AFN', 'AED', 'SAR', 'QAR', 'KWD', 'BHD', 'OMR', 'JOD', 'IQD', 'LBP', 'SYP', 'YER', 'EGP', 'PKR', 'INR', 'BDT', 'LKR', 'NPR' );
		if ( in_array( $currency, $unsupported, true ) || preg_match( '/[^\x{0000}-\x{00FF}\x{20AC}\x{00A3}\x{00A5}]/u', $formatted ) ) {
			$formatted = number_format( (float) $amount, wc_get_price_decimals(), wc_get_price_decimal_separator(), wc_get_price_thousand_separator() ) . ' ' . $currency;
		}
		return self::pdf_display( $formatted );
	}
}
