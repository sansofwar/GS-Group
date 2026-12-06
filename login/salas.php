<?php
require 'db.php';
$usuario = exigir_login();
$pagina  = 'salas';
$uid     = (int) $usuario['id'];
$cargo   = cargo_usuario($usuario);
$info    = limites_usuario($usuario);
$erro    = $_SESSION['sala_erro'] ?? '';
$sucesso = $_SESSION['sala_ok'] ?? '';
unset($_SESSION['sala_erro'], $_SESSION['sala_ok']);

function voltar_sala($salaId = 0, $msg = '', $ehErro = false, $aba = '') {
    if ($msg !== '') $_SESSION[$ehErro ? 'sala_erro' : 'sala_ok'] = $msg;
    $p = array_filter(['sala' => $salaId, 'aba' => $aba]);
    header('Location: salas.php' . ($p ? '?' . http_build_query($p) : ''));
    exit;
}

function buscar_sala($id) {
    global $pdo;
    $s = $pdo->prepare('SELECT * FROM salas WHERE id = ?');
    $s->execute([(int) $id]);
    return $s->fetch() ?: null;
}

function papel_na_sala($sala, $uid) {
    global $pdo;
    if (!$sala) return null;
    if ((int) $sala['dono_id'] === (int) $uid) return 'dono';
    $s = $pdo->prepare("SELECT permissao FROM sala_membros WHERE sala_id = ? AND usuario_id = ? AND status = 'aceito'");
    $s->execute([(int) $sala['id'], (int) $uid]);
    $p = $s->fetchColumn();
    return ($p && isset(PERMISSOES_SALA[$p]) && $p !== 'dono') ? $p : null;
}

function nivel_papel($papel) {
    return isset(PERMISSOES_SALA[$papel]) ? PERMISSOES_SALA[$papel]['nivel'] : 0;
}

function selo_papel($papel) {
    $p = isset(PERMISSOES_SALA[$papel]) ? $papel : 'leitor';
    $i = PERMISSOES_SALA[$p];
    return '<span class="selo papel-' . e($p) . '">' . $i['icone'] . ' ' . e($i['nome']) . '</span>';
}

function perms_atribuiveis_sala($meuPapel) {
    $niv = nivel_papel($meuPapel);
    $res = [];
    foreach (PERMISSOES_SALA as $k => $v) {
        if ($k === 'dono') continue;
        if ($meuPapel === 'dono' || $v['nivel'] < $niv) {
            $res[$k] = $v;
        }
    }
    return $res;
}

function pode_editar_card($papel, $card, $uid) {
    $n = nivel_papel($papel);
    if ($n >= 3) return true;
    return $n === 2 && ((int) $card['autor_id'] === $uid || (int) $card['responsavel_id'] === $uid);
}

function pode_excluir_card($papel, $card, $uid) {
    $n = nivel_papel($papel);
    if ($n >= 3) return true;
    return $n === 2 && (int) $card['autor_id'] === $uid;
}

// Pode inspecionar e aprovar uma tarefa concluída: dono da task, dono da sala, gerente (nv. 4) ou papel de nível superior ao autor/responsável
function pode_inspecionar_card($papel, $card, $uid, $papeisPorUid = []) {
    if ((int) $card['autor_id'] === (int) $uid) return true;
    $meuNiv = nivel_papel($papel);
    if ($papel === 'dono' || $meuNiv >= 4) return true;
    if ($meuNiv >= 3) {
        $papelAutor = $papeisPorUid[(int) $card['autor_id']] ?? 'colaborador';
        $papelResp  = !empty($card['responsavel_id']) ? ($papeisPorUid[(int) $card['responsavel_id']] ?? 'colaborador') : 'colaborador';
        $nivBase = max(nivel_papel($papelAutor), nivel_papel($papelResp));
        return $meuNiv > $nivBase;
    }
    return false;
}

// ===== Processamento de ações =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao   = $_POST['acao'] ?? '';
    $salaId = (int) ($_POST['sala_id'] ?? 0);

    if (!csrf_ok()) {
        voltar_sala($salaId, 'Sessão expirada. Tente novamente.', true);
    }

    if ($acao === 'criar_sala') {
        $s = $pdo->prepare('SELECT COUNT(*) FROM salas WHERE dono_id = ?');
        $s->execute([$uid]);
        $qtdMinhas = (int) $s->fetchColumn();
        if ($info['max_salas'] !== null && $qtdMinhas >= $info['max_salas']) {
            $msg = $info['max_salas'] === 0
                ? "Seu cargo ({$info['nome']}) não permite criar salas, mas você pode entrar em salas onde for convidado."
                : "Limite de {$info['max_salas']} sala(s) atingido para o cargo {$info['nome']}.";
            voltar_sala(0, $msg, true);
        }
        $nome = trim($_POST['nome'] ?? '');
        $desc = trim($_POST['descricao'] ?? '');
        $cor  = cor_valida($_POST['cor'] ?? '#4f46e5');
        if ($nome === '') voltar_sala(0, 'Informe um nome para a sala.', true);

        $stmtSala = $pdo->prepare('INSERT INTO salas (dono_id, nome, descricao, cor) VALUES (?, ?, ?, ?) RETURNING id');
        $stmtSala->execute([$uid, mb_substr($nome, 0, 80), mb_substr($desc, 0, 240), $cor]);
        voltar_sala((int) $stmtSala->fetchColumn(), "Sala \"$nome\" criada!");
    }

    $sala = buscar_sala($salaId);
    $meuPapel = papel_na_sala($sala, $uid);
    if (!$sala || !$meuPapel) {
        voltar_sala(0, 'Acesso negado: você não faz parte desta sala.', true);
    }
    $meuNivel = nivel_papel($meuPapel);
    $atrib    = perms_atribuiveis_sala($meuPapel);

    switch ($acao) {
        case 'excluir_sala':
            if ($meuPapel !== 'dono') voltar_sala($salaId, 'Apenas o dono pode excluir a sala.', true);
            $pdo->prepare('DELETE FROM sala_mensagens WHERE sala_id = ?')->execute([$salaId]);
            $pdo->prepare('DELETE FROM sala_leitura WHERE sala_id = ?')->execute([$salaId]);
            $pdo->prepare('DELETE FROM sala_quadro WHERE sala_id = ?')->execute([$salaId]);
            $pdo->prepare('DELETE FROM sala_membros WHERE sala_id = ?')->execute([$salaId]);
            $pdo->prepare('DELETE FROM salas WHERE id = ?')->execute([$salaId]);
            voltar_sala(0, 'Sala excluída.');

        case 'sair_sala':
            if ($meuPapel === 'dono') voltar_sala($salaId, 'O dono não pode sair da própria sala (exclua-a se desejar).', true);
            $pdo->prepare('DELETE FROM sala_membros WHERE sala_id = ? AND usuario_id = ?')->execute([$salaId, $uid]);
            voltar_sala(0, 'Você saiu da sala.');

        case 'convidar':
            if ($meuNivel < 4) voltar_sala($salaId, 'Você não tem permissão para convidar membros.', true, 'membros');
            $alvoTxt = trim($_POST['alvo'] ?? '');
            $perm    = $_POST['permissao'] ?? 'colaborador';
            if (!isset($atrib[$perm])) voltar_sala($salaId, 'Você não pode atribuir esta permissão.', true, 'membros');

            $s = $pdo->prepare('SELECT id, nome FROM usuarios WHERE LOWER(email) = LOWER(?) OR LOWER(nome) = LOWER(?) LIMIT 1');
            $s->execute([$alvoTxt, $alvoTxt]);
            $conv = $s->fetch();
            if (!$conv) voltar_sala($salaId, "Usuário \"$alvoTxt\" não encontrado.", true, 'membros');
            if ((int) $conv['id'] === (int) $sala['dono_id']) voltar_sala($salaId, 'Este usuário já é o dono da sala.', true, 'membros');

            $ja = $pdo->prepare('SELECT status FROM sala_membros WHERE sala_id = ? AND usuario_id = ?');
            $ja->execute([$salaId, $conv['id']]);
            $stAtual = $ja->fetchColumn();

            if ($stAtual === 'aceito') {
                $pdo->prepare('UPDATE sala_membros SET permissao = ? WHERE sala_id = ? AND usuario_id = ?')
                    ->execute([$perm, $salaId, $conv['id']]);
                voltar_sala($salaId, "Permissão de {$conv['nome']} atualizada para " . PERMISSOES_SALA[$perm]['nome'] . '!', false, 'membros');
            } else {
                $pdo->prepare("INSERT INTO sala_membros (sala_id, usuario_id, permissao, status, convidado_por, notificado)
                               VALUES (?, ?, ?, 'pendente', ?, 0)
                               ON CONFLICT(sala_id, usuario_id) DO UPDATE SET permissao = excluded.permissao, status = 'pendente', convidado_por = excluded.convidado_por, notificado = 0")
                    ->execute([$salaId, $conv['id'], $perm, $uid]);
                voltar_sala($salaId, "Convite enviado para {$conv['nome']} (" . PERMISSOES_SALA[$perm]['nome'] . '). Aguardando aceitação.', false, 'membros');
            }

        case 'alterar_perm':
            if ($meuNivel < 4) voltar_sala($salaId, 'Sem permissão para alterar cargos na sala.', true, 'membros');
            $alvoId = (int) ($_POST['usuario_id'] ?? 0);
            $perm   = $_POST['permissao'] ?? '';
            $papelAlvo = papel_na_sala($sala, $alvoId);
            if (!$papelAlvo || $papelAlvo === 'dono') voltar_sala($salaId, 'Membro inválido.', true, 'membros');
            if ($meuPapel !== 'dono' && nivel_papel($papelAlvo) >= $meuNivel) {
                voltar_sala($salaId, 'Você só pode alterar membros de nível abaixo do seu.', true, 'membros');
            }
            if (!isset($atrib[$perm])) voltar_sala($salaId, 'Você não pode atribuir esta permissão.', true, 'membros');

            $pdo->prepare('UPDATE sala_membros SET permissao = ? WHERE sala_id = ? AND usuario_id = ?')
                ->execute([$perm, $salaId, $alvoId]);
            voltar_sala($salaId, 'Permissão atualizada!', false, 'membros');

        case 'remover_membro':
            if ($meuNivel < 4) voltar_sala($salaId, 'Sem permissão para remover membros.', true, 'membros');
            $alvoId = (int) ($_POST['usuario_id'] ?? 0);
            if ($alvoId === (int) $sala['dono_id']) voltar_sala($salaId, 'Não é possível remover o dono da sala.', true, 'membros');
            $sAlvo = $pdo->prepare('SELECT permissao, status FROM sala_membros WHERE sala_id = ? AND usuario_id = ?');
            $sAlvo->execute([$salaId, $alvoId]);
            $mAlvo = $sAlvo->fetch();
            if (!$mAlvo) voltar_sala($salaId, 'Membro ou convite não encontrado.', true, 'membros');
            if ($meuPapel !== 'dono' && $mAlvo['status'] === 'aceito' && nivel_papel($mAlvo['permissao']) >= $meuNivel) {
                voltar_sala($salaId, 'Você só pode remover membros de nível abaixo do seu.', true, 'membros');
            }
            $pdo->prepare('DELETE FROM sala_membros WHERE sala_id = ? AND usuario_id = ?')->execute([$salaId, $alvoId]);
            voltar_sala($salaId, $mAlvo['status'] === 'pendente' ? 'Convite cancelado.' : 'Membro removido da sala.', false, 'membros');

        case 'salvar_item':
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $titulo = trim($_POST['titulo'] ?? '');
            $desc   = trim($_POST['descricao'] ?? '');
            $prio   = in_array($_POST['prioridade'] ?? '', ['baixa', 'normal', 'alta'], true) ? $_POST['prioridade'] : 'normal';
            $status = in_array($_POST['status'] ?? '', ['fazer', 'andamento', 'concluido'], true) ? $_POST['status'] : 'fazer';
            $respId = (int) ($_POST['responsavel_id'] ?? 0);
            $respVal = ($respId && papel_na_sala($sala, $respId)) ? $respId : null;
            $notaReq = (int) ($_POST['nota_id'] ?? 0);
            $notaVal = null;
            if ($notaReq > 0) {
                $sN = $pdo->prepare("SELECT n.id FROM notas n
                                     LEFT JOIN nota_compartilhamentos nc ON nc.nota_id = n.id AND nc.usuario_id = ? AND nc.status = 'aceito'
                                     WHERE n.id = ? AND (n.usuario_id = ? OR nc.usuario_id IS NOT NULL)");
                $sN->execute([$uid, $notaReq, $uid]);
                if ($sN->fetchColumn()) $notaVal = $notaReq;
            }
            $dtRaw  = trim($_POST['data_hora'] ?? '');
            $dtFmt  = '';
            if ($dtRaw !== '') {
                $dt = DateTime::createFromFormat('Y-m-d\TH:i', $dtRaw);
                if ($dt) $dtFmt = $dt->format('Y-m-d H:i');
            }

            if ($titulo === '') voltar_sala($salaId, 'Informe um título para o lembrete do quadro.', true);

            if ($itemId) {
                $s = $pdo->prepare('SELECT * FROM sala_quadro WHERE id = ? AND sala_id = ?');
                $s->execute([$itemId, $salaId]);
                $card = $s->fetch();
                if (!$card || !pode_editar_card($meuPapel, $card, $uid)) {
                    voltar_sala($salaId, 'Você não tem permissão para editar este lembrete.', true);
                }
                if ($notaReq > 0 && $notaVal === null && (int) ($card['nota_id'] ?? 0) === $notaReq) {
                    $notaVal = $notaReq;
                }
                $pdo->prepare('UPDATE sala_quadro SET titulo = ?, descricao = ?, data_hora = ?, prioridade = ?, status = ?, responsavel_id = ?, nota_id = ? WHERE id = ?')
                    ->execute([mb_substr($titulo, 0, 120), mb_substr($desc, 0, 500), $dtFmt, $prio, $status, $respVal, $notaVal, $itemId]);
                registrar_evento_sala($salaId, $uid, "editou o lembrete \"$titulo\"");
                voltar_sala($salaId, 'Lembrete do quadro atualizado!');
            } else {
                if ($meuNivel < 2) voltar_sala($salaId, 'Leitores não podem criar lembretes no quadro.', true);
                $pdo->prepare('INSERT INTO sala_quadro (sala_id, autor_id, responsavel_id, nota_id, titulo, descricao, data_hora, prioridade, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$salaId, $uid, $respVal, $notaVal, mb_substr($titulo, 0, 120), mb_substr($desc, 0, 500), $dtFmt, $prio, $status]);
                registrar_evento_sala($salaId, $uid, "adicionou \"$titulo\" ao quadro");
                voltar_sala($salaId, 'Lembrete adicionado ao quadro!');
            }

        case 'mover_item':
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $status = in_array($_POST['status'] ?? '', ['fazer', 'andamento', 'concluido'], true) ? $_POST['status'] : '';
            $s = $pdo->prepare('SELECT * FROM sala_quadro WHERE id = ? AND sala_id = ?');
            $s->execute([$itemId, $salaId]);
            $card = $s->fetch();
            if (!$card || !$status || !pode_editar_card($meuPapel, $card, $uid)) {
                voltar_sala($salaId, 'Sem permissão para mover este lembrete.', true);
            }
            $pdo->prepare('UPDATE sala_quadro SET status = ? WHERE id = ?')->execute([$status, $itemId]);
            $nomesSt = ['fazer' => 'A fazer', 'andamento' => 'Em andamento', 'concluido' => 'Concluído'];
            registrar_evento_sala($salaId, $uid, "moveu \"{$card['titulo']}\" para {$nomesSt[$status]}");
            voltar_sala($salaId);

        case 'excluir_item':
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $s = $pdo->prepare('SELECT * FROM sala_quadro WHERE id = ? AND sala_id = ?');
            $s->execute([$itemId, $salaId]);
            $card = $s->fetch();
            if (!$card || !pode_excluir_card($meuPapel, $card, $uid)) {
                voltar_sala($salaId, 'Sem permissão para excluir este lembrete.', true);
            }
            $pdo->prepare('DELETE FROM sala_quadro WHERE id = ?')->execute([$itemId]);
            voltar_sala($salaId, 'Lembrete removido do quadro.');

        case 'inspecionar_item':
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $obs    = trim($_POST['observacao'] ?? '');
            $s = $pdo->prepare('SELECT * FROM sala_quadro WHERE id = ? AND sala_id = ?');
            $s->execute([$itemId, $salaId]);
            $card = $s->fetch();
            if (!$card || $card['status'] !== 'concluido') {
                voltar_sala($salaId, 'Apenas atividades na coluna Concluído podem ser inspecionadas.', true);
            }
            $papeisSalaPost = [(int) $sala['dono_id'] => 'dono'];
            $sP = $pdo->prepare("SELECT usuario_id, permissao FROM sala_membros WHERE sala_id = ? AND status = 'aceito'");
            $sP->execute([$salaId]);
            foreach ($sP->fetchAll() as $rp) {
                $papeisSalaPost[(int) $rp['usuario_id']] = $rp['permissao'];
            }
            if (!pode_inspecionar_card($meuPapel, $card, $uid, $papeisSalaPost)) {
                voltar_sala($salaId, 'Apenas alguém de nível superior ou o dono da atividade pode inspecionar e aprovar.', true);
            }
            $pdo->prepare("UPDATE sala_quadro
                           SET status = 'arquivado', inspecionado_por = ?, inspecionado_em = " . PG_NOW_UTC . ", observacao_inspecao = ?
                           WHERE id = ?")
                ->execute([$uid, mb_substr($obs, 0, 240), $itemId]);
            registrar_evento_sala($salaId, $uid, "inspecionou e aprovou \"{$card['titulo']}\" (enviada ao Histórico de Progresso)");
            voltar_sala($salaId, "Atividade \"{$card['titulo']}\" aprovada e movida para o Histórico de Progresso!");

        case 'reabrir_item':
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $s = $pdo->prepare('SELECT * FROM sala_quadro WHERE id = ? AND sala_id = ?');
            $s->execute([$itemId, $salaId]);
            $card = $s->fetch();
            if (!$card || $card['status'] !== 'arquivado' || !pode_editar_card($meuPapel, $card, $uid)) {
                voltar_sala($salaId, 'Sem permissão para reabrir esta atividade.', true, 'historico');
            }
            $pdo->prepare("UPDATE sala_quadro SET status = 'andamento', inspecionado_por = NULL, inspecionado_em = '', observacao_inspecao = '' WHERE id = ?")
                ->execute([$itemId]);
            registrar_evento_sala($salaId, $uid, "reabriu \"{$card['titulo']}\" do histórico para o quadro");
            voltar_sala($salaId, "Atividade \"{$card['titulo']}\" reaberta no quadro!", false, 'quadro');
    }
}

// ===== Listagem de salas do usuário (próprias e convidadas) =====
$s = $pdo->prepare("SELECT s.*, 'dono' AS meu_papel,
                    (SELECT COUNT(*) FROM sala_membros m WHERE m.sala_id = s.id AND m.status = 'aceito') + 1 AS qtd_membros,
                    (SELECT COUNT(*) FROM sala_quadro q WHERE q.sala_id = s.id AND q.status NOT IN ('concluido', 'arquivado')) AS qtd_abertos
                    FROM salas s WHERE s.dono_id = ? ORDER BY LOWER(s.nome), s.nome");
$s->execute([$uid]);
$minhasSalas = $s->fetchAll();

$s = $pdo->prepare("SELECT s.*, m.permissao AS meu_papel, d.nome AS dono_nome,
                    (SELECT COUNT(*) FROM sala_membros m2 WHERE m2.sala_id = s.id AND m2.status = 'aceito') + 1 AS qtd_membros,
                    (SELECT COUNT(*) FROM sala_quadro q WHERE q.sala_id = s.id AND q.status NOT IN ('concluido', 'arquivado')) AS qtd_abertos
                    FROM salas s
                    JOIN sala_membros m ON m.sala_id = s.id AND m.usuario_id = ? AND m.status = 'aceito'
                    JOIN usuarios d ON d.id = s.dono_id
                    ORDER BY LOWER(s.nome), s.nome");
$s->execute([$uid]);
$salasConvidadas = $s->fetchAll();

// Sala selecionada
$salaAtual = null;
$meuPapel  = null;
$aba       = in_array($_GET['aba'] ?? '', ['quadro', 'historico', 'chat', 'membros'], true) ? $_GET['aba'] : 'quadro';
$criandoSala = isset($_GET['nova']);

if (isset($_GET['sala'])) {
    $cand = buscar_sala($_GET['sala']);
    $p    = papel_na_sala($cand, $uid);
    if ($cand && $p) {
        $salaAtual = $cand;
        $meuPapel  = $p;
    } else {
        $erro = 'Acesso negado: você não foi convidado para esta sala.';
    }
} elseif (!$criandoSala && ($minhasSalas || $salasConvidadas)) {
    $primeira  = $minhasSalas[0] ?? $salasConvidadas[0];
    $salaAtual = $primeira;
    $meuPapel  = $primeira['meu_papel'];
}

$membros = [];
$convitesPendentes = [];
$visualizacoesSala = [];
$colunas = ['fazer' => [], 'andamento' => [], 'concluido' => []];
$historicoProgresso = [];
$papeisPorUid = [];
$notasVinculaveis = [];
$editItem = null;

if ($salaAtual) {
    $sid = (int) $salaAtual['id'];

    // Registra visualização da sala pelo usuário atual
    $pdo->prepare("INSERT INTO sala_visualizacoes (sala_id, usuario_id, visualizacoes, primeira_vez, ultimo_acesso)
                   VALUES (?, ?, 1, " . PG_NOW_UTC . ", " . PG_NOW_UTC . ")
                   ON CONFLICT (sala_id, usuario_id) DO UPDATE SET
                       visualizacoes = sala_visualizacoes.visualizacoes + 1,
                       ultimo_acesso = EXCLUDED.ultimo_acesso")
        ->execute([$sid, $uid]);

    $limiteSalaOnline = gmdate('Y-m-d H:i:s', time() - 60);
    $sVis = $pdo->prepare("SELECT v.usuario_id, v.visualizacoes, v.primeira_vez, v.ultimo_acesso,
                                  u.nome, u.cor, u.foto, u.ultimo_acesso AS user_ultimo_acesso, u.status_online
                           FROM sala_visualizacoes v
                           JOIN usuarios u ON u.id = v.usuario_id
                           WHERE v.sala_id = ? AND u.status_online = 1 AND v.ultimo_acesso >= ?
                           ORDER BY LOWER(u.nome), u.nome");
    $sVis->execute([$sid, $limiteSalaOnline]);
    $visualizacoesSala = $sVis->fetchAll();

    // Dono + membros aceitos
    $s = $pdo->prepare("SELECT u.id, u.nome, u.email, u.cor, u.foto, 'dono' AS permissao FROM usuarios u WHERE u.id = ?");
    $s->execute([$salaAtual['dono_id']]);
    if ($d = $s->fetch()) $membros[] = $d;

    $s = $pdo->prepare("SELECT u.id, u.nome, u.email, u.cor, u.foto, m.permissao, m.status
                        FROM sala_membros m JOIN usuarios u ON u.id = m.usuario_id
                        WHERE m.sala_id = ? ORDER BY LOWER(u.nome), u.nome");
    $s->execute([$sid]);
    foreach ($s->fetchAll() as $m) {
        if (($m['status'] ?? 'aceito') === 'pendente') $convitesPendentes[] = $m;
        else $membros[] = $m;
    }
    foreach ($membros as $mb) {
        $papeisPorUid[(int) $mb['id']] = $mb['permissao'];
    }

    // Notas acessíveis pelo usuário para vincular a atividades da sala
    $sNV = $pdo->prepare("SELECT n.id, n.titulo, (n.usuario_id = ?) AS minha
                          FROM notas n
                          LEFT JOIN nota_compartilhamentos nc ON nc.nota_id = n.id AND nc.usuario_id = ? AND nc.status = 'aceito'
                          WHERE n.usuario_id = ? OR nc.usuario_id IS NOT NULL
                          ORDER BY minha DESC, LOWER(n.titulo), n.titulo");
    $sNV->execute([$uid, $uid, $uid]);
    $notasVinculaveis = $sNV->fetchAll();

    // Cards do quadro (ativos + histórico de progresso aprovado)
    $s = $pdo->prepare("SELECT q.*,
                        a.nome AS autor_nome, a.cor AS autor_cor, a.foto AS autor_foto,
                        r.nome AS resp_nome,  r.cor AS resp_cor,  r.foto AS resp_foto,
                        i.nome AS insp_nome,  i.cor AS insp_cor,  i.foto AS insp_foto,
                        n.titulo AS nota_titulo
                        FROM sala_quadro q
                        JOIN usuarios a ON a.id = q.autor_id
                        LEFT JOIN usuarios r ON r.id = q.responsavel_id
                        LEFT JOIN usuarios i ON i.id = q.inspecionado_por
                        LEFT JOIN notas n ON n.id = q.nota_id
                        WHERE q.sala_id = ?
                        ORDER BY CASE q.prioridade WHEN 'alta' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END, q.id DESC");
    $s->execute([$sid]);
    foreach ($s->fetchAll() as $c) {
        if ($c['status'] === 'arquivado') {
            $historicoProgresso[] = $c;
            continue;
        }
        $st = isset($colunas[$c['status']]) ? $c['status'] : 'fazer';
        $colunas[$st][] = $c;
        if (isset($_GET['editar_item']) && (int) $_GET['editar_item'] === (int) $c['id'] && pode_editar_card($meuPapel, $c, $uid)) {
            $editItem = $c;
        }
    }
    usort($historicoProgresso, function ($a, $b) {
        return strcmp((string) $b['inspecionado_em'], (string) $a['inspecionado_em']) ?: ((int) $b['id'] <=> (int) $a['id']);
    });
}

$meuNivel   = $meuPapel ? nivel_papel($meuPapel) : 0;
$atrib      = $meuPapel ? perms_atribuiveis_sala($meuPapel) : [];
$agora      = date('Y-m-d H:i');
$coresSala  = ['#4f46e5', '#06b6d4', '#10b981', '#f59e0b', '#ef4444', '#ec4899', '#8b5cf6'];
$prioLabels = ['baixa' => '⚪ Baixa', 'normal' => '🔵 Normal', 'alta' => '🔴 Alta'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $salaAtual ? e($salaAtual['nome']) . ' · ' : '' ?>Salas · GS Group</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
    <script src="theme.js"></script>
</head>
<body class="app tela-cheia">
    <?php include 'nav.php'; ?>

    <main class="notas-layout">
        <!-- ===== Barra lateral: Salas ===== -->
        <aside class="lateral">
            <div class="lateral-topo">
                <span class="lateral-titulo">Salas de trabalho</span>
                <a class="mini-link" href="salas.php?nova=1" title="Criar nova sala">＋🏢 Nova</a>
            </div>

            <nav class="arvore-wrap">
                <?php if ($minhasSalas): ?>
                    <p class="salas-grupo-titulo">Minhas salas</p>
                    <ul class="arvore">
                        <?php foreach ($minhasSalas as $ms):
                            $ativo = $salaAtual && (int) $salaAtual['id'] === (int) $ms['id'];
                        ?>
                            <li class="arvore-nota<?= $ativo ? ' ativo' : '' ?>">
                                <a href="salas.php?sala=<?= (int) $ms['id'] ?>">
                                    <span class="sala-dot" style="background: <?= e(cor_valida($ms['cor'])) ?>"></span>
                                    <span><?= e($ms['nome']) ?></span>
                                    <?php if ($ms['qtd_abertos'] > 0): ?><span class="qtd"><?= (int) $ms['qtd_abertos'] ?></span><?php endif; ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <?php if ($salasConvidadas): ?>
                    <p class="salas-grupo-titulo" style="margin-top: 14px">Convidado em</p>
                    <ul class="arvore">
                        <?php foreach ($salasConvidadas as $sc):
                            $ativo = $salaAtual && (int) $salaAtual['id'] === (int) $sc['id'];
                        ?>
                            <li class="arvore-nota<?= $ativo ? ' ativo' : '' ?>">
                                <a href="salas.php?sala=<?= (int) $sc['id'] ?>">
                                    <span class="sala-dot" style="background: <?= e(cor_valida($sc['cor'])) ?>"></span>
                                    <span><?= e($sc['nome']) ?></span>
                                    <span class="qtd"><?= PERMISSOES_SALA[$sc['meu_papel']]['icone'] ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <?php if (!$minhasSalas && !$salasConvidadas): ?>
                    <p class="lateral-vazia">Você ainda não participa de nenhuma sala.<br>Crie a primeira ou aguarde um convite.</p>
                <?php endif; ?>
            </nav>

            <div class="lateral-rodape">
                <div class="cota-topo">
                    <?= selos_cargos($usuario) ?>
                    <span class="suave">Nível <?= $info['nivel'] ?></span>
                </div>
                <div class="cota-linha">
                    <span>🏢 Minhas salas: <?= texto_limite(count($minhasSalas), $info['max_salas']) ?></span>
                    <span>🤝 Convites: <?= count($salasConvidadas) ?></span>
                </div>
            </div>
        </aside>

        <!-- ===== Área principal: Criar sala / Quadro / Membros ===== -->
        <section class="editor-area">
            <?php if ($erro): ?><p class="msg erro"><?= e($erro) ?></p><?php endif; ?>
            <?php if ($sucesso): ?><p class="msg ok"><?= e($sucesso) ?></p><?php endif; ?>

            <?php if ($criandoSala || !$salaAtual): ?>
                <div class="notas-inicio">
                    <form class="card" method="post" style="max-width: 640px; margin: 0 auto">
                        <h1>🏢 Criar nova sala de trabalho</h1>
                        <p class="suave">Apenas usuários convidados por você poderão entrar nesta sala e ver o quadro compartilhado.</p>
                        <?= csrf_campo() ?>
                        <input type="hidden" name="acao" value="criar_sala">

                        <label>Nome do projeto / sala
                            <input type="text" name="nome" required maxlength="80" placeholder="Ex: Projeto GS Group, Equipe Front-end...">
                        </label>
                        <label>Descrição <small class="suave">(opcional)</small>
                            <textarea name="descricao" rows="2" maxlength="240" placeholder="Objetivo da sala ou projeto..."></textarea>
                        </label>
                        <fieldset class="cores">
                            <legend>Cor da sala</legend>
                            <?php foreach ($coresSala as $i => $c): ?>
                                <label class="cor-opcao">
                                    <input type="radio" name="cor" value="<?= $c ?>" <?= $i === 0 ? 'checked' : '' ?>>
                                    <span style="background: <?= $c ?>"></span>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                        <div class="acoes">
                            <?php if ($minhasSalas || $salasConvidadas): ?>
                                <a class="botao secundario" href="salas.php">Cancelar</a>
                            <?php endif; ?>
                            <button type="submit">🏢 Criar sala</button>
                        </div>
                    </form>
                </div>

            <?php else: ?>
                <!-- Cabeçalho da Sala -->
                <div class="sala-topo" style="border-top: 4px solid <?= e(cor_valida($salaAtual['cor'])) ?>">
                    <div class="sala-topo-info">
                        <div class="sala-titulo-linha">
                            <h1><?= e($salaAtual['nome']) ?></h1>
                            <?= selo_papel($meuPapel) ?>
                        </div>
                        <?php if ($salaAtual['descricao'] !== ''): ?>
                            <p class="suave" style="font-size: .9rem"><?= e($salaAtual['descricao']) ?></p>
                        <?php endif; ?>
                    </div>

                    <div class="sala-topo-acoes">
                        <button type="button" class="btn-vistos" id="btn-vistos-sala" title="Ver quem está trabalhando online nesta sala agora">
                            🟢 <span id="qtd-online-sala"><?= count($visualizacoesSala) ?></span>
                        </button>

                        <div class="membros-pilha" title="<?= count($membros) ?> participante(s)">
                            <?php foreach (array_slice($membros, 0, 5) as $mb): ?>
                                <?= avatar_html($mb) ?>
                            <?php endforeach; ?>
                            <?php if (count($membros) > 5): ?>
                                <span class="avatar" style="background: var(--primaria)">+<?= count($membros) - 5 ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="auth-tabs">
                            <a href="salas.php?sala=<?= (int) $salaAtual['id'] ?>" class="<?= $aba === 'quadro' ? 'ativo' : '' ?>">📋 Quadro</a>
                            <a href="salas.php?sala=<?= (int) $salaAtual['id'] ?>&amp;aba=historico" class="<?= $aba === 'historico' ? 'ativo' : '' ?>">📜 Histórico (<?= count($historicoProgresso) ?>)</a>
                            <a href="salas.php?sala=<?= (int) $salaAtual['id'] ?>&amp;aba=chat" class="<?= $aba === 'chat' ? 'ativo' : '' ?>">💬 Chat <span id="chat-badge" class="badge-alerta" hidden>0</span></a>
                            <a href="salas.php?sala=<?= (int) $salaAtual['id'] ?>&amp;aba=membros" class="<?= $aba === 'membros' ? 'ativo' : '' ?>">👥 Membros (<?= count($membros) ?>)</a>
                        </div>

                        <?php if ($meuPapel === 'dono'): ?>
                            <form method="post" onsubmit="return confirm('Excluir a sala &quot;<?= e($salaAtual['nome']) ?>&quot; e todos os lembretes dela?')">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="excluir_sala">
                                <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">
                                <button type="submit" class="botao secundario" style="padding: 7px 12px; font-size: .85rem" title="Excluir sala">🗑️</button>
                            </form>
                        <?php else: ?>
                            <form method="post" onsubmit="return confirm('Sair desta sala? Você precisará de um novo convite para voltar.')">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="sair_sala">
                                <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">
                                <button type="submit" class="botao secundario" style="padding: 7px 12px; font-size: .85rem">🚪 Sair</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <div id="sync-banner" class="sync-banner" hidden>
                    <span>🔄 Um colega atualizou o quadro desta sala.</span>
                    <button type="button" onclick="location.reload()">Atualizar quadro</button>
                </div>

                <?php if ($aba === 'chat'): ?>
                    <!-- ===== Aba: Chat em tempo real da sala ===== -->
                    <div class="chat-wrap">
                        <div class="chat-mensagens" id="chat-mensagens">
                            <p class="suave" style="text-align: center; padding: 24px">Carregando mensagens...</p>
                        </div>
                        <form class="chat-form" id="chat-form">
                            <div id="mention-menu" class="mention-menu" hidden role="listbox" aria-label="Marcar usuário"></div>
                            <button type="button" id="btn-mention-at" class="chat-mention-btn" title="Marcar um usuário (@)">@</button>
                            <input type="text" id="chat-input" maxlength="1000" required autocomplete="off" placeholder="Escreva uma mensagem... Use @ para marcar alguém">
                            <button type="submit">Enviar ➤</button>
                        </form>
                    </div>

                <?php elseif ($aba === 'historico'):
                    $qtdAtivasSala = count($colunas['fazer']) + count($colunas['andamento']) + count($colunas['concluido']);
                    $qtdAprovadas  = count($historicoProgresso);
                    $totalTasksSala = $qtdAtivasSala + $qtdAprovadas;
                    $pctProgresso  = $totalTasksSala > 0 ? round(($qtdAprovadas / $totalTasksSala) * 100) : 0;
                ?>
                    <!-- ===== Aba: Histórico de Progresso (Atividades Inspecionadas e Concluídas) ===== -->
                    <div class="notas-inicio">
                        <section class="card hist-resumo-card">
                            <div class="admin-topo">
                                <div>
                                    <h2>📜 Histórico de Progresso</h2>
                                    <p class="suave" style="font-size:.88rem">Atividades concluídas e aprovadas após inspeção pelo dono da task ou nível superior.</p>
                                </div>
                                <div class="hist-stats-pills">
                                    <span class="pill ok-pill">✅ Aprovadas: <strong><?= $qtdAprovadas ?></strong></span>
                                    <span class="pill">📋 No quadro: <strong><?= $qtdAtivasSala ?></strong></span>
                                    <span class="pill">📈 Progresso: <strong><?= $pctProgresso ?>%</strong></span>
                                </div>
                            </div>
                            <div class="hist-prog-track" title="<?= $pctProgresso ?>% das atividades concluídas e aprovadas">
                                <span style="width: <?= $pctProgresso ?>%"></span>
                            </div>
                        </section>

                        <?php if ($historicoProgresso): ?>
                            <div class="hist-lista">
                                <?php foreach ($historicoProgresso as $h):
                                    $podeReabrir = pode_editar_card($meuPapel, $h, $uid);
                                ?>
                                    <article class="card hist-item prio-<?= e($h['prioridade']) ?>">
                                        <div class="hist-item-topo">
                                            <div class="hist-item-tit">
                                                <span class="status-pill ok-pill">✅ Concluída e inspecionada</span>
                                                <span class="prio-pill"><?= $prioLabels[$h['prioridade']] ?? '🔵 Normal' ?></span>
                                                <h3><?= e($h['titulo']) ?></h3>
                                            </div>
                                            <?php if ($podeReabrir): ?>
                                                <form method="post" style="margin:0" onsubmit="return confirm('Reabrir esta atividade no quadro?')">
                                                    <?= csrf_campo() ?>
                                                    <input type="hidden" name="acao" value="reabrir_item">
                                                    <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">
                                                    <input type="hidden" name="item_id" value="<?= (int) $h['id'] ?>">
                                                    <button type="submit" class="botao secundario" style="padding:5px 11px; font-size:.78rem">↩️ Reabrir</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>

                                        <?php if ($h['descricao'] !== ''): ?>
                                            <p class="k-desc"><?= nl2br(e($h['descricao'])) ?></p>
                                        <?php endif; ?>

                                        <?php if (!empty($h['observacao_inspecao'])): ?>
                                            <p class="hist-obs">💬 <strong>Inspeção:</strong> <?= e($h['observacao_inspecao']) ?></p>
                                        <?php endif; ?>

                                        <footer class="hist-item-foot">
                                            <span>✍️ Criada por <strong><?= e($h['autor_nome']) ?></strong></span>
                                            <?php if (!empty($h['resp_nome'])): ?>
                                                <span>👤 Responsável: <strong><?= e($h['resp_nome']) ?></strong></span>
                                            <?php endif; ?>
                                            <?php if (!empty($h['nota_id']) && $h['nota_titulo'] !== null): ?>
                                                <a class="nota-chip" href="anotacoes.php?nota=<?= (int) $h['nota_id'] ?>" title="Abrir anotação vinculada">📄 <?= e($h['nota_titulo'] ?: 'Sem título') ?></a>
                                            <?php endif; ?>
                                            <span>🔍 Inspecionada por <strong><?= e($h['insp_nome'] ?: $h['autor_nome']) ?></strong><?= !empty($h['inspecionado_em']) ? (' em ' . e(data_br($h['inspecionado_em']))) : '' ?></span>
                                        </footer>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <section class="card" style="text-align:center; padding: 36px 24px">
                                <div style="font-size:2rem; margin-bottom:8px">📜</div>
                                <strong>Nenhuma atividade aprovada no histórico ainda.</strong>
                                <p class="suave" style="font-size:.88rem; margin-top:4px">Quando uma atividade chegar na coluna <strong>✅ Concluído</strong>, o dono da task ou alguém de nível superior pode clicar em <strong>🔍 Inspecionar e aprovar</strong> para arquivá-la aqui.</p>
                            </section>
                        <?php endif; ?>
                    </div>

                <?php elseif ($aba === 'membros'): ?>
                    <!-- ===== Aba: Membros & Permissões ===== -->
                    <div class="notas-inicio">
                        <?php if ($meuNivel >= 4): ?>
                            <form class="card" method="post">
                                <h2>✉️ Convidar usuário para a sala</h2>
                                <p class="suave" style="font-size: .9rem">Digite o <strong>nome de usuário</strong> ou <strong>e-mail</strong> de alguém cadastrado no GS Group e escolha a permissão.</p>
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="convidar">
                                <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">

                                <div class="convite-linha">
                                    <input type="text" name="alvo" required placeholder="Nome de usuário ou e-mail (ex: Maria ou maria@email.com)">
                                    <select name="permissao">
                                        <?php foreach ($atrib as $k => $v): ?>
                                            <option value="<?= e($k) ?>" <?= $k === 'colaborador' ? 'selected' : '' ?>>
                                                <?= $v['icone'] ?> <?= e($v['nome']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit">➕ Convidar</button>
                                </div>
                            </form>
                        <?php endif; ?>

                        <section class="card">
                            <h2>👥 Participantes da sala (<?= count($membros) ?>)</h2>
                            <div class="tabela-wrap">
                                <table class="tabela">
                                    <thead>
                                        <tr><th>Usuário</th><th>E-mail</th><th>Permissão na sala</th><th></th></tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($membros as $mb):
                                        $ehEu   = (int) $mb['id'] === $uid;
                                        $pMb    = $mb['permissao'];
                                        $gerenc = $meuNivel >= 4 && $pMb !== 'dono' && ($meuPapel === 'dono' || nivel_papel($pMb) < $meuNivel);
                                    ?>
                                        <tr>
                                            <td class="usuario-cel">
                                                <?= avatar_html($mb) ?>
                                                <span><?= e($mb['nome']) ?> <?= $ehEu ? '<small class="suave">(você)</small>' : '' ?></span>
                                            </td>
                                            <td><?= e($mb['email']) ?></td>
                                            <td>
                                                <?php if ($gerenc): ?>
                                                    <form method="post" class="cargo-inline">
                                                        <?= csrf_campo() ?>
                                                        <input type="hidden" name="acao" value="alterar_perm">
                                                        <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">
                                                        <input type="hidden" name="usuario_id" value="<?= (int) $mb['id'] ?>">
                                                        <select name="permissao" class="select-cargo papel-<?= e($pMb) ?>" onchange="this.form.submit()">
                                                            <?php foreach ($atrib as $k => $v): ?>
                                                                <option value="<?= e($k) ?>" <?= $pMb === $k ? 'selected' : '' ?>>
                                                                    <?= $v['icone'] ?> <?= e($v['nome']) ?>
                                                                </option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                    </form>
                                                <?php else: ?>
                                                    <?= selo_papel($pMb) ?>
                                                <?php endif; ?>
                                            </td>
                                            <td class="acoes-cel">
                                                <?php if ($gerenc): ?>
                                                    <form method="post" onsubmit="return confirm('Remover <?= e($mb['nome']) ?> desta sala?')">
                                                        <?= csrf_campo() ?>
                                                        <input type="hidden" name="acao" value="remover_membro">
                                                        <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">
                                                        <input type="hidden" name="usuario_id" value="<?= (int) $mb['id'] ?>">
                                                        <button type="submit" class="icone" title="Remover da sala">🗑️</button>
                                                    </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <?php if ($convitesPendentes): ?>
                                <div style="margin-top: 16px">
                                    <h3 style="font-size: .95rem; margin-bottom: 10px">⏳ Convites aguardando resposta (<?= count($convitesPendentes) ?>)</h3>
                                    <div class="tabela-wrap">
                                        <table class="tabela">
                                            <tbody>
                                            <?php foreach ($convitesPendentes as $cp): ?>
                                                <tr>
                                                    <td class="usuario-cel">
                                                        <?= avatar_html($cp) ?>
                                                        <span><?= e($cp['nome']) ?></span>
                                                    </td>
                                                    <td><?= e($cp['email']) ?></td>
                                                    <td><?= selo_papel($cp['permissao']) ?> <span class="status-pill hoje">⏳ Pendente</span></td>
                                                    <td class="acoes-cel">
                                                        <?php if ($meuNivel >= 4): ?>
                                                            <form method="post" onsubmit="return confirm('Cancelar o convite para <?= e($cp['nome']) ?>?')">
                                                                <?= csrf_campo() ?>
                                                                <input type="hidden" name="acao" value="remover_membro">
                                                                <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">
                                                                <input type="hidden" name="usuario_id" value="<?= (int) $cp['id'] ?>">
                                                                <button type="submit" class="icone" title="Cancelar convite">✕</button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <div class="hierarquia-grade" style="margin-top: 12px">
                                <?php foreach (PERMISSOES_SALA as $k => $v): ?>
                                    <div class="cargo-card">
                                        <div class="cargo-card-topo">
                                            <?= selo_papel($k) ?>
                                            <span class="suave" style="font-size: .76rem">Nv. <?= $v['nivel'] ?></span>
                                        </div>
                                        <p class="cargo-desc"><?= e($v['desc']) ?></p>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    </div>

                <?php else: ?>
                    <!-- ===== Aba: Quadro Kanban de Lembretes Compartilhados ===== -->
                    <div class="notas-inicio">
                        <?php if ($meuNivel >= 2): ?>
                            <details class="card quadro-form-box" <?= $editItem || (count($colunas['fazer']) + count($colunas['andamento']) + count($colunas['concluido']) === 0) ? 'open' : '' ?>>
                                <summary class="quadro-form-summary">
                                    <?= $editItem ? '✏️ Editando lembrete do quadro' : '➕ Adicionar lembrete compartilhado no quadro' ?>
                                </summary>
                                <form method="post" class="quadro-form">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="acao" value="salvar_item">
                                    <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">
                                    <input type="hidden" name="item_id" value="<?= $editItem ? (int) $editItem['id'] : 0 ?>">

                                    <div class="quadro-form-grid">
                                        <label>Título
                                            <input type="text" name="titulo" required maxlength="120" placeholder="Ex: Finalizar tela inicial até sexta" value="<?= e($editItem['titulo'] ?? '') ?>">
                                        </label>
                                        <label>Responsável <small class="suave">(opcional)</small>
                                            <select name="responsavel_id">
                                                <option value="">Qualquer membro</option>
                                                <?php foreach ($membros as $mb): ?>
                                                    <option value="<?= (int) $mb['id'] ?>" <?= ($editItem && (int) $editItem['responsavel_id'] === (int) $mb['id']) ? 'selected' : '' ?>>
                                                        👤 <?= e($mb['nome']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                        <label>Prazo <small class="suave">(opcional)</small>
                                            <input type="datetime-local" name="data_hora" value="<?= $editItem && $editItem['data_hora'] ? e(str_replace(' ', 'T', $editItem['data_hora'])) : '' ?>">
                                        </label>
                                        <label>Prioridade
                                            <select name="prioridade">
                                                <?php $pr = $editItem['prioridade'] ?? 'normal'; ?>
                                                <option value="baixa"  <?= $pr === 'baixa'  ? 'selected' : '' ?>>⚪ Baixa</option>
                                                <option value="normal" <?= $pr === 'normal' ? 'selected' : '' ?>>🔵 Normal</option>
                                                <option value="alta"   <?= $pr === 'alta'   ? 'selected' : '' ?>>🔴 Alta</option>
                                            </select>
                                        </label>
                                        <label>Coluna
                                            <select name="status">
                                                <?php $st = $editItem['status'] ?? 'fazer'; ?>
                                                <option value="fazer"     <?= $st === 'fazer'     ? 'selected' : '' ?>>📌 A fazer</option>
                                                <option value="andamento" <?= $st === 'andamento' ? 'selected' : '' ?>>⚡ Em andamento</option>
                                                <option value="concluido" <?= $st === 'concluido' ? 'selected' : '' ?>>✅ Concluído</option>
                                            </select>
                                        </label>
                                        <label>Nota vinculada <small class="suave">(opcional)</small>
                                            <select name="nota_id">
                                                <option value="">Nenhuma nota</option>
                                                <?php
                                                $notaEditId = $editItem ? (int) ($editItem['nota_id'] ?? 0) : 0;
                                                $achouNotaEdit = false;
                                                foreach ($notasVinculaveis as $nv):
                                                    $nvId = (int) $nv['id'];
                                                    if ($nvId === $notaEditId) $achouNotaEdit = true;
                                                ?>
                                                    <option value="<?= $nvId ?>" <?= $notaEditId === $nvId ? 'selected' : '' ?>>
                                                        <?= !empty($nv['minha']) ? '📄 ' : '🤝 ' ?><?= e($nv['titulo'] ?: 'Sem título') ?>
                                                    </option>
                                                <?php endforeach; ?>
                                                <?php if ($notaEditId > 0 && !$achouNotaEdit && !empty($editItem['nota_titulo'])): ?>
                                                    <option value="<?= $notaEditId ?>" selected>📄 <?= e($editItem['nota_titulo']) ?></option>
                                                <?php endif; ?>
                                            </select>
                                        </label>
                                    </div>
                                    <label>Detalhes <small class="suave">(opcional)</small>
                                        <textarea name="descricao" rows="2" maxlength="500" placeholder="Contexto, links ou instruções para a equipe..."><?= e($editItem['descricao'] ?? '') ?></textarea>
                                    </label>
                                    <div class="acoes">
                                        <?php if ($editItem): ?>
                                            <a class="botao secundario" href="salas.php?sala=<?= (int) $salaAtual['id'] ?>">Cancelar</a>
                                        <?php endif; ?>
                                        <button type="submit"><?= $editItem ? '💾 Salvar alterações' : '➕ Publicar no quadro' ?></button>
                                    </div>
                                </form>
                            </details>
                        <?php else: ?>
                            <p class="msg aviso">👀 Você está como <strong>Leitor</strong> nesta sala — pode acompanhar todo o quadro, mas apenas Colaboradores ou superiores podem criar/mover lembretes.</p>
                        <?php endif; ?>

                        <!-- 3 Colunas Kanban -->
                        <div class="kanban">
                            <?php
                            $metaCols = [
                                'fazer'     => ['titulo' => '📌 A fazer',      'prox' => 'andamento', 'ant' => ''],
                                'andamento' => ['titulo' => '⚡ Em andamento', 'prox' => 'concluido', 'ant' => 'fazer'],
                                'concluido' => ['titulo' => '✅ Concluído',    'prox' => '',          'ant' => 'andamento'],
                            ];
                            foreach ($metaCols as $colKey => $colInfo):
                                $lista = $colunas[$colKey];
                            ?>
                                <div class="kanban-col">
                                    <div class="kanban-col-topo">
                                        <strong><?= $colInfo['titulo'] ?></strong>
                                        <span class="qtd"><?= count($lista) ?></span>
                                    </div>

                                    <div class="kanban-cards">
                                        <?php if (!$lista): ?>
                                            <p class="kanban-vazio">Nenhum item aqui.</p>
                                        <?php endif; ?>

                                        <?php foreach ($lista as $c):
                                            $atr = $colKey !== 'concluido' && $c['data_hora'] !== '' && $c['data_hora'] < $agora;
                                            $podeEd = pode_editar_card($meuPapel, $c, $uid);
                                            $podeEx = pode_excluir_card($meuPapel, $c, $uid);
                                        ?>
                                            <article class="k-card prio-<?= e($c['prioridade']) ?><?= $atr ? ' atrasado' : '' ?>">
                                                <div class="k-card-topo">
                                                    <span class="prio-pill"><?= $prioLabels[$c['prioridade']] ?? '🔵 Normal' ?></span>
                                                    <?php if ($atr): ?><span class="status-pill atrasado">⚠️ Atrasado</span><?php endif; ?>
                                                </div>

                                                <h3><?= e($c['titulo']) ?></h3>

                                                <?php if ($c['descricao'] !== ''): ?>
                                                    <p class="k-desc"><?= nl2br(e($c['descricao'])) ?></p>
                                                <?php endif; ?>

                                                <div class="k-meta">
                                                    <?php if ($c['data_hora'] !== ''): ?>
                                                        <span>🕒 <?= date('d/m H:i', strtotime($c['data_hora'])) ?></span>
                                                    <?php endif; ?>
                                                    <?php if ($c['resp_nome']): ?>
                                                        <span class="k-resp">👤 <?= e($c['resp_nome']) ?></span>
                                                    <?php endif; ?>
                                                    <?php if (!empty($c['nota_id']) && $c['nota_titulo'] !== null): ?>
                                                        <a class="nota-chip" href="anotacoes.php?nota=<?= (int) $c['nota_id'] ?>" title="Abrir anotação vinculada">📄 <?= e($c['nota_titulo'] ?: 'Sem título') ?></a>
                                                    <?php endif; ?>
                                                </div>

                                                <footer class="k-foot">
                                                    <span class="suave" style="font-size: .75rem">por <?= e($c['autor_nome']) ?></span>
                                                    <span class="k-acoes">
                                                        <?php if ($podeEd && $colInfo['ant']): ?>
                                                            <form method="post">
                                                                <?= csrf_campo() ?>
                                                                <input type="hidden" name="acao" value="mover_item">
                                                                <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">
                                                                <input type="hidden" name="item_id" value="<?= (int) $c['id'] ?>">
                                                                <input type="hidden" name="status" value="<?= $colInfo['ant'] ?>">
                                                                <button type="submit" class="mini" title="Mover para trás">◀</button>
                                                            </form>
                                                        <?php endif; ?>
                                                        <?php if ($podeEd && $colInfo['prox']): ?>
                                                            <form method="post">
                                                                <?= csrf_campo() ?>
                                                                <input type="hidden" name="acao" value="mover_item">
                                                                <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">
                                                                <input type="hidden" name="item_id" value="<?= (int) $c['id'] ?>">
                                                                <input type="hidden" name="status" value="<?= $colInfo['prox'] ?>">
                                                                <button type="submit" class="mini" title="Avançar">▶</button>
                                                            </form>
                                                        <?php endif; ?>
                                                        <?php if ($podeEd): ?>
                                                            <a class="mini-link" href="salas.php?sala=<?= (int) $salaAtual['id'] ?>&amp;editar_item=<?= (int) $c['id'] ?>" title="Editar">✏️</a>
                                                        <?php endif; ?>
                                                        <?php if ($podeEx): ?>
                                                            <form method="post" onsubmit="return confirm('Remover este lembrete do quadro?')">
                                                                <?= csrf_campo() ?>
                                                                <input type="hidden" name="acao" value="excluir_item">
                                                                <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">
                                                                <input type="hidden" name="item_id" value="<?= (int) $c['id'] ?>">
                                                                <button type="submit" class="mini" title="Excluir">🗑️</button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </span>
                                                </footer>

                                                <?php if ($colKey === 'concluido'):
                                                    $podeInsp = pode_inspecionar_card($meuPapel, $c, $uid, $papeisPorUid);
                                                ?>
                                                    <div class="k-inspecao">
                                                        <?php if ($podeInsp): ?>
                                                            <form method="post" class="k-insp-form" onsubmit="return confirm('Aprovar inspeção de &quot;<?= e($c['titulo']) ?>&quot; e mover para o Histórico de Progresso?')">
                                                                <?= csrf_campo() ?>
                                                                <input type="hidden" name="acao" value="inspecionar_item">
                                                                <input type="hidden" name="sala_id" value="<?= (int) $salaAtual['id'] ?>">
                                                                <input type="hidden" name="item_id" value="<?= (int) $c['id'] ?>">
                                                                <button type="submit" class="btn-inspecionar" title="Inspecionar, aprovar e mover para o Histórico de Progresso">🔍 Inspecionar e aprovar</button>
                                                            </form>
                                                        <?php else: ?>
                                                            <span class="suave" style="font-size:.74rem">⏳ Aguardando inspeção do dono da task ou nível superior</span>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endif; ?>
                                            </article>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>

    <?php if ($salaAtual): ?>
    <!-- Modal de visualizações (mensagens do chat e acessos à sala) -->
    <div id="vistos-sala-overlay" class="modal-overlay" hidden>
        <div class="modal-box" style="max-width: 460px" role="dialog" aria-modal="true" aria-labelledby="vistos-sala-titulo">
            <div class="modal-topo">
                <h2 id="vistos-sala-titulo">👁️ Quem visualizou</h2>
                <button type="button" class="mini" id="btn-fechar-vistos-sala" title="Fechar">✕</button>
            </div>
            <div class="modal-corpo" id="vistos-sala-corpo"></div>
        </div>
    </div>

    <script>
    (function () {
        var salaId    = <?= (int) $salaAtual['id'] ?>;
        var meuUid    = <?= (int) $uid ?>;
        var meuNome   = <?= json_encode($usuario['nome'], JSON_UNESCAPED_UNICODE) ?>;
        var aba       = <?= json_encode($aba) ?>;
        var csrf      = <?= json_encode(csrf_token()) ?>;
        var membrosSala = <?= json_encode(array_values(array_map(function ($mb) {
            $pInfo = PERMISSOES_SALA[$mb['permissao']] ?? PERMISSOES_SALA['leitor'];
            return [
                'id'        => (int) $mb['id'],
                'nome'      => $mb['nome'],
                'inicial'   => inicial($mb['nome']),
                'cor'       => cor_valida($mb['cor']),
                'foto'      => arquivo_upload_existe($mb['foto'] ?? '') ? $mb['foto'] : '',
                'permissao' => $pInfo['icone'] . ' ' . $pInfo['nome'],
            ];
        }, $membros)), JSON_UNESCAPED_UNICODE) ?>;
        var ultimoId  = 0;
        var hashAtual = null;
        var leiturasAtuais = [];
        var chatBox   = document.getElementById('chat-mensagens');
        var chatForm  = document.getElementById('chat-form');
        var chatInput = document.getElementById('chat-input');
        var syncBan   = document.getElementById('sync-banner');
        var chatBadge = document.getElementById('chat-badge');
        var naoLidas  = 0;

        var vistosOverlay = document.getElementById('vistos-sala-overlay');
        var vistosTitulo  = document.getElementById('vistos-sala-titulo');
        var vistosCorpo   = document.getElementById('vistos-sala-corpo');
        var btnFecharVis  = document.getElementById('btn-fechar-vistos-sala');
        var btnVistosSala = document.getElementById('btn-vistos-sala');

        var visualizacoesSala = <?= json_encode(array_map(function ($v) {
            return [
                'usuario_id'    => (int) $v['usuario_id'],
                'nome'          => $v['nome'],
                'inicial'       => inicial($v['nome']),
                'cor'           => cor_valida($v['cor']),
                'foto'          => arquivo_upload_existe($v['foto'] ?? '') ? $v['foto'] : '',
                'visualizacoes' => (int) $v['visualizacoes'],
                'ultimo_acesso' => data_br($v['ultimo_acesso']),
            ];
        }, $visualizacoesSala), JSON_UNESCAPED_UNICODE) ?>;

        function esc(s) {
            var d = document.createElement('div');
            d.textContent = s == null ? '' : s;
            return d.innerHTML;
        }

        function avatarHtml(u, cls) {
            var c = cls ? ('avatar ' + cls) : 'avatar';
            if (u.foto) {
                return '<span class="' + c + ' tem-foto" style="background:' + esc(u.cor) + '"><img src="' + esc(u.foto) + '" alt="' + esc(u.nome) + '"></span>';
            }
            return '<span class="' + c + '" style="background:' + esc(u.cor) + '">' + esc(u.inicial) + '</span>';
        }

        var modoModalAtual = '';
        function abrirModalVistos(titulo, lista, modo) {
            if (!vistosOverlay || !vistosCorpo) return;
            modoModalAtual = modo || '';
            if (vistosTitulo) vistosTitulo.textContent = titulo;
            if (!lista || !lista.length) {
                vistosCorpo.innerHTML = '<p class="suave" style="text-align:center;padding:18px 0">'
                    + (modo === 'sala' ? 'Ninguém trabalhando online nesta sala no momento.' : 'Nenhuma visualização registrada ainda.')
                    + '</p>';
            } else {
                vistosCorpo.innerHTML = '<div class="vistos-lista">' + lista.map(function (u) {
                    var detalhe = modo === 'chat'
                        ? (u.visto_em ? '✓✓ Visto em ' + esc(u.visto_em) : '✓✓ Visualizou')
                        : '🟢 Trabalhando online agora nesta sala';
                    return '<div class="visto-item">'
                         +   '<div class="amigo-esq">'
                         +     avatarHtml(u, 'mini-av')
                         +     '<div class="amigo-dados">'
                         +       '<strong>' + esc(u.nome) + '</strong>'
                         +       '<span class="visto-meta">' + detalhe + '</span>'
                         +     '</div>'
                         +   '</div>'
                         + '</div>';
                }).join('') + '</div>';
            }
            vistosOverlay.hidden = false;
        }

        if (btnFecharVis) btnFecharVis.addEventListener('click', function () { vistosOverlay.hidden = true; });
        if (vistosOverlay) {
            vistosOverlay.addEventListener('click', function (e) {
                if (e.target === vistosOverlay) vistosOverlay.hidden = true;
            });
        }
        if (btnVistosSala) {
            btnVistosSala.addEventListener('click', function () {
                abrirModalVistos('🟢 Online nesta sala (' + visualizacoesSala.length + ')', visualizacoesSala, 'sala');
            });
        }

        function atualizarVistosChat(leituras) {
            if (!chatBox) return;
            leiturasAtuais = leituras || [];
            chatBox.querySelectorAll('.chat-item[data-msg-id]').forEach(function (el) {
                var msgId   = parseInt(el.dataset.msgId, 10) || 0;
                var autorId = parseInt(el.dataset.autorId, 10) || 0;
                var minha   = el.classList.contains('minha');
                var slot    = el.querySelector('.chat-vistos');
                if (!slot) return;

                var quemViu = leiturasAtuais.filter(function (l) {
                    return l.usuario_id !== autorId && l.ultimo_id >= msgId;
                });

                if (quemViu.length === 0) {
                    slot.innerHTML = minha
                        ? '<span class="chat-check enviado" title="Enviada">✓</span>'
                        : '';
                    return;
                }

                var avs = quemViu.slice(0, 3).map(function (u) {
                    return u.foto
                        ? '<span class="visto-av-mini tem-foto" style="background:' + esc(u.cor) + '" title="' + esc(u.nome) + '"><img src="' + esc(u.foto) + '" alt=""></span>'
                        : '<span class="visto-av-mini" style="background:' + esc(u.cor) + '" title="' + esc(u.nome) + '">' + esc(u.inicial) + '</span>';
                }).join('');

                var rotulo = quemViu.length === 1
                    ? 'Visto por ' + quemViu[0].nome
                    : 'Visto por ' + quemViu.length;

                slot.innerHTML = '<button type="button" class="chat-visto-btn" data-msg-id="' + msgId + '" data-autor-id="' + autorId + '" title="Clique para ver quem visualizou">'
                               + '<span class="chat-check lido">✓✓</span>'
                               + '<span class="visto-avatares">' + avs + '</span>'
                               + '<span>' + esc(rotulo) + '</span>'
                               + '</button>';
            });
        }

        if (chatBox) {
            chatBox.addEventListener('click', function (e) {
                var btn = e.target.closest('.chat-visto-btn');
                if (!btn) return;
                var msgId   = parseInt(btn.dataset.msgId, 10) || 0;
                var autorId = parseInt(btn.dataset.autorId, 10) || 0;
                var quemViu = leiturasAtuais.filter(function (l) {
                    return l.usuario_id !== autorId && l.ultimo_id >= msgId;
                });
                abrirModalVistos('✓✓ Visto por (' + quemViu.length + ')', quemViu, 'chat');
            });
        }

        // ===== Sistema de menções (@usuário e @todos) =====
        var mentionMenu = document.getElementById('mention-menu');
        var btnMentionAt = document.getElementById('btn-mention-at');
        var mentionOpcoes = [];
        var mentionIdx = 0;
        var mentionInicio = -1;

        function escRegex(s) {
            return String(s).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }

        // Lista ordenada por tamanho decrescente para casar nomes compostos antes de prefixos
        var nomesMencao = membrosSala
            .map(function (m) { return m.nome; })
            .filter(Boolean)
            .sort(function (a, b) { return b.length - a.length; });
        var regexMencoes = (function () {
            var alvos = ['todos'].concat(nomesMencao).map(escRegex);
            return new RegExp('(^|[\\s([{\\n])(@(?:' + alvos.join('|') + '))(?=$|[\\s.,!?:;)\\]\\n])', 'gi');
        })();

        function mensagemMeMenciona(texto) {
            if (!texto) return false;
            var alvoEu = new RegExp('(^|[\\s([{\\n])@(?:' + escRegex(meuNome) + '|todos)(?=$|[\\s.,!?:;)\\]\\n])', 'i');
            return alvoEu.test(texto);
        }

        function formatarMensagemComMencoes(texto) {
            var seguro = esc(texto);
            var euLower = '@' + String(meuNome || '').toLowerCase();
            seguro = seguro.replace(regexMencoes, function (_match, pref, mencao) {
                var low = mencao.toLowerCase();
                var ehEu = (low === euLower || low === '@todos');
                return pref + '<span class="chat-mention' + (ehEu ? ' me' : '') + '">' + mencao + '</span>';
            });
            return seguro.replace(/\n/g, '<br>');
        }

        function fecharMentionMenu() {
            if (!mentionMenu) return;
            mentionMenu.hidden = true;
            mentionOpcoes = [];
            mentionIdx = 0;
            mentionInicio = -1;
        }

        function aplicarMencao(nome) {
            if (!chatInput) return;
            var val = chatInput.value;
            var pos = chatInput.selectionStart || val.length;
            var ini = mentionInicio >= 0 ? mentionInicio : pos;
            var antes = val.slice(0, ini);
            var depois = val.slice(pos);
            var inserido = '@' + nome + ' ';
            chatInput.value = antes + inserido + depois;
            var novaPos = antes.length + inserido.length;
            chatInput.focus();
            chatInput.setSelectionRange(novaPos, novaPos);
            fecharMentionMenu();
        }

        function renderMentionMenu() {
            if (!mentionMenu) return;
            if (!mentionOpcoes.length) {
                fecharMentionMenu();
                return;
            }
            mentionMenu.innerHTML = mentionOpcoes.map(function (item, idx) {
                var av = item.todos
                    ? '<span class="avatar mini-av" style="background:var(--primaria)">📢</span>'
                    : avatarHtml(item, 'mini-av');
                return '<button type="button" class="mention-item' + (idx === mentionIdx ? ' ativo' : '') + '" data-mention-idx="' + idx + '" role="option">'
                     +   av
                     +   '<span class="mention-nome">@' + esc(item.nome) + '</span>'
                     +   '<span class="mention-role">' + esc(item.permissao) + '</span>'
                     + '</button>';
            }).join('');
            mentionMenu.hidden = false;
        }

        function atualizarMentionMenu() {
            if (!chatInput || !mentionMenu) return;
            var pos = chatInput.selectionStart || 0;
            var antes = chatInput.value.slice(0, pos);
            var m = antes.match(/(?:^|\s)@([^\s@]{0,40})$/);
            if (!m) {
                fecharMentionMenu();
                return;
            }
            var termo = m[1].toLowerCase();
            mentionInicio = antes.lastIndexOf('@');

            var lista = [{ nome: 'todos', permissao: 'Notifica todos na sala', todos: true }]
                .concat(membrosSala.filter(function (mb) { return mb.id !== meuUid; }));

            mentionOpcoes = lista.filter(function (item) {
                return termo === '' || item.nome.toLowerCase().indexOf(termo) !== -1;
            }).slice(0, 8);
            mentionIdx = 0;
            renderMentionMenu();
        }

        if (chatInput && mentionMenu) {
            chatInput.addEventListener('input', atualizarMentionMenu);
            chatInput.addEventListener('click', atualizarMentionMenu);
            chatInput.addEventListener('keydown', function (e) {
                if (mentionMenu.hidden || !mentionOpcoes.length) return;
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    mentionIdx = (mentionIdx + 1) % mentionOpcoes.length;
                    renderMentionMenu();
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    mentionIdx = (mentionIdx - 1 + mentionOpcoes.length) % mentionOpcoes.length;
                    renderMentionMenu();
                } else if (e.key === 'Enter' || e.key === 'Tab') {
                    e.preventDefault();
                    aplicarMencao(mentionOpcoes[mentionIdx].nome);
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    fecharMentionMenu();
                }
            });

            mentionMenu.addEventListener('mousedown', function (e) {
                var item = e.target.closest('[data-mention-idx]');
                if (!item) return;
                e.preventDefault();
                var idx = parseInt(item.dataset.mentionIdx, 10);
                if (mentionOpcoes[idx]) aplicarMencao(mentionOpcoes[idx].nome);
            });

            document.addEventListener('click', function (e) {
                if (!mentionMenu.hidden && !mentionMenu.contains(e.target) && e.target !== chatInput && e.target !== btnMentionAt) {
                    fecharMentionMenu();
                }
            });
        }

        if (btnMentionAt && chatInput) {
            btnMentionAt.addEventListener('click', function () {
                var val = chatInput.value;
                var pos = chatInput.selectionStart || val.length;
                var precisaEspaco = pos > 0 && !/\s$/.test(val.slice(0, pos));
                var ins = (precisaEspaco ? ' ' : '') + '@';
                chatInput.value = val.slice(0, pos) + ins + val.slice(pos);
                var novaPos = pos + ins.length;
                chatInput.focus();
                chatInput.setSelectionRange(novaPos, novaPos);
                atualizarMentionMenu();
            });
        }

        function renderMsg(m) {
            if (m.tipo === 'evento') {
                return '<div class="chat-evento">⚡ <strong>' + esc(m.nome) + '</strong> ' + esc(m.mensagem) + ' <span>' + esc(m.hora) + '</span></div>';
            }
            var av = m.foto
                ? '<span class="avatar tem-foto" style="background:' + esc(m.cor) + '"><img src="' + esc(m.foto) + '" alt=""></span>'
                : '<span class="avatar" style="background:' + esc(m.cor) + '">' + esc(m.inicial) + '</span>';
            var meMencionou = !m.minha && mensagemMeMenciona(m.mensagem);
            return '<div class="chat-item' + (m.minha ? ' minha' : '') + (meMencionou ? ' mencionado' : '') + '" data-msg-id="' + m.id + '" data-autor-id="' + m.autor_id + '">'
                 + av
                 + '<div class="chat-bolha">'
                 +   '<div class="chat-meta"><strong class="chat-autor-mencionar" data-nome="' + esc(m.nome) + '" title="Clique para marcar @' + esc(m.nome) + '">' + esc(m.nome) + '</strong><span>' + esc(m.hora) + '</span></div>'
                 +   '<p>' + formatarMensagemComMencoes(m.mensagem) + '</p>'
                 +   '<div class="chat-vistos"></div>'
                 + '</div></div>';
        }

        if (chatBox && chatInput) {
            chatBox.addEventListener('click', function (e) {
                var autorEl = e.target.closest('.chat-autor-mencionar');
                if (!autorEl || !autorEl.dataset.nome) return;
                var val = chatInput.value;
                var precisaEspaco = val.length > 0 && !/\s$/.test(val);
                chatInput.value = val + (precisaEspaco ? ' ' : '') + '@' + autorEl.dataset.nome + ' ';
                chatInput.focus();
            });
        }

        function sincronizar() {
            var lerParam = (aba === 'chat') ? '1' : '0';
            fetch('api_sala.php?sala=' + salaId + '&apos=' + ultimoId + '&ler=' + lerParam, { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (d) {
                    if (!d) return;
                    if (hashAtual === null) {
                        hashAtual = d.quadro_hash;
                    } else if (d.quadro_hash && d.quadro_hash !== hashAtual && aba === 'quadro' && syncBan) {
                        syncBan.hidden = false;
                    }

                    if (chatBox) {
                        if (ultimoId === 0) {
                            chatBox.innerHTML = d.mensagens.length
                                ? d.mensagens.map(renderMsg).join('')
                                : '<p class="suave" id="chat-vazio" style="text-align:center;padding:32px">Nenhuma mensagem ainda. Dê um oi para a equipe! 👋</p>';
                            chatBox.scrollTop = chatBox.scrollHeight;
                        } else if (d.mensagens.length) {
                            var v = document.getElementById('chat-vazio');
                            if (v) v.remove();
                            d.mensagens.forEach(function (m) {
                                chatBox.insertAdjacentHTML('beforeend', renderMsg(m));
                            });
                            chatBox.scrollTop = chatBox.scrollHeight;
                        }
                        if (d.leituras) atualizarVistosChat(d.leituras);
                    } else if (ultimoId > 0 && d.mensagens.length && chatBadge) {
                        var novas = d.mensagens.filter(function (m) { return !m.minha && m.tipo === 'chat'; }).length;
                        if (novas > 0) {
                            naoLidas += novas;
                            chatBadge.textContent = naoLidas;
                            chatBadge.hidden = false;
                        }
                    }

                    if (d.online_na_sala) {
                        visualizacoesSala = d.online_na_sala;
                        var qtdOnEl = document.getElementById('qtd-online-sala');
                        if (qtdOnEl) qtdOnEl.textContent = visualizacoesSala.length;
                        if (vistosOverlay && !vistosOverlay.hidden && modoModalAtual === 'sala') {
                            abrirModalVistos('🟢 Online nesta sala (' + visualizacoesSala.length + ')', visualizacoesSala, 'sala');
                        }
                    }

                    if (d.ultimo_id > ultimoId) ultimoId = d.ultimo_id;
                })
                .catch(function () {});
        }

        if (chatForm) {
            chatForm.addEventListener('submit', function (e) {
                e.preventDefault();
                var txt = chatInput.value.trim();
                if (!txt) return;
                chatInput.value = '';
                var body = new URLSearchParams();
                body.set('csrf', csrf);
                body.set('sala_id', salaId);
                body.set('mensagem', txt);
                fetch('api_sala.php', { method: 'POST', credentials: 'same-origin', body: body })
                    .then(function () { sincronizar(); });
            });
        }

        sincronizar();
        setInterval(sincronizar, 3000);
    })();
    </script>
    <?php endif; ?>
</body>
</html>
