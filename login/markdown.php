<?php
// Mini renderizador de Markdown (seguro: escapa o HTML antes de formatar)

function md_inline($s) {
    $s = e($s);

    // Protege trechos `código` para não serem formatados
    $codigos = [];
    $s = preg_replace_callback('/`([^`]+)`/', function ($m) use (&$codigos) {
        $codigos[] = '<code>' . $m[1] . '</code>';
        return "\x00" . (count($codigos) - 1) . "\x00";
    }, $s);

    $s = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $s);
    $s = preg_replace('/\*(?!\s)([^*]+?)\*/', '<em>$1</em>', $s);
    $s = preg_replace('/~~(.+?)~~/', '<del>$1</del>', $s);
    $s = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/', '<a href="$2" target="_blank" rel="noopener">$1</a>', $s);

    return preg_replace_callback("/\x00(\d+)\x00/", function ($m) use ($codigos) {
        return $codigos[(int) $m[1]];
    }, $s);
}

function markdown($texto) {
    $linhas = explode("\n", str_replace("\r", '', $texto));
    $html   = '';
    $bloco  = null;   // 'ul', 'ol', 'blockquote', 'p'
    $codigo = false;

    $abrir = function ($tipo) use (&$bloco, &$html) {
        if ($bloco === $tipo) return;
        if ($bloco) $html .= "</$bloco>";
        $bloco = $tipo;
        if ($tipo) $html .= "<$tipo>";
    };

    foreach ($linhas as $l) {
        // Bloco de código ```
        if (preg_match('/^```/', $l)) {
            $abrir(null);
            $html .= $codigo ? "</code></pre>" : "<pre><code>";
            $codigo = !$codigo;
            continue;
        }
        if ($codigo) {
            $html .= e($l) . "\n";
            continue;
        }

        if (trim($l) === '') {
            $abrir(null);
        } elseif (preg_match('/^(#{1,4})\s+(.*)$/', $l, $m)) {
            $abrir(null);
            $n = strlen($m[1]);
            $html .= "<h$n>" . md_inline($m[2]) . "</h$n>";
        } elseif (preg_match('/^\s*(-{3,}|\*{3,})\s*$/', $l)) {
            $abrir(null);
            $html .= '<hr>';
        } elseif (preg_match('/^\s*[-*]\s+\[( |x)\]\s+(.*)$/i', $l, $m)) {
            $abrir('ul');
            $feito = strtolower($m[1]) === 'x';
            $html .= '<li class="tarefa' . ($feito ? ' feita' : '') . '"><input type="checkbox" disabled'
                   . ($feito ? ' checked' : '') . '> ' . md_inline($m[2]) . '</li>';
        } elseif (preg_match('/^\s*[-*]\s+(.*)$/', $l, $m)) {
            $abrir('ul');
            $html .= '<li>' . md_inline($m[1]) . '</li>';
        } elseif (preg_match('/^\s*\d+[.)]\s+(.*)$/', $l, $m)) {
            $abrir('ol');
            $html .= '<li>' . md_inline($m[1]) . '</li>';
        } elseif (preg_match('/^>\s?(.*)$/', $l, $m)) {
            if ($bloco === 'blockquote') $html .= '<br>';
            $abrir('blockquote');
            $html .= md_inline($m[1]);
        } else {
            if ($bloco === 'p') $html .= '<br>';
            $abrir('p');
            $html .= md_inline($l);
        }
    }

    $abrir(null);
    if ($codigo) $html .= '</code></pre>';
    return $html;
}
