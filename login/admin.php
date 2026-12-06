<?php
require 'db.php';
$usuario = exigir_painel();
$pagina  = 'admin';
$meuCargo = cargo_usuario($usuario);
$atribuiveis = cargos_atribuiveis($usuario);
$erro = '';
$sucesso = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

function voltar($msg) {
    $_SESSION['flash'] = $msg;
    header('Location: admin.php');
    exit;
}

function buscar_usuario($id) {
    global $pdo;
    $s = $pdo->prepare('SELECT * FROM usuarios WHERE id = ?');
    $s->execute([(int) $id]);
    return $s->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';
    $id   = (int) ($_POST['id'] ?? 0);

    if (!csrf_ok()) {
        $erro = 'Sessão expirada. Tente novamente.';

    } elseif ($acao === 'salvar') {
        $nome  = trim($_POST['nome'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $senha = $_POST['senha'] ?? '';
        $cargosReqRaw = isset($_POST['cargos']) && is_array($_POST['cargos'])
            ? $_POST['cargos']
            : [$_POST['cargo'] ?? 'usuario'];
        $normReq = normalizar_cargos($cargosReqRaw);
        $alvo = $id ? buscar_usuario($id) : null;
        $souEu = $id && $id === (int) $usuario['id'];

        $cargoInvalido = '';
        if (!$souEu) {
            foreach ($normReq['lista'] as $cr) {
                if (!isset($atribuiveis[$cr])) {
                    $cargoInvalido = CARGOS[$cr]['nome'];
                    break;
                }
            }
        }

        $stmt = $pdo->prepare('SELECT id FROM usuarios WHERE LOWER(email) = LOWER(?) AND id <> ?');
        $stmt->execute([$email, $id]);

        if ($id && !$alvo) {
            $erro = 'Usuário não encontrado.';
        } elseif ($id && !$souEu && !pode_gerenciar($usuario, $alvo)) {
            $erro = 'Você não tem permissão para editar um usuário deste nível.';
        } elseif ($cargoInvalido !== '') {
            $erro = 'Você não pode atribuir o cargo "' . $cargoInvalido . '".';
        } elseif ($nome === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $erro = 'Informe nome e um e-mail válido.';
        } elseif ($stmt->fetch()) {
            $erro = 'Já existe outro usuário com este e-mail.';
        } elseif (!$id && $senha === '') {
            $erro = 'Informe uma senha para o novo usuário.';
        } elseif ($id) {
            $normFinal = $souEu ? normalizar_cargos(cargos_usuario($usuario)) : $normReq;
            $pdo->prepare('UPDATE usuarios SET nome = ?, email = ?, cargo = ?, cargos = ?, admin = ? WHERE id = ?')
                ->execute([$nome, $email, $normFinal['cargo'], $normFinal['cargos'], $normFinal['admin'], $id]);
            if ($senha !== '') {
                $pdo->prepare('UPDATE usuarios SET senha = ? WHERE id = ?')
                    ->execute([password_hash($senha, PASSWORD_DEFAULT), $id]);
            }
            if ($souEu) $_SESSION['usuario_nome'] = $nome;
            voltar("Usuário \"$nome\" atualizado.");
        } else {
            $pdo->prepare('INSERT INTO usuarios (nome, email, senha, cargo, cargos, admin) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$nome, $email, password_hash($senha, PASSWORD_DEFAULT), $normReq['cargo'], $normReq['cargos'], $normReq['admin']]);
            $nomesCargos = implode(', ', array_map(function ($c) { return CARGOS[$c]['nome']; }, $normReq['lista']));
            voltar("Usuário \"$nome\" criado com cargo(s): {$nomesCargos}.");
        }

    } elseif ($acao === 'alterar_cargo' && $id) {
        $alvo = buscar_usuario($id);
        $cargosReqRaw = isset($_POST['cargos']) && is_array($_POST['cargos'])
            ? $_POST['cargos']
            : [$_POST['cargo'] ?? 'usuario'];
        $normNovo = normalizar_cargos($cargosReqRaw);
        $cargoInvalido = '';
        foreach ($normNovo['lista'] as $cr) {
            if (!isset($atribuiveis[$cr])) {
                $cargoInvalido = CARGOS[$cr]['nome'];
                break;
            }
        }
        if (!$alvo) {
            $erro = 'Usuário não encontrado.';
        } elseif ($id === (int) $usuario['id']) {
            $erro = 'Você não pode alterar seus próprios cargos.';
        } elseif (!pode_gerenciar($usuario, $alvo)) {
            $erro = 'Você só pode gerenciar usuários de nível inferior ao seu.';
        } elseif ($cargoInvalido !== '') {
            $erro = 'Você não pode atribuir o cargo "' . $cargoInvalido . '".';
        } else {
            $pdo->prepare('UPDATE usuarios SET cargo = ?, cargos = ?, admin = ? WHERE id = ?')
                ->execute([$normNovo['cargo'], $normNovo['cargos'], $normNovo['admin'], $id]);
            $nomesCargos = implode(', ', array_map(function ($c) { return CARGOS[$c]['nome']; }, $normNovo['lista']));
            voltar("Cargos de \"{$alvo['nome']}\" atualizados para: {$nomesCargos}.");
        }

    } elseif ($acao === 'excluir' && $id) {
        $alvo = buscar_usuario($id);
        if (!$alvo) {
            $erro = 'Usuário não encontrado.';
        } elseif ($id === (int) $usuario['id']) {
            $erro = 'Você não pode excluir a si mesmo.';
        } elseif (!pode_gerenciar($usuario, $alvo)) {
            $erro = 'Você não tem permissão para excluir um usuário deste nível.';
        } else {
            apagar_upload($alvo['foto'] ?? '');
            apagar_upload($alvo['capa'] ?? '');
            $pdo->prepare('DELETE FROM tokens_login WHERE usuario_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM sala_mensagens WHERE usuario_id = ? OR sala_id IN (SELECT id FROM salas WHERE dono_id = ?)')->execute([$id, $id]);
            $pdo->prepare('DELETE FROM sala_leitura WHERE usuario_id = ? OR sala_id IN (SELECT id FROM salas WHERE dono_id = ?)')->execute([$id, $id]);
            $pdo->prepare('DELETE FROM sala_quadro WHERE autor_id = ? OR sala_id IN (SELECT id FROM salas WHERE dono_id = ?)')->execute([$id, $id]);
            $pdo->prepare('DELETE FROM sala_membros WHERE usuario_id = ? OR sala_id IN (SELECT id FROM salas WHERE dono_id = ?)')->execute([$id, $id]);
            $pdo->prepare('DELETE FROM salas WHERE dono_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM lembretes WHERE usuario_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM notas WHERE usuario_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM pastas WHERE usuario_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
            voltar("Usuário \"{$alvo['nome']}\" e seus dados foram excluídos.");
        }
    }
}

// Usuário sendo editado
$editando = null;
if (isset($_GET['editar'])) {
    $cand = buscar_usuario($_GET['editar']);
    if ($cand && ((int) $cand['id'] === (int) $usuario['id'] || pode_gerenciar($usuario, $cand))) {
        $editando = $cand;
    }
}
$mostrarForm = $editando || isset($_GET['novo']) || ($erro && ($_POST['acao'] ?? '') === 'salvar');

// Estatísticas
$totalUsuarios = (int) $pdo->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
$totalAdmins   = (int) $pdo->query("SELECT COUNT(*) FROM usuarios WHERE admin = 1 OR cargo = 'admin'")->fetchColumn();
$totalNotas    = (int) $pdo->query('SELECT COUNT(*) FROM notas')->fetchColumn();
$totalPastas   = (int) $pdo->query('SELECT COUNT(*) FROM pastas')->fetchColumn();

// Busca e filtro por cargo
$busca = trim($_GET['busca'] ?? '');
$filtroCargo = isset($_GET['cargo']) && isset(CARGOS[$_GET['cargo']]) ? $_GET['cargo'] : '';

$sql = "SELECT u.*,
        (SELECT COUNT(*) FROM notas n WHERE n.usuario_id = u.id) AS qtd_notas,
        (SELECT COUNT(*) FROM pastas p WHERE p.usuario_id = u.id) AS qtd_pastas
        FROM usuarios u
        WHERE (u.nome ILIKE ? OR u.email ILIKE ?)";
$params = ["%$busca%", "%$busca%"];
if ($filtroCargo !== '') {
    $sql .= " AND (u.cargo = ? OR (',' || u.cargos || ',') LIKE ?)";
    $params[] = $filtroCargo;
    $params[] = '%,' . $filtroCargo . ',%';
}
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$usuarios = $stmt->fetchAll();

// Ordena pela hierarquia (nível maior primeiro), depois nome
usort($usuarios, function ($a, $b) {
    $d = nivel_usuario($b) <=> nivel_usuario($a);
    return $d !== 0 ? $d : strcasecmp($a['nome'], $b['nome']);
});

// Valores do formulário
$f = [
    'id'     => $editando['id'] ?? (int) ($_POST['id'] ?? 0),
    'nome'   => $_POST['nome']  ?? $editando['nome']  ?? '',
    'email'  => $_POST['email'] ?? $editando['email'] ?? '',
    'cargos' => isset($_POST['cargos']) && is_array($_POST['cargos'])
        ? normalizar_cargos($_POST['cargos'])['lista']
        : ($editando ? cargos_usuario($editando) : ['usuario']),
];
$editandoEu = $f['id'] && (int) $f['id'] === (int) $usuario['id'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administração · GS Group</title>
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
                <h1>🛡️ Painel de administração</h1>
                <p class="suave" style="margin-top: 4px">
                    Logado como <?= selos_cargos($usuario) ?> ·
                    <?= $meuCargo === 'admin'
                        ? 'Você pode gerenciar todos os cargos do sistema.'
                        : 'Você pode gerenciar cargos de nível abaixo do seu (Visitante, Usuário e VIP).' ?>
                </p>
            </div>
            <a class="botao" href="admin.php?novo=1">➕ Novo usuário</a>
        </div>

        <?php if ($erro): ?><p class="msg erro"><?= e($erro) ?></p><?php endif; ?>
        <?php if ($sucesso): ?><p class="msg ok"><?= e($sucesso) ?></p><?php endif; ?>

        <section class="stats stats-4">
            <div class="stat"><strong><?= $totalUsuarios ?></strong><span>Usuários</span></div>
            <div class="stat"><strong><?= $totalAdmins ?></strong><span>Administradores</span></div>
            <div class="stat"><strong><?= $totalNotas ?></strong><span>Anotações</span></div>
            <div class="stat"><strong><?= $totalPastas ?></strong><span>Pastas</span></div>
        </section>

        <!-- Referência da hierarquia de cargos -->
        <section class="card">
            <h2>📊 Hierarquia de cargos e limites</h2>
            <div class="hierarquia-grade">
                <?php foreach (CARGOS as $chave => $info): ?>
                    <div class="cargo-card <?= $filtroCargo === $chave ? 'ativo' : '' ?>">
                        <div class="cargo-card-topo">
                            <?= selo_cargo($chave) ?>
                            <span class="suave" style="font-size: .78rem">Nível <?= $info['nivel'] ?></span>
                        </div>
                        <p class="cargo-desc"><?= e($info['descricao']) ?></p>
                        <div class="cargo-limites">
                            <span>📄 <?= $info['max_notas'] === null ? '∞' : $info['max_notas'] ?></span>
                            <span>📁 <?= $info['max_pastas'] === null ? '∞' : $info['max_pastas'] ?></span>
                            <span>⏰ <?= $info['max_lembretes'] === null ? '∞' : $info['max_lembretes'] ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <?php if ($mostrarForm): ?>
            <form class="card" method="post">
                <h2><?= $f['id'] ? '✏️ Editar usuário' : '➕ Novo usuário' ?></h2>
                <?= csrf_campo() ?>
                <input type="hidden" name="acao" value="salvar">
                <input type="hidden" name="id" value="<?= (int) $f['id'] ?>">

                <div class="form-grade">
                    <label>Nome
                        <input type="text" name="nome" required value="<?= e($f['nome']) ?>">
                    </label>
                    <label>E-mail
                        <input type="email" name="email" required value="<?= e($f['email']) ?>">
                    </label>
                    <label>Senha <?= $f['id'] ? '<small>(deixe vazio para manter)</small>' : '' ?>
                        <input type="text" name="senha" <?= $f['id'] ? '' : 'required' ?> autocomplete="off">
                    </label>
                    <div style="grid-column: 1 / -1">
                        <span class="suave" style="font-size:.86rem; font-weight:600; display:block; margin-bottom:8px">Cargos do usuário <small>(você pode marcar mais de um)</small></span>
                        <?php if ($editandoEu): ?>
                            <div><?= selos_cargos($usuario) ?> <small class="suave">(seus cargos atuais)</small></div>
                        <?php else: ?>
                            <div class="cargos-multi-grid">
                                <?php foreach ($atribuiveis as $chave => $info):
                                    $marcado = in_array($chave, $f['cargos'], true);
                                ?>
                                    <label class="cargo-check-pill cargo-<?= e($chave) ?>">
                                        <input type="checkbox" name="cargos[]" value="<?= e($chave) ?>" <?= $marcado ? 'checked' : '' ?>>
                                        <span><?= $info['icone'] ?> <?= e($info['nome']) ?> <small>(Nv. <?= $info['nivel'] ?>)</small></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="acoes">
                    <a class="botao secundario" href="admin.php">Cancelar</a>
                    <button type="submit">Salvar</button>
                </div>
            </form>
        <?php endif; ?>

        <section class="card">
            <form class="busca" method="get">
                <input type="search" name="busca" placeholder="🔍 Buscar por nome ou e-mail" value="<?= e($busca) ?>">
                <select name="cargo" onchange="this.form.submit()">
                    <option value="">Todos os cargos</option>
                    <?php foreach (CARGOS as $chave => $info): ?>
                        <option value="<?= e($chave) ?>" <?= $filtroCargo === $chave ? 'selected' : '' ?>>
                            Nível <?= $info['nivel'] ?> · <?= e($info['nome']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit">Buscar</button>
            </form>

            <div class="tabela-wrap">
                <table class="tabela">
                    <thead>
                        <tr><th>Usuário</th><th>E-mail</th><th>Uso (Notas / Pastas)</th><th>Cargo</th><th></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($usuarios as $u):
                        $eu = (int) $u['id'] === (int) $usuario['id'];
                        $uCargos = cargos_usuario($u);
                        $uInfo = limites_usuario($u);
                        $gerenciavel = pode_gerenciar($usuario, $u);
                    ?>
                        <tr>
                            <td class="usuario-cel">
                                <div class="usuario-cel-inner">
                                    <?= avatar_html($u) ?>
                                    <span><?= e($u['nome']) ?> <?= $eu ? '<small class="suave">(você)</small>' : '' ?></span>
                                </div>
                            </td>
                            <td><?= e($u['email']) ?></td>
                            <td>
                                <span class="suave" style="font-size: .88rem">
                                    📄 <?= texto_limite((int) $u['qtd_notas'], $uInfo['max_notas']) ?>
                                    · 📁 <?= texto_limite((int) $u['qtd_pastas'], $uInfo['max_pastas']) ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($gerenciavel): ?>
                                    <form method="post" class="cargos-inline-form">
                                        <?= csrf_campo() ?>
                                        <input type="hidden" name="acao" value="alterar_cargo">
                                        <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                        <div class="cargos-inline-chips">
                                            <?php foreach ($atribuiveis as $chave => $info):
                                                $tem = in_array($chave, $uCargos, true);
                                            ?>
                                                <label class="cargo-chip-mini cargo-<?= e($chave) ?><?= $tem ? ' ativo' : '' ?>" title="<?= e($info['descricao']) ?>">
                                                    <input type="checkbox" name="cargos[]" value="<?= e($chave) ?>" <?= $tem ? 'checked' : '' ?> onchange="this.closest('.cargo-chip-mini').classList.toggle('ativo', this.checked)">
                                                    <span><?= $info['icone'] ?> <?= e($info['nome']) ?></span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                        <button type="submit" class="mini" title="Salvar cargos">💾</button>
                                    </form>
                                <?php else: ?>
                                    <?= selos_cargos($u) ?>
                                <?php endif; ?>
                            </td>
                            <td class="acoes-cel">
                                <div class="acoes-cel-inner">
                                    <?php if ($eu || $gerenciavel): ?>
                                        <a class="icone" href="admin.php?editar=<?= (int) $u['id'] ?>" title="Editar">✏️</a>
                                    <?php endif; ?>
                                    <?php if ($gerenciavel): ?>
                                        <form method="post" onsubmit="return confirm('Excluir <?= e($u['nome']) ?> e todas as anotações e pastas dele?')">
                                            <?= csrf_campo() ?>
                                            <input type="hidden" name="acao" value="excluir">
                                            <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                            <button class="icone" title="Excluir">🗑️</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$usuarios): ?>
                        <tr><td colspan="5" class="vazio">Nenhum usuário encontrado.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</body>
</html>
