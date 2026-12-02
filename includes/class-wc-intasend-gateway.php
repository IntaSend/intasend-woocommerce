<?php
/**
 * IntaSend payment gateway for WooCommerce.
 *
 * Payment confirmation flow:
 *  1. process_payment() creates an IntaSend checkout and redirects the customer to it.
 *  2. The order is confirmed by whichever arrives first:
 *     - the customer's browser returning to the redirect URL (complete_callback), or
 *     - IntaSend's server-to-server collection_event webhook (handle_webhook).
 *  3. Neither path trusts the incoming data. Both call the IntaSend payment status
 *     API with the invoice_id and the merchant's API keys, and only change the order
 *     when that response confirms it (matching api_ref, amount and currency).
 *
 * @package IntaSend
 */

defined('ABSPATH') || exit;

class WC_IntaSend_Gateway extends WC_Payment_Gateway
{
    const LIVE_API_BASE_URL    = 'https://api.intasend.com/api/v1';
    const SANDBOX_API_BASE_URL = 'https://sandbox.intasend.com/api/v1';

    const RETURN_PARAM = 'intasend_return';

    const META_INVOICE_ID  = '_intasend_invoice_id';
    const META_CHECKOUT_ID = '_intasend_checkout_id';
    const META_STATE       = '_intasend_state';

    /** @var bool */
    public $testmode;

    /** @var string */
    public $public_key;

    /** @var string */
    public $secret_key;

    /** @var string */
    public $webhook_challenge;

    /** @var bool */
    public $debug;

    /** @var bool Show the M-Pesa + card badge (true) or the card-only badge (false). */
    public $trust_badge;

    /** @var string 'redirect' (IntaSend hosted page) or 'inline' (popup on the order-pay page). */
    public $payment_type;

    /** @var WC_Logger_Interface|null */
    protected static $logger = null;

    public function __construct()
    {
        $this->id                 = 'intasend';
        $this->icon               = INTASEND_WC_URL . 'assets/images/intasend-icon-20x27.png';
        $this->has_fields         = true;
        $this->method_title       = __('IntaSend Gateway', 'intasend-payment');
        $this->method_description = __('Secure card and mobile payments with IntaSend. Orders are confirmed through the IntaSend status API after the customer returns and through webhooks.', 'intasend-payment');
        $this->supports           = array('products');

        $this->init_form_fields();
        $this->init_settings();

        $this->title             = $this->get_option('title');
        $this->description       = $this->get_option('description');
        $this->enabled           = $this->get_option('enabled');
        $this->testmode          = 'yes' === $this->get_option('testmode');
        $this->public_key        = trim((string) $this->get_option($this->testmode ? 'test_public_key' : 'live_public_key'));
        $this->secret_key        = trim((string) $this->get_option($this->testmode ? 'test_secret_key' : 'live_secret_key'));
        $this->webhook_challenge = trim((string) $this->get_option('webhook_challenge'));
        $this->debug             = 'yes' === $this->get_option('debug');
        $this->trust_badge       = 'no' !== $this->get_option('trust_badge', 'yes');
        $this->payment_type      = 'inline' === $this->get_option('payment_type') ? 'inline' : 'redirect';

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));

        // Customer redirect back from IntaSend checkout (kept as "intasend" for backward compatibility).
        add_action('woocommerce_api_intasend', array($this, 'complete_callback'));
        // Server-to-server webhook from IntaSend.
        add_action('woocommerce_api_intasend_webhook', array($this, 'handle_webhook'));
        // Popup (inline) payment on the order-pay page.
        add_action('woocommerce_receipt_' . $this->id, array($this, 'receipt_page'));
    }

    /**
     * Webhook URL to paste into the IntaSend dashboard.
     */
    public static function webhook_url()
    {
        return WC()->api_request_url('intasend_webhook');
    }

    public function init_form_fields()
    {
        $this->form_fields = array(
            'enabled' => array(
                'title'   => __('Enable/Disable', 'intasend-payment'),
                'label'   => __('Enable IntaSend Gateway', 'intasend-payment'),
                'type'    => 'checkbox',
                'default' => 'no',
            ),
            'title' => array(
                'title'       => __('Title', 'intasend-payment'),
                'type'        => 'text',
                'description' => __('This controls the title which the user sees during checkout.', 'intasend-payment'),
                'default'     => __('Pay with IntaSend', 'intasend-payment'),
                'desc_tip'    => true,
            ),
            'description' => array(
                'title'       => __('Description', 'intasend-payment'),
                'type'        => 'textarea',
                'description' => __('This controls the description which the user sees during checkout.', 'intasend-payment'),
                'default'     => __('Secure mobile and card payments.', 'intasend-payment'),
            ),
            'testmode' => array(
                'title'       => __('Test mode', 'intasend-payment'),
                'label'       => __('Enable Test Mode', 'intasend-payment'),
                'type'        => 'checkbox',
                'description' => __('Place the payment gateway in test mode using sandbox (test) API keys.', 'intasend-payment'),
                'default'     => 'yes',
                'desc_tip'    => true,
            ),
            'trust_badge' => array(
                'title'       => __('Trust Badges', 'intasend-payment'),
                'label'       => __('Display trust badge with M-PESA and Card options', 'intasend-payment'),
                'type'        => 'checkbox',
                'description' => __('Shows the M-PESA and card badge at checkout. Untick to show card options only.', 'intasend-payment'),
                'default'     => 'yes',
            ),
            'test_public_key' => array(
                'title'       => __('Test Publishable Key', 'intasend-payment'),
                'type'        => 'text',
                'description' => __('Starts with ISPubKey_test. Get it from https://sandbox.intasend.com/account/api-keys/', 'intasend-payment'),
                'desc_tip'    => true,
            ),
            'test_secret_key' => array(
                'title'       => __('Test Secret Key', 'intasend-payment'),
                'type'        => 'password',
                'description' => __('Used server-side only, to confirm payment status with IntaSend.', 'intasend-payment'),
                'desc_tip'    => true,
            ),
            'live_public_key' => array(
                'title'       => __('Live Publishable Key', 'intasend-payment'),
                'type'        => 'text',
                'description' => __('Starts with ISPubKey_live. Get it from https://payment.intasend.com/account/api-keys/', 'intasend-payment'),
                'desc_tip'    => true,
            ),
            'live_secret_key' => array(
                'title'       => __('Live Secret Key', 'intasend-payment'),
                'type'        => 'password',
                'description' => __('Used server-side only, to confirm payment status with IntaSend.', 'intasend-payment'),
                'desc_tip'    => true,
            ),
            'payment_type' => array(
                'title'       => __('Payment Option', 'intasend-payment'),
                'type'        => 'select',
                'description' => __('Popup shows the IntaSend payment window on your site. Redirect sends the customer to the IntaSend payment page.', 'intasend-payment'),
                'default'     => 'redirect',
                'options'     => array(
                    'redirect' => __('Redirect', 'intasend-payment'),
                    'inline'   => __('Popup', 'intasend-payment'),
                ),
            ),
            'webhooks' => array(
                'title'       => __('Webhooks', 'intasend-payment'),
                'type'        => 'title',
                'description' => sprintf(
                    /* translators: %s: webhook URL */
                    __('In your IntaSend dashboard, add a webhook for <strong>Collection events</strong> pointing to:<br><code>%s</code><br>Webhooks confirm orders even when the customer closes the browser before returning to your store.', 'intasend-payment'),
                    esc_html(self::webhook_url())
                ),
            ),
            'webhook_challenge' => array(
                'title'       => __('Webhook Challenge', 'intasend-payment'),
                'type'        => 'password',
                'description' => __('The challenge secret you set on the webhook in the IntaSend dashboard. Requests with a different challenge are rejected.', 'intasend-payment'),
            ),
            'debug' => array(
                'title'       => __('Debug log', 'intasend-payment'),
                'label'       => __('Enable logging', 'intasend-payment'),
                'type'        => 'checkbox',
                'default'     => 'no',
                'description' => __('Log IntaSend events under WooCommerce > Status > Logs (source: intasend).', 'intasend-payment'),
            ),
        );
    }

    /**
     * Settings page: warn when no publishable key is configured.
     */
    public function admin_options()
    {
        if ('' === trim((string) $this->get_option('test_public_key')) && '' === trim((string) $this->get_option('live_public_key'))) {
            echo '<div class="notice notice-warning inline"><p>' . wp_kses_post(__('You need to set a test or live publishable key. Get a test key from <a href="https://sandbox.intasend.com/account/api-keys/" target="_blank" rel="noopener noreferrer">sandbox.intasend.com</a> or a live key from <a href="https://payment.intasend.com/account/api-keys/" target="_blank" rel="noopener noreferrer">payment.intasend.com</a>, and tick "Test mode" when using test keys.', 'intasend-payment')) . '</p></div>';
        }
        parent::admin_options();
    }

    public function validate_test_public_key_field($key, $value)
    {
        return $this->validate_api_key($value, 'ISPubKey_test', 'ISSecretKey_test', __('test publishable', 'intasend-payment'));
    }

    public function validate_live_public_key_field($key, $value)
    {
        return $this->validate_api_key($value, 'ISPubKey_live', 'ISSecretKey_live', __('live publishable', 'intasend-payment'));
    }

    public function validate_test_secret_key_field($key, $value)
    {
        return $this->validate_api_key($value, 'ISSecretKey_test', 'ISPubKey_test', __('test secret', 'intasend-payment'));
    }

    public function validate_live_secret_key_field($key, $value)
    {
        return $this->validate_api_key($value, 'ISSecretKey_live', 'ISPubKey_live', __('live secret', 'intasend-payment'));
    }

    /**
     * Reject keys with the wrong prefix (e.g. a secret key pasted into a publishable key field).
     * An invalid key is not saved; the field is cleared and an error is shown.
     */
    protected function validate_api_key($value, $expected_prefix, $swapped_prefix, $label)
    {
        $value = trim((string) $value);
        if ('' === $value || 0 === strpos($value, $expected_prefix)) {
            return $value;
        }
        if (0 === strpos($value, $swapped_prefix)) {
            /* translators: 1: key label 2: expected prefix */
            WC_Admin_Settings::add_error(sprintf(__('That looks like the wrong key type for the %1$s key. A valid key starts with %2$s. The field was not saved.', 'intasend-payment'), $label, $expected_prefix));
        } else {
            /* translators: 1: key label 2: expected prefix */
            WC_Admin_Settings::add_error(sprintf(__('The %1$s key is not valid. A valid key starts with %2$s. The field was not saved.', 'intasend-payment'), $label, $expected_prefix));
        }
        return '';
    }

    /**
     * Badge image shown at checkout, depending on the Trust Badges setting.
     */
    public function get_badge_url()
    {
        return INTASEND_WC_URL . 'assets/images/' . ($this->trust_badge ? 'badgeWithCardnMpesa.png' : 'badgeWithCardOnly.png');
    }

    /**
     * Show the banner and description in place of fields (classic checkout).
     */
    public function payment_fields()
    {
        $banner = $this->get_badge_url();
        echo '<div style="margin-bottom: 10px;"><img src="' . esc_url($banner) . '" alt="' . esc_attr__('IntaSend payment', 'intasend-payment') . '" style="max-height: 217px !important;"></div>';

        $description = $this->get_checkout_description();
        if ($description) {
            echo wpautop(wp_kses_post($description));
        }
    }

    /**
     * Description shown at checkout, including the test-mode notice.
     */
    public function get_checkout_description()
    {
        $description = (string) $this->description;
        if ($this->testmode) {
            $description .= "\n\n" . __('TEST MODE ENABLED. In test mode, you can use the test details listed in the <a href="https://developers.intasend.com/" target="_blank" rel="noopener noreferrer">documentation</a>.', 'intasend-payment');
        }
        return trim($description);
    }

    /**
     * Create an IntaSend checkout and redirect the customer to it.
     */
    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            wc_add_notice(__('Order not found.', 'intasend-payment'), 'error');
            return array('result' => 'failure');
        }

        if (!$this->testmode && !is_ssl()) {
            wc_add_notice(__('Failed to place order. SSL must be enabled to use IntaSend. Enable test mode instead if you are in development mode.', 'intasend-payment'), 'error');
            return array('result' => 'failure');
        }

        if (empty($this->public_key)) {
            wc_add_notice(__('This transaction cannot be processed. The IntaSend publishable key is not configured.', 'intasend-payment'), 'error');
            return array('result' => 'failure');
        }

        if ('inline' === $this->payment_type) {
            // Popup mode: the IntaSend window opens on the order-pay page (receipt_page).
            $order->add_order_note(__('Customer sent to the IntaSend payment popup.', 'intasend-payment'));
            return array(
                'result'   => 'success',
                'redirect' => $order->get_checkout_payment_url(true),
            );
        }

        $args = array_merge($this->get_customer_fields($order), array(
            'public_key'   => $this->public_key,
            'api_ref'      => (string) $order->get_id(),
            'amount'       => wc_format_decimal($order->get_total(), 2),
            'currency'     => $order->get_currency(),
            'redirect_url' => $this->get_return_url_for_intasend($order),
            'host'         => home_url(),
            'channel'      => 'WOOCOMMERCE',
        ));

        $response = wp_remote_post($this->api_url('/checkout/'), array(
            'headers' => array(
                'Content-Type'              => 'application/json; charset=utf-8',
                'X-IntaSend-Public-API-Key' => $this->public_key,
            ),
            'body'    => wp_json_encode($args),
            'timeout' => 30,
        ));

        if (is_wp_error($response)) {
            self::log('Checkout request failed for order ' . $order->get_id() . ': ' . $response->get_error_message(), 'error');
            wc_add_notice(__('Could not connect to IntaSend. Please try again.', 'intasend-payment'), 'error');
            return array('result' => 'failure');
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code < 200 || $code >= 300 || empty($body['url'])) {
            self::log('Checkout creation failed for order ' . $order->get_id() . ' (HTTP ' . $code . '): ' . wp_remote_retrieve_body($response), 'error');
            wc_add_notice(__('Problem experienced while starting your payment. Please try again or contact support.', 'intasend-payment'), 'error');
            return array('result' => 'failure');
        }

        if (!empty($body['id'])) {
            $order->update_meta_data(self::META_CHECKOUT_ID, sanitize_text_field($body['id']));
        }
        $order->add_order_note(__('Customer redirected to IntaSend checkout.', 'intasend-payment'));
        $order->save();

        // The order stays "pending payment" until IntaSend confirms it.
        return array(
            'result'   => 'success',
            'redirect' => esc_url_raw($body['url']),
        );
    }

    /**
     * Return URL handed to IntaSend. IntaSend only accepts a single query parameter
     * in redirect_url (no "&"), so the order is identified by its unguessable order key.
     */
    public function get_return_url_for_intasend(WC_Order $order)
    {
        return add_query_arg(self::RETURN_PARAM, $order->get_order_key(), home_url('/'));
    }

    /**
     * Customer details for the IntaSend checkout, with characters IntaSend rejects removed
     * (same rules as v1.0.3+).
     */
    public function get_customer_fields(WC_Order $order)
    {
        $clean = function ($value, $pattern = '/[^A-Za-z0-9 ]/') {
            return trim(preg_replace($pattern, '', (string) $value));
        };
        return array(
            'email'        => $order->get_billing_email(),
            'phone_number' => $clean($order->get_billing_phone(), '/[^+0-9 ]/'),
            'first_name'   => mb_substr($clean($order->get_billing_first_name()), 0, 45),
            'last_name'    => mb_substr($clean($order->get_billing_last_name()), 0, 45),
            'country'      => $clean($order->get_billing_country()),
            'city'         => $clean($order->get_billing_city()),
            'zipcode'      => $clean($order->get_billing_postcode()),
            'state'        => $clean($order->get_billing_state()),
            'address'      => $clean($order->get_billing_address_1()),
            'comment'      => $clean($order->get_customer_note(), '/[^-,A-Za-z0-9 ]/'),
        );
    }

    /**
     * Popup (inline) mode: order-pay page that opens the IntaSend payment window.
     *
     * On COMPLETE the browser goes to the normal return URL with the tracking id, where the
     * payment is verified against the status API. If the customer closes the page instead,
     * the webhook confirms the order.
     */
    public function receipt_page($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order || $order->is_paid()) {
            return;
        }

        $fields = $this->get_customer_fields($order);
        $return = $this->get_return_url_for_intasend($order);

        $data = array(
            'first_name'   => $fields['first_name'],
            'last_name'    => $fields['last_name'],
            'email'        => $fields['email'],
            'phone_number' => $fields['phone_number'],
            'country'      => $fields['country'],
            'city'         => $fields['city'],
            'zipcode'      => $fields['zipcode'],
            'state'        => $fields['state'],
            'address'      => $fields['address'],
            'api_ref'      => (string) $order->get_id(),
            'amount'       => wc_format_decimal($order->get_total(), 2),
            'currency'     => $order->get_currency(),
            'channel'      => 'WOOCOMMERCE',
            'host'         => home_url(),
            'redirect_url' => $return,
        );

        echo '<div class="intasend-pay"><p>' . esc_html__('Complete your payment in the IntaSend window. If it did not open, click the button below.', 'intasend-payment') . '</p>';
        echo '<button type="button" class="button alt intaSendPayButton"';
        foreach ($data as $key => $value) {
            echo ' data-' . esc_attr($key) . '="' . esc_attr($value) . '"';
        }
        echo '>' . esc_html__('Pay Now', 'intasend-payment') . '</button>';
        echo '<p class="intasend-pay-status" role="status" aria-live="polite"></p></div>';

        wp_enqueue_script('intasend-inline', INTASEND_WC_URL . 'assets/js/intasend-inline-min.js', array(), INTASEND_WC_VERSION, true);
        wp_add_inline_script('intasend-inline', 'window.intasendWC = ' . wp_json_encode(array(
            'publicAPIKey' => $this->public_key,
            'live'         => !$this->testmode,
            'returnUrl'    => $return,
            'failed'       => __('The payment was not completed. You can try again.', 'intasend-payment'),
            'processing'   => __('Payment in progress…', 'intasend-payment'),
        )) . ';', 'before');
        wp_enqueue_script('intasend-wc-popup', INTASEND_WC_URL . 'assets/js/popup.js', array('intasend-inline'), INTASEND_WC_VERSION, true);
    }

    /**
     * Customer returns from IntaSend checkout.
     */
    public function complete_callback()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- External redirect; state is verified against the IntaSend API.
        $order_key   = isset($_GET[self::RETURN_PARAM]) ? sanitize_text_field(wp_unslash($_GET[self::RETURN_PARAM])) : '';
        $invoice_id  = isset($_GET['tracking_id']) ? sanitize_text_field(wp_unslash($_GET['tracking_id'])) : '';
        $checkout_id = isset($_GET['checkout_id']) ? sanitize_text_field(wp_unslash($_GET['checkout_id'])) : '';

        if ('' !== $order_key) {
            $order_id = wc_get_order_id_by_order_key($order_key);
        } else {
            // Legacy (v1) return links: /wc-api/intasend/?ref_id=<order id>.
            $order_id = isset($_GET['ref_id']) ? absint($_GET['ref_id']) : 0;
        }
        // phpcs:enable

        if (empty($invoice_id) && isset($_GET['invoice_id'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $invoice_id = sanitize_text_field(wp_unslash($_GET['invoice_id'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        }

        $order = $order_id ? wc_get_order($order_id) : false;
        if (!$order || $order->get_payment_method() !== $this->id) {
            wc_add_notice(__('We could not find your order. Please contact support.', 'intasend-payment'), 'error');
            $this->redirect_and_exit(wc_get_cart_url());
        }

        if ($order_key && !hash_equals($order->get_order_key(), $order_key)) {
            wc_add_notice(__('Invalid order link. Please contact support.', 'intasend-payment'), 'error');
            $this->redirect_and_exit(wc_get_cart_url());
        }

        // Already confirmed (for example by the webhook).
        if ($order->is_paid()) {
            $this->empty_cart();
            $this->redirect_and_exit($this->get_return_url($order));
        }

        if (empty($invoice_id)) {
            $invoice_id = (string) $order->get_meta(self::META_INVOICE_ID);
        }
        if (empty($checkout_id)) {
            $checkout_id = (string) $order->get_meta(self::META_CHECKOUT_ID);
        }

        if (empty($invoice_id)) {
            // No invoice yet: the webhook will confirm the order.
            wc_add_notice(__('We are confirming your payment. You will receive an email once it is confirmed.', 'intasend-payment'), 'notice');
            $this->redirect_and_exit($this->get_return_url($order));
        }

        $result = $this->verify_and_update_order($order, $invoice_id, $checkout_id, 'redirect');

        if (is_wp_error($result)) {
            wc_add_notice(__('We are confirming your payment. You will receive an email once it is confirmed. If you were charged, please contact support.', 'intasend-payment'), 'notice');
            $this->redirect_and_exit($this->get_return_url($order));
        }

        switch ($result) {
            case 'COMPLETE':
                $this->empty_cart();
                $this->redirect_and_exit($this->get_return_url($order));
                break;

            case 'FAILED':
            case 'CANCELED':
                wc_add_notice(__('Your payment was not completed. Please try again.', 'intasend-payment'), 'error');
                $this->redirect_and_exit($order->get_checkout_payment_url());
                break;

            case 'MISMATCH':
                wc_add_notice(__('We could not validate your payment. Please contact support with your order number.', 'intasend-payment'), 'error');
                $this->redirect_and_exit($this->get_return_url($order));
                break;

            default:
                // PENDING / PROCESSING / RETRY / PARTIAL: the webhook will finish it.
                wc_add_notice(__('Your payment is being processed. You will receive an email once it is confirmed.', 'intasend-payment'), 'notice');
                $this->redirect_and_exit($this->get_return_url($order));
        }
    }

    /**
     * IntaSend collection_event webhook.
     *
     * The payload is only a hint about which invoice changed. The order is updated
     * only after the status API confirms the invoice using our API keys.
     */
    public function handle_webhook()
    {
        if ('POST' !== strtoupper($_SERVER['REQUEST_METHOD'] ?? '')) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            $this->webhook_response(405, 'Method not allowed');
        }

        $raw     = file_get_contents('php://input');
        $payload = json_decode((string) $raw, true);

        if (!is_array($payload)) {
            self::log('Webhook rejected: invalid JSON body.', 'warning');
            $this->webhook_response(400, 'Invalid payload');
        }

        // 1. Challenge check (shared secret configured in the IntaSend dashboard).
        $challenge = isset($payload['challenge']) ? (string) $payload['challenge'] : '';
        if ('' !== $this->webhook_challenge) {
            if (!hash_equals($this->webhook_challenge, $challenge)) {
                self::log('Webhook rejected: challenge mismatch.', 'warning');
                $this->webhook_response(401, 'Invalid challenge');
            }
        } else {
            self::log('Webhook received but no challenge is configured. Relying on status API verification only.', 'warning');
        }

        $topic = isset($payload['topic']) ? sanitize_text_field($payload['topic']) : '';
        if ('' !== $topic && 'collection_event' !== $topic) {
            // Not a collection event (e.g. payouts). Acknowledge and ignore.
            $this->webhook_response(200, 'Ignored topic');
        }

        $invoice_id = isset($payload['invoice_id']) ? sanitize_text_field($payload['invoice_id']) : '';
        $api_ref    = isset($payload['api_ref']) ? sanitize_text_field($payload['api_ref']) : '';

        if ('' === $invoice_id || '' === $api_ref) {
            self::log('Webhook ignored: missing invoice_id or api_ref.', 'warning');
            $this->webhook_response(200, 'Ignored');
        }

        $order = ctype_digit($api_ref) ? wc_get_order((int) $api_ref) : false;
        if (!$order || $order->get_payment_method() !== $this->id) {
            // May belong to another integration on the same IntaSend account.
            self::log('Webhook ignored: no IntaSend order for api_ref ' . $api_ref . '.', 'info');
            $this->webhook_response(200, 'Order not found');
        }

        // 2. Confirm with IntaSend using invoice_id + API keys before changing anything.
        $result = $this->verify_and_update_order($order, $invoice_id, '', 'webhook');

        if (is_wp_error($result)) {
            // Non-2xx so the event shows as failed in the dashboard and can be replayed.
            $this->webhook_response(503, 'Verification failed');
        }

        $this->webhook_response(200, 'OK');
    }

    /**
     * Ask IntaSend for the invoice status and update the order to match.
     *
     * @return string|WP_Error Verified state (COMPLETE, FAILED, PENDING, ...), 'MISMATCH', or WP_Error on API failure.
     */
    public function verify_and_update_order(WC_Order $order, $invoice_id, $checkout_id = '', $source = '')
    {
        $invoice = $this->fetch_invoice_status($invoice_id, $checkout_id);
        if (is_wp_error($invoice)) {
            self::log(sprintf('Status check failed for order %d, invoice %s (%s): %s', $order->get_id(), $invoice_id, $source, $invoice->get_error_message()), 'error');
            return $invoice;
        }

        $state       = strtoupper((string) ($invoice['state'] ?? ''));
        $api_ref     = (string) ($invoice['api_ref'] ?? '');
        $value       = (float) ($invoice['value'] ?? 0);
        $currency    = strtoupper((string) ($invoice['currency'] ?? ''));
        $provider    = sanitize_text_field((string) ($invoice['provider'] ?? ''));
        $verified_id = sanitize_text_field((string) ($invoice['invoice_id'] ?? $invoice['id'] ?? $invoice_id));

        // Serialize the redirect and the webhook so the order is only completed once.
        $lock = 'intasend_lock_' . $order->get_id();
        if (!$this->acquire_lock($lock)) {
            // The other path is handling this order right now.
            return $state;
        }

        try {
            // Reload to see changes made by a concurrent request.
            $order = wc_get_order($order->get_id());

            if ((string) $order->get_id() !== $api_ref) {
                $order->add_order_note(sprintf(
                    /* translators: 1: invoice id 2: api_ref */
                    __('IntaSend verification failed: invoice %1$s belongs to reference "%2$s", not this order.', 'intasend-payment'),
                    $verified_id,
                    $api_ref
                ));
                return 'MISMATCH';
            }

            $already_seen = $order->get_meta(self::META_INVOICE_ID) === $verified_id
                && $order->get_meta(self::META_STATE) === $state;

            $order->update_meta_data(self::META_INVOICE_ID, $verified_id);
            $order->update_meta_data(self::META_STATE, $state);
            $order->save();

            if ('COMPLETE' === $state) {
                if ($order->is_paid()) {
                    return $state;
                }

                $amount_ok   = abs($value - (float) $order->get_total()) < 0.01;
                $currency_ok = '' === $currency || $currency === strtoupper($order->get_currency());

                if (!$amount_ok || !$currency_ok) {
                    $order->update_status('on-hold', sprintf(
                        /* translators: 1: invoice id 2: paid amount 3: paid currency */
                        __('IntaSend invoice %1$s is complete but paid %2$s %3$s, which does not match the order total. Review before fulfilling.', 'intasend-payment'),
                        $verified_id,
                        wc_format_decimal($value, 2),
                        $currency
                    ));
                    return 'MISMATCH';
                }

                // payment_complete() sets the transaction id, moves the order to
                // processing/completed and reduces stock.
                $order->payment_complete($verified_id);
                $order->add_order_note(sprintf(
                    /* translators: 1: invoice id 2: provider 3: source */
                    __('IntaSend payment confirmed. Invoice #%1$s via %2$s (confirmed by %3$s).', 'intasend-payment'),
                    $verified_id,
                    $provider,
                    $source
                ));
                self::log(sprintf('Order %d paid. Invoice %s (%s).', $order->get_id(), $verified_id, $source));
                return $state;
            }

            if (in_array($state, array('FAILED', 'CANCELED'), true)) {
                if ($order->is_paid() || !$order->has_status(array('pending', 'on-hold'))) {
                    return $state;
                }

                $reason = sanitize_text_field((string) ($invoice['failed_reason'] ?? ''));
                $note   = sprintf(
                    /* translators: 1: invoice id 2: state 3: reason */
                    __('IntaSend invoice %1$s %2$s. %3$s', 'intasend-payment'),
                    $verified_id,
                    strtolower($state),
                    $reason
                );

                if ('redirect' === $source) {
                    // The customer has left the IntaSend checkout: mark the order failed
                    // so they can retry from the order-pay page.
                    $order->update_status('failed', $note);
                } elseif (!$already_seen) {
                    // Webhook: the customer may still be on the IntaSend checkout page
                    // retrying (e.g. M-Pesa failed, then card succeeds). Record the attempt
                    // but keep the order pending, so admins don't get "Failed order" emails
                    // for every attempt that is later retried. Unpaid orders are still
                    // cancelled by WooCommerce's hold-stock timeout.
                    $order->add_order_note($note . ' ' . __('Waiting for the customer to retry.', 'intasend-payment'));
                }
                return $state;
            }

            // PENDING, PROCESSING, RETRY, PARTIAL: nothing to change yet.
            return $state;
        } finally {
            $this->release_lock($lock);
        }
    }

    /**
     * POST /payment/status/ with the invoice_id, authenticated with the API keys.
     *
     * @return array|WP_Error The "invoice" object from the response.
     */
    protected function fetch_invoice_status($invoice_id, $checkout_id = '')
    {
        $headers = array('Content-Type' => 'application/json; charset=utf-8');

        if ('' !== $this->secret_key) {
            $headers['Authorization'] = 'Bearer ' . $this->secret_key;
        } elseif ('' !== $this->public_key) {
            $headers['X-IntaSend-Public-API-Key'] = $this->public_key;
        } else {
            return new WP_Error('intasend_no_keys', 'No IntaSend API keys configured.');
        }

        $body = array('invoice_id' => $invoice_id);
        if ('' !== $checkout_id) {
            $body['checkout_id'] = $checkout_id;
        }

        $response = wp_remote_post($this->api_url('/payment/status/'), array(
            'headers' => $headers,
            'body'    => wp_json_encode($body),
            'timeout' => 30,
        ));

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);

        if ($code < 200 || $code >= 300 || !is_array($data) || empty($data['invoice']) || !is_array($data['invoice'])) {
            return new WP_Error('intasend_status_error', 'Unexpected status response (HTTP ' . $code . ').');
        }

        return $data['invoice'];
    }

    protected function api_url($path)
    {
        $default = $this->testmode ? self::SANDBOX_API_BASE_URL : self::LIVE_API_BASE_URL;
        $base    = apply_filters('intasend_wc_api_base_url', $default, $this->testmode);
        return untrailingslashit($base) . $path;
    }

    /**
     * Lightweight lock using a unique option row (INSERT fails if it exists).
     */
    protected function acquire_lock($name)
    {
        if (add_option($name, time(), '', 'no')) {
            return true;
        }
        $since = (int) get_option($name);
        if ($since && (time() - $since) > 60) {
            // Stale lock from a crashed request.
            delete_option($name);
            return add_option($name, time(), '', 'no');
        }
        return false;
    }

    protected function release_lock($name)
    {
        delete_option($name);
    }

    protected function empty_cart()
    {
        if (function_exists('WC') && WC()->cart) {
            WC()->cart->empty_cart();
        }
    }

    protected function redirect_and_exit($url)
    {
        wp_safe_redirect($url);
        exit;
    }

    protected function webhook_response($status, $message)
    {
        wp_send_json(array('message' => $message), $status);
    }

    public static function log($message, $level = 'info')
    {
        $settings = get_option('woocommerce_intasend_settings', array());
        if ('error' !== $level && (empty($settings['debug']) || 'yes' !== $settings['debug'])) {
            return;
        }
        if (null === self::$logger) {
            self::$logger = wc_get_logger();
        }
        self::$logger->log($level, $message, array('source' => 'intasend'));
    }
}
