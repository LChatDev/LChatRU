/* LChat Desktop shim. Runs in the page at document start. It does not change
   site logic, API or auth: WebRTC connectivity, call state for the tray,
   auto-join from a call notification and jump-to-message from a reminder. */
(function () {
  'use strict';
  if (window.__lchatDesktop) return;
  window.__lchatDesktop = '1.0';
  var EXTRA_ICE = [
    { urls: ['stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302'] },
    { urls: ['stun:stun.cloudflare.com:3478'] }
  ];
  var Orig = window.RTCPeerConnection;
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
      pc.addEventListener('connectionstatechange', function () { if (pc.connectionState === 'closed') pcs.delete(pc); });
      return pc;
    };
    LPC.prototype = Orig.prototype;
    LPC.__lchat = true;
    try { Object.keys(Orig).forEach(function (k) { LPC[k] = Orig[k]; }); } catch (e) {}
    if (Orig.generateCertificate) LPC.generateCertificate = Orig.generateCertificate.bind(Orig);
    var origSet = Orig.prototype.setConfiguration;
    if (origSet) Orig.prototype.setConfiguration = function (cfg) { return origSet.call(this, fixConfig(cfg)); };
    var origClose = Orig.prototype.close;
    Orig.prototype.close = function () { pcs.delete(this); return origClose.apply(this, arguments); };
    window.RTCPeerConnection = LPC;
  }

  function inCall() { var s = document.getElementById('call-stage'); return !!(s && !s.hidden); }
  window.__lchatInCall = inCall;
  window.__lchatHangup = function () { var b = document.getElementById('leave-call'); if (b && inCall()) b.click(); };

  /* "Ответить" from the incoming-call notification: join automatically. */
  function autoJoin() {
    var want; try { want = sessionStorage.getItem('lchat-autojoin'); } catch (e) {}
    if (!want) return;
    var tries = 0;
    var t = setInterval(function () {
      tries++;
      var b = document.getElementById('join-call');
      var lobby = document.getElementById('call-lobby');
      var gl = document.getElementById('guest-name-label'), gn = document.getElementById('guest-name');
      var nameOk = !gl || gl.hidden || (gn && gn.value.trim().length >= 2);
      if (b && !b.disabled && lobby && !lobby.hidden && b.offsetParent !== null && nameOk) { sessionStorage.removeItem('lchat-autojoin'); clearInterval(t); b.click(); }
      if (inCall() || tries > 240) { try { sessionStorage.removeItem('lchat-autojoin'); } catch (e) {} clearInterval(t); }
    }, 500);
  }
  if (/[?&]lchat_autojoin=1/.test(location.search)) { try { sessionStorage.setItem('lchat-autojoin', '1'); } catch (e) {} }

  /* Open a specific message from a reminder notification (?chat=&lchat_msg=). */
  function openLinkedMessage() {
    var params; try { params = new URLSearchParams(location.search); } catch (e) { return; }
    var mid = params.get('lchat_msg');
    if (!mid) return;
    var tries = 0;
    var t = setInterval(function () {
      tries++;
      var app = window.LChat;
      if (app && app.getUser && app.getUser() && app.getSelected && app.getSelected() && app.revealMessage) {
        clearInterval(t);
        setTimeout(function () {
          var done = function (el) {
            if (!el) return;
            el.scrollIntoView({ block: 'center', behavior: 'smooth' });
            el.classList.add('community-highlight');
            setTimeout(function () { el.classList.remove('community-highlight'); }, 1800);
          };
          var row = document.querySelector('#message-items [data-message-id="' + Number(mid) + '"]');
          if (row) done(row); else Promise.resolve(app.revealMessage(Number(mid))).then(done).catch(function () {});
        }, 400);
        return;
      }
      if (tries > 40) clearInterval(t);
    }, 400);
  }
  function ready() { autoJoin(); openLinkedMessage(); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready); else ready();
})();
