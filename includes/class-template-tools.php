<?php
/**
 * Template discovery and draft creation for WordPress agents and WP-CLI.
 *
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

class Checkflow_Template_Tools {

	/**
	 * Older WordPress versions can still use the CLI and the library.
	 */
	public static function boot() {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'abilities' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'checkflow templates list', array( __CLASS__, 'cli_list' ) );
			WP_CLI::add_command( 'checkflow templates create', array( __CLASS__, 'cli_create' ) );
		}
	}

	/** Register the category before the abilities are discovered. */
	public static function category() {
		wp_register_ability_category(
			'checkflow',
			array(
				'label'       => __( 'Checkflow', 'checkflow' ),
				'description' => __( 'WooCommerce funnel templates and drafts.', 'checkflow' ),
			)
		);
	}

	/** Only users who can import from the library may use these tools. */
	public static function allowed() {
		return current_user_can( 'manage_woocommerce' );
	}

	/** Expose summaries, never raw template settings or signed URLs. */
	public static function abilities() {
		$string = array( 'type' => 'string' );
		$common = array(
			'category'            => 'checkflow',
			'permission_callback' => array( __CLASS__, 'allowed' ),
		);
		wp_register_ability(
			'checkflow/list-templates',
			$common + array(
				'label'            => __( 'List funnel templates', 'checkflow' ),
				'description'      => __( 'Find Checkflow funnel templates by keyword or list all templates. Use the returned id to create a draft.', 'checkflow' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'properties'           => array( 'search' => $string ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'    => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'          => $string,
							'label'       => $string,
							'description' => $string,
							'category'    => $string,
							'source'      => $string,
							'steps'       => array( 'type' => 'array', 'items' => $string ),
						),
					),
				),
				'execute_callback' => array( __CLASS__, 'find' ),
				'meta'             => array(
					'public'       => true,
					'show_in_rest' => true,
					'annotations'  => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
				),
			)
		);
		wp_register_ability(
			'checkflow/create-draft',
			$common + array(
				'label'            => __( 'Create a draft funnel', 'checkflow' ),
				'description'      => __( 'Create one new Checkflow draft from a template id and optional funnel name. Each call creates a separate draft. Return the editor link for review.', 'checkflow' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'required'             => array( 'template' ),
					'properties'           => array(
						'template' => array( 'type' => 'string', 'minLength' => 1 ),
						'name'     => array( 'type' => 'string', 'maxLength' => 190 ),
					),
					'additionalProperties' => false,
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'id'         => array( 'type' => 'integer' ),
						'name'       => $string,
						'status'     => $string,
						'editor_url' => $string,
					),
				),
				'execute_callback' => array( __CLASS__, 'create' ),
				'meta'             => array(
					'public'       => true,
					'show_in_rest' => true,
					'annotations'  => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
				),
			)
		);
	}

	/** Return only the fields needed to choose a template. */
	public static function find( $input = array() ) {
		$items = Checkflow_Portability::filter_templates( Checkflow_Portability::templates(), $input['search'] ?? '' );
		$rows  = array();
		foreach ( $items as $id => $item ) {
			$rows[] = array(
				'id'          => (string) $id,
				'label'       => sanitize_text_field( $item['label'] ?? $id ),
				'description' => sanitize_text_field( $item['description'] ?? '' ),
				'category'    => Checkflow_Portability::template_category_label( $item ),
				'source'      => $item['source'],
				'steps'       => array_map( 'sanitize_text_field', array_column( (array) ( $item['steps'] ?? array() ), 'type' ) ),
			);
		}
		return $rows;
	}

	/** Use the same draft-only importer as the admin form. */
	public static function create( $input ) {
		$id = Checkflow_Portability::create_from_template( $input['template'], $input['name'] ?? '' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$funnel = Checkflow_Repository::get( $id );
		if ( ! $funnel ) {
			return new WP_Error( 'checkflow_draft_missing', __( 'The draft could not be loaded.', 'checkflow' ) );
		}
		return array(
			'id'         => (int) $id,
			'name'       => $funnel->name,
			'status'     => $funnel->status,
			'editor_url' => checkflow_admin_url( array( 'view' => 'edit', 'id' => $id ) ),
		);
	}

	/**
	 * List Checkflow templates as JSON.
	 *
	 * ## OPTIONS
	 *
	 * [--search=<keyword>]
	 * : Filter templates by name, step or tag.
	 */
	public static function cli_list( $args, $options ) {
		self::run_cli( 'list-templates', array( 'search' => (string) ( $options['search'] ?? '' ) ) );
	}

	/**
	 * Create a new draft funnel and print its details as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <template>
	 * : Template id from wp checkflow templates list.
	 *
	 * [--name=<name>]
	 * : Draft funnel name.
	 */
	public static function cli_create( $args, $options ) {
		self::run_cli( 'create-draft', array( 'template' => $args[0], 'name' => (string) ( $options['name'] ?? '' ) ) );
	}

	/** Respect ability validation and additional permission filters when installed. */
	private static function run_cli( $tool, $input ) {
		if ( ! self::allowed() ) {
			WP_CLI::error( __( 'Use --user with a WooCommerce manager account.', 'checkflow' ) );
		}
		if ( function_exists( 'wp_get_ability' ) ) {
			$ability = wp_get_ability( 'checkflow/' . $tool );
			if ( ! $ability ) {
				WP_CLI::error( __( 'This Checkflow ability is unavailable.', 'checkflow' ) );
			}
			$result = $ability->execute( $input );
		} else {
			$result = 'list-templates' === $tool ? self::find( $input ) : self::create( $input );
		}
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_SLASHES ) );
	}
}
