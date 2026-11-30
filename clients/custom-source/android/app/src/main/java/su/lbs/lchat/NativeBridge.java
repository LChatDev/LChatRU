package su.lbs.lchat;

import android.content.ContentValues;
import android.net.Uri;
import android.os.Build;
import android.os.Environment;
import android.provider.MediaStore;
import android.util.Base64;
import android.webkit.JavascriptInterface;
import android.widget.Toast;

import java.io.File;
import java.io.FileOutputStream;
import java.io.OutputStream;

/** Small JS interface exposed as window.LChatNative. Only used by the app's own shim. */
public class NativeBridge {
    private final MainActivity a;
    NativeBridge(MainActivity a) { this.a = a; }

    @JavascriptInterface
    public void callState(boolean active, boolean video, int connected) {
        a.runOnUiThread(() -> {
            a.onCallState(active, video);
            if (active) CallService.start(a, video, connected);
            else CallService.stop(a);
        });
    }

    @JavascriptInterface public boolean isSpeakerOn() { return CallService.isSpeakerOn(a); }

    @JavascriptInterface
    public void setSpeaker(boolean on) { a.runOnUiThread(() -> CallService.setSpeaker(a, on, true)); }

    @JavascriptInterface
    public void setBars(String css) {
        java.util.regex.Matcher m = java.util.regex.Pattern.compile("rgba?\\((\\d+),\\s*(\\d+),\\s*(\\d+)").matcher(css == null ? "" : css);
        if (!m.find()) return;
        int r = Integer.parseInt(m.group(1)), g = Integer.parseInt(m.group(2)), b = Integer.parseInt(m.group(3));
        a.runOnUiThread(() -> a.setBars(android.graphics.Color.rgb(r, g, b)));
    }

    @JavascriptInterface public String version() { return BuildConfigLite.VERSION; }

    /** Custom-host build: show which server we are on and let the user switch. */
    @JavascriptInterface public String serverLabel() { return HostStore.label(a.base); }
    @JavascriptInterface public void changeServer() { a.runOnUiThread(a::changeServer); }

    @JavascriptInterface
    public void saveBase64(String name, String mime, String b64) {
        try {
            byte[] data = Base64.decode(b64, Base64.DEFAULT);
            String safe = name.replaceAll("[\\\\/:*?\"<>|]", "_");
            if (Build.VERSION.SDK_INT >= 29) {
                ContentValues v = new ContentValues();
                v.put(MediaStore.Downloads.DISPLAY_NAME, safe);
                v.put(MediaStore.Downloads.MIME_TYPE, mime);
                v.put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS);
                Uri u = a.getContentResolver().insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, v);
                try (OutputStream o = a.getContentResolver().openOutputStream(u)) { o.write(data); }
            } else {
                File dir = Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS);
                dir.mkdirs();
                try (FileOutputStream o = new FileOutputStream(new File(dir, safe))) { o.write(data); }
            }
            a.runOnUiThread(() -> Toast.makeText(a, "Сохранено в «Загрузки»: " + safe, Toast.LENGTH_SHORT).show());
        } catch (Exception e) {
            a.runOnUiThread(() -> Toast.makeText(a, "Не удалось сохранить файл", Toast.LENGTH_SHORT).show());
        }
    }
}
