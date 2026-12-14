# MAGI MCPサーバ化 MAGI討論結論（2026-12-14、3視点×2ラウンド、task461-463/467-469）

全論点ほぼ3-0。結論: MAGI本体とは独立したPHP CLI製MCPサーバを追加し、Claude Codeからstdioで接続。読み取り専用から開始し、制限機構完成後に限定投入を解禁。Streamable HTTP・OAuthは将来。

- Transport: stdio先行（3-0）。別PCからは制限付きSSH（専用鍵・ForceCommand・転送禁止）経由stdio。HTTP公開は延期。
- 実装: 公式PHP MCP SDK採用（3-0、独立Composer・バージョン固定）、自前JSON-RPC不採用。MCPサーバ責務はプロトコル・認証認可・入出力検証・既存MAGIへの受け渡し・監査のみ。実行主体は従来デーモン、投入処理は共通化（二重保守回避）。
- Tools段階: Phase1A 読み取り（magi_health/magi_status、所有者確認後 magi_task_status/task_result）→ Phase1B 限定投入（submit_task、待機取消）→ 討論・生成・プロジェクト操作は個別採決で解禁。管理権限・自動merge/push/deploy・任意shell・安全停止解除・履歴改変は永久禁止。
- 認証: 専用OS主体＋専用SSH鍵＋Unixソケット接続元確認、最終認可はデーモン側。HTTP移行時はOAuth。
- 非同期: 即時task_id返却＋冪等キー＋段階的ポーリング（poll_after_seconds）。MCP標準Tasks/通知は互換性確認後に追加。
- 制限（投入解禁の必須条件）: MCP再投入深度0（ワーカーに資格情報配布せず受付遮断）、予算予約とキュー登録の原子化、主体別・全体の同時実行/頻度制限（初期: 同時1-2件、投入2-3件/分、照会12-30件/分は暫定）、安全停止連動、MCP専用緊急停止スイッチ。予算上限を保証できない処理は解禁しない。
- Claude Code登録: `claude mcp add --transport stdio --scope local magi -- /usr/local/bin/magi-mcp`（別PCは `-- ssh -T magi-mcp@PC0007`）。確認は `claude mcp list/get` と `/mcp`、実Tool呼び出しまで検証。切り戻し `claude mcp remove --scope local magi`。
- 少数/留保: 推進派はPhase1B（依頼→進捗→結果完結）を初期実用版の完成条件とし、議論機能の早期解禁を主張。安全派は初期toolsをhealth/status集計のみに限定。数値制限は未実測の暫定値。公式PHP SDK・Claude Code登録構文は公式資料で確認済みだが、PC0007実機接続は未検証。
