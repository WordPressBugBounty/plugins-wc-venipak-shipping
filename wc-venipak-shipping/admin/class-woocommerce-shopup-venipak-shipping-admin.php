<?php

/**
 * The admin-specific functionality of the plugin.
 *
 * @link       http://example.com
 * @since      1.0.0
 *
 * @package    Woocommerce_Shopup_Venipak_Shipping
 * @subpackage Woocommerce_Shopup_Venipak_Shipping/admin
 */

/**
 * The admin-specific functionality of the plugin.
 *
 * Defines the plugin name, version, and two examples hooks for how to
 * enqueue the admin-specific stylesheet and JavaScript.
 *
 * @package    Woocommerce_Shopup_Venipak_Shipping
 * @subpackage Woocommerce_Shopup_Venipak_Shipping/admin
 * @author     ShopUp <info@shopup.lt>
 */
class Woocommerce_Shopup_Venipak_Shipping_Admin {

	/**
	 * The ID of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $plugin_name    The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $version    The current version of this plugin.
	 */
	private $version;

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0.0
	 * @param      string    $woocommerce_shopup_venipak_shipping       The name of this plugin.
	 * @param      string    $version    The version of this plugin.
	 */
	public function __construct( $plugin_name, $version ) {

		$this->plugin_name = $plugin_name;
		$this->version = $version;

	}

	/**
	 * Initialize venipak shipping classes
	 *
	 * @since    1.0.0
	 */
	public function shopup_venipak_shipping_methods_init() {
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-woocommerce-shopup-venipak-shipping-admin-courier.php';
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-woocommerce-shopup-venipak-shipping-admin-pickup.php';
	}

	/**
	 * Add venipak shipping methods to available shipping methods list
	 *
	 * @since    1.0.0
	 * @param      array    $methods.
	 */
	public function add_shopup_venipak_shipping_methods($methods) {
		$methods['shopup_venipak_shipping_courier_method'] = 'WC_Shopup_Venipak_Shipping_Courier_Method';
		$methods['shopup_venipak_shipping_pickup_method'] = 'WC_Shopup_Venipak_Shipping_Pickup_Method';
  	return $methods;
	}

	/**
	 * Register the stylesheets for the admin area.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_styles() {

		/**
		 * This function is provided for demonstration purposes only.
		 *
		 * An instance of this class should be passed to the run() function
		 * defined in Woocommerce_Shopup_Venipak_Shipping_Loader as all of the hooks are defined
		 * in that particular class.
		 *
		 * The Woocommerce_Shopup_Venipak_Shipping_Loader will then create the relationship
		 * between the defined hooks and the functions defined in this
		 * class.
		 */

		wp_enqueue_style( $this->plugin_name, plugin_dir_url( __FILE__ ) . 'css/woocommerce-shopup-venipak-shipping-admin.css', array(), $this->version, 'all' );
	}

	/**
	 * Register the JavaScript for the admin area.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_scripts() {

		/**
		 * This function is provided for demonstration purposes only.
		 *
		 * An instance of this class should be passed to the run() function
		 * defined in Woocommerce_Shopup_Venipak_Shipping_Loader as all of the hooks are defined
		 * in that particular class.
		 *
		 * The Woocommerce_Shopup_Venipak_Shipping_Loader will then create the relationship
		 * between the defined hooks and the functions defined in this
		 * class.
		 */

		wp_enqueue_script( $this->plugin_name, plugin_dir_url( __FILE__ ) . 'js/woocommerce-shopup-venipak-shipping-admin.js', array( 'jquery' ), $this->version, false );
		wp_localize_script( $this->plugin_name, 'venipakAdmin', array(
			'nonce' => wp_create_nonce( 'venipak_shipping_admin' ),
			// The order page checks these before sending, so the merchant is not left waiting on an upload the server refuses.
			'maxDocumentBytes' => Woocommerce_Shopup_Venipak_Shipping_Admin_Dispatch::customs_document_max_bytes(),
			'documentTooLarge' => Woocommerce_Shopup_Venipak_Shipping_Admin_Dispatch::customs_document_too_large_message(),
			'invalidValue' => __( 'The shipment value must be a positive number.', 'woocommerce-shopup-venipak-shipping' ),
			'dispatchMayBeRunning' => __( 'The dispatch may still be running. Reload the order before dispatching again.', 'woocommerce-shopup-venipak-shipping' ),
			'requestFailed' => __( 'Request failed. Please try again.', 'woocommerce-shopup-venipak-shipping' ),
			'pointSaved' => __( 'Saved.', 'woocommerce-shopup-venipak-shipping' ),
			'notSelected' => __( 'Not selected', 'woocommerce-shopup-venipak-shipping' ),
			'savePointFirst' => __( 'Save or cancel the pickup point change first.', 'woocommerce-shopup-venipak-shipping' ),
			/* translators: %s: pickup point name and address */
			'goesTo' => __( 'Goes to: %s', 'woocommerce-shopup-venipak-shipping' ),
			'removeAdditionalConfirm' => __( 'Remove this additional shipment from the order? Print its label first: if Venipak returns a label, the parcel is registered and must not be removed.', 'woocommerce-shopup-venipak-shipping' ),
		));
	}

}
