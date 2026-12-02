#!/bin/sh
# Send a fake collection_event webhook to the local site.
# Usage: docker/send-test-webhook.sh <order_id> <invoice_id> [state] [challenge] [url]
#
# The plugin does not trust this payload. It calls the IntaSend sandbox status API
# with <invoice_id> and your keys, so the order is only updated if that invoice
# really exists, is in that state and belongs to <order_id>.
set -e
ORDER_ID="${1:?order id required}"
INVOICE_ID="${2:?invoice id required}"
STATE="${3:-COMPLETE}"
CHALLENGE="${4:-${INTASEND_WEBHOOK_CHALLENGE:-}}"
URL="${5:-http://localhost:${WP_PORT:-8080}/wc-api/intasend_webhook/}"

curl -sS -i -X POST "$URL" -H 'Content-Type: application/json' -d @- <<JSON
{
  "invoice_id": "$INVOICE_ID",
  "state": "$STATE",
  "provider": "M-PESA",
  "charges": "0.30",
  "net_amount": "9.70",
  "currency": "KES",
  "value": "10.00",
  "account": "254712345678",
  "api_ref": "$ORDER_ID",
  "provider_ref": "TEST",
  "clearing_status": "CLEARING",
  "mpesa_reference": "TEST",
  "host": "127.0.0.1",
  "card_info": {"bin_country": null, "card_type": null},
  "splits": [],
  "retry_count": 0,
  "failed_reason": null,
  "failed_code": null,
  "failed_code_link": null,
  "created_at": "2026-12-02T10:15:02.114203+03:00",
  "updated_at": "2026-12-02T10:15:42.519204+03:00",
  "topic": "collection_event",
  "challenge": "$CHALLENGE"
}
JSON
echo
