<?php
// Redirecionamento de compatibilidade: Salas de Workspace migrou para a Aba de Projetos (v1.7.0)
$params = $_GET;
if (isset($params['sala']) && !isset($params['projeto'])) {
    $params['projeto'] = $params['sala'];
    unset($params['sala']);
}
$qs = http_build_query($params);
header('Location: projetos.php' . ($qs !== '' ? '?' . $qs : ''), true, 302);
exit;
