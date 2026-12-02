<?php
/**
 * Integration tests for the IntaSend gateway. Runs inside WordPress via WP-CLI:
 *
 *   docker compose run --rm --entrypoint wp wpcli eval-file /tests/test-gateway.php
 *
 * IntaSend HTTP calls are mocked with pre_http_request, so no network or keys are needed.
 * Any _doing_it_wrong / deprecation notice (e.g. direct order property access, issue #9)
 * or PHP warning/notice raised from plugin code fails the run.
 */

if (!defined('ABSPATH')) {
    exit(1);
}

// ---------------------------------------------------------------- harness

$GLOBALS['t_pass'] = 0;
$GLOBALS['t_fail'] = array();
$GLOBALS['t_wrong'] = array();
$GLOBALS['t_http'] = array();
$GLOBALS['t_mock'] = null;

function t_assert($cond, $label)
{
    if ($cond) {
        $GLOBALS['t_pass']++;
        echo "  ok    $label\n";
    } else {
        $GLOBALS['t_fail'][] = $label;
        echo "  FAIL  $label\n";
    }
}

function t_section($name)
{
    echo "\n$name\n";
}

// WooCommerce/WordPress "called incorrectly" and deprecation notices.
foreach (array('doing_it_wrong_run', 'deprecated_function_run', 'deprecated_argument_run', 'deprecated_hook_run', 'deprecated_class_run', 'deprecated_file_run') as $hook) {
    add_action($hook, function () use ($hook) {
        $args = func_get_args();
        $GLOBALS['t_wrong'][] = $hook . ': ' . (is_string($args[0]) ? $args[0] : '') . ' ' . (isset($args[1]) && is_string($args[1]) ? $args[1] : '');
    }, 10, 3);
}

// PHP warnings/notices/deprecations from plugin files.
set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    if (false !== strpos($errfile, 'intasend-payment')) {
        $GLOBALS['t_wrong'][] = "PHP error $errno: $errstr in " . basename($errfile) . ":$errline";
    }
    return false;
});

// Mock IntaSend. $GLOBALS['t_mock'] = callable($url, $args) returning array('code' => int, 'body' => array) or WP_Error.
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (false === strpos($url, 'intasend.com')) {
        return $pre;
    }
    $GLOBALS['t_http'][] = array('url' => $url, 'args' => $args, 'body' => json_decode($args['body'] ?? '', true));
    $mock = $GLOBALS['t_mock'];
    $res  = $mock ? $mock($url, $args) : array('code' => 500, 'body' => array());
    if (is_wp_error($res)) {
        return $res;
    }
    return array(
        'headers'  => array(),
        'body'     => wp_json_encode($res['body']),
        'response' => array('code' => $res['code'], 'message' => ''),
        'cookies'  => array(),
        'filename' => null,
    );
}, 10, 3);

// No mail server in the container: pretend mail succeeds.
add_filter('pre_wp_mail', '__return_true');

function t_status_mock($invoice)
{
    return function ($url) use ($invoice) {
        if (false !== strpos($url, '/payment/status/')) {
            return array('code' => 200, 'body' => array('invoice' => $invoice, 'meta' => array()));
        }
        return array('code' => 404, 'body' => array());
    };
}

function t_invoice($order, $overrides = array())
{
    return array_merge(array(
        'invoice_id'    => 'INV' . $order->get_id(),
        'state'         => 'COMPLETE',
        'provider'      => 'M-PESA',
        'value'         => '10.00',
        'charges'       => '0.30',
        'net_amount'    => '9.70',
        'currency'      => 'KES',
        'api_ref'       => (string) $order->get_id(),
        'failed_reason' => null,
    ), $overrides);
}

function t_product()
{
    static $id = null;
    if (null === $id) {
        $p = new WC_Product_Simple();
        $p->set_name('IntaSend Test Stock Product');
        $p->set_regular_price('10');
        $p->set_manage_stock(true);
        $p->set_stock_quantity(100);
        $p->set_status('publish');
        $id = $p->save();
    }
    return wc_get_product($id);
}

function t_order()
{
    $o = wc_create_order();
    $o->add_product(t_product(), 1);
    $o->set_address(array(
        'first_name' => 'Jane',
        'last_name'  => 'Doe',
        'email'      => 'jane@example.com',
        'phone'      => '254712345678',
        'country'    => 'KE',
    ), 'billing');
    $o->set_payment_method('intasend');
    $o->set_currency('KES');
    $o->calculate_totals();
    $o->save();
    return wc_get_order($o->get_id());
}

function t_notes($order_id, $needle)
{
    return count(array_filter(wc_get_order_notes(array('order_id' => $order_id)), function ($n) use ($needle) {
        return false !== strpos($n->content, $needle);
    }));
}

function t_gateway($overrides = array())
{
    $g = new WC_IntaSend_Gateway();
    $g->testmode          = true;
    $g->public_key        = 'ISPubKey_test_unit';
    $g->secret_key        = 'ISSecretKey_test_unit';
    $g->webhook_challenge = 'challenge';
    foreach ($overrides as $k => $v) {
        $g->$k = $v;
    }
    return $g;
}

function t_reset()
{
    $GLOBALS['t_http'] = array();
    $GLOBALS['t_mock'] = null;
    if (function_exists('wc_clear_notices')) {
        wc_clear_notices();
    }
}

// Session/cart for wc_add_notice in CLI.
if (null === WC()->session) {
    WC()->session = new WC_Session_Handler();
    WC()->session->init();
}

echo 'HPOS enabled: ' . (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'yes' : 'no') . "\n";
echo 'WooCommerce ' . WC()->version . ', WordPress ' . get_bloginfo('version') . ', PHP ' . PHP_VERSION . "\n";

// ---------------------------------------------------------------- tests

t_section('process_payment: creates checkout');
t_reset();
$order = t_order();
$GLOBALS['t_mock'] = function ($url) {
    return array('code' => 201, 'body' => array('id' => 'chk_123', 'url' => 'https://sandbox.intasend.com/checkout/chk_123/express/'));
};
$res  = t_gateway()->process_payment($order->get_id());
$req  = $GLOBALS['t_http'][0] ?? array();
$body = $req['body'] ?? array();
$order = wc_get_order($order->get_id());
t_assert(($res['result'] ?? '') === 'success', 'returns success');
t_assert(($res['redirect'] ?? '') === 'https://sandbox.intasend.com/checkout/chk_123/express/', 'redirects to IntaSend checkout url');
t_assert(($req['url'] ?? '') === 'https://sandbox.intasend.com/api/v1/checkout/', 'test mode uses sandbox.intasend.com');
t_assert(($req['args']['headers']['X-IntaSend-Public-API-Key'] ?? '') === 'ISPubKey_test_unit', 'sends publishable key header');
t_assert(($body['amount'] ?? null) === '10.00' && ($body['currency'] ?? '') === 'KES', 'sends amount 10.00 KES');
t_assert(($body['api_ref'] ?? '') === (string) $order->get_id(), 'api_ref is the order id');
t_assert(isset($body['redirect_url']) && false === strpos($body['redirect_url'], '&'), 'redirect_url has a single query parameter (no "&")');
t_assert(isset($body['redirect_url']) && false !== strpos($body['redirect_url'], 'intasend_return=' . $order->get_order_key()), 'redirect_url carries the order key');
t_assert($order->get_meta('_intasend_checkout_id') === 'chk_123', 'stores checkout id');
t_assert($order->has_status('pending'), 'order stays pending');

t_section('process_payment: API errors');
t_reset();
$order = t_order();
$GLOBALS['t_mock'] = function () {
    return array('code' => 400, 'body' => array('type' => 'validation_error'));
};
$res = t_gateway()->process_payment($order->get_id());
t_assert(($res['result'] ?? '') === 'failure', 'HTTP 400 returns failure');
t_assert(wc_notice_count('error') > 0, 'HTTP 400 adds an error notice');
t_reset();
$GLOBALS['t_mock'] = function () {
    return new WP_Error('http_request_failed', 'timeout');
};
$res = t_gateway()->process_payment($order->get_id());
t_assert(($res['result'] ?? '') === 'failure', 'network error returns failure');
t_reset();
$res = t_gateway(array('public_key' => ''))->process_payment($order->get_id());
t_assert(($res['result'] ?? '') === 'failure' && empty($GLOBALS['t_http']), 'missing publishable key fails without calling API');

t_section('live mode URL');
t_reset();
$order = t_order();
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order, array('state' => 'PENDING')));
t_gateway(array('testmode' => false))->verify_and_update_order($order, 'INV' . $order->get_id());
t_assert(($GLOBALS['t_http'][0]['url'] ?? '') === 'https://api.intasend.com/api/v1/payment/status/', 'live mode uses api.intasend.com');

t_section('verify: COMPLETE');
t_reset();
$order = t_order();
$stock_before = t_product()->get_stock_quantity();
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order));
$state = t_gateway()->verify_and_update_order($order, 'INV' . $order->get_id(), '', 'webhook');
$req   = $GLOBALS['t_http'][0] ?? array();
$order = wc_get_order($order->get_id());
t_assert('COMPLETE' === $state, 'returns COMPLETE');
t_assert(($req['args']['headers']['Authorization'] ?? '') === 'Bearer ISSecretKey_test_unit', 'status check uses secret key (Bearer)');
t_assert(($req['body']['invoice_id'] ?? '') === 'INV' . $order->get_id(), 'status check sends invoice_id');
t_assert($order->is_paid() && $order->has_status('processing'), 'order is paid / processing');
t_assert($order->get_transaction_id() === 'INV' . $order->get_id(), 'transaction id is the invoice id');
t_assert(t_product()->get_stock_quantity() === $stock_before - 1, 'stock reduced exactly once');
t_assert(1 === t_notes($order->get_id(), 'IntaSend payment confirmed'), 'one confirmation note');

t_section('verify: COMPLETE replayed (webhook retry + redirect)');
t_reset();
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order));
t_gateway()->verify_and_update_order($order, 'INV' . $order->get_id(), '', 'webhook');
t_gateway()->verify_and_update_order($order, 'INV' . $order->get_id(), '', 'redirect');
$order = wc_get_order($order->get_id());
t_assert(t_product()->get_stock_quantity() === $stock_before - 1, 'stock not reduced again');
t_assert(1 === t_notes($order->get_id(), 'IntaSend payment confirmed'), 'still one confirmation note');

t_section('verify: COMPLETE with wrong amount');
t_reset();
$order = t_order();
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order, array('value' => '1.00')));
$state = t_gateway()->verify_and_update_order($order, 'INV' . $order->get_id());
$order = wc_get_order($order->get_id());
t_assert('MISMATCH' === $state, 'returns MISMATCH');
t_assert(!$order->is_paid() && $order->has_status('on-hold'), 'order on hold, not paid');

t_section('verify: COMPLETE with wrong currency');
t_reset();
$order = t_order();
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order, array('currency' => 'USD')));
$state = t_gateway()->verify_and_update_order($order, 'INV' . $order->get_id());
$order = wc_get_order($order->get_id());
t_assert('MISMATCH' === $state && $order->has_status('on-hold') && !$order->is_paid(), 'on hold, not paid');

t_section('verify: invoice belongs to another order (api_ref)');
t_reset();
$order = t_order();
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order, array('api_ref' => '999999')));
$state = t_gateway()->verify_and_update_order($order, 'INVX');
$order = wc_get_order($order->get_id());
t_assert('MISMATCH' === $state && $order->has_status('pending') && !$order->is_paid(), 'rejected, order still pending');

t_section('verify: FAILED via webhook (customer may retry)');
t_reset();
$order = t_order();
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order, array('state' => 'FAILED', 'failed_reason' => 'Insufficient funds')));
t_gateway()->verify_and_update_order($order, 'INV' . $order->get_id(), '', 'webhook');
t_gateway()->verify_and_update_order($order, 'INV' . $order->get_id(), '', 'webhook');
$order = wc_get_order($order->get_id());
t_assert($order->has_status('pending'), 'order stays pending');
t_assert(1 === t_notes($order->get_id(), 'Insufficient funds'), 'one note with the reason (deduplicated)');

t_section('verify: FAILED then COMPLETE retry');
t_reset();
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order, array('invoice_id' => 'INV2-' . $order->get_id())));
t_gateway()->verify_and_update_order($order, 'INV2-' . $order->get_id(), '', 'webhook');
$order = wc_get_order($order->get_id());
t_assert($order->is_paid() && $order->get_transaction_id() === 'INV2-' . $order->get_id(), 'paid by the retried invoice');

t_section('verify: FAILED on redirect');
t_reset();
$order = t_order();
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order, array('state' => 'CANCELED')));
$state = t_gateway()->verify_and_update_order($order, 'INV' . $order->get_id(), '', 'redirect');
$order = wc_get_order($order->get_id());
t_assert('CANCELED' === $state && $order->has_status('failed'), 'order marked failed so the customer can pay again');

t_section('verify: late FAILED does not undo a paid order');
t_reset();
$order = t_order();
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order));
t_gateway()->verify_and_update_order($order, 'INV' . $order->get_id(), '', 'webhook');
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order, array('invoice_id' => 'OLD', 'state' => 'FAILED')));
t_gateway()->verify_and_update_order($order, 'OLD', '', 'redirect');
$order = wc_get_order($order->get_id());
t_assert($order->is_paid() && $order->has_status('processing'), 'still processing');

t_section('verify: PENDING / PROCESSING');
foreach (array('PENDING', 'PROCESSING', 'RETRY') as $st) {
    t_reset();
    $order = t_order();
    $GLOBALS['t_mock'] = t_status_mock(t_invoice($order, array('state' => $st)));
    $state = t_gateway()->verify_and_update_order($order, 'INV' . $order->get_id());
    $order = wc_get_order($order->get_id());
    t_assert($st === $state && $order->has_status('pending'), "$st leaves order pending");
}

t_section('verify: status API errors');
t_reset();
$order = t_order();
$GLOBALS['t_mock'] = function () {
    return array('code' => 500, 'body' => array('detail' => 'error'));
};
$state = t_gateway()->verify_and_update_order($order, 'INV' . $order->get_id());
t_assert(is_wp_error($state) && wc_get_order($order->get_id())->has_status('pending'), 'HTTP 500 returns WP_Error, order unchanged');
t_reset();
$GLOBALS['t_mock'] = function () {
    return new WP_Error('http_request_failed', 'timeout');
};
t_assert(is_wp_error(t_gateway()->verify_and_update_order($order, 'X')), 'network error returns WP_Error');

t_section('verify: publishable key fallback when no secret key');
t_reset();
$order = t_order();
$GLOBALS['t_mock'] = t_status_mock(t_invoice($order, array('state' => 'PENDING')));
t_gateway(array('secret_key' => ''))->verify_and_update_order($order, 'INV' . $order->get_id());
$h = $GLOBALS['t_http'][0]['args']['headers'] ?? array();
t_assert(!isset($h['Authorization']) && ($h['X-IntaSend-Public-API-Key'] ?? '') === 'ISPubKey_test_unit', 'uses X-IntaSend-Public-API-Key');

t_section('blocks integration');
if (class_exists('WC_IntaSend_Blocks')) {
    $blocks = new WC_IntaSend_Blocks();
    $blocks->initialize();
    $data = $blocks->get_payment_method_data();
    t_assert(!empty($data['title']) && isset($data['description']), 'payment method data has title and description');
    t_assert(in_array('wc-intasend-blocks', $blocks->get_payment_method_script_handles(), true), 'registers blocks script');
} else {
    t_assert(false, 'WC_IntaSend_Blocks loaded');
}

t_section('gateway UI');
ob_start();
t_gateway()->payment_fields();
t_gateway()->payment_fields();
$html = ob_get_clean();
t_assert(2 === substr_count($html, 'TEST MODE ENABLED'), 'test-mode notice is not duplicated across renders');

t_section('ported from 1.0.20: popup (inline) payment option');
t_reset();
$order = t_order();
$g = t_gateway(array('payment_type' => 'inline'));
$res = $g->process_payment($order->get_id());
t_assert(($res['result'] ?? '') === 'success' && ($res['redirect'] ?? '') === wc_get_order($order->get_id())->get_checkout_payment_url(true), 'popup mode sends customer to the order-pay page');
t_assert(empty($GLOBALS['t_http']), 'popup mode does not create a hosted checkout');
ob_start();
$g->receipt_page($order->get_id());
$html = ob_get_clean();
t_assert(1 === substr_count($html, 'intaSendPayButton'), 'order-pay page renders one IntaSend pay button');
t_assert(false !== strpos($html, 'data-api_ref="' . $order->get_id() . '"') && false !== strpos($html, 'data-amount="10.00"') && false !== strpos($html, 'data-currency="KES"'), 'button carries api_ref, amount and currency');
t_assert(false !== strpos($html, 'data-redirect_url="' . esc_attr($g->get_return_url_for_intasend($order)) . '"'), 'button carries the single-parameter return url');
t_assert(wp_script_is('intasend-inline', 'enqueued') && wp_script_is('intasend-wc-popup', 'enqueued'), 'inline SDK and popup script are enqueued');
$inline = implode('', (array) wp_scripts()->get_data('intasend-inline', 'before'));
t_assert(false !== strpos($inline, '"publicAPIKey":"ISPubKey_test_unit"') && false !== strpos($inline, '"live":false'), 'SDK configured with publishable key and sandbox mode');
t_assert(false === strpos($html . $inline, 'ISSecretKey'), 'secret key never reaches the page');
$paid = t_order();
$paid->payment_complete('X');
ob_start();
$g->receipt_page($paid->get_id());
t_assert('' === ob_get_clean(), 'no pay button for an already paid order');
$GLOBALS['t_mock'] = function () {
    return array('code' => 201, 'body' => array('id' => 'c', 'url' => 'https://sandbox.intasend.com/checkout/c/express/'));
};
$res = t_gateway(array('payment_type' => 'redirect'))->process_payment(t_order()->get_id());
t_assert(false !== strpos($res['redirect'] ?? '', 'sandbox.intasend.com/checkout/'), 'redirect mode still uses the hosted checkout');

t_section('ported from 1.0.20: settings carried over from existing installs');
$saved = get_option('woocommerce_intasend_settings', array());
update_option('woocommerce_intasend_settings', array_merge($saved, array('payment_type' => 'inline', 'trust_badge' => 'no')));
$g = new WC_IntaSend_Gateway();
t_assert('inline' === $g->payment_type && false === $g->trust_badge, '1.0.20 payment_type and trust_badge values are read');
update_option('woocommerce_intasend_settings', array_merge($saved, array('payment_type' => '')));
$g = new WC_IntaSend_Gateway();
t_assert('redirect' === $g->payment_type, 'empty payment_type ("Select" in 1.0.20) falls back to redirect');
update_option('woocommerce_intasend_settings', $saved);

t_section('ported from 1.0.20: trust badge');
t_assert(false !== strpos(t_gateway(array('trust_badge' => true))->get_badge_url(), 'badgeWithCardnMpesa.png'), 'on: M-Pesa + card badge');
t_assert(false !== strpos(t_gateway(array('trust_badge' => false))->get_badge_url(), 'badgeWithCardOnly.png'), 'off: card-only badge');
foreach (array('badgeWithCardnMpesa.png', 'badgeWithCardOnly.png', 'intasend-icon-20x27.png') as $img) {
    t_assert(file_exists(INTASEND_WC_PATH . 'assets/images/' . $img), "image $img is shipped");
}

t_section('ported from 1.0.20: API key validation');
include_once WC()->plugin_path() . '/includes/admin/class-wc-admin-settings.php';
$g = t_gateway();
$cases = array(
    array('validate_test_public_key_field', 'ISPubKey_test_abc', 'ISPubKey_test_abc', 'valid test publishable key is kept'),
    array('validate_test_public_key_field', 'ISSecretKey_test_abc', '', 'secret key in publishable field is rejected'),
    array('validate_test_public_key_field', 'garbage', '', 'malformed test key is rejected'),
    array('validate_live_public_key_field', 'ISPubKey_test_abc', '', 'test key in live field is rejected'),
    array('validate_live_public_key_field', ' ISPubKey_live_abc ', 'ISPubKey_live_abc', 'valid live key is kept (trimmed)'),
    array('validate_test_secret_key_field', 'ISPubKey_test_abc', '', 'publishable key in secret field is rejected'),
    array('validate_live_secret_key_field', 'ISSecretKey_live_abc', 'ISSecretKey_live_abc', 'valid live secret key is kept'),
    array('validate_test_public_key_field', '', '', 'empty key is allowed'),
);
foreach ($cases as $c) {
    t_assert($c[2] === $g->{$c[0]}('k', $c[1]), $c[3]);
}

t_section('ported from 1.0.20: special characters removed from customer fields');
$o = t_order();
$o->set_billing_first_name('Jane<script>');
$o->set_billing_last_name("O'Brien-Smith");
$o->set_billing_phone('+254 (712) 345-678');
$o->set_billing_address_1('12 Main St., Apt #4');
$o->set_customer_note('Leave at door, thanks!');
$o->save();
$f = t_gateway()->get_customer_fields($o);
t_assert('Janescript' === $f['first_name'] && 'OBrienSmith' === $f['last_name'], 'names stripped to letters/digits/spaces');
t_assert('+254 712 345678' === $f['phone_number'], 'phone keeps + digits and spaces');
t_assert('12 Main St Apt 4' === $f['address'], 'address stripped');
t_assert('Leave at door, thanks' === $f['comment'], 'note keeps commas and hyphens');

// ---------------------------------------------------------------- result

t_section('notices');
$wrong = array_unique($GLOBALS['t_wrong']);
t_assert(empty($wrong), 'no _doing_it_wrong / deprecated / PHP notices from plugin code (issue #9)');
foreach ($wrong as $w) {
    echo "        $w\n";
}

restore_error_handler();
$failed = count($GLOBALS['t_fail']);
echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $failed . " failed\n";
if ($failed) {
    exit(1);
}
