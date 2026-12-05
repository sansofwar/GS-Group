<?php
// Barra superior. Espera as variáveis $usuario e $pagina.
$lembUrgentes = 0;
$convPendentes = 0;
$amigosOnlineNav = 0;
$pedAmizadeNav = 0;
if (isset($pdo, $usuario['id'])) {
    $sNav = $pdo->prepare('SELECT COUNT(*) FROM lembretes WHERE usuario_id = ? AND concluido = 0 AND substr(data_hora, 1, 10) <= ?');
    $sNav->execute([$usuario['id'], date('Y-m-d')]);
    $lembUrgentes = (int) $sNav->fetchColumn();

    $sConv = $pdo->prepare("SELECT COUNT(*) FROM sala_membros WHERE usuario_id = ? AND status = 'pendente'");
    $sConv->execute([$usuario['id']]);
    $convPendentes += (int) $sConv->fetchColumn();

    $sConvNota = $pdo->prepare("SELECT COUNT(*) FROM nota_compartilhamentos WHERE usuario_id = ? AND status = 'pendente'");
    $sConvNota->execute([$usuario['id']]);
    $convPendentes += (int) $sConvNota->fetchColumn();

    $sPedAm = $pdo->prepare("SELECT COUNT(*) FROM amizades WHERE amigo_id = ? AND status = 'pendente'");
    $sPedAm->execute([$usuario['id']]);
    $pedAmizadeNav = (int) $sPedAm->fetchColumn();
    $convPendentes += $pedAmizadeNav;

    $limiteOnline = gmdate('Y-m-d H:i:s', time() - ONLINE_JANELA_SEGUNDOS);
    $sOn = $pdo->prepare("SELECT COUNT(*) FROM amizades a
                          JOIN usuarios u ON u.id = CASE WHEN a.usuario_id = ? THEN a.amigo_id ELSE a.usuario_id END
                          WHERE (a.usuario_id = ? OR a.amigo_id = ?) AND a.status = 'aceito'
                            AND u.status_online = 1 AND u.ultimo_acesso >= ?");
    $sOn->execute([$usuario['id'], $usuario['id'], $usuario['id'], $limiteOnline]);
    $amigosOnlineNav = (int) $sOn->fetchColumn();
}
$totalNotif = $lembUrgentes + $convPendentes;
?>
<header class="topbar">
    <a class="logo" href="painel.php">✦ GS Group</a>

    <nav class="menu">
        <a href="painel.php" class="<?= $pagina === 'home' ? 'ativo' : '' ?>">🏠 Home</a>
        <a href="anotacoes.php" class="<?= $pagina === 'anotacoes' ? 'ativo' : '' ?>">🗒️ Anotações</a>
        <a href="lembretes.php" class="<?= $pagina === 'lembretes' ? 'ativo' : '' ?>">
            ⏰ Lembretes<?php if ($lembUrgentes > 0): ?> <span class="badge-alerta"><?= $lembUrgentes ?></span><?php endif; ?>
        </a>
        <a href="salas.php" class="<?= $pagina === 'salas' ? 'ativo' : '' ?>">🏢 Salas</a>
        <a href="amigos.php" class="<?= $pagina === 'amigos' ? 'ativo' : '' ?>">
            👥 Amigos<?php if ($pedAmizadeNav > 0): ?> <span class="badge-alerta"><?= $pedAmizadeNav ?></span><?php elseif ($amigosOnlineNav > 0): ?> <span class="badge-online" title="<?= $amigosOnlineNav ?> amigo(s) online"><?= $amigosOnlineNav ?></span><?php endif; ?>
        </a>
        <?php if (pode($usuario, 'painel_admin')): ?>
            <a href="admin.php" class="<?= $pagina === 'admin' ? 'ativo' : '' ?>">🛡️ Admin</a>
        <?php endif; ?>
        <?php if (!GS_OFFLINE): ?>
            <a href="download.php" class="<?= $pagina === 'download' ? 'ativo' : '' ?>">💻 App Desktop</a>
        <?php endif; ?>
    </nav>

    <div class="topbar-dir">
        <?php if (GS_OFFLINE): ?>
            <span class="selo-offline" title="Versão Offline: seus dados ficam salvos apenas neste computador">📴 Offline · dados locais</span>
        <?php endif; ?>
        <button type="button" id="btn-servidor-app" class="update-btn servidor-btn" hidden title="Trocar entre Localhost e Servidor Dedicado">
            <span id="servidor-btn-txt">🖥️ Localhost</span>
        </button>
        <button type="button" id="btn-update-app" class="update-btn" hidden title="Verificar ou instalar atualizações do aplicativo">
            <span id="update-btn-txt">🔄 Atualizar</span>
        </button>
        <button type="button" id="notif-btn" class="notif-btn" title="Central de notificações e convites" aria-expanded="false">
            🔔<span id="notif-count" class="notif-count" <?= $totalNotif > 0 ? '' : 'hidden' ?>><?= $totalNotif ?></span>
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
