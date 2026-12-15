#!/usr/bin/env php
<?php
// shiori-morning-seed.php — 栞（MUGI「栞」プロジェクト）の「今日の話題の種」を
// 毎朝1回だけ作る取得役。
//
// Mori指示（2026-12-15）: 栞の雑談の種として、その日の本の話題（新刊・書評）を
// 主に、時事の見出しを添えて、毎朝渡す。本の話題は版元ドットコム（新刊）と
// 好書好日（書評・読み物）、時事は Yahoo!ニュースのトピックスRSSから拾う。
// 追加指定（同日）: 東京ビッグサイトの開催イベント（公式の開催イベント一覧）と
// アニメ制作ニュース（アニメ！アニメ！のRSS）も種に加える。食べ物の話題
// （渋谷・新橋・神田・神保町エリアのグルメ・スイーツ・期間限定）は Google
// ニュースのRSS検索（公開見出しの集約）から、エリア名と食の語で選んで拾う。
// WebUIテロップの
// 埋め草も、この取得役の news サブコマンドが書く見出しファイルを使う。
// 絶対の除外指定（同日）: スポーツ関連は載せない。スポーツ分野のフィードは
// 使わず、総合トピックス・本・イベント・アニメのいずれでも、題名の語による
// 機械的除外（seed_sports_ok）を選別の共通段に置く。
// すべて公開情報のみで、閉域（closed）の情報は一切含めない。取得は1日1回・
// 数リクエストだけの軽い取得に留め、取得できない日は種なしでよい（失敗で
// 止めない。shiori-worker 側は日付の合うシードだけを使うため、古い種が
// 混ざることはない）。
//
// 出力は日付つきJSON（MAGI_SHIORI_SEED_FILE）:
//   {"date":"YYYY-MM-DD","generated_at":"...","items":[
//      {"kind":"new_book","title":"題名","author":"著者","note":"出版社刊","source":"版元ドットコム"},
//      {"kind":"article","title":"記事題名","author":"","note":"連載名","source":"好書好日"},
//      {"kind":"news","title":"見出し","author":"","note":"主要","source":"Yahoo!ニュース"},
//      {"kind":"event","title":"イベント名","author":"","note":"12/16〜12/17","source":"東京ビッグサイト"},
//      {"kind":"anime","title":"見出し","author":"","note":"","source":"アニメ！アニメ！"}]}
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
//   shiori-morning-seed.php news    Yahoo!ニュース見出しだけを取り直し、テロップ用の
//                                   見出しファイル（MAGI_NEWS_HEADLINES_FILE）を書く。
//                                   取得役（seed_fetch_yahoo）は朝シードと共有し、こちらは
//                                   鮮度のため30分ごとに回す。朝シードには触れない。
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
const SEED_BIGSIGHT_EVENTS = 'https://www.bigsight.jp/visitor/event/';
const SEED_ANIME_RSS = 'https://animeanime.jp/rss20/index.rdf';
const SEED_FOOD_RSS = 'https://news.google.com/rss/search?q=%28%E6%B8%8B%E8%B0%B7%20OR%20%E6%96%B0%E6%A9%8B%20OR%20%E7%A5%9E%E7%94%B0%20OR%20%E7%A5%9E%E4%BF%9D%E7%94%BA%29%20%28%E3%82%B0%E3%83%AB%E3%83%A1%20OR%20%E3%82%B9%E3%82%A4%E3%83%BC%E3%83%84%20OR%20%E6%9C%9F%E9%96%93%E9%99%90%E5%AE%9A%20OR%20%E3%82%AB%E3%83%95%E3%82%A7%20OR%20%E3%83%A9%E3%83%B3%E3%83%81%20OR%20%E3%83%95%E3%82%A7%E3%82%A2%29&hl=ja&gl=JP&ceid=JP:ja';
const SEED_FOOD_AREAS = ['神保町', '渋谷', '新橋', '神田'];
const SEED_FOOD_WORDS = ['グルメ', 'スイーツ', 'カフェ', '喫茶', 'ランチ', 'レストラン', '食堂', 'カレー', 'ラーメン', 'ケーキ', 'パフェ', 'プリン', 'アイス', 'チョコ', 'メニュー', 'ベーカリー', '居酒屋', 'ダイニング', 'フード', '美味しい', '味覚', '特産', 'パン屋'];
const SEED_FOOD_WEAK_WORDS = ['フェア', '催事', '期間限定'];
const SEED_FOOD_TECH_WORDS = ['Apple', 'iPhone', 'スマホ', '家電', 'パソコン', 'Watch', 'セール'];
// スポーツ関連の語（Mori絶対除外指定）。分野フィードは使わず、題名にこれらの
// 語を含むものは媒体を問わず選ばない（機械的な線引き。編集判断はしない）。
const SEED_SPORTS_WORDS = ['野球', 'サッカー', 'ゴルフ', 'テニス', 'ラグビー', '相撲', '競馬', '競輪', '競艇', 'ボクシング', '格闘技', 'オリンピック', '五輪', 'パラリンピック', 'ワールドカップ', 'Jリーグ', '甲子園', '駅伝', 'プロ野球', '大谷翔平', 'バスケットボール', 'バレーボール', 'フィギュアスケート', '卓球', 'バドミントン', '柔道', 'マラソン', '日本代表', 'メダリスト', 'スポーツ', '阪神', 'タイガース', 'ジャイアンツ', 'カープ', 'ドラゴンズ', 'スワローズ', 'ベイスターズ', 'ホークス', 'ファイターズ', 'マリーンズ', 'ライオンズ', 'イーグルス', 'バファローズ', 'アントラーズ', 'エスパルス', 'グランパス', 'ヴィッセル', 'サンフレッチェ', 'コンサドーレ', 'ガンバ', 'セレッソ', 'フロンターレ', 'マリノス', 'ベルマーレ', 'アルビレックス', 'ジュビロ', '本塁打', 'ホームラン', '投手', '完投', 'サヨナラ', '満塁', '盗塁', '三振', '防御率', '先発登板', '打点', '安打', '得点王', '決勝', '準決勝', '優勝'];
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

function news_path(): string
{
    $env = getenv('NEWS_HEADLINES_FILE');
    if (is_string($env) && $env !== '' && !is_link($env)) {
        return $env;
    }
    return MAGI_NEWS_HEADLINES_FILE;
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
        $desc = isset($it->description) ? seed_clean_text(strip_tags((string) $it->description)) : '';
        $items[] = [
            'title' => seed_clean_text((string) $it->title),
            'link' => trim((string) $it->link),
            'description' => mb_substr($desc, 0, 240),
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
        if (!seed_sports_ok($title)) {
            continue; // スポーツ題材の本は選ばない（絶対除外）
        }
        $detail = '';
        if (preg_match('/書店発売日\s*(\d{4})年(\d{1,2})月(\d{1,2})日/u', $it['description'] ?? '', $dm)) {
            $detail = ((int) $dm[2]) . '月' . ((int) $dm[3]) . '日発売';
        }
        if ($publisher !== '') {
            $detail .= ($detail !== '' ? '、' : '') . $publisher . '刊';
        }
        if (mb_strpos($it['description'] ?? '', '重版') !== false) {
            $detail .= '。重版出来予定';
        }
        $out[] = [
            'kind' => 'new_book',
            'title' => mb_substr($title, 0, 80),
            'author' => mb_substr($author, 0, 30),
            'note' => $publisher !== '' ? mb_substr($publisher, 0, 20) . '刊' : '',
            'source' => '版元ドットコム',
            'detail' => mb_substr($detail, 0, 70),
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
        if (!seed_sports_ok($title)) {
            continue; // スポーツ題材の記事は選ばない（絶対除外）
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
            'detail' => $note !== '' ? mb_substr('好書好日の連載「' . $note . '」の一編', 0, 70) : '',
        ];
        if (count($out) >= $want) {
            break;
        }
    }
    return $out;
}

function seed_sports_ok(string $title): bool
{
    foreach (SEED_SPORTS_WORDS as $w) {
        if (mb_strpos($title, $w) !== false) {
            return false;
        }
    }
    return true;
}

function seed_news_ok(string $title): bool
{
    foreach (SEED_NEWS_NG_WORDS as $w) {
        if (mb_strpos($title, $w) !== false) {
            return false;
        }
    }
    return seed_sports_ok($title);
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
                'detail' => '',
            ];
            if (count($out) >= $want) {
                break;
            }
        }
    }
    return $out;
}

// 東京ビッグサイト公式の開催イベント一覧から、イベント名と会期だけを拾う。
// 会期は「12/16〜12/17」の短い形に整える。本文・説明文は取らない。
// 休館の案内はイベントではないので除き、スポーツ関連も絶対除外に従う。
function seed_fetch_bigsight(int $want): array
{
    $html = seed_http_get(SEED_BIGSIGHT_EVENTS);
    if ($html === null) {
        return [];
    }
    $out = [];
    $blocks = preg_split('/<article class="lyt-event-01">/', $html) ?: [];
    foreach ($blocks as $b) {
        if (!preg_match('/<h3 class="hdg-01"><a [^>]*>(.*?)<\/a><\/h3>/s', $b, $m)) {
            continue;
        }
        $title = seed_clean_text(strip_tags(preg_replace('/<svg\b[^>]*>.*?<\/svg>/s', '', $m[1]) ?? $m[1]));
        if ($title === '' || mb_strlen($title) < 3) {
            continue;
        }
        if (mb_strpos($title, '休館') !== false || !seed_sports_ok($title)) {
            continue;
        }
        $note = '';
        if (preg_match('/開催期間<\/dt>\s*<dd>(\d{4})年(\d{1,2})月(\d{1,2})日[^<]*?[〜～~](?:(\d{4})年)?(\d{1,2})月(\d{1,2})日/s', $b, $dm)) {
            $note = ((int) $dm[2]) . '/' . ((int) $dm[3]);
            if ($dm[5] !== '' && ($dm[2] !== $dm[5] || $dm[3] !== $dm[6])) {
                $note .= '〜' . ((int) $dm[5]) . '/' . ((int) $dm[6]);
            }
        } elseif (preg_match('/開催期間<\/dt>\s*<dd>(\d{4})年(\d{1,2})月(\d{1,2})日/s', $b, $dm)) {
            $note = ((int) $dm[2]) . '/' . ((int) $dm[3]);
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
            'kind' => 'event',
            'title' => mb_substr($title, 0, 60),
            'author' => '',
            'note' => $note,
            'source' => '東京ビッグサイト',
            'detail' => '東京ビッグサイトで' . ($note !== '' ? $note . 'に開催される展示会・イベント' : '開催される展示会・イベント'),
        ];
        if (count($out) >= $want) {
            break;
        }
    }
    return $out;
}

// アニメ！アニメ！のRSSから、制作・放送まわりの見出しだけを拾う（本文は取らない）。
// 訃報・事件とスポーツは seed_news_ok で機械的に除く。
function seed_fetch_anime(int $want): array
{
    $xml = seed_http_get(SEED_ANIME_RSS);
    if ($xml === null) {
        return [];
    }
    $pool = [];
    $descOf = [];
    foreach (seed_parse_rss_items($xml) as $it) {
        $title = $it['title'];
        if ($title === '' || !seed_news_ok($title)) {
            continue;
        }
        $pool[] = $title;
        $descOf[$title] = $it['description'] ?? '';
    }
    // 制作・放送まわりの語を含む見出しを先に選び、足りなければ新着順で補う。
    $prodWords = ['アニメ化', '制作決定', '放送開始', '放送決定', '映画化', '劇場版', '続編', '新作', 'TVアニメ', '公開決定', '第2期', '第3期', '第4期', 'キャスト', 'ビジュアル'];
    $picked = [];
    foreach ($pool as $title) {
        foreach ($prodWords as $w) {
            if (mb_strpos($title, $w) !== false) {
                $picked[] = $title;
                break;
            }
        }
        if (count($picked) >= $want) {
            break;
        }
    }
    foreach ($pool as $title) {
        if (count($picked) >= $want) {
            break;
        }
        if (!in_array($title, $picked, true)) {
            $picked[] = $title;
        }
    }
    $out = [];
    foreach ($picked as $title) {
        $detail = trim((string) ($descOf[$title] ?? ''));
        if (mb_strlen($detail) < 12 || $detail === $title) {
            $detail = '';
        }
        $out[] = [
            'kind' => 'anime',
            'title' => mb_substr($title, 0, 80),
            'author' => '',
            'note' => '',
            'source' => 'アニメ！アニメ！',
            'detail' => mb_substr($detail, 0, 90),
        ];
    }
    return $out;
}

// 食べ物の話題: Google ニュースのRSS検索（エリア×食の語）から見出しだけを
// 拾う。本文は取らない。エリア名が題名にあり、食の語を含むものだけを選ぶ
// （フェア等の弱い語は、家電等の語と一緒の時は外す）。スポーツ・訃報等は
// seed_news_ok で共通に除く。
function seed_fetch_food(int $want): array
{
    $xml = seed_http_get(SEED_FOOD_RSS);
    if ($xml === null) {
        return [];
    }
    $prev = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml);
    libxml_use_internal_errors($prev);
    if ($doc === false || !isset($doc->channel->item)) {
        return [];
    }
    $pool = [];
    foreach ($doc->channel->item as $it) {
        $title = seed_clean_text((string) $it->title);
        $source = isset($it->source) ? seed_clean_text((string) $it->source) : '';
        // Google ニュースの題名末尾「 - 媒体名」を落とす（媒体名は source にある）。
        if ($source !== '' && str_ends_with($title, ' - ' . $source)) {
            $title = trim(substr($title, 0, -strlen(' - ' . $source)));
        }
        if ($title === '' || !seed_news_ok($title)) {
            continue;
        }
        $area = '';
        foreach (SEED_FOOD_AREAS as $a) {
            if (mb_strpos($title, $a) !== false) {
                $area = $a;
                break;
            }
        }
        if ($area === '') {
            continue;
        }
        $food = false;
        foreach (SEED_FOOD_WORDS as $w) {
            if (mb_strpos($title, $w) !== false) {
                $food = true;
                break;
            }
        }
        if (!$food) {
            $weak = false;
            foreach (SEED_FOOD_WEAK_WORDS as $w) {
                if (mb_strpos($title, $w) !== false) {
                    $weak = true;
                    break;
                }
            }
            $tech = false;
            foreach (SEED_FOOD_TECH_WORDS as $w) {
                if (mb_strpos($title, $w) !== false) {
                    $tech = true;
                    break;
                }
            }
            $food = $weak && !$tech;
        }
        if (!$food) {
            continue;
        }
        $desc = isset($it->description) ? seed_clean_text(strip_tags((string) $it->description)) : '';
        if (mb_strlen($desc) < 12 || mb_strpos($desc, mb_substr($title, 0, 12)) === 0) {
            $desc = '';
        }
        $pool[] = ['title' => $title, 'area' => $area, 'source' => $source, 'desc' => mb_substr($desc, 0, 200)];
    }
    // 期間限定・開催などの今の話題を先に選び、足りなければ新着順で補う。
    $hotWords = ['期間限定', 'フェア', '催事', 'オープン', '開催', '登場', 'コラボ', 'ポップアップ', 'ニューオープン'];
    $picked = [];
    foreach ($pool as $row) {
        foreach ($hotWords as $w) {
            if (mb_strpos($row['title'], $w) !== false) {
                $picked[] = $row;
                break;
            }
        }
        if (count($picked) >= $want) {
            break;
        }
    }
    foreach ($pool as $row) {
        if (count($picked) >= $want) {
            break;
        }
        if (!in_array($row, $picked, true)) {
            $picked[] = $row;
        }
    }
    $out = [];
    foreach ($picked as $row) {
        $out[] = [
            'kind' => 'food',
            'title' => mb_substr($row['title'], 0, 80),
            'author' => '',
            'note' => $row['area'],
            'source' => $row['source'] !== '' ? mb_substr($row['source'], 0, 20) : 'グルメニュース',
            'detail' => mb_substr((string) ($row['desc'] ?? ''), 0, 80),
        ];
    }
    return $out;
}

function slow_path(): string
{
    $env = getenv('TOPIC_CACHE_FILE');
    if (is_string($env) && $env !== '' && !is_link($env)) {
        return $env;
    }
    return MAGI_TOPIC_CACHE_FILE;
}

// 変化の遅い話題（ビッグサイトのイベント、アニメ見出し）は取得を共有し、
// 6時間はキャッシュを使う（朝シードとテロップ用取得の両方がここを通るため、
// 外部への取得は最大でも数時間に1回になる）。取得に失敗した時は、古い
// キャッシュがあればそれを使う。
function seed_fetch_slow_topics(): array
{
    $path = slow_path();
    $cache = null;
    if (!is_link($path) && is_file($path)) {
        $raw = @file_get_contents($path);
        $j = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($j) && isset($j['fetched_at'])) {
            $cache = $j;
            if (time() - (int) $j['fetched_at'] < 21600) {
                return [
                    'events' => is_array($j['events'] ?? null) ? $j['events'] : [],
                    'anime' => is_array($j['anime'] ?? null) ? $j['anime'] : [],
                    'food' => is_array($j['food'] ?? null) ? $j['food'] : [],
                ];
            }
        }
    }
    $events = seed_fetch_bigsight(3);
    $anime = seed_fetch_anime(4);
    $food = seed_fetch_food(4);
    if ($events === [] && $anime === [] && $food === [] && $cache !== null) {
        return [
            'events' => is_array($cache['events'] ?? null) ? $cache['events'] : [],
            'anime' => is_array($cache['anime'] ?? null) ? $cache['anime'] : [],
            'food' => is_array($cache['food'] ?? null) ? $cache['food'] : [],
        ];
    }
    $data = ['fetched_at' => time(), 'events' => $events, 'anime' => $anime, 'food' => $food];
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($json)) {
        $tmp = $path . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $json . "\n") !== false && @rename($tmp, $path)) {
            @chmod($path, 0644);
        } else {
            @unlink($tmp);
        }
    }
    return ['events' => $events, 'anime' => $anime, 'food' => $food];
}

function seed_cmd_fetch(): int
{
    $books = array_merge(seed_fetch_hanmoto(2), seed_fetch_kojitsu(1));
    $slow = seed_fetch_slow_topics();
    $events = array_slice($slow['events'], 0, 1);
    $anime = array_slice($slow['anime'], 0, 1);
    $food = array_slice($slow['food'], 0, 1);
    $news = seed_fetch_yahoo(1);
    $items = array_merge($books, $events, $anime, $food, $news);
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
    echo json_encode(['ok' => true, 'seeded' => true, 'date' => $data['date'], 'books' => count($books), 'events' => count($events), 'anime' => count($anime), 'food' => count($food), 'news' => count($news)], JSON_UNESCAPED_UNICODE) . "\n";
    return 0;
}

// テロップ用の見出しファイルを更新する。取得できない時は旧ファイルを残し、
// テロップ側は generated_at の鮮度で使うかどうかを判断する。
function seed_cmd_news(): int
{
    $news = seed_fetch_yahoo(6);
    $slow = seed_fetch_slow_topics();
    $items = array_merge($news, array_slice($slow['events'], 0, 2), array_slice($slow['anime'], 0, 2), array_slice($slow['food'], 0, 2));
    if ($items === []) {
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
        fwrite(STDERR, "news stage=encode failed\n");
        return 1;
    }
    $path = news_path();
    $tmp = $path . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $json . "\n") === false || !@rename($tmp, $path)) {
        @unlink($tmp);
        fwrite(STDERR, "news stage=write failed\n");
        return 1;
    }
    @chmod($path, 0644);
    echo json_encode(['ok' => true, 'seeded' => true, 'date' => $data['date'], 'news' => count($news), 'items' => count($items)], JSON_UNESCAPED_UNICODE) . "\n";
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
    'news' => seed_cmd_news(),
    'show' => seed_cmd_show(),
    default => (static function (): int {
        fwrite(STDERR, "usage: shiori-morning-seed.php [fetch|news|show]\n");
        return 2;
    })(),
});
