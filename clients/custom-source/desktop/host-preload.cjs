'use strict';
const { contextBridge, ipcRenderer } = require('electron');
contextBridge.exposeInMainWorld('host', {
  state: () => ipcRenderer.invoke('host:state'),
  check: raw => ipcRenderer.invoke('host:check', raw),
  confirm: found => ipcRenderer.invoke('host:confirm', found),
  forget: base => ipcRenderer.invoke('host:forget', base),
  cancel: () => ipcRenderer.send('host:cancel')
});
