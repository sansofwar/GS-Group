<?php
require 'db.php';
$usuario = exigir_login();
$pagina  = 'perfil';
$uid     = (int) $usuario['id'];
$podePersonalizar = pode($usuario, 'personalizar_perfil');
$erro    = $_SESSION['perfil_erro'] ?? '';
$sucesso = $_SESSION['perfil_ok'] ?? '';
unset($_SESSION['perfil_erro'], $_SESSION['perfil_ok']);

// Perfil visualizado: próprio ou de outro usuário (?id=X)
$perfilId = isset($_GET['id']) && (int) $_GET['id'] > 0 ? (int) $_GET['id'] : $uid;
$ehMeuPerfil = ($perfilId === $uid);
$aba = ($ehMeuPerfil && ($_GET['aba'] ?? '') === 'config') ? 'config' : 'feed';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';
    if (!csrf_ok()) {
        $erro = 'Sessão expirada. Tente novamente.';
    } elseif ($acao === 'criar_post') {
        $textoPost = trim($_POST['conteudo_post'] ?? '');
        $imgPost = '';
        $resImg = salvar_imagem('imagem_post', 'post', $uid);
        if (is_array($resImg)) {
            if (isset($resImg['erro'])) {
                $erro = 'Imagem do post: ' . $resImg['erro'];
            } else {
                $imgPost = $resImg['ok'];
            }
        }
        if (!$erro && $textoPost === '' && $imgPost === '') {
            $erro = 'Escreva algo ou anexe uma imagem para publicar no feed.';
        }
        if (!$erro) {
            $pdo->prepare('INSERT INTO perfil_posts (usuario_id, conteudo, imagem) VALUES (?, ?, ?)')
                ->execute([$uid, mb_substr($textoPost, 0, 1000), $imgPost]);
            $_SESSION['perfil_ok'] = 'Publicação enviada para o seu feed!';
            header('Location: perfil.php');
            exit;
        }
        if ($erro && $imgPost !== '') {
            apagar_upload($imgPost);
        }
    } elseif ($acao === 'perfil') {
        $aba = 'config';
        $nome = trim($_POST['nome'] ?? '');
        $bio  = $podePersonalizar ? trim($_POST['bio'] ?? '') : $usuario['bio'];
        $cor  = $podePersonalizar ? cor_valida($_POST['cor'] ?? '') : $usuario['cor'];
        $foto = $usuario['foto'] ?? '';
        $capa = $usuario['capa'] ?? '';
        $novosArquivos = [];
        $antigosApagar = [];

        if ($nome === '') {
            $erro = 'O nome não pode ficar vazio.';
        } elseif (mb_strlen($bio) > 200) {
            $erro = 'A bio pode ter no máximo 200 caracteres.';
        }

        if (!$erro && $podePersonalizar) {
            if (!empty($_POST['remover_foto'])) {
                if ($foto !== '') $antigosApagar[] = $foto;
                $foto = '';
            } else {
                $resFoto = salvar_imagem('foto', 'avatar', $uid);
                if (is_array($resFoto)) {
                    if (isset($resFoto['erro'])) {
                        $erro = 'Foto de perfil: ' . $resFoto['erro'];
                    } else {
                        if ($foto !== '') $antigosApagar[] = $foto;
                        $foto = $resFoto['ok'];
                        $novosArquivos[] = $foto;
                    }
                }
            }

            if (!$erro) {
                if (!empty($_POST['remover_capa'])) {
                    if ($capa !== '') $antigosApagar[] = $capa;
                    $capa = '';
                } else {
                    $resCapa = salvar_imagem('capa', 'capa', $uid);
                    if (is_array($resCapa)) {
                        if (isset($resCapa['erro'])) {
                            $erro = 'Capa: ' . $resCapa['erro'];
                        } else {
                            if ($capa !== '') $antigosApagar[] = $capa;
                            $capa = $resCapa['ok'];
                            $novosArquivos[] = $capa;
                        }
                    }
                }
            }
        }

        if ($erro) {
            foreach ($novosArquivos as $a) apagar_upload($a);
        } else {
            $stmt = $pdo->prepare('UPDATE usuarios SET nome = ?, bio = ?, cor = ?, foto = ?, capa = ? WHERE id = ?');
            $stmt->execute([$nome, $bio, $cor, $foto, $capa, $uid]);
            foreach ($antigosApagar as $a) apagar_upload($a);
            $_SESSION['usuario_nome'] = $nome;
            $sucesso = 'Perfil atualizado!';
        }

    } elseif ($acao === 'senha') {
        $aba = 'config';
        $atual = $_POST['atual'] ?? '';
        $nova  = $_POST['nova'] ?? '';
        $conf  = $_POST['confirmar'] ?? '';

        if (!password_verify($atual, $usuario['senha'])) {
            $erro = 'Senha atual incorreta.';
        } elseif (strlen($nova) < 6) {
            $erro = 'A nova senha precisa ter pelo menos 6 caracteres.';
        } elseif ($nova !== $conf) {
            $erro = 'As novas senhas não conferem.';
        } else {
            $stmt = $pdo->prepare('UPDATE usuarios SET senha = ? WHERE id = ?');
            $stmt->execute([password_hash($nova, PASSWORD_DEFAULT), $uid]);
            $sucesso = 'Senha alterada com sucesso!';
        }
    } elseif ($acao === 'adicionar_amigo_perfil') {
        $alvoId = (int) ($_POST['alvo_id'] ?? 0);
        if ($alvoId > 0 && $alvoId !== $uid) {
            $sEx = $pdo->prepare('SELECT * FROM amizades WHERE (usuario_id = ? AND amigo_id = ?) OR (usuario_id = ? AND amigo_id = ?) LIMIT 1');
            $sEx->execute([$uid, $alvoId, $alvoId, $uid]);
            $ex = $sEx->fetch();
            if (!$ex) {
                $pdo->prepare("INSERT INTO amizades (usuario_id, amigo_id, status, notificado) VALUES (?, ?, 'pendente', 0)")
                    ->execute([$uid, $alvoId]);
                $_SESSION['perfil_ok'] = 'Pedido de amizade enviado!';
            } elseif ($ex['status'] === 'pendente' && (int) $ex['usuario_id'] === $alvoId) {
                $pdo->prepare("UPDATE amizades SET status = 'aceito', notificado = 1 WHERE id = ?")->execute([(int) $ex['id']]);
                $_SESSION['perfil_ok'] = 'Pedido de amizade aceito! Agora vocês são amigos.';
            }
        }
        header('Location: perfil.php?id=' . $alvoId);
        exit;
    }
    $usuario = exigir_login(); // recarrega dados atualizados
}

if ($ehMeuPerfil) {
    $alvoPerfil = $usuario;
} else {
    $sAlvo = $pdo->prepare('SELECT * FROM usuarios WHERE id = ?');
    $sAlvo->execute([$perfilId]);
    $alvoPerfil = $sAlvo->fetch();
    if (!$alvoPerfil) {
        header('Location: perfil.php');
        exit;
    }
}

$alvoId   = (int) $alvoPerfil['id'];
$presAlvo = $ehMeuPerfil
    ? ['online' => true, 'texto' => 'Disponível online', 'ultimo_br' => 'Ativo agora']
    : status_presenca($alvoPerfil['ultimo_acesso'] ?? '', $alvoPerfil['status_online'] ?? 0);

// Estado da amizade quando visita outro perfil
$amizadeStatus = null; // null | 'aceito' | 'enviado' | 'recebido'
if (!$ehMeuPerfil) {
    $sAm = $pdo->prepare('SELECT usuario_id, status FROM amizades WHERE (usuario_id = ? AND amigo_id = ?) OR (usuario_id = ? AND amigo_id = ?) LIMIT 1');
    $sAm->execute([$uid, $alvoId, $alvoId, $uid]);
    $amRow = $sAm->fetch();
    if ($amRow) {
        if ($amRow['status'] === 'aceito') $amizadeStatus = 'aceito';
        elseif ((int) $amRow['usuario_id'] === $uid) $amizadeStatus = 'enviado';
        else $amizadeStatus = 'recebido';
    }
}

// Carrega posts do feed do perfil visualizado
$sPosts = $pdo->prepare('SELECT p.*,
                                (SELECT COUNT(*) FROM perfil_post_likes l WHERE l.post_id = p.id) AS total_likes,
                                (SELECT COUNT(*) FROM perfil_post_likes l2 WHERE l2.post_id = p.id AND l2.usuario_id = ?) AS eu_curti
                         FROM perfil_posts p
                         WHERE p.usuario_id = ?
                         ORDER BY p.id DESC
                         LIMIT 30');
$sPosts->execute([$uid, $alvoId]);
$posts = $sPosts->fetchAll();

// Carrega comentários desses posts
$comentariosPorPost = [];
if ($posts) {
    $postIds = array_map(function ($p) { return (int) $p['id']; }, $posts);
    $ph = implode(',', array_fill(0, count($postIds), '?'));
    $sCom = $pdo->prepare("SELECT c.*, u.nome, u.cor, u.foto
                           FROM perfil_post_comentarios c
                           JOIN usuarios u ON u.id = c.usuario_id
                           WHERE c.post_id IN ($ph)
                           ORDER BY c.id ASC");
    $sCom->execute($postIds);
    foreach ($sCom->fetchAll() as $c) {
        $comentariosPorPost[(int) $c['post_id']][] = $c;
    }
}

$cor = cor_valida($usuario['cor']);
$temFoto = arquivo_upload_existe($usuario['foto'] ?? '');
$temCapa = arquivo_upload_existe($usuario['capa'] ?? '');
$cores = ['#4f46e5', '#06b6d4', '#10b981', '#f59e0b', '#ef4444', '#ec4899', '#8b5cf6', '#64748b'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $ehMeuPerfil ? 'Meu Perfil' : e($alvoPerfil['nome']) ?> · GS Group</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
    <script src="theme.js"></script>
</head>
<body class="app">
    <?php include 'nav.php'; ?>

    <main class="conteudo">
        <?php if ($erro): ?><p class="msg erro"><?= e($erro) ?></p><?php endif; ?>
        <?php if ($sucesso): ?><p class="msg ok"><?= e($sucesso) ?></p><?php endif; ?>

        <!-- Cabeçalho do Perfil -->
        <section class="card perfil-hero">
            <div class="perfil-capa" style="<?= capa_estilo($alvoPerfil) ?>"></div>
            <div class="perfil-info">
                <span class="avatar-presenca">
                    <?= avatar_html($alvoPerfil, 'grande') ?>
                    <span class="presenca-dot <?= $presAlvo['online'] ? 'online' : 'offline' ?>" title="<?= e($presAlvo['ultimo_br']) ?>"></span>
                </span>
                <div class="perfil-texto">
                    <h1><?= e($alvoPerfil['nome']) ?> <?= selo_cargo(cargo_usuario($alvoPerfil)) ?></h1>
                    <p class="bio"><?= $alvoPerfil['bio'] !== '' ? nl2br(e($alvoPerfil['bio'])) : '<em class="suave">Sem bio cadastrada.</em>' ?></p>
                    <p class="suave" style="font-size: .88rem">
                        <span class="presenca-badge <?= $presAlvo['online'] ? 'online' : 'offline' ?>" title="<?= e($presAlvo['ultimo_br']) ?>">
                            <?= $presAlvo['online'] ? '● Disponível online' : '○ ' . e($presAlvo['texto']) ?>
                        </span>
                        · 📝 <?= count($posts) ?> <?= count($posts) === 1 ? 'post' : 'posts' ?>
                    </p>
                </div>

                <div class="perfil-hero-acoes">
                    <?php if (!$ehMeuPerfil): ?>
                        <?php if ($amizadeStatus === 'aceito'): ?>
                            <span class="pill status-pill-online">🤝 Amigos</span>
                        <?php elseif ($amizadeStatus === 'enviado'): ?>
                            <span class="pill">⏳ Pedido enviado</span>
                        <?php else: ?>
                            <form method="post" style="display:inline">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="adicionar_amigo_perfil">
                                <input type="hidden" name="alvo_id" value="<?= $alvoId ?>">
                                <button type="submit" class="botao" style="padding: 8px 14px; font-size: .86rem">
                                    <?= $amizadeStatus === 'recebido' ? '✅ Aceitar amizade' : '➕ Adicionar amigo' ?>
                                </button>
                            </form>
                        <?php endif; ?>
                        <a class="botao secundario" href="amigos.php" style="padding: 8px 14px; font-size: .86rem">← Amigos</a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($ehMeuPerfil): ?>
                <div class="perfil-abas">
                    <a href="perfil.php" class="perfil-aba <?= $aba === 'feed' ? 'ativo' : '' ?>">📝 Feed de Posts (<?= count($posts) ?>)</a>
                    <a href="perfil.php?aba=config" class="perfil-aba <?= $aba === 'config' ? 'ativo' : '' ?>">⚙️ Personalizar perfil</a>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($aba === 'feed'): ?>
            <div class="feed-wrap">
                <?php if ($ehMeuPerfil): ?>
                    <form class="card feed-composer" method="post" enctype="multipart/form-data">
                        <?= csrf_campo() ?>
                        <input type="hidden" name="acao" value="criar_post">
                        <div class="feed-composer-topo">
                            <?= avatar_html($usuario) ?>
                            <textarea name="conteudo_post" rows="3" maxlength="1000" placeholder="No que você está pensando? Compartilhe uma atualização no seu perfil..."></textarea>
                        </div>
                        <div class="feed-composer-rodape">
                            <label class="feed-anexo-btn" title="Anexar uma imagem opcional">
                                📷 Foto
                                <input type="file" name="imagem_post" id="campo-img-post" accept="image/jpeg,image/png,image/webp,image/gif" hidden>
                            </label>
                            <span id="nome-img-post" class="suave" style="font-size: .8rem"></span>
                            <button type="submit" style="margin-left: auto; padding: 8px 18px; font-size: .9rem">🚀 Publicar</button>
                        </div>
                    </form>
                <?php endif; ?>

                <div class="feed-lista" id="feed-lista" data-csrf="<?= e(csrf_token()) ?>">
                    <?php if (!$posts): ?>
                        <section class="card" style="text-align: center; padding: 36px 24px">
                            <div style="font-size: 2.3rem">📝</div>
                            <p><strong>Nenhuma publicação por aqui ainda.</strong></p>
                            <p class="suave">
                                <?= $ehMeuPerfil ? 'Publique algo acima para iniciar o feed do seu perfil!' : e($alvoPerfil['nome']) . ' ainda não fez nenhuma publicação.' ?>
                            </p>
                        </section>
                    <?php else: ?>
                        <?php foreach ($posts as $p):
                            $pid = (int) $p['id'];
                            $curtido = ((int) $p['eu_curti']) > 0;
                            $qtdLikes = (int) $p['total_likes'];
                            $coms = $comentariosPorPost[$pid] ?? [];
                            $temImgPost = arquivo_upload_existe($p['imagem'] ?? '');
                        ?>
                            <article class="card feed-post" data-post-id="<?= $pid ?>">
                                <header class="feed-post-topo">
                                    <a class="feed-autor" href="perfil.php?id=<?= $alvoId ?>">
                                        <?= avatar_html($alvoPerfil) ?>
                                        <div>
                                            <div class="amigo-nome-linha">
                                                <strong><?= e($alvoPerfil['nome']) ?></strong>
                                                <?= selo_cargo(cargo_usuario($alvoPerfil)) ?>
                                            </div>
                                            <span class="suave" style="font-size: .78rem"><?= data_br($p['criado_em']) ?></span>
                                        </div>
                                    </a>
                                    <?php if ($ehMeuPerfil): ?>
                                        <button type="button" class="mini btn-excluir-post" data-post-id="<?= $pid ?>" title="Excluir publicação">🗑️</button>
                                    <?php endif; ?>
                                </header>

                                <?php if (trim($p['conteudo']) !== ''): ?>
                                    <div class="feed-post-texto"><?= nl2br(e($p['conteudo'])) ?></div>
                                <?php endif; ?>

                                <?php if ($temImgPost): ?>
                                    <div class="feed-post-midia">
                                        <img src="<?= e($p['imagem']) ?>" alt="Imagem da publicação" loading="lazy">
                                    </div>
                                <?php endif; ?>

                                <div class="feed-post-acoes">
                                    <button type="button" class="feed-acao-btn btn-like<?= $curtido ? ' curtido' : '' ?>" data-post-id="<?= $pid ?>">
                                        <span class="like-ico"><?= $curtido ? '❤️' : '🤍' ?></span>
                                        <span class="like-qtd"><?= $qtdLikes ?></span>
                                        <span class="like-lbl"><?= $qtdLikes === 1 ? 'Curtida' : 'Curtidas' ?></span>
                                    </button>
                                    <button type="button" class="feed-acao-btn btn-focar-com" data-post-id="<?= $pid ?>">
                                        💬 <span class="com-qtd"><?= count($coms) ?></span>
                                        <span><?= count($coms) === 1 ? 'Comentário' : 'Comentários' ?></span>
                                    </button>
                                </div>

                                <div class="feed-comentarios-wrap">
                                    <div class="feed-comentarios-lista" id="coms-<?= $pid ?>">
                                        <?php foreach ($coms as $c):
                                            $podeDelCom = ((int) $c['usuario_id'] === $uid) || $ehMeuPerfil;
                                        ?>
                                            <div class="feed-com-item" data-com-id="<?= (int) $c['id'] ?>">
                                                <a href="perfil.php?id=<?= (int) $c['usuario_id'] ?>"><?= avatar_html($c, 'mini-av') ?></a>
                                                <div class="feed-com-bolha">
                                                    <div class="feed-com-meta">
                                                        <a href="perfil.php?id=<?= (int) $c['usuario_id'] ?>"><strong><?= e($c['nome']) ?></strong></a>
                                                        <span class="suave"><?= data_br($c['criado_em']) ?></span>
                                                        <?php if ($podeDelCom): ?>
                                                            <button type="button" class="mini btn-excluir-com" data-com-id="<?= (int) $c['id'] ?>" data-post-id="<?= $pid ?>" title="Excluir comentário">✕</button>
                                                        <?php endif; ?>
                                                    </div>
                                                    <p><?= nl2br(e($c['conteudo'])) ?></p>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>

                                    <form class="feed-com-form" data-post-id="<?= $pid ?>">
                                        <?= avatar_html($usuario, 'mini-av') ?>
                                        <input type="text" name="conteudo" maxlength="500" placeholder="Escreva um comentário..." required>
                                        <button type="submit">Enviar</button>
                                    </form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

        <?php else: ?>
            <div class="perfil-grid">
            <form class="card" method="post" enctype="multipart/form-data">
                <h1>Personalizar perfil</h1>
                <?= csrf_campo() ?>
                <input type="hidden" name="acao" value="perfil">

                <!-- Pré-visualização ao vivo do cartão de perfil -->
                <div class="perfil-preview-card">
                    <div class="perfil-capa preview-capa" id="preview-capa" style="<?= capa_estilo($usuario) ?>"></div>
                    <div class="preview-corpo">
                        <?= avatar_html($usuario, 'grande', 'preview-avatar') ?>
                        <div class="preview-dados">
                            <div class="preview-linha">
                                <strong id="preview-nome"><?= e($usuario['nome']) ?></strong>
                                <?= selo_cargo(cargo_usuario($usuario)) ?>
                            </div>
                            <p class="suave preview-bio" id="preview-bio"><?= $usuario['bio'] !== '' ? e($usuario['bio']) : 'Sua bio aparecerá aqui...' ?></p>
                            <p class="suave" style="font-size: .82rem"><?= e($usuario['email']) ?></p>
                        </div>
                    </div>
                </div>

                <label>Nome
                    <input type="text" name="nome" id="campo-nome" required value="<?= e($usuario['nome']) ?>">
                </label>

                <?php if (!$podePersonalizar): ?>
                    <p class="msg aviso">👀 Seu cargo (<strong>Visitante</strong>) permite alterar apenas nome e senha. Foto de perfil, capa, bio e cor exigem cargo <strong>Usuário</strong> ou superior.</p>
                <?php endif; ?>

                <div class="upload-grade">
                    <div class="upload-box">
                        <span class="upload-titulo">🖼️ Foto de perfil</span>
                        <span class="suave" style="font-size: .8rem">JPG, PNG, WebP ou GIF · até 4 MB</span>
                        <input type="file" name="foto" id="campo-foto" accept="image/jpeg,image/png,image/webp,image/gif" <?= $podePersonalizar ? '' : 'disabled' ?>>
                        <?php if ($temFoto && $podePersonalizar): ?>
                            <label class="check upload-remover">
                                <input type="checkbox" name="remover_foto" id="remover-foto" value="1">
                                Remover foto atual
                            </label>
                        <?php endif; ?>
                    </div>

                    <div class="upload-box">
                        <span class="upload-titulo">🌄 Capa do perfil</span>
                        <span class="suave" style="font-size: .8rem">Recomendado horizontal · até 4 MB</span>
                        <input type="file" name="capa" id="campo-capa" accept="image/jpeg,image/png,image/webp,image/gif" <?= $podePersonalizar ? '' : 'disabled' ?>>
                        <?php if ($temCapa && $podePersonalizar): ?>
                            <label class="check upload-remover">
                                <input type="checkbox" name="remover_capa" id="remover-capa" value="1">
                                Remover capa atual
                            </label>
                        <?php endif; ?>
                    </div>
                </div>

                <label>Bio <small class="suave">(máx. 200 caracteres)</small>
                    <textarea name="bio" id="campo-bio" rows="3" maxlength="200" placeholder="Fale um pouco sobre você..." <?= $podePersonalizar ? '' : 'disabled' ?>><?= e($usuario['bio']) ?></textarea>
                </label>

                <fieldset class="cores" <?= $podePersonalizar ? '' : 'disabled' ?>>
                    <legend>Cor de destaque <small class="suave">(usada quando não há foto/capa)</small></legend>
                    <?php foreach ($cores as $c): ?>
                        <label class="cor-opcao" title="<?= $c ?>">
                            <input type="radio" name="cor" value="<?= $c ?>" <?= strcasecmp($c, $cor) === 0 ? 'checked' : '' ?>>
                            <span style="background: <?= $c ?>"></span>
                        </label>
                    <?php endforeach; ?>
                    <label class="cor-opcao personalizada" title="Cor personalizada">
                        <input type="radio" name="cor" id="cor-custom-radio" value="<?= e($cor) ?>" <?= in_array(strtolower($cor), $cores) ? '' : 'checked' ?>>
                        <input type="color" id="cor-custom" value="<?= e($cor) ?>">
                    </label>
                </fieldset>

                <button type="submit">💾 Salvar perfil</button>
            </form>

            <form class="card" method="post">
                <h2>🔒 Alterar senha</h2>
                <?= csrf_campo() ?>
                <input type="hidden" name="acao" value="senha">
                <label>Senha atual
                    <input type="password" name="atual" required>
                </label>
                <label>Nova senha
                    <input type="password" name="nova" required minlength="6">
                </label>
                <label>Confirmar nova senha
                    <input type="password" name="confirmar" required minlength="6">
                </label>
                <button type="submit">Alterar senha</button>
            </form>
            </div>
        <?php endif; ?>
    </main>

    <script>
        (function () {
            // ===== Interações do Feed (likes, comentários, excluir) =====
            var feedLista = document.getElementById('feed-lista');
            var campoImgPost = document.getElementById('campo-img-post');
            var nomeImgPost = document.getElementById('nome-img-post');

            if (campoImgPost && nomeImgPost) {
                campoImgPost.addEventListener('change', function () {
                    nomeImgPost.textContent = campoImgPost.files[0] ? ('📎 ' + campoImgPost.files[0].name) : '';
                });
            }

            function esc(s) {
                var d = document.createElement('div');
                d.textContent = s == null ? '' : s;
                return d.innerHTML;
            }

            if (feedLista) {
                var csrf = feedLista.dataset.csrf || '';

                feedLista.addEventListener('click', function (e) {
                    var btnLike = e.target.closest('.btn-like');
                    if (btnLike) {
                        var postId = btnLike.dataset.postId;
                        var body = new URLSearchParams();
                        body.set('csrf', csrf);
                        body.set('acao', 'like');
                        body.set('post_id', postId);
                        btnLike.disabled = true;
                        fetch('api_feed.php', { method: 'POST', credentials: 'same-origin', body: body })
                            .then(function (r) { return r.json(); })
                            .then(function (res) {
                                if (res && res.ok) {
                                    btnLike.classList.toggle('curtido', !!res.curtido);
                                    btnLike.querySelector('.like-ico').textContent = res.curtido ? '❤️' : '🤍';
                                    btnLike.querySelector('.like-qtd').textContent = res.total_likes;
                                    btnLike.querySelector('.like-lbl').textContent = res.total_likes === 1 ? 'Curtida' : 'Curtidas';
                                }
                            })
                            .finally(function () { btnLike.disabled = false; });
                        return;
                    }

                    var btnFocar = e.target.closest('.btn-focar-com');
                    if (btnFocar) {
                        var card = btnFocar.closest('.feed-post');
                        var inp = card ? card.querySelector('.feed-com-form input[name="conteudo"]') : null;
                        if (inp) inp.focus();
                        return;
                    }

                    var btnDelCom = e.target.closest('.btn-excluir-com');
                    if (btnDelCom) {
                        if (!confirm('Excluir este comentário?')) return;
                        var comId = btnDelCom.dataset.comId;
                        var pId = btnDelCom.dataset.postId;
                        var bodyC = new URLSearchParams();
                        bodyC.set('csrf', csrf);
                        bodyC.set('acao', 'excluir_comentario');
                        bodyC.set('comentario_id', comId);
                        fetch('api_feed.php', { method: 'POST', credentials: 'same-origin', body: bodyC })
                            .then(function (r) { return r.json(); })
                            .then(function (res) {
                                if (res && res.ok) {
                                    var item = btnDelCom.closest('.feed-com-item');
                                    if (item) item.remove();
                                    var postEl = feedLista.querySelector('.feed-post[data-post-id="' + pId + '"]');
                                    if (postEl) {
                                        var q = postEl.querySelector('.com-qtd');
                                        if (q) q.textContent = res.total_comentarios;
                                    }
                                }
                            });
                        return;
                    }

                    var btnDelPost = e.target.closest('.btn-excluir-post');
                    if (btnDelPost) {
                        if (!confirm('Excluir esta publicação e todos os seus comentários?')) return;
                        var pid = btnDelPost.dataset.postId;
                        var bodyP = new URLSearchParams();
                        bodyP.set('csrf', csrf);
                        bodyP.set('acao', 'excluir_post');
                        bodyP.set('post_id', pid);
                        fetch('api_feed.php', { method: 'POST', credentials: 'same-origin', body: bodyP })
                            .then(function (r) { return r.json(); })
                            .then(function (res) {
                                if (res && res.ok) {
                                    var postEl = btnDelPost.closest('.feed-post');
                                    if (postEl) postEl.remove();
                                }
                            });
                    }
                });

                feedLista.addEventListener('submit', function (e) {
                    var formCom = e.target.closest('.feed-com-form');
                    if (!formCom) return;
                    e.preventDefault();
                    var postId = formCom.dataset.postId;
                    var inp = formCom.querySelector('input[name="conteudo"]');
                    var btn = formCom.querySelector('button[type="submit"]');
                    var texto = inp ? inp.value.trim() : '';
                    if (!texto) return;

                    var body = new URLSearchParams();
                    body.set('csrf', csrf);
                    body.set('acao', 'comentar');
                    body.set('post_id', postId);
                    body.set('conteudo', texto);

                    if (btn) btn.disabled = true;
                    fetch('api_feed.php', { method: 'POST', credentials: 'same-origin', body: body })
                        .then(function (r) { return r.json(); })
                        .then(function (res) {
                            if (res && res.ok && res.comentario) {
                                var c = res.comentario;
                                var listaComs = document.getElementById('coms-' + postId);
                                if (listaComs) {
                                    var avHtml = c.foto
                                        ? '<span class="avatar mini-av tem-foto" style="background:' + esc(c.cor) + '"><img src="' + esc(c.foto) + '" alt="' + esc(c.nome) + '"></span>'
                                        : '<span class="avatar mini-av" style="background:' + esc(c.cor) + '">' + esc(c.inicial) + '</span>';
                                    var html = '<div class="feed-com-item" data-com-id="' + c.id + '">'
                                             +   '<a href="perfil.php?id=' + c.usuario_id + '">' + avHtml + '</a>'
                                             +   '<div class="feed-com-bolha">'
                                             +     '<div class="feed-com-meta">'
                                             +       '<a href="perfil.php?id=' + c.usuario_id + '"><strong>' + esc(c.nome) + '</strong></a>'
                                             +       '<span class="suave">' + esc(c.criado_em_br) + '</span>'
                                             +       '<button type="button" class="mini btn-excluir-com" data-com-id="' + c.id + '" data-post-id="' + postId + '" title="Excluir comentário">✕</button>'
                                             +     '</div>'
                                             +     '<p>' + esc(c.conteudo).replace(/\n/g, '<br>') + '</p>'
                                             +   '</div>'
                                             + '</div>';
                                    listaComs.insertAdjacentHTML('beforeend', html);
                                }
                                var postEl = formCom.closest('.feed-post');
                                if (postEl) {
                                    var q = postEl.querySelector('.com-qtd');
                                    if (q) q.textContent = res.total_comentarios;
                                }
                                if (inp) inp.value = '';
                            }
                        })
                        .finally(function () { if (btn) btn.disabled = false; });
                });
            }

            // ===== Pré-visualização ao vivo da aba "Personalizar perfil" =====
            var avatar      = document.getElementById('preview-avatar');
            if (!avatar) return;
            var capa        = document.getElementById('preview-capa');
            var nome        = document.getElementById('campo-nome');
            var bio         = document.getElementById('campo-bio');
            var previewNome = document.getElementById('preview-nome');
            var previewBio  = document.getElementById('preview-bio');
            var custom      = document.getElementById('cor-custom');
            var customRadio = document.getElementById('cor-custom-radio');
            var campoFoto   = document.getElementById('campo-foto');
            var campoCapa   = document.getElementById('campo-capa');
            var remFoto     = document.getElementById('remover-foto');
            var remCapa     = document.getElementById('remover-capa');

            var fotoOriginal = <?= json_encode($temFoto ? $usuario['foto'] : '') ?>;
            var capaOriginal = <?= json_encode($temCapa ? $usuario['capa'] : '') ?>;
            var corAtual     = <?= json_encode($cor) ?>;
            var urlFotoTmp   = '';
            var urlCapaTmp   = '';

            function renderAvatar() {
                var src = urlFotoTmp || (!remFoto || !remFoto.checked ? fotoOriginal : '');
                avatar.style.background = corAtual;
                if (src) {
                    avatar.classList.add('tem-foto');
                    avatar.innerHTML = '<img src="' + src + '" alt="">';
                } else {
                    avatar.classList.remove('tem-foto');
                    avatar.textContent = (nome.value.trim()[0] || '?').toUpperCase();
                }
            }

            function renderCapa() {
                var src = urlCapaTmp || (!remCapa || !remCapa.checked ? capaOriginal : '');
                if (src) {
                    capa.style.background = '';
                    capa.style.backgroundImage = 'url("' + src + '")';
                    capa.style.backgroundColor = corAtual;
                } else {
                    capa.style.backgroundImage = '';
                    capa.style.background = 'linear-gradient(135deg, ' + corAtual + ', var(--primaria))';
                }
            }

            nome.addEventListener('input', function () {
                var v = nome.value.trim();
                previewNome.textContent = v || 'Seu nome';
                if (!avatar.classList.contains('tem-foto')) {
                    avatar.textContent = (v[0] || '?').toUpperCase();
                }
            });

            if (bio) {
                bio.addEventListener('input', function () {
                    previewBio.textContent = bio.value.trim() || 'Sua bio aparecerá aqui...';
                });
            }

            document.querySelectorAll('input[name="cor"]').forEach(function (r) {
                r.addEventListener('change', function () {
                    corAtual = r.value;
                    renderAvatar();
                    renderCapa();
                });
            });

            if (custom) {
                custom.addEventListener('input', function () {
                    corAtual = custom.value;
                    customRadio.value = custom.value;
                    customRadio.checked = true;
                    renderAvatar();
                    renderCapa();
                });
            }

            if (campoFoto) {
                campoFoto.addEventListener('change', function () {
                    if (urlFotoTmp) URL.revokeObjectURL(urlFotoTmp);
                    urlFotoTmp = campoFoto.files[0] ? URL.createObjectURL(campoFoto.files[0]) : '';
                    if (urlFotoTmp && remFoto) remFoto.checked = false;
                    renderAvatar();
                });
            }

            if (campoCapa) {
                campoCapa.addEventListener('change', function () {
                    if (urlCapaTmp) URL.revokeObjectURL(urlCapaTmp);
                    urlCapaTmp = campoCapa.files[0] ? URL.createObjectURL(campoCapa.files[0]) : '';
                    if (urlCapaTmp && remCapa) remCapa.checked = false;
                    renderCapa();
                });
            }

            if (remFoto) remFoto.addEventListener('change', function () {
                if (remFoto.checked && campoFoto) { campoFoto.value = ''; urlFotoTmp = ''; }
                renderAvatar();
            });

            if (remCapa) remCapa.addEventListener('change', function () {
                if (remCapa.checked && campoCapa) { campoCapa.value = ''; urlCapaTmp = ''; }
                renderCapa();
            });
        })();
    </script>
</body>
</html>
