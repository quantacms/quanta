#!/bin/sh
#
# End-to-end test for .githooks/pre-push.
#
# Builds a scratch repository whose vendor/bin/phpcs is a stub that fails on
# a marker string, then asserts that the hook allows clean pushes and blocks
# pushes containing the marker. No composer install or real PHPCS is needed.
#
# Usage: sh tests/pre-push.sh

set -u

root=$(cd "$(dirname "$0")/.." && pwd)

stub=$(mktemp -d)
sandbox=$(mktemp -d)
trap 'rm -rf "$stub" "$sandbox"' EXIT INT TERM

pass=0
fail=0

ok() { echo "ok    - $1"; pass=$((pass + 1)); }
bad() { echo "FAIL  - $1"; fail=$((fail + 1)); }

# --- scratch Quanta root with a stub PHPCS ---
mkdir -p "$stub/vendor/bin"
cat > "$stub/vendor/bin/phpcs" <<'STUB'
#!/bin/sh
# Stub PHPCS: fails when the checked content contains the marker string.
input=$(cat)
case "$input" in
    *PHPCS_FAIL*)
        echo "STUB PHPCS: 1 ERROR"
        exit 2
        ;;
esac
exit 0
STUB
chmod +x "$stub/vendor/bin/phpcs"
cp "$root/.phpcs.xml" "$stub/.phpcs.xml"

# --- sandbox repository ---
git init -q --bare "$sandbox/remote"
git init -q -b master "$sandbox/project"
cd "$sandbox/project" || exit 1
git config user.name "Hook Test"
git config user.email "hook-test@example.invalid"
git config core.hooksPath .githooks
git remote add origin "$sandbox/remote"
mkdir .githooks src
cp "$root/.githooks/pre-push" .githooks/pre-push
cp -r "$stub/vendor" vendor
cp "$stub/.phpcs.xml" .phpcs.xml

assert_allowed() {
    if git push -q origin "$1" 2>"$sandbox/err"; then
        ok "$2"
    else
        bad "$2 (unexpectedly blocked)"
        cat "$sandbox/err" >&2
    fi
}

assert_blocked() {
    if git push -q origin "$1" 2>"$sandbox/err"; then
        bad "$2 (unexpectedly allowed)"
    elif grep -q "Quanta pre-push" "$sandbox/err"; then
        ok "$2"
    else
        bad "$2 (blocked without the Quanta message)"
        cat "$sandbox/err" >&2
    fi
}

# 1. the first push of a brand-new master has no base to diff against:
#    the hook skips with a notice (documented behaviour)
printf '<?php\necho "ok";\n' > src/alpha.php
git add -A
git commit -qm "base: clean"
if git push -q origin master 2>"$sandbox/err"; then
    if grep -q "skipping PHPCS check" "$sandbox/err"; then
        ok "first push with no base is skipped with a notice"
    else
        bad "first push allowed but without the skip notice"
        cat "$sandbox/err" >&2
    fi
else
    bad "first push with no base should be allowed (unexpectedly blocked)"
    cat "$sandbox/err" >&2
fi

# 2. a clean PHP push is allowed AND actually checked
printf '<?php\necho "more";\n' > src/gamma.php
git add src/gamma.php
git commit -qm "clean addition"
if git push -q origin master >"$sandbox/out" 2>"$sandbox/err"; then
    if grep -q "1 PHP file(s) passed PHPCS" "$sandbox/out" "$sandbox/err"; then
        ok "clean PHP push is allowed and actually checked"
    else
        bad "clean PHP push allowed but PHPCS did not run"
        cat "$sandbox/out" "$sandbox/err" >&2
    fi
else
    bad "clean PHP push (unexpectedly blocked)"
    cat "$sandbox/err" >&2
fi

# 3. marker at the pushed tip blocks the push
printf '<?php\necho "PHPCS_FAIL";\n' > src/alpha.php
git commit -qam "bad: marker at tip"
assert_blocked master "failing PHP at the tip blocks the push"

# 4. a fixed tip is allowed even though history contains the bad commit
printf '<?php\necho "fixed";\n' > src/alpha.php
git commit -qam "fix: clean again"
assert_allowed master "clean tip over bad history is allowed"

# 5. non-PHP changes never invoke PHPCS
echo "hello" > src/notes.txt
git add src/notes.txt
git commit -qm "text only"
assert_allowed master "non-PHP change is allowed"

# 6. deleting a failing file allows the push (deleted files are not checked)
printf '<?php\necho "PHPCS_FAIL";\n' > src/doomed.php
git add src/doomed.php
git commit -qm "add doomed"
git rm -q src/doomed.php
git commit -qm "remove doomed"
assert_allowed master "deleting the failing file allows the push"

# 7. new branch: marker file blocks
git checkout -qb feature
printf '<?php\necho "PHPCS_FAIL";\n' > src/beta.php
git add src/beta.php
git commit -qm "feature: bad"
assert_blocked feature "new branch containing the marker is blocked"

# 8. new branch: clean file is allowed
printf '<?php\necho "fine now";\n' > src/beta.php
git commit -qam "feature: fix beta"
assert_allowed feature "clean new branch is allowed"

# 9. missing PHPCS fails closed with instructions
git checkout -q master
mv vendor vendor.hidden
printf '<?php\necho "PHPCS_FAIL";\n' > src/delta.php
git add src/delta.php
git commit -qm "no vendor"
if git push -q origin master 2>"$sandbox/err"; then
    bad "missing PHPCS blocks the push (unexpectedly allowed)"
elif grep -q "vendor/bin/phpcs not found" "$sandbox/err"; then
    ok "missing PHPCS blocks the push with instructions"
else
    bad "missing PHPCS blocks the push (wrong message)"
    cat "$sandbox/err" >&2
fi
mv vendor.hidden vendor

echo
echo "passed: $pass  failed: $fail"
[ "$fail" -eq 0 ]
