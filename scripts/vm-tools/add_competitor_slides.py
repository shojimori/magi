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
 ("kol_comp1","競合調査：類型ごとの強みと、空白領域",
  "・検索・分析SaaS（Astream／Modash）：発掘・分析は強いが、利益判断と取引・決済は別\n"
  "・公募型（toridori）：投稿の効率化に強み。適合性とレビュー画一化が課題\n"
  "・取引型（Collabstr／CLOUDCASTING）：発注・決済まで一元化。ただし双方手数料で手取りが減る\n"
  "・MCN・代理店（UUUM／Find Model）：育成・企画は手厚いが、中立性と配分の透明性が課題\n"
  "・直接取引：中間コストなし。審査・契約・決済・未払い対応が属人化\n"
  "・空白：増分利益基準の推薦、適正価格の提示、正直レビュー保証、取引データ基盤"),
 ("kol_comp2","必須項目：P0は信頼と取引の土台、AIは後から",
  "・P0（MVP必須）：双方審査・不正対策、KOL検索と基本マッチング（人力併用）\n"
  "・P0：総支払額・手取り・支払日の事前明示、固定＋成果報酬、最低希望報酬\n"
  "・P0：契約管理（二次利用・排他・修正回数）、仮払い・支払保証・返金制度\n"
  "・P0：PR表示・正直レビュー保証、視聴者向け広告透明性ページ（簡易版）、通報・訂正窓口\n"
  "・P0：効果測定（成果定義を事前合意）と納品管理・トラブル対応\n"
  "・P1：相互評価、継続優遇、双方向AIマッチング、ゲーム・配信専門分析\n"
  "・P2：増分利益予測AI、AI収益診断、高度な不正検知・業務自動化"),
 ("kol_comp3","多数決の結論：KOL側0%、正直さが報われる市場へ",
  "・3対0：KOL側手数料0%・広告主負担／正直レビュー保証（低評価で減額禁止）\n"
  "・3対0：双方審査・不正対策／仮払い・支払保証／料金透明性／透明性ページはP0\n"
  "・3対0：AIマッチングはMVP基本＋人力、高度AIはP1/P2\n"
  "・2対1：広告主手数料10〜15%（少数意見：15〜20%で信頼維持費を確保）\n"
  "・2対1：報酬は固定80／成果20を標準とし目的別調整（少数意見：目的別比率表が標準）\n"
  "・KPIは4軸：広告主の増分利益・再発注率／KOLの実質利益・実質時給／視聴者の信頼度・苦情率／運営の限界利益"),
]
reqs=[]
for idx,(sid,title,body) in enumerate(slides):
    reqs.append({"createSlide":{"objectId":sid,"insertionIndex":29+idx,"slideLayoutReference":{"predefinedLayout":"BLANK"}}})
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
    reqs+=text(sid,sid+"_pg",660,366,30,24,str(30+idx),11,color=GRAY,spacing=120,below=0)
# renumber last slide 30 -> 33
reqs.append({"deleteText":{"objectId":"kol_s9_pg","textRange":{"type":"ALL"}}})
reqs.append({"insertText":{"objectId":"kol_s9_pg","insertionIndex":0,"text":"33"}})
batch(reqs)
print("ok")
