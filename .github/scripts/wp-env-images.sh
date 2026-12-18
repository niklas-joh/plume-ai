#!/usr/bin/env bash
# Gets the Docker images that wp-env needs, without relying on Docker Hub alone.
#
# Usage:
#   .github/scripts/wp-env-images.sh pull     before `wp-env start`, in every job that starts it
#   .github/scripts/wp-env-images.sh mirror   in mirror-wp-env-images.yml, to refresh the copies
#
# Why: Docker Hub counts anonymous pulls per IP address, and GitHub's runners share addresses
# with every other project, so on a busy evening the pull is refused (429 Too Many Requests)
# before a single test has run. wp-env tolerates a failed pull only when the image is already
# on the machine, and on a fresh runner it never is.
#
# pull:   for each image, take the copy from GitHub's own container registry (ghcr.io), which
#         does not count against Docker Hub and is free for a public package. Tag it with the
#         name wp-env expects, so the image is already on the machine when wp-env starts. (wp-env
#         still asks Docker Hub for its images itself, but treats a refusal as harmless when
#         they are already local, which is exactly the case this script creates.) If the copy
#         is not there, pull from Docker Hub and retry with a growing pause between tries.
# mirror: pull each image from Docker Hub (with the same retries) and push it to ghcr.io under
#         the repository owner. Needs GITHUB_TOKEN with `packages: write`.
#
# The list below is what @wordpress/env builds its containers from: the database image (its
# default MariaDB version, `lts`, unless .wp-env.json sets mariadbVersion) and the WordPress and
# WP-CLI images for the PHP version in .wp-env.json. The test next to this file checks it against
# the @wordpress/env version in package-lock.json, so a version bump that changes an image fails
# the script tests instead of quietly bringing the Docker Hub pulls back.
#
# Environment (all optional): PULL_ATTEMPTS (5), PULL_FIRST_PAUSE (15, seconds, doubled after
# each failure), PUSH_ATTEMPTS (3), PUSH_FIRST_PAUSE (10), MIRROR_REGISTRY (ghcr.io), DOCKER (docker), plus GITHUB_TOKEN, GITHUB_ACTOR,
# GITHUB_REPOSITORY and GITHUB_REPOSITORY_OWNER, which GitHub Actions sets.

set -uo pipefail

MODE="${1:-}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
DOCKER="${DOCKER:-docker}"
ATTEMPTS="${PULL_ATTEMPTS:-5}"
FIRST_PAUSE="${PULL_FIRST_PAUSE:-15}"
PUSH_ATTEMPTS="${PUSH_ATTEMPTS:-3}"
PUSH_FIRST_PAUSE="${PUSH_FIRST_PAUSE:-10}"
REGISTRY="${MIRROR_REGISTRY:-ghcr.io}"
OWNER="${GITHUB_REPOSITORY_OWNER:-niklas-joh}"
OWNER="${OWNER,,}"
REPO_URL="https://github.com/${GITHUB_REPOSITORY:-niklas-joh/plume-ai}"
WP_ENV_CONFIG="${WP_ENV_CONFIG:-${ROOT}/.wp-env.json}"

# Prints "<name wp-env uses> <name of the copy>" for each image, one per line.
list_images() {
	local php wp cli
	php="$(node -p "require(process.argv[1]).phpVersion || ''" "${WP_ENV_CONFIG}")" || return 1
	# It ends up in an image name and a Dockerfile, so accept nothing but a version number.
	if [ -n "${php}" ] && ! [[ "${php}" =~ ^[0-9]+\.[0-9]+$ ]]; then
		echo "::error::phpVersion in ${WP_ENV_CONFIG} is not a version like 8.3: ${php}" >&2
		return 1
	fi
	if [ -n "${php}" ]; then
		wp="php${php}"
		cli="cli-php${php}"
	else
		wp="latest"
		cli="cli"
	fi
	echo "mariadb:lts wp-env-mariadb:lts"
	echo "wordpress:${wp} wp-env-wordpress:${wp}"
	echo "wordpress:${cli} wp-env-wordpress:${cli}"
}

# retry <attempts> <first pause> <command...>: runs the command until it works, pausing 15 s,
# 30 s, 60 s and so on between tries. Returns 1 once the attempts are used up.
retry() {
	local attempts="$1" pause="$2" n=1
	shift 2
	until "$@"; do
		if [ "${n}" -ge "${attempts}" ]; then
			return 1
		fi
		echo "Try ${n} of ${attempts} failed, waiting ${pause}s: $*" >&2
		sleep "${pause}"
		pause=$((pause * 2))
		n=$((n + 1))
	done
}

pull_all() {
	local hub name mirror images failed=0
	images="$(list_images)" || {
		echo "::error::Could not work out the images from ${WP_ENV_CONFIG}."
		return 1
	}
	while read -r hub name; do
		mirror="${REGISTRY}/${OWNER}/${name}"
		# One try only: a missing copy is not worth waiting for, Docker Hub is the fallback.
		if "${DOCKER}" pull --quiet "${mirror}" > /dev/null 2>&1 \
			&& "${DOCKER}" tag "${mirror}" "${hub}" > /dev/null; then
			echo "${hub}: taken from ${mirror}"
			continue
		fi
		echo "::notice::${mirror} is not available, pulling ${hub} from Docker Hub instead."
		if retry "${ATTEMPTS}" "${FIRST_PAUSE}" "${DOCKER}" pull --quiet "${hub}" > /dev/null; then
			echo "${hub}: taken from Docker Hub"
		else
			echo "::error::Could not get ${hub} from ${REGISTRY} or Docker Hub after ${ATTEMPTS} tries."
			failed=1
		fi
	done <<< "${images}"
	return "${failed}"
}

mirror_all() {
	local hub name mirror dir images failed=0
	images="$(list_images)" || {
		echo "::error::Could not work out the images from ${WP_ENV_CONFIG}."
		return 1
	}
	if [ -z "${GITHUB_TOKEN:-}" ]; then
		echo "::error::GITHUB_TOKEN is not set, so there is nothing to sign in to ${REGISTRY} with."
		return 1
	fi
	if ! printf '%s' "${GITHUB_TOKEN}" \
		| "${DOCKER}" login "${REGISTRY}" --username "${GITHUB_ACTOR:-github-actions}" --password-stdin > /dev/null; then
		echo "::error::Could not sign in to ${REGISTRY}."
		return 1
	fi
	while read -r hub name; do
		mirror="${REGISTRY}/${OWNER}/${name}"
		if ! retry "${ATTEMPTS}" "${FIRST_PAUSE}" "${DOCKER}" pull --quiet "${hub}" > /dev/null; then
			echo "::error::Could not pull ${hub} from Docker Hub, so ${mirror} keeps its old copy."
			failed=1
			continue
		fi
		# The source label links the package to this repository, which is what lets the
		# repository's own token publish it. The base image's layers are reused, so only a
		# few bytes are new.
		dir="$(mktemp -d)"
		{
			echo "FROM ${hub}"
			echo "LABEL org.opencontainers.image.source=\"${REPO_URL}\""
			echo "LABEL org.opencontainers.image.description=\"Copy of ${hub} for CI, refreshed daily. See .github/scripts/wp-env-images.sh.\""
		} > "${dir}/Dockerfile"
		if "${DOCKER}" build --quiet --tag "${mirror}" "${dir}" > /dev/null \
			&& retry "${PUSH_ATTEMPTS}" "${PUSH_FIRST_PAUSE}" "${DOCKER}" push --quiet "${mirror}" > /dev/null; then
			echo "${hub}: copied to ${mirror} (from $("${DOCKER}" inspect --format '{{index .RepoDigests 0}}' "${hub}" 2> /dev/null || echo 'unknown digest'))"
		else
			echo "::error::Could not publish ${mirror}."
			failed=1
		fi
		rm -rf "${dir}"
	done <<< "${images}"
	return "${failed}"
}

case "${MODE}" in
	pull) pull_all ;;
	mirror) mirror_all ;;
	*)
		echo "Usage: $0 pull|mirror" >&2
		exit 2
		;;
esac
