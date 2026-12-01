#!/bin/bash
# API v2 integration checks against the fake API (run tests/setup.sh first): tests/v2-test.sh
# Exits non-zero when a check fails.
cd "$(dirname "$0")"
FAILED=0
check() { # check <label> <actual> <expected>
  if [ "$2" = "$3" ]; then echo "PASS $1"; else echo "FAIL $1: got [$2], expected [$3]"; FAILED=$((FAILED + 1)); fi
}
has() { # has <label> <haystack> <needle>
  case "$2" in *"$3"*) echo "PASS $1" ;; *) echo "FAIL $1: [$3] not in [$2]"; FAILED=$((FAILED + 1)) ;; esac
}
code() { sed -n 's/.*\[HTTP \([0-9]*\)\].*/\1/p' | sort | uniq -c | awk '{printf "%s%sx%s", (NR>1?" ":""), $1, $2}'; }
state() { ./wp.sh eval "\$o=wc_get_order($1); echo \$o->get_status(),' ',\$o->get_meta('_noncepay_received');"; }
notes() { ./wp.sh eval "foreach(wc_get_order_notes(['order_id'=>$1]) as \$n) echo \$n->content,PHP_EOL;"; }
order() { ./classic-checkout.sh "${1:-trc20/usdt}" | sed -n 's/.*"order_id":\([0-9]*\).*/\1/p'; }
WALLET=TJzXZQhbhJB3dA2TmxmvyPxk2nKsmZ6yWf

echo '--- coin list from /v2/assets, keyed by ticker route'
check 'assets.routes' "$(./wp.sh eval 'delete_transient("noncepay_info"); echo implode(" ", array_keys(NoncePay_Coins::all()));')" 'trc20/usdt bep20/usdt sol/usdc btc eth trx bep20/bnb'
check 'assets.checkout_coins' "$(./wp.sh eval 'echo implode(" ", array_keys(noncepay_gateway()->checkout_coins()));')" 'trc20/usdt sol/usdc bep20/bnb'

echo '--- creation'
docker compose exec -T fakeapi sh -c ': > /tmp/fake-api.log'
O=$(order)
REQ=$(docker compose exec -T fakeapi grep '/v2\\/addresses' /tmp/fake-api.log | tail -1 | python3 -c 'import json,sys; b=json.loads(json.loads(sys.stdin.read())[2]); print(b["asset"], b["network"], b["destination"], b["notify_detected"], b["metadata"], b["webhook_url"].split("?")[1].split("&token=")[0])')
check 'create.request' "$REQ" "usdt tron $WALLET True {'order_id': '$O'} order=$O&ticker=trc20_usdt"
check 'create.urls' "$(docker compose exec -T fakeapi cat /tmp/fake-api.log | python3 -c 'import json,sys; print(sorted({json.loads(l)[0] + " " + json.loads(l)[1].split("?")[0] for l in sys.stdin}))')" "['GET /v2/convert', 'GET /v2/qrcode', 'POST /v2/addresses']"
check 'create.stored' "$(./wp.sh eval "\$o=wc_get_order($O); echo \$o->get_status(),' ',substr(\$o->get_meta('_noncepay_address_id'),0,5),' ',\$o->get_meta('_noncepay_amount'),' ',\$o->get_meta('_noncepay_minimum'),' ',strlen(\$o->get_meta('_noncepay_qr'))>0;")" 'pending addr_ 27.9 10 1'

check 'client.invalid_destination' "$(./wp.sh eval "\$r=NoncePay_Order::start(wc_get_order($O),'trc20/usdt','TBadWalletBadWalletBadWalletBadWa',30); echo \$r->get_error_code();")" 'noncepay_wallet'
./wp.sh eval 'update_option("woocommerce_currency", "ISK");'
has 'client.invalid_currency' "$(./classic-checkout.sh trc20/usdt)" 'Crypto payments are not available for prices in ISK'
./wp.sh eval 'update_option("woocommerce_currency", "USD");'

echo '--- signature'
check 'sig.missing' "$(NO_SIG=1 ./event.sh $O payment.forwarded pay_S1 27.9 | code)" '1x401'
check 'sig.tampered' "$(TAMPER=1 ./event.sh $O payment.forwarded pay_S1 27.9 | code)" '1x401'
check 'sig.wrongkey' "$(WRONG_KEY=1 ./event.sh $O payment.forwarded pay_S1 27.9 | code)" '1x401'
check 'sig.stale' "$(STALE=1 ./event.sh $O payment.forwarded pay_S1 27.9 | code)" '1x401'
check 'sig.rawbody' "$(RESERIALIZE=1 ./event.sh $O payment.forwarded pay_S1 27.9 | code)" '1x401'
check 'sig.nothing_recorded' "$(state $O)" 'pending 0'

echo '--- flow'
check 'flow.unknown_address' "$(ADDRESS_ID=addr_unknown ./event.sh $O payment.forwarded pay_S1 27.9 | code)" '1x400'
check 'flow.wrong_token' "$(TOKEN=0123456789abcdef ./event.sh $O payment.forwarded pay_S1 27.9 | code)" '1x400'
check 'flow.wrong_asset' "$(ASSET=usdc ./event.sh $O payment.forwarded pay_S1 27.9 | code)" '1x200'
check 'flow.rejected_nothing_recorded' "$(state $O)" 'pending 0'
check 'flow.detected' "$(./event.sh $O payment.detected pay_F1 27.9 | code) $(state $O)" '1x200 on-hold 0'
check 'flow.forwarded' "$(./event.sh $O payment.forwarded pay_F1 27.9 evt_fwd1 | code) $(state $O)" '1x200 processing 27.9'

echo '--- idempotency'
check 'idem.replay' "$(./event.sh $O payment.forwarded pay_F1 27.9 evt_fwd1 | code) $(state $O)" '1x200 processing 27.9'
check 'idem.out_of_order' "$(./event.sh $O payment.detected pay_F1 27.9 | code) $(state $O)" '1x200 processing 27.9'
check 'idem.credited_once' "$(notes $O | grep -c 'confirmed (txid_in')" '1'
O2=$(order)
check 'idem.concurrent' "$(REPEAT=10 ./event.sh $O2 payment.forwarded pay_C1 27.9 evt_conc | code) $(state $O2)" '10x200 processing 27.9'

echo '--- money'
O=$(order)
check 'flow.underpaid' "$(./event.sh $O payment.forwarded pay_U1 20 | code) $(state $O)" '1x200 on-hold 20'
check 'flow.two_payments' "$(./event.sh $O payment.forwarded pay_U2 7.9 | code) $(state $O)" '1x200 processing 27.9'
O=$(order)
check 'money.paid_on_amount' "$(FORWARDED=27.0 ./event.sh $O payment.forwarded pay_M1 27.9 | code) $(state $O)" '1x200 processing 27.9'
O=$(order)
check 'money.overpaid' "$(./event.sh $O payment.forwarded pay_M2 30 | code) $(state $O)" '1x200 processing 30'
has 'money.overpaid_note' "$(notes $O)" 'overpaid by 2.1 USDT'
O=$(order)
check 'money.decimal' "$(./event.sh $O payment.forwarded pay_D1 0.000001 | code) $(./event.sh $O payment.forwarded pay_D2 123456789.123456 | code) $(state $O)" '1x200 1x200 processing 123456789.123457'

echo '--- other events'
O=$(order)
check 'flow.below_minimum' "$(./event.sh $O payment.below_minimum pay_B1 5 | code) $(./event.sh $O payment.below_minimum pay_B1 5 | code) $(state $O)" '1x200 1x200 pending 0'
check 'flow.below_minimum_note' "$(notes $O | grep -c 'below the minimum of 10')" '1'
check 'checkout.ignored' "$(./event.sh $O checkout.paid pay_X1 27.9 | code) $(state $O)" '1x200 pending 0'

echo '--- wallet change: new webhook URL, the old address still recorded'
O=$(order)
OLD_TOKEN=$(./wp.sh eval "echo wc_get_order($O)->get_meta('_noncepay_token');")
OLD_ID=$(./wp.sh eval "echo wc_get_order($O)->get_meta('_noncepay_address_id');")
check 'wallet.restart' "$(./wp.sh eval "\$o=wc_get_order($O); var_export(NoncePay_Order::start(\$o,'trc20/usdt','TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf',30)); \$o=wc_get_order($O); echo ' ',\$o->get_meta('_noncepay_token')!=='$OLD_TOKEN',' ',\$o->get_meta('_noncepay_address_id')!=='$OLD_ID',' ',in_array('$OLD_TOKEN',\$o->get_meta('_noncepay_old_tokens'),true);")" 'true 1 1 1'
check 'wallet.old_address_event' "$(TOKEN=$OLD_TOKEN ADDRESS_ID=$OLD_ID ./event.sh $O payment.forwarded pay_W1 27.9 | code) $(state $O)" '1x200 on-hold 0'
has 'wallet.old_address_note' "$(notes $O)" 'an address quoted earlier for this order'

echo '--- legacy v1 order (created before 1.3.0)'
read -r L _ <<<"$(./fake.sh 27.9 10 1800)"
check 'v1.bad_signature' "$(BAD_SIG=1 ./callback.sh $L 0 legacy-1 27.9 | code) $(state $L)" '1x401 pending 0'
check 'v1.pending' "$(./callback.sh $L 1 legacy-1 27.9) $(state $L)" '*ok* [HTTP 200] on-hold 0'
check 'v1.confirmed' "$(./callback.sh $L 0 legacy-1 27.9) $(state $L)" '*ok* [HTTP 200] processing 27.9'
check 'v1.replay' "$(./callback.sh $L 0 legacy-1 27.9) $(state $L)" '*ok* [HTTP 200] processing 27.9'
read -r L _ <<<"$(./fake.sh 27.9 10 1800)"
check 'v1.concurrent' "$(./concurrent.sh $L c1:10 c2:10 c3:7.9 c1:10 | awk '{print $2}' | sort | uniq -c | tr -s ' ' | xargs) $(state $L)" '4 200 processing 27.9'
check 'v1.v2_event_refused' "$(./event.sh $L payment.forwarded pay_L1 27.9 | code)" '1x400'

echo
[ "$FAILED" = 0 ] && echo 'All v2 checks passed.' || echo "$FAILED check(s) failed."
exit "$FAILED"
