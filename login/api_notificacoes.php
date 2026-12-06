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

    // Marca mensagens de salas como já notificadas na sessão (sem falsificar "✓✓ Visto" em sala_leitura)
    $salasRaw = $_POST['salas'] ?? '';
    if ($salasRaw !== '') {
        if (!isset($_SESSION['notif_sala_ultimo']) || !is_array($_SESSION['notif_sala_ultimo'])) {
            $_SESSION['notif_sala_ultimo'] = [];
        }
        foreach (explode(',', $salasRaw) as $par) {
            $partes = explode(':', $par);
            if (count($partes) === 2) {
                $sid = (int) $partes[0];
                $mid = (int) $partes[1];
                if ($sid > 0 && $mid > 0) {
                    $prev = (int) ($_SESSION['notif_sala_ultimo'][$sid] ?? 0);
                    if ($mid > $prev) {
                        $_SESSION['notif_sala_ultimo'][$sid] = $mid;
                    }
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

// 2. Novas mensagens ou atualizações recentes (últimas 24h) de colegas nas salas do usuário
$limiteMsgUtc = gmdate('Y-m-d H:i:s', time() - 86400);
$stmtS = $pdo->prepare("SELECT m.id, m.sala_id, s.nome AS sala_nome, u.nome AS autor_nome, m.mensagem, m.tipo
                        FROM sala_mensagens m
                        JOIN salas s ON s.id = m.sala_id
                        JOIN usuarios u ON u.id = m.usuario_id
                        LEFT JOIN sala_leitura l ON l.sala_id = m.sala_id AND l.usuario_id = ?
                        WHERE m.usuario_id <> ?
                          AND (s.dono_id = ? OR EXISTS (SELECT 1 FROM sala_membros sm WHERE sm.sala_id = s.id AND sm.usuario_id = ? AND sm.status = 'aceito'))
                          AND m.id > COALESCE(l.ultimo_id, 0)
                          AND m.criado_em >= ?
                        ORDER BY m.id ASC
                        LIMIT 15");
$stmtS->execute([$uid, $uid, $uid, $uid, $limiteMsgUtc]);
$notifSalaUltimo = (isset($_SESSION['notif_sala_ultimo']) && is_array($_SESSION['notif_sala_ultimo']))
    ? $_SESSION['notif_sala_ultimo']
    : [];
$salasMsgs = array_values(array_filter($stmtS->fetchAll(), function ($row) use ($notifSalaUltimo) {
    $sid = (int) $row['sala_id'];
    $mid = (int) $row['id'];
    return $mid > (int) ($notifSalaUltimo[$sid] ?? 0);
}));

// Detecta se alguma mensagem do chat marcou o usuário (@Nome ou @todos)
$meuNomeNotif = $_SESSION['usuario_nome'] ?? '';
if ($meuNomeNotif === '' && $salasMsgs) {
    $sMeuNome = $pdo->prepare('SELECT nome FROM usuarios WHERE id = ?');
    $sMeuNome->execute([$uid]);
    $meuNomeNotif = (string) ($sMeuNome->fetchColumn() ?: '');
}
$padraoMencao = $meuNomeNotif !== ''
    ? '/(?:^|[\s(\[{])@(?:' . preg_quote($meuNomeNotif, '/') . '|todos)(?=$|[\s.,!?:;)\]])/iu'
    : '/(?:^|[\s(\[{])@todos(?=$|[\s.,!?:;)\]])/iu';
foreach ($salasMsgs as &$smItem) {
    $smItem['mencionado'] = ($smItem['tipo'] === 'chat') && (bool) preg_match($padraoMencao, (string) $smItem['mensagem']);
}
unset($smItem);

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
