<?php
/**
 * The connection to CookieROAS: the address, the order token, the measuring
 * code and the WooCommerce webhook that sends orders to CookieROAS.
 *
 * The webhook is a normal WooCommerce webhook (WooCommerce > Settings >
 * Advanced > Webhooks), the same one the install guide asks to add by hand:
 * topic Order updated, API version WP REST API Integration v3, the order
 * token as its secret, delivered to
 * <address>/api/public/order-webhooks/woocommerce/<order token>.
 * The plugin only creates, updates, pauses and deletes that one webhook.
 *
 * @package CookieROAS_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

const COOKIEROAS_OPTION_ORIGIN     = 'cookieroas_origin';
const COOKIEROAS_OPTION_TOKEN      = 'cookieroas_order_token';
const COOKIEROAS_OPTION_SNIPPET    = 'cookieroas_snippet';
const COOKIEROAS_OPTION_WEBHOOK_ID = 'cookieroas_webhook_id';
const COOKIEROAS_DEFAULT_ORIGIN    = 'https://cookieroas.eu';
const COOKIEROAS_WEBHOOK_NAME      = 'CookieROAS orders';
const COOKIEROAS_SNIPPET_MAX       = 20000;

/**
 * The https origin of a CookieROAS address, or '' when it is not one. A path,
 * query, fragment or user name is not allowed, so the token cannot be sent
 * anywhere but the address itself.
 *
 * @param mixed $value The address as typed.
 * @return string
 */
function cookieroas_normalize_origin( $value ) {
	if ( ! is_string( $value ) ) {
		return '';
	}
	$value = rtrim( trim( $value ), '/' );
	if ( 1 !== preg_match( '#^https://([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+)(:[0-9]{1,5})?$#i', $value, $match ) ) {
		return '';
	}
	return 'https://' . strtolower( $match[1] ) . ( isset( $match[2] ) ? $match[2] : '' );
}

/**
 * Whether a value is a CookieROAS order token (Tracking > Setup > order token).
 *
 * @param mixed $value The token as pasted.
 * @return bool
 */
function cookieroas_token_valid( $value ) {
	return is_string( $value ) && 1 === preg_match( '/^cro_live_[0-9a-f]{64}$/', $value );
}

/**
 * The webhook's delivery address.
 *
 * @param string $origin A normalized origin.
 * @param string $token  A valid order token.
 * @return string
 */
function cookieroas_webhook_delivery_url( $origin, $token ) {
	return $origin . '/api/public/order-webhooks/woocommerce/' . $token;
}

/**
 * The script tags of the measuring code, or null when the code is anything
 * else. CookieROAS install code is only external <script src> tags with
 * settings in data- attributes, so that is all this accepts: no inline
 * JavaScript, no other tags and no other attributes. The plugin never prints
 * pasted code; it prints these tags with wp_print_script_tag().
 *
 * @param mixed $value The code as pasted.
 * @return array<int, array<string, string|bool>>|null An empty array for no code.
 */
function cookieroas_snippet_tags( $value ) {
	if ( ! is_string( $value ) || strlen( $value ) > COOKIEROAS_SNIPPET_MAX ) {
		return null;
	}
	$value = trim( $value );
	if ( '' === $value ) {
		return array();
	}
	if ( ! preg_match_all( '#\G\s*<script\b([^<>]*)>\s*</script>\s*#i', $value, $matches, PREG_SET_ORDER ) ) {
		return null;
	}
	$length = 0;
	foreach ( $matches as $match ) {
		$length += strlen( $match[0] );
	}
	if ( strlen( $value ) !== $length || count( $matches ) > 4 ) {
		return null;
	}
	$tags = array();
	foreach ( $matches as $match ) {
		$attrs = cookieroas_snippet_attributes( $match[1] );
		if ( null === $attrs || ! isset( $attrs['src'] ) ) {
			return null;
		}
		$tags[] = $attrs;
	}
	return $tags;
}

/**
 * The attributes of one install-code script tag, or null when one is not
 * allowed or has a value it cannot have.
 *
 * @param string $text The text between "<script" and ">".
 * @return array<string, string|bool>|null
 */
function cookieroas_snippet_attributes( $text ) {
	$attrs = array();
	$text  = trim( $text );
	while ( '' !== $text ) {
		if ( 1 !== preg_match( '#^([a-z][a-z-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'))?\s*#i', $text, $match ) ) {
			return null;
		}
		$text  = (string) substr( $text, strlen( $match[0] ) );
		$name  = strtolower( $match[1] );
		$given = isset( $match[2] ) || isset( $match[3] );
		$value = isset( $match[3] ) ? $match[3] : ( isset( $match[2] ) ? $match[2] : '' );
		if ( isset( $attrs[ $name ] ) ) {
			return null;
		}
		if ( 'async' === $name || 'defer' === $name ) {
			$ok    = ! $given || '' === $value || $name === $value;
			$value = true;
		} elseif ( 'src' === $name ) {
			$ok = 1 === preg_match( '#^https://[a-z0-9.-]+(:[0-9]{1,5})?/[A-Za-z0-9/._~%?=&;-]*$#i', $value );
		} elseif ( 'id' === $name ) {
			$ok = 1 === preg_match( '/^[a-z][a-z0-9-]{0,63}$/', $value );
		} elseif ( 'integrity' === $name ) {
			$ok = 1 === preg_match( '#^sha(256|384|512)-[A-Za-z0-9+/=]+$#', $value );
		} elseif ( 'crossorigin' === $name ) {
			$ok = 'anonymous' === $value;
		} elseif ( 0 === strpos( $name, 'data-' ) ) {
			$ok = 1 === preg_match( '/^[A-Za-z0-9_.:-]{1,200}$/', $value );
		} else {
			$ok = false;
		}
		if ( ! $ok ) {
			return null;
		}
		$attrs[ $name ] = 'src' === $name ? str_replace( '&amp;', '&', $value ) : $value;
	}
	return $attrs;
}

/**
 * The measuring code as it is saved: its script tags written out again, or
 * null when it is not CookieROAS install code (see cookieroas_snippet_tags()).
 *
 * @param mixed $value The code as pasted.
 * @return string|null '' clears it.
 */
function cookieroas_snippet_clean( $value ) {
	$tags = cookieroas_snippet_tags( $value );
	if ( null === $tags ) {
		return null;
	}
	$lines = array();
	foreach ( $tags as $attrs ) {
		$parts = array();
		foreach ( $attrs as $name => $attr ) {
			$parts[] = true === $attr ? $name : $name . '="' . str_replace( '&', '&amp;', $attr ) . '"';
		}
		$lines[] = '<script ' . implode( ' ', $parts ) . '></script>';
	}
	return implode( "\n", $lines );
}

/**
 * The plugin's webhook, or null when it was never made or was deleted.
 *
 * @return WC_Webhook|null
 */
function cookieroas_webhook() {
	$id = (int) get_option( COOKIEROAS_OPTION_WEBHOOK_ID, 0 );
	if ( $id <= 0 || ! class_exists( 'WC_Webhook' ) ) {
		return null;
	}
	$webhook = new WC_Webhook( $id );
	return $webhook->get_id() ? $webhook : null;
}

/**
 * Makes the webhook match the saved address and token: creates or updates it
 * when both are there, deletes it when the token was removed.
 *
 * @param int $user_id The user whose permissions WooCommerce uses to build the payload.
 * @return string 'active', 'deleted', 'none' or an error code.
 */
function cookieroas_sync_webhook( $user_id ) {
	if ( ! class_exists( 'WC_Webhook' ) ) {
		return 'woocommerce_missing';
	}
	$origin  = cookieroas_normalize_origin( get_option( COOKIEROAS_OPTION_ORIGIN, COOKIEROAS_DEFAULT_ORIGIN ) );
	$token   = (string) get_option( COOKIEROAS_OPTION_TOKEN, '' );
	$webhook = cookieroas_webhook();
	if ( '' === $origin || ! cookieroas_token_valid( $token ) ) {
		if ( $webhook ) {
			$webhook->delete( true );
		}
		delete_option( COOKIEROAS_OPTION_WEBHOOK_ID );
		return $webhook ? 'deleted' : 'none';
	}
	if ( ! $webhook ) {
		$webhook = new WC_Webhook();
	}
	$webhook->set_name( COOKIEROAS_WEBHOOK_NAME );
	if ( ! $webhook->get_user_id() ) {
		$webhook->set_user_id( (int) $user_id );
	}
	$webhook->set_topic( 'order.updated' );
	$webhook->set_api_version( 'wp_api_v3' );
	$webhook->set_secret( $token );
	$webhook->set_delivery_url( cookieroas_webhook_delivery_url( $origin, $token ) );
	$webhook->set_status( 'active' );
	$id = $webhook->save();
	if ( ! $id ) {
		return 'webhook_not_saved';
	}
	update_option( COOKIEROAS_OPTION_WEBHOOK_ID, (int) $id, false );
	return 'active';
}

/**
 * Pauses (on deactivation) or resumes (on activation) the webhook, without
 * changing anything else.
 *
 * @param string $status 'paused' or 'active'.
 */
function cookieroas_set_webhook_status( $status ) {
	$webhook = cookieroas_webhook();
	if ( $webhook && $webhook->get_status() !== $status ) {
		$webhook->set_status( $status );
		$webhook->save();
	}
}

// Early in <head>: first window.CookieROASKeep (the inline script registered
// in cookieroas-for-woocommerce.php, printed here instead of with the other
// head scripts so it comes before the snippet that reads it), then the
// measuring code's script tags.
add_action(
	'wp_head',
	function () {
		if ( wp_script_is( COOKIEROAS_KEEP_HANDLE, 'enqueued' ) ) {
			wp_scripts()->do_items( array( COOKIEROAS_KEEP_HANDLE ) );
		}
		// Checked again on every page, so code saved by an older version that
		// is not plain CookieROAS script tags is never printed.
		$tags = cookieroas_snippet_tags( get_option( COOKIEROAS_OPTION_SNIPPET, '' ) );
		foreach ( (array) $tags as $attrs ) {
			wp_print_script_tag( $attrs );
		}
	},
	2
);
