//! Export and import for `qdbstat --dashboard`: parts of the data root as a
//! plain `.tar.gz`, and the same archive applied back.
//!
//! Everything else the dashboard shows comes from the segment. This does not,
//! and on purpose: an archive is a backup, and a backup of "what PHP is being
//! served" would miss the payload files (`assets`, `files`), every document
//! over `quanta_db.image_max_doc_kb`, and the links as links. The files are
//! the source of truth (see the README), so the files are what is archived.
//!
//! The rules that shape it:
//!
//!   * **A part is a directory under the root.** The listing offers two
//!     levels — the root's directories (`db`) and theirs (`db/_users`) —
//!     because the first level alone is too coarse on a Quanta site, whose
//!     root holds `db/` and `_tpl/` and nothing a person would pick between.
//!   * **What the daemon never indexes is never exported or imported**:
//!     dot-prefixed names and `_modules`, the same rule as `store::skip_dir`.
//!     That rule is what keeps module code, `.env` and VCS metadata out of an
//!     archive, and — on the way in — keeps an archive from planting them.
//!   * **Links survive a move.** Quanta writes container links as absolute
//!     paths. An export rewrites the ones that point inside the root as
//!     relative, so the archive does not carry one deployment's paths; an
//!     import turns them back into absolute paths under *its* root, and drops
//!     any link that would land outside it.
//!   * **An import validates the whole archive before it writes a byte.** The
//!     upload is spooled to a temp file and read twice: once to check every
//!     entry (paths, types, sizes, the gzip trailer), once to apply it. A
//!     truncated or hostile archive is refused with nothing changed.
//!   * **Nothing an import displaces is lost.** Every file it overwrites and
//!     everything a replace removes goes to the trash bin, under one
//!     `<unix ts>-import` directory per run. The trash is *outside* the site
//!     directory, as Quanta's own is: the legacy `find` fallback does not skip
//!     dot-directories, so a trash folder inside the root would offer stale
//!     copies of nodes to every name lookup that reached it.
//!   * **A replace is previewed before it removes anything.** A preview run
//!     checks the whole archive and lists what the replace would remove:
//!     every path under the selected parts that the archive does not have, a
//!     directory whole. The replace names that list's digest, is refused with
//!     nothing changed if what it would remove is no longer exactly that, and
//!     then removes that list and nothing more. A plain tar carries no
//!     manifest saying which parts it was taken at, so for one assembled by
//!     hand this list is the only warning that a directory it lacks is about
//!     to go.
//!   * Each file lands by temp file + rename in its own directory, so a reader
//!     sees the old document or the new one, never half of one. The import as
//!     a whole is not a transaction: it is a maintenance operation, and the
//!     daemon picks the changes up through inotify like any other write.
#![allow(dead_code)]

use std::cell::Cell;
use std::collections::{BTreeMap, HashMap, HashSet};
use std::ffi::OsStr;
use std::fs::{self, File, OpenOptions};
use std::io::{self, BufReader, Read, Seek, SeekFrom, Write};
use std::os::unix::ffi::OsStrExt;
use std::os::unix::fs::{DirBuilderExt, MetadataExt, OpenOptionsExt};
use std::os::unix::io::AsRawFd;
use std::path::{Component, Path, PathBuf};
use std::rc::Rc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use serde_json::{json, Value};

use crate::own;
use crate::shm::SegmentReader;

/// First entry of every export: what it holds, so an import page can list the
/// parts without reading the rest of a multi-gigabyte archive.
pub const MANIFEST: &str = ".qdb-export.json";
/// Last entry of an export that could not read everything it was asked for.
/// The status line went out before the walk, so this is the only place left
/// to say so.
pub const ERRORS_FILE: &str = ".qdb-export-errors.txt";
pub const FORMAT: &str = "qdb-export";
pub const FORMAT_VERSION: u64 = 1;

/// Default cap on an import's *uncompressed* size, in MiB. The uncompressed
/// size is the one that matters: it is what lands on disk, and a small gzip
/// can expand into a full one.
pub const DEFAULT_IMPORT_MAX_MB: u64 = 2048;

/// Members listed per group. A root that is itself `db/` has a group per
/// top-level node, and `_users` alone can hold tens of thousands; the rest
/// still travel with their group, they just are not offered one by one.
const MEMBERS_MAX: usize = 500;
/// Nesting beyond this is taken as a loop or an attack, not a node tree.
const MAX_DEPTH: usize = 128;
/// Entries per archive. Bounds the replace-mode path set as much as anything.
const MAX_ENTRIES: u64 = 5_000_000;
/// Files up to this size are compared with what is on disk, so re-importing
/// an export changes nothing (no write, no inotify event, no trash entry).
/// Larger ones are written unconditionally rather than buffered.
const COMPARE_MAX: u64 = 8 << 20;
/// Skipped entries itemised in a result; the rest are only counted.
const SKIPPED_SHOWN: usize = 200;
/// A manifest is a few KB; anything far larger is not ours.
const MANIFEST_MAX: u64 = 4 << 20;
/// Progress lines at most this often.
const PROGRESS_EVERY: Duration = Duration::from_millis(250);

/// What the dashboard may do with the root. Built once at startup.
#[derive(Clone)]
pub struct Policy {
    /// Canonical data root, or `None` when qdbstat was pointed at a segment
    /// (`--shm` + `--data-dir`) without naming the root it came from.
    pub root: Option<PathBuf>,
    /// The root as configured, before canonicalisation. Symlink targets are
    /// written with this spelling because it is the one Quanta writes them
    /// with (`Environment->dir['docroot']`), and a reader comparing link
    /// targets textually should not see an import as a change.
    pub link_root: Option<PathBuf>,
    pub export: bool,
    /// Why export is off, in words an operator can act on.
    pub export_off: Option<String>,
    pub import: bool,
    /// Why import is off, in words an operator can act on.
    pub import_off: Option<String>,
    /// Cap on an import's uncompressed size, and therefore on its upload.
    pub max_bytes: u64,
    /// Trash bin root; each import makes `<unix ts>-import` under it.
    pub trash: Option<PathBuf>,
    /// Where uploads are spooled before they are validated.
    pub spool_dir: PathBuf,
}

impl Policy {
    /// Export only, no root: what a dashboard started without one gets.
    pub fn none() -> Policy {
        Policy {
            root: None,
            link_root: None,
            export: false,
            export_off: Some("qdbstat was started without a data root.".into()),
            import: false,
            import_off: Some("qdbstat was started without a data root.".into()),
            max_bytes: DEFAULT_IMPORT_MAX_MB << 20,
            trash: None,
            spool_dir: std::env::temp_dir(),
        }
    }

    /// The spelling symlink targets are written with.
    fn link_spelling(&self) -> Option<&Path> {
        self.link_root.as_deref().or(self.root.as_deref())
    }
}

/// The daemon's rule for what is not a node (`store::skip_dir`), applied to
/// every name an archive carries in either direction.
pub fn excluded(name: &str) -> bool {
    name.starts_with('.') || name == "_modules"
}

/// `path` is `ancestor` or below it, component-wise: `db` covers `db/_users`
/// but not `db2`.
fn covers(ancestor: &str, path: &str) -> bool {
    path == ancestor
        || (path.len() > ancestor.len()
            && path.starts_with(ancestor)
            && path.as_bytes()[ancestor.len()] == b'/')
}

/// One part name from a request, as a clean root-relative path.
///
/// A part reaches the filesystem, unlike a node name elsewhere in the
/// dashboard, so this is the traversal check: plain components only, none
/// of them a name the daemon would not index.
pub fn parse_part(raw: &str) -> Result<String, String> {
    let t = raw.trim_matches('/');
    if t.is_empty() {
        return Err("an empty part would name the whole root; select its parts instead".into());
    }
    if t.len() > 4096 || t.contains('\0') {
        return Err(format!("{raw:?} is not a usable part name"));
    }
    for c in t.split('/') {
        if c.is_empty() || c == "." || c == ".." {
            return Err(format!("{raw:?} is not a plain relative path"));
        }
        if excluded(c) {
            return Err(format!(
                "{raw:?}: dot-prefixed names and _modules are not part of the database"
            ));
        }
    }
    Ok(t.to_string())
}

/// Parse, sort and de-overlap a request's parts: `db` and `db/_users`
/// together mean `db`, and an archive must not hold the subtree twice.
pub fn normalize_parts(raw: &[String]) -> Result<Vec<String>, String> {
    let mut v = raw.iter().map(|r| parse_part(r)).collect::<Result<Vec<_>, _>>()?;
    if v.is_empty() {
        return Err("select at least one part".into());
    }
    // Sorted, an ancestor always precedes its descendants (it is their prefix).
    v.sort();
    v.dedup();
    let mut out: Vec<String> = Vec::new();
    for p in v {
        if !out.iter().any(|a| covers(a, &p)) {
            out.push(p);
        }
    }
    Ok(out)
}

/// The first component of a part may be a symlink — a `db` that is a link to
/// a mounted volume is deployment layout — but nothing below it may be: not
/// the part itself, and not a directory on the way to it. A link at `db/x` is
/// a Quanta container link: archiving it as a part would copy its target
/// under the link's name (and importing that copy would make a second
/// directory with the target's node name); importing into it would write
/// into whatever it points at, and a replace would prune that.
///
/// Checked when an export or import is planned, again before an import's
/// first write (the tree can change while an upload arrives), and once more
/// for each part as it is written to.
fn check_part_on_disk(root: &Path, part: &str) -> Result<(), String> {
    let mut cur = root.to_path_buf();
    for (i, c) in part.split('/').enumerate() {
        cur.push(c);
        if i == 0 {
            continue;
        }
        match fs::symlink_metadata(&cur) {
            Ok(md) if md.file_type().is_symlink() => {
                let at: Vec<&str> = part.split('/').take(i + 1).collect();
                return Err(format!(
                    "{} is a link on this server; export or import the directory that holds it",
                    at.join("/")
                ));
            }
            Ok(_) => {}
            // Nothing exists from here down, so nothing here is a link.
            Err(_) => break,
        }
    }
    Ok(())
}

// ---------------------------------------------------------------------------
// Listing
// ---------------------------------------------------------------------------

#[derive(Default, Clone, Copy)]
struct Weight {
    nodes: u64,
    doc_bytes: u64,
}

/// Node count and document bytes per first-level and second-level path,
/// from the segment. Keys borrow the mapping, so the pass allocates one map
/// entry per distinct part and nothing per node.
fn weights<'a>(seg: &'a SegmentReader) -> (HashMap<&'a str, Weight>, HashMap<&'a str, Weight>) {
    let mut groups: HashMap<&'a str, Weight> = HashMap::new();
    let mut members: HashMap<&'a str, Weight> = HashMap::new();
    seg.for_each_live(|rec| {
        let rp: &'a str = rec.rel_path();
        if rp.is_empty() {
            return;
        }
        let docs: u64 = rec.langs().iter().map(|l| l.doc_size.max(0) as u64).sum();
        let mut slashes = rp.match_indices('/').map(|(i, _)| i);
        let g_end = slashes.next().unwrap_or(rp.len());
        let m_end = slashes.next().unwrap_or(rp.len());
        let g = groups.entry(&rp[..g_end]).or_default();
        g.nodes += 1;
        g.doc_bytes += docs;
        if g_end < rp.len() {
            let m = members.entry(&rp[..m_end]).or_default();
            m.nodes += 1;
            m.doc_bytes += docs;
        }
    });
    (groups, members)
}

/// Directories a part can be, directly inside `dir`, sorted by name.
/// `follow_links` admits symlinks to directories (the first level, where a
/// link is deployment layout) or not (below it, where a link is a container
/// link; see `check_part_on_disk`). Non-UTF-8 names are left out: they cannot
/// travel through a query string or the JSON this is rendered from.
fn list_dirs(dir: &Path, follow_links: bool) -> Vec<(String, bool)> {
    let Ok(rd) = fs::read_dir(dir) else { return Vec::new() };
    let mut out = Vec::new();
    for e in rd.flatten() {
        let Ok(name) = e.file_name().into_string() else { continue };
        if excluded(&name) {
            continue;
        }
        let Ok(ft) = e.file_type() else { continue };
        let link = ft.is_symlink();
        let is_dir = if link {
            follow_links && fs::metadata(e.path()).map(|m| m.is_dir()).unwrap_or(false)
        } else {
            ft.is_dir()
        };
        if is_dir {
            out.push((name, link));
        }
    }
    out.sort();
    out
}

/// `/api/parts`: what can be exported, weighed from the segment when there is
/// one, and what this dashboard will accept back.
pub fn parts_json(p: &Policy, seg: Option<&SegmentReader>) -> Value {
    let export = json!({ "enabled": p.export, "reason": p.export_off });
    let import = json!({
        "enabled": p.import,
        "reason": p.import_off,
        "max_bytes": p.max_bytes,
        "trash": p.trash.as_ref().map(|t| t.display().to_string()),
    });
    let Some(root) = &p.root else {
        return json!({
            "available": false,
            "reason": "qdbstat was started without a data root (--root or QUANTA_DB_ROOT), \
                       so there is no directory to export from",
            "export": export,
            "import": import,
            "groups": [],
        });
    };

    let (gw, mw) = seg.map(weights).unwrap_or_default();
    let weigh = |w: Option<&Weight>| match (seg, w) {
        (None, _) => (Value::Null, Value::Null),
        (Some(_), Some(w)) => (json!(w.nodes), json!(w.doc_bytes)),
        (Some(_), None) => (json!(0), json!(0)),
    };

    let mut groups = Vec::new();
    for (name, link) in list_dirs(root, true) {
        let mut members = list_dirs(&root.join(&name), false);
        let more = members.len().saturating_sub(MEMBERS_MAX);
        members.truncate(MEMBERS_MAX);
        let members: Vec<Value> = members
            .into_iter()
            .map(|(m, _)| {
                let key = format!("{name}/{m}");
                let (nodes, docs) = weigh(mw.get(key.as_str()));
                json!({ "name": m, "nodes": nodes, "doc_bytes": docs })
            })
            .collect();
        let (nodes, docs) = weigh(gw.get(name.as_str()));
        groups.push(json!({
            "name": name,
            "link": link,
            "nodes": nodes,
            "doc_bytes": docs,
            "members": members,
            "more": more,
        }));
    }

    json!({
        "available": true,
        "indexed": seg.is_some(),
        "epoch": seg.map(|s| s.epoch),
        "export": export,
        "import": import,
        "groups": groups,
    })
}

// ---------------------------------------------------------------------------
// Walking
// ---------------------------------------------------------------------------

/// What a walk callback is told about one entry.
type Visit<'v> = dyn FnMut(&str, &Path, &fs::Metadata, &mut Vec<String>) -> io::Result<()> + 'v;

/// Visit `part` and, when it is a directory, everything below it that is part
/// of the database. The part itself is reached through symlinks (see
/// `check_part_on_disk`); nothing below it is — a link there is visited as a
/// link. Problems reading the tree are collected in `errors`; an error from
/// `visit` aborts, because that is the archive's writer failing.
fn walk_part(root: &Path, part: &str, errors: &mut Vec<String>, visit: &mut Visit<'_>) -> io::Result<()> {
    let abs = root.join(part);
    let md = match fs::metadata(&abs) {
        Ok(m) => m,
        Err(e) => {
            errors.push(format!("{part}: {e}"));
            return Ok(());
        }
    };
    visit(part, &abs, &md, errors)?;
    if md.is_dir() {
        walk_dir(&abs, part, 1, errors, visit)?;
    }
    Ok(())
}

fn walk_dir(
    dir: &Path,
    rel: &str,
    depth: usize,
    errors: &mut Vec<String>,
    visit: &mut Visit<'_>,
) -> io::Result<()> {
    let rd = match fs::read_dir(dir) {
        Ok(r) => r,
        Err(e) => {
            errors.push(format!("{rel}: {e}"));
            return Ok(());
        }
    };
    let mut names: Vec<String> = Vec::new();
    for e in rd {
        match e {
            Ok(e) => match e.file_name().into_string() {
                Ok(n) if !excluded(&n) => names.push(n),
                Ok(_) => {}
                Err(raw) => errors.push(format!(
                    "{rel}/{}: name is not UTF-8, skipped",
                    raw.to_string_lossy()
                )),
            },
            Err(e) => errors.push(format!("{rel}: {e}")),
        }
    }
    // Sorted so two exports of the same tree are the same archive.
    names.sort();
    for name in names {
        let abs = dir.join(&name);
        let r = format!("{rel}/{name}");
        let md = match fs::symlink_metadata(&abs) {
            Ok(m) => m,
            Err(e) => {
                errors.push(format!("{r}: {e}"));
                continue;
            }
        };
        visit(&r, &abs, &md, errors)?;
        if md.is_dir() {
            if depth + 1 >= MAX_DEPTH {
                errors.push(format!("{r}: nested deeper than {MAX_DEPTH} levels, not descended"));
                continue;
            }
            walk_dir(&abs, &r, depth + 1, errors, visit)?;
        }
    }
    Ok(())
}

// ---------------------------------------------------------------------------
// Export
// ---------------------------------------------------------------------------

/// A validated export request. Building it touches nothing but `stat`, so a
/// bad request is answered with a status code before the download starts.
pub struct ExportPlan {
    root: PathBuf,
    link_root: PathBuf,
    parts: Vec<String>,
}

impl ExportPlan {
    pub fn parts(&self) -> &[String] {
        &self.parts
    }
}

pub fn plan_export(p: &Policy, raw_parts: &[String]) -> Result<ExportPlan, (u16, String)> {
    if !p.export {
        let why = p.export_off.as_deref().unwrap_or_default();
        return Err((403, format!("Export is off. {why}").trim_end().to_string()));
    }
    let Some(root) = &p.root else {
        return Err((503, "no data root configured".into()));
    };
    let parts = normalize_parts(raw_parts).map_err(|e| (400, e))?;
    for part in &parts {
        check_part_on_disk(root, part).map_err(|e| (400, e))?;
        if fs::metadata(root.join(part)).is_err() {
            return Err((404, format!("{part} does not exist under the data root")));
        }
    }
    Ok(ExportPlan {
        root: root.clone(),
        link_root: p.link_spelling().unwrap_or(root).to_path_buf(),
        parts,
    })
}

#[derive(Default, Clone, Copy)]
struct Tally {
    files: u64,
    dirs: u64,
    links: u64,
    bytes: u64,
}

impl Tally {
    fn add(&mut self, md: &fs::Metadata) {
        let ft = md.file_type();
        if ft.is_symlink() {
            self.links += 1;
        } else if ft.is_dir() {
            self.dirs += 1;
        } else if ft.is_file() {
            self.files += 1;
            self.bytes += md.len();
        }
    }

    fn json(&self) -> serde_json::Map<String, Value> {
        let mut m = serde_json::Map::new();
        m.insert("files".into(), json!(self.files));
        m.insert("dirs".into(), json!(self.dirs));
        m.insert("links".into(), json!(self.links));
        m.insert("bytes".into(), json!(self.bytes));
        m
    }
}

/// The manifest's tree: the same two levels the listing offers, so an import
/// page can offer any of them from an archive exported at either. As in the
/// listing, a member is a real directory; a file or link directly inside a
/// group counts toward the group and travels with it whole.
fn manifest(plan: &ExportPlan, created: u64) -> Value {
    let mut groups: BTreeMap<String, (Tally, BTreeMap<String, (Tally, bool)>)> = BTreeMap::new();
    let mut ignored = Vec::new();
    for part in &plan.parts {
        let _ = walk_part(&plan.root, part, &mut ignored, &mut |rel, _abs, md, _errs| {
            let mut it = rel.splitn(3, '/');
            let g = it.next().unwrap_or_default();
            let entry = groups.entry(g.to_string()).or_default();
            entry.0.add(md);
            if let Some(m) = it.next() {
                let member = entry.1.entry(m.to_string()).or_default();
                member.0.add(md);
                // Below the part the walk does not follow links, so this is
                // the entry itself: a directory, not a link to one.
                if it.next().is_some() || md.file_type().is_dir() {
                    member.1 = true;
                }
            }
            Ok(())
        });
    }
    let groups: Vec<Value> = groups
        .into_iter()
        .map(|(name, (t, members))| {
            let mut g = t.json();
            g.insert("name".into(), json!(name));
            g.insert(
                "members".into(),
                Value::Array(
                    members
                        .into_iter()
                        .filter(|(_, (_, dir))| *dir)
                        .map(|(m, (t, _))| {
                            let mut v = t.json();
                            v.insert("name".into(), json!(m));
                            Value::Object(v)
                        })
                        .collect(),
                ),
            );
            Value::Object(g)
        })
        .collect();
    json!({
        "format": FORMAT,
        "version": FORMAT_VERSION,
        "created": created,
        "generator": "qdbstat",
        "parts": plan.parts,
        "groups": groups,
    })
}

/// `<root>/a/b` → `a/b`, for a link target that resolves inside the root by
/// any of its spellings: the canonical root, the root as configured (a site
/// alias is a symlink to the site), or the target's own resolved path (`db`
/// may be a link to a volume while Quanta writes targets through it).
fn inside_root<'p>(root: &Path, link_root: &Path, target: &'p Path) -> Option<PathBuf> {
    if let Ok(real) = fs::canonicalize(target) {
        if let Ok(inner) = real.strip_prefix(root) {
            return Some(inner.to_path_buf());
        }
    }
    let lex = lexical(target)?;
    lex.strip_prefix(root)
        .or_else(|_| lex.strip_prefix(link_root))
        .ok()
        .map(Path::to_path_buf)
}

/// The path from directory `from` to `to`, both root-relative.
fn relative_path(from: &Path, to: &Path) -> PathBuf {
    let f: Vec<_> = from.components().collect();
    let t: Vec<_> = to.components().collect();
    let common = f.iter().zip(&t).take_while(|(a, b)| a == b).count();
    let mut out = PathBuf::new();
    for _ in common..f.len() {
        out.push("..");
    }
    for c in &t[common..] {
        out.push(c.as_os_str());
    }
    if out.as_os_str().is_empty() {
        out.push(".");
    }
    out
}

/// Normalise `.` and `..` without touching the filesystem. `None` for a path
/// that climbs above `/`, which no target worth keeping does.
fn lexical(p: &Path) -> Option<PathBuf> {
    let mut out = PathBuf::new();
    for c in p.components() {
        match c {
            Component::RootDir => out.push("/"),
            Component::CurDir => {}
            Component::ParentDir => {
                if !out.pop() {
                    return None;
                }
            }
            Component::Normal(s) => out.push(s),
            Component::Prefix(_) => return None,
        }
    }
    Some(out)
}

fn gnu_header(kind: tar::EntryType, mode: u32, mtime: i64, size: u64) -> tar::Header {
    let mut h = tar::Header::new_gnu();
    h.set_entry_type(kind);
    h.set_mode(mode);
    h.set_mtime(mtime.max(0) as u64);
    h.set_size(size);
    h
}

/// Stream the archive into `out`. Errors reading the tree are written into
/// the archive itself (`ERRORS_FILE`); an error writing `out` aborts, since
/// that is the client going away.
pub fn write_export(plan: &ExportPlan, out: &mut dyn Write) -> io::Result<()> {
    let created = unix_now();
    let gz = flate2::write::GzEncoder::new(out, flate2::Compression::default());
    let mut tb = tar::Builder::new(gz);

    let man = serde_json::to_vec_pretty(&manifest(plan, created)).unwrap_or_default();
    let mut h = gnu_header(tar::EntryType::Regular, 0o644, created as i64, man.len() as u64);
    tb.append_data(&mut h, MANIFEST, man.as_slice())?;

    let mut errors: Vec<String> = Vec::new();
    for part in &plan.parts {
        walk_part(&plan.root, part, &mut errors, &mut |rel, abs, md, errs| {
            let ft = md.file_type();
            if ft.is_symlink() {
                let target = match fs::read_link(abs) {
                    Ok(t) => t,
                    Err(e) => {
                        errs.push(format!("{rel}: {e}"));
                        return Ok(());
                    }
                };
                let portable = if target.is_absolute() {
                    match inside_root(&plan.root, &plan.link_root, &target) {
                        Some(inner) => {
                            let from = Path::new(rel).parent().unwrap_or(Path::new(""));
                            relative_path(from, &inner)
                        }
                        // Kept verbatim: it is what is on disk. An import
                        // will refuse it, and say so.
                        None => target,
                    }
                } else {
                    target
                };
                let mut h = gnu_header(tar::EntryType::Symlink, 0o777, md.mtime(), 0);
                tb.append_link(&mut h, rel, &portable)
            } else if ft.is_dir() {
                let mut h = gnu_header(tar::EntryType::Directory, 0o755, md.mtime(), 0);
                tb.append_data(&mut h, rel, io::empty())
            } else if ft.is_file() {
                let f = match File::open(abs) {
                    Ok(f) => f,
                    Err(e) => {
                        errs.push(format!("{rel}: {e}"));
                        return Ok(());
                    }
                };
                // Sized from the open handle, and padded to that size: a
                // file rewritten in place mid-read must still leave a
                // well-formed archive (Quanta replaces by rename, so the
                // handle normally keeps the old inode whole).
                let fmd = f.metadata()?;
                let size = fmd.len();
                let mode = if fmd.mode() & 0o100 != 0 { 0o755 } else { 0o644 };
                let mut h = gnu_header(tar::EntryType::Regular, mode, fmd.mtime(), size);
                let data = (&f).take(size).chain(io::repeat(0)).take(size);
                tb.append_data(&mut h, rel, data)
            } else {
                errs.push(format!("{rel}: not a file, directory or symlink; skipped"));
                Ok(())
            }
        })?;
    }

    if !errors.is_empty() {
        let mut text = format!(
            "{} entries could not be read while this archive was written:\n\n",
            errors.len()
        );
        for e in &errors {
            text.push_str(e);
            text.push('\n');
        }
        let mut h = gnu_header(tar::EntryType::Regular, 0o644, unix_now() as i64, text.len() as u64);
        tb.append_data(&mut h, ERRORS_FILE, text.as_bytes())?;
    }

    let gz = tb.into_inner()?;
    gz.finish()?.flush()
}

/// `qdb-export-20261201-130455.tar.gz`, in UTC.
pub fn export_filename(unix: u64) -> String {
    format!("qdb-export-{}.tar.gz", stamp(unix))
}

/// `YYYYMMDD-HHMMSS`, UTC: sorts as time does and reads as a date in a
/// downloads folder.
fn stamp(unix: u64) -> String {
    let days = (unix / 86_400) as i64;
    let secs = unix % 86_400;
    // Howard Hinnant's civil_from_days.
    let z = days + 719_468;
    let era = z.div_euclid(146_097);
    let doe = z.rem_euclid(146_097);
    let yoe = (doe - doe / 1460 + doe / 36_524 - doe / 146_096) / 365;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let d = doy - (153 * mp + 2) / 5 + 1;
    let m = if mp < 10 { mp + 3 } else { mp - 9 };
    let y = yoe + era * 400 + i64::from(m <= 2);
    format!(
        "{y:04}{m:02}{d:02}-{:02}{:02}{:02}",
        secs / 3600,
        secs / 60 % 60,
        secs % 60
    )
}

pub fn unix_now() -> u64 {
    SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_secs()).unwrap_or(0)
}

// ---------------------------------------------------------------------------
// Import
// ---------------------------------------------------------------------------

#[derive(Clone, Copy, PartialEq, Debug)]
pub enum Mode {
    /// Write what the archive has; leave everything else alone.
    Merge,
    /// Make each selected part exactly the archive's copy: what it does not
    /// have is removed (to the trash, like everything else displaced).
    Replace,
}

impl Mode {
    pub fn parse(s: &str) -> Result<Mode, String> {
        match s {
            "" | "merge" => Ok(Mode::Merge),
            "replace" => Ok(Mode::Replace),
            other => Err(format!("unknown mode {other:?}; use merge or replace")),
        }
    }

    fn label(self) -> &'static str {
        match self {
            Mode::Merge => "merge",
            Mode::Replace => "replace",
        }
    }
}

pub struct ImportSpec {
    pub parts: Vec<String>,
    pub mode: Mode,
    /// Check the archive and report what the import would do; write nothing.
    pub preview: bool,
    /// For a replace: the `digest` its preview reported. The replace runs
    /// only while what it would remove is still exactly what was shown.
    pub expect: Option<String>,
}

/// Why a replace without a reviewed preview is refused.
const UNREVIEWED: &str = "a replace removes whatever the archive lacks, so it runs only after a preview: \
     send it once with preview=1 to see what it would remove, then again with expect=<the preview's digest>";

impl ImportSpec {
    /// Make this a preview, or the replace a preview was confirmed for. A
    /// replace that is neither is refused here, before its upload is read.
    pub fn staged(mut self, preview: bool, expect: Option<String>) -> Result<ImportSpec, (u16, String)> {
        if self.mode == Mode::Replace && !preview && expect.is_none() {
            return Err((400, UNREVIEWED.into()));
        }
        self.preview = preview;
        self.expect = expect;
        Ok(self)
    }
}

/// Validate an import request against the policy and the disk. Nothing is
/// read from the body yet.
pub fn plan_import(p: &Policy, raw_parts: &[String], mode: &str) -> Result<ImportSpec, (u16, String)> {
    if !p.import {
        let why = p.import_off.as_deref().unwrap_or_default();
        return Err((403, format!("Import is off. {why}").trim_end().to_string()));
    }
    let Some(root) = &p.root else {
        return Err((503, "no data root configured".into()));
    };
    let mode = Mode::parse(mode).map_err(|e| (400, e))?;
    let parts = normalize_parts(raw_parts).map_err(|e| (400, e))?;
    for part in &parts {
        check_part_on_disk(root, part).map_err(|e| (400, e))?;
    }
    Ok(ImportSpec { parts, mode, preview: false, expect: None })
}

static IMPORT_BUSY: AtomicBool = AtomicBool::new(false);

/// One import at a time per process. Two interleaved imports into the same
/// tree would each trash the other's files as "displaced".
pub struct ImportLock(());

impl ImportLock {
    pub fn try_take() -> Option<ImportLock> {
        IMPORT_BUSY
            .compare_exchange(false, true, Ordering::AcqRel, Ordering::Acquire)
            .ok()
            .map(|_| ImportLock(()))
    }
}

impl Drop for ImportLock {
    fn drop(&mut self) {
        IMPORT_BUSY.store(false, Ordering::Release);
    }
}

/// The upload, on disk, removed when dropped.
pub struct Spool {
    path: PathBuf,
    len: u64,
}

impl Spool {
    pub fn len(&self) -> u64 {
        self.len
    }
}

impl Drop for Spool {
    fn drop(&mut self) {
        let _ = fs::remove_file(&self.path);
    }
}

/// Copy exactly `len` bytes of `body` to a private temp file.
pub fn spool(body: &mut dyn Read, len: u64, dir: &Path) -> io::Result<Spool> {
    let nanos = SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_nanos()).unwrap_or(0);
    let path = dir.join(format!("qdb-import-{}-{nanos}.upload", std::process::id()));
    let mut f = OpenOptions::new()
        .write(true)
        .create_new(true)
        .mode(0o600)
        .custom_flags(libc::O_NOFOLLOW)
        .open(&path)?;
    // Built before the copy so a short read still removes the file.
    let s = Spool { path, len };
    let n = io::copy(&mut body.take(len), &mut f)?;
    if n != len {
        return Err(io::Error::new(
            io::ErrorKind::UnexpectedEof,
            format!("the upload ended after {n} of {len} bytes"),
        ));
    }
    Ok(s)
}

/// Counts what the decoder pulls from the spool, for scan progress.
struct Counted<R> {
    inner: R,
    n: Rc<Cell<u64>>,
}

impl<R: Read> Read for Counted<R> {
    fn read(&mut self, buf: &mut [u8]) -> io::Result<usize> {
        let k = self.inner.read(buf)?;
        self.n.set(self.n.get() + k as u64);
        Ok(k)
    }
}

/// Fails the read once the decompressed stream passes `left` bytes.
struct Limited<R> {
    inner: R,
    left: u64,
    max: u64,
}

impl<R: Read> Read for Limited<R> {
    fn read(&mut self, buf: &mut [u8]) -> io::Result<usize> {
        let k = self.inner.read(buf)?;
        if k as u64 > self.left {
            return Err(io::Error::new(
                io::ErrorKind::InvalidData,
                format!("the archive expands past the {} MiB import limit", self.max >> 20),
            ));
        }
        self.left -= k as u64;
        Ok(k)
    }
}

fn open_archive(path: &Path, max: u64, counter: Rc<Cell<u64>>) -> io::Result<tar::Archive<Box<dyn Read>>> {
    let mut f = File::open(path)?;
    let mut magic = [0u8; 2];
    let mut got = 0;
    while got < 2 {
        match f.read(&mut magic[got..])? {
            0 => break,
            k => got += k,
        }
    }
    f.seek(SeekFrom::Start(0))?;
    let counted = Counted { inner: BufReader::with_capacity(256 << 10, f), n: counter };
    let decoded: Box<dyn Read> = if got == 2 && magic == [0x1f, 0x8b] {
        // Multi-member: `pigz` and `cat a.gz b.gz` both produce more than one.
        Box::new(flate2::read::MultiGzDecoder::new(counted))
    } else {
        Box::new(counted)
    };
    Ok(tar::Archive::new(Box::new(Limited { inner: decoded, left: max, max }) as Box<dyn Read>))
}

/// What one archive entry means for this import.
enum Decision {
    /// Not under a selected part (or the archive's own `./`).
    Ignore,
    /// The export manifest.
    Manifest,
    /// Under a selected part, and deliberately not written.
    Skip(String),
    Dir,
    File { size: u64, exec: bool },
    /// The target to write: absolute, under the root, in `link_root` spelling.
    Link(PathBuf),
}

/// Classify an entry. `Err` is reserved for an archive that is hostile rather
/// than merely untidy — a path that is absolute or climbs out — which
/// refuses the whole import, not just the entry.
fn classify<R: Read>(
    e: &tar::Entry<'_, R>,
    parts: &[String],
    root: &Path,
    link_root: &Path,
) -> Result<(String, Option<usize>, Decision), String> {
    let raw = e.path_bytes();
    let utf8 = std::str::from_utf8(&raw).is_ok();
    let lossy = String::from_utf8_lossy(&raw);
    if lossy.starts_with('/') {
        return Err(format!("the archive holds an absolute path ({lossy}); refusing it"));
    }
    let mut comps: Vec<&str> = Vec::new();
    for c in lossy.split('/') {
        match c {
            "" | "." => {}
            ".." => {
                return Err(format!(
                    "the archive holds a path that climbs out of its root ({lossy}); refusing it"
                ))
            }
            c => comps.push(c),
        }
    }
    if comps.is_empty() {
        return Ok((String::new(), None, Decision::Ignore));
    }
    let rel = comps.join("/");
    if comps.len() == 1 && comps[0] == MANIFEST {
        return Ok((rel, None, Decision::Manifest));
    }
    let Some(pi) = parts.iter().position(|p| covers(p, &rel)) else {
        return Ok((rel, None, Decision::Ignore));
    };
    let skip = |why: &str| Ok((rel.clone(), Some(pi), Decision::Skip(why.to_string())));
    if !utf8 {
        return skip("the name is not valid UTF-8");
    }
    if comps.iter().any(|c| excluded(c)) {
        return skip("dot-prefixed names and _modules are never part of the database");
    }
    if comps.len() > MAX_DEPTH {
        return skip("nested too deep");
    }

    let t = e.header().entry_type();
    let d = if t.is_dir() {
        Decision::Dir
    } else if t.is_file() || t.is_contiguous() {
        let exec = e.header().mode().map(|m| m & 0o100 != 0).unwrap_or(false);
        Decision::File { size: e.size(), exec }
    } else if t.is_symlink() {
        // A part is imported as its contents. Made a link, it would carry
        // every write below it, and a replace's pruning, into whatever the
        // link points at.
        if rel == parts[pi] {
            return skip("a part is imported as a directory, never replaced by a link");
        }
        let Some(target) = e.link_name_bytes() else {
            return skip("a symlink with no target");
        };
        match link_target(root, link_root, &rel, Path::new(OsStr::from_bytes(&target))) {
            Ok(t) => Decision::Link(t),
            Err(why) => Decision::Skip(why),
        }
    } else if t.is_hard_link() {
        Decision::Skip("hard links are not imported".into())
    } else if t.is_gnu_sparse() {
        Decision::Skip("sparse files are not imported".into())
    } else {
        Decision::Skip("only files, directories and symlinks are imported".into())
    };
    Ok((rel, Some(pi), d))
}

/// Where a symlink at `rel` may point, as the absolute target to write.
fn link_target(root: &Path, link_root: &Path, rel: &str, target: &Path) -> Result<PathBuf, String> {
    let abs = if target.is_absolute() {
        let t = lexical(target).ok_or("the link target does not resolve")?;
        if let Ok(inner) = t.strip_prefix(root) {
            root.join(inner)
        } else if let Ok(inner) = t.strip_prefix(link_root) {
            root.join(inner)
        } else {
            return Err("the link points outside the data root".into());
        }
    } else {
        let parent = Path::new(rel).parent().unwrap_or(Path::new(""));
        lexical(&root.join(parent).join(target)).ok_or("the link target does not resolve")?
    };
    let inner = abs
        .strip_prefix(root)
        .map_err(|_| "the link points outside the data root".to_string())?;
    if inner.as_os_str().is_empty() {
        return Err("the link points at the data root itself".into());
    }
    for c in inner.components() {
        match c {
            Component::Normal(s) if !excluded(&s.to_string_lossy()) => {}
            Component::Normal(_) => {
                return Err("the link points at something that is not part of the database".into())
            }
            _ => return Err("the link target does not resolve".into()),
        }
    }
    Ok(link_root.join(inner))
}

/// Insert `rel` and its ancestors down to `part`, so a replace keeps the
/// directories an archive only implies.
fn want(wanted: &mut HashSet<String>, part: &str, rel: &str) {
    let mut r = rel;
    loop {
        if !wanted.insert(r.to_string()) && r != rel {
            break;
        }
        if r.len() <= part.len() {
            break;
        }
        match r.rfind('/') {
            Some(i) if i >= part.len() => r = &r[..i],
            _ => break,
        }
    }
}

#[derive(Default)]
struct Counts {
    written: u64,
    unchanged: u64,
    dirs: u64,
    links: u64,
    removed: u64,
    preserved: u64,
    bytes: u64,
    applied: u64,
}

/// The run's corner of the trash bin, made on first use.
struct Trash {
    base: PathBuf,
    dir: Option<PathBuf>,
}

impl Trash {
    fn dir(&mut self) -> io::Result<PathBuf> {
        if let Some(d) = &self.dir {
            return Ok(d.clone());
        }
        // `<unix ts>`, as Quanta's own deletes and the extension's name theirs
        // in the same bin, so the two sort together in one time order.
        let stamp = unix_now();
        let mut d = self.base.join(format!("{stamp}-import"));
        let mut n = 1;
        while fs::symlink_metadata(&d).is_ok() {
            n += 1;
            d = self.base.join(format!("{stamp}-import-{n}"));
        }
        {
            let _as = own::of(&d);
            fs::create_dir_all(&d)?;
        }
        self.dir = Some(d.clone());
        Ok(d)
    }

    /// A free path for `rel` inside the run's trash, its parents made.
    fn slot(&mut self, rel: &str) -> io::Result<PathBuf> {
        let mut d = self.dir()?.join(rel);
        if fs::symlink_metadata(&d).is_ok() {
            let base = d.clone();
            let mut n = 1;
            while fs::symlink_metadata(&d).is_ok() {
                n += 1;
                d = PathBuf::from(format!("{}~{n}", base.display()));
            }
        }
        if let Some(parent) = d.parent() {
            let _as = own::of(parent);
            fs::create_dir_all(parent)?;
        }
        Ok(d)
    }

    /// Move `live` into the trash. A rename when the trash shares the
    /// filesystem; a copy and a delete when it does not — the usual case in
    /// the container, where the site's `db/` and `static/` are separate mounts.
    fn retire(&mut self, live: &Path, rel: &str) -> io::Result<()> {
        let d = self.slot(rel)?;
        match fs::rename(live, &d) {
            Ok(()) => Ok(()),
            Err(e) if e.raw_os_error() == Some(libc::EXDEV) => {
                {
                    let _as = own::of(d.parent().unwrap_or(&d));
                    copy_tree(live, &d)?;
                }
                if fs::symlink_metadata(live)?.is_dir() {
                    fs::remove_dir_all(live)
                } else {
                    fs::remove_file(live)
                }
            }
            Err(e) => Err(e),
        }
    }

    /// Keep a copy of a file or link that is about to be replaced in place.
    /// A hard link when it can be (same filesystem, and the kernel's
    /// protected_hardlinks lets us), a copy otherwise.
    fn preserve(&mut self, live: &Path, rel: &str) -> io::Result<()> {
        let d = self.slot(rel)?;
        let _as = own::of(d.parent().unwrap_or(&d));
        if fs::symlink_metadata(live)?.file_type().is_symlink() {
            return std::os::unix::fs::symlink(fs::read_link(live)?, &d);
        }
        if fs::hard_link(live, &d).is_ok() {
            return Ok(());
        }
        fs::copy(live, &d).map(|_| ())
    }
}

/// Recursive copy that never follows a link.
fn copy_tree(src: &Path, dst: &Path) -> io::Result<()> {
    let md = fs::symlink_metadata(src)?;
    let ft = md.file_type();
    if ft.is_symlink() {
        std::os::unix::fs::symlink(fs::read_link(src)?, dst)
    } else if ft.is_dir() {
        fs::create_dir(dst)?;
        for e in fs::read_dir(src)? {
            let e = e?;
            copy_tree(&e.path(), &dst.join(e.file_name()))?;
        }
        Ok(())
    } else if ft.is_file() {
        fs::copy(src, dst).map(|_| ())
    } else {
        // A fifo or socket holds nothing worth keeping.
        Ok(())
    }
}

/// Pass two: the writes.
struct Apply<'a> {
    root: &'a Path,
    trash: Trash,
    /// Directories already proven real this run. An archive is depth-first,
    /// so most entries share their parent with the previous one.
    ok_dirs: HashSet<PathBuf>,
    seq: u64,
    n: Counts,
}

impl Apply<'_> {
    fn retire(&mut self, live: &Path, rel: &str) -> io::Result<()> {
        if fs::symlink_metadata(live).map(|m| m.is_dir()).unwrap_or(false) {
            // Anything cached at or below it is about to stop existing.
            self.ok_dirs.retain(|d| !d.starts_with(live));
        }
        self.trash.retire(live, rel)
    }

    fn mkdir(&mut self, path: &Path) -> io::Result<()> {
        let _as = own::of(path);
        fs::DirBuilder::new().mode(0o755).create(path)?;
        self.n.dirs += 1;
        Ok(())
    }

    /// The part's own directory: reached through links (deployment layout),
    /// made if missing.
    fn part_dir(&mut self, part: &str) -> io::Result<PathBuf> {
        let cur = self.root.join(part);
        if self.ok_dirs.contains(&cur) {
            return Ok(cur);
        }
        // Only the first component is followed if it is a link; below it the
        // part, and every directory on the way to it, must be real.
        check_part_on_disk(self.root, part).map_err(io::Error::other)?;
        let md = if part.contains('/') { fs::symlink_metadata(&cur) } else { fs::metadata(&cur) };
        match md {
            Ok(m) if m.is_dir() => {}
            Ok(_) => {
                self.retire(&cur, part)?;
                self.mkdir(&cur)?;
            }
            Err(e) if e.kind() == io::ErrorKind::NotFound => {
                let _as = own::of(&cur);
                fs::DirBuilder::new().recursive(true).mode(0o755).create(&cur)?;
                self.n.dirs += 1;
            }
            Err(e) => return Err(e),
        }
        self.ok_dirs.insert(cur.clone());
        Ok(cur)
    }

    /// `part/sub…` as real directories. Below the part nothing is followed: a
    /// link where the archive has a directory is the archive's call to make,
    /// and writing through it would write into whatever it points at.
    fn dirs(&mut self, part: &str, sub: &[&str]) -> io::Result<PathBuf> {
        let mut cur = self.part_dir(part)?;
        let mut rel = part.to_string();
        for c in sub {
            cur.push(c);
            rel.push('/');
            rel.push_str(c);
            if self.ok_dirs.contains(&cur) {
                continue;
            }
            match fs::symlink_metadata(&cur) {
                Ok(m) if m.is_dir() => {}
                Ok(_) => {
                    self.retire(&cur, &rel)?;
                    self.mkdir(&cur)?;
                }
                Err(e) if e.kind() == io::ErrorKind::NotFound => self.mkdir(&cur)?,
                Err(e) => return Err(e),
            }
            self.ok_dirs.insert(cur.clone());
        }
        Ok(cur)
    }

    /// The directory an entry's last component goes in.
    fn parent_of(&mut self, part: &str, comps: &[&str]) -> io::Result<PathBuf> {
        let k = part.split('/').count();
        if comps.len() > k {
            return self.dirs(part, &comps[k..comps.len() - 1]);
        }
        // The entry IS the part (a part that is a file): its parent is
        // reached as the part's own directories are.
        check_part_on_disk(self.root, part).map_err(io::Error::other)?;
        let abs = self.root.join(part);
        let parent = abs.parent().unwrap_or(self.root).to_path_buf();
        if !parent.is_dir() {
            let _as = own::of(&parent);
            fs::DirBuilder::new().recursive(true).mode(0o755).create(&parent)?;
        }
        Ok(parent)
    }

    fn tmp(&mut self, dir: &Path) -> PathBuf {
        self.seq += 1;
        dir.join(format!(".qdb-tmp-{}-{}", std::process::id(), self.seq))
    }

    fn file(&mut self, dir: &Path, name: &str, rel: &str, data: &mut dyn Read, size: u64, exec: bool) -> io::Result<()> {
        let live = dir.join(name);
        let md = match fs::symlink_metadata(&live) {
            Ok(m) => Some(m),
            Err(e) if e.kind() == io::ErrorKind::NotFound => None,
            Err(e) => return Err(e),
        };

        let mut buf: Option<Vec<u8>> = None;
        if size <= COMPARE_MAX {
            let mut v = Vec::with_capacity(size as usize);
            (&mut *data).take(size).read_to_end(&mut v)?;
            if v.len() as u64 != size {
                return Err(io::Error::new(io::ErrorKind::UnexpectedEof, format!("{rel}: entry is short")));
            }
            if let Some(m) = &md {
                if m.is_file() && m.len() == size && fs::read(&live)? == v {
                    self.n.unchanged += 1;
                    return Ok(());
                }
            }
            buf = Some(v);
        }

        match &md {
            Some(m) if m.is_dir() => self.retire(&live, rel)?,
            Some(m) if m.is_file() || m.file_type().is_symlink() => {
                self.trash.preserve(&live, rel)?;
                self.n.preserved += 1;
            }
            Some(_) => self.retire(&live, rel)?,
            None => {}
        }

        let tmp = self.tmp(dir);
        let res = (|| -> io::Result<()> {
            let mut f = {
                let _as = own::of(dir);
                OpenOptions::new()
                    .write(true)
                    .create_new(true)
                    .mode(if exec { 0o755 } else { 0o644 })
                    .custom_flags(libc::O_NOFOLLOW)
                    .open(&tmp)?
            };
            let n = match &buf {
                Some(v) => {
                    f.write_all(v)?;
                    v.len() as u64
                }
                None => io::copy(&mut (&mut *data).take(size), &mut f)?,
            };
            if n != size {
                return Err(io::Error::new(io::ErrorKind::UnexpectedEof, format!("{rel}: entry is short")));
            }
            fs::rename(&tmp, &live)
        })();
        if res.is_err() {
            let _ = fs::remove_file(&tmp);
        }
        res?;
        self.n.written += 1;
        self.n.bytes += size;
        Ok(())
    }

    fn link(&mut self, dir: &Path, name: &str, rel: &str, target: &Path) -> io::Result<()> {
        let live = dir.join(name);
        match fs::symlink_metadata(&live) {
            Ok(m) if m.file_type().is_symlink() => {
                if fs::read_link(&live)? == target {
                    self.n.unchanged += 1;
                    return Ok(());
                }
                self.trash.preserve(&live, rel)?;
                self.n.preserved += 1;
            }
            Ok(m) if m.is_dir() => self.retire(&live, rel)?,
            Ok(_) => {
                self.trash.preserve(&live, rel)?;
                self.n.preserved += 1;
            }
            Err(e) if e.kind() == io::ErrorKind::NotFound => {}
            Err(e) => return Err(e),
        }
        let tmp = self.tmp(dir);
        {
            let _as = own::of(dir);
            std::os::unix::fs::symlink(target, &tmp)?;
        }
        if let Err(e) = fs::rename(&tmp, &live) {
            let _ = fs::remove_file(&tmp);
            return Err(e);
        }
        self.n.links += 1;
        Ok(())
    }

    /// Replace mode: retire one entry of the reviewed removal plan. Only what
    /// the plan lists goes, so a node the site creates while the import runs
    /// is not swept up with what the preview showed. One that has gone since
    /// is simply not there to retire.
    fn retire_planned(&mut self, rel: &str) -> io::Result<()> {
        // The plan walked real directories down to this entry. A link swapped
        // in on the way since would carry the move into whatever it points at.
        let parent = rel.rsplit_once('/').map_or("", |(p, _)| p);
        check_part_on_disk(self.root, parent).map_err(io::Error::other)?;
        let live = self.root.join(rel);
        match fs::symlink_metadata(&live) {
            Ok(_) => {
                self.retire(&live, rel)?;
                self.n.removed += 1;
                Ok(())
            }
            Err(e) if e.kind() == io::ErrorKind::NotFound => Ok(()),
            Err(e) => Err(e),
        }
    }
}

// ---------------------------------------------------------------------------
// Replace: what it removes
// ---------------------------------------------------------------------------

/// Removal entries a preview lists in full; past this it gives the count.
const REMOVALS_SHOWN: usize = 500;

/// One thing a replace would remove: the highest path under a part that the
/// archive does not have. A directory goes whole, with everything below it.
struct Removal {
    rel: String,
    kind: &'static str,
    /// Files and links at or below it, dot-names included: they go with it.
    files: u64,
    bytes: u64,
}

/// Everything a replace of `parts` would remove, given what the archive has.
/// Read-only, and computed before the first write, so a preview and the
/// replace it confirms are measured the same way.
fn plan_removals(root: &Path, parts: &[String], wanted: &HashSet<String>) -> Result<Vec<Removal>, String> {
    let mut out = Vec::new();
    for part in parts {
        check_part_on_disk(root, part)?;
        let dir = root.join(part);
        let md = if part.contains('/') { fs::symlink_metadata(&dir) } else { fs::metadata(&dir) };
        if md.is_ok_and(|m| m.is_dir()) {
            removals_in(&dir, part, wanted, &mut out).map_err(|e| format!("{part}: {e}"))?;
        }
    }
    Ok(out)
}

fn removals_in(dir: &Path, rel: &str, wanted: &HashSet<String>, out: &mut Vec<Removal>) -> io::Result<()> {
    let mut names: Vec<String> = Vec::new();
    for e in fs::read_dir(dir)? {
        // A name that is not UTF-8 can never have been in an archive, and
        // a replace has no business guessing about it: left alone. So are
        // the names the daemon never indexes.
        if let Ok(n) = e?.file_name().into_string() {
            if !excluded(&n) {
                names.push(n);
            }
        }
    }
    names.sort();
    for name in names {
        let abs = dir.join(&name);
        let r = format!("{rel}/{name}");
        let md = match fs::symlink_metadata(&abs) {
            Ok(m) => m,
            Err(e) if e.kind() == io::ErrorKind::NotFound => continue,
            Err(e) => return Err(e),
        };
        if !wanted.contains(&r) {
            let ft = md.file_type();
            let kind = if ft.is_symlink() { "link" } else if ft.is_dir() { "dir" } else { "file" };
            let (files, bytes) = if ft.is_dir() { weigh_tree(&abs) } else { (1, md.len()) };
            out.push(Removal { rel: r, kind, files, bytes });
        } else if md.is_dir() {
            removals_in(&abs, &r, wanted, out)?;
        }
    }
    Ok(())
}

/// Files and bytes below `dir`, without following links. Best effort: what
/// cannot be read is not counted, the same way on every pass.
fn weigh_tree(dir: &Path) -> (u64, u64) {
    let (mut files, mut bytes) = (0, 0);
    let mut stack = vec![dir.to_path_buf()];
    while let Some(d) = stack.pop() {
        let Ok(rd) = fs::read_dir(&d) else { continue };
        for e in rd.flatten() {
            let Ok(md) = e.path().symlink_metadata() else { continue };
            if md.is_dir() {
                stack.push(e.path());
            } else {
                files += 1;
                bytes += md.len();
            }
        }
    }
    (files, bytes)
}

/// Names one removal set: the parts and every entry with its weight, so an
/// entry added, gone, or grown since a preview gives a different digest.
/// FNV-1a, because it only has to notice a change and must come out the same
/// in the run that previewed and the run that confirms.
fn removal_digest(parts: &[String], removals: &[Removal]) -> String {
    let mut h: u64 = 0xcbf2_9ce4_8422_2325;
    let mut eat = |bytes: &[u8]| {
        for &b in bytes {
            h ^= u64::from(b);
            h = h.wrapping_mul(0x0000_0100_0000_01b3);
        }
    };
    for p in parts {
        eat(p.as_bytes());
        eat(&[0]);
    }
    eat(&[1]);
    for r in removals {
        eat(r.rel.as_bytes());
        eat(&[0]);
        eat(r.kind.as_bytes());
        eat(&r.files.to_le_bytes());
        eat(&r.bytes.to_le_bytes());
    }
    format!("{h:016x}")
}

/// What pass one learned.
struct Scan {
    total: u64,
    bytes: u64,
    present: HashSet<usize>,
    wanted: HashSet<String>,
    skipped: Vec<Value>,
    skipped_total: u64,
    manifest: Option<Value>,
}

/// Run an import: validate the spooled archive end to end, then apply it.
///
/// `emit` receives progress objects (`{"phase": "scan"|"apply"|"prune", …}`)
/// at most every 250 ms. The return value is the result object, or an error
/// object carrying whatever was already done — once pass two has started,
/// what it wrote stays written, and the caller has to be told so.
pub fn run_import(p: &Policy, spec: &ImportSpec, spool: &Spool, emit: &mut dyn FnMut(Value)) -> Result<Value, Value> {
    let started = Instant::now();
    let fail = |msg: String| json!({ "error": "import failed", "detail": msg });
    let Some(root) = p.root.as_deref() else {
        return Err(fail("no data root configured".into()));
    };
    let link_root = p.link_spelling().unwrap_or(root);
    let Some(trash_base) = p.trash.clone() else {
        return Err(fail("no trash bin configured".into()));
    };

    // ---- pass one: read everything, write nothing -------------------------
    let scan = scan(p, spec, spool, root, link_root, emit).map_err(fail)?;
    let missing: Vec<&str> = spec
        .parts
        .iter()
        .enumerate()
        .filter(|(i, _)| !scan.present.contains(i))
        .map(|(_, s)| s.as_str())
        .collect();
    if !missing.is_empty() {
        // Refused rather than treated as empty: a replace of a part the
        // archive does not have would empty it.
        return Err(fail(format!(
            "not in this archive: {}. Nothing was changed.",
            missing.join(", ")
        )));
    }
    // An export records the parts it was taken at. Replacing a broader part
    // with it would remove everything the export never set out to carry: an
    // archive of `db/_users` that replaced `db` would empty the rest of `db`.
    // A merge removes nothing, so it may apply the archive at any level.
    if spec.mode == Mode::Replace {
        let taken: Option<Vec<&str>> = scan
            .manifest
            .as_ref()
            .and_then(|m| m.get("parts"))
            .and_then(Value::as_array)
            .map(|a| a.iter().filter_map(Value::as_str).collect());
        if let Some(taken) = taken {
            let broader: Vec<&str> = spec
                .parts
                .iter()
                .map(String::as_str)
                .filter(|part| !taken.iter().any(|t| covers(t, part)))
                .collect();
            if !broader.is_empty() {
                return Err(fail(format!(
                    "this archive was exported as {}, so replacing {} with it would remove what it never held. \
                     Replace those parts instead, or merge. Nothing was changed.",
                    taken.join(", "),
                    broader.join(", ")
                )));
            }
        }
    }

    // The parts were checked when the import was planned, but the tree can
    // have changed while the upload arrived. Checked again with nothing yet
    // written; `Apply` checks each part once more as it starts on it.
    for part in &spec.parts {
        check_part_on_disk(root, part).map_err(|e| fail(format!("{e}. Nothing was changed.")))?;
    }

    // What a replace removes is worked out here, before the first write, and
    // it is exactly what the prune at the end retires. A preview stops here
    // and reports it; a replace goes on only if it is still what was shown.
    let removals = if spec.mode == Mode::Replace {
        plan_removals(root, &spec.parts, &scan.wanted).map_err(|e| fail(format!("{e}. Nothing was changed.")))?
    } else {
        Vec::new()
    };
    let digest = removal_digest(&spec.parts, &removals);
    if spec.preview {
        return Ok(json!({
            "preview": true,
            "mode": spec.mode.label(),
            "parts": spec.parts,
            "entries": scan.total,
            "bytes": scan.bytes,
            "removals": removals.iter().take(REMOVALS_SHOWN).map(|r| json!({
                "path": r.rel,
                "kind": r.kind,
                "files": r.files,
                "bytes": r.bytes,
            })).collect::<Vec<_>>(),
            "removals_total": removals.len(),
            "removed_files": removals.iter().map(|r| r.files).sum::<u64>(),
            "removed_bytes": removals.iter().map(|r| r.bytes).sum::<u64>(),
            "digest": digest,
            "skipped": scan.skipped,
            "skipped_total": scan.skipped_total,
            "manifest": scan.manifest.as_ref().map(|m| json!({
                "created": m.get("created"),
                "parts": m.get("parts"),
            })),
            "ms": started.elapsed().as_millis() as u64,
        }));
    }
    if spec.mode == Mode::Replace {
        match spec.expect.as_deref() {
            None => return Err(fail(format!("{UNREVIEWED}. Nothing was changed."))),
            Some(seen) if seen != digest => {
                return Err(fail(format!(
                    "what this replace would remove has changed since it was previewed (it would now remove {} {}). \
                     Nothing was changed. Preview it again.",
                    removals.len(),
                    if removals.len() == 1 { "entry" } else { "entries" }
                )))
            }
            Some(_) => {}
        }
    }

    // ---- pass two: apply --------------------------------------------------
    let mut ap = Apply {
        root,
        trash: Trash { base: trash_base, dir: None },
        ok_dirs: HashSet::new(),
        seq: 0,
        n: Counts::default(),
    };
    let mut last = Instant::now();
    let res = (|| -> Result<(), String> {
        let counter = Rc::new(Cell::new(0u64));
        let mut ar = open_archive(&spool.path, p.max_bytes, counter).map_err(|e| e.to_string())?;
        let entries = ar.entries().map_err(|e| e.to_string())?;
        for e in entries {
            let mut e = e.map_err(|e| format!("the archive is damaged: {e}"))?;
            let (rel, pi, d) = classify(&e, &spec.parts, root, link_root)?;
            let Some(pi) = pi else { continue };
            let part = spec.parts[pi].as_str();
            let comps: Vec<&str> = rel.split('/').collect();
            let name = comps[comps.len() - 1];
            let step = match d {
                Decision::Dir => {
                    let k = part.split('/').count();
                    ap.dirs(part, &comps[k..]).map(|_| ())
                }
                Decision::File { size, exec } => ap
                    .parent_of(part, &comps)
                    .and_then(|dir| ap.file(&dir, name, &rel, &mut e, size, exec)),
                Decision::Link(target) => {
                    ap.parent_of(part, &comps).and_then(|dir| ap.link(&dir, name, &rel, &target))
                }
                Decision::Ignore | Decision::Manifest | Decision::Skip(_) => continue,
            };
            step.map_err(|err| format!("{rel}: {err}"))?;
            ap.n.applied += 1;
            if last.elapsed() >= PROGRESS_EVERY {
                last = Instant::now();
                emit(json!({ "phase": "apply", "done": ap.n.applied, "total": scan.total }));
            }
        }
        Ok(())
    })();

    let res = res.and_then(|()| {
        if spec.mode == Mode::Replace {
            emit(json!({ "phase": "prune", "done": 0, "total": removals.len() }));
            for r in &removals {
                ap.retire_planned(&r.rel).map_err(|e| format!("{}: {e}", r.rel))?;
            }
        }
        Ok(())
    });

    // Once, at the end, rather than an fsync per file: an import of a whole
    // tree would otherwise spend its time waiting on the disk.
    if let Ok(f) = File::open(root) {
        unsafe { libc::syncfs(f.as_raw_fd()) };
    }

    let mut out = json!({
        "mode": spec.mode.label(),
        "parts": spec.parts,
        "entries": scan.total,
        "applied": ap.n.applied,
        "written": ap.n.written,
        "unchanged": ap.n.unchanged,
        "dirs": ap.n.dirs,
        "links": ap.n.links,
        "removed": ap.n.removed,
        "preserved": ap.n.preserved,
        "bytes": ap.n.bytes,
        "skipped": scan.skipped,
        "skipped_total": scan.skipped_total,
        "trash": ap.trash.dir.as_ref().map(|d| d.display().to_string()),
        "manifest": scan.manifest.as_ref().map(|m| json!({
            "created": m.get("created"),
            "parts": m.get("parts"),
        })),
        "ms": started.elapsed().as_millis() as u64,
    });
    match res {
        Ok(()) => Ok(out),
        Err(msg) => {
            if let Value::Object(m) = &mut out {
                m.insert("error".into(), json!("import stopped"));
                m.insert(
                    "detail".into(),
                    json!(format!(
                        "{msg}. What was applied before this point stays; anything it displaced is in the trash bin."
                    )),
                );
            }
            Err(out)
        }
    }
}

fn scan(
    p: &Policy,
    spec: &ImportSpec,
    spool: &Spool,
    root: &Path,
    link_root: &Path,
    emit: &mut dyn FnMut(Value),
) -> Result<Scan, String> {
    let counter = Rc::new(Cell::new(0u64));
    let mut ar = open_archive(&spool.path, p.max_bytes, counter.clone()).map_err(|e| e.to_string())?;
    let mut s = Scan {
        total: 0,
        bytes: 0,
        present: HashSet::new(),
        wanted: HashSet::new(),
        skipped: Vec::new(),
        skipped_total: 0,
        manifest: None,
    };
    let mut seen = 0u64;
    let mut last = Instant::now();
    {
        let entries = ar.entries().map_err(|e| format!("not a tar archive: {e}"))?;
        for e in entries {
            let mut e = e.map_err(|e| damaged(&e))?;
            seen += 1;
            if seen > MAX_ENTRIES {
                return Err(format!("the archive holds more than {MAX_ENTRIES} entries"));
            }
            let (rel, pi, d) = classify(&e, &spec.parts, root, link_root)?;
            match (pi, d) {
                (_, Decision::Manifest) => {
                    if e.size() <= MANIFEST_MAX {
                        let mut buf = Vec::new();
                        (&mut e).take(MANIFEST_MAX).read_to_end(&mut buf).map_err(|e| damaged(&e))?;
                        s.manifest = serde_json::from_slice::<Value>(&buf)
                            .ok()
                            .filter(|m| m.get("format").and_then(Value::as_str) == Some(FORMAT));
                    }
                }
                (Some(pi), Decision::Skip(why)) => {
                    s.present.insert(pi);
                    s.skipped_total += 1;
                    if s.skipped.len() < SKIPPED_SHOWN {
                        s.skipped.push(json!({ "path": rel, "reason": why }));
                    }
                    // Kept by a replace: the archive has something there,
                    // just nothing this import will write.
                    if spec.mode == Mode::Replace {
                        want(&mut s.wanted, &spec.parts[pi], &rel);
                    }
                }
                (Some(pi), d @ (Decision::Dir | Decision::File { .. } | Decision::Link(_))) => {
                    s.present.insert(pi);
                    s.total += 1;
                    if let Decision::File { size, .. } = d {
                        s.bytes += size;
                    }
                    if spec.mode == Mode::Replace {
                        want(&mut s.wanted, &spec.parts[pi], &rel);
                    }
                }
                _ => {}
            }
            if last.elapsed() >= PROGRESS_EVERY {
                last = Instant::now();
                emit(json!({ "phase": "scan", "done": counter.get(), "total": spool.len }));
            }
        }
    }
    // The tar end marker can come before the end of the gzip stream, and the
    // CRC is checked only at the end of it: read to the end, or a corrupt
    // trailer would go unnoticed.
    io::copy(&mut ar.into_inner(), &mut io::sink()).map_err(|e| damaged(&e))?;
    emit(json!({ "phase": "scan", "done": spool.len, "total": spool.len }));
    Ok(s)
}

fn damaged(e: &io::Error) -> String {
    // The limit is the one read error that is not damage.
    if e.kind() == io::ErrorKind::InvalidData && e.to_string().contains("import limit") {
        return e.to_string();
    }
    format!("the archive is damaged or not a tar/tar.gz file: {e}")
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

#[cfg(test)]
mod tests {
    use super::*;
    use std::os::unix::fs::symlink;

    /// A throwaway directory, removed on drop.
    struct Tmp(PathBuf);

    impl Tmp {
        fn new(tag: &str) -> Tmp {
            let nanos = SystemTime::now().duration_since(UNIX_EPOCH).unwrap().as_nanos();
            let d = std::env::temp_dir().join(format!("qdb_xfer_{tag}_{}_{nanos}", std::process::id()));
            fs::create_dir_all(&d).unwrap();
            Tmp(d.canonicalize().unwrap())
        }
    }

    impl Drop for Tmp {
        fn drop(&mut self) {
            let _ = fs::remove_dir_all(&self.0);
        }
    }

    fn put(path: &Path, body: &str) {
        fs::create_dir_all(path.parent().unwrap()).unwrap();
        fs::write(path, body).unwrap();
    }

    fn policy(root: &Path, trash: &Path) -> Policy {
        Policy {
            root: Some(root.to_path_buf()),
            link_root: Some(root.to_path_buf()),
            export: true,
            export_off: None,
            import: true,
            import_off: None,
            max_bytes: 64 << 20,
            trash: Some(trash.to_path_buf()),
            spool_dir: trash.parent().unwrap().to_path_buf(),
        }
    }

    /// A small Quanta-shaped site: users, pages with a container link, a
    /// payload dir, and the things that must never travel.
    fn site(root: &Path) {
        put(&root.join("db/_users/alice/data.json"), r#"{"name":"alice"}"#);
        put(&root.join("db/_users/bob/data.json"), r#"{"name":"bob"}"#);
        put(&root.join("db/pages/home/data.json"), r#"{"title":"Home"}"#);
        put(&root.join("db/pages/home/data_it.json"), r#"{"title":"Casa"}"#);
        put(&root.join("db/items/item-a/data.json"), r#"{"title":"A"}"#);
        fs::create_dir_all(root.join("db/cats")).unwrap();
        // Quanta's container link: absolute, into the root.
        symlink(root.join("db/items/item-a"), root.join("db/cats/item-a")).unwrap();
        put(&root.join("db/pages/assets/logo.png"), "PNG");
        put(&root.join("db/pages/home/.secret"), "nope");
        put(&root.join("_modules/evil/evil.php"), "<?php");
        put(&root.join(".env"), "SECRET=1");
        put(&root.join("_tpl/page.html"), "<html>");
    }

    fn export(p: &Policy, parts: &[&str]) -> Vec<u8> {
        let parts: Vec<String> = parts.iter().map(|s| s.to_string()).collect();
        let plan = plan_export(p, &parts).unwrap_or_else(|e| panic!("{e:?}"));
        let mut out = Vec::new();
        write_export(&plan, &mut out).unwrap();
        out
    }

    fn run(p: &Policy, bytes: &[u8], parts: &[&str], mode: &str, preview: bool, expect: Option<&str>) -> Result<Value, Value> {
        let parts: Vec<String> = parts.iter().map(|s| s.to_string()).collect();
        let spec = plan_import(p, &parts, mode)
            .and_then(|s| s.staged(preview, expect.map(str::to_string)))
            .unwrap_or_else(|e| panic!("{e:?}"));
        let sp = spool(&mut &bytes[..], bytes.len() as u64, &p.spool_dir).unwrap();
        run_import(p, &spec, &sp, &mut |_| {})
    }

    fn preview(p: &Policy, bytes: &[u8], parts: &[&str], mode: &str) -> Result<Value, Value> {
        run(p, bytes, parts, mode, true, None)
    }

    /// An import as the page runs it: a replace is previewed, then confirmed
    /// with the preview's digest.
    fn import(p: &Policy, bytes: &[u8], parts: &[&str], mode: &str) -> Result<Value, Value> {
        if mode != "replace" {
            return run(p, bytes, parts, mode, false, None);
        }
        let seen = preview(p, bytes, parts, mode)?;
        run(p, bytes, parts, mode, false, seen["digest"].as_str())
    }

    fn trash_is_empty(trash: &Path) -> bool {
        trash.read_dir().map(|mut d| d.next().is_none()).unwrap_or(true)
    }

    fn names(bytes: &[u8]) -> Vec<String> {
        let mut ar = tar::Archive::new(flate2::read::GzDecoder::new(bytes));
        ar.entries()
            .unwrap()
            .map(|e| e.unwrap().path().unwrap().to_string_lossy().into_owned())
            .collect()
    }

    #[test]
    fn parts_are_plain_relative_paths_of_the_database() {
        assert_eq!(parse_part("/db/_users/").unwrap(), "db/_users");
        for bad in ["", "/", "..", "db/../etc", "db/./x", ".env", "db/.git", "_modules", "db/_modules", "a//b"] {
            assert!(parse_part(bad).is_err(), "{bad:?} must be refused");
        }
        let v = normalize_parts(&["db/_users".into(), "db".into(), "db2".into(), "db".into()]).unwrap();
        assert_eq!(v, vec!["db".to_string(), "db2".to_string()], "db covers db/_users but not db2");
    }

    #[test]
    fn the_listing_offers_two_levels_and_hides_what_is_not_the_database() {
        let t = Tmp::new("list");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        let v = parts_json(&p, None);
        assert_eq!(v["available"], true);
        let groups: Vec<&str> = v["groups"].as_array().unwrap().iter().map(|g| g["name"].as_str().unwrap()).collect();
        assert_eq!(groups, vec!["_tpl", "db"], "no _modules, no dot entries, no top-level files");
        let db = v["groups"].as_array().unwrap().iter().find(|g| g["name"] == "db").unwrap();
        let members: Vec<&str> = db["members"].as_array().unwrap().iter().map(|m| m["name"].as_str().unwrap()).collect();
        assert_eq!(members, vec!["_users", "cats", "items", "pages"]);
        assert_eq!(db["nodes"], Value::Null, "no segment, no weights -- not zeros");
        assert_eq!(v["import"]["enabled"], true);
    }

    #[test]
    fn an_export_is_a_plain_tar_gz_led_by_its_manifest() {
        let t = Tmp::new("export");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        let bytes = export(&p, &["db/_users", "db/pages", "db/cats", "_tpl"]);
        let n = names(&bytes);
        assert_eq!(n[0], MANIFEST, "the manifest comes first so a page can stop reading there");
        assert!(n.contains(&"db/_users/alice/data.json".to_string()));
        assert!(n.contains(&"db/pages/assets/logo.png".to_string()), "payload files travel");
        assert!(!n.iter().any(|x| x.contains(".secret")), "dot-prefixed names never travel");
        assert!(!n.iter().any(|x| x.contains("items")), "an unselected part stays out");

        let mut ar = tar::Archive::new(flate2::read::GzDecoder::new(&bytes[..]));
        let mut manifest = None;
        for e in ar.entries().unwrap() {
            let mut e = e.unwrap();
            let path = e.path().unwrap().to_string_lossy().into_owned();
            if path == MANIFEST {
                let mut s = String::new();
                e.read_to_string(&mut s).unwrap();
                manifest = Some(serde_json::from_str::<Value>(&s).unwrap());
            }
            if path == "db/cats/item-a" {
                assert!(e.header().entry_type().is_symlink());
                assert_eq!(
                    e.link_name().unwrap().unwrap().to_string_lossy(),
                    "../items/item-a",
                    "an in-root link is made relative, so the archive carries no deployment path"
                );
            }
        }
        let m = manifest.unwrap();
        assert_eq!(m["format"], FORMAT);
        let group = |name: &str| m["groups"].as_array().unwrap().iter().find(|g| g["name"] == name).unwrap().clone();
        let db = group("db");
        let users = db["members"].as_array().unwrap().iter().find(|x| x["name"] == "_users").unwrap();
        assert_eq!(users["files"], 2);
        let tpl = group("_tpl");
        assert_eq!(tpl["files"], 1, "a file directly in a group counts toward it");
        assert_eq!(tpl["members"], json!([]), "but is not a member: members are directories, as in the listing");
    }

    #[test]
    fn a_round_trip_lands_in_another_root_with_its_links_rebased() {
        let src = Tmp::new("rt_src");
        let dst = Tmp::new("rt_dst");
        let sroot = src.0.join("site");
        let droot = dst.0.join("site");
        site(&sroot);
        fs::create_dir_all(&droot).unwrap();
        let bytes = export(&policy(&sroot, &src.0.join("trash")), &["db"]);

        let p = policy(&droot, &dst.0.join("trash"));
        let r = import(&p, &bytes, &["db"], "merge").unwrap();
        assert_eq!(fs::read_to_string(droot.join("db/pages/home/data_it.json")).unwrap(), r#"{"title":"Casa"}"#);
        assert_eq!(fs::read_to_string(droot.join("db/pages/assets/logo.png")).unwrap(), "PNG");
        assert_eq!(
            fs::read_link(droot.join("db/cats/item-a")).unwrap(),
            droot.join("db/items/item-a"),
            "the link is absolute again, under the importing root"
        );
        assert!(!droot.join("_modules").exists());
        assert!(!droot.join("db/pages/home/.secret").exists());
        assert_eq!(r["removed"], 0);
        assert_eq!(r["trash"], Value::Null, "a fresh import displaces nothing");

        // The same archive again changes nothing at all.
        let again = import(&p, &bytes, &["db"], "merge").unwrap();
        assert_eq!(again["written"], 0);
        assert_eq!(again["links"], 0);
        assert!(again["unchanged"].as_u64().unwrap() >= 6);
        assert_eq!(again["trash"], Value::Null);
    }

    #[test]
    fn a_merge_overwrites_into_the_trash_and_keeps_the_rest() {
        let t = Tmp::new("merge");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        let bytes = export(&p, &["db/_users"]);

        put(&root.join("db/_users/alice/data.json"), r#"{"name":"alice","admin":true}"#);
        put(&root.join("db/_users/carol/data.json"), r#"{"name":"carol"}"#);

        let r = import(&p, &bytes, &["db/_users"], "merge").unwrap();
        assert_eq!(fs::read_to_string(root.join("db/_users/alice/data.json")).unwrap(), r#"{"name":"alice"}"#);
        assert!(root.join("db/_users/carol/data.json").exists(), "a merge removes nothing");
        assert_eq!(r["written"], 1);
        assert_eq!(r["preserved"], 1);
        let trash = PathBuf::from(r["trash"].as_str().unwrap());
        assert!(trash.starts_with(t.0.join("trash")));
        assert_eq!(
            fs::read_to_string(trash.join("db/_users/alice/data.json")).unwrap(),
            r#"{"name":"alice","admin":true}"#,
            "what was overwritten is kept"
        );
    }

    #[test]
    fn a_replace_removes_what_the_archive_lacks_into_the_trash() {
        let t = Tmp::new("replace");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        let bytes = export(&p, &["db/_users"]);

        put(&root.join("db/_users/carol/data.json"), r#"{"name":"carol"}"#);
        put(&root.join("db/_users/.keep"), "");

        let r = import(&p, &bytes, &["db/_users"], "replace").unwrap();
        assert!(!root.join("db/_users/carol").exists());
        assert!(root.join("db/_users/alice/data.json").exists());
        assert!(root.join("db/_users/.keep").exists(), "a replace leaves what is not the database alone");
        assert!(root.join("db/pages/home/data.json").exists(), "and every other part");
        assert_eq!(r["removed"], 1);
        let trash = PathBuf::from(r["trash"].as_str().unwrap());
        assert!(trash.join("db/_users/carol/data.json").exists());
    }

    #[test]
    fn a_replace_preview_lists_what_it_would_remove_and_writes_nothing() {
        let t = Tmp::new("preview");
        let root = t.0.join("site");
        site(&root);
        let trash = t.0.join("trash");
        let p = policy(&root, &trash);
        let bytes = export(&p, &["db/_users"]);
        put(&root.join("db/_users/carol/data.json"), r#"{"name":"carol"}"#);
        put(&root.join("db/_users/carol/avatar.png"), "PNG!");
        put(&root.join("db/_users/alice/draft.json"), "{}");
        put(&root.join("db/_users/alice/data.json"), r#"{"name":"alice","changed":1}"#);

        let v = preview(&p, &bytes, &["db/_users"], "replace").unwrap();
        assert_eq!(v["preview"], true);
        let listed: Vec<(&str, &str, u64)> = v["removals"]
            .as_array()
            .unwrap()
            .iter()
            .map(|r| (r["path"].as_str().unwrap(), r["kind"].as_str().unwrap(), r["files"].as_u64().unwrap()))
            .collect();
        assert_eq!(
            listed,
            vec![("db/_users/alice/draft.json", "file", 1), ("db/_users/carol", "dir", 2)],
            "the highest path the archive lacks, a directory whole"
        );
        assert_eq!(v["removals_total"], 2);
        assert_eq!(v["removed_files"], 3);
        assert_eq!(v["removed_bytes"], (r#"{"name":"carol"}"#.len() + "PNG!".len() + "{}".len()) as u64);
        assert!(root.join("db/_users/carol/data.json").exists(), "a preview removes nothing");
        assert_eq!(
            fs::read_to_string(root.join("db/_users/alice/data.json")).unwrap(),
            r#"{"name":"alice","changed":1}"#,
            "and overwrites nothing"
        );
        assert!(trash_is_empty(&trash));

        // Confirmed with its digest, the replace removes exactly that.
        let r = run(&p, &bytes, &["db/_users"], "replace", false, v["digest"].as_str()).unwrap();
        assert_eq!(r["removed"], 2);
        assert!(!root.join("db/_users/carol").exists());
        assert!(!root.join("db/_users/alice/draft.json").exists());
        assert!(root.join("db/_users/bob/data.json").exists());
    }

    #[test]
    fn a_replace_runs_only_as_previewed() {
        let t = Tmp::new("unreviewed");
        let root = t.0.join("site");
        site(&root);
        let trash = t.0.join("trash");
        let p = policy(&root, &trash);
        let bytes = export(&p, &["db/_users"]);
        put(&root.join("db/_users/carol/data.json"), "{}");

        // Refused when the request is staged, before its upload is read...
        let spec = plan_import(&p, &["db/_users".into()], "replace").unwrap();
        assert_eq!(spec.staged(false, None).err().map(|e| e.0), Some(400));
        // ...and by the run itself, whatever assembled the spec.
        let spec = plan_import(&p, &["db/_users".into()], "replace").unwrap();
        let sp = spool(&mut &bytes[..], bytes.len() as u64, &p.spool_dir).unwrap();
        let e = run_import(&p, &spec, &sp, &mut |_| {}).unwrap_err();
        assert!(e["detail"].as_str().unwrap().contains("only after a preview"), "{e}");

        // Previewed, then the tree changes: an entry appears that the preview
        // never showed...
        let seen = preview(&p, &bytes, &["db/_users"], "replace").unwrap();
        put(&root.join("db/_users/dave/data.json"), "{}");
        let e = run(&p, &bytes, &["db/_users"], "replace", false, seen["digest"].as_str()).unwrap_err();
        assert!(e["detail"].as_str().unwrap().contains("changed since it was previewed"), "{e}");
        // ...or one it showed grows.
        fs::remove_dir_all(root.join("db/_users/dave")).unwrap();
        put(&root.join("db/_users/carol/data.json"), r#"{"grown":true}"#);
        assert!(run(&p, &bytes, &["db/_users"], "replace", false, seen["digest"].as_str()).is_err());
        assert!(root.join("db/_users/carol/data.json").exists(), "nothing was removed");
        assert!(trash_is_empty(&trash), "nothing was displaced");

        // A merge removes nothing and needs no preview.
        import(&p, &bytes, &["db/_users"], "merge").unwrap();
        assert!(root.join("db/_users/carol/data.json").exists());
    }

    #[test]
    fn a_plain_tar_replacing_a_whole_part_shows_every_member_it_lacks() {
        // Assembled by hand: no manifest to say what it was taken at, a loose
        // file at the top of db (so only db itself can carry it), and only
        // some of db's members.
        let t = Tmp::new("handmade");
        let root = t.0.join("site");
        site(&root);
        let trash = t.0.join("trash");
        let p = policy(&root, &trash);
        let mut tb = tar::Builder::new(Vec::new());
        for (path, body) in [("db/test.txt", &b"test"[..]), ("db/pages/home/data.json", &br#"{"title":"Home"}"#[..])] {
            let mut h = gnu_header(tar::EntryType::Regular, 0o644, 0, body.len() as u64);
            tb.append_data(&mut h, path, body).unwrap();
        }
        let bytes = tb.into_inner().unwrap();

        let v = preview(&p, &bytes, &["db"], "replace").unwrap();
        let listed: Vec<&str> = v["removals"].as_array().unwrap().iter().map(|r| r["path"].as_str().unwrap()).collect();
        assert_eq!(
            listed,
            vec!["db/_users", "db/cats", "db/items", "db/pages/assets", "db/pages/home/data_it.json"]
        );
        assert!(root.join("db/_users/alice/data.json").exists(), "shown, not yet removed");
        assert!(!root.join("db/test.txt").exists(), "nor anything written");
        assert!(trash_is_empty(&trash));
    }

    #[test]
    fn a_link_below_a_part_is_replaced_not_written_through() {
        let t = Tmp::new("nofollow");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        // An archive that has db/cats/item-a as a real directory.
        let mut tb = tar::Builder::new(Vec::new());
        let body = br#"{"title":"not A"}"#;
        let mut h = gnu_header(tar::EntryType::Regular, 0o644, 0, body.len() as u64);
        tb.append_data(&mut h, "db/cats/item-a/data.json", &body[..]).unwrap();
        let bytes = tb.into_inner().unwrap();

        import(&p, &bytes, &["db/cats"], "merge").unwrap();
        assert_eq!(
            fs::read_to_string(root.join("db/items/item-a/data.json")).unwrap(),
            r#"{"title":"A"}"#,
            "the link's target is untouched"
        );
        assert!(fs::symlink_metadata(root.join("db/cats/item-a")).unwrap().is_dir());
    }

    fn raw_tar(entries: &[(&str, tar::EntryType, &str, &[u8])]) -> Vec<u8> {
        // Headers built by hand, because the builder refuses the hostile
        // paths these tests need.
        let mut out = Vec::new();
        for (path, kind, link, body) in entries {
            let mut h = tar::Header::new_old();
            {
                let raw = h.as_old_mut();
                raw.name[..path.len()].copy_from_slice(path.as_bytes());
                raw.linkname[..link.len()].copy_from_slice(link.as_bytes());
            }
            h.set_entry_type(*kind);
            h.set_mode(0o644);
            h.set_size(body.len() as u64);
            h.set_cksum();
            out.extend_from_slice(h.as_bytes());
            out.extend_from_slice(body);
            out.resize(out.len().div_ceil(512) * 512, 0);
        }
        out.resize(out.len() + 1024, 0);
        out
    }

    #[test]
    fn a_hostile_path_refuses_the_whole_archive() {
        let t = Tmp::new("hostile");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        for bad in ["db/_users/../../../etc/x", "/db/_users/x"] {
            let bytes = raw_tar(&[
                ("db/_users/zed/data.json", tar::EntryType::Regular, "", b"{}"),
                (bad, tar::EntryType::Regular, "", b"pwned"),
            ]);
            let e = import(&p, &bytes, &["db/_users"], "merge").unwrap_err();
            assert!(e["detail"].as_str().unwrap().contains("refusing"), "{e}");
            assert!(!root.join("db/_users/zed").exists(), "validation comes before any write");
        }
    }

    #[test]
    fn links_out_of_the_root_and_planted_names_are_skipped() {
        let t = Tmp::new("skips");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        let bytes = raw_tar(&[
            ("db/_users/zed/data.json", tar::EntryType::Regular, "", b"{}"),
            ("db/_users/zed/passwd", tar::EntryType::Symlink, "/etc/passwd", b""),
            ("db/_users/zed/up", tar::EntryType::Symlink, "../../../../..", b""),
            ("db/_users/zed/env", tar::EntryType::Symlink, "../../../.env", b""),
            ("db/_users/zed/.user.ini", tar::EntryType::Regular, "", b"auto_prepend_file=x"),
            ("db/_users/zed/hard", tar::EntryType::Link, "db/_users/zed/data.json", b""),
            ("db/_users/zed/peer", tar::EntryType::Symlink, "../alice", b""),
        ]);
        let r = import(&p, &bytes, &["db/_users"], "merge").unwrap();
        assert!(root.join("db/_users/zed/data.json").exists());
        for gone in ["passwd", "up", "env", ".user.ini", "hard"] {
            assert!(fs::symlink_metadata(root.join("db/_users/zed").join(gone)).is_err(), "{gone}");
        }
        assert_eq!(r["skipped_total"], 5);
        assert_eq!(
            fs::read_link(root.join("db/_users/zed/peer")).unwrap(),
            root.join("db/_users/alice"),
            "an in-root relative link is written absolute"
        );
    }

    #[test]
    fn an_archive_cannot_turn_a_part_into_a_link() {
        // The archive makes the part itself a link to another part, then
        // writes beneath it: followed, the writes would land in db/pages and a
        // replace would prune db/pages.
        let bytes = raw_tar(&[
            ("db/_users", tar::EntryType::Symlink, "pages", b""),
            ("db/_users/zed/data.json", tar::EntryType::Regular, "", b"{}"),
        ]);
        for mode in ["merge", "replace"] {
            let t = Tmp::new(&format!("partlink-{mode}"));
            let root = t.0.join("site");
            site(&root);
            let p = policy(&root, &t.0.join("trash"));
            let r = import(&p, &bytes, &["db/_users"], mode).unwrap();
            let md = fs::symlink_metadata(root.join("db/_users")).unwrap();
            assert!(md.is_dir() && !md.file_type().is_symlink(), "{mode}: the part stays a directory");
            assert!(root.join("db/_users/zed/data.json").exists(), "{mode}: what is under it lands in it");
            assert!(!root.join("db/pages/zed").exists(), "{mode}: nothing is written through a link");
            assert!(root.join("db/pages/home/data.json").exists(), "{mode}: nor pruned through one");
            assert_eq!(r["skipped_total"], 1, "{mode}: {r}");
        }
    }

    #[test]
    fn a_part_that_is_a_link_by_the_time_the_import_runs_is_refused() {
        let t = Tmp::new("swap");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        let bytes = export(&p, &["db/_users"]);
        let spec = plan_import(&p, &["db/_users".into()], "replace").unwrap();
        // Between the plan and the writes, the part is swapped for a link.
        fs::rename(root.join("db/_users"), t.0.join("users-aside")).unwrap();
        symlink(root.join("db/pages"), root.join("db/_users")).unwrap();
        let sp = spool(&mut &bytes[..], bytes.len() as u64, &p.spool_dir).unwrap();
        let e = run_import(&p, &spec, &sp, &mut |_| {}).unwrap_err();
        assert!(e["detail"].as_str().unwrap().contains("is a link"), "{e}");
        assert!(root.join("db/pages/home/data.json").exists(), "nothing is pruned through the link");
        assert!(!root.join("db/pages/alice").exists(), "nothing is written through it");
        assert!(t.0.join("trash").read_dir().map(|mut d| d.next().is_none()).unwrap_or(true), "nothing was displaced");

        // A link anywhere below the first level is held to the same rule, not
        // only at the part's own name.
        for part in ["db/_users/alice", "db/_users/alice/data.json"] {
            let parts = vec![part.to_string()];
            assert_eq!(plan_import(&p, &parts, "merge").err().map(|e| e.0), Some(400), "{part}");
            assert_eq!(plan_export(&p, &parts).err().map(|e| e.0), Some(400), "{part}");
        }
    }

    #[test]
    fn export_needs_the_policy_to_allow_it() {
        let t = Tmp::new("exportoff");
        let root = t.0.join("site");
        site(&root);
        let mut p = policy(&root, &t.0.join("trash"));
        p.export = false;
        p.export_off = Some("off for the test".into());
        let (status, why) = plan_export(&p, &["db".into()]).err().unwrap();
        assert_eq!(status, 403);
        assert_eq!(why, "Export is off. off for the test");
        assert_eq!(parts_json(&p, None)["export"]["enabled"], false);
    }

    #[test]
    fn a_damaged_archive_changes_nothing() {
        let t = Tmp::new("damaged");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        let mut bytes = export(&p, &["db/_users"]);
        put(&root.join("db/_users/alice/data.json"), "changed");
        let cut = bytes.len() - 12;
        bytes.truncate(cut);
        let e = import(&p, &bytes, &["db/_users"], "merge").unwrap_err();
        assert!(e["detail"].as_str().unwrap().contains("damaged"), "{e}");
        assert_eq!(fs::read_to_string(root.join("db/_users/alice/data.json")).unwrap(), "changed");
    }

    #[test]
    fn a_selected_part_missing_from_the_archive_is_refused() {
        let t = Tmp::new("missing");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        let bytes = export(&p, &["db/_users"]);
        let e = import(&p, &bytes, &["db/pages"], "replace").unwrap_err();
        assert!(e["detail"].as_str().unwrap().contains("not in this archive"), "{e}");
        assert!(root.join("db/pages/home/data.json").exists(), "a replace of an absent part empties nothing");
    }

    #[test]
    fn a_replace_reaches_no_wider_than_the_export_was_taken() {
        let t = Tmp::new("wider");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        let bytes = export(&p, &["db/_users"]);
        // `db` is in the archive (as the parent of `db/_users`), so it passes
        // the presence check; it is the manifest that says it was never whole.
        let e = import(&p, &bytes, &["db"], "replace").unwrap_err();
        assert!(e["detail"].as_str().unwrap().contains("exported as db/_users"), "{e}");
        assert!(root.join("db/pages/home/data.json").exists(), "the rest of db is untouched");
        // At the level it was taken, or below it, a replace goes through,
        // and a merge may go wider since it removes nothing.
        import(&p, &bytes, &["db/_users"], "replace").unwrap();
        import(&p, &bytes, &["db/_users/alice"], "replace").unwrap();
        import(&p, &bytes, &["db"], "merge").unwrap();
        assert!(root.join("db/pages/home/data.json").exists());
    }

    #[test]
    fn the_size_limit_counts_what_the_archive_expands_to() {
        let t = Tmp::new("limit");
        let root = t.0.join("site");
        site(&root);
        let mut p = policy(&root, &t.0.join("trash"));
        put(&root.join("db/_users/big/data.json"), &"x".repeat(3 << 20));
        let bytes = export(&p, &["db/_users"]);
        assert!(bytes.len() < 1 << 20, "it compresses well below the limit");
        p.max_bytes = 1 << 20;
        let e = import(&p, &bytes, &["db/_users"], "merge").unwrap_err();
        assert!(e["detail"].as_str().unwrap().contains("import limit"), "{e}");
    }

    #[test]
    fn import_needs_the_policy_to_allow_it() {
        let t = Tmp::new("policy");
        let root = t.0.join("site");
        site(&root);
        let mut p = policy(&root, &t.0.join("trash"));
        p.import = false;
        p.import_off = Some("off for the test".into());
        let (status, why) = plan_import(&p, &["db".into()], "merge").err().unwrap();
        assert_eq!(status, 403);
        assert_eq!(why, "Import is off. off for the test", "the reason, said after what it is the reason for");
    }

    #[test]
    fn a_link_member_is_not_a_part() {
        let t = Tmp::new("linkpart");
        let root = t.0.join("site");
        site(&root);
        let p = policy(&root, &t.0.join("trash"));
        let err = plan_export(&p, &["db/cats/item-a".into()]).err().unwrap();
        assert_eq!(err.0, 400);
        // A first-level link is deployment layout and is followed.
        symlink(root.join("db"), root.join("data")).unwrap();
        assert!(plan_export(&p, &["data/_users".into()]).is_ok());
    }

    #[test]
    fn export_names_are_dated_in_utc() {
        assert_eq!(export_filename(0), "qdb-export-19700101-000000.tar.gz");
        assert_eq!(export_filename(1_796_130_295), "qdb-export-20261201-130455.tar.gz");
    }

    #[test]
    fn relative_links_climb_only_as_far_as_they_need() {
        assert_eq!(relative_path(Path::new("db/cats"), Path::new("db/items/a")), PathBuf::from("../items/a"));
        assert_eq!(relative_path(Path::new("db"), Path::new("db/x")), PathBuf::from("x"));
        assert_eq!(lexical(Path::new("/a/b/../c/./d")), Some(PathBuf::from("/a/c/d")));
        assert_eq!(lexical(Path::new("/..")), None);
    }
}
