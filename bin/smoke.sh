#!/usr/bin/env bash
set -u
BASE="${1:-http://localhost:8000}"
JSON=(-H 'Content-Type: application/json' -H 'Accept: application/json')
pass=0; fail=0

check() { # check "label" "expected" "actual"
  if [ "$2" = "$3" ]; then echo "PASS  $1"; pass=$((pass+1));
  else echo "FAIL  $1 — expected [$2] got [$3]"; fail=$((fail+1)); fi
}

# Issue exactly ONE request and capture body + status together, so that
# checking the status never re-fires (and re-mutates) the request.
req() { # req [curl-args...]
  local out
  out="$(curl -s -w $'\n%{http_code}' "$@")"
  REPLY_CODE="${out##*$'\n'}"
  REPLY_BODY="${out%$'\n'*}"
}

echo "Smoke testing $BASE"

req -X POST "$BASE/reset"
check "1 reset status" 200 "$REPLY_CODE"
check "1 reset body"   OK  "$REPLY_BODY"

req "${JSON[@]}" "$BASE/balance?account_id=1234"
check "2 balance 1234 status" 404 "$REPLY_CODE"
check "2 balance 1234 body"   0   "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"deposit","destination":"100","amount":10}'
check "3 deposit status" 201 "$REPLY_CODE"
check "3 deposit body" '{"destination":{"id":"100","balance":10}}' "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"deposit","destination":"100","amount":10}'
check "4 deposit status" 201 "$REPLY_CODE"
check "4 deposit body" '{"destination":{"id":"100","balance":20}}' "$REPLY_BODY"

req "${JSON[@]}" "$BASE/balance?account_id=100"
check "5 balance 100 status" 200 "$REPLY_CODE"
check "5 balance 100 body"   20  "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"withdraw","origin":"200","amount":10}'
check "6 withdraw 200 status" 404 "$REPLY_CODE"
check "6 withdraw 200 body"   0   "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"withdraw","origin":"100","amount":5}'
check "7 withdraw status" 201 "$REPLY_CODE"
check "7 withdraw body" '{"origin":{"id":"100","balance":15}}' "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"transfer","origin":"100","amount":15,"destination":"300"}'
check "8 transfer status" 201 "$REPLY_CODE"
check "8 transfer body" '{"origin":{"id":"100","balance":0},"destination":{"id":"300","balance":15}}' "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"transfer","origin":"200","amount":15,"destination":"300"}'
check "9 transfer missing status" 404 "$REPLY_CODE"
check "9 transfer missing body"   0   "$REPLY_BODY"

echo "----"; echo "PASS=$pass FAIL=$fail"
[ "$fail" -eq 0 ]
