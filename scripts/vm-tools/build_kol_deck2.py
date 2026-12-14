import sys, json
sys.path.insert(0,'/home/hatch/workspace/codex-coproc')
from build_kol_deck import slide_reqs, batch, shape_req, text_reqs, W,H,NAVY,TEAL,LIGHT,WHITE,DARK,GRAY

def slide_at(sid, idx, title, bullets, note=None):
    # slide_reqs uses kol_s{idx}; monkey: build then rename ids
    reqs=slide_reqs(idx,title,bullets,note)
    s=json.dumps(reqs,ensure_ascii=False).replace(f'kol_s{idx}',sid)
    return json.loads(s)

# 1) replace viewpoint2 slides (indices12-14) : delete v4,v5,v6 then insert revenue
batch([{"deleteObject":{"objectId":f"kol_v{i}"}} for i in (4,5,6)])
rev=[
 ("観点2：インフルエンサーの収益を増やす — 発信力を収益に変える",
  ["月間収益＝案件単価×案件数＋継続契約＋成果報酬＋その他収益、の各要素を伸ばす",
   "単価を上げる: 実績データに基づく推奨報酬レンジで安売りを防ぎ、交渉力を高める",
   "件数を増やす: 広告主からの直接オファー＋公募＋AI推薦で接点を拡大",
   "継続率を上げる: 単発実績から月額アンバサダー契約へ、固定収入を積み上げる",
   "収益源を増やす: UGC制作・二次利用・ライブコマースで空き時間も収益化"],
  "収益拡大の方向性は事業設計案。効果は実証実験で検証する。"),
 ("観点2：収益を阻む課題と、プラットフォームの打ち手",
  ["課題: 適正単価が分からず安価受注、案件獲得がDM・紹介依存で収入が不安定",
   "課題: フォロワー数だけで評価され、専門性・販売実績が報酬に反映されない",
   "打ち手: 動画内容のカテゴリ分類×購買実績で市場価値を可視化し単価に反映",
   "打ち手: 契約・請求・入金管理を一元化し、事務時間を制作・追加案件へ回す",
   "打ち手: 早期入金・仮払いで未払いリスクと資金繰りの不安を軽減"],
  "早期入金は収益増ではなく資金効率の改善として区別する。"),
 ("観点2：収益シミュレーション（仮説）",
  ["想定: フォロワー3万人・美容系、現状月収20万円のインフルエンサー",
   "単価適正化＋オファー増＋継続契約＋追加収益で、月収40万円（約2倍）を目指す試算",
   "内訳例: 単発PR単価3万円→4.5万円、月4件→6件、継続契約月8万円を追加",
   "事務時間の削減で受注可能件数が増え、時間当たり収益も向上",
   "収益が安定するほど制作に投資でき、コンテンツ品質と次の単価が上がる"],
  "本提案独自の仮説・試算（2026年）。実績値・収益保証ではない。"),
]
for j,(t,b,n) in enumerate(rev):
    batch(slide_at(f"kol_r{j+1}",12+j,t,b,n))

# 2) viewer slides insert at 15,16,17 (before 好循環)
viewer=[
 ("観点3：視聴者・一般人 — 広告投稿をどう見ているか",
  ["広告表記を見た人の63.0%が「明示する投稿者の方が信頼できる」と回答",
   "PR投稿を見た人の87%が、内容を怪しいと感じた経験あり",
   "不信の要因: 普段の投稿スタイルとの違い、知らないブランドの唐突な紹介",
   "参考になるPR: 実体験・デメリット開示・価格と向き不向きが分かる投稿",
   "広告の乱発と分かりにくい表記は、視聴者離れにつながる（仮説）"],
  "出典: 消費者庁「令和6年版消費者白書」、THECOO調査（2023年、15〜59歳）。対象・設問が異なるため単純比較はしない。"),
 ("観点3：視聴者の信頼を守るマッチング条件",
  ["適合性: 発信カテゴリ×商材×フォロワー層が一致し「なぜこの人か」納得できる",
   "透明性: 冒頭など視認しやすい位置にPR表記、ハッシュタグ末尾に埋めない",
   "適切な頻度: 直近10投稿中広告2件以内を初期目安、連続掲載を避ける（検証用仮説）",
   "真正性: 商品体験期間を設け、本人の言葉でレビューする自由度を確保",
   "整合性: 過去の紹介・競合案件の履歴を確認し、おすすめ基準の一貫性を守る"],
  "頻度基準は実証済みの適正値ではなく、開始時の検証用設定例。ステマ規制は2023年10月施行（消費者庁）。"),
 ("観点3：視聴者視点の評価と炎上回避",
  ["評価スコア例（100点）: 信頼度30・カテゴリ適合25・共感15・有用性15・購入意向への影響15",
   "PR表記の適切さ・虚偽表現の有無は点数とは別に必須審査項目とする",
   "不快感・フォロー解除率が高い場合は推薦順位を引き下げる",
   "炎上回避: 表記審査、カテゴリ適合確認、広告比率管理、表現根拠の確認",
   "発生時: 検知→配信一時停止→三者で事実確認→訂正・説明→審査基準へ反映"],
  "配点は仮説。視聴者調査と実績データで調整する。"),
]
for j,(t,b,n) in enumerate(viewer):
    batch(slide_at(f"kol_w{j+1}",15+j,t,b,n))

# 3) retitle 好循環 slide kol_v7 title+body: delete text and insert
def replace_text(oid, text, size, bold, color):
    return [{"deleteText":{"objectId":oid,"textRange":{"type":"ALL"}}}] + text_reqs(oid,text,size,bold,color)
batch(replace_text("kol_v7_title","3つの視点が噛み合う好循環",24,True,WHITE))
batch(replace_text("kol_v7_body","\n".join("・"+x for x in [
 "視聴者の信頼が守られる → 広告投稿が参考情報として受け入れられ、購買につながる",
 "広告主の利益が増える → 再起用・予算拡大で、インフルエンサーの単価と案件が増える",
 "インフルエンサーの収益が安定する → 制作に投資でき、視聴者が楽しめる質が上がる",
 "取引データの蓄積が分類・推薦・予測精度を高め、三者の成果を底上げする",
 "目指す姿: 広告主が儲かるほど発信者が育ち、視聴者の信頼がその土台になる"]),15.5,False,DARK))

# 4) majority vote slides at 19,20 as table-like native shapes
def table_slide(sid, idx, title, rows, note):
    reqs=[{"createSlide":{"objectId":sid,"insertionIndex":idx,"slideLayoutReference":{"predefinedLayout":"BLANK"}}}]
    reqs.append({"updatePageProperties":{"objectId":sid,"pageProperties":{"pageBackgroundFill":{"solidFill":{"color":{"rgbColor":LIGHT}}}},"fields":"pageBackgroundFill"}})
    reqs.append(shape_req(sid,f"{sid}_band",0,0,W,58,"RECTANGLE",NAVY))
    reqs.append(shape_req(sid,f"{sid}_accent",0,58,W,4,"RECTANGLE",TEAL))
    reqs.append(shape_req(sid,f"{sid}_title",36,10,W-72,40))
    reqs+=text_reqs(f"{sid}_title",title,24,True,WHITE)
    cols=[(36,190),(226,104),(330,104),(434,104),(538,146)]
    y=82
    for r,row in enumerate(rows):
        h=44 if r==0 else 62
        for c,(x,w) in enumerate(cols):
            fill=NAVY if r==0 else (WHITE if r%2 else {"red":0.90,"green":0.94,"blue":0.97})
            reqs.append(shape_req(sid,f"{sid}_c{r}_{c}",x,y,w-4,h,"RECTANGLE",fill))
            reqs.append(shape_req(sid,f"{sid}_t{r}_{c}",x+6,y+4,w-16,h-8))
            reqs+=text_reqs(f"{sid}_t{r}_{c}",row[c],12.5 if r else 13,r==0,WHITE if r==0 else DARK)
        y+=h+4
    reqs.append(shape_req(sid,f"{sid}_note",36,362,W-72,28))
    reqs+=text_reqs(f"{sid}_note",note,9.5,False,GRAY)
    reqs.append(shape_req(sid,f"{sid}_pg",W-70,366,40,24))
    reqs+=text_reqs(f"{sid}_pg",str(idx+1),11,False,GRAY,"END")
    return reqs

rows1=[["論点","広告主","発信者収益","視聴者","多数決・採用方針"],
["PR表記を冒頭で強く明示","賛成（規制対応）","条件付き（目立ちすぎ懸念）","賛成（信頼63%）","2対1で採用：冒頭明示を必須審査に"],
["広告投稿の頻度上限（10投稿中2件）","反対（出稿機会減）","反対（案件数減）","賛成（煩わしさ回避）","1対2で不採用→目安として提示し超過時は推薦順位で調整"],
["単価の決め方（実績連動の推奨レンジ）","賛成（費用対効果）","賛成（安売り防止）","中立","2対0で採用：推奨レンジ提示＋明細開示"]]
batch(table_slide("kol_m1",19,"3観点の多数決（1）：意見が割れた論点と結論",rows1,"賛否は各観点の素材（タスク5・8・9）に基づく整理。頻度上限は割れたため強制せず目安＋推薦調整とした。"))
rows2=[["論点","広告主","発信者収益","視聴者","多数決・採用方針"],
["スコア・評価の公開範囲","賛成（選定材料）","条件付き（低評価の公開懸念）","賛成（信頼の可視化）","2対1で採用：ランクと強みのみ公開、詳細は本人・広告主間"],
["成果報酬の比重を高める","賛成（利益連動）","反対（収入不安定化）","中立","1対1で割れた→固定＋成果のハイブリッド、上限・下限を設定"],
["カテゴリ不適合案件の推薦","条件付き（新規層開拓）","賛成（案件増）","反対（不信・炎上）","1対1で割れた→適合度が低い案件は理由提示付きでのみ推薦"]]
batch(table_slide("kol_m2",20,"3観点の多数決（2）：割れた論点は条件付きで折衷",rows2,"多数決で決まらない論点は、双方の利益を守る条件付き採用とした。運用データで再判定する。"))

# 5) integration slides at 21,22
integ=[
 ("3視点統合案：信頼を土台に、利益と収益を両立させる",
  ["統合コンセプト:「視聴者の信頼を起点に、広告主の利益と発信者の収益を同時に伸ばす」",
   "選定: 動画内容のカテゴリ分類×視聴者信頼スコアで、納得感のある組み合わせだけ推薦",
   "取引: 推奨単価レンジ＋固定・成果ハイブリッド報酬で、双方の利益を一致させる",
   "品質: PR表記の冒頭明示を必須審査とし、頻度は目安＋推薦順位で穏やかに管理",
   "評価: 購買成果（広告主）・収益（発信者）・信頼度（視聴者）の3指標を同時計測"],
  "多数決の方針（表記必須・単価レンジ・評価の部分公開・報酬ハイブリッド）を統合案に反映。"),
 ("3視点統合案：三者が得をする取引の流れ",
  ["広告主: 予測利益を見て発注でき、成果と費用が明細で見える",
   "インフルエンサー: 適正単価と継続契約で収益が安定し、制作に集中できる",
   "視聴者: 広告と分かる形で、信頼できる発信者から参考になる情報が届く",
   "プラットフォーム: 取引手数料は三者の成果に連動し、データ蓄積が精度を高める",
   "まずカテゴリを絞って実証し、3指標（利益・収益・信頼）の因果を検証する"],
  "統合案の効果は仮説。初期実証で3指標を測り、多数決で割れた論点はデータで再判定する。"),
]
for j,(t,b,n) in enumerate(integ):
    batch(slide_at(f"kol_i{j+1}",21+j,t,b,n))
print("done inserts")
