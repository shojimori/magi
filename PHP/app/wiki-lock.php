<?php
// wiki-lock.php — Wiki排他制御の共通窓口（Redisロック＋共通flock＋版照合）
//
// 設計正本: Wiki magi-wiki-redis-lock-design.md（MAGI設計審議 2026-12-15、条件付き確定3-0）
//   - ロック取得は SET NX PX（Luaで原子化）、保持者トークンは取得ごとの新規UUID
//   - 二層期限: 物理TTL P=900秒（取得時固定・延長しない）／論理Expire L=120秒
//     延長周期 R=30秒（論理Expireのみ更新）／累積保持上限 M=600秒（300秒警告）
//     保存承認には論理残存 S=30秒以上を要求
//   - 運用世代（epoch）を全操作で照合し、旧セッションを自動復活させない
//   - 保存承認時点 = 共通flock内で最終照合（Lua）に成功した時点
//   - fail-closed: Redis障害時は未承認の新規保存を最初の失敗から停止（読み取りは継続可）
//   - closed区分の対象はハッシュ・識別子も含めRedisへ登録する前に拒否する
//   - ログに本文・差分・秘密情報・生UUID・closed由来情報を残さない（追跡は操作ID）
//
// 実行主体: 専用ユーザー magiwiki（ラッパー PHP/app/wiki-lock が sudo で切り替える）。
// 資格情報は /etc/magi/redis-lock/credentials.json（値は表示・記録しない）。
//
// 使い方:
//   wiki-lock acquire  --wiki wiki|persona|mcp --page <file.md> [--actor NAME]
//   wiki-lock renew    --session <session.json>          （1回延長）
//   wiki-lock renew-loop --session <session.json>        （R周期で延長し続ける）
//   wiki-lock release  --session <session.json>
//   wiki-lock save     --session <session.json> --content <draft-file> [--keep-lock]
//   wiki-lock put      --wiki W --page P --content <draft-file> [--actor NAME]  （取得→保存→解放の一括）
//   wiki-lock status   [--json]
//   wiki-lock check    [--json]   （自動コミット用: 論理有効性で PROCEED/SKIP を判定）
//   wiki-lock monitor             （監視1回: 異常検知・構造化記録・通知）
//   wiki-lock ping                （死活: monitor資格で PING＋世代キー存在）
//   wiki-lock epoch-init | epoch-rotate | epoch-show | clock-clear   （管理経路）
//
// 終了コード: 0=成功 / 2=業務的拒否（競合・版不一致・期限切れ等）/ 3=fail-closed・基盤異常 / 4=結果不明

declare(strict_types=1);

require_once dirname(__DIR__) . '/paths.php';

// ---------- 設定（環境変数で上書き可能: P0試験用） ----------
function wlock_env(string $name, ?string $default): ?string
{
    $v = getenv($name);
    return ($v === false || $v === '') ? $default : $v;
}
function wlock_cfg(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $stateDir = wlock_env('MAGI_WLOCK_STATE_DIR', '/var/magi/state/wiki-lock');
    $cfg = [
        'host' => wlock_env('MAGI_WLOCK_REDIS_HOST', '127.0.0.1'),
        'port' => (int) wlock_env('MAGI_WLOCK_REDIS_PORT', '6379'),
        'cred_file' => wlock_env('MAGI_WLOCK_CRED_FILE', defined('MAGI_WLOCK_CRED_FILE') ? MAGI_WLOCK_CRED_FILE : '/etc/magi/redis-lock/credentials.json'),
        'closed_file' => wlock_env('MAGI_WLOCK_CLOSED_FILE', '/etc/magi/redis-lock/closed-pages.json'),
        'state_dir' => $stateDir,
        'sessions_dir' => $stateDir . '/sessions',
        'flock_path' => wlock_env('MAGI_WLOCK_FLOCK', $stateDir . '/save.flock'),
        'events_log' => $stateDir . '/events.jsonl',
        'approvals_log' => $stateDir . '/approvals.jsonl',
        'monitor_log' => $stateDir . '/monitor.jsonl',
        'anomalies_file' => $stateDir . '/anomalies.json',
        'heartbeat_file' => $stateDir . '/heartbeat.json',
        'epoch_file' => $stateDir . '/epoch.json',
        'flock_hold_file' => $stateDir . '/flock-hold.json',
        'clock_anomaly_file' => $stateDir . '/clock-anomaly.json',
        'clock_state_file' => $stateDir . '/monitor-clock.json',
        'L_ms' => (int) wlock_env('MAGI_WLOCK_L_MS', '120000'),
        'R_ms' => (int) wlock_env('MAGI_WLOCK_R_MS', '30000'),
        'M_ms' => (int) wlock_env('MAGI_WLOCK_M_MS', '600000'),
        'P_ms' => (int) wlock_env('MAGI_WLOCK_P_MS', '900000'),
        'S_ms' => (int) wlock_env('MAGI_WLOCK_S_MS', '30000'),
        'warn_ms' => (int) wlock_env('MAGI_WLOCK_WARN_MS', '300000'),
        'flock_wait_ms' => (int) wlock_env('MAGI_WLOCK_FLOCK_WAIT_MS', '20000'),
        'flock_warn_ms' => (int) wlock_env('MAGI_WLOCK_FLOCK_WARN_MS', '30000'),
        'test' => wlock_env('MAGI_WLOCK_TEST', '0') === '1',
        'time_offset_ms' => (int) wlock_env('MAGI_WLOCK_TIME_OFFSET_MS', '0'),
        'roots' => [
            'wiki' => wlock_env('MAGI_WLOCK_ROOT_WIKI', MAGI_WIKI_DIR),
            'persona' => wlock_env('MAGI_WLOCK_ROOT_PERSONA', MAGI_PERSONA_WIKI_DIR),
            'mcp' => wlock_env('MAGI_WLOCK_ROOT_MCP', defined('MAGI_MCP_WIKI_DIR') ? MAGI_MCP_WIKI_DIR : MAGI_ROOT . '/mcp-wiki'),
        ],
    ];
    return $cfg;
}

// ---------- 小物 ----------
function wlock_op_id(): string
{
    return date('YmdHis') . '-' . bin2hex(random_bytes(4));
}
function wlock_uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}
function wlock_now_iso(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d\TH:i:sP');
}
function wlock_append_jsonl(string $path, array $rec): bool
{
    $line = json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    $fh = @fopen($path, 'ab');
    if ($fh === false) return false;
    $ok = false;
    if (flock($fh, LOCK_EX)) {
        $ok = fwrite($fh, $line) === strlen($line);
        if ($ok) { fflush($fh); $ok = fsync($fh); }
        flock($fh, LOCK_UN);
    }
    fclose($fh);
    return $ok;
}
// 構造化ログ。本文・生UUID・秘密は入れない（呼び出し側の責任でもある）。
function wlock_log(string $kind, array $fields): bool
{
    $cfg = wlock_cfg();
    $rec = array_merge(['ts' => wlock_now_iso(), 'kind' => $kind], $fields);
    return wlock_append_jsonl($cfg['events_log'], $rec);
}
function wlock_out(array $data, int $code): void
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit($code);
}

// ---------- ページ解決（別名パスの正規化・Wiki外拒否） ----------
function wlock_resolve_page(string $wiki, string $pageArg): array
{
    $cfg = wlock_cfg();
    if (!isset($cfg['roots'][$wiki])) {
        return ['ok' => false, 'err' => 'UNKNOWN_WIKI'];
    }
    $root = realpath($cfg['roots'][$wiki]);
    if ($root === false) return ['ok' => false, 'err' => 'WIKI_ROOT_MISSING'];
    $pageArg = str_replace('\\', '/', trim($pageArg));
    if ($pageArg === '' || str_contains($pageArg, "\0")) return ['ok' => false, 'err' => 'BAD_PAGE'];
    // 語彙的正規化: 存在しない中間ディレクトリがあっても . と .. を畳み、別名を同一ページへ寄せる
    $segs = [];
    foreach (explode('/', ltrim($pageArg, '/')) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') {
            if (count($segs) === 0) return ['ok' => false, 'err' => 'PAGE_OUTSIDE_WIKI'];
            array_pop($segs);
            continue;
        }
        $segs[] = $seg;
    }
    if (count($segs) === 0) return ['ok' => false, 'err' => 'BAD_PAGE'];
    $pageArg = implode('/', $segs);
    $candidate = $root . '/' . $pageArg;
    $rp = realpath($candidate);
    if ($rp !== false) {
        // 既存ファイル: 実体がWiki直下にあること（シンボリックリンクの別名は実体名へ正規化）
        if (dirname($rp) !== $root || !is_file($rp)) return ['ok' => false, 'err' => 'PAGE_OUTSIDE_WIKI'];
        return ['ok' => true, 'path' => $rp, 'page' => basename($rp), 'exists' => true];
    }
    // 新規ページ: 直下の単純なファイル名のみ許可
    $base = basename($pageArg);
    if ($base !== $pageArg || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $base)) {
        return ['ok' => false, 'err' => 'BAD_PAGE_NAME'];
    }
    return ['ok' => true, 'path' => $root . '/' . $base, 'page' => $base, 'exists' => false];
}
function wlock_base_hash(string $path, bool $exists): string
{
    if (!$exists) return 'ABSENT';
    $h = @hash_file('sha256', $path);
    return $h === false ? 'UNREADABLE' : 'sha256:' . $h;
}
function wlock_is_closed(string $wiki, string $page): bool
{
    $cfg = wlock_cfg();
    $raw = @file_get_contents($cfg['closed_file']);
    if ($raw === false) return false; // 一覧が読めない場合は通常対象として扱う（closed登録は運用側の明示行為）
    $j = json_decode($raw, true);
    if (!is_array($j) || !isset($j['closed']) || !is_array($j['closed'])) return false;
    return in_array($wiki . ':' . $page, $j['closed'], true);
}
function wlock_lock_key(string $wiki, string $page): string
{
    return 'lock:page:' . $wiki . ':' . $page;
}

// ---------- Redis接続 ----------
function wlock_redis(string $role): Redis
{
    $cfg = wlock_cfg();
    $creds = json_decode((string) @file_get_contents($cfg['cred_file']), true);
    if (!is_array($creds) || !isset($creds[$role])) {
        throw new RuntimeException('CRED_UNAVAILABLE');
    }
    $r = new Redis();
    // fail-closed: 接続・認証に失敗したら例外（呼び出し側が基盤異常として処理する。秘密は出さない）
    if (!$r->connect($cfg['host'], $cfg['port'], 2.0)) throw new RuntimeException('REDIS_UNAVAILABLE');
    $r->setOption(Redis::OPT_READ_TIMEOUT, 2.0);
    if (!$r->auth([$role, $creds[$role]])) throw new RuntimeException('REDIS_UNAVAILABLE');
    return $r;
}
function wlock_offset(): string
{
    $cfg = wlock_cfg();
    // 時刻オフセットはP0試験専用（テストインスタンスでのみ使う）。本番経路では常に0。
    return $cfg['test'] ? (string) $cfg['time_offset_ms'] : '0';
}

// ---------- Lua スクリプト ----------
const WLOCK_LUA_ACQUIRE = <<<'LUA'
local t = redis.call('TIME')
local now = tonumber(t[1])*1000 + math.floor(tonumber(t[2])/1000) + tonumber(ARGV[7])
local epoch = redis.call('GET', KEYS[2])
if not epoch then return cjson.encode({ok=false, err='EPOCH_MISSING'}) end
local L = tonumber(ARGV[4]); local M = tonumber(ARGV[5]); local P = tonumber(ARGV[6])
local function newval()
  return cjson.encode({schema=1, epoch=epoch, owner=ARGV[1], actor=ARGV[2],
    acquired_at_ms=now, expire_at_ms=now+L, max_until_ms=now+M, base_hash=ARGV[3], renew_count=0})
end
local raw = redis.call('GET', KEYS[1])
if not raw then
  redis.call('SET', KEYS[1], newval(), 'PX', P)
  return cjson.encode({ok=true, result='ACQUIRED', expire_at_ms=now+L, max_until_ms=now+M, epoch=epoch})
end
local pt = redis.call('PTTL', KEYS[1])
if pt == -1 then return cjson.encode({ok=false, err='NO_TTL'}) end
local okd, v = pcall(cjson.decode, raw)
if not okd or type(v) ~= 'table' then return cjson.encode({ok=false, err='CORRUPT'}) end
if v.schema ~= 1 then return cjson.encode({ok=false, err='BAD_SCHEMA'}) end
if v.epoch ~= epoch then return cjson.encode({ok=false, err='EPOCH_MISMATCH'}) end
if v.expire_at_ms > v.max_until_ms or v.acquired_at_ms > now then return cjson.encode({ok=false, err='TIME_ANOMALY'}) end
if now < v.expire_at_ms then
  return cjson.encode({ok=false, err='BUSY', holder_actor=v.actor, expire_at_ms=v.expire_at_ms, max_until_ms=v.max_until_ms})
end
redis.call('SET', KEYS[1], newval(), 'PX', P)
return cjson.encode({ok=true, result='TAKEN_OVER', expire_at_ms=now+L, max_until_ms=now+M, epoch=epoch})
LUA;

const WLOCK_LUA_RENEW = <<<'LUA'
local t = redis.call('TIME')
local now = tonumber(t[1])*1000 + math.floor(tonumber(t[2])/1000) + tonumber(ARGV[3])
local epoch = redis.call('GET', KEYS[2])
if not epoch then return cjson.encode({ok=false, err='EPOCH_MISSING'}) end
local raw = redis.call('GET', KEYS[1])
if not raw then return cjson.encode({ok=false, err='GONE'}) end
local pt = redis.call('PTTL', KEYS[1])
if pt == -1 then return cjson.encode({ok=false, err='NO_TTL'}) end
local okd, v = pcall(cjson.decode, raw)
if not okd or type(v) ~= 'table' then return cjson.encode({ok=false, err='CORRUPT'}) end
if v.schema ~= 1 then return cjson.encode({ok=false, err='BAD_SCHEMA'}) end
if v.epoch ~= epoch then return cjson.encode({ok=false, err='EPOCH_MISMATCH'}) end
if v.owner ~= ARGV[1] then return cjson.encode({ok=false, err='NOT_OWNER'}) end
if v.expire_at_ms > v.max_until_ms or v.acquired_at_ms > now then return cjson.encode({ok=false, err='TIME_ANOMALY'}) end
if now >= v.expire_at_ms then return cjson.encode({ok=false, err='EXPIRED'}) end
local logical_rem = v.expire_at_ms - now
if pt < logical_rem then return cjson.encode({ok=false, err='PHYS_ANOMALY'}) end
local new_exp = math.min(now + tonumber(ARGV[2]), v.max_until_ms)
if new_exp <= v.expire_at_ms then return cjson.encode({ok=false, err='MAXED', expire_at_ms=v.expire_at_ms}) end
v.expire_at_ms = new_exp
v.renew_count = (v.renew_count or 0) + 1
redis.call('SET', KEYS[1], cjson.encode(v), 'KEEPTTL')
return cjson.encode({ok=true, result='RENEWED', expire_at_ms=new_exp, renew_count=v.renew_count})
LUA;

const WLOCK_LUA_RELEASE = <<<'LUA'
local epoch = redis.call('GET', KEYS[2])
if not epoch then return cjson.encode({ok=false, err='EPOCH_MISSING'}) end
local raw = redis.call('GET', KEYS[1])
if not raw then return cjson.encode({ok=true, result='ALREADY_GONE'}) end
local okd, v = pcall(cjson.decode, raw)
if not okd or type(v) ~= 'table' then return cjson.encode({ok=false, err='CORRUPT'}) end
if v.epoch ~= epoch then return cjson.encode({ok=false, err='EPOCH_MISMATCH'}) end
if v.owner ~= ARGV[1] then return cjson.encode({ok=false, err='NOT_OWNER'}) end
redis.call('DEL', KEYS[1])
return cjson.encode({ok=true, result='RELEASED'})
LUA;

const WLOCK_LUA_APPROVE = <<<'LUA'
local t = redis.call('TIME')
local now = tonumber(t[1])*1000 + math.floor(tonumber(t[2])/1000) + tonumber(ARGV[4])
local epoch = redis.call('GET', KEYS[2])
if not epoch then return cjson.encode({ok=false, err='EPOCH_MISSING'}) end
local raw = redis.call('GET', KEYS[1])
if not raw then return cjson.encode({ok=false, err='GONE'}) end
local pt = redis.call('PTTL', KEYS[1])
if pt == -1 then return cjson.encode({ok=false, err='NO_TTL'}) end
local okd, v = pcall(cjson.decode, raw)
if not okd or type(v) ~= 'table' then return cjson.encode({ok=false, err='CORRUPT'}) end
if v.schema ~= 1 then return cjson.encode({ok=false, err='BAD_SCHEMA'}) end
if v.epoch ~= epoch then return cjson.encode({ok=false, err='EPOCH_MISMATCH'}) end
if v.owner ~= ARGV[1] then return cjson.encode({ok=false, err='NOT_OWNER'}) end
if v.expire_at_ms > v.max_until_ms or v.acquired_at_ms > now then return cjson.encode({ok=false, err='TIME_ANOMALY'}) end
if now >= v.expire_at_ms then return cjson.encode({ok=false, err='EXPIRED'}) end
local logical_rem = v.expire_at_ms - now
if logical_rem < tonumber(ARGV[3]) then return cjson.encode({ok=false, err='INSUFFICIENT_REMAINING', remaining_ms=logical_rem}) end
if pt < logical_rem then return cjson.encode({ok=false, err='PHYS_ANOMALY'}) end
if v.base_hash ~= ARGV[2] then return cjson.encode({ok=false, err='BASE_HASH_MISMATCH'}) end
return cjson.encode({ok=true, result='APPROVED', remaining_ms=logical_rem})
LUA;

function wlock_eval(Redis $r, string $script, array $keys, array $argv): array
{
    try {
        $res = $r->eval($script, array_merge($keys, $argv), count($keys));
    } catch (Throwable $e) {
        return ['ok' => false, 'err' => 'REDIS_ERROR', 'detail' => 'eval failed'];
    }
    if (!is_string($res)) return ['ok' => false, 'err' => 'RESPONSE_LOST'];
    $j = json_decode($res, true);
    return is_array($j) ? $j : ['ok' => false, 'err' => 'BAD_RESPONSE'];
}

// ---------- セッション ----------
function wlock_session_path(string $wiki, string $page): string
{
    $cfg = wlock_cfg();
    return $cfg['sessions_dir'] . '/' . $wiki . '__' . $page . '.json';
}
function wlock_save_session(array $s): void
{
    // 書き戻し先は「読み込んだセッションファイル自身」。正規パスへ書くと、
    // 別ファイルで保持された旧セッションの状態更新が現保持者のセッションを
    // 上書きしてしまう（P0-05で検出）。
    $p = $s['_path'] ?? wlock_session_path($s['wiki'], $s['page']);
    unset($s['_path']);
    file_put_contents($p, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    @chmod($p, 0600);
}
function wlock_load_session(string $path): array
{
    $j = json_decode((string) @file_get_contents($path), true);
    if (!is_array($j) || !isset($j['wiki'], $j['page'], $j['uuid'], $j['base_hash'])) {
        wlock_out(['ok' => false, 'err' => 'BAD_SESSION'], 2);
    }
    $j['_path'] = $path;
    return $j;
}
function wlock_expected_epoch(): ?string
{
    $cfg = wlock_cfg();
    $j = json_decode((string) @file_get_contents($cfg['epoch_file']), true);
    return (is_array($j) && isset($j['epoch']) && is_string($j['epoch'])) ? $j['epoch'] : null;
}

// ---------- 共通flock ----------
function wlock_flock_acquire(array $meta): array
{
    $cfg = wlock_cfg();
    $fh = @fopen($cfg['flock_path'], 'ce');
    if ($fh === false) return ['ok' => false, 'err' => 'FLOCK_OPEN_FAILED'];
    $deadline = microtime(true) + $cfg['flock_wait_ms'] / 1000.0;
    while (true) {
        if (flock($fh, LOCK_EX | LOCK_NB)) break;
        if (microtime(true) >= $deadline) {
            fclose($fh);
            return ['ok' => false, 'err' => 'FLOCK_TIMEOUT'];
        }
        usleep(100000);
    }
    $hold = array_merge(['pid' => getmypid(), 'since' => wlock_now_iso(), 'since_ms' => (int) (microtime(true) * 1000)], $meta);
    @file_put_contents($cfg['flock_hold_file'], json_encode($hold, JSON_UNESCAPED_UNICODE) . "\n");
    return ['ok' => true, 'fh' => $fh];
}
function wlock_flock_release(array $f): void
{
    $cfg = wlock_cfg();
    @unlink($cfg['flock_hold_file']);
    if (isset($f['fh']) && is_resource($f['fh'])) {
        flock($f['fh'], LOCK_UN);
        fclose($f['fh']);
    }
}

// ---------- 取得 ----------
function wlock_cmd_acquire(array $o): void
{
    $cfg = wlock_cfg();
    $op = wlock_op_id();
    $res = wlock_resolve_page($o['wiki'], $o['page']);
    if (!$res['ok']) wlock_out(['ok' => false, 'err' => $res['err'], 'op' => $op], 2);
    if (wlock_is_closed($o['wiki'], $res['page'])) {
        wlock_log('acquire_refused', ['op' => $op, 'wiki' => $o['wiki'], 'result' => 'CLOSED_CLASS']);
        wlock_out(['ok' => false, 'err' => 'CLOSED_CLASS', 'op' => $op], 2);
    }
    if (wlock_expected_epoch() === null) {
        wlock_out(['ok' => false, 'err' => 'EPOCH_NOT_INITIALIZED', 'op' => $op], 3);
    }
    $base = wlock_base_hash($res['path'], $res['exists']);
    if ($base === 'UNREADABLE') wlock_out(['ok' => false, 'err' => 'TARGET_UNREADABLE', 'op' => $op], 3);
    $r = wlock_redis('editor');
    $f = wlock_flock_acquire(['op' => $op, 'phase' => 'acquire', 'wiki' => $o['wiki'], 'page' => $res['page']]);
    if (!$f['ok']) {
        wlock_log('acquire_refused', ['op' => $op, 'wiki' => $o['wiki'], 'page' => $res['page'], 'result' => $f['err']]);
        wlock_out(['ok' => false, 'err' => $f['err'], 'op' => $op], 2);
    }
    $uuid = wlock_uuid();
    $actor = $o['actor'] ?? (wlock_env('MAGI_WLOCK_ACTOR', 'kaori'));
    $ans = wlock_eval($r, WLOCK_LUA_ACQUIRE, [wlock_lock_key($o['wiki'], $res['page']), 'lock:epoch'],
        [$uuid, $actor, $base, (string) $cfg['L_ms'], (string) $cfg['M_ms'], (string) $cfg['P_ms'], wlock_offset()]);
    wlock_flock_release($f);
    if (empty($ans['ok'])) {
        wlock_log('acquire_refused', ['op' => $op, 'wiki' => $o['wiki'], 'page' => $res['page'], 'actor' => $actor, 'result' => $ans['err'] ?? 'ERROR']);
        $code = in_array($ans['err'] ?? '', ['EPOCH_MISSING', 'EPOCH_MISMATCH', 'NO_TTL', 'CORRUPT', 'BAD_SCHEMA', 'TIME_ANOMALY'], true) ? 3 : 2;
        wlock_out(['ok' => false, 'err' => $ans['err'] ?? 'ERROR', 'op' => $op,
            'holder_actor' => $ans['holder_actor'] ?? null, 'holder_expire_at_ms' => $ans['expire_at_ms'] ?? null], $code);
    }
    $session = [
        'wiki' => $o['wiki'], 'page' => $res['page'], 'uuid' => $uuid, 'actor' => $actor,
        'epoch' => $ans['epoch'], 'base_hash' => $base,
        'acquired_at_ms' => $ans['expire_at_ms'] - $cfg['L_ms'],
        'expire_at_ms' => $ans['expire_at_ms'], 'max_until_ms' => $ans['max_until_ms'],
        'op' => $op, 'state' => 'HELD',
    ];
    wlock_save_session($session);
    wlock_log('acquire', ['op' => $op, 'wiki' => $o['wiki'], 'page' => $res['page'], 'actor' => $actor, 'result' => $ans['result']]);
    wlock_out(['ok' => true, 'result' => $ans['result'], 'op' => $op,
        'session' => wlock_session_path($o['wiki'], $res['page']),
        'expire_at_ms' => $ans['expire_at_ms'], 'max_until_ms' => $ans['max_until_ms']], 0);
}

// ---------- 延長 ----------
function wlock_do_renew(Redis $r, array $s, string $op): array
{
    $cfg = wlock_cfg();
    $ans = wlock_eval($r, WLOCK_LUA_RENEW, [wlock_lock_key($s['wiki'], $s['page']), 'lock:epoch'],
        [$s['uuid'], (string) $cfg['L_ms'], wlock_offset()]);
    if (!empty($ans['ok'])) {
        $s['expire_at_ms'] = $ans['expire_at_ms'];
        wlock_save_session($s);
        $held = $ans['expire_at_ms'] - ($s['acquired_at_ms'] ?? $ans['expire_at_ms']);
        wlock_log('renew', ['op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'], 'actor' => $s['actor'] ?? null, 'result' => 'RENEWED']);
        if (($s['max_until_ms'] - $ans['expire_at_ms']) <= 0 || ($ans['expire_at_ms'] - $s['acquired_at_ms']) >= $cfg['warn_ms']) {
            wlock_log('renew_warn', ['op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'], 'result' => 'LONG_HOLD']);
        }
    } else {
        wlock_log('renew_refused', ['op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'], 'result' => $ans['err'] ?? 'ERROR']);
        if (($ans['err'] ?? '') === 'EXPIRED') {
            $s['state'] = 'EXPIRED_OBSERVED';
            wlock_save_session($s);
        }
    }
    return $ans;
}
function wlock_cmd_renew(array $o): void
{
    $s = wlock_load_session($o['session']);
    if (($s['state'] ?? '') === 'EXPIRED_OBSERVED') wlock_out(['ok' => false, 'err' => 'EXPIRED_OBSERVED'], 2);
    $r = wlock_redis('editor');
    $ans = wlock_do_renew($r, $s, wlock_op_id());
    wlock_out($ans + ['ok' => !empty($ans['ok'])], !empty($ans['ok']) ? 0 : 2);
}
function wlock_cmd_renew_loop(array $o): void
{
    $cfg = wlock_cfg();
    $s = wlock_load_session($o['session']);
    $r = wlock_redis('editor');
    $op = wlock_op_id();
    while (true) {
        usleep((int) ($cfg['R_ms'] * 1000));
        $ans = wlock_do_renew($r, $s, $op);
        if (empty($ans['ok'])) {
            wlock_out(['ok' => false, 'err' => $ans['err'] ?? 'ERROR', 'op' => $op], 2);
        }
        $s = wlock_load_session($o['session']);
    }
}

// ---------- 解放 ----------
function wlock_cmd_release(array $o): void
{
    $op = wlock_op_id();
    $s = wlock_load_session($o['session']);
    $r = wlock_redis('editor');
    $ans = wlock_eval($r, WLOCK_LUA_RELEASE, [wlock_lock_key($s['wiki'], $s['page']), 'lock:epoch'], [$s['uuid']]);
    wlock_log('release', ['op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'], 'actor' => $s['actor'] ?? null, 'result' => $ans['result'] ?? ($ans['err'] ?? 'ERROR')]);
    if (!empty($ans['ok'])) @unlink($o['session']);
    wlock_out($ans + ['ok' => !empty($ans['ok'])], !empty($ans['ok']) ? 0 : 2);
}

// ---------- 保存 ----------
function wlock_cmd_save(array $o): void
{
    $cfg = wlock_cfg();
    $op = wlock_op_id();
    $s = wlock_load_session($o['session']);
    if (($s['state'] ?? '') === 'EXPIRED_OBSERVED' || ($s['state'] ?? '') === 'UNKNOWN') {
        wlock_out(['ok' => false, 'err' => 'SESSION_' . $s['state'], 'op' => $op], 2);
    }
    $res = wlock_resolve_page($s['wiki'], $s['page']);
    if (!$res['ok']) wlock_out(['ok' => false, 'err' => $res['err'], 'op' => $op], 2);
    if (wlock_is_closed($s['wiki'], $res['page'])) {
        wlock_out(['ok' => false, 'err' => 'CLOSED_CLASS', 'op' => $op], 2);
    }
    if (is_file($cfg['clock_anomaly_file'])) {
        wlock_log('save_refused', ['op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'], 'result' => 'CLOCK_ANOMALY']);
        wlock_out(['ok' => false, 'err' => 'CLOCK_ANOMALY', 'op' => $op], 3);
    }
    $content = @file_get_contents($o['content']);
    if ($content === false) wlock_out(['ok' => false, 'err' => 'DRAFT_UNREADABLE', 'op' => $op], 2);
    $r = wlock_redis('editor');
    $f = wlock_flock_acquire(['op' => $op, 'phase' => 'save', 'wiki' => $s['wiki'], 'page' => $s['page']]);
    if (!$f['ok']) {
        wlock_log('save_refused', ['op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'], 'result' => $f['err']]);
        wlock_out(['ok' => false, 'err' => $f['err'], 'op' => $op], 2);
    }
    $fail = function (string $err, int $code) use ($f, $op, $s) {
        wlock_log('save_refused', ['op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'], 'result' => $err]);
        wlock_flock_release($f);
        wlock_out(['ok' => false, 'err' => $err, 'op' => $op], $code);
    };
    // 開始版照合（同一読み取りから本文＋ハッシュを作る前提: ここで正本を再読込して照合）
    $curExists = is_file($res['path']);
    $curHash = wlock_base_hash($res['path'], $curExists);
    if ($curHash !== $s['base_hash']) $fail('VERSION_MISMATCH', 2);
    // Lua最終照合（保存承認）
    $ans = wlock_eval($r, WLOCK_LUA_APPROVE, [wlock_lock_key($s['wiki'], $s['page']), 'lock:epoch'],
        [$s['uuid'], $s['base_hash'], (string) $cfg['S_ms'], wlock_offset()]);
    if (empty($ans['ok'])) $fail($ans['err'] ?? 'APPROVE_FAILED', 2);
    // 保存承認記録（書けなければ承認しない）
    $recOk = wlock_append_jsonl($cfg['approvals_log'], [
        'ts' => wlock_now_iso(), 'op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'],
        'actor' => $s['actor'] ?? null, 'base_hash' => $s['base_hash'], 'result' => 'APPROVED',
    ]);
    if (!$recOk) $fail('APPROVAL_RECORD_FAILED', 3);
    // 一時ファイル＋fsync＋rename＋親ディレクトリfsync
    $dir = dirname($res['path']);
    $tmp = $dir . '/.' . $s['page'] . '.tmp-' . $op;
    $renamed = false;
    try {
        if (@file_put_contents($tmp, $content) !== strlen($content)) throw new RuntimeException('write failed');
        $tf = @fopen($tmp, 'rb');
        if ($tf) { fsync($tf); fclose($tf); }
        @chmod($tmp, 0660);
        // P0-06 試験用フック: 版照合・承認後、rename直前で意図的に停止する
        if ($cfg['test'] && wlock_env('MAGI_WLOCK_TEST_PAUSE_BEFORE_RENAME', '0') === '1') {
            $gate = $cfg['state_dir'] . '/pause-gate';
            $waited = 0;
            while (true) {
                clearstatcache(true, $gate);
                if (!is_file($gate)) break;
                if (++$waited > 3000) throw new RuntimeException('pause gate timeout');
                usleep(100000);
            }
        }
        if (!@rename($tmp, $res['path'])) throw new RuntimeException('rename failed');
        $renamed = true;
        $df = @fopen($dir, 'r');
        if ($df) { fsync($df); fclose($df); }
        // P0-07 試験用フック: rename完了後、結果記録の前に意図的に停止する（結果不明の再現）
        if ($cfg['test'] && wlock_env('MAGI_WLOCK_TEST_PAUSE_AFTER_RENAME', '0') === '1') {
            $gate2 = $cfg['state_dir'] . '/pause-gate-after';
            $waited2 = 0;
            while (true) {
                clearstatcache(true, $gate2);
                if (!is_file($gate2)) break;
                if (++$waited2 > 3000) throw new RuntimeException('pause gate timeout');
                usleep(100000);
            }
        }
    } catch (Throwable $e) {
        if (!$renamed) {
            @unlink($tmp);
            $fail('WRITE_FAILED', 3);
        }
        // rename後の異常は結果不明として扱い、自動再保存しない
        wlock_append_jsonl($cfg['approvals_log'], [
            'ts' => wlock_now_iso(), 'op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'], 'result' => 'RESULT_UNKNOWN',
        ]);
        $s['state'] = 'UNKNOWN';
        wlock_save_session($s);
        wlock_flock_release($f);
        wlock_out(['ok' => false, 'err' => 'RESULT_UNKNOWN', 'op' => $op], 4);
    }
    $newHash = wlock_base_hash($res['path'], true);
    $recOk2 = wlock_append_jsonl($cfg['approvals_log'], [
        'ts' => wlock_now_iso(), 'op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'],
        'actor' => $s['actor'] ?? null, 'base_hash' => $s['base_hash'], 'new_hash' => $newHash, 'result' => 'SAVED',
    ]);
    wlock_log('save', ['op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'], 'actor' => $s['actor'] ?? null, 'result' => $recOk2 ? 'SAVED' : 'RESULT_UNKNOWN']);
    wlock_flock_release($f);
    if (!$recOk2) {
        $s['state'] = 'UNKNOWN';
        wlock_save_session($s);
        wlock_out(['ok' => false, 'err' => 'RESULT_UNKNOWN', 'op' => $op], 4);
    }
    $s['base_hash'] = $newHash;
    wlock_save_session($s);
    if (empty($o['keep-lock'])) {
        $rel = wlock_eval($r, WLOCK_LUA_RELEASE, [wlock_lock_key($s['wiki'], $s['page']), 'lock:epoch'], [$s['uuid']]);
        wlock_log('release', ['op' => $op, 'wiki' => $s['wiki'], 'page' => $s['page'], 'result' => $rel['result'] ?? ($rel['err'] ?? 'ERROR')]);
        if (!empty($rel['ok'])) @unlink($o['session']);
    }
    wlock_out(['ok' => true, 'result' => 'SAVED', 'op' => $op, 'new_hash' => $newHash], 0);
}

// ---------- 一括（取得→保存→解放） ----------
function wlock_cmd_put(array $o): void
{
    $cfg = wlock_cfg();
    // 取得はサブプロセスではなく同一プロセスで連続実行する（セッションを受け渡す）
    $res = wlock_resolve_page($o['wiki'], $o['page']);
    if (!$res['ok']) wlock_out(['ok' => false, 'err' => $res['err']], 2);
    $before = @file_get_contents(wlock_session_path($o['wiki'], $res['page']));
    wlock_cmd_acquire_and_return($o, $res);
    $o2 = $o;
    $o2['session'] = wlock_session_path($o['wiki'], $res['page']);
    wlock_cmd_save($o2);
}
function wlock_cmd_acquire_and_return(array $o, array $res): void
{
    // wlock_cmd_acquire は終了するため、put 用に取得だけを行いセッションを作る複製経路
    $cfg = wlock_cfg();
    $op = wlock_op_id();
    if (wlock_is_closed($o['wiki'], $res['page'])) wlock_out(['ok' => false, 'err' => 'CLOSED_CLASS', 'op' => $op], 2);
    if (wlock_expected_epoch() === null) wlock_out(['ok' => false, 'err' => 'EPOCH_NOT_INITIALIZED', 'op' => $op], 3);
    $base = wlock_base_hash($res['path'], $res['exists']);
    $r = wlock_redis('editor');
    $f = wlock_flock_acquire(['op' => $op, 'phase' => 'acquire', 'wiki' => $o['wiki'], 'page' => $res['page']]);
    if (!$f['ok']) wlock_out(['ok' => false, 'err' => $f['err'], 'op' => $op], 2);
    $uuid = wlock_uuid();
    $actor = $o['actor'] ?? (wlock_env('MAGI_WLOCK_ACTOR', 'kaori'));
    $ans = wlock_eval($r, WLOCK_LUA_ACQUIRE, [wlock_lock_key($o['wiki'], $res['page']), 'lock:epoch'],
        [$uuid, $actor, $base, (string) $cfg['L_ms'], (string) $cfg['M_ms'], (string) $cfg['P_ms'], wlock_offset()]);
    wlock_flock_release($f);
    if (empty($ans['ok'])) {
        wlock_log('acquire_refused', ['op' => $op, 'wiki' => $o['wiki'], 'page' => $res['page'], 'result' => $ans['err'] ?? 'ERROR']);
        wlock_out(['ok' => false, 'err' => $ans['err'] ?? 'ERROR', 'op' => $op], 2);
    }
    $session = [
        'wiki' => $o['wiki'], 'page' => $res['page'], 'uuid' => $uuid, 'actor' => $actor,
        'epoch' => $ans['epoch'], 'base_hash' => $base,
        'acquired_at_ms' => $ans['expire_at_ms'] - $cfg['L_ms'],
        'expire_at_ms' => $ans['expire_at_ms'], 'max_until_ms' => $ans['max_until_ms'],
        'op' => $op, 'state' => 'HELD',
    ];
    wlock_save_session($session);
    wlock_log('acquire', ['op' => $op, 'wiki' => $o['wiki'], 'page' => $res['page'], 'actor' => $actor, 'result' => $ans['result']]);
}

// ---------- 有効性判定（PHP側・全処理で統一。設計 §3 の式を写す） ----------
function wlock_judge(?string $raw, int $pttl, ?string $epoch, int $nowMs): array
{
    if ($raw === null) return ['state' => 'ABSENT'];
    if ($pttl === -1) return ['state' => 'ANOMALY', 'reason' => 'NO_TTL'];
    $v = json_decode($raw, true);
    if (!is_array($v)) return ['state' => 'ANOMALY', 'reason' => 'CORRUPT'];
    if (($v['schema'] ?? null) !== 1) return ['state' => 'ANOMALY', 'reason' => 'BAD_SCHEMA'];
    if ($epoch === null) return ['state' => 'ANOMALY', 'reason' => 'EPOCH_MISSING'];
    if (($v['epoch'] ?? null) !== $epoch) return ['state' => 'ANOMALY', 'reason' => 'EPOCH_MISMATCH'];
    if (!isset($v['acquired_at_ms'], $v['expire_at_ms'], $v['max_until_ms'])) return ['state' => 'ANOMALY', 'reason' => 'CORRUPT'];
    if ($v['expire_at_ms'] > $v['max_until_ms'] || $v['acquired_at_ms'] > $nowMs) return ['state' => 'ANOMALY', 'reason' => 'TIME_ANOMALY'];
    if ($nowMs < $v['expire_at_ms']) {
        if ($pttl >= 0 && $pttl < ($v['expire_at_ms'] - $nowMs)) return ['state' => 'ANOMALY', 'reason' => 'PHYS_ANOMALY'];
        return ['state' => 'VALID', 'value' => $v];
    }
    return ['state' => 'EXPIRED', 'value' => $v];
}
function wlock_redis_now_ms(Redis $r): int
{
    $t = $r->time();
    return (int) $t[0] * 1000 + intdiv((int) $t[1], 1000);
}
function wlock_scan_locks(Redis $r): array
{
    $out = [];
    $it = null;
    while (($keys = $r->scan($it, 'lock:*', 200)) !== false) {
        foreach ($keys as $k) {
            if ($k === 'lock:epoch') continue;
            $out[] = $k;
        }
        if ($it === 0) break;
    }
    return $out;
}

// ---------- 状態表示 ----------
function wlock_cmd_status(array $o): void
{
    $r = wlock_redis('monitor');
    $epoch = $r->get('lock:epoch');
    $epoch = is_string($epoch) ? $epoch : null;
    $now = wlock_redis_now_ms($r);
    $rows = [];
    foreach (wlock_scan_locks($r) as $k) {
        $raw = $r->get($k);
        $pt = (int) $r->pttl($k);
        $j = wlock_judge(is_string($raw) ? $raw : null, $pt, $epoch, $now);
        $row = ['key' => $k, 'state' => $j['state']];
        if (isset($j['reason'])) $row['reason'] = $j['reason'];
        if (isset($j['value'])) {
            $row['actor'] = $j['value']['actor'] ?? null;
            $row['expire_in_ms'] = $j['value']['expire_at_ms'] - $now;
            $row['pttl_ms'] = $pt;
        }
        $rows[] = $row;
    }
    wlock_out(['ok' => true, 'epoch_present' => $epoch !== null, 'locks' => $rows], 0);
}

// ---------- 自動コミット用チェック ----------
function wlock_cmd_check(array $o): void
{
    $cfg = wlock_cfg();
    try {
        $r = wlock_redis('monitor');
        if (!$r->ping()) throw new RuntimeException('ping failed');
    } catch (Throwable $e) {
        wlock_out(['ok' => false, 'decision' => 'SKIP', 'reason' => 'REDIS_DOWN'], 3);
    }
    $epoch = $r->get('lock:epoch');
    $epoch = is_string($epoch) ? $epoch : null;
    if ($epoch === null) wlock_out(['ok' => false, 'decision' => 'SKIP', 'reason' => 'EPOCH_MISSING'], 3);
    $expected = wlock_expected_epoch();
    if ($expected !== null && $expected !== $epoch) {
        wlock_out(['ok' => false, 'decision' => 'SKIP', 'reason' => 'EPOCH_MISMATCH'], 3);
    }
    $now = wlock_redis_now_ms($r);
    $valid = 0; $expired = 0; $stale = 0; $anomalies = [];
    foreach (wlock_scan_locks($r) as $k) {
        $raw = $r->get($k);
        $pt = (int) $r->pttl($k);
        $j = wlock_judge(is_string($raw) ? $raw : null, $pt, $epoch, $now);
        if ($j['state'] === 'VALID') $valid++;
        elseif ($j['state'] === 'EXPIRED') $expired++;
        elseif ($j['state'] === 'ANOMALY' && ($j['reason'] ?? '') === 'EPOCH_MISMATCH') $stale++;
        // 世代不一致のキーは死んだ世代のロック（保持者の操作は全て拒否される）であり、
        // 論理的に有効な編集ではないため、コミットゲートでは数えない（監視では異常として扱う）。
        elseif ($j['state'] === 'ANOMALY') $anomalies[] = ['key' => $k, 'reason' => $j['reason']];
    }
    if ($anomalies) wlock_out(['ok' => false, 'decision' => 'SKIP', 'reason' => 'ANOMALY', 'anomalies' => $anomalies], 3);
    if ($valid > 0) wlock_out(['ok' => false, 'decision' => 'SKIP', 'reason' => 'LOCKED', 'valid_locks' => $valid], 2);
    wlock_out(['ok' => true, 'decision' => 'PROCEED', 'expired_keys' => $expired, 'stale_keys' => $stale], 0);
}

// ---------- 通知（Slackボット。失敗しても本処理は止めない） ----------
function wlock_notify(string $text): bool
{
    $cfg = wlock_cfg();
    if ($cfg['test'] || wlock_env('MAGI_WLOCK_NOTIFY_CAPTURE', null)) {
        $cap = wlock_env('MAGI_WLOCK_NOTIFY_CAPTURE', $cfg['state_dir'] . '/notify-capture.jsonl');
        return wlock_append_jsonl($cap, ['ts' => wlock_now_iso(), 'text' => $text]);
    }
    $tokenFile = '/home/muse/.slack-bot-token';
    $token = is_file($tokenFile) ? trim((string) file_get_contents($tokenFile)) : '';
    if ($token === '') return false;
    $payload = json_encode(['channel' => 'C0CRZDH74PL', 'text' => $text]);
    $ch = curl_init('https://slack.com/api/chat.postMessage');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8', 'Authorization: Bearer ' . $token],
        CURLOPT_TIMEOUT => 10,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    if (!is_string($res)) return false;
    $j = json_decode($res, true);
    return is_array($j) && !empty($j['ok']);
}

// ---------- 監視（1回分） ----------
function wlock_cmd_monitor(array $o): void
{
    $cfg = wlock_cfg();
    $op = wlock_op_id();
    $found = []; // reason-key => detail
    $counts = ['valid' => 0, 'expired' => 0, 'anomaly' => 0];
    $redisOk = false; $epoch = null;
    try {
        $r = wlock_redis('monitor');
        $redisOk = (bool) $r->ping();
        if ($redisOk) {
            $e = $r->get('lock:epoch');
            $epoch = is_string($e) ? $e : null;
            if ($epoch === null) $found['EPOCH_MISSING'] = 'epoch key absent';
            $expected = wlock_expected_epoch();
            if ($epoch !== null && $expected !== null && $epoch !== $expected) $found['EPOCH_MISMATCH'] = 'redis epoch differs from gateway expectation';
            $now = wlock_redis_now_ms($r);
            foreach (wlock_scan_locks($r) as $k) {
                $raw = $r->get($k);
                $pt = (int) $r->pttl($k);
                $j = wlock_judge(is_string($raw) ? $raw : null, $pt, $epoch, $now);
                if ($j['state'] === 'VALID') {
                    $counts['valid']++;
                    $heldMs = $now - ($j['value']['acquired_at_ms'] ?? $now);
                    if ($heldMs >= $cfg['warn_ms']) $found['LONG_HOLD:' . $k] = 'logical hold exceeded warn threshold';
                    if ($heldMs >= $cfg['M_ms']) $found['MAX_HOLD:' . $k] = 'logical hold reached cap';
                } elseif ($j['state'] === 'EXPIRED') {
                    $counts['expired']++;
                } else {
                    $counts['anomaly']++;
                    $found[($j['reason'] ?? 'ANOMALY') . ':' . $k] = 'lock value anomaly';
                }
            }
            // 時計検査: Redis TIME（壁時計）と単調時計の経過差
            $mono = (int) (hrtime(true) / 1000000);
            $prev = json_decode((string) @file_get_contents($cfg['clock_state_file']), true);
            if (is_array($prev) && isset($prev['redis_ms'], $prev['mono_ms'])) {
                $wallDelta = $now - $prev['redis_ms'];
                $monoDelta = $mono - $prev['mono_ms'];
                if (abs($wallDelta - $monoDelta) > 2000 && $monoDelta > 0) {
                    $found['CLOCK_ANOMALY'] = 'wall/monotonic drift ' . ($wallDelta - $monoDelta) . 'ms';
                    @file_put_contents($cfg['clock_anomaly_file'], json_encode(['detected_at' => wlock_now_iso()]) . "\n");
                }
            }
            @file_put_contents($cfg['clock_state_file'], json_encode(['redis_ms' => $now, 'mono_ms' => $mono]) . "\n");
        }
    } catch (Throwable $e) {
        $found['REDIS_DOWN'] = 'monitor ping failed';
    }
    if (!$redisOk && !isset($found['REDIS_DOWN'])) $found['REDIS_DOWN'] = 'redis unreachable';
    // flock長時間占有
    $holdRaw = @file_get_contents($cfg['flock_hold_file']);
    if ($holdRaw !== false) {
        $h = json_decode($holdRaw, true);
        if (is_array($h) && isset($h['since_ms']) && (int) (microtime(true) * 1000) - $h['since_ms'] > $cfg['flock_warn_ms']) {
            $found['FLOCK_LONG_HOLD'] = 'save flock held beyond warn threshold';
        }
    }
    // 通知は「初出」の異常だけ（重複通知をしない）
    $prevAnom = json_decode((string) @file_get_contents($cfg['anomalies_file']), true);
    $prevKeys = (is_array($prevAnom) && isset($prevAnom['items']) && is_array($prevAnom['items'])) ? $prevAnom['items'] : [];
    $items = [];
    foreach ($found as $k => $detail) {
        $items[$k] = $prevKeys[$k] ?? ['first_seen' => wlock_now_iso(), 'detail' => $detail];
        if (!isset($prevKeys[$k])) {
            wlock_notify("⚠️ Wikiロック監視: 異常を検知しました（" . explode(':', $k)[0] . "）。詳細はPC0007の監視記録をご確認ください。");
            wlock_log('monitor_notify', ['op' => $op, 'result' => explode(':', $k)[0]]);
        }
    }
    @file_put_contents($cfg['anomalies_file'], json_encode(['updated_at' => wlock_now_iso(), 'items' => $items], JSON_UNESCAPED_UNICODE) . "\n");
    @file_put_contents($cfg['heartbeat_file'], json_encode(['ts' => wlock_now_iso(), 'redis_ok' => $redisOk]) . "\n");
    @chmod($cfg['heartbeat_file'], 0644);
    wlock_append_jsonl($cfg['monitor_log'], ['ts' => wlock_now_iso(), 'op' => $op, 'redis_ok' => $redisOk, 'counts' => $counts, 'anomalies' => array_keys($items)]);
    wlock_out(['ok' => true, 'redis_ok' => $redisOk, 'counts' => $counts, 'anomalies' => array_keys($items)], 0);
}

function wlock_cmd_ping(array $o): void
{
    try {
        $r = wlock_redis('monitor');
        $ok = (bool) $r->ping();
        $e = $r->get('lock:epoch');
        wlock_out(['ok' => $ok, 'epoch_present' => is_string($e)], $ok ? 0 : 3);
    } catch (Throwable $e) {
        wlock_out(['ok' => false, 'err' => 'REDIS_UNAVAILABLE'], 3);
    }
}

// ---------- 世代管理 ----------
function wlock_cmd_epoch_init(array $o): void
{
    $cfg = wlock_cfg();
    $r = wlock_redis('admin');
    $cur = $r->get('lock:epoch');
    if (is_string($cur) && empty($o['force'])) {
        wlock_out(['ok' => false, 'err' => 'EPOCH_ALREADY_SET'], 2);
    }
    $epoch = bin2hex(random_bytes(16));
    $r->set('lock:epoch', $epoch);
    @file_put_contents($cfg['epoch_file'], json_encode(['epoch' => $epoch, 'updated_at' => wlock_now_iso()]) . "\n");
    wlock_log('epoch_change', ['op' => wlock_op_id(), 'result' => empty($o['force']) ? 'INIT' : 'ROTATE']);
    wlock_out(['ok' => true, 'result' => 'EPOCH_SET'], 0);
}
function wlock_cmd_epoch_show(array $o): void
{
    $r = wlock_redis('monitor');
    $e = $r->get('lock:epoch');
    $exp = wlock_expected_epoch();
    wlock_out(['ok' => true, 'redis_epoch_present' => is_string($e), 'gateway_epoch_present' => $exp !== null,
        'match' => (is_string($e) && $exp !== null && hash_equals($e, $exp))], 0);
}
function wlock_cmd_clock_clear(array $o): void
{
    $cfg = wlock_cfg();
    @unlink($cfg['clock_anomaly_file']);
    @unlink($cfg['clock_state_file']);
    wlock_log('clock_clear', ['op' => wlock_op_id(), 'result' => 'CLEARED']);
    wlock_out(['ok' => true, 'result' => 'CLEARED'], 0);
}

// ---------- 引数処理とディスパッチ ----------
function wlock_parse_args(array $argv): array
{
    $o = [];
    for ($i = 0; $i < count($argv); $i++) {
        $a = $argv[$i];
        if (str_starts_with($a, '--')) {
            $k = substr($a, 2);
            if (in_array($k, ['keep-lock', 'force', 'json'], true)) { $o[$k] = true; continue; }
            $o[$k] = $argv[++$i] ?? null;
        }
    }
    return $o;
}

$cmd = $argv[1] ?? '';
$o = wlock_parse_args(array_slice($argv, 2));
try {
switch ($cmd) {
    case 'acquire':
        if (!isset($o['wiki'], $o['page'])) wlock_out(['ok' => false, 'err' => 'ARGS'], 2);
        wlock_cmd_acquire($o);
        break;
    case 'renew':
        if (!isset($o['session'])) wlock_out(['ok' => false, 'err' => 'ARGS'], 2);
        wlock_cmd_renew($o);
        break;
    case 'renew-loop':
        if (!isset($o['session'])) wlock_out(['ok' => false, 'err' => 'ARGS'], 2);
        wlock_cmd_renew_loop($o);
        break;
    case 'release':
        if (!isset($o['session'])) wlock_out(['ok' => false, 'err' => 'ARGS'], 2);
        wlock_cmd_release($o);
        break;
    case 'save':
        if (!isset($o['session'], $o['content'])) wlock_out(['ok' => false, 'err' => 'ARGS'], 2);
        wlock_cmd_save($o);
        break;
    case 'put':
        if (!isset($o['wiki'], $o['page'], $o['content'])) wlock_out(['ok' => false, 'err' => 'ARGS'], 2);
        wlock_cmd_put($o);
        break;
    case 'status':
        wlock_cmd_status($o);
        break;
    case 'check':
        wlock_cmd_check($o);
        break;
    case 'monitor':
        wlock_cmd_monitor($o);
        break;
    case 'ping':
        wlock_cmd_ping($o);
        break;
    case 'epoch-init':
        wlock_cmd_epoch_init($o);
        break;
    case 'epoch-rotate':
        $o['force'] = true;
        wlock_cmd_epoch_init($o);
        break;
    case 'epoch-show':
        wlock_cmd_epoch_show($o);
        break;
    case 'clock-clear':
        wlock_cmd_clock_clear($o);
        break;
    default:
        fwrite(STDERR, "usage: wiki-lock <acquire|renew|renew-loop|release|save|put|status|check|monitor|ping|epoch-init|epoch-rotate|epoch-show|clock-clear> [options]\n");
        exit(2);
}
} catch (Throwable $e) {
    // fail-closed: 基盤異常は理由を示して停止する
    wlock_out(['ok' => false, 'err' => 'REDIS_UNAVAILABLE', 'detail' => $e->getMessage() === 'CRED_UNAVAILABLE' ? 'credentials unavailable' : 'redis connect/auth failed'], 3);
}
