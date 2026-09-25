#!/usr/bin/env python3
"""Convert the standalone nourani_app.html into the app's bundled web assets.

Usage: python3 tools/convert_html.py path/to/nourani_app.html

Writes app/src/main/assets/index.html and app/src/main/assets/pages/<hizb>/NNN.png.
Every edit below is asserted, so a changed source file fails loudly instead of
producing a half-patched page.
"""
import base64
import json
import pathlib
import re
import shutil
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
ASSETS = ROOT / "app" / "src" / "main" / "assets"


def replace_once(src, old, new):
    count = src.count(old)
    if count != 1:
        sys.exit(f"expected exactly one match, found {count}: {old[:80]!r}")
    return src.replace(old, new)


def main():
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    src = pathlib.Path(sys.argv[1]).read_text(encoding="utf-8")

    # 1. Move the base64 page scans into asset files the WebView loads lazily.
    match = re.search(r"const IMG_DATA = (\{.*?\});\n", src)
    if not match:
        sys.exit("IMG_DATA not found")
    pages_dir = ASSETS / "pages"
    shutil.rmtree(pages_dir, ignore_errors=True)
    paths = {}
    for hizb, images in json.loads(match.group(1)).items():
        (pages_dir / hizb).mkdir(parents=True)
        paths[hizb] = []
        for i, b64 in enumerate(images, 1):
            rel = f"pages/{hizb}/{i:03d}.png"
            (ASSETS / rel).write_bytes(base64.b64decode(b64))
            paths[hizb].append(rel)
    src = src[: match.start()] + "const IMG_DATA = " + json.dumps(paths) + ";\n" + src[match.end():]
    src = replace_once(src, 'src="data:image/png;base64,${b64}"', 'src="${b64}"')

    # 2. Bundled font instead of Google Fonts, so the app works offline.
    src = re.sub(r'<link rel="preconnect"[^>]*>\n', "", src)
    src = replace_once(
        src,
        '<link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700;900&display=swap" rel="stylesheet">',
        "<style>\n" + "".join(
            f"  @font-face{{font-family:'Tajawal';font-weight:{w};font-display:swap;"
            f"src:url('fonts/Tajawal-{name}.ttf') format('truetype');}}\n"
            for w, name in ((400, "Regular"), (500, "Medium"), (700, "Bold"), (900, "Black"))
        ) + "</style>",
    )

    # 3. Android wording: reminders are delivered by the system, not the browser.
    src = replace_once(src, "تفعيل إشعارات المتصفح", "تفعيل الإشعارات")
    src = replace_once(src, "فعّله من إعدادات المتصفح", "فعّله من إعدادات التطبيق")
    src = replace_once(
        src,
        "⚠️ تعمل هذه التذكيرات فقط عندما تكون الصفحة مفتوحة في المتصفح (يمكنك تركها مفتوحة في الخلفية).",
        "🔔 تصلك التذكيرات في أوقاتها حتى لو كان التطبيق مغلقاً.",
    )

    # 4. Bridge the Web Notification API to native notifications (WebView has none).
    src = replace_once(src, "<script>\n/* ============ IMAGE DATA", ANDROID_SHIM + "<script>\n/* ============ IMAGE DATA")

    # 5. Hand reminder settings to the native scheduler whenever they are saved.
    src = replace_once(
        src,
        "  try{ localStorage.setItem('nourani_state', JSON.stringify(STATE)); }catch(e){}\n",
        "  try{ localStorage.setItem('nourani_state', JSON.stringify(STATE)); }catch(e){}\n"
        "  syncNativeReminders();\n",
    )
    # The in-page timer only runs while the page is open; native alarms replace it.
    src = replace_once(
        src,
        "function checkReminders(){\n",
        "function checkReminders(){\n  if(window.NouraniApp) return;\n",
    )
    src = replace_once(
        src,
        "renderReminders();\n</script>",
        "renderReminders();\nsyncNativeReminders();\n" + BACK_HANDLER + "</script>",
    )

    (ASSETS / "index.html").write_text(src, encoding="utf-8")
    print(f"wrote index.html and {sum(map(len, paths.values()))} page images")


ANDROID_SHIM = """<script>
/* ============ ANDROID BRIDGE ============ */
(function(){
  if(!window.NouraniApp) return;
  var pending = [];
  function AppNotification(title, opts){
    NouraniApp.notify(String(title), (opts && opts.body) ? String(opts.body) : '');
  }
  Object.defineProperty(AppNotification, 'permission', { get: function(){ return NouraniApp.permission(); } });
  AppNotification.requestPermission = function(){
    return new Promise(function(resolve){ pending.push(resolve); NouraniApp.requestPermission(); });
  };
  window.__nouraniPermissionResult = function(p){
    var waiting = pending; pending = [];
    waiting.forEach(function(r){ r(p); });
    if(typeof updatePermStatus === 'function') updatePermStatus();
  };
  window.Notification = AppNotification;
})();
function syncNativeReminders(){
  if(!window.NouraniApp || typeof STATE === 'undefined') return;
  var r = STATE.reminders;
  NouraniApp.saveReminders(JSON.stringify({enabled:!!r.enabled, fajr:r.fajr, asr:r.asr, maghrib:r.maghrib}));
}
</script>
"""

BACK_HANDLER = """
/* ============ ANDROID BACK ============ */
window.__nouraniBack = function(){
  var lb = document.getElementById('lightbox');
  if(lb.classList.contains('show')){ lb.classList.remove('show'); return true; }
  if(!document.getElementById('view-home').classList.contains('active')){ goTo('home'); return true; }
  return false;
};
"""

if __name__ == "__main__":
    main()
