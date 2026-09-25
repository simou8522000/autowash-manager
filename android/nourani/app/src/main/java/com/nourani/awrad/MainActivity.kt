package com.nourani.awrad

import android.Manifest
import android.annotation.SuppressLint
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.webkit.WebResourceRequest
import android.webkit.WebResourceResponse
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.activity.OnBackPressedCallback
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.webkit.WebViewAssetLoader

class MainActivity : AppCompatActivity() {

    private lateinit var webView: WebView

    /** Set while the user is in system settings for a permission the dialog can no longer grant. */
    private var awaitingSettingsResult = false

    private val notificationPermission =
        registerForActivityResult(ActivityResultContracts.RequestPermission()) { reportPermission() }

    @SuppressLint("SetJavaScriptEnabled")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        Reminders.ensureChannel(this)

        webView = WebView(this)
        setContentView(webView)

        // Keep the page clear of the status and navigation bars (edge-to-edge is enforced on Android 15).
        ViewCompat.setOnApplyWindowInsetsListener(webView) { view, insets ->
            val bars = insets.getInsets(WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.displayCutout())
            view.setPadding(bars.left, bars.top, bars.right, bars.bottom)
            WindowInsetsCompat.CONSUMED
        }

        // Serve assets from a stable https origin so localStorage persists and file:// quirks are avoided.
        val assetLoader = WebViewAssetLoader.Builder()
            .addPathHandler("/assets/", WebViewAssetLoader.AssetsPathHandler(this))
            .build()

        webView.settings.apply {
            javaScriptEnabled = true
            domStorageEnabled = true
            allowFileAccess = false
            allowContentAccess = false
            builtInZoomControls = true
            displayZoomControls = false
        }
        webView.webViewClient = object : WebViewClient() {
            override fun shouldInterceptRequest(view: WebView, request: WebResourceRequest): WebResourceResponse? =
                assetLoader.shouldInterceptRequest(request.url)

            override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
                if (request.url.host == WebViewAssetLoader.DEFAULT_DOMAIN) return false
                runCatching { startActivity(Intent(Intent.ACTION_VIEW, request.url)) }
                return true
            }
        }
        webView.addJavascriptInterface(WebBridge(this), "NouraniApp")

        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() {
                // Let the page close the lightbox or return home first; leave the app from home.
                webView.evaluateJavascript("window.__nouraniBack ? window.__nouraniBack() : false") { handled ->
                    if (handled != "true") {
                        isEnabled = false
                        onBackPressedDispatcher.onBackPressed()
                        isEnabled = true
                    }
                }
            }
        })

        if (savedInstanceState != null) {
            webView.restoreState(savedInstanceState)
        } else {
            webView.loadUrl("https://${WebViewAssetLoader.DEFAULT_DOMAIN}/assets/index.html")
        }
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        webView.saveState(outState)
    }

    override fun onResume() {
        super.onResume()
        if (awaitingSettingsResult) {
            awaitingSettingsResult = false
            reportPermission()
        }
    }

    override fun onDestroy() {
        webView.destroy()
        super.onDestroy()
    }

    /** Web `Notification.permission`: "granted", "denied" or "default". */
    fun notificationPermissionState(): String {
        if (Reminders.notificationsAllowed(this)) return "granted"
        if (Build.VERSION.SDK_INT < 33) return "denied" // Turned off in system settings.
        val asked = getPreferences(MODE_PRIVATE).getBoolean(PREF_ASKED, false)
        return if (asked && !shouldShowRequestPermissionRationale(Manifest.permission.POST_NOTIFICATIONS)) "denied" else "default"
    }

    fun requestNotificationPermission() {
        when {
            Reminders.notificationsAllowed(this) -> reportPermission()
            Build.VERSION.SDK_INT >= 33 && notificationPermissionState() == "default" -> {
                getPreferences(MODE_PRIVATE).edit().putBoolean(PREF_ASKED, true).apply()
                notificationPermission.launch(Manifest.permission.POST_NOTIFICATIONS)
            }
            else -> {
                // The system dialog won't show again; send the user to the app's notification settings.
                awaitingSettingsResult = true
                startActivity(notificationSettingsIntent())
            }
        }
    }

    private fun notificationSettingsIntent(): Intent =
        if (Build.VERSION.SDK_INT >= 26) {
            Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS).putExtra(Settings.EXTRA_APP_PACKAGE, packageName)
        } else {
            Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null))
        }

    private fun reportPermission() {
        val state = notificationPermissionState()
        webView.evaluateJavascript("window.__nouraniPermissionResult && window.__nouraniPermissionResult('$state')", null)
    }

    private companion object {
        const val PREF_ASKED = "notification_permission_asked"
    }
}

