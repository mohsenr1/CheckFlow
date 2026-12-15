#!/usr/bin/env bash
# List funnels that still hold the unused flow_layout setting, and clear it.
#
# The PHP CLI on this machine cannot bootstrap WordPress (no mysqli), so the
# work runs inside a normal HTTP request through a temporary, token-gated
# mu-plugin. The plugin is removed when the script exits. Nothing is written
# unless --apply is given.
#
# Usage: bin/clear-flow-layout.sh [site-url] [--apply]
set -uo pipefail

APPLY="0"
SITE_URL="http://test-84.local"
for arg in "$@"; do
	if [ "$arg" = "--apply" ]; then
		APPLY="1"
	elif [ "${arg#http}" != "$arg" ]; then
		SITE_URL="$arg"
	fi
done

WP_ROOT="${CHECKFLOW_WP_ROOT:-/c/Users/Mohsen/Local Sites/test-84/app/public}"
MU_DIR="$WP_ROOT/wp-content/mu-plugins"
PLUGIN_DIR="D:/Virtualwave/Checkflow"
STUB="$MU_DIR/checkflow-flow-layout.php"
TOKEN="cf-layout-$RANDOM$RANDOM"
OUT="$(mktemp)"

cleanup() {
	rm -f "$STUB" "$OUT"
}
trap cleanup EXIT

echo "Checking $SITE_URL for funnels with a flow_layout setting…"
if [ "$APPLY" = "1" ]; then
	echo "Mode: list and clear."
else
	echo "Mode: list only. Nothing is written."
fi

mkdir -p "$MU_DIR"
cat > "$STUB" <<PHP
<?php
/**
 * Temporary runner for bin/clear-flow-layout.php. Deleted by the shell script.
 */
add_action(
	'wp_loaded',
	function () {
		if ( ! isset( \$_GET['cf_layout'] ) || \$_GET['cf_layout'] !== '$TOKEN' ) {
			return;
		}
		header( 'Content-Type: text/plain; charset=utf-8' );
		\$args = ( isset( \$_GET['apply'] ) && '1' === (string) \$_GET['apply'] ) ? array( '--apply' ) : array();
		require '$PLUGIN_DIR/bin/clear-flow-layout.php';
		exit;
	},
	10
);
PHP

code=$(curl -s -o "$OUT" -w '%{http_code}' --max-time 60 "$SITE_URL/?cf_layout=$TOKEN&apply=$APPLY")
cat "$OUT"
echo

if [ "$code" != "200" ]; then
	echo "Request failed with HTTP $code."
	exit 1
fi
