<?php
/**
 * Cart & Checkout blocks support for IntaSend.
 *
 * @package IntaSend
 */

defined('ABSPATH') || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class WC_IntaSend_Blocks extends AbstractPaymentMethodType
{
    protected $name = 'intasend';

    /** @var WC_IntaSend_Gateway|null */
    private $gateway = null;

    public function initialize()
    {
        $this->settings = get_option('woocommerce_intasend_settings', array());
    }

    private function gateway()
    {
        if (null === $this->gateway) {
            $gateways      = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
            $this->gateway = isset($gateways['intasend']) ? $gateways['intasend'] : null;
        }
        return $this->gateway;
    }

    public function is_active()
    {
        $gateway = $this->gateway();
        return $gateway ? $gateway->is_available() : false;
    }

    public function get_payment_method_script_handles()
    {
        wp_register_script(
            'wc-intasend-blocks',
            INTASEND_WC_URL . 'assets/js/blocks.js',
            array('wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'),
            INTASEND_WC_VERSION,
            true
        );
        return array('wc-intasend-blocks');
    }

    public function get_payment_method_data()
    {
        $gateway = $this->gateway();
        return array(
            'title'       => $gateway ? $gateway->title : $this->get_setting('title'),
            'description' => wpautop(wp_kses_post($gateway ? $gateway->get_checkout_description() : $this->get_setting('description'))),
            'icon'        => INTASEND_WC_URL . 'assets/images/intasend-icon-20x27.png',
            'banner'      => $gateway ? $gateway->get_badge_url() : INTASEND_WC_URL . 'assets/images/badgeWithCardnMpesa.png',
            'supports'    => $gateway ? array_filter($gateway->supports, array($gateway, 'supports')) : array('products'),
        );
    }
}
