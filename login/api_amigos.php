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

$amigosRaw = listar_amigos($uid);
$amigos = [];
$onlineQtd = 0;

foreach ($amigosRaw as $a) {
    $isOnline = (bool) $a['presenca']['online'];
    if ($isOnline) $onlineQtd++;
    $cargo = cargo_usuario($a);
    $cargoInfo = cargo_info($cargo);

    $amigos[] = [
        'id'         => (int) $a['id'],
        'amizade_id' => (int) $a['amizade_id'],
        'nome'       => $a['nome'],
        'email'      => $a['email'],
        'bio'        => $a['bio'],
        'cor'        => cor_valida($a['cor']),
        'foto'       => arquivo_upload_existe($a['foto']) ? $a['foto'] : '',
        'inicial'    => inicial($a['nome']),
        'cargo'      => $cargo,
        'cargo_nome' => $cargoInfo['icone'] . ' ' . $cargoInfo['nome'],
        'online'     => $isOnline,
        'status_txt' => $a['presenca']['texto'],
        'ultimo_br'  => $a['presenca']['ultimo_br'],
    ];
}

echo json_encode([
    'amigos'  => $amigos,
    'online'  => $onlineQtd,
    'offline' => count($amigos) - $onlineQtd,
    'total'   => count($amigos),
], JSON_UNESCAPED_UNICODE);
