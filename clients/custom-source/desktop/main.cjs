'use strict';
const { app, BrowserWindow, Menu, Tray, nativeImage, dialog, shell, session, protocol, ipcMain,
  Notification, desktopCapturer, powerMonitor, safeStorage } = require('electron');
const path = require('node:path');
const fs = require('node:fs');
const policy = require('./policy.cjs');
const { trusted, external, permissionAllowed, isSessionCookie, setBase, getBase, getOrigin } = policy;
const flavor = require('./flavor.cjs');
const host = require('./host.cjs');

const VERSION = '1.0.4';
const COOKIE_DAYS = 400;
const KEEPALIVE_MS = 4 * 60 * 1000;
const argValue = name => { const a = process.argv.find(x => x.startsWith(`--${name}=`)); return a ? a.slice(name.length + 3) : null; };
const testDump = argValue('test-dump');
const testLogin = process.env.LCHAT_TEST_LOGIN || '';
const hidden = process.argv.includes('--hidden') || !!testDump;

if (flavor.custom && !argValue('user-data')) {
  app.setPath('userData', path.join(app.getPath('appData'), flavor.userDataName));
}
if (argValue('user-data')) app.setPath('userData', path.resolve(argValue('user-data')));
app.setName(flavor.productName);
app.setAppUserModelId(flavor.appId);

let ORIGIN = getOrigin();
let BASE = getBase();
let HOME = BASE + 'index.php';
let currentPartition = flavor.custom ? host.partition(BASE) : 'persist:lchat';

function useOrigin(base) {
  setBase(base);
  ORIGIN = getOrigin();
  BASE = getBase();
  HOME = BASE + 'index.php';
  currentPartition = flavor.custom ? host.partition(BASE) : 'persist:lchat';
}

let win, tray, picker, quitting = false, csrf = '', signedIn = false, siteName = 'LChat';
let cursor = null, lastEvents = 0, lastReminders = 0, shownCall = null;
const shownReminders = new Set();
const log = (...a) => { try { fs.appendFileSync(path.join(app.getPath('userData'), 'lchat-desktop.log'), new Date().toISOString() + ' ' + a.join(' ') + '\n'); } catch {} };

protocol.registerSchemesAsPrivileged([{ scheme: 'lchat-asset', privileges: { standard: true, secure: true, supportFetchAPI: true, corsEnabled: true } }]);
app.commandLine.appendSwitch('disable-features', 'HardwareMediaKeyHandling');

if (!app.requestSingleInstanceLock()) app.quit();
else {
  app.on('second-instance', () => show());
  app.whenReady().then(start).catch(e => { log('fatal', e.stack || e); if (testDump) app.exit(2); });
  app.on('before-quit', () => { quitting = true; try { session.fromPartition(currentPartition).cookies.flushStore(); } catch {} });
  app.on('window-all-closed', () => {});
}

/* ---------------- session persistence ---------------- */
const backupFile = () => path.join(app.getPath('userData'), flavor.custom ? host.backupName(BASE) : 'session.bin');
function saveBackup(c) {
  try {
    const raw = JSON.stringify({ name: c.name, value: c.value, domain: c.domain, path: c.path || '/', secure: !!c.secure, httpOnly: !!c.httpOnly, sameSite: c.sameSite, origin: ORIGIN, base: BASE });
    const data = safeStorage.isEncryptionAvailable() ? Buffer.concat([Buffer.from('E1'), safeStorage.encryptString(raw)]) : Buffer.from('P1' + raw);
    fs.writeFileSync(backupFile(), data, { mode: 0o600 });
  } catch (e) { log('backup save failed', e.message); }
}
function readBackup() {
  try {
    const b = fs.readFileSync(backupFile());
    const tag = b.subarray(0, 2).toString();
    const raw = tag === 'E1' ? safeStorage.decryptString(b.subarray(2)) : b.subarray(2).toString();
    const c = JSON.parse(raw);
    return (c.base || c.origin) && (c.base === BASE || c.origin === ORIGIN) ? c : null;
  } catch { return null; }
}
function dropBackup() { try { fs.unlinkSync(backupFile()); } catch {} }
const expiry = () => Math.floor(Date.now() / 1000) + COOKIE_DAYS * 86400;
async function persistCookie(ses, c) {
  const u = new URL(ORIGIN);
  await ses.cookies.set({ url: ORIGIN + (c.path || '/'), name: c.name, value: c.value, path: c.path || '/',
    ...(c.domain && String(c.domain).startsWith('.') ? { domain: c.domain } : {}),
    secure: u.protocol === 'https:' ? true : !!c.secure, httpOnly: c.httpOnly !== false, sameSite: c.sameSite && c.sameSite !== 'unspecified' ? c.sameSite : 'lax',
    expirationDate: expiry() });
}
function cookieForUs(c) {
  const hostName = new URL(ORIGIN).hostname;
  const d = String(c.domain || '').replace(/^\./, '');
  return (d === hostName || hostName.endsWith('.' + d)) && isSessionCookie(c.name);
}
async function setupCookies(ses) {
  ses.cookies.on('changed', (_e, c, cause, removed) => {
    if (!cookieForUs(c)) return;
    if (removed) {
      if (cause !== 'overwrite') { log('session cookie removed:', cause); dropBackup(); }
      return;
    }
    saveBackup(c);
    if (c.session || !c.expirationDate || c.expirationDate < Date.now() / 1000 + 30 * 86400)
      persistCookie(ses, c).then(() => ses.cookies.flushStore()).catch(e => log('persist failed', e.message));
  });
  const have = (await ses.cookies.get({ url: ORIGIN })).filter(cookieForUs);
  if (have.length) { for (const c of have) { saveBackup(c); if (c.session) await persistCookie(ses, c); } }
  else { const b = readBackup(); if (b) { await persistCookie(ses, b); log('session restored from backup'); } }
  await ses.cookies.flushStore();
}

/* ---------------- network helpers (same session cookies) ---------------- */
async function api(ses, action, opts = {}) {
  const url = `${BASE}api.php?action=${encodeURIComponent(action)}${opts.query || ''}`;
  const init = { method: opts.body ? 'POST' : 'GET', credentials: 'include', cache: 'no-store',
    headers: { Accept: 'application/json', 'X-LChat-Client': 'desktop/' + VERSION } };
  if (opts.body) { init.headers['Content-Type'] = 'application/json'; if (csrf) init.headers['X-CSRF-Token'] = csrf; init.body = JSON.stringify(opts.body); }
  const ac = new AbortController(); const t = setTimeout(() => ac.abort(), 15000); init.signal = ac.signal;
  try {
    const r = await ses.fetch(url, init);
    let j = null; try { j = await r.json(); } catch {}
    return { status: r.status, json: j };
  } finally { clearTimeout(t); }
}
async function keepalive(ses) {
  try {
    const r = await api(ses, 'me');
    if (r.json) { csrf = r.json.csrf || csrf; signedIn = !!r.json.user; }
    await ses.cookies.flushStore();
    updateTray();
  } catch (e) { log('keepalive failed', e.message); }
}

/* ---------------- notifications ---------------- */
const focused = () => !!(win && !win.isDestroyed() && win.isVisible() && win.isFocused() && !win.isMinimized());
function notify(title, body, onClick, urgent) {
  log('notify', urgent ? 'call' : 'event');
  try {
    if (Notification.isSupported()) {
      const n = new Notification({ title, body: String(body || '').slice(0, 300), icon: iconPath(), silent: false, urgency: urgent ? 'critical' : 'normal', timeoutType: urgent ? 'never' : 'default' });
      n.on('click', () => { onClick && onClick(); });
      n.on('failed', () => { if (tray) tray.displayBalloon({ title, content: String(body || '').slice(0, 250), iconType: 'info' }); });
      n.show();
    } else if (tray && process.platform === 'win32') tray.displayBalloon({ title, content: String(body || '').slice(0, 250), iconType: 'info' });
    if (win && !focused()) win.flashFrame(true);
  } catch (e) { log('notify failed', e.message); }
}
function openUrl(url) { show(); if (win && trusted(url)) win.loadURL(url).catch(() => {}); }
async function watchTick(ses) {
  const now = Date.now();
  const fg = focused();
  if (fg && now - lastEvents < 20000) return;
  lastEvents = now;
  const r = await api(ses, 'mobile.events', { query: cursor !== null ? `&after=${cursor}` : '' });
  if (r.status === 401 || r.status === 403) { signedIn = false; updateTray(); return; }
  if (r.status !== 200 || !r.json) return;
  signedIn = true; csrf = r.json.csrf || csrf;
  const first = cursor === null;
  cursor = Number(r.json.cursor) || cursor || 0;
  const call = (r.json.incoming_calls || [])[0];
  const inCall = await win?.webContents.executeJavaScript('window.__lchatInCall ? window.__lchatInCall() : false', true).catch(() => false);
  if (call && !inCall && call.token !== shownCall) {
    shownCall = call.token;
    const video = call.video === true || String(call.video) === '1';
    if (!fg) notify(call.caller || flavor.productName, video ? 'Входящий видеозвонок — нажмите, чтобы ответить' : 'Входящий звонок — нажмите, чтобы ответить',
      () => openUrl(`${BASE}index.php?call=${encodeURIComponent(call.token)}&lchat_autojoin=1`), true);
  } else if (!call) shownCall = null;
  if (!first && !fg) for (const m of r.json.messages || []) {
    const direct = m.kind === 'direct' || !m.title;
    notify(direct ? m.name : m.title, direct ? m.body : `${m.name}: ${m.body}`, () => openUrl(`${BASE}index.php?chat=${Number(m.chat_id)}`));
  }
  if (now - lastReminders >= 30000) {
    lastReminders = now;
    const c = await api(ses, 'chats');
    for (const m of (c.json && c.json.reminders) || []) {
      const key = `${m.message_id}:${m.remind_at}`;
      if (!m.message_id || shownReminders.has(key)) continue;
      shownReminders.add(key);
      if (fg) continue;
      notify('Напоминание', m.body || 'Сообщение из закладок', () => openUrl(`${BASE}index.php?chat=${Number(m.chat_id)}&lchat_msg=${Number(m.message_id)}`));
    }
  }
  updateTray();
}

/* ---------------- window, tray, permissions ---------------- */
function iconPath() { return path.join(__dirname, process.platform === 'win32' ? 'icon.ico' : 'icon.png'); }
function show() {
  if (picker && !picker.isDestroyed()) { picker.show(); picker.focus(); return; }
  if (!win) return; if (win.isMinimized()) win.restore(); win.show(); win.focus(); win.flashFrame(false);
}
function quit() { quitting = true; app.quit(); }
function updateTray() {
  if (!tray) return;
  const hostBit = flavor.custom ? ' · ' + host.label(BASE) : '';
  tray.setToolTip(signedIn ? `${flavor.productName}${hostBit} · в сети` : `${flavor.productName}${hostBit} · войдите в аккаунт`);
  try { tray.setContextMenu(trayMenu()); } catch {}
}
function loginItemPath() { return process.env.PORTABLE_EXECUTABLE_FILE || process.execPath; }
function autostart() { try { return app.getLoginItemSettings({ path: loginItemPath(), args: ['--hidden'] }).openAtLogin; } catch { return false; } }
function trayMenu() {
  const items = [
    { label: `Открыть ${flavor.productName}`, click: show },
    { label: 'Обновить', click: () => { show(); if (win) win.reload(); } }
  ];
  if (flavor.custom) items.push({ label: 'Сменить сервер…', click: () => changeServer() });
  items.push(
    { type: 'checkbox', label: 'Запускать вместе с Windows', checked: autostart(), visible: process.platform === 'win32',
      click: item => { app.setLoginItemSettings({ openAtLogin: item.checked, path: loginItemPath(), args: ['--hidden'] }); } },
    { type: 'separator' },
    { label: 'Выход (завершить звонок)', click: quit }
  );
  return Menu.buildFromTemplate(items);
}
async function currentlyInCall() {
  try { return !!(win && !win.isDestroyed() && await win.webContents.executeJavaScript('window.__lchatInCall ? window.__lchatInCall() : false', true)); } catch { return false; }
}
async function changeServer() {
  if (!flavor.custom) return;
  if (await currentlyInCall()) {
    if (win) await dialog.showMessageBox(win, { type: 'warning', title: flavor.productName, message: 'Сначала завершите звонок' });
    return;
  }
  if (testDump) return;
  const extra = process.argv.slice(1).filter(a => !a.startsWith('--origin=') && a !== '--change-server' && !a.startsWith('--test-host='));
  extra.push('--change-server');
  app.relaunch({ args: extra });
  quit();
}
async function pickScreen(parent) {
  return new Promise(resolve => {
    const p = new BrowserWindow({ parent, modal: true, width: 760, height: 560, title: 'Демонстрация экрана', backgroundColor: '#111827', autoHideMenuBar: true,
      icon: iconPath(), webPreferences: { preload: path.join(__dirname, 'picker-preload.cjs'), sandbox: true, contextIsolation: true, nodeIntegration: false } });
    let done = false; let sources = [];
    const finish = id => { if (done) return; done = true; ipcMain.removeHandler('picker:sources'); ipcMain.removeAllListeners('picker:choose'); if (!p.isDestroyed()) p.close(); resolve(sources.find(s => s.id === id) || null); };
    ipcMain.handle('picker:sources', async () => {
      sources = await desktopCapturer.getSources({ types: ['screen', 'window'], thumbnailSize: { width: 320, height: 180 } });
      return sources.map(s => ({ id: s.id, name: s.name, thumb: s.thumbnail.toDataURL() }));
    });
    ipcMain.on('picker:choose', (_e, id) => finish(id));
    p.on('closed', () => finish(null));
    p.loadFile(path.join(__dirname, 'picker.html'));
  });
}

/* ---------------- custom host resolution ---------------- */
function hostState() {
  const data = host.load(app.getPath('userData')) || {};
  const items = host.recentOf(data);
  if (!items.includes(host.OFFICIAL)) items.push(host.OFFICIAL);
  return {
    current: data.base || null,
    currentLabel: data.base ? host.label(data.base) : '',
    recent: items.map(b => ({ base: b, label: host.label(b), official: b === host.OFFICIAL }))
  };
}

function showPickerWindow(canCancel) {
  return new Promise((resolve, reject) => {
    if (picker && !picker.isDestroyed()) picker.destroy();
    picker = new BrowserWindow({ width: 560, height: 760, minWidth: 420, minHeight: 560, show: !hidden || !!testDump, title: 'LChat Custom', backgroundColor: '#070C26', autoHideMenuBar: true, icon: iconPath(),
      webPreferences: { preload: path.join(__dirname, 'host-preload.cjs'), sandbox: true, contextIsolation: true, nodeIntegration: false, spellcheck: false } });
    let done = false;
    const finish = (value, err) => {
      if (done) return; done = true;
      try { ipcMain.removeHandler('host:state'); ipcMain.removeHandler('host:check'); ipcMain.removeHandler('host:confirm'); ipcMain.removeHandler('host:forget'); ipcMain.removeAllListeners('host:cancel'); } catch {}
      if (picker && !picker.isDestroyed()) picker.close();
      picker = null;
      if (err) reject(err); else resolve(value);
    };
    ipcMain.handle('host:state', () => hostState());
    ipcMain.handle('host:check', async (_e, raw) => {
      const r = await host.check(raw);
      if (r.ok) r.found.label = host.label(r.found.base);
      return r;
    });
    ipcMain.handle('host:confirm', (_e, found) => {
      if (!found || !found.base) return false;
      if (found.http) {
        try { if (!host.isLan(new URL(found.base).hostname)) return false; } catch { return false; }
      }
      host.save(app.getPath('userData'), { base: found.base, name: found.name });
      finish(found.base);
      return true;
    });
    ipcMain.handle('host:forget', (_e, base) => { host.forget(app.getPath('userData'), base); return hostState(); });
    ipcMain.on('host:cancel', () => {
      const cur = host.load(app.getPath('userData'));
      if (canCancel && cur && cur.base) finish(cur.base);
    });
    picker.on('closed', () => { if (!done) finish(canCancel ? (host.load(app.getPath('userData')) || {}).base || null : null); });
    picker.loadFile(path.join(__dirname, 'host-picker.html'));
  });
}

async function resolveHost() {
  const cli = argValue('origin') || argValue('test-host');
  if (cli) {
    const b = host.normalizeBase(cli);
    const prev = host.load(app.getPath('userData'));
    host.save(app.getPath('userData'), { base: b, name: (prev && prev.name) || 'LChat' });
    return b;
  }
  const saved = host.load(app.getPath('userData'));
  if (process.argv.includes('--test-picker')) {
    const picked = showPickerWindow(!!(saved && saved.base));
    if (testDump) {
      await new Promise(r => setTimeout(r, 800));
      if (picker && !picker.isDestroyed()) {
        const shot = (await picker.webContents.capturePage()).toPNG();
        fs.writeFileSync(testDump.replace(/\.json$/, '') + '.png', shot);
        const text = await picker.webContents.executeJavaScript('document.body.innerText.slice(0,800)');
        fs.writeFileSync(testDump, JSON.stringify({ flavor: flavor.productName, picker: true, text, official: host.OFFICIAL, userData: app.getPath('userData') }, null, 2));
      }
      quitting = true; app.quit();
      return null;
    }
    return picked;
  }
  if (saved && saved.base && !process.argv.includes('--change-server')) {
    siteName = saved.name || 'LChat';
    return saved.base;
  }
  return showPickerWindow(!!(saved && saved.base));
}

async function start() {
  if (flavor.custom) {
    const base = await resolveHost();
    if (!base) { if (!quitting) app.quit(); return; }
    const saved = host.load(app.getPath('userData'));
    siteName = (saved && saved.name) || 'LChat';
    useOrigin(base);
    log('host', BASE, 'partition', currentPartition);
  }
  await openMain();
}

async function openMain() {
  const ses = session.fromPartition(currentPartition);
  ses.setSpellCheckerLanguages(['ru', 'en-US']);
  const shim = fs.readFileSync(path.join(__dirname, 'desktop-shim.js'), 'utf8');
  ipcMain.removeHandler('lchat:shim');
  ipcMain.on('lchat:shim', e => { e.returnValue = shim; });

  ses.protocol.handle('lchat-asset', req => {
    const rel = decodeURIComponent(new URL(req.url).pathname).replace(/^\/+/, '');
    const file = path.normalize(path.join(__dirname, 'assets', rel));
    if (!file.startsWith(path.join(__dirname, 'assets') + path.sep) || !fs.existsSync(file)) return new Response('not found', { status: 404 });
    const ext = path.extname(file).toLowerCase();
    const type = { '.css': 'text/css', '.js': 'application/javascript', '.svg': 'image/svg+xml', '.png': 'image/png', '.ttf': 'font/ttf' }[ext] || 'application/octet-stream';
    return new Response(fs.readFileSync(file), { headers: { 'Content-Type': type, 'Access-Control-Allow-Origin': '*', 'Cache-Control': 'no-cache' } });
  });
  ses.webRequest.onBeforeRequest({ urls: ['http://*/*', 'https://*/*'] }, (d, cb) => {
    if (d.method !== 'GET' || !trusted(d.url)) return cb({});
    const pth = new URL(d.url).pathname;
    const m = pth.match(/\/assets\/(lx\/.*)$/);
    if (!m || !fs.existsSync(path.join(__dirname, 'assets', m[1]))) return cb({});
    cb({ redirectURL: 'lchat-asset://app/' + m[1] });
  });

  ses.setPermissionCheckHandler((wc, permission, origin, details) => {
    if (!trusted(origin) && !(wc && trusted(wc.getURL()))) return false;
    if (permission === 'media') return !details.mediaType || ['audio', 'video'].includes(details.mediaType);
    return ['notifications', 'fullscreen', 'clipboard-sanitized-write', 'display-capture', 'speaker-selection'].includes(permission);
  });
  ses.setPermissionRequestHandler((wc, permission, callback, details) => {
    callback(!!wc && trusted(wc.getURL()) && permissionAllowed(details.requestingUrl || wc.getURL(), permission, details));
  });
  ses.setDisplayMediaRequestHandler(async (req, callback) => {
    try {
      if (!trusted(req.securityOrigin || req.frame?.url || '')) return callback({});
      const s = await pickScreen(win);
      if (!s) return callback({});
      callback({ video: s, audio: s.id.startsWith('screen:') && process.platform === 'win32' ? 'loopback' : undefined });
    } catch (e) { log('screen share failed', e.message); callback({}); }
  });

  await setupCookies(ses);

  win = new BrowserWindow({ width: 1180, height: 820, minWidth: 360, minHeight: 500, show: false, title: flavor.productName, backgroundColor: '#111827', icon: iconPath(),
    webPreferences: { session: ses, preload: path.join(__dirname, 'preload.cjs'), nodeIntegration: false, contextIsolation: true, sandbox: true, webSecurity: true,
      allowRunningInsecureContent: false, backgroundThrottling: false, spellcheck: true } });
  if (!hidden) win.once('ready-to-show', show);
  win.webContents.setUserAgent(win.webContents.getUserAgent().replace(/Electron\/\S+ /, '').replace(/lchat-desktop(-custom)?\/\S+ /i, '') + ' LChatDesktop/' + VERSION + (flavor.custom ? ' LChatCustom/1.0.4' : ''));
  win.webContents.setWindowOpenHandler(({ url }) => { if (trusted(url)) win.loadURL(url).catch(() => {}); else openExternal(url); return { action: 'deny' }; });
  win.webContents.on('will-navigate', (event, url) => { if (!trusted(url)) { event.preventDefault(); openExternal(url); } });
  win.webContents.on('will-redirect', (event, url) => { if (!trusted(url)) { event.preventDefault(); openExternal(url); } });
  win.webContents.on('will-attach-webview', e => e.preventDefault());
  win.webContents.on('did-finish-load', () => { win.setTitle(flavor.productName); ses.cookies.flushStore().catch(() => {}); keepalive(ses); });
  win.webContents.on('did-fail-load', (_e, code, desc, url, main) => { if (main && code !== -3) { log('load failed', code, desc); setTimeout(() => { if (!win.isDestroyed()) win.loadURL(HOME).catch(() => {}); }, 15000); } });
  win.webContents.on('render-process-gone', (_e, d) => { log('renderer gone', d.reason); if (!quitting) setTimeout(() => win.loadURL(HOME).catch(() => {}), 1000); });
  win.on('page-title-updated', e => e.preventDefault());
  win.on('focus', () => win.flashFrame(false));
  win.on('close', e => { if (!quitting && !testDump) { e.preventDefault(); win.hide(); if (tray && !app.__hintShown) { app.__hintShown = true; tray.displayBalloon?.({ title: flavor.productName + ' работает в фоне', content: 'Звонки и сообщения продолжат приходить. Выход — через значок в трее.' }); } } });

  const lchatMenu = [
    { label: 'Главная', click: () => win.loadURL(HOME) }, { label: 'Обновить', accelerator: 'CmdOrCtrl+R', click: () => win.reload() },
    { label: 'Открыть в браузере', click: () => openExternal(ORIGIN) }
  ];
  if (flavor.custom) lchatMenu.push({ label: 'Сменить сервер…', click: () => changeServer() });
  lchatMenu.push({ type: 'separator' }, { label: 'Свернуть в трей', accelerator: 'CmdOrCtrl+W', click: () => win.hide() }, { label: 'Выйти', accelerator: 'CmdOrCtrl+Q', click: quit });
  Menu.setApplicationMenu(Menu.buildFromTemplate([
    { label: flavor.productName, submenu: lchatMenu },
    { label: 'Правка', submenu: [{ role: 'undo', label: 'Отменить' }, { role: 'redo', label: 'Повторить' }, { type: 'separator' }, { role: 'cut', label: 'Вырезать' }, { role: 'copy', label: 'Копировать' }, { role: 'paste', label: 'Вставить' }, { role: 'selectAll', label: 'Выделить всё' }] },
    { label: 'Вид', submenu: [{ role: 'resetZoom', label: 'Обычный размер' }, { role: 'zoomIn', label: 'Крупнее' }, { role: 'zoomOut', label: 'Мельче' }, { role: 'togglefullscreen', label: 'Во весь экран' }, { type: 'separator' }, { role: 'toggleDevTools', label: 'Инструменты разработчика' }] }
  ]));
  if (!testDump) {
    if (!tray) {
      tray = new Tray(nativeImage.createFromPath(iconPath()).resize({ width: 16, height: 16 }));
      tray.on('click', show); tray.on('double-click', show);
    }
    updateTray();
  }

  if (!app.__timers) {
    app.__timers = true;
    setInterval(() => keepalive(session.fromPartition(currentPartition)), KEEPALIVE_MS);
    let busy = false;
    setInterval(async () => { if (busy) return; busy = true; try { await watchTick(session.fromPartition(currentPartition)); } catch (e) { log('watch', e.message); } busy = false; }, 5000);
    setInterval(() => session.fromPartition(currentPartition).cookies.flushStore().catch(() => {}), 60000);
    powerMonitor.on('resume', () => { log('resume'); keepalive(session.fromPartition(currentPartition)); lastEvents = 0; });
    powerMonitor.on('unlock-screen', () => keepalive(session.fromPartition(currentPartition)));
  }

  const startUrl = argValue('url');
  await win.loadURL(startUrl && trusted(startUrl) ? startUrl : HOME).catch(e => log('first load', e.message));
  if (testDump && !process.argv.includes('--test-picker')) runTest(ses).catch(e => { log('test', e.stack); app.exit(2); });
}

async function openExternal(url) {
  if (!external(url)) return;
  const r = await dialog.showMessageBox(win, { type: 'question', title: 'Открыть ссылку', message: 'Открыть ссылку в браузере?', detail: url, buttons: ['Отмена', 'Открыть'], defaultId: 1, cancelId: 0 });
  if (r.response === 1) shell.openExternal(url).catch(() => {});
}

async function runTest(ses) {
  await new Promise(r => setTimeout(r, 2500));
  let me = await api(ses, 'me');
  let loggedInNow = false;
  if (!me.json?.user && testLogin && /^http:\/\/(127\.0\.0\.1|localhost)(:\d+)?$/.test(ORIGIN)) {
    const [login, password] = testLogin.split(':');
    csrf = me.json?.csrf || '';
    const r = await api(ses, 'login', { body: { login, password } });
    loggedInNow = r.status === 200;
    await new Promise(r => setTimeout(r, 1500));
    me = await api(ses, 'me');
  }
  let loggedOut = null;
  if (process.env.LCHAT_TEST_LOGOUT === '1') { csrf = me.json?.csrf || csrf; const r = await api(ses, 'logout', { body: {} }); await new Promise(r => setTimeout(r, 1500)); loggedOut = r.status; me = await api(ses, 'me'); }
  await win.loadURL(HOME); await new Promise(r => setTimeout(r, 2500));
  const cookies = (await ses.cookies.get({ url: ORIGIN })).map(c => ({ name: c.name, session: c.session, days: c.expirationDate ? Math.round((c.expirationDate - Date.now() / 1000) / 86400) : null, httpOnly: c.httpOnly }));
  const page = await win.webContents.executeJavaScript(`({title:document.title,url:location.href,shim:window.__lchatDesktop||null,node:typeof require,
    lx:[...document.styleSheets].map(s=>s.href||'').filter(h=>h.includes('lx')),
    text:document.body.innerText.slice(0,200)})`);
  const shot = (await win.webContents.capturePage()).toPNG();
  fs.writeFileSync(testDump.replace(/\.json$/, '') + '.png', shot);
  const saved = flavor.custom ? host.load(app.getPath('userData')) : null;
  fs.writeFileSync(testDump, JSON.stringify({
    flavor: flavor.productName, custom: flavor.custom, origin: ORIGIN, base: BASE, partition: currentPartition,
    userData: app.getPath('userData'), appId: flavor.appId, loggedInNow, loggedOut,
    user: me.json?.user?.username || null, backup: fs.existsSync(backupFile()), cookies, page, saved
  }, null, 2));
  await ses.cookies.flushStore();
  quitting = true; app.quit();
}
