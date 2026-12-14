#!/usr/bin/env python3
"""MAGIワーカー成果物の受け取り・転送。

PC0007 ~/codex-coproc/worker{i}/output/<job>/DONE を検知し、
SHA-256検証後、共有ドライブMRDへアップロードして台帳に記録する。
DONE形式: 1行ごとに "<sha256>  <filename>"（sha256sum形式）。
"""
import hashlib, json, os, subprocess, sys, tempfile, datetime

SSH = ["ssh", "-i", "/home/hatch/.ssh/id_ed25519", "-o", "IdentitiesOnly=yes",
       "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=accept-new",
       "muse@ssh.j2b-inc.com"]
SCP = ["scp", "-i", "/home/hatch/.ssh/id_ed25519", "-o", "IdentitiesOnly=yes",
       "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=accept-new"]
MRD = "0AL1AevwnojszUk9PVA"
LEDGER = os.path.expanduser("~/workspace/codex-coproc/output-ledger.jsonl")

def ssh(cmd):
    r = subprocess.run(SSH + [cmd], capture_output=True, text=True, timeout=120)
    if r.returncode != 0:
        raise RuntimeError(f"ssh failed: {r.stderr[:500]}")
    return r.stdout

def load_ledger():
    done = set()
    if os.path.exists(LEDGER):
        for line in open(LEDGER):
            try:
                e = json.loads(line)
                if e.get("state") == "business_done":
                    done.add(e["job"])
            except Exception:
                pass
    return done

def record(entry):
    entry["at"] = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=9))).isoformat()
    with open(LEDGER, "a") as f:
        f.write(json.dumps(entry, ensure_ascii=False) + "\n")

def main():
    listing = ssh("for i in 1 2 3; do ls ~/codex-coproc/worker$i/output/*/DONE 2>/dev/null; done; true")
    done_jobs = load_ledger()
    for path in listing.split():
        parts = path.split("/")
        worker, job = parts[-4], parts[-2]
        job_id = f"{worker}/{job}"
        if job_id in done_jobs:
            continue
        print(f"found {job_id}")
        manifest = ssh(f"cat {path}")
        with tempfile.TemporaryDirectory() as td:
            for line in manifest.strip().splitlines():
                if not line.strip():
                    continue
                sha, fname = line.split(None, 1)
                fname = fname.strip().lstrip("*")
                local = os.path.join(td, os.path.basename(fname))
                r = subprocess.run(SCP + [f"muse@ssh.j2b-inc.com:codex-coproc/{worker}/output/{job}/{fname}", local],
                                   capture_output=True, text=True, timeout=300)
                if r.returncode != 0:
                    record({"job": job_id, "file": fname, "state": "transfer_failed", "error": r.stderr[:300]})
                    print(f"  scp failed {fname}"); continue
                actual = hashlib.sha256(open(local, "rb").read()).hexdigest()
                if actual != sha:
                    record({"job": job_id, "file": fname, "state": "verify_failed"})
                    print(f"  sha mismatch {fname}"); continue
                body = json.dumps({"name": f"{job}-{os.path.basename(fname)}", "parents": [MRD]})
                params = json.dumps({"supportsAllDrives": True, "fields": "id,name,webViewLink"})
                r = subprocess.run(["/opt/hatch/bin/hatch_gws_cli", "drive", "files", "create",
                                    "--params", params, "--json", body, "--upload", local],
                                   capture_output=True, text=True, timeout=300)
                if r.returncode != 0:
                    record({"job": job_id, "file": fname, "state": "transfer_failed", "error": r.stderr[:300]})
                    print(f"  upload failed {fname}: {r.stderr[:200]}"); continue
                info = json.loads(r.stdout)
                record({"job": job_id, "file": fname, "state": "business_done",
                        "drive_id": info.get("id"), "link": info.get("webViewLink")})
                print(f"  done {fname} -> {info.get('webViewLink')}")
    print("scan complete")

if __name__ == "__main__":
    main()
