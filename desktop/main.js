const { app, BrowserWindow, Tray, Menu, Notification, shell, session, dialog, ipcMain } = require('electron');
const { spawn } = require('child_process');
const http = require('http');
const https = require('https');
const os = require('os');
const fs = require('fs');
const path = require('path');

const PORTA_LOCAL_PADRAO = 8000;
const NOME_APP           = 'GS Group';
const APP_ID             = 'GS Group';
const ICONE              = path.join(__dirname, 'icon.png');
const PASTA_INSTALACAO   = path.join(process.env.LOCALAPPDATA || app.getPath('userData'), 'Programs', NOME_APP);
const CHAVE_REGISTRO     = 'HKCU\\Software\\Microsoft\\Windows\\CurrentVersion\\Uninstall\\GSGroup';
const desinstalando      = process.argv.includes('--desinstalar');

let janela = null;
let janelaConfig = null;
let bandeja = null;
let servidorPhp = null;
let saindo = false;
let avisouBandeja = false;
let versaoAvisada = null;
let baixandoUpdate = false;
let zipProntoParaInstalar = null;
let estadoUpdate = {
    status: 'ocioso', // ocioso | verificando | disponivel | baixando | pronto | instalando | atualizado | erro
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
if (!desinstalando && !app.requestSingleInstanceLock()) {
    app.quit();
    process.exit(0);
}

app.setAppUserModelId(APP_ID);

// ===== Instalação / Desinstalação nativa no Windows =====

function mesmoCaminho(a, b) {
    return path.resolve(a).toLowerCase() === path.resolve(b).toLowerCase();
}

function executarCmd(cmd, args) {
    return new Promise((resolve) => {
        const p = spawn(cmd, args, { windowsHide: true, stdio: 'ignore' });
        p.on('error', () => resolve(false));
        p.on('exit', (code) => resolve(code === 0));
    });
}

function caminhosAtalhos() {
    return [
        path.join(app.getPath('desktop'), `${NOME_APP}.lnk`),
        path.join(app.getPath('appData'), 'Microsoft', 'Windows', 'Start Menu', 'Programs', `${NOME_APP}.lnk`),
    ];
}

function criarAtalhos(exe) {
    const iconeIco = path.join(path.dirname(exe), 'resources', 'app', 'icon.ico');
    const icone = fs.existsSync(iconeIco) ? iconeIco : exe;
    for (const lnk of caminhosAtalhos()) {
        try {
            fs.mkdirSync(path.dirname(lnk), { recursive: true });
            shell.writeShortcutLink(lnk, 'create', {
                target: exe,
                cwd: path.dirname(exe),
                description: 'GS Group — Anotações, lembretes, projetos e amigos',
                icon: icone,
                iconIndex: 0,
                appUserModelId: APP_ID,
            });
        } catch (_) {}
    }
}

async function registrarDesinstalador(exe) {
    const iconeIco = path.join(path.dirname(exe), 'resources', 'app', 'icon.ico');
    const valores = [
        ['DisplayName', 'REG_SZ', NOME_APP],
        ['DisplayVersion', 'REG_SZ', app.getVersion()],
        ['Publisher', 'REG_SZ', 'GS Group'],
        ['DisplayIcon', 'REG_SZ', fs.existsSync(iconeIco) ? iconeIco : exe],
        ['InstallLocation', 'REG_SZ', path.dirname(exe)],
        ['UninstallString', 'REG_SZ', `"${exe}" --desinstalar`],
        ['NoModify', 'REG_DWORD', '1'],
        ['NoRepair', 'REG_DWORD', '1'],
    ];
    for (const [nome, tipo, valor] of valores) {
        await executarCmd('reg', ['add', CHAVE_REGISTRO, '/v', nome, '/t', tipo, '/d', valor, '/f']);
    }
}

async function oferecerInstalacao() {
    if (!app.isPackaged || process.platform !== 'win32') return false;
    const exeAtual = process.execPath;
    const pastaAtual = path.dirname(exeAtual);
    if (mesmoCaminho(pastaAtual, PASTA_INSTALACAO)) return false;

    const prefsPath = path.join(app.getPath('userData'), 'instalacao.json');
    try {
        const prefs = JSON.parse(fs.readFileSync(prefsPath, 'utf8'));
        if (prefs.portatil) return false;
    } catch (_) {}

    const jaInstalado = fs.existsSync(path.join(PASTA_INSTALACAO, path.basename(exeAtual)));
    const resp = await dialog.showMessageBox({
        type: 'question',
        title: `Instalar ${NOME_APP}`,
        message: jaInstalado
            ? `Atualizar o ${NOME_APP} instalado para a v${app.getVersion()}?`
            : `Instalar o ${NOME_APP} neste computador?`,
        detail: 'O aplicativo será instalado em sua pasta de usuário, com atalhos na Área de Trabalho e no Menu Iniciar, além de aparecer em "Aplicativos instalados" do Windows.\n\nNão precisa de permissão de administrador.',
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
        fs.mkdirSync(path.dirname(prefsPath), { recursive: true });
        fs.writeFileSync(prefsPath, JSON.stringify({ portatil: true }, null, 2));
        return false;
    }

    try {
        fs.mkdirSync(PASTA_INSTALACAO, { recursive: true });
        fs.rmSync(path.join(PASTA_INSTALACAO, 'resources'), { recursive: true, force: true });
        await fs.promises.cp(pastaAtual, PASTA_INSTALACAO, { recursive: true, force: true });

        const exeInstalado = path.join(PASTA_INSTALACAO, path.basename(exeAtual));
        criarAtalhos(exeInstalado);
        await registrarDesinstalador(exeInstalado);
        fs.mkdirSync(path.dirname(prefsPath), { recursive: true });
        fs.writeFileSync(prefsPath, JSON.stringify({ portatil: false }, null, 2));

        await dialog.showMessageBox({
            type: 'info',
            title: NOME_APP,
            message: 'Instalação concluída!',
            detail: 'Atalhos criados na Área de Trabalho e no Menu Iniciar.\nO GS Group será aberto agora.',
            buttons: ['Abrir agora'],
        });

        app.releaseSingleInstanceLock();
        spawn(exeInstalado, [], { detached: true, stdio: 'ignore', cwd: PASTA_INSTALACAO }).unref();
        app.exit(0);
        return true;
    } catch (err) {
        dialog.showErrorBox(
            NOME_APP,
            'Não foi possível instalar: ' + err.message +
            '\n\nSe o GS Group já estiver aberto (ícone perto do relógio), clique em "Sair do GS Group" nele e tente novamente.'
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
        checkboxLabel: 'Apagar também as configurações salvas (servidor configurado)',
        checkboxChecked: false,
        buttons: ['Desinstalar', 'Cancelar'],
        defaultId: 1,
        cancelId: 1,
        noLink: true,
    });
    if (resp.response !== 0) return app.exit(0);

    encerrarServidor();
    for (const lnk of caminhosAtalhos()) fs.rmSync(lnk, { force: true });
    await executarCmd('reg', ['delete', CHAVE_REGISTRO, '/f']);

    const alvos = [`"${PASTA_INSTALACAO}"`];
    if (resp.checkboxChecked) alvos.push(`"${app.getPath('userData')}"`);
    const comando = `ping 127.0.0.1 -n 3 > nul & ${alvos.map((a) => `rmdir /s /q ${a}`).join(' & ')}`;
    spawn('cmd.exe', ['/c', comando], {
        detached: true, stdio: 'ignore', windowsHide: true, cwd: process.env.TEMP || 'C:\\',
    }).unref();

    await dialog.showMessageBox({
        type: 'info',
        title: NOME_APP,
        message: `${NOME_APP} desinstalado.`,
        detail: 'Programa removido deste computador.',
        buttons: ['OK'],
    });
    app.exit(0);
}

// ===== Configuração do servidor (Localhost ou Servidor Dedicado) =====

function normalizarPorta(p) {
    const n = parseInt(p, 10);
    return (Number.isInteger(n) && n >= 1024 && n <= 65535) ? n : PORTA_LOCAL_PADRAO;
}

function normalizarUrl(u) {
    return String(u || '').trim().replace(/\/+$/, '');
}

function caminhoConfig() {
    return path.join(app.getPath('userData'), 'servidor.json');
}

function lerConfig() {
    try {
        const d = JSON.parse(fs.readFileSync(caminhoConfig(), 'utf8'));
        return {
            modo: d.modo === 'remoto' ? 'remoto' : 'local',
            urlRemota: normalizarUrl(d.urlRemota),
            portaLocal: normalizarPorta(d.portaLocal),
            perguntarAoIniciar: Boolean(d.perguntarAoIniciar),
            configurado: d.configurado !== false,
        };
    } catch {
        return {
            modo: 'local',
            urlRemota: '',
            portaLocal: PORTA_LOCAL_PADRAO,
            perguntarAoIniciar: false,
            configurado: false,
        };
    }
}

function salvarConfig(cfg) {
    const limpo = {
        modo: cfg.modo === 'remoto' ? 'remoto' : 'local',
        urlRemota: normalizarUrl(cfg.urlRemota),
        portaLocal: normalizarPorta(cfg.portaLocal),
        perguntarAoIniciar: Boolean(cfg.perguntarAoIniciar),
        configurado: cfg.configurado !== false,
    };
    fs.mkdirSync(path.dirname(caminhoConfig()), { recursive: true });
    fs.writeFileSync(caminhoConfig(), JSON.stringify(limpo, null, 2));
    return limpo;
}

function urlParaConfig(cfg) {
    return (cfg.modo === 'remoto' && cfg.urlRemota)
        ? cfg.urlRemota
        : `http://127.0.0.1:${normalizarPorta(cfg.portaLocal)}`;
}

function urlAtual() {
    return urlParaConfig(lerConfig());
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

function testarServidor(baseUrl, timeoutMs = 3500) {
    return new Promise((resolve) => {
        try {
            const limpa = normalizarUrl(baseUrl);
            if (!/^https?:\/\/.+/i.test(limpa)) {
                resolve({ ok: false, url: limpa, erro: 'URL inválida. Use http:// ou https://' });
                return;
            }
            const req = clienteHttp(limpa).get(limpa + '/index.php', (res) => {
                res.resume();
                resolve({ ok: true, url: limpa, status: res.statusCode || 200 });
            });
            req.on('error', (err) => {
                resolve({ ok: false, url: limpa, erro: err && err.code ? err.code : 'Servidor inacessível' });
            });
            req.setTimeout(timeoutMs, () => {
                req.destroy();
                resolve({ ok: false, url: limpa, erro: 'Tempo limite esgotado (timeout)' });
            });
        } catch (err) {
            resolve({ ok: false, url: String(baseUrl || ''), erro: err && err.message ? err.message : 'Endereço inválido' });
        }
    });
}

async function servidorOnline(baseUrl) {
    const res = await testarServidor(baseUrl, 2500);
    return res.ok;
}

async function garantirServidor() {
    const cfg = lerConfig();
    const base = urlParaConfig(cfg);

    if (await servidorOnline(base)) return true;

    // Se estiver em modo servidor dedicado, não tenta iniciar WSL local
    if (cfg.modo === 'remoto') return false;

    const porta = normalizarPorta(cfg.portaLocal);
    encerrarServidor();

    // Sobe o PHP do WSL Ubuntu ouvindo em 0.0.0.0:<porta> (permite colegas na mesma rede conectarem)
    servidorPhp = spawn(
        'wsl.exe',
        ['-d', 'Ubuntu', '--', 'bash', '-lic', `cd ~/estudos-php/teste/login && exec php -S 0.0.0.0:${porta}`],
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
    const procName = path.basename(nomeExe, path.extname(nomeExe));
    const script = [
        `$ErrorActionPreference = 'Stop'`,
        `Add-Type -AssemblyName System.Windows.Forms`,
        `Add-Type -AssemblyName System.Drawing`,
        `Add-Type -AssemblyName System.IO.Compression.FileSystem`,
        `[System.Windows.Forms.Application]::EnableVisualStyles()`,
        `$form = New-Object System.Windows.Forms.Form`,
        `$form.Text = 'Atualizando GS Group'`,
        `$form.Size = [System.Drawing.Size]::new(440, 175)`,
        `$form.StartPosition = [System.Windows.Forms.FormStartPosition]::CenterScreen`,
        `$form.FormBorderStyle = [System.Windows.Forms.FormBorderStyle]::FixedDialog`,
        `$form.ControlBox = $false`,
        `$form.TopMost = $true`,
        `$form.BackColor = [System.Drawing.Color]::FromArgb(11, 17, 32)`,
        `$form.ForeColor = [System.Drawing.Color]::FromArgb(248, 250, 252)`,
        `$form.Font = New-Object System.Drawing.Font('Segoe UI', 9.5)`,
        `$lblTit = New-Object System.Windows.Forms.Label`,
        `$lblTit.Text = 'Atualizando GS Group...'`,
        `$lblTit.Font = New-Object System.Drawing.Font('Segoe UI', 12, [System.Drawing.FontStyle]::Bold)`,
        `$lblTit.AutoSize = $true`,
        `$lblTit.Location = [System.Drawing.Point]::new(22, 18)`,
        `$form.Controls.Add($lblTit)`,
        `$lblSt = New-Object System.Windows.Forms.Label`,
        `$lblSt.Text = 'Aguardando encerramento do aplicativo...'`,
        `$lblSt.ForeColor = [System.Drawing.Color]::FromArgb(148, 163, 184)`,
        `$lblSt.Location = [System.Drawing.Point]::new(22, 50)`,
        `$lblSt.Size = [System.Drawing.Size]::new(330, 22)`,
        `$form.Controls.Add($lblSt)`,
        `$lblPct = New-Object System.Windows.Forms.Label`,
        `$lblPct.Text = '10%'`,
        `$lblPct.ForeColor = [System.Drawing.Color]::FromArgb(6, 182, 212)`,
        `$lblPct.Font = New-Object System.Drawing.Font('Segoe UI', 9.5, [System.Drawing.FontStyle]::Bold)`,
        `$lblPct.TextAlign = [System.Drawing.ContentAlignment]::TopRight`,
        `$lblPct.Location = [System.Drawing.Point]::new(354, 50)`,
        `$lblPct.Size = [System.Drawing.Size]::new(56, 22)`,
        `$form.Controls.Add($lblPct)`,
        `$script:pct = 10`,
        `$prog = New-Object System.Windows.Forms.Panel`,
        `$prog.Location = [System.Drawing.Point]::new(22, 82)`,
        `$prog.Size = [System.Drawing.Size]::new(388, 16)`,
        `$prog.BackColor = [System.Drawing.Color]::FromArgb(30, 41, 59)`,
        `$prog.Add_Paint({ param($s,$e) $w = [int]([math]::Round(($s.Width * $script:pct)/100.0)); if ($w -gt 0) { $br = New-Object System.Drawing.SolidBrush([System.Drawing.Color]::FromArgb(79, 70, 229)); $e.Graphics.FillRectangle($br, 0, 0, $w, $s.Height); $br.Dispose() } })`,
        `$form.Controls.Add($prog)`,
        `function Set-Step($p, $txt) { $script:pct = $p; $lblPct.Text = "$p%"; $lblSt.Text = $txt; $prog.Invalidate(); [System.Windows.Forms.Application]::DoEvents() }`,
        `$form.Show()`,
        `[System.Windows.Forms.Application]::DoEvents()`,
        `try {`,
        `  Wait-Process -Id ${process.pid} -Timeout 10 -ErrorAction SilentlyContinue`,
        `  $exeAlvo = '${escPs(path.join(pastaDestino, nomeExe))}'`,
        `  for ($i = 0; $i -lt 10; $i++) {`,
        `    $ativos = Get-Process -Name '${escPs(procName)}' -ErrorAction SilentlyContinue | Where-Object { try { $_.Path -eq $exeAlvo } catch { $true } }`,
        `    if (-not $ativos) { break }`,
        `    if ($i -ge 3) { $ativos | Stop-Process -Force -ErrorAction SilentlyContinue }`,
        `    Start-Sleep -Milliseconds 350`,
        `  }`,
        `  Start-Sleep -Milliseconds 450`,
        `  Set-Step 25 'Extraindo pacote de atualizacao...'`,
        `  New-Item -ItemType Directory -Path '${escPs(pastaExt)}' -Force | Out-Null`,
        `  $zip = [System.IO.Compression.ZipFile]::OpenRead('${escPs(zipLocal)}')`,
        `  try {`,
        `    $tot = [math]::Max(1, $zip.Entries.Count); $idx = 0`,
        `    foreach ($en in $zip.Entries) {`,
        `      $idx++; $rel = $en.FullName -replace '/', '\\'; $destF = Join-Path '${escPs(pastaExt)}' $rel`,
        `      if ($en.FullName.EndsWith('/') -or $en.FullName.EndsWith('\\')) { New-Item -ItemType Directory -Path $destF -Force | Out-Null }`,
        `      else { $d = Split-Path -Parent $destF; if ($d -and -not (Test-Path $d)) { New-Item -ItemType Directory -Path $d -Force | Out-Null }; [System.IO.Compression.ZipFileExtensions]::ExtractToFile($en, $destF, $true) }`,
        `      if (($idx % 10) -eq 0 -or $idx -eq $tot) { Set-Step (25 + [int](($idx/$tot)*50)) "Extraindo arquivos ($idx de $tot)..." }`,
        `    }`,
        `  } finally { $zip.Dispose() }`,
        `  Set-Step 80 'Localizando executavel da nova versao...'`,
        `  $exeEncontrado = Get-ChildItem -LiteralPath '${escPs(pastaExt)}' -Filter '${escPs(nomeExe)}' -Recurse | Select-Object -First 1`,
        `  if (-not $exeEncontrado) { throw 'Executavel nao encontrado dentro do pacote de atualizacao.' }`,
        `  $origem = $exeEncontrado.DirectoryName`,
        `  Set-Step 86 'Encerrando processos em segundo plano...'`,
        `  Get-Process -Name '${escPs(procName)}' -ErrorAction SilentlyContinue | Where-Object { try { $_.Path -eq $exeAlvo } catch { $true } } | Stop-Process -Force -ErrorAction SilentlyContinue`,
        `  Start-Sleep -Milliseconds 400`,
        `  Set-Step 90 'Substituindo arquivos antigos...'`,
        `  $resApp = Join-Path '${escPs(pastaDestino)}' 'resources\\app'`,
        `  if (Test-Path -LiteralPath $resApp) { Remove-Item -LiteralPath $resApp -Recurse -Force -ErrorAction SilentlyContinue }`,
        `  & robocopy.exe $origem '${escPs(pastaDestino)}' /E /IS /IT /R:8 /W:1 /NFL /NDL /NJH /NJS /NP | Out-Null`,
        `  if ($LASTEXITCODE -ge 8) { throw ('Falha ao copiar arquivos da atualizacao (robocopy codigo ' + $LASTEXITCODE + '). Feche todas as janelas do GS Group e tente novamente.') }`,
        `  Set-Step 100 'Atualizacao concluida! Reiniciando...'`,
        `  Start-Sleep -Milliseconds 500`,
        `  $form.Close()`,
        `  Start-Process -FilePath $exeAlvo -WorkingDirectory '${escPs(pastaDestino)}'`,
        `} catch {`,
        `  $form.Close()`,
        `  $nl = [Environment]::NewLine`,
        `  [System.Windows.Forms.MessageBox]::Show('Nao foi possivel aplicar a atualizacao automaticamente:' + $nl + $_.Exception.Message + $nl + $nl + 'Tente baixar o instalador em App Desktop.', 'Erro na atualizacao - GS Group', [System.Windows.Forms.MessageBoxButtons]::OK, [System.Windows.Forms.MessageBoxIcon]::Error) | Out-Null`,
        `  if (Test-Path -LiteralPath '${escPs(path.join(pastaDestino, nomeExe))}') { Start-Process -FilePath '${escPs(path.join(pastaDestino, nomeExe))}' -WorkingDirectory '${escPs(pastaDestino)}' }`,
        `} finally {`,
        `  Start-Sleep -Seconds 1`,
        `  Remove-Item -LiteralPath '${escPs(pastaExt)}' -Recurse -Force -ErrorAction SilentlyContinue`,
        `  Remove-Item -LiteralPath '${escPs(zipLocal)}' -Force -ErrorAction SilentlyContinue`,
        `  Remove-Item -LiteralPath '${escPs(tmpBase)}' -Recurse -Force -ErrorAction SilentlyContinue`,
        `}`,
    ].join('\r\n');

    fs.writeFileSync(psScript, '\uFEFF' + script, 'utf8');
    spawn('powershell.exe', ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', psScript], {
        detached: true,
        stdio: 'ignore',
        windowsHide: true,
    }).unref();

    saindo = true;
    if (tray) { try { tray.destroy(); } catch (_) {} tray = null; }
    encerrarServidor();
    app.exit(0);
}

function baixarAtualizacao(dados) {
    if (baixandoUpdate || !dados) return;
    baixandoUpdate = true;

    // Mantém a janela visível e em foco durante a atualização (nunca minimiza)
    if (janela && !janela.isDestroyed()) {
        if (janela.isMinimized()) janela.restore();
        janela.show();
        janela.focus();
        janela.setProgressBar(0.02);
    }

    emitirUpdate({ status: 'baixando', progresso: 0, novaVersao: dados.versao, notas: dados.notas || '', erro: '' });

    const base = urlAtual();
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gs-group-upd-'));
    const destino = path.join(tmpDir, `GS-Group-v${dados.versao}-Windows-x64.zip`);

    function falharDownload(msg) {
        try { fs.rmSync(tmpDir, { recursive: true, force: true }); } catch (_) {}
        baixandoUpdate = false;
        if (janela && !janela.isDestroyed()) janela.setProgressBar(-1);
        emitirUpdate({ status: 'erro', progresso: 0, erro: msg });
    }

    function iniciarRequisicao(urlAlvo, redirectsRestantes) {
        const req = clienteHttp(urlAlvo).get(urlAlvo, (res) => {
            if ([301, 302, 303, 307, 308].includes(res.statusCode) && res.headers.location && redirectsRestantes > 0) {
                res.resume();
                const proxUrl = res.headers.location.startsWith('http')
                    ? res.headers.location
                    : (base + (res.headers.location.startsWith('/') ? '' : '/') + res.headers.location);
                iniciarRequisicao(proxUrl, redirectsRestantes - 1);
                return;
            }
            if (res.statusCode !== 200) {
                res.resume();
                falharDownload(`Falha ao baixar pacote (HTTP ${res.statusCode}). Verifique se o pacote está disponível no servidor.`);
                return;
            }

            const arquivo = fs.createWriteStream(destino);
            const total = parseInt(res.headers['content-length'] || '0', 10) || dados.tamanho_bytes || 0;
            let recebido = 0;
            let ultimoPct = -1;

            res.on('data', (chunk) => {
                recebido += chunk.length;
                if (total > 0) {
                    const pct = Math.min(99, Math.round((recebido / total) * 100));
                    if (pct !== ultimoPct) {
                        ultimoPct = pct;
                        if (janela && !janela.isDestroyed()) janela.setProgressBar(pct / 100);
                        emitirUpdate({ status: 'baixando', progresso: pct });
                    }
                }
            });

            res.on('error', (err) => {
                arquivo.close();
                falharDownload('Conexão interrompida durante o download: ' + (err && err.message ? err.message : 'erro de rede'));
            });

            res.pipe(arquivo);
            arquivo.on('finish', () => {
                arquivo.close(() => {
                    // Valida se o arquivo baixado é realmente um ZIP válido (magic bytes "PK")
                    try {
                        const st = fs.statSync(destino);
                        const fd = fs.openSync(destino, 'r');
                        const head = Buffer.alloc(2);
                        fs.readSync(fd, head, 0, 2, 0);
                        fs.closeSync(fd);
                        if (st.size < 1024 * 100 || head[0] !== 0x50 || head[1] !== 0x4B) {
                            falharDownload('O pacote baixado está corrompido ou inválido. Tente baixar o instalador manualmente.');
                            return;
                        }
                    } catch (e) {
                        falharDownload('Não foi possível validar o arquivo baixado: ' + e.message);
                        return;
                    }

                    baixandoUpdate = false;
                    if (janela && !janela.isDestroyed()) janela.setProgressBar(-1);
                    if (app.isPackaged && process.platform === 'win32') {
                        zipProntoParaInstalar = destino;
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
        });

        req.setTimeout(60000, () => {
            req.destroy(new Error('Tempo limite esgotado'));
        });
        req.on('error', (err) => {
            falharDownload('Falha na conexão ao baixar atualização: ' + (err && err.message ? err.message : 'servidor inacessível'));
        });
    }

    const dlUrl = dados.download_url.startsWith('http')
        ? dados.download_url
        : (base + (dados.download_url.startsWith('/') ? '' : '/') + dados.download_url);
    iniciarRequisicao(dlUrl, 3);
}

async function verificarAtualizacao(silencioso = true) {
    if (baixandoUpdate) return estadoUpdate;
    if (!silencioso) emitirUpdate({ status: 'verificando', erro: '' });
    try {
        const dados = await buscarJson('/api_versao.php?t=' + Date.now());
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
    if (estadoUpdate.status === 'pronto' && zipProntoParaInstalar && fs.existsSync(zipProntoParaInstalar)) {
        emitirUpdate({ status: 'pronto', progresso: 100, erro: '' });
        return true;
    }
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
    if (!zipProntoParaInstalar || !fs.existsSync(zipProntoParaInstalar)) {
        emitirUpdate({ status: 'erro', erro: 'Pacote de atualização não encontrado. Baixe novamente.' });
        return false;
    }
    emitirUpdate({ status: 'instalando', progresso: 100, erro: '' });
    const alvo = zipProntoParaInstalar;
    zipProntoParaInstalar = null;
    setTimeout(() => aplicarAtualizacaoAutomatica(alvo), 250);
    return true;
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
        return { ok: true, pasta: PASTA_BACKUPS };
    } catch (e) {
        return { ok: false, erro: e.message };
    }
});

function abrirConfigServidor() {
    if (janelaConfig && !janelaConfig.isDestroyed()) {
        janelaConfig.focus();
        return;
    }
    janelaConfig = new BrowserWindow({
        width: 600,
        height: 620,
        minWidth: 520,
        minHeight: 540,
        resizable: true,
        title: 'Selecionar Servidor · GS Group',
        icon: ICONE,
        backgroundColor: '#0b1120',
        autoHideMenuBar: true,
        parent: janela && !janela.isDestroyed() ? janela : undefined,
        modal: false,
        webPreferences: {
            contextIsolation: true,
            nodeIntegration: false,
            preload: path.join(__dirname, 'preload.js'),
        },
    });
    janelaConfig.loadFile(path.join(__dirname, 'servidor.html'));
    janelaConfig.on('closed', () => { janelaConfig = null; });
}

ipcMain.handle('config:carregar', (ev) => {
    const cfg = lerConfig();
    const ehJanelaModal = Boolean(janelaConfig && !janelaConfig.isDestroyed() && ev.sender === janelaConfig.webContents);
    return {
        ...cfg,
        urlAtual: urlParaConfig(cfg),
        ips: ipsLocais(),
        ehJanelaModal,
    };
});

ipcMain.handle('config:testar', async (_ev, dados) => {
    const modo = dados && dados.modo === 'remoto' ? 'remoto' : 'local';
    const porta = normalizarPorta(dados && dados.portaLocal);
    const destino = modo === 'remoto'
        ? normalizarUrl(dados && dados.urlRemota)
        : `http://127.0.0.1:${porta}`;
    return testarServidor(destino, 4000);
});

ipcMain.handle('config:salvar', async (_ev, dados) => {
    const anterior = lerConfig();
    const novo = salvarConfig({
        modo: dados.modo,
        urlRemota: dados.urlRemota || '',
        portaLocal: dados.portaLocal,
        perguntarAoIniciar: dados.perguntarAoIniciar,
        configurado: true,
    });

    if (novo.modo === 'remoto' || anterior.portaLocal !== novo.portaLocal) {
        encerrarServidor();
    }

    if (janelaConfig && !janelaConfig.isDestroyed()) {
        janelaConfig.close();
    }

    atualizarMenuBandeja();
    await conectarApp();
    return true;
});

ipcMain.handle('config:abrir', () => {
    abrirConfigServidor();
    return true;
});

ipcMain.handle('config:cancelar', () => {
    if (janelaConfig && !janelaConfig.isDestroyed()) {
        janelaConfig.close();
    }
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
            if (rota && /^https?:\/\//i.test(rota)) {
                if (janela && !janela.isDestroyed()) {
                    janela.show();
                    janela.focus();
                    janela.loadURL(rota);
                }
            } else {
                abrirRota(rota ? (rota.startsWith('/') ? rota : '/' + rota) : '');
            }
        });
        n.show();
        return true;
    } catch (_) {
        return false;
    }
});

function abrirRota(rota) {
    if (!janela) return;
    janela.show();
    janela.focus();
    if (rota) janela.loadURL(urlAtual() + rota);
}

function atualizarMenuBandeja() {
    if (!bandeja) return;
    const cfg = lerConfig();
    const labelModo = cfg.modo === 'remoto'
        ? `🌐 Servidor Dedicado (${cfg.urlRemota || 'não configurado'})`
        : `🖥️ Localhost (127.0.0.1:${cfg.portaLocal})`;

    bandeja.setToolTip(`GS Group v${app.getVersion()} · ${cfg.modo === 'remoto' ? 'Servidor Dedicado' : 'Localhost'}`);
    bandeja.setContextMenu(Menu.buildFromTemplate([
        { label: 'Abrir GS Group', click: () => abrirRota() },
        { label: labelModo, enabled: false },
        { type: 'separator' },
        { label: '🏠 Home',      click: () => abrirRota('/painel.php') },
        { label: '🗒️ Anotações', click: () => abrirRota('/anotacoes.php') },
        { label: '⏰ Lembretes', click: () => abrirRota('/lembretes.php') },
        { label: '📁 Projetos',  click: () => abrirRota('/projetos.php') },
        { type: 'separator' },
        { label: '⚙️ Trocar servidor (Localhost / Dedicado)...', click: () => abrirConfigServidor() },
        { label: `🔄 Verificar atualizações (v${app.getVersion()})`, click: () => verificarAtualizacao(false) },
        { label: 'Sair do GS Group', click: () => { saindo = true; app.quit(); } },
    ]));
}

function criarBandeja() {
    bandeja = new Tray(ICONE);
    atualizarMenuBandeja();
    bandeja.on('double-click', () => abrirRota());
}

async function conectarApp() {
    if (!janela || janela.isDestroyed()) return;
    const cfg = lerConfig();
    const destino = urlParaConfig(cfg);
    await janela.loadFile(path.join(__dirname, 'carregando.html'));
    const ok = await garantirServidor();
    if (ok) {
        if (!janela || janela.isDestroyed()) return;
        janela.loadURL(destino);
        setTimeout(() => verificarAtualizacao(true), 5000);
    } else {
        if (!janela || janela.isDestroyed()) return;
        const tituloModo = cfg.modo === 'remoto' ? 'Servidor Dedicado' : 'Localhost';
        const resp = await dialog.showMessageBox(janela, {
            type: 'warning',
            title: 'GS Group — Não foi possível conectar',
            message: `Não foi possível acessar o ${tituloModo} (${destino}).`,
            detail: cfg.modo === 'remoto'
                ? 'Verifique se o servidor dedicado está online e se o endereço está correto, ou troque para Localhost.'
                : 'Verifique se o WSL/PHP está disponível neste computador ou troque para um Servidor Dedicado.',
            buttons: ['Trocar servidor', 'Tentar novamente', 'Sair'],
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
        frame: false,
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
        if (baixandoUpdate) {
            e.preventDefault();
            return;
        }
        if (!saindo) {
            e.preventDefault();
            janela.hide();
            if (!avisouBandeja && Notification.isSupported()) {
                avisouBandeja = true;
                new Notification({
                    title: 'GS Group continua em segundo plano',
                    body: 'Seus lembretes e mensagens dos projetos continuarão notificando. Clique no ícone da bandeja para reabrir ou sair.',
                    icon: ICONE,
                }).show();
            }
        }
    });

    const cfg = lerConfig();
    if (!cfg.configurado || cfg.perguntarAoIniciar) {
        await janela.loadFile(path.join(__dirname, 'servidor.html'));
    } else {
        await conectarApp();
    }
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
    criarJanela();
});

app.on('before-quit', () => {
    saindo = true;
    encerrarServidor();
});
