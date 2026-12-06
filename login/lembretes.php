<?php
require 'db.php';
$usuario = exigir_login();
$pagina  = 'lembretes';
$uid     = (int) $usuario['id'];
$cargo   = cargo_usuario($usuario);
$info    = limites_usuario($usuario);
$erro    = '';
$sucesso = $_SESSION['lemb_flash'] ?? '';
unset($_SESSION['lemb_flash']);

function voltar_lemb($msg = '', $filtro = '') {
    if ($msg !== '') $_SESSION['lemb_flash'] = $msg;
    $q = $filtro !== '' ? '?filtro=' . urlencode($filtro) : '';
    header('Location: lembretes.php' . $q);
    exit;
}

function nota_do_usuario($id) {
    global $pdo, $uid;
    $id = (int) $id;
    if (!$id) return null;
    $s = $pdo->prepare('SELECT id, titulo FROM notas WHERE id = ? AND usuario_id = ?');
    $s->execute([$id, $uid]);
    return $s->fetch() ?: null;
}

$filtro = $_GET['filtro'] ?? 'pendentes';
if (!in_array($filtro, ['todos', 'pendentes', 'atrasados', 'hoje', 'concluidos'], true)) {
    $filtro = 'pendentes';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao   = $_POST['acao'] ?? '';
    $id     = (int) ($_POST['id'] ?? 0);
    $fPost  = $_POST['filtro'] ?? $filtro;

    if (!csrf_ok()) {
        $erro = 'Sessão expirada. Tente novamente.';

    } elseif ($acao === 'salvar') {
        $titulo     = trim($_POST['titulo'] ?? '');
        $descricao  = trim($_POST['descricao'] ?? '');
        $dataHora   = trim($_POST['data_hora'] ?? '');
        $prioridade = in_array($_POST['prioridade'] ?? '', ['baixa', 'normal', 'alta'], true) ? $_POST['prioridade'] : 'normal';
        $notaRef    = nota_do_usuario($_POST['nota_id'] ?? 0);
        $notaId     = $notaRef ? (int) $notaRef['id'] : null;

        // Valida formato YYYY-MM-DDTHH:MM
        $dtValida = DateTime::createFromFormat('Y-m-d\TH:i', $dataHora);

        if ($titulo === '') {
            $erro = 'Informe um título para o lembrete.';
        } elseif (!$dtValida) {
            $erro = 'Informe uma data e hora válidas.';
        } elseif ($id) {
            $pdo->prepare('UPDATE lembretes SET titulo = ?, descricao = ?, data_hora = ?, prioridade = ?, nota_id = ?, notificado = 0 WHERE id = ? AND usuario_id = ?')
                ->execute([mb_substr($titulo, 0, 120), mb_substr($descricao, 0, 500), $dtValida->format('Y-m-d H:i'), $prioridade, $notaId, $id, $uid]);
            voltar_lemb('Lembrete atualizado!', $fPost);
        } else {
            $s = $pdo->prepare('SELECT COUNT(*) FROM lembretes WHERE usuario_id = ?');
            $s->execute([$uid]);
            $qtdAtual = (int) $s->fetchColumn();
            if ($info['max_lembretes'] !== null && $qtdAtual >= $info['max_lembretes']) {
                $erro = "Limite de {$info['max_lembretes']} lembrete(s) atingido para o cargo {$info['nome']}.";
            } else {
                $pdo->prepare('INSERT INTO lembretes (usuario_id, nota_id, titulo, descricao, data_hora, prioridade) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$uid, $notaId, mb_substr($titulo, 0, 120), mb_substr($descricao, 0, 500), $dtValida->format('Y-m-d H:i'), $prioridade]);
                voltar_lemb('Lembrete criado!', $fPost);
            }
        }

    } elseif ($acao === 'alternar' && $id) {
        $pdo->prepare('UPDATE lembretes SET concluido = 1 - concluido WHERE id = ? AND usuario_id = ?')->execute([$id, $uid]);
        voltar_lemb('', $fPost);

    } elseif ($acao === 'excluir' && $id) {
        $pdo->prepare('DELETE FROM lembretes WHERE id = ? AND usuario_id = ?')->execute([$id, $uid]);
        voltar_lemb('Lembrete excluído.', $fPost);
    }
}

// Notas do usuário para vincular
$s = $pdo->prepare('SELECT id, titulo FROM notas WHERE usuario_id = ? ORDER BY LOWER(titulo), titulo');
$s->execute([$uid]);
$minhasNotas = $s->fetchAll();

// Todos os lembretes do usuário (para contadores e filtragem)
$s = $pdo->prepare('SELECT l.*, n.titulo AS nota_titulo
                    FROM lembretes l
                    LEFT JOIN notas n ON n.id = l.nota_id AND n.usuario_id = l.usuario_id
                    WHERE l.usuario_id = ?
                    ORDER BY l.concluido ASC, l.data_hora ASC, l.id DESC');
$s->execute([$uid]);
$todos = $s->fetchAll();

$agora = date('Y-m-d H:i');
$hoje  = date('Y-m-d');

$contadores = ['todos' => count($todos), 'pendentes' => 0, 'atrasados' => 0, 'hoje' => 0, 'concluidos' => 0];
$filtrados  = [];

foreach ($todos as $l) {
    $conc = !empty($l['concluido']);
    $atr  = !$conc && $l['data_hora'] < $agora;
    $ehHoje = !$conc && substr($l['data_hora'], 0, 10) === $hoje;

    if ($conc) $contadores['concluidos']++;
    else $contadores['pendentes']++;
    if ($atr) $contadores['atrasados']++;
    if ($ehHoje) $contadores['hoje']++;

    $ok = $filtro === 'todos'
       || ($filtro === 'pendentes' && !$conc)
       || ($filtro === 'atrasados' && $atr)
       || ($filtro === 'hoje' && $ehHoje)
       || ($filtro === 'concluidos' && $conc);

    if ($ok) {
        $l['_atrasado'] = $atr;
        $l['_hoje']     = $ehHoje;
        $filtrados[]    = $l;
    }
}

// Edição ou pré-preenchimento a partir de uma nota (?nota=ID)
$editando = null;
if (isset($_GET['editar'])) {
    $s = $pdo->prepare('SELECT * FROM lembretes WHERE id = ? AND usuario_id = ?');
    $s->execute([(int) $_GET['editar'], $uid]);
    $editando = $s->fetch() ?: null;
}

$notaPre = (!$editando && isset($_GET['nota'])) ? nota_do_usuario($_GET['nota']) : null;
$padraoData = date('Y-m-d\TH:i', strtotime('+1 hour'));

$f = [
    'id'         => $editando['id'] ?? (int) ($_POST['id'] ?? 0),
    'titulo'     => $_POST['titulo']     ?? ($editando['titulo'] ?? ($notaPre ? 'Revisar: ' . $notaPre['titulo'] : '')),
    'descricao'  => $_POST['descricao']  ?? ($editando['descricao'] ?? ''),
    'data_hora'  => $_POST['data_hora']  ?? ($editando ? str_replace(' ', 'T', $editando['data_hora']) : $padraoData),
    'prioridade' => $_POST['prioridade'] ?? ($editando['prioridade'] ?? 'normal'),
    'nota_id'    => $_POST['nota_id']    ?? ($editando['nota_id'] ?? ($notaPre['id'] ?? '')),
];

$prioLabels = ['baixa' => '⚪ Baixa', 'normal' => '🔵 Normal', 'alta' => '🔴 Alta'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lembretes · GS Group</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
    <script src="theme.js"></script>
</head>
<body class="app">
    <?php include 'nav.php'; ?>

    <main class="conteudo">
        <div class="admin-topo">
            <div>
                <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap">
                    <h1>⏰ Lembretes</h1>
                    <div class="auth-tabs">
                        <a href="anotacoes.php">🗒️ Notas</a>
                        <a href="lembretes.php" class="ativo">⏰ Lembretes</a>
                    </div>
                </div>
                <p class="suave" style="margin-top: 4px">
                    Organize prazos, tarefas e vincule lembretes diretamente às suas anotações.
                </p>
            </div>
            <div class="limites-pills">
                <?= selos_cargos($usuario) ?>
                <span class="pill">⏰ Lembretes: <strong><?= texto_limite($contadores['todos'], $info['max_lembretes']) ?></strong></span>
            </div>
        </div>

        <?php if ($erro): ?><p class="msg erro"><?= e($erro) ?></p><?php endif; ?>
        <?php if ($sucesso): ?><p class="msg ok"><?= e($sucesso) ?></p><?php endif; ?>
        <?php if ($contadores['atrasados'] > 0): ?>
            <p class="msg erro">⚠️ Você tem <strong><?= $contadores['atrasados'] ?></strong> lembrete(s) atrasado(s).</p>
        <?php endif; ?>

        <section class="notif-banner" id="notif-painel">
            <div class="notif-banner-txt">
                <span style="font-size: 1.4rem">🔔</span>
                <p id="notif-status-texto">Ative as <strong>notificações no computador</strong> para receber alertas nativos quando seus lembretes vencerem.</p>
            </div>
            <div class="notif-banner-acoes">
                <button type="button" id="btn-ativar-notif">🔔 Ativar notificações</button>
                <button type="button" id="btn-testar-notif" class="botao secundario" hidden>🧪 Testar notificação</button>
                <button type="button" id="btn-instalar-app" class="botao secundario" hidden>📲 Instalar app</button>
            </div>
        </section>

        <div class="lembretes-grid">
            <!-- Formulário de criar / editar -->
            <form class="card" method="post">
                <h2><?= $f['id'] ? '✏️ Editar lembrete' : '➕ Novo lembrete' ?></h2>
                <?= csrf_campo() ?>
                <input type="hidden" name="acao" value="salvar">
                <input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
                <input type="hidden" name="filtro" value="<?= e($filtro) ?>">

                <label>Título
                    <input type="text" name="titulo" required maxlength="120" placeholder="Ex: Entregar trabalho de PHP" value="<?= e($f['titulo']) ?>">
                </label>

                <label>Data e hora
                    <input type="datetime-local" name="data_hora" required value="<?= e($f['data_hora']) ?>">
                </label>

                <label>Prioridade
                    <select name="prioridade">
                        <option value="baixa"  <?= $f['prioridade'] === 'baixa'  ? 'selected' : '' ?>>⚪ Baixa</option>
                        <option value="normal" <?= $f['prioridade'] === 'normal' ? 'selected' : '' ?>>🔵 Normal</option>
                        <option value="alta"   <?= $f['prioridade'] === 'alta'   ? 'selected' : '' ?>>🔴 Alta</option>
                    </select>
                </label>

                <label>Vincular a uma anotação <small class="suave">(opcional)</small>
                    <select name="nota_id">
                        <option value="">Nenhuma anotação</option>
                        <?php foreach ($minhasNotas as $n): ?>
                            <option value="<?= (int) $n['id'] ?>" <?= (string) $f['nota_id'] === (string) $n['id'] ? 'selected' : '' ?>>
                                📄 <?= e($n['titulo'] ?: 'Sem título') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label>Detalhes <small class="suave">(opcional)</small>
                    <textarea name="descricao" rows="3" maxlength="500" placeholder="Observações adicionais..."><?= e($f['descricao']) ?></textarea>
                </label>

                <div class="acoes">
                    <?php if ($f['id']): ?>
                        <a class="botao secundario" href="lembretes.php?filtro=<?= e($filtro) ?>">Cancelar</a>
                    <?php endif; ?>
                    <button type="submit"><?= $f['id'] ? '💾 Atualizar' : '⏰ Criar lembrete' ?></button>
                </div>
            </form>

            <!-- Lista de lembretes -->
            <section class="card lembretes-lista-card">
                <div class="filtros-tabs">
                    <?php
                    $abas = [
                        'pendentes'  => 'Pendentes',
                        'atrasados'  => 'Atrasados',
                        'hoje'       => 'Hoje',
                        'concluidos' => 'Concluídos',
                        'todos'      => 'Todos',
                    ];
                    foreach ($abas as $chave => $rotulo): ?>
                        <a href="lembretes.php?filtro=<?= $chave ?>" class="tab <?= $filtro === $chave ? 'ativo' : '' ?>">
                            <?= $rotulo ?> <span class="tab-qtd"><?= $contadores[$chave] ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <?php if (!$filtrados): ?>
                    <div class="nota-vazio-box" style="min-height: 220px">
                        <div style="font-size: 2.2rem">✨</div>
                        <p><strong>Nenhum lembrete nesta lista.</strong></p>
                        <p>Crie um novo lembrete ao lado ou mude o filtro acima.</p>
                    </div>
                <?php else: ?>
                    <div class="lembretes-lista">
                        <?php foreach ($filtrados as $l):
                            $dtFmt = date('d/m/Y \à\s H:i', strtotime($l['data_hora']));
                            $conc = !empty($l['concluido']);
                            $cls = 'lembrete-item prio-' . $l['prioridade']
                                 . ($conc ? ' concluido' : '')
                                 . ($l['_atrasado'] ? ' atrasado' : '');
                        ?>
                            <article class="<?= e($cls) ?>">
                                <form method="post">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="acao" value="alternar">
                                    <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                                    <input type="hidden" name="filtro" value="<?= e($filtro) ?>">
                                    <button type="submit" class="check-btn" title="<?= $conc ? 'Marcar como pendente' : 'Marcar como concluído' ?>">
                                        <?= $conc ? '✅' : '⬜' ?>
                                    </button>
                                </form>

                                <div class="lembrete-corpo">
                                    <div class="lembrete-topo">
                                        <h3><?= e($l['titulo']) ?></h3>
                                        <span class="prio-pill prio-<?= e($l['prioridade']) ?>"><?= $prioLabels[$l['prioridade']] ?? '🔵 Normal' ?></span>
                                        <?php if ($l['_atrasado']): ?>
                                            <span class="status-pill atrasado">⚠️ Atrasado</span>
                                        <?php elseif ($l['_hoje']): ?>
                                            <span class="status-pill hoje">📅 Hoje</span>
                                        <?php elseif ($conc): ?>
                                            <span class="status-pill feito">✅ Concluído</span>
                                        <?php endif; ?>
                                    </div>

                                    <?php if ($l['descricao'] !== ''): ?>
                                        <p class="lembrete-desc"><?= nl2br(e($l['descricao'])) ?></p>
                                    <?php endif; ?>

                                    <div class="lembrete-meta">
                                        <span>🕒 <?= e($dtFmt) ?></span>
                                        <?php if (!empty($l['nota_id']) && $l['nota_titulo'] !== null): ?>
                                            <a class="nota-chip" href="anotacoes.php?nota=<?= (int) $l['nota_id'] ?>">
                                                📄 <?= e($l['nota_titulo'] ?: 'Sem título') ?>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="acoes-cel">
                                    <a class="icone" href="lembretes.php?editar=<?= (int) $l['id'] ?>&amp;filtro=<?= e($filtro) ?>" title="Editar">✏️</a>
                                    <form method="post" onsubmit="return confirm('Excluir este lembrete?')">
                                        <?= csrf_campo() ?>
                                        <input type="hidden" name="acao" value="excluir">
                                        <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                                        <input type="hidden" name="filtro" value="<?= e($filtro) ?>">
                                        <button type="submit" class="icone" title="Excluir">🗑️</button>
                                    </form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    </main>
</body>
</html>
