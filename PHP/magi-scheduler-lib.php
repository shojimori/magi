<?php
// MAGI scheduler shared logic: at the appointed time, run an AI instruction
// (chat -> orchestrator -> workers) or kick a URL (webhook).
// Used by the WebUI (index.php) and the minute tick (magi-scheduler.php).
declare(strict_types=1);

function sched_ensure_table(PDO $db): void {
  $db->exec("CREATE TABLE IF NOT EXISTS schedules(id INTEGER PRIMARY KEY AUTOINCREMENT,username TEXT NOT NULL,project_id INTEGER,name TEXT NOT NULL,action TEXT NOT NULL DEFAULT 'ai',prompt TEXT NOT NULL DEFAULT '',url TEXT NOT NULL DEFAULT '',method TEXT NOT NULL DEFAULT 'GET',body TEXT NOT NULL DEFAULT '',repeat_type TEXT NOT NULL DEFAULT 'once',run_at INTEGER,time_of_day TEXT NOT NULL DEFAULT '',weekdays TEXT NOT NULL DEFAULT '',interval_minutes INTEGER NOT NULL DEFAULT 0,next_run_at INTEGER,enabled INTEGER NOT NULL DEFAULT 1,last_run_at INTEGER,last_status TEXT NOT NULL DEFAULT '',last_chat_id INTEGER,created_at TEXT NOT NULL,updated_at TEXT NOT NULL)");
}
function sched_tz(): DateTimeZone { return new DateTimeZone('Asia/Tokyo'); }
// Next run epoch strictly after $after, or null when finished/invalid.
// $r keys: repeat_type, run_at(epoch), time_of_day(HH:MM), weekdays(csv 0=Sun), interval_minutes
function sched_next(array $r, int $after): ?int {
  if($after<0||$after>4102444800) return null; /* schedNextEpochRange: huge/negative after must not overflow DateTime or interval math */
  /* schedNextTypeSafe: tampered DB rows with array/float fields must not warn or cast-round */
  $type=is_string($r['repeat_type']??null)?$r['repeat_type']:'once';
  if($type==='once'){ $t=sched_int($r['run_at']??null)??0; return ($t>$after&&$t<=4102444800)?$t:null; } /* schedNextEpochRange */
  if($type==='interval'){ $m=sched_int($r['interval_minutes']??null)??0; if($m<5||$m>10080) return null;
    $base=sched_int($r['run_at']??null)??0; if($base<=0||$base>4102444800) $base=$after; /* schedNextEpochRange */
    if($base>$after) return $base;
    $step=$m*60; $next=$base + (sched_int(floor(($after-$base)/$step)+1)??0)*$step; /* schedLibIntStrict */ return $next<=4102444800?$next:null; } /* schedNextResultCap: result past cap must not be stored */
  $tod=is_string($r['time_of_day']??null)?$r['time_of_day']:''; /* schedNextTypeSafe */
  if(!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/',$tod,$m)) return null;
  $days=null;
  if($type==='weekly'){ $days=[];
    foreach(explode(',',is_string($r['weekdays']??null)?$r['weekdays']:'') as $d){ $d=trim($d); /* schedNextTypeSafe */
      if(preg_match('/^[0-6]$/',$d)) $days[sched_int($d)??0]=true; /* schedLibIntStrict */ }
    if(!$days) return null; }
  elseif($type!=='daily') return null;
  $tz=sched_tz();
  $cur=(new DateTimeImmutable('@'.$after))->setTimezone($tz);
  for($i=0;$i<9;$i++){
    $cand=$cur->modify('+'.$i.' days')->setTime(sched_int($m[1]??null)??0,sched_int($m[2]??null)??0,0); /* schedLibIntStrict */
    if($cand->getTimestamp()<=$after) continue;
    if($days!==null && !isset($days[sched_int($cand->format('w'))??0])) continue; /* schedLibIntStrict */
    $ts=$cand->getTimestamp(); return $ts<=4102444800?$ts:null; } /* schedNextResultCap */
  return null;
}
function sched_sstr($v): string { return is_scalar($v) ? (string)$v : ''; } /* schedLibStrict */
function sched_int($v): ?int {
  if(is_int($v)) return $v;
  if(is_string($v)&&preg_match('/^-?[0-9]+$/',trim($v))){ $t=trim($v); /* schedIntOverflowSafe: huge digit strings must not clamp to PHP_INT_MAX */
    $digits=ltrim(ltrim($t,'-'),'0'); if($digits==='') $digits='0';
    $max=(string)PHP_INT_MAX;
    if(strlen($digits)>strlen($max)||(strlen($digits)===strlen($max)&&strcmp($digits,$max)>0)) return null;
    return (int)$t; }
  if(is_float($v)&&is_finite($v)&&floor($v)===$v&&abs($v)<=9007199254740991) return (int)$v;
  return null; }
// Validate a save payload; returns [rowArray, errorString].
function sched_validate(array $b, bool $isOperator, bool $enabled=true): array {
  $s=fn($k)=>is_string($b[$k]??null)?$b[$k]:'';
  $name=trim($s('name')); $action=$s('action'); $prompt=trim($s('prompt'));
  $url=trim($s('url')); $method=strtoupper($s('method')?:'GET'); $body=$s('body');
  $type=$s('repeat_type')?:'once'; $tod=trim($s('time_of_day'));
  if($name===''||mb_strlen($name)>80) return [null,'名前は1〜80字です'];
  if(!in_array($action,['ai','url'],true)) return [null,'種別不正'];
  if($action==='ai'&&($prompt===''||mb_strlen($prompt)>10000)) return [null,'指示は1〜10000字です'];
  if($action==='url'){
    if(!$isOperator) return [null,'URLキックは運用アカウントのみです'];
    if(!in_array($method,['GET','POST'],true)) return [null,'メソッド不正'];
    if(mb_strlen($body)>10000) return [null,'本文は10000字までです'];
    $u=parse_url($url);
    if(!$u||!in_array(strtolower(sched_sstr($u['scheme']??'')) /* schedLibStrict */,['http','https'],true)||empty($u['host'])||strlen($url)>2000
      ||isset($u['user'])||isset($u['pass'])||preg_match('/[\x00-\x20\x7f]/',$url))
      return [null,'URL不正（http/httpsのみ、認証情報入り不可）'];
    if(sched_url_blocked_host(sched_sstr($u['host']) /* schedLibStrict */)) return [null,'そのホストはキックできません'];
  }
  if(!in_array($type,['once','daily','weekly','interval'],true)) return [null,'繰り返し不正'];
  $runAt=null; $weekdays=''; $interval=0;
  if($type==='once'||$type==='interval'){
    $dt=trim($s('run_at_local'));
    if($dt!==''){
      $d=DateTimeImmutable::createFromFormat('Y-m-d\TH:i',$dt,sched_tz());
      $errs=DateTimeImmutable::getLastErrors();
      if(!$d||($errs&&($errs['warning_count']>0||$errs['error_count']>0))){
        $d=DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s',$dt,sched_tz());
        $errs=DateTimeImmutable::getLastErrors();
        if(!$d||($errs&&($errs['warning_count']>0||$errs['error_count']>0))) return [null,'日時不正']; }
      $runAt=$d->getTimestamp();
      if($runAt>time()+10*366*86400) return [null,'実行日時が遠すぎます']; }
    if($type==='once'&&$runAt===null) return [null,'実行日時を指定してください'];
    if($type==='once'&&$enabled&&$runAt<=time()) return [null,'実行日時は未来を指定してください'];
    if($type==='interval'){ $interval=sched_int($b['interval_minutes']??null)??0;
      if($interval<5||$interval>10080) return [null,'間隔は5分〜7日です'];
      if($runAt===null) $runAt=time()+$interval*60; }
  }
  if($type==='daily'||$type==='weekly'){
    if(!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/',$tod)) return [null,'時刻不正'];
  }
  if($type==='weekly'){
    $wd=is_array($b['weekdays']??null)?$b['weekdays']:[];
    $set=[];
    foreach($wd as $d){ $di=sched_int($d); if($di!==null&&$di>=0&&$di<=6) $set[$di]=true; }
    if(!$set) return [null,'曜日を選んでください'];
    $keys=array_keys($set); sort($keys); $weekdays=implode(',',$keys); }
  $row=['name'=>$name,'action'=>$action,'prompt'=>$action==='ai'?$prompt:'',
    'url'=>$action==='url'?$url:'','method'=>$action==='url'?$method:'GET',
    'body'=>$action==='url'&&$method==='POST'?$body:'','repeat_type'=>$type,'run_at'=>$runAt,
    'time_of_day'=>($type==='daily'||$type==='weekly')?$tod:'',
    'weekdays'=>$weekdays,'interval_minutes'=>$interval];
  $row['next_run_at']=sched_next($row,time()-1);
  // For interval with a past start, sched_next(time()-1) may be in the past; recompute forward.
  if($row['next_run_at']!==null&&$row['next_run_at']<=time()&&$type!=='once')
    $row['next_run_at']=sched_next($row,time());
  if($row['next_run_at']===null&&!($type==='once'&&!$enabled))
    return [null,'次回実行を計算できません'];
  return [$row,''];
}
function sched_host_ip(string $host): ?string {
  // Normalise literal hosts incl. inet_aton numeric forms (decimal/0x/octal)
  // that filter_var rejects but the HTTP wrapper still resolves.
  $h=rtrim(strtolower(trim($host,'[]')),'.');
  if(filter_var($h,FILTER_VALIDATE_IP)) return $h;
  if(preg_match('/^(0x[0-9a-f]+|[0-9]+)$/',$h)){
    $n=str_starts_with($h,'0x')?hexdec($h):(strlen($h)>1&&$h[0]==='0'?octdec($h):(float)$h);
    if($n>=0&&$n<=4294967295) return long2ip((int)$n);
    return 'invalid'; }
  if(preg_match('/^[0-9.]+$/',$h)){
    $parts=explode('.',$h); if(count($parts)>4) return 'invalid';
    $vals=[];
    foreach($parts as $p){ if($p==='') return 'invalid';
      $v=str_starts_with(strtolower($p),'0x')?hexdec($p):(strlen($p)>1&&$p[0]==='0'?octdec($p):(float)$p);
      $vals[]=$v; }
    $last=array_pop($vals);
    foreach($vals as $v) if($v>255) return 'invalid';
    $max=pow(256,4-count($vals))-1; if($last>$max) return 'invalid';
    $n=$last; foreach($vals as $i=>$v) $n+=$v*pow(256,3-$i);
    return long2ip((int)$n); }
  return null;
}
function sched_embedded_ipv4(string $ip): ?string {
  /* schedMappedMetadataBlocked: IPv4 embedded in IPv6 (mapped/compatible/NAT64) */
  if(!str_contains($ip,':')) return null;
  $bin=@inet_pton($ip); if($bin===false||strlen($bin)!==16) return null;
  $head=substr($bin,0,12);
  $mapped=str_repeat("\x00",10)."\xff\xff";
  $compat=str_repeat("\x00",12);
  $nat64=inet_pton('64:ff9b::');
  if($head===$mapped||$head===$compat||($nat64!==false&&$head===substr($nat64,0,12)))
    return inet_ntop(substr($bin,12));
  return null; }
function sched_url_blocked_host(string $host): bool {
  $h=rtrim(strtolower(trim($host,'[]')),'.');
  if($h==='metadata.google.internal'||$h==='metadata') return true;
  $ip=sched_host_ip($host);
  if($ip==='invalid') return true;
  if($ip!==null){
    // Cloud metadata endpoints are never a legitimate webhook target here.
    if($ip==='169.254.169.254') return true;
    if(sched_embedded_ipv4($ip)==='169.254.169.254') return true;
    $bin=@inet_pton($ip);
    if($bin!==false&&strlen($bin)===16
      &&$bin===inet_pton('fd00:ec2::254')) return true;
  }
  return false;
}
function sched_private_host(string $host): bool {
  $h=rtrim(strtolower(trim($host,'[]')),'.');
  if($h==='localhost'||str_ends_with($h,'.localhost')) return true;
  $ip=sched_host_ip($host); if($ip===null) return false; if($ip==='invalid') return true;
  $emb=sched_embedded_ipv4($ip);
  if($emb!==null&&filter_var($emb,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)===false) return true;
  return filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)===false;
}
function sched_host_resolves_private(string $host): bool {
  // Redirect target hostnames must not resolve into private/reserved
  // space (DNS rebinding past the literal-host check).
  $h=rtrim(strtolower(trim($host,'[]')),'.');
  if(sched_host_ip($h)!==null) return sched_private_host($h);
  $ips=@gethostbynamel($h)?:[];
  foreach(@dns_get_record($h,DNS_AAAA)?:[] as $rec)
    if(!empty($rec['ipv6'])) $ips[]=$rec['ipv6'];
  foreach($ips as $ip){
    if($ip==='169.254.169.254') return true;
    /* schedLibRedirectSafe: DNS may return mapped/NAT64 embedded IPv4 */
    $emb=sched_embedded_ipv4($ip);
    if($emb!==null&&filter_var($emb,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)===false)
      return true;
    if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)===false)
      return true; }
  return false; }
function sched_resolve_redirect(array $u,string $loc): ?string {
  /* schedLibRedirectSafe: fragments/control/space never go to the wire */
  $loc=trim($loc);
  if($loc===''||preg_match('/[\x00-\x20\x7f]/',$loc)) return null;
  $hash=strpos($loc,'#'); if($hash!==false) $loc=substr($loc,0,$hash);
  if($loc==='') return null;
  $scheme=strtolower(sched_sstr($u['scheme']) /* schedLibStrict */);
  if(preg_match('#^https?://#i',$loc)) return $loc;
  if(str_starts_with($loc,'//')) return $scheme.':'.$loc;
  $origin=$scheme.'://'.$u['host'].(isset($u['port'])?':'.$u['port']:'');
  if(str_starts_with($loc,'/')) return $origin.$loc;
  if(str_starts_with($loc,'?')) return $origin.($u['path']??'/').$loc;
  if(preg_match('#^[a-z][a-z0-9+.-]*:#i',$loc)) return null;
  $dir=(preg_replace('#/[^/]*$#','/',sched_sstr($u['path']??'/')) ?? '/') /* schedLibStrict */;
  /* schedLibRedirectSafe: resolve ./ and ../ against the base directory */
  $qpos=strpos($loc,'?'); $lpath=$qpos===false?$loc:substr($loc,0,$qpos);
  $lquery=$qpos===false?'':substr($loc,$qpos);
  $parts=[];
  foreach(explode('/',($dir??'/').$lpath) as $seg){
    if($seg===''||$seg==='.') continue;
    if($seg==='..'){ array_pop($parts); continue; }
    $parts[]=$seg; }
  return $origin.'/'.implode('/',$parts).$lquery;
}
// Kick a URL. Returns status text. Redirects are followed manually (max 3)
// with the same host block re-checked; response body is not stored.
function sched_kick_url(string $url,string $method,string $body): string {
  if(!in_array($method,['GET','POST'],true)) return 'error: メソッド不正'; /* schedLibRedirectSafe */
  for($hop=0;$hop<4;$hop++){
    $u=parse_url($url);
    /* schedKickUrlStrict: userinfo/fragment/control chars never go to the wire, even from a tampered row */
    if(!$u||!in_array(strtolower(sched_sstr($u['scheme']??'')) /* schedLibStrict */,['http','https'],true)||empty($u['host'])
      ||isset($u['user'])||isset($u['pass'])||isset($u['fragment'])||strlen($url)>2000
      ||preg_match('/[\x00-\x20\x7f]/',$url))
      return 'error: URL不正';
    if(sched_url_blocked_host(sched_sstr($u['host']) /* schedLibStrict */)) return 'error: ホスト拒否';
    $headers="User-Agent: MAGI-Scheduler/1.0\r\nAccept: */*\r\n";
    $content=null;
    if($method==='POST'){ $content=$body;
      $headers.="Content-Type: application/json\r\n"; }
    $ctx=stream_context_create(['http'=>['method'=>$method,'header'=>$headers,
      'content'=>$content,'timeout'=>10,'ignore_errors'=>true,'follow_location'=>0],
      'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
    $http_response_header=null;
    $fp=@fopen($url,'rb',false,$ctx);
    $resp=false;
    if($fp){ $resp=fread($fp,65536); fclose($fp); }
    $statusLine=$http_response_header[0]??'';
    if(!preg_match('#^HTTP/\S+ (\d{3})#',$statusLine,$m)) return 'error: 応答なし';
    $code=sched_int($m[1]??null)??0; /* schedLibIntStrict */
    if(in_array($code,[301,302,303,307,308],true)){
      $loc=null;
      foreach($http_response_header as $h) if(stripos($h,'Location:')===0) $loc=trim(substr($h,9));
      if($loc===null||$loc==='') return 'HTTP '.$code;
      $next=sched_resolve_redirect($u,$loc);
      if($next===null) return 'HTTP '.$code;
      $nu=parse_url($next);
      // A redirect must not bounce the kick into loopback/private/metadata
      // space; an operator-typed initial local URL stays allowed.
      if(!$nu||empty($nu['host'])||isset($nu['user'])||isset($nu['pass'])
        ||sched_url_blocked_host((string)$nu['host'])
        ||sched_private_host((string)$nu['host'])
        ||sched_host_resolves_private((string)$nu['host']))
        return 'error: リダイレクト先拒否';
      $url=$next;
      if($code===303||(($code===301||$code===302)&&$method==='POST')) $method='GET';
      continue; }
    return 'HTTP '.$code.($resp===false?'':' ('.strlen($resp).' bytes)');
  }
  return 'error: リダイレクト過多';
}
// Execute one schedule row now. Returns [statusText, chatId|null, deferSeconds].
// defer>0 means: do not consume the schedule; retry after that many seconds
// (safe-stop / pending cap), so a one-shot is not lost.
function sched_execute(PDO $db,array $r,string $dataDir,string $orchestrator,string $rateState): array {
  $now=time();
  if(sched_sstr($r['action']) /* schedLibStrict */==='url'){
    $st=sched_kick_url(sched_sstr($r['url']) /* schedLibStrict */,sched_sstr($r['method']) /* schedLibStrict */,sched_sstr($r['body']) /* schedLibStrict */);
    return [$st,null,0]; }
  /* schedLibRedirectSafe: bounded rate-state read */
  /* schedRateStrict: "false" string is not stopped; existing corrupt/oversize state defers instead of firing */
  $rateExists=is_link($rateState)||is_file($rateState); /* schedRateLinkSafe: symlink state must not be followed; treat as unknown and defer */
  $rateRaw=(!$rateExists||is_link($rateState))?false:@file_get_contents($rateState,false,null,0,1048577);
  $rate=($rateRaw===false||strlen($rateRaw)>1048576)?null:@json_decode($rateRaw,true);
  if($rateExists&&!is_array($rate)){
    if(is_link($rateState)) error_log('magi sched rate state unknown reason=link'); /* schedRateStateReadLog: an existing rate state that cannot be read (link/unreadable/oversize) defers with the same status text as a corrupt one */
    elseif($rateRaw===false) error_log('magi sched rate state unknown reason=unreadable'); /* schedRateStateReadLog */
    elseif(strlen($rateRaw)>1048576) error_log('magi sched rate state unknown reason=oversize'); /* schedRateStateReadLog */
    elseif(json_last_error()!==JSON_ERROR_NONE) error_log('magi sched rate state unknown reason=decode'); /* schedRateStateDecodeLog: a corrupt rate state defers with the same status text as an unreadable one */
    else error_log('magi sched rate state unknown reason=not_array'); /* schedRateStateDecodeLog */
  }
  if($rateExists&&!is_array($rate)) return ['安全停止状態不明のため延期',null,300];
  if(is_array($rate)&&($rate['safe_stop']??false)===true) return ['安全停止中のため延期',null,300];
  $pid=$r['project_id']===null?null:sched_int($r['project_id']); /* schedExecutePidStrict: tampered '1.9' must not execute into project 1 */
  if($r['project_id']!==null&&($pid===null||$pid<=0)) return ['error: プロジェクトが不正です',null,0];
  // Count + insert atomically so parallel manual runs / ticks cannot
  // push the account past the pending cap.
  $db->exec('BEGIN IMMEDIATE');
  try{
    $st=$db->prepare("SELECT COUNT(*) FROM chat WHERE username=? AND state IN ('pending','discussing','integrating')");
    $st->execute([sched_sstr($r['username']) /* schedLibStrict */]); $pending=sched_int($st->fetchColumn())??0; /* schedLibIntStrict */ $st->closeCursor();
    if($pending>=30){ $db->exec('ROLLBACK'); return ['実行中が多いため延期',null,300]; }
    if($pid!==null){
      $st=$db->prepare("SELECT kind FROM projects WHERE id=?"); $st->execute([$pid]);
      $kind=$st->fetchColumn(); $st->closeCursor();
      if($kind===false){ $db->exec('ROLLBACK'); return ['error: プロジェクトがありません',null,0]; }
      if((string)$kind==='translate'){ $db->exec('ROLLBACK'); return ['error: 翻訳チャンネルには設定できません',null,0]; }
      $st=$db->prepare("SELECT status FROM project_members WHERE project_id=? AND username=?");
      $st->execute([$pid,sched_sstr($r['username']) /* schedLibStrict */]); $ms=$st->fetchColumn(); $st->closeCursor();
      if($ms!=='member'){ $db->exec('ROLLBACK'); return ['error: プロジェクト権限がありません',null,0]; }
    }
    $disp='⏰ '.sched_sstr($r['name']) /* schedLibStrict */."\n".sched_sstr($r['prompt']) /* schedLibStrict */;
    $db->prepare("INSERT INTO chat(message,task_id,created_at,attachments,context,state,project_id,username) VALUES(?,NULL,datetime('now','+9 hours'),'[]',?,'pending',?,?)")
      ->execute([$disp,sched_sstr($r['prompt']) /* schedLibStrict */,$pid,sched_sstr($r['username']) /* schedLibStrict */]);
    $chatId=sched_int($db->lastInsertId())??0; /* schedLibIntStrict */
    $db->exec('COMMIT');
  }catch(Throwable $e){ try{ $db->exec('ROLLBACK'); }catch(Throwable $e2){ error_log('magi sched execute rollback error class='. get_class($e2)); /* schedRollbackFailLog: a failed rollback was swallowed, leaving the transaction state unknown */ } throw $e; }
  $logPath=$dataDir.'/orchestrator.log'; if(is_link($logPath)) @unlink($logPath); /* auxOrchLogLinkSafe: shell >> must not append through a planted symlink */
  $cmd='nohup php '.escapeshellarg($orchestrator).' '.$chatId.' >> '
    .escapeshellarg($logPath).' 2>&1 &';
  exec($cmd,$execOut,$execCode); if($execCode!==0) error_log('magi sched launch error stage=orchestrator chat='.$chatId); /* schedLaunchExecLog: a failed orchestrator launch leaves the scheduled chat in 'pending' forever; the launch result must be checked */
  if($execCode===0) error_log('magi sched launch ok schedule='.(int)(sched_int($r['id']??null)??0).' chat='.$chatId); /* schedLaunchLinkLog: a successful launch left no record tying the schedule to the chat it created (the schedules row keeps only last_chat_id, and the chat row carries no schedule reference), so when the orchestrator later logged an enqueue or wait failure for that chat, nothing in any log named the schedule that had fired it; the launch-time link is now traced. The outcome itself still never propagates back into last_status -- that stays launch-time only, as inventoried in round 215 */
  return ['AI指示を投入 (chat '.$chatId.')',$chatId,0];
}
function sched_row_out(array $r): array {
  /* schedRowOutStrictInt: tampered text like '1e999'/'1.9' must not cast to 1 */
  $si=fn($k)=>sched_int($r[$k]??null);
  return ['id'=>$si('id')??0,'name'=>sched_sstr($r['name']) /* schedLibStrict */,'action'=>sched_sstr($r['action']) /* schedLibStrict */,
    'prompt'=>sched_sstr($r['prompt']) /* schedLibStrict */,'url'=>sched_sstr($r['url']) /* schedLibStrict */,'method'=>sched_sstr($r['method']) /* schedLibStrict */,
    'body'=>sched_sstr($r['body']) /* schedLibStrict */,'project_id'=>$r['project_id']===null?null:$si('project_id'),
    'repeat_type'=>sched_sstr($r['repeat_type']) /* schedLibStrict */,
    'run_at'=>$r['run_at']===null?null:$si('run_at'),
    'time_of_day'=>sched_sstr($r['time_of_day']) /* schedLibStrict */,'weekdays'=>sched_sstr($r['weekdays']) /* schedLibStrict */,
    'interval_minutes'=>$si('interval_minutes')??0,
    'next_run_at'=>$r['next_run_at']===null?null:$si('next_run_at'),
    'enabled'=>($si('enabled')??0)!==0?1:0,'last_run_at'=>$r['last_run_at']===null?null:$si('last_run_at'),
    'last_status'=>sched_sstr($r['last_status']) /* schedLibStrict */,
    'last_chat_id'=>$r['last_chat_id']===null?null:$si('last_chat_id')];
}
