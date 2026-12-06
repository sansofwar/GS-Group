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

function verificar_amizade_aceita(PDO $pdo, int $uid, int $amigoId): bool {
    if ($amigoId <= 0 || $amigoId === $uid) {
        return false;
    }
    $s = $pdo->prepare("SELECT 1 FROM amizades
                        WHERE ((usuario_id = ? AND amigo_id = ?) OR (usuario_id = ? AND amigo_id = ?))
                          AND status = 'aceito'
                        LIMIT 1");
    $s->execute([$uid, $amigoId, $amigoId, $uid]);
    return (bool) $s->fetchColumn();
}

function formatar_hora_chat(string $utc): string {
    if ($utc === '') return '';
    try {
        $dt = new DateTime($utc, new DateTimeZone('UTC'));
        $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $hoje = (new DateTime('now', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
        return $dt->format('Y-m-d') === $hoje ? $dt->format('H:i') : $dt->format('d/m H:i');
    } catch (Throwable $e) {
        return substr($utc, 11, 5);
    }
}

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$acao = $metodo === 'POST' ? ($_POST['acao'] ?? '') : ($_GET['acao'] ?? 'lista');

if ($metodo === 'POST') {
    if (!csrf_ok()) {
        http_response_code(403);
        echo json_encode(['erro' => 'Sessão expirada. Recarregue a página.']);
        exit;
    }

    $amigoId = (int) ($_POST['amigo_id'] ?? 0);

    if ($acao === 'enviar') {
        if (!verificar_amizade_aceita($pdo, $uid, $amigoId)) {
            http_response_code(403);
            echo json_encode(['erro' => 'Você só pode enviar mensagens para amigos aceitos.']);
            exit;
        }
        $msg = trim((string) ($_POST['mensagem'] ?? ''));
        if ($msg === '') {
            http_response_code(400);
            echo json_encode(['erro' => 'Mensagem vazia.']);
            exit;
        }
        if (mb_strlen($msg) > 2000) {
            $msg = mb_substr($msg, 0, 2000);
        }

        $st = $pdo->prepare("INSERT INTO mensagens_privadas (remetente_id, destinatario_id, mensagem, lida)
                             VALUES (?, ?, ?, 0)
                             RETURNING id, criado_em");
        $st->execute([$uid, $amigoId, $msg]);
        $row = $st->fetch();

        echo json_encode([
            'ok' => true,
            'mensagem' => [
                'id'           => (int) $row['id'],
                'remetente_id' => $uid,
                'minha'        => true,
                'mensagem'     => $msg,
                'hora'         => formatar_hora_chat((string) $row['criado_em']),
                'criado_em'    => (string) $row['criado_em'],
            ],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($acao === 'marcar_lida') {
        if ($amigoId > 0) {
            $pdo->prepare("UPDATE mensagens_privadas SET lida = 1
                           WHERE remetente_id = ? AND destinatario_id = ? AND lida = 0")
                ->execute([$amigoId, $uid]);
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['erro' => 'Ação inválida.']);
    exit;
}

if ($acao === 'mensagens') {
    $amigoId = (int) ($_GET['amigo_id'] ?? 0);
    $depois  = (int) ($_GET['depois'] ?? 0);

    if (!verificar_amizade_aceita($pdo, $uid, $amigoId)) {
        http_response_code(403);
        echo json_encode(['erro' => 'Amizade não encontrada.']);
        exit;
    }

    // Marca recebidas como lidas ao abrir/atualizar conversa ativa
    $pdo->prepare("UPDATE mensagens_privadas SET lida = 1
                   WHERE remetente_id = ? AND destinatario_id = ? AND lida = 0")
        ->execute([$amigoId, $uid]);

    if ($depois > 0) {
        $st = $pdo->prepare("SELECT id, remetente_id, mensagem, criado_em
                             FROM mensagens_privadas
                             WHERE ((remetente_id = ? AND destinatario_id = ?) OR (remetente_id = ? AND destinatario_id = ?))
                               AND id > ?
                             ORDER BY id ASC
                             LIMIT 80");
        $st->execute([$uid, $amigoId, $amigoId, $uid, $depois]);
        $rows = $st->fetchAll();
    } else {
        $st = $pdo->prepare("SELECT id, remetente_id, mensagem, criado_em
                             FROM mensagens_privadas
                             WHERE (remetente_id = ? AND destinatario_id = ?) OR (remetente_id = ? AND destinatario_id = ?)
                             ORDER BY id DESC
                             LIMIT 60");
        $st->execute([$uid, $amigoId, $amigoId, $uid]);
        $rows = array_reverse($st->fetchAll());
    }

    $msgs = [];
    foreach ($rows as $r) {
        $msgs[] = [
            'id'           => (int) $r['id'],
            'remetente_id' => (int) $r['remetente_id'],
            'minha'        => (int) $r['remetente_id'] === $uid,
            'mensagem'     => (string) $r['mensagem'],
            'hora'         => formatar_hora_chat((string) $r['criado_em']),
            'criado_em'    => (string) $r['criado_em'],
        ];
    }

    $sU = $pdo->prepare('SELECT id, nome, cor, foto, status_online, ultimo_acesso FROM usuarios WHERE id = ? LIMIT 1');
    $sU->execute([$amigoId]);
    $u = $sU->fetch();
    $pres = $u ? presenca_usuario($u) : ['online' => false, 'texto' => 'Offline'];

    echo json_encode([
        'amigo' => $u ? [
            'id'         => (int) $u['id'],
            'nome'       => (string) $u['nome'],
            'cor'        => cor_valida($u['cor']),
            'foto'       => arquivo_upload_existe($u['foto']) ? (string) $u['foto'] : '',
            'inicial'    => inicial($u['nome']),
            'online'     => (bool) $pres['online'],
            'status_txt' => (string) $pres['texto'],
        ] : null,
        'mensagens' => $msgs,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Padrão: lista de amigos + contagem de não lidas + última mensagem
$amigosRaw = listar_amigos($uid);

$sNaoLidas = $pdo->prepare("SELECT remetente_id, COUNT(*) AS qtd
                            FROM mensagens_privadas
                            WHERE destinatario_id = ? AND lida = 0
                            GROUP BY remetente_id");
$sNaoLidas->execute([$uid]);
$naoLidasMap = [];
$naoLidasTotal = 0;
foreach ($sNaoLidas->fetchAll() as $nl) {
    $q = (int) $nl['qtd'];
    $naoLidasMap[(int) $nl['remetente_id']] = $q;
    $naoLidasTotal += $q;
}

$sUlt = $pdo->prepare("SELECT DISTINCT ON (outro_id) outro_id, id, remetente_id, mensagem, criado_em
                       FROM (
                           SELECT CASE WHEN remetente_id = ? THEN destinatario_id ELSE remetente_id END AS outro_id,
                                  id, remetente_id, mensagem, criado_em
                           FROM mensagens_privadas
                           WHERE remetente_id = ? OR destinatario_id = ?
                       ) t
                       ORDER BY outro_id, id DESC");
$sUlt->execute([$uid, $uid, $uid]);
$ultMap = [];
foreach ($sUlt->fetchAll() as $um) {
    $ultMap[(int) $um['outro_id']] = $um;
}

$sPed = $pdo->prepare("SELECT COUNT(*) FROM amizades WHERE amigo_id = ? AND status = 'pendente'");
$sPed->execute([$uid]);
$pedAmizade = (int) $sPed->fetchColumn();

$amigos = [];
$onlineQtd = 0;
foreach ($amigosRaw as $a) {
    $aid = (int) $a['id'];
    $isOnline = (bool) $a['presenca']['online'];
    if ($isOnline) $onlineQtd++;
    $ult = $ultMap[$aid] ?? null;
    $preview = '';
    if ($ult) {
        $pref = (int) $ult['remetente_id'] === $uid ? 'Você: ' : '';
        $txt = str_replace(["\r", "\n"], ' ', (string) $ult['mensagem']);
        $preview = $pref . (mb_strlen($txt) > 36 ? mb_substr($txt, 0, 36) . '…' : $txt);
    }

    $amigos[] = [
        'id'            => $aid,
        'nome'          => (string) $a['nome'],
        'cor'           => cor_valida($a['cor']),
        'foto'          => arquivo_upload_existe($a['foto']) ? (string) $a['foto'] : '',
        'inicial'       => inicial($a['nome']),
        'online'        => $isOnline,
        'status_txt'    => (string) $a['presenca']['texto'],
        'nao_lidas'     => $naoLidasMap[$aid] ?? 0,
        'ultima_msg'    => $preview,
        'ultima_msg_id' => $ult ? (int) $ult['id'] : 0,
        'ultima_hora'   => $ult ? formatar_hora_chat((string) $ult['criado_em']) : '',
    ];
}

// Ordena: não lidas primeiro, depois online, depois última conversa, depois nome
usort($amigos, function ($a, $b) {
    if (($b['nao_lidas'] > 0) !== ($a['nao_lidas'] > 0)) {
        return ($b['nao_lidas'] > 0) ? 1 : -1;
    }
    if ($b['online'] !== $a['online']) {
        return $b['online'] ? 1 : -1;
    }
    if ($b['ultima_msg_id'] !== $a['ultima_msg_id']) {
        return $b['ultima_msg_id'] <=> $a['ultima_msg_id'];
    }
    return strcasecmp($a['nome'], $b['nome']);
});

echo json_encode([
    'amigos'          => $amigos,
    'online'          => $onlineQtd,
    'total'           => count($amigos),
    'nao_lidas_total' => $naoLidasTotal,
    'ped_amizade'     => $pedAmizade,
], JSON_UNESCAPED_UNICODE);
