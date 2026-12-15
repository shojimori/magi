<?php

// MAGI パス定義の唯一の正本。
// ソースの所在はこのファイルの位置（リポジトリ構成）から算出し、
// データ・設定の所在はここでのみ切り替える（他ファイルに絶対パスを書かない）。
//
// 移行段階:
//   工程3（ソース切替）: 完了。データ・設定は旧実体を指した。
//   工程5（データ移行）: 完了。データは /var/magi、固定設定・秘密は /etc/magi。

define('MAGI_ROOT', dirname(__DIR__));
define('MAGI_PHP_DIR', MAGI_ROOT . '/PHP');
define('MAGI_WWW_DIR', MAGI_ROOT . '/WWW');
define('MAGI_REMOTION_DIR', MAGI_ROOT . '/remotion');
define('MAGI_TTS_LIB', MAGI_ROOT . '/tts/lib');
define('MAGI_WIKI_DIR', MAGI_ROOT . '/wiki');
// ペルソナ定義専用の置き場。知識Wikiとは混ぜない（知識として検索・添付する
// 対象にしない）。ペルソナは振る舞いの層であり、権限の根拠にはならない。
define('MAGI_PERSONA_WIKI_DIR', MAGI_ROOT . '/persona-wiki');
define('MAGI_MCP_WIKI_DIR', MAGI_ROOT . '/mcp-wiki');
// Wiki排他制御（Redisロック）の資格情報と状態（値は /etc/magi 配下、状態は /var/magi）。
define('MAGI_WLOCK_CRED_FILE', '/etc/magi/redis-lock/credentials.json');
define('MAGI_WLOCK_STATE_DIR', '/var/magi/state/wiki-lock');
// 栞用の派生Wiki（Mori決定、2026-12-15）: 知識Wiki（正本）から相手区分ごとに
// 最適化した派生を実体として作り、正本の更新に追随して作り直す。凝縮は香里が
// 書く。派生の規則と凝縮原稿（香里の著述）はソース側 config/shiori-wiki に置き、
// 生成物（面ごとの実体と版の刻印 manifest）は状態側 /var/magi/state/shiori-wiki
// に置く。生成は PHP/app/shiori-wiki-build.php（手動コマンド＋cron の auto）。
define('MAGI_SHIORI_WIKI_SRC_DIR', MAGI_ROOT . '/config/shiori-wiki');
define('MAGI_SHIORI_WIKI_DIR', '/var/magi/state/shiori-wiki');

// データ・設定（工程5: /var/magi・/etc/magi）
define('MAGI_QUEUE_DB', '/var/magi/db/queue/queue.sqlite3');
define('MAGI_CONFIG_FILE', '/etc/magi/webui-config.json');
// デーモンのクライアントWS（4510）書き込み面の接続シークレット（固定の秘密として /etc/magi に置く）。
define('MAGI_CLIENT_SECRET', '/etc/magi/client-secret');
define('MAGI_RATE_LIMIT_CONFIG', '/etc/magi/rate-limit-config.json');
define('MAGI_RATE_LIMIT_STATE', '/var/magi/state/rate-limit-state.json');
// 香里ヘルスチェック監視役（第一段階: 監視と通知のみ）の状態と追記型ログ。
define('MAGI_KAORI_HEALTH_STATE', '/var/magi/state/kaori-health.json');
// 栞の「今日の話題の種」（毎朝の公開情報シード）。生成は PHP/app/shiori-morning-seed.php、
// 消費は shiori-worker.php の会話応答のみ（当日分だけを使う）。
define('MAGI_SHIORI_SEED_FILE', '/var/magi/state/webui/shiori-seed.json');
// WebUIテロップ用のYahoo!ニュース見出し（公開情報のみ）。生成は shiori-morning-seed.php の
// news サブコマンド（栞シードと取得役を共有し、鮮度のため30分ごと）、消費は WWW/index.php の
// api=news（テロップ最下位の埋め草）だけが使う。朝シードのファイルとは分ける。
define('MAGI_NEWS_HEADLINES_FILE', '/var/magi/state/webui/news-headlines.json');
// 変化の遅い話題（ビッグサイト開催イベント、アニメ見出し）の取得キャッシュ。
// 朝シードとテロップ用取得が共有し、外部取得は数時間に1回までに抑える。
define('MAGI_TOPIC_CACHE_FILE', '/var/magi/state/webui/topic-cache.json');
define('MAGI_KAORI_HEALTH_LOG', '/var/magi/state/kaori-health-log.jsonl');
// MCP結合（Phase 1A: 読み取り専用・公開集合のみ）。資格情報の正本は /etc/magi、
// 公開文書の登録簿と監査はデーモン側（/var/magi）に置く。
define('MAGI_MCP_CLIENTS_FILE', '/etc/magi/mcp-clients.json');
define('MAGI_MCP_LINK_SECRET', '/etc/magi/mcp-link-secret');
define('MAGI_MCP_MANIFEST_KEY', '/etc/magi/mcp-manifest-key.pem');
define('MAGI_MCP_REGISTRY_DB', '/var/magi/db/mcp/registry.sqlite3');
define('MAGI_MCP_STATE_DIR', '/var/magi/state/mcp-api');
define('MAGI_MCP_AUDIT_LOG', '/var/magi/state/mcp-api/audit.jsonl');
define('MAGI_MCP_API_HOST', '172.17.0.1');
define('MAGI_MCP_API_PORT', 4521);
define('MAGI_STATE_DIR', '/var/magi/state/webui');
define('MAGI_WEBUI_DB', '/var/magi/db/webui/webui.sqlite3');
define('MAGI_ASSETS_DIR', MAGI_STATE_DIR . '/assets');
define('MAGI_IMAGES_DIR', MAGI_STATE_DIR . '/images');
define('MAGI_VOICE_DIR', MAGI_STATE_DIR . '/voice');
define('MAGI_MOVIE_OUTPUT_DIR', MAGI_STATE_DIR . '/movie-renders');
define('MAGI_UPLOADS_DIR', '/var/magi/uploads');
define('MAGI_WORKERS_DIR', '/var/magi/workers');

// ローカルワーカー（クローズド、PC0025 の Qwen4）の PC0007 側入口。
// デーモン側アダプタが SSH トンネルでこのポートに Ollama を見せ、WebUI は
// Codex ワーカーと同じ fsockopen の探りで生死を判定する。
define('MAGI_LOCAL_WORKER_HOST', '127.0.0.1');
define('MAGI_LOCAL_WORKER_PORT', 11436);

// ローカルワーカー2台目（クローズド、PC0024 の Qwen4）の PC0007 側入口。
// 1台目と同型の SSH トンネル（magi-local-tunnel2）で別ポートに受ける。
// デーモンは local / local2 の2枠を同格の claim 対象として扱い、片方が
// 落ちていればもう片方だけで継続する。WebUI のローカル表示は2枠の合算
// （少なくとも1枠が生きていれば健全側）で出す（statusLocalWorkerAggregate）。
define('MAGI_LOCAL_WORKER2_HOST', '127.0.0.1');
define('MAGI_LOCAL_WORKER2_PORT', 11437);

function magi_worker_dir(int $i): string
{
    return MAGI_WORKERS_DIR . '/worker' . $i;
}

// SPA バージョンは WWW/VERSION の内容を正とする（旧: releases のリンク先名）。
function magi_spa_version(): ?string
{
    $v = @file_get_contents(MAGI_WWW_DIR . '/VERSION');
    if ($v === false) {
        return null;
    }
    $v = trim($v);
    return $v === '' ? null : $v;
}
