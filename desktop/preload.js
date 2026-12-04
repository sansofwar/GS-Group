const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('gsConfig', {
    carregar: () => ipcRenderer.invoke('config:carregar'),
    salvar:   (dados) => ipcRenderer.invoke('config:salvar', dados),
});

contextBridge.exposeInMainWorld('gsUpdater', {
    estado:    () => ipcRenderer.invoke('update:estado'),
    verificar: () => ipcRenderer.invoke('update:verificar'),
    instalar:  () => ipcRenderer.invoke('update:instalar'),
    aoMudar:   (cb) => ipcRenderer.on('update:status', (_ev, dados) => cb(dados)),
});
