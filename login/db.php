<?php
// Conexão com banco de dados PostgreSQL
session_start();
date_default_timezone_set('America/Sao_Paulo');

// Carrega variáveis de ambiente de .env (login/.env ou raiz/.env), se existir
foreach ([__DIR__ . '/.env', dirname(__DIR__) . '/.env'] as $arquivoEnv) {
    if (!is_file($arquivoEnv) || !is_readable($arquivoEnv)) continue;
    foreach (file($arquivoEnv, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linhaEnv) {
        $linhaEnv = trim($linhaEnv);
        if ($linhaEnv === '' || $linhaEnv[0] === '#' || strpos($linhaEnv, '=') === false) continue;
        [$chaveEnv, $valorEnv] = explode('=', $linhaEnv, 2);
        $chaveEnv = trim($chaveEnv);
        $valorEnv = trim($valorEnv);
        if ($valorEnv !== '' && (($valorEnv[0] === '"' && substr($valorEnv, -1) === '"') || ($valorEnv[0] === "'" && substr($valorEnv, -1) === "'"))) {
            $valorEnv = substr($valorEnv, 1, -1);
        }
        if ($chaveEnv !== '' && getenv($chaveEnv) === false) {
            putenv("$chaveEnv=$valorEnv");
            $_ENV[$chaveEnv] = $valorEnv;
        }
    }
}

define('GS_OFFLINE', getenv('GS_OFFLINE') === '1');
define('GS_TEMP_EMAIL', 'temporario@offline.local');
define('PG_NOW_UTC', "to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')");

// Monta conexão PostgreSQL a partir de DATABASE_URL ou variáveis DB_* / PG*
$dbUrl = getenv('DATABASE_URL') ?: '';
if ($dbUrl !== '') {
    $partesUrl = parse_url($dbUrl);
    $pgHost    = $partesUrl['host'] ?? '127.0.0.1';
    $pgPort    = (string) ($partesUrl['port'] ?? '5432');
    $pgDb      = ltrim($partesUrl['path'] ?? '/gs_group', '/');
    $pgUser    = isset($partesUrl['user']) ? rawurldecode($partesUrl['user']) : 'postgres';
    $pgPass    = isset($partesUrl['pass']) ? rawurldecode($partesUrl['pass']) : '';
    $queryUrl  = [];
    if (!empty($partesUrl['query'])) {
        parse_str($partesUrl['query'], $queryUrl);
    }
    $pgSslMode = $queryUrl['sslmode'] ?? (getenv('DB_SSLMODE') ?: getenv('PGSSLMODE') ?: '');
} else {
    $pgHost    = getenv('DB_HOST') ?: getenv('PGHOST') ?: '127.0.0.1';
    $pgPort    = getenv('DB_PORT') ?: getenv('PGPORT') ?: '5432';
    $pgDb      = getenv('DB_NAME') ?: getenv('PGDATABASE') ?: 'gs_group';
    $pgUser    = getenv('DB_USER') ?: getenv('PGUSER') ?: 'postgres';
    $pgPass    = getenv('DB_PASS') !== false ? getenv('DB_PASS') : (getenv('PGPASSWORD') !== false ? getenv('PGPASSWORD') : 'postgres');
    $pgSslMode = getenv('DB_SSLMODE') ?: getenv('PGSSLMODE') ?: '';
}

$dsn = "pgsql:host={$pgHost};port={$pgPort};dbname={$pgDb}";
if ($pgSslMode !== '') {
    $dsn .= ";sslmode={$pgSslMode}";
}

try {
    $pdo = new PDO($dsn, $pgUser, $pgPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Erro ao conectar ao PostgreSQL ({$pgHost}:{$pgPort}/{$pgDb}): " . $e->getMessage() . "\nVerifique se o serviço PostgreSQL está ativo, se a extensão pdo_pgsql está habilitada no PHP e se as credenciais em login/.env estão corretas.");
}

// Inicialização única do schema e índices (evita ~33 comandos DDL a cada requisição)
$schemaMarker = sys_get_temp_dir() . '/gs_group_schema_v12_' . md5($dsn) . '.ok';
if (!is_file($schemaMarker)) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS usuarios (
        id            SERIAL PRIMARY KEY,
        nome          TEXT NOT NULL,
        email         TEXT NOT NULL UNIQUE,
        senha         TEXT NOT NULL,
        bio           TEXT NOT NULL DEFAULT '',
        cor           TEXT NOT NULL DEFAULT '#4f46e5',
        admin         INTEGER NOT NULL DEFAULT 0,
        cargo         TEXT NOT NULL DEFAULT 'usuario',
        cargos        TEXT NOT NULL DEFAULT '',
        foto          TEXT NOT NULL DEFAULT '',
        capa          TEXT NOT NULL DEFAULT '',
        ultimo_acesso TEXT NOT NULL DEFAULT '',
        status_online INTEGER NOT NULL DEFAULT 0
    )");

    $pdo->exec("ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS bio TEXT NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS cor TEXT NOT NULL DEFAULT '#4f46e5'");
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS admin INTEGER NOT NULL DEFAULT 0");
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS cargo TEXT NOT NULL DEFAULT 'usuario'");
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS cargos TEXT NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS foto TEXT NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS capa TEXT NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS ultimo_acesso TEXT NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS status_online INTEGER NOT NULL DEFAULT 0");
    $pdo->exec("UPDATE usuarios SET cargo = 'admin' WHERE admin = 1 AND cargo = 'usuario'");
    $pdo->exec("UPDATE usuarios SET cargos = cargo WHERE cargos = ''");

    $pdo->exec("CREATE TABLE IF NOT EXISTS pastas (
        id         SERIAL PRIMARY KEY,
        usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        nome       TEXT NOT NULL,
        pai_id     INTEGER REFERENCES pastas(id) ON DELETE SET NULL
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS notas (
        id            SERIAL PRIMARY KEY,
        usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        pasta_id      INTEGER REFERENCES pastas(id) ON DELETE SET NULL,
        titulo        TEXT NOT NULL DEFAULT '',
        conteudo      TEXT NOT NULL DEFAULT '',
        criado_em     TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        atualizado_em TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");
    $pdo->exec("ALTER TABLE notas ADD COLUMN IF NOT EXISTS pasta_id INTEGER REFERENCES pastas(id) ON DELETE SET NULL");

    $pdo->exec("CREATE TABLE IF NOT EXISTS nota_compartilhamentos (
        nota_id       INTEGER NOT NULL REFERENCES notas(id) ON DELETE CASCADE,
        usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        permissao     TEXT NOT NULL DEFAULT 'leitor',
        status        TEXT NOT NULL DEFAULT 'pendente',
        convidado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
        notificado    INTEGER NOT NULL DEFAULT 0,
        criado_em     TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        PRIMARY KEY (nota_id, usuario_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS amizades (
        id         SERIAL PRIMARY KEY,
        usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        amigo_id   INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        status     TEXT NOT NULL DEFAULT 'pendente',
        notificado INTEGER NOT NULL DEFAULT 0,
        criado_em  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        UNIQUE(usuario_id, amigo_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS perfil_posts (
        id         SERIAL PRIMARY KEY,
        usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        conteudo   TEXT NOT NULL,
        imagem     TEXT NOT NULL DEFAULT '',
        criado_em  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS perfil_post_likes (
        post_id    INTEGER NOT NULL REFERENCES perfil_posts(id) ON DELETE CASCADE,
        usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        criado_em  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        PRIMARY KEY (post_id, usuario_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS perfil_post_comentarios (
        id         SERIAL PRIMARY KEY,
        post_id    INTEGER NOT NULL REFERENCES perfil_posts(id) ON DELETE CASCADE,
        usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        conteudo   TEXT NOT NULL,
        criado_em  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS lembretes (
        id          SERIAL PRIMARY KEY,
        usuario_id  INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        nota_id     INTEGER REFERENCES notas(id) ON DELETE SET NULL,
        titulo      TEXT NOT NULL,
        descricao   TEXT NOT NULL DEFAULT '',
        data_hora   TEXT NOT NULL,
        prioridade  TEXT NOT NULL DEFAULT 'normal',
        concluido   INTEGER NOT NULL DEFAULT 0,
        notificado  INTEGER NOT NULL DEFAULT 0,
        criado_em   TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");
    $pdo->exec("ALTER TABLE lembretes ADD COLUMN IF NOT EXISTS notificado INTEGER NOT NULL DEFAULT 0");

    $pdo->exec("CREATE TABLE IF NOT EXISTS salas (
        id         SERIAL PRIMARY KEY,
        dono_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        nome       TEXT NOT NULL,
        descricao  TEXT NOT NULL DEFAULT '',
        cor        TEXT NOT NULL DEFAULT '#4f46e5',
        status     TEXT NOT NULL DEFAULT 'ativo',
        prioridade TEXT NOT NULL DEFAULT 'normal',
        prazo      TEXT NOT NULL DEFAULT '',
        orcamento  NUMERIC(12,2) NOT NULL DEFAULT 0,
        criado_em  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");
    $pdo->exec("ALTER TABLE salas ADD COLUMN IF NOT EXISTS status TEXT NOT NULL DEFAULT 'ativo'");
    $pdo->exec("ALTER TABLE salas ADD COLUMN IF NOT EXISTS prioridade TEXT NOT NULL DEFAULT 'normal'");
    $pdo->exec("ALTER TABLE salas ADD COLUMN IF NOT EXISTS prazo TEXT NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE salas ADD COLUMN IF NOT EXISTS orcamento NUMERIC(12,2) NOT NULL DEFAULT 0");

    $pdo->exec("CREATE TABLE IF NOT EXISTS projeto_marcos (
        id         SERIAL PRIMARY KEY,
        sala_id    INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
        titulo     TEXT NOT NULL,
        descricao  TEXT NOT NULL DEFAULT '',
        prazo      TEXT NOT NULL DEFAULT '',
        concluido  INTEGER NOT NULL DEFAULT 0,
        criado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
        criado_em  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS projeto_configuracoes (
        id      SERIAL PRIMARY KEY,
        sala_id INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
        chave   TEXT NOT NULL,
        valor   TEXT NOT NULL DEFAULT '',
        UNIQUE(sala_id, chave)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS projeto_terminais (
        id         SERIAL PRIMARY KEY,
        sala_id    INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
        nome       TEXT NOT NULL DEFAULT 'Terminal #1',
        cwd        TEXT NOT NULL DEFAULT '',
        porta      INTEGER DEFAULT NULL,
        pid        INTEGER DEFAULT NULL,
        criado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
        criado_em  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS projeto_terminal_logs (
        id          SERIAL PRIMARY KEY,
        terminal_id INTEGER NOT NULL REFERENCES projeto_terminais(id) ON DELETE CASCADE,
        sala_id     INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
        usuario_id  INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
        comando     TEXT NOT NULL DEFAULT '',
        saida       TEXT NOT NULL DEFAULT '',
        codigo_exit INTEGER NOT NULL DEFAULT 0,
        cwd         TEXT NOT NULL DEFAULT '',
        criado_em   TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS projeto_servidores (
        id                SERIAL PRIMARY KEY,
        sala_id           INTEGER NOT NULL UNIQUE REFERENCES salas(id) ON DELETE CASCADE,
        nome              TEXT NOT NULL DEFAULT '',
        tipo              TEXT NOT NULL DEFAULT 'http_json',
        host              TEXT NOT NULL DEFAULT '',
        porta             INTEGER NOT NULL DEFAULT 0,
        rcon_porta        INTEGER DEFAULT NULL,
        rcon_senha        TEXT NOT NULL DEFAULT '',
        status_url        TEXT NOT NULL DEFAULT '',
        acao_url          TEXT NOT NULL DEFAULT '',
        api_token         TEXT NOT NULL DEFAULT '',
        capacidade_manual INTEGER DEFAULT NULL,
        atualizado_por    INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
        atualizado_em     TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS projeto_servidor_logs (
        id         SERIAL PRIMARY KEY,
        sala_id    INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
        usuario_id INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
        acao       TEXT NOT NULL DEFAULT '',
        comando    TEXT NOT NULL DEFAULT '',
        resposta   TEXT NOT NULL DEFAULT '',
        sucesso    INTEGER NOT NULL DEFAULT 1,
        criado_em  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS sala_membros (
        sala_id       INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
        usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        permissao     TEXT NOT NULL DEFAULT 'leitor',
        status        TEXT NOT NULL DEFAULT 'aceito',
        convidado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
        notificado    INTEGER NOT NULL DEFAULT 0,
        adicionado_em TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        PRIMARY KEY (sala_id, usuario_id)
    )");
    $pdo->exec("ALTER TABLE sala_membros ADD COLUMN IF NOT EXISTS status TEXT NOT NULL DEFAULT 'aceito'");
    $pdo->exec("ALTER TABLE sala_membros ADD COLUMN IF NOT EXISTS convidado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL");
    $pdo->exec("ALTER TABLE sala_membros ADD COLUMN IF NOT EXISTS notificado INTEGER NOT NULL DEFAULT 0");

    $pdo->exec("CREATE TABLE IF NOT EXISTS sala_quadro (
        id                  SERIAL PRIMARY KEY,
        sala_id             INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
        autor_id            INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        responsavel_id      INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
        nota_id             INTEGER REFERENCES notas(id) ON DELETE SET NULL,
        titulo              TEXT NOT NULL,
        descricao           TEXT NOT NULL DEFAULT '',
        data_hora           TEXT NOT NULL DEFAULT '',
        prioridade          TEXT NOT NULL DEFAULT 'normal',
        status              TEXT NOT NULL DEFAULT 'fazer',
        inspecionado_por    INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
        inspecionado_em     TEXT NOT NULL DEFAULT '',
        observacao_inspecao TEXT NOT NULL DEFAULT '',
        criado_em           TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");
    $pdo->exec("ALTER TABLE sala_quadro ADD COLUMN IF NOT EXISTS nota_id INTEGER REFERENCES notas(id) ON DELETE SET NULL");
    $pdo->exec("ALTER TABLE sala_quadro ADD COLUMN IF NOT EXISTS inspecionado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL");
    $pdo->exec("ALTER TABLE sala_quadro ADD COLUMN IF NOT EXISTS inspecionado_em TEXT NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE sala_quadro ADD COLUMN IF NOT EXISTS observacao_inspecao TEXT NOT NULL DEFAULT ''");

    $pdo->exec("CREATE TABLE IF NOT EXISTS tokens_login (
        id         SERIAL PRIMARY KEY,
        usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        token_hash TEXT NOT NULL UNIQUE,
        expira_em  BIGINT NOT NULL
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS sala_mensagens (
        id         SERIAL PRIMARY KEY,
        sala_id    INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
        usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        mensagem   TEXT NOT NULL,
        tipo       TEXT NOT NULL DEFAULT 'chat',
        criado_em  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS sala_leitura (
        sala_id       INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
        usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        ultimo_id     INTEGER NOT NULL DEFAULT 0,
        atualizado_em TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        PRIMARY KEY (sala_id, usuario_id)
    )");
    $pdo->exec("ALTER TABLE sala_leitura ADD COLUMN IF NOT EXISTS atualizado_em TEXT NOT NULL DEFAULT " . PG_NOW_UTC);

    $pdo->exec("CREATE TABLE IF NOT EXISTS nota_visualizacoes (
        nota_id       INTEGER NOT NULL REFERENCES notas(id) ON DELETE CASCADE,
        usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        visualizacoes INTEGER NOT NULL DEFAULT 1,
        primeira_vez  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        ultimo_acesso TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        PRIMARY KEY (nota_id, usuario_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS sala_visualizacoes (
        sala_id       INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
        usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        visualizacoes INTEGER NOT NULL DEFAULT 1,
        primeira_vez  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        ultimo_acesso TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        PRIMARY KEY (sala_id, usuario_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS perfil_post_visualizacoes (
        post_id       INTEGER NOT NULL REFERENCES perfil_posts(id) ON DELETE CASCADE,
        usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        visualizacoes INTEGER NOT NULL DEFAULT 1,
        primeira_vez  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        ultimo_acesso TEXT NOT NULL DEFAULT " . PG_NOW_UTC . ",
        PRIMARY KEY (post_id, usuario_id)
    )");

    // Módulo Contábil (Tesouraria: lançamentos e gastos/receitas fixas)
    $pdo->exec("CREATE TABLE IF NOT EXISTS contabil_fixos (
        id                 SERIAL PRIMARY KEY,
        usuario_id         INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        tipo               TEXT NOT NULL DEFAULT 'despesa',
        categoria          TEXT NOT NULL DEFAULT 'Fixo',
        descricao          TEXT NOT NULL,
        valor              NUMERIC(12,2) NOT NULL DEFAULT 0,
        dia_vencimento     INTEGER NOT NULL DEFAULT 5,
        parcelas_total     INTEGER DEFAULT NULL,
        parcelas_restantes INTEGER DEFAULT NULL,
        ativo              INTEGER NOT NULL DEFAULT 1,
        sala_id            INTEGER REFERENCES salas(id) ON DELETE SET NULL,
        criado_em          TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");
    $pdo->exec("ALTER TABLE contabil_fixos ADD COLUMN IF NOT EXISTS parcelas_total INTEGER DEFAULT NULL");
    $pdo->exec("ALTER TABLE contabil_fixos ADD COLUMN IF NOT EXISTS parcelas_restantes INTEGER DEFAULT NULL");
    $pdo->exec("ALTER TABLE contabil_fixos ADD COLUMN IF NOT EXISTS sala_id INTEGER REFERENCES salas(id) ON DELETE SET NULL");

    $pdo->exec("CREATE TABLE IF NOT EXISTS contabil_lancamentos (
        id         SERIAL PRIMARY KEY,
        usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        tipo       TEXT NOT NULL DEFAULT 'despesa',
        categoria  TEXT NOT NULL DEFAULT 'Outros',
        descricao  TEXT NOT NULL,
        valor      NUMERIC(12,2) NOT NULL DEFAULT 0,
        data_ref   TEXT NOT NULL,
        status     TEXT NOT NULL DEFAULT 'pago',
        fixo_id    INTEGER REFERENCES contabil_fixos(id) ON DELETE SET NULL,
        sala_id    INTEGER REFERENCES salas(id) ON DELETE SET NULL,
        criado_em  TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");
    $pdo->exec("ALTER TABLE contabil_lancamentos ADD COLUMN IF NOT EXISTS sala_id INTEGER REFERENCES salas(id) ON DELETE SET NULL");

    // Chat privado entre amigos (barra retrátil estilo Facebook)
    $pdo->exec("CREATE TABLE IF NOT EXISTS mensagens_privadas (
        id              SERIAL PRIMARY KEY,
        remetente_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        destinatario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        mensagem        TEXT NOT NULL,
        lida            INTEGER NOT NULL DEFAULT 0,
        criado_em       TEXT NOT NULL DEFAULT " . PG_NOW_UTC . "
    )");

    // Índices para acelerar consultas frequentes
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pastas_usuario ON pastas(usuario_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notas_usuario_pasta ON notas(usuario_id, pasta_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_nota_comp_usuario_status ON nota_compartilhamentos(usuario_id, status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_amizades_amigo_status ON amizades(amigo_id, status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_amizades_usuario_status ON amizades(usuario_id, status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_lembretes_usuario_status_dt ON lembretes(usuario_id, concluido, data_hora)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_salas_dono ON salas(dono_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_salas_status ON salas(status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_projeto_marcos_sala ON projeto_marcos(sala_id, concluido)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_contabil_lanc_sala ON contabil_lancamentos(sala_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_contabil_fixos_sala ON contabil_fixos(sala_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_projeto_terminais_sala ON projeto_terminais(sala_id, id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_projeto_term_logs_term ON projeto_terminal_logs(terminal_id, id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_projeto_srv_logs_sala ON projeto_servidor_logs(sala_id, id DESC)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sala_membros_usuario_status ON sala_membros(usuario_id, status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sala_quadro_sala_status ON sala_quadro(sala_id, status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sala_mensagens_sala_id ON sala_mensagens(sala_id, id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_perfil_posts_usuario ON perfil_posts(usuario_id, id DESC)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_perfil_comentarios_post ON perfil_post_comentarios(post_id, id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_contabil_lanc_data ON contabil_lancamentos(data_ref)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_contabil_lanc_tipo_data ON contabil_lancamentos(tipo, data_ref)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_contabil_fixos_ativo ON contabil_fixos(ativo, dia_vencimento)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_msg_priv_conversa ON mensagens_privadas(remetente_id, destinatario_id, id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_msg_priv_dest_lida ON mensagens_privadas(destinatario_id, lida, remetente_id)");

    @file_put_contents($schemaMarker, (string) time());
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
        'acesso_contabil'     => false,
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
        'acesso_contabil'     => false,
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
        'acesso_contabil'     => false,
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
        'acesso_contabil'     => false,
        'descricao'           => 'Usuário com notas, pastas, lembretes e salas ilimitados.',
    ],
    'tesoureiro' => [
        'nivel'               => 4,
        'nome'                => 'Tesoureiro',
        'icone'               => '💰',
        'max_notas'           => null,
        'max_pastas'          => null,
        'max_lembretes'       => null,
        'max_salas'           => null,
        'personalizar_perfil' => true,
        'painel_admin'        => false,
        'acesso_contabil'     => true,
        'descricao'           => 'Gerencia o módulo Contábil (gráficos, fluxo de caixa, cálculos e gastos fixos) com recursos ilimitados.',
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
        'acesso_contabil'     => true,
        'descricao'           => 'Acesso total e ilimitado ao sistema, contabilidade e a todos os cargos.',
    ],
]);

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

function registrar_evento_sala($salaId, $usuarioId, $texto) {
    global $pdo;
    $pdo->prepare("INSERT INTO sala_mensagens (sala_id, usuario_id, mensagem, tipo) VALUES (?, ?, ?, 'evento')")
        ->execute([(int) $salaId, (int) $usuarioId, $texto]);
}

// Permissões internas de cada sala (distribuídas pelo dono)
define('PERMISSOES_SALA', [
    'leitor' => [
        'nivel' => 1, 'nome' => 'Leitor', 'icone' => '👀',
        'desc'  => 'Apenas visualiza o gerenciamento, o quadro e os membros do projeto.',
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
        'desc'  => 'Gerencia o projeto, marcos, quadro e convida/remove membros comuns.',
    ],
    'dono' => [
        'nivel' => 5, 'nome' => 'Dono', 'icone' => '👑',
        'desc'  => 'Controle total do projeto, configurações, membros e permissões.',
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

    $pdo->prepare('DELETE FROM perfil_post_visualizacoes WHERE usuario_id = ? OR post_id IN (SELECT id FROM perfil_posts WHERE usuario_id = ?)')->execute([$tempId, $tempId]);
    $pdo->prepare('DELETE FROM perfil_post_likes WHERE usuario_id = ? OR post_id IN (SELECT id FROM perfil_posts WHERE usuario_id = ?)')->execute([$tempId, $tempId]);
    $pdo->prepare('DELETE FROM perfil_post_comentarios WHERE usuario_id = ? OR post_id IN (SELECT id FROM perfil_posts WHERE usuario_id = ?)')->execute([$tempId, $tempId]);
    $pdo->prepare('DELETE FROM perfil_posts WHERE usuario_id = ?')->execute([$tempId]);
    $pdo->prepare('DELETE FROM nota_visualizacoes WHERE usuario_id = ? OR nota_id IN (SELECT id FROM notas WHERE usuario_id = ?)')->execute([$tempId, $tempId]);
    $pdo->prepare('DELETE FROM nota_compartilhamentos WHERE usuario_id = ? OR nota_id IN (SELECT id FROM notas WHERE usuario_id = ?)')->execute([$tempId, $tempId]);
    $pdo->prepare('DELETE FROM sala_visualizacoes WHERE usuario_id = ?')->execute([$tempId]);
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
    $stmtTemp = $pdo->prepare("INSERT INTO usuarios (nome, email, senha, cargo, admin, cor) VALUES (?, ?, ?, 'usuario', 0, '#f59e0b') RETURNING id");
    $stmtTemp->execute(['Visitante Temporário', GS_TEMP_EMAIL, $senhaAleatoria]);
    $tempId = (int) $stmtTemp->fetchColumn();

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
    $uid = (int) $usuarioId;
    $agora = time();
    if (
        isset($_SESSION['presenca_uid'], $_SESSION['presenca_ts'])
        && (int) $_SESSION['presenca_uid'] === $uid
        && ($agora - (int) $_SESSION['presenca_ts']) < 25
    ) {
        return;
    }
    $pdo->prepare("UPDATE usuarios SET ultimo_acesso = " . PG_NOW_UTC . ", status_online = 1 WHERE id = ?")
        ->execute([$uid]);
    $_SESSION['presenca_uid'] = $uid;
    $_SESSION['presenca_ts']  = $agora;
}

function marcar_offline($usuarioId) {
    global $pdo;
    unset($_SESSION['presenca_uid'], $_SESSION['presenca_ts']);
    $pdo->prepare("UPDATE usuarios SET ultimo_acesso = " . PG_NOW_UTC . ", status_online = 0 WHERE id = ?")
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
    $s = $pdo->prepare("SELECT u.id, u.nome, u.email, u.bio, u.cor, u.foto, u.cargo, u.cargos, u.admin,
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

// ===== Funções de cargo e permissão (suporta múltiplos cargos por usuário) =====

function cargo_valido($cargo) {
    return isset(CARGOS[$cargo]) ? $cargo : 'usuario';
}

function normalizar_cargos($lista) {
    if (!is_array($lista)) {
        $lista = explode(',', (string) $lista);
    }
    $validos = [];
    foreach ($lista as $item) {
        $c = trim((string) $item);
        if ($c !== '' && isset(CARGOS[$c]) && !in_array($c, $validos, true)) {
            $validos[] = $c;
        }
    }
    if (!$validos) {
        $validos = ['usuario'];
    }
    usort($validos, function ($a, $b) {
        $d = CARGOS[$b]['nivel'] <=> CARGOS[$a]['nivel'];
        return $d !== 0 ? $d : strcmp($a, $b);
    });
    return [
        'lista'  => $validos,
        'cargo'  => $validos[0],
        'cargos' => implode(',', $validos),
        'admin'  => in_array('admin', $validos, true) ? 1 : 0,
    ];
}

function cargos_usuario($usuario) {
    $lista = [];
    if (!empty($usuario['cargos'])) {
        foreach (explode(',', (string) $usuario['cargos']) as $c) {
            $c = trim($c);
            if ($c !== '' && isset(CARGOS[$c]) && !in_array($c, $lista, true)) {
                $lista[] = $c;
            }
        }
    }
    if (!empty($usuario['cargo']) && isset(CARGOS[$usuario['cargo']]) && !in_array($usuario['cargo'], $lista, true)) {
        $lista[] = $usuario['cargo'];
    }
    if (!empty($usuario['admin']) && !in_array('admin', $lista, true)) {
        $lista[] = 'admin';
    }
    if (!$lista) {
        $lista = ['usuario'];
    }
    usort($lista, function ($a, $b) {
        $d = CARGOS[$b]['nivel'] <=> CARGOS[$a]['nivel'];
        return $d !== 0 ? $d : strcmp($a, $b);
    });
    return $lista;
}

function cargo_usuario($usuario) {
    $lista = cargos_usuario($usuario);
    return $lista[0];
}

function tem_cargo($usuario, $cargo) {
    return in_array($cargo, cargos_usuario($usuario), true);
}

function cargo_info($cargo) {
    if (is_array($cargo)) {
        return limites_usuario($cargo);
    }
    return CARGOS[cargo_valido($cargo)];
}

// Combina limites de todos os cargos do usuário (pega o maior limite / ilimitado)
function limites_usuario($usuario) {
    $lista = cargos_usuario($usuario);
    $principal = CARGOS[$lista[0]];
    $res = $principal;
    foreach ($lista as $c) {
        $ci = CARGOS[$c];
        if ($ci['nivel'] > $res['nivel']) $res['nivel'] = $ci['nivel'];
        foreach (['max_notas', 'max_pastas', 'max_lembretes', 'max_salas'] as $campo) {
            if ($res[$campo] === null || $ci[$campo] === null) {
                $res[$campo] = null;
            } else {
                $res[$campo] = max((int) $res[$campo], (int) $ci[$campo]);
            }
        }
        foreach (['personalizar_perfil', 'painel_admin', 'acesso_contabil'] as $perm) {
            if (!empty($ci[$perm])) $res[$perm] = true;
        }
    }
    return $res;
}

function nivel_usuario($usuario) {
    return limites_usuario($usuario)['nivel'];
}

function pode($usuario, $permissao) {
    foreach (cargos_usuario($usuario) as $c) {
        if (!empty(CARGOS[$c][$permissao])) return true;
    }
    return false;
}

// Um admin gerencia qualquer outro usuário; outros com painel_admin só gerenciam níveis abaixo do seu
function pode_gerenciar($ator, $alvo) {
    if ((int) $ator['id'] === (int) $alvo['id']) return false;
    if (tem_cargo($ator, 'admin')) return true;
    return pode($ator, 'painel_admin') && nivel_usuario($ator) > nivel_usuario($alvo);
}

// Cargos que o ator pode atribuir a outros usuários
function cargos_atribuiveis($ator) {
    $ehAdmin = tem_cargo($ator, 'admin');
    $nivelAtor = nivel_usuario($ator);
    $lista = [];
    foreach (CARGOS as $chave => $info) {
        if ($ehAdmin || $info['nivel'] < $nivelAtor) {
            $lista[$chave] = $info;
        }
    }
    return $lista;
}

function selo_cargo($cargo) {
    if (is_array($cargo)) {
        return selos_cargos($cargo);
    }
    $c = cargo_valido($cargo);
    $info = CARGOS[$c];
    return '<span class="selo cargo-' . e($c) . '">' . $info['icone'] . ' ' . e($info['nome']) . '</span>';
}

function selos_cargos($usuario) {
    $html = '';
    foreach (cargos_usuario($usuario) as $c) {
        $info = CARGOS[$c];
        $html .= '<span class="selo cargo-' . e($c) . '">' . $info['icone'] . ' ' . e($info['nome']) . '</span>';
    }
    return '<span class="selos-cargos">' . $html . '</span>';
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

// Datas no banco estão em UTC -> converte para horário local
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
