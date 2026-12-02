<?php
/**
 * WooCommerce > CookieROAS: the settings page.
 *
 * @package CookieROAS_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

const COOKIEROAS_SAVE_ACTION = 'cookieroas_save_settings';
const COOKIEROAS_NOTICE_KEY  = 'cookieroas_notice_';

add_action(
	'admin_menu',
	function () {
		add_submenu_page( 'woocommerce', 'CookieROAS', 'CookieROAS', 'manage_woocommerce', 'cookieroas', 'cookieroas_settings_page' );
	},
	60
);

/**
 * The text for a save outcome code.
 *
 * @param string $code The outcome.
 * @return string
 */
function cookieroas_notice_text( $code ) {
	$texts = array(
		'saved'             => __( 'Saved. Paid orders now go to CookieROAS.', 'cookieroas-for-woocommerce' ),
		'saved_no_token'    => __( 'Saved. Add an order token to send orders to CookieROAS.', 'cookieroas-for-woocommerce' ),
		'deleted'           => __( 'Saved. The order token was removed and the webhook deleted.', 'cookieroas-for-woocommerce' ),
		'bad_origin'        => __( 'The CookieROAS address must be an https address without a path, such as https://cookieroas.eu.', 'cookieroas-for-woocommerce' ),
		'bad_token'         => __( 'That is not an order token. Copy it from CookieROAS, Tracking > Setup; it starts with cro_live_.', 'cookieroas-for-woocommerce' ),
		'bad_snippet'       => __( 'The measuring code must be the install code from CookieROAS: only script tags that load a script from an https address, with no code in them.', 'cookieroas-for-woocommerce' ),
		'snippet_forbidden' => __( 'Only an administrator who may add unfiltered HTML can change the measuring code.', 'cookieroas-for-woocommerce' ),
		'webhook_not_saved' => __( 'WooCommerce did not save the webhook. Check WooCommerce > Settings > Advanced > Webhooks.', 'cookieroas-for-woocommerce' ),
	);
	return isset( $texts[ $code ] ) ? $texts[ $code ] : '';
}

/**
 * Renders the settings page.
 */
function cookieroas_settings_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$origin  = (string) get_option( COOKIEROAS_OPTION_ORIGIN, COOKIEROAS_DEFAULT_ORIGIN );
	$token   = (string) get_option( COOKIEROAS_OPTION_TOKEN, '' );
	$snippet = (string) get_option( COOKIEROAS_OPTION_SNIPPET, '' );
	$webhook = cookieroas_webhook();
	// The outcome of the last save by this user, kept for one page view.
	$notice = cookieroas_notice_text( (string) get_transient( COOKIEROAS_NOTICE_KEY . get_current_user_id() ) );
	delete_transient( COOKIEROAS_NOTICE_KEY . get_current_user_id() );
	?>
	<div class="wrap">
		<h1>CookieROAS</h1>
		<?php if ( '' !== $notice ) : ?>
			<div class="notice notice-info"><p><?php echo esc_html( $notice ); ?></p></div>
		<?php endif; ?>
		<p><?php esc_html_e( 'Paste your order token and measuring code from CookieROAS. The plugin adds the WooCommerce webhook that sends paid orders, and places the measuring code in the head of every page.', 'cookieroas-for-woocommerce' ); ?></p>
		<p class="description"><?php esc_html_e( 'Privacy: the webhook sends WooCommerce\'s order data, including billing details, plus the kept ad click ids to CookieROAS, which processes them on your behalf. Mention CookieROAS as a processor in your privacy policy.', 'cookieroas-for-woocommerce' ); ?>
			<a href="https://cookieroas.eu/data-processing-agreement" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Data processing agreement', 'cookieroas-for-woocommerce' ); ?></a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( COOKIEROAS_SAVE_ACTION ); ?>">
			<?php wp_nonce_field( COOKIEROAS_SAVE_ACTION ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="cookieroas-origin"><?php esc_html_e( 'CookieROAS address', 'cookieroas-for-woocommerce' ); ?></label></th>
					<td><input type="url" class="regular-text" id="cookieroas-origin" name="cookieroas_origin" value="<?php echo esc_attr( $origin ); ?>">
					<p class="description"><?php esc_html_e( 'Change it only when you run CookieROAS yourself.', 'cookieroas-for-woocommerce' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="cookieroas-token"><?php esc_html_e( 'Order token', 'cookieroas-for-woocommerce' ); ?></label></th>
					<td><input type="password" class="regular-text" id="cookieroas-token" name="cookieroas_token" value="" autocomplete="off"
						placeholder="<?php echo esc_attr( cookieroas_token_valid( $token ) ? __( 'Saved; leave empty to keep it', 'cookieroas-for-woocommerce' ) : 'cro_live_…' ); ?>">
					<?php if ( cookieroas_token_valid( $token ) ) : ?>
						<label><input type="checkbox" name="cookieroas_remove_token" value="1"> <?php esc_html_e( 'Remove the token and stop sending orders', 'cookieroas-for-woocommerce' ); ?></label>
					<?php endif; ?>
					<p class="description"><?php esc_html_e( 'CookieROAS, Tracking > Setup > order token. It is also the webhook secret.', 'cookieroas-for-woocommerce' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="cookieroas-snippet"><?php esc_html_e( 'Measuring code', 'cookieroas-for-woocommerce' ); ?></label></th>
					<td><textarea class="large-text code" rows="6" id="cookieroas-snippet" name="cookieroas_snippet"<?php disabled( ! current_user_can( 'unfiltered_html' ) ); ?>><?php echo esc_textarea( $snippet ); ?></textarea>
					<p class="description"><?php esc_html_e( 'The install code from CookieROAS, Tracking > Setup. Leave it empty when your theme or tag manager already loads it.', 'cookieroas-for-woocommerce' ); ?></p>
					<?php if ( null === cookieroas_snippet_tags( $snippet ) ) : ?>
					<p class="description"><strong><?php esc_html_e( 'This code is not placed: it is not plain CookieROAS script tags. Paste the install code again.', 'cookieroas-for-woocommerce' ); ?></strong></p>
					<?php endif; ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Order webhook', 'cookieroas-for-woocommerce' ); ?></th>
					<td>
					<?php
					if ( $webhook ) {
						printf(
							/* translators: 1: webhook status, 2: number of failed deliveries in a row */
							esc_html__( 'Status: %1$s. Failed deliveries in a row: %2$d. WooCommerce turns a webhook off after 5.', 'cookieroas-for-woocommerce' ),
							esc_html( $webhook->get_status() ),
							(int) $webhook->get_failure_count()
						);
					} else {
						esc_html_e( 'Not set up yet.', 'cookieroas-for-woocommerce' );
					}
					?>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

add_action(
	'admin_post_' . COOKIEROAS_SAVE_ACTION,
	function () {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( '', 403 );
		}
		check_admin_referer( COOKIEROAS_SAVE_ACTION );
		$input = array(
			'cookieroas_origin'       => isset( $_POST['cookieroas_origin'] ) ? sanitize_text_field( wp_unslash( $_POST['cookieroas_origin'] ) ) : '',
			'cookieroas_token'        => isset( $_POST['cookieroas_token'] ) ? sanitize_text_field( wp_unslash( $_POST['cookieroas_token'] ) ) : '',
			'cookieroas_remove_token' => ! empty( $_POST['cookieroas_remove_token'] ),
		);
		if ( isset( $_POST['cookieroas_snippet'] ) && is_string( $_POST['cookieroas_snippet'] ) ) {
			// Script tags, which sanitize_text_field() would strip: checked against an allowlist of
			// CookieROAS install code and written out again by cookieroas_snippet_clean().
			$input['cookieroas_snippet'] = wp_unslash( $_POST['cookieroas_snippet'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated in cookieroas_save_settings().
		}
		$outcome = cookieroas_save_settings( $input, get_current_user_id(), current_user_can( 'unfiltered_html' ) );
		set_transient( COOKIEROAS_NOTICE_KEY . get_current_user_id(), $outcome, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=cookieroas' ) );
		exit;
	}
);

/**
 * Checks and saves the form, then syncs the webhook. Nothing is saved when a
 * field is invalid.
 *
 * @param array $input          The posted fields, unslashed.
 * @param int   $user_id        The saving user.
 * @param bool  $may_set_snippet Whether the user may save unfiltered HTML.
 * @return string An outcome code for cookieroas_notice_text().
 */
function cookieroas_save_settings( $input, $user_id, $may_set_snippet ) {
	$origin = cookieroas_normalize_origin( isset( $input['cookieroas_origin'] ) ? $input['cookieroas_origin'] : '' );
	if ( '' === $origin ) {
		return 'bad_origin';
	}
	$remove = ! empty( $input['cookieroas_remove_token'] );
	$token  = isset( $input['cookieroas_token'] ) && is_string( $input['cookieroas_token'] ) ? trim( $input['cookieroas_token'] ) : '';
	if ( '' !== $token && ! cookieroas_token_valid( $token ) ) {
		return 'bad_token';
	}
	$snippet = null;
	if ( isset( $input['cookieroas_snippet'] ) ) {
		$current = (string) get_option( COOKIEROAS_OPTION_SNIPPET, '' );
		$posted  = is_string( $input['cookieroas_snippet'] ) ? trim( str_replace( "\r\n", "\n", $input['cookieroas_snippet'] ) ) : '';
		if ( $posted !== $current ) {
			if ( ! $may_set_snippet ) {
				return 'snippet_forbidden';
			}
			$snippet = cookieroas_snippet_clean( $posted );
			if ( null === $snippet ) {
				return 'bad_snippet';
			}
		}
	}

	update_option( COOKIEROAS_OPTION_ORIGIN, $origin );
	if ( $remove ) {
		delete_option( COOKIEROAS_OPTION_TOKEN );
	} elseif ( '' !== $token ) {
		update_option( COOKIEROAS_OPTION_TOKEN, $token, false );
	}
	if ( null !== $snippet ) {
		update_option( COOKIEROAS_OPTION_SNIPPET, $snippet );
	}

	$sync = cookieroas_sync_webhook( $user_id );
	if ( 'active' === $sync ) {
		return 'saved';
	}
	if ( 'deleted' === $sync ) {
		return 'deleted';
	}
	return 'none' === $sync ? 'saved_no_token' : $sync;
}
