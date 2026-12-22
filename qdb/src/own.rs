//! What a root process creates belongs to the owner of the directory it is
//! created in.
//!
//! The extension normally runs inside php-fpm, as the site's user. A PHP CLI
//! started as root (`kubectl exec <pod> -- php …`, no `su`) loads the same
//! extension, and what it created used to come out root-owned 0755/0644: the
//! lock dir and the lock files in it, the metrics arena, a new node's dir and
//! document, the trashbin dirs. The site's user can then neither create entries
//! in those dirs nor open those files for writing, and every write that needs
//! one fails with EACCES until someone chowns them back by hand.
//!
//! So while a root process creates an entry, its *filesystem* identity is that
//! of the directory's owner (Linux `setfsuid`/`setfsgid`: per thread, and the
//! real and effective ids stay root). The kernel then creates the entry owned by
//! that user, and checks the access as that user. That is deliberately not a
//! chown afterwards: the directories involved are writable by the site's user,
//! so a root chown by path could be pointed, by swapping in a symlink between
//! the create and the chown, at any file on the system. A create made as the
//! site's user reaches nothing that user could not reach on its own.
//!
//! Only creation is wrapped, and the opening of files that are written to and
//! have a fixed name in a directory the site's user can write to ([`open`]).
//! Renaming and removing existing entries keep the process's own rights.
//! Everything here is a no-op unless the process runs as root.
#![allow(dead_code)]

use std::fs::{File, OpenOptions};
use std::io;
use std::os::unix::fs::{DirBuilderExt, MetadataExt, OpenOptionsExt, PermissionsExt};
use std::path::Path;

/// The filesystem identity of a directory's owner, held until dropped.
pub struct AsOwner {
    /// The fsuid/fsgid to restore; `None` when nothing was switched.
    prev: Option<(libc::uid_t, libc::gid_t)>,
}

/// Create entries as the owner of `dir` until the returned guard drops.
///
/// `dir` does not have to exist: the owner is that of its nearest existing
/// ancestor, the directory the first missing component will be created in, so
/// a `create_dir_all` under the guard hands the whole new chain to that owner.
///
/// A directory of root's is not taken at its word when the way to it leads
/// through somebody else's symbolic link: then it is whoever made the link that
/// asks for an entry there, and the entry is created with that user's rights.
pub fn of(dir: &Path) -> AsOwner {
    if unsafe { libc::geteuid() } != 0 {
        return AsOwner { prev: None };
    }
    let owner = dir
        .ancestors()
        .find_map(|p| std::fs::metadata(p).ok().filter(|m| m.is_dir()))
        .and_then(|m| if m.uid() == 0 { link_owner(dir).or(Some(m)) } else { Some(m) });
    match owner {
        Some(m) if (m.uid(), m.gid()) != (0, 0) => {
            let gid = unsafe { libc::setfsgid(m.gid()) } as libc::gid_t;
            let uid = unsafe { libc::setfsuid(m.uid()) } as libc::uid_t;
            AsOwner {
                prev: Some((uid, gid)),
            }
        }
        _ => AsOwner { prev: None },
    }
}

/// Who made the symbolic link that `dir` leads through, if not root.
fn link_owner(dir: &Path) -> Option<std::fs::Metadata> {
    dir.ancestors()
        .filter_map(|p| std::fs::symlink_metadata(p).ok())
        .find(|m| m.file_type().is_symlink() && m.uid() != 0)
}

/// Open a file of ours at `path`, never what somebody put in its place: not
/// through a symbolic link, and nothing but a regular file with one name.
///
/// The site's user can replace any entry of its directories, so a root process
/// that followed what it finds there would write to a file of that user's
/// choice. The open is made as the directory's owner on top of that; only a
/// file that owner may not open is opened as root, for a file root itself made
/// there.
pub fn open(path: &Path, options: &OpenOptions) -> io::Result<File> {
    let mut options = options.clone();
    // O_NONBLOCK: without it, opening a FIFO waits for its other end.
    options.custom_flags(libc::O_NOFOLLOW | libc::O_NONBLOCK);
    let as_owner = {
        let _owner = of(path.parent().unwrap_or(path));
        options.open(path)
    };
    let file = match as_owner {
        Err(e) if e.kind() == io::ErrorKind::PermissionDenied && unsafe { libc::geteuid() } == 0 => {
            options.create(false).open(path).map_err(|_| e)?
        }
        r => r?,
    };
    let m = file.metadata()?;
    if !m.is_file() || m.nlink() > 1 {
        return Err(io::Error::new(
            io::ErrorKind::InvalidData,
            format!("{} is not a plain file", path.display()),
        ));
    }
    Ok(file)
}

/// Whether what is in this file is to be believed: it is this user's, or root's.
/// Root believes everybody here, it has the site's user's files to work with.
pub fn is_ours(m: &std::fs::Metadata) -> bool {
    let me = unsafe { libc::geteuid() };
    me == 0 || m.uid() == me || m.uid() == 0
}

/// Make the last two components of `dir` directories only this user can enter.
///
/// They are in a place every user of the machine can write to, under a name
/// everybody can work out. So one that is there already is used only when it is
/// a real directory, of this user or of root; another user's would let that user
/// replace whatever is put in it. Once a directory is this user's, the sticky bit
/// of the place it is in keeps the others from moving it away.
///
/// Root makes nothing here: a directory of root's would shut the site's user out.
pub fn private_dir(dir: &Path) -> io::Result<()> {
    let me = unsafe { libc::geteuid() };
    if me == 0 {
        return Ok(());
    }
    for d in [dir.parent().unwrap_or(dir), dir] {
        match std::fs::DirBuilder::new().mode(0o700).create(d) {
            Err(e) if e.kind() != io::ErrorKind::AlreadyExists => return Ok(()),
            _ => {}
        }
        let m = std::fs::symlink_metadata(d)?;
        if !m.is_dir() || !is_ours(&m) {
            return Err(io::Error::new(
                io::ErrorKind::PermissionDenied,
                format!("{} belongs to somebody else", d.display()),
            ));
        }
        if m.uid() == me && m.mode() & 0o077 != 0 {
            std::fs::set_permissions(d, std::fs::Permissions::from_mode(0o700))?;
        }
    }
    Ok(())
}

impl Drop for AsOwner {
    fn drop(&mut self) {
        if let Some((uid, gid)) = self.prev {
            // Back to root's fsuid restores the filesystem capabilities the
            // switch away from it cleared.
            unsafe {
                libc::setfsuid(uid);
                libc::setfsgid(gid);
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_a_plain_file_is_opened() {
        let dir = std::env::temp_dir().join(format!("qdb_own_{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dir);
        std::fs::create_dir_all(&dir).unwrap();
        let victim = dir.join("victim");
        std::fs::write(&victim, "keep").unwrap();
        let mut options = OpenOptions::new();
        options.create(true).write(true);

        assert!(open(&dir.join("new"), &options).is_ok());
        assert!(open(&dir.join("new"), &options).is_ok(), "again, now that it exists");

        std::os::unix::fs::symlink(&victim, dir.join("link")).unwrap();
        assert!(open(&dir.join("link"), &options).is_err());
        std::os::unix::fs::symlink(dir.join("nowhere"), dir.join("dangling")).unwrap();
        assert!(open(&dir.join("dangling"), &options).is_err());
        assert!(!dir.join("nowhere").exists());
        std::fs::hard_link(&victim, dir.join("hard")).unwrap();
        assert!(open(&dir.join("hard"), &options).is_err());

        let fifo = std::ffi::CString::new(dir.join("fifo").to_str().unwrap()).unwrap();
        assert_eq!(unsafe { libc::mkfifo(fifo.as_ptr(), 0o644) }, 0);
        assert!(open(&dir.join("fifo"), &options).is_err());
        assert!(open(&dir.join("fifo"), OpenOptions::new().read(true)).is_err());

        assert_eq!(std::fs::read_to_string(&victim).unwrap(), "keep");
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_private_dir_is_a_real_one_and_closed() {
        if unsafe { libc::geteuid() } == 0 {
            return;
        }
        let top = std::env::temp_dir().join(format!("qdb_priv_{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&top);
        std::fs::create_dir_all(&top).unwrap();
        let mode = |p: &Path| std::fs::metadata(p).unwrap().mode() & 0o777;

        private_dir(&top.join("a/b")).unwrap();
        assert_eq!((mode(&top.join("a")), mode(&top.join("a/b"))), (0o700, 0o700));
        std::fs::set_permissions(top.join("a"), std::fs::Permissions::from_mode(0o777)).unwrap();
        private_dir(&top.join("a/b")).unwrap();
        assert_eq!(mode(&top.join("a")), 0o700);

        std::os::unix::fs::symlink(top.join("a"), top.join("link")).unwrap();
        assert!(private_dir(&top.join("link/b")).is_err());
        std::fs::write(top.join("file"), "").unwrap();
        assert!(private_dir(&top.join("file/b")).is_err());
        let _ = std::fs::remove_dir_all(&top);
    }
}
