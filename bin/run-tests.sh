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

# Static checks first: every plugin PHP file and every admin script must parse.
PHP_BIN="${CHECKFLOW_PHP:-}"
if [ -z "$PHP_BIN" ]; then
	if command -v php >/dev/null 2>&1; then
		PHP_BIN="php"
	elif [ -x "C:/Program Files (x86)/Local/resources/extraResources/lightning-services/php-8.2.29+0/bin/win64/php.exe" ]; then
		PHP_BIN="C:/Program Files (x86)/Local/resources/extraResources/lightning-services/php-8.2.29+0/bin/win64/php.exe"
	fi
fi

php_status=0
js_status=0

echo "Running PHP syntax checks…"
if [ -z "$PHP_BIN" ]; then
	echo "FAIL: no PHP binary found (set CHECKFLOW_PHP)"
	php_status=1
else
	php_count=0
	while IFS= read -r file; do
		php_count=$((php_count + 1))
		if ! "$PHP_BIN" -l "$file" >/dev/null 2>&1; then
			echo "FAIL: php -l $file"
			"$PHP_BIN" -l "$file" || true
			php_status=1
		fi
	done < <(find "$PLUGIN_DIR" -maxdepth 2 -name '*.php' -not -path '*/includes/lib/*' -not -path '*/node_modules/*' -not -path '*/vendor/*' | sort)
	echo "$php_count PHP files checked"
fi

echo
echo "Running JS syntax checks…"
js_count=0
for js in "$PLUGIN_DIR"/assets/js/*.js; do
	[ -e "$js" ] || continue
	js_count=$((js_count + 1))
	if ! node --check "$js"; then
		echo "FAIL: node --check $js"
		js_status=1
	fi
done
echo "$js_count JS files checked"

echo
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

flow_status=0
if [ "$text_status" -ne 0 ] || [ "$layout_status" -ne 0 ] || [ "$link_status" -ne 0 ] || [ "$touch_status" -ne 0 ]; then
	flow_status=1
fi

echo
echo "Summary: harness=$harness_status flow=$flow_status php-l=$php_status node-check=$js_status"
if [ "$harness_status" -ne 0 ] || [ "$flow_status" -ne 0 ] || [ "$php_status" -ne 0 ] || [ "$js_status" -ne 0 ]; then
	exit 1
fi
exit 0
