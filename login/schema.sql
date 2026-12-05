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
    id        SERIAL PRIMARY KEY,
    dono_id   INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    nome      TEXT NOT NULL,
    descricao TEXT NOT NULL DEFAULT '',
    cor       TEXT NOT NULL DEFAULT '#4f46e5',
    criado_em TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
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
    id             SERIAL PRIMARY KEY,
    sala_id        INTEGER NOT NULL REFERENCES salas(id) ON DELETE CASCADE,
    autor_id       INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    responsavel_id INTEGER REFERENCES usuarios(id) ON DELETE SET NULL,
    titulo         TEXT NOT NULL,
    descricao      TEXT NOT NULL DEFAULT '',
    data_hora      TEXT NOT NULL DEFAULT '',
    prioridade     TEXT NOT NULL DEFAULT 'normal',
    status         TEXT NOT NULL DEFAULT 'fazer',
    criado_em      TEXT NOT NULL DEFAULT to_char(NOW() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')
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
