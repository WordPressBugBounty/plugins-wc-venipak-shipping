<?php

/**
 * The tax class of the plugin's own cart fee lines (the 4 hands service, the remote area surcharge): the delivery's
 * tax class, since they are part of the delivery price. A fee has no cart items to inherit a class from, so the
 * shipping setting 'inherit' takes the standard class ('').
 */
function venipak_fee_tax_class() {
	$tax_class = get_option( 'woocommerce_shipping_tax_class' );
	return 'inherit' === $tax_class ? '' : (string) $tax_class;
}
