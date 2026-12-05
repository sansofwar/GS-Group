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
        $cargoReq = cargo_valido($_POST['cargo'] ?? 'usuario');
        $alvo = $id ? buscar_usuario($id) : null;
        $souEu = $id && $id === (int) $usuario['id'];

        $stmt = $pdo->prepare('SELECT id FROM usuarios WHERE LOWER(email) = LOWER(?) AND id <> ?');
        $stmt->execute([$email, $id]);

        if ($id && !$alvo) {
            $erro = 'Usuário não encontrado.';
        } elseif ($id && !$souEu && !pode_gerenciar($usuario, $alvo)) {
            $erro = 'Você não tem permissão para editar um usuário deste nível.';
        } elseif (!$souEu && !isset($atribuiveis[$cargoReq])) {
            $erro = 'Você não pode atribuir o cargo "' . CARGOS[$cargoReq]['nome'] . '".';
        } elseif ($nome === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $erro = 'Informe nome e um e-mail válido.';
        } elseif ($stmt->fetch()) {
            $erro = 'Já existe outro usuário com este e-mail.';
        } elseif (!$id && $senha === '') {
            $erro = 'Informe uma senha para o novo usuário.';
        } elseif ($id) {
            $cargoFinal = $souEu ? $meuCargo : $cargoReq;
            $ehAdmin = $cargoFinal === 'admin' ? 1 : 0;
            $pdo->prepare('UPDATE usuarios SET nome = ?, email = ?, cargo = ?, admin = ? WHERE id = ?')
                ->execute([$nome, $email, $cargoFinal, $ehAdmin, $id]);
            if ($senha !== '') {
                $pdo->prepare('UPDATE usuarios SET senha = ? WHERE id = ?')
                    ->execute([password_hash($senha, PASSWORD_DEFAULT), $id]);
            }
            if ($souEu) $_SESSION['usuario_nome'] = $nome;
            voltar("Usuário \"$nome\" atualizado.");
        } else {
            $ehAdmin = $cargoReq === 'admin' ? 1 : 0;
            $pdo->prepare('INSERT INTO usuarios (nome, email, senha, cargo, admin) VALUES (?, ?, ?, ?, ?)')
                ->execute([$nome, $email, password_hash($senha, PASSWORD_DEFAULT), $cargoReq, $ehAdmin]);
            voltar("Usuário \"$nome\" criado como " . CARGOS[$cargoReq]['nome'] . '.');
        }

    } elseif ($acao === 'alterar_cargo' && $id) {
        $alvo = buscar_usuario($id);
        $novoCargo = cargo_valido($_POST['cargo'] ?? '');
        if (!$alvo) {
            $erro = 'Usuário não encontrado.';
        } elseif ($id === (int) $usuario['id']) {
            $erro = 'Você não pode alterar seu próprio cargo.';
        } elseif (!pode_gerenciar($usuario, $alvo)) {
            $erro = 'Você só pode gerenciar usuários de nível inferior ao seu.';
        } elseif (!isset($atribuiveis[$novoCargo])) {
            $erro = 'Você não pode atribuir o cargo "' . CARGOS[$novoCargo]['nome'] . '".';
        } else {
            $ehAdmin = $novoCargo === 'admin' ? 1 : 0;
            $pdo->prepare('UPDATE usuarios SET cargo = ?, admin = ? WHERE id = ?')
                ->execute([$novoCargo, $ehAdmin, $id]);
            voltar("Cargo de \"{$alvo['nome']}\" alterado para " . CARGOS[$novoCargo]['nome'] . '.');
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
$totalAdmins   = (int) $pdo->query("SELECT COUNT(*) FROM usuarios WHERE cargo = 'admin'")->fetchColumn();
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
    $sql .= " AND u.cargo = ?";
    $params[] = $filtroCargo;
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
    'id'    => $editando['id'] ?? (int) ($_POST['id'] ?? 0),
    'nome'  => $_POST['nome']  ?? $editando['nome']  ?? '',
    'email' => $_POST['email'] ?? $editando['email'] ?? '',
    'cargo' => $_POST['cargo'] ?? ($editando ? cargo_usuario($editando) : 'usuario'),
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
                    Logado como <?= selo_cargo($meuCargo) ?> ·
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
                    <label>Cargo
                        <?php if ($editandoEu): ?>
                            <input type="text" value="Nível <?= CARGOS[$meuCargo]['nivel'] ?> · <?= e(CARGOS[$meuCargo]['nome']) ?> (seu cargo)" disabled>
                            <input type="hidden" name="cargo" value="<?= e($meuCargo) ?>">
                        <?php else: ?>
                            <select name="cargo">
                                <?php foreach ($atribuiveis as $chave => $info): ?>
                                    <option value="<?= e($chave) ?>" <?= $f['cargo'] === $chave ? 'selected' : '' ?>>
                                        Nível <?= $info['nivel'] ?> · <?= $info['icone'] ?> <?= e($info['nome']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php endif; ?>
                    </label>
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
                        $uCargo = cargo_usuario($u);
                        $uInfo = cargo_info($uCargo);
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
                                    <form method="post" class="cargo-inline">
                                        <?= csrf_campo() ?>
                                        <input type="hidden" name="acao" value="alterar_cargo">
                                        <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                        <select name="cargo" class="select-cargo cargo-<?= e($uCargo) ?>" onchange="this.form.submit()" title="Alterar cargo">
                                            <?php foreach ($atribuiveis as $chave => $info): ?>
                                                <option value="<?= e($chave) ?>" <?= $uCargo === $chave ? 'selected' : '' ?>>
                                                    <?= $info['icone'] ?> <?= e($info['nome']) ?> (Nv. <?= $info['nivel'] ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                <?php else: ?>
                                    <?= selo_cargo($uCargo) ?>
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
