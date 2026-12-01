#!/bin/bash
# Sends a v2 event signed with the throwaway key in tests/keys, like NoncePay would.
# tests/event.sh <order_id> <type> <payment_id> <amount> [event_id]
# Env: ADDRESS_ID, ASSET, NETWORK, FORWARDED (amount_forwarded), TOKEN override the order's values;
# STALE=1 signs a timestamp 10 minutes old, WRONG_KEY=1 signs with another key, TAMPER=1 changes the amount after
# signing, RESERIALIZE=1 re-encodes the JSON after signing, NO_SIG=1 leaves the signature header out,
# REPEAT=n sends the same signed request n times in parallel.
set -e
cd "$(dirname "$0")"
ORDER=$1; TYPE=$2; PAY=$3; AMOUNT=$4; EVT=${5:-evt_$(openssl rand -hex 8)}
read -r CB ADDR_ID TICKER <<<"$(./wp.sh eval "\$o=wc_get_order($ORDER); echo add_query_arg(['order'=>$ORDER,'ticker'=>str_replace('/','_',\$o->get_meta('_noncepay_ticker')),'token'=>\$o->get_meta('_noncepay_token')], rest_url('noncepay/v1/callback')),' ',\$o->get_meta('_noncepay_address_id') ?: '-',' ',\$o->get_meta('_noncepay_ticker');")"
read -r PAIR_ASSET PAIR_NETWORK <<<"$(./wp.sh eval "echo implode(' ', NoncePay_Coins::pair('$TICKER'));")"
if [ -n "$TOKEN" ]; then CB=$(echo "$CB" | sed "s/token=[^&]*/token=$TOKEN/"); fi
BODY=$(TYPE=$TYPE PAY=$PAY AMOUNT=$AMOUNT EVT=$EVT ADDR=${ADDRESS_ID:-$ADDR_ID} ASSET=${ASSET:-$PAIR_ASSET} NET=${NETWORK:-$PAIR_NETWORK} FWD=${FORWARDED:-$AMOUNT} python3 -c '
import json,os
e=os.environ; fwd=e["TYPE"]=="payment.forwarded"
print(json.dumps({"object":"event","id":e["EVT"],"type":e["TYPE"],"created_at":"2026-12-01T14:06:41Z","data":{
 "object":"payment","id":e["PAY"],"address_id":e["ADDR"],"checkout_id":None,
 "status":{"payment.detected":"detected","payment.forwarded":"forwarded"}.get(e["TYPE"],"below_minimum"),
 "asset":e["ASSET"],"network":e["NET"],"amount":e["AMOUNT"],"fee":"0.01" if fwd else None,"network_fee":"0.02" if fwd else None,
 "amount_forwarded":e["FWD"] if fwd else None,"tx_hash":"in"+e["PAY"][4:],"forward_tx_hashes":["out"+e["PAY"][4:]] if fwd else [],
 "metadata":{"order_id":"x"}}}, separators=(",",":")))')
T=$(date +%s); [ -n "$STALE" ] && T=$((T - 600))
KEY=keys/private.pem
if [ -n "$WRONG_KEY" ]; then KEY=$(mktemp); openssl genrsa -out "$KEY" 2048 2>/dev/null; fi
SIG=$(printf '%s' "$T.$BODY" | openssl dgst -sha256 -sign "$KEY" | base64 | tr -d '\n')
[ -n "$TAMPER" ] && BODY=${BODY/\"amount\":\"$AMOUNT\"/\"amount\":\"9$AMOUNT\"}
[ -n "$RESERIALIZE" ] && BODY=$(printf '%s' "$BODY" | python3 -c 'import json,sys; print(json.dumps(json.load(sys.stdin), indent=1, sort_keys=True))')
HDR=(-H "NoncePay-Signature: t=$T,v1=$SIG"); [ -n "$NO_SIG" ] && HDR=()
for _ in $(seq "${REPEAT:-1}"); do
  curl -s -w ' [HTTP %{http_code}]\n' -X POST -H 'Content-Type: application/json' -H "NoncePay-Event-Id: $EVT" -H "NoncePay-Event-Type: $TYPE" "${HDR[@]}" --data-binary "$BODY" "$CB" &
done
wait
