#!/usr/bin/env python3
"""香里（Muse VM）からMAGI WebUIチャットへ指示を投入し、回答を受け取る。

WebUIのパスワードは使わない。既存のSSH鍵でPC0007へ接続し、
PC0007側ヘルパー ~/codex-coproc/magi-chat-cli.php を実行する
（WebUIのchat POSTと同じ投入経路: chat登録 -> オーケストレータ起動）。
投入した指示と回答は https://magi.mysacca.ai/ のチャット履歴に表示される。

使い方:
  python3 magi-chat-send.py "指示文"              # 投入して回答完了まで待つ
  python3 magi-chat-send.py --no-wait "指示文"    # 投入のみ（chat_id表示）
  python3 magi-chat-send.py --get <chat_id>       # 状態・回答取得
  python3 magi-chat-send.py --wait 600 "指示文"   # 待ち上限秒（既定300）
"""
import argparse
import json
import subprocess
import sys
import time

SSH = ["ssh", "-i", "/home/hatch/.ssh/id_ed25519", "-o", "IdentitiesOnly=yes",
       "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=accept-new",
       "muse@ssh.j2b-inc.com"]
# chat DBはwww-data所有のため、WebUIと同じwww-dataで実行する（パスワード不要）
HELPER = "sudo -n -u www-data php /usr/local/Auto/magi/PHP/magi-chat-cli.php"


def remote(args, stdin_text=None):
    r = subprocess.run(SSH + [HELPER + " " + args],
                       input=stdin_text, capture_output=True, text=True, timeout=60)
    line = (r.stdout or "").strip().splitlines()
    if not line:
        raise SystemExit(f"remote error: rc={r.returncode} {r.stderr.strip()}")
    return json.loads(line[-1])


def main():
    ap = argparse.ArgumentParser(description="MAGI WebUIチャットへ香里から指示を投入")
    ap.add_argument("message", nargs="?", help="指示文")
    ap.add_argument("--no-wait", action="store_true", help="投入のみで待たない")
    ap.add_argument("--wait", type=int, default=300, help="回答待ち上限秒（既定300）")
    ap.add_argument("--get", type=int, metavar="CHAT_ID", help="既存chatの状態・回答取得")
    a = ap.parse_args()

    if a.get:
        print(json.dumps(remote(f"get {a.get}"), ensure_ascii=False, indent=2))
        return
    if not a.message:
        ap.error("指示文が必要です")

    res = remote("send", a.message)
    if not res.get("ok"):
        raise SystemExit(f"投入失敗: {res.get('error')}")
    chat_id = res["chat_id"]
    print(f"chat_id={chat_id} 投入済み", flush=True)
    if a.no_wait:
        return

    deadline = time.time() + a.wait
    while time.time() < deadline:
        time.sleep(3)
        chat = remote(f"get {chat_id}")["chat"]
        state = chat.get("state")
        if state == "done":
            print(f"state=done mode={chat.get('mode')} task_ids={chat.get('task_ids')}")
            print("--- 回答 ---")
            print(chat.get("answer") or "")
            return
        if state == "error":
            raise SystemExit(f"state=error: {chat.get('error_text')}")
    raise SystemExit(f"時間内に完了しませんでした（chat_id={chat_id}、--get で再確認可）")


if __name__ == "__main__":
    main()
