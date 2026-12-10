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
$sUser = $pdo->prepare('SELECT * FROM usuarios WHERE id = ?');
$sUser->execute([$uid]);
$usuario = $sUser->fetch();
if (!$usuario) {
    http_response_code(401);
    echo json_encode(['erro' => 'Usuário inválido']);
    exit;
}
registrar_presenca($uid);

$salaId = (int) ($_REQUEST['projeto'] ?? $_REQUEST['sala'] ?? $_REQUEST['sala_id'] ?? 0);
$sProj = $pdo->prepare('SELECT * FROM salas WHERE id = ?');
$sProj->execute([$salaId]);
$proj = $sProj->fetch();

if (!$proj) {
    http_response_code(404);
    echo json_encode(['erro' => 'Projeto não encontrado']);
    exit;
}

$papel = null;
if ((int) $proj['dono_id'] === $uid) {
    $papel = 'dono';
} else {
    $sM = $pdo->prepare("SELECT permissao FROM sala_membros WHERE sala_id = ? AND usuario_id = ? AND status = 'aceito'");
    $sM->execute([$salaId, $uid]);
    $p = $sM->fetchColumn();
    if ($p && isset(PERMISSOES_SALA[$p]) && $p !== 'dono') {
        $papel = $p;
    }
}

$ehAdminGlobal = tem_cargo($usuario, 'admin');
if (!$papel && !$ehAdminGlobal) {
    http_response_code(403);
    echo json_encode(['erro' => 'Sem acesso a este projeto']);
    exit;
}

$nivel = $papel ? (PERMISSOES_SALA[$papel]['nivel'] ?? 0) : 0;
$podeExecutar = $ehAdminGlobal || $nivel >= 3; // Editor, Gerente, Dono ou Admin

// Diretório isolado de workspace do projeto
$wsBase = __DIR__ . '/workspaces';
$wsDir  = $wsBase . '/projeto_' . $salaId;
if (!is_dir($wsDir)) {
    @mkdir($wsDir, 0755, true);
}
$wsReal = realpath($wsDir) ?: $wsDir;

function caminho_relativo_ws(string $abs, string $wsReal): string {
    $a = str_replace('\\', '/', $abs);
    $b = rtrim(str_replace('\\', '/', $wsReal), '/');
    if (stripos($a, $b) === 0) {
        $rel = ltrim(substr($a, strlen($b)), '/');
        return $rel === '' ? '~' : '~/' . $rel;
    }
    return '~';
}

function resolver_cwd(string $cwdSalvo, string $wsReal): string {
    if ($cwdSalvo === '' || $cwdSalvo === '~') return $wsReal;
    $cand = $cwdSalvo;
    if (strpos($cand, '~/') === 0) {
        $cand = $wsReal . DIRECTORY_SEPARATOR . substr($cand, 2);
    }
    $real = realpath($cand);
    if ($real && is_dir($real)) {
        $rNorm = str_replace('\\', '/', $real);
        $wNorm = rtrim(str_replace('\\', '/', $wsReal), '/');
        if (stripos($rNorm, $wNorm) === 0) {
            return $real;
        }
    }
    return $wsReal;
}

function porta_aberta(int $porta): bool {
    $fp = @fsockopen('127.0.0.1', $porta, $errno, $errstr, 0.25);
    if ($fp) {
        fclose($fp);
        return true;
    }
    return false;
}

function encontrar_porta_livre(int $inicio = 9100, int $fim = 9199): ?int {
    for ($p = $inicio; $p <= $fim; $p++) {
        if (!porta_aberta($p)) return $p;
    }
    return null;
}

function comando_bloqueado(string $cmd): ?string {
    $low = strtolower(trim($cmd));
    $bloqueios = [
        '/\brm\s+-[a-z]*r[a-z]*f?\s+\/(\s|$)/i' => 'Remoção recursiva na raiz bloqueada por segurança.',
        '/\bmkfs\b|\bdd\s+if=/i'                => 'Operação de disco bloqueada por segurança.',
        '/\b(shutdown|reboot|poweroff|halt|init\s+0)\b/i' => 'Comando de desligamento bloqueado.',
        '/:\(\)\s*\{\s*:\s*\|\s*:\s*&\s*\}\s*;\s*:/'      => 'Fork bomb bloqueado.',
    ];
    foreach ($bloqueios as $rx => $motivo) {
        if (preg_match($rx, $low)) return $motivo;
    }
    return null;
}

function executar_shell_seguro(string $cmd, string $cwd, int $timeoutSeg = 15): array {
    if (!function_exists('proc_open')) {
        return ['saida' => 'Erro: proc_open está desabilitado nesta instalação do PHP.', 'exit' => 126];
    }
    $isWin = stripos(PHP_OS_FAMILY, 'Windows') !== false;
    $spec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $cmdExec = $isWin ? ('cmd /C ' . $cmd) : ('/bin/sh -c ' . escapeshellarg($cmd));
    $proc = @proc_open($cmdExec, $spec, $pipes, $cwd);
    if (!is_resource($proc)) {
        return ['saida' => 'Não foi possível iniciar o processo do shell.', 'exit' => 1];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $inicio = microtime(true);
    $expirou = false;
    $maxBytes = 32768;

    while (true) {
        $status = proc_get_status($proc);
        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);

        if (strlen($stdout) + strlen($stderr) > $maxBytes) {
            @proc_terminate($proc);
            $stderr .= "\n[saída truncada em 32 KB]";
            break;
        }
        if (!$status['running']) {
            break;
        }
        if ((microtime(true) - $inicio) >= $timeoutSeg) {
            $expirou = true;
            @proc_terminate($proc);
            break;
        }
        usleep(30000);
    }

    $stdout .= stream_get_contents($pipes[1]);
    $stderr .= stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($proc);
    if ($expirou) {
        $stderr .= "\n[tempo limite de {$timeoutSeg}s atingido — processo encerrado]";
        $exitCode = 124;
    }

    $saida = rtrim($stdout . ($stderr !== '' ? (($stdout !== '' ? "\n" : '') . $stderr) : ''));
    return ['saida' => $saida, 'exit' => (int) $exitCode];
}

function garantir_terminal_padrao(PDO $pdo, int $salaId, int $uid): array {
    $s = $pdo->prepare('SELECT * FROM projeto_terminais WHERE sala_id = ? ORDER BY id ASC');
    $s->execute([$salaId]);
    $lista = $s->fetchAll();
    if (!$lista) {
        $ins = $pdo->prepare("INSERT INTO projeto_terminais (sala_id, nome, cwd, criado_por) VALUES (?, 'Terminal #1', '~', ?) RETURNING *");
        $ins->execute([$salaId, $uid]);
        $novo = $ins->fetch();
        if ($novo) $lista[] = $novo;
    }
    return $lista;
}

function estado_servidor_projeto(PDO $pdo, int $salaId): array {
    $s = $pdo->prepare('SELECT id, nome, porta, pid FROM projeto_terminais WHERE sala_id = ? AND porta IS NOT NULL ORDER BY id ASC LIMIT 1');
    $s->execute([$salaId]);
    $srv = $s->fetch();
    if (!$srv) {
        return ['ativo' => false, 'porta' => null, 'pid' => null, 'terminal_id' => null, 'url' => ''];
    }
    $porta = (int) $srv['porta'];
    $ativo = $porta > 0 && porta_aberta($porta);
    if (!$ativo) {
        $pdo->prepare('UPDATE projeto_terminais SET porta = NULL, pid = NULL WHERE id = ?')->execute([(int) $srv['id']]);
        return ['ativo' => false, 'porta' => null, 'pid' => null, 'terminal_id' => null, 'url' => ''];
    }
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    $hostSemPorta = preg_replace('/:\d+$/', '', $host);
    $esquema = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return [
        'ativo'       => true,
        'porta'       => $porta,
        'pid'         => $srv['pid'] ? (int) $srv['pid'] : null,
        'terminal_id' => (int) $srv['id'],
        'url'         => "{$esquema}://{$hostSemPorta}:{$porta}/",
    ];
}

// ===== POST: ações de terminal e servidor =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        http_response_code(403);
        echo json_encode(['erro' => 'Sessão expirada. Recarregue a página.']);
        exit;
    }

    $acao = $_POST['acao'] ?? '';

    if (!$podeExecutar) {
        http_response_code(403);
        echo json_encode(['erro' => 'Apenas Editores, Gerentes, Dono do projeto ou Administradores podem operar os terminais.']);
        exit;
    }

    if ($acao === 'criar') {
        $sQtd = $pdo->prepare('SELECT COUNT(*) FROM projeto_terminais WHERE sala_id = ?');
        $sQtd->execute([$salaId]);
        $qtd = (int) $sQtd->fetchColumn();
        if ($qtd >= 8) {
            http_response_code(400);
            echo json_encode(['erro' => 'Limite de 8 terminais indexados por projeto atingido.']);
            exit;
        }
        $nome = trim($_POST['nome'] ?? '');
        if ($nome === '') $nome = 'Terminal #' . ($qtd + 1);
        $st = $pdo->prepare("INSERT INTO projeto_terminais (sala_id, nome, cwd, criado_por) VALUES (?, ?, '~', ?) RETURNING *");
        $st->execute([$salaId, mb_substr($nome, 0, 50), $uid]);
        $novo = $st->fetch();
        echo json_encode(['ok' => true, 'terminal' => $novo], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($acao === 'renomear') {
        $termId = (int) ($_POST['terminal_id'] ?? 0);
        $nome   = trim($_POST['nome'] ?? '');
        if ($termId <= 0 || $nome === '') {
            http_response_code(400);
            echo json_encode(['erro' => 'Informe um nome válido para o terminal.']);
            exit;
        }
        $pdo->prepare('UPDATE projeto_terminais SET nome = ? WHERE id = ? AND sala_id = ?')
            ->execute([mb_substr($nome, 0, 50), $termId, $salaId]);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($acao === 'fechar') {
        $termId = (int) ($_POST['terminal_id'] ?? 0);
        $sT = $pdo->prepare('SELECT * FROM projeto_terminais WHERE id = ? AND sala_id = ?');
        $sT->execute([$termId, $salaId]);
        $tRow = $sT->fetch();
        if (!$tRow) {
            http_response_code(404);
            echo json_encode(['erro' => 'Terminal não encontrado.']);
            exit;
        }
        if (!empty($tRow['pid'])) {
            $pidKill = (int) $tRow['pid'];
            if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
                @exec("taskkill /F /PID {$pidKill} 2>NUL");
            } else {
                @exec("kill {$pidKill} 2>/dev/null");
            }
        }
        $pdo->prepare('DELETE FROM projeto_terminais WHERE id = ? AND sala_id = ?')->execute([$termId, $salaId]);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($acao === 'limpar') {
        $termId = (int) ($_POST['terminal_id'] ?? 0);
        $pdo->prepare('DELETE FROM projeto_terminal_logs WHERE terminal_id = ? AND sala_id = ?')->execute([$termId, $salaId]);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($acao === 'criar_arquivo_teste') {
        $termId = (int) ($_POST['terminal_id'] ?? 0);
        $indexFile = $wsReal . DIRECTORY_SEPARATOR . 'index.php';
        $projNomeEsc = addslashes($proj['nome']);
        $conteudo = "<?php\n"
            . "header('Content-Type: text/html; charset=utf-8');\n"
            . "?>\n<!DOCTYPE html>\n<html lang=\"pt-BR\">\n<head>\n"
            . "<meta charset=\"UTF-8\">\n<title>Servidor de Testes · {$projNomeEsc}</title>\n"
            . "<style>body{font-family:system-ui,sans-serif;background:#0b1120;color:#f1f5f9;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0} .box{background:#111827;border:1px solid #334155;border-radius:14px;padding:32px;max-width:520px;box-shadow:0 12px 32px rgba(0,0,0,.4)} h1{margin:0 0 8px;color:#818cf8} code{background:#1e293b;padding:2px 6px;border-radius:5px}</style>\n"
            . "</head>\n<body>\n<div class=\"box\">\n"
            . "<h1>🚀 Servidor de Testes Ativo</h1>\n"
            . "<p>Projeto: <strong>{$projNomeEsc}</strong></p>\n"
            . "<p>PHP <code><?= PHP_VERSION ?></code> · Horário: <code><?= date('d/m/Y H:i:s') ?></code></p>\n"
            . "<p>Edite os arquivos em <code>workspaces/projeto_{$salaId}/</code> ou pelo terminal integrado do GS Group.</p>\n"
            . "</div>\n</body>\n</html>\n";
        file_put_contents($indexFile, $conteudo);

        if ($termId > 0) {
            $pdo->prepare('INSERT INTO projeto_terminal_logs (terminal_id, sala_id, usuario_id, comando, saida, codigo_exit, cwd) VALUES (?, ?, ?, ?, ?, 0, ?)')
                ->execute([$termId, $salaId, $uid, '# criar index.php de teste', "Arquivo index.php criado em workspaces/projeto_{$salaId}/index.php", '~']);
        }
        echo json_encode(['ok' => true, 'mensagem' => 'Arquivo index.php de teste criado no workspace do projeto!'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($acao === 'iniciar_servidor') {
        $termId = (int) ($_POST['terminal_id'] ?? 0);
        $srvAtual = estado_servidor_projeto($pdo, $salaId);
        if ($srvAtual['ativo']) {
            echo json_encode(['ok' => true, 'servidor' => $srvAtual, 'mensagem' => 'Servidor de testes já está ativo na porta ' . $srvAtual['porta'] . '.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $portaReq = (int) ($_POST['porta'] ?? 0);
        if ($portaReq >= 9000 && $portaReq <= 9999 && !porta_aberta($portaReq)) {
            $porta = $portaReq;
        } else {
            $porta = encontrar_porta_livre(9100, 9199);
        }
        if (!$porta) {
            http_response_code(500);
            echo json_encode(['erro' => 'Nenhuma porta livre encontrada entre 9100 e 9199.']);
            exit;
        }

        // Garante um index.php inicial se o workspace estiver vazio
        if (!is_file($wsReal . DIRECTORY_SEPARATOR . 'index.php') && !is_file($wsReal . DIRECTORY_SEPARATOR . 'index.html')) {
            $projNomeEsc = addslashes($proj['nome']);
            file_put_contents(
                $wsReal . DIRECTORY_SEPARATOR . 'index.php',
                "<?php echo '<h1>🚀 Servidor de testes — {$projNomeEsc}</h1><p>PHP ' . PHP_VERSION . ' · ' . date('d/m/Y H:i:s') . '</p>';\n"
            );
        }

        $phpBin = PHP_BINARY ?: 'php';
        $isWin = stripos(PHP_OS_FAMILY, 'Windows') !== false;
        $pid = null;

        if ($isWin) {
            $cmdWin = sprintf(
                'powershell -NoProfile -Command "$p = Start-Process -FilePath %s -ArgumentList \'-S\',\'0.0.0.0:%d\',\'-t\',%s -WindowStyle Hidden -PassThru; Write-Output $p.Id"',
                escapeshellarg($phpBin),
                $porta,
                escapeshellarg($wsReal)
            );
            $outPid = trim((string) @shell_exec($cmdWin));
            if (ctype_digit($outPid)) $pid = (int) $outPid;
        } else {
            $logFile = $wsReal . '/.server.log';
            $cmdUnix = sprintf(
                'nohup %s -S 0.0.0.0:%d -t %s > %s 2>&1 & echo $!',
                escapeshellarg($phpBin),
                $porta,
                escapeshellarg($wsReal),
                escapeshellarg($logFile)
            );
            $outPid = trim((string) @shell_exec($cmdUnix));
            if (ctype_digit($outPid)) $pid = (int) $outPid;
        }

        // Aguarda brevemente o servidor subir
        $subiu = false;
        for ($i = 0; $i < 12; $i++) {
            usleep(120000);
            if (porta_aberta($porta)) {
                $subiu = true;
                break;
            }
        }

        if (!$subiu) {
            http_response_code(500);
            echo json_encode(['erro' => "Não foi possível iniciar o servidor PHP na porta {$porta}. Verifique se o binário PHP CLI está disponível no ambiente."]);
            exit;
        }

        $listaTerms = garantir_terminal_padrao($pdo, $salaId, $uid);
        $alvoTermId = $termId > 0 ? $termId : (int) $listaTerms[0]['id'];
        $pdo->prepare('UPDATE projeto_terminais SET porta = ?, pid = ? WHERE id = ? AND sala_id = ?')
            ->execute([$porta, $pid, $alvoTermId, $salaId]);

        $srvNovo = estado_servidor_projeto($pdo, $salaId);
        $pdo->prepare('INSERT INTO projeto_terminal_logs (terminal_id, sala_id, usuario_id, comando, saida, codigo_exit, cwd) VALUES (?, ?, ?, ?, ?, 0, ?)')
            ->execute([$alvoTermId, $salaId, $uid, "php -S 0.0.0.0:{$porta} -t .", "Servidor de testes iniciado (PID " . ($pid ?: '?') . ") em {$srvNovo['url']}", '~']);
        registrar_evento_sala($salaId, $uid, "iniciou o servidor de testes do projeto na porta {$porta}");

        echo json_encode(['ok' => true, 'servidor' => $srvNovo], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($acao === 'parar_servidor') {
        $srv = estado_servidor_projeto($pdo, $salaId);
        if (!empty($srv['pid'])) {
            $pidKill = (int) $srv['pid'];
            if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
                @exec("taskkill /F /PID {$pidKill} 2>NUL");
            } else {
                @exec("kill {$pidKill} 2>/dev/null");
            }
        }
        $pdo->prepare('UPDATE projeto_terminais SET porta = NULL, pid = NULL WHERE sala_id = ?')->execute([$salaId]);
        if (!empty($srv['terminal_id'])) {
            $pdo->prepare('INSERT INTO projeto_terminal_logs (terminal_id, sala_id, usuario_id, comando, saida, codigo_exit, cwd) VALUES (?, ?, ?, ?, ?, 0, ?)')
                ->execute([(int) $srv['terminal_id'], $salaId, $uid, '# parar servidor', 'Servidor de testes encerrado.', '~']);
        }
        echo json_encode(['ok' => true, 'servidor' => estado_servidor_projeto($pdo, $salaId)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($acao === 'executar') {
        $termId = (int) ($_POST['terminal_id'] ?? 0);
        $cmd    = trim((string) ($_POST['comando'] ?? ''));
        if ($termId <= 0 || $cmd === '') {
            http_response_code(400);
            echo json_encode(['erro' => 'Terminal ou comando inválido.']);
            exit;
        }
        $cmd = mb_substr($cmd, 0, 1000);

        $sT = $pdo->prepare('SELECT * FROM projeto_terminais WHERE id = ? AND sala_id = ?');
        $sT->execute([$termId, $salaId]);
        $term = $sT->fetch();
        if (!$term) {
            http_response_code(404);
            echo json_encode(['erro' => 'Terminal não encontrado neste projeto.']);
            exit;
        }

        $cwdAbs = resolver_cwd((string) $term['cwd'], $wsReal);
        $cwdRel = caminho_relativo_ws($cwdAbs, $wsReal);

        // Comandos internos rápidos
        if (in_array(strtolower($cmd), ['clear', 'cls'], true)) {
            $pdo->prepare('DELETE FROM projeto_terminal_logs WHERE terminal_id = ? AND sala_id = ?')->execute([$termId, $salaId]);
            echo json_encode(['ok' => true, 'limpou' => true, 'cwd' => $cwdRel], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (preg_match('/^cd(?:\s+(.*))?$/i', $cmd, $mCd)) {
            $destinoRaw = trim($mCd[1] ?? '');
            $destinoRaw = trim($destinoRaw, "\"'");
            if ($destinoRaw === '' || $destinoRaw === '~' || $destinoRaw === '/') {
                $novoAbs = $wsReal;
            } else {
                $cand = (strpos($destinoRaw, '~/') === 0)
                    ? ($wsReal . DIRECTORY_SEPARATOR . substr($destinoRaw, 2))
                    : ($cwdAbs . DIRECTORY_SEPARATOR . $destinoRaw);
                $novoAbs = realpath($cand);
            }

            $saidaCd = '';
            $exitCd = 0;
            if (!$novoAbs || !is_dir($novoAbs)) {
                $saidaCd = "cd: diretório não encontrado: {$destinoRaw}";
                $exitCd = 1;
                $novoRel = $cwdRel;
            } else {
                $nNorm = str_replace('\\', '/', $novoAbs);
                $wNorm = rtrim(str_replace('\\', '/', $wsReal), '/');
                if (stripos($nNorm, $wNorm) !== 0) {
                    $saidaCd = 'cd: navegação restrita ao workspace deste projeto (~).';
                    $exitCd = 1;
                    $novoRel = $cwdRel;
                } else {
                    $novoRel = caminho_relativo_ws($novoAbs, $wsReal);
                    $pdo->prepare('UPDATE projeto_terminais SET cwd = ? WHERE id = ?')->execute([$novoRel, $termId]);
                }
            }

            $stLog = $pdo->prepare('INSERT INTO projeto_terminal_logs (terminal_id, sala_id, usuario_id, comando, saida, codigo_exit, cwd) VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id, criado_em');
            $stLog->execute([$termId, $salaId, $uid, $cmd, $saidaCd, $exitCd, $cwdRel]);
            $logRow = $stLog->fetch();

            echo json_encode([
                'ok'  => true,
                'cwd' => $novoRel,
                'log' => [
                    'id'          => (int) $logRow['id'],
                    'autor'       => $usuario['nome'],
                    'comando'     => $cmd,
                    'saida'       => $saidaCd,
                    'codigo_exit' => $exitCd,
                    'cwd'         => $cwdRel,
                    'hora'        => data_br($logRow['criado_em']),
                ],
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($motivoBloq = comando_bloqueado($cmd)) {
            $stLog = $pdo->prepare('INSERT INTO projeto_terminal_logs (terminal_id, sala_id, usuario_id, comando, saida, codigo_exit, cwd) VALUES (?, ?, ?, ?, ?, 126, ?) RETURNING id, criado_em');
            $stLog->execute([$termId, $salaId, $uid, $cmd, '⚠️ ' . $motivoBloq, $cwdRel]);
            $logRow = $stLog->fetch();
            echo json_encode([
                'ok'  => true,
                'cwd' => $cwdRel,
                'log' => [
                    'id'          => (int) $logRow['id'],
                    'autor'       => $usuario['nome'],
                    'comando'     => $cmd,
                    'saida'       => '⚠️ ' . $motivoBloq,
                    'codigo_exit' => 126,
                    'cwd'         => $cwdRel,
                    'hora'        => data_br($logRow['criado_em']),
                ],
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $res = executar_shell_seguro($cmd, $cwdAbs, 15);
        $stLog = $pdo->prepare('INSERT INTO projeto_terminal_logs (terminal_id, sala_id, usuario_id, comando, saida, codigo_exit, cwd) VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id, criado_em');
        $stLog->execute([$termId, $salaId, $uid, $cmd, $res['saida'], $res['exit'], $cwdRel]);
        $logRow = $stLog->fetch();

        echo json_encode([
            'ok'  => true,
            'cwd' => $cwdRel,
            'log' => [
                'id'          => (int) $logRow['id'],
                'autor'       => $usuario['nome'],
                'comando'     => $cmd,
                'saida'       => $res['saida'],
                'codigo_exit' => (int) $res['exit'],
                'cwd'         => $cwdRel,
                'hora'        => data_br($logRow['criado_em']),
            ],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['erro' => 'Ação inválida.']);
    exit;
}

// ===== GET: lista terminais, servidor de testes e logs =====
$terminais = garantir_terminal_padrao($pdo, $salaId, $uid);
$termIdReq = (int) ($_GET['terminal_id'] ?? 0);
$termAtual = $terminais[0];
foreach ($terminais as $t) {
    if ((int) $t['id'] === $termIdReq) {
        $termAtual = $t;
        break;
    }
}

$apos = (int) ($_GET['apos'] ?? 0);
if ($apos > 0) {
    $sL = $pdo->prepare("SELECT l.*, COALESCE(u.nome, 'Sistema') AS autor_nome
                         FROM projeto_terminal_logs l
                         LEFT JOIN usuarios u ON u.id = l.usuario_id
                         WHERE l.terminal_id = ? AND l.sala_id = ? AND l.id > ?
                         ORDER BY l.id ASC LIMIT 100");
    $sL->execute([(int) $termAtual['id'], $salaId, $apos]);
    $rows = $sL->fetchAll();
} else {
    $sL = $pdo->prepare("SELECT * FROM (
                             SELECT l.*, COALESCE(u.nome, 'Sistema') AS autor_nome
                             FROM projeto_terminal_logs l
                             LEFT JOIN usuarios u ON u.id = l.usuario_id
                             WHERE l.terminal_id = ? AND l.sala_id = ?
                             ORDER BY l.id DESC LIMIT 80
                         ) sub ORDER BY id ASC");
    $sL->execute([(int) $termAtual['id'], $salaId]);
    $rows = $sL->fetchAll();
}

$logs = [];
$ultimoId = $apos;
foreach ($rows as $r) {
    $lid = (int) $r['id'];
    if ($lid > $ultimoId) $ultimoId = $lid;
    $logs[] = [
        'id'          => $lid,
        'autor'       => $r['autor_nome'],
        'comando'     => $r['comando'],
        'saida'       => $r['saida'],
        'codigo_exit' => (int) $r['codigo_exit'],
        'cwd'         => $r['cwd'] ?: '~',
        'hora'        => data_br($r['criado_em']),
    ];
}

echo json_encode([
    'terminais'     => array_map(function ($t) {
        return [
            'id'    => (int) $t['id'],
            'nome'  => $t['nome'],
            'cwd'   => $t['cwd'] ?: '~',
            'porta' => $t['porta'] ? (int) $t['porta'] : null,
        ];
    }, $terminais),
    'terminal_id'   => (int) $termAtual['id'],
    'cwd'           => $termAtual['cwd'] ?: '~',
    'logs'          => $logs,
    'ultimo_id'     => $ultimoId,
    'pode_executar' => $podeExecutar,
    'workspace'     => 'workspaces/projeto_' . $salaId,
    'servidor'      => estado_servidor_projeto($pdo, $salaId),
], JSON_UNESCAPED_UNICODE);
