<?php
/**
 * Step shell.
 *
 * @var array $args Template args.
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template variables are provided by the template loader.

$funnel   = $args['funnel'];
$step     = $args['step'];
$content  = $args['content'];
$progress = ! empty( $args['progress'] );
$preview_note = Checkflow_Variants::preview_fallback_note( $step );
?>
<div class="checkflow checkflow--<?php echo esc_attr( $step->type ); ?>" data-checkflow-funnel="<?php echo esc_attr( $funnel->slug ); ?>" data-checkflow-step="<?php echo esc_attr( $step->key ); ?>">
	<?php if ( '' !== $preview_note ) : ?>
		<div class="checkflow-previewnote" role="status"><?php echo esc_html( $preview_note ); ?></div>
	<?php endif; ?>
	<div class="checkflow__inner">
		<?php if ( $progress ) : ?>
			<?php echo Checkflow_Steps::progress( $funnel, $step ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<?php endif; ?>

		<?php if ( Checkflow_Auth::satisfied( $funnel ) && in_array( $step->type, array( 'cart', 'checkout' ), true ) && function_exists( 'wc_print_notices' ) ) : ?>
			<?php wc_print_notices(); ?>
		<?php endif; ?>

		<div class="checkflow__content">
			<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</div>

		<?php if ( Checkflow_Steps::shows_secure_footer( $funnel, $step ) ) : ?>
			<p class="checkflow__secure">
				<span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
				<?php esc_html_e( 'Secure checkout · encrypted connection', 'checkflow' ); ?>
			</p>
		<?php endif; ?>
	</div>
</div>
