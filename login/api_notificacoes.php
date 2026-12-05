<?php
require 'db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!isset($_SESSION['usuario_id'])) {
    http_response_code(401);
    echo json_encode(['erro' => 'Não autenticado']);
    exit;
}

$uid = (int) $_SESSION['usuario_id'];

// POST: marca lembretes e/ou mensagens de salas como já notificados
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $idsRaw = $_POST['ids'] ?? '';
    $ids = array_values(array_filter(array_map('intval', explode(',', $idsRaw))));
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("UPDATE lembretes SET notificado = 1 WHERE usuario_id = ? AND id IN ($ph)");
        $stmt->execute(array_merge([$uid], $ids));
    }

    // Marca mensagens de salas vistas/notificadas (formato "salaId:msgId,...")
    $salasRaw = $_POST['salas'] ?? '';
    if ($salasRaw !== '') {
        foreach (explode(',', $salasRaw) as $par) {
            $partes = explode(':', $par);
            if (count($partes) === 2) {
                $sid = (int) $partes[0];
                $mid = (int) $partes[1];
                if ($sid > 0 && $mid > 0) {
                    $pdo->prepare("INSERT INTO sala_leitura (sala_id, usuario_id, ultimo_id, atualizado_em) VALUES (?, ?, ?, " . PG_NOW_UTC . ")
                                   ON CONFLICT(sala_id, usuario_id) DO UPDATE SET
                                       ultimo_id = GREATEST(sala_leitura.ultimo_id, EXCLUDED.ultimo_id),
                                       atualizado_em = CASE
                                           WHEN EXCLUDED.ultimo_id > sala_leitura.ultimo_id THEN EXCLUDED.atualizado_em
                                           ELSE sala_leitura.atualizado_em
                                       END")
                        ->execute([$sid, $uid, $mid]);
                }
            }
        }
    }

    // Marca convites pendentes de salas como notificados no computador
    $convRaw = $_POST['convites'] ?? '';
    $convIds = array_values(array_filter(array_map('intval', explode(',', $convRaw))));
    if ($convIds) {
        $ph = implode(',', array_fill(0, count($convIds), '?'));
        $pdo->prepare("UPDATE sala_membros SET notificado = 1 WHERE usuario_id = ? AND status = 'pendente' AND sala_id IN ($ph)")
            ->execute(array_merge([$uid], $convIds));
    }

    // Marca convites pendentes de anotações como notificados
    $convNotasRaw = $_POST['convites_notas'] ?? '';
    $convNotasIds = array_values(array_filter(array_map('intval', explode(',', $convNotasRaw))));
    if ($convNotasIds) {
        $ph = implode(',', array_fill(0, count($convNotasIds), '?'));
        $pdo->prepare("UPDATE nota_compartilhamentos SET notificado = 1 WHERE usuario_id = ? AND status = 'pendente' AND nota_id IN ($ph)")
            ->execute(array_merge([$uid], $convNotasIds));
    }

    // Marca pedidos de amizade pendentes como notificados
    $convAmRaw = $_POST['convites_amizade'] ?? '';
    $convAmIds = array_values(array_filter(array_map('intval', explode(',', $convAmRaw))));
    if ($convAmIds) {
        $ph = implode(',', array_fill(0, count($convAmIds), '?'));
        $pdo->prepare("UPDATE amizades SET notificado = 1 WHERE amigo_id = ? AND status = 'pendente' AND id IN ($ph)")
            ->execute(array_merge([$uid], $convAmIds));
    }

    echo json_encode(['ok' => true, 'marcados' => count($ids)]);
    exit;
}

// 1. Lembretes pessoais vencidos
$agora = date('Y-m-d H:i');
$stmt = $pdo->prepare('SELECT l.id, l.titulo, l.descricao, l.data_hora, l.prioridade, l.nota_id, n.titulo AS nota_titulo
                       FROM lembretes l
                       LEFT JOIN notas n ON n.id = l.nota_id AND n.usuario_id = l.usuario_id
                       WHERE l.usuario_id = ? AND l.concluido = 0 AND l.notificado = 0 AND l.data_hora <= ?
                       ORDER BY l.data_hora ASC
                       LIMIT 10');
$stmt->execute([$uid, $agora]);
$lembretes = $stmt->fetchAll();

// 2. Novas mensagens ou atualizações de colegas nas salas do usuário
$stmtS = $pdo->prepare("SELECT m.id, m.sala_id, s.nome AS sala_nome, u.nome AS autor_nome, m.mensagem, m.tipo
                        FROM sala_mensagens m
                        JOIN salas s ON s.id = m.sala_id
                        JOIN usuarios u ON u.id = m.usuario_id
                        LEFT JOIN sala_leitura l ON l.sala_id = m.sala_id AND l.usuario_id = ?
                        WHERE m.usuario_id <> ?
                          AND (s.dono_id = ? OR EXISTS (SELECT 1 FROM sala_membros sm WHERE sm.sala_id = s.id AND sm.usuario_id = ? AND sm.status = 'aceito'))
                          AND m.id > COALESCE(l.ultimo_id, 0)
                        ORDER BY m.id ASC
                        LIMIT 10");
$stmtS->execute([$uid, $uid, $uid, $uid]);
$salasMsgs = $stmtS->fetchAll();

// 3. Novos convites de sala pendentes
$stmtC = $pdo->prepare("SELECT sm.sala_id, s.nome AS sala_nome, sm.permissao, COALESCE(c.nome, d.nome) AS remetente
                        FROM sala_membros sm
                        JOIN salas s ON s.id = sm.sala_id
                        JOIN usuarios d ON d.id = s.dono_id
                        LEFT JOIN usuarios c ON c.id = sm.convidado_por
                        WHERE sm.usuario_id = ? AND sm.status = 'pendente' AND sm.notificado = 0
                        LIMIT 10");
$stmtC->execute([$uid]);
$convitesNovos = $stmtC->fetchAll();

// 4. Novos convites de anotações pendentes
$stmtCN = $pdo->prepare("SELECT nc.nota_id, n.titulo AS nota_titulo, nc.permissao, COALESCE(c.nome, d.nome) AS remetente
                         FROM nota_compartilhamentos nc
                         JOIN notas n ON n.id = nc.nota_id
                         JOIN usuarios d ON d.id = n.usuario_id
                         LEFT JOIN usuarios c ON c.id = nc.convidado_por
                         WHERE nc.usuario_id = ? AND nc.status = 'pendente' AND nc.notificado = 0
                         LIMIT 10");
$stmtCN->execute([$uid]);
$convitesNotasNovos = $stmtCN->fetchAll();

// 5. Novos pedidos de amizade pendentes
$stmtCA = $pdo->prepare("SELECT a.id AS amizade_id, u.nome AS remetente
                         FROM amizades a
                         JOIN usuarios u ON u.id = a.usuario_id
                         WHERE a.amigo_id = ? AND a.status = 'pendente' AND a.notificado = 0
                         LIMIT 10");
$stmtCA->execute([$uid]);
$convitesAmizadeNovos = $stmtCA->fetchAll();

echo json_encode([
    'agora'            => $agora,
    'lembretes'        => $lembretes,
    'salas'            => $salasMsgs,
    'convites'         => $convitesNovos,
    'convites_notas'   => $convitesNotasNovos,
    'convites_amizade' => $convitesAmizadeNovos,
], JSON_UNESCAPED_UNICODE);
