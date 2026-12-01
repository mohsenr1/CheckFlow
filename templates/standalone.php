<?php
/**
 * Standalone wrapper for plugin-rendered funnel steps.
 *
 * @var array $args Template args.
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'checkflow-standalone' ); ?>>
<?php wp_body_open(); ?>
<header class="checkflow-topbar">
	<a class="checkflow-brand" href="<?php echo esc_url( home_url( '/' ) ); ?>">
		<?php echo esc_html( get_bloginfo( 'name' ) ); ?>
	</a>
	<?php if ( function_exists( 'wc_get_page_permalink' ) ) : ?>
		<a class="checkflow-topbar__link" href="<?php echo esc_url( wc_get_page_permalink( 'shop' ) ); ?>">
			<span class="dashicons dashicons-store" aria-hidden="true"></span>
			<?php esc_html_e( 'Continue shopping', 'checkflow' ); ?>
		</a>
	<?php endif; ?>
</header>
<main class="checkflow-main">
	<?php echo $args['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</main>
<?php wp_footer(); ?>
</body>
</html>
