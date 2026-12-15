#!/usr/bin/env bash
# Run the Checkflow regression harness against the Local site.
#
# The PHP CLI on this machine cannot bootstrap WordPress (no mysqli), so the
# harness runs inside a normal HTTP request through a temporary, token-gated
# mu-plugin. The plugin is removed when the script exits. The flow diagram's
# text wrapping is checked by tests/flow-text.js in the same run.
#
# Usage: bin/run-tests.sh [site-url]
set -uo pipefail

SITE_URL="${1:-http://test-84.local}"
WP_ROOT="/c/Users/Mohsen/Local Sites/test-84/app/public"
MU_DIR="$WP_ROOT/wp-content/mu-plugins"
PLUGIN_DIR="D:/Virtualwave/Checkflow"
STUB="$MU_DIR/checkflow-tests.php"
TOKEN="cf-test-$RANDOM$RANDOM"
OUT="$(mktemp)"

cleanup() {
	rm -f "$STUB" "$OUT"
}
trap cleanup EXIT

mkdir -p "$MU_DIR"
cat > "$STUB" <<PHP
<?php
/**
 * Temporary harness loader. Deleted by bin/run-tests.sh.
 */
add_action(
	'wp_loaded',
	function () {
		if ( ! isset( \$_GET['cf_test'] ) || \$_GET['cf_test'] !== '$TOKEN' ) {
			return;
		}
		require '$PLUGIN_DIR/tests/harness.php';
	},
	10
);
PHP

echo "Running harness at $SITE_URL (token $TOKEN)…"
code=$(curl -s -o "$OUT" -w '%{http_code}' --max-time 120 "$SITE_URL/?cf_test=$TOKEN")
echo "HTTP $code"

if [ "$code" != "200" ]; then
	echo "--- response ---"
	head -c 2000 "$OUT"
	echo
	exit 1
fi

node - "$OUT" <<'NODE'
const fs = require( 'fs' );
const raw = fs.readFileSync( process.argv[ 2 ], 'utf8' );
let data;
try {
	data = JSON.parse( raw );
} catch ( error ) {
	console.error( 'Response was not JSON:\n' + raw.slice( 0, 2000 ) );
	process.exit( 1 );
}
for ( const result of data.results ) {
	console.log( ( result.ok ? 'PASS ' : 'FAIL ' ) + result.label + ( result.ok ? '' : '  → ' + result.detail ) );
}
console.log( `\n${ data.passed } passed, ${ data.failed } failed` );
process.exit( data.ok ? 0 : 1 );
NODE
harness_status=$?

# The flow diagram's text wrapping runs in the browser, so it is checked in
# Node from the source of assets/js/flow.js.
echo
echo "Running flow text checks…"
node "$PLUGIN_DIR/tests/flow-text.js"
text_status=$?

# Card placement is checked the same way: the journey layout keeps every card
# clear of every other card at every pane width.
echo
echo "Running flow layout checks…"
node "$PLUGIN_DIR/tests/flow-layout.js"
layout_status=$?

# A link between two cards that sit next to each other is a short straight
# line, not the long detour under the row.
echo
echo "Running flow link checks…"
node "$PLUGIN_DIR/tests/flow-links.js"
link_status=$?

# Touch handling on a phone: a card and its port keep touch-action none, while
# the drawing keeps pan-x pan-y so the canvas can still be panned.
echo
echo "Running flow touch checks…"
node "$PLUGIN_DIR/tests/flow-touch.js"
touch_status=$?

if [ "$harness_status" -ne 0 ] || [ "$text_status" -ne 0 ] || [ "$layout_status" -ne 0 ] || [ "$link_status" -ne 0 ] || [ "$touch_status" -ne 0 ]; then
	exit 1
fi
