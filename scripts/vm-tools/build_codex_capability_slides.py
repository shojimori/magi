import json, subprocess, sys

PID = "15uSbrede-w4sR3AvKBXajQqHUstiKigOuXKDQcT8Nkc"
CLI = "/opt/hatch/bin/hatch_gws_cli"
EMU = 12700

def rgb(h):
    return {"red": int(h[0:2],16)/255, "green": int(h[2:4],16)/255, "blue": int(h[4:6],16)/255}

NAVY="0B1D3A"; PANEL="13294D"; WHITE="FFFFFF"; MUTED="B9C6DD"; GOLD="E3B341"; BLUE="4EA1FF"; RED="FF7A7A"; GREEN="5ED6A5"

slides = [
 ("cover", "Codex App", "できる事・できない事・\n有効になっていない事",
  "MAGIワーカー実機調査（codex-cli 0.177.3 / PC0007 Docker）\n2026-12-13"),
 ("調査範囲と前提", "何を見て判定したか",
  "・実機: codex --help / codex features list（全フラグ）\n"
  "・app-server JSONスキーマ: ClientRequestのメソッド一覧（約120件）\n"
  "・実運用: MAGI（ワーカー3台、PHPデーモン、SQLiteキュー）\n"
  "・公式ドキュメント: developers.openai.com（app-server / 制限事項）\n\n"
  "判定は3区分: できる ／ できない（現構成・仕様上）／\n"
  "できるけど有効になっていない（フラグ無効・未設定・未使用）"),
 ("できる事 ①", "対話と実行",
  "・thread / turn: 会話の開始・再開・分岐（fork）・圧縮（compact）\n"
  "・turn/steer・interrupt: 実行中の追加指示と中断\n"
  "・シェル実行・ファイル読み書き（fs/*、command/exec、process/*）\n"
  "・サンドボックス: read-only / workspace-write / danger-full-access\n"
  "・承認ポリシー: on-request / never、自動レビュー（guardian）\n"
  "・コードレビュー（review/start）、非対話実行（exec）\n"
  "・画像入力（-i）・画像表示（view_image）・画像生成フラグ有効"),
 ("できる事 ②", "連携と管理",
  "・MCPサーバー接続（codex mcp）、プラグイン／マーケットプレイス\n"
  "・スキル（skills/list）、フック（hooks）、目標管理（thread/goal）\n"
  "・Web検索（--search）、ブラウザ／コンピュータ操作フラグ有効\n"
  "・アカウント: デバイス認証、残量取得（account/rateLimits/read）\n"
  "・使用量取得（account/usage/read）、モデル一覧（model/list）\n"
  "・設定の読み書き（config/*）、診断（doctor、server/diagnostics）\n"
  "・音声・リアルタイム会話系メソッド（thread/realtime/*）"),
 ("できない事", "現構成・仕様上の制約",
  "・ローカルGPU推論はしない: 推論はクラウド側（利用枠を消費）\n"
  "・利用枠を超えては継続できない: 97%超で安全停止する運用\n"
  "・認証情報のない外部サービスには直接触れない\n"
  "　（例: ワーカーからGoogle Driveは現状アクセス不可）\n"
  "・Docker隔離の外（ホスト全体・他コンテナ）は操作対象外\n"
  "・GUIのないコンテナではブラウザ／画面操作は実質使えない\n"
  "・removed（廃止）フラグの機能は使えない\n"
  "・完全リセットの自動使用は運用上禁止（人間が判断する）"),
 ("有効になっていない事 ①", "フィーチャーフラグが無効",
  "stableだが無効（有効化すれば使える候補）:\n"
  "・memories: スレッドを跨ぐ永続メモリ\n"
  "・multi_agent_v2: 新マルチエージェント（タスク階層）\n"
  "・secret_auth_storage: 認証情報の安全な保管\n"
  "・recommended_plugins / web_search_indexed_default\n\n"
  "experimentalで無効:\n"
  "・network_proxy、prevent_idle_sleep、respect_system_proxy ほか\n"
  "under developmentは多数（artifact、code_mode、chronicle等）\n"
  "→ 本番利用は安定性を見て段階的に"),
 ("有効になっていない事 ②", "未設定・未使用",
  "・MCPサーバー: 未設定（codex mcp list = 0件）\n"
  "・プラグイン: Slackのみ導入済み、他は未導入\n"
  "・turn/steer・interrupt: デーモン未実装（議論途中介入なし）\n"
  "・thread/fork・resume・compact: MAGIでは未使用\n"
  "・review/start、fs/*、command/exec: 未使用\n"
  "・画像生成: フラグは有効だが実績未確認（テスト投入中）\n"
  "・音声・リアルタイム、目標管理（goal）: 未使用"),
 ("MAGIでの利用状況", "実際に使っているもの",
  "使用中:\n"
  "・app-server WebSocket接続、thread/turn実行\n"
  "・デバイス認証、残量取得＋97%超の安全停止\n"
  "・共有LLM Wiki（/wiki）参照、稼働・消費ログ記録\n"
  "・異常判定＋回数制限付きリトライ（デーモン側実装）\n\n"
  "使っていない／自前で補っている:\n"
  "・優先度キュー・多数決・議論ラウンドは自前（PHP＋SQLite）\n"
  "・構造化ログは設計中（problem_id / discussion_id）"),
 ("まとめ", "次の一手の候補",
  "・できる事は広い: 対話・実行・連携・管理まで一通り揃う\n"
  "・制約は主に「利用枠」「認証」「隔離」の3点\n"
  "・眠っている機能: memories、multi_agent_v2、MCP、steer\n\n"
  "候補:\n"
  "1. MCP接続で外部サービス連携（Drive等）を開く\n"
  "2. turn/steer実装で議論途中介入を可能に\n"
  "3. memories / multi_agent_v2を検証して段階導入\n"
  "4. 画像生成の実績確認（テスト結果待ち）"),
]

def shape(sid, oid, x, y, w, h, fill=None):
    req = {"createShape": {"objectId": oid, "shapeType": "RECTANGLE", "elementProperties": {
        "pageObjectId": sid,
        "size": {"width": {"magnitude": int(w*EMU), "unit": "EMU"}, "height": {"magnitude": int(h*EMU), "unit": "EMU"}},
        "transform": {"scaleX": 1, "scaleY": 1, "translateX": int(x*EMU), "translateY": int(y*EMU), "unit": "EMU"}}}}
    out = [req]
    if fill:
        out.append({"updateShapeProperties": {"objectId": oid, "shapeProperties": {
            "shapeBackgroundFill": {"solidFill": {"color": {"rgbColor": rgb(fill)}}},
            "outline": {"propertyState": "NOT_RENDERED"}}, "fields": "shapeBackgroundFill,outline"}})
    return out

def text(sid, oid, x, y, w, h, txt, size, color, bold=False):
    out = shape(sid, oid, x, y, w, h)
    out.append({"insertText": {"objectId": oid, "text": txt}})
    out.append({"updateTextStyle": {"objectId": oid, "textRange": {"type": "ALL"},
        "style": {"fontSize": {"magnitude": size, "unit": "PT"}, "bold": bold,
                  "foregroundColor": {"opaqueColor": {"rgbColor": rgb(color)}},
                  "fontFamily": "Noto Sans JP"},
        "fields": "fontSize,bold,foregroundColor,fontFamily"}})
    out.append({"updateShapeProperties": {"objectId": oid, "shapeProperties": {
        "shapeBackgroundFill": {"propertyState": "NOT_RENDERED"},
        "outline": {"propertyState": "NOT_RENDERED"}}, "fields": "shapeBackgroundFill,outline"}})
    return out

reqs = []
ids = []
for i in range(len(slides)):
    sid = f"slide{i+1:02d}x"
    ids.append(sid)
    reqs.append({"createSlide": {"objectId": sid, "slideLayoutReference": {"predefinedLayout": "BLANK"}}})

for i, s in enumerate(slides):
    sid = ids[i]
    reqs += shape(sid, f"{sid}bg", 0, 0, 720, 405, NAVY)
    reqs += shape(sid, f"{sid}bar", 0, 0, 720, 6, GOLD)
    if s[0] == "cover":
        reqs += text(sid, f"{sid}t1", 60, 90, 600, 50, s[1], 20, GOLD, True)
        reqs += text(sid, f"{sid}t2", 60, 140, 620, 110, s[2], 36, WHITE, True)
        reqs += text(sid, f"{sid}t3", 60, 280, 620, 60, s[3], 14, MUTED)
    else:
        title, sub, body = s
        reqs += text(sid, f"{sid}t1", 48, 28, 624, 40, title, 26, WHITE, True)
        reqs += text(sid, f"{sid}t2", 48, 72, 624, 28, sub, 15, GOLD, True)
        reqs += shape(sid, f"{sid}panel", 40, 112, 640, 252, PANEL)
        reqs += text(sid, f"{sid}body", 60, 126, 600, 228, body, 14, WHITE)
        reqs += text(sid, f"{sid}pg", 640, 372, 40, 20, str(i+1), 11, MUTED)

reqs.append({"deleteObject": {"objectId": "p"}})

# send in chunks
for start in range(0, len(reqs), 100):
    chunk = reqs[start:start+100]
    r = subprocess.run([CLI, "slides", "presentations", "batchUpdate",
                        "--params", json.dumps({"presentationId": PID}),
                        "--json", json.dumps({"requests": chunk}, ensure_ascii=False)],
                       capture_output=True, text=True, timeout=180)
    print(start, r.returncode, (r.stdout or r.stderr)[:500])
    if r.returncode != 0:
        sys.exit(1)
print("done", len(reqs))
