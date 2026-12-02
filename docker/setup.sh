#!/bin/sh
# One-time (idempotent) WordPress + WooCommerce + IntaSend setup. Run via:
#   docker compose run --rm wpcli sh /setup.sh
set -e
cd /var/www/html

SITE_URL="${SITE_URL:-http://localhost:8080}"

echo "Waiting for WordPress files..."
i=0; until [ -f wp-config.php ]; do i=$((i+1)); [ $i -gt 60 ] && { echo "wp-config.php not found"; exit 1; }; sleep 2; done

if ! wp core is-installed 2>/dev/null; then
  ADMIN_PASSWORD="${WP_ADMIN_PASSWORD:-$(head -c 18 /dev/urandom | base64 | tr -d '/+=')}"
  wp core install --url="$SITE_URL" --title="IntaSend Test Store" \
    --admin_user=admin --admin_password="$ADMIN_PASSWORD" --admin_email=admin@example.com --skip-email
  echo "Admin password: $ADMIN_PASSWORD   (save it; it is only printed once)"
fi

wp option update home "$SITE_URL"
wp option update siteurl "$SITE_URL"
wp rewrite structure '/%postname%/' --hard

wp plugin is-installed woocommerce || wp plugin install woocommerce
# Activate both in one command. On a fresh install, WooCommerce's first-run setup can end
# the next few WP-CLI commands early with no output and exit code 0, so a plugin activated
# in a separate command can silently stay inactive.
wp plugin activate woocommerce intasend-payment || true

# Verify from command output (a command cut short prints nothing), retrying if needed.
is_active() { wp plugin list --status=active --field=name 2>/dev/null | grep -qx "$1"; }
n=0
until is_active woocommerce && is_active intasend-payment; do
  n=$((n+1))
  if [ $n -gt 5 ]; then
    echo "ERROR: WooCommerce and intasend-payment could not both be activated."
    echo "Check that the repo is mounted at wp-content/plugins/intasend-payment and readable by uid 33:"
    ls -ld /var/www/html/wp-content/plugins/intasend-payment
    wp plugin list
    exit 1
  fi
  sleep 2
  wp plugin activate woocommerce intasend-payment || true
done
echo "Active plugins: $(wp plugin list --status=active --field=name | tr '\n' ' ')"

# Store basics: Kenya / KES, no onboarding wizard.
wp option update woocommerce_default_country "KE"
wp option update woocommerce_currency "KES"
wp option update woocommerce_onboarding_profile '{"skipped":true}' --format=json
wp option update woocommerce_coming_soon "no"
wp wc tool run install_pages --user=admin >/dev/null 2>&1 || true

# Gateway settings (test mode).
wp option update woocommerce_intasend_settings "$(cat <<JSON
{
  "enabled": "yes",
  "title": "Pay with IntaSend",
  "description": "Secure mobile and card payments.",
  "testmode": "yes",
  "test_public_key": "${INTASEND_TEST_PUBLIC_KEY}",
  "test_secret_key": "${INTASEND_TEST_SECRET_KEY}",
  "live_public_key": "",
  "live_secret_key": "",
  "webhook_challenge": "${INTASEND_WEBHOOK_CHALLENGE}",
  "debug": "yes"
}
JSON
)" --format=json

# A cheap test product.
if [ -z "$(wp post list --post_type=product --name=test-product --field=ID)" ]; then
  wp wc product create --user=admin --name="Test Product" --slug=test-product \
    --type=simple --regular_price=10 --status=publish >/dev/null
fi

PRODUCT_ID=$(wp post list --post_type=product --name=test-product --field=ID)
echo ""
echo "Done."
echo "  Store:        $SITE_URL/?p=$PRODUCT_ID"
echo "  Admin:        $SITE_URL/wp-admin  (user: admin)"
echo "  Webhook URL:  $SITE_URL/wc-api/intasend_webhook/"
echo "  Logs:         WooCommerce > Status > Logs (source: intasend)"
