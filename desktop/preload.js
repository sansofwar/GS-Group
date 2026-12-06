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

contextBridge.exposeInMainWorld('gsBackup', {
    existe: (mes) => ipcRenderer.invoke('backup:existe', mes),
    salvar: (dados) => ipcRenderer.invoke('backup:salvar', dados),
    pasta:  () => ipcRenderer.invoke('backup:pasta'),
});

contextBridge.exposeInMainWorld('gsJanela', {
    minimizar:  () => ipcRenderer.invoke('janela:minimizar'),
    maximizar:  () => ipcRenderer.invoke('janela:maximizar'),
    fechar:     () => ipcRenderer.invoke('janela:fechar'),
    maximizada: () => ipcRenderer.invoke('janela:maximizada'),
});

// ===== Barra de janela personalizada no estilo GS Group com botões estilo macOS =====
window.addEventListener('DOMContentLoaded', () => {
    if (document.getElementById('gs-mac-titlebar')) return;
    // Não injeta na janela modal de configuração do servidor
    if (location.protocol === 'file:' && location.pathname.toLowerCase().endsWith('servidor.html')) return;

    document.documentElement.classList.add('gs-mac-bar');

    const style = document.createElement('style');
    style.id = 'gs-mac-titlebar-css';
    style.textContent = `
        html.gs-mac-bar body {
            padding-top: 34px !important;
            box-sizing: border-box !important;
        }
        html.gs-mac-bar .topbar {
            top: 34px !important;
        }
        html.gs-mac-bar .notif-drawer {
            top: 34px !important;
            height: calc(100vh - 34px) !important;
        }
        #gs-mac-titlebar {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            height: 34px;
            z-index: 2147483640;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 12px;
            background: var(--topbar, #0b1120);
            border-bottom: 1px solid var(--borda, rgba(148, 163, 184, 0.16));
            color: var(--texto-suave, #94a3b8);
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            font-size: 12px;
            font-weight: 600;
            user-select: none;
            -webkit-user-select: none;
            -webkit-app-region: drag;
            box-sizing: border-box;
        }
        .gs-mac-lights {
            display: flex;
            align-items: center;
            gap: 8px;
            -webkit-app-region: no-drag;
            padding: 4px 2px;
        }
        .gs-mac-dot {
            width: 12px;
            height: 12px;
            border-radius: 50%;
            border: 1px solid rgba(0, 0, 0, 0.22);
            padding: 0;
            margin: 0;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.25);
            transition: transform 0.12s ease, filter 0.12s ease;
            outline: none;
        }
        .gs-mac-dot:active {
            transform: scale(0.9);
            filter: brightness(0.88);
        }
        .gs-mac-dot svg {
            width: 8px;
            height: 8px;
            opacity: 0;
            transition: opacity 0.12s ease;
            pointer-events: none;
        }
        .gs-mac-lights:hover .gs-mac-dot svg {
            opacity: 1;
        }
        .gs-mac-close { background: #ff5f57; border-color: #e0443e; }
        .gs-mac-min   { background: #febc2e; border-color: #d89e24; }
        .gs-mac-max   { background: #28c840; border-color: #1aab29; }
        .gs-mac-title {
            max-width: 72vw;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            letter-spacing: 0.01em;
            color: var(--texto-suave, #94a3b8);
            pointer-events: none;
        }
        .gs-mac-title strong {
            color: var(--texto, #f8fafc);
            font-weight: 700;
            margin-right: 4px;
        }
        @media print {
            #gs-mac-titlebar { display: none !important; }
            html.gs-mac-bar body { padding-top: 0 !important; }
        }
    `;
    (document.head || document.documentElement).appendChild(style);

    const bar = document.createElement('div');
    bar.id = 'gs-mac-titlebar';
    bar.innerHTML = `
        <div class="gs-mac-title" id="gs-mac-title-txt"></div>
        <div class="gs-mac-lights" aria-label="Controles da janela">
            <button type="button" class="gs-mac-dot gs-mac-min" title="Minimizar" aria-label="Minimizar">
                <svg viewBox="0 0 10 10"><path d="M2 5h6" stroke="#6b4700" stroke-width="1.6" stroke-linecap="round"/></svg>
            </button>
            <button type="button" class="gs-mac-dot gs-mac-max" title="Maximizar / Restaurar" aria-label="Maximizar ou restaurar">
                <svg viewBox="0 0 10 10"><path d="M2.5 5h5M5 2.5v5" stroke="#00550a" stroke-width="1.5" stroke-linecap="round"/></svg>
            </button>
            <button type="button" class="gs-mac-dot gs-mac-close" title="Fechar" aria-label="Fechar">
                <svg viewBox="0 0 10 10"><path d="M2.2 2.2l5.6 5.6M7.8 2.2l-5.6 5.6" stroke="#4d0000" stroke-width="1.5" stroke-linecap="round"/></svg>
            </button>
        </div>
    `;
    document.body.prepend(bar);

    const titleEl = bar.querySelector('#gs-mac-title-txt');
    function syncTitle() {
        const t = (document.title || 'GS Group').replace(/\s*[·\-—]\s*GS Group\s*$/i, '').trim();
        titleEl.innerHTML = t && t.toLowerCase() !== 'gs group'
            ? `<strong>✦ GS Group</strong> · ${t.replace(/</g, '&lt;')}`
            : '<strong>✦ GS Group</strong>';
    }
    syncTitle();
    const titleNode = document.querySelector('title');
    if (titleNode) {
        new MutationObserver(syncTitle).observe(titleNode, { childList: true });
    }

    bar.querySelector('.gs-mac-close').addEventListener('click', () => ipcRenderer.invoke('janela:fechar'));
    bar.querySelector('.gs-mac-min').addEventListener('click', () => ipcRenderer.invoke('janela:minimizar'));
    bar.querySelector('.gs-mac-max').addEventListener('click', () => ipcRenderer.invoke('janela:maximizar'));
    bar.addEventListener('dblclick', (e) => {
        if (e.target.closest('.gs-mac-lights')) return;
        ipcRenderer.invoke('janela:maximizar');
    });
});
