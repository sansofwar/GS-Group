<?php
// Barra superior. Espera as variáveis $usuario e $pagina.
$lembUrgentes = 0;
$convPendentes = 0;
$amigosOnlineNav = 0;
$pedAmizadeNav = 0;
if (isset($pdo, $usuario['id'])) {
    $navUid = (int) $usuario['id'];
    $hojeNav = date('Y-m-d');
    $limiteOnline = gmdate('Y-m-d H:i:s', time() - ONLINE_JANELA_SEGUNDOS);

    $sNav = $pdo->prepare("SELECT
        (SELECT COUNT(*) FROM lembretes WHERE usuario_id = ? AND concluido = 0 AND substr(data_hora, 1, 10) <= ?) AS lemb_urgentes,
        (SELECT COUNT(*) FROM sala_membros WHERE usuario_id = ? AND status = 'pendente') AS conv_salas,
        (SELECT COUNT(*) FROM nota_compartilhamentos WHERE usuario_id = ? AND status = 'pendente') AS conv_notas,
        (SELECT COUNT(*) FROM amizades WHERE amigo_id = ? AND status = 'pendente') AS ped_amizade,
        (SELECT COUNT(DISTINCT m.sala_id) FROM sala_mensagens m
         JOIN salas s ON s.id = m.sala_id
         LEFT JOIN sala_leitura l ON l.sala_id = m.sala_id AND l.usuario_id = ?
         WHERE m.usuario_id <> ? AND m.tipo = 'chat'
           AND (s.dono_id = ? OR EXISTS (SELECT 1 FROM sala_membros sm WHERE sm.sala_id = s.id AND sm.usuario_id = ? AND sm.status = 'aceito'))
           AND m.id > COALESCE(l.ultimo_id, 0)) AS salas_nao_lidas,
        (SELECT COUNT(*) FROM amizades a
         JOIN usuarios u ON u.id = CASE WHEN a.usuario_id = ? THEN a.amigo_id ELSE a.usuario_id END
         WHERE (a.usuario_id = ? OR a.amigo_id = ?) AND a.status = 'aceito'
           AND u.status_online = 1 AND u.ultimo_acesso >= ?) AS amigos_online");
    $sNav->execute([$navUid, $hojeNav, $navUid, $navUid, $navUid, $navUid, $navUid, $navUid, $navUid, $navUid, $navUid, $navUid, $limiteOnline]);
    $rowNav = $sNav->fetch() ?: [];

    $lembUrgentes    = (int) ($rowNav['lemb_urgentes'] ?? 0);
    $pedAmizadeNav   = (int) ($rowNav['ped_amizade'] ?? 0);
    $convPendentes   = (int) ($rowNav['conv_salas'] ?? 0) + (int) ($rowNav['conv_notas'] ?? 0) + $pedAmizadeNav + (int) ($rowNav['salas_nao_lidas'] ?? 0);
    $amigosOnlineNav = (int) ($rowNav['amigos_online'] ?? 0);
}
$totalNotif = $lembUrgentes + $convPendentes;
$emMais = in_array($pagina, ['admin', 'download', 'atualizacoes'], true);
?>
<header class="topbar">
    <a class="logo" href="painel.php">✦ GS Group</a>

    <nav class="menu" aria-label="Navegação principal">
        <div class="menu-grupo">
            <a href="painel.php" class="<?= $pagina === 'home' ? 'ativo' : '' ?>">🏠 Início</a>
            <a href="projetos.php" class="<?= in_array($pagina, ['projetos', 'salas'], true) ? 'ativo' : '' ?>">📁 Projetos</a>
            <a href="anotacoes.php" class="<?= in_array($pagina, ['anotacoes', 'lembretes'], true) ? 'ativo' : '' ?>" title="Anotações e Lembretes">
                🗒️ Notas<?php if ($lembUrgentes > 0): ?> <span class="badge-alerta" title="<?= $lembUrgentes ?> lembrete(s) urgente(s)"><?= $lembUrgentes ?></span><?php endif; ?>
            </a>
            <?php if (pode($usuario, 'acesso_contabil')): ?>
                <a href="contabil.php" class="<?= $pagina === 'contabil' ? 'ativo' : '' ?>">💰 Contábil</a>
            <?php endif; ?>
        </div>

        <details class="nav-mais">
            <summary class="<?= $emMais ? 'ativo' : '' ?>" title="Sistema e utilitários">⚙️ Sistema ▾</summary>
            <div class="nav-mais-lista">
                <?php if (pode($usuario, 'painel_admin')): ?>
                    <a href="admin.php" class="<?= $pagina === 'admin' ? 'ativo' : '' ?>">🛡️ Administração</a>
                <?php endif; ?>
                <?php if (!GS_OFFLINE): ?>
                    <a href="download.php" class="<?= $pagina === 'download' ? 'ativo' : '' ?>">💻 App Desktop</a>
                <?php endif; ?>
                <a href="atualizacoes.php" class="<?= $pagina === 'atualizacoes' ? 'ativo' : '' ?>">📋 Atualizações</a>
            </div>
        </details>
    </nav>

    <div class="topbar-dir">
        <?php if (GS_OFFLINE): ?>
            <span class="selo-offline" title="Versão Offline: seus dados ficam salvos apenas neste computador">📴 Offline</span>
        <?php endif; ?>
        <button type="button" id="btn-servidor-app" class="update-btn servidor-btn" hidden title="Trocar entre Localhost e Servidor Dedicado">
            <span id="servidor-btn-txt">🖥️ Localhost</span>
        </button>
        <button type="button" id="btn-update-app" class="update-btn" hidden title="Verificar ou instalar atualizações do aplicativo">
            <span id="update-btn-txt">🔄 Atualizar</span>
        </button>
        <button type="button" id="notif-btn" class="notif-btn" title="Central de notificações e convites" aria-expanded="false">
            🔔<span id="notif-count" class="notif-count" <?= $totalNotif > 0 ? '' : 'hidden' ?>><?= $totalNotif > 0 ? $totalNotif : '' ?></span>
        </button>
        <span id="tema-slot"></span>
        <a href="perfil.php" class="avatar-link <?= $pagina === 'perfil' ? 'ativo' : '' ?>" title="Meu perfil">
            <?= avatar_html($usuario) ?>
        </a>
        <a href="logout.php" class="sair" title="Sair"<?= eh_temporario($usuario ?? null) ? ' onclick="return confirm(\'Você está no modo sem login (temporário). Ao sair sem criar uma conta, suas anotações e arquivos temporários serão perdidos. Deseja sair mesmo assim?\')"' : '' ?>>Sair</a>
    </div>
</header>

<?php if (eh_temporario($usuario ?? null)): ?>
    <div class="banner-temporario" role="alert">
        <span>⚠️ <strong>Modo sem login (temporário):</strong> suas anotações, pastas e arquivos podem ser perdidos ao sair ou fechar o app.</span>
        <a class="botao" href="cadastro.php" style="padding: 5px 12px; font-size: .8rem">💾 Criar conta e salvar dados</a>
    </div>
<?php endif; ?>

<!-- Barra retrátil de notificações e convites -->
<div id="notif-overlay" class="notif-overlay" hidden></div>
<aside id="notif-drawer" class="notif-drawer" aria-label="Notificações" data-csrf="<?= e(csrf_token()) ?>">
    <div class="notif-drawer-topo">
        <strong>🔔 Notificações</strong>
        <button type="button" id="notif-fechar" class="mini" title="Fechar">✕</button>
    </div>

    <div id="notif-drawer-corpo" class="notif-drawer-corpo">
        <p class="suave" style="text-align: center; padding: 24px">Carregando...</p>
    </div>

    <div class="notif-drawer-rodape">
        <span id="notif-pc-estado" class="suave">Notificações no PC</span>
        <button type="button" id="notif-pc-btn" class="mini-link">Ativar</button>
    </div>
</aside>

<script src="notificacoes.js?v=<?= filemtime(__DIR__ . '/notificacoes.js') ?>"></script>

<?php if (isset($usuario['id'])): ?>
<!-- Barra retrátil de Amigos e Chat integrado estilo Facebook -->
<div id="fb-dock" class="fb-dock" data-csrf="<?= e(csrf_token()) ?>" data-uid="<?= (int) $usuario['id'] ?>">
    <div id="fb-chats-wrap" class="fb-chats-wrap" aria-label="Conversas abertas"></div>

    <section id="fb-amigos-box" class="fb-amigos-box" aria-label="Barra de amigos">
        <div class="fb-amigos-topo" id="fb-amigos-topo">
            <a href="amigos.php" class="fb-amigos-link<?= $pagina === 'amigos' ? ' ativo' : '' ?>" title="Abrir página Todos os Amigos">
                👥 Amigos
            </a>
            <button type="button" id="fb-amigos-toggle" class="fb-amigos-toggle" aria-expanded="false" title="Expandir ou recolher lista de amigos">
                <span id="fb-online-pill" class="fb-online-pill" <?= $amigosOnlineNav > 0 ? '' : 'hidden' ?> title="Amigos online agora">
                    <span class="fb-dot-on"></span>
                    <span id="fb-online-qtd"><?= $amigosOnlineNav > 0 ? $amigosOnlineNav : '' ?></span>
                </span>
                <span id="fb-unread-badge" class="fb-badge-msg" hidden></span>
                <span id="fb-ped-badge" class="fb-badge-ped" <?= $pedAmizadeNav > 0 ? '' : 'hidden' ?> title="Pedidos de amizade pendentes"><?= $pedAmizadeNav > 0 ? $pedAmizadeNav : '' ?></span>
                <span class="fb-seta" id="fb-amigos-seta">▴</span>
            </button>
        </div>

        <div id="fb-amigos-corpo" class="fb-amigos-corpo" hidden>
            <div class="fb-amigos-busca">
                <input type="search" id="fb-busca-input" placeholder="🔍 Buscar amigo..." autocomplete="off">
            </div>
            <div id="fb-amigos-lista" class="fb-amigos-lista">
                <p class="fb-vazio">Carregando amigos...</p>
            </div>
            <div class="fb-amigos-rodape">
                <a href="amigos.php" class="fb-ver-todos">👥 Todos os amigos →</a>
            </div>
        </div>
    </section>
</div>
<script src="chat_amigos.js?v=<?= file_exists(__DIR__ . '/chat_amigos.js') ? filemtime(__DIR__ . '/chat_amigos.js') : time() ?>"></script>
<?php endif; ?>
