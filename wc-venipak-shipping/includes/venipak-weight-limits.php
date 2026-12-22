<?php

/**
 * How heavy a parcel a Venipak pickup point takes, all in kg. The shop's own "Maximum weight" setting of the pickup
 * method applies on top of this: the smallest limit wins.
 */

/** The most Venipak takes into a parcel locker, by the locker's country: LT 25 since 2026-08-01, others 30. */
function venipak_locker_max_weight($country) {
  $max_weight_by_country = array('LT' => 25, 'LV' => 30, 'EE' => 30);
  return $max_weight_by_country[$country] ?? 30;
}

/**
 * The most a point of the feed takes: for a locker (type 3) the country's limit, for any point its own size_limit
 * (0 = none), whichever is smaller. INF when neither applies.
 */
function venipak_point_max_weight($point) {
  $max_weight = (int) $point['type'] === 3 ? venipak_locker_max_weight($point['country']) : INF;
  $size_limit = (float) ($point['size_limit'] ?? 0);
  return $size_limit > 0 ? min($max_weight, $size_limit) : $max_weight;
}

/** Rounded to grams, so that float noise (0.1 + 16.1 + 8.8 is just over 25) does not refuse a parcel of exactly the limit. */
function venipak_cart_weight_kg() {
  return round((float) wc_get_weight(WC()->cart->get_cart_contents_weight(), 'kg'), 3);
}
