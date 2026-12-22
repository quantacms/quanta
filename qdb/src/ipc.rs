//! Unix-domain-socket protocol between the PHP extension (writer notifications)
//! and the `qdbd` daemon (single SHM writer). Framing: 4-byte LE length prefix
//! + JSON body. Traffic is write-rate only — clarity over micro-optimization.
//!
//! Ack semantics (contract §4.1): the daemon applies a mutation to the model,
//! publishes it to the shared-memory segment, and only THEN acks — so once a
//! write returns to PHP, every process's next SHM read observes it.
//!
//! PHP-free — shared by `qdbd` via `#[path]` include.
#![allow(dead_code)]

use std::cell::RefCell;
use std::io::{self, Read, Write};
use std::os::unix::io::{AsRawFd, RawFd};
use std::os::unix::net::UnixStream;
use std::path::Path;
use std::time::{Duration, Instant};

use serde_json::{json, Value};

/// Upper bound on a frame; anything larger is a protocol violation.
pub const MAX_FRAME: u32 = 1 << 20;

pub fn write_frame(s: &mut impl Write, body: &[u8]) -> io::Result<()> {
    if body.len() as u32 > MAX_FRAME {
        return Err(io::Error::new(io::ErrorKind::InvalidInput, "frame too large"));
    }
    s.write_all(&(body.len() as u32).to_le_bytes())?;
    s.write_all(body)?;
    s.flush()
}

pub fn read_frame(s: &mut impl Read) -> io::Result<Vec<u8>> {
    let mut len = [0u8; 4];
    s.read_exact(&mut len)?;
    let len = u32::from_le_bytes(len);
    if len > MAX_FRAME {
        return Err(io::Error::new(io::ErrorKind::InvalidData, "frame too large"));
    }
    let mut body = vec![0u8; len as usize];
    s.read_exact(&mut body)?;
    Ok(body)
}

// ---------------------------------------------------------------------------
// Server (daemon side): one connection of a client.
// ---------------------------------------------------------------------------

/// How long a frame may take from its first byte to its last.
pub const FRAME_TIMEOUT: Duration = Duration::from_secs(5);

/// A connection that is never waited for. The daemon has one thread, and while
/// it waits it sends no heartbeat, which puts every worker on the slow path.
pub struct Peer {
    stream: UnixStream,
    buf: Vec<u8>,
    /// When the frame that is incomplete in `buf` began.
    since: Option<Instant>,
    pub last_used: Instant,
}

impl Peer {
    pub fn new(stream: UnixStream) -> io::Result<Peer> {
        stream.set_nonblocking(true)?;
        Ok(Peer { stream, buf: Vec::new(), since: None, last_used: Instant::now() })
    }

    /// Take what has arrived and return the frames that are complete. An error
    /// means the client is gone or does not follow the protocol: drop it.
    pub fn receive(&mut self) -> io::Result<Vec<Vec<u8>>> {
        let mut chunk = [0u8; 16 << 10];
        match self.stream.read(&mut chunk) {
            Ok(0) => return Err(io::ErrorKind::UnexpectedEof.into()),
            Ok(n) => self.buf.extend_from_slice(&chunk[..n]),
            Err(e) if matches!(e.kind(), io::ErrorKind::WouldBlock | io::ErrorKind::Interrupted) => {}
            Err(e) => return Err(e),
        }
        self.last_used = Instant::now();
        let mut frames = Vec::new();
        while let Some(head) = self.buf.first_chunk::<4>() {
            let len = u32::from_le_bytes(*head);
            if len > MAX_FRAME {
                return Err(io::Error::new(io::ErrorKind::InvalidData, "frame too large"));
            }
            let end = 4 + len as usize;
            if self.buf.len() < end {
                break;
            }
            frames.push(self.buf[4..end].to_vec());
            self.buf.drain(..end);
            self.since = None;
        }
        if self.buf.is_empty() {
            self.since = None;
        } else {
            self.since.get_or_insert_with(Instant::now);
        }
        Ok(frames)
    }

    /// An answer fits the socket's buffer, unless the client reads none of them.
    pub fn answer(&mut self, body: &[u8]) -> io::Result<()> {
        write_frame(&mut self.stream, body)
    }

    /// Whether the frame it is sending has taken too long.
    pub fn is_late(&self) -> bool {
        self.since.is_some_and(|t| t.elapsed() > FRAME_TIMEOUT)
    }
}

impl AsRawFd for Peer {
    fn as_raw_fd(&self) -> RawFd {
        self.stream.as_raw_fd()
    }
}

/// The user at the other end of the connection.
pub fn peer_uid(s: &UnixStream) -> io::Result<libc::uid_t> {
    let mut cred: libc::ucred = unsafe { std::mem::zeroed() };
    let mut len = std::mem::size_of::<libc::ucred>() as libc::socklen_t;
    let r = unsafe {
        libc::getsockopt(
            s.as_raw_fd(),
            libc::SOL_SOCKET,
            libc::SO_PEERCRED,
            (&mut cred as *mut libc::ucred).cast(),
            &mut len,
        )
    };
    if r != 0 {
        return Err(io::Error::last_os_error());
    }
    Ok(cred.uid)
}

// ---------------------------------------------------------------------------
// Client (extension side): one lazy persistent connection per process.
// ---------------------------------------------------------------------------

thread_local! {
    static CONN: RefCell<Option<UnixStream>> = const { RefCell::new(None) };
}

fn connect(socket: &Path, timeout: Duration) -> io::Result<UnixStream> {
    let s = UnixStream::connect(socket)?;
    s.set_read_timeout(Some(timeout))?;
    s.set_write_timeout(Some(timeout))?;
    Ok(s)
}

fn try_request_on(s: &mut UnixStream, msg: &Value) -> io::Result<Value> {
    write_frame(s, msg.to_string().as_bytes())?;
    let body = read_frame(s)?;
    serde_json::from_slice(&body)
        .map_err(|e| io::Error::new(io::ErrorKind::InvalidData, format!("bad ack: {e}")))
}

/// Send one request and wait for the ack, reusing the cached connection.
/// A dead/stale connection gets exactly one reconnect attempt; any failure
/// drops the cached stream so the next call starts clean.
pub fn request(socket: &Path, timeout: Duration, msg: &Value) -> io::Result<Value> {
    CONN.with(|c| {
        let mut opt = c.borrow_mut();
        if let Some(s) = opt.as_mut() {
            match try_request_on(s, msg) {
                Ok(v) => return Ok(v),
                Err(_) => *opt = None, // stale (daemon restarted?) — reconnect below
            }
        }
        let mut s = connect(socket, timeout)?;
        match try_request_on(&mut s, msg) {
            Ok(v) => {
                *opt = Some(s);
                Ok(v)
            }
            Err(e) => Err(e),
        }
    })
}

/// Drop the cached connection (e.g. after the daemon was declared suspect).
pub fn reset() {
    CONN.with(|c| *c.borrow_mut() = None);
}

// ---------------------------------------------------------------------------
// Message constructors + ack helpers
// ---------------------------------------------------------------------------

pub fn msg_upsert(name: &str, rel_path: &str) -> Value {
    json!({"op": "upsert", "name": name, "rel_path": rel_path})
}

pub fn msg_delete(name: &str) -> Value {
    json!({"op": "delete", "name": name})
}

pub fn msg_link(container: &str, target: &str) -> Value {
    json!({"op": "link", "container": container, "target": target})
}

pub fn msg_unlink(container: &str, target: &str) -> Value {
    json!({"op": "unlink", "container": container, "target": target})
}

pub fn msg_relink(target: &str, from: &str, to: &str) -> Value {
    json!({"op": "relink", "target": target, "from": from, "to": to})
}

/// A node relocated from `from_rel` to `to_rel`, possibly under a new name.
///
/// Both paths are carried explicitly rather than looked up in the daemon's
/// model: a directory rename also fires inotify MOVED_FROM/MOVED_TO, so by the
/// time this message is handled the model may already have been updated and no
/// longer knows where the node came from. The writer does.
///
/// `containers` names every node that symlinks to it — the extension re-pointed
/// those links on disk, and only a rescan of the container's own directory can
/// re-derive the edges.
///
/// `new_name` is carried for legibility in logs; the daemon does not consume it,
/// since re-walking `to_rel` names the node from its directory anyway.
pub fn msg_move(
    name: &str,
    new_name: &str,
    from_rel: &str,
    to_rel: &str,
    containers: &[&str],
) -> Value {
    json!({
        "op": "move",
        "name": name,
        "new_name": new_name,
        "from_rel": from_rel,
        "to_rel": to_rel,
        "containers": containers,
    })
}

pub fn msg_reindex(subtree: Option<&str>) -> Value {
    match subtree {
        Some(s) => json!({"op": "reindex", "subtree": s}),
        None => json!({"op": "reindex"}),
    }
}

pub fn msg_ping() -> Value {
    json!({"op": "ping"})
}

pub fn ack_ok(ack: &Value) -> bool {
    ack.get("ok").and_then(Value::as_bool).unwrap_or(false)
}

pub fn ack_u64(ack: &Value, key: &str) -> Option<u64> {
    ack.get(key).and_then(Value::as_u64)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_frame_is_handed_over_once_it_is_whole() {
        let (mut c, s) = UnixStream::pair().unwrap();
        let mut p = Peer::new(s).unwrap();
        assert_eq!(p.receive().unwrap().len(), 0, "nothing there, and no waiting for it");

        let mut two = Vec::new();
        write_frame(&mut two, b"one").unwrap();
        write_frame(&mut two, b"two").unwrap();
        c.write_all(&two[..9]).unwrap();
        assert_eq!(p.receive().unwrap(), vec![b"one".to_vec()]);
        assert!(p.since.is_some() && !p.is_late());
        c.write_all(&two[9..]).unwrap();
        assert_eq!(p.receive().unwrap(), vec![b"two".to_vec()]);
        assert!(p.since.is_none());

        // Bytes that keep coming do not buy time.
        c.write_all(&8u32.to_le_bytes()).unwrap();
        p.receive().unwrap();
        p.since = Instant::now().checked_sub(FRAME_TIMEOUT * 2);
        c.write_all(b"x").unwrap();
        p.receive().unwrap();
        assert!(p.is_late());

        assert_eq!(peer_uid(&c).unwrap(), unsafe { libc::geteuid() });
        drop(c);
        assert!(p.receive().is_err());
    }

    #[test]
    fn a_frame_too_large_ends_the_connection() {
        let (mut c, s) = UnixStream::pair().unwrap();
        let mut p = Peer::new(s).unwrap();
        c.write_all(&(MAX_FRAME + 1).to_le_bytes()).unwrap();
        assert!(p.receive().is_err());
    }
}
