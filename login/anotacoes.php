<?php
require 'db.php';
require 'markdown.php';
$usuario = exigir_login();
$pagina  = 'anotacoes';
$uid     = (int) $usuario['id'];
$cargo   = cargo_usuario($usuario);
$info    = limites_usuario($usuario);
$erro    = $_SESSION['notas_erro'] ?? '';
$sucesso = $_SESSION['notas_ok'] ?? '';
unset($_SESSION['notas_erro'], $_SESSION['notas_ok']);

// ===== Funções de apoio =====

function pasta_valida($id) {
    global $pdo, $uid;
    $id = (int) $id;
    if (!$id) return null;
    $s = $pdo->prepare('SELECT id FROM pastas WHERE id = ? AND usuario_id = ?');
    $s->execute([$id, $uid]);
    return $s->fetchColumn() ? $id : null;
}

function nota_valida($id) {
    global $pdo, $uid;
    $s = $pdo->prepare('SELECT id FROM notas WHERE id = ? AND usuario_id = ?');
    $s->execute([(int) $id, $uid]);
    return $s->fetchColumn() ? (int) $id : null;
}

function buscar_nota_acessivel($id) {
    global $pdo, $uid;
    $id = (int) $id;
    if (!$id) return null;
    $s = $pdo->prepare("SELECT n.*, u.nome AS dono_nome, u.cor AS dono_cor, u.foto AS dono_foto,
                               nc.permissao AS perm_comp
                        FROM notas n
                        JOIN usuarios u ON u.id = n.usuario_id
                        LEFT JOIN nota_compartilhamentos nc
                               ON nc.nota_id = n.id AND nc.usuario_id = ? AND nc.status = 'aceito'
                        WHERE n.id = ? AND (
                            n.usuario_id = ?
                            OR nc.usuario_id IS NOT NULL
                            OR EXISTS (
                                SELECT 1 FROM sala_quadro sq
                                JOIN salas s ON s.id = sq.sala_id
                                WHERE sq.nota_id = n.id
                                  AND (s.dono_id = ? OR EXISTS (
                                      SELECT 1 FROM sala_membros sm
                                      WHERE sm.sala_id = s.id AND sm.usuario_id = ? AND sm.status = 'aceito'
                                  ))
                            )
                        )");
    $s->execute([$uid, $id, $uid, $uid, $uid]);
    $row = $s->fetch();
    if (!$row) return null;
    $row['eh_dono'] = ((int) $row['usuario_id'] === $uid);
    $row['permissao'] = $row['eh_dono'] ? 'dono' : ($row['perm_comp'] === 'editor' ? 'editor' : 'leitor');
    return $row;
}

function ir($params = []) {
    $params = array_filter($params);
    header('Location: anotacoes.php' . ($params ? '?' . http_build_query($params) : ''));
    exit;
}

// ===== Ações =====

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $voltarNota = buscar_nota_acessivel($_POST['voltar'] ?? 0);
    $voltar = ['nota' => $voltarNota ? (int) $voltarNota['id'] : null];

    if (!csrf_ok()) {
        $erro = 'Sessão expirada. Tente novamente.';
    } else {
        switch ($_POST['acao'] ?? '') {
            case 'nova_pasta':
                $s = $pdo->prepare('SELECT COUNT(*) FROM pastas WHERE usuario_id = ?');
                $s->execute([$uid]);
                $qtdPastasAtual = (int) $s->fetchColumn();
                if ($info['max_pastas'] !== null && $qtdPastasAtual >= $info['max_pastas']) {
                    $_SESSION['notas_erro'] = $info['max_pastas'] === 0
                        ? "Seu cargo ({$info['nome']}) não permite criar pastas."
                        : "Limite de {$info['max_pastas']} pasta(s) atingido para o cargo {$info['nome']}.";
                    ir($voltar);
                }
                $nome = mb_substr(trim($_POST['nome'] ?? '') ?: 'Nova pasta', 0, 60);
                $paiId = pasta_valida($_POST['pai_id'] ?? 0);
                $pdo->prepare('INSERT INTO pastas (usuario_id, nome, pai_id) VALUES (?, ?, ?)')
                    ->execute([$uid, $nome, $paiId]);
                $_SESSION['notas_ok'] = "Pasta \"$nome\" criada!";
                ir($voltar);

            case 'renomear_pasta':
                $id   = pasta_valida($_POST['id'] ?? 0);
                $nome = mb_substr(trim($_POST['nome'] ?? ''), 0, 60);
                if ($id && $nome !== '') {
                    $pdo->prepare('UPDATE pastas SET nome = ? WHERE id = ?')->execute([$nome, $id]);
                    $_SESSION['notas_ok'] = "Pasta renomeada para \"$nome\"!";
                }
                ir($voltar);

            case 'excluir_pasta':
                // O conteúdo da pasta sobe para a pasta de cima (nada é perdido)
                if ($id = pasta_valida($_POST['id'] ?? 0)) {
                    $s = $pdo->prepare('SELECT pai_id FROM pastas WHERE id = ?');
                    $s->execute([$id]);
                    $pai = $s->fetchColumn() ?: null;
                    $pdo->prepare('UPDATE pastas SET pai_id = ? WHERE pai_id = ? AND usuario_id = ?')->execute([$pai, $id, $uid]);
                    $pdo->prepare('UPDATE notas SET pasta_id = ? WHERE pasta_id = ? AND usuario_id = ?')->execute([$pai, $id, $uid]);
                    $pdo->prepare('DELETE FROM pastas WHERE id = ?')->execute([$id]);
                }
                ir($voltar);

            case 'nova_nota':
                $s = $pdo->prepare('SELECT COUNT(*) FROM notas WHERE usuario_id = ?');
                $s->execute([$uid]);
                $qtdNotasAtual = (int) $s->fetchColumn();
                if ($info['max_notas'] !== null && $qtdNotasAtual >= $info['max_notas']) {
                    $_SESSION['notas_erro'] = "Limite de {$info['max_notas']} nota(s) atingido para o cargo {$info['nome']}.";
                    ir($voltar);
                }
                $stmtNova = $pdo->prepare("INSERT INTO notas (usuario_id, pasta_id, titulo, conteudo) VALUES (?, ?, 'Sem título', '') RETURNING id");
                $stmtNova->execute([$uid, pasta_valida($_POST['pasta_id'] ?? 0)]);
                ir(['nota' => (int) $stmtNova->fetchColumn(), 'modo' => 'editar']);

            case 'salvar_nota':
                $notaAlvo = buscar_nota_acessivel($_POST['id'] ?? 0);
                if ($notaAlvo && ($notaAlvo['eh_dono'] || $notaAlvo['permissao'] === 'editor')) {
                    $id = (int) $notaAlvo['id'];
                    $titulo = trim($_POST['titulo'] ?? '') ?: 'Sem título';
                    if ($notaAlvo['eh_dono']) {
                        $pdo->prepare("UPDATE notas SET titulo = ?, conteudo = ?, pasta_id = ?, atualizado_em = " . PG_NOW_UTC . " WHERE id = ?")
                            ->execute([mb_substr($titulo, 0, 120), rtrim($_POST['conteudo'] ?? ''), pasta_valida($_POST['pasta_id'] ?? 0), $id]);
                    } else {
                        $pdo->prepare("UPDATE notas SET titulo = ?, conteudo = ?, atualizado_em = " . PG_NOW_UTC . " WHERE id = ?")
                            ->execute([mb_substr($titulo, 0, 120), rtrim($_POST['conteudo'] ?? ''), $id]);
                    }
                    ir(['nota' => $id, 'modo' => ($_POST['modo'] ?? '') === 'ler' ? '' : 'editar', 'salvo' => 1]);
                }
                $_SESSION['notas_erro'] = 'Você não tem permissão para editar esta anotação.';
                ir($voltar);

            case 'excluir_nota':
                if ($id = nota_valida($_POST['id'] ?? 0)) {
                    $pdo->prepare('DELETE FROM nota_compartilhamentos WHERE nota_id = ?')->execute([$id]);
                    $pdo->prepare('DELETE FROM notas WHERE id = ?')->execute([$id]);
                }
                ir();

            case 'compartilhar_nota':
                $id = nota_valida($_POST['nota_id'] ?? 0);
                if (!$id) {
                    $_SESSION['notas_erro'] = 'Apenas o proprietário pode compartilhar esta anotação.';
                    ir($voltar);
                }
                $alvoTxt = trim($_POST['alvo'] ?? '');
                $perm = ($_POST['permissao'] ?? 'leitor') === 'editor' ? 'editor' : 'leitor';
                if ($alvoTxt === '') {
                    $_SESSION['notas_erro'] = 'Informe o nome ou e-mail do usuário para convidar.';
                    ir(['nota' => $id, 'compartilhar' => 1]);
                }
                $sU = $pdo->prepare('SELECT id, nome FROM usuarios WHERE LOWER(email) = LOWER(?) OR LOWER(nome) = LOWER(?) LIMIT 1');
                $sU->execute([$alvoTxt, $alvoTxt]);
                $conv = $sU->fetch();
                if (!$conv) {
                    $_SESSION['notas_erro'] = "Usuário \"$alvoTxt\" não encontrado.";
                    ir(['nota' => $id, 'compartilhar' => 1]);
                }
                if ((int) $conv['id'] === $uid) {
                    $_SESSION['notas_erro'] = 'Você já é o proprietário desta anotação.';
                    ir(['nota' => $id, 'compartilhar' => 1]);
                }

                $sJa = $pdo->prepare('SELECT status FROM nota_compartilhamentos WHERE nota_id = ? AND usuario_id = ?');
                $sJa->execute([$id, $conv['id']]);
                $stAtual = $sJa->fetchColumn();

                if ($stAtual === 'aceito') {
                    $pdo->prepare('UPDATE nota_compartilhamentos SET permissao = ? WHERE nota_id = ? AND usuario_id = ?')
                        ->execute([$perm, $id, $conv['id']]);
                    $_SESSION['notas_ok'] = "Permissão de {$conv['nome']} atualizada para " . PERMISSOES_NOTA[$perm]['nome'] . '!';
                } else {
                    $pdo->prepare("INSERT INTO nota_compartilhamentos (nota_id, usuario_id, permissao, status, convidado_por, notificado)
                                   VALUES (?, ?, ?, 'pendente', ?, 0)
                                   ON CONFLICT(nota_id, usuario_id) DO UPDATE SET permissao = excluded.permissao, status = 'pendente', convidado_por = excluded.convidado_por, notificado = 0")
                        ->execute([$id, $conv['id'], $perm, $uid]);
                    $_SESSION['notas_ok'] = "Convite enviado para {$conv['nome']} (" . PERMISSOES_NOTA[$perm]['nome'] . '). Aguardando aceitação.';
                }
                ir(['nota' => $id, 'compartilhar' => 1]);

            case 'alterar_permissao_nota':
                $id = nota_valida($_POST['nota_id'] ?? 0);
                $alvoId = (int) ($_POST['usuario_id'] ?? 0);
                $perm = ($_POST['permissao'] ?? 'leitor') === 'editor' ? 'editor' : 'leitor';
                if ($id && $alvoId) {
                    $pdo->prepare('UPDATE nota_compartilhamentos SET permissao = ? WHERE nota_id = ? AND usuario_id = ?')
                        ->execute([$perm, $id, $alvoId]);
                    $_SESSION['notas_ok'] = 'Permissão atualizada!';
                }
                ir(['nota' => $id, 'compartilhar' => 1]);

            case 'remover_compartilhamento':
                $id = nota_valida($_POST['nota_id'] ?? 0);
                $alvoId = (int) ($_POST['usuario_id'] ?? 0);
                if ($id && $alvoId) {
                    $pdo->prepare('DELETE FROM nota_compartilhamentos WHERE nota_id = ? AND usuario_id = ?')
                        ->execute([$id, $alvoId]);
                    $_SESSION['notas_ok'] = 'Acesso removido.';
                }
                ir(['nota' => $id, 'compartilhar' => 1]);

            case 'sair_nota_compartilhada':
                $notaId = (int) ($_POST['nota_id'] ?? 0);
                if ($notaId) {
                    $pdo->prepare('DELETE FROM nota_compartilhamentos WHERE nota_id = ? AND usuario_id = ?')
                        ->execute([$notaId, $uid]);
                    $_SESSION['notas_ok'] = 'Você saiu da anotação compartilhada.';
                }
                ir();
        }
    }
}

// ===== Dados =====

$s = $pdo->prepare('SELECT * FROM pastas WHERE usuario_id = ? ORDER BY LOWER(nome), nome');
$s->execute([$uid]);
$pastas = $s->fetchAll();

$s = $pdo->prepare('SELECT id, titulo, pasta_id, conteudo, atualizado_em FROM notas WHERE usuario_id = ? ORDER BY LOWER(titulo), titulo');
$s->execute([$uid]);
$listaNotas = $s->fetchAll();

// Notas do usuário que estão compartilhadas com outras pessoas
$sComp = $pdo->prepare("SELECT nota_id, COUNT(*) AS qtd FROM nota_compartilhamentos WHERE nota_id IN (SELECT id FROM notas WHERE usuario_id = ?) AND status = 'aceito' GROUP BY nota_id");
$sComp->execute([$uid]);
$compPorNota = [];
foreach ($sComp->fetchAll() as $rc) {
    $compPorNota[(int) $rc['nota_id']] = (int) $rc['qtd'];
}

// Notas compartilhadas comigo (aceitas)
$sComigo = $pdo->prepare("SELECT n.id, n.titulo, n.conteudo, n.atualizado_em, nc.permissao,
                                 u.nome AS dono_nome, u.cor AS dono_cor, u.foto AS dono_foto
                          FROM nota_compartilhamentos nc
                          JOIN notas n ON n.id = nc.nota_id
                          JOIN usuarios u ON u.id = n.usuario_id
                          WHERE nc.usuario_id = ? AND nc.status = 'aceito'
                          ORDER BY n.atualizado_em DESC");
$sComigo->execute([$uid]);
$notasCompartilhadas = $sComigo->fetchAll();

$recentes = $listaNotas;
usort($recentes, function ($a, $b) {
    return strcmp($b['atualizado_em'], $a['atualizado_em']);
});
$recentes = array_slice($recentes, 0, 12);

$pastasPorId = $pastasPorPai = $notasPorPasta = [];
foreach ($pastas as $p) {
    $pastasPorId[$p['id']] = $p;
    $pastasPorPai[(int) $p['pai_id']][] = $p;
}
foreach ($listaNotas as $n) {
    $notasPorPasta[(int) $n['pasta_id']][] = $n;
}

$atual = null;
if (isset($_GET['nota'])) {
    $atual = buscar_nota_acessivel((int) $_GET['nota']);
}
$ehDono     = $atual && !empty($atual['eh_dono']);
$podeEditar = $atual && ($ehDono || $atual['permissao'] === 'editor');
$modo       = ($atual && $podeEditar && ($_GET['modo'] ?? '') === 'editar') ? 'editar' : 'ler';

$visualizacoesNota = [];
if ($atual) {
    $notaAtualId = (int) $atual['id'];
    if (!isset($_GET['salvo'])) {
        $pdo->prepare("INSERT INTO nota_visualizacoes (nota_id, usuario_id, visualizacoes, primeira_vez, ultimo_acesso)
                       VALUES (?, ?, 1, " . PG_NOW_UTC . ", " . PG_NOW_UTC . ")
                       ON CONFLICT (nota_id, usuario_id) DO UPDATE SET
                           visualizacoes = nota_visualizacoes.visualizacoes + 1,
                           ultimo_acesso = EXCLUDED.ultimo_acesso")
            ->execute([$notaAtualId, $uid]);
    }

    $sVisN = $pdo->prepare("SELECT v.usuario_id, v.visualizacoes, v.primeira_vez, v.ultimo_acesso,
                                   u.nome, u.cor, u.foto, u.ultimo_acesso AS user_ultimo_acesso, u.status_online
                            FROM nota_visualizacoes v
                            JOIN usuarios u ON u.id = v.usuario_id
                            WHERE v.nota_id = ?
                            ORDER BY v.ultimo_acesso DESC");
    $sVisN->execute([$notaAtualId]);
    $visualizacoesNota = $sVisN->fetchAll();
}

$compartilhadosNota = [];
$meusAmigos = [];
if ($ehDono) {
    $sM = $pdo->prepare("SELECT nc.usuario_id, nc.permissao, nc.status, nc.criado_em,
                                u.nome, u.email, u.cor, u.foto, u.ultimo_acesso, u.status_online
                         FROM nota_compartilhamentos nc
                         JOIN usuarios u ON u.id = nc.usuario_id
                         WHERE nc.nota_id = ?
                         ORDER BY CASE WHEN nc.status = 'aceito' THEN 0 ELSE 1 END, LOWER(u.nome), u.nome");
    $sM->execute([(int) $atual['id']]);
    $compartilhadosNota = $sM->fetchAll();
    $meusAmigos = listar_amigos($uid);
}

// Caminho de pastas até a nota atual (para abrir na árvore e mostrar no topo)
$caminho = [];
$abertas = [];
if ($atual && $ehDono) {
    $pid = (int) $atual['pasta_id'];
    while ($pid && isset($pastasPorId[$pid]) && !isset($abertas[$pid])) {
        $abertas[$pid] = true;
        array_unshift($caminho, $pastasPorId[$pid]['nome']);
        $pid = (int) $pastasPorId[$pid]['pai_id'];
    }
}

// Desenha a árvore de pastas/notas recursivamente
function arvore($pai = 0) {
    global $pastasPorPai, $notasPorPasta, $atual, $abertas, $compPorNota;
    $html = '<ul class="arvore">';

    foreach ($pastasPorPai[$pai] ?? [] as $p) {
        $id   = (int) $p['id'];
        $nome = e($p['nome']);
        $qtd  = count($notasPorPasta[$id] ?? []);
        $html .= '<li class="arvore-pasta"><details data-pasta="' . $id . '"' . (isset($abertas[$id]) ? ' open data-forcar="1"' : '') . '>'
              .  '<summary title="' . $nome . '"><span class="pasta-nome">' . $nome . '</span>'
              .  ($qtd ? '<span class="qtd">' . $qtd . '</span>' : '')
              .  '<span class="pasta-acoes">'
              .  '<button type="button" class="mini" data-acao="nova-nota" data-pasta="' . $id . '" title="Nova nota aqui">＋📄</button>'
              .  '<button type="button" class="mini" data-acao="nova-pasta" data-pasta="' . $id . '" title="Nova subpasta">＋📁</button>'
              .  '<button type="button" class="mini" data-acao="renomear-pasta" data-pasta="' . $id . '" data-nome="' . $nome . '" title="Renomear">✏️</button>'
              .  '<button type="button" class="mini" data-acao="excluir-pasta" data-pasta="' . $id . '" data-nome="' . $nome . '" title="Excluir pasta">🗑️</button>'
              .  '</span></summary>'
              .  arvore($id)
              .  '</details></li>';
    }

    foreach ($notasPorPasta[$pai] ?? [] as $n) {
        $ativo = $atual && $atual['id'] == $n['id'];
        $temComp = !empty($compPorNota[(int) $n['id']]);
        $html .= '<li class="arvore-nota' . ($ativo ? ' ativo' : '') . '">'
              .  '<a href="anotacoes.php?nota=' . (int) $n['id'] . '">📄 <span>' . e($n['titulo'] ?: 'Sem título') . '</span>'
              .  ($temComp ? '<span class="nota-comp-ico" title="Compartilhada com ' . $compPorNota[(int) $n['id']] . ' pessoa(s)">🤝</span>' : '')
              .  '</a></li>';
    }

    return $html . '</ul>';
}

// Opções do seletor de pasta (com recuo para subpastas)
function opcoes_pastas($pai = 0, $nivel = 0) {
    global $pastasPorPai, $atual;
    $html = '';
    foreach ($pastasPorPai[$pai] ?? [] as $p) {
        $sel = $atual && $atual['pasta_id'] == $p['id'] ? ' selected' : '';
        $html .= '<option value="' . (int) $p['id'] . '"' . $sel . '>' . str_repeat('&nbsp;&nbsp;&nbsp;', $nivel) . '📁 ' . e($p['nome']) . '</option>';
        $html .= opcoes_pastas($p['id'], $nivel + 1);
    }
    return $html;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $atual ? e($atual['titulo']) . ' · ' : '' ?>Anotações · GS Group</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
    <script src="theme.js"></script>
</head>
<body class="app tela-cheia">
    <?php include 'nav.php'; ?>

    <main class="notas-layout">
        <!-- ===== Barra lateral: pastas e arquivos ===== -->
        <aside class="lateral">
            <div class="notas-subtabs">
                <a href="anotacoes.php" class="ativo">🗒️ Notas</a>
                <a href="lembretes.php">⏰ Lembretes<?php if (!empty($lembUrgentes)): ?> <span class="badge-alerta"><?= (int) $lembUrgentes ?></span><?php endif; ?></a>
            </div>
            <div class="lateral-topo">
                <span class="lateral-titulo">Explorador</span>
                <span class="lateral-acoes">
                    <button type="button" class="mini" data-acao="nova-nota" data-pasta="" title="Nova nota na raiz">＋📄</button>
                    <button type="button" class="mini" data-acao="nova-pasta" data-pasta="" title="Nova pasta na raiz">＋📁</button>
                </span>
            </div>
            <input type="search" id="busca-notas" class="busca-notas" placeholder="🔍 Filtrar...">

            <nav class="arvore-wrap">
                <?php if (!$pastas && !$listaNotas && !$notasCompartilhadas): ?>
                    <p class="lateral-vazia">Nada por aqui ainda.<br>Crie uma pasta ou uma nota ↑</p>
                <?php else: ?>
                    <?php if ($pastas || $listaNotas): ?>
                        <?= arvore() ?>
                    <?php endif; ?>

                    <?php if ($notasCompartilhadas): ?>
                        <div class="arvore-secao-comp">
                            <p class="arvore-secao-tit">🤝 Compartilhadas comigo (<?= count($notasCompartilhadas) ?>)</p>
                            <ul class="arvore">
                                <?php foreach ($notasCompartilhadas as $nc):
                                    $ativoNc = $atual && (int) $atual['id'] === (int) $nc['id'];
                                    $icoP = $nc['permissao'] === 'editor' ? '✏️' : '👀';
                                ?>
                                    <li class="arvore-nota<?= $ativoNc ? ' ativo' : '' ?>">
                                        <a href="anotacoes.php?nota=<?= (int) $nc['id'] ?>" title="De <?= e($nc['dono_nome']) ?> (<?= e(PERMISSOES_NOTA[$nc['permissao']]['nome'] ?? 'Leitor') ?>)">
                                            <?= $icoP ?> <span><?= e($nc['titulo'] ?: 'Sem título') ?></span>
                                            <small class="nota-dono-mini"><?= e($nc['dono_nome']) ?></small>
                                        </a>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </nav>

            <div class="lateral-rodape">
                <div class="cota-topo">
                    <?= selos_cargos($usuario) ?>
                    <span class="suave">Nível <?= $info['nivel'] ?></span>
                </div>
                <div class="cota-linha">
                    <span>📄 <?= texto_limite(count($listaNotas), $info['max_notas']) ?> notas</span>
                    <span>📁 <?= texto_limite(count($pastas), $info['max_pastas']) ?> pastas</span>
                </div>
            </div>
        </aside>

        <!-- ===== Área central: leitura / edição ===== -->
        <section class="editor-area">
            <?php if ($erro): ?><p class="msg erro"><?= e($erro) ?></p><?php endif; ?>
            <?php if ($sucesso): ?><p class="msg ok"><?= e($sucesso) ?></p><?php endif; ?>

            <?php if (!$atual): ?>
                <div class="notas-inicio">
                    <div class="notas-inicio-topo">
                        <div>
                            <h1>🗒️ Suas anotações</h1>
                            <p class="suave">
                                <?= count($listaNotas) ?> nota(s) organizada(s) em <?= count($pastas) ?> pasta(s). Selecione no explorador ou comece uma nova.
                            </p>
                        </div>
                        <div class="acoes">
                            <button type="button" data-acao="nova-nota" data-pasta="">📄 Nova nota</button>
                            <button type="button" class="botao secundario" data-acao="nova-pasta" data-pasta="">📁 Nova pasta</button>
                        </div>
                    </div>

                    <?php if ($recentes): ?>
                        <div>
                            <p class="notas-secao-titulo">Atualizadas recentemente</p>
                            <div class="notas-grade">
                                <?php foreach ($recentes as $r):
                                    $nomePasta = ($r['pasta_id'] && isset($pastasPorId[$r['pasta_id']]))
                                        ? $pastasPorId[$r['pasta_id']]['nome']
                                        : 'Raiz';
                                    $resumo = trim(preg_replace('/[#*`>_~\[\]]+/', '', $r['conteudo']));
                                ?>
                                    <a class="nota-card" href="anotacoes.php?nota=<?= (int) $r['id'] ?>">
                                        <h3>📄 <?= e($r['titulo'] ?: 'Sem título') ?></h3>
                                        <p><?= $resumo !== '' ? e(mb_substr($resumo, 0, 140)) : '<em>Nota vazia...</em>' ?></p>
                                        <footer>
                                            <span>📁 <?= e($nomePasta) ?></span>
                                            <span><?= data_br($r['atualizado_em']) ?></span>
                                        </footer>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="nota-vazio-box">
                            <div style="font-size: 2.5rem">✨</div>
                            <p><strong>Seu espaço de anotações está pronto.</strong></p>
                            <p>Crie pastas na barra lateral para organizar por assunto e escreva usando Markdown.</p>
                        </div>
                    <?php endif; ?>

                    <?php if ($notasCompartilhadas): ?>
                        <div>
                            <p class="notas-secao-titulo">🤝 Compartilhadas comigo</p>
                            <div class="notas-grade">
                                <?php foreach ($notasCompartilhadas as $nc):
                                    $resumoNc = trim(preg_replace('/[#*`>_~\[\]]+/', '', $nc['conteudo']));
                                ?>
                                    <a class="nota-card" href="anotacoes.php?nota=<?= (int) $nc['id'] ?>">
                                        <h3>📄 <?= e($nc['titulo'] ?: 'Sem título') ?></h3>
                                        <p><?= $resumoNc !== '' ? e(mb_substr($resumoNc, 0, 140)) : '<em>Nota vazia...</em>' ?></p>
                                        <footer>
                                            <span>👤 <?= e($nc['dono_nome']) ?> · <?= $nc['permissao'] === 'editor' ? '✏️ Editor' : '👀 Leitor' ?></span>
                                            <span><?= data_br($nc['atualizado_em']) ?></span>
                                        </footer>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

            <?php elseif ($modo === 'ler'): ?>
                <div class="doc-barra">
                    <?php if ($ehDono): ?>
                        <span class="trilha">📁 <?= $caminho ? e(implode(' / ', $caminho)) : 'Raiz' ?></span>
                    <?php else: ?>
                        <span class="trilha">🤝 Compartilhada por <strong><?= e($atual['dono_nome']) ?></strong> <?= selo_permissao_nota($atual['permissao']) ?></span>
                    <?php endif; ?>
                    <span class="doc-acoes">
                        <?php if (isset($_GET['salvo'])): ?><span class="status ok-txt" id="status">✔ Salvo</span><?php endif; ?>
                        <button type="button" class="btn-vistos" id="btn-abrir-vistos-nota" title="Ver quem visualizou esta anotação">
                            👁️ <span><?= count($visualizacoesNota) ?></span>
                        </button>
                        <details class="export-menu" id="export-menu">
                            <summary class="botao secundario" title="Exportar esta anotação para o computador">⬇️ Exportar ▾</summary>
                            <div class="export-lista">
                                <a href="exportar_nota.php?nota=<?= (int) $atual['id'] ?>&amp;formato=pdf" target="_blank" rel="noopener">📕 Salvar como PDF</a>
                                <a href="exportar_nota.php?nota=<?= (int) $atual['id'] ?>&amp;formato=doc">📘 Documento Word (.doc)</a>
                                <a href="exportar_nota.php?nota=<?= (int) $atual['id'] ?>&amp;formato=md">📝 Markdown (.md)</a>
                                <a href="exportar_nota.php?nota=<?= (int) $atual['id'] ?>&amp;formato=txt">📄 Texto simples (.txt)</a>
                                <a href="exportar_nota.php?nota=<?= (int) $atual['id'] ?>&amp;formato=html">🌐 Página HTML (.html)</a>
                            </div>
                        </details>
                        <?php if ($ehDono):
                            $qtdCompAtual = count(array_filter($compartilhadosNota, function ($x) { return $x['status'] === 'aceito'; }));
                        ?>
                            <button type="button" class="botao secundario" id="btn-abrir-compartilhar" title="Compartilhar esta anotação por convite">
                                🤝 Compartilhar<?php if ($qtdCompAtual > 0): ?> <span class="badge-suave"><?= $qtdCompAtual ?></span><?php endif; ?>
                            </button>
                            <a class="botao secundario" href="lembretes.php?nota=<?= (int) $atual['id'] ?>" title="Criar lembrete para esta nota">⏰ Lembrete</a>
                            <a class="botao" href="anotacoes.php?nota=<?= (int) $atual['id'] ?>&amp;modo=editar">✏️ Editar</a>
                            <button type="button" class="botao secundario" data-acao="excluir-nota" data-nota="<?= (int) $atual['id'] ?>" title="Excluir nota">🗑️</button>
                        <?php else: ?>
                            <?php if ($podeEditar): ?>
                                <a class="botao" href="anotacoes.php?nota=<?= (int) $atual['id'] ?>&amp;modo=editar">✏️ Editar</a>
                            <?php endif; ?>
                            <button type="button" class="botao secundario" data-acao="sair-nota" data-nota="<?= (int) $atual['id'] ?>" title="Remover esta anotação da sua lista">🚪 Sair</button>
                        <?php endif; ?>
                    </span>
                </div>
                <article class="documento leitura" id="leitura" <?= $podeEditar ? 'title="Clique duas vezes para editar"' : '' ?>>
                    <h1 class="doc-titulo"><?= e($atual['titulo']) ?></h1>
                    <p class="doc-meta">
                        Atualizado em <?= data_br($atual['atualizado_em']) ?>
                        · 👁️ <?= count($visualizacoesNota) ?> <?= count($visualizacoesNota) === 1 ? 'visualização' : 'visualizações' ?>
                        <?php if (!$ehDono): ?>
                            · Proprietário: <strong><?= e($atual['dono_nome']) ?></strong>
                        <?php endif; ?>
                    </p>
                    <?php if (trim($atual['conteudo']) === ''): ?>
                        <p class="suave"><em><?= $podeEditar ? 'Nota vazia. Clique em “Editar” para escrever.' : 'Nota vazia.' ?></em></p>
                    <?php else: ?>
                        <?= markdown($atual['conteudo']) ?>
                    <?php endif; ?>
                </article>

            <?php else: ?>
                <form class="documento edicao" method="post" id="form-nota">
                    <?= csrf_campo() ?>
                    <input type="hidden" name="acao" value="salvar_nota">
                    <input type="hidden" name="id" value="<?= (int) $atual['id'] ?>">

                    <div class="doc-barra">
                        <?php if ($ehDono): ?>
                            <label class="trilha">📁
                                <select name="pasta_id" title="Mover para pasta">
                                    <option value="">Raiz</option>
                                    <?= opcoes_pastas() ?>
                                </select>
                            </label>
                        <?php else: ?>
                            <span class="trilha">🤝 Editando nota de <strong><?= e($atual['dono_nome']) ?></strong> <?= selo_permissao_nota($atual['permissao']) ?></span>
                        <?php endif; ?>
                        <span class="doc-acoes">
                            <span class="status" id="status"><?= isset($_GET['salvo']) ? '✔ Salvo' : '' ?></span>
                            <button type="button" class="btn-vistos" id="btn-abrir-vistos-nota" title="Ver quem visualizou esta anotação">
                                👁️ <span><?= count($visualizacoesNota) ?></span>
                            </button>
                            <button type="submit" name="modo" value="ler" class="botao secundario" title="Salvar e ler">👁️ Ler</button>
                            <button type="submit" name="modo" value="editar" id="btn-salvar" title="Salvar (Ctrl+S)">💾 Salvar</button>
                        </span>
                    </div>

                    <div class="md-toolbar" aria-label="Formatação">
                        <button type="button" class="md-btn" data-md="h1" title="Título 1">H1</button>
                        <button type="button" class="md-btn" data-md="h2" title="Título 2">H2</button>
                        <span class="md-sep"></span>
                        <button type="button" class="md-btn" data-md="bold" title="Negrito"><strong>B</strong></button>
                        <button type="button" class="md-btn" data-md="italic" title="Itálico"><em>I</em></button>
                        <button type="button" class="md-btn" data-md="code" title="Código inline">&lt;/&gt;</button>
                        <span class="md-sep"></span>
                        <button type="button" class="md-btn" data-md="list" title="Lista">• Lista</button>
                        <button type="button" class="md-btn" data-md="task" title="Lista de tarefas">☑ Tarefa</button>
                        <button type="button" class="md-btn" data-md="quote" title="Citação">❝ Citação</button>
                        <button type="button" class="md-btn" data-md="link" title="Link">🔗 Link</button>
                    </div>

                    <div class="edicao-corpo">
                        <input type="text" name="titulo" class="titulo-input" placeholder="Título da anotação..." maxlength="120"
                               value="<?= e($atual['titulo']) ?>" <?= $atual['conteudo'] === '' ? 'autofocus' : '' ?>>
                        <textarea name="conteudo" id="conteudo" class="texto-input" spellcheck="true"
                                  placeholder="Comece a escrever...&#10;&#10;Dica: use a barra acima ou Markdown (# Título, **negrito**, *itálico*, - listas, - [ ] tarefas, `código`)"><?= e($atual['conteudo']) ?></textarea>
                    </div>

                    <div class="editor-rodape">
                        <span id="contador">0 palavras · 0 caracteres</span>
                        <span>Markdown · <kbd>Ctrl</kbd>+<kbd>S</kbd> salvar · <kbd>Tab</kbd> recuar</span>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    </main>

    <!-- Modal de compartilhamento da anotação (somente proprietário) -->
    <?php if ($ehDono):
        $idsJaCompartilhados = [];
        foreach ($compartilhadosNota as $cm) {
            $idsJaCompartilhados[(int) $cm['usuario_id']] = true;
        }
        $amigosSugestao = array_filter($meusAmigos, function ($am) use ($idsJaCompartilhados) {
            return !isset($idsJaCompartilhados[(int) $am['id']]);
        });
    ?>
    <div id="comp-overlay" class="modal-overlay" hidden>
        <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="comp-titulo">
            <div class="modal-topo">
                <h2 id="comp-titulo">🤝 Compartilhar anotação</h2>
                <button type="button" class="mini" id="btn-fechar-comp" title="Fechar">✕</button>
            </div>

            <div class="modal-corpo">
                <p class="suave" style="font-size: .88rem">
                    Envie um convite para outro usuário visualizar ou editar <strong><?= e($atual['titulo'] ?: 'Sem título') ?></strong>. O acesso só é liberado após o convidado aceitar.
                </p>

                <form method="post" class="comp-form">
                    <?= csrf_campo() ?>
                    <input type="hidden" name="acao" value="compartilhar_nota">
                    <input type="hidden" name="nota_id" value="<?= (int) $atual['id'] ?>">
                    <div class="comp-form-linha">
                        <input type="text" name="alvo" id="comp-alvo-input" list="lista-amigos-dl" placeholder="Nome ou e-mail do usuário..." required>
                        <datalist id="lista-amigos-dl">
                            <?php foreach ($meusAmigos as $am): ?>
                                <option value="<?= e($am['email']) ?>"><?= e($am['nome']) ?> (<?= $am['presenca']['online'] ? 'Online' : e($am['presenca']['texto']) ?>)</option>
                            <?php endforeach; ?>
                        </datalist>
                        <select name="permissao" title="Permissão do convidado">
                            <option value="leitor">👀 Leitor</option>
                            <option value="editor">✏️ Editor</option>
                        </select>
                        <button type="submit">Convidar</button>
                    </div>
                </form>

                <?php if ($amigosSugestao): ?>
                    <div class="comp-amigos-atalho">
                        <span class="suave" style="font-size: .78rem; font-weight: 600">Convidar amigo rapidamente:</span>
                        <div class="comp-chips">
                            <?php foreach (array_slice($amigosSugestao, 0, 8) as $am): ?>
                                <button type="button" class="comp-chip" data-amigo-email="<?= e($am['email']) ?>" title="<?= e($am['presenca']['texto']) ?>">
                                    <span class="presenca-dot-mini <?= $am['presenca']['online'] ? 'online' : 'offline' ?>"></span>
                                    <?= e($am['nome']) ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="comp-lista-wrap">
                    <p class="notif-secao-tit">Pessoas com acesso e convites (<?= count($compartilhadosNota) ?>)</p>
                    <?php if (!$compartilhadosNota): ?>
                        <p class="suave" style="font-size: .86rem; padding: 10px 0">Esta anotação ainda é privada (somente você tem acesso).</p>
                    <?php else: ?>
                        <div class="comp-lista">
                            <?php foreach ($compartilhadosNota as $cm):
                                $presCm = status_presenca($cm['ultimo_acesso'], $cm['status_online']);
                            ?>
                                <div class="comp-item">
                                    <div class="amigo-esq">
                                        <span class="avatar-presenca">
                                            <?= avatar_html($cm) ?>
                                            <span class="presenca-dot <?= $presCm['online'] ? 'online' : 'offline' ?>" title="<?= e($presCm['texto']) ?>"></span>
                                        </span>
                                        <div class="amigo-dados">
                                            <strong><?= e($cm['nome']) ?></strong>
                                            <span class="suave" style="font-size: .78rem">
                                                <?= $cm['status'] === 'pendente' ? '⏳ Convite pendente' : '✅ Acesso ativo' ?> · <?= e($presCm['texto']) ?>
                                            </span>
                                        </div>
                                    </div>
                                    <div class="comp-item-acoes">
                                        <?php if ($cm['status'] === 'aceito'): ?>
                                            <form method="post">
                                                <?= csrf_campo() ?>
                                                <input type="hidden" name="acao" value="alterar_permissao_nota">
                                                <input type="hidden" name="nota_id" value="<?= (int) $atual['id'] ?>">
                                                <input type="hidden" name="usuario_id" value="<?= (int) $cm['usuario_id'] ?>">
                                                <select name="permissao" onchange="this.form.submit()" class="comp-select-mini" title="Alterar permissão">
                                                    <option value="leitor" <?= $cm['permissao'] === 'leitor' ? 'selected' : '' ?>>👀 Leitor</option>
                                                    <option value="editor" <?= $cm['permissao'] === 'editor' ? 'selected' : '' ?>>✏️ Editor</option>
                                                </select>
                                            </form>
                                        <?php else: ?>
                                            <?= selo_permissao_nota($cm['permissao']) ?>
                                        <?php endif; ?>
                                        <form method="post" onsubmit="return confirm('<?= $cm['status'] === 'pendente' ? 'Cancelar convite para ' : 'Remover acesso de ' ?><?= e($cm['nome']) ?>?')">
                                            <?= csrf_campo() ?>
                                            <input type="hidden" name="acao" value="remover_compartilhamento">
                                            <input type="hidden" name="nota_id" value="<?= (int) $atual['id'] ?>">
                                            <input type="hidden" name="usuario_id" value="<?= (int) $cm['usuario_id'] ?>">
                                            <button type="submit" class="mini" title="<?= $cm['status'] === 'pendente' ? 'Cancelar convite' : 'Remover acesso' ?>">✕</button>
                                        </form>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Modal: Quem visualizou esta anotação -->
    <?php if ($atual): ?>
    <div id="vistos-nota-overlay" class="modal-overlay" hidden>
        <div class="modal-box" style="max-width: 460px" role="dialog" aria-modal="true" aria-labelledby="vistos-nota-titulo">
            <div class="modal-topo">
                <h2 id="vistos-nota-titulo">👁️ Quem visualizou (<?= count($visualizacoesNota) ?>)</h2>
                <button type="button" class="mini" id="btn-fechar-vistos-nota" title="Fechar">✕</button>
            </div>
            <div class="modal-corpo">
                <?php if (!$visualizacoesNota): ?>
                    <p class="suave" style="text-align: center; padding: 18px 0">Nenhuma visualização registrada ainda.</p>
                <?php else: ?>
                    <div class="vistos-lista">
                        <?php foreach ($visualizacoesNota as $vn):
                            $presVn = status_presenca($vn['user_ultimo_acesso'], $vn['status_online']);
                            $ehDonoVn = (int) $vn['usuario_id'] === (int) $atual['usuario_id'];
                            $ehEuVn = (int) $vn['usuario_id'] === $uid;
                        ?>
                            <div class="visto-item">
                                <div class="amigo-esq">
                                    <span class="avatar-presenca">
                                        <?= avatar_html($vn, 'mini-av') ?>
                                        <span class="presenca-dot <?= $presVn['online'] ? 'online' : 'offline' ?>" title="<?= e($presVn['texto']) ?>"></span>
                                    </span>
                                    <div class="amigo-dados">
                                        <strong>
                                            <?= e($vn['nome']) ?>
                                            <?php if ($ehDonoVn): ?><small class="suave">(proprietário)</small><?php elseif ($ehEuVn): ?><small class="suave">(você)</small><?php endif; ?>
                                        </strong>
                                        <span class="visto-meta">
                                            <?= (int) $vn['visualizacoes'] ?> <?= (int) $vn['visualizacoes'] === 1 ? 'visualização' : 'visualizações' ?> · último acesso em <?= data_br($vn['ultimo_acesso']) ?>
                                        </span>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Modal para criar ou renomear pasta (funciona no navegador e no App Desktop) -->
    <div id="pasta-overlay" class="modal-overlay" hidden>
        <div class="modal-box" style="max-width: 420px" role="dialog" aria-modal="true" aria-labelledby="pasta-modal-titulo">
            <div class="modal-topo">
                <h2 id="pasta-modal-titulo">📁 Nova pasta</h2>
                <button type="button" class="mini" id="btn-fechar-pasta" title="Fechar">✕</button>
            </div>
            <form method="post" class="modal-corpo" id="form-pasta-modal">
                <?= csrf_campo() ?>
                <input type="hidden" name="acao" id="pasta-modal-acao" value="nova_pasta">
                <input type="hidden" name="pai_id" id="pasta-modal-pai" value="">
                <input type="hidden" name="id" id="pasta-modal-id" value="">
                <input type="hidden" name="voltar" value="<?= $atual ? (int) $atual['id'] : '' ?>">
                <label>Nome da pasta
                    <input type="text" name="nome" id="pasta-modal-nome" maxlength="60" placeholder="Ex.: Estudos, Trabalho, Ideias..." required>
                </label>
                <div style="display: flex; gap: 8px; justify-content: flex-end">
                    <button type="button" class="botao secundario" id="btn-cancelar-pasta">Cancelar</button>
                    <button type="submit" id="btn-confirmar-pasta">Criar pasta</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Formulário oculto usado pelos botões da árvore -->
    <form method="post" id="form-acao" hidden><?= csrf_campo() ?></form>

    <script>
    (function () {
        var notaAtual = <?= $atual ? (int) $atual['id'] : 0 ?>;
        var podeEditar = <?= $podeEditar ? 'true' : 'false' ?>;
        var sujo = false;
        var formAcao = document.getElementById('form-acao');

        function enviar(dados) {
            if (sujo && !confirm('Há alterações não salvas. Continuar mesmo assim?')) return;
            formAcao.querySelectorAll('.extra').forEach(function (x) { x.remove(); });
            dados.voltar = notaAtual;
            Object.keys(dados).forEach(function (k) {
                var i = document.createElement('input');
                i.type = 'hidden'; i.name = k; i.value = dados[k] == null ? '' : dados[k]; i.className = 'extra';
                formAcao.appendChild(i);
            });
            sujo = false;
            formAcao.submit();
        }

        // Botões de ação (árvore, boas-vindas, excluir)
        document.addEventListener('click', function (e) {
            var b = e.target.closest('[data-acao]');
            if (!b) return;
            e.preventDefault();
            e.stopPropagation();
            var pasta = b.dataset.pasta || '';
            var nome;
            switch (b.dataset.acao) {
                case 'nova-nota':
                    enviar({ acao: 'nova_nota', pasta_id: pasta });
                    break;
                case 'nova-pasta':
                    abrirModalPasta('nova_pasta', pasta, '');
                    break;
                case 'renomear-pasta':
                    abrirModalPasta('renomear_pasta', pasta, b.dataset.nome || '');
                    break;
                case 'excluir-pasta':
                    if (confirm('Excluir a pasta "' + b.dataset.nome + '"?\nAs notas e subpastas dentro dela serão movidas para a pasta de cima.'))
                        enviar({ acao: 'excluir_pasta', id: pasta });
                    break;
                case 'excluir-nota':
                    if (confirm('Excluir esta nota? Isso não pode ser desfeito.'))
                        enviar({ acao: 'excluir_nota', id: b.dataset.nota });
                    break;
                case 'sair-nota':
                    if (confirm('Remover esta anotação compartilhada da sua lista?'))
                        enviar({ acao: 'sair_nota_compartilhada', nota_id: b.dataset.nota });
                    break;
            }
        });

        // Modal de criar / renomear pasta
        var pastaOverlay  = document.getElementById('pasta-overlay');
        var pastaTitulo   = document.getElementById('pasta-modal-titulo');
        var pastaAcao     = document.getElementById('pasta-modal-acao');
        var pastaPai      = document.getElementById('pasta-modal-pai');
        var pastaId       = document.getElementById('pasta-modal-id');
        var pastaNome     = document.getElementById('pasta-modal-nome');
        var pastaBtnOk    = document.getElementById('btn-confirmar-pasta');
        var pastaForm     = document.getElementById('form-pasta-modal');

        function abrirModalPasta(acao, idOuPai, nomeInicial) {
            if (!pastaOverlay) return;
            if (sujo && !confirm('Há alterações não salvas. Continuar mesmo assim?')) return;
            pastaAcao.value = acao;
            if (acao === 'nova_pasta') {
                pastaTitulo.textContent = idOuPai ? '📁 Nova subpasta' : '📁 Nova pasta';
                pastaBtnOk.textContent = 'Criar pasta';
                pastaPai.value = idOuPai || '';
                pastaId.value = '';
                pastaNome.value = '';
            } else {
                pastaTitulo.textContent = '✏️ Renomear pasta';
                pastaBtnOk.textContent = 'Salvar nome';
                pastaPai.value = '';
                pastaId.value = idOuPai || '';
                pastaNome.value = nomeInicial || '';
            }
            pastaOverlay.hidden = false;
            setTimeout(function () {
                pastaNome.focus();
                pastaNome.select();
            }, 40);
        }

        function fecharModalPasta() {
            if (pastaOverlay) pastaOverlay.hidden = true;
        }

        if (pastaOverlay) {
            var btnFecharP = document.getElementById('btn-fechar-pasta');
            var btnCancelarP = document.getElementById('btn-cancelar-pasta');
            if (btnFecharP) btnFecharP.addEventListener('click', fecharModalPasta);
            if (btnCancelarP) btnCancelarP.addEventListener('click', fecharModalPasta);
            pastaOverlay.addEventListener('click', function (e) {
                if (e.target === pastaOverlay) fecharModalPasta();
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && !pastaOverlay.hidden) fecharModalPasta();
            });
            if (pastaForm) {
                pastaForm.addEventListener('submit', function () {
                    sujo = false;
                    // Se criou subpasta, garante que a pasta pai fique aberta ao recarregar
                    if (pastaAcao.value === 'nova_pasta' && pastaPai.value) {
                        abertas.add(String(pastaPai.value));
                        localStorage.setItem(CHAVE, JSON.stringify(Array.from(abertas)));
                    }
                });
            }
        }

        // Fecha o menu de exportação ao clicar fora ou escolher um formato
        var exportMenu = document.getElementById('export-menu');
        if (exportMenu) {
            document.addEventListener('click', function (e) {
                if (exportMenu.open && !exportMenu.contains(e.target)) {
                    exportMenu.open = false;
                }
            });
            exportMenu.querySelectorAll('a').forEach(function (link) {
                link.addEventListener('click', function () {
                    exportMenu.open = false;
                });
            });
        }

        // Modal de compartilhamento
        var compOverlay = document.getElementById('comp-overlay');
        var btnAbrirComp = document.getElementById('btn-abrir-compartilhar');
        var btnFecharComp = document.getElementById('btn-fechar-comp');
        var compAlvoInput = document.getElementById('comp-alvo-input');

        function toggleCompModal(abrir) {
            if (!compOverlay) return;
            compOverlay.hidden = !abrir;
            if (abrir && compAlvoInput) setTimeout(function () { compAlvoInput.focus(); }, 50);
        }

        if (btnAbrirComp) btnAbrirComp.addEventListener('click', function () { toggleCompModal(true); });
        if (btnFecharComp) btnFecharComp.addEventListener('click', function () { toggleCompModal(false); });
        if (compOverlay) {
            compOverlay.addEventListener('click', function (e) {
                if (e.target === compOverlay) toggleCompModal(false);
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && !compOverlay.hidden) toggleCompModal(false);
            });
            if (location.search.indexOf('compartilhar=1') !== -1) {
                toggleCompModal(true);
                history.replaceState(null, '', location.href.replace(/&compartilhar=1/, ''));
            }
        }
        document.querySelectorAll('[data-amigo-email]').forEach(function (chip) {
            chip.addEventListener('click', function () {
                if (compAlvoInput) {
                    compAlvoInput.value = chip.dataset.amigoEmail;
                    compAlvoInput.focus();
                }
            });
        });

        // Lembra quais pastas estão abertas
        var CHAVE = 'pastasAbertas';
        var abertas = new Set(JSON.parse(localStorage.getItem(CHAVE) || '[]'));
        var buscando = false;
        var detalhes = Array.prototype.slice.call(document.querySelectorAll('details[data-pasta]'));

        detalhes.forEach(function (d) {
            if (abertas.has(d.dataset.pasta)) d.open = true;
            d.addEventListener('toggle', function () {
                if (buscando) return;
                if (d.open) abertas.add(d.dataset.pasta); else abertas.delete(d.dataset.pasta);
                localStorage.setItem(CHAVE, JSON.stringify(Array.from(abertas)));
            });
        });

        // Filtro da barra lateral
        var busca = document.getElementById('busca-notas');
        busca.addEventListener('input', function () {
            var q = busca.value.trim().toLowerCase();
            buscando = q !== '';
            document.querySelectorAll('.arvore-nota').forEach(function (li) {
                li.hidden = buscando && li.textContent.toLowerCase().indexOf(q) === -1;
            });
            detalhes.slice().reverse().forEach(function (d) {   // de dentro para fora
                var li = d.parentElement;
                if (!buscando) {
                    li.hidden = false;
                    d.open = abertas.has(d.dataset.pasta) || !!d.dataset.forcar;
                    return;
                }
                var nomeOk = d.querySelector('.pasta-nome').textContent.toLowerCase().indexOf(q) !== -1;
                var temFilho = d.querySelector(':scope > ul > li:not([hidden])');
                li.hidden = !(nomeOk || temFilho);
                d.open = true;
            });
        });

        // Status "Salvo" some sozinho e limpa a URL
        var status = document.getElementById('status');
        if (location.search.indexOf('salvo=1') !== -1) {
            history.replaceState(null, '', location.href.replace(/&salvo=1/, ''));
            if (status) setTimeout(function () { status.textContent = ''; }, 2500);
        }

        // Leitura: duplo clique abre o editor (apenas se puder editar)
        var leitura = document.getElementById('leitura');
        if (leitura && podeEditar) {
            leitura.addEventListener('dblclick', function () {
                location.href = 'anotacoes.php?nota=' + notaAtual + '&modo=editar';
            });
        }

        // Editor
        var form = document.getElementById('form-nota');
        if (form) {
            var texto = document.getElementById('conteudo');
            var contador = document.getElementById('contador');

            function atualizarContador() {
                if (!contador) return;
                var v = texto.value.trim();
                var palavras = v ? v.split(/\s+/).length : 0;
                contador.textContent = palavras + ' palavra' + (palavras === 1 ? '' : 's') + ' · ' + texto.value.length + ' caracteres';
            }
            atualizarContador();

            form.addEventListener('input', function () {
                sujo = true;
                status.textContent = '● Não salvo';
                status.className = 'status';
                atualizarContador();
            });
            form.addEventListener('submit', function () { sujo = false; });

            window.addEventListener('beforeunload', function (e) {
                if (sujo) { e.preventDefault(); e.returnValue = ''; }
            });

            document.addEventListener('keydown', function (e) {
                if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                    e.preventDefault();
                    form.requestSubmit(document.getElementById('btn-salvar'));
                }
            });

            // Botões da barra de formatação Markdown
            document.querySelectorAll('[data-md]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var ini = texto.selectionStart, fim = texto.selectionEnd;
                    var sel = texto.value.slice(ini, fim);
                    var tipo = btn.dataset.md;
                    var rep = sel;
                    if (tipo === 'bold') rep = '**' + (sel || 'negrito') + '**';
                    else if (tipo === 'italic') rep = '*' + (sel || 'itálico') + '*';
                    else if (tipo === 'code') rep = '`' + (sel || 'código') + '`';
                    else if (tipo === 'h1') rep = '# ' + (sel || 'Título');
                    else if (tipo === 'h2') rep = '## ' + (sel || 'Subtítulo');
                    else if (tipo === 'list') rep = '- ' + (sel || 'Item da lista');
                    else if (tipo === 'task') rep = '- [ ] ' + (sel || 'Nova tarefa');
                    else if (tipo === 'quote') rep = '> ' + (sel || 'Citação');
                    else if (tipo === 'link') rep = '[' + (sel || 'texto') + '](https://)';
                    texto.setRangeText(rep, ini, fim, 'end');
                    texto.focus();
                    form.dispatchEvent(new Event('input'));
                });
            });

            // Tab insere espaços em vez de sair do campo
            texto.addEventListener('keydown', function (e) {
                if (e.key === 'Tab' && !e.shiftKey) {
                    e.preventDefault();
                    texto.setRangeText('    ', texto.selectionStart, texto.selectionEnd, 'end');
                    form.dispatchEvent(new Event('input'));
                }
            });
        }

        // Modal de visualizações da anotação
        var btnVisNota = document.getElementById('btn-abrir-vistos-nota');
        var visNotaOv  = document.getElementById('vistos-nota-overlay');
        var btnFecharVN = document.getElementById('btn-fechar-vistos-nota');
        if (btnVisNota && visNotaOv) {
            btnVisNota.addEventListener('click', function () { visNotaOv.hidden = false; });
        }
        if (btnFecharVN && visNotaOv) {
            btnFecharVN.addEventListener('click', function () { visNotaOv.hidden = true; });
        }
        if (visNotaOv) {
            visNotaOv.addEventListener('click', function (e) {
                if (e.target === visNotaOv) visNotaOv.hidden = true;
            });
        }
    })();
    </script>
</body>
</html>
