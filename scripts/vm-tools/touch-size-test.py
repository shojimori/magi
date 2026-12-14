#!/usr/bin/env python3
"""タッチ11種 x サイズ2種(16:9 1920x1080 / 9:16 1080x1920) をWebUIチャット経路で生成検証。
設定を切り替えて投入し、オーケストレータが設定を読むまで待ってから次へ。最後に元の設定へ復元。"""
import json, subprocess, sys, time

SSH = ["ssh", "-i", "/home/hatch/.ssh/id_ed25519", "-o", "IdentitiesOnly=yes",
       "-o", "BatchMode=yes", "muse@ssh.j2b-inc.com"]
TOUCHES = [("photo","写真"),("pencil","鉛筆スケッチ"),("manga","白黒マンガ"),
           ("anime","アニメ塗り"),("picturebook","絵本風"),("watercolor","水彩画"),
           ("oil","油彩画"),("pastel","パステル調"),("flat","フラットイラスト"),
           ("pixel","ドット絵"),("clay3d","3Dクレイ風")]
SIZES = [("std-16x9","16:9 1920x1080"),("std-9x16","9:16 1080x1920")]
MSG = "海の中の鳥居と岩にしめ縄。朝日が登る。絵を描いて"

def set_settings(touch, tpl):
    code = (
        "import json;"
        "p='/home/muse/codex-coproc/webui-data/settings.json';"
        "d=json.load(open(p));"
        f"d['image_touch_id']='{touch}';d['image_template_id']='{tpl}';"
        "open(p,'w').write(json.dumps(d,ensure_ascii=False))"
    )
    r = subprocess.run(SSH + [f"sudo -n -u www-data python3 -c \"{code}\""],
                       capture_output=True, text=True, timeout=60)
    if r.returncode != 0:
        raise SystemExit(f"settings変更失敗 {touch} {tpl}: {r.stderr}")

def send():
    r = subprocess.run([sys.executable, "/home/hatch/workspace/codex-coproc/magi-chat-send.py",
                        "--no-wait", MSG], capture_output=True, text=True, timeout=120)
    if r.returncode != 0:
        raise SystemExit(f"投入失敗: {r.stdout} {r.stderr}")
    # chat_id=NN 投入済み
    return int(r.stdout.strip().split("=")[1].split()[0])

def get(cid):
    r = subprocess.run([sys.executable, "/home/hatch/workspace/codex-coproc/magi-chat-send.py",
                        "--get", str(cid)], capture_output=True, text=True, timeout=60)
    return json.loads(r.stdout)["chat"]

def main():
    jobs = []
    for touch, tname in TOUCHES:
        for tpl, sname in SIZES:
            set_settings(touch, tpl)
            cid = send()
            # オーケストレータが設定を読みタスク投入するまで待つ
            for _ in range(20):
                time.sleep(2)
                c = get(cid)
                if c.get("task_ids"):
                    break
            jobs.append({"touch": touch, "touch_name": tname, "tpl": tpl,
                         "size": sname, "chat_id": cid, "task_ids": c.get("task_ids")})
            print(f"投入 {tname} x {sname} chat_id={cid} tasks={c.get('task_ids')}", flush=True)
    # 元の設定へ復元 (pencil / std-9x16 = Mori選択)
    set_settings("pencil", "std-9x16")
    json.dump(jobs, open("/home/hatch/workspace/codex-coproc/touch-size-test-jobs.json", "w"),
              ensure_ascii=False, indent=1)
    print("全投入完了、設定復元済み。完了待ち…", flush=True)
    deadline = time.time() + 1800
    while time.time() < deadline:
        done = 0
        for j in jobs:
            c = get(j["chat_id"])
            j["state"] = c.get("state"); j["images"] = c.get("images")
            j["error"] = c.get("error_text")
            if j["state"] in ("done", "error"):
                done += 1
        print(f"完了 {done}/{len(jobs)}", flush=True)
        if done == len(jobs):
            break
        time.sleep(20)
    json.dump(jobs, open("/home/hatch/workspace/codex-coproc/touch-size-test-jobs.json", "w"),
              ensure_ascii=False, indent=1)
    for j in jobs:
        print(j["touch_name"], j["size"], "chat", j["chat_id"], j["state"], j.get("images"), j.get("error") or "")

if __name__ == "__main__":
    main()
