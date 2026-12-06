<?php
/**
 * Seeder CLI de usuários para o sistema GS Group (PostgreSQL).
 *
 * Uso:
 *   php login/seed_usuarios.php                # cria os usuários padrão (pula os que já existem)
 *   php login/seed_usuarios.php --atualizar    # atualiza senha, cargo, bio e cor se o e-mail já existir
 *   php login/seed_usuarios.php --qtd=10       # além dos padrão, cria 10 usuários extras de teste
 *   php login/seed_usuarios.php --help         # exibe ajuda
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Execute este script apenas via linha de comando (CLI).\n");
}

$args = array_slice($argv, 1);
$atualizar = false;
$qtdExtras = 0;

foreach ($args as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "Uso: php login/seed_usuarios.php [--atualizar] [--qtd=N]\n";
        echo "  --atualizar   Atualiza dados e senha dos usuários padrão caso já existam\n";
        echo "  --qtd=N       Cria N usuários extras de teste (cargo 'usuario', senha '123456')\n";
        exit(0);
    }
    if ($arg === '--atualizar' || $arg === '--reset') {
        $atualizar = true;
    } elseif (preg_match('/^--qtd=(\d+)$/', $arg, $m)) {
        $qtdExtras = (int) $m[1];
    } else {
        fwrite(STDERR, "Opção desconhecida: {$arg} (use --help para ver as opções)\n");
        exit(1);
    }
}

// Conecta ao PostgreSQL e garante que as tabelas existem
require __DIR__ . '/db.php';

$usuariosPadrao = [
    [
        'nome'  => 'Administrador',
        'email' => 'admin@gsgroup.local',
        'senha' => 'admin123',
        'cargo' => 'admin',
        'bio'   => 'Conta administradora padrão do GS Group.',
        'cor'   => '#4f46e5',
    ],
    [
        'nome'  => 'Moderador Teste',
        'email' => 'moderador@gsgroup.local',
        'senha' => '123456',
        'cargo' => 'moderador',
        'bio'   => 'Moderador de testes com recursos ilimitados.',
        'cor'   => '#0ea5e9',
    ],
    [
        'nome'  => 'Tesoureiro Teste',
        'email' => 'tesoureiro@gsgroup.local',
        'senha' => '123456',
        'cargo' => 'tesoureiro',
        'bio'   => 'Tesoureiro responsável pelo controle contábil e financeiro.',
        'cor'   => '#14b8a6',
    ],
    [
        'nome'  => 'Usuario VIP',
        'email' => 'vip@gsgroup.local',
        'senha' => '123456',
        'cargo' => 'vip',
        'bio'   => 'Conta VIP para testes de limites ampliados.',
        'cor'   => '#eab308',
    ],
    [
        'nome'  => 'Usuario Padrao',
        'email' => 'usuario@gsgroup.local',
        'senha' => '123456',
        'cargo' => 'usuario',
        'bio'   => 'Conta padrão para testes do sistema.',
        'cor'   => '#10b981',
    ],
    [
        'nome'  => 'Visitante Teste',
        'email' => 'visitante@gsgroup.local',
        'senha' => '123456',
        'cargo' => 'visitante',
        'bio'   => 'Conta visitante com limites básicos.',
        'cor'   => '#64748b',
    ],
];

$coresExtras = ['#4f46e5', '#0ea5e9', '#10b981', '#f59e0b', '#ec4899', '#8b5cf6', '#ef4444', '#14b8a6'];
for ($i = 1; $i <= $qtdExtras; $i++) {
    $usuariosPadrao[] = [
        'nome'  => "Usuario Teste {$i}",
        'email' => "teste{$i}@gsgroup.local",
        'senha' => '123456',
        'cargo' => 'usuario',
        'bio'   => "Usuário de teste #{$i} gerado pelo seeder.",
        'cor'   => $coresExtras[($i - 1) % count($coresExtras)],
    ];
}

$stmtBuscaEmail = $pdo->prepare('SELECT id FROM usuarios WHERE LOWER(email) = LOWER(?)');
$stmtBuscaNome  = $pdo->prepare('SELECT id FROM usuarios WHERE LOWER(nome) = LOWER(?)');
$stmtInsert     = $pdo->prepare(
    'INSERT INTO usuarios (nome, email, senha, bio, cor, admin, cargo)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
);
$stmtUpdate     = $pdo->prepare(
    'UPDATE usuarios
     SET nome = ?, senha = ?, bio = ?, cor = ?, admin = ?, cargo = ?
     WHERE id = ?'
);

$criados     = 0;
$atualizados = 0;
$ignorados   = 0;

$pdo->beginTransaction();
try {
    foreach ($usuariosPadrao as $u) {
        $cargo   = array_key_exists($u['cargo'], CARGOS) ? $u['cargo'] : 'usuario';
        $ehAdmin = $cargo === 'admin' ? 1 : 0;
        $hash    = password_hash($u['senha'], PASSWORD_DEFAULT);

        $stmtBuscaEmail->execute([$u['email']]);
        $idExistente = $stmtBuscaEmail->fetchColumn();

        if ($idExistente !== false) {
            if ($atualizar) {
                $stmtUpdate->execute([$u['nome'], $hash, $u['bio'], $u['cor'], $ehAdmin, $cargo, (int) $idExistente]);
                $atualizados++;
                echo "[ATUALIZADO] {$u['email']} (cargo: {$cargo}, senha: {$u['senha']})\n";
            } else {
                $ignorados++;
                echo "[PULADO]     {$u['email']} (já existe)\n";
            }
            continue;
        }

        $stmtBuscaNome->execute([$u['nome']]);
        if ($stmtBuscaNome->fetchColumn() !== false) {
            $ignorados++;
            echo "[PULADO]     {$u['email']} (nome '{$u['nome']}' já em uso)\n";
            continue;
        }

        $stmtInsert->execute([$u['nome'], $u['email'], $hash, $u['bio'], $u['cor'], $ehAdmin, $cargo]);
        $criados++;
        echo "[CRIADO]     {$u['email']} (cargo: {$cargo}, senha: {$u['senha']})\n";
    }

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Erro ao executar seeder: " . $e->getMessage() . "\n");
    exit(1);
}

echo "\nSeeder concluído: {$criados} criado(s), {$atualizados} atualizado(s), {$ignorados} pulado(s).\n";
