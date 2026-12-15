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
// 季節枠（追加指定、同日）: 旬の食べ物・年中行事・季節のイベントを、静的な
// 対応表（SEED_SEASON_EVENTS / SEED_SEASON_FOODS）から日付で選んで1枠だけ
// 加える。該当する時期（行事の数日前〜当日、旬の盛り）にだけ入り、ウェブ
// 取得はしない。朝シードでは季節枠がある日に時事1件を譲り（全体7件・本が
// 主を維持）、テロップ見出しにも同じ枠が入る。
// コンビニスイーツ（追加指定、同日）: 食の話題の材料に、コンビニスイーツの
// 新作（季節限定を優先）を Google ニュースのRSS検索から加える。栞の設定
// （コンビニスイーツ、とりわけ季節限定物に目がない）と季節枠の相性のため、
// 限定の語を含む品を食の材料の先頭に置く。
// ネタ被りの回避（Mori の注文、2026-12-15）: 朝シードで採用した項目
// （題名）を14日間記録し（shiori-seed-history.json）、その間は同じ項目を
// 再採用しない。本・イベント・アニメ・食・時事・季節の各枠すべてに適用
// する。プールが痩せる場合は、同じネタの再利用で埋めず、枠を空ける方を
// 優先する。記録と除外は朝シード（fetch）の責務とし、テロップ用の news
// は従来どおり（記録しない・除外しない）。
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
//      {"kind":"anime","title":"見出し","author":"","note":"","source":"アニメ！アニメ！"},
//      {"kind":"season","title":"もうすぐ冬至","author":"","note":"12月21日","source":"季節"}]}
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
//   shiori-morning-seed.php season [YYYY-MM-DD]
//                                   季節枠の選択だけを確認する（検証用）。
//
// 環境変数（テスト用）: SHIORI_SEED_FILE で保存先パスを、
// SHIORI_SEED_HISTORY_FILE でネタ被り回避の記録の保存先を差し替える。
declare(strict_types=1);

require_once dirname(__DIR__) . '/paths.php';

const SEED_HISTORY_DAYS = 14;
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
const SEED_CONV_RSS = 'https://news.google.com/rss/search?q=%E3%82%B3%E3%83%B3%E3%83%93%E3%83%8B%E3%82%B9%E3%82%A4%E3%83%BC%E3%83%84%20%28%E6%96%B0%E4%BD%9C%20OR%20%E6%96%B0%E5%95%86%E5%93%81%20OR%20%E6%9C%9F%E9%96%93%E9%99%90%E5%AE%9A%20OR%20%E9%99%90%E5%AE%9A%29&hl=ja&gl=JP&ceid=JP:ja';
// コンビニ名（題名に含まれる表記 => 種の注記に使う短い名）。
const SEED_CONV_STORES = ['セブンイレブン' => 'セブン', 'セブン' => 'セブン', 'ローソン' => 'ローソン', 'ファミリーマート' => 'ファミマ', 'ファミマ' => 'ファミマ', 'ミニストップ' => 'ミニストップ'];
const SEED_CONV_WORDS = ['スイーツ', 'ケーキ', 'プリン', 'パフェ', 'アイス', 'シュークリーム', 'どら焼き', 'ワッフル', 'モンブラン', 'ティラミス', 'チョコ', 'タルト', 'ムース', 'ゼリー', '大福', 'ロールケーキ', 'エクレア', 'カスタード', 'ソフトクリーム', 'デザート', 'クレープ', 'バウムクーヘン', 'カヌレ', 'マカロン'];
// 季節の年中行事（静的な対応表）。main=本日、from/to=話題にしてよい期間
// （行事の数日前〜当日を基本に、行事の性質で後ろにも幅を持つ）。detail は
// 尋ねられた時用の短い控え。スポーツ行事は入れない（絶対除外）。
const SEED_SEASON_EVENTS = [
    ['name' => 'お正月', 'main' => '01-01', 'from' => '01-01', 'to' => '01-03', 'detail' => '新しい年の始まり。神社へ初詣に行く頃で、お雑煮やおせちの季節です。'],
    ['name' => '七草粥', 'main' => '01-07', 'from' => '01-05', 'to' => '01-07', 'detail' => '1月7日は七草粥の日。お正月で疲れた胃を休める、春の七草のお粥です。'],
    ['name' => '鏡開き', 'main' => '01-11', 'from' => '01-09', 'to' => '01-11', 'detail' => 'お正月の鏡餅を割って、お汁粉やお雑煮で食べる日です。'],
    ['name' => '節分', 'main' => '02-03', 'from' => '01-31', 'to' => '02-03', 'detail' => '立春の前日。豆まきをして、恵方巻を食べる日です。'],
    ['name' => 'バレンタイン', 'main' => '02-14', 'from' => '02-10', 'to' => '02-14', 'detail' => 'チョコレートを贈る日。お店に限定チョコが並ぶ頃です。'],
    ['name' => 'ひな祭り', 'main' => '03-03', 'from' => '02-27', 'to' => '03-03', 'detail' => '桃の節句。ひなあられやちらし寿司で祝う、女の子の日です。'],
    ['name' => 'ホワイトデー', 'main' => '03-14', 'from' => '03-11', 'to' => '03-14', 'detail' => 'バレンタインのお返しの日。マシュマロやクッキーが定番です。'],
    ['name' => 'お花見', 'main' => '03-27', 'from' => '03-20', 'to' => '04-05', 'detail' => '桜の咲く頃。満開の桜の下でお花見をする季節です。'],
    ['name' => '端午の節句', 'main' => '05-05', 'from' => '05-01', 'to' => '05-05', 'detail' => 'こどもの日。柏餅やちまきを食べて、菖蒲湯に入る日です。'],
    ['name' => '七夕', 'main' => '07-07', 'from' => '07-03', 'to' => '07-07', 'detail' => '笹に短冊を吊るす星祭り。そうめんを食べる習慣もあります。'],
    ['name' => '土用', 'main' => '07-25', 'from' => '07-18', 'to' => '08-06', 'detail' => '夏の土用の時期。うなぎを食べて暑さを乗り切る習慣があります。'],
    ['name' => '夏祭り・花火', 'main' => '08-01', 'from' => '07-20', 'to' => '08-25', 'detail' => '各地で夏祭りや花火大会がある頃。屋台の食べ物も楽しみです。'],
    ['name' => 'お盆', 'main' => '08-13', 'from' => '08-10', 'to' => '08-16', 'detail' => 'ご先祖さまを迎えるお盆の頃。帰省やお墓参りの季節です。'],
    ['name' => 'お月見', 'main' => '09-25', 'from' => '09-20', 'to' => '09-30', 'detail' => '十五夜のお月見の頃。月見団子や里芋をお供えします。'],
    ['name' => 'ハロウィン', 'main' => '10-31', 'from' => '10-26', 'to' => '10-31', 'detail' => 'かぼちゃのお菓子が並ぶ頃。仮装のイベントもあります。'],
    ['name' => '七五三', 'main' => '11-15', 'from' => '11-11', 'to' => '11-15', 'detail' => '子どもの成長を祝う日。千歳飴を手にした晴れ着姿が見られる頃です。'],
    ['name' => '紅葉', 'main' => '11-20', 'from' => '11-10', 'to' => '12-05', 'detail' => '山や庭園の紅葉が見頃の頃。秋が深まっていきます。'],
    ['name' => '冬至', 'main' => '12-21', 'from' => '12-16', 'to' => '12-22', 'detail' => '一年でいちばん夜が長い日。ゆず湯に入って、かぼちゃを食べます。'],
    ['name' => 'クリスマス', 'main' => '12-25', 'from' => '12-10', 'to' => '12-25', 'detail' => '街がイルミネーションで明るくなる頃。ケーキやチキンの季節です。'],
    ['name' => '大晦日', 'main' => '12-31', 'from' => '12-27', 'to' => '12-31', 'detail' => '一年の終わりの日。年越しそばを食べて、除夜の鐘を聞く頃です。'],
];
// 旬の食べ物（静的な対応表）。from/to=旬の期間（盛りを中心に置く）。
const SEED_SEASON_FOODS = [
    ['name' => '金柑', 'from' => '01-05', 'to' => '02-20', 'detail' => '皮ごと食べる小さな柑橘。のどの薬にもなる冬の実です。'],
    ['name' => '菜の花', 'from' => '02-01', 'to' => '03-20', 'detail' => '春を告げるほろ苦い青菜。おひたしや辛子和えが定番です。'],
    ['name' => 'あさり', 'from' => '03-01', 'to' => '05-15', 'detail' => '春はあさりの季節。潮干狩りや酒蒸しが楽しみです。'],
    ['name' => 'たけのこ', 'from' => '03-15', 'to' => '04-30', 'detail' => '春の山の味。掘りたては香りがよく、煮物やご飯にします。'],
    ['name' => '新茶', 'from' => '04-25', 'to' => '05-31', 'detail' => '八十八夜の頃の新茶。香りがよく、色も鮮やかです。'],
    ['name' => '初鰹', 'from' => '05-01', 'to' => '06-15', 'detail' => '「目に青葉、山ほととぎす、初鰹」。初夏の味です。'],
    ['name' => 'さくらんぼ', 'from' => '06-05', 'to' => '07-10', 'detail' => '初夏の短い旬。艶のある赤い実は、宝石みたいです。'],
    ['name' => 'とうもろこし', 'from' => '06-20', 'to' => '08-20', 'detail' => '茹でたての甘さが一番。夏の畑の味です。'],
    ['name' => '桃', 'from' => '07-01', 'to' => '08-15', 'detail' => '香りのよい夏の果物。冷やしてそのままが一番です。'],
    ['name' => 'すいか', 'from' => '07-10', 'to' => '08-20', 'detail' => '夏の風物詩。塩を少し振ると甘さが引き立ちます。'],
    ['name' => 'ぶどう', 'from' => '08-15', 'to' => '09-30', 'detail' => '秋の始めの果物。巨峰やシャインマスカットが出回る頃です。'],
    ['name' => '梨', 'from' => '08-20', 'to' => '10-05', 'detail' => 'みずみずしくて、歯ざわりのよい秋の果物です。'],
    ['name' => 'さんま', 'from' => '09-01', 'to' => '10-20', 'detail' => '秋の味覚の代表。塩焼きに大根おろしとすだちが定番です。'],
    ['name' => '栗', 'from' => '09-15', 'to' => '10-31', 'detail' => '栗ご飯や渋皮煮に。ほくほくした秋の甘さです。'],
    ['name' => '新米', 'from' => '09-20', 'to' => '11-15', 'detail' => '炊きたての香りと艶が違う、秋の実りです。'],
    ['name' => 'さつまいも', 'from' => '09-20', 'to' => '11-30', 'detail' => '焼き芋が美味しい季節。ほくほく甘い秋の味です。'],
    ['name' => '柿', 'from' => '10-15', 'to' => '11-30', 'detail' => '栄養のある秋の実。熟すと甘く、干し柿にもします。'],
    ['name' => 'りんご', 'from' => '10-20', 'to' => '12-25', 'detail' => '蜜の入った冬のりんご。そのままでも、焼いても美味しいです。'],
    ['name' => '牡蠣', 'from' => '11-01', 'to' => '02-28', 'detail' => '「海のミルク」。鍋やフライで美味しい冬の味覚です。'],
    ['name' => 'みかん', 'from' => '11-15', 'to' => '02-10', 'detail' => '冬の炬燵の定番。手でむけて食べる、甘酸っぱい冬の味です。'],
    ['name' => 'ゆず', 'from' => '11-20', 'to' => '01-10', 'detail' => '香りのよい冬の柑橘。冬至のゆず湯や、料理の香りづけに。'],
    ['name' => 'いちご', 'from' => '12-15', 'to' => '03-31', 'detail' => '冬から春が旬。甘酸っぱくて、ケーキや大福の主役です。'],
];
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

// ネタ被り回避の記録（採用した項目の履歴）の保存先。シードファイルと
// 同じディレクトリに置く。テスト用に環境変数で差し替え可。
function seed_history_path(): string
{
    $env = getenv('SHIORI_SEED_HISTORY_FILE');
    if (is_string($env) && $env !== '' && !is_link($env)) {
        return $env;
    }
    return dirname(seed_path()) . '/shiori-seed-history.json';
}

// 項目の照合キー。季節枠は題名が日ごとに変わる（「もうすぐ○○」等）ため
// 素の名前で照合し、それ以外は題名そのもので照合する。
function seed_item_key(array $item): string
{
    if (($item['kind'] ?? '') === 'season' && isset($item['name']) && (string) $item['name'] !== '') {
        return 'season:' . (string) $item['name'];
    }
    return 'title:' . (string) ($item['title'] ?? '');
}

// 履歴を読む。$today（Y-m-d）から見て SEED_HISTORY_DAYS 日以内（当日を
// 含む）のエントリだけを返す。読めない・壊れている場合は空。
function seed_history_load(string $today): array
{
    $path = seed_history_path();
    if (is_link($path) || !is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j) || !is_array($j['entries'] ?? null)) {
        return [];
    }
    $tz = new DateTimeZone('Asia/Tokyo');
    $ref = DateTime::createFromFormat('!Y-m-d', $today, $tz);
    if ($ref === false) {
        return [];
    }
    $out = [];
    foreach ($j['entries'] as $e) {
        if (!is_array($e) || !isset($e['date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $e['date'])) {
            continue;
        }
        $d = DateTime::createFromFormat('!Y-m-d', (string) $e['date'], $tz);
        if ($d === false) {
            continue;
        }
        $age = intdiv($ref->getTimestamp() - $d->getTimestamp(), 86400);
        if ($age < 0 || $age > SEED_HISTORY_DAYS) {
            continue;
        }
        $out[] = $e;
    }
    return $out;
}

// 履歴から、除外すべき照合キーの集合と、季節枠の除外名の集合を作る。
function seed_history_blocked(array $entries): array
{
    $keys = [];
    $seasonNames = [];
    foreach ($entries as $e) {
        $k = (string) ($e['key'] ?? '');
        if ($k === '') {
            continue;
        }
        $keys[$k] = true;
        if (str_starts_with($k, 'season:')) {
            $seasonNames[] = substr($k, 7);
        }
    }
    return ['keys' => $keys, 'season_names' => $seasonNames];
}

// 候補の並びから、履歴にある項目を落とす（順序は保つ）。
function seed_filter_fresh(array $items, array $blockedKeys): array
{
    $out = [];
    foreach ($items as $it) {
        if (!is_array($it) || !isset($it['title'])) {
            continue;
        }
        if (isset($blockedKeys[seed_item_key($it)])) {
            continue;
        }
        $out[] = $it;
    }
    return $out;
}

// 採用した項目を履歴へ記録する（古いエントリは窓の外に出た時点で落とす）。
// 失敗してもシード生成自体は失敗にしない（STDERR に残すだけ）。
function seed_history_record(array $items, string $today): bool
{
    try {
        $entries = seed_history_load($today);
        $seen = [];
        foreach ($entries as $e) {
            $seen[(string) ($e['key'] ?? '') . '|' . (string) ($e['date'] ?? '')] = true;
        }
        foreach ($items as $it) {
            $key = seed_item_key($it);
            $sig = $key . '|' . $today;
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = true;
            $entries[] = [
                'date' => $today,
                'kind' => (string) ($it['kind'] ?? ''),
                'title' => (string) ($it['title'] ?? ''),
                'key' => $key,
            ];
        }
        usort($entries, static function (array $a, array $b): int {
            return strcmp((string) ($a['date'] ?? ''), (string) ($b['date'] ?? ''));
        });
        $json = json_encode(['entries' => $entries], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            return false;
        }
        $path = seed_history_path();
        $tmp = $path . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $json . "\n") === false || !@rename($tmp, $path)) {
            @unlink($tmp);
            fwrite(STDERR, "seed history stage=write failed\n");
            return false;
        }
        @chmod($path, 0644);
        return true;
    } catch (Throwable $e) {
        fwrite(STDERR, 'seed history class=' . get_class($e) . "\n");
        return false;
    }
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

// 'MM-DD' を、うるう年を無視した通年（365日）の通算日にする。
function seed_md_day(string $md): int
{
    static $cum = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $m = (int) substr($md, 0, 2);
    $d = (int) substr($md, 3, 2);
    return $cum[max(0, min(11, $m - 1))] + $d;
}

// 期間内かどうか（年末をまたぐ期間も扱う）。
function seed_md_in(string $md, string $from, string $to): bool
{
    $t = seed_md_day($md);
    $f = seed_md_day($from);
    $e = seed_md_day($to);
    if ($f <= $e) {
        return $t >= $f && $t <= $e;
    }
    return $t >= $f || $t <= $e;
}

// 通年での円環距離（0〜182）。
function seed_md_circular_diff(int $a, int $b): int
{
    $d = abs($a - $b) % 365;
    return $d > 182 ? 365 - $d : $d;
}

// 季節枠: その日（'YYYY-MM-DD'）に合う季節の話題を1件だけ選ぶ。行事を優先し
// （本日にいちばん近いものを1件）、無ければ旬の盛りにいちばん近い食べ物を
// 1件。どちらも時期の外なら null（枠は入らない）。
// $blockedNames にある行事・食材（素の名前）は、ネタ被りの回避のため
// 候補から外す。戻り値には素の名前 'name' を含む（呼び出し側で記録に使い、
// シードファイルへ書く前に落とす）。
function seed_seasonal_topic(string $ymd, array $blockedNames = []): ?array
{
    $md = substr($ymd, 5);
    $today = seed_md_day($md);
    $best = null;
    $bestAbs = PHP_INT_MAX;
    $bestOff = 0;
    foreach (SEED_SEASON_EVENTS as $ev) {
        if (in_array((string) $ev['name'], $blockedNames, true)) {
            continue;
        }
        if (!seed_md_in($md, $ev['from'], $ev['to'])) {
            continue;
        }
        $off = (seed_md_day($ev['main']) - $today + 365) % 365;
        if ($off > 182) {
            $off -= 365;
        }
        if (abs($off) < $bestAbs) {
            $best = $ev;
            $bestAbs = abs($off);
            $bestOff = $off;
        }
    }
    if ($best !== null) {
        $name = (string) $best['name'];
        $title = $bestOff === 0 ? '今日は' . $name : ($bestOff > 0 ? 'もうすぐ' . $name : $name . 'の頃');
        $note = ((int) substr((string) $best['main'], 0, 2)) . '月' . ((int) substr((string) $best['main'], 3, 2)) . '日';
        return [
            'kind' => 'season',
            'title' => $title,
            'author' => '',
            'note' => $note,
            'source' => '季節',
            'detail' => (string) $best['detail'],
            'name' => $name,
        ];
    }
    $best = null;
    $bestDist = PHP_INT_MAX;
    foreach (SEED_SEASON_FOODS as $fd) {
        if (in_array((string) $fd['name'], $blockedNames, true)) {
            continue;
        }
        if (!seed_md_in($md, $fd['from'], $fd['to'])) {
            continue;
        }
        $f = seed_md_day($fd['from']);
        $len = (seed_md_day($fd['to']) - $f + 365) % 365;
        $center = ($f + intdiv($len, 2)) % 365;
        $dist = seed_md_circular_diff($today, $center);
        if ($dist < $bestDist) {
            $best = $fd;
            $bestDist = $dist;
        }
    }
    if ($best !== null) {
        return [
            'kind' => 'season',
            'title' => '旬の' . (string) $best['name'],
            'author' => '',
            'note' => '旬',
            'source' => '季節',
            'detail' => (string) $best['detail'],
            'name' => (string) $best['name'],
        ];
    }
    return null;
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

// コンビニスイーツの新作: Google ニュースのRSS検索（コンビニスイーツ×新作・
// 限定）から見出しだけを拾う。本文は取らない。コンビニ名（またはコンビニの
// 語）とスイーツの語を含むものだけを選び、季節限定・期間限定の品を先に置く
// （栞の設定「季節限定物に目がない」と季節枠との相性のため）。種の形は食の
// 話題と同じ kind=food で、注記には店の短い名（無ければ「コンビニ」）を入れる。
function seed_fetch_convsweets(int $want): array
{
    $xml = seed_http_get(SEED_CONV_RSS);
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
        if ($source !== '' && str_ends_with($title, ' - ' . $source)) {
            $title = trim(substr($title, 0, -strlen(' - ' . $source)));
        }
        if ($title === '' || !seed_news_ok($title)) {
            continue;
        }
        $store = '';
        foreach (SEED_CONV_STORES as $mark => $short) {
            if (mb_strpos($title, $mark) !== false) {
                $store = $short;
                break;
            }
        }
        if ($store === '' && mb_strpos($title, 'コンビニ') === false) {
            continue;
        }
        $sweet = false;
        foreach (SEED_CONV_WORDS as $w) {
            if (mb_strpos($title, $w) !== false) {
                $sweet = true;
                break;
            }
        }
        if (!$sweet) {
            continue;
        }
        $desc = isset($it->description) ? seed_clean_text(strip_tags((string) $it->description)) : '';
        if (mb_strlen($desc) < 12 || mb_strpos($desc, mb_substr($title, 0, 12)) === 0) {
            $desc = '';
        }
        $pool[] = [
            'kind' => 'food',
            'title' => mb_substr($title, 0, 80),
            'author' => '',
            'note' => $store !== '' ? $store : 'コンビニ',
            'source' => $source !== '' ? mb_substr($source, 0, 20) : 'コンビニスイーツ',
            'detail' => mb_substr($desc, 0, 80),
        ];
    }
    // 限定の品を最優先、次に新作・発売の新しい話題、最後に残り。
    $limited = [];
    $fresh = [];
    $rest = [];
    foreach ($pool as $row) {
        if (mb_strpos($row['title'], '限定') !== false) {
            $limited[] = $row;
        } elseif (preg_match('/新作|新商品|発売|登場|新発売/u', $row['title'])) {
            $fresh[] = $row;
        } else {
            $rest[] = $row;
        }
    }
    return array_slice(array_merge($limited, $fresh, $rest), 0, $want);
}

function slow_path(): string
{
    $env = getenv('TOPIC_CACHE_FILE');
    if (is_string($env) && $env !== '' && !is_link($env)) {
        return $env;
    }
    return MAGI_TOPIC_CACHE_FILE;
}

// 変化の遅い話題（ビッグサイトのイベント、アニメ見出し、食の材料）は取得を
// 共有し、6時間はキャッシュを使う（朝シードとテロップ用取得の両方がここを
// 通るため、外部への取得は最大でも数時間に1回になる）。取得に失敗した時は、
// 古いキャッシュがあればそれを使う。
// 食の材料は、コンビニスイーツの限定品を先頭に、エリアの食1件、残りの
// コンビニスイーツ、残りのエリアの食の順に並べる（朝シードは先頭1件、
// テロップは先頭2件を使うため、両方の顔ぶれがテロップに届く）。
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
    $conv = seed_fetch_convsweets(3);
    $convLimited = [];
    $convRest = [];
    foreach ($conv as $c) {
        if (mb_strpos($c['title'], '限定') !== false) {
            $convLimited[] = $c;
        } else {
            $convRest[] = $c;
        }
    }
    $areaFood = seed_fetch_food(4);
    $food = array_merge($convLimited, array_slice($areaFood, 0, 1), $convRest, array_slice($areaFood, 1));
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
    $today = seed_today();
    // ネタ被りの回避: 過去14日（当日を含む）に採用した項目は再採用しない。
    // 候補は多めに取り、履歴にあるものを落としてから枠の数だけ選ぶ。
    // 落とした結果プールが痩せたら、同じネタで埋めず枠を空ける。
    $blocked = seed_history_blocked(seed_history_load($today));
    $bkeys = $blocked['keys'];
    $books = array_merge(
        array_slice(seed_filter_fresh(seed_fetch_hanmoto(6), $bkeys), 0, 2),
        array_slice(seed_filter_fresh(seed_fetch_kojitsu(3), $bkeys), 0, 1)
    );
    $slow = seed_fetch_slow_topics();
    $events = array_slice(seed_filter_fresh($slow['events'], $bkeys), 0, 1);
    $anime = array_slice(seed_filter_fresh($slow['anime'], $bkeys), 0, 1);
    $food = array_slice(seed_filter_fresh($slow['food'], $bkeys), 0, 1);
    // 季節枠がある日は、時事1件を譲る（全体7件・本が主を維持する）。
    $season = seed_seasonal_topic($today, $blocked['season_names']);
    $news = $season === null ? array_slice(seed_filter_fresh(seed_fetch_yahoo(4), $bkeys), 0, 1) : [];
    $items = array_merge($books, $events, $anime, $food, $season === null ? [] : [$season], $news);
    if ($items === []) {
        // 取得できない日は種なし（古いファイルが残っていても日付照合で使われない）。
        echo json_encode(['ok' => true, 'seeded' => false, 'date' => seed_today()], JSON_UNESCAPED_UNICODE) . "\n";
        return 0;
    }
    // 採用した項目を履歴へ記録してから、記録用の 'name' を落として書く。
    $recorded = seed_history_record($items, $today);
    foreach ($items as $i => $it) {
        unset($items[$i]['name']);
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
    echo json_encode(['ok' => true, 'seeded' => true, 'date' => $data['date'], 'books' => count($books), 'events' => count($events), 'anime' => count($anime), 'food' => count($food), 'season' => $season === null ? 0 : 1, 'news' => count($news), 'history_recorded' => $recorded], JSON_UNESCAPED_UNICODE) . "\n";
    return 0;
}

// テロップ用の見出しファイルを更新する。取得できない時は旧ファイルを残し、
// テロップ側は generated_at の鮮度で使うかどうかを判断する。
function seed_cmd_news(): int
{
    // 季節枠がある日は Yahoo 見出しを1件譲り、全体12件を維持する。
    $season = seed_seasonal_topic(seed_today());
    $news = seed_fetch_yahoo($season === null ? 6 : 5);
    $slow = seed_fetch_slow_topics();
    $items = array_merge($news, $season === null ? [] : [$season], array_slice($slow['events'], 0, 2), array_slice($slow['anime'], 0, 2), array_slice($slow['food'], 0, 2));
    // 季節枠の 'name' は記録用の素の名前なので、見出しファイルには書かない。
    foreach ($items as $i => $it) {
        unset($items[$i]['name']);
    }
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

// 季節枠の選択だけを確認する（検証用）。
function seed_cmd_season(string $ymd): int
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
        fwrite(STDERR, "season: bad date\n");
        return 2;
    }
    echo json_encode(['date' => $ymd, 'season' => seed_seasonal_topic($ymd)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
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
    'season' => seed_cmd_season((string) ($argv[2] ?? seed_today())),
    default => (static function (): int {
        fwrite(STDERR, "usage: shiori-morning-seed.php [fetch|news|show|season [YYYY-MM-DD]]\n");
        return 2;
    })(),
});
