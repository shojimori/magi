# MCP Wiki（MCP公開専用）

MCPサーバ（mcp.mysacca.ai）経由で外部へ公開してよい文書だけを置く専用のWiki。Moriの指示で新設（2026-12-15）。

## 目的

- MCPの公開集合の置き場である。内部の知識Wiki（`wiki/`）・ペルソナWiki（`persona-wiki/`）とは別の置き場であり、混ぜない。
- ここに置かれた文書のうち、レジストリへ明示登録されたものだけがMCP経由で配信される。置いただけでは配信されない（デフォルト拒否）。

## 運用ルール

- 公開してよいものだけを置く。内部情報・closed情報は、その存在情報（件数・候補・順位など）も含めて置かない。
- 派生情報も、公開可と確認できたものだけを置く。派生データは元の秘区分を引き継ぐため、公開可の確認がないものは置かない。
- MCP経由は読み取り専用である。書き込み経路は作らない。
- ページの追加は「公開する」という行為である。レジストリへの登録（`PHP/app/mcp-admin.php register`）をもって公開とし、登録の取り消し（revoke）で即時に配信を止める。
- 全文検索は未解禁（2026-12-15時点）。MCPの提供は個別取得と一覧のみ。
- 秘密情報（トークン、パスワード、個人情報）は書かない。
- 文字は編集可能なテキストのみ。画像に文字を焼き込まない。

## 目次

- mcp-mugi-coupling-design.md — MCPサーバとムギ（MUGI本体）の結合の設計（MAGI審議）（文書ID: mcp-mugi-coupling-design、登録済み）
- reasoning-prompt-deliberation.md — 思考の過程を説明させるプロンプトの要否（MAGI審議＋実験）（文書ID: reasoning-prompt-deliberation、登録済み）
- magi-wiki-redis-lock.md — Wiki排他制御へのRedis導入の可否（MAGI審議）（文書ID: magi-wiki-redis-lock、登録済み）
- magi-wiki-redis-lock-design.md — RedisによるWiki排他制御の実装設計（MAGI審議）（文書ID: magi-wiki-redis-lock-design、登録済み）
- magi-malicious-intent-policy.md — 悪意・攻撃的意図と判定した場合の振る舞いと数値の決定（MAGI審議）（文書ID: magi-malicious-intent-policy、登録済み）
- magi-autonomous-secretary-design.md — ローカルLLMを自立型AI秘書にする設計（MAGI審議）（文書ID: magi-autonomous-secretary-design、登録済み）
