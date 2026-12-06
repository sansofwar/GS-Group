<?php
require 'db.php';
require 'markdown.php';
$usuario = exigir_login();
$uid     = (int) $usuario['id'];

$notaId  = (int) ($_GET['nota'] ?? 0);
$formato = strtolower(trim($_GET['formato'] ?? 'pdf'));

$s = $pdo->prepare("SELECT n.*, u.nome AS dono_nome, p.nome AS pasta_nome
                    FROM notas n
                    JOIN usuarios u ON u.id = n.usuario_id
                    LEFT JOIN pastas p ON p.id = n.pasta_id AND p.usuario_id = n.usuario_id
                    LEFT JOIN nota_compartilhamentos nc
                           ON nc.nota_id = n.id AND nc.usuario_id = ? AND nc.status = 'aceito'
                    WHERE n.id = ? AND (n.usuario_id = ? OR nc.usuario_id IS NOT NULL)");
$s->execute([$uid, $notaId, $uid]);
$nota = $s->fetch();

if (!$nota) {
    http_response_code(404);
    echo 'Anotação não encontrada ou sem permissão de acesso.';
    exit;
}

$titulo = trim($nota['titulo'] ?? '') !== '' ? $nota['titulo'] : 'Sem título';
$conteudo = (string) ($nota['conteudo'] ?? '');
$atualizadoBr = data_br($nota['atualizado_em']);
$pastaNome = $nota['pasta_nome'] ?: 'Raiz';

// Nome de arquivo seguro para download
$nomeBase = preg_replace('/[\\\\\/:*?"<>|\r\n]+/', '-', $titulo);
$nomeBase = trim(preg_replace('/\s+/', ' ', $nomeBase), " .-");
if ($nomeBase === '') $nomeBase = 'anotacao-' . $notaId;
$nomeBase = mb_substr($nomeBase, 0, 80);

function enviar_cabecalho_download($nomeArquivo, $mime) {
    $ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $nomeArquivo);
    header('Content-Type: ' . $mime . '; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($nomeArquivo));
    header('Cache-Control: no-store');
}

// ===== 1. Markdown (.md) =====
if ($formato === 'md') {
    enviar_cabecalho_download($nomeBase . '.md', 'text/markdown');
    echo "# " . $titulo . "\n\n";
    echo $conteudo . "\n";
    exit;
}

// ===== 2. Texto simples (.txt) =====
if ($formato === 'txt') {
    enviar_cabecalho_download($nomeBase . '.txt', 'text/plain');
    $limpo = preg_replace('/^#{1,6}\s+/m', '', $conteudo);
    $limpo = preg_replace('/\*\*(.+?)\*\*|__(.+?)__/s', '$1$2', $limpo);
    $limpo = preg_replace('/\*(.+?)\*|_(.+?)_/s', '$1$2', $limpo);
    $limpo = preg_replace('/`([^`]+)`/', '$1', $limpo);
    $limpo = preg_replace('/\[([^\]]+)\]\(([^)]+)\)/', '$1 ($2)', $limpo);

    echo $titulo . "\n";
    echo str_repeat('=', min(60, max(10, mb_strlen($titulo)))) . "\n";
    echo "Autor: {$nota['dono_nome']} | Atualizado em: {$atualizadoBr}\n\n";
    echo $limpo . "\n";
    exit;
}

$htmlCorpo = trim($conteudo) !== ''
    ? markdown($conteudo)
    : '<p style="color:#64748b;font-style:italic">Anotação vazia.</p>';

// ===== 3. Word (.doc) =====
if ($formato === 'doc') {
    enviar_cabecalho_download($nomeBase . '.doc', 'application/msword');
    echo "\xEF\xBB\xBF";
    ?><!DOCTYPE html>
<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title><?= e($titulo) ?></title>
    <style>
        body { font-family: Calibri, Arial, sans-serif; color: #111827; line-height: 1.6; font-size: 11pt; }
        h1.doc-tit { font-size: 20pt; margin-bottom: 4pt; color: #0f172a; }
        p.doc-meta { font-size: 9pt; color: #64748b; border-bottom: 1pt solid #e2e8f0; padding-bottom: 8pt; margin-bottom: 16pt; }
        h1, h2, h3 { color: #0f172a; margin-top: 14pt; }
        pre, code { font-family: Consolas, monospace; background: #f1f5f9; }
        pre { padding: 8pt; border: 1pt solid #e2e8f0; }
        blockquote { border-left: 3pt solid #4f46e5; padding-left: 10pt; color: #475569; margin-left: 0; }
    </style>
</head>
<body>
    <h1 class="doc-tit"><?= e($titulo) ?></h1>
    <p class="doc-meta">Autor: <?= e($nota['dono_nome']) ?> · Pasta: <?= e($pastaNome) ?> · Atualizado em <?= e($atualizadoBr) ?></p>
    <?= $htmlCorpo ?>
</body>
</html>
<?php
    exit;
}

// ===== 4. HTML offline (.html) =====
if ($formato === 'html') {
    enviar_cabecalho_download($nomeBase . '.html', 'text/html');
}

// ===== 5. PDF (página pronta para impressão / Salvar como PDF) ou HTML =====
$ehPdf = ($formato !== 'html');
$semImpressao = !empty($_GET['sem_impressao']);
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($titulo) ?> · GS Group</title>
    <script>
        (function () {
            var t = localStorage.getItem('tema') || 'auto';
            if (t !== 'auto') document.documentElement.setAttribute('data-theme', t);
        })();
    </script>
    <style>
        :root {
            --exp-bg: #f8fafc;
            --exp-folha: #ffffff;
            --exp-card: #f1f5f9;
            --exp-borda: #e2e8f0;
            --exp-txt: #0f172a;
            --exp-suave: #475569;
        }
        @media (prefers-color-scheme: dark) {
            :root:not([data-theme="light"]) {
                --exp-bg: #070b14;
                --exp-folha: #0f172a;
                --exp-card: #162033;
                --exp-borda: #1e293b;
                --exp-txt: #f1f5f9;
                --exp-suave: #94a3b8;
            }
        }
        :root[data-theme="dark"] {
            --exp-bg: #070b14;
            --exp-folha: #0f172a;
            --exp-card: #162033;
            --exp-borda: #1e293b;
            --exp-txt: #f1f5f9;
            --exp-suave: #94a3b8;
        }
        @page {
            size: A4;
            margin: 18mm 16mm;
        }
        * { box-sizing: border-box; }
        body {
            font-family: 'Inter', 'Segoe UI', system-ui, -apple-system, sans-serif;
            color: var(--exp-txt);
            background: var(--exp-bg);
            margin: 0;
            padding: 28px 18px 48px;
            line-height: 1.65;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .barra-export {
            max-width: 794px;
            margin: 0 auto 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
            padding: 12px 16px;
            background: var(--exp-folha);
            border: 1px solid var(--exp-borda);
            border-radius: 12px;
            box-shadow: 0 4px 16px rgba(15, 23, 42, 0.14);
        }
        .barra-export .acoes {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 8px;
            border: 1px solid var(--exp-borda);
            background: var(--exp-card);
            color: var(--exp-txt);
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            font-family: inherit;
        }
        .btn:hover { filter: brightness(1.06); }
        .btn.primario {
            background: #4f46e5;
            border-color: #4f46e5;
            color: #ffffff;
        }
        .btn.primario:hover { background: #4338ca; }
        .folha {
            max-width: 794px;
            margin: 0 auto;
            background: var(--exp-folha);
            border: 1px solid var(--exp-borda);
            border-radius: 12px;
            padding: 44px 48px;
            box-shadow: 0 8px 30px rgba(15, 23, 42, 0.14);
        }
        .doc-topo {
            border-bottom: 2px solid var(--exp-borda);
            padding-bottom: 14px;
            margin-bottom: 24px;
        }
        .doc-marca {
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: #4f46e5;
            margin-bottom: 6px;
        }
        .doc-titulo {
            font-size: 28px;
            line-height: 1.25;
            margin: 0 0 8px;
            color: #0f172a;
        }
        .doc-meta {
            font-size: 12.5px;
            color: #64748b;
            margin: 0;
        }
        .doc-corpo h1, .doc-corpo h2, .doc-corpo h3 {
            color: #0f172a;
            margin-top: 22px;
            margin-bottom: 8px;
            line-height: 1.3;
        }
        .doc-corpo h1 { font-size: 22px; border-bottom: 1px solid #e2e8f0; padding-bottom: 4px; }
        .doc-corpo h2 { font-size: 18px; }
        .doc-corpo h3 { font-size: 15.5px; }
        .doc-corpo p { margin: 0 0 12px; }
        .doc-corpo ul, .doc-corpo ol { margin: 0 0 14px; padding-left: 22px; }
        .doc-corpo li { margin-bottom: 4px; }
        .doc-corpo code {
            font-family: 'JetBrains Mono', Consolas, monospace;
            font-size: 0.9em;
            background: #f1f5f9;
            padding: 2px 5px;
            border-radius: 4px;
        }
        .doc-corpo pre {
            background: #0f172a;
            color: #f8fafc;
            padding: 14px 16px;
            border-radius: 8px;
            overflow-x: auto;
            margin: 14px 0;
        }
        .doc-corpo pre code { background: transparent; color: inherit; padding: 0; }
        .doc-corpo blockquote {
            margin: 14px 0;
            padding: 8px 14px;
            border-left: 4px solid #4f46e5;
            background: #f8fafc;
            color: #475569;
        }
        .doc-corpo a { color: #4f46e5; }
        .doc-corpo hr { border: 0; border-top: 1px solid #e2e8f0; margin: 18px 0; }
        @media print {
            body { background: #ffffff; padding: 0; }
            .barra-export { display: none !important; }
            .folha {
                max-width: none;
                border: none;
                border-radius: 0;
                box-shadow: none;
                padding: 0;
            }
        }
    </style>
</head>
<body>
    <?php if ($ehPdf && !$semImpressao): ?>
        <div class="barra-export">
            <span style="font-size: 13.5px; color: #475569">
                <strong>Exportação em PDF:</strong> escolha <em>"Salvar como PDF"</em> na janela de impressão.
            </span>
            <div class="acoes">
                <a class="btn" href="anotacoes.php?nota=<?= $notaId ?>">← Voltar</a>
                <a class="btn" href="exportar_nota.php?nota=<?= $notaId ?>&amp;formato=doc">📘 Word (.doc)</a>
                <a class="btn" href="exportar_nota.php?nota=<?= $notaId ?>&amp;formato=md">📝 Markdown (.md)</a>
                <a class="btn" href="exportar_nota.php?nota=<?= $notaId ?>&amp;formato=txt">📄 TXT</a>
                <button type="button" class="btn primario" onclick="window.print()">📕 Salvar como PDF</button>
            </div>
        </div>
    <?php endif; ?>

    <article class="folha">
        <header class="doc-topo">
            <div class="doc-marca">✦ GS Group · Anotação</div>
            <h1 class="doc-titulo"><?= e($titulo) ?></h1>
            <p class="doc-meta">
                Autor: <strong><?= e($nota['dono_nome']) ?></strong> · Pasta: <?= e($pastaNome) ?> · Atualizado em <?= e($atualizadoBr) ?>
            </p>
        </header>
        <div class="doc-corpo">
            <?= $htmlCorpo ?>
        </div>
    </article>

    <?php if ($ehPdf && !$semImpressao): ?>
        <script>
            window.addEventListener('load', function () {
                setTimeout(function () { window.print(); }, 250);
            });
        </script>
    <?php endif; ?>
</body>
</html>
