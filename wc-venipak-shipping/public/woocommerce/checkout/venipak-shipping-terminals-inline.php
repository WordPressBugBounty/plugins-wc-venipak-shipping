<?php
/**
 * List of terminals - rendered inline after pickup shipping method
 *
 * @var bool $has_remote_area_fee The chosen pickup method has a remote area surcharge: a pick can change the price.
 */
?>

<div class="venipak-pickup-wrapper">
    <div>
        <label for="venipak_pickup_point" style="display: block; margin-bottom: 5px; font-weight: bold;"><?php _e( 'Select Venipak pickup point:', 'woocommerce-shopup-venipak-shipping' ); ?></label>
        <select name="venipak_pickup_point" id="venipak_pickup_point" class="venipak_pickup_point" data-placeholder="<?php echo esc_attr__( 'Select pickup point', 'woocommerce-shopup-venipak-shipping' ); ?>"<?php echo empty( $has_remote_area_fee ) ? '' : ' data-remote-area-fee="1"'; ?>>
            <option value=""><?php _e( 'Select pickup point', 'woocommerce-shopup-venipak-shipping' ); ?></option>
        </select>
    </div>
    <div style="clear: both; padding-top: 15px; text-align: right;" id="selected-pickup-info"></div>
    <div id="venipak-map" style="display: none; height: 300px;"></div>
    <script>
        if (window.venipakShipping) {
            window.venipakShipping.init();
        }
    </script>
</div>
