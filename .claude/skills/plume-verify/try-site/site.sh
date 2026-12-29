#!/usr/bin/env bash
# A throwaway WordPress with this checkout's Plume on it, for the hands-on check. No Docker,
# no database server, no AI spend. See ../SKILL.md, "Hands-on check".
#
#   site.sh start [--pro] [--theme <slug>]   build the site and serve it on $TRY_URL
#     --empty                                a new site with no pages of its own
#     --site                                 a small finished site: front page, menu, pictures
#     --elementor                            that site with its front page made with Elementor
#     --budget <units>                       a real AI site with its own limit for the spend guard
#   site.sh start --real-ai [--prepared]     the same, asking the real AI through a spend guard
#   site.sh prepare [--real-ai]              only download and build, which needs no AI key
#   site.sh spend                            what a real AI site has spent, fails if something is off
#   site.sh next [seconds]                   wait for the plugin's next AI request and print it
#   site.sh tool <id> <name>                 print one tool's full schema from that request
#   site.sh reply <id> <file|->              answer with a JSON list of content blocks
#   site.sh fail <id> <status> [code]        answer with an error, to see what the person sees
#   site.sh stop                             stop the server
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
REPO="${TRY_REPO:-$(cd "$HERE/../../../.." && pwd)}" # TRY_REPO: try another checkout, such as a worktree.
DIR="${TRY_DIR:-/tmp/plume-try}"
PORT="${TRY_PORT:-8899}"
TRY_URL="http://127.0.0.1:$PORT"
WP="$DIR/site/wordpress"
RELAY="$DIR/relay"
GUARD="$REPO/tests/RealTasks/SpendGuard.php"
PROVIDER="$REPO/.artifacts/connected-provider/ai-provider-for-anthropic/plugin.php"
# The most one real AI run can spend, in the guard's units.
BUDGET=150000
# A real AI site holds the key, so what runs beside it is a pinned and checked copy.
WP_PIN=7.2
WP_SHA=1c2cc8b25bf47aedc0bf5efcdd3188280cadab326ef40f2f90f84940517889a7
SQLITE_PIN=3.2.1
SQLITE_SHA=931fb6767b8296e69eb6e681725f4b194cc7faabb9b0976150553d14277bf798
ELEMENTOR_PIN=4.4.4
ELEMENTOR_SHA=fe0e9f9a6354ebc72d4a0b0e5f4a9c000c42ba22d2ca916b0dc053db9a8b7942

get() { # url file
	[[ -s "$2" ]] || { curl -fsSL -m 180 -o "$2.part" "$1" && mv "$2.part" "$2"; }
}

stop() {
	[[ -f "$DIR/server.pid" ]] && kill -- "-$(cat "$DIR/server.pid")" 2>/dev/null || true
	rm -f "$DIR/server.pid"
}

zip_names() { # real
	WP_ZIP="$DIR/cache/wordpress.zip" SQLITE_ZIP="$DIR/cache/sqlite.zip"
	[[ "$1" != real ]] || WP_ZIP="$DIR/cache/wordpress-$WP_PIN.zip" SQLITE_ZIP="$DIR/cache/sqlite-$SQLITE_PIN.zip"
}

prepare() {
	local real="${1:-}"
	mkdir -p "$DIR/cache"
	zip_names "$real"
	if [[ "$real" == real ]]; then
		get "https://wordpress.org/wordpress-$WP_PIN.zip" "$WP_ZIP"
		get "https://downloads.wordpress.org/plugin/sqlite-database-integration.$SQLITE_PIN.zip" "$SQLITE_ZIP"
		printf '%s  %s\n' "$WP_SHA" "$WP_ZIP" "$SQLITE_SHA" "$SQLITE_ZIP" | sha256sum --check --quiet ||
			{ rm -f "$WP_ZIP" "$SQLITE_ZIP"; exit 1; }
	else
		get https://wordpress.org/latest.zip "$WP_ZIP"
		get https://downloads.wordpress.org/plugin/sqlite-database-integration.zip "$SQLITE_ZIP"
	fi

	# The plugin needs its one runtime library. Composer often cannot download here, so fall
	# back to the copy inside the released plugin.
	if [[ ! -f "$REPO/vendor/autoload.php" ]]; then
		if ! (cd "$REPO" && timeout 120 composer install --no-dev --no-interaction --quiet </dev/null); then
			get https://downloads.wordpress.org/plugin/plume.zip "$DIR/cache/plume.zip"
			rm -rf "$REPO/vendor"
			unzip -q "$DIR/cache/plume.zip" 'plume/vendor/*' -d "$DIR/cache/released"
			cp -R "$DIR/cache/released/plume/vendor" "$REPO/vendor"
		fi
	fi
	(cd "$REPO" && { [[ -d node_modules ]] || npm ci --no-audit --no-fund --silent; } && npm run build --silent >"$DIR/build.log" 2>&1) ||
		{ echo "The build failed, see $DIR/build.log" >&2; exit 1; }
	[[ "$real" != real ]] || (cd "$REPO" && bash .github/actions/live-tests/get-anthropic-provider.sh)
}

spend() {
	[[ -f "$RELAY/guard.ser" ]] || { echo "The real AI was never asked."; return 1; }
	# shellcheck disable=SC2016 # PHP variables, not shell ones.
	php -r '
		require $argv[1];
		$guard = unserialize( file_get_contents( $argv[2] ) );
		$state = $guard->state();
		echo $guard->line(), PHP_EOL;
		$asked      = count( glob( $argv[3] . "/*.request.json" ) );
		$unanswered = $asked - count( glob( $argv[3] . "/*.response.json" ) );
		$faults     = array_filter( [
			0 === $state["requests"] ? "the real AI was never asked" : "",
			"" !== $state["stopped"] ? "the spend guard stopped the run (" . $state["stopped"] . ")" : "",
			[] !== $state["errors"] ? "Anthropic refused a request" : "",
			$unanswered > 0 ? $unanswered . " request(s) got no answer" : "",
		] );
		if ( $faults ) {
			echo "Fault: ", implode( ", ", $faults ), PHP_EOL;
			exit( 1 );
		}
	' "$GUARD" "$RELAY/guard.ser" "$RELAY"
}

start() {
	local edition=free theme="" real="" prepared="" key="" content=seeded budget="$BUDGET"
	while [[ $# -gt 0 ]]; do
		case "$1" in
		--pro) edition=pro ;;
		--theme) theme="$2"; shift ;;
		--real-ai) real=real ;;
		--prepared) prepared=1 ;;
		--empty) content=empty ;;
		--site) content=site ;;
		--elementor) content=elementor ;;
		--budget)
			budget="${2:-}"
			[[ "$budget" =~ ^[1-9][0-9]*$ ]] || { echo "--budget takes a number of units." >&2; exit 2; }
			shift
			;;
		*) echo "Unknown option: $1" >&2; exit 2 ;;
		esac
		shift
	done

	if [[ -n "$real" ]]; then
		key="${ANTHROPIC_API_KEY:-}"
		[[ -n "$key" ]] || { echo "--real-ai needs ANTHROPIC_API_KEY." >&2; exit 1; }
		# Only the web server gets the key, so no download or build step sees it.
		export -n ANTHROPIC_API_KEY
	fi

	stop
	rm -rf "$DIR/site" "$RELAY" "$DIR/shots" "$DIR/summary.md"
	mkdir -p "$DIR/cache" "$DIR/site" "$RELAY"

	[[ -n "$prepared" ]] || prepare "$real"
	zip_names "$real"
	unzip -q "$WP_ZIP" -d "$DIR/site"
	unzip -q "$SQLITE_ZIP" -d "$WP/wp-content/plugins"
	cp "$WP/wp-content/plugins/sqlite-database-integration/db.copy" "$WP/wp-content/db.php"
	sed -i "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$WP/wp-content/plugins/sqlite-database-integration#; s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" "$WP/wp-content/db.php"

	ln -s "$REPO" "$WP/wp-content/plugins/plume"

	# Checked like WordPress itself, since it can run beside the key.
	if [[ "$content" == elementor ]]; then
		local zip="$DIR/cache/elementor-$ELEMENTOR_PIN.zip"
		get "https://downloads.wordpress.org/plugin/elementor.$ELEMENTOR_PIN.zip" "$zip"
		printf '%s  %s\n' "$ELEMENTOR_SHA" "$zip" | sha256sum --check --quiet || { rm -f "$zip"; exit 1; }
		unzip -q "$zip" -d "$WP/wp-content/plugins"
	fi

	local pro_lines=""
	if [[ "$edition" == pro ]]; then
		[[ -f "$REPO/plume-pro/vendor/autoload.php" ]] ||
			{ echo "Plume Pro needs: (cd plume-pro && composer install --no-dev)" >&2; exit 1; }
		ln -s "$REPO/plume-pro" "$WP/wp-content/plugins/plume-pro"
		# Stand-in Freemius settings. licence.php stands in for the licence itself.
		pro_lines="define( 'PLUME_PRO_FS_ID', '1' ); define( 'PLUME_PRO_FS_PUBLIC_KEY', 'pk_try' );"
	fi

	local real_lines=""
	if [[ -n "$real" ]]; then
		[[ -f "$PROVIDER" && -f "$GUARD" ]] || { echo "--real-ai needs the provider plugin, run: site.sh prepare --real-ai" >&2; exit 1; }
		real_lines="define( 'PLUME_TRY_GUARD', '$GUARD' ); define( 'PLUME_TRY_PROVIDER', '$PROVIDER' ); define( 'PLUME_TRY_BUDGET', $budget );"
	fi

	cat >"$WP/wp-config.php" <<-PHP
		<?php
		define( 'DB_NAME', 'try' ); define( 'DB_USER', '' ); define( 'DB_PASSWORD', '' ); define( 'DB_HOST', '' );
		define( 'WP_HOME', '$TRY_URL' ); define( 'WP_SITEURL', '$TRY_URL' );
		define( 'WP_DEBUG', true ); define( 'WP_DEBUG_LOG', '$DIR/php.log' ); define( 'WP_DEBUG_DISPLAY', false );
		define( 'DISABLE_WP_CRON', true );
		define( 'PLUME_PROXY_URL', 'http://plume-service.invalid' );
		define( 'PLUME_TRY_RELAY', '$RELAY' );
		$pro_lines
		$real_lines
		\$table_prefix = 'wp_';
		if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
		require_once ABSPATH . 'wp-settings.php';
	PHP
	mkdir -p "$WP/wp-content/mu-plugins"
	cp "$HERE/relay.php" "$WP/wp-content/mu-plugins/plume-try-relay.php"
	[[ "$edition" != pro ]] || cp "$HERE/licence.php" "$WP/wp-content/mu-plugins/plume-try-licence.php"
	: >"$DIR/php.log"

	php "$HERE/install.php" "$WP" "$TRY_URL" "$edition" "$real" "$content"

	if [[ -n "$theme" ]]; then
		# A real AI site takes only a theme of its checked WordPress: a download would not be checked.
		if [[ -z "$real" ]]; then
			get "https://downloads.wordpress.org/theme/$theme.zip" "$DIR/cache/theme-$theme.zip"
			unzip -qo "$DIR/cache/theme-$theme.zip" -d "$WP/wp-content/themes"
		fi
		[[ -d "$WP/wp-content/themes/$theme" ]] || { echo "The site has no theme $theme." >&2; exit 1; }
		# shellcheck disable=SC2016 # PHP variables, not shell ones.
		php -r 'require $argv[1] . "/wp-load.php"; switch_theme( $argv[2] );' "$WP" "$theme"
	fi

	[[ -z "$key" ]] || export ANTHROPIC_API_KEY="$key"
	PHP_CLI_SERVER_WORKERS=8 setsid nohup php -S "127.0.0.1:$PORT" -t "$WP" "$HERE/router.php" \
		>"$DIR/server.log" 2>&1 </dev/null &
	echo $! >"$DIR/server.pid"
	for _ in $(seq 1 30); do
		curl -fs -o /dev/null "$TRY_URL/wp-login.php" && break
		sleep 1
	done
	curl -fs -o /dev/null "$TRY_URL/wp-login.php" || { echo "The site did not start, see $DIR/server.log" >&2; exit 1; }
	echo "Ready: $TRY_URL/wp-admin/ (admin / password). PHP errors: $DIR/php.log"
}

next() {
	local wait="${1:-60}" req
	for _ in $(seq 1 "$wait"); do
		for req in "$RELAY"/*.request.json; do
			[[ -e "$req" && ! -e "${req%.request.json}.reply.json" ]] || continue
			python3 -I - "$req" <<-'PY'
				import json, os, sys
				data = json.load(open(sys.argv[1]))
				body = data.get('body') or {}
				print('id:', os.path.basename(sys.argv[1]).split('.')[0])
				print('path:', data.get('path'))
				for key, value in body.items():
				    if key not in ('system', 'tools', 'messages'):
				        print(f'{key}:', json.dumps(value))
				if body.get('system'):
				    system = body['system']
				    print('--- system ---')
				    print(system if isinstance(system, str) else json.dumps(system, indent=1))
				if body.get('tools'):
				    print('--- tools (site.sh tool <id> <name> for a schema) ---')
				    for tool in body['tools']:
				        print('-', tool.get('name'), ':', str(tool.get('description', ''))[:200])
				print('--- messages ---')
				print(json.dumps(body.get('messages'), indent=1, ensure_ascii=False))
			PY
			return 0
		done
		sleep 1
	done
	echo "No request is waiting."
	return 1
}

answer() { # id status json-file-or-empty code
	python3 -I - "$RELAY/$1" "$2" "${3:-}" "${4:-}" <<-'PY'
		import json, os, sys, uuid
		base, status, source, code = sys.argv[1], int(sys.argv[2]), sys.argv[3], sys.argv[4]
		if status == 200:
		    blocks = json.load(open(source))
		    # The shape the service gives the plugin: the text in one string, tool calls beside it.
		    calls = [{'id': b.get('id', 'toolu_' + uuid.uuid4().hex[:20]), 'name': b['name'], 'arguments': b.get('input', {})}
		             for b in blocks if b.get('type') == 'tool_use']
		    body = {'content': ''.join(b.get('text', '') for b in blocks if b.get('type') == 'text'),
		            'model': 'claude-sonnet-5-5', 'usage': {'input_tokens': 1000, 'output_tokens': 300},
		            'credits_charged': 3, 'credits_used': 3}
		    if calls:
		        body['tool_calls'] = calls
		else:
		    body = {'code': code or 'internal_error', 'error': 'Internal server error'}
		with open(base + '.tmp', 'w') as out:
		    json.dump({'status': status, 'body': body}, out)
		os.rename(base + '.tmp', base + '.reply.json')
	PY
}

case "${1:-}" in
start) shift; start "$@" ;;
stop) stop ;;
prepare) if [[ "${2:-}" == --real-ai ]]; then prepare real; else prepare; fi ;;
spend) spend ;;
next) next "${2:-60}" ;;
tool)
	python3 -I -c 'import json,sys; print(json.dumps([t for t in json.load(open(sys.argv[1]))["body"]["tools"] if t["name"]==sys.argv[2]], indent=1))' \
		"$RELAY/$2.request.json" "$3"
	;;
reply)
	source="$3"
	[[ "$source" == - ]] && { source="$DIR/reply.json"; cat >"$source"; }
	answer "$2" 200 "$source"
	;;
fail) answer "$2" "$3" "" "${4:-}" ;;
*) sed -n '2,18p' "$0"; exit 2 ;;
esac
