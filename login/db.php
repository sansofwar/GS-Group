<?php
// Conexão com banco SQLite (arquivo criado automaticamente)
session_start();
date_default_timezone_set('America/Sao_Paulo');

// Versão Offline (App Desktop instalado): banco local na máquina do usuário
define('GS_OFFLINE', getenv('GS_OFFLINE') === '1');
define('GS_TEMP_EMAIL', 'temporario@offline.local');
$caminhoBanco = getenv('GS_DB_PATH') ?: (__DIR__ . '/banco.sqlite');

$pdo = new PDO('sqlite:' . $caminhoBanco);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec("CREATE TABLE IF NOT EXISTS usuarios (
    id    INTEGER PRIMARY KEY AUTOINCREMENT,
    nome  TEXT NOT NULL,
    email TEXT NOT NULL UNIQUE,
    senha TEXT NOT NULL
)");

// Colunas de perfil (adicionadas se o banco for antigo)
$colunas = $pdo->query("PRAGMA table_info(usuarios)")->fetchAll(PDO::FETCH_COLUMN, 1);
if (!in_array('bio', $colunas)) {
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN bio TEXT NOT NULL DEFAULT ''");
}
if (!in_array('cor', $colunas)) {
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN cor TEXT NOT NULL DEFAULT '#4f46e5'");
}

if (!in_array('admin', $colunas)) {
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN admin INTEGER NOT NULL DEFAULT 0");
}
if (!in_array('cargo', $colunas)) {
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN cargo TEXT NOT NULL DEFAULT 'usuario'");
    $pdo->exec("UPDATE usuarios SET cargo = 'admin' WHERE admin = 1");
}
if (!in_array('foto', $colunas)) {
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN foto TEXT NOT NULL DEFAULT ''");
}
if (!in_array('capa', $colunas)) {
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN capa TEXT NOT NULL DEFAULT ''");
}
if (!in_array('ultimo_acesso', $colunas)) {
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN ultimo_acesso TEXT NOT NULL DEFAULT ''");
}
if (!in_array('status_online', $colunas)) {
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN status_online INTEGER NOT NULL DEFAULT 0");
}

// ===== Hierarquia de cargos e limites =====
// Nível maior = mais permissões. null = ilimitado.
define('CARGOS', [
    'visitante' => [
        'nivel'               => 1,
        'nome'                => 'Visitante',
        'icone'               => '👀',
        'max_notas'           => 3,
        'max_pastas'          => 0,
        'max_lembretes'       => 3,
        'max_salas'           => 0,
        'personalizar_perfil' => false,
        'painel_admin'        => false,
        'descricao'           => 'Até 3 notas na raiz e 3 lembretes. Sem pastas nem personalização.',
    ],
    'usuario' => [
        'nivel'               => 2,
        'nome'                => 'Usuário',
        'icone'               => '👤',
        'max_notas'           => 15,
        'max_pastas'          => 3,
        'max_lembretes'       => 15,
        'max_salas'           => 2,
        'personalizar_perfil' => true,
        'painel_admin'        => false,
        'descricao'           => 'Até 15 notas, 3 pastas, 15 lembretes e perfil personalizável.',
    ],
    'vip' => [
        'nivel'               => 3,
        'nome'                => 'VIP',
        'icone'               => '⭐',
        'max_notas'           => 100,
        'max_pastas'          => 20,
        'max_lembretes'       => 100,
        'max_salas'           => 10,
        'personalizar_perfil' => true,
        'painel_admin'        => false,
        'descricao'           => 'Até 100 notas, 20 pastas, 100 lembretes e personalização completa.',
    ],
    'moderador' => [
        'nivel'               => 4,
        'nome'                => 'Moderador',
        'icone'               => '🛡️',
        'max_notas'           => null,
        'max_pastas'          => null,
        'max_lembretes'       => null,
        'max_salas'           => null,
        'personalizar_perfil' => true,
        'painel_admin'        => false,
        'descricao'           => 'Usuário com notas, pastas, lembretes e salas ilimitados.',
    ],
    'admin' => [
        'nivel'               => 5,
        'nome'                => 'Administrador',
        'icone'               => '👑',
        'max_notas'           => null,
        'max_pastas'          => null,
        'max_lembretes'       => null,
        'max_salas'           => null,
        'personalizar_perfil' => true,
        'painel_admin'        => true,
        'descricao'           => 'Acesso total e ilimitado ao sistema e a todos os cargos.',
    ],
]);

$pdo->exec("CREATE TABLE IF NOT EXISTS notas (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    titulo        TEXT NOT NULL DEFAULT '',
    conteudo      TEXT NOT NULL DEFAULT '',
    criado_em     TEXT NOT NULL DEFAULT (datetime('now')),
    atualizado_em TEXT NOT NULL DEFAULT (datetime('now'))
)");

// Pastas das anotações (pai_id NULL = pasta raiz)
$pdo->exec("CREATE TABLE IF NOT EXISTS pastas (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    nome       TEXT NOT NULL,
    pai_id     INTEGER REFERENCES pastas(id) ON DELETE SET NULL
)");

$colunasNotas = $pdo->query("PRAGMA table_info(notas)")->fetchAll(PDO::FETCH_COLUMN, 1);
if (!in_array('pasta_id', $colunasNotas)) {
    $pdo->exec("ALTER TABLE notas ADD COLUMN pasta_id INTEGER REFERENCES pastas(id) ON DELETE SET NULL");
}

// Compartilhamento de anotações e textos via convite do proprietário
$pdo->exec("CREATE TABLE IF NOT EXISTS nota_compartilhamentos (
    nota_id       INTEGER NOT NULL REFERENCES notas(id) ON DELETE CASCADE,
    usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    permissao     TEXT NOT NULL DEFAULT 'leitor', -- leitor | editor
    status        TEXT NOT NULL DEFAULT 'pendente', -- pendente | aceito
    convidado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
    notificado    INTEGER NOT NULL DEFAULT 0,
    criado_em     TEXT NOT NULL DEFAULT (datetime('now')),
    PRIMARY KEY (nota_id, usuario_id)
)");

// Lista de amigos (convites e amizades aceitas)
$pdo->exec("CREATE TABLE IF NOT EXISTS amizades (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    amigo_id   INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    status     TEXT NOT NULL DEFAULT 'pendente', -- pendente | aceito
    notificado INTEGER NOT NULL DEFAULT 0,
    criado_em  TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE(usuario_id, amigo_id)
)");

// Feed de posts no perfil do usuário (likes e comentários)
$pdo->exec("CREATE TABLE IF NOT EXISTS perfil_posts (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    conteudo   TEXT NOT NULL,
    imagem     TEXT NOT NULL DEFAULT '',
    criado_em  TEXT NOT NULL DEFAULT (datetime('now'))
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS perfil_post_likes (
    post_id    INTEGER NOT NULL REFERENCES perfil_posts(id) ON DELETE CASCADE,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    criado_em  TEXT NOT NULL DEFAULT (datetime('now')),
    PRIMARY KEY (post_id, usuario_id)
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS perfil_post_comentarios (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    post_id    INTEGER NOT NULL REFERENCES perfil_posts(id) ON DELETE CASCADE,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    conteudo   TEXT NOT NULL,
    criado_em  TEXT NOT NULL DEFAULT (datetime('now'))
)");

define('PERMISSOES_NOTA', [
    'leitor' => [
        'nome'  => 'Leitor',
        'icone' => '👀',
        'desc'  => 'Pode visualizar e ler o texto da anotação.',
    ],
    'editor' => [
        'nome'  => 'Editor',
        'icone' => '✏️',
        'desc'  => 'Pode visualizar e editar o título e o texto da anotação.',
    ],
]);

// Lembretes (podem ou não estar vinculados a uma anotação)
$pdo->exec("CREATE TABLE IF NOT EXISTS lembretes (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id  INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    nota_id     INTEGER REFERENCES notas(id) ON DELETE SET NULL,
    titulo      TEXT NOT NULL,
    descricao   TEXT NOT NULL DEFAULT '',
    data_hora   TEXT NOT NULL,
    prioridade  TEXT NOT NULL DEFAULT 'normal',
    concluido   INTEGER NOT NULL DEFAULT 0,
    criado_em   TEXT NOT NULL DEFAULT (datetime('now'))
)");

$colunasLemb = $pdo->query("PRAGMA table_info(lembretes)")->fetchAll(PDO::FETCH_COLUMN, 1);
if (!in_array('notificado', $colunasLemb)) {
    $pdo->exec("ALTER TABLE lembretes ADD COLUMN notificado INTEGER NOT NULL DEFAULT 0");
}

// ===== Salas de trabalho compartilhadas =====
$pdo->exec("CREATE TABLE IF NOT EXISTS salas (
    id        INTEGER PRIMARY KEY AUTOINCREMENT,
    dono_id   INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    nome      TEXT NOT NULL,
    descricao TEXT NOT NULL DEFAULT '',
    cor       TEXT NOT NULL DEFAULT '#4f46e5',
    criado_em TEXT NOT NULL DEFAULT (datetime('now'))
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS sala_membros (
    sala_id       INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    permissao     TEXT NOT NULL DEFAULT 'leitor',
    adicionado_em TEXT NOT NULL DEFAULT (datetime('now')),
    PRIMARY KEY (sala_id, usuario_id)
)");

// Status do convite: 'pendente' até o convidado aceitar ('aceito')
$colunasSm = $pdo->query("PRAGMA table_info(sala_membros)")->fetchAll(PDO::FETCH_COLUMN, 1);
if (!in_array('status', $colunasSm)) {
    $pdo->exec("ALTER TABLE sala_membros ADD COLUMN status TEXT NOT NULL DEFAULT 'aceito'");
}
if (!in_array('convidado_por', $colunasSm)) {
    $pdo->exec("ALTER TABLE sala_membros ADD COLUMN convidado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL");
}
if (!in_array('notificado', $colunasSm)) {
    $pdo->exec("ALTER TABLE sala_membros ADD COLUMN notificado INTEGER NOT NULL DEFAULT 0");
}

$pdo->exec("CREATE TABLE IF NOT EXISTS sala_quadro (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    sala_id        INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    autor_id       INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    responsavel_id INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
    titulo         TEXT NOT NULL,
    descricao      TEXT NOT NULL DEFAULT '',
    data_hora      TEXT NOT NULL DEFAULT '',
    prioridade     TEXT NOT NULL DEFAULT 'normal',
    status         TEXT NOT NULL DEFAULT 'fazer',
    criado_em      TEXT NOT NULL DEFAULT (datetime('now'))
)");

// Tokens persistentes para "Manter conectado"
$pdo->exec("CREATE TABLE IF NOT EXISTS tokens_login (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    token_hash TEXT NOT NULL UNIQUE,
    expira_em  INTEGER NOT NULL
)");

// Chat em tempo real e registro de atualizações nas salas
$pdo->exec("CREATE TABLE IF NOT EXISTS sala_mensagens (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    sala_id    INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    mensagem   TEXT NOT NULL,
    tipo       TEXT NOT NULL DEFAULT 'chat', -- chat | evento
    criado_em  TEXT NOT NULL DEFAULT (datetime('now'))
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS sala_leitura (
    sala_id     INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    usuario_id  INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    ultimo_id   INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (sala_id, usuario_id)
)");

function registrar_evento_sala($salaId, $usuarioId, $texto) {
    global $pdo;
    $pdo->prepare("INSERT INTO sala_mensagens (sala_id, usuario_id, mensagem, tipo) VALUES (?, ?, ?, 'evento')")
        ->execute([(int) $salaId, (int) $usuarioId, $texto]);
}

// Permissões internas de cada sala (distribuídas pelo dono)
define('PERMISSOES_SALA', [
    'leitor' => [
        'nivel' => 1, 'nome' => 'Leitor', 'icone' => '👀',
        'desc'  => 'Apenas visualiza o quadro e os membros da sala.',
    ],
    'colaborador' => [
        'nivel' => 2, 'nome' => 'Colaborador', 'icone' => '✍️',
        'desc'  => 'Cria lembretes e edita/move os próprios ou atribuídos a si.',
    ],
    'editor' => [
        'nivel' => 3, 'nome' => 'Editor', 'icone' => '🛠️',
        'desc'  => 'Cria, edita, move e exclui qualquer lembrete do quadro.',
    ],
    'gerente' => [
        'nivel' => 4, 'nome' => 'Gerente', 'icone' => '⭐',
        'desc'  => 'Gerencia o quadro e convida/remove membros comuns.',
    ],
    'dono' => [
        'nivel' => 5, 'nome' => 'Dono', 'icone' => '👑',
        'desc'  => 'Controle total da sala, membros e permissões.',
    ],
]);

// ===== Funções auxiliares =====

function e($texto) {
    return htmlspecialchars((string) $texto, ENT_QUOTES, 'UTF-8');
}

// Exige login e devolve os dados do usuário logado
function exigir_login() {
    global $pdo;
    if (!isset($_SESSION['usuario_id'])) {
        header('Location: index.php');
        exit;
    }
    $stmt = $pdo->prepare('SELECT * FROM usuarios WHERE id = ?');
    $stmt->execute([$_SESSION['usuario_id']]);
    $usuario = $stmt->fetch();
    if (!$usuario) {
        session_destroy();
        header('Location: index.php');
        exit;
    }
    if (($usuario['email'] ?? '') === GS_TEMP_EMAIL) {
        $_SESSION['modo_temporario'] = true;
    }
    registrar_presenca($usuario['id']);
    return $usuario;
}

// ===== Modo temporário (sem login) na versão Offline =====

function eh_temporario($usuario = null) {
    if (!empty($_SESSION['modo_temporario'])) return true;
    return is_array($usuario) && (($usuario['email'] ?? '') === GS_TEMP_EMAIL);
}

function limpar_dados_temporarios() {
    global $pdo;
    $s = $pdo->prepare('SELECT id FROM usuarios WHERE email = ?');
    $s->execute([GS_TEMP_EMAIL]);
    $tempId = (int) $s->fetchColumn();
    if (!$tempId) return;

    $pdo->prepare('DELETE FROM perfil_post_likes WHERE usuario_id = ? OR post_id IN (SELECT id FROM perfil_posts WHERE usuario_id = ?)')->execute([$tempId, $tempId]);
    $pdo->prepare('DELETE FROM perfil_post_comentarios WHERE usuario_id = ? OR post_id IN (SELECT id FROM perfil_posts WHERE usuario_id = ?)')->execute([$tempId, $tempId]);
    $pdo->prepare('DELETE FROM perfil_posts WHERE usuario_id = ?')->execute([$tempId]);
    $pdo->prepare('DELETE FROM nota_compartilhamentos WHERE usuario_id = ? OR nota_id IN (SELECT id FROM notas WHERE usuario_id = ?)')->execute([$tempId, $tempId]);
    $pdo->prepare('DELETE FROM lembretes WHERE usuario_id = ?')->execute([$tempId]);
    $pdo->prepare('DELETE FROM notas WHERE usuario_id = ?')->execute([$tempId]);
    $pdo->prepare('DELETE FROM pastas WHERE usuario_id = ?')->execute([$tempId]);
    $pdo->prepare('DELETE FROM amizades WHERE usuario_id = ? OR amigo_id = ?')->execute([$tempId, $tempId]);
    $pdo->prepare('DELETE FROM tokens_login WHERE usuario_id = ?')->execute([$tempId]);
    $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$tempId]);
}

function criar_sessao_temporaria() {
    global $pdo;
    limpar_dados_temporarios();
    limpar_manter_logado();

    $senhaAleatoria = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO usuarios (nome, email, senha, cargo, admin, cor) VALUES (?, ?, ?, 'usuario', 0, '#f59e0b')")
        ->execute(['Visitante Temporário', GS_TEMP_EMAIL, $senhaAleatoria]);
    $tempId = (int) $pdo->lastInsertId();

    session_regenerate_id(true);
    $_SESSION['usuario_id']      = $tempId;
    $_SESSION['usuario_nome']    = 'Visitante Temporário';
    $_SESSION['modo_temporario'] = true;
    return $tempId;
}

// ===== Presença online / tempo offline e amizades =====

define('ONLINE_JANELA_SEGUNDOS', 90);

function registrar_presenca($usuarioId) {
    global $pdo;
    $pdo->prepare("UPDATE usuarios SET ultimo_acesso = datetime('now'), status_online = 1 WHERE id = ?")
        ->execute([(int) $usuarioId]);
}

function marcar_offline($usuarioId) {
    global $pdo;
    $pdo->prepare("UPDATE usuarios SET ultimo_acesso = datetime('now'), status_online = 0 WHERE id = ?")
        ->execute([(int) $usuarioId]);
}

function status_presenca($ultimoAcesso, $statusOnline = 1) {
    if (!$ultimoAcesso) {
        return [
            'online'           => false,
            'texto'            => 'Offline',
            'ultimo_br'        => 'Sem registro de acesso',
            'segundos_offline' => null,
        ];
    }

    try {
        $dt = new DateTime($ultimoAcesso, new DateTimeZone('UTC'));
        $ts = $dt->getTimestamp();
    } catch (Exception $e) {
        return [
            'online'           => false,
            'texto'            => 'Offline',
            'ultimo_br'        => 'Sem registro de acesso',
            'segundos_offline' => null,
        ];
    }

    $diff = max(0, time() - $ts);
    $dtLocal = clone $dt;
    $dtLocal->setTimezone(new DateTimeZone(date_default_timezone_get()));
    $ultimoBr = $dtLocal->format('d/m/Y H:i');

    if ((int) $statusOnline === 1 && $diff <= ONLINE_JANELA_SEGUNDOS) {
        return [
            'online'           => true,
            'texto'            => 'Disponível online',
            'ultimo_br'        => 'Ativo agora',
            'segundos_offline' => 0,
        ];
    }

    if ($diff < 60) {
        $texto = 'Offline há menos de 1 min';
    } elseif ($diff < 3600) {
        $min = (int) floor($diff / 60);
        $texto = 'Offline há ' . $min . ' min';
    } elseif ($diff < 86400) {
        $h = (int) floor($diff / 3600);
        $min = (int) floor(($diff % 3600) / 60);
        $texto = $min > 0 ? "Offline há {$h}h {$min}min" : "Offline há {$h}h";
    } elseif ($diff < 2592000) {
        $d = (int) floor($diff / 86400);
        $h = (int) floor(($diff % 86400) / 3600);
        $labelD = $d === 1 ? '1 dia' : "{$d} dias";
        $texto = ($d < 7 && $h > 0) ? "Offline há {$labelD} e {$h}h" : "Offline há {$labelD}";
    } else {
        $m = (int) floor($diff / 2592000);
        $texto = $m === 1 ? 'Offline há 1 mês' : "Offline há {$m} meses";
    }

    return [
        'online'           => false,
        'texto'            => $texto,
        'ultimo_br'        => 'Visto por último em ' . $ultimoBr,
        'segundos_offline' => $diff,
    ];
}

function listar_amigos($usuarioId) {
    global $pdo;
    $uid = (int) $usuarioId;
    $s = $pdo->prepare("SELECT u.id, u.nome, u.email, u.bio, u.cor, u.foto, u.cargo, u.admin,
                               u.ultimo_acesso, u.status_online, a.id AS amizade_id, a.criado_em AS amigos_desde
                        FROM amizades a
                        JOIN usuarios u ON u.id = CASE WHEN a.usuario_id = ? THEN a.amigo_id ELSE a.usuario_id END
                        WHERE (a.usuario_id = ? OR a.amigo_id = ?) AND a.status = 'aceito'");
    $s->execute([$uid, $uid, $uid]);
    $amigos = [];
    foreach ($s->fetchAll() as $row) {
        $pres = status_presenca($row['ultimo_acesso'], $row['status_online']);
        $row['presenca'] = $pres;
        $amigos[] = $row;
    }

    usort($amigos, function ($a, $b) {
        if ($a['presenca']['online'] !== $b['presenca']['online']) {
            return $a['presenca']['online'] ? -1 : 1;
        }
        $sa = $a['presenca']['segundos_offline'];
        $sb = $b['presenca']['segundos_offline'];
        if ($sa === null && $sb !== null) return 1;
        if ($sb === null && $sa !== null) return -1;
        if ($sa !== $sb) return $sa <=> $sb;
        return strcasecmp($a['nome'], $b['nome']);
    });

    return $amigos;
}

function selo_permissao_nota($perm) {
    $p = isset(PERMISSOES_NOTA[$perm]) ? $perm : 'leitor';
    $info = PERMISSOES_NOTA[$p];
    return '<span class="selo papel-' . e($p) . '">' . $info['icone'] . ' ' . e($info['nome']) . '</span>';
}

// ===== Funções de cargo e permissão =====

function cargo_valido($cargo) {
    return isset(CARGOS[$cargo]) ? $cargo : 'usuario';
}

function cargo_usuario($usuario) {
    if (!empty($usuario['cargo']) && isset(CARGOS[$usuario['cargo']])) {
        return $usuario['cargo'];
    }
    return !empty($usuario['admin']) ? 'admin' : 'usuario';
}

function cargo_info($cargo) {
    return CARGOS[cargo_valido($cargo)];
}

function nivel_usuario($usuario) {
    return cargo_info(cargo_usuario($usuario))['nivel'];
}

function pode($usuario, $permissao) {
    $info = cargo_info(cargo_usuario($usuario));
    return !empty($info[$permissao]);
}

// Um admin gerencia qualquer outro usuário; moderador só gerencia níveis abaixo do seu
function pode_gerenciar($ator, $alvo) {
    if ((int) $ator['id'] === (int) $alvo['id']) return false;
    $cargoAtor = cargo_usuario($ator);
    if ($cargoAtor === 'admin') return true;
    return pode($ator, 'painel_admin') && nivel_usuario($ator) > nivel_usuario($alvo);
}

// Cargos que o ator pode atribuir a outros usuários
function cargos_atribuiveis($ator) {
    $cargoAtor = cargo_usuario($ator);
    $nivelAtor = nivel_usuario($ator);
    $lista = [];
    foreach (CARGOS as $chave => $info) {
        if ($cargoAtor === 'admin' || $info['nivel'] < $nivelAtor) {
            $lista[$chave] = $info;
        }
    }
    return $lista;
}

function selo_cargo($cargo) {
    $c = cargo_valido($cargo);
    $info = CARGOS[$c];
    return '<span class="selo cargo-' . e($c) . '">' . $info['icone'] . ' ' . e($info['nome']) . '</span>';
}

function texto_limite($atual, $max) {
    return $max === null ? "$atual / ∞" : "$atual / $max";
}

// Exige acesso ao painel administrativo (Moderador ou Administrador)
function exigir_painel() {
    $usuario = exigir_login();
    if (!pode($usuario, 'painel_admin')) {
        http_response_code(403);
        header('Location: painel.php');
        exit;
    }
    return $usuario;
}

// Mantido por compatibilidade
function exigir_admin() {
    return exigir_painel();
}

// Proteção simples contra CSRF nos formulários
function csrf_token() {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_campo() {
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}

function csrf_ok() {
    return isset($_POST['csrf']) && hash_equals(csrf_token(), $_POST['csrf']);
}

function inicial($nome) {
    return mb_strtoupper(mb_substr(trim($nome), 0, 1));
}

function cor_valida($cor) {
    return preg_match('/^#[0-9a-fA-F]{6}$/', $cor) ? $cor : '#4f46e5';
}

// ===== Upload e exibição de foto de perfil e capa =====

function arquivo_upload_existe($caminho) {
    return $caminho !== ''
        && strpos($caminho, 'uploads/') === 0
        && strpos($caminho, '..') === false
        && is_file(__DIR__ . '/' . $caminho);
}

function apagar_upload($caminho) {
    if (arquivo_upload_existe($caminho)) {
        @unlink(__DIR__ . '/' . $caminho);
    }
}

function salvar_imagem($campo, $prefixo, $uid, $maxBytes = 4194304) {
    if (!isset($_FILES[$campo]) || $_FILES[$campo]['error'] === UPLOAD_ERR_NO_FILE) {
        return null; // nenhum arquivo enviado
    }
    $arq = $_FILES[$campo];
    if ($arq['error'] !== UPLOAD_ERR_OK) {
        return ['erro' => 'Erro ao enviar a imagem. Tente um arquivo menor (máx. 4 MB).'];
    }
    if ($arq['size'] > $maxBytes) {
        return ['erro' => 'A imagem ultrapassa o limite de 4 MB.'];
    }

    $info = @getimagesize($arq['tmp_name']);
    $tipos = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_GIF  => 'gif',
    ];
    if (!$info || !isset($tipos[$info[2]])) {
        return ['erro' => 'Formato inválido. Envie uma imagem JPG, PNG, WebP ou GIF.'];
    }

    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    $rel = 'uploads/' . $prefixo . '_' . (int) $uid . '_' . bin2hex(random_bytes(4)) . '.' . $tipos[$info[2]];
    if (!move_uploaded_file($arq['tmp_name'], __DIR__ . '/' . $rel)) {
        return ['erro' => 'Não foi possível salvar a imagem no servidor.'];
    }
    return ['ok' => $rel];
}

function avatar_html($usuario, $classe = '', $id = '') {
    $cor = cor_valida($usuario['cor'] ?? '');
    $cls = trim('avatar ' . $classe);
    $idAttr = $id !== '' ? ' id="' . e($id) . '"' : '';
    if (arquivo_upload_existe($usuario['foto'] ?? '')) {
        return '<span' . $idAttr . ' class="' . $cls . ' tem-foto" style="background: ' . e($cor) . '">'
             . '<img src="' . e($usuario['foto']) . '" alt="' . e($usuario['nome'] ?? '') . '">'
             . '</span>';
    }
    return '<span' . $idAttr . ' class="' . $cls . '" style="background: ' . e($cor) . '">'
         . e(inicial($usuario['nome'] ?? '?'))
         . '</span>';
}

function capa_estilo($usuario) {
    $cor = cor_valida($usuario['cor'] ?? '');
    if (arquivo_upload_existe($usuario['capa'] ?? '')) {
        return "background-image: url('" . e($usuario['capa']) . "'); background-color: " . e($cor) . ";";
    }
    return 'background: linear-gradient(135deg, ' . e($cor) . ', var(--primaria));';
}

// Datas do SQLite estão em UTC -> converte para horário local
function data_br($data) {
    $dt = new DateTime($data, new DateTimeZone('UTC'));
    $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
    return $dt->format('d/m/Y H:i');
}

// ===== Manter conectado (cookie seguro por 30 dias) =====

function criar_manter_logado($usuarioId, $dias = 30) {
    global $pdo;
    $token  = bin2hex(random_bytes(32));
    $hash   = hash('sha256', $token);
    $expira = time() + ($dias * 86400);

    $pdo->prepare('DELETE FROM tokens_login WHERE expira_em < ?')->execute([time()]);
    $pdo->prepare('INSERT INTO tokens_login (usuario_id, token_hash, expira_em) VALUES (?, ?, ?)')
        ->execute([(int) $usuarioId, $hash, $expira]);

    setcookie('gs_lembrar', $token, [
        'expires'  => $expira,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function limpar_manter_logado() {
    global $pdo;
    if (!empty($_COOKIE['gs_lembrar'])) {
        $hash = hash('sha256', $_COOKIE['gs_lembrar']);
        $pdo->prepare('DELETE FROM tokens_login WHERE token_hash = ?')->execute([$hash]);
    }
    setcookie('gs_lembrar', '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    unset($_COOKIE['gs_lembrar']);
}

// Restaura sessão automaticamente se houver cookie válido
if (!isset($_SESSION['usuario_id']) && !empty($_COOKIE['gs_lembrar'])) {
    $hash = hash('sha256', $_COOKIE['gs_lembrar']);
    $stmtAuto = $pdo->prepare('SELECT u.id, u.nome
                               FROM tokens_login t
                               JOIN usuarios u ON u.id = t.usuario_id
                               WHERE t.token_hash = ? AND t.expira_em > ?');
    $stmtAuto->execute([$hash, time()]);
    $uAuto = $stmtAuto->fetch();
    if ($uAuto) {
        session_regenerate_id(true);
        $_SESSION['usuario_id']   = $uAuto['id'];
        $_SESSION['usuario_nome'] = $uAuto['nome'];
    } else {
        limpar_manter_logado();
    }
}
