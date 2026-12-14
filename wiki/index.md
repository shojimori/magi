# LLM Wiki（MAGI共有知識ベース）

MAGI（マギ）ワーカー1〜9と香里が共有する知識ベース。RAGは使わず、直接参照する。

## 運用原則
- 視点は問題ごとに割り当て直す。三権分立のように利益相反とジレンマを残し、多数決で決める。
- 統制は香里。ワーカー同士の横の繋がりはこのWikiの知識共有だけ。
- Git編集前は必ずpull。衝突したらサーバ側を残し、後発は破棄してやり直し。先にコミットした者勝ち。
- 文字は編集可能なテキストのみ。画像に文字を焼き込まない。
- 秘密情報（トークン、パスワード、個人情報）は書かない。

## 目次
- kol-matching.md — KOLと広告主マッチングビジネスの統合案
- kol-kpi.md — KOL報酬KPIの統合案（固定50/品質・信頼20/成果30）
- kol-scout.md — 未発見KOLスカウトの統合案
- kol-category.md — カテゴリー分類法の統合案
- kol-competitor.md — 競合調査・必須項目の統合案
- magi-improvement.md — MAGI自身の改良案（3ラウンド議論）
- sns-insight.md — SNSインサイト収集・活用の統合案（MAGI議論）

## 目的（Mori 2026-12-13）
全体の利益の最大化。誰も損をしないビジネスを目指す。
- kol-referral.md — 自薦・他薦・紹介システム案の統合案

## 自己改良（Mori 2026-12-13）
MAGIの自己改良ロジックは運用の中で常に意識に置いてフィードバックする。
- kol-org.md — KOL組織形態の扱いの統合案

## エラー対応（Mori 2026-12-13）
エラーが発生したら議論を中止させ、安定させてから再開することを必須とする。
- magi-retry.md — 終了判定とリトライ仕様
- magi-log-structure.md — MAGI構造化ログのデータ構造（問題ID発行、MVP10テーブル、DDL）
- kol-niche.md — 潜在ニーズ・ニッチ探しの統合案
- magi-rate-limit.md — Codex残量モニタと安全停止（使用率97%超で割当停止、完全リセットは人間判断）
- kol-two-axes.md — ゲーム実況×ブランドコスメ二軸強化戦略の統合案
- [MAGI構造化ログ 要件定義・設計書](magi-log-design.md)
- [magi-auth-security.md](magi-auth-security.md) 認証の安全性
- [magi-repo-migration-plan.md](magi-repo-migration-plan.md) — MAGI全ソースの専用リポジトリ引っ越し計画（保全・バックアップ目的、配置3分離、ブランチ運用、2026-12-14 MAGI議論）
- [magi-qwen4-closed-worker.md](magi-qwen4-closed-worker.md) — Qwen4クローズドモードワーカーの未決事項（調整役は案C、閉域の強化定義、翻訳が初期主力用途、二軸ルーティング、2026-12-14 MAGI議論）
- [magi-qwen4-translation-eval.md](magi-qwen4-translation-eval.md) — Qwen4翻訳評価の設計（韓→日、実在題材でCodexと比較、実務可用性が主軸、閉域内で採点完結、2026-12-14 MAGI議論）
- [kol-mcp.md](kol-mcp.md) — MCP＋SPAハイブリッド前提チェック（条件付き妥当、共通業務API、段階公開）
- [KOL審査基準・足切り・戦力外通告](kol-screening.md)
- [MAGI成果物の受け取り方法](magi-artifact-delivery.md) — /output→PC0007検証・一次保管→MRD自動転送。GCSは現段階不採用（2026-12-13、3対0）
- [magi-multivendor.md](magi-multivendor.md) — 異種AI（Gemini/Anthropic）参加の判定と段階導入案
- [magi-volume-mount.md](magi-volume-mount.md) — ボリュームマウント方式の議論・統合案（2026-12-13）
- [magi-spool-design.md](magi-spool-design.md) — 問題ID別スプール構成の統合設計（物理分離・論理集約・ジョブ単位転送・議論単位確定、2026-12-13）
- [エビデンス運用](magi-evidence-rule.md): 無くても評価するが採決反映は確度A-Dで段階化、悪魔の証明回避（2026-12-13、2対1）
- [magi-rebuttal-grounds-test.md](magi-rebuttal-grounds-test.md) — 反論根拠の提示義務 再評価実験（2026-12-13）
- [magi-cicd.md](magi-cicd.md) — CI/CD代替案検討（リードタイム最重視、Make＋自前常駐ランナー）
- [magi-daemon-webui.md](magi-daemon-webui.md) — MAGIデーモンWebUI/API（WS・SPA・WebHook・MCP・チャット）検討、リスク/コスト含む（2026-12-13）
- ワーカー増設（2026-12-13）: worker4/5/6追加で6台構成（ポート4501-4506）。MAGI議論2件同時並行可。6件並行タスクで同時稼働検証済み（タスク204-209）。
- ワーカー増設（2026-12-13）: worker7/8/9追加で9台構成（ポート4501-4509）。MAGI議論3件同時並行可。9件並行タスクで同時稼働検証済み（タスク210-218、全件done）。
- [kol-plan-9workers.md](kol-plan-9workers.md) KOLマッチング企画案 9台大議論（3ターン収束、全会条件付き賛成）

- [kol-requirements.md](kol-requirements.md) / [kol-test-spec.md](kol-test-spec.md): KOLマッチング要件定義・テスト仕様（MAGI 6視点2ラウンド、2026-12-13）
- [magi-harness-comparison.md](magi-harness-comparison.md) — 他ハーネス比較、取り込むべき要素P0/P1/不採用（2026-12-13、3視点2ラウンド）
- magi-vibe-coding.md
- [MAGI Slackボット化](magi-slack-bot.md) — Phase1まで条件付き承認（2-1）、DM/コマンド/代理投稿は否認
- [ローカル翻訳のSlack翻訳ボット利用](magi-slack-translation-bot.md) — 条件付き承認（2-1）。承認範囲は個人利用の初期段階まで。投稿者模倣型の双方向ミラーは反対（3-0）、将来形は翻訳専用独立アプリ
- magi-slack-bot-public.md: Slackボット化・社員公開前提の討論結論（2026-12-14）
- [magi-macro-template.md](magi-macro-template.md) — マクロテンプレート（完成コンテンツをテンプレート化して量産）要件・見積もり・提案、連動修正を包含し旗艦変更（2026-12-14、3-0条件付き）
- [magi-cm-template-design.md](magi-cm-template-design.md) — CMテンプレ化機能の設計（商標差し替えSUN→Moonと品質維持、修正案3-0で採択、2026-12-14）
- [magi-cm-template-test-spec.md](magi-cm-template-test-spec.md) — CMテンプレ化機能のテスト仕様（無変更適用・欠陥混入・Moon合格基準の測定仕様、正式認定の数値目標は未確定、2026-12-14）
- [magi-wiki-editing](magi-wiki-editing.md) 知識編集の要否
- [n8n取り込み要素](magi-n8n-features.md)
- [magi-chat-project-reset.md](magi-chat-project-reset.md) — MAGI WebUI チャット履歴・プロジェクト全リセット提案（条件付き承認 2026-12-14、未実行）
- [magi-console-log-forwarding.md](magi-console-log-forwarding.md) — クライアント診断情報（client_diag）限定送信の討論結論（原案は否決3-0、構造化診断の限定移送を条件付き採用、2026-12-14）
- [magi-deliberation-method-review.md](magi-deliberation-method-review.md) — MAGI審議ゲートの有効性評価（メタ審議）。条件付きで有効（3-0）、全件簡易分類＋3経路（L0即実装/L1軽量2タスク/L2通常必須）、中リスク限定必須化は2-1、30日試験運用（2026-12-14）
- [magi-wag-adoption.md](magi-wag-adoption.md) — MAGIへのWAG（Workload Authorization Grant）導入審議。現時点の導入は不採用（3-0）、外部MCP接点の第一評価候補として保持、内部認可の実効性確認（90日）と短命化判断（180日）を先行（2026-12-14）
- [magi-calendar-usage.md](magi-calendar-usage.md) — Googleカレンダー「MAGI」（連携テスト用）の用途審議。検証専用環境として段階制L0〜L5を採用、現在はL0で空を維持、本番完全分離・例外なし、書き込みは権限分離必須（2026-12-14、決議13項目すべて採択）
- [magi-muse-resilience.md](magi-muse-resilience.md) — Muse自身の死活監視と障害時のバックアップ統制（2026-12-14障害を受けた審議）。監視拠点はPC0007・判定は検知/原因推定/復旧判断の3層分離・「死活不明」を正式状態化（議題A）。統制はMori最終決定・Muse平時設計・PC0007障害時執行、業務は緑/黄A/黄B/赤の4区分、停止は自動・再開は承認制（議題B）。黄A自動継続と自動解除は未決（検証期限付き暫定採用）
- [magi-integration-rules.md](magi-integration-rules.md) — 外部アプリ連携ルール（URL規則・クライアント分離・権限語彙・すり替えプロクシ・台帳・SNS publish区分・棚卸し）と改名推奨（クギ/シギ、略号ではMUGI/MOGI）。未決着4点あり（2026-12-14 MAGI審議）
