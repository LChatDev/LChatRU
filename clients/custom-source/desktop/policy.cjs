'use strict';
// The site origin. Official LChat is always https://chat.lbs.su (overridable with --origin= for tests).
// LChat Custom calls setBase() after the user chooses a server.
let BASE = 'https://chat.lbs.su/';
let ORIGIN = 'https://chat.lbs.su';
const arg = process.argv.find(a => a.startsWith('--origin='));
function setBase(url) {
  const u = new URL(url);
  if (u.username || u.password) throw new Error('invalid base');
  if (!u.pathname.endsWith('/')) u.pathname += '/';
  u.hash = ''; u.search = '';
  BASE = u.href;
  ORIGIN = u.origin;
}
if (arg) { try { setBase(arg.slice(9)); } catch { /* keep default */ } }
function getBase() { return BASE; }
function getOrigin() { return ORIGIN; }
function trusted(value) {
  try { const u = new URL(value); return u.origin === ORIGIN && !u.username && !u.password; } catch { return false; }
}
function external(value) {
  try { const u = new URL(value); return ['https:', 'http:', 'mailto:'].includes(u.protocol) && !u.username && !u.password; } catch { return false; }
}
function permissionAllowed(value, permission, details = {}) {
  if (!trusted(value)) return false;
  if (['notifications', 'fullscreen', 'clipboard-sanitized-write', 'display-capture', 'speaker-selection'].includes(permission)) return true;
  return permission === 'media' && (!Array.isArray(details.mediaTypes) || details.mediaTypes.every(x => ['audio', 'video'].includes(x)));
}
function isSessionCookie(name) { return /^(lchat_session|PHPSESSID)/i.test(String(name || '')) || /sess/i.test(String(name || '')); }
module.exports = { get ORIGIN() { return ORIGIN; }, get BASE() { return BASE; }, setBase, getBase, getOrigin, trusted, external, permissionAllowed, isSessionCookie };
