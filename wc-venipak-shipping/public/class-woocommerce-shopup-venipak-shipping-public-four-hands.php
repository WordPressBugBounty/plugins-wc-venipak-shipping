<?php

/**
 * The "4 hands (carrying) service": how an order gets it, from the settings to the dispatch.
 *
 * 1. The merchant turns it on and sets its price in a Venipak courier method's settings
 *    (admin courier class: four_hands_enabled, four_hands_fee), one setting pair per shipping zone.
 * 2. At checkout, under the chosen Venipak courier rate of a delivery to Lithuania, Latvia or Estonia, the buyer
 *    sees a checkbox: classic checkout renders it here, block checkout reads the Store API data below.
 * 3. The buyer's choice is kept in the WooCommerce session, so it survives switching rates and reloads, and is
 *    forgotten when the cart is emptied (after an order, or by removing the last item).
 * 4. While the choice is on and the service is still offered, the cart carries its own fee line.
 * 5. When the order is created, that fee line is stamped with item meta. The stamped fee line, not the session,
 *    is the order's record that the service was ordered: deleting the line, or refunding it in full, removes the service.
 * 6. The dispatch sends <four_hands>1</four_hands> for an order with a stamped fee line.
 *
 * @package    Woocommerce_Shopup_Venipak_Shipping
 * @subpackage Woocommerce_Shopup_Venipak_Shipping/public
 */
class Woocommerce_Shopup_Venipak_Shipping_Public_Four_Hands {

	const COURIER_METHOD_ID = 'shopup_venipak_shipping_courier_method';
	const COUNTRIES = array( 'LT', 'LV', 'EE' ); // The only countries where Venipak provides the service.
	const SESSION_KEY = 'venipak_four_hands';
	const FEE_ID = 'venipak-four-hands';
	const ORDER_ITEM_META_KEY = '_venipak_four_hands';
	const STORE_API_NAMESPACE = 'venipak-shipping';

	/**
	 * What the buyer is offered right now: array( 'fee' => float ) when the chosen rate of the first package is a
	 * Venipak courier rate whose method has the service on and the delivery country is LT, LV or EE; otherwise null.
	 * The fee line, the classic checkbox and the block checkout data all go by this.
	 */
	public static function offer() {
		if ( ! WC()->session || ! WC()->customer ) {
			return null;
		}
		// A rate id reads "<method id>:<instance id>", e.g. "shopup_venipak_shipping_courier_method:3".
		$chosen_rate = (string) ( WC()->session->get( 'chosen_shipping_methods' )[0] ?? '' );
		list( $method_id, $instance_id ) = array_pad( explode( ':', $chosen_rate ), 2, 0 );
		if ( self::COURIER_METHOD_ID !== $method_id || ! in_array( WC()->customer->get_shipping_country(), self::COUNTRIES, true ) ) {
			return null;
		}
		// The method's settings are read as stored (like WooCommerce does for one instance), not through a method object.
		$settings = get_option( 'woocommerce_' . self::COURIER_METHOD_ID . '_' . (int) $instance_id . '_settings', array() );
		if ( 'yes' !== ( $settings['four_hands_enabled'] ?? 'no' ) ) {
			return null;
		}
		return array( 'fee' => (float) ( $settings['four_hands_fee'] ?? 0 ) );
	}

	/**
	 * True when the order has the fee line stamped when the buyer ordered the service, unless the line was refunded
	 * in full. A line of 0.00 (the service is free) counts, and so does a partly refunded one.
	 */
	public static function order_has_four_hands( $order ) {
		foreach ( $order->get_fees() as $fee ) {
			if ( 'yes' !== $fee->get_meta( self::ORDER_ITEM_META_KEY ) ) {
				continue;
			}
			$refunded_in_full = $fee->get_total() > 0 && $order->get_total_refunded_for_item( $fee->get_id(), 'fee' ) >= $fee->get_total();
			if ( ! $refunded_in_full ) {
				return true;
			}
		}
		return false;
	}

	private static function service_name() {
		return __( '4 hands (carrying) service', 'woocommerce-shopup-venipak-shipping' );
	}

	private static function description() {
		return __( 'Heavy parcels are delivered to your door with extra help.', 'woocommerce-shopup-venipak-shipping' );
	}

	/** The delivery fee's tax class, but a fee has no cart items to inherit one from ('inherit'), so it takes the standard class. */
	private static function fee_tax_class() {
		$tax_class = get_option( 'woocommerce_shipping_tax_class' );
		return 'inherit' === $tax_class ? '' : (string) $tax_class;
	}

	/**
	 * The fee as the cart totals show it: with tax added when the cart displays prices including tax.
	 * Same arithmetic as WC_Cart_Totals::get_fees_from_cart(): in cents, each rate's tax rounded, or the price is a cent off.
	 */
	private static function fee_as_the_cart_shows_it( $fee ) {
		if ( ! wc_tax_enabled() || ! WC()->cart->display_prices_including_tax() ) {
			return $fee;
		}
		$fee_in_cents = wc_add_number_precision( $fee );
		$taxes = WC_Tax::calc_tax( $fee_in_cents, WC_Tax::get_rates( self::fee_tax_class(), WC()->customer ), false );
		if ( 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
			$taxes = array_map( function ( $tax ) {
				return wc_round_tax_total( $tax, 0 );
			}, $taxes );
		}
		return wc_remove_number_precision( $fee_in_cents + array_sum( $taxes ) );
	}

	/** "Service name (+€20.00)" as plain text; just the name when the fee is 0. */
	private static function label( $offer ) {
		if ( ! $offer['fee'] ) {
			return self::service_name();
		}
		$price_text = html_entity_decode( wp_strip_all_tags( wc_price( self::fee_as_the_cart_shows_it( $offer['fee'] ) ) ), ENT_QUOTES, 'UTF-8' );
		return sprintf( '%1$s (+%2$s)', self::service_name(), $price_text );
	}

	/**
	 * On woocommerce_after_shipping_rate: the checkbox of the classic checkout, under the chosen Venipak courier rate.
	 * It is offered on the checkout page only. The cart page may still show the fee line of an earlier tick without a
	 * control to change it (accepted: the buyer changes it at checkout).
	 */
	public function render_checkbox( $rate, $index ) {
		if ( ! is_checkout() || 0 !== (int) $index || ( WC()->session->get( 'chosen_shipping_methods' )[0] ?? '' ) !== $rate->id ) {
			return;
		}
		$offer = self::offer();
		if ( ! $offer ) {
			return;
		}
		// "update_totals_on_change" is WooCommerce's own class for a checkout field whose change refreshes the totals.
		?>
		<div class="venipak-four-hands update_totals_on_change">
			<input type="hidden" name="venipak_four_hands_offered" value="1">
			<label>
				<input type="checkbox" name="venipak_four_hands" value="1" <?php checked( WC()->session->get( self::SESSION_KEY ) ); ?>>
				<span><?php echo esc_html( self::label( $offer ) ); ?></span>
			</label>
			<small class="venipak-four-hands-description"><?php echo esc_html( self::description() ); ?></small>
		</div>
		<?php
	}

	/**
	 * On woocommerce_checkout_update_order_review: the classic checkout reports the form on every refresh. The hidden
	 * "offered" field says the checkbox was on the page; without it (another rate is chosen) the earlier choice stays.
	 */
	public function remember_choice_from_order_review( $posted_data ) {
		parse_str( $posted_data, $fields );
		$this->remember_choice_from_form( $fields );
	}

	/**
	 * On woocommerce_checkout_process: the classic checkout's submit. WooCommerce has checked the checkout nonce by now,
	 * and runs this before it recalculates the totals, so the final total uses the submitted checkbox.
	 */
	public function remember_choice_from_checkout_form() {
		$this->remember_choice_from_form( $_POST );
	}

	private function remember_choice_from_form( $fields ) {
		if ( ! empty( $fields['venipak_four_hands_offered'] ) ) {
			WC()->session->set( self::SESSION_KEY, ! empty( $fields['venipak_four_hands'] ) );
		}
	}

	/** Store API cart data (registered in register_store_api): what the block checkout's checkbox shows, with every cart response. */
	public function store_api_cart_data() {
		$offer = self::offer();
		return array(
			'offered' => (bool) $offer,
			'checked' => (bool) WC()->session->get( self::SESSION_KEY ),
			'label' => $offer ? self::label( $offer ) : '',
			'description' => $offer ? self::description() : '',
		);
	}

	/** Store API cart data schema (registered in register_store_api). */
	public function store_api_cart_schema() {
		return array(
			'offered' => array( 'type' => 'boolean', 'readonly' => true ),
			'checked' => array( 'type' => 'boolean', 'readonly' => true ),
			'label' => array( 'type' => 'string', 'readonly' => true ),
			'description' => array( 'type' => 'string', 'readonly' => true ),
		);
	}

	/** Store API update callback (registered in register_store_api): the block checkout's checkbox reports the buyer's choice. */
	public function store_api_update_choice( $data ) {
		WC()->session->set( self::SESSION_KEY, rest_sanitize_boolean( $data['four_hands'] ?? false ) );
	}

	/**
	 * On woocommerce_blocks_loaded: gives the block checkout its cart data and update callback.
	 * Older WooCommerce has no Store API registration functions; the block checkout then simply has no checkbox.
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
			'callback' => array( $this, 'store_api_update_choice' ),
		) );
	}

	/**
	 * On woocommerce_cart_calculate_fees: the service's own fee line, entered without tax like the delivery fee.
	 * Free shipping does not remove it.
	 */
	public function add_fee_to_cart( $cart ) {
		$offer = self::offer();
		if ( ! $offer || ! WC()->session->get( self::SESSION_KEY ) ) {
			return;
		}
		$cart->fees_api()->add_fee( array(
			'id' => self::FEE_ID,
			'name' => self::service_name(),
			'amount' => $offer['fee'],
			'taxable' => wc_tax_enabled(),
			'tax_class' => self::fee_tax_class(),
		) );
	}

	/**
	 * On woocommerce_checkout_create_order_fee_item: runs for classic and block checkout alike when the order's fee
	 * lines are created from the cart.
	 */
	public function stamp_order_fee_item( $item, $fee_key ) {
		if ( self::FEE_ID === $fee_key ) {
			$item->add_meta_data( self::ORDER_ITEM_META_KEY, 'yes', true );
		}
	}

	/** On woocommerce_cart_emptied (an order was placed): the next cart starts without the service. */
	public function forget_choice() {
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_KEY, null );
		}
	}

	/** On woocommerce_cart_item_removed: a cart emptied item by item starts the next one without the service, too. */
	public function forget_choice_when_cart_is_empty( $cart_item_key, $cart ) {
		if ( $cart->is_empty() ) {
			$this->forget_choice();
		}
	}
}
