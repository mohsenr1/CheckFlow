<?php
/**
 * Login / verification screen.
 *
 * @var array $args Template args.
 * @package Checkflow
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template variables are provided by the template loader.

$providers = $args['providers'];
$redirect  = $args['redirect'];
$message   = $args['message'];
$mode      = $args['mode'];
$has_otp   = in_array( 'phone_otp', $providers, true );
$has_pass  = in_array( 'password', $providers, true );
$has_token = in_array( 'jwt', $providers, true ) || in_array( 'sso', $providers, true );
?>
<div class="checkflow-auth" data-checkflow-auth data-redirect="<?php echo esc_url( $redirect ); ?>">
	<div class="checkflow-auth__header">
		<span class="checkflow-auth__icon dashicons <?php echo $has_otp ? 'dashicons-smartphone' : 'dashicons-lock'; ?>" aria-hidden="true"></span>
		<h2><?php echo $has_otp ? esc_html__( 'Sign in with your phone', 'checkflow' ) : esc_html__( 'Sign in to continue', 'checkflow' ); ?></h2>
		<p><?php echo $message ? esc_html( $message ) : esc_html__( 'No password needed — we will text you a code.', 'checkflow' ); ?></p>
	</div>

	<?php if ( is_user_logged_in() ) : ?>
		<p class="checkflow-auth__note">
			<?php
			printf(
				/* translators: %s user display name */
				esc_html__( 'You are signed in as %s, but this funnel needs a verified phone number.', 'checkflow' ),
				'<strong>' . esc_html( wp_get_current_user()->display_name ) . '</strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			);
			?>
		</p>
	<?php endif; ?>

	<?php if ( count( $providers ) > 1 ) : ?>
		<div class="checkflow-auth__tabs" role="tablist">
			<?php if ( $has_otp ) : ?>
				<button type="button" class="checkflow-auth__tab is-active" data-cf-tab="phone" role="tab"><span class="dashicons dashicons-smartphone" aria-hidden="true"></span> <?php esc_html_e( 'Phone', 'checkflow' ); ?></button>
			<?php endif; ?>
			<?php if ( $has_pass ) : ?>
				<button type="button" class="checkflow-auth__tab" data-cf-tab="password" role="tab"><span class="dashicons dashicons-lock" aria-hidden="true"></span> <?php esc_html_e( 'Password', 'checkflow' ); ?></button>
			<?php endif; ?>
			<?php if ( $has_token ) : ?>
				<button type="button" class="checkflow-auth__tab" data-cf-tab="token" role="tab"><span class="dashicons dashicons-admin-network" aria-hidden="true"></span> <?php esc_html_e( 'Access token', 'checkflow' ); ?></button>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<div class="checkflow-auth__panels">
		<?php if ( $has_otp ) : ?>
			<form class="checkflow-auth__panel is-active" data-cf-panel="phone" data-cf-provider="phone_otp">
				<label for="checkflow-phone"><?php esc_html_e( 'Phone number', 'checkflow' ); ?></label>
				<div class="checkflow-auth__row">
					<input type="tel" id="checkflow-phone" name="phone" autocomplete="tel" inputmode="tel" placeholder="+1 555 000 0000" required>
					<button type="button" class="checkflow-btn checkflow-btn--secondary" data-cf-send><?php esc_html_e( 'Send code', 'checkflow' ); ?></button>
				</div>
				<div class="checkflow-auth__code" hidden>
					<label for="checkflow-code"><?php esc_html_e( 'Verification code', 'checkflow' ); ?></label>
					<input type="text" id="checkflow-code" name="code" autocomplete="one-time-code" inputmode="numeric" maxlength="8" placeholder="123456">
					<button type="submit" class="checkflow-btn checkflow-btn--primary"><?php esc_html_e( 'Verify and continue', 'checkflow' ); ?></button>
					<button type="button" class="checkflow-link" data-cf-resend><?php esc_html_e( 'Resend code', 'checkflow' ); ?></button>
				</div>
			</form>
		<?php endif; ?>

		<?php if ( $has_pass ) : ?>
			<form class="checkflow-auth__panel<?php echo $has_otp ? '' : ' is-active'; ?>" data-cf-panel="password" data-cf-provider="password">
				<label for="checkflow-login"><?php esc_html_e( 'Phone, username or email', 'checkflow' ); ?></label>
				<input type="text" id="checkflow-login" name="login" autocomplete="username" required>
				<label for="checkflow-password"><?php esc_html_e( 'Password', 'checkflow' ); ?></label>
				<input type="password" id="checkflow-password" name="password" autocomplete="current-password" required>
				<button type="submit" class="checkflow-btn checkflow-btn--primary"><?php esc_html_e( 'Sign in', 'checkflow' ); ?></button>
				<a class="checkflow-link" href="<?php echo esc_url( wp_lostpassword_url( $redirect ) ); ?>"><?php esc_html_e( 'Forgot password?', 'checkflow' ); ?></a>
			</form>
		<?php endif; ?>

		<?php if ( $has_token ) : ?>
			<form class="checkflow-auth__panel" data-cf-panel="token" data-cf-provider="<?php echo in_array( 'jwt', $providers, true ) ? 'jwt' : 'sso'; ?>">
				<label for="checkflow-token"><?php esc_html_e( 'Access token', 'checkflow' ); ?></label>
				<textarea id="checkflow-token" name="token" rows="3" class="checkflow-mono" placeholder="eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9…" required></textarea>
				<button type="submit" class="checkflow-btn checkflow-btn--primary"><?php esc_html_e( 'Verify token', 'checkflow' ); ?></button>
				<p class="checkflow-auth__hint"><?php esc_html_e( 'Paste the signed token issued by your account API or SSO provider.', 'checkflow' ); ?></p>
			</form>
		<?php endif; ?>
	</div>

	<p class="checkflow-auth__message" role="status" aria-live="polite"></p>

	<?php if ( 'required' !== $mode ) : ?>
		<a class="checkflow-link checkflow-auth__guest" href="<?php echo esc_url( $redirect ); ?>"><?php esc_html_e( 'Continue as guest', 'checkflow' ); ?></a>
	<?php endif; ?>
</div>
