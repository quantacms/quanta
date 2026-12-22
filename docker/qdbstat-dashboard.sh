#!/bin/sh
# supervisord wrapper for the qdb web dashboard.
#
# `qdbstat --dashboard` serves a browser for the index: every node, its place in
# the tree, its links, and the document files themselves, rendered out of the
# shared-memory segment. It answers "what is in the DB" where /metrics answers
# "is the DB healthy". With a token it also exports parts of the site as a
# .tar.gz and, only when switched on, imports one back (see below).
#
# It runs INSIDE this container for the same reason the exporter does: the
# metrics arena is under /tmp/quanta_db, on the container's own filesystem, so
# a sidecar would see an empty directory.
#
# Off unless QUANTA_DB_DASHBOARD_LISTEN is set. supervisord has no conditional
# start, so the opt-out is expressed the way qdbd-run.sh and
# qdbstat-exporter.sh express theirs: exit 0 and let `autorestart = unexpected`
# leave the program in EXITED rather than restart-looping it.
#
# UNLIKE THE EXPORTER, THIS SERVES SITE CONTENT -- node paths and document
# bodies, not counters. Two consequences:
#
#   * the default address is loopback (127.0.0.1:9110), reachable with
#     `kubectl port-forward` but not from the cluster. Binding 0.0.0.0 is
#     possible and has to be typed;
#   * QUANTA_DB_DASHBOARD_TOKEN is required for everything the page loads from
#     the site (the page itself loads without it and asks for it). Unset,
#     qdbstat makes one up at every start and prints the address with it to
#     this log. Loopback is no exception: an address is not access control, and
#     a loopback port is reachable from any web page in the browser through DNS
#     rebinding. Export is off until one is set.
#
# QUANTA_DB_DASHBOARD_BASE_PATH is read by qdbstat itself (not here) and names
# the URL prefix the dashboard is reached at, for an ingress that routes a
# sub-path to this port without stripping it.
#
# Import is the one route that writes, and it is off unless
# QUANTA_DB_DASHBOARD_IMPORT=on AND QUANTA_DB_DASHBOARD_TOKEN is set (qdbstat
# checks both). What an import overwrites or removes goes to the trash bin.
set -e

LISTEN="${QUANTA_DB_DASHBOARD_LISTEN:-}"

case "$LISTEN" in
    ''|off|OFF|0|false|FALSE|no|NO)
        echo "qdbstat-dashboard: disabled (set QUANTA_DB_DASHBOARD_LISTEN=127.0.0.1:9110 to enable)" >&2
        exit 0
        ;;
esac

case "$LISTEN" in
    127.0.0.1:*|localhost:*|[::1]:*) ;;
    *)
        if [ -z "${QUANTA_DB_DASHBOARD_TOKEN:-}" ]; then
            echo "qdbstat-dashboard: WARNING -- listening on $LISTEN with no" \
                 "QUANTA_DB_DASHBOARD_TOKEN. The one made up below is good for every" \
                 "document in the site and changes with every start." >&2
        fi
        ;;
esac

# The trash bin an import moves displaced files into: the site's own, where
# Quanta's deletes and the extension's land, so recovery is done in one place.
# The image keeps its path in the extension's ini (re-pointed per site by
# docker-entrypoint.sh), which qdbstat does not read; without this it would
# fall back to pod-local derived storage, which a restart loses. A value set in
# the environment wins.
INI="${PHP_INI_DIR:-/usr/local/etc/php}/conf.d/quanta-db.ini"
if [ -z "${QUANTA_DB_TRASHBIN_DIR:-}" ] && [ -f "$INI" ]; then
    TRASH=$(sed -n 's/^quanta_db\.trashbin_dir=//p' "$INI" | tail -n 1)
    if [ -n "$TRASH" ]; then
        export QUANTA_DB_TRASHBIN_DIR="$TRASH"
    fi
fi

# Read-only unless import is on: a read-only mapping of the segment and no
# lock held. Like the exporter, a crash loop here would be a bug rather than a
# capacity problem, so supervisord's own restart is the right response and
# there is no throttle of the kind qdbd-run.sh needs.
exec qdbstat --dashboard "$LISTEN" "$@"
