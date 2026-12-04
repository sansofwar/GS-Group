const { app, BrowserWindow, Tray, Menu, Notification, shell, session, dialog, ipcMain } = require('electron');
const { spawn } = require('child_process');
const http = require('http');
const https = require('https');
const os = require('os');
const fs = require('fs');
const path = require('path');

const URL_LOCAL = 'http://127.0.0.1:8000';
const ICONE     = path.join(__dirname, 'icon.png');

let janela = null;
let janelaConfig = null;
let bandeja = null;
let servidorPhp = null;
let saindo = false;
let avisouBandeja = false;
let versaoAvisada = null;
let baixandoUpdate = false;
let estadoUpdate = {
    status: 'ocioso', // ocioso | verificando | disponivel | baixando | instalando | atualizado | erro
    versaoAtual: app.getVersion(),
    novaVersao: null,
    notas: '',
    progresso: 0,
    erro: '',
    dados: null,
};

function emitirUpdate(parcial = {}) {
    estadoUpdate = { ...estadoUpdate, ...parcial, versaoAtual: app.getVersion() };
    if (janela && !janela.isDestroyed()) {
        janela.webContents.send('update:status', {
            status: estadoUpdate.status,
            versaoAtual: estadoUpdate.versaoAtual,
            novaVersao: estadoUpdate.novaVersao,
            notas: estadoUpdate.notas,
            progresso: estadoUpdate.progresso,
            erro: estadoUpdate.erro,
        });
    }
}

// Garante apenas uma instância aberta do GS Group
if (!app.requestSingleInstanceLock()) {
    app.quit();
    process.exit(0);
}

app.setAppUserModelId('GS Group');

// ===== Configuração do servidor (Local ou Remoto) =====

function caminhoConfig() {
    return path.join(app.getPath('userData'), 'servidor.json');
}

function lerConfig() {
    try {
        const d = JSON.parse(fs.readFileSync(caminhoConfig(), 'utf8'));
        return { modo: d.modo === 'remoto' ? 'remoto' : 'local', urlRemota: d.urlRemota || '' };
    } catch {
        return { modo: 'local', urlRemota: '' };
    }
}

function salvarConfig(cfg) {
    fs.writeFileSync(caminhoConfig(), JSON.stringify(cfg, null, 2));
}

function urlAtual() {
    const cfg = lerConfig();
    return (cfg.modo === 'remoto' && cfg.urlRemota) ? cfg.urlRemota : URL_LOCAL;
}

function ipsLocais() {
    const ips = [];
    const ifaces = os.networkInterfaces();
    for (const lista of Object.values(ifaces)) {
        for (const i of lista || []) {
            if (i.family === 'IPv4' && !i.internal) ips.push(i.address);
        }
    }
    return ips;
}

function clienteHttp(url) {
    return url.startsWith('https://') ? https : http;
}

function servidorOnline(baseUrl) {
    return new Promise((resolve) => {
        try {
            const req = clienteHttp(baseUrl).get(baseUrl + '/index.php', (res) => {
                res.resume();
                resolve(true);
            });
            req.on('error', () => resolve(false));
            req.setTimeout(2500, () => { req.destroy(); resolve(false); });
        } catch {
            resolve(false);
        }
    });
}

async function garantirServidor() {
    const cfg = lerConfig();
    const base = urlAtual();

    if (await servidorOnline(base)) return true;

    // Se estiver em modo remoto, não tenta iniciar WSL local
    if (cfg.modo === 'remoto') return false;

    // Sobe o PHP do WSL Ubuntu ouvindo em 0.0.0.0:8000 (permite colegas na mesma rede conectarem)
    servidorPhp = spawn(
        'wsl.exe',
        ['-d', 'Ubuntu', '--', 'bash', '-lic', 'cd ~/estudos-php/teste/login && exec php -S 0.0.0.0:8000'],
        { windowsHide: true, stdio: 'ignore' }
    );
    servidorPhp.on('error', () => {});

    for (let i = 0; i < 30; i++) {
        await new Promise((r) => setTimeout(r, 500));
        if (await servidorOnline(base)) return true;
    }
    return false;
}

function encerrarServidor() {
    if (servidorPhp && !servidorPhp.killed) {
        try { servidorPhp.kill(); } catch (_) {}
        servidorPhp = null;
    }
}

// ===== Verificador automático de atualizações =====

function versaoMaior(nova, atual) {
    const a = String(nova || '0').split('.').map(Number);
    const b = String(atual || '0').split('.').map(Number);
    const len = Math.max(a.length, b.length);
    for (let i = 0; i < len; i++) {
        const x = a[i] || 0, y = b[i] || 0;
        if (x > y) return true;
        if (x < y) return false;
    }
    return false;
}

function buscarJson(rota) {
    const base = urlAtual();
    return new Promise((resolve, reject) => {
        const req = clienteHttp(base).get(base + rota, (res) => {
            let body = '';
            res.on('data', (c) => body += c);
            res.on('end', () => {
                try { resolve(JSON.parse(body)); } catch (e) { reject(e); }
            });
        });
        req.on('error', reject);
        req.setTimeout(4000, () => { req.destroy(); reject(new Error('timeout')); });
    });
}

function aplicarAtualizacaoAutomatica(zipLocal) {
    const pastaDestino = path.dirname(process.execPath);
    const nomeExe = path.basename(process.execPath);
    const tmpBase = path.dirname(zipLocal);
    const pastaExt = path.join(tmpBase, 'extraido');
    const psScript = path.join(tmpBase, 'atualizar.ps1');

    const escPs = (s) => String(s).replace(/'/g, "''");
    const script = [
        `$ErrorActionPreference = 'SilentlyContinue'`,
        `Wait-Process -Id ${process.pid} -Timeout 20`,
        `Start-Sleep -Milliseconds 600`,
        `Expand-Archive -LiteralPath '${escPs(zipLocal)}' -DestinationPath '${escPs(pastaExt)}' -Force`,
        `$exeEncontrado = Get-ChildItem -LiteralPath '${escPs(pastaExt)}' -Filter '${escPs(nomeExe)}' -Recurse | Select-Object -First 1`,
        `if ($exeEncontrado) {`,
        `  $origem = $exeEncontrado.DirectoryName`,
        `  Copy-Item -Path (Join-Path $origem '*') -Destination '${escPs(pastaDestino)}' -Recurse -Force`,
        `}`,
        `Start-Process -FilePath '${escPs(path.join(pastaDestino, nomeExe))}' -WorkingDirectory '${escPs(pastaDestino)}'`,
        `Start-Sleep -Seconds 2`,
        `Remove-Item -LiteralPath '${escPs(tmpBase)}' -Recurse -Force`,
    ].join('\r\n');

    fs.writeFileSync(psScript, '\uFEFF' + script, 'utf8');
    spawn('powershell.exe', ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden', '-File', psScript], {
        detached: true,
        stdio: 'ignore',
        windowsHide: true,
    }).unref();

    saindo = true;
    encerrarServidor();
    app.quit();
}

function baixarAtualizacao(dados) {
    if (baixandoUpdate || !dados) return;
    baixandoUpdate = true;
    emitirUpdate({ status: 'baixando', progresso: 0, novaVersao: dados.versao, notas: dados.notas || '', erro: '' });

    const base = urlAtual();
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gs-group-upd-'));
    const destino = path.join(tmpDir, `GS-Group-v${dados.versao}-Windows-x64.zip`);
    const arquivo = fs.createWriteStream(destino);

    if (Notification.isSupported()) {
        new Notification({
            title: `GS Group v${dados.versao}`,
            body: 'Baixando atualização automática...',
            icon: ICONE,
        }).show();
    }

    clienteHttp(base).get(base + dados.download_url, (res) => {
        if (res.statusCode !== 200) {
            arquivo.close();
            fs.rmSync(tmpDir, { recursive: true, force: true });
            baixandoUpdate = false;
            emitirUpdate({ status: 'erro', erro: 'Falha ao baixar pacote.' });
            return;
        }
        const total = parseInt(res.headers['content-length'] || '0', 10) || dados.tamanho_bytes || 0;
        let recebido = 0;
        let ultimoPct = -1;

        res.on('data', (chunk) => {
            recebido += chunk.length;
            if (total > 0) {
                const pct = Math.min(99, Math.round((recebido / total) * 100));
                if (pct !== ultimoPct) {
                    ultimoPct = pct;
                    emitirUpdate({ status: 'baixando', progresso: pct });
                }
            }
        });

        res.pipe(arquivo);
        arquivo.on('finish', () => {
            arquivo.close(() => {
                baixandoUpdate = false;
                if (app.isPackaged && process.platform === 'win32') {
                    emitirUpdate({ status: 'instalando', progresso: 100 });
                    aplicarAtualizacaoAutomatica(destino);
                } else {
                    const dl = path.join(app.getPath('downloads'), path.basename(destino));
                    fs.copyFileSync(destino, dl);
                    fs.rmSync(tmpDir, { recursive: true, force: true });
                    emitirUpdate({ status: 'atualizado', progresso: 100 });
                    shell.showItemInFolder(dl);
                }
            });
        });
    }).on('error', () => {
        arquivo.close();
        fs.rmSync(tmpDir, { recursive: true, force: true });
        baixandoUpdate = false;
        emitirUpdate({ status: 'erro', erro: 'Falha na conexão ao baixar.' });
    });
}

async function verificarAtualizacao(silencioso = true) {
    if (baixandoUpdate) return estadoUpdate;
    if (!silencioso) emitirUpdate({ status: 'verificando', erro: '' });
    try {
        const dados = await buscarJson('/api_versao.php');
        const atual = app.getVersion();

        if (dados.disponivel && versaoMaior(dados.versao, atual)) {
            emitirUpdate({
                status: 'disponivel',
                novaVersao: dados.versao,
                notas: dados.notas || '',
                dados,
                erro: '',
            });
            if (silencioso && versaoAvisada !== dados.versao) {
                versaoAvisada = dados.versao;
                if (Notification.isSupported()) {
                    new Notification({
                        title: `Atualização disponível · v${dados.versao}`,
                        body: 'Clique no botão "Atualizar" no topo do GS Group para instalar automaticamente.',
                        icon: ICONE,
                    }).show();
                }
            }
        } else {
            emitirUpdate({
                status: silencioso ? 'ocioso' : 'atualizado',
                novaVersao: null,
                notas: '',
                dados: null,
                erro: '',
            });
        }
    } catch (_) {
        emitirUpdate({
            status: silencioso ? 'ocioso' : 'erro',
            erro: silencioso ? '' : 'Servidor indisponível.',
        });
    }
    return estadoUpdate;
}

ipcMain.handle('update:estado', () => ({
    status: estadoUpdate.status,
    versaoAtual: app.getVersion(),
    novaVersao: estadoUpdate.novaVersao,
    notas: estadoUpdate.notas,
    progresso: estadoUpdate.progresso,
    erro: estadoUpdate.erro,
}));

ipcMain.handle('update:verificar', async () => {
    const res = await verificarAtualizacao(false);
    return {
        status: res.status,
        versaoAtual: app.getVersion(),
        novaVersao: res.novaVersao,
        notas: res.notas,
        progresso: res.progresso,
        erro: res.erro,
    };
});

ipcMain.handle('update:instalar', async () => {
    if (baixandoUpdate) return true;
    if (!estadoUpdate.dados) {
        await verificarAtualizacao(false);
    }
    if (estadoUpdate.dados && estadoUpdate.status === 'disponivel') {
        baixarAtualizacao(estadoUpdate.dados);
        return true;
    }
    return false;
});

function abrirConfigServidor() {
    if (janelaConfig) { janelaConfig.focus(); return; }
    janelaConfig = new BrowserWindow({
        width: 540,
        height: 490,
        resizable: false,
        title: 'Configurar Servidor · GS Group',
        icon: ICONE,
        backgroundColor: '#0b1120',
        autoHideMenuBar: true,
        parent: janela || undefined,
        webPreferences: {
            contextIsolation: true,
            nodeIntegration: false,
            preload: path.join(__dirname, 'preload.js'),
        },
    });
    janelaConfig.loadFile(path.join(__dirname, 'servidor.html'));
    janelaConfig.on('closed', () => { janelaConfig = null; });
}

ipcMain.handle('config:carregar', () => ({
    ...lerConfig(),
    ips: ipsLocais(),
}));

ipcMain.handle('config:salvar', async (_ev, dados) => {
    salvarConfig({ modo: dados.modo, urlRemota: dados.urlRemota || '' });
    if (janelaConfig) janelaConfig.close();
    await conectarApp();
    return true;
});

function abrirRota(rota) {
    if (!janela) return;
    janela.show();
    janela.focus();
    if (rota) janela.loadURL(urlAtual() + rota);
}

function criarBandeja() {
    bandeja = new Tray(ICONE);
    bandeja.setToolTip(`GS Group v${app.getVersion()}`);
    bandeja.setContextMenu(Menu.buildFromTemplate([
        { label: 'Abrir GS Group', click: () => abrirRota() },
        { type: 'separator' },
        { label: '🏠 Home',      click: () => abrirRota('/painel.php') },
        { label: '🗒️ Anotações', click: () => abrirRota('/anotacoes.php') },
        { label: '⏰ Lembretes', click: () => abrirRota('/lembretes.php') },
        { label: '🏢 Salas',     click: () => abrirRota('/salas.php') },
        { type: 'separator' },
        { label: '🌐 Configurar servidor...', click: () => abrirConfigServidor() },
        { label: `🔄 Verificar atualizações (v${app.getVersion()})`, click: () => verificarAtualizacao(false) },
        { label: 'Sair do GS Group', click: () => { saindo = true; app.quit(); } },
    ]));
    bandeja.on('double-click', () => abrirRota());
}

async function conectarApp() {
    if (!janela) return;
    await janela.loadFile(path.join(__dirname, 'carregando.html'));
    const ok = await garantirServidor();
    if (ok) {
        janela.loadURL(urlAtual());
        setTimeout(() => verificarAtualizacao(true), 5000);
    } else {
        const resp = await dialog.showMessageBox(janela, {
            type: 'warning',
            title: 'GS Group — Não foi possível conectar',
            message: `Não foi possível acessar ${urlAtual()}.`,
            detail: 'Se você está conectando ao servidor de outro colega, clique em "Configurar servidor" para informar o endereço.',
            buttons: ['Configurar servidor', 'Tentar novamente', 'Sair'],
            defaultId: 0,
        });
        if (resp.response === 0) abrirConfigServidor();
        else if (resp.response === 1) conectarApp();
        else { saindo = true; app.quit(); }
    }
}

async function criarJanela() {
    session.defaultSession.setPermissionRequestHandler((_wc, perm, cb) => {
        cb(perm === 'notifications');
    });

    janela = new BrowserWindow({
        width: 1280,
        height: 820,
        minWidth: 900,
        minHeight: 620,
        title: 'GS Group',
        icon: ICONE,
        backgroundColor: '#0b1120',
        autoHideMenuBar: true,
        webPreferences: {
            contextIsolation: true,
            nodeIntegration: false,
            preload: path.join(__dirname, 'preload.js'),
        },
    });

    janela.webContents.setWindowOpenHandler(({ url }) => {
        if (!url.startsWith(urlAtual())) {
            shell.openExternal(url);
            return { action: 'deny' };
        }
        return { action: 'allow' };
    });

    janela.on('close', (e) => {
        if (!saindo) {
            e.preventDefault();
            janela.hide();
            if (!avisouBandeja && Notification.isSupported()) {
                avisouBandeja = true;
                new Notification({
                    title: 'GS Group continua em segundo plano',
                    body: 'Seus lembretes e mensagens das salas continuarão notificando. Clique no ícone da bandeja para reabrir ou sair.',
                    icon: ICONE,
                }).show();
            }
        }
    });

    await conectarApp();
    setInterval(() => verificarAtualizacao(true), 15 * 60 * 1000);
}

app.on('second-instance', () => abrirRota());

app.whenReady().then(() => {
    criarBandeja();
    criarJanela();
});

app.on('before-quit', () => {
    saindo = true;
    encerrarServidor();
});
