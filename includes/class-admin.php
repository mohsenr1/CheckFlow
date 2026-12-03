<?php
/**
 * Admin screens: funnels, stats, settings.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI and form handlers.
 */
class Checkflow_Admin {

	/** @var Checkflow_Step[] Steps of the funnel being edited. */
	protected static $editor_steps = array();

	/** @var array<string,array> Condition sources grouped for the picker. */
	protected static $source_catalogue = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_checkflow_save_funnel', array( __CLASS__, 'save_funnel' ) );
		add_action( 'admin_post_checkflow_delete_funnel', array( __CLASS__, 'delete_funnel' ) );
		add_action( 'admin_post_checkflow_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_checkflow_repair_revenue', array( __CLASS__, 'repair_revenue' ) );
		add_action( 'admin_post_checkflow_export_funnel', array( __CLASS__, 'export_funnel' ) );
		add_action( 'admin_post_checkflow_import_funnel', array( __CLASS__, 'import_funnel' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Admin menu.
	 *
	 * @return void
	 */
	public static function menu() {
		add_menu_page(
			__( 'Checkflow', 'checkflow' ),
			__( 'Checkflow', 'checkflow' ),
			'manage_woocommerce',
			'checkflow',
			array( __CLASS__, 'screen_funnels' ),
			'dashicons-networking',
			56
		);
		add_submenu_page( 'checkflow', __( 'Funnels', 'checkflow' ), __( 'Funnels', 'checkflow' ), 'manage_woocommerce', 'checkflow', array( __CLASS__, 'screen_funnels' ) );
		add_submenu_page( 'checkflow', __( 'Statistics', 'checkflow' ), __( 'Statistics', 'checkflow' ), 'manage_woocommerce', 'checkflow-stats', array( __CLASS__, 'screen_stats' ) );
		add_submenu_page( 'checkflow', __( 'Settings', 'checkflow' ), __( 'Settings', 'checkflow' ), 'manage_woocommerce', 'checkflow-settings', array( __CLASS__, 'screen_settings' ) );
		add_submenu_page( 'checkflow', __( 'Health', 'checkflow' ), __( 'Health', 'checkflow' ), 'manage_woocommerce', 'checkflow-health', array( __CLASS__, 'screen_health' ) );
	}

	/**
	 * Admin assets.
	 *
	 * @param string $hook Current screen.
	 * @return void
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'checkflow' ) ) {
			return;
		}
		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style( 'checkflow-admin', CHECKFLOW_URL . 'assets/css/admin.css', array(), CHECKFLOW_VERSION );
		wp_enqueue_script( 'checkflow-admin', CHECKFLOW_URL . 'assets/js/admin.js', array(), CHECKFLOW_VERSION, true );
		wp_enqueue_script( 'checkflow-flow', CHECKFLOW_URL . 'assets/js/flow.js', array( 'checkflow-admin' ), CHECKFLOW_VERSION, true );
		wp_localize_script(
			'checkflow-admin',
			'CheckflowAdmin',
			array(
				'confirmDelete' => __( 'Delete this funnel and all of its steps?', 'checkflow' ),
			)
		);
		wp_localize_script(
			'checkflow-flow',
			'CheckflowFlow',
			array(
				'i18n' => array(
					'empty'      => __( 'Add a step to start drawing the journey.', 'checkflow' ),
					'removeLink' => __( 'Remove this link?', 'checkflow' ),
					'linked'     => __( 'Linked. Save the funnel to keep it.', 'checkflow' ),
					'branch'     => __( 'Branch', 'checkflow' ),
					'next'       => __( 'Next', 'checkflow' ),
					'entry'      => __( 'Entry', 'checkflow' ),
					'skip'       => __( 'Skip', 'checkflow' ),
				),
			)
		);
	}

	/**
	 * Funnel list / editor router.
	 *
	 * @return void
	 */
	public static function screen_funnels() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::notice();
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'edit' === $view ) {
			self::screen_editor();
			return;
		}
		$funnels = Checkflow_Repository::all();
		?>
		<div class="wrap checkflow-admin">
			<h1 class="checkflow-title">
				<span class="dashicons dashicons-networking" aria-hidden="true"></span>
				<?php esc_html_e( 'Checkout funnels', 'checkflow' ); ?>
				<a href="<?php echo esc_url( checkflow_admin_url( array( 'view' => 'edit' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add funnel', 'checkflow' ); ?></a>
			</h1>
			<p class="description"><?php esc_html_e( 'A funnel is a journey: cart → checkout → thank you, with optional offer steps. Assign any page built with any builder to a step, or let Checkflow render it.', 'checkflow' ); ?></p>

			<?php if ( empty( $funnels ) ) : ?>
				<div class="checkflow-empty">
					<span class="dashicons dashicons-plus-alt" aria-hidden="true"></span>
					<p><?php esc_html_e( 'No funnels yet. Create your first one to take over checkout.', 'checkflow' ); ?></p>
				</div>
			<?php else : ?>
				<table class="widefat striped checkflow-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Funnel', 'checkflow' ); ?></th>
							<th><?php esc_html_e( 'Steps', 'checkflow' ); ?></th>
							<th><?php esc_html_e( 'Status', 'checkflow' ); ?></th>
							<th><?php esc_html_e( 'Priority', 'checkflow' ); ?></th>
							<th><?php esc_html_e( 'Preview', 'checkflow' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $funnels as $funnel ) : ?>
						<tr>
							<td>
								<strong><a href="<?php echo esc_url( checkflow_admin_url( array( 'view' => 'edit', 'id' => $funnel->id ) ) ); ?>"><?php echo esc_html( $funnel->name ); ?></a></strong>
								<div class="row-actions"><span class="checkflow-mono">/<?php echo esc_html( $funnel->slug ); ?></span></div>
							</td>
							<td><?php echo esc_html( implode( ' → ', array_map( function ( $step ) { return $step->title ? $step->title : $step->key; }, array_values( $funnel->steps ) ) ) ); ?></td>
							<td><span class="checkflow-pill checkflow-pill--<?php echo esc_attr( $funnel->status ); ?>"><?php echo esc_html( $funnel->status ); ?></span></td>
							<td><?php echo esc_html( (string) $funnel->priority ); ?></td>
							<td><a class="button button-small" target="_blank" rel="noopener" href="<?php echo esc_url( $funnel->url() ); ?>"><?php esc_html_e( 'Open', 'checkflow' ); ?></a></td>
							<td>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-inline-form" onsubmit="return confirm(CheckflowAdmin.confirmDelete);">
									<?php wp_nonce_field( 'checkflow_delete_funnel_' . $funnel->id ); ?>
									<input type="hidden" name="action" value="checkflow_delete_funnel">
									<input type="hidden" name="id" value="<?php echo esc_attr( (string) $funnel->id ); ?>">
									<button class="button-link checkflow-danger" type="submit"><?php esc_html_e( 'Delete', 'checkflow' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<div class="checkflow-card">
				<h2><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Import a funnel', 'checkflow' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
					<?php wp_nonce_field( 'checkflow_import_funnel' ); ?>
					<input type="hidden" name="action" value="checkflow_import_funnel">
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Export file (.json)', 'checkflow' ); ?>
							<input type="file" name="checkflow_file" accept="application/json,.json">
						</label>
						<label><?php esc_html_e( 'Starter template', 'checkflow' ); ?>
							<select name="checkflow_template">
								<option value=""><?php esc_html_e( 'Choose…', 'checkflow' ); ?></option>
								<?php foreach ( Checkflow_Portability::templates() as $template_id => $template ) : ?>
									<option value="<?php echo esc_attr( $template_id ); ?>"><?php echo esc_html( $template['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
					</div>
					<label class="checkflow-textarea"><?php esc_html_e( '…or paste the JSON', 'checkflow' ); ?>
						<textarea name="checkflow_json" rows="4" class="checkflow-mono" placeholder='{"format":1,"funnel":{…},"steps":[…]}'></textarea>
					</label>
					<p class="checkflow-submit"><button class="button button-primary" type="submit"><?php esc_html_e( 'Import as a new draft funnel', 'checkflow' ); ?></button></p>
					<p class="description"><?php esc_html_e( 'An import always creates a new funnel and never takes the checkout override, so it cannot disturb the funnel that is live now. Steps keep their keys and settings; a page that does not exist in this store is dropped and that step falls back to Checkflow’s own rendering.', 'checkflow' ); ?></p>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Funnel editor.
	 *
	 * @return void
	 */
	protected static function screen_editor() {
		$id     = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$funnel = $id ? Checkflow_Repository::get( $id ) : null;
		$auth   = $funnel ? Checkflow_Auth::config( $funnel ) : Checkflow_Auth::config( new Checkflow_Funnel() );
		$steps  = $funnel ? array_values( $funnel->steps ) : array();
		$keys   = $funnel ? array_keys( $funnel->steps ) : array();

		self::$editor_steps     = $steps;
		self::$source_catalogue = self::build_source_catalogue( $steps );
		?>
		<div class="wrap checkflow-admin">
			<h1 class="checkflow-title">
				<span class="dashicons dashicons-randomize" aria-hidden="true"></span>
				<?php echo $funnel ? esc_html( $funnel->name ) : esc_html__( 'New funnel', 'checkflow' ); ?>
			</h1>
			<a href="<?php echo esc_url( checkflow_admin_url() ); ?>" class="checkflow-back">&larr; <?php esc_html_e( 'All funnels', 'checkflow' ); ?></a>
			<?php if ( $funnel ) : ?>
				<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=checkflow_export_funnel&id=' . (int) $funnel->id ), 'checkflow_export_funnel_' . (int) $funnel->id ) ); ?>" class="button checkflow-export"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Export JSON', 'checkflow' ); ?></a>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-editor" id="checkflow-editor">
				<?php wp_nonce_field( 'checkflow_save_funnel' ); ?>
				<input type="hidden" name="action" value="checkflow_save_funnel">
				<input type="hidden" name="funnel_id" value="<?php echo esc_attr( (string) ( $funnel ? $funnel->id : 0 ) ); ?>">

				<div class="checkflow-card">
					<h2><?php esc_html_e( 'Funnel', 'checkflow' ); ?></h2>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Name', 'checkflow' ); ?>
							<input type="text" name="name" value="<?php echo esc_attr( $funnel ? $funnel->name : '' ); ?>" required>
						</label>
						<label><?php esc_html_e( 'Slug', 'checkflow' ); ?>
							<input type="text" name="slug" value="<?php echo esc_attr( $funnel ? $funnel->slug : '' ); ?>" placeholder="main">
						</label>
						<label><?php esc_html_e( 'Status', 'checkflow' ); ?>
							<select name="status">
								<?php foreach ( array( 'active', 'draft', 'archived' ) as $status ) : ?>
									<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $funnel ? $funnel->status : 'active', $status ); ?>><?php echo esc_html( ucfirst( $status ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label><?php esc_html_e( 'Priority', 'checkflow' ); ?>
							<input type="number" name="priority" value="<?php echo esc_attr( (string) ( $funnel ? $funnel->priority : 10 ) ); ?>">
						</label>
						<label><?php esc_html_e( 'Entry step', 'checkflow' ); ?>
							<?php echo self::step_select( 'entry_step', (string) ( $funnel ? $funnel->setting( 'entry_step', '' ) : 'cart' ), __( '— First step —', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</label>
					</div>
					<datalist id="checkflow-step-keys">
						<?php foreach ( $keys as $key ) : ?><option value="<?php echo esc_attr( $key ); ?>"></option><?php endforeach; ?>
					</datalist>
					<datalist id="checkflow-source-keys">
						<?php foreach ( array_keys( Checkflow_Conditions::sources() ) as $source_key ) : ?><option value="<?php echo esc_attr( $source_key ); ?>"></option><?php endforeach; ?>
						<option value="data.email"></option>
						<option value="data.plan"></option>
						<option value="data.company"></option>
						<option value="billing_company"></option>
						<option value="billing_state"></option>
					</datalist>
					<datalist id="checkflow-target-keys">
						<?php foreach ( array_merge( array_keys( Checkflow_Rules::gateway_choices() ), array_keys( Checkflow_Rules::shipping_choices() ) ) as $target_key ) : ?><option value="<?php echo esc_attr( $target_key ); ?>"></option><?php endforeach; ?>
					</datalist>
					<div class="checkflow-switches">
						<label class="checkflow-switch"><input type="checkbox" name="settings[override_checkout]" value="1" <?php checked( $funnel ? $funnel->setting( 'override_checkout', 0 ) : 0 ); ?>><span></span><?php esc_html_e( 'Replace the WooCommerce checkout page with this funnel', 'checkflow' ); ?></label>
						<p class="description"><?php esc_html_e( 'One funnel at a time can replace checkout. Saving this takes the override away from any other funnel, and its checkout step then lives at the native /checkout/ URL instead of the funnel slug. Uncheck to restore the WooCommerce checkout.', 'checkflow' ); ?></p>
						<label class="checkflow-switch"><input type="checkbox" name="settings[override_cart]" value="1" <?php checked( $funnel ? $funnel->setting( 'override_cart', 0 ) : 0 ); ?>><span></span><?php esc_html_e( 'Replace the WooCommerce cart page too', 'checkflow' ); ?></label>
						<label class="checkflow-switch"><input type="checkbox" name="settings[progress]" value="1" <?php checked( $funnel ? $funnel->setting( 'progress', 1 ) : 1 ); ?>><span></span><?php esc_html_e( 'Show the journey progress bar', 'checkflow' ); ?></label>
					</div>
				</div>

				<div class="checkflow-card">
					<h2><span class="dashicons dashicons-lock" aria-hidden="true"></span> <?php esc_html_e( 'Login wall & identity', 'checkflow' ); ?></h2>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Gate mode', 'checkflow' ); ?>
							<select name="auth[mode]">
								<option value="guest" <?php selected( $auth['mode'], 'guest' ); ?>><?php esc_html_e( 'Guest checkout allowed', 'checkflow' ); ?></option>
								<option value="optional" <?php selected( $auth['mode'], 'optional' ); ?>><?php esc_html_e( 'Login offered, not required', 'checkflow' ); ?></option>
								<option value="required" <?php selected( $auth['mode'], 'required' ); ?>><?php esc_html_e( 'Require login before checkout', 'checkflow' ); ?></option>
							</select>
						</label>
						<label><?php esc_html_e( 'Email policy', 'checkflow' ); ?>
							<select name="auth[email_policy]">
								<option value="optional" <?php selected( $auth['email_policy'], 'optional' ); ?>><?php esc_html_e( 'Email allowed', 'checkflow' ); ?></option>
								<option value="discouraged" <?php selected( $auth['email_policy'], 'discouraged' ); ?>><?php esc_html_e( 'Hide email field, synthesize one', 'checkflow' ); ?></option>
							</select>
						</label>
					</div>
					<p class="checkflow-label"><?php esc_html_e( 'Sign-in methods', 'checkflow' ); ?></p>
					<div class="checkflow-providers">
						<?php foreach ( Checkflow_Auth::providers() as $key => $provider ) : ?>
							<label class="checkflow-provider">
								<input type="checkbox" name="auth[providers][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $auth['providers'], true ) ); ?>>
								<span class="dashicons <?php echo esc_attr( $provider['icon'] ); ?>" aria-hidden="true"></span>
								<strong><?php echo esc_html( $provider['label'] ); ?></strong>
								<small><?php echo esc_html( $provider['desc'] ); ?></small>
							</label>
						<?php endforeach; ?>
					</div>
					<label class="checkflow-switch"><input type="checkbox" name="auth[require_verified_phone]" value="1" <?php checked( ! empty( $auth['require_verified_phone'] ) ); ?>><span></span><?php esc_html_e( 'Require a verified phone number (not just any account)', 'checkflow' ); ?></label>
					<p class="description"><?php esc_html_e( 'SMS and token credentials are configured under Checkflow → Settings.', 'checkflow' ); ?></p>
				</div>

				<?php
				$flow_layout = $funnel && ! empty( $funnel->settings['flow_layout'] ) && is_array( $funnel->settings['flow_layout'] ) ? $funnel->settings['flow_layout'] : array();
				?>
				<div class="checkflow-card checkflow-flow-card">
					<div class="checkflow-flow__head">
						<h2><span class="dashicons dashicons-share-alt2" aria-hidden="true"></span> <?php esc_html_e( 'Flow', 'checkflow' ); ?></h2>
						<div class="checkflow-flow__tools">
							<button type="button" class="button" data-flow-action="layout"><?php esc_html_e( 'Auto-arrange', 'checkflow' ); ?></button>
							<button type="button" class="button" data-flow-action="add"><?php esc_html_e( 'Add step', 'checkflow' ); ?></button>
							<span class="description"><?php esc_html_e( 'Drag a step to move it. Drag from its dot onto another step to change what comes next. Double-click a link to remove it. Keyboard: focus a step and press Enter, then Enter again on the step that follows; Delete removes its link. Each step’s “Next step” field does the same thing.', 'checkflow' ); ?></span>
						</div>
					</div>
					<div class="checkflow-flow" id="checkflow-flow" tabindex="0" role="application" aria-label="<?php esc_attr_e( 'Funnel flow diagram', 'checkflow' ); ?>"></div>
					<input type="hidden" name="flow_layout" id="checkflow-flow-layout" value="<?php echo esc_attr( (string) wp_json_encode( (object) $flow_layout ) ); ?>">
				</div>

				<div class="checkflow-steps-head">
					<h2><?php esc_html_e( 'Journey steps', 'checkflow' ); ?></h2>
					<button type="button" class="button" id="checkflow-add-step"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add step', 'checkflow' ); ?></button>
				</div>

				<div id="checkflow-steps">
					<?php
					$index = 0;
					foreach ( $steps as $step ) {
						self::step_card( $index, $step, $keys );
						$index++;
					}
					?>
				</div>

				<div class="checkflow-hidden-template" aria-hidden="true">
					<?php self::step_card( '__i__', null, $keys ); ?>
				</div>

				<p class="checkflow-submit">
					<button type="submit" class="button button-primary button-hero"><span class="dashicons dashicons-saved" aria-hidden="true"></span> <?php esc_html_e( 'Save funnel', 'checkflow' ); ?></button>
					<span class="description"><?php esc_html_e( 'Drag the step handles to reorder the journey, then save. Steps save in the order shown.', 'checkflow' ); ?></span>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Everything a condition can test, grouped for the picker.
	 *
	 * The first groups are the answers the funnel itself collects, labelled
	 * with the step that collects them, so authors pick a field by name instead
	 * of remembering its machine key. Built-in sources (cart, customer, geo,
	 * request, time, order) follow.
	 *
	 * @param Checkflow_Step[] $steps Funnel steps.
	 * @return array
	 */
	protected static function build_source_catalogue( $steps ) {
		$groups = array();
		$add    = function ( $group, $group_label, $source, $label, $type = 'text', $options = array() ) use ( &$groups ) {
			if ( ! isset( $groups[ $group ] ) ) {
				$groups[ $group ] = array( 'label' => $group_label, 'sources' => array() );
			}
			$groups[ $group ]['sources'][ $source ] = array( 'label' => $label, 'type' => $type, 'options' => $options );
		};

		foreach ( $steps as $step ) {
			$fields = isset( $step->settings['form_fields'] ) && is_array( $step->settings['form_fields'] ) ? $step->settings['form_fields'] : array();
			foreach ( $fields as $field ) {
				$name = isset( $field['name'] ) ? sanitize_key( (string) $field['name'] ) : '';
				if ( ! $name ) {
					continue;
				}
				$options = array();
				if ( ! empty( $field['options'] ) && is_string( $field['options'] ) ) {
					foreach ( preg_split( '/\r\n|\r|\n/', $field['options'] ) as $line ) {
						$line = trim( $line );
						if ( '' === $line ) {
							continue;
						}
						$parts = array_map( 'trim', explode( '|', $line ) );
						$options[ isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : $parts[0] ] = $parts[0];
					}
				}
				$label = isset( $field['label'] ) && '' !== (string) $field['label'] ? (string) $field['label'] : $name;
				$add(
					'step:' . $step->key,
					/* translators: %s step title */
					sprintf( __( 'Answers · %s', 'checkflow' ), $step->title ? $step->title : $step->key ),
					'data.' . $name,
					$label,
					isset( $field['type'] ) ? (string) $field['type'] : 'text',
					$options
				);
			}
		}

		$countries = array();
		if ( function_exists( 'WC' ) && WC()->countries ) {
			$countries = (array) WC()->countries->get_countries();
		}
		foreach ( Checkflow_Fields::known_fields() as $key => $label ) {
			$options = in_array( $key, array( 'billing_country', 'shipping_country' ), true ) ? $countries : array();
			$add( 'checkout', __( 'Checkout fields', 'checkflow' ), 'data.' . $key, $label, $options ? 'select' : 'text', $options );
		}

		$prefix_labels = array(
			'cart'     => __( 'Cart', 'checkflow' ),
			'customer' => __( 'Customer', 'checkflow' ),
			'geo'      => __( 'Location', 'checkflow' ),
			'request'  => __( 'Request', 'checkflow' ),
			'time'     => __( 'Time', 'checkflow' ),
			'order'    => __( 'Order', 'checkflow' ),
			'step'     => __( 'Current step', 'checkflow' ),
			'funnel'   => __( 'Funnel', 'checkflow' ),
			'visitor'  => __( 'Traffic', 'checkflow' ),
		);
		foreach ( Checkflow_Conditions::sources() as $source => $meta ) {
			$parts  = explode( '.', $source );
			$prefix = $parts[0];
			$type   = isset( $meta['type'] ) ? (string) $meta['type'] : 'text';
			$option_list = array();
			if ( 'bool' === $type ) {
				$option_list = array( '1' => __( 'Yes', 'checkflow' ), '0' => __( 'No', 'checkflow' ) );
			} elseif ( 'geo.country' === $source && $countries ) {
				$option_list = $countries;
			}
			$add(
				'builtin:' . $prefix,
				isset( $prefix_labels[ $prefix ] ) ? $prefix_labels[ $prefix ] : ucfirst( $prefix ),
				$source,
				isset( $meta['label'] ) ? $meta['label'] : $source,
				$type,
				$option_list
			);
		}

		foreach ( array( 'email', 'phone', 'name', 'plan', 'company' ) as $common ) {
			$add( 'common', __( 'Answers', 'checkflow' ), 'data.' . $common, 'data.' . $common );
		}

		return $groups;
	}

	/**
	 * Source picker for one condition.
	 *
	 * @param string $name   Field name prefix.
	 * @param string $source Stored source.
	 * @return string
	 */
	protected static function source_select( $name, $source ) {
		$known = false;
		foreach ( self::$source_catalogue as $group ) {
			if ( isset( $group['sources'][ $source ] ) ) {
				$known = true;
				break;
			}
		}
		ob_start();
		?>
		<select class="checkflow-condition__source" name="<?php echo esc_attr( $name ); ?>[source]" data-condition-source>
			<option value=""><?php esc_html_e( '— Pick a field or value —', 'checkflow' ); ?></option>
			<?php foreach ( self::$source_catalogue as $group ) : ?>
				<optgroup label="<?php echo esc_attr( $group['label'] ); ?>">
					<?php foreach ( $group['sources'] as $key => $meta ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"
							data-type="<?php echo esc_attr( $meta['type'] ); ?>"
							data-options="<?php echo esc_attr( $meta['options'] ? (string) wp_json_encode( $meta['options'] ) : '' ); ?>"
							<?php selected( $source, $key ); ?>><?php echo esc_html( $meta['label'] ); ?></option>
					<?php endforeach; ?>
				</optgroup>
			<?php endforeach; ?>
			<option value="__custom" <?php selected( ! $known && '' !== $source ); ?>><?php esc_html_e( 'Custom key…', 'checkflow' ); ?></option>
		</select>
		<input type="text" class="checkflow-mono checkflow-condition__custom" name="<?php echo esc_attr( $name ); ?>[source_custom]" value="<?php echo esc_attr( $known ? '' : $source ); ?>" placeholder="data.plan" <?php echo $known ? 'hidden' : ''; ?>>
		<?php
		return ob_get_clean();
	}

	/**
	 * Operator + value controls shared by every condition row.
	 *
	 * @param string $name Field name prefix.
	 * @param array  $rule Rule values.
	 * @return string
	 */
	protected static function condition_controls( $name, $rule ) {
		$operator = isset( $rule['operator'] ) ? (string) $rule['operator'] : 'is';
		$value    = isset( $rule['value'] ) ? $rule['value'] : '';
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( 'strval', $value ) );
		}
		ob_start();
		?>
		<label class="checkflow-condition__op">
			<span class="screen-reader-text"><?php esc_html_e( 'Comparison', 'checkflow' ); ?></span>
			<select name="<?php echo esc_attr( $name ); ?>[operator]" data-condition-operator>
				<?php foreach ( Checkflow_Conditions::operators() as $op_key => $op_label ) : ?>
					<option value="<?php echo esc_attr( $op_key ); ?>" <?php selected( $operator, $op_key ); ?>><?php echo esc_html( $op_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label class="checkflow-condition__value" data-condition-value-wrap>
			<span class="screen-reader-text"><?php esc_html_e( 'Value', 'checkflow' ); ?></span>
			<input type="text" name="<?php echo esc_attr( $name ); ?>[value]" value="<?php echo esc_attr( (string) $value ); ?>" placeholder="<?php esc_attr_e( 'Value', 'checkflow' ); ?>" data-condition-value>
		</label>
		<?php
		return ob_get_clean();
	}

	/**
	 * Step picker (next step, branch target, offer target, entry step).
	 *
	 * @param string $name        Field name.
	 * @param string $value       Selected key.
	 * @param string $placeholder Empty option label.
	 * @return string
	 */
	protected static function step_select( $name, $value, $placeholder ) {
		$found = false;
		ob_start();
		?>
		<select name="<?php echo esc_attr( $name ); ?>" class="checkflow-step-select">
			<option value=""><?php echo esc_html( $placeholder ); ?></option>
			<?php foreach ( self::$editor_steps as $step ) : ?>
				<?php $found = $found || $step->key === $value; ?>
				<option value="<?php echo esc_attr( $step->key ); ?>" <?php selected( $value, $step->key ); ?>><?php echo esc_html( $step->title ? $step->title . ' (' . $step->key . ')' : $step->key ); ?></option>
			<?php endforeach; ?>
			<?php if ( '' !== (string) $value && ! $found ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" selected><?php echo esc_html( $value . ' ' . __( '(missing step)', 'checkflow' ) ); ?></option>
			<?php endif; ?>
		</select>
		<?php
		return ob_get_clean();
	}

	/**
	 * Step card markup (also used as the JS template).
	 *
	 * @param int|string           $i    Index.
	 * @param Checkflow_Step|null  $step Step.
	 * @param string[]             $keys Existing step keys.
	 * @return void
	 */
	protected static function step_card( $i, $step, $keys ) {
		$types = array(
			'cart'     => __( 'Cart', 'checkflow' ),
			'checkout' => __( 'Checkout', 'checkflow' ),
			'thankyou' => __( 'Thank you', 'checkflow' ),
			'offer'    => __( 'Offer (upsell / downsell)', 'checkflow' ),
			'login'    => __( 'Login / verification', 'checkflow' ),
			'custom'   => __( 'Custom page', 'checkflow' ),
			'landing'  => __( 'Landing / form page', 'checkflow' ),
		);
		$settings = $step ? $step->settings : array();
		$variants = $step ? array_values( $step->variants ) : array();
		if ( empty( $variants ) ) {
			$variants = array( null );
		}
		$bumps  = isset( $settings['bumps'] ) && is_array( $settings['bumps'] ) ? $settings['bumps'] : array();
		$offers = isset( $settings['offers'] ) && is_array( $settings['offers'] ) ? $settings['offers'] : array();
		$body   = isset( $settings['body'] ) ? $settings['body'] : '';
		$type   = $step ? $step->type : 'custom';
		?>
		<div class="checkflow-card checkflow-step" data-index="<?php echo esc_attr( (string) $i ); ?>">
			<div class="checkflow-step__head">
				<span class="checkflow-step__index"><?php echo is_numeric( $i ) ? esc_html( (string) ( (int) $i + 1 ) ) : '&ndash;'; ?></span>
				<span class="dashicons dashicons-menu checkflow-drag" draggable="true" role="button" tabindex="0" aria-label="<?php esc_attr_e( 'Drag to reorder step', 'checkflow' ); ?>" title="<?php esc_attr_e( 'Drag to reorder', 'checkflow' ); ?>"></span>
				<strong class="checkflow-step__name"><?php echo esc_html( $step && $step->title ? $step->title : __( 'New step', 'checkflow' ) ); ?></strong>
				<span class="checkflow-pill"><?php echo esc_html( isset( $types[ $type ] ) ? $types[ $type ] : $type ); ?></span>
				<span class="checkflow-step__tools">
					<button type="button" class="button-link checkflow-move-step" data-direction="up" title="<?php esc_attr_e( 'Move up', 'checkflow' ); ?>"><span class="dashicons dashicons-arrow-up-alt2" aria-hidden="true"></span></button>
					<button type="button" class="button-link checkflow-move-step" data-direction="down" title="<?php esc_attr_e( 'Move down', 'checkflow' ); ?>"><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></button>
					<button type="button" class="button-link checkflow-remove-step" title="<?php esc_attr_e( 'Remove step', 'checkflow' ); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
				</span>
			</div>

			<div class="checkflow-grid">
				<label><?php esc_html_e( 'Step key', 'checkflow' ); ?>
					<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][key]" value="<?php echo esc_attr( $step ? $step->key : '' ); ?>" placeholder="checkout" pattern="[a-z0-9_\-]+">
				</label>
				<label><?php esc_html_e( 'Title', 'checkflow' ); ?>
					<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][title]" value="<?php echo esc_attr( $step ? $step->title : '' ); ?>" data-checkflow-step-name>
				</label>
				<label><?php esc_html_e( 'Type', 'checkflow' ); ?>
					<select name="steps[<?php echo esc_attr( (string) $i ); ?>][type]">
						<?php foreach ( $types as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $type, $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label><?php esc_html_e( 'Page (any builder, optional)', 'checkflow' ); ?>
					<?php
					wp_dropdown_pages(
						array(
							'name'             => 'steps[' . $i . '][page_id]',
							'selected'         => $step ? $step->page_id : 0,
							'show_option_none' => __( '— Rendered by Checkflow —', 'checkflow' ),
							'option_none_value' => 0,
							'class'            => 'checkflow-page-select',
						)
					);
					?>
				</label>
				<label><?php esc_html_e( 'Then go to', 'checkflow' ); ?>
					<?php echo self::step_select( 'steps[' . $i . '][next_step]', isset( $settings['next_step'] ) ? (string) $settings['next_step'] : '', __( '— The next step in order —', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
			</div>

			<label class="checkflow-textarea"><?php esc_html_e( 'Step content (HTML or any builder shortcodes)', 'checkflow' ); ?>
				<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][body]" rows="3" data-checkflow-body placeholder="&lt;h2&gt;Almost there&lt;/h2&gt;"><?php echo esc_textarea( $body ); ?></textarea>
			</label>
			<p class="checkflow-shortcodes">
				<span><?php esc_html_e( 'Insert:', 'checkflow' ); ?></span>
				<button type="button" class="button button-small checkflow-insert-shortcode" data-checkflow-insert="[checkflow_invoice]">[checkflow_invoice]</button>
				<button type="button" class="button button-small checkflow-insert-shortcode" data-checkflow-insert="[checkflow_invoice_button]" data-checkflow-insert-into="invoice">[checkflow_invoice_button]</button>
				<button type="button" class="button button-small checkflow-insert-shortcode" data-checkflow-insert="[checkflow_progress]">[checkflow_progress]</button>
				<button type="button" class="button button-small checkflow-insert-shortcode" data-checkflow-insert="[checkflow_continue]">[checkflow_continue]</button>
				<span class="description"><?php esc_html_e( 'Invoice shortcodes print the order with the design under Checkflow → Settings → Invoice.', 'checkflow' ); ?></span>
			</p>
			<label class="checkflow-switch"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][hide_default]" value="1" <?php checked( ! empty( $settings['hide_default'] ) ); ?>><span></span><?php esc_html_e( 'Hide the default cart/checkout component (fully custom layout)', 'checkflow' ); ?></label>

			<?php
			$step_rows = self::rules_to_rows( isset( $settings['conditions'] ) ? $settings['conditions'] : array(), false );
			$skip_rows = self::rules_to_rows( isset( $settings['skip_conditions'] ) ? $settings['skip_conditions'] : array(), false );
			?>
			<details class="checkflow-details checkflow-conditions" <?php echo ( $step_rows || $skip_rows ) ? 'open' : ''; ?>>
				<summary><span class="dashicons dashicons-filter" aria-hidden="true"></span> <?php esc_html_e( 'Conditions', 'checkflow' ); ?>
					<small data-condition-count><?php echo esc_html( (string) ( count( $step_rows ) + count( $skip_rows ) ) ); ?></small>
					<?php if ( $step_rows ) : ?><span class="checkflow-pill checkflow-pill--muted"><?php esc_html_e( 'show rules', 'checkflow' ); ?></span><?php endif; ?>
					<?php if ( $skip_rows ) : ?><span class="checkflow-pill checkflow-pill--warn"><?php esc_html_e( 'skip rules', 'checkflow' ); ?></span><?php endif; ?>
				</summary>
				<p class="description"><?php esc_html_e( 'Conditions can read any answer collected on an earlier step (the “Answers” groups), the checkout fields, the cart, the customer, location, request or time. Step conditions decide whether this step is shown at all. An input from a page builder appears under “Custom key…” once you enter the name it submits (for example data.plan).', 'checkflow' ); ?></p>

				<p class="checkflow-label"><?php esc_html_e( 'Skip this step when…', 'checkflow' ); ?></p>
				<p class="description"><?php esc_html_e( 'Any matching rule removes the step from the journey: the shopper moves on to the next visible step. Use this for “if plan is Free, skip the upsell”.', 'checkflow' ); ?></p>
				<div class="checkflow-skipcond-rows">
					<?php foreach ( $skip_rows as $sc_index => $rule_row ) : ?>
						<?php self::rule_row( $i, 'skip_condition_rows', $rule_row, $sc_index, false ); ?>
					<?php endforeach; ?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::rule_row( $i, 'skip_condition_rows', null, '{{r}}', false ); ?>
				</div>
				<button type="button" class="button checkflow-add-skipcond"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add skip rule', 'checkflow' ); ?></button>

				<p class="checkflow-label"><?php esc_html_e( 'Show this step only when…', 'checkflow' ); ?></p>
				<p class="description"><?php esc_html_e( 'Every rule here must match; otherwise the shopper is sent straight to the next visible step.', 'checkflow' ); ?></p>
				<div class="checkflow-stepcond-rows">
					<?php foreach ( $step_rows as $sc_index => $rule_row ) : ?>
						<?php self::rule_row( $i, 'step_conditions', $rule_row, $sc_index, false ); ?>
					<?php endforeach; ?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::rule_row( $i, 'step_conditions', null, '{{r}}', false ); ?>
				</div>
				<button type="button" class="button checkflow-add-stepcond"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add show rule', 'checkflow' ); ?></button>
			</details>

			<details class="checkflow-details">
				<summary><span class="dashicons dashicons-tag" aria-hidden="true"></span> <?php esc_html_e( 'Order bumps', 'checkflow' ); ?> <small><?php echo esc_html( (string) count( $bumps ) ); ?></small></summary>
				<div class="checkflow-bumps-rows">
					<?php foreach ( $bumps as $b_index => $bump ) : ?>
						<?php self::bump_row( $i, $bump, $b_index ); ?>
					<?php endforeach; ?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::bump_row( $i, null ); ?>
				</div>
				<button type="button" class="button checkflow-add-bump"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add bump', 'checkflow' ); ?></button>
			</details>

			<details class="checkflow-details" <?php echo 'offer' === $type || 'thankyou' === $type ? 'open' : ''; ?>>
				<summary><span class="dashicons dashicons-megaphone" aria-hidden="true"></span> <?php esc_html_e( 'Offers (upsell / downsell / cross-sell)', 'checkflow' ); ?> <small><?php echo esc_html( (string) count( $offers ) ); ?></small></summary>
				<div class="checkflow-offers-rows">
					<?php foreach ( $offers as $o_index => $offer ) : ?>
						<?php self::offer_row( $i, $offer, $o_index ); ?>
					<?php endforeach; ?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::offer_row( $i, null ); ?>
				</div>
				<button type="button" class="button checkflow-add-offer"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add offer', 'checkflow' ); ?></button>
			</details>

			<details class="checkflow-details checkflow-variants">
				<summary><span class="dashicons dashicons-randomize" aria-hidden="true"></span> <?php esc_html_e( 'Variants (A/B test)', 'checkflow' ); ?> <small data-variant-count><?php echo esc_html( (string) count( $variants ) ); ?></small></summary>
				<div class="checkflow-variant-split" data-variant-split aria-hidden="true"></div>
				<div class="checkflow-variants-rows">
					<?php foreach ( $variants as $v_index => $variant ) : ?>
						<?php self::variant_row( $i, $variant, $v_index, $step ); ?>
					<?php endforeach; ?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::variant_row( $i, null ); ?>
				</div>
				<button type="button" class="button checkflow-add-variant"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add variant', 'checkflow' ); ?></button>
				<p class="description"><?php esc_html_e( 'Each variant can override the step content and hide the default component. Weights set the traffic split; the bar above previews it as you type. A start or end date keeps a variant out of rotation outside its window; preview links still open it.', 'checkflow' ); ?></p>
			</details>

			<details class="checkflow-details checkflow-fieldmap">
				<summary><span class="dashicons dashicons-editor-table" aria-hidden="true"></span> <?php esc_html_e( 'Page-builder field mapping', 'checkflow' ); ?> <small><?php echo esc_html( (string) count( isset( $settings['field_map'] ) && is_array( $settings['field_map'] ) ? $settings['field_map'] : array() ) ); ?></small></summary>
				<p class="description"><?php esc_html_e( 'Connect a field you built on this step\'s page (Elementor, Divi, Bricks, Fluent Forms, a plain input…) to a WooCommerce checkout field. Values sync as the shopper types and again on submit.', 'checkflow' ); ?></p>
				<div class="checkflow-fieldmap-rows">
					<?php
					$field_map = isset( $settings['field_map'] ) && is_array( $settings['field_map'] ) ? $settings['field_map'] : array();
					foreach ( $field_map as $f_index => $mapping ) :
						self::field_map_row( $i, $mapping, $f_index );
					endforeach;
					?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::field_map_row( $i, null ); ?>
				</div>
				<button type="button" class="button checkflow-add-fieldmap"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add field mapping', 'checkflow' ); ?></button>
				<p class="description"><?php esc_html_e( 'Example source selectors: #billing_phone, input[name="form_fields[phone]"], .my-email-field input', 'checkflow' ); ?></p>
			</details>

			<?php
			$button      = isset( $settings['button'] ) && is_array( $settings['button'] ) ? $settings['button'] : array();
			$form_fields = isset( $settings['form_fields'] ) && is_array( $settings['form_fields'] ) ? $settings['form_fields'] : array();
			$prefill     = isset( $settings['prefill'] ) && is_array( $settings['prefill'] ) ? $settings['prefill'] : array();
			$branches    = isset( $settings['branches'] ) && is_array( $settings['branches'] ) ? $settings['branches'] : array();
			?>
			<details class="checkflow-details" <?php echo 'landing' === $type ? 'open' : ''; ?>>
				<summary><span class="dashicons dashicons-forms" aria-hidden="true"></span> <?php esc_html_e( 'Buttons, forms & incoming data', 'checkflow' ); ?> <small><?php echo esc_html( (string) ( count( $form_fields ) + count( $prefill ) ) ); ?></small></summary>
				<p class="description"><?php esc_html_e( 'A step can have no WooCommerce component: build a form here or pick a button that already exists on the page. The data collected travels to the next step as GET or POST.', 'checkflow' ); ?></p>
				<div class="checkflow-grid">
					<label><?php esc_html_e( 'Existing button (CSS selector)', 'checkflow' ); ?>
						<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][button][selector]" value="<?php echo esc_attr( isset( $button['selector'] ) ? $button['selector'] : '' ); ?>" placeholder="#hero .elementor-button">
					</label>
					<label><?php esc_html_e( 'Or render a button with this label', 'checkflow' ); ?>
						<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][button][label]" value="<?php echo esc_attr( isset( $button['label'] ) ? $button['label'] : '' ); ?>" placeholder="<?php esc_attr_e( 'Get started', 'checkflow' ); ?>">
					</label>
					<label><?php esc_html_e( 'Pass data with', 'checkflow' ); ?>
						<select name="steps[<?php echo esc_attr( (string) $i ); ?>][button][method]">
							<option value="post" <?php selected( isset( $button['method'] ) ? $button['method'] : 'post', 'post' ); ?>><?php esc_html_e( 'POST', 'checkflow' ); ?></option>
							<option value="get" <?php selected( isset( $button['method'] ) ? $button['method'] : 'post', 'get' ); ?>><?php esc_html_e( 'GET (query string)', 'checkflow' ); ?></option>
						</select>
					</label>
					<label><?php esc_html_e( 'Data source selector (optional)', 'checkflow' ); ?>
						<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][button][scope]" value="<?php echo esc_attr( isset( $button['scope'] ) ? $button['scope'] : '' ); ?>" placeholder="form.cf-lead, .elementor-form">
					</label>
				</div>
				<p class="description"><?php esc_html_e( 'A picked button is intercepted: fields inside its form (or in the data source selector) are sent to the next step. Leave the data source empty to use the button\'s own form, falling back to the step content.', 'checkflow' ); ?></p>

				<p class="checkflow-label"><?php esc_html_e( 'Form fields (rendered by [checkflow_form] or on a landing step)', 'checkflow' ); ?></p>
				<div class="checkflow-formfields-rows">
					<?php foreach ( $form_fields as $ff_index => $form_field ) : ?>
						<?php self::form_field_row( $i, $form_field, $ff_index ); ?>
					<?php endforeach; ?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::form_field_row( $i, null ); ?>
				</div>
				<button type="button" class="button checkflow-add-formfield"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add field', 'checkflow' ); ?></button>

				<p class="checkflow-label"><?php esc_html_e( 'Prefill fields from query string / POST / cookie', 'checkflow' ); ?></p>
				<div class="checkflow-prefill-rows">
					<?php foreach ( $prefill as $p_index => $rule ) : ?>
						<?php self::prefill_row( $i, $rule, $p_index ); ?>
					<?php endforeach; ?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::prefill_row( $i, null ); ?>
				</div>
				<button type="button" class="button checkflow-add-prefill"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add prefill rule', 'checkflow' ); ?></button>
				<p class="description"><?php esc_html_e( 'Targets are CSS selectors or field names: #billing_phone, input[name="form_fields[phone]"], billing_email. Values are sanitized and typed into the field, never printed as HTML.', 'checkflow' ); ?></p>
			</details>

			<details class="checkflow-details">
				<summary><span class="dashicons dashicons-share-alt" aria-hidden="true"></span> <?php esc_html_e( 'Branches, webhooks, custom CSS & JS', 'checkflow' ); ?> <small><?php echo esc_html( (string) count( $branches ) ); ?></small></summary>
				<p class="description"><?php esc_html_e( 'Branches run when a shopper leaves this step. The first matching branch fires its HTTP hook with the submitted data and can send the shopper to another step. A branch with empty rules always matches.', 'checkflow' ); ?></p>
				<div class="checkflow-branch-rows">
					<?php foreach ( $branches as $br_index => $branch ) : ?>
						<?php self::branch_row( $i, $branch, $br_index ); ?>
					<?php endforeach; ?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::branch_row( $i, null ); ?>
				</div>
				<button type="button" class="button checkflow-add-branch"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add branch', 'checkflow' ); ?></button>
				<p class="description"><?php esc_html_e( 'Rule sources include data.<field> for submitted values, e.g. {"all":[{"source":"data.plan","operator":"is","value":"pro"}]}. Payload tokens: {{step}}, {{funnel}}, {{data.email}}.', 'checkflow' ); ?></p>

				<div class="checkflow-grid">
					<label class="checkflow-wide"><?php esc_html_e( 'Custom CSS for this step', 'checkflow' ); ?>
						<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][custom_css]" rows="4" class="checkflow-mono" placeholder=".checkflow__inner { max-width: 720px; }"><?php echo esc_textarea( isset( $settings['custom_css'] ) ? $settings['custom_css'] : '' ); ?></textarea>
					</label>
					<label class="checkflow-wide"><?php esc_html_e( 'Custom JavaScript for this step', 'checkflow' ); ?>
						<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][custom_js]" rows="4" class="checkflow-mono" placeholder="document.addEventListener('DOMContentLoaded', function () {});"><?php echo esc_textarea( isset( $settings['custom_js'] ) ? $settings['custom_js'] : '' ); ?></textarea>
					</label>
				</div>
				<p class="description"><?php esc_html_e( 'Custom JavaScript is only saved by users who can publish unfiltered HTML. CSS cannot load remote styles or use expression().', 'checkflow' ); ?></p>
			</details>

			<?php
			$field_rules   = isset( $settings['field_rules'] ) && is_array( $settings['field_rules'] ) ? $settings['field_rules'] : array();
			$field_hide    = isset( $field_rules['hide'] ) ? (array) $field_rules['hide'] : array();
			$field_req     = isset( $field_rules['require'] ) ? (array) $field_rules['require'] : array();
			$field_opt     = isset( $field_rules['optional'] ) ? (array) $field_rules['optional'] : array();
			$field_labels  = isset( $field_rules['labels'] ) ? (array) $field_rules['labels'] : array();
			$field_ph      = isset( $field_rules['placeholders'] ) ? (array) $field_rules['placeholders'] : array();
			$field_def     = isset( $field_rules['defaults'] ) ? (array) $field_rules['defaults'] : array();
			$field_conds   = isset( $field_rules['conditional'] ) ? (array) $field_rules['conditional'] : array();
			$payment_rows  = self::rules_to_rows( isset( $settings['payment_rules'] ) ? $settings['payment_rules'] : array(), true );
			$shipping_rows = self::rules_to_rows( isset( $settings['shipping_rules'] ) ? $settings['shipping_rules'] : array(), true );
			$coupon_rows   = self::coupon_rows( isset( $settings['coupon_rules'] ) ? $settings['coupon_rules'] : array() );
			?>
			<details class="checkflow-details" <?php echo 'checkout' === $type ? 'open' : ''; ?>>
				<summary><span class="dashicons dashicons-editor-table" aria-hidden="true"></span> <?php esc_html_e( 'Checkout fields, payment, shipping & coupons', 'checkflow' ); ?></summary>

				<p class="checkflow-label"><?php esc_html_e( 'Checkout fields', 'checkflow' ); ?></p>
				<p class="description"><?php esc_html_e( 'Hide a field, mark it required or optional, rename it, or fill it in. Hiding a field does not lose the value: set a default and it is written to the order anyway, so the checkout still validates.', 'checkflow' ); ?></p>
				<label class="checkflow-switch"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][smart_country]" value="1" <?php checked( ! empty( $field_rules['smart_country'] ) ); ?>><span></span><?php esc_html_e( 'When the store sells to only one country, use it automatically for a hidden country field', 'checkflow' ); ?></label>

				<div class="checkflow-fieldtable-wrap">
					<table class="widefat checkflow-fieldtable">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Field', 'checkflow' ); ?></th>
								<th><?php esc_html_e( 'Hide', 'checkflow' ); ?></th>
								<th><?php esc_html_e( 'Required', 'checkflow' ); ?></th>
								<th><?php esc_html_e( 'Label', 'checkflow' ); ?></th>
								<th><?php esc_html_e( 'Placeholder', 'checkflow' ); ?></th>
								<th><?php esc_html_e( 'Default value', 'checkflow' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( Checkflow_Fields::known_fields() as $field_key => $field_label ) : ?>
							<?php
							$mode = 'default';
							if ( in_array( $field_key, $field_req, true ) ) {
								$mode = 'require';
							} elseif ( in_array( $field_key, $field_opt, true ) ) {
								$mode = 'optional';
							}
							?>
							<tr>
								<td><strong><?php echo esc_html( $field_label ); ?></strong><br><code><?php echo esc_html( $field_key ); ?></code></td>
								<td><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][hide][]" value="<?php echo esc_attr( $field_key ); ?>" <?php checked( in_array( $field_key, $field_hide, true ) ); ?>></td>
								<td>
									<select name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][require_mode][<?php echo esc_attr( $field_key ); ?>]">
										<option value="default" <?php selected( $mode, 'default' ); ?>><?php esc_html_e( 'As set by WooCommerce', 'checkflow' ); ?></option>
										<option value="require" <?php selected( $mode, 'require' ); ?>><?php esc_html_e( 'Required', 'checkflow' ); ?></option>
										<option value="optional" <?php selected( $mode, 'optional' ); ?>><?php esc_html_e( 'Optional', 'checkflow' ); ?></option>
									</select>
								</td>
								<td><input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][labels][<?php echo esc_attr( $field_key ); ?>]" value="<?php echo esc_attr( isset( $field_labels[ $field_key ] ) ? $field_labels[ $field_key ] : '' ); ?>"></td>
								<td><input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][placeholders][<?php echo esc_attr( $field_key ); ?>]" value="<?php echo esc_attr( isset( $field_ph[ $field_key ] ) ? $field_ph[ $field_key ] : '' ); ?>"></td>
								<td><input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules][defaults][<?php echo esc_attr( $field_key ); ?>]" value="<?php echo esc_attr( isset( $field_def[ $field_key ] ) ? $field_def[ $field_key ] : '' ); ?>" placeholder="<?php echo esc_attr( 'billing_country' === $field_key ? __( 'e.g. IR', 'checkflow' ) : '' ); ?>"></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<p class="description"><?php esc_html_e( 'Country defaults must be a country you sell to; a state default must belong to that country. Leave the default empty to keep the field untouched.', 'checkflow' ); ?></p>

				<p class="checkflow-label"><?php esc_html_e( 'Show or hide a field conditionally', 'checkflow' ); ?></p>
				<div class="checkflow-fieldcond-rows">
					<?php
					foreach ( $field_conds as $fc_index => $field_cond ) {
						$row = self::row_from_rule( isset( $field_cond['rules']['all'][0] ) ? $field_cond['rules']['all'][0] : array() );
						$row['field'] = isset( $field_cond['field'] ) ? $field_cond['field'] : '';
						self::field_condition_row( $i, $row, $fc_index );
					}
					?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::field_condition_row( $i, null ); ?>
				</div>
				<button type="button" class="button checkflow-add-fieldcond"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add field condition', 'checkflow' ); ?></button>
				<p class="description"><?php esc_html_e( 'The field is hidden and not submitted while the condition is false. Sources accept checkout field names (billing_company), previous answers (data.plan), cart values and geo/request data.', 'checkflow' ); ?></p>

				<p class="checkflow-label"><?php esc_html_e( 'Payment gateways', 'checkflow' ); ?></p>
				<div class="checkflow-paymentrule-rows">
					<?php foreach ( $payment_rows as $pr_index => $rule_row ) : ?>
						<?php self::rule_row( $i, 'payment_rows', $rule_row, $pr_index, true ); ?>
					<?php endforeach; ?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::rule_row( $i, 'payment_rows', null, '{{r}}', true ); ?>
				</div>
				<button type="button" class="button checkflow-add-paymentrule"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add payment rule', 'checkflow' ); ?></button>
				<p class="description"><?php esc_html_e( 'When the condition matches, hide or allow only the listed gateways. Available gateway ids:', 'checkflow' ); ?> <code><?php echo esc_html( implode( ', ', array_keys( Checkflow_Rules::gateway_choices() ) ) ); ?></code></p>

				<p class="checkflow-label"><?php esc_html_e( 'Shipping methods', 'checkflow' ); ?></p>
				<div class="checkflow-shippingrule-rows">
					<?php foreach ( $shipping_rows as $sr_index => $rule_row ) : ?>
						<?php self::rule_row( $i, 'shipping_rows', $rule_row, $sr_index, true ); ?>
					<?php endforeach; ?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::rule_row( $i, 'shipping_rows', null, '{{r}}', true ); ?>
				</div>
				<button type="button" class="button checkflow-add-shippingrule"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add shipping rule', 'checkflow' ); ?></button>
				<p class="description"><?php esc_html_e( 'Available shipping method ids:', 'checkflow' ); ?> <code><?php echo esc_html( implode( ', ', array_keys( Checkflow_Rules::shipping_choices() ) ) ); ?></code></p>

				<p class="checkflow-label"><?php esc_html_e( 'Coupons', 'checkflow' ); ?></p>
				<p class="description"><?php esc_html_e( 'When the condition matches, the coupon is applied to the cart automatically. WooCommerce coupon restrictions, usage limits and expiry still apply, and a coupon is never removed automatically.', 'checkflow' ); ?></p>
				<div class="checkflow-couponrule-rows">
					<?php foreach ( $coupon_rows as $cr_index => $coupon_row ) : ?>
						<?php self::coupon_row( $i, $coupon_row, $cr_index ); ?>
					<?php endforeach; ?>
				</div>
				<div class="checkflow-row-template" hidden>
					<?php self::coupon_row( $i, null, '{{r}}' ); ?>
				</div>
				<button type="button" class="button checkflow-add-couponrule"><span class="dashicons dashicons-plus" aria-hidden="true"></span> <?php esc_html_e( 'Add coupon rule', 'checkflow' ); ?></button>

				<details class="checkflow-details checkflow-details--small">
					<summary><?php esc_html_e( 'Advanced JSON', 'checkflow' ); ?></summary>
					<p class="description"><?php esc_html_e( 'Optional. Custom checkout fields and hand-written rule sets live here. Rules that already appear as rows above are shown only there, so the two editors never store the same rule twice.', 'checkflow' ); ?></p>
					<div class="checkflow-grid checkflow-grid--json">
						<label><?php esc_html_e( 'Extra field rules (JSON)', 'checkflow' ); ?>
							<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][field_rules_advanced]" rows="3" class="checkflow-mono"><?php echo esc_textarea( self::json_text( $field_rules ) ); ?></textarea>
						</label>
						<label><?php esc_html_e( 'Extra payment rules (JSON)', 'checkflow' ); ?>
							<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][payment_rules]" rows="3" class="checkflow-mono"><?php echo esc_textarea( self::json_text( self::rules_remainder( isset( $settings['payment_rules'] ) ? $settings['payment_rules'] : array(), true ) ) ); ?></textarea>
						</label>
						<label><?php esc_html_e( 'Extra shipping rules (JSON)', 'checkflow' ); ?>
							<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][shipping_rules]" rows="3" class="checkflow-mono"><?php echo esc_textarea( self::json_text( self::rules_remainder( isset( $settings['shipping_rules'] ) ? $settings['shipping_rules'] : array(), true ) ) ); ?></textarea>
						</label>
						<label><?php esc_html_e( 'Extra show conditions (JSON)', 'checkflow' ); ?>
							<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][conditions]" rows="3" class="checkflow-mono"><?php echo esc_textarea( self::json_text( self::rules_remainder( isset( $settings['conditions'] ) ? $settings['conditions'] : array(), false ) ) ); ?></textarea>
						</label>
						<label><?php esc_html_e( 'Extra skip conditions (JSON)', 'checkflow' ); ?>
							<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][skip_conditions]" rows="3" class="checkflow-mono"><?php echo esc_textarea( self::json_text( self::rules_remainder( isset( $settings['skip_conditions'] ) ? $settings['skip_conditions'] : array(), false ) ) ); ?></textarea>
						</label>
					</div>
				</details>
			</details>
		</div>
		<?php
	}

	/**
	 * Bump editor row.
	 *
	 * @param int|string $i    Step index.
	 * @param array|null $bump Bump config.
	 * @return void
	 */
	protected static function bump_row( $i, $bump, $b = '{{b}}' ) {
		$bump = is_array( $bump ) ? $bump : array();
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-bump-row">
			<label><?php esc_html_e( 'Product', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][product_id]" data-checkflow-index="b">
					<option value=""><?php esc_html_e( '— Select —', 'checkflow' ); ?></option>
					<?php echo self::product_options( isset( $bump['product_id'] ) ? (int) $bump['product_id'] : 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Title', 'checkflow' ); ?><input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][title]" value="<?php echo esc_attr( isset( $bump['title'] ) ? $bump['title'] : '' ); ?>"></label>
			<label><?php esc_html_e( 'Price', 'checkflow' ); ?><input type="number" step="0.01" name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][price]" value="<?php echo esc_attr( isset( $bump['price'] ) ? $bump['price'] : '' ); ?>" placeholder="<?php esc_attr_e( 'product price', 'checkflow' ); ?>"></label>
			<label><?php esc_html_e( 'Discount %', 'checkflow' ); ?><input type="number" step="1" min="0" max="100" name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][discount_percent]" value="<?php echo esc_attr( isset( $bump['discount_percent'] ) ? $bump['discount_percent'] : '' ); ?>"></label>
			<label class="checkflow-wide"><?php esc_html_e( 'Description', 'checkflow' ); ?><input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][description]" value="<?php echo esc_attr( isset( $bump['description'] ) ? $bump['description'] : '' ); ?>"></label>
			<label class="checkflow-wide"><?php esc_html_e( 'Rules (JSON, optional)', 'checkflow' ); ?><input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][bumps][{{b}}][rules]" value="<?php echo esc_attr( isset( $bump['rules'] ) ? self::json_text( $bump['rules'] ) : '' ); ?>"></label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
		</div>
		<?php
		echo str_replace( '{{b}}', esc_attr( (string) $b ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Offer editor row.
	 *
	 * @param int|string $i     Step index.
	 * @param array|null $offer Offer.
	 * @return void
	 */
	protected static function offer_row( $i, $offer, $o = '{{o}}' ) {
		$offer = is_array( $offer ) ? $offer : array();
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-offer-row">
			<label><?php esc_html_e( 'Product', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][offers][{{o}}][product_id]" data-checkflow-index="o">
					<option value=""><?php esc_html_e( '— Select —', 'checkflow' ); ?></option>
					<?php echo self::product_options( isset( $offer['product_id'] ) ? (int) $offer['product_id'] : 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Title', 'checkflow' ); ?><input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][offers][{{o}}][title]" value="<?php echo esc_attr( isset( $offer['title'] ) ? $offer['title'] : '' ); ?>"></label>
			<label><?php esc_html_e( 'Price', 'checkflow' ); ?><input type="number" step="0.01" name="steps[<?php echo esc_attr( (string) $i ); ?>][offers][{{o}}][price]" value="<?php echo esc_attr( isset( $offer['price'] ) ? $offer['price'] : '' ); ?>" placeholder="<?php esc_attr_e( 'product price', 'checkflow' ); ?>"></label>
			<label><?php esc_html_e( 'Accept → step', 'checkflow' ); ?><?php echo self::step_select( 'steps[' . $i . '][offers][{{o}}][accept_step]', isset( $offer['accept_step'] ) ? (string) $offer['accept_step'] : '', __( '— Next step —', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
			<label><?php esc_html_e( 'Decline → step', 'checkflow' ); ?><?php echo self::step_select( 'steps[' . $i . '][offers][{{o}}][decline_step]', isset( $offer['decline_step'] ) ? (string) $offer['decline_step'] : '', __( '— Next step —', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
			<label class="checkflow-wide"><?php esc_html_e( 'Description', 'checkflow' ); ?><input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][offers][{{o}}][description]" value="<?php echo esc_attr( isset( $offer['description'] ) ? $offer['description'] : '' ); ?>"></label>
			<label class="checkflow-wide"><?php esc_html_e( 'Rules (JSON, optional)', 'checkflow' ); ?><input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][offers][{{o}}][rules]" value="<?php echo esc_attr( isset( $offer['rules'] ) ? self::json_text( $offer['rules'] ) : '' ); ?>"></label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
		</div>
		<?php
		echo str_replace( '{{o}}', esc_attr( (string) $o ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Variant editor row.
	 *
	 * @param int|string           $i       Step index.
	 * @param Checkflow_Variant|null $variant Variant.
	 * @return void
	 */
	protected static function variant_row( $i, $variant, $v = '{{v}}', $step = null ) {
		$settings   = $variant ? $variant->settings : array();
		$body       = isset( $settings['body'] ) ? $settings['body'] : '';
		$hide       = ! empty( $settings['hide_default'] );
		$start      = isset( $settings['schedule_start'] ) ? (string) $settings['schedule_start'] : '';
		$end        = isset( $settings['schedule_end'] ) ? (string) $settings['schedule_end'] : '';
		$extra      = $settings;
		unset( $extra['body'], $extra['hide_default'], $extra['schedule_start'], $extra['schedule_end'] );
		$weight     = $variant ? (int) $variant->weight : 50;
		$preview    = ( $variant && $variant->id && $step ) ? Checkflow_Variants::preview_url( $step, $variant ) : '';
		ob_start();
		?>
		<div class="checkflow-variant">
			<div class="checkflow-variant__head">
				<input type="hidden" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][id]" value="<?php echo esc_attr( $variant ? (string) $variant->id : '' ); ?>">
				<span class="checkflow-variant__dot" aria-hidden="true"></span>
				<input type="text" class="checkflow-variant__name" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][label]" value="<?php echo esc_attr( $variant ? $variant->label : '' ); ?>" placeholder="<?php esc_attr_e( 'Variant name (e.g. Short copy)', 'checkflow' ); ?>">
				<span class="checkflow-variant__share" data-share>—</span>
				<span class="checkflow-variant__actions">
					<?php if ( $preview ) : ?>
						<a class="button button-small" target="_blank" rel="noopener" href="<?php echo esc_url( $preview ); ?>"><?php esc_html_e( 'Preview', 'checkflow' ); ?></a>
					<?php endif; ?>
					<button type="button" class="button button-small checkflow-duplicate-variant"><?php esc_html_e( 'Duplicate', 'checkflow' ); ?></button>
					<button type="button" class="button-link checkflow-remove-row" title="<?php esc_attr_e( 'Remove variant', 'checkflow' ); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
				</span>
			</div>
			<div class="checkflow-variant__weight">
				<label><?php esc_html_e( 'Traffic weight', 'checkflow' ); ?></label>
				<input type="range" min="0" max="100" step="1" value="<?php echo esc_attr( (string) $weight ); ?>" data-variant-range aria-label="<?php esc_attr_e( 'Traffic weight slider', 'checkflow' ); ?>">
				<input type="number" min="0" step="1" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][weight]" value="<?php echo esc_attr( (string) $weight ); ?>" data-variant-number>
			</div>
			<label class="checkflow-textarea checkflow-variant__body"><?php esc_html_e( 'Variant content override (HTML or shortcodes)', 'checkflow' ); ?>
				<textarea name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][body]" rows="2" placeholder="<?php esc_attr_e( 'Leave empty to inherit the step content.', 'checkflow' ); ?>"><?php echo esc_textarea( $body ); ?></textarea>
			</label>
			<label class="checkflow-switch"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][hide_default]" value="1" <?php checked( $hide ); ?>><span></span><?php esc_html_e( 'Hide the default component for this variant', 'checkflow' ); ?></label>
			<div class="checkflow-grid checkflow-variant__schedule">
				<label><?php esc_html_e( 'Starts (UTC)', 'checkflow' ); ?>
					<input type="datetime-local" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][schedule_start]" value="<?php echo esc_attr( $start ? str_replace( ' ', 'T', substr( $start, 0, 16 ) ) : '' ); ?>">
				</label>
				<label><?php esc_html_e( 'Ends (UTC)', 'checkflow' ); ?>
					<input type="datetime-local" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][schedule_end]" value="<?php echo esc_attr( $end ? str_replace( ' ', 'T', substr( $end, 0, 16 ) ) : '' ); ?>">
				</label>
			</div>
			<details class="checkflow-details checkflow-details--small">
				<summary><?php esc_html_e( 'More overrides (JSON)', 'checkflow' ); ?></summary>
				<p class="description"><?php esc_html_e( 'Optional: override bumps, offers, field/payment/shipping rules for this variant.', 'checkflow' ); ?></p>
				<input type="text" class="checkflow-mono checkflow-wide" name="steps[<?php echo esc_attr( (string) $i ); ?>][variants][{{v}}][settings]" value="<?php echo esc_attr( self::json_text( $extra ) ); ?>" placeholder='<?php esc_attr_e( '{"bumps":[...]}', 'checkflow' ); ?>'>
			</details>
		</div>
		<?php
		echo str_replace( '{{v}}', esc_attr( (string) $v ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Page-builder field mapping row.
	 *
	 * @param int|string $i       Step index.
	 * @param array|null $mapping Mapping (source, target).
	 * @param string     $f       Row key.
	 * @return void
	 */
	protected static function field_map_row( $i, $mapping, $f = '{{f}}' ) {
		$mapping = is_array( $mapping ) ? $mapping : array();
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-fieldmap-row">
			<label><?php esc_html_e( 'Source field selector', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][field_map][{{f}}][source]" value="<?php echo esc_attr( isset( $mapping['source'] ) ? $mapping['source'] : '' ); ?>" placeholder="#shipping_phone">
			</label>
			<label><?php esc_html_e( 'Checkout field', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][field_map][{{f}}][target]">
					<option value=""><?php esc_html_e( '— Select —', 'checkflow' ); ?></option>
					<?php foreach ( self::field_targets() as $target_key => $target_label ) : ?>
						<option value="<?php echo esc_attr( $target_key ); ?>" <?php selected( isset( $mapping['target'] ) ? $mapping['target'] : '', $target_key ); ?>><?php echo esc_html( $target_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
		</div>
		<?php
		echo str_replace( '{{f}}', esc_attr( (string) $f ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Form-builder field row.
	 *
	 * @param int|string $i     Step index.
	 * @param array|null $field Field config.
	 * @param string     $ff    Row key.
	 * @return void
	 */
	protected static function form_field_row( $i, $field, $ff = '{{ff}}' ) {
		$field = is_array( $field ) ? $field : array();
		$type  = isset( $field['type'] ) ? $field['type'] : 'text';
		$types = array(
			'text'     => __( 'Text', 'checkflow' ),
			'email'    => __( 'Email', 'checkflow' ),
			'tel'      => __( 'Phone', 'checkflow' ),
			'number'   => __( 'Number', 'checkflow' ),
			'date'     => __( 'Date', 'checkflow' ),
			'url'      => __( 'URL', 'checkflow' ),
			'textarea' => __( 'Long text', 'checkflow' ),
			'select'   => __( 'Select', 'checkflow' ),
			'radio'    => __( 'Radio', 'checkflow' ),
			'checkbox' => __( 'Checkbox', 'checkflow' ),
			'hidden'   => __( 'Hidden', 'checkflow' ),
		);
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-formfield-row">
			<label><?php esc_html_e( 'Name', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][name]" value="<?php echo esc_attr( isset( $field['name'] ) ? $field['name'] : '' ); ?>" placeholder="email">
			</label>
			<label><?php esc_html_e( 'Label', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][label]" value="<?php echo esc_attr( isset( $field['label'] ) ? $field['label'] : '' ); ?>">
			</label>
			<label><?php esc_html_e( 'Type', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][type]">
					<?php foreach ( $types as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $type, $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Placeholder', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][placeholder]" value="<?php echo esc_attr( isset( $field['placeholder'] ) ? $field['placeholder'] : '' ); ?>">
			</label>
			<label><?php esc_html_e( 'Options (select/radio, one per line or comma)', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][options]" value="<?php echo esc_attr( isset( $field['options'] ) && is_string( $field['options'] ) ? $field['options'] : '' ); ?>" placeholder="Basic, Pro">
			</label>
			<label><?php esc_html_e( 'Default value', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][default]" value="<?php echo esc_attr( isset( $field['default'] ) ? $field['default'] : '' ); ?>" placeholder="Basic">
			</label>
			<label><?php esc_html_e( 'Show only when (source)', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" list="checkflow-source-keys" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][show_if_source]" value="<?php echo esc_attr( isset( $field['show_if']['source'] ) ? $field['show_if']['source'] : '' ); ?>" placeholder="field.plan">
			</label>
			<label><?php esc_html_e( 'Operator', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][show_if_operator]">
					<option value=""><?php esc_html_e( 'Always show', 'checkflow' ); ?></option>
					<?php foreach ( Checkflow_Conditions::operators() as $op_key => $op_label ) : ?>
						<option value="<?php echo esc_attr( $op_key ); ?>" <?php selected( isset( $field['show_if']['operator'] ) ? $field['show_if']['operator'] : '', $op_key ); ?>><?php echo esc_html( $op_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Value', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][show_if_value]" value="<?php echo esc_attr( isset( $field['show_if']['value'] ) ? $field['show_if']['value'] : '' ); ?>">
			</label>
			<label class="checkflow-check"><input type="checkbox" name="steps[<?php echo esc_attr( (string) $i ); ?>][form_fields][{{ff}}][required]" value="1" <?php checked( ! empty( $field['required'] ) ); ?>> <?php esc_html_e( 'Required', 'checkflow' ); ?></label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
		</div>
		<?php
		echo str_replace( '{{ff}}', esc_attr( (string) $ff ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Prefill rule row.
	 *
	 * @param int|string $i    Step index.
	 * @param array|null $rule Rule config.
	 * @param string     $p    Row key.
	 * @return void
	 */
	protected static function prefill_row( $i, $rule, $p = '{{p}}' ) {
		$rule   = is_array( $rule ) ? $rule : array();
		$source = isset( $rule['source'] ) ? $rule['source'] : 'query';
		$sources = array(
			'query'   => __( 'Query string', 'checkflow' ),
			'post'    => __( 'POST data', 'checkflow' ),
			'cookie'  => __( 'Cookie', 'checkflow' ),
			'session' => __( 'Data from a previous step', 'checkflow' ),
		);
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-prefill-row">
			<label><?php esc_html_e( 'Source', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][prefill][{{p}}][source]">
					<?php foreach ( $sources as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $source, $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'Parameter', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][prefill][{{p}}][key]" value="<?php echo esc_attr( isset( $rule['key'] ) ? $rule['key'] : '' ); ?>" placeholder="utm_campaign">
			</label>
			<label><?php esc_html_e( 'Field selector or name', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][prefill][{{p}}][target]" value="<?php echo esc_attr( isset( $rule['target'] ) ? $rule['target'] : '' ); ?>" placeholder="#billing_phone">
			</label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
		</div>
		<?php
		echo str_replace( '{{p}}', esc_attr( (string) $p ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Branch (redirect + webhook) row.
	 *
	 * @param int|string $i      Step index.
	 * @param array|null $branch Branch config.
	 * @param string     $br     Row key.
	 * @return void
	 */
	protected static function branch_row( $i, $branch, $br = '{{br}}' ) {
		$branch = is_array( $branch ) ? $branch : array();
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-branch-row">
			<label><?php esc_html_e( 'Branch name', 'checkflow' ); ?>
				<input type="text" name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][label]" value="<?php echo esc_attr( isset( $branch['label'] ) ? $branch['label'] : '' ); ?>" placeholder="Pro lead">
			</label>
			<label><?php esc_html_e( 'Then go to step', 'checkflow' ); ?>
				<?php echo self::step_select( 'steps[' . $i . '][branches][{{br}}][redirect_step]', isset( $branch['redirect_step'] ) ? (string) $branch['redirect_step'] : '', __( '— Keep the normal next step —', 'checkflow' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</label>
			<label><?php esc_html_e( 'Webhook URL', 'checkflow' ); ?>
				<input type="url" name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][webhook_url]" value="<?php echo esc_attr( isset( $branch['webhook_url'] ) ? $branch['webhook_url'] : '' ); ?>" placeholder="https://example.com/hooks/lead">
			</label>
			<label><?php esc_html_e( 'Method', 'checkflow' ); ?>
				<select name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][webhook_method]">
					<option value="POST" <?php selected( isset( $branch['webhook_method'] ) ? $branch['webhook_method'] : 'POST', 'POST' ); ?>>POST</option>
					<option value="GET" <?php selected( isset( $branch['webhook_method'] ) ? $branch['webhook_method'] : 'POST', 'GET' ); ?>>GET</option>
				</select>
			</label>
			<label class="checkflow-wide"><?php esc_html_e( 'Rules (JSON, empty = always)', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][rules]" value="<?php echo esc_attr( isset( $branch['rules'] ) ? self::json_text( $branch['rules'] ) : '' ); ?>" placeholder='{"all":[{"source":"data.plan","operator":"is","value":"pro"}]}'>
			</label>
			<label class="checkflow-wide"><?php esc_html_e( 'Payload override (JSON)', 'checkflow' ); ?>
				<input type="text" class="checkflow-mono" name="steps[<?php echo esc_attr( (string) $i ); ?>][branches][{{br}}][payload]" value="<?php echo esc_attr( isset( $branch['payload'] ) ? self::json_text( $branch['payload'] ) : '' ); ?>" placeholder='{"crm":{"email":"{{data.email}}"}}'>
			</label>
			<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
		</div>
		<?php
		echo str_replace( '{{br}}', esc_attr( (string) $br ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Convert stored condition rules back into repeater rows.
	 *
	 * @param mixed $rules       Stored rules.
	 * @param bool  $with_target Whether the rules hide/allow named targets.
	 * @return array
	 */
	protected static function rules_to_rows( $rules, $with_target ) {
		$rows = array();
		if ( ! is_array( $rules ) ) {
			return $rows;
		}
		if ( ! $with_target ) {
			$flat = isset( $rules['all'] ) && is_array( $rules['all'] ) ? $rules['all'] : array();
			if ( ! $flat && isset( $rules['source'] ) ) {
				$flat = array( $rules );
			}
			$seen = array();
			foreach ( $flat as $rule ) {
				$row = self::row_from_rule( $rule );
				if ( ! $row ) {
					continue;
				}
				// Stores written before the dedupe fix can hold the same rule
				// several times; show it once so one save collapses it.
				$signature = self::rule_signature( $rule );
				if ( isset( $seen[ $signature ] ) ) {
					continue;
				}
				$seen[ $signature ] = true;
				$rows[]             = $row;
			}
			return $rows;
		}
		$seen = array();
		foreach ( $rules as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$inner = isset( $entry['rules'] ) && is_array( $entry['rules'] ) ? $entry['rules'] : array();
			$flat  = isset( $inner['all'] ) && is_array( $inner['all'] ) ? $inner['all'] : array();
			if ( ! $flat && isset( $inner['source'] ) ) {
				$flat = array( $inner );
			}
			// A row carries exactly one rule with targets. Entries with more
			// rules stay in the JSON box instead of being truncated here.
			if ( 1 !== count( $flat ) ) {
				continue;
			}
			$row = self::row_from_rule( reset( $flat ) );
			if ( ! $row ) {
				continue;
			}
			$signature = self::entry_signature( $entry );
			if ( isset( $seen[ $signature ] ) ) {
				continue;
			}
			$seen[ $signature ] = true;
			$targets            = array();
			if ( ! empty( $entry['hide'] ) ) {
				$row['action'] = 'hide';
				$targets       = (array) $entry['hide'];
			} elseif ( ! empty( $entry['allow'] ) ) {
				$row['action'] = 'allow';
				$targets       = (array) $entry['allow'];
			}
			$row['targets'] = implode( ', ', array_map( 'strval', $targets ) );
			$rows[]         = $row;
		}
		return $rows;
	}

	/**
	 * The part of a rule set that the builder rows do not already show.
	 *
	 * The advanced textareas are prefilled from storage, so echoing the rows
	 * back into them made every save append those rows again. Only rules with
	 * no row representation are rendered there, and saving merges the two
	 * halves with duplicates removed.
	 *
	 * @param mixed $rules       Stored rules.
	 * @param bool  $with_target Whether the rules target gateways/methods.
	 * @return array
	 */
	protected static function rules_remainder( $rules, $with_target ) {
		if ( ! is_array( $rules ) || ! $rules ) {
			return array();
		}
		if ( ! $with_target ) {
			if ( isset( $rules['source'] ) ) {
				return array();
			}
			if ( ! isset( $rules['all'] ) || ! is_array( $rules['all'] ) ) {
				return $rules;
			}
			$rest = $rules;
			unset( $rest['all'] );
			return $rest;
		}
		$keep = array();
		foreach ( $rules as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$inner = isset( $entry['rules'] ) && is_array( $entry['rules'] ) ? $entry['rules'] : array();
			$flat  = isset( $inner['all'] ) && is_array( $inner['all'] ) ? $inner['all'] : array();
			if ( ! $flat && isset( $inner['source'] ) ) {
				$flat = array( $inner );
			}
			$has_targets = ! empty( $entry['hide'] ) || ! empty( $entry['allow'] );
			if ( 1 === count( $flat ) && $has_targets ) {
				continue;
			}
			$keep[] = $entry;
		}
		return $keep;
	}

	/**
	 * Stable identity of a single rule, for de-duplication.
	 *
	 * @param mixed $rule Rule.
	 * @return string
	 */
	protected static function rule_signature( $rule ) {
		if ( ! is_array( $rule ) || empty( $rule['source'] ) ) {
			return '';
		}
		$value = isset( $rule['value'] ) ? $rule['value'] : '';
		if ( is_array( $value ) ) {
			$value = array_map( 'strval', $value );
			sort( $value );
		} else {
			$value = trim( (string) $value );
		}
		return strtolower( (string) $rule['source'] ) . '|' . ( isset( $rule['operator'] ) ? (string) $rule['operator'] : 'is' ) . '|' . wp_json_encode( $value );
	}

	/**
	 * Stable identity of a gateway/shipping rule entry.
	 *
	 * @param mixed $entry Entry.
	 * @return string
	 */
	protected static function entry_signature( $entry ) {
		$inner = isset( $entry['rules'] ) && is_array( $entry['rules'] ) ? $entry['rules'] : array();
		$flat  = isset( $inner['all'] ) && is_array( $inner['all'] ) ? $inner['all'] : array();
		if ( ! $flat && isset( $inner['source'] ) ) {
			$flat = array( $inner );
		}
		$rules = array();
		foreach ( $flat as $rule ) {
			$rules[] = self::rule_signature( $rule );
		}
		sort( $rules );
		$hide  = array_map( 'strval', (array) ( isset( $entry['hide'] ) ? $entry['hide'] : array() ) );
		$allow = array_map( 'strval', (array) ( isset( $entry['allow'] ) ? $entry['allow'] : array() ) );
		sort( $hide );
		sort( $allow );
		return implode( ';', $rules ) . '|h:' . implode( ',', $hide ) . '|a:' . implode( ',', $allow );
	}

	/**
	 * Remove repeated rules, keeping the first occurrence and order.
	 *
	 * @param array $rules Flat rule list.
	 * @return array
	 */
	protected static function dedupe_rules( $rules ) {
		$clean = array();
		$seen  = array();
		foreach ( (array) $rules as $rule ) {
			$signature = self::rule_signature( $rule );
			if ( '' === $signature || isset( $seen[ $signature ] ) ) {
				continue;
			}
			$seen[ $signature ] = true;
			$clean[]            = $rule;
		}
		return $clean;
	}

	/**
	 * Remove repeated gateway/shipping entries, keeping the first occurrence.
	 *
	 * @param array $entries Entries.
	 * @return array
	 */
	protected static function dedupe_entries( $entries ) {
		$clean = array();
		$seen  = array();
		foreach ( (array) $entries as $entry ) {
			$signature = self::entry_signature( $entry );
			if ( isset( $seen[ $signature ] ) ) {
				continue;
			}
			$seen[ $signature ] = true;
			$clean[]            = $entry;
		}
		return $clean;
	}

	/**
	 * A single condition rule as a repeater row.
	 *
	 * @param mixed $rule Rule.
	 * @return array
	 */
	protected static function row_from_rule( $rule ) {
		if ( ! is_array( $rule ) || empty( $rule['source'] ) ) {
			return array();
		}
		$value = isset( $rule['value'] ) ? $rule['value'] : '';
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( 'strval', $value ) );
		}
		return array(
			'source'   => (string) $rule['source'],
			'operator' => isset( $rule['operator'] ) ? (string) $rule['operator'] : 'is',
			'value'    => (string) $value,
		);
	}

	/**
	 * Condition rule editor row.
	 *
	 * @param int|string $i           Step index.
	 * @param string     $group       Repeater group name.
	 * @param array|null $rule        Rule values.
	 * @param string|int $row_key     Row placeholder.
	 * @param bool       $with_target Whether the row targets gateways/methods.
	 * @return void
	 */
	protected static function rule_row( $i, $group, $rule, $row_key = '{{r}}', $with_target = false ) {
		$rule    = is_array( $rule ) ? $rule : array();
		$source  = isset( $rule['source'] ) ? (string) $rule['source'] : '';
		$action  = isset( $rule['action'] ) ? (string) $rule['action'] : 'hide';
		$targets = isset( $rule['targets'] ) ? $rule['targets'] : '';
		$targets = is_array( $targets ) ? $targets : array_filter( array_map( 'trim', explode( ',', (string) $targets ) ) );
		$choices = array();
		if ( $with_target ) {
			$choices = 'payment_rows' === $group ? Checkflow_Rules::gateway_choices() : Checkflow_Rules::shipping_choices();
		}
		$name = 'steps[' . $i . '][' . $group . '][{{r}}]';
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-rule-row checkflow-condition-row">
			<div class="checkflow-condition">
				<span class="checkflow-condition__prefix"><?php esc_html_e( 'If', 'checkflow' ); ?></span>
				<label class="checkflow-condition__source-wrap">
					<span class="screen-reader-text"><?php esc_html_e( 'Field or value', 'checkflow' ); ?></span>
					<?php echo self::source_select( $name, $source ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<?php echo self::condition_controls( $name, $rule ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php if ( $with_target ) : ?>
					<label class="checkflow-condition__action">
						<span class="screen-reader-text"><?php esc_html_e( 'Action', 'checkflow' ); ?></span>
						<select name="<?php echo esc_attr( $name ); ?>[action]">
							<option value="hide" <?php selected( $action, 'hide' ); ?>><?php esc_html_e( 'hide', 'checkflow' ); ?></option>
							<option value="allow" <?php selected( $action, 'allow' ); ?>><?php esc_html_e( 'allow only', 'checkflow' ); ?></option>
						</select>
					</label>
					<label class="checkflow-condition__targets">
						<span class="checkflow-condition__targets-label"><?php esc_html_e( 'Methods', 'checkflow' ); ?></span>
						<select multiple size="<?php echo esc_attr( (string) min( 5, max( 2, count( $choices ) ) ) ); ?>" name="<?php echo esc_attr( $name ); ?>[targets][]">
							<?php foreach ( $choices as $choice_id => $choice_label ) : ?>
								<option value="<?php echo esc_attr( $choice_id ); ?>" <?php selected( in_array( $choice_id, $targets, true ) ); ?>><?php echo esc_html( $choice_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
				<?php endif; ?>
				<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span> <span class="screen-reader-text"><?php esc_html_e( 'Remove rule', 'checkflow' ); ?></span></button>
			</div>
			<p class="checkflow-condition__summary" data-condition-summary aria-live="polite"></p>
		</div>
		<?php
		echo str_replace( '{{r}}', esc_attr( (string) $row_key ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Coupon rules normalized for the editor rows.
	 *
	 * @param array $rules Stored rules (one condition + coupon code each).
	 * @return array[]
	 */
	protected static function coupon_rows( $rules ) {
		$rows = array();
		foreach ( (array) $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['code'] ) ) {
				continue;
			}
			$value = isset( $rule['value'] ) ? $rule['value'] : '';
			if ( is_array( $value ) ) {
				$value = implode( ', ', $value );
			}
			$rows[] = array(
				'source'   => isset( $rule['source'] ) ? (string) $rule['source'] : '',
				'operator' => isset( $rule['operator'] ) ? (string) $rule['operator'] : 'is',
				'value'    => (string) $value,
				'code'     => (string) $rule['code'],
			);
		}
		return $rows;
	}

	/**
	 * Coupon rule editor row.
	 *
	 * @param int|string $i   Step index.
	 * @param array|null $row Row values.
	 * @param string|int $cr  Row placeholder.
	 * @return void
	 */
	protected static function coupon_row( $i, $row, $cr = '{{r}}' ) {
		$row   = is_array( $row ) ? $row : array();
		$code  = isset( $row['code'] ) ? (string) $row['code'] : '';
		$name  = 'steps[' . $i . '][coupon_rows][{{r}}]';
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-rule-row checkflow-coupon-row checkflow-condition-row">
			<div class="checkflow-condition">
				<span class="checkflow-condition__prefix"><?php esc_html_e( 'If', 'checkflow' ); ?></span>
				<label class="checkflow-condition__source-wrap">
					<span class="screen-reader-text"><?php esc_html_e( 'Field or value', 'checkflow' ); ?></span>
					<?php echo self::source_select( $name, isset( $row['source'] ) ? (string) $row['source'] : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<?php echo self::condition_controls( $name, $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<label class="checkflow-condition__code">
					<span><?php esc_html_e( 'apply coupon', 'checkflow' ); ?></span>
					<input type="text" class="checkflow-mono" name="<?php echo esc_attr( $name ); ?>[code]" value="<?php echo esc_attr( $code ); ?>" placeholder="SAVE10">
				</label>
				<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span> <span class="screen-reader-text"><?php esc_html_e( 'Remove rule', 'checkflow' ); ?></span></button>
			</div>
			<p class="checkflow-condition__summary" data-condition-summary aria-live="polite"></p>
		</div>
		<?php
		echo str_replace( '{{r}}', esc_attr( (string) $cr ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Field visibility row.
	 *
	 * @param int|string $i     Step index.
	 * @param array|null $row   Row values.
	 * @param string|int $fc    Row placeholder.
	 * @return void
	 */
	protected static function field_condition_row( $i, $row, $fc = '{{fc}}' ) {
		$row   = is_array( $row ) ? $row : array();
		$field = isset( $row['field'] ) ? (string) $row['field'] : '';
		$name  = 'steps[' . $i . '][field_rules][conditional][{{fc}}]';
		ob_start();
		?>
		<div class="checkflow-repeater-row checkflow-rule-row checkflow-fieldcond-row checkflow-condition-row">
			<div class="checkflow-condition">
				<span class="checkflow-condition__prefix"><?php esc_html_e( 'Show', 'checkflow' ); ?></span>
				<label class="checkflow-condition__field-pick">
					<span class="screen-reader-text"><?php esc_html_e( 'Checkout field', 'checkflow' ); ?></span>
					<select name="<?php echo esc_attr( $name ); ?>[field]">
						<option value=""><?php esc_html_e( '— Pick a field —', 'checkflow' ); ?></option>
						<?php foreach ( Checkflow_Fields::known_fields() as $field_key => $field_label ) : ?>
							<option value="<?php echo esc_attr( $field_key ); ?>" <?php selected( $field, $field_key ); ?>><?php echo esc_html( $field_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<span class="checkflow-condition__prefix"><?php esc_html_e( 'when', 'checkflow' ); ?></span>
				<label class="checkflow-condition__source-wrap">
					<span class="screen-reader-text"><?php esc_html_e( 'Field or value', 'checkflow' ); ?></span>
					<?php echo self::source_select( $name, isset( $row['source'] ) ? (string) $row['source'] : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</label>
				<?php echo self::condition_controls( $name, $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<button type="button" class="button-link checkflow-remove-row"><span class="dashicons dashicons-trash" aria-hidden="true"></span> <span class="screen-reader-text"><?php esc_html_e( 'Remove rule', 'checkflow' ); ?></span></button>
			</div>
			<p class="checkflow-condition__summary" data-condition-summary aria-live="polite"></p>
		</div>
		<?php
		echo str_replace( '{{fc}}', esc_attr( (string) $fc ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * WooCommerce fields available as mapping targets.
	 *
	 * @return array<string,string>
	 */
	protected static function field_targets() {
		$targets = array(
			'billing_first_name' => __( 'Billing: first name', 'checkflow' ),
			'billing_last_name'  => __( 'Billing: last name', 'checkflow' ),
			'billing_company'    => __( 'Billing: company', 'checkflow' ),
			'billing_country'    => __( 'Billing: country', 'checkflow' ),
			'billing_address_1'  => __( 'Billing: address line 1', 'checkflow' ),
			'billing_address_2'  => __( 'Billing: address line 2', 'checkflow' ),
			'billing_city'       => __( 'Billing: city', 'checkflow' ),
			'billing_state'      => __( 'Billing: state', 'checkflow' ),
			'billing_postcode'   => __( 'Billing: postcode', 'checkflow' ),
			'billing_phone'      => __( 'Billing: phone', 'checkflow' ),
			'billing_email'      => __( 'Billing: email', 'checkflow' ),
			'shipping_first_name' => __( 'Shipping: first name', 'checkflow' ),
			'shipping_last_name' => __( 'Shipping: last name', 'checkflow' ),
			'shipping_address_1' => __( 'Shipping: address line 1', 'checkflow' ),
			'shipping_city'      => __( 'Shipping: city', 'checkflow' ),
			'shipping_postcode'  => __( 'Shipping: postcode', 'checkflow' ),
			'shipping_phone'     => __( 'Shipping: phone', 'checkflow' ),
			'order_comments'     => __( 'Order notes', 'checkflow' ),
		);

		/**
		 * Filter the checkout fields offered as mapping targets.
		 *
		 * @param array $targets Field key => label.
		 */
		return apply_filters( 'checkflow_field_map_targets', $targets );
	}

	/**
	 * Product <option> list.
	 *
	 * @param int $selected Selected product.
	 * @return string
	 */
	protected static function product_options( $selected ) {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return '';
		}
		$products = wc_get_products(
			array(
				'limit'   => 300,
				'status'  => array( 'publish', 'draft' ),
				'orderby' => 'title',
				'order'   => 'ASC',
			)
		);
		$html = '';
		foreach ( $products as $product ) {
			$html .= '<option value="' . esc_attr( (string) $product->get_id() ) . '" ' . selected( $selected, $product->get_id(), false ) . '>' . esc_html( $product->get_name() . ' (#' . $product->get_id() . ')' ) . '</option>';
		}
		return $html;
	}

	/**
	 * Encode JSON for a textarea/input.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	protected static function json_text( $value ) {
		if ( ! $value ) {
			return '';
		}
		return (string) wp_json_encode( $value );
	}

	/**
	 * Statistics screen.
	 *
	 * @return void
	 */
	public static function screen_stats() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::notice();
		$funnels   = Checkflow_Repository::all();
		$funnel_id = isset( $_GET['funnel_id'] ) ? (int) $_GET['funnel_id'] : ( $funnels ? $funnels[0]->id : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$days      = isset( $_GET['days'] ) ? max( 1, (int) $_GET['days'] ) : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$funnel    = $funnel_id ? Checkflow_Repository::get( $funnel_id ) : null;
		$fresh     = isset( $_GET['cf_refresh'] ) && '1' === (string) $_GET['cf_refresh']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$totals    = $funnel ? Checkflow_Stats::cached_totals( $funnel_id, $days, $fresh ) : array();
		$steps     = $funnel ? Checkflow_Stats::cached_steps( $funnel_id, $days, $fresh ) : array();
		?>
		<div class="wrap checkflow-admin">
			<h1 class="checkflow-title"><span class="dashicons dashicons-chart-area" aria-hidden="true"></span> <?php esc_html_e( 'Funnel statistics', 'checkflow' ); ?></h1>

			<form method="get" class="checkflow-filters">
				<input type="hidden" name="page" value="checkflow-stats">
				<label><?php esc_html_e( 'Funnel', 'checkflow' ); ?>
					<select name="funnel_id">
						<?php foreach ( $funnels as $item ) : ?>
							<option value="<?php echo esc_attr( (string) $item->id ); ?>" <?php selected( $funnel_id, $item->id ); ?>><?php echo esc_html( $item->name ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label><?php esc_html_e( 'Period', 'checkflow' ); ?>
					<select name="days">
						<?php foreach ( array( 7 => __( 'Last 7 days', 'checkflow' ), 30 => __( 'Last 30 days', 'checkflow' ), 90 => __( 'Last 90 days', 'checkflow' ), 365 => __( 'Last year', 'checkflow' ) ) as $value => $label ) : ?>
							<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( $days, $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button class="button"><?php esc_html_e( 'Apply', 'checkflow' ); ?></button>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-filters">
				<?php wp_nonce_field( 'checkflow_repair_revenue' ); ?>
				<input type="hidden" name="action" value="checkflow_repair_revenue">
				<input type="hidden" name="funnel_id" value="<?php echo esc_attr( (string) $funnel_id ); ?>">
				<button class="button"><span class="dashicons dashicons-update" aria-hidden="true"></span> <?php esc_html_e( 'Repair revenue', 'checkflow' ); ?></button>
				<span class="description"><?php esc_html_e( 'Re-syncs recorded revenue with refunds, cancellations and current order totals for every tracked order.', 'checkflow' ); ?></span>
			</form>

			<?php if ( ! $funnel ) : ?>
				<p><?php esc_html_e( 'Create a funnel first.', 'checkflow' ); ?></p>
			<?php else : ?>
				<div class="checkflow-kpis">
					<div class="checkflow-kpi"><span class="dashicons dashicons-visibility" aria-hidden="true"></span><strong><?php echo esc_html( number_format_i18n( $totals['visitors'] ) ); ?></strong><small><?php esc_html_e( 'Visitors', 'checkflow' ); ?></small></div>
					<div class="checkflow-kpi"><span class="dashicons dashicons-cart" aria-hidden="true"></span><strong><?php echo esc_html( number_format_i18n( $totals['orders'] ) ); ?></strong><small><?php esc_html_e( 'Orders', 'checkflow' ); ?></small></div>
					<div class="checkflow-kpi"><span class="dashicons dashicons-chart-line" aria-hidden="true"></span><strong><?php echo esc_html( number_format_i18n( $totals['conversion'], 2 ) ); ?>%</strong><small><?php esc_html_e( 'Conversion', 'checkflow' ); ?></small></div>
					<div class="checkflow-kpi"><span class="dashicons dashicons-money-alt" aria-hidden="true"></span><strong><?php echo wp_kses_post( checkflow_price( $totals['revenue'] ) ); ?></strong><small><?php esc_html_e( 'Revenue', 'checkflow' ); ?></small></div>
					<div class="checkflow-kpi"><span class="dashicons dashicons-plus-alt" aria-hidden="true"></span><strong><?php echo esc_html( number_format_i18n( $totals['offers'] ) ); ?></strong><small><?php esc_html_e( 'Offers accepted', 'checkflow' ); ?></small></div>
				</div>

				<?php foreach ( $steps as $row ) : ?>
					<?php
					$step      = $row['step'];
					$variants  = $step->variants();
					$control   = null;
					$best_p    = 1.0;
					foreach ( $variants as $variant ) {
						$views = isset( $row['variants'][ $variant->id ] ) ? $row['variants'][ $variant->id ]['views'] : 0;
						if ( null === $control ) {
							$control = array( 'orders' => isset( $row['variants'][ $variant->id ] ) ? $row['variants'][ $variant->id ]['orders'] : 0, 'views' => $views );
						}
					}
					$max_views = 0;
					foreach ( $row['variants'] as $variant_row ) {
						$max_views = max( $max_views, (int) $variant_row['views'] );
					}
					?>
					<div class="checkflow-card">
						<div class="checkflow-step__head">
							<strong><?php echo esc_html( $step->title ? $step->title : $step->key ); ?></strong>
							<span class="checkflow-pill"><?php echo esc_html( $step->type ); ?></span>
							<span class="checkflow-stat"><?php echo esc_html( number_format_i18n( $row['views'] ) ); ?> <?php esc_html_e( 'views', 'checkflow' ); ?></span>
							<span class="checkflow-stat"><?php echo esc_html( number_format_i18n( $row['orders'] ) ); ?> <?php esc_html_e( 'orders', 'checkflow' ); ?></span>
							<span class="checkflow-stat"><?php echo wp_kses_post( checkflow_price( $row['revenue'] ) ); ?></span>
						</div>
						<table class="widefat checkflow-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Variant', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Traffic', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Views', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Orders', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'CVR', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Uplift', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Confidence', 'checkflow' ); ?></th>
									<th></th>
								</tr>
							</thead>
							<tbody>
							<?php
							foreach ( $variants as $variant ) :
								$v           = isset( $row['variants'][ $variant->id ] ) ? $row['variants'][ $variant->id ] : array( 'views' => 0, 'orders' => 0, 'revenue' => 0 );
								$views       = (int) $v['views'];
								$orders      = (int) $v['orders'];
								$cvr         = $views > 0 ? ( $orders / $views ) * 100 : 0;
								$control_cvr = $control && $control['views'] > 0 ? ( $control['orders'] / $control['views'] ) * 100 : null;
								$uplift      = null !== $control_cvr && $control_cvr > 0 ? ( ( $cvr - $control_cvr ) / $control_cvr ) * 100 : null;
								$p           = $control ? Checkflow_Stats::p_value( (int) $control['orders'], (int) $control['views'], $orders, $views ) : 1.0;
								?>
								<tr>
									<td>
										<strong><?php echo esc_html( $variant->label ? $variant->label : __( 'Control', 'checkflow' ) ); ?></strong>
										<a class="checkflow-preview-link" target="_blank" rel="noopener" href="<?php echo esc_url( Checkflow_Variants::preview_url( $step, $variant ) ); ?>"><?php esc_html_e( 'preview', 'checkflow' ); ?></a>
									</td>
									<td>
										<span class="checkflow-bar"><span style="width:<?php echo esc_attr( $max_views > 0 ? round( ( $views / $max_views ) * 100 ) : 0 ); ?>%"></span></span>
										<?php echo esc_html( (string) $variant->weight ); ?>%
									</td>
									<td><?php echo esc_html( number_format_i18n( $views ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $orders ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $cvr, 2 ) ); ?>%</td>
									<td><?php echo null === $uplift ? '—' : esc_html( ( $uplift > 0 ? '+' : '' ) . number_format_i18n( $uplift, 1 ) . '%' ); ?></td>
									<td><?php echo esc_html( number_format_i18n( ( 1 - $p ) * 100, 1 ) ); ?>%</td>
									<td><?php echo wp_kses_post( checkflow_price( (float) $v['revenue'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endforeach; ?>

				<?php $sources = Checkflow_Stats::sources( $funnel_id, $days ); ?>
				<?php if ( $sources ) : ?>
					<div class="checkflow-card">
						<div class="checkflow-step__head">
							<strong><?php esc_html_e( 'Revenue by traffic source', 'checkflow' ); ?></strong>
							<span class="checkflow-stat"><?php esc_html_e( 'First touch, 30-day cookie', 'checkflow' ); ?></span>
						</div>
						<table class="widefat checkflow-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Source', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Visitors', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Orders', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'CVR', 'checkflow' ); ?></th>
									<th><?php esc_html_e( 'Revenue', 'checkflow' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $sources as $source_row ) : ?>
								<tr>
									<td><strong><?php echo esc_html( Checkflow_Attribution::label( $source_row['source'] ) ); ?></strong></td>
									<td><?php echo esc_html( number_format_i18n( $source_row['visitors'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $source_row['orders'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $source_row['cvr'], 2 ) ); ?>%</td>
									<td><?php echo wp_kses_post( checkflow_price( $source_row['revenue'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						<p class="description"><?php esc_html_e( 'utm_source/medium or the external referrer of the first visit. Use “Traffic source (first touch)” in any rule to target these visitors later in the journey.', 'checkflow' ); ?></p>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Settings screen.
	 *
	 * @return void
	 */
	public static function screen_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$settings = checkflow_settings();
		self::notice();
		?>
		<div class="wrap checkflow-admin">
			<h1 class="checkflow-title"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span> <?php esc_html_e( 'Checkflow settings', 'checkflow' ); ?></h1>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="checkflow-editor">
				<?php wp_nonce_field( 'checkflow_save_settings' ); ?>
				<input type="hidden" name="action" value="checkflow_save_settings">

				<div class="checkflow-card">
					<h2><span class="dashicons dashicons-smartphone" aria-hidden="true"></span> <?php esc_html_e( 'SMS gateway (phone codes)', 'checkflow' ); ?></h2>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Gateway', 'checkflow' ); ?>
							<select name="settings[sms_gateway]">
								<option value="log" <?php selected( $settings['sms_gateway'], 'log' ); ?>><?php esc_html_e( 'Log only (development)', 'checkflow' ); ?></option>
								<option value="http" <?php selected( $settings['sms_gateway'], 'http' ); ?>><?php esc_html_e( 'HTTP API (any provider)', 'checkflow' ); ?></option>
								<option value="none" <?php selected( $settings['sms_gateway'], 'none' ); ?>><?php esc_html_e( 'Disabled', 'checkflow' ); ?></option>
							</select>
						</label>
						<label><?php esc_html_e( 'Endpoint URL', 'checkflow' ); ?>
							<input type="url" name="settings[sms_endpoint]" value="<?php echo esc_attr( $settings['sms_endpoint'] ); ?>" placeholder="https://api.provider.com/messages">
						</label>
						<label><?php esc_html_e( 'HTTP method', 'checkflow' ); ?>
							<select name="settings[sms_method]">
								<?php foreach ( array( 'POST', 'PUT', 'PATCH', 'GET' ) as $method ) : ?>
									<option value="<?php echo esc_attr( $method ); ?>" <?php selected( $settings['sms_method'], $method ); ?>><?php echo esc_html( $method ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label><?php esc_html_e( 'Default country (E.164)', 'checkflow' ); ?>
							<input type="text" name="settings[default_country]" value="<?php echo esc_attr( $settings['default_country'] ); ?>" placeholder="US" maxlength="2">
						</label>
						<label><?php esc_html_e( 'Provider preset', 'checkflow' ); ?>
							<select name="settings[sms_preset]">
								<?php foreach ( Checkflow_Sms::presets() as $preset_id => $preset ) : ?>
									<option value="<?php echo esc_attr( $preset_id ); ?>" <?php selected( $settings['sms_preset'], $preset_id ); ?>><?php echo esc_html( $preset['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label><?php esc_html_e( 'API key / account SID', 'checkflow' ); ?>
							<input type="text" name="settings[sms_api_key]" value="<?php echo esc_attr( $settings['sms_api_key'] ); ?>" autocomplete="off">
						</label>
						<label><?php esc_html_e( 'API secret (Twilio auth token)', 'checkflow' ); ?>
							<input type="password" name="settings[sms_secret]" value="<?php echo esc_attr( $settings['sms_secret'] ); ?>" autocomplete="new-password">
						</label>
						<label><?php esc_html_e( 'Sender / from number', 'checkflow' ); ?>
							<input type="text" name="settings[sms_from]" value="<?php echo esc_attr( $settings['sms_from'] ); ?>" placeholder="+15551234567">
						</label>
					</div>
					<label class="checkflow-textarea"><?php esc_html_e( 'Headers (one per line: Name: Value)', 'checkflow' ); ?>
						<textarea name="settings[sms_headers]" rows="3" class="checkflow-mono" placeholder="Authorization: Bearer YOUR_KEY"><?php echo esc_textarea( $settings['sms_headers'] ); ?></textarea>
					</label>
					<label class="checkflow-textarea"><?php esc_html_e( 'Request body template', 'checkflow' ); ?>
						<textarea name="settings[sms_body]" rows="3" class="checkflow-mono"><?php echo esc_textarea( $settings['sms_body'] ); ?></textarea>
					</label>
					<p class="description"><?php esc_html_e( 'Available tokens: {{phone}}, {{message}}, {{code}}, {{api_key}}, {{secret}}, {{from}}. Choosing a preset fills the endpoint, method and body below; saving applies it. Keep API keys here — they are stored in the WordPress options table, not in code.', 'checkflow' ); ?></p>
				</div>

				<div class="checkflow-card">
					<h2><span class="dashicons dashicons-admin-network" aria-hidden="true"></span> <?php esc_html_e( 'Token / JWT login', 'checkflow' ); ?></h2>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Algorithm', 'checkflow' ); ?>
							<select name="settings[jwt_alg]">
								<?php foreach ( array( 'HS256', 'HS384', 'HS512' ) as $alg ) : ?>
									<option value="<?php echo esc_attr( $alg ); ?>" <?php selected( $settings['jwt_alg'], $alg ); ?>><?php echo esc_html( $alg ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label><?php esc_html_e( 'Shared secret', 'checkflow' ); ?>
							<input type="password" name="settings[jwt_secret]" value="<?php echo esc_attr( $settings['jwt_secret'] ); ?>" autocomplete="new-password">
						</label>
						<label><?php esc_html_e( 'Issuer (optional)', 'checkflow' ); ?>
							<input type="text" name="settings[jwt_issuer]" value="<?php echo esc_attr( $settings['jwt_issuer'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Audience (optional)', 'checkflow' ); ?>
							<input type="text" name="settings[jwt_audience]" value="<?php echo esc_attr( $settings['jwt_audience'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Subject claim', 'checkflow' ); ?>
							<input type="text" name="settings[jwt_claim]" value="<?php echo esc_attr( $settings['jwt_claim'] ); ?>" placeholder="sub">
						</label>
					</div>
					<label class="checkflow-switch"><input type="checkbox" name="settings[jwt_provision_users]" value="1" <?php checked( ! empty( $settings['jwt_provision_users'] ) ); ?>><span></span><?php esc_html_e( 'Create a customer account when a token has an unknown phone number', 'checkflow' ); ?></label>
					<label class="checkflow-switch"><input type="checkbox" name="settings[jwt_require_exp]" value="1" <?php checked( ! empty( $settings['jwt_require_exp'] ) ); ?>><span></span><?php esc_html_e( 'Reject tokens without an expiry claim', 'checkflow' ); ?></label>
					<p class="description"><?php esc_html_e( 'For SSO or an external API, hook `checkflow_verify_sso` and return a WP_User for the submitted token.', 'checkflow' ); ?></p>
				</div>

				<div class="checkflow-card">
					<h2><span class="dashicons dashicons-undo" aria-hidden="true"></span> <?php esc_html_e( 'Abandoned checkout recovery', 'checkflow' ); ?></h2>
					<label class="checkflow-switch"><input type="checkbox" name="settings[recovery_enabled]" value="1" <?php checked( ! empty( $settings['recovery_enabled'] ) ); ?>><span></span><?php esc_html_e( 'Capture checkout carts and send one reminder', 'checkflow' ); ?></label>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Send after (minutes)', 'checkflow' ); ?>
							<input type="number" min="5" name="settings[recovery_delay]" value="<?php echo esc_attr( (string) $settings['recovery_delay'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Maximum reminders per cart', 'checkflow' ); ?>
							<input type="number" min="1" max="5" name="settings[recovery_max]" value="<?php echo esc_attr( (string) $settings['recovery_max'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Channel', 'checkflow' ); ?>
							<select name="settings[recovery_channel]">
								<?php foreach ( array( 'email' => __( 'Email', 'checkflow' ), 'sms' => __( 'SMS', 'checkflow' ), 'both' => __( 'Email and SMS', 'checkflow' ) ) as $channel => $channel_label ) : ?>
									<option value="<?php echo esc_attr( $channel ); ?>" <?php selected( $settings['recovery_channel'], $channel ); ?>><?php echo esc_html( $channel_label ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label><?php esc_html_e( 'Delete captured carts after (days)', 'checkflow' ); ?>
							<input type="number" min="1" name="settings[recovery_retention_days]" value="<?php echo esc_attr( (string) $settings['recovery_retention_days'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Email subject', 'checkflow' ); ?>
							<input type="text" name="settings[recovery_subject]" value="<?php echo esc_attr( $settings['recovery_subject'] ); ?>">
						</label>
					</div>
					<label class="checkflow-textarea"><?php esc_html_e( 'Email message', 'checkflow' ); ?>
						<textarea name="settings[recovery_message]" rows="5"><?php echo esc_textarea( $settings['recovery_message'] ); ?></textarea>
					</label>
					<label class="checkflow-textarea"><?php esc_html_e( 'SMS message', 'checkflow' ); ?>
						<textarea name="settings[recovery_sms]" rows="2"><?php echo esc_textarea( $settings['recovery_sms'] ); ?></textarea>
					</label>
					<p class="description"><?php esc_html_e( 'Tokens: {{name}}, {{cart}}, {{total}}, {{link}}, {{site}} (and the short form {site}, {cart}, {total}, {link}). The link restores the cart and keeps the shopper on the same A/B variant. Nothing is sent for a cart whose visitor already completed an order.', 'checkflow' ); ?></p>
				</div>

				<div class="checkflow-card">
					<h2><span class="dashicons dashicons-media-text" aria-hidden="true"></span> <?php esc_html_e( 'Invoice designer', 'checkflow' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Place [checkflow_invoice] on a thank-you or order-received step. The shortcode renders this design with the order it belongs to, plus a download / print button; [checkflow_invoice_button] adds only the button.', 'checkflow' ); ?></p>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Invoice heading', 'checkflow' ); ?>
							<input type="text" name="settings[invoice_heading]" value="<?php echo esc_attr( $settings['invoice_heading'] ); ?>" placeholder="<?php esc_attr_e( 'Invoice', 'checkflow' ); ?>">
						</label>
						<label><?php esc_html_e( 'Accent colour', 'checkflow' ); ?>
							<input type="color" name="settings[invoice_accent]" value="<?php echo esc_attr( $settings['invoice_accent'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Footer line', 'checkflow' ); ?>
							<input type="text" name="settings[invoice_footer]" value="<?php echo esc_attr( $settings['invoice_footer'] ); ?>" placeholder="<?php echo esc_attr( sprintf( /* translators: %s store name */ __( 'Thank you for shopping at %s', 'checkflow' ), get_bloginfo( 'name' ) ) ); ?>">
						</label>
					</div>
					<label class="checkflow-textarea"><?php esc_html_e( 'Note under the totals', 'checkflow' ); ?>
						<textarea name="settings[invoice_note]" rows="2" placeholder="<?php esc_attr_e( 'Payment is due on receipt. Keep this invoice for your records.', 'checkflow' ); ?>"><?php echo esc_textarea( $settings['invoice_note'] ); ?></textarea>
					</label>
					<div class="checkflow-grid">
						<label class="checkflow-switch"><input type="checkbox" name="settings[invoice_show_logo]" value="1" <?php checked( ! empty( $settings['invoice_show_logo'] ) ); ?>><span></span><?php esc_html_e( 'Show the site logo (or the store name)', 'checkflow' ); ?></label>
						<label class="checkflow-switch"><input type="checkbox" name="settings[invoice_show_sku]" value="1" <?php checked( ! empty( $settings['invoice_show_sku'] ) ); ?>><span></span><?php esc_html_e( 'Show product SKUs', 'checkflow' ); ?></label>
					</div>
					<p class="description"><?php esc_html_e( 'Shopper safety: the invoice only renders for the order key in the URL, the order’s customer, or a store manager. Add it to the thank-you step content and it appears as soon as the order exists.', 'checkflow' ); ?></p>
				</div>

				<div class="checkflow-card">
					<h2><span class="dashicons dashicons-database" aria-hidden="true"></span> <?php esc_html_e( 'Data', 'checkflow' ); ?></h2>
					<div class="checkflow-grid">
						<label><?php esc_html_e( 'Guest email domain', 'checkflow' ); ?>
							<input type="text" name="settings[guest_email_domain]" value="<?php echo esc_attr( $settings['guest_email_domain'] ); ?>">
						</label>
						<label><?php esc_html_e( 'Keep analytics for (days)', 'checkflow' ); ?>
							<input type="number" min="7" name="settings[event_retention_days]" value="<?php echo esc_attr( (string) $settings['event_retention_days'] ); ?>">
						</label>
					</div>
					<label class="checkflow-switch"><input type="checkbox" name="settings[delete_data]" value="1" <?php checked( ! empty( $settings['delete_data'] ) ); ?>><span></span><?php esc_html_e( 'Delete all Checkflow data when the plugin is uninstalled', 'checkflow' ); ?></label>
				</div>

				<p class="checkflow-submit"><button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Save settings', 'checkflow' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Save funnel handler.
	 *
	 * @return void
	 */
	public static function save_funnel() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_save_funnel' );

		$id       = isset( $_POST['funnel_id'] ) ? (int) $_POST['funnel_id'] : 0;
		$settings = array(
			'override_checkout' => ! empty( $_POST['settings']['override_checkout'] ) ? 1 : 0,
			'override_cart'     => ! empty( $_POST['settings']['override_cart'] ) ? 1 : 0,
			'progress'          => ! empty( $_POST['settings']['progress'] ) ? 1 : 0,
			'entry_step'        => isset( $_POST['entry_step'] ) ? sanitize_key( wp_unslash( $_POST['entry_step'] ) ) : '',
			'flow_layout'       => self::parse_flow_layout( isset( $_POST['flow_layout'] ) ? wp_unslash( $_POST['flow_layout'] ) : '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'auth'              => array(
				'mode'                   => isset( $_POST['auth']['mode'] ) ? sanitize_key( wp_unslash( $_POST['auth']['mode'] ) ) : 'guest',
				'providers'              => isset( $_POST['auth']['providers'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['auth']['providers'] ) ) : array(),
				'require_verified_phone' => ! empty( $_POST['auth']['require_verified_phone'] ) ? 1 : 0,
				'email_policy'           => isset( $_POST['auth']['email_policy'] ) ? sanitize_key( wp_unslash( $_POST['auth']['email_policy'] ) ) : 'optional',
			),
		);

		$funnel_id = Checkflow_Repository::save(
			array(
				'id'       => $id,
				'name'     => isset( $_POST['name'] ) ? wp_unslash( $_POST['name'] ) : '',
				'slug'     => isset( $_POST['slug'] ) ? wp_unslash( $_POST['slug'] ) : '',
				'status'   => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'active',
				'priority' => isset( $_POST['priority'] ) ? (int) $_POST['priority'] : 10,
				'settings' => $settings,
			)
		);

		if ( ! $funnel_id ) {
			self::redirect( 'error', __( 'The funnel could not be saved.', 'checkflow' ) );
		}

		$steps  = array();
		$errors = array();
		$raw    = isset( $_POST['steps'] ) ? (array) wp_unslash( $_POST['steps'] ) : array();

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || empty( $row['key'] ) ) {
				continue;
			}
			$step_settings = array(
				'body'            => isset( $row['body'] ) ? wp_kses_post( $row['body'] ) : '',
				'hide_default'    => ! empty( $row['hide_default'] ) ? 1 : 0,
				'next_step'       => isset( $row['next_step'] ) ? sanitize_key( $row['next_step'] ) : '',
				'conditions'      => self::parse_step_conditions( $row, $errors ),
				'skip_conditions' => self::parse_skip_conditions( $row, $errors ),
				'field_rules'     => self::parse_field_rules( $row, $errors ),
				'payment_rules'   => self::parse_gateway_rules( $row, 'payment', $errors ),
				'shipping_rules'  => self::parse_gateway_rules( $row, 'shipping', $errors ),
				'coupon_rules'    => self::parse_coupon_rules( $row ),
				'bumps'           => self::parse_repeater( $row, 'bumps', array( 'product_id', 'title', 'price', 'discount_percent', 'description', 'rules' ) ),
				'offers'          => self::parse_repeater( $row, 'offers', array( 'product_id', 'title', 'price', 'description', 'accept_step', 'decline_step', 'rules' ) ),
				'field_map'       => self::parse_field_map( $row ),
				'button'          => self::parse_button( $row ),
				'form_fields'     => self::parse_form_fields( $row ),
				'prefill'         => self::parse_prefill( $row ),
				'branches'        => self::parse_branches( $row, $errors ),
				'custom_css'      => isset( $row['custom_css'] ) ? checkflow_sanitize_css( (string) $row['custom_css'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				'custom_js'       => self::parse_custom_js( $row, $errors ),
			);

			foreach ( $step_settings['bumps'] as &$bump ) {
				if ( isset( $bump['rules'] ) ) {
					$bump['rules'] = self::parse_json_string( $bump['rules'], $errors );
				}
			}
			unset( $bump );
			foreach ( $step_settings['offers'] as &$offer ) {
				if ( isset( $offer['rules'] ) ) {
					$offer['rules'] = self::parse_json_string( $offer['rules'], $errors );
				}
			}
			unset( $offer );

			$variants = array();
			if ( ! empty( $row['variants'] ) && is_array( $row['variants'] ) ) {
				foreach ( $row['variants'] as $variant ) {
					if ( ! is_array( $variant ) ) {
						continue;
					}
					$variant_body = isset( $variant['body'] ) ? wp_kses_post( $variant['body'] ) : '';
					$has_body     = '' !== trim( $variant_body );
					if ( empty( $variant['label'] ) && empty( $variant['id'] ) && ! $has_body ) {
						continue;
					}
					$variant_settings = self::parse_json_string( isset( $variant['settings'] ) ? $variant['settings'] : '', $errors );
					if ( ! is_array( $variant_settings ) ) {
						$variant_settings = array();
					}
					if ( $has_body ) {
						$variant_settings['body'] = $variant_body;
					} else {
						unset( $variant_settings['body'] );
					}
					if ( ! empty( $variant['hide_default'] ) ) {
						$variant_settings['hide_default'] = 1;
					} else {
						unset( $variant_settings['hide_default'] );
					}
					foreach ( array( 'schedule_start', 'schedule_end' ) as $schedule_key ) {
						$raw = isset( $variant[ $schedule_key ] ) ? (string) $variant[ $schedule_key ] : '';
						$ts  = '' !== trim( $raw ) ? Checkflow_Variants::schedule_timestamp( $raw ) : 0;
						if ( $ts ) {
							$variant_settings[ $schedule_key ] = gmdate( 'Y-m-d H:i:s', $ts );
						} else {
							unset( $variant_settings[ $schedule_key ] );
						}
					}
					$variants[] = array(
						'id'       => isset( $variant['id'] ) ? (int) $variant['id'] : 0,
						'label'    => isset( $variant['label'] ) ? sanitize_text_field( $variant['label'] ) : '',
						'weight'   => isset( $variant['weight'] ) ? max( 0, (int) $variant['weight'] ) : 50,
						'settings' => $variant_settings,
					);
				}
			}
			if ( empty( $variants ) ) {
				$variants[] = array( 'label' => __( 'Control', 'checkflow' ), 'weight' => 100, 'settings' => array() );
			}

			$steps[] = array(
				'key'      => sanitize_key( $row['key'] ),
				'type'     => isset( $row['type'] ) ? sanitize_key( $row['type'] ) : 'custom',
				'title'    => isset( $row['title'] ) ? sanitize_text_field( $row['title'] ) : '',
				'page_id'  => isset( $row['page_id'] ) ? (int) $row['page_id'] : 0,
				'settings' => $step_settings,
				'variants' => $variants,
			);
		}

		if ( $errors ) {
			set_transient( 'checkflow_admin_errors_' . get_current_user_id(), $errors, 60 );
			self::redirect( 'error', implode( ' ', array_unique( $errors ) ), $funnel_id );
		}

		Checkflow_Repository::save_steps( $funnel_id, $steps );
		if ( ! empty( $settings['override_checkout'] ) ) {
			Checkflow_Repository::set_checkout_override( $funnel_id );
		}
		Checkflow_Repository::flush_cache();
		self::redirect( 'saved', __( 'Funnel saved.', 'checkflow' ), $funnel_id );
	}

	/**
	 * Repair recorded revenue for all tracked orders.
	 *
	 * @return void
	 */
	public static function repair_revenue() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_repair_revenue' );

		$result   = Checkflow_Commerce::repair_order_revenue();
		$funnel_id = isset( $_POST['funnel_id'] ) ? (int) $_POST['funnel_id'] : 0;
		$detail    = sprintf(
			/* translators: 1: synced orders, 2: orders no longer found */
			__( '%1$d order(s) synced, %2$d missing.', 'checkflow' ),
			$result['updated'],
			$result['missing']
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => 'checkflow-stats',
					'funnel_id'        => $funnel_id,
					'checkflow_msg'    => 'repaired',
					'checkflow_detail' => rawurlencode( $detail ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Delete funnel handler.
	 *
	 * @return void
	 */
	public static function delete_funnel() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		check_admin_referer( 'checkflow_delete_funnel_' . $id );
		Checkflow_Repository::delete( $id );
		self::redirect( 'deleted', __( 'Funnel deleted.', 'checkflow' ) );
	}

	/**
	 * Save global settings.
	 *
	 * @return void
	 */
	public static function save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_save_settings' );
		$input = isset( $_POST['settings'] ) ? (array) wp_unslash( $_POST['settings'] ) : array();

		$values = array(
			'sms_gateway'          => isset( $input['sms_gateway'] ) ? sanitize_key( $input['sms_gateway'] ) : 'log',
			'sms_endpoint'         => isset( $input['sms_endpoint'] ) ? esc_url_raw( $input['sms_endpoint'] ) : '',
			'sms_method'           => isset( $input['sms_method'] ) ? sanitize_text_field( $input['sms_method'] ) : 'POST',
			'sms_headers'          => isset( $input['sms_headers'] ) ? sanitize_textarea_field( $input['sms_headers'] ) : '',
			'sms_body'             => isset( $input['sms_body'] ) ? wp_kses_post( $input['sms_body'] ) : '',
			'default_country'      => isset( $input['default_country'] ) ? strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', $input['default_country'] ), 0, 2 ) ) : '',
			'jwt_alg'              => isset( $input['jwt_alg'] ) ? sanitize_text_field( $input['jwt_alg'] ) : 'HS256',
			'jwt_secret'           => isset( $input['jwt_secret'] ) ? sanitize_text_field( $input['jwt_secret'] ) : '',
			'jwt_issuer'           => isset( $input['jwt_issuer'] ) ? sanitize_text_field( $input['jwt_issuer'] ) : '',
			'jwt_audience'         => isset( $input['jwt_audience'] ) ? sanitize_text_field( $input['jwt_audience'] ) : '',
			'jwt_claim'            => isset( $input['jwt_claim'] ) ? sanitize_text_field( $input['jwt_claim'] ) : 'sub',
			'jwt_provision_users'  => ! empty( $input['jwt_provision_users'] ) ? 1 : 0,
			'jwt_require_exp'      => ! empty( $input['jwt_require_exp'] ) ? 1 : 0,
			'guest_email_domain'   => isset( $input['guest_email_domain'] ) ? sanitize_text_field( $input['guest_email_domain'] ) : 'no-email.invalid',
			'sms_preset'           => isset( $input['sms_preset'] ) ? sanitize_key( $input['sms_preset'] ) : '',
			'sms_api_key'          => isset( $input['sms_api_key'] ) ? sanitize_text_field( $input['sms_api_key'] ) : '',
			'sms_secret'           => isset( $input['sms_secret'] ) ? sanitize_text_field( $input['sms_secret'] ) : '',
			'sms_from'             => isset( $input['sms_from'] ) ? sanitize_text_field( $input['sms_from'] ) : '',
			'recovery_enabled'     => ! empty( $input['recovery_enabled'] ) ? 1 : 0,
			'recovery_delay'       => isset( $input['recovery_delay'] ) ? max( 5, (int) $input['recovery_delay'] ) : 60,
			'recovery_max'         => isset( $input['recovery_max'] ) ? max( 1, min( 5, (int) $input['recovery_max'] ) ) : 1,
			'recovery_channel'     => isset( $input['recovery_channel'] ) && in_array( $input['recovery_channel'], array( 'email', 'sms', 'both' ), true ) ? $input['recovery_channel'] : 'email',
			'recovery_subject'     => isset( $input['recovery_subject'] ) ? sanitize_text_field( $input['recovery_subject'] ) : '',
			'recovery_message'     => isset( $input['recovery_message'] ) ? sanitize_textarea_field( $input['recovery_message'] ) : '',
			'recovery_sms'         => isset( $input['recovery_sms'] ) ? sanitize_textarea_field( $input['recovery_sms'] ) : '',
			'recovery_retention_days' => isset( $input['recovery_retention_days'] ) ? max( 1, (int) $input['recovery_retention_days'] ) : 30,
			'event_retention_days' => isset( $input['event_retention_days'] ) ? max( 7, (int) $input['event_retention_days'] ) : 180,
			'invoice_heading'      => isset( $input['invoice_heading'] ) ? sanitize_text_field( $input['invoice_heading'] ) : __( 'Invoice', 'checkflow' ),
			'invoice_note'         => isset( $input['invoice_note'] ) ? sanitize_textarea_field( $input['invoice_note'] ) : '',
			'invoice_footer'       => isset( $input['invoice_footer'] ) ? sanitize_text_field( $input['invoice_footer'] ) : '',
			'invoice_accent'       => isset( $input['invoice_accent'] ) && preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $input['invoice_accent'] ) ? (string) $input['invoice_accent'] : '#0b5cff',
			'invoice_show_logo'    => ! empty( $input['invoice_show_logo'] ) ? 1 : 0,
			'invoice_show_sku'     => ! empty( $input['invoice_show_sku'] ) ? 1 : 0,
			'delete_data'          => ! empty( $input['delete_data'] ) ? 1 : 0,
		);

		Checkflow_Settings::update( $values );
		if ( ! empty( $values['sms_preset'] ) ) {
			Checkflow_Sms::apply_preset( $values['sms_preset'] );
		}
		Checkflow_Stats::flush();
		wp_safe_redirect( checkflow_admin_url( array( 'page' => 'checkflow-settings', 'checkflow_msg' => 'saved' ) ) );
		exit;
	}

	/**
	 * Parse one condition rule from a repeater row.
	 *
	 * @param array $item Row.
	 * @return array
	 */
	protected static function parse_rule_from_item( $item ) {
		if ( ! is_array( $item ) ) {
			return array();
		}
		$source = isset( $item['source'] ) ? trim( (string) $item['source'] ) : '';
		if ( '__custom' === $source && ! empty( $item['source_custom'] ) ) {
			$source = trim( (string) $item['source_custom'] );
		}
		$source = preg_replace( '/[^A-Za-z0-9_.\-]/', '', $source );
		if ( '' === $source ) {
			return array();
		}
		$operator  = isset( $item['operator'] ) ? sanitize_key( $item['operator'] ) : 'is';
		$operators = Checkflow_Conditions::operators();
		if ( ! isset( $operators[ $operator ] ) ) {
			$operator = 'is';
		}
		$value = isset( $item['value'] ) ? sanitize_text_field( (string) $item['value'] ) : '';
		if ( in_array( $operator, array( 'in', 'not_in' ), true ) ) {
			$value = array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' ) );
		}
		return array(
			'source'   => $source,
			'operator' => $operator,
			'value'    => $value,
		);
	}

	/**
	 * Parse the step visibility conditions (repeater + advanced JSON).
	 *
	 * @param array $row    Step row.
	 * @param array $errors Error collector.
	 * @return array
	 */
	protected static function parse_step_conditions( $row, &$errors ) {
		return self::parse_condition_list( $row, 'step_conditions', 'conditions', $errors );
	}

	/**
	 * Parse the “skip this step when” rules.
	 *
	 * @param array $row    Step row.
	 * @param array $errors Error collector.
	 * @return array
	 */
	protected static function parse_skip_conditions( $row, &$errors ) {
		return self::parse_condition_list( $row, 'skip_condition_rows', 'skip_conditions', $errors );
	}

	/**
	 * Parse a rule repeater into an `all` rule set, keeping any hand-written
	 * JSON that the rows do not already cover.
	 *
	 * @param array  $row      Step row.
	 * @param string $rows_key Repeater key.
	 * @param string $json_key Advanced JSON key.
	 * @param array  $errors   Error collector.
	 * @return array
	 */
	protected static function parse_condition_list( $row, $rows_key, $json_key, &$errors ) {
		$rules = self::parse_json_field( $row, $json_key, $errors );
		$rows  = array();
		if ( ! empty( $row[ $rows_key ] ) && is_array( $row[ $rows_key ] ) ) {
			foreach ( $row[ $rows_key ] as $item ) {
				$rule = self::parse_rule_from_item( $item );
				if ( $rule ) {
					$rows[] = $rule;
				}
			}
		}

		// The JSON box now only carries what the rows do not show, so the two
		// halves are disjoint in normal use. Merging with de-duplication keeps
		// saves idempotent for stores written before this fix, where the box
		// still contains the rows themselves.
		$json_all = array();
		if ( is_array( $rules ) ) {
			if ( isset( $rules['all'] ) && is_array( $rules['all'] ) ) {
				$json_all = $rules['all'];
			} elseif ( isset( $rules['source'] ) ) {
				$json_all = array( $rules );
			}
		}

		$all = self::dedupe_rules( array_merge( $rows, $json_all ) );
		if ( ! $all ) {
			return is_array( $rules ) ? $rules : array();
		}

		$rest = is_array( $rules ) ? $rules : array();
		unset( $rest['all'], $rest['source'] );
		return array( 'all' => $all ) + $rest;
	}

	/**
	 * Parse the checkout field rules table.
	 *
	 * @param array $row    Step row.
	 * @param array $errors Error collector.
	 * @return array
	 */
	protected static function parse_field_rules( $row, &$errors ) {
		$base = self::parse_json_field( $row, 'field_rules_advanced', $errors );
		$in   = isset( $row['field_rules'] ) && is_array( $row['field_rules'] ) ? $row['field_rules'] : array();
		$known = array_keys( Checkflow_Fields::known_fields() );

		$hide = array();
		foreach ( (array) ( isset( $in['hide'] ) ? $in['hide'] : array() ) as $key ) {
			$key = sanitize_key( $key );
			if ( in_array( $key, $known, true ) && ! in_array( $key, $hide, true ) ) {
				$hide[] = $key;
			}
		}

		$require  = array();
		$optional = array();
		foreach ( (array) ( isset( $in['require_mode'] ) ? $in['require_mode'] : array() ) as $key => $mode ) {
			$key = sanitize_key( $key );
			if ( ! in_array( $key, $known, true ) ) {
				continue;
			}
			if ( 'require' === $mode ) {
				$require[] = $key;
			} elseif ( 'optional' === $mode ) {
				$optional[] = $key;
			}
		}

		$labels       = array();
		$placeholders = array();
		$defaults     = array();
		foreach ( array( 'labels', 'placeholders', 'defaults' ) as $input_key ) {
			foreach ( (array) ( isset( $in[ $input_key ] ) ? $in[ $input_key ] : array() ) as $key => $value ) {
				$key = sanitize_key( $key );
				if ( ! in_array( $key, $known, true ) || ! is_scalar( $value ) ) {
					continue;
				}
				$value = trim( sanitize_text_field( (string) $value ) );
				if ( '' === $value ) {
					continue;
				}
				if ( 'defaults' === $input_key ) {
					$defaults[ $key ] = $value;
				} elseif ( 'labels' === $input_key ) {
					$labels[ $key ] = $value;
				} else {
					$placeholders[ $key ] = $value;
				}
			}
		}

		$conditional = array();
		foreach ( (array) ( isset( $in['conditional'] ) ? $in['conditional'] : array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$field = isset( $item['field'] ) ? sanitize_key( $item['field'] ) : '';
			if ( ! in_array( $field, $known, true ) ) {
				continue;
			}
			$rule = self::parse_rule_from_item( $item );
			if ( ! $rule ) {
				continue;
			}
			$conditional[] = array(
				'field' => $field,
				'rules' => array( 'all' => array( $rule ) ),
			);
		}

		$clean                  = is_array( $base ) ? $base : array();
		$clean['hide']          = $hide;
		$clean['require']       = $require;
		$clean['optional']      = $optional;
		$clean['labels']        = $labels;
		$clean['placeholders']  = $placeholders;
		$clean['defaults']      = $defaults;
		$clean['conditional']   = $conditional;
		$clean['smart_country'] = ! empty( $in['smart_country'] ) ? 1 : 0;
		if ( empty( $clean['custom'] ) || ! is_array( $clean['custom'] ) ) {
			$clean['custom'] = array();
		}

		return $clean;
	}

	/**
	 * Parse coupon rule rows.
	 *
	 * Rows are flat — one condition and the coupon to apply when it matches —
	 * so the stored shape and the editor shape are identical and a repeated
	 * save cannot duplicate a rule.
	 *
	 * @param array $row Step row.
	 * @return array
	 */
	protected static function parse_coupon_rules( $row ) {
		$out = array();
		if ( empty( $row['coupon_rows'] ) || ! is_array( $row['coupon_rows'] ) ) {
			return $out;
		}
		foreach ( $row['coupon_rows'] as $item ) {
			$rule = self::parse_rule_from_item( $item );
			$code = isset( $item['code'] ) ? sanitize_text_field( (string) $item['code'] ) : '';
			$code = function_exists( 'wc_format_coupon_code' ) ? wc_format_coupon_code( $code ) : $code;
			if ( ! $rule || '' === $code ) {
				continue;
			}
			$entry = array_merge( $rule, array( 'code' => $code ) );
			$out[ md5( wp_json_encode( $entry ) ) ] = $entry;
		}
		return array_values( $out );
	}

	/**
	 * Parse payment or shipping rules (repeater + advanced JSON).
	 *
	 * @param array  $row    Step row.
	 * @param string $type   payment|shipping.
	 * @param array  $errors Error collector.
	 * @return array
	 */
	protected static function parse_gateway_rules( $row, $type, &$errors ) {
		$json_key = 'payment' === $type ? 'payment_rules' : 'shipping_rules';
		$row_key  = 'payment' === $type ? 'payment_rows' : 'shipping_rows';
		$rules    = self::parse_json_field( $row, $json_key, $errors );
		$out      = array();

		if ( ! empty( $row[ $row_key ] ) && is_array( $row[ $row_key ] ) ) {
			foreach ( $row[ $row_key ] as $item ) {
				$rule = self::parse_rule_from_item( $item );
				if ( ! $rule ) {
					continue;
				}
				$targets = array();
				$raw_targets = isset( $item['targets'] ) ? $item['targets'] : array();
				$raw_targets = is_array( $raw_targets ) ? $raw_targets : explode( ',', (string) $raw_targets );
				foreach ( $raw_targets as $target ) {
					$target = preg_replace( '/[^A-Za-z0-9_:\-\.]/', '', trim( (string) $target ) );
					if ( '' !== $target ) {
						$targets[] = $target;
					}
				}
				$entry = array( 'rules' => array( 'all' => array( $rule ) ) );
				if ( ! $targets ) {
					continue;
				}
				if ( 'allow' === ( isset( $item['action'] ) ? $item['action'] : 'hide' ) ) {
					$entry['allow'] = $targets;
				} else {
					$entry['hide'] = $targets;
				}
				$out[] = $entry;
			}
		}

		$clean = array();
		foreach ( (array) $rules as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$has_targets = ! empty( $entry['hide'] ) || ! empty( $entry['allow'] );
			if ( ! $has_targets || empty( $entry['rules'] ) ) {
				continue;
			}
			$clean[] = $entry;
		}

		return self::dedupe_entries( array_merge( $out, $clean ) );
	}

	/**
	 * Parse the diagram node positions.
	 *
	 * @param string $raw JSON string.
	 * @return array
	 */
	protected static function parse_flow_layout( $raw ) {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$out   = array();
		$count = 0;
		foreach ( $decoded as $key => $pos ) {
			if ( ! is_array( $pos ) || ! isset( $pos['x'], $pos['y'] ) ) {
				continue;
			}
			$key = substr( preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $key ), 0, 32 );
			if ( '' === $key ) {
				continue;
			}
			$out[ $key ] = array(
				'x' => max( 0, min( 4000, (int) $pos['x'] ) ),
				'y' => max( 0, min( 4000, (int) $pos['y'] ) ),
			);
			if ( ++$count >= 120 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Parse a JSON textarea field.
	 *
	 * @param array  $row    Step row.
	 * @param string $key    Field key.
	 * @param array  $errors Error collector.
	 * @return array
	 */
	protected static function parse_json_field( $row, $key, &$errors ) {
		$value = isset( $row[ $key ] ) ? $row[ $key ] : '';
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return array();
		}
		$decoded = json_decode( $value, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			$errors[] = sprintf( /* translators: %s field name */ __( 'Invalid JSON in %s.', 'checkflow' ), $key );
			return array();
		}
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Parse a JSON string silently.
	 *
	 * @param mixed $value  Raw value.
	 * @param array $errors Error collector.
	 * @return array
	 */
	protected static function parse_json_string( $value, &$errors ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( '' === trim( (string) $value ) ) {
			return array();
		}
		$decoded = json_decode( (string) $value, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			$errors[] = __( 'Invalid JSON in a bump, offer or variant rule.', 'checkflow' );
			return array();
		}
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Build repeater rows from posted arrays.
	 *
	 * @param array  $row   Step row.
	 * @param string $key   Repeater key.
	 * @param array  $props Row properties.
	 * @return array
	 */
	protected static function parse_repeater( $row, $key, $props ) {
		if ( empty( $row[ $key ] ) || ! is_array( $row[ $key ] ) ) {
			return array();
		}
		$rows = array();
		foreach ( $row[ $key ] as $item ) {
			if ( ! is_array( $item ) || empty( $item['product_id'] ) ) {
				continue;
			}
			$clean            = array();
			$clean['id']      = isset( $item['id'] ) ? sanitize_key( $item['id'] ) : '';
			$clean['product_id'] = (int) $item['product_id'];
			foreach ( $props as $prop ) {
				if ( ! isset( $item[ $prop ] ) ) {
					continue;
				}
				$clean[ $prop ] = in_array( $prop, array( 'price' ), true ) ? $item[ $prop ] : sanitize_text_field( $item[ $prop ] );
			}
			$rows[] = $clean;
		}
		return $rows;
	}

	/**
	 * Parse page-builder field mapping rows.
	 *
	 * @param array $row Step row.
	 * @return array
	 */
	protected static function parse_field_map( $row ) {
		if ( empty( $row['field_map'] ) || ! is_array( $row['field_map'] ) ) {
			return array();
		}
		$allowed = array_keys( self::field_targets() );
		$map     = array();
		foreach ( $row['field_map'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$source = isset( $item['source'] ) ? sanitize_text_field( $item['source'] ) : '';
			$target = isset( $item['target'] ) ? sanitize_key( $item['target'] ) : '';
			$source = trim( preg_replace( '/[;{}<>]/', '', $source ) );
			if ( '' === $source || '' === $target || ! in_array( $target, $allowed, true ) ) {
				continue;
			}
			$map[] = array(
				'source' => $source,
				'target' => $target,
			);
		}
		return $map;
	}

	/**
	 * Parse the step button configuration.
	 *
	 * @param array $row Step row.
	 * @return array
	 */
	protected static function parse_button( $row ) {
		$button = isset( $row['button'] ) && is_array( $row['button'] ) ? $row['button'] : array();
		return array(
			'selector' => isset( $button['selector'] ) ? checkflow_sanitize_selector( $button['selector'] ) : '',
			'label'    => isset( $button['label'] ) ? sanitize_text_field( $button['label'] ) : '',
			'method'   => isset( $button['method'] ) && 'get' === strtolower( (string) $button['method'] ) ? 'get' : 'post',
			'scope'    => isset( $button['scope'] ) ? checkflow_sanitize_selector( $button['scope'] ) : '',
		);
	}

	/**
	 * Parse form-builder fields.
	 *
	 * @param array $row Step row.
	 * @return array
	 */
	protected static function parse_form_fields( $row ) {
		if ( empty( $row['form_fields'] ) || ! is_array( $row['form_fields'] ) ) {
			return array();
		}
		$fields = array();
		$seen   = array();
		foreach ( $row['form_fields'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$name = isset( $item['name'] ) ? sanitize_key( $item['name'] ) : '';
			if ( '' === $name || isset( $seen[ $name ] ) ) {
				continue;
			}
			$type           = isset( $item['type'] ) ? sanitize_key( $item['type'] ) : 'text';
			$type           = in_array( $type, Checkflow_Forms::TYPES, true ) ? $type : 'text';
			$seen[ $name ]  = true;
			$fields[]       = array(
				'name'        => $name,
				'label'       => isset( $item['label'] ) ? sanitize_text_field( $item['label'] ) : '',
				'type'        => $type,
				'required'    => ! empty( $item['required'] ) ? 1 : 0,
				'placeholder' => isset( $item['placeholder'] ) ? sanitize_text_field( $item['placeholder'] ) : '',
				'options'     => isset( $item['options'] ) ? sanitize_textarea_field( $item['options'] ) : '',
				'default'     => isset( $item['default'] ) ? sanitize_text_field( $item['default'] ) : '',
				'show_if'     => Checkflow_Forms::show_if(
					array(
						'source'   => isset( $item['show_if_source'] ) ? $item['show_if_source'] : '',
						'operator' => isset( $item['show_if_operator'] ) ? $item['show_if_operator'] : 'is',
						'value'    => isset( $item['show_if_value'] ) ? $item['show_if_value'] : '',
					)
				),
			);
		}
		return $fields;
	}

	/**
	 * Parse prefill rules (query / POST / cookie / session → field).
	 *
	 * @param array $row Step row.
	 * @return array
	 */
	protected static function parse_prefill( $row ) {
		if ( empty( $row['prefill'] ) || ! is_array( $row['prefill'] ) ) {
			return array();
		}
		$rules = array();
		foreach ( $row['prefill'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$source = isset( $item['source'] ) ? sanitize_key( $item['source'] ) : 'query';
			$source = in_array( $source, array( 'query', 'post', 'cookie', 'session' ), true ) ? $source : 'query';
			$key    = isset( $item['key'] ) ? substr( sanitize_text_field( $item['key'] ), 0, 64 ) : '';
			$target = isset( $item['target'] ) ? checkflow_sanitize_selector( $item['target'] ) : '';
			if ( '' === $key || '' === $target ) {
				continue;
			}
			$rules[] = array(
				'source' => $source,
				'key'    => $key,
				'target' => $target,
			);
		}
		return $rules;
	}

	/**
	 * Parse branches (conditional redirect + webhook).
	 *
	 * @param array $row    Step row.
	 * @param array $errors Error collector.
	 * @return array
	 */
	protected static function parse_branches( $row, &$errors ) {
		if ( empty( $row['branches'] ) || ! is_array( $row['branches'] ) ) {
			return array();
		}
		$branches = array();
		foreach ( $row['branches'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$url      = isset( $item['webhook_url'] ) ? esc_url_raw( trim( (string) $item['webhook_url'] ) ) : '';
			$redirect = isset( $item['redirect_step'] ) ? sanitize_key( $item['redirect_step'] ) : '';
			if ( '' === $url && '' === $redirect ) {
				continue;
			}
			$branches[] = array(
				'label'          => isset( $item['label'] ) ? sanitize_text_field( $item['label'] ) : '',
				'rules'          => self::parse_json_string( isset( $item['rules'] ) ? $item['rules'] : '', $errors ),
				'webhook_url'    => $url,
				'webhook_method' => isset( $item['webhook_method'] ) && 'GET' === strtoupper( (string) $item['webhook_method'] ) ? 'GET' : 'POST',
				'payload'        => self::parse_json_string( isset( $item['payload'] ) ? $item['payload'] : '', $errors ),
				'redirect_step'  => $redirect,
			);
		}
		return $branches;
	}

	/**
	 * Parse per-step custom JavaScript.
	 *
	 * Only users who may publish unfiltered HTML can store script; everyone
	 * else gets a validation error instead of silently losing it.
	 *
	 * @param array $row    Step row.
	 * @param array $errors Error collector.
	 * @return string
	 */
	protected static function parse_custom_js( $row, &$errors ) {
		$js = isset( $row['custom_js'] ) ? trim( (string) $row['custom_js'] ) : '';
		if ( '' === $js ) {
			return '';
		}
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$errors[] = __( 'Custom JavaScript can only be saved by a user allowed to publish unfiltered HTML.', 'checkflow' );
			return '';
		}
		return str_ireplace( array( '</script', '<!--', '-->' ), '', $js );
	}

	/**
	 * Download a funnel as JSON.
	 *
	 * @return void
	 */
	public static function export_funnel() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		check_admin_referer( 'checkflow_export_funnel_' . $id );

		$document = Checkflow_Portability::export_funnel( $id );
		if ( ! $document ) {
			wp_die( esc_html__( 'That funnel does not exist.', 'checkflow' ), '', array( 'response' => 404 ) );
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="checkflow-' . sanitize_file_name( $document['funnel']['slug'] ) . '.json"' );
		echo wp_json_encode( $document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Import a funnel from an uploaded/pasted document or a starter template.
	 *
	 * @return void
	 */
	public static function import_funnel() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'checkflow' ) );
		}
		check_admin_referer( 'checkflow_import_funnel' );

		if ( ! empty( $_POST['checkflow_template'] ) ) {
			$result = Checkflow_Portability::create_from_template( sanitize_key( wp_unslash( $_POST['checkflow_template'] ) ) );
		} else {
			$raw = '';
			if ( ! empty( $_FILES['checkflow_file']['tmp_name'] ) && empty( $_FILES['checkflow_file']['error'] ) ) {
				$file = $_FILES['checkflow_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				if ( (int) $file['size'] < 1048576 && is_uploaded_file( $file['tmp_name'] ) ) {
					$raw = (string) file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				}
			}
			if ( '' === trim( $raw ) && ! empty( $_POST['checkflow_json'] ) ) {
				$raw = wp_unslash( $_POST['checkflow_json'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
			$result = '' === trim( $raw )
				? new WP_Error( 'checkflow_import_empty', __( 'Choose a file, paste JSON, or pick a starter template.', 'checkflow' ) )
				: Checkflow_Portability::import_funnel( $raw );
		}

		if ( is_wp_error( $result ) ) {
			self::redirect( 'error', $result->get_error_message() );
		}
		self::redirect( 'imported', '', (int) $result );
	}

	/**
	 * Diagnostics screen.
	 *
	 * @return void
	 */
	public static function screen_health() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::notice();
		$checks = Checkflow_Health::checks();
		$maps   = Checkflow_Health::field_maps();
		$labels = array(
			'pass' => __( 'OK', 'checkflow' ),
			'warn' => __( 'Check', 'checkflow' ),
			'fail' => __( 'Problem', 'checkflow' ),
		);
		?>
		<div class="wrap checkflow-admin">
			<h1 class="checkflow-title"><span class="dashicons dashicons-heart" aria-hidden="true"></span> <?php esc_html_e( 'Checkflow health', 'checkflow' ); ?></h1>
			<p class="description"><?php esc_html_e( 'What Checkflow can see about this store right now. Start here when a funnel does not behave the way the editor says it should.', 'checkflow' ); ?></p>

			<table class="widefat striped checkflow-table">
				<thead><tr><th><?php esc_html_e( 'Check', 'checkflow' ); ?></th><th><?php esc_html_e( 'Status', 'checkflow' ); ?></th><th><?php esc_html_e( 'Detail', 'checkflow' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $checks as $check ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $check['label'] ); ?></strong></td>
							<td><span class="checkflow-pill checkflow-pill--<?php echo esc_attr( 'pass' === $check['status'] ? 'active' : ( 'fail' === $check['status'] ? 'archived' : 'draft' ) ); ?>"><?php echo esc_html( isset( $labels[ $check['status'] ] ) ? $labels[ $check['status'] ] : $check['status'] ); ?></span></td>
							<td><?php echo esc_html( $check['detail'] ); ?><?php if ( ! empty( $check['fix'] ) ) : ?><br><em><?php echo esc_html( $check['fix'] ); ?></em><?php endif; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<div class="checkflow-card">
				<h2><span class="dashicons dashicons-editor-code" aria-hidden="true"></span> <?php esc_html_e( 'Field mappings', 'checkflow' ); ?></h2>
				<?php if ( ! $maps ) : ?>
					<p><?php esc_html_e( 'No step maps a builder field onto a checkout field yet.', 'checkflow' ); ?></p>
				<?php else : ?>
					<table class="widefat striped checkflow-table">
						<thead><tr><th><?php esc_html_e( 'Funnel', 'checkflow' ); ?></th><th><?php esc_html_e( 'Step', 'checkflow' ); ?></th><th><?php esc_html_e( 'Source selector', 'checkflow' ); ?></th><th><?php esc_html_e( 'Checkout field', 'checkflow' ); ?></th><th></th></tr></thead>
						<tbody>
							<?php foreach ( $maps as $map ) : ?>
								<tr>
									<td><?php echo esc_html( $map['funnel'] ); ?></td>
									<td><?php echo esc_html( $map['step'] ); ?></td>
									<td class="checkflow-mono"><?php echo esc_html( $map['source'] ); ?></td>
									<td class="checkflow-mono"><?php echo esc_html( $map['target'] ); ?></td>
									<td><a class="button button-small" target="_blank" rel="noopener" href="<?php echo esc_url( $map['url'] ); ?>"><?php esc_html_e( 'Open with debug overlay', 'checkflow' ); ?></a></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<p class="description"><?php esc_html_e( 'The debug overlay lists every mapping, whether the source exists, its current value and the last time it was copied. Append ?cf_debug=1 to any funnel step while signed in as an administrator.', 'checkflow' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Redirect back to a screen with a message.
	 *
	 * @param string $message   Message key.
	 * @param string $detail    Message text.
	 * @param int    $funnel_id Funnel id to open in the editor.
	 * @return void
	 */
	protected static function redirect( $message, $detail = '', $funnel_id = 0 ) {
		$args = array(
			'page'          => 'checkflow',
			'checkflow_msg' => $message,
		);
		if ( $detail ) {
			$args['checkflow_detail'] = rawurlencode( $detail );
		}
		if ( $funnel_id ) {
			$args['view'] = 'edit';
			$args['id']   = $funnel_id;
		}
		wp_safe_redirect( checkflow_admin_url( $args ) );
		exit;
	}

	/**
	 * Render admin notices.
	 *
	 * @return void
	 */
	protected static function notice() {
		if ( empty( $_GET['checkflow_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$msg    = sanitize_key( wp_unslash( $_GET['checkflow_msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$detail = isset( $_GET['checkflow_detail'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['checkflow_detail'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$class  = 'error' === $msg ? 'notice-error' : 'notice-success';
		$text   = array(
			'saved'   => __( 'Saved.', 'checkflow' ),
			'deleted' => __( 'Deleted.', 'checkflow' ),
			'error'   => __( 'Something needs attention.', 'checkflow' ),
			'repaired' => __( 'Revenue repaired.', 'checkflow' ),
			'imported' => __( 'Imported. Review it, then activate when ready.', 'checkflow' ),
		);
		$label = isset( $text[ $msg ] ) ? $text[ $msg ] : $msg;
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p><strong>' . esc_html( $label ) . '</strong> ' . esc_html( $detail ) . '</p></div>';
	}
}
