# MAGI 全ソース専用リポジトリ引っ越し計画（要約）

2026-12-14、MAGI 2ラウンド議論＋多数決で策定。計画のみで本番変更なし。全文は香里側の `~/workspace/codex-coproc/magi-repo-migration-plan.md`。

## 目的
ソースコードの安全性の保全とバックアップ（Mori 明確化）。他環境運用・可搬性は目的外。

## 結論（多数決）
- 世代リリース方式（releases/current、341世代・18GB）は廃止。nginx root は `/usr/local/Auto/magi/WWW` を直接指し、Git で保全したファイルと公開ファイルの一致を保証する（3-0）。
- 配置の3分離: ソース=`/usr/local/Auto/magi`（既設を維持、3-0）、固定設定・秘密=`/etc/magi`（root管理、書込みは管理者のみ、3-0）、実行時データ=`/var/magi`（db/・state/・assets/ 等に用途分割、3-0）。settings.json は実行時に書き換わるため `/var/magi/state/` 側。
- ブランチは Mori 固定の main/develop/feature/{HOGE}。コミット直後 push が保全の本体。本番チェックアウトは main 固定、main マージ＝リリース承認だが公開は照合後の明示操作（自動公開しない）。巻き戻しは revert 原則、共有 main の force push 禁止（3-0）。
- 工程は分ける: 工程1でソース保全（棚卸し→登録→push→origin照合→隔離clone復元確認）を先に完了させ、ソース切替（計画停止1回目）とデータ移行（計画停止2回目）は分離する（2-1）。
- 絶対パスは `PHP/paths.php` に基底集約。全工程完了時に稼働系の旧パス依存ゼロが受入条件（3-0）。
- .bak 運用（約210個）は廃止し Git 履歴へ。worker 実行環境と node_modules は Git 対象外、固定資産と独自実装は Git 管理（3-0）。
- バックアップ実効性は実測済み: ls-remote 成功、origin/main は初回コミット d8894bb6 と一致。データは Git の対象外なので SQLite 整合バックアップ等の別途保全が必須。

## 未決（Mori 確定事項）
- develop→main のマージ方式（--no-ff / --ff-only、暫定 --no-ff＋タグ）
- データバックアップの頻度・保存期間・保存先
- 個別設定ファイルの書込み主体の実測に基づく最終振り分け

## 少数意見（記録）
- 視点2: ソース切替も段階切替にすべき（互換性未証明のため）。
- 視点3: hotfix の例外経路を作らず develop の常時公開可能性で担保すべき。
