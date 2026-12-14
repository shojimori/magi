# magi
## 構成（2026-12-14 引っ越し後）

- ソース正本: このリポジトリ（/usr/local/Auto/magi）。本番チェックアウトは常に main。
- PHP/ : デーモン（PHP/app/）、オーケストレータ、スケジューラ、ムービー系、CLI。
  パス定義は PHP/paths.php に集約（データ・設定の所在はここでのみ切り替える）。
- WWW/ : nginx の root。そのまま公開する（世代リリース方式は廃止）。
  SPA バージョンは WWW/VERSION の内容が正。
- remotion/ : レンダラ。node_modules は Git 外（npm ci か既存コピーで provision）。
- tts/lib/ : edge_tts 等の外部依存（Git 外）。依存は requirements で再現する。
- wiki/ : 共有 LLM Wiki の実体。/home/muse/codex-coproc/wiki はここへのリンク。
- deploy/ : nginx・systemd 設定の正本。実体は /etc/nginx、/etc/systemd/system へ配置。
- 実行時データ: /var/magi（db/、state/、assets/、images/、voice/、output/、uploads/、workers/）。
- 固定設定・秘密: /etc/magi（webui-config.json、rate-limit-config.json）。

## 公開手順（main = リリース）

1. feature → develop → main の順に直接マージし、各段階で push する（PR は使わない）。
2. リリース時は WWW/VERSION を新しい版（YYYYMMDDHHmmss）に更新するコミットを main に含め、
   リリースタグを付けて push する。版はリポジトリ全体で1つだけ。
3. 本番チェックアウトを承認済みコミットへ更新し、systemd（codex-coproc）と
   magi-scheduler.timer、nginx の稼働を確認する。デーモンが VERSION の変化を検知して
   クライアントへ再読込（webui.reload）を配信する。
4. 巻き戻しはタグ単位: 本番チェックアウトを前タグへ戻し、サービスを再起動する。

## バックアップ

- ソース: Git（コミット直後に push）。
- データ（/var/magi）: 深夜帯に未使用状態を検知して実施（定時ではない）。
  保存先は PC0025 の /srv、保存期間は90日。SQLite はオンラインバックアップで整合を取る。
  ワーカーの認証情報（codex-home、ws-token）はバックアップ対象外（再発行で復旧する）。
