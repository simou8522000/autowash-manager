package com.nourani.awrad

import android.webkit.JavascriptInterface
import org.json.JSONObject

/**
 * Exposed to the page as `window.NouraniApp`. Called on a WebView binder thread,
 * so anything touching the activity is posted to the main thread.
 */
class WebBridge(private val activity: MainActivity) {

    @JavascriptInterface
    fun permission(): String = activity.notificationPermissionState()

    @JavascriptInterface
    fun requestPermission() {
        activity.runOnUiThread { activity.requestNotificationPermission() }
    }

    @JavascriptInterface
    fun notify(title: String, body: String) {
        Reminders.show(activity, title, body)
    }

    /** Receives `{enabled, fajr, asr, maghrib}` (times as "HH:mm") whenever the page saves its state. */
    @JavascriptInterface
    fun saveReminders(json: String) {
        val settings = runCatching { JSONObject(json) }.getOrNull() ?: return
        Reminders.save(
            activity,
            enabled = settings.optBoolean("enabled"),
            times = Reminders.Slot.entries.associateWith { settings.optString(it.key) },
        )
    }
}
