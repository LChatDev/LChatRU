package su.lbs.lchat;

import android.app.Notification;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.ServiceInfo;
import android.os.Build;
import android.os.IBinder;
import android.webkit.CookieManager;
import android.webkit.WebSettings;

import androidx.core.app.NotificationCompat;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.util.Collections;
import java.util.HashSet;
import java.util.Set;

/** While LChat is in background, asks the site's own mobile.events endpoint
 *  (same session cookie, read-only) for incoming calls and new messages. */
public class WatchService extends Service {
    static volatile boolean running = false;
    private static final Set<String> declinedTokens = Collections.synchronizedSet(new HashSet<>());
    private volatile boolean stop = false;
    private String shownCall = null;
    private Thread worker;
    private static final Set<String> shownReminders = Collections.synchronizedSet(new HashSet<>());
    private static final Set<Integer> shownReminderIds = Collections.synchronizedSet(new HashSet<>());
    private long lastToolsPoll = 0;

    static void declined(String token) { if (token != null) declinedTokens.add(token); }

    static void ensure(Context c) {
        if (running) return;
        try {
            Intent i = new Intent(c, WatchService.class);
            if (Build.VERSION.SDK_INT >= 26) c.startForegroundService(i); else c.startService(i);
        } catch (Exception ignored) { }
    }

    @Override public int onStartCommand(Intent intent, int flags, int startId) {
        Notifs.init(this);
        Intent open = new Intent(this, MainActivity.class).addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP);
        PendingIntent pi = PendingIntent.getActivity(this, 5, open, PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
        Notification n = new NotificationCompat.Builder(this, Notifs.CH_WATCH)
                .setSmallIcon(R.drawable.ic_stat)
                .setContentTitle("LChat Custom в сети · " + HostStore.label(HostStore.base(this)))
                .setContentText("Звонки, сообщения и напоминания придут, даже когда приложение свёрнуто")
                .setPriority(NotificationCompat.PRIORITY_MIN)
                .setOngoing(true).setContentIntent(pi).build();
        try {
            if (Build.VERSION.SDK_INT >= 34) startForeground(Notifs.ID_WATCH, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE);
            else startForeground(Notifs.ID_WATCH, n);
        } catch (Exception e) { stopSelf(); return START_NOT_STICKY; }
        if (!running) {
            running = true; stop = false;
            worker = new Thread(this::loop, "lchat-watch");
            worker.start();
        }
        return START_STICKY;
    }

    private void loop() {
        SharedPreferences prefs = getSharedPreferences("lchat", MODE_PRIVATE);
        int fails = 0, unauth = 0;
        long lastVisiblePoll = 0, lastSessionSync = 0;
        while (!stop) {
            try {
                boolean vis = MainActivity.visible;
                long now = System.currentTimeMillis();
                if (vis && now - lastVisiblePoll < 20000) { Thread.sleep(2000); continue; }
                if (vis) lastVisiblePoll = now;
                String sb = HostStore.base(this);
                if (sb != null && now - lastSessionSync > 60000) { lastSessionSync = now; SessionKeeper.restore(this, sb); SessionKeeper.sync(this, sb); }
                String base = HostStore.base(this);
                if (base == null) { Thread.sleep(5000); continue; }
                long cursor = prefs.getLong("cursor", -1);
                String url = base + "api.php?action=mobile.events" + (cursor >= 0 ? "&after=" + cursor : "");
                HttpURLConnection c = (HttpURLConnection) new URL(url).openConnection();
                c.setConnectTimeout(10000); c.setReadTimeout(15000);
                String cookie = CookieManager.getInstance().getCookie(base);
                if (cookie != null) c.setRequestProperty("Cookie", cookie);
                c.setRequestProperty("User-Agent", WebSettings.getDefaultUserAgent(this) + " LChatAndroid/" + BuildConfigLite.VERSION);
                c.setRequestProperty("Accept", "application/json");
                int code = c.getResponseCode();
                if (code == 401 || code == 403) {
                    c.disconnect();
                    // Not signed in yet: keep waiting quietly (the user may log in inside the app).
                    unauth++;
                    Thread.sleep(Math.min(60000, 5000L * unauth));
                    continue;
                }
                unauth = 0;
                if (code != 200) throw new Exception("HTTP " + code);
                JSONObject j = new JSONObject(read(c.getInputStream()));
                c.disconnect();
                fails = 0;
                prefs.edit().putLong("cursor", j.optLong("cursor", Math.max(cursor, 0))).apply();
                handleCalls(j.optJSONArray("incoming_calls"), base, vis);
                if (cursor >= 0 && !vis) handleMessages(j.optJSONArray("messages"), base);
                String csrf = j.optString("csrf", "");
                if (vis || now - lastToolsPoll >= 30000) {
                    lastToolsPoll = now;
                    pollReminders(base, csrf, vis);
                }
                Thread.sleep(vis ? 2000 : 4000);
            } catch (InterruptedException e) {
                return;
            } catch (Exception e) {
                fails++;
                try { Thread.sleep(Math.min(30000, 3000L * fails)); } catch (InterruptedException ie) { return; }
            }
        }
    }

    private static String read(InputStream in) throws Exception {
        ByteArrayOutputStream o = new ByteArrayOutputStream();
        byte[] b = new byte[8192]; int n;
        while ((n = in.read(b)) > 0) o.write(b, 0, n);
        in.close();
        return o.toString("UTF-8");
    }

    private void handleCalls(JSONArray calls, String base, boolean vis) {
        NotificationManager nm = getSystemService(NotificationManager.class);
        JSONObject call = null;
        if (calls != null) for (int i = 0; i < calls.length(); i++) {
            JSONObject o = calls.optJSONObject(i);
            if (o != null && !declinedTokens.contains(o.optString("token"))) { call = o; break; }
        }
        if (call == null || CallService.active || vis) {
            if (shownCall != null) { nm.cancel(Notifs.ID_INCOMING); shownCall = null; }
            return;
        }
        String token = call.optString("token");
        if (token.equals(shownCall)) return;
        shownCall = token;
        String caller = call.optString("caller", "LChat");
        boolean video = call.optBoolean("video", false) || "1".equals(call.optString("video"));
        String callUrl = base + "index.php?call=" + token;

        PendingIntent full = PendingIntent.getActivity(this, 10, new Intent(this, MainActivity.class)
                        .putExtra(MainActivity.EXTRA_URL, callUrl).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP),
                PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
        PendingIntent accept = PendingIntent.getActivity(this, 11, new Intent(this, MainActivity.class)
                        .putExtra(MainActivity.EXTRA_URL, callUrl + "&lchat_autojoin=1").addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP),
                PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
        PendingIntent decline = PendingIntent.getBroadcast(this, 12, new Intent(this, ActionReceiver.class)
                        .setAction(ActionReceiver.DECLINE).putExtra("token", token),
                PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
        Notification n = new NotificationCompat.Builder(this, Notifs.CH_INCOMING)
                .setSmallIcon(R.drawable.ic_call)
                .setContentTitle(caller)
                .setContentText(video ? "Входящий видеозвонок" : "Входящий звонок")
                .setPriority(NotificationCompat.PRIORITY_MAX)
                .setCategory(NotificationCompat.CATEGORY_CALL)
                .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
                .setFullScreenIntent(full, true)
                .setContentIntent(full)
                .setOngoing(true)
                .setAutoCancel(true)
                .setTimeoutAfter(60000)
                .addAction(0, "Отклонить", decline)
                .addAction(0, "Ответить", accept)
                .build();
        n.flags |= Notification.FLAG_INSISTENT;
        try { nm.notify(Notifs.ID_INCOMING, n); } catch (SecurityException ignored) { }
    }

    private void handleMessages(JSONArray items, String base) {
        if (items == null) return;
        NotificationManager nm = getSystemService(NotificationManager.class);
        for (int i = 0; i < items.length(); i++) {
            JSONObject m = items.optJSONObject(i);
            if (m == null) continue;
            int chat = m.optInt("chat_id");
            String name = m.optString("name"), title = m.optString("title"), kind = m.optString("kind");
            String body = m.optString("body");
            if (body.length() > 300) body = body.substring(0, 300) + "…";
            PendingIntent pi = PendingIntent.getActivity(this, 1000 + chat, new Intent(this, MainActivity.class)
                            .putExtra(MainActivity.EXTRA_URL, base + "index.php?chat=" + chat).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP),
                    PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
            Notification n = new NotificationCompat.Builder(this, Notifs.CH_MESSAGES)
                    .setSmallIcon(R.drawable.ic_stat)
                    .setContentTitle("direct".equals(kind) || title.isEmpty() ? name : title)
                    .setContentText("direct".equals(kind) ? body : name + ": " + body)
                    .setStyle(new NotificationCompat.BigTextStyle().bigText("direct".equals(kind) ? body : name + ": " + body))
                    .setCategory(NotificationCompat.CATEGORY_MESSAGE)
                    .setPriority(NotificationCompat.PRIORITY_HIGH)
                    .setAutoCancel(true)
                    .setContentIntent(pi).build();
            try { nm.notify("chat", chat, n); } catch (SecurityException ignored) { }
        }
    }


    private void pollReminders(String base, String csrf, boolean vis) {
        NotificationManager nm = getSystemService(NotificationManager.class);
        if (vis) {
            for (Integer id : shownReminderIds) {
                try { nm.cancel("reminder", id); } catch (Exception ignored) { }
            }
            shownReminderIds.clear();
            shownReminders.clear();
            return;
        }
        try {
            HttpURLConnection c = (HttpURLConnection) new URL(base + "api.php?action=chats").openConnection();
            c.setConnectTimeout(10000); c.setReadTimeout(15000);
            String cookie = CookieManager.getInstance().getCookie(base);
            if (cookie != null) c.setRequestProperty("Cookie", cookie);
            c.setRequestProperty("User-Agent", WebSettings.getDefaultUserAgent(this) + " LChatAndroid/" + BuildConfigLite.VERSION);
            c.setRequestProperty("Accept", "application/json");
            int code = c.getResponseCode();
            if (code != 200) { c.disconnect(); return; }
            JSONObject j = new JSONObject(read(c.getInputStream()));
            c.disconnect();
            JSONArray items = j.optJSONArray("reminders");
            if (items == null) return;
            for (int i = 0; i < items.length(); i++) {
                JSONObject m = items.optJSONObject(i);
                if (m == null) continue;
                int mid = m.optInt("message_id");
                int chat = m.optInt("chat_id");
                String at = m.optString("remind_at");
                String key = mid + ":" + at;
                if (mid <= 0 || shownReminders.contains(key)) continue;
                shownReminders.add(key);
                shownReminderIds.add(mid);
                String body = m.optString("body");
                if (body.length() > 300) body = body.substring(0, 300) + "…";
                String openUrl = base + "index.php?chat=" + chat + "&lchat_msg=" + mid;
                PendingIntent open = PendingIntent.getActivity(this, 2000 + mid, new Intent(this, MainActivity.class)
                                .putExtra(MainActivity.EXTRA_URL, openUrl)
                                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP),
                        PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
                PendingIntent ack = PendingIntent.getBroadcast(this, 3000 + mid, new Intent(this, ActionReceiver.class)
                                .setAction(ActionReceiver.ACK_REMINDER)
                                .putExtra("message_id", mid)
                                .putExtra("base", base)
                                .putExtra("csrf", csrf == null ? "" : csrf),
                        PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
                Notification n = new NotificationCompat.Builder(this, Notifs.CH_REMINDERS)
                        .setSmallIcon(R.drawable.ic_stat)
                        .setContentTitle("Напоминание")
                        .setContentText(body)
                        .setStyle(new NotificationCompat.BigTextStyle().bigText(body))
                        .setCategory(NotificationCompat.CATEGORY_REMINDER)
                        .setPriority(NotificationCompat.PRIORITY_HIGH)
                        .setAutoCancel(true)
                        .setContentIntent(open)
                        .addAction(0, "Открыть", open)
                        .addAction(0, "Понятно", ack)
                        .build();
                try { nm.notify("reminder", mid, n); } catch (SecurityException ignored) { }
            }
        } catch (Exception ignored) { }
    }

    static void ackReminder(Context ctx, int messageId, String base, String csrf) {
        if (messageId <= 0 || base == null || base.isEmpty()) return;
        shownReminders.add(messageId + ":acked");
        shownReminderIds.remove(messageId);
        try { ctx.getSystemService(NotificationManager.class).cancel("reminder", messageId); } catch (Exception ignored) { }
        final String csrfToken = csrf == null ? "" : csrf;
        new Thread(() -> {
            try {
                HttpURLConnection c = (HttpURLConnection) new URL(base + "api.php?action=tools.reminder.ack").openConnection();
                c.setConnectTimeout(10000); c.setReadTimeout(15000);
                c.setRequestMethod("POST");
                c.setDoOutput(true);
                String cookie = CookieManager.getInstance().getCookie(base);
                if (cookie != null) c.setRequestProperty("Cookie", cookie);
                c.setRequestProperty("Content-Type", "application/json");
                if (!csrfToken.isEmpty()) c.setRequestProperty("X-CSRF-Token", csrfToken);
                c.setRequestProperty("Accept", "application/json");
                byte[] body = ("{\"message_id\":" + messageId + "}").getBytes("UTF-8");
                c.getOutputStream().write(body);
                c.getResponseCode();
                c.disconnect();
            } catch (Exception ignored) { }
        }, "lchat-ack-reminder").start();
    }

    @Override public void onDestroy() {
        stop = true; running = false;
        if (worker != null) worker.interrupt();
        super.onDestroy();
    }

    @Override public IBinder onBind(Intent intent) { return null; }
}
