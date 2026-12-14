#!/usr/bin/env bash
# A2A (Agent2Agent) endpoint smoke test: agent card, auth (401), SendMessage, GetTask, retries,
# input-required, CancelTask and JSON-RPC errors.
#
# Uses the "sandbox" partner key: orders are created with SMS and Google Calendar suppressed, and
# the final CancelTask cancels the sandbox order, so this is safe against production.
#
#   scripts/test_a2a.sh                                  # https://console.futurelimo.website
#   BASE=http://127.0.0.1:8000 scripts/test_a2a.sh       # straight to the httpd container
#   A2A_KEY=... scripts/test_a2a.sh                      # otherwise read from api/.env (sandbox:...)
set -euo pipefail

BASE="${BASE:-https://console.futurelimo.website}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if [[ -z "${A2A_KEY:-}" ]]; then
  A2A_KEY="$(grep -E '^A2A_API_KEYS=' "$ROOT/api/.env" | head -1 | cut -d= -f2- | tr ',' '\n' | sed -n 's/^sandbox://p' | head -1)"
fi
[[ -n "$A2A_KEY" ]] || { echo "No sandbox key: set A2A_KEY or add sandbox:<key> to A2A_API_KEYS in api/.env" >&2; exit 2; }
command -v jq >/dev/null || { echo "jq is required" >&2; exit 2; }

PASS=0; FAIL=0
ok()   { echo "  PASS  $1"; PASS=$((PASS+1)); }
bad()  { echo "  FAIL  $1"; echo "        $2" | head -c 600; echo; FAIL=$((FAIL+1)); }
check() { # name, jq expression that must be true, json
  if echo "$3" | jq -e "$2" >/dev/null 2>&1; then ok "$1"; else bad "$1" "$3"; fi
}
rpc() { # method, params-json [key]
  curl -sS -X POST "$BASE/api/a2a" \
    -H 'Content-Type: application/json' -H 'A2A-Version: 1.0' \
    -H "X-A2A-API-Key: ${3:-$A2A_KEY}" \
    -d "$(jq -nc --arg m "$1" --argjson p "$2" '{jsonrpc:"2.0", id:"t-\(now)", method:$m, params:$p}')"
}
uuid() { cat /proc/sys/kernel/random/uuid; }

echo "A2A smoke test against $BASE"

echo "1. Agent card"
HDRS="$(mktemp)"
CARD="$(curl -sS -D "$HDRS" "$BASE/.well-known/agent-card.json")"
grep -qi '^content-type: application/json' "$HDRS" && ok "Content-Type is application/json" || bad "Content-Type is application/json" "$(cat "$HDRS")"
grep -qi '^access-control-allow-origin: \*' "$HDRS" && ok "CORS Access-Control-Allow-Origin: *" || bad "CORS header" "$(cat "$HDRS")"
rm -f "$HDRS"
check "card declares JSONRPC 1.0 at /api/a2a" '.supportedInterfaces[0] | .protocolBinding=="JSONRPC" and .protocolVersion=="1.0" and (.url|endswith("/api/a2a"))' "$CARD"
check "card declares X-A2A-API-Key header scheme" '.securitySchemes[].apiKeySecurityScheme | .location=="header" and .name=="X-A2A-API-Key"' "$CARD"
check "card has skill request_trip_quote" '[.skills[].id] | index("request_trip_quote") != null' "$CARD"

echo "2. Authentication"
CODE="$(curl -sS -o /dev/null -w '%{http_code}' -X POST "$BASE/api/a2a" -H 'Content-Type: application/json' -H 'X-A2A-API-Key: not-a-real-key-000000000000000' -d '{"jsonrpc":"2.0","id":1,"method":"GetTask","params":{"id":"x"}}')"
[[ "$CODE" == 401 ]] && ok "invalid key → 401" || bad "invalid key → 401" "got HTTP $CODE"
CODE="$(curl -sS -o /dev/null -w '%{http_code}' -X POST "$BASE/api/a2a" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"GetTask","params":{"id":"x"}}')"
[[ "$CODE" == 401 ]] && ok "missing key → 401" || bad "missing key → 401" "got HTTP $CODE"

echo "3. SendMessage (DataPart)"
PICKUP="$(date -u -d '+3 days 15:30' +%Y-%m-%dT%H:%M:00Z)"
MSG_ID="$(uuid)"
PARAMS="$(jq -nc --arg mid "$MSG_ID" --arg at "$PICKUP" '{message:{messageId:$mid, role:"ROLE_USER", parts:[{data:{
  pickup_location:"EWR", dropoff_location:"The Plaza Hotel, 768 5th Ave, New York, NY", pickup_datetime:$at,
  passenger_count:2, luggage_count:2, vehicle_preference:"Sedan", contact_phone:"+12125550100",
  contact_email:"a2a-sandbox@example.com", passenger_name:"A2A Sandbox Test"}}]}}')"
SEND="$(rpc SendMessage "$PARAMS")"
check "result.task in TASK_STATE_SUBMITTED" '.result.task.status.state=="TASK_STATE_SUBMITTED"' "$SEND"
check "status message mentions dispatch + quote" '.result.task.status.message.parts[0].text | test("dispatch.*quote")' "$SEND"
TASK_ID="$(echo "$SEND" | jq -r '.result.task.id // empty')"
echo "        task $TASK_ID  ref $(echo "$SEND" | jq -r '.result.task.metadata.futureLimo.reference // "-"')"

echo "4. Retry with the same messageId returns the same task (no duplicate order)"
RETRY="$(rpc SendMessage "$PARAMS")"
check "same task id" ".result.task.id==\"$TASK_ID\"" "$RETRY"

echo "5. GetTask"
GET="$(rpc GetTask "$(jq -nc --arg id "$TASK_ID" '{id:$id}')")"
check "GetTask returns the task" ".result.id==\"$TASK_ID\" and (.result.status.state|test(\"SUBMITTED|WORKING\"))" "$GET"
LEGACY="$(rpc tasks/get "$(jq -nc --arg id "$TASK_ID" '{id:$id}')")"
check "v0.3 tasks/get returns kind=task, lowercase state" '.result.kind=="task" and .result.status.state=="submitted"' "$LEGACY"

echo "6. Incomplete TextPart → input-required"
SPARSE="$(rpc SendMessage "$(jq -nc --arg mid "$(uuid)" '{message:{messageId:$mid, role:"ROLE_USER", parts:[{text:"Need a car tomorrow for 2 people"}]}}')")"
check "TASK_STATE_INPUT_REQUIRED listing missing fields" '.result.task.status.state=="TASK_STATE_INPUT_REQUIRED" and (.result.task.status.message.parts[0].text|test("pickup_location"))' "$SPARSE"

echo "7. JSON-RPC errors"
check "unknown task → -32001" '.error.code==-32001' "$(rpc GetTask '{"id":"00000000-0000-4000-8000-000000000000"}')"
check "unknown method → -32601" '.error.code==-32601' "$(rpc DoSomething '{}')"
check "missing parts → -32602" '.error.code==-32602' "$(rpc SendMessage '{"message":{"messageId":"x"}}')"

echo "8. CancelTask"
CANCEL="$(rpc CancelTask "$(jq -nc --arg id "$TASK_ID" '{id:$id}')")"
check "TASK_STATE_CANCELED" '.result.status.state=="TASK_STATE_CANCELED"' "$CANCEL"
check "second cancel → -32002 not cancelable" '.error.code==-32002' "$(rpc CancelTask "$(jq -nc --arg id "$TASK_ID" '{id:$id}')")"

echo
echo "Passed $PASS, failed $FAIL"
[[ $FAIL -eq 0 ]]
