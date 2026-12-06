const { contextBridge, ipcRenderer } = require('electron');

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
