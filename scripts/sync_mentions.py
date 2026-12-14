#!/usr/bin/env python3
"""Slack/Notionメンション・指定チャンネルをMAGI WebUIコンソールへ同期（読み取りのみ）。
接続情報はClaude側コネクタが保持するため、ここで取得してPC0007の
~/codex-coproc/webui-data/mentions.json へ送る。秘密・個人情報は伏せる。
指定チャンネルは mentions-sync.json の channels で変更できる。
"""
import json, re, subprocess, sys, time
from pathlib import Path

HERE = Path(__file__).resolve().parent
CONFIG = HERE / "mentions-sync.json"
MORI_SLACK = "U076EE1DLBC"
NOTION_DS = "collection://ab744b49-32d1-4088-b23f-43c75339153c"
SSH = ["ssh", "-i", "/home/hatch/.ssh/id_ed25519", "-o", "IdentitiesOnly=yes",
       "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=accept-new",
       "muse@ssh.j2b-inc.com"]

def redact(s):
    s = re.sub(r"[\w.+-]+@[\w-]+\.[\w.]+", "[メール]", s or "")
    s = re.sub(r"\b(?:\d{1,3}\.){3}\d{1,3}\b", "[IP]", s)
    s = re.sub(r"(?<!\d)(?:0\d{1,4}[- ]?\d{1,4}[- ]?\d{4})(?!\d)", "[電話]", s)
    s = re.sub(r"(?i)(password|passwd|token|secret|api[_-]?key|認証コード|確認コード)\s*[:：=]?\s*\S+", r"\1 [伏字]", s)
    s = re.sub(r"\b\d{6}\b(?=.*(?:コード|code))", "[伏字]", s, flags=re.I)
    s = re.sub(r"<@[A-Z0-9]+(?:\|([^>]+))?>", lambda m: "@" + (m.group(1) or "メンション"), s)
    s = re.sub(r"<(https?://[^|>]+)(?:\|([^>]+))?>", lambda m: m.group(2) or m.group(1), s)
    s = re.sub(r"\s+", " ", s).strip()
    return s[:160]

def run(cmd, args):
    r = subprocess.run(cmd + ["call-tool", "--name", args[0], "--arguments-json", json.dumps(args[1])],
                       capture_output=True, text=True, timeout=120)
    d = json.loads(r.stdout)
    if not d.get("ok", True):
        raise RuntimeError(str(d.get("error"))[:200])
    content = (d.get("result") or d).get("content") or []
    return "\n".join(c.get("text", "") for c in content if isinstance(c, dict))

def slack_mentions():
    text = run(["/opt/hatch/bin/slack"], ("slack_search_public_and_private",
        {"query": f"<@{MORI_SLACK}>", "limit": 15, "sort": "timestamp",
         "sort_dir": "desc", "include_context": False, "response_format": "concise"}))
    try:
        text = json.loads(text).get("results", text)
    except Exception:
        pass
    items = []
    for block in re.split(r"\n(?=\d+\. )", text):
        m = re.match(r"\d+\. (\S+) - (.+?) \(ID: ([A-Z0-9]+)\):\s*(.*)", block, re.S)
        if not m or m.group(3) == MORI_SLACK:
            continue
        body = m.group(4)
        tm = re.search(r"([0-9-]+ [0-9:]+) JST", body)
        body = re.sub(r"([0-9-]+ [0-9:]+) JST", "", body)
        body = re.sub(r"^>\s?", "", body, flags=re.M)
        snippet = redact(body)
        if not snippet:
            continue
        ts = 0
        if tm:
            try:
                ts = time.mktime(time.strptime(tm.group(1), "%Y-%m-%d %H:%M:%S"))
            except Exception:
                pass
        items.append({"source": "Slack", "kind": "メンション",
                      "place": m.group(1), "from": redact(m.group(2)),
                      "text": snippet, "time": tm.group(1) if tm else "",
                      "ts": ts, "url": ""})
    return items

def slack_channel(cid, name):
    text = run(["/opt/hatch/bin/slack"], ("slack_read_channel",
        {"channel_id": cid, "limit": 8, "response_format": "concise"}))
    try:
        text = json.loads(text).get("messages", text)
    except Exception:
        pass
    items = []
    for block in re.split(r"\n\n+", text):
        m = re.match(r"(.+?) <[^>]*>:\s*(.*)", block, re.S)
        if not m:
            continue
        sender, body = m.group(1).strip(), m.group(2).strip()
        tm = re.search(r"\[([0-9-]+ [0-9:]+) JST\]", body)
        body = re.sub(r"\[([0-9-]+ [0-9:]+) JST\]", "", body)
        body = re.sub(r"^>\s?", "", body, flags=re.M)
        snippet = redact(body)
        if not snippet:
            continue
        ts = 0
        if tm:
            try:
                ts = time.mktime(time.strptime(tm.group(1), "%Y-%m-%d %H:%M:%S"))
            except Exception:
                pass
        items.append({"source": "Slack", "kind": "チャンネル", "place": name,
                      "from": redact(sender), "text": snippet,
                      "time": tm.group(1) if tm else "", "ts": ts,
                      "url": f"https://j2binc.slack.com/archives/{cid}"})
    return items[:8]

def notion_items():
    args = {"data": {"mode": "rows", "data_source_url": NOTION_DS, "limit": 12,
            "filter": {"type": "group", "operator": "and", "filters": [
                {"type": "property", "property": "Assignee", "propertyType": "person",
                 "operator": "person_contains", "value": {"type": "relative", "value": "me"}}]}}}
    text = run(["/opt/hatch/bin/notion-cli"], ("notion-query-data-sources", args))
    rows = json.loads(text).get("results", [])
    items = []
    for row in rows[:10]:
        url = row.get("url", "")
        title = redact(row.get("Task", ""))
        if not url or not title:
            continue
        try:
            ctext = run(["/opt/hatch/bin/notion-cli"], ("notion-get-comments", {"page_id": url}))
        except Exception:
            continue
        for cm in re.finditer(r"<comment[^>]*?(?:by-you=\"(true)\")?[^>]*>(.*?)</comment>", ctext, re.S):
            if cm.group(1):
                continue
            snippet = redact(re.sub(r"<[^>]+>", " ", cm.group(2)))
            if snippet:
                items.append({"source": "Notion", "kind": "コメント", "place": title,
                              "from": "", "text": snippet, "time": "", "ts": 0, "url": url})
        if len(items) >= 15:
            break
    return items[:15]

def main():
    cfg = {"channels": [{"id": "C0CRZDH74PL", "name": "#mori-muse"},
                        {"id": "C0C6FANLF8Q", "name": "#axd室-all"}]}
    if CONFIG.exists():
        cfg.update(json.loads(CONFIG.read_text()))
    items, errors = [], []
    for fn, label in [(slack_mentions, "Slackメンション"), (notion_items, "Notion")]:
        try:
            items += fn()
        except Exception as e:
            errors.append(f"{label}: {e}")
    for ch in cfg.get("channels", []):
        try:
            items += slack_channel(ch["id"], ch.get("name", ch["id"]))
        except Exception as e:
            errors.append(f"{ch.get('name')}: {e}")
    seen, uniq = set(), []
    for it in sorted(items, key=lambda x: -x.get("ts", 0)):
        k = (it["source"], it["place"], it["text"][:80])
        if k not in seen:
            seen.add(k); uniq.append(it)
    from datetime import datetime
    from zoneinfo import ZoneInfo
    payload = {"synced_at": datetime.now(ZoneInfo("Asia/Tokyo")).strftime("%Y-%m-%d %H:%M:%S"),
               "items": uniq[:40], "errors": errors}
    data = json.dumps(payload, ensure_ascii=False)
    remote = ("mkdir -p ~/codex-coproc/webui-data && cat > ~/codex-coproc/webui-data/mentions.json.tmp "
              "&& mv ~/codex-coproc/webui-data/mentions.json.tmp ~/codex-coproc/webui-data/mentions.json "
              "&& chmod 644 ~/codex-coproc/webui-data/mentions.json")
    r = subprocess.run(SSH + [remote], input=data, capture_output=True, text=True, timeout=60)
    if r.returncode != 0:
        print("転送失敗", r.stderr[:300]); return 1
    print(f"同期 {len(payload['items'])}件 errors={errors}")
    return 0

if __name__ == "__main__":
    sys.exit(main())
