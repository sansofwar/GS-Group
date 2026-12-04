<?php
require 'db.php';

$convertendoTemp = isset($_SESSION['usuario_id']) && eh_temporario();

if (isset($_SESSION['usuario_id']) && !$convertendoTemp) {
    header('Location: painel.php');
    exit;
}

$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nome  = trim($_POST['nome'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $senha = $_POST['senha'] ?? '';
    $conf  = $_POST['confirmar'] ?? '';

    if ($nome === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $erro = 'Preencha nome e um e-mail válido.';
    } elseif (strlen($senha) < 6) {
        $erro = 'A senha precisa ter pelo menos 6 caracteres.';
    } elseif ($senha !== $conf) {
        $erro = 'As senhas não conferem.';
    } else {
        $stmt = $pdo->prepare('SELECT email, nome FROM usuarios WHERE (email = ? COLLATE NOCASE OR nome = ? COLLATE NOCASE) AND email <> ?');
        $stmt->execute([$email, $nome, GS_TEMP_EMAIL]);
        $existente = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existente) {
            $erro = strcasecmp($existente['email'], $email) === 0
                ? 'Este e-mail já está cadastrado.'
                : 'Este nome de usuário já está em uso.';
        } else {
            // Na versão Offline, o primeiro usuário permanente cadastrado é o dono da máquina (Administrador)
            $sQtd = $pdo->prepare('SELECT COUNT(*) FROM usuarios WHERE email <> ?');
            $sQtd->execute([GS_TEMP_EMAIL]);
            $primeiro = (int) $sQtd->fetchColumn() === 0;
            $cargoNovo = (GS_OFFLINE && $primeiro) ? 'admin' : 'usuario';
            $ehAdmin = $cargoNovo === 'admin' ? 1 : 0;

            if ($convertendoTemp) {
                $stmt = $pdo->prepare("UPDATE usuarios SET nome = ?, email = ?, senha = ?, cargo = ?, admin = ?, cor = '#4f46e5' WHERE id = ?");
                $stmt->execute([$nome, $email, password_hash($senha, PASSWORD_DEFAULT), $cargoNovo, $ehAdmin, (int) $_SESSION['usuario_id']]);
                unset($_SESSION['modo_temporario']);
                $_SESSION['usuario_nome'] = $nome;
                header('Location: painel.php');
                exit;
            } else {
                $stmt = $pdo->prepare('INSERT INTO usuarios (nome, email, senha, cargo, admin) VALUES (?, ?, ?, ?, ?)');
                $stmt->execute([$nome, $email, password_hash($senha, PASSWORD_DEFAULT), $cargoNovo, $ehAdmin]);
                header('Location: index.php?cadastrado=1');
                exit;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cadastro · GS Group</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
    <script src="theme.js"></script>
</head>
<body class="auth-body">
    <div class="auth-layout">
        <!-- Painel visual GS Group (esquerda) -->
        <section class="auth-showcase">
            <div class="auth-brand">
                <span class="brand-monograma">GS</span>
                <div>
                    <strong>GS Group</strong>
                    <span>Workspace</span>
                </div>
            </div>

            <div class="auth-hero">
                <span class="auth-eyebrow">✦ Comece agora</span>
                <h1>Crie sua conta e personalize seu espaço.</h1>
                <p>Em segundos você já pode criar pastas, escrever notas com Markdown, configurar foto e capa de perfil e ativar lembretes no computador.</p>

                <div class="auth-recursos">
                    <div class="recurso-item">
                        <span class="recurso-ico">🎨</span>
                        <div>
                            <strong>Perfil com a sua cara</strong>
                            <span>Envie foto de perfil, capa personalizada e escolha seu tema.</span>
                        </div>
                    </div>
                    <div class="recurso-item">
                        <span class="recurso-ico">⚡</span>
                        <div>
                            <strong>Rápido e sem distrações</strong>
                            <span>Interface em tela cheia focada no que importa.</span>
                        </div>
                    </div>
                    <div class="recurso-item">
                        <span class="recurso-ico">🔒</span>
                        <div>
                            <strong>Privacidade garantida</strong>
                            <span>Senhas criptografadas e notas privadas por conta.</span>
                        </div>
                    </div>
                </div>
            </div>

            <footer class="auth-rodape">
                <span>✦ GS Group</span>
                <span>•</span>
                <span>Cadastro rápido · Conta Usuário inclusa</span>
            </footer>
        </section>

        <!-- Menu lateral moderno de cadastro (direita) -->
        <aside class="auth-painel">
            <div class="auth-painel-topo">
                <nav class="auth-tabs" aria-label="Acesso">
                    <a href="index.php">Entrar</a>
                    <a href="cadastro.php" class="ativo">Criar conta</a>
                </nav>
                <span id="tema-slot"></span>
            </div>

            <form class="auth-form" method="post">
                <div class="auth-form-head">
                    <h2><?= $convertendoTemp ? 'Salvar seus dados em uma conta' : 'Criar sua conta' ?></h2>
                    <p class="suave">
                        <?= $convertendoTemp
                            ? 'Crie sua conta local para manter definitivamente todas as anotações, pastas e lembretes desta sessão.'
                            : 'Preencha seus dados para começar no <strong>GS Group</strong>.' ?>
                    </p>
                </div>

                <?php if ($convertendoTemp): ?>
                    <p class="msg aviso">💾 Seus arquivos criados no modo temporário serão transferidos automaticamente para esta nova conta.</p>
                <?php endif; ?>

                <?php if ($erro): ?><p class="msg erro"><?= e($erro) ?></p><?php endif; ?>

                <label>Nome
                    <input type="text" name="nome" required autocomplete="name" placeholder="Como devemos te chamar?" value="<?= e($_POST['nome'] ?? '') ?>">
                </label>

                <label>E-mail
                    <input type="email" name="email" required autocomplete="email" placeholder="seu@email.com" value="<?= e($_POST['email'] ?? '') ?>">
                </label>

                <label>Senha <small class="suave">(mín. 6 caracteres)</small>
                    <span class="senha-wrap">
                        <input type="password" name="senha" id="campo-senha" required minlength="6" autocomplete="new-password" placeholder="••••••••">
                        <button type="button" class="senha-ver" data-alvo="campo-senha" title="Mostrar ou ocultar senha">👁️</button>
                    </span>
                </label>

                <label>Confirmar senha
                    <span class="senha-wrap">
                        <input type="password" name="confirmar" id="campo-conf" required minlength="6" autocomplete="new-password" placeholder="••••••••">
                        <button type="button" class="senha-ver" data-alvo="campo-conf" title="Mostrar ou ocultar senha">👁️</button>
                    </span>
                </label>

                <button type="submit" class="btn-auth">Criar conta no GS Group →</button>

                <p class="auth-troca">Já possui uma conta? <a href="index.php">Fazer login</a></p>
            </form>
        </aside>
    </div>

    <script>
        document.querySelectorAll('.senha-ver').forEach(function (b) {
            b.addEventListener('click', function () {
                var i = document.getElementById(b.dataset.alvo);
                if (!i) return;
                i.type = i.type === 'password' ? 'text' : 'password';
                b.textContent = i.type === 'password' ? '👁️' : '🙈';
            });
        });
    </script>
</body>
</html>
