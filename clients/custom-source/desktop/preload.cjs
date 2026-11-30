'use strict';
// Sandboxed preload: inject the desktop shim into the page's main world at document start.
const { ipcRenderer, webFrame } = require('electron');
try {
  const code = ipcRenderer.sendSync('lchat:shim');
  if (code) webFrame.executeJavaScript(code);
} catch (e) { /* page still works without the shim */ }
