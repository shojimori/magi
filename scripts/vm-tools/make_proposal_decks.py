import json, subprocess, uuid
CLI="/opt/hatch/bin/hatch_gws_cli"
def run(*a, inp=None):
    r=subprocess.run([CLI,*a],capture_output=True,text=True)
    if r.returncode: raise SystemExit(r.stdout+r.stderr)
    return json.loads(r.stdout) if r.stdout.strip() else {}
def emu(pt): return int(pt*12700)
def shape(sid,x,y,w,h,fill=None):
    req={"createShape":{"objectId":sid,"shapeType":"RECTANGLE","elementProperties":{"pageObjectId":PAGE,"size":{"width":{"magnitude":emu(w),"unit":"EMU"},"height":{"magnitude":emu(h),"unit":"EMU"}},"transform":{"scaleX":1,"scaleY":1,"translateX":emu(x),"translateY":emu(y),"unit":"EMU"}}}}
    return req
def style(sid,fill,line=None):
    props={"shapeBackgroundFill":{"solidFill":{"color":{"rgbColor":fill}}}}
    fields="shapeBackgroundFill.solidFill.color"
    if line is None:
        props["outline"]={"propertyState":"NOT_RENDERED"}; fields+=",outline.propertyState"
    return {"updateShapeProperties":{"objectId":sid,"shapeProperties":props,"fields":fields}}
def text(sid,x,y,w,h,txt,size,color,bold=False,align="START"):
    reqs=[shape(sid,x,y,w,h),style(sid,{"red":0,"green":0,"blue":0})]
    # transparent bg
    reqs[1]={"updateShapeProperties":{"objectId":sid,"shapeProperties":{"shapeBackgroundFill":{"propertyState":"NOT_RENDERED"},"outline":{"propertyState":"NOT_RENDERED"}},"fields":"shapeBackgroundFill.propertyState,outline.propertyState"}}
    reqs.append({"insertText":{"objectId":sid,"text":txt}})
    reqs.append({"updateTextStyle":{"objectId":sid,"style":{"fontSize":{"magnitude":size,"unit":"PT"},"foregroundColor":{"opaqueColor":{"rgbColor":color}},"bold":bold,"fontFamily":"Noto Sans JP"},"textRange":{"type":"ALL"},"fields":"fontSize,foregroundColor,bold,fontFamily"}})
    reqs.append({"updateParagraphStyle":{"objectId":sid,"style":{"alignment":align,"lineSpacing":130,"spaceBelow":{"magnitude":6,"unit":"PT"}},"textRange":{"type":"ALL"},"fields":"alignment,lineSpacing,spaceBelow"}})
    return reqs

NAVY={"red":0.07,"green":0.11,"blue":0.22}; WHITE={"red":1,"green":1,"blue":1}; GOLD={"red":0.85,"green":0.65,"blue":0.25}; LIGHT={"red":0.88,"green":0.90,"blue":0.95}
PAGE=None
def make(title,slides):
    global PAGE
    pres=run("slides","presentations","create","--json",json.dumps({"title":title}))
    pid=pres["presentationId"]
    # get first slide id
    got=run("slides","presentations","get","--params",json.dumps({"presentationId":pid}))
    first=got["slides"][0]["objectId"]
    reqs=[]
    page_ids=[]
    for i in range(len(slides)):
        sid=f"s{i}_{uuid.uuid4().hex[:8]}"; page_ids.append(sid)
        reqs.append({"createSlide":{"objectId":sid,"insertionIndex":i,"slideLayoutReference":{"predefinedLayout":"BLANK"}}})
    reqs.append({"deleteObject":{"objectId":first}})
    run("slides","presentations","batchUpdate","--params",json.dumps({"presentationId":pid}),"--json",json.dumps({"requests":reqs}))
    for idx,(t,body) in enumerate(slides):
        PAGE=page_ids[idx]; reqs=[]
        bg=f"bgbox{idx}"; reqs+=[shape(bg,0,0,720,405),style(bg,NAVY)]
        bar=f"barbox{idx}"; reqs+=[shape(bar,48,idx==0 and 150 or 62,64,5),style(bar,GOLD)]
        if idx==0:
            reqs+=text(f"title{idx}",48,170,624,90,t,36,WHITE,True)
            reqs+=text(f"body{idx}",48,270,624,80,body,18,LIGHT)
        else:
            reqs+=text(f"title{idx}",48,78,624,50,t,28,WHITE,True)
            reqs+=text(f"body{idx}",48,145,624,220,body,17,LIGHT)
        reqs+=text(f"numbr{idx}",640,365,40,24,str(idx+1),11,LIGHT,False,"END")
        run("slides","presentations","batchUpdate","--params",json.dumps({"presentationId":pid}),"--json",json.dumps({"requests":reqs}))
    # move to MRD
    f=run("drive","files","get","--params",json.dumps({"fileId":pid,"fields":"id,parents,webViewLink"}))
    parents=",".join(f.get("parents",[]))
    params={"fileId":pid,"addParents":"0AL1AevwnojszUk9PVA","supportsAllDrives":True}
    if parents: params["removeParents"]=parents
    run("drive","files","update","--params",json.dumps(params),"--json","{}")
    got=run("slides","presentations","get","--params",json.dumps({"presentationId":pid}))
    txt=[]; imgs=0
    for s in got["slides"]:
        for e in s.get("pageElements",[]):
            if "image" in e: imgs+=1
            sh=e.get("shape",{})
            for te in sh.get("text",{}).get("textElements",[]):
                c=te.get("textRun",{}).get("content","")
                if c: txt.append(c)
    print(title, pid, len(got["slides"]), "images",imgs, "MAGI" in "".join(txt))
    print(f"https://docs.google.com/presentation/d/{pid}/edit")
    return pid

deck1=[
("量産テンプレート企画書","完成した1本をテンプレートに。\n次の10本は、表を埋めるだけ。"),
("課題","・店舗別・商品別・日付別の動画を、毎回ほぼ同じ内容で作り直している\n・価格や商品名の変更が、字幕・テロップ・ナレーションに散らばる\n・手作業のコピーと再生成で、時間も費用も読みにくい"),
("提案","完成済みコンテンツを後付けでテンプレート化し、\n差し替え項目を表に入力して一括量産する。\n\n新規制作時に変数設計は要求しない。"),
("使い方（3ステップ）","1. 完成作品で「テンプレート化」\n2. 差し替え候補（文字・字幕・読み上げ・画像）を確認して確定\n3. 表に貼り付け、差分と費用を確認して一括生成"),
("差し替え項目","・商品名／価格／日付／店舗名／自由文字\n・表示書式と読みを分離（例：1,980円／せんきゅうひゃくはちじゅうえん）\n・画面文字・テロップ・字幕・ナレーションへ連動\n・商品画像は独立レイヤー1枠から開始"),
("量産の仕様","・1回最大10本\n・表編集＋複数行貼り付け＋共通値\n・映像は固定し、変更区間の音声だけ再生成\n・失敗した行だけ再実行（成功分は保持）"),
("安全装置","・原本は不変、版を固定、復元可能\n・実行前に費用見積もりと総額上限を表示\n・必須値・文字あふれ・画像欠落・音声尺超過を事前検証\n・未解決の項目がある作品は出力しない"),
("対象顧客","・広告代理店／制作会社\n・多店舗チェーン\n・EC・通販\n・ゲーム運営など、反復量産の需要がある顧客"),
("見積もりと価格仮説","・開発：60〜95人日（12〜19人週）\n・最初の5人日で成立性調査を行い、再見積もり\n・価格仮説：月額追加9,800〜19,800円＋生成従量費\n・有償試験導入で支払意思を検証する"),
("受け入れ・撤退基準","・テンプレート化：中央値5分以内\n・10本の実作業30分以内、手作業比60%以上削減\n・重大事故（誤商品・価格不一致・原本破損・二重課金）は0件\n・削減30%未満、または有償導入2社未満なら縮小を検討"),
("次の一手","最初の5人日の成立性調査から着手する。\n\n・編集構造と字幕／音声の対応確認\n・画像レイヤーの識別可否\n・既存基盤の流用可否と見積もり確定"),
]
deck2=[
("機能アイディア企画書集","使えそうなアイディアを、企画として並べる。"),
("連動修正","価格・商品名・日付を一度変えると、テロップ・字幕・ナレーションがまとめて更新される。\n承認済みの映像・人物・背景・BGMは再生成せず保持する。\n量産テンプレートの内部基盤としても使える。"),
("公開前事故チェック","書き出し前に、旧価格の残存、字幕とナレーションの不一致、必須表示の欠落を検出する。\n公開後の差し替え事故を防ぐ、品質保証の売りになる。"),
("尺ぴったり編集","指定尺（例：30秒）に、カット割りとセリフを自動で収める。\n尺超過や間延びを事前に警告し、納品条件に合わせやすくする。"),
("並行実装と比較","同じ課題を複数の担当へ並行に投げ、差分とテスト結果を並べて比較し、良い方を採用する。\n作業ごとに隔離し、互いの変更を壊さない。"),
("差分への注釈差し戻し","変更差分の行にコメントを付け、そのまま修正指示として担当へ戻す。\n検収の往復を短くし、指摘の取りこぼしを減らす。"),
("判断待ちキュー","承認・質問・完了・メンションを一か所に集め、件数で知らせる。\n「自分が判断すべきもの」が分散しない。"),
("要素ピッカー","プレビュー画面の要素をクリックし、その構造情報と切り抜きを指示に添付する。\n見た目修正の精度が上がる。"),
("記憶検索と候補提示","過去の決定や知識を検索でき、作業開始時に関連候補を最大3件提示する。\n採用は人間が選び、未選択の自動注入はしない。"),
("実行中への割り込み","実行中の作業へ、追加指示を差し込む／まとめる／次へ回す／中断するを選べる。\n長時間作業の手戻りを減らす。"),
("見回り通知","定期的に状況を見回り、必要なときだけ知らせる。何もなければ無言。\n予算上限付きで、通知疲れを避ける。"),
("実行承認と点検","危険な操作は所有者へ承認を転送し、設定全体を一括点検する仕組みを用意する。\n安全と運用の見通しを両立する。"),
("進め方","各アイディアは、効果の実測を条件に段階導入する。\n\n・まず小さく試す\n・時間削減と事故率で判定する\n・効かないものは標準機能へ降ろすか、やめる"),
]
make("量産テンプレート企画書",deck1)
make("機能アイディア企画書集",deck2)
