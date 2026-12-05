<?php
require 'db.php';

// Permite acessar logado ou direto pela tela de login
$usuario = null;
if (isset($_SESSION['usuario_id'])) {
    $s = $pdo->prepare('SELECT * FROM usuarios WHERE id = ?');
    $s->execute([$_SESSION['usuario_id']]);
    $usuario = $s->fetch() ?: null;
}
$pagina = 'download';

// ===== Versão Convencional (Online / Rede) =====
$zipPath    = realpath(__DIR__ . '/../desktop/dist/GS-Group-Windows-x64.zip');
$pkgPath    = realpath(__DIR__ . '/../desktop/package.json');
$disponivel = $zipPath && is_file($zipPath);
$versao     = '1.0.0';
if ($pkgPath && is_file($pkgPath)) {
    $pkg = json_decode(file_get_contents($pkgPath), true);
    if (!empty($pkg['version'])) $versao = $pkg['version'];
}

// ===== Versão Offline (Instalável + Banco de Dados Local) =====
$zipOfflinePath    = realpath(__DIR__ . '/../desktop/dist/GS-Group-Offline-Windows-x64.zip');
$pkgOfflinePath    = realpath(__DIR__ . '/../desktop/offline/package.json');
$disponivelOffline = $zipOfflinePath && is_file($zipOfflinePath);
$versaoOffline     = '1.0.0';
if ($pkgOfflinePath && is_file($pkgOfflinePath)) {
    $pkgOff = json_decode(file_get_contents($pkgOfflinePath), true);
    if (!empty($pkgOff['version'])) $versaoOffline = $pkgOff['version'];
}

// Download em streaming (não trava sessão nem estoura memória)
if (isset($_GET['baixar'])) {
    $ehOffline = ($_GET['baixar'] === 'offline');
    $arquivo   = $ehOffline ? $zipOfflinePath : $zipPath;
    $ok        = $ehOffline ? $disponivelOffline : $disponivel;
    $nomeArq   = $ehOffline ? 'GS-Group-Offline-Windows-x64.zip' : 'GS-Group-Windows-x64.zip';

    if (!$ok) {
        http_response_code(404);
        exit($ehOffline
            ? 'Pacote Offline não encontrado. Execute "python3 build_offline.py" na pasta desktop.'
            : 'Pacote não encontrado. Execute "npm run build:win" na pasta desktop.');
    }
    session_write_close();
    set_time_limit(0);
    while (ob_get_level()) ob_end_clean();

    $tamanho = filesize($arquivo);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $nomeArq . '"');
    header('Content-Length: ' . $tamanho);
    header('Cache-Control: no-cache');

    $fp = fopen($arquivo, 'rb');
    while (!feof($fp)) {
        echo fread($fp, 1024 * 1024);
        flush();
    }
    fclose($fp);
    exit;
}

$tamanhoMb        = $disponivel ? number_format(filesize($zipPath) / 1048576, 1, ',', '.') . ' MB' : '—';
$dataBuild        = $disponivel ? date('d/m/Y \à\s H:i', filemtime($zipPath)) : '—';
$tamanhoOfflineMb = $disponivelOffline ? number_format(filesize($zipOfflinePath) / 1048576, 1, ',', '.') . ' MB' : '—';
$dataBuildOffline = $disponivelOffline ? date('d/m/Y \à\s H:i', filemtime($zipOfflinePath)) : '—';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Baixar App Desktop · GS Group</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
    <script src="theme.js"></script>
</head>
<body class="app">
    <?php if ($usuario): ?>
        <?php include 'nav.php'; ?>
    <?php else: ?>
        <header class="topbar">
            <a class="logo" href="index.php">✦ GS Group</a>
            <div class="menu"></div>
            <div class="topbar-dir">
                <span id="tema-slot"></span>
                <a class="botao secundario" href="index.php" style="padding: 7px 14px; font-size: .88rem">← Voltar ao login</a>
            </div>
        </header>
    <?php endif; ?>

    <main class="conteudo">
        <section class="card download-topo-banner">
            <div class="download-badge">💻 Windows 10 / 11 · 64-bit (x64)</div>
            <h1>GS Group para Computador</h1>
            <p class="download-sub" style="max-width: 720px">
                Escolha a versão ideal para você: use conectado ao servidor com amigos e salas compartilhadas, ou instale a <strong>versão Offline</strong> com banco de dados local que funciona sem internet em qualquer PC Windows.
            </p>
        </section>

        <!-- Duas versões lado a lado -->
        <section class="download-versoes">
            <!-- Versão 1: Desktop Convencional -->
            <div class="card versao-card">
                <div class="versao-topo">
                    <div class="versao-icone">🌐</div>
                    <div>
                        <span class="selo cargo-usuario">Online · Rede</span>
                        <h2>Desktop Convencional</h2>
                    </div>
                </div>
                <p class="suave" style="line-height: 1.55">
                    Conecta ao servidor do GS Group (neste PC ou em outro computador da rede) para usar <strong>amigos online</strong>, <strong>salas em equipe</strong>, <strong>anotações compartilhadas</strong> e <strong>feed</strong>.
                </p>

                <ul class="recursos-lista">
                    <li>🖥️ <strong>Localhost ou Servidor Dedicado:</strong> escolha ao abrir ou troque pelo botão no topo entre rodar localmente ou conectar a um servidor dedicado/VPS.</li>
                    <li>🤝 <strong>Colaboração em tempo real:</strong> salas, chat, amigos online e convites de notas.</li>
                    <li>📌 <strong>Bandeja do sistema (Tray):</strong> continua ativo perto do relógio para notificações.</li>
                    <li>🔄 <strong>Avisos de atualização:</strong> verifica novas versões automaticamente.</li>
                </ul>

                <div class="versao-rodape">
                    <?php if ($disponivel): ?>
                        <a class="botao btn-download" href="download.php?baixar=1">
                            ⬇️ Baixar Desktop Convencional (.zip)
                        </a>
                        <div class="download-meta">
                            <span>v<strong><?= e($versao) ?></strong></span>
                            <span>•</span>
                            <span><strong><?= e($tamanhoMb) ?></strong></span>
                            <span>•</span>
                            <span><?= e($dataBuild) ?></span>
                        </div>
                    <?php else: ?>
                        <p class="msg erro">Pacote ainda não gerado. Rode <code>npm run build:win</code> na pasta <code>desktop/</code>.</p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Versão 2: Desktop Offline (Instalável + Banco Local) -->
            <div class="card versao-card versao-offline">
                <div class="versao-topo">
                    <div class="versao-icone offline">📴</div>
                    <div>
                        <span class="selo selo-offline-pill">100% Offline · Instalável</span>
                        <h2>Desktop Offline (Banco Local)</h2>
                    </div>
                </div>
                <p class="suave" style="line-height: 1.55">
                    Instala diretamente na sua máquina Windows e funciona <strong>totalmente sem internet</strong> e sem precisar de WSL ou servidor externo — com um pequeno <strong>banco SQLite local</strong> próprio.
                </p>

                <ul class="recursos-lista">
                    <li>💾 <strong>Banco de dados na sua máquina:</strong> seus textos, pastas e lembretes ficam salvos localmente em SQLite.</li>
                    <li>🛠️ <strong>Instalador automático:</strong> ao abrir pela 1ª vez, instala no Windows com atalhos na Área de Trabalho e Menu Iniciar (ou modo portátil).</li>
                    <li>📦 <strong>Backup e restauração:</strong> salve e restaure cópias do seu banco direto pelo ícone da bandeja.</li>
                    <li>📕 <strong>Exportação nativa em PDF:</strong> salve suas anotações em PDF direto no computador.</li>
                </ul>

                <div class="versao-rodape">
                    <?php if ($disponivelOffline): ?>
                        <a class="botao btn-download btn-download-offline" href="download.php?baixar=offline">
                            ⬇️ Baixar Versão Offline (.zip)
                        </a>
                        <div class="download-meta">
                            <span>v<strong><?= e($versaoOffline) ?></strong></span>
                            <span>•</span>
                            <span><strong><?= e($tamanhoOfflineMb) ?></strong></span>
                            <span>•</span>
                            <span><?= e($dataBuildOffline) ?></span>
                        </div>
                    <?php else: ?>
                        <p class="msg erro">Pacote Offline ainda não gerado. Rode <code>python3 build_offline.py</code> na pasta <code>desktop/</code>.</p>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <section class="download-grid">
            <div class="card">
                <h2>🚀 Como instalar a versão Convencional</h2>
                <ol class="passos-lista">
                    <li><strong>Baixe o pacote:</strong> clique em <em>Baixar Desktop Convencional</em> (<code>GS-Group-Windows-x64.zip</code>).</li>
                    <li><strong>Extraia a pasta:</strong> clique com o botão direito → <em>Extrair tudo...</em> (ex.: <code>C:\GS Group</code>).</li>
                    <li><strong>Abra o app:</strong> dê duplo clique em <code>GS Group.exe</code> e fixe na Barra de Tarefas se desejar.</li>
                </ol>
            </div>

            <div class="card">
                <h2>📴 Como instalar a versão Offline</h2>
                <ol class="passos-lista">
                    <li><strong>Baixe o pacote:</strong> clique em <em>Baixar Versão Offline</em> (<code>GS-Group-Offline-Windows-x64.zip</code>).</li>
                    <li><strong>Extraia e execute:</strong> extraia o <code>.zip</code> e abra <code>GS Group Offline.exe</code>.</li>
                    <li><strong>Instale em 1 clique:</strong> escolha <em>Instalar (recomendado)</em> para criar os atalhos no Windows — depois já pode apagar o <code>.zip</code> e usar sem internet!</li>
                </ol>
            </div>
        </section>
    </main>
</body>
</html>
