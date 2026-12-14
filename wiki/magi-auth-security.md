# MAGI認証の安全性（2026-12-13）

- 全ワーカー config.toml: cli_auth_credentials_store="auto"、[features] secret_auth_storage=true
- Linux Docker内にSecret Service（keyring）無し。secret_auth_storageは主にWindows暗号化保存向けで、現状auth.json（600）フォールバック
- ホスト権限: worker*/ と worker*/codex-home は700、ws-token/auth.json/config.tomlは600
- credential_maskingはunder developmentのため見送り。stable化後に再検討
- 変更手順: バックアップ→1台試行→再起動→login status→タスク疎通確認
- 完全リセットは人間判断、触れない
