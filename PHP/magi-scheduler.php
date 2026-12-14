<?php
// MAGI scheduler tick: run due schedules (AI instruction / URL kick).
// Invoked every minute by magi-scheduler.timer (www-data), or manually:
//   php magi-scheduler.php            due schedules only
//   php magi-scheduler.php --force=ID run one schedule now (even if disabled)
declare(strict_types=1);
require_once __DIR__ . '/paths.php';
$WEBUI_DB=MAGI_WEBUI_DB;
$DATA_DIR=MAGI_STATE_DIR;
$ORCHESTRATOR=MAGI_PHP_DIR . '/magi-chat-orchestrator.php';
$RATE_STATE=MAGI_RATE_LIMIT_STATE;
require_once __DIR__ . '/magi-scheduler-lib.php';

/* schedulerArgStrict: one strict --force only; unknown args must not tick */
$forceId=0;
foreach(array_slice($argv,1) as $a){
  if($forceId!==0||!preg_match('/^--force=([1-9][0-9]{0,17})$/',$a,$m)){
    fwrite(STDERR,"usage: magi-scheduler.php [--force=ID]\n"); exit(2); }
  $forceId=sched_int($m[1]??null)??0; /* schedulerAuxStrict */ }


$lockPath=$DATA_DIR.'/scheduler.lock'; /* auxLockLinkSafe: symlink/FIFO lock must not lock external file or block */
$lock=(is_link($lockPath)||(file_exists($lockPath)&&!is_file($lockPath)))?false:@fopen($lockPath,'c');
if($lock&&(is_link($lockPath)||!is_file($lockPath))){ fclose($lock); $lock=false; }
// schedulerLockRequired: running unlocked could double-fire schedules
if(!$lock){ echo "lock failed\n"; exit(1); }
if(!flock($lock,LOCK_EX|LOCK_NB)){ echo "already running\n"; exit(0); }

$db=new PDO('sqlite:'.$WEBUI_DB);
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA busy_timeout=10000');
sched_ensure_table($db);
// Recover one-shots claimed by a tick that died before executing:
// claim leaves enabled=1/next_run_at=NULL (see below); a user-disabled
// one-shot has enabled=0, so this cannot resurrect it.
try{ $db->exec("UPDATE schedules SET next_run_at=strftime('%s','now') WHERE enabled=1 AND next_run_at IS NULL AND repeat_type='once' AND updated_at<datetime('now','+9 hours','-10 minutes')"); }catch(Throwable $e){ error_log('magi scheduler oneshot recovery failed class='.get_class($e)); } /* schedRecoveryUpdateFailLog */

$now=time(); $due=[];
if($forceId>0){
  $st=$db->prepare("SELECT * FROM schedules WHERE id=?"); $st->execute([$forceId]);
  $r=$st->fetch(PDO::FETCH_ASSOC); if($r) $due=[$r];
} else {
  // Claim due rows atomically: advance/disable first so a crash or a second
  // tick cannot double-fire. Deferral (safe-stop) rewrites next_run_at below.
  $db->exec('BEGIN IMMEDIATE');
  try{
    $st=$db->prepare("SELECT * FROM schedules WHERE enabled=1 AND next_run_at IS NOT NULL AND next_run_at<=? ORDER BY next_run_at LIMIT 10");
    $st->execute([$now]); $due=$st->fetchAll(PDO::FETCH_ASSOC);
    foreach($due as &$r){
      $next=sched_next($r,$now); $r['_claimed_next']=$next;
      if($next===null)
        // One-shot claim: keep enabled=1 with next_run_at=NULL so a
        // deferral can re-arm it and a user disable (enabled=0) during
        // execution stays distinguishable. Disabled after execution.
        $db->prepare("UPDATE schedules SET enabled=1,next_run_at=NULL,updated_at=datetime('now','+9 hours') WHERE id=?")->execute([(sched_int($r['id'])??0) /* schedulerIdStrict */]);
      else
        $db->prepare("UPDATE schedules SET next_run_at=?,updated_at=datetime('now','+9 hours') WHERE id=?")->execute([$next,(sched_int($r['id'])??0) /* schedulerIdStrict */]);
    }
    unset($r);
    $db->exec('COMMIT');
  }catch(Throwable $e){ $db->exec('ROLLBACK'); throw $e; }
}

foreach($due as $r){
  try{
    [$status,$chatId,$defer]=sched_execute($db,$r,$DATA_DIR,$ORCHESTRATOR,$RATE_STATE);
  }catch(Throwable $e){ $status='error: '.mb_substr($e->getMessage(),0,200); $chatId=null; $defer=0; }
  if($defer>0&&$forceId===0){
    // Not consumed: re-arm shortly (one-shot stays enabled), but only if
    // the row was not disabled/edited while executing.
    $db->prepare("UPDATE schedules SET enabled=1,next_run_at=?,last_status=?,updated_at=datetime('now','+9 hours') WHERE id=? AND enabled=1 AND next_run_at IS ?")
      ->execute([time()+$defer,mb_substr($status,0,300),(sched_int($r['id'])??0) /* schedulerIdStrict */,$r['_claimed_next']??null]);
  } else {
    if($forceId>0)
      $db->prepare("UPDATE schedules SET last_run_at=?,last_status=?,last_chat_id=?,updated_at=datetime('now','+9 hours') WHERE id=?")
        ->execute([time(),mb_substr($status,0,300),$chatId,(sched_int($r['id'])??0) /* schedulerIdStrict */]);
    else
      // Claimed one-shot (no next occurrence) is finished now; repeating
      // schedules keep their enabled state/next_run_at from the claim.
      $db->prepare("UPDATE schedules SET enabled=CASE WHEN ? IS NULL THEN 0 ELSE enabled END,last_run_at=?,last_status=?,last_chat_id=?,updated_at=datetime('now','+9 hours') WHERE id=?")
        ->execute([$r['_claimed_next']??null,time(),mb_substr($status,0,300),$chatId,(sched_int($r['id'])??0) /* schedulerIdStrict */]);
    try{ $db->prepare("INSERT INTO audit(action,detail,created_at) VALUES('schedule_run',?,datetime('now','+9 hours'))")
      ->execute([mb_substr('schedule '.(sched_int($r['id'])??0) /* schedulerIdStrict */.' '.sched_sstr($r['action'] ?? '') /* schedulerAuxStrict */.' '.$status,0,500)]); }catch(Throwable $e){ error_log('magi scheduler audit insert failed class='.get_class($e)); } /* schedAuditInsertFailLog */
  }
  echo date('Y-m-d H:i:s'),' schedule ',(sched_int($r['id'])??0) /* schedulerIdStrict */,' ',sched_sstr($r['action'] ?? '') /* schedulerAuxStrict */,' ',
    str_replace(["\r","\n"],' ',$status),"\n"; /* schedulerArgStrict log line */
}
flock($lock,LOCK_UN); fclose($lock);
