<?php
require 'db.php';
$usuario = exigir_login();
$pagina  = 'home';
$uid     = (int) $usuario['id'];
$cor     = cor_valida($usuario['cor']);
$cargo   = cargo_usuario($usuario);
$info    = limites_usuario($usuario);
$agora   = date('Y-m-d H:i');

// Contadores principais em 1 query
$sCont = $pdo->prepare("SELECT
    (SELECT COUNT(*) FROM notas WHERE usuario_id = ?) AS notas,
    (SELECT COUNT(*) FROM pastas WHERE usuario_id = ?) AS pastas,
    (SELECT COUNT(*) FROM lembretes WHERE usuario_id = ?) AS lembretes");
$sCont->execute([$uid, $uid, $uid]);
$contadores   = $sCont->fetch() ?: [];
$qtdNotas     = (int) ($contadores['notas'] ?? 0);
$qtdPastas    = (int) ($contadores['pastas'] ?? 0);
$qtdLembretes = (int) ($contadores['lembretes'] ?? 0);

// 1. Últimas 3 anotações
$sNotas = $pdo->prepare('SELECT n.id, n.titulo, n.atualizado_em, p.nome AS pasta_nome
                         FROM notas n
                         LEFT JOIN pastas p ON p.id = n.pasta_id
                         WHERE n.usuario_id = ?
                         ORDER BY n.atualizado_em DESC
                         LIMIT 3');
$sNotas->execute([$uid]);
$notasRecentes = $sNotas->fetchAll();

// 2. Próximos 3 lembretes pendentes
$sLemb = $pdo->prepare('SELECT l.id, l.titulo, l.data_hora, l.prioridade, l.nota_id, n.titulo AS nota_titulo
                        FROM lembretes l
                        LEFT JOIN notas n ON n.id = l.nota_id AND n.usuario_id = l.usuario_id
                        WHERE l.usuario_id = ? AND l.concluido = 0
                        ORDER BY l.data_hora ASC
                        LIMIT 3');
$sLemb->execute([$uid]);
$proximosLembretes = $sLemb->fetchAll();

// 3. Salas do usuário (próprias e convidadas, até 3)
$sSalas = $pdo->prepare("SELECT s.id, s.nome, s.cor, s.status,
                                (SELECT COUNT(*) FROM sala_quadro q WHERE q.sala_id = s.id AND q.status NOT IN ('concluido', 'arquivado')) AS abertas
                         FROM salas s
                         WHERE s.dono_id = ?
                            OR EXISTS (SELECT 1 FROM sala_membros sm WHERE sm.sala_id = s.id AND sm.usuario_id = ? AND sm.status = 'aceito')
                         ORDER BY abertas DESC, LOWER(s.nome)
                         LIMIT 3");
$sSalas->execute([$uid, $uid]);
$salasResumo = $sSalas->fetchAll();

// 4. Amigos
$amigosPainel = listar_amigos($uid);
$qtdAmigosOnline = 0;
foreach ($amigosPainel as $ap) {
    if ($ap['presenca']['online']) $qtdAmigosOnline++;
}
$amigosResumo = array_slice($amigosPainel, 0, 4);

// 5. Resumo Contábil (apenas Tesoureiro / Admin)
$resumoContabil = null;
if (pode($usuario, 'acesso_contabil')) {
    $mesHoje = date('Y-m');
    $sC = $pdo->prepare("SELECT
        COALESCE(SUM(CASE WHEN tipo = 'receita' THEN valor ELSE 0 END), 0) AS receitas,
        COALESCE(SUM(CASE WHEN tipo = 'despesa' THEN valor ELSE 0 END), 0) AS despesas,
        (SELECT COUNT(*) FROM contabil_fixos WHERE ativo = 1) AS fixos
        FROM contabil_lancamentos
        WHERE data_ref LIKE ?");
    $sC->execute([$mesHoje . '-%']);
    $rc = $sC->fetch() ?: [];
    $rec = (float) ($rc['receitas'] ?? 0);
    $des = (float) ($rc['despesas'] ?? 0);
    $resumoContabil = [
        'receitas' => $rec,
        'despesas' => $des,
        'saldo'    => $rec - $des,
        'fixos'    => (int) ($rc['fixos'] ?? 0),
    ];
}

// 6. Resumo Admin (apenas Admin)
$resumoAdmin = null;
if (pode($usuario, 'painel_admin')) {
    $sA = $pdo->query("SELECT
        (SELECT COUNT(*) FROM usuarios) AS usuarios,
        (SELECT COUNT(*) FROM notas) AS notas,
        (SELECT COUNT(*) FROM salas) AS salas");
    $resumoAdmin = $sA->fetch() ?: ['usuarios' => 0, 'notas' => 0, 'salas' => 0];
}

function brl_home($v) {
    return 'R$ ' . number_format((float) $v, 2, ',', '.');
}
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
        <!-- Banner de perfil -->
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

        <!-- Atalhos rápidos -->
        <section class="home-atalhos" aria-label="Atalhos rápidos">
            <a class="home-atalho" href="anotacoes.php">🗒️ Ir para Notas</a>
            <a class="home-atalho" href="lembretes.php">⏰ Lembretes</a>
            <a class="home-atalho" href="projetos.php?nova=1">➕ Novo projeto</a>
            <a class="home-atalho" href="amigos.php">👥 Amigos</a>
            <?php if ($resumoContabil !== null): ?>
                <a class="home-atalho" href="contabil.php">💰 Contábil</a>
            <?php endif; ?>
            <?php if ($resumoAdmin !== null): ?>
                <a class="home-atalho" href="admin.php">🛡️ Administração</a>
            <?php endif; ?>
            <a class="home-atalho" href="atualizacoes.php">📋 Novidades</a>
        </section>

        <!-- Grade compacta de resumos por categoria -->
        <section class="home-bento">
            <!-- 1. Anotações -->
            <article class="card home-card">
                <div class="home-card-topo">
                    <div>
                        <h2>🗒️ Anotações</h2>
                        <p class="suave"><?= $qtdNotas ?> nota(s) · <?= $qtdPastas ?> pasta(s)</p>
                    </div>
                    <a class="botao secundario home-btn-ir" href="anotacoes.php">Abrir →</a>
                </div>
                <?php if ($notasRecentes): ?>
                    <div class="home-lista">
                        <?php foreach ($notasRecentes as $nr): ?>
                            <a class="home-item" href="anotacoes.php?nota=<?= (int) $nr['id'] ?>">
                                <span class="home-item-tit">📄 <?= e($nr['titulo'] ?: 'Sem título') ?></span>
                                <small class="suave"><?= e($nr['pasta_nome'] ?: 'Raiz') ?> · <?= data_br($nr['atualizado_em']) ?></small>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="suave home-vazio">Nenhuma anotação criada. <a href="anotacoes.php">Criar primeira nota →</a></p>
                <?php endif; ?>
            </article>

            <!-- 2. Lembretes -->
            <article class="card home-card">
                <div class="home-card-topo">
                    <div>
                        <h2>⏰ Próximos lembretes</h2>
                        <p class="suave"><?= count($proximosLembretes) ?> pendente(s) em breve</p>
                    </div>
                    <a class="botao secundario home-btn-ir" href="lembretes.php">Ver todos →</a>
                </div>
                <?php if ($proximosLembretes): ?>
                    <div class="home-lista">
                        <?php foreach ($proximosLembretes as $l):
                            $atr = $l['data_hora'] < $agora;
                            $destL = !empty($l['nota_id']) ? ('anotacoes.php?nota=' . (int) $l['nota_id']) : 'lembretes.php';
                        ?>
                            <a class="home-item<?= $atr ? ' atrasado' : '' ?>" href="<?= $destL ?>">
                                <span class="home-item-tit"><?= $atr ? '⚠️ ' : '🕒 ' ?><?= e($l['titulo']) ?></span>
                                <small class="suave"><?= date('d/m H:i', strtotime($l['data_hora'])) ?></small>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="suave home-vazio">Tudo em dia por aqui. <a href="lembretes.php">Criar lembrete →</a></p>
                <?php endif; ?>
            </article>

            <!-- 3. Salas de Trabalho -->
            <article class="card home-card">
                <div class="home-card-topo">
                    <div>
                        <h2>📁 Projetos</h2>
                        <p class="suave"><?= count($salasResumo) ?> projeto(s) em destaque</p>
                    </div>
                    <a class="botao secundario home-btn-ir" href="projetos.php">Abrir →</a>
                </div>
                <?php if ($salasResumo): ?>
                    <div class="home-lista">
                        <?php foreach ($salasResumo as $sr): ?>
                            <a class="home-item" href="projetos.php?projeto=<?= (int) $sr['id'] ?>">
                                <span class="home-item-tit">
                                    <span class="sala-dot" style="background: <?= e(cor_valida($sr['cor'])) ?>"></span>
                                    <?= e($sr['nome']) ?>
                                </span>
                                <small class="pill"><?= (int) $sr['abertas'] ?> aberta(s)</small>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="suave home-vazio">Você ainda não está em nenhum projeto. <a href="projetos.php?nova=1">Criar projeto →</a></p>
                <?php endif; ?>
            </article>

            <!-- 4. Amigos -->
            <article class="card home-card">
                <div class="home-card-topo">
                    <div>
                        <h2>👥 Amigos</h2>
                        <p class="suave"><?= $qtdAmigosOnline ?> online agora · <?= count($amigosPainel) ?> no total</p>
                    </div>
                    <a class="botao secundario home-btn-ir" href="amigos.php">Ver lista →</a>
                </div>
                <?php if ($amigosResumo): ?>
                    <div class="home-lista">
                        <?php foreach ($amigosResumo as $ap):
                            $on = $ap['presenca']['online'];
                        ?>
                            <a class="home-item" href="perfil.php?id=<?= (int) $ap['id'] ?>">
                                <span class="home-item-tit">
                                    <?= avatar_html($ap, 'mini-av') ?>
                                    <?= e($ap['nome']) ?>
                                </span>
                                <small class="<?= $on ? 'val-pos' : 'suave' ?>"><?= $on ? '● Online' : '○ Offline' ?></small>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="suave home-vazio">Você ainda não adicionou amigos. <a href="amigos.php">Adicionar amigos →</a></p>
                <?php endif; ?>
            </article>

            <!-- 5. Contábil (Tesoureiro / Admin) -->
            <?php if ($resumoContabil !== null): ?>
                <article class="card home-card">
                    <div class="home-card-topo">
                        <div>
                            <h2>💰 Resumo Contábil</h2>
                            <p class="suave">Mês atual · <?= $resumoContabil['fixos'] ?> fixo(s) ativo(s)</p>
                        </div>
                        <a class="botao secundario home-btn-ir" href="contabil.php">Abrir →</a>
                    </div>
                    <div class="home-mini-kpis">
                        <a class="home-kpi" href="contabil.php?filtro=receita">
                            <span>Receitas</span>
                            <strong class="val-pos"><?= brl_home($resumoContabil['receitas']) ?></strong>
                        </a>
                        <a class="home-kpi" href="contabil.php?filtro=despesa">
                            <span>Despesas</span>
                            <strong class="val-neg"><?= brl_home($resumoContabil['despesas']) ?></strong>
                        </a>
                        <a class="home-kpi" href="contabil.php">
                            <span>Saldo</span>
                            <strong class="<?= $resumoContabil['saldo'] >= 0 ? 'val-pos' : 'val-neg' ?>"><?= brl_home($resumoContabil['saldo']) ?></strong>
                        </a>
                    </div>
                </article>
            <?php endif; ?>

            <!-- 6. Administração (Admin) -->
            <?php if ($resumoAdmin !== null): ?>
                <article class="card home-card">
                    <div class="home-card-topo">
                        <div>
                            <h2>🛡️ Administração</h2>
                            <p class="suave">Visão rápida do sistema</p>
                        </div>
                        <a class="botao secundario home-btn-ir" href="admin.php">Gerenciar →</a>
                    </div>
                    <div class="home-mini-kpis">
                        <a class="home-kpi" href="admin.php">
                            <span>Usuários</span>
                            <strong><?= (int) $resumoAdmin['usuarios'] ?></strong>
                        </a>
                        <a class="home-kpi" href="admin.php">
                            <span>Notas</span>
                            <strong><?= (int) $resumoAdmin['notas'] ?></strong>
                        </a>
                        <a class="home-kpi" href="projetos.php">
                            <span>Projetos</span>
                            <strong><?= (int) $resumoAdmin['salas'] ?></strong>
                        </a>
                    </div>
                </article>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
