<?php
require 'db.php';

$usuario = null;
if (isset($_SESSION['usuario_id'])) {
    $s = $pdo->prepare('SELECT * FROM usuarios WHERE id = ?');
    $s->execute([$_SESSION['usuario_id']]);
    $usuario = $s->fetch() ?: null;
}
$pagina = 'atualizacoes';

$changelogPath = __DIR__ . '/changelog.json';
$versoes = [];
if (is_file($changelogPath)) {
    $dec = json_decode(file_get_contents($changelogPath), true);
    if (is_array($dec)) $versoes = $dec;
}

$filtroTipo = $_GET['tipo'] ?? 'todos';
if (!in_array($filtroTipo, ['todos', 'novidade', 'melhoria', 'correcao'], true)) {
    $filtroTipo = 'todos';
}

$tipoMeta = [
    'novidade' => ['icone' => '✨', 'label' => 'Novidade', 'cls' => 'chg-nov'],
    'melhoria' => ['icone' => '⚡', 'label' => 'Melhoria', 'cls' => 'chg-mel'],
    'correcao' => ['icone' => '🐛', 'label' => 'Correção', 'cls' => 'chg-cor'],
];

$versaoMaisRecente = $versoes[0]['versao'] ?? '1.0.0';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Logs de Atualizações · GS Group</title>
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
        <section class="card contabil-topo">
            <div>
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap">
                    <h1>📋 Logs de Atualizações</h1>
                    <span class="selo cargo-admin">v<?= e($versaoMaisRecente) ?></span>
                </div>
                <p class="suave">Histórico resumido e objetivo de todas as versões e incrementos do GS Group.</p>
            </div>
            <div class="auth-tabs">
                <a href="atualizacoes.php" class="<?= $filtroTipo === 'todos' ? 'ativo' : '' ?>">Todas</a>
                <a href="atualizacoes.php?tipo=novidade" class="<?= $filtroTipo === 'novidade' ? 'ativo' : '' ?>">✨ Novidades</a>
                <a href="atualizacoes.php?tipo=melhoria" class="<?= $filtroTipo === 'melhoria' ? 'ativo' : '' ?>">⚡ Melhorias</a>
                <a href="atualizacoes.php?tipo=correcao" class="<?= $filtroTipo === 'correcao' ? 'ativo' : '' ?>">🐛 Correções</a>
            </div>
        </section>

        <section class="changelog-timeline">
            <?php foreach ($versoes as $idx => $v):
                $itens = array_values(array_filter($v['itens'] ?? [], function ($it) use ($filtroTipo) {
                    return $filtroTipo === 'todos' || ($it['tipo'] ?? '') === $filtroTipo;
                }));
                if (!$itens) continue;
            ?>
                <article class="card changelog-card<?= $idx === 0 ? ' destaque' : '' ?>">
                    <header class="changelog-head">
                        <div class="changelog-head-esq">
                            <span class="changelog-ver">v<?= e($v['versao']) ?></span>
                            <h2><?= e($v['titulo']) ?></h2>
                        </div>
                        <div class="changelog-head-dir">
                            <?php if (!empty($v['tag'])): ?>
                                <span class="pill"><?= e($v['tag']) ?></span>
                            <?php endif; ?>
                            <span class="suave" style="font-size:.84rem">📅 <?= e($v['data']) ?></span>
                        </div>
                    </header>

                    <ul class="changelog-lista">
                        <?php foreach ($itens as $it):
                            $tm = $tipoMeta[$it['tipo'] ?? 'novidade'] ?? $tipoMeta['novidade'];
                        ?>
                            <li>
                                <span class="chg-badge <?= $tm['cls'] ?>"><?= $tm['icone'] ?> <?= $tm['label'] ?></span>
                                <span><?= e($it['texto']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </article>
            <?php endforeach; ?>
        </section>
    </main>
</body>
</html>
