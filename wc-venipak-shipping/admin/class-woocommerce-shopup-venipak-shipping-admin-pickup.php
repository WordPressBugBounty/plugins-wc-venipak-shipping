<?php

if (class_exists( 'WC_Shopup_Venipak_Shipping_Pickup_Method' )) return;

class WC_Shopup_Venipak_Shipping_Pickup_Method extends WC_Shipping_Method {

  /**
   * 
   *
   * @since    1.0.0
   */
  public function __construct($instance_id = 0) {
      $this->id                 = 'shopup_venipak_shipping_pickup_method';
      $this->instance_id        = absint($instance_id);
      $this->method_description = __( 'Description of venipak shipping method', 'woocommerce-shopup-venipak-shipping' );
      $this->title              = __( 'Venipak Pickup Shipping Method', 'woocommerce-shopup-venipak-shipping' );
      $this->method_title       = __( 'Venipak Pickup Shipping Method', 'woocommerce-shopup-venipak-shipping' );
      $this->supports = [
        'shipping-zones',
        'instance-settings',
        'instance-settings-modal'
      ];
      $this->init();
  }

  /**
   * 
   *
   * @since    1.0.0
   */
  function init() {
    $this->instance_form_fields = [
      'title'                        => [
          'title'       => __('Title', 'woocommerce-shopup-venipak-shipping'),
          'type'        => 'text',
          'description' => __('This controls the title which the user sees during checkout.', 'woocommerce-shopup-venipak-shipping'),
          'default'     => __( 'Venipak Pickup Shipping Method', 'woocommerce-shopup-venipak-shipping' ),
          'desc_tip'    => true
      ],
      'description'   => [
        'title'       => __('Description', 'woocommerce-shopup-venipak-shipping'),
        'type'        => 'text',
        'description' => __('This controls the description which the user sees during checkout.', 'woocommerce-shopup-venipak-shipping'),
        'default'     => __( 'Delivery in 1-2 business days', 'woocommerce-shopup-venipak-shipping' ),
        'desc_tip'    => true
      ],
      'fee'                          => [
          'title'       => __('Delivery Fee', 'woocommerce-shopup-venipak-shipping'),
          'type'        => 'price',
          'placeholder' => wc_format_localized_price(0)
      ],
      // A heading over one amount per area, the fields added below. Charged at checkout by
      // public/class-woocommerce-shopup-venipak-shipping-public-remote-area.php.
      'remote_area_fees_heading'     => [
          'title'       => __('Surcharge for pickup points in remote areas', 'woocommerce-shopup-venipak-shipping'),
          'type'        => 'title',
          'description' => __('Venipak charges more for parcels to pickup points in these areas; which of them carry a surcharge depends on your contract with Venipak. The amount is added to the order as its own line when the buyer chooses a pickup point there. Free shipping does not remove it. Leave a field empty for no surcharge.', 'woocommerce-shopup-venipak-shipping'),
      ],
    ] + $this->remote_area_fee_fields() + [
      'minimum_weight'               => [
          'title'       => __('Minimum weight', 'woocommerce-shopup-venipak-shipping'),
          'type'        => 'price',
          'placeholder' => wc_format_localized_price(0),
          'description' => __('Kilograms', 'woocommerce-shopup-venipak-shipping'),
          'desc_tip'    => true
      ],
      'maximum_weight'               => [
          'title'       => __('Maximum weight', 'woocommerce-shopup-venipak-shipping'),
          'type'        => 'price',
          'default'     => 30,
          'placeholder' => wc_format_localized_price(0),
          'description' => __('Kilograms. Venipak parcel lockers take up to 25 kg in Lithuania and 30 kg in Latvia and Estonia, so a higher value does not apply there.', 'woocommerce-shopup-venipak-shipping'),
          'desc_tip'    => false
      ],
      'min_amount_for_free_shipping' => [
          'title'       => __('Minimum Order Amount For Free Shipping', 'woocommerce-shopup-venipak-shipping'),
          'type'        => 'price',
          'placeholder' => wc_format_localized_price(0),
          'description' => __('Users will need to spend this amount to get free shipping (if enabled above).', 'woocommerce-shopup-venipak-shipping'),
          'desc_tip'    => true
      ],
      'ignore_shipping_classes' => [
          'title'       => __('Disable this method for these shipping classes', 'woocommerce-shopup-venipak-shipping'),
          'type'        => 'ignore_shipping_classes',
          'default'     => null,
          'description' => __('If at least one has product has selected shipping classes it will disable this shipping method',
              'woocommerce-shopup-venipak-shipping'),
          'desc_tip'    => true,
          'options'     => [],
      ],
    ];

    // Load the settings API
    $this->init_form_fields(); // This is part of the settings API. Override the method to add your own settings
    $this->init_settings(); // This is part of the settings API. Loads settings you previously init.

    // Save settings in admin if you have any defined
    add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );

    $this->title = $this->get_option('title');
    $this->method_description = $this->build_method_description();
  }

  /**
   * One price field per area of the remote area class's AREAS, keyed by the area's `setting`, in the table's order.
   * Settings saved before the areas got their own amounts show the single amount of before in every field (the
   * field's default), which is what the checkout charges until the method is saved. The stored settings are read
   * raw: get_option() of the method would build these fields again.
   *
   * @since    1.31.1
   */
  private function remote_area_fee_fields() {
    $stored_settings = $this->instance_id ? get_option( $this->get_instance_option_key(), [] ) : [];
    $fields = [];
    foreach ( Woocommerce_Shopup_Venipak_Shipping_Public_Remote_Area::AREAS as $area ) {
      $fields[ $area['setting'] ] = [
          'title'       => Woocommerce_Shopup_Venipak_Shipping_Public_Remote_Area::area_name( $area['id'] ),
          'type'        => 'price',
          'placeholder' => wc_format_localized_price(0),
          'default'     => Woocommerce_Shopup_Venipak_Shipping_Public_Remote_Area::stored_area_amount( $stored_settings, $area['setting'] ),
      ];
    }
    return $fields;
  }

  /**
   * WooCommerce fills in the defaults only for settings never saved, and its REST API reads every field straight from
   * the stored ones. A field added after the last save (the area amounts) or never stored (the heading) would be read
   * there as missing, with a PHP warning and no value: such fields get their defaults, the values the method uses,
   * by WooCommerce's own rule for a missing setting (get_field_default).
   *
   * @since    1.31.1
   */
  public function init_instance_settings() {
    parent::init_instance_settings();
    $this->instance_settings += array_map( array( $this, 'get_field_default' ), $this->get_instance_form_fields() );
  }

  /**
   *
   *
   * @since    1.14.6
   */
  public function build_method_description() {
    $content = __('Description', 'woocommerce-shopup-venipak-shipping') . ': <b>' .$this->get_option('description') . '</b><br />';
    $content .= __('Delivery Fee', 'woocommerce-shopup-venipak-shipping') . ': <b>' . $this->get_option('fee') . '</b><br />';
    $content .= __('Minimum Order Amount For Free Shipping', 'woocommerce-shopup-venipak-shipping') . ': <b>' . $this->get_option('min_amount_for_free_shipping') . '</b><br />';
    $content .= __('Minimum weight', 'woocommerce-shopup-venipak-shipping') . ': <b>' . $this->get_option('minimum_weight') . '</b><br />';
    $content .= __('Maximum weight', 'woocommerce-shopup-venipak-shipping') . ': <b>' . $this->get_option('maximum_weight') . '</b><br />';

    return $content;
  }


  /**
   * 
   *
   * @since    1.0.0
   */
  public function calculate_shipping( $package = Array() ) {
    $shipping_tax_class = get_option('woocommerce_shipping_tax_class');
    $rate = [
      'id'      => $this->get_rate_id(),
      'label'   => $this->get_option('title'),
      'cost'    => $this->get_option('fee'),
      'package' => $package,
      'tax_class' => $shipping_tax_class,
    ];

    $ignored_classes = $this->get_option('ignore_shipping_classes', []);
    if ( is_array( $ignored_classes ) && ! empty( $ignored_classes ) ) {
      $found_shipping_classes = $this->find_shipping_classes_for_package($package);

      foreach ($found_shipping_classes as $found_class) {
        if (in_array($found_class, $ignored_classes)) {
          return;
        }
      }
    }

    $cart_total_weight = venipak_cart_weight_kg();

    switch (get_option( 'woocommerce_dimension_unit' )) {
      case 'm':
        $unit_multiplayer = 0.01;
        break;
      case 'mm':
        $unit_multiplayer = 10;
        break;
      default:
        $unit_multiplayer = 1;
    }

    $maximum_weight_locker = min(
      (float) ($this->get_option('maximum_weight') ?: 30),
      venipak_locker_max_weight($package['destination']['country'])
    );
    $manimum_weight_locker = $this->get_option('minimum_weight') ? $this->get_option('minimum_weight') : 0;
		$maximum_weight_pickup = min($maximum_weight_locker, 10);
		$minimum_weight_pickup = $manimum_weight_locker;

    // Locker internal max dimensions (cm by default)
    $venipak_box_dims = [
      61 * $unit_multiplayer,
      39.5 * $unit_multiplayer,
      41 * $unit_multiplayer,
    ];
    sort($venipak_box_dims); // allow any orientation by comparing sorted dims
    $venipak_max_volume = array_product($venipak_box_dims);
    
    $is_valid_for_locker = true;
    $is_valid_for_pickup = true;
    $total_cart_volume = 0;
    $dedicated_packs = 0;
    foreach ( WC()->cart->get_cart() as $cart_item ) {
      $product = $cart_item['data']; // Directly use the product data

			if ($product->is_type('variation')) {
				$product = new WC_Product_Variation($cart_item['variation_id']);
			}
      $product_dimensions = [
        (float)$product->get_length() ?: 0,
        (float)$product->get_width() ?: 0,
        (float)$product->get_height() ?: 0,
      ];
      sort($product_dimensions);
      $total_cart_volume += ($product_dimensions[0] * $product_dimensions[1] * $product_dimensions[2]) * $cart_item['quantity'];
      if (
        $product_dimensions[0] > $venipak_box_dims[0] ||
        $product_dimensions[1] > $venipak_box_dims[1] ||
        $product_dimensions[2] > $venipak_box_dims[2]
      ) {
        $is_valid_for_locker = false;
      }
      if (venipak_product_min_age($product) > 0) {
        $is_valid_for_locker = false;
        $is_valid_for_pickup = false;
      }
      $dedicated_packs += venipak_product_total_shipments($product);
    }
    if ($dedicated_packs > 1) {
      $is_valid_for_locker = false;
      $is_valid_for_pickup = false;
    }
    if ($dedicated_packs === 1 && count(WC()->cart->get_cart()) > 1) {
      $is_valid_for_locker = false;
      $is_valid_for_pickup = false;
    }
    if ($cart_total_weight > $maximum_weight_locker || ($manimum_weight_locker > 0 && $cart_total_weight <= $manimum_weight_locker)) {
      $is_valid_for_locker = false;
    }
    if ($cart_total_weight > $maximum_weight_pickup || ($minimum_weight_pickup > 0 && $cart_total_weight <= $minimum_weight_pickup)) {
      $is_valid_for_pickup = false;
    }
    if ($total_cart_volume > $venipak_max_volume) {
      $is_valid_for_locker = false;
    }

    $venipak_shipping_settings = get_option('shopup_venipak_shipping_settings');
    if ($venipak_shipping_settings) {
      $pickup_type = $venipak_shipping_settings['shopup_venipak_shipping_field_pickuptype'];
    } else {
      $pickup_type = 'all';
    }

    if (
      ($pickup_type == 1 && $is_valid_for_pickup) ||
      ($pickup_type == 3 && $is_valid_for_locker) ||
      ($pickup_type == 'all' && ($is_valid_for_locker || $is_valid_for_pickup))
    ) {
      $this->free_shipping_check( $package, $rate );
      $this->add_rate( $rate );
    }
  }

  /**
   * 
   *
   * @since    1.0.0
   */
  public function free_shipping_check($package, &$rate) {
    $order_cost = 0;
    $min_amount_for_free_shipping = $this->get_option('min_amount_for_free_shipping');

    if ($min_amount_for_free_shipping > 0) {
      $order_cost = WC()->cart->get_cart_contents_total() + WC()->cart->get_cart_contents_tax();

      if ($order_cost >= $min_amount_for_free_shipping) {
        $rate['cost'] = 0;
      }
    }

    $applied_coupons = WC()->cart->get_applied_coupons();
    foreach( $applied_coupons as $coupon_code ){
      $coupon = new WC_Coupon($coupon_code);
      if ($coupon->get_free_shipping()) {
        $rate['cost'] = 0;
      }
    }
  }

  /**
   * 
   *
   * @since    1.0.0
   */
  /**
   * Render the ignore_shipping_classes field only when admin settings form is displayed.
   */
  public function generate_ignore_shipping_classes_html( $key, $data ) {
    $shipping_classes = $this->get_shipping_classes();
    if ( ! empty( $shipping_classes ) ) {
      $prepared_shipping_classes = [];
      foreach ( $shipping_classes as $shipping_class ) {
        $prepared_shipping_classes[ $shipping_class->term_id ] = $shipping_class->name;
      }
      $data['options'] = $prepared_shipping_classes;
      return $this->generate_multiselect_html( $key, $data );
    }
    return '';
  }

  /**
   * Validate the ignore_shipping_classes field as a multiselect.
   */
  public function validate_ignore_shipping_classes_field( $key, $value ) {
    return $this->validate_multiselect_field( $key, $value );
  }

  public function get_shipping_classes() {
    global $wpdb;
    return $wpdb->get_results( $wpdb->prepare(
      "SELECT * FROM {$wpdb->prefix}terms as t
       INNER JOIN {$wpdb->prefix}term_taxonomy as tt ON t.term_id = tt.term_id
       WHERE tt.taxonomy = %s",
      'product_shipping_class'
    ) );
  }

  /**
   * 
   *
   * @since    1.0.0
   */
  public function find_shipping_classes_for_package( $package ) {
    $found_shipping_classes = array();

    foreach ( $package['contents'] as $item_id => $values ) {
      if ( $values['data']->needs_shipping() ) {
          $found_class = $values['data']->get_shipping_class_id();

        if ( ! isset( $found_shipping_classes[ $found_class ] ) ) {
            $found_shipping_classes[ $found_class ] = array();
        }

        $found_shipping_classes[ $found_class ] = $found_class;
      }
    }

    return $found_shipping_classes;
  }
}
