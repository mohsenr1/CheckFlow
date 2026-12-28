<?php
/**
 * Funnel, step and variant models.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

/**
 * A funnel: an ordered journey of steps.
 */
class Checkflow_Funnel {

	/**
	 * The `next_step` value that ends the journey on a step that is not last.
	 * Step keys come from `sanitize_key()`, so a key can hold this string; a
	 * step with that key wins, because the lookup runs first.
	 */
	const END_ROUTE = 'end-here';

	/** @var int */
	public $id = 0;
	/** @var string */
	public $slug = '';
	/** @var string */
	public $name = '';
	/** @var string */
	public $status = 'active';
	/** @var int */
	public $priority = 10;
	/** @var array */
	public $settings = array();
	/** @var Checkflow_Step[] */
	public $steps = array();

	/**
	 * Hydrate from a database row.
	 *
	 * @param object $row Row.
	 * @return Checkflow_Funnel
	 */
	public static function from_row( $row ) {
		$funnel           = new self();
		$funnel->id       = (int) $row->id;
		$funnel->slug     = (string) $row->slug;
		$funnel->name     = (string) $row->name;
		$funnel->status   = (string) $row->status;
		$funnel->priority = (int) $row->priority;
		$funnel->settings = checkflow_json_decode( $row->settings );
		return $funnel;
	}

	/**
	 * Funnel setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function setting( $key, $default = null ) {
		return array_key_exists( $key, $this->settings ) ? $this->settings[ $key ] : $default;
	}

	/**
	 * Find a step by key.
	 *
	 * @param string $key Step key.
	 * @return Checkflow_Step|null
	 */
	public function step( $key ) {
		foreach ( $this->steps as $step ) {
			if ( $step->key === $key ) {
				return $step;
			}
		}
		return null;
	}

	/**
	 * First step of a given type.
	 *
	 * @param string $type Step type.
	 * @return Checkflow_Step|null
	 */
	public function step_of_type( $type ) {
		foreach ( $this->steps as $step ) {
			if ( $step->type === $type ) {
				return $step;
			}
		}
		return null;
	}

	/**
	 * Step assigned to a WordPress page, directly or through a variant page.
	 *
	 * Step pages are checked before variant pages, so a step page keeps the
	 * primary mapping when two steps share a page.
	 *
	 * @param int $page_id Page id.
	 * @return Checkflow_Step|null
	 */
	public function step_for_page( $page_id ) {
		$page_id = (int) $page_id;
		foreach ( $this->steps as $step ) {
			if ( $step->page_id && (int) $step->page_id === $page_id ) {
				return $step;
			}
		}
		foreach ( $this->steps as $step ) {
			if ( $step->variant_uses_page( $page_id ) ) {
				return $step;
			}
		}
		return null;
	}

	/**
	 * Entry step.
	 *
	 * @return Checkflow_Step|null
	 */
	public function entry_step() {
		$entry = (string) $this->setting( 'entry_step', '' );
		$step  = $entry ? $this->step( $entry ) : null;
		if ( $step ) {
			return $step;
		}
		return $this->steps ? reset( $this->steps ) : null;
	}

	/**
	 * Step following the given one in the journey.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return Checkflow_Step|null
	 */
	public function next_step( $step ) {
		$seen    = array( $step->key => true );
		$current = $step;

		// Steps whose conditions are not met are skipped, so a journey can
		// hide an offer or an upsell based on data captured on any step.
		for ( $i = 0; $i < 20; $i++ ) {
			$next = $this->configured_next_step( $current );
			if ( ! $next ) {
				return null;
			}
			if ( isset( $seen[ $next->key ] ) ) {
				return $next;
			}
			$seen[ $next->key ] = true;
			if ( Checkflow_Conditions::step_matches( $next ) ) {
				return $next;
			}
			$current = $next;
		}

		return null;
	}

	/**
	 * The step configured after the given one, ignoring visibility conditions.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return Checkflow_Step|null
	 */
	public function configured_next_step( $step ) {
		$next = (string) $step->setting( 'next_step', '' );
		if ( $next ) {
			$found = $this->step( $next );
			if ( $found ) {
				return $found;
			}
			// An explicit end stops the journey here, even when a step follows
			// in the list. Without it the list order would send the shopper on.
			if ( self::END_ROUTE === $next ) {
				return null;
			}
		}
		$keys = array_keys( $this->steps );
		$pos  = array_search( $step->key, $keys, true );
		if ( false !== $pos && isset( $keys[ $pos + 1 ] ) ) {
			return $this->steps[ $keys[ $pos + 1 ] ];
		}
		return null;
	}

	/**
	 * Steps a shopper can reach next from the given step along the real route.
	 *
	 * Follows the configured next step (or the list fallback), the steps the
	 * runtime can skip past when their visibility rules do not match, and every
	 * branch redirect target, including variant overrides. An explicit end-here
	 * step has no natural next step, but a branch redirect still counts.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return Checkflow_Step[] Target steps keyed by step key.
	 */
	public function route_next_steps( $step ) {
		$targets = array();
		if ( ! $step ) {
			return $targets;
		}

		// Walk the natural chain the way next_step() does. A step with no
		// visibility rules always catches the shopper, so the chain stops
		// there; a conditional step may be skipped, so the chain continues.
		$seen    = array( $step->key => true );
		$current = $step;
		for ( $i = 0; $i < 20; $i++ ) {
			$next = $this->configured_next_step( $current );
			if ( ! $next || isset( $seen[ $next->key ] ) ) {
				break;
			}
			$seen[ $next->key ]    = true;
			$targets[ $next->key ] = $next;
			if ( ! $this->step_has_visibility_rules( $next ) ) {
				break;
			}
			$current = $next;
		}

		// Branch redirects, including variant-specific branches.
		foreach ( $this->step_setting_sets( $step ) as $settings ) {
			$branches = isset( $settings['branches'] ) && is_array( $settings['branches'] ) ? $settings['branches'] : array();
			foreach ( $branches as $branch ) {
				if ( ! is_array( $branch ) || empty( $branch['redirect_step'] ) || ! is_scalar( $branch['redirect_step'] ) ) {
					continue;
				}
				$target = $this->step( sanitize_key( (string) $branch['redirect_step'] ) );
				if ( $target ) {
					$targets[ $target->key ] = $target;
				}
			}
		}

		return $targets;
	}

	/**
	 * Base settings plus every variant override of a step.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return array[]
	 */
	protected function step_setting_sets( $step ) {
		$sets = array( is_array( $step->settings ) ? $step->settings : array() );
		foreach ( $step->variants() as $variant ) {
			if ( ! empty( $variant->settings ) && is_array( $variant->settings ) ) {
				$sets[] = $step->settings_for( $variant );
			}
		}
		return $sets;
	}

	/**
	 * Whether a step can be hidden by show or skip rules in any variant.
	 *
	 * @param Checkflow_Step $step Step.
	 * @return bool
	 */
	protected function step_has_visibility_rules( $step ) {
		foreach ( $this->step_setting_sets( $step ) as $settings ) {
			if ( ! empty( $settings['conditions'] ) && is_array( $settings['conditions'] ) ) {
				return true;
			}
			if ( ! empty( $settings['skip_conditions'] ) && is_array( $settings['skip_conditions'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * URL of the funnel entry (or a specific step), including query context.
	 *
	 * @param string $step_key Step key.
	 * @param array  $args     Extra query args.
	 * @return string
	 */
	public function url( $step_key = '', $args = array() ) {
		$step = $step_key ? $this->step( $step_key ) : $this->entry_step();
		if ( ! $step ) {
			return home_url( '/' );
		}
		return $step->url( $args );
	}

	/**
	 * Whether this funnel replaces the native WooCommerce page of a type.
	 *
	 * @param string $type Page type (`checkout` or `cart`).
	 * @return bool
	 */
	public function overrides( $type = 'checkout' ) {
		return (bool) $this->setting( 'override_' . $type, 0 );
	}
}

/**
 * A funnel step.
 */
class Checkflow_Step {

	/** @var int */
	public $id = 0;
	/** @var int */
	public $funnel_id = 0;
	/** @var string */
	public $key = '';
	/** @var string */
	public $type = 'custom';
	/** @var string */
	public $title = '';
	/** @var int */
	public $page_id = 0;
	/** @var int */
	public $position = 0;
	/** @var array */
	public $settings = array();
	/** @var Checkflow_Variant[] */
	public $variants = array();
	/** @var Checkflow_Funnel|null */
	public $funnel = null;

	/**
	 * Hydrate from a database row.
	 *
	 * @param object $row Row.
	 * @return Checkflow_Step
	 */
	public static function from_row( $row ) {
		$step           = new self();
		$step->id       = (int) $row->id;
		$step->funnel_id = (int) $row->funnel_id;
		$step->key      = (string) $row->step_key;
		$step->type     = (string) $row->type;
		$step->title    = (string) $row->title;
		$step->page_id  = (int) $row->page_id;
		$step->position = (int) $row->position;
		$step->settings = checkflow_json_decode( $row->settings );
		return $step;
	}

	/**
	 * Step setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function setting( $key, $default = null ) {
		return array_key_exists( $key, $this->settings ) ? $this->settings[ $key ] : $default;
	}

	/**
	 * Merged settings for a variant (variant values win, recursively).
	 *
	 * @param Checkflow_Variant|null $variant Variant.
	 * @return array
	 */
	public function settings_for( $variant = null ) {
		if ( ! $variant || empty( $variant->settings ) ) {
			return $this->settings;
		}
		return array_replace_recursive( $this->settings, $variant->settings );
	}

	/**
	 * Variant list, or a single default variant when none are configured.
	 *
	 * @return Checkflow_Variant[]
	 */
	public function variants() {
		if ( ! empty( $this->variants ) ) {
			return $this->variants;
		}
		$fallback             = new Checkflow_Variant();
		$fallback->id         = 0;
		$fallback->step_id    = $this->id;
		$fallback->label      = __( 'Control', 'checkflow' );
		$fallback->weight     = 100;
		$fallback->settings   = array();
		return array( $fallback );
	}

	/**
	 * Whether a page exists and is published.
	 *
	 * A draft, pending or private page is not a live design. A step or variant
	 * that points at one falls back to Checkflow rendering or the step page
	 * until the page is published.
	 *
	 * @param int $page_id Page id.
	 * @return bool
	 */
	public static function page_is_published( $page_id ) {
		$page_id = (int) $page_id;
		if ( $page_id <= 0 ) {
			return false;
		}
		$page = get_post( $page_id );
		return $page && 'publish' === $page->post_status;
	}

	/**
	 * Whether a page can design this request: published, or a draft previewed
	 * by an editor who can edit it.
	 *
	 * @param int $page_id Page id.
	 * @return bool
	 */
	public static function page_is_available( $page_id ) {
		$page_id = (int) $page_id;
		if ( $page_id <= 0 ) {
			return false;
		}
		$page = get_post( $page_id );
		if ( ! $page ) {
			return false;
		}
		if ( 'publish' === $page->post_status ) {
			return true;
		}
		return is_preview() && current_user_can( 'edit_post', $page_id );
	}

	/**
	 * What a builder page contains that can render a step.
	 *
	 * Returns “step” for [checkflow_step] or the Checkflow step block,
	 * “checkout” for the WooCommerce checkout form, “none” for a page with
	 * neither, and an empty string when the page does not exist. Builder meta
	 * content is included so Elementor and Beaver Builder pages are checked too.
	 *
	 * @param int $page_id Page id.
	 * @return string step|checkout|none|''
	 */
	public static function page_render_mode( $page_id ) {
		$page_id = (int) $page_id;
		$page    = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page || 'trash' === $page->post_status ) {
			return '';
		}
		$content = (string) $page->post_content;
		foreach ( array( '_elementor_data', '_fl_builder_data' ) as $meta_key ) {
			$meta = get_post_meta( $page->ID, $meta_key, true );
			if ( is_string( $meta ) && '' !== $meta ) {
				$content .= "\n" . $meta;
			} elseif ( is_array( $meta ) || is_object( $meta ) ) {
				$content .= "\n" . wp_json_encode( $meta );
			}
		}
		if ( has_shortcode( $content, 'checkflow_step' ) || false !== strpos( $content, 'wp:checkflow/step' ) ) {
			return 'step';
		}
		if ( has_shortcode( $content, 'woocommerce_checkout' ) || false !== strpos( $content, 'woocommerce_checkout' ) || false !== strpos( $content, 'woocommerce/checkout' ) ) {
			return 'checkout';
		}
		return 'none';
	}

	/**
	 * Whether a page can render a step of this type.
	 *
	 * A checkout step also accepts a page that contains the WooCommerce
	 * checkout form. Every other step needs [checkflow_step] or the Checkflow
	 * step block.
	 *
	 * @param int    $page_id   Page id.
	 * @param string $step_type Step type.
	 * @return bool
	 */
	public static function page_renders_step( $page_id, $step_type = '' ) {
		$mode = self::page_render_mode( $page_id );
		if ( 'step' === $mode ) {
			return true;
		}
		return 'checkout' === (string) $step_type && 'checkout' === $mode;
	}

	/**
	 * Page that designs this step for a variant.
	 *
	 * A variant can pick its own builder page. The step page stays the
	 * fallback when the variant has no page, its page was deleted, or its page
	 * is not published yet.
	 *
	 * @param Checkflow_Variant|null $variant Variant.
	 * @return int Page id, or 0 when the plugin renders the step.
	 */
	public function page_id_for( $variant = null ) {
		if ( $variant && ! empty( $variant->settings['page_id'] ) ) {
			$page_id = (int) $variant->settings['page_id'];
			if ( self::page_is_published( $page_id ) ) {
				return $page_id;
			}
		}
		return self::page_is_published( $this->page_id ) ? (int) $this->page_id : 0;
	}

	/**
	 * Whether a page designs the step page or one of its variants for this request.
	 *
	 * @param int $page_id Page id.
	 * @return bool
	 */
	public function uses_page( $page_id ) {
		$page_id = (int) $page_id;
		if ( $page_id <= 0 || ! self::page_is_available( $page_id ) ) {
			return false;
		}
		if ( $this->page_id && (int) $this->page_id === $page_id ) {
			return true;
		}
		return $this->variant_uses_page( $page_id );
	}

	/**
	 * Whether any configured variant picks a page usable on this request.
	 *
	 * @param int $page_id Page id.
	 * @return bool
	 */
	public function variant_uses_page( $page_id ) {
		$page_id = (int) $page_id;
		if ( $page_id <= 0 || ! self::page_is_available( $page_id ) ) {
			return false;
		}
		foreach ( $this->variants as $variant ) {
			if ( ! empty( $variant->settings['page_id'] ) && (int) $variant->settings['page_id'] === $page_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the step is rendered by the plugin instead of a page.
	 *
	 * @return bool
	 */
	public function is_virtual() {
		return ! self::page_is_published( $this->page_id );
	}

	/**
	 * Base URL of the step, ignoring funnel context.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public function base_url( $args = array() ) {
		if ( ! $this->is_virtual() ) {
			$url = get_permalink( $this->page_id );
			return $args ? add_query_arg( $args, $url ) : $url;
		}
		if ( $this->funnel ) {
			if ( get_option( 'permalink_structure' ) ) {
				$path = 'checkflow/' . rawurlencode( $this->funnel->slug ) . '/' . rawurlencode( $this->key ) . '/';
				return add_query_arg( $args, self::localized( home_url( user_trailingslashit( $path ) ) ) );
			}
		}
		$args = $this->funnel ? array( 'cf_funnel' => $this->funnel->slug, 'cf_step' => $this->key ) + $args : $args;
		return add_query_arg( $args, self::localized( home_url( '/' ) ) );
	}

	/**
	 * Funnel URLs are built from home_url(), so add the WPML language prefix.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	protected static function localized( $url ) {
		return class_exists( 'Checkflow_WPML' ) ? Checkflow_WPML::localize_url( $url ) : $url;
	}

	/**
	 * URL of this step with optional extra args.
	 *
	 * A cart or checkout step of a funnel that replaces that WooCommerce page
	 * lives at the native page URL, so the funnel stops advertising its own
	 * slug for that step.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public function url( $args = array() ) {
		if ( in_array( $this->type, array( 'cart', 'checkout' ), true ) && $this->funnel && $this->funnel->overrides( $this->type ) && empty( $args ) ) {
			$native = checkflow_native_page_url( $this->type );
			if ( $native ) {
				return $native;
			}
		}
		if ( $this->is_virtual() && get_option( 'permalink_structure' ) ) {
			return $this->base_url( $args );
		}
		$args = $args + array(
			'cf_funnel' => $this->funnel ? $this->funnel->slug : '',
			'cf_step'   => $this->key,
		);
		if ( $this->is_virtual() ) {
			return $this->base_url( $args );
		}
		return add_query_arg( $args, get_permalink( $this->page_id ) );
	}
}

/**
 * An A/B variant of a step.
 */
class Checkflow_Variant {

	/** @var int */
	public $id = 0;
	/** @var int */
	public $step_id = 0;
	/** @var string */
	public $label = '';
	/** @var int */
	public $weight = 50;
	/** @var int */
	public $position = 0;
	/** @var array */
	public $settings = array();

	/**
	 * Hydrate from a database row.
	 *
	 * @param object $row Row.
	 * @return Checkflow_Variant
	 */
	public static function from_row( $row ) {
		$variant            = new self();
		$variant->id        = (int) $row->id;
		$variant->step_id   = (int) $row->step_id;
		$variant->label     = (string) $row->label;
		$variant->weight    = (int) $row->weight;
		$variant->position  = (int) $row->position;
		$variant->settings  = checkflow_json_decode( $row->settings );
		return $variant;
	}

	/**
	 * Variant setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function setting( $key, $default = null ) {
		return array_key_exists( $key, $this->settings ) ? $this->settings[ $key ] : $default;
	}
}
