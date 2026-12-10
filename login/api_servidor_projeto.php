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
$podeExecutar   = $ehAdminGlobal || $nivel >= 3; // Editor, Gerente, Dono, Admin
$podeConfigurar = $ehAdminGlobal || $nivel >= 4; // Gerente, Dono, Admin

define('TIPOS_SERVIDOR_PROJETO', [
    'minecraft' => ['nome' => 'Minecraft (Java SLP + RCON)', 'porta_padrao' => 25565],
    'source'    => ['nome' => 'Source / Steam (CS2, Rust, ARK, GMod...)', 'porta_padrao' => 27015],
    'fivem'     => ['nome' => 'FiveM / GTA RP (HTTP)', 'porta_padrao' => 30120],
    'http_json' => ['nome' => 'API HTTP / JSON (Servidor Próprio / Webhook)', 'porta_padrao' => 8080],
    'tcp'       => ['nome' => 'Ping TCP Genérico (Host + Porta)', 'porta_padrao' => 80],
]);

function buscar_servidor_proj(PDO $pdo, int $salaId): ?array {
    $s = $pdo->prepare('SELECT * FROM projeto_servidores WHERE sala_id = ?');
    $s->execute([$salaId]);
    $row = $s->fetch();
    return $row ?: null;
}

function registrar_log_servidor(PDO $pdo, int $salaId, int $uid, string $acao, string $comando, string $resposta, bool $ok): void {
    $pdo->prepare('INSERT INTO projeto_servidor_logs (sala_id, usuario_id, acao, comando, resposta, sucesso) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$salaId, $uid, mb_substr($acao, 0, 80), mb_substr($comando, 0, 600), mb_substr($resposta, 0, 2000), $ok ? 1 : 0]);
}

function http_request_json(string $url, string $method = 'GET', ?array $payload = null, string $token = '', int $timeout = 4): array {
    $headers = [
        'Accept: application/json, text/plain, */*',
        'User-Agent: GS-Group-ServerAdmin/1.8',
    ];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
        $headers[] = 'X-GS-Token: ' . $token;
    }
    $content = null;
    if ($payload !== null) {
        $content = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json; charset=utf-8';
        $headers[] = 'Content-Length: ' . strlen($content);
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => $method,
            'header'        => implode("\r\n", $headers),
            'content'       => $content ?? '',
            'timeout'       => $timeout,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer'      => false,
            'verify_peer_name' => false,
        ],
    ]);

    $t0 = microtime(true);
    $raw = @file_get_contents($url, false, $ctx);
    $ms = (int) round((microtime(true) - $t0) * 1000);

    $statusCode = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $h) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $h, $m)) {
                $statusCode = (int) $m[1];
                break;
            }
        }
    }

    if ($raw === false) {
        return ['ok' => false, 'status' => 0, 'ms' => $ms, 'raw' => '', 'json' => null, 'erro' => 'Servidor inacessível ou tempo limite esgotado.'];
    }
    $json = json_decode($raw, true);
    return [
        'ok'     => ($statusCode >= 200 && $statusCode < 300),
        'status' => $statusCode,
        'ms'     => $ms,
        'raw'    => $raw,
        'json'   => is_array($json) ? $json : null,
        'erro'   => ($statusCode >= 200 && $statusCode < 300) ? '' : ("HTTP {$statusCode}"),
    ];
}

// ===== Protocolo Minecraft Java SLP (TCP) =====
function mc_pack_varint(int $val): string {
    $out = '';
    while (true) {
        if (($val & ~0x7F) === 0) {
            $out .= chr($val);
            return $out;
        }
        $out .= chr(($val & 0x7F) | 0x80);
        $val = ($val >> 7) & 0x01FFFFFF;
    }
}

function mc_read_varint($fp): ?int {
    $numRead = 0;
    $result = 0;
    while (true) {
        $b = fread($fp, 1);
        if ($b === '' || $b === false) return null;
        $byte = ord($b);
        $value = $byte & 0x7F;
        $result |= ($value << (7 * $numRead));
        $numRead++;
        if ($numRead > 5) return null;
        if (($byte & 0x80) === 0) break;
    }
    return $result;
}

function mc_extrair_motd($desc): string {
    if (is_string($desc)) return trim(preg_replace('/§./u', '', $desc));
    if (is_array($desc)) {
        $txt = (string) ($desc['text'] ?? '');
        if (!empty($desc['extra']) && is_array($desc['extra'])) {
            foreach ($desc['extra'] as $ex) {
                $txt .= mc_extrair_motd($ex);
            }
        }
        return trim(preg_replace('/§./u', '', $txt));
    }
    return '';
}

function consultar_minecraft(string $host, int $porta): array {
    $t0 = microtime(true);
    $fp = @fsockopen($host, $porta, $errno, $errstr, 3);
    if (!$fp) {
        return ['online' => false, 'ping_ms' => null, 'erro' => "Offline ({$errstr})"];
    }
    stream_set_timeout($fp, 3);

    $handshake = "\x00"
        . mc_pack_varint(760)
        . mc_pack_varint(strlen($host)) . $host
        . pack('n', $porta)
        . mc_pack_varint(1);
    fwrite($fp, mc_pack_varint(strlen($handshake)) . $handshake);
    fwrite($fp, "\x01\x00");

    $pktLen = mc_read_varint($fp);
    $pktId  = mc_read_varint($fp);
    $strLen = mc_read_varint($fp);
    if ($pktLen === null || $pktId !== 0 || $strLen === null || $strLen <= 0 || $strLen > 262144) {
        fclose($fp);
        return ['online' => true, 'ping_ms' => (int) round((microtime(true) - $t0) * 1000), 'erro' => 'Porta aberta, mas resposta SLP inválida.'];
    }

    $jsonStr = '';
    while (strlen($jsonStr) < $strLen) {
        $chunk = fread($fp, $strLen - strlen($jsonStr));
        if ($chunk === '' || $chunk === false) break;
        $jsonStr .= $chunk;
    }
    fclose($fp);

    $ms = (int) round((microtime(true) - $t0) * 1000);
    $data = json_decode($jsonStr, true);
    if (!is_array($data)) {
        return ['online' => true, 'ping_ms' => $ms, 'erro' => 'Resposta JSON inválida do servidor Minecraft.'];
    }

    $listaJog = [];
    if (!empty($data['players']['sample']) && is_array($data['players']['sample'])) {
        foreach ($data['players']['sample'] as $sp) {
            if (!empty($sp['name'])) $listaJog[] = (string) $sp['name'];
        }
    }

    return [
        'online'          => true,
        'ping_ms'         => $ms,
        'jogadores'       => isset($data['players']['online']) ? (int) $data['players']['online'] : null,
        'capacidade'      => isset($data['players']['max']) ? (int) $data['players']['max'] : null,
        'versao'          => (string) ($data['version']['name'] ?? ''),
        'motd'            => mc_extrair_motd($data['description'] ?? ''),
        'lista_jogadores' => $listaJog,
    ];
}

// ===== Protocolo RCON (Minecraft / Source TCP) =====
function rcon_enviar_comando(string $host, int $porta, string $senha, string $comando): array {
    $fp = @fsockopen($host, $porta, $errno, $errstr, 3);
    if (!$fp) {
        return ['ok' => false, 'resposta' => "Não foi possível conectar ao RCON ({$host}:{$porta}): {$errstr}"];
    }
    stream_set_timeout($fp, 3);

    $enviarPkt = function (int $reqId, int $tipo, string $body) use ($fp): void {
        $pkt = pack('VV', $reqId, $tipo) . $body . "\x00\x00";
        fwrite($fp, pack('V', strlen($pkt)) . $pkt);
    };

    $lerPkt = function () use ($fp): ?array {
        $lenRaw = fread($fp, 4);
        if (strlen($lenRaw) < 4) return null;
        $len = unpack('V', $lenRaw)[1];
        if ($len < 10 || $len > 65536) return null;
        $buf = '';
        while (strlen($buf) < $len) {
            $ch = fread($fp, $len - strlen($buf));
            if ($ch === '' || $ch === false) break;
            $buf .= $ch;
        }
        if (strlen($buf) < 10) return null;
        $hdr = unpack('Vreq/Vtipo', substr($buf, 0, 8));
        $body = rtrim(substr($buf, 8), "\x00");
        return ['req' => $hdr['req'], 'tipo' => $hdr['tipo'], 'body' => $body];
    };

    // Auth (tipo 3)
    $enviarPkt(1, 3, $senha);
    $authResp = $lerPkt();
    if ($authResp && $authResp['tipo'] === 0) {
        // Alguns servidores Source enviam pacote vazio antes do AUTH_RESPONSE
        $authResp = $lerPkt();
    }
    if (!$authResp || $authResp['req'] === 0xFFFFFFFF || $authResp['req'] === -1) {
        fclose($fp);
        return ['ok' => false, 'resposta' => 'Autenticação RCON recusada. Verifique a senha RCON.'];
    }

    // ExecCommand (tipo 2)
    $enviarPkt(2, 2, $comando);
    $cmdResp = $lerPkt();
    fclose($fp);

    $txt = $cmdResp ? trim(preg_replace('/§./u', '', $cmdResp['body'])) : '';
    return ['ok' => true, 'resposta' => $txt !== '' ? $txt : '(Comando executado sem retorno de texto)'];
}

// ===== Protocolo Source Engine / Steam A2S_INFO (UDP) =====
function ler_cstring(string $buf, int &$off): string {
    $pos = strpos($buf, "\x00", $off);
    if ($pos === false) {
        $s = substr($buf, $off);
        $off = strlen($buf);
        return $s;
    }
    $s = substr($buf, $off, $pos - $off);
    $off = $pos + 1;
    return $s;
}

function consultar_source(string $host, int $porta): array {
    $t0 = microtime(true);
    $fp = @fsockopen("udp://{$host}", $porta, $errno, $errstr, 3);
    if (!$fp) {
        return ['online' => false, 'ping_ms' => null, 'erro' => "Offline ({$errstr})"];
    }
    stream_set_timeout($fp, 3);

    $payload = "\xFF\xFF\xFF\xFFTSource Engine Query\x00";
    fwrite($fp, $payload);
    $resp = @fread($fp, 4096);

    // Trata S2C_CHALLENGE (0x41) exigido por CS2/Steam recentes
    if ($resp && strlen($resp) >= 9 && ord($resp[4]) === 0x41) {
        $challenge = substr($resp, 5, 4);
        fwrite($fp, $payload . $challenge);
        $resp = @fread($fp, 4096);
    }
    fclose($fp);

    $ms = (int) round((microtime(true) - $t0) * 1000);
    if (!$resp || strlen($resp) < 10 || ord($resp[4]) !== 0x49) {
        return ['online' => false, 'ping_ms' => null, 'erro' => 'Sem resposta A2S_INFO do servidor Source/Steam.'];
    }

    $off = 6; // pula header 4 bytes + 0x49 + protocol byte
    $nomeSrv = ler_cstring($resp, $off);
    $mapa    = ler_cstring($resp, $off);
    $folder  = ler_cstring($resp, $off);
    $jogo    = ler_cstring($resp, $off);
    $off += 2; // Steam AppID (short)
    $jogadores  = isset($resp[$off]) ? ord($resp[$off]) : null;
    $capacidade = isset($resp[$off + 1]) ? ord($resp[$off + 1]) : null;

    return [
        'online'     => true,
        'ping_ms'    => $ms,
        'jogadores'  => $jogadores,
        'capacidade' => $capacidade,
        'mapa'       => $mapa,
        'versao'     => $jogo ?: $folder,
        'motd'       => $nomeSrv,
    ];
}

// ===== FiveM / GTA RP (HTTP) =====
function consultar_fivem(string $host, int $porta): array {
    $base = "http://{$host}:{$porta}";
    $rInfo = http_request_json($base . '/info.json', 'GET', null, '', 3);
    if (!$rInfo['ok'] || !is_array($rInfo['json'])) {
        return ['online' => false, 'ping_ms' => null, 'erro' => 'Servidor FiveM offline ou porta HTTP bloqueada.'];
    }
    $rPlayers = http_request_json($base . '/players.json', 'GET', null, '', 3);
    $playersArr = is_array($rPlayers['json']) ? $rPlayers['json'] : [];
    $lista = [];
    foreach ($playersArr as $pl) {
        if (!empty($pl['name'])) $lista[] = (string) $pl['name'];
    }
    $vars = $rInfo['json']['vars'] ?? [];
    $max = isset($vars['sv_maxClients']) ? (int) $vars['sv_maxClients'] : (isset($vars['sv_maxclients']) ? (int) $vars['sv_maxclients'] : null);

    return [
        'online'          => true,
        'ping_ms'         => $rInfo['ms'],
        'jogadores'       => count($playersArr),
        'capacidade'      => $max,
        'versao'          => (string) ($rInfo['json']['server'] ?? 'FiveM'),
        'motd'            => (string) ($vars['sv_projectName'] ?? $vars['sv_hostname'] ?? ''),
        'lista_jogadores' => $lista,
    ];
}

// ===== API HTTP / JSON (Genérico) =====
function consultar_http_json(array $srv): array {
    $url = trim((string) ($srv['status_url'] ?? ''));
    if ($url === '' && !empty($srv['host'])) {
        $porta = (int) ($srv['porta'] ?? 80);
        $esquema = ($porta === 443) ? 'https' : 'http';
        $url = "{$esquema}://{$srv['host']}" . ($porta && !in_array($porta, [80, 443], true) ? ":{$porta}" : '') . '/';
    }
    if ($url === '') {
        return ['online' => false, 'ping_ms' => null, 'erro' => 'Informe a URL de status ou host do servidor.'];
    }
    $r = http_request_json($url, 'GET', null, (string) ($srv['api_token'] ?? ''), 4);
    if (!$r['ok']) {
        return ['online' => false, 'ping_ms' => $r['ms'], 'erro' => $r['erro'] ?: 'Falha ao consultar API'];
    }
    $j = is_array($r['json']) ? $r['json'] : [];
    $online = array_key_exists('online', $j) ? (bool) $j['online'] : true;
    $jog = $j['players'] ?? $j['jogadores'] ?? $j['online_players'] ?? $j['users'] ?? null;
    if (is_array($jog) && isset($jog['online'])) {
        $jogVal = (int) $jog['online'];
    } elseif (is_numeric($jog)) {
        $jogVal = (int) $jog;
    } else {
        $jogVal = null;
    }
    $cap = $j['max_players'] ?? $j['capacidade'] ?? $j['max'] ?? (is_array($jog) && isset($jog['max']) ? $jog['max'] : null);
    $capVal = is_numeric($cap) ? (int) $cap : null;

    $lista = [];
    $rawLista = $j['player_list'] ?? $j['lista_jogadores'] ?? (is_array($jog) && isset($jog['sample']) ? $jog['sample'] : []);
    if (is_array($rawLista)) {
        foreach ($rawLista as $item) {
            if (is_string($item)) $lista[] = $item;
            elseif (is_array($item) && !empty($item['name'])) $lista[] = (string) $item['name'];
            elseif (is_array($item) && !empty($item['nome'])) $lista[] = (string) $item['nome'];
        }
    }

    return [
        'online'          => $online,
        'ping_ms'         => $r['ms'],
        'jogadores'       => $jogVal,
        'capacidade'      => $capVal,
        'mapa'            => (string) ($j['map'] ?? $j['mapa'] ?? ''),
        'versao'          => (string) ($j['version'] ?? $j['versao'] ?? ''),
        'motd'            => (string) ($j['motd'] ?? $j['nome'] ?? $j['name'] ?? ''),
        'cpu'             => isset($j['cpu']) ? (string) $j['cpu'] : '',
        'ram'             => isset($j['ram']) ? (string) $j['ram'] : '',
        'uptime'          => isset($j['uptime']) ? (string) $j['uptime'] : '',
        'lista_jogadores' => $lista,
    ];
}

// ===== TCP Ping Simples =====
function consultar_tcp(string $host, int $porta): array {
    $t0 = microtime(true);
    $fp = @fsockopen($host, $porta, $errno, $errstr, 3);
    $ms = (int) round((microtime(true) - $t0) * 1000);
    if (!$fp) {
        return ['online' => false, 'ping_ms' => null, 'erro' => "Offline ({$errstr})"];
    }
    fclose($fp);
    return ['online' => true, 'ping_ms' => $ms];
}

function consultar_telemetria(array $srv): array {
    $tipo  = $srv['tipo'] ?? 'http_json';
    $host  = trim((string) ($srv['host'] ?? ''));
    $porta = (int) ($srv['porta'] ?? 0);

    if ($tipo === 'minecraft' && $host !== '') {
        $res = consultar_minecraft($host, $porta ?: 25565);
    } elseif ($tipo === 'source' && $host !== '') {
        $res = consultar_source($host, $porta ?: 27015);
    } elseif ($tipo === 'fivem' && $host !== '') {
        $res = consultar_fivem($host, $porta ?: 30120);
    } elseif ($tipo === 'tcp' && $host !== '') {
        $res = consultar_tcp($host, $porta ?: 80);
    } else {
        $res = consultar_http_json($srv);
    }

    if (($res['capacidade'] ?? null) === null && !empty($srv['capacidade_manual'])) {
        $res['capacidade'] = (int) $srv['capacidade_manual'];
    }
    $res['verificado_em'] = date('H:i:s');
    return $res;
}

// ===== POST: salvar vínculo, executar comandos, ações rápidas e configs =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        http_response_code(403);
        echo json_encode(['erro' => 'Sessão expirada. Recarregue a página.']);
        exit;
    }

    $acao = $_POST['acao'] ?? '';

    if ($acao === 'salvar_servidor') {
        if (!$podeConfigurar) {
            http_response_code(403);
            echo json_encode(['erro' => 'Apenas Gerente, Dono do projeto ou Administrador pode configurar o servidor linkado.']);
            exit;
        }
        $nome       = mb_substr(trim($_POST['nome'] ?? ''), 0, 100);
        $tipo       = isset(TIPOS_SERVIDOR_PROJETO[$_POST['tipo'] ?? '']) ? $_POST['tipo'] : 'http_json';
        $host       = mb_substr(trim($_POST['host'] ?? ''), 0, 180);
        $porta      = max(0, min(65535, (int) ($_POST['porta'] ?? 0)));
        $rconPortaR = trim((string) ($_POST['rcon_porta'] ?? ''));
        $rconPorta  = ($rconPortaR !== '' && (int) $rconPortaR > 0) ? min(65535, (int) $rconPortaR) : null;
        $rconSenha  = trim((string) ($_POST['rcon_senha'] ?? ''));
        $statusUrl  = mb_substr(trim($_POST['status_url'] ?? ''), 0, 400);
        $acaoUrl    = mb_substr(trim($_POST['acao_url'] ?? ''), 0, 400);
        $apiToken   = trim((string) ($_POST['api_token'] ?? ''));
        $capManualR = trim((string) ($_POST['capacidade_manual'] ?? ''));
        $capManual  = ($capManualR !== '' && (int) $capManualR > 0) ? (int) $capManualR : null;

        if ($host === '' && $statusUrl === '') {
            http_response_code(400);
            echo json_encode(['erro' => 'Informe pelo menos o Host/IP ou a URL de Status do servidor.']);
            exit;
        }

        $existente = buscar_servidor_proj($pdo, $salaId);
        if ($existente) {
            // Mantém senha/token anteriores se o campo veio em branco
            if ($rconSenha === '') $rconSenha = (string) $existente['rcon_senha'];
            if ($apiToken === '')  $apiToken  = (string) $existente['api_token'];
        }

        $pdo->prepare("INSERT INTO projeto_servidores
            (sala_id, nome, tipo, host, porta, rcon_porta, rcon_senha, status_url, acao_url, api_token, capacidade_manual, atualizado_por, atualizado_em)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, " . PG_NOW_UTC . ")
            ON CONFLICT (sala_id) DO UPDATE SET
                nome = EXCLUDED.nome,
                tipo = EXCLUDED.tipo,
                host = EXCLUDED.host,
                porta = EXCLUDED.porta,
                rcon_porta = EXCLUDED.rcon_porta,
                rcon_senha = EXCLUDED.rcon_senha,
                status_url = EXCLUDED.status_url,
                acao_url = EXCLUDED.acao_url,
                api_token = EXCLUDED.api_token,
                capacidade_manual = EXCLUDED.capacidade_manual,
                atualizado_por = EXCLUDED.atualizado_por,
                atualizado_em = EXCLUDED.atualizado_em")
            ->execute([$salaId, $nome, $tipo, $host, $porta, $rconPorta, $rconSenha, $statusUrl, $acaoUrl, $apiToken, $capManual, $uid]);

        registrar_log_servidor($pdo, $salaId, $uid, 'configurar_servidor', "{$tipo} · {$host}:{$porta}", 'Vínculo do servidor atualizado com sucesso.', true);
        registrar_evento_sala($salaId, $uid, 'atualizou o vínculo do servidor do projeto (' . ($nome ?: $host ?: $statusUrl) . ')');

        $srvSalvo = buscar_servidor_proj($pdo, $salaId);
        echo json_encode([
            'ok'         => true,
            'mensagem'   => 'Servidor linkado ao projeto com sucesso!',
            'telemetria' => consultar_telemetria($srvSalvo),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($acao === 'desvincular_servidor') {
        if (!$podeConfigurar) {
            http_response_code(403);
            echo json_encode(['erro' => 'Sem permissão para desvincular servidor.']);
            exit;
        }
        $pdo->prepare('DELETE FROM projeto_servidores WHERE sala_id = ?')->execute([$salaId]);
        registrar_log_servidor($pdo, $salaId, $uid, 'desvincular_servidor', '', 'Servidor desvinculado do projeto.', true);
        echo json_encode(['ok' => true]);
        exit;
    }

    if (!$podeExecutar) {
        http_response_code(403);
        echo json_encode(['erro' => 'Apenas Editores, Gerentes, Dono do projeto ou Administradores podem enviar ações ao servidor.']);
        exit;
    }

    if ($acao === 'enviar_comando' || $acao === 'acao_rapida') {
        $srv = buscar_servidor_proj($pdo, $salaId);
        if (!$srv) {
            http_response_code(400);
            echo json_encode(['erro' => 'Nenhum servidor linkado a este projeto ainda.']);
            exit;
        }

        $comando = trim((string) ($_POST['comando'] ?? ''));
        $tipoAcao = trim((string) ($_POST['tipo_acao'] ?? 'comando'));
        if ($comando === '' && $acao === 'enviar_comando') {
            http_response_code(400);
            echo json_encode(['erro' => 'Digite um comando para enviar ao servidor.']);
            exit;
        }

        $usaRcon = !empty($srv['host']) && !empty($srv['rcon_porta']) && $srv['rcon_senha'] !== '';
        $usaHttp = !empty($srv['acao_url']);

        if ($usaRcon && ($tipoAcao === 'comando' || in_array($srv['tipo'], ['minecraft', 'source'], true))) {
            $res = rcon_enviar_comando($srv['host'], (int) $srv['rcon_porta'], $srv['rcon_senha'], $comando);
            registrar_log_servidor($pdo, $salaId, $uid, 'rcon:' . $tipoAcao, $comando, $res['resposta'], $res['ok']);
            registrar_evento_sala($salaId, $uid, "enviou comando RCON ao servidor: {$comando}");
            echo json_encode(['ok' => $res['ok'], 'resposta' => $res['resposta'], 'canal' => 'RCON'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($usaHttp) {
            $payload = [
                'projeto_id'   => $salaId,
                'projeto_nome' => $proj['nome'],
                'acao'         => $tipoAcao,
                'comando'      => $comando,
                'executado_por'=> $usuario['nome'],
                'timestamp'    => gmdate('c'),
            ];
            $r = http_request_json($srv['acao_url'], 'POST', $payload, (string) $srv['api_token'], 6);
            $respTxt = $r['ok']
                ? (trim((string) $r['raw']) !== '' ? mb_substr(trim((string) $r['raw']), 0, 1200) : "HTTP {$r['status']} OK ({$r['ms']} ms)")
                : ('Falha: ' . ($r['erro'] ?: 'Erro HTTP ' . $r['status']));
            registrar_log_servidor($pdo, $salaId, $uid, 'api:' . $tipoAcao, $comando ?: $tipoAcao, $respTxt, $r['ok']);
            registrar_evento_sala($salaId, $uid, "enviou ação administrativa ({$tipoAcao}) ao servidor linkado");
            echo json_encode(['ok' => $r['ok'], 'resposta' => $respTxt, 'canal' => 'HTTP API'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        http_response_code(400);
        echo json_encode(['erro' => 'Configure a Porta/Senha RCON ou a URL de Ação (API/Webhook) nas configurações do servidor para enviar comandos remotos.']);
        exit;
    }

    if ($acao === 'salvar_config') {
        $chave = trim((string) ($_POST['chave'] ?? ''));
        $valor = trim((string) ($_POST['valor'] ?? ''));
        if ($chave === '' || !preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $chave)) {
            http_response_code(400);
            echo json_encode(['erro' => 'Informe uma chave válida (letras, números, _, . ou -).']);
            exit;
        }
        $pdo->prepare("INSERT INTO projeto_configuracoes (sala_id, chave, valor) VALUES (?, ?, ?)
                       ON CONFLICT (sala_id, chave) DO UPDATE SET valor = EXCLUDED.valor")
            ->execute([$salaId, $chave, mb_substr($valor, 0, 500)]);
        registrar_log_servidor($pdo, $salaId, $uid, 'editar_config', "{$chave}={$valor}", 'Configuração salva no projeto.', true);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($acao === 'excluir_config') {
        $chave = trim((string) ($_POST['chave'] ?? ''));
        $pdo->prepare('DELETE FROM projeto_configuracoes WHERE sala_id = ? AND chave = ?')->execute([$salaId, $chave]);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($acao === 'sincronizar_configs') {
        $srv = buscar_servidor_proj($pdo, $salaId);
        if (!$srv || empty($srv['acao_url'])) {
            http_response_code(400);
            echo json_encode(['erro' => 'Configure a URL de Ação (API/Webhook) do servidor para sincronizar as variáveis do projeto.']);
            exit;
        }
        $sC = $pdo->prepare('SELECT chave, valor FROM projeto_configuracoes WHERE sala_id = ? ORDER BY chave ASC');
        $sC->execute([$salaId]);
        $mapa = [];
        foreach ($sC->fetchAll() as $row) {
            $mapa[$row['chave']] = $row['valor'];
        }
        $payload = [
            'projeto_id'    => $salaId,
            'projeto_nome'  => $proj['nome'],
            'acao'          => 'sincronizar_configuracoes',
            'configuracoes' => $mapa,
            'executado_por' => $usuario['nome'],
            'timestamp'     => gmdate('c'),
        ];
        $r = http_request_json($srv['acao_url'], 'POST', $payload, (string) $srv['api_token'], 6);
        $respTxt = $r['ok']
            ? ('Sincronizadas ' . count($mapa) . ' configuração(ões) · HTTP ' . $r['status'] . ' (' . $r['ms'] . ' ms)')
            : ('Falha ao sincronizar: ' . ($r['erro'] ?: 'HTTP ' . $r['status']));
        registrar_log_servidor($pdo, $salaId, $uid, 'sincronizar_configs', count($mapa) . ' variável(is)', $respTxt, $r['ok']);
        echo json_encode(['ok' => $r['ok'], 'resposta' => $respTxt], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['erro' => 'Ação inválida.']);
    exit;
}

// ===== GET: retorna vínculo, telemetria em tempo real, configs e logs =====
$srv = buscar_servidor_proj($pdo, $salaId);
$telemetria = $srv ? consultar_telemetria($srv) : null;

$sCfg = $pdo->prepare('SELECT chave, valor FROM projeto_configuracoes WHERE sala_id = ? ORDER BY chave ASC');
$sCfg->execute([$salaId]);
$configs = $sCfg->fetchAll();

$sLogs = $pdo->prepare("SELECT l.*, COALESCE(u.nome, 'Sistema') AS autor_nome
                        FROM projeto_servidor_logs l
                        LEFT JOIN usuarios u ON u.id = l.usuario_id
                        WHERE l.sala_id = ?
                        ORDER BY l.id DESC
                        LIMIT 25");
$sLogs->execute([$salaId]);
$logs = array_map(function ($r) {
    return [
        'id'       => (int) $r['id'],
        'autor'    => $r['autor_nome'],
        'acao'     => $r['acao'],
        'comando'  => $r['comando'],
        'resposta' => $r['resposta'],
        'sucesso'  => !empty($r['sucesso']),
        'hora'     => data_br($r['criado_em']),
    ];
}, $sLogs->fetchAll());

echo json_encode([
    'vinculado'       => $srv !== null,
    'pode_executar'   => $podeExecutar,
    'pode_configurar' => $podeConfigurar,
    'servidor'        => $srv ? [
        'nome'              => $srv['nome'],
        'tipo'              => $srv['tipo'],
        'tipo_nome'         => TIPOS_SERVIDOR_PROJETO[$srv['tipo']]['nome'] ?? $srv['tipo'],
        'host'              => $srv['host'],
        'porta'             => (int) $srv['porta'],
        'rcon_porta'        => $srv['rcon_porta'] ? (int) $srv['rcon_porta'] : null,
        'tem_rcon'          => !empty($srv['rcon_porta']) && $srv['rcon_senha'] !== '',
        'status_url'        => $srv['status_url'],
        'acao_url'          => $srv['acao_url'],
        'tem_token'         => $srv['api_token'] !== '',
        'capacidade_manual' => $srv['capacidade_manual'] ? (int) $srv['capacidade_manual'] : null,
    ] : null,
    'telemetria'      => $telemetria,
    'configs'         => $configs,
    'logs'            => $logs,
], JSON_UNESCAPED_UNICODE);
