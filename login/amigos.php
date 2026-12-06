<?php
require 'db.php';
$usuario = exigir_login();
$pagina  = 'amigos';
$uid     = (int) $usuario['id'];
$erro    = $_SESSION['amigos_erro'] ?? '';
$sucesso = $_SESSION['amigos_ok'] ?? '';
unset($_SESSION['amigos_erro'], $_SESSION['amigos_ok']);

function voltar_amigos($msg = '', $ehErro = false) {
    if ($msg !== '') {
        $_SESSION[$ehErro ? 'amigos_erro' : 'amigos_ok'] = $msg;
    }
    header('Location: amigos.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        voltar_amigos('Sessão expirada. Tente novamente.', true);
    }

    $acao = $_POST['acao'] ?? '';

    switch ($acao) {
        case 'adicionar':
            $alvoTxt = trim($_POST['alvo'] ?? '');
            if ($alvoTxt === '') {
                voltar_amigos('Informe o nome ou e-mail do usuário.', true);
            }
            $s = $pdo->prepare('SELECT id, nome FROM usuarios WHERE LOWER(email) = LOWER(?) OR LOWER(nome) = LOWER(?) LIMIT 1');
            $s->execute([$alvoTxt, $alvoTxt]);
            $alvo = $s->fetch();
            if (!$alvo) {
                voltar_amigos("Usuário \"$alvoTxt\" não encontrado.", true);
            }
            $alvoId = (int) $alvo['id'];
            if ($alvoId === $uid) {
                voltar_amigos('Você não pode adicionar a si mesmo.', true);
            }

            $sEx = $pdo->prepare('SELECT * FROM amizades WHERE (usuario_id = ? AND amigo_id = ?) OR (usuario_id = ? AND amigo_id = ?) LIMIT 1');
            $sEx->execute([$uid, $alvoId, $alvoId, $uid]);
            $ex = $sEx->fetch();

            if ($ex) {
                if ($ex['status'] === 'aceito') {
                    voltar_amigos("{$alvo['nome']} já está na sua lista de amigos.", true);
                }
                if ((int) $ex['usuario_id'] === $alvoId) {
                    // O outro usuário já tinha enviado um pedido -> aceita automaticamente
                    $pdo->prepare("UPDATE amizades SET status = 'aceito', notificado = 1 WHERE id = ?")
                        ->execute([(int) $ex['id']]);
                    voltar_amigos("Você e {$alvo['nome']} agora são amigos!");
                }
                voltar_amigos("Você já enviou um pedido de amizade para {$alvo['nome']}. Aguardando resposta.", true);
            }

            $pdo->prepare("INSERT INTO amizades (usuario_id, amigo_id, status, notificado) VALUES (?, ?, 'pendente', 0)")
                ->execute([$uid, $alvoId]);
            voltar_amigos("Pedido de amizade enviado para {$alvo['nome']}!");

        case 'aceitar':
            $amizadeId = (int) ($_POST['amizade_id'] ?? 0);
            $s = $pdo->prepare("SELECT a.id, u.nome FROM amizades a JOIN usuarios u ON u.id = a.usuario_id WHERE a.id = ? AND a.amigo_id = ? AND a.status = 'pendente'");
            $s->execute([$amizadeId, $uid]);
            $ped = $s->fetch();
            if ($ped) {
                $pdo->prepare("UPDATE amizades SET status = 'aceito', notificado = 1 WHERE id = ?")
                    ->execute([$amizadeId]);
                voltar_amigos("Você e {$ped['nome']} agora são amigos!");
            }
            voltar_amigos('Pedido de amizade não encontrado.', true);

        case 'recusar':
            $amizadeId = (int) ($_POST['amizade_id'] ?? 0);
            $pdo->prepare("DELETE FROM amizades WHERE id = ? AND amigo_id = ? AND status = 'pendente'")
                ->execute([$amizadeId, $uid]);
            voltar_amigos('Pedido de amizade recusado.');

        case 'cancelar':
            $amizadeId = (int) ($_POST['amizade_id'] ?? 0);
            $pdo->prepare("DELETE FROM amizades WHERE id = ? AND usuario_id = ? AND status = 'pendente'")
                ->execute([$amizadeId, $uid]);
            voltar_amigos('Convite de amizade cancelado.');

        case 'remover':
            $amizadeId = (int) ($_POST['amizade_id'] ?? 0);
            $pdo->prepare("DELETE FROM amizades WHERE id = ? AND (usuario_id = ? OR amigo_id = ?) AND status = 'aceito'")
                ->execute([$amizadeId, $uid, $uid]);
            voltar_amigos('Amigo removido da sua lista.');
    }
}

$amigos = listar_amigos($uid);
$qtdOnline = 0;
foreach ($amigos as $a) {
    if ($a['presenca']['online']) $qtdOnline++;
}
$qtdOffline = count($amigos) - $qtdOnline;

// Pedidos recebidos pendentes
$sRec = $pdo->prepare("SELECT a.id AS amizade_id, a.criado_em, u.id, u.nome, u.email, u.cor, u.foto, u.cargo, u.admin
                       FROM amizades a
                       JOIN usuarios u ON u.id = a.usuario_id
                       WHERE a.amigo_id = ? AND a.status = 'pendente'
                       ORDER BY a.criado_em DESC");
$sRec->execute([$uid]);
$recebidos = $sRec->fetchAll();

// Pedidos enviados pendentes
$sEnv = $pdo->prepare("SELECT a.id AS amizade_id, a.criado_em, u.id, u.nome, u.email, u.cor, u.foto, u.cargo, u.admin
                       FROM amizades a
                       JOIN usuarios u ON u.id = a.amigo_id
                       WHERE a.usuario_id = ? AND a.status = 'pendente'
                       ORDER BY a.criado_em DESC");
$sEnv->execute([$uid]);
$enviados = $sEnv->fetchAll();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Amigos · GS Group</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
    <script src="theme.js"></script>
</head>
<body class="app">
    <?php include 'nav.php'; ?>

    <main class="conteudo">
        <section class="card">
            <div class="admin-topo">
                <div>
                    <h1>👥 Lista de Amigos</h1>
                    <p class="suave">Veja quem está disponível online agora e há quanto tempo cada amigo está offline.</p>
                </div>
                <div class="limites-pills" id="amigos-resumo">
                    <span class="pill status-pill-online">🟢 <strong id="qtd-online"><?= $qtdOnline ?></strong> online</span>
                    <span class="pill">⚪ <strong id="qtd-offline"><?= $qtdOffline ?></strong> offline</span>
                    <span class="pill">👥 <strong id="qtd-total"><?= count($amigos) ?></strong> total</span>
                </div>
            </div>

            <?php if ($erro): ?><p class="msg erro"><?= e($erro) ?></p><?php endif; ?>
            <?php if ($sucesso): ?><p class="msg ok"><?= e($sucesso) ?></p><?php endif; ?>

            <form method="post" class="amigo-add-form">
                <?= csrf_campo() ?>
                <input type="hidden" name="acao" value="adicionar">
                <input type="text" name="alvo" placeholder="Adicionar amigo por nome ou e-mail..." required>
                <button type="submit">➕ Enviar pedido</button>
            </form>
        </section>

        <?php if ($recebidos): ?>
            <section class="card">
                <h2>📩 Pedidos de amizade recebidos (<?= count($recebidos) ?>)</h2>
                <div class="amigos-lista">
                    <?php foreach ($recebidos as $r): ?>
                        <div class="amigo-item">
                            <div class="amigo-esq">
                                <?= avatar_html($r) ?>
                                <div class="amigo-dados">
                                    <div class="amigo-nome-linha">
                                        <strong><?= e($r['nome']) ?></strong>
                                        <?= selos_cargos($r) ?>
                                    </div>
                                    <span class="suave"><?= e($r['email']) ?> · enviado em <?= data_br($r['criado_em']) ?></span>
                                </div>
                            </div>
                            <div class="amigo-acoes">
                                <form method="post" style="display:inline">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="acao" value="aceitar">
                                    <input type="hidden" name="amizade_id" value="<?= (int) $r['amizade_id'] ?>">
                                    <button type="submit" class="botao" style="padding: 7px 14px; font-size: .85rem">✅ Aceitar</button>
                                </form>
                                <form method="post" style="display:inline">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="acao" value="recusar">
                                    <input type="hidden" name="amizade_id" value="<?= (int) $r['amizade_id'] ?>">
                                    <button type="submit" class="botao secundario" style="padding: 7px 14px; font-size: .85rem">✕ Recusar</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <section class="card">
            <div class="admin-topo">
                <h2>🟢 Meus amigos</h2>
                <input type="search" id="filtro-amigos" placeholder="🔍 Filtrar amigos..." style="max-width: 260px; padding: 8px 12px; font-size: .88rem">
            </div>

            <div class="amigos-lista" id="lista-amigos">
                <?php if (!$amigos): ?>
                    <div class="nota-vazio-box" style="margin: 8px 0">
                        <div style="font-size: 2.2rem">🤝</div>
                        <p><strong>Você ainda não tem amigos adicionados.</strong></p>
                        <p class="suave">Use o campo acima para enviar um pedido de amizade por nome ou e-mail.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($amigos as $a):
                        $on = $a['presenca']['online'];
                    ?>
                        <div class="amigo-item <?= $on ? 'is-online' : 'is-offline' ?>" data-nome="<?= e(mb_strtolower($a['nome'] . ' ' . $a['email'])) ?>">
                            <div class="amigo-esq">
                                <span class="avatar-presenca">
                                    <?= avatar_html($a) ?>
                                    <span class="presenca-dot <?= $on ? 'online' : 'offline' ?>" title="<?= e($a['presenca']['ultimo_br']) ?>"></span>
                                </span>
                                <div class="amigo-dados">
                                    <div class="amigo-nome-linha">
                                        <strong><?= e($a['nome']) ?></strong>
                                        <?= selos_cargos($a) ?>
                                    </div>
                                    <div class="amigo-status-linha">
                                        <span class="presenca-badge <?= $on ? 'online' : 'offline' ?>" title="<?= e($a['presenca']['ultimo_br']) ?>">
                                            <?= $on ? '● Disponível online' : '○ ' . e($a['presenca']['texto']) ?>
                                        </span>
                                        <span class="suave">· <?= e($a['email']) ?></span>
                                    </div>
                                    <?php if ($a['bio'] !== ''): ?>
                                        <p class="amigo-bio"><?= e(mb_substr($a['bio'], 0, 110)) ?></p>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="amigo-acoes">
                                <button type="button" class="botao" style="padding: 7px 12px; font-size: .82rem" onclick="if(window.gsAbrirChatAmigo)window.gsAbrirChatAmigo(<?= (int) $a['id'] ?>)" title="Abrir conversa no chat">💬 Conversar</button>
                                <a class="botao secundario" href="perfil.php?id=<?= (int) $a['id'] ?>" style="padding: 7px 12px; font-size: .82rem" title="Ver perfil e feed">👤 Perfil</a>
                                <form method="post" onsubmit="return confirm('Remover <?= e($a['nome']) ?> da sua lista de amigos?')">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="acao" value="remover">
                                    <input type="hidden" name="amizade_id" value="<?= (int) $a['amizade_id'] ?>">
                                    <button type="submit" class="botao secundario" style="padding: 7px 12px; font-size: .82rem" title="Remover amigo">Remover</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($enviados): ?>
            <section class="card">
                <h2>⏳ Convites enviados (<?= count($enviados) ?>)</h2>
                <div class="amigos-lista">
                    <?php foreach ($enviados as $ev): ?>
                        <div class="amigo-item">
                            <div class="amigo-esq">
                                <?= avatar_html($ev) ?>
                                <div class="amigo-dados">
                                    <div class="amigo-nome-linha">
                                        <strong><?= e($ev['nome']) ?></strong>
                                        <span class="selo">Aguardando aceitação</span>
                                    </div>
                                    <span class="suave"><?= e($ev['email']) ?> · enviado em <?= data_br($ev['criado_em']) ?></span>
                                </div>
                            </div>
                            <div class="amigo-acoes">
                                <form method="post">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="acao" value="cancelar">
                                    <input type="hidden" name="amizade_id" value="<?= (int) $ev['amizade_id'] ?>">
                                    <button type="submit" class="botao secundario" style="padding: 7px 12px; font-size: .82rem">Cancelar</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
    </main>

    <script>
    (function () {
        var csrf = <?= json_encode(csrf_token()) ?>;
        var filtro = document.getElementById('filtro-amigos');
        var lista = document.getElementById('lista-amigos');

        function esc(s) {
            var d = document.createElement('div');
            d.textContent = s == null ? '' : s;
            return d.innerHTML;
        }

        function aplicarFiltro() {
            if (!filtro || !lista) return;
            var q = filtro.value.trim().toLowerCase();
            lista.querySelectorAll('.amigo-item').forEach(function (el) {
                var txt = el.dataset.nome || '';
                el.hidden = q !== '' && txt.indexOf(q) === -1;
            });
        }

        if (filtro) {
            filtro.addEventListener('input', aplicarFiltro);
        }

        function avatarHtml(a) {
            if (a.foto) {
                return '<span class="avatar tem-foto" style="background:' + esc(a.cor) + '"><img src="' + esc(a.foto) + '" alt="' + esc(a.nome) + '"></span>';
            }
            return '<span class="avatar" style="background:' + esc(a.cor) + '">' + esc(a.inicial) + '</span>';
        }

        function atualizarPresenca() {
            fetch('api_amigos.php', { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (d) {
                    if (!d) return;
                    var qOn = document.getElementById('qtd-online');
                    var qOff = document.getElementById('qtd-offline');
                    var qTot = document.getElementById('qtd-total');
                    if (qOn) qOn.textContent = d.online;
                    if (qOff) qOff.textContent = d.offline;
                    if (qTot) qTot.textContent = d.total;

                    if (!lista) return;
                    if (!d.amigos || !d.amigos.length) {
                        lista.innerHTML = '<div class="nota-vazio-box" style="margin: 8px 0"><div style="font-size: 2.2rem">🤝</div><p><strong>Você ainda não tem amigos adicionados.</strong></p><p class="suave">Use o campo acima para enviar um pedido de amizade por nome ou e-mail.</p></div>';
                        return;
                    }

                    var html = '';
                    d.amigos.forEach(function (a) {
                        var on = !!a.online;
                        var nomeLower = (a.nome + ' ' + a.email).toLowerCase();
                        html += '<div class="amigo-item ' + (on ? 'is-online' : 'is-offline') + '" data-nome="' + esc(nomeLower) + '">'
                              +   '<div class="amigo-esq">'
                              +     '<span class="avatar-presenca">'
                              +       avatarHtml(a)
                              +       '<span class="presenca-dot ' + (on ? 'online' : 'offline') + '" title="' + esc(a.ultimo_br) + '"></span>'
                              +     '</span>'
                              +     '<div class="amigo-dados">'
                              +       '<div class="amigo-nome-linha">'
                              +         '<strong>' + esc(a.nome) + '</strong>'
                              +         '<span class="selo cargo-' + esc(a.cargo) + '">' + esc(a.cargo_nome) + '</span>'
                              +       '</div>'
                              +       '<div class="amigo-status-linha">'
                              +         '<span class="presenca-badge ' + (on ? 'online' : 'offline') + '" title="' + esc(a.ultimo_br) + '">'
                              +           (on ? '● Disponível online' : '○ ' + esc(a.status_txt))
                              +         '</span>'
                              +         '<span class="suave">· ' + esc(a.email) + '</span>'
                              +       '</div>'
                              +       (a.bio ? '<p class="amigo-bio">' + esc(a.bio.slice(0, 110)) + '</p>' : '')
                              +     '</div>'
                              +   '</div>'
                              +   '<div class="amigo-acoes">'
                              +     '<button type="button" class="botao" style="padding: 7px 12px; font-size: .82rem" onclick="if(window.gsAbrirChatAmigo)window.gsAbrirChatAmigo(' + a.id + ')" title="Abrir conversa no chat">💬 Conversar</button>'
                              +     '<a class="botao secundario" href="perfil.php?id=' + a.id + '" style="padding: 7px 12px; font-size: .82rem" title="Ver perfil e feed">👤 Perfil</a>'
                              +     '<form method="post" class="form-remover-amigo" data-nome="' + esc(a.nome) + '">'
                              +       '<input type="hidden" name="csrf" value="' + esc(csrf) + '">'
                              +       '<input type="hidden" name="acao" value="remover">'
                              +       '<input type="hidden" name="amizade_id" value="' + a.amizade_id + '">'
                              +       '<button type="submit" class="botao secundario" style="padding: 7px 12px; font-size: .82rem" title="Remover amigo">Remover</button>'
                              +     '</form>'
                              +   '</div>'
                              + '</div>';
                    });
                    lista.innerHTML = html;
                    aplicarFiltro();
                })
                .catch(function () {});
        }

        if (lista) {
            lista.addEventListener('submit', function (e) {
                var f = e.target.closest('.form-remover-amigo');
                if (!f) return;
                if (!confirm('Remover ' + (f.dataset.nome || 'este usuário') + ' da sua lista de amigos?')) {
                    e.preventDefault();
                }
            });
        }

        setInterval(atualizarPresenca, 15000);
    })();
    </script>
</body>
</html>
