<?php
require 'db.php';
if (eh_temporario()) {
    limpar_dados_temporarios();
} elseif (isset($_SESSION['usuario_id'])) {
    marcar_offline($_SESSION['usuario_id']);
}
limpar_manter_logado();
session_destroy();
header('Location: index.php');
exit;
