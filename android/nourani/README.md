# الأوراد النورانية — Android

Native Android wrapper for the standalone `nourani_app.html` page (daily wird
tracker for الحزب النوراني، الحزب الكبير and الأوراد النورانية).

## How it works

- `MainActivity` hosts a `WebView` that loads `assets/index.html` through
  `WebViewAssetLoader` (a stable `https://appassets.androidplatform.net`
  origin), so the page's `localStorage` progress persists between launches.
- Everything is bundled: the 154 page scans live in `assets/pages/`, and the
  Tajawal font (SIL OFL, `assets/fonts/OFL.txt`) replaces Google Fonts. The app
  needs no network access.
- The page's Web Notification calls are bridged to native notifications
  (`WebBridge`, exposed as `window.NouraniApp`). The morning / asr / evening
  reminder settings are handed to `Reminders`, which schedules them with
  `AlarmManager`. They fire even when the app is closed, and
  `RescheduleReceiver` re-arms them after a reboot, an update or a clock
  change.
- The system back button closes the image viewer, then returns to the home tab,
  then leaves the app.

## Regenerating the web assets

`assets/index.html` and `assets/pages/` are generated from the original HTML:

```sh
python3 tools/convert_html.py path/to/nourani_app.html
```

The script asserts each edit it makes, so a changed source page fails loudly.

## Building

```sh
./gradlew assembleDebug   # app/build/outputs/apk/debug/app-debug.apk
```

The `Android — Nourani app` GitHub Actions workflow builds the debug APK on
every push that touches `android/nourani/` and uploads it as the
`nourani-debug-apk` artifact.

A Play Store release (`assembleRelease` / `bundleRelease`) needs a signing
config with your own keystore. Keystores are git-ignored.
