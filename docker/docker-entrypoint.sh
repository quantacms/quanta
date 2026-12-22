#!/bin/bash
#
# ── Quanta CMS container entrypoint ───────────────────────────────────────────
# Site-agnostic first-boot setup for a Quanta container, run as root before the
# CMD (supervisord: qdbd + php-fpm + nginx) takes over:
#
#   * PHP error display, driven by IS_PRODUCTION
#   * the quanta_db extension kill switch (QUANTA_DB_ENABLED)
#   * the site .env, the writable directories Quanta expects (db/_users,
#     db/_translations, the jobs queue, static/tmp/…) and the derived-data dir
#     qdbd and the extension share
#   * host-alias symlinks so one site dir serves every name it is reached under
#   * the ownership fixes php-fpm (www-data) needs on all of the above
#   * the CSS/JS bundles the image built (see quanta-build-assets)
#   * the doctor passes over the site's data (see QUANTA_BOOT_* below)
#   * the php-fpm pool, sized from the container's own cgroup limits
#     (see php-fpm-autotune.sh)
#
# Nothing here is application specific: everything is derived from QUANTA_SITE.
# Downstream application images that need extra start-up steps drop a *.sh file
# into /docker-entrypoint.d/ (see "Hooks" below) rather than replacing this
# script — replacing it means re-implementing all of the above.
#
# Environment:
#   QUANTA_DIR         Quanta source root                (default /var/www/quanta)
#   QUANTA_SITE        canonical site dir under sites/   (default localhost)
#   IS_PRODUCTION      false/0 → PHP errors shown in the pages, for development
#                                                        (default: not shown)
#   QUANTA_DB_ENABLED  0/off/false/no → unload quanta_db.so and run the legacy
#                      filesystem access paths           (default 1)
#   SITE_ALIASES       comma-separated extra hostnames symlinked to the site
#   QUANTA_ASSETS_DIR  image dir holding the CSS/JS bundles built at build time
#                            (default /usr/local/share/quanta/assets)
#   QUANTA_BOOT_CLEAR_CACHE
#                      run `doctor <site> clear_cache` on start (default 1)
#   QUANTA_BOOT_CHECK  run `doctor <site> check` on start      (default 0)
#   QUANTA_LOG_LEVEL   lowest application log level written (default info);
#                      read by PHP (Logger), not by this script
#   QUANTA_LOG_OUTPUT  application log target: stderr/stdout/error_log/<path>
#                                                        (default stderr)
#   QUANTA_FPM_*       php-fpm pool sizing; see php-fpm-autotune.sh for the
#                      full set. QUANTA_FPM_AUTOTUNE=off keeps the image's
#                      static pool defaults.
#
# Hooks:
#   Every /docker-entrypoint.d/*.sh is **sourced** (not executed), in shell glob
#   order, after the generic setup and before the ownership pass and the exec.
#   Sourcing means a hook can `export` variables into supervisord's environment
#   (the way the QUANTA_DB_ENABLED switch exports QUANTA_DB_DAEMON below), and
#   that `set -e` still applies — a failing hook aborts the container start.
#   Anything a hook creates under the site dir is picked up by the ownership
#   pass that follows, so hooks do not need to chown what they write.
set -e

QUANTA_DIR="${QUANTA_DIR:-/var/www/quanta}"
QUANTA_SITE="${QUANTA_SITE:-localhost}"
QUANTA_ASSETS_DIR="${QUANTA_ASSETS_DIR:-/usr/local/share/quanta/assets}"
SITE_DIR="$QUANTA_DIR/sites/$QUANTA_SITE"

# Errors hold paths and values of the site: anyone sees them where they are
# shown, so that has to be asked for. They are in the log either way.
case "$IS_PRODUCTION" in
    false|FALSE|0|no|NO|off|OFF) display_errors=On ;;
    *)                           display_errors=Off ;;
esac
{
    echo "display_errors = $display_errors"
    echo "display_startup_errors = $display_errors"
} > /usr/local/etc/php/conf.d/zz-display-errors.ini

# quanta_db extension kill switch. Set QUANTA_DB_ENABLED=0 to run the app the
# legacy way: we remove the extension's php.ini so the .so is never loaded, and
# the PHP shims detect the missing QuantaDb class and fall back to the legacy
# filesystem access paths.
case "${QUANTA_DB_ENABLED:-1}" in
    false|FALSE|0|off|no|OFF|NO)
        echo "quanta_db extension DISABLED (QUANTA_DB_ENABLED=$QUANTA_DB_ENABLED); using legacy file access."
        rm -f /usr/local/etc/php/conf.d/quanta-db.ini
        # With no extension mapping the segment, the daemon has nothing to serve.
        # supervisord is exec'd from this script, so this export reaches its
        # qdbd-run.sh wrapper, which then exits cleanly instead of starting qdbd.
        export QUANTA_DB_DAEMON=off
        ;;
esac

# The image bakes the canonical site dir into quanta-db.ini (quanta_db.root, read
# by the extension) and QUANTA_DB_ROOT (read by qdbd and qdbstat) at the default
# site name. Re-point both when the site is named something else, so extension,
# daemon and this script all agree on one site dir. The trashbin is per-site too
# (Environment->dir['trashbin'] = static/tmp/<site>/trashbin), so it moves with it.
if [ "$QUANTA_SITE" != "localhost" ]; then
    if [ -f /usr/local/etc/php/conf.d/quanta-db.ini ]; then
        sed -i "s#^quanta_db.root=.*#quanta_db.root=$SITE_DIR#" \
            /usr/local/etc/php/conf.d/quanta-db.ini
        sed -i "s#^quanta_db.trashbin_dir=.*#quanta_db.trashbin_dir=$QUANTA_DIR/static/tmp/$QUANTA_SITE/trashbin#" \
            /usr/local/etc/php/conf.d/quanta-db.ini
    fi
    export QUANTA_DB_ROOT="$SITE_DIR"
fi

# Link or create .env for the site. A root-level .env (mounted secret, compose
# env file) wins; otherwise seed one from the site's env.example if it ships one.
if [ -f "$QUANTA_DIR/.env" ]; then
    ln -sf "$QUANTA_DIR/.env" "$SITE_DIR/.env"
elif [ ! -f "$SITE_DIR/.env" ] && [ -f "$SITE_DIR/env.example" ]; then
    echo "Creating .env from env.example..."
    cp "$SITE_DIR/env.example" "$SITE_DIR/.env"
fi

# Ensure writable directories exist. Quanta resolves users and translations under
# db/ (Environment->dir['users'] = db/_users, Localization = db/_translations), so
# they live inside the db volume. Do NOT create the old top-level _users /
# _translations dirs: nodePath() locates node folders with `find docroot/`, and a
# stale empty docroot/_users alongside db/_users yields a duplicate-folder warning
# and ambiguous resolution.
mkdir -p "$SITE_DIR/db/_users"
mkdir -p "$SITE_DIR/db/_translations"
mkdir -p "$QUANTA_DIR/static/tmp/$QUANTA_SITE/files"
mkdir -p "$QUANTA_DIR/static/tmp/$QUANTA_SITE/thumbs"

# PHP session directory. When running multiple pods this is a shared volume
# (hostPath) so all pods read/write the same sessions. The mount is created
# root-owned, so ensure the php-fpm workers (www-data) can write to it.
mkdir -p /var/lib/php/sessions
chown www-data:www-data /var/lib/php/sessions

# Job queue directories (JobsFactory / Job::DIR_*) are hostPath mounts created
# root-owned; the php-fpm workers write to them during requests, so make sure
# www-data owns them.
for d in _jobs_todo _jobs_done _jobs_unknown; do
    mkdir -p "$SITE_DIR/jobs/$d"
    chown www-data:www-data "$SITE_DIR/jobs/$d"
done

# Symlink common host aliases so Quanta and the nginx per-host aliases (/files/,
# /assets/, /thumbs/, ... all resolve through sites/$host) work for every name
# the site is reached under. Stale real directories from previous runs are
# replaced with symlinks.
ALIASES=""
if [ "$QUANTA_SITE" = "localhost" ]; then
    # Dev conveniences for the default site name: the loopback IP, plus the
    # ":8080" host:port forms. nginx's $host carries no port, so those exist
    # only for PHP-side lookups that read HTTP_HOST verbatim.
    ALIASES="127.0.0.1 localhost:8080 127.0.0.1:8080"
fi
if [ -n "$SITE_ALIASES" ]; then
    for extra in $(echo "$SITE_ALIASES" | tr ',' ' '); do
        ALIASES="$ALIASES $extra"
    done
fi

for alias in $ALIASES; do
    target="$QUANTA_DIR/sites/$alias"
    if [ ! -L "$target" ]; then
        rm -rf "$target"
        ln -s "$QUANTA_SITE" "$target"
    fi
    tmp_target="$QUANTA_DIR/static/tmp/$alias"
    if [ ! -L "$tmp_target" ]; then
        rm -rf "$tmp_target"
        ln -s "$QUANTA_SITE" "$tmp_target"
    fi
done

# doctor runs the site's modules and reads the class map, and www-data can write
# both. So it runs as www-data below: as root it would give root to anyone who got
# to write there. The directories it writes to may just have been created as root
# on a fresh volume; what is in them is www-data's already, or is made so by the
# ownership pass at the end.
chown -h www-data:www-data "$SITE_DIR" "$SITE_DIR/db" "$SITE_DIR/db/_users" \
    "$SITE_DIR/db/_translations" "$QUANTA_DIR/static" "$QUANTA_DIR/static/tmp" \
    "$QUANTA_DIR/static/tmp/$QUANTA_SITE" \
    "$QUANTA_DIR/static/tmp/$QUANTA_SITE/files" \
    "$QUANTA_DIR/static/tmp/$QUANTA_SITE/thumbs"

# Derived-data dir for locks, trashbin and the metrics arena (the shared-memory
# data segment itself lives on tmpfs, /dev/shm). Pre-create + chown so both qdbd
# and the php-fpm workers (all www-data) can write. It must exist before qdbd
# starts, which it does: supervisord only comes up when this script execs below.
# No index to build here — qdbd loads the whole tree into shared memory on start.
mkdir -p /tmp/quanta_db
chown -R www-data:www-data /tmp/quanta_db 2>/dev/null || true

# Replace the class map with the map of this image's code. Not by deleting it:
# static/ is shared with the containers still running the previous release, a
# request of theirs would rebuild a missing map from THEIR code first, and this
# container would then keep that map, without the classes its release added.
# doctor swaps the new map in whole, so the old containers never find it missing
# and read the new one until they stop. If doctor fails, the map is deleted and
# the first request builds it, as before.
(cd "$QUANTA_DIR" && gosu www-data php doctor "$QUANTA_SITE" class_map 2>&1) \
    || rm -f "$QUANTA_DIR/static/tmp/$QUANTA_SITE/class_map.dat"

# Install the CSS/JS bundles the image built (quanta-build-assets, see the
# Dockerfile) into the site's tmp dir, which is where the CMS reads them from.
# Aggregating and minifying them here — as `doctor check` used to do on every
# start — is pure repeated work: they come from the modules' assets, which are
# baked in. static/ is a volume, so the copy still has to happen per site.
#
# Skipped when the file is already the image's, so a plain restart writes
# nothing at all; and done through a rename, so the php-fpm workers (which
# inline css.min.css on every render) can never read a half-written file.
if [ -d "$QUANTA_ASSETS_DIR" ]; then
    for asset in css.min.css js.min.js; do
        baked="$QUANTA_ASSETS_DIR/$asset"
        live="$QUANTA_DIR/static/tmp/$QUANTA_SITE/files/$asset"
        [ -f "$baked" ] || continue
        if cmp -s "$baked" "$live"; then
            continue
        fi
        # As www-data, whose directory it is: root would follow a link left
        # there under the name of the new file.
        gosu www-data cp "$baked" "$live.new.$$"
        gosu www-data mv -f "$live.new.$$" "$live"
        echo "Installed $asset from the image."
    done
fi

# Doctor passes over the site. Both work on the site's *data*, which lives in
# volumes every pod shares, so neither can be baked into the image — but neither
# is a requirement for serving traffic either, so both are switchable:
#
#   clear_cache  drops the cached node paths and every generated thumbnail, so a
#                site whose content changed while the container was down comes up
#                consistent. On by default. Note the thumbnails it deletes are
#                also the ones the *other* running pods are serving, and they are
#                regenerated one expensive request at a time.
#   check        walks every symlink in the site and repairs the broken ones, and
#                rebuilds the bundles installed above. That is a repair pass, not
#                a start-up requirement: it costs seconds on a large site (it was
#                ~80% of this script's runtime), every pod redoes the same work,
#                and it writes to the shared volume while the running pods read
#                from it. Off by default — run it on demand
#                (`php doctor <site> check`) or from a scheduled job; set
#                QUANTA_BOOT_CHECK=1 for the old start-up behaviour.
cd "$QUANTA_DIR"
case "${QUANTA_BOOT_CLEAR_CACHE:-1}" in
    false|FALSE|0|off|no|OFF|NO)
        echo "Skipping doctor clear_cache (QUANTA_BOOT_CLEAR_CACHE=$QUANTA_BOOT_CLEAR_CACHE)."
        ;;
    *)
        echo "Running Quanta doctor (clear_cache) for site '$QUANTA_SITE'..."
        gosu www-data php doctor "$QUANTA_SITE" clear_cache 2>&1 || true
        ;;
esac

case "${QUANTA_BOOT_CHECK:-0}" in
    true|TRUE|1|on|yes|ON|YES)
        echo "Running Quanta doctor (check) for site '$QUANTA_SITE'..."
        gosu www-data php doctor "$QUANTA_SITE" check 2>&1 || true
        ;;
esac

# Doctor writes this file at the end of every run, and DoctorTimestamp (the ?<ts>
# cache buster on the site's assets) is its mtime. With both passes above off it
# would never be created on a fresh volume, so seed it here.
gosu www-data touch "$QUANTA_DIR/static/tmp/$QUANTA_SITE/doctor_recipe.txt"

# Application-specific start-up steps. See "Hooks" in the header.
if [ -d /docker-entrypoint.d ]; then
    for hook in /docker-entrypoint.d/*.sh; do
        [ -e "$hook" ] || continue
        echo "Running entrypoint hook: $hook"
        # shellcheck source=/dev/null
        . "$hook"
    done
fi

# Size the php-fpm pool from the CPU and memory this container was actually
# given. Run after the hooks so one can still pin QUANTA_FPM_MAX_CHILDREN, and
# before the exec so php-fpm reads the result on its first start.
#
# The fragment is written to a temp file and renamed into place: php-fpm globs
# the pool dir at startup, and a half-written file there is a failed start of
# the whole web tier rather than one bad request. A non-zero exit leaves no file
# at all, which is the safe outcome -- the image's zz-quanta.conf defaults stand
# and the container still serves.
if [ -x /usr/local/bin/php-fpm-autotune.sh ]; then
    _pool=/usr/local/etc/php-fpm.d/zzy-autotune.conf
    if /usr/local/bin/php-fpm-autotune.sh > "$_pool.new.$$"; then
        if [ -s "$_pool.new.$$" ]; then
            mv -f "$_pool.new.$$" "$_pool"
        else
            # Autotune declined (QUANTA_FPM_AUTOTUNE=off). Drop any fragment a
            # previous start left behind, so turning it off actually turns it off.
            rm -f "$_pool.new.$$" "$_pool"
        fi
    else
        echo "php-fpm-autotune failed; keeping the image's static pool defaults." >&2
        rm -f "$_pool.new.$$"
    fi
fi

# Final ownership pass for the php-fpm workers, after doctor and the hooks have
# had their chance to create files as root. Recursive over the site (db, jobs and
# the rest) and over static (class map, thumbs, tmp files).
chown -R www-data:www-data "$SITE_DIR"
chown -R www-data:www-data "$QUANTA_DIR/static"

# The quanta_db daemon (qdbd) is NOT started here: it is a supervisord program
# (docker/qdbd-run.sh), which honours the QUANTA_DB_DAEMON opt-out
# (off|0|false|no). Starting it here as well would give two daemons writing the
# same shared-memory segment. If it is disabled or dies, the extension detects
# the stale heartbeat and serves from its walk-snapshot fallback automatically,
# so nginx/php-fpm serve regardless.

echo "Quanta site '$QUANTA_SITE' is ready."

# Hand over to the CMD — supervisord, which runs qdbd, php-fpm and nginx.
exec "$@"
