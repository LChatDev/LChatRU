package su.lbs.lchat;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.graphics.Bitmap;
import android.graphics.Color;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.view.View;
import android.view.WindowManager;
import android.webkit.CookieManager;
import android.webkit.MimeTypeMap;
import android.webkit.PermissionRequest;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Toast;

import androidx.webkit.WebViewCompat;
import androidx.webkit.WebViewFeature;

import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.Collections;
import java.util.HashMap;
import java.util.HashSet;
import java.util.List;
import java.util.Map;
import java.util.Set;

public class MainActivity extends Activity {
    /** Custom-host build: the server comes from HostStore (chosen on the first screen). */
    public static final String EXTRA_URL = "su.lbs.lchat.URL";
    public static final String EXTRA_TEST_BASE = "lchat_test_base";

    static volatile boolean visible = false;
    static MainActivity current;

    WebView web;
    String base;
    String shim;
    ValueCallback<Uri[]> fileCallback;
    PermissionRequest pendingPermission;
    String[] pendingResources;
    private static final int REQ_FILE = 11, REQ_MEDIA = 12, REQ_START = 13;

    @SuppressLint({"SetJavaScriptEnabled", "AddJavascriptInterface"})
    @Override
    protected void onCreate(Bundle state) {
        super.onCreate(state);
        current = this;
        getWindow().setFlags(WindowManager.LayoutParams.FLAG_HARDWARE_ACCELERATED, WindowManager.LayoutParams.FLAG_HARDWARE_ACCELERATED);

        // Test harness only: allow pointing the app at a local server over adb reverse.
        String test = getIntent().getStringExtra(EXTRA_TEST_BASE);
        if (test != null && test.startsWith("http://localhost:")) {
            HostStore.save(this, test.endsWith("/") ? test : test + "/", "LChat");
            HostStore.prefs(this).edit().putBoolean("debug", true).apply();
        }
        base = HostStore.base(this);
        if (base == null) { // first launch: ask which LChat server to use
            startActivity(new Intent(this, HostActivity.class));
            finish();
            return;
        }
        if (HostStore.prefs(this).getBoolean("debug", false)) WebView.setWebContentsDebuggingEnabled(true); // test harness only
        shim = readAsset("lchat-shim.js");
        web = new WebView(this);
        web.setBackgroundColor(Color.parseColor("#070C26"));
        web.setOverScrollMode(View.OVER_SCROLL_NEVER);
        setContentView(web);

        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setDatabaseEnabled(true);
        s.setMediaPlaybackRequiresUserGesture(false);
        s.setAllowFileAccess(false);
        s.setAllowContentAccess(true);
        s.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);
        s.setSupportMultipleWindows(false);
        s.setJavaScriptCanOpenWindowsAutomatically(true);
        s.setLoadWithOverviewMode(true);
        s.setUseWideViewPort(true);
        s.setBuiltInZoomControls(false);
        s.setTextZoom(100);
        s.setUserAgentString(s.getUserAgentString() + " LChatAndroid/" + BuildConfigLite.VERSION);

        CookieManager cm = CookieManager.getInstance();
        cm.setAcceptCookie(true);
        cm.setAcceptThirdPartyCookies(web, true);

        web.addJavascriptInterface(new NativeBridge(this), "LChatNative");
        if (WebViewFeature.isFeatureSupported(WebViewFeature.DOCUMENT_START_SCRIPT)) {
            Set<String> origins = new HashSet<>();
            Uri b = Uri.parse(base);
            origins.add(b.getScheme() + "://" + b.getAuthority());
            WebViewCompat.addDocumentStartJavaScript(web, shim, origins);
            docStart = true;
        }
        web.setWebViewClient(new Client());
        web.setWebChromeClient(new Chrome());
        web.setDownloadListener(this::download);

        askStartupPermissions();
        if (state != null) web.restoreState(state);
        SessionKeeper.restore(this, base);
        SessionKeeper.schedule(this);
        if (state == null || web.getUrl() == null) web.loadUrl(urlFromIntent(getIntent()));
        WatchService.ensure(this);
    }

    boolean docStart = false;

    String urlFromIntent(Intent i) {
        String u = i.getStringExtra(EXTRA_URL);
        if (u == null && Intent.ACTION_VIEW.equals(i.getAction()) && i.getData() != null) u = i.getData().toString();
        if (u != null && isOwn(Uri.parse(u))) return u;
        return base + "index.php";
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        if (intent.getStringExtra(EXTRA_URL) != null || Intent.ACTION_VIEW.equals(intent.getAction())) {
            String u = urlFromIntent(intent);
            if (u.contains("lchat_autojoin=1") && CallService.active) return; // already talking
            web.loadUrl(u);
        }
    }

    boolean isOwn(Uri u) {
        if (u == null || u.getHost() == null) return false;
        Uri b = Uri.parse(base);
        String sch = u.getScheme() == null ? "" : u.getScheme();
        return sch.equalsIgnoreCase(b.getScheme()) && u.getHost().equalsIgnoreCase(b.getHost()) && HostStore.port(u) == HostStore.port(b);
    }

    String readAsset(String name) {
        try (InputStream in = getAssets().open(name)) {
            byte[] buf = new byte[in.available() > 0 ? in.available() : 65536];
            java.io.ByteArrayOutputStream out = new java.io.ByteArrayOutputStream();
            int n; while ((n = in.read(buf)) > 0) out.write(buf, 0, n);
            return out.toString("UTF-8");
        } catch (IOException e) { return ""; }
    }

    class Client extends WebViewClient {
        @Override
        public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest req) {
            Uri u = req.getUrl();
            String sch = u.getScheme() == null ? "" : u.getScheme();
            if ((sch.equals("https") || sch.equals("http")) && isOwn(u)) return false;
            openExternal(u.toString());
            return true;
        }

        @Override
        public void onPageStarted(WebView view, String url, Bitmap favicon) {
            if (!docStart) view.evaluateJavascript(shim, null); // old WebView fallback
        }

        @Override
        public void onReceivedError(WebView view, WebResourceRequest req, android.webkit.WebResourceError err) {
            if (req.isForMainFrame()) serverDown(err.getDescription() == null ? "" : err.getDescription().toString());
        }

        @Override
        public void onPageFinished(WebView view, String url) {
            CookieManager.getInstance().flush();
            SessionKeeper.sync(MainActivity.this, base);
        }

        @Override
        public WebResourceResponse shouldInterceptRequest(WebView view, WebResourceRequest req) {
            Uri u = req.getUrl();
            if (!isOwn(u) || !"GET".equalsIgnoreCase(req.getMethod())) return null;
            String p = u.getPath();
            // Serve the newest design set (all themes) bundled in the app, also when LChat lives in a sub-folder.
            String bp = Uri.parse(base).getPath();
            if (p != null && bp != null && bp.length() > 1 && p.startsWith(bp + "assets/lx/")) p = p.substring(bp.length() - 1);
            if (p != null && p.startsWith("/assets/lx/") && !p.contains("..")) {
                try {
                    InputStream in = getAssets().open("site" + p);
                    String ext = MimeTypeMap.getFileExtensionFromUrl(p);
                    String mime = p.endsWith(".css") ? "text/css" : p.endsWith(".js") ? "application/javascript"
                            : p.endsWith(".svg") ? "image/svg+xml" : p.endsWith(".ttf") ? "font/ttf"
                            : MimeTypeMap.getSingleton().getMimeTypeFromExtension(ext);
                    WebResourceResponse r = new WebResourceResponse(mime == null ? "application/octet-stream" : mime,
                            (p.endsWith(".css") || p.endsWith(".js") || p.endsWith(".svg")) ? "utf-8" : null, in);
                    Map<String, String> h = new HashMap<>();
                    h.put("Cache-Control", "no-cache");
                    h.put("Access-Control-Allow-Origin", "*");
                    r.setResponseHeaders(h);
                    return r;
                } catch (IOException ignored) { }
            }
            return null;
        }
    }

    class Chrome extends WebChromeClient {
        @Override
        public void onPermissionRequest(PermissionRequest request) {
            runOnUiThread(() -> handlePermission(request));
        }

        @Override
        public void onPermissionRequestCanceled(PermissionRequest request) {
            if (pendingPermission == request) pendingPermission = null;
        }

        @Override
        public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> cb, FileChooserParams params) {
            if (fileCallback != null) fileCallback.onReceiveValue(null);
            fileCallback = cb;
            Intent pick;
            try { pick = params.createIntent(); } catch (Exception e) { pick = new Intent(Intent.ACTION_GET_CONTENT); }
            pick.addCategory(Intent.CATEGORY_OPENABLE);
            if (pick.getType() == null || pick.getType().isEmpty()) pick.setType("*/*");
            if (params.getMode() == FileChooserParams.MODE_OPEN_MULTIPLE) pick.putExtra(Intent.EXTRA_ALLOW_MULTIPLE, true);
            Intent chooser = Intent.createChooser(pick, "Выберите файл");
            try { startActivityForResult(chooser, REQ_FILE); }
            catch (ActivityNotFoundException e) { fileCallback = null; return false; }
            return true;
        }

        @Override
        public Bitmap getDefaultVideoPoster() {
            return Bitmap.createBitmap(1, 1, Bitmap.Config.ARGB_8888); // no grey play icon over call videos
        }
    }

    // --- media permissions: Android runtime permission first, then grant to the page ---
    void handlePermission(PermissionRequest request) {
        if (!isOwn(request.getOrigin())) { request.deny(); return; }
        List<String> need = new ArrayList<>();
        List<String> grant = new ArrayList<>();
        for (String r : request.getResources()) {
            if (PermissionRequest.RESOURCE_AUDIO_CAPTURE.equals(r)) { grant.add(r); need.add(Manifest.permission.RECORD_AUDIO); }
            else if (PermissionRequest.RESOURCE_VIDEO_CAPTURE.equals(r)) { grant.add(r); need.add(Manifest.permission.CAMERA); }
            else if (PermissionRequest.RESOURCE_PROTECTED_MEDIA_ID.equals(r)) { grant.add(r); }
        }
        if (grant.isEmpty()) { request.deny(); return; }
        List<String> missing = new ArrayList<>();
        for (String p : need) if (checkSelfPermission(p) != PackageManager.PERMISSION_GRANTED) missing.add(p);
        if (missing.isEmpty()) { request.grant(grant.toArray(new String[0])); return; }
        if (pendingPermission != null) pendingPermission.deny();
        pendingPermission = request;
        pendingResources = grant.toArray(new String[0]);
        if (missing.contains(Manifest.permission.RECORD_AUDIO) && Build.VERSION.SDK_INT >= 31) missing.add(Manifest.permission.BLUETOOTH_CONNECT);
        requestPermissions(missing.toArray(new String[0]), REQ_MEDIA);
    }

    void askStartupPermissions() {
        List<String> ask = new ArrayList<>();
        if (Build.VERSION.SDK_INT >= 33 && checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED)
            ask.add(Manifest.permission.POST_NOTIFICATIONS);
        if (checkSelfPermission(Manifest.permission.RECORD_AUDIO) != PackageManager.PERMISSION_GRANTED)
            ask.add(Manifest.permission.RECORD_AUDIO);
        if (!ask.isEmpty()) requestPermissions(ask.toArray(new String[0]), REQ_START);
    }

    @Override
    public void onRequestPermissionsResult(int code, String[] perms, int[] results) {
        super.onRequestPermissionsResult(code, perms, results);
        if (code == REQ_START) { WatchService.ensure(this); return; }
        if (code != REQ_MEDIA || pendingPermission == null) return;
        List<String> ok = new ArrayList<>();
        for (String r : pendingResources) {
            String p = PermissionRequest.RESOURCE_AUDIO_CAPTURE.equals(r) ? Manifest.permission.RECORD_AUDIO
                    : PermissionRequest.RESOURCE_VIDEO_CAPTURE.equals(r) ? Manifest.permission.CAMERA : null;
            if (p == null || checkSelfPermission(p) == PackageManager.PERMISSION_GRANTED) ok.add(r);
        }
        PermissionRequest req = pendingPermission;
        pendingPermission = null;
        boolean needAudio = false; for (String r : pendingResources) if (PermissionRequest.RESOURCE_AUDIO_CAPTURE.equals(r)) needAudio = true;
        if (ok.isEmpty() || (needAudio && !ok.contains(PermissionRequest.RESOURCE_AUDIO_CAPTURE))) {
            req.deny();
            Toast.makeText(this, "Без доступа к микрофону звонки не работают. Разрешите его в настройках Android.", Toast.LENGTH_LONG).show();
        } else req.grant(ok.toArray(new String[0]));
    }

    @Override
    protected void onActivityResult(int code, int result, Intent data) {
        super.onActivityResult(code, result, data);
        if (code != REQ_FILE || fileCallback == null) return;
        Uri[] uris = null;
        if (result == RESULT_OK && data != null) {
            if (data.getClipData() != null) {
                uris = new Uri[data.getClipData().getItemCount()];
                for (int i = 0; i < uris.length; i++) uris[i] = data.getClipData().getItemAt(i).getUri();
            } else if (data.getData() != null) uris = new Uri[]{data.getData()};
        }
        fileCallback.onReceiveValue(uris);
        fileCallback = null;
    }

    // --- downloads ---
    void download(String url, String userAgent, String disposition, String mime, long length) {
        if (url.startsWith("blob:") || url.startsWith("data:")) return; // handled by the shim
        try {
            String name = URLUtil.guessFileName(url, disposition, mime);
            DownloadManager.Request r = new DownloadManager.Request(Uri.parse(url));
            r.addRequestHeader("Cookie", CookieManager.getInstance().getCookie(url));
            r.addRequestHeader("User-Agent", userAgent);
            r.setMimeType(mime);
            r.setTitle(name);
            r.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
            r.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name);
            ((DownloadManager) getSystemService(DOWNLOAD_SERVICE)).enqueue(r);
            Toast.makeText(this, "Скачивание: " + name, Toast.LENGTH_SHORT).show();
        } catch (Exception e) {
            openExternal(url);
        }
    }

    void openExternal(String url) {
        try {
            Intent i = url.startsWith("intent:") ? Intent.parseUri(url, Intent.URI_INTENT_SCHEME) : new Intent(Intent.ACTION_VIEW, Uri.parse(url));
            i.addCategory(Intent.CATEGORY_BROWSABLE);
            i.setComponent(null);
            i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            startActivity(i);
        } catch (Exception e) {
            Toast.makeText(this, "Нет приложения для этой ссылки", Toast.LENGTH_SHORT).show();
        }
    }

    // --- call window behaviour ---
    void onCallState(boolean active, boolean video) {
        if (active) {
            getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
            if (Build.VERSION.SDK_INT >= 27) { setShowWhenLocked(true); setTurnScreenOn(true); }
        } else {
            getWindow().clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        }
    }

    void setBars(int color) {
        getWindow().setStatusBarColor(color);
        getWindow().setNavigationBarColor(color);
        boolean light = (0.299 * Color.red(color) + 0.587 * Color.green(color) + 0.114 * Color.blue(color)) > 160;
        View d = getWindow().getDecorView();
        int f = d.getSystemUiVisibility();
        if (Build.VERSION.SDK_INT >= 23) f = light ? (f | View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR) : (f & ~View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR);
        if (Build.VERSION.SDK_INT >= 26) f = light ? (f | View.SYSTEM_UI_FLAG_LIGHT_NAVIGATION_BAR) : (f & ~View.SYSTEM_UI_FLAG_LIGHT_NAVIGATION_BAR);
        d.setSystemUiVisibility(f);
    }

    android.app.AlertDialog downDialog;
    /** The custom server can go away (PC switched off, tunnel down): offer retry or another server. */
    void serverDown(String why) {
        if (isFinishing() || (downDialog != null && downDialog.isShowing())) return;
        downDialog = new android.app.AlertDialog.Builder(this)
                .setTitle("Сервер недоступен")
                .setMessage(HostStore.label(base) + " не отвечает." + (why.isEmpty() ? "" : "\n(" + why + ")") + "\n\nПроверьте, что сервер включён, или выберите другой.")
                .setPositiveButton("Повторить", (d, w) -> { if (web != null) web.reload(); })
                .setNegativeButton("Сменить сервер", (d, w) -> changeServer())
                .setCancelable(false).show();
    }

    void changeServer() {
        if (CallService.active) { Toast.makeText(this, "Сначала завершите звонок", Toast.LENGTH_LONG).show(); return; }
        startActivity(new Intent(this, HostActivity.class).putExtra(HostActivity.EXTRA_CHANGE, true));
    }

    void js(String code) { runOnUiThread(() -> { if (web != null) web.evaluateJavascript(code, null); }); }

    @Override
    public void onBackPressed() {
        if (web == null) { super.onBackPressed(); return; }
        // First let the page close an open menu / dialog, then go back, then minimise (never kill a call).
        web.evaluateJavascript("window.__lchatBack?window.__lchatBack():false", r -> {
            if ("true".equals(r)) return;
            if (web != null && web.canGoBack()) web.goBack();
            else moveTaskToBack(true);
        });
    }

    @Override protected void onResume() {
        super.onResume(); visible = true;
        if (web == null) return;
        String now = HostStore.base(this);
        if (now != null && !now.equals(base)) { recreate(); return; } // server changed elsewhere
        web.onResume(); WatchService.ensure(this);
    }
    @Override protected void onPause() {
        super.onPause(); visible = false;
        SessionKeeper.sync(this, base);
        if (web == null) return;
        CookieManager.getInstance().flush();
        // Intentionally no web.onPause()/pauseTimers(): calls and signalling keep running in background.
    }
    @Override protected void onSaveInstanceState(Bundle out) { super.onSaveInstanceState(out); if (web != null) web.saveState(out); }
    @Override protected void onDestroy() {
        if (current == this) current = null;
        if (web != null) { web.destroy(); web = null; }
        super.onDestroy();
    }
}
