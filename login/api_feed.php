<?php
require 'db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!isset($_SESSION['usuario_id'])) {
    http_response_code(401);
    echo json_encode(['erro' => 'Não autenticado']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['erro' => 'Método não permitido']);
    exit;
}

if (!csrf_ok()) {
    http_response_code(403);
    echo json_encode(['erro' => 'Sessão expirada']);
    exit;
}

$uid = (int) $_SESSION['usuario_id'];
registrar_presenca($uid);
$acao = $_POST['acao'] ?? '';

if ($acao === 'like') {
    $postId = (int) ($_POST['post_id'] ?? 0);
    $sP = $pdo->prepare('SELECT id FROM perfil_posts WHERE id = ?');
    $sP->execute([$postId]);
    if (!$sP->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['erro' => 'Post não encontrado']);
        exit;
    }

    $sEx = $pdo->prepare('SELECT 1 FROM perfil_post_likes WHERE post_id = ? AND usuario_id = ?');
    $sEx->execute([$postId, $uid]);
    if ($sEx->fetchColumn()) {
        $pdo->prepare('DELETE FROM perfil_post_likes WHERE post_id = ? AND usuario_id = ?')->execute([$postId, $uid]);
        $curtido = false;
    } else {
        $pdo->prepare('INSERT INTO perfil_post_likes (post_id, usuario_id) VALUES (?, ?) ON CONFLICT (post_id, usuario_id) DO NOTHING')->execute([$postId, $uid]);
        $curtido = true;
    }

    $sTot = $pdo->prepare('SELECT COUNT(*) FROM perfil_post_likes WHERE post_id = ?');
    $sTot->execute([$postId]);
    $total = (int) $sTot->fetchColumn();

    echo json_encode([
        'ok'          => true,
        'curtido'     => $curtido,
        'total_likes' => $total,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($acao === 'comentar') {
    $postId   = (int) ($_POST['post_id'] ?? 0);
    $conteudo = trim($_POST['conteudo'] ?? '');
    if ($conteudo === '') {
        http_response_code(400);
        echo json_encode(['erro' => 'Escreva um comentário.']);
        exit;
    }
    $conteudo = mb_substr($conteudo, 0, 500);

    $sP = $pdo->prepare('SELECT id FROM perfil_posts WHERE id = ?');
    $sP->execute([$postId]);
    if (!$sP->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['erro' => 'Post não encontrado']);
        exit;
    }

    $sIns = $pdo->prepare('INSERT INTO perfil_post_comentarios (post_id, usuario_id, conteudo) VALUES (?, ?, ?) RETURNING id');
    $sIns->execute([$postId, $uid, $conteudo]);
    $comId = (int) $sIns->fetchColumn();

    $sC = $pdo->prepare('SELECT c.id, c.usuario_id, c.conteudo, c.criado_em, u.nome, u.cor, u.foto
                         FROM perfil_post_comentarios c
                         JOIN usuarios u ON u.id = c.usuario_id
                         WHERE c.id = ?');
    $sC->execute([$comId]);
    $c = $sC->fetch();

    $sTot = $pdo->prepare('SELECT COUNT(*) FROM perfil_post_comentarios WHERE post_id = ?');
    $sTot->execute([$postId]);
    $totalCom = (int) $sTot->fetchColumn();

    echo json_encode([
        'ok'                => true,
        'total_comentarios' => $totalCom,
        'comentario'        => [
            'id'           => (int) $c['id'],
            'usuario_id'   => (int) $c['usuario_id'],
            'nome'         => $c['nome'],
            'cor'          => cor_valida($c['cor']),
            'foto'         => arquivo_upload_existe($c['foto'] ?? '') ? $c['foto'] : '',
            'inicial'      => inicial($c['nome']),
            'conteudo'     => $c['conteudo'],
            'criado_em_br' => data_br($c['criado_em']),
        ],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($acao === 'excluir_comentario') {
    $comId = (int) ($_POST['comentario_id'] ?? 0);
    $sC = $pdo->prepare('SELECT c.id, c.post_id, c.usuario_id, p.usuario_id AS dono_post
                         FROM perfil_post_comentarios c
                         JOIN perfil_posts p ON p.id = c.post_id
                         WHERE c.id = ?');
    $sC->execute([$comId]);
    $c = $sC->fetch();
    if (!$c || ((int) $c['usuario_id'] !== $uid && (int) $c['dono_post'] !== $uid)) {
        http_response_code(403);
        echo json_encode(['erro' => 'Sem permissão para excluir este comentário.']);
        exit;
    }

    $pdo->prepare('DELETE FROM perfil_post_comentarios WHERE id = ?')->execute([$comId]);
    $sTot = $pdo->prepare('SELECT COUNT(*) FROM perfil_post_comentarios WHERE post_id = ?');
    $sTot->execute([(int) $c['post_id']]);
    $totalCom = (int) $sTot->fetchColumn();

    echo json_encode([
        'ok'                => true,
        'total_comentarios' => $totalCom,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($acao === 'excluir_post') {
    $postId = (int) ($_POST['post_id'] ?? 0);
    $sP = $pdo->prepare('SELECT id, imagem FROM perfil_posts WHERE id = ? AND usuario_id = ?');
    $sP->execute([$postId, $uid]);
    $p = $sP->fetch();
    if (!$p) {
        http_response_code(403);
        echo json_encode(['erro' => 'Post não encontrado ou sem permissão.']);
        exit;
    }

    if (!empty($p['imagem'])) {
        apagar_upload($p['imagem']);
    }
    $pdo->prepare('DELETE FROM perfil_post_likes WHERE post_id = ?')->execute([$postId]);
    $pdo->prepare('DELETE FROM perfil_post_comentarios WHERE post_id = ?')->execute([$postId]);
    $pdo->prepare('DELETE FROM perfil_posts WHERE id = ?')->execute([$postId]);

    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['erro' => 'Ação inválida']);
