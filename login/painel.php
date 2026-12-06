<?php
require 'db.php';
$usuario = exigir_login();
$pagina  = 'home';
$cor     = cor_valida($usuario['cor']);
$cargo   = cargo_usuario($usuario);
$info    = limites_usuario($usuario);

$uidPainel = (int) $usuario['id'];
$sCont = $pdo->prepare("SELECT
    (SELECT COUNT(*) FROM notas WHERE usuario_id = ?) AS notas,
    (SELECT COUNT(*) FROM pastas WHERE usuario_id = ?) AS pastas,
    (SELECT COUNT(*) FROM lembretes WHERE usuario_id = ?) AS lembretes");
$sCont->execute([$uidPainel, $uidPainel, $uidPainel]);
$contadores = $sCont->fetch() ?: [];
$qtdNotas     = (int) ($contadores['notas'] ?? 0);
$qtdPastas    = (int) ($contadores['pastas'] ?? 0);
$qtdLembretes = (int) ($contadores['lembretes'] ?? 0);

$s = $pdo->prepare('SELECT l.*, n.titulo AS nota_titulo
                    FROM lembretes l
                    LEFT JOIN notas n ON n.id = l.nota_id AND n.usuario_id = l.usuario_id
                    WHERE l.usuario_id = ? AND l.concluido = 0
                    ORDER BY l.data_hora ASC LIMIT 4');
$s->execute([$usuario['id']]);
$proximosLembretes = $s->fetchAll();
$agora = date('Y-m-d H:i');
$amigosPainel = listar_amigos($usuario['id']);
$qtdAmigosOnline = 0;
foreach ($amigosPainel as $ap) {
    if ($ap['presenca']['online']) $qtdAmigosOnline++;
}
$amigosResumo = array_slice($amigosPainel, 0, 5);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Home · GS Group</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
    <script src="theme.js"></script>
</head>
<body class="app">
    <?php include 'nav.php'; ?>

    <main class="conteudo">
        <section class="card perfil-hero">
            <div class="perfil-capa" style="<?= capa_estilo($usuario) ?>"></div>
            <div class="perfil-info">
                <?= avatar_html($usuario, 'grande') ?>
                <div class="perfil-texto">
                    <h1>Olá, <?= e($usuario['nome']) ?>! 👋 <?= selos_cargos($usuario) ?></h1>
                    <p class="bio"><?= $usuario['bio'] !== '' ? nl2br(e($usuario['bio'])) : '<em class="suave">Você ainda não escreveu uma bio.</em>' ?></p>
                    <p class="suave"><?= e($usuario['email']) ?></p>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap">
                    <a class="botao" href="perfil.php">📝 Meu Feed</a>
                    <a class="botao secundario" href="perfil.php?aba=config">⚙️ Personalizar perfil</a>
                </div>
            </div>
            <div class="perfil-limites">
                <span><strong>Nível <?= $info['nivel'] ?></strong> · <?= e($info['descricao']) ?></span>
                <span class="limites-pills">
                    <span class="pill">📄 Notas: <strong><?= texto_limite($qtdNotas, $info['max_notas']) ?></strong></span>
                    <span class="pill">📁 Pastas: <strong><?= texto_limite($qtdPastas, $info['max_pastas']) ?></strong></span>
                    <span class="pill">⏰ Lembretes: <strong><?= texto_limite($qtdLembretes, $info['max_lembretes']) ?></strong></span>
                </span>
            </div>
        </section>

        <?php if ($proximosLembretes): ?>
            <section class="card">
                <div class="admin-topo">
                    <h2>⏰ Próximos lembretes</h2>
                    <a class="botao secundario" href="lembretes.php" style="padding: 7px 14px; font-size: .88rem">Ver todos →</a>
                </div>
                <div class="lembretes-lista">
                    <?php foreach ($proximosLembretes as $l):
                        $atr = $l['data_hora'] < $agora;
                    ?>
                        <div class="lembrete-item prio-<?= e($l['prioridade']) ?><?= $atr ? ' atrasado' : '' ?>">
                            <div class="lembrete-corpo">
                                <div class="lembrete-topo">
                                    <h3><?= e($l['titulo']) ?></h3>
                                    <?php if ($atr): ?><span class="status-pill atrasado">⚠️ Atrasado</span><?php endif; ?>
                                </div>
                                <div class="lembrete-meta">
                                    <span>🕒 <?= date('d/m/Y \à\s H:i', strtotime($l['data_hora'])) ?></span>
                                    <?php if (!empty($l['nota_id']) && $l['nota_titulo'] !== null): ?>
                                        <a class="nota-chip" href="anotacoes.php?nota=<?= (int) $l['nota_id'] ?>">📄 <?= e($l['nota_titulo']) ?></a>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <a class="botao secundario" href="lembretes.php" style="padding: 6px 12px; font-size: .82rem">Abrir</a>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <section class="card">
            <div class="admin-topo">
                <div>
                    <h2>👥 Amigos</h2>
                    <p class="suave">
                        <?= $qtdAmigosOnline ?> online agora · <?= count($amigosPainel) ?> no total
                    </p>
                </div>
                <a class="botao secundario" href="amigos.php" style="padding: 7px 14px; font-size: .88rem">Ver lista →</a>
            </div>
            <?php if ($amigosResumo): ?>
                <div class="amigos-lista compacto">
                    <?php foreach ($amigosResumo as $ap):
                        $on = $ap['presenca']['online'];
                    ?>
                        <div class="amigo-item <?= $on ? 'is-online' : 'is-offline' ?>">
                            <div class="amigo-esq">
                                <span class="avatar-presenca">
                                    <?= avatar_html($ap) ?>
                                    <span class="presenca-dot <?= $on ? 'online' : 'offline' ?>" title="<?= e($ap['presenca']['ultimo_br']) ?>"></span>
                                </span>
                                <div class="amigo-dados">
                                    <strong><a href="perfil.php?id=<?= (int) $ap['id'] ?>" style="color:inherit; text-decoration:none"><?= e($ap['nome']) ?></a></strong>
                                    <span class="presenca-badge <?= $on ? 'online' : 'offline' ?>" title="<?= e($ap['presenca']['ultimo_br']) ?>">
                                        <?= $on ? '● Disponível online' : '○ ' . e($ap['presenca']['texto']) ?>
                                    </span>
                                </div>
                            </div>
                            <a class="botao secundario" href="perfil.php?id=<?= (int) $ap['id'] ?>" style="padding: 5px 10px; font-size: .8rem">Perfil</a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="suave">Você ainda não adicionou amigos. <a href="amigos.php">Adicionar amigos →</a></p>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
