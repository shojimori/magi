#!/usr/bin/env python3
"""GoogleカレンダーをMAGI WebUIへ同期（読み取りのみ）。
接続情報はClaude側コネクタが保持するため、ここで取得してPC0007の
~/codex-coproc/webui-data/calendar.json へ送る。
個人情報配慮: 件名・日時・カレンダー名・場所（伏字・短縮）のみ。
説明・参加者は含めない。
"""
import json, re, subprocess, sys
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

SSH = ["ssh", "-i", "/home/hatch/.ssh/id_ed25519", "-o", "IdentitiesOnly=yes",
       "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=accept-new",
       "muse@ssh.j2b-inc.com"]
DAYS = 14
# 同期対象から常時除外するカレンダー（IDで判定。2026-12-14 MAGI審議の結論:
# 「MAGI」カレンダーは連携の段階的検証専用で、本番同期には混ぜない）
EXCLUDED_CALENDAR_IDS = {
    "c_255a8dd97a0de189b900b4d1c6611bd1bb37fef89a3949f5fa46e5f03952fcf2@group.calendar.google.com",
}

def redact(s, limit):
    s = re.sub(r"[\w.+-]+@[\w-]+\.[\w.]+", "[メール]", s or "")
    s = re.sub(r"\b(?:\d{1,3}\.){3}\d{1,3}\b", "[IP]", s)
    s = re.sub(r"(?<!\d)(?:0\d{1,4}[- ]?\d{1,4}[- ]?\d{4})(?!\d)", "[電話]", s)
    s = re.sub(r"(?i)(password|passwd|token|secret|api[_-]?key|認証コード|確認コード)\s*[:：=]?\s*\S+", r"\1 [伏字]", s)
    s = re.sub(r"\s+", " ", s).strip()
    return s[:limit]

def send(payload):
    data = json.dumps(payload, ensure_ascii=False)
    remote = ("mkdir -p ~/codex-coproc/webui-data && tmp=$(mktemp ~/codex-coproc/webui-data/.calendar.json.XXXXXX) "
              "&& cat > \"$tmp\" && mv \"$tmp\" ~/codex-coproc/webui-data/calendar.json "
              "&& chmod 644 ~/codex-coproc/webui-data/calendar.json")
    r = subprocess.run(SSH + [remote], input=data, capture_output=True, text=True, timeout=60)
    if r.returncode != 0:
        print("転送失敗", r.stderr[:300]); return 1
    return 0

def scalar(v):
    return v if isinstance(v, (str, int, float)) and not isinstance(v, bool) else ""

def strict_bool(v):
    if isinstance(v, bool):
        return v
    if isinstance(v, (int, float)):
        return v != 0
    if isinstance(v, str):
        return v.strip().lower() in ("true", "1", "on", "yes")
    return False

def now():
    return datetime.now(ZoneInfo("Asia/Tokyo")).strftime("%Y-%m-%d %H:%M:%S")

def fetch_all_events():
    """同期対象の全カレンダーから今後DAYS日分の予定を取得する。
    除外カレンダー（EXCLUDED_CALENDAR_IDS、IDで判定）は取得しない。
    取得に失敗したら None を返す。"""
    tz = ZoneInfo("Asia/Tokyo")
    now_dt = datetime.now(tz)
    tmin = now_dt.isoformat(timespec="seconds")
    tmax = (now_dt + timedelta(days=DAYS)).isoformat(timespec="seconds")
    cl = subprocess.run(["/opt/hatch/bin/hatch_gws_cli", "calendar", "calendarList", "list"],
                        capture_output=True, text=True, timeout=60)
    if cl.returncode != 0:
        return None
    try:
        cals = json.loads(cl.stdout).get("items", [])
    except Exception:
        return None
    events = []
    for cal in cals:
        if not isinstance(cal, dict):
            continue
        cid = str(scalar(cal.get("id")) or "")
        if not cid or cid in EXCLUDED_CALENDAR_IDS:
            continue
        cname = str(scalar(cal.get("summary")) or "")
        params = {"calendarId": cid, "timeMin": tmin, "timeMax": tmax,
                  "singleEvents": True, "orderBy": "startTime", "maxResults": 50}
        token = ""
        count = 0
        while True:
            p = dict(params)
            if token:
                p["pageToken"] = token
            r = subprocess.run(["/opt/hatch/bin/hatch_gws_cli", "calendar", "events", "list",
                                "--params", json.dumps(p)],
                               capture_output=True, text=True, timeout=120)
            if r.returncode != 0:
                return None
            try:
                d = json.loads(r.stdout)
            except Exception:
                return None
            for e in d.get("items", []):
                if count >= 50:
                    break
                if not isinstance(e, dict) or e.get("status") == "cancelled":
                    continue
                sraw = e.get("start") if isinstance(e.get("start"), dict) else {}
                eraw = e.get("end") if isinstance(e.get("end"), dict) else {}
                all_day = "date" in sraw and "dateTime" not in sraw
                start = str(scalar(sraw.get("dateTime")) or scalar(sraw.get("date")) or "")
                end = str(scalar(eraw.get("dateTime")) or scalar(eraw.get("date")) or "")
                if not re.match(r"^\d{4}-\d{2}-\d{2}", start):
                    continue
                try:
                    datetime.strptime(start[:10], "%Y-%m-%d")
                except ValueError:
                    continue
                events.append({
                    "title": redact(str(scalar(e.get("summary")) or "(無題)"), 120),
                    "start": start[:25],
                    "end": end[:25],
                    "all_day": all_day,
                    "calendar": redact(cname, 40),
                    "location": redact(str(scalar(e.get("location")) or ""), 60),
                })
                count += 1
            token = str(d.get("nextPageToken") or "")
            if not token or count >= 50:
                break
    return events

def main():
    st = subprocess.run(["/opt/hatch/bin/hatch_gws_cli", "calendar", "status"],
                        capture_output=True, text=True, timeout=60)
    try:
        connected = json.loads(st.stdout).get("status") == "connected"
    except Exception:
        connected = False
    if not connected:
        # 未連携: WebUIモーダルが連携へ誘導できるよう状態だけ送る
        rc = send({"synced_at": now(), "days": DAYS, "connected": False, "events": []})
        print("未連携" if rc == 0 else "未連携（転送失敗）")
        return rc
    events = fetch_all_events()
    if events is None:
        print("カレンダー取得失敗"); return 1
    events.sort(key=lambda x: x["start"])
    payload = {"synced_at": now(), "days": DAYS, "connected": True,
               "events": events[:100]}
    rc = send(payload)
    if rc == 0:
        print(f"同期 {len(payload['events'])}件")
    return rc

if __name__ == "__main__":
    sys.exit(main())
