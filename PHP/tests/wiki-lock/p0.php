<?php
// P0故障注入試験ハーネス（設計記録 統合P0試験 20項目の自動分）
// 実行主体: magiwiki（テスト資格・テスト状態・テストWikiコピーに対して実行）
// 使い方: php p0.php [P0-01,P0-02,...]   （無指定で全自動分）
declare(strict_types=1);

$GW = '/var/magi-test-wiki/app/PHP/app/wiki-lock.php';
$BASE_ENV = [
    'HOME' => '/var/magi/state/wiki-lock-test',
    'MAGI_WLOCK_REDIS_PORT' => '6380',
    'MAGI_WLOCK_CRED_FILE' => '/etc/magi/redis-lock/credentials-test.json',
    'MAGI_WLOCK_STATE_DIR' => '/var/magi/state/wiki-lock-test',
    'MAGI_WLOCK_ROOT_WIKI' => '/var/magi-test-wiki/wiki',
    'MAGI_WLOCK_ROOT_PERSONA' => '/var/magi-test-wiki/persona',
    'MAGI_WLOCK_ROOT_MCP' => '/var/magi-test-wiki/mcp',
    'MAGI_WLOCK_TEST' => '1',
    'MAGI_WLOCK_NOTIFY_CAPTURE' => '/var/magi/state/wiki-lock-test/notify-capture.jsonl',
];
// 既定の短縮パラメータ（L=4s, R=1s, M=20s, S=1s, P=60s）
$FAST = ['MAGI_WLOCK_L_MS' => '4000', 'MAGI_WLOCK_R_MS' => '1000', 'MAGI_WLOCK_M_MS' => '20000',
         'MAGI_WLOCK_S_MS' => '1000', 'MAGI_WLOCK_P_MS' => '60000', 'MAGI_WLOCK_FLOCK_WAIT_MS' => '3000'];
$RESULTS = [];

function gw(array $env, array $args, ?string $stdin = null): array
{
    global $GW, $BASE_ENV;
    $e = array_merge($BASE_ENV, $env);
    $cmd = array_merge(['/usr/bin/php', $GW], $args);
    $envStr = '';
    foreach ($e as $k => $v) $envStr .= $k . '=' . escapeshellarg($v) . ' ';
    $full = $envStr . implode(' ', array_map('escapeshellarg', $cmd));
    $proc = proc_open(['bash', '-c', $full], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if ($stdin !== null) fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($proc);
    $j = json_decode(trim((string) $out), true);
    return ['code' => $code, 'json' => is_array($j) ? $j : null, 'raw' => $out, 'err' => $err];
}
function gw_bg(array $env, array $args): array
{
    global $GW, $BASE_ENV;
    $e = array_merge($BASE_ENV, $env);
    $envStr = '';
    foreach ($e as $k => $v) $envStr .= $k . '=' . escapeshellarg($v) . ' ';
    $full = $envStr . '/usr/bin/php ' . escapeshellarg($GW) . ' ' . implode(' ', array_map('escapeshellarg', $args));
    $proc = proc_open(['bash', '-c', $full], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    return ['proc' => $proc, 'pipes' => $pipes];
}
function bg_collect(array $h): array
{
    $out = stream_get_contents($h['pipes'][1]);
    $err = stream_get_contents($h['pipes'][2]);
    fclose($h['pipes'][1]); fclose($h['pipes'][2]);
    $code = proc_close($h['proc']);
    $j = json_decode(trim((string) $out), true);
    return ['code' => $code, 'json' => is_array($j) ? $j : null, 'raw' => $out, 'err' => $err];
}
function admin_redis(): Redis
{
    $c = json_decode(file_get_contents('/etc/magi/redis-lock/credentials-test.json'), true);
    $r = new Redis();
    $r->connect('127.0.0.1', 6380, 2.0);
    $r->auth(['admin', $c['admin']]);
    return $r;
}
function reset_all(): void
{
    $r = admin_redis();
    $r->flushAll();
    foreach (glob('/var/magi/state/wiki-lock-test/sessions/*.json') ?: [] as $f) unlink($f);
    foreach (['pause-gate', 'clock-anomaly.json', 'flock-hold.json'] as $f) @unlink('/var/magi/state/wiki-lock-test/' . $f);
    gw([], ['epoch-rotate']);
}
function report(string $id, bool $pass, string $detail): void
{
    global $RESULTS;
    $RESULTS[$id] = [$pass, $detail];
    echo $id . ' ' . ($pass ? 'PASS' : 'FAIL') . ' ' . $detail . "\n";
}
function page_write(string $wiki, string $page, string $content): void
{
    $roots = ['wiki' => '/var/magi-test-wiki/wiki', 'persona' => '/var/magi-test-wiki/persona', 'mcp' => '/var/magi-test-wiki/mcp'];
    file_put_contents($roots[$wiki] . '/' . $page, $content);
}
function page_read(string $wiki, string $page): ?string
{
    $roots = ['wiki' => '/var/magi-test-wiki/wiki', 'persona' => '/var/magi-test-wiki/persona', 'mcp' => '/var/magi-test-wiki/mcp'];
    $c = @file_get_contents($roots[$wiki] . '/' . $page);
    return $c === false ? null : $c;
}
function draft(string $name, string $content): string
{
    $dir = '/var/magi/state/wiki-lock-test/staging';
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    $p = $dir . '/' . $name;
    file_put_contents($p, $content);
    return $p;
}
function session_file(string $wiki, string $page): string
{
    return '/var/magi/state/wiki-lock-test/sessions/' . $wiki . '__' . $page . '.json';
}
function redis_now_ms(Redis $r): int
{
    $t = $r->time();
    return (int) $t[0] * 1000 + intdiv((int) $t[1], 1000);
}

$only = isset($argv[1]) ? explode(',', $argv[1]) : null;
function want(string $id): bool
{
    global $only;
    return $only === null || in_array($id, $only, true);
}

// ---------- P0-01 同時取得・別名・Wiki間独立 ----------
if (want('P0-01')) {
    reset_all();
    page_write('wiki', 'page-a.md', "A1\n");
    $handles = [];
    for ($i = 0; $i < 8; $i++) $handles[] = gw_bg($GLOBALS['FAST'], ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'race' . $i]);
    $ok = 0; $busy = 0;
    foreach ($handles as $h) { $r = bg_collect($h); if (($r['json']['ok'] ?? false) === true) $ok++; elseif (($r['json']['err'] ?? '') === 'BUSY') $busy++; }
    $r2 = gw($GLOBALS['FAST'], ['acquire', '--wiki', 'wiki', '--page', 'page-b.md', '--actor', 'other']);
    $r3 = gw($GLOBALS['FAST'], ['acquire', '--wiki', 'persona', '--page', 'p.md', '--actor', 'other']);
    // 別名パス（.. を含む相対指定とシンボリックリンク）は同一キーへ正規化される
    $r4 = gw($GLOBALS['FAST'], ['acquire', '--wiki', 'wiki', '--page', 'sub/../page-a.md', '--actor', 'alias']);
    @symlink('/var/magi-test-wiki/wiki/page-a.md', '/var/magi-test-wiki/wiki/link-a.md');
    $r5 = gw($GLOBALS['FAST'], ['acquire', '--wiki', 'wiki', '--page', 'link-a.md', '--actor', 'alias2']);
    @unlink('/var/magi-test-wiki/wiki/link-a.md');
    $pass = $ok === 1 && $busy === 7 && ($r2['json']['ok'] ?? false) && ($r3['json']['ok'] ?? false)
        && (($r4['json']['err'] ?? '') === 'BUSY') && (($r5['json']['err'] ?? '') === 'BUSY');
    report('P0-01', $pass, "race ok=$ok busy=$busy otherPage=" . json_encode($r2['json']['ok'] ?? null) . " otherWiki=" . json_encode($r3['json']['ok'] ?? null) . " alias=" . ($r4['json']['err'] ?? '?') . "/" . ($r5['json']['err'] ?? '?'));
}

// ---------- P0-02 論理Expire境界 ----------
if (want('P0-02')) {
    reset_all();
    $r = admin_redis();
    $now = redis_now_ms($r);
    $epoch = $r->get('lock:epoch');
    // expire_at == now の値を直接作る（境界一致＝失効の確認）
    $val = json_encode(['schema' => 1, 'epoch' => $epoch, 'owner' => 'u1', 'actor' => 'craft',
        'acquired_at_ms' => $now - 1000, 'expire_at_ms' => $now, 'max_until_ms' => $now + 10000, 'base_hash' => 'ABSENT', 'renew_count' => 0]);
    $r->set('lock:page:wiki:page-a.md', $val, ['px' => 60000]);
    $st = gw($GLOBALS['FAST'], ['status']);
    $state = null;
    foreach ($st['json']['locks'] ?? [] as $l) if ($l['key'] === 'lock:page:wiki:page-a.md') $state = $l['state'];
    // 実フロー: L=3000で取得し、失効前はVALID、失効後はEXPIRED
    reset_all();
    page_write('wiki', 'page-a.md', "A2\n");
    $env = array_merge($GLOBALS['FAST'], ['MAGI_WLOCK_L_MS' => '3000']);
    $a = gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'b1']);
    $st1 = gw($env, ['status']);
    usleep(3400000);
    $st2 = gw($env, ['status']);
    $s1 = $s2 = null;
    foreach ($st1['json']['locks'] ?? [] as $l) $s1 = $l['state'];
    foreach ($st2['json']['locks'] ?? [] as $l) $s2 = $l['state'];
    report('P0-02', $state === 'EXPIRED' && ($a['json']['ok'] ?? false) && $s1 === 'VALID' && $s2 === 'EXPIRED',
        "boundaryEq=$state flowBefore=$s1 flowAfter=$s2");
}

// ---------- P0-03 保持者死亡・物理キー残留・上限 ----------
if (want('P0-03')) {
    reset_all();
    page_write('wiki', 'page-a.md', "A3\n");
    $env = array_merge($GLOBALS['FAST'], ['MAGI_WLOCK_L_MS' => '3000', 'MAGI_WLOCK_M_MS' => '9000', 'MAGI_WLOCK_R_MS' => '800']);
    $a = gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'doomed']);
    // 延長ループを別プロセスで回して途中で殺す（保持者死亡の模擬）
    $loop = gw_bg($env, ['renew-loop', '--session', session_file('wiki', 'page-a.md')]);
    usleep(1500000);
    $st = proc_get_status($loop['proc']);
    posix_kill($st['pid'], 9);
    bg_collect($loop);
    shell_exec('pkill -9 -f renew-loop 2>/dev/null');
    usleep(3600000); // 論理失効を待つ（最終延長から3秒超）
    $r = admin_redis();
    $pttl = (int) $r->pttl('lock:page:wiki:page-a.md');
    $b = gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'successor']);
    // 上限: L=2000,M=5000 で延長を繰り返すと MAXED になり expire<=max_until
    reset_all();
    $env2 = array_merge($GLOBALS['FAST'], ['MAGI_WLOCK_L_MS' => '2000', 'MAGI_WLOCK_M_MS' => '5000', 'MAGI_WLOCK_R_MS' => '500', 'MAGI_WLOCK_S_MS' => '500']);
    gw($env2, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'cap']);
    $maxed = false; $withinCap = true;
    for ($i = 0; $i < 12; $i++) {
        $rn = gw($env2, ['renew', '--session', session_file('wiki', 'page-a.md')]);
        $val = json_decode((string) $r->get('lock:page:wiki:page-a.md'), true);
        if (is_array($val) && $val['expire_at_ms'] > $val['max_until_ms']) $withinCap = false;
        if (($rn['json']['err'] ?? '') === 'MAXED') { $maxed = true; break; }
        usleep(300000);
    }
    report('P0-03', ($a['json']['ok'] ?? false) && $pttl > 0 && ($b['json']['result'] ?? '') === 'TAKEN_OVER' && $maxed && $withinCap,
        "pttlAfterDeath=$pttl takeover=" . ($b['json']['result'] ?? '?') . " maxed=" . json_encode($maxed) . " withinCap=" . json_encode($withinCap));
}

// ---------- P0-04 連続シーケンス（失効→残存→新保持者→旧保持者復帰） ----------
if (want('P0-04')) {
    reset_all();
    page_write('wiki', 'page-a.md', "ORIGINAL\n");
    $env = array_merge($GLOBALS['FAST'], ['MAGI_WLOCK_L_MS' => '3000']);
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'old']);
    $oldSession = json_decode(file_get_contents(session_file('wiki', 'page-a.md')), true);
    file_put_contents('/var/magi/state/wiki-lock-test/staging/old-session.json', json_encode($oldSession));
    usleep(3400000);
    $b = gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'new']);
    $rn = gw($env, ['renew', '--session', '/var/magi/state/wiki-lock-test/staging/old-session.json']);
    $rl = gw($env, ['release', '--session', '/var/magi/state/wiki-lock-test/staging/old-session.json']);
    $d = draft('old-draft.txt', "OLD OVERWRITE\n");
    $sv = gw($env, ['save', '--session', '/var/magi/state/wiki-lock-test/staging/old-session.json', '--content', $d]);
    $contentAfter = page_read('wiki', 'page-a.md');
    $d2 = draft('new-draft.txt', "NEW CONTENT\n");
    $sv2 = gw($env, ['save', '--session', session_file('wiki', 'page-a.md'), '--content', $d2]);
    $pass = ($b['json']['result'] ?? '') === 'TAKEN_OVER'
        && (($rn['json']['err'] ?? '') === 'NOT_OWNER')
        && (($rl['json']['err'] ?? '') === 'NOT_OWNER')
        && !($sv['json']['ok'] ?? false)
        && $contentAfter === "ORIGINAL\n"
        && ($sv2['json']['ok'] ?? false) && page_read('wiki', 'page-a.md') === "NEW CONTENT\n";
    report('P0-04', $pass, "takeover=" . ($b['json']['result'] ?? '?') . " oldRenew=" . ($rn['json']['err'] ?? '?') . " oldRelease=" . ($rl['json']['err'] ?? '?') . " oldSaveOk=" . json_encode($sv['json']['ok'] ?? null) . " newSaveOk=" . json_encode($sv2['json']['ok'] ?? null));
}

// ---------- P0-05 奪取と旧保持者の延長・解放の競合 ----------
if (want('P0-05')) {
    reset_all();
    page_write('wiki', 'page-a.md', "A5\n");
    $env = array_merge($GLOBALS['FAST'], ['MAGI_WLOCK_L_MS' => '2500']);
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'old']);
    copy(session_file('wiki', 'page-a.md'), '/var/magi/state/wiki-lock-test/staging/old5.json');
    usleep(2900000);
    $h1 = gw_bg($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'new']);
    $h2 = gw_bg($env, ['renew', '--session', '/var/magi/state/wiki-lock-test/staging/old5.json']);
    $rb = bg_collect($h1); $ro = bg_collect($h2);
    $h3 = gw_bg($env, ['release', '--session', '/var/magi/state/wiki-lock-test/staging/old5.json']);
    $rr = bg_collect($h3);
    $r = admin_redis();
    $val = json_decode((string) $r->get('lock:page:wiki:page-a.md'), true);
    $newSession = json_decode((string) @file_get_contents(session_file('wiki', 'page-a.md')), true);
    $intact = is_array($val) && is_array($newSession) && ($val['owner'] ?? null) === ($newSession['uuid'] ?? 'none');
    $pass = ($rb['json']['result'] ?? '') === 'TAKEN_OVER' && !($ro['json']['ok'] ?? false) && !($rr['json']['ok'] ?? false) && $intact;
    report('P0-05', $pass, "takeover=" . ($rb['json']['result'] ?? '?') . " oldRenewOk=" . json_encode($ro['json']['ok'] ?? null) . " oldReleaseOk=" . json_encode($rr['json']['ok'] ?? null) . " intact=" . json_encode($intact));
}

// ---------- P0-06 版照合後・rename直前停止→失効→後発 ----------
if (want('P0-06')) {
    reset_all();
    page_write('wiki', 'page-a.md', "BEFORE\n");
    $env = array_merge($GLOBALS['FAST'], ['MAGI_WLOCK_L_MS' => '4000', 'MAGI_WLOCK_FLOCK_WAIT_MS' => '2500', 'MAGI_WLOCK_TEST_PAUSE_BEFORE_RENAME' => '1']);
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'saver']);
    $d = draft('p6.txt', "AFTER\n");
    file_put_contents('/var/magi/state/wiki-lock-test/pause-gate', '1');
    $save = gw_bg($env, ['save', '--session', session_file('wiki', 'page-a.md'), '--content', $d]);
    usleep(1500000); // 保存がflock保持・承認済み・rename直前で停止しているはず
    $during = page_read('wiki', 'page-a.md');
    // 後発取得はflockで阻まれる（論理失効後も割り込めない）
    usleep(3200000); // 論理失効を跨ぐ
    $b = gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'late']);
    unlink('/var/magi/state/wiki-lock-test/pause-gate');
    $sv = bg_collect($save);
    $afterSave = page_read('wiki', 'page-a.md');
    $c = gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'after']);
    $pass = $during === "BEFORE\n" && !($b['json']['ok'] ?? false) && (($b['json']['err'] ?? '') === 'FLOCK_TIMEOUT')
        && ($sv['json']['ok'] ?? false) && $afterSave === "AFTER\n" && ($c['json']['ok'] ?? false);
    report('P0-06', $pass, "during=$during lateErr=" . ($b['json']['err'] ?? '?') . " saveOk=" . json_encode($sv['json']['ok'] ?? null) . " afterOk=" . json_encode($c['json']['ok'] ?? null));
}

// ---------- P0-07 応答消失・結果不明 ----------
if (want('P0-07')) {
    reset_all();
    page_write('wiki', 'page-a.md', "A7\n");
    $env = $GLOBALS['FAST'];
    // (a) 孤児ロック: 取得は成立したがクライアントがセッションを失ったケース。
    // 保存は一切起きず、論理失効後に後継者が奪取して1回だけ保存できる。
    $a = gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'ghost']);
    unlink(session_file('wiki', 'page-a.md')); // 応答消失＝セッション喪失の模擬
    $contentA = page_read('wiki', 'page-a.md');
    // (b) 状態UNKNOWNのセッションからは保存できない
    $fake = ['wiki' => 'wiki', 'page' => 'page-a.md', 'uuid' => 'x', 'base_hash' => 'ABSENT', 'state' => 'UNKNOWN', 'actor' => 'ghost'];
    file_put_contents('/var/magi/state/wiki-lock-test/staging/unknown.json', json_encode($fake));
    $d = draft('p7.txt', "SHOULD NOT SAVE\n");
    $sv = gw($env, ['save', '--session', '/var/magi/state/wiki-lock-test/staging/unknown.json', '--content', $d]);
    usleep(4500000);
    $b = gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'real']);
    $d2 = draft('p7b.txt', "REAL SAVE\n");
    $sv2 = gw($env, ['save', '--session', session_file('wiki', 'page-a.md'), '--content', $d2]);
    $orphanOk = ($a['json']['ok'] ?? false) && $contentA === "A7\n"
        && (($sv['json']['err'] ?? '') === 'SESSION_UNKNOWN')
        && ($b['json']['result'] ?? '') === 'TAKEN_OVER' && ($sv2['json']['ok'] ?? false)
        && page_read('wiki', 'page-a.md') === "REAL SAVE\n";
    // (c) rename直後にプロセスを殺す: 反映は1回だけ、結果記録は残らず（結果不明）、自動再保存は起きない
    $envC = array_merge($env, ['MAGI_WLOCK_L_MS' => '6000', 'MAGI_WLOCK_TEST_PAUSE_AFTER_RENAME' => '1']);
    gw($envC, ['acquire', '--wiki', 'wiki', '--page', 'page-b.md', '--actor', 'killed']);
    $apprFile = '/var/magi/state/wiki-lock-test/approvals.jsonl';
    $apprOffset = is_file($apprFile) ? (int) filesize($apprFile) : 0;
    $d3 = draft('p7c.txt', "APPLIED ONCE\n");
    file_put_contents('/var/magi/state/wiki-lock-test/pause-gate-after', '1');
    $h = gw_bg($envC, ['save', '--session', session_file('wiki', 'page-b.md'), '--content', $d3]);
    usleep(1800000);
    $st = proc_get_status($h['proc']);
    posix_kill($st['pid'], 9);
    bg_collect($h);
    unlink('/var/magi/state/wiki-lock-test/pause-gate-after');
    $applied = page_read('wiki', 'page-b.md');
    $fh = fopen($apprFile, 'rb');
    fseek($fh, $apprOffset);
    $appr = (string) stream_get_contents($fh);
    fclose($fh);
    $cntApproved = 0; $cntSaved = 0;
    foreach (explode("\n", $appr) as $line) {
        $j = json_decode($line, true);
        if (($j['page'] ?? '') === 'page-b.md') {
            if (($j['result'] ?? '') === 'APPROVED') $cntApproved++;
            if (($j['result'] ?? '') === 'SAVED') $cntSaved++;
        }
    }
    usleep(5000000); // 論理失効を待つ
    $c2 = gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-b.md', '--actor', 'next']);
    $killOk = $applied === "APPLIED ONCE\n" && $cntApproved === 1 && $cntSaved === 0 && ($c2['json']['ok'] ?? false);
    $pass = $orphanOk && $killOk;
    report('P0-07', $pass, "orphan=" . json_encode($orphanOk) . " applied=" . json_encode($applied === "APPLIED ONCE\n") . " approved=$cntApproved saved=$cntSaved nextAcquire=" . json_encode($c2['json']['ok'] ?? null));
}

// ---------- P0-08 異常キー（期限なし・破損・未知スキーマ・期限逆転） ----------
if (want('P0-08')) {
    reset_all();
    $r = admin_redis();
    $epoch = $r->get('lock:epoch');
    $now = redis_now_ms($r);
    $cases = [];
    $r->set('lock:page:wiki:page-a.md', json_encode(['schema' => 1, 'epoch' => $epoch, 'owner' => 'u', 'actor' => 'x', 'acquired_at_ms' => $now - 100, 'expire_at_ms' => $now + 60000, 'max_until_ms' => $now + 60000, 'base_hash' => 'ABSENT', 'renew_count' => 0]));
    $cases['NO_TTL'] = gw($GLOBALS['FAST'], ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 't']);
    $r->flushAll(); gw([], ['epoch-rotate']); $epoch = $r->get('lock:epoch');
    $r->set('lock:page:wiki:page-a.md', 'NOT-JSON{{{', ['px' => 60000]);
    $cases['CORRUPT'] = gw($GLOBALS['FAST'], ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 't']);
    $afterCorrupt = $r->get('lock:page:wiki:page-a.md');
    $r->flushAll(); gw([], ['epoch-rotate']); $epoch = $r->get('lock:epoch'); $now = redis_now_ms($r);
    $r->set('lock:page:wiki:page-a.md', json_encode(['schema' => 2, 'epoch' => $epoch, 'owner' => 'u', 'actor' => 'x', 'acquired_at_ms' => $now - 100, 'expire_at_ms' => $now + 60000, 'max_until_ms' => $now + 60000, 'base_hash' => 'ABSENT', 'renew_count' => 0]), ['px' => 60000]);
    $cases['BAD_SCHEMA'] = gw($GLOBALS['FAST'], ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 't']);
    $r->flushAll(); gw([], ['epoch-rotate']); $epoch = $r->get('lock:epoch'); $now = redis_now_ms($r);
    $r->set('lock:page:wiki:page-a.md', json_encode(['schema' => 1, 'epoch' => $epoch, 'owner' => 'u', 'actor' => 'x', 'acquired_at_ms' => $now - 100, 'expire_at_ms' => $now + 90000, 'max_until_ms' => $now + 60000, 'base_hash' => 'ABSENT', 'renew_count' => 0]), ['px' => 60000]);
    $cases['TIME_ANOMALY'] = gw($GLOBALS['FAST'], ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 't']);
    $mon = gw([], ['monitor']);
    $anom = $mon['json']['anomalies'] ?? [];
    $pass = ($cases['NO_TTL']['json']['err'] ?? '') === 'NO_TTL' && ($cases['CORRUPT']['json']['err'] ?? '') === 'CORRUPT'
        && ($cases['BAD_SCHEMA']['json']['err'] ?? '') === 'BAD_SCHEMA' && ($cases['TIME_ANOMALY']['json']['err'] ?? '') === 'TIME_ANOMALY'
        && $afterCorrupt === 'NOT-JSON{{{' && count($anom) >= 1;
    report('P0-08', $pass, json_encode(array_map(fn($c) => $c['json']['err'] ?? '?', $cases)) . " corruptKept=" . json_encode($afterCorrupt === 'NOT-JSON{{{') . " monitorAnom=" . count($anom));
}

// ---------- P0-10 時計後退・失効済みセッション復活防止・時計異常検知 ----------
if (want('P0-10')) {
    reset_all();
    page_write('wiki', 'page-a.md', "A10\n");
    $env = array_merge($GLOBALS['FAST'], ['MAGI_WLOCK_L_MS' => '3000']);
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'clock']);
    usleep(3400000);
    $rn1 = gw($env, ['renew', '--session', session_file('wiki', 'page-a.md')]); // EXPIRED → セッションに観測済み印
    // 時計を巻き戻しても（オフセットで模擬）復活させない
    $envRew = array_merge($env, ['MAGI_WLOCK_TIME_OFFSET_MS' => '-10000']);
    $rn2 = gw($envRew, ['renew', '--session', session_file('wiki', 'page-a.md')]);
    // 時計異常検知: 監視の前回状態に壁時計だけ進んだ値を仕込み、monitor が異常フラグを立てること
    $r = admin_redis();
    $now = redis_now_ms($r);
    file_put_contents('/var/magi/state/wiki-lock-test/monitor-clock.json', json_encode(['redis_ms' => $now - 3600000, 'mono_ms' => (int) (hrtime(true) / 1000000) - 5000]));
    $mon = gw([], ['monitor']);
    $flag = is_file('/var/magi/state/wiki-lock-test/clock-anomaly.json');
    // 異常フラグがある間は保存が止まる
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-b.md', '--actor', 'clock2']);
    $d = draft('p10.txt', "CLOCK SAVE\n");
    $sv = gw($env, ['save', '--session', session_file('wiki', 'page-b.md'), '--content', $d]);
    gw([], ['clock-clear']);
    $sv2 = gw($env, ['save', '--session', session_file('wiki', 'page-b.md'), '--content', $d]);
    $pass = (($rn1['json']['err'] ?? '') === 'EXPIRED') && (($rn2['json']['err'] ?? '') === 'EXPIRED_OBSERVED')
        && $flag && (($sv['json']['err'] ?? '') === 'CLOCK_ANOMALY') && ($sv2['json']['ok'] ?? false);
    report('P0-10', $pass, "expired=" . ($rn1['json']['err'] ?? '?') . " rewound=" . ($rn2['json']['err'] ?? '?') . " flag=" . json_encode($flag) . " saveBlocked=" . ($sv['json']['err'] ?? '?') . " afterClear=" . json_encode($sv2['json']['ok'] ?? null));
}

// ---------- P0-11 版不一致・同時作成・削除 ----------
if (want('P0-11')) {
    reset_all();
    $env = $GLOBALS['FAST'];
    // (a) 取得後に直接書き換えられたら保存拒否・原稿保全
    page_write('wiki', 'page-a.md', "V1\n");
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'a']);
    page_write('wiki', 'page-a.md', "SNEAKY\n");
    $d = draft('p11a.txt', "MINE\n");
    $sv1 = gw($env, ['save', '--session', session_file('wiki', 'page-a.md'), '--content', $d]);
    $kept1 = page_read('wiki', 'page-a.md') === "SNEAKY\n" && is_file($d);
    gw($env, ['release', '--session', session_file('wiki', 'page-a.md')]);
    // (b) ABSENTで取得後に他者が作成したら拒否
    @unlink('/var/magi-test-wiki/wiki/page-new.md');
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-new.md', '--actor', 'a']);
    page_write('wiki', 'page-new.md', "OTHER\n");
    $d2 = draft('p11b.txt', "MINE2\n");
    $sv2 = gw($env, ['save', '--session', session_file('wiki', 'page-new.md'), '--content', $d2]);
    $kept2 = page_read('wiki', 'page-new.md') === "OTHER\n";
    gw($env, ['release', '--session', session_file('wiki', 'page-new.md')]);
    // (c) 取得後に削除されたら拒否（復活させない）
    page_write('wiki', 'page-b.md', "DEL\n");
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-b.md', '--actor', 'a']);
    unlink('/var/magi-test-wiki/wiki/page-b.md');
    $d3 = draft('p11c.txt', "REVIVE\n");
    $sv3 = gw($env, ['save', '--session', session_file('wiki', 'page-b.md'), '--content', $d3]);
    $kept3 = !is_file('/var/magi-test-wiki/wiki/page-b.md');
    $pass = (($sv1['json']['err'] ?? '') === 'VERSION_MISMATCH') && $kept1
        && (($sv2['json']['err'] ?? '') === 'VERSION_MISMATCH') && $kept2
        && (($sv3['json']['err'] ?? '') === 'VERSION_MISMATCH') && $kept3;
    report('P0-11', $pass, "a=" . ($sv1['json']['err'] ?? '?') . " b=" . ($sv2['json']['err'] ?? '?') . " c=" . ($sv3['json']['err'] ?? '?'));
}

// ---------- P0-12 書込失敗・途中強制終了で正本が壊れない ----------
if (want('P0-12')) {
    reset_all();
    $env = array_merge($GLOBALS['FAST'], ['MAGI_WLOCK_L_MS' => '15000']);
    page_write('wiki', 'page-a.md', "SAFE\n");
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'a']);
    $d = draft('p12.txt', "NEW\n");
    // (a) Wikiディレクトリを書込禁止にして一時ファイル作成を失敗させる
    chmod('/var/magi-test-wiki/wiki', 0550);
    $svA = gw($env, ['save', '--session', session_file('wiki', 'page-a.md'), '--content', $d]);
    chmod('/var/magi-test-wiki/wiki', 0770);
    $j = ['err' => $svA['json']['err'] ?? null];
    $kept1 = page_read('wiki', 'page-a.md') === "SAFE\n";
    // (b) rename直前停止中に強制終了しても正本は元のまま（一時ファイルが残っても正本は無事）
    $env2 = array_merge($env, ['MAGI_WLOCK_TEST_PAUSE_BEFORE_RENAME' => '1']);
    file_put_contents('/var/magi/state/wiki-lock-test/pause-gate', '1');
    $h = gw_bg($env2, ['save', '--session', session_file('wiki', 'page-a.md'), '--content', $d]);
    usleep(1500000);
    $st = proc_get_status($h['proc']);
    posix_kill($st['pid'], 9);
    bg_collect($h);
    unlink('/var/magi/state/wiki-lock-test/pause-gate');
    $kept2 = page_read('wiki', 'page-a.md') === "SAFE\n";
    // flockはOSが解放するので、次の保存が進める
    $sv = gw($env, ['save', '--session', session_file('wiki', 'page-a.md'), '--content', $d]);
    $pass = (($j['err'] ?? '') === 'WRITE_FAILED') && $kept1 && $kept2 && ($sv['json']['ok'] ?? false);
    report('P0-12', $pass, "writeFail=" . ($j['err'] ?? '?') . " kept1=" . json_encode($kept1) . " kept2=" . json_encode($kept2) . " recover=" . json_encode($sv['json']['ok'] ?? null));
}

// ---------- P0-13 flock: ハング・強制終了・FD継承・同一プロセス ----------
if (want('P0-13')) {
    reset_all();
    $env = array_merge($GLOBALS['FAST'], ['MAGI_WLOCK_FLOCK_WAIT_MS' => '2000', 'MAGI_WLOCK_L_MS' => '15000']);
    page_write('wiki', 'page-a.md', "F1\n");
    page_write('wiki', 'page-b.md', "F2\n");
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'a']);
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-b.md', '--actor', 'a']);
    $envP = array_merge($env, ['MAGI_WLOCK_TEST_PAUSE_BEFORE_RENAME' => '1']);
    file_put_contents('/var/magi/state/wiki-lock-test/pause-gate', '1');
    $d = draft('p13.txt', "X\n");
    $h = gw_bg($envP, ['save', '--session', session_file('wiki', 'page-a.md'), '--content', $d]);
    usleep(1500000);
    // flock保持中は別ページの保存も FLOCK_TIMEOUT で阻まれる
    $sv2 = gw($env, ['save', '--session', session_file('wiki', 'page-b.md'), '--content', $d]);
    // 保持者を殺すと flock は解放され、保存が進める
    $st = proc_get_status($h['proc']);
    posix_kill($st['pid'], 9);
    bg_collect($h);
    unlink('/var/magi/state/wiki-lock-test/pause-gate');
    $sv3 = gw($env, ['save', '--session', session_file('wiki', 'page-b.md'), '--content', $d]);
    // FD継承: 'ce'（O_CLOEXEC）で開いたflockは子プロセスへ継承されない
    $script = <<<'PHP'
<?php
$fh = fopen('/var/magi/state/wiki-lock-test/save.flock', 'ce');
flock($fh, LOCK_EX);
$child = proc_open(['php', '-r', 'usleep(1500000);'], [['pipe','r'],['pipe','w'],['pipe','w']], $p);
fwrite(STDOUT, "locked\n"); fflush(STDOUT);
usleep(2500000);
PHP;
    file_put_contents('/var/magi/state/wiki-lock-test/staging/flock-parent.php', $script);
    $parent = proc_open(['php', '/var/magi/state/wiki-lock-test/staging/flock-parent.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pp);
    usleep(700000);
    $fh2 = @fopen('/var/magi/state/wiki-lock-test/save.flock', 'ce');
    $blockedWhileAlive = !flock($fh2, LOCK_EX | LOCK_NB);
    if (!$blockedWhileAlive) { flock($fh2, LOCK_UN); }
    fclose($fh2);
    // 親を殺す（子はまだ生きている）。FDが継承されていなければロックは解放されている
    $pst = proc_get_status($parent);
    posix_kill($pst['pid'], 9);
    proc_close($parent);
    usleep(300000);
    $fh3 = @fopen('/var/magi/state/wiki-lock-test/save.flock', 'ce');
    $freeAfterDeath = flock($fh3, LOCK_EX | LOCK_NB);
    if ($freeAfterDeath) { flock($fh3, LOCK_UN); }
    fclose($fh3);
    // 同一プロセス内の二重取得は競合する
    $fhA = fopen('/var/magi/state/wiki-lock-test/save.flock', 'ce');
    flock($fhA, LOCK_EX);
    $fhB = fopen('/var/magi/state/wiki-lock-test/save.flock', 'ce');
    $sameProcConflict = !flock($fhB, LOCK_EX | LOCK_NB);
    flock($fhA, LOCK_UN); fclose($fhA); fclose($fhB);
    $pass = (($sv2['json']['err'] ?? '') === 'FLOCK_TIMEOUT') && ($sv3['json']['ok'] ?? false)
        && $blockedWhileAlive && $freeAfterDeath && $sameProcConflict;
    report('P0-13', $pass, "timeout=" . ($sv2['json']['err'] ?? '?') . " afterKill=" . json_encode($sv3['json']['ok'] ?? null) . " blocked=" . json_encode($blockedWhileAlive) . " freeAfterDeath=" . json_encode($freeAfterDeath) . " sameProc=" . json_encode($sameProcConflict));
}

// ---------- P0-14 メモリ上限（noeviction） ----------
if (want('P0-14')) {
    reset_all();
    $env = $GLOBALS['FAST'];
    page_write('wiki', 'page-a.md', "M1\n");
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'keeper']);
    $r = admin_redis();
    $r->config('SET', 'maxmemory', '1048576');
    $blob = str_repeat('x', 60000);
    $filled = 0;
    try {
        for ($i = 0; $i < 40; $i++) { $r->set('lock:filler:' . $i, $blob, ['px' => 600000]); $filled++; }
    } catch (Throwable $e) { /* OOMで止まるのが正常 */ }
    $info = $r->info('memory');
    $used = (int) ($info['used_memory'] ?? 0);
    $a2 = gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-b.md', '--actor', 'late']);
    $val = $r->get('lock:page:wiki:page-a.md');
    $pt = (int) $r->pttl('lock:page:wiki:page-a.md');
    $keys = $r->keys('lock:filler:*');
    foreach ($keys as $k) $r->del($k);
    $r->config('SET', 'maxmemory', '67108864');
    $pass = !($a2['json']['ok'] ?? false) && is_string($val) && $pt > 0 && $used > 0;
    report('P0-14', $pass, "filled=$filled used=$used newAcquireOk=" . json_encode($a2['json']['ok'] ?? null) . " err=" . ($a2['json']['err'] ?? '?') . " existingIntact=" . json_encode(is_string($val) && $pt > 0));
}

// ---------- P0-15 自動コミットチェックの判定 ----------
if (want('P0-15')) {
    reset_all();
    $env = $GLOBALS['FAST'];
    page_write('wiki', 'page-a.md', "C1\n");
    gw($env, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'a']);
    $c1 = gw([], ['check']);
    gw($env, ['release', '--session', session_file('wiki', 'page-a.md')]);
    // 失効キーだけなら PROCEED
    $envS = array_merge($env, ['MAGI_WLOCK_L_MS' => '1500']);
    gw($envS, ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'a']);
    usleep(1900000);
    $c2 = gw([], ['check']);
    // SCAN完走: 失効キーを600件作っても判定が完走する
    $r = admin_redis();
    $epoch = $r->get('lock:epoch');
    $now = redis_now_ms($r);
    for ($i = 0; $i < 600; $i++) {
        $r->set('lock:page:wiki:bulk-' . $i . '.md', json_encode(['schema' => 1, 'epoch' => $epoch, 'owner' => 'u', 'actor' => 'bulk', 'acquired_at_ms' => $now - 10000, 'expire_at_ms' => $now - 5000, 'max_until_ms' => $now + 60000, 'base_hash' => 'ABSENT', 'renew_count' => 0]), ['px' => 600000]);
    }
    $c3 = gw([], ['check']);
    $pass = (($c1['json']['decision'] ?? '') === 'SKIP' && ($c1['json']['reason'] ?? '') === 'LOCKED')
        && (($c2['json']['decision'] ?? '') === 'PROCEED')
        && (($c3['json']['decision'] ?? '') === 'PROCEED') && (($c3['json']['expired_keys'] ?? 0) >= 600);
    report('P0-15', $pass, "locked=" . ($c1['json']['reason'] ?? '?') . " expiredOnly=" . ($c2['json']['decision'] ?? '?') . " bulk=" . ($c3['json']['decision'] ?? '?') . "/" . ($c3['json']['expired_keys'] ?? -1));
}

// ---------- P0-16 認証・権限・資格失効 ----------
if (want('P0-16')) {
    reset_all();
    $creds = json_decode(file_get_contents('/etc/magi/redis-lock/credentials-test.json'), true);
    $results = [];
    // (a) 無認証
    try { $r = new Redis(); $r->connect('127.0.0.1', 6380, 2.0); $r->ping(); $results['noauth'] = false; }
    catch (Throwable $e) { $results['noauth'] = str_contains($e->getMessage(), 'NOAUTH'); }
    // (b) 誤パスワード
    try { $r = new Redis(); $r->connect('127.0.0.1', 6380, 2.0); $r->auth(['editor', 'wrong-password']); $results['wrongpw'] = false; }
    catch (Throwable $e) { $results['wrongpw'] = true; }
    // (c) editor の範囲外操作は拒否される（lock:* 以外の書込・FLUSH・CONFIG・ACL）
    // 注: Redis ACLはキー単位でLua内部アクセスと直接コマンドを区別できないため、editor資格は
    // ゲートウェイプロセスだけが保持し、直接書込は行わない（設計記録の付記に明記）。
    $r = new Redis(); $r->connect('127.0.0.1', 6380, 2.0); $r->auth(['editor', $creds['editor']]);
    try { $r->set('evil-key', 'x'); $results['outsideKey'] = false; } catch (Throwable $e) { $results['outsideKey'] = true; }
    try { $r->flushAll(); $results['flush'] = false; } catch (Throwable $e) { $results['flush'] = true; }
    try { $r->configGet('maxmemory'); $results['config'] = false; } catch (Throwable $e) { $results['config'] = true; }
    try { $r->rawCommand('ACL', 'USERS'); $results['acl'] = false; } catch (Throwable $e) { $results['acl'] = true; }
    // (d) 資格失効: 既存の長時間接続はRedis仕様上残り得るが、ゲートウェイは呼び出し毎の
    // 短命プロセス＋新規接続のため、失効は次回呼び出しから即時有効になることを確認する。
    $ra = admin_redis();
    $ra->rawCommand('ACL', 'SETUSER', 'tempuser', 'on', '>temppw123', '~lock:*', '+get', '+ping');
    $rt = new Redis(); $rt->connect('127.0.0.1', 6380, 2.0); $rt->auth(['tempuser', 'temppw123']);
    $before = $rt->ping();
    $ra->rawCommand('ACL', 'SETUSER', 'tempuser', 'off');
    try { $rn = new Redis(); $rn->connect('127.0.0.1', 6380, 2.0); $rn->auth(['tempuser', 'temppw123']); $results['revoked'] = false; }
    catch (Throwable $e) { $results['revoked'] = true; }
    $ra->rawCommand('ACL', 'DELUSER', 'tempuser');
    $pass = ($results['noauth'] ?? false) && ($results['wrongpw'] ?? false) && ($results['outsideKey'] ?? false)
        && ($results['flush'] ?? false) && ($results['config'] ?? false) && ($results['acl'] ?? false)
        && ($results['revoked'] ?? false) && $before === true;
    report('P0-16', $pass, json_encode($results));
}

// ---------- P0-17 公開範囲（LAN bind・平文・非許可ホスト） ----------
if (want('P0-17')) {
    // テストインスタンスは 127.0.0.1 のみ。本番の公開範囲検査は移行時に別途行うため、
    // ここでは「LANアドレスでも無認証は拒否」「平文でも認証なしでは何もできない」ことを本番で確認する前段として
    // テスト機の待受範囲を検査する。
    $ss = shell_exec("ss -ltn | grep 6380");
    $loopbackOnly = str_contains((string) $ss, '127.0.0.1:6380') && !str_contains((string) $ss, '0.0.0.0:6380');
    try { $r = new Redis(); $r->connect('127.0.0.1', 6380, 2.0); $r->ping(); $noauth = false; }
    catch (Throwable $e) { $noauth = str_contains($e->getMessage(), 'NOAUTH'); }
    report('P0-17', $loopbackOnly && $noauth, "bind=" . trim((string) $ss) . " noauth=" . json_encode($noauth));
}

// ---------- P0-20 ログ内容検査（本文・秘密・生UUID・closed情報の漏出なし） ----------
if (want('P0-20')) {
    // closed対象を用意し、取得が拒否されること・ログにページ名が出ないことを確認
    file_put_contents('/var/magi/state/wiki-lock-test/closed-pages.json', json_encode(['closed' => ['wiki:secret-page.md']]));
    $env = array_merge($GLOBALS['BASE_ENV'], $GLOBALS['FAST'], ['MAGI_WLOCK_CLOSED_FILE' => '/var/magi/state/wiki-lock-test/closed-pages.json']);
    page_write('wiki', 'secret-page.md', "CLOSED BODY MARKER\n");
    $a = gw($env, ['acquire', '--wiki', 'wiki', '--page', 'secret-page.md', '--actor', 'a']);
    $closedRefused = (($a['json']['err'] ?? '') === 'CLOSED_CLASS');
    $r = admin_redis();
    $closedKeyExists = $r->exists('lock:page:wiki:secret-page.md') > 0;
    // ログ検査
    $logs = '';
    foreach (['events.jsonl', 'approvals.jsonl', 'monitor.jsonl'] as $f) {
        $logs .= (string) @file_get_contents('/var/magi/state/wiki-lock-test/' . $f);
    }
    $creds = json_decode(file_get_contents('/etc/magi/redis-lock/credentials-test.json'), true);
    $leaks = [];
    foreach ($creds as $name => $pw) if (str_contains($logs, $pw)) $leaks[] = 'cred:' . $name;
    if (str_contains($logs, 'CLOSED BODY MARKER')) $leaks[] = 'closed-body';
    if (str_contains($logs, 'secret-page.md')) $leaks[] = 'closed-page-name';
    if (str_contains($logs, 'SECRET-DRAFT-MARKER')) $leaks[] = 'draft-body';
    // 生UUID: セッションファイルのUUIDがログに出ていないか
    foreach (glob('/var/magi/state/wiki-lock-test/sessions/*.json') ?: [] as $sf) {
        $sj = json_decode((string) file_get_contents($sf), true);
        if (isset($sj['uuid']) && str_contains($logs, $sj['uuid'])) $leaks[] = 'raw-uuid';
    }
    // 原稿本文マーカー入りの保存を1回行い、本文がログに無いことを確認
    reset_all();
    page_write('wiki', 'page-a.md', "L1\n");
    gw($GLOBALS['FAST'], ['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'a']);
    $d = draft('p20.txt', "SECRET-DRAFT-MARKER body\n");
    gw($GLOBALS['FAST'], ['save', '--session', session_file('wiki', 'page-a.md'), '--content', $d]);
    $logs2 = (string) @file_get_contents('/var/magi/state/wiki-lock-test/events.jsonl') . (string) @file_get_contents('/var/magi/state/wiki-lock-test/approvals.jsonl');
    if (str_contains($logs2, 'SECRET-DRAFT-MARKER')) $leaks[] = 'draft-body-after-save';
    $pass = $closedRefused && !$closedKeyExists && count($leaks) === 0;
    report('P0-20', $pass, "closedRefused=" . json_encode($closedRefused) . " closedKey=" . json_encode($closedKeyExists) . " leaks=" . json_encode($leaks));
}

echo "== SUMMARY ==\n";
$fail = 0;
foreach ($RESULTS as $id => [$p, $d]) { if (!$p) $fail++; }
echo 'total=' . count($RESULTS) . ' fail=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
