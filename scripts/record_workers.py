"""Codexワーカー稼働状態とタスク記録をスプレッドシート「実験」に記録する。

書き込み方式 (2026-12-15 変更): その都度書き込みをやめ、ローカルバッファ
+ 30分間隔の flush に集約した。ワーカー稼働のスナップショット行は
record_workers_buffer.jsonl に貯め、flush 時に 1 回の values append で
まとめて書く。タスク記録は全件書き直しを廃止し、状態ファイル
record_workers_state.json (task_id -> {row, hash}) との差分同期にした
(新規は末尾 append、変更は連続範囲ごとに values update)。
Sheets がレート制限等で書けない間はバッファ/ウォーターマークを保持し、
収集さえ成功していれば exit 0 とする。収集 (SSH) の失敗のみ exit 非0。
状態が無い初回のみ全件書き直しでブートストラップする。
"""
import json, subprocess, datetime, os, sys, hashlib, time
from collections import Counter
SID="1Iir_Shg3Fcxq_P3GYSH3Oyxw7Acsq1pUejpzuhbsBTM"
CLI="/opt/hatch/bin/hatch_gws_cli"
HERE=os.path.dirname(os.path.abspath(__file__))
STATE_PATH=os.path.join(HERE,"record_workers_state.json")
BUFFER_PATH=os.path.join(HERE,"record_workers_buffer.jsonl")
FLUSH_INTERVAL=30*60
CHUNK_BYTES=60000
DRY_RUN="--dry-run" in sys.argv
ssh=["ssh","-i","/home/hatch/.ssh/id_ed25519","-o","IdentitiesOnly=yes","-o","BatchMode=yes","-o","StrictHostKeyChecking=accept-new","muse@ssh.j2b-inc.com"]
cmd="""sudo docker ps -a --filter name=codex-worker --format '{{.Names}}\\t{{.Status}}'; echo ==STATS==; sudo docker stats --no-stream --format '{{.Name}}\\t{{.CPUPerc}}\\t{{.MemUsage}}' codex-worker1 codex-worker2 codex-worker3 2>/dev/null; echo ==DAEMON==; systemctl is-active codex-coproc; echo ==TASKS==; php /usr/local/Auto/magi/PHP/app/enqueue.php --list; echo ==RATELIMIT==; cat /var/magi/state/rate-limit-state.json 2>/dev/null; echo; echo ==COUNTS==; sqlite3 /var/magi/db/queue/queue.sqlite3 "select status,count(*) from tasks group by status;" 2>/dev/null || python3 -c "import sqlite3;print(sqlite3.connect('/var/magi/db/queue/queue.sqlite3').execute('select status,count(*) from tasks group by status').fetchall())" """

def load_state():
    try:
        with open(STATE_PATH) as f: return json.load(f)
    except Exception: return {}
def save_state(s):
    tmp=STATE_PATH+".tmp"
    with open(tmp,"w") as f: json.dump(s,f,ensure_ascii=False)
    os.replace(tmp,STATE_PATH)
def load_buffer():
    rows=[]
    try:
        with open(BUFFER_PATH) as f:
            for line in f:
                line=line.strip()
                if line: rows.append(json.loads(line))
    except FileNotFoundError: pass
    return rows
def write_buffer(rows):
    tmp=BUFFER_PATH+".tmp"
    with open(tmp,"w") as f:
        for r in rows: f.write(json.dumps(r,ensure_ascii=False)+"\n")
    os.replace(tmp,BUFFER_PATH)
def row_hash(row):
    return hashlib.sha256(json.dumps([str(c) for c in row],ensure_ascii=False).encode()).hexdigest()
def norm_key(row):
    r=[str(c) for c in row]
    while r and r[-1]=="": r.pop()
    return json.dumps(r,ensure_ascii=False)
def cli(args,timeout=120):
    return subprocess.run([CLI]+args,capture_output=True,text=True,timeout=timeout)
def sheets_append(range_,values):
    return cli(["sheets","spreadsheets","values","append","--params",json.dumps({"spreadsheetId":SID,"range":range_,"valueInputOption":"USER_ENTERED","insertDataOption":"INSERT_ROWS"}),"--json",json.dumps({"values":values},ensure_ascii=False)])
def sheets_update(range_,values):
    return cli(["sheets","spreadsheets","values","update","--params",json.dumps({"spreadsheetId":SID,"range":range_,"valueInputOption":"USER_ENTERED"}),"--json",json.dumps({"values":values},ensure_ascii=False)])
def sheets_get(range_):
    return cli(["sheets","spreadsheets","values","get","--params",json.dumps({"spreadsheetId":SID,"range":range_}),"--format","json"])
def chunk_rows(rows):
    chunks=[]; cur=[]; cur_bytes=0
    for row in rows:
        b=len(json.dumps(row,ensure_ascii=False).encode())
        if cur and cur_bytes+b>CHUNK_BYTES: chunks.append(cur); cur=[]; cur_bytes=0
        cur.append(row); cur_bytes+=b
    if cur: chunks.append(cur)
    return chunks

# ---------------- 収集 (PC0007 へ SSH) ----------------
r0=subprocess.run(ssh+[cmd],capture_output=True,text=True,timeout=120)
if r0.returncode!=0 or "==TASKS==" not in r0.stdout:
    raise SystemExit("collect failed (worker snapshot)")
out=r0.stdout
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

# --- タスク記録シート同期（指示・応答・所要時間） ---
q="import sqlite3,json; c=sqlite3.connect('/var/magi/db/queue/queue.sqlite3'); c.row_factory=sqlite3.Row; cols=[r[1] for r in c.execute('pragma table_info(tasks)')]; w=\" where ifnull(mode,'open') <> 'closed'\" if 'mode' in cols else ''; print(json.dumps([dict(r) for r in c.execute('select id,priority,prompt,status,worker,thread_id,result,error,created_at,started_at,finished_at from tasks'+w+' order by id')],ensure_ascii=False))"
r2=subprocess.run(ssh+["python3 -c "+json.dumps(q)],capture_output=True,text=True,timeout=120)
try: taskrows=json.loads(r2.stdout)
except Exception: raise SystemExit("collect failed (task list)")
def dur(a,b):
    if not a or not b: return ""
    try:
        d=(datetime.datetime.fromisoformat(b)-datetime.datetime.fromisoformat(a)).total_seconds()
        return f"{int(d//60)}分{int(d%60)}秒" if d>=60 else f"{d:.1f}秒"
    except Exception: return ""
header=["タスクID","優先度","ワーカー","状態","指示内容","応答内容","エラー","登録時刻","開始時刻","完了時刻","待ち時間","所要時間","thread_id"]
task_pairs=[]  # (task_id, sheet row values) in id order
for t in taskrows:
    task_pairs.append((t["id"],[t["id"],t["priority"],t.get("worker") or "",t["status"],(t.get("prompt") or "")[:4000],(t.get("result") or "")[:4000],(t.get("error") or "")[:1000],t.get("created_at") or "",t.get("started_at") or "",t.get("finished_at") or "",dur(t.get("created_at"),t.get("started_at")),dur(t.get("started_at"),t.get("finished_at")),t.get("thread_id") or ""]))
cur_ids=[tid for tid,_ in task_pairs]
cur_row={tid:row for tid,row in task_pairs}
vals=[header]+[row for _,row in task_pairs]

# ---------------- 状態と書き込み計画 ----------------
state=load_state()
def get_taskmap():
    return state.get("tasks") or {}
def build_taskmap():
    return {str(tid):{"row":i+2,"hash":row_hash(row)} for i,(tid,row) in enumerate(task_pairs)}
def needs_full_rewrite(taskmap):
    if not taskmap: return False
    state_ids=sorted(int(k) for k in taskmap)
    cur_set=set(cur_ids)
    if any(i not in cur_set for i in state_ids): return True
    if any(str(i) not in taskmap and i<state_ids[-1] for i in cur_ids): return True
    for pos,i in enumerate(state_ids):
        if taskmap[str(i)].get("row")!=pos+2: return True
    return False
def compute_plan(taskmap):
    if not state.get("bootstrapped") or needs_full_rewrite(taskmap):
        return {"mode":"full","new_ids":[],"changed_ids":[]}
    new_ids=[i for i in cur_ids if str(i) not in taskmap]
    changed_ids=[i for i in cur_ids if str(i) in taskmap and taskmap[str(i)].get("hash")!=row_hash(cur_row[i])]
    return {"mode":"diff","new_ids":new_ids,"changed_ids":changed_ids}
def group_ranges(taskmap,changed_ids):
    groups=[]
    for i in sorted(changed_ids,key=lambda i:taskmap[str(i)]["row"]):
        r=taskmap[str(i)]["row"]
        if groups and r==groups[-1][-1][1]+1: groups[-1].append((i,r))
        else: groups.append([(i,r)])
    return groups

existing_buffer=load_buffer()
plan=compute_plan(get_taskmap())

if DRY_RUN:
    est={"mode":plan["mode"],"worker_rows_pending":len(existing_buffer)+len(rows)}
    if plan["mode"]=="full":
        est["task_rows_total"]=len(vals)
        est["requests"]=2+len(chunk_rows(vals))+(1 if existing_buffer or rows else 0)
        est["detail"]="addSheet 1 + clear 1 + update chunks %d (+ worker append 1)"%len(chunk_rows(vals))
    else:
        tm=get_taskmap()
        app_chunks=chunk_rows([cur_row[i] for i in plan["new_ids"]])
        groups=group_ranges(tm,plan["changed_ids"])
        est["new_tasks"]=len(plan["new_ids"]); est["append_chunks"]=len(app_chunks)
        est["changed_tasks"]=len(plan["changed_ids"])
        est["update_ranges"]=[[g[0][1],g[-1][1]] for g in groups]
        est["requests"]=(1 if existing_buffer or rows else 0)+len(app_chunks)+len(groups)
    print(json.dumps(est,ensure_ascii=False,indent=1))
    raise SystemExit(0)

# スナップショット行をバッファへ (flush は30分間隔)
write_buffer(existing_buffer+rows)
now_epoch=time.time()
due=now_epoch-float(state.get("last_flush_attempt") or 0)>=FLUSH_INTERVAL
if not due and not state.get("unknown_append"):
    print(f"buffered worker rows={len(existing_buffer)+len(rows)}; flush deferred (interval); task plan={plan['mode']} new={len(plan['new_ids'])} changed={len(plan['changed_ids'])}")
    raise SystemExit(0)
state["last_flush_attempt"]=now_epoch; save_state(state)

# 前回の append がタイムアウトして結果不明な場合、シート側を読んで
# 重複を除き、タスク状態をシート実態から再構築してから flush する。
if state.get("unknown_append"):
    rg=sheets_get("ワーカー稼働!A:L")
    if rg.returncode!=0:
        print("flush deferred (unknown-outcome recovery read failed)")
        raise SystemExit(0)
    try: wvals=json.loads(rg.stdout).get("values",[])
    except Exception: wvals=[]
    have=Counter(norm_key(r) for r in wvals)
    kept=[]
    for r in load_buffer():
        k=norm_key(r)
        if have.get(k,0)>0: have[k]-=1
        else: kept.append(r)
    write_buffer(kept)
    if state.get("bootstrapped"):
        rt=sheets_get("タスク記録!A:M")
        if rt.returncode!=0:
            print("flush deferred (unknown-outcome recovery read failed)")
            raise SystemExit(0)
        try: tvals=json.loads(rt.stdout).get("values",[])
        except Exception: tvals=[]
        newmap={}
        for idx,row in enumerate(tvals):
            if idx==0 or not row: continue
            try: tid=int(row[0])
            except Exception: continue
            padded=(row+[""]*13)[:13]
            newmap[str(tid)]={"row":idx+1,"hash":row_hash(padded)}
        state["tasks"]=newmap
        state["last_sync_id"]=max([int(k) for k in newmap],default=0)
    state["unknown_append"]=False; save_state(state)
    plan=compute_plan(get_taskmap())

def mark_unknown():
    state["unknown_append"]=True; save_state(state)
def clear_unknown():
    state["unknown_append"]=False; save_state(state)

# 1) ワーカー稼働: バッファ全行を 1 回の append で書く
pending=load_buffer()
if pending:
    mark_unknown()
    try:
        r=sheets_append("ワーカー稼働!A1",pending)
    except subprocess.TimeoutExpired:
        print("worker append unknown outcome; will dedupe next flush")
        raise SystemExit(0)
    clear_unknown()
    if r.returncode!=0:
        print("worker append deferred:",r.stdout[:200],r.stderr[:200])
        raise SystemExit(0)
    write_buffer([])
    print(f"worker append flushed: {len(pending)} rows")

# 2) タスク記録
def full_rewrite():
    try:
        cli(["sheets","spreadsheets","batchUpdate","--params",json.dumps({"spreadsheetId":SID}),"--json",json.dumps({"requests":[{"addSheet":{"properties":{"title":"タスク記録"}}}]})],timeout=60)
        rc=cli(["sheets","spreadsheets","values","clear","--params",json.dumps({"spreadsheetId":SID,"range":"タスク記録!A1:M1000"}),"--json","{}"],timeout=60)
        if rc.returncode!=0: return False
        indexed=list(enumerate(vals)); chunks=[]; cur=[]; cur_bytes=0
        for i,row in indexed:
            b=len(json.dumps(row,ensure_ascii=False).encode())
            if cur and cur_bytes+b>CHUNK_BYTES: chunks.append(cur); cur=[]; cur_bytes=0
            cur.append((i,row)); cur_bytes+=b
        if cur: chunks.append(cur)
        for chunk in chunks:
            start=chunk[0][0]+1
            r=sheets_update(f"タスク記録!A{start}",[row for _,row in chunk])
            print(f"task-record rows {start}-{chunk[-1][0]+1}:",r.stdout[:200],r.stderr[:200])
            if r.returncode!=0: return False
        return True
    except subprocess.TimeoutExpired:
        return False

if plan["mode"]=="full":
    if full_rewrite():
        state["tasks"]=build_taskmap(); state["bootstrapped"]=True
        state["last_sync_id"]=max(cur_ids,default=0)
        state["last_flush_success"]=now_epoch; save_state(state)
        print("task-record full rewrite done; state saved")
    else:
        print("task-record full rewrite deferred (write failed); state not saved")
    raise SystemExit(0)

taskmap=get_taskmap()
# 2a) 新規タスクを末尾へ append (成功したチャンク分だけ状態を進める)
next_row=(max([v["row"] for v in taskmap.values()],default=1))+1
for chunk in chunk_rows([cur_row[i] for i in plan["new_ids"]]):
    mark_unknown()
    try:
        r=sheets_append("タスク記録!A1",chunk)
    except subprocess.TimeoutExpired:
        print("task append unknown outcome; will dedupe next flush")
        raise SystemExit(0)
    clear_unknown()
    if r.returncode!=0:
        print("task append deferred:",r.stdout[:200],r.stderr[:200])
        raise SystemExit(0)
    for row in chunk:
        taskmap[str(row[0])]={"row":next_row,"hash":row_hash(row)}; next_row+=1
    state["tasks"]=taskmap
    state["last_sync_id"]=max([int(k) for k in taskmap],default=0)
    save_state(state)
    print(f"task append flushed: {len(chunk)} rows")
# 2b) 変更タスクを連続範囲ごとに update
for g in group_ranges(taskmap,plan["changed_ids"]):
    start=g[0][1]
    try:
        r=sheets_update(f"タスク記録!A{start}",[cur_row[i] for i,_ in g])
    except subprocess.TimeoutExpired:
        print("task update deferred (timeout)")
        raise SystemExit(0)
    if r.returncode!=0:
        print("task update deferred:",r.stdout[:200],r.stderr[:200])
        raise SystemExit(0)
    for i,_ in g: taskmap[str(i)]["hash"]=row_hash(cur_row[i])
    state["tasks"]=taskmap; save_state(state)
    print(f"task update flushed: rows {g[0][1]}-{g[-1][1]}")
state["last_flush_success"]=now_epoch; save_state(state)
print("flush done")
