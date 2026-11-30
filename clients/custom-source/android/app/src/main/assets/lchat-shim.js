/* LChat Android shim. Runs at document start, before the site's own scripts.
   It does not change site logic, API or auth: it only improves WebRTC
   connectivity, Android audio routing and native integration. */
(function () {
  'use strict';
  if (window.__lchatShim) return;
  window.__lchatShim = '2.8';
  var N = window.LChatNative || null;
  function nat(fn) { try { if (N && N[fn]) return N[fn].apply(N, [].slice.call(arguments, 1)); } catch (e) {} }

  /* 1. WebRTC: keep the site's own ICE servers (its TURN with temporary
     credentials) and add public STUN, and allow direct/STUN routes in
     addition to the relay. The site's relay candidates stay available,
     so a peer that is relay-only (a browser) still connects. */
  var EXTRA_ICE = [
    { urls: ['stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302'] },
    { urls: ['stun:stun.cloudflare.com:3478'] }
  ];
  var Orig = window.RTCPeerConnection || window.webkitRTCPeerConnection;
  var pcs = new Set();
  function fixConfig(cfg) {
    var c = {}; cfg = cfg || {};
    for (var k in cfg) c[k] = cfg[k];
    var list = Array.isArray(c.iceServers) ? c.iceServers.slice() : (c.iceServers ? [c.iceServers] : []);
    var have = JSON.stringify(list);
    EXTRA_ICE.forEach(function (s) { if (have.indexOf(s.urls[0]) < 0) list.push(s); });
    c.iceServers = list;
    if (c.iceTransportPolicy === 'relay' && !window.__lchatForceRelay) c.iceTransportPolicy = 'all';
    return c;
  }
  if (Orig && !Orig.__lchat) {
    var LPC = function (cfg, extra) {
      var pc = extra === undefined ? new Orig(fixConfig(cfg)) : new Orig(fixConfig(cfg), extra);
      pcs.add(pc);
      pc.addEventListener('connectionstatechange', function () {
        if (pc.connectionState === 'closed') pcs.delete(pc);
        window.__lchatLastPcState = pc.connectionState;
        tick();
      });
      return pc;
    };
    LPC.prototype = Orig.prototype;
    LPC.__lchat = true;
    try { Object.keys(Orig).forEach(function (k) { LPC[k] = Orig[k]; }); } catch (e) {}
    if (Orig.generateCertificate) LPC.generateCertificate = Orig.generateCertificate.bind(Orig);
    var origSet = Orig.prototype.setConfiguration;
    if (origSet) Orig.prototype.setConfiguration = function (cfg) { return origSet.call(this, fixConfig(cfg)); };
    var origClose = Orig.prototype.close;
    Orig.prototype.close = function () { pcs.delete(this); var r = origClose.apply(this, arguments); setTimeout(tick, 0); return r; };
    window.RTCPeerConnection = LPC;
    window.webkitRTCPeerConnection = LPC;
  }
  window.__lchatPeerConnections = pcs;

  /* 2. Track local media so Android can route audio and keep the call alive. */
  var tracks = new Set();
  var md = navigator.mediaDevices;
  if (md && md.getUserMedia && !md.getUserMedia.__lchat) {
    var gum = md.getUserMedia.bind(md);
    var wrapped = function (constraints) {
      return gum(constraints).then(function (stream) {
        stream.getTracks().forEach(function (t) {
          tracks.add(t);
          t.addEventListener('ended', function () { tracks.delete(t); tick(); });
          var stop = t.stop.bind(t);
          t.stop = function () { tracks.delete(t); stop(); setTimeout(tick, 0); };
        });
        setTimeout(tick, 0);
        return stream;
      });
    };
    wrapped.__lchat = true;
    try { md.getUserMedia = wrapped; } catch (e) {}
  }

  /* 3. Native ringing in background: the site already supports
     window.__lchatNativeInbox. True only while the app is hidden, so
     the site rings normally on screen and the app notifies in background. */
  try { Object.defineProperty(window, '__lchatNativeInbox', { get: function () { return !!N && document.hidden; }, configurable: true }); } catch (e) {}

  /* 4. Call state -> Android (foreground service, audio mode, wake locks). */
  var last = '';
  function liveTracks(kind) { var n = 0; tracks.forEach(function (t) { if (t.readyState === 'live' && t.kind === kind && t.enabled !== false) n++; }); return n; }
  function inCall() { var s = document.getElementById('call-stage'); return !!(s && !s.hidden); }
  function tick() {
    var active = inCall();
    var video = active && liveTracks('video') > 0;
    var connected = 0; pcs.forEach(function (pc) { if (pc.connectionState === 'connected') connected++; });
    var key = active + '|' + video + '|' + connected;
    if (key !== last) { last = key; nat('callState', active, video, connected); }
    if (active) ensureSpeakerButton(); else removeSpeakerButton();
  }
  setInterval(tick, 1000);
  setInterval(function () { try { if (document.body) appLayout(); } catch (e) {} }, 1500);

  /* 4b. Status/navigation bar colour follows the active theme. */
  var lastBar = '';
  function barColor() {
    try {
      var el = document.querySelector('.app, #app, main') || document.body;
      var c = getComputedStyle(document.body).backgroundColor;
      if (!c || c === 'rgba(0, 0, 0, 0)' || c === 'transparent') c = getComputedStyle(document.documentElement).backgroundColor;
      if (!c || c === 'rgba(0, 0, 0, 0)' || c === 'transparent') return;
      if (c !== lastBar) { lastBar = c; nat('setBars', c); }
    } catch (e) {}
  }
  setInterval(barColor, 1500);
  document.addEventListener('DOMContentLoaded', function () { setTimeout(barColor, 300); });

  /* 5. Speaker / earpiece button inside the site's own call controls,
     so it takes the look of whichever theme is active. */
  var SPK_ON = 'M11 5 6 9H2v6h4l5 4V5Z M15.5 8.5a5 5 0 0 1 0 7 M19 5a10 10 0 0 1 0 14';
  var SPK_OFF = 'M11 5 6 9H2v6h4l5 4V5Z M16 9l5 6 M21 9l-5 6';
  function paintSpeaker(btn) {
    var on = !!nat('isSpeakerOn');
    btn.classList.toggle('off', !on);
    btn.setAttribute('aria-pressed', String(on));
    btn.title = on ? 'Громкая связь: вкл (нажмите для динамика у уха)' : 'Громкая связь: выкл';
    var p = btn.querySelector('path'); if (p) p.setAttribute('d', on ? SPK_ON : SPK_OFF);
  }
  function ensureSpeakerButton() {
    if (!N) return;
    var mic = document.getElementById('toggle-mic');
    if (!mic) return;
    var btn = document.getElementById('lchat-speaker');
    if (!btn) {
      btn = document.createElement('button');
      btn.id = 'lchat-speaker'; btn.type = 'button';
      btn.className = mic.className.replace(/\boff\b/g, '').trim();
      btn.setAttribute('data-icon', 'speaker');
      var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('aria-hidden', 'true');
      var path = document.createElementNS(svg.namespaceURI, 'path'); svg.appendChild(path); btn.appendChild(svg);
      btn.addEventListener('click', function (e) { e.preventDefault(); nat('setSpeaker', !nat('isSpeakerOn')); paintSpeaker(btn); });
      mic.parentNode.insertBefore(btn, mic.nextSibling);
    }
    paintSpeaker(btn);
  }
  function removeSpeakerButton() { var b = document.getElementById('lchat-speaker'); if (b) b.remove(); }
  window.__lchatPaintSpeaker = function () { var b = document.getElementById('lchat-speaker'); if (b) paintSpeaker(b); };

  /* 6. Android WebView has no screen sharing; hide that one button. */
  if (N) {
    var st = document.createElement('style');
    st.textContent = '#share-screen{display:none!important}';
    (document.head || document.documentElement).appendChild(st);
  }

  /* 7. "Accept" from the incoming-call notification: join automatically. */
  function autoJoin() {
    var want = sessionStorage.getItem('lchat-autojoin');
    if (!want) return;
    var tries = 0;
    var t = setInterval(function () {
      tries++;
      var b = document.getElementById('join-call');
      var lobby = document.getElementById('call-lobby');
      var gl = document.getElementById('guest-name-label'), gn = document.getElementById('guest-name');
      var nameOk = !gl || gl.hidden || (gn && gn.value.trim().length >= 2);
      if (b && !b.disabled && lobby && !lobby.hidden && b.offsetParent !== null && nameOk) { sessionStorage.removeItem('lchat-autojoin'); clearInterval(t); b.click(); }
      if (inCall() || tries > 240) { sessionStorage.removeItem('lchat-autojoin'); clearInterval(t); }
    }, 500);
  }
  if (/[?&]lchat_autojoin=1/.test(location.search)) { try { sessionStorage.setItem('lchat-autojoin', '1'); } catch (e) {} }
  document.addEventListener('DOMContentLoaded', autoJoin);

  /* 7b. App layout layer (compact drawer etc.), scrim, back-button handling. */
  try { document.documentElement.classList.add('lchat-app'); } catch (e) {}
  function appLayout() {
    if (!document.getElementById('lchat-app-css')) {
      var l = document.createElement('link');
      l.id = 'lchat-app-css'; l.rel = 'stylesheet'; l.href = 'assets/lx/lchat-app.css?v=23c'; // relative: LChat may live in a sub-folder of a custom host
      document.body.appendChild(l);
    }
    serverSwitch();
    var menu = document.getElementById('weba-menu');
    if (!menu) return;
    document.documentElement.classList.add('lchat-app');
    // Native skin keeps the drawer inside the header, where the bottom bar covers it;
    // the design themes already move it to <body>. Do the same on phones.
    if (menu.parentNode !== document.body && window.matchMedia('(max-width: 760px)').matches) document.body.appendChild(menu);
    // Group the small info links into one compact block at the end of the menu.
    var legal = menu.querySelector('.lchat-legal');
    var sel = 'a[href="privacy.php"],a[href="terms.php"],a[href="rules.php"],a[href="application.php"],a[href="docs.php"],a[href*="github.com"]';
    var links = menu.querySelectorAll(sel);
    if (links.length) {
      if (!legal) { legal = document.createElement('div'); legal.className = 'lchat-legal'; }
      links.forEach(function (a) { if (a.parentNode !== legal) legal.appendChild(a); });
      var host = links[0].closest('.lx-xp-col-left') || menu;
      if (legal.parentNode !== host || host.lastElementChild !== legal) host.appendChild(legal);
    }
    var scrim = document.getElementById('lchat-scrim');
    if (!scrim) {
      scrim = document.createElement('div'); scrim.id = 'lchat-scrim'; scrim.hidden = true;
      scrim.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); closeMenu(); });
      document.body.appendChild(scrim);
    }
    if (!menu.__lchatObs) {
      menu.__lchatObs = new MutationObserver(syncMenu);
      menu.__lchatObs.observe(menu, { attributes: true, attributeFilter: ['hidden', 'class', 'style'] });
    }
    syncMenu();
  }
  /* 7c. Custom host: "Сменить сервер" in the drawer and under the login form. */
  function serverLabel() { try { return N && N.serverLabel ? N.serverLabel() : location.host; } catch (e) { return location.host; } }
  function serverSwitch() {
    if (!N || !N.changeServer) return;
    var menu = document.getElementById('weba-menu');
    if (menu && !document.getElementById('lchat-server-item')) {
      var b = document.createElement('button');
      b.type = 'button'; b.id = 'lchat-server-item'; b.className = 'lchat-server-item';
      b.innerHTML = '<span class="lchat-server-t">\uD83C\uDF10 Сменить сервер</span><small class="lchat-server-h"></small>';
      b.querySelector('small').textContent = serverLabel();
      b.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); closeMenu(); nat('changeServer'); });
      var proxies = menu.querySelectorAll('button[data-proxy-target]');
      var last = proxies.length ? proxies[proxies.length - 1] : null;
      if (last && last.parentNode) last.parentNode.insertBefore(b, last.nextSibling); else menu.appendChild(b);
    }
    var form = document.getElementById('auth-form');
    if (form && !document.getElementById('lchat-server-auth')) {
      var d = document.createElement('div');
      d.id = 'lchat-server-auth'; d.className = 'lchat-server-auth';
      d.innerHTML = '<span>Сервер: <b></b></span><button type="button">Сменить сервер</button>';
      d.querySelector('b').textContent = serverLabel();
      d.querySelector('button').addEventListener('click', function (e) { e.preventDefault(); nat('changeServer'); });
      form.parentNode.insertBefore(d, form.nextSibling);
    }
  }
  function menuOpen() { var m = document.getElementById('weba-menu'); return !!(m && !m.hidden && m.offsetWidth > 0 && getComputedStyle(m).display !== 'none'); }
  function syncMenu() {
    var scrim = document.getElementById('lchat-scrim'); var open = menuOpen();
    if (scrim && window.matchMedia('(max-width: 760px)').matches) scrim.hidden = !open;
    if (open) {
      var act = document.querySelector('#weba-menu .lx-themes-row > button[aria-pressed="true"]');
      if (act && act.parentNode) { var row = act.parentNode; row.scrollLeft = Math.max(0, act.offsetLeft - row.offsetLeft - 8); }
    }
  }
  function closeMenu() { var t = document.getElementById('main-menu'); if (menuOpen() && t) t.click(); setTimeout(syncMenu, 50); }
  document.addEventListener('DOMContentLoaded', function () { appLayout(); setTimeout(appLayout, 800); setTimeout(appLayout, 2500); });
  window.__lchatBack = function () {
    if (menuOpen()) { closeMenu(); return true; }
    // Bookmark reminder card first (not a <dialog>).
    var note = document.querySelector('.tools-reminder');
    if (note) { note.remove(); return true; }
    // Tools hub, channel comments, #modal, or any other open dialog.
    var d = document.querySelector('dialog.tools-dialog[open], dialog.discussion-dialog[open], #modal[open], dialog[open]');
    if (d) { try { d.close(); } catch (e) {} return true; }
    return false;
  };

  /* 7d. Open a specific message from a reminder / message notification (?chat=&lchat_msg=). */
  function openLinkedMessage() {
    var params;
    try { params = new URLSearchParams(location.search); } catch (e) { return; }
    var mid = params.get('lchat_msg');
    if (!mid) return;
    var tries = 0;
    var t = setInterval(function () {
      tries++;
      var app = window.LChat;
      if (app && app.getUser && app.getUser() && app.getSelected && app.getSelected() && app.revealMessage) {
        clearInterval(t);
        var go = function () {
          var row = document.querySelector('#message-items [data-message-id="' + Number(mid) + '"]');
          var done = function (el) {
            if (!el) return;
            el.scrollIntoView({ block: 'center', behavior: 'smooth' });
            el.classList.add('community-highlight');
            setTimeout(function () { el.classList.remove('community-highlight'); }, 1800);
          };
          if (row) done(row);
          else Promise.resolve(app.revealMessage(Number(mid))).then(done).catch(function () {});
        };
        setTimeout(go, 400);
        return;
      }
      if (tries > 40) clearInterval(t);
    }, 400);
  }
  document.addEventListener('DOMContentLoaded', openLinkedMessage);
  if (document.readyState !== 'loading') setTimeout(openLinkedMessage, 0);

  /* 8. Native hooks used by the notification "hang up" action. */
  window.__lchatHangup = function () { var b = document.getElementById('leave-call'); if (b && inCall()) b.click(); };

  /* 9. Downloads of blob:/data: links (WebView can't hand them to DownloadManager). */
  document.addEventListener('click', function (e) {
    if (!N) return;
    var a = e.target && e.target.closest && e.target.closest('a[href]');
    if (!a) return;
    var href = a.href || '';
    if (!/^(blob:|data:)/.test(href)) return;
    if (!a.hasAttribute('download') && !/^data:/.test(href)) return;
    e.preventDefault();
    var name = a.getAttribute('download') || 'lchat-file';
    fetch(href).then(function (r) { return r.blob(); }).then(function (b) {
      var fr = new FileReader();
      fr.onload = function () { var s = String(fr.result); nat('saveBase64', name, b.type || 'application/octet-stream', s.slice(s.indexOf(',') + 1)); };
      fr.readAsDataURL(b);
    }).catch(function () {});
  }, true);
})();
