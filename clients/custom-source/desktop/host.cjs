'use strict';
const fs = require('node:fs');
const path = require('node:path');

const OFFICIAL = 'https://chat.lbs.su/';

function isLan(host) {
  if (!host) return false;
  let h = String(host).toLowerCase();
  if (h.startsWith('[') && h.endsWith(']')) h = h.slice(1, -1);
  if (h === 'localhost' || h.endsWith('.localhost') || h === '::1') return true;
  if (h.endsWith('.local') || h.endsWith('.lan') || h.endsWith('.home') || h.endsWith('.internal') || h.endsWith('.home.arpa')) return true;
  if (h.includes(':')) return h.startsWith('fc') || h.startsWith('fd') || h.startsWith('fe80');
  const p = h.split('.');
  if (p.length === 4 && /^[0-9.]+$/.test(h)) {
    const a = Number(p[0]), b = Number(p[1]);
    return a === 10 || a === 127 || (a === 192 && b === 168) || (a === 172 && b >= 16 && b <= 31)
      || (a === 169 && b === 254) || (a === 100 && b >= 64 && b <= 127);
  }
  return !h.includes('.');
}

function label(base) {
  if (!base) return '';
  try {
    const u = new URL(base);
    let s = (u.hostname || base) + (u.port ? ':' + u.port : '');
    const p = u.pathname || '/';
    if (p.length > 1) s += p.endsWith('/') ? p.slice(0, -1) : p;
    return u.protocol === 'http:' ? 'http://' + s : s;
  } catch { return String(base); }
}

class Reject extends Error { constructor(m) { super(m); this.name = 'Reject'; } }

/** Turns user input into base URLs to try (https first; http as a fallback only for LAN hosts). */
function candidates(raw) {
  let s = String(raw || '').replace(/\s+/g, '');
  if (!s) throw new Reject('Введите адрес сервера.');
  let scheme = null;
  const low = s.toLowerCase();
  if (low.startsWith('https://')) { scheme = 'https'; s = s.slice(8); }
  else if (low.startsWith('http://')) { scheme = 'http'; s = s.slice(7); }
  else if (low.includes('://')) throw new Reject('Поддерживаются только адреса http:// и https://.');
  const q = s.indexOf('?'); if (q >= 0) s = s.slice(0, q);
  const h = s.indexOf('#'); if (h >= 0) s = s.slice(0, h);
  const slash = s.indexOf('/');
  const auth = slash >= 0 ? s.slice(0, slash) : s;
  let pathPart = slash >= 0 ? s.slice(slash) : '/';
  if (!auth || auth.includes('@')) throw new Reject('Неверный адрес сервера.');
  if (/\/[^/]+\.php$/i.test(pathPart)) pathPart = pathPart.slice(0, pathPart.lastIndexOf('/') + 1);
  if (!pathPart.endsWith('/')) pathPart += '/';
  let test;
  try { test = new URL('https://' + auth + '/'); } catch { throw new Reject('Неверный адрес сервера.'); }
  if (!test.hostname) throw new Reject('Неверный адрес сервера.');
  const lan = isLan(test.hostname);
  if (scheme === 'http' && !lan) throw new Reject('По HTTP можно подключаться только к серверу в локальной сети (192.168.x.x, 10.x.x.x, *.local). Для интернета нужен HTTPS.');
  if (!scheme) {
    const out = ['https://' + auth + pathPart];
    if (lan) out.push('http://' + auth + pathPart);
    return out;
  }
  return [scheme + '://' + auth + pathPart];
}

function describe(e) {
  const m = String(e && e.message || e || '');
  const cause = e && e.cause ? String(e.cause.message || e.cause) : '';
  const all = (m + ' ' + cause).toLowerCase();
  if (e instanceof Reject) return e.message;
  if (all.includes('enotfound') || all.includes('getaddrinfo') || all.includes('err_name_not_resolved')) return 'Сервер не найден. Проверьте адрес (DNS).';
  if (all.includes('timeout') || all.includes('aborted') || all.includes('timed out')) return 'Сервер не отвечает (таймаут).';
  if (all.includes('econnrefused') || all.includes('econnreset') || all.includes('connection refused')) return 'Не удалось подключиться: порт закрыт или сервер выключен.';
  if (all.includes('cert') || all.includes('ssl') || all.includes('tls') || all.includes('unable_to_verify') || all.includes('err_cert')) return 'Ошибка HTTPS-сертификата. Нужен действительный сертификат (например, Let\'s Encrypt).';
  return 'Ошибка соединения' + (m ? ': ' + m : '.');
}

async function fetchManual(url, opts = {}) {
  const ac = new AbortController();
  const t = setTimeout(() => ac.abort(), opts.timeout || 10000);
  try {
    return await fetch(url, { redirect: 'manual', signal: ac.signal, cache: 'no-store', headers: opts.headers || {} });
  } finally { clearTimeout(t); }
}

/** GET api.php?action=me must return LChat's JSON ({user, csrf, ...}); index.php must be a page. */
async function probe(base) {
  let url = base + 'api.php?action=me';
  let res = null;
  for (let hop = 0; hop < 5; hop++) {
    res = await fetchManual(url, { timeout: 10000, headers: { Accept: 'application/json', 'User-Agent': 'LChatCustom/1.0.4 (custom host check)' } });
    if (res.status >= 300 && res.status < 400 && res.headers.get('location')) {
      const next = new URL(res.headers.get('location'), url);
      if (next.protocol === 'http:' && new URL(url).protocol === 'https:' && !isLan(next.hostname))
        throw new Reject('Сервер перенаправляет с HTTPS на HTTP — это небезопасно.');
      url = next.toString();
      continue;
    }
    break;
  }
  const at = url.indexOf('api.php');
  if (at < 0) throw new Reject('Сервер перенаправил запрос не на LChat (' + url + ').');
  const finalBase = url.slice(0, at);
  if (res.status === 503) throw new Reject('Сервер LChat найден, но ещё не настроен (нет config.php / install.php).');
  if (res.status === 404) throw new Reject('По этому адресу нет LChat (api.php не найден). Проверьте папку.');
  if (res.status !== 200) throw new Reject('Сервер ответил HTTP ' + res.status + '. Это не похоже на LChat.');
  let j;
  try { j = await res.json(); } catch { throw new Reject('Ответ сервера — не JSON. Это не сервер LChat.'); }
  if (!j || !Object.prototype.hasOwnProperty.call(j, 'user') || String(j.csrf || '').length < 16)
    throw new Reject('Сервер отвечает, но это не LChat (нет user/csrf в api.php?action=me).');
  const page = await fetchManual(finalBase + 'index.php', { timeout: 10000 });
  // follow a short chain of redirects for the page itself
  let pc = page.status, pageUrl = finalBase + 'index.php';
  if (pc >= 300 && pc < 400 && page.headers.get('location')) {
    const loc = new URL(page.headers.get('location'), pageUrl).toString();
    const p2 = await fetchManual(loc, { timeout: 10000 });
    pc = p2.status;
  }
  if (pc >= 400) throw new Reject('api.php отвечает, но index.php даёт HTTP ' + pc + '.');
  return { base: finalBase, name: j.site_name || 'LChat', http: finalBase.startsWith('http://') };
}

async function check(raw) {
  let cands;
  try { cands = candidates(raw); } catch (e) { return { ok: false, error: describe(e) }; }
  let err = 'Не удалось подключиться.';
  for (const c of cands) {
    try { return { ok: true, found: await probe(c) }; }
    catch (e) { err = describe(e); }
  }
  return { ok: false, error: err };
}

function fileFor(userData) { return path.join(userData, 'host.json'); }

function load(userData) {
  try {
    const j = JSON.parse(fs.readFileSync(fileFor(userData), 'utf8'));
    if (j && typeof j.base === 'string' && /^https?:\/\//i.test(j.base)) return j;
  } catch {}
  return null;
}

function recentOf(data) { return Array.isArray(data && data.recent) ? data.recent.filter(x => typeof x === 'string') : []; }

function save(userData, { base, name }) {
  const prev = load(userData) || {};
  const recent = recentOf(prev).filter(x => x !== base);
  recent.unshift(base);
  const data = { base, name: name || 'LChat', saved_at: Date.now(), recent: recent.slice(0, 5) };
  fs.writeFileSync(fileFor(userData), JSON.stringify(data, null, 2));
  return data;
}

function forget(userData, base) {
  const prev = load(userData) || {};
  const recent = recentOf(prev).filter(x => x !== base);
  const data = { ...prev, recent };
  fs.writeFileSync(fileFor(userData), JSON.stringify(data, null, 2));
  return data;
}

function partition(base) {
  try {
    const u = new URL(base);
    const key = (u.host + u.pathname).replace(/[^a-zA-Z0-9.-]+/g, '_').replace(/_+$/, '').slice(0, 80);
    return 'persist:lchat-' + (key || 'host');
  } catch { return 'persist:lchat-host'; }
}

function backupName(base) {
  try {
    const u = new URL(base);
    const key = (u.host + u.pathname).replace(/[^a-zA-Z0-9.-]+/g, '_').replace(/_+$/, '').slice(0, 80);
    return 'session-' + (key || 'host') + '.bin';
  } catch { return 'session-host.bin'; }
}

function normalizeBase(url) {
  const u = new URL(url);
  if (!u.pathname.endsWith('/')) u.pathname += '/';
  u.hash = ''; u.search = '';
  return u.href;
}

module.exports = { OFFICIAL, isLan, label, candidates, probe, check, describe, load, save, forget, recentOf, partition, backupName, normalizeBase, Reject };
