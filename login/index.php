<?php
require 'db.php';

if (isset($_SESSION['usuario_id'])) {
    header('Location: painel.php');
    exit;
}

$erro = '';
$sucesso = isset($_GET['cadastrado']) ? 'Cadastro realizado! Faça login para continuar.' : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (GS_OFFLINE && ($_POST['acao'] ?? '') === 'entrar_temporario') {
        criar_sessao_temporaria();
        header('Location: painel.php');
        exit;
    }

    $login = trim($_POST['login'] ?? $_POST['email'] ?? '');
    $senha = $_POST['senha'] ?? '';

    $stmt = $pdo->prepare('SELECT * FROM usuarios WHERE (email = ? COLLATE NOCASE OR nome = ? COLLATE NOCASE) AND email <> ?');
    $stmt->execute([$login, $login, GS_TEMP_EMAIL]);
    $usuario = null;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cand) {
        if (password_verify($senha, $cand['senha'])) {
            $usuario = $cand;
            break;
        }
    }

    if ($usuario) {
        session_regenerate_id(true);
        $_SESSION['usuario_id']   = $usuario['id'];
        $_SESSION['usuario_nome'] = $usuario['nome'];
        unset($_SESSION['modo_temporario']);
        if (!empty($_POST['lembrar'])) {
            criar_manter_logado($usuario['id']);
        } else {
            limpar_manter_logado();
        }
        header('Location: painel.php');
        exit;
    }
    $erro = 'E-mail, nome de usuário ou senha inválidos.';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login · GS Group</title>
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
                <span class="auth-eyebrow">✦ Plataforma integrada</span>
                <h1>Organize ideias, prazos e equipes em um só lugar.</h1>
                <p>Um ambiente rápido, elegante e personalizável para gerenciar suas anotações em Markdown, lembretes no computador e permissões por nível.</p>

                <div class="auth-recursos">
                    <div class="recurso-item">
                        <span class="recurso-ico">🗒️</span>
                        <div>
                            <strong>Anotações em tela cheia</strong>
                            <span>Explorador de pastas, subpastas e formatação Markdown.</span>
                        </div>
                    </div>
                    <div class="recurso-item">
                        <span class="recurso-ico">⏰</span>
                        <div>
                            <strong>Lembretes no computador</strong>
                            <span>Notificações nativas vinculadas diretamente às suas notas.</span>
                        </div>
                    </div>
                    <div class="recurso-item">
                        <span class="recurso-ico">🛡️</span>
                        <div>
                            <strong>Hierarquia e perfis únicos</strong>
                            <span>5 níveis de permissão, capas, fotos e temas claro/escuro.</span>
                        </div>
                    </div>
                </div>
            </div>

            <footer class="auth-rodape">
                <span>✦ GS Group</span>
                <span>•</span>
                <?php if (GS_OFFLINE): ?>
                    <span class="auth-dl-link">📴 Versão Offline · dados salvos neste computador</span>
                <?php else: ?>
                    <a href="download.php" class="auth-dl-link">💻 Baixar versão para Windows (.exe)</a>
                <?php endif; ?>
            </footer>
        </section>

        <!-- Menu lateral moderno de acesso (direita) -->
        <aside class="auth-painel">
            <div class="auth-painel-topo">
                <nav class="auth-tabs" aria-label="Acesso">
                    <a href="index.php" class="ativo">Entrar</a>
                    <a href="cadastro.php">Criar conta</a>
                </nav>
                <div style="display:flex;align-items:center;gap:8px">
                    <button type="button" id="btn-servidor-app" class="update-btn servidor-btn" hidden title="Trocar entre Localhost e Servidor Dedicado">
                        <span id="servidor-btn-txt">🖥️ Localhost</span>
                    </button>
                    <span id="tema-slot"></span>
                </div>
            </div>

            <form class="auth-form" method="post">
                <div class="auth-form-head">
                    <h2><?= GS_OFFLINE ? 'GS Group Offline' : 'Bem-vindo de volta' ?></h2>
                    <p class="suave">
                        <?= GS_OFFLINE
                            ? 'Entre na sua conta local para manter seus arquivos salvos neste computador.'
                            : 'Acesse sua conta <strong>GS Group</strong> para continuar.' ?>
                    </p>
                </div>

                <?php if ($erro): ?><p class="msg erro"><?= e($erro) ?></p><?php endif; ?>
                <?php if ($sucesso): ?><p class="msg ok"><?= e($sucesso) ?></p><?php endif; ?>

                <label>E-mail ou nome de usuário
                    <input type="text" name="login" required autocomplete="username" placeholder="seu@email.com ou nome de usuário" value="<?= e($_POST['login'] ?? $_POST['email'] ?? '') ?>">
                </label>

                <label>Senha
                    <span class="senha-wrap">
                        <input type="password" name="senha" id="campo-senha" required autocomplete="current-password" placeholder="••••••••">
                        <button type="button" class="senha-ver" data-alvo="campo-senha" title="Mostrar ou ocultar senha">👁️</button>
                    </span>
                </label>

                <label class="check" style="padding: 2px 0; align-self: flex-start">
                    <input type="checkbox" name="lembrar" value="1" <?= !empty($_POST['lembrar']) ? 'checked' : '' ?>>
                    Manter conectado por 30 dias
                </label>

                <button type="submit" class="btn-auth">Entrar no GS Group →</button>

                <p class="auth-troca">Ainda não tem conta? <a href="cadastro.php">Cadastre-se gratuitamente</a></p>
            </form>

            <?php if (GS_OFFLINE): ?>
                <div class="auth-divisor"><span>ou</span></div>
                <form class="auth-temp-box" method="post">
                    <input type="hidden" name="acao" value="entrar_temporario">
                    <div class="auth-temp-aviso">
                        <strong>⚠️ Risco de perda de arquivos</strong>
                        <p>Você pode usar o app sem fazer login, mas suas anotações, pastas e lembretes ficam em uma <strong>sessão temporária</strong> e podem ser perdidos ao sair ou fechar o aplicativo.</p>
                    </div>
                    <button type="submit" class="botao secundario btn-temp">
                        ⚡ Usar sem login (modo temporário)
                    </button>
                </form>
            <?php endif; ?>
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

        (function () {
            var btnSrv = document.getElementById('btn-servidor-app');
            var txtSrv = document.getElementById('servidor-btn-txt');
            if (!btnSrv || !txtSrv || !window.gsConfig || !window.gsConfig.abrir) return;
            window.gsConfig.carregar().then(function (cfg) {
                if (!cfg) return;
                var ehRemoto = cfg.modo === 'remoto';
                btnSrv.hidden = false;
                btnSrv.classList.toggle('dedicado', ehRemoto);
                txtSrv.textContent = ehRemoto ? '🌐 Dedicado' : '🖥️ Localhost';
                btnSrv.title = (ehRemoto ? 'Servidor Dedicado: ' : 'Localhost: ') + (cfg.urlAtual || '') + ' · Clique para trocar';
            }).catch(function () {});
            btnSrv.addEventListener('click', function () {
                window.gsConfig.abrir();
            });
        })();
    </script>
</body>
</html>
