<?php
date_default_timezone_set('America/Sao_Paulo');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$tipo = (($_GET['tipo'] ?? '') === 'offline') ? 'offline' : 'desktop';

if ($tipo === 'offline') {
    $pkgPath     = realpath(__DIR__ . '/../desktop/offline/package.json');
    $zipPath     = realpath(__DIR__ . '/../desktop/dist/GS-Group-Offline-Windows-x64.zip');
    $downloadUrl = '/download.php?baixar=offline';
} else {
    $pkgPath     = realpath(__DIR__ . '/../desktop/package.json');
    $zipPath     = realpath(__DIR__ . '/../desktop/dist/GS-Group-Windows-x64.zip');
    $downloadUrl = '/download.php?baixar=1';
}

$versao = '1.0.0';
$notas  = '';
if ($pkgPath && is_file($pkgPath)) {
    $pkg = json_decode(file_get_contents($pkgPath), true);
    if (!empty($pkg['version'])) $versao = $pkg['version'];
    if (!empty($pkg['releaseNotes'])) $notas = $pkg['releaseNotes'];
}

$disponivel = $zipPath && is_file($zipPath);

echo json_encode([
    'tipo'          => $tipo,
    'versao'        => $versao,
    'disponivel'    => $disponivel,
    'tamanho_bytes' => $disponivel ? filesize($zipPath) : 0,
    'atualizado_em' => $disponivel ? date('d/m/Y H:i', filemtime($zipPath)) : null,
    'notas'         => $notas,
    'download_url'  => $downloadUrl,
    'pagina_url'    => '/download.php',
], JSON_UNESCAPED_UNICODE);
