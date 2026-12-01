#!/bin/bash
# Installs the throwaway shop used by the scripts in this folder and points the plugin at the fake API v2
# (tests/fake-api.php): tests/setup.sh after `docker compose -f tests/docker-compose.yml up -d`.
set -e
cd "$(dirname "$0")"
[ -f keys/private.pem ] || { mkdir -p keys; openssl genrsa -out keys/private.pem 2048; openssl rsa -in keys/private.pem -pubout -out keys/public.pem; }
./wp.sh core is-installed 2>/dev/null || ./wp.sh core install --url=http://localhost:8088 --title=Test --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
./wp.sh plugin is-active woocommerce 2>/dev/null || ./wp.sh plugin install woocommerce --activate
./wp.sh plugin activate noncepay-for-woocommerce
./wp.sh rewrite structure "/%postname%/" --hard >/dev/null
./wp.sh eval '
wp_mkdir_p( WP_CONTENT_DIR . "/mu-plugins" );
file_put_contents( WP_CONTENT_DIR . "/mu-plugins/noncepay-fake-api.php", "<?php add_filter( \"noncepay_api_base_url\", function () { return \"http://fakeapi:8099\"; } );\n" );
update_option( "woocommerce_currency", "USD" );
update_option( "woocommerce_noncepay_settings", array( "enabled" => "yes", "title" => "Crypto", "description" => "", "tolerance" => "0.5", "quote_minutes" => "30", "paid_status" => "processing", "debug" => "yes",
	"wallets" => array( "trc20/usdt" => "TJzXZQhbhJB3dA2TmxmvyPxk2nKsmZ6yWf", "sol/usdc" => "7EcDhSYGxXyscszYEp35KHN8vvw3svAuLKTzXwCFLtV", "bep20/bnb" => "0x52908400098527886E0F7030069857D2E4169EE7" ) ) );
delete_transient( "noncepay_info" );
if ( ! wc_get_product( 10 ) ) { $p = new WC_Product_Simple(); $p->set_name( "Test" ); $p->set_regular_price( "27.9" ); $p->save(); echo "product ", $p->get_id(), "\n"; }
if ( ! get_page_by_path( "classic-checkout" ) ) { wp_insert_post( array( "post_type" => "page", "post_status" => "publish", "post_name" => "classic-checkout", "post_title" => "Classic checkout", "post_content" => "[woocommerce_checkout]" ) ); }
'
echo "Shop ready on http://localhost:8088 (product 10), plugin pointed at the fake API."
