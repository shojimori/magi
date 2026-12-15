#!/usr/bin/env php
<?php
// shiori-morning-seed.php — 栞（MUGI「栞」プロジェクト）の「今日の話題の種」を
// 毎朝1回だけ作る取得役。
//
// Mori指示（2026-12-15）: 栞の雑談の種として、その日の本の話題（新刊・書評）を
// 主に、時事の見出しを添えて、毎朝渡す。本の話題は版元ドットコム（新刊）と
// 好書好日（書評・読み物）、時事は Yahoo!ニュースのトピックスRSSから拾う。
// すべて公開情報のみで、閉域（closed）の情報は一切含めない。取得は1日1回・
// 数リクエストだけの軽い取得に留め、取得できない日は種なしでよい（失敗で
// 止めない。shiori-worker 側は日付の合うシードだけを使うため、古い種が
// 混ざることはない）。
//
// 出力は日付つきJSON（MAGI_SHIORI_SEED_FILE）:
//   {"date":"YYYY-MM-DD","generated_at":"...","items":[
//      {"kind":"new_book","title":"題名","author":"著者","note":"出版社刊","source":"版元ドットコム"},
//      {"kind":"article","title":"記事題名","author":"","note":"連載名","source":"好書好日"},
//      {"kind":"news","title":"見出し","author":"","note":"主要","source":"Yahoo!ニュース"}]}
// 描画と文脈への混ぜ方は shiori-worker.php 側の責務とし、ここでは材料の
// 収集と整形（短く切り詰める）だけを行う。本文の転載はしない（書誌情報・
// 記事題名・ニュース見出しと分類のみ）。
//
// 時事の見出しは雑談の種に使うため、訃報・事件事故など雑談に持ち出しにくい
// ものは語で機械的に除く（編集判断ではなく、種の適性の線引き）。
//
// 使い方:
//   shiori-morning-seed.php fetch   取得して当日のシードを書く（既定）
//   shiori-morning-seed.php show    現在のシードファイルを表示する
//
// 環境変数（テスト用）: SHIORI_SEED_FILE で保存先パスを差し替える。
declare(strict_types=1);

require_once dirname(__DIR__) . '/paths.php';

const SEED_HTTP_TIMEOUT = 20;
const SEED_HTTP_MAX_BYTES = 3145728;
const SEED_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36 MAGI-Shiori-Seed/1.0';
const SEED_HANMOTO_RSS = 'https://www.hanmoto.com/ci/bd/search/hdt/none/pg/none/edate/today/jpo/0/hgroup/1/order/desc/sdate/today/vw/rss20';
const SEED_KOJITSU_TOP = 'https://book.asahi.com/';
const SEED_YAHOO_TOPPICKS = 'https://news.yahoo.co.jp/rss/topics/top-picks.xml';
const SEED_YAHOO_ENTERTAINMENT = 'https://news.yahoo.co.jp/rss/topics/entertainment.xml';
// 雑談の種にしない時事見出しの語（訃報・事件・事故など）。
const SEED_NEWS_NG_WORDS = ['死去', '訃報', '遺体', '死亡', '殺害', '殺人', '容疑', '逮捕', '自殺', '暴行', '強盗', '放火'];

function seed_today(): string
{
    return (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d');
}

function seed_now_str(): string
{
    return (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
}

function seed_path(): string
{
    $env = getenv('SHIORI_SEED_FILE');
    if (is_string($env) && $env !== '' && !is_link($env)) {
        return $env;
    }
    return MAGI_SHIORI_SEED_FILE;
}

// 公開ページを1回だけ取得する。失敗・上限超過は null（種なしに倒す）。
function seed_http_get(string $url): ?string
{
    $ch = curl_init($url);
    if ($ch === false) {
        return null;
    }
    $buf = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => SEED_HTTP_TIMEOUT,
        CURLOPT_USERAGENT => SEED_UA,
        CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buf): int {
            $buf .= $chunk;
            if (strlen($buf) > SEED_HTTP_MAX_BYTES) {
                return 0; // 上限を超えたら中断（戻り値は失敗扱い）
            }
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($ok === false || $code !== 200 || $buf === '' || strlen($buf) > SEED_HTTP_MAX_BYTES) {
        return null;
    }
    return $buf;
}

function seed_clean_text(string $s): string
{
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s);
}

function seed_parse_rss_items(string $xml): array
{
    $prev = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml);
    libxml_use_internal_errors($prev);
    if ($doc === false || !isset($doc->channel->item)) {
        return [];
    }
    $items = [];
    foreach ($doc->channel->item as $it) {
        $items[] = [
            'title' => seed_clean_text((string) $it->title),
            'link' => trim((string) $it->link),
        ];
    }
    return $items;
}

// 版元ドットコムの当日新刊RSS。アイテムの題名文字列は
// 「タイトル - 著者（役割） | 出版社」の形なので、書誌として分解する。
function seed_fetch_hanmoto(int $want): array
{
    $xml = seed_http_get(SEED_HANMOTO_RSS);
    if ($xml === null) {
        return [];
    }
    $out = [];
    foreach (seed_parse_rss_items($xml) as $it) {
        $raw = $it['title'];
        if ($raw === '') {
            continue;
        }
        $publisher = '';
        $rest = $raw;
        $pos = strrpos($rest, ' | ');
        if ($pos !== false) {
            $publisher = trim(substr($rest, $pos + 3));
            $rest = trim(substr($rest, 0, $pos));
        }
        $author = '';
        $title = $rest;
        $pos = strrpos($rest, ' - ');
        if ($pos !== false) {
            $author = trim(substr($rest, $pos + 3));
            $title = trim(substr($rest, 0, $pos));
            // 著者表記中の役割注記（「（著/文）」等、括弧書き）は落とす。
            $author = preg_replace('/\s*[\(（][^\(\)（）]*[\)）]/u', '', $author) ?? $author;
            $author = seed_clean_text($author);
        }
        if ($title === '' || mb_strlen($title) < 2) {
            continue;
        }
        $out[] = [
            'kind' => 'new_book',
            'title' => mb_substr($title, 0, 80),
            'author' => mb_substr($author, 0, 30),
            'note' => $publisher !== '' ? mb_substr($publisher, 0, 20) . '刊' : '',
            'source' => '版元ドットコム',
        ];
        if (count($out) >= $want) {
            break;
        }
    }
    return $out;
}

// 好書好日のトップから、記事見出しと連載名（分類）を拾う。本文は取らない。
function seed_fetch_kojitsu(int $want): array
{
    $html = seed_http_get(SEED_KOJITSU_TOP);
    if ($html === null) {
        return [];
    }
    $out = [];
    // 記事ブロック単位に切り、各ブロックから見出しと分類を対で取る。
    $blocks = preg_split('/module-list-articles__item/', $html) ?: [];
    foreach ($blocks as $b) {
        if (!preg_match('/module-list-articles__heading"><a href="\/article\/\d+">(.*?)<\/a>/s', $b, $m)) {
            continue;
        }
        $title = seed_clean_text(strip_tags($m[1]));
        if ($title === '' || mb_strlen($title) < 4) {
            continue;
        }
        $note = '';
        if (preg_match('/module-list-articles__category"><a href="\/series\/\d+">(.*?)<\/a>/s', $b, $cm)) {
            $note = seed_clean_text(strip_tags($cm[1]));
        }
        $out[] = [
            'kind' => 'article',
            'title' => mb_substr($title, 0, 80),
            'author' => '',
            'note' => mb_substr($note, 0, 30),
            'source' => '好書好日',
        ];
        if (count($out) >= $want) {
            break;
        }
    }
    return $out;
}

function seed_news_ok(string $title): bool
{
    foreach (SEED_NEWS_NG_WORDS as $w) {
        if (mb_strpos($title, $w) !== false) {
            return false;
        }
    }
    return true;
}

// Yahoo!ニュースのトピックスRSSから見出しだけを拾う（本文は転載しない）。
// 主要で足りなければエンタメから補う。note は分野名。
function seed_fetch_yahoo(int $want): array
{
    $out = [];
    $feeds = [
        [SEED_YAHOO_TOPPICKS, '主要'],
        [SEED_YAHOO_ENTERTAINMENT, 'エンタメ'],
    ];
    foreach ($feeds as [$url, $category]) {
        if (count($out) >= $want) {
            break;
        }
        $xml = seed_http_get($url);
        if ($xml === null) {
            continue;
        }
        foreach (seed_parse_rss_items($xml) as $it) {
            $title = $it['title'];
            if ($title === '' || !seed_news_ok($title)) {
                continue;
            }
            $dup = false;
            foreach ($out as $o) {
                if ($o['title'] === $title) {
                    $dup = true;
                    break;
                }
            }
            if ($dup) {
                continue;
            }
            $out[] = [
                'kind' => 'news',
                'title' => mb_substr($title, 0, 60),
                'author' => '',
                'note' => $category,
                'source' => 'Yahoo!ニュース',
            ];
            if (count($out) >= $want) {
                break;
            }
        }
    }
    return $out;
}

function seed_cmd_fetch(): int
{
    $books = array_merge(seed_fetch_hanmoto(2), seed_fetch_kojitsu(1));
    $news = seed_fetch_yahoo(2);
    $items = array_merge($books, $news);
    if ($items === []) {
        // 取得できない日は種なし（古いファイルが残っていても日付照合で使われない）。
        echo json_encode(['ok' => true, 'seeded' => false, 'date' => seed_today()], JSON_UNESCAPED_UNICODE) . "\n";
        return 0;
    }
    $data = [
        'date' => seed_today(),
        'generated_at' => seed_now_str(),
        'items' => $items,
    ];
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        fwrite(STDERR, "seed stage=encode failed\n");
        return 1;
    }
    $path = seed_path();
    $tmp = $path . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $json . "\n") === false || !@rename($tmp, $path)) {
        @unlink($tmp);
        fwrite(STDERR, "seed stage=write failed\n");
        return 1;
    }
    @chmod($path, 0644);
    echo json_encode(['ok' => true, 'seeded' => true, 'date' => $data['date'], 'books' => count($books), 'news' => count($news)], JSON_UNESCAPED_UNICODE) . "\n";
    return 0;
}

function seed_cmd_show(): int
{
    $path = seed_path();
    if (!is_file($path)) {
        echo json_encode(['ok' => true, 'exists' => false], JSON_UNESCAPED_UNICODE) . "\n";
        return 0;
    }
    $raw = @file_get_contents($path);
    echo is_string($raw) ? $raw : '';
    return 0;
}

$cmd = $argv[1] ?? 'fetch';
exit(match ($cmd) {
    'fetch' => seed_cmd_fetch(),
    'show' => seed_cmd_show(),
    default => (static function (): int {
        fwrite(STDERR, "usage: shiori-morning-seed.php [fetch|show]\n");
        return 2;
    })(),
});
