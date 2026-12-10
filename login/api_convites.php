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
registrar_presenca($uid);

// POST: aceitar ou recusar convite pendente (sala, nota ou amizade)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        http_response_code(403);
        echo json_encode(['erro' => 'Sessão expirada']);
        exit;
    }
    $tipo = $_POST['tipo'] ?? 'sala';
    $acao = $_POST['acao'] ?? '';

    if ($tipo === 'nota') {
        $notaId = (int) ($_POST['nota_id'] ?? 0);
        $s = $pdo->prepare("SELECT nc.nota_id, n.titulo
                            FROM nota_compartilhamentos nc
                            JOIN notas n ON n.id = nc.nota_id
                            WHERE nc.nota_id = ? AND nc.usuario_id = ? AND nc.status = 'pendente'");
        $s->execute([$notaId, $uid]);
        $conv = $s->fetch();
        if (!$conv) {
            http_response_code(404);
            echo json_encode(['erro' => 'Convite de anotação não encontrado ou já respondido.']);
            exit;
        }
        $tituloNota = $conv['titulo'] ?: 'Sem título';
        if ($acao === 'aceitar') {
            $pdo->prepare("UPDATE nota_compartilhamentos SET status = 'aceito', notificado = 1 WHERE nota_id = ? AND usuario_id = ?")
                ->execute([$notaId, $uid]);
            echo json_encode([
                'ok'       => true,
                'tipo'     => 'nota',
                'acao'     => 'aceito',
                'nota_id'  => $notaId,
                'mensagem' => 'Anotação "' . $tituloNota . '" adicionada às suas compartilhadas!',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        } elseif ($acao === 'recusar') {
            $pdo->prepare("DELETE FROM nota_compartilhamentos WHERE nota_id = ? AND usuario_id = ? AND status = 'pendente'")
                ->execute([$notaId, $uid]);
            echo json_encode([
                'ok'       => true,
                'tipo'     => 'nota',
                'acao'     => 'recusado',
                'nota_id'  => $notaId,
                'mensagem' => 'Convite para "' . $tituloNota . '" recusado.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        http_response_code(400);
        echo json_encode(['erro' => 'Ação inválida.']);
        exit;
    }

    if ($tipo === 'amizade') {
        $amizadeId = (int) ($_POST['amizade_id'] ?? 0);
        $s = $pdo->prepare("SELECT a.id, u.nome
                            FROM amizades a
                            JOIN usuarios u ON u.id = a.usuario_id
                            WHERE a.id = ? AND a.amigo_id = ? AND a.status = 'pendente'");
        $s->execute([$amizadeId, $uid]);
        $ped = $s->fetch();
        if (!$ped) {
            http_response_code(404);
            echo json_encode(['erro' => 'Pedido de amizade não encontrado ou já respondido.']);
            exit;
        }
        if ($acao === 'aceitar') {
            $pdo->prepare("UPDATE amizades SET status = 'aceito', notificado = 1 WHERE id = ?")
                ->execute([$amizadeId]);
            echo json_encode([
                'ok'         => true,
                'tipo'       => 'amizade',
                'acao'       => 'aceito',
                'amizade_id' => $amizadeId,
                'mensagem'   => 'Você e ' . $ped['nome'] . ' agora são amigos!',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        } elseif ($acao === 'recusar') {
            $pdo->prepare("DELETE FROM amizades WHERE id = ? AND amigo_id = ? AND status = 'pendente'")
                ->execute([$amizadeId, $uid]);
            echo json_encode([
                'ok'         => true,
                'tipo'       => 'amizade',
                'acao'       => 'recusado',
                'amizade_id' => $amizadeId,
                'mensagem'   => 'Pedido de amizade de ' . $ped['nome'] . ' recusado.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        http_response_code(400);
        echo json_encode(['erro' => 'Ação inválida.']);
        exit;
    }

    $salaId = (int) ($_POST['sala_id'] ?? 0);

    $s = $pdo->prepare("SELECT sm.sala_id, s.nome AS sala_nome
                        FROM sala_membros sm
                        JOIN salas s ON s.id = sm.sala_id
                        WHERE sm.sala_id = ? AND sm.usuario_id = ? AND sm.status = 'pendente'");
    $s->execute([$salaId, $uid]);
    $conv = $s->fetch();

    if (!$conv) {
        http_response_code(404);
        echo json_encode(['erro' => 'Convite não encontrado ou já respondido.']);
        exit;
    }

    if ($acao === 'aceitar') {
        $pdo->prepare("UPDATE sala_membros SET status = 'aceito', notificado = 1 WHERE sala_id = ? AND usuario_id = ?")
            ->execute([$salaId, $uid]);
        registrar_evento_sala($salaId, $uid, 'aceitou o convite e entrou no projeto');
        echo json_encode([
            'ok'       => true,
            'acao'     => 'aceito',
            'sala_id'  => $salaId,
            'mensagem' => 'Você entrou no projeto "' . $conv['sala_nome'] . '"!',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    } elseif ($acao === 'recusar') {
        $pdo->prepare("DELETE FROM sala_membros WHERE sala_id = ? AND usuario_id = ? AND status = 'pendente'")
            ->execute([$salaId, $uid]);
        echo json_encode([
            'ok'       => true,
            'acao'     => 'recusado',
            'sala_id'  => $salaId,
            'mensagem' => 'Convite para "' . $conv['sala_nome'] . '" recusado.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['erro' => 'Ação inválida.']);
    exit;
}

// GET: lista convites pendentes + lembretes urgentes (hoje/atrasados)
$s = $pdo->prepare("SELECT sm.sala_id, sm.permissao, sm.adicionado_em,
                           s.nome AS sala_nome, s.cor AS sala_cor, s.descricao AS sala_desc,
                           COALESCE(c.nome, d.nome) AS remetente
                    FROM sala_membros sm
                    JOIN salas s ON s.id = sm.sala_id
                    JOIN usuarios d ON d.id = s.dono_id
                    LEFT JOIN usuarios c ON c.id = sm.convidado_por
                    WHERE sm.usuario_id = ? AND sm.status = 'pendente'
                    ORDER BY sm.adicionado_em DESC");
$s->execute([$uid]);
$convites = [];
foreach ($s->fetchAll() as $r) {
    $pInfo = PERMISSOES_SALA[$r['permissao']] ?? PERMISSOES_SALA['leitor'];
    $convites[] = [
        'sala_id'    => (int) $r['sala_id'],
        'sala_nome'  => $r['sala_nome'],
        'sala_cor'   => cor_valida($r['sala_cor']),
        'sala_desc'  => $r['sala_desc'],
        'remetente'  => $r['remetente'],
        'permissao'  => $r['permissao'],
        'perm_nome'  => $pInfo['icone'] . ' ' . $pInfo['nome'],
        'enviado_em' => data_br($r['adicionado_em']),
    ];
}

$sN = $pdo->prepare("SELECT nc.nota_id, nc.permissao, nc.criado_em,
                            n.titulo AS nota_titulo,
                            COALESCE(c.nome, d.nome) AS remetente
                     FROM nota_compartilhamentos nc
                     JOIN notas n ON n.id = nc.nota_id
                     JOIN usuarios d ON d.id = n.usuario_id
                     LEFT JOIN usuarios c ON c.id = nc.convidado_por
                     WHERE nc.usuario_id = ? AND nc.status = 'pendente'
                     ORDER BY nc.criado_em DESC");
$sN->execute([$uid]);
$convitesNotas = [];
foreach ($sN->fetchAll() as $rn) {
    $pInfoN = PERMISSOES_NOTA[$rn['permissao']] ?? PERMISSOES_NOTA['leitor'];
    $convitesNotas[] = [
        'nota_id'     => (int) $rn['nota_id'],
        'nota_titulo' => $rn['nota_titulo'] ?: 'Sem título',
        'remetente'   => $rn['remetente'],
        'permissao'   => $rn['permissao'],
        'perm_nome'   => $pInfoN['icone'] . ' ' . $pInfoN['nome'],
        'enviado_em'  => data_br($rn['criado_em']),
    ];
}

$sA = $pdo->prepare("SELECT a.id AS amizade_id, a.criado_em, u.nome, u.email, u.cor
                     FROM amizades a
                     JOIN usuarios u ON u.id = a.usuario_id
                     WHERE a.amigo_id = ? AND a.status = 'pendente'
                     ORDER BY a.criado_em DESC");
$sA->execute([$uid]);
$convitesAmizade = [];
foreach ($sA->fetchAll() as $ra) {
    $convitesAmizade[] = [
        'amizade_id' => (int) $ra['amizade_id'],
        'nome'       => $ra['nome'],
        'email'      => $ra['email'],
        'cor'        => cor_valida($ra['cor']),
        'enviado_em' => data_br($ra['criado_em']),
    ];
}

$sL = $pdo->prepare("SELECT id, titulo, data_hora, prioridade
                     FROM lembretes
                     WHERE usuario_id = ? AND concluido = 0 AND substr(data_hora, 1, 10) <= ?
                     ORDER BY data_hora ASC LIMIT 6");
$sL->execute([$uid, date('Y-m-d')]);
$agora = date('Y-m-d H:i');
$lembretes = [];
foreach ($sL->fetchAll() as $l) {
    $lembretes[] = [
        'id'       => (int) $l['id'],
        'titulo'   => $l['titulo'],
        'hora'     => date('d/m H:i', strtotime($l['data_hora'])),
        'atrasado' => $l['data_hora'] < $agora,
    ];
}

// Mensagens não lidas nas salas do usuário (agrupadas por sala)
$sMS = $pdo->prepare("SELECT s.id AS sala_id, s.nome AS sala_nome, s.cor AS sala_cor,
                             COUNT(m.id) AS qtd, MAX(m.id) AS ultimo_msg_id
                      FROM sala_mensagens m
                      JOIN salas s ON s.id = m.sala_id
                      LEFT JOIN sala_leitura l ON l.sala_id = m.sala_id AND l.usuario_id = ?
                      WHERE m.usuario_id <> ?
                        AND m.tipo = 'chat'
                        AND (s.dono_id = ? OR EXISTS (SELECT 1 FROM sala_membros sm WHERE sm.sala_id = s.id AND sm.usuario_id = ? AND sm.status = 'aceito'))
                        AND m.id > COALESCE(l.ultimo_id, 0)
                      GROUP BY s.id, s.nome, s.cor
                      ORDER BY MAX(m.id) DESC
                      LIMIT 8");
$sMS->execute([$uid, $uid, $uid, $uid]);
$mensagensSalas = [];
$totalMsgsSalas = 0;
foreach ($sMS->fetchAll() as $ms) {
    $qtdMs = (int) $ms['qtd'];
    $totalMsgsSalas += $qtdMs;
    $mensagensSalas[] = [
        'sala_id'   => (int) $ms['sala_id'],
        'sala_nome' => $ms['sala_nome'],
        'sala_cor'  => cor_valida($ms['sala_cor']),
        'qtd'       => $qtdMs,
    ];
}

echo json_encode([
    'convites'         => $convites,
    'convites_notas'   => $convitesNotas,
    'convites_amizade' => $convitesAmizade,
    'lembretes'        => $lembretes,
    'mensagens_salas'  => $mensagensSalas,
    'total'            => count($convites) + count($convitesNotas) + count($convitesAmizade) + count($lembretes) + count($mensagensSalas),
], JSON_UNESCAPED_UNICODE);
