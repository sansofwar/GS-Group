<?php
require 'db.php';
$usuario = exigir_login();
$pagina  = 'projetos';
$uid     = (int) $usuario['id'];
$cargo   = cargo_usuario($usuario);
$info    = limites_usuario($usuario);
$erro    = $_SESSION['sala_erro'] ?? '';
$sucesso = $_SESSION['sala_ok'] ?? '';
unset($_SESSION['sala_erro'], $_SESSION['sala_ok']);

define('STATUS_PROJETO', [
    'ativo'     => ['nome' => 'Ativo',     'icone' => '🟢'],
    'pausado'   => ['nome' => 'Pausado',   'icone' => '🟡'],
    'concluido' => ['nome' => 'Concluído', 'icone' => '✅'],
    'arquivado' => ['nome' => 'Arquivado', 'icone' => '📦'],
]);

function voltar_projeto($projetoId = 0, $msg = '', $ehErro = false, $aba = '', $extras = []) {
    if ($msg !== '') $_SESSION[$ehErro ? 'sala_erro' : 'sala_ok'] = $msg;
    $p = array_filter(array_merge(['projeto' => $projetoId, 'aba' => $aba], $extras));
    header('Location: projetos.php' . ($p ? '?' . http_build_query($p) : ''));
    exit;
}

function buscar_projeto($id) {
    global $pdo;
    $s = $pdo->prepare('SELECT * FROM salas WHERE id = ?');
    $s->execute([(int) $id]);
    return $s->fetch() ?: null;
}

function papel_no_projeto($proj, $uid) {
    global $pdo;
    if (!$proj) return null;
    if ((int) $proj['dono_id'] === (int) $uid) return 'dono';
    $s = $pdo->prepare("SELECT permissao FROM sala_membros WHERE sala_id = ? AND usuario_id = ? AND status = 'aceito'");
    $s->execute([(int) $proj['id'], (int) $uid]);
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

function selo_status_projeto($status) {
    $st = isset(STATUS_PROJETO[$status]) ? $status : 'ativo';
    $i  = STATUS_PROJETO[$st];
    return '<span class="proj-status-badge st-' . e($st) . '">' . $i['icone'] . ' ' . e($i['nome']) . '</span>';
}

function perms_atribuiveis_projeto($meuPapel) {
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

function brl_proj($v) {
    return 'R$ ' . number_format((float) $v, 2, ',', '.');
}

function parse_valor_proj($raw) {
    $s = trim((string) $raw);
    if ($s === '') return 0.0;
    $s = str_replace(['R$', ' '], '', $s);
    if (strpos($s, ',') !== false && strpos($s, '.') !== false) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif (strpos($s, ',') !== false) {
        $s = str_replace(',', '.', $s);
    }
    return max(0.0, round((float) $s, 2));
}

// ===== Processamento de ações =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao   = $_POST['acao'] ?? '';
    $projId = (int) ($_POST['projeto_id'] ?? $_POST['sala_id'] ?? 0);

    if (!csrf_ok()) {
        voltar_projeto($projId, 'Sessão expirada. Tente novamente.', true);
    }

    if ($acao === 'criar_projeto' || $acao === 'criar_sala') {
        $s = $pdo->prepare('SELECT COUNT(*) FROM salas WHERE dono_id = ?');
        $s->execute([$uid]);
        $qtdMinhas = (int) $s->fetchColumn();
        if ($info['max_salas'] !== null && $qtdMinhas >= $info['max_salas']) {
            $msg = $info['max_salas'] === 0
                ? "Seu cargo ({$info['nome']}) não permite criar projetos, mas você pode participar dos projetos em que for convidado."
                : "Limite de {$info['max_salas']} projeto(s) atingido para o cargo {$info['nome']}.";
            voltar_projeto(0, $msg, true);
        }
        $nome  = trim($_POST['nome'] ?? '');
        $desc  = trim($_POST['descricao'] ?? '');
        $cor   = cor_valida($_POST['cor'] ?? '#4f46e5');
        $st    = isset(STATUS_PROJETO[$_POST['status'] ?? '']) ? $_POST['status'] : 'ativo';
        $prio  = in_array($_POST['prioridade'] ?? '', ['baixa', 'normal', 'alta'], true) ? $_POST['prioridade'] : 'normal';
        $prazo = trim($_POST['prazo'] ?? '');
        if ($prazo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $prazo)) $prazo = '';
        $orc   = parse_valor_proj($_POST['orcamento'] ?? '0');

        if ($nome === '') voltar_projeto(0, 'Informe um nome para o projeto.', true);

        $stmtProj = $pdo->prepare('INSERT INTO salas (dono_id, nome, descricao, cor, status, prioridade, prazo, orcamento) VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id');
        $stmtProj->execute([$uid, mb_substr($nome, 0, 80), mb_substr($desc, 0, 240), $cor, $st, $prio, $prazo, $orc]);
        $novoId = (int) $stmtProj->fetchColumn();
        registrar_evento_sala($novoId, $uid, "criou o projeto \"$nome\"");
        voltar_projeto($novoId, "Projeto \"$nome\" criado com sucesso!", false, 'gerenciamento');
    }

    $proj = buscar_projeto($projId);
    $meuPapel = papel_no_projeto($proj, $uid);
    if (!$proj || !$meuPapel) {
        voltar_projeto(0, 'Acesso negado: você não faz parte deste projeto.', true);
    }
    $meuNivel = nivel_papel($meuPapel);
    $atrib    = perms_atribuiveis_projeto($meuPapel);

    switch ($acao) {
        case 'atualizar_projeto':
            if ($meuNivel < 4) voltar_projeto($projId, 'Apenas o Dono ou Gerente pode editar o gerenciamento do projeto.', true, 'gerenciamento');
            $nome  = trim($_POST['nome'] ?? '');
            $desc  = trim($_POST['descricao'] ?? '');
            $cor   = cor_valida($_POST['cor'] ?? ($proj['cor'] ?? '#4f46e5'));
            $st    = isset(STATUS_PROJETO[$_POST['status'] ?? '']) ? $_POST['status'] : ($proj['status'] ?? 'ativo');
            $prio  = in_array($_POST['prioridade'] ?? '', ['baixa', 'normal', 'alta'], true) ? $_POST['prioridade'] : 'normal';
            $prazo = trim($_POST['prazo'] ?? '');
            if ($prazo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $prazo)) $prazo = '';
            $orc   = parse_valor_proj($_POST['orcamento'] ?? '0');
            if ($nome === '') voltar_projeto($projId, 'O nome do projeto não pode ficar vazio.', true, 'gerenciamento');

            $pdo->prepare('UPDATE salas SET nome = ?, descricao = ?, cor = ?, status = ?, prioridade = ?, prazo = ?, orcamento = ? WHERE id = ?')
                ->execute([mb_substr($nome, 0, 80), mb_substr($desc, 0, 240), $cor, $st, $prio, $prazo, $orc, $projId]);
            registrar_evento_sala($projId, $uid, "atualizou as configurações do projeto (status: " . STATUS_PROJETO[$st]['nome'] . ")");
            voltar_projeto($projId, 'Configurações do projeto atualizadas!', false, 'gerenciamento');

        case 'criar_marco':
            if ($meuNivel < 3) voltar_projeto($projId, 'Apenas Editores, Gerentes ou Dono podem criar marcos do projeto.', true, 'gerenciamento');
            $titulo = trim($_POST['titulo'] ?? '');
            $desc   = trim($_POST['descricao'] ?? '');
            $prazo  = trim($_POST['prazo'] ?? '');
            if ($prazo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $prazo)) $prazo = '';
            if ($titulo === '') voltar_projeto($projId, 'Informe o título do marco/entrega.', true, 'gerenciamento');
            $pdo->prepare('INSERT INTO projeto_marcos (sala_id, titulo, descricao, prazo, criado_por) VALUES (?, ?, ?, ?, ?)')
                ->execute([$projId, mb_substr($titulo, 0, 120), mb_substr($desc, 0, 300), $prazo, $uid]);
            registrar_evento_sala($projId, $uid, "adicionou o marco \"$titulo\"");
            voltar_projeto($projId, "Marco \"$titulo\" adicionado ao projeto!", false, 'gerenciamento');

        case 'alternar_marco':
            if ($meuNivel < 2) voltar_projeto($projId, 'Leitores não podem alterar marcos do projeto.', true, 'gerenciamento');
            $marcoId = (int) ($_POST['marco_id'] ?? 0);
            $sM = $pdo->prepare('SELECT * FROM projeto_marcos WHERE id = ? AND sala_id = ?');
            $sM->execute([$marcoId, $projId]);
            $mRow = $sM->fetch();
            if ($mRow) {
                $novoSt = empty($mRow['concluido']) ? 1 : 0;
                $pdo->prepare('UPDATE projeto_marcos SET concluido = ? WHERE id = ?')->execute([$novoSt, $marcoId]);
                registrar_evento_sala($projId, $uid, ($novoSt ? 'concluiu' : 'reabriu') . " o marco \"{$mRow['titulo']}\"");
            }
            voltar_projeto($projId, '', false, 'gerenciamento');

        case 'excluir_marco':
            if ($meuNivel < 3) voltar_projeto($projId, 'Sem permissão para excluir marcos.', true, 'gerenciamento');
            $marcoId = (int) ($_POST['marco_id'] ?? 0);
            $pdo->prepare('DELETE FROM projeto_marcos WHERE id = ? AND sala_id = ?')->execute([$marcoId, $projId]);
            voltar_projeto($projId, 'Marco removido.', false, 'gerenciamento');

        case 'excluir_projeto':
        case 'excluir_sala':
            if ($meuPapel !== 'dono') voltar_projeto($projId, 'Apenas o dono pode excluir o projeto.', true);
            $pdo->prepare('DELETE FROM projeto_servidor_logs WHERE sala_id = ?')->execute([$projId]);
            $pdo->prepare('DELETE FROM projeto_servidores WHERE sala_id = ?')->execute([$projId]);
            $pdo->prepare('DELETE FROM projeto_terminal_logs WHERE sala_id = ?')->execute([$projId]);
            $pdo->prepare('DELETE FROM projeto_terminais WHERE sala_id = ?')->execute([$projId]);
            $pdo->prepare('DELETE FROM projeto_marcos WHERE sala_id = ?')->execute([$projId]);
            $pdo->prepare('DELETE FROM projeto_configuracoes WHERE sala_id = ?')->execute([$projId]);
            $pdo->prepare('DELETE FROM sala_visualizacoes WHERE sala_id = ?')->execute([$projId]);
            $pdo->prepare('DELETE FROM sala_mensagens WHERE sala_id = ?')->execute([$projId]);
            $pdo->prepare('DELETE FROM sala_leitura WHERE sala_id = ?')->execute([$projId]);
            $pdo->prepare('DELETE FROM sala_quadro WHERE sala_id = ?')->execute([$projId]);
            $pdo->prepare('DELETE FROM sala_membros WHERE sala_id = ?')->execute([$projId]);
            $pdo->prepare('DELETE FROM salas WHERE id = ?')->execute([$projId]);
            voltar_projeto(0, 'Projeto excluído.');

        case 'sair_projeto':
        case 'sair_sala':
            if ($meuPapel === 'dono') voltar_projeto($projId, 'O dono não pode sair do próprio projeto (exclua-o ou arquive-o se desejar).', true);
            $pdo->prepare('DELETE FROM sala_membros WHERE sala_id = ? AND usuario_id = ?')->execute([$projId, $uid]);
            voltar_projeto(0, 'Você saiu do projeto.');

        case 'convidar':
            if ($meuNivel < 4) voltar_projeto($projId, 'Você não tem permissão para convidar membros.', true, 'membros');
            $alvoTxt = trim($_POST['alvo'] ?? '');
            $perm    = $_POST['permissao'] ?? 'colaborador';
            if (!isset($atrib[$perm])) voltar_projeto($projId, 'Você não pode atribuir esta permissão.', true, 'membros');

            $s = $pdo->prepare('SELECT id, nome FROM usuarios WHERE LOWER(email) = LOWER(?) OR LOWER(nome) = LOWER(?) LIMIT 1');
            $s->execute([$alvoTxt, $alvoTxt]);
            $conv = $s->fetch();
            if (!$conv) voltar_projeto($projId, "Usuário \"$alvoTxt\" não encontrado.", true, 'membros');
            if ((int) $conv['id'] === (int) $proj['dono_id']) voltar_projeto($projId, 'Este usuário já é o dono do projeto.', true, 'membros');

            $ja = $pdo->prepare('SELECT status FROM sala_membros WHERE sala_id = ? AND usuario_id = ?');
            $ja->execute([$projId, $conv['id']]);
            $stAtual = $ja->fetchColumn();

            if ($stAtual === 'aceito') {
                $pdo->prepare('UPDATE sala_membros SET permissao = ? WHERE sala_id = ? AND usuario_id = ?')
                    ->execute([$perm, $projId, $conv['id']]);
                voltar_projeto($projId, "Permissão de {$conv['nome']} atualizada para " . PERMISSOES_SALA[$perm]['nome'] . '!', false, 'membros');
            } else {
                $pdo->prepare("INSERT INTO sala_membros (sala_id, usuario_id, permissao, status, convidado_por, notificado)
                               VALUES (?, ?, ?, 'pendente', ?, 0)
                               ON CONFLICT(sala_id, usuario_id) DO UPDATE SET permissao = excluded.permissao, status = 'pendente', convidado_por = excluded.convidado_por, notificado = 0")
                    ->execute([$projId, $conv['id'], $perm, $uid]);
                voltar_projeto($projId, "Convite enviado para {$conv['nome']} (" . PERMISSOES_SALA[$perm]['nome'] . '). Aguardando aceitação.', false, 'membros');
            }

        case 'alterar_perm':
            if ($meuNivel < 4) voltar_projeto($projId, 'Sem permissão para alterar cargos no projeto.', true, 'membros');
            $alvoId = (int) ($_POST['usuario_id'] ?? 0);
            $perm   = $_POST['permissao'] ?? '';
            $papelAlvo = papel_no_projeto($proj, $alvoId);
            if (!$papelAlvo || $papelAlvo === 'dono') voltar_projeto($projId, 'Membro inválido.', true, 'membros');
            if ($meuPapel !== 'dono' && nivel_papel($papelAlvo) >= $meuNivel) {
                voltar_projeto($projId, 'Você só pode alterar membros de nível abaixo do seu.', true, 'membros');
            }
            if (!isset($atrib[$perm])) voltar_projeto($projId, 'Você não pode atribuir esta permissão.', true, 'membros');

            $pdo->prepare('UPDATE sala_membros SET permissao = ? WHERE sala_id = ? AND usuario_id = ?')
                ->execute([$perm, $projId, $alvoId]);
            voltar_projeto($projId, 'Permissão atualizada!', false, 'membros');

        case 'remover_membro':
            if ($meuNivel < 4) voltar_projeto($projId, 'Sem permissão para remover membros.', true, 'membros');
            $alvoId = (int) ($_POST['usuario_id'] ?? 0);
            if ($alvoId === (int) $proj['dono_id']) voltar_projeto($projId, 'Não é possível remover o dono do projeto.', true, 'membros');
            $sAlvo = $pdo->prepare('SELECT permissao, status FROM sala_membros WHERE sala_id = ? AND usuario_id = ?');
            $sAlvo->execute([$projId, $alvoId]);
            $mAlvo = $sAlvo->fetch();
            if (!$mAlvo) voltar_projeto($projId, 'Membro ou convite não encontrado.', true, 'membros');
            if ($meuPapel !== 'dono' && $mAlvo['status'] === 'aceito' && nivel_papel($mAlvo['permissao']) >= $meuNivel) {
                voltar_projeto($projId, 'Você só pode remover membros de nível abaixo do seu.', true, 'membros');
            }
            $pdo->prepare('DELETE FROM sala_membros WHERE sala_id = ? AND usuario_id = ?')->execute([$projId, $alvoId]);
            voltar_projeto($projId, $mAlvo['status'] === 'pendente' ? 'Convite cancelado.' : 'Membro removido do projeto.', false, 'membros');

        case 'salvar_item':
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $titulo = trim($_POST['titulo'] ?? '');
            $desc   = trim($_POST['descricao'] ?? '');
            $prio   = in_array($_POST['prioridade'] ?? '', ['baixa', 'normal', 'alta'], true) ? $_POST['prioridade'] : 'normal';
            $status = in_array($_POST['status'] ?? '', ['fazer', 'andamento', 'concluido'], true) ? $_POST['status'] : 'fazer';
            $respId = (int) ($_POST['responsavel_id'] ?? 0);
            $respVal = ($respId && papel_no_projeto($proj, $respId)) ? $respId : null;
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

            if ($titulo === '') voltar_projeto($projId, 'Informe um título para a atividade do quadro.', true, 'quadro');

            if ($itemId) {
                $s = $pdo->prepare('SELECT * FROM sala_quadro WHERE id = ? AND sala_id = ?');
                $s->execute([$itemId, $projId]);
                $card = $s->fetch();
                if (!$card || !pode_editar_card($meuPapel, $card, $uid)) {
                    voltar_projeto($projId, 'Você não tem permissão para editar esta atividade.', true, 'quadro');
                }
                if ($notaReq > 0 && $notaVal === null && (int) ($card['nota_id'] ?? 0) === $notaReq) {
                    $notaVal = $notaReq;
                }
                $pdo->prepare('UPDATE sala_quadro SET titulo = ?, descricao = ?, data_hora = ?, prioridade = ?, status = ?, responsavel_id = ?, nota_id = ? WHERE id = ?')
                    ->execute([mb_substr($titulo, 0, 120), mb_substr($desc, 0, 500), $dtFmt, $prio, $status, $respVal, $notaVal, $itemId]);
                registrar_evento_sala($projId, $uid, "editou a atividade \"$titulo\"");
                voltar_projeto($projId, 'Atividade do quadro atualizada!', false, 'quadro');
            } else {
                if ($meuNivel < 2) voltar_projeto($projId, 'Leitores não podem criar atividades no quadro.', true, 'quadro');
                $pdo->prepare('INSERT INTO sala_quadro (sala_id, autor_id, responsavel_id, nota_id, titulo, descricao, data_hora, prioridade, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$projId, $uid, $respVal, $notaVal, mb_substr($titulo, 0, 120), mb_substr($desc, 0, 500), $dtFmt, $prio, $status]);
                registrar_evento_sala($projId, $uid, "adicionou \"$titulo\" ao quadro");
                voltar_projeto($projId, 'Atividade adicionada ao quadro!', false, 'quadro');
            }

        case 'mover_item':
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $status = in_array($_POST['status'] ?? '', ['fazer', 'andamento', 'concluido'], true) ? $_POST['status'] : '';
            $s = $pdo->prepare('SELECT * FROM sala_quadro WHERE id = ? AND sala_id = ?');
            $s->execute([$itemId, $projId]);
            $card = $s->fetch();
            if (!$card || !$status || !pode_editar_card($meuPapel, $card, $uid)) {
                voltar_projeto($projId, 'Sem permissão para mover esta atividade.', true, 'quadro');
            }
            $pdo->prepare('UPDATE sala_quadro SET status = ? WHERE id = ?')->execute([$status, $itemId]);
            $nomesSt = ['fazer' => 'A fazer', 'andamento' => 'Em andamento', 'concluido' => 'Concluído'];
            registrar_evento_sala($projId, $uid, "moveu \"{$card['titulo']}\" para {$nomesSt[$status]}");
            voltar_projeto($projId, '', false, 'quadro');

        case 'excluir_item':
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $s = $pdo->prepare('SELECT * FROM sala_quadro WHERE id = ? AND sala_id = ?');
            $s->execute([$itemId, $projId]);
            $card = $s->fetch();
            if (!$card || !pode_excluir_card($meuPapel, $card, $uid)) {
                voltar_projeto($projId, 'Sem permissão para excluir esta atividade.', true, 'quadro');
            }
            $pdo->prepare('DELETE FROM sala_quadro WHERE id = ?')->execute([$itemId]);
            voltar_projeto($projId, 'Atividade removida do quadro.', false, 'quadro');

        case 'inspecionar_item':
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $obs    = trim($_POST['observacao'] ?? '');
            $s = $pdo->prepare('SELECT * FROM sala_quadro WHERE id = ? AND sala_id = ?');
            $s->execute([$itemId, $projId]);
            $card = $s->fetch();
            if (!$card || $card['status'] !== 'concluido') {
                voltar_projeto($projId, 'Apenas atividades na coluna Concluído podem ser inspecionadas.', true, 'quadro');
            }
            $papeisProjPost = [(int) $proj['dono_id'] => 'dono'];
            $sP = $pdo->prepare("SELECT usuario_id, permissao FROM sala_membros WHERE sala_id = ? AND status = 'aceito'");
            $sP->execute([$projId]);
            foreach ($sP->fetchAll() as $rp) {
                $papeisProjPost[(int) $rp['usuario_id']] = $rp['permissao'];
            }
            if (!pode_inspecionar_card($meuPapel, $card, $uid, $papeisProjPost)) {
                voltar_projeto($projId, 'Apenas alguém de nível superior ou o dono da atividade pode inspecionar e aprovar.', true, 'quadro');
            }
            $pdo->prepare("UPDATE sala_quadro
                           SET status = 'arquivado', inspecionado_por = ?, inspecionado_em = " . PG_NOW_UTC . ", observacao_inspecao = ?
                           WHERE id = ?")
                ->execute([$uid, mb_substr($obs, 0, 240), $itemId]);
            registrar_evento_sala($projId, $uid, "inspecionou e aprovou \"{$card['titulo']}\" (enviada ao Histórico de Progresso)");
            voltar_projeto($projId, "Atividade \"{$card['titulo']}\" aprovada e movida para o Histórico de Progresso!", false, 'quadro');

        case 'reabrir_item':
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $s = $pdo->prepare('SELECT * FROM sala_quadro WHERE id = ? AND sala_id = ?');
            $s->execute([$itemId, $projId]);
            $card = $s->fetch();
            if (!$card || $card['status'] !== 'arquivado' || !pode_editar_card($meuPapel, $card, $uid)) {
                voltar_projeto($projId, 'Sem permissão para reabrir esta atividade.', true, 'historico');
            }
            $pdo->prepare("UPDATE sala_quadro SET status = 'andamento', inspecionado_por = NULL, inspecionado_em = '', observacao_inspecao = '' WHERE id = ?")
                ->execute([$itemId]);
            registrar_evento_sala($projId, $uid, "reabriu \"{$card['titulo']}\" do histórico para o quadro");
            voltar_projeto($projId, "Atividade \"{$card['titulo']}\" reaberta no quadro!", false, 'quadro');
    }
}

// ===== Listagem de projetos do usuário (próprios e convidados) =====
$filtroStatus = $_GET['status'] ?? 'todos';
if ($filtroStatus !== 'todos' && !isset(STATUS_PROJETO[$filtroStatus])) {
    $filtroStatus = 'todos';
}

$s = $pdo->prepare("SELECT s.*, 'dono' AS meu_papel,
                    (SELECT COUNT(*) FROM sala_membros m WHERE m.sala_id = s.id AND m.status = 'aceito') + 1 AS qtd_membros,
                    (SELECT COUNT(*) FROM sala_quadro q WHERE q.sala_id = s.id AND q.status NOT IN ('concluido', 'arquivado')) AS qtd_abertos,
                    (SELECT COUNT(*) FROM sala_quadro q WHERE q.sala_id = s.id AND q.status IN ('concluido', 'arquivado')) AS qtd_feitos,
                    (SELECT COUNT(*) FROM sala_quadro q WHERE q.sala_id = s.id) AS qtd_total_tasks
                    FROM salas s WHERE s.dono_id = ? ORDER BY CASE s.status WHEN 'ativo' THEN 1 WHEN 'pausado' THEN 2 WHEN 'concluido' THEN 3 ELSE 4 END, LOWER(s.nome), s.nome");
$s->execute([$uid]);
$meusProjetosTodos = $s->fetchAll();

$s = $pdo->prepare("SELECT s.*, m.permissao AS meu_papel, d.nome AS dono_nome,
                    (SELECT COUNT(*) FROM sala_membros m2 WHERE m2.sala_id = s.id AND m2.status = 'aceito') + 1 AS qtd_membros,
                    (SELECT COUNT(*) FROM sala_quadro q WHERE q.sala_id = s.id AND q.status NOT IN ('concluido', 'arquivado')) AS qtd_abertos,
                    (SELECT COUNT(*) FROM sala_quadro q WHERE q.sala_id = s.id AND q.status IN ('concluido', 'arquivado')) AS qtd_feitos,
                    (SELECT COUNT(*) FROM sala_quadro q WHERE q.sala_id = s.id) AS qtd_total_tasks
                    FROM salas s
                    JOIN sala_membros m ON m.sala_id = s.id AND m.usuario_id = ? AND m.status = 'aceito'
                    JOIN usuarios d ON d.id = s.dono_id
                    ORDER BY CASE s.status WHEN 'ativo' THEN 1 WHEN 'pausado' THEN 2 WHEN 'concluido' THEN 3 ELSE 4 END, LOWER(s.nome), s.nome");
$s->execute([$uid]);
$projetosConvidadosTodos = $s->fetchAll();

$filtrarPorStatus = function ($lista) use ($filtroStatus) {
    if ($filtroStatus === 'todos') return $lista;
    return array_values(array_filter($lista, function ($p) use ($filtroStatus) {
        return ($p['status'] ?? 'ativo') === $filtroStatus;
    }));
};

$meusProjetos       = $filtrarPorStatus($meusProjetosTodos);
$projetosConvidados = $filtrarPorStatus($projetosConvidadosTodos);
$todosProjetosHub   = array_merge($meusProjetos, $projetosConvidados);

// Projeto selecionado
$projAtual   = null;
$meuPapel    = null;
$abaPadrao   = isset($_GET['editar_item']) ? 'quadro' : 'gerenciamento';
$aba         = in_array($_GET['aba'] ?? '', ['gerenciamento', 'servidor', 'quadro', 'terminais', 'historico', 'chat', 'membros'], true) ? $_GET['aba'] : $abaPadrao;
$criandoProj = isset($_GET['nova']);
$modoHub     = isset($_GET['hub']);
$reqProjId   = $_GET['projeto'] ?? $_GET['sala'] ?? null;

if ($reqProjId !== null) {
    $cand = buscar_projeto($reqProjId);
    $p    = papel_no_projeto($cand, $uid);
    if ($cand && $p) {
        $projAtual = $cand;
        $meuPapel  = $p;
        $modoHub   = false;
    } else {
        $erro = 'Acesso negado: você não faz parte deste projeto.';
    }
} elseif (!$criandoProj && !$modoHub && ($meusProjetos || $projetosConvidados)) {
    $primeiro  = $meusProjetos[0] ?? $projetosConvidados[0];
    $projAtual = $primeiro;
    $meuPapel  = $primeiro['meu_papel'];
}

$membros = [];
$convitesPendentes = [];
$visualizacoesProj = [];
$colunas = ['fazer' => [], 'andamento' => [], 'concluido' => []];
$historicoProgresso = [];
$papeisPorUid = [];
$notasVinculaveis = [];
$marcosProjeto = [];
$qtdTerminaisProj = 0;
$servidorLinkado = null;
$cargaPorMembro = [];
$financeiroProj = null;
$editItem = null;
$agora = date('Y-m-d H:i');
$hoje  = date('Y-m-d');

if ($projAtual) {
    $pid = (int) $projAtual['id'];

    // Registra visualização do projeto pelo usuário atual
    $pdo->prepare("INSERT INTO sala_visualizacoes (sala_id, usuario_id, visualizacoes, primeira_vez, ultimo_acesso)
                   VALUES (?, ?, 1, " . PG_NOW_UTC . ", " . PG_NOW_UTC . ")
                   ON CONFLICT (sala_id, usuario_id) DO UPDATE SET
                       visualizacoes = sala_visualizacoes.visualizacoes + 1,
                       ultimo_acesso = EXCLUDED.ultimo_acesso")
        ->execute([$pid, $uid]);

    $limiteProjOnline = gmdate('Y-m-d H:i:s', time() - 60);
    $sVis = $pdo->prepare("SELECT v.usuario_id, v.visualizacoes, v.primeira_vez, v.ultimo_acesso,
                                  u.nome, u.cor, u.foto, u.ultimo_acesso AS user_ultimo_acesso, u.status_online
                           FROM sala_visualizacoes v
                           JOIN usuarios u ON u.id = v.usuario_id
                           WHERE v.sala_id = ? AND u.status_online = 1 AND v.ultimo_acesso >= ?
                           ORDER BY LOWER(u.nome), u.nome");
    $sVis->execute([$pid, $limiteProjOnline]);
    $visualizacoesProj = $sVis->fetchAll();

    // Dono + membros aceitos
    $s = $pdo->prepare("SELECT u.id, u.nome, u.email, u.cor, u.foto, 'dono' AS permissao FROM usuarios u WHERE u.id = ?");
    $s->execute([$projAtual['dono_id']]);
    if ($d = $s->fetch()) $membros[] = $d;

    $s = $pdo->prepare("SELECT u.id, u.nome, u.email, u.cor, u.foto, m.permissao, m.status
                        FROM sala_membros m JOIN usuarios u ON u.id = m.usuario_id
                        WHERE m.sala_id = ? ORDER BY LOWER(u.nome), u.nome");
    $s->execute([$pid]);
    foreach ($s->fetchAll() as $m) {
        if (($m['status'] ?? 'aceito') === 'pendente') $convitesPendentes[] = $m;
        else $membros[] = $m;
    }
    foreach ($membros as $mb) {
        $papeisPorUid[(int) $mb['id']] = $mb['permissao'];
        $cargaPorMembro[(int) $mb['id']] = [
            'membro' => $mb,
            'abertas' => 0,
            'concluidas' => 0,
            'atrasadas' => 0,
        ];
    }

    // Notas acessíveis pelo usuário para vincular a atividades do projeto
    $sNV = $pdo->prepare("SELECT n.id, n.titulo, (n.usuario_id = ?) AS minha
                          FROM notas n
                          LEFT JOIN nota_compartilhamentos nc ON nc.nota_id = n.id AND nc.usuario_id = ? AND nc.status = 'aceito'
                          WHERE n.usuario_id = ? OR nc.usuario_id IS NOT NULL
                          ORDER BY minha DESC, LOWER(n.titulo), n.titulo");
    $sNV->execute([$uid, $uid, $uid]);
    $notasVinculaveis = $sNV->fetchAll();

    // Servidor externo linkado ao projeto (Painel Administrativo)
    $sSrvLink = $pdo->prepare('SELECT * FROM projeto_servidores WHERE sala_id = ?');
    $sSrvLink->execute([$pid]);
    $servidorLinkado = $sSrvLink->fetch() ?: null;

    // Quantidade de terminais indexados no projeto
    $sQtdTerm = $pdo->prepare('SELECT COUNT(*) FROM projeto_terminais WHERE sala_id = ?');
    $sQtdTerm->execute([$pid]);
    $qtdTerminaisProj = (int) $sQtdTerm->fetchColumn();

    // Marcos / Entregas do projeto
    $sMar = $pdo->prepare("SELECT m.*, u.nome AS autor_nome
                           FROM projeto_marcos m
                           LEFT JOIN usuarios u ON u.id = m.criado_por
                           WHERE m.sala_id = ?
                           ORDER BY m.concluido ASC, CASE WHEN m.prazo = '' THEN '9999-99-99' ELSE m.prazo END ASC, m.id DESC");
    $sMar->execute([$pid]);
    $marcosProjeto = $sMar->fetchAll();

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
    $s->execute([$pid]);
    foreach ($s->fetchAll() as $c) {
        $respUid = (int) ($c['responsavel_id'] ?? 0);
        if ($c['status'] === 'arquivado') {
            $historicoProgresso[] = $c;
            if ($respUid && isset($cargaPorMembro[$respUid])) {
                $cargaPorMembro[$respUid]['concluidas']++;
            }
            continue;
        }
        $st = isset($colunas[$c['status']]) ? $c['status'] : 'fazer';
        $colunas[$st][] = $c;
        if ($respUid && isset($cargaPorMembro[$respUid])) {
            if ($st === 'concluido') {
                $cargaPorMembro[$respUid]['concluidas']++;
            } else {
                $cargaPorMembro[$respUid]['abertas']++;
                if ($c['data_hora'] !== '' && $c['data_hora'] < $agora) {
                    $cargaPorMembro[$respUid]['atrasadas']++;
                }
            }
        }
        if (isset($_GET['editar_item']) && (int) $_GET['editar_item'] === (int) $c['id'] && pode_editar_card($meuPapel, $c, $uid)) {
            $editItem = $c;
        }
    }
    usort($historicoProgresso, function ($a, $b) {
        return strcmp((string) $b['inspecionado_em'], (string) $a['inspecionado_em']) ?: ((int) $b['id'] <=> (int) $a['id']);
    });

    // Resumo financeiro vinculado ao projeto (se existir ou para Tesoureiro/Admin)
    if (pode($usuario, 'acesso_contabil') || (float) ($projAtual['orcamento'] ?? 0) > 0) {
        $sFin = $pdo->prepare("SELECT
            COALESCE(SUM(CASE WHEN tipo = 'receita' THEN valor ELSE 0 END), 0) AS receitas,
            COALESCE(SUM(CASE WHEN tipo = 'despesa' THEN valor ELSE 0 END), 0) AS despesas,
            COUNT(*) AS qtd
            FROM contabil_lancamentos WHERE sala_id = ?");
        $sFin->execute([$pid]);
        $rFin = $sFin->fetch() ?: ['receitas' => 0, 'despesas' => 0, 'qtd' => 0];
        $financeiroProj = [
            'receitas' => (float) $rFin['receitas'],
            'despesas' => (float) $rFin['despesas'],
            'saldo'    => (float) $rFin['receitas'] - (float) $rFin['despesas'],
            'qtd'      => (int) $rFin['qtd'],
        ];
    }
}

$meuNivel   = $meuPapel ? nivel_papel($meuPapel) : 0;
$atrib      = $meuPapel ? perms_atribuiveis_projeto($meuPapel) : [];
$coresProj  = ['#4f46e5', '#06b6d4', '#10b981', '#f59e0b', '#ef4444', '#ec4899', '#8b5cf6'];
$prioLabels = ['baixa' => '⚪ Baixa', 'normal' => '🔵 Normal', 'alta' => '🔴 Alta'];

// Métricas do projeto atual para a aba Gerenciamento
$qtdFazer      = count($colunas['fazer']);
$qtdAndamento  = count($colunas['andamento']);
$qtdConcluido  = count($colunas['concluido']);
$qtdAprovadas  = count($historicoProgresso);
$qtdAtivas     = $qtdFazer + $qtdAndamento;
$totalTasks    = $qtdFazer + $qtdAndamento + $qtdConcluido + $qtdAprovadas;
$totalFeitas   = $qtdConcluido + $qtdAprovadas;
$pctGeral      = $totalTasks > 0 ? round(($totalFeitas / $totalTasks) * 100) : 0;
$qtdAtrasadas  = 0;
foreach (array_merge($colunas['fazer'], $colunas['andamento']) as $tAt) {
    if ($tAt['data_hora'] !== '' && $tAt['data_hora'] < $agora) $qtdAtrasadas++;
}
$qtdMarcosTot  = count($marcosProjeto);
$qtdMarcosOk   = count(array_filter($marcosProjeto, function ($m) { return !empty($m['concluido']); }));
$pctMarcos     = $qtdMarcosTot > 0 ? round(($qtdMarcosOk / $qtdMarcosTot) * 100) : 0;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $projAtual ? e($projAtual['nome']) . ' · ' : '' ?>Projetos · GS Group</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
    <script src="theme.js"></script>
</head>
<body class="app tela-cheia">
    <?php include 'nav.php'; ?>

    <main class="notas-layout">
        <!-- ===== Barra lateral: Projetos ===== -->
        <aside class="lateral">
            <div class="lateral-topo">
                <span class="lateral-titulo">Projetos</span>
                <div style="display:flex; gap:4px">
                    <a class="mini-link" href="projetos.php?hub=1<?= $filtroStatus !== 'todos' ? '&amp;status=' . e($filtroStatus) : '' ?>" title="Ver todos os projetos em grade">🗂️ Hub</a>
                    <a class="mini-link" href="projetos.php?nova=1" title="Criar novo projeto">＋📁 Novo</a>
                </div>
            </div>

            <div class="proj-filtros" aria-label="Filtrar projetos por status">
                <a href="projetos.php?<?= $modoHub ? 'hub=1&amp;' : '' ?>status=todos" class="<?= $filtroStatus === 'todos' ? 'ativo' : '' ?>">Todos</a>
                <?php foreach (STATUS_PROJETO as $stKey => $stInfo): ?>
                    <a href="projetos.php?<?= $modoHub ? 'hub=1&amp;' : '' ?>status=<?= e($stKey) ?>" class="<?= $filtroStatus === $stKey ? 'ativo' : '' ?>" title="<?= e($stInfo['nome']) ?>">
                        <?= $stInfo['icone'] ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <nav class="arvore-wrap">
                <?php if ($meusProjetos): ?>
                    <p class="salas-grupo-titulo">Meus projetos</p>
                    <ul class="arvore">
                        <?php foreach ($meusProjetos as $mp):
                            $ativo = $projAtual && (int) $projAtual['id'] === (int) $mp['id'];
                            $stKey = $mp['status'] ?? 'ativo';
                        ?>
                            <li class="arvore-nota<?= $ativo ? ' ativo' : '' ?>">
                                <a href="projetos.php?projeto=<?= (int) $mp['id'] ?><?= $filtroStatus !== 'todos' ? '&amp;status=' . e($filtroStatus) : '' ?>">
                                    <span class="sala-dot" style="background: <?= e(cor_valida($mp['cor'])) ?>" title="<?= e(STATUS_PROJETO[$stKey]['nome'] ?? 'Ativo') ?>"></span>
                                    <span><?= e($mp['nome']) ?></span>
                                    <?php if ($mp['qtd_abertos'] > 0): ?><span class="qtd"><?= (int) $mp['qtd_abertos'] ?></span><?php endif; ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <?php if ($projetosConvidados): ?>
                    <p class="salas-grupo-titulo" style="margin-top: 14px">Participo como membro</p>
                    <ul class="arvore">
                        <?php foreach ($projetosConvidados as $pc):
                            $ativo = $projAtual && (int) $projAtual['id'] === (int) $pc['id'];
                        ?>
                            <li class="arvore-nota<?= $ativo ? ' ativo' : '' ?>">
                                <a href="projetos.php?projeto=<?= (int) $pc['id'] ?><?= $filtroStatus !== 'todos' ? '&amp;status=' . e($filtroStatus) : '' ?>">
                                    <span class="sala-dot" style="background: <?= e(cor_valida($pc['cor'])) ?>"></span>
                                    <span><?= e($pc['nome']) ?></span>
                                    <span class="qtd"><?= PERMISSOES_SALA[$pc['meu_papel']]['icone'] ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <?php if (!$meusProjetos && !$projetosConvidados): ?>
                    <p class="lateral-vazia">
                        <?= $filtroStatus !== 'todos'
                            ? 'Nenhum projeto com este status.'
                            : 'Você ainda não participa de nenhum projeto.<br>Crie o primeiro ou aguarde um convite.' ?>
                    </p>
                <?php endif; ?>
            </nav>

            <div class="lateral-rodape">
                <div class="cota-topo">
                    <?= selos_cargos($usuario) ?>
                    <span class="suave">Nível <?= $info['nivel'] ?></span>
                </div>
                <div class="cota-linha">
                    <span>📁 Meus projetos: <?= texto_limite(count($meusProjetosTodos), $info['max_salas']) ?></span>
                    <span>🤝 Membro: <?= count($projetosConvidadosTodos) ?></span>
                </div>
            </div>
        </aside>

        <!-- ===== Área principal: Novo Projeto / Hub / Gerenciamento / Quadro / Histórico / Chat / Membros ===== -->
        <section class="editor-area">
            <?php if ($erro): ?><p class="msg erro"><?= e($erro) ?></p><?php endif; ?>
            <?php if ($sucesso): ?><p class="msg ok"><?= e($sucesso) ?></p><?php endif; ?>

            <?php if ($criandoProj || (!$projAtual && !$modoHub)): ?>
                <div class="notas-inicio">
                    <form class="card" method="post" style="max-width: 680px; margin: 0 auto">
                        <h1>📁 Criar novo projeto</h1>
                        <p class="suave">Cada projeto possui seu próprio painel de gerenciamento, marcos, quadro Kanban, histórico, chat e membros isolados.</p>
                        <?= csrf_campo() ?>
                        <input type="hidden" name="acao" value="criar_projeto">

                        <label>Nome do projeto
                            <input type="text" name="nome" required maxlength="80" placeholder="Ex: GS Group v2, App Mobile, Lançamento Q1...">
                        </label>
                        <label>Descrição / Objetivo <small class="suave">(opcional)</small>
                            <textarea name="descricao" rows="2" maxlength="240" placeholder="Escopo e objetivo principal deste projeto..."></textarea>
                        </label>
                        <div class="quadro-form-grid">
                            <label>Status inicial
                                <select name="status">
                                    <?php foreach (STATUS_PROJETO as $sk => $sv): ?>
                                        <option value="<?= e($sk) ?>"><?= $sv['icone'] ?> <?= e($sv['nome']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>Prioridade
                                <select name="prioridade">
                                    <option value="baixa">⚪ Baixa</option>
                                    <option value="normal" selected>🔵 Normal</option>
                                    <option value="alta">🔴 Alta</option>
                                </select>
                            </label>
                            <label>Prazo <small class="suave">(opcional)</small>
                                <input type="date" name="prazo">
                            </label>
                            <label>Orçamento (R$) <small class="suave">(opcional)</small>
                                <input type="text" name="orcamento" placeholder="0,00" inputmode="decimal">
                            </label>
                        </div>
                        <fieldset class="cores">
                            <legend>Cor do projeto</legend>
                            <?php foreach ($coresProj as $i => $c): ?>
                                <label class="cor-opcao">
                                    <input type="radio" name="cor" value="<?= $c ?>" <?= $i === 0 ? 'checked' : '' ?>>
                                    <span style="background: <?= $c ?>"></span>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                        <div class="acoes">
                            <?php if ($meusProjetosTodos || $projetosConvidadosTodos): ?>
                                <a class="botao secundario" href="projetos.php?hub=1">Cancelar</a>
                            <?php endif; ?>
                            <button type="submit">📁 Criar projeto</button>
                        </div>
                    </form>
                </div>

            <?php elseif ($modoHub): ?>
                <!-- ===== Hub: Visão Geral de Projetos ===== -->
                <div class="notas-inicio">
                    <div class="notas-inicio-topo">
                        <div>
                            <h1>📁 Hub de Projetos</h1>
                            <p class="suave">Gerencie cada projeto individualmente. Selecione um projeto abaixo para abrir o gerenciamento, quadro, marcos e chat.</p>
                        </div>
                        <div class="acoes">
                            <a class="botao" href="projetos.php?nova=1">➕ Novo projeto</a>
                        </div>
                    </div>

                    <?php if ($todosProjetosHub): ?>
                        <div class="proj-hub-grid">
                            <?php foreach ($todosProjetosHub as $ph):
                                $totP = (int) ($ph['qtd_total_tasks'] ?? 0);
                                $feiP = (int) ($ph['qtd_feitos'] ?? 0);
                                $pctP = $totP > 0 ? round(($feiP / $totP) * 100) : 0;
                                $stP  = $ph['status'] ?? 'ativo';
                                $prP  = $ph['prioridade'] ?? 'normal';
                            ?>
                                <a class="card proj-hub-card" href="projetos.php?projeto=<?= (int) $ph['id'] ?>" style="border-top: 4px solid <?= e(cor_valida($ph['cor'])) ?>">
                                    <div class="proj-hub-topo">
                                        <h3><?= e($ph['nome']) ?></h3>
                                        <?= selo_status_projeto($stP) ?>
                                    </div>
                                    <?php if (!empty($ph['descricao'])): ?>
                                        <p class="suave" style="font-size:.86rem; line-height:1.45"><?= e($ph['descricao']) ?></p>
                                    <?php endif; ?>
                                    <div class="proj-hub-prog">
                                        <div class="proj-hub-prog-label">
                                            <span>Progresso</span>
                                            <strong><?= $pctP ?>%</strong>
                                        </div>
                                        <div class="hist-prog-track"><span style="width: <?= $pctP ?>%"></span></div>
                                    </div>
                                    <div class="proj-hub-meta">
                                        <span><?= $prioLabels[$prP] ?? '🔵 Normal' ?></span>
                                        <span>📋 <?= (int) $ph['qtd_abertos'] ?> aberta(s)</span>
                                        <span>👥 <?= (int) $ph['qtd_membros'] ?></span>
                                        <?php if (!empty($ph['prazo'])): ?>
                                            <span>📅 <?= date('d/m/Y', strtotime($ph['prazo'])) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="nota-vazio-box">
                            <div style="font-size:2.4rem">📁</div>
                            <p><strong>Nenhum projeto encontrado neste filtro.</strong></p>
                            <a class="botao" href="projetos.php?nova=1">➕ Criar novo projeto</a>
                        </div>
                    <?php endif; ?>
                </div>

            <?php else: ?>
                <!-- Cabeçalho do Projeto -->
                <div class="sala-topo" style="border-top: 4px solid <?= e(cor_valida($projAtual['cor'])) ?>">
                    <div class="sala-topo-info">
                        <div class="sala-titulo-linha">
                            <h1><?= e($projAtual['nome']) ?></h1>
                            <?= selo_status_projeto($projAtual['status'] ?? 'ativo') ?>
                            <?= selo_papel($meuPapel) ?>
                        </div>
                        <?php if ($projAtual['descricao'] !== ''): ?>
                            <p class="suave" style="font-size: .9rem"><?= e($projAtual['descricao']) ?></p>
                        <?php endif; ?>
                    </div>

                    <div class="sala-topo-acoes">
                        <button type="button" class="btn-vistos" id="btn-vistos-sala" title="Ver quem está trabalhando online neste projeto agora">
                            🟢 <span id="qtd-online-sala"><?= count($visualizacoesProj) ?></span>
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
                            <a href="projetos.php?projeto=<?= (int) $projAtual['id'] ?>&amp;aba=gerenciamento" class="<?= $aba === 'gerenciamento' ? 'ativo' : '' ?>">📊 Gerenciamento</a>
                            <a href="projetos.php?projeto=<?= (int) $projAtual['id'] ?>&amp;aba=servidor" class="<?= $aba === 'servidor' ? 'ativo' : '' ?>">🖥️ Servidor<?= $servidorLinkado ? ' <span class="srv-link-dot" title="Servidor linkado"></span>' : '' ?></a>
                            <a href="projetos.php?projeto=<?= (int) $projAtual['id'] ?>&amp;aba=quadro" class="<?= $aba === 'quadro' ? 'ativo' : '' ?>">📋 Quadro</a>
                            <a href="projetos.php?projeto=<?= (int) $projAtual['id'] ?>&amp;aba=terminais" class="<?= $aba === 'terminais' ? 'ativo' : '' ?>">💻 Terminais<?php if ($qtdTerminaisProj > 0): ?> (<?= $qtdTerminaisProj ?>)<?php endif; ?></a>
                            <a href="projetos.php?projeto=<?= (int) $projAtual['id'] ?>&amp;aba=historico" class="<?= $aba === 'historico' ? 'ativo' : '' ?>">📜 Histórico (<?= count($historicoProgresso) ?>)</a>
                            <a href="projetos.php?projeto=<?= (int) $projAtual['id'] ?>&amp;aba=chat" class="<?= $aba === 'chat' ? 'ativo' : '' ?>">💬 Chat <span id="chat-badge" class="badge-alerta" hidden></span></a>
                            <a href="projetos.php?projeto=<?= (int) $projAtual['id'] ?>&amp;aba=membros" class="<?= $aba === 'membros' ? 'ativo' : '' ?>">👥 Membros (<?= count($membros) ?>)</a>
                        </div>

                        <?php if ($meuPapel === 'dono'): ?>
                            <form method="post" onsubmit="return confirm('Excluir o projeto &quot;<?= e($projAtual['nome']) ?>&quot; e todos os seus marcos, tarefas e mensagens?')">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="excluir_projeto">
                                <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
                                <button type="submit" class="botao secundario" style="padding: 7px 12px; font-size: .85rem" title="Excluir projeto">🗑️</button>
                            </form>
                        <?php else: ?>
                            <form method="post" onsubmit="return confirm('Sair deste projeto? Você precisará de um novo convite para voltar.')">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="sair_projeto">
                                <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
                                <button type="submit" class="botao secundario" style="padding: 7px 12px; font-size: .85rem">🚪 Sair</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <div id="sync-banner" class="sync-banner" hidden>
                    <span>🔄 Um colega atualizou o quadro deste projeto.</span>
                    <button type="button" onclick="location.reload()">Atualizar</button>
                </div>

                <?php if ($aba === 'gerenciamento'): ?>
                    <!-- ===== Aba: Gerenciamento por Projeto ===== -->
                    <div class="notas-inicio">
                        <!-- 4 KPIs do projeto -->
                        <section class="proj-kpis">
                            <article class="card kpi-card kpi-saldo-pos">
                                <span class="kpi-label">📈 Progresso do projeto</span>
                                <strong class="kpi-valor"><?= $pctGeral ?>%</strong>
                                <span class="kpi-sub"><?= $totalFeitas ?> de <?= $totalTasks ?> atividade(s) concluídas</span>
                            </article>
                            <article class="card kpi-card <?= $qtdAtrasadas > 0 ? 'kpi-desp' : 'kpi-fixo' ?>">
                                <span class="kpi-label">📋 Atividades ativas</span>
                                <strong class="kpi-valor"><?= $qtdAtivas ?></strong>
                                <span class="kpi-sub"><?= $qtdAtrasadas > 0 ? "⚠️ {$qtdAtrasadas} atrasada(s)" : "📌 {$qtdFazer} a fazer · ⚡ {$qtdAndamento} em andamento" ?></span>
                            </article>
                            <article class="card kpi-card kpi-rec">
                                <span class="kpi-label">🏁 Marcos / Entregas</span>
                                <strong class="kpi-valor"><?= $qtdMarcosOk ?> / <?= $qtdMarcosTot ?></strong>
                                <span class="kpi-sub"><?= $qtdMarcosTot > 0 ? "{$pctMarcos}% dos marcos entregues" : 'Nenhum marco cadastrado' ?></span>
                            </article>
                            <article class="card kpi-card">
                                <span class="kpi-label">📅 Prazo & Prioridade</span>
                                <strong class="kpi-valor" style="font-size:1.22rem">
                                    <?= !empty($projAtual['prazo']) ? date('d/m/Y', strtotime($projAtual['prazo'])) : 'Sem prazo' ?>
                                </strong>
                                <span class="kpi-sub">
                                    <?= $prioLabels[$projAtual['prioridade'] ?? 'normal'] ?? '🔵 Normal' ?>
                                    <?php if ((float) ($projAtual['orcamento'] ?? 0) > 0): ?>
                                        · 💰 <?= brl_proj($projAtual['orcamento']) ?>
                                    <?php endif; ?>
                                </span>
                            </article>
                        </section>

                        <!-- Barra geral de progresso -->
                        <section class="card hist-resumo-card">
                            <div class="admin-topo">
                                <div>
                                    <h2>📊 Saúde do Projeto · <?= e($projAtual['nome']) ?></h2>
                                    <p class="suave" style="font-size:.86rem">Gerenciamento isolado deste projeto: acompanhe o andamento, entregas e carga da equipe.</p>
                                </div>
                                <div class="hist-stats-pills">
                                    <span class="pill">📌 A fazer: <strong><?= $qtdFazer ?></strong></span>
                                    <span class="pill">⚡ Andamento: <strong><?= $qtdAndamento ?></strong></span>
                                    <span class="pill ok-pill">✅ Concluídas: <strong><?= $qtdConcluido ?></strong></span>
                                    <span class="pill ok-pill">🔍 Aprovadas: <strong><?= $qtdAprovadas ?></strong></span>
                                </div>
                            </div>
                            <div class="hist-prog-track" title="<?= $pctGeral ?>% concluído">
                                <span style="width: <?= $pctGeral ?>%"></span>
                            </div>
                        </section>

                        <!-- Grade 2 colunas: Marcos/Entregas + Carga por Membro -->
                        <div class="proj-gerenc-grid">
                            <!-- Marcos / Entregas -->
                            <section class="card">
                                <div class="admin-topo">
                                    <div>
                                        <h2>🏁 Marcos & Entregas</h2>
                                        <p class="suave" style="font-size:.84rem">Etapas-chave deste projeto.</p>
                                    </div>
                                    <span class="pill"><?= $qtdMarcosOk ?>/<?= $qtdMarcosTot ?> concluídos</span>
                                </div>

                                <?php if ($meuNivel >= 3): ?>
                                    <details class="fixo-retratil" <?= !$marcosProjeto ? 'open' : '' ?>>
                                        <summary class="quadro-form-summary">➕ Adicionar marco / entrega</summary>
                                        <form method="post" class="fixo-form-simples">
                                            <?= csrf_campo() ?>
                                            <input type="hidden" name="acao" value="criar_marco">
                                            <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
                                            <div class="quadro-form-grid">
                                                <label>Título do marco
                                                    <input type="text" name="titulo" required maxlength="120" placeholder="Ex: Entrega da v1.0, Revisão de Design...">
                                                </label>
                                                <label>Prazo <small class="suave">(opcional)</small>
                                                    <input type="date" name="prazo">
                                                </label>
                                            </div>
                                            <label>Descrição <small class="suave">(opcional)</small>
                                                <input type="text" name="descricao" maxlength="300" placeholder="Critérios de entrega ou observações...">
                                            </label>
                                            <div class="acoes">
                                                <button type="submit">💾 Salvar marco</button>
                                            </div>
                                        </form>
                                    </details>
                                <?php endif; ?>

                                <?php if ($marcosProjeto): ?>
                                    <div class="marcos-lista">
                                        <?php foreach ($marcosProjeto as $mc):
                                            $mcOk  = !empty($mc['concluido']);
                                            $mcAtr = !$mcOk && $mc['prazo'] !== '' && $mc['prazo'] < $hoje;
                                        ?>
                                            <div class="marco-item<?= $mcOk ? ' marco-concluido' : '' ?><?= $mcAtr ? ' atrasado' : '' ?>">
                                                <?php if ($meuNivel >= 2): ?>
                                                    <form method="post" style="margin:0">
                                                        <?= csrf_campo() ?>
                                                        <input type="hidden" name="acao" value="alternar_marco">
                                                        <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
                                                        <input type="hidden" name="marco_id" value="<?= (int) $mc['id'] ?>">
                                                        <button type="submit" class="check-btn" title="<?= $mcOk ? 'Reabrir marco' : 'Marcar como concluído' ?>"><?= $mcOk ? '✅' : '⬜' ?></button>
                                                    </form>
                                                <?php else: ?>
                                                    <span><?= $mcOk ? '✅' : '⬜' ?></span>
                                                <?php endif; ?>

                                                <div class="marco-corpo">
                                                    <strong><?= e($mc['titulo']) ?></strong>
                                                    <?php if ($mc['descricao'] !== ''): ?>
                                                        <span class="suave" style="font-size:.82rem"><?= e($mc['descricao']) ?></span>
                                                    <?php endif; ?>
                                                    <div class="suave" style="font-size:.76rem">
                                                        <?php if ($mc['prazo'] !== ''): ?>
                                                            <span class="<?= $mcAtr ? 'val-neg' : '' ?>">📅 <?= date('d/m/Y', strtotime($mc['prazo'])) ?><?= $mcAtr ? ' (Atrasado)' : '' ?></span> ·
                                                        <?php endif; ?>
                                                        por <?= e($mc['autor_nome'] ?: 'Equipe') ?>
                                                    </div>
                                                </div>

                                                <?php if ($meuNivel >= 3): ?>
                                                    <form method="post" style="margin:0" onsubmit="return confirm('Excluir este marco?')">
                                                        <?= csrf_campo() ?>
                                                        <input type="hidden" name="acao" value="excluir_marco">
                                                        <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
                                                        <input type="hidden" name="marco_id" value="<?= (int) $mc['id'] ?>">
                                                        <button type="submit" class="mini" title="Excluir marco">🗑️</button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <p class="suave" style="font-size:.88rem; text-align:center; padding:18px 0">Nenhum marco definido ainda para este projeto.</p>
                                <?php endif; ?>
                            </section>

                            <!-- Carga de trabalho por responsável -->
                            <section class="card">
                                <div class="admin-topo">
                                    <div>
                                        <h2>👥 Carga da Equipe</h2>
                                        <p class="suave" style="font-size:.84rem">Distribuição de atividades por membro neste projeto.</p>
                                    </div>
                                    <a class="botao secundario" href="projetos.php?projeto=<?= (int) $projAtual['id'] ?>&amp;aba=quadro" style="padding:6px 12px; font-size:.8rem">Abrir Quadro →</a>
                                </div>

                                <div class="carga-lista">
                                    <?php foreach ($cargaPorMembro as $cm):
                                        $totMb = $cm['abertas'] + $cm['concluidas'];
                                        $pctMb = $totMb > 0 ? round(($cm['concluidas'] / $totMb) * 100) : 0;
                                    ?>
                                        <div class="carga-row">
                                            <div class="carga-row-topo">
                                                <div class="amigo-esq">
                                                    <?= avatar_html($cm['membro'], 'mini-av') ?>
                                                    <strong><?= e($cm['membro']['nome']) ?></strong>
                                                    <?= selo_papel($cm['membro']['permissao']) ?>
                                                </div>
                                                <span class="suave" style="font-size:.8rem">
                                                    <?= $cm['abertas'] ?> ativa(s) · <?= $cm['concluidas'] ?> feita(s)
                                                    <?php if ($cm['atrasadas'] > 0): ?>
                                                        · <strong class="val-neg">⚠️ <?= $cm['atrasadas'] ?></strong>
                                                    <?php endif; ?>
                                                </span>
                                            </div>
                                            <div class="carga-bar" title="<?= $pctMb ?>% concluído">
                                                <span style="width: <?= $pctMb ?>%"></span>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <?php if ($financeiroProj !== null): ?>
                                    <div style="margin-top:12px; padding-top:14px; border-top:1px solid var(--borda)">
                                        <div class="admin-topo" style="margin-bottom:10px">
                                            <h3 style="font-size:.95rem">💰 Financeiro do Projeto</h3>
                                            <?php if (pode($usuario, 'acesso_contabil')): ?>
                                                <a class="mini-link" href="contabil.php?projeto=<?= (int) $projAtual['id'] ?>">Abrir Contábil do Projeto →</a>
                                            <?php endif; ?>
                                        </div>
                                        <div class="home-mini-kpis">
                                            <div class="home-kpi">
                                                <span>Orçamento</span>
                                                <strong><?= brl_proj($projAtual['orcamento'] ?? 0) ?></strong>
                                            </div>
                                            <div class="home-kpi">
                                                <span>Receitas</span>
                                                <strong class="val-pos"><?= brl_proj($financeiroProj['receitas']) ?></strong>
                                            </div>
                                            <div class="home-kpi">
                                                <span>Despesas</span>
                                                <strong class="val-neg"><?= brl_proj($financeiroProj['despesas']) ?></strong>
                                            </div>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </section>
                        </div>

                        <!-- Configurações do Projeto (Dono e Gerente) -->
                        <?php if ($meuNivel >= 4): ?>
                            <form class="card" method="post">
                                <h2>⚙️ Configurações & Metadados do Projeto</h2>
                                <p class="suave" style="font-size:.86rem">Altere o status, prazo, prioridade, orçamento ou identidade visual apenas deste projeto.</p>
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="atualizar_projeto">
                                <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">

                                <div class="quadro-form-grid">
                                    <label>Nome do projeto
                                        <input type="text" name="nome" required maxlength="80" value="<?= e($projAtual['nome']) ?>">
                                    </label>
                                    <label>Status
                                        <select name="status">
                                            <?php $stCur = $projAtual['status'] ?? 'ativo'; ?>
                                            <?php foreach (STATUS_PROJETO as $sk => $sv): ?>
                                                <option value="<?= e($sk) ?>" <?= $stCur === $sk ? 'selected' : '' ?>><?= $sv['icone'] ?> <?= e($sv['nome']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <label>Prioridade
                                        <select name="prioridade">
                                            <?php $prCur = $projAtual['prioridade'] ?? 'normal'; ?>
                                            <option value="baixa"  <?= $prCur === 'baixa'  ? 'selected' : '' ?>>⚪ Baixa</option>
                                            <option value="normal" <?= $prCur === 'normal' ? 'selected' : '' ?>>🔵 Normal</option>
                                            <option value="alta"   <?= $prCur === 'alta'   ? 'selected' : '' ?>>🔴 Alta</option>
                                        </select>
                                    </label>
                                    <label>Prazo de entrega
                                        <input type="date" name="prazo" value="<?= e($projAtual['prazo'] ?? '') ?>">
                                    </label>
                                    <label>Orçamento (R$)
                                        <input type="text" name="orcamento" value="<?= number_format((float) ($projAtual['orcamento'] ?? 0), 2, ',', '.') ?>" inputmode="decimal">
                                    </label>
                                </div>

                                <label>Descrição
                                    <textarea name="descricao" rows="2" maxlength="240"><?= e($projAtual['descricao']) ?></textarea>
                                </label>

                                <fieldset class="cores">
                                    <legend>Cor do projeto</legend>
                                    <?php foreach ($coresProj as $c): ?>
                                        <label class="cor-opcao">
                                            <input type="radio" name="cor" value="<?= $c ?>" <?= strcasecmp($c, cor_valida($projAtual['cor'])) === 0 ? 'checked' : '' ?>>
                                            <span style="background: <?= $c ?>"></span>
                                        </label>
                                    <?php endforeach; ?>
                                </fieldset>

                                <div class="acoes">
                                    <button type="submit">💾 Salvar configurações do projeto</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>

                <?php elseif ($aba === 'servidor'):
                    $podeExecSrv = tem_cargo($usuario, 'admin') || $meuNivel >= 3;
                    $podeCfgSrv  = tem_cargo($usuario, 'admin') || $meuNivel >= 4;
                    $srvCfg = $servidorLinkado ?: [
                        'nome' => '', 'tipo' => 'minecraft', 'host' => '', 'porta' => 25565,
                        'rcon_porta' => '', 'status_url' => '', 'acao_url' => '', 'capacidade_manual' => ''
                    ];
                ?>
                    <!-- ===== Aba: Painel Administrativo & Monitoramento de Servidor do Projeto ===== -->
                    <div class="notas-inicio">
                        <!-- Barra de status e telemetria -->
                        <section class="card srv-hero-card">
                            <div class="admin-topo">
                                <div>
                                    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap">
                                        <h2>🖥️ Painel Administrativo do Servidor</h2>
                                        <span id="srv-live-badge" class="term-srv-pill parado">⏳ Verificando...</span>
                                        <span id="srv-tipo-pill" class="pill" style="font-size:.74rem" hidden></span>
                                    </div>
                                    <p class="suave" style="font-size:.86rem; margin-top:4px" id="srv-subtitulo">
                                        <?= $servidorLinkado
                                            ? ('Servidor linkado: <strong>' . e($servidorLinkado['nome'] ?: ($servidorLinkado['host'] . ($servidorLinkado['porta'] ? ':' . $servidorLinkado['porta'] : ''))) . '</strong>')
                                            : 'Vincule o servidor deste projeto (jogo, API ou VPS) abaixo para monitorar status, jogadores, capacidade e enviar alterações.' ?>
                                    </p>
                                </div>
                                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap">
                                    <label class="check" style="padding:0; font-size:.8rem; color:var(--texto-suave)">
                                        <input type="checkbox" id="srv-auto-refresh" checked> Auto (15s)
                                    </label>
                                    <button type="button" id="btn-srv-refresh" class="botao secundario" style="padding:7px 14px; font-size:.84rem">🔄 Atualizar agora</button>
                                </div>
                            </div>
                        </section>

                        <!-- 4 KPIs de Telemetria em Tempo Real -->
                        <section class="proj-kpis" id="srv-kpis-wrap" <?= $servidorLinkado ? '' : 'hidden' ?>>
                            <article class="card kpi-card" id="kpi-srv-status-card">
                                <span class="kpi-label">📡 Status do Servidor</span>
                                <strong class="kpi-valor" id="kpi-srv-status">—</strong>
                                <span class="kpi-sub" id="kpi-srv-verif">Aguardando leitura...</span>
                            </article>
                            <article class="card kpi-card kpi-saldo-pos">
                                <span class="kpi-label">👥 Jogadores / Capacidade</span>
                                <strong class="kpi-valor" id="kpi-srv-players">—</strong>
                                <div class="srv-occ-bar"><span id="kpi-srv-occ-fill" style="width:0%"></span></div>
                                <span class="kpi-sub" id="kpi-srv-occ-txt">Ocupação: —</span>
                            </article>
                            <article class="card kpi-card kpi-fixo">
                                <span class="kpi-label">⚡ Latência (Ping)</span>
                                <strong class="kpi-valor" id="kpi-srv-ping">—</strong>
                                <span class="kpi-sub" id="kpi-srv-endpoint"><?= $servidorLinkado ? e($servidorLinkado['host'] . ($servidorLinkado['porta'] ? ':' . $servidorLinkado['porta'] : '')) : '' ?></span>
                            </article>
                            <article class="card kpi-card">
                                <span class="kpi-label">🧩 Versão / Mapa / Info</span>
                                <strong class="kpi-valor" style="font-size:1.08rem" id="kpi-srv-info">—</strong>
                                <span class="kpi-sub" id="kpi-srv-extra">—</span>
                            </article>
                        </section>

                        <!-- Lista de Jogadores Online (exibida quando retornada pelo servidor) -->
                        <section class="card" id="srv-players-card" hidden>
                            <div class="admin-topo">
                                <h3 style="font-size:.96rem">🎮 Jogadores / Usuários Online Agora</h3>
                                <span class="pill" id="srv-players-count">0</span>
                            </div>
                            <div class="srv-players-chips" id="srv-players-chips"></div>
                        </section>

                        <!-- Controle Administrativo + Variáveis do Projeto -->
                        <div class="proj-gerenc-grid" id="srv-admin-grid" <?= $servidorLinkado ? '' : 'hidden' ?>>
                            <!-- Comandos & Ações Administrativas -->
                            <section class="card">
                                <div class="admin-topo">
                                    <div>
                                        <h2>🛠️ Controle Administrativo</h2>
                                        <p class="suave" style="font-size:.84rem">Envie comandos diretos (RCON) ou ações remotas (API/Webhook) para alterar o servidor deste projeto.</p>
                                    </div>
                                    <span class="pill" id="srv-canal-badge">—</span>
                                </div>

                                <?php if ($podeExecSrv): ?>
                                    <div class="srv-acoes-rapidas">
                                        <button type="button" class="botao secundario srv-quick-btn" data-acao-tipo="anuncio" data-prompt="Digite a mensagem para anunciar no servidor:">📢 Anunciar</button>
                                        <button type="button" class="botao secundario srv-quick-btn" data-acao-tipo="salvar" data-cmd="save-all">💾 Salvar / Backup</button>
                                        <button type="button" class="botao secundario srv-quick-btn" data-acao-tipo="listar" data-cmd="list">📋 Listar Online</button>
                                        <button type="button" class="botao secundario srv-quick-btn" data-acao-tipo="reiniciar" data-cmd="restart" data-confirm="Enviar solicitação de reinício/reload para o servidor linkado?">🔄 Reiniciar / Reload</button>
                                    </div>

                                    <form id="srv-cmd-form" class="srv-cmd-form" autocomplete="off">
                                        <input type="text" id="srv-cmd-input" maxlength="600" placeholder="Comando RCON ou instrução (ex: say Olá!, time set day, whitelist add Nome)..." required>
                                        <button type="submit" id="srv-cmd-btn">🚀 Enviar</button>
                                    </form>
                                    <pre id="srv-cmd-resp" class="term-entry-out" hidden></pre>
                                <?php else: ?>
                                    <p class="msg aviso">👀 Modo visualização: apenas Editores, Gerentes, Dono ou Administradores podem enviar comandos ao servidor.</p>
                                <?php endif; ?>

                                <!-- Histórico de Ações Administrativas -->
                                <div style="margin-top:8px">
                                    <h3 style="font-size:.88rem; margin-bottom:8px; color:var(--texto-suave)">📜 Últimas ações administrativas</h3>
                                    <div class="srv-logs-lista" id="srv-logs-lista">
                                        <p class="suave" style="font-size:.82rem">Nenhuma ação registrada ainda.</p>
                                    </div>
                                </div>
                            </section>

                            <!-- Variáveis & Configurações Remotas do Projeto -->
                            <section class="card">
                                <div class="admin-topo">
                                    <div>
                                        <h2>⚙️ Variáveis & Alterações do Projeto</h2>
                                        <p class="suave" style="font-size:.84rem">Armazene parâmetros do projeto (ex.: <code>max_players</code>, <code>motd</code>, <code>dificuldade</code>, <code>manutencao</code>) e sincronize com o servidor.</p>
                                    </div>
                                    <?php if ($podeExecSrv): ?>
                                        <button type="button" id="btn-srv-sync-cfg" class="botao" style="padding:6px 12px; font-size:.8rem">📤 Sincronizar</button>
                                    <?php endif; ?>
                                </div>

                                <?php if ($podeExecSrv): ?>
                                    <form id="srv-cfg-form" class="srv-cfg-form" autocomplete="off">
                                        <input type="text" id="srv-cfg-chave" maxlength="80" placeholder="Chave (ex: max_players)" required>
                                        <input type="text" id="srv-cfg-valor" maxlength="500" placeholder="Valor (ex: 50)" required>
                                        <button type="submit">＋ Salvar</button>
                                    </form>
                                <?php endif; ?>

                                <div id="srv-cfg-lista" class="srv-cfg-lista">
                                    <p class="suave" style="font-size:.84rem">Nenhuma variável configurada ainda.</p>
                                </div>
                            </section>
                        </div>

                        <!-- Configuração do Vínculo com o Servidor (Gerente, Dono, Admin) -->
                        <?php if ($podeCfgSrv): ?>
                            <details class="card quadro-form-box" id="srv-config-box" <?= !$servidorLinkado ? 'open' : '' ?>>
                                <summary class="quadro-form-summary">
                                    <?= $servidorLinkado ? '🔗 Editar conexão com o servidor linkado' : '🔗 Vincular servidor a este projeto' ?>
                                </summary>
                                <form id="srv-link-form" class="quadro-form" autocomplete="off">
                                    <div class="quadro-form-grid">
                                        <label>Nome do servidor
                                            <input type="text" name="nome" maxlength="100" placeholder="Ex: Servidor Principal Survival, API Produção..." value="<?= e($srvCfg['nome']) ?>">
                                        </label>
                                        <label>Tipo de conexão / protocolo
                                            <select name="tipo" id="srv-link-tipo">
                                                <option value="minecraft" <?= ($srvCfg['tipo'] ?? '') === 'minecraft' ? 'selected' : '' ?>>⛏️ Minecraft (Java SLP + RCON)</option>
                                                <option value="source"    <?= ($srvCfg['tipo'] ?? '') === 'source'    ? 'selected' : '' ?>>🎮 Source / Steam (CS2, Rust, ARK, GMod...)</option>
                                                <option value="fivem"     <?= ($srvCfg['tipo'] ?? '') === 'fivem'     ? 'selected' : '' ?>>🚗 FiveM / GTA RP (HTTP)</option>
                                                <option value="http_json" <?= ($srvCfg['tipo'] ?? '') === 'http_json' ? 'selected' : '' ?>>🌐 API HTTP / JSON (Servidor Próprio / Webhook)</option>
                                                <option value="tcp"       <?= ($srvCfg['tipo'] ?? '') === 'tcp'       ? 'selected' : '' ?>>📡 Ping TCP Genérico (Host + Porta)</option>
                                            </select>
                                        </label>
                                        <label>IP / Host do servidor
                                            <input type="text" name="host" maxlength="180" placeholder="Ex: 192.168.1.50 ou jogar.meuservidor.com" value="<?= e($srvCfg['host']) ?>">
                                        </label>
                                        <label>Porta principal
                                            <input type="number" name="porta" id="srv-link-porta" min="0" max="65535" placeholder="25565" value="<?= (int) ($srvCfg['porta'] ?? 0) ?: '' ?>">
                                        </label>
                                        <label>Capacidade manual <small class="suave">(opcional)</small>
                                            <input type="number" name="capacidade_manual" min="1" max="100000" placeholder="Auto" value="<?= e($srvCfg['capacidade_manual'] ?? '') ?>">
                                        </label>
                                    </div>

                                    <div class="quadro-form-grid">
                                        <label>Porta RCON <small class="suave">(jogos · ex: 25575)</small>
                                            <input type="number" name="rcon_porta" min="1" max="65535" placeholder="Opcional" value="<?= e($srvCfg['rcon_porta'] ?? '') ?>">
                                        </label>
                                        <label>Senha RCON <small class="suave">(deixe vazio para manter)</small>
                                            <input type="password" name="rcon_senha" placeholder="••••••••">
                                        </label>
                                        <label>URL de Status JSON <small class="suave">(API HTTP)</small>
                                            <input type="url" name="status_url" maxlength="400" placeholder="https://seu-servidor/api/status" value="<?= e($srvCfg['status_url'] ?? '') ?>">
                                        </label>
                                        <label>URL de Ação / Webhook <small class="suave">(POST alterações)</small>
                                            <input type="url" name="acao_url" maxlength="400" placeholder="https://seu-servidor/api/admin" value="<?= e($srvCfg['acao_url'] ?? '') ?>">
                                        </label>
                                        <label>Token Bearer / Segredo <small class="suave">(deixe vazio para manter)</small>
                                            <input type="password" name="api_token" placeholder="••••••••">
                                        </label>
                                    </div>

                                    <p class="suave" style="font-size:.8rem">
                                        💡 <strong>Dica:</strong> Para <strong>API HTTP / JSON</strong>, o endpoint de status pode retornar JSON como
                                        <code>{"online": true, "jogadores": 12, "capacidade": 50, "mapa": "Arena", "versao": "1.2", "cpu": "24%", "ram": "2.1 GB"}</code>.
                                        Para <strong>Minecraft</strong>, <strong>Source/Steam</strong> e <strong>FiveM</strong>, basta informar IP e Porta!
                                    </p>

                                    <div class="acoes">
                                        <?php if ($servidorLinkado): ?>
                                            <button type="button" id="btn-srv-desvincular" class="botao secundario" style="margin-right:auto">🔌 Desvincular servidor</button>
                                        <?php endif; ?>
                                        <button type="submit" id="btn-srv-salvar">💾 Salvar e testar conexão</button>
                                    </div>
                                </form>
                            </details>
                        <?php endif; ?>
                    </div>

                <?php elseif ($aba === 'terminais'):
                    $podeExecTerm = tem_cargo($usuario, 'admin') || $meuNivel >= 3;
                ?>
                    <!-- ===== Aba: Terminais Indexados & Servidor de Testes do Projeto ===== -->
                    <div class="notas-inicio">
                        <!-- Painel do Servidor de Testes -->
                        <section class="card term-srv-card">
                            <div class="admin-topo">
                                <div>
                                    <h2>🚀 Servidor de Testes & Workspace do Projeto</h2>
                                    <p class="suave" style="font-size:.85rem">
                                        Pasta isolada: <code id="term-ws-path">workspaces/projeto_<?= (int) $projAtual['id'] ?></code> ·
                                        <span id="term-srv-status" class="term-srv-pill parado">⚪ Servidor parado</span>
                                    </p>
                                </div>
                                <div class="term-srv-acoes">
                                    <?php if ($podeExecTerm): ?>
                                        <input type="number" id="term-srv-porta" min="9000" max="9999" placeholder="Porta auto" title="Porta opcional (9000-9999)" style="width:110px; padding:7px 10px; font-size:.82rem">
                                        <button type="button" id="btn-term-start-srv" class="botao" style="padding:7px 14px; font-size:.84rem">▶️ Iniciar servidor</button>
                                        <button type="button" id="btn-term-stop-srv" class="botao secundario" style="padding:7px 14px; font-size:.84rem" hidden>⏹️ Parar</button>
                                        <button type="button" id="btn-term-criar-index" class="botao secundario" style="padding:7px 12px; font-size:.82rem" title="Criar arquivo index.php de teste no workspace">📄 index.php teste</button>
                                    <?php endif; ?>
                                    <a id="btn-term-abrir-srv" href="#" target="_blank" rel="noopener" class="botao secundario" style="padding:7px 14px; font-size:.84rem" hidden>🌐 Abrir preview ↗</a>
                                </div>
                            </div>
                        </section>

                        <?php if (!$podeExecTerm): ?>
                            <p class="msg aviso">👀 Você está em modo <strong>somente leitura</strong> nos terminais deste projeto. Apenas <strong>Editores</strong>, <strong>Gerentes</strong>, <strong>Dono</strong> ou <strong>Administradores</strong> podem executar comandos ou iniciar o servidor de testes.</p>
                        <?php endif; ?>

                        <!-- Console com Abas de Terminais Indexados -->
                        <section class="term-shell-wrap">
                            <div class="term-tabs-bar">
                                <div class="term-tabs-list" id="term-tabs-list">
                                    <span class="suave" style="font-size:.82rem; padding:6px 10px">Carregando terminais...</span>
                                </div>
                                <div class="term-tabs-actions">
                                    <?php if ($podeExecTerm): ?>
                                        <button type="button" id="btn-term-novo" class="mini" title="Indexar novo terminal neste projeto">＋ Terminal</button>
                                        <button type="button" id="btn-term-renomear" class="mini" title="Renomear terminal atual">✏️</button>
                                        <button type="button" id="btn-term-limpar" class="mini" title="Limpar saída (Ctrl+L)">🧹 Limpar</button>
                                        <button type="button" id="btn-term-fechar" class="mini" title="Fechar terminal atual">🗑️</button>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <?php if ($podeExecTerm): ?>
                                <div class="term-quick-bar">
                                    <span class="suave" style="font-size:.74rem">Atalhos:</span>
                                    <button type="button" class="term-chip" data-cmd="ls -la">ls -la</button>
                                    <button type="button" class="term-chip" data-cmd="php -v">php -v</button>
                                    <button type="button" class="term-chip" data-cmd="pwd">pwd</button>
                                    <button type="button" class="term-chip" data-cmd="php -l index.php">php -l index.php</button>
                                    <button type="button" class="term-chip" data-cmd="mkdir -p src && ls -la">mkdir src</button>
                                </div>
                            <?php endif; ?>

                            <div class="term-output" id="term-output" aria-live="polite">
                                <div class="term-sys-line">Conectando aos terminais indexados do projeto...</div>
                            </div>

                            <?php if ($podeExecTerm): ?>
                                <form class="term-input-bar" id="term-form" autocomplete="off">
                                    <span class="term-prompt" id="term-prompt">gs@projeto:~$</span>
                                    <input type="text" id="term-cmd-input" maxlength="1000" placeholder="Digite um comando (ex: ls -la, php -v, php index.php, cd subpasta, clear)..." autofocus>
                                    <button type="submit" id="term-btn-run">Executar ↵</button>
                                </form>
                            <?php endif; ?>
                        </section>
                    </div>

                <?php elseif ($aba === 'chat'): ?>
                    <!-- ===== Aba: Chat em tempo real do projeto ===== -->
                    <div class="chat-wrap">
                        <div class="chat-mensagens" id="chat-mensagens">
                            <p class="suave" style="text-align: center; padding: 24px">Carregando mensagens...</p>
                        </div>
                        <form class="chat-form" id="chat-form">
                            <div id="mention-menu" class="mention-menu" hidden role="listbox" aria-label="Marcar usuário"></div>
                            <button type="button" id="btn-mention-at" class="chat-mention-btn" title="Marcar um usuário (@)">@</button>
                            <input type="text" id="chat-input" maxlength="1000" required autocomplete="off" placeholder="Escreva uma mensagem no projeto... Use @ para marcar alguém">
                            <button type="submit">Enviar ➤</button>
                        </form>
                    </div>

                <?php elseif ($aba === 'historico'):
                    $qtdAtivasHist = count($colunas['fazer']) + count($colunas['andamento']) + count($colunas['concluido']);
                    $totalTasksHist = $qtdAtivasHist + $qtdAprovadas;
                    $pctProgresso  = $totalTasksHist > 0 ? round(($qtdAprovadas / $totalTasksHist) * 100) : 0;
                ?>
                    <!-- ===== Aba: Histórico de Progresso ===== -->
                    <div class="notas-inicio">
                        <section class="card hist-resumo-card">
                            <div class="admin-topo">
                                <div>
                                    <h2>📜 Histórico de Progresso</h2>
                                    <p class="suave" style="font-size:.88rem">Atividades concluídas e aprovadas após inspeção neste projeto.</p>
                                </div>
                                <div class="hist-stats-pills">
                                    <span class="pill ok-pill">✅ Aprovadas: <strong><?= $qtdAprovadas ?></strong></span>
                                    <span class="pill">📋 No quadro: <strong><?= $qtdAtivasHist ?></strong></span>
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
                                                    <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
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
                                <h2>✉️ Convidar usuário para o projeto</h2>
                                <p class="suave" style="font-size: .9rem">Digite o <strong>nome de usuário</strong> ou <strong>e-mail</strong> de alguém cadastrado no GS Group e escolha a permissão neste projeto.</p>
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="convidar">
                                <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">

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
                            <h2>👥 Participantes do projeto (<?= count($membros) ?>)</h2>
                            <div class="tabela-wrap">
                                <table class="tabela">
                                    <thead>
                                        <tr><th>Usuário</th><th>E-mail</th><th>Permissão no projeto</th><th></th></tr>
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
                                                        <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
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
                                                    <form method="post" onsubmit="return confirm('Remover <?= e($mb['nome']) ?> deste projeto?')">
                                                        <?= csrf_campo() ?>
                                                        <input type="hidden" name="acao" value="remover_membro">
                                                        <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
                                                        <input type="hidden" name="usuario_id" value="<?= (int) $mb['id'] ?>">
                                                        <button type="submit" class="icone" title="Remover do projeto">🗑️</button>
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
                                                                <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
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
                    <!-- ===== Aba: Quadro Kanban do Projeto ===== -->
                    <div class="notas-inicio">
                        <?php if ($meuNivel >= 2): ?>
                            <details class="card quadro-form-box" <?= $editItem || (count($colunas['fazer']) + count($colunas['andamento']) + count($colunas['concluido']) === 0) ? 'open' : '' ?>>
                                <summary class="quadro-form-summary">
                                    <?= $editItem ? '✏️ Editando atividade do quadro' : '➕ Adicionar atividade no quadro do projeto' ?>
                                </summary>
                                <form method="post" class="quadro-form">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="acao" value="salvar_item">
                                    <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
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
                                            <a class="botao secundario" href="projetos.php?projeto=<?= (int) $projAtual['id'] ?>&amp;aba=quadro">Cancelar</a>
                                        <?php endif; ?>
                                        <button type="submit"><?= $editItem ? '💾 Salvar alterações' : '➕ Publicar no quadro' ?></button>
                                    </div>
                                </form>
                            </details>
                        <?php else: ?>
                            <p class="msg aviso">👀 Você está como <strong>Leitor</strong> neste projeto — pode acompanhar todo o quadro, mas apenas Colaboradores ou superiores podem criar/mover atividades.</p>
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
                                                                <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
                                                                <input type="hidden" name="item_id" value="<?= (int) $c['id'] ?>">
                                                                <input type="hidden" name="status" value="<?= $colInfo['ant'] ?>">
                                                                <button type="submit" class="mini" title="Mover para trás">◀</button>
                                                            </form>
                                                        <?php endif; ?>
                                                        <?php if ($podeEd && $colInfo['prox']): ?>
                                                            <form method="post">
                                                                <?= csrf_campo() ?>
                                                                <input type="hidden" name="acao" value="mover_item">
                                                                <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
                                                                <input type="hidden" name="item_id" value="<?= (int) $c['id'] ?>">
                                                                <input type="hidden" name="status" value="<?= $colInfo['prox'] ?>">
                                                                <button type="submit" class="mini" title="Avançar">▶</button>
                                                            </form>
                                                        <?php endif; ?>
                                                        <?php if ($podeEd): ?>
                                                            <a class="mini-link" href="projetos.php?projeto=<?= (int) $projAtual['id'] ?>&amp;aba=quadro&amp;editar_item=<?= (int) $c['id'] ?>" title="Editar">✏️</a>
                                                        <?php endif; ?>
                                                        <?php if ($podeEx): ?>
                                                            <form method="post" onsubmit="return confirm('Remover esta atividade do quadro?')">
                                                                <?= csrf_campo() ?>
                                                                <input type="hidden" name="acao" value="excluir_item">
                                                                <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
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
                                                                <input type="hidden" name="projeto_id" value="<?= (int) $projAtual['id'] ?>">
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

    <?php if ($projAtual): ?>
    <!-- Modal de visualizações (mensagens do chat e presença online no projeto) -->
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
        var salaId    = <?= (int) $projAtual['id'] ?>;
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
        }, $visualizacoesProj), JSON_UNESCAPED_UNICODE) ?>;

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
                    + (modo === 'sala' ? 'Ninguém trabalhando online neste projeto no momento.' : 'Nenhuma visualização registrada ainda.')
                    + '</p>';
            } else {
                vistosCorpo.innerHTML = '<div class="vistos-lista">' + lista.map(function (u) {
                    var detalhe = modo === 'chat'
                        ? (u.visto_em ? '✓✓ Visto em ' + esc(u.visto_em) : '✓✓ Visualizou')
                        : '🟢 Trabalhando online agora neste projeto';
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
                abrirModalVistos('🟢 Online neste projeto (' + visualizacoesSala.length + ')', visualizacoesSala, 'sala');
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

            var lista = [{ nome: 'todos', permissao: 'Notifica todos no projeto', todos: true }]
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
                    } else if (d.quadro_hash && d.quadro_hash !== hashAtual && (aba === 'quadro' || aba === 'gerenciamento') && syncBan) {
                        syncBan.hidden = false;
                    }

                    if (chatBox) {
                        if (ultimoId === 0) {
                            chatBox.innerHTML = d.mensagens.length
                                ? d.mensagens.map(renderMsg).join('')
                                : '<p class="suave" id="chat-vazio" style="text-align:center;padding:32px">Nenhuma mensagem ainda. Dê um oi para a equipe do projeto! 👋</p>';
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
                            abrirModalVistos('🟢 Online neste projeto (' + visualizacoesSala.length + ')', visualizacoesSala, 'sala');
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


        // ===== Motor do Painel Administrativo & Telemetria do Servidor Linkado =====
        if (aba === 'servidor') {
            var badgeEl     = document.getElementById('srv-live-badge');
            var tipoPillEl  = document.getElementById('srv-tipo-pill');
            var subEl       = document.getElementById('srv-subtitulo');
            var kpisWrap    = document.getElementById('srv-kpis-wrap');
            var adminGrid   = document.getElementById('srv-admin-grid');
            var kpiStCard   = document.getElementById('kpi-srv-status-card');
            var kpiStVal    = document.getElementById('kpi-srv-status');
            var kpiVerif    = document.getElementById('kpi-srv-verif');
            var kpiPlVal    = document.getElementById('kpi-srv-players');
            var kpiOccFill  = document.getElementById('kpi-srv-occ-fill');
            var kpiOccTxt   = document.getElementById('kpi-srv-occ-txt');
            var kpiPing     = document.getElementById('kpi-srv-ping');
            var kpiEndp     = document.getElementById('kpi-srv-endpoint');
            var kpiInfo     = document.getElementById('kpi-srv-info');
            var kpiExtra    = document.getElementById('kpi-srv-extra');
            var plCard      = document.getElementById('srv-players-card');
            var plCount     = document.getElementById('srv-players-count');
            var plChips     = document.getElementById('srv-players-chips');
            var canalBadge  = document.getElementById('srv-canal-badge');
            var logsLista   = document.getElementById('srv-logs-lista');
            var cfgLista    = document.getElementById('srv-cfg-lista');
            var btnRef      = document.getElementById('btn-srv-refresh');
            var chkAuto     = document.getElementById('srv-auto-refresh');
            var linkForm    = document.getElementById('srv-link-form');
            var linkTipo    = document.getElementById('srv-link-tipo');
            var linkPorta   = document.getElementById('srv-link-porta');
            var cmdForm     = document.getElementById('srv-cmd-form');
            var cmdInput    = document.getElementById('srv-cmd-input');
            var cmdResp     = document.getElementById('srv-cmd-resp');
            var cfgForm     = document.getElementById('srv-cfg-form');
            var btnSyncCfg  = document.getElementById('btn-srv-sync-cfg');
            var btnDesv     = document.getElementById('btn-srv-desvincular');

            var portasPadrao = { minecraft: 25565, source: 27015, fivem: 30120, http_json: 8080, tcp: 80 };
            if (linkTipo && linkPorta) {
                linkTipo.addEventListener('change', function () {
                    var p = portasPadrao[linkTipo.value];
                    if (p) linkPorta.placeholder = String(p);
                });
            }

            function postSrv(params) {
                var body = new URLSearchParams();
                body.set('csrf', csrf);
                body.set('projeto', String(salaId));
                Object.keys(params || {}).forEach(function (k) {
                    body.set(k, params[k] == null ? '' : String(params[k]));
                });
                return fetch('api_servidor_projeto.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: body
                }).then(function (r) { return r.json(); });
            }

            function renderPainelServidor(d) {
                if (!d) return;
                if (!d.vinculado) {
                    if (badgeEl) { badgeEl.className = 'term-srv-pill parado'; badgeEl.textContent = '🔌 Não vinculado'; }
                    if (tipoPillEl) tipoPillEl.hidden = true;
                    if (kpisWrap) kpisWrap.hidden = true;
                    if (adminGrid) adminGrid.hidden = true;
                    if (plCard) plCard.hidden = true;
                    return;
                }

                if (kpisWrap) kpisWrap.hidden = false;
                if (adminGrid) adminGrid.hidden = false;

                var srv = d.servidor || {};
                var tel = d.telemetria || {};
                var on  = !!tel.online;

                if (badgeEl) {
                    badgeEl.className = 'term-srv-pill ' + (on ? 'ativo' : 'parado');
                    badgeEl.textContent = on ? '🟢 Online' : '🔴 Offline';
                }
                if (tipoPillEl && srv.tipo_nome) {
                    tipoPillEl.textContent = srv.tipo_nome;
                    tipoPillEl.hidden = false;
                }
                if (subEl) {
                    var alvoTxt = srv.nome || (srv.host ? (srv.host + (srv.porta ? ':' + srv.porta : '')) : srv.status_url);
                    subEl.innerHTML = 'Servidor linkado: <strong>' + esc(alvoTxt) + '</strong>' + (tel.motd ? ' · ' + esc(tel.motd) : '');
                }

                if (kpiStCard) {
                    kpiStCard.classList.remove('kpi-rec', 'kpi-desp');
                    kpiStCard.classList.add(on ? 'kpi-rec' : 'kpi-desp');
                }
                if (kpiStVal) kpiStVal.textContent = on ? 'Online' : 'Offline';
                if (kpiVerif) kpiVerif.textContent = tel.erro ? tel.erro : ('Verificado às ' + (tel.verificado_em || '—'));

                var jog = tel.jogadores;
                var cap = tel.capacidade;
                if (kpiPlVal) {
                    if (jog != null && cap != null) kpiPlVal.textContent = jog + ' / ' + cap;
                    else if (jog != null) kpiPlVal.textContent = String(jog);
                    else if (cap != null) kpiPlVal.textContent = '0 / ' + cap;
                    else kpiPlVal.textContent = '—';
                }
                var pct = (jog != null && cap && cap > 0) ? Math.min(100, Math.round((jog / cap) * 100)) : 0;
                if (kpiOccFill) kpiOccFill.style.width = pct + '%';
                if (kpiOccTxt) {
                    kpiOccTxt.textContent = (jog != null && cap && cap > 0)
                        ? ('Ocupação: ' + pct + '% (' + Math.max(0, cap - jog) + ' vaga(s) livre(s))')
                        : 'Capacidade não informada pelo protocolo';
                }

                if (kpiPing) kpiPing.textContent = tel.ping_ms != null ? (tel.ping_ms + ' ms') : '—';
                if (kpiEndp) kpiEndp.textContent = srv.host ? (srv.host + (srv.porta ? ':' + srv.porta : '')) : (srv.status_url || '—');

                var infoParts = [];
                if (tel.versao) infoParts.push(tel.versao);
                if (tel.mapa)   infoParts.push('Mapa: ' + tel.mapa);
                if (kpiInfo) kpiInfo.textContent = infoParts.length ? infoParts.join(' · ') : (on ? 'Respondendo' : 'Indisponível');

                var extraParts = [];
                if (tel.cpu)    extraParts.push('CPU: ' + tel.cpu);
                if (tel.ram)    extraParts.push('RAM: ' + tel.ram);
                if (tel.uptime) extraParts.push('Uptime: ' + tel.uptime);
                if (kpiExtra) kpiExtra.textContent = extraParts.length ? extraParts.join(' · ') : (srv.tipo_nome || '—');

                if (plCard && plChips && plCount) {
                    var listaPl = Array.isArray(tel.lista_jogadores) ? tel.lista_jogadores : [];
                    if (listaPl.length) {
                        plCard.hidden = false;
                        plCount.textContent = listaPl.length + ' listado(s)';
                        plChips.innerHTML = listaPl.map(function (nm) {
                            return '<span class="pill">👤 ' + esc(nm) + '</span>';
                        }).join('');
                    } else {
                        plCard.hidden = true;
                    }
                }

                if (canalBadge) {
                    var canais = [];
                    if (srv.tem_rcon) canais.push('RCON :' + srv.rcon_porta);
                    if (srv.acao_url) canais.push('HTTP API');
                    canalBadge.textContent = canais.length ? ('🔌 ' + canais.join(' + ')) : '👀 Somente leitura';
                }

                if (cfgLista) {
                    var cfgs = Array.isArray(d.configs) ? d.configs : [];
                    if (!cfgs.length) {
                        cfgLista.innerHTML = '<p class="suave" style="font-size:.84rem">Nenhuma variável configurada ainda.</p>';
                    } else {
                        cfgLista.innerHTML = cfgs.map(function (c) {
                            return '<div class="srv-cfg-item">'
                                 + '<code>' + esc(c.chave) + '</code>'
                                 + '<span class="srv-cfg-val">' + esc(c.valor) + '</span>'
                                 + (d.pode_executar ? '<button type="button" class="mini btn-del-cfg" data-chave="' + esc(c.chave) + '" title="Remover">✕</button>' : '')
                                 + '</div>';
                        }).join('');
                    }
                }

                if (logsLista) {
                    var logs = Array.isArray(d.logs) ? d.logs : [];
                    if (!logs.length) {
                        logsLista.innerHTML = '<p class="suave" style="font-size:.82rem">Nenhuma ação registrada ainda.</p>';
                    } else {
                        logsLista.innerHTML = logs.map(function (l) {
                            return '<div class="srv-log-item">'
                                 + '<div class="srv-log-topo">'
                                 +   '<span class="term-exit ' + (l.sucesso ? 'ok' : 'err') + '">' + esc(l.acao) + '</span>'
                                 +   '<strong>' + esc(l.autor) + '</strong>'
                                 +   (l.comando ? '<code>' + esc(l.comando) + '</code>' : '')
                                 +   '<span class="suave" style="margin-left:auto;font-size:.74rem">' + esc(l.hora) + '</span>'
                                 + '</div>'
                                 + (l.resposta ? '<div class="srv-log-resp">' + esc(l.resposta) + '</div>' : '')
                                 + '</div>';
                        }).join('');
                    }
                }
            }

            function carregarPainelServidor() {
                if (btnRef) { btnRef.disabled = true; btnRef.textContent = '⏳ Atualizando...'; }
                return fetch('api_servidor_projeto.php?projeto=' + salaId, { credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (d) { renderPainelServidor(d); })
                    .catch(function () {})
                    .finally(function () {
                        if (btnRef) { btnRef.disabled = false; btnRef.textContent = '🔄 Atualizar agora'; }
                    });
            }

            if (btnRef) btnRef.addEventListener('click', carregarPainelServidor);

            if (linkForm) {
                linkForm.addEventListener('submit', function (e) {
                    e.preventDefault();
                    var fd = new FormData(linkForm);
                    var params = { acao: 'salvar_servidor' };
                    fd.forEach(function (v, k) { params[k] = v; });
                    var btnS = document.getElementById('btn-srv-salvar');
                    if (btnS) { btnS.disabled = true; btnS.textContent = '⏳ Testando...'; }
                    postSrv(params).then(function (res) {
                        if (res && res.erro) { alert(res.erro); return; }
                        var det = document.getElementById('srv-config-box');
                        if (det) det.open = false;
                        carregarPainelServidor();
                    }).finally(function () {
                        if (btnS) { btnS.disabled = false; btnS.textContent = '💾 Salvar e testar conexão'; }
                    });
                });
            }

            if (btnDesv) {
                btnDesv.addEventListener('click', function () {
                    if (!confirm('Desvincular o servidor deste projeto?')) return;
                    postSrv({ acao: 'desvincular_servidor' }).then(function () {
                        location.reload();
                    });
                });
            }

            function dispararComandoSrv(tipoAcao, comando) {
                if (cmdResp) { cmdResp.hidden = false; cmdResp.textContent = '⏳ Enviando ao servidor...'; }
                postSrv({ acao: 'enviar_comando', tipo_acao: tipoAcao, comando: comando }).then(function (res) {
                    if (cmdResp) {
                        cmdResp.hidden = false;
                        cmdResp.textContent = (res && res.erro)
                            ? ('⚠️ ' + res.erro)
                            : ('[' + (res.canal || 'Servidor') + '] ' + (res.resposta || 'OK'));
                    }
                    carregarPainelServidor();
                });
            }

            if (cmdForm && cmdInput) {
                cmdForm.addEventListener('submit', function (e) {
                    e.preventDefault();
                    var c = cmdInput.value.trim();
                    if (!c) return;
                    cmdInput.value = '';
                    dispararComandoSrv('comando', c);
                });
            }

            document.querySelectorAll('.srv-quick-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var tp = btn.dataset.acaoTipo || 'comando';
                    var cmd = btn.dataset.cmd || '';
                    if (btn.dataset.confirm && !confirm(btn.dataset.confirm)) return;
                    if (btn.dataset.prompt) {
                        var msg = prompt(btn.dataset.prompt);
                        if (!msg || !msg.trim()) return;
                        cmd = 'say ' + msg.trim();
                    }
                    dispararComandoSrv(tp, cmd);
                });
            });

            if (cfgForm) {
                cfgForm.addEventListener('submit', function (e) {
                    e.preventDefault();
                    var ch = document.getElementById('srv-cfg-chave');
                    var vl = document.getElementById('srv-cfg-valor');
                    if (!ch || !vl) return;
                    postSrv({ acao: 'salvar_config', chave: ch.value.trim(), valor: vl.value.trim() }).then(function (res) {
                        if (res && res.erro) { alert(res.erro); return; }
                        ch.value = ''; vl.value = '';
                        carregarPainelServidor();
                    });
                });
            }

            if (cfgLista) {
                cfgLista.addEventListener('click', function (e) {
                    var b = e.target.closest('.btn-del-cfg');
                    if (!b) return;
                    postSrv({ acao: 'excluir_config', chave: b.dataset.chave }).then(function () {
                        carregarPainelServidor();
                    });
                });
            }

            if (btnSyncCfg) {
                btnSyncCfg.addEventListener('click', function () {
                    btnSyncCfg.disabled = true;
                    btnSyncCfg.textContent = '⏳ Enviando...';
                    postSrv({ acao: 'sincronizar_configs' }).then(function (res) {
                        if (res && res.erro) alert(res.erro);
                        else if (res && res.resposta) alert(res.resposta);
                        carregarPainelServidor();
                    }).finally(function () {
                        btnSyncCfg.disabled = false;
                        btnSyncCfg.textContent = '📤 Sincronizar';
                    });
                });
            }

            carregarPainelServidor();
            setInterval(function () {
                if (!document.hidden && (!chkAuto || chkAuto.checked)) {
                    carregarPainelServidor();
                }
            }, 15000);
        }

        // ===== Motor de Terminais Indexados & Servidor de Testes do Projeto =====
        if (aba === 'terminais') {
            var termTabsEl   = document.getElementById('term-tabs-list');
            var termOutEl    = document.getElementById('term-output');
            var termFormEl   = document.getElementById('term-form');
            var termInputEl  = document.getElementById('term-cmd-input');
            var termPromptEl = document.getElementById('term-prompt');
            var termBtnRun   = document.getElementById('term-btn-run');
            var srvStatusEl  = document.getElementById('term-srv-status');
            var srvPortaEl   = document.getElementById('term-srv-porta');
            var btnStartSrv  = document.getElementById('btn-term-start-srv');
            var btnStopSrv   = document.getElementById('btn-term-stop-srv');
            var btnAbrirSrv  = document.getElementById('btn-term-abrir-srv');
            var btnCriarIdx  = document.getElementById('btn-term-criar-index');
            var btnNovoTerm  = document.getElementById('btn-term-novo');
            var btnRenTerm   = document.getElementById('btn-term-renomear');
            var btnLimpTerm  = document.getElementById('btn-term-limpar');
            var btnFechTerm  = document.getElementById('btn-term-fechar');

            var terminaisLista = [];
            var termAtualId = 0;
            var termUltimoLogId = 0;
            var termExecutando = false;
            var cmdHistorico = [];
            var cmdHistPos = -1;

            function renderServidor(srv) {
                if (!srvStatusEl) return;
                if (srv && srv.ativo) {
                    srvStatusEl.className = 'term-srv-pill ativo';
                    srvStatusEl.textContent = '🟢 Online na porta ' + srv.porta + (srv.pid ? ' (PID ' + srv.pid + ')' : '');
                    if (btnStartSrv) btnStartSrv.hidden = true;
                    if (btnStopSrv)  btnStopSrv.hidden = false;
                    if (btnAbrirSrv) {
                        btnAbrirSrv.hidden = false;
                        btnAbrirSrv.href = srv.url || ('http://127.0.0.1:' + srv.porta + '/');
                    }
                } else {
                    srvStatusEl.className = 'term-srv-pill parado';
                    srvStatusEl.textContent = '⚪ Servidor parado';
                    if (btnStartSrv) btnStartSrv.hidden = false;
                    if (btnStopSrv)  btnStopSrv.hidden = true;
                    if (btnAbrirSrv) btnAbrirSrv.hidden = true;
                }
            }

            function renderTabsTerm() {
                if (!termTabsEl) return;
                termTabsEl.innerHTML = terminaisLista.map(function (t) {
                    var ativo = t.id === termAtualId;
                    var badgeSrv = t.porta ? ' <span class="term-tab-port">:' + t.porta + '</span>' : '';
                    return '<button type="button" class="term-tab' + (ativo ? ' ativo' : '') + '" data-term-id="' + t.id + '">'
                         + '💻 ' + esc(t.nome) + badgeSrv
                         + '</button>';
                }).join('');
            }

            function renderLogEntry(l) {
                var ok = (Number(l.codigo_exit) || 0) === 0;
                return '<div class="term-entry" data-log-id="' + l.id + '">'
                     +   '<div class="term-entry-cmd">'
                     +     '<span class="term-entry-prompt">' + esc(l.autor) + '@projeto:' + esc(l.cwd || '~') + '$</span> '
                     +     '<span class="term-entry-txt">' + esc(l.comando) + '</span>'
                     +     '<span class="term-entry-meta">'
                     +       '<span class="term-exit ' + (ok ? 'ok' : 'err') + '">exit ' + Number(l.codigo_exit || 0) + '</span>'
                     +       '<span>' + esc(l.hora || '') + '</span>'
                     +     '</span>'
                     +   '</div>'
                     +   (l.saida ? '<pre class="term-entry-out">' + esc(l.saida) + '</pre>' : '')
                     + '</div>';
            }

            function atualizarPrompt(cwd) {
                if (termPromptEl) {
                    termPromptEl.textContent = meuNome.toLowerCase().replace(/\s+/g, '') + '@projeto:' + (cwd || '~') + '$';
                }
            }

            function carregarTerminal(resetar) {
                var url = 'api_terminal.php?projeto=' + salaId
                        + (termAtualId ? '&terminal_id=' + termAtualId : '')
                        + (!resetar && termUltimoLogId > 0 ? '&apos=' + termUltimoLogId : '');
                return fetch(url, { credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (d) {
                        if (!d) return;
                        terminaisLista = d.terminais || [];
                        termAtualId = d.terminal_id || (terminaisLista[0] ? terminaisLista[0].id : 0);
                        renderTabsTerm();
                        renderServidor(d.servidor);
                        atualizarPrompt(d.cwd || '~');

                        if (termOutEl) {
                            var logs = d.logs || [];
                            if (resetar || termUltimoLogId === 0) {
                                termOutEl.innerHTML = logs.length
                                    ? logs.map(renderLogEntry).join('')
                                    : '<div class="term-sys-line">✦ Terminal pronto no workspace <strong>' + esc(d.workspace || '') + '</strong>. Digite um comando abaixo ou inicie o Servidor de Testes acima.</div>';
                                termOutEl.scrollTop = termOutEl.scrollHeight;
                            } else if (logs.length) {
                                var sys = termOutEl.querySelector('.term-sys-line');
                                if (sys) sys.remove();
                                logs.forEach(function (l) {
                                    if (!termOutEl.querySelector('[data-log-id="' + l.id + '"]')) {
                                        termOutEl.insertAdjacentHTML('beforeend', renderLogEntry(l));
                                    }
                                });
                                termOutEl.scrollTop = termOutEl.scrollHeight;
                            }
                        }
                        if (d.ultimo_id > termUltimoLogId) termUltimoLogId = d.ultimo_id;
                    })
                    .catch(function () {});
            }

            function postTerminal(params) {
                var body = new URLSearchParams();
                body.set('csrf', csrf);
                body.set('projeto', String(salaId));
                if (termAtualId) body.set('terminal_id', String(termAtualId));
                Object.keys(params || {}).forEach(function (k) {
                    body.set(k, String(params[k]));
                });
                return fetch('api_terminal.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: body
                }).then(function (r) { return r.json(); });
            }

            function executarComando(cmd) {
                cmd = String(cmd || '').trim();
                if (!cmd || termExecutando || !termAtualId) return;
                termExecutando = true;
                if (termInputEl) { termInputEl.value = ''; termInputEl.disabled = true; }
                if (termBtnRun)  { termBtnRun.disabled = true; termBtnRun.textContent = '⏳...'; }

                if (cmdHistorico[cmdHistorico.length - 1] !== cmd) {
                    cmdHistorico.push(cmd);
                    if (cmdHistorico.length > 50) cmdHistorico.shift();
                }
                cmdHistPos = cmdHistorico.length;

                postTerminal({ acao: 'executar', comando: cmd })
                    .then(function (res) {
                        if (res && res.erro) {
                            alert(res.erro);
                            return;
                        }
                        if (res && res.limpou) {
                            termUltimoLogId = 0;
                            if (termOutEl) termOutEl.innerHTML = '<div class="term-sys-line">Terminal limpo.</div>';
                            return;
                        }
                        if (res && res.cwd) atualizarPrompt(res.cwd);
                        if (res && res.log && termOutEl) {
                            var sys = termOutEl.querySelector('.term-sys-line');
                            if (sys) sys.remove();
                            termOutEl.insertAdjacentHTML('beforeend', renderLogEntry(res.log));
                            termOutEl.scrollTop = termOutEl.scrollHeight;
                            if (res.log.id > termUltimoLogId) termUltimoLogId = res.log.id;
                        }
                    })
                    .catch(function () {})
                    .finally(function () {
                        termExecutando = false;
                        if (termInputEl) { termInputEl.disabled = false; termInputEl.focus(); }
                        if (termBtnRun)  { termBtnRun.disabled = false; termBtnRun.textContent = 'Executar ↵'; }
                    });
            }

            if (termFormEl && termInputEl) {
                termFormEl.addEventListener('submit', function (e) {
                    e.preventDefault();
                    executarComando(termInputEl.value);
                });
                termInputEl.addEventListener('keydown', function (e) {
                    if (e.key === 'ArrowUp') {
                        if (cmdHistorico.length && cmdHistPos > 0) {
                            e.preventDefault();
                            cmdHistPos--;
                            termInputEl.value = cmdHistorico[cmdHistPos] || '';
                        }
                    } else if (e.key === 'ArrowDown') {
                        if (cmdHistPos < cmdHistorico.length - 1) {
                            e.preventDefault();
                            cmdHistPos++;
                            termInputEl.value = cmdHistorico[cmdHistPos] || '';
                        } else {
                            cmdHistPos = cmdHistorico.length;
                            termInputEl.value = '';
                        }
                    } else if (e.ctrlKey && e.key.toLowerCase() === 'l') {
                        e.preventDefault();
                        postTerminal({ acao: 'limpar' }).then(function () {
                            termUltimoLogId = 0;
                            carregarTerminal(true);
                        });
                    }
                });
            }

            if (termTabsEl) {
                termTabsEl.addEventListener('click', function (e) {
                    var btn = e.target.closest('.term-tab[data-term-id]');
                    if (!btn) return;
                    var id = parseInt(btn.dataset.termId, 10) || 0;
                    if (id > 0 && id !== termAtualId) {
                        termAtualId = id;
                        termUltimoLogId = 0;
                        carregarTerminal(true);
                    }
                });
            }

            document.querySelectorAll('.term-chip[data-cmd]').forEach(function (chip) {
                chip.addEventListener('click', function () {
                    executarComando(chip.dataset.cmd);
                });
            });

            if (btnNovoTerm) {
                btnNovoTerm.addEventListener('click', function () {
                    var nome = prompt('Nome do novo terminal indexado:', 'Terminal #' + (terminaisLista.length + 1));
                    if (nome === null) return;
                    postTerminal({ acao: 'criar', nome: nome.trim() }).then(function (res) {
                        if (res && res.erro) { alert(res.erro); return; }
                        if (res && res.terminal) {
                            termAtualId = Number(res.terminal.id);
                            termUltimoLogId = 0;
                            carregarTerminal(true);
                        }
                    });
                });
            }

            if (btnRenTerm) {
                btnRenTerm.addEventListener('click', function () {
                    var atual = terminaisLista.find(function (t) { return t.id === termAtualId; });
                    var nome = prompt('Novo nome para o terminal:', atual ? atual.nome : '');
                    if (!nome || !nome.trim()) return;
                    postTerminal({ acao: 'renomear', nome: nome.trim() }).then(function () {
                        carregarTerminal(false);
                    });
                });
            }

            if (btnLimpTerm) {
                btnLimpTerm.addEventListener('click', function () {
                    postTerminal({ acao: 'limpar' }).then(function () {
                        termUltimoLogId = 0;
                        carregarTerminal(true);
                    });
                });
            }

            if (btnFechTerm) {
                btnFechTerm.addEventListener('click', function () {
                    if (!confirm('Fechar e remover este terminal do projeto?')) return;
                    postTerminal({ acao: 'fechar' }).then(function (res) {
                        if (res && res.erro) { alert(res.erro); return; }
                        termAtualId = 0;
                        termUltimoLogId = 0;
                        carregarTerminal(true);
                    });
                });
            }

            if (btnStartSrv) {
                btnStartSrv.addEventListener('click', function () {
                    btnStartSrv.disabled = true;
                    btnStartSrv.textContent = '⏳ Iniciando...';
                    var porta = srvPortaEl ? srvPortaEl.value.trim() : '';
                    postTerminal({ acao: 'iniciar_servidor', porta: porta }).then(function (res) {
                        if (res && res.erro) { alert(res.erro); return; }
                        carregarTerminal(false);
                    }).finally(function () {
                        btnStartSrv.disabled = false;
                        btnStartSrv.textContent = '▶️ Iniciar servidor';
                    });
                });
            }

            if (btnStopSrv) {
                btnStopSrv.addEventListener('click', function () {
                    postTerminal({ acao: 'parar_servidor' }).then(function () {
                        carregarTerminal(false);
                    });
                });
            }

            if (btnCriarIdx) {
                btnCriarIdx.addEventListener('click', function () {
                    postTerminal({ acao: 'criar_arquivo_teste' }).then(function (res) {
                        if (res && res.erro) { alert(res.erro); return; }
                        carregarTerminal(false);
                    });
                });
            }

            carregarTerminal(true);
            setInterval(function () {
                if (!document.hidden && !termExecutando) carregarTerminal(false);
            }, 4000);
        }

    })();
    </script>
    <?php endif; ?>
</body>
</html>
