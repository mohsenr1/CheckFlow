<?php
/**
 * Standalone wrapper for plugin-rendered funnel steps.
 *
 * @var array $args Template args.
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

$template_preview = ! empty( $args['template_preview'] ) && is_array( $args['template_preview'] ) ? $args['template_preview'] : array();
$template_layout  = '';
if ( ! empty( $template_preview['layout'] ) ) {
	$template_layout = sanitize_key( (string) $template_preview['layout'] );
} elseif ( ! empty( $args['funnel'] ) && $args['funnel'] instanceof Checkflow_Funnel ) {
	$template_layout = sanitize_key( (string) $args['funnel']->setting( 'page_layout', '' ) );
}
$known_layouts = Checkflow_Portability::page_layouts();
if ( ! isset( $known_layouts[ $template_layout ] ) ) {
	$template_layout = '';
}
$layout_flags = '' !== $template_layout ? Checkflow_Portability::page_layout_flags( $template_layout ) : array( 'show_header' => true, 'show_footer' => false );
$show_header  = $layout_flags['show_header'];
$show_footer  = $layout_flags['show_footer'];
$body_class   = 'checkflow-standalone' . ( '' !== $template_layout ? ' checkflow-template-layout--' . $template_layout : '' );
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class( $body_class ); ?>>
<?php wp_body_open(); ?>
<?php if ( $show_header ) : ?>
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
<?php endif; ?>
<?php if ( ! empty( $args['template_preview'] ) && is_array( $args['template_preview'] ) ) : ?>
	<div class="checkflow-previewbar checkflow-library-preview">
		<div class="checkflow-library-preview__top">
			<strong><?php echo esc_html( sprintf( /* translators: %s template name */ __( 'Template preview: %s', 'checkflow' ), $template_preview['label'] ?? '' ) ); ?></strong>
			<span><?php esc_html_e( 'Dummy products, cart items and a sample order are shown. No funnel or order is created and forms are disabled.', 'checkflow' ); ?></span>
			<?php if ( ! empty( $template_preview['library_url'] ) ) : ?>
				<a href="<?php echo esc_url( $template_preview['library_url'] ); ?>"><?php esc_html_e( 'View in template library', 'checkflow' ); ?></a>
			<?php endif; ?>
		</div>
		<?php if ( ! empty( $args['template_preview']['links'] ) ) : ?>
			<span class="checkflow-previewbar__links">
				<?php foreach ( $args['template_preview']['links'] as $link ) : ?>
					<?php if ( ! empty( $link['current'] ) ) : ?>
						<strong><?php echo esc_html( $link['label'] ); ?></strong>
					<?php else : ?>
						<a href="<?php echo esc_url( $link['url'] ); ?>"><?php echo esc_html( $link['label'] ); ?></a>
					<?php endif; ?>
				<?php endforeach; ?>
			</span>
		<?php endif; ?>
		<?php if ( ! empty( $args['template_preview']['layout_links'] ) ) : ?>
			<span class="checkflow-previewbar__layouts">
				<?php esc_html_e( 'Page layout:', 'checkflow' ); ?>
				<?php foreach ( $args['template_preview']['layout_links'] as $layout_link ) : ?>
					<?php if ( ! empty( $layout_link['current'] ) ) : ?>
						<strong><?php echo esc_html( $layout_link['label'] ); ?></strong>
					<?php else : ?>
						<a href="<?php echo esc_url( $layout_link['url'] ); ?>"><?php echo esc_html( $layout_link['label'] ); ?></a>
					<?php endif; ?>
				<?php endforeach; ?>
			</span>
		<?php endif; ?>
	</div>
<?php elseif ( checkflow_is_preview_request() ) : ?>
	<div class="checkflow-previewbar" role="status">
		<strong><?php esc_html_e( 'Preview', 'checkflow' ); ?></strong>
		<?php esc_html_e( 'This is the saved journey, so unsaved editor changes are not shown. No order is created and no payment is taken.', 'checkflow' ); ?>
		<a class="checkflow-previewbar__off" href="<?php echo esc_url( checkflow_preview_off_url() ); ?>"><?php esc_html_e( 'Turn off preview', 'checkflow' ); ?></a>
	</div>
<?php endif; ?>
<main class="checkflow-main">
	<?php echo $args['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</main>
<?php if ( $show_footer ) : ?>
<footer class="checkflow-footer">
	<span><?php echo esc_html( get_bloginfo( 'name' ) ); ?></span>
	<?php if ( ! empty( $template_preview ) ) : ?>
		<span><?php esc_html_e( 'Template preview', 'checkflow' ); ?></span>
	<?php endif; ?>
</footer>
<?php endif; ?>
<?php wp_footer(); ?>
</body>
</html>
