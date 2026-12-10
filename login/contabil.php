<?php
require 'db.php';
$usuario = exigir_login();
if (!pode($usuario, 'acesso_contabil')) {
    http_response_code(403);
    exit('Acesso restrito ao cargo Tesoureiro ou Administrador.');
}

$pagina  = 'contabil';
$uid     = (int) $usuario['id'];
$erro    = '';
$sucesso = $_SESSION['contabil_flash'] ?? '';
unset($_SESSION['contabil_flash']);

// Mês selecionado (YYYY-MM)
$mesAtual = $_GET['mes'] ?? $_POST['mes'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mesAtual)) {
    $mesAtual = date('Y-m');
}
$dtMes   = DateTime::createFromFormat('Y-m-d', $mesAtual . '-01');
$mesAnt  = (clone $dtMes)->modify('-1 month')->format('Y-m');
$mesProx = (clone $dtMes)->modify('+1 month')->format('Y-m');
$mesesPt = [
    '01' => 'Janeiro', '02' => 'Fevereiro', '03' => 'Março', '04' => 'Abril',
    '05' => 'Maio', '06' => 'Junho', '07' => 'Julho', '08' => 'Agosto',
    '09' => 'Setembro', '10' => 'Outubro', '11' => 'Novembro', '12' => 'Dezembro',
];
$mesRotulo = $mesesPt[$dtMes->format('m')] . ' / ' . $dtMes->format('Y');

// ===== Contabilidade Individualizada por Projeto =====
$ehAdminOuTes = tem_cargo($usuario, 'admin') || tem_cargo($usuario, 'tesoureiro');
if ($ehAdminOuTes) {
    $sProjsCont = $pdo->query("SELECT id, nome, cor, status FROM salas ORDER BY CASE status WHEN 'ativo' THEN 1 WHEN 'pausado' THEN 2 WHEN 'concluido' THEN 3 ELSE 4 END, LOWER(nome), nome");
    $projetosContabil = $sProjsCont->fetchAll();
} else {
    $sProjsCont = $pdo->prepare("SELECT id, nome, cor, status FROM salas
                                 WHERE dono_id = ?
                                    OR EXISTS (SELECT 1 FROM sala_membros sm WHERE sm.sala_id = salas.id AND sm.usuario_id = ? AND sm.status = 'aceito')
                                 ORDER BY CASE status WHEN 'ativo' THEN 1 WHEN 'pausado' THEN 2 WHEN 'concluido' THEN 3 ELSE 4 END, LOWER(nome), nome");
    $sProjsCont->execute([$uid, $uid]);
    $projetosContabil = $sProjsCont->fetchAll();
}
$projetosContabilIds = [];
foreach ($projetosContabil as $pcItem) {
    $projetosContabilIds[(int) $pcItem['id']] = $pcItem;
}

if (isset($_GET['projeto'])) {
    $projetoAtivoId = (int) $_GET['projeto'];
} elseif (isset($_POST['projeto'])) {
    $projetoAtivoId = (int) $_POST['projeto'];
} elseif (isset($_POST['filtro_projeto'])) {
    $projetoAtivoId = (int) $_POST['filtro_projeto'];
} elseif (isset($_SESSION['contabil_projeto_id'])) {
    $projetoAtivoId = (int) $_SESSION['contabil_projeto_id'];
} else {
    $projetoAtivoId = $projetosContabil ? (int) $projetosContabil[0]['id'] : 0;
}

if ($projetoAtivoId > 0 && !isset($projetosContabilIds[$projetoAtivoId])) {
    $projetoAtivoId = $projetosContabil ? (int) $projetosContabil[0]['id'] : 0;
}
if ($projetoAtivoId < 0) $projetoAtivoId = 0;
$_SESSION['contabil_projeto_id'] = $projetoAtivoId;

$projetoAtual   = $projetoAtivoId > 0 ? $projetosContabilIds[$projetoAtivoId] : null;
$projetoRotulo  = $projetoAtual ? $projetoAtual['nome'] : 'Geral (Sem projeto)';
$projetoCor     = $projetoAtual ? cor_valida($projetoAtual['cor'] ?? '#4f46e5') : '#64748b';
$projetoSalaVal = $projetoAtivoId > 0 ? $projetoAtivoId : null;

function where_projeto_sql($projetoId, $alias = '') {
    $p = $alias !== '' ? ($alias . '.') : '';
    if ((int) $projetoId > 0) {
        return ["{$p}sala_id = ?", [(int) $projetoId]];
    }
    return ["{$p}sala_id IS NULL", []];
}

$categoriasDespesa = ['Infraestrutura / Servidor', 'Software / Licenças', 'Aluguel / Contas', 'Equipe / Serviços', 'Marketing', 'Impostos / Taxas', 'Equipamentos', 'Outros'];
$categoriasReceita = ['Mensalidades / Planos', 'Projetos / Freelance', 'Vendas', 'Aporte / Investimento', 'Reembolso', 'Outros'];

function brl($v) {
    return 'R$ ' . number_format((float) $v, 2, ',', '.');
}

function parse_valor_brl($raw) {
    $s = trim((string) $raw);
    $s = str_replace(['R$', ' '], '', $s);
    if (strpos($s, ',') !== false && strpos($s, '.') !== false) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif (strpos($s, ',') !== false) {
        $s = str_replace(',', '.', $s);
    }
    return round((float) $s, 2);
}

function voltar_contabil($msg, $mes, $filtro = '', $projetoId = null) {
    global $projetoAtivoId;
    $pid = $projetoId !== null ? (int) $projetoId : (int) $projetoAtivoId;
    if ($msg !== '') $_SESSION['contabil_flash'] = $msg;
    $q = '?projeto=' . $pid . '&mes=' . urlencode($mes) . ($filtro !== '' ? '&filtro=' . urlencode($filtro) : '');
    header('Location: contabil.php' . $q);
    exit;
}

// Garante que todos os gastos/receitas fixos ativos entrem automaticamente no mês selecionado
function sincronizar_fixos_mes($pdo, $mesRef, $dtMesObj, $uidFallback, $projetoId = 0) {
    [$wProj, $pProj] = where_projeto_sql($projetoId);
    $stFxAt = $pdo->prepare("SELECT * FROM contabil_fixos WHERE ativo = 1 AND (parcelas_restantes IS NULL OR parcelas_restantes > 0) AND {$wProj} ORDER BY dia_vencimento ASC");
    $stFxAt->execute($pProj);
    $fixosAtivos = $stFxAt->fetchAll();
    if (!$fixosAtivos) return 0;

    $ultimoDiaMes = (int) $dtMesObj->format('t');
    $ignorados = $_SESSION['fixos_ignorados'][$mesRef] ?? [];
    $sJa  = $pdo->prepare('SELECT 1 FROM contabil_lancamentos WHERE fixo_id = ? AND data_ref LIKE ? LIMIT 1');
    $sIns = $pdo->prepare('INSERT INTO contabil_lancamentos (usuario_id, tipo, categoria, descricao, valor, data_ref, status, fixo_id, sala_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $gerados = 0;

    foreach ($fixosAtivos as $fx) {
        $fid = (int) $fx['id'];
        if (!empty($ignorados[$fid])) continue;
        $sJa->execute([$fid, $mesRef . '-%']);
        if ($sJa->fetchColumn()) continue;
        $diaReal = min($ultimoDiaMes, max(1, (int) $fx['dia_vencimento']));
        $dataRef = sprintf('%s-%02d', $mesRef, $diaReal);
        $autorId = (int) ($fx['usuario_id'] ?: $uidFallback);
        $salaIdFx = !empty($fx['sala_id']) ? (int) $fx['sala_id'] : null;
        $sIns->execute([$autorId, $fx['tipo'], $fx['categoria'], $fx['descricao'], $fx['valor'], $dataRef, 'pendente', $fid, $salaIdFx]);
        $gerados++;
    }
    return $gerados;
}

// Exportações do mês selecionado (pdf, xls, csv, txt, json)
$formatoExp = $_GET['exportar'] ?? '';
if (in_array($formatoExp, ['csv', 'pdf', 'xls', 'txt', 'json'], true)) {
    sincronizar_fixos_mes($pdo, $mesAtual, $dtMes, $uid, $projetoAtivoId);

    [$wExpL, $pExpL] = where_projeto_sql($projetoAtivoId, 'l');
    $sExp = $pdo->prepare("SELECT l.data_ref, l.tipo, l.categoria, l.descricao, l.valor, l.status, l.fixo_id,
                                  u.nome AS autor, f.parcelas_total AS fx_total, f.parcelas_restantes AS fx_restantes
                           FROM contabil_lancamentos l
                           JOIN usuarios u ON u.id = l.usuario_id
                           LEFT JOIN contabil_fixos f ON f.id = l.fixo_id
                           WHERE l.data_ref LIKE ? AND {$wExpL}
                           ORDER BY l.data_ref ASC, l.id ASC");
    $sExp->execute(array_merge([$mesAtual . '-%'], $pExpL));
    $linhas = $sExp->fetchAll();

    $expProjMeses = min(120, max(1, (int) ($_GET['proj_meses'] ?? 12)));

    $expRec = 0.0; $expDesp = 0.0; $expPendRec = 0.0; $expPendDesp = 0.0;
    $expRecFixa = 0.0; $expRecUnica = 0.0; $expDespFixa = 0.0; $expDespUnica = 0.0;
    $expCats = []; $expCatsRec = [];
    $expFixosPendMes = [];
    foreach ($linhas as $ln) {
        $v = (float) $ln['valor'];
        $ehFixa = !empty($ln['fixo_id']);
        $c = $ln['categoria'] ?: 'Outros';
        if ($ehFixa && $ln['status'] === 'pendente') {
            $expFixosPendMes[(int) $ln['fixo_id']] = true;
        }
        if ($ln['tipo'] === 'receita') {
            $expRec += $v;
            if ($ln['status'] === 'pendente') $expPendRec += $v;
            if ($ehFixa) $expRecFixa += $v; else $expRecUnica += $v;
            $expCatsRec[$c] = ($expCatsRec[$c] ?? 0.0) + $v;
        } else {
            $expDesp += $v;
            if ($ln['status'] === 'pendente') $expPendDesp += $v;
            if ($ehFixa) $expDespFixa += $v; else $expDespUnica += $v;
            $expCats[$c] = ($expCats[$c] ?? 0.0) + $v;
        }
    }
    arsort($expCats);
    arsort($expCatsRec);
    $expSaldo   = $expRec - $expDesp;
    $expMargem  = $expRec > 0 ? round(($expSaldo / $expRec) * 100, 1) : 0.0;
    [$wExpF, $pExpF] = where_projeto_sql($projetoAtivoId);
    $stExpFx = $pdo->prepare("SELECT * FROM contabil_fixos WHERE ativo = 1 AND {$wExpF} ORDER BY tipo ASC, dia_vencimento ASC");
    $stExpFx->execute($pExpF);
    $expFixos = $stExpFx->fetchAll();
    $expFixosDesp = 0.0;
    $expFixosRec  = 0.0;
    $expTotalDividasRest = 0.0;
    $expQtdDividas = 0;
    $expFixosProj = [];
    foreach ($expFixos as $ef) {
        $valEf = (float) $ef['valor'];
        $fidEf = (int) $ef['id'];
        $restEf = ($ef['parcelas_total'] !== null && (int) $ef['parcelas_total'] > 0)
            ? (int) ($ef['parcelas_restantes'] ?? $ef['parcelas_total'])
            : null;
        $restFutEf = ($restEf !== null && !empty($expFixosPendMes[$fidEf])) ? max(0, $restEf - 1) : $restEf;
        if ($ef['tipo'] === 'receita') {
            $expFixosRec += $valEf;
        } else {
            $expFixosDesp += $valEf;
            if ($restFutEf !== null && $restFutEf > 0) {
                $expQtdDividas++;
                $expTotalDividasRest += $valEf * $restFutEf;
            }
        }
        $expFixosProj[] = [
            'tipo'      => $ef['tipo'],
            'descricao' => $ef['descricao'],
            'valor'     => $valEf,
            'restantes' => $restFutEf,
        ];
    }
    $expCompromPct = $expRec > 0 ? round(($expFixosDesp / $expRec) * 100, 1) : 0.0;

    // Histórico dos últimos 6 meses
    $expHistMeses = [];
    $expIniHist = (clone $dtMes)->modify('-5 months');
    for ($ih = 0; $ih < 6; $ih++) {
        $dh = (clone $expIniHist)->modify("+{$ih} months");
        $kh = $dh->format('Y-m');
        $expHistMeses[$kh] = [
            'mes'      => $kh,
            'label'    => mb_substr($mesesPt[$dh->format('m')], 0, 3) . '/' . $dh->format('y'),
            'receitas' => 0.0,
            'despesas' => 0.0,
            'saldo'    => 0.0,
        ];
    }
    [$wExpH, $pExpH] = where_projeto_sql($projetoAtivoId);
    $sExpH = $pdo->prepare("SELECT substr(data_ref, 1, 7) AS ym, tipo, SUM(valor) AS total
                            FROM contabil_lancamentos
                            WHERE data_ref >= ? AND data_ref <= ? AND {$wExpH}
                            GROUP BY ym, tipo");
    $sExpH->execute(array_merge([$expIniHist->format('Y-m') . '-01', $dtMes->format('Y-m') . '-31'], $pExpH));
    foreach ($sExpH->fetchAll() as $hr) {
        $ym = $hr['ym'];
        if (!isset($expHistMeses[$ym])) continue;
        if ($hr['tipo'] === 'receita') $expHistMeses[$ym]['receitas'] = round((float) $hr['total'], 2);
        else $expHistMeses[$ym]['despesas'] = round((float) $hr['total'], 2);
    }
    foreach ($expHistMeses as &$hm) {
        $hm['saldo'] = round($hm['receitas'] - $hm['despesas'], 2);
    }
    unset($hm);
    $expHistLista = array_values($expHistMeses);

    // Projeção do fluxo de caixa (soma direta do líquido mensal)
    $expProjLista = [];
    $expProjTotRec = 0.0; $expProjTotDesp = 0.0; $expProjAcum = 0.0;
    for ($ip = 1; $ip <= $expProjMeses; $ip++) {
        $dp = (clone $dtMes)->modify("+{$ip} months");
        $labP = mb_substr($mesesPt[$dp->format('m')], 0, 3) . '/' . $dp->format('y');
        $fDesp = 0.0; $fRec = 0.0; $quitadasP = [];
        foreach ($expFixosProj as $fxp) {
            if ($fxp['restantes'] !== null && $ip > $fxp['restantes']) continue;
            if ($fxp['tipo'] === 'receita') {
                $fRec += $fxp['valor'];
            } else {
                $fDesp += $fxp['valor'];
                if ($fxp['restantes'] !== null && $ip === $fxp['restantes']) {
                    $quitadasP[] = $fxp['descricao'];
                }
            }
        }
        $recM   = round($fRec + $expRecUnica, 2);
        $despM  = round($fDesp + $expDespUnica, 2);
        $liqM   = round($recM - $despM, 2);
        $expProjAcum    = round($expProjAcum + $liqM, 2);
        $expProjTotRec  = round($expProjTotRec + $recM, 2);
        $expProjTotDesp = round($expProjTotDesp + $despM, 2);
        $expProjLista[] = [
            'mes'       => $dp->format('Y-m'),
            'label'     => $labP,
            'entradas'  => $recM,
            'gastos'    => $despM,
            'liquido'   => $liqM,
            'acumulado' => $expProjAcum,
            'quitadas'  => $quitadasP,
        ];
    }
    $expProjMediaLiq = round($expProjAcum / $expProjMeses, 2);

    if ($formatoExp === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="contabil-' . $mesAtual . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['GS GROUP - RELATÓRIO CONTÁBIL COMPLETO', $mesRotulo, 'Gerado em ' . date('d/m/Y H:i'), 'Por: ' . $usuario['nome']], ';');
        fputcsv($out, [], ';');
        fputcsv($out, ['RESUMO FINANCEIRO', 'Valor (R$)', 'Detalhes'], ';');
        fputcsv($out, ['Receitas', number_format($expRec, 2, ',', '.'), 'Recebido: ' . brl($expRec - $expPendRec) . ' | A receber: ' . brl($expPendRec) . ' | Fixas: ' . brl($expRecFixa) . ' | Únicas: ' . brl($expRecUnica)], ';');
        fputcsv($out, ['Despesas', number_format($expDesp, 2, ',', '.'), 'Pago: ' . brl($expDesp - $expPendDesp) . ' | A pagar: ' . brl($expPendDesp) . ' | Fixas: ' . brl($expDespFixa) . ' | Únicas: ' . brl($expDespUnica)], ';');
        fputcsv($out, ['Saldo Líquido', number_format($expSaldo, 2, ',', '.'), 'Margem: ' . number_format($expMargem, 1, ',', '.') . '%'], ';');
        fputcsv($out, ['Gastos Fixos/Mês', number_format($expFixosDesp, 2, ',', '.'), 'Anual: ' . brl($expFixosDesp * 12) . ' | Comprometimento: ' . number_format($expCompromPct, 1, ',', '.') . '%'], ';');
        fputcsv($out, ['Dívidas Parceladas a Quitar', number_format($expTotalDividasRest, 2, ',', '.'), $expQtdDividas . ' dívida(s) ativa(s)'], ';');
        fputcsv($out, [], ';');

        fputcsv($out, ['LANÇAMENTOS DO MÊS'], ';');
        fputcsv($out, ['Data', 'Tipo', 'Frequência', 'Parcelas', 'Categoria', 'Descrição', 'Valor (R$)', 'Status', 'Registrado por'], ';');
        foreach ($linhas as $ln) {
            $freqTxt = !empty($ln['fixo_id']) ? 'Fixa' : 'Única';
            $parcTxt = (!empty($ln['fixo_id']) && $ln['fx_total'] !== null && (int) $ln['fx_total'] > 0)
                ? ('Faltam ' . (int) ($ln['fx_restantes'] ?? 0) . '/' . (int) $ln['fx_total'])
                : ($freqTxt === 'Fixa' ? 'Contínuo' : '-');
            fputcsv($out, [
                date('d/m/Y', strtotime($ln['data_ref'])),
                $ln['tipo'] === 'receita' ? 'Receita' : 'Despesa',
                $freqTxt,
                $parcTxt,
                $ln['categoria'],
                $ln['descricao'],
                number_format((float) $ln['valor'], 2, ',', '.'),
                $ln['status'] === 'pago' ? 'Pago' : 'Pendente',
                $ln['autor'],
            ], ';');
        }
        fputcsv($out, [], ';');

        fputcsv($out, ['DESPESAS POR CATEGORIA', 'Valor (R$)', '% do Total'], ';');
        foreach ($expCats as $cn => $cv) {
            $p = $expDesp > 0 ? round(($cv / $expDesp) * 100, 1) : 0;
            fputcsv($out, [$cn, number_format($cv, 2, ',', '.'), number_format($p, 1, ',', '.') . '%'], ';');
        }
        fputcsv($out, [], ';');

        fputcsv($out, ['HISTÓRICO DE FLUXO DE CAIXA (6 MESES)'], ';');
        fputcsv($out, ['Mês', 'Receitas (R$)', 'Despesas (R$)', 'Saldo Líquido (R$)'], ';');
        foreach ($expHistLista as $hm) {
            fputcsv($out, [$hm['label'], number_format($hm['receitas'], 2, ',', '.'), number_format($hm['despesas'], 2, ',', '.'), number_format($hm['saldo'], 2, ',', '.')], ';');
        }
        fputcsv($out, [], ';');

        fputcsv($out, ['PROJEÇÃO DO FLUXO DE CAIXA (' . $expProjMeses . ' MESES)'], ';');
        fputcsv($out, ['Mês', 'Entradas (R$)', 'Gastos (R$)', 'Líquido do Mês (R$)', 'Líquido Acumulado (R$)', 'Quitações'], ';');
        foreach ($expProjLista as $pr) {
            fputcsv($out, [
                $pr['label'],
                number_format($pr['entradas'], 2, ',', '.'),
                number_format($pr['gastos'], 2, ',', '.'),
                number_format($pr['liquido'], 2, ',', '.'),
                number_format($pr['acumulado'], 2, ',', '.'),
                $pr['quitadas'] ? implode(', ', $pr['quitadas']) : '',
            ], ';');
        }
        fclose($out);
        exit;
    }

    if ($formatoExp === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="contabil-' . $mesAtual . '.json"');
        echo json_encode([
            'mes'        => $mesAtual,
            'periodo'    => $mesRotulo,
            'gerado_em'  => date('d/m/Y H:i'),
            'gerado_por' => $usuario['nome'],
            'resumo'     => [
                'receitas'                => round($expRec, 2),
                'receitas_recebidas'      => round($expRec - $expPendRec, 2),
                'receitas_a_receber'      => round($expPendRec, 2),
                'receitas_fixas'          => round($expRecFixa, 2),
                'receitas_unicas'         => round($expRecUnica, 2),
                'despesas'                => round($expDesp, 2),
                'despesas_pagas'          => round($expDesp - $expPendDesp, 2),
                'despesas_a_pagar'        => round($expPendDesp, 2),
                'despesas_fixas'          => round($expDespFixa, 2),
                'despesas_unicas'         => round($expDespUnica, 2),
                'saldo_liquido'           => round($expSaldo, 2),
                'margem_percentual'       => $expMargem,
                'gastos_fixos_mes'        => round($expFixosDesp, 2),
                'gastos_fixos_anual'      => round($expFixosDesp * 12, 2),
                'comprometimento_pct'     => $expCompromPct,
                'dividas_ativas_qtd'      => $expQtdDividas,
                'dividas_restante_total'  => round($expTotalDividasRest, 2),
            ],
            'despesas_por_categoria' => $expCats,
            'receitas_por_categoria' => $expCatsRec,
            'historico_6_meses'      => $expHistLista,
            'fixos_ativos'           => $expFixos,
            'projecao'               => [
                'meses'                => $expProjMeses,
                'entradas_periodo'     => $expProjTotRec,
                'gastos_periodo'       => $expProjTotDesp,
                'liquido_medio_mes'    => $expProjMediaLiq,
                'liquido_acumulado'    => $expProjAcum,
                'detalhamento_mensal'  => $expProjLista,
            ],
            'lancamentos'            => $linhas,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    if ($formatoExp === 'txt') {
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="resumo-contabil-' . $mesAtual . '.txt"');
        echo "GS GROUP — RELATÓRIO CONTÁBIL · {$projetoRotulo} ({$mesRotulo})\n";
        echo str_repeat('=', 64) . "\n";
        echo "Gerado em: " . date('d/m/Y H:i') . " por {$usuario['nome']}\n\n";

        echo "1. RESUMO FINANCEIRO\n";
        echo "  Receitas totais:      " . brl($expRec) . " (Fixas: " . brl($expRecFixa) . " | Únicas: " . brl($expRecUnica) . ")\n";
        echo "    -> Recebido:        " . brl($expRec - $expPendRec) . " | A receber: " . brl($expPendRec) . "\n";
        echo "  Despesas totais:      " . brl($expDesp) . " (Fixas: " . brl($expDespFixa) . " | Únicas: " . brl($expDespUnica) . ")\n";
        echo "    -> Pago:            " . brl($expDesp - $expPendDesp) . " | A pagar:   " . brl($expPendDesp) . "\n";
        echo "  Saldo líquido do mês: " . brl($expSaldo) . " (margem: " . number_format($expMargem, 1, ',', '.') . "%)\n";
        echo "  Gastos fixos / mês:   " . brl($expFixosDesp) . " (anual: " . brl($expFixosDesp * 12) . " | " . number_format($expCompromPct, 1, ',', '.') . "% da receita)\n";
        if ($expQtdDividas > 0) {
            echo "  Dívidas parceladas:   {$expQtdDividas} ativa(s) — saldo restante a quitar: " . brl($expTotalDividasRest) . "\n";
        }
        echo "\n";

        if ($expCats) {
            echo "2. DESPESAS POR CATEGORIA\n";
            foreach ($expCats as $cn => $cv) {
                $p = $expDesp > 0 ? round(($cv / $expDesp) * 100, 1) : 0;
                echo sprintf("  - %-28s %14s (%s%%)\n", $cn, brl($cv), number_format($p, 1, ',', '.'));
            }
            echo "\n";
        }
        if ($expCatsRec) {
            echo "3. RECEITAS POR CATEGORIA\n";
            foreach ($expCatsRec as $cn => $cv) {
                $p = $expRec > 0 ? round(($cv / $expRec) * 100, 1) : 0;
                echo sprintf("  - %-28s %14s (%s%%)\n", $cn, brl($cv), number_format($p, 1, ',', '.'));
            }
            echo "\n";
        }

        echo "4. HISTÓRICO DE FLUXO DE CAIXA (6 MESES)\n";
        foreach ($expHistLista as $hm) {
            echo sprintf("  %-7s | Entradas: %13s | Saídas: %13s | Saldo: %13s\n",
                $hm['label'], brl($hm['receitas']), brl($hm['despesas']), brl($hm['saldo']));
        }
        echo "\n";

        if ($expFixos) {
            echo "5. GASTOS & RECEITAS FIXAS ATIVOS (" . count($expFixos) . ")\n";
            foreach ($expFixos as $ef) {
                $dur = ($ef['parcelas_total'] !== null && (int) $ef['parcelas_total'] > 0)
                    ? ('Faltam ' . (int) $ef['parcelas_restantes'] . '/' . (int) $ef['parcelas_total'])
                    : 'Contínuo';
                $tp = $ef['tipo'] === 'receita' ? '[REC]' : '[DESP]';
                echo sprintf("  %s Dia %02d | %-26s | %-15s | %13s (%s)\n",
                    $tp, (int) $ef['dia_vencimento'], $ef['descricao'], $ef['categoria'], brl($ef['valor']), $dur);
            }
            echo "\n";
        }

        echo "6. PROJEÇÃO DO FLUXO DE CAIXA ({$expProjMeses} MESES — SOMA DO LÍQUIDO MENSAL)\n";
        echo "  Entradas no período:     " . brl($expProjTotRec) . "\n";
        echo "  Gastos & dívidas:        " . brl($expProjTotDesp) . "\n";
        echo "  Líquido médio / mês:     " . brl($expProjMediaLiq) . "\n";
        echo "  Líquido acumulado final: " . brl($expProjAcum) . "\n";
        foreach ($expProjLista as $pr) {
            $qt = $pr['quitadas'] ? (' [Quita: ' . implode(', ', $pr['quitadas']) . ']') : '';
            echo sprintf("  %-7s | Ent: %12s | Gas: %12s | Liq: %12s | Acum: %13s%s\n",
                $pr['label'], brl($pr['entradas']), brl($pr['gastos']), brl($pr['liquido']), brl($pr['acumulado']), $qt);
        }
        echo "\n";

        echo "7. LANÇAMENTOS DO MÊS (" . count($linhas) . ")\n";
        foreach ($linhas as $ln) {
            $sinal = $ln['tipo'] === 'receita' ? '+' : '-';
            $st = $ln['status'] === 'pago' ? 'Pago' : 'Pendente';
            $fr = !empty($ln['fixo_id']) ? 'Fixa' : 'Única';
            echo sprintf("  %s | %s %-12s | %-5s | %-16s | %s [%s] (%s)\n",
                date('d/m/Y', strtotime($ln['data_ref'])), $sinal, brl($ln['valor']), $fr, $ln['categoria'], $ln['descricao'], $st, $ln['autor']);
        }
        exit;
    }

    if ($formatoExp === 'xls') {
        header('Content-Type: application/vnd.ms-excel; charset=utf-8');
        header('Content-Disposition: attachment; filename="contabil-' . $mesAtual . '.xls"');
        echo "\xEF\xBB\xBF";
        echo '<html><head><meta charset="UTF-8"><style>body{font-family:Segoe UI,Arial,sans-serif;font-size:12px}h2{color:#1e1b4b;margin-bottom:4px}h3{color:#334155;margin:16px 0 6px}table{border-collapse:collapse;width:100%;margin-bottom:14px}th,td{border:1px solid #cbd5e1;padding:6px 9px;text-align:left}th{background:#4f46e5;color:#fff}.num{text-align:right;font-weight:bold}.pos{color:#059669}.neg{color:#dc2626}</style></head><body>';
        echo '<h2>GS Group — Relatório Contábil · ' . e($projetoRotulo) . ' (' . e($mesRotulo) . ')</h2>';
        echo '<p>Gerado em ' . date('d/m/Y H:i') . ' por ' . e($usuario['nome']) . '</p>';

        echo '<h3>1. Resumo Financeiro</h3>';
        echo '<table><tr><th>Receitas</th><th>Despesas</th><th>Saldo Líquido</th><th>Margem</th><th>Gastos Fixos/Mês</th><th>Fixas vs Únicas (Desp.)</th><th>Dívidas a Quitar</th></tr>';
        echo '<tr><td class="num pos">' . brl($expRec) . '</td><td class="num neg">' . brl($expDesp) . '</td><td class="num">' . brl($expSaldo) . '</td><td class="num">' . number_format($expMargem, 1, ',', '.') . '%</td><td class="num">' . brl($expFixosDesp) . '</td><td>Fixas: ' . brl($expDespFixa) . ' / Únicas: ' . brl($expDespUnica) . '</td><td class="num neg">' . brl($expTotalDividasRest) . '</td></tr></table>';

        if ($expCats) {
            echo '<h3>2. Despesas por Categoria</h3><table><tr><th>Categoria</th><th class="num">Valor</th><th class="num">%</th></tr>';
            foreach ($expCats as $cn => $cv) {
                $p = $expDesp > 0 ? round(($cv / $expDesp) * 100, 1) : 0;
                echo '<tr><td>' . e($cn) . '</td><td class="num neg">' . brl($cv) . '</td><td class="num">' . number_format($p, 1, ',', '.') . '%</td></tr>';
            }
            echo '</table>';
        }

        echo '<h3>3. Histórico de Fluxo de Caixa (6 meses)</h3><table><tr><th>Mês</th><th class="num">Receitas</th><th class="num">Despesas</th><th class="num">Saldo Líquido</th></tr>';
        foreach ($expHistLista as $hm) {
            echo '<tr><td>' . e($hm['label']) . '</td><td class="num pos">' . brl($hm['receitas']) . '</td><td class="num neg">' . brl($hm['despesas']) . '</td><td class="num">' . brl($hm['saldo']) . '</td></tr>';
        }
        echo '</table>';

        if ($expFixos) {
            echo '<h3>4. Gastos & Receitas Fixas Ativos (' . count($expFixos) . ')</h3><table><tr><th>Tipo</th><th>Descrição</th><th>Categoria</th><th>Dia</th><th>Duração</th><th class="num">Valor Mensal</th></tr>';
            foreach ($expFixos as $ef) {
                $dur = ($ef['parcelas_total'] !== null && (int) $ef['parcelas_total'] > 0)
                    ? ('Faltam ' . (int) $ef['parcelas_restantes'] . '/' . (int) $ef['parcelas_total'])
                    : 'Contínuo';
                echo '<tr><td>' . ($ef['tipo'] === 'receita' ? 'Receita' : 'Despesa') . '</td><td>' . e($ef['descricao']) . '</td><td>' . e($ef['categoria']) . '</td><td>Dia ' . (int) $ef['dia_vencimento'] . '</td><td>' . e($dur) . '</td><td class="num">' . brl($ef['valor']) . '</td></tr>';
            }
            echo '</table>';
        }

        echo '<h3>5. Projeção do Fluxo de Caixa (' . $expProjMeses . ' meses)</h3>';
        echo '<table><tr><th>Entradas no Período</th><th>Gastos & Dívidas</th><th>Líquido Médio / Mês</th><th>Líquido Acumulado Final</th></tr>';
        echo '<tr><td class="num pos">' . brl($expProjTotRec) . '</td><td class="num neg">' . brl($expProjTotDesp) . '</td><td class="num">' . brl($expProjMediaLiq) . '</td><td class="num">' . brl($expProjAcum) . '</td></tr></table>';
        echo '<table><tr><th>Mês</th><th class="num">Entradas</th><th class="num">Gastos</th><th class="num">Líquido do Mês</th><th class="num">Líquido Acumulado</th><th>Quitações</th></tr>';
        foreach ($expProjLista as $pr) {
            echo '<tr><td>' . e($pr['label']) . '</td><td class="num pos">' . brl($pr['entradas']) . '</td><td class="num neg">' . brl($pr['gastos']) . '</td><td class="num">' . brl($pr['liquido']) . '</td><td class="num">' . brl($pr['acumulado']) . '</td><td>' . e($pr['quitadas'] ? implode(', ', $pr['quitadas']) : '') . '</td></tr>';
        }
        echo '</table>';

        echo '<h3>6. Lançamentos do Mês (' . count($linhas) . ')</h3>';
        echo '<table><tr><th>Data</th><th>Tipo</th><th>Frequência</th><th>Categoria</th><th>Descrição</th><th>Status</th><th class="num">Valor (R$)</th><th>Autor</th></tr>';
        foreach ($linhas as $ln) {
            $fr = !empty($ln['fixo_id']) ? 'Fixa' : 'Única';
            echo '<tr><td>' . date('d/m/Y', strtotime($ln['data_ref'])) . '</td><td>' . ($ln['tipo'] === 'receita' ? 'Receita' : 'Despesa') . '</td><td>' . $fr . '</td><td>' . e($ln['categoria']) . '</td><td>' . e($ln['descricao']) . '</td><td>' . ($ln['status'] === 'pago' ? 'Pago' : 'Pendente') . '</td><td class="num">' . ($ln['tipo'] === 'receita' ? '' : '-') . number_format((float) $ln['valor'], 2, ',', '.') . '</td><td>' . e($ln['autor']) . '</td></tr>';
        }
        echo '</table></body></html>';
        exit;
    }

    // Formato PDF (Relatório A4 pronto para Salvar como PDF / Impressão)
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Resumo Contábil · <?= e($mesRotulo) ?> · GS Group</title>
    <script>
        (function () {
            var t = localStorage.getItem('tema') || 'auto';
            if (t !== 'auto') document.documentElement.setAttribute('data-theme', t);
        })();
    </script>
    <style>
        :root {
            --exp-bg: #f1f5f9;
            --exp-folha: #ffffff;
            --exp-card: #f8fafc;
            --exp-borda: #e2e8f0;
            --exp-txt: #0f172a;
            --exp-titulo: #1e1b4b;
            --exp-suave: #64748b;
            --exp-th-bg: #f8fafc;
            --exp-th-txt: #475569;
            --exp-barra: #1e293b;
            --exp-pos: #059669;
            --exp-neg: #dc2626;
        }
        @media (prefers-color-scheme: dark) {
            :root:not([data-theme="light"]) {
                --exp-bg: #070b14;
                --exp-folha: #0f172a;
                --exp-card: #162033;
                --exp-borda: #1e293b;
                --exp-txt: #f1f5f9;
                --exp-titulo: #e0e7ff;
                --exp-suave: #94a3b8;
                --exp-th-bg: #162033;
                --exp-th-txt: #cbd5e1;
                --exp-barra: #111827;
                --exp-pos: #34d399;
                --exp-neg: #f87171;
            }
        }
        :root[data-theme="dark"] {
            --exp-bg: #070b14;
            --exp-folha: #0f172a;
            --exp-card: #162033;
            --exp-borda: #1e293b;
            --exp-txt: #f1f5f9;
            --exp-titulo: #e0e7ff;
            --exp-suave: #94a3b8;
            --exp-th-bg: #162033;
            --exp-th-txt: #cbd5e1;
            --exp-barra: #111827;
            --exp-pos: #34d399;
            --exp-neg: #f87171;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; color: var(--exp-txt); background: var(--exp-bg); padding: 24px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .barra-pdf { max-width: 820px; margin: 0 auto 16px; display: flex; justify-content: space-between; align-items: center; background: var(--exp-barra); color: #fff; padding: 12px 18px; border-radius: 10px; border: 1px solid var(--exp-borda); }
        .barra-pdf button { background: #4f46e5; color: #fff; border: none; padding: 8px 16px; border-radius: 8px; font-weight: 600; cursor: pointer; }
        .folha { max-width: 820px; margin: 0 auto; background: var(--exp-folha); padding: 34px 38px; border-radius: 12px; border: 1px solid var(--exp-borda); box-shadow: 0 8px 28px rgba(0,0,0,.18); }
        .topo { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #4f46e5; padding-bottom: 14px; margin-bottom: 22px; }
        .topo h1 { font-size: 1.4rem; color: var(--exp-titulo); }
        .topo small { color: var(--exp-suave); display: block; margin-top: 3px; }
        .kpis { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 24px; }
        .kpi { padding: 12px 14px; border-radius: 8px; border: 1px solid var(--exp-borda); border-left: 4px solid #4f46e5; background: var(--exp-card); }
        .kpi.rec { border-left-color: #10b981; }
        .kpi.desp { border-left-color: #ef4444; }
        .kpi.fixo { border-left-color: #06b6d4; }
        .kpi span { font-size: .74rem; color: var(--exp-suave); display: block; }
        .kpi strong { font-size: 1.12rem; display: block; margin: 3px 0; color: var(--exp-txt); }
        .kpi small { font-size: .7rem; color: var(--exp-suave); }
        h2 { font-size: 1rem; color: var(--exp-txt); margin: 20px 0 10px; }
        .cat-row { display: flex; align-items: center; gap: 10px; margin-bottom: 7px; font-size: .84rem; }
        .cat-nome { width: 190px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cat-bar { flex: 1; height: 9px; background: var(--exp-borda); border-radius: 999px; overflow: hidden; }
        .cat-bar i { display: block; height: 100%; background: linear-gradient(90deg, #4f46e5, #06b6d4); }
        .cat-val { width: 130px; text-align: right; font-weight: 600; }
        table { width: 100%; border-collapse: collapse; font-size: .82rem; margin-top: 6px; }
        th, td { padding: 7px 9px; border-bottom: 1px solid var(--exp-borda); text-align: left; }
        th { background: var(--exp-th-bg); color: var(--exp-th-txt); font-weight: 700; text-transform: uppercase; font-size: .7rem; letter-spacing: .04em; }
        .num { text-align: right; font-weight: 700; white-space: nowrap; }
        .pos { color: var(--exp-pos); }
        .neg { color: var(--exp-neg); }
        .rodape { margin-top: 26px; padding-top: 12px; border-top: 1px solid var(--exp-borda); font-size: .74rem; color: var(--exp-suave); display: flex; justify-content: space-between; }
        @media print {
            body { background: var(--exp-folha); padding: 0; }
            .barra-pdf { display: none !important; }
            .folha { box-shadow: none; border: none; padding: 12px; max-width: none; }
        }
    </style>
</head>
<body>
    <div class="barra-pdf">
        <span>📕 Pré-visualização do Resumo Contábil (<?= e($mesRotulo) ?>)</span>
        <button type="button" onclick="window.print()">🖨️ Salvar como PDF / Imprimir</button>
    </div>
    <div class="folha">
        <div class="topo">
            <div>
                <h1>✦ GS Group — Resumo Contábil · <?= e($projetoRotulo) ?></h1>
                <small>Período de referência: <strong><?= e($mesRotulo) ?></strong></small>
            </div>
            <div style="text-align:right">
                <small>Gerado em <?= date('d/m/Y \à\s H:i') ?></small>
                <small>Responsável: <?= e($usuario['nome']) ?></small>
            </div>
        </div>

        <div class="kpis">
            <div class="kpi rec"><span>Receitas</span><strong><?= brl($expRec) ?></strong><small>Fixas: <?= brl($expRecFixa) ?> · Únicas: <?= brl($expRecUnica) ?> · A receber: <?= brl($expPendRec) ?></small></div>
            <div class="kpi desp"><span>Despesas</span><strong><?= brl($expDesp) ?></strong><small>Fixas: <?= brl($expDespFixa) ?> · Únicas: <?= brl($expDespUnica) ?> · A pagar: <?= brl($expPendDesp) ?></small></div>
            <div class="kpi"><span>Saldo Líquido</span><strong class="<?= $expSaldo >= 0 ? 'pos' : 'neg' ?>"><?= brl($expSaldo) ?></strong><small>Margem: <?= number_format($expMargem, 1, ',', '.') ?>%</small></div>
            <div class="kpi fixo"><span>Gastos Fixos/Mês</span><strong><?= brl($expFixosDesp) ?></strong><small>Anual: <?= brl($expFixosDesp * 12) ?> · <?= number_format($expCompromPct, 1, ',', '.') ?>% da rec.</small></div>
        </div>

        <?php if ($expCats): ?>
            <h2>🍩 Despesas por Categoria</h2>
            <?php foreach ($expCats as $cn => $cv):
                $pct = $expDesp > 0 ? round(($cv / $expDesp) * 100, 1) : 0;
            ?>
                <div class="cat-row">
                    <span class="cat-nome"><?= e($cn) ?></span>
                    <span class="cat-bar"><i style="width:<?= min(100, $pct) ?>%"></i></span>
                    <span class="cat-val"><?= brl($cv) ?> (<?= number_format($pct, 1, ',', '.') ?>%)</span>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($expCatsRec): ?>
            <h2>📈 Receitas por Categoria</h2>
            <?php foreach ($expCatsRec as $cn => $cv):
                $pct = $expRec > 0 ? round(($cv / $expRec) * 100, 1) : 0;
            ?>
                <div class="cat-row">
                    <span class="cat-nome"><?= e($cn) ?></span>
                    <span class="cat-bar"><i style="width:<?= min(100, $pct) ?>%; background:linear-gradient(90deg,#10b981,#06b6d4)"></i></span>
                    <span class="cat-val"><?= brl($cv) ?> (<?= number_format($pct, 1, ',', '.') ?>%)</span>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <h2>📊 Histórico de Fluxo de Caixa (Últimos 6 meses)</h2>
        <table>
            <thead><tr><th>Mês</th><th class="num">Receitas</th><th class="num">Despesas</th><th class="num">Saldo Líquido</th></tr></thead>
            <tbody>
                <?php foreach ($expHistLista as $hm): ?>
                    <tr>
                        <td><strong><?= e($hm['label']) ?></strong></td>
                        <td class="num pos"><?= brl($hm['receitas']) ?></td>
                        <td class="num neg"><?= brl($hm['despesas']) ?></td>
                        <td class="num <?= $hm['saldo'] >= 0 ? 'pos' : 'neg' ?>"><?= brl($hm['saldo']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ($expFixos): ?>
            <h2>🔁 Gastos & Receitas Fixas Ativos (<?= count($expFixos) ?>)<?= $expQtdDividas > 0 ? ' · Dívidas a quitar: ' . brl($expTotalDividasRest) : '' ?></h2>
            <table>
                <thead><tr><th>Tipo</th><th>Descrição</th><th>Categoria</th><th>Dia</th><th>Duração</th><th class="num">Valor</th></tr></thead>
                <tbody>
                    <?php foreach ($expFixos as $ef):
                        $dur = ($ef['parcelas_total'] !== null && (int) $ef['parcelas_total'] > 0)
                            ? ('Faltam ' . (int) $ef['parcelas_restantes'] . '/' . (int) $ef['parcelas_total'])
                            : 'Contínuo';
                    ?>
                        <tr>
                            <td><?= $ef['tipo'] === 'receita' ? 'Receita' : 'Despesa' ?></td>
                            <td><?= e($ef['descricao']) ?></td>
                            <td><?= e($ef['categoria']) ?></td>
                            <td>Dia <?= (int) $ef['dia_vencimento'] ?></td>
                            <td><?= e($dur) ?></td>
                            <td class="num <?= $ef['tipo'] === 'receita' ? 'pos' : 'neg' ?>"><?= brl($ef['valor']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <h2>📈 Projeção do Fluxo de Caixa (<?= $expProjMeses ?> meses — Soma do Líquido Mensal)</h2>
        <div class="kpis" style="margin-bottom:12px">
            <div class="kpi rec"><span>Entradas no período</span><strong><?= brl($expProjTotRec) ?></strong></div>
            <div class="kpi desp"><span>Gastos & dívidas</span><strong><?= brl($expProjTotDesp) ?></strong></div>
            <div class="kpi"><span>Líquido médio / mês</span><strong class="<?= $expProjMediaLiq >= 0 ? 'pos' : 'neg' ?>"><?= brl($expProjMediaLiq) ?></strong></div>
            <div class="kpi fixo"><span>Líquido acumulado final</span><strong class="<?= $expProjAcum >= 0 ? 'pos' : 'neg' ?>"><?= brl($expProjAcum) ?></strong></div>
        </div>
        <table>
            <thead><tr><th>Mês</th><th class="num">Entradas</th><th class="num">Gastos</th><th class="num">Líquido do mês</th><th class="num">Líquido acumulado</th></tr></thead>
            <tbody>
                <?php foreach ($expProjLista as $pr): ?>
                    <tr>
                        <td><strong><?= e($pr['label']) ?></strong><?= $pr['quitadas'] ? ' <small style="color:#059669">(Quita: ' . e(implode(', ', $pr['quitadas'])) . ')</small>' : '' ?></td>
                        <td class="num pos"><?= brl($pr['entradas']) ?></td>
                        <td class="num neg"><?= brl($pr['gastos']) ?></td>
                        <td class="num <?= $pr['liquido'] >= 0 ? 'pos' : 'neg' ?>"><?= brl($pr['liquido']) ?></td>
                        <td class="num <?= $pr['acumulado'] >= 0 ? 'pos' : 'neg' ?>"><?= brl($pr['acumulado']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <h2>📋 Lançamentos do Mês (<?= count($linhas) ?>)</h2>
        <table>
            <thead><tr><th>Data</th><th>Descrição</th><th>Frequência</th><th>Categoria</th><th>Status</th><th class="num">Valor</th></tr></thead>
            <tbody>
                <?php foreach ($linhas as $ln):
                    $ehFixL = !empty($ln['fixo_id']);
                    $freqL = $ehFixL ? 'Fixa' : 'Única';
                    if ($ehFixL && $ln['fx_total'] !== null && (int) $ln['fx_total'] > 0) {
                        $freqL .= ' (' . (int) ($ln['fx_restantes'] ?? 0) . '/' . (int) $ln['fx_total'] . ')';
                    }
                ?>
                    <tr>
                        <td><?= date('d/m/Y', strtotime($ln['data_ref'])) ?></td>
                        <td><?= e($ln['descricao']) ?><div style="font-size:.7rem;color:var(--exp-suave)">por <?= e($ln['autor']) ?></div></td>
                        <td><?= e($freqL) ?></td>
                        <td><?= e($ln['categoria']) ?></td>
                        <td><?= $ln['status'] === 'pago' ? 'Pago' : 'Pendente' ?></td>
                        <td class="num <?= $ln['tipo'] === 'receita' ? 'pos' : 'neg' ?>"><?= $ln['tipo'] === 'receita' ? '+ ' : '− ' ?><?= brl($ln['valor']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$linhas): ?>
                    <tr><td colspan="6" style="text-align:center;color:#64748b">Nenhum lançamento registrado neste mês.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="rodape">
            <span>GS Group · Módulo Contábil & Tesouraria</span>
            <span>Documento gerado automaticamente</span>
        </div>
    </div>
    <script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 250); });</script>
</body>
</html>
    <?php
    exit;
}

// Ações POST
$filtro = $_GET['filtro'] ?? $_POST['filtro'] ?? 'todos';
if (!in_array($filtro, ['todos', 'receita', 'despesa', 'pendente'], true)) {
    $filtro = 'todos';
}



if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $erro = 'Sessão expirada. Tente novamente.';
    } else {
        $acao = $_POST['acao'] ?? '';

        if ($acao === 'criar_lancamento') {
            $tipo       = ($_POST['tipo'] ?? '') === 'receita' ? 'receita' : 'despesa';
            $categoria  = trim($_POST['categoria'] ?? 'Outros') ?: 'Outros';
            $descricao  = trim($_POST['descricao'] ?? '');
            $valor      = parse_valor_brl($_POST['valor'] ?? '0');
            $dataRef    = trim($_POST['data_ref'] ?? date('Y-m-d'));
            $status     = ($_POST['status'] ?? '') === 'pendente' ? 'pendente' : 'pago';
            $frequencia = ($_POST['frequencia'] ?? 'unico') === 'fixo' ? 'fixo' : 'unico';
            $parcRaw    = trim((string) ($_POST['parcelas_total'] ?? ''));
            $parcelas   = ($frequencia === 'fixo' && $parcRaw !== '' && (int) $parcRaw > 0) ? min(360, (int) $parcRaw) : null;
            $salaVal    = $projetoSalaVal;

            if ($descricao === '') {
                $erro = 'Informe uma descrição para o lançamento.';
            } elseif ($valor <= 0) {
                $erro = 'Informe um valor maior que zero.';
            } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataRef)) {
                $erro = 'Data inválida.';
            } else {
                $catLimpa  = mb_substr($categoria, 0, 60);
                $descLimpa = mb_substr($descricao, 0, 160);
                $fixoId    = null;

                if ($frequencia === 'fixo') {
                    $diaVenc   = max(1, min(31, (int) substr($dataRef, 8, 2)));
                    $restantes = $parcelas !== null
                        ? ($status === 'pago' ? max(0, $parcelas - 1) : $parcelas)
                        : null;
                    $ativoFx   = ($restantes !== null && $restantes === 0) ? 0 : 1;

                    $stFx = $pdo->prepare('INSERT INTO contabil_fixos (usuario_id, tipo, categoria, descricao, valor, dia_vencimento, parcelas_total, parcelas_restantes, ativo, sala_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id');
                    $stFx->execute([$uid, $tipo, $catLimpa, mb_substr($descLimpa, 0, 140), $valor, $diaVenc, $parcelas, $restantes, $ativoFx, $salaVal]);
                    $fixoId = (int) $stFx->fetchColumn();
                }

                $pdo->prepare('INSERT INTO contabil_lancamentos (usuario_id, tipo, categoria, descricao, valor, data_ref, status, fixo_id, sala_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$uid, $tipo, $catLimpa, $descLimpa, $valor, $dataRef, $status, $fixoId, $salaVal]);

                $msgOk = $frequencia === 'fixo'
                    ? ('Lançamento fixo registrado' . ($parcelas !== null ? " ({$parcelas}x)" : ' (mensal automático)') . '!')
                    : 'Lançamento único registrado com sucesso!';
                voltar_contabil($msgOk, substr($dataRef, 0, 7), $filtro);
            }

        } elseif ($acao === 'alternar_status') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $sCur = $pdo->prepare('SELECT status, fixo_id FROM contabil_lancamentos WHERE id = ?');
                $sCur->execute([$id]);
                $cur = $sCur->fetch();
                if ($cur) {
                    $novoStatus = $cur['status'] === 'pago' ? 'pendente' : 'pago';
                    $pdo->prepare('UPDATE contabil_lancamentos SET status = ? WHERE id = ?')
                        ->execute([$novoStatus, $id]);

                    $msgStatus = $novoStatus === 'pago' ? 'Lançamento marcado como pago!' : 'Lançamento marcado como pendente.';
                    if (!empty($cur['fixo_id'])) {
                        $fid = (int) $cur['fixo_id'];
                        $sFx = $pdo->prepare('SELECT parcelas_total, parcelas_restantes FROM contabil_fixos WHERE id = ?');
                        $sFx->execute([$fid]);
                        $fx = $sFx->fetch();
                        if ($fx && $fx['parcelas_total'] !== null) {
                            $tot  = (int) $fx['parcelas_total'];
                            $rest = $fx['parcelas_restantes'] !== null ? (int) $fx['parcelas_restantes'] : $tot;
                            if ($novoStatus === 'pago') {
                                $novoRest = max(0, $rest - 1);
                                $novoAtivo = $novoRest > 0 ? 1 : 0;
                                $pdo->prepare('UPDATE contabil_fixos SET parcelas_restantes = ?, ativo = ? WHERE id = ?')
                                    ->execute([$novoRest, $novoAtivo, $fid]);
                                $msgStatus = $novoRest === 0
                                    ? "Pagamento registrado! Dívida quitada ({$tot}/{$tot}) 🎉"
                                    : "Pagamento registrado! Faltam {$novoRest} de {$tot} parcela(s).";
                            } else {
                                $novoRest = min($tot, $rest + 1);
                                $pdo->prepare('UPDATE contabil_fixos SET parcelas_restantes = ?, ativo = 1 WHERE id = ?')
                                    ->execute([$novoRest, $fid]);
                                $msgStatus = "Status revertido para pendente. Faltam {$novoRest} de {$tot} parcela(s).";
                            }
                        }
                    }
                    voltar_contabil($msgStatus, $mesAtual, $filtro);
                }
            }

        } elseif ($acao === 'excluir_lancamento') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $sFx = $pdo->prepare('SELECT fixo_id, substr(data_ref, 1, 7) AS ym FROM contabil_lancamentos WHERE id = ?');
                $sFx->execute([$id]);
                $rowFx = $sFx->fetch();
                if ($rowFx && !empty($rowFx['fixo_id'])) {
                    $_SESSION['fixos_ignorados'][$rowFx['ym']][(int) $rowFx['fixo_id']] = true;
                }
                $pdo->prepare('DELETE FROM contabil_lancamentos WHERE id = ?')->execute([$id]);
                voltar_contabil('Lançamento excluído.', $mesAtual, $filtro);
            }

        } elseif ($acao === 'criar_fixo') {
            $tipo      = ($_POST['tipo'] ?? '') === 'receita' ? 'receita' : 'despesa';
            $categoria = trim($_POST['categoria'] ?? 'Fixo') ?: 'Fixo';
            $descricao = trim($_POST['descricao'] ?? '');
            $valor     = parse_valor_brl($_POST['valor'] ?? '0');
            $dia       = max(1, min(31, (int) ($_POST['dia_vencimento'] ?? 5)));
            $parcRaw   = trim((string) ($_POST['parcelas_total'] ?? ''));
            $parcelas  = ($parcRaw !== '' && (int) $parcRaw > 0) ? min(360, (int) $parcRaw) : null;

            if ($descricao === '') {
                $erro = 'Informe uma descrição para o item fixo.';
            } elseif ($valor <= 0) {
                $erro = 'Informe um valor maior que zero.';
            } else {
                $pdo->prepare('INSERT INTO contabil_fixos (usuario_id, tipo, categoria, descricao, valor, dia_vencimento, parcelas_total, parcelas_restantes, ativo, sala_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)')
                    ->execute([$uid, $tipo, mb_substr($categoria, 0, 60), mb_substr($descricao, 0, 140), $valor, $dia, $parcelas, $parcelas, $projetoSalaVal]);
                $txtParc = $parcelas !== null ? " ({$parcelas} parcelas)" : ' (contínuo)';
                voltar_contabil("Item fixo{$txtParc} cadastrado e incluído automaticamente em {$mesRotulo}!", $mesAtual, $filtro);
            }

        } elseif ($acao === 'alternar_fixo') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare('UPDATE contabil_fixos SET ativo = 1 - ativo WHERE id = ?')->execute([$id]);
                unset($_SESSION['fixos_ignorados'][$mesAtual][$id]);
                voltar_contabil('Status do item fixo atualizado.', $mesAtual, $filtro);
            }

        } elseif ($acao === 'excluir_fixo') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare('DELETE FROM contabil_fixos WHERE id = ?')->execute([$id]);
                voltar_contabil('Item fixo removido.', $mesAtual, $filtro);
            }
        }
    }
}

// Lança automaticamente todos os gastos/receitas fixos ativos no mês visualizado (sem duplicar)
sincronizar_fixos_mes($pdo, $mesAtual, $dtMes, $uid, $projetoAtivoId);

// Consultas do mês selecionado
[$wMainL, $pMainL] = where_projeto_sql($projetoAtivoId, 'l');
$sLanc = $pdo->prepare("SELECT l.*, u.nome AS autor_nome,
                               f.parcelas_total AS fx_total, f.parcelas_restantes AS fx_restantes,
                               s.nome AS projeto_nome, s.cor AS projeto_cor
                        FROM contabil_lancamentos l
                        JOIN usuarios u ON u.id = l.usuario_id
                        LEFT JOIN contabil_fixos f ON f.id = l.fixo_id
                        LEFT JOIN salas s ON s.id = l.sala_id
                        WHERE l.data_ref LIKE ? AND {$wMainL}
                        ORDER BY l.data_ref DESC, l.id DESC");
$sLanc->execute(array_merge([$mesAtual . '-%'], $pMainL));
$lancamentosMes = $sLanc->fetchAll();

$totalReceitas = 0.0;
$totalDespesas = 0.0;
$pendenteReceitas = 0.0;
$pendenteDespesas = 0.0;
$despesasPorCat = [];

foreach ($lancamentosMes as $l) {
    $val = (float) $l['valor'];
    if ($l['tipo'] === 'receita') {
        $totalReceitas += $val;
        if ($l['status'] === 'pendente') $pendenteReceitas += $val;
    } else {
        $totalDespesas += $val;
        if ($l['status'] === 'pendente') $pendenteDespesas += $val;
        $cat = $l['categoria'] ?: 'Outros';
        $despesasPorCat[$cat] = ($despesasPorCat[$cat] ?? 0.0) + $val;
    }
}
arsort($despesasPorCat);
$saldoMes = $totalReceitas - $totalDespesas;
$margemPct = $totalReceitas > 0 ? round(($saldoMes / $totalReceitas) * 100, 1) : 0.0;

// Gastos e receitas fixas
[$wMainF, $pMainF] = where_projeto_sql($projetoAtivoId, 'f');
$sFixosMain = $pdo->prepare("SELECT f.*, u.nome AS autor_nome
                           FROM contabil_fixos f
                           JOIN usuarios u ON u.id = f.usuario_id
                           WHERE {$wMainF}
                           ORDER BY f.ativo DESC, f.tipo ASC, f.dia_vencimento ASC");
$sFixosMain->execute($pMainF);
$listaFixos = $sFixosMain->fetchAll();

$fixosDespesaMensal = 0.0;
$fixosReceitaMensal = 0.0;
$qtdFixosAtivos = 0;
foreach ($listaFixos as $fx) {
    if ((int) $fx['ativo'] !== 1) continue;
    $qtdFixosAtivos++;
    if ($fx['tipo'] === 'receita') $fixosReceitaMensal += (float) $fx['valor'];
    else $fixosDespesaMensal += (float) $fx['valor'];
}
$comprometimentoPct = $totalReceitas > 0 ? round(($fixosDespesaMensal / $totalReceitas) * 100, 1) : 0.0;

// Histórico dos últimos 6 meses para o gráfico de Fluxo de Caixa
$mesesSerie = [];
$inicioSerie = (clone $dtMes)->modify('-5 months');
for ($i = 0; $i < 6; $i++) {
    $d = (clone $inicioSerie)->modify("+{$i} months");
    $k = $d->format('Y-m');
    $mesesSerie[$k] = [
        'chave'    => $k,
        'label'    => mb_substr($mesesPt[$d->format('m')], 0, 3) . '/' . $d->format('y'),
        'receitas' => 0.0,
        'despesas' => 0.0,
    ];
}
$primeiroMesStr = $inicioSerie->format('Y-m') . '-01';
$ultimoMesStr   = $dtMes->format('Y-m') . '-31';
[$wMainH, $pMainH] = where_projeto_sql($projetoAtivoId);
$sHist = $pdo->prepare("SELECT substr(data_ref, 1, 7) AS ym, tipo, SUM(valor) AS total
                        FROM contabil_lancamentos
                        WHERE data_ref >= ? AND data_ref <= ? AND {$wMainH}
                        GROUP BY ym, tipo");
$sHist->execute(array_merge([$primeiroMesStr, $ultimoMesStr], $pMainH));
foreach ($sHist->fetchAll() as $hr) {
    $ym = $hr['ym'];
    if (!isset($mesesSerie[$ym])) continue;
    if ($hr['tipo'] === 'receita') $mesesSerie[$ym]['receitas'] = (float) $hr['total'];
    else $mesesSerie[$ym]['despesas'] = (float) $hr['total'];
}

// Filtra lançamentos exibidos na tabela
$lancFiltrados = array_values(array_filter($lancamentosMes, function ($l) use ($filtro) {
    if ($filtro === 'receita')  return $l['tipo'] === 'receita';
    if ($filtro === 'despesa')  return $l['tipo'] === 'despesa';
    if ($filtro === 'pendente') return $l['status'] === 'pendente';
    return true;
}));

$dadosGraficoMeses = array_values($mesesSerie);
$dadosGraficoCats  = [];
foreach ($despesasPorCat as $cNome => $cVal) {
    $dadosGraficoCats[] = ['categoria' => $cNome, 'valor' => round($cVal, 2)];
}

// Identifica fixos que já possuem lançamento pendente neste mês (já contabilizados no saldo do mês, mas ainda não decrementaram parcelas_restantes)
$fixosPendentesMes = [];
$receitaAvulsaMes  = 0.0;
$despesaAvulsaMes  = 0.0;
foreach ($lancamentosMes as $lm) {
    $fidLm = (int) ($lm['fixo_id'] ?? 0);
    if ($fidLm > 0) {
        if ($lm['status'] === 'pendente') {
            $fixosPendentesMes[$fidLm] = true;
        }
    } else {
        if ($lm['tipo'] === 'receita') $receitaAvulsaMes += (float) $lm['valor'];
        else $despesaAvulsaMes += (float) $lm['valor'];
    }
}

$fixosProjecao = [];
$qtdDividasAtivas = 0;
$totalDividasRestante = 0.0;
foreach ($listaFixos as $fx) {
    if ((int) $fx['ativo'] !== 1) continue;
    $fid = (int) $fx['id'];
    $rest = ($fx['parcelas_total'] !== null && (int) $fx['parcelas_total'] > 0)
        ? (int) ($fx['parcelas_restantes'] ?? $fx['parcelas_total'])
        : null;
    // Evita cobrar em dobro a parcela pendente que já entrou no saldo do mês atual
    $restFuturo = ($rest !== null && !empty($fixosPendentesMes[$fid])) ? max(0, $rest - 1) : $rest;
    if ($fx['tipo'] !== 'receita' && $restFuturo !== null && $restFuturo > 0) {
        $qtdDividasAtivas++;
        $totalDividasRestante += (float) $fx['valor'] * $restFuturo;
    }
    $fixosProjecao[] = [
        'tipo'      => $fx['tipo'],
        'descricao' => $fx['descricao'],
        'valor'     => (float) $fx['valor'],
        'restantes' => $restFuturo,
    ];
}
$receitaVarProj  = round($receitaAvulsaMes, 2);
$receitaBaseProj = round($totalReceitas > 0 ? $totalReceitas : $fixosReceitaMensal, 2);
$gastoVarProj    = round($despesaAvulsaMes, 2);

// Saldo real acumulado em caixa até o fim do mês selecionado
[$wMainC, $pMainC] = where_projeto_sql($projetoAtivoId);
$sCaixa = $pdo->prepare("SELECT
    COALESCE(SUM(CASE WHEN tipo = 'receita' THEN valor ELSE -valor END), 0) AS saldo_caixa
    FROM contabil_lancamentos
    WHERE data_ref <= ? AND {$wMainC}");
$sCaixa->execute(array_merge([$mesAtual . '-31'], $pMainC));
$saldoCaixaReal = round((float) $sCaixa->fetchColumn(), 2);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Contábil · GS Group</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
    <script src="theme.js"></script>
</head>
<body class="app">
    <?php include 'nav.php'; ?>

    <main class="conteudo contabil-main" id="contabil-main">
        <script type="application/json" id="contabil-dados"><?= json_encode([
            'meses'        => $dadosGraficoMeses,
            'cats'         => $dadosGraficoCats,
            'mesAtual'     => $mesAtual,
            'fixosProj'    => $fixosProjecao,
            'receitaBase'  => $receitaBaseProj,
            'receitaVar'   => $receitaVarProj,
            'gastoVarBase' => $gastoVarProj,
            'saldoCaixa'   => $saldoCaixaReal,
        ], JSON_UNESCAPED_UNICODE) ?></script>
        <!-- Seletor de Projeto no Topo (Contabilidade Individualizada por Projeto) -->
        <section class="card contabil-proj-switcher" style="border-top: 4px solid <?= e($projetoCor) ?>">
            <div class="contabil-proj-switcher-head">
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap">
                    <span class="lateral-titulo" style="letter-spacing:.08em">📁 Alternar Contabilidade do Projeto</span>
                    <span class="pill" style="font-size:.76rem">Isolada por projeto</span>
                </div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap">
                    <form method="get" style="display:inline-flex; margin:0" class="contabil-proj-form">
                        <input type="hidden" name="mes" value="<?= e($mesAtual) ?>">
                        <input type="hidden" name="filtro" value="<?= e($filtro) ?>">
                        <select name="projeto" aria-label="Selecionar projeto da contabilidade" style="padding:6px 11px; font-size:.84rem; font-weight:600">
                            <?php foreach ($projetosContabil as $pcSel): ?>
                                <option value="<?= (int) $pcSel['id'] ?>" <?= $projetoAtivoId === (int) $pcSel['id'] ? 'selected' : '' ?>>
                                    📁 <?= e($pcSel['nome']) ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="0" <?= $projetoAtivoId === 0 ? 'selected' : '' ?>>🏢 Geral (Sem projeto)</option>
                        </select>
                    </form>
                    <?php if ($projetoAtual): ?>
                        <a class="botao secundario" href="projetos.php?projeto=<?= (int) $projetoAtual['id'] ?>" style="padding:6px 12px; font-size:.8rem">↗ Abrir projeto</a>
                    <?php else: ?>
                        <a class="botao secundario" href="projetos.php?nova=1" style="padding:6px 12px; font-size:.8rem">➕ Novo projeto</a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="contabil-proj-tabs" role="tablist" aria-label="Projetos">
                <?php foreach ($projetosContabil as $pcTab):
                    $ativoTab = ($projetoAtivoId === (int) $pcTab['id']);
                    $corTab = cor_valida($pcTab['cor'] ?? '#4f46e5');
                ?>
                    <a href="contabil.php?projeto=<?= (int) $pcTab['id'] ?>&amp;mes=<?= e($mesAtual) ?>&amp;filtro=<?= e($filtro) ?>"
                       class="contabil-proj-tab<?= $ativoTab ? ' ativo' : '' ?>"
                       style="<?= $ativoTab ? ('border-color:' . e($corTab) . '; box-shadow: 0 0 0 2px color-mix(in srgb, ' . e($corTab) . ' 22%, transparent)') : '' ?>">
                        <span class="sala-dot" style="background:<?= e($corTab) ?>"></span>
                        <span><?= e($pcTab['nome']) ?></span>
                    </a>
                <?php endforeach; ?>
                <a href="contabil.php?projeto=0&amp;mes=<?= e($mesAtual) ?>&amp;filtro=<?= e($filtro) ?>"
                   class="contabil-proj-tab<?= $projetoAtivoId === 0 ? ' ativo' : '' ?>">
                    <span class="sala-dot" style="background:#64748b"></span>
                    <span>Geral (Sem projeto)</span>
                </a>
            </div>
        </section>

        <!-- Cabeçalho e controle de período -->
        <section class="card contabil-topo">
            <div>
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap">
                    <h1>💰 Contábil · <?= e($projetoRotulo) ?></h1>
                    <?= selos_cargos($usuario) ?>
                </div>
                <p class="suave">Fluxo de caixa, gráficos, gastos fixos e projeções exclusivos de <strong><?= e($projetoRotulo) ?></strong> em <strong><?= e($mesRotulo) ?></strong>.</p>
            </div>
            <div class="contabil-mes-nav">
                <a class="botao secundario" href="contabil.php?projeto=<?= $projetoAtivoId ?>&amp;mes=<?= e($mesAnt) ?>" title="Mês anterior">◀</a>
                <form method="get" style="display:inline-flex; margin:0" class="contabil-mes-form">
                    <input type="hidden" name="projeto" value="<?= $projetoAtivoId ?>">
                    <input type="month" name="mes" value="<?= e($mesAtual) ?>" aria-label="Selecionar mês">
                </form>
                <a class="botao secundario" href="contabil.php?projeto=<?= $projetoAtivoId ?>&amp;mes=<?= e($mesProx) ?>" title="Próximo mês">▶</a>
                <details class="export-menu">
                    <summary class="botao secundario" title="Exportar resumo e lançamentos deste projeto">⬇️ Exportar ▾</summary>
                    <div class="export-lista">
                        <a href="contabil.php?exportar=pdf&amp;projeto=<?= $projetoAtivoId ?>&amp;mes=<?= e($mesAtual) ?>" target="_blank" rel="noopener">📕 Resumo em PDF</a>
                        <a href="contabil.php?exportar=xls&amp;projeto=<?= $projetoAtivoId ?>&amp;mes=<?= e($mesAtual) ?>">📗 Planilha Excel (.xls)</a>
                        <a href="contabil.php?exportar=csv&amp;projeto=<?= $projetoAtivoId ?>&amp;mes=<?= e($mesAtual) ?>">📊 Planilha CSV (.csv)</a>
                        <a href="contabil.php?exportar=txt&amp;projeto=<?= $projetoAtivoId ?>&amp;mes=<?= e($mesAtual) ?>">📄 Resumo em Texto (.txt)</a>
                        <a href="contabil.php?exportar=json&amp;projeto=<?= $projetoAtivoId ?>&amp;mes=<?= e($mesAtual) ?>">🧾 Dados em JSON (.json)</a>
                    </div>
                </details>
            </div>
        </section>

        <?php if ($erro): ?><p class="msg erro"><?= e($erro) ?></p><?php endif; ?>
        <?php if ($sucesso): ?><p class="msg ok"><?= e($sucesso) ?></p><?php endif; ?>

        <!-- 4 Cards KPI -->
        <section class="contabil-kpis">
            <article class="card kpi-card kpi-rec">
                <span class="kpi-label">📈 Receitas no mês</span>
                <strong class="kpi-valor"><?= brl($totalReceitas) ?></strong>
                <span class="kpi-sub"><?= $pendenteReceitas > 0 ? 'A receber: ' . brl($pendenteReceitas) : 'Tudo recebido' ?></span>
            </article>
            <article class="card kpi-card kpi-desp">
                <span class="kpi-label">📉 Despesas no mês</span>
                <strong class="kpi-valor"><?= brl($totalDespesas) ?></strong>
                <span class="kpi-sub"><?= $pendenteDespesas > 0 ? 'A pagar: ' . brl($pendenteDespesas) : 'Tudo quitado' ?></span>
            </article>
            <article class="card kpi-card <?= $saldoMes >= 0 ? 'kpi-saldo-pos' : 'kpi-saldo-neg' ?>">
                <span class="kpi-label">🏦 Saldo líquido</span>
                <strong class="kpi-valor"><?= brl($saldoMes) ?></strong>
                <span class="kpi-sub">Margem: <strong><?= number_format($margemPct, 1, ',', '.') ?>%</strong> sobre receitas</span>
            </article>
            <article class="card kpi-card kpi-fixo">
                <span class="kpi-label">🔁 Gastos fixos / mês</span>
                <strong class="kpi-valor"><?= brl($fixosDespesaMensal) ?></strong>
                <span class="kpi-sub">Anual: <?= brl($fixosDespesaMensal * 12) ?> · <?= number_format($comprometimentoPct, 1, ',', '.') ?>% da receita</span>
            </article>
        </section>

        <!-- Gráficos (retrátil) -->
        <details class="contabil-sec" data-sec="graficos" open>
            <summary class="contabil-sec-sum">
                <span>📊 Gráficos · Fluxo de Caixa e Despesas por Categoria</span>
                <span class="sec-chevron">▾</span>
            </summary>
            <section class="contabil-graficos contabil-sec-body">
            <article class="card">
                <div class="admin-topo">
                    <div>
                        <h2>📊 Fluxo de Caixa (6 meses)</h2>
                        <p class="suave" style="font-size:.84rem">Comparativo mensal entre receitas, despesas e linha de saldo.</p>
                    </div>
                    <div class="grafico-legenda-inline">
                        <span><i style="background:#10b981"></i> Receitas</span>
                        <span><i style="background:#ef4444"></i> Despesas</span>
                        <span><i style="background:#4f46e5"></i> Saldo</span>
                    </div>
                </div>
                <div class="canvas-wrap">
                    <canvas id="grafico-fluxo" height="250"></canvas>
                </div>
            </article>

            <article class="card">
                <div>
                    <h2>🍩 Despesas por Categoria</h2>
                    <p class="suave" style="font-size:.84rem">Distribuição dos gastos em <?= e($mesRotulo) ?>.</p>
                </div>
                <div class="donut-layout">
                    <div class="canvas-wrap donut-box">
                        <canvas id="grafico-categorias" height="210"></canvas>
                    </div>
                    <div id="legenda-categorias" class="cat-legenda"></div>
                </div>
            </article>
            </section>
        </details>

        <!-- Lançamento rápido + Gastos Fixos (retrátil) -->
        <details class="contabil-sec" data-sec="lanc-fixos" open>
            <summary class="contabil-sec-sum">
                <span>➕ Novo Lançamento & 🔁 Gastos Fixos (<?= $qtdFixosAtivos ?> ativo(s))</span>
                <span class="sec-chevron">▾</span>
            </summary>
            <section class="contabil-grid-2 contabil-sec-body">
            <!-- Novo Lançamento -->
            <form class="card" method="post">
                <h2>➕ Novo lançamento</h2>
                <?= csrf_campo() ?>
                <input type="hidden" name="acao" value="criar_lancamento">
                <input type="hidden" name="projeto" value="<?= $projetoAtivoId ?>">
                <input type="hidden" name="mes" value="<?= e($mesAtual) ?>">
                <input type="hidden" name="filtro" value="<?= e($filtro) ?>">

                <div class="contabil-form-grid">
                    <label>Tipo
                        <select name="tipo" id="lanc-tipo">
                            <option value="despesa">📉 Despesa (Saída)</option>
                            <option value="receita">📈 Receita (Entrada)</option>
                        </select>
                    </label>
                    <label>Categoria
                        <select name="categoria" id="lanc-categoria">
                            <?php foreach ($categoriasDespesa as $cat): ?>
                                <option value="<?= e($cat) ?>"><?= e($cat) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Valor (R$)
                        <input type="text" name="valor" required placeholder="0,00" inputmode="decimal">
                    </label>
                    <label>Data
                        <input type="date" name="data_ref" required value="<?= e($mesAtual === date('Y-m') ? date('Y-m-d') : ($mesAtual . '-01')) ?>">
                    </label>
                    <label>Status
                        <select name="status">
                            <option value="pago">✅ Pago / Recebido</option>
                            <option value="pendente">⏳ Pendente</option>
                        </select>
                    </label>
                    <label>Frequência
                        <select name="frequencia" id="lanc-frequencia">
                            <option value="unico">1️⃣ Único (avulso)</option>
                            <option value="fixo">🔁 Fixo (mensal)</option>
                        </select>
                    </label>
                    <label id="lanc-parcelas-wrap" hidden>Parcelas (opcional)
                        <input type="number" name="parcelas_total" id="lanc-parcelas" min="1" max="360" placeholder="Contínuo (vazio)">
                    </label>

                </div>

                <label>Descrição
                    <input type="text" name="descricao" required maxlength="160" placeholder="Ex: Servidor VPS, Mensalidade cliente, Energia...">
                </label>

                <div class="acoes">
                    <button type="submit">💾 Registrar lançamento</button>
                </div>
            </form>

            <!-- Gastos / Receitas Fixas -->
            <article class="card">
                <div class="admin-topo">
                    <div>
                        <h2>🔁 Gastos & Receitas Fixas</h2>
                        <p class="suave" style="font-size:.84rem"><?= $qtdFixosAtivos ?> ativo(s) · Fixos mensais: <strong><?= brl($fixosDespesaMensal) ?></strong><?= $fixosReceitaMensal > 0 ? ' · Rec. fixas: <strong>' . brl($fixosReceitaMensal) . '</strong>' : '' ?></p>
                    </div>
                    <span class="pill" title="Todos os itens fixos ativos entram automaticamente nos lançamentos, KPIs e gráficos de cada mês">🔁 Automático todo mês</span>
                </div>

                <details class="fixo-retratil">
                    <summary class="quadro-form-summary">➕ Adicionar gasto / dívida fixa</summary>
                    <form method="post" class="fixo-form-simples">
                        <?= csrf_campo() ?>
                        <input type="hidden" name="acao" value="criar_fixo">
                        <input type="hidden" name="projeto" value="<?= $projetoAtivoId ?>">
                        <input type="hidden" name="mes" value="<?= e($mesAtual) ?>">

                        <div class="contabil-form-grid">
                            <label>Tipo
                                <select name="tipo">
                                    <option value="despesa">📉 Gasto / Dívida</option>
                                    <option value="receita">📈 Receita fixa</option>
                                </select>
                            </label>
                            <label>Categoria
                                <input type="text" name="categoria" maxlength="60" placeholder="Categoria" value="Aluguel / Contas">
                            </label>
                            <label>Valor (R$)
                                <input type="text" name="valor" required placeholder="0,00" inputmode="decimal">
                            </label>
                            <label>Dia venc.
                                <input type="number" name="dia_vencimento" min="1" max="31" value="5">
                            </label>
                            <label>Duração (meses)
                                <input type="number" name="parcelas_total" min="1" max="360" placeholder="Contínuo">
                            </label>
                        </div>

                        <label>Descrição
                            <input type="text" name="descricao" required maxlength="140" placeholder="Ex: Aluguel, Servidor VPS, Notebook 10x...">
                        </label>

                        <div class="acoes">
                            <button type="submit">💾 Salvar fixo</button>
                        </div>
                    </form>
                </details>

                <?php if ($listaFixos): ?>
                    <div class="fixos-lista">
                        <?php foreach ($listaFixos as $fx):
                            $temPrazo = $fx['parcelas_total'] !== null && (int) $fx['parcelas_total'] > 0;
                            $totP     = $temPrazo ? (int) $fx['parcelas_total'] : 0;
                            $restP    = $temPrazo ? (int) ($fx['parcelas_restantes'] ?? $totP) : 0;
                            $pagasP   = max(0, $totP - $restP);
                            $pctPago  = $totP > 0 ? round(($pagasP / $totP) * 100) : 0;
                        ?>
                            <div class="fixo-item<?= (int) $fx['ativo'] ? '' : ' inativo' ?>">
                                <div class="fixo-info">
                                    <strong>
                                        <?= $fx['tipo'] === 'receita' ? '📈' : '📉' ?> <?= e($fx['descricao']) ?>
                                        <?php if ($temPrazo): ?>
                                            <?php if ($restP <= 0): ?>
                                                <span class="pill ok-pill" style="margin-left:5px; font-size:.7rem">✅ Quitado (<?= $totP ?>/<?= $totP ?>)</span>
                                            <?php else: ?>
                                                <span class="pill divida-pill" style="margin-left:5px; font-size:.7rem">⏳ Faltam <?= $restP ?>/<?= $totP ?></span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="pill" style="margin-left:5px; font-size:.68rem">🔁 Contínuo</span>
                                        <?php endif; ?>
                                    </strong>
                                    <span class="suave" style="font-size:.8rem"><?= e($fx['categoria']) ?> · Todo dia <?= (int) $fx['dia_vencimento'] ?><?= $temPrazo ? " · Pagas: {$pagasP}/{$totP}" : '' ?></span>
                                    <?php if ($temPrazo): ?>
                                        <div class="divida-barra" title="<?= $pctPago ?>% quitado">
                                            <span style="width: <?= $pctPago ?>%"></span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="fixo-dir">
                                    <strong class="<?= $fx['tipo'] === 'receita' ? 'val-pos' : 'val-neg' ?>"><?= brl($fx['valor']) ?></strong>
                                    <form method="post" style="margin:0; display:inline-flex">
                                        <?= csrf_campo() ?>
                                        <input type="hidden" name="acao" value="alternar_fixo">
                                        <input type="hidden" name="projeto" value="<?= $projetoAtivoId ?>">
                                        <input type="hidden" name="mes" value="<?= e($mesAtual) ?>">
                                        <input type="hidden" name="id" value="<?= (int) $fx['id'] ?>">
                                        <button type="submit" class="mini" title="<?= (int) $fx['ativo'] ? 'Pausar' : 'Reativar' ?>"><?= (int) $fx['ativo'] ? '⏸️' : '▶️' ?></button>
                                    </form>
                                    <form method="post" style="margin:0; display:inline-flex" data-confirm="Remover este item fixo?">
                                        <?= csrf_campo() ?>
                                        <input type="hidden" name="acao" value="excluir_fixo">
                                        <input type="hidden" name="projeto" value="<?= $projetoAtivoId ?>">
                                        <input type="hidden" name="mes" value="<?= e($mesAtual) ?>">
                                        <input type="hidden" name="id" value="<?= (int) $fx['id'] ?>">
                                        <button type="submit" class="mini" title="Excluir">🗑️</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="suave" style="font-size:.88rem">Nenhum gasto ou receita fixa cadastrado ainda.</p>
                <?php endif; ?>
            </article>
            </section>
        </details>

        <!-- Tabela de Lançamentos do Mês (retrátil) -->
        <details class="contabil-sec" data-sec="tabela" open>
            <summary class="contabil-sec-sum">
                <span>📋 Lançamentos de <?= e($mesRotulo) ?> (<?= count($lancFiltrados) ?>)</span>
                <span class="sec-chevron">▾</span>
            </summary>
            <section class="card contabil-sec-body">
            <div class="admin-topo">
                <h2>📋 Lançamentos de <?= e($mesRotulo) ?> (<?= count($lancFiltrados) ?>)</h2>
                <div class="auth-tabs">
                    <a href="contabil.php?projeto=<?= $projetoAtivoId ?>&amp;mes=<?= e($mesAtual) ?>&amp;filtro=todos" class="<?= $filtro === 'todos' ? 'ativo' : '' ?>">Todos</a>
                    <a href="contabil.php?projeto=<?= $projetoAtivoId ?>&amp;mes=<?= e($mesAtual) ?>&amp;filtro=receita" class="<?= $filtro === 'receita' ? 'ativo' : '' ?>">📈 Receitas</a>
                    <a href="contabil.php?projeto=<?= $projetoAtivoId ?>&amp;mes=<?= e($mesAtual) ?>&amp;filtro=despesa" class="<?= $filtro === 'despesa' ? 'ativo' : '' ?>">📉 Despesas</a>
                    <a href="contabil.php?projeto=<?= $projetoAtivoId ?>&amp;mes=<?= e($mesAtual) ?>&amp;filtro=pendente" class="<?= $filtro === 'pendente' ? 'ativo' : '' ?>">⏳ Pendentes</a>
                </div>
            </div>

            <?php if ($lancFiltrados): ?>
                <div class="tabela-wrap">
                    <table class="tabela">
                        <thead>
                            <tr>
                                <th>Data</th>
                                <th>Descrição</th>
                                <th>Categoria</th>
                                <th>Status</th>
                                <th style="text-align:right">Valor</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($lancFiltrados as $l): ?>
                                <tr>
                                    <td><?= date('d/m/Y', strtotime($l['data_ref'])) ?></td>
                                    <td>
                                        <strong><?= e($l['descricao']) ?></strong>
                                        <?php if (!empty($l['fixo_id'])): ?>
                                            <span class="pill" style="margin-left:6px; font-size:.7rem">🔁 Fixa</span>
                                            <?php if ($l['fx_total'] !== null && (int) $l['fx_total'] > 0):
                                                $rL = (int) ($l['fx_restantes'] ?? 0);
                                                $tL = (int) $l['fx_total'];
                                            ?>
                                                <?php if ($rL <= 0): ?>
                                                    <span class="pill ok-pill" style="margin-left:4px; font-size:.7rem">✅ Quitado (<?= $tL ?>/<?= $tL ?>)</span>
                                                <?php else: ?>
                                                    <span class="pill divida-pill" style="margin-left:4px; font-size:.7rem">⏳ Faltam <?= $rL ?>/<?= $tL ?></span>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="pill" style="margin-left:6px; font-size:.7rem; opacity:.85">1️⃣ Única</span>
                                        <?php endif; ?>
                                        <?php if (!empty($l['sala_id']) && !empty($l['projeto_nome'])): ?>
                                            <a href="projetos.php?projeto=<?= (int) $l['sala_id'] ?>" class="pill" style="margin-left:6px; font-size:.7rem; text-decoration:none; border-color:<?= e(cor_valida($l['projeto_cor'] ?? '')) ?>">
                                                <span class="sala-dot" style="display:inline-block; width:7px; height:7px; margin-right:4px; background:<?= e(cor_valida($l['projeto_cor'] ?? '')) ?>"></span><?= e($l['projeto_nome']) ?>
                                            </a>
                                        <?php endif; ?>
                                        <div class="suave" style="font-size:.75rem">por <?= e($l['autor_nome']) ?></div>
                                    </td>
                                    <td><span class="pill"><?= e($l['categoria']) ?></span></td>
                                    <td>
                                        <form method="post" style="margin:0; display:inline-flex">
                                            <?= csrf_campo() ?>
                                            <input type="hidden" name="acao" value="alternar_status">
                                            <input type="hidden" name="projeto" value="<?= $projetoAtivoId ?>">
                                            <input type="hidden" name="mes" value="<?= e($mesAtual) ?>">
                                            <input type="hidden" name="filtro" value="<?= e($filtro) ?>">
                                            <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                                            <button type="submit" class="status-pill <?= $l['status'] === 'pago' ? 'ok-pill' : 'hoje' ?>" style="cursor:pointer; border:none">
                                                <?= $l['status'] === 'pago' ? '✅ Pago' : '⏳ Pendente' ?>
                                            </button>
                                        </form>
                                    </td>
                                    <td style="text-align:right; font-weight:700" class="<?= $l['tipo'] === 'receita' ? 'val-pos' : 'val-neg' ?>">
                                        <?= $l['tipo'] === 'receita' ? '+ ' : '− ' ?><?= brl($l['valor']) ?>
                                    </td>
                                    <td class="acoes-cel">
                                        <form method="post" style="margin:0; display:inline-flex" data-confirm="Excluir este lançamento?">
                                            <?= csrf_campo() ?>
                                            <input type="hidden" name="acao" value="excluir_lancamento">
                                            <input type="hidden" name="projeto" value="<?= $projetoAtivoId ?>">
                                            <input type="hidden" name="mes" value="<?= e($mesAtual) ?>">
                                            <input type="hidden" name="filtro" value="<?= e($filtro) ?>">
                                            <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                                            <button type="submit" class="icone" title="Excluir">🗑️</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="suave" style="text-align:center; padding: 20px 0">Nenhum lançamento encontrado neste filtro.</p>
            <?php endif; ?>
            </section>
        </details>

        <!-- Projeção do Fluxo de Caixa (retrátil) -->
        <details class="contabil-sec" data-sec="projecao">
            <summary class="contabil-sec-sum">
                <span>📈 Projeção do Fluxo de Caixa (Lucro × Gasto × Meses)</span>
                <span class="sec-chevron">▾</span>
            </summary>
            <section class="card contabil-sec-body">
            <div class="admin-topo">
                <div>
                    <h2>📈 Projeção do Fluxo de Caixa (Lucro × Gasto × Meses)</h2>
                    <p class="suave" style="font-size:.84rem">
                        Soma direta do líquido que sobra mês a mês: entradas de <strong><?= brl($receitaBaseProj) ?>/mês</strong><?= $qtdDividasAtivas > 0 ? (' e <strong>' . $qtdDividasAtivas . ' dívida(s)</strong> somando ' . brl($totalDividasRestante) . ' a quitar') : '' ?>.
                    </p>
                </div>
                <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap">
                    <div class="grafico-legenda-inline">
                        <span><i style="background:#10b981"></i> Líquido acumulado</span>
                        <span><i style="background:#4f46e5"></i> Líquido/mês</span>
                        <span><i style="background:#ef4444"></i> Gasto/mês</span>
                    </div>
                    <label style="display:inline-flex; align-items:center; gap:6px; font-size:.82rem; color:var(--texto-suave); margin:0">
                        Meses:
                        <input type="number" id="proj-meses" min="1" max="120" value="12" aria-label="Quantidade de meses da projeção" style="width:74px; padding:5px 8px; font-size:.84rem; text-align:center">
                    </label>
                </div>
            </div>

            <div class="proj-resumo-grid">
                <div class="proj-stat"><span>Entradas no período</span><strong id="proj-tot-rec" class="val-pos">—</strong></div>
                <div class="proj-stat"><span>Gastos & dívidas</span><strong id="proj-tot-desp" class="val-neg">—</strong></div>
                <div class="proj-stat"><span>Líquido médio / mês</span><strong id="proj-med-lucro">—</strong></div>
                <div class="proj-stat"><span>Líquido acumulado final</span><strong id="proj-tot-lucro">—</strong></div>
            </div>

            <div class="canvas-wrap">
                <canvas id="grafico-projecao" height="250"></canvas>
            </div>

            <details class="fixo-retratil">
                <summary class="quadro-form-summary">📅 Ver detalhamento mês a mês</summary>
                <div class="tabela-wrap" style="margin-top: 12px">
                    <table class="tabela">
                        <thead>
                            <tr>
                                <th>Mês</th>
                                <th style="text-align:right">Entradas</th>
                                <th style="text-align:right">Gastos (Fixos + Variáveis)</th>
                                <th style="text-align:right">Líquido do mês</th>
                                <th style="text-align:right">Líquido acumulado</th>
                            </tr>
                        </thead>
                        <tbody id="proj-tabela-corpo"></tbody>
                    </table>
                </div>
            </details>
            </section>
        </details>

        <!-- Calculadora Financeira Rápida (retrátil) -->
        <details class="contabil-sec" data-sec="calculadora">
            <summary class="contabil-sec-sum">
                <span>🧮 Calculadora Financeira Rápida</span>
                <span class="sec-chevron">▾</span>
            </summary>
            <section class="card contabil-sec-body">
            <h2>🧮 Calculadora Financeira Rápida</h2>
            <div class="calc-grid">
                <div class="calc-box">
                    <strong>👥 Rateio por pessoa</strong>
                    <div class="calc-campos">
                        <input type="number" step="0.01" id="calc-rateio-val" placeholder="Valor total (R$)" value="<?= number_format($fixosDespesaMensal, 2, '.', '') ?>">
                        <input type="number" min="1" id="calc-rateio-qtd" placeholder="Pessoas" value="4">
                    </div>
                    <p class="calc-res" id="calc-rateio-res">—</p>
                </div>

                <div class="calc-box">
                    <strong>📊 Porcentagem / Taxa / Desconto</strong>
                    <div class="calc-campos">
                        <input type="number" step="0.01" id="calc-pct-val" placeholder="Valor base (R$)" value="1000">
                        <input type="number" step="0.1" id="calc-pct-taxa" placeholder="%" value="15">
                    </div>
                    <p class="calc-res" id="calc-pct-res">—</p>
                </div>

                <div class="calc-box">
                    <strong>🎯 Projeção de Reserva / Meta</strong>
                    <div class="calc-campos">
                        <input type="number" step="0.01" id="calc-meta-mes" placeholder="Reserva/mês (R$)" value="<?= number_format(max(0, $saldoMes), 2, '.', '') ?>">
                        <input type="number" min="1" id="calc-meta-qtd" placeholder="Meses" value="12">
                    </div>
                    <p class="calc-res" id="calc-meta-res">—</p>
                </div>
            </div>
            </section>
        </details>
    </main>

    <script>
    (function () {
        var catsDesp = <?= json_encode($categoriasDespesa, JSON_UNESCAPED_UNICODE) ?>;
        var catsRec  = <?= json_encode($categoriasReceita, JSON_UNESCAPED_UNICODE) ?>;
        var mainEl = document.getElementById('contabil-main');
        var serieMeses = [];
        var serieCats  = [];
        var mesAtualRef = <?= json_encode($mesAtual) ?>;
        var fixosProj  = [];
        var receitaBaseDados  = <?= json_encode($receitaBaseProj) ?>;
        var receitaVarDados   = <?= json_encode($receitaVarProj) ?>;
        var gastoVarBaseDados = <?= json_encode($gastoVarProj) ?>;
        var saldoCaixaDados   = <?= json_encode($saldoCaixaReal) ?>;
        var carregando = false;

        function lerDadosGraficos() {
            var tag = document.getElementById('contabil-dados');
            if (!tag) return;
            try {
                var d = JSON.parse(tag.textContent || '{}');
                serieMeses  = d.meses || [];
                serieCats   = d.cats || [];
                if (d.mesAtual) mesAtualRef = d.mesAtual;
                fixosProj   = d.fixosProj || [];
                if (typeof d.receitaBase === 'number') receitaBaseDados = d.receitaBase;
                if (typeof d.receitaVar === 'number') receitaVarDados = d.receitaVar;
                if (typeof d.gastoVarBase === 'number') gastoVarBaseDados = d.gastoVarBase;
                if (typeof d.saldoCaixa === 'number') saldoCaixaDados = d.saldoCaixa;
            } catch (e) {}
        }

        function fmtBrl(n) {
            return 'R$ ' + (Number(n) || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        // ===== Calculadora Rápida =====
        function atualizarCalc() {
            var rvEl = document.getElementById('calc-rateio-val');
            if (!rvEl) return;
            var rv = parseFloat(rvEl.value) || 0;
            var rq = Math.max(1, parseInt(document.getElementById('calc-rateio-qtd').value, 10) || 1);
            document.getElementById('calc-rateio-res').textContent = fmtBrl(rv / rq) + ' por pessoa (' + rq + 'x)';

            var pv = parseFloat(document.getElementById('calc-pct-val').value) || 0;
            var pt = parseFloat(document.getElementById('calc-pct-taxa').value) || 0;
            var parte = pv * (pt / 100);
            document.getElementById('calc-pct-res').textContent = pt + '% = ' + fmtBrl(parte) + ' · +taxa: ' + fmtBrl(pv + parte) + ' · -desc: ' + fmtBrl(pv - parte);

            var mv = parseFloat(document.getElementById('calc-meta-mes').value) || 0;
            var mq = Math.max(1, parseInt(document.getElementById('calc-meta-qtd').value, 10) || 1);
            document.getElementById('calc-meta-res').textContent = 'Total em ' + mq + ' meses: ' + fmtBrl(mv * mq);
        }

        function vincularControles() {
            var selTipo = document.getElementById('lanc-tipo');
            var selCat  = document.getElementById('lanc-categoria');
            if (selTipo && selCat) {
                selTipo.addEventListener('change', function () {
                    var lista = selTipo.value === 'receita' ? catsRec : catsDesp;
                    selCat.innerHTML = lista.map(function (c) {
                        return '<option value="' + c.replace(/"/g, '&quot;') + '">' + c + '</option>';
                    }).join('');
                });
            }

            var selFreq  = document.getElementById('lanc-frequencia');
            var wrapParc = document.getElementById('lanc-parcelas-wrap');
            var inpParc  = document.getElementById('lanc-parcelas');
            if (selFreq && wrapParc) {
                function atualizarFreq() {
                    var ehFixo = selFreq.value === 'fixo';
                    wrapParc.hidden = !ehFixo;
                    if (!ehFixo && inpParc) inpParc.value = '';
                }
                selFreq.addEventListener('change', atualizarFreq);
                atualizarFreq();
            }

            ['calc-rateio-val','calc-rateio-qtd','calc-pct-val','calc-pct-taxa','calc-meta-mes','calc-meta-qtd'].forEach(function (id) {
                var el = document.getElementById(id);
                if (el) el.addEventListener('input', atualizarCalc);
            });
            var selProj = document.getElementById('proj-meses');
            if (selProj) {
                try {
                    var mSalvo = parseInt(localStorage.getItem('contabil_proj_meses_v1') || '', 10);
                    if (mSalvo >= 1 && mSalvo <= 120) selProj.value = String(mSalvo);
                } catch (e) {}
                var sincronizarLinksExport = function () {
                    var mVal = Math.min(120, Math.max(1, parseInt(selProj.value, 10) || 12));
                    document.querySelectorAll('a[href*="exportar="]').forEach(function (a) {
                        var h = a.getAttribute('href') || '';
                        h = h.replace(/([&?])proj_meses=\d+/g, '');
                        a.setAttribute('href', h + (h.indexOf('?') === -1 ? '?' : '&') + 'proj_meses=' + mVal);
                    });
                };
                var aoMudarMeses = function () {
                    var v = parseInt(selProj.value, 10);
                    if (!isNaN(v) && v >= 1 && v <= 120) {
                        try { localStorage.setItem('contabil_proj_meses_v1', String(v)); } catch (e) {}
                    }
                    sincronizarLinksExport();
                    desenharProjecao();
                };
                sincronizarLinksExport();
                selProj.addEventListener('input', aoMudarMeses);
                selProj.addEventListener('change', aoMudarMeses);
            }

            // Persiste estado aberto/fechado das abas retráteis e redesenha gráficos ao abrir
            var CHAVE_SEC = 'contabil_secoes_v1';
            var salvoSec = {};
            try { salvoSec = JSON.parse(localStorage.getItem(CHAVE_SEC) || '{}'); } catch (e) {}
            document.querySelectorAll('details.contabil-sec[data-sec]').forEach(function (det) {
                var k = det.dataset.sec;
                if (typeof salvoSec[k] === 'boolean') det.open = salvoSec[k];
                det.addEventListener('toggle', function () {
                    salvoSec[k] = det.open;
                    try { localStorage.setItem(CHAVE_SEC, JSON.stringify(salvoSec)); } catch (e) {}
                    if (det.open && (k === 'graficos' || k === 'projecao')) {
                        requestAnimationFrame(desenharTudo);
                    }
                });
            });

            atualizarCalc();
        }

        // ===== Gráficos Canvas HiDPI (sem dependências externas) =====
        function corCss(varNome, fallback) {
            return getComputedStyle(document.documentElement).getPropertyValue(varNome).trim() || fallback;
        }

        function desenharFluxo() {
            var canvas = document.getElementById('grafico-fluxo');
            if (!canvas) return;
            var dpr = window.devicePixelRatio || 1;
            var w = canvas.parentElement.clientWidth || 560;
            var h = 250;
            canvas.width = w * dpr;
            canvas.height = h * dpr;
            canvas.style.width = w + 'px';
            canvas.style.height = h + 'px';

            var ctx = canvas.getContext('2d');
            ctx.scale(dpr, dpr);
            ctx.clearRect(0, 0, w, h);

            var txtCor = corCss('--texto-suave', '#64748b');
            var gridCor = corCss('--borda', '#e2e8f0');

            var padL = 62, padR = 16, padT = 16, padB = 34;
            var plotW = Math.max(60, w - padL - padR);
            var plotH = h - padT - padB;

            var maxVal = 100;
            serieMeses.forEach(function (m) {
                if (m.receitas > maxVal) maxVal = m.receitas;
                if (m.despesas > maxVal) maxVal = m.despesas;
            });
            maxVal = Math.ceil((maxVal * 1.15) / 100) * 100;

            // Linhas de grade horizontais
            ctx.font = '11px system-ui, -apple-system, sans-serif';
            ctx.fillStyle = txtCor;
            ctx.strokeStyle = gridCor;
            ctx.lineWidth = 1;
            for (var g = 0; g <= 4; g++) {
                var y = padT + plotH - (plotH * g / 4);
                ctx.beginPath();
                ctx.moveTo(padL, y);
                ctx.lineTo(w - padR, y);
                ctx.stroke();
                var vLab = Math.round(maxVal * g / 4);
                ctx.textAlign = 'right';
                ctx.fillText('R$ ' + vLab.toLocaleString('pt-BR'), padL - 8, y + 4);
            }

            var n = serieMeses.length;
            var grupoW = plotW / n;
            var barW = Math.min(26, Math.max(10, grupoW * 0.28));
            var pontosSaldo = [];

            serieMeses.forEach(function (m, idx) {
                var cx = padL + grupoW * idx + grupoW / 2;
                var hRec = (m.receitas / maxVal) * plotH;
                var hDesp = (m.despesas / maxVal) * plotH;

                ctx.fillStyle = '#10b981';
                ctx.fillRect(cx - barW - 2, padT + plotH - hRec, barW, hRec);

                ctx.fillStyle = '#ef4444';
                ctx.fillRect(cx + 2, padT + plotH - hDesp, barW, hDesp);

                var saldo = Math.max(0, m.receitas - m.despesas);
                pontosSaldo.push({ x: cx, y: padT + plotH - (saldo / maxVal) * plotH });

                ctx.fillStyle = txtCor;
                ctx.textAlign = 'center';
                ctx.fillText(m.label, cx, h - 12);
            });

            // Linha de saldo positivo
            if (pontosSaldo.length > 1) {
                ctx.strokeStyle = '#4f46e5';
                ctx.lineWidth = 2.2;
                ctx.beginPath();
                pontosSaldo.forEach(function (p, i) {
                    if (i === 0) ctx.moveTo(p.x, p.y); else ctx.lineTo(p.x, p.y);
                });
                ctx.stroke();
                pontosSaldo.forEach(function (p) {
                    ctx.fillStyle = '#4f46e5';
                    ctx.beginPath();
                    ctx.arc(p.x, p.y, 3.5, 0, Math.PI * 2);
                    ctx.fill();
                });
            }
        }

        function desenharCategorias() {
            var canvas = document.getElementById('grafico-categorias');
            var legenda = document.getElementById('legenda-categorias');
            if (!canvas || !legenda) return;

            var cores = ['#4f46e5', '#06b6d4', '#10b981', '#f59e0b', '#ef4444', '#ec4899', '#8b5cf6', '#64748b'];
            var dpr = window.devicePixelRatio || 1;
            var size = 200;
            canvas.width = size * dpr;
            canvas.height = size * dpr;
            canvas.style.width = size + 'px';
            canvas.style.height = size + 'px';

            var ctx = canvas.getContext('2d');
            ctx.scale(dpr, dpr);
            ctx.clearRect(0, 0, size, size);

            var total = serieCats.reduce(function (acc, c) { return acc + c.valor; }, 0);
            var cx = size / 2, cy = size / 2, r = 82, rIn = 52;

            if (total <= 0) {
                ctx.strokeStyle = corCss('--borda', '#e2e8f0');
                ctx.lineWidth = r - rIn;
                ctx.beginPath();
                ctx.arc(cx, cy, (r + rIn) / 2, 0, Math.PI * 2);
                ctx.stroke();
                legenda.innerHTML = '<p class="suave" style="font-size:.86rem">Sem despesas registradas neste mês.</p>';
                return;
            }

            var ang = -Math.PI / 2;
            var htmlLeg = '';
            serieCats.forEach(function (c, i) {
                var frac = c.valor / total;
                var sweep = frac * Math.PI * 2;
                var cor = cores[i % cores.length];
                ctx.beginPath();
                ctx.arc(cx, cy, r, ang, ang + sweep);
                ctx.arc(cx, cy, rIn, ang + sweep, ang, true);
                ctx.closePath();
                ctx.fillStyle = cor;
                ctx.fill();
                ang += sweep;

                htmlLeg += '<div class="cat-leg-item">'
                         +   '<span class="cat-dot" style="background:' + cor + '"></span>'
                         +   '<span class="cat-nome">' + c.categoria + '</span>'
                         +   '<strong>' + Math.round(frac * 100) + '%</strong>'
                         +   '<small class="suave">' + fmtBrl(c.valor) + '</small>'
                         + '</div>';
            });

            ctx.fillStyle = corCss('--texto', '#0f172a');
            ctx.font = 'bold 13px system-ui, -apple-system, sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText(fmtBrl(total), cx, cy + 5);
            legenda.innerHTML = htmlLeg;
        }

        function desenharProjecao() {
            var canvas = document.getElementById('grafico-projecao');
            var tbody  = document.getElementById('proj-tabela-corpo');
            if (!canvas || !tbody) return;

            var qtdMeses = Math.min(120, Math.max(1, parseInt((document.getElementById('proj-meses') || {}).value || '12', 10) || 12));
            var recVar   = Math.max(0, Number(receitaVarDados) || 0);
            var gastoVar = Math.max(0, Number(gastoVarBaseDados) || 0);

            var nomesM = ['Jan','Fev','Mar','Abr','Mai','Jun','Jul','Ago','Set','Out','Nov','Dez'];
            var partes = String(mesAtualRef || '2026-01').split('-');
            var anoIni = parseInt(partes[0], 10) || 2026;
            var mesIni = (parseInt(partes[1], 10) || 1) - 1;

            var acumulado = 0;
            var totRec = 0, totDesp = 0, totLucroPeriodo = 0;
            var pontos = [];

            for (var i = 1; i <= qtdMeses; i++) {
                var dt = new Date(anoIni, mesIni + i, 1);
                var label = nomesM[dt.getMonth()] + '/' + String(dt.getFullYear()).slice(-2);

                var fixDespMes = 0;
                var fixRecMes  = 0;
                var quitadasNesteMes = [];
                fixosProj.forEach(function (fx) {
                    if (fx.restantes !== null && i > fx.restantes) return;
                    if (fx.tipo === 'receita') {
                        fixRecMes += fx.valor;
                    } else {
                        fixDespMes += fx.valor;
                        if (fx.restantes !== null && i === fx.restantes) {
                            quitadasNesteMes.push(fx.descricao);
                        }
                    }
                });

                var recMes   = fixRecMes + recVar;
                var despMes  = fixDespMes + gastoVar;
                var lucroMes = recMes - despMes;
                acumulado   += lucroMes;

                totRec          += recMes;
                totDesp         += despMes;
                totLucroPeriodo += lucroMes;
                pontos.push({ label: label, rec: recMes, desp: despMes, lucro: lucroMes, acum: acumulado, quitadas: quitadasNesteMes });
            }

            var elRec = document.getElementById('proj-tot-rec');
            var elDesp = document.getElementById('proj-tot-desp');
            var elLuc = document.getElementById('proj-tot-lucro');
            var elMed = document.getElementById('proj-med-lucro');
            if (elRec) elRec.textContent = fmtBrl(totRec);
            if (elDesp) elDesp.textContent = fmtBrl(totDesp);
            if (elMed) {
                var medMes = totLucroPeriodo / qtdMeses;
                elMed.textContent = fmtBrl(medMes);
                elMed.className = medMes >= 0 ? 'val-pos' : 'val-neg';
                elMed.title = 'Média do saldo líquido que sobra por mês';
            }
            if (elLuc) {
                elLuc.textContent = fmtBrl(acumulado);
                elLuc.className = acumulado >= 0 ? 'val-pos' : 'val-neg';
                elLuc.title = 'Soma do líquido mensal em ' + qtdMeses + ' meses (Entradas − Gastos)';
            }

            tbody.innerHTML = pontos.map(function (p) {
                var notaQuit = p.quitadas.length
                    ? ' <span class="pill ok-pill" style="margin-left:6px;font-size:.68rem">🎉 Quita: ' + p.quitadas.join(', ') + '</span>'
                    : '';
                return '<tr>'
                     + '<td><strong>' + p.label + '</strong>' + notaQuit + '</td>'
                     + '<td style="text-align:right" class="val-pos">' + fmtBrl(p.rec) + '</td>'
                     + '<td style="text-align:right" class="val-neg">' + fmtBrl(p.desp) + '</td>'
                     + '<td style="text-align:right;font-weight:700" class="' + (p.lucro >= 0 ? 'val-pos' : 'val-neg') + '">' + fmtBrl(p.lucro) + '</td>'
                     + '<td style="text-align:right;font-weight:800" class="' + (p.acum >= 0 ? 'val-pos' : 'val-neg') + '">' + fmtBrl(p.acum) + '</td>'
                     + '</tr>';
            }).join('');

            var w = canvas.parentElement.clientWidth;
            if (!w || w < 60) return; // Evita desenhar deformado enquanto a aba retrátil estiver fechada
            var dpr = window.devicePixelRatio || 1;
            var h = 250;
            canvas.width = w * dpr;
            canvas.height = h * dpr;
            canvas.style.width = w + 'px';
            canvas.style.height = h + 'px';

            var ctx = canvas.getContext('2d');
            ctx.scale(dpr, dpr);
            ctx.clearRect(0, 0, w, h);

            var txtCor  = corCss('--texto-suave', '#64748b');
            var gridCor = corCss('--borda', '#e2e8f0');
            var padL = 84, padR = 18, padT = 18, padB = 34;
            var plotW = Math.max(80, w - padL - padR);
            var plotH = h - padT - padB;

            var minVal = 0;
            var maxVal = 100;
            pontos.forEach(function (p) {
                minVal = Math.min(minVal, p.acum, p.lucro, 0);
                maxVal = Math.max(maxVal, p.acum, p.desp, p.lucro, 100);
            });
            var margem = Math.max(50, (maxVal - minVal) * 0.12);
            if (minVal < 0) minVal -= margem;
            maxVal += margem;

            function yPara(v) {
                return padT + plotH - ((v - minVal) / (maxVal - minVal)) * plotH;
            }
            function xPara(idx) {
                return pontos.length === 1 ? (padL + plotW / 2) : (padL + (plotW * idx / (pontos.length - 1)));
            }
            function fmtEixo(v) {
                var abs = Math.abs(v);
                var sin = v < 0 ? '-' : '';
                if (abs >= 1000000) return sin + 'R$ ' + (abs / 1000000).toFixed(1).replace('.', ',') + 'M';
                if (abs >= 100000)  return sin + 'R$ ' + Math.round(abs / 1000) + 'k';
                return sin + 'R$ ' + Math.round(abs).toLocaleString('pt-BR');
            }

            ctx.font = '11px system-ui, -apple-system, sans-serif';
            ctx.fillStyle = txtCor;
            ctx.strokeStyle = gridCor;
            ctx.lineWidth = 1;
            for (var g = 0; g <= 4; g++) {
                var vG = minVal + (maxVal - minVal) * (g / 4);
                var yG = yPara(vG);
                ctx.beginPath();
                ctx.moveTo(padL, yG);
                ctx.lineTo(w - padR, yG);
                ctx.stroke();
                ctx.textAlign = 'right';
                ctx.fillText(fmtEixo(vG), padL - 8, yG + 4);
            }
            if (minVal < 0 && maxVal > 0) {
                var yZero = yPara(0);
                ctx.save();
                ctx.strokeStyle = 'rgba(148, 163, 184, 0.55)';
                ctx.setLineDash([3, 3]);
                ctx.beginPath();
                ctx.moveTo(padL, yZero);
                ctx.lineTo(w - padR, yZero);
                ctx.stroke();
                ctx.restore();
            }

            // Área suave sob caixa acumulado até a linha de R$ 0
            var yBaseArea = yPara(Math.min(maxVal, Math.max(minVal, 0)));
            var grad = ctx.createLinearGradient(0, padT, 0, padT + plotH);
            grad.addColorStop(0, 'rgba(16, 185, 129, 0.24)');
            grad.addColorStop(1, 'rgba(16, 185, 129, 0.01)');
            ctx.beginPath();
            pontos.forEach(function (p, i) {
                var x = xPara(i), y = yPara(p.acum);
                if (i === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
            });
            ctx.lineTo(xPara(pontos.length - 1), yBaseArea);
            ctx.lineTo(xPara(0), yBaseArea);
            ctx.closePath();
            ctx.fillStyle = grad;
            ctx.fill();

            function desenharLinha(campo, cor, tracejada) {
                ctx.save();
                ctx.strokeStyle = cor;
                ctx.lineWidth = tracejada ? 2 : 2.5;
                if (tracejada) ctx.setLineDash([5, 4]);
                ctx.beginPath();
                pontos.forEach(function (p, i) {
                    var x = xPara(i), y = yPara(p[campo]);
                    if (i === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
                });
                ctx.stroke();
                ctx.restore();
                pontos.forEach(function (p, i) {
                    ctx.fillStyle = cor;
                    ctx.beginPath();
                    ctx.arc(xPara(i), yPara(p[campo]), 3, 0, Math.PI * 2);
                    ctx.fill();
                });
            }

            desenharLinha('desp', '#ef4444', true);
            desenharLinha('lucro', '#4f46e5', false);
            desenharLinha('acum', '#10b981', false);

            var passoLabel = Math.max(1, Math.ceil(pontos.length / 12));
            ctx.fillStyle = txtCor;
            ctx.textAlign = 'center';
            pontos.forEach(function (p, i) {
                if (i % passoLabel === 0 || i === pontos.length - 1) {
                    ctx.fillText(p.label, xPara(i), h - 12);
                }
            });
        }

        function desenharTudo() {
            lerDadosGraficos();
            desenharFluxo();
            desenharCategorias();
            desenharProjecao();
        }

        function aplicarRespostaHtml(html, novaUrl, scrollY) {
            var doc = new DOMParser().parseFromString(html, 'text/html');
            var novoMain = doc.getElementById('contabil-main');
            if (!novoMain || !mainEl) {
                location.href = novaUrl || location.href;
                return;
            }
            mainEl.innerHTML = novoMain.innerHTML;
            if (novaUrl) {
                try { history.replaceState(null, '', novaUrl); } catch (e) {}
            }
            vincularControles();
            desenharTudo();
            requestAnimationFrame(function () {
                window.scrollTo({ top: scrollY, behavior: 'instant' });
                mainEl.classList.remove('carregando');
            });
        }

        function atualizarSuave(url, opts) {
            if (carregando || !mainEl) return;
            carregando = true;
            var scrollY = window.scrollY || window.pageYOffset || 0;
            mainEl.classList.add('carregando');

            fetch(url, Object.assign({ credentials: 'same-origin' }, opts || {}))
                .then(function (r) {
                    var finalUrl = r.url || url;
                    return r.text().then(function (txt) { return { txt: txt, url: finalUrl }; });
                })
                .then(function (res) {
                    aplicarRespostaHtml(res.txt, res.url, scrollY);
                })
                .catch(function () {
                    mainEl.classList.remove('carregando');
                })
                .finally(function () {
                    carregando = false;
                });
        }

        // Intercepta cliques em filtros e navegação de mês sem voltar ao topo
        if (mainEl) {
            mainEl.addEventListener('click', function (e) {
                var link = e.target.closest('a[href]');
                if (!link) return;
                var href = link.getAttribute('href') || '';
                if (href.indexOf('contabil.php') === -1 || href.indexOf('exportar=') !== -1) return;
                e.preventDefault();
                atualizarSuave(href);
            });

            mainEl.addEventListener('change', function (e) {
                if (e.target && e.target.matches('.contabil-mes-form input[type="month"]')) {
                    var formM = e.target.closest('form');
                    if (formM && e.target.value) {
                        var qsM = new URLSearchParams(new FormData(formM)).toString();
                        atualizarSuave('contabil.php' + (qsM ? '?' + qsM : ''));
                    }
                }
                if (e.target && e.target.matches('.contabil-proj-form select[name="projeto"]')) {
                    var formP = e.target.closest('form');
                    if (formP) {
                        var qsP = new URLSearchParams(new FormData(formP)).toString();
                        atualizarSuave('contabil.php' + (qsP ? '?' + qsP : ''));
                    }
                }
            });

            mainEl.addEventListener('submit', function (e) {
                var form = e.target;
                if (!form || form.tagName !== 'FORM') return;
                var msgConfirm = form.getAttribute('data-confirm');
                if (msgConfirm && !confirm(msgConfirm)) {
                    e.preventDefault();
                    return;
                }
                e.preventDefault();
                var method = (form.getAttribute('method') || 'get').toUpperCase();
                if (method === 'GET') {
                    var qs = new URLSearchParams(new FormData(form)).toString();
                    atualizarSuave('contabil.php' + (qs ? '?' + qs : ''));
                } else {
                    var body = new URLSearchParams(new FormData(form));
                    atualizarSuave(form.getAttribute('action') || location.href, {
                        method: 'POST',
                        body: body
                    });
                }
            });
        }

        vincularControles();
        desenharTudo();
        window.addEventListener('resize', desenharTudo);
        var obsTema = new MutationObserver(desenharTudo);
        obsTema.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    })();
    </script>
</body>
</html>
