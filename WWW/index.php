<?php
// MAGI WebUI P0: auth session, dashboard, tasks, enqueue/chat via daemon WS, cancel.
declare(strict_types=1);
require_once __DIR__ . '/../PHP/paths.php';
$CONFIG = MAGI_CONFIG_FILE;
$QUEUE_DB = MAGI_QUEUE_DB;
$RATE_STATE = MAGI_RATE_LIMIT_STATE;
$WEBUI_DB = MAGI_WEBUI_DB;
$ORCHESTRATOR = MAGI_PHP_DIR . '/magi-chat-orchestrator.php';
$WEBUI_DATA = MAGI_STATE_DIR;
$UPLOAD_DIR = MAGI_UPLOADS_DIR;
$UPLOAD_MAX = 20*1024*1024;
$IMAGE_DIR = MAGI_IMAGES_DIR;
$SPA_VERSION = magi_spa_version() ?? basename(realpath(__DIR__) ?: __DIR__);
$APP_VERSION = preg_match('/^(\d{4})(\d{2})(\d{2})(\d{6})$/',$SPA_VERSION,$m) ? 'v'.$m[1].'.'.$m[2].'.'.$m[3].'+'.$m[4] : 'v'.$SPA_VERSION;
$CLAUDE_USAGE = MAGI_STATE_DIR . '/claude-usage.json';
$MOVIE_RENDER_DIR = MAGI_MOVIE_OUTPUT_DIR;
$VOICE_DIR = MAGI_VOICE_DIR;
$TTS_LIB = MAGI_TTS_LIB;
require_once MAGI_PHP_DIR . '/magi-movie-lib.php';
require_once MAGI_PHP_DIR . '/magi-scheduler-lib.php';

session_set_cookie_params(['lifetime'=>86400,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']); /* sessionCookieLifetime24h: persistent auth cookie, absolute 24h from issue; login regenerates the session ID so the 24h window starts at login; PHP does not resend the session cookie on later requests, so the expiry is not sliding */
session_start();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self' wss://magi.mysacca.ai; img-src 'self' data: blob:; media-src 'self' blob:");

function json_bounded_file(string $path,int $limit=1048576) {
  // jsonBoundedFile: state/config JSON must never be decoded unbounded
  if(is_link($path)||!is_file($path)||inum(@filesize($path)) /* filesizeStrict */>$limit) return null; // boundedJsonLinkSafe: planted symlink must not redirect config/settings/refs reads
  $raw=@file_get_contents($path,false,null,0,$limit+1); // jsonBoundedOverflow
  if($raw===false||strlen($raw)>$limit) return null; // jsonBoundedOverflow
  $dec=@json_decode($raw,true); if($dec===null&&trim($raw)!==''&&json_last_error()!==JSON_ERROR_NONE) error_log('magi bounded json parse error file='.basename($path)); /* phpBoundedJsonParseLog: an existing but undecodable JSON file must not be indistinguishable from an absent one */
  return $dec; }
function cfg(): array { global $CONFIG; $c=json_bounded_file($CONFIG,65536); return is_array($c)?$c:[]; } // cfgBounded
function rate_blocked(): bool { global $RATE_STATE; /* rateSafeStopStrict: "false" string is not stopped; an existing but corrupt/oversize state file is unknown, not "not stopped" */
  if(!is_file($RATE_STATE)) return false;
  $rate=json_bounded_file($RATE_STATE);
  if(!is_array($rate)) return true;
  return ($rate['safe_stop']??false)===true; }
function json_out($d,int $code=200): void { http_response_code($code); header('Content-Type: application/json; charset=utf-8');
  if(is_array($d)&&isset($d['error'])&&is_string($d['error'])&&$d['error']!==''&&empty($d['error_code']))
    $d['error_code']=[400=>'bad_request',401=>'unauthorized',403=>'forbidden',404=>'not_found',405=>'method_not_allowed',409=>'conflict',413=>'too_large',429=>'rate_limit',500=>'server_error',503=>'unavailable'][$code]??('http_'.$code); /* phpJsonOutCode: failed without a code is undebuggable in console */
  $j=json_encode($d,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
  echo $j===false?'{"error":"応答のJSON化に失敗しました","error_code":"encode_failed"}':$j; exit; } // jsonOutEncodeFallback
function authed(): bool { return ($_SESSION['auth']??false)===true; } /* sessionAuthStrict: "false"/array session values are not authenticated */
function csrf(): string { if(!is_string($_SESSION['csrf']??null)||$_SESSION['csrf']==='') $_SESSION['csrf']=bin2hex(random_bytes(16)); return $_SESSION['csrf']; } /* csrfTypeSafe: a non-string session csrf must not TypeError */
function check_csrf(): void { $h=$_SERVER['HTTP_X_CSRF']??''; if(!hash_equals(csrf(), is_string($h)?$h:'')) json_out(['error'=>'CSRF検証に失敗しました。再読込してください','error_code'=>'csrf'],403) /* phpAuthCode */; }
function orch_log_path(): string { global $WEBUI_DATA; /* orchLogLinkSafe: shell >> must not append through a planted symlink */
  $p=$WEBUI_DATA.'/orchestrator.log'; if(is_link($p)) @unlink($p); return $p; }
function lock_open(string $path) { /* lockFileLinkSafe lockFifoSafe: symlink/FIFO lock must not lock external file or block forever on fopen */
  if(is_link($path)||(file_exists($path)&&!is_file($path))) return false; $h=@fopen($path,'c'); if($h&&(is_link($path)||!is_file($path))){ fclose($h); return false; } return $h; }
function data_subdir_ok(string $dir): bool { /* dataSubdirSafe: a planted symlink must not redirect movie/voice/assets writes */
  if(is_link($dir)) return false;
  if(!is_dir($dir)&&!@mkdir($dir,0770,true)&&!is_dir($dir)) return false;
  return !is_link($dir)&&is_dir($dir); }
function login_throttle(string $user,bool $recordFail,bool $clear=false): bool {
  // Persistent per IP+username throttle: the per-session counter alone is
  // bypassed by dropping the cookie. 20 failures / 900s window -> 429.
  // Fail-open if the throttle file cannot be written.
  global $WEBUI_DATA;
  $dir=$WEBUI_DATA; if(is_link($dir)) return false; /* dataDirLinkSafe72: throttle files must not be written through a planted data-dir symlink (fail-open as before) */ if(!is_dir($dir)) @mkdir($dir,0770,true); if(is_link($dir)||!is_dir($dir)) return false;
  $lock=lock_open($dir.'/login-throttle.lock'); /* lockFileLinkSafe */ $locked=$lock&&flock($lock,LOCK_EX); /* loginThrottleLockSafe: unlocked read-modify-write loses failure counts */
  $path=$dir.'/login-throttle.json';
  // loginThrottleCap: never decode an unbounded throttle file
  $data=json_bounded_file($path,1048576); // loginThrottleReadCap loginThrottleOverflow
  if(!is_array($data)) $data=[];
  $now=time(); $key=hash('sha256',sstr($_SERVER['REMOTE_ADDR']??'').'|'.mb_strtolower($user)); /* serverVarTypeSafe */
  foreach($data as $k=>$v){ if(!is_array($v)) { unset($data[$k]); continue; }
    $data[$k]=array_values(array_filter($v,fn($t)=>is_int($t)&&$t>$now-900));
    if(!$data[$k]) unset($data[$k]); }
  if($clear) unset($data[$key]);
  $blocked=count($data[$key]??[])>=20;
  if($recordFail && !$blocked){ $data[$key][]=$now; $blocked=count($data[$key])>=20; }
  if(count($data)>500){ /* loginThrottleEvictSafe: flooding distinct usernames must not evict a blocked entry (or the current key) and reset its throttle */
    uasort($data,function($a,$b){ $ca=count($a); $cb=count($b); if($ca!==$cb) return $cb<=>$ca; return (end($b)?:0)<=> (end($a)?:0); });
    $keep=array_slice($data,0,500,true);
    if(isset($data[$key])&&!isset($keep[$key])){ $keep[$key]=$data[$key]; if(count($keep)>500){ foreach(array_reverse(array_keys($keep)) as $kk){ if($kk!==$key){ unset($keep[$kk]); break; } } } }
    $data=$keep; }
  $json=json_encode($data,JSON_INVALID_UTF8_SUBSTITUTE); /* indexEncodeSafe */
  if($json===false) error_log('magi login throttle write error stage=encode'); /* loginThrottleEncodeLog: an encode failure skipped the throttle write entirely with no trace, indistinguishable from a persisted state */
  if($locked && $json!==false && function_exists('atomic_write_file')){ if(!atomic_write_file($path,$json)) error_log('magi login throttle write error stage=write'); } /* loginThrottleLockSafe loginThrottleWriteLog: a failed throttle state write must not be indistinguishable from a persisted one */
  elseif($locked && $json!==false){ if(@file_put_contents($path,$json,LOCK_EX)===false) error_log('magi login throttle write error stage=write_fallback'); } /* loginThrottleWriteLog */
  if($lock){ if($locked) flock($lock,LOCK_UN); fclose($lock); }
  return $blocked; }
function body(): array { $len=max(0,inum($_SERVER['CONTENT_LENGTH']??0)); /* serverVarTypeSafe: array/float length must not cast */
  if($len>2097152) json_out(['error'=>'リクエスト本文の申告サイズが大きすぎます（上限2MB）','error_code'=>'request_too_large'],413) /* phpTooLargeCode */;
  $raw=sstr(@file_get_contents('php://input',false,null,0,2097153)); // bodyReadCap bodyReadCastSafe
  if(strlen($raw)>2097152) json_out(['error'=>'リクエスト本文が大きすぎます（上限2MB）','error_code'=>'request_too_large'],413) /* phpTooLargeCode */;
  $b=json_decode($raw,true); if(!is_array($b)&&trim($raw)!==''&&json_last_error()!==JSON_ERROR_NONE) error_log('magi request body parse error api='.mb_substr(sstr($_GET['api']??''),0,64)); /* phpBodyParseLog: a malformed JSON body must be distinguishable from a downstream validation failure */
  return is_array($b)?$b:[]; }
function sstr($v): string { return is_scalar($v)?(string)$v:''; }
function inum($v,int $d=0): int { if(is_int($v)) return $v; if(is_float($v)&&is_finite($v)&&floor($v)===$v&&abs($v)<=9007199254740991) return (int)$v; if(is_string($v)){ $t=trim($v); if(preg_match('/^-?[0-9]{1,15}$/',$t)) return (int)$t; } return $d; }
function finite_float($v,float $d=0.0): float { /* finiteFloatSafe finiteFloatStrict: bool/non-numeric corrupt values are not amounts */ if(is_bool($v)||!is_numeric($v)) return $d; $f=(float)$v; return is_finite($f)?$f:$d; }
function boolval_strict($v,bool $d=true): bool { if(is_bool($v)) return $v; if(is_numeric($v)){ $f=(float)$v; return is_finite($f)?$f!=0.0:$d; } /* boolStrictFinite: '1e999'/INF must not read as true */ if(is_string($v)){ $t=strtolower(trim($v)); if(in_array($t,['true','1','on','yes'],true)) return true; if(in_array($t,['false','0','off','no',''],true)) return false; } return $d; }
function qdb(): PDO { global $QUEUE_DB; if(is_link($QUEUE_DB)) throw new RuntimeException('queue db link'); /* indexDbLinkSafe: planted symlink must not redirect DB reads/writes */ $p=new PDO('sqlite:file:'.$QUEUE_DB.'?mode=ro'); $p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION); return $p; }
function wdb(): PDO { global $WEBUI_DB,$WEBUI_DATA; if(is_link($WEBUI_DATA)||is_link($WEBUI_DB)) throw new RuntimeException('webui db link'); /* indexDbLinkSafe */ if(!is_dir($WEBUI_DATA)) @mkdir($WEBUI_DATA,0770,true); if(is_link($WEBUI_DATA)||is_link($WEBUI_DB)) throw new RuntimeException('webui db link'); $p=new PDO('sqlite:'.$WEBUI_DB); $p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
  $p->exec('PRAGMA busy_timeout=10000');
  $p->exec("CREATE TABLE IF NOT EXISTS chat(id INTEGER PRIMARY KEY AUTOINCREMENT,message TEXT NOT NULL,task_id INTEGER,created_at TEXT NOT NULL)");
  $p->exec("CREATE TABLE IF NOT EXISTS audit(id INTEGER PRIMARY KEY AUTOINCREMENT,action TEXT NOT NULL,detail TEXT,created_at TEXT NOT NULL)");
  $p->exec("CREATE TABLE IF NOT EXISTS assets(hash TEXT PRIMARY KEY,name TEXT NOT NULL DEFAULT '',image_id TEXT,prompt TEXT,ratio TEXT,touch TEXT,size TEXT,meta TEXT,created_at TEXT NOT NULL)");
  $p->exec("CREATE TABLE IF NOT EXISTS uploads(id TEXT PRIMARY KEY,original_name TEXT NOT NULL,stored_name TEXT NOT NULL,size INTEGER NOT NULL,mime TEXT,username TEXT,created_at TEXT NOT NULL)");
  $p->exec("CREATE TABLE IF NOT EXISTS projects(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT NOT NULL,created_at TEXT NOT NULL)");
  $p->exec("CREATE TABLE IF NOT EXISTS app_state(key TEXT PRIMARY KEY,value TEXT)");
  $p->exec("CREATE TABLE IF NOT EXISTS project_members(project_id INTEGER NOT NULL,username TEXT NOT NULL,role TEXT NOT NULL DEFAULT 'member',status TEXT NOT NULL DEFAULT 'invited',invited_by TEXT,created_at TEXT NOT NULL,updated_at TEXT NOT NULL,PRIMARY KEY(project_id,username))");
  // External-service OAuth tokens are per login user: one row per
  // (username, service). Tokens are stored encrypted (AES-256-GCM) and
  // are never returned by any API or written to logs/audit.
  $p->exec("CREATE TABLE IF NOT EXISTS vibe_sessions(id INTEGER PRIMARY KEY AUTOINCREMENT,username TEXT NOT NULL,project_id INTEGER,repo TEXT NOT NULL DEFAULT '',prompt TEXT NOT NULL,mode TEXT NOT NULL DEFAULT 'auto',dangerous INTEGER NOT NULL DEFAULT 0,stage TEXT NOT NULL DEFAULT 'plan',plan_chat_id INTEGER,build_chat_id INTEGER,apply_chat_id INTEGER,created_at TEXT NOT NULL,updated_at TEXT NOT NULL)");
  $p->exec("CREATE TABLE IF NOT EXISTS voice_generations(id INTEGER PRIMARY KEY AUTOINCREMENT,username TEXT NOT NULL,preset TEXT NOT NULL DEFAULT '',custom TEXT NOT NULL DEFAULT '',speed REAL NOT NULL DEFAULT 1,text TEXT NOT NULL,file TEXT NOT NULL,size INTEGER NOT NULL DEFAULT 0,created_at TEXT NOT NULL)");
  sched_ensure_table($p);
  // Wiki correction proposals + version history (operator-only, approval
  // required before any knowledge change is applied; see wiki APIs).
  $p->exec("CREATE TABLE IF NOT EXISTS wiki_proposals(id INTEGER PRIMARY KEY AUTOINCREMENT,file TEXT NOT NULL,kind TEXT NOT NULL,conclusion TEXT NOT NULL,reason TEXT NOT NULL,scope TEXT NOT NULL DEFAULT '',aliases TEXT NOT NULL DEFAULT '',state TEXT NOT NULL DEFAULT '有効',successor TEXT NOT NULL DEFAULT '',source TEXT NOT NULL DEFAULT '',base_hash TEXT NOT NULL,status TEXT NOT NULL DEFAULT 'pending',decision_id TEXT NOT NULL DEFAULT '',applied_hash TEXT NOT NULL DEFAULT '',created_by TEXT NOT NULL,created_at TEXT NOT NULL,decided_by TEXT NOT NULL DEFAULT '',decided_at TEXT NOT NULL DEFAULT '')");
  $p->exec("CREATE TABLE IF NOT EXISTS wiki_history(id INTEGER PRIMARY KEY AUTOINCREMENT,file TEXT NOT NULL,action TEXT NOT NULL,proposal_id INTEGER,backup TEXT NOT NULL DEFAULT '',before_hash TEXT NOT NULL DEFAULT '',after_hash TEXT NOT NULL DEFAULT '',actor TEXT NOT NULL,reason TEXT NOT NULL DEFAULT '',created_at TEXT NOT NULL)");
  $p->exec("CREATE TABLE IF NOT EXISTS external_tokens(username TEXT NOT NULL,service TEXT NOT NULL,access_token_enc TEXT,refresh_token_enc TEXT,scope TEXT,expires_at TEXT,mock INTEGER NOT NULL DEFAULT 0,connected_at TEXT NOT NULL,updated_at TEXT NOT NULL,PRIMARY KEY(username,service))");
  $pcSt=$p->prepare("PRAGMA table_info(projects)"); $pcSt->execute(); $pcols=array_column($pcSt->fetchAll(PDO::FETCH_ASSOC),'name'); $pcSt->closeCursor(); /* pragmaWdbCursorFix: the schema read must release its cursor explicitly before the ALTER TABLE writes that follow, not rely on the anonymous query() statement being destroyed */
  if(!in_array('pinned',$pcols,true)) $p->exec("ALTER TABLE projects ADD COLUMN pinned INTEGER NOT NULL DEFAULT 0");
  if(!in_array('kind',$pcols,true)) $p->exec("ALTER TABLE projects ADD COLUMN kind TEXT NOT NULL DEFAULT ''");
  $ccSt=$p->prepare("PRAGMA table_info(chat)"); $ccSt->execute(); $cols=array_column($ccSt->fetchAll(PDO::FETCH_ASSOC),'name'); $ccSt->closeCursor(); /* pragmaWdbCursorFix */
  if(!in_array('attachments',$cols,true)) $p->exec("ALTER TABLE chat ADD COLUMN attachments TEXT");
  foreach(['context'=>'TEXT','state'=>'TEXT','mode'=>'TEXT','viewpoints'=>'TEXT','rounds'=>'INTEGER','task_ids'=>'TEXT','answer'=>'TEXT','error_text'=>'TEXT','images'=>'TEXT','project_id'=>'INTEGER','username'=>'TEXT','target_lang'=>'TEXT'] as $col=>$type)
    if(!in_array($col,$cols,true)) $p->exec("ALTER TABLE chat ADD COLUMN $col $type");
  // Preset project: translation-only channel, always present in the sidebar.
  // Dedupe (concurrent first opens could seed twice), then a partial unique
  // index keeps exactly one; chats of duplicates move to the keeper.
  $tdSt=$p->prepare("SELECT /*translateDedupeLimit*/ id FROM projects WHERE kind='translate' ORDER BY id LIMIT 100"); $tdSt->execute(); $tr=$tdSt->fetchAll(PDO::FETCH_COLUMN); $tdSt->closeCursor(); /* translateDedupeCursorFix: the dedupe read must release its cursor explicitly before the UPDATE/DELETE writes that follow */
  $tr=array_values(array_filter(array_map(fn($v)=>inum($v,-1),$tr),fn($v)=>$v>0)); // translateDedupeIdStrict
  if(count($tr)>1){ $keep=$tr[0]; // translateDedupeIdStrict
    foreach(array_slice($tr,1) as $dup){ if($dup===$keep) continue;
      $p->prepare("UPDATE chat SET project_id=? WHERE project_id=?")->execute([$keep,$dup]);
      $p->prepare("DELETE FROM projects WHERE id=?")->execute([$dup]);
      $p->prepare("DELETE FROM app_state WHERE key='current_project_id' AND value=?")->execute([sstr($dup) /* stringIdStrict */]); } }
  try{ $p->exec("CREATE UNIQUE INDEX IF NOT EXISTS projects_translate_unique ON projects(kind) WHERE kind='translate'"); }catch(Throwable $e){ error_log('magi translate index error class='.get_class($e)); } /* phpSilentCatchLog */
  $trSt=$p->prepare("SELECT 1 FROM projects WHERE kind='translate'"); $trSt->execute(); $trExists=$trSt->fetchColumn(); $trSt->closeCursor(); /* translateExistsCursorFix: the preset existence check must release its cursor explicitly, not rely on the anonymous query() statement being destroyed */
  if(!$trExists)
    $p->exec("INSERT OR IGNORE INTO projects(name,created_at,pinned,kind) VALUES('翻訳',datetime('now','+9 hours'),1,'translate')");
  // Kaori instruction channel (MAGI decision 2026-12-15): the queue tables
  // live in this DB but every state transition goes through the dedicated
  // kaori-queue command; the audit table is append-only by trigger.
  // Keep these definitions identical to PHP/app/kaori-queue.php.
  $p->exec("CREATE TABLE IF NOT EXISTS kaori_instructions(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id INTEGER NOT NULL UNIQUE,accept_key TEXT NOT NULL UNIQUE,username TEXT NOT NULL,body TEXT NOT NULL,body_hash TEXT NOT NULL,state TEXT NOT NULL DEFAULT 'received',generation INTEGER NOT NULL DEFAULT 0,execution_id TEXT,lease_until INTEGER NOT NULL DEFAULT 0,attempts INTEGER NOT NULL DEFAULT 0,result TEXT,error_text TEXT,reflect_state TEXT NOT NULL DEFAULT 'pending',reflect_error TEXT,created_epoch INTEGER NOT NULL,start_deadline_epoch INTEGER NOT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL)");
  $p->exec("CREATE TABLE IF NOT EXISTS kaori_audit(id INTEGER PRIMARY KEY AUTOINCREMENT,instruction_id INTEGER,operation_id TEXT,execution_id TEXT,approval_id TEXT,actor TEXT NOT NULL,event TEXT NOT NULL,detail TEXT,created_at TEXT NOT NULL)");
  $p->exec("CREATE TRIGGER IF NOT EXISTS kaori_audit_no_update BEFORE UPDATE ON kaori_audit BEGIN SELECT RAISE(ABORT,'kaori_audit is append-only'); END");
  $p->exec("CREATE TRIGGER IF NOT EXISTS kaori_audit_no_delete BEFORE DELETE ON kaori_audit BEGIN SELECT RAISE(ABORT,'kaori_audit is append-only'); END");
  $p->exec("CREATE TABLE IF NOT EXISTS kaori_approvals(id TEXT PRIMARY KEY,instruction_id INTEGER NOT NULL,op_type TEXT NOT NULL,target TEXT NOT NULL,content_hash TEXT NOT NULL,issued_by TEXT NOT NULL,issued_epoch INTEGER NOT NULL,expires_epoch INTEGER NOT NULL,consumed_epoch INTEGER,revoked INTEGER NOT NULL DEFAULT 0)");
  $p->exec("CREATE TABLE IF NOT EXISTS kaori_meta(key TEXT PRIMARY KEY,value TEXT)");
  // Preset project: Mori-only instruction channel to Kaori, always present
  // for the operator and invisible to every other account (projects_state).
  $kdSt=$p->prepare("SELECT id FROM projects WHERE kind='kaori' ORDER BY id LIMIT 100"); $kdSt->execute(); $kd=$kdSt->fetchAll(PDO::FETCH_COLUMN); $kdSt->closeCursor(); /* kaoriDedupeCursorFix: same explicit cursor release as the translate dedupe */
  $kd=array_values(array_filter(array_map(fn($v)=>inum($v,-1),$kd),fn($v)=>$v>0));
  if(count($kd)>1){ $keep=$kd[0];
    foreach(array_slice($kd,1) as $dup){ if($dup===$keep) continue;
      $p->prepare("UPDATE chat SET project_id=? WHERE project_id=?")->execute([$keep,$dup]);
      $p->prepare("DELETE FROM projects WHERE id=?")->execute([$dup]);
      $p->prepare("DELETE FROM app_state WHERE key='current_project_id' AND value=?")->execute([sstr($dup) /* stringIdStrict */]); } }
  try{ $p->exec("CREATE UNIQUE INDEX IF NOT EXISTS projects_kaori_unique ON projects(kind) WHERE kind='kaori'"); }catch(Throwable $e){ error_log('magi kaori index error class='.get_class($e)); } /* phpSilentCatchLog */
  $kaSt=$p->prepare("SELECT 1 FROM projects WHERE kind='kaori'"); $kaSt->execute(); $kaExists=$kaSt->fetchColumn(); $kaSt->closeCursor(); /* kaoriExistsCursorFix */
  if(!$kaExists)
    $p->exec("INSERT OR IGNORE INTO projects(name,created_at,pinned,kind) VALUES('香里',datetime('now','+9 hours'),1,'kaori')");
  // Shiori channel (Mori instruction 2026-12-15): a Mori-only preset whose
  // posts are answered by the local LLM through the daemon 'local' slot
  // (closed tasks). State transitions belong to PHP/app/shiori-worker.php;
  // the audit table is append-only by trigger. Keep these definitions
  // identical to PHP/app/shiori-worker.php.
  $p->exec("CREATE TABLE IF NOT EXISTS shiori_instructions(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id INTEGER NOT NULL UNIQUE,accept_key TEXT NOT NULL UNIQUE,username TEXT NOT NULL,body TEXT NOT NULL,body_hash TEXT NOT NULL,state TEXT NOT NULL DEFAULT 'received',generation INTEGER NOT NULL DEFAULT 0,execution_id TEXT,lease_until INTEGER NOT NULL DEFAULT 0,attempts INTEGER NOT NULL DEFAULT 0,task_id INTEGER,result TEXT,error_text TEXT,reflect_state TEXT NOT NULL DEFAULT 'pending',reflect_error TEXT,created_epoch INTEGER NOT NULL,start_deadline_epoch INTEGER NOT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL)");
  $p->exec("CREATE TABLE IF NOT EXISTS shiori_audit(id INTEGER PRIMARY KEY AUTOINCREMENT,instruction_id INTEGER,operation_id TEXT,execution_id TEXT,approval_id TEXT,actor TEXT NOT NULL,event TEXT NOT NULL,detail TEXT,created_at TEXT NOT NULL)");
  $p->exec("CREATE TRIGGER IF NOT EXISTS shiori_audit_no_update BEFORE UPDATE ON shiori_audit BEGIN SELECT RAISE(ABORT,'shiori_audit is append-only'); END");
  $p->exec("CREATE TRIGGER IF NOT EXISTS shiori_audit_no_delete BEFORE DELETE ON shiori_audit BEGIN SELECT RAISE(ABORT,'shiori_audit is append-only'); END");
  $p->exec("CREATE TABLE IF NOT EXISTS shiori_meta(key TEXT PRIMARY KEY,value TEXT)");
  // Preset project: Mori-only channel to the local-LLM secretary, always
  // present for the operator and invisible to every other account.
  $sdSt=$p->prepare("SELECT id FROM projects WHERE kind='shiori' ORDER BY id LIMIT 100"); $sdSt->execute(); $sd=$sdSt->fetchAll(PDO::FETCH_COLUMN); $sdSt->closeCursor(); /* shioriDedupeCursorFix */
  $sd=array_values(array_filter(array_map(fn($v)=>inum($v,-1),$sd),fn($v)=>$v>0));
  if(count($sd)>1){ $keep=$sd[0];
    foreach(array_slice($sd,1) as $dup){ if($dup===$keep) continue;
      $p->prepare("UPDATE chat SET project_id=? WHERE project_id=?")->execute([$keep,$dup]);
      $p->prepare("DELETE FROM projects WHERE id=?")->execute([$dup]);
      $p->prepare("DELETE FROM app_state WHERE key='current_project_id' AND value=?")->execute([sstr($dup) /* stringIdStrict */]); } }
  try{ $p->exec("CREATE UNIQUE INDEX IF NOT EXISTS projects_shiori_unique ON projects(kind) WHERE kind='shiori'"); }catch(Throwable $e){ error_log('magi shiori index error class='.get_class($e)); } /* phpSilentCatchLog */
  $shSt=$p->prepare("SELECT 1 FROM projects WHERE kind='shiori'"); $shSt->execute(); $shExists=$shSt->fetchColumn(); $shSt->closeCursor(); /* shioriExistsCursorFix */
  if(!$shExists)
    $p->exec("INSERT OR IGNORE INTO projects(name,created_at,pinned,kind) VALUES('栞',datetime('now','+9 hours'),1,'shiori')");
  // Temporary (project-less) chats belong to their author account only;
  // pre-existing rows go to the configured account.
  $chatOwner=sstr(cfg()['username']??'magi'); if($chatOwner==='') $chatOwner='magi';
  $p->prepare("UPDATE chat SET username=? WHERE username IS NULL OR username=''")->execute([$chatOwner]);
  // Access control: projects predating membership get the configured
  // account as owner so existing work stays accessible to its operator.
  $owner=sstr(cfg()['username']??'magi'); if($owner==='') $owner='magi';
  $orSt=$p->prepare("SELECT COUNT(*) FROM projects WHERE id NOT IN (SELECT project_id FROM project_members)"); $orSt->execute(); $orphanCount=inum($orSt->fetchColumn()) /* countFetchStrict */; $orSt->closeCursor(); /* orphanCountCursorFix: the membership backfill check must release its cursor explicitly, not rely on the anonymous query() statement being destroyed */
  if($orphanCount>0)
    $p->prepare("INSERT OR IGNORE INTO project_members(project_id,username,role,status,invited_by,created_at,updated_at) SELECT id,?,'owner','member',?,datetime('now','+9 hours'),datetime('now','+9 hours') FROM projects WHERE id NOT IN (SELECT project_id FROM project_members)")->execute([$owner,$owner]);
  return $p; }
function session_user(): string { return sstr($_SESSION['user']??''); }
// Operator = the configured account. Operator-only APIs (audit log, raw
// task queue, enqueue/cancel, forced reload) must not be reachable by
// invited project accounts: audit details and task prompts/results span
// every project and account.
function is_operator(): bool { $u=session_user();
  return $u!=='' && $u===sstr(cfg()['username']??'magi'); }
// Per-user pending-chat cap: chat/vibe/inpaint submissions were unbounded,
// so one account could flood the queue and burn credits. 30 in-flight
// chats is far above normal parallel use (9 workers).
function shared_settings_forbidden(int $pid): bool {
  return !is_operator() && ($pid===0 || project_is_preset_kind(project_kind(wdb(),$pid))); }
function pending_chat_limit_reached(): bool {
  try{ $st=wdb()->prepare("SELECT COUNT(*) FROM chat WHERE username=? AND state IN ('pending','discussing','integrating') AND (project_id IS NULL OR project_id NOT IN (SELECT id FROM projects WHERE kind IN ('kaori','shiori'))) /* kaoriPendingCapExempt: Kaori instructions wait on Kaori, not on the workers, so they must not consume the worker pending caps */");
    $st->execute([session_user()]); $c=inum($st->fetchColumn()) /* countFetchStrict */; $st->closeCursor();
    return $c>=30; }catch(Throwable $e){ error_log('magi pending chat count error class='.get_class($e)); return false; } } /* phpSilentCatchLog */
// Shared asset library disk bound: 20MB/file alone is unbounded in total.
// Existing hashes may always be re-saved/re-uploaded (dedupe).
function asset_library_full(string $hash): bool {
  try{ $db=wdb();
    $st=$db->prepare("SELECT 1 FROM assets WHERE hash=?"); $st->execute([$hash]);
    if($st->fetchColumn()) return false; $st->closeCursor();
    $acSt=$db->prepare("SELECT COUNT(*) FROM assets"); $acSt->execute(); $ac=inum($acSt->fetchColumn()) /* countFetchStrict */; $acSt->closeCursor(); /* assetCountCursorFix: the library cap check must release its cursor explicitly, not rely on the anonymous query() statement being destroyed */
    $alfFull=$ac>=2000; if($alfFull) error_log('magi asset library full count='.$ac); /* assetLibraryFullTraceLog */
    return $alfFull;
  }catch(Throwable $e){ error_log('magi asset library count error class='.get_class($e)); return false; } } /* phpSilentCatchLog */
function project_membership(PDO $db,int $id,?string $user=null): ?array {
  $user=$user??session_user(); if($user==='') return null;
  $st=$db->prepare("SELECT substr(username,1,100) AS username,substr(role,1,32) AS role,substr(status,1,32) AS status,substr(invited_by,1,100) AS invited_by,substr(created_at,1,32) AS created_at,substr(updated_at,1,32) AS updated_at FROM project_members WHERE project_id=? AND username=?"); /* membershipRowBounded: tampered member fields must not load unbounded */
  $st->execute([$id,$user]); $r=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); return $r?:null; }
function project_kind(PDO $db,int $id): ?string { $st=$db->prepare("SELECT substr(kind,1,32) FROM projects WHERE id=?"); $st->execute([$id]); $k=$st->fetchColumn(); $st->closeCursor(); return $k===false?null:sstr($k); } /* projectKindBounded */
// Usable = member (invited must accept first); preset translate is open to any signed-in account.
function project_is_preset_kind(?string $k): bool { return $k==='translate'||$k==='kaori'||$k==='shiori'; } /* presetKinds: all built-in presets share the change protections */
function project_can_use(PDO $db,int $id,?string $user=null): bool {
  $u=$user??session_user();
  $pk0=project_kind($db,$id); if($pk0==='kaori'||$pk0==='shiori') return $u!=='' && $u===sstr(cfg()['username']??'magi'); /* presetOperatorOnly: the Kaori and Shiori channels are Mori-only, enforced server-side (the client secret is never an identity) */
  if(project_kind($db,$id)==='translate') return $u!=='';
  $m=project_membership($db,$id,$user); return $m!==null && $m['status']==='member'; }
function require_project_access(?int $pid): void {
  // Explicit project_id/pid parameters must not bypass membership:
  // chat/settings/movie endpoints previously trusted any id, so an
  // invited account could read/post into projects it never joined.
  if($pid===null||$pid===0) return;
  if(!project_can_use(wdb(),$pid)) json_out(['error'=>'指定プロジェクトへのアクセス権がありません（参加していないか招待未承認）','error_code'=>'not_member'],403) /* phpProjectNotMemberReason */; }
function image_can_access(string $id): bool {
  // Chat images were fetchable by any signed-in account that knew the
  // (random) id, bypassing project/owner filtering in chat/history.
  // Operator keeps full access; others need a referencing chat they own
  // or whose (non-translate) project they belong to.
  if(is_operator()) return true;
  $me=session_user(); if($me==='') return false;
  try{ $db=wdb();
    // imageAccessScan
    $st=$db->prepare("SELECT substr(username,1,100) AS username,project_id,substr(images,1,20000) AS images FROM chat WHERE instr(images,?)>0 ORDER BY id DESC LIMIT 200"); /* imageAccessRowBounded */
    $st->execute([$id]); $iaRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* imageAccessCursorFix: the access-scan read must release its cursor explicitly before the per-row project reads that follow */
    foreach($iaRows as $row){
      $imgs=json_decode(sstr($row['images']??''),true); if(!is_array($imgs)){ if(trim(sstr($row['images']??''))!==''&&json_last_error()!==JSON_ERROR_NONE) error_log('magi image access images parse error'); /* phpImageAccessParseLog: corrupt images JSON in an access check must leave a trace */ continue; } /* imageAccessRowBounded */
      $hit=false; foreach($imgs as $im) if(is_array($im)&&sstr($im['id']??'')===$id) $hit=true;
      if(!$hit) continue;
      if(sstr($row['username']??'')===$me) return true;
      $pid=$row['project_id']===null?0:max(0,inum($row['project_id'],-1)); /* imageAccessPidStrict: tampered '1.9' must not grant project 1 access */
      if($pid>0 && project_kind($db,$pid)!=='translate' && project_can_use($db,$pid)) return true;
    }
  }catch(Throwable $e){ error_log('magi image access check error class='.get_class($e)); } /* phpSilentCatchLog2 */
  return false; }
function current_project_key(): string { $u=session_user(); return $u===''?'current_project_id':'current_project_id:'.$u; }
function get_current_project_raw(PDO $db) {
  $st=$db->prepare("SELECT substr(value,1,32) FROM app_state WHERE key=?"); /* appStateValueBounded */ $st->execute([current_project_key()]); $v=$st->fetchColumn(); $st->closeCursor(); /* appStateCursorFix: both reads in this helper must release their cursors explicitly */
  if($v===false && session_user()!=='' && session_user()===sstr(cfg()['username']??'magi')){
    $fbSt=$db->prepare("SELECT substr(value,1,32) FROM app_state WHERE key='current_project_id'"); /* appStateValueBounded */ $fbSt->execute(); $v=$fbSt->fetchColumn(); $fbSt->closeCursor(); } /* appStateCursorFix */
  return $v; }
function set_current_project(PDO $db,?int $id): void {
  $keys=[current_project_key()];
  if(session_user()!=='' && session_user()===sstr(cfg()['username']??'magi')) $keys[]='current_project_id';
  foreach(array_unique($keys) as $k){
    if($id===null) $db->prepare("DELETE FROM app_state WHERE key=?")->execute([$k]);
    else $db->prepare("INSERT INTO app_state(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value")->execute([$k,sstr($id) /* stringIdStrict */]); } }
function audit(string $a,string $d=''): void { try{ wdb()->prepare("INSERT INTO audit(action,detail,created_at) VALUES(?,?,datetime('now','+9 hours'))")->execute([mb_substr($a,0,64),mb_substr($d,0,500)]); }catch(Throwable $e){ error_log('magi audit error class='.get_class($e)); } } /* phpSilentCatchLog */
function external_services(): array { return ['gmail','calendar','drive','slack','notion','github','zernio','cloudflare']; }
function current_username(): string { return sstr($_SESSION['user']??''); }
function external_token_key(): ?string { global $WEBUI_DATA;
  // Encryption key lives outside the web root, mode 0600, generated once.
  if(is_link($WEBUI_DATA)) return null; /* dataDirLinkSafe72: token key must not be created through a planted data-dir symlink */ if(!is_dir($WEBUI_DATA)) @mkdir($WEBUI_DATA,0770,true); if(is_link($WEBUI_DATA)||!is_dir($WEBUI_DATA)) return null;
  $path=$WEBUI_DATA.'/external-token.key';
  if(is_link($path)||(file_exists($path)&&!is_file($path))) return null; /* lockFifoSafe: FIFO key file would block fopen */
  $h=@fopen($path,'c+'); if(!$h) return null;
  if(is_link($path)||!is_file($path)){ fclose($h); return null; } // tokenKeyWriteVerify lockFifoSafe
  @chmod($path,0600);
  if(!flock($h,LOCK_EX)){ fclose($h); return null; } /* tokenKeyLockSafe: unlocked key generation races and orphans ciphertext */
  rewind($h); $raw=trim(sstr(stream_get_contents($h,128))); // tokenKeyBoundedRead tokenKeyCastSafe
  if(!preg_match('/^[a-f0-9]{64}$/',$raw)){ $raw=bin2hex(random_bytes(32));
    rewind($h); // tokenKeyWriteVerify: never hand out an unpersisted key
    if(!ftruncate($h,0)||fwrite($h,$raw)!==strlen($raw)||!fflush($h)){
      flock($h,LOCK_UN); fclose($h); return null; } }
  flock($h,LOCK_UN); fclose($h); @chmod($path,0600);
  $key=hex2bin($raw); return $key===false?null:$key; }
function external_token_encrypt(string $plain): ?string { $key=external_token_key(); if($key===null) return null;
  $iv=random_bytes(12); $tag='';
  $ct=openssl_encrypt($plain,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag);
  if($ct===false) return null;
  return 'v1:'.base64_encode($iv).'.'.base64_encode($tag).'.'.base64_encode($ct); }
function external_token_decrypt(?string $enc): ?string { if(!$enc) return null;
  $key=external_token_key(); if($key===null) return null;
  if(strpos($enc,'v1:')!==0) return null;
  $parts=explode('.',substr($enc,3)); if(count($parts)!==3) return null;
  [$iv,$tag,$ct]=array_map(fn($x)=>base64_decode($x,true),$parts);
  if($iv===false||$tag===false||$ct===false||strlen($iv)!==12||strlen($tag)!==16||$ct==='') return null;
  $plain=openssl_decrypt($ct,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag);
  return $plain===false?null:$plain; }
function external_state_for(string $username): array { $out=[];
  if($username==='') return $out;
  $st=wdb()->prepare("SELECT /*externalStateLimit*/ substr(service,1,32) AS service,substr(scope,1,200) AS scope,substr(expires_at,1,32) AS expires_at,mock,substr(connected_at,1,32) AS connected_at FROM external_tokens WHERE username=? LIMIT 20"); /* externalStateFieldsStrict */
  $st->execute([$username]); $esRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* externalStateCursorFix: the external-state read must release its cursor explicitly before the state assembly that follows */
  foreach($esRows as $r){
    if(!in_array($r['service'],external_services(),true)) continue;
    // Status only: token material never leaves the server.
    $out[$r['service']]=['connected'=>true,'mock'=>inum($r['mock'],-1)===1 /* boolFlagStrict */,
      'scope'=>sstr($r['scope']??''),'expires_at'=>sstr($r['expires_at']??''),'connected_at'=>sstr($r['connected_at']??'')]; } /* externalStateFieldsStrict */
  return $out; }
function external_connect_mock(string $username,string $service): bool {
  // Mock stage: a random placeholder token, encrypted at rest, so the
  // per-user storage/switching structure is real before OAuth is wired.
  // The placeholder value is never displayed, returned, or logged.
  $enc=external_token_encrypt('mock-'.bin2hex(random_bytes(24)));
  if($enc===null) return false;
  $st=wdb()->prepare("INSERT INTO external_tokens(username,service,access_token_enc,refresh_token_enc,scope,expires_at,mock,connected_at,updated_at) VALUES(?,?,?,NULL,NULL,NULL,1,datetime('now','+9 hours'),datetime('now','+9 hours')) ON CONFLICT(username,service) DO UPDATE SET access_token_enc=excluded.access_token_enc,refresh_token_enc=NULL,scope=NULL,expires_at=NULL,mock=1,connected_at=excluded.connected_at,updated_at=excluded.updated_at WHERE external_tokens.mock=1");
  $st->execute([$username,$service,$enc]);
  if($st->rowCount()===0) return false;
  audit('external.connect',$service);
  return true; }
function external_disconnect(string $username,string $service): void {
  wdb()->prepare("DELETE FROM external_tokens WHERE username=? AND service=?")->execute([$username,$service]);
  audit('external.disconnect',$service); }
function external_token_for(string $username,string $service): ?string {
  // Server-side use only (future API calls as that user). No API route
  // exposes this; callers must not log or return the value.
  $st=wdb()->prepare("SELECT substr(access_token_enc,1,16384) FROM external_tokens WHERE username=? AND service=?"); /* externalTokenEncBounded */
  $st->execute([$username,$service]);
  $enc=$st->fetchColumn(); $st->closeCursor(); /* externalTokenCursorFix: the token read must release its cursor explicitly before decryption */ return $enc===false?null:external_token_decrypt(sstr($enc)); /* externalTokenEncBounded */ }
function projects_state(): array { $db=wdb(); $me=session_user();
  $psSt=$db->prepare("SELECT /*projectsListLimit*/ id,substr(name,1,200) AS name,substr(created_at,1,32) AS created_at,pinned,substr(kind,1,32) AS kind FROM projects ORDER BY (kind='translate') DESC,(kind='kaori') DESC,(kind='shiori') DESC,pinned DESC,id LIMIT 500"); $psSt->execute(); $allRows=$psSt->fetchAll(PDO::FETCH_ASSOC); $psSt->closeCursor(); /* projectsStateListCursorFix: the projects list read must release its cursor explicitly like the other list reads */ /* projectsStateFieldsStrict: tampered name/kind/created_at must not return unbounded */
  $allIds=[]; foreach($allRows as $r){ $aid=inum($r['id'],-1); if($aid>0) $allIds[$aid]=true; } /* projectsStateIdStrict */
  $membersBy=[];
  $pmSt=$db->prepare("SELECT /*projectsMembersLimit*/ project_id,substr(username,1,100) AS username,substr(role,1,32) AS role,substr(status,1,32) AS status,substr(invited_by,1,100) AS invited_by FROM project_members WHERE status IN ('member','invited') ORDER BY (role='owner') DESC,created_at,username LIMIT 20000"); $pmSt->execute(); $memberRows=$pmSt->fetchAll(PDO::FETCH_ASSOC); $pmSt->closeCursor(); /* projectsStateMembersCursorFix: the members list read must release its cursor explicitly like the other list reads */
  foreach($memberRows as $m){ /* membersByLoopBraces */
    $mpid=inum($m['project_id'],-1); if($mpid>0) $membersBy[$mpid][]= /* projectsStateIdStrict projectsStateFieldsStrict */['username'=>sstr($m['username']),'role'=>sstr($m['role']),'status'=>sstr($m['status']),'invited_by'=>sstr($m['invited_by']??'')]; }
  $rows=[];
  foreach($allRows as $r){ $r['id']=inum($r['id'],-1); if($r['id']<=0) continue; $r['pinned']=max(0,inum($r['pinned']??0,0)); /* projectsStateIdStrict */ $r['name']=sstr($r['name']??''); $r['created_at']=sstr($r['created_at']??''); $r['kind']=sstr($r['kind']??''); $r['chats']=[]; $r['running']=0; /* projectsStateFieldsStrict */
    $r['members']=$membersBy[$r['id']]??[]; $r['my_role']=''; $r['my_status']='';
    foreach($r['members'] as $m) if($m['username']===$me){ $r['my_role']=$m['role']; $r['my_status']=$m['status']; }
    $r['preset']=project_is_preset_kind($r['kind']); /* kaoriPresetFlag: clients key preset protections off this flag, never the kind name */
    // personaAccent: neutral color-name fields so the client can tint the
    // Mori-only preset rows; the rows themselves are filtered out for
    // non-operators below, and no persona kind name ships in JS/CSS.
    if($r['kind']==='kaori') $r['accent']='ai';
    if($r['kind']==='shiori'){ $r['accent']='enji'; $r['route']=chat_settings()['persona_model']; }
    // kaoriHidden: the Kaori channel's existence, history and counts are
    // Mori-only information; other accounts must not learn any of it.
    if($r['kind']==='kaori' && !is_operator()) continue;
    // shioriHidden: same non-disclosure as the Kaori channel.
    if($r['kind']==='shiori' && !is_operator()) continue;
    if($r['kind']==='translate' && $r['my_status']===''){ $r['my_role']='member'; $r['my_status']='member'; }
    // translateMembersHidden: preset membership rows are not other accounts' business
    if($r['kind']==='translate' && !is_operator()) $r['members']=[];
    // invitedMembersFiltered: before accepting, the full roster (and who
    // else was invited) is not the invitee's business either.
    if($r['my_status']==='invited'){
      $inviter=''; foreach($r['members'] as $m) if($m['username']===$me) $inviter=sstr($m['invited_by']??''); /* childHistoryCastSafe */
      $r['members']=array_values(array_filter($r['members'],
        fn($m)=>$m['username']===$me||($inviter!==''&&$m['username']===$inviter))); }
    // Access control: only projects I belong to (or am invited to) are listed.
    if($r['kind']!=='translate' && !in_array($r['my_status'],['member','invited'],true)) continue;
    if($r['my_status']==='invited'){ $r['chats']=[]; $r['running']=0; }
    $rows[]=$r; }
  $byId=[]; foreach($rows as $i=>$r) $byId[$r['id']]=$i;
  // Chat history is always persisted in webui.sqlite3 (chat.project_id);
  // the sidebar shows it nested under each project (newest first, cap 20).
  $tempChats=[]; $tempRunning=0;
  // Per-project window (not a global LIMIT) so one busy project cannot
  // crowd out other project / temporary history or running counts.
  // translateWindow: translate history is per account, window included
  // childHistorySubstr: sidebar title needs only the message head
  $pcSt=$db->prepare("SELECT id,message,created_at,state,project_id,username FROM (SELECT id,substr(message,1,500) message,substr(created_at,1,32) created_at,substr(state,1,32) state,project_id,substr(username,1,100) username,ROW_NUMBER() /* childChatFieldsStrict */ OVER (PARTITION BY CASE WHEN project_id IN (SELECT id FROM projects WHERE kind='translate') THEN 't'||COALESCE(username,'') WHEN project_id IN (SELECT id FROM projects) THEN 'p'||project_id ELSE 'u'||COALESCE(username,'') END ORDER BY id DESC) rn FROM chat) WHERE rn<=20 ORDER BY id DESC"); $pcSt->execute(); $chats=$pcSt->fetchAll(PDO::FETCH_ASSOC); $pcSt->closeCursor(); /* projectsStateChatsCursorFix: the child-history read must release its cursor explicitly like the other list reads */
  foreach($chats as $c){
    $pid=$c['project_id']===null?null:inum($c['project_id'],-1); if($pid!==null&&$pid<0)$pid=null; /* childHistoryPidStrict */
    if($pid!==null && !isset($byId[$pid])){ if(isset($allIds[$pid])) continue; $pid=null; }
    if($pid!==null && ($rows[$byId[$pid]]['my_status']??'')==='invited') continue;
    // translateOwnOnly: the preset is usable by everyone, but each
    // account's translation history is its own.
    if($pid!==null && ($rows[$byId[$pid]]['kind']??'')==='translate'
      && sstr($c['username']??'')!==$me /* childHistoryCastSafe */) continue;
    if($pid===null && sstr($c['username']??'')!==$me /* childHistoryCastSafe */) continue;
    $list=&$tempChats; if($pid!==null) $list=&$rows[$byId[$pid]]['chats'];
    $parts=preg_split('/\R/u',sstr($c['message']??'')); $first=trim(sstr($parts[0]??sstr($c['message']??''))); /* childHistoryCastSafe */
    $list[]=['id'=>max(0,inum($c['id'],0)), /* projectsStateIdStrict childChatFieldsStrict */'title'=>mb_substr($first,0,80),'created_at'=>sstr($c['created_at']??''),'state'=>sstr($c['state']??'')];
    unset($list);
  }
  $rcSt=$db->prepare("SELECT /*runningCountsLimit*/ project_id,substr(username,1,100) AS username,COUNT(*) c FROM chat /* runningCountsUserBounded */ WHERE state IN ('pending','discussing','integrating') GROUP BY project_id,username LIMIT 20000"); $rcSt->execute(); $rcRows=$rcSt->fetchAll(PDO::FETCH_ASSOC); $rcSt->closeCursor(); /* projectsStateRunningCursorFix: the running-counts read must release its cursor explicitly like the other list reads */
  foreach($rcRows as $rc){
    $pid=$rc['project_id']===null?null:inum($rc['project_id'],-1); if($pid!==null&&$pid<0)$pid=null; /* childHistoryPidStrict: running counts too */
    if($pid!==null && isset($byId[$pid])){ if(($rows[$byId[$pid]]['my_status']??'')!=='invited'
      && !(($rows[$byId[$pid]]['kind']??'')==='translate' && sstr($rc['username']??'') /* runningCountsUserBounded */!==$me))
      $rows[$byId[$pid]]['running']+=max(0,inum($rc['c'],0)); /* projectsStateIdStrict */ }
    elseif(($pid===null || !isset($allIds[$pid])) && sstr($rc['username']??'') /* runningCountsUserBounded */===$me) $tempRunning+=max(0,inum($rc['c'],0)); /* projectsStateIdStrict */
  }
  $cur=get_current_project_raw($db);
  $cur=(is_int($cur)||(is_string($cur)&&preg_match('/^[0-9]{1,15}$/',trim($cur))))?(int)$cur:null; // projectsStateCurrentStrict
  if($cur!==null&&$cur<=0) $cur=null; // projectsStateCurrentStrict
  if($cur!==null && !in_array($cur,array_column($rows,'id'),true)) $cur=null;
  if($cur!==null && !project_can_use($db,$cur)) $cur=null;
  return ['projects'=>$rows,'current_project_id'=>$cur,'temporary_chats'=>$tempChats,'temporary_running'=>$tempRunning,'username'=>$me]; }
function image_templates_sanitize($v): array { $out=[]; $seen=[];
  if(!is_array($v)) return $out;
  foreach($v as $t){ if(count($out)>=50) break; if(!is_array($t)) continue;
    $id=substr(preg_replace('/[^A-Za-z0-9_-]/','',sstr($t['id']??'')),0,64); if($id===''||isset($seen[$id])) continue; $seen[$id]=true;
    $name=mb_substr(trim(sstr($t['name']??'')),0,40); if($name==='') $name='テンプレート';
    $ratio=sstr($t['ratio']??''); if(!preg_match('/^([0-9]{1,2}):([0-9]{1,2})$/',$ratio,$rm)||inum($rm[1]??null) /* ratioHourStrict */===0||inum($rm[2]??null) /* ratioHourStrict */===0) $ratio='1:1';
    $out[]=['id'=>$id,'name'=>$name,'ratio'=>$ratio,
      'width'=>max(256,min(4096,inum($t['width']??null,1024))),
      'height'=>max(256,min(4096,inum($t['height']??null,1024)))]; }
  return $out; }
function image_touches(): array { return [
  ['id'=>'photo','name'=>'写真','prompt'=>'Photorealistic photography, realistic lighting, lifelike textures, natural color reproduction'],
  ['id'=>'pencil','name'=>'鉛筆スケッチ','prompt'=>'Graphite pencil sketch, monochrome, visible pencil strokes, delicate cross-hatching, textured paper'],
  ['id'=>'manga','name'=>'白黒マンガ','prompt'=>'Japanese black-and-white manga, expressive ink outlines, screentone shading, solid blacks, no text or panels'],
  ['id'=>'anime','name'=>'アニメ塗り','prompt'=>'Japanese 2D anime illustration, clean outlines, flat colors, hard-edged cel shading'],
  ['id'=>'picturebook','name'=>'絵本風（色鉛筆）','prompt'=>"Children's picture book illustration, colored pencil strokes, soft rounded shapes, gentle hand-drawn textures"],
  ['id'=>'watercolor','name'=>'水彩画','prompt'=>'Transparent watercolor painting, translucent washes, soft bleeding edges, visible paper grain'],
  ['id'=>'oil','name'=>'油彩画','prompt'=>'Traditional oil painting, thick impasto, expressive brushstrokes, rich opaque colors, canvas texture'],
  ['id'=>'pastel','name'=>'パステル調（淡色）','prompt'=>'Soft pastel color palette, light muted tones, airy colors, gentle contrast, soft gradients'],
  ['id'=>'flat','name'=>'フラットイラスト','prompt'=>'Flat vector illustration, simplified geometric shapes, solid color fills, no gradients, no texture'],
  ['id'=>'pixel','name'=>'ドット絵','prompt'=>'Retro pixel art, visible pixel grid, limited color palette, crisp pixel edges, no anti-aliasing'],
  ['id'=>'clay3d','name'=>'3Dクレイ風','prompt'=>'Stylized 3D clay render, matte modeling clay, rounded forms, subtle handmade textures, soft lighting']]; }
function image_touches_sanitize($v): array { $out=[]; $seen=[];
  if(!is_array($v)) return $out;
  foreach($v as $t){ if(count($out)>=50) break; if(!is_array($t)) continue;
    $id=substr(preg_replace('/[^A-Za-z0-9_-]/','',sstr($t['id']??'')),0,64); if($id===''||isset($seen[$id])) continue;
    $name=mb_substr(trim(sstr($t['name']??'')),0,40); if($name==='') continue;
    $prompt=mb_substr(trim(sstr($t['prompt']??'')),0,500); if($prompt==='') continue;
    $seen[$id]=true; $out[]=['id'=>$id,'name'=>$name,'prompt'=>$prompt]; }
  return $out; }
function bgm_presets(): array { return [
  ['id'=>'auto','name'=>'おまかせ','prompt'=>'映像の内容と感情に自然に合うBGMを積極的に選定する。歌声のないインストゥルメンタル。'],
  ['id'=>'none','name'=>'BGMなし','prompt'=>'背景音楽を一切使用しない。セリフ・環境音・効果音のみ。'],
  ['id'=>'daily','name'=>'日常','prompt'=>'ジャンル:アコースティックポップ、ムード:穏やかで親しみやすい、テンポ:約100BPM、楽器:アコースティックギターとピアノ。歌声なし。'],
  ['id'=>'healing','name'=>'癒やし','prompt'=>'ジャンル:アンビエント、ムード:安らぎと温かさ、テンポ:約65BPM、楽器:柔らかいピアノとシンセパッド。歌声なし。'],
  ['id'=>'happy','name'=>'楽しい','prompt'=>'ジャンル:ポップ、ムード:明るく軽快、テンポ:約125BPM、楽器:リズミカルなギターとドラム。歌声なし。'],
  ['id'=>'emotional','name'=>'感動','prompt'=>'ジャンル:オーケストラ、ムード:希望と高揚感、テンポ:約80BPM、楽器:ピアノと弦楽器が徐々に壮大になる。歌声なし。'],
  ['id'=>'sad','name'=>'切ない','prompt'=>'ジャンル:ピアノバラード、ムード:哀愁と寂しさ、テンポ:約70BPM、楽器:繊細なピアノと静かな弦楽器。歌声なし。'],
  ['id'=>'tension','name'=>'緊張','prompt'=>'ジャンル:サスペンス、ムード:不安と緊迫、テンポ:約105BPM、楽器:低音弦楽器と規則的なパーカッション。歌声なし。'],
  ['id'=>'action','name'=>'迫力','prompt'=>'ジャンル:シネマティックロック、ムード:疾走感と勇壮さ、テンポ:約145BPM、楽器:力強いエレキギター・ドラム・大太鼓。歌声なし。'],
  ['id'=>'fantasy','name'=>'幻想的','prompt'=>'ジャンル:ファンタジー、ムード:神秘と浮遊感、テンポ:約75BPM、楽器:ハープと幻想的なシンセパッド。歌声なし。'],
  ['id'=>'cool','name'=>'クール','prompt'=>'ジャンル:エレクトロニック、ムード:洗練・都会的、テンポ:約115BPM、楽器:電子音と重低音のベース。歌声なし。'],
  ['id'=>'comical','name'=>'コミカル','prompt'=>'ジャンル:コミカル、ムード:おどけた明るさ、テンポ:約120BPM、楽器:ピチカート弦と木管楽器。歌声なし。'],
  ['id'=>'horror','name'=>'ホラー','prompt'=>'ジャンル:ダークアンビエント、ムード:不気味で恐怖、テンポ:約55BPM、楽器:不協和音と持続する低音ドローン。歌声なし。'],
  ['id'=>'japanese','name'=>'和風','prompt'=>'ジャンル:和風、ムード:和の情緒、テンポ:約85BPM、楽器:箏・尺八・和太鼓。歌声なし。']]; }
function bgm_presets_sanitize($v): array { $out=[]; $seen=[];
  if(!is_array($v)) return $out;
  foreach($v as $t){ if(count($out)>=50) break; if(!is_array($t)) continue;
    $id=substr(preg_replace('/[^A-Za-z0-9_-]/','',sstr($t['id']??'')),0,64); if($id===''||isset($seen[$id])) continue;
    $name=mb_substr(trim(sstr($t['name']??'')),0,40); if($name==='') continue;
    $prompt=mb_substr(trim(sstr($t['prompt']??'')),0,500); if($prompt==='') continue;
    $seen[$id]=true; $out[]=['id'=>$id,'name'=>$name,'prompt'=>$prompt]; }
  return $out; }
function preset_characters(): array { $bust='胸から上のバストショットで描く。顔と上半身が画面内に収まる構図。';
  return [
  ['id'=>'preset-adult-m','face'=>'preset-adult-m.png','name'=>'佐藤 健一（大人・男性）','personality'=>'穏やかで誠実。面倒見が良く、困っている人を放っておけない。少し頑固なところもある。','profile'=>'34歳、会社員。東京在住。趣味は登山とコーヒー。休日は近所のカフェで読書するのが楽しみ。','appearance_preset'=>'成人男性','appearance_custom'=>'日本人、30代の男性。短い黒髪、落ち着いた表情、清潔感のあるシャツとジャケット。'.$bust,'reference_asset'=>'','voice_preset'=>'男性・標準','voice_custom'=>'落ち着いた標準的な男性の声。自然な話速。','acting'=>'同じ顔立ち・髪型・服装を維持する。バストショットを維持する。','memo'=>'プリセット'],
  ['id'=>'preset-adult-f','face'=>'preset-adult-f.png','name'=>'鈴木 美咲（大人・女性）','personality'=>'落ち着いていて芯が強い。周囲への気配りが細やかで、頼られると断れない。','profile'=>'32歳、企画職。横浜在住。趣味はヨガと写真。朝の散歩と季節の花を撮るのが日課。','appearance_preset'=>'成人女性','appearance_custom'=>'日本人、30代の女性。肩までの黒髪、落ち着いた表情、清潔感のあるブラウスとジャケット。'.$bust,'reference_asset'=>'','voice_preset'=>'女性・標準','voice_custom'=>'落ち着いた標準的な女性の声。自然な話速。','acting'=>'同じ顔立ち・髪型・服装を維持する。バストショットを維持する。','memo'=>'プリセット'],
  ['id'=>'preset-young-m','face'=>'preset-young-m.png','name'=>'高橋 翔（ヤング・男性）','personality'=>'明るく前向き。好奇心旺盛で、思い立ったらすぐ行動する。少しおっちょこちょい。','profile'=>'23歳、新社会人。大阪出身、東京で一人暮らし。趣味はフットサルと音楽フェス巡り。','appearance_preset'=>'若い男性','appearance_custom'=>'日本人、20代前半の男性。少し長めの黒髪、爽やかな表情、カジュアルなシャツ。'.$bust,'reference_asset'=>'','voice_preset'=>'男性・爽やか','voice_custom'=>'爽やかで明るい若い男性の声。自然な話速。','acting'=>'同じ顔立ち・髪型・服装を維持する。バストショットを維持する。','memo'=>'プリセット'],
  ['id'=>'preset-young-f','face'=>'preset-young-f.png','name'=>'田中 葵（ヤング・女性）','personality'=>'元気で社交的。笑顔が多く、場を和ませるのが得意。マイペースな一面もある。','profile'=>'22歳、カフェ店員。福岡出身。趣味はイラストとカフェ巡り。将来は自分の店を持つのが夢。','appearance_preset'=>'若い女性','appearance_custom'=>'日本人、20代前半の女性。長い黒髪、明るい表情、カジュアルなブラウス。'.$bust,'reference_asset'=>'','voice_preset'=>'女性・明るい','voice_custom'=>'明るく元気な若い女性の声。自然な話速。','acting'=>'同じ顔立ち・髪型・服装を維持する。バストショットを維持する。','memo'=>'プリセット'],
  ['id'=>'preset-student-m','face'=>'preset-student-m.png','name'=>'伊藤 蓮（学生・男子）','personality'=>'真面目で努力家。少しシャイだが、好きなことにはとことん熱中する。','profile'=>'17歳、高校2年生。サッカー部所属。得意科目は数学。趣味はゲームとプラモデル作り。','appearance_preset'=>'少年','appearance_custom'=>'日本人の男子学生、高校生。短い黒髪、学生服のブレザーとシャツ。'.$bust,'reference_asset'=>'','voice_preset'=>'少年風','voice_custom'=>'少年らしい若い男性の声。自然な話速。','acting'=>'同じ顔立ち・髪型・学生服を維持する。バストショットを維持する。','memo'=>'プリセット'],
  ['id'=>'preset-student-f','face'=>'preset-student-f.png','name'=>'渡辺 結衣（学生・女子）','personality'=>'明るく素直。友達思いで、誰とでもすぐ仲良くなれる。歌うことが大好き。','profile'=>'17歳、高校2年生。吹奏楽部でフルート担当。趣味はカラオケと手芸。将来の夢は保育士。','appearance_preset'=>'少女','appearance_custom'=>'日本人の女子学生、高校生。長い黒髪、学生服のブレザーとシャツ。'.$bust,'reference_asset'=>'','voice_preset'=>'少女風','voice_custom'=>'少女らしい若い女性の声。自然な話速。','acting'=>'同じ顔立ち・髪型・学生服を維持する。バストショットを維持する。','memo'=>'プリセット'],
  ['id'=>'preset-child-m','face'=>'preset-child-m.png','name'=>'山本 颯太（子供・男の子）','personality'=>'元気いっぱいで好奇心旺盛。虫や乗り物が大好きで、よく質問する。','profile'=>'10歳、小学4年生。サッカーと昆虫採集が趣味。将来の夢は電車の運転士。','appearance_preset'=>'少年','appearance_custom'=>'日本人の男の子、小学生。短い黒髪、元気な表情、Tシャツ。'.$bust,'reference_asset'=>'','voice_preset'=>'少年風','voice_custom'=>'子供らしい高い少年の声。元気な話し方。','acting'=>'同じ顔立ち・髪型・服装を維持する。バストショットを維持する。','memo'=>'プリセット'],
  ['id'=>'preset-child-f','face'=>'preset-child-f.png','name'=>'中村 ひまり（子供・女の子）','personality'=>'天真爛漫で優しい。動物が大好きで、お絵描きと歌が得意。','profile'=>'9歳、小学3年生。ピアノを習っている。趣味はお絵描きと公園で遊ぶこと。将来の夢は獣医さん。','appearance_preset'=>'少女','appearance_custom'=>'日本人の女の子、小学生。肩までの黒髪、元気な表情、ワンピース。'.$bust,'reference_asset'=>'','voice_preset'=>'少女風','voice_custom'=>'子供らしい高い少女の声。元気な話し方。','acting'=>'同じ顔立ち・髪型・服装を維持する。バストショットを維持する。','memo'=>'プリセット']]; }
function characters_sanitize($v): array { $out=[]; $seen=[];
  if(!is_array($v)) return $out;
  foreach($v as $c){ if(count($out)>=50) break; if(!is_array($c)) continue;
    $id=substr(preg_replace('/[^A-Za-z0-9_-]/','',sstr($c['id']??'')),0,64); if($id===''||isset($seen[$id])) continue;
    $name=mb_substr(trim(sstr($c['name']??'')),0,40); if($name==='') continue;
    $f=function($k,$n)use($c){return mb_substr(trim(sstr($c[$k]??'')),0,$n);};
    $ap=$f('appearance_preset',40); $ac=$f('appearance_custom',1000);
    if($ac===''&&isset($c['features'])) $ac=mb_substr(trim(sstr($c['features'])),0,1000);
    $hash=preg_replace('/[^a-f0-9]/','',strtolower(sstr($c['reference_asset']??'')));
    $face=basename(sstr($c['face']??'')); if(!preg_match('/^[A-Za-z0-9_-]+\.png$/',$face)) $face=(strpos($id,'preset-')===0?$id.'.png':'');
    $seen[$id]=true; $out[]=['id'=>$id,'face'=>$face,'name'=>$name,'appearance_preset'=>$ap,'appearance_custom'=>$ac,
      'reference_asset'=>strlen($hash)===64?$hash:'','voice_preset'=>$f('voice_preset',40),
      'voice_custom'=>$f('voice_custom',1000),'acting'=>$f('acting',1000),'memo'=>$f('memo',1000),'personality'=>$f('personality',1000),'profile'=>$f('profile',1000),
      /* voicevoxProvider: per-character synthesis provider. 'edge' keeps the
         legacy edge-tts preset flow; 'voicevox' pins a VOICEVOX style id
         (resolved against the live engine, never a hardcoded roster). */
      'voice_provider'=>in_array($c['voice_provider']??'',['edge','voicevox'],true)?$c['voice_provider']:'edge',
      'voicevox_style_id'=>max(0,min(99999,inum($c['voicevox_style_id']??null,0))),
      'voicevox_label'=>mb_substr(trim(sstr($c['voicevox_label']??'')),0,80)]; }
  return $out; }
function voice_sanitize($v): array { $d=['preset'=>'未指定','custom'=>'','speed'=>1.0];
  if(!is_array($v)) return $d;
  $d['preset']=mb_substr(trim(sstr($v['preset']??$d['preset'])),0,40); if($d['preset']==='') $d['preset']='未指定';
  $d['custom']=mb_substr(trim(sstr($v['custom']??'')),0,1000);
  $d['speed']=max(0.5,min(2.0,(is_numeric($v['speed']??null)&&is_finite((float)$v['speed']))?(float)$v['speed']:1.0)); /* numFiniteDefault: 1e999 speed must fall back, not clamp to max */
  return $d; }
// Voice generation (TTS): preset -> neural voice + pitch. Custom text only
// nudges pitch/voice choice by keyword; it is never sent to the TTS engine.
function voice_tts_params(string $preset,string $custom): ?array {
  $map=['佐藤 健一（大人・男性）'=>['ja-JP-KeitaNeural',-10],'鈴木 美咲（大人・女性）'=>['ja-JP-NanamiNeural',-5],
    '高橋 翔（ヤング・男性）'=>['ja-JP-KeitaNeural',10],'田中 葵（ヤング・女性）'=>['ja-JP-NanamiNeural',20],
    '伊藤 蓮（学生・男子）'=>['ja-JP-KeitaNeural',30],'渡辺 結衣（学生・女子）'=>['ja-JP-NanamiNeural',40],
    '山本 颯太（子供・男の子）'=>['ja-JP-KeitaNeural',60],'中村 ひまり（子供・女の子）'=>['ja-JP-NanamiNeural',80],
    '男性・低音'=>['ja-JP-KeitaNeural',-40],'女性・落ち着き'=>['ja-JP-NanamiNeural',-15],
    '中性的'=>['ja-JP-NanamiNeural',-10],'機械音声'=>['ja-JP-KeitaNeural',-60]];
  if($preset==='発話なし') return null;
  if(isset($map[$preset])) return $map[$preset];
  $female=preg_match('/女性|少女|女の子|女声/u',$custom)===1;
  $pitch=0;
  if(preg_match('/子供|少年|少女|幼い/u',$custom)) $pitch+=50;
  if(preg_match('/低音|低い|渋い|落ち着/u',$custom)) $pitch-=30;
  if(preg_match('/高音|高い|明るい|元気/u',$custom)) $pitch+=25;
  return [$female?'ja-JP-NanamiNeural':'ja-JP-KeitaNeural',max(-60,min(100,$pitch))]; }
/* voicevoxProvider: VOICEVOX engine (local Docker, 127.0.0.1:50021).
   Speaker/style candidates are always fetched from the engine so the
   roster follows the installed voices; nothing is hardcoded. */
function voicevox_fetch_speakers(): ?array {
  $ch=curl_init('http://127.0.0.1:50021/speakers');
  if($ch===false){ error_log('magi voicevox speakers error stage=init'); return null; } /* voicevoxStageLog */
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>5]);
  $raw=curl_exec($ch); $httpCode=curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
  if(!is_string($raw)||$httpCode!==200){ error_log('magi voicevox speakers error stage='.(!is_string($raw)?'transport':'http_'.$httpCode)); return null; } /* voicevoxStageLog */
  $j=json_decode($raw,true); if(!is_array($j)){ error_log('magi voicevox speakers error stage=parse'); return null; } /* voicevoxStageLog */
  $out=[];
  foreach($j as $sp){ if(!is_array($sp)) continue;
    $name=mb_substr(trim(sstr($sp['name']??'')),0,60); $uuid=sstr($sp['speaker_uuid']??'');
    if(!is_array($sp['styles']??null)) continue;
    foreach($sp['styles'] as $st){ if(!is_array($st)) continue; $sid=inum($st['id']??null,-1); if($sid<0) continue;
      $out[]=['style_id'=>$sid,'speaker'=>$name,'style'=>mb_substr(trim(sstr($st['name']??'')),0,40),'uuid'=>$uuid]; } }
  return $out; }
function voicevox_audio_query(string $text,int $styleId,float $speed): ?array {
  $url='http://127.0.0.1:50021/audio_query?speaker='.$styleId.'&text='.rawurlencode($text);
  $ch=curl_init($url); if($ch===false){ error_log('magi voicevox audio_query error stage=init'); return null; } /* voicevoxStageLog */
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>20,CURLOPT_POSTFIELDS=>'']);
  $raw=curl_exec($ch); $httpCode=curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
  if(!is_string($raw)||$httpCode!==200){ error_log('magi voicevox audio_query error stage='.(!is_string($raw)?'transport':'http_'.$httpCode)); return null; } /* voicevoxStageLog */
  $q=json_decode($raw,true); if(!is_array($q)){ error_log('magi voicevox audio_query error stage=parse'); return null; } /* voicevoxStageLog */
  $q['speedScale']=max(0.5,min(2.0,$speed));
  return $q; }
function voicevox_synthesis(array $query,int $styleId): ?string {
  $ch=curl_init('http://127.0.0.1:50021/synthesis?speaker='.$styleId);
  if($ch===false){ error_log('magi voicevox synthesis error stage=init'); return null; } /* voicevoxStageLog */
  $payload=json_encode($query,JSON_UNESCAPED_UNICODE);
  if($payload===false){ error_log('magi voicevox synthesis error stage=encode'); return null; } /* voicevoxStageLog */
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>60,
    CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>$payload]);
  $raw=curl_exec($ch); $httpCode=curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
  if(!is_string($raw)||$httpCode!==200||$raw===''){ error_log('magi voicevox synthesis error stage='.(!is_string($raw)?'transport':($httpCode!==200?'http_'.$httpCode:'empty'))); return null; } /* voicevoxStageLog */
  return $raw; }
function story_sanitize($v): array { $d=['preset'=>'おまかせ','cut'=>'自動','cut_count'=>12,'shot'=>'自動','camera'=>'自動','direction'=>'','character_ids'=>[]];
  if(!is_array($v)) return $d;
  foreach(['preset','cut','shot','camera'] as $k){ $sv=mb_substr(trim(sstr($v[$k]??$d[$k])),0,40); if($sv!=='') $d[$k]=$sv; }
  $d['cut_count']=max(1,min(200,inum($v['cut_count']??null,12)));
  $d['direction']=mb_substr(trim(sstr($v['direction']??'')),0,2000);
  if(is_array($v['character_ids']??null)) foreach($v['character_ids'] as $cid){ $cid=preg_replace('/[^A-Za-z0-9_-]/','',sstr($cid)); if($cid!==''&&!in_array($cid,$d['character_ids'],true)) $d['character_ids'][]=$cid; if(count($d['character_ids'])>=10) break; }
  return $d; }
// Settings scope (MAGI debate 2026-12-13, tasks418-423, majority):
// project-following = production conditions; common = operation environment
// and definition libraries (templates/touches/characters/BGM definitions).
function story_cast_filter(array $story,array $characters): array { $story['character_ids']=array_slice(array_values(array_filter($story['character_ids'],fn($cid)=>in_array($cid,array_column($characters,'id'),true))),0,2); return $story; }
function movie_edit_sanitize($v): array {
  $cut=['id'=>'','asset'=>'','duration'=>2.0,'transition'=>'cut','transition_sec'=>0.5,'dialogue'=>'','dialogue_pos'=>'bottom','dialogue_color'=>'#ffffff','dialogue_bg'=>'#000000','dialogue_bg_opacity'=>0.55,'dialogue_size'=>28,'dialogue_font'=>'','dialogue_shadow'=>false,'dialogue_shadow_color'=>'#000000','dialogue_outline'=>false,'dialogue_outline_color'=>'#000000'];
  $d=['title'=>'','aspect'=>'16:9','cuts'=>[],'bgm'=>'','bgm_volume'=>0.4];
  if(!is_array($v)) return $d;
  $d['title']=mb_substr(trim(sstr($v['title']??'')),0,80);
  if(in_array($v['aspect']??'',['16:9','9:16','1:1','4:3','3:4','21:9'],true)) $d['aspect']=$v['aspect'];
  $color=function($x,$def){ $x=strtolower(trim(sstr($x))); return preg_match('/^#[0-9a-f]{6}$/',$x)?$x:$def; };
  $num=function($x,$def,$lo,$hi){ return (is_numeric($x)&&is_finite((float)$x))?max($lo,min($hi,(float)$x)):$def; }; /* numFiniteDefault */
  /* bgmAudioAsset: BGM is an audio asset (sha256 hash) attached to the
     whole movie; keep in sync with magi-movie-lib.php sanitize. */
  $bh=strtolower(trim(sstr($v['bgm']??''))); $d['bgm']=preg_match('/^[a-f0-9]{64}$/',$bh)?$bh:'';
  $d['bgm_volume']=round($num($v['bgm_volume']??null,0.4,0,1),2);
  $seenIds=[];
  if(is_array($v['cuts']??null)) foreach($v['cuts'] as $c){
    if(!is_array($c)) continue; if(count($d['cuts'])>=100) break;
    $n=$cut;
    $n['id']=preg_replace('/[^A-Za-z0-9_-]/','',sstr($c['id']??'')); if($n['id']===''||in_array($n['id'],$seenIds,true)) $n['id']='cut'.(count($d['cuts'])+1); $baseId=$n['id']; $suffix=2; while(in_array($n['id'],$seenIds,true)) $n['id']=$baseId.'-'.($suffix++); $seenIds[]=$n['id'];
    $h=strtolower(trim(sstr($c['asset']??''))); $n['asset']=preg_match('/^[a-f0-9]{64}$/',$h)?$h:'';
    $n['duration']=round($num($c['duration']??null,2.0,0.5,60),1);
    if(in_array($c['transition']??'',['cut','fade','dip-black','dip-white','wipe-left','wipe-right','wipe-up','wipe-down','wipe-diagonal','wipe-center-h','wipe-center-v','wipe-clock','iris-circle','iris-diamond','iris-box','slide-left','slide-right','slide-up','slide-down','zoom-in','zoom-out'],true)) $n['transition']=$c['transition'];
    $n['transition_sec']=round(min($n['duration'],$num($c['transition_sec']??null,0.5,0,3)),1);
    $n['dialogue']=mb_substr(sstr($c['dialogue']??''),0,200);
    if(in_array($c['dialogue_pos']??'',['bottom','top','center','bottom-left','bottom-right','top-left','top-right'],true)) $n['dialogue_pos']=$c['dialogue_pos'];
    $n['dialogue_color']=$color($c['dialogue_color']??'','#ffffff');
    /* dialogueShadowOutline: per-cut subtitle shadow/outline (defaults off
       so existing data renders exactly as before). Offset/blur/width are
       fixed renderer-side in MagiMovie.tsx. */
    $on=function($x){ return $x===true||$x===1||$x==='1'||$x==='true'; };
    $n['dialogue_shadow']=$on($c['dialogue_shadow']??false);
    $n['dialogue_shadow_color']=$color($c['dialogue_shadow_color']??'','#000000');
    $n['dialogue_outline']=$on($c['dialogue_outline']??false);
    $n['dialogue_outline_color']=$color($c['dialogue_outline_color']??'','#000000');
    $n['dialogue_bg']=$color($c['dialogue_bg']??'','#000000');
    $n['dialogue_bg_opacity']=round($num($c['dialogue_bg_opacity']??null,0.55,0,1),2);
    $n['dialogue_size']=inum(round($num($c['dialogue_size']??null,28,12,72))); /* roundCastStrict */
    if(in_array($c['dialogue_font']??null,['','standard','notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'],true)) $n['dialogue_font']=$c['dialogue_font'];
    $d['cuts'][]=$n; }
  return $d; }
function project_setting_keys(): array { return ['chat_viewpoints','chat_rounds','chat_cap','image_template_id','image_touch_id','movie_duration_sec','movie_subtitles','movie_subtitle_font','character_id','bgm_id','story','voice','movie_edit']; }
function common_setting_keys(): array { return ['mode','input_send_mode','persona_model','waitfx_effect','waitfx_interval','font_color','telop_enabled','image_templates','image_touches','characters','bgm_presets']; }
function settings_scope(): array { return ['project'=>project_setting_keys(),'common'=>array_merge(common_setting_keys(),['display']),'user'=>['external']]; }
function current_project_id(): ?int { try{ $cur=get_current_project_raw(wdb());
  if($cur===false) return null;
  // currentProjectIdStrict: no (int) rounding of corrupt stored values
  if(is_int($cur)) $id=$cur;
  elseif(is_string($cur)&&preg_match('/^[0-9]{1,15}$/',trim($cur))) $id=(int)trim($cur);
  else return null;
  if($id<=0) return null;
  return project_can_use(wdb(),$id)?$id:null; }catch(Throwable $e){ error_log('magi current project error class='.get_class($e)); return null; } } /* phpSilentCatchLog2 */
function valid_project_id($v): ?int { if(is_int($v)) $id=$v; elseif(is_string($v)&&preg_match('/^-?[0-9]+$/',trim($v))){ $t=ltrim(trim($v),'-'); $t=ltrim($t,'0'); if($t==='') $t='0'; $max=(string)PHP_INT_MAX; if(strlen($t)>strlen($max)||(strlen($t)===strlen($max)&&strcmp($t,$max)>0)) return null; $id=(int)trim($v); } else return null; if($id===0) return 0; if($id<0) return null;
  try{ $db=wdb(); if(project_kind($db,$id)===null) return null; return project_can_use($db,$id)?$id:null; }catch(Throwable $e){ error_log('magi valid project error class='.get_class($e)); return null; } } /* phpSilentCatchLog2 */
function pick_project_settings(array $eff): array { $out=[]; foreach(project_setting_keys() as $k) if(array_key_exists($k,$eff)) $out[$k]=$eff[$k]; return $out; }
function atomic_write_file(string $path,string $data): bool {
  $dir=dirname($path); if(!is_dir($dir)) return false;
  $tmp=@tempnam($dir,'.tmp-'); if($tmp===false) return false;
  if(dirname($tmp)!==$dir){ @unlink($tmp); return false; } // atomicWriteTempDir
  if(@file_put_contents($tmp,$data)!==strlen($data)){ @unlink($tmp); return false; }
  $perms=is_file($path)?@fileperms($path):false; // atomicWritePermsFallback
  @chmod($tmp,$perms===false?0644:($perms&0777)); // atomicWritePermsFallback
  if(!@rename($tmp,$path)){ @unlink($tmp); return false; }
  return true; }
function json_file_corrupt(string $path): bool { if(is_link($path)) return true; /* boundedJsonLinkSafe */ if(!is_file($path)) return false;
  if(inum(@filesize($path)) /* filesizeStrict */>8388608) return true; // jsonCorruptSizeCap
  $raw=@file_get_contents($path,false,null,0,8388609); // corruptReadCap
  if($raw===false) return true; // jsonCorruptReadFail: unreadable != empty
  if(trim($raw)==='') return false;
  json_decode($raw,true); return json_last_error()!==JSON_ERROR_NONE; }
function settings_store_write(array $store): bool { global $WEBUI_DATA;
  // Never replace a corrupt settings file with defaults: that would erase
  // every project entry. Refuse so the operator can inspect/repair it.
  if(json_file_corrupt($WEBUI_DATA.'/settings.json')){ error_log('magi settings write error stage=corrupt'); return false; } /* phpSettingsWriteStage: generic save-failure responses must have a named stage server-side */
  $json=json_encode($store,JSON_INVALID_UTF8_SUBSTITUTE); if($json===false){ error_log('magi settings write error stage=encode'); return false; } /* phpSettingsWriteStage */
  $swok=atomic_write_file($WEBUI_DATA.'/settings.json',$json); if(!$swok) error_log('magi settings write error stage=write'); /* phpSettingsWriteStage */ return $swok; }
function settings_save_trace(string $api,int $pid,array $beforeEntry,array $afterEntry,array $beforeCommon,array $afterCommon): void { /* settingsSaveChangeTraceLog: a bulk save that silently drops a newer value for a key it never meant to touch (stale tab/session, whole-store rewrite) must at least leave which keys actually changed */
  $chg=[]; foreach($afterEntry as $k=>$v){ if(!array_key_exists($k,$beforeEntry)||json_encode($beforeEntry[$k])!==json_encode($v)) $chg[]='project:'.$k; }
  foreach($beforeEntry as $k=>$v){ if(!array_key_exists($k,$afterEntry)) $chg[]='project:-'.$k; }
  foreach($afterCommon as $k=>$v){ if(!array_key_exists($k,$beforeCommon)||json_encode($beforeCommon[$k])!==json_encode($v)) $chg[]='common:'.$k; }
  foreach($beforeCommon as $k=>$v){ if(!array_key_exists($k,$afterCommon)) $chg[]='common:-'.$k; }
  error_log('magi settings save trace api='.$api.' user='.session_user().' project='.$pid.' changed='.($chg?implode(',',$chg):'(none)')); }
function refs_lock() { global $WEBUI_DATA; $h=lock_open($WEBUI_DATA.'/image-refs.lock'); /* lockFileLinkSafe */
  // refsLockRequired: unlocked continuation races asset caps / refs entries
  if(!$h||!flock($h,LOCK_EX)) json_out(['error'=>'参照情報のロックを取得できませんでした','error_code'=>'lock_acquire'],500) /* phpLockWriteCode */; return $h; }
function refs_load_file(): array { global $WEBUI_DATA;
  $refs=json_bounded_file($WEBUI_DATA.'/image-refs.json',8388608); // refsLoadCap
  if($refs!==null&&!is_array($refs)) error_log('magi image refs type error'); /* phpRefsLoadTypeLog: a refs file holding valid JSON of the wrong type must not be indistinguishable from an absent one */
  return is_array($refs)?$refs:[]; }
function refs_save_file(array $refs): bool { global $WEBUI_DATA;
  if(json_file_corrupt($WEBUI_DATA.'/image-refs.json')){ error_log('magi refs write error stage=corrupt'); return false; } /* phpRefsWriteStage */
  $json=json_encode($refs,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE);
  if($json===false){ error_log('magi refs write error stage=encode'); return false; } /* phpRefsWriteStage */
  $rwok=atomic_write_file($WEBUI_DATA.'/image-refs.json',$json); if(!$rwok) error_log('magi refs write error stage=write'); /* phpRefsWriteStage */ return $rwok; }
function asset_file_path(string $hash): ?string { global $WEBUI_DATA;
  // Only a regular image file directly inside assets/; reject symlinks
  // escaping the directory and non-image siblings (hash.txt, dirs, ...).
  if(!preg_match('/^[a-f0-9]{64}$/',$hash)) return null;
  if(is_link(MAGI_ASSETS_DIR)) return null; /* regularFileDirLinkSafe */
  $base=realpath(MAGI_ASSETS_DIR); if($base===false) return null;
  foreach(['png','jpg','jpeg','webp','gif'] as $ext){
    $p=$base.'/'.$hash.'.'.$ext; if(is_link($p)) continue; /* regularFileDirLinkSafe */ $real=realpath($p);
    if($real!==false && is_file($real) && dirname($real)===$base) return $real; }
  return null; }
function send_file_exact(string $path): void { /* fileSendExact: Content-Length from the open handle and exactly that many bytes, even if the file shrinks/grows after filesize */
  $h=@fopen($path,'rb'); if(!$h){ http_response_code(404); exit; }
  $st=fstat($h); $size=is_array($st)?max(0,inum($st['size']??null)) /* fstatSizeStrict */:0;
  header('Content-Length: '.$size); $left=$size;
  while($left>0){ $chunk=fread($h,min(65536,$left)); if($chunk===false||$chunk==='') break; echo $chunk; $left-=strlen($chunk); }
  fclose($h); exit; }
function wiki_mtime_str(string $path): string { /* wikiMtimeSafe: missing/huge mtime must not render as 1970 or overflow date() */
  $mt=@filemtime($path); if($mt===false||$mt<0||$mt>4102444800) return ''; return date('Y-m-d H:i',$mt); }
function regular_file_inside(string $dir,string $name): ?string {
  // Regular file directly inside $dir only; symlink escapes rejected.
  /* regularFileDirLinkSafe: a symlinked dir itself must not make an external tree the base */
  if(is_link($dir)) return null;
  $base=realpath($dir); if($base===false) return null;
  $cand=$base.'/'.basename($name); if(is_link($cand)) return null;
  $real=realpath($cand);
  return ($real!==false && is_file($real) && dirname($real)===$base) ? $real : null; }
// Serialize settings read-modify-write across projects/tabs so a save for
// one project cannot drop another project's entry written concurrently.
function settings_lock() { global $WEBUI_DATA; $h=lock_open($WEBUI_DATA.'/settings.lock'); /* lockFileLinkSafe */
  // settingsLockRequired: unlocked continuation races settings / project caps
  if(!$h||!flock($h,LOCK_EX)) json_out(['error'=>'設定ファイルのロックを取得できませんでした','error_code'=>'lock_acquire'],500) /* phpLockWriteCode */; return $h; }
function chat_settings($pid=null): array { global $WEBUI_DATA;
  if($pid===null) $pid=current_project_id()??0; $pid=inum($pid,-2); if($pid<-1) $pid=0; // chatSettingsPidStrict: '1.9' must not load project 1 settings, -1 legacy seed kept
  $d=['chat_viewpoints'=>1,'chat_rounds'=>1,'chat_cap'=>4000,'mode'=>'local','input_send_mode'=>'button','persona_model'=>'local','waitfx_effect'=>'random','waitfx_interval'=>15,'font_color'=>'','telop_enabled'=>false,
    'image_templates'=>[
      ['id'=>'std-16x9','name'=>'横長','ratio'=>'16:9','width'=>1920,'height'=>1080],
      ['id'=>'std-1x1','name'=>'正方形','ratio'=>'1:1','width'=>1024,'height'=>1024],
      ['id'=>'std-9x16','name'=>'縦長','ratio'=>'9:16','width'=>1080,'height'=>1920],
      ['id'=>'std-3x2','name'=>'写真横','ratio'=>'3:2','width'=>1536,'height'=>1024],
      ['id'=>'std-2x3','name'=>'写真縦','ratio'=>'2:3','width'=>1024,'height'=>1536]],
    'image_template_id'=>'std-16x9','image_touch_id'=>'','image_touches'=>image_touches(),'movie_duration_sec'=>30,'movie_subtitles'=>true,'movie_subtitle_font'=>'','characters'=>preset_characters(),'character_id'=>'','bgm_presets'=>bgm_presets(),'bgm_id'=>'','story'=>story_sanitize(null),'voice'=>voice_sanitize(null),'movie_edit'=>movie_edit_sanitize(null)];
  $j=json_bounded_file($WEBUI_DATA.'/settings.json',8388608); // settingsLoadCap
  if(is_array($j)) foreach(['chat_viewpoints','chat_rounds','chat_cap'] as $k){ $iv=inum($j[$k]??null,PHP_INT_MIN); if($iv!==PHP_INT_MIN) $d[$k]=$iv; }
  if(is_array($j) && in_array($j['mode']??'',['open','local'],true)) $d['mode']=$j['mode'];
  if(is_array($j) && in_array($j['input_send_mode']??'',['enter','button'],true)) $d['input_send_mode']=$j['input_send_mode'];
  if(is_array($j) && in_array($j['persona_model']??'',['local','codex'],true)) $d['persona_model']=$j['persona_model']; /* personaModelSetting: persona category (operator-only UI); the key name stays neutral so nothing persona-specific is exposed to non-operator accounts */
  if(is_array($j) && in_array($j['waitfx_effect']??'',['random','wheat','fumie','moonorbit','dots','ring','dualring','particles','ripple','bubbles','hourglass','grid','equalizer','morph','dice','cat','coffee','daynight','season','paperplane','senkohanabi','kazaguruma','daruma','fuurin','taketombo','sasabune'],true)) $d['waitfx_effect']=$j['waitfx_effect']; /* waitFxSetting: chat waiting-effect choice; 'random' keeps the rotating behaviour */
  if(is_array($j) && in_array($j['waitfx_interval']??null,[5,10,15,20,30,45,60,90,120,180],true)) $d['waitfx_interval']=$j['waitfx_interval']; /* waitFxIntervalSetting: random-mode rotation interval in seconds (5-180); default 15 (Mori 2026-12-15) */
  if(is_array($j) && isset($j['font_color'])){ $fc=sstr($j['font_color']); if($fc===''||preg_match('/^#[0-9a-fA-F]{6}$/',$fc)) $d['font_color']=strtolower($fc); } /* fontColorSetting: '' = theme default text color, otherwise #rrggbb */
  if(is_array($j) && isset($j['telop_enabled'])) $d['telop_enabled']=boolval_strict($j['telop_enabled'],false); /* telopSetting: top ticker band on/off; default off (Mori 2026-12-15) */
  if(is_array($j) && isset($j['image_templates']) && is_array($j['image_templates'])) $d['image_templates']=image_templates_sanitize($j['image_templates']);
  if(is_array($j) && isset($j['image_template_id'])) $d['image_template_id']=preg_replace('/[^A-Za-z0-9_-]/','',sstr($j['image_template_id']));
  if(is_array($j) && isset($j['image_touches']) && is_array($j['image_touches'])) $d['image_touches']=image_touches_sanitize($j['image_touches']);
  if(is_array($j) && isset($j['image_touch_id'])) { $tid=preg_replace('/[^A-Za-z0-9_-]/','',sstr($j['image_touch_id'])); if($tid===''||in_array($tid,array_column($d['image_touches'],'id'),true)) $d['image_touch_id']=$tid; }
  if(is_array($j)){ $iv=inum($j['movie_duration_sec']??null,PHP_INT_MIN); if($iv!==PHP_INT_MIN) $d['movie_duration_sec']=$iv; }
  if(is_array($j) && isset($j['movie_subtitles'])) $d['movie_subtitles']=boolval_strict($j['movie_subtitles'],true);
  if(is_array($j) && in_array($j['movie_subtitle_font']??null,['','notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'],true)) $d['movie_subtitle_font']=$j['movie_subtitle_font'];
  if(is_array($j) && isset($j['characters']) && is_array($j['characters'])) $d['characters']=characters_sanitize($j['characters']);
  if(is_array($j) && isset($j['story'])) $d['story']=story_sanitize($j['story']);
  if(is_array($j) && isset($j['voice'])) $d['voice']=voice_sanitize($j['voice']);
  if(is_array($j) && isset($j['movie_edit'])) $d['movie_edit']=movie_edit_sanitize($j['movie_edit']);
  if(is_array($j) && isset($j['bgm_presets']) && is_array($j['bgm_presets'])) $d['bgm_presets']=bgm_presets_sanitize($j['bgm_presets']);
  if(is_array($j) && isset($j['bgm_id'])) { $bid=preg_replace('/[^A-Za-z0-9_-]/','',sstr($j['bgm_id'])); if($bid===''||in_array($bid,array_column($d['bgm_presets'],'id'),true)) $d['bgm_id']=$bid; }
  if(is_array($j) && isset($j['character_id'])) { $cid=preg_replace('/[^A-Za-z0-9_-]/','',sstr($j['character_id'])); if($cid===''||in_array($cid,array_column($d['characters'],'id'),true)) $d['character_id']=$cid; }
  $d['story']=story_cast_filter($d['story'],$d['characters']);
  if(!in_array($d['image_template_id'],array_column($d['image_templates'],'id'),true)) $d['image_template_id']='';
  // Project-following overlay: missing entry inherits legacy top-level
  // values (migration copy-on-write); never leak another project's values.
  $ps=is_array($j) && is_array($j['project_settings']??null) ? $j['project_settings'] : [];
  $d['project_settings']=$ps;
  $entry=is_array($ps[sstr($pid) /* stringIdStrict */]??null) ? $ps[sstr($pid) /* stringIdStrict */] : null;
  if($entry!==null){
    foreach(['chat_viewpoints','chat_rounds','chat_cap','movie_duration_sec'] as $k){ $iv=inum($entry[$k]??null,PHP_INT_MIN); if($iv!==PHP_INT_MIN) $d[$k]=$iv; }
    if(isset($entry['movie_subtitles'])) $d['movie_subtitles']=boolval_strict($entry['movie_subtitles'],true);
    if(in_array($entry['movie_subtitle_font']??null,['','notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'],true)) $d['movie_subtitle_font']=$entry['movie_subtitle_font'];
    foreach(['image_template_id','image_touch_id','character_id','bgm_id'] as $k)
      if(isset($entry[$k])) $d[$k]=preg_replace('/[^A-Za-z0-9_-]/','',sstr($entry[$k]));
    if(isset($entry['story'])) $d['story']=story_sanitize($entry['story']);
    if(isset($entry['voice'])) $d['voice']=voice_sanitize($entry['voice']);
    if(isset($entry['movie_edit'])) $d['movie_edit']=movie_edit_sanitize($entry['movie_edit']);
    if(!in_array($d['image_template_id'],array_column($d['image_templates'],'id'),true)) $d['image_template_id']='';
    if(!in_array($d['image_touch_id'],array_column($d['image_touches'],'id'),true)) $d['image_touch_id']='';
    if(!in_array($d['character_id'],array_column($d['characters'],'id'),true)) $d['character_id']='';
    if(!in_array($d['bgm_id'],array_column($d['bgm_presets'],'id'),true)) $d['bgm_id']='';
    $d['story']=story_cast_filter($d['story'],$d['characters']);
  }
  $d['settings_project_id']=$pid;
  $d['movie_duration_sec']=max(1,min(3600,$d['movie_duration_sec']));
  $d['chat_viewpoints']=max(1,min(5,$d['chat_viewpoints']));
  $d['chat_rounds']=max(1,min(3,$d['chat_rounds']));
  $d['chat_cap']=max(500,min(10000,$d['chat_cap']));
  return $d; }

// 問題IDは未実装のため、プロンプトから議題を抽出してグループ化キーとする。
function group_label(string $prompt): string {
  if(preg_match('/議題[:：]\s*([^。\n]+)/u',$prompt,$m)) $label=trim($m[1]);
  else { $label=trim(sstr(strtok($prompt,"\n"))); } /* groupLabelStrtokSafe */
  $label=preg_replace('/第[0-9０-９]+ラウンド[^。\n]*/u','',$label)??$label; // groupLabelUtf8Safe
  $label=preg_replace('/【[^】]*】/u','',$label)??$label; // groupLabelUtf8Safe
  $label=str_replace(['の',' ','　'],'',$label);
  return mb_substr(trim($label),0,60);
}

function viewpoint_label(string $prompt): ?string {
  $label=null;
  if(preg_match('/あなたは【([^】]{1,40})】(?:の)?視点/u',$prompt,$m)) $label=trim($m[1]);
  elseif(preg_match('/あなたは【([^】]{1,40})】/u',$prompt,$m)) $label=trim($m[1]);
  elseif(preg_match('/視点[:：]\s*「?([^」\n。、:：]{1,40})/u',$prompt,$m)) $label=trim($m[1]," \t　「」【】");
  elseif(preg_match('/あなたは([^\n。、]{1,30}?)(?:視点|の立場)/u',$prompt,$m)) $label=trim($m[1]," \t　「」【】");
  if($label===null||$label==='') return null;
  if(!preg_match('/(視点|派)$/u',$label)) $label.='視点';
  return mb_substr($label,0,42);
}

// Minimal WS client to daemon 127.0.0.1:4510 (localhost only, after web auth).
function daemon_send(array $msg): ?array {
  $s=@stream_socket_client('tcp://127.0.0.1:4510',$e,$es,5); if(!$s){ error_log('magi daemon send error stage=connect'); return null; } /* phpDaemonStageLog: silent null returns must name their stage */
  stream_set_timeout($s,5);
  $key=base64_encode(random_bytes(16));
  $csRaw=is_link(MAGI_CLIENT_SECRET) ? false : @file_get_contents(MAGI_CLIENT_SECRET,false,null,0,8193);
  $clientSecret=($csRaw===false||strlen($csRaw)>8192) ? '' : trim($csRaw);
  if(!preg_match('#^[A-Za-z0-9._~+/=:-]{1,4096}$#',$clientSecret)){ error_log('magi daemon send error stage=client_secret'); fclose($s); return null; } /* phpDaemonClientSecretLog: an unreadable or malformed client secret fails the send before the handshake instead of connecting without it; the value is never logged */
  $hs="GET / HTTP/1.1\r\nHost: 127.0.0.1:4510\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nX-Magi-Client-Secret: $clientSecret\r\n\r\n";
  // daemonWriteAll: partial fwrite must not truncate handshake/payload
  $writeAll=function(string $bytes) use ($s){ $off=0; $n=strlen($bytes);
    while($off<$n){ $w=@fwrite($s,substr($bytes,$off));
      if($w===false||$w===0) return false; $off+=$w; } return true; };
  if(!$writeAll($hs)){ error_log('magi daemon send error stage=handshake_write'); fclose($s); return null; } // daemonWriteAll
  $buf=''; while(strpos($buf,"\r\n\r\n")===false){ $c=fread($s,4096); if($c===''||$c===false) break; $buf.=$c;
    if(strlen($buf)>65536){ error_log('magi daemon send error stage=handshake_cap'); fclose($s); return null; } } // daemonHandshakeCap
  if(!preg_match('#^HTTP/1\.[01] 101\b#',$buf)){ error_log('magi daemon send error stage=handshake_status'); fclose($s); return null; } // daemonHandshakeStatus
  $acceptExpected=base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11',true));
  if(!preg_match('/^Sec-WebSocket-Accept:[ \t]*(.*)$/mi',$buf,$am)||!hash_equals($acceptExpected,trim($am[1]))) error_log('magi daemon send error stage=handshake_accept'); /* phpDaemonHandshakeAcceptLog: the 101 response's Sec-WebSocket-Accept was never checked against the key that was sent, so a peer that is not really the daemon (or a corrupted handshake) was indistinguishable from the real one; the exchange continues exactly as before — only the trace is new */
  $pending=substr($buf,strpos($buf,"\r\n\r\n")+4);
  $payload=json_encode($msg,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
  if($payload===false){ error_log('magi daemon send error stage=payload_encode'); fclose($s); return null; } // daemonPayloadEncode
  $len=strlen($payload); $mask=random_bytes(4);
  if($len<126) $head=chr(0x81).chr(0x80|$len); elseif($len<65536) $head=chr(0x81).chr(0x80|126).pack('n',$len);
  else $head=chr(0x81).chr(0x80|127).pack('NN',0,$len);
  $masked=''; for($i=0;$i<$len;$i++) $masked.=$payload[$i]^$mask[$i%4];
  if(!$writeAll($head.$mask.$masked)){ error_log('magi daemon send error stage=frame_write'); fclose($s); return null; } // daemonWriteAll
  // read frames until enqueued/cancelled or timeout
  $data=$pending; $deadline=time()+5; $result=null; $frag='';
  while(time()<$deadline){
    $c=fread($s,65536); if($c===''||$c===false){ if(feof($s)) break; continue; } $data.=$c;
    if(strlen($data)>2097152){ error_log('magi daemon send error stage=data_cap'); fclose($s); return null; } // daemonDataCap
    while(strlen($data)>=2){
      $b0=ord($data[0]); $fin=($b0&0x80)!==0; $opcode=$b0&0x0f;
      $b1=ord($data[1]); $maskedFrame=($b1&0x80)!==0; $pl=$b1&0x7f; $off=2;
      if($pl===126){ if(strlen($data)<4) break; $pl=unpack('n',substr($data,2,2))[1]; $off=4; }
      elseif($pl===127){ if(strlen($data)<10) break;
        $parts=unpack('N2',substr($data,2,8));
        if($parts[1]!==0){ error_log('magi daemon send error stage=frame_high_bits'); fclose($s); return null; } // daemonFrameHighBits
        $pl=$parts[2]; $off=10; }
      $maskKey=''; if($maskedFrame){ if(strlen($data)<$off+4) break; $maskKey=substr($data,$off,4); $off+=4; }
      if($pl>1048576){ error_log('magi daemon send error stage=frame_cap'); fclose($s); return null; }
      if(strlen($data)<$off+$pl) break;
      $frame=substr($data,$off,$pl); $data=substr($data,$off+$pl);
      if($maskedFrame) for($i=0;$i<$pl;$i++) $frame[$i]=$frame[$i]^$maskKey[$i%4];
      if($opcode===9||$opcode===10) continue; // ping/pong
      if($opcode===0){ $frag.=$frame; if(strlen($frag)>1048576){ error_log('magi daemon send error stage=frag_cap'); fclose($s); return null; } // daemonFragCap
        if(!$fin) continue; $frame=$frag; $frag=''; }
      elseif(!$fin){ $frag=$frame; continue; }
      $j=json_decode($frame,true);
      if(!is_array($j) && $frame!=='') error_log('magi daemon send error stage=frame_parse'); /* daemonFrameParseLog: an undecodable daemon frame must be distinguishable from an unrelated event */
      if(is_array($j) && in_array($j['event']??'',['enqueued','cancelled','webui.reload.sent'],true)){ $result=$j; break 2; }
    }
  }
  if($result===null) error_log('magi daemon send error stage=no_event'); /* phpDaemonStageLog */
  fclose($s); return $result;
}


// Vibe coding mode (MAGI decision 2026-12-14, 3-0): dedicated mode, plan
// always shown, plan approval only when dangerous or careful mode, apply
// approval always. Execution reuses chat -> orchestrator -> workers.
function vibe_dangerous(string $t): bool {
  // English keywords need word boundaries: "sandbox"/"feedback" contain
  // "db" but are not database work. Secrets/init/overwrite/force-push
  // style requests must also stop at the plan-approval gate.
  return (bool)preg_match('/削除|消去|初期化|全件|上書き|破棄|データベース|認証|ログイン|権限|依存|パッケージ|公開|デプロイ|本番|課金|決済|外部送信|外部へ送信|メール送信|マイグレーション|スキーマ|秘密|パスワード|トークン|再起動|サービス停止|空にする|空にし|\b(?:db|database|drop|delete|deploy|production|truncate|sudo|chmod|chown)\b|force[- ]?push|push\s+--force|reset\s+--hard|rm\s+-rf|\.env\b/i',$t); }
function vibe_submit_chat(PDO $db,?int $pid,string $disp,string $prompt): int {
  if(pending_chat_limit_reached()) throw new RuntimeException('pending chat limit');
  $db->exec('BEGIN IMMEDIATE');
  try{
    $st=$db->prepare("SELECT COUNT(*) FROM chat WHERE username=? AND state IN ('pending','discussing','integrating') AND (project_id IS NULL OR project_id NOT IN (SELECT id FROM projects WHERE kind IN ('kaori','shiori'))) /* kaoriPendingCapExempt: Kaori instructions wait on Kaori, not on the workers, so they must not consume the worker pending caps */");
    $st->execute([session_user()]); $pending=inum($st->fetchColumn()) /* countFetchStrict */; $st->closeCursor();
    if($pending>=30){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi chat pending rollback error stage=vibe_submit class='.get_class($rbE)); throw $rbE; } /* chatPendingRollbackStageLog */ throw new RuntimeException('pending chat limit'); }
    $db->prepare("INSERT INTO chat(message,task_id,created_at,attachments,context,state,project_id,username) VALUES(?,NULL,datetime('now','+9 hours'),'[]',?,'pending',?,?)")
      ->execute([mb_substr($disp,0,2000),$prompt,$pid,session_user()]);
    $chatId=inum($db->lastInsertId()) /* lastInsertStrict */;
    $db->exec('COMMIT');
  }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
  global $ORCHESTRATOR,$WEBUI_DATA;
  $cmd='nohup php '.escapeshellarg($ORCHESTRATOR).' '.(int)$chatId.' >> '.escapeshellarg(orch_log_path()).' 2>&1 &';
  exec($cmd,$execOut,$execCode); if($execCode!==0) error_log('magi vibe launch error stage=orchestrator chat='.(int)$chatId); /* orchLaunchExecLog: a failed orchestrator launch leaves the vibe chat in 'pending' forever; the launch result must be checked */
  return $chatId; }
function vibe_chat_info(PDO $db,$id): ?array { $cid=inum($id,-1); if($cid<=0) return null; // vibeChatIdStrict
  $st=$db->prepare("SELECT id,substr(state,1,32) AS state,substr(answer,1,8000) AS answer,substr(error_text,1,500) AS error_text,task_id FROM chat WHERE id=?"); $st->execute([$cid]); /* vibeRowFieldsStrict: unbounded answer must not load whole */
  $r=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* vibeChatInfoCursorFix: the helper is called repeatedly per row, so its read must release its cursor explicitly before the caller's next query */ if(!$r) return null;
  return ['id'=>inum($r['id'],-1), /* vibeChatIdStrict */'state'=>sstr($r['state']??''),'answer'=>mb_substr(sstr($r['answer']??''),0,8000),'error'=>mb_substr(sstr($r['error_text']??''),0,500)]; }
function vibe_row(PDO $db,array $r): array {
  return ['id'=>inum($r['id'],-1),'username'=>mb_substr(sstr($r['username']),0,100) /* vibeChatIdStrict vibeRowFieldsStrict */,'mine'=>sstr($r['username'])===session_user(),'project_id'=>$r['project_id']===null?null:(inum($r['project_id'],-1)>=0?inum($r['project_id'],-1):null), /* vibePidStrict */
   'repo'=>mb_substr(sstr($r['repo']),0,200),'prompt'=>mb_substr(sstr($r['prompt']),0,2000),'mode'=>mb_substr(sstr($r['mode']),0,32),
   'dangerous'=>inum($r['dangerous'],-1)===1 /* boolFlagStrict */,'stage'=>mb_substr(sstr($r['stage']),0,32),
   'plan'=>vibe_chat_info($db,$r['plan_chat_id']??null),'build'=>vibe_chat_info($db,$r['build_chat_id']??null),
   'apply'=>vibe_chat_info($db,$r['apply_chat_id']??null),
   'created_at'=>mb_substr(sstr($r['created_at']),0,32),'updated_at'=>mb_substr(sstr($r['updated_at']),0,32)]; } /* vibeRowFieldsStrict */
function vibe_can(PDO $db,array $r): bool {
  if(sstr($r['username'])===session_user()) return true;
  // The translate preset is usable by any signed-in account; that must
  // not make another account's vibe session readable/actionable.
  $vp=$r['project_id']===null?null:inum($r['project_id'],-1); /* vibePidStrict: tampered '1.9' must not authorize via project 1 */
  return $vp!==null && $vp>=0 && project_kind($db,$vp)!=='translate'
    && project_can_use($db,$vp); }

// GitHub-linked repository tree view: local checkouts under /usr/local/Auto
// whose origin is github.com. Remote URLs may embed credentials, so only
// owner/repo are extracted; the raw URL is never returned or logged.
function repo_scan(): array { $out=[]; $scanned=0;
  $dh=@opendir('/usr/local/Auto'); if($dh===false) return [];
  while(($name=readdir($dh))!==false){ if($name==='.'||$name==='..') continue;
    if(++$scanned>500) break; // repoScanStream repoScanCap
    $dir='/usr/local/Auto/'.$name;
    if(is_link($dir)||!is_dir($dir)) continue; // repoScanSymlinkReject
    if($name===''||substr($name,-1)==='~') continue;
    $git=$dir.'/.git';
    if(is_file($git)&&!is_link($git)){ // repoGitFilePointer repoScanFileSymlinkReject
      $ptr=trim(sstr(@file_get_contents($git,false,null,0,4096))); /* repoGitCastSafe */
      if(!preg_match('/^gitdir:\s*(.+)$/m',$ptr,$gm)) continue;
      $gd=trim($gm[1]); if($gd===''||$gd[0]!=='/') $gd=$dir.'/'.$gd;
      $gdReal=realpath($gd);
      if($gdReal===false||strpos($gdReal,'/usr/local/Auto/')!==0) continue;
      $git=$gdReal;
      $common=$git.'/commondir';
      if(is_file($common)&&!is_link($common)){ $cd=trim(sstr(@file_get_contents($common,false,null,0,4096))); // repoScanFileSymlinkReject repoGitCastSafe
        if($cd!==''&&$cd[0]!=='/') $cd=$git.'/'.$cd;
        $cdReal=$cd===''?false:realpath($cd);
        if($cdReal!==false&&strpos($cdReal,'/usr/local/Auto/')===0) $gitCfg=$cdReal;
        else continue; }
      else $gitCfg=$git;
    } elseif(is_dir($git)&&!is_link($git)) $gitCfg=$git; // repoScanSymlinkReject
    else continue;
    if(is_link($gitCfg.'/config')) continue; // repoScanFileSymlinkReject
    $cfg=sstr(@file_get_contents($gitCfg.'/config',false,null,0,65536)); /* repoGitCastSafe */
    if(!preg_match('#github\.com[/:]([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?(?:[\s"\']|$)#',$cfg,$m)) continue;
    $owner=$m[1]; $repo=sstr(preg_replace('/\.git$/','',$m[2])); /* repoGitCastSafe */
    if($owner===''||$repo==='') continue;
    $head=is_link($git.'/HEAD')?'':trim(sstr(@file_get_contents($git.'/HEAD',false,null,0,512))); // repoScanFileSymlinkReject repoGitCastSafe
    $branch=preg_replace('/[\x00-\x1F\x7F]/','',preg_match('#^ref: refs/heads/(.+)$#',$head,$bm)?mb_substr(trim($bm[1]),0,80):mb_substr($head,0,12));
    $out[]=['name'=>$name,'owner'=>$owner,'repo'=>$repo,'full_name'=>$owner.'/'.$repo,
      'branch'=>$branch,'url'=>'https://github.com/'.$owner.'/'.$repo,'path'=>$dir]; }
  closedir($dh);
  usort($out,function($a,$b){ return strcasecmp($a['full_name'],$b['full_name']); });
  return $out; }
function repo_find(string $name): ?array {
  foreach(repo_scan() as $r) if($r['name']===$name) return $r;
  return null; }
function repo_secret_name(string $n): bool { $l=strtolower($n);
  return $l==='.git'||$l==='.ssh'||$l==='.aws'||$l==='.gnupg'||$l==='.netrc'||$l==='.npmrc'||$l==='.pypirc'
    ||$l==='auth.json'||strpos($l,'.env')===0||strpos($l,'id_')===0
    ||(bool)preg_match('/\.(key|pem|p12|pfx|keystore|jks)$/',$l)
    ||strpos($l,'secret')!==false||strpos($l,'credential')!==false
    ||strpos($l,'token')!==false||strpos($l,'password')!==false; }
function repo_tree(string $repoName,string $rel): ?array { $r=repo_find($repoName); if($r===null) return null;
  $rel=trim(str_replace('\\','/',$rel),'/');
  if(strlen($rel)>500) return null;
  if($rel!=='') foreach(explode('/',$rel) as $seg)
    if($seg===''||$seg==='.'||$seg==='..'||repo_secret_name($seg)) return null;
  $base=realpath($r['path']); if($base===false||strpos($base,'/usr/local/Auto/')!==0) return null;
  $target=realpath($base.($rel===''?'':'/'.$rel));
  if($target===false||!is_dir($target)||!($target===$base||strpos($target,$base.'/')===0)) return null;
  $dh=@opendir($target); if($dh===false) return null;
  $entries=[]; $totalEntries=0;
  while(($n=readdir($dh))!==false){ if($n==='.'||$n==='..'||repo_secret_name($n)) continue; // repoTreeStream
    $full=$target.'/'.$n; if(is_link($full)) continue;
    $isDir=is_dir($full); if(!$isDir&&!is_file($full)) continue;
    $totalEntries++;
    if(count($entries)>=2000) continue; // repoTreeScanCap
    $entries[]=['name'=>mb_substr($n,0,200),'path'=>mb_substr(($rel===''?'':$rel.'/').$n,0,700), /* repoTreePathCap: entry path was unbounded while name was capped */
      'type'=>$isDir?'dir':'file','size'=>$isDir?null:max(0,inum(@filesize($full)) /* filesizeStrict */)]; }
  closedir($dh);
  usort($entries,function($a,$b){ if($a['type']!==$b['type']) return $a['type']==='dir'?-1:1;
    return strcasecmp($a['name'],$b['name']); });
  $total=$totalEntries; $entries=array_slice($entries,0,500);
  return ['repo'=>$r['name'],'full_name'=>$r['full_name'],'branch'=>$r['branch'],
    'path'=>$rel,'entries'=>$entries,'truncated'=>$total>500]; }

$api=$_GET['api']??null;
if($api==='authcheck'){ http_response_code(authed()?200:401); exit; }
if($api!==null){
  if($api==='login' && $_SERVER['REQUEST_METHOD']==='POST'){
    $c=cfg(); $hash=$c['password_hash']??null;
    // loginHashTypeStrict: corrupt config is 503, not a TypeError 500
    if(!is_string($hash)||$hash==='') json_out(['error'=>'パスワード未設定です。管理者が設定するまでログインできません。','error_code'=>'password_unset'],503) /* phpLoginWikiCode */;
    $_SESSION['tries']=max(0,inum($_SESSION['tries']??0))+1; /* loginTriesTypeSafe: array/string session value must not TypeError or reset */
    if($_SESSION['tries']>10) json_out(['error'=>'ログイン試行が多すぎます。しばらく待ってください','error_code'=>'login_throttle'],429) /* phpLoginWikiCode */;
    $b=body(); $loginUser=sstr($b['username']??''); $loginPass=sstr($b['password']??'');
    if(login_throttle($loginUser,false)) json_out(['error'=>'ログイン試行が多すぎます。しばらく待ってください','error_code'=>'login_throttle'],429) /* phpLoginWikiCode */;
    if(mb_strlen($loginUser)>128||strlen($loginPass)>1024){ login_throttle($loginUser,true); usleep(500000); json_out(['error'=>'ユーザー名またはパスワードが違います','error_code'=>'login_failed'],401) /* phpLoginWikiCode */; }
    $okUser=hash_equals(sstr($c['username']??'magi'),$loginUser);
    $okPass=password_verify($loginPass,$hash);
    if($okUser && $okPass){
      login_throttle($loginUser,false,true);
      session_regenerate_id(true); unset($_SESSION['csrf']);
      $_SESSION['auth']=true; $_SESSION['user']=$loginUser; $_SESSION['tries']=0; audit('login');
      json_out(['ok'=>true,'csrf'=>csrf(),'username'=>$_SESSION['user']]);
    }
    login_throttle($loginUser,true);
    if(!$okUser && $loginUser!==''){ try{ $luSt=wdb()->prepare("SELECT COUNT(*) FROM project_members WHERE username=?"); $luSt->execute([$loginUser]); $luMember=inum($luSt->fetchColumn()) /* countFetchStrict */; $luSt->closeCursor(); if($luMember>0) error_log('magi login invited account attempt user='.$loginUser); /* loginInvitedAttemptLog */ }catch(Throwable $luE){ error_log('magi login invited check error class='.get_class($luE)); } }
    usleep(500000); json_out(['error'=>'ユーザー名またはパスワードが違います','error_code'=>'login_failed'],401) /* phpLoginWikiCode */;
  }
  if(!authed()) json_out(['error'=>'ログイン状態を確認できません。再度ログインしてください','error_code'=>'unauthorized','configured'=>is_string(cfg()['password_hash']??null)&&cfg()['password_hash']!==''],401); // meUsernameStrict /* phpUnauthorizedCode */
  if($_SERVER['REQUEST_METHOD']==='POST') check_csrf();
  try{
    if($api==='me') json_out(['ok'=>true,'csrf'=>csrf(),'username'=>session_user()!==''?session_user():sstr(cfg()['username']??'')]); // meUsernameStrict
    if($api==='consumption'){ if(!is_operator()) json_out(['error'=>'消費グラフは運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */;
      $range=sstr($_GET['range']??'24h');
      $cfgR=['24h'=>[24,'hour'],'7d'=>[7,'day'],'30d'=>[30,'day']][$range]??[24,'hour'];
      [$n,$unit]=$cfgR; $range=in_array($range,['24h','7d','30d'],true)?$range:'24h';
      $tz=new DateTimeZone('Asia/Tokyo'); $now=new DateTimeImmutable('now',$tz);
      $buckets=[]; $labels=[];
      for($i=$n-1;$i>=0;$i--){
        $t=$unit==='hour'?$now->modify("-$i hours")->setTime(inum($now->modify("-$i hours")->format('H')),0) /* ratioHourStrict */
                         :$now->modify("-$i days")->setTime(0,0);
        $key=$unit==='hour'?$t->format('Y-m-d H'):$t->format('Y-m-d');
        $labels[]=$unit==='hour'?$t->format('m/d H時'):$t->format('m/d');
        $buckets[$key]=['label'=>end($labels),'tasks'=>0,'done'=>0,'failed'=>0,'duration_min'=>0.0,'prompt_chars'=>0,'result_chars'=>0,'credits_consumed'=>0.0,'credits_balance'=>null,'used_percent'=>null];
      }
      $since=array_key_first($buckets);
      $untilDt=$now->format('Y-m-d H:i:s');
      $st=qdb()->prepare("SELECT substr(created_at,1,".($unit==='hour'?'13':'10').") k,COUNT(*) tasks,"
        ."SUM(status='done') done,SUM(status='failed') failed,"
        ."COALESCE(SUM(CASE WHEN started_at IS NOT NULL AND finished_at IS NOT NULL AND finished_at>=started_at THEN strftime('%s',finished_at)-strftime('%s',started_at) ELSE 0 END),0) dur,"
        ."COALESCE(SUM(length(prompt)),0) pc,COALESCE(SUM(length(COALESCE(result,''))),0) rc "
        ."FROM tasks WHERE substr(created_at,1,".($unit==='hour'?'13':'10').")>=? AND created_at<=? GROUP BY k");
      $st->execute([$since,$untilDt]); $bkRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* consBucketCursorFix: the bucket aggregation read must release its cursor explicitly before the credit reads that follow */
      foreach($bkRows as $r){ $k=sstr($r['k']??''); /* consBucketKeySafe */ if(!isset($buckets[$k])) continue;
        $buckets[$k]['tasks']=max(0,min(1000000,inum($r['tasks'],0))); $buckets[$k]['done']=max(0,min(1000000,inum($r['done'],0))); $buckets[$k]['failed']=max(0,min(1000000,inum($r['failed'],0))); /* consumptionBucketStrict: SUM/COUNT (int) cast of huge/corrupt values is undefined */
        $buckets[$k]['duration_min']=round(min(1.0e9,max(0.0,finite_float($r['dur'])))/60,1);
        $buckets[$k]['prompt_chars']=max(0,min(1000000000,inum($r['pc'],0))); $buckets[$k]['result_chars']=max(0,min(1000000000,inum($r['rc'],0))); }
      // Credit consumption log (provider/model-agnostic: Codex now, FAL etc.
      // later write the same credit_log shape). Balance is carried forward
      // across buckets; consumed is the sum of recorded decreases.
      $byModel=[];
      try{
        $q=qdb();
        $clSt=$q->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name='credit_log'"); $clSt->execute(); $hasLog=(bool)$clSt->fetchColumn(); $clSt->closeCursor(); /* creditLogExistsCursorFix: the table existence check must release its cursor explicitly, not rely on the anonymous query() statement being destroyed */
        if($hasLog){
          $len=$unit==='hour'?13:10;
          $st=$q->prepare("SELECT credits_balance,used_percent FROM credit_log WHERE provider='codex' AND recorded_at<? ORDER BY id DESC LIMIT 1");
          $st->execute([$since.($unit==='hour'?':00:00':' 00:00:00')]);
          $carry=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* consCarryCursorFix: the credit_log carry read must release its cursor explicitly before the aggregation reads that follow */
          $lastBal=$carry&&$carry['credits_balance']!==null?min(1.0e12,max(0.0,finite_float($carry['credits_balance']))):null; /* creditsCapStrict */
          $lastUsed=$carry&&$carry['used_percent']!==null?max(0.0,min(100.0,finite_float($carry['used_percent']))):null;
          $st=$q->prepare("SELECT substr(recorded_at,1,$len) k,COALESCE(SUM(CASE WHEN credits_consumed>0 THEN credits_consumed ELSE 0 END),0) consumed FROM credit_log WHERE provider='codex' AND substr(recorded_at,1,$len)>=? AND recorded_at<=? GROUP BY k");
          $st->execute([$since,$untilDt]); $cbRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* consCreditBucketCursorFix: the credit bucket aggregation read must release its cursor explicitly before the series read that follows */
          foreach($cbRows as $r){ $k=sstr($r['k']??''); /* consBucketKeySafe */
            if(isset($buckets[$k])) $buckets[$k]['credits_consumed']=round(min(1.0e12,max(0.0,finite_float($r['consumed']))),2); } /* creditsCapStrict */
          // consCreditCap: bounded fetch, replayed oldest-first
          $st=$q->prepare("SELECT substr(recorded_at,1,$len) k,credits_balance,used_percent FROM credit_log WHERE provider='codex' AND substr(recorded_at,1,$len)>=? AND recorded_at<=? ORDER BY id DESC LIMIT 20000");
          $st->execute([$since,$untilDt]); $csRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* consSeriesCursorFix: the credit series read must release its cursor explicitly before the replay and the model reads that follow */
          foreach(array_reverse($csRows) as $r){ $k=sstr($r['k']??''); /* consBucketKeySafe */ if(!isset($buckets[$k])) continue;
            if($r['credits_balance']!==null) $buckets[$k]['credits_balance']=min(1.0e12,max(0.0,finite_float($r['credits_balance']))); /* creditsCapStrict */
            if($r['used_percent']!==null) $buckets[$k]['used_percent']=max(0.0,min(100.0,finite_float($r['used_percent']))); }
          foreach($buckets as $k=>$b){
            if($b['credits_balance']===null) $buckets[$k]['credits_balance']=$lastBal; else $lastBal=$b['credits_balance'];
            if($b['used_percent']===null) $buckets[$k]['used_percent']=$lastUsed; else $lastUsed=$b['used_percent']; }
          $sinceDt=$since.($unit==='hour'?':00:00':' 00:00:00');
          $st=$q->prepare("SELECT substr(provider,1,40) AS provider,substr(COALESCE(model,''),1,120) AS model,COALESCE(SUM(CASE WHEN credits_consumed>0 THEN credits_consumed ELSE 0 END),0) consumed,COUNT(*) records FROM credit_log WHERE recorded_at>=? AND recorded_at<=? GROUP BY substr(provider,1,40),substr(COALESCE(model,''),1,120) ORDER BY consumed DESC LIMIT 20"); /* consByModelBounded */
          $st->execute([$sinceDt,$untilDt]); $bmRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* consByModelCreditCursorFix: the credit_log model aggregation read must release its cursor explicitly before the schema read that follows */
          foreach($bmRows as $r)
            $byModel[]=['provider'=>mb_substr(sstr($r['provider']),0,40),'model'=>mb_substr(sstr($r['model']),0,120),
              'credits_consumed'=>round(min(1.0e12,max(0.0,finite_float($r['consumed']))),2),'records'=>max(0,inum($r['records'],0)),'tasks'=>0]; /* creditsCapStrict */
        }
        $tcSt=$q->prepare("PRAGMA table_info(tasks)"); $tcSt->execute(); $tcols=array_column($tcSt->fetchAll(PDO::FETCH_ASSOC),'name'); $tcSt->closeCursor(); /* consPragmaCursorFix: the schema read must release its cursor explicitly, not rely on the anonymous query() statement being destroyed */
        if(in_array('model',$tcols,true)){
          $sinceDt=$since.($unit==='hour'?':00:00':' 00:00:00');
          $st=$q->prepare("SELECT substr(COALESCE(provider,'codex'),1,40) AS provider,substr(COALESCE(model,''),1,120) AS model,COUNT(*) tasks,COALESCE(SUM(CASE WHEN credits_consumed>0 THEN credits_consumed ELSE 0 END),0) consumed FROM tasks WHERE created_at>=? AND created_at<=? GROUP BY substr(COALESCE(provider,'codex'),1,40),substr(COALESCE(model,''),1,120) ORDER BY tasks DESC LIMIT 20"); /* consByModelBounded */
          $st->execute([$sinceDt,$untilDt]);
          // Merge per-task model rows with credit_log rows by provider/model
          // (e.g. FAL log rows must not vanish because Codex tasks exist).
          // Consumed takes the larger side to avoid double counting the
          // same decrease recorded in both places.
          $byModelMap=[];
          foreach($byModel as $r) $byModelMap[$r['provider']."\n".$r['model']]=$r;
          $btRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* consByModelTasksCursorFix: the task model aggregation read must release its cursor explicitly before the merge that follows */
          foreach($btRows as $r){
            $prov=mb_substr(sstr($r['provider']),0,40); $mod=mb_substr(sstr($r['model']),0,120);
            $key=$prov."\n".$mod; $cons=round(min(1.0e12,max(0.0,finite_float($r['consumed']))),2); /* creditsCapStrict */
            if(isset($byModelMap[$key])){
              $byModelMap[$key]['tasks']=max(0,min(1000000,inum($r['tasks'],0))); /* consumptionByModelTasksStrict */
              $byModelMap[$key]['credits_consumed']=max($byModelMap[$key]['credits_consumed'],$cons);
            } else {
              $byModelMap[$key]=['provider'=>$prov,'model'=>$mod,
                'credits_consumed'=>$cons,'records'=>0,'tasks'=>max(0,min(1000000,inum($r['tasks'],0)))]; /* consumptionByModelTasksStrict */
            }
          }
          $byModel=array_values($byModelMap);
          usort($byModel,function($a,$b){ $c=$b['credits_consumed']<=>$a['credits_consumed'];
            return $c!==0?$c:($b['tasks']<=>$a['tasks']); });
          $byModel=array_slice($byModel,0,20);
        }
      }catch(Throwable $e){ error_log('magi consumption by_model error class='.get_class($e)); } /* phpSilentCatchLog */
      $rows=array_values($buckets); $tot=['tasks'=>0,'done'=>0,'failed'=>0,'duration_min'=>0.0,'prompt_chars'=>0,'result_chars'=>0,'credits_consumed'=>0.0];
      foreach($rows as $r) foreach($tot as $k=>$v) $tot[$k]+=$r[$k];
      $tot['duration_min']=round($tot['duration_min'],1);
      $rateRaw=json_bounded_file($RATE_STATE);
      $clRaw=json_bounded_file($CLAUDE_USAGE);
      $numOrNull=function($v){ return (is_int($v)||is_float($v))&&is_finite((float)$v)?$v:null; };
      $tot['credits_consumed']=round($tot['credits_consumed'],2);
      $pctOrNull=function($v)use($numOrNull){ $n=$numOrNull($v); return $n!==null&&$n>=0&&$n<=100?$n:null; }; /* consumptionRateRangeStrict: corrupt percent/balance must not be served raw */
      $balOrNull=function($v)use($numOrNull){ $n=$numOrNull($v); return $n!==null&&$n>=0&&$n<=1.0e12?$n:null; };
      json_out(['ok'=>true,'range'=>$range,'unit'=>$unit,'rows'=>$rows,'totals'=>$tot,'by_model'=>$byModel,
        'rate'=>['remaining_percent'=>$pctOrNull(is_array($rateRaw)?($rateRaw['remaining_percent']??null):null),
          'credits_balance'=>$balOrNull(is_array($rateRaw)?($rateRaw['credits_balance']??null):null)],
        'claude'=>['used_percent'=>$pctOrNull(is_array($clRaw)?($clRaw['used_percent']??null):null)]]);
    }

    if(in_array($api,['wiki_search','wiki_file','wiki_propose','wiki_proposals','wiki_proposal_action','wiki_history','wiki_restore'],true)){
      // LLM Wiki full-text search (operator only: the wiki is MAGI's
      // internal shared knowledge base, incl. secrecy-bound material).
      if(!is_operator()) json_out(['error'=>'Wiki検索・編集は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */;
      $wikiDir=MAGI_WIKI_DIR;
      $wikiReal=realpath($wikiDir);
      if($wikiReal===false) json_out(['error'=>'Wikiを利用できません','error_code'=>'wiki_unavailable'],503) /* phpLoginWikiCode */;
      $wikiTruncated=false;
      $wikiFiles=function() use ($wikiReal,&$wikiTruncated){
        $out=[]; $queue=[['',$wikiReal]]; $dirs=0; $scanned=0; // wikiScanTotalCap
        while($queue){
          if(++$dirs>500){ $wikiTruncated=true; break; } // wikiDirCap wikiExactCapNotTruncated
          [$rel,$dir]=array_shift($queue);
          $entries=[]; $dh=@opendir($dir); if($dh===false){ $wikiTruncated=true; continue; } // wikiScanCap wikiUnreadableDirTruncated
          while(($en=readdir($dh))!==false){ if($en==='.'||$en==='..') continue;
            if(count($entries)>=5000||++$scanned>20000){ $wikiTruncated=true; break; } $entries[]=$en; } // wikiScanTotalCap
          closedir($dh); sort($entries);
          foreach($entries as $name){
            if(str_starts_with($name,'.')) continue; // wikiSkipDot: dotfiles/dotdirs incl .git
            $path=$dir.'/'.$name; $r=$rel==='' ? $name : $rel.'/'.$name;
            if(is_link($path)) continue;
            if(is_dir($path)){ $queue[]=[$r,$path]; continue; }
            if(!is_file($path)||!preg_match('/\.md$/i',$name)) continue;
            if(inum(@filesize($path)) /* filesizeStrict */>524288){ $wikiTruncated=true; continue; }
            if(count($out)>=200){ $wikiTruncated=true; break 2; }
            $out[]=['rel'=>$r,'path'=>$path];
          }
        }
        usort($out,fn($a,$b)=>strcmp($a['rel'],$b['rel']));
        return $out;
      };
      $wikiTitle=function(string $rel,string $text){
        if(preg_match('/^#\s+(.+)$/m',$text,$m)) return mb_substr(trim($m[1]),0,120);
        return $rel;
      };

      // --- Knowledge correction from search (MAGI conclusion 2026-12-14):
      // decision-record standardization first, restricted item edit only,
      // approval required, version history with restore, logical deletion
      // (失効/アーカイブ) instead of physical deletion. Operator only.
      $wikiFileBad=function(string $file){ // wikiListFileFormatOnly
        $bad=$file===''||mb_strlen($file)>300||!preg_match('/\.md$/i',$file)
          ||str_contains($file,"\\")||preg_match('/[\x00-\x1F\x7F]/',$file);
        if(!$bad) foreach(explode('/',$file) as $sg){
          if($sg===''||str_starts_with($sg,'.')){ $bad=true; break; } }
        return $bad; };
      $wikiResolve=function(string $file) use ($wikiReal,$wikiFileBad){
        if($wikiFileBad($file)) json_out(['error'=>'対象Wikiファイルの指定が不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */;
        $segPath=$wikiReal; foreach(explode('/',$file) as $sg){ $segPath.='/'.$sg;
          if(is_link($segPath)) json_out(['error'=>'対象Wikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; }
        $path=$wikiReal.'/'.$file;
        if(!is_file($path)) json_out(['error'=>'対象Wikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
        $real=realpath($path);
        if($real===false||!str_starts_with($real,$wikiReal.'/')) json_out(['error'=>'対象Wikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
        if(inum(@filesize($real)) /* filesizeStrict */>524288) json_out(['error'=>'対象Wikiファイルが大きすぎます（上限512KB）','error_code'=>'too_large'],413) /* phpTooLargeCode */;
        $text=@file_get_contents($real,false,null,0,524289); // wikiResolveReadOverflow
        if($text===false) json_out(['error'=>'対象Wikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
        if(strlen($text)>524288) json_out(['error'=>'対象Wikiファイルの読込内容が大きすぎます（上限512KB）','error_code'=>'too_large'],413) /* phpTooLargeCode */; // wikiResolveReadOverflow
        return [$real,$text,hash('sha256',$text)];
      };
      $wikiLock=function(){ global $WEBUI_DATA;
        $h=lock_open($WEBUI_DATA.'/wiki-edit.lock'); /* lockFileLinkSafe */
        if(!$h||!flock($h,LOCK_EX)) json_out(['error'=>'Wiki編集のロックを取得できませんでした','error_code'=>'lock_acquire'],500) /* phpLockWriteCode */;
        return $h; };
      $wikiBackup=function(string $file,string $text) { global $WEBUI_DATA;
        // wikiBackupSafe: long (multibyte) names must not exceed the 255-byte
        // filename limit, a pre-planted symlink must not be followed, and a
        // same-second backup must not overwrite an earlier version
        $dir=$WEBUI_DATA.'/wiki-history';
        if(is_link($dir)) return null;
        if(!is_dir($dir)&&!@mkdir($dir,2770,true)) return null;
        if(is_link($dir)||!is_dir($dir)) return null; // wikiBackupDirRecheck
        @chmod($dir,2770);
        if(is_link($dir)) return null; // wikiBackupDirRecheck
        $suffix=substr(sstr(preg_replace('/[^A-Za-z0-9._-]/','_',str_replace('/','__',$file))),0,80); /* wikiBackupSuffixCastSafe */
        for($try=0;$try<5;$try++){
          $name=date('YmdHis').'-'.substr(hash('sha256',$text),0,12).'-'
            .bin2hex(random_bytes(4)).'-'.$suffix;
          $path=$dir.'/'.$name;
          if(is_link($path)||file_exists($path)) continue;
          $h=@fopen($path,'xb'); if($h===false) continue;
          $written=0; $len=strlen($text);
          while($written<$len){ $n=fwrite($h,substr($text,$written));
            if($n===false||$n===0) break; $written+=$n; }
          fclose($h);
          if($written!==$len){ @unlink($path); return null; }
          @chmod($path,0640); return $name; }
        return null; };
      $wikiRecord=function(array $r,string $decisionId){ // wikiRecordCrNorm
        $one=fn($v)=>trim(sstr(preg_replace('/[\x00-\x1F\x7F]+/u',' ',sstr($v)))); /* wikiRecordCastSafe */
        $multi=fn($v)=>str_replace("\n","\n  ",trim(str_replace(["\r\n","\r"],"\n",sstr($v)))); /* wikiRecordCastSafe */
        $lines=['## 決定記録 '.$decisionId,'',
          '- 決定ID: '.$decisionId,
          '- 種別: '.$one($r['kind']),
          '- 結論: '.$multi($r['conclusion']),
          '- 理由: '.$multi($r['reason']),
          '- 適用範囲: '.($one($r['scope'])!==''?$one($r['scope']):$one($r['file'])),
          '- 別名: '.($one($r['aliases'])!==''?$one($r['aliases']):'なし'),
          '- 決定日: '.(preg_match('/^(\d{4}-\d{2}-\d{2})/',sstr($r['created_at']??''),$dm)?$dm[1]:date('Y-m-d')), // wikiDecisionDateStable wikiRecordCastSafe
          '- 有効状態: '.$one($r['state']),
          '- 後継: '.($one($r['successor'])!==''?$one($r['successor']):'なし'),
          '- 出典: '.($one($r['source'])!==''?$one($r['source']):'Wiki検索からの修正提案 #'.$r['id']),
          '- 提案者: '.$one($r['created_by']).' / 承認者: '.$one(session_user())]; // wikiRecordProposerFlat
        return implode("\n",$lines); };
      $wikiField=function(array $b,string $k,int $max,bool $required=false,bool $multi=false){
        // wikiFieldStrict: string only (bool/number must not coerce to '1'/'123');
        // single-line fields reject controls so scope/aliases/successor/source
        // cannot inject extra decision-record lines
        if(isset($b[$k])&&!is_string($b[$k])) json_out(['error'=>$k.'が不正です','error_code'=>'invalid_value'],400) /* phpDynamicFieldCode */;
        $v=trim($b[$k]??'');
        if($multi) $v=str_replace(["\r\n","\r"],"\n",$v);
        if(!mb_check_encoding($v,'UTF-8')
          ||preg_match($multi?'/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/':'/[\x00-\x1F\x7F]/',$v))
          json_out(['error'=>$k.'が不正です','error_code'=>'invalid_value'],400) /* phpDynamicFieldCode */;
        if(mb_strlen($v)>$max) json_out(['error'=>$k.'が長すぎます','error_code'=>'validation'],400) /* phpDynamicFieldCode */;
        if($required&&$v==='') json_out(['error'=>$k.'は必須です','error_code'=>'validation'],400) /* phpDynamicFieldCode */;
        return $v; };
      if($api==='wiki_propose'){
        if($_SERVER['REQUEST_METHOD']!=='POST') json_out(['error'=>'Wiki提案の作成はPOSTでのみ実行できます','error_code'=>'method_not_allowed'],405) /* phpMethodCode */;
        $b=body();
        $file=$wikiField($b,'file',300,true);
        $kind=$wikiField($b,'kind',20,true);
        if(!in_array($kind,['訂正','補完','別名追加','失効','後継指定'],true)) json_out(['error'=>'種別（kind）が不正です','error_code'=>'invalid_value'],400) /* phpInvalidValueCode */;
        $state=$wikiField($b,'state',20);
        if($state==='') $state=($kind==='失効'?'失効':'有効');
        if(!in_array($state,['有効','失効','アーカイブ'],true)) json_out(['error'=>'状態（state）が不正です','error_code'=>'invalid_value'],400) /* phpInvalidValueCode */;
        $row=['file'=>$file,'kind'=>$kind,
          'conclusion'=>$wikiField($b,'conclusion',4000,true,true),
          'reason'=>$wikiField($b,'reason',2000,true,true),
          'scope'=>$wikiField($b,'scope',300),'aliases'=>$wikiField($b,'aliases',300),
          'state'=>$state,'successor'=>$wikiField($b,'successor',300),
          'source'=>$wikiField($b,'source',300)];
        $baseHash=$wikiField($b,'base_hash',64,true);
        if(!preg_match('/^[a-f0-9]{64}$/',$baseHash)) json_out(['error'=>'基準ハッシュが不正です','error_code'=>'invalid_hash'],400) /* phpInvalidHashCode */;
        $lock=$wikiLock();
        [$real,$text,$hash]=$wikiResolve($file);
        if(!hash_equals($hash,$baseHash)) json_out(['error'=>'競合: 本文が更新されています。再読込してください','error_code'=>'wiki_conflict'],409) /* phpStageCode */;
        $db=wdb();
        // wikiDedupeBeforeCap: identical pending proposal returns existing id
        // even when the pending cap is full (it adds no new row)
        $dup=$db->prepare("SELECT id,substr(created_by,1,100) AS created_by,substr(created_at,1,32) AS created_at FROM wiki_proposals WHERE status='pending' AND file=? AND kind=? AND conclusion=? AND reason=? AND scope=? AND aliases=? AND state=? AND successor=? AND source=? AND base_hash=? ORDER BY id LIMIT 1"); /* wikiDupRowBounded */
        $dup->execute([$row['file'],$row['kind'],$row['conclusion'],$row['reason'],$row['scope'],$row['aliases'],$row['state'],$row['successor'],$row['source'],$baseHash]);
        $dupRow=$dup->fetch(PDO::FETCH_ASSOC); $dup->closeCursor();
        if($dupRow){ $row['id']=max(0,inum($dupRow['id'],0)); /* wikiListIdStrict wikiDupRowBounded */ $row['created_by']=sstr($dupRow['created_by']??''); $row['created_at']=sstr($dupRow['created_at']??''); // wikiDecisionDateStable
          $dupDate=preg_match('/^(\d{4})-(\d{2})-(\d{2})/',sstr($dupRow['created_at']??''),$dm) /* wikiRecordCastSafe */
            ?$dm[1].$dm[2].$dm[3]:date('Ymd'); // wikiDecisionIdStable
          json_out(['ok'=>true,'id'=>max(0,inum($dupRow['id'],0)),'status'=>'pending','duplicate'=>true, /* wikiListIdStrict */
            'preview'=>$wikiRecord($row,'MAGI-K-'.$dupDate.'-'.str_pad((string)max(0,inum($dupRow['id'],0)),4,'0',STR_PAD_LEFT))]); } /* wikiListIdStrict */
        $wpSt=$db->prepare("SELECT COUNT(*) FROM wiki_proposals WHERE status='pending'"); $wpSt->execute(); $wpPending=inum($wpSt->fetchColumn()) /* countFetchStrict */; $wpSt->closeCursor(); /* wikiPendingCursorFix: the backlog check must release its cursor explicitly, not rely on the anonymous query() statement being destroyed */
        if($wpPending>=100)
          json_out(['error'=>'提案が多すぎます','error_code'=>'proposal_rate_limit'],429) /* phpRateCode */;
        $db->prepare("INSERT INTO wiki_proposals(file,kind,conclusion,reason,scope,aliases,state,successor,source,base_hash,status,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,'pending',?,datetime('now','+9 hours'))")
          ->execute([$row['file'],$row['kind'],$row['conclusion'],$row['reason'],$row['scope'],$row['aliases'],$row['state'],$row['successor'],$row['source'],$baseHash,session_user()]);
        $id=inum($db->lastInsertId()) /* lastInsertStrict */; $row['id']=$id; $row['created_by']=session_user();
        $ca=$db->prepare("SELECT substr(created_at,1,32) FROM wiki_proposals WHERE id=?"); // wikiPreviewCreatedAt wikiCreatedBounded
        $ca->execute([$id]); $row['created_at']=sstr($ca->fetchColumn()); /* wikiCreatedBounded */ $ca->closeCursor();
        $newDate=preg_match('/^(\d{4})-(\d{2})-(\d{2})/',$row['created_at'],$dm)
          ?$dm[1].$dm[2].$dm[3]:date('Ymd'); // wikiPreviewCreatedAt
        audit('wiki.propose',$file.' #'.$id);
        json_out(['ok'=>true,'id'=>$id,'status'=>'pending',
          'preview'=>$wikiRecord($row,'MAGI-K-'.$newDate.'-'.str_pad(sstr($id) /* stringIdStrict */,4,'0',STR_PAD_LEFT))]);
      }
      if($api==='wiki_proposals'){
        if(isset($_GET['file'])&&!is_string($_GET['file'])) json_out(['error'=>'提案一覧のWikiファイル指定の型が不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */; // wikiListFileTypeStrict
        $file=sstr($_GET['file']??'');
        $db=wdb();
        if($file!==''){ if($wikiFileBad($file)) json_out(['error'=>'提案一覧のWikiファイル指定の形式が不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */; // wikiListFileFormatOnly
          $st=$db->prepare("SELECT /*wikiProposalsLimit100*/ id,substr(file,1,500) AS file,substr(kind,1,32) AS kind,substr(conclusion,1,4000) AS conclusion,substr(reason,1,4000) AS reason,substr(scope,1,1000) AS scope,substr(aliases,1,1000) AS aliases,substr(state,1,32) AS state,substr(successor,1,500) AS successor,substr(source,1,1000) AS source,substr(base_hash,1,64) AS base_hash,substr(status,1,32) AS status,substr(decision_id,1,64) AS decision_id,substr(created_by,1,100) AS created_by,substr(created_at,1,32) AS created_at,substr(decided_by,1,100) AS decided_by,substr(decided_at,1,32) AS decided_at FROM wiki_proposals /* wikiProposalsListBounded */ WHERE file=? ORDER BY (status='pending') DESC,id DESC LIMIT 101"); // wikiListExactCap
          $st->execute([$file]);
        } else {
          $st=$db->prepare("SELECT /*wikiProposalsLimit100*/ id,substr(file,1,500) AS file,substr(kind,1,32) AS kind,substr(conclusion,1,4000) AS conclusion,substr(reason,1,4000) AS reason,substr(scope,1,1000) AS scope,substr(aliases,1,1000) AS aliases,substr(state,1,32) AS state,substr(successor,1,500) AS successor,substr(source,1,1000) AS source,substr(base_hash,1,64) AS base_hash,substr(status,1,32) AS status,substr(decision_id,1,64) AS decision_id,substr(created_by,1,100) AS created_by,substr(created_at,1,32) AS created_at,substr(decided_by,1,100) AS decided_by,substr(decided_at,1,32) AS decided_at FROM wiki_proposals /* wikiProposalsListBounded */ ORDER BY (status='pending') DESC,id DESC LIMIT 101") /* wikiListPrepareFix: the unfiltered list branch must use the same prepared-statement form as the filtered branch */; $st->execute();
        }
        $rows=[]; foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r){
          $r['id']=max(0,inum($r['id'],0)); $rows[]=$r; } /* wikiListIdStrict */ $st->closeCursor(); /* wikiListCursorFix: the list read must release its cursor explicitly on both the prepared and the query() branch */
        $trunc=count($rows)>100; if($trunc) $rows=array_slice($rows,0,100); // wikiListExactCap
        json_out(['ok'=>true,'proposals'=>$rows,'truncated'=>$trunc]); // wikiListExactCap
      }
      if($api==='wiki_proposal_action'){
        if($_SERVER['REQUEST_METHOD']!=='POST') json_out(['error'=>'Wiki提案の承認・却下はPOSTでのみ実行できます','error_code'=>'method_not_allowed'],405) /* phpMethodCode */;
        $b=body(); $id=inum($b['id']??0); $action=sstr($b['action']??'');
        if($id<=0||!in_array($action,['approve','reject'],true)) json_out(['error'=>'操作（action）が不正です','error_code'=>'invalid_value'],400) /* phpInvalidValueCode */;
        $lock=$wikiLock(); $db=wdb();
        $db->exec('BEGIN IMMEDIATE');
        try{
          $st=$db->prepare("SELECT id,substr(file,1,300) AS file,substr(kind,1,20) AS kind,substr(conclusion,1,4000) AS conclusion,substr(reason,1,2000) AS reason,substr(scope,1,300) AS scope,substr(aliases,1,300) AS aliases,substr(state,1,20) AS state,substr(successor,1,300) AS successor,substr(source,1,300) AS source,substr(base_hash,1,64) AS base_hash,substr(status,1,32) AS status,substr(created_by,1,100) AS created_by,substr(created_at,1,32) AS created_at FROM wiki_proposals WHERE id=?"); $st->execute([$id]); /* wikiApproveRowBounded: SELECT * loaded tampered fields whole */
          $r=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
          if(!$r){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi wiki action rollback error stage=not_found class='.get_class($rbE)); throw $rbE; } /* wikiActionRollbackStageLog */ json_out(['error'=>'提案が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; }
          if($r['status']!=='pending'){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi wiki action rollback error stage=already_processed class='.get_class($rbE)); throw $rbE; } /* wikiActionRollbackStageLog */ json_out(['error'=>'この提案は既に承認または却下済みです','error_code'=>'already_processed'],409) /* phpStageCode */; }
          if($action==='reject'){
            $rej=$db->prepare("UPDATE wiki_proposals SET status='rejected',decided_by=?,decided_at=datetime('now','+9 hours') WHERE id=? AND status='pending'"); // wikiRejectRowCount
            $rej->execute([session_user(),$id]);
            if($rej->rowCount()!==1){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi wiki action rollback error stage=reject_processed class='.get_class($rbE)); throw $rbE; } /* wikiActionRollbackStageLog */ json_out(['error'=>'この提案は処理済みのため却下できません','error_code'=>'already_processed'],409) /* phpStageCode */; }
            $db->exec('COMMIT'); audit('wiki.reject',$r['file'].' #'.$id);
            json_out(['ok'=>true,'id'=>$id,'status'=>'rejected']);
          }
          [$real,$text,$hash]=$wikiResolve($r['file']);
          if(!hash_equals($hash,sstr($r['base_hash']??''))){ /* wikiApproveRestoreCastSafe */
            try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi wiki action rollback error stage=wiki_conflict class='.get_class($rbE)); throw $rbE; } /* wikiActionRollbackStageLog */
            json_out(['error'=>'競合: 提案後に本文が更新されています','error_code'=>'wiki_conflict'],409) /* phpStageCode */; }
          $decDate=preg_match('/^(\d{4})-(\d{2})-(\d{2})/',sstr($r['created_at']??''),$dm) /* wikiApproveRestoreCastSafe */
            ?$dm[1].$dm[2].$dm[3]:date('Ymd'); // wikiDecisionIdStable
          $decisionId='MAGI-K-'.$decDate.'-'.str_pad(sstr($id) /* stringIdStrict */,4,'0',STR_PAD_LEFT);
          $base=rtrim($text); // wikiApproveEmptyPage
          $newText=($base===''?'':$base."\n\n").$wikiRecord($r,$decisionId)."\n"; // wikiApproveEmptyPage
          if(strlen($newText)>524288){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi wiki action rollback error stage=too_large class='.get_class($rbE)); throw $rbE; } /* wikiActionRollbackStageLog */ json_out(['error'=>'提案反映後のWikiファイルが大きすぎます（上限512KB）','error_code'=>'too_large'],413) /* phpTooLargeCode */; }
          $backup=$wikiBackup($r['file'],$text);
          if($backup===null){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi wiki action rollback error stage=version_save class='.get_class($rbE)); throw $rbE; } /* wikiActionRollbackStageLog */ json_out(['error'=>'提案承認前の旧版の保存に失敗しました','error_code'=>'version_save'],500) /* phpLockWriteCode */; }
          if(!atomic_write_file($real,$newText)){ @unlink($WEBUI_DATA.'/wiki-history/'.$backup); // wikiBackupOrphanCleanup
            try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi wiki action rollback error stage=write_failed class='.get_class($rbE)); throw $rbE; } /* wikiActionRollbackStageLog */ json_out(['error'=>'提案承認内容のWikiへの書込に失敗しました','error_code'=>'write_failed'],500) /* phpLockWriteCode */; }
          $after=hash('sha256',$newText);
          try{ // wikiApproveCompensate: DB failure must not leave the file
               // changed with the proposal still pending and no history row
            $upd=$db->prepare("UPDATE wiki_proposals SET status='approved',decision_id=?,applied_hash=?,decided_by=?,decided_at=datetime('now','+9 hours') WHERE id=? AND status='pending'");
            $upd->execute([$decisionId,$after,session_user(),$id]);
            if($upd->rowCount()!==1) throw new RuntimeException('proposal update failed');
            $db->prepare("INSERT INTO wiki_history(file,action,proposal_id,backup,before_hash,after_hash,actor,reason,created_at) VALUES(?,?,?,?,?,?,?,?,datetime('now','+9 hours'))")
              ->execute([$r['file'],'approve',$id,$backup,$hash,$after,session_user(),mb_substr(sstr($r['reason']??''),0,500)]); /* wikiApproveRestoreCastSafe */
            $db->exec('COMMIT');
          }catch(Throwable $e2){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e3){ error_log('magi cleanup/rollback error class='.get_class($e3)); } /* phpRollbackLog */
            if(atomic_write_file($real,$text)) // wikiCompensateKeepBackup
              @unlink($WEBUI_DATA.'/wiki-history/'.$backup); // wikiBackupOrphanCleanup
            else error_log('magi wiki approve compensate error file='.mb_substr(sstr($r['file']??''),0,200)); /* wikiApproveCompensateLog: a failed compensation write leaves the file changed while the proposal stays pending; that divergence must leave a trace */
            throw $e2; }
          audit('wiki.approve',$r['file'].' #'.$id.' '.$decisionId);
          json_out(['ok'=>true,'id'=>$id,'status'=>'approved','decision_id'=>$decisionId,'hash'=>$after]);
        }catch(Throwable $e){
          try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */
          throw $e; }
      }
      if($api==='wiki_history'){
        if(isset($_GET['file'])&&!is_string($_GET['file'])) json_out(['error'=>'履歴取得のWikiファイル指定の型が不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */; // wikiListFileTypeStrict
        $file=sstr($_GET['file']??'');
        if($file===''||$wikiFileBad($file)) json_out(['error'=>'履歴取得のWikiファイル指定の形式が不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */; // wikiListFileFormatOnly
        $st=wdb()->prepare("SELECT /*wikiHistoryLimit200*/ id,substr(file,1,500) AS file,substr(action,1,32) AS action,proposal_id,(backup<>'') AS has_backup,substr(before_hash,1,64) AS before_hash,substr(after_hash,1,64) AS after_hash,substr(actor,1,100) AS actor,substr(reason,1,500) AS reason,substr(created_at,1,32) AS created_at FROM wiki_history WHERE file=? ORDER BY id DESC LIMIT 201"); // wikiListExactCap wikiHistoryListBounded
        $st->execute([$file]); $histRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* wikiHistoryCursorFix: the history list read must release its cursor explicitly before the row normalization and response assembly that follow */ $rows=[];
        foreach($histRows as $r){ $r['id']=max(0,inum($r['id'],0)); /* wikiListIdStrict */
          $r['has_backup']=inum($r['has_backup'],0)===1;
          $r['proposal_id']=$r['proposal_id']===null?null:(inum($r['proposal_id'],-1)>=0?inum($r['proposal_id'],-1):null); $rows[]=$r; }
        $trunc=count($rows)>200; if($trunc) $rows=array_slice($rows,0,200); // wikiListExactCap
        json_out(['ok'=>true,'history'=>$rows,'truncated'=>$trunc]); // wikiListExactCap
      }
      if($api==='wiki_restore'){
        if($_SERVER['REQUEST_METHOD']!=='POST') json_out(['error'=>'Wiki履歴の復元はPOSTでのみ実行できます','error_code'=>'method_not_allowed'],405) /* phpMethodCode */;
        $b=body(); $hid=inum($b['history_id']??0);
        if($hid<=0) json_out(['error'=>'履歴IDが不正です','error_code'=>'invalid_value'],400) /* phpInvalidValueCode */;
        $lock=$wikiLock(); $db=wdb();
        $st=$db->prepare("SELECT id,substr(file,1,500) AS file,proposal_id,substr(backup,1,200) AS backup,substr(before_hash,1,64) AS before_hash FROM wiki_history WHERE id=?"); $st->execute([$hid]); /* wikiRestoreRowBounded */
        $r=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if(!$r) json_out(['error'=>'履歴が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
        $backupName=basename(sstr($r['backup']??'')); /* wikiApproveRestoreCastSafe */
        $histDir=realpath($WEBUI_DATA.'/wiki-history');
        if($histDir===false||$backupName===''||is_link($histDir.'/'.$backupName)) json_out(['error'=>'Wiki履歴の保存先または版が見つかりません','error_code'=>'version_not_found'],404) /* phpVersionCode */;
        $backupReal=realpath($histDir.'/'.$backupName);
        // wikiRestoreMissingBackup404: check false before filesize()
        // (strict_types makes filesize(false) a TypeError, not a 404)
        if($backupReal===false||!str_starts_with($backupReal,$histDir.'/'))
          json_out(['error'=>'Wiki履歴の版ファイルが見つかりません','error_code'=>'version_not_found'],404) /* phpVersionCode */; // wikiRestoreMissingBackup404
        // wikiRestoreBigBackup: a backup taken from an oversized current
        // page (up to 2MiB) must itself be restorable
        $backupSize=inum(@filesize($backupReal)) /* filesizeStrict */;
        if($backupSize>2097152) json_out(['error'=>'Wiki履歴の版が大きすぎます（上限2MB）','error_code'=>'version_not_found'],404) /* phpVersionCode */;
        $restoreText=@file_get_contents($backupReal,false,null,0,2097153); // wikiRestoreReadOverflow
        if($restoreText===false||strlen($restoreText)>2097152||strlen($restoreText)!==$backupSize) json_out(['error'=>'Wiki履歴の版を読み込めませんでした','error_code'=>'version_not_found'],404) /* phpVersionCode */; // wikiRestoreReadOverflow
        // wikiRestoreHashCheck: backup content must match the recorded hash
        if(!hash_equals(sstr($r['before_hash']??''),hash('sha256',$restoreText))) /* wikiApproveRestoreCastSafe */
          json_out(['error'=>'版が壊れています','error_code'=>'version_corrupt'],409) /* phpStageCode */;
        $file=sstr($r['file']??''); /* wikiApproveRestoreCastSafe */
        if($wikiFileBad($file)) json_out(['error'=>'履歴復元のWikiファイル指定が不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */;
        $target=$wikiReal.'/'.$file; $segPath=$wikiReal;
        foreach(explode('/',$file) as $sg){ $segPath.='/'.$sg;
          if(is_link($segPath)) json_out(['error'=>'復元対象のWikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; }
        $missing=false; $text=null; $hash='';
        if(is_file($target)&&inum(@filesize($target)) /* filesizeStrict */>524288){
          // wikiRestoreOversizedCurrent: a page that grew past the normal cap
          // must still be restorable to a smaller recorded version
          $sz=inum(@filesize($target)) /* filesizeStrict */;
          if($sz>2097152) json_out(['error'=>'復元対象の現在Wikiファイルが大きすぎます（上限2MB）','error_code'=>'too_large'],413) /* phpTooLargeCode */;
          $real=realpath($target);
          if($real===false||!str_starts_with($real,$wikiReal.'/')) json_out(['error'=>'復元対象のWikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
          $text=@file_get_contents($real,false,null,0,2097153); // wikiRestoreReadOverflow
          if($text===false||strlen($text)>2097152||strlen($text)!==$sz) json_out(['error'=>'復元対象のWikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; // wikiRestoreReadOverflow
          $hash=hash('sha256',$text);
        }
        elseif(is_file($target)){ [$real,$text,$hash]=$wikiResolve($file); }
        else{ // wikiRestoreMissing: recreate a deleted page from history
          if(file_exists($target)) json_out(['error'=>'復元対象のWikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
          $parent=realpath(dirname($target));
          if($parent===false||($parent!==$wikiReal&&!str_starts_with($parent,$wikiReal.'/')))
            json_out(['error'=>'復元対象のWikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
          $real=$parent.'/'.basename($file); $missing=true; }
        if(!$missing&&hash_equals($hash,hash('sha256',$restoreText))) json_out(['error'=>'既にその版です','error_code'=>'same_version'],409) /* phpVersionCode */;
        $backup=$missing?'':$wikiBackup($file,sstr($text)); /* wikiApproveRestoreCastSafe */
        if($backup===null) json_out(['error'=>'履歴復元前の旧版の保存に失敗しました','error_code'=>'version_save'],500) /* phpLockWriteCode */;
        if(!atomic_write_file($real,$restoreText)){ if($missing) @unlink($real);
          if($backup!=='') @unlink($WEBUI_DATA.'/wiki-history/'.$backup); // wikiBackupOrphanCleanup
          json_out(['error'=>'復元内容のWikiへの書込に失敗しました','error_code'=>'write_failed'],500) /* phpLockWriteCode */; }
        $after=hash('sha256',$restoreText);
        try{ // wikiRestoreCompensate
          $db->prepare("INSERT INTO wiki_history(file,action,proposal_id,backup,before_hash,after_hash,actor,reason,created_at) VALUES(?,?,?,?,?,?,?,?,datetime('now','+9 hours'))")
            ->execute([$file,'restore',$r['proposal_id'],$backup,$hash,$after,session_user(),'history #'.$hid.' へ復元']);
        }catch(Throwable $e){ $restored=$missing?@unlink($real):atomic_write_file($real,sstr($text)); // wikiCompensateKeepBackup wikiApproveRestoreCastSafe
          if(!$restored) error_log('magi wiki restore compensate error file='.mb_substr(sstr($r['file']??''),0,200)); /* wikiRestoreCompensateLog: a failed compensation leaves the restored content in place with no history row; that divergence must leave a trace */
          if($restored&&$backup!=='') @unlink($WEBUI_DATA.'/wiki-history/'.$backup); // wikiBackupOrphanCleanup
          throw $e; }
        audit('wiki.restore',$r['file'].' history #'.$hid);
        json_out(['ok'=>true,'file'=>$r['file'],'hash'=>$after]);
      }
      if($api==='wiki_file'){
        if(isset($_GET['file'])&&!is_scalar($_GET['file'])) json_out(['error'=>'本文取得のWikiファイル指定の型が不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */; // wikiBadFileType
        $file=sstr($_GET['file']??'');
        $badFile=$file===''||mb_strlen($file)>300||!preg_match('/\.md$/i',$file)
          ||str_contains($file,"\\")||preg_match('/[\x00-\x1F\x7F]/',$file);
        if(!$badFile) foreach(explode('/',$file) as $sg){ // wikiFileSegCheck
          if($sg===''||str_starts_with($sg,'.')){ $badFile=true; break; } }
        if($badFile) json_out(['error'=>'本文取得のWikiファイル指定の形式が不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */;
        $path=$wikiReal.'/'.$file;
        $segPath=$wikiReal; foreach(explode('/',$file) as $sg){ $segPath.='/'.$sg; // wikiSymlinkSeg
          if(is_link($segPath)) json_out(['error'=>'本文取得対象のWikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; }
        if(!is_file($path)) json_out(['error'=>'本文取得対象のWikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
        $real=realpath($path);
        if($real===false||!str_starts_with($real,$wikiReal.'/')) json_out(['error'=>'本文取得対象のWikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
        if(inum(@filesize($real)) /* filesizeStrict */>524288) json_out(['error'=>'本文取得のWikiファイルが大きすぎます（上限512KB）','error_code'=>'too_large'],413) /* phpTooLargeCode */;
        $text=@file_get_contents($real,false,null,0,524289); // wikiReadCap wikiFileReadOverflow
        if($text===false) json_out(['error'=>'本文取得対象のWikiファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; // wikiReadFail
        if(strlen($text)>524288) json_out(['error'=>'本文取得のWikiファイル読込内容が大きすぎます（上限512KB）','error_code'=>'too_large'],413) /* phpTooLargeCode */; // wikiFileReadOverflow
        json_out(['ok'=>true,'file'=>$file,'title'=>$wikiTitle($file,$text),'hash'=>hash('sha256',$text),
          'content'=>mb_substr($text,0,100000),'truncated'=>mb_strlen($text)>100000,
          'updated_at'=>wiki_mtime_str($real) /* wikiMtimeSafe */]);
      }
      if(isset($_GET['q'])&&!is_scalar($_GET['q'])) json_out(['error'=>'Wiki検索語の形式が不正です','error_code'=>'invalid_query'],400) /* phpInvalidQueryCode */; // wikiBadQ
      $q=preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u','',sstr($_GET['q']??''))??''; // wikiTrimQ
      if(!mb_check_encoding($q,'UTF-8')) json_out(['error'=>'Wiki検索語の文字コードが不正です（UTF-8で入力してください）','error_code'=>'invalid_query'],400) /* phpInvalidQueryCode */;
      if(mb_strlen($q)>100) json_out(['error'=>'検索語が長すぎます','error_code'=>'invalid_query'],400) /* phpInvalidQueryCode */;
      $terms=[]; $seenTerms=[];
      foreach(preg_split('/[\s\x{3000}]+/u',$q)?:[] as $t){ // wikiTermDedupe
        if($t==='') continue; $k=mb_strtolower($t);
        if(isset($seenTerms[$k])) continue; $seenTerms[$k]=true; $terms[]=$t; }
      if(count($terms)>8) json_out(['error'=>'検索語が多すぎます','error_code'=>'invalid_query'],400) /* phpInvalidQueryCode */;
      $results=[];
      foreach($wikiFiles() as $f){
        $text=sstr(@file_get_contents($f['path'],false,null,0,524289)); // wikiReadCap wikiSearchReadOverflow wikiSearchTextCastSafe
        if(strlen($text)>524288){ $wikiTruncated=true; continue; } // wikiSearchReadOverflow
        if($text==='' && inum(@filesize($f['path'])) /* filesizeStrict */>0){ $wikiTruncated=true; continue; } // wikiEmptyFile wikiSearchReadOverflow
        $title=$wikiTitle($f['rel'],$text);
        if(!$terms){
          $results[]=['file'=>$f['rel'],'title'=>$title,'score'=>0,'hits'=>0,'line'=>0, // wikiEmptyLineZero
            'snippet'=>mb_substr(preg_replace('/\s+/u',' ',trim(preg_replace('/^#.*$/m','',$text,1)))??'',0,160),
            'updated_at'=>wiki_mtime_str($f['path']) /* wikiMtimeSafe */];
          continue;
        }
        $score=0; $hits=0; $firstPos=null; $ok=true; $lower=mb_strtolower($text);
        foreach($terms as $t){
          $inTitle=mb_stripos($title,$t)!==false||mb_stripos($f['rel'],$t)!==false;
          $count=mb_substr_count($lower,mb_strtolower($t));
          if(!$inTitle && $count===0){ $ok=false; break; }
          if($inTitle) $score+=50;
          $hits+=$count; $score+=min(30,$count*3);
          $pos=mb_stripos($text,$t);
          if($pos!==false&&($firstPos===null||$pos<$firstPos)) $firstPos=$pos;
        }
        if(!$ok) continue;
        $line=$firstPos===null?0:substr_count(mb_substr($text,0,$firstPos),"\n")+1; // wikiTitleOnlyLineZero
        if($firstPos===null) $firstPos=0;
        $start=max(0,$firstPos-60);
        $snippet=preg_replace('/\s+/u',' ',mb_substr($text,$start,220))??'';
        $results[]=['file'=>$f['rel'],'title'=>$title,'score'=>$score,'hits'=>$hits,'line'=>$line,
          'snippet'=>($start>0?'…':'').trim($snippet).(($start+220)<mb_strlen($text)?'…':''), // wikiSnippetCut
          'updated_at'=>wiki_mtime_str($f['path']) /* wikiMtimeSafe */];
      }
      if($terms) usort($results,function($a,$b){ $c=$b['score']<=>$a['score'];
        return $c!==0?$c:strcmp($a['file'],$b['file']); });
      else usort($results,fn($a,$b)=>strcmp($a['file']==='index.md'?'':$a['file'],$b['file']==='index.md'?'':$b['file']));
      $total=count($results);
      json_out(['ok'=>true,'q'=>$q,'terms'=>$terms,'total'=>$total,'truncated'=>$wikiTruncated,
        'results'=>array_slice($results,0,50)]);
    }
    if($api==='mentions'){
      if(!is_operator()) json_out(['ok'=>true,'synced_at'=>'','items'=>[]]);
      // mentionsJsonCap: a runaway sync file must not be decoded whole
      $mp=$WEBUI_DATA.'/mentions.json';
      $d=json_bounded_file($mp,1048576); // mentionsReadCap mentionsOverflow
      if(!is_array($d)&&is_file($mp)&&!is_link($mp)) error_log('magi mentions sync load error'); /* phpMentionsLoadLog: an unreadable sync file must not look like an empty sync */
      $items=[]; $scanned=0; foreach(is_array($d['items']??null)?$d['items']:[] as $it){ if(++$scanned>500) break; if(!is_array($it)) continue;
        $url=mb_substr(sstr($it['url']??''),0,500); if($url!=='' && !preg_match('#^https://(j2binc\.slack\.com|app\.notion\.com)/#',$url)) $url='';
        $items[]=['source'=>mb_substr(sstr($it['source']??''),0,20),'kind'=>mb_substr(sstr($it['kind']??''),0,20),
          'place'=>mb_substr(sstr($it['place']??''),0,80),'from'=>mb_substr(sstr($it['from']??''),0,60),
          'text'=>mb_substr(sstr($it['text']??''),0,200),'time'=>mb_substr(sstr($it['time']??''),0,30),'url'=>$url];
        if(count($items)>=40) break; }
      json_out(['ok'=>true,'synced_at'=>mb_substr(sstr($d['synced_at']??''),0,30),'items'=>$items]);
    }
    if($api==='calendar'){
      if(!is_operator()) json_out(['ok'=>true,'synced_at'=>'','days'=>14,'connected'=>false,'events'=>[]]);
      // calendarJsonCap: same bound as mentions sync
      $cp=$WEBUI_DATA.'/calendar.json';
      $d=json_bounded_file($cp,1048576); // calendarReadCap calendarOverflow
      if(!is_array($d)&&is_file($cp)&&!is_link($cp)) error_log('magi calendar sync load error'); /* phpCalendarLoadLog */
      $validDt=function($v){ $v=mb_substr(sstr($v),0,25);
        // calDtAnchor: trailing garbage must not pass as a datetime
        if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)?$/',$v,$m)) return '';
        if(!checkdate(inum($m[2]??null) /* dateCastStrict */,inum($m[3]??null) /* dateCastStrict */,inum($m[1]??null) /* dateCastStrict */)) return '';
        if(isset($m[4])&&$m[4]!==''&&(inum($m[4]??null) /* dateCastStrict */>23||inum($m[5]??null) /* dateCastStrict */>59||(isset($m[6])&&$m[6]!==''&&inum($m[6]??null) /* dateCastStrict */>59))) return '';
        return isset($m[4])&&$m[4]!=='' ? sprintf('%s-%s-%s %s:%s:%02d',$m[1],$m[2],$m[3],$m[4],$m[5],inum($m[6]??null) /* dateCastStrict */) : $m[1].'-'.$m[2].'-'.$m[3]; };
      $events=[]; $seen=[]; $scanned=0; foreach(is_array($d['events']??null)?$d['events']:[] as $ev){ if(++$scanned>500) break; if(!is_array($ev)) continue;
        $start=$validDt($ev['start']??''); if($start==='') continue;
        $end=$validDt($ev['end']??''); if($end!==''&&$end<=$start) $end='';
        $row=['title'=>mb_substr(sstr($ev['title']??''),0,120),'start'=>$start,
          'end'=>$end,'all_day'=>boolval_strict($ev['all_day']??false,false),
          'calendar'=>mb_substr(sstr($ev['calendar']??''),0,40),'location'=>mb_substr(sstr($ev['location']??''),0,60)];
        $key=$row['title'].'|'.$row['start'].'|'.$row['end'].'|'.$row['calendar'];
        if(isset($seen[$key])) continue; $seen[$key]=true; $events[]=$row; }
      usort($events,function($a,$b){ $c=strcmp($a['start'],$b['start']); return $c!==0?$c:strcmp($a['title'],$b['title']); });
      $events=array_slice($events,0,100);
      json_out(['ok'=>true,'synced_at'=>mb_substr(sstr(is_array($d)?($d['synced_at']??''):''),0,30),
        'days'=>max(1,min(31,inum(is_array($d)?($d['days']??14):14,14))),
        'connected'=>is_array($d)?boolval_strict($d['connected']??true,true):false,'events'=>$events]);
    }

    if($api==='news'){
      if(!is_operator()) json_out(['ok'=>true,'generated_at'=>'','items'=>[]]);
      // newsJsonCap: headlines file is small; bound it like the other sync files
      $np=$WEBUI_DATA.'/news-headlines.json';
      $d=json_bounded_file($np,262144); // newsReadCap newsOverflow
      if(!is_array($d)&&is_file($np)&&!is_link($np)) error_log('magi news headlines load error'); /* phpNewsLoadLog: an unreadable headlines file must not look like an empty feed */
      $items=[]; foreach(is_array($d['items']??null)?$d['items']:[] as $it){ if(!is_array($it)) continue;
        $kind=sstr($it['kind']??''); if(!in_array($kind,['news','event','anime','food','season'],true)) continue;
        $title=mb_substr(sstr($it['title']??''),0,80); if($title==='') continue;
        $items[]=['kind'=>$kind,'title'=>$title,'note'=>mb_substr(sstr($it['note']??''),0,20),'source'=>mb_substr(sstr($it['source']??''),0,20)];
        if(count($items)>=12) break; }
      json_out(['ok'=>true,'generated_at'=>mb_substr(sstr(is_array($d)?($d['generated_at']??''):''),0,30),'items'=>$items]);
    }
    if($api==='gen_history'){
      // Generation history (商売要素としての履歴): images from chat,
      // voice generations, and Remotion movie renders, merged newest
      // first. Period filter via from/to (DATETIME picker, JST).
      // Access: own items, plus chats/renders in projects I belong to.
      global $MOVIE_RENDER_DIR;
      $parseDt=function($v,$end=false){ $v=trim(sstr($v)); if($v==='') return null;
        if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/',$v,$m)) return false;
        if(!checkdate(inum($m[2]??null) /* dateCastStrict */,inum($m[3]??null) /* dateCastStrict */,inum($m[1]??null) /* dateCastStrict */)||inum($m[4]??null) /* dateCastStrict */>23||inum($m[5]??null) /* dateCastStrict */>59
          ||(isset($m[6])&&$m[6]!==''&&inum($m[6]??null) /* dateCastStrict */>59)) return false;
        $sec=(isset($m[6])&&$m[6]!=='')?inum($m[6]??null) /* dateCastStrict */:($end?59:0);
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d',inum($m[1]??null) /* dateCastStrict */,inum($m[2]??null) /* dateCastStrict */,inum($m[3]??null) /* dateCastStrict */,
          inum($m[4]??null) /* dateCastStrict */,inum($m[5]??null) /* dateCastStrict */,$sec); };
      $from=$parseDt($_GET['from']??''); $to=$parseDt($_GET['to']??'',true);
      if($from===false||$to===false) json_out(['error'=>'期間の指定が不正です','error_code'=>'invalid_query'],400) /* phpInvalidQueryCode */;
      if($from!==null&&$to!==null&&$from>$to) json_out(['error'=>'開始が終了より後です','error_code'=>'invalid_query'],400) /* phpInvalidQueryCode */;
      $kind=sstr($_GET['kind']??'all');
      if(!in_array($kind,['all','image','voice','movie'],true)) json_out(['error'=>'種別が不正です','error_code'=>'invalid_value'],400) /* phpInvalidValueCode */;
      $shiftDay=function($v,$days){ /* genHistStrtotimeSafe: strtotime() false on out-of-range years must not widen to 1969 */
        $d=DateTimeImmutable::createFromFormat('Y-m-d H:i:s',$v,new DateTimeZone('Asia/Tokyo'));
        return $d===false?$v:$d->modify(($days<0?'-':'+').abs($days).' days')->format('Y-m-d H:i:s'); };
      $me=session_user(); $db=wdb(); $items=[];
      // Provider/model/credit snapshot per generation (FAL-ready shape:
      // provider + model + credits_consumed/balance on every item).
      $creditLog=[]; $taskModel=[];
      try{ $q=qdb();
        $clSt2=$q->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name='credit_log'"); $clSt2->execute(); $hasCreditLog=$clSt2->fetchColumn(); $clSt2->closeCursor(); /* genHistCreditLogCursorFix: same explicit cursor release as the consumption existence check */
        if($hasCreditLog){
          $creditUntil=$to??(new DateTimeImmutable('now',new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
          $st=$q->prepare("SELECT substr(recorded_at,1,32) AS recorded_at,substr(provider,1,40) AS provider,credits_balance,used_percent FROM credit_log /* creditLogColsBounded */ WHERE recorded_at<=? ORDER BY recorded_at DESC,id DESC LIMIT 20000");
          $st->execute([$creditUntil]); $clRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* genHistCreditSeriesCursorFix: the credit_log series read must release its cursor explicitly before the task-model reads that follow */
          foreach(array_reverse($clRows) as $r)
            $creditLog[]=[sstr($r['recorded_at']??''), /* creditLogColsBounded */sstr($r['provider']??'codex'),
              $r['credits_balance']===null?null:min(1.0e12,max(0.0,finite_float($r['credits_balance']))), /* creditsCapStrict */
              $r['used_percent']===null?null:max(0.0,min(100.0,finite_float($r['used_percent'])))];
        }
        $tcSt2=$q->prepare("PRAGMA table_info(tasks)"); $tcSt2->execute(); $tcols=array_column($tcSt2->fetchAll(PDO::FETCH_ASSOC),'name'); $tcSt2->closeCursor(); /* genHistPragmaCursorFix: same explicit cursor release as the consumption schema read */
        if(in_array('model',$tcols,true)){
          // genHistTaskModelPeriod: widen by a day (task starts after chat)
          $tmSql="SELECT id,substr(provider,1,40) AS provider,substr(model,1,120) AS model,credits_consumed FROM tasks"; /* taskModelColsBounded */
          $tmArgs=[]; $tmWhere=[];
          if($from!==null){ $tmWhere[]="created_at>=?"; $tmArgs[]=$shiftDay($from,-1); }
          if($to!==null){ $tmWhere[]="created_at<=?"; $tmArgs[]=$shiftDay($to,1); }
          if($tmWhere) $tmSql.=" WHERE ".implode(' AND ',$tmWhere);
          $tmSql.=" ORDER BY id DESC LIMIT 5000";
          $tmSt=$q->prepare($tmSql); $tmSt->execute($tmArgs); $tmRows=$tmSt->fetchAll(PDO::FETCH_ASSOC); $tmSt->closeCursor(); /* genHistTaskModelCursorFix: the task-model read must release its cursor explicitly before the history assembly that follows */
          foreach($tmRows as $r)
            $tmid=inum($r['id'],-1); if($tmid>0) $taskModel[$tmid]=[ /* genHistIdStrict */'provider'=>mb_substr(sstr($r['provider']??'codex'),0,40),
              'model'=>mb_substr(sstr($r['model']??''),0,120),
              'credits_consumed'=>$r['credits_consumed']===null?null:round(min(1.0e12,max(0.0,finite_float($r['credits_consumed']))),2)]; /* creditsCapStrict */
        }
      }catch(Throwable $e){ error_log('magi generation history model error class='.get_class($e)); } /* phpSilentCatchLog2 */
      // creditAtBinary: per-provider binary search over the snapshot log
      $creditByProvider=[];
      foreach($creditLog as $row) $creditByProvider[$row[1]][]=$row;
      $creditAt=function($t,$provider)use($creditByProvider){
        $rows=$creditByProvider[$provider]??[]; $lo=0; $hi=count($rows)-1; $hit=null;
        while($lo<=$hi){ $mid=intdiv($lo+$hi,2);
          if($rows[$mid][0]<=$t){ $hit=$rows[$mid]; $lo=$mid+1; } else $hi=$mid-1; }
        return $hit; }; $srcTruncated=false;
      $inRange=function($t)use($from,$to){ return ($from===null||$t>=$from)&&($to===null||$t<=$to); };
      $projNames=[]; $gpSt=$db->prepare("SELECT /*genHistProjLimit*/ id,substr(name,1,80) AS name FROM projects LIMIT 500"); $gpSt->execute(); $gpRows=$gpSt->fetchAll(PDO::FETCH_ASSOC); $gpSt->closeCursor(); /* genHistProjNamesCursorFix: the project-name list read must release its cursor explicitly like the other list reads */
      foreach($gpRows as $p)
        $pnid=inum($p['id'],-1); if($pnid>0) $projNames[$pnid]=sstr($p['name']??''); /* genHistIdStrict genHistProjNameBounded */
      if($kind==='all'||$kind==='image'){
        $sql="SELECT id,substr(message,1,500) AS message,substr(images,1,20000) AS images,project_id,substr(created_at,1,32) AS created_at,substr(task_ids,1,2000) AS task_ids,username FROM chat" /* genHistImageRowBounded: unbounded message/images/task_ids must not load whole */
          ." WHERE images IS NOT NULL AND images<>'' AND images<>'[]'"
          ." AND (username=? OR project_id IN (SELECT project_id FROM project_members WHERE username=? AND status='member'))";
        $args=[$me,$me];
        if($from!==null){ $sql.=" AND created_at>=?"; $args[]=$from; }
        if($to!==null){ $sql.=" AND created_at<=?"; $args[]=$to; }
        $sql.=" ORDER BY id DESC LIMIT 501"; // genHistExactCap
        $st=$db->prepare($sql); $st->execute($args);
        $chatRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* genHistChatRowsCursorFix: the chat history read must release its cursor explicitly before the voice read reuses the statement */
        if(count($chatRows)>500){ $srcTruncated=true; $chatRows=array_slice($chatRows,0,500); } // genHistExactCap
        foreach($chatRows as $row){
          // translateOwnGen: member clause must not surface others' translate images
          $rpid=$row['project_id']===null?0:max(0,inum($row['project_id'],-1)); /* genHistPidStrict */
          if($rpid>0 && project_kind($db,$rpid)==='translate' && sstr($row['username']??'')!==$me) continue;
          $imgs=json_decode(sstr($row['images']??''),true); /* genHistCastSafe */ if(!is_array($imgs)&&json_last_error()!==JSON_ERROR_NONE) error_log('magi generation history images parse error chat='.max(0,inum($row['id']??0))); /* phpGenHistParseLog */
          if(!is_array($imgs)) continue;
          $parts=preg_split('/\R/u',sstr($row['message']??'')); /* genHistCastSafe */
          $title=mb_substr(trim(sstr($parts[0]??'')),0,120); /* genHistCastSafe */
          $pid=$row['project_id']===null?0:max(0,inum($row['project_id'],-1)); /* genHistPidStrict */
          $tids=json_decode(sstr($row['task_ids']??''),true); /* genHistCastSafe */ if(!is_array($tids)&&trim(sstr($row['task_ids']??''))!==''&&json_last_error()!==JSON_ERROR_NONE) error_log('magi generation history task_ids parse error chat='.max(0,inum($row['id']??0))); /* phpGenHistParseLog */
          $tm=null; $tConsumed=null; $seenTid=[];
          if(is_array($tids)) foreach($tids as $tidRaw){ $tid=inum($tidRaw);
            if($tid<=0||isset($seenTid[$tid])) continue; $seenTid[$tid]=true;
            if(isset($taskModel[$tid])){ $tm=$taskModel[$tid];
              if($tm['credits_consumed']!==null&&$tm['credits_consumed']>0)
                $tConsumed=($tConsumed??0)+$tm['credits_consumed']; } }
          if($tConsumed!==null) $tConsumed=round($tConsumed,2);
          $imgIdx=0;
          foreach(array_slice($imgs,0,8) as $im){
            if(!is_array($im)) continue;
            $iid=sstr($im['id']??'');
            if(!preg_match('/^[a-f0-9]{32}\.(png|jpg|jpeg|webp|gif)$/',$iid)) continue;
            $items[]=['kind'=>'image','created_at'=>mb_substr(sstr($row['created_at']??''),0,32), /* genHistImageCreatedStrict */
              'provider'=>($tm['provider']??'')!==''?$tm['provider']:'codex',
              'model'=>($tm['model']??'')!==''?$tm['model']:'Codex画像生成（既定モデル）',
              'credits_consumed'=>$imgIdx===0?$tConsumed:null,
              'title'=>$title!==''?$title:'画像','project'=>$projNames[$pid]??'一時チャット',
              'state'=>'done','image_id'=>$iid,'chat_id'=>max(0,inum($row['id'],0)), /* genHistIdStrict */
              'name'=>mb_substr(sstr($im['name']??$iid),0,100)];
            $imgIdx++;
          }
        }
      }
      if($kind==='all'||$kind==='voice'){
        $sql="SELECT id,substr(preset,1,60) AS preset,substr(text,1,200) AS text,size,substr(created_at,1,32) AS created_at FROM voice_generations" /* genHistVoiceColsBounded */
          ." WHERE username=? AND file<>''";
        $args=[$me];
        if($from!==null){ $sql.=" AND created_at>=?"; $args[]=$from; }
        if($to!==null){ $sql.=" AND created_at<=?"; $args[]=$to; }
        $sql.=" ORDER BY id DESC LIMIT 501"; // genHistExactCap
        $st=$db->prepare($sql); $st->execute($args);
        $voiceRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* genHistVoiceRowsCursorFix: the voice history read must release its cursor explicitly before the movie scan that follows */
        if(count($voiceRows)>500){ $srcTruncated=true; $voiceRows=array_slice($voiceRows,0,500); } // genHistExactCap
        foreach($voiceRows as $row){
          $items[]=['kind'=>'voice','created_at'=>mb_substr(sstr($row['created_at']),0,32), /* genHistVoiceCreatedStrict */
            'provider'=>'edge-tts','model'=>mb_substr(sstr($row['preset']),0,60),'credits_consumed'=>null,
            'title'=>mb_substr(trim(sstr($row['text'])),0,120),'project'=>'',
            'state'=>'done','voice_id'=>max(0,inum($row['id'],0)), /* genHistIdStrict */
            'meta'=>mb_substr(sstr($row['preset']),0,60),'size'=>max(0,inum($row['size'],0))]; /* sizeNonNegative genHistIdStrict */
        }
      }
      if($kind==='all'||$kind==='movie'){
        $ghDirInRange=function($dir)use($from,$to){ // genHistDirsStream
          $j=basename($dir); if(!preg_match('/^[0-9]{14}-[a-f0-9]{12}$/',$j)) return false;
          $d=substr($j,0,4).'-'.substr($j,4,2).'-'.substr($j,6,2).' '
            .substr($j,8,2).':'.substr($j,10,2).':'.substr($j,12,2);
          // job id time is creation time; allow 1 day slack for meta created_at drift
          return ($from===null||$d>=$shiftDay($from,-1))
            &&($to===null||$d<=$shiftDay($to,1)); };
        $dirs=[]; $dh=is_link($MOVIE_RENDER_DIR)?false:@opendir($MOVIE_RENDER_DIR); /* regularFileDirLinkSafe */
        if($dh!==false){ while(($en=readdir($dh))!==false){
            if($en==='.'||$en==='..') continue;
            $full=$MOVIE_RENDER_DIR.'/'.$en;
            if(is_link($full)||!is_dir($full)||!$ghDirInRange($full)) continue;
            $dirs[]=$full;
            if(count($dirs)>10000){ sort($dirs); $dirs=array_slice($dirs,-5000); $srcTruncated=true; } }
          closedir($dh); }
        sort($dirs);
        if(count($dirs)>500){ $dirs=array_slice($dirs,-500); $srcTruncated=true; }
        foreach($dirs as $dir){
          $jobId=basename($dir);
          if(!preg_match('/^[0-9]{14}-[a-f0-9]{12}$/',$jobId)) continue;
          if(is_link($dir)) continue; // genHistMovieDirLink
          $metaPath=regular_file_inside($dir,'meta.json');
          $meta=$metaPath===null?null:json_bounded_file($metaPath,65536); // genHistMetaReadCap genHistJsonOverflow
          if(!is_array($meta)) continue;
          $pid=max(0,inum($meta['project_id']??0)); /* metaPidStrict: 1.9/array meta pid must not round into another project */
          if(sstr($meta['username']??'')!==$me && !($pid>0 && project_kind($db,$pid)!=='translate' && project_can_use($db,$pid))) continue;
          $ts=strtotime(sstr($meta['created_at']??''));
          if($ts===false||$ts<0||$ts>4102444800){ /*genHistMetaTsRange: negative/huge meta time must fall back to job id*/
            $d=DateTimeImmutable::createFromFormat('YmdHis',substr($jobId,0,14),
              new DateTimeZone('Asia/Tokyo'));
            $created=$d?$d->format('Y-m-d H:i:s'):'';
          } else {
            $created=(new DateTimeImmutable('@'.$ts))
              ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d H:i:s');
          }
          if($created===''||!$inRange($created)) continue;
          $statusPath=regular_file_inside($dir,'status.json');
          $status=$statusPath===null?null:json_bounded_file($statusPath,65536); // genHistStatusReadCap genHistJsonOverflow
          if(!is_array($status)) $status=['state'=>'unknown','progress'=>0];
          $title='ムービー';
          $mePath=regular_file_inside($dir,'movie_edit.json');
          if($mePath!==null){
            $meJson=json_bounded_file($mePath,1048576); // genHistEditReadCap genHistJsonOverflow
            if(is_array($meJson)&&trim(sstr($meJson['title']??''))!=='')
              $title=mb_substr(trim(sstr($meJson['title'])),0,120);
          }
          $items[]=['kind'=>'movie','created_at'=>$created,'title'=>$title,
            'provider'=>sstr($meta['kind']??'')==='ai'?'codex+remotion':'remotion',
            'model'=>sstr($meta['kind']??'')==='ai'?'AI自動編集+Remotion':'Remotion',
            'credits_consumed'=>null,
            'project'=>$projNames[$pid]??($pid>0?'':'一時チャット'),
            'state'=>mb_substr(sstr($status['state']??'unknown'),0,20),
            'progress'=>max(0,min(100,inum($status['progress']??0))),
            'job_id'=>$jobId,'meta'=>(sstr($meta['kind']??'')==='ai'?'AI自動編集':'Remotion出力'),
            'size'=>max(0,inum($status['size']??0))]; /* sizeNonNegative */
        }
      }
      foreach($items as &$it){
        $snapProvider=$it['kind']==='voice'?null
          :(($it['provider']??'')==='codex+remotion'?'codex'
          :(in_array($it['provider']??'',['remotion','edge-tts'],true)?null:sstr($it['provider']??'')));
        $snap=$snapProvider===null||$snapProvider==='' ? null
          : $creditAt(sstr($it['created_at']??''),$snapProvider) /* genHistCastSafe */;
        $it['credits_balance']=$snap[2]??null;
        $it['used_percent']=$snap[3]??null;
      } unset($it);
      $counts=['image'=>0,'voice'=>0,'movie'=>0];
      foreach($items as $it) if(isset($counts[$it['kind']])) $counts[$it['kind']]++;
      usort($items,function($a,$b){ $c=strcmp($b['created_at'],$a['created_at']);
        return $c!==0?$c:strcmp($a['kind'],$b['kind']); });
      $total=count($items); $truncated=$total>300||$srcTruncated;
      json_out(['ok'=>true,'items'=>array_slice($items,0,300),'counts'=>$counts,
        'total'=>$total,'truncated'=>$truncated,'from'=>$from,'to'=>$to,'kind'=>$kind]);
    }

    if($api==='repos'){ if(!is_operator()) json_out(['error'=>'レポジトリ一覧は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */; $db=wdb(); $byName=[];
      $rpSt=$db->prepare("SELECT /*reposProjLimit*/ id,substr(name,1,200) AS name,substr(kind,1,32) AS kind FROM projects LIMIT 500"); $rpSt->execute(); $rpRows=$rpSt->fetchAll(PDO::FETCH_ASSOC); $rpSt->closeCursor(); /* reposProjCursorFix: the project list read must release its cursor explicitly like the other list reads */
      foreach($rpRows as $pr){
        if(project_is_preset_kind(sstr($pr['kind']??''))) continue;
        $prid=inum($pr['id'],-1); $prname=sstr($pr['name']??''); if($prid>0&&project_can_use($db,$prid)&&!isset($byName[$prname])) $byName[$prname]=$prid; } /* repoProjectIdStrict reposProjNameBounded */
      $cur=current_project_id(); $repos=[];
      foreach(repo_scan() as $r){ $pid=$byName[$r['name']]??($byName[$r['full_name']]??null);
        unset($r['path']); $r['project_id']=$pid; $r['current']=($pid!==null&&$pid===$cur); $repos[]=$r; }
      json_out(['ok'=>true,'repos'=>$repos]); }
    if($api==='repo_tree'){ if(!is_operator()) json_out(['error'=>'レポジトリツリーは運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */; $t=repo_tree(sstr($_GET['repo']??''),sstr($_GET['path']??''));
      if($t===null) json_out(['error'=>'レポジトリのツリーが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      json_out(['ok'=>true]+$t); }
    if($api==='repo_project' && $_SERVER['REQUEST_METHOD']==='POST'){
      if(!is_operator()) json_out(['error'=>'レポジトリのプロジェクト連携は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */;
      $r=repo_find(sstr(body()['repo']??''));
      if($r===null) json_out(['error'=>'連携するレポジトリが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $db=wdb(); $settingsLock=settings_lock();
      // Switch to the linked project when one the user can use exists.
      foreach([$r['name'],$r['full_name']] as $cand){
        $st=$db->prepare("SELECT /*repoProjectCandLimit*/ id,substr(kind,1,32) AS kind FROM projects WHERE name=? ORDER BY id LIMIT 100"); /* reposProjNameBounded */ $st->execute([$cand]);
        $candRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* repoProjectCandCursorFix: the candidate read must release its cursor explicitly before the per-row access checks and project switch that follow */
        foreach($candRows as $pr){
          if(project_is_preset_kind(sstr($pr['kind']??''))) continue; /* reposProjNameBounded */
          $prid=inum($pr['id'],-1); /* repoProjectIdStrict: tampered '1.9' must not switch to project 1 */
          if($prid>0&&project_can_use($db,$prid)){
            set_current_project($db,$prid);
            audit('repo_project',$r['full_name'].' -> project '.$prid);
            json_out(['ok'=>true,'id'=>$prid,'created'=>false]+projects_state()); } } }
      // Otherwise create the project (named after the repository) and switch.
      $st=$db->prepare("SELECT COUNT(*) FROM projects WHERE name=?"); $st->execute([$r['name']]);
      $name=(inum($st->fetchColumn()) /* countFetchStrict */>0)?$r['full_name']:$r['name']; $st->closeCursor();
      if(json_file_corrupt($WEBUI_DATA.'/settings.json')) json_out(['error'=>'レポジトリ連携用プロジェクトを作成できません。設定ファイル（settings.json）が破損しています。修復が必要です','error_code'=>'settings_corrupt'],500) /* phpSettingsCode */;
      $cntSt=$db->prepare("SELECT COUNT(*) FROM projects"); $cntSt->execute(); $totalCount=inum($cntSt->fetchColumn()) /* countFetchStrict */; $cntSt->closeCursor(); /* repoCountCursorFix: same explicit cursor release as project_copy */
      if($totalCount>=200) json_out(['error'=>'レポジトリ連携用プロジェクトを作成できません。プロジェクト上限（200件）です','error_code'=>'cap_reached'],409) /* phpCapCode */;
      $ownSt=$db->prepare("SELECT COUNT(*) FROM project_members WHERE username=? AND role='owner' AND status='member'");
      $ownSt->execute([session_user()]); $ownedCount=inum($ownSt->fetchColumn()) /* countFetchStrict */; $ownSt->closeCursor();
      if($ownedCount>=50) json_out(['error'=>'レポジトリ連携用プロジェクトを作成できません。所有プロジェクト上限（50件）です','error_code'=>'cap_reached'],409) /* phpCapCode */;
      $prevCur=get_current_project_raw($db);
      // projectCreateAtomic
      $db->exec('BEGIN IMMEDIATE');
      try{
      $db->prepare("INSERT INTO projects(name,created_at) VALUES(?,datetime('now','+9 hours'))")->execute([$name]);
      $id=inum($db->lastInsertId()) /* lastInsertStrict */;
      $db->prepare("INSERT INTO project_members(project_id,username,role,status,invited_by,created_at,updated_at) VALUES(?,?,'owner','member',?,datetime('now','+9 hours'),datetime('now','+9 hours'))")->execute([$id,session_user(),session_user()]);
      $db->exec('COMMIT');
      }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
      set_current_project($db,$id);
      $eff=chat_settings(-1); $seed=pick_project_settings($eff);
      if(is_array($seed['story']??null)){ $seed['story']['direction']=''; $seed['story']['character_ids']=[]; }
      $store=$eff; $ps=is_array($eff['project_settings']??null)?$eff['project_settings']:[];
      $ps[sstr($id) /* stringIdStrict */]=$seed; $store['project_settings']=$ps; unset($store['settings_project_id']);
      if(!settings_store_write($store)){
        $db->prepare("DELETE FROM project_members WHERE project_id=?")->execute([$id]);
        $db->prepare("DELETE FROM projects WHERE id=?")->execute([$id]);
        set_current_project($db,($pv=inum($prevCur,-1))>0?$pv:null); /* prevCurrentRestoreStrict */
        json_out(['error'=>'レポジトリ用プロジェクト設定の保存に失敗しました','error_code'=>'settings_save'],500) /* phpSettingsCode */; }
      audit('repo_project',$r['full_name'].' -> new project '.$id.' '.$name);
      json_out(['ok'=>true,'id'=>$id,'created'=>true]+projects_state());
    }

    if($api==='vibe'){
      $db=wdb(); $me=session_user();
      // vibeOwnWindow: own 20 + member-visible 20, merged newest first
      $st=$db->prepare("SELECT /*vibeListColsBounded*/ v.id,substr(v.username,1,100) username,v.project_id,substr(v.repo,1,200) repo,substr(v.prompt,1,2000) prompt,substr(v.mode,1,32) mode,v.dangerous,substr(v.stage,1,32) stage,v.plan_chat_id,v.build_chat_id,v.apply_chat_id,substr(v.created_at,1,32) created_at,substr(v.updated_at,1,32) updated_at FROM vibe_sessions v WHERE v.username=? ORDER BY v.id DESC LIMIT 20");
      $st->execute([$me]); $rows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* vibeListCursorFix: each list read must release its cursor explicitly before the per-row helper queries that follow */
      $st2=$db->prepare("SELECT /*vibeListColsBounded*/ v.id,substr(v.username,1,100) username,v.project_id,substr(v.repo,1,200) repo,substr(v.prompt,1,2000) prompt,substr(v.mode,1,32) mode,v.dangerous,substr(v.stage,1,32) stage,v.plan_chat_id,v.build_chat_id,v.apply_chat_id,substr(v.created_at,1,32) created_at,substr(v.updated_at,1,32) updated_at FROM vibe_sessions v WHERE v.username<>? AND EXISTS(SELECT 1 FROM project_members m WHERE m.project_id=v.project_id AND m.username=? AND m.status='member') ORDER BY v.id DESC LIMIT 20");
      $st2->execute([$me,$me]); $rows=array_merge($rows,$st2->fetchAll(PDO::FETCH_ASSOC)); $st2->closeCursor(); /* vibeListCursorFix */
      usort($rows,fn($a,$b)=>inum($b['id'],-1)<=>inum($a['id'],-1)); /* vibeChatIdStrict */ $rows=array_slice($rows,0,40);
      $out=[]; foreach($rows as $r){ if(vibe_can($db,$r)) $out[]=vibe_row($db,$r); }
      json_out(['ok'=>true,'sessions'=>$out]); }
    if($api==='vibe_start' && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $prompt=trim(sstr($b['prompt']??''));
      if($prompt===''||mb_strlen($prompt)>4000) json_out(['error'=>'バイブコーディングの指示文が不正です（1〜4000文字）','error_code'=>'validation'],400) /* phpValidationCode */;
      $mode=in_array(sstr($b['mode']??'auto'),['auto','careful'],true)?sstr($b['mode']):'auto';
      $repoName=mb_substr(sstr($b['repo']??''),0,100); $repo=null;
      if($repoName!=='' && !is_operator()) json_out(['error'=>'レポジトリ指定は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpRepoOperatorReason */;
      if($repoName!==''){ $repo=repo_find($repoName); if($repo===null) json_out(['error'=>'バイブコーディングで指定したレポジトリが見つかりません','error_code'=>'repo_not_found'],404) /* phpUnknownCode */; }
      if(rate_blocked()) json_out(['error'=>'安全停止中のためバイブコーディングを開始できません（クレジット残高不足または残量状態不明）','error_code'=>'safe_stop'],409) /* phpSafeStopCode */; /* rateSafeStopStrict */
      $db=wdb();
      if(array_key_exists('project_id',$b)){ if($b['project_id']===null) $pid=null;
        else { $pid=valid_project_id($b['project_id']); if($pid===null) json_out(['error'=>'バイブコーディングのプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */; $pid=$pid===0?null:$pid; } }
      else $pid=projects_state()['current_project_id'];
      if($pid!==null && !project_can_use($db,$pid)) json_out(['error'=>'指定プロジェクトに参加していないため開始できません','error_code'=>'not_member'],403) /* phpProjectNotMemberReason */;
      if($pid!==null && project_kind($db,$pid)==='translate')
        json_out(['error'=>'翻訳チャンネルでは開始できません。プロジェクトを選んでください','error_code'=>'translate_channel'],400) /* phpTranslateCode */;
      if($pid!==null && project_kind($db,$pid)==='kaori')
        json_out(['error'=>'香里チャンネルでは開始できません。プロジェクトを選んでください','error_code'=>'kaori_channel'],400) /* phpKaoriChannelCode */;
      if($pid!==null && project_kind($db,$pid)==='shiori')
        json_out(['error'=>'栞チャンネルでは開始できません。プロジェクトを選んでください','error_code'=>'shiori_channel'],400) /* phpShioriChannelCode */;
      $danger=vibe_dangerous($prompt)?1:0;
      $db->prepare("INSERT INTO vibe_sessions(username,project_id,repo,prompt,mode,dangerous,stage,created_at,updated_at) VALUES(?,?,?,?,?,?,'plan',datetime('now','+9 hours'),datetime('now','+9 hours'))")
        ->execute([session_user(),$pid,$repo?$repo['full_name']:'',$prompt,$mode,$danger]);
      $sid=inum($db->lastInsertId()) /* lastInsertStrict */;
      $ctx="【バイブコーディング／相談】対象: ".($repo?$repo['full_name'].'（ブランチ '.$repo['branch'].'）':'現在のプロジェクト')."\n依頼: ".$prompt
        ."\n\nまだ実装しない。平易な日本語で短い計画カードを出して: 今回の変更／変更しないもの／対象ファイル候補／リスク（危険操作があれば明記）／テスト方法／完了条件。秘密情報には触れない。";
      try{ $cid=vibe_submit_chat($db,$pid,'🛠 '.$prompt,$ctx);
        $db->prepare("UPDATE vibe_sessions SET plan_chat_id=?,updated_at=datetime('now','+9 hours') WHERE id=?")->execute([$cid,$sid]);
      }catch(Throwable $e){ // no orphan session stuck in plan with no chat
        error_log('magi vibe start submit error class='.get_class($e)); /* vibeSubmitCatchLog: a failed plan-chat submit deletes the session; the failure must leave a server-side trace */
        $db->prepare("DELETE FROM vibe_sessions WHERE id=?")->execute([$sid]);
        json_out(['error'=>'バイブコーディングの計画開始に失敗しました','error_code'=>'vibe_start','error_class'=>get_class($e)],500); /* phpVibeErrorCode vibeErrorClassReason: class only, no path/message leak */ }
      audit('vibe_start','session '.$sid.($danger?' dangerous':''));
      $st=$db->prepare("SELECT id,substr(username,1,100) AS username,project_id,substr(repo,1,200) AS repo,substr(prompt,1,4000) AS prompt,substr(mode,1,32) AS mode,dangerous,substr(stage,1,32) AS stage,plan_chat_id,build_chat_id,apply_chat_id,substr(created_at,1,32) AS created_at,substr(updated_at,1,32) AS updated_at FROM vibe_sessions WHERE id=?"); /* vibeSelectStarBounded: SELECT * loaded tampered fields whole */ $st->execute([$sid]); $vrow=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* vibeRowCursorFix: the session row read must release its cursor explicitly before vibe_row runs its per-stage chat reads */
      json_out(['ok'=>true,'session'=>vibe_row($db,$vrow)]); }
    if($api==='vibe_action' && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $sid=inum($b['id']??null,0); $act=sstr($b['action']??'');
      if($sid<=0||!in_array($act,['approve_plan','approve_apply','revise','discard'],true)) json_out(['error'=>'操作が不正です','error_code'=>'invalid_value'],400) /* phpInvalidValueCode */;
      $db=wdb(); $st=$db->prepare("SELECT id,substr(username,1,100) AS username,project_id,substr(repo,1,200) AS repo,substr(prompt,1,4000) AS prompt,substr(mode,1,32) AS mode,dangerous,substr(stage,1,32) AS stage,plan_chat_id,build_chat_id,apply_chat_id,substr(created_at,1,32) AS created_at,substr(updated_at,1,32) AS updated_at FROM vibe_sessions WHERE id=?"); /* vibeSelectStarBounded: SELECT * loaded tampered fields whole */ $st->execute([$sid]);
      $r=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* vibeActionCursorFix: the session read must release its cursor explicitly before the stage UPDATE writes that follow */ if(!$r) json_out(['error'=>'セッションが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      // vibeOwnerOnly: project members may view, never act on another's session
      if(sstr($r['username'])!==session_user()) json_out(['error'=>'このセッションの所有者のみ操作できます','error_code'=>'not_owner'],403) /* phpVibeOwnerReason */;
      if($act!=='discard' && rate_blocked()) json_out(['error'=>'安全停止中のためバイブコーディング操作を実行できません（クレジット残高不足または残量状態不明）','error_code'=>'safe_stop'],409) /* phpSafeStopCode */; /* rateSafeStopStrict */
      $pid=$r['project_id']===null?null:inum($r['project_id'],-1); if($pid!==null&&$pid<0)$pid=-1; /* vibeActionPidStrict: tampered '1.9' must not authorize via project 1 (invalid stays non-null so membership recheck fails) */
      // vibeMembershipRecheck: removal from the project revokes acting
      if($act!=='discard' && $pid!==null && project_kind($db,$pid)!=='translate'
        && !project_can_use($db,$pid)) json_out(['error'=>'セッションのプロジェクトに参加していません','error_code'=>'not_member'],403) /* phpProjectNotMemberReason */;
      if($act==='discard'){
        // vibeDiscardRunning: discarding does not stop the worker, so
        // refuse while any stage chat is actually running.
        foreach(['plan_chat_id','build_chat_id','apply_chat_id'] as $ck){
          $bc=vibe_chat_info($db,$r[$ck]??null);
          if($bc && in_array($bc['state'],['pending','discussing','integrating'],true))
            json_out(['error'=>'実行中は破棄できません','error_code'=>'vibe_running'],409); } /* phpVibeStageCode */
        // A claim stuck in 'working' (submit died mid-transition) is
        // recoverable after 120s; a fresh claim is not discardable.
        $up=$db->prepare("UPDATE vibe_sessions SET stage='discarded',updated_at=datetime('now','+9 hours') WHERE id=? AND (stage IN ('plan','build') OR (stage='working' AND updated_at<=datetime('now','+9 hours','-120 seconds')))"); $up->execute([$sid]);
        if($up->rowCount()===0) json_out(['error'=>'現在の段階では破棄できません','error_code'=>'bad_stage'],409) /* phpStageCode */;
      } elseif($act==='approve_plan'){
        if(sstr($r['stage'])!=='plan') json_out(['error'=>'計画承認できる段階ではありません','error_code'=>'bad_stage'],409) /* phpStageCode */;
        $plan=vibe_chat_info($db,$r['plan_chat_id']??null);
        if(!$plan||$plan['state']!=='done') json_out(['error'=>'計画が完了していません','error_code'=>'plan_not_done'],409); /* phpVibeStageCode */
        $up=$db->prepare("UPDATE vibe_sessions SET stage='working',updated_at=datetime('now','+9 hours') WHERE id=? AND stage='plan'"); $up->execute([$sid]);
        if($up->rowCount()===0) json_out(['error'=>'計画承認の段階遷移に失敗しました。再読込してください','error_code'=>'bad_stage'],409) /* phpStageCode */;
        $ctx="【バイブコーディング／制作】対象: ".(sstr($r['repo'])!==''?sstr($r['repo']):'現在のプロジェクト')."\n依頼: ".sstr($r['prompt'])
          ."\n計画: ".mb_substr(sstr($plan['answer']??''),0,3000)
          ."\n\n実装して。Gitリポジトリを編集する場合は編集前に必ずpull、衝突したらサーバ側を残し後発は破棄してやり直し（先にコミットした者勝ち）。秘密情報（.env/鍵/トークン/個人情報）に触れない・表示しない。commit/push/PR/公開/デプロイはしない（反映承認後）。テストを実行し、結果を明記（未実行は未実行と書く）。最後に変更内容の日本語要約・変更ファイル・差分概要・テスト結果・プレビュー方法を報告して。";
        try{ $cid=vibe_submit_chat($db,$pid,'🛠 制作: '.sstr($r['prompt']),$ctx);
          $up2=$db->prepare("UPDATE vibe_sessions SET stage='build',build_chat_id=?,updated_at=datetime('now','+9 hours') WHERE id=? AND stage='working'"); $up2->execute([$cid,$sid]);
          if($up2->rowCount()!==1) json_out(['error'=>'制作開始の段階遷移に失敗しました。再読込してください','error_code'=>'bad_stage'],409) /* phpStageCode */; // vibeStageRowCount
        }catch(Throwable $e){ error_log('magi vibe build submit error class='.get_class($e)); /* vibeSubmitCatchLog: a failed build-chat submit reverts the stage; the failure must leave a server-side trace */ $rb=$db->prepare("UPDATE vibe_sessions SET stage=? WHERE id=? AND stage='working'"); $rb->execute(['plan',$sid]); if($rb->rowCount()!==1) error_log('magi vibe build rollback error stage=revert'); /* vibeRollbackRowCountLog: a stage revert that updates no row leaves the session stuck in 'working' until the discard recovery; that no-op must leave a trace */
          json_out(['error'=>'バイブコーディングの制作開始に失敗しました','error_code'=>'vibe_start','error_class'=>get_class($e)],500); /* phpVibeErrorCode vibeErrorClassReason: class only, no path/message leak */ }
      } elseif($act==='revise'){
        if(sstr($r['stage'])!=='build') json_out(['error'=>'修正指示できる段階ではありません','error_code'=>'bad_stage'],409) /* phpStageCode */;
        $build=vibe_chat_info($db,$r['build_chat_id']??null);
        if(!$build||!in_array($build['state'],['done','error'],true)) json_out(['error'=>'制作が完了していないため修正指示できません','error_code'=>'build_not_done'],409); /* phpVibeStageCode */
        $note=trim(sstr($b['note']??'')); if($note===''||mb_strlen($note)>2000) json_out(['error'=>'メモが不正です','error_code'=>'validation'],400) /* phpValidationCode */;
        $up=$db->prepare("UPDATE vibe_sessions SET stage='working',updated_at=datetime('now','+9 hours') WHERE id=? AND stage='build'"); $up->execute([$sid]);
        if($up->rowCount()===0) json_out(['error'=>'修正開始の段階遷移に失敗しました。再読込してください','error_code'=>'bad_stage'],409) /* phpStageCode */;
        $ctx="【バイブコーディング／修正】元の依頼: ".sstr($r['prompt'])."\n修正指示: ".$note
          ."\n\n修正して。秘密情報に触れない。commit/push/PR/公開/デプロイはしない。テスト結果と変更要約・差分概要を報告して。";
        try{ $cid=vibe_submit_chat($db,$pid,'🛠 修正: '.$note,$ctx);
          $danger=(inum($r['dangerous'],-1)===1||vibe_dangerous($note))?1:0; /* boolFlagStrict */
          $up2=$db->prepare("UPDATE vibe_sessions SET stage='build',build_chat_id=?,dangerous=?,updated_at=datetime('now','+9 hours') WHERE id=? AND stage='working'"); $up2->execute([$cid,$danger,$sid]);
          if($up2->rowCount()!==1) json_out(['error'=>'修正完了の段階遷移に失敗しました。再読込してください','error_code'=>'bad_stage'],409) /* phpStageCode */; // vibeStageRowCount
        }catch(Throwable $e){ error_log('magi vibe revise submit error class='.get_class($e)); /* vibeSubmitCatchLog: a failed revise-chat submit reverts the stage; the failure must leave a server-side trace */ $rb=$db->prepare("UPDATE vibe_sessions SET stage=? WHERE id=? AND stage='working'"); $rb->execute(['build',$sid]); if($rb->rowCount()!==1) error_log('magi vibe revise rollback error stage=revert'); /* vibeRollbackRowCountLog */
          json_out(['error'=>'バイブコーディングの修正開始に失敗しました','error_code'=>'vibe_start','error_class'=>get_class($e)],500); /* phpVibeErrorCode vibeErrorClassReason: class only, no path/message leak */ }
      } elseif($act==='approve_apply'){
        if(sstr($r['stage'])!=='build') json_out(['error'=>'反映承認できる段階ではありません','error_code'=>'bad_stage'],409) /* phpStageCode */;
        $build=vibe_chat_info($db,$r['build_chat_id']??null);
        if(!$build||$build['state']!=='done') json_out(['error'=>'制作が完了していないため反映承認できません','error_code'=>'build_not_done'],409); /* phpVibeStageCode */
        $up=$db->prepare("UPDATE vibe_sessions SET stage='working',updated_at=datetime('now','+9 hours') WHERE id=? AND stage='build'"); $up->execute([$sid]);
        if($up->rowCount()===0) json_out(['error'=>'反映開始の段階遷移に失敗しました。再読込してください','error_code'=>'bad_stage'],409) /* phpStageCode */;
        $ctx="【バイブコーディング／反映承認】元の依頼: ".sstr($r['prompt'])
          ."\n\n反映が承認された。Gitリポジトリの場合はpullしてからcommit/push（PRは指示がある場合のみ）。公開/デプロイ/本番反映は別途指示があるまでしない。秘密情報を含めない。実施内容と結果を報告して。";
        try{ $cid=vibe_submit_chat($db,$pid,'🛠 反映承認: '.sstr($r['prompt']),$ctx);
          $up2=$db->prepare("UPDATE vibe_sessions SET stage='apply',apply_chat_id=?,updated_at=datetime('now','+9 hours') WHERE id=? AND stage='working'"); $up2->execute([$cid,$sid]);
          if($up2->rowCount()!==1) json_out(['error'=>'反映完了の段階遷移に失敗しました。再読込してください','error_code'=>'bad_stage'],409) /* phpStageCode */; // vibeStageRowCount
        }catch(Throwable $e){ error_log('magi vibe apply submit error class='.get_class($e)); /* vibeSubmitCatchLog: a failed apply-chat submit reverts the stage; the failure must leave a server-side trace */ $rb=$db->prepare("UPDATE vibe_sessions SET stage=? WHERE id=? AND stage='working'"); $rb->execute(['build',$sid]); if($rb->rowCount()!==1) error_log('magi vibe apply rollback error stage=revert'); /* vibeRollbackRowCountLog */
          json_out(['error'=>'バイブコーディングの反映開始に失敗しました','error_code'=>'vibe_start','error_class'=>get_class($e)],500); /* phpVibeErrorCode vibeErrorClassReason: class only, no path/message leak */ }
      }
      audit('vibe_'.$act,'session '.$sid);
      $st=$db->prepare("SELECT id,substr(username,1,100) AS username,project_id,substr(repo,1,200) AS repo,substr(prompt,1,4000) AS prompt,substr(mode,1,32) AS mode,dangerous,substr(stage,1,32) AS stage,plan_chat_id,build_chat_id,apply_chat_id,substr(created_at,1,32) AS created_at,substr(updated_at,1,32) AS updated_at FROM vibe_sessions WHERE id=?"); /* vibeSelectStarBounded: SELECT * loaded tampered fields whole */ $st->execute([$sid]); $vrow=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* vibeRowCursorFix: the session row read must release its cursor explicitly before vibe_row runs its per-stage chat reads */
      json_out(['ok'=>true,'session'=>vibe_row($db,$vrow)]); }

    if($api==='schedules'){
      $db=wdb(); $st=$db->prepare("SELECT /*schedulesColsBounded*/ id,substr(username,1,100) AS username,project_id,substr(name,1,80) AS name,substr(action,1,16) AS action,substr(prompt,1,10000) AS prompt,substr(url,1,2000) AS url,substr(method,1,16) AS method,substr(body,1,10000) AS body,substr(repeat_type,1,16) AS repeat_type,run_at,substr(time_of_day,1,16) AS time_of_day,substr(weekdays,1,64) AS weekdays,interval_minutes,next_run_at,enabled,last_run_at,substr(last_status,1,300) AS last_status,last_chat_id,substr(created_at,1,32) AS created_at,substr(updated_at,1,32) AS updated_at FROM schedules WHERE username=? ORDER BY enabled DESC,next_run_at IS NULL,next_run_at,id DESC LIMIT 100");
      $st->execute([session_user()]); $rows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* schedulesListCursorFix: the schedules list read must release its cursor explicitly before the response assembly that follows */
      json_out(['ok'=>true,'schedules'=>array_map('sched_row_out',$rows),'now'=>time()]); }
    if($api==='schedule_save' && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $enabled=boolval_strict($b['enabled']??true)?1:0;
      [$row,$err]=sched_validate($b,is_operator(),$enabled===1);
      if($err!=='') json_out(['error'=>$err,'error_code'=>'validation'],400) /* phpDynamicErrorCode */;
      $db=wdb();
      $pid=null;
      if(array_key_exists('project_id',$b)&&$b['project_id']!==null){
        $pid=valid_project_id($b['project_id']); if($pid===null) json_out(['error'=>'スケジュールのプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
        $pid=$pid===0?null:$pid; }
      if($row['action']==='ai'&&$pid!==null){
        if(project_kind($db,$pid)==='translate') json_out(['error'=>'翻訳チャンネルには設定できません','error_code'=>'translate_channel'],400) /* phpTranslateCode */;
        if(project_kind($db,$pid)==='kaori') json_out(['error'=>'香里チャンネルには設定できません','error_code'=>'kaori_channel'],400) /* phpKaoriChannelCode */;
        if(project_kind($db,$pid)==='shiori') json_out(['error'=>'栞チャンネルには設定できません','error_code'=>'shiori_channel'],400) /* phpShioriChannelCode */;
        if(!project_can_use($db,$pid)) json_out(['error'=>'スケジュール先プロジェクトに参加していません','error_code'=>'not_member'],403) /* phpProjectNotMemberReason */; }
      if($row['action']==='url') $pid=null;
      $id=inum($b['id']??0); $saved=null; $saveErr=null; $saveCode=400;
      $db->exec('BEGIN IMMEDIATE');
      try{
        if($id>0){
          $up=$db->prepare("UPDATE schedules SET project_id=?,name=?,action=?,prompt=?,url=?,method=?,body=?,repeat_type=?,run_at=?,time_of_day=?,weekdays=?,interval_minutes=?,next_run_at=?,enabled=?,updated_at=datetime('now','+9 hours') WHERE id=? AND username=?");
          $up->execute([$pid,$row['name'],$row['action'],$row['prompt'],$row['url'],$row['method'],$row['body'],$row['repeat_type'],$row['run_at'],$row['time_of_day'],$row['weekdays'],$row['interval_minutes'],$row['next_run_at'],$enabled,$id,session_user()]);
          if($up->rowCount()===0){ $saveErr='not found'; $saveCode=404; }
        } else {
          $st=$db->prepare("SELECT COUNT(*) FROM schedules WHERE username=?"); $st->execute([session_user()]);
          $schedCnt=$st->fetchColumn(); $st->closeCursor(); /* schedSaveCountCursorFix: the cap check inside the transaction must release its cursor explicitly before the INSERT that follows */
          if(inum($schedCnt) /* countFetchStrict */>=50){ $saveErr='スケジュールは50件までです'; $saveCode=429; }
          else { $db->prepare("INSERT INTO schedules(username,project_id,name,action,prompt,url,method,body,repeat_type,run_at,time_of_day,weekdays,interval_minutes,next_run_at,enabled,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,datetime('now','+9 hours'),datetime('now','+9 hours'))")
            ->execute([session_user(),$pid,$row['name'],$row['action'],$row['prompt'],$row['url'],$row['method'],$row['body'],$row['repeat_type'],$row['run_at'],$row['time_of_day'],$row['weekdays'],$row['interval_minutes'],$row['next_run_at'],$enabled]);
            $id=inum($db->lastInsertId()) /* lastInsertStrict */; }
        }
        if($saveErr===null){
          $st=$db->prepare("SELECT id,substr(username,1,100) AS username,project_id,substr(name,1,80) AS name,substr(action,1,16) AS action,substr(prompt,1,10000) AS prompt,substr(url,1,2000) AS url,substr(method,1,16) AS method,substr(body,1,10000) AS body,substr(repeat_type,1,16) AS repeat_type,run_at,substr(time_of_day,1,16) AS time_of_day,substr(weekdays,1,64) AS weekdays,interval_minutes,next_run_at,enabled,last_run_at,substr(last_status,1,300) AS last_status,last_chat_id,substr(created_at,1,32) AS created_at,substr(updated_at,1,32) AS updated_at FROM schedules WHERE id=? AND username=?"); /* schedSelectStarBounded */ $st->execute([$id,session_user()]);
          $saved=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* schedSaveRowCursorFix: the saved-row read must release its cursor explicitly before COMMIT */
          if(!$saved){ $saveErr='not found'; $saveCode=404; }
        }
        $db->exec($saveErr===null?'COMMIT':'ROLLBACK');
      }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
      if($saveErr!==null) json_out(['error'=>$saveErr,'error_code'=>($saveCode===404?'not_found':($saveCode===429?'cap_reached':'validation'))],$saveCode) /* phpDynamicErrorCode */;
      audit('schedule_save','schedule '.$id.' '.$row['action'].' '.$row['repeat_type']);
      json_out(['ok'=>true,'schedule'=>sched_row_out($saved)]); }
    if($api==='schedule_delete' && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $id=inum($b['id']??0); if($id<=0) json_out(['error'=>'削除するスケジュールIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $db=wdb(); $st=$db->prepare("DELETE FROM schedules WHERE id=? AND username=?");
      $st->execute([$id,session_user()]);
      if($st->rowCount()===0) json_out(['error'=>'削除するスケジュールが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      audit('schedule_delete','schedule '.$id); json_out(['ok'=>true]); }
    if($api==='schedule_run' && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $id=inum($b['id']??0); if($id<=0) json_out(['error'=>'実行するスケジュールIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $db=wdb(); $st=$db->prepare("SELECT id,substr(username,1,100) AS username,project_id,substr(name,1,80) AS name,substr(action,1,16) AS action,substr(prompt,1,10000) AS prompt,substr(url,1,2000) AS url,substr(method,1,16) AS method,substr(body,1,10000) AS body,substr(repeat_type,1,16) AS repeat_type,run_at,substr(time_of_day,1,16) AS time_of_day,substr(weekdays,1,64) AS weekdays,interval_minutes,next_run_at,enabled,last_run_at,substr(last_status,1,300) AS last_status,last_chat_id,substr(created_at,1,32) AS created_at,substr(updated_at,1,32) AS updated_at FROM schedules WHERE id=? AND username=?"); /* schedSelectStarBounded */
      $st->execute([$id,session_user()]); $r=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* schedRunRowCursorFix: the schedule row read must release its cursor explicitly before the audit INSERT and the UPDATE that follow */
      if(!$r) json_out(['error'=>'実行するスケジュールが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      if(sstr($r['action']??'')==='url'&&!is_operator()) /* schedSelectStarBounded */ json_out(['error'=>'URLキックは運用アカウントのみ実行できます','error_code'=>'operator_only'],403) /* phpScheduleUrlOperatorReason */;
      // Manual-run rate limit, claimed atomically via the audit log so
      // parallel requests cannot burst URL kicks / AI inserts.
      $db->exec('BEGIN IMMEDIATE');
      try{
        $st=$db->prepare("SELECT COUNT(*) FROM audit WHERE action='schedule_run' AND detail LIKE ? AND created_at>datetime('now','+9 hours','-1 minute')");
        $st->execute(['schedule '.$id.' %']); $recent=inum($st->fetchColumn()) /* countFetchStrict */; $st->closeCursor();
        if($recent>=10){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi schedule run rollback error stage=run_rate_limit class='.get_class($rbE)); throw $rbE; } /* schedRunRollbackStageLog */ json_out(['error'=>'実行が多すぎます。少し待ってください','error_code'=>'run_rate_limit'],429) /* phpRateCode */; }
        $db->prepare("INSERT INTO audit(action,detail,created_at) VALUES('schedule_run',?,datetime('now','+9 hours'))")
          ->execute(['schedule '.$id.' manual '.sstr($r['action']??'')]); /* schedSelectStarBounded */
        $db->exec('COMMIT');
      }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
      global $ORCHESTRATOR,$WEBUI_DATA,$RATE_STATE;
      [$status,$chatId,$defer]=sched_execute($db,$r,$WEBUI_DATA,$ORCHESTRATOR,$RATE_STATE);
      if($defer>0) json_out(['error'=>$status,'error_code'=>'safe_stop'],409) /* phpDynamicErrorCode */;
      $db->prepare("UPDATE schedules SET last_run_at=?,last_status=?,last_chat_id=?,updated_at=datetime('now','+9 hours') WHERE id=? AND username=?")
        ->execute([time(),mb_substr($status,0,300),$chatId,$id,session_user()]);
      json_out(['ok'=>true,'status'=>$status,'chat_id'=>$chatId]); }
    if($api==='logout' && $_SERVER['REQUEST_METHOD']==='POST'){ audit('logout');
      $_SESSION=[]; session_destroy();
      setcookie(session_name(),'',time()-42000,'/','',true,true);
      json_out(['ok'=>true]); }
    if($api==='external'){ $u=current_username(); if($u==='') json_out(['error'=>'外部サービス連携の表示にはログインが必要です','error_code'=>'unauthorized'],401) /* phpAuthCode */;
      json_out(['ok'=>true,'username'=>$u,'services'=>(object)external_state_for($u)]); }
    if($api==='external_connect' && $_SERVER['REQUEST_METHOD']==='POST'){ $u=current_username(); if($u==='') json_out(['error'=>'外部サービス連携にはログインが必要です','error_code'=>'unauthorized'],401) /* phpAuthCode */;
      $svc=sstr(body()['service']??''); if(!in_array($svc,external_services(),true)) json_out(['error'=>'連携先の外部サービスが不明です','error_code'=>'invalid_value'],400) /* phpInvalidValueCode */;
      if(!external_connect_mock($u,$svc)) json_out(['error'=>'外部サービスへ接続できませんでした','error_code'=>'external_connect'],500) /* phpConnectSaveCode */;
      json_out(['ok'=>true,'username'=>$u,'services'=>(object)external_state_for($u)]); }
    if($api==='external_disconnect' && $_SERVER['REQUEST_METHOD']==='POST'){ $u=current_username(); if($u==='') json_out(['error'=>'外部サービス連携の解除にはログインが必要です','error_code'=>'unauthorized'],401) /* phpAuthCode */;
      $svc=sstr(body()['service']??''); if(!in_array($svc,external_services(),true)) json_out(['error'=>'連携解除先の外部サービスが不明です','error_code'=>'invalid_value'],400) /* phpInvalidValueCode */;
      external_disconnect($u,$svc);
      json_out(['ok'=>true,'username'=>$u,'services'=>(object)external_state_for($u)]); }
    if($api==='reloadall' && $_SERVER['REQUEST_METHOD']==='POST'){ if(!is_operator()) json_out(['error'=>'全画面リロードは運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */; $r=daemon_send(['type'=>'webui.reload','reason'=>'webui']); audit('webui.reload'); json_out(['ok'=>$r!==null,'clients'=>max(0,inum(is_array($r)?($r['clients']??0):0)) /* daemonRespTypeSafe */]); }
    if($api==='status'){
      // Whitelist quota fields only: the raw state files also carry
      // last_error / thresholds / plan internals that no client needs.
      $rateRaw=json_bounded_file($RATE_STATE);
      $numOrNull=function($v){ return (is_int($v)||is_float($v))&&is_finite((float)$v)?$v:null; };
      $rate=is_array($rateRaw)?[
        'remaining_percent'=>(($rp=$numOrNull($rateRaw['remaining_percent']??null))!==null&&$rp>=0&&$rp<=100)?$rp:null, /* statusPercentEpochRange: corrupt percent must not be served */
        'used_percent'=>(($up=$numOrNull($rateRaw['used_percent']??null))!==null&&$up>=0&&$up<=100)?$up:null, /* statusPercentEpochRange */
        'credits_balance'=>(($cb=$numOrNull($rateRaw['credits_balance']??null))!==null&&$cb>=0)?$cb:null, /* quotaCreditsNonNegative */
        'reset_credits_available'=>(($rc=$numOrNull($rateRaw['reset_credits_available']??null))!==null&&$rc>=0)?$rc:null, /* quotaCreditsNonNegative */
        'checked_epoch'=>(($ce=$numOrNull($rateRaw['checked_epoch']??null))!==null&&$ce>=0&&$ce<=4102444800)?$ce:null, /* statusPercentEpochRange: negative/huge epoch is corrupt */
        'checked_at'=>mb_substr(sstr($rateRaw['checked_at']??''),0,30),
        'resets_at'=>mb_substr(sstr($rateRaw['resets_at']??''),0,30)]:null;
      $clRaw=json_bounded_file($CLAUDE_USAGE);
      $claude=is_array($clRaw)?[
        'used_percent'=>(($cu=$numOrNull($clRaw['used_percent']??null))!==null&&$cu>=0&&$cu<=100)?$cu:null, /* statusPercentEpochRange */
        'updated_at'=>mb_substr(sstr($clRaw['updated_at']??''),0,30)]:null;
      $counts=[]; // statusCountsOperatorOnly
      if(is_operator()){ $scSt=qdb()->prepare("SELECT substr(status,1,32) AS status,COUNT(*) c FROM tasks GROUP BY status LIMIT 100"); $scSt->execute(); foreach($scSt->fetchAll(PDO::FETCH_ASSOC) as $r) $counts[sstr($r['status'])]=max(0,inum($r['c'],0)); $scSt->closeCursor(); } /* statusBusyCountStrict tasksColsBounded statusCountsCursorFix: the aggregation must release its cursor explicitly, not iterate a live anonymous statement */
      // statusPromptSubstr: viewpoint/group only need the head of the prompt
      $rnSt=qdb()->prepare("SELECT id,substr(worker,1,32) AS worker,substr(prompt,1,2000) prompt,substr(started_at,1,32) AS started_at FROM tasks WHERE status='running' ORDER BY id LIMIT 100"); /* tasksColsBounded */ $rnSt->execute(); $running=$rnSt->fetchAll(PDO::FETCH_ASSOC); $rnSt->closeCursor(); /* statusRunningCursorFix: the running-tasks read must release its cursor explicitly like the other list reads */
      $busy=[]; foreach($running as &$t){ $t['viewpoint']=is_operator()?viewpoint_label(sstr($t['prompt']??'')):null; // viewpointOperatorOnly statusRunningCastSafe
        // Prompt snippet + topic group span all projects/accounts; only
        // the operator sees them. Others still see worker state.
        $t['p']=is_operator()?mb_substr(sstr($t['prompt']??''),0,300):''; /* statusRunningCastSafe */
        unset($t['prompt']); $busy[sstr($t['worker'])]=['id'=>($tid=inum($t['id'],-1))>0?$tid:null,'viewpoint'=>$t['viewpoint']]; /* statusBusyCountStrict */
        $t['group']=is_operator()?group_label(sstr($t['p']??'')):''; /* statusRunningCastSafe */
        if(!is_operator()){ $t['id']=null; $t['worker']=''; $t['started_at']=null; } // statusTaskIdOperatorOnly statusWorkerOperatorOnly
        else { $t['id']=($tid2=inum($t['id'],-1))>0?$tid2:null; $t['worker']=preg_match('/^worker[1-9]$/',sstr($t['worker']))?sstr($t['worker']):''; $t['started_at']=mb_substr(sstr($t['started_at']),0,32); } /* statusRunningRowStrict: tampered id/worker must not render raw */
      } unset($t);
      $workers=[];
      for($i=1;$i<=9;$i++){
        $name='worker'.$i; $port=4500+$i;
        $fp=@fsockopen('127.0.0.1',$port,$en,$es,0.3);
        $up=$fp!==false; if($fp) fclose($fp);
        $state=!$up?'down':(isset($busy[$name])?'running':'idle');
        $workers[]=['name'=>$name,'no'=>$i,'port'=>$port,'state'=>$state,'task_id'=>is_operator()?($busy[$name]['id']??null):null,'viewpoint'=>$busy[$name]['viewpoint']??null];
      }
      $lup=false; foreach([[MAGI_LOCAL_WORKER_HOST,MAGI_LOCAL_WORKER_PORT],[MAGI_LOCAL_WORKER2_HOST,MAGI_LOCAL_WORKER2_PORT]] as $lep){ $lfp=@fsockopen($lep[0],$lep[1],$len2,$les2,0.3); if($lfp){ $lup=true; fclose($lfp); } }
      $lbusy=$busy['local']??$busy['local2']??null;
      $workers[]=['name'=>'local','no'=>null,'kind'=>'local','port'=>MAGI_LOCAL_WORKER_PORT,'state'=>!$lup?'down':($lbusy!==null?'running':'idle'),'task_id'=>is_operator()?($lbusy['id']??null):null,'viewpoint'=>null]; /* statusLocalWorkerAggregate: the local indicator stays a single dot fed by both closed slots (local/local2) — up when at least one slot answers its probe, running when either slot holds a task; per-slot detail lives in the task record's worker column, not in this display */
      $stset=chat_settings(); json_out(['rate'=>$rate,'counts'=>$counts,'running'=>$running,'workers'=>$workers,'spa_version'=>(magi_spa_version() ?? '') /* statusRunningCastSafe */,'claude'=>$claude,'mode'=>$stset['mode'],'input_send_mode'=>$stset['input_send_mode']]);
    }
    if($api==='tasks'){ if(!is_operator()) json_out(['error'=>'タスク一覧は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */;
      $limit=min(200,max(1,inum($_GET['limit']??50,50)));
      $tkSt=qdb()->prepare("SELECT id,priority,substr(status,1,32) AS status,substr(worker,1,32) AS worker,substr(prompt,1,200) prompt,substr(created_at,1,32) AS created_at,substr(started_at,1,32) AS started_at,substr(finished_at,1,32) AS finished_at,attempts,substr(finish_kind,1,64) AS finish_kind FROM tasks ORDER BY id DESC LIMIT ?") /* tasksColsBounded */; $tkSt->bindValue(1,$limit,PDO::PARAM_INT); $tkSt->execute(); $rows=$tkSt->fetchAll(PDO::FETCH_ASSOC); $tkSt->closeCursor(); /* tasksListCursorFix: the task list read must release its cursor explicitly, and the strictly clamped limit is bound as an integer instead of interpolated */
      $out=[]; foreach($rows as $r) $out[]=['id'=>max(0,inum($r['id'],0)),'priority'=>max(0,min(10,inum($r['priority'],0))),'status'=>mb_substr(sstr($r['status']),0,32),'worker'=>mb_substr(sstr($r['worker']),0,32),'prompt'=>sstr($r['prompt']),'created_at'=>mb_substr(sstr($r['created_at']),0,32),'started_at'=>mb_substr(sstr($r['started_at']),0,32),'finished_at'=>mb_substr(sstr($r['finished_at']),0,32),'attempts'=>max(0,inum($r['attempts'],0)),'finish_kind'=>mb_substr(sstr($r['finish_kind']),0,64)]; /* taskRowStrict: tampered '1.9' id/priority/attempts must not round to 1 */
      json_out(['tasks'=>$out]);
    }
    if($api==='task'){ if(!is_operator()) json_out(['error'=>'タスク詳細は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */;
      $st=qdb()->prepare("SELECT id,priority,substr(status,1,32) AS status,substr(worker,1,32) AS worker,substr(prompt,1,20000) prompt,substr(result,1,20000) result,substr(error,1,2000) error,substr(created_at,1,32) AS created_at,substr(started_at,1,32) AS started_at,substr(finished_at,1,32) AS finished_at,attempts,substr(finish_kind,1,64) AS finish_kind,substr(last_error,1,2000) last_error FROM tasks WHERE id=?"); /* tasksColsBounded */ $st->execute([inum($_GET['id']??0)]);
      $r=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* taskDetailCursorFix: the task detail read must release its cursor explicitly before the response assembly that follows */ if(!$r) json_out(['error'=>'タスクが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      json_out(['task'=>['id'=>max(0,inum($r['id'],0)),'priority'=>max(0,min(10,inum($r['priority'],0))),'status'=>mb_substr(sstr($r['status']),0,32),'worker'=>mb_substr(sstr($r['worker']),0,32),'prompt'=>sstr($r['prompt']),'result'=>sstr($r['result']),'error'=>sstr($r['error']),'created_at'=>mb_substr(sstr($r['created_at']),0,32),'started_at'=>mb_substr(sstr($r['started_at']),0,32),'finished_at'=>mb_substr(sstr($r['finished_at']),0,32),'attempts'=>max(0,inum($r['attempts'],0)),'finish_kind'=>mb_substr(sstr($r['finish_kind']),0,64),'last_error'=>sstr($r['last_error'])]]); /* taskRowStrict */
    }
    if($api==='enqueue' && $_SERVER['REQUEST_METHOD']==='POST'){ if(!is_operator()) json_out(['error'=>'タスク投入は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */;
      $b=body(); $prompt=trim(sstr($b['prompt']??''));
      if($prompt===''||mb_strlen($prompt)>20000) json_out(['error'=>'タスク投入の指示文が不正です（1〜20000文字）','error_code'=>'validation'],400) /* phpValidationCode */;
      if(rate_blocked()) json_out(['error'=>'安全停止中のためタスクを投入できません（クレジット残高不足または残量状態不明）','error_code'=>'safe_stop'],409) /* phpSafeStopCode */; /* rateSafeStopStrict */
      $r=daemon_send(['type'=>'enqueue','prompt'=>$prompt,'priority'=>max(0,min(10,inum($b['priority']??0)))]);
      if(!$r) json_out(['error'=>'デーモンへ接続できませんでした','error_code'=>'daemon_unreachable'],502); /* phpUploadDaemonCode */
      $eid=max(0,inum($r['id']??0)); /* enqueueIdStrict: array/1.9 daemon id must not warn or round */
      audit('enqueue','task '.$eid);
      json_out(['ok'=>true,'id'=>$eid>0?$eid:null]);
    }
    if($api==='cancel' && $_SERVER['REQUEST_METHOD']==='POST'){ if(!is_operator()) json_out(['error'=>'タスク取消は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */;
      $b=body(); $id=inum($b['id']??null,0);
      if($id<=0) json_out(['error'=>'タスクIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $r=daemon_send(['type'=>'cancel','id'=>$id]);
      if(!$r) json_out(['error'=>'デーモンへ接続できませんでした（取消が反映されていない可能性があります）','error_code'=>'daemon_unreachable'],502); /* phpUploadDaemonCode phpDaemonMsgUnified: same daemon_send failure wording as enqueue, with the cancel-specific caveat kept */
      audit('cancel','task '.$id);
      json_out(['ok'=>true,'cancelled'=>($r['ok']??false)===true]); /* daemonOkStrict: "false" string is not cancelled */
    }
    if($api==='mention_translate' && $_SERVER['REQUEST_METHOD']==='POST'){ if(!is_operator()) json_out(['error'=>'翻訳は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */;
      $b=body(); $text=trim(sstr($b['text']??''));
      if($text===''||mb_strlen($text)>1000) json_out(['error'=>'翻訳する文が不正です（1〜1000文字）','error_code'=>'validation'],400) /* phpValidationCode */;
      // mentionTranslateDirection: translation-preset rule — Hangul to Japanese, Japanese to English, anything else to Japanese. The prompt formats are the ones verified end-to-end on the local (closed) route.
      // mentionTranslateHangulRanges: explicit Hangul ranges instead of \p{Hangul}, which in this PCRE build also matches U+3002 (。) and would misroute Japanese sentences ending in 。
      if(preg_match('/[\x{AC00}-\x{D7A3}\x{1100}-\x{11FF}\x{3130}-\x{318F}\x{A960}-\x{A97F}\x{D7B0}-\x{D7FB}]/u',$text)) $prompt='次の韓国語を日本語に翻訳してください。訳文だけを出力してください。: '.$text;
      elseif(preg_match('/[\p{Hiragana}\p{Katakana}\p{Han}]/u',$text)) $prompt='次の日本語を英語に翻訳してください。訳文だけを出力してください。: '.$text;
      else $prompt='次の英語を日本語に翻訳してください。訳文だけを出力してください。: '.$text;
      // mentionTranslateClosed: the text travels only as a closed task to the local worker; it is never written to WebUI logs or audit detail, and the translation is returned in this response only (no WebUI-side persistence).
      $r=daemon_send(['type'=>'enqueue','prompt'=>$prompt,'priority'=>5,'mode'=>'closed']);
      if(!$r) json_out(['error'=>'デーモンへ接続できませんでした','error_code'=>'daemon_unreachable'],502); /* phpUploadDaemonCode */
      $tid=max(0,inum($r['id']??0)); /* mentionTranslateIdStrict */
      if($tid<=0) json_out(['error'=>'タスク投入の応答が不正でした','error_code'=>'daemon_bad_response'],502);
      audit('mention_translate','task '.$tid); /* mentionTranslateAuditFactOnly: the audit row records the fact and the task id, never the text */
      $deadline=time()+80; $status=''; $result=''; $finishKind='';
      while(true){
        $row=false;
        try{ $st=qdb()->prepare("SELECT substr(status,1,32) AS status,substr(result,1,20000) AS result,substr(finish_kind,1,64) AS finish_kind FROM tasks WHERE id=? AND mode='closed'"); $st->execute([$tid]); $row=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); }
        catch(Throwable $e){ error_log('magi mention translate poll error class='.get_class($e)); } /* mentionTranslatePollLog: error class only, never the text */
        if(is_array($row)){ $status=sstr($row['status']); $finishKind=sstr($row['finish_kind']);
          if($status==='done'){ $result=trim(sstr($row['result'])); break; }
          if($status!=='queued'&&$status!=='running') break; }
        if(time()>=$deadline) json_out(['error'=>'翻訳が時間内に終わりませんでした','error_code'=>'translate_timeout'],504);
        usleep(500000);
      }
      if($status!=='done') json_out(['error'=>'翻訳に失敗しました'.($finishKind!==''?'（'.$finishKind.'）':''),'error_code'=>'translate_failed'],502);
      if($result==='') json_out(['error'=>'翻訳結果が空でした','error_code'=>'empty_result'],502);
      json_out(['ok'=>true,'translation'=>$result]);
    }
    if($api==='upload' && $_SERVER['REQUEST_METHOD']==='POST'){
      global $UPLOAD_DIR,$UPLOAD_MAX;
      $f=$_FILES['file']??null;
      if(!is_array($f)||($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) json_out(['error'=>'添付ファイルのアップロードに失敗しました','error_code'=>'upload_'.(is_array($f)?inum($f['error']??UPLOAD_ERR_NO_FILE):UPLOAD_ERR_NO_FILE)],400); /* phpUploadDaemonCode: php upload error number only */
      if(!is_uploaded_file(sstr($f['tmp_name']??''))) json_out(['error'=>'添付アップロードファイルが不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */;
      $size=inum(@filesize(sstr($f['tmp_name']??''))); /* filesizeStrict */
      if($size<=0||$size>$UPLOAD_MAX) json_out(['error'=>'添付ファイルは20MBまでです','error_code'=>'file_too_large'],413) /* phpTooLargeCode */;
      if(!data_subdir_ok($UPLOAD_DIR)) json_out(['error'=>'アップロード保存先を作成できませんでした','error_code'=>'upload_dir'],500) /* phpConnectSaveCode */; /* uploadDirSafe: symlinked upload dir must not redirect writes */ @chmod($UPLOAD_DIR,0770);
      $id=bin2hex(random_bytes(16)); $stored=$id.'.bin'; $dest=$UPLOAD_DIR.'/'.$stored; if(is_link($dest)) @unlink($dest); /* uploadDirSafe */
      // uploadNameCtrl: filenames flow into prompts and audit lines
      $name=mb_substr(trim(sstr(preg_replace('/[\x00-\x1F\x7F]/u',' ',basename(sstr($f['name']??'file'))))),0,200); if($name==='') $name='file'; /* fileMimeCastSafe */
      // Per-user quota check + insert atomically: parallel uploads must
      // not all pass the 200件/500MB check before any row exists.
      $udb=wdb(); $udb->exec('BEGIN IMMEDIATE');
      try{
        $uq=$udb->prepare("SELECT COUNT(*) c,COALESCE(SUM(size),0) bytes FROM uploads WHERE username=?");
        $uq->execute([session_user()]); $urow=$uq->fetch(PDO::FETCH_ASSOC); $uq->closeCursor();
        if(inum($urow['c']??null,200)>=200||inum($urow['bytes']??null,500*1024*1024)+$size>500*1024*1024){ /* uploadQuotaStrict: corrupt aggregate must not reset quota */
          try{ $udb->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi upload rollback error stage=cap_reached class='.get_class($rbE)); throw $rbE; } /* uploadRollbackStageLog */
          json_out(['error'=>'アップロード上限（200件/500MB）です。古い添付を削除してください','error_code'=>'cap_reached'],409) /* phpCapCode */; }
        if(!move_uploaded_file(sstr($f['tmp_name']??''),$dest)){
          try{ $udb->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi upload rollback error stage=save_failed class='.get_class($rbE)); throw $rbE; } /* uploadRollbackStageLog */ json_out(['error'=>'添付ファイルの保存に失敗しました','error_code'=>'save_failed'],500) /* phpConnectSaveCode */; }
        @chmod($dest,0644);
        $mime=sstr(mime_content_type($dest)?:'application/octet-stream'); /* fileMimeCastSafe */
        $udb->prepare("INSERT INTO uploads(id,original_name,stored_name,size,mime,username,created_at) VALUES(?,?,?,?,?,?,datetime('now','+9 hours'))")
          ->execute([$id,$name,$stored,$size,$mime,sstr($_SESSION['user']??'')]);
        $udb->exec('COMMIT');
      }catch(Throwable $e){ try{ $udb->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */
        @unlink($dest); throw $e; }
      audit('upload',$name.' '.$size);
      json_out(['ok'=>true,'id'=>$id,'name'=>$name,'size'=>$size,'mime'=>$mime]);
    }
    if($api==='upload_delete' && $_SERVER['REQUEST_METHOD']==='POST'){
      global $UPLOAD_DIR;
      $b=body(); $id=sstr($b['id']??'');
      if(!preg_match('/^[a-f0-9]{32}$/',$id)) json_out(['error'=>'添付ファイルIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $st=wdb()->prepare("SELECT substr(stored_name,1,100) AS stored_name,substr(username,1,100) AS username FROM uploads WHERE id=?"); /* uploadDeleteRowBounded */ $st->execute([$id]);
      $row=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* uploadDeleteCursorFix: the fetched row must release its cursor explicitly before the DELETE write that follows */
      if(!$row) json_out(['error'=>'削除する添付ファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $upOwner=sstr($row['username']??'');
      if($upOwner!==session_user() && !($upOwner===''&&session_user()===sstr(cfg()['username']??'magi')))
        json_out(['error'=>'削除する添付ファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      // uploadDeleteOwnerCond: re-check ownership in the DELETE itself
      $del=wdb()->prepare("DELETE FROM uploads WHERE id=? AND username=?");
      $del->execute([$id,$upOwner]);
      if($del->rowCount()===0) json_out(['error'=>'削除する添付ファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      if(!is_link($UPLOAD_DIR)){ $up=regular_file_inside($UPLOAD_DIR,basename(sstr($row['stored_name']??''))); if($up!==null) @unlink($up); } /* deleteDirLinkSafe fileMimeCastSafe */
      audit('upload_delete',$id);
      json_out(['ok'=>true]);
    }
    if($api==='image'){
      global $IMAGE_DIR;
      $id=sstr($_GET['id']??'');
      if(!preg_match('/^[a-f0-9]{32}\.(png|jpg|jpeg|webp|gif)$/',$id)) json_out(['error'=>'取得する画像IDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $path=regular_file_inside($IMAGE_DIR,$id);
      if($path===null||!image_can_access($id)) json_out(['error'=>'取得する画像が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $mime=sstr(mime_content_type($path)?:''); /* fileMimeCastSafe */
      if(!in_array($mime,['image/png','image/jpeg','image/webp','image/gif'],true)) json_out(['error'=>'取得する画像が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $fsz=@filesize($path); if($fsz===false) json_out(['error'=>'取得する画像が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; // fileSendSizeCheck
      header('Content-Type: '.$mime);
      header('Cache-Control: private, no-cache');
      if(sstr($_GET['dl']??'')==='1'){ /* dlStrict: dl=false/array must not force download */
        $name=preg_replace('/[^A-Za-z0-9._-]/','_',sstr($_GET['name']??$id));
        $name=substr($name,0,100); if($name===''||preg_match('/^\.+$/',$name)) $name=$id;
        header('Content-Disposition: attachment; filename="'.$name.'"');
      }
      send_file_exact($path); /* fileSendExact */
    }
    if($api==='chat' && $_SERVER['REQUEST_METHOD']==='POST'){
      global $UPLOAD_DIR;
      $b=body(); $msg=trim(sstr($b['message']??''));
      // Nonexistent IDs must not consume the 5 attachment slots: scan
      // candidates (bounded) and collect existing uploads up to 5.
      $attIds=is_array($b['attachment_ids']??null)?array_slice(array_values(array_filter(array_unique(array_map('sstr',$b['attachment_ids'])),fn($x)=>preg_match('/^[a-f0-9]{32}$/',$x))),0,100):[];
      $atts=[];
      foreach($attIds as $aid){ if(count($atts)>=5) break;
        $st=wdb()->prepare("SELECT id,substr(original_name,1,200) AS original_name,substr(stored_name,1,100) AS stored_name,size,substr(mime,1,100) AS mime,substr(username,1,100) AS username FROM uploads WHERE id=?"); $st->execute([$aid]); /* attachmentRowStrict */
        $row=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* chatAttachCursorFix: each candidate read must release its cursor explicitly before the chat insert that follows */ if($row && sstr($row['username']??'')===session_user()
          && preg_match('/^[a-f0-9]{32}\.bin$/',sstr($row['stored_name']??''))){ /* attachmentRowStrict: tampered stored_name must not reach path/prompt */
          $row['id']=$aid; /* attachIdJsonStrict: tampered row id (invalid UTF-8) must not make attachments json_encode fail to false */
          $row['original_name']=mb_substr(sstr($row['original_name']??'file'),0,200);
          $row['size']=max(0,inum($row['size']??0,0)); $row['mime']=mb_substr(sstr($row['mime']??''),0,100);
          $atts[]=$row; } }
      if(($msg===''&&!$atts)||mb_strlen($msg)>10000) json_out(['error'=>'メッセージが不正です','error_code'=>'validation'],400) /* phpValidationCode */;
      // kaoriPresetPeek: resolve the target project before the worker-path
      // gates. Instructions to Kaori consume no Codex credits, so the
      // credit safe-stop and the worker pending cap must not block them;
      // project access itself is re-checked after the regular resolution.
      $kaoriTarget=false;
      { $peekPid=null;
        if(array_key_exists('project_id',$b)){ if($b['project_id']!==null){ $vp0=valid_project_id($b['project_id']); if($vp0!==null&&$vp0>0) $peekPid=$vp0; } }
        else { $cur0=projects_state()['current_project_id']; if($cur0!==null) $peekPid=$cur0; }
        $peekKind=$peekPid!==null?project_kind(wdb(),$peekPid):null;
        if($peekKind==='kaori'||$peekKind==='shiori') $kaoriTarget=true; } /* directChannelPeek: Shiori posts run on the local LLM, not the Codex workers, so the same bypass applies */
      if(!$kaoriTarget && rate_blocked()) json_out(['error'=>'安全停止中のためチャットを送信できません（クレジット残高不足または残量状態不明）','error_code'=>'safe_stop'],409) /* phpSafeStopCode */; /* rateSafeStopStrict */
      if(!$kaoriTarget && pending_chat_limit_reached()) json_out(['error'=>'チャットを送信できません。実行中のチャットが多すぎます（上限30件）。完了を待ってから再送してください','error_code'=>'chat_rate_limit'],429) /* phpRateCode */;
      $prompt=$msg; $inlineBudget=100000;
      foreach($atts as $a){
        $prompt.="\n\n[添付ファイル: ".$a['original_name']." (".$a['size']." bytes, ".$a['mime'].", 保存先 ".$UPLOAD_DIR."/".$a['stored_name'].")]";
        $path=regular_file_inside($UPLOAD_DIR,sstr($a['stored_name']??'')); /* fileMimeCastSafe */
        if($inlineBudget>0 && inum($a['size']??null,100001)<=100000 /* uploadQuotaStrict */ && preg_match('#^(text/|application/(json|xml))#',sstr($a['mime']??'')) /* fileMimeCastSafe */ && $path!==null && inum(@filesize($path)) /* filesizeStrict */<=100000){
          $content=sstr(@file_get_contents($path,false,null,0,100001)); // attachInlineCap attachInlineOverflow attachInlineCastSafe
          if(strlen($content)<=100000&&mb_check_encoding($content,'UTF-8')){ // attachInlineOverflow
            // Total inline cap: 5x100KB attachments must not blow the
            // worker prompt up to ~500KB.
            $trunc=mb_strlen($content)>$inlineBudget; // attachInlineTruncNote
            $content=mb_substr($content,0,$inlineBudget);
            $inlineBudget-=mb_strlen($content);
            $prompt.="\n--- 添付内容 ---\n".$content
              .($trunc?"\n（上限のため一部のみ）":'') // attachInlineTruncNote
              ."\n--- ここまで ---"; }
        }
      }
      $disp=$msg; foreach($atts as $a) $disp.=($disp===''?'':"\n").'📎 '.$a['original_name'];
      $db=wdb();
      if(array_key_exists('project_id',$b)){
        if($b['project_id']===null) $pid=null;
        else { $pid=valid_project_id($b['project_id']);
          if($pid===null) json_out(['error'=>'チャット送信のプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
          $pid=$pid===0?null:$pid; }
      } else $pid=projects_state()['current_project_id'];
      require_project_access($pid);
      if($pid!==null && project_kind($db,$pid)==='kaori'){
        // kaoriPresetSubmit: instructions to Kaori never reach the Codex
        // workers or the orchestrator. The chat row, the queue row and the
        // first audit row are written in one transaction (if the audit
        // cannot be recorded, the instruction is not accepted at all);
        // every later state transition belongs to the dedicated
        // kaori-queue command. The instruction body is the message itself;
        // attachment contents are data, never part of the instruction.
        if(!is_operator()) json_out(['error'=>'指定プロジェクトへのアクセス権がありません','error_code'=>'not_member'],403) /* phpProjectNotMemberReason */;
        $db->exec('BEGIN IMMEDIATE');
        try{
          $db->prepare("INSERT INTO chat(message,task_id,created_at,attachments,context,state,project_id,username,target_lang) VALUES(?,NULL,datetime('now','+9 hours'),?,?, 'pending',?,?,NULL)")
            ->execute([$disp,json_encode(array_column($atts,'id'),JSON_INVALID_UTF8_SUBSTITUTE)?:'[]',$msg,$pid,session_user()]);
          $kChatId=inum($db->lastInsertId()) /* lastInsertStrict */;
          $kNow=time();
          $db->prepare("INSERT INTO kaori_instructions(chat_id,accept_key,username,body,body_hash,state,reflect_state,created_epoch,start_deadline_epoch,created_at,updated_at) VALUES(?,?,?,?,?,'received','pending',?,?,datetime('now','+9 hours'),datetime('now','+9 hours'))")
            ->execute([$kChatId,hash('sha256','kaori-accept:'.session_user().':'.$kChatId),session_user(),$msg,hash('sha256',$msg),$kNow,$kNow+86400]);
          $kInsId=inum($db->lastInsertId()) /* lastInsertStrict */;
          $db->prepare("INSERT INTO kaori_audit(instruction_id,operation_id,execution_id,approval_id,actor,event,detail,created_at) VALUES(?,?,NULL,NULL,?,'received',?,datetime('now','+9 hours'))")
            ->execute([$kInsId,'op-'.$kInsId.'-1','webui:'.session_user(),json_encode(['chat_id'=>$kChatId],JSON_INVALID_UTF8_SUBSTITUTE)?:'{}']);
          $db->exec('COMMIT');
        }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
        audit('kaori_instruction','instruction '.$kInsId.' chat '.$kChatId); /* kaoriAuditFactOnly: the ops audit records the fact and the ids, never the instruction text */
        json_out(['ok'=>true,'chat_id'=>$kChatId]);
      }
      if($pid!==null && project_kind($db,$pid)==='shiori'){
        // shioriPresetSubmit: posts to the Shiori preset are answered by
        // the local LLM (daemon 'local' slot, closed tasks) through
        // PHP/app/shiori-worker.php. They never reach the Codex workers
        // or the orchestrator. Chat row, queue row and the first audit
        // row are written in one transaction; the instruction body is
        // the message itself and attachment contents are never inlined.
        if(!is_operator()) json_out(['error'=>'指定プロジェクトへのアクセス権がありません','error_code'=>'not_member'],403) /* phpProjectNotMemberReason */;
        $db->exec('BEGIN IMMEDIATE');
        try{
          $db->prepare("INSERT INTO chat(message,task_id,created_at,attachments,context,state,project_id,username,target_lang) VALUES(?,NULL,datetime('now','+9 hours'),?,?, 'pending',?,?,NULL)")
            ->execute([$disp,json_encode(array_column($atts,'id'),JSON_INVALID_UTF8_SUBSTITUTE)?:'[]',$msg,$pid,session_user()]);
          $sChatId=inum($db->lastInsertId()) /* lastInsertStrict */;
          $sNow=time();
          $db->prepare("INSERT INTO shiori_instructions(chat_id,accept_key,username,body,body_hash,state,reflect_state,created_epoch,start_deadline_epoch,created_at,updated_at) VALUES(?,?,?,?,?,'received','pending',?,?,datetime('now','+9 hours'),datetime('now','+9 hours'))")
            ->execute([$sChatId,hash('sha256','shiori-accept:'.session_user().':'.$sChatId),session_user(),$msg,hash('sha256',$msg),$sNow,$sNow+86400]);
          $sInsId=inum($db->lastInsertId()) /* lastInsertStrict */;
          $db->prepare("INSERT INTO shiori_audit(instruction_id,operation_id,execution_id,approval_id,actor,event,detail,created_at) VALUES(?,?,NULL,NULL,?,'received',?,datetime('now','+9 hours'))")
            ->execute([$sInsId,'op-'.$sInsId.'-1','webui:'.session_user(),json_encode(['chat_id'=>$sChatId],JSON_INVALID_UTF8_SUBSTITUTE)?:'{}']);
          $db->exec('COMMIT');
        }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
        audit('shiori_instruction','instruction '.$sInsId.' chat '.$sChatId); /* shioriAuditFactOnly: the ops audit records the fact and the ids, never the instruction text */
        json_out(['ok'=>true,'chat_id'=>$sChatId]);
      }
      $tl=sstr($b['target_lang']??''); if(!in_array($tl,['ja','ko','en'],true)) $tl='';
      if($tl!==''&&!($pid!==null&&project_kind($db,$pid)==='translate')) $tl=''; /* translateTargetLangGate: the output-language choice applies only inside the translate preset */
      $db->exec('BEGIN IMMEDIATE');
      try{
        $st=$db->prepare("SELECT COUNT(*) FROM chat WHERE username=? AND state IN ('pending','discussing','integrating') AND (project_id IS NULL OR project_id NOT IN (SELECT id FROM projects WHERE kind IN ('kaori','shiori'))) /* kaoriPendingCapExempt: Kaori instructions wait on Kaori, not on the workers, so they must not consume the worker pending caps */");
        $st->execute([session_user()]); $pending=inum($st->fetchColumn()) /* countFetchStrict */; $st->closeCursor();
        if($pending>=30){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi chat pending rollback error stage=chat_submit class='.get_class($rbE)); throw $rbE; } /* chatPendingRollbackStageLog */
          json_out(['error'=>'チャットを送信できません。実行中のチャットが多すぎます（上限30件）。完了を待ってから再送してください','error_code'=>'chat_rate_limit'],429) /* phpRateCode */; }
        $db->prepare("INSERT INTO chat(message,task_id,created_at,attachments,context,state,project_id,username,target_lang) VALUES(?,NULL,datetime('now','+9 hours'),?,?, 'pending',?,?,?)")
          ->execute([$disp,json_encode(array_column($atts,'id'),JSON_INVALID_UTF8_SUBSTITUTE)?:'[]',$prompt,$pid,session_user(),$tl===''?null:$tl]); /* attachIdJsonStrict */
        $chatId=inum($db->lastInsertId()) /* lastInsertStrict */;
        $db->exec('COMMIT');
      }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
      global $ORCHESTRATOR,$WEBUI_DATA;
      $cmd='nohup php '.escapeshellarg($ORCHESTRATOR).' '.(int)$chatId.' >> '.escapeshellarg(orch_log_path()).' 2>&1 &';
      exec($cmd,$execOut,$execCode); if($execCode!==0) error_log('magi chat launch error stage=orchestrator chat='.$chatId); /* orchLaunchExecLog: a failed orchestrator launch leaves the chat in 'pending' forever; the launch result must be checked */
      audit('chat','magi chat '.$chatId);
      json_out(['ok'=>true,'chat_id'=>$chatId]);
    }
    if($api==='face'){
      $f=basename(sstr($_GET['f']??''));
      if(!preg_match('/^[A-Za-z0-9_-]+\.png$/',$f)) json_out(['error'=>'ファイル指定が不正です','error_code'=>'invalid_hash'],400) /* phpInvalidHashCode */;
      $path=regular_file_inside(__DIR__.'/faces',$f); if($path===null) json_out(['error'=>'取得する顔画像が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      if(sstr(mime_content_type($path)?:'')!=='image/png') json_out(['error'=>'取得する顔画像が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; // faceMime fileMimeCastSafe
      $fsz=@filesize($path); if($fsz===false) json_out(['error'=>'取得する顔画像が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; // fileSendSizeCheck
      header('Content-Type: image/png');
      header('Cache-Control: private, no-cache'); send_file_exact($path); /* fileSendExact */
    }
    if($api==='chat'){
      $vpid=isset($_GET['pid'])?valid_project_id($_GET['pid']):null;
      if(isset($_GET['pid']) && $vpid===null) json_out(['error'=>'チャット取得のプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $pid=isset($_GET['pid'])?($vpid===0?null:$vpid):projects_state()['current_project_id'];
      require_project_access($pid);
      // chatWhitelist: only fields the UI renders
      $chatCols="id,substr(message,1,20000) AS message,substr(created_at,1,32) AS created_at,substr(state,1,32) AS state,substr(mode,1,32) AS mode,substr(viewpoints,1,2000) AS viewpoints,rounds,substr(answer,1,100000) AS answer,substr(error_text,1,2000) AS error_text,substr(images,1,20000) AS images,task_id"; /* chatRowStrict: unbounded chat text must not load/return whole */
      if($pid===null){ $st=wdb()->prepare("SELECT $chatCols FROM chat WHERE (project_id IS NULL OR project_id NOT IN (SELECT id FROM projects)) AND username=? ORDER BY id DESC LIMIT 50"); $st->execute([session_user()]); $rows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* chatOrphanCursorFix: the orphan chat list read must release its cursor explicitly before the task-result reads that follow */ }
      elseif(project_kind(wdb(),$pid)==='translate'){ $st=wdb()->prepare("SELECT $chatCols FROM chat WHERE project_id=? AND username=? ORDER BY id DESC LIMIT 50"); $st->execute([$pid,session_user()]); $rows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* chatTranslateCursorFix: the translate chat list read must release its cursor explicitly before the task-result reads that follow */ }
      else { $st=wdb()->prepare("SELECT $chatCols FROM chat WHERE project_id=? ORDER BY id DESC LIMIT 50"); $st->execute([$pid]); $rows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* chatProjectCursorFix: the project chat list read must release its cursor explicitly before the task-result reads that follow */ }
      $q=qdb();
      foreach($rows as &$row){
        $row['id']=max(0,inum($row['id'],0)); $row['rounds']=max(0,min(10,inum($row['rounds']??0,0))); /* chatRowStrict: tampered id/rounds/task_id must not round */
        $row['task_id']=($ctid=inum($row['task_id']??0,0))>0?$ctid:null;
        foreach(['message','created_at','state','mode','viewpoints','answer','error_text','images'] as $ck) $row[$ck]=sstr($row[$ck]??'');
        $row['status']=$row['state']!==''?$row['state']:null; $row['result']=$row['answer']!==''?$row['answer']:null;
        if($row['task_id'] && empty($row['result'])){ $st=$q->prepare("SELECT /*chatTaskResultSubstr*/ substr(status,1,32) AS status,substr(result,1,20000) result /* chatTaskStatusBounded */,substr(error,1,2000) error FROM tasks WHERE id=?"); $st->execute([$row['task_id']]); $t=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* chatTaskResultCursorFix: the task-result read must release its cursor explicitly before the row rewrite that follows */ if($t){if(empty($row['status']))$row['status']=mb_substr(sstr($t['status']),0,32);$row['result']=sstr($t['result']);$row['error']=sstr($t['error']);} }
      } unset($row);
      json_out(['chat'=>array_reverse($rows),'project_id'=>$pid]);
    }
    if($api==='settings'){
      if($_SERVER['REQUEST_METHOD']==='POST'){
        $b=body();
        $pid=array_key_exists('project_id',$b)?valid_project_id($b['project_id']):(current_project_id()??0);
        if($pid===null) json_out(['error'=>'設定保存のプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
        if(shared_settings_forbidden($pid)) json_out(['error'=>'一時チャットの共有設定は運用者のみ変更できます','error_code'=>'operator_only'],403) /* phpOperatorCode */;
        require_project_access($pid);
        $settingsLock=settings_lock(); $cur=chat_settings($pid); $legacy=pick_project_settings(chat_settings(-1));
        $beforeEntry=pick_project_settings($cur); $beforeCommon=[]; foreach(common_setting_keys() as $ck) $beforeCommon[$ck]=$cur[$ck]??null; /* settingsSaveChangeTraceLog */
        $commonWritable=is_operator();
        foreach(['chat_viewpoints'=>[1,5],'chat_rounds'=>[1,3],'chat_cap'=>[500,10000]] as $k=>$r){
          $iv=inum($b[$k]??null,PHP_INT_MIN);
          if($iv!==PHP_INT_MIN) $cur[$k]=max($r[0],min($r[1],$iv)); }
        if($commonWritable && isset($b['mode']) && in_array($b['mode'],['open','local'],true)) $cur['mode']=$b['mode'];
        if($commonWritable && isset($b['input_send_mode']) && in_array($b['input_send_mode'],['enter','button'],true)) $cur['input_send_mode']=$b['input_send_mode'];
        if($commonWritable && isset($b['persona_model']) && in_array($b['persona_model'],['local','codex'],true)) $cur['persona_model']=$b['persona_model']; /* personaModelSetting */
        if($commonWritable && isset($b['waitfx_effect']) && in_array($b['waitfx_effect'],['random','wheat','fumie','moonorbit','dots','ring','dualring','particles','ripple','bubbles','hourglass','grid','equalizer','morph','dice','cat','coffee','daynight','season','paperplane','senkohanabi','kazaguruma','daruma','fuurin','taketombo','sasabune'],true)) $cur['waitfx_effect']=$b['waitfx_effect']; /* waitFxSetting */
        if($commonWritable && isset($b['waitfx_interval'])){ $wfi=inum($b['waitfx_interval'],PHP_INT_MIN); if(in_array($wfi,[5,10,15,20,30,45,60,90,120,180],true)) $cur['waitfx_interval']=$wfi; } /* waitFxIntervalSetting */
        if($commonWritable && isset($b['font_color'])){ $fc=sstr($b['font_color']); if($fc===''||preg_match('/^#[0-9a-fA-F]{6}$/',$fc)) $cur['font_color']=strtolower($fc); } /* fontColorSetting */
        if($commonWritable && isset($b['telop_enabled'])) $cur['telop_enabled']=boolval_strict($b['telop_enabled'],$cur['telop_enabled']); /* telopSetting: strict bool only; anything else keeps the stored value */
        if($commonWritable && isset($b['image_templates']) && is_array($b['image_templates'])) $cur['image_templates']=image_templates_sanitize($b['image_templates']);
        if(isset($b['image_template_id'])) $cur['image_template_id']=preg_replace('/[^A-Za-z0-9_-]/','',sstr($b['image_template_id']));
        if(!in_array($cur['image_template_id'],array_column($cur['image_templates'],'id'),true)) $cur['image_template_id']='';
        if($commonWritable && isset($b['image_touches']) && is_array($b['image_touches'])) $cur['image_touches']=image_touches_sanitize($b['image_touches']);
        if(isset($b['image_touch_id'])) { $tid=preg_replace('/[^A-Za-z0-9_-]/','',sstr($b['image_touch_id'])); if($tid===''||in_array($tid,array_column($cur['image_touches'],'id'),true)) $cur['image_touch_id']=$tid; }
        if(!in_array($cur['image_touch_id'],array_column($cur['image_touches'],'id'),true)) $cur['image_touch_id']='';
        $md=inum($b['movie_duration_sec']??null,PHP_INT_MIN); if($md!==PHP_INT_MIN) $cur['movie_duration_sec']=max(1,min(3600,$md));
        if(isset($b['movie_subtitles'])) $cur['movie_subtitles']=boolval_strict($b['movie_subtitles'],$cur['movie_subtitles']);
        if(in_array($b['movie_subtitle_font']??null,['','notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'],true)) $cur['movie_subtitle_font']=$b['movie_subtitle_font'];
        if($commonWritable && isset($b['characters']) && is_array($b['characters'])) $cur['characters']=characters_sanitize($b['characters']);
        if(isset($b['character_id'])) { $cid=preg_replace('/[^A-Za-z0-9_-]/','',sstr($b['character_id'])); if($cid===''||in_array($cid,array_column($cur['characters'],'id'),true)) $cur['character_id']=$cid; }
        if(!in_array($cur['character_id'],array_column($cur['characters'],'id'),true)) $cur['character_id']='';
        if(isset($b['story']) && is_array($b['story'])) $cur['story']=story_sanitize($b['story']);
        if(isset($b['voice']) && is_array($b['voice'])) $cur['voice']=voice_sanitize($b['voice']);
        if(isset($b['movie_edit']) && is_array($b['movie_edit'])) $cur['movie_edit']=movie_edit_sanitize($b['movie_edit']);
        if($commonWritable && isset($b['bgm_presets']) && is_array($b['bgm_presets'])) $cur['bgm_presets']=bgm_presets_sanitize($b['bgm_presets']);
        if(isset($b['bgm_id'])) { $bid=preg_replace('/[^A-Za-z0-9_-]/','',sstr($b['bgm_id'])); if($bid===''||in_array($bid,array_column($cur['bgm_presets'],'id'),true)) $cur['bgm_id']=$bid; }
        if(!in_array($cur['bgm_id'],array_column($cur['bgm_presets'],'id'),true)) $cur['bgm_id']='';
        $cur['story']=story_cast_filter($cur['story'],$cur['characters']);
        // Split write: common keys to top level, project keys to this
        // project's entry; legacy top-level project keys stay as defaults.
        $store=$cur; $ps=is_array($cur['project_settings']??null)?$cur['project_settings']:[];
        $ps[sstr($pid) /* stringIdStrict */]=pick_project_settings($cur);
        foreach($legacy as $k=>$v) $store[$k]=$v;
        $store['project_settings']=$ps; unset($store['settings_project_id']);
        if(!settings_store_write($store)) json_out(['error'=>'プロジェクト設定の保存に失敗しました','error_code'=>'settings_write'],500); /* phpSaveStageCode */
        $afterCommon=[]; foreach(common_setting_keys() as $ck) $afterCommon[$ck]=$cur[$ck]??null; settings_save_trace('settings',$pid,$beforeEntry,pick_project_settings($cur),$beforeCommon,$afterCommon); /* settingsSaveChangeTraceLog */
        audit('settings','project='.$pid);
        $resp=$cur; unset($resp['project_settings']); json_out(['ok'=>true,'settings'=>$resp,'project_id'=>$pid,'scope'=>settings_scope()]);
      }
      $pid=isset($_GET['pid'])?valid_project_id($_GET['pid']):(current_project_id()??0);
      if($pid===null) json_out(['error'=>'設定取得のプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      require_project_access($pid);
      $resp=chat_settings($pid); unset($resp['project_settings']); json_out(['settings'=>$resp,'project_id'=>$pid,'scope'=>settings_scope()]);
    }

    if($api==='movie_edit'){
      if($_SERVER['REQUEST_METHOD']==='POST'){
        $b=body();
        $pid=array_key_exists('project_id',$b)?valid_project_id($b['project_id']):(current_project_id()??0);
        if($pid===null) json_out(['error'=>'ムービー編集保存のプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
        if(shared_settings_forbidden($pid)) json_out(['error'=>'一時チャットのムービー編集設定は運用者のみ変更できます','error_code'=>'operator_only'],403) /* phpOperatorCode */;
        require_project_access($pid);
        if(!is_array($b['movie_edit']??null)) json_out(['error'=>'ムービー編集データが不正です','error_code'=>'invalid_value'],400) /* phpInvalidValueCode */;
        $settingsLock=settings_lock(); $cur=chat_settings($pid); $legacy=pick_project_settings(chat_settings(-1));
        $beforeEntry=pick_project_settings($cur); /* settingsSaveChangeTraceLog */
        $cur['movie_edit']=movie_edit_sanitize($b['movie_edit']);
        $total=0.0; foreach($cur['movie_edit']['cuts'] as $c) $total+=$c['duration'];
        $cur['movie_duration_sec']=max(1,min(3600,inum(round($total)))) /* roundCastStrict */;
        $store=$cur; $ps=is_array($cur['project_settings']??null)?$cur['project_settings']:[];
        $ps[sstr($pid) /* stringIdStrict */]=pick_project_settings($cur);
        foreach($legacy as $k=>$v) $store[$k]=$v;
        $store['project_settings']=$ps; unset($store['settings_project_id']);
        if(!settings_store_write($store)) json_out(['error'=>'ムービー編集設定の保存に失敗しました','error_code'=>'settings_write'],500); /* phpSaveStageCode */
        settings_save_trace('movie_edit',$pid,$beforeEntry,pick_project_settings($cur),[],[]); /* settingsSaveChangeTraceLog */
        audit('movie_edit','project='.$pid.' cuts='.count($cur['movie_edit']['cuts']));
        json_out(['ok'=>true,'movie_edit'=>$cur['movie_edit'],'movie_duration_sec'=>$cur['movie_duration_sec'],'project_id'=>$pid]);
      }
      $pid=isset($_GET['pid'])?valid_project_id($_GET['pid']):(current_project_id()??0);
      if($pid===null) json_out(['error'=>'ムービー編集取得のプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      require_project_access($pid);
      $st=chat_settings($pid);
      json_out(['ok'=>true,'movie_edit'=>$st['movie_edit'],'movie_duration_sec'=>$st['movie_duration_sec'],'movie_subtitles'=>$st['movie_subtitles'],'movie_subtitle_font'=>$st['movie_subtitle_font'],'project_id'=>$pid]);
    }
    if($api==='movie_render' || $api==='movie_ai_render'){
      if($_SERVER['REQUEST_METHOD']!=='POST') json_out(['error'=>'動画の書き出しはPOSTでのみ実行できます','error_code'=>'method_not_allowed'],405) /* phpMethodCode */;
      $b=body();
      $pid=array_key_exists('project_id',$b)?valid_project_id($b['project_id']):(current_project_id()??0);
      if($pid===null) json_out(['error'=>'動画書き出しのプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      // AI render saves movie_edit back into the (possibly shared) entry.
      if($api==='movie_ai_render' && shared_settings_forbidden($pid))
        json_out(['error'=>'一時チャットのAI自動編集設定は運用者のみ変更できます','error_code'=>'operator_only'],403) /* phpOperatorCode */;
      require_project_access($pid);
      $st=chat_settings($pid);
      $instruction=mb_substr(trim(sstr($b['instruction']??'')),0,2000);
      if($api==='movie_ai_render'){
        if($instruction==='') json_out(['error'=>'AI自動編集の指示を入力してください','error_code'=>'validation'],400) /* phpValidationCode */;
        if(rate_blocked()) json_out(['error'=>'安全停止中のためAI自動編集を開始できません（クレジット残高不足または残量状態不明）','error_code'=>'safe_stop'],409) /* phpSafeStopCode */; } /* rateSafeStopStrict */
      // Recent-job limit per user: renders are CPU/disk heavy and were
      // unbounded (voice generation already has a rate limit).
      if(!data_subdir_ok($MOVIE_RENDER_DIR)) json_out(['error'=>'書き出し保存先を作成できませんでした','error_code'=>'render_dir'],500); /* phpSaveStageCode */ /* dataSubdirSafe */
      $renderLock=lock_open($MOVIE_RENDER_DIR.'/movie_render.lock'); /* lockFileLinkSafe */
      // movieRenderLockRequired: without the lock the per-user limits race
      if(!$renderLock||!flock($renderLock,LOCK_EX)) json_out(['error'=>'書き出しロックを取得できませんでした','error_code'=>'render_lock'],500); /* phpSaveStageCode */
      $recentJobs=0; $totalJobs=0; $cutoff=time()-60;
      $dh=@opendir($MOVIE_RENDER_DIR);
      while($dh!==false&&($en=readdir($dh))!==false){ // movieScanStream
        if($en==='.'||$en==='..') continue;
        $jobDirScan=$MOVIE_RENDER_DIR.'/'.$en;
        if(is_link($jobDirScan)||!is_dir($jobDirScan)) continue; // movieMetaRegularCount
        $mf=regular_file_inside($jobDirScan,'meta.json');
        if($mf===null) continue;
        $mm=json_bounded_file($mf,65536); // movieScanMetaReadCap movieJsonOverflow
        if(is_array($mm)&&sstr($mm['username']??'')===session_user()){
          $totalJobs++; $mfMt=@filemtime($mf); if($mfMt!==false&&$mfMt>=$cutoff&&$mfMt<=time()+86400) $recentJobs++; /* wikiMtimeSafe: future-dated meta must not count as recent forever */
          if($recentJobs>=5&&$totalJobs>=200) break; } }
      if($dh!==false) closedir($dh);
      if($recentJobs>=5) json_out(['error'=>'書き出しが多すぎます。少し待ってください','error_code'=>'render_rate_limit'],429) /* phpRateCode */;
      if($totalJobs>=200){ error_log('magi movie render cap reached user='.session_user().' total='.$totalJobs); /* movieRenderCapTraceLog: this cap has no in-product recovery route, so a stuck user must be visible server-side */ json_out(['error'=>'書き出し保存上限（200件）です','error_code'=>'cap_reached'],409) /* phpCapCode */; }
      $jobId=date('YmdHis').'-'.bin2hex(random_bytes(6));
      $jobDir=$MOVIE_RENDER_DIR.'/'.$jobId;
      if(is_link($MOVIE_RENDER_DIR)) json_out(['error'=>'書き出し保存先が不正です','error_code'=>'render_dir_link'],500); /* phpSaveStageCode */ /* movieJobDirLinkSafe: recursive mkdir must not create the job through a planted render-dir symlink */
      if(!@mkdir($jobDir,0770,true)||is_link($jobDir)) json_out(['error'=>'書き出しジョブを作成できませんでした','error_code'=>'job_mkdir'],500); /* phpSaveStageCode */
      $meta=['username'=>session_user(),'project_id'=>$pid,'kind'=>$api==='movie_ai_render'?'ai':'render','created_at'=>date('c')];
      $metaJson=json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE); // indexMetaEncodeSafe
      // movieMetaWriteVerify: partial meta must not create a ghost job
      foreach(['meta.json','ai.json','ai.log','render.log'] as $jf){ if(is_link($jobDir.'/'.$jf)) @unlink($jobDir.'/'.$jf); } /*movieJobLinkSafe: never write/append through a planted symlink in the job dir*/
      if($metaJson===false||@file_put_contents($jobDir.'/meta.json',$metaJson)!==strlen($metaJson)){
        @unlink($jobDir.'/meta.json'); @rmdir($jobDir); json_out(['error'=>'書き出しジョブ情報を保存できませんでした','error_code'=>'job_meta'],500) /* phpJobVoiceCode */; }
      flock($renderLock,LOCK_UN); fclose($renderLock);
      try{
        if($api==='movie_ai_render'){
          // AI-automated editing: AI decides cuts/durations/wipes/dialogue,
          // saves movie_edit, then Remotion renders the final movie.
          $assets=[]; $maSt=wdb()->prepare("SELECT substr(hash,1,64) AS hash,substr(name,1,200) AS name,substr(prompt,1,200) AS prompt FROM assets ORDER BY created_at DESC LIMIT 60" /* movieAiAssetsBounded */); $maSt->execute(); $maRows=$maSt->fetchAll(PDO::FETCH_ASSOC); $maSt->closeCursor(); /* movieAiAssetsCursorFix: the AI render asset read must release its cursor explicitly before the ai.json write and job launch that follow */
          foreach($maRows as $ar){ $ah=sstr($ar['hash']); if(!preg_match('/^[a-f0-9]{64}$/',$ah)) continue; $assets[]=['hash'=>$ah,'name'=>mb_substr(sstr($ar['name']),0,200),'prompt'=>sstr($ar['prompt'])]; } /* movieAiAssetsStrict: tampered hash/name must not reach ai.json raw */
          $meForAi=is_array($b['movie_edit']??null)?movie_edit_sanitize($b['movie_edit']):$st['movie_edit']; /* bgmAudioAsset: request movie_edit wins, else the stored project value */
          $ai=['instruction'=>$instruction,'project_id'=>$pid,'username'=>session_user(),
            'bgm'=>sstr($meForAi['bgm']??''),'bgm_volume'=>(is_numeric($meForAi['bgm_volume']??null)&&is_finite((float)$meForAi['bgm_volume']))?(float)$meForAi['bgm_volume']:0.4,
            'aspect'=>(function($a){ return in_array($a,['16:9','9:16','1:1','4:3','3:4','21:9'],true)?$a:'16:9'; })(
              is_array($b['movie_edit']??null)?sstr($b['movie_edit']['aspect']??'16:9'):'16:9'),
            'duration_sec'=>$st['movie_duration_sec'],'subtitles'=>$st['movie_subtitles'],'subtitle_font'=>$st['movie_subtitle_font'],'assets'=>$assets];
          $aiJson=json_encode($ai,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE); // indexMetaEncodeSafe
          // movieAiWriteVerify: partial ai.json would strand the job
          if($aiJson===false||@file_put_contents($jobDir.'/ai.json',$aiJson)!==strlen($aiJson))
            throw new RuntimeException('ai.json write failed');
          movie_status_write($jobDir,['state'=>'ai-planning','progress'=>0,'error'=>'']);
          $cmd='HOME='.escapeshellarg($jobDir).' nohup /usr/bin/php '. MAGI_PHP_DIR . '/magi-movie-ai.php '
            .escapeshellarg($jobDir).' >> '.escapeshellarg($jobDir.'/ai.log').' 2>&1 &';
          exec($cmd,$execOut,$execCode); if($execCode!==0) error_log('magi movie ai exec error stage=launch job='.$jobId); /* movieExecResultLog: a failed launcher start leaves the job in 'ai-planning' forever; the exec result must be checked */
          audit('movie_ai_render','project='.$pid.' job='.$jobId);
        }else{
          $me=is_array($b['movie_edit']??null)?movie_edit_sanitize($b['movie_edit']):$st['movie_edit'];
          movie_status_write($jobDir,['state'=>'bundling','progress'=>0,'error'=>'','cuts'=>count($me['cuts'])]);
          movie_render_prepare($jobDir,$me,boolval_strict($st['movie_subtitles']??true,true),MAGI_ASSETS_DIR,$st['movie_subtitle_font']); /* indexMovieSubtitleBoolStrict */
          $cmd='HOME='.escapeshellarg($jobDir).' nohup /usr/bin/node '. MAGI_REMOTION_DIR . '/render.mjs '
            .escapeshellarg($jobDir).' >> '.escapeshellarg($jobDir.'/render.log').' 2>&1 &';
          exec($cmd,$execOut,$execCode); if($execCode!==0) error_log('magi movie render exec error stage=launch job='.$jobId); /* movieExecResultLog: a failed launcher start leaves the job in 'bundling' forever; the exec result must be checked */
          audit('movie_render','project='.$pid.' job='.$jobId.' cuts='.count($me['cuts']));
        }
      }catch(Throwable $e){
        movie_status_write($jobDir,['state'=>'error','error'=>'動画の書き出し開始に失敗しました','error_code'=>'render_failed','error_class'=>get_class($e)]); /* phpMovieErrorCode phpErrorClassReason: class only, no path/message leak */
        json_out(['error'=>'動画の書き出し開始に失敗しました','error_code'=>'render_failed','error_class'=>get_class($e),'job_id'=>$jobId],400);
      }
      json_out(['ok'=>true,'job_id'=>$jobId,'project_id'=>$pid]);
    }
    if($api==='movie_render_status' || $api==='movie_download'){
      $jobId=sstr($_GET['id']??'');
      if(!preg_match('/^[0-9]{14}-[a-f0-9]{12}$/',$jobId)) json_out(['error'=>'書き出しジョブIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $jobDir=$MOVIE_RENDER_DIR.'/'.$jobId;
      if(is_link($MOVIE_RENDER_DIR)||is_link($jobDir)) json_out(['error'=>'状態確認・ダウンロード対象の書き出しジョブが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; /* regularFileDirLinkSafe */
      $metaPath=regular_file_inside($jobDir,'meta.json');
      // movieMetaStatusCap: same 64KB bound as gen_history
      $meta=$metaPath===null?null:json_bounded_file($metaPath,65536); // movieJsonOverflow
      if(!is_array($meta)) json_out(['error'=>'状態確認・ダウンロード対象の書き出しジョブが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      // Access control: only the job owner (or a member of its project).
      $pid=max(0,inum($meta['project_id']??0)); /* metaPidStrict: 1.9/array meta pid must not round into another project */
      if(sstr($meta['username']??'')!==session_user()
        && !($pid>0 && project_kind(wdb(),$pid)!=='translate' && project_can_use(wdb(),$pid)))
        json_out(['error'=>'この書き出しジョブの所有者または参加メンバーのみ利用できます','error_code'=>'not_owner_or_member'],403) /* phpMovieAccessReason */;
      $statusPath=regular_file_inside($jobDir,'status.json');
      $status=$statusPath===null?null:json_bounded_file($statusPath,65536); // movieJsonOverflow
      if(!is_array($status)) $status=['state'=>'unknown','progress'=>0];
      if($api==='movie_render_status'){
        // movieStatusErrorGeneric: stored error text may carry paths
        $out=['ok'=>true,'job_id'=>$jobId,'state'=>sstr($status['state']??'unknown'),
          'progress'=>max(0,min(100,inum($status['progress']??0))),
          'error'=>sstr($status['state']??'')==='error'?'動画の書き出しに失敗しました':'',
          'error_code'=>sstr($status['state']??'')==='error'?'render_failed':'', /* phpMovieErrorCode: stored error text stays generic, code/class are safe */
          'error_class'=>preg_match('/^[A-Za-z_\\\\][A-Za-z0-9_\\\\]*$/',sstr($status['error_class']??''))?sstr($status['error_class']):''];
        if(($status['state']??'')==='done'){
          $mePath=regular_file_inside($jobDir,'movie_edit.json');
          $me=$mePath===null?null:json_bounded_file($mePath,1048576); // movieStatusEditReadCap movieJsonOverflow
          // movieStatusEditSanitize: never echo the raw file back
          if(is_array($me)) $out['movie_edit']=movie_edit_sanitize($me);
          $out['size']=max(0,inum($status['size']??0)); /* sizeNonNegative */
        }
        json_out($out);
      }
      $outputPath=regular_file_inside($jobDir,'output.mp4');
      if(($status['state']??'')!=='done' || $outputPath===null) json_out(['error'=>'ダウンロード対象の動画はまだ書き出されていません','error_code'=>'not_rendered_yet'],409) /* phpNotRenderedCode */;
      $name='magi-movie-'.$jobId.'.mp4';
      $fsz=@filesize($outputPath); if($fsz===false) json_out(['error'=>'ダウンロード対象の動画はまだ書き出されていません','error_code'=>'not_rendered_yet'],409) /* phpNotRenderedCode */; // fileSendSizeCheck
      header('Content-Type: video/mp4');
      header('Content-Disposition: '.(sstr($_GET['dl']??'')==='1'?'attachment':'inline') /* dlStrictAll: dl=false/array must not force download */.'; filename="'.$name.'"');
      send_file_exact($outputPath); /* fileSendExact */
    }
    if($api==='voicevox_speakers'){
      $sp=voicevox_fetch_speakers();
      if($sp===null) json_out(['error'=>'VOICEVOXエンジンに接続できません','error_code'=>'voicevox_unreachable'],502) /* voicevoxReason: engine failure must be visible, never silent */;
      json_out(['ok'=>true,'speakers'=>$sp]);
    }
    if($api==='voice_generate' && $_SERVER['REQUEST_METHOD']==='POST'){
      global $VOICE_DIR,$TTS_LIB;
      $b=body(); $text=trim(sstr($b['text']??''));
      if($text===''||mb_strlen($text)>1000) json_out(['error'=>'生成テキストは1〜1000字で入力してください','error_code'=>'validation'],400) /* phpValidationCode */;
      $v=voice_sanitize(['preset'=>$b['preset']??'未指定','custom'=>$b['custom']??'','speed'=>$b['speed']??1]);
      /* voicevoxProvider: a character's saved voice selection wins when
         character_id is given; an explicit provider/style_id (character
         form preview) is the fallback. edge-tts stays the default. */
      $vv=null;
      $charId=preg_replace('/[^A-Za-z0-9_-]/','',sstr($b['character_id']??''));
      if($charId!==''){
        $cstore=chat_settings(-1); $chars=is_array($cstore['characters']??null)?$cstore['characters']:[];
        foreach($chars as $ch){ if(is_array($ch)&&($ch['id']??'')===$charId){
          if(($ch['voice_provider']??'edge')==='voicevox'){ $vv=['style_id'=>max(0,inum($ch['voicevox_style_id']??null,0)),'label'=>mb_substr(sstr($ch['voicevox_label']??''),0,80)]; }
          else { $v=voice_sanitize(['preset'=>$ch['voice_preset']??'未指定','custom'=>$ch['voice_custom']??'','speed'=>$v['speed']]); }
          break; } }
      }
      if($vv===null && ($b['provider']??'')==='voicevox'){
        $vv=['style_id'=>max(0,inum($b['style_id']??null,0)),'label'=>mb_substr(trim(sstr($b['label']??'')),0,80)];
      }
      if($vv!==null && $vv['style_id']<=0) json_out(['error'=>'VOICEVOXの音声が選択されていません','error_code'=>'voicevox_no_style'],400) /* voicevoxReason */;
      $params=$vv!==null?null:voice_tts_params($v['preset'],$v['custom']);
      if($vv===null && $params===null) json_out(['error'=>'発話なしでは生成できません','error_code'=>'voice_no_speech'],400); /* phpVoiceNoSpeechCode */
      $presetLabel=$vv!==null?mb_substr('VOICEVOX '.($vv['label']!==''?$vv['label']:('style '.$vv['style_id'])),0,40):$v['preset'];
      $user=session_user(); if($user==='') json_out(['error'=>'音声生成にはログインが必要です','error_code'=>'unauthorized'],401) /* phpAuthCode */;
      if(!data_subdir_ok($VOICE_DIR)||!is_writable($VOICE_DIR)) json_out(['error'=>'保存先に書き込めません','error_code'=>'voice_dir'],500) /* phpJobVoiceCode */; /* dataSubdirSafe */
      $db=wdb();
      // Reserve a row before generating: counting only finished rows let
      // parallel requests all pass the 10/min limit while TTS ran.
      // file='' marks a reservation; stale ones (crashed requests) are
      // pruned, and a per-user total cap bounds disk use.
      $db->exec('BEGIN IMMEDIATE');
      try{
        $db->prepare("DELETE FROM voice_generations WHERE file='' AND created_at<datetime('now','+9 hours','-2 minutes')")->execute();
        $st=$db->prepare("SELECT COUNT(*) FROM voice_generations WHERE username=? AND created_at>=datetime('now','+9 hours','-1 minute')");
        $st->execute([$user]); $recent=inum($st->fetchColumn()) /* countFetchStrict */; $st->closeCursor();
        $st=$db->prepare("SELECT COUNT(*) FROM voice_generations WHERE username=?");
        $st->execute([$user]); $total=inum($st->fetchColumn()) /* countFetchStrict */; $st->closeCursor();
        if($recent>=10){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi voice rollback error stage=voice_rate_limit class='.get_class($rbE)); throw $rbE; } /* voiceRollbackStageLog */ json_out(['error'=>'生成が多すぎます。少し待ってください','error_code'=>'voice_rate_limit'],429) /* phpRateCode */; }
        if($total>=500){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi voice rollback error stage=cap_reached class='.get_class($rbE)); throw $rbE; } /* voiceRollbackStageLog */ json_out(['error'=>'保存上限（500件）です。古い音声を削除してください','error_code'=>'cap_reached'],409) /* phpCapCode */; }
        $db->prepare("INSERT INTO voice_generations(username,preset,custom,speed,text,file,size,created_at) VALUES(?,?,?,?,?,'',0,datetime('now','+9 hours'))")
          ->execute([$user,$presetLabel,$v['custom'],$v['speed'],$text]);
        $id=inum($db->lastInsertId()) /* lastInsertStrict */;
        $db->exec('COMMIT');
      }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */
        json_out(['error'=>'音声生成の予約に失敗しました','error_code'=>'voice_start'],500) /* phpJobVoiceCode */; }
      if($vv!==null){
        /* voicevoxProvider: synthesize through the local VOICEVOX engine
           and store WAV; the response shape matches the edge-tts flow. */
        $name=bin2hex(random_bytes(16)).'.wav'; $dst=$VOICE_DIR.'/'.$name; $tmp=$dst.'.tmp'; if(is_link($tmp)) @unlink($tmp); if(is_link($dst)) @unlink($dst); /*voiceTmpLinkSafe*/
        $q=voicevox_audio_query($text,$vv['style_id'],$v['speed']);
        if($q===null){ $db->prepare("DELETE FROM voice_generations WHERE id=?")->execute([$id]);
          json_out(['error'=>'VOICEVOXエンジンに接続できません（audio_query）','error_code'=>'voicevox_unreachable','stage'=>'audio_query'],502) /* voicevoxReason phpVoicevoxStageField: the VOICEVOX failure response must name its stage, pairing the edge-tts detail field */; }
        $wav=voicevox_synthesis($q,$vv['style_id']);
        if($wav===null){ $db->prepare("DELETE FROM voice_generations WHERE id=?")->execute([$id]);
          json_out(['error'=>'VOICEVOXエンジンに接続できません（synthesis）','error_code'=>'voicevox_unreachable','stage'=>'synthesis'],502) /* voicevoxReason phpVoicevoxStageField */; }
        $size=strlen($wav);
        $vvfail=$size<=44?'too_small':($size>20*1024*1024?'oversize':(substr($wav,0,4)!=='RIFF'?'not_riff':(@file_put_contents($tmp,$wav)!==$size?'write_failed':''))); /* phpVoicevoxFailDetail: the bare voicevox_failed response must say which check failed, pairing the edge-tts detail; the write is still attempted only after the size/RIFF checks pass */
        if($vvfail!==''){ @unlink($tmp);
          $db->prepare("DELETE FROM voice_generations WHERE id=?")->execute([$id]);
          json_out(['error'=>'VOICEVOXの音声合成に失敗しました','error_code'=>'voicevox_failed','stage'=>'validation','detail'=>$vvfail],502) /* voicevoxReason phpVoicevoxStageField */; }
        if(!@rename($tmp,$dst)){ @unlink($tmp); $db->prepare("DELETE FROM voice_generations WHERE id=?")->execute([$id]);
          json_out(['error'=>'生成音声の保存に失敗しました','error_code'=>'voice_failed','stage'=>'save'],502) /* phpJobVoiceCode phpVoicevoxSaveStage: the VOICEVOX save failure must name its stage, completing the stage fields */; }
        @chmod($dst,0640);
        try{ $upd=$db->prepare("UPDATE voice_generations SET file=?,size=? WHERE id=? AND username=?");
          $upd->execute([$name,$size,$id,$user]);
          if($upd->rowCount()!==1) throw new RuntimeException('voice row gone'); // voiceUpdateRowCount
        }
        catch(Throwable $e){ @unlink($dst);
          try{ $db->prepare("DELETE FROM voice_generations WHERE id=?")->execute([$id]); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */
          json_out(['error'=>'生成音声の記録保存に失敗しました','error_code'=>'voice_failed','error_class'=>get_class($e),'stage'=>'record'],502); } /* phpVoiceErrorCode phpVoiceRecordStage: the record-save failure must name its stage, as the save failure already does */
        audit('voice_generate','voicevox style='.$vv['style_id'].' chars='.mb_strlen($text));
        json_out(['ok'=>true,'id'=>$id,'size'=>$size]);
      }
      $name=bin2hex(random_bytes(16)).'.mp3'; $dst=$VOICE_DIR.'/'.$name; $tmp=$dst.'.tmp'; if(is_link($tmp)) @unlink($tmp); if(is_link($dst)) @unlink($dst); /*voiceTmpLinkSafe: TTS output must not follow a planted symlink*/
      $rate=max(-50,min(100,inum(round(($v['speed']-1)*100)))); /* roundCastStrict */
      // voiceTextCleanup: text via 0600 file, never argv
      $textFile=$VOICE_DIR.'/.voice-text-'.bin2hex(random_bytes(8)).'.txt';
      // voiceText0600: permissions first, content second
      $tf=@fopen($textFile,'x');
      if($tf===false || !@chmod($textFile,0600) || @fwrite($tf,$text)!==strlen($text)){
        if(is_resource($tf)) fclose($tf); @unlink($textFile);
        $db->prepare("DELETE FROM voice_generations WHERE id=?")->execute([$id]);
        json_out(['error'=>'音声生成用テキストの準備に失敗しました','error_code'=>'voice_start'],500) /* phpJobVoiceCode */; }
      fclose($tf);
      $cmd=['timeout','60','python3','-m','edge_tts','--voice='.$params[0],
        '--pitch='.sprintf('%+dHz',$params[1]),'--rate='.sprintf('%+d%%',$rate),
        '--file='.$textFile,'--write-media='.$tmp];
      $env=getenv(); if(!is_array($env)) $env=[]; $env['PYTHONPATH']=$TTS_LIB; $env['HOME']='/tmp';
      // stdout/stderr go to /dev/null: draining one pipe fully before
      // the other deadlocks when the child fills the second pipe.
      $proc=@proc_open($cmd,[0=>['pipe','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,null,$env);
      if(!is_resource($proc)){ @unlink($textFile);
        $db->prepare("DELETE FROM voice_generations WHERE id=?")->execute([$id]);
        json_out(['error'=>'音声生成プロセスを開始できませんでした','error_code'=>'voice_start'],500) /* phpJobVoiceCode */; }
      fclose($pipes[0]);
      $code=proc_close($proc); @unlink($textFile);
      $size=is_file($tmp)?inum(filesize($tmp)) /* filesizeStrict */:0;
      $head=$size>0?sstr(@file_get_contents($tmp,false,null,0,3)):''; /* voiceHeadCastSafe */
      $isMp3=str_starts_with($head,'ID3')||(strlen($head)>=2&&ord($head[0])===0xFF&&(ord($head[1])&0xE0)===0xE0);
      // voiceSizeCap: a runaway TTS response must not fill the disk
      $vfail=$code!==0?'exit_nonzero':($size<=0?'empty_output':($size>20*1024*1024?'oversize':(!$isMp3?'not_mp3':'rename_failed'))); /* phpVoiceFailDetail: the bare voice_failed response must say which check failed */
      if($code!==0||$size<=0||$size>20*1024*1024||!$isMp3||!@rename($tmp,$dst)){ @unlink($tmp);
        $db->prepare("DELETE FROM voice_generations WHERE id=?")->execute([$id]);
        json_out(['error'=>'音声合成に失敗しました','error_code'=>'voice_failed','detail'=>$vfail,'exit_code'=>$code],502) /* phpJobVoiceCode phpVoiceFailDetail */; }
      @chmod($dst,0640);
      try{ $upd=$db->prepare("UPDATE voice_generations SET file=?,size=? WHERE id=? AND username=?");
        $upd->execute([$name,$size,$id,$user]);
        if($upd->rowCount()!==1) throw new RuntimeException('voice row gone'); // voiceUpdateRowCount
      }
      catch(Throwable $e){ @unlink($dst);
        try{ $db->prepare("DELETE FROM voice_generations WHERE id=?")->execute([$id]); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */
        json_out(['error'=>'生成音声の記録保存に失敗しました','error_code'=>'voice_failed','error_class'=>get_class($e),'stage'=>'record'],502); } /* phpVoiceErrorCode phpErrorClassReason phpVoiceRecordStage */ audit('voice_generate','preset='.$v['preset'].' chars='.mb_strlen($text));
      json_out(['ok'=>true,'id'=>$id,'size'=>$size]);
    }
    if($api==='voice_list'){
      $st=wdb()->prepare("SELECT id,substr(preset,1,60) AS preset,speed,substr(text,1,200) AS text,size,substr(created_at,1,32) AS created_at FROM voice_generations WHERE username=? AND file<>'' ORDER BY id DESC LIMIT 50"); /* voiceListCreatedCap */
      $st->execute([session_user()]); $voiceRows=$st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); /* voiceListCursorFix: the voice list read must release its cursor explicitly before the response assembly that follows */ $items=[]; foreach($voiceRows as $r){ $vid=inum($r['id'],-1); if($vid<=0) continue; $items[]=['id'=>$vid,'preset'=>mb_substr(sstr($r['preset']),0,40),'speed'=>max(0.5,min(2.0,finite_float($r['speed'],1.0)?:1.0)),'text'=>sstr($r['text']),'size'=>max(0,inum($r['size'],0)),'created_at'=>mb_substr(sstr($r['created_at']),0,32)]; } /* voiceListStrict voiceListCreatedCap */ json_out(['items'=>$items]);
    }
    if($api==='voice_audio'){
      global $VOICE_DIR;
      $id=inum($_GET['id']??0); if($id<=0) json_out(['error'=>'取得する音声IDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $st=wdb()->prepare("SELECT substr(file,1,64) FROM voice_generations WHERE id=? AND username=?"); /* voiceFileBounded */
      $st->execute([$id,session_user()]); $file=$st->fetchColumn(); $st->closeCursor();
      if($file===false) json_out(['error'=>'取得する音声が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      if(!preg_match('/^[a-f0-9]{32}\.(?:mp3|wav)$/',sstr($file)) /* voiceFileBounded voicevoxWav */) json_out(['error'=>'取得する音声ファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $path=regular_file_inside($VOICE_DIR,sstr($file)) /* voiceFileBounded */; if($path===null) json_out(['error'=>'取得する音声ファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $fsz=@filesize($path); if($fsz===false) json_out(['error'=>'取得する音声ファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; // fileSendSizeCheck
      header('Content-Type: '.(str_ends_with(sstr($file),'.wav')?'audio/wav':'audio/mpeg')); /* voicevoxWav */
      header('Content-Disposition: '.(sstr($_GET['dl']??'')==='1'?'attachment':'inline') /* dlStrictAll: dl=false/array must not force download */.'; filename="magi-voice-'.$id.'.mp3"');
      send_file_exact($path); /* fileSendExact */
    }
    if($api==='voice_delete' && $_SERVER['REQUEST_METHOD']==='POST'){
      global $VOICE_DIR;
      $b=body(); $id=inum($b['id']??0); if($id<=0) json_out(['error'=>'削除する音声IDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $db=wdb();
      $st=$db->prepare("SELECT substr(file,1,64) FROM voice_generations WHERE id=? AND username=?"); /* voiceFileBounded */
      $st->execute([$id,session_user()]); $file=$st->fetchColumn(); $st->closeCursor();
      if($file===false) json_out(['error'=>'削除する音声が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      // voiceDeleteRowCount: only the request that removed the row unlinks/audits
      $del=$db->prepare("DELETE FROM voice_generations WHERE id=? AND username=?"); $del->execute([$id,session_user()]);
      if($del->rowCount()===0) json_out(['error'=>'削除する音声ファイルが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      if(preg_match('/^[a-f0-9]{32}\.(?:mp3|wav)$/',sstr($file)) /* voiceFileBounded voicevoxWav */){
        $path=regular_file_inside($VOICE_DIR,sstr($file)) /* voiceFileBounded */; if($path!==null) @unlink($path); }
      audit('voice_delete','id='.$id); json_out(['ok'=>true]);
    }
    if($api==='projects'){ json_out(projects_state()); }
    if($api==='project_add' && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $name=mb_substr(trim(sstr($b['name']??'')),0,80);
      if($name==='') json_out(['error'=>'プロジェクト名が不正です','error_code'=>'validation'],400) /* phpValidationCode */;
      // Refuse before creating anything if the settings seed cannot be
      // written (corrupt settings.json is preserved, never overwritten).
      $settingsLock=settings_lock();
      if(json_file_corrupt($WEBUI_DATA.'/settings.json')) json_out(['error'=>'プロジェクトを追加できません。設定ファイル（settings.json）が破損しています。修復が必要です','error_code'=>'settings_corrupt'],500) /* phpSettingsCode */;
      $db=wdb();
      $cntSt=$db->prepare("SELECT COUNT(*) FROM projects"); $cntSt->execute(); $totalCount=inum($cntSt->fetchColumn()) /* countFetchStrict */; $cntSt->closeCursor(); /* addCountCursorFix: same explicit cursor release as project_copy */
      if($totalCount>=200) json_out(['error'=>'プロジェクトを追加できません。プロジェクト上限（200件）です','error_code'=>'cap_reached'],409) /* phpCapCode */;
      $ownSt=$db->prepare("SELECT COUNT(*) FROM project_members WHERE username=? AND role='owner' AND status='member'");
      $ownSt->execute([session_user()]); $ownedCount=inum($ownSt->fetchColumn()) /* countFetchStrict */; $ownSt->closeCursor();
      if($ownedCount>=50) json_out(['error'=>'プロジェクトを追加できません。所有プロジェクト上限（50件）です','error_code'=>'cap_reached'],409) /* phpCapCode */;
      $prevCur=get_current_project_raw($db);
      // projectCreateAtomic
      $db->exec('BEGIN IMMEDIATE');
      try{
      $db->prepare("INSERT INTO projects(name,created_at) VALUES(?,datetime('now','+9 hours'))")->execute([$name]);
      $id=inum($db->lastInsertId()) /* lastInsertStrict */;
      $db->prepare("INSERT INTO project_members(project_id,username,role,status,invited_by,created_at,updated_at) VALUES(?,?,'owner','member',?,datetime('now','+9 hours'),datetime('now','+9 hours'))")->execute([$id,session_user(),session_user()]);
      $db->exec('COMMIT');
      }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
      set_current_project($db,$id);
      // Seed project-following settings from common defaults; clear
      // work-specific story direction/cast so nothing leaks in.
      $eff=chat_settings(-1); $seed=pick_project_settings($eff);
      if(is_array($seed['story']??null)){ $seed['story']['direction']=''; $seed['story']['character_ids']=[]; }
      $store=$eff; $ps=is_array($eff['project_settings']??null)?$eff['project_settings']:[];
      $ps[sstr($id) /* stringIdStrict */]=$seed; $store['project_settings']=$ps; unset($store['settings_project_id']);
      if(!settings_store_write($store)){
        // Roll back so a project never starts by inheriting legacy story
        // direction/cast through a missing seed entry.
        $db->prepare("DELETE FROM project_members WHERE project_id=?")->execute([$id]);
        $db->prepare("DELETE FROM projects WHERE id=?")->execute([$id]);
        set_current_project($db,($pv=inum($prevCur,-1))>0?$pv:null); /* prevCurrentRestoreStrict */
        json_out(['error'=>'新規プロジェクト設定の保存に失敗しました','error_code'=>'settings_save'],500) /* phpSettingsCode */; }
      audit('project_add',$id.' '.$name);
      json_out(['ok'=>true,'id'=>$id]+projects_state());
    }
    if($api==='project_select' && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $id=inum($b['id']??null,-1); $db=wdb();
      if($id<0) json_out(['error'=>'プロジェクト選択のプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      if($id===0){ set_current_project($db,null);
        audit('project_select','0 一時チャット'); json_out(['ok'=>true]+projects_state()); }
      $st=$db->prepare("SELECT substr(name,1,200) FROM projects WHERE id=?"); /* projectNameKindBounded */ $st->execute([$id]);
      $name=$st->fetchColumn(); $st->closeCursor(); /* projectSelectCursorFix: the project-name read must release its cursor explicitly before the access check and current-project write that follow */ if($name===false) json_out(['error'=>'選択するプロジェクトが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      if(!project_can_use($db,$id)) json_out(['error'=>'参加していないプロジェクトです（招待の承認が必要です）','error_code'=>'not_member'],403) /* phpNotMemberCode */;
      set_current_project($db,$id);
      audit('project_select',$id.' '.$name);
      json_out(['ok'=>true]+projects_state());
    }
    if($api==='project_pin' && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $id=inum($b['id']??0); $db=wdb();
      if($id<=0) json_out(['error'=>'ピン留めのプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $st=$db->prepare("SELECT substr(name,1,200) AS name,substr(kind,1,32) AS kind FROM projects WHERE id=?"); /* projectNameKindBounded */ $st->execute([$id]);
      $row=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* pinLockFix: same unfinished-SELECT lock hazard as project_copy */
      if(!$row) json_out(['error'=>'ピン留めするプロジェクトが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $name=sstr($row['name']??''); if(project_is_preset_kind(sstr($row['kind']??''))) /* projectNameKindBounded */ json_out(['error'=>'プリセットは変更できません','error_code'=>'preset_protected'],400) /* phpPresetCode */;
      if(!is_operator()) json_out(['error'=>'プロジェクトのピン留めは運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */;
      if(!project_can_use($db,$id)) json_out(['error'=>'ピン留め対象プロジェクトに参加していません','error_code'=>'not_member'],403) /* phpNotMemberCode */;
      $pinned=boolval_strict($b['pinned']??false,false)?1:0;
      $db->prepare("UPDATE projects SET pinned=? WHERE id=?")->execute([$pinned,$id]);
      audit('project_pin',$id.' '.$name.' pinned='.$pinned);
      json_out(['ok'=>true]+projects_state());
    }
    if($api==='project_delete' && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $id=inum($b['id']??0); $db=wdb();
      if($id<=0) json_out(['error'=>'プロジェクト削除のプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $st=$db->prepare("SELECT substr(name,1,200) AS name,substr(kind,1,32) AS kind FROM projects WHERE id=?"); /* projectNameKindBounded */ $st->execute([$id]);
      $row=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* deleteLockFix: same unfinished-SELECT lock hazard as project_copy */
      if(!$row) json_out(['error'=>'削除するプロジェクトが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $name=sstr($row['name']??''); if(project_is_preset_kind(sstr($row['kind']??''))) /* projectNameKindBounded */ json_out(['error'=>'プリセットは削除できません','error_code'=>'preset_protected'],400) /* phpPresetCode */;
      $myMem=project_membership($db,$id); if(!$myMem||$myMem['status']!=='member'||$myMem['role']!=='owner') json_out(['error'=>'プロジェクトを削除できるのはオーナーのみです','error_code'=>'owner_only'],403) /* phpOwnerCode */;
      // Refuse before deleting if the settings entry cannot be cleaned up.
      $settingsLock=settings_lock();
      if(json_file_corrupt($WEBUI_DATA.'/settings.json')) json_out(['error'=>'プロジェクトを削除できません。設定ファイル（settings.json）が破損しています。修復が必要です','error_code'=>'settings_corrupt'],500) /* phpSettingsCode */;
      // projectDeleteAtomic + projectDeleteSettingsInTxn: hold the DB
      // write lock while rechecking ownership and removing the settings
      // entry, so a concurrent leave/remove cannot strand either side.
      $db->exec('BEGIN IMMEDIATE');
      try{
        $myNow=project_membership($db,$id);
        if(!$myNow||$myNow['status']!=='member'||$myNow['role']!=='owner'){
          try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi project delete rollback error stage=owner_only class='.get_class($rbE)); throw $rbE; } /* projectDeleteRollbackStageLog */ json_out(['error'=>'プロジェクトを削除できるのはオーナーのみです','error_code'=>'owner_only'],403) /* phpOwnerCode */; }
        $eff=chat_settings(-1); $store=$eff; $ps=is_array($eff['project_settings']??null)?$eff['project_settings']:[];
        unset($ps[sstr($id) /* stringIdStrict */]); $store['project_settings']=$ps; unset($store['settings_project_id']);
        if(!settings_store_write($store)){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi project delete rollback error stage=settings_save class='.get_class($rbE)); throw $rbE; } /* projectDeleteRollbackStageLog */ json_out(['error'=>'プロジェクト削除に伴う設定の保存に失敗しました','error_code'=>'settings_save'],500) /* phpSettingsCode */; }
        $db->prepare("UPDATE chat SET project_id=NULL WHERE project_id=?")->execute([$id]);
        $db->prepare("UPDATE vibe_sessions SET project_id=NULL WHERE project_id=?")->execute([$id]);
        $db->prepare("UPDATE schedules SET project_id=NULL WHERE project_id=?")->execute([$id]);
        $db->prepare("DELETE FROM project_members WHERE project_id=?")->execute([$id]);
        $db->prepare("DELETE FROM projects WHERE id=?")->execute([$id]);
        $db->prepare("DELETE FROM app_state WHERE (key='current_project_id' OR key LIKE 'current\\_project\\_id:%' ESCAPE '\\') AND value=?")->execute([sstr($id) /* stringIdStrict */]);
        $db->exec('COMMIT');
      }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
      audit('project_delete',$id.' '.$name);
      json_out(['ok'=>true]+projects_state());
    }

    if($api==='project_copy' && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $id=inum($b['id']??0); $db=wdb();
      if($id<=0) json_out(['error'=>'コピー元のプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $st=$db->prepare("SELECT substr(name,1,200) AS name,substr(kind,1,32) AS kind FROM projects WHERE id=?"); /* projectNameKindBounded */ $st->execute([$id]);
      $row=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* copyLockFix: an unfinished SELECT keeps a SHARED lock that blocks the post-commit audit/state writers (database is locked) */
      if(!$row) json_out(['error'=>'コピー元のプロジェクトが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $name=sstr($row['name']??''); if(project_is_preset_kind(sstr($row['kind']??''))) /* projectNameKindBounded */ json_out(['error'=>'プリセットはコピーできません','error_code'=>'preset_protected'],400) /* phpPresetCode */;
      if(!project_can_use($db,$id)) json_out(['error'=>'参加していないプロジェクトはコピーできません','error_code'=>'not_member'],403) /* phpNotMemberCode */;
      $cntSt=$db->prepare("SELECT COUNT(*) FROM projects"); $cntSt->execute(); $totalCount=inum($cntSt->fetchColumn()) /* countFetchStrict */; $cntSt->closeCursor(); /* copyCountCursorFix: the cap check must release its cursor explicitly, not rely on the anonymous query() statement being destroyed */
      if($totalCount>=200) json_out(['error'=>'プロジェクトをコピーできません。プロジェクト上限（200件）です','error_code'=>'cap_reached'],409) /* phpCapCode */;
      $ownSt=$db->prepare("SELECT COUNT(*) FROM project_members WHERE username=? AND role='owner' AND status='member'");
      $ownSt->execute([session_user()]); $ownedCount=inum($ownSt->fetchColumn()) /* countFetchStrict */; $ownSt->closeCursor();
      if($ownedCount>=50) json_out(['error'=>'プロジェクトをコピーできません。所有プロジェクト上限（50件）です','error_code'=>'cap_reached'],409) /* phpCapCode */;
      // Refuse before creating anything if the settings entry cannot be
      // copied (corrupt settings.json is preserved, never overwritten).
      $settingsLock=settings_lock();
      if(json_file_corrupt($WEBUI_DATA.'/settings.json')) json_out(['error'=>'プロジェクトをコピーできません。設定ファイル（settings.json）が破損しています。修復が必要です','error_code'=>'settings_corrupt'],500) /* phpSettingsCode */;
      $newName=mb_substr($name,0,75).'（コピー）';
      // projectCopyAtomic: project row, members, chats and the settings
      // entry are created together or not at all (same pattern as
      // project_delete). Chat images stay shared hash-named files; only
      // the rows (and their image references) are duplicated. The current
      // project selection is left untouched.
      $db->exec('BEGIN IMMEDIATE');
      try{
        $db->prepare("INSERT INTO projects(name,created_at) VALUES(?,datetime('now','+9 hours'))")->execute([$newName]);
        $newId=inum($db->lastInsertId()) /* lastInsertStrict */;
        if($newId<=0) throw new RuntimeException('project copy insert failed');
        $db->prepare("INSERT INTO project_members(project_id,username,role,status,invited_by,created_at,updated_at) SELECT ?,username,role,status,invited_by,created_at,updated_at FROM project_members WHERE project_id=?")->execute([$newId,$id]);
        $db->prepare("INSERT INTO chat(message,task_id,created_at,attachments,context,state,mode,viewpoints,rounds,task_ids,answer,error_text,images,project_id,username) SELECT message,task_id,created_at,attachments,context,state,mode,viewpoints,rounds,task_ids,answer,error_text,images,?,username FROM chat WHERE project_id=?")->execute([$newId,$id]);
        $eff=chat_settings(-1); $store=$eff; $ps=is_array($eff['project_settings']??null)?$eff['project_settings']:[];
        // Deep copy of the source entry; when the source has no stored
        // entry, seed from its effective project settings instead.
        $srcKey=sstr($id) /* stringIdStrict */;
        $seed=(isset($ps[$srcKey]) && is_array($ps[$srcKey])) ? $ps[$srcKey] : pick_project_settings(chat_settings($id));
        $ps[sstr($newId) /* stringIdStrict */]=$seed; $store['project_settings']=$ps; unset($store['settings_project_id']);
        if(!settings_store_write($store)){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi project copy rollback error stage=settings_save class='.get_class($rbE)); throw $rbE; } /* projectCopyRollbackStageLog */ json_out(['error'=>'コピーの設定の保存に失敗しました','error_code'=>'settings_save'],500) /* phpSettingsCode */; }
        $db->exec('COMMIT');
      }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
      audit('project_copy',$newId.' '.$newName.' from '.$id);
      json_out(['ok'=>true,'id'=>$newId]+projects_state());
    }
    if($api==='project_rename' && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $id=inum($b['id']??0); $db=wdb();
      if($id<=0) json_out(['error'=>'名前を変更するプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      // Name validation mirrors project_add (trim, non-empty, 80 chars).
      $name=mb_substr(trim(sstr($b['name']??'')),0,80);
      if($name==='') json_out(['error'=>'プロジェクト名が不正です','error_code'=>'validation'],400) /* phpValidationCode */;
      $st=$db->prepare("SELECT substr(name,1,200) AS name,substr(kind,1,32) AS kind FROM projects WHERE id=?"); /* projectNameKindBounded */ $st->execute([$id]);
      $row=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* renameLockFix: same unfinished-SELECT lock hazard as project_copy */
      if(!$row) json_out(['error'=>'名前を変更するプロジェクトが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $oldName=sstr($row['name']??''); if(project_is_preset_kind(sstr($row['kind']??''))) /* projectNameKindBounded */ json_out(['error'=>'プリセットは名前を変更できません','error_code'=>'preset_protected'],400) /* phpPresetCode */;
      // Access control mirrors project_delete: owner only.
      $myMem=project_membership($db,$id); if(!$myMem||$myMem['status']!=='member'||$myMem['role']!=='owner') json_out(['error'=>'プロジェクト名を変更できるのはオーナーのみです','error_code'=>'owner_only'],403) /* phpOwnerCode */;
      $db->prepare("UPDATE projects SET name=? WHERE id=?")->execute([$name,$id]);
      audit('project_rename',$id.' '.$oldName.' -> '.$name);
      json_out(['ok'=>true]+projects_state());
    }
    if(in_array($api,['project_invite','project_invite_accept','project_invite_decline','project_leave','project_member_remove'],true) && $_SERVER['REQUEST_METHOD']==='POST'){
      $b=body(); $id=inum($b['id']??0); $db=wdb(); $me=session_user();
      if($id<=0) json_out(['error'=>'メンバー操作のプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $st=$db->prepare("SELECT substr(name,1,200) AS name,substr(kind,1,32) AS kind FROM projects WHERE id=?"); /* projectNameKindBounded */ $st->execute([$id]);
      $row=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); if(!$row) json_out(['error'=>'メンバー操作のプロジェクトが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      if(project_is_preset_kind(sstr($row['kind']??''))) json_out(['error'=>'プリセットはメンバー管理できません','error_code'=>'preset_protected'],400) /* phpPresetCode */; /* projectNameKindBounded */
      $my=project_membership($db,$id);
      if($api==='project_invite'){
        if(!$my||$my['status']!=='member') json_out(['error'=>'参加メンバーのみ招待できます','error_code'=>'not_member'],403) /* phpNotMemberCode */;
        $target=trim(sstr($b['username']??''));
        if(!preg_match('/^[A-Za-z0-9_.\-@]{1,64}$/',$target)) json_out(['error'=>'アカウント名が不正です','error_code'=>'validation'],400) /* phpValidationCode */;
        if($target===$me) json_out(['error'=>'自分は招待できません','error_code'=>'self_invite'],400) /* phpInviteCode */;
        // Atomic cap check + insert: parallel invites must not exceed 100.
        $db->exec('BEGIN IMMEDIATE');
        try{
          $ex=project_membership($db,$id,$target);
          $inviteErr=null; $inviteCode=409;
          // inviteInviterRecheck: a just-removed member must not invite
          $myNow=project_membership($db,$id);
          if(!$myNow||$myNow['status']!=='member'){ $inviteErr='参加メンバーのみ招待できます'; $inviteCode=403; }
          elseif($ex&&$ex['status']==='member') $inviteErr='既に参加しています';
          elseif($ex&&$ex['status']==='invited') $inviteErr='招待済みです';
          else {
            $cnt=$db->prepare("SELECT COUNT(*) FROM project_members WHERE project_id=? AND status IN ('member','invited')"); $cnt->execute([$id]);
            $memberCount=inum($cnt->fetchColumn()) /* countFetchStrict */; $cnt->closeCursor();
            if($memberCount>=100) $inviteErr='メンバー上限（100人）です';
            else $db->prepare("INSERT INTO project_members(project_id,username,role,status,invited_by,created_at,updated_at) VALUES(?,?,'member','invited',?,datetime('now','+9 hours'),datetime('now','+9 hours')) ON CONFLICT(project_id,username) DO UPDATE SET role='member',status='invited',invited_by=excluded.invited_by,updated_at=datetime('now','+9 hours')")->execute([$id,$target,$me]);
          }
          $db->exec($inviteErr===null?'COMMIT':'ROLLBACK');
        }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
        if($inviteErr!==null) json_out(['error'=>$inviteErr,'error_code'=>($inviteCode===403?'not_member':'conflict')],$inviteCode) /* phpDynamicErrorCode */;
        audit('project_invite',$id.' '.$row['name'].' -> '.$target);
        json_out(['ok'=>true]+projects_state());
      }
      if($api==='project_invite_accept'||$api==='project_invite_decline'){
        if(!$my||$my['status']!=='invited') json_out(['error'=>'参加・辞退できる招待がありません','error_code'=>'invite_not_found'],403) /* phpInviteCode */;
        $newStatus=$api==='project_invite_accept'?'member':'left';
        $up=$db->prepare("UPDATE project_members SET status=?,updated_at=datetime('now','+9 hours') WHERE project_id=? AND username=? AND status='invited'"); $up->execute([$newStatus,$id,$me]);
        if($up->rowCount()===0) json_out(['error'=>'招待の状態が変わったため参加・辞退できません','error_code'=>'invite_not_found'],403) /* phpInviteCode */;
        audit($api,$id.' '.$row['name']);
        json_out(['ok'=>true]+projects_state());
      }
      if($api==='project_leave'){
        if(!$my||$my['status']!=='member') json_out(['error'=>'参加していません','error_code'=>'not_member'],403) /* phpNotMemberCode */;
        // Atomic owner transfer + leave: concurrent remove/leave must not
        // leave the project ownerless or with a departed owner.
        $db->exec('BEGIN IMMEDIATE');
        try{
          $myNow=project_membership($db,$id);
          $leaveErr=null; $leaveCode=403;
          if(!$myNow||$myNow['status']!=='member') $leaveErr='参加していません';
          else {
            if($myNow['role']==='owner'){
              $st2=$db->prepare("SELECT substr(username,1,100) FROM project_members WHERE project_id=? AND status='member' AND username<>? ORDER BY created_at,username LIMIT 1"); /* projectNameKindBounded */
              $st2->execute([$id,$me]); $next=$st2->fetchColumn(); $st2->closeCursor();
              if($next===false){ $leaveErr='最後のオーナーは退去できません（プロジェクト削除をご利用ください）'; $leaveCode=409; }
              else {
                $prom=$db->prepare("UPDATE project_members SET role='owner',updated_at=datetime('now','+9 hours') WHERE project_id=? AND username=? AND status='member'");
                $prom->execute([$id,sstr($next)]); /* projectNameKindBounded */
                if($prom->rowCount()===0){ $leaveErr='最後のオーナーは退去できません（プロジェクト削除をご利用ください）'; $leaveCode=409; }
              }
            }
            if($leaveErr===null){
              $up=$db->prepare("UPDATE project_members SET status='left',role='member',updated_at=datetime('now','+9 hours') WHERE project_id=? AND username=? AND status='member'"); $up->execute([$id,$me]);
              if($up->rowCount()===0) $leaveErr='参加していません';
            }
          }
          $db->exec($leaveErr===null?'COMMIT':'ROLLBACK');
        }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
        if($leaveErr!==null) json_out(['error'=>$leaveErr,'error_code'=>($leaveCode===409?'owner_protected':'not_member')],$leaveCode) /* phpDynamicErrorCode */;
        if(inum(get_current_project_raw($db),-1)===$id) set_current_project($db,null); /* prevCurrentRestoreStrict */
        audit('project_leave',$id.' '.$row['name']);
        json_out(['ok'=>true]+projects_state());
      }
      // project_member_remove: owner removes a member / cancels an invite
      $target=trim(sstr($b['username']??''));
      if($target===''||$target===$me) json_out(['error'=>'対象が不正です','error_code'=>'invalid_value'],400) /* phpInvalidValueCode */;
      // memberRemoveAtomic: owner + target rechecked inside the txn
      $db->exec('BEGIN IMMEDIATE');
      try{
        $myNow=project_membership($db,$id);
        if(!$myNow||$myNow['status']!=='member'||$myNow['role']!=='owner'){
          try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi member remove rollback error stage=owner_only class='.get_class($rbE)); throw $rbE; } /* memberRemoveRollbackStageLog */ json_out(['error'=>'オーナーのみメンバーを外せます','error_code'=>'owner_only'],403) /* phpOwnerCode */; }
        $ex=project_membership($db,$id,$target);
        if(!$ex||$ex['status']==='left'){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi member remove rollback error stage=target_not_found class='.get_class($rbE)); throw $rbE; } /* memberRemoveRollbackStageLog */ json_out(['error'=>'外すメンバーが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; }
        if($ex['role']==='owner'&&$ex['status']==='member'){
          try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi member remove rollback error stage=owner_protected class='.get_class($rbE)); throw $rbE; } /* memberRemoveRollbackStageLog */ json_out(['error'=>'オーナーは外せません','error_code'=>'owner_protected'],400) /* phpOwnerCode */; }
        $up=$db->prepare("UPDATE project_members SET status='left',role='member',updated_at=datetime('now','+9 hours') WHERE project_id=? AND username=? AND status IN ('member','invited') AND NOT (role='owner' AND status='member')"); $up->execute([$id,$target]);
        if($up->rowCount()===0){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi member remove rollback error stage=state_changed class='.get_class($rbE)); throw $rbE; } /* memberRemoveRollbackStageLog */ json_out(['error'=>'メンバーの状態が変わったため外せません','error_code'=>'not_found'],404) /* phpNotFoundCode */; }
        // memberRemoveClearCurrent
        $db->prepare("DELETE FROM app_state WHERE (key=? OR (key='current_project_id' AND ?=?)) AND value=?")
          ->execute(['current_project_id:'.$target,$target,sstr(cfg()['username']??'magi'),sstr($id) /* stringIdStrict */]);
        $db->exec('COMMIT');
      }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
      audit('project_member_remove',$id.' '.$row['name'].' -> '.$target);
      json_out(['ok'=>true]+projects_state());
    }
    if($api==='assets'){
      $out=[]; $alSt=wdb()->prepare("SELECT substr(hash,1,64) AS hash,substr(name,1,200) AS name,substr(ratio,1,16) AS ratio,substr(touch,1,64) AS touch,substr(size,1,32) AS size,substr(prompt,1,200) AS prompt,substr(created_at,1,32) AS created_at FROM assets ORDER BY created_at DESC LIMIT 500") /* assetsListColsBounded */; $alSt->execute(); $alRows=$alSt->fetchAll(PDO::FETCH_ASSOC); $alSt->closeCursor(); /* assetsListCursorFix: the asset list read must release its cursor explicitly like the other list reads */
      foreach($alRows as $r){ $h=sstr($r['hash']); if(!preg_match('/^[a-f0-9]{64}$/',$h)) continue; $out[]=['hash'=>$h,'name'=>mb_substr(sstr($r['name']),0,200),'ratio'=>mb_substr(sstr($r['ratio']),0,16),'touch'=>mb_substr(sstr($r['touch']),0,64),'size'=>mb_substr(sstr($r['size']),0,32),'prompt'=>sstr($r['prompt']),'created_at'=>mb_substr(sstr($r['created_at']),0,32)]; } /* assetsListStrict: tampered hash/name/size must not leak raw or unbounded */
      json_out(['assets'=>$out]);
    }
    if($api==='asset_save' && $_SERVER['REQUEST_METHOD']==='POST'){
      global $IMAGE_DIR,$WEBUI_DATA;
      $refsLock=refs_lock();
      $b=body(); $id=sstr($b['image_id']??'');
      if(!preg_match('/^[a-f0-9]{32}\.(png|jpg|jpeg|webp|gif)$/',$id)) json_out(['error'=>'保存する画像IDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
      $src=regular_file_inside($IMAGE_DIR,$id); if($src===null||!image_can_access($id)) json_out(['error'=>'保存する画像が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $info=@getimagesize($src);
      $exts=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp','image/gif'=>'gif'];
      $mime=is_array($info)?sstr($info['mime']??''):''; /* fileMimeCastSafe */
      if(!isset($exts[$mime])) json_out(['error'=>'アセット保存できるのは画像ファイル（png/jpg/webp/gif）のみです','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */;
      $iw=inum($info[0]??null); $ih=inum($info[1]??null); /* imageDimStrict */
      if($iw<=0||$ih<=0||$iw>8192||$ih>8192||$iw*$ih>50000000) json_out(['error'=>'アセット保存する画像の寸法が大きすぎます（上限8192px・5000万画素）','error_code'=>'image_too_large'],400) /* phpImageConstraintCode */;
      $hash=hash_file('sha256',$src); $ext=$exts[$mime];
      if($hash===false) json_out(['error'=>'アセット画像のハッシュ計算に失敗しました','error_code'=>'save_failed'],500) /* phpConnectSaveCode */;
      if(asset_library_full($hash)) json_out(['error'=>'アセットを保存できません。アセット上限（2000件）です。古いアセットを削除してください','error_code'=>'cap_reached'],409) /* phpCapCode */;
      $exSt=wdb()->prepare("SELECT substr(name,1,200) FROM assets WHERE hash=?"); /* assetNameRowBounded */ $exSt->execute([$hash]);
      $assetExists=$exSt->fetchColumn(); $exSt->closeCursor();
      $dir=MAGI_ASSETS_DIR; if(!data_subdir_ok($dir)) json_out(['error'=>'アセット保存先を利用できません','error_code'=>'save_failed'],500) /* phpConnectSaveCode */; /* dataSubdirSafe */
      $dst=$dir.'/'.$hash.'.'.$ext;
      if(is_link($dst)) @unlink($dst); // assetDstLink
      if(!is_file($dst) || @hash_file('sha256',$dst)!==$hash){
        $tmp=$dst.'.tmp-'.bin2hex(random_bytes(4));
        if(!@copy($src,$tmp) || @hash_file('sha256',$tmp)!==$hash || !@rename($tmp,$dst)){ @unlink($tmp); json_out(['error'=>'アセット画像のコピー・検証に失敗しました','error_code'=>'save_failed'],500) /* phpConnectSaveCode */; } }
      $name=mb_substr(trim(sstr($b['name']??'')),0,80);
      $prompt=''; $chatId=inum($b['chat_id']??0); $apid=0;
      if($chatId>0){ $st=wdb()->prepare("SELECT substr(message,1,2000) AS message,project_id,substr(username,1,100) AS username,substr(images,1,20000) AS images FROM chat WHERE id=?"); /* assetChatRowBounded */ $st->execute([$chatId]);
        $row=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* assetSaveChatCursorFix: the chat row read must release its cursor explicitly before the assets INSERT that follows */
        if($row){ $cpid=$row['project_id']===null?0:inum($row['project_id'],-1); /* assetChatPidStrict: tampered '1.9' must not authorize via project 1 */
          // assetChatBinding + assetTranslateOwn
          $chatImgs=json_decode(sstr($row['images']??''),true); /* assetChatRowBounded */ if(!is_array($chatImgs)&&trim(sstr($row['images']??''))!==''&&json_last_error()!==JSON_ERROR_NONE) error_log('magi asset save images parse error chat='.$chatId); /* phpAssetSaveParseLog: corrupt images JSON silently dropping the prompt binding must leave a trace */ $bound=false;
          if(is_array($chatImgs)) foreach($chatImgs as $im)
            if(is_array($im)&&sstr($im['id']??'')===$id) $bound=true;
          if($bound && (is_operator() || sstr($row['username']??'')===session_user()
            || ($cpid>0 && project_kind(wdb(),$cpid)!=='translate' && project_can_use(wdb(),$cpid)))){
            $prompt=mb_substr(sstr($row['message']??''),0,2000); /* assetChatRowBounded */ $apid=$cpid; } } } // assetPromptCap
      $st=chat_settings($apid); $tpl=null;
      foreach($st['image_templates'] as $t) if($t['id']===$st['image_template_id']) $tpl=$t;
      $meta=json_encode(['source_image_id'=>$id,'chat_id'=>$chatId],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE); // indexMetaEncodeSafe
      if($meta===false) error_log('magi asset save meta encode error'); /* assetSaveMetaEncodeLog: a failed meta encode was bound into the assets INSERT with no trace */
      if($assetExists===false || is_operator())
        wdb()->prepare("INSERT INTO assets(hash,name,image_id,prompt,ratio,touch,size,meta,created_at) VALUES(?,?,?,?,?,?,?,?,datetime('now','+9 hours')) ON CONFLICT(hash) DO UPDATE SET name=CASE WHEN excluded.name<>'' THEN excluded.name ELSE assets.name END,image_id=CASE WHEN excluded.prompt<>'' THEN excluded.image_id ELSE assets.image_id END,prompt=CASE WHEN excluded.prompt<>'' THEN excluded.prompt ELSE assets.prompt END,ratio=excluded.ratio,touch=excluded.touch,size=excluded.size,meta=CASE WHEN excluded.prompt<>'' THEN excluded.meta ELSE assets.meta END")
          ->execute([$hash,$name,$id,$prompt,$tpl['ratio']??'',mb_substr(trim(sstr($b['touch']??'')),0,40),$tpl?($tpl['width'].'x'.$tpl['height']):'',$meta]);
      else $name=sstr($assetExists); /* fileMimeCastSafe */
      audit('asset_save',$hash); json_out(['ok'=>true,'hash'=>$hash,'name'=>$name]);
    }
    if($api==='asset_upload' && $_SERVER['REQUEST_METHOD']==='POST'){
      global $WEBUI_DATA,$UPLOAD_MAX;
      $f=$_FILES['file']??null;
      if(!is_array($f)||($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) json_out(['error'=>'アセット画像のアップロードに失敗しました','error_code'=>'upload_'.(is_array($f)?inum($f['error']??UPLOAD_ERR_NO_FILE):UPLOAD_ERR_NO_FILE)],400); /* phpUploadDaemonCode: php upload error number only */
      $tmp=sstr($f['tmp_name']??'');
      if(!is_uploaded_file($tmp)) json_out(['error'=>'アセットアップロードファイルが不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */;
      $size=inum(@filesize($tmp)) /* filesizeStrict */;
      if($size<=0||$size>$UPLOAD_MAX) json_out(['error'=>'アセット画像は20MBまでです','error_code'=>'file_too_large'],413) /* phpTooLargeCode */;
      $info=@getimagesize($tmp);
      $exts=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp','image/gif'=>'gif'];
      $mime=is_array($info)?sstr($info['mime']??''):''; /* fileMimeCastSafe */
      if(!isset($exts[$mime])) json_out(['error'=>'アセットへアップロードできるのは画像ファイル（png/jpg/webp/gif）のみです','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */;
      $ext=$exts[$mime]; $w=inum($info[0]??null); $h=inum($info[1]??null); /* imageDimStrict */
      if($w<=0||$h<=0||$w>8192||$h>8192||$w*$h>50000000) json_out(['error'=>'アップロード画像の寸法が大きすぎます（上限8192px・5000万画素）','error_code'=>'image_too_large'],400) /* phpImageConstraintCode */;
      $hash=hash_file('sha256',$tmp); if($hash===false) json_out(['error'=>'アップロード画像のハッシュ計算に失敗しました','error_code'=>'save_failed'],500) /* phpConnectSaveCode */;
      $refsLock=refs_lock();
      if(asset_library_full($hash)) json_out(['error'=>'アセットをアップロードできません。アセット上限（2000件）です。古いアセットを削除してください','error_code'=>'cap_reached'],409) /* phpCapCode */;
      $exSt=wdb()->prepare("SELECT substr(name,1,200) FROM assets WHERE hash=?"); /* assetNameRowBounded */ $exSt->execute([$hash]);
      $assetExists=$exSt->fetchColumn(); $exSt->closeCursor();
      $dir=MAGI_ASSETS_DIR; if(!data_subdir_ok($dir)) json_out(['error'=>'アップロード先のアセット保存先を利用できません','error_code'=>'save_failed'],500) /* phpConnectSaveCode */; /* dataSubdirSafe */
      $dst=$dir.'/'.$hash.'.'.$ext;
      if(is_link($dst)) @unlink($dst); // assetDstLink
      if(!is_file($dst) || @hash_file('sha256',$dst)!==$hash){
        $tmpDst=$dst.'.tmp-'.bin2hex(random_bytes(4));
        if(!@copy($tmp,$tmpDst) || @hash_file('sha256',$tmpDst)!==$hash || !@rename($tmpDst,$dst)){ @unlink($tmpDst); json_out(['error'=>'アップロード画像のコピー・検証に失敗しました','error_code'=>'save_failed'],500) /* phpConnectSaveCode */; } }
      @chmod($dst,0644);
      // assetUploadNameCtrl: control chars must not ride into name/meta
      $orig=mb_substr(trim(sstr(preg_replace('/[\x00-\x1F\x7F]/u',' ',basename(sstr($f['name']??''))))),0,200); /* fileMimeCastSafe */
      $name=mb_substr(trim(sstr($_POST['name']??'')),0,80);
      if($name==='' && $orig!=='' && !preg_match('/^(paste|image)[-_ ]?\d*\./i',$orig))
        $name=mb_substr(trim(pathinfo($orig,PATHINFO_FILENAME)),0,80);
      $ratio=''; if($w>0&&$h>0){ $a=$w;$b=$h; while($b){$t=$a%$b;$a=$b;$b=$t;} $ratio=($w/$a).':'.($h/$a); }
      $meta=json_encode(['source'=>'upload','original_name'=>$orig],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
      if($meta===false) error_log('magi asset upload meta encode error'); /* assetUploadMetaEncodeLog: a failed meta encode was bound into the assets INSERT with no trace */
      if($assetExists===false || is_operator())
        wdb()->prepare("INSERT INTO assets(hash,name,image_id,prompt,ratio,touch,size,meta,created_at) VALUES(?,?,?,?,?,?,?,?,datetime('now','+9 hours')) ON CONFLICT(hash) DO UPDATE SET name=CASE WHEN excluded.name<>'' THEN excluded.name ELSE assets.name END,ratio=excluded.ratio,size=excluded.size")
          ->execute([$hash,$name,'','',$ratio,'',($w>0&&$h>0)?($w.'x'.$h):'',$meta]);
      else $name=sstr($assetExists); /* fileMimeCastSafe */
      audit('asset_upload',$hash); json_out(['ok'=>true,'hash'=>$hash,'name'=>$name]);
    }
    if($api==='asset_rename' && $_SERVER['REQUEST_METHOD']==='POST'){
      if(!is_operator()) json_out(['error'=>'アセットの名前変更は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpAssetOperatorReason */;
      $refsLock=refs_lock(); // assetRenameLock
      $b=body(); $hash=sstr($b['hash']??'');
      if(!preg_match('/^[a-f0-9]{64}$/',$hash)) json_out(['error'=>'名前変更するアセットハッシュが不正です','error_code'=>'invalid_hash'],400) /* phpInvalidHashCode */;
      $name=mb_substr(trim(sstr($b['name']??'')),0,80);
      $st=wdb()->prepare("SELECT 1 FROM assets WHERE hash=?"); $st->execute([$hash]);
      $exists=$st->fetchColumn(); $st->closeCursor(); /* assetRenameCursorFix: the existence check must release its cursor explicitly before the UPDATE that follows */
      if(!$exists) json_out(['error'=>'名前変更するアセットが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      wdb()->prepare("UPDATE assets SET name=? WHERE hash=?")->execute([$name,$hash]);
      audit('asset_rename',$hash); json_out(['ok'=>true,'name'=>$name]);
    }
    if($api==='asset_delete' && $_SERVER['REQUEST_METHOD']==='POST'){
      if(!is_operator()) json_out(['error'=>'アセットの削除は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpAssetOperatorReason */;
      global $WEBUI_DATA; $b=body(); $hash=sstr($b['hash']??'');
      if(!preg_match('/^[a-f0-9]{64}$/',$hash)) json_out(['error'=>'削除するアセットハッシュが不正です','error_code'=>'invalid_hash'],400) /* phpInvalidHashCode */;
      $refsLock=refs_lock();
      $st=wdb()->prepare("SELECT 1 FROM assets WHERE hash=?"); $st->execute([$hash]);
      $exists=$st->fetchColumn(); $st->closeCursor(); /* assetDeleteCursorFix: the existence read must release its cursor explicitly before the refs write and the DELETE that follow */
      if(!$exists) json_out(['error'=>'削除するアセットが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $refs=refs_load_file(); $changed=false;
      foreach($refs as $k=>$r) if(is_array($r) && ($r['asset_hash']??'')===$hash){ unset($refs[$k]); $changed=true; }
      if($changed && !refs_save_file($refs)) json_out(['error'=>'アセット削除に伴う参照情報の保存に失敗しました','error_code'=>'save_failed'],500) /* phpConnectSaveCode */;
      $dh=is_link(MAGI_ASSETS_DIR)?false:@opendir(MAGI_ASSETS_DIR); // assetDeleteStream deleteDirLinkSafe
      if($dh!==false){ while(($en=readdir($dh))!==false){
          // assetDeleteExtOnly: never unlink unrelated <hash>.* siblings
          if(preg_match('/^'.$hash.'\.(png|jpg|jpeg|webp|gif)$/',$en))
            @unlink($WEBUI_DATA.'/assets/'.$en); }
        closedir($dh); }
      wdb()->prepare("DELETE FROM assets WHERE hash=?")->execute([$hash]);
      audit('asset_delete',$hash); json_out(['ok'=>true]);
    }
    if($api==='asset_reuse' && $_SERVER['REQUEST_METHOD']==='POST'){
      if(!is_operator()) json_out(['error'=>'アセットの再利用は運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpAssetOperatorReason */;
      global $WEBUI_DATA; $b=body(); $hash=sstr($b['hash']??'');
      if(!preg_match('/^[a-f0-9]{64}$/',$hash)) json_out(['error'=>'再利用するアセットハッシュが不正です','error_code'=>'invalid_hash'],400) /* phpInvalidHashCode */;
      $refsLock=refs_lock();
      $st=wdb()->prepare("SELECT substr(name,1,200) AS name,substr(prompt,1,2000) AS prompt,substr(ratio,1,16) AS ratio,substr(touch,1,64) AS touch,substr(size,1,32) AS size,substr(meta,1,4000) AS meta FROM assets WHERE hash=?"); $st->execute([$hash]); /* assetReuseRowBounded */
      $a=$st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); /* assetReuseCursorFix: the fetched row must release its cursor explicitly before the refs write, not rely on the statement being destroyed later */ if(!$a) json_out(['error'=>'再利用するアセットが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $assetFile=asset_file_path($hash); if($assetFile===null) json_out(['error'=>'再利用するアセットファイルが見つかりません','error_code'=>'file_not_found'],404) /* phpUnknownCode */;
      $reusePrompt=trim(sstr($a['prompt']??''))!==''?sstr($a['prompt']??''):trim(sstr($a['name']??'')); /* assetReuseRowBounded */
      $norm=mb_strtolower(trim(sstr(preg_replace('/\s+/u',' ',$reusePrompt)))); // assetReuseNormSafe fileMimeCastSafe
      // Uploaded/unnamed assets have no prompt: keying them all by
      // ''|ratio made them overwrite each other in the keystore.
      $key=hash('sha256',($norm!==''?$norm:'asset:'.$hash).'|'.sstr($a['ratio']??'')); /* assetReuseRowBounded */
      $refs=refs_load_file();
      $metaRaw=sstr($a['meta']??''); if(trim($metaRaw)!==''&&$metaRaw!=='{}'){ json_decode($metaRaw,true); if(json_last_error()!==JSON_ERROR_NONE) error_log('magi asset reuse meta parse error'); } /* phpAssetMetaParseLog: corrupt meta silently becoming an empty object must leave a trace */
      $metaDec=json_decode(sstr($a['meta']??'{}'),true); if(!is_array($metaDec)&&trim($metaRaw)!==''&&trim($metaRaw)!=='{}') error_log('magi asset reuse meta type error'); /* phpAssetMetaTypeLog: a stored meta decoding to a scalar is silently kept or substituted into the refs entry; the type mismatch must leave a trace */
      $refs[$key]=['image_file'=>'assets/'.basename($assetFile),'state'=>'adopted','asset_hash'=>$hash,
        'name'=>sstr($a['name']??''),'prompt'=>$reusePrompt,'ratio'=>sstr($a['ratio']??''),
        'touch'=>sstr($a['touch']??''),'size'=>sstr($a['size']??''),'created_at'=>date('Y-m-d H:i:s'),
        'meta'=>$metaDec?:new stdClass()]; /* assetReuseRowBounded */
      if(!refs_save_file($refs)) json_out(['error'=>'アセット再利用の参照情報の保存に失敗しました','error_code'=>'save_failed'],500) /* phpConnectSaveCode */;
      audit('asset_reuse',$hash); json_out(['ok'=>true,'key'=>$key]);
    }
    if($api==='asset_image'){
      global $WEBUI_DATA; $hash=sstr($_GET['hash']??'');
      if(!preg_match('/^[a-f0-9]{64}$/',$hash)) json_out(['error'=>'画像取得のアセットハッシュが不正です','error_code'=>'invalid_hash'],400) /* phpInvalidHashCode */;
      $path=asset_file_path($hash); if($path===null) json_out(['error'=>'取得するアセット画像が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $mime=sstr(mime_content_type($path)?:''); /* fileMimeCastSafe */
      if(!in_array($mime,['image/png','image/jpeg','image/webp','image/gif'],true)) json_out(['error'=>'取得するアセット画像が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      $fsz=@filesize($path); if($fsz===false) json_out(['error'=>'取得するアセット画像が見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */; // fileSendSizeCheck
      header('Content-Type: '.$mime);
      header('Cache-Control: private, no-cache');
      send_file_exact($path); /* fileSendExact */
    }

    if($api==='asset_inpaint' && $_SERVER['REQUEST_METHOD']==='POST'){
      // Inpainting from the asset editor: distribute the (possibly edited)
      // base image and the mask to every worker as reference-* files and
      // enqueue a chat whose instruction pins down mask-only replacement.
      global $WEBUI_DATA,$UPLOAD_MAX,$ORCHESTRATOR,$RATE_STATE;
      $hash=sstr($_POST['hash']??'');
      if(!preg_match('/^[a-f0-9]{64}$/',$hash)) json_out(['error'=>'インペイントのアセットハッシュが不正です','error_code'=>'invalid_hash'],400) /* phpInvalidHashCode */;
      $prompt=trim(sstr($_POST['prompt']??''));
      if($prompt===''||mb_strlen($prompt)>2000) json_out(['error'=>'インペイントの指示を入力してください（1〜2000文字）','error_code'=>'validation'],400) /* phpValidationCode */;
      $st=wdb()->prepare("SELECT substr(name,1,200) FROM assets WHERE hash=?"); /* assetNameRowBounded */ $st->execute([$hash]);
      $assetName=$st->fetchColumn(); $st->closeCursor(); /* assetInpaintCursorFix: the existence check must release its cursor explicitly before the enqueue writes that follow */ if($assetName===false) json_out(['error'=>'インペイントのアセットが見つかりません','error_code'=>'not_found'],404) /* phpNotFoundCode */;
      if(rate_blocked()) json_out(['error'=>'安全停止中のためインペイントを開始できません（クレジット残高不足または残量状態不明）','error_code'=>'safe_stop'],409) /* phpSafeStopCode */; /* rateSafeStopStrict */
      if(pending_chat_limit_reached()) json_out(['error'=>'インペイント投入時の実行中チャットが多すぎます（上限30件）。完了を待ってから再送してください','error_code'=>'chat_rate_limit'],429) /* phpRateCode */;
      $exts=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp','image/gif'=>'gif'];
      $checkUpload=function($f) use ($UPLOAD_MAX,$exts){
        if(!is_array($f)||($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) return null;
        $tmp=sstr($f['tmp_name']??''); if(!is_uploaded_file($tmp)) return null;
        $size=inum(@filesize($tmp)) /* filesizeStrict */; if($size<=0||$size>$UPLOAD_MAX) return null;
        $info=@getimagesize($tmp); $mime=is_array($info)?sstr($info['mime']??''):''; /* fileMimeCastSafe */
        if(!isset($exts[$mime])) return null;
        $w=inum($info[0]??null); $h=inum($info[1]??null); /* imageDimStrict */
        if($w<=0||$h<=0||$w>8192||$h>8192||$w*$h>50000000) return null;
        return ['tmp'=>$tmp,'ext'=>$exts[$mime],'w'=>$w,'h'=>$h];
      };
      $mask=$checkUpload($_FILES['mask']??null);
      if($mask===null) json_out(['error'=>'マスク画像が不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */;
      $base=null; $basePath=null;
      if(isset($_FILES['base']) && is_array($_FILES['base']) && ($_FILES['base']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
        $base=$checkUpload($_FILES['base']);
        if($base===null) json_out(['error'=>'元画像が不正です','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */;
        $basePath=$base['tmp'];
      } else {
        $basePath=asset_file_path($hash); if($basePath===null) json_out(['error'=>'インペイントの元アセットファイルが見つかりません','error_code'=>'file_not_found'],404) /* phpUnknownCode */;
        $info=@getimagesize($basePath); $mime=is_array($info)?sstr($info['mime']??''):''; /* fileMimeCastSafe */
        if(!isset($exts[$mime])) json_out(['error'=>'画像ファイルではありません','error_code'=>'invalid_file'],400) /* phpInvalidFileCode */;
        $base=['ext'=>$exts[$mime],'w'=>inum($info[0]??null),'h'=>inum($info[1]??null) /* imageDimStrict */];
      }
      if($mask['w']!==$base['w']||$mask['h']!==$base['h']) json_out(['error'=>'マスクと元画像のサイズが一致しません','error_code'=>'size_mismatch'],400) /* phpImageConstraintCode */;
      if(array_key_exists('project_id',$_POST)){
        $pid=valid_project_id(sstr($_POST['project_id']));
        if($pid===null) json_out(['error'=>'インペイントのプロジェクトIDが不正です','error_code'=>'invalid_id'],400) /* phpInvalidIdCode */;
        $pid=$pid===0?null:$pid;
      } else $pid=current_project_id();
      require_project_access($pid);
      $digest=substr(hash('sha256',$hash.'|'.@hash_file('sha256',$mask['tmp']).'|'.$prompt.'|'.bin2hex(random_bytes(8))),0,16);
      $baseName='reference-inpaint-'.$digest.'.'.$base['ext'];
      $maskName='reference-mask-'.$digest.'.'.$mask['ext'];
      $distributed=0; $workerDirs=0;
      for($i=1;$i<=9;$i++){
        $ws=MAGI_WORKERS_DIR. "/worker$i/workspace";
        // inpaintWorkspaceReal: symlinked workspace must not redirect copies
        if(is_link($ws)||!is_dir($ws)||realpath($ws)!==$ws) continue;
        $workerDirs++;
        $okB=false; $okM=false;
        foreach([[$basePath,$baseName],[$mask['tmp'],$maskName]] as [$srcF,$nameF]){
          $dst=$ws.'/'.$nameF; if(is_link($dst)) @unlink($dst);
          // inpaintCopyVerify: distributed bytes must match the source
          $copied=@copy($srcF,$dst)
            && @hash_file('sha256',$dst)===@hash_file('sha256',$srcF);
          if($copied) @chmod($dst,0644); else @unlink($dst);
          if($nameF===$baseName) $okB=$copied; else $okM=$copied;
        }
        if($okB&&$okM) $distributed++;
      }
      if($distributed===0||$distributed<$workerDirs) json_out(['error'=>'ワーカーへ配布できませんでした','error_code'=>'worker_distribute'],500) /* phpJobVoiceCode */;
      $w=$base['w']; $h=$base['h'];
      $disp='インペインティング'.($assetName!==''?'（'.$assetName.'）':'').': '.$prompt;
      $context="アセット画像のインペインティング（部分再生成）を実行して、絵を描いてください。\n"
        ."元画像: /workspace/$baseName （{$w}×{$h}px）\n"
        ."マスク画像: /workspace/$maskName （白い部分が再生成対象、黒い部分は変更禁止）\n"
        ."指示: 両方をimagegenの参考画像入力として使うこと。マスクの白い部分だけを「{$prompt}」に置き換え、"
        ."黒い部分の被写体・構図・配置・画風・色調・光源は元画像のまま一切変えないこと。"
        ."マスク自体（白黒の塗り）を結果に描かないこと。境界は自然につなげること。"
        ."出力サイズは元画像ちょうど {$w}×{$h}px とし、テンプレート・タッチ・構図固定・キャラクター等の一般設定よりこの指示を優先すること。"
        ."/workspace/output/ 配下に保存し、回答には保存したパスだけを書くこと。説明・提案は書かないこと。";
      $db=wdb();
      $db->exec('BEGIN IMMEDIATE');
      try{
        $st=$db->prepare("SELECT COUNT(*) FROM chat WHERE username=? AND state IN ('pending','discussing','integrating') AND (project_id IS NULL OR project_id NOT IN (SELECT id FROM projects WHERE kind IN ('kaori','shiori'))) /* kaoriPendingCapExempt: Kaori instructions wait on Kaori, not on the workers, so they must not consume the worker pending caps */");
        $st->execute([session_user()]); $pending=inum($st->fetchColumn()) /* countFetchStrict */; $st->closeCursor();
        if($pending>=30){ try{ $db->exec('ROLLBACK'); }catch(Throwable $rbE){ error_log('magi chat pending rollback error stage=inpaint_submit class='.get_class($rbE)); throw $rbE; } /* chatPendingRollbackStageLog */
          json_out(['error'=>'インペイント投入時の実行中チャットが多すぎます（上限30件）。完了を待ってから再送してください','error_code'=>'chat_rate_limit'],429) /* phpRateCode */; }
        $db->prepare("INSERT INTO chat(message,task_id,created_at,attachments,context,state,project_id,username) VALUES(?,NULL,datetime('now','+9 hours'),NULL,?,'pending',?,?)")
          ->execute([$disp,$context,$pid,session_user()]);
        $chatId=inum($db->lastInsertId()) /* lastInsertStrict */;
        $db->exec('COMMIT');
      }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi cleanup/rollback error class='.get_class($e2)); } /* phpRollbackLog */ throw $e; }
      $cmd='nohup php '.escapeshellarg($ORCHESTRATOR).' '.(int)$chatId.' >> '.escapeshellarg(orch_log_path()).' 2>&1 &';
      exec($cmd,$execOut,$execCode); if($execCode!==0) error_log('magi inpaint launch error stage=orchestrator chat='.$chatId); /* orchLaunchExecLog: a failed orchestrator launch leaves the inpaint chat in 'pending' forever; the launch result must be checked */
      audit('asset_inpaint',$hash.' chat '.$chatId);
      json_out(['ok'=>true,'chat_id'=>$chatId]);
    }
    if($api==='audit'){ if(!is_operator()) json_out(['error'=>'監査ログは運用アカウントのみ利用できます','error_code'=>'operator_only'],403) /* phpOperatorOnlyReason */;
      $out=[]; $auSt=wdb()->prepare("SELECT /*auditSubstr*/ id,substr(action,1,64) action,substr(detail,1,500) detail,substr(created_at,1,32) AS created_at FROM audit /* auditCreatedBounded */ ORDER BY id DESC LIMIT 100"); $auSt->execute(); $auRows=$auSt->fetchAll(PDO::FETCH_ASSOC); $auSt->closeCursor(); /* auditListCursorFix: the audit list read must release its cursor explicitly like the other list reads */
      foreach($auRows as $r) $out[]=['id'=>max(0,inum($r['id'],0)),'action'=>sstr($r['action']),'detail'=>sstr($r['detail']),'created_at'=>mb_substr(sstr($r['created_at']),0,32)]; /* auditIdStrict: tampered '1.9' audit id must not round to 1 */
      json_out(['audit'=>$out]);
    }
  }catch(Throwable $e){ json_out(['error'=>'サーバーエラーが発生しました','error_code'=>'server_error','error_class'=>get_class($e)],500); } /* phpServerErrorClass phpServerErrorCode: class only, no path/message leak */
  json_out(['error'=>'不明なAPIです','error_code'=>'unknown_api'],404) /* phpUnknownCode */;
}
?>
<!DOCTYPE html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover,interactive-widget=resizes-content">
<title>MAGI</title><style>
*{box-sizing:border-box}
button,input,textarea,select{font:inherit}
:root{--sidebar-w:clamp(160px,18vw,260px)}
html,body{height:100%}
body{font-family:var(--magi-font-family,sans-serif);font-size:calc(16px * var(--magi-font-scale,1));margin:0;background:#0f172a;color:var(--magi-font-color,#e2e8f0);min-height:100dvh;display:flex;flex-direction:column}
body.authed{height:100dvh;overflow:hidden}
header{background:#1e293b;padding:12px clamp(12px,2vw,24px);display:flex;justify-content:flex-start;gap:8px 16px;align-items:center;flex-wrap:wrap;flex:none;width:100%}
body.authed header{margin-left:var(--sidebar-w);width:calc(100% - var(--sidebar-w))}
#who{margin-left:auto}
#quota{margin-left:auto;display:flex;gap:10px;align-items:center;font-size:calc(13px * var(--magi-font-scale,1));white-space:nowrap}
#quota .bar{width:clamp(48px,10vw,140px);height:8px;background:#334155;border-radius:4px;overflow:hidden;display:inline-block;vertical-align:middle}
#quota .bar>i{display:block;height:100%;background:#38bdf8}
#quota .heart{color:#f87171}
#appversion{margin-left:8px;font-size:calc(11px * var(--magi-font-scale,1));opacity:.65;white-space:nowrap}
#claudequota{margin-left:auto;display:flex;gap:10px;align-items:center;font-size:calc(13px * var(--magi-font-scale,1));white-space:nowrap}
#claudequota .bar{width:clamp(48px,10vw,140px);height:8px;background:#334155;border-radius:4px;overflow:hidden;display:inline-block;vertical-align:middle}
#claudequota .bar>i{display:block;height:100%;background:#e08a5a}
#quota{margin-left:0}
main{flex:1;min-height:0;width:100%;max-width:none;margin:0;padding:clamp(10px,2vw,24px);display:flex;flex-direction:column}
body.authed main{margin-left:var(--sidebar-w);width:calc(100% - var(--sidebar-w))}
#login{width:min(480px,100%);margin:auto}
#login input{ime-mode:disabled} /* loginImeModeDisabled: force direct (half-width) input on the login form only; no value conversion is performed */
#app{flex:1;min-height:0;width:100%;display:flex;flex-direction:row;gap:16px}
.maincol{flex:1;min-width:0;min-height:0;display:flex;flex-direction:column}
#console{flex:none;width:clamp(260px,28vw,420px);min-height:0;display:flex;flex-direction:column;background:#0b1220;border:1px solid #334155;border-radius:8px;padding:12px;margin-bottom:16px;font-family:var(--magi-font-family,ui-monospace,Menlo,Consolas,monospace);font-size:calc(12px * var(--magi-font-scale,1))}
#console h3{margin:0 0 8px;font-size:calc(13px * var(--magi-font-scale,1));color:#7dd3fc;font-weight:normal}
#consolelog{flex:1;min-height:0;overflow-y:auto;white-space:pre-wrap;word-break:break-word;color:#a5b4fc;line-height:1.6}
#consolelog .t{color:#64748b}
#status{flex:none;max-height:40%;overflow-y:auto}
@media(max-width:900px){#app{flex-direction:column;gap:0}#console{width:auto;max-height:28dvh;order:2}.maincol{order:1}}
body:not(.authed) .panelbtn{display:none!important}
.panelbtn{flex:none;width:38px;height:38px;padding:0;border-radius:6px;background:none;color:inherit;display:flex;align-items:center;justify-content:center}
.panelbtn:hover{background:rgba(100,116,139,.25)}
.panelbtn svg{width:21px;height:21px;display:block}
.panelbtn[aria-expanded="false"]{opacity:.55}
#rightpanelbtn{margin-left:2px}
body.left-closed #sidebar{display:none!important}
body.left-closed.authed header,body.left-closed.authed main{margin-left:0;width:100%}
body.right-closed #console{display:none!important}
button:focus-visible,input:focus-visible,textarea:focus-visible,select:focus-visible,[tabindex]:focus-visible{outline:2px solid #38bdf8;outline-offset:2px}
@media(min-width:901px) and (max-width:1280px){:root{--sidebar-w:clamp(160px,17vw,220px)}#console{width:clamp(240px,25vw,320px)}}
@media(max-width:900px){body.authed header,body.authed main{margin-left:0;width:100%}#sidebar{width:min(300px,86vw);z-index:45;box-shadow:8px 0 24px rgba(0,0,0,.35)}.panelbtn{width:44px;height:44px}}
#chatresize{height:12px;margin:-6px -6px 2px;cursor:ns-resize;touch-action:none;display:flex;align-items:center;justify-content:center;border-radius:6px}
#chatresize::before{content:"";width:56px;height:4px;border-radius:999px;background:#64748b;opacity:.75}
#chatresize:hover::before,#chatresize:focus-visible::before{background:#38bdf8;opacity:1}
body.dragover .chatcompose{outline:2px dashed #38bdf8;outline-offset:-4px}
.chatinput textarea{max-height:50dvh}
#sidebar{position:fixed;left:0;top:0;bottom:0;width:var(--sidebar-w);height:100dvh;background:#16213a;border-right:1px solid #334155;display:flex;flex-direction:column;z-index:20}
#sidebar .menu{flex:1;min-height:0;overflow-y:auto;padding:8px 0}
#projectbox{padding:4px 8px 10px;border-bottom:1px solid #334155;margin-bottom:6px}
body.mode-open #projectbox{border-bottom-color:#d7dde3}
#projectbox .projhead{display:flex;align-items:center;justify-content:space-between;padding:6px 6px 8px;font-size:calc(13px * var(--magi-font-scale,1));font-weight:bold}
#projectadd{flex:none;width:28px;height:28px;padding:0;border-radius:6px;background:none;color:inherit;font-size:calc(18px * var(--magi-font-scale,1));line-height:1}
#projectadd:hover{background:#1e293b}
body.mode-open #projectadd:hover{background:#dde5ec}
#projectlist{display:flex;flex-direction:column;gap:2px}
#projectlist .proj{display:block;width:100%;background:none;color:inherit;text-align:left;padding:9px 10px;border-radius:6px;font-size:calc(14px * var(--magi-font-scale,1));overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#projectlist .proj:hover{background:#1e293b}
body.mode-open #projectlist .proj:hover{background:#dde5ec}
#projectlist .proj.sel{background:#2563eb;color:#fff}
#projectlist .projnone{padding:6px 10px;font-size:calc(13px * var(--magi-font-scale,1));opacity:.7}
#projectlist .projrow{display:flex;align-items:center}
#projectlist .projrow .proj{flex:1;min-width:0}
#projectlist .projdel{background:none;color:inherit;opacity:.55;padding:6px 8px;border-radius:6px;font-size:calc(13px * var(--magi-font-scale,1))}
#projectlist .projdel:hover{opacity:1;background:#7f1d1d;color:#fff}
#projectlist .projchats{margin:2px 0 6px 14px;padding-left:8px;border-left:1px solid #334155;display:flex;flex-direction:column;gap:1px}
body.mode-open #projectlist .projchats{border-left-color:#cbd5e1}
#projectlist .projchat{display:block;width:100%;background:none;color:inherit;opacity:.75;text-align:left;padding:5px 8px;border-radius:6px;font-size:calc(12px * var(--magi-font-scale,1));overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#projectlist .projchat:hover{background:#1e293b;opacity:1}
body.mode-open #projectlist .projchat:hover{background:#dde5ec}
#projectlist .projchat .run{color:#f59e0b}
#projectlist .runbadge{color:#f59e0b;font-size:calc(11px * var(--magi-font-scale,1))}
.chatitem.flash{outline:2px solid #f59e0b;outline-offset:2px;border-radius:8px}
#projectlist .treehead{display:flex;align-items:center;gap:4px;width:100%;background:none;color:inherit;opacity:.7;text-align:left;padding:8px 6px 4px;font-size:calc(12px * var(--magi-font-scale,1));font-weight:bold}
#projectlist .treehead:hover{opacity:1}
#projectlist .projpin{background:none;color:inherit;opacity:.45;padding:6px 4px;border-radius:6px;font-size:calc(14px * var(--magi-font-scale,1));line-height:1}
.projcopy{background:none;color:inherit;opacity:.45;padding:6px 4px;border-radius:6px;font-size:calc(14px * var(--magi-font-scale,1));line-height:1}
#projectlist .projpin:hover{opacity:1;background:#1e293b}
.projcopy:hover{opacity:1;background:#1e293b}
body.mode-open #projectlist .projpin:hover{background:#dde5ec}
.projcopy:hover{background:#dde5ec}
.projrename{background:none;color:inherit;opacity:.45;padding:6px 4px;border-radius:6px;font-size:calc(14px * var(--magi-font-scale,1));line-height:1}
.projrename:hover{opacity:1;background:#1e293b}
body.mode-open .projrename:hover{background:#dde5ec}
#projectlist .projpin.on{opacity:1;color:#f59e0b}
#projectlist .projfold{flex:none;background:none;color:inherit;opacity:.6;padding:6px 2px;border-radius:6px;font-size:calc(11px * var(--magi-font-scale,1));line-height:1}
#projectlist .projfold:hover{opacity:1}
#projectlist .projmember{background:none;color:inherit;opacity:.55;padding:6px 4px;border-radius:6px;font-size:calc(13px * var(--magi-font-scale,1));line-height:1}
#projectlist .projmember:hover{opacity:1;background:#1e293b}
body.mode-open #projectlist .projmember:hover{background:#dde5ec}
#projectlist .invitebadge{color:#f59e0b;font-size:calc(11px * var(--magi-font-scale,1));font-weight:bold}
/* personaAccent: persona hue x mode depth (project rows + chat hairline) */
:root{--pa-ai:#2c4a9e;--pa-ai-open:#3565d8;--pa-enji:#7e1f31;--pa-enji-open:#c62b47}
#projectlist .projrow.pa-ai{--pa:var(--pa-ai)}
body.mode-open #projectlist .projrow.pa-ai{--pa:var(--pa-ai-open)}
#projectlist .projrow.pa-enji{--pa:var(--pa-enji)}
#projectlist .projrow.pa-enji.pa-route-open{--pa:var(--pa-enji-open)}
#projectlist .projrow.pa-ai .proj,#projectlist .projrow.pa-enji .proj{box-shadow:inset 3px 0 0 var(--pa)}
#projectlist .pdot{display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--pa);margin-right:7px}
#projectlist .proj.sel .pdot{box-shadow:0 0 0 2px rgba(255,255,255,.45)}
body.chatpa-ai{--pa-current:var(--pa-ai)}
body.mode-open.chatpa-ai{--pa-current:var(--pa-ai-open)}
body.chatpa-enji{--pa-current:var(--pa-enji)}
body.chatpa-enji.chatpa-route-open{--pa-current:var(--pa-enji-open)}
.maincol{position:relative}
body.chatpa .maincol::before{content:"";position:absolute;top:-7px;left:2px;right:2px;height:2px;border-radius:2px;background:var(--pa-current);pointer-events:none}
#memberbackdrop{position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:42}
#members{position:fixed;left:12px;bottom:72px;z-index:43;width:min(480px,calc(100vw - 24px));max-height:80dvh;overflow:auto}
.memberrow{display:flex;gap:8px;align-items:center;padding:8px 0;border-bottom:1px solid #334155}
body.mode-open .memberrow{border-bottom-color:#d7dde3}
.memberrow .mname{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.memberrow .mstat{opacity:.75;font-size:calc(12px * var(--magi-font-scale,1))}
#memberinvite{display:flex;gap:8px;margin:12px 0}
#memberinvite input{flex:1;min-width:0}
@media (max-width:700px){#members{left:8px;right:8px;width:auto;bottom:8px;max-height:84dvh}}
#userbox{position:relative;padding:12px;border-top:1px solid #334155;display:flex;align-items:center;gap:4px}
#settingsbtn,#palettebtn{flex:none;width:36px;height:36px;padding:0;border-radius:6px;background:none;color:#e2e8f0;display:flex;align-items:center;justify-content:center}
#settingsbtn:hover,#palettebtn:hover{background:#1e293b}
#settingsbtn svg,#palettebtn svg{width:20px;height:20px;display:block}
#userbtn{flex:1;min-width:0;background:none;color:#e2e8f0;text-align:left;padding:8px;border-radius:6px;font-size:calc(14px * var(--magi-font-scale,1))}
#userbtn:hover{background:#1e293b}
#usermenu{position:absolute;left:12px;right:12px;bottom:calc(100% + 4px);background:#1e293b;border:1px solid #475569;border-radius:8px;padding:6px;box-shadow:0 8px 24px rgba(0,0,0,.45)}
#usermenu button{width:100%;background:none;color:#e2e8f0;text-align:left;padding:8px;border-radius:6px}
#usermenu button:hover{background:#334155}
@media(max-width:700px){:root{--sidebar-w:clamp(88px,24vw,120px)}main{padding:10px}.card{padding:12px}#quota{font-size:calc(12px * var(--magi-font-scale,1));gap:6px}header{gap:6px 10px}}
@media(max-width:480px){:root{--sidebar-w:72px}#userbtn{font-size:calc(12px * var(--magi-font-scale,1));word-break:break-all}header{padding:10px}header strong{font-size:calc(14px * var(--magi-font-scale,1))}}.card{background:#1e293b;border-radius:8px;padding:16px;margin-bottom:16px}
button{background:#2563eb;color:#fff;border:0;border-radius:6px;padding:8px 16px;cursor:pointer}button.sub{background:#475569}
input,textarea{width:100%;box-sizing:border-box;background:#0f172a;color:#e2e8f0;border:1px solid #475569;border-radius:6px;padding:8px;margin:6px 0}
table{width:100%;border-collapse:collapse;font-size:calc(13px * var(--magi-font-scale,1))}td,th{border-bottom:1px solid #334155;padding:6px;text-align:left;vertical-align:top}
pre{white-space:pre-wrap;word-break:break-word}.warn{color:#fbbf24}.err{color:#f87171}.ok{color:#4ade80}
#workers{display:flex;gap:4px;align-items:center;flex-wrap:wrap}
#telop{flex:1 1 0;min-width:0;height:20px;overflow:hidden;position:relative;font-size:calc(12px * var(--magi-font-scale,1));line-height:20px;white-space:nowrap;opacity:.92} /* telopTicker */
#telop_track{position:absolute;left:0;top:0;will-change:transform} /* telopTicker */
#telop_text{display:inline-block} /* telopTicker */
#modebtn{flex:none;padding:5px 12px;border-radius:999px;background:#334155;color:#cbd5e1;font-size:calc(12px * var(--magi-font-scale,1));border:1px solid #475569}
#modebtn.on{background:#2563eb;color:#fff;border-color:#2563eb}
.wdot{width:16px;height:16px;border-radius:2px;display:inline-flex;align-items:center;justify-content:center;font-size:calc(10px * var(--magi-font-scale,1));font-weight:bold;color:#0f172a;background:#64748b}
.wdot.idle{background:#22c55e}.wdot.running{background:#f97316}.wdot.down{background:#ef4444;color:#fff}
.wdot.local{box-sizing:border-box;border:2px solid #26374f} /* localWorkerBase: only the base (frame) differs from the Codex dots; the status colors above are shared unchanged */
.wlegend{font-size:calc(12px * var(--magi-font-scale,1));color:#94a3b8}
.tgroup{border:1px solid #38bdf8;border-radius:8px;padding:8px 12px;margin:8px 0}.tgroup .glabel{color:#7dd3fc;font-size:calc(12px * var(--magi-font-scale,1));margin-bottom:4px}.tgroup ul{margin:4px 0;padding-left:20px}
.chatinput{display:flex;align-items:center;gap:4px;background:#e8eaed;border-radius:999px;padding:6px 8px 6px 14px;box-shadow:0 1px 4px rgba(0,0,0,.35)}
.chatinput textarea{flex:1;min-width:0;width:auto;background:transparent;color:#202124;border:0;outline:none;margin:0;padding:8px 4px;resize:none;overflow-y:auto;max-height:50dvh;font-size:calc(16px * var(--magi-font-scale,1));line-height:1.4}
.iconbtn{flex:none;width:36px;height:36px;padding:0;border-radius:50%;background:transparent;color:#202124;display:flex;align-items:center;justify-content:center}
.iconbtn svg{width:22px;height:22px;display:block}
.iconbtn:hover{background:rgba(0,0,0,.08)}
#micbtn.recording{background:#dc2626;color:#fff;animation:micpulse 1.2s ease-in-out infinite}
#micbtn.recording:hover{background:#b91c1c}
#micbtn.unsupported{opacity:.35}
@keyframes micpulse{0%,100%{box-shadow:0 0 0 0 rgba(220,38,38,.55)}50%{box-shadow:0 0 0 8px rgba(220,38,38,0)}}
#voicestatus{display:none;margin-bottom:8px;font-size:calc(13px * var(--magi-font-scale,1));color:#fca5a5}
#voicestatus.show{display:block}
#voicestatus.info{color:#94a3b8}
#sendbtn{flex:none;width:36px;height:36px;padding:0;border-radius:50%;background:#9aa0a6;color:#202124;display:flex;align-items:center;justify-content:center}
#sendbtn svg{width:18px;height:18px;display:block}
#translang{flex:none;max-width:6.5em;background:transparent;border:0;outline:none;color:#202124;font-size:calc(14px * var(--magi-font-scale,1));padding:6px 0;cursor:pointer}
#sendbtn:hover{background:#80868b}
.chathistory{flex:1;min-height:0;max-height:none;overflow-y:auto;background:transparent;border:0;box-shadow:none;padding:4px}
.statuscard{flex:none;max-height:30dvh;overflow-y:auto}
#settings{position:fixed;left:12px;bottom:72px;z-index:60;width:min(560px,calc(100vw - 24px));max-height:min(85dvh,820px);overflow-y:auto;margin:0;padding:24px;box-shadow:0 12px 32px rgba(0,0,0,.5);border:1px solid #475569;font-size:calc(16px * var(--magi-font-scale,1));line-height:1.5}
#settings .closebtn{position:absolute;top:8px;right:8px;width:40px;height:40px;padding:0;background:none;color:inherit;font-size:calc(22px * var(--magi-font-scale,1));line-height:1;border-radius:6px}
body.mode-open #settings{border-color:#cbd5e1;box-shadow:0 12px 32px rgba(15,23,42,.25)}
#settingsbackdrop{position:fixed;inset:0;z-index:55;background:rgba(0,0,0,.35)}
#settings label{display:block;margin:12px 0}
#settings select,#settings input{margin-left:8px}
#settings .setcat{display:flex;width:100%;background:none;color:inherit;text-align:left;padding:16px 12px;border-radius:8px;font-size:calc(17px * var(--magi-font-scale,1));justify-content:space-between;align-items:center}
#settings .setcat:hover{background:#334155}
#settings .setscope{font-size:calc(12px * var(--magi-font-scale,1));opacity:.65;margin-left:8px;white-space:nowrap}
#settings-scope{font-size:calc(13px * var(--magi-font-scale,1));opacity:.75;padding:2px 12px 10px}
#settings .setcat .catlabel{display:flex;align-items:center;gap:12px}
#settings .setcat .caticon{flex:none;width:24px;height:24px;display:inline-flex;align-items:center;justify-content:center;opacity:.9}
#settings .setcat .caticon svg{width:22px;height:22px;display:block}
body.mode-open #settings .setcat:hover{background:#eef2f5}
#settings .setback{background:none;color:inherit;padding:8px 10px 8px 0;font-size:calc(17px * var(--magi-font-scale,1));display:flex;align-items:center;gap:4px}
#settings .setpane h4{margin:6px 0 10px;font-size:calc(17px * var(--magi-font-scale,1));font-weight:bold}
#settings .setfoot{position:sticky;bottom:-24px;margin:18px -24px -24px;padding:14px 24px;background:inherit;border-top:1px solid #475569;z-index:2}body.mode-open #settings .setfoot{border-top-color:#cbd5e1}
#settings .tplrow{display:flex;width:100%;background:none;color:inherit;text-align:left;padding:14px 12px;border-radius:8px;font-size:calc(16px * var(--magi-font-scale,1));justify-content:space-between;align-items:center;gap:10px}
#settings .tplrow:hover{background:#334155}
body.mode-open #settings .tplrow:hover{background:#eef2f5}
#settings .tplrow.sel{outline:2px solid #2563eb}
#settings .tpldel{flex:none;padding:2px 8px}
#settings .facegrid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin:12px 0}
#settings .facecard{background:none;color:inherit;padding:4px;border-radius:8px;border:2px solid transparent;display:flex;flex-direction:column;align-items:center;gap:4px;font-size:calc(13px * var(--magi-font-scale,1));line-height:1.3}
#settings .facecard img{width:100%;aspect-ratio:1;object-fit:cover;border-radius:6px;display:block}
#settings .facecard .noface{width:100%;aspect-ratio:1;border-radius:6px;background:#334155;color:#e2e8f0;display:flex;align-items:center;justify-content:center;font-size:calc(22px * var(--magi-font-scale,1))}
body.mode-open #settings .facecard .noface{background:#e2e8f0;color:#334155}
#settings .facecard.sel{border-color:#2563eb}
#settings .facecard:hover{background:#334155}
#settings .extrow{display:flex;align-items:center;gap:12px;padding:14px 12px;border-radius:8px}
#settings .extrow:hover{background:#334155}
body.mode-open #settings .extrow:hover{background:#eef2f5}
#settings .exticon{flex:none;width:44px;height:44px;border-radius:10px;display:flex;align-items:center;justify-content:center;background:#0f172a;color:#e2e8f0;border:1px solid #475569}
body.mode-open #settings .exticon{background:#fff;color:#1f2937;border-color:#cbd5e1}
#settings .exticon svg{width:24px;height:24px;display:block}
#settings .extmain{flex:1;min-width:0}
#settings .extname{font-size:calc(16px * var(--magi-font-scale,1))}
#settings .extstatus{font-size:calc(13px * var(--magi-font-scale,1));opacity:.75;display:flex;align-items:center;gap:6px}
#settings .extdot{width:9px;height:9px;border-radius:50%;background:#64748b;display:inline-block}
#settings .extdot.on{background:#22c55e}
#settings .extbtn{flex:none;padding:8px 12px}
#settings .extbtn:disabled{opacity:.4;cursor:default}
body.mode-open #settings .facecard:hover{background:#eef2f5}

#settings input[type=text],#settings input[type=number]{max-width:240px}
#settings select,#settings input,#settings textarea,#settings button{font-size:calc(16px * var(--magi-font-scale,1))}
#settings textarea{width:min(460px,85vw);margin-left:8px;vertical-align:top}
.chatcompose{flex:none;margin-bottom:0}
.chatinput{width:100%}
.chatcompose{border-top:2px solid #334155;position:relative}
#plusmenu{position:absolute;left:16px;bottom:calc(100% - 8px);background:#1e293b;border:1px solid #475569;border-radius:10px;padding:6px;box-shadow:0 8px 24px rgba(0,0,0,.45);z-index:30;min-width:220px}
#plusmenu button{display:flex;width:100%;background:none;color:#e2e8f0;text-align:left;padding:10px;border-radius:6px;font-size:calc(14px * var(--magi-font-scale,1))}
#plusmenu button:hover{background:#334155}
#attachments{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px}
#attachments:empty{display:none}
.attchip{display:inline-flex;gap:6px;align-items:center;background:#334155;color:#e2e8f0;border-radius:999px;padding:4px 6px 4px 12px;font-size:calc(13px * var(--magi-font-scale,1));max-width:100%}
.attchip span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.attchip button{background:none;color:#e2e8f0;padding:2px 6px;border-radius:50%}
.card.chathistory{background:transparent!important;border:0!important;box-shadow:none!important}
#chatlog{background:transparent;border:0;box-shadow:none;width:100%;max-width:100%;min-width:0;overflow-x:hidden}
.chatitem{display:flex;flex-direction:column;gap:8px;margin:0 0 16px;background:transparent;border:0;box-shadow:none;width:100%;max-width:100%;min-width:0}
.chatitem:last-child{margin-bottom:0}
.msg{width:fit-content;min-width:0;box-sizing:border-box;border:1px solid #a8a8a8;border-radius:12px;padding:10px 14px;box-shadow:none;overflow-wrap:anywhere;word-break:break-word}
.msg p,.msg pre{margin:0;background:transparent!important;border:0!important;box-shadow:none!important;color:inherit;padding:0;max-width:100%;min-width:0;white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word}
.msg-human{align-self:flex-end;max-width:min(85%,640px);background:#c4c4c4!important;border-color:#a8a8a8;color:#202124}
.msg-ai{align-self:flex-start;max-width:min(92%,720px);background:#dcdcdc!important;border-color:#b5b5b5;color:#202124}
.chathistory{overflow-x:hidden}
.maincol,main,#app{min-width:0;max-width:100%}
html,body{overflow-x:hidden}
.chatitem .err{margin:0}
.msg .md{max-width:100%;min-width:0}
.msg .md>:first-child{margin-top:0}.msg .md>:last-child{margin-bottom:0}
.msg .md p{margin:0 0 8px;white-space:normal}
.msg .md h3,.msg .md h4,.msg .md h5,.msg .md h6{margin:10px 0 6px;line-height:1.35}
.msg .md h3{font-size:1.18em}.msg .md h4{font-size:1.08em}.msg .md h5,.msg .md h6{font-size:1em}
.msg .md ul,.msg .md ol{margin:0 0 8px;padding-left:1.5em}
.msg .md li{margin:2px 0}
.msg .md code{background:rgba(0,0,0,.08);border-radius:4px;padding:.08em .35em;font-family:ui-monospace,Menlo,Consolas,"Courier New",monospace;font-size:.92em}
.msg .md pre{background:rgba(0,0,0,.07)!important;border:1px solid rgba(0,0,0,.14)!important;border-radius:8px;padding:8px 10px;margin:0 0 8px;overflow-x:auto;white-space:pre}
.msg .md pre code{background:transparent;padding:0}
.msg .md blockquote{margin:0 0 8px;padding:2px 10px;border-left:3px solid rgba(0,0,0,.3)}
.msg .md hr{border:0;border-top:1px solid rgba(0,0,0,.25);margin:10px 0}
.msg .md table{border-collapse:collapse;margin:0 0 8px;max-width:100%;display:block;overflow-x:auto}
.msg .md th,.msg .md td{border:1px solid rgba(0,0,0,.25);padding:4px 8px;text-align:left;vertical-align:top}
.msg .md th{background:rgba(0,0,0,.06)}
.msg .md a{color:#1d4ed8;text-decoration:underline}
.chatimg{display:block;max-width:min(640px,100%);height:auto;border-radius:8px;margin:8px 0;cursor:pointer}
#assetbackdrop{position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:40}#assets{position:fixed;left:12px;bottom:72px;z-index:41;max-width:min(640px,92vw);max-height:80dvh;overflow:auto}.assetrow{display:flex;gap:10px;align-items:center;padding:8px 0;border-bottom:1px solid #334155}.assetrow img{width:96px;height:64px;object-fit:cover;border-radius:6px}.assetrow input{flex:1;min-width:80px}#assetdrop{border:2px dashed #475569;border-radius:8px;padding:14px;text-align:center;margin:6px 0 10px;cursor:pointer}#assetdrop.over{border-color:#38bdf8;background:rgba(56,189,248,.12)}
#imgmenu{position:fixed;background:#1e293b;border:1px solid #475569;border-radius:10px;padding:6px;box-shadow:0 8px 24px rgba(0,0,0,.5);z-index:50;min-width:200px}
#imgmenu button{display:flex;width:100%;background:none;color:#e2e8f0;text-align:left;padding:10px;border-radius:6px;font-size:calc(14px * var(--magi-font-scale,1))}
#imgmenu button:hover{background:#334155}

/* brightness per mode (localStorage magiBrightnessOpen/magiBrightnessLocal, 50-150%) */
header,main,#sidebar,#imgmenu,#assets,#members,#asseteditor,#genhist,#scheduler{filter:brightness(var(--magi-brightness,1))}
.assetrow{flex-wrap:wrap}
#settings input[type=range]{width:min(440px,70vw);vertical-align:middle;accent-color:#2563eb;background:transparent;border:0;padding:0}
#set_brightness_val{display:inline-block;min-width:3.5em;text-align:right;font-variant-numeric:tabular-nums}
/* mode theme: open=light / local=dark */
body,header,#sidebar,#console,.card,#usermenu,#plusmenu,#imgmenu,input,textarea,select,button{transition:background-color .2s,color .2s,border-color .2s}
body.mode-open{background:#f4f6f8;color:#1f2937}
body.mode-open header{background:#ffffff;border-bottom:1px solid #d7dde3}
body.mode-open #sidebar{background:#eef2f5;border-right-color:#d7dde3}
body.mode-open #userbox{border-top-color:#d7dde3}
body.mode-open #settingsbtn,body.mode-open #palettebtn,body.mode-open #userbtn{color:#1f2937}
body.mode-open #settingsbtn:hover,body.mode-open #palettebtn:hover,body.mode-open #userbtn:hover{background:#dde5ec}
body.mode-open #usermenu,body.mode-open #plusmenu,body.mode-open #imgmenu{background:#ffffff;border-color:#cbd5e1;box-shadow:0 8px 24px rgba(15,23,42,.18)}
body.mode-open #usermenu button,body.mode-open #plusmenu button,body.mode-open #imgmenu button{color:#1f2937}
body.mode-open #usermenu button:hover,body.mode-open #plusmenu button:hover,body.mode-open #imgmenu button:hover{background:#eef2f5}
body.mode-open .card{background:#ffffff}
body.mode-open #console{background:#ffffff;border-color:#d7dde3}
body.mode-open #console h3{color:#0369a1}
body.mode-open #consolelog{color:#334155}
body.mode-open #consolelog .t{color:#94a3b8}
body.mode-open input,body.mode-open textarea,body.mode-open select{background:#ffffff;color:#1f2937;border-color:#cbd5e1}
body.mode-open td,body.mode-open th{border-bottom-color:#e2e8f0}
body.mode-open #quota .bar,body.mode-open #claudequota .bar{background:#dbe3ea}
body.mode-open .wlegend{color:#64748b}
body.mode-open .tgroup{border-color:#0284c7}
body.mode-open .tgroup .glabel{color:#0369a1}
body.mode-open .chatcompose{border-top-color:#d7dde3}
body.mode-open .chatinput{background:#e8eaed;box-shadow:0 1px 4px rgba(15,23,42,.18)}
body.mode-open .attchip{background:#e2e8f0;color:#1f2937}
body.mode-open .attchip button{color:#1f2937}
body.mode-open .msg-ai{background:#e8e8e8!important;border-color:#c9c9c9;color:#202124}
body.mode-open .msg-human{background:#cfcfcf!important;border-color:#b3b3b3;color:#202124}
body.mode-open #modebtn{background:#ffffff;color:#1f2937;border-color:#94a3b8}
body.mode-open #modebtn.on{background:#2563eb;color:#ffffff;border-color:#2563eb}
body.mode-open #voicestatus.info{color:#64748b}
body.mode-local{background:#0f172a;color:#e2e8f0}
body.mode-local header{background:#1e293b}
body.mode-local #sidebar{background:#16213a;border-right-color:#334155}
body.mode-local #console{background:#0b1220;border-color:#334155}
body.mode-local .card{background:#1e293b}
/* iPad layout fix: sidebar must push content, not overlay it (701-900px portrait); overlay drawer only <=700px. Placed last so it wins over the base #sidebar rule. */
@media(min-width:701px) and (max-width:900px){:root{--sidebar-w:200px}body.authed header,body.authed main{margin-left:var(--sidebar-w);width:calc(100% - var(--sidebar-w))}#sidebar{width:var(--sidebar-w);box-shadow:none}header{gap:6px 8px;padding:10px 12px}#quota .bar,#claudequota .bar{width:40px}}
@media(max-width:700px){#sidebar{width:min(300px,86vw)}}
@media(min-width:901px) and (max-width:1180px){#console{width:clamp(220px,24vw,280px)}header{gap:6px 10px}#quota .bar,#claudequota .bar{width:56px}}
/* Portrait skin (phone/tablet): compact header, full-width bubbles, bottom-sheet settings, safe-area input. */
@media(orientation:portrait) and (max-width:900px){
 header{padding:8px 10px;gap:6px 8px}
 #quota .bar,#claudequota .bar{display:none}
 #quota,#claudequota{gap:6px}
 .wdot{width:14px;height:14px}
 main{padding:10px}
 .msg-ai{max-width:96%}
 .msg-human{max-width:92%}
 .chatimg{max-width:100%}
 #console{max-height:24dvh;margin-bottom:10px}
 #settings{left:8px;right:8px;width:auto;bottom:8px;max-height:88dvh;padding:18px}
 #assets{left:8px;right:8px;bottom:8px;max-width:none;max-height:84dvh}
 .chatcompose{padding-bottom:env(safe-area-inset-bottom)}
 .chatinput{padding:5px 6px 5px 10px}
}
@media(orientation:portrait) and (max-width:700px){
 #sidebar{width:min(320px,86vw);z-index:45;box-shadow:8px 0 24px rgba(0,0,0,.35)}
 #modebtn{padding:5px 8px}
 .panelbtn{width:44px;height:44px}
 #workers{gap:3px}
}

/* Panel drag resize (left sidebar / right console): grab the inner edge to change width. */
#console{position:relative}
@media(min-width:901px){#console{width:var(--console-w,clamp(260px,28vw,420px))}}
@media(min-width:901px) and (max-width:1180px){#console{width:var(--console-w,clamp(220px,24vw,280px))}}
.panelresize{position:absolute;top:0;bottom:0;width:12px;cursor:ew-resize;touch-action:none;z-index:60;background:transparent}
.panelresize::before{content:"";position:absolute;top:0;bottom:0;left:50%;width:3px;transform:translateX(-50%);background:transparent;border-radius:999px}
.panelresize:hover::before,.panelresize:focus-visible::before,body.resizing-panels .panelresize::before{background:#38bdf8}
.panelresize:focus-visible{outline:none}
#leftresize{right:-10px}
#rightresize{left:-10px}
#sidebar{container-type:inline-size}
#userbtn{overflow:hidden}
#appversion{display:inline-block;max-width:100%;overflow:hidden;text-overflow:ellipsis;vertical-align:bottom}
@container (max-width:270px){#userbox{flex-wrap:wrap}#userbtn{order:3;flex:1 1 100%}#appversion{font-size:calc(10px * var(--magi-font-scale,1))}}
body.resizing-panels{cursor:ew-resize!important;user-select:none!important}
body.resizing-panels *{cursor:ew-resize!important;user-select:none!important}
@media(max-width:900px){#rightresize{display:none}}
@media(max-width:700px){#leftresize{display:none}}

/* ===== Commercial polish layer (2026-12-14): design tokens, depth, motion ===== */
:root{
 --r-sm:8px;--r-md:12px;--r-lg:16px;--r-xl:20px;
 --ease:cubic-bezier(.22,.61,.36,1);
 --shadow-sm:0 1px 2px rgba(2,6,23,.18),0 1px 6px rgba(2,6,23,.10);
 --shadow-md:0 4px 14px rgba(2,6,23,.22),0 2px 4px rgba(2,6,23,.14);
 --shadow-lg:0 18px 48px rgba(2,6,23,.42),0 4px 14px rgba(2,6,23,.22);
 --accent:#2563eb;--accent2:#38bdf8;
}
html{-webkit-text-size-adjust:100%}
body{-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale;text-rendering:optimizeLegibility;letter-spacing:.01em;line-height:1.55}
::selection{background:rgba(56,189,248,.38);color:inherit}
/* scrollbars */
*{scrollbar-width:thin;scrollbar-color:rgba(100,116,139,.55) transparent}
*::-webkit-scrollbar{width:9px;height:9px}
*::-webkit-scrollbar-track{background:transparent}
*::-webkit-scrollbar-thumb{background:rgba(100,116,139,.45);border-radius:999px;border:2px solid transparent;background-clip:padding-box}
*::-webkit-scrollbar-thumb:hover{background:rgba(100,116,139,.75);background-clip:padding-box}
body.mode-open{scrollbar-color:rgba(100,116,139,.5) transparent}
/* focus */
button:focus-visible,input:focus-visible,textarea:focus-visible,select:focus-visible,[tabindex]:focus-visible{outline:none;box-shadow:0 0 0 2px rgba(56,189,248,.9),0 0 0 5px rgba(56,189,248,.28)}
button{transition:background-color .18s var(--ease),color .18s var(--ease),border-color .18s var(--ease),box-shadow .18s var(--ease),transform .12s var(--ease),opacity .18s var(--ease)}
button:active{transform:translateY(1px)}
button:disabled{opacity:.45;cursor:not-allowed;transform:none!important;box-shadow:none!important}
/* header */
header{border-bottom:1px solid rgba(148,163,184,.16);box-shadow:0 1px 10px rgba(2,6,23,.18);position:relative;z-index:15}
body.mode-open header{box-shadow:0 1px 8px rgba(15,23,42,.07)}
header strong{letter-spacing:.04em;font-weight:700}
#quota,#claudequota{font-variant-numeric:tabular-nums;font-weight:600}
#quota .bar,#claudequota .bar{height:7px;border-radius:999px;box-shadow:inset 0 1px 2px rgba(2,6,23,.35)}
#quota .bar>i{background:linear-gradient(90deg,#0284c7,#38bdf8);border-radius:999px;transition:width .6s var(--ease)}
#claudequota .bar>i{background:linear-gradient(90deg,#ea580c,#f59e0b);border-radius:999px;transition:width .6s var(--ease)}
#appversion{font-variant-numeric:tabular-nums;letter-spacing:.02em}
/* worker indicators */
.wdot{width:17px;height:17px;border-radius:5px;box-shadow:inset 0 1px 0 rgba(255,255,255,.35),0 1px 3px rgba(2,6,23,.35);transition:background-color .25s var(--ease),transform .15s var(--ease)}
.wdot:hover{transform:translateY(-1px)}
.wdot.idle{background:linear-gradient(180deg,#4ade80,#22c55e)}
.wdot.running{background:linear-gradient(180deg,#fb923c,#f97316);animation:wdotpulse 1.4s ease-in-out infinite}
.wdot.down{background:linear-gradient(180deg,#f87171,#ef4444)}
.wdot.local{box-sizing:border-box;border:3px solid #26374f} /* localWorkerBase: base only; idle/running/down gradients stay the shared ones */
@keyframes wdotpulse{0%,100%{box-shadow:inset 0 1px 0 rgba(255,255,255,.35),0 0 0 0 rgba(249,115,22,.45)}50%{box-shadow:inset 0 1px 0 rgba(255,255,255,.35),0 0 0 5px rgba(249,115,22,0)}}
#modebtn{box-shadow:var(--shadow-sm);font-weight:600;letter-spacing:.03em}
#modebtn:hover{border-color:#38bdf8}
#modebtn.on{background:linear-gradient(180deg,#3b82f6,#2563eb);box-shadow:0 2px 8px rgba(37,99,235,.45)}
.panelbtn{border-radius:10px}
.panelbtn:hover{box-shadow:inset 0 0 0 1px rgba(148,163,184,.25)}
/* sidebar */
#sidebar{background:linear-gradient(180deg,#182540,#131e33);box-shadow:inset -1px 0 0 rgba(148,163,184,.10)}
body.mode-open #sidebar{background:linear-gradient(180deg,#f2f5f8,#e9eef3)}
#sidebar .menu{padding:10px 8px}
#projectbox{padding:2px 2px 12px}
#projectbox .projhead{letter-spacing:.06em;text-transform:none;opacity:.92;padding:6px 8px 8px}
#projectadd{border-radius:8px}
#projectadd:hover{box-shadow:inset 0 0 0 1px rgba(148,163,184,.3)}
#projectlist{gap:3px}
#projectlist .proj{border-radius:10px;padding:9px 11px;font-weight:500}
#projectlist .projicon{display:inline-flex;vertical-align:-4px;margin-right:6px;opacity:.92}
#projectlist .projicon svg{width:18px;height:18px;display:block}
#projectlist .proj.sel{background:linear-gradient(180deg,#3b82f6,#2563eb);box-shadow:0 3px 10px rgba(37,99,235,.40),inset 0 1px 0 rgba(255,255,255,.22);font-weight:700}
#projectlist .projchat{border-radius:8px;padding:6px 9px}
#projectlist .projchats{border-left-width:2px;border-radius:2px;margin-left:16px}
#projectlist .treehead{letter-spacing:.08em}
#projectlist .projpin,#projectlist .projdel,#projectlist .projfold{border-radius:8px}
#userbox{padding:10px 12px;gap:6px}
#settingsbtn,#palettebtn{border-radius:10px}
#settingsbtn:hover,#palettebtn:hover{box-shadow:inset 0 0 0 1px rgba(148,163,184,.3)}
#userbtn{border-radius:10px;font-weight:600}
#usermenu{border-radius:14px;padding:6px;box-shadow:var(--shadow-lg)}
#usermenu button{border-radius:9px;padding:9px 10px}
/* cards / console */
.card{border-radius:var(--r-lg);border:1px solid rgba(148,163,184,.14);box-shadow:var(--shadow-sm);padding:18px}
body.mode-open .card{border-color:#e2e8f0;box-shadow:0 1px 3px rgba(15,23,42,.06),0 6px 18px rgba(15,23,42,.05)}
#login{border-radius:var(--r-xl);padding:28px;box-shadow:var(--shadow-lg)}
#console{border-radius:var(--r-lg);padding:14px 16px;box-shadow:inset 0 1px 0 rgba(148,163,184,.08),var(--shadow-sm)}
#console h3{letter-spacing:.08em;font-weight:700;text-transform:uppercase}
#consolelog{line-height:1.7}
.tgroup{border-radius:var(--r-md);box-shadow:var(--shadow-sm)}
/* primary / secondary buttons */
button:not(.sub){border-radius:10px}
main button,header button,#settings button,#assets button{font-weight:600}
button.sub{background:linear-gradient(180deg,#64748b,#475569);box-shadow:var(--shadow-sm)}
button.sub:hover{background:linear-gradient(180deg,#70839b,#52647a)}
/* form controls */
input,textarea,select{border-radius:10px;padding:9px 12px;transition:border-color .18s var(--ease),box-shadow .18s var(--ease),background-color .18s var(--ease)}
input:hover,textarea:hover,select:hover{border-color:#64748b}
input:focus,textarea:focus,select:focus{outline:none;border-color:#38bdf8;box-shadow:0 0 0 3px rgba(56,189,248,.28)}
select{cursor:pointer}
input[type=checkbox],input[type=radio]{accent-color:var(--accent);width:auto;box-shadow:none!important}
input[type=range]{accent-color:var(--accent)}
label{line-height:1.5}
/* chat */
.chathistory{padding:6px 4px}
.chatitem{gap:10px;margin-bottom:18px}
.msg{border-radius:18px;padding:12px 16px;line-height:1.68;box-shadow:0 2px 8px rgba(2,6,23,.14),inset 0 1px 0 rgba(255,255,255,.5)}
.msg-ai{background:linear-gradient(180deg,#e4e4e4,#d8d8d8)!important;border-color:#bcbcbc;border-bottom-left-radius:6px}
.msg-human{background:linear-gradient(180deg,#cdcdcd,#bebebe)!important;border-color:#a3a3a3;border-bottom-right-radius:6px}
body.mode-open .msg-ai{background:linear-gradient(180deg,#efefef,#e3e3e3)!important;border-color:#c9c9c9}
body.mode-open .msg-human{background:linear-gradient(180deg,#d6d6d6,#c6c6c6)!important;border-color:#ababab}
.chatimg{border-radius:14px;border:1px solid rgba(100,116,139,.35);box-shadow:var(--shadow-md);transition:transform .18s var(--ease),box-shadow .18s var(--ease)}
.chatimg:hover{transform:translateY(-1px);box-shadow:var(--shadow-lg)}
.chatcompose{border-top:1px solid rgba(148,163,184,.22);padding-top:10px}
body.mode-open .chatcompose{border-top-color:#dbe3ea}
.chatinput{background:linear-gradient(180deg,#ffffff,#eef0f2);border:1px solid rgba(100,116,139,.28);box-shadow:0 6px 22px rgba(2,6,23,.22),inset 0 1px 0 #fff;padding:7px 8px 7px 16px;transition:box-shadow .2s var(--ease),border-color .2s var(--ease)}
.chatinput:focus-within{border-color:rgba(56,189,248,.75);box-shadow:0 8px 28px rgba(2,6,23,.26),0 0 0 3px rgba(56,189,248,.30)}
body.dragover .chatcompose{outline:none}
body.dragover .chatinput{border-color:#38bdf8;box-shadow:0 0 0 3px rgba(56,189,248,.45),0 8px 28px rgba(2,6,23,.26)}
.iconbtn{transition:background-color .16s var(--ease),transform .12s var(--ease)}
.iconbtn:hover{transform:scale(1.06)}
#sendbtn{background:linear-gradient(180deg,#3b82f6,#2563eb);color:#fff;box-shadow:0 3px 10px rgba(37,99,235,.45)}
#sendbtn:hover{background:linear-gradient(180deg,#4c8dff,#2f6bf0);transform:scale(1.06)}
/* iPad touch send fix: keep the arrow tappable while the software keyboard is open. */
.chatcompose{z-index:5}
#sendbtn{position:relative;z-index:2;touch-action:manipulation;-webkit-tap-highlight-color:transparent;user-select:none;-webkit-user-select:none}
#sendbtn svg{pointer-events:none}
@media(pointer:coarse){#sendbtn,.chatinput .iconbtn{width:44px;height:44px}.chatinput{gap:2px}#sendbtn:hover{transform:none}}
#chatresize::before{width:64px;height:5px;transition:background-color .16s var(--ease),width .16s var(--ease)}
#chatresize:hover::before{width:84px}
.attchip{box-shadow:var(--shadow-sm);padding:5px 7px 5px 13px;font-weight:500}
/* menus */
#plusmenu,#imgmenu{border-radius:14px;padding:6px;box-shadow:var(--shadow-lg)}
#plusmenu button,#imgmenu button{border-radius:9px;padding:10px 12px;font-weight:500}
/* settings */
#settingsbackdrop,#assetbackdrop{background:rgba(2,6,23,.48);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px)}
#settings{border-radius:var(--r-xl);box-shadow:var(--shadow-lg);padding:26px}
#settings .closebtn{border-radius:10px}
#settings .closebtn:hover{background:rgba(100,116,139,.22)}
#settings .setcat{border-radius:12px;padding:15px 14px;font-weight:600}
#settings .setcat .caticon{width:38px;height:38px;border-radius:11px;background:rgba(56,189,248,.14);color:#38bdf8;box-shadow:inset 0 0 0 1px rgba(56,189,248,.22)}
body.mode-open #settings .setcat .caticon{background:#e0f2fe;color:#0284c7;box-shadow:inset 0 0 0 1px #bae6fd}
#settings .setscope{background:rgba(100,116,139,.18);border-radius:999px;padding:2px 9px;opacity:.9;font-weight:600}
#settings .setpane h4{letter-spacing:.03em}
#settings .setback{border-radius:10px;padding:8px 12px 8px 6px;font-weight:600}
#settings .setback:hover{background:rgba(100,116,139,.18)}
#settings .setfoot{padding:16px 26px;box-shadow:0 -8px 20px rgba(2,6,23,.10)}
#settings .tplrow{border-radius:12px;font-weight:500}
#settings .tplrow.sel{outline:none;box-shadow:inset 0 0 0 2px var(--accent);background:rgba(37,99,235,.12)}
#settings .facecard{border-radius:14px;padding:6px}
#settings .facecard img,#settings .facecard .noface{border-radius:10px;box-shadow:var(--shadow-sm)}
#settings .facecard.sel{border-color:transparent;box-shadow:inset 0 0 0 2px var(--accent),var(--shadow-sm);background:rgba(37,99,235,.10)}
#settings .extrow{border-radius:12px}
#settings .exticon{border-radius:12px;box-shadow:var(--shadow-sm)}
#settings .extdot{box-shadow:0 0 0 3px rgba(100,116,139,.18)}
#settings .extdot.on{box-shadow:0 0 0 3px rgba(34,197,94,.22)}
/* assets */
#assets{border-radius:var(--r-xl);box-shadow:var(--shadow-lg);padding:22px}
.assetrow{padding:10px 4px;border-radius:10px}
.assetrow img{border-radius:10px;box-shadow:var(--shadow-sm)}
#assetdrop{border-radius:14px;padding:20px;background:rgba(56,189,248,.05);transition:border-color .18s var(--ease),background-color .18s var(--ease)}
#assetdrop:hover{border-color:#38bdf8;background:rgba(56,189,248,.10)}
/* tables */
td,th{padding:8px 8px}
th{letter-spacing:.04em;font-weight:700}
/* panel resize affordance */
.panelresize::before{transition:background-color .16s var(--ease),width .16s var(--ease)}
.panelresize:hover::before{width:4px}
@media(prefers-reduced-motion:reduce){*,*::before,*::after{animation-duration:.01ms!important;animation-iteration-count:1!important;transition-duration:.01ms!important}}

/* ===== Fabric themes (2026-12-14): light=linen / dark=velvet ===== */
/* --- Light (open): linen --- */
body.mode-open{background:#faf0e6;color:var(--magi-font-color,#3d3428)}
body.mode-open header{background:linear-gradient(180deg,#fffaf1,#fdf3e3);border-bottom-color:#e7d9c0;box-shadow:0 1px 10px rgba(120,90,40,.10)}
body.mode-open #sidebar{background:linear-gradient(180deg,#f8edda,#f2e5cd);border-right-color:#e2d2b2}
body.mode-open #projectbox{border-bottom-color:#e2d2b2}
body.mode-open #projectlist .proj:hover,body.mode-open #projectlist .projchat:hover,body.mode-open #projectlist .projpin:hover,body.mode-open #projectadd:hover{background:#efe0c4}
body.mode-open #projectlist .projchats{border-left-color:#dcc9a4}
body.mode-open #userbox{border-top-color:#e2d2b2}
body.mode-open #settingsbtn,body.mode-open #palettebtn,body.mode-open #userbtn{color:#3d3428}
body.mode-open #settingsbtn:hover,body.mode-open #palettebtn:hover,body.mode-open #userbtn:hover{background:#efe0c4}
body.mode-open .card{background:#fffdf7;border-color:#eadfc8;box-shadow:0 1px 3px rgba(120,90,40,.08),0 8px 22px rgba(120,90,40,.07)}
body.mode-open #console{background:#fffaf0;border-color:#e7d9c0}
body.mode-open #consolelog{color:#4a3f30}
body.mode-open #consolelog .t{color:#a08c6d}
body.mode-open input,body.mode-open textarea,body.mode-open select{background:#fffdf7;color:#3d3428;border-color:#dcc9a4}
body.mode-open input:hover,body.mode-open textarea:hover,body.mode-open select:hover{border-color:#c4ab7d}
body.mode-open #usermenu,body.mode-open #plusmenu,body.mode-open #imgmenu{background:#fffdf7;border-color:#e2d2b2;box-shadow:0 16px 40px rgba(90,65,25,.22)}
body.mode-open #usermenu button,body.mode-open #plusmenu button,body.mode-open #imgmenu button{color:#3d3428}
body.mode-open #usermenu button:hover,body.mode-open #plusmenu button:hover,body.mode-open #imgmenu button:hover{background:#f6ead2}
body.mode-open #settings{border-color:#e2d2b2;box-shadow:0 20px 52px rgba(90,65,25,.28)}
body.mode-open #settings .setcat:hover,body.mode-open #settings .tplrow:hover,body.mode-open #settings .extrow:hover,body.mode-open #settings .facecard:hover{background:#f6ead2}
body.mode-open #settings .setfoot{border-top-color:#e2d2b2}
body.mode-open #settings .facecard .noface{background:#efe0c4;color:#6b5a3e}
body.mode-open #settings .exticon{background:#fffdf7;color:#4a3f30;border-color:#e2d2b2}
body.mode-open .chatcompose{border-top-color:#e7d9c0}
body.mode-open .chatinput{background:linear-gradient(180deg,#fffefb,#fdf6e9);border-color:#dcc9a4;box-shadow:0 6px 22px rgba(120,90,40,.16),inset 0 1px 0 #fff}
body.mode-open .attchip{background:#efe0c4;color:#3d3428}
body.mode-open .attchip button{color:#3d3428}
body.mode-open #quota .bar,body.mode-open #claudequota .bar{background:#e9dcbf}
body.mode-open #modebtn{background:#fffdf7;color:#3d3428;border-color:#cbb586}
body.mode-open td,body.mode-open th{border-bottom-color:#eadfc8}
body.mode-open .assetrow{border-bottom-color:#eadfc8}
/* --- Dark (local): velvet --- */
body.mode-local{background:radial-gradient(120% 90% at 50% 0%,#1d1830 0%,#14101f 55%,#0e0b16 100%);color:#ece7f5}
body.mode-local header{background:linear-gradient(180deg,#241d3a,#1b1530);border-bottom-color:rgba(167,139,250,.18);box-shadow:0 1px 14px rgba(0,0,0,.5)}
body.mode-local #sidebar{background:linear-gradient(180deg,#1e1733,#150f26);border-right-color:rgba(167,139,250,.16)}
body.mode-local #projectbox{border-bottom-color:rgba(167,139,250,.16)}
body.mode-local #projectlist .proj:hover,body.mode-local #projectlist .projchat:hover,body.mode-local #projectlist .projpin:hover,body.mode-local #projectadd:hover{background:rgba(139,92,246,.16)}
body.mode-local #projectlist .projchats{border-left-color:rgba(167,139,250,.28)}
body.mode-local #userbox{border-top-color:rgba(167,139,250,.16)}
body.mode-local #settingsbtn:hover,body.mode-local #palettebtn:hover,body.mode-local #userbtn:hover{background:rgba(139,92,246,.16)}
body.mode-local .card{background:linear-gradient(180deg,#221a3a,#1a1330);border-color:rgba(167,139,250,.16);box-shadow:0 2px 6px rgba(0,0,0,.4),0 10px 28px rgba(0,0,0,.35),inset 0 1px 0 rgba(196,181,253,.10)}
body.mode-local #console{background:linear-gradient(180deg,#171126,#100b1e);border-color:rgba(167,139,250,.20)}
body.mode-local #console h3{color:#c4b5fd}
body.mode-local #consolelog{color:#c9bdf0}
body.mode-local #consolelog .t{color:#7c6fa8}
body.mode-local input,body.mode-local textarea,body.mode-local select{background:#171126;color:#ece7f5;border-color:rgba(167,139,250,.32)}
body.mode-local input:hover,body.mode-local textarea:hover,body.mode-local select:hover{border-color:rgba(167,139,250,.55)}
body.mode-local #usermenu,body.mode-local #plusmenu,body.mode-local #imgmenu{background:linear-gradient(180deg,#261d42,#1c1533);border-color:rgba(167,139,250,.30);box-shadow:0 18px 48px rgba(0,0,0,.6)}
body.mode-local #usermenu button:hover,body.mode-local #plusmenu button:hover,body.mode-local #imgmenu button:hover{background:rgba(139,92,246,.20)}
body.mode-local #settings{border-color:rgba(167,139,250,.30);box-shadow:0 22px 56px rgba(0,0,0,.65)}
body.mode-local #settings .setcat:hover,body.mode-local #settings .tplrow:hover,body.mode-local #settings .extrow:hover,body.mode-local #settings .facecard:hover{background:rgba(139,92,246,.16)}
body.mode-local #settings .setfoot{border-top-color:rgba(167,139,250,.22)}
body.mode-local #settings .facecard .noface{background:#2a2049;color:#d6c9f5}
body.mode-local #settings .exticon{background:#171126;color:#ece7f5;border-color:rgba(167,139,250,.32)}
body.mode-local .chatcompose{border-top-color:rgba(167,139,250,.20)}
body.mode-local .attchip{background:#2a2049;color:#ece7f5}
body.mode-local #quota .bar,body.mode-local #claudequota .bar{background:#2a2049}
body.mode-local #modebtn{background:#241d3a;color:#d6c9f5;border-color:rgba(167,139,250,.35)}
body.mode-local td,body.mode-local th{border-bottom-color:rgba(167,139,250,.16)}
body.mode-local .assetrow{border-bottom-color:rgba(167,139,250,.16)}
body.mode-local #assetdrop{border-color:rgba(167,139,250,.40)}

/* brightness/range slider layout fix (2026-12-14): value must not wrap; slider flexes to modal width */
#settings label.rangelabel{display:flex;align-items:center;gap:12px;margin:14px 0}
#settings label.rangelabel .rangelabeltext{flex:none;min-width:4.5em}
#settings label.rangelabel input[type=range]{flex:1 1 auto;min-width:0;width:auto;height:28px;margin:0;padding:0;border:0;background:transparent;box-shadow:none;cursor:pointer;vertical-align:middle}
#settings label.rangelabel>span:last-child{flex:none;min-width:3.5em;text-align:right;font-variant-numeric:tabular-nums}
#settings label.rangelabel input[type=range]:focus{outline:none;box-shadow:0 0 0 3px rgba(56,189,248,.28);border-radius:999px}
#mentions{flex:none;max-height:42%;overflow-y:auto;border-bottom:1px solid rgba(148,163,184,.25);padding-bottom:8px;margin-bottom:8px}
#mentions .mhead{display:flex;align-items:center;gap:8px;font-weight:700;letter-spacing:.05em;margin-bottom:6px}
#mentions .mhead button{margin-left:auto;background:none;border:1px solid rgba(148,163,184,.4);color:inherit;border-radius:6px;padding:1px 8px;cursor:pointer;font-size:11px}
#mentions .msync{opacity:.65;font-weight:normal;font-size:11px}
#mentions .mitem{padding:5px 6px;border-radius:6px;line-height:1.45}
#mentions .mitem:hover{background:rgba(148,163,184,.12)}
#mentions .mbadge{display:inline-block;padding:0 6px;border-radius:8px;font-size:10px;border:1px solid rgba(148,163,184,.5);margin-right:4px}
#mentions .mmeta{opacity:.7;font-size:11px}
#mentions a{color:inherit;text-decoration:none}
#mentions a:hover{text-decoration:underline}
#mentions .mtransbtn{margin-top:4px;background:none;border:1px solid rgba(148,163,184,.4);color:inherit;border-radius:6px;padding:1px 8px;cursor:pointer;font-size:11px}
#mentions .mtransbtn:disabled{opacity:.5;cursor:default}
#mentions .mtrans{margin-top:4px;padding:5px 6px;border-radius:6px;background:rgba(148,163,184,.12);white-space:pre-wrap;word-break:break-word}
#mentions .mtrans.err{color:#f87171}

/* asset editor (inpainting / image processing) */
#asseteditorbackdrop{position:fixed;inset:0;background:rgba(2,6,23,.55);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px);z-index:50}
#asseteditor{position:fixed;inset:0;margin:auto;z-index:51;width:min(1120px,96vw);height:min(92dvh,900px);overflow:auto;padding:18px;border-radius:var(--r-xl,16px);box-shadow:var(--shadow-lg,0 24px 60px rgba(0,0,0,.45))}
#asseteditor h3{margin:0 40px 12px 0;font-size:calc(17px * var(--magi-font-scale,1))}
.ae-body{display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap}
.ae-stage{flex:1 1 420px;min-width:min(420px,100%);position:relative;line-height:0;background:repeating-conic-gradient(rgba(127,127,127,.18) 0% 25%,transparent 0% 50%) 0 0/20px 20px;border-radius:12px;overflow:hidden;touch-action:none}
.ae-stage canvas{width:100%;height:auto;display:block}
#ae_mask{position:absolute;inset:0;cursor:crosshair}
.ae-tools{flex:0 1 300px;min-width:min(300px,100%);display:flex;flex-direction:column;gap:14px}
.ae-tools fieldset{border:1px solid rgba(127,127,127,.35);border-radius:12px;padding:10px 12px;margin:0;display:flex;flex-direction:column;gap:8px}
.ae-tools legend{padding:0 6px;font-weight:600}
.ae-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.ae-row button[aria-pressed="true"]{outline:2px solid #38bdf8;outline-offset:1px}
.ae-tools label{display:flex;align-items:center;gap:8px}
.ae-tools label span{flex:0 0 64px}
.ae-tools input[type="range"]{flex:1;min-width:0}
.ae-tools textarea,.ae-tools input[type="text"]{width:100%}
#ae_status{min-height:1.4em;opacity:.85}
@media(max-width:900px) and (orientation:portrait){#asseteditor{left:8px;right:8px;bottom:8px;top:auto;margin:0;width:auto;height:min(92dvh,900px)}}

/* movie edit mode */
#moviebtn{flex:none;width:36px;height:36px;padding:0;border-radius:10px;background:none;color:inherit;display:flex;align-items:center;justify-content:center}
#moviebtn:hover{background:rgba(148,163,184,.18)}
#moviebtn svg{width:20px;height:20px;display:block}
#moviebackdrop{position:fixed;inset:0;background:rgba(2,6,23,.55);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px);z-index:44}
#movieedit{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);z-index:45;width:min(1080px,96vw);max-height:94dvh;overflow:auto;padding:18px;border-radius:var(--r-xl,16px);box-shadow:var(--shadow-lg,0 24px 60px rgba(0,0,0,.45))}
#movieedit .mehead{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:10px}
#movieedit .mehead input[type=text]{flex:1;min-width:140px}
#movieedit .metotal{font-variant-numeric:tabular-nums;opacity:.85}
#mestage{position:relative;width:100%;max-height:46dvh;margin:0 auto;background:#0b0b12;border-radius:12px;overflow:hidden}
#mestage .melayer{position:absolute;inset:0;background:linear-gradient(135deg,#2b2440,#14101f)}
#mestage .melayer img{width:100%;height:100%;object-fit:cover;display:block}
#mestage .mecutno{position:absolute;left:10px;top:8px;color:#fff;background:rgba(0,0,0,.45);border-radius:6px;padding:1px 8px;font-size:12px;z-index:3}
#medialogue{position:absolute;z-index:4;max-width:88%;padding:6px 14px;border-radius:8px;line-height:1.35;white-space:pre-wrap;word-break:break-word;text-align:center}
#medialogue.pos-bottom{left:50%;bottom:5%;transform:translateX(-50%)}
#medialogue.pos-top{left:50%;top:5%;transform:translateX(-50%)}
#medialogue.pos-center{left:50%;top:50%;transform:translate(-50%,-50%)}
#medialogue.pos-bottom-left{left:4%;bottom:5%;text-align:left}
#medialogue.pos-bottom-right{right:4%;bottom:5%;text-align:right}
#medialogue.pos-top-left{left:4%;top:5%;text-align:left}
#medialogue.pos-top-right{right:4%;top:5%;text-align:right}
#metransport{display:flex;gap:8px;align-items:center;margin:10px 0}
#meprogress{flex:1;height:8px;background:rgba(148,163,184,.3);border-radius:4px;overflow:hidden}
#meprogress>div{height:100%;width:0;background:#38bdf8}
#metimeline{display:flex;gap:8px;overflow-x:auto;padding:6px 2px 10px}
.mecut{flex:none;width:118px;border:2px solid transparent;border-radius:10px;padding:4px;cursor:pointer;background:rgba(148,163,184,.10);text-align:left;color:inherit}
.mecut.sel{border-color:#38bdf8}
.mecut .methumb{height:56px;border-radius:6px;overflow:hidden;background:linear-gradient(135deg,#2b2440,#14101f);display:flex;align-items:center;justify-content:center;color:#cbd5e1;font-size:12px}
.mecut .methumb img{width:100%;height:100%;object-fit:cover;display:block}
.mecut .memeta{font-size:11px;line-height:1.5;padding:3px 2px 1px;font-variant-numeric:tabular-nums}
#mecuteditor{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:8px 16px;margin-top:6px}
#mecuteditor label{display:block}
#mecuteditor input[type=range]{width:100%}
#mecuteditor .mecolors{display:flex;gap:10px;align-items:center}
#mecuteditor input[type=color]{width:44px;height:32px;padding:0;border:0;background:none;cursor:pointer}
#movieedit .meactions{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
#mecuteditor .mewipewrap{grid-column:1/-1}
#me_wipe_menu{margin-top:6px}
.mewipegroup{font-size:12px;font-weight:700;opacity:.75;margin:8px 0 4px}
.mewipegroup:first-child{margin-top:0}
.mewipetiles{display:flex;flex-wrap:wrap;gap:6px}
.mewipetile{display:flex;flex-direction:column;align-items:center;gap:3px;width:76px;padding:6px 2px 5px;border:2px solid transparent;border-radius:10px;background:rgba(148,163,184,.10);color:inherit;cursor:pointer;font-size:11px;line-height:1.3}
.mewipetile:hover{background:rgba(148,163,184,.22)}
.mewipetile.sel{border-color:#38bdf8;background:rgba(56,189,248,.16)}
.mewipeicon{position:relative;width:52px;height:32px;border-radius:5px;overflow:hidden;background:linear-gradient(135deg,#64748b,#334155);flex:none}
.mewipeicon i{position:absolute;inset:0;background:linear-gradient(135deg,#38bdf8,#2563eb);display:block}
@media (max-width:700px){#movieedit{left:8px;right:8px;top:auto;bottom:8px;transform:none;width:auto;max-height:92dvh}#mestage{max-height:34dvh}}

/* wiki search */
#wikibtn{flex:none;width:36px;height:36px;padding:0;border-radius:10px;background:none;color:inherit;display:flex;align-items:center;justify-content:center}
#wikibtn:hover{background:rgba(148,163,184,.18)} #wikibtn svg{width:20px;height:20px;display:block}
#wikibackdrop{position:fixed;inset:0;background:rgba(2,6,23,.55);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px);z-index:44}
#wikisearch{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);z-index:45;width:min(760px,96vw);max-height:92dvh;overflow:auto;padding:18px;border-radius:var(--r-xl,16px);box-shadow:var(--shadow-lg,0 24px 60px rgba(0,0,0,.45))}
#wikisearch h3{margin:0 40px 10px 0;font-size:calc(17px * var(--magi-font-scale,1))}
.wikisearchrow{display:flex;gap:8px;align-items:center;margin-bottom:8px}
.wikisearchrow input{flex:1;min-width:0;margin:0;padding:10px 12px;font-size:16px}
.wikisearchrow button{flex:none;padding:10px 16px}
#wiki_count{opacity:.7;font-size:12px;margin-bottom:8px;min-height:1.2em}
.wikirow{display:block;width:100%;box-sizing:border-box;text-align:left;padding:10px 12px;border-radius:10px;background:rgba(148,163,184,.10);margin-bottom:6px;color:inherit;cursor:pointer}
.wikirow:hover{background:rgba(148,163,184,.20)}
.wikititle{font-weight:700;word-break:break-word;line-height:1.45}
.wikimeta{opacity:.65;font-size:12px;word-break:break-all;margin:2px 0}
.wikissnippet{opacity:.88;font-size:13px;line-height:1.55;word-break:break-word}
#wikisearch mark{background:rgba(251,191,36,.55);color:inherit;border-radius:2px;padding:0 1px}
.wikiform{display:grid;gap:8px;margin-top:10px}.wikiform label{display:grid;gap:4px;font-size:13px}
.wikiform input,.wikiform select,.wikiform textarea{margin:0;padding:9px 11px;font-size:15px}
.wikiform textarea{min-height:76px;resize:vertical}.wikiactions{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0}
.wikiprop{padding:10px 12px;border-radius:10px;background:rgba(148,163,184,.10);margin-bottom:8px}
.wikiprop pre{white-space:pre-wrap;word-break:break-word;margin:6px 0;font:inherit}
.wikidoc{white-space:pre-wrap;word-break:break-word;background:rgba(148,163,184,.10);border-radius:12px;padding:14px;line-height:1.65;max-height:62dvh;overflow:auto;font-size:14px}
@media (max-width:700px){#wikisearch{left:8px;right:8px;top:auto;bottom:8px;transform:none;width:auto;max-height:92dvh}}
/* calendar modal */
#calendarbtn{flex:none;width:36px;height:36px;padding:0;border-radius:10px;background:none;color:inherit;display:flex;align-items:center;justify-content:center}
#calendarbtn:hover{background:rgba(148,163,184,.18)}
#calendarbtn svg{width:20px;height:20px;display:block}
#calendarbackdrop{position:fixed;inset:0;background:rgba(2,6,23,.55);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px);z-index:44}
#calendar{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);z-index:45;width:min(640px,96vw);max-height:92dvh;overflow:auto;padding:18px;border-radius:var(--r-xl,16px);box-shadow:var(--shadow-lg,0 24px 60px rgba(0,0,0,.45))}
#calendar h3{margin:0 40px 4px 0;font-size:calc(17px * var(--magi-font-scale,1))}
#calendar .calsync{opacity:.65;font-size:12px;margin-bottom:10px}
#calendar .calday{font-weight:700;margin:14px 0 6px}
#calendar .calevent{display:flex;gap:12px;padding:8px 10px;border-radius:10px;background:rgba(148,163,184,.10);margin-bottom:6px;line-height:1.45}
#calendar .caltime{flex:none;min-width:92px;font-variant-numeric:tabular-nums;opacity:.85}
#calendar .caltitle{font-weight:600;word-break:break-word}
#calendar .calmeta{opacity:.7;font-size:12px;word-break:break-word}
#calendar .calguide{padding:14px;border-radius:12px;background:rgba(56,189,248,.12);line-height:1.6}
#calendar .calguide button{margin-top:10px}
@media (max-width:700px){#calendar{left:8px;right:8px;top:auto;bottom:8px;transform:none;width:auto;max-height:92dvh}}
/* repository tree view */
#repobtn{flex:none;width:36px;height:36px;padding:0;border-radius:10px;background:none;color:inherit;display:flex;align-items:center;justify-content:center}
#repobtn:hover{background:rgba(148,163,184,.18)}
#repobtn svg{width:20px;height:20px;display:block}
#repobackdrop{position:fixed;inset:0;background:rgba(2,6,23,.55);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px);z-index:44}
#repoview{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);z-index:45;width:min(760px,96vw);max-height:92dvh;overflow:auto;padding:18px;border-radius:var(--r-xl,16px);box-shadow:var(--shadow-lg,0 24px 60px rgba(0,0,0,.45))}
#repoview h3{margin:0 40px 10px 0;font-size:calc(17px * var(--magi-font-scale,1))}
#repo_filter{width:100%;box-sizing:border-box;margin-bottom:10px}
.reporow{display:flex;align-items:center;gap:8px;padding:8px 10px;border-radius:10px;background:rgba(148,163,184,.10);margin-bottom:6px}
.reporow.cur{outline:2px solid #38bdf8}
.reporow .repotoggle{flex:none;width:28px;height:28px;padding:0;background:none;color:inherit}
.reporow .reponame{font-weight:700;word-break:break-all}
.reporow .repobranch{opacity:.7;font-size:12px;word-break:break-all}
.reporow .reposwitch{flex:none;margin-left:auto}
.repotree{margin:2px 0 10px 18px;border-left:1px solid rgba(148,163,184,.35);padding-left:10px;font-size:13px;line-height:1.9}
.repotree .treedir{background:none;color:inherit;padding:0;text-align:left;font:inherit;cursor:pointer}
.repotree .treefile{opacity:.85;word-break:break-all}
.repotree .treesize{opacity:.55;font-size:11px;margin-left:6px}
.repotree .treechildren{margin-left:16px;border-left:1px solid rgba(148,163,184,.25);padding-left:10px}
@media (max-width:700px){#repoview{left:8px;right:8px;top:auto;bottom:8px;transform:none;width:auto;max-height:92dvh}}


/* generation history */
#histbtn{flex:none;width:36px;height:36px;padding:0;border-radius:10px;background:none;color:inherit;display:flex;align-items:center;justify-content:center}
#histbtn:hover{background:rgba(148,163,184,.18)}
#histbtn svg{width:20px;height:20px;display:block}
#genhistbackdrop{position:fixed;inset:0;background:rgba(2,6,23,.55);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px);z-index:44}
#diagbackdrop{position:fixed;inset:0;background:rgba(2,6,23,.55);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px);z-index:44}
#diag{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);z-index:45;width:min(720px,96vw);max-height:92dvh;overflow:auto;padding:18px;border-radius:var(--r-xl,16px);box-shadow:var(--shadow-lg,0 24px 60px rgba(0,0,0,.45))}
#diag h3{margin:0 40px 10px 0;font-size:calc(17px * var(--magi-font-scale,1))}
.diagsec{font-weight:bold;margin:12px 0 6px}
.diagrow{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:6px 0}
.diagitem{display:flex;gap:8px;align-items:center;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:12px;padding:4px 6px;border-radius:8px;background:rgba(148,163,184,.10);margin-bottom:4px;word-break:break-all}
#diagbar{display:flex;gap:10px;align-items:center;padding:2px 2px 4px}
#diagmode{color:#f59e0b;font-size:12px}
#diag_stats{font-size:12px;opacity:.75;margin-top:8px}
#genhist{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);z-index:45;width:min(820px,96vw);max-height:92dvh;overflow:auto;padding:18px;border-radius:var(--r-xl,16px);box-shadow:var(--shadow-lg,0 24px 60px rgba(0,0,0,.45))}
#genhist h3{margin:0 40px 10px 0;font-size:calc(17px * var(--magi-font-scale,1))}
.ghfilter{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:8px}
.ghfilter label{display:flex;align-items:center;gap:6px;font-size:13px}
.ghfilter input[type=datetime-local],.ghfilter select{width:auto;margin:0;padding:7px 9px}
.ghfilter button{padding:7px 12px}
.ghpresets{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:10px}
.ghpresets button{padding:5px 11px;border-radius:999px;background:rgba(148,163,184,.18);color:inherit}
.ghpresets button:hover{background:rgba(148,163,184,.32)}
#genhist_count{opacity:.7;font-size:12px;margin-left:auto}
.ghrow{display:flex;gap:12px;align-items:center;padding:8px 10px;border-radius:10px;background:rgba(148,163,184,.10);margin-bottom:6px}
.ghrow img.ghthumb{width:96px;height:64px;object-fit:cover;border-radius:6px;flex:none;cursor:pointer}
.ghrow video.ghthumb{width:128px;max-height:80px;border-radius:6px;flex:none;background:#000}
.ghrow audio{width:min(280px,60vw)}
.ghicon{flex:none;width:96px;height:64px;border-radius:6px;display:flex;align-items:center;justify-content:center;font-size:26px;background:rgba(148,163,184,.16)}
.ghmain{flex:1;min-width:0}
.ghtitle{font-weight:600;word-break:break-word;line-height:1.45}
.ghmeta{opacity:.7;font-size:12px;word-break:break-word;line-height:1.5}
.ghbadge{display:inline-block;padding:1px 8px;border-radius:999px;background:rgba(56,189,248,.18);font-size:11px;font-weight:700;margin-right:6px}
.ghstate{font-size:11px;font-weight:700}
.ghstate.done{color:#4ade80}.ghstate.error{color:#f87171}.ghstate.other{color:#fbbf24}
.ghdl{flex:none;font-size:13px}
@media (max-width:700px){#genhist{left:8px;right:8px;top:auto;bottom:8px;transform:none;width:auto;max-height:92dvh}.ghrow img.ghthumb,.ghicon{width:72px;height:52px}.ghrow video.ghthumb{width:104px}}

/* vibe coding dedicated mode */
#vibebtn{flex:none;width:36px;height:36px;padding:0;border-radius:10px;background:none;color:inherit;display:flex;align-items:center;justify-content:center}
#vibebtn:hover{background:rgba(148,163,184,.18)} #vibebtn svg{width:20px;height:20px;display:block}
#vibemode{position:fixed;inset:0;z-index:46;overflow:auto;padding:16px;box-sizing:border-box}
#vibemode .vibehead{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:10px}
#vibemode .vibehead strong{font-size:calc(18px * var(--magi-font-scale,1))}
#vibemode .vibesteps{display:flex;gap:6px;flex-wrap:wrap;margin:8px 0}
#vibemode .vibestep{padding:6px 14px;border-radius:999px;background:rgba(148,163,184,.16);opacity:.65}
#vibemode .vibestep.on{opacity:1;outline:2px solid #38bdf8;font-weight:700}
#vibemode .vibegrid{display:grid;grid-template-columns:minmax(300px,1fr) minmax(300px,1.2fr);gap:14px;align-items:start}
#vibemode textarea{width:100%;box-sizing:border-box}
#vibemode .vibeplan,#vibemode .vibepane{white-space:pre-wrap;word-break:break-word;background:rgba(148,163,184,.10);border-radius:12px;padding:12px;line-height:1.6;max-height:52dvh;overflow:auto}
#vibemode .vibetabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px}
#vibemode .vibetab.on{outline:2px solid #38bdf8;font-weight:700}
#vibemode .vibeactions{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
#vibemode .vibeactions button{min-height:44px}
#vibemode .vibehist{margin-top:12px;display:flex;gap:6px;flex-wrap:wrap}
@media (max-width:900px){#vibemode .vibegrid{grid-template-columns:1fr}#vibemode{padding:10px}}

/* consumption graph (Chart.js) */
#graphbtn{flex:none;width:36px;height:36px;padding:0;border-radius:10px;background:none;color:inherit;display:flex;align-items:center;justify-content:center}
#graphbtn:hover{background:rgba(148,163,184,.18)} #graphbtn svg{width:20px;height:20px;display:block}
#consumptionbackdrop{position:fixed;inset:0;background:rgba(2,6,23,.55);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px);z-index:44}
#consumption{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);z-index:45;width:min(920px,96vw);max-height:92dvh;overflow:auto;padding:18px;border-radius:var(--r-xl,16px);box-shadow:var(--shadow-lg,0 24px 60px rgba(0,0,0,.45))}
#consumption h3{margin:0 40px 8px 0;font-size:calc(17px * var(--magi-font-scale,1))}
.consranges{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px}
.consranges button.on{outline:2px solid #38bdf8;font-weight:700}
.conssummary{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px}
.conssummary span{padding:6px 10px;border-radius:999px;background:rgba(148,163,184,.14);font-variant-numeric:tabular-nums}
.conschart{position:relative;height:min(38dvh,340px);margin-bottom:14px}

/* scheduler */
#schedbtn{flex:none;width:36px;height:36px;padding:0;border-radius:10px;background:none;color:inherit;display:flex;align-items:center;justify-content:center}
#schedbtn:hover{background:rgba(148,163,184,.18)} #schedbtn svg{width:20px;height:20px;display:block}
#schedulerbackdrop{position:fixed;inset:0;background:rgba(2,6,23,.55);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px);z-index:44}
#scheduler{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);z-index:45;width:min(760px,96vw);max-height:92dvh;overflow:auto;padding:18px;border-radius:var(--r-xl,16px);box-shadow:var(--shadow-lg,0 24px 60px rgba(0,0,0,.45))}
#scheduler h3{margin:0 40px 10px 0;font-size:calc(17px * var(--magi-font-scale,1))}
.schedform{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:12px}
.schedform .wide{grid-column:1/-1}
.schedform label{display:flex;flex-direction:column;gap:4px;font-size:13px}
.schedform input,.schedform select,.schedform textarea{width:100%;box-sizing:border-box;margin:0}
.schedweek{display:flex;gap:6px;flex-wrap:wrap}
.schedweek label{flex-direction:row;align-items:center;gap:3px}
.schedweek input{width:auto}
.schedrow{display:flex;gap:10px;align-items:center;padding:8px 10px;border-radius:10px;background:rgba(148,163,184,.10);margin-bottom:6px}
.schedrow.off{opacity:.55}
.schedmain{flex:1;min-width:0}
.schedname{font-weight:700;word-break:break-word}
.schedmeta{opacity:.75;font-size:12px;word-break:break-word;line-height:1.55}
.schedbadge{display:inline-block;padding:1px 8px;border-radius:999px;background:rgba(56,189,248,.18);font-size:11px;font-weight:700;margin-right:6px}
.schedacts{display:flex;gap:4px;flex:none;flex-wrap:wrap;justify-content:flex-end}
.schedacts button{padding:6px 9px;font-size:12px}
#sched_msg{min-height:1.4em;font-size:13px}
@media (max-width:700px){#scheduler{left:8px;right:8px;top:auto;bottom:8px;transform:none;width:auto;max-height:92dvh}.schedform{grid-template-columns:1fr}}
@media (max-width:700px){#consumption{left:8px;right:8px;top:auto;bottom:8px;transform:none;width:auto;max-height:92dvh}.conschart{height:260px}}

/* waitFx: random chat waiting effects (Mori 2026-12-15) */
.waitfx{width:auto;min-width:88px;height:58px;margin:2px 0 14px;padding:0 8px;border:1px solid #b5b5b5;border-radius:12px;background:linear-gradient(180deg,#e4e4e4,#d8d8d8);color:#a16207;align-items:center;justify-content:center;box-shadow:0 2px 8px rgba(2,6,23,.14)}
.wfxpicker{display:grid;grid-template-columns:repeat(auto-fill,minmax(112px,1fr));gap:10px;margin:2px 0 14px}
.wfxpick{background:none;color:inherit;border:2px solid transparent;border-radius:12px;padding:6px 4px 5px;display:flex;flex-direction:column;align-items:center;gap:5px;cursor:pointer;font:inherit;font-size:calc(12px * var(--magi-font-scale,1));line-height:1.3}
.wfxpick:hover{background:#334155}
body.mode-open .wfxpick:hover{background:#eef2f5}
.wfxpick.sel{border-color:#2563eb}
.wfxpick .waitfx{display:flex;margin:0;max-width:100%;overflow:hidden;pointer-events:none}
.wfxpick-name{pointer-events:none} /* waitFxPicker */
.wfx-stage{position:relative;min-width:80px;height:50px;display:flex;align-items:center;justify-content:center;overflow:hidden}
.wfx-stage-txt{width:auto;padding:0 4px}
.wfx-svg{display:block;flex:none}
.wfx-g{transform-box:fill-box;transform-origin:center}
.wfx-gv{transform-box:view-box}
@keyframes wfx-sway{from{transform:rotate(-3.6deg)}to{transform:rotate(3.6deg)}}
@keyframes wfx-dip{0%,100%{transform:scaleY(1)}30%{transform:scaleY(.52)}58%{transform:scaleY(1.06)}74%{transform:scaleY(.97)}}
@keyframes wfx-foot{0%,18%{opacity:0}26%,44%{opacity:.85}54%,100%{opacity:0}}
@keyframes wfx-spin{to{transform:rotate(360deg)}}
@keyframes wfx-spinrev{to{transform:rotate(-360deg)}}
@keyframes wfx-ringspin{0%{transform:rotate(0deg) scale(.88)}50%{transform:rotate(180deg) scale(1.09)}100%{transform:rotate(360deg) scale(.88)}}
@keyframes wfx-twinkle{0%,100%{opacity:.25}50%{opacity:1}}
@keyframes wfx-dots{0%,60%,100%{transform:scale(.62);opacity:.5}30%{transform:scale(1.3);opacity:1}}
@keyframes wfx-gather{0%{transform:translate(var(--dx),var(--dy)) scale(1);opacity:.95}42%,58%{transform:translate(0,0) scale(.55);opacity:1}100%{transform:translate(var(--dx),var(--dy)) scale(1);opacity:.95}}
@keyframes wfx-ripple{0%{transform:scale(.22);opacity:.85}100%{transform:scale(1.5);opacity:0}}
@keyframes wfx-rise{0%{transform:translateY(8px);opacity:0}25%{opacity:.9}100%{transform:translateY(-30px);opacity:0}}
@keyframes wfx-flip{0%,40%{transform:rotate(0deg)}52%,90%{transform:rotate(180deg)}100%{transform:rotate(360deg)}}
@keyframes wfx-grid{0%,55%,100%{opacity:.16}12%,32%{opacity:1}}
@keyframes wfx-eq{0%,100%{transform:scaleY(.35)}50%{transform:scaleY(1)}}
@keyframes wfx-morph{0%,26%{opacity:1;transform:scale(1)}36%,88%{opacity:0;transform:scale(.6)}96%,100%{opacity:1;transform:scale(1)}}
@keyframes wfx-dice{0%{transform:rotate(0deg) translateY(0)}30%{transform:rotate(140deg) translateY(-4px)}60%{transform:rotate(250deg) translateY(0)}100%{transform:rotate(360deg) translateY(0)}}
@keyframes wfx-tilt{0%,100%{transform:rotate(-4deg)}50%{transform:rotate(4deg)}}
@keyframes wfx-wag{0%,100%{transform:rotate(-13deg)}50%{transform:rotate(15deg)}}
@keyframes wfx-yawn{0%,58%,86%,100%{transform:scaleY(.25)}68%,78%{transform:scaleY(1)}}
@keyframes wfx-steam{0%{transform:translateY(3px);opacity:0}35%{opacity:.85}100%{transform:translateY(-7px);opacity:0}}
@keyframes wfx-fall{0%{transform:translate(0,-8px) rotate(0deg);opacity:0}12%{opacity:.95}50%{transform:translate(5px,14px) rotate(150deg)}100%{transform:translate(-3px,34px) rotate(310deg);opacity:0}}
@keyframes wfx-rain{0%{transform:translateY(-10px);opacity:0}18%{opacity:.75}100%{transform:translateY(36px);opacity:0}}
@keyframes wfx-calm{0%,100%{opacity:.45}50%{opacity:1}}
@keyframes wfx-dashdrift{to{stroke-dashoffset:-45}}
@keyframes wfx-glide{0%{transform:translate(-58px,3px) rotate(-15deg)}12.5%{transform:translate(-43.5px,-3.9px) rotate(-10.6deg)}25%{transform:translate(-29px,-5.5px) rotate(0deg)}37.5%{transform:translate(-14.5px,-3.9px) rotate(10.6deg)}50%{transform:translate(0px,0px) rotate(15deg)}62.5%{transform:translate(14.5px,3.9px) rotate(10.6deg)}75%{transform:translate(29px,5.5px) rotate(0deg)}87.5%{transform:translate(43.5px,3.9px) rotate(-10.6deg)}100%{transform:translate(58px,0px) rotate(-15deg)}}
@keyframes wfx-senkoflicker{0%{opacity:0}14%{opacity:1}36%{opacity:.2}58%{opacity:.95}100%{opacity:0}}
@keyframes wfx-senkopulse{0%,100%{transform:scale(1)}50%{transform:scale(1.14)}}
@keyframes wfx-senkodrop{0%,52%{transform:translateY(0);opacity:0}60%{opacity:1}76%{transform:translateY(15px);opacity:.95}88%,100%{transform:translateY(19px);opacity:0}}
@keyframes wfx-senkosway{from{transform:rotate(-1.5deg)}to{transform:rotate(1.5deg)}}
.wfx-sway{animation:wfx-sway 2.8s ease-in-out infinite alternate}
.wfx-sway2{animation:wfx-sway 3.5s ease-in-out infinite alternate-reverse}
.wfx-dipanim{animation:wfx-dip 2.6s ease-in-out infinite}
.wfx-foot1{animation:wfx-foot 2.6s ease-in-out infinite}
.wfx-foot2{animation:wfx-foot 2.6s ease-in-out .9s infinite}
.wfx-tw{animation:wfx-twinkle 1.8s ease-in-out infinite}
.wfx-dot{width:10px;height:10px;border-radius:50%;background:currentColor;margin:0 4px;animation:wfx-dots 1.15s ease-in-out infinite}
.wfx-ring{width:30px;height:30px;border-radius:50%;border:4px solid rgba(161,98,7,.25);border-top-color:currentColor;animation:wfx-ringspin 1.5s linear infinite}
.wfx-ringA{position:absolute;left:calc(50% - 19px);top:calc(50% - 19px);width:34px;height:34px;border-radius:50%;border:3px solid rgba(161,98,7,.25);border-top-color:currentColor;animation:wfx-spin 1.7s linear infinite}
.wfx-ringB{position:absolute;left:calc(50% - 12px);top:calc(50% - 12px);width:20px;height:20px;border-radius:50%;border:3px solid rgba(37,99,235,.25);border-bottom-color:var(--accent,#2563eb);animation:wfx-spinrev 2.3s linear infinite}
.wfx-p{position:absolute;left:50%;top:50%;width:7px;height:7px;margin:-3.5px 0 0 -3.5px;border-radius:50%;background:currentColor;animation:wfx-gather 2.8s ease-in-out infinite}
.wfx-rip{position:absolute;left:calc(50% - 18px);top:calc(50% - 18px);width:32px;height:32px;border-radius:50%;border:2px solid currentColor;animation:wfx-ripple 2.4s ease-out infinite}
.wfx-bub{position:absolute;bottom:2px;border:1.6px solid currentColor;border-radius:50%;opacity:0;animation:wfx-rise 2.7s ease-in infinite}
.wfx-flipwrap{animation:wfx-flip 3.2s ease-in-out infinite}
.wfx-grid{display:grid;grid-template-columns:repeat(3,11px);gap:4px}
.wfx-grid i{width:11px;height:11px;background:currentColor;opacity:.16;animation:wfx-grid 1.8s ease-in-out infinite}
.wfx-eqbar{width:6px;height:30px;margin:0 2.5px;background:currentColor;border-radius:3px;animation:wfx-eq 1.1s ease-in-out infinite}
.wfx-morph{position:absolute;left:calc(50% - 13px);top:calc(50% - 13px);width:26px;height:26px;background:currentColor;opacity:0}
.wfx-morph.m-circle{border-radius:50%;animation:wfx-morph 3.6s ease-in-out infinite}
.wfx-morph.m-tri{clip-path:polygon(50% 0,100% 100%,0 100%);animation:wfx-morph 3.6s ease-in-out -1.2s infinite}
.wfx-morph.m-sq{animation:wfx-morph 3.6s ease-in-out -2.4s infinite}
.wfx-dice{position:relative;width:30px;height:30px;border:2.4px solid currentColor;border-radius:7px;animation:wfx-dice 1.9s ease-in-out infinite}
.wfx-dice i{position:absolute;width:5.5px;height:5.5px;border-radius:50%;background:currentColor}
.wfx-yawnanim{animation:wfx-yawn 5.2s ease-in-out infinite}
.wfx-steam{animation:wfx-steam 2.2s ease-in-out infinite}
.wfx-fall{position:absolute;top:-6px;width:9px;height:9px;opacity:0;animation:wfx-fall 3.1s linear infinite}
.wfx-petal{background:#e5989b;border-radius:70% 4px 70% 4px}
.wfx-leaf{background:#d97706;border-radius:4px 70% 4px 70%}
.wfx-snow{background:#fff;border:1px solid rgba(100,116,139,.4);border-radius:50%;width:7px;height:7px}
.wfx-rainel{position:absolute;top:-8px;width:2px;height:11px;border-radius:2px;background:var(--accent2,#38bdf8);opacity:0;animation:wfx-rain .95s linear infinite}
.wfx-trail{animation:wfx-dashdrift 6s linear infinite}
.wfx-spark{animation:wfx-senkoflicker 1s ease-in-out infinite}
.wfx-senkoball{animation:wfx-senkopulse 1.7s ease-in-out infinite}
.wfx-senkodrop{animation:wfx-senkodrop 4.8s ease-in infinite}
.wfx-senkosway{animation:wfx-senkosway 5.2s ease-in-out infinite alternate}
.wfx-bank{animation:wfx-tilt 2.2s ease-in-out infinite}
@keyframes wfx-daruma-out{0%,26%{transform:translate(0,0) rotate(0deg);opacity:1}33%{transform:translate(16px,-2px) rotate(38deg);opacity:1}50%{transform:translate(58px,-10px) rotate(172deg);opacity:1}58%{transform:translate(86px,-5px) rotate(243deg);opacity:0}59%,88%{transform:translate(0,0) rotate(0deg);opacity:0}96%,100%{transform:translate(0,0) rotate(0deg);opacity:1}}
@keyframes wfx-daruma-drop{0%,32%{transform:translateY(0)}43%{transform:translateY(8.8px)}50%{transform:translateY(7.3px)}57%,84%{transform:translateY(8px)}96%,100%{transform:translateY(0)}}
@keyframes wfx-tombo-fly{0%{transform:translateY(11px) rotate(-2deg);opacity:0}10%{transform:translateY(9px) rotate(0deg);opacity:1}52%{transform:translateY(-4px) rotate(2.4deg)}76%{transform:translateY(-10px) rotate(-1.6deg);opacity:1}94%,100%{transform:translateY(-13px) rotate(0deg);opacity:0}}
@keyframes wfx-tombo-spin{from{transform:scaleX(1)}50%{transform:scaleX(.12)}to{transform:scaleX(1)}}
.wfx-daruma-out{animation:wfx-daruma-out 3.8s cubic-bezier(.16,.84,.44,1) infinite}
.wfx-daruma-drop{animation:wfx-daruma-drop 3.8s ease-in-out infinite}
.wfx-tombo-fly{animation:wfx-tombo-fly 4.2s ease-in-out infinite}
.wfx-tombo-spin{animation:wfx-tombo-spin .36s linear infinite}
@keyframes wfx-bune-flow{0%{transform:translateX(-74px);opacity:0}7%{opacity:1}93%{opacity:1}100%{transform:translateX(74px);opacity:0}}
@keyframes wfx-bune-bob{0%,100%{transform:translateY(0) rotate(-1.7deg)}50%{transform:translateY(2.2px) rotate(1.5deg)}}
@keyframes wfx-bune-rip{0%{transform:scale(.45);opacity:.55}100%{transform:scale(1.35);opacity:0}}
.wfx-bune-flow{animation:wfx-bune-flow 11s linear infinite}
.wfx-bune-bob{animation:wfx-bune-bob 3.8s ease-in-out infinite}
.wfx-bune-rip{animation:wfx-bune-rip 2.9s ease-out infinite}
/* waitFxWind: fuurin sway with wind-driven amplitude (1/f driver in the JS module) */
@keyframes wfx-fuurin-sway{from{transform:rotate(calc(var(--wfx-amp,1)*-3.6deg))}to{transform:rotate(calc(var(--wfx-amp,1)*3.6deg))}}
@keyframes wfx-fuurin-strip{from{transform:rotate(calc(var(--wfx-amp,1)*-4.6deg))}to{transform:rotate(calc(var(--wfx-amp,1)*4.6deg))}}
.wfx-fuurin-sway{animation:wfx-fuurin-sway 2.8s ease-in-out infinite alternate}
.wfx-fuurin-strip{animation:wfx-fuurin-strip 3.5s ease-in-out infinite alternate-reverse}
@media (prefers-reduced-motion: reduce){.waitfx *{animation:none!important}.waitfx{animation:wfx-calm 2.8s ease-in-out infinite}}
</style><script>try{var _u=<?= json_encode(sstr($_SESSION['user']??''),JSON_INVALID_UTF8_SUBSTITUTE) ?>;/*inlineJsEncodeSafe*/var _p='magi.u.'+encodeURIComponent(_u||'anon')+'.';var _g=function(k){var v=localStorage.getItem(_p+k);if(v===null&&_u){var l=localStorage.getItem(k);if(l!==null){localStorage.setItem(_p+k,l);localStorage.removeItem(k);v=l;}}return v;};var _m=_g('magiMode')==='open'?'open':'local';var _bs=_g(_m==='open'?'magiBrightnessOpen':'magiBrightnessLocal');var _b=(typeof _bs==='string'&&/^-?[0-9]{1,9}$/.test(_bs.trim()))?parseInt(_bs.trim(),10):NaN;/*jsStrictIntParse*/if(_b>=50&&_b<=150)document.documentElement.style.setProperty('--magi-brightness',_b/100);var _ff={sans:'"Hiragino Kaku Gothic ProN","Hiragino Sans","Yu Gothic UI","Yu Gothic",Meiryo,sans-serif',yugothic:'"Yu Gothic UI","Yu Gothic","Hiragino Kaku Gothic ProN",Meiryo,sans-serif',hiragino:'"Hiragino Kaku Gothic ProN","Hiragino Sans","Yu Gothic",Meiryo,sans-serif',meiryo:'Meiryo,"Yu Gothic UI","Hiragino Kaku Gothic ProN",sans-serif',mincho:'"Yu Mincho","Hiragino Mincho ProN","MS PMincho",serif',mono:'ui-monospace,Menlo,Consolas,"Courier New",monospace',notosansjp:'"Noto Sans JP","Hiragino Kaku Gothic ProN","Yu Gothic",Meiryo,sans-serif',notoserifjp:'"Noto Serif JP","Yu Mincho","Hiragino Mincho ProN",serif',notosansmono:'"Noto Sans Mono","Noto Sans JP",ui-monospace,Menlo,Consolas,monospace',notosans:'"Noto Sans","Noto Sans JP","Hiragino Kaku Gothic ProN",sans-serif',notoserif:'"Noto Serif","Noto Serif JP","Yu Mincho",serif',notosansmonocjkjp:'"Noto Sans Mono CJK JP","Noto Sans Mono",ui-monospace,Menlo,Consolas,monospace',zenmarugothic:'"Zen Maru Gothic","Noto Sans JP",sans-serif',mplusrounded:'"M PLUS Rounded 1c","Noto Sans JP",sans-serif',kosugimaru:'"Kosugi Maru","Noto Sans JP",sans-serif',hachimarupop:'"Hachi Maru Pop","Noto Sans JP",sans-serif',mochiypopone:'"Mochiy Pop One","Noto Sans JP",sans-serif',kiwimaru:'"Kiwi Maru","Noto Sans JP",serif',yuseimagic:'"Yusei Magic","Noto Sans JP",sans-serif',kaiseidecol:'"Kaisei Decol","Noto Sans JP",serif',mplus1p:'"M PLUS 1p","Noto Sans JP",sans-serif',bizudpgothic:'"BIZ UDPGothic","Noto Sans JP",sans-serif',delagothicone:'"Dela Gothic One","Noto Sans JP",sans-serif',darumadrop:'"Darumadrop One","Noto Sans JP",sans-serif',dotgothic16:'"DotGothic16","Noto Sans JP",sans-serif',kleeone:'"Klee One","Noto Sans JP",sans-serif',yomogi:'"Yomogi","Noto Sans JP",sans-serif',zenkurenaido:'"Zen Kurenaido","Noto Sans JP",sans-serif',yujisyuku:'"Yuji Syuku","Noto Sans JP",serif',yujiboku:'"Yuji Boku","Noto Sans JP",serif',yujimai:'"Yuji Mai","Noto Sans JP",serif',newtegomin:'"New Tegomin","Noto Sans JP",serif',reggaeone:'"Reggae One","Noto Sans JP",sans-serif',rampartone:'"Rampart One","Noto Sans JP",sans-serif',shipporiminchob1:'"Shippori Mincho B1","Noto Sans JP",serif',zenoldmincho:'"Zen Old Mincho","Noto Sans JP",serif'};var _f=_g('magiFontFamily');if(Object.prototype.hasOwnProperty.call(_ff,_f)){document.documentElement.style.setProperty('--magi-font-family',_ff[_f]);if(_f.indexOf('noto')===0||['zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'].indexOf(_f)>=0){var _nl=document.createElement('link');_nl.rel='stylesheet';_nl.href=_f.indexOf('noto')===0?'fonts/noto.css':'fonts/extra/'+_f+'.css';_nl.id=_f.indexOf('noto')===0?'magi-noto-css':'magi-font-'+_f;_nl.onerror=function(){window.__magiFontCssError='font css load failed: '+_f;}; /* jsFontCssReason */document.head.appendChild(_nl);}}var _fss=_g('magiFontSize');var _fs=(typeof _fss==='string'&&/^-?[0-9]{1,9}$/.test(_fss.trim()))?parseInt(_fss.trim(),10):NaN;/*jsStrictIntParse*/if(_fs>=12&&_fs<=24)document.documentElement.style.setProperty('--magi-font-scale',_fs/16);var _pw=null;try{_pw=JSON.parse(_g('magi.ui.panelWidths.v1')||'null');}catch(_pe){if(!_pe||_pe.name!=='SyntaxError')throw _pe;try{localStorage.removeItem(_p+'magi.ui.panelWidths.v1');}catch(_){} try{localStorage.removeItem('magi.ui.panelWidths.v1');}catch(_){} window.__magiHeadInitError='key=magi.ui.panelWidths.v1: '+(typeof _pe.message==='string'?_pe.message.slice(0,120):'parse error');} /* jsHeadStorageHeal: corrupt panelWidths JSON must name its key and be dropped so it cannot re-fail on every load */if(_pw&&typeof _pw==='object'){if(innerWidth>700&&Number.isInteger(_pw.left)&&_pw.left>=140&&_pw.left<=520)document.documentElement.style.setProperty('--sidebar-w',_pw.left+'px');if(innerWidth>900&&Number.isInteger(_pw.right)&&_pw.right>=200&&_pw.right<=680)document.documentElement.style.setProperty('--console-w',_pw.right+'px');}}catch(e){window.__magiHeadInitError=(e&&typeof e.name==='string'?e.name:'Error')+': '+(e&&typeof e.message==='string'?e.message.slice(0,200):'理由不明');} /* jsHeadInitReason */</script></head><body>
<aside id="sidebar" style="display:none"><div id="leftresize" class="panelresize" role="separator" aria-orientation="vertical" aria-label="左メニューの幅" title="ドラッグで左メニューの幅変更（ダブルクリックで初期幅）" tabindex="0" aria-valuemin="140" aria-valuemax="520"></div><div class="menu"><div id="projectbox"><div class="projhead"><span>プロジェクト</span><button type="button" id="projectadd" aria-label="プロジェクト追加" title="プロジェクト追加" onclick="addProject()">＋</button></div><div id="projectlist"></div></div></div>
<div id="userbox"><div id="usermenu" style="display:none"><button onclick="logout()">ログアウト</button></div>
<button id="settingsbtn" type="button" aria-label="設定" title="設定" onclick="openSettings()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg></button><button id="palettebtn" type="button" aria-label="アセット" title="アセット" onclick="openAssets()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22a10 10 0 1 1 10-10c0 2.2-1.8 3-3.5 3H16a2.5 2.5 0 0 0-1.8 4.2c.3.4.3 1-.2 1.4A10 10 0 0 1 12 22Z"/><circle cx="7.5" cy="10.5" r="1" fill="currentColor" stroke="none"/><circle cx="12" cy="7.5" r="1" fill="currentColor" stroke="none"/><circle cx="16.5" cy="10.5" r="1" fill="currentColor" stroke="none"/></svg></button><button id="moviebtn" type="button" aria-label="ムービー編集" title="ムービー編集" onclick="openMovieEdit()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M7 4v16"/><path d="M17 4v16"/><path d="M2 9h5"/><path d="M2 15h5"/><path d="M17 9h5"/><path d="M17 15h5"/></svg></button><button id="calendarbtn" type="button" aria-label="カレンダー" title="カレンダー" onclick="openCalendar()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg></button><button id="repobtn" type="button" aria-label="レポジトリビュー" title="レポジトリビュー（GitHub連携・プロジェクト切替）" onclick="openRepoView()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="8" r="3"/><path d="M6 9v6"/><path d="M18 11a9 9 0 0 1-9 9"/></svg></button><button id="vibebtn" type="button" aria-label="バイブコーディング" title="バイブコーディング（つくる）" onclick="openVibe()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m8 6-6 6 6 6"/><path d="m16 6 6 6-6 6"/></svg></button><button id="graphbtn" type="button" aria-label="消費グラフ" title="消費グラフ" onclick="openConsumption()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="M7 15v3M12 10v8M17 6v12"/></svg></button><button id="histbtn" type="button" aria-label="生成履歴" title="生成履歴" onclick="openGenHistory()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/></svg></button><button id="schedbtn" type="button" aria-label="スケジューラ" title="スケジューラ（時刻にAI指示／URLキック）" onclick="openScheduler()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5"/><path d="M5 3 2.5 5.5M19 3l2.5 2.5"/></svg></button><button id="wikibtn" type="button" aria-label="Wiki検索" title="Wiki検索（LLM Wiki）" onclick="openWikiSearch()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg></button><button id="userbtn" onclick="toggleUserMenu(event)"><span id="username"></span><span id="appversion" title="バージョン <?= htmlspecialchars($APP_VERSION,ENT_QUOTES) ?>"><?= htmlspecialchars($APP_VERSION) ?></span></button></div></aside>
<header><button id="leftpanelbtn" class="panelbtn" type="button" aria-label="左メニューを開閉" title="左メニュー" aria-controls="sidebar" aria-expanded="true" onclick="togglePanel('left')"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/></svg></button><button id="modebtn" type="button" aria-pressed="false" title="オープンモード／ローカルモード切替" onclick="toggleMode()">ローカル</button><span id="workers"></span><div id="telop" style="display:none" aria-hidden="true"><div id="telop_track"><span id="telop_text"></span></div></div><span id="claudequota"></span><span id="quota"></span><button id="rightpanelbtn" class="panelbtn" type="button" aria-label="右コンソールを開閉" title="右コンソール" aria-controls="console" aria-expanded="true" onclick="togglePanel('right')"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M15 4v16"/></svg></button></header>
<main>
<div id="login" class="card" style="display:none"><p id="loginmsg"></p>
<input type="text" id="user" placeholder="ユーザ名" autocomplete="username" autocapitalize="off" autocorrect="off" spellcheck="false" lang="en" onkeydown="loginKeydown(event)">
<input type="password" id="pw" placeholder="パスワード" autocomplete="current-password" autocapitalize="off" autocorrect="off" spellcheck="false" lang="en" onkeydown="loginKeydown(event)">
<button onclick="login()">ログイン</button></div>
<div id="app" style="display:none">
<div class="maincol">
<div class="card chathistory"><div id="chatlog"></div><div id="waitfx" class="waitfx" style="display:none" aria-hidden="true"></div></div>
<div class="card chatcompose"><div id="chatresize" role="separator" aria-orientation="horizontal" aria-label="入力欄の高さ" title="ドラッグで入力欄の高さ変更" tabindex="0"></div><div id="plusmenu" style="display:none"><button type="button" onclick="pickFile('file')">📄 ファイルをアップロード</button><button type="button" onclick="pickFile('image')">🖼 画像をアップロード</button></div><div id="attachments"></div><div id="voicestatus" role="status" aria-live="polite"></div><input type="file" id="fileinput" style="display:none" multiple><input type="file" id="imageinput" accept="image/*" style="display:none" multiple><div class="chatinput"><button class="iconbtn" type="button" aria-label="追加" title="追加" onclick="togglePlusMenu(event)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14"/><path d="M5 12h14"/></svg></button><textarea id="chatmsg" rows="1" onkeydown="chatKeydown(event)" oninput="autoChatHeight()"></textarea><select id="translang" style="display:none" aria-label="翻訳の出力言語" title="翻訳の出力言語" onchange="transLangChange()"><option value="auto">自動</option><option value="ja">日本語</option><option value="ko">韓国語</option><option value="en">英語</option></select><button class="iconbtn" id="micbtn" type="button" aria-label="音声入力" title="音声入力" aria-pressed="false" onclick="toggleVoice()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10a7 7 0 0 0 14 0"/><path d="M12 19v3"/></svg></button><button id="sendbtn" type="button" onclick="sendChatClick()" aria-label="送信" title="送信"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5"/><path d="m5 12 7-7 7 7"/></svg></button></div></div>
</div>
<aside id="console"><div id="rightresize" class="panelresize" role="separator" aria-orientation="vertical" aria-label="右コンソールの幅" title="ドラッグで右コンソールの幅変更（ダブルクリックで初期幅）" tabindex="0" aria-valuemin="200" aria-valuemax="680"></div><div id="status"></div><div id="mentions"></div><div id="diagbar"><button type="button" id="diagbtn" onclick="openDiag()">診断</button><span id="diagmode" style="display:none">調査中 <span id="diagmodeleft"></span><button type="button" onclick="stopDiagInvestigation()">停止</button></span></div><div id="consolelog"></div></aside>
</div></main>
<div id="settingsbackdrop" style="display:none"></div>
<div id="settings" class="card" role="dialog" aria-modal="true" style="display:none">
<div id="settings-scope"></div>
<div id="settings-cats">
<button type="button" class="setcat" onclick="showSettingsPane('display')"><span class="catlabel"><span class="caticon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8"/><path d="M12 17v4"/></svg></span><span>表示設定</span><span class="setscope">共通</span></span><span>›</span></button>
<button type="button" class="setcat" onclick="showSettingsPane('chat')"><span class="catlabel"><span class="caticon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></span><span>チャット担当設定</span><span class="setscope">プロジェクト</span></span><span>›</span></button>
<button type="button" class="setcat" onclick="showSettingsPane('image')"><span class="catlabel"><span class="caticon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg></span><span>画像設定</span><span class="setscope">定義は共通／選択はプロジェクト</span></span><span>›</span></button>
<button type="button" class="setcat" onclick="showSettingsPane('movie')"><span class="catlabel"><span class="caticon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M7 4v16"/><path d="M17 4v16"/><path d="M2 9h5"/><path d="M2 15h5"/><path d="M17 9h5"/><path d="M17 15h5"/></svg></span><span>ムービー設定</span><span class="setscope">プロジェクト</span></span><span>›</span></button>
<button type="button" class="setcat" onclick="showSettingsPane('input')"><span class="catlabel"><span class="caticon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="6" width="20" height="12" rx="2"/><path d="M6 10h.01M10 10h.01M14 10h.01M18 10h.01M6 14h.01M18 14h.01"/><path d="M9 14h6"/></svg></span><span>入力設定</span><span class="setscope">共通</span></span><span>›</span></button>
<button type="button" class="setcat" onclick="showSettingsPane('character')"><span class="catlabel"><span class="caticon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-6 8-6s8 2 8 6"/></svg></span><span>キャラクター設定</span><span class="setscope">名簿は共通／選択はプロジェクト</span></span><span>›</span></button>
<button type="button" class="setcat" onclick="showSettingsPane('bgm')"><span class="catlabel"><span class="caticon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg></span><span>BGM設定</span><span class="setscope">定義は共通／選択はプロジェクト</span></span><span>›</span></button>
<button type="button" class="setcat" onclick="showSettingsPane('story')"><span class="catlabel"><span class="caticon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg></span><span>ストーリー設定</span><span class="setscope">プロジェクト</span></span><span>›</span></button>
<button type="button" class="setcat" onclick="showSettingsPane('voice')"><span class="catlabel"><span class="caticon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10a7 7 0 0 0 14 0"/><path d="M12 19v3"/></svg></span><span>ボイス設定</span><span class="setscope">プロジェクト</span></span><span>›</span></button>
<button type="button" class="setcat" onclick="showSettingsPane('external')"><span class="catlabel"><span class="caticon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg></span><span>外部サービス連携</span><span class="setscope">ユーザーごと</span></span><span>›</span></button>
<?php if(is_operator()): ?><button type="button" class="setcat" onclick="showSettingsPane('persona')"><span class="catlabel"><span class="caticon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/></svg></span><span>ペルソナ</span><span class="setscope">共通</span></span><span>›</span></button><?php endif; ?>
</div>
<div id="settings-display" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane(null)">‹ 表示設定</button>
<label class="rangelabel"><span class="rangelabeltext">明るさ</span> <input type="range" id="set_brightness" min="50" max="150" step="1" value="100" oninput="onBrightnessInput(this)"> <span id="set_brightness_val">100%</span></label>
<label>フォント <select id="set_font_family" onchange="onFontFamilyChange(this)"><option value="sans">標準（ゴシック）</option><option value="yugothic">游ゴシック</option><option value="hiragino">ヒラギノ角ゴ</option><option value="meiryo">メイリオ</option><option value="mincho">明朝</option><option value="mono">等幅</option><option value="notosansjp">Noto Sans JP</option><option value="notoserifjp">Noto Serif JP</option><option value="notosansmono">Noto Sans Mono</option><option value="notosans">Noto Sans（欧文）</option><option value="notoserif">Noto Serif（欧文）</option><option value="notosansmonocjkjp">Noto Sans Mono CJK JP（日本語等幅）</option><option value="zenmarugothic">かわいい丸ゴ｜Zen Maru Gothic</option><option value="mplusrounded">かわいい丸ゴ｜M PLUS Rounded 1c</option><option value="kosugimaru">かわいい丸ゴ｜Kosugi Maru</option><option value="hachimarupop">かわいいポップ｜Hachi Maru Pop</option><option value="mochiypopone">かわいいポップ｜Mochiy Pop One</option><option value="kiwimaru">かわいい丸明朝｜Kiwi Maru</option><option value="yuseimagic">かわいい手書き｜Yusei Magic</option><option value="kaiseidecol">かわいいデコ明朝｜Kaisei Decol</option><option value="mplus1p">YouTubeテロップ｜M PLUS 1p</option><option value="bizudpgothic">YouTube・読みやすい｜BIZ UDPGothic</option><option value="delagothicone">極太テロップ｜Dela Gothic One</option><option value="darumadrop">極太ポップ｜Darumadrop One</option><option value="dotgothic16">ドット絵｜DotGothic16</option><option value="kleeone">手書き教科書｜Klee One</option><option value="yomogi">手書き｜Yomogi</option><option value="zenkurenaido">手書き｜Zen Kurenaido</option><option value="yujisyuku">毛筆｜Yuji Syuku（佑字 肅）</option><option value="yujiboku">毛筆｜Yuji Boku（佑字 朴）</option><option value="yujimai">毛筆｜Yuji Mai（佑字 舞）</option><option value="newtegomin">毛筆・手紙｜New Tegomin</option><option value="reggaeone">毛筆ポップ｜Reggae One</option><option value="rampartone">毛筆ポップ｜Rampart One</option><option value="shipporiminchob1">相撲・極太明朝｜Shippori Mincho B1</option><option value="zenoldmincho">相撲・重厚明朝｜Zen Old Mincho</option></select></label>
<label class="rangelabel"><span class="rangelabeltext">文字サイズ</span> <input type="range" id="set_font_size" min="12" max="24" step="1" value="16" oninput="onFontSizeInput(this)"> <input type="number" id="set_font_size_num" min="12" max="24" step="1" value="16" style="width:64px" oninput="onFontSizeNumInput(this)" onchange="onFontSizeNumChange(this)" aria-label="フォントサイズ（数値入力）">px</label>
<div><label>フォントの色 <input type="color" id="set_font_color" oninput="onFontColorInput(this)"></label> <button type="button" onclick="onFontColorReset()">既定に戻す</button></div>
<div><label><input type="checkbox" id="set_telop_enabled" onchange="telopApply(this.checked)"> テロップ</label></div>
<label>待ち時間アニメーション <select id="set_waitfx_interval" aria-label="切替間隔" onchange="wfxIntervalChanged(this)"><option value="5">5秒</option><option value="10">10秒</option><option value="15" selected>15秒</option><option value="20">20秒</option><option value="30">30秒</option><option value="45">45秒</option><option value="60">60秒</option><option value="90">90秒</option><option value="120">120秒</option><option value="180">180秒</option></select> <select id="set_waitfx_effect" style="display:none"><option value="random">ランダム</option><option value="wheat">麦の穂</option><option value="fumie">麦踏み</option><option value="moonorbit">月と星の周回</option><option value="dots">三点ドット</option><option value="ring">円環</option><option value="dualring">二重リング</option><option value="particles">粒子の集合</option><option value="ripple">波紋</option><option value="bubbles">泡</option><option value="hourglass">砂時計</option><option value="grid">グリッド</option><option value="equalizer">イコライザー</option><option value="morph">モーフィング</option><option value="dice">サイコロ</option><option value="cat">猫</option><option value="coffee">コーヒーの湯気</option><option value="daynight">太陽と月</option><option value="season">季節</option><option value="paperplane">紙飛行機</option><option value="senkohanabi">線香花火</option><option value="kazaguruma">風車</option><option value="daruma">だるま落とし</option><option value="fuurin">風鈴</option><option value="taketombo">竹蜻蛉</option><option value="sasabune">笹舟</option></select></label>
<div id="wfxpicker" class="wfxpicker" role="listbox" aria-label="待ち時間アニメーション"></div>
<div id="set_font_preview" style="margin:12px 0;padding:12px;border:1px solid #475569;border-radius:8px">あいうえお漢字 ABC abc 123</div>
</div>
<div id="settings-chat" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane(null)">‹ チャット担当設定</button>
<label>視点数 <select id="set_viewpoints"><option value="1">1視点</option><option value="2">2視点</option><option value="3">3視点</option><option value="5">5視点</option></select></label>
<label>議論ラウンド数 <select id="set_rounds"><option value="1">1</option><option value="2">2</option><option value="3">3</option></select></label>
<label>回答文字数上限 <input type="number" id="set_cap" min="500" max="10000" step="500"></label>
</div>
<div id="settings-image" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane(null)">‹ 画像設定</button>
<button type="button" class="setcat" onclick="showSettingsPane('image-new')"><span>新規テンプレート作成</span><span>›</span></button>
<button type="button" class="setcat" onclick="showSettingsPane('image-list')"><span>既存テンプレート選択</span><span>›</span></button>
<button type="button" class="setcat" onclick="showSettingsPane('image-touch')"><span>タッチ選択</span><span>›</span></button>
</div>
<div id="settings-image-touch" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane('image')">‹ タッチ選択</button>
<div id="touch_list"></div>
<label>元タッチ <select id="touch_import"></select></label>
<button type="button" onclick="importTouch()">インポート</button>
<label>名前 <input type="text" id="touch_name" maxlength="40" placeholder="タッチ名"></label>
<label>プロンプト説明 <textarea id="touch_prompt" rows="3" maxlength="500" placeholder="style prompt"></textarea></label>
<button type="button" onclick="createTouch()">追加して選択</button>
</div>
<div id="settings-image-new" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane('image')">‹ 新規テンプレート作成</button>
<label>名前 <input type="text" id="tpl_name" maxlength="40" placeholder="テンプレート名"></label>
<label>縦横比 <select id="tpl_ratio" onchange="calcTplSize()">
<option value="1:1">1:1</option><option value="16:9" selected>16:9</option><option value="9:16">9:16</option>
<option value="4:3">4:3</option><option value="3:4">3:4</option><option value="3:2">3:2</option>
<option value="2:3">2:3</option><option value="21:9">21:9</option></select></label>
<label>サイズ（長辺） <select id="tpl_long" onchange="calcTplSize()">
<option value="1024">1024px</option><option value="1536">1536px</option>
<option value="1920" selected>1920px</option><option value="2048">2048px</option><option value="2560">2560px</option></select></label>
<label>幅 <input type="number" id="tpl_w" min="256" max="4096" step="2" value="1920"> × 高さ <input type="number" id="tpl_h" min="256" max="4096" step="2" value="1080"> px</label>
<button type="button" onclick="createTemplate()">作成して選択</button>
</div>
<div id="settings-image-list" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane('image')">‹ 既存テンプレート選択</button>
<div id="tpl_list"></div>
</div>
<div id="settings-movie" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane(null)">‹ ムービー設定</button>
<label>全体の尺 <input type="number" id="set_movie_duration" min="1" max="3600" step="1"> 秒</label>
<label>字幕 <select id="set_movie_subtitles"><option value="1">オン</option><option value="0">オフ</option></select></label><label>字幕フォント <select id="set_movie_subtitle_font"><option value="">標準</option><option value="notosansjp">Noto Sans JP</option><option value="notoserifjp">Noto Serif JP</option><option value="notosansmono">Noto Sans Mono</option><option value="notosans">Noto Sans（欧文）</option><option value="notoserif">Noto Serif（欧文）</option><option value="notosansmonocjkjp">Noto Sans Mono CJK JP（日本語等幅）</option><option value="zenmarugothic">かわいい丸ゴ｜Zen Maru Gothic</option><option value="mplusrounded">かわいい丸ゴ｜M PLUS Rounded 1c</option><option value="kosugimaru">かわいい丸ゴ｜Kosugi Maru</option><option value="hachimarupop">かわいいポップ｜Hachi Maru Pop</option><option value="mochiypopone">かわいいポップ｜Mochiy Pop One</option><option value="kiwimaru">かわいい丸明朝｜Kiwi Maru</option><option value="yuseimagic">かわいい手書き｜Yusei Magic</option><option value="kaiseidecol">かわいいデコ明朝｜Kaisei Decol</option><option value="mplus1p">YouTubeテロップ｜M PLUS 1p</option><option value="bizudpgothic">YouTube・読みやすい｜BIZ UDPGothic</option><option value="delagothicone">極太テロップ｜Dela Gothic One</option><option value="darumadrop">極太ポップ｜Darumadrop One</option><option value="dotgothic16">ドット絵｜DotGothic16</option><option value="kleeone">手書き教科書｜Klee One</option><option value="yomogi">手書き｜Yomogi</option><option value="zenkurenaido">手書き｜Zen Kurenaido</option><option value="yujisyuku">毛筆｜Yuji Syuku（佑字 肅）</option><option value="yujiboku">毛筆｜Yuji Boku（佑字 朴）</option><option value="yujimai">毛筆｜Yuji Mai（佑字 舞）</option><option value="newtegomin">毛筆・手紙｜New Tegomin</option><option value="reggaeone">毛筆ポップ｜Reggae One</option><option value="rampartone">毛筆ポップ｜Rampart One</option><option value="shipporiminchob1">相撲・極太明朝｜Shippori Mincho B1</option><option value="zenoldmincho">相撲・重厚明朝｜Zen Old Mincho</option></select></label>
<button type="button" onclick="openMovieEdit()">ムービー編集モードを開く</button>
</div>
<div id="settings-input" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane(null)">‹ 入力設定</button>
<label>送信方法 <select id="set_send_mode" onchange="onSendModeChange(this)"><option value="enter">改行（Enter）で実行</option><option value="button">矢印ボタンで実行</option></select></label>
</div>
<div id="settings-character" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane(null)">‹ キャラクター設定</button>
<div id="character_list"></div>
<label>名前（必須） <input type="text" id="character_name" maxlength="40" placeholder="キャラクター名"></label>
<label>見た目プリセット <select id="character_appearance_preset"></select></label>
<label>見た目カスタム <textarea id="character_appearance_custom" rows="3" maxlength="1000" placeholder="髪・瞳・体格・衣装・固有特徴など"></textarea></label>
<label>参考画像（アセット） <select id="character_reference_asset"><option value="">なし</option></select></label>
<label>音声プリセット <select id="character_voice_preset"></select></label>
<label>音声カスタム <textarea id="character_voice_custom" rows="2" maxlength="1000" placeholder="声質・高低・話速・口調など"></textarea></label>
<label>音声の提供元 <select id="character_voice_provider" onchange="onCharVoiceProvider()"><option value="edge">edge-tts（従来）</option><option value="voicevox">VOICEVOX</option></select></label>
<label id="character_voicevox_row" style="display:none">VOICEVOX音声 <select id="character_voicevox_style"></select></label>
<div><button type="button" onclick="generateCharacterVoice()">この音声で生成して試聴</button> <span id="character_voice_msg" role="status"></span></div>
<label>演技・振る舞い／維持したい特徴 <textarea id="character_acting" rows="2" maxlength="1000"></textarea></label>
<label>性格 <textarea id="character_personality" rows="2" maxlength="1000" placeholder="性格・人柄など"></textarea></label>
<label>プロフィール <textarea id="character_profile" rows="2" maxlength="1000" placeholder="年齢・職業・趣味など"></textarea></label>
<label>管理メモ（生成対象外） <textarea id="character_memo" rows="2" maxlength="1000"></textarea></label>
<button type="button" id="character_save_btn" onclick="createCharacter()">追加して選択</button>
</div>
<div id="settings-bgm" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane(null)">‹ BGM設定</button>
<div id="bgm_list"></div>
<label>元プリセット <select id="bgm_import"></select></label>
<button type="button" onclick="importBgm()">インポート</button>
<label>名前 <input type="text" id="bgm_name" maxlength="40" placeholder="BGM名"></label>
<label>プロンプト説明 <textarea id="bgm_prompt" rows="3" maxlength="500" placeholder="ジャンル・ムード・テンポ・楽器など"></textarea></label>
<button type="button" onclick="createBgm()">追加して選択</button>
</div>
<div id="settings-story" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane(null)">‹ ストーリー設定</button>
<label>演出プリセット <select id="story_preset" onchange="applyStoryPreset()"><option>おまかせ</option><option>映画風</option><option>ドラマ風</option><option>CM風</option><option>MV風</option><option>ドキュメンタリー風</option><option>解説風</option><option>カスタム</option></select></label>
<label>カット割り <select id="story_cut" onchange="storyCustom()"><option>自動</option><option>ゆったり</option><option>標準</option><option>テンポ重視</option><option>カット数指定</option></select></label>
<label>カット数 <input type="number" id="story_cut_count" min="1" max="200" step="1" value="12"> カット</label>
<label>ショット構成 <select id="story_shot" onchange="storyCustom()"><option>自動</option><option>バランス</option><option>引き中心</option><option>寄り中心</option></select></label>
<label>カメラワーク <select id="story_camera" onchange="storyCustom()"><option>自動</option><option>固定</option><option>控えめ</option><option>標準</option><option>ダイナミック</option></select></label>
<div>登場キャラクター（0〜2人）<div id="story_characters"></div></div>
<label>構図・演出指示 <textarea id="story_direction" rows="4" maxlength="2000" placeholder="構図・アングル・被写体配置・演出上の制約など"></textarea></label>
</div>
<div id="settings-voice" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane(null)">‹ ボイス設定</button>
<label>ボイスプリセット <select id="voice_preset"><option>未指定</option><option>発話なし</option><option>佐藤 健一（大人・男性）</option><option>鈴木 美咲（大人・女性）</option><option>高橋 翔（ヤング・男性）</option><option>田中 葵（ヤング・女性）</option><option>伊藤 蓮（学生・男子）</option><option>渡辺 結衣（学生・女子）</option><option>山本 颯太（子供・男の子）</option><option>中村 ひまり（子供・女の子）</option><option>男性・低音</option><option>女性・落ち着き</option><option>中性的</option><option>機械音声</option><option>カスタムのみ</option></select></label>
<label>ボイスカスタム <textarea id="voice_custom" rows="3" maxlength="1000" placeholder="声質・高低・口調・演技など"></textarea></label>
<label class="rangelabel"><span class="rangelabeltext">話速</span> <input type="range" id="voice_speed" min="0.5" max="2" step="0.1" value="1" oninput="document.getElementById('voice_speed_val').textContent=(Number.isFinite(strictNumStr(this.value))?strictNumStr(this.value):1).toFixed(1)+'倍'" /* jsStoryVoiceNumStrict */> <span id="voice_speed_val">1.0倍</span></label>
<button type="button" onclick="auditionVoice()">試聴</button>
<h4>音声生成</h4>
<label>生成テキスト <textarea id="voice_gen_text" rows="3" maxlength="1000" placeholder="読み上げたい文章"></textarea></label>
<button type="button" id="voice_gen_btn" onclick="generateVoice()">生成</button> <span id="voice_gen_msg" role="status"></span>
<div id="voice_gen_out" style="display:none;margin-top:8px"><audio id="voice_gen_audio" controls style="width:100%"></audio><a id="voice_gen_dl" href="#" download>ダウンロード</a></div>
<div id="voice_gen_list" style="margin-top:10px"></div>
</div>
<div id="settings-external" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane(null)">‹ 外部サービス連携</button>
<div id="external_user" style="padding:2px 12px 10px;opacity:.75"></div>
<div id="external_list"></div>
</div>
<?php if(is_operator()): ?><div id="settings-persona" class="setpane" style="display:none">
<button type="button" class="setback" onclick="showSettingsPane(null)">‹ ペルソナ</button>
<label>栞のモデル <select id="set_persona_model"><option value="local">ローカル（Qwen4）</option><option value="codex">Codex</option></select></label>
</div><?php endif; ?>
<div class="setfoot"><button type="button" onclick="closeSettings()">変更しないで終了</button> <button type="button" onclick="saveSettings()">保存して終了</button> <span id="setmsg"></span></div>
</div>
<div id="assetbackdrop" style="display:none" onclick="closeAssets()"></div><div id="assets" class="card" role="dialog" aria-modal="true" style="display:none"><button class="closebtn" type="button" aria-label="閉じる" onclick="closeAssets()">×</button><div id="assetdrop" role="button" tabindex="0" title="クリックでアップロード／ドラッグ＆ドロップ／Ctrl+Vで追加">＋ アセット追加（アップロード・ドロップ・Ctrl+V）</div><input type="file" id="assetinput" accept="image/png,image/jpeg,image/webp,image/gif" multiple style="display:none"><div id="asset_list"></div></div>
<div id="memberbackdrop" style="display:none" onclick="closeMembers()"></div><div id="members" class="card" role="dialog" aria-modal="true" style="display:none"><button class="closebtn" type="button" aria-label="閉じる" onclick="closeMembers()">×</button><div id="member_title" style="font-weight:bold;margin-bottom:6px"></div><div id="member_list"></div><div id="memberinvite"><input type="text" id="member_invite_name" maxlength="64" placeholder="招待するアカウント名" onkeydown="if(event.key==='Enter'&&!event.isComposing)inviteMember()"><button type="button" onclick="inviteMember()">招待</button></div><div id="member_actions"></div></div>


<div id="vibemode" class="card" role="dialog" aria-modal="true" aria-label="バイブコーディング" style="display:none">
<div class="vibehead"><strong>🛠 つくる</strong>
<select id="vibe_repo" aria-label="対象レポジトリ"><option value="">現在のプロジェクト</option></select>
<label><input type="checkbox" id="vibe_careful" onchange="lsSet('magiVibeCareful',this.checked?'1':'0')"> 毎回計画を確認</label>
<span id="vibe_msg" role="status"></span>
<button type="button" style="margin-left:auto" onclick="closeVibe()">閉じる</button></div>
<div class="vibesteps"><span class="vibestep" id="vibe_step_plan">① 相談</span><span class="vibestep" id="vibe_step_build">② 制作中</span><span class="vibestep" id="vibe_step_confirm">③ 確認</span></div>
<div class="vibegrid"><div>
<div class="vibeactions" style="margin:0 0 8px">
<button type="button" onclick="vibeTemplate('ホームページを作って。')">🌐 ホームページ</button>
<button type="button" onclick="vibeTemplate('管理画面を作って。')">📋 管理画面</button>
<button type="button" onclick="vibeTemplate('不具合を直して。症状: ')">🐛 不具合修正</button>
<button type="button" onclick="vibeTemplate('見た目を変えて。')">✨ 見た目変更</button></div>
<textarea id="vibe_prompt" rows="4" maxlength="4000" placeholder="どんなものを作りたい？"></textarea>
<div class="vibeactions"><button type="button" id="vibe_start" onclick="vibeStart()">これで作る</button></div>
<div id="vibe_plan" class="vibeplan" style="display:none;margin-top:10px"></div>
<div class="vibeactions" id="vibe_approve" style="display:none">
<button type="button" id="vibe_approve_btn" onclick="vibeAction('approve_plan')">✓ これで作る</button>
<button type="button" onclick="vibeAction('discard')">破棄</button></div>
<div class="vibeactions" id="vibe_confirm" style="display:none">
<button type="button" id="vibe_apply_btn" onclick="vibeAction('approve_apply')">✓ 反映を承認</button>
<button type="button" id="vibe_revise_btn" onclick="vibeRevise()">修正を頼む</button>
<button type="button" onclick="vibeAction('discard')">変更を破棄</button></div>
<textarea id="vibe_note" rows="2" maxlength="2000" placeholder="修正指示" style="display:none;margin-top:8px"></textarea>
<div class="vibehist" id="vibe_hist"></div>
</div><div>
<div class="vibetabs">
<button type="button" class="vibetab on" data-vtab="preview" onclick="vibeTab('preview')">👁 プレビュー</button>
<button type="button" class="vibetab" data-vtab="diff" onclick="vibeTab('diff')">± 変更内容</button>
<button type="button" class="vibetab" data-vtab="log" onclick="vibeTab('log')">✓ テスト・ログ</button>
<button type="button" class="vibetab" data-vtab="workers" onclick="vibeTab('workers')">⬡ ワーカー</button></div>
<div id="vibe_pane" class="vibepane">まだありません</div>
</div></div></div>
<div id="repobackdrop" style="display:none" onclick="closeRepoView()"></div><div id="repoview" class="card" role="dialog" aria-modal="true" aria-label="レポジトリビュー" style="display:none"><button class="closebtn" type="button" aria-label="閉じる" onclick="closeRepoView()">×</button><h3>レポジトリ</h3><input type="text" id="repo_filter" placeholder="絞り込み" oninput="renderRepos()"><div id="repo_body"></div></div>
<div id="wikibackdrop" style="display:none" onclick="closeWikiSearch()"></div><div id="wikisearch" class="card" role="dialog" aria-modal="true" aria-label="Wiki検索" style="display:none"><button class="closebtn" type="button" aria-label="閉じる" onclick="closeWikiSearch()">×</button><h3>Wiki検索</h3>
<div class="wikisearchrow"><button type="button" onclick="wikiProposals()">提案一覧</button><input type="search" id="wiki_q" maxlength="100" placeholder="LLM Wikiを検索（空白区切りでAND）" aria-label="Wiki検索キーワード" oninput="wikiSearchInput(event)" oncompositionend="wikiSearchInput()" onkeydown="wikiSearchKeydown(event)"><button type="button" onclick="loadWikiSearch()">検索</button></div>
<div id="wiki_count"></div><div id="wiki_body"></div></div>
<div id="calendarbackdrop" style="display:none" onclick="closeCalendar()"></div><div id="calendar" class="card" role="dialog" aria-modal="true" aria-label="Googleカレンダー" style="display:none"><button class="closebtn" type="button" aria-label="閉じる" onclick="closeCalendar()">×</button><h3>Googleカレンダー</h3><div id="calendar_body"></div></div>
<div id="genhistbackdrop" style="display:none" onclick="closeGenHistory()"></div><div id="genhist" class="card" role="dialog" aria-modal="true" aria-label="生成履歴" style="display:none"><button class="closebtn" type="button" aria-label="閉じる" onclick="closeGenHistory()">×</button><h3>生成履歴</h3>
<div class="ghfilter">
<label>種別 <select id="gh_kind" onchange="loadGenHistory()"><option value="all">すべて</option><option value="image">画像</option><option value="voice">音声</option><option value="movie">動画</option></select></label>
<label>開始 <input type="datetime-local" id="gh_from" step="60"></label>
<span aria-hidden="true">〜</span>
<label>終了 <input type="datetime-local" id="gh_to" step="60"></label>
<button type="button" onclick="loadGenHistory()">絞り込み</button>
</div>
<div class="ghpresets">
<button type="button" onclick="ghPreset('today')">今日</button>
<button type="button" onclick="ghPreset(7)">7日間</button>
<button type="button" onclick="ghPreset(30)">30日間</button>
<button type="button" onclick="ghPreset(0)">全期間</button>
<span id="genhist_count"></span>
</div>
<div id="genhist_body"></div></div><div id="diagbackdrop" style="display:none" onclick="closeDiag()"></div><div id="diag" class="card" role="dialog" aria-modal="true" aria-label="診断" style="display:none"><button class="closebtn" type="button" aria-label="閉じる" onclick="closeDiag()">×</button><h3>診断</h3><div class="diagsec">端末内</div><div id="diag_local"></div><div class="diagrow"><button type="button" onclick="diagSendSelected()">選択を送信</button><button type="button" onclick="diagClearLocal()">端末内を消去</button><button type="button" id="diag_inv_btn" onclick="startDiagInvestigation()">調査モード開始（10分）</button></div><div class="diagsec">サーバ保存</div><div id="diag_remote"></div><div class="diagrow"><button type="button" onclick="diagRequestStored()">再読込</button><button type="button" onclick="diagClearRemote()">サーバ側を全削除</button></div><div id="diag_stats"></div></div><div id="consumptionbackdrop" style="display:none" onclick="closeConsumption()"></div><div id="consumption" class="card" role="dialog" aria-modal="true" aria-label="消費グラフ" style="display:none"><button class="closebtn" type="button" aria-label="閉じる" onclick="closeConsumption()">×</button><h3>消費</h3><div class="consranges"><button type="button" data-range="24h" onclick="setConsumptionRange('24h')">24時間</button><button type="button" data-range="7d" onclick="setConsumptionRange('7d')">7日</button><button type="button" data-range="30d" onclick="setConsumptionRange('30d')">30日</button><button type="button" onclick="loadConsumption()">↻</button></div><div id="cons_summary" class="conssummary"></div><div class="conschart"><canvas id="cons_chart_tasks"></canvas></div><div class="conschart"><canvas id="cons_chart_credits"></canvas></div><div class="conschart"><canvas id="cons_chart_chars"></canvas></div><div id="cons_models" class="conssummary"></div><div id="cons_msg"></div></div>
<div id="schedulerbackdrop" style="display:none" onclick="closeScheduler()"></div><div id="scheduler" class="card" role="dialog" aria-modal="true" aria-label="スケジューラ" style="display:none"><button class="closebtn" type="button" aria-label="閉じる" onclick="closeScheduler()">×</button><h3>スケジューラ</h3>
<div class="schedform">
<label>名前<input type="text" id="sched_name" maxlength="80" placeholder="例: 朝の確認"></label>
<label>種別<select id="sched_action" onchange="schedActionChange()"><option value="ai">AIに指示</option><option value="url">URLをキック</option></select></label>
<label class="wide" id="sched_prompt_wrap">指示<textarea id="sched_prompt" rows="3" maxlength="10000" placeholder="時間になったらAIに実行させる指示"></textarea></label>
<label class="wide" id="sched_url_wrap" style="display:none">URL<input type="url" id="sched_url" maxlength="2000" placeholder="https://example.com/hook"></label>
<label id="sched_method_wrap" style="display:none">メソッド<select id="sched_method"><option>GET</option><option>POST</option></select></label>
<label id="sched_body_wrap" style="display:none">本文（POST）<input type="text" id="sched_body" maxlength="10000" placeholder='{"key":"value"}'></label>
<label>繰り返し<select id="sched_repeat" onchange="schedRepeatChange()"><option value="once">1回だけ</option><option value="daily">毎日</option><option value="weekly">毎週</option><option value="interval">間隔</option></select></label>
<label id="sched_project_wrap">プロジェクト<select id="sched_project"></select></label>
<label id="sched_datetime_wrap">実行日時<input type="datetime-local" id="sched_datetime" step="60"></label>
<label id="sched_time_wrap" style="display:none">時刻<input type="time" id="sched_time" value="07:00"></label>
<label id="sched_interval_wrap" style="display:none">間隔（分）<input type="number" id="sched_interval" min="5" max="10080" step="5" value="60"></label>
<div class="wide" id="sched_week_wrap" style="display:none"><div class="schedweek" id="sched_week"></div></div>
<label style="flex-direction:row;align-items:center;gap:6px"><input type="checkbox" id="sched_enabled" checked style="width:auto"> 有効</label>
<div style="display:flex;gap:8px;align-items:center"><button type="button" id="sched_save" onclick="saveSchedule()">追加</button><button type="button" id="sched_cancel" onclick="resetSchedForm()" style="display:none">編集をやめる</button></div>
<div class="wide" id="sched_msg" role="status"></div>
</div>
<div id="sched_list"></div></div>
<div id="asseteditorbackdrop" style="display:none" onclick="closeAssetEditor()"></div>
<div id="asseteditor" class="card" role="dialog" aria-modal="true" aria-label="アセット編集" style="display:none">
<button class="closebtn" type="button" aria-label="閉じる" onclick="closeAssetEditor()">×</button>
<h3 id="ae_title">アセット編集</h3>
<div class="ae-body">
<div class="ae-stage" id="ae_stage"><canvas id="ae_base"></canvas><canvas id="ae_mask"></canvas></div>
<div class="ae-tools">
<fieldset><legend>インペインティング</legend>
<div class="ae-row">
<button type="button" id="ae_tool_brush" aria-pressed="true" onclick="aeSetTool('brush')">マスク筆</button>
<button type="button" id="ae_tool_eraser" aria-pressed="false" onclick="aeSetTool('eraser')">消しゴム</button>
<button type="button" onclick="aeClearMask()">マスク消去</button>
<button type="button" onclick="aeUndo()">戻す</button>
</div>
<label><span>筆サイズ</span><input type="range" id="ae_brush" min="4" max="240" step="2" value="48"><span id="ae_brush_val" style="flex:none">48</span></label>
<textarea id="ae_prompt" rows="3" maxlength="2000" placeholder="マスクした部分を何に変えるか（例: 赤い傘を持たせる）"></textarea>
<button type="button" id="ae_inpaint_btn" onclick="aeInpaint()">インペインティング生成</button>
</fieldset>
<fieldset><legend>画像加工</legend>
<label><span>明るさ</span><input type="range" id="ae_bright" min="40" max="180" value="100" oninput="aePreviewFilter()"></label>
<label><span>コントラスト</span><input type="range" id="ae_contrast" min="40" max="180" value="100" oninput="aePreviewFilter()"></label>
<label><span>彩度</span><input type="range" id="ae_saturate" min="0" max="250" value="100" oninput="aePreviewFilter()"></label>
<label><span>色相</span><input type="range" id="ae_hue" min="-180" max="180" value="0" oninput="aePreviewFilter()"></label>
<div class="ae-row">
<button type="button" onclick="aeApplyFilter()">加工を適用</button>
<button type="button" onclick="aeResetFilter()">リセット</button>
</div>
<div class="ae-row">
<button type="button" onclick="aePresetFilter('grayscale(1)')">モノクロ</button>
<button type="button" onclick="aePresetFilter('sepia(.8)')">セピア</button>
<button type="button" onclick="aePresetFilter('invert(1)')">反転</button>
</div>
<div class="ae-row">
<button type="button" onclick="aeTransform('rotl')">左回転</button>
<button type="button" onclick="aeTransform('rotr')">右回転</button>
<button type="button" onclick="aeTransform('fliph')">左右反転</button>
<button type="button" onclick="aeTransform('flipv')">上下反転</button>
</div>
</fieldset>
<fieldset><legend>保存</legend>
<input type="text" id="ae_name" maxlength="80" placeholder="名前なし">
<div class="ae-row">
<button type="button" onclick="aeSaveAsset()">新規アセットとして保存</button>
<button type="button" onclick="aeDownload()">ダウンロード</button>
</div>
<div id="ae_status" role="status" aria-live="polite"></div>
</fieldset>
</div>
</div>
</div>

<div id="moviebackdrop" style="display:none" onclick="closeMovieEdit()"></div>
<div id="movieedit" class="card" role="dialog" aria-modal="true" aria-label="ムービー編集" style="display:none">
<div class="mehead"><strong>ムービー編集</strong>
<input type="text" id="me_title" maxlength="80" placeholder="タイトル" oninput="meDirty()">
<select id="me_aspect" onchange="meAspectChange()" aria-label="縦横比"><option>16:9</option><option>9:16</option><option>1:1</option><option>4:3</option><option>3:4</option><option>21:9</option></select>
<span class="metotal" id="me_total"></span>
<button type="button" onclick="saveMovieEdit()">保存</button><button type="button" id="me_render_btn" onclick="meRenderRemotion()">Remotionで最終出力</button>
<button type="button" onclick="closeMovieEdit()">閉じる</button></div>
<div id="mestage"><div class="melayer" id="me_layer_a"></div><div class="melayer" id="me_layer_b" style="display:none"></div><div class="mecutno" id="me_cutno"></div><div id="medialogue" style="display:none"></div></div>
<div id="metransport"><button type="button" id="me_play" onclick="meTogglePlay()">▶ 再生</button><button type="button" onclick="meStop()">■ 停止</button><div id="meprogress"><div id="meprogress_fill"></div></div><span class="metotal" id="me_clock">0.0 / 0.0秒</span></div>
<div id="metimeline"></div>
<div class="meactions"><input type="text" id="me_ai_instruction" maxlength="2000" placeholder="AI自動編集の指示（例: 缶コーヒーのCM風に30秒）" style="flex:1;min-width:200px"><button type="button" id="me_ai_btn" onclick="meAiRender()">AI自動編集→Remotion出力</button><span id="me_render_msg"></span></div><div id="me_render_out" style="display:none;margin-top:8px"><video id="me_render_video" controls playsinline style="width:100%;max-height:46dvh;background:#000;border-radius:10px"></video><div style="margin-top:6px"><a id="me_render_dl" href="#" download>最終動画をダウンロード</a></div></div><div class="meactions"><button type="button" onclick="meAddCut()">＋ カット追加</button><button type="button" onclick="meDupCut()">複製</button><button type="button" onclick="meDelCut()">削除</button><button type="button" onclick="meMoveCut(-1)">← 前へ</button><button type="button" onclick="meMoveCut(1)">後へ →</button><span id="me_msg"></span></div>
<div id="mecuteditor">
<label>画像（アセット） <select id="me_asset" onchange="meField('asset',this.value)"><option value="">なし</option></select></label>
<label>尺 <span id="me_dur_val"></span><input type="range" id="me_duration" min="0.5" max="60" step="0.5" oninput="meField('duration',strictNumStr(this.value))" /* jsMeFieldNumStrict */></label>
<div class="mewipewrap"><span>ワイプパターン（次カットへの切替）</span><div id="me_wipe_menu" role="listbox" aria-label="ワイプパターン"></div></div>
<label>ワイプ時間 <span id="me_trans_val"></span><input type="range" id="me_transition_sec" min="0" max="3" step="0.1" oninput="meField('transition_sec',strictNumStr(this.value))" /* jsMeFieldNumStrict */></label>
<label>セリフ <textarea id="me_dialogue" rows="2" maxlength="200" placeholder="字幕・セリフ" oninput="meField('dialogue',this.value)"></textarea></label>
<label>セリフのフォント <select id="me_dialogue_font" onchange="meField('dialogue_font',this.value)"><option value="">字幕設定に従う</option><option value="standard">標準</option><option value="notosansjp">Noto Sans JP</option><option value="notoserifjp">Noto Serif JP</option><option value="notosansmono">Noto Sans Mono</option><option value="notosans">Noto Sans（欧文）</option><option value="notoserif">Noto Serif（欧文）</option><option value="notosansmonocjkjp">Noto Sans Mono CJK JP（日本語等幅）</option><option value="zenmarugothic">かわいい丸ゴ｜Zen Maru Gothic</option><option value="mplusrounded">かわいい丸ゴ｜M PLUS Rounded 1c</option><option value="kosugimaru">かわいい丸ゴ｜Kosugi Maru</option><option value="hachimarupop">かわいいポップ｜Hachi Maru Pop</option><option value="mochiypopone">かわいいポップ｜Mochiy Pop One</option><option value="kiwimaru">かわいい丸明朝｜Kiwi Maru</option><option value="yuseimagic">かわいい手書き｜Yusei Magic</option><option value="kaiseidecol">かわいいデコ明朝｜Kaisei Decol</option><option value="mplus1p">YouTubeテロップ｜M PLUS 1p</option><option value="bizudpgothic">YouTube・読みやすい｜BIZ UDPGothic</option><option value="delagothicone">極太テロップ｜Dela Gothic One</option><option value="darumadrop">極太ポップ｜Darumadrop One</option><option value="dotgothic16">ドット絵｜DotGothic16</option><option value="kleeone">手書き教科書｜Klee One</option><option value="yomogi">手書き｜Yomogi</option><option value="zenkurenaido">手書き｜Zen Kurenaido</option><option value="yujisyuku">毛筆｜Yuji Syuku（佑字 肅）</option><option value="yujiboku">毛筆｜Yuji Boku（佑字 朴）</option><option value="yujimai">毛筆｜Yuji Mai（佑字 舞）</option><option value="newtegomin">毛筆・手紙｜New Tegomin</option><option value="reggaeone">毛筆ポップ｜Reggae One</option><option value="rampartone">毛筆ポップ｜Rampart One</option><option value="shipporiminchob1">相撲・極太明朝｜Shippori Mincho B1</option><option value="zenoldmincho">相撲・重厚明朝｜Zen Old Mincho</option></select></label><label>セリフの位置 <select id="me_dialogue_pos" onchange="meField('dialogue_pos',this.value)"><option value="bottom">下中央</option><option value="top">上中央</option><option value="center">中央</option><option value="bottom-left">左下</option><option value="bottom-right">右下</option><option value="top-left">左上</option><option value="top-right">右上</option></select></label>
<label>セリフのカラー <span class="mecolors">文字 <input type="color" id="me_dialogue_color" oninput="meField('dialogue_color',this.value)"> 背景 <input type="color" id="me_dialogue_bg" oninput="meField('dialogue_bg',this.value)"></span></label>
<label>セリフの影・縁取り <span class="mecolors">影 <input type="checkbox" id="me_dialogue_shadow" onchange="meField('dialogue_shadow',this.checked)"> <input type="color" id="me_dialogue_shadow_color" oninput="meField('dialogue_shadow_color',this.value)"> 縁取り <input type="checkbox" id="me_dialogue_outline" onchange="meField('dialogue_outline',this.checked)"> <input type="color" id="me_dialogue_outline_color" oninput="meField('dialogue_outline_color',this.value)"></span></label>
<label>背景の不透明度 <span id="me_op_val"></span><input type="range" id="me_dialogue_bg_opacity" min="0" max="1" step="0.05" oninput="meField('dialogue_bg_opacity',strictNumStr(this.value))" /* jsMeFieldNumStrict */></label>
<label>文字サイズ <span id="me_size_val"></span><input type="range" id="me_dialogue_size" min="12" max="72" step="1" oninput="meField('dialogue_size',strictNumStr(this.value))" /* jsMeFieldNumStrict */></label>
</div>
</div>
<div id="imgmenu" style="display:none"><button type="button" onclick="copyImage()">クリップボードにコピー</button><button type="button" onclick="downloadImage()">ダウンロード</button><button type="button" onclick="saveAsset()">アセットに保存</button></div>
<script>
let csrf='';
let uniqueSeq=0;
function uniqueId(p){return p+Date.now().toString(36)+'-'+(++uniqueSeq).toString(36)+Math.random().toString(36).slice(2,8);}
const SPA_VERSION=<?= json_encode($SPA_VERSION,JSON_INVALID_UTF8_SUBSTITUTE) ?: '""' ?>; /* indexEncodeSafe */
const CURRENT_USER=<?= json_encode(sstr($_SESSION['user']??''),JSON_INVALID_UTF8_SUBSTITUTE) ?>;/*inlineJsEncodeSafe*/
const LS_PREFIX='magi.u.'+encodeURIComponent(CURRENT_USER||'anon')+'.';
function lsGet(k){try{let v=localStorage.getItem(LS_PREFIX+k);
 if(v===null&&CURRENT_USER){const legacy=localStorage.getItem(k);if(legacy!==null){localStorage.setItem(LS_PREFIX+k,legacy);localStorage.removeItem(k);v=legacy;}}
 return v;}catch(e){try{clog('local storage get storage-error'+errReason(e));}catch(_){}return null;}} /* jsLsFailReason */
function lsSet(k,v){try{localStorage.setItem(LS_PREFIX+k,v);}catch(e){try{clog('local storage set storage-error'+errReason(e));}catch(_){}}} /* jsLsFailReason */
function lsRemove(k){try{localStorage.removeItem(LS_PREFIX+k);}catch(e){try{clog('local storage remove storage-error'+errReason(e));}catch(_){}}} /* jsLsFailReason */
function lsDropCorrupt(k){try{lsRemove(k);}catch(_){} try{localStorage.removeItem(k);}catch(_){}} /* jsLsHeal: drop prefixed+legacy copies of a corrupt stored value so its parse failure cannot recur on every load */
let pendingReload=false;
function requestReload(){const st=document.getElementById('settings');
 if(st&&st.style.display!=='none'){pendingReload=true;clog('reload deferred settings-open'+errReason({error:'設定表示中のためリロードを保留しました',error_code:'busy'})) /* jsReloadDeferredReason */;return;}
 const aed=document.getElementById('asseteditor');
 if(aed&&aed.style.display!=='none'){pendingReload=true;clog('reload deferred asset-editor-open'+errReason({error:'アセット編集表示中のためリロードを保留しました',error_code:'busy'})) /* jsReloadDeferredReason */;return;}
 const vb=document.getElementById('vibemode');
 if(vb&&vb.style.display!=='none'){pendingReload=true;clog('reload deferred vibe-open'+errReason({error:'バイブ表示中のためリロードを保留しました',error_code:'busy'})) /* jsReloadDeferredReason */;return;}
 const sc=document.getElementById('scheduler');
 if(sc&&sc.style.display!=='none'){pendingReload=true;clog('reload deferred scheduler-open'+errReason({error:'スケジューラ表示中のためリロードを保留しました',error_code:'busy'})) /* jsReloadDeferredReason */;return;}
 const me=document.getElementById('movieedit');
 if(me&&me.style.display!=='none'){pendingReload=true;clog('reload deferred movieedit-open'+errReason({error:'ムービー編集表示中のためリロードを保留しました',error_code:'busy'})) /* jsReloadDeferredReason */;return;}
 const mb=document.getElementById('members');
 if(mb&&mb.style.display!=='none'){pendingReload=true;clog('reload deferred members-open'+errReason({error:'メンバー表示中のためリロードを保留しました',error_code:'busy'})) /* jsReloadDeferredReason */;return;}
 const as=document.getElementById('assets');
 if(as&&as.style.display!=='none'){pendingReload=true;clog('reload deferred assets-open'+errReason({error:'アセット表示中のためリロードを保留しました',error_code:'busy'})) /* jsReloadDeferredReason */;return;}
 const gh=document.getElementById('genhist');
 if(gh&&gh.style.display!=='none'){pendingReload=true;clog('reload deferred genhist-open'+errReason({error:'生成履歴表示中のためリロードを保留しました',error_code:'busy'})) /* jsReloadDeferredReason */;return;}
 const wk=document.getElementById('wikisearch');
 if(wk&&wk.style.display!=='none'){pendingReload=true;clog('reload deferred wiki-search-open'+errReason({error:'Wiki検索表示中のためリロードを保留しました',error_code:'busy'})) /* jsReloadDeferredReason */;return;}
 try{const cm=document.getElementById('chatmsg');if(cm)sessionStorage.setItem(LS_PREFIX+'magiChatDraft',cm.value);}catch(e){try{clog('chat draft save session-error'+errReason(e));}catch(_){}} /* jsSessionDraftReason */
 location.reload();}
function checkSpaVersion(v){if(typeof v!=='string'||!v||!SPA_VERSION||v===SPA_VERSION)return false; /* jsSpaVersionTypeSafe: object version must not trigger reload/log [object Object] */
 try{if(sessionStorage.getItem(LS_PREFIX+'spaReloadFor')===v)return false;sessionStorage.setItem(LS_PREFIX+'spaReloadFor',v);}catch(e){try{clog('spa reload guard session-error'+errReason(e));}catch(_){}} /* jsSessionDraftReason */
 clog('spa version '+SPA_VERSION+' -> '+v);requestReload();return true;}
let panelState={desktop:{left:true,right:true},compact:{left:false,right:false}};
try{const _ps=JSON.parse(lsGet('magi.ui.panels.v1')||'null');
 if(_ps&&typeof _ps==='object')for(const m of['desktop','compact'])if(_ps[m])for(const k of['left','right'])if(typeof _ps[m][k]==='boolean')panelState[m][k]=_ps[m][k];}catch(e){reportDiagnostic({code:'STORAGE_PARSE_FAILED',site:'LOCAL_STORAGE',stage:'LOAD',reason:(e&&e.name==='SyntaxError')?'SYNTAX_ERROR':'UNKNOWN',siteId:'LS_PANELS_01'});if(e&&e.name==='SyntaxError'){try{lsDropCorrupt('magi.ui.panels.v1');}catch(_){} try{clog('panel state load storage-error'+errReason({error:'key=magi.ui.panels.v1: '+(typeof e.message==='string'?e.message.slice(0,120):'parse error'),error_code:'storage_parse'}));}catch(_){}}else{try{clog('panel state load storage-error'+errReason(e));}catch(_){}}} /* jsPanelStateReason */
function panelMode(){return innerWidth<=900?'compact':'desktop';}
function applyPanels(){const st=panelState[panelMode()];
 document.body.classList.toggle('left-closed',!st.left);
 document.body.classList.toggle('right-closed',!st.right);
 const lb=document.getElementById('leftpanelbtn'),rb=document.getElementById('rightpanelbtn');
 if(lb)lb.setAttribute('aria-expanded',st.left?'true':'false');
 if(rb)rb.setAttribute('aria-expanded',st.right?'true':'false');}
function savePanels(){try{lsSet('magi.ui.panels.v1',JSON.stringify(panelState));}catch(e){try{clog('panel state save storage-error'+errReason(e));}catch(_){}}} /* jsPanelSaveReason */
function setPanel(side,open){const mode=panelMode();panelState[mode][side]=!!open;
 if(mode==='compact'&&open)panelState[mode][side==='left'?'right':'left']=false;
 savePanels();applyPanels();}
function togglePanel(side){setPanel(side,!panelState[panelMode()][side]);applyPanelWidths();}

let panelWidths={left:0,right:0};
try{const _pw=JSON.parse(lsGet('magi.ui.panelWidths.v1')||'null');
 if(_pw&&typeof _pw==='object'){if(Number.isInteger(_pw.left)&&_pw.left>=140&&_pw.left<=520)panelWidths.left=_pw.left;
  if(Number.isInteger(_pw.right)&&_pw.right>=200&&_pw.right<=680)panelWidths.right=_pw.right;}}catch(e){reportDiagnostic({code:'STORAGE_PARSE_FAILED',site:'LOCAL_STORAGE',stage:'LOAD',reason:(e&&e.name==='SyntaxError')?'SYNTAX_ERROR':'UNKNOWN',siteId:'LS_WIDTHS_01'});if(e&&e.name==='SyntaxError'){try{lsDropCorrupt('magi.ui.panelWidths.v1');}catch(_){} try{clog('panel widths load storage-error'+errReason({error:'key=magi.ui.panelWidths.v1: '+(typeof e.message==='string'?e.message.slice(0,120):'parse error'),error_code:'storage_parse'}));}catch(_){}}else{try{clog('panel widths load storage-error'+errReason(e));}catch(_){}}} /* jsPanelStateReason */
function panelWidthLimits(side){return side==='left'?[140,520]:[200,680];}
let panelWidthPriority='left';
function clampPanelWidth(side,w){const [mn,mx]=panelWidthLimits(side);
 if(typeof w!=='number'||!Number.isFinite(w))return mn; /* jsPanelChatNumStrict */
 let max=mx;const st=panelState[panelMode()];
 // Allow widening up to the other panel's minimum; applyPanelWidths
 // shrinks the other panel's effective width to keep the centre >=360px.
 if(side==='left'&&st.right&&innerWidth>900)max=Math.min(mx,Math.max(mn,innerWidth-360-200));
 else if(side==='right'&&st.left&&innerWidth>700)max=Math.min(mx,Math.max(mn,innerWidth-360-140));
 else max=Math.min(mx,Math.max(mn,innerWidth-360));
 const n=w;return Math.max(mn,Math.min(Math.round(n),max));} /* jsPanelChatNumStrict */
function savePanelWidths(){try{lsSet('magi.ui.panelWidths.v1',JSON.stringify(panelWidths));}catch(e){try{clog('panel widths save storage-error'+errReason(e));}catch(_){}}} /* jsPanelSaveReason */
function panelDefaultWidth(side){
 if(side==='left'){if(innerWidth<=900)return 200;
  return innerWidth<=1280?Math.min(220,Math.max(160,innerWidth*0.17)):Math.min(260,Math.max(160,innerWidth*0.18));}
 return innerWidth<=1180?Math.min(280,Math.max(220,innerWidth*0.24)):Math.min(420,Math.max(260,innerWidth*0.28));}
function applyPanelWidths(){const root=document.documentElement;
 const st=panelState[panelMode()];
 const bounded=(side,w)=>{const [mn,mx]=panelWidthLimits(side);const n=(typeof w==='number'&&Number.isFinite(w))?w:mn;return Math.max(mn,Math.min(mx,Math.round(n)));}; /* jsPanelChatNumStrict: string/bool saved widths must not coerce */ /* jsPanelChatNumStrict */
 let lw=(panelWidths.left&&innerWidth>700)?bounded('left',panelWidths.left):0;
 let rw=(panelWidths.right&&innerWidth>900)?bounded('right',panelWidths.right):0;
 if(innerWidth>900&&st.left&&st.right){
  let L=lw||panelDefaultWidth('left'),R=rw||panelDefaultWidth('right');
  let excess=L+R-(innerWidth-360);
  if(excess>0){
   // Shrink the non-priority panel first (saved widths are kept and
   // restored when the window widens), then the priority panel.
   if(panelWidthPriority==='left'){const cut=Math.min(excess,R-200);R-=cut;excess-=cut;
    if(excess>0)L=Math.max(140,L-excess);}
   else{const cut=Math.min(excess,L-140);L-=cut;excess-=cut;
    if(excess>0)R=Math.max(200,R-excess);}
   lw=Math.round(L);rw=Math.round(R);
  }
 }else{
  if(lw)lw=clampPanelWidth('left',lw);
  if(rw)rw=clampPanelWidth('right',rw);
 }
 if(lw)root.style.setProperty('--sidebar-w',lw+'px');else root.style.removeProperty('--sidebar-w');
 if(rw)root.style.setProperty('--console-w',rw+'px');else root.style.removeProperty('--console-w');
 for(const [id,side,el] of [['leftresize','left','sidebar'],['rightresize','right','console']]){
  const hd=document.getElementById(id),box=document.getElementById(el);
  if(hd&&box){const now=Math.round(box.getBoundingClientRect().width)||panelWidths[side]||0;
   if(now>=panelWidthLimits(side)[0])hd.setAttribute('aria-valuenow',String(now));
   else hd.removeAttribute('aria-valuenow');}}}
function setPanelWidth(side,w,persist){panelWidthPriority=side;
 panelWidths[side]=clampPanelWidth(side,w);applyPanelWidths();
 if(persist!==false)savePanelWidths();}
function resetPanelWidth(side){panelWidthPriority=side==='left'?'right':'left';
 panelWidths[side]=0;savePanelWidths();applyPanelWidths();}
function bindPanelResize(id,side,elId){const hd=document.getElementById(id),box=document.getElementById(elId);
 if(!hd||!box){clog('panel resize bind bind-error'+errReason({error:'対象パネルがありません',error_code:'validation'}));return;} /* jsBindGuardReason */let drag=null;
 hd.addEventListener('pointerdown',e=>{if(drag||(e.button!==undefined&&e.button!==0))return;
  drag={id:e.pointerId,x:e.clientX,w:box.getBoundingClientRect().width};
  try{hd.setPointerCapture(e.pointerId);}catch(err){clog('panel pointer capture capture-error'+errReason(err));} /* jsPointerCaptureReason */
  document.body.classList.add('resizing-panels');e.preventDefault();});
 hd.addEventListener('pointermove',e=>{if(!drag||e.pointerId!==drag.id)return;
  const dx=e.clientX-drag.x;setPanelWidth(side,drag.w+(side==='left'?dx:-dx),false);});
 const end=e=>{if(!drag||(e&&e.pointerId!==undefined&&e.pointerId!==drag.id))return;
  drag=null;document.body.classList.remove('resizing-panels');savePanelWidths();applyPanelWidths();};
 hd.addEventListener('pointerup',end);hd.addEventListener('pointercancel',end);
 hd.addEventListener('lostpointercapture',end);
 hd.addEventListener('dblclick',e=>{e.preventDefault();resetPanelWidth(side);});
 hd.addEventListener('keydown',e=>{const cur=box.getBoundingClientRect().width;let d=0;
  if(e.key==='ArrowRight')d=side==='left'?16:-16;
  else if(e.key==='ArrowLeft')d=side==='left'?-16:16;
  else if(e.key==='Home'){e.preventDefault();resetPanelWidth(side);return;}
  else return;e.preventDefault();setPanelWidth(side,cur+d);});}
bindPanelResize('leftresize','left','sidebar');
bindPanelResize('rightresize','right','console');
applyPanelWidths();
addEventListener('resize',()=>{applyPanels();applyPanelWidths();});
document.addEventListener('keydown',e=>{
 if(e.altKey&&e.shiftKey&&!e.isComposing&&!e.repeat){
  const k=(typeof e.key==='string'?e.key:'').toLowerCase(); /* jsKeydownGuard: non-string key must not crash panel toggle */
  if(k==='l'){e.preventDefault();togglePanel('left');}
  else if(k==='r'){e.preventDefault();togglePanel('right');}}});
const esc=s=>String((typeof s==='string'||(typeof s==='number'&&Number.isFinite(s)))?s:'').replace( /* jsEscTypeSafe: object must not render [object Object] *//[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const jsq=s=>esc(JSON.stringify(typeof s==='string'?s:'')); /* jsJsqWikiTypeSafe: object id must not become [object Object] onclick arg */ /* jsOnclickArgSafe: HTML entities in esc() are decoded before JS parsing, so onclick string args must be JSON-encoded, not quote-wrapped esc() */
const strictIntStr=v=>(typeof v==='string'&&/^-?[0-9]{1,9}$/.test(v.trim()))?parseInt(v.trim(),10):NaN; /* jsStrictIntParse: parseInt('100abc') must not read as 100 */
const strictNum=v=>(typeof v==='number'&&Number.isFinite(v))?v:NaN; /* jsStrictNum: true/'0x10'/'1e999' must not read as amounts */
const strictNumStr=v=>(typeof v==='string'&&/^-?[0-9]+(\.[0-9]+)?([eE][+-]?[0-9]+)?$/.test(v.trim())&&Number.isFinite(Number(v)))?Number(v):NaN; /* jsStrictNum: DOM '0x10'/''/'1e999' must not read as amounts */
const strictDomNum=id=>strictNumStr(document.getElementById(id).value); /* jsStrictNum */
const countBadge=v=>{const n=(typeof v==='number')?v:strictIntStr(v);return Number.isInteger(n)&&n>0?Math.min(n,9999):0;}; /* jsQuotaNumStrict: Number(true)/Number('0x10') must not render as a count */ /* jsCountFiniteSafe */
async function api(path,opt={}){if(typeof path!=='string')throw{error:'APIパスが不正です',error_code:'bad_path'}; /* jsApiOptGuard: tampered path/opt must not send [object Object] */opt=(opt&&typeof opt==='object'&&!Array.isArray(opt))?Object.assign({},opt):{};opt.headers=Object.assign({'Content-Type':'application/json','X-CSRF':csrf},(opt.headers&&typeof opt.headers==='object'&&!Array.isArray(opt.headers))?opt.headers:{}); /* jsApiOptGuard */
 const ctl=('AbortController' in window)?new AbortController():null;
 const timer=ctl?setTimeout(()=>ctl.abort(),30000):null;
 try{const r=await fetch('?api='+path,ctl?Object.assign({},opt,{signal:ctl.signal}):opt);
  const j=await r.json().catch(pe=>({__parseError:pe})); if(!r.ok) throw (j&&typeof j.error==='string'&&j.error)?j:{error:'HTTP '+r.status+(j&&j.__parseError?'（応答JSON解析失敗: '+String(j.__parseError&&j.__parseError.message||j.__parseError).slice(0,120)+'）':''),error_code:'http_'+r.status,status:r.status}; /* jsApiParseReason jsApiHttpReason */ if(j&&j.__parseError)throw{error:'応答JSON解析失敗: '+String(j.__parseError&&j.__parseError.message||j.__parseError).slice(0,120),error_code:'bad_response',status:r.status}; return j;}catch(e){if(e&&e.name==='AbortError')throw{error:'通信タイムアウト（30秒）',error_code:'api_timeout'};if(e instanceof TypeError)throw{error:'通信失敗: '+String(e.message||e).slice(0,200),error_code:'network_error'};throw e;} /* jsApiTimeoutReason */
 finally{if(timer)clearTimeout(timer);}}
async function fetchWithTimeout(url,opt={},ms=180000){if(typeof url!=='string')throw{error:'URL不正',error_code:'bad_url'} /* jsBadResponseReason */; /* jsApiOptGuard */opt=(opt&&typeof opt==='object'&&!Array.isArray(opt))?opt:{};ms=(typeof ms==='number'&&Number.isFinite(ms)&&ms>0)?Math.min(ms,600000):180000; /* jsApiOptGuard */const ctl=('AbortController' in window)?new AbortController():null;const timer=ctl?setTimeout(()=>ctl.abort(),ms):null;try{return await fetch(url,ctl?Object.assign({},opt,{signal:ctl.signal}):opt);}catch(e){if(e&&e.name==='AbortError')throw{error:'通信タイムアウト（'+Math.round(ms/1000)+'秒）',error_code:'api_timeout'};if(e instanceof TypeError)throw{error:'通信失敗: '+String(e.message||e).slice(0,200),error_code:'network_error'};throw e;} /* jsApiTimeoutReason */finally{if(timer)clearTimeout(timer);}}
let loginInFlight=false;
function loginKeydown(e){if(e&&e.key==='Enter'&&!e.isComposing&&typeof e.preventDefault==='function'){e.preventDefault();login();}} /* jsKeydownGuard */
async function login(){if(loginInFlight){clog('login busy blocked'+errReason({error:'ログイン中です',error_code:'busy'}));return;} /* jsAuthSettingsBusyReason */loginInFlight=true;try{const j=await api('login',{method:'POST',body:JSON.stringify({username:document.getElementById('user').value,password:document.getElementById('pw').value})});
 csrf=typeof j.csrf==='string'?j.csrf:''; /* jsCsrfUserTypeSafe: object csrf must not send [object Object] header */location.reload();}catch(e){document.getElementById('pw').style.borderColor='#ef4444';clog('login login-error'+errReason(e));}finally{loginInFlight=false;document.getElementById('pw').value='';}} // loginPwClear
function showSettingsPane(name){document.getElementById('settings-cats').style.display=name?'none':'block';
 for(const p of['display','chat','image','image-new','image-list','image-touch','movie','input','character','bgm','story','voice','external'])
  document.getElementById('settings-'+p).style.display=name===p?'block':'none';
 const _personaPane=document.getElementById('settings-persona');if(_personaPane)_personaPane.style.display=name==='persona'?'block':'none'; /* personaPaneOperatorOnly: the pane is rendered only for the operator account */
 if(name==='image-list')renderTemplates(); if(name==='image-touch')renderTouches(); if(name==='bgm')renderBgm(); if(name==='story')renderStoryCharacters(); if(name==='external'){renderExternal();loadExternal();} if(name==='voice')loadVoiceGenerations(); if(name==='character'){renderCharacters();fillCharacterAssets(document.getElementById('character_reference_asset')?.value||'');}}
const EXT_SERVICES=[
 {id:'gmail',name:'Gmail',icon:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/></svg>'},
 {id:'calendar',name:'Googleカレンダー',icon:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>'},
 {id:'drive',name:'Googleドライブ',icon:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3h8l5 9-4 7H7L3 12Z"/><path d="m8 3 4 7 4-7M3 12h18M12 10l-5 9M12 10l5 9"/></svg>'},
 {id:'slack',name:'Slack',icon:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M9 3v18M15 3v18M3 9h18M3 15h18"/></svg>'},
 {id:'notion',name:'Notion',icon:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M9 17V7l6 10V7"/></svg>'},
 {id:'github',name:'GitHub',icon:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="8" r="3"/><path d="M6 9v6M18 11a9 9 0 0 1-9 5"/></svg>'},
 {id:'zernio',name:'Zernio',icon:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="6" cy="12" r="3"/><circle cx="18" cy="5" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.6 10.6 6.8-4.2M8.6 13.4l6.8 4.2"/></svg>'},
 {id:'cloudflare',name:'Cloudflare',icon:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 18h10a4 4 0 0 0 .6-7.96A6 6 0 0 0 6.2 8.6 4.5 4.5 0 0 0 7 18Z"/><path d="m12 12-1.5 3h3L12 18"/></svg>'}];
let externalState={},externalUsername='',externalBusy=false,externalLoadSeq=0;
function extState(){return externalState;}
async function loadExternal(){const seq=++externalLoadSeq;
 // Old shared-browser mock state is not per-user; drop it, do not migrate.
 try{localStorage.removeItem('magiExternalMock');lsRemove('magiExternalMock');}catch(e){try{clog('external mock cleanup storage-error'+errReason(e));}catch(_){}} /* jsInitialLoadReason */
 try{const j=await api('external');if(seq!==externalLoadSeq)return;
  externalUsername=typeof j.username==='string'?j.username:'';
  externalState=(j.services&&typeof j.services==='object'&&!Array.isArray(j.services))?j.services:{};
  renderExternal();}catch(e){clog('external load load-error'+errReason(e));}}
function renderExternal(){const el=document.getElementById('external_list');if(!el){clog('external render no-elem blocked'+errReason({error:'外部サービス一覧欄がありません',error_code:'validation'}));return;} /* jsRenderListElemReason */const st=extState();
 const u=document.getElementById('external_user');if(u)u.textContent=externalUsername?('ログイン中: '+externalUsername):'';
 el.innerHTML=EXT_SERVICES.map(sv=>{const on=!!(st[sv.id]&&st[sv.id].connected===true); /* jsExtConnectedStrict: 'false' string must not show linked */
  return '<div class="extrow"><span class="exticon">'+sv.icon+'</span>'
  +'<span class="extmain"><span class="extname">'+esc(sv.name)+'</span><br>'
  +'<span class="extstatus"><span class="extdot'+(on?' on':'')+'"></span>'+(on?'連携済み':'未連携'+errReason({error:'このアカウントでは未連携です',error_code:'not_linked'}))+'</span></span>' /* jsExtUnlinkedReason */
  +(on?'<button type="button" class="extbtn sub" onclick=\"disconnectExternal('+jsq(sv.id)+')\">連携解除</button>'
      :'<button type="button" class="extbtn" title="OAuth2認証" aria-label="'+esc(sv.name)+' OAuth2認証" onclick=\"connectExternal('+jsq(sv.id)+')\">OAuth2認証</button>')
  +'</div>';}).join('');}
async function connectExternal(id){if(externalBusy||!EXT_SERVICES.some(sv=>sv.id===id)){clog('external connect '+(externalBusy?'busy':'unknown')+' blocked'+errReason({error:externalBusy?'外部サービス処理中です':'不明な外部サービスです',error_code:externalBusy?'busy':'validation'}));return;} /* jsExternalGuardReason */externalBusy=true;++externalLoadSeq;
 try{const j=await api('external_connect',{method:'POST',body:JSON.stringify({service:id})});
  externalUsername=typeof j.username==='string'?j.username:externalUsername;
  externalState=(j.services&&typeof j.services==='object'&&!Array.isArray(j.services))?j.services:{};
  clog('external connect (mock) '+id);}catch(e){clog('external connect connect-error '+id+errReason(e));}
 finally{externalBusy=false;renderExternal();}}
async function disconnectExternal(id){if(externalBusy||!EXT_SERVICES.some(sv=>sv.id===id)){clog('external disconnect '+(externalBusy?'busy':'unknown')+' blocked'+errReason({error:externalBusy?'外部サービス処理中です':'不明な外部サービスです',error_code:externalBusy?'busy':'validation'}));return;} /* jsExternalGuardReason */externalBusy=true;++externalLoadSeq;
 try{const j=await api('external_disconnect',{method:'POST',body:JSON.stringify({service:id})});
  externalUsername=typeof j.username==='string'?j.username:externalUsername;
  externalState=(j.services&&typeof j.services==='object'&&!Array.isArray(j.services))?j.services:{};
  clog('external disconnect (mock) '+id);}catch(e){clog('external disconnect disconnect-error '+id+errReason(e));}
 finally{externalBusy=false;renderExternal();}}
let imageTemplates=[],imageTemplateId='',imageTouches=[],imageTouchId='';
function renderTouches(){const el=document.getElementById('touch_list');if(!el){clog('touch render no-elem blocked'+errReason({error:'タッチ一覧欄がありません',error_code:'validation'}));return;} /* jsRenderListElemReason */
 const rows=[{id:'',name:'指定なし'}].concat((Array.isArray(imageTouches)?imageTouches:[]).filter(x=>x&&typeof x==='object')); /* jsDefListElemSafe: null definition must not crash settings */
 el.innerHTML=rows.map(t=>'<div class="tplrow'+(t.id===imageTouchId?' sel':'')+'"><button type="button" style="background:none;color:inherit;text-align:left;flex:1;padding:0" onclick=\"selectTouch('+jsq(t.id)+')\">'
  +(t.id===imageTouchId?'● ':'○ ')+esc(typeof t.name==='string'?t.name:'')+'</button>' /* jsDefNameTypeSafe: object name must not render [object Object] */
  +(t.id?'<button type="button" class="tpldel" onclick=\"importTouch('+jsq(t.id)+')\">複製</button>'
        +'<button type="button" class="tpldel" onclick=\"deleteTouch('+jsq(t.id)+')\">削除</button>':'')
  +'</div>').join('');
 const sel=document.getElementById('touch_import');
 if(sel){const cur=sel.value;sel.innerHTML=(Array.isArray(imageTouches)?imageTouches:[]).filter(t=>t&&typeof t==='object').map(t=>'<option value="'+esc(typeof t.id==='string'?t.id:'')+'">'+esc(typeof t.name==='string'?t.name:'')+'</option>').join(''); /* jsImportSelectElemSafe: null definition must not crash import select */
  if((Array.isArray(imageTouches)?imageTouches:[]).some(t=>t&&typeof t==='object'&&t.id===cur))sel.value=cur;}}
function selectTouch(id){imageTouchId=typeof id==='string'?id:''; /* jsSelectIdTypeSafe: object id must not poison selected state */renderTouches();}
function importTouch(id){const src=(Array.isArray(imageTouches)?imageTouches:[]).find(t=>t&&typeof t==='object'&&t.id=== /* jsFindNullDefSafe: null definition must not crash import/edit */(id||document.getElementById('touch_import').value));if(!src){clog('touch import not-found blocked'+errReason({error:'インポート元タッチが見つかりません',error_code:'not_found'}));return;} /* jsImportGuardReason */
 document.getElementById('touch_import').value=typeof src.id==='string'?src.id:''; /* jsImportFieldTypeSafe: object name/prompt must not fill [object Object] */
 document.getElementById('touch_name').value=(typeof src.name==='string'?src.name:'')+' コピー'; /* jsImportFieldTypeSafe */
 document.getElementById('touch_prompt').value=typeof src.prompt==='string'?src.prompt:''; /* jsImportFieldTypeSafe */
 document.getElementById('touch_name').focus();}
function createTouch(){const name=document.getElementById('touch_name').value.trim();
 const prompt=document.getElementById('touch_prompt').value.trim();if(!name||!prompt){clog('touch create empty blocked'+errReason({error:'タッチ名とプロンプトを入力してください',error_code:'validation'}));return;} /* jsCreateValidationReason */
 if(!Array.isArray(imageTouches))imageTouches=[]; /* jsCreateDefArraySafe: non-array list must not crash create */if(imageTouches.length>=50){clog('touch create limit blocked'+errReason({error:'タッチは50件までです',error_code:'validation'})) /* jsDefLimitReason */;return;}
 const t={id:uniqueId('tc'),name:name.slice(0,40),prompt:prompt.slice(0,500)};
 imageTouches.push(t);imageTouchId=t.id;
 document.getElementById('touch_name').value='';document.getElementById('touch_prompt').value='';
 renderTouches();}
function deleteTouch(id){imageTouches=(Array.isArray(imageTouches)?imageTouches:[]).filter(t=>t&&typeof t==='object'&&t.id!==id); /* jsSelectIdTypeSafe: null definition must not crash delete */
 if(imageTouchId===id)imageTouchId='';
 renderTouches();}
let bgmPresets=[],bgmId='';
function renderBgm(){const el=document.getElementById('bgm_list');if(!el){clog('bgm render no-elem blocked'+errReason({error:'BGM一覧欄がありません',error_code:'validation'}));return;} /* jsRenderListElemReason */
 const rows=[{id:'',name:'指定なし'}].concat((Array.isArray(bgmPresets)?bgmPresets:[]).filter(x=>x&&typeof x==='object')); /* jsDefListElemSafe: null definition must not crash settings */
 el.innerHTML=rows.map(t=>'<div class="tplrow'+(t.id===bgmId?' sel':'')+'"><button type="button" style="background:none;color:inherit;text-align:left;flex:1;padding:0" onclick=\"selectBgm('+jsq(t.id)+')\">'
  +(t.id===bgmId?'● ':'○ ')+esc(typeof t.name==='string'?t.name:'')+'</button>' /* jsDefNameTypeSafe */
  +(t.id?'<button type="button" class="tpldel" onclick=\"importBgm('+jsq(t.id)+')\">複製</button>'
        +'<button type="button" class="tpldel" onclick=\"deleteBgm('+jsq(t.id)+')\">削除</button>':'')
  +'</div>').join('');
 const sel=document.getElementById('bgm_import');
 if(sel){const cur=sel.value;sel.innerHTML=(Array.isArray(bgmPresets)?bgmPresets:[]).filter(t=>t&&typeof t==='object').map(t=>'<option value="'+esc(typeof t.id==='string'?t.id:'')+'">'+esc(typeof t.name==='string'?t.name:'')+'</option>').join(''); /* jsImportSelectElemSafe: null definition must not crash import select */
  if((Array.isArray(bgmPresets)?bgmPresets:[]).some(t=>t&&typeof t==='object'&&t.id===cur))sel.value=cur;}}
function selectBgm(id){bgmId=typeof id==='string'?id:''; /* jsSelectIdTypeSafe */renderBgm();}
function importBgm(id){const src=(Array.isArray(bgmPresets)?bgmPresets:[]).find(t=>t&&typeof t==='object'&&t.id=== /* jsFindNullDefSafe */(id||document.getElementById('bgm_import').value));if(!src){clog('bgm import not-found blocked'+errReason({error:'インポート元BGMが見つかりません',error_code:'not_found'}));return;} /* jsImportGuardReason */
 document.getElementById('bgm_import').value=typeof src.id==='string'?src.id:''; /* jsImportFieldTypeSafe: object name/prompt must not fill [object Object] */
 document.getElementById('bgm_name').value=(typeof src.name==='string'?src.name:'')+' コピー'; /* jsImportFieldTypeSafe */
 document.getElementById('bgm_prompt').value=typeof src.prompt==='string'?src.prompt:''; /* jsImportFieldTypeSafe */
 document.getElementById('bgm_name').focus();}
function createBgm(){const name=document.getElementById('bgm_name').value.trim();
 const prompt=document.getElementById('bgm_prompt').value.trim();if(!name||!prompt){clog('bgm create empty blocked'+errReason({error:'BGM名とプロンプトを入力してください',error_code:'validation'}));return;} /* jsCreateValidationReason */
 if(!Array.isArray(bgmPresets))bgmPresets=[]; /* jsCreateDefArraySafe */if(bgmPresets.length>=50){clog('bgm create limit blocked'+errReason({error:'BGMは50件までです',error_code:'validation'})) /* jsDefLimitReason */;return;}
 const t={id:uniqueId('bg'),name:name.slice(0,40),prompt:prompt.slice(0,500)};
 bgmPresets.push(t);bgmId=t.id;
 document.getElementById('bgm_name').value='';document.getElementById('bgm_prompt').value='';
 renderBgm();}
function deleteBgm(id){bgmPresets=(Array.isArray(bgmPresets)?bgmPresets:[]).filter(t=>t&&typeof t==='object'&&t.id!==id); /* jsSelectIdTypeSafe */
 if(bgmId===id)bgmId='';
 renderBgm();}
let characters=[],characterId='';
const APPEARANCE_PRESETS=['','少年','少女','若い男性','若い女性','成人男性','成人女性','中年男性','中年女性','高齢男性','高齢女性','中性的な人物','動物・人外','ロボット','カスタムのみ'];
const VOICE_PRESETS=['','発話なし','男性・爽やか','男性・標準','男性・低音','男性・渋い','女性・明るい','女性・標準','女性・落ち着き','女性・低音','中性的','少年風','少女風','機械音声','カスタムのみ'];
function fillPreset(id,list){const el=document.getElementById(id);if(!el){clog('preset fill no-elem blocked'+errReason({error:'プリセット欄がありません',error_code:'validation'}));return;} /* jsPresetElemReason */if(el.options.length)return;
 el.innerHTML=list.map(v=>'<option value="'+esc(v)+'">'+esc(v||'未指定')+'</option>').join('');}
let fillCharacterAssetsSeq=0;
async function fillCharacterAssets(cur){const el=document.getElementById('character_reference_asset');if(!el){clog('character assets load no-elem blocked'+errReason({error:'参考画像欄がありません',error_code:'validation'}));return;} /* jsCharacterAssetsElemReason */
 const seq=++fillCharacterAssetsSeq;
 try{const j=await api('assets');if(seq!==fillCharacterAssetsSeq)return;
  const rows=(Array.isArray(j.assets)?j.assets:[]).filter(a=>a&&typeof a==='object'&&typeof a.hash==='string'&&/^[a-f0-9]{64}$/.test(a.hash));
  el.innerHTML='<option value="">なし</option>'+rows.map(a=>'<option value="'+esc(a.hash)+'">'+esc(typeof a.name==='string'&&a.name?a.name:a.hash.slice(0,8))+'</option>') /* jsVoiceListElemSafe: object asset name must not render [object Object] */.join('');
  el.value=(typeof cur==='string'&&/^[a-f0-9]{64}$/.test(cur))?cur:''; /* jsCharEditTypeSafe: object reference must not fill select */}catch(e){clog('character reference assets load request-error'+errReason(e));}} /* jsSilentInitReason */
function renderCharacters(){fillPreset('character_appearance_preset',APPEARANCE_PRESETS);fillPreset('character_voice_preset',VOICE_PRESETS);
 const el=document.getElementById('character_list');if(!el){clog('character render no-elem blocked'+errReason({error:'キャラクター一覧欄がありません',error_code:'validation'}));return;} /* jsPresetElemReason */
 const rows=[{id:'',name:'指定なし'}].concat((Array.isArray(characters)?characters:[]).filter(x=>x&&typeof x==='object')); /* jsDefListElemSafe: null definition must not crash settings */
 const grid='<div class="facegrid">'+rows.map(c=>'<button type="button" class="facecard'+(c.id===characterId?' sel':'')+'" onclick=\"selectCharacter('+jsq(c.id)+')\" title="'+esc(typeof c.name==='string'?c.name:'')+'">' /* jsDefNameTypeSafe */
  +(typeof c.face==='string'&&c.face?'<img src="?api=face&f='+encodeURIComponent(c.face)+'" /* jsCharFaceTypeSafe: object face must not become [object Object] URL */ alt="'+esc(typeof c.name==='string'?c.name:'')+'">' /* jsDefNameTypeSafe */:'<span class="noface">'+esc(c.id?(typeof c.name==='string'&&c.name?c.name.slice(0,1):'?'):'－') /* jsCharFaceTypeSafe */+'</span>') /* charNameTypeSafe: non-string name must not crash render */
  +'<span>'+esc(typeof c.name==='string'?c.name:'')+'</span></button>' /* jsDefNameTypeSafe */).join('')+'</div>';
 el.innerHTML=grid+rows.map(c=>'<div class="tplrow'+(c.id===characterId?' sel':'')+'"><button type="button" style="background:none;color:inherit;text-align:left;flex:1;padding:0" onclick=\"selectCharacter('+jsq(c.id)+')\">'
  +(c.id===characterId?'● ':'○ ')+esc(typeof c.name==='string'?c.name:'')+ /* jsDefNameTypeSafe */((c.appearance_preset||c.voice_preset)?'　'+esc([c.appearance_preset,c.voice_preset].filter(x=>typeof x==='string'&&x).join('／')) /* jsCharPresetJoinSafe */:'')+'</button>'
  +(c.id?'<button type="button" class="tpldel" onclick=\"editCharacter('+jsq(c.id)+')\">編集</button>'
        +'<button type="button" class="tpldel" onclick=\"deleteCharacter('+jsq(c.id)+')\">削除</button>':'')
  +'</div>').join('');}
function selectCharacter(id){characterId=typeof id==='string'?id:''; /* jsSelectIdTypeSafe */renderCharacters();}
const CHAR_FIELDS=['name','personality','profile','appearance_preset','appearance_custom','reference_asset','voice_preset','voice_custom','acting','memo'];
let voicevoxSpeakers=null,voicevoxLoadSeq=0;
async function loadVoicevoxSpeakers(keepValue){const sel=document.getElementById('character_voicevox_style');if(!sel)return;const seq=++voicevoxLoadSeq;const keep=keepValue!==undefined?keepValue:sel.value;
 if(!voicevoxSpeakers){try{const j=await api('voicevox_speakers');if(seq!==voicevoxLoadSeq)return;voicevoxSpeakers=(Array.isArray(j.speakers)?j.speakers:[]).filter(s=>s&&typeof s==='object'&&Number.isInteger(s.style_id));}catch(e){if(seq!==voicevoxLoadSeq)return;clog('voicevox speakers request-error'+errReason(e));sel.innerHTML='<option value="">VOICEVOXエンジンに接続できません</option>';return;}}
 sel.innerHTML=voicevoxSpeakers.map(s=>'<option value="'+s.style_id+'">'+esc((typeof s.speaker==='string'?s.speaker:'')+'／'+(typeof s.style==='string'?s.style:''))+'</option>').join('');
 if(keep!==''&&keep!==null&&keep!==undefined&&![...sel.options].some(o=>o.value===String(keep))){const c=(Array.isArray(characters)?characters:[]).find(x=>x&&typeof x==='object'&&x.id===editingCharacterId);const lbl=c&&typeof c.voicevox_label==='string'&&c.voicevox_label?c.voicevox_label:('style '+keep);sel.innerHTML+='<option value="'+esc(String(keep))+'">'+esc(lbl)+'</option>';}
 if(keep!==''&&keep!==null&&keep!==undefined)sel.value=String(keep);}
function onCharVoiceProvider(){const p=document.getElementById('character_voice_provider').value;const row=document.getElementById('character_voicevox_row');if(row)row.style.display=p==='voicevox'?'':'none';if(p==='voicevox')loadVoicevoxSpeakers();}
async function generateCharacterVoice(){const msg=document.getElementById('character_voice_msg');const name=document.getElementById('character_name').value.trim();
 const provider=document.getElementById('character_voice_provider').value;
 const body={text:'こんにちは。'+(name||'キャラクター')+'です。',speed:1};
 if(provider==='voicevox'){const sel=document.getElementById('character_voicevox_style');const sid=parseInt(sel.value,10);if(!Number.isInteger(sid)||sid<=0){if(msg)msg.textContent='VOICEVOX音声を選んでください';clog('character voice voicevox-no-style blocked'+errReason({error:'VOICEVOX音声が未選択です',error_code:'voicevox_no_style'}));return;}body.provider='voicevox';body.style_id=sid;body.label=sel.options[sel.selectedIndex]?sel.options[sel.selectedIndex].textContent:'';}
 else{body.preset=document.getElementById('character_voice_preset').value;body.custom=document.getElementById('character_voice_custom').value;}
 if(msg)msg.textContent='生成中…';
 try{const r=await fetchWithTimeout('?api=voice_generate',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':csrf},body:JSON.stringify(body)},90000);
  const j=await r.json().catch(pe=>({__parseError:pe}));if(!r.ok)throw (j&&typeof j.error==='string'&&j.error)?j:{error:'HTTP '+r.status+(j&&j.__parseError?'（応答JSON解析失敗: '+String(j.__parseError&&j.__parseError.message||j.__parseError).slice(0,120)+'）':''),error_code:'http_'+r.status,status:r.status}; /* jsCharVoiceParseReason: a corrupt voice-generate response must be distinguishable from a plain HTTP error, as on the api/upload paths */
  if(j&&j.__parseError)throw{error:'応答JSON解析失敗: '+String(j.__parseError&&j.__parseError.message||j.__parseError).slice(0,120),error_code:'bad_response',status:r.status}; /* jsCharVoiceParseReason */
  if(!Number.isInteger(j.id)||j.id<=0)throw{error:'音声生成応答不正（idなし）',error_code:'bad_response'};
  if(msg)msg.textContent='生成しました';clog('character voice generated id='+j.id);playVoiceGeneration(j.id);loadVoiceGenerations();
 }catch(e){if(msg)msg.textContent='生成失敗'+errReason(e);clog('character voice generate request-error'+errReason(e));}}
let editingCharacterId='';
function editCharacter(id){const src=(Array.isArray(characters)?characters:[]).find(c=>c&&typeof c==='object'&&c.id===id); /* jsFindNullDefSafe */if(!src){clog('character edit not-found blocked'+errReason({error:'対象キャラクターが見つかりません',error_code:'not_found'}));return;} /* jsEditNotFoundReason */editingCharacterId=id;renderCharacters();
 for(const k of CHAR_FIELDS){const el=document.getElementById('character_'+k);if(el)el.value=typeof src[k]==='string'?src[k]:(k==='appearance_custom'&&typeof src.features==='string'?src.features:'');} /* jsCharEditTypeSafe: object character fields must not fill [object Object] */
 fillCharacterAssets(typeof src.reference_asset==='string'?src.reference_asset:''); /* jsCharEditTypeSafe */
 const _vp=document.getElementById('character_voice_provider');if(_vp)_vp.value=src.voice_provider==='voicevox'?'voicevox':'edge';
 const _vrow=document.getElementById('character_voicevox_row');if(_vrow)_vrow.style.display=src.voice_provider==='voicevox'?'':'none';
 if(src.voice_provider==='voicevox')loadVoicevoxSpeakers(Number.isInteger(src.voicevox_style_id)?src.voicevox_style_id:0);
 const b=document.getElementById('character_save_btn');if(b)b.textContent='編集を反映して選択';
 document.getElementById('character_name').focus();}
function createCharacter(){const name=document.getElementById('character_name').value.trim();if(!name){clog('character create empty blocked'+errReason({error:'キャラクター名を入力してください',error_code:'validation'}));return;} /* jsCreateValidationReason */
 const existing=(Array.isArray(characters)?characters:[]).find(c=>c&&typeof c==='object'&&c.id===editingCharacterId); /* jsFindNullDefSafe */
 if(!Array.isArray(characters))characters=[]; /* jsCreateDefArraySafe */if(!existing&&characters.length>=50){clog('character create limit blocked'+errReason({error:'キャラクターは50件までです',error_code:'validation'})) /* jsDefLimitReason */;return;}
 const c=existing||{id:uniqueId('ch')};
 for(const k of CHAR_FIELDS){const el=document.getElementById('character_'+k);c[k]=el?el.value.trim():'';}
 c.voice_provider=document.getElementById('character_voice_provider')?.value==='voicevox'?'voicevox':'edge';
 const _vsel=document.getElementById('character_voicevox_style');const _vsid=_vsel?parseInt(_vsel.value,10):NaN;
 c.voicevox_style_id=Number.isInteger(_vsid)&&_vsid>0?_vsid:0;
 c.voicevox_label=_vsel&&_vsel.selectedIndex>=0?_vsel.options[_vsel.selectedIndex].textContent:'';
 c.name=name.slice(0,40);if(!existing)characters.push(c);characterId=c.id;editingCharacterId='';
 const b=document.getElementById('character_save_btn');if(b)b.textContent='追加して選択';
 for(const k of CHAR_FIELDS){const el=document.getElementById('character_'+k);if(el)el.value='';}
 const _vp2=document.getElementById('character_voice_provider');if(_vp2)_vp2.value='edge';const _vrow2=document.getElementById('character_voicevox_row');if(_vrow2)_vrow2.style.display='none';
 renderCharacters();renderStoryCharacters();}
function deleteCharacter(id){characters=(Array.isArray(characters)?characters:[]).filter(c=>c&&typeof c==='object'&&c.id!==id); /* jsSelectIdTypeSafe */
 if(characterId===id)characterId=''; if(editingCharacterId===id)editingCharacterId=''; storyCharacterIds=(Array.isArray(storyCharacterIds)?storyCharacterIds:[]).filter(x=>x!==id); /* jsStoryIdsStateSafe */
 renderCharacters();renderStoryCharacters();}
function renderTemplates(){const el=document.getElementById('tpl_list');if(!el){clog('template render no-elem blocked'+errReason({error:'テンプレート一覧欄がありません',error_code:'validation'}));return;} /* jsTemplateStoryElemReason */
 el.innerHTML=(Array.isArray(imageTemplates)&&imageTemplates.length)?imageTemplates.filter(t=>t&&typeof t==='object').map(t=> /* jsCreateDefArraySafe: non-array templates must not crash render */ /* jsDefListElemSafe: null template must not crash settings */
  '<div class="tplrow'+(t.id===imageTemplateId?' sel':'')+'"><button type="button" style="background:none;color:inherit;text-align:left;flex:1;padding:0" onclick=\"selectTemplate('+jsq(t.id)+')\">'
  +(t.id===imageTemplateId?'● ':'○ ')+esc(typeof t.name==='string'?t.name:'')+'　'+esc(typeof t.ratio==='string'?t.ratio:'')+'　' /* jsDefNameTypeSafe */+(Number.isInteger(t.width)&&t.width>=1&&t.width<=8192?t.width:'-')+'×'+(Number.isInteger(t.height)&&t.height>=1&&t.height<=8192?t.height:'-')+'</button>' /* tplDimsStrict: object/huge dims must not render [object Object] */
  +'<button type="button" class="tpldel" onclick=\"deleteTemplate('+jsq(t.id)+')\">削除</button></div>').join('')
  :(clog('templates no-items empty'+errReason({error:'テンプレートはありません',error_code:'not_found'})),'<div style="padding:8px">テンプレートなし</div>');} /* jsTemplatesEmptyReason */
function calcTplSize(){let[a,b]=document.getElementById('tpl_ratio').value.split(':').map(x=>strictNumStr(x)); /* jsTplNumStrict: tampered ratio/long-edge must not become Infinity/hex sizes */
 if(!(a>0&&b>0)){a=16;b=9;} /* jsTplCalcSafe: NaN ratio must not write NaN width/height */
 const L=strictDomNum('tpl_long')>0?strictDomNum('tpl_long'):1920;let w,h; /* jsTplCalcSafe jsTplNumStrict */
 if(a>=b){w=L;h=Math.round(L*b/a);}else{h=L;w=Math.round(L*a/b);}
 w=Math.max(256,Math.min(4096,w-w%2));h=Math.max(256,Math.min(4096,h-h%2));
 document.getElementById('tpl_w').value=w;document.getElementById('tpl_h').value=h;}
async function createTemplate(){const name=document.getElementById('tpl_name').value.trim()||'テンプレート';
 if(!Array.isArray(imageTemplates))imageTemplates=[]; /* jsCreateDefArraySafe */if(imageTemplates.length>=50){clog('template create limit blocked'+errReason({error:'テンプレート上限（50件）に達しています',error_code:'validation'}));return;} /* jsTemplateGuardReason */
 const t={id:uniqueId('t'),name:name,ratio:document.getElementById('tpl_ratio').value,
  width:Math.max(256,Math.min(4096,strictDomNum('tpl_w')||1024)), /* jsTplNumStrict: '1e999' width must fall back, not clamp to 4096 */
  height:Math.max(256,Math.min(4096,strictDomNum('tpl_h')||1024))}; /* jsTplNumStrict */
 imageTemplates.push(t);imageTemplateId=t.id;document.getElementById('tpl_name').value='';
 renderTemplates();showSettingsPane('image-list');}
function selectTemplate(id){if(typeof id!=='string'||!id){clog('template select invalid blocked'+errReason({error:'テンプレート指定が不正です',error_code:'validation'}));return;} /* jsTemplateGuardReason */imageTemplateId=id; /* jsSelectIdTypeSafe */renderTemplates();}
function deleteTemplate(id){if(typeof id!=='string'||!id){clog('template delete invalid blocked'+errReason({error:'テンプレート指定が不正です',error_code:'validation'}));return;} /* jsTemplateGuardReason */imageTemplates=(Array.isArray(imageTemplates)?imageTemplates:[]).filter(t=>t&&typeof t==='object'&&t.id!==id); /* jsSelectIdTypeSafe */
 if(imageTemplateId===id)imageTemplateId=(imageTemplates.length&&typeof imageTemplates[0].id==='string')?imageTemplates[0].id:''; /* jsSelectIdTypeSafe */
 renderTemplates();}
let inputSendMode='button';
try{const _sm=lsGet('magiInputSendMode');if(_sm==='enter'||_sm==='button')inputSendMode=_sm;}catch(e){try{clog('input send mode load storage-error'+errReason(e));}catch(_){}} /* jsInitialLoadReason */
function applyInputSendMode(m,persist){if(m!=='enter'&&m!=='button'){clog('input send mode invalid blocked'+errReason({error:'送信方式指定が不正です',error_code:'validation'}));return;} /* jsModeGuardReason */inputSendMode=m;
 if(persist!==false){try{lsSet('magiInputSendMode',m);}catch(e){try{clog('input send mode save storage-error'+errReason(e));}catch(_){}}} /* jsSettingsPersistReason */
 const sel=document.getElementById('set_send_mode');if(sel&&sel.value!==m)sel.value=m;}
function onSendModeChange(el){applyInputSendMode(el.value,false);clog('input send mode '+inputSendMode);}
function chatKeydown(e){if(inputSendMode!=='enter'||!e)return; /* jsKeydownGuard */
 if(e.key==='Enter'&&!e.shiftKey&&!e.isComposing&&e.keyCode!==229&&typeof e.preventDefault==='function'){e.preventDefault();sendChat();}}
let settingsReturnFocus=null;
function openSettings(){const um=document.getElementById("usermenu");if(um)um.style.display="none";const s=document.getElementById("settings");if(!s){clog('settings open no-pane blocked'+errReason({error:'設定欄がありません',error_code:'validation'}));return;} /* jsSettingsOpenElemReason */if(s.style.display!=="none"){closeSettings();return;}settingsReturnFocus=document.activeElement;settingsProjectId=currentProjectId??0;showSettingsPane(null);s.style.display="block";const sb=document.getElementById("settingsbackdrop");if(sb)sb.style.display="block";else clog('settings open no-backdrop blocked'+errReason({error:'設定背景欄がありません',error_code:'validation'})); /* jsSettingsOpenElemReason */snapshotSettings();loadSettings(true);const f=s.querySelector('.setcat');if(f)f.focus();}
function hideSettings(){settingsProjectId=null;document.getElementById("settings").style.display="none";document.getElementById("settingsbackdrop").style.display="none";if(settingsReturnFocus&&settingsReturnFocus.focus)settingsReturnFocus.focus();if(pendingReload){pendingReload=false;requestReload();}}
function closeSettings(){const s=document.getElementById("settings");if(s.style.display==="none"){clog('settings close not-open blocked'+errReason({error:'設定は開かれていません',error_code:'busy'}));return;} /* jsSettingsCloseReason */revertSettings();hideSettings();loadSettings();}
document.addEventListener("keydown",e=>{if(!e)return; /* jsKeydownGuard */if(e.key!=="Escape")return;
 const img=document.getElementById('imgmenu');if(img&&img.style.display!=='none'){img.style.display='none';return;}
 const mb=document.getElementById('members');if(mb&&mb.style.display!=='none'){closeMembers();return;}
 const aed=document.getElementById('asseteditor');if(aed&&aed.style.display!=='none'){closeAssetEditor();return;}
 const vb=document.getElementById('vibemode');if(vb&&vb.style.display!=='none'){closeVibe();return;}
 const rv=document.getElementById('repoview');if(rv&&rv.style.display!=='none'){closeRepoView();return;}
 const cons=document.getElementById('consumption');if(cons&&cons.style.display!=='none'){closeConsumption();return;}
 const sc=document.getElementById('scheduler');if(sc&&sc.style.display!=='none'){closeScheduler();return;}
 const gh=document.getElementById('genhist');if(gh&&gh.style.display!=='none'){closeGenHistory();return;}
 const wk=document.getElementById('wikisearch');if(wk&&wk.style.display!=='none'){closeWikiSearch();return;}
 const cal=document.getElementById('calendar');if(cal&&cal.style.display!=='none'){closeCalendar();return;}
 const me=document.getElementById('movieedit');if(me&&me.style.display!=='none'){closeMovieEdit();return;}
 const ast=document.getElementById('assets');if(ast&&ast.style.display!=='none'){closeAssets();return;}
 const st=document.getElementById('settings');if(st&&st.style.display!=='none'){closeSettings();return;}
 if(panelMode()==='compact'){if(panelState.compact.left){setPanel('left',false);return;}if(panelState.compact.right){setPanel('right',false);return;}}});
const STORY_PRESETS={'おまかせ':['自動','自動','自動'],'映画風':['ゆったり','バランス','控えめ'],'ドラマ風':['標準','寄り中心','控えめ'],'CM風':['テンポ重視','バランス','ダイナミック'],'MV風':['テンポ重視','バランス','ダイナミック'],'ドキュメンタリー風':['標準','引き中心','控えめ'],'解説風':['ゆったり','バランス','固定']};
function applyStoryPreset(){const k=document.getElementById('story_preset').value;const v=Object.prototype.hasOwnProperty.call(STORY_PRESETS,k)?STORY_PRESETS[k]:null;if(!v){if(k!=='おまかせ'&&k!=='カスタム')clog('story preset invalid blocked'+errReason({error:'演出プリセット指定が不正です',error_code:'validation'}));return;} /* jsStoryPresetGuardReason */
 document.getElementById('story_cut').value=v[0];document.getElementById('story_shot').value=v[1];document.getElementById('story_camera').value=v[2];}
function storyCustom(){document.getElementById('story_preset').value='カスタム';}
let storyCharacterIds=[];
function renderStoryCharacters(){const el=document.getElementById('story_characters');if(!el){clog('story characters render no-elem blocked'+errReason({error:'ストーリー登場人物欄がありません',error_code:'validation'}));return;} /* jsTemplateStoryElemReason */
 el.innerHTML=(Array.isArray(characters)?characters:[]).filter(c=>c&&typeof c==='object'&&typeof c.id==='string'&&c.id).map(c=>'<label style="display:inline-block;margin:4px 10px 4px 0"><input type="checkbox" value="'+esc(c.id)+'"'+((Array.isArray(storyCharacterIds)&&storyCharacterIds.includes(c.id))?' checked':'') /* jsStoryIdsStateSafe: non-array story ids must not crash render */+' onchange="toggleStoryCharacter(this)"> '+esc(typeof c.name==='string'?c.name:'')+'</label>').join('')||'なし'; /* jsStoryCharElemSafe: null character must not crash story settings */}
function toggleStoryCharacter(cb){if(!cb||typeof cb.value!=='string'||!cb.value){clog('story cast invalid blocked'+errReason({error:'キャラクター指定が不正です',error_code:'validation'}));return;} /* jsStoryIdsStateSafe jsStoryCastGuardReason: object id must not enter cast */if(!Array.isArray(storyCharacterIds))storyCharacterIds=[]; /* jsStoryIdsStateSafe */if(cb.checked){if(storyCharacterIds.length>=2&&!storyCharacterIds.includes(cb.value)){cb.checked=false;clog('story cast limit blocked'+errReason({error:'登場キャラクターは2人までです',error_code:'validation'}));return;} /* jsStoryCastGuardReason */if(!storyCharacterIds.includes(cb.value))storyCharacterIds.push(cb.value);}else storyCharacterIds=storyCharacterIds.filter(x=>x!==cb.value);}
function readStory(){return{preset:document.getElementById('story_preset').value,cut:document.getElementById('story_cut').value,cut_count:strictDomNum('story_cut_count')||12 /* jsStoryVoiceNumStrict */,shot:document.getElementById('story_shot').value,camera:document.getElementById('story_camera').value,direction:document.getElementById('story_direction').value,character_ids:(Array.isArray(storyCharacterIds)?storyCharacterIds.filter(x=>typeof x==='string'):[]).slice(0,2) /* jsStoryIdsStateSafe */};}
function writeStory(st){st=(st&&typeof st==='object'&&!Array.isArray(st))?st:{}; /* jsWriteStoryStrict: tampered story fields must not blank selects or fill [object Object] */document.getElementById('story_preset').value=['おまかせ','映画風','ドラマ風','CM風','MV風','ドキュメンタリー風','解説風','カスタム'].includes(st.preset)?st.preset:'おまかせ'; /* jsWriteStoryStrict */document.getElementById('story_cut').value=['自動','ゆったり','標準','テンポ重視','カット数指定'].includes(st.cut)?st.cut:'自動'; /* jsWriteStoryStrict */document.getElementById('story_cut_count').value=(Number.isInteger(st.cut_count)&&st.cut_count>=1&&st.cut_count<=200)?st.cut_count:12; /* jsWriteStoryStrict */document.getElementById('story_shot').value=['自動','バランス','引き中心','寄り中心'].includes(st.shot)?st.shot:'自動';document.getElementById('story_camera').value=['自動','固定','控えめ','標準','ダイナミック'].includes(st.camera)?st.camera:'自動';document.getElementById('story_direction').value=typeof st.direction==='string'?st.direction:''; /* jsWriteStoryStrict */storyCharacterIds=Array.isArray(st.character_ids)?[...new Set(st.character_ids.filter(x=>typeof x==='string'))].slice(0,2):[];renderStoryCharacters();}
function auditionVoice(){const preset=document.getElementById('voice_preset').value;
 if(preset==='発話なし'){clog('voice audition no-speech blocked'+errReason({error:'発話なしが選択されています',error_code:'voice_no_speech'})) /* jsVoiceNoSpeechReason */;return;}
 if(!('speechSynthesis' in window)){clog('voice audition unsupported-browser'+errReason({error:'音声合成に未対応のブラウザです',error_code:'speech_unsupported'}));return;} /* jsVoiceAuditionReason */
 const pitchMap={'佐藤 健一（大人・男性）':0.8,'鈴木 美咲（大人・女性）':1.1,'高橋 翔（ヤング・男性）':1.0,'田中 葵（ヤング・女性）':1.3,'伊藤 蓮（学生・男子）':1.2,'渡辺 結衣（学生・女子）':1.5,'山本 颯太（子供・男の子）':1.7,'中村 ひまり（子供・女の子）':1.9,'男性・低音':0.6,'女性・落ち着き':0.9,'中性的':1.0,'機械音声':0.5};const pitch=Object.prototype.hasOwnProperty.call(pitchMap,preset)?pitchMap[preset]:1.0;
 const u=new SpeechSynthesisUtterance('こんにちは。ボイス設定の試聴です。');
 u.lang='ja-JP';u.pitch=pitch;const _rate=strictDomNum('voice_speed');u.rate=Number.isFinite(_rate)?Math.max(0.5,Math.min(2,_rate)):1; /* jsStoryVoiceNumStrict */
 const _voices=(typeof speechSynthesis.getVoices==='function'?speechSynthesis.getVoices():[]);const vs=(Array.isArray(_voices)?_voices:[]).filter(v=>v&&typeof v.lang==='string'&&v.lang.indexOf('ja')===0); /* jsVoiceAuditionGuard: null voice/non-string lang must not crash audition */
 if(vs.length)u.voice=vs[0];
 u.onerror=ev=>{clog('voice audition speech-error'+errReason({error:'音声合成エラー: '+((ev&&typeof ev.error==='string'&&ev.error)?ev.error:'理由不明'),error_code:'speech_error'}));}; /* jsVoiceAuditionReason */ if(typeof speechSynthesis.cancel==='function')speechSynthesis.cancel();if(typeof speechSynthesis.speak!=='function'){clog('voice audition speak-unavailable'+errReason({error:'音声合成speakが利用できません',error_code:'speech_unsupported'}));return;} /* jsVoiceAuditionReason */ speechSynthesis.speak(u); /* jsVoiceAuditionGuard */clog('voice audition '+preset);}
function readVoice(){return{preset:document.getElementById('voice_preset').value,custom:document.getElementById('voice_custom').value,speed:strictDomNum('voice_speed')||1 /* jsStoryVoiceNumStrict: '1e999' speed must fall back to 1, not serialize as null/Infinity */};}
function writeVoice(v){v=(v&&typeof v==='object'&&!Array.isArray(v))?v:{};const sel=document.getElementById('voice_preset');sel.value=(typeof v.preset==='string'&&[...sel.options].some(o=>o.value===v.preset))?v.preset:'未指定';document.getElementById('voice_custom').value=typeof v.custom==='string'?v.custom:'';const sp=(typeof v.speed==='number'&&Number.isFinite(v.speed))?Math.max(0.5,Math.min(2,v.speed)):1;document.getElementById('voice_speed').value=sp;document.getElementById('voice_speed_val').textContent=sp.toFixed(1)+'倍'; /* jsVoiceTreeNumStrict */}
let voiceGenBusy=false,voiceListSeq=0,voicePlayingId=0;const voiceDeleting=new Set();
async function loadVoiceGenerations(){const el=document.getElementById('voice_gen_list');if(!el){clog('voice generations load no-elem blocked'+errReason({error:'音声生成履歴欄がありません',error_code:'validation'}));return;} /* jsVoiceScopeElemReason */const seq=++voiceListSeq;
 try{const j=await api('voice_list');if(seq!==voiceListSeq)return;
  const items=(Array.isArray(j.items)?j.items:[]).filter(it=>it&&typeof it==='object'); /* jsVoiceListElemSafe: null item must not crash voice list */
  el.innerHTML=items.length?items.map(it=>{const id=Number.isInteger(it.id)?it.id:0;if(id<=0)return '';return '<div style="border-top:1px solid var(--border,#8884);padding:6px 0"><div>'+esc(typeof it.text==='string'?it.text:'')+'</div><div style="opacity:.75;font-size:.9em">'+esc(typeof it.preset==='string'?it.preset:'')+'　'+esc(typeof it.created_at==='string'?it.created_at:'')+'</div><button type="button" onclick="playVoiceGeneration('+id+')">再生</button> <a href="?api=voice_audio&dl=1&id='+id+'" download>ダウンロード</a> <button type="button" onclick="deleteVoiceGeneration('+id+')">削除</button></div>';}).join(''):'';
 }catch(e){clog('voice list request-error'+errReason(e));}}
function playVoiceGeneration(id){if(!Number.isInteger(id)||id<=0){clog('voice play invalid blocked'+errReason({error:'音声指定が不正です',error_code:'validation'}));return;} /* jsVoiceGenGuardReason */voicePlayingId=id;
 const out=document.getElementById('voice_gen_out'),a=document.getElementById('voice_gen_audio');
 out.style.display='block';a.src='?api=voice_audio&id='+id;
 document.getElementById('voice_gen_dl').href='?api=voice_audio&dl=1&id='+id;a.play().catch(e=>{clog('voice play play-error'+errReason(e));});} /* jsVoicePlayReason */
async function deleteVoiceGeneration(id){if(!Number.isInteger(id)||id<=0||voiceDeleting.has(id)){clog('voice delete '+(voiceDeleting.has(id)?'busy':'invalid')+' blocked'+errReason({error:voiceDeleting.has(id)?'音声削除中です':'音声指定が不正です',error_code:voiceDeleting.has(id)?'busy':'validation'}));return;} /* jsVoiceGenGuardReason */
 voiceDeleting.add(id);
 try{await api('voice_delete',{method:'POST',body:JSON.stringify({id:id})});
  if(voicePlayingId===id){voicePlayingId=0;const a=document.getElementById('voice_gen_audio');
   a.pause();a.removeAttribute('src');a.load();
   document.getElementById('voice_gen_dl').href='#';
   document.getElementById('voice_gen_out').style.display='none';}
  loadVoiceGenerations();}
 catch(e){clog('voice delete request-error'+errReason(e));document.getElementById('voice_gen_msg').textContent='音声削除失敗'+errReason(e);} /* jsVoiceFailReason */
 finally{voiceDeleting.delete(id);}}
async function generateVoice(){if(voiceGenBusy){clog('voice generate busy blocked'+errReason({error:'音声生成中です',error_code:'busy'}));return;} /* jsBusyReason */
 const text=document.getElementById('voice_gen_text').value.trim();
 const msg=document.getElementById('voice_gen_msg');
 if(!text){msg.textContent='生成テキストを入力してください'+errReason({error:'生成テキスト未入力',error_code:'validation'}); /* jsVoiceValidationScreenReason */clog('voice generate empty blocked'+errReason({error:'生成テキスト未入力',error_code:'validation'}));return;} /* jsValidationReason */
 if(text.length>1000){msg.textContent='生成テキストは1000字までです'+errReason({error:'生成テキスト1000字超',error_code:'validation'}); /* jsVoiceValidationScreenReason */clog('voice generate too-long blocked'+errReason({error:'生成テキスト1000字超',error_code:'validation'}));return;} /* jsValidationReason */
 if(document.getElementById('voice_preset').value==='発話なし'){msg.textContent='発話なしでは生成できません'+errReason({error:'発話なしでは生成できません',error_code:'voice_no_speech'}); /* jsVoiceValidationScreenReason */clog('voice generate no-speech blocked'+errReason({error:'発話なしでは生成できません',error_code:'voice_no_speech'}));return;} /* jsValidationReason */
 voiceGenBusy=true;const btn=document.getElementById('voice_gen_btn');btn.disabled=true;msg.textContent='生成中…';
 try{const v=readVoice();
  const r=await fetchWithTimeout('?api=voice_generate',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':csrf},body:JSON.stringify({text:text,preset:v.preset,custom:v.custom,speed:v.speed})},90000);
  const j=await r.json().catch(pe=>({__parseError:pe}));if(!r.ok)throw (j&&typeof j.error==='string'&&j.error)?j:{error:'HTTP '+r.status+(j&&j.__parseError?'（応答JSON解析失敗: '+String(j.__parseError&&j.__parseError.message||j.__parseError).slice(0,120)+'）':''),error_code:'http_'+r.status,status:r.status}; /* jsUploadParseReason jsUploadHttpReason */
  if(!Number.isInteger(j.id)||j.id<=0)throw{error:'音声生成応答不正（idなし）',error_code:'bad_response'}; /* jsBadResponseReason */
  msg.textContent='生成しました';clog('voice generated id='+j.id);
  playVoiceGeneration(j.id);loadVoiceGenerations();
 }catch(e){msg.textContent='生成失敗'+errReason(e); /* jsErrMsgTypeSafe jsVoiceGenMsgReason */clog('voice generate request-error'+errReason(e));}
 finally{voiceGenBusy=false;btn.disabled=false;}}
let settingsSnapshot=null,settingsProjectId=null,settingsLoadSeq=0,settingsSaving=false;
function snapshotSettings(){settingsSnapshot={
 chat_viewpoints:document.getElementById('set_viewpoints').value,
 chat_rounds:document.getElementById('set_rounds').value,
 chat_cap:document.getElementById('set_cap').value,
 brightness:{open:magiBrightness.open,local:magiBrightness.local},
 font:{family:magiFont.family,size:magiFont.size},
 image_templates:JSON.parse(JSON.stringify(imageTemplates)),image_template_id:imageTemplateId,image_touches:JSON.parse(JSON.stringify(imageTouches)),image_touch_id:imageTouchId,
 input_send_mode:inputSendMode,persona_model:document.getElementById('set_persona_model')?.value??'local', /* personaModelSetting */
 waitfx_effect:document.getElementById('set_waitfx_effect')?.value??'random', /* waitFxSetting */
 waitfx_interval:wfxIntervalSec, /* waitFxIntervalSetting */
 font_color:magiFontColor, /* fontColorSetting */
 telop_enabled:document.getElementById('set_telop_enabled')?.checked??false, /* telopSetting */
 movie_duration_sec:document.getElementById('set_movie_duration').value,
 movie_subtitles:document.getElementById('set_movie_subtitles').value,
 movie_subtitle_font:document.getElementById('set_movie_subtitle_font').value,
 characters:JSON.parse(JSON.stringify(characters)),character_id:characterId,bgm_presets:JSON.parse(JSON.stringify(bgmPresets)),bgm_id:bgmId,story:readStory(),voice:readVoice(),editing_character_id:editingCharacterId,character_fields:Object.fromEntries(CHAR_FIELDS.map(k=>[k,document.getElementById('character_'+k)?.value??''])),character_voice_provider:document.getElementById('character_voice_provider')?.value??'edge',character_voicevox_style:document.getElementById('character_voicevox_style')?.value??'',character_save_btn:document.getElementById('character_save_btn')?.textContent??''};}
function settingsPid(){return settingsProjectId??(currentProjectId??0);}
function renderSettingsScope(){const el=document.getElementById('settings-scope');if(!el){clog('settings scope render no-elem blocked'+errReason({error:'設定範囲表示欄がありません',error_code:'validation'}));return;} /* jsVoiceScopeElemReason */
 const cur=(Array.isArray(projectRows)?projectRows:[]).find(r=>r&&typeof r==='object'&&r.id===settingsPid()); /* jsSchedProjElemSafe */
 el.textContent='プロジェクト追随の設定は「'+(cur&&typeof cur.name==='string'&&cur.name?cur.name:'一時チャット')+'」に保存されます。共通の設定は全プロジェクト共通です。';}
async function loadSettings(force){const pid=settingsPid();
 const modal=document.getElementById('settings');
 // While editing, background reloads (loadAll after a chat send, WS
 // events) must not overwrite unsaved edits or reset the snapshot.
 if(!force&&modal&&modal.style.display!=='none')return;
 const seq=++settingsLoadSeq;
 if(modal&&modal.style.display!=='none'&&settingsProjectId!==null&&pid!==(currentProjectId??0))return;
 try{const j=await api('settings&pid='+pid);if(seq!==settingsLoadSeq||pid!==settingsPid())return;const st=j.settings||{};renderSettingsScope();
 document.getElementById('set_viewpoints').value=[1,2,3,5].includes(st.chat_viewpoints)?String(st.chat_viewpoints):'1'; /* jsSettingsLoadStrict: tampered viewpoints/rounds must not blank selects */
 document.getElementById('set_rounds').value=[1,2,3].includes(st.chat_rounds)?String(st.chat_rounds):'1'; /* jsSettingsLoadStrict */
 document.getElementById('set_cap').value=(Number.isInteger(st.chat_cap)&&st.chat_cap>=500&&st.chat_cap<=10000)?st.chat_cap:4000; /* jsSettingsLoadStrict */renderMode(st.mode);
 imageTemplates=Array.isArray(st.image_templates)?st.image_templates:[];imageTemplateId=typeof st.image_template_id==='string'?st.image_template_id:'';renderTemplates();imageTouches=Array.isArray(st.image_touches)?st.image_touches:[];imageTouchId=typeof st.image_touch_id==='string'?st.image_touch_id:'';renderTouches(); // settingsArrayGuard
 applyInputSendMode(st.input_send_mode);
 const _pmEl=document.getElementById('set_persona_model');if(_pmEl)_pmEl.value=st.persona_model==='codex'?'codex':'local'; /* personaModelSetting */
 const _wfEl=document.getElementById('set_waitfx_effect');if(_wfEl){_wfEl.value=(typeof st.waitfx_effect==='string'&&(st.waitfx_effect==='random'||WFX_NAMES.indexOf(st.waitfx_effect)>=0))?st.waitfx_effect:'random';wfxApplySetting(_wfEl.value);} /* waitFxSetting */
 magiFontColor=(typeof st.font_color==='string'&&/^#[0-9a-fA-F]{6}$/.test(st.font_color))?st.font_color.toLowerCase():'';applyFontColor(); /* fontColorSetting */
 const _tlEl=document.getElementById('set_telop_enabled');if(_tlEl)_tlEl.checked=st.telop_enabled===true;telopApply(st.telop_enabled===true); /* telopSetting */
 const _wiEl=document.getElementById('set_waitfx_interval');if(_wiEl){const _wiv=(typeof st.waitfx_interval==='number'&&WFX_INTERVALS.indexOf(st.waitfx_interval)>=0)?st.waitfx_interval:15;_wiEl.value=String(_wiv);wfxApplyInterval(_wiv);} /* waitFxIntervalSetting */
 document.getElementById('set_movie_duration').value=(Number.isInteger(st.movie_duration_sec)&&st.movie_duration_sec>=1&&st.movie_duration_sec<=3600)?st.movie_duration_sec:30; /* jsSettingsLoadStrict */
 document.getElementById('set_movie_subtitles').value=(st.movie_subtitles===false||st.movie_subtitles===0||st.movie_subtitles==='false'||st.movie_subtitles==='0')?'0':'1'; /* jsSettingsLoadStrict: 'false' string must turn subtitles off */
 document.getElementById('set_movie_subtitle_font').value=(['notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'].includes(st.movie_subtitle_font))?st.movie_subtitle_font:''; /* jsNotoSubtitleAllowlist: 'notoevil' must not blank select or trigger css load */ ensureNotoCss(document.getElementById('set_movie_subtitle_font').value);
 characters=Array.isArray(st.characters)?st.characters:[];characterId=typeof st.character_id==='string'?st.character_id:'';renderCharacters();bgmPresets=Array.isArray(st.bgm_presets)?st.bgm_presets:[];bgmId=typeof st.bgm_id==='string'?st.bgm_id:'';renderBgm();writeStory(st.story);writeVoice(st.voice);
 snapshotSettings();}catch(e){clog('settings apply apply-error'+errReason(e));/* keep the pre-edit snapshot so revert still works */}} /* jsSilentInitReason */
async function saveSettings(){if(settingsSaving){clog('settings save busy blocked'+errReason({error:'設定保存中です',error_code:'busy'}));return;} /* jsAuthSettingsBusyReason */settingsSaving=true;const pid=settingsPid();const _sm=document.getElementById('setmsg');if(_sm)_sm.textContent='';try{const j=await api('settings',{method:'POST',body:JSON.stringify({
 project_id:pid,
 chat_viewpoints:strictDomNum('set_viewpoints'), /* jsSettingsNumStrict */
 chat_rounds:strictDomNum('set_rounds'), /* jsSettingsNumStrict */
 chat_cap:strictDomNum('set_cap'), /* jsSettingsNumStrict */
 input_send_mode:inputSendMode,persona_model:document.getElementById('set_persona_model')?.value, /* personaModelSetting: undefined on non-operator renders is dropped from the JSON body, leaving the stored value untouched */
 waitfx_effect:document.getElementById('set_waitfx_effect')?.value, /* waitFxSetting */
 waitfx_interval:wfxIntervalSec, /* waitFxIntervalSetting */
 font_color:magiFontColor, /* fontColorSetting */
 telop_enabled:document.getElementById('set_telop_enabled')?.checked??false, /* telopSetting */
 image_templates:imageTemplates,image_template_id:imageTemplateId,image_touches:imageTouches,image_touch_id:imageTouchId,
 movie_duration_sec:strictDomNum('set_movie_duration')||30, /* jsSettingsNumStrict: '1e999' duration must fall back to 30 */
 movie_subtitles:document.getElementById('set_movie_subtitles').value==='1',
 movie_subtitle_font:document.getElementById('set_movie_subtitle_font').value,
 characters:characters,character_id:characterId,bgm_presets:bgmPresets,bgm_id:bgmId,story:readStory(),voice:readVoice()})});
 const st=j.settings||{};
 if(pid!==settingsPid()){clog('settings saved (project switched, apply skipped)'+errReason({error:'保存中にプロジェクトが切り替わったため画面反映を省略しました',error_code:'busy'}));return;} /* jsSettingsPidReason */
 if(Array.isArray(st.image_templates)){imageTemplates=st.image_templates;imageTemplateId=typeof st.image_template_id==='string'?st.image_template_id:imageTemplateId; /* jsSettingsSaveRespStrict: object id/array must not poison settings state */renderTemplates();} if(Array.isArray(st.image_touches))imageTouches=st.image_touches; imageTouchId=typeof st.image_touch_id==='string'?st.image_touch_id:imageTouchId; /* jsSettingsSaveRespStrict */renderTouches(); if(Array.isArray(st.characters))characters=st.characters; characterId=typeof st.character_id==='string'?st.character_id:characterId; /* jsSettingsSaveRespStrict */renderCharacters(); if(Array.isArray(st.bgm_presets))bgmPresets=st.bgm_presets; bgmId=typeof st.bgm_id==='string'?st.bgm_id:bgmId; /* jsSettingsSaveRespStrict */renderBgm();if(st.story)writeStory(st.story);if(st.voice)writeVoice(st.voice);document.getElementById('set_movie_subtitle_font').value=(['notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'].includes(st.movie_subtitle_font))?st.movie_subtitle_font:''; /* jsNotoSubtitleAllowlist: snapshot must hold server value, not rejected UI value */
 try{lsSet('magiBrightnessOpen',String(magiBrightness.open));
 lsSet('magiBrightnessLocal',String(magiBrightness.local));
 lsSet('magiInputSendMode',inputSendMode);persistFont();}catch(e){try{clog('settings persist storage-error'+errReason(e));}catch(_){}} /* jsSettingsPersistReason */
 if(typeof st.waitfx_effect==='string')wfxApplySetting(st.waitfx_effect); /* waitFxSetting */
 if(typeof st.waitfx_interval==='number')wfxApplyInterval(st.waitfx_interval); /* waitFxIntervalSetting */
 if(typeof st.font_color==='string'){magiFontColor=/^#[0-9a-fA-F]{6}$/.test(st.font_color)?st.font_color.toLowerCase():'';applyFontColor();} /* fontColorSetting */
 if(typeof st.telop_enabled==='boolean')telopApply(st.telop_enabled); /* telopSetting */
 snapshotSettings();clog('settings saved');hideSettings();
 }catch(e){clog('settings save save-error'+errReason(e));const _smf=document.getElementById('setmsg');if(_smf)_smf.textContent='保存できませんでした'+errReason(e);}finally{settingsSaving=false;}} /* settingsSaveFailVisible */
function revertSettings(){if(!settingsSnapshot){clog('settings revert no-snapshot blocked'+errReason({error:'復元用スナップショットがありません',error_code:'validation'}));return;} /* jsRevertGuardReason */const sn=settingsSnapshot;
 document.getElementById('set_viewpoints').value=['1','2','3','5'].includes(sn.chat_viewpoints)?sn.chat_viewpoints:'1'; /* jsRevertSnapshotStrict: tampered snapshot must not blank selects */
 document.getElementById('set_rounds').value=['1','2','3'].includes(sn.chat_rounds)?sn.chat_rounds:'1'; /* jsRevertSnapshotStrict */
 document.getElementById('set_cap').value=(typeof sn.chat_cap==='string'&&/^[0-9]{1,9}$/.test(sn.chat_cap)&&+sn.chat_cap>=500&&+sn.chat_cap<=10000)?sn.chat_cap:'4000'; /* jsRevertSnapshotStrict */
 magiBrightness.open=sn.brightness.open;magiBrightness.local=sn.brightness.local;
 try{lsSet('magiBrightnessOpen',String(sn.brightness.open));
 lsSet('magiBrightnessLocal',String(sn.brightness.local));}catch(e){try{clog('settings revert persist storage-error'+errReason(e));}catch(_){}} /* jsSettingsPersistReason */
 applyBrightness();if(sn.font){magiFont.family=sn.font.family;magiFont.size=sn.font.size;applyFont();persistFont();}if(sn.input_send_mode)applyInputSendMode(sn.input_send_mode);
 if(sn.persona_model!==undefined){const _rpm=document.getElementById('set_persona_model');if(_rpm)_rpm.value=sn.persona_model==='codex'?'codex':'local';} /* personaModelSetting */
 if(sn.waitfx_effect!==undefined){const _rwf=document.getElementById('set_waitfx_effect');const _wv=(typeof sn.waitfx_effect==='string'&&(sn.waitfx_effect==='random'||WFX_NAMES.indexOf(sn.waitfx_effect)>=0))?sn.waitfx_effect:'random';if(_rwf)_rwf.value=_wv;wfxApplySetting(_wv);} /* waitFxSetting */
 if(sn.waitfx_interval!==undefined)wfxApplyInterval(sn.waitfx_interval); /* waitFxIntervalSetting */
 if(sn.font_color!==undefined){magiFontColor=sn.font_color;applyFontColor();} /* fontColorSetting */
 if(sn.telop_enabled!==undefined){const _rtl=document.getElementById('set_telop_enabled');if(_rtl)_rtl.checked=sn.telop_enabled===true;telopApply(sn.telop_enabled===true);} /* telopSetting */
 if(Array.isArray(sn.image_templates)){imageTemplates= /* jsRevertDefArraySafe: non-array snapshot list must not crash render/create */JSON.parse(JSON.stringify(sn.image_templates));
  imageTemplateId=typeof sn.image_template_id==='string'?sn.image_template_id:''; /* jsRevertSnapshotStrict: object id must not poison state */renderTemplates();}
 if(Array.isArray(sn.image_touches))imageTouches= /* jsRevertDefArraySafe */JSON.parse(JSON.stringify(sn.image_touches));
 imageTouchId=typeof sn.image_touch_id==='string'?sn.image_touch_id:''; /* jsRevertSnapshotStrict */renderTouches();
 if(sn.movie_duration_sec!==undefined)document.getElementById('set_movie_duration').value=(typeof sn.movie_duration_sec==='string'&&/^[0-9]{1,9}$/.test(sn.movie_duration_sec)&&+sn.movie_duration_sec>=1&&+sn.movie_duration_sec<=3600)?sn.movie_duration_sec:'30'; /* jsRevertSnapshotStrict */
 if(sn.movie_subtitles!==undefined)document.getElementById('set_movie_subtitles').value=sn.movie_subtitles==='0'?'0':'1'; /* jsRevertSnapshotStrict */
 if(sn.movie_subtitle_font!==undefined)document.getElementById('set_movie_subtitle_font').value=(['notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'].includes(sn.movie_subtitle_font))?sn.movie_subtitle_font:''; /* jsNotoSubtitleAllowlist */
 if(Array.isArray(sn.characters))characters= /* jsRevertDefArraySafe */JSON.parse(JSON.stringify(sn.characters));
 characterId=typeof sn.character_id==='string'?sn.character_id:''; /* jsRevertSnapshotStrict */renderCharacters(); if(Array.isArray(sn.bgm_presets))bgmPresets= /* jsRevertDefArraySafe */JSON.parse(JSON.stringify(sn.bgm_presets)); bgmId=typeof sn.bgm_id==='string'?sn.bgm_id:''; /* jsRevertSnapshotStrict */renderBgm();if(sn.story)writeStory(sn.story);if(sn.voice)writeVoice(sn.voice);
 if(sn.editing_character_id!==undefined){editingCharacterId=sn.editing_character_id;
  for(const k of CHAR_FIELDS){const el=document.getElementById('character_'+k);if(el)el.value=typeof sn.character_fields?.[k]==='string'?sn.character_fields[k]:'';} /* jsRevertSnapshotStrict: object character field must not fill [object Object] */
  const _rvp=document.getElementById('character_voice_provider');if(_rvp)_rvp.value=sn.character_voice_provider==='voicevox'?'voicevox':'edge';const _rvrow=document.getElementById('character_voicevox_row');if(_rvrow)_rvrow.style.display=sn.character_voice_provider==='voicevox'?'':'none';if(sn.character_voice_provider==='voicevox')loadVoicevoxSpeakers(sn.character_voicevox_style||0);
  const b=document.getElementById('character_save_btn');if(b&&typeof sn.character_save_btn==='string'&&sn.character_save_btn)b.textContent=sn.character_save_btn;} /* jsRevertSnapshotStrict */
 clog('settings reverted');}
let magiMode='local';
try{const cachedMode=lsGet('magiMode');if(cachedMode==='open'||cachedMode==='local')magiMode=cachedMode;}catch(e){try{clog('mode load storage-error'+errReason(e));}catch(_){}} /* jsInitialLoadReason */
function applyModeTheme(m){document.body.classList.toggle('mode-open',m==='open');document.body.classList.toggle('mode-local',m!=='open');document.body.dataset.mode=m;}
applyModeTheme(magiMode);
const magiBrightness={open:100,local:100};
try{for(const _k of['open','local']){const _bv=strictIntStr(lsGet(_k==='open'?'magiBrightnessOpen':'magiBrightnessLocal')); /* jsStrictIntParse */if(_bv>=50&&_bv<=150)magiBrightness[_k]=_bv;}}catch(e){try{clog('brightness load storage-error'+errReason(e));}catch(_){}} /* jsInitialLoadReason */
function applyBrightness(v){if(v===undefined)v=magiBrightness[magiMode];
 v=Math.max(50,Math.min(150,Math.round(strictNum(v))||100));magiBrightness[magiMode]=v; /* jsDisplayNumStrict: true/'0x64' brightness must fall back to 100 */
 document.documentElement.style.setProperty('--magi-brightness',v/100);
 const base=magiMode==='open'?[250,240,230]:[20,16,31];
 document.body.style.backgroundColor='rgb('+base.map(c=>Math.max(0,Math.min(255,Math.round(c*v/100)))).join(',')+')';
 const sl=document.getElementById('set_brightness'),vl=document.getElementById('set_brightness_val');
 if(sl&&strictNumStr(sl.value)!==v)sl.value=v;if(vl)vl.textContent=v+'%';} /* jsDisplayNumStrict */
function onBrightnessInput(el){applyBrightness(strictNumStr(el.value));} /* jsDisplayNumStrict */
applyBrightness();
const MAGI_FONTS={sans:'"Hiragino Kaku Gothic ProN","Hiragino Sans","Yu Gothic UI","Yu Gothic",Meiryo,sans-serif',yugothic:'"Yu Gothic UI","Yu Gothic","Hiragino Kaku Gothic ProN",Meiryo,sans-serif',hiragino:'"Hiragino Kaku Gothic ProN","Hiragino Sans","Yu Gothic",Meiryo,sans-serif',meiryo:'Meiryo,"Yu Gothic UI","Hiragino Kaku Gothic ProN",sans-serif',mincho:'"Yu Mincho","Hiragino Mincho ProN","MS PMincho",serif',mono:'ui-monospace,Menlo,Consolas,"Courier New",monospace',notosansjp:'"Noto Sans JP","Hiragino Kaku Gothic ProN","Yu Gothic",Meiryo,sans-serif',notoserifjp:'"Noto Serif JP","Yu Mincho","Hiragino Mincho ProN",serif',notosansmono:'"Noto Sans Mono","Noto Sans JP",ui-monospace,Menlo,Consolas,monospace',notosans:'"Noto Sans","Noto Sans JP","Hiragino Kaku Gothic ProN",sans-serif',notoserif:'"Noto Serif","Noto Serif JP","Yu Mincho",serif',notosansmonocjkjp:'"Noto Sans Mono CJK JP","Noto Sans Mono",ui-monospace,Menlo,Consolas,monospace',zenmarugothic:'"Zen Maru Gothic","Noto Sans JP",sans-serif',mplusrounded:'"M PLUS Rounded 1c","Noto Sans JP",sans-serif',kosugimaru:'"Kosugi Maru","Noto Sans JP",sans-serif',hachimarupop:'"Hachi Maru Pop","Noto Sans JP",sans-serif',mochiypopone:'"Mochiy Pop One","Noto Sans JP",sans-serif',kiwimaru:'"Kiwi Maru","Noto Sans JP",serif',yuseimagic:'"Yusei Magic","Noto Sans JP",sans-serif',kaiseidecol:'"Kaisei Decol","Noto Sans JP",serif',mplus1p:'"M PLUS 1p","Noto Sans JP",sans-serif',bizudpgothic:'"BIZ UDPGothic","Noto Sans JP",sans-serif',delagothicone:'"Dela Gothic One","Noto Sans JP",sans-serif',darumadrop:'"Darumadrop One","Noto Sans JP",sans-serif',dotgothic16:'"DotGothic16","Noto Sans JP",sans-serif',kleeone:'"Klee One","Noto Sans JP",sans-serif',yomogi:'"Yomogi","Noto Sans JP",sans-serif',zenkurenaido:'"Zen Kurenaido","Noto Sans JP",sans-serif',yujisyuku:'"Yuji Syuku","Noto Sans JP",serif',yujiboku:'"Yuji Boku","Noto Sans JP",serif',yujimai:'"Yuji Mai","Noto Sans JP",serif',newtegomin:'"New Tegomin","Noto Sans JP",serif',reggaeone:'"Reggae One","Noto Sans JP",sans-serif',rampartone:'"Rampart One","Noto Sans JP",sans-serif',shipporiminchob1:'"Shippori Mincho B1","Noto Sans JP",serif',zenoldmincho:'"Zen Old Mincho","Noto Sans JP",serif'};function ensureNotoCss(k){if(!['notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp'].includes(k)&&!['zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'].includes(k))return; /* jsEnsureFontCssGuard: standard/empty/tampered font must not load noto.css */const extra=['zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'];const isExtra=extra.includes(k);const id=isExtra?'magi-font-'+k:'magi-noto-css';if(!document.getElementById(id)){const l=document.createElement('link');l.id=id;l.rel='stylesheet';l.href=isExtra?'fonts/extra/'+k+'.css':'fonts/noto.css';l.onerror=()=>{try{clog('font css load failed '+k+errReason({error:'フォントCSS読込失敗',error_code:'font_css_load'}));}catch(_){} l.remove();}; /* jsFontCssReason: failed load must leave reason and allow retry */document.head.appendChild(l);}}function notoFontStack(k){return Object.prototype.hasOwnProperty.call(MAGI_FONTS,k)?MAGI_FONTS[k]:'';}
const magiFont={family:'sans',size:16};
let magiFontColor=''; /* fontColorSetting: '' = theme default; otherwise #rrggbb overriding the main text color */
function applyFontColor(){const v=(typeof magiFontColor==='string'&&/^#[0-9a-fA-F]{6}$/.test(magiFontColor))?magiFontColor.toLowerCase():'';magiFontColor=v;if(v)document.documentElement.style.setProperty('--magi-font-color',v);else document.documentElement.style.removeProperty('--magi-font-color');const ci=document.getElementById('set_font_color');if(ci){const disp=v||(document.body.classList.contains('mode-open')?'#3d3428':'#e2e8f0');if(ci.value!==disp)ci.value=disp;}} /* fontColorSetting */
function onFontColorInput(el){magiFontColor=el.value;applyFontColor();} /* fontColorSetting */
function onFontColorReset(){magiFontColor='';applyFontColor();} /* fontColorSetting */
try{const _ff2=lsGet('magiFontFamily');if(Object.prototype.hasOwnProperty.call(MAGI_FONTS,_ff2))magiFont.family=_ff2;const _fs2=strictIntStr(lsGet('magiFontSize')); /* jsStrictIntParse */if(_fs2>=12&&_fs2<=24)magiFont.size=_fs2;}catch(e){try{clog('font load storage-error'+errReason(e));}catch(_){}} /* jsInitialLoadReason */
function applyFont(){if(!Object.prototype.hasOwnProperty.call(MAGI_FONTS,magiFont.family))magiFont.family='sans';magiFont.size=Math.max(12,Math.min(24,Math.round(strictNum(magiFont.size))||16)); /* jsDisplayNumStrict */
 ensureNotoCss(magiFont.family);document.documentElement.style.setProperty('--magi-font-family',MAGI_FONTS[magiFont.family]);
 document.documentElement.style.setProperty('--magi-font-scale',magiFont.size/16);
 const sel=document.getElementById('set_font_family');if(sel&&sel.value!==magiFont.family)sel.value=magiFont.family;
 const sl=document.getElementById('set_font_size'),ni=document.getElementById('set_font_size_num');
 if(sl&&strictNumStr(sl.value)!==magiFont.size)sl.value=magiFont.size;if(ni&&document.activeElement!==ni&&strictNumStr(ni.value)!==magiFont.size)ni.value=magiFont.size;} /* jsDisplayNumStrict */
function onFontFamilyChange(el){magiFont.family=el.value;applyFont();}
function onFontSizeInput(el){magiFont.size=strictNumStr(el.value);applyFont();} /* jsDisplayNumStrict */
function onFontSizeNumInput(el){const n=strictNumStr(el.value);if(Number.isFinite(n)&&n>=12&&n<=24){magiFont.size=n;applyFont();}} /* jsDisplayNumStrict: live-apply only while the typed value is in range; the slider and preview follow via applyFont */
function onFontSizeNumChange(el){const n=strictNumStr(el.value);magiFont.size=Number.isFinite(n)?n:16;applyFont();el.value=magiFont.size;} /* jsDisplayNumStrict: on commit, applyFont clamps into 12-24 and the field is rewritten to the effective value */
function persistFont(){try{lsSet('magiFontFamily',magiFont.family);lsSet('magiFontSize',String(magiFont.size));}catch(e){try{clog('font persist storage-error'+errReason(e));}catch(_){}}} /* jsSettingsPersistReason */
applyFont();
function renderMode(m){if(m!=='open'&&m!=='local'){clog('mode switch invalid blocked'+errReason({error:'モード指定が不正です',error_code:'validation'}));return;} /* jsModeGuardReason */magiMode=m;applyModeTheme(m);applyBrightness();try{lsSet('magiMode',m);}catch(e){try{clog('mode persist storage-error'+errReason(e));}catch(_){}} /* jsSettingsPersistReason */
 const b=document.getElementById('modebtn');if(!b){clog('mode button no-elem missing'+errReason({error:'モードボタンがありません',error_code:'validation'}));return;} /* jsButtonMissingReason */
 b.textContent=m==='open'?'オープン':'ローカル';b.classList.toggle('on',m==='open');b.setAttribute('aria-pressed',m==='open'?'true':'false');}
async function toggleMode(){const prev=magiMode,next=magiMode==='open'?'local':'open';renderMode(next);
 try{const j=await api('settings',{method:'POST',body:JSON.stringify({mode:next})});renderMode((j.settings||{}).mode);clog('mode '+magiMode);}
 catch(e){renderMode(prev);clog('mode save save-error'+errReason(e));}} // toggleModeRevert
async function logout(){try{await api('logout',{method:'POST',body:'{}'});}catch(e){clog('logout logout-error'+errReason(e));}finally{location.reload();}} /* jsSilentApiReason */ // logoutFinally
function showApp(username){applyPanels();applyPanelWidths();document.body.classList.add('authed');document.getElementById('login').style.display='none';document.getElementById('app').style.display='flex';
 document.getElementById('sidebar').style.display='flex';applyPanelWidths();
 if(typeof username==='string'&&username)document.getElementById('username').textContent=username; /* jsCsrfUserTypeSafe: object username must not render [object Object] */
 try{const d=sessionStorage.getItem(LS_PREFIX+'magiChatDraft');if(d){const cm=document.getElementById('chatmsg');cm.value=d;autoChatHeight();sessionStorage.removeItem(LS_PREFIX+'magiChatDraft');}}catch(e){try{clog('chat draft restore session-error'+errReason(e));}catch(_){}} /* jsSessionDraftReason */
 loadAll();connectWS();}
function toggleUserMenu(ev){ev.stopPropagation();const m=document.getElementById('usermenu');
 m.style.display=m.style.display==='none'?'block':'none';}
document.addEventListener('click',e=>{const m=document.getElementById('usermenu');
 if(m&&!document.getElementById('userbox').contains(e.target))m.style.display='none';});
let ws=null,wsRetry=1000,statusLoading=false,statusAgain=false;
let consoleSig='',chatSig='',chatErrSeen={}; /* chatErrorReasonConsole */
function clog(msg){const el=document.getElementById('consolelog');msg=(typeof msg==='string'?msg:(typeof msg==='number'&&Number.isFinite(msg)?String(msg):''));msg=msg.replace(/[\r\n]+/g,' ').slice(0,2000); /* jsClogSanitize: one log = one line, bounded */ if(!el){const q=(window.__magiEarlyLogs=window.__magiEarlyLogs||[]);q.push(msg);if(q.length>100)q.shift();return;} /* jsClogEarlyBuffer */ if(window.__magiEarlyLogs&&window.__magiEarlyLogs.length){const q=window.__magiEarlyLogs;delete window.__magiEarlyLogs;q.forEach(m=>clog(m));}
 const t=new Date().toLocaleTimeString('ja-JP',{hour12:false});
 const div=document.createElement('div');div.innerHTML='<span class="t">'+t+'</span> '+esc(msg);
 el.appendChild(div);while(el.children.length>300)el.removeChild(el.firstChild);
 el.scrollTop=el.scrollHeight;}
function errReason(e,_d){ /* jsErrReason2 jsErrReasonCause: failed without reason is undebuggable; say unknown explicitly */ _d=(typeof _d==='number'&&_d>=0)?_d:0;
 let m='';
 if(typeof e==='string')m=e;
 else if(e&&typeof e==='object'){
  if(typeof e.error==='string'&&e.error)m=e.error;
  else if(e.error&&typeof e.error==='object'&&typeof e.error.message==='string')m=e.error.message;
  else if(typeof e.message==='string'&&e.message)m=e.message;
  else if(typeof e.reason==='string'&&e.reason)m=e.reason;
  if(!m&&typeof e.name==='string'&&e.name&&e.name!=='Error')m=e.name; if(e.cause&&_d<3){const _c=errReason(e.cause,_d+1).slice(2);if(_c&&_c.indexOf('理由不明')!==0)m=(m?m+' / cause: ':'cause: ')+_c;} /* jsErrReasonCause */ if(typeof e.error_code==='string'&&/^[a-z0-9_]{1,64}$/.test(e.error_code))m=(m?m+' ':'')+'['+e.error_code+']'; /* jsErrReasonCode */ if(typeof e.error_class==='string'&&/^[A-Za-z_\\\\][A-Za-z0-9_\\\\]*$/.test(e.error_class))m=(m?m+' ':'')+'('+e.error_class+')'; /* jsErrReasonClass */ if(Number.isInteger(e.status)&&e.status>=100&&e.status<=599)m=(m?m+' ':'')+'(HTTP '+e.status+')';}
 return ': '+(m?m.replace(/[\r\n]+/g,' ').slice(0,500):'理由不明（詳細なし）');} /* jsErrReason2 */
function dataHead(v){if(typeof v!=='string')return '';const t=v.replace(/[\x00-\x1F\x7F]+/g,' ').slice(0,40);return t?' head="'+t+'"':'';} /* jsDataHead: short sanitized prefix of unparseable data identifies its source without dumping content */
/* clientDiagModule:start — client_diag (structured diagnostics, Phase 1).
   Separate from clog(): only allowlisted enum values ever leave the device.
   No free text, no input fragments, no stack traces. Auto-send is OFF;
   records stay in an in-memory terminal buffer (max 10, 15 min) until the
   user sends them manually, or while the 10-minute investigation mode runs.
   This module must never call clog()/console.* and must never throw. */
function diagEnums(){return{codes:['JSON_PARSE_FAILED','STORAGE_PARSE_FAILED','WS_FRAME_INVALID','WS_CONNECT_FAILED','API_RESPONSE_INVALID','UNKNOWN_ERROR'],sites:['WS_MESSAGE','LOCAL_STORAGE','CHAT_VIEWPOINTS','CHAT_IMAGES','API_FETCH','WS_CONNECT'],stages:['PARSE_EVENT','PARSE_FIELD','FRAME_CHECK','LOAD','CONNECT','RESPONSE','RENDER','SEND','UNKNOWN'],reasons:['SYNTAX_ERROR','NON_STRING_FRAME','NON_OBJECT_FRAME','NETWORK_ERROR','HTTP_ERROR','TIMEOUT','UNKNOWN'],buckets:['LT_256B','256B_TO_1K','1K_TO_4K','4K_TO_16K','16K_TO_64K','GT_64K'],trail:['WS_CONNECT','WS_MESSAGE','API_RESPONSE','STORAGE_LOAD','STORAGE_SAVE','RENDER','CHAT_SEND','PARSE']};}
function diagState(){return window.__magiDiag||(window.__magiDiag={buf:[],agg:{},trail:[],rate:{last:0,min:[],hour:[]},stats:{invalid:0,rate:0,wsdrop:0,agg:0,sent:0,acked:0},failStreak:0,disabled:false,modeUntil:0,modeTimer:null,seq:0,pending:{},remote:null});}
function diagSizeBucket(n){return n<256?'LT_256B':n<1024?'256B_TO_1K':n<4096?'1K_TO_4K':n<16384?'4K_TO_16K':n<65536?'16K_TO_64K':'GT_64K';}
function diagTrailPush(code){const s=diagState();if(s.trail[s.trail.length-1]!==code){s.trail.push(code);if(s.trail.length>16)s.trail.splice(0,s.trail.length-16);}}
function diagOffsetFromError(e){try{if(!e||typeof e.message!=='string')return null;const m=/position (\d+)/.exec(e.message);if(!m)return null;const n=parseInt(m[1],10);return(Number.isInteger(n)&&n>=0&&n<=100000000)?n:null;}catch(_){return null;}}
function reportDiagnostic(inp){
 try{
  const s=diagState();if(s.disabled)return;
  if(!inp||typeof inp!=='object'){s.stats.invalid++;return;}
  const E=diagEnums();
  const code=inp.code,site=inp.site,stage=(typeof inp.stage==='string'&&inp.stage)?inp.stage:'UNKNOWN',reason=(typeof inp.reason==='string'&&inp.reason)?inp.reason:'UNKNOWN';
  if(E.codes.indexOf(code)<0||E.sites.indexOf(site)<0||E.stages.indexOf(stage)<0||E.reasons.indexOf(reason)<0){s.stats.invalid++;return;}
  const siteId=inp.siteId;
  if(typeof siteId!=='string'||!/^[A-Z][A-Z0-9_]{0,31}$/.test(siteId)){s.stats.invalid++;return;}
  let sizeBucket=null;
  if(typeof inp.sizeBucket==='string'&&E.buckets.indexOf(inp.sizeBucket)>=0)sizeBucket=inp.sizeBucket;
  else if(typeof inp.size==='number'&&Number.isFinite(inp.size)&&inp.size>=0)sizeBucket=diagSizeBucket(Math.floor(inp.size));
  let offset=null;
  if(Number.isInteger(inp.offset)&&inp.offset>=0&&inp.offset<=100000000)offset=inp.offset;
  diagTrailPush(stage==='PARSE_EVENT'||stage==='PARSE_FIELD'?'PARSE':site==='WS_MESSAGE'?'WS_MESSAGE':site==='LOCAL_STORAGE'?'STORAGE_LOAD':site==='API_FETCH'?'API_RESPONSE':'RENDER');
  const now=Date.now();
  const key=code+'|'+site+'|'+reason+'|'+siteId;
  const agg=s.agg[key];
  if(agg&&now-agg.win<60000){agg.count=Math.min(9999,agg.count+1);agg.rec.count=agg.count;if(offset!==null)agg.rec.offset=offset;s.stats.agg++;return;}
  if(agg){diagFlushAgg(key);delete s.agg[key];}
  const rec={code:code,site:site,stage:stage,reason:reason,siteId:siteId,count:1,ts:now};
  if(sizeBucket)rec.sizeBucket=sizeBucket;
  if(offset!==null)rec.offset=offset;
  if(Object.keys(s.agg).length<32)s.agg[key]={win:now,count:1,rec:rec};
  s.buf=s.buf.filter(function(r){return now-r.ts<=900000;});
  s.buf.push(rec);
  if(s.buf.length>10)s.buf.splice(0,s.buf.length-10);
  if(now<s.modeUntil)diagTrySend(rec,false);
 }catch(_){try{diagState().disabled=true;}catch(__){}}
}
function diagFlushAgg(key){
 const s=diagState();const agg=s.agg[key];if(!agg)return;
 if(Date.now()<s.modeUntil){if(diagTrySend(agg.rec,false)){const i=s.buf.indexOf(agg.rec);if(i>=0)s.buf.splice(i,1);}}
}
function diagTrySend(rec,manual){
 const s=diagState();
 if(s.disabled)return false;
 const now=Date.now();
 s.rate.min=s.rate.min.filter(function(t){return now-t<60000;});
 s.rate.hour=s.rate.hour.filter(function(t){return now-t<3600000;});
 if(now-s.rate.last<1000||s.rate.min.length>=10||s.rate.hour.length>=60){s.stats.rate++;return false;}
 if(typeof ws==='undefined'||!ws||ws.readyState!==1||ws.bufferedAmount>0){s.stats.wsdrop++;return false;}
 const payload={type:'client_diag',v:1,code:rec.code,site:rec.site,stage:rec.stage,reason:rec.reason,siteId:rec.siteId};
 if(rec.sizeBucket)payload.sizeBucket=rec.sizeBucket;
 if(Number.isInteger(rec.offset))payload.offset=rec.offset;
 if(rec.count>1)payload.count=Math.min(9999,rec.count);
 const tr=s.trail.slice(-8);if(tr.length)payload.trail=tr;
 payload.build=SPA_VERSION;payload.manual=!!manual;payload.seq=++s.seq;
 let text=null;
 try{text=JSON.stringify(payload);}catch(_){s.disabled=true;return false;}
 if(text.length>512){delete payload.offset;try{text=JSON.stringify(payload);}catch(_){s.disabled=true;return false;}}
 if(text.length>512){s.stats.invalid++;return false;}
 s.rate.last=now;s.rate.min.push(now);s.rate.hour.push(now);
 try{ws.send(text);}catch(_){s.failStreak++;if(s.failStreak>=3)s.disabled=true;return false;}
 s.failStreak=0;s.stats.sent++;s.pending[payload.seq]=rec;
 return true;
}
function diagOnEvent(j){
 try{
  const s=diagState();
  if(j.event==='client_diag.ack'){
   const rec=(typeof j.seq==='number')?s.pending[j.seq]:null;
   if(typeof j.seq==='number')delete s.pending[j.seq];
   if(!rec)return;
   if(j.stored===true){const i=s.buf.indexOf(rec);if(i>=0)s.buf.splice(i,1);s.stats.acked++;}
   else if(j.why==='schema'){const i2=s.buf.indexOf(rec);if(i2>=0)s.buf.splice(i2,1);s.stats.invalid++;}
   diagRenderLocal();
   return;
  }
  if(j.event==='client_diag.stored'){s.remote=j;diagRenderStored();return;}
  if(j.event==='client_diag.cleared'){if(j.remaining===0){s.remote=null;diagRenderStored();diagRequestStored();}return;}
  if(j.event==='client_diag.mode'){
   if(j.active===true){const sec=(typeof j.expires_in==='number'&&j.expires_in>0)?Math.min(j.expires_in,600):600;s.modeUntil=Date.now()+sec*1000;}
   else s.modeUntil=0;
   diagModeUi();
   return;
  }
 }catch(_){}
}
function diagModeUi(){
 const s=diagState();
 const bar=document.getElementById('diagmode'),left=document.getElementById('diagmodeleft');
 if(s.modeTimer){clearInterval(s.modeTimer);s.modeTimer=null;}
 if(Date.now()<s.modeUntil){
  if(bar)bar.style.display='';
  const tick=function(){const rem=Math.max(0,Math.round((s.modeUntil-Date.now())/1000));if(left)left.textContent=Math.floor(rem/60)+':'+('0'+(rem%60)).slice(-2);if(rem<=0){s.modeUntil=0;diagModeUi();}};
  tick();s.modeTimer=setInterval(tick,1000);
 }else{
  if(bar)bar.style.display='none';
 }
 const btn=document.getElementById('diag_inv_btn');
 if(btn)btn.textContent=(Date.now()<s.modeUntil)?'調査モード（有効中）':'調査モード開始（10分）';
}
function startDiagInvestigation(){
 const s=diagState();if(s.disabled)return;
 if(Date.now()<s.modeUntil)return;
 if(typeof ws==='undefined'||!ws||ws.readyState!==1)return;
 try{ws.send(JSON.stringify({type:'client_diag_mode',action:'start'}));}catch(_){}
}
function stopDiagInvestigation(){
 const s=diagState();const was=s.modeUntil>0;s.modeUntil=0;diagModeUi();
 if(was){try{if(typeof ws!=='undefined'&&ws&&ws.readyState===1)ws.send(JSON.stringify({type:'client_diag_mode',action:'stop'}));}catch(_){}}
}
function diagOnWsDown(){const s=diagState();if(s.modeUntil){s.modeUntil=0;diagModeUi();}}
document.addEventListener('visibilitychange',function(){try{if(document.hidden)stopDiagInvestigation();}catch(_){}});
window.addEventListener('pagehide',function(){try{stopDiagInvestigation();}catch(_){}});
function diagTimeStr(ts){try{return new Date(ts).toLocaleTimeString('ja-JP',{hour12:false});}catch(_){return '';}}
function diagRenderLocal(){
 const el=document.getElementById('diag_local');if(!el)return;
 const s=diagState();const now=Date.now();
 s.buf=s.buf.filter(function(r){return now-r.ts<=900000;});
 if(!s.buf.length){el.innerHTML='<div class="diagitem">（なし）</div>';}
 else el.innerHTML=s.buf.map(function(r,i){return '<label class="diagitem"><input type="checkbox" class="diagpick" value="'+i+'" checked><span>'+esc(diagTimeStr(r.ts))+' '+esc(r.code)+' '+esc(r.site)+' '+esc(r.reason)+' '+esc(r.siteId)+(r.count>1?' ×'+r.count:'')+'</span></label>';}).join('');
 const st=document.getElementById('diag_stats');
 if(st){const c=s.stats;st.textContent='送信 '+c.sent+' / 保存確認 '+c.acked+' / 集約 '+c.agg+' / 抑止（形式 '+c.invalid+'・頻度 '+c.rate+'・未接続 '+c.wsdrop+'）'+(s.disabled?' / 診断は停止中':'');}
}
function diagRenderStored(){
 const el=document.getElementById('diag_remote');if(!el)return;
 const s=diagState();const j=s.remote;
 if(!j){el.innerHTML='<div class="diagitem">（未取得）</div>';return;}
 const items=Array.isArray(j.items)?j.items:[];
 const head='保存 '+String(j.count||0)+' 件';
 if(!items.length){el.innerHTML='<div class="diagitem">'+esc(head)+'（なし）</div>';return;}
 el.innerHTML='<div class="diagitem">'+esc(head)+'</div>'+items.map(function(r){
  const t=(typeof r.t==='number')?diagTimeStr(r.t*1000):'';
  return '<div class="diagitem"><span>'+esc(t)+' '+esc(String(r.code||''))+' '+esc(String(r.site||''))+' '+esc(String(r.reason||''))+' '+esc(String(r.siteId||''))+((typeof r.count==='number'&&r.count>1)?' ×'+r.count:'')+'</span></div>';
 }).join('');
}
function openDiag(){document.getElementById('diag').style.display='block';document.getElementById('diagbackdrop').style.display='block';diagRenderLocal();diagRenderStored();diagRequestStored();}
function closeDiag(){document.getElementById('diag').style.display='none';document.getElementById('diagbackdrop').style.display='none';}
function diagSendSelected(){
 const s=diagState();
 const picks=Array.prototype.slice.call(document.querySelectorAll('.diagpick')).filter(function(c){return c.checked;}).map(function(c){return parseInt(c.value,10);});
 const recs=s.buf.filter(function(_,i){return picks.indexOf(i)>=0;});
 recs.forEach(function(r){diagTrySend(r,true);});
 diagRenderLocal();
}
function diagClearLocal(){const s=diagState();s.buf=[];s.agg={};diagRenderLocal();}
function diagRequestStored(){try{if(typeof ws!=='undefined'&&ws&&ws.readyState===1)ws.send(JSON.stringify({type:'client_diag_list'}));}catch(_){}}
function diagClearRemote(){try{if(typeof ws!=='undefined'&&ws&&ws.readyState===1)ws.send(JSON.stringify({type:'client_diag_clear'}));}catch(_){}}
/* clientDiagModule:end */
if(window.__magiHeadInitError){clog('head init init-error'+errReason({error:String(window.__magiHeadInitError).slice(0,200),error_code:'head_init'}));delete window.__magiHeadInitError;} /* jsHeadInitReason jsHeadInitErrReason */ if(window.__magiFontCssError){clog('font css load load-error'+errReason({error:String(window.__magiFontCssError).slice(0,200),error_code:'font_css_load'}));delete window.__magiFontCssError;} /* jsFontCssFlush: head-stashed font error must reach console */
window.addEventListener('error',ev=>{try{clog('window global-error'+errReason(ev&&ev.error?ev.error:(ev&&typeof ev.message==='string'?ev.message:null)));}catch(_){}}); /* jsGlobalErrorReason */
window.addEventListener('unhandledrejection',ev=>{try{clog('unhandled promise-rejection'+errReason(ev?ev.reason:null));}catch(_){}}); /* jsGlobalErrorReason */ window.addEventListener('error',ev=>{try{const t=ev&&ev.target;if(t&&(t.tagName==='IMG'||t.tagName==='VIDEO'||t.tagName==='AUDIO')){const src=typeof t.currentSrc==='string'&&t.currentSrc?t.currentSrc:(typeof t.src==='string'?t.src:'');const mm=/[?&]api=([a-z_]+)/.exec(src);clog('media load failed '+t.tagName.toLowerCase()+(mm?' api='+mm[1]:'')+errReason({error:'メディア読込失敗',error_code:'media_load'}));}}catch(_){}},true); /* jsMediaLoadReason jsMediaLoadReason: broken image/video/audio must leave reason */
function encU(v){try{return encodeURIComponent(typeof v==='string'?v:'');}catch(e){try{if(!window.__magiEncUErrSeen){window.__magiEncUErrSeen=1;clog('encU fallback (lone surrogate replaced)'+errReason(e));}}catch(_){} /* jsEncUReason */ return encodeURIComponent(String(v).replace(/[\uD800-\uDFFF]/g,'\uFFFD'));} /* jsEncUGuard: lone surrogate must not throw URIError */} /* jsEncUGuard */
function connectWS(){
 const proto=location.protocol==='https:'?'wss:':'ws:';
 try{ws=new WebSocket(proto+'//'+location.host+'/ws');} /* jsWsCloseReason: ctor throw must not kill reconnect */
 catch(e){clog('ws connect connect-error'+errReason(e));setTimeout(connectWS,wsRetry);wsRetry=Math.min(wsRetry*2,30000);return;} /* jsWsCloseReason */
 ws.onopen=()=>{wsRetry=1000;};
 ws.onmessage=ev=>{let j;try{if(!ev||typeof ev.data!=='string'){clog('ws frame type-non-string dropped'+errReason({error:'WebSocketフレームが文字列ではありません',error_code:'validation'}));reportDiagnostic({code:'WS_FRAME_INVALID',site:'WS_MESSAGE',stage:'FRAME_CHECK',reason:'NON_STRING_FRAME',siteId:'WS_PARSE_01'});return;} /* jsWsFrameReason */ /* jsWsDataGuard: binary/object frame must not coerce */j=JSON.parse(ev.data);}catch(e){clog('ws message parse parse-error'+errReason(e)+dataHead(ev&&ev.data));reportDiagnostic({code:'JSON_PARSE_FAILED',site:'WS_MESSAGE',stage:'PARSE_EVENT',reason:(e&&e.name==='SyntaxError')?'SYNTAX_ERROR':'UNKNOWN',siteId:'WS_PARSE_01',size:(ev&&typeof ev.data==='string')?ev.data.length:0,offset:diagOffsetFromError(e)});return;} /* jsWsParseReason: dropped frame must leave a reason */if(!j||typeof j!=='object'){clog('ws frame type-non-object dropped'+errReason({error:'WebSocketフレームがオブジェクトではありません',error_code:'validation'}));reportDiagnostic({code:'WS_FRAME_INVALID',site:'WS_MESSAGE',stage:'FRAME_CHECK',reason:'NON_OBJECT_FRAME',siteId:'WS_PARSE_01'});return;} /* jsWsFrameReason */
  if(j.event==='webui.reload'){clog('webui.reload '+(typeof j.spa_version==='string'?j.spa_version:'')); /* jsWsLogTypeSafe: object fields must not log [object Object] */requestReload();return;}
  if(typeof j.event==='string'&&j.event.indexOf('client_diag.')===0){diagOnEvent(j);return;} /* clientDiagDispatch: diag responses are consumed by the diag module only; never rendered as console lines */
  if(j.event==='inbox.health'){ /* jsInboxHealth: executor health transitions are shown in the console with their reason (failures must never be silent); wording stays generic, no persona names */
   const hs=(typeof j.state==='string'&&/^(ready|unknown|unavailable|recovering)$/.test(j.state))?j.state:'';
   const hp=(typeof j.prev==='string'&&/^(ready|unknown|unavailable|recovering)$/.test(j.prev))?j.prev:'';
   const hr=(typeof j.reason==='string'&&/^[a-z0-9_]{1,64}$/.test(j.reason))?j.reason:'';
   const phrases={freshness_expired:'no fresh response',diagnosis_timeout:'no valid response within the diagnosis window',response_resumed:'responses resumed',recovered:'recovered',recovery_interrupted:'recovery interrupted',channel_stopped:'channel stopped',initial:'initial state'};
   if(hs)clog('inbox.health '+(hp?hp+'->':'')+hs+(hr?' '+(phrases[hr]||hr):''));
   return;}
  if(j.event==='inbox.updated'){loadChat();loadProjects();return;} /* jsInboxUpdated: an instruction-channel result was reflected; refresh the chat and the project list */
  if(checkSpaVersion(j.spa_version))return;
  if(j.event==='worker.state'){renderWorkers(j.workers||[]);
   const sig=(Array.isArray(j.workers)?j.workers:[]).filter(w=>w&&typeof w==='object'&&Number.isInteger(w.no)).map(w=>w.no+':'+(typeof w.state==='string'?w.state:'')+(typeof w.viewpoint==='string'&&w.viewpoint?'/'+w.viewpoint:'')).join(' '); /* jsWorkersSigTypeSafe: object fields must not poison change detection */
   if(sig!==consoleSig){consoleSig=sig;clog('workers '+sig);}}
  else if(typeof j.event==='string'&&j.event.indexOf('task.')===0){ /* jsWsEventTypeSafe: numeric/object event must not crash handler */
   const tk=(j.task&&typeof j.task==='object'&&!Array.isArray(j.task))?j.task:{}; /* taskFailedReasonConsole: daemon sends {event,task:{error,finish_kind,...}}; reading top-level task_id/worker dropped id and reason, console showed bare 'task.failed' */
   const tid=Number.isInteger(tk.id)?tk.id:(Number.isInteger(j.task_id)?j.task_id:null);
   const wk=(typeof tk.worker==='string'&&tk.worker)?tk.worker.slice(0,32):(Number.isInteger(j.worker)?String(j.worker):'');
   let line=j.event+(tid!==null?' #'+tid:'')+(wk?' '+wk:'');
   const kind=(typeof tk.finish_kind==='string'&&tk.finish_kind)?tk.finish_kind.slice(0,64):'';
   const errRaw=(typeof tk.error==='string'&&tk.error)?tk.error:((typeof tk.last_error==='string'&&tk.last_error)?tk.last_error:'');
   if(j.event==='task.failed'||j.event==='task.retry'||errRaw){ /* jsWsTaskErrorReason: error on done/cancelled must not be dropped */
    const err=errRaw.replace(/\s+/g,' ').trim().slice(0,500);
    if(kind)line+=' ['+kind+']';
    if(Number.isInteger(tk.attempts)&&Number.isInteger(tk.max_attempts))line+=' attempt '+tk.attempts+'/'+tk.max_attempts;
    line+=': '+(err||'理由不明（error欄なし）');
    if(j.event==='task.retry'&&typeof tk.next_retry_at==='string'&&tk.next_retry_at)line+=' (next retry '+tk.next_retry_at.slice(0,32)+')';
   }
   if(j.event==='task.failed')telopNoteFailure(tid); /* telopTicker */
   clog(line); /* jsWsLogTypeSafe */queueLoadStatus();loadChat();if(document.getElementById('vibemode')?.style.display!=='none')loadVibe();}
  else if(typeof j.event==='string'&&j.event.indexOf('rate_limit.')===0){ /* jsWsEventTypeSafe */
   const _r=(j.rate_limit&&typeof j.rate_limit==='object')?j.rate_limit:{}; /* jsRateReason: safe-stop/resume without numbers is undebuggable */
   clog(j.event+(j.safe_stop===true?' safe_stop':j.safe_stop===false?' resumed':'')
    +(typeof _r.credits_balance==='number'&&Number.isFinite(_r.credits_balance)?' credits='+_r.credits_balance:'')
    +(typeof _r.remaining_percent==='number'&&Number.isFinite(_r.remaining_percent)?' remaining='+_r.remaining_percent+'%':''));
   if(j.rate_limit)renderQuota(j.rate_limit);telopFromRateEvent(j);queueLoadStatus();}}; /* telopTicker */
 ws.onclose=ev=>{diagOnWsDown();clog('ws connection-closed'+(ev&&Number.isInteger(ev.code)?' code='+ev.code:'')+(ev&&typeof ev.reason==='string'&&ev.reason?': '+ev.reason.replace(/[\r\n]+/g,' ').slice(0,200):'')); /* jsWsCloseReason */
  setTimeout(connectWS,wsRetry);wsRetry=Math.min(wsRetry*2,30000);};
 ws.onerror=ev=>{clog('ws socket-error'+(ev&&typeof ev.type==='string'?' type='+ev.type:'')+(ev&&typeof ev.message==='string'&&ev.message?': '+ev.message.replace(/[\r\n]+/g,' ').slice(0,200):'（詳細はoncloseのcode/reason参照）'));try{ws.close();}catch(e){clog('ws close close-error'+errReason(e));}}; /* jsWsErrorReason */ /* jsWsCloseReason */
}
function queueLoadStatus(){if(statusLoading){statusAgain=true;return;}
 statusLoading=true;loadStatus().finally(()=>{statusLoading=false;if(statusAgain){statusAgain=false;queueLoadStatus();}});}
let localWorkerDot=null; /* jsLocalWorkerDot: worker.state broadcasts carry only the Codex workers; the local dot arrives via status and must survive WS re-renders */
function renderWorkers(workers){
 if(!Array.isArray(workers))workers=[];
 const list=workers.filter(w=>w&&typeof w==='object');
 const li=list.findIndex(w=>w.kind==='local');
 if(li>=0){localWorkerDot=list[li];list.splice(li,1);}
 if(localWorkerDot)list.push(localWorkerDot);
 document.getElementById('workers').innerHTML=list.map(w=>{
  const st=['running','down','idle'].includes(w.state)?w.state:'idle'; /* jsWorkerDotTypeSafe */
  if(w.kind==='local'){
   const llabel=st==='running'?'ローカル 実行中':(st==='down'?'ローカル エラー'+errReason({error:'ローカルワーカーに接続できません',error_code:'worker_down'}):'ローカル 待機中'); /* jsLocalWorkerDot: hover must say this dot is the local worker; status colors stay shared with the Codex dots, only the base differs */
   return '<span class="wdot local '+st+'" title="'+esc(llabel)+'">1</span>';
  }
  const label=w.state==='running'?(typeof w.viewpoint==='string'&&w.viewpoint?w.viewpoint:'実行中'):(w.state==='down'?'エラー'+errReason({error:'理由不明（worker状態のみ）',error_code:'worker_down'}):'待機中') /* jsWorkerDownReason */; /* jsWorkerDotTypeSafe: object viewpoint/state/no must not render [object Object] */
  return '<span class="wdot '+esc(st)+'" title="'+esc(label)+'">'+esc(Number.isInteger(w.no)?w.no:'')+'</span>'; /* jsWorkerDotTypeSafe */}).join('');
}

function quotaNum(v){return (typeof v==='number'&&Number.isFinite(v))?v
 :(typeof v==='string'&&/^-?[0-9]+(\.[0-9]+)?([eE][+-]?[0-9]+)?$/.test(v.trim())&&Number.isFinite(Number(v))?Number(v):null);} /* jsQuotaNumStrict: Number('0x64')/Number('0b101') corrupt strings must not read as percents */
function renderQuota(r){
 const qel=document.getElementById('quota');if(!qel){clog('quota render no-elem blocked'+errReason({error:'残量表示欄がありません',error_code:'validation'}));return;} /* jsQuotaElemReason */
 const remIn=r?quotaNum(r.remaining_percent):null;
 if(remIn===null){qel.innerHTML='';qel.style.opacity='';qel.title='';if(!window.__magiQuotaMissing){window.__magiQuotaMissing=1;clog('quota render no-value blocked'+errReason({error:'残量値がありません',error_code:'validation'}));}return;}window.__magiQuotaMissing=0; /* jsQuotaValueReason */
 const remRaw=Math.round(remIn*10)/10;
 const rem=Math.min(100,Math.max(0,remRaw));
 const creditsIn=quotaNum(r.credits_balance);
 const credits=(creditsIn===null||creditsIn<0||creditsIn>1e12)?'-':creditsIn.toLocaleString('ja-JP'); /* quotaCreditsCapStrict */ /* quotaCreditsNonNegative: negative balance is corrupt, not a display value */
 const heartsIn=quotaNum(r.reset_credits_available);
 const hearts=(heartsIn===null||heartsIn<0||heartsIn>1e6)?'':'<span class="heart">❤</span>×'+esc(Math.floor(heartsIn)); /* quotaHeartsCapStrict */
 // Stale: older than 15min, missing/invalid epoch, or implausibly in
 // the future (clock/file corruption must not look fresh forever).
 const ce=quotaNum(r.checked_epoch),now=Date.now()/1000;
 const stale=ce===null||ce<=0||ce>now+300||now-ce>900;
 qel.style.opacity=stale?'0.45':'';
 const used=quotaNum(r.used_percent);
 qel.title='ChatGPT 残量 使用'+(used===null||used<0||used>100?'-':used)+'%' /* quotaUsedRangeSafe: out-of-range used% must not show in title */
  +(typeof r.checked_at==='string'&&r.checked_at?' 更新 '+r.checked_at:'')
  +(typeof r.resets_at==='string'&&r.resets_at?' リセット '+r.resets_at:'')
  +(stale?' (古い値)':'');
 qel.innerHTML=
  '<span>残り'+rem+'%</span>'+
  '<span class="bar"><i style="width:'+rem.toFixed(1)+'%"></i></span>'+
  '<span>'+credits+'</span>'+
  (hearts?'<span>'+hearts+'</span>':'');
}
function renderClaudeQuota(c){
 const el=document.getElementById('claudequota');if(!el){clog('claude quota render no-elem blocked'+errReason({error:'残量表示欄がありません',error_code:'validation'}));return;} /* jsQuotaElemReason */
 const used=c?quotaNum(c.used_percent):null;
 if(used===null){el.innerHTML='';el.style.opacity='';el.title='';if(!window.__magiClaudeQuotaMissing){window.__magiClaudeQuotaMissing=1;clog('claude quota render no-value blocked'+errReason({error:'残量値がありません',error_code:'validation'}));}return;}window.__magiClaudeQuotaMissing=0; /* jsQuotaValueReason */
 const remRaw=Math.round((100-used)*10)/10;
 const rem=Math.min(100,Math.max(0,remRaw));
 const upd=(typeof c.updated_at==='string'&&c.updated_at)?Date.parse(c.updated_at.replace(' ','T')):NaN;
 const now=Date.now();
 const stale=!Number.isFinite(upd)||upd>now+300000||now-upd>900000;
 el.style.opacity=stale?'0.45':'';
 el.title='Muse 残量'+(typeof c.updated_at==='string'&&c.updated_at?' 更新 '+c.updated_at:'')+(stale?' (古い値)':'');
 el.innerHTML='<span>残り'+rem+'%</span>'+
  '<span class="bar"><i style="width:'+rem.toFixed(1)+'%'+'"></i></span>';
}
function groupRunning(running){
 const groups=new Map();
 for(const t of running){const k=(t&&typeof t.group==='string')?t.group:''; /* jsKeyTypeSafe: object group/name must not collide as [object Object] key */ if(!groups.has(k))groups.set(k,[]); groups.get(k).push(t);}
 let html='';
 for(const [label,ts] of groups){
  const items='<ul>'+ts.filter(t=>t&&Number.isInteger(t.id)).map(t=>'<li>#'+t.id+' '+esc(typeof t.worker==='string'?t.worker:'')+' '+esc(typeof t.p==='string'?t.p:'')+'</li>').join('')+'</ul>'; /* jsRunningWorkerTypeSafe: object worker/topic must not render [object Object] */
  html+= ts.length>=2 ? '<div class="tgroup"><div class="glabel">'+esc(label)+'（'+ts.length+'件）</div>'+items+'</div>' : items;
 }
 return html;
}
let currentProjectId=undefined;
let transTargetLang='auto';
try{const _tl=lsGet('magiTranslateTargetLang');if(_tl==='ja'||_tl==='ko'||_tl==='en')transTargetLang=_tl;}catch(e){try{clog('translate target lang load storage-error'+errReason(e));}catch(_){}} /* jsInitialLoadReason */
function transLangChange(){const s=document.getElementById('translang');const v=s&&typeof s.value==='string'?s.value:'';transTargetLang=(v==='ja'||v==='ko'||v==='en')?v:'auto';try{lsSet('magiTranslateTargetLang',transTargetLang);}catch(e){try{clog('translate target lang save storage-error'+errReason(e));}catch(_){}}} /* jsSettingsPersistReason */
function updateTransLang(){const s=document.getElementById('translang');if(!s)return;const on=(Array.isArray(projectRows)?projectRows:[]).some(r=>r&&typeof r==='object'&&r.kind==='translate'&&r.id===currentProjectId);s.style.display=on?'':'none';if(on&&s.value!==transTargetLang)s.value=transTargetLang;}
let projTreeOpen={priority:true,other:true},projFold={};
try{const _plain=v=>(v&&typeof v==='object'&&!Array.isArray(v))?v:null;
 const _load=k=>{try{return JSON.parse(lsGet(k)||'null');}catch(_e){reportDiagnostic({code:'STORAGE_PARSE_FAILED',site:'LOCAL_STORAGE',stage:'LOAD',reason:(_e&&_e.name==='SyntaxError')?'SYNTAX_ERROR':'UNKNOWN',siteId:'LS_TREE_01'});if(_e&&_e.name==='SyntaxError'){try{lsDropCorrupt(k);}catch(_){} try{clog('project tree load load-error'+errReason({error:'key='+k+': '+(typeof _e.message==='string'?_e.message.slice(0,120):'parse error'),error_code:'storage_parse'}));}catch(_){}}else{try{clog('project tree load load-error'+errReason(_e));}catch(_){}} return null;}}; /* jsTreeStorageHeal: per-key parse so one corrupt value cannot drop the other, and the corrupt key is dropped once */
 const _t=_plain(_load('magiProjTreeOpen'));
 if(_t)projTreeOpen={priority:typeof _t.priority==='boolean'?_t.priority:true,other:typeof _t.other==='boolean'?_t.other:true};
 const _f=_plain(_load('magiProjFold'));
 if(_f){projFold={};let _n=0;for(const _k in _f){if(_n>=500)break; /* jsProjFoldSafe: cap stored keys, never assign prototype-polluting names */
  if(_k==='__proto__'||_k==='constructor'||_k==='prototype')continue;
  if(typeof _f[_k]==='boolean'){projFold[_k]=_f[_k];_n++;}}}}catch(e){try{clog('project tree load load-error'+errReason(e));}catch(_){}} /* jsMiscSilentReason */
function saveProjTree(){try{lsSet('magiProjTreeOpen',JSON.stringify(projTreeOpen));
 lsSet('magiProjFold',JSON.stringify(projFold));}catch(e){try{clog('project tree save save-error'+errReason(e));}catch(_){}}} /* jsTreeChatSaveReason */
function toggleProjTree(k){if(k!=='priority'&&k!=='other'){clog('project tree toggle invalid blocked'+errReason({error:'ツリー指定が不正です',error_code:'validation'}));return;} /* jsProjTreeGuardReason jsProjTreePinGuard: __proto__/tampered key must not pollute tree state */if(!projTreeOpen||typeof projTreeOpen!=='object'||Array.isArray(projTreeOpen))projTreeOpen={priority:true,other:true};projTreeOpen[k]=!projTreeOpen[k];saveProjTree();loadProjects();}
function toggleProjFold(pid){if(!Number.isInteger(pid)||pid<0){clog('project fold invalid blocked'+errReason({error:'プロジェクト指定が不正です',error_code:'validation'}));return;} /* jsProjTreeGuardReason jsProjTreePinGuard */if(!projFold||typeof projFold!=='object'||Array.isArray(projFold))projFold={};projFold[pid]=!projChatsOpen(pid);saveProjTree();loadProjects();}
function projChatsOpen(pid){if(!Number.isInteger(pid)||pid<0){clog('project chats invalid blocked'+errReason({error:'プロジェクト指定が不正です',error_code:'validation'}));return false;} /* jsProjChatsGuardReason jsProjTreePinGuard */if(projFold&&typeof projFold==='object'&&Object.prototype.hasOwnProperty.call(projFold,pid))return projFold[pid]===true;return (currentProjectId??0)===pid;}
let projectBusy=false; // projectBusy: add/delete/pin double-submit guard
async function pinProject(id,pinned){if(projectBusy||!Number.isInteger(id)||id<=0||typeof pinned!=='boolean'){clog('project pin '+(projectBusy?'busy':'invalid')+' blocked'+errReason({error:projectBusy?'プロジェクト処理中です':'プロジェクト指定が不正です',error_code:projectBusy?'busy':'validation'}));return;} /* jsProjectGuardReason */ /* jsProjTreePinGuard: 'false' string must not pin */ /* jsOpenProjectChatSafe */projectBusy=true;try{const j=await api('project_pin',{method:'POST',body:JSON.stringify({id,pinned})});
 renderProjects(j);clog('project '+(pinned?'pinned':'unpinned')+' '+id);}catch(e){clog('project pin request-error'+errReason(e));}finally{projectBusy=false;}}
async function copyProject(id){if(projectBusy||!Number.isInteger(id)||id<=0){clog('project copy '+(projectBusy?'busy':'invalid')+' blocked'+errReason({error:projectBusy?'プロジェクト処理中です':'プロジェクト指定が不正です',error_code:projectBusy?'busy':'validation'}));return;} /* jsProjectGuardReason */projectBusy=true;try{const j=await api('project_copy',{method:'POST',body:JSON.stringify({id})});if(!Number.isInteger(j.id)||j.id<=0)throw{error:'プロジェクトコピー応答不正（idなし）',error_code:'bad_response'}; /* jsBadResponseReason */renderProjects(j);clog('project copied '+j.id);}catch(e){clog('project copy request-error'+errReason(e));}finally{projectBusy=false;}}
function projChatsHtml(chats,pid){if(!Array.isArray(chats)||!chats.length||!projChatsOpen(pid))return ''; /* jsProjChatsArraySafe: non-array chats must not crash sidebar */
 return '<div class="projchats">'+chats.filter(c=>c&&typeof c==='object'&&Number.isInteger(c.id)).map(c=>'<button type="button" class="projchat" title="'+esc(typeof c.created_at==='string'?c.created_at:'')+' '+esc(typeof c.title==='string'?c.title:'') /* jsProjFieldTypeSafe: object title/date must not render [object Object] */ +'" onclick="openProjectChat('+pid+','+c.id+')">'
  +(['pending','discussing','integrating'].includes(c.state)?'<span class="run">●</span> ':'')+esc(typeof c.title==='string'&&c.title?c.title:'(無題)')+'</button>' /* jsProjFieldTypeSafe */).join('')+'</div>';}
function renderProjects(j){const rows=Array.isArray(j&&j.projects)?j.projects.filter(r=>r&&typeof r==='object'&&Number.isInteger(r.id)):[];projectRows=rows;
 if(currentProjectId===undefined)currentProjectId=Number.isInteger(j.current_project_id)&&j.current_project_id>0?j.current_project_id:null; /* jsProjectIdRespStrict: object current_project_id must not poison project state */
 if(currentProjectId!==null&&!rows.some(r=>r.id===currentProjectId))currentProjectId=null;
 const el=document.getElementById('projectlist');if(!el){clog('project list render no-elem blocked'+errReason({error:'プロジェクト一覧欄がありません',error_code:'validation'}));return;} /* jsProjectMentionElemReason */
 const menu=document.querySelector('#sidebar .menu');const keepScroll=menu?menu.scrollTop:0;
 const projRow=r=>{const isTr=r.kind==='translate';const preset=isTr||r.preset===true;const pinned=r.pinned===1||r.pinned===true; /* jsPinnedStrict: 'false' string must not pin */ /* jsPresetFlag: preset protections key off the server-sent flag, so no other preset kind name ships to clients */
  const invited=r.my_status==='invited';
  const accCls=r.accent==='ai'?' pa-ai':(r.accent==='enji'?' pa-enji'+(r.route==='codex'?' pa-route-open':''):''); /* personaAccent */
  const accDot=accCls?'<span class="pdot" aria-hidden="true"></span>':'';
  return '<div class="projrow'+accCls+'"><button type="button" class="projfold" aria-label="履歴を開閉" onclick="toggleProjFold('+r.id+')">'+(projChatsOpen(r.id)?'▾':'▸')+'</button><button type="button" class="proj'+(r.id===currentProjectId?' sel':'')+'" title="'+(isTr?'翻訳専用チャンネル':esc(typeof r.name==='string'?r.name:'')) /* jsProjFieldTypeSafe */ +'" onclick="'+(invited?'openMembers('+r.id+')':'selectProject('+r.id+')')+'">'+(isTr?'🌐 ':'')+accDot+esc(typeof r.name==='string'?r.name:'')+ /* jsProjFieldTypeSafe */(invited?' <span class="invitebadge">招待中</span>':'')+(countBadge(r.running)?' <span class="runbadge">●'+countBadge(r.running)+'</span>':'')+'</button>'
  +(preset?'':'<button type="button" class="projmember" title="メンバー（招待・退去）" aria-label="メンバー" onclick="openMembers('+r.id+')">👥</button>'+(invited?'':'<button type="button" class="projpin'+(pinned?' on':'')+'" title="'+(pinned?'優先表示を外す':'優先表示（ピン留め）')+'" aria-label="ピン留め" aria-pressed="'+(pinned?'true':'false')+'" onclick="pinProject('+r.id+','+(pinned?0:1)+')">'+(pinned?'★':'☆')+'</button>'+'<button type="button" class="projcopy" title="プロジェクトをコピー" aria-label="プロジェクトをコピー" onclick="copyProject('+r.id+')">⧉</button>'+(r.my_role==='owner'?'<button type="button" class="projrename" title="プロジェクト名を変更" aria-label="プロジェクト名を変更" onclick="renameProject('+r.id+')">✎</button>':'')+(r.my_role==='owner'?'<button type="button" class="projdel" title="プロジェクトを削除" aria-label="プロジェクトを削除" onclick="deleteProject('+r.id+')">×</button>':'')))
  +'</div>'+(invited?'':projChatsHtml(r.chats,r.id));};
 const presets=rows.filter(r=>r.kind==='translate'||r.preset===true),pinned=rows.filter(r=>(r.pinned===1||r.pinned===true)&&!(r.kind==='translate'||r.preset===true)),others=rows.filter(r=>!(r.pinned===1||r.pinned===true)&&!(r.kind==='translate'||r.preset===true)) /* jsPinnedStrict jsPresetFlag */;
 const cm=document.getElementById('chatmsg');
 if(cm)cm.placeholder=rows.some(r=>r.kind==='translate'&&r.id===currentProjectId)?'翻訳する文章を入力（日本語⇄英語、言語指定も可）':'';
 updateTransLang();
 el.innerHTML='<div class="projrow"><button type="button" class="projfold" aria-label="履歴を開閉" onclick="toggleProjFold(0)">'+(projChatsOpen(0)?'▾':'▸')+'</button><button type="button" class="proj'+(currentProjectId===null?' sel':'')+'" title="一時チャット" onclick="selectProject(0)"><span class="projicon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 7V4.2"/><circle cx="12" cy="2.8" r="1.3" fill="currentColor" stroke="none"/><rect x="5" y="7" width="14" height="12" rx="2"/><path d="M5 12H2.8M21.2 12H19"/><path d="M2.8 10v4M21.2 10v4"/><circle cx="9.3" cy="12" r="1.15" fill="currentColor" stroke="none"/><circle cx="14.7" cy="12" r="1.15" fill="currentColor" stroke="none"/><rect x="8.5" y="15.1" width="7" height="2.7" rx="0.6"/><path d="M10.8 15.1v2.7M13.2 15.1v2.7"/></svg></span>一時チャット'+(countBadge(j.temporary_running)?' <span class="runbadge">●'+countBadge(j.temporary_running)+'</span>':'')+'</button></div>'
  +projChatsHtml(j.temporary_chats,0)
  +presets.map(projRow).join('')
  +'<button type="button" class="treehead" onclick="toggleProjTree(\'priority\')">'+(projTreeOpen.priority?'▾':'▸')+' ★ 優先</button>'
  +(projTreeOpen.priority?pinned.map(projRow).join(''):'')
  +'<button type="button" class="treehead" onclick="toggleProjTree(\'other\')">'+(projTreeOpen.other?'▾':'▸')+' その他</button>'
  +(projTreeOpen.other?others.map(projRow).join(''):'');
 if(menu)menu.scrollTop=keepScroll;
 const cur=rows.find(r=>r.id===currentProjectId);
 document.body.classList.toggle('chatpa',!!(cur&&typeof cur.accent==='string'&&cur.accent!==''));
 document.body.classList.toggle('chatpa-ai',!!(cur&&cur.accent==='ai'));
 document.body.classList.toggle('chatpa-enji',!!(cur&&cur.accent==='enji'));
 document.body.classList.toggle('chatpa-route-open',!!(cur&&cur.accent==='enji'&&cur.route==='codex')); /* personaAccent */}
async function openProjectChat(pid,chatId){if(!Number.isInteger(pid)||pid<0||!Number.isInteger(chatId)||chatId<=0){clog('project chat open invalid blocked'+errReason({error:'プロジェクト／チャット指定が不正です',error_code:'validation'}));return;} /* jsOpenProjectChatSafe jsProjectOpenGuardReason: object ids must not select project or query DOM */
 if((currentProjectId??0)!==pid)await selectProject(pid);
 const t=document.getElementById('chatitem-'+chatId);
 if(t){t.scrollIntoView({behavior:'smooth',block:'center'});t.classList.add('flash');setTimeout(()=>t.classList.remove('flash'),1600);}}
let projectRows=[];
async function renameProject(id){if(projectBusy||!Number.isInteger(id)||id<=0){clog('project rename '+(projectBusy?'busy':'invalid')+' blocked'+errReason({error:projectBusy?'プロジェクト処理中です':'プロジェクト指定が不正です',error_code:projectBusy?'busy':'validation'}));return;} /* jsProjectGuardReason */const _pr=((Array.isArray(projectRows)?projectRows:[]).find(r=>r&&typeof r==='object'&&r.id===id)||{});const cur=typeof _pr.name==='string'?_pr.name:'';const name=(prompt('プロジェクト名',cur)||'').trim();if(!name||name===cur){clog('project rename '+(name?'unchanged':'empty-cancelled')+errReason({error:name?'プロジェクト名が同じです':'プロジェクト名が未入力です',error_code:name?'unchanged':'validation'}));return;}
 projectBusy=true;try{const j=await api('project_rename',{method:'POST',body:JSON.stringify({id,name})});renderProjects(j);clog('project renamed '+id+' '+name);}catch(e){clog('project rename request-error'+errReason(e));}finally{projectBusy=false;}}
async function deleteProject(id){if(projectBusy||!Number.isInteger(id)||id<=0){clog('project delete '+(projectBusy?'busy':'invalid')+' blocked'+errReason({error:projectBusy?'プロジェクト処理中です':'プロジェクト指定が不正です',error_code:projectBusy?'busy':'validation'}));return;} /* jsProjectGuardReason */ /* jsOpenProjectChatSafe */const _pn=((Array.isArray(projectRows)?projectRows:[]).find(r=>r&&typeof r==='object'&&r.id===id)||{}).name; /* jsFindNullRowSafe: null row must not crash project/schedule actions */const name=typeof _pn==='string'?_pn:''; /* jsMemberFieldTypeSafe */if(!confirm('プロジェクト「'+name+'」を削除しますか？チャットは一時チャットへ移ります。')){clog('project delete confirm-cancelled'+errReason({error:'確認でキャンセルされました',error_code:'cancelled'}));return;} /* jsConfirmCancel2Reason */
 projectBusy=true; // projectBusy
 try{const j=await api('project_delete',{method:'POST',body:JSON.stringify({id})});if(currentProjectId===id)currentProjectId=null;renderProjects(j);clog('project deleted '+name);await loadChat();await loadSettings();}catch(e){clog('project delete request-error'+errReason(e));}finally{projectBusy=false;}}
let memberProjectId=null;
function openMembers(id){if(!Number.isInteger(id)||id<=0){clog('members open invalid blocked'+errReason({error:'プロジェクト指定が不正です',error_code:'validation'}));return;} /* jsOpenProjectChatSafe jsMemberGuardReason */memberProjectId=id;renderMembers();
 document.getElementById('members').style.display='block';document.getElementById('memberbackdrop').style.display='block';}
function closeMembers(){memberProjectId=null;document.getElementById('members').style.display='none';document.getElementById('memberbackdrop').style.display='none';
 if(pendingReload){pendingReload=false;requestReload();}}
function renderMembers(){const r=(Array.isArray(projectRows)?projectRows:[]).find(x=>x&&typeof x==='object'&&x.id===memberProjectId); /* jsFindNullRowSafe */if(!r){clog('members not-found blocked'+errReason({error:'対象プロジェクトが見つかりません',error_code:'not_found'}));closeMembers();return;} /* jsMembersGuardReason */
 document.getElementById('member_title').textContent='👥 '+(typeof r.name==='string'?r.name:'')+' のメンバー'; /* jsMemberFieldTypeSafe: object name must not render [object Object] */
 const members=(Array.isArray(r.members)?r.members:[]).filter(m=>m&&typeof m==='object'); /* jsMembersElemSafe: null member must not crash member modal */
 document.getElementById('member_list').innerHTML=members.map(m=>{
  const stat=m.status==='invited'?'招待中':(m.role==='owner'?'オーナー':'メンバー');
  const canRemove=r.my_role==='owner'&&m.username!==CURRENT_USER&&!(m.role==='owner'&&m.status==='member');
  return '<div class="memberrow"><span class="mname">'+esc(typeof m.username==='string'?m.username:'')+ /* jsMemberFieldTypeSafe */(m.username===CURRENT_USER?'（自分）':'')+'</span><span class="mstat">'+stat+'</span>'
   +(canRemove?'<button type="button" data-u="'+esc(typeof m.username==='string'?m.username:'') /* jsMemberFieldTypeSafe */ +'" onclick="removeMember(this.dataset.u)">外す</button>':'')+'</div>';}).join('')||(clog('members no-items empty'+errReason({error:'メンバーはいません',error_code:'not_found'})),'<div class="memberrow">メンバーなし</div>'); /* jsMembersEmptyReason */
 const invited=r.my_status==='invited';
 document.getElementById('memberinvite').style.display=invited?'none':'flex';
 document.getElementById('member_actions').innerHTML=invited
  ?'<button type="button" onclick="acceptInvite()">招待を承認して参加</button> <button type="button" onclick="declineInvite()">辞退</button>'
  :'<button type="button" onclick="leaveProject()">このプロジェクトから退去</button>';}
let memberBusy=false; // memberBusy: invite/accept/leave/remove double-submit guard
async function memberApi(path,extra){if(memberBusy){clog('member action busy blocked'+errReason({error:'メンバー処理中です',error_code:'busy'}));return null;} /* jsMemberBusyGuardReason */memberBusy=true;
 try{const j=await api(path,{method:'POST',body:JSON.stringify(Object.assign({id:memberProjectId},extra||{}))});
  renderProjects(j);if(memberProjectId!==null)renderMembers();clog(path+' ok');return j;}
 catch(e){clog(path+' request-error'+errReason(e));alert('メンバー操作に失敗しました'+errReason(e));return null;} /* jsAlertReason */
 finally{memberBusy=false;}}
async function inviteMember(){const inp=document.getElementById('member_invite_name');const username=(inp.value||'').trim();if(!username){clog('member invite empty blocked'+errReason({error:'招待するアカウント名を入力してください',error_code:'validation'}));return;} /* jsInviteValidationReason */
 const j=await memberApi('project_invite',{username});if(j)inp.value='';}
async function acceptInvite(){const id=memberProjectId;const j=await memberApi('project_invite_accept');if(j&&id!==null)await selectProject(id);}
async function declineInvite(){const j=await memberApi('project_invite_decline');if(j)closeMembers();}
async function leaveProject(){const r=(Array.isArray(projectRows)?projectRows:[]).find(x=>x&&typeof x==='object'&&x.id===memberProjectId); /* jsFindNullRowSafe */
 if(!confirm('プロジェクト「'+(r&&typeof r.name==='string'?r.name:'')+'」から退去しますか？')){clog('project leave confirm-cancelled'+errReason({error:'確認でキャンセルされました',error_code:'cancelled'}));return;} /* jsConfirmCancelReason */ /* jsProjectIdRespStrict: object name must not render [object Object] */
 const wasCurrent=currentProjectId===memberProjectId;
 const j=await memberApi('project_leave');if(j){closeMembers();if(wasCurrent){currentProjectId=null;await loadChat();await loadSettings();}}}
async function removeMember(username){if(typeof username!=='string'||!username){clog('member remove invalid blocked'+errReason({error:'メンバー指定が不正です',error_code:'validation'}));return;} /* jsProjectIdRespStrict jsMemberGuardReason */if(!confirm(username+' をメンバーから外しますか？')){clog('member remove confirm-cancelled'+errReason({error:'確認でキャンセルされました',error_code:'cancelled'}));return;} /* jsConfirmCancel2Reason */await memberApi('project_member_remove',{username});}
let projectsLoadSeq=0; // projectsLoadSeq: stale list must not overwrite newer state
async function loadProjects(){const seq=++projectsLoadSeq;try{const j=await api('projects');if(seq===projectsLoadSeq)renderProjects(j);}catch(e){clog('projects load request-error'+errReason(e));}} /* jsLoadFailReason */
async function addProject(){if(projectBusy){clog('project add busy blocked'+errReason({error:'プロジェクト追加中です',error_code:'busy'}));return;} /* jsBusyReason */const name=(prompt('プロジェクト名','')||'').trim();if(!name){clog('project add empty-cancelled'+errReason({error:'プロジェクト名が未入力です',error_code:'validation'}));return;} /* jsProjectAddEmptyReason */
 projectBusy=true; // projectBusy
 try{const j=await api('project_add',{method:'POST',body:JSON.stringify({name})});if(!Number.isInteger(j.id)||j.id<=0)throw{error:'プロジェクト追加応答不正（idなし）',error_code:'bad_response'} /* jsBadResponseReason */;currentProjectId=j.id; /* jsProjectIdRespStrict */renderProjects(j);clog('project '+name);await loadChat();await loadSettings();}catch(e){clog('project add request-error'+errReason(e));}finally{projectBusy=false;}}
let projectSelectSeq=0;
async function selectProject(id){if(!Number.isInteger(id)||id<0){clog('project select invalid blocked'+errReason({error:'プロジェクト指定が不正です',error_code:'validation'}));return;} /* jsSelectProjectRepoParamSafe jsProjectOpenGuardReason: object id must not reach API or poison current project */if(id===(currentProjectId??0)){if(panelMode()==='compact')setPanel('left',false);return;}
 const seq=++projectSelectSeq;
 try{const j=await api('project_select',{method:'POST',body:JSON.stringify({id})});if(seq!==projectSelectSeq)return;currentProjectId=id===0?null:id;renderProjects(j);
  const cur=(Array.isArray(j.projects)?j.projects:[]).find(r=>r&&typeof r==='object'&&r.id===currentProjectId);clog('project '+(cur&&typeof cur.name==='string'&&cur.name?cur.name:'一時チャット')); /* jsProjectSelectRespSafe: non-array projects / null row / object name must not crash or log [object Object] */if(panelMode()==='compact')setPanel('left',false);await loadChat();await loadSettings();}catch(e){clog('project select request-error'+errReason(e));}}
let mentionsSeq=0,mentionItems=[];

let schedSeq=0,schedRows=[],schedEditingId=0,schedBusy=false;
function openScheduler(){document.getElementById('scheduler').style.display='block';document.getElementById('schedulerbackdrop').style.display='block';schedFillProjects();schedWeekHtml();schedActionChange();schedRepeatChange();loadSchedules();}
function closeScheduler(){schedSeq++;document.getElementById('scheduler').style.display='none';document.getElementById('schedulerbackdrop').style.display='none';
 if(pendingReload){pendingReload=false;requestReload();}}
function schedWeekHtml(){const el=document.getElementById('sched_week');if(!el){clog('schedule week no-elem blocked'+errReason({error:'曜日欄がありません',error_code:'validation'}));return;} /* jsSchedElemGuardReason */if(el.dataset.done)return;el.dataset.done='1';
 el.innerHTML=['日','月','火','水','木','金','土'].map((d,i)=>'<label><input type="checkbox" class="sched_wd" value="'+i+'">'+d+'</label>').join('');}
function schedFillProjects(){const el=document.getElementById('sched_project');if(!el){clog('schedule projects no-elem blocked'+errReason({error:'プロジェクト欄がありません',error_code:'validation'}));return;} /* jsSchedElemGuardReason */const cur=el.value;
 el.innerHTML='<option value="0">一時チャット</option>'+(Array.isArray(projectRows)?projectRows:[]).filter(r=>r&&typeof r==='object'&&Number.isInteger(r.id)&&!(r.kind==='translate'||r.preset===true)&&r.my_status==='member').map(r=>'<option value="'+r.id+'">'+esc(typeof r.name==='string'?r.name:'')+'</option>').join(''); /* jsSchedProjElemSafe: null project must not crash scheduler */
 el.value=[...el.options].some(o=>o.value===cur)?cur:String(Number.isInteger(currentProjectId)&&currentProjectId>0?currentProjectId:0); /* jsProjectIdRespStrict */}
function schedActionChange(){const url=document.getElementById('sched_action').value==='url';
 document.getElementById('sched_prompt_wrap').style.display=url?'none':'flex';
 document.getElementById('sched_project_wrap').style.display=url?'none':'flex';
 for(const id of['sched_url_wrap','sched_method_wrap','sched_body_wrap'])document.getElementById(id).style.display=url?'flex':'none';}
function schedRepeatChange(){const t=document.getElementById('sched_repeat').value;
 document.getElementById('sched_datetime_wrap').style.display=(t==='once'||t==='interval')?'flex':'none';
 document.getElementById('sched_time_wrap').style.display=(t==='daily'||t==='weekly')?'flex':'none';
 document.getElementById('sched_interval_wrap').style.display=t==='interval'?'flex':'none';
 document.getElementById('sched_week_wrap').style.display=t==='weekly'?'block':'none';}
function schedFmt(epoch){if(!Number.isInteger(epoch)||epoch<=0||epoch>4102444800)return'—';const d=new Date(epoch*1000);if(isNaN(d))return'—'; /* schedFmtRangeSafe: huge epoch must not render NaN date */const p=n=>String(n).padStart(2,'0');
 return (d.getMonth()+1)+'/'+d.getDate()+'('+['日','月','火','水','木','金','土'][d.getDay()]+') '+p(d.getHours())+':'+p(d.getMinutes());}
function schedSummary(r){const t=r.repeat_type; /* schedSummaryRangeSafe: corrupt interval/time must not render raw */
 const tod=(typeof r.time_of_day==='string'&&/^([01][0-9]|2[0-3]):[0-5][0-9]$/.test(r.time_of_day))?r.time_of_day:'—';
 if(t==='daily')return'毎日 '+tod;
 if(t==='weekly')return'毎週 '+((typeof r.weekdays==='string'?r.weekdays:'').split(',') /* jsSchedWeekdayTypeSafe: object weekdays must not render [object Object] */.filter(x=>x!=='').map(x=>['日','月','火','水','木','金','土'][strictIntStr(x)]||'') /* jsSchedNumStrict: weekday '1.9'/'0x1' must not render as a weekday */.join('・'))+' '+tod;
 if(t==='interval')return (Number.isInteger(r.interval_minutes)&&r.interval_minutes>=5&&r.interval_minutes<=10080?r.interval_minutes:'—')+'分ごと';
 return'1回 '+schedFmt(r.run_at);}
async function loadSchedules(){const seq=++schedSeq;const el=document.getElementById('sched_list');
 try{const j=await api('schedules');if(seq!==schedSeq)return;
  schedRows=(Array.isArray(j.schedules)?j.schedules:[]).filter(r=>r&&typeof r==='object'&&Number.isInteger(r.id));
  /* jsSchedEnabledStrict: 'false' string must be stopped */el.innerHTML=schedRows.length?schedRows.map(r=>'<div class="schedrow'+((r.enabled===1||r.enabled===true)?'':' off')+'"><div class="schedmain">'
   +'<div class="schedname"><span class="schedbadge">'+(r.action==='url'?'URL':'AI')+'</span>'+esc(typeof r.name==='string'?r.name:'')+'</div>' /* jsSchedFieldTypeSafe: object fields must not render [object Object] */
   +'<div class="schedmeta">'+esc(schedSummary(r))+' ／ 次回 '+esc((r.enabled===1||r.enabled===true)?schedFmt(r.next_run_at):'停止中') /* jsSchedEnabledStrict */
   +(Number.isInteger(r.last_run_at)&&r.last_run_at>0?' ／ 前回 ' /* jsSchedLastRunStrict: 'false'/object last_run_at must not show */+esc(schedFmt(r.last_run_at))+' '+esc((typeof r.last_status==='string'&&r.last_status)?r.last_status:'状態不明'+errReason({error:'理由不明（last_status欄なし）',error_code:'unknown_state'})) /* jsSchedLastStatusReason */:'') /* jsSchedFieldTypeSafe */
   +'<br>'+esc(r.action==='url'?((typeof r.method==='string'?r.method:'')+' '+(typeof r.url==='string'?r.url:'')):(typeof r.prompt==='string'?r.prompt:'').slice(0,120))+'</div></div>' /* jsSchedFieldTypeSafe */
   +'<div class="schedacts"><button type="button" onclick="runSchedule('+r.id+')">今すぐ</button>'
   +'<button type="button" onclick="toggleSchedule('+r.id+')">'+((r.enabled===1||r.enabled===true)?'停止':'再開')+'</button>' /* jsSchedEnabledStrict */
   +'<button type="button" onclick="editSchedule('+r.id+')">編集</button>'
   +'<button type="button" onclick="deleteSchedule('+r.id+')">削除</button></div></div>').join('')
   :(clog('schedules no-items empty'+errReason({error:'スケジュールはありません',error_code:'not_found'})),'<div class="schedmeta">まだありません</div>'); /* jsSchedEmptyReason */
 }catch(e){clog('schedules load request-error'+errReason(e));if(seq===schedSeq&&!schedRows.length)el.innerHTML='<div class="schedmeta">取得失敗'+esc(errReason(e))+'</div>';}} /* jsLoadFailReason */
function schedPayload(extra){const action=document.getElementById('sched_action').value;
 return Object.assign({id:schedEditingId,name:document.getElementById('sched_name').value.trim(),action,
  prompt:document.getElementById('sched_prompt').value,url:document.getElementById('sched_url').value.trim(),
  method:document.getElementById('sched_method').value,body:document.getElementById('sched_body').value,
  repeat_type:document.getElementById('sched_repeat').value,
  run_at_local:document.getElementById('sched_datetime').value,
  time_of_day:document.getElementById('sched_time').value,
  weekdays:[...document.querySelectorAll('.sched_wd:checked')].map(x=>strictIntStr(x.value)).filter(x=>Number.isInteger(x)&&x>=0&&x<=6), /* jsSchedNumStrict */
  interval_minutes:strictDomNum('sched_interval')||0, /* jsSchedNumStrict */
  project_id:action==='url'?null:(strictIntStr(document.getElementById('sched_project').value)||null), /* jsSchedNumStrict: project '1.9' must not target project 1 */
  enabled:document.getElementById('sched_enabled').checked},extra||{});}
async function saveSchedule(){if(schedBusy){clog('schedule save busy blocked'+errReason({error:'スケジュール処理中です',error_code:'busy'}));return;} /* jsBusyReason */schedBusy=true;const msg=document.getElementById('sched_msg');
 try{await api('schedule_save',{method:'POST',body:JSON.stringify(schedPayload())});
  msg.textContent=schedEditingId?'保存しました':'追加しました';resetSchedForm();await loadSchedules();
 }catch(e){clog('schedule save request-error'+errReason(e));msg.textContent='スケジュール保存失敗'+errReason(e);}finally{schedBusy=false;}} /* jsSchedFailReason jsSchedErrTypeSafe: errReason is type-safe */
function resetSchedForm(){schedEditingId=0;document.getElementById('sched_save').textContent='追加';
 document.getElementById('sched_cancel').style.display='none';
 for(const id of['sched_name','sched_prompt','sched_url','sched_body','sched_datetime'])document.getElementById(id).value='';
 document.getElementById('sched_enabled').checked=true;}
function editSchedule(id){const r=(Array.isArray(schedRows)?schedRows:[]).find(x=>x&&typeof x==='object'&&x.id===id); /* jsFindNullRowSafe */if(!r){clog('schedule edit not-found blocked'+errReason({error:'対象スケジュールが見つかりません',error_code:'not_found'}));return;} /* jsEditNotFoundReason */schedEditingId=id;
 document.getElementById('sched_save').textContent='保存';document.getElementById('sched_cancel').style.display='';
 document.getElementById('sched_name').value=typeof r.name==='string'?r.name:''; /* jsSchedEditTypeSafe: object fields must not fill [object Object] */document.getElementById('sched_action').value=r.action==='url'?'url':'ai';
 document.getElementById('sched_prompt').value=typeof r.prompt==='string'?r.prompt:'';document.getElementById('sched_url').value=typeof r.url==='string'?r.url:''; /* jsSchedEditTypeSafe */
 document.getElementById('sched_method').value=r.method==='POST'?'POST':'GET';document.getElementById('sched_body').value=typeof r.body==='string'?r.body:''; /* jsSchedEditTypeSafe */
 document.getElementById('sched_repeat').value=['once','daily','weekly','interval'].includes(r.repeat_type)?r.repeat_type:'once'; /* jsSchedEditStrict: tampered repeat/interval/project must not fill form */
 document.getElementById('sched_time').value=(typeof r.time_of_day==='string'&&/^([01][0-9]|2[0-3]):[0-5][0-9]$/.test(r.time_of_day))?r.time_of_day:'07:00'; /* jsSchedEditTypeSafe */
 document.getElementById('sched_interval').value=(Number.isInteger(r.interval_minutes)&&r.interval_minutes>=5&&r.interval_minutes<=10080)?r.interval_minutes:60; /* jsSchedEditStrict */
 document.getElementById('sched_enabled').checked=(r.enabled===1||r.enabled===true); /* jsSchedEnabledStrict */
 if(Number.isInteger(r.run_at)&&r.run_at>0&&r.run_at<=4102444800){const d=new Date(r.run_at*1000);const p=n=>String(n).padStart(2,'0'); /* schedRunAtRangeSafe: huge run_at must not fill NaN datetime */
  document.getElementById('sched_datetime').value=d.getFullYear()+'-'+p(d.getMonth()+1)+'-'+p(d.getDate())+'T'+p(d.getHours())+':'+p(d.getMinutes());}
 schedFillProjects();const schedMissingProject=(Number.isInteger(r.project_id)&&r.project_id>0)?r.project_id:0; /* jsSchedEditStrict */
 const projSel=document.getElementById('sched_project');
 if(![...projSel.options].some(o=>o.value===String(schedMissingProject))){
  const opt=document.createElement('option');opt.value=String(schedMissingProject);
  opt.textContent='プロジェクト '+schedMissingProject;projSel.appendChild(opt);}
 projSel.value=String(schedMissingProject);
 schedWeekHtml();const wd=(typeof r.weekdays==='string'?r.weekdays:'').split(',') /* jsSchedWeekdayTypeSafe: object weekdays must not render [object Object] */;
 document.querySelectorAll('.sched_wd').forEach(x=>x.checked=wd.includes(x.value));
 schedActionChange();schedRepeatChange();document.getElementById('sched_name').focus();}
function schedRowPayload(r,enabled){let runLocal='';
 if(Number.isInteger(r.run_at)&&r.run_at>0&&r.run_at<=4102444800){const d=new Date(r.run_at*1000);const p=n=>String(n).padStart(2,'0'); /* schedRunAtRangeSafe: toggle payload must not send NaN datetime */
  runLocal=d.getFullYear()+'-'+p(d.getMonth()+1)+'-'+p(d.getDate())+'T'+p(d.getHours())+':'+p(d.getMinutes());}
 return{id:r.id,name:typeof r.name==='string'?r.name:'',action:r.action==='url'?'url':'ai',prompt:typeof r.prompt==='string'?r.prompt:'',url:typeof r.url==='string'?r.url:'', /* jsSchedPayloadTypeSafe: object fields must not be resent */
  method:r.method==='POST'?'POST':'GET',body:typeof r.body==='string'?r.body:'',repeat_type:['once','daily','weekly','interval'].includes(r.repeat_type)?r.repeat_type:'once', /* jsSchedPayloadTypeSafe */
  run_at_local:runLocal,time_of_day:(typeof r.time_of_day==='string'&&/^([01][0-9]|2[0-3]):[0-5][0-9]$/.test(r.time_of_day))?r.time_of_day:'', /* jsSchedPayloadTypeSafe */weekdays:(typeof r.weekdays==='string'?r.weekdays:'').split(',') /* jsSchedWeekdayTypeSafe: object weekdays must not render [object Object] */.filter(x=>x!=='').map(x=>strictIntStr(x)).filter(x=>Number.isInteger(x)&&x>=0&&x<=6), /* jsSchedNumStrict */
  interval_minutes:(Number.isInteger(r.interval_minutes)&&r.interval_minutes>=0&&r.interval_minutes<=10080)?r.interval_minutes:0,project_id:r.action==='url'?null:(Number.isInteger(r.project_id)&&r.project_id>0?r.project_id:null),enabled};} /* jsSchedPayloadTypeSafe */
async function toggleSchedule(id){const r=(Array.isArray(schedRows)?schedRows:[]).find(x=>x&&typeof x==='object'&&x.id===id); /* jsFindNullRowSafe */if(!r||schedBusy){clog('schedule toggle '+(schedBusy?'busy':'not-found')+' blocked'+errReason({error:schedBusy?'スケジュール処理中です':'スケジュールが見つかりません',error_code:schedBusy?'busy':'not_found'}));return;} /* jsScheduleGuardReason */schedBusy=true;
 const msg=document.getElementById('sched_msg');
 try{await api('schedule_save',{method:'POST',body:JSON.stringify(schedRowPayload(r,!(r.enabled===1||r.enabled===true)) /* jsSchedEnabledStrict */)});
  msg.textContent=(r.enabled===1||r.enabled===true)?'停止しました':'再開しました'; /* jsSchedEnabledStrict */await loadSchedules();
 }catch(e){clog('schedule toggle request-error'+errReason(e));msg.textContent='スケジュール切替保存失敗'+errReason(e);}finally{schedBusy=false;}} /* jsSchedToggleReason jsSchedErrTypeSafe */
async function runSchedule(id){if(schedBusy){clog('schedule run busy blocked'+errReason({error:'スケジュール処理中です',error_code:'busy'}));return;} /* jsBusyReason */schedBusy=true;const msg=document.getElementById('sched_msg');
 try{const j=await api('schedule_run',{method:'POST',body:JSON.stringify({id})});
  msg.textContent='実行しました: '+(typeof j.status==='string'?j.status:'')+((typeof j.error==='string'&&j.error)?errReason(j):(j.status==='error'?errReason({error:'理由不明（error欄なし）',error_code:'unknown'}):''));clog('schedule run '+id+' '+(typeof j.status==='string'?j.status:'')+((typeof j.error==='string'&&j.error)?errReason(j):(j.status==='error'?errReason({error:'理由不明（error欄なし）',error_code:'unknown'}):''))); /* jsScheduleRunErrorFallbackReason */ /* jsScheduleRunErrorReason */ /* jsSchedFailReason jsSchedErrTypeSafe: errReason is type-safe */
  await loadSchedules();loadChat();
 }catch(e){clog('schedule run request-error'+errReason(e));msg.textContent='実行失敗'+errReason(e);}finally{schedBusy=false;}} /* jsSchedFailReason jsSchedErrTypeSafe: errReason is type-safe */
async function deleteSchedule(id){const r=(Array.isArray(schedRows)?schedRows:[]).find(x=>x&&typeof x==='object'&&x.id===id); /* jsFindNullRowSafe */if(schedBusy){clog('schedule delete busy blocked'+errReason({error:'スケジュール処理中です',error_code:'busy'}));return;} /* jsScheduleGuardReason */
 if(!confirm('スケジュール「'+((r&&typeof r.name==='string'&&r.name)?r.name:id)+'」を削除しますか？') /* jsSchedErrTypeSafe */){clog('schedule delete confirm-cancelled'+errReason({error:'確認でキャンセルされました',error_code:'cancelled'}));return;} /* jsConfirmCancelReason */
 schedBusy=true;
 try{await api('schedule_delete',{method:'POST',body:JSON.stringify({id})});
  if(schedEditingId===id)resetSchedForm();await loadSchedules();
 }catch(e){clog('schedule delete request-error'+errReason(e));document.getElementById('sched_msg').textContent='スケジュール削除失敗'+errReason(e);} /* jsSchedFailReason jsSchedErrTypeSafe: errReason is type-safe */
 finally{schedBusy=false;}}
async function loadMentions(){const el=document.getElementById('mentions');if(!el){clog('mentions load no-elem blocked'+errReason({error:'メンション欄がありません',error_code:'validation'}));return;} /* jsProjectMentionElemReason */const seq=++mentionsSeq;
 try{const j=await api('mentions');if(seq!==mentionsSeq)return;const items=(Array.isArray(j.items)?j.items:[]).filter(it=>it&&typeof it==='object');mentionItems=items;telopFromMentions(items); /* telopTicker */ /* mentionTranslateItems: the translate buttons index into this snapshot of the rendered items */
  el.innerHTML='<div class="mhead"><span>メンション</span><span class="msync">'+esc(typeof j.synced_at==='string'&&j.synced_at?('同期 '+j.synced_at.slice(5,16)):'未同期'+errReason({error:'同期時刻がありません（synced_at欄なし）',error_code:'not_synced'}))+'</span> /* jsMentionsUnsyncedReason */<button type="button" onclick="loadMentions()" title="再読込">↻</button></div>'
   +(items.length?items.map((it,idx)=>{const inner='<span class="mbadge">'+esc(typeof it.source==='string'?it.source:'')+'</span><span class="mmeta">'+esc(typeof it.kind==='string'?it.kind:'')+' '+esc(typeof it.place==='string'?it.place:'')+(typeof it.from==='string'&&it.from?' · '+esc(it.from):'') /* jsMentionFieldTypeSafe: object fields must not render [object Object] */+(typeof it.time==='string'&&it.time?' · '+esc(it.time.slice(5,16)):'')+'</span><br>'+esc(typeof it.text==='string'?it.text:''); /* jsVoiceListElemSafe: object mention text must not render [object Object] */
     const _mu=(typeof it.url==='string'&&/^https:\/\/(j2binc\.slack\.com|app\.notion\.com)\//.test(it.url))?it.url:''; /*mentionsUrlAllowlistJs: never trust sync url scheme client-side*/ const _tb=(it.source==='Slack')?'<button type="button" class="mtransbtn" onclick="translateMention(this,'+idx+')">翻訳</button><div class="mtrans" style="display:none"></div>':''; /* mentionTranslateButton: Slack items only; the button sits outside the item link so a click never navigates */ return '<div class="mitem">'+(_mu?'<a href="'+esc(_mu)+'" target="_blank" rel="noopener noreferrer">'+inner+'</a>':inner)+_tb+'</div>';}).join(''):(clog('mentions no-items empty'+errReason({error:'メンションはありません',error_code:'not_found'})),'<div class="mmeta">なし</div>')); /* jsMentionsEmptyReason */
 }catch(e){clog('mentions load request-error'+errReason(e));if(seq===mentionsSeq)el.innerHTML='<div class="mhead"><span>メンション</span></div><div class="mmeta">取得失敗'+esc(errReason(e))+'</div>';}} /* jsLoadFailReason */
async function translateMention(btn,idx){const it=mentionItems[idx];if(!it||typeof it.text!=='string'||!it.text)return;const item=btn&&btn.parentElement?btn.parentElement:null;const box=item?item.querySelector('.mtrans'):null;if(!box)return; /* mentionTranslateNoBox: without the result box there is nowhere safe to show the outcome */
 if(btn.disabled)return;btn.disabled=true;const origLabel=btn.textContent;btn.textContent='翻訳中';box.style.display='block';box.classList.remove('err');box.textContent='';
 try{const r=await fetchWithTimeout('?api=mention_translate',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':csrf},body:JSON.stringify({text:it.text})},120000);
  const j=await r.json().catch(pe=>({__parseError:pe}));
  if(!r.ok)throw (j&&typeof j.error==='string'&&j.error)?j:{error:'HTTP '+r.status,error_code:'http_'+r.status}; /* jsApiHttpReason */
  if(j&&j.__parseError)throw{error:'応答JSON解析失敗: '+String(j.__parseError&&j.__parseError.message||j.__parseError).slice(0,120),error_code:'bad_response'}; /* jsApiParseReason */
  if(!j||typeof j.translation!=='string'||!j.translation)throw{error:'翻訳結果が空でした',error_code:'empty_result'};
  box.textContent=j.translation; /* mentionTranslateTextOnly: the result is rendered as text, never as HTML, and lives only in this DOM node */
 }catch(e){box.classList.add('err');box.textContent='翻訳失敗'+errReason(e);clog('mention translate request-error'+errReason(e));} /* jsMentionTranslateFailReason: the failure and its reason stay visible next to the item */
 finally{btn.disabled=false;btn.textContent=origLabel;}}

let wikiSeq=0,wikiTimer=null,wikiTerms=[],wikiCurrent=null,wikiBusy=false,wikiPropFile=null,wikiModalOpen=false; /*wikiModalClosedGuard*/
function openWikiSearch(){wikiModalOpen=true;document.getElementById('wikisearch').style.display='block'; /*wikiModalClosedGuard*/document.getElementById('wikibackdrop').style.display='block';loadWikiSearch();const q=document.getElementById('wiki_q');if(q)q.focus();}
function closeWikiSearch(){wikiModalOpen=false;wikiSeq++; /*wikiModalClosedGuard*/if(wikiTimer){clearTimeout(wikiTimer);wikiTimer=null;}document.getElementById('wikisearch').style.display='none';document.getElementById('wikibackdrop').style.display='none';const wb=document.getElementById('wikibtn');if(wb)wb.focus();
 if(pendingReload){pendingReload=false;requestReload();}}
function wikiSearchInput(e){if(e&&e.isComposing){if(wikiTimer){clearTimeout(wikiTimer);wikiTimer=null;}return;} /*wikiImeTimerClear*/if(wikiTimer)clearTimeout(wikiTimer);wikiTimer=setTimeout(loadWikiSearch,300);}
function wikiSearchKeydown(e){if(e&&e.key==='Enter'&&!e.isComposing&&typeof e.preventDefault==='function'){e.preventDefault(); /* jsKeydownGuard */if(wikiTimer){clearTimeout(wikiTimer);wikiTimer=null;}loadWikiSearch();}}
function wikiHi(text,terms){text=typeof text==='string'?text:''; /* jsJsqWikiTypeSafe: object title/file must not render [object Object] */terms=(Array.isArray(terms)?terms:[]).filter(t=>typeof t==='string'&&t&&t.toLowerCase().length===t.length); /*wikiHiTermLength*/
 if(!terms.length)return esc(text);
 const low=text.toLowerCase();if(low.length!==text.length)return esc(text);
 let out='',i=0,marks=0;
 while(i<text.length&&marks<500){let best=-1,bestTerm='';
  for(const t of terms){const p=low.indexOf(t.toLowerCase(),i);if(p>=0&&(best<0||p<best||(p===best&&t.length>bestTerm.length))){best=p;bestTerm=t;}}
  if(best<0)break;
  out+=esc(text.slice(i,best))+'<mark>'+esc(text.slice(best,best+bestTerm.length))+'</mark>';i=best+bestTerm.length;marks++;}
 if(i<text.length)out+=esc(text.slice(i));
 return out;}
async function loadWikiSearch(){if(!wikiModalOpen){clog('wiki search load closed blocked'+errReason({error:'Wiki検索が閉じています',error_code:'validation'}));return;} /* jsWikiClosedReason */if(wikiTimer){clearTimeout(wikiTimer);wikiTimer=null;}const el=document.getElementById('wiki_body');if(!el){clog('wiki search load no-body blocked'+errReason({error:'Wiki本文欄がありません',error_code:'validation'}));return;} /* jsWikiClosedReason */ /*wikiModalClosedGuard*/
 const q=(document.getElementById('wiki_q')?.value||'').trim();
 const seq=++wikiSeq;const cnt=document.getElementById('wiki_count');
 el.innerHTML='<div>読み込み中…</div>';if(cnt)cnt.textContent='';
 try{const j=await api('wiki_search&q='+encU(q)) /* jsEncUGuard */;if(seq!==wikiSeq)return;
  wikiTerms=(Array.isArray(j.terms)?j.terms:[]).filter(t=>typeof t==='string'&&t);
  const rows=(Array.isArray(j.results)?j.results:[]).filter(r=>r&&typeof r==='object'&&typeof r.file==='string');
  const total=Number.isInteger(j.total)&&j.total>=0?j.total:rows.length;
  if(cnt)cnt.textContent=(q?('「'+q+'」 '+total.toLocaleString('ja-JP')+'件'+(total>rows.length?'（上位'+rows.length+'件）':'')):('全'+total.toLocaleString('ja-JP')+'ページ'+(total>rows.length?'（先頭'+rows.length+'件）':''))) /*wikiEmptyCountSlice*/+(j.truncated===true? /* jsTruncatedStrict: 'false' string must not show truncation note */(clog('wiki search limit-truncated'+errReason({error:'上限のため一部のみ表示',error_code:'truncated'})),'（上限のため一部のみ）') /* jsWikiTruncatedReason */:'');
  if(!rows.length){clog('wiki search no-results empty'+errReason({error:'見つかりませんでした',error_code:'not_found'})); /* jsWikiEmptyReason */el.innerHTML='<div>見つかりませんでした</div>';return;}
  el.innerHTML=rows.map(r=>'<button type="button" class="wikirow" data-file="'+esc(r.file)+'" onclick="wikiOpenFile(this.dataset.file)">'
   +'<div class="wikititle">'+wikiHi(typeof r.title==='string'&&r.title?r.title:r.file,wikiTerms)+'</div>'
   +'<div class="wikimeta">'+esc(r.file)+(Number.isInteger(r.line)&&r.line>0?' · '+r.line+'行目':'')
   +(Number.isInteger(r.hits)&&r.hits>0?' · '+r.hits+'箇所':'')
   +(typeof r.updated_at==='string'&&r.updated_at?' · 更新 '+esc(r.updated_at):'')+'</div>'
   +(typeof r.snippet==='string'&&r.snippet?'<div class="wikissnippet">'+wikiHi(r.snippet,wikiTerms)+'</div>':'')
   +'</button>').join('');
 }catch(e){clog('wiki search request-error'+errReason(e));if(seq!==wikiSeq)return;wikiTerms=[]; /* jsWikiLoadReason */
  el.innerHTML='<div>'+esc((e&&e.error==='forbidden')?'Wiki検索は運用アカウントのみ利用できます'+errReason(e):(e&&e.error==='too many terms')?'検索語は8語までです'+errReason(e):'検索できませんでした'+errReason(e))+'</div>'; /* jsWikiSearchScreenReason */}}
async function wikiOpenFile(file){if(!wikiModalOpen){clog('wiki open closed blocked'+errReason({error:'Wiki検索が閉じています',error_code:'validation'}));return;} /* jsWikiOpenGuardReason */if(wikiTimer){clearTimeout(wikiTimer);wikiTimer=null;}const el=document.getElementById('wiki_body');if(!el||typeof file!=='string'||!file){clog('wiki open invalid blocked'+errReason({error:'ページ指定が不正です',error_code:'validation'}));return;} /*wikiModalClosedGuard jsWikiOpenGuardReason*/
 const seq=++wikiSeq;const cnt0=document.getElementById('wiki_count');if(cnt0)cnt0.textContent='';el.innerHTML='<div>読み込み中…</div>';
 try{const j=await api('wiki_file&file='+encU(file)) /* jsEncUGuard */;if(seq!==wikiSeq)return;
  const cnt=document.getElementById('wiki_count');if(cnt)cnt.textContent='';
  wikiCurrent={file:(typeof j.file==='string'&&j.file?j.file:file),hash:(typeof j.hash==='string'?j.hash:'')};
  el.innerHTML='<div class="wikisearchrow"><button type="button" onclick="loadWikiSearch()">‹ 検索結果へ戻る</button></div>'
   +'<div class="wikititle">'+wikiHi(typeof j.title==='string'&&j.title?j.title:(typeof j.file==='string'&&j.file?j.file:file),wikiTerms)+'</div>'
   +'<div class="wikimeta">'+esc(typeof j.file==='string'&&j.file?j.file:file) /* jsWikiOpenTypeSafe: object file must not render [object Object] */+(typeof j.updated_at==='string'&&j.updated_at?' · 更新 '+esc(j.updated_at):'')+(j.truncated===true?' · 先頭のみ表示':'')+'</div>'
   +'<div class="wikiactions"><button type="button" onclick="wikiEditForm()">修正を提案</button>'
   +'<button type="button" onclick="wikiProposals(wikiCurrent.file)">このページの提案</button>'
   +'<button type="button" onclick="wikiHistory(wikiCurrent.file)">履歴・復元</button></div>'
   +'<div id="wiki_edit"></div>'
   +'<div class="wikidoc">'+wikiHi(typeof j.content==='string'?j.content:'',wikiTerms)+'</div>';
 }catch(e){clog('wiki open request-error'+errReason(e));if(seq===wikiSeq)el.innerHTML='<div>開けませんでした'+esc(errReason(e))+'</div> /* jsWikiLoadReason */<div class="wikisearchrow"><button type="button" onclick="loadWikiSearch()">‹ 検索結果へ戻る</button></div>';}}
function wikiEditForm(){const el=document.getElementById('wiki_edit');if(!el||!wikiCurrent){clog('wiki edit form ' + (!el ? 'no-elem' : 'no-page') + ' blocked'+errReason({error:'対象ページが開かれていません',error_code:'validation'}));return;} /* jsWikiEditGuardReason */
 const draft=document.getElementById('wiki_conclusion'); /*wikiEditDraftKeepAll*/
 if(draft&&(['wiki_conclusion','wiki_reason','wiki_scope','wiki_aliases','wiki_successor','wiki_source'].some(id=>(document.getElementById(id)?.value||'').trim()) /*wikiEditDraftKindState*/
  ||(document.getElementById('wiki_kind')?.value||'訂正')!=='訂正'||(document.getElementById('wiki_state')?.value||'有効')!=='有効')){draft.focus();return;} /*wikiEditDraftKindState*/
 el.innerHTML='<form class="wikiform" onsubmit="return wikiPropose(event)">'
 +'<label>種別<select id="wiki_kind"><option>訂正</option><option>補完</option><option>別名追加</option><option>失効</option><option>後継指定</option></select></label>'
 +'<label>結論（修正内容）<textarea id="wiki_conclusion" maxlength="4000" required></textarea></label>'
 +'<label>理由<textarea id="wiki_reason" maxlength="2000" required></textarea></label>'
 +'<label>適用範囲<input id="wiki_scope" maxlength="300" placeholder="空欄ならこのページ"></label>'
 +'<label>別名<input id="wiki_aliases" maxlength="300" placeholder="検索で引ける別名"></label>'
 +'<label>有効状態<select id="wiki_state"><option>有効</option><option>失効</option><option>アーカイブ</option></select></label>'
 +'<label>後継<input id="wiki_successor" maxlength="300" placeholder="後継の決定ID・ページ"></label>'
 +'<label>出典<input id="wiki_source" maxlength="300" placeholder="空欄なら提案番号"></label>'
 +'<div class="wikiactions"><button type="submit">提案する（承認後に反映）</button>'
 +'<button type="button" onclick="document.getElementById(\'wiki_edit\').innerHTML=\'\'">閉じる</button></div>'
 +'<div id="wiki_edit_msg"></div></form>';
 const c=document.getElementById('wiki_conclusion');if(c)c.focus();}
async function wikiPropose(e){e.preventDefault();if(wikiBusy||!wikiCurrent){clog('wiki propose '+(wikiBusy?'busy':'no-page')+' blocked'+errReason({error:wikiBusy?'Wiki処理中です':'対象ページが開かれていません',error_code:wikiBusy?'busy':'validation'}));return false;} /* jsWikiGuardReason */wikiBusy=true;
 const seq0=wikiSeq,file0=wikiCurrent.file; /*wikiActionContextGuard*/
 const msg=document.getElementById('wiki_edit_msg');const v=id=>document.getElementById(id)?.value||'';
 try{const j=await api('wiki_propose',{method:'POST',body:JSON.stringify({file:wikiCurrent.file,
   kind:v('wiki_kind'),conclusion:v('wiki_conclusion'),reason:v('wiki_reason'),scope:v('wiki_scope'),
   aliases:v('wiki_aliases'),state:v('wiki_state'),successor:v('wiki_successor'),source:v('wiki_source'),
   base_hash:wikiCurrent.hash})});
  if(!wikiModalOpen||seq0!==wikiSeq||!wikiCurrent||wikiCurrent.file!==file0||!msg||!document.contains(msg))return false; /*wikiActionContextGuard wikiProposeFormIdentity*/
  for(const id of ['wiki_conclusion','wiki_reason','wiki_scope','wiki_aliases','wiki_successor','wiki_source']){const f=document.getElementById(id);if(f)f.value='';} /*wikiProposeClearDraft*/
  const wk=document.getElementById('wiki_kind');if(wk)wk.value='訂正'; /*wikiProposeClearKindState*/
  const ws=document.getElementById('wiki_state');if(ws)ws.value='有効'; /*wikiProposeClearKindState*/
  if(msg)msg.innerHTML='提案 #'+esc(Number.isInteger(j.id)?j.id:'')+(j.duplicate===true? /* jsWikiRespTypeSafe: object id/preview must not render [object Object] */' は既に承認待ちです（重複のため新規作成していません）':' を受け付けました')+'。承認するまで本文は変わりません。<pre class="wikidoc">'+esc(typeof j.preview==='string'?j.preview:'') /* jsWikiRespTypeSafe */+'</pre>'
   +'<div class="wikiactions"><button type="button" onclick="wikiProposals(wikiCurrent.file)">提案を確認・承認</button></div>';
 }catch(err){clog('wiki propose request-error'+errReason(err));if(msg&&document.contains(msg)&&wikiModalOpen&&seq0===wikiSeq)msg.textContent='提案できませんでした'+errReason(err); /* jsWikiProposeReason jsSchedErrTypeSafe */ /* jsSchedErrTypeSafe */ /*wikiActionContextGuard wikiProposeFormIdentity*/}
 finally{wikiBusy=false;}return false;}
async function wikiProposals(file){if(!wikiModalOpen){clog('wiki proposals load closed blocked'+errReason({error:'Wiki検索が閉じています',error_code:'validation'}));return;} /* jsWikiClosedReason */if(wikiTimer){clearTimeout(wikiTimer);wikiTimer=null;} /*wikiModalClosedGuard*/
 const el=document.getElementById('wiki_body');if(!el){clog('wiki proposals load no-body blocked'+errReason({error:'Wiki本文欄がありません',error_code:'validation'}));return;} /* jsWikiClosedReason */const seq=++wikiSeq;
 wikiPropFile=(typeof file==='string'&&file)?file:null; // wikiPropContext
 const cnt=document.getElementById('wiki_count');if(cnt)cnt.textContent='';
 el.innerHTML='<div>読み込み中…</div>';
 try{const j=await api('wiki_proposals'+(file?('&file='+encU(file)) /* jsEncUGuard */:''));if(seq!==wikiSeq)return;
  const rows=(Array.isArray(j.proposals)?j.proposals:[]).filter(r=>r&&typeof r==='object'&&Number.isInteger(r.id));
  const st={pending:'承認待ち',approved:'反映済み',rejected:'却下'}; // wikiStatusGuard
  el.innerHTML='<div class="wikisearchrow"><button type="button" onclick="loadWikiSearch()">‹ 検索結果へ戻る</button></div>'
   +(j.truncated===true? /* jsTruncatedStrict: 'false' string must not show truncation note */(clog('wiki proposals limit-truncated'+errReason({error:'上限のため直近100件のみ表示',error_code:'truncated'})),'<div class="wikimeta">直近100件のみ表示（承認待ち優先）</div>') /* jsWikiTruncatedReason */:'') /*wikiListCapNote wikiListExactCap*/
   +(rows.length?rows.map(r=>'<div class="wikiprop"><div class="wikititle">#'+r.id+' '+esc(typeof r.kind==='string'?r.kind:'') /* jsWikiPropFieldTypeSafe: object fields must not render [object Object] */+' · '+esc(Object.prototype.hasOwnProperty.call(st,r.status)?st[r.status]:'不明'+errReason({error:'状態不明: '+((typeof r.status==='string'&&r.status)?r.status.slice(0,64):'status欄なし'),error_code:'unknown_state'})) /* jsWikiPropStatusReason */+'</div>'
     +'<div class="wikimeta">'+esc(typeof r.file==='string'?r.file:'')+' · '+esc(typeof r.created_by==='string'?r.created_by:'')+' · '+esc(typeof r.created_at==='string'?r.created_at:'') /* jsWikiPropFieldTypeSafe */
     +(typeof r.decision_id==='string'&&r.decision_id?' · '+esc(r.decision_id):'')+'</div>'
     +'<pre>結論: '+esc(typeof r.conclusion==='string'?r.conclusion:'')+'\n理由: '+esc(typeof r.reason==='string'?r.reason:'')
     +(typeof r.scope==='string'&&r.scope?'\n適用範囲: '+esc(r.scope):'')+(typeof r.aliases==='string'&&r.aliases?'\n別名: '+esc(r.aliases):'')
     +'\n有効状態: '+esc(typeof r.state==='string'?r.state:'')+(typeof r.successor==='string'&&r.successor?'\n後継: '+esc(r.successor):'')
     +(typeof r.source==='string'&&r.source?'\n出典: '+esc(r.source):'')+'</pre>'
     +(r.status==='pending'?'<div class="wikiactions"><button type="button" data-file="'+esc(typeof r.file==='string'?r.file:'') /* jsWikiPropFieldTypeSafe */ +'" onclick="wikiProposalAction('+r.id+',\'approve\',this.dataset.file)">承認して反映</button>'
       +'<button type="button" data-file="'+esc(typeof r.file==='string'?r.file:'') /* jsWikiPropFieldTypeSafe */ +'" onclick="wikiProposalAction('+r.id+',\'reject\',this.dataset.file)">却下</button></div>':'')
     +'</div>').join(''):(clog('wiki proposals no-items empty'+errReason({error:'提案はありません',error_code:'not_found'})),'<div>提案はありません</div>')); /* jsWikiListEmptyReason */
 }catch(err){clog('wiki proposals load request-error'+errReason(err));if(seq===wikiSeq)el.innerHTML='<div>Wiki提案一覧を取得できませんでした'+esc(errReason(err))+'</div>';}} /* jsWikiLoadReason */
async function wikiProposalAction(id,action,file){if(wikiBusy||!Number.isInteger(id)){clog('wiki proposal action '+(wikiBusy?'busy':'invalid')+' blocked'+errReason({error:wikiBusy?'Wiki処理中です':'提案指定が不正です',error_code:wikiBusy?'busy':'validation'}));return;} /* jsWikiProposalGuardReason */
 if(!confirm(action==='approve'?'この提案を承認してWikiへ反映しますか？':'この提案を却下しますか？')){clog('wiki proposal action confirm-cancelled'+errReason({error:'確認でキャンセルされました',error_code:'cancelled'}));return;} /* jsConfirmCancelReason */
 wikiBusy=true;const seq0=wikiSeq; /*wikiActionContextGuard*/
 try{const j=await api('wiki_proposal_action',{method:'POST',body:JSON.stringify({id,action})});
  if(!wikiModalOpen||seq0!==wikiSeq)return; /*wikiActionContextGuard*/
  if(action==='approve'&&typeof file==='string'&&file)await wikiOpenFile(file); // wikiPropContext
  else await wikiProposals(wikiPropFile||undefined);
 }catch(err){clog('wiki action request-error'+errReason(err));if(wikiModalOpen&&seq0===wikiSeq)alert('処理できませんでした'+errReason(err)); /* jsWikiFailReason */ /* jsErrMsgTypeSafe */ /*wikiActionContextGuard*/}
 finally{wikiBusy=false;}}
async function wikiHistory(file){if(!wikiModalOpen||!file){clog('wiki history ' + (!wikiModalOpen ? 'closed' : 'invalid') + ' blocked'+errReason({error:!wikiModalOpen?'Wiki検索が閉じています':'ページ指定が不正です',error_code:'validation'}));return;} /* jsWikiProposalGuardReason */const el=document.getElementById('wiki_body');if(!el){clog('wiki history load no-body blocked'+errReason({error:'Wiki本文欄がありません',error_code:'validation'}));return;} /* jsWikiClosedReason */ /*wikiModalClosedGuard*/
 if(wikiTimer){clearTimeout(wikiTimer);wikiTimer=null;} // wikiHistoryTimerClear
 const cnt=document.getElementById('wiki_count');if(cnt)cnt.textContent='';
 const seq=++wikiSeq;el.innerHTML='<div>読み込み中…</div>';
 try{const j=await api('wiki_history&file='+encU(file)) /* jsEncUGuard */;if(seq!==wikiSeq)return;
  const rows=(Array.isArray(j.history)?j.history:[]).filter(r=>r&&typeof r==='object'&&Number.isInteger(r.id));
  el.innerHTML='<div class="wikisearchrow"><button type="button" data-file="'+esc(file)+'" onclick="wikiOpenFile(this.dataset.file)">‹ ページへ戻る</button></div>' // wikiHistoryDataset
   +(j.truncated===true? /* jsTruncatedStrict: 'false' string must not show truncation note */(clog('wiki history limit-truncated'+errReason({error:'上限のため直近200件のみ表示',error_code:'truncated'})),'<div class="wikimeta">直近200件のみ表示</div>') /* jsWikiTruncatedReason */:'') /*wikiListCapNote wikiListExactCap*/
   +(rows.length?rows.map(r=>'<div class="wikiprop"><div class="wikititle">#'+r.id+' '+esc(typeof r.action==='string'?r.action:'')+'</div>' /* jsWikiHistFieldTypeSafe: object fields must not render [object Object] */
     +'<div class="wikimeta">'+esc(typeof r.actor==='string'?r.actor:'')+' · '+esc(typeof r.created_at==='string'?r.created_at:'')+(Number.isInteger(r.proposal_id)?' · 提案 #'+r.proposal_id:'')+'</div>'
     +(typeof r.reason==='string'&&r.reason?'<pre>'+esc(r.reason)+'</pre>':'')
     +(r.has_backup===true? /* jsBoolFlagStrict: 'false' string must not show restore/created */'<div class="wikiactions"><button type="button" data-file="'+esc(file)+'" onclick="wikiRestore('+r.id+',this.dataset.file)">この版の直前へ復元</button></div>' // wikiRestoreButtonGuard wikiRestoreFileContext
       :'<div class="wikimeta">復元用の版なし（再作成の記録）</div>')+'</div>').join('')
     :(clog('wiki history no-items empty'+errReason({error:'履歴はありません',error_code:'not_found'})),'<div>履歴はありません</div>')); /* jsWikiListEmptyReason */
 }catch(err){clog('wiki history load request-error'+errReason(err));if(seq===wikiSeq)el.innerHTML='<div>Wiki履歴を取得できませんでした'+esc(errReason(err))+'</div>';}} /* jsWikiLoadReason */
async function wikiRestore(id,file){if(wikiBusy||!Number.isInteger(id)){clog('wiki restore '+(wikiBusy?'busy':'invalid')+' blocked'+errReason({error:wikiBusy?'Wiki処理中です':'履歴指定が不正です',error_code:wikiBusy?'busy':'validation'}));return;} /* jsWikiGuardReason */ // wikiRestoreFileContext
 if(!confirm('この版の直前の内容へ復元しますか？（現在の版も履歴に残ります）')){clog('wiki restore confirm-cancelled'+errReason({error:'確認でキャンセルされました',error_code:'cancelled'}));return;} /* jsConfirmCancelReason */
 wikiBusy=true;const seq0=wikiSeq; /*wikiActionContextGuard*/
 try{await api('wiki_restore',{method:'POST',body:JSON.stringify({history_id:id})});
  if(!wikiModalOpen||seq0!==wikiSeq)return; /*wikiActionContextGuard*/
  if(typeof file==='string'&&file)await wikiOpenFile(file); // wikiRestoreFileContext
  else if(wikiCurrent)await wikiOpenFile(wikiCurrent.file);
 }catch(err){clog('wiki restore request-error'+errReason(err));if(wikiModalOpen&&seq0===wikiSeq)alert('復元できませんでした'+errReason(err)); /* jsWikiFailReason */ /* jsSchedErrTypeSafe */ /*wikiActionContextGuard*/}
 finally{wikiBusy=false;}}

let calendarSeq=0;
function openCalendar(){document.getElementById('calendar').style.display='block';document.getElementById('calendarbackdrop').style.display='block';loadCalendar();}
function closeCalendar(){calendarSeq++;document.getElementById('calendar').style.display='none';document.getElementById('calendarbackdrop').style.display='none';}
let consumptionRange='24h',consumptionSeq=0,consCharts=[],chartLibPromise=null;
function loadChartLib(){if(window.Chart)return Promise.resolve();if(chartLibPromise)return chartLibPromise;
 chartLibPromise=new Promise((resolve,reject)=>{const sc=document.createElement('script');sc.src='chart.umd.min.js';sc.onload=()=>window.Chart?resolve():reject({error:'グラフライブラリ読込後もChartがありません',error_code:'chart_missing'});sc.onerror=ev=>{chartLibPromise=null;reject({error:'グラフライブラリ読込失敗',error_code:'chart_load'});};document.head.appendChild(sc);});return chartLibPromise;} /* jsChartLoadReason */
function openConsumption(){document.getElementById('consumption').style.display='block';document.getElementById('consumptionbackdrop').style.display='block';loadConsumption();}
function closeConsumption(){consumptionSeq++;document.getElementById('consumption').style.display='none';document.getElementById('consumptionbackdrop').style.display='none';}
function setConsumptionRange(r){if(!['24h','7d','30d'].includes(r)){clog('consumption range invalid blocked'+errReason({error:'期間指定が不正です',error_code:'validation'}));return;} /* jsRangeGuardReason */consumptionRange=r;loadConsumption();}
async function loadConsumption(){const seq=++consumptionSeq;const msg=document.getElementById('cons_msg');const sum=document.getElementById('cons_summary');
 document.querySelectorAll('#consumption .consranges button[data-range]').forEach(b=>b.classList.toggle('on',b.dataset.range===consumptionRange));
 if(msg)msg.textContent='読み込み中…';
 try{const [j]=await Promise.all([api('consumption&range='+encodeURIComponent(consumptionRange)),loadChartLib()]);if(seq!==consumptionSeq)return;
  const rows=(Array.isArray(j.rows)?j.rows:[]).filter(r=>r&&typeof r==='object');const t=(j.totals&&typeof j.totals==='object')?j.totals:{};
  const num=v=>(typeof v==='number'&&Number.isFinite(v))?Math.min(1e12,Math.max(0,v)):0; /* consNumCapStrict: huge finite values must not break chart scale or render absurd totals */
  const rate=(j.rate&&typeof j.rate==='object')?j.rate:{};const cl=(j.claude&&typeof j.claude==='object')?j.claude:{};
  if(sum)sum.innerHTML='<span>タスク '+num(t.tasks).toLocaleString('ja-JP')+'</span><span>完了 '+num(t.done).toLocaleString('ja-JP')+'</span><span>失敗 '+num(t.failed).toLocaleString('ja-JP')+'</span><span>稼働 '+num(t.duration_min).toLocaleString('ja-JP')+'分</span><span>文字 '+(num(t.prompt_chars)+num(t.result_chars)).toLocaleString('ja-JP')+'</span>'
   +(typeof rate.remaining_percent==='number'&&Number.isFinite(rate.remaining_percent)&&rate.remaining_percent>=0&&rate.remaining_percent<=100?'<span>ChatGPT 残り'+rate.remaining_percent+'%</span>':'') /* consChartFiniteSafe */
   +(typeof rate.credits_balance==='number'&&Number.isFinite(rate.credits_balance)&&rate.credits_balance>=0&&rate.credits_balance<=1e12? /* consNumCapStrict */'<span>クレジット残高 '+rate.credits_balance.toLocaleString('ja-JP')+'</span>':'')
   +'<span>消費クレジット '+num(t.credits_consumed).toLocaleString('ja-JP')+'</span>'
   +(typeof cl.used_percent==='number'&&Number.isFinite(cl.used_percent)?'<span>Muse 残り'+Math.min(100,Math.max(0,100-cl.used_percent))+'%</span>':''); /* jsCountFiniteSafe */
  if(!Array.isArray(consCharts))consCharts=[]; /* jsChartGuard: missing Chart lib/canvas must not hide summary */consCharts.forEach(c=>{try{if(c&&typeof c.destroy==='function')c.destroy()}catch(e){clog('chart destroy destroy-error'+errReason(e));}}); /* jsMiscSilentReason */consCharts=[];
  if(typeof Chart==='undefined'||!Chart||typeof Chart!=='function'){const _ce={error:'グラフライブラリが利用できません',error_code:'chart_missing'};clog('consumption chart chart-missing unavailable'+errReason(_ce));if(msg)msg.textContent='グラフを表示できませんでした'+errReason(_ce);return;} /* jsChartLoadReason jsChartGuard */
  const dark=!document.body.classList.contains('mode-open');
  Chart.defaults.color=dark?'#e7e2f2':'#3f3428';Chart.defaults.borderColor=dark?'rgba(231,226,242,.18)':'rgba(63,52,40,.18)';
  const labels=rows.map(r=>typeof r.label==='string'?r.label:''); /* jsConsLabelTypeSafe: object label must not render [object Object] */
  consCharts.push(new Chart(document.getElementById('cons_chart_tasks'),{data:{labels,datasets:[
   {type:'bar',label:'タスク数',data:rows.map(r=>num(r.tasks)),backgroundColor:'rgba(56,189,248,.65)',yAxisID:'y'},
   {type:'bar',label:'失敗',data:rows.map(r=>num(r.failed)),backgroundColor:'rgba(248,113,113,.8)',yAxisID:'y'},
   {type:'line',label:'稼働（分）',data:rows.map(r=>num(r.duration_min)),borderColor:'#f59e0b',backgroundColor:'#f59e0b',tension:.3,yAxisID:'y1'}]},
   options:{responsive:true,maintainAspectRatio:false,interaction:{mode:'index',intersect:false},scales:{y:{beginAtZero:true,title:{display:true,text:'件'}},y1:{beginAtZero:true,position:'right',grid:{drawOnChartArea:false},title:{display:true,text:'分'}}}}}));
  consCharts.push(new Chart(document.getElementById('cons_chart_credits'),{data:{labels,datasets:[
   {type:'bar',label:'消費クレジット',data:rows.map(r=>num(r.credits_consumed)),backgroundColor:'rgba(251,191,36,.75)',yAxisID:'y'},
   {type:'line',label:'クレジット残高',data:rows.map(r=>(typeof r.credits_balance==='number'&&Number.isFinite(r.credits_balance)&&r.credits_balance>=0&&r.credits_balance<=1e12?r.credits_balance:null)),borderColor:'#38bdf8',backgroundColor:'#38bdf8',tension:.2,spanGaps:true,yAxisID:'y1'}, /* consNumCapStrict consChartFiniteSafe */
   {type:'line',label:'週間使用%',data:rows.map(r=>(typeof r.used_percent==='number'&&Number.isFinite(r.used_percent)&&r.used_percent>=0&&r.used_percent<=100?r.used_percent:null)),borderColor:'#f472b6',backgroundColor:'#f472b6',tension:.2,spanGaps:true,yAxisID:'y2'}]},
   options:{responsive:true,maintainAspectRatio:false,interaction:{mode:'index',intersect:false},scales:{y:{beginAtZero:true,title:{display:true,text:'消費'}},y1:{position:'right',grid:{drawOnChartArea:false},title:{display:true,text:'残高'}},y2:{min:0,max:100,position:'right',grid:{drawOnChartArea:false},title:{display:true,text:'%'}}}}}));
  const bm=(Array.isArray(j.by_model)?j.by_model:[]).filter(r=>r&&typeof r==='object');
  const cm=document.getElementById('cons_models');
  if(cm)cm.innerHTML=bm.length?bm.map(r=>'<span>'+esc((typeof r.provider==='string'?r.provider:'')+(typeof r.model==='string'&&r.model?' / '+r.model:' / （既定モデル）'))
   +(num(r.tasks)?' · '+num(r.tasks).toLocaleString('ja-JP')+'件':'')
   +' · 消費 '+num(r.credits_consumed).toLocaleString('ja-JP')+'</span>').join(''):'';
  consCharts.push(new Chart(document.getElementById('cons_chart_chars'),{type:'bar',data:{labels,datasets:[
   {label:'指示文字数',data:rows.map(r=>num(r.prompt_chars)),backgroundColor:'rgba(167,139,250,.7)',stack:'chars'},
   {label:'応答文字数',data:rows.map(r=>num(r.result_chars)),backgroundColor:'rgba(52,211,153,.7)',stack:'chars'}]},
   options:{responsive:true,maintainAspectRatio:false,interaction:{mode:'index',intersect:false},scales:{x:{stacked:true},y:{stacked:true,beginAtZero:true,title:{display:true,text:'文字'}}}}}));
  if(msg)msg.textContent='';
 }catch(e){clog('consumption load request-error'+errReason(e));if(seq===consumptionSeq&&msg)msg.textContent='消費グラフを取得できませんでした'+errReason(e);}} /* jsLoadFailReason */

function openExternalSettings(){closeCalendar();const s=document.getElementById('settings');if(s.style.display==='none')openSettings();showSettingsPane('external');}
function calGuideHtml(){return '<div class="calguide">Googleカレンダーがまだ連携されていません。連携すると、ここに予定が表示されます。<br><button type="button" onclick="openExternalSettings()">外部サービス連携を開く</button></div>';}
async function loadCalendar(){const el=document.getElementById('calendar_body');if(!el){clog('calendar load no-elem blocked'+errReason({error:'カレンダー欄がありません',error_code:'validation'}));return;} /* jsModalBodyElemReason */const seq=++calendarSeq;
 el.innerHTML='<div class="calsync">読み込み中…</div>';
 try{const j=await api('calendar');if(seq!==calendarSeq)return;
  if(j.connected!==true){clog('calendar not-connected'+errReason({error:'Googleカレンダーがまだ連携されていません',error_code:'not_connected'})); /* jsCalendarEmptyReason */el.innerHTML=calGuideHtml();return;} /* jsCalConnectedStrict: 'false' string must show link guide */
  const events=(Array.isArray(j.events)?j.events:[]).filter(ev=>{if(!(ev&&typeof ev==='object'&&typeof ev.start==='string'))return false;const m=/^(\d{4})-(\d{2})-(\d{2})/.exec(ev.start);if(!m)return false;const _y=strictIntStr(m[1]),_mo=strictIntStr(m[2]),_da=strictIntStr(m[3]);const d=new Date(_y,_mo-1,_da);return d.getFullYear()===_y&&d.getMonth()===_mo-1&&d.getDate()===_da; /* jsCalDateStrict */ /* jsCalDateStrict */}); /* calDateValidStrict calDateFormatSafe: 2026-02-30 must not render with rolled-over weekday */
  telopSetCalendar(events); /* telopTicker */
  const head='<div class="calsync">'+esc(typeof j.synced_at==='string'&&j.synced_at?('同期 '+j.synced_at.slice(5,16)):'未同期'+errReason({error:'同期時刻がありません（synced_at欄なし）',error_code:'not_synced'})) /* jsCalendarUnsyncedReason */+' · 今後'+(Number.isInteger(j.days)&&j.days>0&&j.days<=366?j.days:14)+'日</div>'; /* calDaysTypeSafe: object/array days must not render as [object Object] */
  if(!events.length){clog('calendar no-events empty'+errReason({error:'予定はありません',error_code:'not_found'})); /* jsCalendarEmptyReason */el.innerHTML=head+'<div>予定はありません</div>';return;}
  const wd=['日','月','火','水','木','金','土'];let html=head,lastDay='';
  for(const ev of events){const day=ev.start.slice(0,10);
   if(day!==lastDay){lastDay=day;const d=new Date(day+'T00:00:00');html+='<div class="calday">'+esc(day.slice(5).replace('-','/'))+(isNaN(d)?'':'（'+wd[d.getDay()]+'）')+'</div>';}
   let t;
   if(ev.all_day===true){t='終日'; /* jsCalAllDayStrict: 'false' string must not render as all-day */if(typeof ev.end==='string'&&ev.end.length>=10){const endD=new Date(ev.end.slice(0,10)+'T00:00:00'),startD=new Date(day+'T00:00:00');if(!isNaN(endD)&&!isNaN(startD)&&endD.getTime()-startD.getTime()>86400000){const last=new Date(endD.getTime()-86400000);t+=' ～'+(last.getMonth()+1)+'/'+last.getDate();}}}
   else{t=ev.start.slice(11,16);if(typeof ev.end==='string'&&ev.end.length>10)t+='–'+(ev.end.slice(0,10)!==day?ev.end.slice(5,10).replace('-','/')+' ':'')+ev.end.slice(11,16);}
   const meta=[ev.calendar,ev.location].filter(x=>typeof x==='string'&&x).join(' · ');
   html+='<div class="calevent"><div class="caltime">'+esc(t)+'</div><div><div class="caltitle">'+esc(typeof ev.title==='string'&&ev.title?ev.title:'(無題)') /* jsCalAllDayStrict: object title must not render [object Object] */+'</div>'+(meta?'<div class="calmeta">'+esc(meta)+'</div>':'')+'</div></div>';}
  el.innerHTML=html;
 }catch(e){clog('calendar load request-error'+errReason(e));if(seq===calendarSeq)el.innerHTML='<div class="calguide">カレンダーを取得できませんでした'+esc(errReason(e))+'。連携状態をご確認ください。<br> /* jsCalendarGenHistReason */<button type="button" onclick="openExternalSettings()">外部サービス連携を開く</button></div>';}}

let genHistSeq=0;
function openGenHistory(){document.getElementById('genhist').style.display='block';document.getElementById('genhistbackdrop').style.display='block';loadGenHistory();}
function closeGenHistory(){genHistSeq++;document.getElementById('genhist').style.display='none';document.getElementById('genhistbackdrop').style.display='none';
 const m=document.getElementById('imgmenu');if(m)m.style.display='none';
 if(pendingReload){pendingReload=false;requestReload();}}
function ghFmtLocal(d){const p=n=>String(n).padStart(2,'0');
 return d.getFullYear()+'-'+p(d.getMonth()+1)+'-'+p(d.getDate())+'T'+p(d.getHours())+':'+p(d.getMinutes());}
function ghPreset(v){const from=document.getElementById('gh_from'),to=document.getElementById('gh_to');
 if(!from||!to){clog('generation history preset no-input blocked'+errReason({error:'期間入力欄がありません',error_code:'validation'}));return;} /* jsGhPresetGuardReason */
 if(v===0){from.value='';to.value='';} /* jsGhPresetStrict: only today/7/30/0 are presets; '7abc'/true must not shift the range */
 else if(v!=='today'&&v!==7&&v!==30){clog('generation history preset invalid blocked'+errReason({error:'期間指定が不正です',error_code:'validation'}));return;} /* jsRangeGuardReason jsGhPresetStrict */
 else{const now=new Date();to.value=ghFmtLocal(now);
  const start=v==='today'?new Date(now.getFullYear(),now.getMonth(),now.getDate())
   :new Date(now.getTime()- (v-1)*86400000); /* jsGhPresetStrict allowlisted days */
  if(v!=='today')start.setHours(0,0,0,0);
  from.value=ghFmtLocal(start);}
 loadGenHistory();}
function ghSize(n){n=(typeof n==='number'&&Number.isFinite(n))?n:0;if(n<=0)return''; /* ghSizeFiniteSafe: Infinity size must not render as InfinityMB */if(n<1024)return Math.round(n)+'B'; /* ghSizeRoundSafe: fractional size must not render 1.5B */
 if(n<1048576)return (n/1024).toFixed(1)+'KB';return (n/1048576).toFixed(1)+'MB';}
async function loadGenHistory(){const el=document.getElementById('genhist_body');if(!el){clog('generation history load no-elem blocked'+errReason({error:'生成履歴欄がありません',error_code:'validation'}));return;} /* jsModalBodyElemReason */
 const seq=++genHistSeq;
 const kind=document.getElementById('gh_kind')?.value||'all';
 const from=document.getElementById('gh_from')?.value||'';
 const to=document.getElementById('gh_to')?.value||'';
 const cnt=document.getElementById('genhist_count');if(cnt)cnt.textContent='';
 el.innerHTML='<div>読み込み中…</div>';
 const q='gen_history&kind='+encodeURIComponent(kind)
  +(from?'&from='+encodeURIComponent(from):'')+(to?'&to='+encodeURIComponent(to):'');
 try{const j=await api(q);if(seq!==genHistSeq)return;
  const items=(Array.isArray(j.items)?j.items:[]).filter(it=>it&&typeof it==='object'
   &&['image','voice','movie'].includes(it.kind)&&typeof it.created_at==='string');
  const counts=(j.counts&&typeof j.counts==='object')?j.counts:{};
  const cntN=v=>Number.isInteger(v)&&v>0?v:0;
  const creditSum=Math.min(1e12,items.reduce((a,it)=>a+(typeof it.credits_consumed==='number'&&Number.isFinite(it.credits_consumed)&&it.credits_consumed>0&&it.credits_consumed<=1e12?it.credits_consumed:0),0)); /* genHistCreditsCapStrict */
  if(cnt)cnt.textContent='画像 '+Math.max(0,cntN(counts.image))+' · 音声 '+Math.max(0,cntN(counts.voice))+' · 動画 '+Math.max(0,cntN(counts.movie))
   +(creditSum>0?' · 消費 '+creditSum.toLocaleString('ja-JP')+'クレジット':'')
   +((cntN(j.total)>items.length||j.truncated===true)?'（直近'+items.length+'件表示）':'');
  if(!items.length){clog('gen history no-items-in-period empty'+errReason({error:'この期間の生成はありません',error_code:'not_found'})); /* jsGenHistoryEmptyReason */el.innerHTML='<div>この期間の生成はありません</div>';return;}
  const kindJa={image:'画像',voice:'音声',movie:'動画'};
  el.innerHTML=items.map(it=>{
   const when=esc(it.created_at.slice(0,16).replace('T',' '));
   const state=typeof it.state==='string'?it.state:'';
   const stateHtml=state==='done'?'<span class="ghstate done">完了</span>'
    :state==='error'?'<span class="ghstate error">エラー'+esc(errReason({error:(typeof it.error==='string'&&it.error)?it.error:'理由不明（error欄なし）',error_code:'generation_failed'}))+'</span>' /* jsGenHistErrorReason */
    :state?'<span class="ghstate other">'+esc(state+(state==='unknown'?errReason({error:'理由不明（status.json読取不可の可能性）',error_code:'unknown_state'}):'')) /* jsGenHistUnknownReason */
      +(Number.isInteger(it.progress)&&it.progress>0&&it.progress<=100?' '+it.progress+'%':'')+'</span>':''; /* genHistFiniteSafe */
   const modelTxt=(typeof it.provider==='string'&&it.provider?it.provider:'')
    +(typeof it.model==='string'&&it.model?' / '+it.model:'');
   const _cc=typeof it.credits_consumed==='number'&&Number.isFinite(it.credits_consumed)&&it.credits_consumed>=0&&it.credits_consumed<=1e12; /* genHistCreditsCapStrict genHistFiniteSafe */
   const creditTxt=(_cc?'消費 '+it.credits_consumed.toLocaleString('ja-JP')+'クレジット':'')
    +(typeof it.credits_balance==='number'&&Number.isFinite(it.credits_balance)&&it.credits_balance>=0&&it.credits_balance<=1e12?(_cc?' · ':'')+'残高 '+it.credits_balance.toLocaleString('ja-JP'):'') /* genHistCreditsCapStrict */
    +(typeof it.used_percent==='number'&&Number.isFinite(it.used_percent)&&it.used_percent>=0&&it.used_percent<=100?' · 週間使用'+it.used_percent+'%':'');
   const meta=[when,it.project,modelTxt,creditTxt,it.meta,ghSize(it.size)]
    .filter(x=>typeof x==='string'&&x).map(esc).join(' · ');
   const main='<div class="ghmain"><div class="ghtitle"><span class="ghbadge">'+kindJa[it.kind]+'</span>'
    +esc(typeof it.title==='string'&&it.title?it.title:'(無題)')+' '+stateHtml+'</div>'
    +'<div class="ghmeta">'+meta+'</div>';
   if(it.kind==='image'&&typeof it.image_id==='string'&&/^[a-f0-9]{32}\.(png|jpg|jpeg|webp|gif)$/.test(it.image_id)){
    const src='?api=image&id='+encodeURIComponent(it.image_id);
    return '<div class="ghrow"><img class="ghthumb" src="'+src+'" alt="" title="クリックでコピー／ダウンロード／アセット保存"'
     +' data-id="'+esc(it.image_id)+'" data-name="'+esc(typeof it.name==='string'&&it.name?it.name:it.image_id)+'" data-chat="'+(Number.isInteger(it.chat_id)&&it.chat_id>0?it.chat_id:0)+'"'
     +' onclick="openImgMenu(event,this)" oncontextmenu="openImgMenu(event,this);return false">'
     +main+'</div><a class="ghdl" href="'+src+'&dl=1&name='+encodeURIComponent(typeof it.name==='string'&&it.name?it.name:it.image_id)+'" download>ダウンロード</a></div>';}
   if(it.kind==='voice'&&Number.isInteger(it.voice_id)&&it.voice_id>0){
    const src='?api=voice_audio&id='+it.voice_id;
    return '<div class="ghrow"><div class="ghicon" aria-hidden="true">🔊</div>'
     +main+'<div style="margin-top:6px"><audio controls preload="none" src="'+src+'"></audio></div></div>'
     +'<a class="ghdl" href="'+src+'&dl=1" download>ダウンロード</a></div>';}
   if(it.kind==='movie'&&typeof it.job_id==='string'&&/^[0-9]{14}-[a-f0-9]{12}$/.test(it.job_id)){
    const src='?api=movie_download&id='+encodeURIComponent(it.job_id);
    const thumb=state==='done'
     ?'<video class="ghthumb" controls preload="none" playsinline src="'+src+'"></video>'
     :'<div class="ghicon" aria-hidden="true">🎬</div>';
    const dl=state==='done'?'<a class="ghdl" href="'+src+'&dl=1" download>ダウンロード</a>':'';
    return '<div class="ghrow">'+thumb+main+'</div>'+dl+'</div>';}
   return '<div class="ghrow"><div class="ghicon" aria-hidden="true">・</div>'+main+'</div></div>';
  }).join('');
 }catch(e){clog('generation history load request-error'+errReason(e));if(seq!==genHistSeq)return; /* jsCalendarGenHistReason */
  el.innerHTML='<div class="err">生成履歴を取得できませんでした'+esc(errReason(e))+'</div>';}}

let repoRows=[],repoSeq=0,repoExpanded=Object.create(null),repoTreeCache=Object.create(null),repoSwitching=false;
function openRepoView(){document.getElementById('repoview').style.display='block';document.getElementById('repobackdrop').style.display='block';loadRepos();}
function closeRepoView(){repoSeq++;document.getElementById('repoview').style.display='none';document.getElementById('repobackdrop').style.display='none';}
async function loadRepos(){const el=document.getElementById('repo_body');if(!el){clog('repos load no-elem blocked'+errReason({error:'レポジトリ欄がありません',error_code:'validation'}));return;} /* jsModalBodyElemReason */const seq=++repoSeq;
 el.innerHTML='<div>読み込み中…</div>';
 try{const j=await api('repos');if(seq!==repoSeq)return;
  repoRows=(Array.isArray(j.repos)?j.repos:[]).filter(r=>r&&typeof r==='object'&&typeof r.name==='string'&&typeof r.full_name==='string');
  repoTreeCache=Object.create(null);
  renderRepos();
 }catch(e){clog('repos load request-error'+errReason(e));if(seq===repoSeq)el.innerHTML='<div>レポジトリ一覧を取得できませんでした'+esc(errReason(e))+'</div>';}} /* jsLoadFailReason */
function renderRepos(){const el=document.getElementById('repo_body');if(!el){clog('repos render no-elem blocked'+errReason({error:'レポジトリ欄がありません',error_code:'validation'}));return;} /* jsModalBodyElemReason */
 const q=(document.getElementById('repo_filter')?.value||'').trim().toLowerCase();
 const rows=repoRows.map((r,i)=>[r,i]).filter(([r])=>!q||(typeof r.full_name==='string'&&r.full_name?r.full_name:(typeof r.name==='string'?r.name:'')).toLowerCase().includes(q)); /* jsRepoFilterTypeSafe: object full_name/name must not crash filter */
 if(!rows.length){clog('repos no-items empty'+errReason({error:'レポジトリがありません',error_code:'not_found'})); /* jsReposEmptyReason */el.innerHTML='<div>レポジトリがありません</div>';return;}
 el.innerHTML=rows.map(([r,i])=>{
  const cur=r.current===true||(Number.isInteger(r.project_id)&&r.project_id===currentProjectId);
  const btn=cur?'<button type="button" class="reposwitch" disabled>現在のプロジェクト</button>'
   :'<button type="button" class="reposwitch" onclick="switchRepoProject('+i+')">'+(Number.isInteger(r.project_id)?'プロジェクト切替':'作成して切替')+'</button>';
  const gh=(typeof r.url==='string'&&/^https:\/\/github\.com\/[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/.test(r.url))
   ?' <a href="'+esc(r.url)+'" target="_blank" rel="noopener noreferrer" title="GitHubで開く">↗</a>':'';
  return '<div class="reporow'+(cur?' cur':'')+'"><button type="button" class="repotoggle" aria-label="ツリーを開閉" onclick="toggleRepoTree('+i+',this)">'+(repoExpanded[typeof r.name==='string'?r.name:''] /* jsKeyTypeSafe */?'▾':'▸')+'</button>'
   +'<span><span class="reponame">'+esc(typeof r.full_name==='string'&&r.full_name?r.full_name:(typeof r.name==='string'?r.name:'')) /* jsVibeRepoTypeSafe */+'</span>'+gh
   +(typeof r.branch==='string'&&r.branch?'<br><span class="repobranch">⎇ '+esc(r.branch)+'</span>':'')+'</span>'+btn+'</div>'
   +'<div class="repotree" id="repotree-'+i+'" style="display:'+(repoExpanded[typeof r.name==='string'?r.name:''] /* jsKeyTypeSafe */?'block':'none')+'"></div>';
 }).join('');
 rows.forEach(([r,i])=>{if(!repoExpanded[typeof r.name==='string'?r.name:''] /* jsKeyTypeSafe */)return;const box=document.getElementById('repotree-'+i);if(!box){clog('repo tree render no-box blocked'+errReason({error:'リポジトリツリー欄がありません',error_code:'validation'}));return;} /* jsRepoBoxReason */const cached=repoTreeCache[(typeof r.name==='string'?r.name:'')+'\n'] /* jsKeyTypeSafe */;if(cached!==undefined){box.innerHTML=cached;box.dataset.loaded='1';}else loadRepoTree(i,'',box);});}
async function toggleRepoTree(i,btn){if(!Number.isInteger(i)||i<0||!Array.isArray(repoRows)){clog('repo tree invalid blocked'+errReason({error:'リポジトリ指定が不正です',error_code:'validation'}));return;} /* jsSelectProjectRepoParamSafe jsRepoGuardReason */const r=repoRows[i];if(!r||typeof r!=='object'||typeof r.name!=='string'){clog('repo tree not-found blocked'+errReason({error:'リポジトリが見つかりません',error_code:'not_found'}));return;} /* jsRepoGuardReason */
 const box=document.getElementById('repotree-'+i);if(!box){clog('repo tree no-box blocked'+errReason({error:'リポジトリツリー欄がありません',error_code:'validation'}));return;} /* jsRepoBoxReason */
 if(repoExpanded[typeof r.name==='string'?r.name:''] /* jsKeyTypeSafe */){repoExpanded[typeof r.name==='string'?r.name:''] /* jsKeyTypeSafe */=false;box.style.display='none';if(btn)btn.textContent='▸';return;}
 repoExpanded[typeof r.name==='string'?r.name:''] /* jsKeyTypeSafe */=true;box.style.display='block';if(btn)btn.textContent='▾';
 if(!box.dataset.loaded)await loadRepoTree(i,'',box);}
async function loadRepoTree(i,path,box){if(!Number.isInteger(i)||i<0||typeof path!=='string'||!Array.isArray(repoRows)){clog('repo tree load invalid blocked'+errReason({error:'リポジトリ／パス指定が不正です',error_code:'validation'}));return;} /* jsRepoTreeGuardReason jsSelectProjectRepoParamSafe: object path must not reach API as [object Object] */const r=repoRows[i];if(!r||typeof r!=='object'||typeof r.name!=='string'||!box||!box.dataset){clog('repo tree load not-found blocked'+errReason({error:'リポジトリが見つかりません',error_code:'not_found'}));return;} /* jsRepoTreeGuardReason */
 const treeSeq=(box.dataset.seq=((strictIntStr(box.dataset.seq)||0)+1)); /* jsRepoSeqStrict: tampered seq '1.9'/'0x2' must not alias a later load */
 box.innerHTML='<div>読み込み中…</div>';
 try{const j=await api('repo_tree&repo='+encodeURIComponent(typeof r.name==='string'?r.name:'') /* jsKeyTypeSafe */+'&path='+encU(path)) /* jsEncUGuard */;
  if((strictIntStr(box.dataset.seq)||0)!==treeSeq)return; /* jsRepoSeqStrict */
  const entries=(Array.isArray(j.entries)?j.entries:[]).filter(e=>e&&typeof e==='object'&&typeof e.name==='string'&&typeof e.path==='string');
  box.dataset.loaded='1';
  box.innerHTML=(entries.length?entries.map(e=>{
    if(e.type==='dir')return '<div><button type="button" class="treedir" data-path="'+esc(e.path)+'" onclick="toggleRepoDir('+i+',this)">▸ 📁 '+esc(e.name)+'</button><div class="treechildren" style="display:none"></div></div>';
    const _sz=strictNum(e.size);const sz=(_sz>=0)?'<span class="treesize">'+(_sz>=1048576?(_sz/1048576).toFixed(1)+'MB':_sz>=1024?Math.round(_sz/1024)+'KB':Math.round(_sz)+'B')+'</span>':''; /* treeSizeNonNegative jsVoiceTreeNumStrict: string/bool size must not render as bytes */
    return '<div class="treefile">📄 '+esc(e.name)+sz+'</div>';}).join(''):(clog('repo tree no-entries empty'+errReason({error:'ファイル・フォルダがありません',error_code:'not_found'})),'<div>空です</div>') /* jsRepoTreeEmptyReason */
   +(j.truncated===true? /* jsTruncatedStrict: 'false' string must not show truncation note */'<div class="treesize">（500件まで表示）</div>':'')); /* jsRepoTreeParenFix */
  if(path==='')repoTreeCache[(typeof r.name==='string'?r.name:'')+'\n'] /* jsKeyTypeSafe */=box.innerHTML;
 }catch(e){clog('repo tree load request-error'+errReason(e));if((strictIntStr(box.dataset.seq)||0)===treeSeq)box.innerHTML= /* jsRepoSeqStrict jsRepoTreeReason */'<div>レポジトリツリーを取得できませんでした'+esc(errReason(e))+'</div>';}}
async function toggleRepoDir(i,btn){if(!Number.isInteger(i)||i<0||!btn||typeof btn!=='object'){clog('repo dir toggle invalid blocked'+errReason({error:'フォルダ指定が不正です',error_code:'validation'}));return;} /* jsRepoTreeGuardReason jsSelectProjectRepoParamSafe: null button must not crash tree */const box=btn.nextElementSibling;if(!box){clog('repo folder no-box blocked'+errReason({error:'リポジトリツリー欄がありません',error_code:'validation'}));return;} /* jsRepoBoxReason */
 if(box.style.display!=='none'){box.style.display='none';btn.textContent=btn.textContent.replace('▾','▸');return;}
 box.style.display='block';btn.textContent=btn.textContent.replace('▸','▾');
 if(!box.dataset.loaded)await loadRepoTree(i,btn.dataset.path||'',box);}
async function switchRepoProject(i){if(!Number.isInteger(i)||i<0||!Array.isArray(repoRows)){clog('repo project switch invalid blocked'+errReason({error:'リポジトリ指定が不正です',error_code:'validation'}));return;} /* jsSelectProjectRepoParamSafe jsRepoGuardReason */const r=repoRows[i];if(!r||typeof r!=='object'||typeof r.name!=='string'||repoSwitching){clog('repo project switch busy-or-not-found blocked'+errReason({error:repoSwitching?'切替中です':'リポジトリが見つかりません',error_code:repoSwitching?'busy':'not_found'}));return;} /* jsRepoGuardReason */repoSwitching=true;
 try{const j=await api('repo_project',{method:'POST',body:JSON.stringify({repo:r.name})});
  if(!Number.isInteger(j.id))throw{error:'レポジトリ連携応答不正（idなし）',error_code:'bad_response'} /* jsBadResponseReason */;
  currentProjectId=j.id;renderProjects(j);closeRepoView();
  clog('repo project '+(typeof r.full_name==='string'&&r.full_name?r.full_name:(typeof r.name==='string'?r.name:''))+ /* jsRepoClogNameSafe: object repo name must not log [object Object] */ /* jsVibeRepoTypeSafe */(j.created===true?' (created)':'') /* jsBoolFlagStrict */);
  if(panelMode()==='compact')setPanel('left',false);
  await loadChat();await loadSettings();
 }catch(e){clog('repo project switch request-error'+errReason(e));alert('切り替えに失敗しました'+errReason(e));} /* jsAlertReason */finally{repoSwitching=false;}}

let vibeSessions=[],vibeSel=null,vibeTabName='preview',vibeSeq=0,vibeRepoSeq=0,vibeAutoTried={},vibeAutoFailed={},vibeActing=false;
function vibeTemplate(t){const el=document.getElementById('vibe_prompt');if(!el||typeof t!=='string'){clog('vibe template '+(el?'invalid':'no-input')+' blocked'+errReason({error:!el?'入力欄がありません':'テンプレート指定が不正です',error_code:'validation'}));return;} /* jsVibeTabGuardReason jsVibeStateSafe: object template must not fill [object Object] */el.value=t;el.focus();}
function openVibe(){document.getElementById('vibemode').style.display='block';
 document.getElementById('vibe_careful').checked=lsGet('magiVibeCareful')==='1';loadVibeRepos();loadVibe();}
function closeVibe(){vibeSeq++;document.getElementById('vibemode').style.display='none';
 if(pendingReload){pendingReload=false;requestReload();}}
async function loadVibeRepos(){const seq=++vibeRepoSeq;
 try{const j=await api('repos');if(seq!==vibeRepoSeq)return;
 const sel=document.getElementById('vibe_repo');if(!sel){clog('vibe repos load no-elem blocked'+errReason({error:'バイブ対象レポジトリ欄がありません',error_code:'validation'}));return;} /* jsVibeElemReason */
 const cur=sel.value;sel.innerHTML='<option value="">現在のプロジェクト</option>'
  +(Array.isArray(j.repos)?j.repos:[]).filter(r=>r&&typeof r.name==='string').map(r=>'<option value="'+esc(r.name)+'">'+esc(typeof r.full_name==='string'&&r.full_name?r.full_name:(typeof r.name==='string'?r.name:'')) /* jsRepoClogNameSafe */ /* jsVibeRepoTypeSafe: object full_name must not render [object Object] */+'</option>').join('');
 sel.value=[...sel.options].some(o=>o.value===cur)?cur:'';}catch(e){clog('vibe repos load request-error'+errReason(e));}} /* jsLoadFailReason */
async function loadVibe(){const seq=++vibeSeq;
 try{const j=await api('vibe');if(seq!==vibeSeq)return;
  vibeSessions=(Array.isArray(j.sessions)?j.sessions:[]).filter(x=>x&&typeof x==='object'&&Number.isInteger(x.id));
  if(!vibeSessions.some(x=>x.id===vibeSel))vibeSel=vibeSessions.length?vibeSessions[0].id:null;
  renderVibe();
  const cur=vibeSessions.find(x=>x.id===vibeSel);
  // MAGI: auto-start build when plan done, unless dangerous/careful.
  // Do not consume the one shot while another action is in flight, and
  // on failure fall back to a manual approve button (never stuck).
  if(cur&&cur.mine&&cur.stage==='plan'&&cur.plan&&cur.plan.state==='done'&&cur.dangerous!==true&&cur.mode!=='careful' /* jsVibePlanTypeSafe */&&!vibeAutoTried[cur.id]&&!vibeActing){
   vibeAutoTried[cur.id]=true;
   vibeAction('approve_plan').then(ok=>{if(!ok){vibeAutoFailed[cur.id]=true;renderVibe();}});}
 }catch(e){clog('vibe load request-error'+errReason(e));if(seq!==vibeSeq)return;const m=document.getElementById('vibe_msg');if(m)m.textContent='バイブコーディング状態を取得できませんでした'+errReason(e);}} /* jsLoadFailReason */
function vibeCur(){return (Array.isArray(vibeSessions)?vibeSessions:[]).find(x=>x&&typeof x==='object'&&x.id===vibeSel)||null; /* jsVibeStateSafe: non-array sessions must not crash vibe */}
function vibeTab(t){if(!['preview','diff','log','workers'].includes(t)){clog('vibe tab invalid blocked'+errReason({error:'タブ指定が不正です',error_code:'validation'}));return;} /* jsVibeTabGuardReason jsVibeStateSafe: object tab must not poison pane state */vibeTabName=t;document.querySelectorAll('.vibetab').forEach(b=>b.classList.toggle('on',b.dataset.vtab===t));renderVibePane();}
function renderVibe(){const cur=vibeCur();
 const stage=!cur?'plan':(cur.stage==='plan'?'plan':(cur.stage==='build'&&cur.build&&cur.build.state==='done'?'confirm':(cur.stage==='apply'||cur.stage==='discarded'?'confirm':'build')));
 for(const k of['plan','build','confirm']){const el=document.getElementById('vibe_step_'+k);if(el)el.classList.toggle('on',k===stage);}
 const plan=document.getElementById('vibe_plan');
 if(cur&&(cur.plan||cur.dangerous===true||cur.stage==='plan')){plan.style.display='block'; /* jsVibePlanTypeSafe: dangerous='false' must not warn/block auto-start */
  plan.textContent=(cur.dangerous===true?'⚠ 危険操作を含む可能性があります。計画を確認してください。\n\n':'') /* jsVibePlanTypeSafe */
   +((cur.plan&&typeof cur.plan.answer==='string'&&cur.plan.answer)?cur.plan.answer:(cur.plan&&cur.plan.state==='done'?('（計画なし'+errReason({error:'計画本文がありません',error_code:'not_found'})+'）') /* jsVibePlanNoneReason */:cur.plan&&cur.plan.state==='error'?('計画の作成に失敗しました'+errReason({error:(typeof cur.plan.error==='string'&&cur.plan.error)?cur.plan.error:'理由不明（error欄なし）',error_code:'plan_failed'})) /* jsVibePlanScreenReason */:!cur.plan?('計画の作成に失敗しました'+errReason({error:'計画データがありません',error_code:'not_found'})+'。破棄してやり直してください。') /* jsVibePlanScreenReason */:'計画を作成中…')); /* jsVibePlanTypeSafe: object answer/error must not render [object Object] */}
 else plan.style.display='none';
 const planErr=cur&&cur.stage==='plan'&&(!cur.plan||cur.plan.state==='error');
 const needApprove=cur&&cur.mine&&cur.stage==='plan'&&cur.plan&&cur.plan.state==='done'&&(cur.dangerous===true||cur.mode==='careful' /* jsVibePlanTypeSafe */||vibeAutoFailed[cur.id]);
 const vibeWorking=cur&&cur.stage==='working';
 document.getElementById('vibe_approve').style.display=(needApprove||planErr||vibeWorking)?'flex':'none';
 document.getElementById('vibe_approve_btn').style.display=needApprove?'':'none';
 const buildErr=cur&&cur.stage==='build'&&(!cur.build||cur.build.state==='error');
 document.getElementById('vibe_confirm').style.display=(cur&&cur.mine&&cur.stage==='build'&&(buildErr||(cur.build&&cur.build.state==='done')))?'flex':'none';
 document.getElementById('vibe_apply_btn').style.display=buildErr?'none':'';
 const rv=document.getElementById('vibe_revise_btn');if(rv)rv.style.display=(cur&&!cur.build)?'none':'';
 const msg=document.getElementById('vibe_msg');
 msg.textContent=!cur?'':cur.stage==='discarded'?'破棄しました':cur.stage==='apply'?((cur.apply&&cur.apply.state==='done')?'反映しました':cur.apply&&cur.apply.state==='error'?('反映に失敗しました'+errReason({error:(typeof cur.apply.error==='string'&&cur.apply.error)?cur.apply.error:'理由不明（error欄なし）'})):'反映中…') /* jsVibeErrorReason */
  :cur.stage==='working'?'処理中…'
  :cur.stage==='build'?((cur.build&&cur.build.state==='done')?'確認してください':cur.build&&cur.build.state==='error'?('制作に失敗しました'+errReason({error:(typeof cur.build.error==='string'&&cur.build.error)?cur.build.error:'理由不明（error欄なし）'})+'。修正を頼むか破棄してください'):'制作中…') /* jsVibeErrorReason */
  :cur.plan&&cur.plan.state==='error'?('計画の作成に失敗しました'+errReason({error:(typeof cur.plan.error==='string'&&cur.plan.error)?cur.plan.error:'理由不明（error欄なし）'})) /* jsVibeErrorReason */
  :cur.stage==='plan'&&!cur.plan?('計画の作成に失敗しました'+errReason({error:'計画データがありません',error_code:'not_found'})) /* jsVibePlanScreenReason */
  :cur.stage==='plan'&&cur.plan&&cur.plan.state==='done'&&vibeAutoFailed[cur.id]?('自動開始に失敗しました。確認して開始してください'+errReason({error:'理由不明（詳細はコンソールの vibe approve_plan request-error を参照）',error_code:'auto_start_failed'})) /* jsVibeAutoStartReason */:'相談中…';
 const _ve=cur?((cur.plan&&cur.plan.state==='error')?['plan',cur.plan.error]:(cur.build&&cur.build.state==='error')?['build',cur.build.error]:(cur.apply&&cur.apply.state==='error')?['apply',cur.apply.error]:null):null; /* jsVibeErrorReason: failed stage must reach console, once per error */
 if(_ve){const _vk=cur.id+':'+_ve[0]+':'+(typeof _ve[1]==='string'?_ve[1].slice(0,200):'');if(!window.__magiVibeErrSeen)window.__magiVibeErrSeen={};if(!window.__magiVibeErrSeen[_vk]){window.__magiVibeErrSeen[_vk]=1;clog('vibe #'+cur.id+' '+_ve[0]+' stage-error'+errReason({error:(typeof _ve[1]==='string'&&_ve[1])?_ve[1]:'理由不明（error欄なし）'}));}}
 document.getElementById('vibe_hist').innerHTML=(Array.isArray(vibeSessions)?vibeSessions:[]).filter(x=>x&&typeof x==='object'&&Number.isInteger(x.id)) /* jsVibeStateSafe */.map(x=>'<button type="button" onclick="vibeSel='+x.id+';renderVibe()">#'+x.id+' '+esc((typeof x.prompt==='string'?x.prompt:'').slice(0,24)) /* jsVibeFieldTypeSafe: object prompt must not render [object Object] */+'</button>').join(''); // vibeHistIdInt
 renderVibePane();}
function renderVibePane(){const el=document.getElementById('vibe_pane');if(!el){clog('vibe pane render no-elem blocked'+errReason({error:'バイブ欄がありません',error_code:'validation'}));return;} /* jsVibeElemReason */const cur=vibeCur();
 if(!cur){el.textContent='まだありません'+errReason({error:'バイブセッションがありません',error_code:'not_found'}); /* jsVibePaneReason */return;}
 const build=(cur.build&&typeof cur.build.answer==='string')?cur.build.answer:'',plan=(cur.plan&&typeof cur.plan.answer==='string')?cur.plan.answer:''; /* jsVibeFieldTypeSafe: non-string answer must not crash build.match */
 if(vibeTabName==='preview'){
  const m=build.match(/https:\/\/[^\s"'<>]+/); const _vu=m?m[0].replace(/[).,;:!?\]}]+$/,''):''; /*vibePreviewLinkSafe: trailing punctuation is not part of the URL*/
  el.innerHTML=build?esc(build.slice(0,3000))+(_vu?'\n\n<a href="'+esc(_vu)+'" target="_blank" rel="noopener noreferrer">プレビューを開く</a>':'')
   :esc(plan||'制作が終わるとここに表示されます');}
 else if(vibeTabName==='diff')el.textContent=build||('変更内容はまだありません'+errReason({error:'制作結果がありません',error_code:'not_found'})); /* jsVibePaneReason */
 else if(vibeTabName==='log'){const log=document.getElementById('consolelog'); /* jsVibeFieldTypeSafe */
  el.textContent=((cur.build&&typeof cur.build.error==='string'&&cur.build.error)?('制作に失敗しました'+errReason({error:cur.build.error,error_code:'build_failed'})):'')+'\n'+(log?log.innerText.slice(-3000):'');} /* jsVibePaneReason */
 else{const w=document.getElementById('workers');el.textContent=w?w.innerText:'';
  el.innerHTML+='\n\n<button type="button" onclick="closeVibe()">コンソールで見る</button>';}}
async function vibeStart(){const prompt=document.getElementById('vibe_prompt').value.trim();if(!prompt){clog('vibe start empty blocked'+errReason({error:'指示を入力してください',error_code:'validation'}));return;} /* jsVibeValidationReason */
 const btn=document.getElementById('vibe_start');btn.disabled=true;
 try{const j=await api('vibe_start',{method:'POST',body:JSON.stringify({prompt,
   repo:document.getElementById('vibe_repo').value,
   mode:document.getElementById('vibe_careful').checked?'careful':'auto',
   project_id:currentProjectId??null})});
  if(!j.session||!Number.isInteger(j.session.id))throw{error:'バイブ開始セッション応答不正（idなし）',error_code:'bad_response'} /* jsBadResponseReason */;
  vibeSel=j.session.id;clog('vibe start #'+j.session.id);await loadVibe();loadChat();
 }catch(e){clog('vibe start request-error'+errReason(e));alert('開始に失敗しました'+errReason(e));}finally{btn.disabled=false;}} /* jsAlertReason */
async function vibeAction(act){const cur=vibeCur();if(!cur||vibeActing){clog('vibe action '+(vibeActing?'busy':'no-session')+' blocked'+errReason({error:vibeActing?'vibe処理中です':'対象セッションがありません',error_code:vibeActing?'busy':'validation'}));return false;} /* jsVibeActionGuardReason */
 const body={id:cur.id,action:act};
 if(act==='revise'){body.note=document.getElementById('vibe_note').value.trim();if(!body.note){clog('vibe revise empty blocked'+errReason({error:'修正指示を入力してください',error_code:'validation'}));return false;} /* jsVibeActionGuardReason */}
 vibeActing=true;
 try{const j=await api('vibe_action',{method:'POST',body:JSON.stringify(body)});
  if(!j.session||!Number.isInteger(j.session.id))throw{error:'バイブ操作セッション応答不正（idなし）',error_code:'bad_response'} /* jsBadResponseReason */;
  vibeSel=j.session.id;clog('vibe '+act+' #'+cur.id);
  if(act==='approve_plan')delete vibeAutoFailed[cur.id];
  if(act==='revise'){const n=document.getElementById('vibe_note');n.value='';n.style.display='none';}
  await loadVibe();loadChat();return true;
 }catch(e){clog('vibe '+act+' request-error'+errReason(e));alert('バイブコーディング操作に失敗しました'+errReason(e));return false;}finally{vibeActing=false;}} /* jsAlertReason */
function vibeRevise(){const n=document.getElementById('vibe_note');if(!n){clog('vibe revise no-note blocked'+errReason({error:'修正指示欄がありません',error_code:'validation'}));return;} /* jsVibeNoteReason */
 if(n.style.display==='none'){n.style.display='block';n.focus();return;}vibeAction('revise');}
async function loadAll(){loadMentions();loadStatus();loadChat();await loadProjects();loadSettings();}
let loadStatusSeq=0; // loadStatusSeq
/* telopTicker (Mori 2026-12-15): news-style ticker band in the header gap,
   like the news strip on a shinkansen display. Headlines are built only from
   data the WebUI already receives: running tasks from the status API
   (progress), WS task/rate events (recent events), the mentions sync
   (arrivals) and the calendar sync (next event). No new polling, no external
   news. Priority: progress > recent events > next event > quiet date/time. */
let telopEnabled=false,telopAnim=null,telopHoldTimer=null,telopClockTimer=null,telopQueue=[],telopIdx=0,telopProgress=[],telopEvents=[],telopNextEvent='',telopSafeStop=false,telopPrevGroups=null,telopLastFailAt=0,telopMentionSeen=null,telopCalFetched=false,telopNews=[],telopNewsAt=0,telopNewsFetched=false;
const TELOP_EVENT_TTL=180000;
function telopTrim(s,n){s=(typeof s==='string'?s:'').replace(/\s+/g,' ').trim();return s.length>n?s.slice(0,n)+'…':s;}
function telopApply(on){telopEnabled=on===true;const el=document.getElementById('telop');const cq=document.getElementById('claudequota');if(cq)cq.style.marginLeft=telopEnabled?'0':'';if(telopClockTimer){clearInterval(telopClockTimer);telopClockTimer=null;}if(!el)return;if(!telopEnabled){el.style.display='none';el.setAttribute('aria-hidden','true');telopStopAnim();return;}el.style.display='block';el.setAttribute('aria-hidden','false');if(!telopCalFetched){telopCalFetched=true;telopFetchCalendar();}if(!telopNewsFetched){telopNewsFetched=true;telopFetchNews();}telopClockTimer=setInterval(()=>telopRefresh(),30000);telopRefresh(true);} /* telopTicker */
function telopStopAnim(){if(telopAnim){try{telopAnim.cancel();}catch(_){}telopAnim=null;}if(telopHoldTimer){clearTimeout(telopHoldTimer);telopHoldTimer=null;}} /* telopTicker */
function telopHeadlines(){const now=Date.now();telopEvents=telopEvents.filter(e=>now-e.at<TELOP_EVENT_TTL);const hs=[];if(telopSafeStop)hs.push('安全停止中です');for(const p of telopProgress)hs.push(p);for(const e of telopEvents)hs.push(e.text);if(telopNextEvent)hs.push(telopNextEvent);if(!hs.length){for(const n of telopNews)hs.push(n);const d=new Date();const wd='日月火水木金土'[d.getDay()];hs.push((d.getMonth()+1)+'月'+d.getDate()+'日（'+wd+'） '+String(d.getHours()).padStart(2,'0')+':'+String(d.getMinutes()).padStart(2,'0'));}return hs;} /* telopTicker */
function telopRefresh(interrupt){if(!telopEnabled)return;if(telopNewsFetched&&Date.now()-telopNewsAt>600000)telopFetchNews();const hs=telopHeadlines();const sig=hs.join('\u0001');if(sig===telopRefresh._sig&&!interrupt)return;telopRefresh._sig=sig;telopQueue=hs;telopIdx=0;telopPlay();} /* telopTicker */
function telopPlay(){telopStopAnim();const band=document.getElementById('telop'),track=document.getElementById('telop_track'),txt=document.getElementById('telop_text');if(!band||!track||!txt||!telopQueue.length)return;const text=telopQueue[telopIdx%telopQueue.length];txt.textContent=text;const bw=band.clientWidth,tw=txt.offsetWidth;const reduced=!!(window.matchMedia&&window.matchMedia('(prefers-reduced-motion: reduce)').matches);if(reduced||tw<=bw){track.style.transform='translateX(0px)';telopHoldTimer=setTimeout(()=>{telopIdx++;telopPlay();},8000);return;}const dist=bw+tw;const dur=Math.max(4000,Math.round(dist/55*1000));try{telopAnim=track.animate([{transform:'translateX('+bw+'px)'},{transform:'translateX('+(-tw)+'px)'}],{duration:dur,easing:'linear'});telopAnim.onfinish=()=>{telopIdx++;telopPlay();};}catch(e){clog('telop animate animate-error'+errReason(e));track.style.transform='translateX(0px)';telopHoldTimer=setTimeout(()=>{telopIdx++;telopPlay();},8000);}} /* telopTicker */
function telopPushEvent(text){telopEvents.push({text:text,at:Date.now()});telopRefresh(true);} /* telopTicker */
function telopNoteFailure(tid){telopLastFailAt=Date.now();telopPushEvent('タスク'+(Number.isInteger(tid)?' #'+tid:'')+' でエラーが発生しました');} /* telopTicker */
function telopFromRateEvent(j){if(j.safe_stop===true){if(!telopSafeStop){telopSafeStop=true;telopRefresh(true);}}else if(j.safe_stop===false){if(telopSafeStop){telopSafeStop=false;telopPushEvent('安全停止が解除されました');}else telopRefresh(true);}} /* telopTicker */
function telopFromStatus(j,running){const groups=new Map();let trans=0,other=0;for(const t of running){const g=(typeof t.group==='string')?t.group:'';const p=(typeof t.p==='string')?t.p:'';if(t.viewpoint){groups.set(g,(groups.get(g)||0)+1);}else if(g==='翻訳'||p.slice(0,40).indexOf('翻訳')>=0){trans++;}else{other++;}}
 const prog=[];for(const g of groups.keys()){if(g)prog.push(telopTrim(g,40)+'についての審議中…');}
 if(trans>0)prog.push('翻訳中…');if(other>0||(!running.length&&Array.isArray(j.workers)&&j.workers.some(w=>w&&typeof w==='object'&&w.state==='running')))prog.push('生成中…');
 if(telopPrevGroups&&Date.now()-telopLastFailAt>15000){for(const g of telopPrevGroups){if(!groups.has(g)&&g)telopEvents.push({text:telopTrim(g,40)+'の審議が完了しました',at:Date.now()});}}
 telopPrevGroups=new Set(groups.keys());telopProgress=prog;telopRefresh();} /* telopTicker */
function telopFromMentions(items){const keys=new Set(items.map(it=>[(typeof it.source==='string'?it.source:''),(typeof it.time==='string'?it.time:''),(typeof it.from==='string'?it.from:'')].join('|')));if(telopMentionSeen===null){telopMentionSeen=keys;return;}let fresh=0;for(const k of keys)if(!telopMentionSeen.has(k))fresh++;telopMentionSeen=keys;if(fresh>0)telopPushEvent('新しいメンションが届きました');} /* telopTicker */
async function telopFetchCalendar(){try{const j=await api('calendar');telopSetCalendar(Array.isArray(j.events)?j.events:[]);}catch(e){clog('telop calendar request-error'+errReason(e));}} /* telopTicker */
function telopSetCalendar(events){const now=new Date();let best=null;for(const ev of events){if(!ev||typeof ev!=='object'||typeof ev.start!=='string')continue;const d=new Date(ev.start.replace(' ','T'));if(isNaN(d))continue;const title=telopTrim(typeof ev.title==='string'&&ev.title?ev.title:'(無題)',30);if(ev.all_day===true){const day=new Date(d.getFullYear(),d.getMonth(),d.getDate());const today=new Date(now.getFullYear(),now.getMonth(),now.getDate());if(day<today)continue;const label=(day.getTime()===today.getTime())?('本日の予定 '+title+'（終日）'):('次の予定 '+(d.getMonth()+1)+'/'+d.getDate()+' '+title+'（終日）');if(!best||d<best.d)best={d:d,label:label};}else{if(d<=now)continue;const hm=String(d.getHours()).padStart(2,'0')+':'+String(d.getMinutes()).padStart(2,'0');const sameDay=d.getFullYear()===now.getFullYear()&&d.getMonth()===now.getMonth()&&d.getDate()===now.getDate();const label='次の予定 '+(sameDay?'':(d.getMonth()+1)+'/'+d.getDate()+' ')+hm+' '+title;if(!best||d<best.d)best={d:d,label:label};}}
 telopNextEvent=best?best.label:'';telopRefresh();} /* telopTicker */
async function telopFetchNews(){telopNewsAt=Date.now();try{const j=await api('news');telopSetNews(j);}catch(e){clog('telop news request-error'+errReason(e));}} /* telopTicker */
function telopSetNews(j){const items=(j&&Array.isArray(j.items))?j.items:[];const gen=(j&&typeof j.generated_at==='string'&&j.generated_at)?new Date(j.generated_at.replace(' ','T')):null;const fresh=!!gen&&!isNaN(gen)&&(Date.now()-gen.getTime()<3*3600*1000);const out=[];if(fresh){for(const it of items){if(!it||typeof it.title!=='string'||!it.title)continue;const t=telopTrim(it.title,60);if(!t)continue;const note=(typeof it.note==='string'&&it.note)?telopTrim(it.note,16):'';let label;if(it.kind==='event')label='東京ビッグサイト：'+t+(note?'（'+note+'）':'');else if(it.kind==='anime')label='アニメ：'+t;else if(it.kind==='food')label='グルメ'+(note?'（'+telopTrim(note,10)+'）':'')+'：'+t;else if(it.kind==='season')label='季節：'+t+(note?'（'+note+'）':'');else label='Yahoo!ニュース'+(note?'（'+telopTrim(note,10)+'）':'')+'：'+t;out.push(telopTrim(label,84));if(out.length>=12)break;}}telopNews=out;telopRefresh();} /* telopTicker */
window.addEventListener('resize',()=>{if(telopEnabled)telopPlay();}); /* telopTicker */
async function loadStatus(){const seq=++loadStatusSeq;try{const j=await api('status');if(seq!==loadStatusSeq)return;if(checkSpaVersion(j.spa_version))return;const r=j.rate||{};
 renderWorkers(j.workers||[]);renderQuota(r);renderClaudeQuota(j.claude);renderMode(j.mode);if(document.getElementById('settings').style.display==='none')applyInputSendMode(j.input_send_mode);
 const running=Array.isArray(j.running)?j.running.filter(t=>t&&typeof t==='object'):[];
 document.getElementById('status').innerHTML=running.length?groupRunning(running):'';
 telopFromStatus(j,running); /* telopTicker */
 const rsig=running.filter(t=>t&&Number.isInteger(t.id)).map(t=>'#'+t.id+' '+(typeof t.worker==='string'?t.worker:'')).join(' '); /* jsRunningWorkerTypeSafe */
 if(rsig!==loadStatus._sig){loadStatus._sig=rsig;clog('running: '+(rsig||'none')+' counts '+JSON.stringify(j.counts||{}));}
}catch(e){clog('status load load-error'+errReason(e));}} /* jsLoadFailReason */
let attachments=[],uploadPending=0,chatSending=false,chatLoadSeq=0,attachmentRemoving=false;
function togglePlusMenu(ev){ev.stopPropagation();const m=document.getElementById('plusmenu');
 m.style.display=m.style.display==='none'?'block':'none';}
document.addEventListener('click',e=>{const m=document.getElementById('plusmenu');
 if(m&&!m.contains(e.target))m.style.display='none';});
function pickFile(kind){document.getElementById('plusmenu').style.display='none';
 document.getElementById(kind==='image'?'imageinput':'fileinput').click();}
async function uploadFiles(files){ /* jsUploadFilesGuard: non-iterable files / null file / tampered size-name must not crash upload */
 if(!Array.isArray(attachments))attachments=[];
 for(const f of (files&&typeof files[Symbol.iterator]==='function'?files:[])){
  if(!f||typeof f!=='object')continue;
  if(attachments.length+uploadPending>=5){clog('upload limit blocked'+errReason({error:'添付は5件までです',error_code:'validation'})) /* jsUploadLimitReason */;break;}
  if(!(typeof f.size==='number'&&Number.isFinite(f.size)&&f.size>=0)||f.size>20*1024*1024){clog('upload invalid-or-too-large blocked: '+(typeof f.name==='string'?f.name:'')+errReason({error:'ファイルサイズが不正か20MBを超えています',error_code:'validation'})) /* jsUploadLimitReason */;continue;} /* jsUploadFilesGuard */
  uploadPending++;
  const fd=new FormData();fd.append('file',f);
  try{const r=await fetchWithTimeout('?api=upload',{method:'POST',headers:{'X-CSRF':csrf},body:fd});
   const j=await r.json().catch(pe=>({__parseError:pe}));if(!r.ok)throw (j&&typeof j.error==='string'&&j.error)?j:{error:'HTTP '+r.status+(j&&j.__parseError?'（応答JSON解析失敗: '+String(j.__parseError&&j.__parseError.message||j.__parseError).slice(0,120)+'）':''),error_code:'http_'+r.status,status:r.status}; /* jsUploadParseReason jsUploadHttpReason */
   // uploadRespValid: never chip an attachment without a usable id
   if(!j||typeof j.id!=='string'||!/^[a-f0-9]{32}$/.test(j.id))throw{error:'アップロード応答不正（idなし）',error_code:'bad_response'} /* jsBadResponseReason */;
   attachments.push({id:j.id,name:typeof j.name==='string'?j.name:(typeof f.name==='string'?f.name:''),size:Number.isFinite(j.size)?j.size:f.size}); /* jsUploadFilesGuard */renderAttachments();
  }catch(e){clog('upload request-error'+errReason(e));}finally{uploadPending--;}
 }
}
function renderAttachments(){
 document.getElementById('attachments').innerHTML=(Array.isArray(attachments)?attachments:[]).map((a,i)=> /* jsAttachmentElemSafe: null attachment must not crash chips */
  '<span class="attchip"><span>📎 '+esc(a&&typeof a.name==='string'?a.name:'')+' (' /* jsAttachmentElemSafe */ /* jsAssetFieldTypeSafe */+(a&&Number.isFinite(a.size)&&a.size>0?Math.max(1,Math.round(a.size/1024)):0)+'KB) /* jsAttachmentElemSafe */</span>'+ /* attSizeFiniteSafe: NaN/negative size must not render NaNKB */
  '<button type="button" aria-label="削除" onclick="removeAttachment('+i+')">×</button></span>').join('');
}
async function removeAttachment(i){if(chatSending||attachmentRemoving){clog('attachment remove busy blocked'+errReason({error:chatSending?'送信中です':'添付削除中です',error_code:'busy'}));return;} /* jsAttachmentGuardReason */
 if(!Number.isInteger(i)||!Array.isArray(attachments)||i<0||i>=attachments.length){clog('attachment remove invalid blocked'+errReason({error:'添付指定が不正です',error_code:'validation'}));return;} /* jsAttachmentGuardReason */const a=attachments[i];attachments.splice(i,1);renderAttachments();if(!a||typeof a!=='object'||typeof a.id!=='string'){clog('attachment delete invalid blocked'+errReason({error:'添付指定が不正です',error_code:'validation'}));return;} /* jsAttachmentDeleteReason jsAttachmentElemSafe: tampered attachment must not reach delete API */
 attachmentRemoving=true;
 try{await api('upload_delete',{method:'POST',body:JSON.stringify({id:a.id})});}catch(e){clog('upload delete request-error'+errReason(e));}finally{attachmentRemoving=false;} /* jsSilentApiReason */}
document.getElementById('fileinput').addEventListener('change',e=>{uploadFiles(e.target.files);e.target.value='';});
document.getElementById('imageinput').addEventListener('change',e=>{uploadFiles(e.target.files);e.target.value='';});
let manualChatH=0;
try{const _ch=strictIntStr(lsGet('magiChatInputHeight')); /* jsStrictIntParse jsInitialLoadReason */if(_ch>=40&&_ch<=1200)manualChatH=_ch;}catch(e){try{clog('chat input height load storage-error'+errReason(e));}catch(_){}}
function autoChatHeight(){const cm=document.getElementById('chatmsg');if(!cm){clog('chat height no-elem blocked'+errReason({error:'チャット入力欄がありません',error_code:'validation'}));return;} /* jsMiscElemReason */
 if(manualChatH){cm.style.height=Math.min(manualChatH,innerHeight*0.5)+'px';return;}
 cm.style.height='auto';cm.style.height=Math.min(cm.scrollHeight,120)+'px';}
function setChatHeight(h,persist){const cm=document.getElementById('chatmsg');if(!cm){clog('chat height set no-elem blocked'+errReason({error:'チャット入力欄がありません',error_code:'validation'}));return;} /* jsMiscElemReason */
 manualChatH=Math.max(40,Math.min(Math.round(strictNum(h))||40,Math.round(innerHeight*0.5))); /* jsPanelChatNumStrict: '0x64'/true height must fall back */
 cm.style.height=manualChatH+'px';
 const hd=document.getElementById('chatresize');if(hd)hd.setAttribute('aria-valuenow',String(manualChatH));
 if(persist!==false){try{lsSet('magiChatInputHeight',String(manualChatH));}catch(e){try{clog('chat input height save storage-error'+errReason(e));}catch(_){}}}} /* jsTreeChatSaveReason */
(function(){const hd=document.getElementById('chatresize'),cm=document.getElementById('chatmsg');if(!hd||!cm){clog('chat resize bind bind-error'+errReason({error:'入力欄がありません',error_code:'validation'}));return;} /* jsBindGuardReason */
 if(manualChatH)setChatHeight(manualChatH,false);
 let drag=null;
 hd.addEventListener('pointerdown',e=>{if(drag||(e.button!==undefined&&e.button!==0))return;drag={id:e.pointerId,y:e.clientY,h:cm.getBoundingClientRect().height};try{hd.setPointerCapture(e.pointerId);}catch(err){clog('chat resize pointer capture capture-error'+errReason(err));} /* jsPointerCaptureReason */e.preventDefault();});
 hd.addEventListener('pointermove',e=>{if(drag&&e.pointerId===drag.id)setChatHeight(drag.h+(drag.y-e.clientY),false);});
 const end=e=>{if(drag&&(!e||e.pointerId===undefined||e.pointerId===drag.id)){drag=null;setChatHeight(manualChatH||cm.getBoundingClientRect().height);}};
 hd.addEventListener('pointerup',end);hd.addEventListener('pointercancel',end);hd.addEventListener('lostpointercapture',end);
 hd.addEventListener('dblclick',()=>{manualChatH=0;try{lsRemove('magiChatInputHeight');}catch(e){try{clog('chat input height clear storage-error'+errReason(e));}catch(_){}} /* jsTreeChatSaveReason */autoChatHeight();});
 hd.addEventListener('keydown',e=>{const cur=manualChatH||cm.getBoundingClientRect().height;
  if(e.key==='ArrowUp'){e.preventDefault();setChatHeight(cur+16);}
  else if(e.key==='ArrowDown'){e.preventDefault();setChatHeight(cur-16);}});})();
function settingsOpen(){const el=document.getElementById('settings');return el&&el.style.display!=='none';}
function modalOpen(){for(const id of['settings','assets','members','asseteditor','movieedit','calendar','repoview','vibemode','consumption','genhist','scheduler','wikisearch','diag']){const el=document.getElementById(id);if(el&&el.style.display!=='none')return true;}return false;}
document.addEventListener('paste',e=>{
 if(!document.body.classList.contains('authed'))return;
 if(assetsOpen()&&!settingsOpen()&&!assetEditorOpen()){
  const t=e.target;
  if(t&&(t.tagName==='INPUT'||t.tagName==='TEXTAREA'||t.tagName==='SELECT')){clog('asset paste other-input blocked'+errReason({error:'入力欄にフォーカス中です',error_code:'busy'}));return;} /* jsAssetPasteGuardReason */
  const files=[];
  for(const item of(e.clipboardData&&e.clipboardData.items&&typeof e.clipboardData.items[Symbol.iterator]==='function'?e.clipboardData.items:[]))if(item&&item.kind==='file'&&typeof item.getAsFile==='function'){const f=item.getAsFile();if(f)files.push(f);} /* jsPasteDropGuard: tampered clipboard items must not crash paste */
  if(!files.length){clog('asset paste no-file blocked'+errReason({error:'貼り付けられたファイルがありません',error_code:'validation'}));return;} /* jsAssetPasteGuardReason */
  e.preventDefault();
  uploadAssetFiles(files.map(f=>(typeof f.name==='string'&&f.name)?f:new File([f],'paste-'+Date.now()+'.'+(((typeof f.type==='string'?f.type.split('/')[1]:'')||'bin').replace(/[^a-z0-9]/gi,'')),{type:typeof f.type==='string'?f.type:''}))); /* jsPasteDropGuard */
  clog('asset paste files '+files.length);return;}
 if(modalOpen()){clog('paste modal-open blocked'+errReason({error:'モーダル表示中です',error_code:'busy'}));return;} /* jsPasteGuardReason */
 const t=e.target;
 if(t&&t.id!=='chatmsg'&&(t.tagName==='INPUT'||t.tagName==='TEXTAREA'||t.tagName==='SELECT')){clog('paste other-input blocked'+errReason({error:'別の入力欄にフォーカス中です',error_code:'validation'}));return;} /* jsPasteGuardReason */
 const files=[];
 for(const item of(e.clipboardData&&e.clipboardData.items&&typeof e.clipboardData.items[Symbol.iterator]==='function'?e.clipboardData.items:[]))if(item&&item.kind==='file'&&typeof item.getAsFile==='function'){const f=item.getAsFile();if(f)files.push(f);} /* jsPasteDropGuard: tampered clipboard items must not crash paste */
 if(!files.length)return;
 e.preventDefault();
 const txt=e.clipboardData&&e.clipboardData.getData?e.clipboardData.getData('text/plain'):'';
 if(txt&&t&&t.id==='chatmsg'){const a=t.selectionStart??t.value.length,b=t.selectionEnd??a;
  t.value=t.value.slice(0,a)+txt+t.value.slice(b);t.selectionStart=t.selectionEnd=a+txt.length;autoChatHeight();}
 uploadFiles(files.map(f=>(typeof f.name==='string'&&f.name)?f:new File([f],'paste-'+Date.now()+'.'+(((typeof f.type==='string'?f.type.split('/')[1]:'')||'bin').replace(/[^a-z0-9]/gi,'')),{type:typeof f.type==='string'?f.type:''}))); /* jsPasteDropGuard */
 clog('paste files '+files.length);});
let dragDepth=0;
addEventListener('dragenter',e=>{if(!document.body.classList.contains('authed'))return;
 if(e.dataTransfer&&e.dataTransfer.types&&typeof e.dataTransfer.types[Symbol.iterator]==='function'&&[...e.dataTransfer.types].includes('Files') /* jsPasteDropGuard: non-iterable types must not crash drag */){dragDepth++;document.body.classList.add('dragover');}});
addEventListener('dragover',e=>{if(document.body.classList.contains('authed')&&e.dataTransfer&&e.dataTransfer.types&&typeof e.dataTransfer.types[Symbol.iterator]==='function'&&[...e.dataTransfer.types].includes('Files') /* jsPasteDropGuard: non-iterable types must not crash drag */)e.preventDefault();});
addEventListener('dragleave',e=>{if(!e.relatedTarget){dragDepth=0;document.body.classList.remove('dragover');return;}dragDepth=Math.max(0,dragDepth-1);if(!dragDepth)document.body.classList.remove('dragover');});
addEventListener('drop',e=>{if(document.body.classList.contains('authed')&&assetsOpen()&&!settingsOpen()&&!assetEditorOpen()){
  dragDepth=0;document.body.classList.remove('dragover');
  const dz=document.getElementById('assetdrop');
  if(dz&&dz.contains(e.target))return;
  const files=(e.dataTransfer&&e.dataTransfer.files&&typeof e.dataTransfer.files[Symbol.iterator]==='function')?[...e.dataTransfer.files]:[]; /* jsPasteDropGuard */
  if(files.length){e.preventDefault();uploadAssetFiles(files);clog('asset drop files '+files.length);}return;}
 if(!document.body.classList.contains('authed')||modalOpen()){dragDepth=0;document.body.classList.remove('dragover');clog('drop not-authed-or-modal blocked'+errReason({error:'未ログインまたはモーダル表示中です',error_code:'busy'}));return;} /* jsDropGuardReason */
 dragDepth=0;document.body.classList.remove('dragover');
 const files=(e.dataTransfer&&e.dataTransfer.files&&typeof e.dataTransfer.files[Symbol.iterator]==='function')?[...e.dataTransfer.files]:[]; /* jsPasteDropGuard */
 if(!files.length){clog('drop no-file blocked'+errReason({error:'ドロップされたファイルがありません',error_code:'validation'}));return;} /* jsDropGuardReason */
 e.preventDefault();uploadFiles(files);clog('drop files '+files.length);});
// 音声入力（Web Speech API）
let recog=null,recording=false,voiceBase='',voiceFinal='',voiceDiscard=false,lastVoiceValue='';
function voiceStatus(msg,info){if(msg)clog('voice: '+msg);}
function voiceResize(){autoChatHeight();}
function setRecordingUI(on){recording=on;const b=document.getElementById('micbtn');if(!b){clog('mic button no-elem missing'+errReason({error:'マイクボタンがありません',error_code:'validation'}));return;} /* jsButtonMissingReason */
 b.classList.toggle('recording',on);b.setAttribute('aria-pressed',on?'true':'false');
 b.title=on?'停止':'音声入力';b.setAttribute('aria-label',on?'音声入力を停止':'音声入力');}
function stopVoice(discard){if(discard)voiceDiscard=true;if(recog){try{recog.stop();}catch(e){clog('voice stop stop-error'+errReason(e));}} /* jsMiscSilentReason */setRecordingUI(false);}
function toggleVoice(){
 if(recording){stopVoice();return;}
 const SR=window.SpeechRecognition||window.webkitSpeechRecognition;
 if(!SR){clog('voice input unsupported blocked'+errReason({error:'音声認識に未対応のブラウザです',error_code:'speech_unsupported'})) /* jsVoiceUnsupportedReason */;return;}
 const cm=document.getElementById('chatmsg');
 voiceBase=cm.value;voiceFinal='';
 recog=new SR();
 voiceDiscard=false;lastVoiceValue=cm.value;
 recog.lang='ja-JP';recog.interimResults=true;recog.continuous=true;recog.maxAlternatives=1;
 recog.onstart=()=>{setRecordingUI(true);clog('voice input start');};
 recog.onresult=ev=>{let interim=''; /* jsVoiceResultGuard: missing alternative/transcript must not crash voice input */
  const _res=(ev&&ev.results&&typeof ev.results.length==='number')?ev.results:[];
  for(let i=(Number.isInteger(ev&&ev.resultIndex)&&ev.resultIndex>0?ev.resultIndex:0);i<_res.length;i++){const r=_res[i];const _tr=(r&&r[0]&&typeof r[0].transcript==='string')?r[0].transcript:''; /* jsVoiceResultGuard */
   if(r&&r.isFinal)voiceFinal+=_tr;else interim+=_tr;}
  cm.value=voiceBase+voiceFinal+interim;lastVoiceValue=cm.value;voiceResize();};
 recog.onerror=ev=>{const err=(ev&&typeof ev.error==='string'&&ev.error)?ev.error:'理由不明'; /* jsVoiceInputReason jsVoiceResultGuard */
  clog('voice input recognition-error'+errReason({error:err,error_code:'speech_recognition'}));
  if(err!=='aborted')voiceStatus('音声入力エラー: '+err,true);}; /* jsVoiceInputReason */
 recog.onend=()=>{const was=recording;setRecordingUI(false);recog=null;
  const cm2=document.getElementById('chatmsg');
  if(!voiceDiscard&&cm2.value===lastVoiceValue)cm2.value=voiceBase+voiceFinal;
  voiceDiscard=false;voiceResize();
  if(was){if(!voiceFinal)clog('voice input no-input blocked'+errReason({error:'音声が入力されませんでした',error_code:'no_input'})); /* jsVoiceNoInputReason */voiceStatus(voiceFinal?'':'音声が入力されませんでした。'+errReason({error:'音声が入力されませんでした',error_code:'no_input'}),true);
   if(voiceFinal)setTimeout(()=>voiceStatus(''),2000);}
  if(!modalOpen())cm2.focus();clog('voice input end');};
 try{recog.start();}catch(e){clog('voice input start start-error'+errReason(e));voiceStatus('音声入力を開始できませんでした'+errReason(e),true); /* jsVoiceFailReason */setRecordingUI(false);recog=null;}
}
(function(){const SR=window.SpeechRecognition||window.webkitSpeechRecognition;
 if(!SR){const b=document.getElementById('micbtn');
  if(b){b.classList.add('unsupported');b.title='音声入力';}}})();
let imgTarget=null;
function openImgMenu(ev,el){if(!ev||typeof ev.preventDefault!=='function'||!el||typeof el!=='object'){clog('image menu invalid blocked'+errReason({error:'対象画像が不正です',error_code:'validation'}));return;} /* jsImgMenuGuardReason jsImgMenuGuard: tampered event/target must not crash menu */ev.preventDefault();if(typeof ev.stopPropagation==='function')ev.stopPropagation();imgTarget=el;const m=document.getElementById('imgmenu');
 m.style.display='block';
 const x=Math.min(Number.isFinite(ev.clientX)?ev.clientX:8,innerWidth-220),y=Math.min(Number.isFinite(ev.clientY)?ev.clientY:8,innerHeight-120); /* jsImgMenuGuard */
 m.style.left=Math.max(8,x)+'px';m.style.top=Math.max(8,y)+'px';}
document.addEventListener('click',e=>{const m=document.getElementById('imgmenu');
 if(m&&!m.contains(e.target))m.style.display='none';});
async function copyImage(){document.getElementById('imgmenu').style.display='none';if(!imgTarget){clog('image copy no-target blocked'+errReason({error:'対象画像がありません',error_code:'no_target'}));return;} /* jsImgMenuReason */
 try{if(typeof imgTarget.src!=='string'||!imgTarget.src)throw{error:'対象画像URLがありません',error_code:'no_target'}; /* jsImgMenuReason jsImgMenuGuard */const r=await fetch(imgTarget.src);if(!r.ok)throw{error:'画像取得失敗 HTTP '+r.status,error_code:'http_'+r.status,status:r.status}; /* jsClipboardReason */let blob=await r.blob();if(!blob)throw{error:'画像データなし（blobなし）',error_code:'export_failed'}; /* jsClipboardReason */
  if(blob.type!=='image/png'){if(typeof createImageBitmap!=='function')throw{error:'画像変換に未対応のブラウザです',error_code:'bitmap_unsupported'}; /* jsClipboardReason jsClipboardGuard */const bmp=await createImageBitmap(blob);if(!bmp||!(bmp.width>0)||!(bmp.height>0))throw{error:'画像変換失敗（寸法なし）',error_code:'bitmap_failed'}; /* jsClipboardReason jsClipboardGuard */
   const scale=Math.min(1,4096/Math.max(bmp.width,bmp.height));
   const cv=document.createElement('canvas');cv.width=Math.max(1,Math.round(bmp.width*scale));cv.height=Math.max(1,Math.round(bmp.height*scale));
   const _ctx=cv.getContext('2d');if(!_ctx)throw{error:'画像コピー用canvas取得失敗',error_code:'canvas_failed'} /* jsBadResponseReason */;_ctx.drawImage(bmp,0,0,cv.width,cv.height); /* jsClipboardGuard */
   blob=await new Promise(res=>cv.toBlob(res,'image/png'));if(!blob)throw{error:'コピー用画像書き出し失敗（blobなし）',error_code:'export_failed'};} /* jsClipboardReason jsImgMenuGuard */
  if(!navigator.clipboard||typeof navigator.clipboard.write!=='function'||typeof ClipboardItem!=='function')throw{error:'クリップボードに未対応です（HTTPS/対応ブラウザが必要）',error_code:'clipboard_unsupported'}; /* jsClipboardReason jsClipboardGuard */await navigator.clipboard.write([new ClipboardItem({'image/png':blob})]);
  clog('image copied');
 }catch(e){clog('image copy copy-error'+errReason(e));}}
function downloadImage(){document.getElementById('imgmenu').style.display='none';if(!imgTarget||typeof imgTarget.src!=='string'||!imgTarget.src){clog('image download download-error'+errReason({error:'対象画像URLがありません',error_code:'no_target'}));return;} /* jsImgMenuReason jsImgMenuGuard */
 const a=document.createElement('a');const _nm=(imgTarget.dataset&&typeof imgTarget.dataset.name==='string'&&imgTarget.dataset.name)?imgTarget.dataset.name:'image.png'; /* jsImgMenuGuard */
 a.href=imgTarget.src+(imgTarget.src.includes('?')?'&':'?')+'dl=1&name='+encodeURIComponent(_nm);
 a.download=_nm;document.body.appendChild(a);a.click();a.remove();}

let saveAssetBusy=false; // saveAssetBusy
async function saveAsset(){document.getElementById('imgmenu').style.display='none';if(!imgTarget){clog('asset save no-target blocked'+errReason({error:'対象画像がありません',error_code:'no_target'}));return;} /* jsImgMenuReason */if(saveAssetBusy){clog('asset save busy blocked'+errReason({error:'アセット保存中です',error_code:'busy'})) /* jsAssetSaveBusyReason */;return;}
 const name=prompt('アセット名（無しでも可）','');if(name===null){clog('asset save prompt-cancelled'+errReason({error:'名前入力がキャンセルされました',error_code:'cancelled'}));return;} /* jsImgMenuGuardReason */
 saveAssetBusy=true;
 try{const j=await api('asset_save',{method:'POST',body:JSON.stringify({image_id:(imgTarget.dataset&&typeof imgTarget.dataset.id==='string'?imgTarget.dataset.id:''),chat_id: /* jsImgMenuGuard */strictIntStr(imgTarget.dataset.chat)||0 /* jsAssetNumStrict: dataset chat '1.9' must not attach to chat 1 */,name:name})});
  clog('asset saved '+(typeof j.hash==='string'?j.hash:'').slice(0,12) /* jsAssetHashTypeSafe: object hash must not log [object Object] */);}catch(e){clog('asset save request-error'+errReason(e));}finally{saveAssetBusy=false;}}
let assetUploadBusy=false; // assetUploadBusy: parallel drops must not duplicate
async function uploadAssetFiles(files){
 if(assetUploadBusy){clog('asset upload busy blocked'+errReason({error:'アセットアップロード中です',error_code:'busy'}));return;} /* jsBusyReason */assetUploadBusy=true;
 try{
 let ok=0;
 for(const f of (files&&typeof files[Symbol.iterator]==='function'?[...files]:[])){ /* jsUploadAssetFilesGuard: null file / non-string type must not crash asset upload */
  if(!f||typeof f!=='object'||typeof f.type!=='string'||!f.type.startsWith('image/')||!(typeof f.size==='number'&&Number.isFinite(f.size)&&f.size>0)){clog('asset upload not-image blocked: '+(f&&typeof f.name==='string'?f.name:'')+errReason({error:'画像ファイルではありません',error_code:'validation'})) /* jsAssetUploadGuardReason */;continue;} /* jsUploadAssetFilesGuard */
  if(f.size>20*1024*1024){clog('asset upload too-large blocked: '+(typeof f.name==='string'?f.name:'')+errReason({error:'20MBを超えています',error_code:'validation'})) /* jsAssetUploadGuardReason */;continue;} /* jsUploadAssetFilesGuard */
  const fd=new FormData();fd.append('file',f);
  try{const r=await fetchWithTimeout('?api=asset_upload',{method:'POST',headers:{'X-CSRF':csrf},body:fd});
   const j=await r.json().catch(pe=>({__parseError:pe}));if(!r.ok)throw (j&&typeof j.error==='string'&&j.error)?j:{error:'HTTP '+r.status+(j&&j.__parseError?'（応答JSON解析失敗: '+String(j.__parseError&&j.__parseError.message||j.__parseError).slice(0,120)+'）':''),error_code:'http_'+r.status,status:r.status}; /* jsUploadParseReason jsUploadHttpReason */ok++;
   clog('asset added '+(typeof j.hash==='string'?j.hash:'').slice(0,12) /* jsAssetHashTypeSafe: object hash must not log [object Object] */);
  }catch(e){clog('asset upload request-error: '+(typeof f.name==='string'?f.name:'')+errReason(e)); /* jsUploadAssetFilesGuard */}
 }
 if(ok)renderAssets();
 }finally{assetUploadBusy=false;}
}
function assetsOpen(){const el=document.getElementById('assets');return el&&el.style.display!=='none';}
(function(){const dz=document.getElementById('assetdrop'),inp=document.getElementById('assetinput');if(!dz||!inp){clog('asset drop bind bind-error'+errReason({error:'アセット追加欄がありません',error_code:'validation'}));return;} /* jsBindGuardReason */
 dz.addEventListener('click',()=>inp.click());
 dz.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();inp.click();}});
 inp.addEventListener('change',e=>{uploadAssetFiles(e.target.files);e.target.value='';});
 for(const ev of['dragenter','dragover'])dz.addEventListener(ev,e=>{e.preventDefault();dz.classList.add('over');});
 for(const ev of['dragleave','drop'])dz.addEventListener(ev,e=>{e.preventDefault();dz.classList.remove('over');});
 dz.addEventListener('drop',e=>{const files=(e.dataTransfer&&e.dataTransfer.files&&typeof e.dataTransfer.files[Symbol.iterator]==='function')?[...e.dataTransfer.files]:[]; /* jsPasteDropGuard */if(files.length)uploadAssetFiles(files);});
})();

// ---- movie edit mode ----
let meData={title:'',aspect:'16:9',cuts:[]},meSel=0,meAssets=[],mePlaying=false,meTimer=null,meStartAt=0,meElapsed=0,meDirtyFlag=false,mePid=0,meLoadSeq=0,meLoaded=false;
const ME_PATTERNS=[
 {id:'cut',label:'カット',group:'基本',icon:'clip-path:inset(0 0 0 100%)'},
 {id:'fade',label:'フェード',group:'基本',icon:'opacity:.55'},
 {id:'dip-black',label:'黒フェード',group:'基本',icon:'background:#000;opacity:.65'},
 {id:'dip-white',label:'白フェード',group:'基本',icon:'background:#fff;opacity:.8'},
 {id:'wipe-left',label:'ワイプ ←',group:'ワイプ',icon:'clip-path:inset(0 45% 0 0)'},
 {id:'wipe-right',label:'ワイプ →',group:'ワイプ',icon:'clip-path:inset(0 0 0 45%)'},
 {id:'wipe-up',label:'ワイプ ↑',group:'ワイプ',icon:'clip-path:inset(45% 0 0 0)'},
 {id:'wipe-down',label:'ワイプ ↓',group:'ワイプ',icon:'clip-path:inset(0 0 45% 0)'},
 {id:'wipe-diagonal',label:'斜めワイプ',group:'ワイプ',icon:'clip-path:polygon(0 0,110% 0,0 110%)'},
 {id:'wipe-center-h',label:'両開き横',group:'ワイプ',icon:'clip-path:inset(0 25% 0 25%)'},
 {id:'wipe-center-v',label:'両開き縦',group:'ワイプ',icon:'clip-path:inset(25% 0 25% 0)'},
 {id:'wipe-clock',label:'時計回り',group:'ワイプ',icon:'clip-path:polygon(50% 50%,50% 0,100% 0,100% 55%)'},
 {id:'iris-circle',label:'円形アイリス',group:'アイリス',icon:'clip-path:circle(38% at 50% 50%)'},
 {id:'iris-diamond',label:'ひし形',group:'アイリス',icon:'clip-path:polygon(50% 4%,88% 50%,50% 96%,12% 50%)'},
 {id:'iris-box',label:'四角アイリス',group:'アイリス',icon:'clip-path:inset(22% 28%)'},
 {id:'slide-left',label:'プッシュ ←',group:'スライド・ズーム',icon:'transform:translateX(45%)'},
 {id:'slide-right',label:'プッシュ →',group:'スライド・ズーム',icon:'transform:translateX(-45%)'},
 {id:'slide-up',label:'プッシュ ↑',group:'スライド・ズーム',icon:'transform:translateY(45%)'},
 {id:'slide-down',label:'プッシュ ↓',group:'スライド・ズーム',icon:'transform:translateY(-45%)'},
 {id:'zoom-in',label:'ズームイン',group:'スライド・ズーム',icon:'transform:scale(.55);opacity:.85'},
 {id:'zoom-out',label:'ズームアウト',group:'スライド・ズーム',icon:'transform:scale(1.35);opacity:.7'}];
const ME_TRANS_LABEL={};for(const p of ME_PATTERNS)ME_TRANS_LABEL[p.id]=p.label;
let meWipeAnim=0;
function meRenderWipeMenu(sel){const el=document.getElementById('me_wipe_menu');if(!el){clog('wipe menu render no-elem blocked'+errReason({error:'ワイプメニュー欄がありません',error_code:'validation'}));return;} /* jsMiscElemReason */let h='',g='';
 for(const p of ME_PATTERNS){if(p.group!==g){if(g)h+='</div>';g=p.group;h+='<div class="mewipegroup">'+esc(g)+'</div><div class="mewipetiles">';}
  h+='<button type="button" role="option" aria-selected="'+(p.id===sel)+'" class="mewipetile'+(p.id===sel?' sel':'')+'" title="'+esc(p.label)+'" onclick=\"mePickWipe('+jsq(p.id)+')\"><span class="mewipeicon"><i style="'+p.icon+'"></i></span>'+esc(p.label)+'</button>';}
 el.innerHTML=h+'</div>';}
function mePickWipe(id){meField('transition',id);mePreviewWipe();}
function mePreviewWipe(){cancelAnimationFrame(meWipeAnim);clearTimeout(meWipeAnim);
 if(!Array.isArray(meData.cuts)||!Number.isInteger(meSel)||meSel<0||meSel>=meData.cuts.length-1){clog('wipe preview no-next blocked'+errReason({error:'次のカットがありません',error_code:'validation'}));return;} /* jsMeFieldGuardReason jsMeCutsNullGuard */
 const c=meData.cuts[meSel];if(!c||typeof c!=='object'||c.transition==='cut'||!(meDur(c.transition_sec)>0)){clog('wipe preview invalid blocked'+errReason({error:'ワイプ対象カット／遷移時間が不正です',error_code:'validation'}));return;} /* jsWipePreviewReason jsMovieNumStrict */
 const dur=Math.min(meDur(c.duration),meDur(c.transition_sec))*1000,t0=performance.now(); /* jsMovieNumStrict: string/bool cut values must not drive wipe timing */
 const step=t=>{const p=Math.min(1,(t-t0)/dur);meRenderStage(meSel,p);
  if(p<1)meWipeAnim=requestAnimationFrame(step);
  else meWipeAnim=setTimeout(()=>meRenderStage(meSel,0),300);};
 meWipeAnim=requestAnimationFrame(step);}
function meDefaultCut(){return{id:uniqueId('cut'),asset:'',duration:2,transition:'cut',transition_sec:0.5,dialogue:'',dialogue_pos:'bottom',dialogue_color:'#ffffff',dialogue_bg:'#000000',dialogue_bg_opacity:0.55,dialogue_size:28,dialogue_font:'',dialogue_shadow:false,dialogue_shadow_color:'#000000',dialogue_outline:false,dialogue_outline_color:'#000000'};}
function meDialogueFx(c){/* dialogueShadowOutline: same fixed formula as MagiMovie.tsx (font-size relative) */
 const fs=Number.isFinite(strictNum(c.dialogue_size))?Math.max(12,Math.min(72,Math.round(strictNum(c.dialogue_size)))):28;
 const hex=v=>(typeof v==='string'&&/^#[0-9a-f]{6}$/i.test(v))?v:'#000000';
 const ow=Math.max(1,Math.round(fs*0.045)),off=Math.max(2,Math.round(fs*0.06)),parts=[];
 if(c.dialogue_outline===true){const col=hex(c.dialogue_outline_color);for(const[dx,dy]of[[ow,0],[-ow,0],[0,ow],[0,-ow],[ow,ow],[-ow,-ow],[ow,-ow],[-ow,ow]])parts.push(dx+'px '+dy+'px 0 '+col);}
 if(c.dialogue_shadow===true){const col=hex(c.dialogue_shadow_color);parts.push(off+'px '+off+'px '+off+'px '+col);}
 return{textShadow:parts.length?parts.join(','):'',stroke:c.dialogue_outline===true?(Math.max(1,Math.round(ow*0.7))+'px '+hex(c.dialogue_outline_color)):''};}
function meDur(v){const n=strictNum(v);return Number.isFinite(n)?Math.max(0,Math.min(60,n)):0;} /* meRangeStrict jsMovieNumStrict: '0x2'/true durations are corrupt, not 2/1 seconds */
function meTotal(){return (Array.isArray(meData.cuts)?meData.cuts:[]).reduce((a,c)=>a+meDur(c&&typeof c==='object'?c.duration:0),0);} /* jsMeCutsNullGuard: non-array/null cuts must not crash total */ /* meRangeStrict */
function meDirty(){meDirtyFlag=true;const m=document.getElementById('me_msg');if(m)m.textContent='未保存';}
function meHexRgb(h){const m=/^#([0-9a-f]{6})$/i.exec(h||'');if(!m)return'0,0,0';const n=parseInt(m[1],16);return((n>>16)&255)+','+((n>>8)&255)+','+(n&255);}
async function openMovieEdit(){mePid=currentProjectId??0;const seq=++meLoadSeq;meLoaded=false;
 meData={title:'',aspect:'16:9',cuts:[]};meAssets=[];
 document.getElementById('movieedit').style.display='block';document.getElementById('moviebackdrop').style.display='block';
 try{const j=await api('movie_edit&pid='+mePid);if(seq!==meLoadSeq)return;meData=(j.movie_edit&&typeof j.movie_edit==='object')?j.movie_edit:{title:'',aspect:'16:9',cuts:[]};meLoaded=true;const _msf=document.getElementById('set_movie_subtitle_font');if(_msf)_msf.value=(['notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'].includes(j.movie_subtitle_font))?j.movie_subtitle_font:''; /* jsNotoMeLoadAllowlist */}catch(e){if(seq!==meLoadSeq)return;clog('movie_edit load request-error'+errReason(e));}
 if(!Array.isArray(meData.cuts)||!meData.cuts.length)meData.cuts=[meDefaultCut(),meDefaultCut(),meDefaultCut()];
 meSel=0;meDirtyFlag=false;document.getElementById('me_msg').textContent='';
 try{const j=await api('assets');if(seq!==meLoadSeq)return;meAssets=(Array.isArray(j.assets)?j.assets:[]).filter(a=>a&&typeof a.hash==='string'&&/^[a-f0-9]{64}$/.test(a.hash) /* jsAssetHashStringGuard: object hash toString must not pass as asset id */);}catch(e){clog('movie assets load request-error'+errReason(e));meAssets=[];} /* jsMovieFailReason */ meRender();}
function closeMovieEdit(){meLoadSeq++;meRenderSeq++;clearInterval(meRenderTimer);meLoaded=false;meStop();document.getElementById('movieedit').style.display='none';document.getElementById('moviebackdrop').style.display='none';
 if(pendingReload){pendingReload=false;requestReload();}}
function meAspectChange(){meData.aspect=document.getElementById('me_aspect').value;meDirty();meRenderStage(meSel,0);}
function meRender(){document.getElementById('me_title').value=typeof meData.title==='string'?meData.title:''; /* jsMeRenderFieldStrict: object title/dialogue must not fill [object Object] */
 document.getElementById('me_aspect').value=['16:9','9:16','1:1','4:3','3:4','21:9'].includes(meData.aspect)?meData.aspect:'16:9'; /* jsMeRenderFieldStrict */
 if(!Array.isArray(meData.cuts))meData.cuts=[]; /* jsMeCutsNullGuard */document.getElementById('me_total').textContent='全'+meData.cuts.length+'カット / '+meTotal().toFixed(1)+'秒';
 const tl=document.getElementById('metimeline');
 tl.innerHTML=meData.cuts.map((c0,i)=>{const c=(c0&&typeof c0==='object')?c0:{}; /* jsMeCutsNullGuard: null cut must not crash timeline */return '<button type="button" class="mecut'+(i===meSel?' sel':'')+'" onclick="meSelect('+i+')">'
  +'<span class="methumb">'+(/^[a-f0-9]{64}$/.test(c.asset||'')?'<img src="?api=asset_image&hash='+c.asset+'" alt="">':'カット '+(i+1))+'</span>'
  +'<span class="memeta">#'+(i+1)+' '+meDur(c.duration).toFixed(1)+'秒<br>' /* meRangeStrict */+esc(Object.prototype.hasOwnProperty.call(ME_TRANS_LABEL,c.transition)?ME_TRANS_LABEL[c.transition]:'カット') /* jsMeTransTypeSafe: constructor transition must not render function */+(typeof c.dialogue==='string'&&c.dialogue?'<br>'+esc(c.dialogue.slice(0,18)):'') /* jsMeTransTypeSafe */+'</span></button>';}).join(''); /* jsMeCutsNullGuard */ /* meRenderTypeSafe: non-string dialogue / NaN duration must not break the timeline */
 const c=meData.cuts[meSel]||meDefaultCut();
 const asel=document.getElementById('me_asset');
 asel.innerHTML='<option value="">なし</option>'+(Array.isArray(meAssets)?meAssets:[]).filter(a=>a&&typeof a==='object'&&typeof a.hash==='string').map(a=>'<option value="'+esc(a.hash)+'">'+esc(typeof a.name==='string'&&a.name?a.name:a.hash.slice(0,8))+'</option>').join(''); /* jsMeAssetElemSafe: null asset / object name must not break movie editor */
 asel.value=(typeof c.asset==='string'&&/^[a-f0-9]{64}$/.test(c.asset))?c.asset:''; /* jsMeRenderFieldStrict */
 document.getElementById('me_duration').value=Math.max(0.5,meDur(c.duration)||2); /* jsMeRenderFieldStrict */
 document.getElementById('me_dur_val').textContent=meDur(c.duration).toFixed(1)+'秒'; /* meRangeStrict */ /* meRenderTypeSafe */
 meRenderWipeMenu(c.transition);
 document.getElementById('me_transition_sec').value=Number.isFinite(strictNum(c.transition_sec))?Math.max(0,Math.min(3,strictNum(c.transition_sec))):0.5; /* jsMeRenderFieldStrict */
 document.getElementById('me_trans_val').textContent=(Number.isFinite(strictNum(c.transition_sec))?Math.max(0,Math.min(3,strictNum(c.transition_sec))):0) /* jsMovieNumStrict */.toFixed(1)+'秒'; /* meRangeStrict */ /* meRenderTypeSafe */
 document.getElementById('me_dialogue').value=typeof c.dialogue==='string'?c.dialogue:''; /* jsMeRenderFieldStrict */
 document.getElementById('me_dialogue_font').value=(c.dialogue_font==='standard'||['notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'].includes(c.dialogue_font))?c.dialogue_font:''; /* jsNotoMeLoadAllowlist: tampered dialogue_font must fall back to subtitle setting */ ensureNotoCss(document.getElementById('me_dialogue_font').value);
 document.getElementById('me_dialogue_pos').value=['bottom','top','center','bottom-left','bottom-right','top-left','top-right'].includes(c.dialogue_pos)?c.dialogue_pos:'bottom'; /* jsMeRenderFieldStrict */
 document.getElementById('me_dialogue_color').value=(typeof c.dialogue_color==='string'&&/^#[0-9a-f]{6}$/i.test(c.dialogue_color))?c.dialogue_color:'#ffffff'; /* jsMeRenderFieldStrict */
 document.getElementById('me_dialogue_shadow').checked=c.dialogue_shadow===true; /* dialogueShadowOutline */
 document.getElementById('me_dialogue_shadow_color').value=(typeof c.dialogue_shadow_color==='string'&&/^#[0-9a-f]{6}$/i.test(c.dialogue_shadow_color))?c.dialogue_shadow_color:'#000000';
 document.getElementById('me_dialogue_outline').checked=c.dialogue_outline===true;
 document.getElementById('me_dialogue_outline_color').value=(typeof c.dialogue_outline_color==='string'&&/^#[0-9a-f]{6}$/i.test(c.dialogue_outline_color))?c.dialogue_outline_color:'#000000';
 document.getElementById('me_dialogue_bg').value=(typeof c.dialogue_bg==='string'&&/^#[0-9a-f]{6}$/i.test(c.dialogue_bg))?c.dialogue_bg:'#000000'; /* jsMeRenderFieldStrict */
 document.getElementById('me_dialogue_bg_opacity').value=Number.isFinite(strictNum(c.dialogue_bg_opacity))?Math.max(0,Math.min(1,strictNum(c.dialogue_bg_opacity))):0.55; /* jsMeRenderFieldStrict */
 document.getElementById('me_op_val').textContent=Math.round((Number.isFinite(strictNum(c.dialogue_bg_opacity))?Math.max(0,Math.min(1,strictNum(c.dialogue_bg_opacity))):0.55)*100) /* jsMovieNumStrict */+'%'; /* meOpacityFiniteSafe: NaN opacity must not render NaN% */
 document.getElementById('me_dialogue_size').value=Number.isFinite(strictNum(c.dialogue_size))?Math.max(12,Math.min(72,Math.round(strictNum(c.dialogue_size)))):28; /* jsMeRenderFieldStrict */
 document.getElementById('me_size_val').textContent=(Number.isFinite(strictNum(c.dialogue_size))?Math.max(12,Math.min(72,Math.round(strictNum(c.dialogue_size)))):28) /* jsMovieNumStrict */+'px'; /* meRangeStrict */ /* meOpacityFiniteSafe */
 meRenderStage(meSel,0);meClock(mePlaying?meElapsed:meCutStart(meSel));}
function meCutStart(i){let t=0;const _cuts=Array.isArray(meData.cuts)?meData.cuts:[]; /* jsMeCutsNullGuard */for(let k=0;k<(Number.isInteger(i)&&i>0?Math.min(i,_cuts.length):0);k++)t+=meDur(_cuts[k]&&typeof _cuts[k]==='object'?_cuts[k].duration:0);return t;} /* meRangeStrict */
function meLayer(el,c){el.innerHTML=c&&/^[a-f0-9]{64}$/.test(c.asset||'')?'<img src="?api=asset_image&hash='+c.asset+'" alt="">':'';}
function meRenderStage(i,wipeP){const stage=document.getElementById('mestage');if(!stage){clog('movie stage no-elem blocked'+errReason({error:'プレビュー欄がありません',error_code:'validation'}));return;} /* jsMePollGuardReason */
 const parts=String(meData.aspect||'16:9').split(':');const ar=(strictNumStr(parts[0])||16)/(strictNumStr(parts[1])||9); /* jsMovieNumStrict: tampered aspect must not yield Infinity stage width */
 stage.style.aspectRatio=ar;stage.style.width=ar>=1?'100%':'min(100%,'+Math.round(46*ar)+'dvh)';
 const _cuts=Array.isArray(meData.cuts)?meData.cuts:[];const _i=(Number.isInteger(i)&&i>=0&&i<_cuts.length)?i:0; /* jsMeCutsNullGuard: tampered index/null cut must not crash stage */const c=(_cuts[_i]&&typeof _cuts[_i]==='object')?_cuts[_i]:{},n=(_cuts[_i+1]&&typeof _cuts[_i+1]==='object')?_cuts[_i+1]:null;i=_i;
 const a=document.getElementById('me_layer_a'),b=document.getElementById('me_layer_b');
 meLayer(a,c);
 document.getElementById('me_cutno').textContent='カット '+(i+1)+' / '+_cuts.length; /* jsMeCutsNullGuard */
 let dlg=c;
 a.style.opacity='1';a.style.transform='none';stage.style.background='';
 if(n&&wipeP>0&&c.transition!=='cut'){meLayer(b,n);b.style.display='block';
  const q=Math.max(0,Math.min(1,wipeP)),p=q*100,t=c.transition;
  b.style.opacity='1';b.style.clipPath='none';b.style.transform='none';
  if(t==='fade')b.style.opacity=q;
  else if(t==='dip-black'||t==='dip-white'){stage.style.background=t==='dip-black'?'#000':'#fff';
   a.style.opacity=q<0.5?1-q*2:0;b.style.opacity=q<0.5?0:(q-0.5)*2;}
  else if(t==='wipe-left')b.style.clipPath='inset(0 '+(100-p)+'% 0 0)';
  else if(t==='wipe-right')b.style.clipPath='inset(0 0 0 '+(100-p)+'%)';
  else if(t==='wipe-up')b.style.clipPath='inset('+(100-p)+'% 0 0 0)';
  else if(t==='wipe-down')b.style.clipPath='inset(0 0 '+(100-p)+'% 0)';
  else if(t==='wipe-diagonal')b.style.clipPath='polygon(0 0,'+(p*2)+'% 0,0 '+(p*2)+'%)';
  else if(t==='wipe-center-h')b.style.clipPath='inset(0 '+(50-p/2)+'% 0 '+(50-p/2)+'%)';
  else if(t==='wipe-center-v')b.style.clipPath='inset('+(50-p/2)+'% 0 '+(50-p/2)+'% 0)';
  else if(t==='wipe-clock'){let pts='50% 50%';const steps=Math.max(1,Math.ceil(q*24));
   for(let k=0;k<=steps;k++){const ang=(-90+360*q*k/steps)*Math.PI/180;
    pts+=','+(50+80*Math.cos(ang)).toFixed(1)+'% '+(50+80*Math.sin(ang)).toFixed(1)+'%';}
   b.style.clipPath='polygon('+pts+')';}
  else if(t==='iris-circle')b.style.clipPath='circle('+(q*75)+'% at 50% 50%)';
  else if(t==='iris-diamond')b.style.clipPath='polygon(50% '+(50-q*75)+'%,'+(50+q*75)+'% 50%,50% '+(50+q*75)+'%,'+(50-q*75)+'% 50%)';
  else if(t==='iris-box')b.style.clipPath='inset('+(50-p/2)+'% '+(50-p/2)+'%)';
  else if(t==='slide-left'){b.style.transform='translateX('+((1-q)*100)+'%)';a.style.transform='translateX('+(-q*100)+'%)';}
  else if(t==='slide-right'){b.style.transform='translateX('+(-(1-q)*100)+'%)';a.style.transform='translateX('+(q*100)+'%)';}
  else if(t==='slide-up'){b.style.transform='translateY('+((1-q)*100)+'%)';a.style.transform='translateY('+(-q*100)+'%)';}
  else if(t==='slide-down'){b.style.transform='translateY('+(-(1-q)*100)+'%)';a.style.transform='translateY('+(q*100)+'%)';}
  else if(t==='zoom-in'){b.style.transform='scale('+(0.55+0.45*q)+')';b.style.opacity=Math.min(1,q*2);}
  else if(t==='zoom-out'){b.style.transform='scale('+(1.6-0.6*q)+')';b.style.opacity=Math.min(1,q*2);}
  if(wipeP>=0.5)dlg=n;
 }else{b.style.display='none';b.style.clipPath='none';b.style.opacity='1';b.style.transform='none';}
 const d=document.getElementById('medialogue');
 if(dlg&&dlg.dialogue){d.style.display='block';d.textContent=dlg.dialogue;
  d.className='pos-'+(['bottom','top','center','bottom-left','bottom-right','top-left','top-right'].includes(dlg.dialogue_pos)?dlg.dialogue_pos:'bottom'); /* jsDialoguePosAllowlist: tampered pos must not inject classes */ d.id='medialogue';
  d.style.color=dlg.dialogue_color;d.style.fontSize=dlg.dialogue_size+'px';{const _sub=document.getElementById('set_movie_subtitle_font')?.value||'';const _df=(dlg.dialogue_font==='standard')?'':(['notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'].includes(dlg.dialogue_font)?dlg.dialogue_font:(['notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho'].includes(_sub)?_sub:'')); /* jsNotoPreviewAllowlist: invalid dialogue_font falls back to subtitle font */ if(_df)ensureNotoCss(_df); /* jsNotoPreviewAllowlist */ d.style.fontFamily=notoFontStack(_df)||"'Hiragino Kaku Gothic ProN','Yu Gothic',Meiryo,sans-serif";d.style.fontWeight='700';}
  d.style.background='rgba('+meHexRgb(dlg.dialogue_bg)+','+(Number.isFinite(strictNum(dlg.dialogue_bg_opacity))?Math.max(0,Math.min(1,strictNum(dlg.dialogue_bg_opacity))):0.55)+')'; /* jsMovieNumStrict */
  {const _fx=meDialogueFx(dlg);d.style.textShadow=_fx.textShadow;d.style.webkitTextStroke=_fx.stroke;} /* dialogueShadowOutline: editor preview mirrors the render */
 }else d.style.display='none';}
function meClock(t){const total=meTotal();t=(Number.isFinite(t)&&t>0)?Math.min(t,total):0; /* jsMeTickStrict: NaN/Infinity elapsed must not render NaN clock/progress */
 document.getElementById('me_clock').textContent=t.toFixed(1)+' / '+total.toFixed(1)+'秒';
 document.getElementById('meprogress_fill').style.width=(total>0?Math.min(100,t/total*100):0)+'%';}
function meSelect(i){if(!Number.isInteger(i)||!Array.isArray(meData.cuts)||!meData.cuts.length){clog('movie cut select invalid blocked'+errReason({error:'カット指定が不正です',error_code:'validation'}));return;} /* jsMeSelectMoveStrict jsMeSelectGuardReason: NaN/object index must not poison meSel */meStop();meSel=Math.max(0,Math.min(meData.cuts.length-1,i));meRender();}
function meField(k,v){const c=meData.cuts[meSel];if(!c){clog('movie field no-cut blocked'+errReason({error:'対象カットがありません',error_code:'validation'}));return;} /* jsMeFieldGuardReason jsMeFieldGuard: NaN/string/bool field values must not poison the cut or serialize as null */
 const _def={duration:2,transition_sec:0.5,dialogue_bg_opacity:0.55,dialogue_size:28}; /* jsMeFieldGuard */
 if(k in _def)v=Number.isFinite(strictNum(v))?strictNum(v):_def[k]; /* jsMeFieldNumStrict */
 const _allow={dialogue_font:['','standard',...['notosansjp','notoserifjp','notosansmono','notosans','notoserif','notosansmonocjkjp','zenmarugothic','mplusrounded','kosugimaru','hachimarupop','mochiypopone','kiwimaru','yuseimagic','kaiseidecol','mplus1p','bizudpgothic','delagothicone','darumadrop','dotgothic16','kleeone','yomogi','zenkurenaido','yujisyuku','yujiboku','yujimai','newtegomin','reggaeone','rampartone','shipporiminchob1','zenoldmincho']],dialogue_pos:['bottom','top','center','bottom-left','bottom-right','top-left','top-right']}; /* jsMeFieldAllowlist: tampered font/pos must not poison cut */
 if(k in _allow&&!_allow[k].includes(v))v=k==='dialogue_pos'?'bottom':''; /* jsMeFieldAllowlist */
 if(k==='transition'&&!(typeof v==='string'&&Object.prototype.hasOwnProperty.call(ME_TRANS_LABEL,v)))v='cut'; /* jsMeFieldAllowlist: 'constructor' must not pass via prototype */
 c[k]=v;if(k==='duration')c.transition_sec=Math.min(meDur(c.transition_sec),meDur(v));if(k==='transition_sec')c.transition_sec=Math.min(meDur(v),meDur(c.duration)); /* jsMeTickStrict: negative/Infinity field values must not poison transition_sec */meDirty();if(k==='dialogue'){meRenderStage(meSel,0);return;}meRender();}
function meAddCut(){if(!Array.isArray(meData.cuts))meData.cuts=[]; /* jsMeCutOpSafe: non-array cuts must not crash add */if(meData.cuts.length>=100){clog('movie cut add limit blocked'+errReason({error:'カットは100件までです',error_code:'validation'}));return;} /* jsMeCutGuardReason */if(!Number.isInteger(meSel)||meSel<0||meSel>=meData.cuts.length)meSel=meData.cuts.length-1; /* jsMeCutOpSafe */meData.cuts.splice(meSel+1,0,meDefaultCut());meSel++;meDirty();meRender();}
function meDupCut(){if(!Array.isArray(meData.cuts)||meData.cuts.length>=100||!Number.isInteger(meSel)||!meData.cuts[meSel]||typeof meData.cuts[meSel]!=='object'){clog('movie cut duplicate ' + (Array.isArray(meData.cuts)&&meData.cuts.length>=100 ? 'limit' : 'invalid') + ' blocked'+errReason({error:'複製できません（上限または対象なし）',error_code:'validation'}));return;} /* jsMeCutOpSafe jsMeCutGuardReason: missing cut must not throw on duplicate */const c=JSON.parse(JSON.stringify(meData.cuts[meSel]));c.id=uniqueId('cut');meData.cuts.splice(meSel+1,0,c);meSel++;meDirty();meRender();}
function meDelCut(){if(!Array.isArray(meData.cuts)||meData.cuts.length<=1||!Number.isInteger(meSel)||meSel<0||meSel>=meData.cuts.length){clog('movie cut delete invalid blocked'+errReason({error:'削除できません（最後のカットまたは対象なし）',error_code:'validation'}));return;} /* jsMeCutOpSafe jsMeCutGuardReason */meData.cuts.splice(meSel,1);meSel=Math.min(meSel,meData.cuts.length-1);meDirty();meRender();}
function meMoveCut(d){if((d!==-1&&d!==1)||!Array.isArray(meData.cuts)||!Number.isInteger(meSel)){clog('movie cut move invalid blocked'+errReason({error:'移動指定が不正です',error_code:'validation'}));return;} /* jsMeSelectMoveStrict jsMeCutGuardReason: NaN direction must not swap cut with undefined */const j=meSel+d;if(j<0||j>=meData.cuts.length||meSel<0||meSel>=meData.cuts.length){clog('movie cut move edge blocked'+errReason({error:'端のカットは移動できません',error_code:'validation'}));return;} /* jsMeCutGuardReason */const t=meData.cuts[meSel];meData.cuts[meSel]=meData.cuts[j];meData.cuts[j]=t;meSel=j;meDirty();meRender();}
function meTogglePlay(){if(mePlaying){meElapsed=(performance.now()-meStartAt)/1000;mePlaying=false;clearInterval(meTimer);document.getElementById('me_play').textContent='▶ 再生';return;}
 if(meElapsed>=meTotal())meElapsed=0;
 mePlaying=true;meStartAt=performance.now()-meElapsed*1000;document.getElementById('me_play').textContent='⏸ 一時停止';
 clearInterval(meTimer);meTimer=setInterval(meTick,50);meTick();}
function meStop(){mePlaying=false;meElapsed=0;clearInterval(meTimer);const p=document.getElementById('me_play');if(p)p.textContent='▶ 再生';if(document.getElementById('movieedit')?.style.display!=='none'){meRenderStage(meSel,0);meClock(meCutStart(meSel));}}
function meTick(){const t=(performance.now()-meStartAt)/1000,total=meTotal();
 if(t>=total){meElapsed=total;mePlaying=false;clearInterval(meTimer);document.getElementById('me_play').textContent='▶ 再生';meRenderStage(meData.cuts.length-1,0);meClock(total);return;}
 meElapsed=t;let acc=0;
 for(let i=0;i<meData.cuts.length;i++){const c=meData.cuts[i],dur=meDur(c&&c.duration); /* jsMeTickStrict: '1e999' duration made acc/wipe Infinity/NaN */
  if(t<acc+dur){const local=t-acc,ts=Math.min(dur,meDur(c.transition_sec)); /* jsMeTickStrict */
   const wipe=(i<meData.cuts.length-1&&c.transition!=='cut'&&ts>0&&local>dur-ts)?(local-(dur-ts))/ts:0;
   if(i!==meSel){meSel=i;meRender();}
   meRenderStage(i,wipe);meClock(t);return;}
  acc+=dur;}}
let meBusy=false; // meBusy: movie save/render/AI double-submit guard
async function saveMovieEdit(){if(meBusy){clog('movie save busy blocked'+errReason({error:'ムービー処理中です',error_code:'busy'}));return false;} /* jsMeSelectGuardReason */if(!meLoaded){clog('movie_edit save not-loaded blocked'+errReason({error:'ムービー編集データが読み込めていません',error_code:'not_loaded'}));document.getElementById('me_msg').textContent='読み込み失敗のため保存できません'+errReason({error:'ムービー編集データが読み込めていません',error_code:'not_loaded'}); /* jsMovieEditNotLoadedReason jsNotLoadedReason */return false;} /* jsNotLoadedReason */meData.title=document.getElementById('me_title').value;
 meBusy=true;
 try{const j=await api('movie_edit',{method:'POST',body:JSON.stringify({project_id:mePid,movie_edit:meData})});
  if(!j.movie_edit||typeof j.movie_edit!=='object'||Array.isArray(j.movie_edit)||!Array.isArray(j.movie_edit.cuts))throw{error:'ムービー応答不正（movie_editなし）',error_code:'bad_response'} /* jsBadResponseReason */;meData=j.movie_edit; /* jsMeSaveRespStrict: null/object movie_edit must not crash editor */meDirtyFlag=false;document.getElementById('me_msg').textContent='保存しました（全体の尺 '+(Number.isInteger(j.movie_duration_sec)&&j.movie_duration_sec>=1&&j.movie_duration_sec<=3600?j.movie_duration_sec:'-')+'秒）'; /* jsMeSaveRespStrict */
  const md=document.getElementById('set_movie_duration');if(md&&Number.isInteger(j.movie_duration_sec)&&j.movie_duration_sec>=1&&j.movie_duration_sec<=3600)md.value=j.movie_duration_sec; /* jsMeSaveRespStrict: object duration must not fill [object Object] */
  clog('movie_edit saved cuts='+meData.cuts.length);meRender();return true;} // meSaveOk
 catch(e){document.getElementById('me_msg').textContent='ムービー編集保存失敗'+errReason(e);clog('movie_edit save request-error'+errReason(e));return false;} /* jsMovieMsgReason */
 finally{meBusy=false;}}

let meRenderTimer=null,meRenderSeq=0;
function meRenderMsg(m){const el=document.getElementById('me_render_msg');if(el)el.textContent=typeof m==='string'?m:'';} /* jsStatusMsgTypeSafe: object message must not render [object Object] */
async function mePollRender(jobId){
 const seq=++meRenderSeq;clearInterval(meRenderTimer);
 let mePollBusy=false; // mePollBusy: ticks must not overlap
 const tick=async()=>{
  if(mePollBusy){clog('movie render poll busy blocked'+errReason({error:'状態確認中です',error_code:'busy'}));return;} /* jsMePollGuardReason */mePollBusy=true;
  try{const j=await api('movie_render_status&id='+encodeURIComponent(jobId));if(seq!==meRenderSeq)return;
   const _meLabels={'ai-planning':'AI編集（カット構成・尺・ワイプ・セリフ決定中）','bundling':'Remotion準備中','rendering':'Remotion書き出し中','done':'完了','error':'失敗'};const label=Object.prototype.hasOwnProperty.call(_meLabels,j.state)?_meLabels[j.state]:(typeof j.state==='string'?j.state:''); /* jsMeStateTypeSafe: object state/error must not render [object Object] */
   if(!Object.prototype.hasOwnProperty.call(_meLabels,j.state))clog('movie render unknown-state'+errReason({error:'状態不明: '+((typeof j.state==='string'&&j.state)?j.state.slice(0,64):'state欄なし'),error_code:'unknown_state'})); /* jsMePollReason */ meRenderMsg((label||'状態不明')+(j.state==='rendering'?' '+(Number.isFinite(strictNum(j.progress))?Math.max(0,Math.min(100,Math.round(strictNum(j.progress)))):0) /* jsMovieNumStrict */+'%':'')+((j.state==='error'||(typeof j.error==='string'&&j.error))?errReason(j):'') /* jsMovieRenderStateScreenReason */); /* jsMeStateTypeSafe */ /* meProgressFiniteSafe: NaN/string progress must not render raw */
   if(j.state==='done'){clearInterval(meRenderTimer);
    const out=document.getElementById('me_render_out');out.style.display='block';
    const v=document.getElementById('me_render_video');v.src='?api=movie_download&id='+encodeURIComponent(jobId);
    document.getElementById('me_render_dl').href='?api=movie_download&dl=1&id='+encodeURIComponent(jobId);
    if(j.movie_edit&&Array.isArray(j.movie_edit.cuts)){meData=j.movie_edit;meSel=0;meDirtyFlag=false;meRender();}
    clog('movie render done '+jobId);}
   else if(j.state==='error'){clearInterval(meRenderTimer);clog('movie render render-error '+jobId+((typeof j.error==='string'&&j.error)?errReason(j):': 理由不明（error欄なし）'));} /* jsMovieErrorCode movieFailedReasonConsole */
  }catch(e){if(seq!==meRenderSeq)return;clearInterval(meRenderTimer);clog('movie render status request-error'+errReason(e));meRenderMsg('状態取得失敗'+errReason(e));} /* jsMovieFailReason */finally{mePollBusy=false;}};
 tick();meRenderTimer=setInterval(tick,2000);}
async function meRenderRemotion(){if(meBusy){clog('movie render busy blocked'+errReason({error:'ムービー処理中です',error_code:'busy'}));return;} /* jsBusyReason */if(!meLoaded){clog('movie render not-loaded blocked'+errReason({error:'ムービー編集データが読み込めていません',error_code:'not_loaded'})) /* jsMovieNotLoadedReason */;meRenderMsg('読み込み失敗のため出力できません'+errReason({error:'ムービー編集データが読み込めていません',error_code:'not_loaded'}));return; /* jsMovieRenderScreenReason */} /* jsNotLoadedReason */
 meData.title=document.getElementById('me_title').value;
 try{if(!await saveMovieEdit()){clog('movie render save-failed blocked'+errReason({error:'保存失敗のため出力しません',error_code:'save_failed'})) /* jsMovieNotLoadedReason */;meRenderMsg('保存失敗のため出力しません'+errReason({error:'保存失敗のため出力しません',error_code:'save_failed'}));return; /* jsMovieSaveScreenReason */} /* jsNotLoadedReason */ // meSaveOk
  meBusy=true; // meBusy
  const j=await api('movie_render',{method:'POST',body:JSON.stringify({project_id:mePid,movie_edit:meData})});
  if(typeof j.job_id!=='string'||!/^[A-Za-z0-9_-]{1,128}$/.test(j.job_id))throw{error:'Remotion書き出しジョブ応答不正（job_idなし）',error_code:'bad_response'} /* jsBadResponseReason */; /* jsMovieJobIdSafe: object job_id must not poll/log [object Object] */meRenderMsg('Remotion書き出し開始');clog('movie render start '+j.job_id);mePollRender(j.job_id);
 }catch(e){meRenderMsg('書き出し開始失敗'+errReason(e));clog('movie render start request-error'+errReason(e));}finally{meBusy=false;}} /* jsMovieMsgReason */
async function meAiRender(){if(meBusy){clog('movie ai render busy blocked'+errReason({error:'ムービー処理中です',error_code:'busy'}));return;} /* jsBusyReason */if(!meLoaded){clog('movie ai render not-loaded blocked'+errReason({error:'ムービー編集データが読み込めていません',error_code:'not_loaded'})) /* jsMovieNotLoadedReason */;meRenderMsg('読み込み失敗のため出力できません'+errReason({error:'ムービー編集データが読み込めていません',error_code:'not_loaded'}));return; /* jsMovieRenderScreenReason */} /* jsNotLoadedReason */const instruction=document.getElementById('me_ai_instruction').value.trim();
 if(!instruction){meRenderMsg('AI自動編集の指示を入力してください'+errReason({error:'AI自動編集の指示未入力',error_code:'validation'})); /* jsMovieAiScreenReason */clog('movie ai render empty blocked'+errReason({error:'AI自動編集の指示未入力',error_code:'validation'}));return;} /* jsValidationReason */
 meBusy=true; // meBusy
 try{const j=await api('movie_ai_render',{method:'POST',body:JSON.stringify({project_id:mePid,instruction:instruction,movie_edit:meData})});
  if(typeof j.job_id!=='string'||!/^[A-Za-z0-9_-]{1,128}$/.test(j.job_id))throw{error:'AI自動編集ジョブ応答不正（job_idなし）',error_code:'bad_response'} /* jsBadResponseReason */; /* jsMovieJobIdSafe */meRenderMsg('AI自動編集開始');clog('movie ai render start '+j.job_id);mePollRender(j.job_id);
 }catch(e){meRenderMsg('AI自動編集開始失敗'+errReason(e));clog('movie ai render start request-error'+errReason(e));}finally{meBusy=false;}} /* jsMovieMsgReason */

async function openAssets(){document.getElementById('assets').style.display='block';
 document.getElementById('assetbackdrop').style.display='block';renderAssets();}
function closeAssets(){document.getElementById('assets').style.display='none';
 document.getElementById('assetbackdrop').style.display='none';
 if(pendingReload){pendingReload=false;requestReload();}}
let assetRenderSeq=0;let assetRowsByHash={};
async function renderAssets(){const el=document.getElementById('asset_list');if(!el){clog('assets render no-elem blocked'+errReason({error:'アセット一覧欄がありません',error_code:'validation'}));return;} /* jsMiscElemReason */const seq=++assetRenderSeq;
 try{const j=await api('assets');if(seq!==assetRenderSeq)return;const rows=(Array.isArray(j.assets)?j.assets:[]).filter(a=>a&&typeof a==='object'&&typeof a.hash==='string'&&/^[a-f0-9]{64}$/.test(a.hash) /* jsAssetHashStringGuard: object hash toString must not pass as asset id */);
  assetRowsByHash={};for(const a of rows)assetRowsByHash[a.hash]=a;
  el.innerHTML=rows.length?rows.map(a=>'<div class="assetrow">'
   +'<img src="?api=asset_image&hash='+encodeURIComponent(a.hash)+'" alt="" title="クリックで編集" style="cursor:pointer" onclick=\"openAssetEditor('+jsq(a.hash)+')\">'
   +'<input type="text" id="asset_name_'+a.hash+'" value="'+esc(typeof a.name==='string'?a.name:'') /* jsAssetFieldTypeSafe: object fields must not render [object Object] */ +'" placeholder="名前なし" maxlength="80">'
   +'<button type="button" onclick=\"renameAsset('+jsq(a.hash)+')\">名前</button>'
   +'<button type="button" onclick=\"openAssetEditor('+jsq(a.hash)+')\">編集</button>'
   +'<button type="button" onclick=\"reuseAsset('+jsq(a.hash)+')\">再利用</button>'
   +'<button type="button" onclick=\"deleteAsset('+jsq(a.hash)+')\">削除</button></div>'
   +'<div style="font-size:calc(12px * var(--magi-font-scale,1));opacity:.75">'+esc(typeof a.ratio==='string'?a.ratio:'')+' '+esc(typeof a.size==='string'?a.size:'')+' '+esc(typeof a.touch==='string'?a.touch:'')+' '+esc((typeof a.prompt==='string'?a.prompt:'').slice(0,60)) /* jsAssetFieldTypeSafe */+'</div>').join('')
   :(clog('assets no-items empty'+errReason({error:'アセットはありません',error_code:'not_found'})),'<div style="padding:8px">アセットなし</div>'); /* jsAssetsEmptyReason */
 }catch(e){clog('assets load request-error'+errReason(e));if(seq===assetRenderSeq)el.innerHTML='<div style="padding:8px">取得失敗'+esc(errReason(e))+'</div>';}} /* jsLoadFailReason */
const assetBusy=new Set(); // assetBusy: rename/reuse/delete per-hash guard
async function renameAsset(hash){if(typeof hash!=='string'||!/^[a-f0-9]{64}$/.test(hash)||assetBusy.has(hash)){clog('asset rename '+(assetBusy.has(hash)?'busy':'invalid')+' blocked'+errReason({error:assetBusy.has(hash)?'アセット処理中です':'アセット指定が不正です',error_code:assetBusy.has(hash)?'busy':'validation'}));return;} /* jsAssetHashParamSafe jsAssetGuardReason: object/tampered hash must not reach DOM id or API */const v=document.getElementById('asset_name_'+hash).value;assetBusy.add(hash);
 try{await api('asset_rename',{method:'POST',body:JSON.stringify({hash:hash,name:v})});clog('asset renamed');renderAssets();}
 catch(e){clog('asset rename request-error'+errReason(e));}finally{assetBusy.delete(hash);}}
async function reuseAsset(hash){if(typeof hash!=='string'||!/^[a-f0-9]{64}$/.test(hash)||assetBusy.has(hash)){clog('asset reuse '+(assetBusy.has(hash)?'busy':'invalid')+' blocked'+errReason({error:assetBusy.has(hash)?'アセット処理中です':'アセット指定が不正です',error_code:assetBusy.has(hash)?'busy':'validation'}));return;} /* jsAssetHashParamSafe jsAssetReuseGuardReason */assetBusy.add(hash);
 try{await api('asset_reuse',{method:'POST',body:JSON.stringify({hash:hash})});
 clog('asset reuse set');}catch(e){clog('asset reuse request-error'+errReason(e));}finally{assetBusy.delete(hash);}}
async function deleteAsset(hash){if(typeof hash!=='string'||!/^[a-f0-9]{64}$/.test(hash)||assetBusy.has(hash)){clog('asset delete '+(assetBusy.has(hash)?'busy':'invalid')+' blocked'+errReason({error:assetBusy.has(hash)?'アセット処理中です':'アセット指定が不正です',error_code:assetBusy.has(hash)?'busy':'validation'}));return;} /* jsAssetHashParamSafe jsAssetGuardReason */assetBusy.add(hash);
 try{await api('asset_delete',{method:'POST',body:JSON.stringify({hash:hash})});
 clog('asset deleted');renderAssets();}catch(e){clog('asset delete request-error'+errReason(e));}finally{assetBusy.delete(hash);}}

// ---- Asset editor: inpainting mask + image processing ----
let aeHash='',aeName='',aeTool='brush',aeUndoStack=[],aeMaskDirty=false,aeBusy=false,aeLoadSeq=0,aeLoaded=false;
function assetEditorOpen(){const el=document.getElementById('asseteditor');return el&&el.style.display!=='none';}
function aeStatus(m){const el=document.getElementById('ae_status');if(el)el.textContent=typeof m==='string'?m:'';} /* jsStatusMsgTypeSafe */
function aeCanvas(id){return document.getElementById(id);}
async function openAssetEditor(hash){if(typeof hash!=='string'||!/^[a-f0-9]{64}$/.test(hash)){clog('asset editor open invalid blocked'+errReason({error:'対象アセット指定が不正です',error_code:'validation'}));return;} /* jsAssetEditorGuardReason */ /* jsAssetHashParamSafe */
 const seq=++aeLoadSeq;aeLoaded=false;
 for(const id of['ae_base','ae_mask']){const c=aeCanvas(id);if(c){c.width=1;c.height=1;}}
 const row=assetRowsByHash[hash]||{};aeHash=hash;aeName=typeof row.name==='string'?row.name:''; /* jsAeNameTypeSafe: object asset name must not render [object Object] */
 document.getElementById('ae_title').textContent='アセット編集'+(aeName?'：'+aeName:'');
 document.getElementById('ae_name').value=aeName?aeName+' 編集':'';
 document.getElementById('ae_prompt').value='';aeUndoStack=[];aeMaskDirty=false;aeResetFilter(false);
 aeSetTool('brush');aeStatus('読み込み中…');
 document.getElementById('asseteditor').style.display='block';
 document.getElementById('asseteditorbackdrop').style.display='block';
 try{
  const r=await fetchWithTimeout('?api=asset_image&hash='+encodeURIComponent(hash));
  if(!r.ok)throw{error:'画像取得失敗 HTTP '+r.status,error_code:'http_'+r.status,status:r.status}; /* jsAeLoadReason */ if(typeof createImageBitmap!=='function')throw{error:'画像変換に未対応のブラウザです',error_code:'bitmap_unsupported'}; /* jsAeLoadReason */
  const bmp=await createImageBitmap(await r.blob());if(seq!==aeLoadSeq)return;
  const scale=Math.min(1,2048/Math.max(bmp.width,bmp.height));
  const w=Math.max(1,Math.round(bmp.width*scale)),h=Math.max(1,Math.round(bmp.height*scale));
  for(const id of['ae_base','ae_mask']){const c=aeCanvas(id);c.width=w;c.height=h;}
  const _bctx=aeCanvas('ae_base').getContext('2d');if(!_bctx)throw{error:'アセット編集読込用canvas取得失敗',error_code:'canvas_failed'} /* jsBadResponseReason */;_bctx.drawImage(bmp,0,0,w,h); /* jsAeCtxGuard2: null ctx on load must fail visibly, not crash */
  aeLoaded=true;aeStatus(w+'×'+h+'px'+(scale<1?'（編集用に縮小）':''));
 }catch(e){clog('asset editor load request-error'+errReason(e));if(seq===aeLoadSeq)aeStatus('画像の読み込みに失敗しました'+errReason(e));} /* jsAeFailReason */
}
function closeAssetEditor(){aeLoadSeq++;aeLoaded=false;
 document.getElementById('asseteditor').style.display='none';
 document.getElementById('asseteditorbackdrop').style.display='none';
 if(pendingReload){pendingReload=false;requestReload();}
}
function aeSetTool(t){aeTool=(t==='eraser')?'eraser':'brush';t=aeTool; /* jsAeToolPresetGuard: tampered tool must not poison mask drawing */
 document.getElementById('ae_tool_brush').setAttribute('aria-pressed',t==='brush'?'true':'false');
 document.getElementById('ae_tool_eraser').setAttribute('aria-pressed',t==='eraser'?'true':'false');}
function aePushUndo(){if(!Array.isArray(aeUndoStack))aeUndoStack=[]; /* jsAeToolPresetGuard */
 try{aeUndoStack.push({base:aeCanvas('ae_base').toDataURL(),mask:aeCanvas('ae_mask').toDataURL(),dirty:aeMaskDirty});
  if(aeUndoStack.length>10)aeUndoStack.shift();}catch(e){clog('asset edit undo snapshot snapshot-error'+errReason(e));}} /* jsMiscSilentReason */
async function aeUndo(){if(!Array.isArray(aeUndoStack))aeUndoStack=[]; /* jsAeToolPresetGuard */
 const s=aeUndoStack.pop();if(!s||typeof s!=='object'){clog('asset edit undo empty blocked'+errReason({error:'戻せる操作がありません',error_code:'not_found'}));aeStatus('戻せる操作がありません'+errReason({error:'戻せる操作がありません',error_code:'not_found'}));return;} /* jsAeUndoEmptyReason */
 for(const [id,url] of [['ae_base',s.base],['ae_mask',s.mask]]){
  const img=new Image();const _ok=await new Promise(res=>{img.onload=()=>res(true);img.onerror=ev=>{clog('asset edit undo image load load-error'+errReason({error:'undo画像読込失敗',error_code:'undo_load'}));res(false);};img.src=url;}); /* jsAeLoadReason */
  if(!_ok||!img.naturalWidth){clog('asset edit undo load-failed blocked'+errReason({error:'戻す画像の読み込みに失敗しました',error_code:'undo_load'}));aeStatus('戻す画像の読み込みに失敗しました'+errReason({error:'戻す画像の読み込みに失敗しました',error_code:'undo_load'}));continue;} /* jsAeUndoLoadStatusReason */
  const c=aeCanvas(id);c.width=img.naturalWidth;c.height=img.naturalHeight;
  const _uctx=c.getContext('2d');if(_uctx)_uctx.drawImage(img,0,0);} /* jsAeCtxGuard2: undo restore */
 aeMaskDirty=!!s.dirty;aeStatus('戻しました');}
function aeClearMask(){aePushUndo();const c=aeCanvas('ae_mask');
 const _mctx=c&&c.getContext('2d');if(!_mctx){clog('asset mask clear no-context blocked'+errReason({error:'マスク消去用描画コンテキストを取得できません',error_code:'canvas_unavailable'}));aeStatus('マスクを消去できませんでした'+errReason({error:'マスク消去用描画コンテキストを取得できません',error_code:'canvas_unavailable'}));return;} /* jsAeClearMaskReason */_mctx.clearRect(0,0,c.width,c.height);aeMaskDirty=false;aeStatus('マスクを消去しました');}
(function(){
 const mask=document.getElementById('ae_mask');if(!mask){clog('asset mask bind bind-error'+errReason({error:'マスク欄がありません',error_code:'validation'}));return;} /* jsMaskBindReason */
 let drawing=false,last=null;
 const pos=e=>{const r=mask.getBoundingClientRect();
  return {x:(e.clientX-r.left)*mask.width/r.width,y:(e.clientY-r.top)*mask.height/r.height};};
 const stroke=(a,b)=>{const ctx=mask.getContext('2d');if(!ctx){clog('asset mask draw no-context blocked'+errReason({error:'マスク描画用描画コンテキストを取得できません',error_code:'canvas_unavailable'}));return;} /* jsAeGuardReason jsAeCtxGuard2: brush stroke */
  const size=strictDomNum('ae_brush')||48; /* jsAssetNumStrict */
  ctx.lineCap='round';ctx.lineJoin='round';ctx.lineWidth=size;
  if(aeTool==='eraser'){ctx.globalCompositeOperation='destination-out';ctx.strokeStyle='rgba(0,0,0,1)';}
  else{ctx.globalCompositeOperation='source-over';ctx.strokeStyle='rgba(239,68,68,.55)';}
  ctx.beginPath();ctx.moveTo(a.x,a.y);ctx.lineTo(b.x,b.y);ctx.stroke();
  ctx.globalCompositeOperation='source-over';};
 mask.addEventListener('pointerdown',e=>{if(e.button!==undefined&&e.button!==0)return;
  aePushUndo();drawing=true;last=pos(e);stroke(last,last);
  if(aeTool==='brush')aeMaskDirty=true;
  try{mask.setPointerCapture(e.pointerId);}catch(err){clog('mask pointer capture capture-error'+errReason(err));} /* jsPointerCaptureReason */e.preventDefault();});
 mask.addEventListener('pointermove',e=>{if(!drawing)return;const p=pos(e);stroke(last,p);last=p;
  if(aeTool==='brush')aeMaskDirty=true;});
 const end=()=>{drawing=false;last=null;};
 mask.addEventListener('pointerup',end);mask.addEventListener('pointercancel',end);
 mask.addEventListener('lostpointercapture',end);
 document.getElementById('ae_brush').addEventListener('input',e=>{
  document.getElementById('ae_brush_val').textContent=e.target.value;});
})();
function aeFilterString(){
 const v=id=>{const n=strictDomNum(id);return Number.isFinite(n)?n:(id==='ae_hue'?0:100);}; /* jsAssetNumStrict: '1e999' filter values must not poison the canvas filter */
 return 'brightness('+v('ae_bright')+'%) contrast('+v('ae_contrast')+'%) saturate('+v('ae_saturate')+'%) hue-rotate('+v('ae_hue')+'deg)';}
function aePreviewFilter(){aeCanvas('ae_base').style.filter=aeFilterString();}
function aeResetFilter(preview=true){
 for(const [id,val] of [['ae_bright',100],['ae_contrast',100],['ae_saturate',100],['ae_hue',0]])
  document.getElementById(id).value=val;
 aeCanvas('ae_base').style.filter='';if(preview)aeStatus('加工をリセットしました');}
function aeBakeFilter(filter){
 const c=aeCanvas('ae_base');if(!c.width){clog('asset filter not-loaded blocked'+errReason({error:'対象画像が読み込まれていません',error_code:'validation'}));return false;} /* jsAeBakeTransformReason */ /* jsAeGuardReason */
 const t=document.createElement('canvas');t.width=c.width;t.height=c.height;
 const ctx=t.getContext('2d');if(!ctx){clog('asset filter temp-context blocked'+errReason({error:'加工用一時描画コンテキストを取得できません',error_code:'canvas_unavailable'}));return false;} /* jsAeBakeTransformReason */ /* jsAeGuardReason */ctx.filter=filter;ctx.drawImage(c,0,0); /* jsAeCtxGuard */
 const _cctx=c.getContext('2d');if(!_cctx){clog('asset filter main-context blocked'+errReason({error:'加工用本画像描画コンテキストを取得できません',error_code:'canvas_unavailable'}));return false;} /* jsAeBakeTransformReason */_cctx.drawImage(t,0,0);c.style.filter='';return true;}
function aeApplyFilter(){aePushUndo();if(!aeBakeFilter(aeFilterString())){aeStatus('調整加工を適用できませんでした'+errReason({error:'調整加工用描画コンテキストを取得できません',error_code:'canvas_unavailable'}));return;} /* jsAeBakeTransformReason */aeResetFilter(false);aeStatus('加工を適用しました');}
function aePresetFilter(f){if(!['grayscale(1)','sepia(.8)','invert(1)'].includes(f)){clog('asset editor filter invalid blocked'+errReason({error:'加工指定が不正です',error_code:'validation'}));return;} /* jsAeToolPresetGuard jsAeToolGuardReason: arbitrary filter string must not reach canvas */aePushUndo();if(!aeBakeFilter(f)){aeStatus('プリセット加工を適用できませんでした'+errReason({error:'プリセット加工用描画コンテキストを取得できません',error_code:'canvas_unavailable'}));return;} /* jsAeBakeTransformReason */aeStatus('加工を適用しました');}
function aeTransform(kind){if(!['rotl','rotr','fliph','flipv'].includes(kind)){clog('asset editor transform invalid blocked'+errReason({error:'変形指定が不正です',error_code:'validation'}));return;} /* jsAeToolPresetGuard jsAeToolGuardReason: tampered transform must not redraw canvases */
 aePushUndo();
 for(const id of['ae_base','ae_mask']){
  const c=aeCanvas(id);if(!c.width)continue;
  const rot=kind==='rotl'||kind==='rotr';
  const t=document.createElement('canvas');
  t.width=rot?c.height:c.width;t.height=rot?c.width:c.height;
  const ctx=t.getContext('2d');if(!ctx){clog('asset editor transform dest-context blocked'+errReason({error:'変換先描画コンテキストを取得できません',error_code:'canvas_unavailable'}));aeStatus('画像を変換できませんでした（変換先）'+errReason({error:'変換先描画コンテキストを取得できません',error_code:'canvas_unavailable'}));return;} /* jsAeBakeTransformReason */
  if(kind==='rotl'){ctx.translate(0,t.height);ctx.rotate(-Math.PI/2);}
  else if(kind==='rotr'){ctx.translate(t.width,0);ctx.rotate(Math.PI/2);}
  else if(kind==='fliph'){ctx.translate(t.width,0);ctx.scale(-1,1);}
  else if(kind==='flipv'){ctx.translate(0,t.height);ctx.scale(1,-1);}
  ctx.drawImage(c,0,0);
  const _tctx=c.getContext('2d');if(!_tctx){clog('asset editor transform src-context blocked'+errReason({error:'変換元描画コンテキストを取得できません',error_code:'canvas_unavailable'}));aeStatus('画像を変換できませんでした（変換元）'+errReason({error:'変換元描画コンテキストを取得できません',error_code:'canvas_unavailable'}));return;} /* jsAeBakeTransformReason */c.width=t.width;c.height=t.height;_tctx.drawImage(t,0,0);}
 aeStatus('変換しました');}
function aeCanvasBlob(c){return new Promise(res=>c.toBlob(res,'image/png'));}
async function aeExportBase(){
 if(aeCanvas('ae_base').style.filter){aeBakeFilter(aeFilterString());aeResetFilter(false);}
 return aeCanvasBlob(aeCanvas('ae_base'));}
async function aeExportMask(){
 const m=aeCanvas('ae_mask');
 const shape=document.createElement('canvas');shape.width=m.width;shape.height=m.height;
 const sctx=shape.getContext('2d');if(!sctx)throw{error:'マスク形状用canvas取得失敗',error_code:'canvas_failed'} /* jsBadResponseReason */;sctx.drawImage(m,0,0); /* jsAeCtxGuard */
 sctx.globalCompositeOperation='source-in';sctx.fillStyle='#fff';
 sctx.fillRect(0,0,shape.width,shape.height);
 const out=document.createElement('canvas');out.width=m.width;out.height=m.height;
 const octx=out.getContext('2d');if(!octx)throw{error:'インペイント出力用canvas取得失敗',error_code:'canvas_failed'} /* jsBadResponseReason */;octx.fillStyle='#000'; /* jsAeCtxGuard */octx.fillRect(0,0,out.width,out.height);
 octx.drawImage(shape,0,0);
 return aeCanvasBlob(out);}
async function aeSaveAsset(){
 if(aeBusy){clog('asset editor save busy blocked'+errReason({error:'画像編集中です',error_code:'busy'}));return;} /* jsBusyReason */if(!aeLoaded){clog('asset editor save not-loaded blocked'+errReason({error:'画像が読み込めていません',error_code:'not_loaded'})) /* jsAeNotLoadedReason jsNotLoadedReason */;aeStatus('画像が読み込めていないため保存できません'+errReason({error:'画像が読み込めていません',error_code:'not_loaded'}));return;} /* jsAeNotLoadedReason */aeBusy=true;aeStatus('保存中…');
 try{
  const blob=await aeExportBase();if(!blob)throw{error:'保存用画像書き出し失敗（blobなし）',error_code:'export_failed'} /* jsBadResponseReason */;
  const fd=new FormData();
  fd.append('file',new File([blob],'edited.png',{type:'image/png'}));
  fd.append('name',document.getElementById('ae_name').value.trim());
  const r=await fetchWithTimeout('?api=asset_upload',{method:'POST',headers:{'X-CSRF':csrf},body:fd});
  const j=await r.json().catch(pe=>({__parseError:pe}));if(!r.ok)throw (j&&typeof j.error==='string'&&j.error)?j:{error:'HTTP '+r.status+(j&&j.__parseError?'（応答JSON解析失敗: '+String(j.__parseError&&j.__parseError.message||j.__parseError).slice(0,120)+'）':''),error_code:'http_'+r.status,status:r.status}; /* jsUploadParseReason jsUploadHttpReason */
  aeStatus('新規アセットとして保存しました');clog('asset edited saved '+(typeof j.hash==='string'?j.hash:'').slice(0,12) /* jsAssetHashTypeSafe: object hash must not log [object Object] */);
  renderAssets();
 }catch(e){clog('asset editor save request-error'+errReason(e));aeStatus('新規アセット保存に失敗しました'+errReason(e));} /* jsAeFailReason */
 finally{aeBusy=false;}}
async function aeDownload(){
 if(!aeLoaded){clog('asset editor download not-loaded blocked'+errReason({error:'画像が読み込めていません',error_code:'not_loaded'})) /* jsAeNotLoadedReason jsNotLoadedReason */;aeStatus('画像が読み込めていないためダウンロードできません'+errReason({error:'画像が読み込めていません',error_code:'not_loaded'}));return;} /* jsAeNotLoadedReason */const blob=await aeExportBase();if(!blob){clog('asset download download-error'+errReason({error:'ダウンロード用画像書き出し失敗（blobなし）',error_code:'export_failed'}));aeStatus('ダウンロード用画像書き出しに失敗しました'+errReason({error:'ダウンロード用画像書き出し失敗（blobなし）',error_code:'export_failed'}));return;} /* jsNotLoadedReason */
 const a=document.createElement('a');a.href=URL.createObjectURL(blob);
 a.download=(document.getElementById('ae_name').value.trim()||'edited')+'.png';
 document.body.appendChild(a);a.click();a.remove();
 setTimeout(()=>URL.revokeObjectURL(a.href),4000);}
async function aeInpaint(){
 if(aeBusy){clog('inpaint busy blocked'+errReason({error:'画像編集中です',error_code:'busy'}));return;} /* jsBusyReason */if(!aeLoaded){clog('asset editor inpaint not-loaded blocked'+errReason({error:'画像が読み込めていません',error_code:'not_loaded'})) /* jsAeNotLoadedReason jsNotLoadedReason */;aeStatus('画像が読み込めていないため生成できません'+errReason({error:'画像が読み込めていません',error_code:'not_loaded'}));return;} /* jsAeNotLoadedReason jsNotLoadedReason */
 const prompt=document.getElementById('ae_prompt').value.trim();
 if(!aeMaskDirty){aeStatus('マスク筆で変えたい部分を塗ってください'+errReason({error:'マスク未塗布',error_code:'validation'})); /* jsInpaintMaskScreenReason */clog('inpaint mask-empty blocked'+errReason({error:'マスク未塗布',error_code:'validation'}));return;} /* jsValidationReason */
 if(!prompt){aeStatus('マスクした部分を何に変えるか入力してください'+errReason({error:'インペイント指示未入力',error_code:'validation'})); /* jsInpaintPromptScreenReason */clog('inpaint prompt-empty blocked'+errReason({error:'インペイント指示未入力',error_code:'validation'}));return;} /* jsValidationReason */
 aeBusy=true;aeStatus('インペインティングを投入中…');
 try{
  const [base,mask]=await Promise.all([aeExportBase(),aeExportMask()]);
  if(!base||!mask)throw{error:'インペイント用画像書き出し失敗（blobなし）',error_code:'export_failed'} /* jsBadResponseReason */;
  const fd=new FormData();
  fd.append('hash',aeHash);fd.append('prompt',prompt);
  fd.append('project_id',String(Number.isInteger(currentProjectId)&&currentProjectId>0?currentProjectId:0)); /* jsProjectIdRespStrict */
  fd.append('base',new File([base],'base.png',{type:'image/png'}));
  fd.append('mask',new File([mask],'mask.png',{type:'image/png'}));
  const r=await fetchWithTimeout('?api=asset_inpaint',{method:'POST',headers:{'X-CSRF':csrf},body:fd});
  const j=await r.json().catch(pe=>({__parseError:pe}));if(!r.ok)throw (j&&typeof j.error==='string'&&j.error)?j:{error:'HTTP '+r.status+(j&&j.__parseError?'（応答JSON解析失敗: '+String(j.__parseError&&j.__parseError.message||j.__parseError).slice(0,120)+'）':''),error_code:'http_'+r.status,status:r.status}; /* jsInpaintParseReason jsInpaintTypeSafe */ if(j&&j.__parseError)throw{error:'応答JSON解析失敗: '+String(j.__parseError&&j.__parseError.message||j.__parseError).slice(0,120),error_code:'bad_response',status:r.status}; if(!Number.isInteger(j.chat_id)||j.chat_id<=0)throw{error:'インペイント応答不正（chat_idなし）',error_code:'bad_response'};
  clog('inpaint chat '+(Number.isInteger(j.chat_id)?j.chat_id:'')); /* jsInpaintTypeSafe */
  closeAssetEditor();closeAssets();loadAll();
 }catch(e){clog('inpaint submit request-error'+errReason(e));aeStatus('投入に失敗しました'+errReason(e));} /* jsStatusMsgTypeSafe jsInpaintReason */
 finally{aeBusy=false;}}

let sendTapAt=0;
function sendChatClick(){if(Date.now()-sendTapAt<700){clog('chat send duplicate blocked'+errReason({error:'送信直後のため二重送信を防ぎました',error_code:'busy'}));return;} /* jsSendGuardReason */sendChat();}
(function bindSendButton(){const b=document.getElementById('sendbtn');if(!b){clog('send button bind bind-error'+errReason({error:'送信ボタンがありません',error_code:'validation'}));return;} /* jsSendGuardReason */
 b.addEventListener('pointerdown',e=>{e.preventDefault();});
 b.addEventListener('pointerup',e=>{if(e.pointerType==='mouse'&&e.button!==0)return;e.preventDefault();sendTapAt=Date.now();sendChat();});
 if(!window.PointerEvent)b.addEventListener('touchend',e=>{e.preventDefault();sendTapAt=Date.now();sendChat();},{passive:false});})();
async function sendChat(){if(chatSending){clog('chat send busy blocked'+errReason({error:'送信中です',error_code:'busy'}));return;} /* jsSendBusyReason */chatSending=true;
 try{if(recording)stopVoice(true);const pid=currentProjectId??null;
  const sentMsg=document.getElementById('chatmsg').value;const sentIds=(Array.isArray(attachments)?attachments:[]).filter(a=>a&&typeof a==='object'&&typeof a.id==='string'&&/^[a-f0-9]{32}$/.test(a.id)).map(a=>a.id); /* jsAttachmentElemSafe: null/tampered attachment must not crash send or reach API */
  const _tl=(['ja','ko','en'].includes(transTargetLang)&&(Array.isArray(projectRows)?projectRows:[]).some(r=>r&&typeof r==='object'&&r.kind==='translate'&&r.id===pid))?transTargetLang:''; /* jsTranslateTargetLang: the menu choice is sent only inside the translate preset */
  await api('chat',{method:'POST',body:JSON.stringify({message:sentMsg,attachment_ids:sentIds,project_id:pid,...(_tl?{target_lang:_tl}:{})})});
  attachments=(Array.isArray(attachments)?attachments:[]).filter(a=>a&&typeof a==='object'&&!sentIds.includes(a.id)); /* jsAttachmentElemSafe */renderAttachments();
  const cm=document.getElementById('chatmsg');if(cm.value===sentMsg){cm.value='';try{sessionStorage.removeItem(LS_PREFIX+'magiChatDraft');}catch(e){try{clog('chat draft clear session-error'+errReason(e));}catch(_){}} /* jsSessionDraftReason */}autoChatHeight();loadAll();
 }catch(e){const m=errReason(e).slice(2);clog('chat send failed: '+m); /* jsChatSendReason sendFailVisible: silent failure looks like a dead button on iPad */
  const sb=document.getElementById('sendbtn');if(sb){sb.style.background='#dc2626';setTimeout(()=>{sb.style.background='';},1200);}
  const vs=document.getElementById('voicestatus');if(vs){vs.textContent='送信できませんでした（'+m+'）'; /* jsChatSendReason */setTimeout(()=>{if(vs.textContent.indexOf('送信できませんでした')===0)vs.textContent='';},4000);}}
 finally{chatSending=false;}}

/* waitFxModule:start — random chat waiting effects (Mori 2026-12-15) */
const WFX_NAMES=['wheat','fumie','moonorbit','dots','ring','dualring','particles','ripple','bubbles','hourglass','grid','equalizer','morph','dice','cat','coffee','daynight','season','paperplane','senkohanabi','kazaguruma','daruma','fuurin','taketombo','sasabune'];
const WFX_LABELS={random:'ランダム',wheat:'麦の穂',fumie:'麦踏み',moonorbit:'月と星の周回',dots:'三点ドット',ring:'円環',dualring:'二重リング',particles:'粒子の集合',ripple:'波紋',bubbles:'泡',hourglass:'砂時計',grid:'グリッド',equalizer:'イコライザー',morph:'モーフィング',dice:'サイコロ',cat:'猫',coffee:'コーヒーの湯気',daynight:'太陽と月',season:'季節',paperplane:'紙飛行機',senkohanabi:'線香花火',kazaguruma:'風車',daruma:'だるま落とし',fuurin:'風鈴',taketombo:'竹蜻蛉',sasabune:'笹舟'}; /* waitFxSetting */
let wfxCurrent='',wfxLast='',wfxTimer=null,wfxFixed='random'; /* waitFxSetting: 'random' or one fixed effect name from settings */
const WFX_INTERVALS=[5,10,15,20,30,45,60,90,120,180]; let wfxIntervalSec=15; /* waitFxIntervalSetting: random-mode rotation interval seconds; default 15 */
function wfxIntervalMs(){return (WFX_INTERVALS.indexOf(wfxIntervalSec)>=0?wfxIntervalSec:15)*1000;} /* waitFxIntervalSetting */
function wfxApplyInterval(v){const n=(typeof v==='number')?v:parseInt(v,10);wfxIntervalSec=(WFX_INTERVALS.indexOf(n)>=0)?n:15;const sel=document.getElementById('set_waitfx_interval');if(sel)sel.value=String(wfxIntervalSec);if(wfxTimer){clearInterval(wfxTimer);wfxTimer=null;const el=document.getElementById('waitfx');if(el&&el.style.display!=='none'&&wfxFixed==='random')wfxTimer=setInterval(wfxRotate,wfxIntervalMs());}} /* waitFxIntervalSetting: preview applies at once; a running random rotation restarts on the new interval */
function wfxIntervalChanged(el){wfxApplyInterval(parseInt(el.value,10));} /* waitFxIntervalSetting */
function waitFxPick(){if(wfxFixed!=='random'&&WFX_NAMES.indexOf(wfxFixed)>=0)return wfxFixed; /* waitFxSetting */
if(WFX_NAMES.length<2)return WFX_NAMES[0]||'';let n='',guard=0;do{n=WFX_NAMES[Math.floor(Math.random()*WFX_NAMES.length)];guard++;}while(guard<40&&(n===wfxCurrent||n===wfxLast));return n;}
function wfxWheatPaths(){return '<path d="M37 51 V26" stroke="currentColor" stroke-width="2.4" fill="none"/><path d="M38 27 C33.5 23.5 33.5 17.5 38 12.5 C42.5 17.5 42.5 23.5 38 27Z"/><path d="M37.4 31 C31.8 29.4 28.8 24.4 28.6 18.6 C34.4 19.6 37.6 24 37.4 31Z"/><path d="M38.6 31 C44.2 29.4 47.2 24.4 47.4 18.6 C41.6 19.6 38.4 24 38.6 31Z"/><path d="M37.4 38 C32.4 36.6 29.8 32.2 29.6 27 C34.8 27.8 37.6 31.8 37.4 38Z"/><path d="M38.6 38 C43.6 36.6 46.2 32.2 46.4 27 C41.2 27.8 38.4 31.8 38.6 38Z"/>';}
function waitFxHtml(name){
 const S=(inner,txt)=>'<div class="wfx-stage'+(txt?' wfx-stage-txt':'')+'">'+inner+'</div>';
 switch(name){
 case 'wheat':return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" fill="currentColor" aria-hidden="true"><g class="wfx-gv wfx-sway" style="transform-origin:38px 51px">'+wfxWheatPaths()+'</g><g class="wfx-gv wfx-sway2" style="transform-origin:57px 51px" opacity=".55"><path d="M57 51 V34" stroke="currentColor" stroke-width="2" fill="none"/><path d="M57 35 C53.8 32.2 53.8 27.4 57 23.6 C60.2 27.4 60.2 32.2 57 35Z"/><path d="M56.5 39 C52.2 37.8 50 34 49.8 29.8 C54.2 30.6 56.6 34 56.5 39Z"/><path d="M57.5 39 C61.8 37.8 64 34 64.2 29.8 C59.8 30.6 57.4 34 57.5 39Z"/></g><path d="M6 51 H70" stroke="currentColor" stroke-width="2" opacity=".5"/></svg>');
 case 'fumie':return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" fill="currentColor" aria-hidden="true"><ellipse class="wfx-foot1" cx="22" cy="13" rx="4.6" ry="7.5" transform="rotate(-18 22 13)" opacity="0"/><ellipse class="wfx-foot2" cx="54" cy="9" rx="4.6" ry="7.5" transform="rotate(14 54 9)" opacity="0"/><g class="wfx-gv wfx-dipanim" style="transform-origin:38px 51px">'+wfxWheatPaths()+'</g><path d="M6 51 H70" stroke="currentColor" stroke-width="2" opacity=".5"/></svg>');
 case 'moonorbit':return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" fill="currentColor" aria-hidden="true"><path d="M34 10 a16.5 16.5 0 1 0 10 29.6 A13 13 0 1 1 34 10Z"/><g class="wfx-gv" style="transform-origin:38px 26px;animation:wfx-spin 6.5s linear infinite"><circle cx="38" cy="26" r="22" fill="none" stroke="currentColor" opacity=".28"/><path d="M38 1.6 L39.7 5.6 L44 5.8 L40.6 8.5 L41.8 12.6 L38 10.2 L34.2 12.6 L35.4 8.5 L32 5.8 L36.3 5.6Z"/></g><circle class="wfx-tw" cx="61" cy="13" r="1.7"/><circle class="wfx-tw" style="animation-delay:.7s" cx="13" cy="39" r="1.4"/></svg>');
 case 'dots':return S('<span class="wfx-dot"></span><span class="wfx-dot" style="animation-delay:.16s"></span><span class="wfx-dot" style="animation-delay:.32s"></span>');
 case 'ring':return S('<div class="wfx-ring"></div>');
 case 'dualring':return S('<div class="wfx-ringA"></div><div class="wfx-ringB"></div>');
 case 'particles':{const pts=[[-24,-12],[24,-12],[-27,8],[27,8],[0,-17],[0,17]];return S(pts.map((p,i)=>'<span class="wfx-p" style="--dx:'+p[0]+'px;--dy:'+p[1]+'px;animation-delay:'+(i*0.09)+'s"></span>').join(''));}
 case 'ripple':return S('<span class="wfx-rip"></span><span class="wfx-rip" style="animation-delay:.8s"></span><span class="wfx-rip" style="animation-delay:1.6s"></span>');
 case 'bubbles':{const bs=[[14,7,0],[32,5,.8],[52,9,1.5],[70,6,.4],[84,4,2.0]];return S(bs.map(b=>'<span class="wfx-bub" style="left:'+b[0]+'%;width:'+b[1]+'px;height:'+b[1]+'px;animation-delay:'+b[2]+'s"></span>').join(''));}
 case 'hourglass':return S('<div class="wfx-flipwrap"><svg class="wfx-svg" width="34" height="44" viewBox="0 0 34 44" aria-hidden="true"><path d="M6 3 H28 M6 41 H28" stroke="currentColor" stroke-width="2.6"/><path d="M9 5 C9 15 15 17 17 20 C19 17 25 15 25 5 Z" fill="none" stroke="currentColor" stroke-width="2"/><path d="M9 39 C9 29 15 27 17 24 C19 27 25 29 25 39 Z" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12.5 8.5 C13.4 13 15.4 15 17 16.8 C18.6 15 20.6 13 21.5 8.5 Z" fill="currentColor" opacity=".75"/><path d="M13.5 35.5 L20.5 35.5 L17 28.5 Z" fill="currentColor" opacity=".75"/></svg></div>');
 case 'grid':{let cells='';for(let i=0;i<9;i++)cells+='<i style="animation-delay:'+(i*0.13)+'s"></i>';return S('<div class="wfx-grid">'+cells+'</div>');}
 case 'equalizer':{const ds=[[.9,0],[1.2,.15],[1.0,.3],[1.3,.1],[1.1,.25]];return S(ds.map(d=>'<span class="wfx-eqbar" style="animation-duration:'+d[0]+'s;animation-delay:'+d[1]+'s"></span>').join(''));}
 case 'morph':return S('<span class="wfx-morph m-circle"></span><span class="wfx-morph m-tri"></span><span class="wfx-morph m-sq"></span>');
 case 'dice':return S('<div class="wfx-dice"><i style="left:5px;top:5px"></i><i style="right:5px;top:5px"></i><i style="left:50%;top:50%;margin:-2.75px 0 0 -2.75px"></i><i style="left:5px;bottom:5px"></i><i style="right:5px;bottom:5px"></i></div>');
 case 'cat':return S('<svg class="wfx-svg" width="66" height="50" viewBox="0 0 76 52" aria-hidden="true"><g class="wfx-gv" style="transform-origin:63px 42px;animation:wfx-wag 1.7s ease-in-out infinite"><path d="M63 42 C72 40 74 30 69 24" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round"/></g><path d="M22 19 L24 6 L33 13 Z" fill="currentColor"/><path d="M46 19 L44 6 L35 13 Z" fill="currentColor"/><circle cx="34" cy="29" r="16" fill="currentColor"/><path d="M24.5 27 q3.4 -3 6.8 0 M36.7 27 q3.4 -3 6.8 0" stroke="#e4e4e4" stroke-width="1.9" fill="none" stroke-linecap="round"/><ellipse class="wfx-g wfx-yawnanim" cx="34" cy="36.5" rx="3.4" ry="3" fill="#e4e4e4"/><path d="M14 31 h7 M15 36 l6.5 -1.6 M54 31 h-7 M53 36 l-6.5 -1.6" stroke="#e4e4e4" stroke-width="1.3" opacity=".85"/></svg>');
 case 'coffee':return S('<svg class="wfx-svg" width="60" height="50" viewBox="0 0 76 52" aria-hidden="true"><g stroke="currentColor" fill="none" stroke-width="2.2" stroke-linecap="round"><path class="wfx-steam" d="M30 20 C27 15 33 12 30 6"/><path class="wfx-steam" style="animation-delay:.55s" d="M39 20 C36 15 42 12 39 6"/><path class="wfx-steam" style="animation-delay:1.1s" d="M48 20 C45 15 51 12 48 6"/></g><path d="M24 24 H54 L51 42 a3 3 0 0 1 -3 2.6 H30 a3 3 0 0 1 -3 -2.6 Z" fill="currentColor"/><path d="M54 27 C61.5 27 61.5 36.5 53.5 36.8" fill="none" stroke="currentColor" stroke-width="3"/><path d="M20 48.5 H58" stroke="currentColor" stroke-width="2.4"/></svg>');
 case 'paperplane':return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" fill="currentColor" aria-hidden="true"><path class="wfx-trail" d="M-20 29 L-5.5 22.1 L9 20.5 L23.5 22.1 L38 26 L52.5 29.9 L67 31.5 L81.5 29.9 L96 26" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" stroke-dasharray="3 6" opacity=".35"/><g class="wfx-glide" style="transform-origin:38px 26px;animation:wfx-glide 7s linear infinite"><g transform="translate(38 26)"><path d="M12 0 L-10 -8 L-4 0 Z"/><path d="M12 0 L-4 0 L-10 8 Z" opacity=".5"/></g></g></svg>');
 case 'senkohanabi':{const rays=[[36,19.5,1.05,0],[45.5,22.5,.8,.35],[48.5,31,1.15,.6],[45,39.5,.85,.15],[36,42.5,1,.5],[27,39.5,.9,.8],[24,30,1.1,.25],[27.5,22,.75,.65]];const dots=[[29,24,1.3,.7,.1],[44,26,1.1,.55,.45],[31,38,1.2,.85,.7],[42,36,1,.65,.3],[36,25,1.1,.5,.9]];return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" aria-hidden="true"><g class="wfx-gv wfx-senkosway" style="transform-origin:46px 4px"><path d="M47 3 L36.8 29.5" stroke="#8a6d3b" stroke-width="1.6" stroke-linecap="round"/>'+rays.map(r=>'<path class="wfx-spark" style="animation-duration:'+r[2]+'s;animation-delay:'+r[3]+'s" d="M36 31 L'+r[0]+' '+r[1]+'" stroke="#f59e0b" stroke-width="1.3" stroke-linecap="round"/>').join('')+dots.map(d=>'<circle class="wfx-tw" style="animation-duration:'+d[3]+'s;animation-delay:'+d[4]+'s" cx="'+d[0]+'" cy="'+d[1]+'" r="'+d[2]+'" fill="#fbbf24"/>').join('')+'<circle cx="36" cy="31" r="8.5" fill="#f97316" opacity=".16"/><circle cx="36" cy="31" r="5" fill="#fb923c" opacity=".3"/><g class="wfx-g wfx-senkoball"><circle cx="36" cy="31" r="3.1" fill="#f59e0b"/><circle cx="36" cy="31" r="1.7" fill="#fde68a"/><circle cx="36" cy="31" r=".8" fill="#fffbe8"/></g><ellipse class="wfx-senkodrop" cx="36" cy="33.5" rx="1.5" ry="2.3" fill="#fbbf24" opacity="0"/></g></svg>');}
 case 'kazaguruma':return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" fill="currentColor" aria-hidden="true"><path d="M38 51 V25" stroke="currentColor" stroke-width="2.4" fill="none"/><g class="wfx-gv wfx-kaza-spin" style="transform-origin:38px 22px;animation:wfx-spin 2.8s linear infinite"><path d="M38 22 L38 6 L47 14 Z"/><path d="M38 22 L38 6 L47 14 Z" transform="rotate(90 38 22)" opacity=".62"/><path d="M38 22 L38 6 L47 14 Z" transform="rotate(180 38 22)"/><path d="M38 22 L38 6 L47 14 Z" transform="rotate(270 38 22)" opacity=".62"/></g><circle cx="38" cy="22" r="2.8"/><path d="M12 51 H64" stroke="currentColor" stroke-width="2" opacity=".5"/></svg>');
 case 'daruma':return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" fill="currentColor" aria-hidden="true"><g class="wfx-gv wfx-daruma-drop"><circle cx="38" cy="15.5" r="8.8"/><ellipse cx="38" cy="16.5" rx="5.2" ry="4.4" fill="#e4e4e4"/><circle cx="35.3" cy="15.6" r="1.15"/><circle cx="40.7" cy="15.6" r="1.15"/><path d="M35.8 19.6 q2.2 1.5 4.4 0" stroke="currentColor" stroke-width="1.1" fill="none" stroke-linecap="round"/><rect x="23" y="23.5" width="30" height="7.5" rx="2.5" opacity=".55"/><rect x="23" y="31.5" width="30" height="7.5" rx="2.5" opacity=".78"/></g><g class="wfx-gv wfx-daruma-out" style="transform-origin:38px 43px"><rect x="23" y="39.5" width="30" height="7.5" rx="2.5" opacity=".55"/></g><path d="M10 49.5 H66" stroke="currentColor" stroke-width="2" opacity=".5"/></svg>');
 case 'fuurin':return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" fill="currentColor" aria-hidden="true"><path d="M16 4 H60" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/><g class="wfx-gv wfx-fuurin-sway" style="transform-origin:38px 4px"><path d="M38 4 V13" stroke="currentColor" stroke-width="1.8"/><path d="M27.5 24 a10.5 10 0 0 1 21 0 Z"/><path d="M26 24.5 H50" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/><circle cx="38" cy="27.5" r="1.9"/><g class="wfx-gv wfx-fuurin-strip" style="transform-origin:38px 29px"><path d="M38 29 V33" stroke="currentColor" stroke-width="1.4"/><rect x="34.6" y="33" width="6.8" height="15" rx="1.2" opacity=".55"/></g></g><circle class="wfx-tw" cx="58" cy="15" r="1.5"/><circle class="wfx-tw" style="animation-delay:.9s" cx="18" cy="21" r="1.2"/></svg>');
 case 'taketombo':return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" fill="currentColor" aria-hidden="true"><g class="wfx-gv wfx-tombo-fly"><g class="wfx-g wfx-tombo-spin"><path d="M37 14 L14 10.5 L15 15.5 Z"/><path d="M39 14 L62 10.5 L61 15.5 Z"/></g><circle cx="38" cy="14" r="2.2"/><path d="M38 16.5 V39" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></g><path d="M24 48.5 H52" stroke="currentColor" stroke-width="2" opacity=".5"/></svg>');
 case 'sasabune':return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" fill="currentColor" aria-hidden="true"><g class="wfx-gv wfx-bune-flow"><g class="wfx-gv wfx-bune-bob" style="transform-origin:38px 36px"><path d="M11 32.5 C23 40.5 53 40.5 65 32.5 C57 35.8 48 37.2 38 37.2 C28 37.2 19 35.8 11 32.5 Z"/><path d="M61.5 32.8 L67.5 24.5 L64.8 34.2 Z"/><path d="M16 33.8 C26 36.2 50 36.2 60 33.8" fill="none" stroke="#e4e4e4" stroke-width="1.1" opacity=".7"/></g><ellipse class="wfx-g wfx-bune-rip" cx="38" cy="43" rx="15" ry="3.2" fill="none" stroke="currentColor" stroke-width="1.4"/></g><path class="wfx-trail" d="M4 47.5 H72" fill="none" stroke="currentColor" stroke-width="1.6" stroke-dasharray="3 6" opacity=".35"/></svg>');
 case 'daynight':{const hr=new Date().getHours();
   if(hr>=5&&hr<17){let rays='';for(let k=0;k<8;k++){const a=Math.PI/4*k,x1=38+13*Math.cos(a),y1=26+13*Math.sin(a),x2=38+18.5*Math.cos(a),y2=26+18.5*Math.sin(a);rays+='<path d="M'+x1.toFixed(1)+' '+y1.toFixed(1)+' L'+x2.toFixed(1)+' '+y2.toFixed(1)+'"/>';}
    return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" fill="currentColor" aria-hidden="true"><g class="wfx-gv" style="transform-origin:38px 26px;animation:wfx-spin 16s linear infinite"><g stroke="currentColor" stroke-width="2.4" stroke-linecap="round">'+rays+'</g><circle cx="38" cy="26" r="9"/></g></svg>');}
   return S('<svg class="wfx-svg" width="76" height="50" viewBox="0 0 76 52" fill="currentColor" aria-hidden="true"><path d="M36 8 a18 18 0 1 0 11 32.6 A14.5 14.5 0 1 1 36 8Z"/><circle class="wfx-tw" cx="58" cy="11" r="1.8"/><circle class="wfx-tw" style="animation-delay:.6s" cx="64" cy="26" r="1.3"/><circle class="wfx-tw" style="animation-delay:1.1s" cx="52" cy="38" r="1.5"/></svg>');}
 case 'season':{const mo=new Date().getMonth()+1;const lefts=[8,24,42,60,78,90];let cls='wfx-fall wfx-petal',dur='3.1s';
   if(mo>=6&&mo<=8){return S(lefts.map((L,i)=>'<span class="wfx-rainel" style="left:'+L+'%;animation-delay:'+(i*0.16)+'s"></span>').join(''));}
   if(mo>=9&&mo<=11)cls='wfx-fall wfx-leaf';else if(mo===12||mo<=2){cls='wfx-fall wfx-snow';dur='4.6s';}
   return S(lefts.map((L,i)=>'<span class="'+cls+'" style="left:'+L+'%;animation-delay:'+(i*0.52)+'s;animation-duration:'+dur+'"></span>').join(''));}
 }
 return S('<span class="wfx-dot"></span><span class="wfx-dot" style="animation-delay:.16s"></span><span class="wfx-dot" style="animation-delay:.32s"></span>');
}
function wfxShow(){const el=document.getElementById('waitfx');if(!el)return;const n=waitFxPick();wfxLast=wfxCurrent;wfxCurrent=n;el.innerHTML=waitFxHtml(n);if(el.style.display==='none'){el.style.display='flex';const h=document.querySelector('.chathistory');if(h)h.scrollTop=h.scrollHeight;}try{clog('waitfx '+n);}catch(_){} /* jsWaitFxTrace */}
function wfxRotate(){if(wfxCurrent)wfxShow();}
function waitFxSync(waiting){const el=document.getElementById('waitfx');if(!el)return;
 if(waiting){if(el.style.display==='none'||!wfxCurrent||(wfxFixed!=='random'&&wfxCurrent!==wfxFixed))wfxShow();if(wfxFixed==='random'){if(!wfxTimer)wfxTimer=setInterval(wfxRotate,wfxIntervalMs());}else if(wfxTimer){clearInterval(wfxTimer);wfxTimer=null;}}
 else{if(el.style.display!=='none'){el.style.display='none';el.innerHTML='';}if(wfxCurrent){wfxLast=wfxCurrent;wfxCurrent='';}if(wfxTimer){clearInterval(wfxTimer);wfxTimer=null;}}}
function wfxApplySetting(v){wfxFixed=(typeof v==='string'&&(v==='random'||WFX_NAMES.indexOf(v)>=0))?v:'random';wfxPickerSync();const el=document.getElementById('waitfx');if(!el||el.style.display==='none')return;if(wfxFixed!=='random'){if(wfxCurrent!==wfxFixed)wfxShow();if(wfxTimer){clearInterval(wfxTimer);wfxTimer=null;}}else if(!wfxTimer)wfxTimer=setInterval(wfxRotate,wfxIntervalMs());} /* waitFxSetting */
/* waitFxPicker: animated preview picker in display settings. The hidden
   select keeps holding the value, so snapshot/load/save/revert are unchanged;
   the picker mirrors it and writes back on click (preview applies at once). */
let wfxPickTimer=null,wfxPickIdx=0;
function wfxPickerSync(){const sel=document.getElementById('set_waitfx_effect');const box=document.getElementById('wfxpicker');if(!sel||!box)return;const v=(sel.value==='random'||WFX_NAMES.indexOf(sel.value)>=0)?sel.value:'random';box.querySelectorAll('.wfxpick').forEach(b=>{const on=b.dataset.wfx===v;b.classList.toggle('sel',on);b.setAttribute('aria-selected',on?'true':'false');});}
function wfxPickerPick(v){const sel=document.getElementById('set_waitfx_effect');if(!sel)return;sel.value=(v==='random'||WFX_NAMES.indexOf(v)>=0)?v:'random';wfxApplySetting(sel.value);wfxPickerSync();}
function wfxPickerBuild(){const box=document.getElementById('wfxpicker');if(!box||box.dataset.built)return;box.dataset.built='1';
 const mk=v=>{const b=document.createElement('button');b.type='button';b.className='wfxpick';b.dataset.wfx=v;b.setAttribute('role','option');b.setAttribute('aria-selected','false');const pv=document.createElement('div');pv.className='waitfx';pv.setAttribute('aria-hidden','true');if(v==='random')pv.id='wfxpick-random-prev';pv.innerHTML=waitFxHtml(v==='random'?WFX_NAMES[0]:v);const nm=document.createElement('span');nm.className='wfxpick-name';nm.textContent=WFX_LABELS[v]||v;b.appendChild(pv);b.appendChild(nm);b.addEventListener('click',()=>wfxPickerPick(v));box.appendChild(b);};
 mk('random');for(const n of WFX_NAMES)mk(n);
 if(wfxPickTimer)clearInterval(wfxPickTimer);
 wfxPickTimer=setInterval(()=>{const pv=document.getElementById('wfxpick-random-prev');if(!pv||!pv.offsetParent)return;wfxPickIdx=(wfxPickIdx+1)%WFX_NAMES.length;pv.innerHTML=waitFxHtml(WFX_NAMES[wfxPickIdx]);},2600);
 wfxPickerSync();}
wfxPickerBuild();
/* waitFxWind: 1/f (pink-noise) wind for fuurin + kazaguruma (Mori 2026-12-16).
   A Kellett-style pink-noise filter sampled on a slow timer eases one shared
   wind strength; each visible fuurin/kazaguruma instance (main stage and
   picker previews alike) takes its sway/spin playbackRate -- and the fuurin
   sway amplitude via --wfx-amp -- from it, so gusts swell and fade without
   ever repeating. Lightweight: a single 140ms timer that does nothing while
   no wind effect is on screen, and it stays off for reduced-motion users. */
let wfxWindTimer=null,wfxWindV=.45;const wfxWindPk=[0,0,0];
function wfxPink(){const w=Math.random()*2-1;wfxWindPk[0]=.997*wfxWindPk[0]+.029591*w;wfxWindPk[1]=.985*wfxWindPk[1]+.032534*w;wfxWindPk[2]=.95*wfxWindPk[2]+.048056*w;let p=(wfxWindPk[0]+wfxWindPk[1]+wfxWindPk[2]+w*.05)*3.2;if(p>1)p=1;if(p<-1)p=-1;return p*.5+.5;}
function wfxWindTick(){const ks=document.querySelectorAll('.wfx-kaza-spin'),fs=document.querySelectorAll('.wfx-fuurin-sway');if(!ks.length&&!fs.length)return;wfxWindV+=(wfxPink()-wfxWindV)*.06;const v=wfxWindV;
 ks.forEach(g=>{const a=g.getAnimations();if(a.length)a[0].playbackRate=.35+v*2.1;});
 fs.forEach(g=>{const a=g.getAnimations();if(a.length)a[0].playbackRate=.55+v*1.15;const svg=g.closest('svg');if(svg)svg.style.setProperty('--wfx-amp',(0.45+v*1.15).toFixed(3));const st=g.querySelector('.wfx-fuurin-strip');if(st){const sa=st.getAnimations();if(sa.length)sa[0].playbackRate=.55+v*1.15;}});}
(function wfxWindStart(){if(wfxWindTimer)return;if(window.matchMedia&&matchMedia('(prefers-reduced-motion: reduce)').matches)return;wfxWindTimer=setInterval(wfxWindTick,140);})();
/* waitFxModule:end */
/* mdRender:start — chat markdown: esc() first, then convert a safe subset to HTML. Raw HTML never reaches the DOM unescaped; links are http/https/mailto only. Display-side only, stored text is unchanged. (Mori 2026-12-15) */
function mdEmph(t){return t
 .replace(/~~([^~\n]+)~~/g,'<del>$1</del>')
 .replace(/\*\*([^*\n]+)\*\*/g,'<strong>$1</strong>')
 .replace(/__([^_\n]+)__/g,'<strong>$1</strong>')
 .replace(/\*([^*\n]+)\*/g,'<em>$1</em>');}
function mdInline(t){
 const stash=[];const keep=h=>'\u0001'+(stash.push(h)-1)+'\u0002';
 t=t.replace(/`([^`\n]+)`/g,(m,c)=>keep('<code>'+c+'</code>'));
 t=t.replace(/\[([^\]\n]*)\]\(([^)\s]+)\)/g,(m,label,url)=>{
  if(!/^(https?:\/\/|mailto:)/i.test(url)||/&quot;|&#39;|&lt;|&gt;/.test(url))return m;
  return keep('<a href="'+url+'" target="_blank" rel="noopener noreferrer">'+mdEmph(label)+'</a>');});
 t=t.replace(/https?:\/\/[^\s<>\u0001\u0002]+/g,m=>{
  let u=m,suf='';const q=u.search(/&quot;|&#39;/);if(q>=0){suf=u.slice(q)+suf;u=u.slice(0,q);}
  for(;;){if(u.endsWith('&quot;')){suf='&quot;'+suf;u=u.slice(0,-6);}
   else if(u.endsWith('&#39;')){suf='&#39;'+suf;u=u.slice(0,-5);}
   else if(u.length&&/[.,;:!?)\]}、。！？）」』]$/.test(u)){suf=u.slice(-1)+suf;u=u.slice(0,-1);}
   else break;}
  return u?keep('<a href="'+u+'" target="_blank" rel="noopener noreferrer">'+u+'</a>')+suf:m;});
 t=mdEmph(t);
 let prev='';while(prev!==t){prev=t;t=t.replace(/\u0001(\d+)\u0002/g,(m,n)=>stash[+n]||'');}
 return t;}
function mdHtml(src){
 if(typeof src!=='string'||!src)return '';
 const lines=esc(src.replace(/\r\n?/g,'\n').replace(/[\u0000-\u0002]/g,'')).split('\n');
 const out=[];let i=0;
 const blank=s=>/^\s*$/.test(s);
 const listMark=s=>s.match(/^\s*(?:([-+*])\s+|(・)\s*|(\d{1,9})[.)]\s+)/);
 const hrRe=/^\s*([-*_])(\s*\1){2,}\s*$/;
 const headRe=/^\s*(#{1,6})\s+(.*)$/;
 const tableSep=s=>s.includes('|')&&s.includes('-')&&/^\s*\|?[\s:|-]+$/.test(s);
 const splitRow=s=>{s=s.trim();if(s.charAt(0)==='|')s=s.slice(1);if(s.charAt(s.length-1)==='|')s=s.slice(0,-1);return s.split('|').map(c=>c.trim());};
 while(i<lines.length){
  const line=lines[i];
  if(blank(line)){i++;continue;}
  if(/^\s*```/.test(line)){const buf=[];i++;while(i<lines.length&&!/^\s*```/.test(lines[i])){buf.push(lines[i]);i++;}if(i<lines.length)i++;out.push('<pre><code>'+buf.join('\n')+'</code></pre>');continue;}
  const hm=line.match(headRe);
  if(hm){const lv=Math.min(6,hm[1].length+2);out.push('<h'+lv+'>'+mdInline(hm[2])+'</h'+lv+'>');i++;continue;}
  if(hrRe.test(line)){out.push('<hr>');i++;continue;}
  if(line.includes('|')&&i+1<lines.length&&tableSep(lines[i+1])){
   const head=splitRow(line);const aligns=splitRow(lines[i+1]).map(c=>/^:-+:$/.test(c)?' style="text-align:center"':(/^-+:$/.test(c)?' style="text-align:right"':''));i+=2;const rows=[];
   while(i<lines.length&&!blank(lines[i])&&lines[i].includes('|')){rows.push(splitRow(lines[i]));i++;}
   let h='<table><thead><tr>'+head.map((c,k)=>'<th'+(aligns[k]||'')+'>'+mdInline(c)+'</th>').join('')+'</tr></thead>';
   if(rows.length)h+='<tbody>'+rows.map(r=>'<tr>'+head.map((_,k)=>'<td'+(aligns[k]||'')+'>'+mdInline(r[k]||'')+'</td>').join('')+'</tr>').join('')+'</tbody>';
   out.push(h+'</table>');continue;}
  if(/^\s*&gt;/.test(line)){const buf=[];while(i<lines.length&&/^\s*&gt;/.test(lines[i])){buf.push(lines[i].replace(/^\s*&gt;\s?/,''));i++;}out.push('<blockquote>'+buf.map(s=>mdInline(s)).join('<br>')+'</blockquote>');continue;}
  if(listMark(line)){
   const items=[];let ordered=null;
   while(i<lines.length){const m=listMark(lines[i]);if(!m)break;const ord=!!m[3];if(ordered===null)ordered=ord;if(ord!==ordered)break;items.push(mdInline(lines[i].replace(/^\s*(?:[-+*]\s+|・\s*|\d{1,9}[.)]\s+)/,'')));i++;}
   const tag=ordered?'ol':'ul';out.push('<'+tag+'>'+items.map(x=>'<li>'+x+'</li>').join('')+'</'+tag+'>');continue;}
  const buf=[line];i++;
  while(i<lines.length&&!blank(lines[i])&&!/^\s*```/.test(lines[i])&&!headRe.test(lines[i])&&!hrRe.test(lines[i])&&!/^\s*&gt;/.test(lines[i])&&!listMark(lines[i])&&!(lines[i].includes('|')&&i+1<lines.length&&tableSep(lines[i+1])))buf.push(lines[i++]);
  out.push('<p>'+buf.map(s=>mdInline(s)).join('<br>')+'</p>');}
 return '<div class="md">'+out.join('')+'</div>';}
/* mdRender:end */
async function loadChat(){const seq=++chatLoadSeq;let j;
 try{j=await api('chat'+(currentProjectId===undefined?'':'&pid='+(currentProjectId??0)));}catch(e){clog('chat load load-error'+errReason(e));return;} /* jsLoadFailReason */
 if(seq!==chatLoadSeq)return;
 const chatRows=Array.isArray(j.chat)?j.chat.filter(c=>c&&typeof c==='object'&&Number.isInteger(c.id)):[];
 const prog=chatRows.filter(c=>['pending','discussing','integrating'].includes(c.status)).map(c=>{
  let vp=[],vpErr='';try{vp=JSON.parse(typeof c.viewpoints==='string'?c.viewpoints:'[]'); /* jsChatJsonTypeSafe jsChatJsonReason */if(!Array.isArray(vp))vp=[];}catch(e){vp=[];vpErr=errReason(e)+dataHead(c.viewpoints);reportDiagnostic({code:'JSON_PARSE_FAILED',site:'CHAT_VIEWPOINTS',stage:'PARSE_FIELD',reason:(e&&e.name==='SyntaxError')?'SYNTAX_ERROR':'UNKNOWN',siteId:'CHAT_VP_01',size:(typeof c.viewpoints==='string')?c.viewpoints.length:0});}
  const _vp=vp.filter(x=>typeof x==='string'&&x);return 'chat#'+c.id+' '+c.status+(_vp.length?' ['+_vp.join(' / ')+']':'')+(vpErr?' viewpoints parse parse-error'+vpErr:''); /* jsChatJsonReason */ /* jsVpJoinTypeSafe: object viewpoints must not render [object Object] */}).join('\n');
 if(prog!==chatSig){chatSig=prog;if(prog)prog.split('\n').forEach(l=>clog(l));}
 if(Object.keys(chatErrSeen).length>1000)chatErrSeen={};
 chatRows.forEach(c=>{const st=typeof c.status==='string'?c.status:'';const prev=chatErrSeen[c.id];
  if(st==='error'&&prev!==undefined&&prev!=='error'){const m=(typeof c.error_text==='string'&&c.error_text)?c.error_text:((typeof c.error==='string'&&c.error)?c.error:'');clog('chat#'+c.id+' error: '+(m?m.replace(/\s+/g,' ').trim().slice(0,500):'理由不明（error_textなし）'));} /* chatErrorReasonConsole: failed reason must reach the right console, not only the chat bubble */
  chatErrSeen[c.id]=st;});
 const histEl=document.querySelector('.chathistory');
 const nearBottom=!histEl||histEl.scrollHeight-histEl.scrollTop-histEl.clientHeight<160||!histEl.dataset.loaded;
 document.getElementById('chatlog').innerHTML=chatRows.map(c=>{
  let imgs=[];try{imgs=JSON.parse(typeof c.images==='string'?c.images:'[]'); /* jsChatJsonTypeSafe jsChatJsonReason */if(!Array.isArray(imgs))imgs=[];}catch(e){imgs=[];reportDiagnostic({code:'JSON_PARSE_FAILED',site:'CHAT_IMAGES',stage:'PARSE_FIELD',reason:(e&&e.name==='SyntaxError')?'SYNTAX_ERROR':'UNKNOWN',siteId:'CHAT_IMG_01',size:(typeof c.images==='string')?c.images.length:0});if(!window.__magiImgJsonErrSeen)window.__magiImgJsonErrSeen={};if(!window.__magiImgJsonErrSeen[c.id]){window.__magiImgJsonErrSeen[c.id]=1;clog('chat#'+c.id+' images parse parse-error'+errReason(e)+dataHead(c.images));}}
  imgs=imgs.filter(im=>im&&typeof im==='object'&&typeof im.id==='string'&&im.id);
  const imgHtml=imgs.map(im=>'<img class="chatimg" src="?api=image&id='+encodeURIComponent(im.id)+'" data-name="'+esc(typeof im.name==='string'&&im.name?im.name:im.id)+'" /* jsChatFieldTypeSafe */ data-id="'+esc(im.id)+'" data-chat="'+c.id+'" alt="" onclick="openImgMenu(event,this)" oncontextmenu="openImgMenu(event,this);return false">').join('');
  const aiHtml=imgHtml
   +(imgs.length?'':(typeof c.result==='string'&&c.result?mdHtml(c.result):'')) /* jsChatFieldTypeSafe: object result must not render [object Object] */
   +(((typeof c.error_text==='string'&&c.error_text)||c.status==='error')?'<p class="err">'+esc(typeof c.error_text==='string'&&c.error_text?c.error_text:'エラーが発生しました'+errReason({error:'理由不明（error_textなし）',error_code:'unknown'})) /* jsChatErrorFallbackReason */+'</p>':'');
  return '<div class="chatitem" id="chatitem-'+c.id+'"><div class="msg msg-human">'+mdHtml(typeof c.message==='string'?c.message:'')+'</div>'
   +(aiHtml?'<div class="msg msg-ai">'+aiHtml+'</div>':'')+'</div>';}).join('');
 const h=document.querySelector('.chathistory');if(h){if(nearBottom)h.scrollTop=h.scrollHeight;h.dataset.loaded='1';}waitFxSync(chatRows.some(c=>['pending','discussing','integrating'].includes(c.status)));loadProjects();}
(async()=>{try{const j=await api('me');csrf=typeof j.csrf==='string'?j.csrf:''; /* jsCsrfUserTypeSafe */showApp(typeof j.username==='string'?j.username:''); /* jsCsrfUserTypeSafe */}
catch(e){clog('session check check-error'+errReason(e));document.getElementById('login').style.display='block'; /* jsSilentInitReason */
 }})();
</script></body></html>
