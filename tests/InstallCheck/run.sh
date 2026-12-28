#!/usr/bin/env bash
# tests/InstallCheck/run.sh: install and upgrade check of the built zips, for one cell.
# Usage: run.sh minimum|current
#
# Installs the released Plume AI and Plume Pro on a throwaway wp-env site, puts data in it,
# upgrades to the built zips, uninstalls, and installs them again on an empty site.
#
#   minimum  the lowest PHP and WordPress in plume.php; upgrades Plume AI first
#   current  the PHP and WordPress in .wp-env.json; upgrades Plume Pro first
#
# Environment (all optional):
#   PREV_VERSION    release to upgrade from (default: the one WordPress.org offers)
#   CANDIDATE_FREE  Plume AI zip to check (default: dist/plume-*.zip)
#   CANDIDATE_PRO   Plume Pro zip to check (default: dist-pro/plume-pro-*.zip)
#   REPORT_ONLY     true prints failures as warnings (the exit status stays non-zero)
#
# Needs Docker, git, curl, node, composer and `npm ci` in the repository.
set -euo pipefail

CELL="${1:-}"
if [[ "$CELL" != minimum && "$CELL" != current ]]; then
	echo "Usage: $0 minimum|current" >&2
	exit 2
fi

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WORK="${ROOT}/.artifacts/install-check"
SITE="${WORK}/${CELL}/site"
SHARED="${WORK}/${CELL}/shared"
JAR="${WORK}/${CELL}/cookies"
PAGE="${WORK}/${CELL}/page.html"
LOG="${SHARED}/debug.log"
WPENV="${ROOT}/node_modules/.bin/wp-env"
MOUNT=/var/www/html/wp-content/install-check
URL=http://localhost:8888
FAILURES=0
CORE_PAGES=(wp-admin/index.php wp-admin/plugins.php wp-admin/post-new.php '')

summary() {
	[[ -z "${GITHUB_STEP_SUMMARY:-}" ]] || echo "$1" >> "$GITHUB_STEP_SUMMARY"
}

fail() {
	local level=error
	[[ "${REPORT_ONLY:-}" != true ]] || level=warning
	FAILURES=$((FAILURES + 1))
	# An annotation is one line, and % starts an escape in it.
	echo "::${level} title=Install check (${CELL})::${1//%/%25}"
	summary "- ${CELL}: $1"
}

# For a site or install step: nothing after it could be trusted.
die() {
	fail "$1"
	exit 1
}

wpenv() {
	(cd "$SITE" && "$WPENV" "$@")
}

wp() {
	wpenv run cli -- wp "$@"
}

remove_site() {
	[[ -f "${WORK}/$1/site/.wp-env.json" ]] || return 0
	# cleanup, not destroy: destroy also removes the database image, which the next cell needs.
	if (cd "${WORK}/$1/site" && "$WPENV" cleanup --force); then
		rm -f "${WORK}/$1/site/.wp-env.json"
	else
		echo "Could not remove the $1 site."
	fi
}

# Fails on what the last request or command wrote to the debug log, then empties it.
check_log() {
	local label="$1" bad deprecations line
	# -a: a stray byte must not make grep treat the log as binary and print no lines.
	deprecations=$(grep -ac 'PHP Deprecated' "$LOG" || true)
	[[ "$deprecations" == 0 ]] || echo "  ${label}: ${deprecations} deprecation(s), not counted as failures"
	# Any fatal or parse error counts; notices, warnings and database errors only when they name Plume.
	bad=$(grep -aE 'PHP (Fatal error|Parse error)' "$LOG" || true)
	bad+=$'\n'$(grep -aE 'PHP (Notice|Warning|Recoverable fatal error)|WordPress database error' "$LOG" | grep -ai plume || true)
	bad=$(grep . <<< "$bad" | sort -u || true)
	if [[ -n "$bad" ]]; then
		echo "$bad"
		while read -r line; do
			fail "${label}: debug.log: ${line:0:400}"
		done <<< "$(head -n 3 <<< "$bad")"
	fi
	: > "$LOG"
}

# Runs one probe mode and reports what it found. Returns 1 when it did not finish.
probe() {
	local type key message last=''
	rm -f "${SHARED}/results.txt"
	wp eval-file "${MOUNT}/probe.php" "$@" || true
	if [[ -f "${SHARED}/results.txt" ]]; then
		while IFS=$'\t' read -r type key message; do
			last="$type"
			case "$type" in
				# A finding already says which step it came from.
				FAIL) if [[ "$1" == finding ]]; then fail "$message"; else fail "$1: ${message}"; fi ;;
				NOTE) echo "  note: ${key}: ${message}" ;;
			esac
		done < "${SHARED}/results.txt"
	fi
	if [[ "$last" != 'done' ]]; then
		fail "probe $1 did not finish"
		return 1
	fi
}

login() {
	rm -f "$JAR"
	curl -sS --max-time 60 -o /dev/null -c "$JAR" -b 'wordpress_test_cookie=WP%20Cookie%20check' \
		--data 'log=admin&pwd=password&testcookie=1' "${URL}/wp-login.php" \
		|| die "could not reach the login page"
	grep -q wordpress_logged_in "$JAR" || die "could not log in"
}

# Prints the final HTTP status of a page and leaves its body in $PAGE. A few redirects are followed,
# because an old address may move to a new screen (and the licensing SDK may redirect once).
fetch() {
	: > "$PAGE"
	curl -sSL --max-redirs 5 --max-time 90 -b "$JAR" -c "$JAR" -o "$PAGE" -w '%{http_code}' "$1" || true
}

decode_entities() {
	sed -e 's/&#038;/\&/g' -e 's/&amp;/\&/g'
}

# Prints the Plume screen addresses a page holds, in links or in the data it gives its scripts.
page_links() {
	grep -aoE 'admin\.php\?page=plume[a-z0-9-]*' "$PAGE" | sed 's#^#wp-admin/#' || true
}

# Sets LINKS to every Plume screen that the dashboard or the Plume home page links to. Not only the
# menu: some screens are left out of it and reached from the home page or the command palette.
read_screens() {
	local found
	fetch "${URL}/wp-admin/" > /dev/null
	found=$(page_links)
	fetch "${URL}/wp-admin/admin.php?page=plume" > /dev/null
	found+=$'\n'$(page_links)
	# An array, because each link holds a ?, which a shell would read as a file pattern.
	mapfile -t LINKS < <(grep . <<< "$found" | awk '!seen[$0]++')
}

# Visits every screen without judging it, so the previous release can write what it writes on use.
visit_screens() {
	local path
	login
	read_screens
	[[ ${#LINKS[@]} -gt 0 ]] || die "the previous release links to no Plume screen"
	PREVIOUS_LINKS=("${LINKS[@]}")
	for path in ${LINKS[@]+"${LINKS[@]}"} "${CORE_PAGES[@]}"; do
		fetch "${URL}/${path}" > /dev/null
	done
}

# Every Plume screen and a few core ones must load cleanly, with every Plume file they ask for.
check_screens() {
	local pass="$1" mixed="${2:-}" path name status asset result scripts total=0 checked=' ' blocked=''
	echo "--- Screens: ${pass}"
	login
	read_screens
	check_log "${pass}: finding the screens"
	[[ ${#LINKS[@]} -gt 0 ]] || fail "${pass}: no link to a Plume screen"
	for path in ${LINKS[@]+"${LINKS[@]}"} "${CORE_PAGES[@]}"; do
		name="/${path}"
		status=$(fetch "${URL}/${path}")
		[[ "$status" == 200 ]] || fail "${pass}: ${name} answered ${status}"
		grep -q '</html>' "$PAGE" || fail "${pass}: ${name} is cut off before </html>"
		# A fatal after the page has started still answers 200.
		! grep -q 'wp-die-message' "$PAGE" || fail "${pass}: ${name} shows a WordPress error message"
		! grep -q 'Plume Pro needs' "$PAGE" || blocked="${name}"
		scripts=$( (grep -oE "<script[^>]*src=['\"][^'\"]*/plugins/plume(-pro)?/" "$PAGE" || true) | wc -l)
		total=$((total + scripts))
		echo "  ${name}: ${status}, ${scripts} Plume script(s)"
		while read -r asset; do
			[[ -n "$asset" && "$checked" != *" $asset "* ]] || continue
			checked+="$asset "
			[[ "$asset" == http* ]] || asset="${URL}${asset}"
			result=$(curl -sS --max-time 60 -o /dev/null -w '%{http_code} %{size_download}' "$asset" || true)
			[[ "$result" == '200 '* && "$result" != '200 0' ]] \
				|| fail "${pass}: ${name} asks for ${asset}, which answered ${result% *} with ${result#* } bytes"
		done <<< "$( (grep -oE "(src|href)=['\"][^'\"]*/plugins/plume(-pro)?/[^'\"]*" "$PAGE" || true) | sed -E "s/^(src|href)=['\"]//" | decode_entities)"
		check_log "${pass}: ${name}"
	done
	[[ "$total" -gt 0 ]] || fail "${pass}: no screen loaded a Plume script"
	# Plume AI is still active, but Plume Pro has not started. With both upgraded this is always a
	# failure; while only one is, the list can allow it.
	[[ -z "$blocked" ]] || if [[ -n "$mixed" ]]; then
		probe finding "blocked:${mixed}" "${pass}: ${blocked} says Plume Pro did not start" || true
	else
		fail "${pass}: ${blocked} says Plume Pro did not start"
	fi
}

# Every screen the previous release linked to must still answer, linked or not.
check_previous_screens() {
	local pass="$1" path status
	login
	for path in "${PREVIOUS_LINKS[@]}"; do
		status=$(fetch "${URL}/${path}")
		if [[ "$status" != 200 ]] || grep -q 'wp-die-message' "$PAGE"; then
			probe finding "removed:screen:${path##*page=}" "${pass}: the previous release had /${path}, which now answers ${status}" || true
		fi
		check_log "${pass}: previous /${path}"
	done
}

# Installs and activates one of the zips to check, and reads the log after each.
install_candidate() {
	local opcache_wait=3  # slightly above opcache.revalidate_freq (2 s) to ensure the cache refreshes
	wp plugin install "${MOUNT}/candidate-$1.zip" "${@:2}" || die "installing the new $1 failed"
	# The command line swapped the files, so the web server's code cache does not know yet and can
	# run an old file beside new ones. It looks again after opcache.revalidate_freq (2 seconds).
	sleep "${opcache_wait}"
	check_log "installing $1"
}

activate_candidate() {
	wp plugin activate "$1" || die "activating $1 failed"
	check_log "activating $1"
}

# Succeeds when given exactly one file (an unmatched pattern is passed through, so it fails).
one_file() {
	[[ $# -eq 1 && -f "$1" ]]
}

# Downloads the released Plume AI and builds Plume Pro from the same release tag, once for both cells.
get_previous() {
	local version="${PREV_VERSION:-}" dir depth=()
	if [[ -z "$version" ]]; then
		version=$(curl -fsS --retry 3 https://api.wordpress.org/plugins/info/1.0/plume.json \
			| node -e 'process.stdout.write( String( JSON.parse( require( "fs" ).readFileSync( 0, "utf8" ) ).version ) )') \
			|| die "could not ask WordPress.org for the released version"
	fi
	[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "not a version number: ${version}"
	echo "Upgrading from ${version}"
	PREVIOUS="$version"
	dir="${WORK}/previous/${version}"
	mkdir -p "$dir"
	if [[ ! -f "${dir}/plume.zip" ]]; then
		curl -fsSL --retry 3 -o "${dir}/plume.zip.part" "https://downloads.wordpress.org/plugin/plume.${version}.zip" \
			|| die "could not download Plume AI ${version}"
		mv "${dir}/plume.zip.part" "${dir}/plume.zip"
	fi
	if [[ ! -f "${dir}/plume-pro.zip" ]]; then
		if ! git -C "$ROOT" rev-parse -q --verify "refs/tags/v${version}" > /dev/null; then
			# Only a shallow clone (CI) gets a shallow fetch: in a full clone it would cut history.
			[[ "$(git -C "$ROOT" rev-parse --is-shallow-repository)" != true ]] || depth=(--depth 1)
			git -C "$ROOT" fetch ${depth[@]+"${depth[@]}"} origin "refs/tags/v${version}:refs/tags/v${version}" \
				|| die "could not fetch the tag v${version}"
		fi
		rm -rf "${dir}/src"
		mkdir -p "${dir}/src"
		git -C "$ROOT" archive "v${version}" plume-pro bin/build-pro.sh src package.json | tar -x -C "${dir}/src" \
			|| die "could not read Plume Pro from v${version}"
		# Pro's bundles are not committed, so build-pro.sh builds them, with this checkout's packages.
		ln -s "${ROOT}/node_modules" "${dir}/src/node_modules"
		bash "${dir}/src/bin/build-pro.sh" || die "could not build Plume Pro ${version}"
		cp "${dir}"/src/dist-pro/plume-pro-*.zip "${dir}/plume-pro.zip"
	fi
	cp "${dir}/plume.zip" "${SHARED}/previous-plume.zip"
	cp "${dir}/plume-pro.zip" "${SHARED}/previous-plume-pro.zip"
}

start_site() {
	local core php who
	if [[ "$CELL" == minimum ]]; then
		php=$(sed -n 's/^ \* Requires PHP:[[:space:]]*//p' "${ROOT}/plume.php")
		core="WordPress/WordPress#$(sed -n 's/^ \* Requires at least:[[:space:]]*//p' "${ROOT}/plume.php")"
	else
		php=$(node -p 'require( process.argv[1] ).phpVersion' "${ROOT}/.wp-env.json")
		core=$(node -p 'require( process.argv[1] ).core' "${ROOT}/.wp-env.json")
	fi
	# Guards against running on whatever versions wp-env picks when a header is not read.
	[[ "$php" =~ ^[0-9]+\.[0-9]+$ && "$core" =~ \#[0-9]+\.[0-9]+ ]] || die "could not read the PHP and WordPress versions"
	echo "Site: PHP ${php}, ${core}"
	cat > "${SITE}/.wp-env.json" <<- JSON
		{
		  "core": "${core}",
		  "phpVersion": "${php}",
		  "plugins": [],
		  "port": 8888,
		  "testsEnvironment": false,
		  "mappings": { "wp-content/install-check": "${SHARED}" },
		  "config": {
		    "WP_DEBUG": true,
		    "WP_DEBUG_DISPLAY": false,
		    "SCRIPT_DEBUG": true,
		    "WP_DEBUG_LOG": "${MOUNT}/debug.log",
		    "WP_HTTP_BLOCK_EXTERNAL": true
		  }
		}
	JSON
	WP_ENV_CONFIG="${SITE}/.wp-env.json" bash "${ROOT}/.github/scripts/wp-env-images.sh" pull || die "could not get the Docker images"
	wpenv start || die "wp-env did not start (is port 8888 free?)"
	wp eval 'echo "Running PHP " . PHP_VERSION . ", WordPress " . get_bloginfo( "version" ) . PHP_EOL;' || die "WP-CLI could not run"

	# Both users that run PHP must be able to write the log, or an empty log would prove nothing.
	for who in cli web; do
		printf '<?php file_put_contents( __DIR__ . "/debug.log", "%s can write\\n", FILE_APPEND );\n' "$who" > "${SHARED}/write-${who}.php"
	done
	wp eval-file "${MOUNT}/write-cli.php" || die "WP-CLI could not run"
	curl -sS --max-time 60 -o /dev/null "${URL}/wp-content/install-check/write-web.php" || die "the site does not answer"
	grep -q 'cli can write' "$LOG" || die "WP-CLI cannot write the debug log"
	grep -q 'web can write' "$LOG" || die "the web server cannot write the debug log"
	rm -f "${SHARED}"/write-*.php
	: > "$LOG"
}

remove_site minimum
remove_site current
trap 'remove_site "$CELL"' EXIT

rm -rf "$SHARED"
mkdir -p "$SITE" "$SHARED"
chmod 777 "$SHARED"
touch "$LOG"
chmod 666 "$LOG"
summary "### Install and upgrade check: ${CELL}"

free=("${ROOT}"/dist/plume-*.zip)
pro=("${ROOT}"/dist-pro/plume-pro-*.zip)
[[ -z "${CANDIDATE_FREE:-}" ]] || free=("$CANDIDATE_FREE")
[[ -z "${CANDIDATE_PRO:-}" ]] || pro=("$CANDIDATE_PRO")
one_file "${free[@]}" || die "expected one Plume AI zip, got: ${free[*]} (build it first)"
one_file "${pro[@]}" || die "expected one Plume Pro zip, got: ${pro[*]} (build it first)"
cp "${free[0]}" "${SHARED}/candidate-plume.zip"
cp "${pro[0]}" "${SHARED}/candidate-plume-pro.zip"
cp "${ROOT}/tests/InstallCheck/probe.php" "${ROOT}/tests/InstallCheck/intentional-changes.php" "$SHARED"

get_previous
start_site

echo "--- Previous release ${PREVIOUS}"
# The released plugins are not being judged, so what they log here is discarded below.
wp plugin install "${MOUNT}/previous-plume.zip" "${MOUNT}/previous-plume-pro.zip" || die "installing the previous release failed"
wp plugin activate plume || die "activating the previous plume failed"
wp plugin activate plume-pro || die "activating the previous plume-pro failed"
# One admin page first, so the previous release creates the tables it only makes on a web request.
login
fetch "${URL}/wp-admin/" > /dev/null
probe seed || die "could not seed the site"
visit_screens
probe snapshot snapshot.json || die "could not take the snapshot"
[[ "$FAILURES" == 0 ]] || die "the site was not set up as intended"
: > "$LOG"

if [[ "$CELL" == minimum ]]; then
	order=(plume plume-pro)
else
	order=(plume-pro plume)
fi

echo "--- Upgrade ${order[0]}"
install_candidate "${order[0]}" --force
for plugin in "${order[@]}"; do
	wp plugin is-active "$plugin" || fail "${plugin} is not active after upgrading ${order[0]}"
done
if [[ "$CELL" == minimum ]]; then
	mixed=old-pro-on-new-free
else
	mixed=new-pro-on-old-free
fi
check_screens "${order[0]} upgraded" "$mixed"
check_previous_screens "${order[0]} upgraded"

echo "--- Upgrade ${order[1]}"
install_candidate "${order[1]}" --force
for plugin in "${order[@]}"; do
	wp plugin is-active "$plugin" || fail "${plugin} is not active after upgrading ${order[1]}"
done
check_screens "both upgraded"
check_previous_screens "both upgraded"
probe compare snapshot.json || true
probe schema save upgraded-structure.json || true
check_log "comparing"

echo "--- Uninstall"
wp plugin deactivate plume-pro || die "deactivating plume-pro failed"
wp plugin deactivate plume || die "deactivating plume failed"
check_log "deactivating"
probe arm-uninstall || true
wp plugin uninstall plume || die "uninstalling plume failed"
check_log "uninstalling"
probe uninstalled || true
wp plugin delete plume-pro || die "deleting plume-pro failed"
check_log "after uninstall"

echo "--- Fresh install"
wp db reset --yes || die "could not empty the database"
wp core install --url="$URL" --title=InstallCheck --admin_user=admin --admin_password=password \
	--admin_email=wordpress@example.com --skip-email || die "could not install WordPress again"
: > "$LOG"
install_candidate plume
activate_candidate plume
check_screens "fresh Plume AI"
install_candidate plume-pro
activate_candidate plume-pro
check_screens "fresh Plume AI and Plume Pro"
# Compared with both installed, because some tables belong to Plume Pro.
probe schema compare upgraded-structure.json || true
check_log "comparing with the fresh install"
probe unused || true
check_log "last step"

echo "--- ${CELL}: ${FAILURES} failure(s) in ${SECONDS}s"
summary "${CELL}: ${FAILURES} failure(s) in ${SECONDS}s"
[[ "$FAILURES" == 0 ]]
