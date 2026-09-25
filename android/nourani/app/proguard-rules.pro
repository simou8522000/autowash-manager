# Methods called from the page's JavaScript through addJavascriptInterface.
-keepclassmembers class com.nourani.awrad.WebBridge {
    @android.webkit.JavascriptInterface <methods>;
}
