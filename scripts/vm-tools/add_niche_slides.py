#!/usr/bin/env python3
import json, subprocess, sys
PRES="1rp1w-DzTT5A9Z5o-Qvv-9Vm8AhaUjJqfzJpEvaxQmq0"
CLI="/opt/hatch/bin/hatch_gws_cli"; EMU=12700
def C(h): h=h.lstrip('#'); return {"red":int(h[0:2],16)/255,"green":int(h[2:4],16)/255,"blue":int(h[4:6],16)/255}
INK=C("1B2333"); CYAN=C("00C2A8"); BG=C("F4F6FA"); WHITE=C("FFFFFF"); GRAY=C("6B7484"); LINE=C("DCE2EC")
def pt(v): return {"magnitude":v*EMU,"unit":"EMU"}
def batch(reqs):
    r=subprocess.run([CLI,"slides","presentations","batchUpdate","--params",json.dumps({"presentationId":PRES}),"--json",json.dumps({"requests":reqs},ensure_ascii=False)],capture_output=True,text=True)
    if r.returncode!=0: print(r.stdout[:1000],r.stderr[:1000]); sys.exit(1)
def shape(sid,oid,x,y,w,h,fill,outline=None,typ="RECTANGLE"):
    reqs=[{"createShape":{"objectId":oid,"shapeType":typ,"elementProperties":{"pageObjectId":sid,"size":{"width":pt(w),"height":pt(h)},"transform":{"scaleX":1,"scaleY":1,"translateX":x*EMU,"translateY":y*EMU,"unit":"EMU"}}}}]
    props={"shapeBackgroundFill":{"solidFill":{"color":{"rgbColor":fill}}}}
    if outline is None: props["outline"]={"propertyState":"NOT_RENDERED"}
    else: props["outline"]={"outlineFill":{"solidFill":{"color":{"rgbColor":outline}}},"weight":pt(1)}
    reqs.append({"updateShapeProperties":{"objectId":oid,"shapeProperties":props,"fields":"shapeBackgroundFill,outline"}})
    return reqs
def text(sid,oid,x,y,w,h,content,size,bold=False,color=INK,spacing=150,below=8):
    reqs=shape(sid,oid,x,y,w,h,WHITE,typ="TEXT_BOX")
    # remove fill/outline for textbox
    reqs[1]={"updateShapeProperties":{"objectId":oid,"shapeProperties":{"shapeBackgroundFill":{"propertyState":"NOT_RENDERED"},"outline":{"propertyState":"NOT_RENDERED"}},"fields":"shapeBackgroundFill,outline"}}
    reqs.append({"insertText":{"objectId":oid,"insertionIndex":0,"text":content}})
    reqs.append({"updateTextStyle":{"objectId":oid,"textRange":{"type":"ALL"},"style":{"fontSize":{"magnitude":size,"unit":"PT"},"bold":bold,"foregroundColor":{"opaqueColor":{"rgbColor":color}},"fontFamily":"Noto Sans JP"},"fields":"fontSize,bold,foregroundColor,fontFamily"}})
    reqs.append({"updateParagraphStyle":{"objectId":oid,"textRange":{"type":"ALL"},"style":{"alignment":"START","lineSpacing":spacing,"spaceBelow":{"magnitude":below,"unit":"PT"}},"fields":"alignment,lineSpacing,spaceBelow"}})
    return reqs

slides=[
 ("kol_niche1","潜在ニーズ：購入前の不安が大きい市場を狙う",
  "・未充足ニーズ：利益が出たか分からない／フォロワー数で売れない／専門性が評価されない\n"
  "・視聴者の不満：良い部分しか紹介されない、同年代・同肌質のレビューが少ない\n"
  "・有望ニッチ1位：40〜60代×肌質別ブランドコスメ長期レビュー（初期主軸）\n"
  "・2位：インディー・旧作ゲーム発掘／海外ゲーム日本参入（初期並行）\n"
  "・3位：地方・中小企業×地域密着KOL（初期限定実証→中期拡大）\n"
  "・4位：専門職KOL×BtoB（二軸近接のみ実証）／5位：海外向け日本ブランドPR（中期）"),
 ("kol_niche2","ニッチ評価と掘り起こし：実証を必須工程に",
  "・評価の統合重み：継続性30／信頼25／単価・利益率20／競合の少なさ15／市場規模10\n"
  "・信頼の足切り：広告明示・利益相反開示・否定的評価の自由。未達は総合点によらず除外\n"
  "・採用条件：増分利益の黒字化見込み。再生数・フォロワー数だけで評価しない\n"
  "・掘り起こし順：失注理由→返品理由→コメント分析→検索分析→小規模有償実証\n"
  "・実証枠は予算上限10%、3か月後に拡大・撤退を判定\n"
  "・共通KPI：継続出稿率／実質時給・継続受注率／満足度・返品率／案件粗利"),
 ("kol_niche3","多数決の結論：配分60/30/10、非購入価値も評価する",
  "・3対0：初期配分はコスメ60%／ゲーム30%／実証10%（60/40は不採用）\n"
  "・3対0：評価統合重み（継続30/信頼25/単価20/競合15/市場10）を採用\n"
  "・3対0：「買わなくてよかった」視聴者利益も評価（ミスマッチ・返品削減で三方に還元）\n"
  "・3対0：BtoB専門職の初期限定実証は二軸近接のみ\n"
  "・条件：購入回避数自体の最大化は避け、返品率・信頼度と併せて検証\n"
  "・数値・配分は設計仮説。実証データで再判定する"),
]
reqs=[]
for idx,(sid,title,body) in enumerate(slides):
    reqs.append({"createSlide":{"objectId":sid,"insertionIndex":32+idx,"slideLayoutReference":{"predefinedLayout":"BLANK"}}})
batch(reqs)
reqs=[]
for idx,(sid,title,body) in enumerate(slides):
    reqs+=shape(sid,sid+"_bg",0,0,720,405,BG)
    reqs+=shape(sid,sid+"_line",0,0,720,5,CYAN)
    reqs+=shape(sid,sid+"_bar",40,34,6,44,CYAN)
    reqs+=text(sid,sid+"_title",58,34,620,52,title,22,bold=True,spacing=120,below=0)
    reqs+=shape(sid,sid+"_card",40,102,640,252,WHITE,outline=LINE)
    reqs+=shape(sid,sid+"_strip",40,102,6,252,CYAN)
    reqs+=text(sid,sid+"_body",66,120,592,220,body,14.5)
    reqs+=text(sid,sid+"_note",40,366,560,24,"MAGI（マギ）3視点・3ラウンド議論の統合案",10,color=GRAY,spacing=120,below=0)
    reqs+=text(sid,sid+"_pg",660,366,30,24,str(33+idx),11,color=GRAY,spacing=120,below=0)
# renumber last slide 30 -> 33
reqs.append({"deleteText":{"objectId":"kol_s9_pg","textRange":{"type":"ALL"}}})
reqs.append({"insertText":{"objectId":"kol_s9_pg","insertionIndex":0,"text":"36"}})
batch(reqs)
print("ok")
