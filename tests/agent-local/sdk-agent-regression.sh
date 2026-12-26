#!/usr/bin/env bash
# Non-agent requests answer the same with the agent module on and off.
set -u
E2E="${TL_AGENT_E2E_DIR:-$HOME/Local/dev/tl-agent-e2e}"
OFF="$E2E/customer/wp-content/mu-plugins/sdk-agent-off.php"
C=(curl -sk --connect-to tl-customer.test:443:127.0.0.1:9443 -o /dev/null -w '%{http_code}')
paths=("/" "/wp-admin/" "/wp-login.php" "/?rest_route=/" "/?rest_route=/wp/v2/posts" "/wp-json/" "/wp-json/wp/v2/posts" "/sample-page/" "/?rest_route=/wp/v2/users/me" "/wp-cron.php" "/wp-admin/admin.php?page=grant-acme-support-access")

snapshot() {
	for p in "${paths[@]}"; do
		printf '%s %s\n' "$("${C[@]}" "https://tl-customer.test$p")" "$p"
	done
	printf '%s POST /?rest_route=/wp/v2/posts\n' "$("${C[@]}" -X POST "https://tl-customer.test/?rest_route=/wp/v2/posts")"
	printf '%s POST /?rest_route=/trustedlogin/v1/acme-support/agent\n' "$("${C[@]}" -X POST -H 'Content-Type: application/json' -d '{}' "https://tl-customer.test/?rest_route=/trustedlogin/v1/acme-support/agent")"
	JAR="$(mktemp)"
	curl -sk --connect-to tl-customer.test:443:127.0.0.1:9443 -c "$JAR" -b 'wordpress_test_cookie=WP%20Cookie%20check' -o /dev/null \
		-d 'log=admin&pwd=admin&testcookie=1&redirect_to=%2Fwp-admin%2F' https://tl-customer.test/wp-login.php
	for p in "/wp-admin/" "/wp-admin/admin.php?page=grant-acme-support-access" "/wp-admin/users.php" "/wp-admin/plugins.php"; do
		printf '%s logged-in %s\n' "$("${C[@]}" -b "$JAR" "https://tl-customer.test$p")" "$p"
	done
	rm -f "$JAR"
	# Front page and REST index bodies, without the agent route entry.
	curl -sk --connect-to tl-customer.test:443:127.0.0.1:9443 https://tl-customer.test/ | shasum | cut -c1-12 | sed 's/$/ front-page body/'
	curl -sk --connect-to tl-customer.test:443:127.0.0.1:9443 'https://tl-customer.test/?rest_route=/' \
		| php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach(array_keys($d["routes"]) as $k){ if(0===strpos($k,"/trustedlogin/v1")) unset($d["routes"][$k]); } $d["namespaces"]=array_values(array_diff($d["namespaces"],array("trustedlogin/v1"))); echo substr(sha1(json_encode($d)),0,12)," rest-index body without the trustedlogin/v1 namespace\n";'
}

rm -f "$OFF"
on="$(snapshot)"
printf '<?php\ndefine( "ACME_SUPPORT_AGENT_OFF", true );\n' > "$OFF"
off="$(snapshot)"
rm -f "$OFF"

echo "--- agents ON";  echo "$on"
echo "--- agents OFF"; echo "$off"
diffs="$(diff <(echo "$on") <(echo "$off"))"
expected='POST /?rest_route=/trustedlogin/v1/acme-support/agent'
other="$(echo "$diffs" | grep '^[<>]' | grep -v -F "$expected")"
if [ -z "$other" ]; then
	echo "PASS  non-agent requests unchanged (only the agent route differs: 400 on, 404 off)"
	exit 0
fi
echo "FAIL  differences:"; echo "$diffs"; exit 1
