# MAGI構造化ログ 要件定義・設計書（2026-12-13）

MAGI 3視点（ログを保存する側／議論に活用する視点／統計と分析をとる視点）で3ラウンド議論し、多数決で確定した統合設計書。タスク93〜95（第1ラウンド）、97〜99（第2ラウンド）、100〜102（第3ラウンド・最終投票）。前提は既存結論 `magi-log-structure.md`（問題ID発行必要、problem_id/discussion_id分離、SQLite WAL主保存、JSONLアーカイブ、絶対過半数）。

## 1. 設計原則（3視点合意）

1. **原文は一次データ、不変・追記型。** 回答原文・投票・決定は確定後に上書きしない。訂正・取消は追記イベントで表す。
2. **解釈は派生データ、再生成可能。** arguments（主張抽出）・要約・少数派判定は原文参照と抽出バージョン付きで物理保存し、再抽出できる。
3. **状態は最小限、経緯はイベント履歴。** 状態enumは絞り、却下・撤回等の詳細は理由付きイベントで保持する。
4. **母数の完全性。** 失敗・中断・未回答・棄権・未評価を含め全件記録する。開始時点で記録し、正常終了だけを残す生存者バイアスを防ぐ。
5. **決定と事後評価の分離。** 決定は不変。実行結果・事後評価は別レコードに追記し、後知恵で履歴を汚染しない。
6. **集計・最新状態はVIEW、原本・抽出結果・評価は物理保存。** 性能問題が出たらマテリアライズを検討する。

## 2. 多数決の結論

第2ラウンドで収束した合意（3視点一致）:
- 原文一次データ・不変・追記型、argumentsは派生データ（原文参照・抽出バージョン必須）
- 未解決論点の解決は明示イベントで確定（自動判定は候補提示まで）
- 投票開始時に有権者一覧を固定保存。棄権・未回答・失敗・無効を区別
- 失敗・中断・再試行を含む全件記録。試行（attempt）と論理リクエストを分離
- モデル・プロンプト・設定・抽出方法のバージョン保存（設定は不変スナップショット＋ハッシュで重複排除）
- 冪等性（再送で重複しない）、原子性、スキーマバージョン管理

第3ラウンド最終投票:
- A. ID形式: **整数PK＋表示ID（例 `MAGI-P-00001001`）を2対1で採用**（議論活用・統計が賛成。保存側はUUIDv7を主張し少数意見として記録）
- B. arguments抽出: **機械抽出＋香里記録を3対0で採用**（回答内の構造化部分から機械的に取る。非同期LLM抽出はMVPに入れず、原文保存を活かして将来再抽出）
- C. evaluations: **独立テーブルとしてMVPに追加し11テーブル化、3対0で採用**
- D. 保持期間: **原文・投票・決定は原則無期限、3対0で採用**（機密情報の削除規程が優先する例外あり。運用ログのみ90日）
- E. 状態enum: **最小限に絞る、3対0で採用**

## 3. 機能要件

### 3.1 保存する側
- 問題ID発行（不変・再利用禁止）、同一問題の複数議論を保持。再議論は新discussion_id、リトライは同一discussionに紐付け
- 議論開始時点の問題文・前提条件・参加視点・投票ルール・使用モデル設定のスナップショット保存
- 回答原文＋構造化部分の保存。失敗・タイムアウト・再試行も記録し、採用試行を明示
- 投票対象optionsは投票開始後に固定。変更は新投票ラウンド
- 絶対過半数を保存側でも再計算・検証。未決着結果も保存
- 冪等API、トランザクション境界の明確化、JSONL出力・復元（再取り込みで重複しない）

### 3.2 議論に活用する側
- argumentsを論点単位で管理し、主張間関係（supports/opposes/supplements/revises）を参照IDで追跡
- 未解決論点（open）の抽出と次ラウンド用コンテキスト自動生成（合意事項・未解決論点・主要反論・少数意見）
- problem_id軸で過去の決定・却下理由・前提条件の変化を検索し、新規議論へ引用
- 投票理由・少数意見・再検討条件の保存（反対・棄権・条件付き賛成では理由を原則必須）
- 指定ラウンド時点の議論状況の再構成（投入コンテキストのスナップショット保存）

### 3.3 統計と分析をとる側
- 集計単位の分離: 問題／議論／ラウンド／試行／投票／論点。ユニーク問題数を併記し、再議論を独立サンプルと数えない
- 指標定義のバージョン管理（Git管理SQL＋metric_version）。分子・分母・除外条件・集計時点を固定
- 欠損の区別: 未取得・対象外・抽出失敗・未評価を分け、ゼロ補完禁止。未評価を失敗扱いしない
- サンプル数・母数・信頼区間の併記。暫定で独立標本30件未満はランキング対象外
- 採用率・実行率・評価取得率・成功率を分離（選択バイアス対策）

## 4. 非機能要件

| 項目 | MVP目標 |
|---|---|
| 整合性 | 外部キー違反・孤立レコード0件 |
| 原子性 | 関連更新は一括確定。抽出失敗が原文保存を妨げない |
| 冪等性 | 同一リクエスト再送で重複0件 |
| 性能 | 単一回答保存 p95 50ms以内、1議論取得 p95 200ms以内（実測で調整） |
| 同時実行 | 単一ライター・複数リーダー（SQLite WAL） |
| 復旧 | RTO 30分以内、RPO 1時間以内（JSONL＋バックアップ） |
| 時刻 | UTC、ISO 8601、ミリ秒。occurred_atとrecorded_atを区別 |
| 機密性 | 認証情報・個人情報を保存対象から除外。保存前の秘匿化 |
| スキーマ | schema_version付きマイグレーション、旧ログ読み取り保証 |

SQLite設定: `journal_mode=WAL`、`synchronous=FULL`、`foreign_keys=ON`、`busy_timeout=5000`、`wal_autocheckpoint=1000`。書き込みトランザクション内でLLM・外部API呼び出しをしない。書き込みはキューで直列化。

## 5. テーブル設計（11テーブル）

既存DDL案（magi-log-structure.md）を土台に、evaluations追加と合意事項の反映（有権者スナップショット、抽出バージョン、試行管理、設定スナップショット参照）を行う。

```sql
PRAGMA journal_mode = WAL;
PRAGMA foreign_keys = ON;

CREATE TABLE problems (
  id INTEGER PRIMARY KEY,
  display_id TEXT NOT NULL UNIQUE,          -- MAGI-P-00001001
  title TEXT NOT NULL,
  question TEXT NOT NULL,
  question_hash TEXT NOT NULL,              -- 重複検出（自動統合はしない）
  category TEXT,
  status TEXT NOT NULL DEFAULT 'open',      -- open / resolved / archived
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX idx_problems_hash ON problems(question_hash);

CREATE TABLE discussions (
  id INTEGER PRIMARY KEY,
  problem_id INTEGER NOT NULL REFERENCES problems(id),
  status TEXT NOT NULL DEFAULT 'running',   -- running / converged / decided / aborted
  premises TEXT,                            -- 前提条件・制約（再議論時の差分）
  question_snapshot TEXT NOT NULL,          -- 開始時点の問題文
  vote_rule TEXT NOT NULL DEFAULT 'absolute_majority',
  config_snapshot TEXT,                     -- モデル・設定の不変スナップショット（ハッシュ併記）
  config_hash TEXT,
  started_at TEXT NOT NULL,
  finished_at TEXT,
  abort_reason TEXT
);
CREATE INDEX idx_discussions_problem ON discussions(problem_id);

CREATE TABLE perspectives (
  id INTEGER PRIMARY KEY,
  discussion_id INTEGER NOT NULL REFERENCES discussions(id),
  name TEXT NOT NULL,                       -- 視点名（問題ごとに割当）
  stance TEXT,                              -- 判断軸・譲れない条件
  is_voter INTEGER NOT NULL DEFAULT 1,      -- 投票権者か
  UNIQUE(discussion_id, name)
);

CREATE TABLE rounds (
  id INTEGER PRIMARY KEY,
  discussion_id INTEGER NOT NULL REFERENCES discussions(id),
  round_no INTEGER NOT NULL,
  kind TEXT NOT NULL DEFAULT 'debate',      -- debate / vote / final
  status TEXT NOT NULL DEFAULT 'running',   -- running / done / aborted
  context_snapshot TEXT,                    -- 実際に投入したコンテキスト
  started_at TEXT NOT NULL,
  finished_at TEXT,
  UNIQUE(discussion_id, round_no)
);

CREATE TABLE responses (
  id INTEGER PRIMARY KEY,
  round_id INTEGER NOT NULL REFERENCES rounds(id),
  perspective_id INTEGER NOT NULL REFERENCES perspectives(id),
  task_id INTEGER,                          -- 既存queue tasks.id
  attempt_no INTEGER NOT NULL DEFAULT 1,    -- 試行番号（リトライ分離）
  status TEXT NOT NULL DEFAULT 'succeeded', -- succeeded / failed / timed_out / cancelled
  is_adopted INTEGER NOT NULL DEFAULT 1,    -- 採用試行か
  body TEXT,                                -- 回答原文（失敗時はNULL可）
  model TEXT,
  duration_sec REAL,
  error TEXT,
  created_at TEXT NOT NULL,
  UNIQUE(round_id, perspective_id, attempt_no)
);

CREATE TABLE arguments (
  id INTEGER PRIMARY KEY,
  response_id INTEGER NOT NULL REFERENCES responses(id),
  kind TEXT NOT NULL,                       -- claim / rebuttal / concession / agreement
  relation TEXT,                            -- supports / opposes / supplements / revises
  body TEXT NOT NULL,
  parent_argument_id INTEGER REFERENCES arguments(id),
  status TEXT NOT NULL DEFAULT 'open',      -- open / resolved / deferred（最小限）
  extractor_version TEXT NOT NULL,          -- 抽出方法・バージョン
  created_at TEXT NOT NULL
);
CREATE INDEX idx_arguments_response ON arguments(response_id);
CREATE INDEX idx_arguments_status ON arguments(status);

CREATE TABLE options (
  id INTEGER PRIMARY KEY,
  discussion_id INTEGER NOT NULL REFERENCES discussions(id),
  issue_key TEXT NOT NULL,                  -- 論点キー
  body TEXT NOT NULL,                       -- 採決対象（投票開始後は固定）
  UNIQUE(discussion_id, issue_key, body)
);

CREATE TABLE ballots (
  id INTEGER PRIMARY KEY,
  round_id INTEGER NOT NULL REFERENCES rounds(id),
  option_id INTEGER NOT NULL REFERENCES options(id),
  perspective_id INTEGER NOT NULL REFERENCES perspectives(id),
  vote TEXT NOT NULL,                       -- agree / disagree / abstain / no_response / failed / invalid
  reason TEXT,                              -- 反対・棄権・条件付き賛成では原則必須
  created_at TEXT NOT NULL,
  UNIQUE(round_id, option_id, perspective_id)  -- 二重投票防止。有権者一覧は投票開始時に全員分をpending相当で固定
);

CREATE TABLE decisions (
  id INTEGER PRIMARY KEY,
  discussion_id INTEGER NOT NULL REFERENCES discussions(id),
  option_id INTEGER REFERENCES options(id),
  result TEXT NOT NULL,                     -- adopted / rejected / conditional / undecided
  tally TEXT NOT NULL,                      -- 例 "2-1"（ballotsから再計算可能）
  rationale TEXT NOT NULL,                  -- 採用理由・少数意見・再検討条件
  summary TEXT,                             -- 統合案
  wiki_path TEXT,
  decided_at TEXT NOT NULL
);

CREATE TABLE evaluations (
  id INTEGER PRIMARY KEY,
  decision_id INTEGER NOT NULL REFERENCES decisions(id),
  result TEXT NOT NULL,                     -- success / partial / failure / unknown
  detail TEXT,                              -- 期待結果と実際、評価根拠
  evaluated_at TEXT NOT NULL
);
CREATE INDEX idx_evaluations_decision ON evaluations(decision_id);

CREATE TABLE task_links (
  id INTEGER PRIMARY KEY,
  discussion_id INTEGER NOT NULL REFERENCES discussions(id),
  task_id INTEGER NOT NULL,                 -- 既存queue tasks.id
  role TEXT NOT NULL,                       -- debate / vote / synthesis / retry
  round_no INTEGER,
  perspective_id INTEGER REFERENCES perspectives(id),
  duration_sec REAL,
  UNIQUE(discussion_id, task_id)
);
CREATE INDEX idx_task_links_task ON task_links(task_id);
```

将来拡張: events（状態変更履歴の本格化）、argument_links、task_usage（詳細計測）、FTS5全文検索、類似検索、PostgreSQL移行（複数サーバー化時）。

## 6. 処理フロー

1. **問題登録**: question_hashで重複候補を提示（自動統合しない）。problem_id発行。
2. **議論開始**: discussion作成、問題文・前提・設定スナップショット保存、視点と投票権者を固定。
3. **ラウンド実行**: 投入コンテキストを保存してタスク投入（task_links）。回答は原文を先に保存し、arguments機械抽出は後処理（失敗しても議論継続）。
4. **次ラウンド生成**: openなarguments・合意事項・少数意見からコンテキストを自動生成。
5. **投票**: options固定、有権者全員分のballots枠を固定作成。絶対過半数（3視点中2票以上）で成立。不成立は再議論・再投票。
6. **決定**: decisionsに結果・票数・理由・少数意見・再検討条件を保存。Wikiへ統合案を書き、wiki_pathを記録。
7. **事後評価**: 実行後にevaluationsへ追記。次回議論の検索対象にする。
8. **エラー時**: 議論を中止し安定確認後に再開（Mori指示）。aborted状態と理由を残す。

## 7. API／クエリ例

API（保存サービス層、冪等キー付き）:
- `createProblem(title, question, category)` / `startDiscussion(problem_id, premises, perspectives[])`
- `saveResponse(round_id, perspective_id, task_id, body, status)` / `addArguments(response_id, arguments[], extractor_version)`
- `openVote(discussion_id, options[])` / `castBallot(round_id, option_id, perspective_id, vote, reason)`
- `decide(discussion_id)`（集計・検証・decisions保存を同一トランザクション）
- `addEvaluation(decision_id, result, detail)`
- `getDiscussion(id)` / `getOpenArguments(discussion_id)` / `searchProblems(keyword, category)` / `exportJsonl(discussion_id)`

クエリ例:
```sql
-- 未解決論点を古い順に取得（次ラウンド引き継ぎ用）
SELECT a.id, a.kind, a.body, p.name
FROM arguments a
JOIN responses r ON r.id = a.response_id
JOIN rounds rd ON rd.id = r.round_id
JOIN perspectives p ON p.id = r.perspective_id
WHERE rd.discussion_id = ? AND a.status = 'open'
ORDER BY a.created_at;

-- 絶対過半数の判定（有権者数を分母に固定）
SELECT o.issue_key,
  SUM(CASE WHEN b.vote = 'agree' THEN 1 ELSE 0 END) AS agree_count,
  (SELECT COUNT(*) FROM perspectives
   WHERE discussion_id = o.discussion_id AND is_voter = 1) AS voter_count
FROM options o
LEFT JOIN ballots b ON b.option_id = o.id
WHERE o.discussion_id = ?
GROUP BY o.id;
-- agree_count * 2 > voter_count で成立

-- 視点別の最終決定一致率（統計用、母数併記）
SELECT p.name, COUNT(*) AS ballots_total,
  SUM(CASE WHEN (b.vote = 'agree') = (d.result = 'adopted') THEN 1 ELSE 0 END) AS match_count
FROM ballots b
JOIN perspectives p ON p.id = b.perspective_id
JOIN decisions d ON d.option_id = b.option_id
WHERE b.vote IN ('agree', 'disagree')
GROUP BY p.name;
```

## 8. 統計指標（初期セット）

- 基本: 問題数（ユニーク）、議論数、再議論回数、ラウンド数分布、所要時間
- 合意形成: 採択率、合意度（賛成票／有権者数）、ラウンド間の合意改善量、投票変更率
- 視点別: 最終決定一致率、棄権率、未回答率（母数・信頼区間併記、30件未満はランキング対象外）
- 品質・コスト: 回答失敗率、リトライ率、モデル別所要時間、抽出失敗率
- 成果: 採用率・実行率・評価取得率・成功率を分離。合意度とタスク成功率の関係
- データ品質: 外部キー違反、未投票残り、票数再計算との不一致（不整合検出クエリを定期実行）

## 9. 保持・アーカイブ

- 原文・投票・決定・構造化ログ: 原則無期限。機密情報が混入した場合は削除規程を優先し、削除イベントを記録
- 運用ログ: 90日
- JSONL: 議論単位で定期エクスポート（ハッシュ検証付き）。SQLite破損時の復旧手段。再取り込みは冪等
- バックアップ: 日次。復元試験を定期実施

## 10. 実装フェーズ分け

- **Phase 1（P0）記録基盤**: 11テーブルDDL、保存API（冪等・トランザクション）、既存queueとのtask_links連携、JSONLエクスポート
- **Phase 2（P0）議論活用**: arguments機械抽出、未解決論点取得、次ラウンドコンテキスト生成、過去議論検索（hash＋カテゴリ→FTS5）
- **Phase 3（P1）基本統計**: 集計VIEW群、指標定義のバージョン管理、データ品質チェック
- **Phase 4（P2）高度化**: 非同期LLM再抽出、類似検索、事後評価の分析活用、PostgreSQL移行判断

## 11. 議論の経過

- 第1ラウンド: 3視点がそれぞれ必須トップ5を提示。保存=追跡性・整合性・再現性、活用=論点構造化・引き継ぎ・再利用、統計=母数完全性・バージョン管理・事後評価。
- 第2ラウンド: 反論で「原文一次・解釈派生」「解決は明示イベント」「決定不変・評価は追記」「有権者固定」「VIEWと物理の分担」に収束。ID形式・抽出方法・保持期間・evaluationsの置き場が残論点に。
- 第3ラウンド: A〜Eに投票し上記の通り確定。保存側のUUIDv7主張は少数意見として記録（分散生成・統合時の衝突回避が理由。複数サーバー化の際に再判定）。

## 12. 自己改良メモ

- 第1ラウンドの回答が各3万字超と長大で、利用枠消費が大きい。次回から「設計書粒度だが簡潔に、表中心で」と字数上限をプロンプトに入れる。
- 既存結論（整数PK）と第2ラウンド全視点のUUIDv7推奨が衝突したが、第3ラウンド投票で既存結論側に収束した。既存結論を覆す提案は投票論点として明示する運用が有効だった。
