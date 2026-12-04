<?php

/**
 * The remote area surcharge: Venipak charges the merchant more for a parcel to a pickup point on the Curonian Spit or
 * the Estonian islands, while WooCommerce prices the pickup method by the buyer's address, not by the point. How the
 * buyer pays it, from the setting to the order:
 *
 * 1. The merchant sets the amount in a Venipak pickup method's settings (admin pickup class: remote_area_fee), one
 *    amount per shipping zone. Empty or 0 means no surcharge.
 * 2. The buyer's chosen point is kept in the WooCommerce session with its country and area, worked out once when it
 *    is stored: classic checkout sends it with every order review refresh, block checkout with an extension cart
 *    update when the buyer picks it. It is forgotten when the cart is emptied.
 * 3. While the chosen rate is that pickup method and the point is in an area of the shipping country, the cart carries
 *    its own fee line. Free shipping does not remove it.
 * 4. Both checkouts submit the point again with the order, and that point is the one charged. When it costs more than
 *    the point the buyer last saw priced, the order is refused with the new total shown, so nobody pays a surcharge
 *    they have not seen. A point of another country than the shipping address is refused (the pickup checkout class
 *    checks the classic form): it would be delivered without the surcharge of its own country.
 *
 * Accepted gaps: a point the feed does not know (or a feed that cannot be read) gets no surcharge; only the first
 * package is priced, like the 4 hands service; orders made or changed in the admin get no surcharge.
 *
 * @package    Woocommerce_Shopup_Venipak_Shipping
 * @subpackage Woocommerce_Shopup_Venipak_Shipping/public
 */
class Woocommerce_Shopup_Venipak_Shipping_Public_Remote_Area {

	const PICKUP_METHOD_ID = 'shopup_venipak_shipping_pickup_method';
	// array( 'id' => '<digits>', 'country' => 'LT', 'area' => 'lt-curonian-spit' or '' ).
	const SESSION_KEY = 'venipak_chosen_pickup_point';
	const FEE_ID = 'venipak-remote-area';
	// Not 'venipak-shipping': the 4 hands update callback there resets the service when its key is missing.
	const STORE_API_NAMESPACE = 'venipak-shipping-pickup';

	/**
	 * Areas where Venipak charges more to deliver (the same table as the Venipak Shopify app).
	 * A pickup point is in an area when its country is the area's and its own postcode (not the buyer's address)
	 * starts with one of `zip_starts`. The areas do not overlap, so at most one applies. Latvia has none: Venipak
	 * prices lockers there the same everywhere.
	 * Curonian Spit: only Neringa's own postcodes, Juodkrantė 93101, Pervalka and Preila 93104, Nida and Preila 9312x.
	 * Not the whole 9310 range: 93100 is Smiltynė, part of Klaipėda, and so are Klaipėda's 93155, 93185 and 93219,
	 * which also start with 931. A new Neringa postcode has to be added here.
	 */
	const AREAS = array(
		array( 'id' => 'ee-islands', 'country' => 'EE', 'zip_starts' => array( '92', '93', '94' ) ),
		array( 'id' => 'lt-curonian-spit', 'country' => 'LT', 'zip_starts' => array( '93101', '93104', '9312' ) ),
	);

	/** The name of an area of AREAS on the fee line, translated; '' for an id the table does not have. */
	private static function area_name( $area_id ) {
		$names = array(
			'ee-islands' => __( 'Estonian islands', 'woocommerce-shopup-venipak-shipping' ),
			'lt-curonian-spit' => __( 'Curonian Spit', 'woocommerce-shopup-venipak-shipping' ),
		);
		return $names[ $area_id ] ?? '';
	}

	/** The id of the area the point is in, or ''. The feed's zip is text or a number, and may be missing. */
	public static function area_of_point( $point ) {
		$country = (string) ( $point['country'] ?? '' );
		$zip = (string) ( $point['zip'] ?? '' );
		foreach ( self::AREAS as $area ) {
			if ( $area['country'] !== $country ) {
				continue;
			}
			foreach ( $area['zip_starts'] as $zip_start ) {
				if ( 0 === strpos( $zip, $zip_start ) ) {
					return $area['id'];
				}
			}
		}
		return '';
	}

	/**
	 * What the buyer pays for a stored point under the current choice: array( 'amount' => float, 'area' => id ) when
	 * the chosen rate of the first package is a Venipak pickup rate whose method has a surcharge, and the point is in
	 * an area of the shipping country; otherwise null. The fee line and both submit checks go by this.
	 */
	private static function surcharge_for( $stored_point ) {
		if ( ! is_array( $stored_point ) || '' === $stored_point['area'] || WC()->customer->get_shipping_country() !== $stored_point['country'] ) {
			return null;
		}
		$amount = self::chosen_pickup_surcharge_setting();
		if ( $amount <= 0 ) {
			return null;
		}
		return array( 'amount' => $amount, 'area' => $stored_point['area'] );
	}

	/** The instance id of the Venipak pickup rate chosen for the first package, or 0 when another rate (or none) is chosen. */
	public static function chosen_pickup_instance_id() {
		// A rate id reads "<method id>:<instance id>", e.g. "shopup_venipak_shipping_pickup_method:4".
		$chosen_rate = (string) ( WC()->session->get( 'chosen_shipping_methods' )[0] ?? '' );
		list( $method_id, $instance_id ) = array_pad( explode( ':', $chosen_rate ), 2, 0 );
		return self::PICKUP_METHOD_ID === $method_id ? (int) $instance_id : 0;
	}

	/**
	 * The surcharge set in the chosen pickup method, 0 when it is empty or another rate is chosen. The classic checkout's
	 * picker refreshes the totals on a pick only when this is above 0 (the template marks the select).
	 */
	public static function chosen_pickup_surcharge_setting() {
		$instance_id = self::chosen_pickup_instance_id();
		if ( ! $instance_id ) {
			return 0.0;
		}
		// The method's settings are read as stored (like WooCommerce does for one instance), not through a method object.
		$settings = get_option( 'woocommerce_' . self::PICKUP_METHOD_ID . '_' . $instance_id . '_settings', array() );
		return (float) wc_format_decimal( $settings['remote_area_fee'] ?? '' );
	}

	/** The id of the point the buyer chose last, or ''. The block checkout's order save falls back to it. */
	public static function chosen_point_id() {
		$stored_point = WC()->session ? WC()->session->get( self::SESSION_KEY ) : null;
		return is_array( $stored_point ) ? $stored_point['id'] : '';
	}

	/**
	 * Stores a point id sent by a checkout, with its country and area looked up in the feed once, here: the fee line
	 * is worked out on every cart calculation (also the cart page and mini-cart) and must not read the feed.
	 * The feed (over a megabyte) is read only when it can matter: the point is new, and the chosen pickup method has a
	 * surcharge. Without one the id is stored with no country and no area, and looked up once a surcharge applies.
	 * Returns what was stored, or null when the value is not a point id and the session is left as it was.
	 */
	private static function remember_point( $submitted ) {
		$point_id = Woocommerce_Shopup_Venipak_Shipping_Public_Pickup_Checkout::submitted_pickup_point_id( $submitted );
		if ( '' === $point_id ) {
			return null;
		}
		$has_surcharge = self::chosen_pickup_surcharge_setting() > 0;
		$previous_point = WC()->session->get( self::SESSION_KEY );
		// The same point again (each classic refresh sends it) is known, unless it was stored without a lookup.
		$is_known = is_array( $previous_point ) && $previous_point['id'] === $point_id;
		if ( $is_known && ( ! $has_surcharge || '' !== $previous_point['country'] ) ) {
			return $previous_point;
		}
		$stored_point = array( 'id' => $point_id, 'country' => '', 'area' => '' );
		// A point missing from the feed (or no feed at all) is stored without an area: no surcharge.
		$point = $has_surcharge ? venipak_find_pickup_by_id( $point_id ) : false;
		if ( $point ) {
			$stored_point['country'] = (string) $point['country'];
			$stored_point['area'] = self::area_of_point( $point );
		}
		WC()->session->set( self::SESSION_KEY, $stored_point );
		return $stored_point;
	}

	/**
	 * Stores the point a checkout submitted with the order; true when it costs more than the point stored before,
	 * which is the one the buyer last saw priced (the totals are refreshed whenever the point changes).
	 */
	private static function remember_submitted_point_and_check_price( $submitted ) {
		$previous_surcharge = self::surcharge_for( WC()->session->get( self::SESSION_KEY ) );
		$new_surcharge = self::surcharge_for( self::remember_point( $submitted ) );
		// Both are priced under the same chosen method, so they differ only in whether a surcharge applies at all.
		return $new_surcharge && ! $previous_surcharge;
	}

	private static function price_changed_message() {
		return __( 'The delivery price changed for the selected pickup point. Please check the order total and place the order again.', 'woocommerce-shopup-venipak-shipping' );
	}

	/**
	 * On woocommerce_checkout_update_order_review: the classic checkout's script adds the selected point to every
	 * refresh (WooCommerce has checked the nonce by now). No point sent, e.g. while the list loads: the session stays.
	 * WooCommerce takes the refresh's shipping method only after this hook, so a point sent with a switch to a method
	 * with a surcharge is stored without a lookup; the submit looks it up and refuses once with the surcharge shown.
	 */
	public function remember_point_from_order_review() {
		if ( ! empty( $_POST['venipak_pickup_point'] ) ) {
			self::remember_point( wp_unslash( $_POST['venipak_pickup_point'] ) );
		}
	}

	/**
	 * On woocommerce_checkout_process: the classic checkout's submit, after the nonce check and before WooCommerce
	 * recalculates the totals, so the order is priced for the submitted point. A pricier point than the one shown adds
	 * an error, which stops the order, and asks the checkout to refresh its totals.
	 * The price is compared under the rate and country of the last refresh, not the submitted ones (the form is blocked
	 * while a refresh runs). An empty point is left to the "Select pickup point" check.
	 */
	public function remember_point_from_checkout_form() {
		if ( ! isset( $_POST['venipak_pickup_point'] ) ) {
			return;
		}
		if ( self::remember_submitted_point_and_check_price( wp_unslash( $_POST['venipak_pickup_point'] ) ) ) {
			WC()->session->set( 'refresh_totals', true );
			wc_add_notice( self::price_changed_message(), 'error' );
		}
	}

	/**
	 * On woocommerce_store_api_checkout_update_customer_from_request: the block checkout's submit. It runs after the
	 * submitted address is set on the customer and before the totals are calculated and the order is created.
	 * No point in the request: the session's point stays and is saved to the order (pickup checkout class).
	 * A point of another country than the address is refused with 400, like the classic checkout does: the picker
	 * kept a point the buyer chose before changing the country, and the surcharge is charged only in its own country.
	 * A pricier point than the one shown is refused with 409; that answer carries the cart, recalculated here first
	 * because the Store API does not recalculate a cart it already calculated in this request.
	 */
	public function remember_point_from_block_checkout( $customer, $request ) {
		// Paying for an existing order is not a delivery choice.
		if ( preg_match( '#/checkout/\d+$#', $request->get_route() ) || ! self::chosen_pickup_instance_id() ) {
			return;
		}
		$fields = json_decode( $request->get_body(), true );
		$submitted = $fields['shipping_address']['venipak_pickup_point'] ?? null;
		$has_submitted_point = null !== $submitted && '' !== $submitted;
		$point_id = $has_submitted_point ? $submitted : self::chosen_point_id();
		if ( Woocommerce_Shopup_Venipak_Shipping_Public_Pickup_Checkout::is_point_outside_country( $point_id, $customer->get_shipping_country() ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'venipak_shipping_pickup_point_country', __( 'Select pickup point', 'woocommerce-shopup-venipak-shipping' ), 400 );
		}
		if ( $has_submitted_point && self::remember_submitted_point_and_check_price( $submitted ) ) {
			WC()->cart->calculate_totals();
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'venipak_shipping_pickup_surcharge_changed', self::price_changed_message(), 409 );
		}
	}

	/** Store API update callback (registered in register_store_api): the block checkout's picker reports the point, '' when cleared. */
	public function store_api_update_point( $data ) {
		$submitted = $data['pickup_point'] ?? '';
		if ( '' === $submitted ) {
			WC()->session->set( self::SESSION_KEY, null );
			return;
		}
		self::remember_point( $submitted );
	}

	/**
	 * Store API cart data (registered in register_store_api): the point the session charges for, with every cart
	 * response. The block checkout restores its picker from it when its address has lost the point.
	 */
	public function store_api_cart_data() {
		return array( 'point_id' => self::chosen_point_id() );
	}

	/** Store API cart data schema (registered in register_store_api). */
	public function store_api_cart_schema() {
		return array(
			'point_id' => array( 'type' => 'string', 'readonly' => true ),
		);
	}

	/**
	 * On woocommerce_blocks_loaded: gives the block checkout its cart data and update callback.
	 * Older WooCommerce has no Store API registration functions; the block checkout then charges by the submitted point only.
	 */
	public function register_store_api() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data( array(
			'endpoint' => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
			'namespace' => self::STORE_API_NAMESPACE,
			'data_callback' => array( $this, 'store_api_cart_data' ),
			'schema_callback' => array( $this, 'store_api_cart_schema' ),
		) );
		woocommerce_store_api_register_update_callback( array(
			'namespace' => self::STORE_API_NAMESPACE,
			'callback' => array( $this, 'store_api_update_point' ),
		) );
	}

	/** On woocommerce_cart_calculate_fees: the surcharge's own fee line, entered without tax like the delivery fee. */
	public function add_fee_to_cart( $cart ) {
		$surcharge = self::surcharge_for( WC()->session->get( self::SESSION_KEY ) );
		if ( ! $surcharge ) {
			return;
		}
		$cart->fees_api()->add_fee( array(
			'id' => self::FEE_ID,
			/* translators: %s: the area's name, "Curonian Spit" or "Estonian islands" */
			'name' => sprintf( __( 'Remote area surcharge: %s', 'woocommerce-shopup-venipak-shipping' ), self::area_name( $surcharge['area'] ) ),
			'amount' => $surcharge['amount'],
			'taxable' => wc_tax_enabled(),
			'tax_class' => venipak_fee_tax_class(),
		) );
	}

	/** On woocommerce_cart_emptied (an order was placed): the next cart starts without a point. */
	public function forget_point() {
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_KEY, null );
		}
	}

	/** On woocommerce_cart_item_removed: a cart emptied item by item forgets the point, too. */
	public function forget_point_when_cart_is_empty( $cart_item_key, $cart ) {
		if ( $cart->is_empty() ) {
			$this->forget_point();
		}
	}
}
