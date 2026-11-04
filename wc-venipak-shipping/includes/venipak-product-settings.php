<?php

/**
 * The Venipak settings a shop sets on a product (Product data → Shipping, written by
 * admin/class-woocommerce-shopup-venipak-shipping-admin-product.php), as they apply to a cart or order line.
 *
 * The fields are shown and saved on the main product only. A line of a variable product holds
 * the variation, which has no value of its own, so it takes the main product's.
 */

/**
 * The stored value of one setting for $product. A value on the variation itself (only possible
 * through an import), even 0, wins; '' means it has none and the main product decides.
 */
function venipak_product_setting( $product, $key ) {
	$value = $product->get_meta( $key, true );
	if ( $value === '' && $product instanceof WC_Product_Variation ) {
		$parent = wc_get_product( $product->get_parent_id() );
		if ( $parent ) {
			$value = $parent->get_meta( $key, true );
		}
	}
	return $value;
}

/** True when the shop took $product out of Venipak lockers and pickup points. */
function venipak_product_is_locker_excluded( $product ) {
	return (bool) venipak_product_setting( $product, 'venipak_is_locker_excluded' );
}

/** The minimum buyer age for $product, 0 when there is none. */
function venipak_product_min_age( $product ) {
	return max( 0, intval( venipak_product_setting( $product, 'shopup_venipak_shipping_min_age' ) ) );
}

/**
 * How many Venipak packs one unit of $product ships in, 0 when not set. Falls back to the Omniva
 * plugin's field, which shops coming from Omniva already filled in. Both are free text, so only
 * the whole number counts: "2 boxes" must not reserve 2 pack numbers and then write 3 packs.
 */
function venipak_product_total_shipments( $product ) {
	$packs = intval( venipak_product_setting( $product, '_venipak_total_shipments' ) );
	if ( $packs < 1 ) {
		$packs = intval( venipak_product_setting( $product, '_omnivalt_total_shipments' ) );
	}
	return max( 0, $packs );
}
