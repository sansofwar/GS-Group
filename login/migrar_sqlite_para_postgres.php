<?php
/**
 * Script CLI para migrar os dados existentes de login/banco.sqlite para o PostgreSQL.
 *
 * Uso:
 *   php login/migrar_sqlite_para_postgres.php [caminho_do_banco.sqlite]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Execute este script apenas via linha de comando (CLI).\n");
}

$caminhoSqlite = $argv[1] ?? (__DIR__ . '/banco.sqlite');
if (!is_file($caminhoSqlite)) {
    fwrite(STDERR, "Arquivo SQLite não encontrado: {$caminhoSqlite}\n");
    exit(1);
}

// Conecta ao PostgreSQL e garante que todas as tabelas existem
require __DIR__ . '/db.php';

try {
    $sqlite = new PDO('sqlite:' . $caminhoSqlite);
    $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $sqlite->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    fwrite(STDERR, "Erro ao abrir SQLite: " . $e->getMessage() . "\n");
    exit(1);
}

// Ordem respeitando chaves estrangeiras
$tabelas = [
    ['nome' => 'usuarios',               'serial' => true],
    ['nome' => 'pastas',                 'serial' => true],
    ['nome' => 'notas',                  'serial' => true],
    ['nome' => 'nota_compartilhamentos', 'serial' => false],
    ['nome' => 'amizades',               'serial' => true],
    ['nome' => 'perfil_posts',           'serial' => true],
    ['nome' => 'perfil_post_likes',      'serial' => false],
    ['nome' => 'perfil_post_comentarios','serial' => true],
    ['nome' => 'lembretes',              'serial' => true],
    ['nome' => 'salas',                  'serial' => true],
    ['nome' => 'sala_membros',           'serial' => false],
    ['nome' => 'sala_quadro',            'serial' => true],
    ['nome' => 'tokens_login',           'serial' => true],
    ['nome' => 'sala_mensagens',         'serial' => true],
    ['nome' => 'sala_leitura',           'serial' => false],
];

$tabelasSqlite = $sqlite->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);

$pdo->beginTransaction();
try {
    foreach ($tabelas as $info) {
        $tabela = $info['nome'];
        if (!in_array($tabela, $tabelasSqlite, true)) {
            echo "- {$tabela}: não existe no SQLite (pulando)\n";
            continue;
        }

        $linhas = $sqlite->query("SELECT * FROM {$tabela}")->fetchAll();
        if (!$linhas) {
            echo "- {$tabela}: 0 registros\n";
            continue;
        }

        // Pastas têm autorreferência (pai_id): insere com pai_id = NULL e restaura depois para suportar qualquer profundidade
        $paisPastas = [];
        if ($tabela === 'pastas') {
            foreach ($linhas as &$linhaPasta) {
                if (!empty($linhaPasta['pai_id'])) {
                    $paisPastas[(int) $linhaPasta['id']] = (int) $linhaPasta['pai_id'];
                    $linhaPasta['pai_id'] = null;
                }
            }
            unset($linhaPasta);
        }

        $colunas = array_keys($linhas[0]);
        $colSql  = implode(', ', $colunas);
        $phSql   = implode(', ', array_fill(0, count($colunas), '?'));
        $stmt    = $pdo->prepare("INSERT INTO {$tabela} ({$colSql}) VALUES ({$phSql}) ON CONFLICT DO NOTHING");

        $inseridos = 0;
        foreach ($linhas as $linha) {
            $stmt->execute(array_values($linha));
            $inseridos += $stmt->rowCount();
        }

        if ($paisPastas) {
            $stmtPai = $pdo->prepare("UPDATE pastas SET pai_id = ? WHERE id = ?");
            foreach ($paisPastas as $idPasta => $paiId) {
                $stmtPai->execute([$paiId, $idPasta]);
            }
        }

        if ($info['serial']) {
            $pdo->exec("SELECT setval(pg_get_serial_sequence('{$tabela}', 'id'), COALESCE((SELECT MAX(id) FROM {$tabela}), 1), (SELECT COUNT(*) > 0 FROM {$tabela}))");
        }

        echo "- {$tabela}: {$inseridos} registro(s) migrado(s) de " . count($linhas) . "\n";
    }

    $pdo->commit();
    echo "\nMigração concluída com sucesso!\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Erro durante a migração: " . $e->getMessage() . "\n");
    exit(1);
}
