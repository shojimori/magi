#!/usr/bin/env python3
# Restyle KOL deck in place: style only, no text changes, no images.
import json, subprocess, sys

PRES = "1rp1w-DzTT5A9Z5o-Qvv-9Vm8AhaUjJqfzJpEvaxQmq0"
CLI = "/opt/hatch/bin/hatch_gws_cli"
EMU = 12700
W, H = 720, 405

def C(hexs):
    h = hexs.lstrip('#')
    return {"red": int(h[0:2],16)/255, "green": int(h[2:4],16)/255, "blue": int(h[4:6],16)/255}

INK    = C("0B1226")   # deep navy
NAVY   = C("16265C")
CYAN   = C("00C2A8")   # base accent
BLUE   = C("2563EB")   # viewpoint 1 advertiser
ORANGE = C("F26B1D")   # viewpoint 2 influencer
GREEN  = C("0E9F6E")   # viewpoint 3 viewer
VIOLET = C("7C3AED")   # majority / integration
GOLD   = C("E8A317")
BG     = C("F4F6FA")
WHITE  = C("FFFFFF")
DARK   = C("1B2333")
GRAY   = C("6B7484")
LINE   = C("DCE2EC")
ROWALT = C("EEF2F8")
CONCL  = C("F1EAFE")

def pt(v): return {"magnitude": v*EMU, "unit": "EMU"}

def fill_req(oid, color, outline=None):
    props = {"shapeBackgroundFill": {"solidFill": {"color": {"rgbColor": color}}}}
    fields = "shapeBackgroundFill"
    if outline is None:
        props["outline"] = {"propertyState": "NOT_RENDERED"}
    else:
        props["outline"] = {"outlineFill": {"solidFill": {"color": {"rgbColor": outline}}},
                            "weight": pt(1)}
    fields += ",outline"
    return {"updateShapeProperties": {"objectId": oid, "shapeProperties": props, "fields": fields}}

def move_req(oid, x, y, sx=1, sy=1):
    return {"updatePageElementTransform": {"objectId": oid, "applyMode": "ABSOLUTE",
        "transform": {"scaleX": sx, "scaleY": sy, "translateX": x*EMU, "translateY": y*EMU, "unit": "EMU"}}}

def text_style(oid, size, bold, color, spacing=140, below=8, align="START"):
    return [
        {"updateTextStyle": {"objectId": oid, "textRange": {"type": "ALL"},
            "style": {"fontSize": {"magnitude": size, "unit": "PT"}, "bold": bold,
                      "foregroundColor": {"opaqueColor": {"rgbColor": color}},
                      "fontFamily": "Noto Sans JP"},
            "fields": "fontSize,bold,foregroundColor,fontFamily"}},
        {"updateParagraphStyle": {"objectId": oid, "textRange": {"type": "ALL"},
            "style": {"alignment": align, "lineSpacing": spacing,
                      "spaceBelow": {"magnitude": below, "unit": "PT"}},
            "fields": "alignment,lineSpacing,spaceBelow"}},
    ]

def shape_req(slide_id, oid, x, y, w, h, shape="RECTANGLE", fill=None, rot=0):
    tr = {"scaleX": 1, "scaleY": 1, "translateX": x*EMU, "translateY": y*EMU, "unit": "EMU"}
    if rot:
        import math
        r = math.radians(rot)
        tr.update({"scaleX": math.cos(r), "shearX": -math.sin(r),
                   "shearY": math.sin(r), "scaleY": math.cos(r)})
    return {"createShape": {"objectId": oid, "shapeType": shape,
        "elementProperties": {"pageObjectId": slide_id,
            "size": {"width": pt(w), "height": pt(h)}, "transform": tr}}}

def batch(reqs):
    body = json.dumps({"requests": reqs}, ensure_ascii=False)
    r = subprocess.run([CLI, "slides", "presentations", "batchUpdate",
                        "--params", json.dumps({"presentationId": PRES}),
                        "--json", body], capture_output=True, text=True)
    if r.returncode != 0:
        print(r.stdout[:800], r.stderr[:800]); sys.exit(1)
    return r

def get_deck():
    r = subprocess.run([CLI, "slides", "presentations", "get",
                        "--params", json.dumps({"presentationId": PRES})],
                       capture_output=True, text=True)
    return json.loads(r.stdout)

deck = get_deck()
slides = deck["slides"]
assert len(slides) == 24, len(slides)

def section_color(idx, title):
    if title.startswith("観点1"): return BLUE
    if title.startswith("観点2"): return ORANGE
    if title.startswith("観点3"): return GREEN
    if "多数決" in title: return VIOLET
    if "統合案" in title or "好循環" in title: return GOLD
    return CYAN

# ---------- cover ----------
reqs = [{"updatePageProperties": {"objectId": "p",
    "pageProperties": {"pageBackgroundFill": {"solidFill": {"color": {"rgbColor": INK}}}},
    "fields": "pageBackgroundFill"}}]
# geometric decor (native shapes, no text)
decor = [
    ("cov_ring1", 520, -90, 300, 300, "DONUT", NAVY),
    ("cov_ring2", 585, -25, 170, 170, "DONUT", C("1D3A7A")),
    ("cov_dot1", 640, 250, 18, 18, "ELLIPSE", CYAN),
    ("cov_dot2", 596, 292, 10, 10, "ELLIPSE", GOLD),
    ("cov_dot3", 672, 306, 8, 8, "ELLIPSE", BLUE),
    ("cov_bar", 56, 84, 64, 6, "RECTANGLE", CYAN),
    ("cov_bar2", 56, 352, 608, 2, "RECTANGLE", C("26355E")),
    ("cov_sq", 500, 300, 26, 26, "RECTANGLE", C("1D3A7A")),
]
existing = {e["objectId"] for sl in slides for e in sl.get("pageElements", [])}
for oid, x, y, w, h, shp, col in decor:
    if oid not in existing:
        reqs.append(shape_req("p", oid, x, y, w, h, shp, col))
    reqs.append(fill_req(oid, col))
reqs.append({"updatePageElementsZOrder": {
    "pageElementObjectIds": [d[0] for d in decor], "operation": "SEND_TO_BACK"}})
# title / subtitle: original size 3000000 EMU = 236.2pt square
base = 3000000/EMU
reqs.append(move_req("i0", 54, 104, 500/base, 150/base))
reqs += text_style("i0", 40, True, WHITE, spacing=125, below=2)
reqs.append(move_req("i1", 56, 272, 520/base, 40/base))
reqs += text_style("i1", 16, False, C("9FE8DB"), spacing=140, below=0)
batch(reqs)
print("cover done")

# ---------- body slides ----------
for idx, s in enumerate(slides):
    if idx == 0:
        continue
    sid = s["objectId"]
    els = {e["objectId"]: e for e in s.get("pageElements", [])}
    def text_of(oid):
        e = els.get(oid, {})
        return "".join(te.get("textRun", {}).get("content", "")
                       for te in e.get("shape", {}).get("text", {}).get("textElements", []))
    title = text_of(f"{sid}_title").strip()
    accent = section_color(idx, title)
    dark_card = ("統合案" in title) or (idx == 23)
    reqs = [{"updatePageProperties": {"objectId": sid,
        "pageProperties": {"pageBackgroundFill": {"solidFill": {"color": {"rgbColor": BG}}}},
        "fields": "pageBackgroundFill"}}]
    # band -> slim top line in section color; accent -> vertical bar by title
    if f"{sid}_band" in els:
        reqs.append(move_req(f"{sid}_band", 0, 0, 720/base, 5/base))
        reqs.append(fill_req(f"{sid}_band", accent))
    if f"{sid}_accent" in els:
        # original accent: 720x4 at y58 -> scale to 6x36 at (36,26)
        reqs.append(move_req(f"{sid}_accent", 36, 26, 6/base, 36/base))
        reqs.append(fill_req(f"{sid}_accent", accent))
    if f"{sid}_title" in els:
        reqs.append(move_req(f"{sid}_title", 56, 22, 628/base, 40/base))
        tsize = 23 if len(title) <= 30 else 20
        reqs += text_style(f"{sid}_title", tsize, True, INK, spacing=120, below=0)
    if f"{sid}_card" in els:
        reqs.append(move_req(f"{sid}_card", 36, 84, 648/base, 266/base))
        reqs.append(fill_req(f"{sid}_card", INK if dark_card else WHITE,
                             None if dark_card else LINE))
        # left strip on card
        strip = f"{sid}_strip"
        if strip not in els:
            reqs.append(shape_req(sid, strip, 36, 84, 6, 266, "RECTANGLE", accent))
        reqs.append(fill_req(strip, accent))
    if f"{sid}_body" in els:
        reqs.append(move_req(f"{sid}_body", 64, 104, 592/base, 236/base))
        reqs += text_style(f"{sid}_body", 15, False,
                           WHITE if dark_card else DARK, spacing=150, below=11)
    if f"{sid}_note" in els:
        reqs += text_style(f"{sid}_note", 9, False, GRAY, spacing=125, below=0)
    if f"{sid}_pg" in els:
        reqs += text_style(f"{sid}_pg", 11, True, accent, spacing=100, below=0, align="END")
    # majority tables
    if sid in ("kol_m1", "kol_m2"):
        col_colors = [INK, BLUE, ORANGE, GREEN, VIOLET]
        for r in range(4):
            for c in range(5):
                cell, txt = f"{sid}_c{r}_{c}", f"{sid}_t{r}_{c}"
                if cell not in els:
                    continue
                if r == 0:
                    reqs.append(fill_req(cell, col_colors[c]))
                    reqs += text_style(txt, 13, True, WHITE, spacing=115, below=0)
                else:
                    fill = CONCL if c == 4 else (WHITE if r % 2 else ROWALT)
                    reqs.append(fill_req(cell, fill, LINE))
                    reqs += text_style(txt, 12.5, c in (0, 4),
                                       VIOLET if c == 4 else DARK, spacing=125, below=0)
    batch(reqs)
    print(idx+1, sid, title[:30], "done")
print("ALL DONE")
