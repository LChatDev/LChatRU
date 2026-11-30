package su.lbs.lchat;

import android.app.NotificationManager;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;

public class ActionReceiver extends BroadcastReceiver {
    static final String HANGUP = "su.lbs.lchat.HANGUP";
    static final String DECLINE = "su.lbs.lchat.DECLINE";
    static final String ACK_REMINDER = "su.lbs.lchat.ACK_REMINDER";
    static final String KEEPALIVE = "su.lbs.lchat.KEEPALIVE";

    @Override
    public void onReceive(Context c, Intent i) {
        if (HANGUP.equals(i.getAction())) {
            MainActivity m = MainActivity.current;
            if (m != null) m.js("window.__lchatHangup&&window.__lchatHangup()");
            else CallService.stop(c);
        } else if (DECLINE.equals(i.getAction())) {
            String token = i.getStringExtra("token");
            WatchService.declined(token);
            c.getSystemService(NotificationManager.class).cancel(Notifs.ID_INCOMING);
        } else if (ACK_REMINDER.equals(i.getAction())) {
            int mid = i.getIntExtra("message_id", 0);
            String base = i.getStringExtra("base");
            String csrf = i.getStringExtra("csrf");
            WatchService.ackReminder(c, mid, base, csrf);
        } else if (KEEPALIVE.equals(i.getAction())) {
            // Periodic session keepalive (works even when WatchService was stopped by the system).
            final PendingResult pr = goAsync();
            final Context app = c.getApplicationContext();
            new Thread(() -> {
                try {
                    String base = SessionKeeper.savedBase(app);
                    if (base != null) SessionKeeper.ping(app, base);
                    WatchService.ensure(app);
                } finally { pr.finish(); }
            }, "lchat-keepalive").start();
        }
    }
}
