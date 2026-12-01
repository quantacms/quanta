/* qdb browser.
 *
 * Talks only to this server's /api/* routes. Everything it renders comes from
 * the shared-memory segment, so what you see here is what a PHP worker would
 * be served -- not what is on disk. (Export / import is the exception: it
 * works on the files, see below.)
 *
 * No innerHTML is used for anything derived from the index: node names, paths
 * and document contents are site data, and a browser that pasted them into
 * markup would be one crafted node name away from executing them.
 */
"use strict";

/* The access token, when the server is configured with one. It comes from
   the page URL (`?token=`, for a link pasted into a browser) or from the
   sign-in card the page shows when the API answers 401, which keeps it for
   this tab -- or this browser, if asked -- so a reload does not ask again.
   Kept out of the DOM so it is not copied into anything rendered. */
const tokenStore = {
  // Per path: dashboards mounted under different prefixes of one origin are
  // different servers with different secrets.
  key: "qdb-dashboard-token:" + location.pathname,
  get() {
    try { return sessionStorage.getItem(this.key) || localStorage.getItem(this.key); } catch { return null; }
  },
  set(t, remember) {
    this.clear();
    try { (remember ? localStorage : sessionStorage).setItem(this.key, t); } catch { /* storage off: this page only */ }
  },
  clear() {
    try { sessionStorage.removeItem(this.key); localStorage.removeItem(this.key); } catch { /* nothing kept */ }
  },
};
const URL_TOKEN = new URLSearchParams(location.search).get("token");
let TOKEN = URL_TOKEN || tokenStore.get();
let tokenFrom = URL_TOKEN ? "url" : TOKEN ? "store" : null;

/* The token goes as an Authorization header wherever the page can set one, so
   it stays out of URLs and the access logs they end up in. A header value has
   to be printable ASCII; a token that is not goes in the query string, which
   the server accepts as well. */
const headerSafe = (t) => /^[\x21-\x7e]+$/.test(t);
const authHeaders = (t = TOKEN) => (t && headerSafe(t) ? { Authorization: "Bearer " + t } : {});
function authQuery(u, t = TOKEN) {
  if (t && !headerSafe(t)) u.set("token", t);
  return u;
}

const $ = (sel) => document.querySelector(sel);

/* Paths are RELATIVE, deliberately. The dashboard can be mounted under a URL
   prefix (an Ingress path, say), and a leading slash would leave that prefix
   and hit whatever else is served at the root. A relative path resolves
   against the directory of the current page, so it works at "/" and at "/qdb/"
   with no build step and nothing to configure in the page. The server's
   base-path redirect is what guarantees the trailing slash this relies on. */
/* Every API request skips the browser's HTTP cache. The server never lets an
   answer be cached, but whatever answered at these paths before it did (a
   site that adds a trailing slash with a permanent redirect, say) can have
   left a redirect cached -- and a cached redirect is applied before the
   request leaves, so without this a poll that once met one keeps failing
   long after the server would answer it. */
const FRESH = { cache: "no-store" };

function api(path, params) {
  const qs = authQuery(new URLSearchParams(params || {})).toString();
  return fetch(path + (qs ? "?" + qs : ""), { ...FRESH, headers: { Accept: "application/json", ...authHeaders() } })
    .then(async (r) => {
      const body = await r.json().catch(() => ({ error: "unreadable response" }));
      if (r.status === 401) signIn.show();
      if (!r.ok) throw Object.assign(new Error(body.error || r.statusText), { body, status: r.status });
      return body;
    });
}

function el(tag, attrs, ...kids) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v === null || v === undefined || v === false) continue;
    if (k === "class") n.className = v;
    // Through the CSSOM, never as a style ATTRIBUTE. This page is served under
    // `style-src 'self'`, which blocks inline style attributes -- silently:
    // the attribute is set, the element has it, and it simply never applies.
    // CSSOM assignment is exempt from CSP by spec, so the strict policy stays
    // and the colours arrive. (Found the hard way: the treemap tiles, which
    // assign `.style.background` directly, were painted while the legend
    // swatches beside them, built here, came out transparent.)
    else if (k === "style") n.style.cssText = v;
    else if (k.startsWith("on")) n.addEventListener(k.slice(2), v);
    else n.setAttribute(k, v === true ? "" : v);
  }
  for (const kid of kids.flat()) {
    if (kid === null || kid === undefined || kid === false) continue;
    n.append(kid.nodeType ? kid : document.createTextNode(String(kid)));
  }
  return n;
}

function bytes(n) {
  if (n === null || n === undefined) return "—";
  const u = ["B", "KB", "MB", "GB", "TB"];
  let v = Number(n), i = 0;
  while (v >= 1024 && i < u.length - 1) { v /= 1024; i++; }
  return (i === 0 ? v : v.toFixed(v < 10 ? 1 : 0)) + " " + u[i];
}

function count(n) {
  return n === null || n === undefined ? "—" : Number(n).toLocaleString("en-US");
}

function fileCount(files) {
  const n = (files || []).length;
  return n === 0 ? "no files" : n === 1 ? "1 file" : n + " files";
}

function when(unix) {
  if (!unix) return "—";
  return new Date(unix * 1000).toISOString().replace("T", " ").replace(/\..*/, "") + "Z";
}

/* ---------------------------------------------------------------- status */

function paintStatus(s) {
  const pill = $("#verdict");
  let label = "no segment", cls = "pill bad";
  if (s.segment && s.coherent) { label = "coherent"; cls = "pill ok"; }
  else if (s.segment) { label = "stale"; cls = "pill warn"; }
  pill.textContent = label;
  pill.className = cls;
  pill.title = s.segment
    ? (s.coherent
        ? "the daemon is publishing and the index is current"
        : "a segment is mapped but the daemon is not confirming it -- writes may be going to the fallback path")
    : "no segment is published; PHP is on the filesystem fallback path";
  $("#s-nodes").textContent = count(s.nodes);
  $("#s-links").textContent = count(s.links);
  $("#s-docs").textContent = bytes(s.doc_bytes);
  $("#s-epoch").textContent = s.epoch || "—";
}

function pollStatus() {
  api("api/summary").then(paintStatus).catch((e) => {
    // An error answer is not the same as no answer, and the fix differs.
    const pill = $("#verdict");
    pill.textContent = e.status ? "error " + e.status : "unreachable";
    pill.className = "pill bad";
    pill.title = e.status
      ? (e.body && (e.body.detail || e.body.error)) || e.message
      : "the dashboard did not answer";
  });
}

/* ------------------------------------------------------------------ tree */

const expanded = new Set();
let selected = null;

/* A child row's three kinds are not decoration:
   - node    an indexed directory. Expandable, clickable.
   - symlink a link whose own filename is not a node name. Link rows are keyed
             by target, so this name is deliberately absent from the index and
             clicking it would 404. Its target shows under "Links to" on the
             father.
   - missing a real directory the daemon did NOT index. This is drift, and the
             reason to be looking at all. */
function nodeRow(n, depth) {
  const kind = n.kind || "node";
  const real = kind === "node";
  const kids = real ? n.children || 0 : 0;
  const open = expanded.has(n.name);

  const twisty = el("span", { class: "twisty" }, kids > 0 ? (open ? "▾" : "▸") : "");
  const row = el(
    "div",
    {
      class: "row" + (selected === n.name ? " sel" : ""),
      "data-name": real ? n.name : null,
      onclick: (e) => {
        if (!real) return;
        if (e.target === twisty && kids > 0) { toggle(n.name); return; }
        select(n.name);
      },
    },
    twisty,
    el("span", { class: "label" }, n.name),
    kind === "missing" && el("span", { class: "badge missing", title: "a child directory that is not in the index" }, "not indexed"),
    kind === "symlink" && el("span", { class: "badge link", title: "a symlink; its target is listed under Links to on the father" }, "symlink"),
    real && n.link && el("span", { class: "badge link", title: "reached through a symlink as well" }, "link"),
    n.corrupt && el("span", { class: "badge bad", title: "at least one document failed to parse" }, "corrupt"),
    // The neutral document's language is the empty string, so listing language
    // codes here prints a blank for the most common file there is. Count them
    // instead; the detail pane names them.
    real && el("span", { class: "meta" }, fileCount(n.files))
  );
  twisty.style.cursor = kids > 0 ? "pointer" : "default";

  const li = el("li", {}, row);
  if (open && kids > 0) {
    const ul = el("ul", {}, el("li", { class: "row" }, el("span", { class: "meta" }, "loading…")));
    li.append(ul);
    api("api/node", { name: n.name })
      .then((d) => { ul.replaceChildren(...d.children.map((c) => nodeRow(c, depth + 1))); })
      .catch((e) => { ul.replaceChildren(el("li", { class: "note" }, e.message)); });
  }
  return li;
}

function toggle(name) {
  if (expanded.has(name)) expanded.delete(name); else expanded.add(name);
  renderBrowser();
}

function renderTree() {
  const host = $("#browser");
  host.replaceChildren(el("div", { class: "note" }, "loading…"));
  api("api/roots")
    .then((d) => {
      $("#left-foot").textContent = `${count(d.total)} nodes in epoch ${d.epoch}`;
      if (!d.roots.length) {
        host.replaceChildren(el("div", { class: "note" }, "the segment holds no nodes"));
        return;
      }
      host.replaceChildren(el("ul", { class: "tree" }, ...d.roots.map((r) => nodeRow(r, 0))));
    })
    .catch(showBrowserError);
}

/* ------------------------------------------------------------------ list */

let listOffset = 0;
const LIST_LIMIT = 200;

function renderList() {
  const host = $("#browser");
  const q = $("#q").value.trim();
  host.replaceChildren(el("div", { class: "note" }, "scanning…"));
  api("api/list", { q, offset: listOffset, limit: LIST_LIMIT })
    .then((d) => {
      const rows = d.nodes.map((n) =>
        el(
          "tr",
          { class: selected === n.name ? "sel" : "", "data-name": n.name, onclick: () => select(n.name) },
          el("td", { class: "path" }, n.rel_path || n.name,
            n.corrupt && el("span", { class: "badge bad", title: "at least one document failed to parse" }, "corrupt")),
          el("td", {}, (n.files || []).join(", ") || "—"),
          el("td", { class: "num" }, bytes(n.doc_bytes)),
          el("td", { class: "num" }, count(n.children))
        )
      );
      host.replaceChildren(
        el(
          "table",
          { class: "list" },
          el("thead", {}, el("tr", {},
            el("th", {}, "path"), el("th", {}, "files"), el("th", {}, "size"), el("th", {}, "children"))),
          el("tbody", {}, ...rows)
        )
      );
      const shown = Math.min(d.matched, d.offset + d.nodes.length);
      // replaceChildren is a DOM call, not el(): a `false` from a short-circuit
      // would be appended as the text "false" rather than skipped.
      const foot = [
        el("span", {}, `${count(d.offset + (d.nodes.length ? 1 : 0))}–${count(shown)} of ${count(d.matched)}`
          + (q ? ` matching (${count(d.total)} total)` : "")),
      ];
      if (d.offset > 0) {
        foot.push(el("button", { class: "chip", onclick: () => { listOffset = Math.max(0, listOffset - LIST_LIMIT); renderList(); } }, "prev"));
      }
      if (shown < d.matched) {
        foot.push(el("button", { class: "chip", onclick: () => { listOffset += LIST_LIMIT; renderList(); } }, "next"));
      }
      $("#left-foot").replaceChildren(...foot);
    })
    .catch(showBrowserError);
}

function showBrowserError(e) {
  const detail = (e.body && e.body.detail) || e.message;
  $("#browser").replaceChildren(el("div", { class: "banner" }, detail));
  $("#left-foot").textContent = "";
}

let mode = "tree";

function renderBrowser() {
  if (mode === "tree") renderTree(); else renderList();
}

/* ---------------------------------------------------------------- detail */

/* Render a decoded document as coloured, indented text. Built out of text
   nodes and spans, never markup -- see the file header. */
function jsonDom(v, indent, out) {
  const pad = "  ".repeat(indent);
  if (v === null) { out.append(el("span", { class: "z" }, "null")); return; }
  if (Array.isArray(v)) {
    if (!v.length) { out.append("[]"); return; }
    out.append("[\n");
    v.forEach((item, i) => {
      out.append(pad + "  ");
      jsonDom(item, indent + 1, out);
      out.append(i < v.length - 1 ? ",\n" : "\n");
    });
    out.append(pad + "]");
    return;
  }
  switch (typeof v) {
    case "object": {
      const keys = Object.keys(v);
      if (!keys.length) { out.append("{}"); return; }
      out.append("{\n");
      keys.forEach((k, i) => {
        out.append(pad + "  ");
        out.append(el("span", { class: "k" }, JSON.stringify(k)));
        out.append(": ");
        jsonDom(v[k], indent + 1, out);
        out.append(i < keys.length - 1 ? ",\n" : "\n");
      });
      out.append(pad + "}");
      return;
    }
    case "string": out.append(el("span", { class: "s" }, JSON.stringify(v))); return;
    case "number": out.append(el("span", { class: "n" }, String(v))); return;
    case "boolean": out.append(el("span", { class: "b" }, String(v))); return;
    default: out.append(String(v));
  }
}

/* Why a document is not shown, in the terms the segment uses. Each of these is
   a real state the index can be in, not an error to paper over. */
const SOURCE_NOTE = {
  corrupt: "the daemon could not parse this file, so nothing is resident for it. PHP raises CORRUPT_JSON for this language.",
  not_resident: "neither an image nor raw bytes are in the segment (the document is over quanta_db.image_max_doc_kb, or images are off). A read of it goes to the file.",
  unreadable: "the document image is in the segment but did not decode -- this is a bug worth reporting, with the node name and epoch.",
  too_large: "the document is too large to render here. It is in the segment and PHP serves it normally.",
};

function docPanel(node, lang) {
  const body = el("div", { class: "note" }, "loading…");
  api("api/doc", { name: node, lang: lang.lang })
    .then((d) => {
      if (d.source === "raw" || d.source === "image") {
        const pre = el("pre", { class: "json" });
        jsonDom(d.doc, 0, pre);
        body.replaceWith(pre);
      } else if (d.source === "raw_text") {
        body.replaceWith(el("pre", { class: "json" }, d.text));
      } else {
        body.replaceWith(el("div", { class: "banner" }, SOURCE_NOTE[d.source] || d.detail || d.source));
      }
    })
    .catch((e) => { body.replaceWith(el("div", { class: "banner" }, e.message)); });
  return body;
}

/* Where this document's content actually lives. "corrupt" is not a third kind
   of residency but it has to come first: the daemon keeps nothing resident for
   a file it could not parse, so calling that "on disk only" would read as a
   size decision rather than a parse failure. */
function residency(l) {
  if (l.corrupt) return "not parsed";
  if (l.imaged) return "imaged";
  if (l.raw) return "raw json";
  return "on disk only";
}

function fileBlock(node, l) {
  const det = el(
    "details",
    { class: "file" },
    el(
      "summary",
      {},
      el("span", {}, l.file),
      l.corrupt && el("span", { class: "badge bad" }, "corrupt"),
      !l.imaged && !l.raw && !l.corrupt && el("span", { class: "badge missing" }, "not in segment"),
      el("span", { class: "meta" },
        `${bytes(l.size)} · ${when(l.mtime)} · ${residency(l)}`)
    )
  );
  let loaded = false;
  det.addEventListener("toggle", () => {
    if (det.open && !loaded) { loaded = true; det.append(docPanel(node, l)); }
  });
  return det;
}

function renderDetail(d) {
  const host = $("#detail");
  host.className = "";
  const KIND_TITLE = {
    symlink: "a symlink; the node it points at is listed under Links to",
    missing: "a child directory that is not in the index",
  };
  const chips = (arr, empty) =>
    arr.length
      ? el("div", { class: "chips" }, ...arr.map((c) => {
          const kind = c.kind || "node";
          return el("button", {
            class: "chip" + (kind === "node" ? "" : " missing"),
            title: KIND_TITLE[kind] || c.rel_path,
            onclick: () => { if (kind === "node") select(c.name); },
          }, c.name, c.link ? el("small", {}, " ↗") : null);
        }))
      : el("div", { class: "note" }, empty);

  host.replaceChildren(
    el("h1", { class: "node" }, d.name),
    el("div", { class: "crumbs" }, d.rel_path),
    el(
      "dl",
      { class: "grid" },
      el("dt", {}, "father"),
      el("dd", {}, d.father
        ? el("button", { class: "chip", onclick: () => select(d.father) }, d.father)
        : "— (no father: a tree root, or an orphan)"),
      el("dt", {}, "generation"), el("dd", {}, count(d.generation)),
      el("dt", {}, "modified"), el("dd", {}, when(d.mtime)),
      el("dt", {}, "documents"), el("dd", {}, count(d.langs.length))
    ),
    el("h2", {}, `Files (${d.langs.length})`),
    d.langs.length
      ? el("div", { class: "files" }, ...d.langs.map((l) => fileBlock(d.name, l)))
      : el("div", { class: "note" }, "this node holds no documents — it is a container only"),
    el("h2", {}, `Children (${d.children.length})`),
    chips(d.children, "no children"),
    el("h2", {}, `Links to (${d.links_out.length})`),
    chips(d.links_out, "this node links nowhere"),
    el("h2", {}, `Linked from (${d.inlinks.length})`),
    chips(d.inlinks, "nothing links here")
  );
}

function select(name) {
  if (!name) return;
  location.hash = "#/node/" + encodeURIComponent(name);
}

function showNode(name) {
  selected = name;
  // Keep the tree in step with a selection made from the list or a chip.
  document.querySelectorAll(".row.sel, tr.sel").forEach((n) => n.classList.remove("sel"));
  document.querySelectorAll(`[data-name="${CSS.escape(name)}"]`).forEach((n) => n.classList.add("sel"));
  const host = $("#detail");
  host.className = "";
  host.replaceChildren(el("div", { class: "note" }, "loading…"));
  api("api/node", { name })
    .then(renderDetail)
    .catch((e) => {
      host.className = "empty";
      host.replaceChildren(el("div", { class: "banner" }, (e.body && e.body.detail) || e.message));
    });
}

/* ----------------------------------------------------------------- stats */

const STAT_SECTIONS = [
  ["Daemon", [
    ["daemon pid", "daemon_pid", count], ["active epoch", "data_epoch", count],
    ["watch epoch", "watch_epoch", count], ["coherent", "watch_coherent", (v) => (v ? "yes" : "no")],
    ["heartbeat", "watch_heartbeat_unix", when], ["events applied", "watch_events", count],
    ["resyncs", "watch_resyncs", count], ["resyncs/min", "resyncs_per_min", (v) => Number(v).toFixed(2)],
    ["uds notifies", "uds_notifies", count], ["uds failures", "uds_failures", count],
  ]],
  ["Storage", [
    ["nodes", "segment.nodes", count], ["links", "segment.links", count],
    ["tombstones", "segment.tombstones", count], ["document bytes", "segment.doc_bytes", bytes],
    ["image bytes", "segment.img_bytes", bytes], ["raw bytes", "segment.raw_bytes", bytes],
    ["strings", "segment.str_count", count], ["string bytes", "segment.str_bytes", bytes],
    ["segment size", "segment.seg_size", bytes], ["arena used", "segment.arena_used", bytes],
    ["dead bytes", "segment.dead_bytes", bytes], ["used %", "segment_used_pct", (v) => Number(v).toFixed(1) + "%"],
    ["dead %", "dead_pct", (v) => Number(v).toFixed(1) + "%"],
    ["tmpfs total", "shm.total_bytes", bytes], ["tmpfs available", "shm.avail_bytes", bytes],
    ["a compaction needs", "shm.compaction_needs_bytes", bytes],
  ]],
  ["Reads", [
    ["reads", "reads", count], ["avg read", "avg_read_ms", (v) => Number(v).toFixed(3) + " ms"],
    ["peak read", "read_ns_max", (v) => (Number(v) / 1e6).toFixed(3) + " ms"],
    ["from index", "index_serves", count], ["from file", "file_reads", count],
    ["from fallback", "fallback_reads", count], ["bytes read", "bytes_read", bytes],
    ["cache hits", "cache_hits", count], ["cache misses", "cache_misses", count],
    ["negative hits", "neg_hits", count], ["node misses", "node_misses", count],
    ["stale hits", "stale_hits", count], ["shm remaps", "shm_remaps", count],
  ]],
  ["Queries", [
    ["children", "queries.children", count], ["find", "queries.find", count],
    ["count", "queries.count", count], ["links", "queries.links", count],
    ["link", "queries.link", count], ["unlink", "queries.unlink", count],
  ]],
  ["Writes", [
    ["writes", "writes", count], ["avg write", "avg_write_ms", (v) => Number(v).toFixed(3) + " ms"],
    ["peak write", "write_ns_max", (v) => (Number(v) / 1e6).toFixed(3) + " ms"],
    ["bytes written", "bytes_written", bytes], ["deletes", "deletes", count],
    ["lock acquires", "lock_acquires", count], ["lock timeouts", "lock_timeouts", count],
    ["io errors", "io_errors", count], ["corrupt json", "corrupt_json", count],
  ]],
];

const dig = (o, path) => path.split(".").reduce((v, k) => (v === undefined || v === null ? v : v[k]), o);

function renderStats(d) {
  const host = $("#stats");
  const verdict = el("span", { class: "pill " + ({ healthy: "ok", degraded: "warn" }[d.health] || "bad") }, d.health);
  const kids = [el("div", { class: "sect" }, el("h2", {}, "Verdict"), verdict)];
  if (!d.arena_ok) {
    kids.push(el("div", { class: "banner" },
      "No metrics arena: quanta_db.metrics is off, or no PHP worker has run for this root yet. "
      + "Counters below are zero for that reason, not because nothing happened."));
  }
  for (const [title, rows] of STAT_SECTIONS) {
    kids.push(el("div", { class: "sect" }, el("h2", {}, title),
      el("div", { class: "kv" }, ...rows.map(([label, path, fmt]) => {
        const v = dig(d, path);
        return el("div", {}, el("span", {}, label),
          el("span", {}, v === undefined || v === null ? "—" : fmt(v)));
      }))));
  }
  host.replaceChildren(...kids);
}

function loadStats() {
  api("api/stats").then(renderStats).catch((e) => {
    $("#stats").replaceChildren(el("div", { class: "banner" }, e.message));
  });
}

/* ----------------------------------------------------------------- sizes */

/* Area already encodes magnitude, so the ramp encodes RANK: five ordinal steps
   of ONE hue, running quiet-for-large and loud-for-small (see app.css). Rank is
   derived from size, so the two agree monotonically and neither contradicts the
   other. Beyond five children the ranks fold onto the same five steps rather
   than inventing a sixth colour -- past ~7 classes adjacent ones blur anyway,
   and the ranked list is what carries exact identity. */
const TM_STEPS = 5;
const tileStep = (rank, n) =>
  n <= 1 ? 1 : Math.min(TM_STEPS, 1 + Math.round((rank / (n - 1)) * (TM_STEPS - 1)));
const tileColor = (rank, n) => `var(--tm-${tileStep(rank, n)})`;
/* Steps 1-2 sit on the quiet end of the ramp, 3-5 on the loud one, and which
   ink reads on which flips with the theme -- so the class picks the token and
   the token picks the colour, rather than hard-coding either. */
const tileInk = (rank, n) => (tileStep(rank, n) >= 3 ? " small" : "");

/* Squarified treemap (Bruls, Huizing & van Wijk). Laying children out in plain
   rows makes slivers of everything after the first; squarifying keeps tiles
   near square, which is what makes two areas comparable by eye at all. */
function squarify(values, x, y, w, h) {
  const out = [];
  const total = values.reduce((a, b) => a + b, 0);
  if (total <= 0 || w <= 0 || h <= 0) return values.map(() => null);

  let items = values.map((v, i) => ({ v: (v / total) * w * h, i }));
  let row = [];
  const worst = (row, len) => {
    if (!row.length || len <= 0) return Infinity;
    const sum = row.reduce((a, r) => a + r.v, 0);
    const max = Math.max(...row.map((r) => r.v));
    const min = Math.min(...row.map((r) => r.v));
    const s2 = sum * sum, l2 = len * len;
    return Math.max((l2 * max) / s2, s2 / (l2 * min));
  };

  const place = (row, len, horizontal) => {
    const sum = row.reduce((a, r) => a + r.v, 0);
    const thick = sum / len;
    let off = horizontal ? x : y;
    for (const r of row) {
      const side = r.v / thick;
      out[r.i] = horizontal
        ? { x: off, y, w: side, h: thick }
        : { x, y: off, w: thick, h: side };
      off += side;
    }
    if (horizontal) { y += thick; h -= thick; } else { x += thick; w -= thick; }
  };

  while (items.length) {
    const horizontal = w >= h;
    const len = horizontal ? w : h;
    const next = items[0];
    if (!row.length || worst([...row, next], len) <= worst(row, len)) {
      row.push(next);
      items = items.slice(1);
    } else {
      place(row, len, horizontal);
      row = [];
    }
    if (!items.length && row.length) {
      place(row, horizontal ? w : h, horizontal);
      row = [];
    }
  }
  return out;
}

const METRIC_NOTE = {
  docs: "Documents as they are on disk, summed over every language. This is how much content sits under each node.",
  segment: "What each subtree occupies in the shared-memory segment: record header, name, path, father, children, inlinks, and every language's raw bytes and pre-decoded image. This is the number /dev/shm has to hold — two of it during a compaction.",
};

let sizeMetric = "docs";
let sizeName = null;
let sizeData = null;

function tip(html, ev) {
  let t = $("#tip");
  if (!t) { t = el("div", { id: "tip" }); document.body.append(t); }
  t.replaceChildren(...html);
  t.hidden = false;
  // Flip before the viewport edge rather than after: a tooltip that opens
  // offscreen is the same as no tooltip.
  const r = t.getBoundingClientRect();
  const x = ev.clientX + 14 + r.width > window.innerWidth ? ev.clientX - r.width - 14 : ev.clientX + 14;
  const y = ev.clientY + 14 + r.height > window.innerHeight ? ev.clientY - r.height - 14 : ev.clientY + 14;
  t.style.left = x + "px";
  t.style.top = y + "px";
}

function hideTip() {
  const t = $("#tip");
  if (t) t.hidden = true;
}

function tipFor(c, total) {
  return [
    el("span", { class: "tip-name" }, c.other ? c.name : c.rel_path || c.name),
    el("div", { class: "tip-row" }, `${bytes(c.total)} · ${pct(c.total, total)} of this level`),
    el("div", { class: "tip-row" }, `${count(c.nodes)} node${c.nodes === 1 ? "" : "s"}`),
    c.own > 0 && el("div", { class: "tip-row" }, `${bytes(c.own)} of it this node's own`),
    el("div", { class: "tip-row" },
      c.other ? "too small to draw separately — see the list" : "click to open · shift-click to inspect"),
  ].filter(Boolean);
}

const pct = (v, total) => (total > 0 ? ((v / total) * 100).toFixed(v / total < 0.01 ? 2 : 1) + "%" : "—");

/* Most tiles a map is allowed to draw. Past this the tiles are slivers and the
   shape the map exists to show is gone, so the remainder folds into one neutral
   tile whose AREA IS THE TRUE SUM of what it holds — the picture still adds up
   to 100%, it just stops pretending the tail is individually readable.

   Folding is by COUNT ONLY, deliberately. A share threshold looks reasonable
   and is wrong on the case that matters: a level of 400 similar children has
   nothing above 0.4%, so a threshold folds all but one and the map says
   "one thing and a mystery" about a level whose real answer is "400 things,
   all the same size". The count rule keeps the head visible either way, and
   `spreadNote` says in words what a flat map cannot. */
const FOLD_MAX = 24;

function foldChildren(d) {
  const rest = d.rest || { count: 0, total: 0, nodes: 0 };
  const kept = d.children.slice(0, FOLD_MAX);
  const tail = d.children.slice(FOLD_MAX);
  const folded = {
    total: rest.total + tail.reduce((a, c) => a + c.total, 0),
    nodes: rest.nodes + tail.reduce((a, c) => a + c.nodes, 0),
    count: rest.count + tail.length,
  };
  return { kept, folded: folded.count > 0 ? folded : null };
}

/* When no single child stands out, the treemap has no shape to show and the
   honest thing is to say so rather than let a wall of equal tiles imply one. */
function spreadNote(d) {
  const kids = d.children;
  if (!kids.length || d.total <= 0) return "";
  const top = kids[0].total / d.total;
  const all = (d.rest && d.rest.count ? d.rest.count : 0) + kids.length;
  if (top >= 0.15 || all < 8) return "";
  return `Weight here is spread evenly: ${count(all)} children, the largest only `
    + `${pct(kids[0].total, d.total)}. Nothing in particular is heavy — the level itself is.`;
}

function drawTreemap(d) {
  const host = $("#treemap");
  host.replaceChildren();
  const { kept, folded } = foldChildren(d);
  const kids = folded
    ? kept.concat([{ name: `${count(folded.count)} smaller`, total: folded.total, nodes: folded.nodes, own: 0, other: true }])
    : kept;
  if (!kids.length) {
    host.append(el("div", { class: "note" },
      d.total > 0
        ? "no children — all of this node's weight is its own documents"
        : "nothing under this node"));
    return;
  }
  const w = host.clientWidth, h = host.clientHeight;
  const rects = squarify(kids.map((c) => c.total), 0, 0, w, h);

  kids.forEach((c, i) => {
    const r = rects[i];
    if (!r || r.w < 1 || r.h < 1) return;
    // Two tiers, because a half-drawn label is worse than none: a tile wide
    // enough for a name is not necessarily tall enough for a name AND a size,
    // and clipping the second line mid-word ("776 B ·") reads as a rendering
    // fault rather than as a small tile.
    const showName = r.w >= 46 && r.h >= 18;
    const showSize = r.w >= 78 && r.h >= 32;
    const tiny = !showName;
    // The 2px inset IS the surface gap between fills — subtracted from the
    // rect rather than drawn as a border, so no line appears that the data
    // does not have.
    const tile = el("div", {
      class: "tile" + (tiny ? " tiny" : "") + tileInk(i, kids.length),
      tabindex: tiny ? null : "0",
      onclick: (ev) => {
        if (c.other) return;
        if (ev.shiftKey) select(c.name); else openSize(c.name);
      },
      onmousemove: (ev) => tip(tipFor(c, d.total), ev),
      onmouseleave: hideTip,
      onkeydown: (ev) => { if (ev.key === "Enter") openSize(c.name); },
      "data-tile": c.name,
    });
    tile.style.left = r.x + 1 + "px";
    tile.style.top = r.y + 1 + "px";
    tile.style.width = Math.max(0, r.w - 2) + "px";
    tile.style.height = Math.max(0, r.h - 2) + "px";
    // The fold tile is deliberately OUTSIDE the ramp: it is not a rank, it is
    // an absence of detail, and giving it a ramp step would read as "the
    // smallest child" rather than "everything else".
    tile.style.background = c.other ? "var(--tm-other)" : tileColor(i, kids.length);
    if (c.other) tile.classList.add("other");
    if (showName) tile.append(el("span", { class: "t-name" }, c.name));
    if (showSize) {
      tile.append(el("span", { class: "t-size" }, `${bytes(c.total)} · ${pct(c.total, d.total)}`));
    }
    host.append(tile);
  });
}

/* The list is the treemap's legend AND its table view: every row pairs the
   tile's colour with the name and the exact number, so identity is never
   colour alone and a slice too small to label is still readable here. */
function drawRanked(d) {
  const host = $("#ranked");
  const { kept, folded } = foldChildren(d);
  // Swatches match the map exactly: a row that has a tile gets that tile's
  // ramp step, a row inside the fold gets the fold's neutral. Otherwise the
  // legend would claim a colour the map never drew.
  const tileCount = kept.length + (folded ? 1 : 0);
  const rows = d.children.map((c, i) =>
    el(
      "tr",
      {
        onclick: () => openSize(c.name),
        onmouseenter: () => highlightTile(c.name, true),
        onmouseleave: () => highlightTile(c.name, false),
        title: c.rel_path,
      },
      el("td", { class: "r-name" },
        el("span", {
          class: "swatch",
          style: `background:${i < kept.length ? tileColor(i, tileCount) : "var(--tm-other)"}`,
        }),
        c.name),
      el("td", { class: "r-num" }, bytes(c.total)),
      el("td", { class: "r-pct" }, pct(c.total, d.total))
    )
  );

  const restCount = (d.rest && d.rest.count) || 0;
  if (restCount > 0) {
    // The tail the server aggregated. Not a row you can click: there is no one
    // node behind it.
    rows.push(el("tr", { class: "total-row", title: "not listed individually" },
      el("td", {}, el("span", { class: "swatch", style: "background:var(--tm-other)" }),
        `${count(restCount)} more`),
      el("td", { class: "r-num" }, bytes(d.rest.total)),
      el("td", { class: "r-pct" }, pct(d.rest.total, d.total))));
  }

  const shown = d.children.length + (restCount > 0 ? restCount : 0);
  const head = el("tr", {},
    el("th", {}, `${count(shown)} child${shown === 1 ? "" : "ren"}`),
    el("th", { class: "r-num" }, "size"),
    el("th", { class: "r-pct" }, "share"));

  const totalRow = el("tr", { class: "total-row" },
    el("td", {}, `${count(d.nodes)} nodes total`),
    el("td", { class: "r-num" }, el("b", {}, bytes(d.total))),
    el("td", { class: "r-pct" }, ""));

  const ownRow = d.own > 0
    ? el("tr", { class: "total-row", title: "documents on this node itself, not in any child" },
        el("td", {}, "this node's own"),
        el("td", { class: "r-num" }, bytes(d.own)),
        el("td", { class: "r-pct" }, pct(d.own, d.total)))
    : null;

  host.replaceChildren(
    el("table", {},
      el("colgroup", {}, el("col", { class: "c-name" }), el("col", { class: "c-num" }), el("col", { class: "c-pct" })),
      el("thead", {}, head),
      el("tbody", {}, totalRow, ownRow, ...rows))
  );
}

/* Hovering a list row lights its tile, so a row too small to find on the map
   still points at it. Tiles below the label threshold are skipped during the
   draw, so the two collections are not index-aligned -- look the tile up by the
   name the row carries. */
function highlightTile(name, on) {
  const t = $("#treemap").querySelector(`[data-tile="${CSS.escape(name)}"]`);
  if (t) t.style.outlineColor = on ? "var(--fg)" : "transparent";
}

function drawCrumbs(d) {
  const nav = $("#crumbs");
  const parts = [el("button", { onclick: () => openSize(null) }, "everything")];
  for (const c of d.breadcrumb) {
    parts.push(el("span", { class: "sep" }, "/"));
    parts.push(el("button", { onclick: () => openSize(c.name), title: c.rel_path }, c.name));
  }
  if (d.name) {
    parts.push(el("span", { class: "sep" }, "/"));
    parts.push(el("span", { class: "here", title: d.rel_path }, d.name));
  }
  nav.replaceChildren(...parts);
}

function renderSizes(d) {
  sizeData = d;
  drawCrumbs(d);
  drawTreemap(d);
  drawRanked(d);
  const spread = spreadNote(d);
  $("#metric-note").textContent = spread ? `${spread}  ${METRIC_NOTE[d.metric] || ""}` : METRIC_NOTE[d.metric] || "";
}

function loadSizes() {
  const host = $("#treemap");
  host.replaceChildren(el("div", { class: "note" }, "measuring…"));
  const params = { metric: sizeMetric };
  if (sizeName) params.name = sizeName;
  api("api/sizes", params)
    .then(renderSizes)
    .catch((e) => {
      host.replaceChildren(el("div", { class: "banner" }, (e.body && e.body.detail) || e.message));
      $("#ranked").replaceChildren();
    });
}

function openSize(name) {
  hideTip();
  location.hash = name ? "#/sizes/" + encodeURIComponent(name) : "#/sizes";
}

/* -------------------------------------------------------- export / import */

/* This view is the one exception to "everything comes from the segment": an
   archive is a backup, so the server builds it from the files under the data
   root (payload files and links included) and applies it back to them. The
   counts beside each part still come from the segment, when there is one. */

/* Icons are stroke paths in a 24-unit box, built through the DOM like the rest
   of the page. Presentation attributes, not a style attribute, so the CSP's
   style-src has nothing to say about them. */
const SVG_NS = "http://www.w3.org/2000/svg";
const ICONS = {
  download: ["M12 3v12", "M7 10l5 5 5-5", "M5 21h14"],
  upload: ["M12 15V3", "M7 8l5-5 5 5", "M5 21h14"],
  archive: ["M4 8h16v12H4z", "M3 4h18v4H3z", "M10 12h4"],
  lock: ["M6 11h12v10H6z", "M8 11V7a4 4 0 0 1 8 0v4"],
  check: ["M20 6L9 17l-5-5"],
  alert: ["M12 9v4", "M12 17h.01", "M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"],
  x: ["M18 6L6 18", "M6 6l12 12"],
  chev: ["M9 6l6 6-6 6"],
  logout: ["M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4", "M16 17l5-5-5-5", "M21 12H9"],
  copy: ["M9 9h11v11H9z", "M5 15H4V4h11v1"],
  folder: ["M3 6h6l2 2h10v11H3z"],
  doc: ["M6 3h8l4 4v14H6z", "M14 3v4h4"],
  link: ["M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1", "M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"],
  spin: ["M12 3a9 9 0 1 0 9 9"],
};

function icon(name) {
  const s = document.createElementNS(SVG_NS, "svg");
  for (const [k, v] of Object.entries({
    viewBox: "0 0 24 24", fill: "none", stroke: "currentColor", "stroke-width": "2",
    "stroke-linecap": "round", "stroke-linejoin": "round", "aria-hidden": "true",
  })) s.setAttribute(k, v);
  for (const d of ICONS[name]) {
    const p = document.createElementNS(SVG_NS, "path");
    p.setAttribute("d", d);
    s.append(p);
  }
  return s;
}

/* An API URL with repeated keys -- the part lists repeat `part=`, because a
   part name can hold any character a directory name can, separators included. */
function apiUrl(path, pairs) {
  const u = new URLSearchParams();
  for (const [k, v] of pairs || []) u.append(k, v);
  const qs = authQuery(u).toString();
  return path + (qs ? "?" + qs : "");
}

/* The one request the page cannot attach a header to: a download, which is a
   plain link so the browser can write the stream to disk itself. Its URL
   carries the token, and so does the browser's list of downloads. */
function downloadUrl(path, pairs) {
  const u = new URLSearchParams();
  for (const [k, v] of pairs || []) u.append(k, v);
  if (TOKEN) u.set("token", TOKEN);
  return path + "?" + u.toString();
}

const plural = (n, one, many) => `${count(n)} ${n === 1 ? one : many || one + "s"}`;
const secs = (ms) => (ms < 10000 ? (ms / 1000).toFixed(1) : Math.round(ms / 1000)) + " s";

function callout(kind, ic, title, ...text) {
  return el("div", { class: "callout " + kind }, icon(ic),
    el("div", {}, el("p", {}, el("b", {}, title)), text.length ? el("p", {}, ...text) : null));
}

function progressBar() {
  const fill = el("div", { class: "fill" });
  const left = el("span");
  const right = el("span");
  const node = el("div", { class: "progress", role: "progressbar" },
    el("div", { class: "plabel" }, left, right), el("div", { class: "track" }, fill));
  return {
    el: node,
    /* frac null = not known: the bar sweeps instead of lying about a fraction. */
    set(frac, label, note) {
      left.textContent = label;
      right.textContent = note || "";
      const known = frac !== null && frac !== undefined;
      node.classList.toggle("indet", !known);
      fill.style.width = known ? (Math.max(0, Math.min(1, frac)) * 100).toFixed(1) + "%" : "";
      if (known) node.setAttribute("aria-valuenow", String(Math.round(frac * 100)));
      else node.removeAttribute("aria-valuenow");
    },
  };
}

/* ------------------------------------------------------------ parts tree */

/* The picker both cards use: groups (the root's directories), their members,
   a three-state checkbox per group and one select-all over the lot.

   A group is selected WHOLE or member by member, and the difference is what
   gets sent: whole means the group's own path, which also carries the files
   directly inside it and any members past the listing's cap; member by member
   means exactly those. Ticking a group, or select-all, selects it whole;
   unticking any one of its members breaks that. */
function partsTree(groups, opt) {
  const whole = new Set();
  const picked = new Set();
  const open = new Set();
  const checks = [];
  let filter = "";
  let locked = false;
  const key = (g, m) => g.name + "/" + m.name;
  const hasMembers = (g) => g.members.length > 0;
  const weight = (r) => (opt.weight ? opt.weight(r) || 0 : 0);
  const maxGroup = Math.max(0, ...groups.map(weight));

  function selectGroup(g, on) {
    for (const m of g.members) {
      if (on) picked.add(key(g, m)); else picked.delete(key(g, m));
    }
    if (on) whole.add(g.name); else whole.delete(g.name);
  }

  const sendsWhole = (g) => whole.has(g.name) && (!opt.wholeOk || opt.wholeOk(g));

  function groupState(g) {
    if (whole.has(g.name)) return "all";
    return g.members.some((m) => picked.has(key(g, m))) ? "some" : "none";
  }

  const init = opt.initial;
  for (const g of groups) {
    if (init === "all" || (init instanceof Set && init.has(g.name))) selectGroup(g, true);
    else if (init instanceof Set) for (const m of g.members) if (init.has(key(g, m))) picked.add(key(g, m));
    // A short list reads best open; a long one would bury everything below it.
    if (hasMembers(g) && g.members.length <= 40 && groups.length <= 8) open.add(g.name);
  }

  const api = {
    selected() {
      const out = [];
      for (const g of groups) {
        if (sendsWhole(g)) out.push(g.name);
        else for (const m of g.members) if (picked.has(key(g, m))) out.push(key(g, m));
      }
      return out;
    },
    totals() {
      const t = { parts: 0 };
      const add = (r) => {
        t.parts++;
        for (const [k, v] of Object.entries(opt.sum(r))) t[k] = (t[k] || 0) + (v || 0);
      };
      for (const g of groups) {
        if (sendsWhole(g)) add(g);
        else for (const m of g.members) if (picked.has(key(g, m))) add(m);
      }
      return t;
    },
    /* While an import runs or has run, the selection is history. */
    lock(on) {
      locked = on;
      node.classList.toggle("locked", on);
      sync(false);
    },
  };

  const all = el("input", { type: "checkbox", "aria-label": "Select all parts" });
  all.addEventListener("change", () => {
    const every = groups.every((g) => groupState(g) === "all");
    for (const g of groups) selectGroup(g, !every);
    sync();
  });
  const countEl = el("span", { class: "count" });
  const rows = groups.reduce((n, g) => n + 1 + g.members.length, 0);
  const search = rows > 14 ? el("input", { type: "search", placeholder: "Filter parts", "aria-label": "Filter parts" }) : null;
  if (search) {
    search.addEventListener("input", () => { filter = search.value.trim().toLowerCase(); build(); });
  }
  const list = el("div", { class: "ptree-list" });
  const node = el("div", { class: "ptree" },
    el("div", { class: "ptree-bar" }, el("label", {}, all, "Select all", countEl), search),
    el("div", { class: "ptree-head", "aria-hidden": "true" },
      el("span"), el("span"), el("span", {}, "part"),
      ...opt.cols.map((c) => el("span", { class: "r" }, c.label))),
    list);
  node.style.setProperty("--pt-cols", `18px 20px minmax(0, 1fr) ${opt.cols.map((c) => c.width || "86px").join(" ")}`);

  function nameCell(g, m) {
    const r = m || g;
    const max = m ? weight(g) : maxGroup;
    const share = el("i");
    const w = weight(r);
    share.style.width = (max > 0 ? Math.max(w > 0 ? 1.5 : 0, (w / max) * 100) : 0).toFixed(1) + "%";
    return el("div", { class: "pname" },
      el("div", { class: "line" },
        el("span", { class: "pn", title: m ? key(g, m) : g.name }, r.name),
        !m && g.link && el("span", { class: "badge link", title: "a symlink on the server, exported as the directory it points to" }, "link"),
        opt.badge && opt.badge(g, m)),
      opt.weight && el("div", { class: "share" }, share));
  }

  const nums = (r) => opt.cols.map((c) => el("span", { class: "pnum" }, c.value(r)));

  /* Clicking anywhere on a row toggles it; the checkbox itself and the
     expander are left to do their own thing. */
  const rowClick = (cb) => (e) => {
    if (locked || e.target === cb || e.target.closest(".tw")) return;
    cb.click();
  };

  function groupRow(g) {
    const cb = el("input", { type: "checkbox", "aria-label": "Select " + g.name });
    cb.addEventListener("change", () => { selectGroup(g, groupState(g) !== "all"); sync(); });
    checks.push([cb, () => groupState(g)]);
    const isOpen = open.has(g.name) || (filter && !g.name.toLowerCase().includes(filter));
    const tw = hasMembers(g)
      ? el("button", {
          class: "tw" + (isOpen ? " open" : ""), type: "button",
          "aria-expanded": String(!!isOpen), "aria-label": (isOpen ? "Collapse " : "Expand ") + g.name,
          onclick: () => { if (open.has(g.name)) open.delete(g.name); else open.add(g.name); build(); },
        }, icon("chev"))
      : el("span");
    return el("div", { class: "prow group" }, tw, cb, nameCell(g, null), ...nums(g));
  }

  function memberRow(g, m) {
    const k = key(g, m);
    const cb = el("input", { type: "checkbox", "aria-label": "Select " + k });
    cb.addEventListener("change", () => {
      if (picked.has(k)) {
        picked.delete(k);
        whole.delete(g.name);
      } else {
        picked.add(k);
        // Every member ticked by hand is the whole group -- unless the
        // listing was capped, when "every member" is only every one shown.
        if (!g.more && g.members.every((x) => picked.has(key(g, x)))) whole.add(g.name);
      }
      sync();
    });
    checks.push([cb, () => (picked.has(k) ? "all" : "none")]);
    return el("div", { class: "prow member" }, el("span"), cb, nameCell(g, m), ...nums(m));
  }

  function build() {
    checks.length = 0;
    const blocks = [];
    for (const g of groups) {
      const gHit = !filter || g.name.toLowerCase().includes(filter);
      const ms = g.members.filter((m) => gHit || m.name.toLowerCase().includes(filter));
      if (!gHit && !ms.length) continue;
      const block = el("div", { class: "pgroup" }, groupRow(g));
      if (hasMembers(g) && (open.has(g.name) || !gHit)) {
        for (const m of ms) block.append(memberRow(g, m));
        if (g.more && gHit) {
          block.append(el("div", { class: "pmore" },
            `and ${count(g.more)} more, which travel with ${g.name} when it is selected whole`));
        }
      }
      for (const r of block.querySelectorAll(".prow")) {
        const cb = r.querySelector("input[type=checkbox]");
        r.addEventListener("click", rowClick(cb));
      }
      blocks.push(block);
    }
    list.replaceChildren(...(blocks.length ? blocks
      : [el("div", { class: "ptree-empty" }, filter ? "No part matches the filter." : opt.empty)]));
    sync();
  }

  function sync(notify = true) {
    for (const [cb, st] of checks) {
      const s = st();
      cb.checked = s === "all";
      cb.indeterminate = s === "some";
      cb.disabled = locked;
    }
    const states = groups.map(groupState);
    all.checked = states.length > 0 && states.every((s) => s === "all");
    all.indeterminate = !all.checked && states.some((s) => s !== "none");
    all.disabled = locked || groups.length === 0;
    const n = api.selected().length;
    countEl.textContent = n ? `${n} selected` : "";
    if (notify && opt.onChange) opt.onChange(api);
  }

  api.el = node;
  build();
  return api;
}

/* ---------------------------------------------------------------- export */

const xfer = { parts: null, exportTree: null, exportFoot: null, exportFlash: null };

/* The name the server gives the download (its Content-Disposition, which a
   browser prefers to anything the page suggests), stamped in UTC as it is. */
function exportName() {
  const d = new Date();
  const p = (n) => String(n).padStart(2, "0");
  return `qdb-export-${d.getUTCFullYear()}${p(d.getUTCMonth() + 1)}${p(d.getUTCDate())}`
    + `-${p(d.getUTCHours())}${p(d.getUTCMinutes())}${p(d.getUTCSeconds())}.tar.gz`;
}

function cardHead(id, ic, title, sub, extra) {
  return el("header", { class: "card-head" },
    el("div", { class: "card-icon" }, icon(ic)),
    el("div", {}, el("h3", { id }, title), el("p", { class: "sub" }, sub)),
    extra);
}

function renderExport(d) {
  const pol = exportPolicy();
  const state = d.available && !pol.enabled
    ? el("span", { class: "state", title: pol.reason || "" }, "off")
    : null;
  const head = cardHead("export-title", "download", "Export",
    "Download parts of the data root as a .tar.gz — documents, payload files and links, read from the files on disk.",
    state);
  const body = el("div", { class: "card-body" });
  const foot = el("footer", { class: "card-foot" });
  $("#export-card").replaceChildren(head, body, foot);
  xfer.exportFoot = foot;

  if (!d.available) {
    body.append(callout("warn", "alert", "There is nothing to export from.", d.reason));
    foot.append(el("span", { class: "summary" }, "Export unavailable"), el("span", { class: "spacer" }),
      el("button", { class: "btn primary", type: "button", disabled: true }, icon("download"), "Download archive"));
    return;
  }

  // Re-weighing the parts after an import must not undo the selection.
  const prev = xfer.exportTree ? new Set(xfer.exportTree.selected()) : "all";
  xfer.exportTree = partsTree(d.groups, {
    cols: d.indexed
      ? [{ label: "nodes", value: (r) => count(r.nodes) }, { label: "documents", value: (r) => bytes(r.doc_bytes) }]
      : [],
    weight: d.indexed ? (r) => r.doc_bytes : null,
    sum: (r) => ({ nodes: r.nodes, docs: r.doc_bytes }),
    initial: prev,
    empty: "The data root holds no directories that are part of the database.",
    onChange: paintExportFoot,
  });
  xfer.exportFlash = el("div");
  // The parts are still listed and weighed: what is here is worth seeing
  // even where it cannot be downloaded.
  if (!pol.enabled) {
    body.append(callout("warn", "lock", "Export is off on this dashboard.", pol.reason || ""));
  }
  body.append(
    xfer.exportTree.el,
    xfer.exportFlash,
    el("p", { class: "hint" }, d.indexed
      ? "Nodes and document sizes come from the segment (epoch " + d.epoch + "). The archive itself is read from disk, "
        + "so payload files and links travel too. Dot-files and _modules never do."
      : "No segment is published, so the parts are not weighed. The export reads the files regardless."));
  paintExportFoot(xfer.exportTree);
}

function paintExportFoot(t) {
  const foot = xfer.exportFoot;
  if (!foot) return;
  const sel = t.selected();
  const tot = t.totals();
  const indexed = xfer.parts && xfer.parts.indexed;
  const btn = el("button", {
    class: "btn primary", type: "button", disabled: !sel.length || !exportPolicy().enabled,
    onclick: () => startExport(sel, btn),
  }, icon("download"), "Download archive");
  foot.replaceChildren(
    el("div", { class: "summary" },
      sel.length
        ? [el("b", {}, plural(tot.parts, "part")),
           indexed ? ` · ${plural(tot.nodes, "node")} · ${bytes(tot.docs)} of documents` : ""]
        : "Select the parts to export.",
      sel.length ? el("span", { class: "fname" }, exportName()) : null),
    el("span", { class: "spacer" }),
    btn);
}

function flashExport(kind, ic, title, text) {
  const host = xfer.exportFlash;
  if (!host) return;
  const c = callout(kind, ic, title, text);
  host.replaceChildren(c);
  if (kind === "ok") setTimeout(() => { if (c.isConnected) c.remove(); }, 9000);
}

/* A HEAD first: the route checks everything about the request before it
   starts streaming, so this is where a bad selection is caught -- rather
   than as a .tar.gz file that turns out to hold a JSON error. Then a plain
   link, so the browser writes the stream to disk itself, however large. */
async function startExport(sel, btn) {
  const pairs = sel.map((p) => ["part", p]);
  const url = apiUrl("api/export", pairs);
  btn.disabled = true;
  btn.replaceChildren(icon("spin"), "Preparing…");
  btn.classList.add("busy");
  try {
    const h = await fetch(url, { ...FRESH, method: "HEAD", headers: authHeaders() });
    if (h.status === 401) signIn.show();
    if (!h.ok) {
      const b = await fetch(url, { ...FRESH, headers: authHeaders() }).then((r) => r.json()).catch(() => ({}));
      throw new Error(b.detail || b.error || `HTTP ${h.status}`);
    }
    const a = el("a", { href: downloadUrl("api/export", pairs), download: true, hidden: true });
    document.body.append(a);
    a.click();
    a.remove();
    flashExport("ok", "check", "Download started.",
      "The archive is written as it streams, so the browser cannot show its size in advance.");
  } catch (e) {
    flashExport("bad", "alert", "The export could not start.", e.message);
  } finally {
    btn.disabled = false;
    btn.classList.remove("busy");
    btn.replaceChildren(icon("download"), "Download archive");
  }
}

/* ------------------------------------------------------- archive reading */

/* Exact-length reads over a ReadableStream, so tar headers can be taken 512
   bytes at a time without holding the archive. */
class ByteReader {
  constructor(reader) { this.r = reader; this.chunks = []; this.have = 0; this.done = false; }
  async fill(n) {
    while (this.have < n && !this.done) {
      const { value, done } = await this.r.read();
      if (done) { this.done = true; break; }
      if (value.length) { this.chunks.push(value); this.have += value.length; }
    }
    return this.have >= n;
  }
  async read(n) {
    if (!(await this.fill(n))) return null;
    const out = new Uint8Array(n);
    let off = 0;
    while (off < n) {
      const c = this.chunks[0];
      const take = Math.min(c.length, n - off);
      out.set(c.subarray(0, take), off);
      off += take;
      if (take === c.length) this.chunks.shift(); else this.chunks[0] = c.subarray(take);
    }
    this.have -= n;
    return out;
  }
  async skip(n) {
    while (n > 0) {
      if (!this.chunks.length && !(await this.fill(1))) return false;
      const c = this.chunks[0];
      const take = Math.min(c.length, n);
      if (take === c.length) this.chunks.shift(); else this.chunks[0] = c.subarray(take);
      this.have -= take;
      n -= take;
    }
    return true;
  }
  cancel() { this.r.cancel().catch(() => {}); }
}

const UTF8 = new TextDecoder();
const cstr = (b, off, len) => {
  let end = off;
  while (end < off + len && b[end] !== 0) end++;
  return UTF8.decode(b.subarray(off, end));
};
function octal(b, off, len) {
  if (b[off] & 0x80) { // GNU base-256, for sizes past 8 GiB
    let v = 0;
    for (let i = off + 1; i < off + len; i++) v = v * 256 + b[i];
    return v;
  }
  const s = cstr(b, off, len).trim();
  return s ? parseInt(s, 8) : 0;
}
function paxRecords(b) {
  const out = {};
  let i = 0;
  while (i < b.length) {
    let sp = i;
    while (sp < b.length && b[sp] !== 0x20) sp++;
    const len = parseInt(UTF8.decode(b.subarray(i, sp)), 10);
    if (!len) break;
    const rec = UTF8.decode(b.subarray(sp + 1, i + len - 1));
    const eq = rec.indexOf("=");
    if (eq > 0) out[rec.slice(0, eq)] = rec.slice(eq + 1);
    i += len;
  }
  return out;
}

/* Entries of a tar stream: ustar, GNU long names and PAX paths -- the three
   spellings a long path comes in. Data not read by the consumer is skipped. */
async function* tarEntries(br) {
  let longName = null;
  let paxPath = null;
  for (;;) {
    const h = await br.read(512);
    if (!h || h.every((x) => x === 0)) return;
    let sum = 0;
    for (let i = 0; i < 512; i++) sum += i >= 148 && i < 156 ? 32 : h[i];
    if (sum !== octal(h, 148, 8)) throw new Error("this is not a tar archive, or it is damaged");
    const size = octal(h, 124, 12);
    const type = String.fromCharCode(h[156] || 48);
    const padded = Math.ceil(size / 512) * 512;
    if (type === "L") { const d = await br.read(padded); longName = d && cstr(d, 0, size); continue; }
    if (type === "x") { const d = await br.read(padded); paxPath = d && paxRecords(d.subarray(0, size)).path; continue; }
    if (type === "g" || type === "K") { await br.skip(padded); continue; }
    let name = cstr(h, 0, 100);
    // POSIX ustar splits long names into prefix + name; GNU uses the same
    // bytes for other fields, and says so with a different magic.
    if (cstr(h, 257, 6) === "ustar") { const pre = cstr(h, 345, 155); if (pre) name = pre + "/" + name; }
    if (longName) { name = longName; longName = null; }
    if (paxPath) { name = paxPath; paxPath = null; }
    let consumed = false;
    yield {
      name, size, type,
      async read() { consumed = true; const d = await br.read(padded); return d ? d.subarray(0, size) : null; },
    };
    if (!consumed && !(await br.skip(padded))) return;
  }
}

const MANIFEST_NAME = ".qdb-export.json";

/* What an archive holds, read here so its parts can be offered before a byte
   is uploaded. An export leads with its manifest, so for one of ours this
   stops after the first entry however large the file; any other tar is read
   to the end, decompressed as a stream and never held whole. The server
   checks everything again: this is for choosing, not for trusting. */
async function inspectArchive(file, onProgress) {
  const magic = new Uint8Array(await file.slice(0, 2).arrayBuffer());
  const gz = magic[0] === 0x1f && magic[1] === 0x8b;
  let seen = 0;
  let stream = file.stream().pipeThrough(new TransformStream({
    transform(chunk, ctl) { seen += chunk.byteLength; onProgress(seen / (file.size || 1)); ctl.enqueue(chunk); },
  }));
  if (gz) {
    if (typeof DecompressionStream !== "function") {
      throw new Error("This browser cannot read .gz files. Use a current browser, or gunzip the archive to a .tar first.");
    }
    stream = stream.pipeThrough(new DecompressionStream("gzip"));
  }
  const br = new ByteReader(stream.getReader());
  const groups = new Map();
  let manifest = null;
  let unsafe = false;
  let first = true;
  const bump = (t, kind, size) => {
    t[kind]++;
    if (kind === "files") t.bytes += size;
  };
  try {
    for await (const e of tarEntries(br)) {
      const isFirst = first;
      first = false;
      if (e.name.startsWith("/")) { unsafe = true; continue; }
      const comps = e.name.split("/").filter((c) => c && c !== ".");
      if (!comps.length) continue;
      if (comps.includes("..")) { unsafe = true; continue; }
      if (isFirst && comps.length === 1 && comps[0] === MANIFEST_NAME) {
        const data = await e.read();
        try {
          const m = JSON.parse(UTF8.decode(data));
          if (m && m.format === "qdb-export" && Array.isArray(m.groups)) { manifest = m; break; }
        } catch { /* not ours after all: read on */ }
        continue;
      }
      if (comps.some((c) => c.startsWith(".") || c === "_modules")) continue;
      const kind = { 5: "dirs", 2: "links", 0: "files", 7: "files" }[e.type];
      if (!kind) continue;
      let g = groups.get(comps[0]);
      if (!g) groups.set(comps[0], (g = { name: comps[0], files: 0, dirs: 0, links: 0, bytes: 0, loose: 0, members: new Map() }));
      bump(g, kind, e.size);
      if (comps.length === 2 && kind !== "dirs") g.loose++;
      if (comps.length > 1) {
        let m = g.members.get(comps[1]);
        if (!m) g.members.set(comps[1], (m = { name: comps[1], files: 0, dirs: 0, links: 0, bytes: 0, dir: false }));
        bump(m, kind, e.size);
        // As on the server: a member is a directory. A file directly in a
        // group is counted toward it and travels with it whole.
        if (comps.length > 2 || kind === "dirs") m.dir = true;
      }
    }
  } catch (e) {
    throw new Error(`The archive could not be read: ${e.message || e}`);
  } finally {
    br.cancel();
  }
  const byName = (a, b) => (a.name < b.name ? -1 : a.name > b.name ? 1 : 0);
  const list = manifest
    ? manifest.groups.map((g) => ({ ...g, members: (g.members || []).slice(), more: 0 }))
    : [...groups.values()].map((g) => ({ ...g, members: [...g.members.values()].filter((m) => m.dir), more: 0 }));
  list.sort(byName);
  for (const g of list) g.members.sort(byName);
  return { gz, manifest, unsafe, groups: list };
}

/* ---------------------------------------------------------------- import */

/* A merge is confirmed in the footer. A replace is previewed instead: the
   archive goes up once with preview=1, the server answers with everything the
   replace would remove, and only "Replace now" sends it again -- with the
   preview's digest, so the server refuses it if that list no longer holds. */
const imp = {
  file: null, archive: null, error: null, tree: null, reading: null, readBar: null, readToken: null,
  mode: "merge", confirm: false, preview: null, run: null, runBar: null, result: null, xhr: null, foot: null,
};

const importPolicy = () => (xfer.parts && xfer.parts.import) || { enabled: false, reason: null };
const exportPolicy = () => (xfer.parts && xfer.parts.export) || { enabled: false, reason: null };

/* Parts the server does not have yet carry a "new" badge; absence of a badge
   means the part exists and the import writes into it. */
function serverBadge(g, m) {
  if (!xfer.parts || !xfer.parts.available) return null;
  const sg = xfer.parts.groups.find((x) => x.name === g.name);
  const isNew = m ? sg && !sg.more && !sg.members.some((x) => x.name === m.name) : !sg;
  return isNew ? el("span", { class: "badge new", title: "not on this server yet" }, "new") : null;
}

function resetImport() {
  if (imp.xhr) imp.xhr.abort();
  Object.assign(imp, { file: null, archive: null, error: null, tree: null, reading: null, readToken: null,
    confirm: false, preview: null, run: null, result: null, xhr: null });
  paintImport();
}

async function openArchive(file) {
  const token = {};
  Object.assign(imp, { file, archive: null, error: null, tree: null, reading: 0, readToken: token,
    confirm: false, preview: null, run: null, result: null });
  paintImport();
  let frame = 0;
  try {
    const a = await inspectArchive(file, (f) => {
      if (imp.readToken !== token || frame) return;
      frame = requestAnimationFrame(() => {
        frame = 0;
        if (imp.readBar) imp.readBar.set(f, "Reading the archive", Math.round(f * 100) + "%");
      });
    });
    if (imp.readToken !== token) return;
    imp.archive = a;
    imp.tree = partsTree(a.groups, {
      cols: [{ label: "files", value: (r) => count(r.files) }, { label: "size", value: (r) => bytes(r.bytes) }],
      weight: (r) => r.bytes,
      sum: (r) => ({ files: r.files, bytes: r.bytes }),
      initial: "all",
      badge: serverBadge,
      // An export of db/_users holds every member of db it lists, yet not db:
      // sending db would let a replace remove the rest of it. So a group goes
      // as one part only when the archive was taken at it, and as its ticked
      // members otherwise. A tar without a manifest does not say, so it gets
      // the narrow reading: the group itself only when nothing narrower
      // would carry it (no members, or files directly inside it).
      wholeOk: (g) => (a.manifest
        ? a.manifest.parts.some((p) => p === g.name)
        : g.members.length === 0 || g.loose > 0),
      empty: "The archive holds nothing this dashboard would import.",
      onChange: () => { imp.confirm = false; paintImportFoot(); },
    });
  } catch (e) {
    if (imp.readToken !== token) return;
    imp.error = e.message;
  }
  imp.reading = null;
  paintImport();
}

function dropZone() {
  const input = el("input", { type: "file", accept: ".gz,.tgz,.tar,application/gzip,application/x-tar", hidden: true });
  input.addEventListener("change", () => { if (input.files[0]) openArchive(input.files[0]); });
  const z = el("div", { class: "drop", tabindex: "0", role: "button", "aria-label": "Choose an archive to import" },
    el("div", { class: "drop-icon" }, icon("archive")),
    el("strong", {}, "Drop an export here"),
    el("span", {}, "or ", el("span", { class: "link" }, "choose a file"), " · .tar.gz or .tar"),
    input);
  z.addEventListener("click", (e) => { if (e.target !== input) input.click(); });
  z.addEventListener("keydown", (e) => {
    if (e.key === "Enter" || e.key === " ") { e.preventDefault(); input.click(); }
  });
  z.addEventListener("dragover", (e) => { e.preventDefault(); z.classList.add("over"); });
  z.addEventListener("dragleave", () => z.classList.remove("over"));
  z.addEventListener("drop", (e) => {
    e.preventDefault();
    z.classList.remove("over");
    const f = e.dataTransfer && e.dataTransfer.files[0];
    if (f) openArchive(f);
  });
  return z;
}

function fileCard() {
  const a = imp.archive;
  const meta = [bytes(imp.file.size)];
  if (a && a.manifest) {
    meta.push("exported " + when(a.manifest.created));
    meta.push(plural(a.manifest.parts.length, "part"));
  } else if (a) {
    meta.push("plain tar archive, no manifest");
  }
  return el("div", { class: "filecard" },
    el("div", { class: "ficon" }, icon("archive")),
    el("div", { class: "fbody" },
      el("div", { class: "fname", title: imp.file.name }, imp.file.name),
      el("div", { class: "fmeta" }, meta.join(" · "))),
    !imp.run && el("button", {
      class: "btn ghost", type: "button", title: "Choose a different file", "aria-label": "Remove this file",
      onclick: resetImport,
    }, icon("x")));
}

function modeCards() {
  const card = (mode, title, text) => {
    const r = el("input", { type: "radio", name: "imp-mode", value: mode });
    r.checked = imp.mode === mode;
    r.addEventListener("change", () => { imp.mode = mode; imp.confirm = false; paintImport(); });
    return el("label", { class: `mode ${mode}` + (imp.mode === mode ? " on" : "") },
      r, el("div", {}, el("b", {}, title), el("span", {}, text)));
  };
  return el("div", { class: "modes", role: "radiogroup", "aria-label": "Import mode" },
    card("merge", "Merge", "Add and overwrite what the archive has. Everything else stays as it is."),
    card("replace", "Replace", "Each selected part becomes exactly the archive's copy; what it lacks is removed. "
      + "You see the list before anything is."));
}

/* What a replace would remove, from its preview. A directory is listed once,
   at the highest level the archive lacks it, with what is inside it. */
function previewPanel() {
  const v = imp.preview;
  const kids = [];
  if (!v.removals_total) {
    kids.push(callout("ok", "check", "Nothing will be removed.",
      "Every path under the selected parts is in the archive, so the replace only adds and overwrites."));
  } else {
    kids.push(callout("warn", "alert",
      `This replace removes ${plural(v.removals_total, "entry", "entries")} the archive does not have.`,
      `${plural(v.removed_files, "file")}, ${bytes(v.removed_bytes)}. They go to the trash bin, not away, but the site `
      + "stops seeing them. If any of it should stay, cancel and merge instead, or select narrower parts."));
    const kindIcon = { dir: "folder", link: "link", file: "doc" };
    kids.push(el("details", { class: "skips removals", open: true },
      el("summary", {}, `Removed by this replace (${count(v.removals_total)})`),
      el("ul", {},
        ...v.removals.map((r) => el("li", {},
          icon(kindIcon[r.kind] || "doc"),
          el("code", { title: r.path }, r.path),
          el("span", {}, r.kind === "dir" ? `${plural(r.files, "file")} · ${bytes(r.bytes)}` : bytes(r.bytes)))),
        v.removals_total > v.removals.length
          ? el("li", {}, el("span", {}, `and ${count(v.removals_total - v.removals.length)} more`)) : null)));
  }
  if (v.skipped_total) {
    kids.push(el("details", { class: "skips" },
      el("summary", {}, `${plural(v.skipped_total, "entry", "entries")} in the archive will not be imported`),
      el("ul", {},
        ...v.skipped.map((s) => el("li", {}, el("code", { title: s.path }, s.path), el("span", {}, s.reason))),
        v.skipped_total > v.skipped.length
          ? el("li", {}, el("span", {}, `and ${count(v.skipped_total - v.skipped.length)} more`)) : null)));
  }
  return el("div", { class: "card-body-block" }, ...kids);
}

function tile(label, n, hot) {
  return el("div", { class: "stat-tile" + (hot ? " hot" : "") }, el("b", {}, count(n || 0)), el("span", {}, label));
}

function resultPanel() {
  const r = imp.result;
  const kids = [];
  const counted = r.applied !== undefined;
  if (r.failed) {
    kids.push(callout("bad", "alert",
      counted && r.applied > 0 ? "The import stopped partway." : "Nothing was imported.",
      r.detail || r.error));
  } else {
    kids.push(callout("ok", "check",
      `Imported ${plural(r.parts.length, "part")} in ${secs(r.ms)}.`,
      r.mode === "replace" ? "Each selected part now matches the archive." : "Merged into what was already there."));
  }
  if (counted) {
    kids.push(el("div", { class: "stat-tiles" },
      tile("written", r.written + r.links), tile("unchanged", r.unchanged),
      tile("removed", r.removed), tile("skipped", r.skipped_total, r.skipped_total > 0)));
    if (r.trash) {
      kids.push(el("div", { class: "pathline" },
        el("span", { class: "hint" }, "Displaced files are in"),
        el("code", { title: r.trash }, r.trash),
        navigator.clipboard && el("button", {
          class: "btn ghost", type: "button", title: "Copy the path", "aria-label": "Copy the path",
          onclick: () => navigator.clipboard.writeText(r.trash).catch(() => {}),
        }, icon("copy"))));
    }
    if (r.skipped_total) {
      kids.push(el("details", { class: "skips" },
        el("summary", {}, `${plural(r.skipped_total, "entry", "entries")} not imported`),
        el("ul", {},
          ...r.skipped.map((s) => el("li", {}, el("code", { title: s.path }, s.path), el("span", {}, s.reason))),
          r.skipped_total > r.skipped.length
            ? el("li", {}, el("span", {}, `and ${count(r.skipped_total - r.skipped.length)} more`)) : null)));
    }
    if (!r.failed) {
      kids.push(el("p", { class: "hint" },
        "The daemon picks the change up through inotify; the counts in the header follow as it does."));
    }
  }
  return el("div", { class: "card-body-block" }, ...kids);
}

function paintImport() {
  const pol = importPolicy();
  const state = xfer.parts
    ? el("span", { class: "state" + (pol.enabled ? " ok" : ""), title: pol.enabled ? "uploads are accepted" : pol.reason || "" },
        pol.enabled ? "enabled" : "off")
    : null;
  const head = cardHead("import-title", "upload", "Import",
    "Apply an export back to this server. The whole archive is checked before anything is written.", state);
  const body = el("div", { class: "card-body" });
  const foot = el("footer", { class: "card-foot" });
  imp.foot = foot;
  $("#import-card").replaceChildren(head, body, foot);

  if (xfer.parts && !pol.enabled && !imp.result) {
    body.append(callout("warn", "lock", "Import is off on this dashboard.",
      (pol.reason || "") + " You can still open an archive here to see what it holds."));
  }
  if (!imp.file) {
    body.append(dropZone());
    paintImportFoot();
    return;
  }
  body.append(fileCard());
  if (imp.reading !== null) {
    imp.readBar = progressBar();
    imp.readBar.set(imp.reading || null, "Reading the archive", "");
    body.append(imp.readBar.el);
  } else if (imp.error) {
    body.append(callout("bad", "alert", "This file cannot be imported.", imp.error));
  } else if (imp.tree) {
    if (imp.archive.unsafe) {
      body.append(callout("bad", "alert", "This archive holds paths that climb out of its root.",
        "The server refuses such an archive outright, so importing it will fail."));
    }
    // A preview answers for one selection, so the selection holds still
    // while it is on screen; Cancel lets it move again.
    imp.tree.lock(!!(imp.run || imp.result || imp.preview));
    body.append(imp.tree.el);
    if (!imp.run && !imp.result && !imp.preview) {
      body.append(modeCards(), el("p", { class: "hint" },
        "Everything an import overwrites or removes is moved to the trash bin",
        pol.trash ? [" at ", el("code", {}, pol.trash)] : "", ", so a mistake can be undone by hand."));
    }
    if (imp.preview && !imp.run && !imp.result) body.append(previewPanel());
    if (imp.run) {
      imp.runBar = progressBar();
      imp.runBar.set(imp.run.frac, imp.run.label, imp.run.note);
      body.append(imp.runBar.el);
    }
    if (imp.result) body.append(resultPanel());
  }
  paintImportFoot();
}

function paintImportFoot() {
  const foot = imp.foot;
  if (!foot) return;
  const pol = importPolicy();
  const summary = (...k) => el("div", { class: "summary" }, ...k);
  const spacer = el("span", { class: "spacer" });
  // replaceChildren, unlike el(), would print a null child as "null".
  const put = (...kids) => foot.replaceChildren(...kids.filter((k) => k));

  if (!imp.file || !imp.tree) {
    put(summary(imp.file ? (imp.error ? "Choose another file." : "Reading…") : "Choose an archive to see its parts."),
      spacer, imp.error ? el("button", { class: "btn", type: "button", onclick: resetImport }, "Choose another file") : null);
    return;
  }
  if (imp.run) {
    put(summary(el("b", {}, imp.run.preview ? "Previewing…" : imp.mode === "replace" ? "Replacing…" : "Importing…"),
      imp.run.preview ? " Nothing is written yet." : " Keep this page open until it finishes."), spacer,
      imp.run.phase === "upload"
        ? el("button", { class: "btn ghost", type: "button", onclick: () => imp.xhr && imp.xhr.abort() }, "Cancel upload")
        : null);
    return;
  }
  if (imp.result) {
    put(summary(imp.result.failed ? "Import failed." : el("b", {}, "Done.")), spacer,
      // A failed run usually changed nothing, so the same archive and
      // selection are worth another go (a replace whose preview went stale
      // needs only a fresh one).
      imp.result.failed && imp.tree
        ? el("button", { class: "btn", type: "button", onclick: () => { imp.result = null; paintImport(); } }, "Back")
        : null,
      el("button", { class: "btn", type: "button", onclick: resetImport }, icon("upload"), "Import another archive"));
    return;
  }

  const sel = imp.tree.selected();
  const tot = imp.tree.totals();
  const replace = imp.mode === "replace";
  const partsLine = el("small", { title: sel.join(", ") }, sel.length > 4 ? sel.slice(0, 4).join(", ") + ", …" : sel.join(", "));
  if (imp.preview) {
    const n = imp.preview.removals_total;
    put(
      el("div", { class: "confirm" },
        `Replace ${plural(sel.length, "part")}` + (n ? `, removing ${plural(n, "entry", "entries")}?` : "? Nothing is removed."),
        partsLine),
      spacer,
      el("button", { class: "btn", type: "button", onclick: () => { imp.preview = null; paintImport(); } }, "Cancel"),
      el("button", { class: "btn danger", type: "button", onclick: () => startImport({ expect: imp.preview.digest }) },
        icon("upload"), "Replace now"));
    return;
  }
  if (imp.confirm) {
    put(
      el("div", { class: "confirm" }, `Merge ${plural(sel.length, "part")} into this server?`, partsLine),
      spacer,
      el("button", { class: "btn", type: "button", onclick: () => { imp.confirm = false; paintImportFoot(); } }, "Cancel"),
      el("button", { class: "btn primary", type: "button", onclick: () => startImport() }, icon("upload"), "Merge now"));
    return;
  }
  const why = !pol.enabled ? pol.reason || "import is off"
    : !sel.length ? "select at least one part" : null;
  put(
    summary(sel.length
      ? [el("b", {}, plural(tot.parts, "part")), ` · ${plural(tot.files, "file")} · ${bytes(tot.bytes)}`]
      : "Select the parts to import."),
    spacer,
    el("button", {
      class: "btn " + (replace ? "danger" : "primary"), type: "button", disabled: !!why, title: why,
      onclick: replace ? () => startImport({ preview: true }) : () => { imp.confirm = true; paintImportFoot(); },
    }, icon("upload"), replace ? "Preview replace…" : "Import…"));
}

function setRun(phase, frac, label, note) {
  imp.run = { phase, frac, label, note, preview: !!(imp.run && imp.run.preview) };
  if (imp.runBar) imp.runBar.set(frac, label, note);
  if (phase !== "upload") paintImportFoot();
}

/* The upload goes through XHR for its upload-progress events; the answer is a
   stream of JSON lines (progress, then one done/error line -- or, for a
   preview, one preview line), read as it arrives from responseText. */
function startImport({ preview = false, expect = null } = {}) {
  const pairs = imp.tree.selected().map((p) => ["part", p]);
  pairs.push(["mode", imp.mode]);
  if (preview) pairs.push(["preview", "1"]);
  if (expect) pairs.push(["expect", expect]);
  imp.confirm = false;
  imp.preview = null;
  imp.result = null;
  imp.run = { phase: "upload", frac: 0, label: "Uploading", note: "", preview };
  paintImport();

  const xhr = new XMLHttpRequest();
  imp.xhr = xhr;
  xhr.open("POST", apiUrl("api/import", pairs));
  for (const [k, v] of Object.entries(authHeaders())) xhr.setRequestHeader(k, v);
  xhr.setRequestHeader("Content-Type", imp.archive.gz ? "application/gzip" : "application/x-tar");
  xhr.upload.onprogress = (e) => {
    if (e.lengthComputable) setRun("upload", e.loaded / e.total, "Uploading", `${bytes(e.loaded)} of ${bytes(e.total)}`);
  };
  xhr.upload.onload = () => setRun("wait", null, "Waiting for the server", "");
  let seen = 0;
  let finished = false;
  const consume = () => {
    if (xhr.status !== 200) return;
    const text = xhr.responseText || "";
    let nl;
    while ((nl = text.indexOf("\n", seen)) !== -1) {
      const line = text.slice(seen, nl);
      seen = nl + 1;
      let m;
      try { m = JSON.parse(line); } catch { continue; }
      if (m.phase === "received") setRun("scan", 0, "Checking the archive", "");
      else if (m.phase === "scan") setRun("scan", m.total ? m.done / m.total : null, "Checking the archive", m.total ? pct(m.done, m.total) : "");
      else if (m.phase === "apply") setRun("apply", m.total ? m.done / m.total : null, "Applying", `${count(m.done)} of ${count(m.total)}`);
      else if (m.phase === "prune") setRun("prune", null, "Removing what the archive lacks", "");
      else if (m.phase === "preview") { finished = true; finishPreview(m.result); }
      else if (m.phase === "done" || m.phase === "error") { finished = true; finishImport(m.result, m.phase === "error"); }
    }
  };
  xhr.onprogress = consume;
  xhr.onload = () => {
    if (xhr.status === 401) signIn.show();
    if (xhr.status !== 200) {
      let d = {};
      try { d = JSON.parse(xhr.responseText); } catch { /* not JSON */ }
      finishImport({ error: d.error || `HTTP ${xhr.status}`, detail: d.detail || xhr.statusText }, true);
      return;
    }
    consume();
    if (!finished) {
      finishImport({ error: "no result", detail: "The connection closed before the server reported a result. "
        + "Check the dashboard's log, and the trash bin for anything already displaced." }, true);
    }
  };
  xhr.onerror = () => finishImport({ error: "upload failed", detail: "The connection failed. With a large archive, "
    + "a proxy in front of the dashboard may be capping the request size." }, true);
  xhr.onabort = () => { imp.run = null; imp.xhr = null; paintImport(); };
  xhr.send(imp.file);
}

function finishPreview(result) {
  if (!imp.run) return;
  imp.xhr = null;
  imp.run = null;
  imp.runBar = null;
  imp.preview = result;
  paintImport();
}

function finishImport(result, failed) {
  if (!imp.run) return;
  imp.xhr = null;
  imp.run = null;
  imp.runBar = null;
  imp.result = Object.assign({}, result, { failed });
  paintImport();
  pollStatus();
  // The daemon applies the change through inotify; give it a moment before
  // the parts are weighed again.
  setTimeout(loadParts, 1500);
}

function loadParts() {
  return api("api/parts")
    .then((d) => {
      xfer.parts = d;
      renderExport(d);
      if (!imp.run) paintImport();
    })
    .catch((e) => {
      $("#export-card").replaceChildren(
        cardHead("export-title", "download", "Export", "Download parts of the data root as a .tar.gz."),
        el("div", { class: "card-body" }, callout("bad", "alert", "The parts could not be listed.", (e.body && e.body.detail) || e.message)));
    });
}

/* ---------------------------------------------------------------- sign-in */

/* Shown when the API answers 401: the server is configured with a token and
   this page has none, or one it no longer accepts. The token is tried against
   the server before it is kept, so a typo is caught here rather than as a
   page full of errors. The wording names no setting: this script is served to
   anyone who can reach the port, before any token is checked. */
const signIn = {
  node: null,

  show() {
    if (this.node) return;
    const rejected = !!TOKEN;
    // A kept token the server turned down must not come back on reload.
    if (rejected && tokenFrom === "store") tokenStore.clear();

    const input = el("input", {
      type: "password", name: "token", autocomplete: "current-password", spellcheck: "false",
      placeholder: "Paste the access token", "aria-label": "Access token",
    });
    const remember = el("input", { type: "checkbox" });
    const err = el("p", { class: "err", role: "alert" });
    const btn = el("button", { class: "btn primary", type: "submit" }, icon("lock"), "Unlock");
    const form = el("form", { class: "card-body", novalidate: true },
      input,
      el("label", { class: "check" }, remember, "Keep me signed in on this browser"),
      err,
      btn);
    form.addEventListener("submit", (e) => {
      e.preventDefault();
      this.submit(input, remember.checked, err, btn);
    });
    const card = el("section", { class: "card", role: "dialog", "aria-modal": "true", "aria-labelledby": "signin-title" },
      cardHead("signin-title", "lock",
        rejected ? "That token is not accepted" : "Sign in to the qdb dashboard",
        rejected
          ? "The server's token has changed, or the one this page had was wrong. Paste the current one."
          : "This dashboard is protected. Paste its access token to continue."),
      form);
    this.node = el("div", { class: "signin" }, card);
    document.body.append(this.node);
    input.focus();
  },

  async submit(input, remember, err, btn) {
    const t = input.value.trim();
    if (!t) {
      err.textContent = "Paste the token first.";
      input.focus();
      return;
    }
    btn.disabled = true;
    err.textContent = "";
    try {
      const qs = authQuery(new URLSearchParams(), t).toString();
      const r = await fetch("api/summary" + (qs ? "?" + qs : ""),
        { ...FRESH, headers: { Accept: "application/json", ...authHeaders(t) } });
      if (r.status === 401) {
        err.textContent = "That is not the token this server expects.";
        input.select();
        return;
      }
      // Anything but 401 means the token passed: the gate runs before any
      // route, and a route that then fails reports that in its own view.
      this.accept(t, remember);
    } catch {
      err.textContent = "The server could not be reached.";
    } finally {
      btn.disabled = false;
    }
  },

  accept(t, remember) {
    TOKEN = t;
    tokenFrom = "store";
    tokenStore.set(t, remember);
    // A token in the address that the server turned down would win again on
    // the next reload; the one just accepted replaces it.
    if (URL_TOKEN !== null) {
      const u = new URL(location.href);
      u.searchParams.delete("token");
      history.replaceState(null, "", u.pathname + u.search + u.hash);
    }
    this.node.remove();
    this.node = null;
    paintSignOut();
    pollStatus();
    renderBrowser();
    route();
  },
};

/* Signing out forgets a token the page kept. One that came in the address is
   the address's to keep, so there is nothing here to undo for it. A reload
   then starts clean, with nothing of the site left on screen. */
function paintSignOut() {
  const old = $("#signout");
  if (old) old.remove();
  if (tokenFrom !== "store") return;
  $("#status").append(el("button", {
    id: "signout", class: "btn ghost signout", type: "button",
    title: "Sign out: forget the token on this browser", "aria-label": "Sign out",
    onclick: () => { tokenStore.clear(); location.reload(); },
  }, icon("logout")));
}

/* --------------------------------------------------------------- routing */

let statsTimer = null;

function route() {
  const h = location.hash || "#/files";
  const node = h.match(/^#\/node\/(.*)$/);
  const sizes = h.match(/^#\/sizes(?:\/(.*))?$/);
  const stats = h === "#/stats";
  const transfer = h === "#/transfer";
  const view = stats ? "stats" : sizes ? "sizes" : transfer ? "transfer" : "files";

  $("#files-view").hidden = view !== "files";
  $("#sizes-view").hidden = view !== "sizes";
  $("#stats-view").hidden = view !== "stats";
  $("#transfer-view").hidden = view !== "transfer";
  document.querySelectorAll("#bar nav a").forEach((a) =>
    a.classList.toggle("on", (a.dataset.view || "files") === view));

  clearInterval(statsTimer);
  statsTimer = null;
  hideTip();

  if (view === "stats") {
    loadStats();
    statsTimer = setInterval(loadStats, 5000);
    return;
  }
  if (view === "sizes") {
    sizeName = sizes[1] ? decodeURIComponent(sizes[1]) : null;
    loadSizes();
    return;
  }
  if (view === "transfer") {
    if (!xfer.parts) paintImport();
    loadParts();
    return;
  }
  if (node) showNode(decodeURIComponent(node[1]));
}

function init() {
  $("#mode").addEventListener("click", (e) => {
    const b = e.target.closest("button[data-mode]");
    if (!b) return;
    mode = b.dataset.mode;
    listOffset = 0;
    $("#mode").querySelectorAll("button").forEach((x) => x.classList.toggle("on", x === b));
    renderBrowser();
  });

  let debounce;
  $("#q").addEventListener("input", () => {
    clearTimeout(debounce);
    debounce = setTimeout(() => {
      // A filter is a question about the whole index, and the tree can only
      // answer it for what happens to be expanded -- so typing switches views.
      if (mode !== "list" && $("#q").value.trim()) {
        mode = "list";
        $("#mode").querySelectorAll("button").forEach((x) => x.classList.toggle("on", x.dataset.mode === "list"));
      }
      listOffset = 0;
      renderBrowser();
    }, 180);
  });

  $("#metric").addEventListener("click", (e) => {
    const b = e.target.closest("button[data-metric]");
    if (!b || b.dataset.metric === sizeMetric) return;
    sizeMetric = b.dataset.metric;
    $("#metric").querySelectorAll("button").forEach((x) => x.classList.toggle("on", x === b));
    loadSizes();
  });

  // The treemap is laid out in pixels, so it has to be laid out again when the
  // pixels change. Debounced: a drag fires this continuously, and each redraw
  // rebuilds every tile.
  let resizeTimer;
  window.addEventListener("resize", () => {
    if ($("#sizes-view").hidden || !sizeData) return;
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(() => drawTreemap(sizeData), 120);
  });

  window.addEventListener("hashchange", route);
  paintSignOut();
  pollStatus();
  setInterval(pollStatus, 5000);
  renderBrowser();
  route();
}

init();
