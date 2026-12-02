<?php
/**
 * Deleting the plugin deletes its webhook and settings.
 *
 * @package CookieROAS_For_WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$cookieroas_webhook_id = (int) get_option( 'cookieroas_webhook_id', 0 );
if ( $cookieroas_webhook_id > 0 && class_exists( 'WC_Webhook' ) ) {
	$cookieroas_webhook = new WC_Webhook( $cookieroas_webhook_id );
	if ( $cookieroas_webhook->get_id() ) {
		$cookieroas_webhook->delete( true );
	}
}
foreach ( array( 'cookieroas_origin', 'cookieroas_order_token', 'cookieroas_snippet', 'cookieroas_webhook_id' ) as $cookieroas_option ) {
	delete_option( $cookieroas_option );
}
