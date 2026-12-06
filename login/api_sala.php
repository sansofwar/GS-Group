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
    $pdo->prepare("INSERT INTO sala_leitura (sala_id, usuario_id, ultimo_id, atualizado_em) VALUES (?, ?, ?, " . PG_NOW_UTC . ")
                   ON CONFLICT(sala_id, usuario_id) DO UPDATE SET
                       ultimo_id = GREATEST(sala_leitura.ultimo_id, EXCLUDED.ultimo_id),
                       atualizado_em = CASE
                           WHEN EXCLUDED.ultimo_id > sala_leitura.ultimo_id THEN EXCLUDED.atualizado_em
                           ELSE sala_leitura.atualizado_em
                       END")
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
    $stmtMsg = $pdo->prepare("INSERT INTO sala_mensagens (sala_id, usuario_id, mensagem, tipo) VALUES (?, ?, ?, 'chat') RETURNING id");
    $stmtMsg->execute([$salaId, $uid, $texto]);
    $novoId = (int) $stmtMsg->fetchColumn();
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
        'autor_id' => (int) $r['usuario_id'],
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
$deveMarcarLido = ($_GET['ler'] ?? '1') === '1';
if ($deveMarcarLido && $maxId > 0) {
    marcar_lido($salaId, $uid, $maxId);
}

// Leituras dos membros da sala (para exibir "visto por" em tempo real nas mensagens)
$sLeit = $pdo->prepare("SELECT l.usuario_id, l.ultimo_id, l.atualizado_em, u.nome, u.cor, u.foto
                        FROM sala_leitura l
                        JOIN usuarios u ON u.id = l.usuario_id
                        WHERE l.sala_id = ?
                        ORDER BY l.atualizado_em DESC");
$sLeit->execute([$salaId]);
$leituras = [];
foreach ($sLeit->fetchAll() as $lr) {
    $leituras[] = [
        'usuario_id' => (int) $lr['usuario_id'],
        'ultimo_id'  => (int) $lr['ultimo_id'],
        'nome'       => $lr['nome'],
        'inicial'    => inicial($lr['nome']),
        'cor'        => cor_valida($lr['cor']),
        'foto'       => arquivo_upload_existe($lr['foto'] ?? '') ? $lr['foto'] : '',
        'visto_em'   => !empty($lr['atualizado_em']) ? data_br($lr['atualizado_em']) : '',
    ];
}

// Registra presença ativa na sala (para listar quem está trabalhando online nesta sala agora)
$pdo->prepare("INSERT INTO sala_visualizacoes (sala_id, usuario_id, visualizacoes, primeira_vez, ultimo_acesso)
               VALUES (?, ?, 1, " . PG_NOW_UTC . ", " . PG_NOW_UTC . ")
               ON CONFLICT (sala_id, usuario_id) DO UPDATE SET
                   ultimo_acesso = EXCLUDED.ultimo_acesso")
    ->execute([$salaId, $uid]);

$limiteSalaOnline = gmdate('Y-m-d H:i:s', time() - 60);
$sOnSala = $pdo->prepare("SELECT v.usuario_id, v.ultimo_acesso, u.nome, u.cor, u.foto
                          FROM sala_visualizacoes v
                          JOIN usuarios u ON u.id = v.usuario_id
                          WHERE v.sala_id = ? AND u.status_online = 1 AND v.ultimo_acesso >= ?
                          ORDER BY LOWER(u.nome), u.nome");
$sOnSala->execute([$salaId, $limiteSalaOnline]);
$onlineNaSala = [];
foreach ($sOnSala->fetchAll() as $os) {
    $onlineNaSala[] = [
        'usuario_id'    => (int) $os['usuario_id'],
        'nome'          => $os['nome'],
        'inicial'       => inicial($os['nome']),
        'cor'           => cor_valida($os['cor']),
        'foto'          => arquivo_upload_existe($os['foto'] ?? '') ? $os['foto'] : '',
        'ultimo_acesso' => data_br($os['ultimo_acesso']),
    ];
}

// Assinatura simples do quadro para detectar atualizações feitas por colegas
$qStmt = $pdo->prepare("SELECT id, titulo, status, prioridade, responsavel_id, data_hora FROM sala_quadro WHERE sala_id = ? ORDER BY id");
$qStmt->execute([$salaId]);
$quadroHash = md5(json_encode($qStmt->fetchAll()));

echo json_encode([
    'mensagens'      => $lista,
    'ultimo_id'      => $maxId,
    'leituras'       => $leituras,
    'online_na_sala' => $onlineNaSala,
    'quadro_hash'    => $quadroHash,
], JSON_UNESCAPED_UNICODE);
