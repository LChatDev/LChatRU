package su.lbs.lchat;

import android.app.AlarmManager;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.net.Uri;
import android.os.SystemClock;
import android.webkit.CookieManager;
import android.webkit.WebSettings;

import java.net.HttpURLConnection;
import java.net.URL;

/** Keeps the site's PHP login session alive on the client side.
 *  The server sends its session cookie without Expires/Max-Age ("until the browser closes"),
 *  so it may be dropped when Android kills the app process. We re-store it as a persistent
 *  cookie, keep a private backup to restore it after a restart, and ping the site regularly so
 *  the server does not garbage-collect the idle session. Server, API and auth are unchanged. */
final class SessionKeeper {
    private SessionKeeper() {}
    private static final long MAX_AGE = 400L * 24 * 3600;         // seconds
    private static final long REFRESH_MS = 24L * 3600 * 1000;    // re-extend the expiry daily
    static final long KEEPALIVE_MS = 15L * 60 * 1000;            // alarm while the app is not running
    private static volatile boolean restored = false;

    static boolean isSessionName(String n) {
        if (n == null) return false;
        String l = n.toLowerCase();
        return l.startsWith("lchat_session") || l.equals("phpsessid") || l.contains("sess");
    }

    private static SharedPreferences prefs(Context c) { return c.getSharedPreferences("lchat_session", Context.MODE_PRIVATE); }

    /** name -> value of session cookies for base, or null if the same name occurs twice (domain cookie present: leave it alone). */
    private static java.util.Map<String, String> current(String base) {
        java.util.Map<String, String> m = new java.util.LinkedHashMap<>();
        String all;
        try { all = CookieManager.getInstance().getCookie(base); } catch (Exception e) { return m; }
        if (all == null) return m;
        for (String part : all.split(";")) {
            int eq = part.indexOf('=');
            if (eq <= 0) continue;
            String n = part.substring(0, eq).trim(), v = part.substring(eq + 1).trim();
            if (!isSessionName(n) || v.isEmpty()) continue;
            if (m.containsKey(n)) return null;
            m.put(n, v);
        }
        return m;
    }

    private static void write(String base, String name, String value) {
        boolean https = base.startsWith("https:");
        String c = name + "=" + value + "; Max-Age=" + MAX_AGE + "; Path=/; HttpOnly; SameSite=Lax" + (https ? "; Secure" : "");
        CookieManager.getInstance().setCookie(base, c);
    }

    /** Make the current session cookie persistent and back it up. Cheap; call often. */
    static synchronized void sync(Context ctx, String base) {
        if (base == null || base.isEmpty()) return;
        try {
            java.util.Map<String, String> m = current(base);
            if (m == null || m.isEmpty()) return;
            SharedPreferences p = prefs(ctx);
            long now = System.currentTimeMillis();
            boolean changed = false;
            SharedPreferences.Editor ed = p.edit();
            for (java.util.Map.Entry<String, String> e : m.entrySet()) {
                String key = base + "|" + e.getKey();
                String old = p.getString("v:" + key, null);
                long at = p.getLong("t:" + key, 0);
                if (!e.getValue().equals(old) || now - at > REFRESH_MS) {
                    write(base, e.getKey(), e.getValue());
                    ed.putString("v:" + key, e.getValue()).putLong("t:" + key, now);
                    changed = true;
                }
            }
            ed.putString("base", base);
            ed.apply();
            if (changed) CookieManager.getInstance().flush();
        } catch (Exception ignored) { }
    }

    /** After a process restart: if the cookie store lost the session, put the backup back. */
    static synchronized void restore(Context ctx, String base) {
        if (restored || base == null || base.isEmpty()) return;
        restored = true;
        try {
            java.util.Map<String, String> m = current(base);
            if (m == null) return;
            SharedPreferences p = prefs(ctx);
            boolean put = false;
            String prefix = "v:" + base + "|";
            for (java.util.Map.Entry<String, ?> e : p.getAll().entrySet()) {
                if (!e.getKey().startsWith(prefix) || !(e.getValue() instanceof String)) continue;
                String name = e.getKey().substring(prefix.length());
                if (!m.containsKey(name)) { write(base, name, (String) e.getValue()); put = true; }
            }
            if (put) CookieManager.getInstance().flush();
            sync(ctx, base);
        } catch (Exception ignored) { }
    }

    /** One lightweight request with the session cookie: refreshes the server-side session timestamp. */
    static void ping(Context ctx, String base) {
        if (base == null || base.isEmpty()) return;
        try {
            restore(ctx, base);
            HttpURLConnection c = (HttpURLConnection) new URL(base + "api.php?action=me").openConnection();
            c.setConnectTimeout(10000); c.setReadTimeout(15000);
            String cookie = CookieManager.getInstance().getCookie(base);
            if (cookie != null) c.setRequestProperty("Cookie", cookie);
            try { c.setRequestProperty("User-Agent", WebSettings.getDefaultUserAgent(ctx) + " LChatAndroid/" + BuildConfigLite.VERSION); } catch (Exception ignored) { }
            c.setRequestProperty("Accept", "application/json");
            c.getResponseCode();
            // a brand-new anonymous session id may come back; keep whatever the server set
            java.util.List<String> set = c.getHeaderFields().get("Set-Cookie");
            if (set != null) for (String s : set) CookieManager.getInstance().setCookie(base, s);
            c.disconnect();
            sync(ctx, base);
        } catch (Exception ignored) { }
    }

    /** Inexact repeating alarm: keeps the session warm even if the system stopped WatchService. */
    static void schedule(Context ctx) {
        try {
            AlarmManager am = ctx.getSystemService(AlarmManager.class);
            PendingIntent pi = PendingIntent.getBroadcast(ctx, 77, new Intent(ctx, ActionReceiver.class).setAction(ActionReceiver.KEEPALIVE),
                    PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
            am.setInexactRepeating(AlarmManager.ELAPSED_REALTIME_WAKEUP, SystemClock.elapsedRealtime() + KEEPALIVE_MS, KEEPALIVE_MS, pi);
        } catch (Exception ignored) { }
    }

    static String savedBase(Context ctx) { return prefs(ctx).getString("base", null); }
}
