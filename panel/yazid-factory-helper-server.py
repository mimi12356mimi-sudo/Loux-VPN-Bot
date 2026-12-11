#!/usr/bin/python3
"""Restricted local socket broker for the YAZID Factory database helper."""
import grp
import json
import os
import signal
import socket
import socketserver
import struct
import subprocess
import sys

SOCKET_DIR = "/run/yazid-factory-helper"
SOCKET_PATH = SOCKET_DIR + "/helper.sock"
HELPER = "/usr/local/sbin/yazid-db-helper"
WEB_UID = 33
MAX_REQUEST = 4096
ALLOWED_ACTIONS = {
    "healthcheck", "create", "delete", "rollback", "backup_dump", "backup_restore", "backup_dump_orphan", "delete_orphan", "backup_reset"
}


def response(handler, ok, stdout="", stderr=""):
    payload = json.dumps(
        {"ok": bool(ok), "stdout": stdout[:4096], "stderr": stderr[:2048]},
        separators=(",", ":"),
    ).encode("utf-8") + bytes([10])
    handler.wfile.write(payload)
    handler.wfile.flush()


def peer_uid(sock):
    raw = sock.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, struct.calcsize("3i"))
    _pid, uid, _gid = struct.unpack("3i", raw)
    return uid


class RequestHandler(socketserver.StreamRequestHandler):
    def handle(self):
        try:
            if peer_uid(self.request) != WEB_UID:
                response(self, False, stderr="Unauthorized local client")
                return

            raw = self.rfile.readline(MAX_REQUEST + 1)
            if not raw or len(raw) > MAX_REQUEST or raw[-1:] != bytes([10]):
                response(self, False, stderr="Invalid or oversized request")
                return

            try:
                request = json.loads(raw.decode("utf-8"))
            except (UnicodeDecodeError, json.JSONDecodeError):
                response(self, False, stderr="Invalid JSON request")
                return

            if not isinstance(request, dict) or request.get("action") not in ALLOWED_ACTIONS:
                response(self, False, stderr="Unsupported helper action")
                return

            action = request["action"]
            timeout = 950 if action == "backup_restore" else 650 if action == "backup_dump" else 60
            try:
                result = subprocess.run(
                    [HELPER],
                    input=json.dumps(request, separators=(",", ":")),
                    text=True,
                    capture_output=True,
                    timeout=timeout,
                    check=False,
                )
            except subprocess.TimeoutExpired:
                response(self, False, stderr="Database helper timed out")
                return
            except OSError:
                response(self, False, stderr="Database helper could not be started")
                return

            stdout = result.stdout.strip()
            stderr = result.stderr.strip()
            response(self, result.returncode == 0, stdout, stderr)
        except (BrokenPipeError, ConnectionResetError):
            return


class ThreadedUnixServer(socketserver.ThreadingMixIn, socketserver.UnixStreamServer):
    daemon_threads = True
    allow_reuse_address = True


def main():
    os.makedirs(SOCKET_DIR, mode=0o750, exist_ok=True)
    if os.path.lexists(SOCKET_PATH):
        if not stat_is_socket(SOCKET_PATH):
            raise RuntimeError("Refusing to replace a non-socket path")
        os.unlink(SOCKET_PATH)

    os.chmod(SOCKET_DIR, 0o750)
    os.chown(SOCKET_DIR, 0, grp.getgrnam("www-data").gr_gid)
    old_umask = os.umask(0o007)
    try:
        server = ThreadedUnixServer(SOCKET_PATH, RequestHandler)
    finally:
        os.umask(old_umask)
    os.chown(SOCKET_PATH, 0, grp.getgrnam("www-data").gr_gid)
    os.chmod(SOCKET_PATH, 0o660)

    def stop(_signum, _frame):
        raise SystemExit(0)

    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)
    try:
        server.serve_forever(poll_interval=0.5)
    finally:
        server.server_close()
        try:
            os.unlink(SOCKET_PATH)
        except FileNotFoundError:
            pass


def stat_is_socket(path):
    import stat
    return stat.S_ISSOCK(os.stat(path, follow_symlinks=False).st_mode)


if __name__ == "__main__":
    main()
