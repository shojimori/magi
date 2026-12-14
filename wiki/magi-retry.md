# MAGI終了判定とリトライ仕様（2026-12-13実装）

- 正常終了: turn/completed かつ結果あり（finish_kind=completed）のみ done。
- 異常停止の区別: empty_result（完了だが結果空）／turn_failed／rpc_error／worker_disconnected／timeout（30分、ワーカー接続を切って再接続）／daemon_restart（再起動時にrunning残り）。
- リトライ: 異常停止は最大3回（max_attempts）まで、指数バックオフ10秒→20秒で再キュー（status=queued、next_retry_at設定、task.retry通知）。上限到達でfailed確定。
- 恒久エラー: ポリシー違反・不正リクエスト・認証エラー等は permanent_error としてリトライしない（言い換え再投入は香里の判断）。
- 記録列: attempts／max_attempts／finish_kind／last_error／next_retry_at。既存データはマイグレーションで保持。
- エラー時は議論を中止し、安定させてから再開する（Mori指示）。
