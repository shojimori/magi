import json, subprocess, datetime, os
SID="1Iir_Shg3Fcxq_P3GYSH3Oyxw7Acsq1pUejpzuhbsBTM"
ssh=["ssh","-i","/home/hatch/.ssh/id_ed25519","-o","IdentitiesOnly=yes","-o","BatchMode=yes","-o","StrictHostKeyChecking=accept-new","muse@ssh.j2b-inc.com"]
cmd="""sudo docker ps -a --filter name=codex-worker --format '{{.Names}}\\t{{.Status}}'; echo ==STATS==; sudo docker stats --no-stream --format '{{.Name}}\\t{{.CPUPerc}}\\t{{.MemUsage}}' codex-worker1 codex-worker2 codex-worker3 2>/dev/null; echo ==DAEMON==; systemctl is-active codex-coproc; echo ==TASKS==; php /usr/local/Auto/magi/PHP/app/enqueue.php --list; echo ==RATELIMIT==; cat /var/magi/state/rate-limit-state.json 2>/dev/null; echo; echo ==COUNTS==; sqlite3 /var/magi/db/queue/queue.sqlite3 "select status,count(*) from tasks group by status;" 2>/dev/null || python3 -c "import sqlite3;print(sqlite3.connect('/var/magi/db/queue/queue.sqlite3').execute('select status,count(*) from tasks group by status').fetchall())" """
out=subprocess.run(ssh+[cmd],capture_output=True,text=True,timeout=120).stdout
now=datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=9))).strftime("%Y-%m-%d %H:%M:%S")
rows=[]
section="ps"; stats={}; daemon=""; counts=""; tasks=[]; ratelimit={}
for line in out.splitlines():
    if line.startswith("=="): section=line.strip("="); continue
    p=line.split("\t")
    if section=="ps" and len(p)>=2: rows.append([now,p[0].replace("codex-",""),p[1],"","","","","","","","",""])
    elif section=="STATS" and len(p)>=3: stats[p[0].replace("codex-","")]=(p[1],p[2])
    elif section=="DAEMON": daemon=line.strip()
    elif section=="TASKS" and len(p)>=6: tasks.append(p)
    elif section=="RATELIMIT":
        try: ratelimit=json.loads(line)
        except Exception: pass
    elif section=="COUNTS": counts+=line.strip()+" "
for r in rows:
    if r[1] in stats: r[6],r[7]=stats[r[1]]
    for t in tasks:
        if t[2]=="running" and t[3]==r[1]:
            r[2]="running"; r[3]=t[0]; r[4]=t[1]; r[5]=t[5][:120]
rows.append([now,"daemon(codex-coproc)",daemon,"","","タスク集計: "+counts.strip(),"","","","",""])
for r in rows:
    r[8]=ratelimit.get("used_percent",""); r[9]=ratelimit.get("remaining_percent",""); r[10]=ratelimit.get("credits_balance","")
body=json.dumps({"values":rows},ensure_ascii=False)
if os.environ.get("SKIP_WORKER_APPEND"):
    print("worker append skipped (retry)")
else:
    r=subprocess.run(["/opt/hatch/bin/hatch_gws_cli","sheets","spreadsheets","values","append","--params",json.dumps({"spreadsheetId":SID,"range":"ワーカー稼働!A1","valueInputOption":"USER_ENTERED","insertDataOption":"INSERT_ROWS"}),"--json",body],capture_output=True,text=True,timeout=120)
    print(r.stdout[:300], r.stderr[:300])
    if r.returncode!=0: raise SystemExit("worker append failed")

# --- タスク記録シート同期（指示・応答・所要時間） ---
import base64
q="import sqlite3,json; c=sqlite3.connect('/var/magi/db/queue/queue.sqlite3'); c.row_factory=sqlite3.Row; cols=[r[1] for r in c.execute('pragma table_info(tasks)')]; w=\" where ifnull(mode,'open') <> 'closed'\" if 'mode' in cols else ''; print(json.dumps([dict(r) for r in c.execute('select id,priority,prompt,status,worker,thread_id,result,error,created_at,started_at,finished_at from tasks'+w+' order by id')],ensure_ascii=False))"
out2=subprocess.run(ssh+["python3 -c "+json.dumps(q)],capture_output=True,text=True,timeout=120).stdout
try: taskrows=json.loads(out2)
except Exception: taskrows=[]
def dur(a,b):
    if not a or not b: return ""
    try:
        d=(datetime.datetime.fromisoformat(b)-datetime.datetime.fromisoformat(a)).total_seconds()
        return f"{int(d//60)}分{int(d%60)}秒" if d>=60 else f"{d:.1f}秒"
    except Exception: return ""
header=["タスクID","優先度","ワーカー","状態","指示内容","応答内容","エラー","登録時刻","開始時刻","完了時刻","待ち時間","所要時間","thread_id"]
vals=[header]
for t in taskrows:
    vals.append([t["id"],t["priority"],t.get("worker") or "",t["status"],(t.get("prompt") or "")[:4000],(t.get("result") or "")[:4000],(t.get("error") or "")[:1000],t.get("created_at") or "",t.get("started_at") or "",t.get("finished_at") or "",dur(t.get("created_at"),t.get("started_at")),dur(t.get("started_at"),t.get("finished_at")),t.get("thread_id") or ""])
# シートが無ければ作る（既存ならエラー無視）
subprocess.run(["/opt/hatch/bin/hatch_gws_cli","sheets","spreadsheets","batchUpdate","--params",json.dumps({"spreadsheetId":SID}),"--json",json.dumps({"requests":[{"addSheet":{"properties":{"title":"タスク記録"}}}]} )],capture_output=True,text=True,timeout=60)
subprocess.run(["/opt/hatch/bin/hatch_gws_cli","sheets","spreadsheets","values","clear","--params",json.dumps({"spreadsheetId":SID,"range":"タスク記録!A1:M1000"}),"--json","{}"],capture_output=True,text=True,timeout=60)
# 全件を1回で渡すと argv 長制限 (Errno 7) に当たるため、バイト数で分割して書き込む
chunks=[]; cur=[]; cur_bytes=0
for i,row in enumerate(vals):
    b=len(json.dumps(row,ensure_ascii=False).encode())
    if cur and cur_bytes+b>60000:
        chunks.append(cur); cur=[]; cur_bytes=0
    cur.append((i,row)); cur_bytes+=b
if cur: chunks.append(cur)
for chunk in chunks:
    start=chunk[0][0]+1
    r2=subprocess.run(["/opt/hatch/bin/hatch_gws_cli","sheets","spreadsheets","values","update","--params",json.dumps({"spreadsheetId":SID,"range":f"タスク記録!A{start}","valueInputOption":"USER_ENTERED"}),"--json",json.dumps({"values":[r for _,r in chunk]},ensure_ascii=False)],capture_output=True,text=True,timeout=120)
    print(f"task-record rows {start}-{chunk[-1][0]+1}:",r2.stdout[:200],r2.stderr[:200])
    if r2.returncode!=0: raise SystemExit("task-record update failed")
