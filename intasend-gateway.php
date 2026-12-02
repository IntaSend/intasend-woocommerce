<?php
/**
 * Plugin Name:          IntaSend Payment
 * Plugin URI:           https://intasend.com
 * Description:          Collect mobile and card payments using the IntaSend Payment Gateway in your WooCommerce store.
 * Version:              2.0.0
 * Author:               IntaSend
 * Author URI:           https://github.com/intasend
 * License:              GPLv3
 * License URI:          https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:          intasend-payment
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 */

defined('ABSPATH') || exit;

define('INTASEND_WC_VERSION', '2.0.0');
define('INTASEND_WC_FILE', __FILE__);
define('INTASEND_WC_PATH', plugin_dir_path(__FILE__));
define('INTASEND_WC_URL', plugin_dir_url(__FILE__));

/**
 * Declare compatibility with HPOS (custom order tables) and the Cart/Checkout blocks.
 */
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

add_action('plugins_loaded', 'intasend_init_gateway_class', 11);
function intasend_init_gateway_class()
{
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    require_once INTASEND_WC_PATH . 'includes/class-wc-intasend-gateway.php';

    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'WC_IntaSend_Gateway';
        return $gateways;
    });
}

/**
 * Customer returning from IntaSend checkout: /?intasend_return=<order key>.
 */
add_action('wp_loaded', function () {
    if (empty($_GET['intasend_return']) || !function_exists('WC')) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return;
    }
    $gateways = WC()->payment_gateways()->payment_gateways();
    if (isset($gateways['intasend'])) {
        $gateways['intasend']->complete_callback();
    }
}, 20);

/**
 * Register the payment method with the block-based checkout.
 */
add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists(\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class)) {
        return;
    }

    require_once INTASEND_WC_PATH . 'includes/class-wc-intasend-blocks.php';

    add_action(
        'woocommerce_blocks_payment_method_type_registration',
        function (\Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry) {
            $registry->register(new WC_IntaSend_Blocks());
        }
    );
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=intasend');
    array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'intasend-payment') . '</a>');
    return $links;
});
