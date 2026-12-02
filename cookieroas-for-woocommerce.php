<?php
/**
 * Plugin Name: CookieROAS for WooCommerce
 * Description: Connects WooCommerce to CookieROAS: paste your order token and measuring code, and the plugin adds the webhook that sends paid orders and places the measuring code. It also keeps the ad click ids of the landing page with the order, labels new and returning customers, and keeps a server-set copy of the CookieROAS snippet's click records after consent, so Safari does not erase them after 7 days.
 * Version: 2.0.4
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.5
 * WC tested up to: 11.3
 * Plugin URI: https://cookieroas.eu/docs/orders/woocommerce
 * Author: CookieROAS
 * Author URI: https://cookieroas.eu
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: cookieroas-for-woocommerce
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation, either version 2 of the License, or (at your option)
 * any later version. It is distributed WITHOUT ANY WARRANTY; see the LICENSE
 * file in this folder. Copyright (C) 2026 WSV Commerce B.V.
 *
 * Connection (2.0.0): WooCommerce > CookieROAS takes the CookieROAS address,
 * the order token and the measuring code. The plugin then creates the
 * WooCommerce webhook that sends paid orders to CookieROAS (topic Order
 * updated, the order token as secret), keeps it in step with the settings,
 * pauses it when the plugin is deactivated and deletes it when the plugin is
 * deleted. It prints the measuring code early in <head>. See
 * includes/connection.php and includes/admin.php.
 *
 * Click ids: on a page whose URL has an ad click id (gclid, fbclid, ...),
 * a small script posts the click ids to WooCommerce's own AJAX endpoint. The
 * click ids are kept in the WooCommerce session (WooCommerce's cart session
 * cookie) and saved on the order at checkout as the meta
 * _cookieroas_click_ids, for example "gclid=abc&fbclid=def". The order
 * webhook to CookieROAS carries it in meta_data. CookieROAS uses it only for
 * its own ROAS and never sends it to an ad platform. The script runs from the
 * browser so that it also works behind a page cache that ignores click ids.
 *
 * New or returning customer: at checkout the plugin also saves the meta
 * _cookieroas_customer_type, "new" or "returning": returning when the shop
 * has a paid order with the same billing email in the 365 days before. The
 * shop knows its whole history, so CookieROAS uses this label instead of its
 * own order history, and sends it to the ad platforms that take it (only
 * with granted marketing consent there).
 *
 * Keep copy (1.2.0): Safari erases what a script stores (localStorage and
 * cookies written by JavaScript) after 7 days without a visit, 24 hours after
 * an ad click. A cookie set by the shop's own server keeps its lifetime. The
 * plugin tells the CookieROAS snippet about its endpoint
 * (window.CookieROASKeep = "/?wc-ajax=cookieroas_keep"). Only after granted
 * marketing consent, the snippet stores a copy of its own records there: the
 * visitor id of its marketing context with the click ids and campaigns, and
 * the click continuity of Google Ads, Meta, Microsoft Ads and TikTok. The
 * plugin sets each as an HttpOnly, Secure, SameSite=Strict cookie on the
 * shop's own domain for at most 90 days from the click, reads it back when
 * the snippet's own copy is gone, and deletes it when the snippet asks
 * (a refused consent or a logout). The plugin only checks the shape of a
 * copy; it never reads or sends the click ids itself.
 *
 * @package CookieROAS_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/connection.php';
require_once __DIR__ . '/includes/admin.php';

// Deactivating pauses the order webhook; activating again resumes it.
register_activation_hook(
	__FILE__,
	function () {
		cookieroas_set_webhook_status( 'active' );
	}
);
register_deactivation_hook(
	__FILE__,
	function () {
		cookieroas_set_webhook_status( 'paused' );
	}
);

const COOKIEROAS_CLICK_IDS_META     = '_cookieroas_click_ids';
const COOKIEROAS_CLICK_IDS_SESSION  = 'cookieroas_click_ids';
const COOKIEROAS_CLICK_IDS_ACTION   = 'cookieroas_click_ids';
const COOKIEROAS_CUSTOMER_TYPE_META = '_cookieroas_customer_type';
const COOKIEROAS_CUSTOMER_LOOKBACK  = 365 * DAY_IN_SECONDS;
const COOKIEROAS_KEEP_ACTION        = 'cookieroas_keep';
const COOKIEROAS_KEEP_MAX_AGE       = 90 * DAY_IN_SECONDS;
const COOKIEROAS_KEEP_MAX_LENGTH    = 3072;
const COOKIEROAS_KEEP_HANDLE        = 'cookieroas-keep';
const COOKIEROAS_VERSION            = '2.0.4';

/**
 * The click id parameters CookieROAS reads; the same list as the core's
 * ORDER_CLICK_ID_PARAMETERS (lib/consent-delivery/order-click-ids.ts).
 *
 * @return string[]
 */
function cookieroas_click_id_parameters() {
	return array( 'gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'ttclid', 'epik', 'ScCid', 'li_fat_id', 'rdt_cid', 'twclid', 'oppref' );
}

/**
 * The click ids in a query string, as "gclid=abc&fbclid=def", or '' when it
 * has none. A parameter given twice with different values is dropped: which
 * click it was is unknown. Values are checked, never decoded into anything
 * else.
 *
 * @param mixed $query The query string of the landing page.
 * @return string
 */
function cookieroas_click_ids_from_query( $query ) {
	if ( ! is_string( $query ) || '' === $query || strlen( $query ) > 8192 ) {
		return '';
	}
	$values = array();
	foreach ( explode( '&', ltrim( $query, '?' ) ) as $pair ) {
		$parts = explode( '=', $pair, 2 );
		if ( 2 !== count( $parts ) ) {
			continue;
		}
		$name  = rawurldecode( $parts[0] );
		$value = trim( rawurldecode( str_replace( '+', ' ', $parts[1] ) ) );
		if ( in_array( $name, cookieroas_click_id_parameters(), true ) ) {
			$values[ $name ][ $value ] = true;
		}
	}
	$out = array();
	foreach ( cookieroas_click_id_parameters() as $name ) {
		if ( ! isset( $values[ $name ] ) || 1 !== count( $values[ $name ] ) ) {
			continue;
		}
		$value = (string) array_key_first( $values[ $name ] );
		if ( 1 === preg_match( '/^[A-Za-z0-9._~-]{1,512}$/', $value ) ) {
			$out[] = $name . '=' . $value;
		}
	}
	return implode( '&', $out );
}

/**
 * The keep cookie for one of the snippet's record names, or '' when the name
 * is not one. The snippet names its records "__Host-crm_<record>_v1_<site>";
 * the copy gets its own name so it never replaces the snippet's own cookie.
 *
 * @param mixed $name The snippet's record name.
 * @return string
 */
function cookieroas_keep_cookie_name( $name ) {
	if ( ! is_string( $name ) || 1 !== preg_match( '/^__Host-crm_(gads|meta|msads|tiktok|mctx)_v1_([A-Za-z0-9]{1,64})$/', $name, $match ) ) {
		return '';
	}
	return '__Host-crmk_' . $match[1] . '_v1_' . $match[2];
}

/**
 * Whether a decoded copy has the shape of a snippet record: JSON with v = 1,
 * the site id (s), the click or visitor id (c) and the original time (o).
 *
 * @param mixed $json The record as JSON text.
 * @return bool
 */
function cookieroas_keep_record_valid( $json ) {
	if ( ! is_string( $json ) || '' === $json || strlen( $json ) > COOKIEROAS_KEEP_MAX_LENGTH ) {
		return false;
	}
	$record = json_decode( $json, true );
	return is_array( $record ) && isset( $record['v'], $record['s'], $record['c'], $record['o'] )
		&& 1 === $record['v'] && is_string( $record['s'] ) && is_string( $record['c'] ) && is_int( $record['o'] );
}

/**
 * The keep endpoint as a same-origin path for the snippet, or '' without WooCommerce.
 *
 * @return string
 */
function cookieroas_keep_path() {
	if ( ! class_exists( 'WC_AJAX' ) ) {
		return '';
	}
	$parts = wp_parse_url( WC_AJAX::get_endpoint( COOKIEROAS_KEEP_ACTION ) );
	$path  = ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	return 1 === preg_match( '#^/(?!/)[A-Za-z0-9/?=&_.-]{0,200}$#', $path ) ? $path : '';
}

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

// The script: only acts when the URL has a known click id parameter.
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! class_exists( 'WC_AJAX' ) ) {
			return;
		}
		$config = array(
			'endpoint'   => WC_AJAX::get_endpoint( COOKIEROAS_CLICK_IDS_ACTION ),
			'parameters' => cookieroas_click_id_parameters(),
		);
		wp_register_script( 'cookieroas-click-ids', '', array(), COOKIEROAS_VERSION, array( 'in_footer' => true ) );
		wp_enqueue_script( 'cookieroas-click-ids' );
		wp_add_inline_script(
			'cookieroas-click-ids',
			'(function(c){var s=window.location.search;if(!s||typeof fetch!=="function"||typeof URLSearchParams!=="function")return;'
			. 'var p=new URLSearchParams(s),k=false;for(var i=0;i<c.parameters.length;i++){if(p.has(c.parameters[i])){k=true;break;}}'
			. 'if(!k)return;fetch(c.endpoint,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded"},'
			. 'body:"q="+encodeURIComponent(s.slice(1))}).catch(function(){});})(' . wp_json_encode( $config ) . ');'
		);
	}
);

// Tells the CookieROAS snippet where its keep copies live, as an inline
// script on its own handle. It is printed early in <head> by the measuring
// code's wp_head callback (includes/connection.php), right before the snippet
// that reads it.
add_action(
	'wp_enqueue_scripts',
	function () {
		$path = cookieroas_keep_path();
		if ( '' === $path ) {
			return;
		}
		wp_register_script( COOKIEROAS_KEEP_HANDLE, '', array(), COOKIEROAS_VERSION, array( 'in_footer' => false ) );
		wp_enqueue_script( COOKIEROAS_KEEP_HANDLE );
		wp_add_inline_script( COOKIEROAS_KEEP_HANDLE, 'window.CookieROASKeep=' . wp_json_encode( $path ) . ';' );
	}
);

/**
 * Whether a request to a visitor endpoint comes from the shop's own pages:
 * no Sec-Fetch-Site other than same-origin, and an Origin header that is the
 * shop's own (required for POST, which browsers always send it with).
 *
 * @param bool $https_only     Whether the Origin must be https.
 * @param bool $require_origin Whether a request without an Origin header is refused.
 * @return bool
 */
function cookieroas_same_origin_request( $https_only, $require_origin ) {
	$home   = wp_parse_url( home_url() );
	$host   = ( isset( $home['host'] ) ? strtolower( $home['host'] ) : '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
	$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) ) : '';
	$site   = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';
	if ( '' === $host || ( '' !== $site && 'same-origin' !== $site ) ) {
		return false;
	}
	if ( '' === $origin ) {
		return ! $require_origin;
	}
	return ( 'https://' . $host ) === $origin || ( ! $https_only && ( 'http://' . $host ) === $origin );
}

// Keep endpoint: GET ?n=<record name> returns {"v": copy}; POST
// {"n","v","m"} stores a copy for m seconds, {"n","d":1} deletes it.
//
// No nonce, on purpose: this endpoint and the click id endpoint below serve
// logged-out shop visitors on pages that are usually page-cached, and they
// only read or write the calling visitor's own cookie or WooCommerce session,
// never site data. A nonce printed in a cached page goes stale, and for
// logged-out visitors WooCommerce ties nonces to its session, which the click
// id endpoint starts, so a nonce would fail for the very visitors these
// endpoints are for. Cross-site requests are refused instead: only the shop's
// own pages may call them (Origin and Sec-Fetch-Site, see
// cookieroas_same_origin_request()), and the cookie is SameSite=Strict.
add_action(
	'wc_ajax_' . COOKIEROAS_KEEP_ACTION,
	function () {
		nocache_headers();
		if ( ! is_ssl() || ! cookieroas_same_origin_request( true, false ) ) {
			status_header( 403 );
			exit;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'GET' === $method ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public visitor endpoint, same-origin checked above; see the comment above.
			$name = cookieroas_keep_cookie_name( isset( $_GET['n'] ) ? sanitize_text_field( wp_unslash( $_GET['n'] ) ) : '' );
			if ( '' === $name ) {
				status_header( 400 );
				exit;
			}
			// PHP has already percent-decoded the cookie value.
			$json = isset( $_COOKIE[ $name ] ) ? wp_unslash( $_COOKIE[ $name ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked as a record below.
			if ( ! cookieroas_keep_record_valid( $json ) ) {
				status_header( 204 );
				exit;
			}
			wp_send_json( array( 'v' => rawurlencode( $json ) ) );
		}
		if ( 'POST' !== $method ) {
			status_header( 405 );
			exit;
		}
		if ( ! cookieroas_same_origin_request( true, true ) ) {
			status_header( 403 );
			exit;
		}
		$raw  = file_get_contents( 'php://input', false, null, 0, 4097 );
		$body = is_string( $raw ) && strlen( $raw ) <= 4096 ? json_decode( $raw, true ) : null;
		$name = is_array( $body ) ? cookieroas_keep_cookie_name( isset( $body['n'] ) ? $body['n'] : '' ) : '';
		if ( '' === $name ) {
			status_header( 400 );
			exit;
		}
		$options = array(
			'path'     => '/',
			'secure'   => true,
			'httponly' => true,
			'samesite' => 'Strict',
		);
		if ( isset( $body['d'] ) && 1 === $body['d'] ) {
			setrawcookie( $name, '', array_merge( $options, array( 'expires' => 1 ) ) );
			status_header( 204 );
			exit;
		}
		$value   = isset( $body['v'] ) ? $body['v'] : null;
		$max_age = isset( $body['m'] ) ? $body['m'] : null;
		if ( ! is_string( $value ) || strlen( $value ) > COOKIEROAS_KEEP_MAX_LENGTH
			|| 1 !== preg_match( "/^[A-Za-z0-9%._~!*'()-]+$/", $value )
			|| ! cookieroas_keep_record_valid( rawurldecode( $value ) )
			|| ! is_int( $max_age ) || $max_age < 1 || $max_age > COOKIEROAS_KEEP_MAX_AGE ) {
			status_header( 400 );
			exit;
		}
		setrawcookie( $name, $value, array_merge( $options, array( 'expires' => time() + $max_age ) ) );
		status_header( 204 );
		exit;
	}
);

// WooCommerce AJAX endpoint: keeps the click ids in the visitor's session.
// A public visitor endpoint without a nonce, for the reasons above the keep
// endpoint; only the shop's own pages may call it.
add_action(
	'wc_ajax_' . COOKIEROAS_CLICK_IDS_ACTION,
	function () {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			status_header( 405 );
			exit;
		}
		if ( ! cookieroas_same_origin_request( false, true ) ) {
			status_header( 403 );
			exit;
		}
		// Click ids are plain letters, digits, '_' and '-', which sanitize_text_field() leaves as they are; each one is then checked against an allowlist.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public visitor endpoint, same-origin checked above; see the comment above the keep endpoint.
		$query = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		$ids   = cookieroas_click_ids_from_query( is_string( $query ) ? $query : '' );
		if ( '' !== $ids && function_exists( 'WC' ) && WC()->session ) {
			if ( ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}
			// The latest ad click of the visit wins.
			WC()->session->set( COOKIEROAS_CLICK_IDS_SESSION, $ids );
		}
		status_header( 204 );
		exit;
	}
);

/**
 * Saves the session's click ids on the order, before WooCommerce saves it.
 *
 * @param WC_Order $order The order being placed.
 */
function cookieroas_click_ids_save_on_order( $order ) {
	if ( ! function_exists( 'WC' ) || ! WC()->session || ! $order instanceof WC_Order ) {
		return;
	}
	$ids = cookieroas_click_ids_from_query( (string) WC()->session->get( COOKIEROAS_CLICK_IDS_SESSION, '' ) );
	if ( '' !== $ids ) {
		$order->update_meta_data( COOKIEROAS_CLICK_IDS_META, $ids );
	}
}

// Classic checkout and the checkout block.
add_action( 'woocommerce_checkout_create_order', 'cookieroas_click_ids_save_on_order' );
add_action( 'woocommerce_store_api_checkout_update_order_from_request', 'cookieroas_click_ids_save_on_order' );

/**
 * "new" or "returning" for the order being placed, or '' when the order has
 * no billing email. Returning: a paid order with the same billing email in
 * the 365 days before. The order being placed is not saved yet, so it does
 * not count itself.
 *
 * @param WC_Order $order The order being placed.
 * @return string
 */
function cookieroas_customer_type( $order ) {
	$email = strtolower( trim( (string) $order->get_billing_email() ) );
	if ( '' === $email || ! is_email( $email ) ) {
		return '';
	}
	$earlier = wc_get_orders(
		array(
			'billing_email' => $email,
			'status'        => array( 'wc-processing', 'wc-completed', 'wc-refunded' ),
			'date_created'  => '>' . ( time() - COOKIEROAS_CUSTOMER_LOOKBACK ),
			'limit'         => 2,
			'return'        => 'ids',
		)
	);
	// The order itself, when it was saved already, does not count. Filtered
	// here instead of with 'exclude', which makes the query slow on big shops.
	$earlier = array_diff( array_map( 'intval', (array) $earlier ), array( (int) $order->get_id() ) );
	return empty( $earlier ) ? 'new' : 'returning';
}

/**
 * Saves the customer type on the order, before WooCommerce saves it.
 *
 * @param WC_Order $order The order being placed.
 */
function cookieroas_customer_type_save_on_order( $order ) {
	if ( ! $order instanceof WC_Order || ! function_exists( 'wc_get_orders' ) || $order->get_meta( COOKIEROAS_CUSTOMER_TYPE_META ) ) {
		return;
	}
	$type = cookieroas_customer_type( $order );
	if ( '' !== $type ) {
		$order->update_meta_data( COOKIEROAS_CUSTOMER_TYPE_META, $type );
	}
}

add_action( 'woocommerce_checkout_create_order', 'cookieroas_customer_type_save_on_order' );
add_action( 'woocommerce_store_api_checkout_update_order_from_request', 'cookieroas_customer_type_save_on_order' );
