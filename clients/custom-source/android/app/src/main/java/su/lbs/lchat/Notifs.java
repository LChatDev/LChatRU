package su.lbs.lchat;

import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.content.Context;
import android.media.AudioAttributes;
import android.media.RingtoneManager;
import android.os.Build;

final class Notifs {
    static final String CH_CALL_ACTIVE = "call_active";
    static final String CH_INCOMING = "incoming_call_v2";
    static final String CH_MESSAGES = "messages";
    static final String CH_REMINDERS = "reminders";
    static final String CH_WATCH = "background";
    static final int ID_CALL = 1, ID_WATCH = 2, ID_INCOMING = 3;

    static void init(Context c) {
        if (Build.VERSION.SDK_INT < 26) return;
        NotificationManager nm = c.getSystemService(NotificationManager.class);
        NotificationChannel active = new NotificationChannel(CH_CALL_ACTIVE, "Текущий звонок", NotificationManager.IMPORTANCE_LOW);
        active.setShowBadge(false);
        NotificationChannel in = new NotificationChannel(CH_INCOMING, "Входящие звонки", NotificationManager.IMPORTANCE_HIGH);
        in.setSound(RingtoneManager.getDefaultUri(RingtoneManager.TYPE_RINGTONE),
                new AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_NOTIFICATION_RINGTONE)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION).build());
        in.enableVibration(true);
        in.setVibrationPattern(new long[]{0, 800, 600, 800, 600, 800});
        in.setLockscreenVisibility(android.app.Notification.VISIBILITY_PUBLIC);
        NotificationChannel msg = new NotificationChannel(CH_MESSAGES, "Сообщения", NotificationManager.IMPORTANCE_HIGH);
        NotificationChannel rem = new NotificationChannel(CH_REMINDERS, "Напоминания", NotificationManager.IMPORTANCE_HIGH);
        rem.enableVibration(true);
        rem.setDescription("Напоминания о сообщениях из закладок, даже когда LChat свёрнут.");
        NotificationChannel watch = new NotificationChannel(CH_WATCH, "Ожидание звонков в фоне", NotificationManager.IMPORTANCE_MIN);
        watch.setShowBadge(false);
        watch.setDescription("Нужно, чтобы входящие звонки, сообщения и напоминания приходили, когда LChat свёрнут. Уведомление можно скрыть в настройках этого канала.");
        nm.createNotificationChannel(active);
        nm.createNotificationChannel(in);
        nm.createNotificationChannel(msg);
        nm.createNotificationChannel(rem);
        nm.createNotificationChannel(watch);
    }
    private Notifs() {}
}
