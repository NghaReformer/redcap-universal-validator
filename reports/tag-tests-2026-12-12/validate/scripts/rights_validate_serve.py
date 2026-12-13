"""The stand-in form of rights_validate_browser.py in any browser: http://127.0.0.1:8917/<page>
  python tests/rights_validate_serve.py
Pages: small, readonly, survey, far, barred, n50, n500, n2000, pool, camera pages csp and nocam.
The page's own clock readings are in window.__t (parse, first run)."""
import http.server, json, os, re, sys, urllib.parse
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import rights_validate_browser as U
from rights_validate_algorithms import ALG, A36
G, B = "FC1-0589C", "FC1-0589D"
def F(ann="@UVALIDATE", **k): return {"form": "t_main", "ann": ann, **k}
def R(form="130", other="130"): return {"user": "clerk", "rights": {"forms": {"t_main": form, "t_secret": other}, "group_id": None}}
HARD = '@UVALIDATE={"blockSave":"hard"}'
SMALL = {"record_id": F(""), "sid": F(HARD), "fid": F('@UVALIDATE={"pattern":"FC[0-9]-[0-9]{4}[A-Z]","blockSave":"hard"}'), "pool": F('@UVALIDATE={"type":"pooled","idLengths":[8]}'), "npool": F('@UVALIDATE={"type":"pooled","idLengths":[8],"expectedIds":3}', type="notes"),
         "lim": F("@CHARLIMIT=6 @UVALIDATE"), "ro": F("@READONLY " + HARD), "off": F('@UVALIDATE={"scan":false}'), "other": F("")}
def many(n): return {"record_id": F(""), **{f"id{i}": F('@UVALIDATE={"pattern":"FC[0-9]-[0-9]{4}[A-Z]","blockSave":"hard"}' if i % 2 else HARD) for i in range(n)}}
FAR = {"record_id": F(""), "sid": F('@UVALIDATE={"when":"[kind]=\'1\'","blockSave":"hard"}'), "mix": F('@UVALIDATE={"when":"[kind]=[flag]","blockSave":"hard"}'), "flag": F(""), "kind": {"form": "t_secret", "ann": ""}}
FARD = {"1": {"351": {"kind": "1", "flag": "1"}}}
vals = lambda n, v: {"1": {"351": {f"id{i}": v for i in range(n)}}}
P = {"small": (SMALL, {}), "readonly": (SMALL, {"readonly_form": True, "data": {"1": {"351": {"sid": B, "ro": B}}}, "opts": R("129")}), "survey": (SMALL, {"survey": True}), "far": (FAR, {"data": FARD, "opts": R()}), "barred": (FAR, {"data": FARD, "opts": R(other="128")}),
     **{f"n{n}": (many(n), {"data": vals(n, G)}) for n in (50, 500, 2000)}, "pool": ({"record_id": F(""), "box": F('@UVALIDATE={"type":"pooled"}', type="notes"), "box8": F('@UVALIDATE={"type":"pooled","idLengths":[8]}', type="notes"), "one": F('@UVALIDATE={"algorithm":"none","pattern":"(?:[A-Z]+[A-Z]{2,9}[A-Z]+[A-Z]{2,9}[A-Z]+)-"}')}, {}),
     "html": ({"record_id": F(""), "sid": F('@UVALIDATE={"blockSave":"hard","note":"<i>hint</i><img src=x onerror=__xss=2>"}', label='Tube <b>no</b> <img src=x onerror="window.__xss=3"> \'"&'),
              "two": F(HARD, label="Sample ID of the second tube"), "cas": F('@UVALIDATE={"caseSensitive":true}'), "nl": F(HARD, type="notes"), "dft": F('@UVALIDATE @DEFAULT="FC1-0589D"'), "hid": F("@HIDDEN " + HARD)}, {}),
     "var": ({"record_id": F(""), "v": F('@UVALIDATE={"algorithm":"none","pattern":"[A-Z]{2,3}T[0-9]{4}","blockSave":"hard"}')}, {}),
     "htmls": None, "csp": (SMALL, {"csp": "default-src 'self' 'unsafe-inline'; img-src 'self' data:"}), "nopolicy": (SMALL, {"pp": "camera=()"})}
P["htmls"] = (P["html"][0], {"survey": True, "data": {"1": {"351": {"sid": "<script>__xss=4</script>", "hid": B}}}}); P["html"] = (P["html"][0], {"data": P["htmls"][1]["data"]})
CLOCK = "<script>window.__t = {start: performance.now()}; addEventListener('DOMContentLoaded', () => { window.__t.ready = performance.now(); }); addEventListener('load', () => { window.__t.load = performance.now(); });</script>"
# __camera("refused"|"none"|"busy"|"never") or __camera(["text", ...], cams): a camera that shows QR codes of these texts
CAM = """<script>window.__asks = []; window.__stopped = 0; function __camera(what, cams) { const md = navigator.mediaDevices, n = cams || 1;
 md.enumerateDevices = async () => Array.from({length: what === 'none' ? 0 : n}, (_, i) => ({kind: 'videoinput', deviceId: 'cam' + i, label: i ? 'Back' : 'Front', groupId: 'g' + i}));
 md.getUserMedia = async c => { __asks.push(JSON.stringify(c)); const E = (x, m) => { throw new DOMException(m || x, x); };
  if (what === 'refused') E('NotAllowedError'); if (what === 'none') E('NotFoundError'); if (what === 'busy') E('NotReadableError'); if (what === 'never') return new Promise(() => {});
  const cv = document.createElement('canvas'); cv.width = 640; cv.height = 480; const g = cv.getContext('2d'); window.__show = what;
  const ims = {}; const draw = () => { g.fillStyle = '#fff'; g.fillRect(0, 0, 640, 480); const t = window.__show; t.forEach((x, i) => { if (!ims[x]) { ims[x] = new Image(); ims[x].src = '/qr?' + encodeURIComponent(x); }
   const w = t.length > 1 ? 180 : 260; if (ims[x].complete) g.drawImage(ims[x], t.length > 1 ? 130 + i * 200 : 190, t.length > 1 ? 150 : 110, w, w); }); };
  draw(); const k = setInterval(draw, 50), s = cv.captureStream(20); s.getTracks().forEach(t => { const stop = t.stop.bind(t); t.stop = () => { __stopped++; clearInterval(k); stop(); }; }); return s; }; }</script>"""
def qr(text):
    import io, segno
    b = io.BytesIO(); segno.make(text, error="m", micro=False).save(b, kind="png", scale=8, border=4); return b.getvalue()
class H(http.server.BaseHTTPRequestHandler):
    asked = []
    def log_message(self, *a): pass
    def send(self, body, type_="text/html; charset=utf-8", code=200, **h):
        self.send_response(code); self.send_header("Content-Type", type_); self.send_header("Cache-Control", "no-store")
        for k, v in h.items(): self.send_header(k.replace("_", "-"), v)
        self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body)
    def do_GET(self):
        path = urllib.parse.urlparse(self.path).path; H.asked.append(path)
        if path.startswith("/x/"):
            f = os.path.join(U.ROOT, *path[3:].split("/"))
            if ".." in path or not os.path.isfile(f): return self.send(b"", code=404)
            return self.send(open(f, "rb").read(), "application/wasm" if f.endswith(".wasm") else "text/javascript")
        if path == "/speed.js": return self.send(open(os.path.join(U.ROOT, "tests", "rights_validate_speed.js"), "rb").read(), "text/javascript")
        if path == "/bare": # 500 fields without the module
            s, _ = U.scenario({"record_id": F("")}); s["dict"] = many(500); return self.send(U.page_html(s, None, False, CLOCK).encode())
        if path == "/qr": return self.send(qr(urllib.parse.unquote(urllib.parse.urlparse(self.path).query)), "image/png")
        if path == "/asked": b = json.dumps(H.asked).encode(); H.asked = []; return self.send(b, "application/json")
        if path[1:] not in P: return self.send(" ".join(P).encode())
        d, o = P[path[1:]]; s, out = U.scenario(d, data=o.get("data"), survey=o.get("survey", False), **o.get("opts", {}))
        self.send(U.page_html(s, out, o.get("readonly_form", False), CLOCK + CAM).encode(), **({"Content_Security_Policy": o["csp"]} if "csp" in o else {}), **({"Permissions_Policy": o["pp"]} if "pp" in o else {}))
if __name__ == "__main__": http.server.ThreadingHTTPServer(("127.0.0.1", 8917), H).serve_forever()
