#!/bin/sh
# Run with sh tests/phpcs-pre-push.sh after installing Composer dev dependencies.
set -eu
root=$(cd "$(dirname "$0")/.." && pwd)
tmp=$(mktemp -d "${TMPDIR:-/tmp}/quanta-phpcs.XXXXXXXX")
trap 'rm -rf "$tmp"' EXIT
unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_COMMON_DIR GIT_OBJECT_DIRECTORY
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
cd "$tmp"
git init -q --template=
git config core.hooksPath /dev/null
git config user.name 'Hook Test'
git config user.email 'hook@example.invalid'
mkdir src .githooks
cp "$root/.githooks/pre-push" "$root/.githooks/phpcs-push.php" .githooks/
cp "$root/.phpcs.xml" .
ln -s "$root/vendor" vendor
zero=0000000000000000000000000000000000000000

snapshot() {
    git add -- src .githooks .phpcs.xml "$@"
    git commit -qm fixture
    git rev-parse HEAD
}

update() {
    printf 'refs/heads/%s %s refs/heads/%s %s\n' "${3:-main}" "$2" "${3:-main}" "$1"
}

expect() {
    result=allow
    sh .githooks/pre-push origin unused >hook.log 2>&1 || result=block
    if [ "$result" != "$1" ]; then
        echo "FAIL $2 (expected $1, got $result)" >&2
        cat hook.log >&2
        exit 1
    fi
    echo "ok - $2"
}

printf '<?php\n\n$a=1;\n' >src/a.php
legacy=$(snapshot)
update "$zero" "$legacy" | expect block 'invalid initial commit'

printf '<?php\n\necho 1;\n$a=1;\n' >src/a.php
shifted=$(snapshot)
update "$legacy" "$shifted" | expect allow 'existing violation moved down'

echo '$a=1;' >>src/a.php
duplicate=$(snapshot)
printf '<?php\n\necho 1;\n' >src/a.php
update "$shifted" "$duplicate" | expect block 'duplicate violation despite clean worktree'

cp src/a.php src/new.php
clean=$(snapshot)
echo '$a=1;' >>src/new.php
update "$duplicate" "$clean" | expect allow 'valid new PHP file despite dirty worktree'
{ update "$duplicate" "$clean" good; update "$shifted" "$duplicate" bad; } |
    expect block 'second ref contains errors'

mv src/new.php 'src/with spaces.INC'
git show "$clean:src/new.php" >src/new.php
inc=$(snapshot)
update "$clean" "$inc" | expect block 'uppercase INC extension and spaces'

git update-ref refs/remotes/origin/main "$shifted"
update "$zero" "$duplicate" | expect block 'new branch from tracked main'
update "$zero" "$clean" | expect allow 'first push of a clean topic branch'

# Real push to an isolated bare repository. The failed update must leave
# the destination branch on the clean commit.
git init -q --bare --template= destination.git
git config core.hooksPath .githooks
git push -q ./destination.git "$clean:refs/heads/review"
if git push -q ./destination.git "$inc:refs/heads/review" >hook.log 2>&1; then
    echo 'FAIL real push allowed a broken include' >&2
    exit 1
fi
grep -q 'with spaces.INC:' hook.log
test "$(git --git-dir=destination.git rev-parse refs/heads/review)" = "$clean"
echo 'ok - local push accepted, then rejected without moving the branch'

unlink vendor
echo docs >README.md
docs=$(snapshot README.md)
update "$inc" "$docs" | expect allow 'documentation without PHPCS'
update "$docs" "$zero" | expect allow 'ref deletion without PHPCS'
git rm -q 'src/with spaces.INC'
deleted=$(snapshot)
update "$docs" "$deleted" | expect allow 'file deletion without PHPCS'
update "$duplicate" "$clean" | expect block 'missing PHPCS on PHP change'
