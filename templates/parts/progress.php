<?php
/**
 * Journey progress.
 *
 * @var array $args Template args.
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template variables are provided by the template loader.

$funnel = $args['funnel'];
$current = $args['step'];
$steps  = array();
foreach ( $funnel->steps as $step ) {
	if ( 'login' === $step->type ) {
		continue;
	}
	$steps[] = $step;
}
if ( count( $steps ) < 2 ) {
	return;
}
$current_index = 0;
$is_preview    = Checkflow_Resolver::is_template_preview();
foreach ( $steps as $index => $step ) {
	$found = ( '' !== (string) $step->key && '' !== (string) $current->key ) ? $step->key === $current->key : $step->id === $current->id;
	if ( $found ) {
		$current_index = $index;
	}
}
?>
<nav class="checkflow-progress" aria-label="<?php esc_attr_e( 'Checkout progress', 'checkflow' ); ?>">
	<ol>
		<?php foreach ( $steps as $index => $step ) : ?>
			<?php
			$state = $index < $current_index ? 'is-complete' : ( $index === $current_index ? 'is-current' : 'is-upcoming' );
			// dashicons-credit-card no longer exists in current WordPress
			// builds, which left the checkout step as an empty circle.
			$icon  = $index < $current_index ? 'dashicons-yes' : ( 'checkout' === $step->type ? 'dashicons-money-alt' : ( 'thankyou' === $step->type ? 'dashicons-heart' : ( 'offer' === $step->type ? 'dashicons-tag' : 'dashicons-cart' ) ) );
			?>
			<li class="<?php echo esc_attr( $state ); ?>"<?php echo 'is-current' === $state ? ' aria-current="step"' : ''; ?>>
				<?php if ( $index < $current_index ) : ?>
					<?php $step_url = $is_preview ? add_query_arg( 'template_step', $step->key, Checkflow_Resolver::template_preview_url() ) : $step->url(); ?>
					<a href="<?php echo esc_url( $step_url ); ?>" aria-label="<?php echo esc_attr( checkflow_step_string( $step, $step->title ) ); ?>">
				<?php else : ?>
					<span>
				<?php endif; ?>
					<span class="checkflow-progress__icon"><span class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span></span>
					<span class="checkflow-progress__label"><?php echo esc_html( checkflow_step_string( $step, $step->title ) ); ?></span>
				<?php if ( $index < $current_index ) : ?>
					</a>
				<?php else : ?>
					</span>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ol>
	<div class="checkflow-progress__bar"><span style="width:<?php echo esc_attr( $current_index > 0 ? min( 100, ( $current_index / max( 1, count( $steps ) - 1 ) ) * 100 ) : 0 ); ?>%"></span></div>
</nav>
