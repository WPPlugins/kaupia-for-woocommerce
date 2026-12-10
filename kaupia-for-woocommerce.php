<?php
/**
 * Plugin Name:       Kaupia for WooCommerce
 * Plugin URI:        https://merchants.kaupia.com/docs#woocommerce
 * Description:       Sell to AI agents. Your products, prices and stock reach Kaupia as they change; orders that agents place through Kaupia appear here as WooCommerce orders; complete them with a tracking number and Kaupia pays you.
 * Version:           0.2.2
 * Author:            Kaupia
 * Author URI:        https://merchants.kaupia.com
 * License:           GPL-2.0-or-later
 * Requires PHP:      7.4
 * Requires at least: 6.0
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * Text Domain:       kaupia-for-woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Kaupia_WC {
	const OPT     = 'kaupia_wc_settings';
	const API     = 'https://api.kaupia.com/v1/merchant';
	const CARRIERS = array( 'usps' => 'USPS', 'ups' => 'UPS', 'fedex' => 'FedEx', 'dhl' => 'DHL', 'other' => 'Other' );

	private static $changed = array(); // product ids touched in this request, sent to Kaupia once at shutdown

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_metabox' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'save_metabox' ), 50, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_completed' ), 20, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_cancelled' ), 20, 1 );
		add_action( 'add_option_' . self::OPT, array( __CLASS__, 'on_settings_saved' ), 10, 2 );
		add_action( 'update_option_' . self::OPT, array( __CLASS__, 'on_settings_saved' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );
		// Products, prices and stock: every way WooCommerce changes them.
		foreach ( array( 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_product_set_stock_status' ) as $h ) {
			add_action( $h, array( __CLASS__, 'product_changed' ), 20, 1 );
		}
		foreach ( array( 'woocommerce_new_product_variation', 'woocommerce_update_product_variation', 'woocommerce_variation_set_stock_status' ) as $h ) {
			add_action( $h, array( __CLASS__, 'variation_changed' ), 20, 1 );
		}
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'stock_changed' ), 20, 1 );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'stock_changed' ), 20, 1 );
		foreach ( array( 'wp_trash_post', 'untrashed_post', 'before_delete_post' ) as $h ) {
			add_action( $h, array( __CLASS__, 'post_changed' ), 20, 1 );
		}
		add_action( 'transition_post_status', array( __CLASS__, 'status_changed' ), 20, 3 );
		add_action( 'shutdown', array( __CLASS__, 'send_changes' ) );
	}

	public static function opt( $key, $default = '' ) {
		$o = get_option( self::OPT, array() );
		return isset( $o[ $key ] ) && '' !== $o[ $key ] ? $o[ $key ] : $default;
	}

	public static function api() {
		return apply_filters( 'kaupia_api_base', self::API );
	}

	/** Kaupia is contacted only while a key is saved here. Without one, nothing leaves this site. */
	public static function connected() {
		return '' !== (string) self::opt( 'api_key' );
	}

	public static function request( $method, $path, $body = null, $blocking = true ) {
		if ( ! self::connected() ) {
			return array( 0, array( 'error' => 'not_connected' ) ); // no key saved: no request is made
		}
		$args = array(
			'method'   => $method,
			'timeout'  => $blocking ? 20 : 3,
			'blocking' => $blocking,
			'headers'  => array( 'Authorization' => 'Bearer ' . self::opt( 'api_key' ), 'Content-Type' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$r = wp_remote_request( self::api() . $path, $args );
		if ( is_wp_error( $r ) ) {
			return array( 0, array( 'error' => $r->get_error_message() ) );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		return array( intval( wp_remote_retrieve_response_code( $r ) ), is_array( $data ) ? $data : array() );
	}

	/* ------------------------------------------------------------ settings */

	public static function menu() {
		add_submenu_page( 'woocommerce', 'Kaupia', 'Kaupia', 'manage_woocommerce', 'kaupia', array( __CLASS__, 'settings_page' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=kaupia' ) ) . '">Settings</a>' );
		return $links;
	}

	public static function register_settings() {
		register_setting( 'kaupia', self::OPT, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	public static function sanitize( $in ) {
		$in     = is_array( $in ) ? $in : array();
		$old    = get_option( self::OPT, array() );
		$status = isset( $in['order_status'] ) && in_array( $in['order_status'], array( 'processing', 'on-hold' ), true ) ? $in['order_status'] : 'processing';
		$key    = isset( $in['api_key'] ) ? sanitize_text_field( $in['api_key'] ) : '';
		$same   = $key && isset( $old['api_key'] ) && $old['api_key'] === $key;
		// The settings form carries only the key and the status; the secret and the registration result come from
		// register() below (on_settings_saved writes them back through this same sanitizer).
		$secret = isset( $in['webhook_secret'] ) ? sanitize_text_field( $in['webhook_secret'] ) : ( $same && ! empty( $old['webhook_secret'] ) ? $old['webhook_secret'] : '' );
		$hstat  = isset( $in['hook_status'] ) ? sanitize_text_field( $in['hook_status'] ) : ( $same && $secret && isset( $old['hook_status'] ) && 'ok' === $old['hook_status'] ? 'ok' : '' );
		return array(
			'api_key'        => $key,
			'webhook_secret' => $secret,
			'hook_status'    => $hstat,
			'order_status'   => $status,
		);
	}

	/** A key was saved: register this site's endpoint with Kaupia and keep the signing secret it answers with. */
	public static function on_settings_saved( $a, $b = null ) {
		$o = get_option( self::OPT, array() );
		if ( empty( $o['api_key'] ) || ! empty( $o['hook_status'] ) ) {
			return;
		}
		$o['hook_status'] = self::register( empty( $o['webhook_secret'] ) );
		$o                = array_merge( $o, self::$registered );
		remove_action( 'update_option_' . self::OPT, array( __CLASS__, 'on_settings_saved' ), 10 );
		update_option( self::OPT, $o );
		add_action( 'update_option_' . self::OPT, array( __CLASS__, 'on_settings_saved' ), 10, 2 );
	}

	private static $registered = array();

	public static function register( $need_secret ) {
		self::$registered = array();
		list( $code, $data ) = self::request( 'PUT', '/webhook', array( 'url' => rest_url( 'kaupia/v1/webhook' ) ) );
		if ( 401 === $code ) {
			return 'The API key was not accepted. Create a new one in Kaupia and paste it here.';
		}
		if ( $code < 200 || $code >= 300 ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : ( isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : '' );
			return 'Kaupia could not register this site (' . $code . '). ' . sanitize_text_field( (string) $msg );
		}
		if ( ! empty( $data['secret'] ) ) {
			self::$registered['webhook_secret'] = sanitize_text_field( $data['secret'] );
		} elseif ( $need_secret ) {
			list( $code2, $data2 ) = self::request( 'POST', '/webhook/roll' ); // registered earlier: a fresh secret for this install
			if ( ! empty( $data2['secret'] ) ) {
				self::$registered['webhook_secret'] = sanitize_text_field( $data2['secret'] );
			} else {
				return 'Kaupia did not hand over a signing secret (' . $code2 . '). Save again.';
			}
		}
		return 'ok';
	}

	public static function settings_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$status = self::opt( 'hook_status' );
		$check  = '';
		if ( self::opt( 'api_key' ) ) {
			if ( 'ok' === $status && self::opt( 'webhook_secret' ) ) {
				$check = '<span style="color:#0b6e5d;font-weight:600">Connected to Kaupia.</span> Orders arrive here; every product, price and stock change is sent to Kaupia.';
			} else {
				$check = '<span style="color:#b42318;font-weight:600">' . esc_html( $status ? $status : 'Not connected yet. Save the key again.' ) . '</span>';
			}
		}
		echo '<div class="wrap"><h1>Kaupia</h1>';
		echo '<p>AI agents order from your store through Kaupia. Your products, prices and stock reach Kaupia as they change here. Each order appears as a WooCommerce order with the address to ship to; complete it with a tracking number and Kaupia pays you through Stripe.</p>';
		echo '<p><b>What this plugin sends to Kaupia.</b> Nothing until you save a key. Once a key is saved: the webhook address of this site, the ids of products you create or change (Kaupia then reads those products from your public catalog), and for Kaupia orders the tracking number when you complete one or the cancellation when you cancel one. Clear the key and save to disconnect: from then on this plugin contacts nothing. <a href="https://kaupia.com/terms/" target="_blank" rel="noopener">Terms</a> · <a href="https://kaupia.com/privacy/" target="_blank" rel="noopener">Privacy</a></p>';
		echo '<form method="post" action="options.php">';
		settings_fields( 'kaupia' );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="kaupia_api_key">Secret API key</label></th><td><input type="password" class="regular-text" id="kaupia_api_key" name="' . esc_attr( self::OPT ) . '[api_key]" value="' . esc_attr( self::opt( 'api_key' ) ) . '" placeholder="kp_live_…" autocomplete="off"> <p class="description">' . wp_kses_post( $check ) . '</p><p class="description">Create one in <a href="https://merchants.kaupia.com/integrate/woocommerce" target="_blank" rel="noopener">Kaupia → Integrate → WooCommerce</a>. That is the whole setup.</p></td></tr>';
		echo '<tr><th scope="row">New Kaupia orders start as</th><td><select name="' . esc_attr( self::OPT ) . '[order_status]">';
		foreach ( array( 'processing' => 'Processing', 'on-hold' => 'On hold' ) as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( self::opt( 'order_status', 'processing' ), $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr></table>';
		submit_button( 'Save' );
		echo '</form><h2>Ship</h2><p>Open a Kaupia order, enter the carrier and tracking number in the <b>Kaupia shipment</b> box, and set the order to Completed. Tracking from the WooCommerce Shipment Tracking extension works too. Cancelling a Kaupia order here cancels it on Kaupia and puts the stock back.</p></div>';
	}

	/* ------------------------------------------------------------ catalog -> Kaupia */

	public static function product_changed( $product_id ) {
		$product_id = intval( $product_id );
		if ( $product_id > 0 ) {
			self::$changed[ $product_id ] = true;
		}
	}

	public static function variation_changed( $variation_id ) {
		$v = wc_get_product( intval( $variation_id ) );
		if ( $v ) {
			self::product_changed( $v->get_parent_id() ? $v->get_parent_id() : $v->get_id() );
		}
	}

	public static function stock_changed( $product ) {
		if ( $product instanceof WC_Product ) {
			self::product_changed( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() );
		}
	}

	public static function post_changed( $post_id ) {
		$type = get_post_type( $post_id );
		if ( 'product' === $type ) {
			self::product_changed( $post_id );
		} elseif ( 'product_variation' === $type ) {
			self::variation_changed( $post_id );
		}
	}

	public static function status_changed( $new_status, $old_status, $post ) {
		if ( $post && 'product' === $post->post_type && $new_status !== $old_status ) {
			self::product_changed( $post->ID );
		}
	}

	public static function send_changes() {
		if ( ! self::$changed || ! self::connected() ) {
			self::$changed = array();
			return;
		}
		$ids           = array_map( 'intval', array_keys( self::$changed ) );
		self::$changed = array();
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			self::request( 'POST', '/catalog/changed', array( 'product_ids' => $chunk ), false ); // fire and forget: Kaupia reads the products back itself
		}
	}

	/* ------------------------------------------------------------ webhook */

	public static function routes() {
		register_rest_route( 'kaupia/v1', '/webhook', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'webhook' ),
			'permission_callback' => array( __CLASS__, 'webhook_permission' ),
		) );
	}

	/** Only Kaupia may post here: the request must be signed with this site's signing secret. */
	public static function webhook_permission( WP_REST_Request $req ) {
		if ( self::verify( $req->get_body(), $req->get_header( 'kaupia_signature' ), self::opt( 'webhook_secret' ) ) ) {
			return true;
		}
		return new WP_Error( 'kaupia_bad_signature', 'The request is not signed by Kaupia.', array( 'status' => 401 ) );
	}

	public static function verify( $body, $header, $secret ) {
		if ( ! $secret || ! $header ) {
			return false;
		}
		$parts = array();
		foreach ( explode( ',', $header ) as $p ) {
			$kv = explode( '=', trim( $p ), 2 );
			if ( 2 === count( $kv ) ) {
				$parts[ $kv[0] ] = $kv[1];
			}
		}
		$t  = isset( $parts['t'] ) ? intval( $parts['t'] ) : 0;
		$v1 = isset( $parts['v1'] ) ? $parts['v1'] : '';
		if ( ! $t || ! $v1 || abs( time() - $t ) > 300 ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $t . '.' . $body, $secret ), $v1 );
	}

	public static function webhook( WP_REST_Request $req ) {
		$evt = json_decode( $req->get_body(), true ); // the signature was checked in webhook_permission()
		if ( ! is_array( $evt ) || empty( $evt['type'] ) ) {
			return new WP_REST_Response( array( 'error' => 'bad event' ), 400 );
		}
		$o = isset( $evt['data']['object'] ) && is_array( $evt['data']['object'] ) ? $evt['data']['object'] : array();
		if ( 'order.created' === $evt['type'] && ! empty( $o['id'] ) ) {
			$id = self::create_order( $o, ! empty( $evt['livemode'] ) );
			return new WP_REST_Response( array( 'ok' => true, 'woocommerce_order' => $id ), 200 );
		}
		if ( 'order.cancelled' === $evt['type'] && ! empty( $o['id'] ) ) {
			$id = self::cancel_order( sanitize_text_field( $o['id'] ) );
			return new WP_REST_Response( array( 'ok' => true, 'woocommerce_order' => $id ), 200 );
		}
		return new WP_REST_Response( array( 'ok' => true, 'ignored' => $evt['type'] ), 200 );
	}

	/** Cancelled on Kaupia: cancel the WooCommerce order too, which puts the stock back. */
	public static function cancel_order( $kaupia_id ) {
		$id = self::existing( $kaupia_id );
		if ( ! $id ) {
			return 0;
		}
		$order = wc_get_order( $id );
		if ( $order && ! $order->has_status( array( 'cancelled', 'completed', 'refunded' ) ) ) {
			$order->update_meta_data( '_kaupia_cancelled', 'yes' ); // so on_cancelled below doesn't tell Kaupia again
			$order->save();
			$order->update_status( 'cancelled', 'Kaupia: this order was cancelled on Kaupia. Nothing is paid out for it.' );
		}
		return $id;
	}

	/** Cancelled here by the merchant: tell Kaupia, which releases the customer's payment hold. */
	public static function on_cancelled( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$kid = $order->get_meta( '_kaupia_order_id' );
		if ( ! $kid || 'yes' === $order->get_meta( '_kaupia_cancelled' ) ) {
			return;
		}
		if ( ! self::connected() ) {
			$order->add_order_note( 'Kaupia: this site is not connected to Kaupia (no API key saved), so Kaupia was not told about this cancellation. Cancel the order in Orders on merchants.kaupia.com.' );
			return;
		}
		$order->update_meta_data( '_kaupia_cancelled', 'yes' );
		list( $code, $data ) = self::request( 'POST', '/orders/' . rawurlencode( $kid ) . '/cancel', array( 'reason' => 'Cancelled in WooCommerce by the merchant.' ) );
		if ( $code >= 200 && $code < 300 ) {
			$order->add_order_note( 'Kaupia: cancelled on Kaupia too; the customer is not charged.' );
		} else {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : '';
			$order->add_order_note( 'Kaupia: could not cancel on Kaupia (' . intval( $code ) . '): ' . substr( sanitize_text_field( (string) $msg ), 0, 240 ) . ' Use Orders on merchants.kaupia.com.' );
		}
		$order->save();
	}

	public static function existing( $kaupia_id ) {
		$ids = wc_get_orders( array( 'limit' => 1, 'return' => 'ids', 'meta_key' => '_kaupia_order_id', 'meta_value' => $kaupia_id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		return $ids ? intval( $ids[0] ) : 0;
	}

	public static function find_product( $it ) {
		foreach ( array( 'variant_external_id', 'external_id' ) as $k ) {
			if ( ! empty( $it[ $k ] ) && is_numeric( $it[ $k ] ) ) {
				$p = wc_get_product( intval( $it[ $k ] ) );
				if ( $p ) {
					return $p;
				}
			}
		}
		if ( ! empty( $it['sku'] ) ) {
			$pid = wc_get_product_id_by_sku( $it['sku'] );
			if ( $pid ) {
				return wc_get_product( $pid );
			}
		}
		return null;
	}

	public static function create_order( $o, $live ) {
		$kid = sanitize_text_field( $o['id'] );
		$old = self::existing( $kid );
		if ( $old ) {
			return $old; // events are delivered at least once; one WooCommerce order per Kaupia order
		}
		$order = wc_create_order( array( 'status' => 'pending', 'created_via' => 'kaupia' ) );
		foreach ( ( isset( $o['items'] ) ? $o['items'] : array() ) as $it ) {
			$qty   = max( 1, intval( isset( $it['quantity'] ) ? $it['quantity'] : 1 ) );
			$price = floatval( isset( $it['unit_price'] ) ? $it['unit_price'] : 0 );
			$prod  = self::find_product( $it );
			if ( $prod ) {
				$order->add_product( $prod, $qty, array( 'subtotal' => $price * $qty, 'total' => $price * $qty ) );
			} else {
				$item = new WC_Order_Item_Product();
				$item->set_name( sanitize_text_field( ( isset( $it['title'] ) ? $it['title'] : 'Kaupia item' ) . ( ! empty( $it['variant'] ) ? ' – ' . $it['variant'] : '' ) ) );
				$item->set_quantity( $qty );
				$item->set_subtotal( $price * $qty );
				$item->set_total( $price * $qty );
				$order->add_item( $item );
			}
		}
		$s    = isset( $o['shipping'] ) ? $o['shipping'] : array();
		$a    = isset( $s['address'] ) ? $s['address'] : array();
		$name = explode( ' ', trim( isset( $s['name'] ) ? $s['name'] : '' ), 2 );
		$addr = array(
			'first_name' => sanitize_text_field( isset( $name[0] ) ? $name[0] : '' ),
			'last_name'  => sanitize_text_field( isset( $name[1] ) ? $name[1] : '' ),
			'address_1'  => sanitize_text_field( isset( $a['line1'] ) ? $a['line1'] : '' ),
			'address_2'  => sanitize_text_field( isset( $a['line2'] ) ? $a['line2'] : '' ),
			'city'       => sanitize_text_field( isset( $a['city'] ) ? $a['city'] : '' ),
			'state'      => sanitize_text_field( isset( $a['state'] ) ? $a['state'] : '' ),
			'postcode'   => sanitize_text_field( isset( $a['postal_code'] ) ? $a['postal_code'] : '' ),
			'country'    => sanitize_text_field( isset( $a['country'] ) ? $a['country'] : 'US' ),
			'phone'      => sanitize_text_field( isset( $s['phone'] ) ? $s['phone'] : '' ),
		);
		$order->set_address( $addr, 'shipping' );
		$order->set_address( $addr, 'billing' );
		if ( ! empty( $s['price'] ) ) {
			$ship = new WC_Order_Item_Shipping();
			$ship->set_method_title( sanitize_text_field( isset( $s['method'] ) ? $s['method'] : 'Shipping' ) );
			$ship->set_total( floatval( $s['price'] ) );
			$order->add_item( $ship );
		}
		$order->set_payment_method( 'kaupia' );
		$order->set_payment_method_title( 'Kaupia (paid to you when you ship)' );
		$order->update_meta_data( '_kaupia_order_id', $kid );
		$order->update_meta_data( '_kaupia_livemode', $live ? 'yes' : 'no' );
		if ( ! empty( $o['ship_by'] ) ) {
			$order->update_meta_data( '_kaupia_ship_by', sanitize_text_field( $o['ship_by'] ) );
		}
		$order->calculate_totals( false );
		$order->set_status( self::opt( 'order_status', 'processing' ), sprintf(
			'Kaupia order %s, placed by an AI agent%s. Ship by %s, then complete this order with a tracking number to get paid.',
			$kid, $live ? '' : ' (TEST: nothing is charged)', ! empty( $o['ship_by'] ) ? sanitize_text_field( $o['ship_by'] ) : 'soon'
		) );
		$order->save();
		return $order->get_id();
	}

	/* ------------------------------------------------------------ shipping */

	public static function add_metabox() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'kaupia_shipment', 'Kaupia shipment', array( __CLASS__, 'render_metabox' ), $screen, 'side', 'high' );
	}

	public static function render_metabox( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order || ! $order->get_meta( '_kaupia_order_id' ) ) {
			echo '<p>Not a Kaupia order.</p>';
			return;
		}
		wp_nonce_field( 'kaupia_shipment', 'kaupia_nonce' );
		echo '<p>Kaupia order <code>' . esc_html( $order->get_meta( '_kaupia_order_id' ) ) . '</code>';
		if ( $order->get_meta( '_kaupia_ship_by' ) ) {
			echo '<br>Ship by <b>' . esc_html( $order->get_meta( '_kaupia_ship_by' ) ) . '</b>';
		}
		echo '</p>';
		if ( 'yes' === $order->get_meta( '_kaupia_shipped' ) ) {
			echo '<p style="color:#0b6e5d"><b>Sent to Kaupia.</b> ' . esc_html( strtoupper( $order->get_meta( '_kaupia_carrier' ) ) . ' ' . $order->get_meta( '_kaupia_tracking' ) ) . '</p>';
			return;
		}
		echo '<p><label>Carrier<br><select name="kaupia_carrier" style="width:100%">';
		foreach ( self::CARRIERS as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $order->get_meta( '_kaupia_carrier' ), $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label></p><p><label>Tracking number<br><input type="text" name="kaupia_tracking" style="width:100%" value="' . esc_attr( $order->get_meta( '_kaupia_tracking' ) ) . '"></label></p>';
		echo '<p class="description">Save, then set the order to Completed: Kaupia is told and you are paid.</p>';
	}

	public static function save_metabox( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_meta( '_kaupia_order_id' ) || ! isset( $_POST['kaupia_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kaupia_nonce'] ) ), 'kaupia_shipment' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		if ( isset( $_POST['kaupia_tracking'] ) ) {
			$order->update_meta_data( '_kaupia_tracking', sanitize_text_field( wp_unslash( $_POST['kaupia_tracking'] ) ) );
			$carrier = isset( $_POST['kaupia_carrier'] ) ? sanitize_key( wp_unslash( $_POST['kaupia_carrier'] ) ) : 'other';
			$order->update_meta_data( '_kaupia_carrier', isset( self::CARRIERS[ $carrier ] ) ? $carrier : 'other' );
			$order->save();
		}
		if ( $order->has_status( 'completed' ) ) {
			self::send_shipment( $order ); // the status may have been set in the same save, before this box was stored
		}
	}

	public static function tracking_of( $order ) {
		$number  = $order->get_meta( '_kaupia_tracking' );
		$carrier = $order->get_meta( '_kaupia_carrier' ) ? $order->get_meta( '_kaupia_carrier' ) : 'other';
		if ( ! $number ) {
			$items = $order->get_meta( '_wc_shipment_tracking_items' ); // WooCommerce Shipment Tracking / Advanced Shipment Tracking
			if ( is_array( $items ) && $items ) {
				$last     = end( $items );
				$number   = isset( $last['tracking_number'] ) ? $last['tracking_number'] : '';
				$provider = strtolower( ( isset( $last['tracking_provider'] ) ? $last['tracking_provider'] : '' ) . ' ' . ( isset( $last['custom_tracking_provider'] ) ? $last['custom_tracking_provider'] : '' ) );
				foreach ( array_keys( self::CARRIERS ) as $k ) {
					if ( 'other' !== $k && false !== strpos( $provider, $k ) ) {
						$carrier = $k;
					}
				}
			}
		}
		return array( $number, $carrier );
	}

	public static function on_completed( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			self::send_shipment( $order );
		}
	}

	public static function send_shipment( $order ) {
		$kid = $order->get_meta( '_kaupia_order_id' );
		if ( ! $kid || 'yes' === $order->get_meta( '_kaupia_shipped' ) ) {
			return;
		}
		if ( ! self::connected() ) {
			$order->add_order_note( 'Kaupia: this site is not connected to Kaupia (no API key saved), so the shipment was not sent. Save your key in WooCommerce → Kaupia, then save this order again.' );
			return;
		}
		list( $number, $carrier ) = self::tracking_of( $order );
		if ( ! $number ) {
			$order->add_order_note( 'Kaupia: add the tracking number in the Kaupia shipment box and save to get paid.' );
			return;
		}
		list( $code, $data ) = self::request( 'POST', '/orders/' . rawurlencode( $kid ) . '/ship', array( 'carrier' => $carrier, 'tracking_number' => $number ) );
		if ( $code >= 200 && $code < 300 ) {
			$order->update_meta_data( '_kaupia_shipped', 'yes' );
			$order->add_order_note( sprintf( 'Kaupia: shipment %s %s sent. The payment for this order moves to your Stripe balance.', strtoupper( $carrier ), $number ) );
		} else {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : ( isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : '' );
			$order->add_order_note( 'Kaupia: could not send the shipment (' . intval( $code ) . '): ' . substr( sanitize_text_field( (string) $msg ), 0, 240 ) );
		}
		$order->save();
	}
}

add_action( 'plugins_loaded', function () {
	if ( class_exists( 'WooCommerce' ) ) {
		Kaupia_WC::init();
	}
} );

add_action( 'before_woocommerce_init', function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );
