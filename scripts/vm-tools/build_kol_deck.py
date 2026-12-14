#!/usr/bin/env python3
# Build KOL matching proposal slides: native text only, no images.
import json, subprocess, sys

PRES = "1rp1w-DzTT5A9Z5o-Qvv-9Vm8AhaUjJqfzJpEvaxQmq0"
CLI = "/opt/hatch/bin/hatch_gws_cli"
EMU_PT = 12700
W, H = 720, 405  # pt, 16:9

NAVY = {"red": 0.07, "green": 0.16, "blue": 0.30}
TEAL = {"red": 0.0, "green": 0.55, "blue": 0.55}
LIGHT = {"red": 0.94, "green": 0.96, "blue": 0.98}
WHITE = {"red": 1, "green": 1, "blue": 1}
DARK = {"red": 0.15, "green": 0.17, "blue": 0.20}
GRAY = {"red": 0.45, "green": 0.48, "blue": 0.52}

def pt(v):
    return {"magnitude": v * EMU_PT, "unit": "EMU"}

def shape_req(slide_id, oid, x, y, w, h, shape="TEXT_BOX", fill=None):
    props = {}
    if fill:
        props["shapeBackgroundFill"] = {"solidFill": {"color": {"rgbColor": fill}}}
        props["outline"] = {"propertyState": "NOT_RENDERED"}
    req = {"createShape": {
        "objectId": oid, "shapeType": shape,
        "elementProperties": {"pageObjectId": slide_id,
            "size": {"width": pt(w), "height": pt(h)},
            "transform": {"scaleX": 1, "scaleY": 1, "translateX": x * EMU_PT,
                          "translateY": y * EMU_PT, "unit": "EMU"}}}}
    return req

def text_reqs(oid, text, size=16, bold=False, color=DARK, align="START"):
    return [
        {"insertText": {"objectId": oid, "insertionIndex": 0, "text": text}},
        {"updateTextStyle": {"objectId": oid, "textRange": {"type": "ALL"},
            "style": {"fontSize": {"magnitude": size, "unit": "PT"}, "bold": bold,
                      "foregroundColor": {"opaqueColor": {"rgbColor": color}},
                      "fontFamily": "Noto Sans JP"},
            "fields": "fontSize,bold,foregroundColor,fontFamily"}},
        {"updateParagraphStyle": {"objectId": oid, "textRange": {"type": "ALL"},
            "style": {"alignment": align, "lineSpacing": 130,
                      "spaceBelow": {"magnitude": 6, "unit": "PT"}},
            "fields": "alignment,lineSpacing,spaceBelow"}},
    ]

def slide_reqs(idx, title, bullets, note=None):
    sid = f"kol_s{idx}"
    reqs = [{"createSlide": {"objectId": sid, "insertionIndex": idx,
                             "slideLayoutReference": {"predefinedLayout": "BLANK"}}}]
    # background
    reqs.append({"updatePageProperties": {"objectId": sid,
        "pageProperties": {"pageBackgroundFill": {"solidFill": {"color": {"rgbColor": LIGHT}}}},
        "fields": "pageBackgroundFill"}})
    # title band
    reqs.append(shape_req(sid, f"{sid}_band", 0, 0, W, 58, "RECTANGLE", NAVY))
    reqs.append(shape_req(sid, f"{sid}_accent", 0, 58, W, 4, "RECTANGLE", TEAL))
    reqs.append(shape_req(sid, f"{sid}_title", 36, 10, W - 72, 40))
    reqs += text_reqs(f"{sid}_title", title, 24, True, WHITE)
    # body card
    reqs.append(shape_req(sid, f"{sid}_card", 36, 82, W - 72, 268, "ROUND_RECTANGLE", WHITE))
    reqs.append(shape_req(sid, f"{sid}_body", 60, 100, W - 120, 240))
    body = "\n".join("・" + b for b in bullets)
    reqs += text_reqs(f"{sid}_body", body, 15.5, False, DARK)
    if note:
        reqs.append(shape_req(sid, f"{sid}_note", 36, 362, W - 72, 28))
        reqs += text_reqs(f"{sid}_note", note, 9.5, False, GRAY)
    # page number
    reqs.append(shape_req(sid, f"{sid}_pg", W - 70, 366, 40, 24))
    reqs += text_reqs(f"{sid}_pg", str(idx + 1), 11, False, GRAY, "END")
    return reqs

def batch(reqs):
    body = json.dumps({"requests": reqs}, ensure_ascii=False)
    r = subprocess.run([CLI, "slides", "presentations", "batchUpdate",
                        "--params", json.dumps({"presentationId": PRES}),
                        "--json", body], capture_output=True, text=True)
    print(r.stdout[:500], r.stderr[:500])
    if r.returncode != 0:
        sys.exit(1)

if __name__ == "__main__":
    slides = json.load(open(sys.argv[1], encoding="utf-8"))
    for i, s in enumerate(slides, start=1):
        batch(slide_reqs(i, s["title"], s["bullets"], s.get("note")))
        print("slide", i, s["title"], "done")
