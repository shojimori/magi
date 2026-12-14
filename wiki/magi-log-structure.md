# MAGI構造化ログのデータ構造 統合案（2026-12-13）

MAGI 3視点（速度と利用枠の効率／議論の質と多数決の正確さ／運用の安定性と記録・知識共有）で3ラウンド議論し、多数決で確定した統合案。タスク64〜66（第1ラウンド）、68〜70（第2ラウンド）、74〜76（第3ラウンド・最終投票）。

## 結論：問題IDの発行は必要

- **必要。3視点とも第1ラウンドから一致（3対0）。**
- タスクIDは実行単位（1視点×1ラウンド×リトライ）であり、議論全体を識別できない。1つの問題に3視点×複数ラウンド＋投票＋統合で10件以上のタスクが発生するため、議論単位の識別子が別途要る。
- `problem_id`（問題そのもの）と `discussion_id`（1回の議論セッション）も分離する。同じ問題を条件変更後に再議論した場合、過去の結論を上書きせず並べて残せる。タスクのリトライは同一discussionに紐付け、再議論は新discussionを発行する。
- ID形式は整数PK＋表示ID（例 `MAGI-P-00001001`）で確定（第3ラウンド3対0）。内部JOINは整数、人間向け参照は表示ID。表示IDは一意かつ不変。

## 保存形式と役割分担

- 主保存: SQLite（既存queueと同じDBファイルに議論ログ用テーブルを追加、または同一ホストの別ファイルでも可）。WALモード。
- JSONL: アーカイブ・バックアップ・移行用に定期エクスポート。
- PostgreSQL: 複数サーバー化・同時書き込みが要る段階で移行（現時点では見送り）。
- Googleスプレッドシート: 人間の閲覧・進捗管理用（正本にしない）。
- LLM Wiki: 確定した知識・統合案の蓄積。構造化ログは「議論の全履歴と根拠」、Wikiは「確定知識」という役割分担。

## 多数決の結論

第1ラウンド一致（3対0）:
- 問題ID発行、problem/discussion分離、SQLite主保存＋JSONLアーカイブ、PostgreSQLは将来移行
- 既存queueは無変更とし `task_links` で連携（第2ラウンドで収束）
- 投票対象を `options` として固定してから投票する

第3ラウンド最終投票:
- A. perspectives/rounds 独立テーブル: **2対1で採用**（質・安定性が賛成、速度はカラム統合を主張。rounds独立は速度も支持）
- B. ballots 独立: **3対0で採用**（発言と投票を分離、SQL集計で再解析・再投入を回避）
- C. arguments（主張抽出）と responses（原文）の両方保持: **2対1で採用**（速度は抽出コストを理由に原文のみを主張。抽出は追加AI呼び出しを原則禁止し、回答内の構造化部分から機械的に取る運用でコストを抑える）
- D. task_usage 独立必須: **1対2で不採用**（MVPでは task_links に利用種別・所要時間を持たせ統合。詳細計測が要る段階で分離。速度視点の少数意見として記録）
- E. 整数PK＋表示ID: **3対0で採用**

## MVPテーブル構成（10テーブル）

problems / discussions / perspectives / rounds / responses / arguments / options / ballots / decisions / task_links

将来拡張: evaluations（事後評価）、events（イベントログ）、argument_links（主張間関係）、task_usage（詳細計測）、全文検索（FTS5）・類似検索は段階導入。

## DDL案（SQLite）

```sql
PRAGMA journal_mode = WAL;
PRAGMA foreign_keys = ON;

CREATE TABLE problems (
  id INTEGER PRIMARY KEY,
  display_id TEXT NOT NULL UNIQUE,          -- MAGI-P-00001001
  title TEXT NOT NULL,
  question TEXT NOT NULL,
  question_hash TEXT NOT NULL,              -- 正規化した問題文のハッシュ（重複検出）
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
  started_at TEXT NOT NULL,
  finished_at TEXT
);
CREATE INDEX idx_discussions_problem ON discussions(problem_id);

CREATE TABLE perspectives (
  id INTEGER PRIMARY KEY,
  discussion_id INTEGER NOT NULL REFERENCES discussions(id),
  name TEXT NOT NULL,                       -- 視点名（問題ごとに割当）
  stance TEXT,                              -- 判断軸・譲れない条件
  UNIQUE(discussion_id, name)
);

CREATE TABLE rounds (
  id INTEGER PRIMARY KEY,
  discussion_id INTEGER NOT NULL REFERENCES discussions(id),
  round_no INTEGER NOT NULL,
  kind TEXT NOT NULL DEFAULT 'debate',      -- debate / vote / final
  status TEXT NOT NULL DEFAULT 'running',   -- running / done / aborted
  started_at TEXT NOT NULL,
  finished_at TEXT,
  UNIQUE(discussion_id, round_no)
);

CREATE TABLE responses (
  id INTEGER PRIMARY KEY,
  round_id INTEGER NOT NULL REFERENCES rounds(id),
  perspective_id INTEGER NOT NULL REFERENCES perspectives(id),
  task_id INTEGER,                          -- 既存queue tasks.id
  body TEXT NOT NULL,                       -- 回答原文（保全）
  created_at TEXT NOT NULL,
  UNIQUE(round_id, perspective_id)
);

CREATE TABLE arguments (
  id INTEGER PRIMARY KEY,
  response_id INTEGER NOT NULL REFERENCES responses(id),
  kind TEXT NOT NULL,                       -- claim / rebuttal / concession / agreement
  body TEXT NOT NULL,
  parent_argument_id INTEGER REFERENCES arguments(id)
);
CREATE INDEX idx_arguments_response ON arguments(response_id);

CREATE TABLE options (
  id INTEGER PRIMARY KEY,
  discussion_id INTEGER NOT NULL REFERENCES discussions(id),
  issue_key TEXT NOT NULL,                  -- 論点キー
  body TEXT NOT NULL,                       -- 採決対象の提案（固定）
  UNIQUE(discussion_id, issue_key, body)
);

CREATE TABLE ballots (
  id INTEGER PRIMARY KEY,
  round_id INTEGER NOT NULL REFERENCES rounds(id),
  option_id INTEGER NOT NULL REFERENCES options(id),
  perspective_id INTEGER NOT NULL REFERENCES perspectives(id),
  vote TEXT NOT NULL,                       -- agree / disagree / abstain
  reason TEXT,
  UNIQUE(round_id, option_id, perspective_id)  -- 二重投票防止
);

CREATE TABLE decisions (
  id INTEGER PRIMARY KEY,
  discussion_id INTEGER NOT NULL REFERENCES discussions(id),
  option_id INTEGER REFERENCES options(id),
  result TEXT NOT NULL,                     -- adopted / rejected / conditional
  tally TEXT NOT NULL,                      -- 例 "2-1"（ballotsから再計算可能）
  rationale TEXT NOT NULL,                  -- 採用理由・少数意見
  summary TEXT,                             -- 統合案
  wiki_path TEXT,                           -- Wiki記事への参照
  decided_at TEXT NOT NULL
);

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

## 運用ルール

- 投票は全資格者の絶対過半数（3視点中2票以上）で成立。不成立時は再議論・再投票。賛成・反対・棄権・未投票を区別し、集計は ballots から再計算可能にする。
- 多数決結果と最終決定（統合案）は分離して decisions に残す。少数意見と棄却理由も rationale に記録。
- arguments 抽出のための追加AI呼び出しは原則禁止。回答内の構造化部分から機械的に取るか、統合時に香里が記録する。
- エラー時は議論を中止し、安定確認後に再開（Mori指示）。aborted 状態と理由を残す。
- JSONLへ定期エクスポートし、SQLite破損時の復旧手段とする。
- 検索はまず question_hash 完全一致＋カテゴリ、次にFTS5全文検索、類似検索は段階導入。過去議論の再利用でLLM再呼び出しと利用枠消費を減らす。

## 議論の経過

- 第1ラウンド: 3視点とも問題ID必要・SQLite推奨で一致。テーブル数は速度8／質13／安定性9＋αと割れた。
- 第2ラウンド: 反論を経てMVP 9〜10テーブルに収束。options導入、task_links連携、原文保持で合意。速度は task_usage 必須を、質は ballots＋options＋votes 分離を、安定性は responses＋options を主張。
- 第3ラウンド: 残論点A〜Eに投票し上記の通り確定。速度視点の「抽出コスト」「利用枠計測は初日から」は少数意見として記録し、運用データで再判定する。
