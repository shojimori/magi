# MAGI Codex残量モニタと安全停止（2026-12-13実装、同日クレジット残高基準へ変更）

## 絶対条件（Mori指示）
完全リセット（rateLimitResetCredit）は人間が判断して使う。香里・デーモンは手を出さない。consume系メソッドは絶対に呼ばない。残量の読み取り（account/rateLimits/read）のみ。

## 仕様（現行: クレジット残高基準、Mori 2026-12-13変更）
- デーモンが5分ごと（設定可能）＋タスク完了後（前回取得から60秒以上経過時）に、空きワーカー経由で account/rateLimits/read を取得する。
- 記録先: ログ（journal/syslog）と状態ファイル ~/codex-coproc/rate-limit-state.json（used_percent、remaining_percent、credits_balance、reset_credits_available、resets_at、threshold_credits_balance、resume_credits_balance、safe_stop、phase、checked_at、last_error）。
- 安全停止: クレジット残高が10,000以下になったら（Mori指示、設定可能）新規タスクの割当を止める。週間上限 usedPercent は安全停止判定に使わない（クレジットが十分あれば週間上限を超えても継続できるため）。queuedは保持、runningは完了まで待つ（phase=draining）。全running終了後に phase=stopped となり、Slack #mori-muse へ通知する。
- 自動再開: 残高が12,000を超えたら割当を自動再開し、Slackへ通知する。停止閾値10,000と再開閾値12,000の差（ヒステリシス）は境界付近での停止・再開の繰り返し（フラッピング）防止のため。
- 残高が取得できない（credits_balance が無い）場合は前回状態を保持し、停止・再開のどちらにも倒さない。残量取得に失敗した場合も前回状態を保持し、60秒後に再試行する。
- 設定ファイル ~/codex-coproc/rate-limit-config.json: threshold_credits_balance（既定10000）、resume_credits_balance（既定12000）、check_interval_sec（既定300）、report_start_used_percent（既定90）、report_step_percent（既定1）、slack_notify（既定true）。デーモン再起動なしでホットリロード反映され、設定変更時は既存の残量で即時再判定する。
- enqueue.php --list の先頭行と --status で残量・安全停止状態（credits／threshold_credits／resume_credits／safe_stop／phase）を表示する。安全停止中に投入したタスクはqueuedのまま保持され、標準エラーに警告が出る（タスクIDは標準出力）。

## 検証
- 旧仕様（2026-12-13）: 使用率閾値を一時的に10%に下げて安全停止発動、97%に戻して自動再開を確認。
- クレジット基準（2026-12-13）: 残高62,500の状態で threshold_credits_balance を一時的に70,000（resume 72,000）に上げ、安全停止発動（phase=stopped、Slack安全停止通知送信、テストタスク185はqueued保持・警告表示）を確認。設定を10,000／12,000に戻すと自動再開（phase=normal、Slack再開通知送信、タスク185は割当されdone）を確認。テスト通知2件は #mori-muse に送信済み（Moriへ開示）。デプロイはrunning/queued=0の切れ目で実施し、バックアップは app.bak-20261213-credit-safestop と rate-limit-config.json.bak-20261213-credit-safestop。

## 使用率の段階報告（Mori 2026-12-13、参考情報として継続）
週間使用率が90%を超えたら1%刻み（91,92,…）でSlack #mori-muse へ報告する。同じ%では繰り返さず、90%以下でリセット。設定: rate-limit-config.json の report_start_used_percent（既定90）／report_step_percent（既定1）。報告済み%は rate-limit-state.json の last_reported_percent に保持。安全停止判定には使わない。
