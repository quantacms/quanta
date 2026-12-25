#!/bin/sh
# Run with sh tests/pre-push.sh from a development checkout.
set -eu
root=$(cd "$(dirname "$0")/.." && pwd)
checker=${1:-"$root/vendor/bin/phpcs"}
[ -f "$checker" ] || { echo "Install PHPCS with composer install first." >&2; exit 1; }
sandbox=$(mktemp -d)
sandbox=$(cd "$sandbox" && pwd)
trap 'rm -rf "$sandbox"' EXIT
export GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null
export GIT_AUTHOR_NAME=Fixture GIT_COMMITTER_NAME=Fixture
export GIT_AUTHOR_EMAIL=fixture@example.invalid GIT_COMMITTER_EMAIL=fixture@example.invalid

reject() {
    if git push -q origin "$@" >"$sandbox/output" 2>&1; then
        echo "Unexpected successful push: $*" >&2
        exit 1
    fi
    grep -q 'Quanta pre-push:' "$sandbox/output" || { cat "$sandbox/output"; exit 1; }
}

cd "$sandbox"
git init -q --bare remote
git init -q -b main project
cd project
mkdir -p vendor/bin
ln -s "$checker" vendor/bin/phpcs
mkdir .githooks
cp "$root/.githooks/pre-push" "$root/.githooks/check-push.php" .githooks/
cp "$root/.phpcs.xml" .
git config core.hooksPath .githooks
git remote add origin "$sandbox/remote"
good() { printf '<?php\n\necho "ok";\n' > "$1"; }
bad() { printf '<?php function nope(){echo 1;}' > "$1"; }
good sample.php
git add sample.php
git commit -qm 'Valid base'
git push -q origin main
base=$(git rev-parse HEAD)

bad sample.php
git commit -qam 'Bad tip'
good sample.php
reject main
grep -q 'sample.php' "$sandbox/output"
test "$(git --git-dir="$sandbox/remote" rev-parse main)" = "$base"
echo "ok: a clean working file cannot hide a bad commit"

git branch broken
git commit -qam 'Restore style'
git push -q origin main
reject main:refs/heads/clean broken:refs/heads/broken
echo "ok: same path with two different blobs in one push"

git switch -qc series
bad 'broken on first commit.php'
git add 'broken on first commit.php'
git commit -qm 'Bad PHP earlier in the series'
printf 'guide\n' > README
git add README
git commit -qm 'Docs tip'
reject series
grep -q 'broken on first commit.php' "$sandbox/output"
git rm -q 'broken on first commit.php'
git commit -qm 'Remove file'
git push -q origin series
echo "ok: earlier changes count, files deleted at the tip do not"

git switch -qc feature main
printf 'guide\n' > README
git add README
git commit -qm Docs
mv vendor/bin/phpcs vendor/bin/saved
git push -q origin feature
good 'new [item].inc'
git add -- 'new [item].inc'
git commit -qm 'Add include'
reject feature
grep -q 'composer install' "$sandbox/output"
mv vendor/bin/saved vendor/bin/phpcs
git push -q origin feature
git mv 'new [item].inc' 'renamed.inc'
bad renamed.inc
git commit -qam 'Rename and edit include'
reject feature
grep -q 'renamed.inc' "$sandbox/output"
git push -q origin :refs/heads/feature
echo "ok: docs-only branches, missing PHPCS, literal paths and ref deletion"

mkdir -p sites
git init -q -b main sites/demo
cd sites/demo
ln -s ../../../.githooks .git/shared-hooks
git config core.hooksPath .git/shared-hooks
git remote add origin "$sandbox/remote"
bad 'two words.inc'
git add 'two words.inc'
git commit -qm 'Broken site'
reject main:refs/heads/site
grep -q 'two words.inc' "$sandbox/output"
good 'two words.inc'
git commit -qam 'Fix site'
git push -q origin main:refs/heads/site
echo "ok: nested site uses shared checker and validates the final tip"
