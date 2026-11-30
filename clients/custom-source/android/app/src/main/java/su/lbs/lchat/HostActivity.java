package su.lbs.lchat;

import android.app.Activity;
import android.app.AlertDialog;
import android.content.Intent;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.Drawable;
import android.graphics.drawable.GradientDrawable;
import android.graphics.drawable.LayerDrawable;
import android.graphics.drawable.StateListDrawable;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.text.InputType;
import android.util.TypedValue;
import android.view.Gravity;
import android.view.KeyEvent;
import android.view.View;
import android.view.ViewGroup;
import android.view.inputmethod.EditorInfo;
import android.view.inputmethod.InputMethodManager;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;
import android.widget.Toast;

import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.net.ConnectException;
import java.net.HttpURLConnection;
import java.net.SocketTimeoutException;
import java.net.URL;
import java.net.UnknownHostException;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;

import javax.net.ssl.SSLException;

/** First-launch / "Сменить сервер" screen: asks for the LChat server, checks it really is LChat, saves it. */
public class HostActivity extends Activity {
    public static final String EXTRA_CHANGE = "change";
    static final int BG = 0xFF070C26, PANEL = 0xFF0B1440, BRAND = 0xFF0433C4, BRAND_HI = 0xFF3F6BFF,
            INK = 0xFFE9EEFF, MUTED = 0xFF8C9AD6, ERR = 0xFFFF5A6E, OK = 0xFF3DDC84, WARN = 0xFFFFC857, SHADOW = 0xFF02040F;

    Typeface pixel, mono;
    EditText input;
    TextView status;
    Button go;
    LinearLayout recentBox;
    volatile boolean busy = false;
    final Handler ui = new Handler(Looper.getMainLooper());

    @Override protected void onCreate(Bundle state) {
        super.onCreate(state);
        if (getIntent().getBooleanExtra("lchat_debug", false)) HostStore.prefs(this).edit().putBoolean("debug", true).apply();
        if (isChange() && CallService.active) {
            Toast.makeText(this, "Сначала завершите звонок", Toast.LENGTH_LONG).show();
            finish(); return;
        }
        getWindow().setStatusBarColor(BG); getWindow().setNavigationBarColor(BG);
        try { pixel = Typeface.createFromAsset(getAssets(), "site/assets/lx/fonts/PressStart2P.ttf"); } catch (Exception e) { pixel = Typeface.MONOSPACE; }
        try { mono = Typeface.createFromAsset(getAssets(), "site/assets/lx/fonts/IBMPlexMono-Regular.ttf"); } catch (Exception e) { mono = Typeface.MONOSPACE; }
        build();
        String pre = getIntent().getStringExtra("host");
        if (pre != null) input.setText(pre);
    }

    @Override protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent); setIntent(intent);
        String pre = intent.getStringExtra("host");
        if (pre != null && input != null && !busy) { input.setText(pre); status.setVisibility(View.GONE); }
    }

    boolean isChange() {
        Bundle x = getIntent().getExtras();
        Object v = x == null ? null : x.get(EXTRA_CHANGE);
        return v != null && "true".equals(String.valueOf(v)); // boolean from the app, string from the launcher shortcut
    }

    int dp(float v) { return (int) TypedValue.applyDimension(TypedValue.COMPLEX_UNIT_DIP, v, getResources().getDisplayMetrics()); }

    /** Flat pixel block: hard border + offset shadow, no rounded corners. */
    Drawable block(int face, int border, boolean shadow) {
        GradientDrawable f = new GradientDrawable(); f.setColor(face); f.setStroke(dp(2), border); f.setCornerRadius(0);
        if (!shadow) return f;
        GradientDrawable s = new GradientDrawable(); s.setColor(SHADOW); s.setCornerRadius(0);
        LayerDrawable l = new LayerDrawable(new Drawable[]{s, f});
        l.setLayerInset(0, dp(4), dp(4), 0, 0); l.setLayerInset(1, 0, 0, dp(4), dp(4));
        return l;
    }

    Button pixelButton(String text, int face, int border, View.OnClickListener click) {
        Button b = new Button(this);
        b.setText(text); b.setAllCaps(false); b.setTypeface(pixel); b.setTextSize(11); b.setTextColor(Color.WHITE);
        b.setStateListAnimator(null); b.setLetterSpacing(0.04f);
        StateListDrawable st = new StateListDrawable();
        st.addState(new int[]{android.R.attr.state_pressed}, block(border, border, false));
        st.addState(new int[]{}, block(face, border, true));
        b.setBackground(st); b.setPadding(dp(14), dp(14), dp(18), dp(18));
        b.setOnClickListener(click);
        return b;
    }

    TextView text(String s, Typeface tf, float sp, int color) {
        TextView t = new TextView(this); t.setText(s); t.setTypeface(tf); t.setTextSize(sp); t.setTextColor(color);
        t.setLineSpacing(dp(3), 1f); return t;
    }

    LinearLayout.LayoutParams lp(int top) {
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT);
        p.topMargin = dp(top); return p;
    }

    void build() {
        ScrollView sv = new ScrollView(this); sv.setFillViewport(true); sv.setBackgroundColor(BG);
        LinearLayout col = new LinearLayout(this); col.setOrientation(LinearLayout.VERTICAL);
        col.setPadding(dp(22), dp(36), dp(22), dp(28));
        sv.addView(col);

        LinearLayout brand = new LinearLayout(this); brand.setGravity(Gravity.CENTER_VERTICAL);
        TextView mark = text("L", pixel, 20, Color.WHITE); mark.setGravity(Gravity.CENTER);
        mark.setBackground(block(BRAND, BRAND_HI, true)); mark.setPadding(0, 0, dp(4), dp(4));
        brand.addView(mark, new LinearLayout.LayoutParams(dp(56), dp(56)));
        LinearLayout names = new LinearLayout(this); names.setOrientation(LinearLayout.VERTICAL); names.setPadding(dp(16), 0, 0, 0);
        names.addView(text("LCHAT", pixel, 18, Color.WHITE));
        TextView sub = text("CUSTOM", pixel, 10, BRAND_HI); sub.setPadding(0, dp(8), 0, 0); names.addView(sub);
        brand.addView(names);
        col.addView(brand);

        TextView intro = text("Подключитесь к своему серверу LChat: на хостинге, на домашнем ПК или в локальной сети.", mono, 14, INK);
        col.addView(intro, lp(26));

        LinearLayout card = new LinearLayout(this); card.setOrientation(LinearLayout.VERTICAL);
        card.setBackground(block(PANEL, 0xFF1D2B6B, true)); card.setPadding(dp(16), dp(16), dp(20), dp(20));
        col.addView(card, lp(22));

        card.addView(text("АДРЕС СЕРВЕРА", pixel, 9, MUTED));
        input = new EditText(this);
        input.setSingleLine(true); input.setTypeface(mono); input.setTextSize(16); input.setTextColor(Color.WHITE); input.setHintTextColor(0xFF56609A);
        input.setHint("chat.example.com");
        input.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI | InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS);
        input.setImeOptions(EditorInfo.IME_ACTION_GO);
        input.setBackground(block(BG, BRAND_HI, false)); input.setPadding(dp(12), dp(12), dp(12), dp(12));
        input.setOnEditorActionListener((v, id, ev) -> {
            if (id == EditorInfo.IME_ACTION_GO || (ev != null && ev.getKeyCode() == KeyEvent.KEYCODE_ENTER)) { check(); return true; }
            return false;
        });
        card.addView(input, lp(10));
        TextView hint = text("Можно указать порт и папку: 192.168.1.10:8080 или example.com/lchat. Префикс https:// добавится сам, http:// — только для локальной сети.", mono, 12, MUTED);
        card.addView(hint, lp(10));

        go = pixelButton("ПОДКЛЮЧИТЬСЯ ▶", BRAND, BRAND_HI, v -> check());
        card.addView(go, lp(16));

        status = text("", mono, 13, MUTED); status.setVisibility(View.GONE);
        col.addView(status, lp(16));

        String cur = HostStore.base(this);
        if (cur != null) {
            TextView now = text("Сейчас: " + HostStore.label(cur), mono, 13, INK);
            col.addView(now, lp(18));
            Button back = pixelButton("◀ ОСТАТЬСЯ НА ЭТОМ СЕРВЕРЕ", PANEL, 0xFF1D2B6B, v -> openApp(false));
            col.addView(back, lp(10));
        }

        col.addView(text("БЫСТРЫЙ ВЫБОР", pixel, 9, MUTED), lp(26));
        recentBox = new LinearLayout(this); recentBox.setOrientation(LinearLayout.VERTICAL);
        col.addView(recentBox, lp(4));
        fillRecent();

        TextView foot = text("Сервер должен быть установлен из репозиториев LChatDev (LChat / LChatRU / LChatHost+LChatWeb). Звонки идут через TURN, который настроен на вашем сервере.", mono, 11, 0xFF56609A);
        col.addView(foot, lp(26));
        setContentView(sv);
    }

    void fillRecent() {
        recentBox.removeAllViews();
        List<String> items = new ArrayList<>(HostStore.recent(this));
        if (!items.contains(HostStore.OFFICIAL)) items.add(HostStore.OFFICIAL);
        for (String b : items) {
            boolean official = b.equals(HostStore.OFFICIAL);
            String label = HostStore.label(b) + (official ? "  · официальный" : "");
            Button chip = pixelButton(label, 0xFF0E1A52, 0xFF24357F, v -> { input.setText(b); check(); });
            chip.setTypeface(mono); chip.setTextSize(13); chip.setGravity(Gravity.START | Gravity.CENTER_VERTICAL);
            if (!official) chip.setOnLongClickListener(v -> {
                new AlertDialog.Builder(this).setTitle("Убрать из списка?").setMessage(HostStore.label(b))
                        .setPositiveButton("Убрать", (d, w) -> { HostStore.forget(this, b); fillRecent(); })
                        .setNegativeButton("Отмена", null).show();
                return true;
            });
            recentBox.addView(chip, lp(8));
        }
    }

    void say(String msg, int color) {
        ui.post(() -> { status.setVisibility(View.VISIBLE); status.setTextColor(color); status.setText(msg); });
    }

    void setBusy(boolean b) {
        busy = b;
        ui.post(() -> { go.setEnabled(!b); go.setAlpha(b ? 0.6f : 1f); go.setText(b ? "ПРОВЕРЯЮ…" : "ПОДКЛЮЧИТЬСЯ ▶"); input.setEnabled(!b); });
    }

    // ---- validation ----

    static final class Found { String base, name; }
    static final class Reject extends Exception { Reject(String m) { super(m); } }

    void check() {
        if (busy) return;
        String raw = input.getText().toString().trim();
        if (raw.isEmpty()) { say("Введите адрес сервера.", ERR); return; }
        InputMethodManager imm = (InputMethodManager) getSystemService(INPUT_METHOD_SERVICE);
        if (imm != null) imm.hideSoftInputFromWindow(input.getWindowToken(), 0);
        List<String> cands;
        try { cands = candidates(raw); } catch (Reject r) { say(r.getMessage(), ERR); return; }
        setBusy(true);
        say("Проверяю " + HostStore.label(cands.get(0)) + " …", MUTED);
        new Thread(() -> {
            String err = null; Found f = null;
            for (String c : cands) {
                try { f = probe(c); break; }
                catch (Reject r) { err = r.getMessage(); }
                catch (Exception e) { err = describe(e); }
            }
            setBusy(false);
            if (f == null) { say("✖ " + err, ERR); return; }
            Found ok = f;
            ui.post(() -> accepted(ok));
        }, "lchat-host-check").start();
    }

    /** Turns user input into base URLs to try (https first; http as a fallback only for LAN hosts). */
    static List<String> candidates(String raw) throws Reject {
        String s = raw.replaceAll("\\s+", "");
        String scheme = null;
        String low = s.toLowerCase(Locale.ROOT);
        if (low.startsWith("https://")) { scheme = "https"; s = s.substring(8); }
        else if (low.startsWith("http://")) { scheme = "http"; s = s.substring(7); }
        else if (low.contains("://")) throw new Reject("Поддерживаются только адреса http:// и https://.");
        int q = s.indexOf('?'); if (q >= 0) s = s.substring(0, q);
        int h = s.indexOf('#'); if (h >= 0) s = s.substring(0, h);
        int slash = s.indexOf('/');
        String auth = slash >= 0 ? s.substring(0, slash) : s, path = slash >= 0 ? s.substring(slash) : "/";
        if (auth.isEmpty() || auth.contains("@")) throw new Reject("Неверный адрес сервера.");
        if (path.matches(".*/[^/]+\\.php$")) path = path.substring(0, path.lastIndexOf('/') + 1);
        if (!path.endsWith("/")) path += "/";
        Uri test = Uri.parse("https://" + auth + "/");
        if (test.getHost() == null || test.getHost().isEmpty()) throw new Reject("Неверный адрес сервера.");
        boolean lan = HostStore.isLan(test.getHost());
        if ("http".equals(scheme) && !lan) throw new Reject("По HTTP можно подключаться только к серверу в локальной сети (192.168.x.x, 10.x.x.x, *.local). Для интернета нужен HTTPS.");
        List<String> out = new ArrayList<>();
        if (scheme == null) { out.add("https://" + auth + path); if (lan) out.add("http://" + auth + path); }
        else out.add(scheme + "://" + auth + path);
        return out;
    }

    /** GET api.php?action=me must return LChat's JSON ({user, csrf, ...}); index.php must be a page. */
    static Found probe(String base) throws Exception {
        String url = base + "api.php?action=me";
        HttpURLConnection c = null;
        for (int hop = 0; hop < 5; hop++) {
            c = (HttpURLConnection) new URL(url).openConnection();
            c.setInstanceFollowRedirects(false);
            c.setConnectTimeout(8000); c.setReadTimeout(10000);
            c.setRequestProperty("Accept", "application/json");
            c.setRequestProperty("User-Agent", "LChatAndroid/" + BuildConfigLite.VERSION + " (custom host check)");
            int code = c.getResponseCode();
            if (code >= 300 && code < 400 && c.getHeaderField("Location") != null) {
                URL next = new URL(new URL(url), c.getHeaderField("Location"));
                c.disconnect();
                if ("http".equals(next.getProtocol()) && "https".equals(new URL(url).getProtocol()) && !HostStore.isLan(next.getHost()))
                    throw new Reject("Сервер перенаправляет с HTTPS на HTTP — это небезопасно.");
                url = next.toString();
                continue;
            }
            break;
        }
        int code = c.getResponseCode();
        String finalUrl = c.getURL().toString();
        int at = finalUrl.indexOf("api.php");
        if (at < 0) throw new Reject("Сервер перенаправил запрос не на LChat (" + finalUrl + ").");
        String finalBase = finalUrl.substring(0, at);
        if (code == 503) throw new Reject("Сервер LChat найден, но ещё не настроен (нет config.php / install.php).");
        if (code == 404) throw new Reject("По этому адресу нет LChat (api.php не найден). Проверьте папку.");
        if (code != 200) throw new Reject("Сервер ответил HTTP " + code + ". Это не похоже на LChat.");
        String body = read(c.getInputStream(), 65536);
        c.disconnect();
        JSONObject j;
        try { j = new JSONObject(body); } catch (Exception e) { throw new Reject("Ответ сервера — не JSON. Это не сервер LChat."); }
        if (!j.has("user") || j.optString("csrf", "").length() < 16) throw new Reject("Сервер отвечает, но это не LChat (нет user/csrf в api.php?action=me).");
        // The page itself must load too.
        HttpURLConnection p = (HttpURLConnection) new URL(finalBase + "index.php").openConnection();
        p.setConnectTimeout(8000); p.setReadTimeout(10000); p.setInstanceFollowRedirects(true);
        int pc = p.getResponseCode();
        p.disconnect();
        if (pc >= 400) throw new Reject("api.php отвечает, но index.php даёт HTTP " + pc + ".");
        Found f = new Found(); f.base = finalBase;
        f.name = j.optString("site_name", "LChat");
        return f;
    }

    static String describe(Exception e) {
        if (e instanceof UnknownHostException) return "Сервер не найден. Проверьте адрес (DNS).";
        if (e instanceof SocketTimeoutException) return "Сервер не отвечает (таймаут).";
        if (e instanceof ConnectException) return "Не удалось подключиться: порт закрыт или сервер выключен.";
        if (e instanceof SSLException) return "Ошибка HTTPS-сертификата. Нужен действительный сертификат (например, Let's Encrypt).";
        String m = e.getMessage();
        return "Ошибка соединения" + (m == null ? "." : ": " + m);
    }

    static String read(InputStream in, int max) throws Exception {
        ByteArrayOutputStream o = new ByteArrayOutputStream(); byte[] b = new byte[8192]; int n;
        while ((n = in.read(b)) > 0 && o.size() < max) o.write(b, 0, n);
        in.close(); return o.toString("UTF-8");
    }

    void accepted(Found f) {
        Uri u = Uri.parse(f.base);
        if ("http".equals(u.getScheme())) {
            if (!HostStore.isLan(u.getHost())) { say("✖ По HTTP можно подключаться только к серверу в локальной сети. Для интернета нужен HTTPS.", ERR); return; }
            say("⚠ " + f.name + " найден, но без шифрования (HTTP).", WARN);
            boolean local = "localhost".equals(u.getHost()) || "127.0.0.1".equals(u.getHost());
            new AlertDialog.Builder(this)
                    .setTitle("Незащищённое соединение")
                    .setMessage("Сервер " + HostStore.label(f.base) + " работает по HTTP. Пароль, сообщения и файлы будут передаваться без шифрования — используйте только в своей домашней сети."
                            + (local ? "" : "\n\nЗвонки (микрофон и камера) Android разрешает только по HTTPS, поэтому по HTTP звонить не получится. Для звонков включите HTTPS на сервере."))
                    .setPositiveButton("Всё равно подключиться", (d, w) -> save(f))
                    .setNegativeButton("Отмена", null)
                    .show();
            return;
        }
        save(f);
    }

    void save(Found f) {
        String old = HostStore.base(this);
        HostStore.save(this, f.base, f.name);
        say("✔ Подключено: " + f.name + " · " + HostStore.label(f.base), OK);
        if (old != null && !old.equals(f.base)) stopService(new Intent(this, WatchService.class));
        ui.postDelayed(() -> openApp(old == null || !old.equals(f.base)), 450);
    }

    void openApp(boolean fresh) {
        Intent i = new Intent(this, MainActivity.class);
        if (fresh) i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TASK);
        else i.addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP);
        startActivity(i);
        finish();
    }

    @Override public void onBackPressed() {
        if (HostStore.base(this) != null) openApp(false); else moveTaskToBack(true);
    }
}
