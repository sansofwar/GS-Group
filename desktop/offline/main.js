// GS Group Offline — versão Desktop instalável que funciona sem internet.
// Traz um PHP portátil embutido e guarda o banco SQLite na própria máquina do usuário.
const { app, BrowserWindow, Tray, Menu, Notification, shell, session, dialog, ipcMain } = require('electron');
const { spawn } = require('child_process');
const http = require('http');
const https = require('https');
const net = require('net');
const os = require('os');
const fs = require('fs');
const path = require('path');

const URL_UPDATE_PADRAO = 'http://127.0.0.1:8000';

const NOME_APP = 'GS Group Offline';
const APP_ID   = 'GS Group Offline';

// Dados sempre em %APPDATA%\GS Group Offline (não se misturam com a versão online)
app.setName(NOME_APP);
app.setPath('userData', path.join(app.getPath('appData'), NOME_APP));
app.setAppUserModelId(APP_ID);

const PASTA_RECURSOS = app.isPackaged ? process.resourcesPath : path.join(__dirname, '..');
const PHP_EXE   = app.isPackaged ? path.join(PASTA_RECURSOS, 'php', 'php.exe') : 'php';
const PHP_EXT   = path.join(PASTA_RECURSOS, 'php', 'ext');
const WWW_ORIG  = app.isPackaged ? path.join(PASTA_RECURSOS, 'www') : path.join(__dirname, '..', '..', 'login');
const ICONE     = path.join(__dirname, 'icon.png');
const ICONE_ICO = path.join(__dirname, 'icon.ico');

const DADOS      = app.getPath('userData');
const PASTA_WWW  = path.join(DADOS, 'app-www');
const PASTA_DB   = path.join(DADOS, 'dados');
const BANCO      = path.join(PASTA_DB, 'banco.sqlite');
const PHP_INI    = path.join(DADOS, 'php.ini');
const LOG_PHP    = path.join(DADOS, 'servidor.log');

const PASTA_INSTALACAO = path.join(process.env.LOCALAPPDATA || DADOS, 'Programs', NOME_APP);
const CHAVE_REGISTRO   = 'HKCU\\Software\\Microsoft\\Windows\\CurrentVersion\\Uninstall\\GSGroupOffline';

let janela = null;
let bandeja = null;
let servidorPhp = null;
let porta = 8765;
let saindo = false;
let avisouBandeja = false;
let versaoAvisada = null;
let baixandoUpdate = false;
let estadoUpdate = {
    status: 'ocioso',
    versaoAtual: app.getVersion(),
    novaVersao: null,
    notas: '',
    progresso: 0,
    erro: '',
    dados: null,
};

const desinstalando = process.argv.includes('--desinstalar');

if (!desinstalando && !app.requestSingleInstanceLock()) {
    app.quit();
    process.exit(0);
}

// ===== Utilitários =====

function baseUrl() {
    return `http://127.0.0.1:${porta}`;
}

function lerPreferencias() {
    try {
        return JSON.parse(fs.readFileSync(path.join(DADOS, 'preferencias.json'), 'utf8'));
    } catch {
        return {};
    }
}

function salvarPreferencias(p) {
    fs.mkdirSync(DADOS, { recursive: true });
    fs.writeFileSync(path.join(DADOS, 'preferencias.json'), JSON.stringify(p, null, 2));
}

function mesmoCaminho(a, b) {
    return path.resolve(a).toLowerCase() === path.resolve(b).toLowerCase();
}

function executar(cmd, args) {
    return new Promise((resolve) => {
        const p = spawn(cmd, args, { windowsHide: true, stdio: 'ignore' });
        p.on('error', () => resolve(false));
        p.on('exit', (code) => resolve(code === 0));
    });
}

function notificar(titulo, corpo) {
    if (Notification.isSupported()) {
        new Notification({ title: titulo, body: corpo, icon: ICONE }).show();
    }
}

// ===== Instalação na máquina do usuário =====

function caminhosAtalhos() {
    return [
        path.join(app.getPath('desktop'), `${NOME_APP}.lnk`),
        path.join(app.getPath('appData'), 'Microsoft', 'Windows', 'Start Menu', 'Programs', `${NOME_APP}.lnk`),
    ];
}

function criarAtalhos(exe) {
    const icone = fs.existsSync(path.join(path.dirname(exe), 'resources', 'app', 'icon.ico'))
        ? path.join(path.dirname(exe), 'resources', 'app', 'icon.ico')
        : exe;
    for (const lnk of caminhosAtalhos()) {
        try {
            fs.mkdirSync(path.dirname(lnk), { recursive: true });
            shell.writeShortcutLink(lnk, 'create', {
                target: exe,
                cwd: path.dirname(exe),
                description: 'GS Group Offline — anotações, lembretes e projetos sem internet',
                icon: icone,
                iconIndex: 0,
                appUserModelId: APP_ID,
            });
        } catch (_) {}
    }
}

async function registrarDesinstalador(exe) {
    const icone = path.join(path.dirname(exe), 'resources', 'app', 'icon.ico');
    const valores = [
        ['DisplayName', 'REG_SZ', NOME_APP],
        ['DisplayVersion', 'REG_SZ', app.getVersion()],
        ['Publisher', 'REG_SZ', 'GS Group'],
        ['DisplayIcon', 'REG_SZ', fs.existsSync(icone) ? icone : exe],
        ['InstallLocation', 'REG_SZ', path.dirname(exe)],
        ['UninstallString', 'REG_SZ', `"${exe}" --desinstalar`],
        ['NoModify', 'REG_DWORD', '1'],
        ['NoRepair', 'REG_DWORD', '1'],
    ];
    for (const [nome, tipo, valor] of valores) {
        await executar('reg', ['add', CHAVE_REGISTRO, '/v', nome, '/t', tipo, '/d', valor, '/f']);
    }
}

async function oferecerInstalacao() {
    if (!app.isPackaged || process.platform !== 'win32') return false;

    const exeAtual = process.execPath;
    const pastaAtual = path.dirname(exeAtual);
    if (mesmoCaminho(pastaAtual, PASTA_INSTALACAO)) return false;

    const prefs = lerPreferencias();
    if (prefs.portatil) return false;

    const jaInstalado = fs.existsSync(path.join(PASTA_INSTALACAO, path.basename(exeAtual)));
    const resp = await dialog.showMessageBox({
        type: 'question',
        title: `Instalar ${NOME_APP}`,
        message: jaInstalado
            ? `Atualizar o ${NOME_APP} instalado para a v${app.getVersion()}?`
            : `Instalar o ${NOME_APP} neste computador?`,
        detail: 'A instalação copia o programa para sua pasta de usuário, cria atalhos na Área de Trabalho e no Menu Iniciar ' +
                'e adiciona o app em "Aplicativos instalados" do Windows.\n\n' +
                'Seus dados (banco de dados local) ficam salvos em:\n' + DADOS + '\n\n' +
                'Não precisa de internet nem de permissão de administrador.',
        buttons: [jaInstalado ? 'Atualizar instalação' : 'Instalar (recomendado)', 'Usar sem instalar (portátil)', 'Cancelar'],
        defaultId: 0,
        cancelId: 2,
        noLink: true,
    });

    if (resp.response === 2) {
        app.exit(0);
        return true;
    }
    if (resp.response === 1) {
        salvarPreferencias({ ...prefs, portatil: true });
        return false;
    }

    const telaInstalando = new BrowserWindow({
        width: 420, height: 300, frame: false, resizable: false,
        backgroundColor: '#0f172a', icon: ICONE, show: true,
    });
    telaInstalando.loadFile(path.join(__dirname, 'carregando.html'));
    telaInstalando.webContents.once('did-finish-load', () => {
        telaInstalando.webContents.executeJavaScript(
            "document.querySelector('p').textContent = 'Instalando no computador, aguarde...'"
        ).catch(() => {});
    });

    try {
        fs.mkdirSync(PASTA_INSTALACAO, { recursive: true });
        // Remove apenas os arquivos do programa antigo (dados do usuário ficam em %APPDATA%)
        fs.rmSync(path.join(PASTA_INSTALACAO, 'resources'), { recursive: true, force: true });
        await fs.promises.cp(pastaAtual, PASTA_INSTALACAO, { recursive: true, force: true });

        const exeInstalado = path.join(PASTA_INSTALACAO, path.basename(exeAtual));
        criarAtalhos(exeInstalado);
        await registrarDesinstalador(exeInstalado);
        salvarPreferencias({ ...prefs, portatil: false });

        telaInstalando.destroy();
        await dialog.showMessageBox({
            type: 'info',
            title: NOME_APP,
            message: 'Instalação concluída!',
            detail: 'Atalhos criados na Área de Trabalho e no Menu Iniciar.\nO GS Group Offline será aberto agora. ' +
                    'Você já pode apagar o arquivo .zip baixado.',
            buttons: ['Abrir agora'],
        });

        app.releaseSingleInstanceLock();
        spawn(exeInstalado, [], { detached: true, stdio: 'ignore', cwd: PASTA_INSTALACAO }).unref();
        app.exit(0);
        return true;
    } catch (err) {
        telaInstalando.destroy();
        dialog.showErrorBox(
            NOME_APP,
            'Não foi possível instalar: ' + err.message +
            '\n\nSe o GS Group Offline já estiver aberto (ícone perto do relógio), clique em "Sair" nele e tente novamente.'
        );
        return false;
    }
}

async function desinstalar() {
    const resp = await dialog.showMessageBox({
        type: 'warning',
        title: `Desinstalar ${NOME_APP}`,
        message: `Deseja remover o ${NOME_APP} deste computador?`,
        detail: 'Os atalhos e os arquivos do programa serão removidos.',
        checkboxLabel: 'Apagar também meus dados (anotações, lembretes e banco de dados local)',
        checkboxChecked: false,
        buttons: ['Desinstalar', 'Cancelar'],
        defaultId: 1,
        cancelId: 1,
        noLink: true,
    });
    if (resp.response !== 0) return app.exit(0);

    encerrarServidor();
    for (const lnk of caminhosAtalhos()) fs.rmSync(lnk, { force: true });
    await executar('reg', ['delete', CHAVE_REGISTRO, '/f']);

    const alvos = [`"${PASTA_INSTALACAO}"`];
    if (resp.checkboxChecked) alvos.push(`"${DADOS}"`);
    // Remove a pasta depois que este processo encerrar
    const comando = `ping 127.0.0.1 -n 3 > nul & ${alvos.map((a) => `rmdir /s /q ${a}`).join(' & ')}`;
    spawn('cmd.exe', ['/c', comando], {
        detached: true, stdio: 'ignore', windowsHide: true, cwd: process.env.TEMP || 'C:\\',
    }).unref();

    await dialog.showMessageBox({
        type: 'info',
        title: NOME_APP,
        message: 'GS Group Offline desinstalado.',
        detail: resp.checkboxChecked ? 'Programa e dados removidos.' : `Seus dados foram mantidos em:\n${DADOS}`,
        buttons: ['OK'],
    });
    app.exit(0);
}

// ===== Servidor local (PHP portátil + SQLite) =====

function copiarPasta(origem, destino, ignorar) {
    fs.mkdirSync(destino, { recursive: true });
    for (const item of fs.readdirSync(origem, { withFileTypes: true })) {
        if (ignorar.includes(item.name)) continue;
        const o = path.join(origem, item.name);
        const d = path.join(destino, item.name);
        if (item.isDirectory()) copiarPasta(o, d, []);
        else fs.copyFileSync(o, d);
    }
}

function prepararArquivos() {
    fs.mkdirSync(PASTA_DB, { recursive: true });
    fs.mkdirSync(path.join(DADOS, 'sessoes'), { recursive: true });
    fs.mkdirSync(path.join(DADOS, 'tmp'), { recursive: true });

    // Atualiza o código do app sem tocar no banco nem nas imagens enviadas
    const marcaOrig = path.join(WWW_ORIG, '.build');
    const marcaDest = path.join(PASTA_WWW, '.build');
    const buildOrig = fs.existsSync(marcaOrig) ? fs.readFileSync(marcaOrig, 'utf8') : String(Date.now());
    const buildDest = fs.existsSync(marcaDest) ? fs.readFileSync(marcaDest, 'utf8') : '';
    if (buildOrig !== buildDest || !fs.existsSync(path.join(PASTA_WWW, 'index.php'))) {
        copiarPasta(WWW_ORIG, PASTA_WWW, ['banco.sqlite', 'uploads', '.build']);
        fs.writeFileSync(marcaDest, buildOrig);
    }
    fs.mkdirSync(path.join(PASTA_WWW, 'uploads'), { recursive: true });

    // Gera o php.ini com caminhos absolutos desta máquina
    const barra = (p) => p.replace(/\\/g, '/');
    fs.writeFileSync(PHP_INI, [
        '[PHP]',
        `extension_dir = "${barra(PHP_EXT)}"`,
        'extension=pdo_sqlite',
        'extension=sqlite3',
        'extension=mbstring',
        'extension=fileinfo',
        'extension=openssl',
        'date.timezone = America/Sao_Paulo',
        'default_charset = "UTF-8"',
        'memory_limit = 256M',
        'upload_max_filesize = 8M',
        'post_max_size = 10M',
        'max_execution_time = 60',
        'display_errors = Off',
        'log_errors = On',
        `error_log = "${barra(path.join(DADOS, 'php-erros.log'))}"`,
        `session.save_path = "${barra(path.join(DADOS, 'sessoes'))}"`,
        'session.gc_maxlifetime = 2592000',
        `upload_tmp_dir = "${barra(path.join(DADOS, 'tmp'))}"`,
        `sys_temp_dir = "${barra(path.join(DADOS, 'tmp'))}"`,
        '',
    ].join('\r\n'));
}

function portaLivre(p) {
    return new Promise((resolve) => {
        const srv = net.createServer();
        srv.once('error', () => resolve(false));
        srv.once('listening', () => srv.close(() => resolve(true)));
        srv.listen(p, '127.0.0.1');
    });
}

function servidorOnline() {
    return new Promise((resolve) => {
        const req = http.get(baseUrl() + '/index.php', (res) => { res.resume(); resolve(true); });
        req.on('error', () => resolve(false));
        req.setTimeout(2000, () => { req.destroy(); resolve(false); });
    });
}

async function iniciarServidor() {
    prepararArquivos();

    for (let p = 8765; p < 8800; p++) {
        if (await portaLivre(p)) { porta = p; break; }
    }

    let saiuCom = null;
    const log = fs.createWriteStream(LOG_PHP, { flags: 'w' });
    servidorPhp = spawn(PHP_EXE, ['-c', PHP_INI, '-S', `127.0.0.1:${porta}`, '-t', PASTA_WWW], {
        cwd: PASTA_WWW,
        windowsHide: true,
        stdio: ['ignore', 'pipe', 'pipe'],
        env: { ...process.env, GS_OFFLINE: '1', GS_DB_PATH: BANCO },
    });
    servidorPhp.stdout.pipe(log);
    servidorPhp.stderr.pipe(log);
    servidorPhp.on('error', (e) => { saiuCom = e.message; });
    servidorPhp.on('exit', (code) => { saiuCom = code; servidorPhp = null; });

    for (let i = 0; i < 40; i++) {
        await new Promise((r) => setTimeout(r, 250));
        if (saiuCom !== null) break;
        if (await servidorOnline()) return { ok: true };
    }
    return { ok: false, codigo: saiuCom };
}

function encerrarServidor() {
    if (servidorPhp) {
        try { servidorPhp.kill(); } catch (_) {}
        servidorPhp = null;
    }
}

// ===== Backup e restauração do banco local =====

async function fazerBackup() {
    const hoje = new Date().toISOString().slice(0, 10);
    const r = await dialog.showSaveDialog(janela, {
        title: 'Salvar backup do banco de dados',
        defaultPath: path.join(app.getPath('documents'), `GS-Group-backup-${hoje}.sqlite`),
        filters: [{ name: 'Banco SQLite', extensions: ['sqlite'] }],
    });
    if (r.canceled || !r.filePath) return;
    try {
        fs.copyFileSync(BANCO, r.filePath);
        notificar('Backup concluído', 'Banco de dados salvo em ' + r.filePath);
    } catch (e) {
        dialog.showErrorBox(NOME_APP, 'Falha ao salvar o backup: ' + e.message);
    }
}

async function restaurarBackup() {
    const r = await dialog.showOpenDialog(janela, {
        title: 'Restaurar backup do banco de dados',
        properties: ['openFile'],
        filters: [{ name: 'Banco SQLite', extensions: ['sqlite', 'db'] }],
    });
    if (r.canceled || !r.filePaths[0]) return;

    const conf = await dialog.showMessageBox(janela, {
        type: 'warning',
        title: 'Restaurar backup',
        message: 'Substituir os dados atuais pelo backup selecionado?',
        detail: 'Uma cópia de segurança dos dados atuais será guardada automaticamente na pasta de dados.',
        buttons: ['Restaurar', 'Cancelar'],
        defaultId: 1,
        cancelId: 1,
    });
    if (conf.response !== 0) return;

    encerrarServidor();
    await new Promise((res) => setTimeout(res, 600));
    try {
        if (fs.existsSync(BANCO)) fs.copyFileSync(BANCO, BANCO + '.antes-da-restauracao');
        fs.copyFileSync(r.filePaths[0], BANCO);
    } catch (e) {
        dialog.showErrorBox(NOME_APP, 'Falha ao restaurar: ' + e.message);
    }
    await conectarApp();
    setInterval(() => verificarAtualizacao(true), 15 * 60 * 1000);
}

// ===== Exportar PDF nativo (sem depender da janela de impressão) =====

async function exportarPdf(url) {
    const oculta = new BrowserWindow({ show: false, webPreferences: { contextIsolation: true } });
    try {
        await oculta.loadURL(url + (url.includes('?') ? '&' : '?') + 'sem_impressao=1');
        const titulo = (oculta.webContents.getTitle() || 'anotacao').replace(/ · GS Group$/, '').replace(/[\\/:*?"<>|]+/g, '-');
        const pdf = await oculta.webContents.printToPDF({ pageSize: 'A4', printBackground: true });
        const r = await dialog.showSaveDialog(janela, {
            title: 'Salvar anotação em PDF',
            defaultPath: path.join(app.getPath('documents'), `${titulo}.pdf`),
            filters: [{ name: 'PDF', extensions: ['pdf'] }],
        });
        if (!r.canceled && r.filePath) {
            fs.writeFileSync(r.filePath, pdf);
            shell.showItemInFolder(r.filePath);
        }
    } catch (e) {
        dialog.showErrorBox(NOME_APP, 'Não foi possível gerar o PDF: ' + e.message);
    } finally {
        oculta.destroy();
    }
}

// ===== Atualização automática e manual (Offline -> busca servidor quando disponível) =====

function urlServidorUpdate() {
    const p = lerPreferencias();
    return (p.updateUrl && /^https?:\/\//i.test(p.updateUrl))
        ? p.updateUrl.replace(/\/+$/, '')
        : URL_UPDATE_PADRAO;
}

function clienteHttpUpdate(url) {
    return url.startsWith('https://') ? https : http;
}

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

function buscarJsonUpdate(rota) {
    const base = urlServidorUpdate();
    return new Promise((resolve, reject) => {
        const req = clienteHttpUpdate(base).get(base + rota, (res) => {
            let body = '';
            res.on('data', (c) => body += c);
            res.on('end', () => {
                try { resolve(JSON.parse(body)); } catch (e) { reject(e); }
            });
        });
        req.on('error', reject);
        req.setTimeout(3500, () => { req.destroy(); reject(new Error('timeout')); });
    });
}

function aplicarAtualizacaoAutomatica(zipLocal) {
    const pastaDestino = path.dirname(process.execPath);
    const nomeExe = path.basename(process.execPath);
    const tmpBase = path.dirname(zipLocal);
    const pastaExt = path.join(tmpBase, 'extraido');
    const psScript = path.join(tmpBase, 'atualizar.ps1');

    const escPs = (s) => String(s).replace(/'/g, "''");
    const procName = path.basename(nomeExe, path.extname(nomeExe));
    const script = [
        `$ErrorActionPreference = 'SilentlyContinue'`,
        `Wait-Process -Id ${process.pid} -Timeout 20`,
        `for ($i = 0; $i -lt 15; $i++) {`,
        `  $ativos = Get-Process -Name '${escPs(procName)}' | Where-Object { $_.Path -eq '${escPs(path.join(pastaDestino, nomeExe))}' }`,
        `  if (-not $ativos) { break }`,
        `  Start-Sleep -Milliseconds 400`,
        `}`,
        `Start-Sleep -Milliseconds 600`,
        `Expand-Archive -LiteralPath '${escPs(zipLocal)}' -DestinationPath '${escPs(pastaExt)}' -Force`,
        `$exeEncontrado = Get-ChildItem -LiteralPath '${escPs(pastaExt)}' -Filter '${escPs(nomeExe)}' -Recurse | Select-Object -First 1`,
        `if ($exeEncontrado) {`,
        `  $origem = $exeEncontrado.DirectoryName`,
        `  $resApp = Join-Path '${escPs(pastaDestino)}' 'resources\\app'`,
        `  if (Test-Path -LiteralPath $resApp) { Remove-Item -LiteralPath $resApp -Recurse -Force }`,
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
    if (janela && !janela.isDestroyed()) {
        if (janela.isMinimized()) janela.restore();
        janela.show();
        janela.focus();
        janela.setProgressBar(0.02);
    }
    emitirUpdate({ status: 'baixando', progresso: 0, novaVersao: dados.versao, notas: dados.notas || '', erro: '' });

    const base = urlServidorUpdate();
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gs-offline-upd-'));
    const destino = path.join(tmpDir, `GS-Group-Offline-v${dados.versao}-Windows-x64.zip`);
    const arquivo = fs.createWriteStream(destino);

    notificar(`${NOME_APP} v${dados.versao}`, 'Baixando atualização automática...');

    clienteHttpUpdate(base).get(base + dados.download_url, (res) => {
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
                if (janela && !janela.isDestroyed()) janela.setProgressBar(-1);
                if (app.isPackaged && process.platform === 'win32') {
                    global.__zipProntoOffline = destino;
                    emitirUpdate({ status: 'pronto', progresso: 100, erro: '' });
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
        emitirUpdate({ status: 'erro', erro: 'Sem conexão com o servidor.' });
    });
}

async function verificarAtualizacao(silencioso = true) {
    if (baixandoUpdate) return estadoUpdate;
    if (!silencioso) emitirUpdate({ status: 'verificando', erro: '' });
    try {
        const dados = await buscarJsonUpdate('/api_versao.php?tipo=offline');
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
                notificar(
                    `Atualização disponível · v${dados.versao}`,
                    'Clique no botão "Atualizar" no topo do GS Group Offline para atualizar automaticamente.'
                );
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
            erro: silencioso ? '' : 'Sem conexão com o servidor.',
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

ipcMain.handle('update:reiniciar', () => {
    const alvo = global.__zipProntoOffline;
    if (!alvo || !fs.existsSync(alvo)) {
        emitirUpdate({ status: 'erro', erro: 'Pacote de atualização não encontrado. Baixe novamente.' });
        return false;
    }
    global.__zipProntoOffline = null;
    emitirUpdate({ status: 'instalando', progresso: 100, erro: '' });
    setTimeout(() => aplicarAtualizacaoAutomatica(alvo), 250);
    return true;
});

ipcMain.handle('notif:mostrar', (_ev, dados) => {
    if (!Notification.isSupported() || !dados) return false;
    try {
        const n = new Notification({
            title: String(dados.titulo || NOME_APP),
            body: String(dados.corpo || ''),
            icon: ICONE,
            silent: false,
        });
        n.on('click', () => {
            const rota = dados.url ? String(dados.url) : '';
            abrirRota(rota ? (rota.startsWith('/') ? rota : '/' + rota) : '');
        });
        n.show();
        return true;
    } catch (_) {
        return false;
    }
});

// ===== Janela, bandeja e ciclo de vida =====

function abrirRota(rota) {
    if (!janela) return;
    janela.show();
    janela.focus();
    if (rota) janela.loadURL(baseUrl() + rota);
}

function criarBandeja() {
    bandeja = new Tray(ICONE);
    bandeja.setToolTip(`${NOME_APP} v${app.getVersion()} · funciona sem internet`);
    bandeja.setContextMenu(Menu.buildFromTemplate([
        { label: `Abrir ${NOME_APP}`, click: () => abrirRota() },
        { type: 'separator' },
        { label: '🏠 Home',      click: () => abrirRota('/painel.php') },
        { label: '🗒️ Anotações', click: () => abrirRota('/anotacoes.php') },
        { label: '⏰ Lembretes', click: () => abrirRota('/lembretes.php') },
        { label: '📁 Projetos',  click: () => abrirRota('/projetos.php') },
        { type: 'separator' },
        { label: '💾 Fazer backup do banco de dados...', click: () => fazerBackup() },
        { label: '♻️ Restaurar backup...',               click: () => restaurarBackup() },
        { label: '📂 Abrir pasta de dados',              click: () => shell.openPath(DADOS) },
        { type: 'separator' },
        { label: `🔄 Verificar atualizações (v${app.getVersion()})`, click: () => verificarAtualizacao(false) },
        { label: 'Sair', click: () => { saindo = true; app.quit(); } },
    ]));
    bandeja.on('double-click', () => abrirRota());
}

async function conectarApp() {
    if (!janela) return;
    await janela.loadFile(path.join(__dirname, 'carregando.html'));
    encerrarServidor();
    const r = await iniciarServidor();
    if (r.ok) {
        janela.loadURL(baseUrl());
        setTimeout(() => verificarAtualizacao(true), 5000);
        return;
    }

    // 0xC0000135 = DLL ausente (normalmente o Visual C++ Redistributable)
    const faltaVc = r.codigo === 3221225781 || r.codigo === -1073741515;
    const resp = await dialog.showMessageBox(janela, {
        type: 'error',
        title: `${NOME_APP} — Erro ao iniciar`,
        message: faltaVc
            ? 'Falta um componente do Windows (Microsoft Visual C++ 2015-2022).'
            : 'Não foi possível iniciar o banco de dados local.',
        detail: faltaVc
            ? 'Instale o "Microsoft Visual C++ Redistributable (x64)" pelo botão abaixo e abra o GS Group Offline novamente.'
            : `Código: ${r.codigo}. Detalhes em:\n${LOG_PHP}`,
        buttons: faltaVc ? ['Baixar componente', 'Tentar novamente', 'Sair'] : ['Abrir log', 'Tentar novamente', 'Sair'],
        defaultId: 1,
    });
    if (resp.response === 0) {
        if (faltaVc) shell.openExternal('https://aka.ms/vs/17/release/vc_redist.x64.exe');
        else shell.openPath(LOG_PHP);
        saindo = true;
        app.quit();
    } else if (resp.response === 1) {
        conectarApp();
    } else {
        saindo = true;
        app.quit();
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
        title: NOME_APP,
        icon: ICONE,
        backgroundColor: '#0b1120',
        frame: false,
        autoHideMenuBar: true,
        webPreferences: {
            contextIsolation: true,
            nodeIntegration: false,
            preload: path.join(__dirname, 'preload.js'),
        },
    });

    janela.webContents.setWindowOpenHandler(({ url }) => {
        if (url.startsWith(baseUrl())) {
            if (url.includes('exportar_nota.php') && /formato=pdf/.test(url)) {
                exportarPdf(url);
                return { action: 'deny' };
            }
            return { action: 'allow' };
        }
        shell.openExternal(url);
        return { action: 'deny' };
    });

    janela.on('close', (e) => {
        if (!saindo) {
            e.preventDefault();
            janela.hide();
            if (!avisouBandeja) {
                avisouBandeja = true;
                notificar(`${NOME_APP} continua em segundo plano`,
                    'Seus lembretes continuarão notificando. Use o ícone perto do relógio para reabrir ou sair.');
            }
        }
    });

    await conectarApp();
    setInterval(() => verificarAtualizacao(true), 15 * 60 * 1000);
}

app.on('second-instance', () => abrirRota());

app.whenReady().then(async () => {
    if (desinstalando) {
        await desinstalar();
        return;
    }
    if (await oferecerInstalacao()) return;
    criarBandeja();
    await criarJanela();
});

app.on('window-all-closed', () => {
    // Mantém rodando na bandeja
});

app.on('before-quit', () => {
    saindo = true;
    encerrarServidor();
});

ipcMain.handle('janela:minimizar', (ev) => {
    const w = BrowserWindow.fromWebContents(ev.sender);
    if (w && !w.isDestroyed()) w.minimize();
});

ipcMain.handle('janela:maximizar', (ev) => {
    const w = BrowserWindow.fromWebContents(ev.sender);
    if (!w || w.isDestroyed()) return false;
    if (w.isMaximized()) w.unmaximize();
    else w.maximize();
    return w.isMaximized();
});

ipcMain.handle('janela:fechar', (ev) => {
    const w = BrowserWindow.fromWebContents(ev.sender);
    if (w && !w.isDestroyed()) w.close();
});

ipcMain.handle('janela:maximizada', (ev) => {
    const w = BrowserWindow.fromWebContents(ev.sender);
    return !!(w && !w.isDestroyed() && w.isMaximized());
});

// ===== Backup automático mensal na pasta de usuário (~/GS Group Backups) =====
const PASTA_BACKUPS = path.join(os.homedir(), 'GS Group Backups');

ipcMain.handle('backup:pasta', () => PASTA_BACKUPS);

ipcMain.handle('backup:existe', (_ev, mes) => {
    if (typeof mes !== 'string' || !/^\d{4}-\d{2}$/.test(mes)) return false;
    return fs.existsSync(path.join(PASTA_BACKUPS, `contabil-${mes}.json`));
});

ipcMain.handle('backup:salvar', (_ev, dados) => {
    try {
        const mes = dados && typeof dados.mes === 'string' ? dados.mes : '';
        if (!/^\d{4}-\d{2}$/.test(mes)) return { ok: false, erro: 'Mês inválido' };
        fs.mkdirSync(PASTA_BACKUPS, { recursive: true });
        if (dados.json) {
            fs.writeFileSync(path.join(PASTA_BACKUPS, `contabil-${mes}.json`), String(dados.json), 'utf8');
        }
        if (dados.txt) {
            fs.writeFileSync(path.join(PASTA_BACKUPS, `contabil-${mes}.txt`), String(dados.txt), 'utf8');
        }
        if (fs.existsSync(BANCO)) {
            fs.copyFileSync(BANCO, path.join(PASTA_BACKUPS, `banco-${mes}.sqlite`));
        }
        return { ok: true, pasta: PASTA_BACKUPS };
    } catch (e) {
        return { ok: false, erro: e.message };
    }
});
