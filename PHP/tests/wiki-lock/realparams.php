<?php
// 実パラメータ境界確認: L=120s, M=600s, P=900s, S=30s（設計確定値そのもの）
// 実行主体: magiwiki（テストインスタンス・テストWikiに対して）
declare(strict_types=1);
$GW = '/var/magi-test-wiki/app/PHP/app/wiki-lock.php';
$ENV = [
    'HOME' => '/var/magi/state/wiki-lock-test',
    'MAGI_WLOCK_REDIS_PORT' => '6380',
    'MAGI_WLOCK_CRED_FILE' => '/etc/magi/redis-lock/credentials-test.json',
    'MAGI_WLOCK_STATE_DIR' => '/var/magi/state/wiki-lock-test',
    'MAGI_WLOCK_ROOT_WIKI' => '/var/magi-test-wiki/wiki',
    'MAGI_WLOCK_ROOT_PERSONA' => '/var/magi-test-wiki/persona',
    'MAGI_WLOCK_ROOT_MCP' => '/var/magi-test-wiki/mcp',
    'MAGI_WLOCK_TEST' => '1',
    'MAGI_WLOCK_L_MS' => '120000', 'MAGI_WLOCK_R_MS' => '30000', 'MAGI_WLOCK_M_MS' => '600000',
    'MAGI_WLOCK_S_MS' => '30000', 'MAGI_WLOCK_P_MS' => '900000', 'MAGI_WLOCK_FLOCK_WAIT_MS' => '5000',
];
function gw(array $args): array
{
    global $GW, $ENV;
    $envStr = '';
    foreach ($ENV as $k => $v) $envStr .= $k . '=' . escapeshellarg($v) . ' ';
    $cmd = $envStr . '/usr/bin/php ' . escapeshellarg($GW) . ' ' . implode(' ', array_map('escapeshellarg', $args));
    $out = shell_exec($cmd . ' 2>/dev/null');
    $j = json_decode(trim((string) $out), true);
    return is_array($j) ? $j : ['ok' => false, 'err' => 'NOJSON', 'raw' => $out];
}
function admin(): Redis
{
    $c = json_decode(file_get_contents('/etc/magi/redis-lock/credentials-test.json'), true);
    $r = new Redis();
    $r->connect('127.0.0.1', 6380, 2.0);
    $r->auth(['admin', $c['admin']]);
    return $r;
}
function rnow(Redis $r): int
{
    $t = $r->time();
    return (int) $t[0] * 1000 + intdiv((int) $t[1], 1000);
}
$r = admin();
$r->flushAll();
gw(['epoch-rotate']);
file_put_contents('/var/magi-test-wiki/wiki/page-a.md', "REAL PARAMS\n");
$a = gw(['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'real']);
$val = json_decode((string) $r->get('lock:page:wiki:page-a.md'), true);
$pttl = (int) $r->pttl('lock:page:wiki:page-a.md');
$logical = $val['expire_at_ms'] - $val['acquired_at_ms'];
$cap = $val['max_until_ms'] - $val['acquired_at_ms'];
echo "acquire_ok=" . json_encode($a['ok'] ?? null) . " logical_ms=$logical cap_ms=$cap pttl_ms=$pttl\n";
$okFields = ($a['ok'] ?? false) && $logical === 120000 && $cap === 600000 && $pttl > 880000 && $pttl <= 900000;
// 延長は加算式ではなく now+L へ再設定される（2秒後に延長しても満了は約120秒先）
sleep(2);
$rn = gw(['renew', '--session', '/var/magi/state/wiki-lock-test/sessions/wiki__page-a.md.json']);
$val2 = json_decode((string) $r->get('lock:page:wiki:page-a.md'), true);
$remain = $val2['expire_at_ms'] - rnow($r);
echo "renew_ok=" . json_encode($rn['ok'] ?? null) . " remain_after_renew_ms=$remain\n";
$okRenew = ($rn['ok'] ?? false) && $remain > 114000 && $remain <= 120000;
// 論理失効（取得から120秒）まで待って EXPIRED と奪取を確認
$wait = 124 - (int) ((rnow($r) - $val['acquired_at_ms']) / 1000);
if ($wait > 0) sleep($wait);
$st = gw(['status']);
$state = null;
foreach ($st['locks'] ?? [] as $l) if ($l['key'] === 'lock:page:wiki:page-a.md') $state = $l['state'];
$b = gw(['acquire', '--wiki', 'wiki', '--page', 'page-a.md', '--actor', 'successor']);
echo "state_after_120s=$state takeover=" . ($b['result'] ?? '?') . "\n";
$pass = $okFields && $okRenew && $state === 'EXPIRED' && ($b['result'] ?? '') === 'TAKEN_OVER';
echo 'REALPARAMS ' . ($pass ? 'PASS' : 'FAIL') . "\n";
exit($pass ? 0 : 1);
