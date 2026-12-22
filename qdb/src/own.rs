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
use std::os::unix::fs::{MetadataExt, OpenOptionsExt};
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
    if !m.is_file() || m.nlink() != 1 {
        return Err(io::Error::new(
            io::ErrorKind::InvalidData,
            format!("{} is not a plain file", path.display()),
        ));
    }
    Ok(file)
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
}
