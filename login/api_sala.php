<?php
require 'db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!isset($_SESSION['usuario_id'])) {
    http_response_code(401);
    echo json_encode(['erro' => 'Não autenticado']);
    exit;
}

$uid    = (int) $_SESSION['usuario_id'];
$salaId = (int) ($_REQUEST['sala'] ?? $_REQUEST['sala_id'] ?? 0);

// Verifica se o usuário tem acesso à sala (dono ou convidado)
$s = $pdo->prepare('SELECT id, dono_id FROM salas WHERE id = ?');
$s->execute([$salaId]);
$sala = $s->fetch();

$temAcesso = false;
if ($sala) {
    if ((int) $sala['dono_id'] === $uid) {
        $temAcesso = true;
    } else {
        $m = $pdo->prepare("SELECT 1 FROM sala_membros WHERE sala_id = ? AND usuario_id = ? AND status = 'aceito'");
        $m->execute([$salaId, $uid]);
        $temAcesso = (bool) $m->fetchColumn();
    }
}

if (!$temAcesso) {
    http_response_code(403);
    echo json_encode(['erro' => 'Sem acesso a esta sala']);
    exit;
}

function marcar_lido($salaId, $uid, $maxId) {
    global $pdo;
    if ($maxId <= 0) return;
    $pdo->prepare('INSERT INTO sala_leitura (sala_id, usuario_id, ultimo_id) VALUES (?, ?, ?)
                   ON CONFLICT(sala_id, usuario_id) DO UPDATE SET ultimo_id = MAX(ultimo_id, excluded.ultimo_id)')
        ->execute([$salaId, $uid, $maxId]);
}

// POST: envia nova mensagem no chat da sala
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        http_response_code(403);
        echo json_encode(['erro' => 'Sessão expirada']);
        exit;
    }
    $texto = trim($_POST['mensagem'] ?? '');
    if ($texto === '') {
        http_response_code(400);
        echo json_encode(['erro' => 'Mensagem vazia']);
        exit;
    }
    $texto = mb_substr($texto, 0, 1000);
    $pdo->prepare("INSERT INTO sala_mensagens (sala_id, usuario_id, mensagem, tipo) VALUES (?, ?, ?, 'chat')")
        ->execute([$salaId, $uid, $texto]);
    $novoId = (int) $pdo->lastInsertId();
    marcar_lido($salaId, $uid, $novoId);

    echo json_encode(['ok' => true, 'id' => $novoId]);
    exit;
}

// GET: busca novas mensagens e assinatura do quadro Kanban
$apos = (int) ($_GET['apos'] ?? 0);
if ($apos > 0) {
    $stmt = $pdo->prepare("SELECT m.id, m.usuario_id, m.mensagem, m.tipo, m.criado_em,
                           u.nome, u.cor, u.foto
                           FROM sala_mensagens m
                           JOIN usuarios u ON u.id = m.usuario_id
                           WHERE m.sala_id = ? AND m.id > ?
                           ORDER BY m.id ASC LIMIT 80");
    $stmt->execute([$salaId, $apos]);
} else {
    $stmt = $pdo->prepare("SELECT * FROM (
                               SELECT m.id, m.usuario_id, m.mensagem, m.tipo, m.criado_em,
                                      u.nome, u.cor, u.foto
                               FROM sala_mensagens m
                               JOIN usuarios u ON u.id = m.usuario_id
                               WHERE m.sala_id = ?
                               ORDER BY m.id DESC LIMIT 60
                           ) sub ORDER BY id ASC");
    $stmt->execute([$salaId]);
}

$lista = [];
$maxId = $apos;
foreach ($stmt->fetchAll() as $r) {
    $id = (int) $r['id'];
    if ($id > $maxId) $maxId = $id;
    $lista[] = [
        'id'       => $id,
        'nome'     => $r['nome'],
        'inicial'  => inicial($r['nome']),
        'cor'      => cor_valida($r['cor']),
        'foto'     => arquivo_upload_existe($r['foto'] ?? '') ? $r['foto'] : '',
        'mensagem' => $r['mensagem'],
        'tipo'     => $r['tipo'],
        'hora'     => data_br($r['criado_em']),
        'minha'    => (int) $r['usuario_id'] === $uid,
    ];
}
if ($maxId > 0) marcar_lido($salaId, $uid, $maxId);

// Assinatura simples do quadro para detectar atualizações feitas por colegas
$qStmt = $pdo->prepare("SELECT id, titulo, status, prioridade, responsavel_id, data_hora FROM sala_quadro WHERE sala_id = ? ORDER BY id");
$qStmt->execute([$salaId]);
$quadroHash = md5(json_encode($qStmt->fetchAll()));

echo json_encode([
    'mensagens'   => $lista,
    'ultimo_id'   => $maxId,
    'quadro_hash' => $quadroHash,
], JSON_UNESCAPED_UNICODE);
