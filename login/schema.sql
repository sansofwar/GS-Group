-- Schema PostgreSQL do sistema GS Group
-- Execute em um banco criado previamente, ex.:
--   createdb gs_group
--   psql -d gs_group -f schema.sql

CREATE TABLE IF NOT EXISTS usuarios (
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
);

CREATE TABLE IF NOT EXISTS pastas (
    id         SERIAL PRIMARY KEY,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    nome       TEXT NOT NULL,
    pai_id     INTEGER REFERENCES pastas(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS notas (
    id            SERIAL PRIMARY KEY,
    usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    pasta_id      INTEGER REFERENCES pastas(id) ON DELETE SET NULL,
    titulo        TEXT NOT NULL DEFAULT '',
    conteudo      TEXT NOT NULL DEFAULT '',
    criado_em     TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    atualizado_em TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS nota_compartilhamentos (
    nota_id       INTEGER NOT NULL REFERENCES notas(id) ON DELETE CASCADE,
    usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    permissao     TEXT NOT NULL DEFAULT 'leitor',
    status        TEXT NOT NULL DEFAULT 'pendente',
    convidado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
    notificado    INTEGER NOT NULL DEFAULT 0,
    criado_em     TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    PRIMARY KEY (nota_id, usuario_id)
);

CREATE TABLE IF NOT EXISTS amizades (
    id         SERIAL PRIMARY KEY,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    amigo_id   INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    status     TEXT NOT NULL DEFAULT 'pendente',
    notificado INTEGER NOT NULL DEFAULT 0,
    criado_em  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    UNIQUE(usuario_id, amigo_id)
);

CREATE TABLE IF NOT EXISTS perfil_posts (
    id         SERIAL PRIMARY KEY,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    conteudo   TEXT NOT NULL,
    imagem     TEXT NOT NULL DEFAULT '',
    criado_em  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS perfil_post_likes (
    post_id    INTEGER NOT NULL REFERENCES perfil_posts(id) ON DELETE CASCADE,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    criado_em  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    PRIMARY KEY (post_id, usuario_id)
);

CREATE TABLE IF NOT EXISTS perfil_post_comentarios (
    id         SERIAL PRIMARY KEY,
    post_id    INTEGER NOT NULL REFERENCES perfil_posts(id) ON DELETE CASCADE,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    conteudo   TEXT NOT NULL,
    criado_em  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS lembretes (
    id          SERIAL PRIMARY KEY,
    usuario_id  INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    nota_id     INTEGER REFERENCES notas(id) ON DELETE SET NULL,
    titulo      TEXT NOT NULL,
    descricao   TEXT NOT NULL DEFAULT '',
    data_hora   TEXT NOT NULL,
    prioridade  TEXT NOT NULL DEFAULT 'normal',
    concluido   INTEGER NOT NULL DEFAULT 0,
    notificado  INTEGER NOT NULL DEFAULT 0,
    criado_em   TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS salas (
    id         SERIAL PRIMARY KEY,
    dono_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    nome       TEXT NOT NULL,
    descricao  TEXT NOT NULL DEFAULT '',
    cor        TEXT NOT NULL DEFAULT '#4f46e5',
    status     TEXT NOT NULL DEFAULT 'ativo',
    prioridade TEXT NOT NULL DEFAULT 'normal',
    prazo      TEXT NOT NULL DEFAULT '',
    orcamento  NUMERIC(12,2) NOT NULL DEFAULT 0,
    criado_em  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS projeto_marcos (
    id         SERIAL PRIMARY KEY,
    sala_id    INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    titulo     TEXT NOT NULL,
    descricao  TEXT NOT NULL DEFAULT '',
    prazo      TEXT NOT NULL DEFAULT '',
    concluido  INTEGER NOT NULL DEFAULT 0,
    criado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
    criado_em  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS projeto_configuracoes (
    id      SERIAL PRIMARY KEY,
    sala_id INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    chave   TEXT NOT NULL,
    valor   TEXT NOT NULL DEFAULT '',
    UNIQUE(sala_id, chave)
);

CREATE TABLE IF NOT EXISTS projeto_terminais (
    id         SERIAL PRIMARY KEY,
    sala_id    INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    nome       TEXT NOT NULL DEFAULT 'Terminal #1',
    cwd        TEXT NOT NULL DEFAULT '',
    porta      INTEGER DEFAULT NULL,
    pid        INTEGER DEFAULT NULL,
    criado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
    criado_em  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS projeto_terminal_logs (
    id          SERIAL PRIMARY KEY,
    terminal_id INTEGER NOT NULL REFERENCES projeto_terminais(id) ON DELETE CASCADE,
    sala_id     INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    usuario_id  INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
    comando     TEXT NOT NULL DEFAULT '',
    saida       TEXT NOT NULL DEFAULT '',
    codigo_exit INTEGER NOT NULL DEFAULT 0,
    cwd         TEXT NOT NULL DEFAULT '',
    criado_em   TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS projeto_servidores (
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
    atualizado_em     TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS projeto_servidor_logs (
    id         SERIAL PRIMARY KEY,
    sala_id    INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    usuario_id INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
    acao       TEXT NOT NULL DEFAULT '',
    comando    TEXT NOT NULL DEFAULT '',
    resposta   TEXT NOT NULL DEFAULT '',
    sucesso    INTEGER NOT NULL DEFAULT 1,
    criado_em  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS sala_membros (
    sala_id       INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    permissao     TEXT NOT NULL DEFAULT 'leitor',
    status        TEXT NOT NULL DEFAULT 'aceito',
    convidado_por INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
    notificado    INTEGER NOT NULL DEFAULT 0,
    adicionado_em TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    PRIMARY KEY (sala_id, usuario_id)
);

CREATE TABLE IF NOT EXISTS sala_quadro (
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
    criado_em           TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS tokens_login (
    id         SERIAL PRIMARY KEY,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    token_hash TEXT NOT NULL UNIQUE,
    expira_em  BIGINT NOT NULL
);

CREATE TABLE IF NOT EXISTS sala_mensagens (
    id         SERIAL PRIMARY KEY,
    sala_id    INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    mensagem   TEXT NOT NULL,
    tipo       TEXT NOT NULL DEFAULT 'chat',
    criado_em  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS sala_leitura (
    sala_id       INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    ultimo_id     INTEGER NOT NULL DEFAULT 0,
    atualizado_em TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    PRIMARY KEY (sala_id, usuario_id)
);

CREATE TABLE IF NOT EXISTS nota_visualizacoes (
    nota_id       INTEGER NOT NULL REFERENCES notas(id) ON DELETE CASCADE,
    usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    visualizacoes INTEGER NOT NULL DEFAULT 1,
    primeira_vez  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    ultimo_acesso TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    PRIMARY KEY (nota_id, usuario_id)
);

CREATE TABLE IF NOT EXISTS sala_visualizacoes (
    sala_id       INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    visualizacoes INTEGER NOT NULL DEFAULT 1,
    primeira_vez  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    ultimo_acesso TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    PRIMARY KEY (sala_id, usuario_id)
);

CREATE TABLE IF NOT EXISTS perfil_post_visualizacoes (
    post_id       INTEGER NOT NULL REFERENCES perfil_posts(id) ON DELETE CASCADE,
    usuario_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    visualizacoes INTEGER NOT NULL DEFAULT 1,
    primeira_vez  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    ultimo_acesso TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS'),
    PRIMARY KEY (post_id, usuario_id)
);

-- Módulo Contábil (Tesouraria)
CREATE TABLE IF NOT EXISTS contabil_fixos (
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
    criado_em          TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

CREATE TABLE IF NOT EXISTS contabil_lancamentos (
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
    criado_em  TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

-- Chat privado entre amigos
CREATE TABLE IF NOT EXISTS mensagens_privadas (
    id              SERIAL PRIMARY KEY,
    remetente_id    INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    destinatario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    mensagem        TEXT NOT NULL,
    lida            INTEGER NOT NULL DEFAULT 0,
    criado_em       TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
);

-- Índices de performance
CREATE INDEX IF NOT EXISTS idx_pastas_usuario ON pastas(usuario_id);
CREATE INDEX IF NOT EXISTS idx_notas_usuario_pasta ON notas(usuario_id, pasta_id);
CREATE INDEX IF NOT EXISTS idx_nota_comp_usuario_status ON nota_compartilhamentos(usuario_id, status);
CREATE INDEX IF NOT EXISTS idx_amizades_amigo_status ON amizades(amigo_id, status);
CREATE INDEX IF NOT EXISTS idx_amizades_usuario_status ON amizades(usuario_id, status);
CREATE INDEX IF NOT EXISTS idx_lembretes_usuario_status_dt ON lembretes(usuario_id, concluido, data_hora);
CREATE INDEX IF NOT EXISTS idx_salas_dono ON salas(dono_id);
CREATE INDEX IF NOT EXISTS idx_salas_status ON salas(status);
CREATE INDEX IF NOT EXISTS idx_projeto_marcos_sala ON projeto_marcos(sala_id, concluido);
CREATE INDEX IF NOT EXISTS idx_contabil_lanc_sala ON contabil_lancamentos(sala_id);
CREATE INDEX IF NOT EXISTS idx_contabil_fixos_sala ON contabil_fixos(sala_id);
CREATE INDEX IF NOT EXISTS idx_projeto_terminais_sala ON projeto_terminais(sala_id, id);
CREATE INDEX IF NOT EXISTS idx_projeto_term_logs_term ON projeto_terminal_logs(terminal_id, id);
CREATE INDEX IF NOT EXISTS idx_projeto_srv_logs_sala ON projeto_servidor_logs(sala_id, id DESC);
CREATE INDEX IF NOT EXISTS idx_sala_membros_usuario_status ON sala_membros(usuario_id, status);
CREATE INDEX IF NOT EXISTS idx_sala_quadro_sala_status ON sala_quadro(sala_id, status);
CREATE INDEX IF NOT EXISTS idx_sala_mensagens_sala_id ON sala_mensagens(sala_id, id);
CREATE INDEX IF NOT EXISTS idx_perfil_posts_usuario ON perfil_posts(usuario_id, id DESC);
CREATE INDEX IF NOT EXISTS idx_perfil_comentarios_post ON perfil_post_comentarios(post_id, id);
CREATE INDEX IF NOT EXISTS idx_contabil_lanc_data ON contabil_lancamentos(data_ref);
CREATE INDEX IF NOT EXISTS idx_contabil_lanc_tipo_data ON contabil_lancamentos(tipo, data_ref);
CREATE INDEX IF NOT EXISTS idx_contabil_fixos_ativo ON contabil_fixos(ativo, dia_vencimento);
CREATE INDEX IF NOT EXISTS idx_msg_priv_conversa ON mensagens_privadas(remetente_id, destinatario_id, id);
CREATE INDEX IF NOT EXISTS idx_msg_priv_dest_lida ON mensagens_privadas(destinatario_id, lida, remetente_id);
