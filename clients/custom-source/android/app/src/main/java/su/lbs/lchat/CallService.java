package su.lbs.lchat;

import android.Manifest;
import android.app.Notification;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.content.pm.ServiceInfo;
import android.media.AudioAttributes;
import android.media.AudioDeviceInfo;
import android.media.AudioFocusRequest;
import android.media.AudioManager;
import android.net.wifi.WifiManager;
import android.os.Build;
import android.os.Handler;
import android.os.IBinder;
import android.os.Looper;
import android.os.PowerManager;

import androidx.core.app.NotificationCompat;

import java.util.List;

/** Keeps a WebRTC call alive and audible: foreground service (mic/camera),
 *  communication audio mode + focus, speaker/earpiece routing, wake/wifi locks. */
public class CallService extends Service {
    static volatile boolean active = false;
    static boolean video = false, userChoseRoute = false, wantSpeaker = false;
    static int connected = 0;
    static long startedAt = 0;

    private PowerManager.WakeLock cpu, proximity;
    private WifiManager.WifiLock wifi;
    private AudioFocusRequest focus;
    private int savedMode = AudioManager.MODE_NORMAL;
    private final Handler h = new Handler(Looper.getMainLooper());

    static void start(Context c, boolean isVideo, int conn) {
        boolean first = !active;
        boolean videoTurnedOn = isVideo && !video;
        video = isVideo; connected = conn;
        if (first) { active = true; userChoseRoute = false; startedAt = System.currentTimeMillis(); wantSpeaker = isVideo && !headsetConnected(c); }
        else if (videoTurnedOn && !userChoseRoute && !headsetConnected(c)) wantSpeaker = true;
        Intent i = new Intent(c, CallService.class);
        try {
            if (Build.VERSION.SDK_INT >= 26) c.startForegroundService(i); else c.startService(i);
        } catch (Exception e) {
            // e.g. background start not allowed: still route audio from here
            applyRoute(c);
        }
    }

    static void stop(Context c) {
        if (!active) return;
        active = false;
        c.stopService(new Intent(c, CallService.class));
    }

    static boolean headsetConnected(Context c) {
        AudioManager am = c.getSystemService(AudioManager.class);
        if (Build.VERSION.SDK_INT >= 23) {
            for (AudioDeviceInfo d : am.getDevices(AudioManager.GET_DEVICES_OUTPUTS)) {
                int t = d.getType();
                if (t == AudioDeviceInfo.TYPE_WIRED_HEADSET || t == AudioDeviceInfo.TYPE_WIRED_HEADPHONES
                        || t == AudioDeviceInfo.TYPE_BLUETOOTH_SCO || t == AudioDeviceInfo.TYPE_USB_HEADSET
                        || (Build.VERSION.SDK_INT >= 31 && t == AudioDeviceInfo.TYPE_BLE_HEADSET)) return true;
            }
        }
        return false;
    }

    static boolean isSpeakerOn(Context c) {
        AudioManager am = c.getSystemService(AudioManager.class);
        if (Build.VERSION.SDK_INT >= 31) {
            AudioDeviceInfo d = am.getCommunicationDevice();
            return d != null && d.getType() == AudioDeviceInfo.TYPE_BUILTIN_SPEAKER;
        }
        return am.isSpeakerphoneOn();
    }

    static void setSpeaker(Context c, boolean on, boolean byUser) {
        if (byUser) userChoseRoute = true;
        wantSpeaker = on;
        applyRoute(c);
        MainActivity m = MainActivity.current;
        if (m != null) m.js("window.__lchatPaintSpeaker&&window.__lchatPaintSpeaker()");
        if (inst != null) inst.updateProximity();
    }

    static void applyRoute(Context c) {
        AudioManager am = c.getSystemService(AudioManager.class);
        if (active && am.getMode() != AudioManager.MODE_IN_COMMUNICATION) am.setMode(AudioManager.MODE_IN_COMMUNICATION);
        if (Build.VERSION.SDK_INT >= 31) {
            if (wantSpeaker) {
                List<AudioDeviceInfo> list = am.getAvailableCommunicationDevices();
                for (AudioDeviceInfo d : list) if (d.getType() == AudioDeviceInfo.TYPE_BUILTIN_SPEAKER) { am.setCommunicationDevice(d); break; }
            } else {
                AudioDeviceInfo cur = am.getCommunicationDevice();
                if (cur != null && cur.getType() == AudioDeviceInfo.TYPE_BUILTIN_SPEAKER) {
                    boolean set = false;
                    for (AudioDeviceInfo d : am.getAvailableCommunicationDevices())
                        if (d.getType() == AudioDeviceInfo.TYPE_BUILTIN_EARPIECE) { am.setCommunicationDevice(d); set = true; break; }
                    if (!set) am.clearCommunicationDevice();
                }
            }
        } else {
            am.setSpeakerphoneOn(wantSpeaker);
        }
    }

    static CallService inst;

    @Override public void onCreate() {
        super.onCreate();
        inst = this;
        Notifs.init(this);
        AudioManager am = getSystemService(AudioManager.class);
        savedMode = am.getMode();
        am.setMode(AudioManager.MODE_IN_COMMUNICATION);
        if (Build.VERSION.SDK_INT >= 26) {
            focus = new AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN_TRANSIENT)
                    .setAudioAttributes(new AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_VOICE_COMMUNICATION)
                            .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH).build())
                    .setOnAudioFocusChangeListener(f -> {}).build();
            am.requestAudioFocus(focus);
        } else am.requestAudioFocus(null, AudioManager.STREAM_VOICE_CALL, AudioManager.AUDIOFOCUS_GAIN_TRANSIENT);
        setVolumeControl();
        PowerManager pm = getSystemService(PowerManager.class);
        cpu = pm.newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "lchat:call");
        cpu.acquire(6 * 60 * 60 * 1000L);
        WifiManager wm = (WifiManager) getApplicationContext().getSystemService(WIFI_SERVICE);
        wifi = wm.createWifiLock(Build.VERSION.SDK_INT >= 29 ? WifiManager.WIFI_MODE_FULL_LOW_LATENCY : WifiManager.WIFI_MODE_FULL_HIGH_PERF, "lchat:call");
        wifi.setReferenceCounted(false);
        wifi.acquire();
    }

    void setVolumeControl() {
        MainActivity m = MainActivity.current;
        if (m != null) m.setVolumeControlStream(AudioManager.STREAM_VOICE_CALL);
    }

    @Override public int onStartCommand(Intent intent, int flags, int startId) {
        Notification n = buildNotification();
        try {
            if (Build.VERSION.SDK_INT >= 30) {
                int type = 0;
                if (checkSelfPermission(Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED) type |= ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE;
                if (video && checkSelfPermission(Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED) type |= ServiceInfo.FOREGROUND_SERVICE_TYPE_CAMERA;
                if (type == 0) type = ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE;
                startForeground(Notifs.ID_CALL, n, type);
            } else startForeground(Notifs.ID_CALL, n);
        } catch (Exception e) {
            // Could not become a foreground service; keep routing anyway.
        }
        if (!active) { stopSelf(); return START_NOT_STICKY; }
        applyRoute(this);
        // Chromium may re-route when media starts; re-apply our choice shortly after.
        h.postDelayed(() -> { if (active) applyRoute(this); updateProximity(); }, 1500);
        updateProximity();
        return START_NOT_STICKY;
    }

    void updateProximity() {
        PowerManager pm = getSystemService(PowerManager.class);
        boolean want = active && !video && !wantSpeaker && !headsetConnected(this) && pm.isWakeLockLevelSupported(PowerManager.PROXIMITY_SCREEN_OFF_WAKE_LOCK);
        if (want && proximity == null) {
            proximity = pm.newWakeLock(PowerManager.PROXIMITY_SCREEN_OFF_WAKE_LOCK, "lchat:proximity");
            proximity.acquire(6 * 60 * 60 * 1000L);
        } else if (!want && proximity != null) {
            if (proximity.isHeld()) proximity.release();
            proximity = null;
        }
    }

    Notification buildNotification() {
        Intent open = new Intent(this, MainActivity.class).addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP);
        PendingIntent pi = PendingIntent.getActivity(this, 1, open, PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
        PendingIntent hang = PendingIntent.getBroadcast(this, 2, new Intent(this, ActionReceiver.class).setAction(ActionReceiver.HANGUP),
                PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
        return new NotificationCompat.Builder(this, Notifs.CH_CALL_ACTIVE)
                .setSmallIcon(R.drawable.ic_call)
                .setContentTitle(video ? "Видеозвонок LChat" : "Звонок LChat")
                .setContentText(connected > 0 ? "Идёт разговор" : "Соединение…")
                .setOngoing(true)
                .setUsesChronometer(true)
                .setWhen(startedAt)
                .setCategory(NotificationCompat.CATEGORY_CALL)
                .setContentIntent(pi)
                .addAction(0, "Завершить", hang)
                .build();
    }

    @Override public void onDestroy() {
        inst = null;
        h.removeCallbacksAndMessages(null);
        AudioManager am = getSystemService(AudioManager.class);
        if (Build.VERSION.SDK_INT >= 31) am.clearCommunicationDevice(); else am.setSpeakerphoneOn(false);
        if (Build.VERSION.SDK_INT >= 26 && focus != null) am.abandonAudioFocusRequest(focus); else am.abandonAudioFocus(null);
        am.setMode(savedMode == AudioManager.MODE_IN_COMMUNICATION ? AudioManager.MODE_NORMAL : savedMode);
        if (cpu != null && cpu.isHeld()) cpu.release();
        if (proximity != null && proximity.isHeld()) proximity.release();
        if (wifi != null && wifi.isHeld()) wifi.release();
        MainActivity m = MainActivity.current;
        if (m != null) m.setVolumeControlStream(AudioManager.USE_DEFAULT_STREAM_TYPE);
        super.onDestroy();
    }

    @Override public IBinder onBind(Intent intent) { return null; }
}
