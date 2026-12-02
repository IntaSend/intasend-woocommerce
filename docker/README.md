# Local test environment

WordPress (PHP 8.3) + latest WooCommerce + this plugin (mounted read-only from the repo root, so code edits apply immediately).

## Start

```sh
cd docker
cp .env.example .env        # fill in SITE_URL, sandbox keys and webhook challenge
docker compose up -d
docker compose run --rm wpcli   # installs WP + WooCommerce, configures the gateway (safe to re-run)
```

Re-run `docker compose run --rm wpcli` after changing `.env` to push new keys or challenge into the gateway settings.

Run any WP-CLI command:

```sh
docker compose run --rm --entrypoint wp wpcli <command>
```

## Webhooks need a public URL

IntaSend must reach `SITE_URL/wc-api/intasend_webhook/`.

- **Codespaces:** set `SITE_URL=https://<codespace>-8080.app.github.dev` and make port 8080 public
  (`gh codespace ports visibility 8080:public -c $CODESPACE_NAME`, or Ports tab → Port Visibility → Public).
- **Elsewhere:** use a tunnel (e.g. `cloudflared tunnel --url http://localhost:8080`) and set `SITE_URL` to it.

In the sandbox dashboard (https://sandbox.intasend.com), add a webhook for **Collection events** with that URL, and the same challenge as `INTASEND_WEBHOOK_CHALLENGE`.

## Test scenarios

1. **Normal flow:** buy the test product, pay in the sandbox, return to the store → order goes to *Processing*.
2. **Closed browser:** pay, then close the tab before the redirect → the webhook alone moves the order to *Processing*.
3. **Failed / cancelled payment:** the webhook adds a note and keeps the order *Pending payment* (the customer can retry on the same IntaSend page). If the customer returns to the store with a failed payment, the order goes to *Failed* and they can retry from the order's pay link.
4. **Forged webhook:** `./send-test-webhook.sh <order_id> FAKEINV COMPLETE <challenge>` → returns 503, order unchanged (status API does not confirm it).
5. **Wrong challenge:** `./send-test-webhook.sh <order_id> <invoice> COMPLETE wrong` → 401.
6. **Replay:** replay a real event from the dashboard (or the script with a real invoice id) → 200, order is not completed twice.

Logs: WooCommerce → Status → Logs → `intasend-*`, or
`docker compose exec wordpress sh -c 'tail -f wp-content/uploads/wc-logs/intasend-*.log'`.

## Automated tests

```sh
docker/tests/run.sh
```

- `tests/test-gateway.php`: in-process tests with the IntaSend API mocked, so no keys or network are needed. Covers checkout creation, status verification for every state, amount/currency/api_ref mismatches, duplicate webhooks, retries, API errors, live/sandbox URLs and the blocks integration. Fails on any WooCommerce "called incorrectly" or deprecation notice (e.g. direct order property access, issue #9).
- HTTP checks of the webhook and return endpoints, and a scan of `debug.log` for notices from plugin code.

## Reset

```sh
docker compose down -v
```
