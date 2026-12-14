#!/usr/bin/env python3
"""Collect Codex worker WebSocket auth rejections (401) into the audit log.

Each codex-worker app-server is started with
  RUST_LOG=error,codex_app_server_transport=warn
which makes it emit, on a failed capability-token handshake:
  WARN codex_app_server_transport::transport::websocket:
  rejecting websocket client during upgrade peer_addr=IP:PORT
  (invalid|missing) websocket bearer <redacted>
The presented token is always redacted by app-server itself and is never
recorded by this collector (records are built from parsed fields only).

This collector polls `docker logs` for the worker containers, extracts only
those rejection lines, and forwards a structured record to syslog
(facility local4, tag "magi-auth-reject"). rsyslog routes local4 to
/var/log/magi-auth-reject.log (see deploy/rsyslog/magi-auth-reject.conf in
the magi repository); log rotation is configured in
deploy/logrotate/magi-auth-reject.

Poll windows overlap on purpose; dedupe hashes in the state file make
duplicate records impossible and missed runs harmless.
"""

import hashlib
import json
import os
import re
import subprocess
import sys
import time

BASE = os.path.dirname(os.path.abspath(__file__))
STATE_PATH = os.environ.get(
    "AUTHREJECT_STATE", os.path.join(BASE, "auth-reject-state.json"))
DRY_RUN = "--dry-run" in sys.argv
WINDOW_SEC = 180
PRUNE_SEC = 900

MSG_RE = re.compile(
    r"rejecting websocket client during upgrade\s+"
    r"peer_addr=(?P<peer>\S+)\s+(?P<kind>invalid|missing) websocket bearer"
)
TS_RE = re.compile(r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d+Z")
ANSI_RE = re.compile(r"\x1b\[[0-9;]*m")


def docker_logs(container, since_sec):
    out = subprocess.run(
        ["sudo", "-n", "docker", "logs", "--timestamps",
         "--since", "%ds" % since_sec, container],
        capture_output=True, text=True, timeout=30)
    return out.stdout + out.stderr


def list_containers():
    override = os.environ.get("AUTHREJECT_CONTAINERS")
    if override:
        return [c for c in override.split(",") if c]
    out = subprocess.run(
        ["sudo", "-n", "docker", "ps", "--format", "{{.Names}}"],
        capture_output=True, text=True, timeout=30)
    return [n.strip() for n in out.stdout.splitlines()
            if re.fullmatch(r"codex-worker[1-9]", n.strip())]


def main():
    now = time.time()
    try:
        with open(STATE_PATH) as f:
            state = json.load(f)
    except Exception:
        state = {}
    seen = {k: v for k, v in state.get("seen", {}).items()
            if now - v < PRUNE_SEC}
    for container in list_containers():
        try:
            raw = docker_logs(container, WINDOW_SEC)
        except Exception as e:
            print("collect failed for %s: %s" % (container, e),
                  file=sys.stderr)
            continue
        for line in raw.splitlines():
            line = ANSI_RE.sub("", line)
            m = MSG_RE.search(line)
            if not m:
                continue
            key = hashlib.sha256(
                (container + "|" + line.strip()).encode()).hexdigest()
            if key in seen:
                continue
            seen[key] = now
            stamps = TS_RE.findall(line)
            event_time = stamps[1] if len(stamps) >= 2 else (
                stamps[0] if stamps else "")
            port = ""
            mp = re.search(r"worker(\d+)$", container)
            if mp:
                port = str(4500 + int(mp.group(1)))
            record = ("worker=%s port=%s result=401 reason=%s_bearer "
                      "peer=%s event_time=%s"
                      % (container, port, m.group("kind"),
                         m.group("peer"), event_time))
            if DRY_RUN:
                print(record)
            else:
                subprocess.run(
                    ["logger", "-t", "magi-auth-reject",
                     "-p", "local4.warning", record],
                    timeout=10, check=False)
    state["seen"] = seen
    tmp = STATE_PATH + ".tmp"
    with open(tmp, "w") as f:
        json.dump(state, f)
    os.replace(tmp, STATE_PATH)


if __name__ == "__main__":
    main()
