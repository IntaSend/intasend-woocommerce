#!/bin/sh
# Run all plugin tests against the local Docker stack (docker compose up -d first).
#   docker/tests/run.sh
set -u
cd "$(dirname "$0")/.."
BASE="http://localhost:${WP_PORT:-8080}"
FAIL=0

echo "== In-process tests (IntaSend API mocked) =="
docker compose run --rm -T --entrypoint wp wpcli eval-file /tests/test-gateway.php 2>/dev/null || FAIL=1

echo ""
echo "== HTTP endpoint tests =="
check() { # label expected_code actual_code
  if [ "$2" = "$3" ]; then echo "  ok    $1 ($3)"; else echo "  FAIL  $1 (expected $2, got $3)"; FAIL=1; fi
}
W="$BASE/wc-api/intasend_webhook/"
check "webhook GET rejected"            405 "$(curl -s -o /dev/null -w '%{http_code}' "$W")"
check "webhook invalid JSON"            400 "$(curl -s -o /dev/null -w '%{http_code}' -X POST "$W" -d 'nope')"
check "webhook wrong challenge"         401 "$(curl -s -o /dev/null -w '%{http_code}' -X POST "$W" -H 'Content-Type: application/json' -d '{"challenge":"definitely-wrong","topic":"collection_event","invoice_id":"X","api_ref":"1"}')"
check "webhook plain-permalink URL"     401 "$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/?wc-api=intasend_webhook" -H 'Content-Type: application/json' -d '{"challenge":"definitely-wrong"}')"
check "return link, unknown order key"  302 "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/?intasend_return=wc_order_doesnotexist")"
check "legacy ref_id link"              302 "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/wc-api/intasend/?ref_id=999999")"

echo ""
echo "== PHP notices in debug.log from plugin code =="
LOG=$(docker compose exec -T wordpress sh -c 'cat wp-content/debug.log 2>/dev/null' | grep -i "intasend\|called incorrectly\|properties should not be accessed" || true)
if [ -n "$LOG" ]; then echo "  FAIL  debug.log:"; echo "$LOG" | tail -20; FAIL=1; else echo "  ok    none"; fi

echo ""
[ $FAIL -eq 0 ] && echo "ALL TESTS PASSED" || echo "TESTS FAILED"
exit $FAIL
