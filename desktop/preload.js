const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('gsConfig', {
    carregar: () => ipcRenderer.invoke('config:carregar'),
    salvar:   (dados) => ipcRenderer.invoke('config:salvar', dados),
    testar:   (dados) => ipcRenderer.invoke('config:testar', dados),
    abrir:    () => ipcRenderer.invoke('config:abrir'),
    cancelar: () => ipcRenderer.invoke('config:cancelar'),
});

contextBridge.exposeInMainWorld('gsUpdater', {
    estado:    () => ipcRenderer.invoke('update:estado'),
    verificar: () => ipcRenderer.invoke('update:verificar'),
    instalar:  () => ipcRenderer.invoke('update:instalar'),
    reiniciar: () => ipcRenderer.invoke('update:reiniciar'),
    aoMudar:   (cb) => ipcRenderer.on('update:status', (_ev, dados) => cb(dados)),
});

contextBridge.exposeInMainWorld('gsNotif', {
    mostrar: (dados) => ipcRenderer.invoke('notif:mostrar', dados),
});
