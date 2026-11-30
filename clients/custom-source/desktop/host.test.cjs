const { test } = require('node:test');
const assert = require('node:assert/strict');
const { isLan, label, candidates, partition, backupName, OFFICIAL, Reject } = require('./host.cjs');

test('LAN detection matches the Android client', () => {
  for (const h of ['127.0.0.1', 'localhost', '192.168.1.10', '10.0.0.1', '172.16.5.1', '172.31.0.1', 'nas', 'box.local', '::1', 'fd12::1']) assert(isLan(h), h);
  for (const h of ['chat.lbs.su', 'example.com', '8.8.8.8', '172.32.0.1', '11.0.0.1']) assert(!isLan(h), h);
});

test('candidates: https first, http only as a LAN fallback, official default is accepted', () => {
  assert.deepEqual(candidates('chat.lbs.su'), ['https://chat.lbs.su/']);
  assert.deepEqual(candidates(OFFICIAL), ['https://chat.lbs.su/']);
  assert.deepEqual(candidates('example.com/lchat'), ['https://example.com/lchat/']);
  assert.deepEqual(candidates('example.com/index.php'), ['https://example.com/']);
  assert.deepEqual(candidates('192.168.1.10:8080'), ['https://192.168.1.10:8080/', 'http://192.168.1.10:8080/']);
  assert.deepEqual(candidates('http://127.0.0.1:8090'), ['http://127.0.0.1:8090/']);
  assert.throws(() => candidates('http://example.com'), Reject);
  assert.throws(() => candidates('ftp://x.com'), Reject);
  assert.throws(() => candidates('user:pass@host'), Reject);
});

test('labels hide https and keep http, port and path', () => {
  assert.equal(label('https://chat.lbs.su/'), 'chat.lbs.su');
  assert.equal(label('http://192.168.1.10:8080/lchat/'), 'http://192.168.1.10:8080/lchat');
});

test('cookie partition and backup name are per host', () => {
  const a = partition('https://chat.lbs.su/'), b = partition('http://127.0.0.1:8090/');
  assert.notEqual(a, b);
  assert.match(a, /^persist:lchat-/);
  assert.notEqual(backupName('https://chat.lbs.su/'), backupName('http://127.0.0.1:8090/'));
  assert.notEqual(a, 'persist:lchat');
});

test('setBase retargets permissions to the chosen host only', () => {
  const p = require('./policy.cjs');
  const prev = p.getBase();
  try {
    p.setBase('https://my.example.org/lchat/');
    assert(p.trusted('https://my.example.org/lchat/index.php'));
    assert(p.permissionAllowed('https://my.example.org/', 'media', { mediaTypes: ['audio'] }));
    assert(!p.permissionAllowed('https://chat.lbs.su/', 'media', { mediaTypes: ['audio'] }));
    assert.equal(p.getBase(), 'https://my.example.org/lchat/');
  } finally { p.setBase(prev); }
});
