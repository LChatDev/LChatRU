package su.lbs.lchat;

import android.content.Context;
import android.content.SharedPreferences;
import android.net.Uri;

import org.json.JSONArray;

import java.util.ArrayList;
import java.util.List;
import java.util.Locale;

/** The LChat server chosen by the user. Same prefs file/keys the official clients use ("lchat": base/site). */
final class HostStore {
    static final String OFFICIAL = "https://chat.lbs.su/";
    private HostStore() { }

    static SharedPreferences prefs(Context c) { return c.getSharedPreferences("lchat", Context.MODE_PRIVATE); }

    /** Saved server base URL ending with "/", or null on first launch. */
    static String base(Context c) {
        String b = prefs(c).getString("base", null);
        return (b == null || b.isEmpty()) ? null : b;
    }

    static String siteName(Context c) { return prefs(c).getString("site_name", "LChat"); }

    static void save(Context c, String base, String siteName) {
        String old = base(c);
        SharedPreferences.Editor e = prefs(c).edit()
                .putString("base", base).putString("site", base)
                .putString("site_name", siteName == null || siteName.isEmpty() ? "LChat" : siteName)
                .putLong("saved_at", System.currentTimeMillis());
        if (old == null || !old.equals(base)) e.remove("cursor"); // mobile.events cursor belongs to the old server
        List<String> rec = recent(c);
        rec.remove(base); rec.add(0, base);
        JSONArray a = new JSONArray();
        for (int i = 0; i < rec.size() && i < 5; i++) a.put(rec.get(i));
        e.putString("recent", a.toString()).apply();
    }

    static List<String> recent(Context c) {
        List<String> out = new ArrayList<>();
        try { JSONArray a = new JSONArray(prefs(c).getString("recent", "[]")); for (int i = 0; i < a.length(); i++) out.add(a.getString(i)); }
        catch (Exception ignored) { }
        return out;
    }

    static void forget(Context c, String base) {
        List<String> rec = recent(c); rec.remove(base);
        JSONArray a = new JSONArray(); for (String s : rec) a.put(s);
        prefs(c).edit().putString("recent", a.toString()).apply();
    }

    static String label(String base) {
        if (base == null) return "";
        Uri u = Uri.parse(base);
        String s = (u.getHost() == null ? base : u.getHost()) + (u.getPort() > 0 ? ":" + u.getPort() : "");
        String p = u.getPath();
        if (p != null && p.length() > 1) s += p.endsWith("/") ? p.substring(0, p.length() - 1) : p;
        return "http".equals(u.getScheme()) ? "http://" + s : s;
    }

    static int port(Uri u) {
        if (u.getPort() > 0) return u.getPort();
        return "http".equalsIgnoreCase(u.getScheme()) ? 80 : 443;
    }

    /** Hosts that are only reachable inside a home/office network (or the emulator host). */
    static boolean isLan(String host) {
        if (host == null) return false;
        String h = host.toLowerCase(Locale.ROOT);
        if (h.startsWith("[") && h.endsWith("]")) h = h.substring(1, h.length() - 1);
        if (h.equals("localhost") || h.endsWith(".localhost") || h.equals("::1")) return true;
        if (h.endsWith(".local") || h.endsWith(".lan") || h.endsWith(".home") || h.endsWith(".internal") || h.endsWith(".home.arpa")) return true;
        if (h.contains(":")) return h.startsWith("fc") || h.startsWith("fd") || h.startsWith("fe80");
        String[] p = h.split("\\.");
        if (p.length == 4 && h.matches("[0-9.]+")) {
            try {
                int a = Integer.parseInt(p[0]), b = Integer.parseInt(p[1]);
                return a == 10 || a == 127 || (a == 192 && b == 168) || (a == 172 && b >= 16 && b <= 31)
                        || (a == 169 && b == 254) || (a == 100 && b >= 64 && b <= 127);
            } catch (NumberFormatException e) { return false; }
        }
        return !h.contains("."); // single-label name like "nas" or "server"
    }
}
