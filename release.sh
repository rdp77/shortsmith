#!/usr/bin/env bash
# Releases the version in shortsmith.php: bash release.sh
# Before: bump the version in shortsmith.php (twice), describe it in CHANGELOG.md, and commit. Needs gh, signed in.
set -euo pipefail
cd "$(dirname "$0")"

stop() {
	echo "Stopped: $1" >&2
	exit 1
}

# Prints the ID of the newest run of a workflow. GitHub needs a few seconds to start one.
run_id() {
	local id
	for _ in $(seq 30); do
		id=$(gh run list --workflow "$1" "${@:2}" --limit 1 --json databaseId --jq '.[0].databaseId // empty')
		[ -z "$id" ] || { echo "$id"; return; }
		sleep 2
	done
	stop "GitHub did not start $1."
}

version=$(sed -n "s/^define( 'SHORTSMITH_VERSION', '\(.*\)' );/\1/p" shortsmith.php)
[ -n "$version" ] || stop 'shortsmith.php has no SHORTSMITH_VERSION.'
grep -qxF " * Version: $version" shortsmith.php || stop "The two versions in shortsmith.php differ."
[ "$(git branch --show-current)" = main ] || stop 'Switch to main first.'
[ -z "$(git status --porcelain)" ] || stop 'Commit your changes first.'
git fetch --quiet --tags origin main
git merge-base --is-ancestor origin/main HEAD || stop 'GitHub has newer commits. Pull first.'
[ -z "$(git tag --list "$version")" ] || stop "$version is released already. Raise the version in shortsmith.php."
notes=$(awk -v start="## [$version]" 'index($0, "## [") == 1 { on = index($0, start) == 1; next } on' CHANGELOG.md)
[ -n "${notes//[[:space:]]/}" ] || stop "CHANGELOG.md says nothing about $version."
php tests/run.php

commit=$(git rev-parse HEAD)
previous=$(git describe --tags --abbrev=0 2>/dev/null || true)
[ -z "$previous" ] || notes+=$'\n\n'"**Full Changelog**: $(gh repo view --json url --jq .url)/compare/$previous...$version"

git push origin main
echo 'Waiting for the tests on GitHub...'
id=$(run_id tests.yml --commit "$commit")
gh run watch "$id" --exit-status >/dev/null || stop "The tests failed, nothing was released: gh run view $id --log-failed"

gh release create "$version" --target "$commit" --title "$version" --notes "$notes"
echo 'Waiting for shortsmith.zip...'
id=$(run_id release.yml --branch "$version")
gh run watch "$id" --exit-status >/dev/null || stop "$version is released, but without shortsmith.zip. Try again: gh run rerun $id"
echo "Released $version with shortsmith.zip."
