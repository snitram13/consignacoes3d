<?php
/* Renderização partilhada do recibo.
   Usada por:
     • recibo.php  → vista do fornecedor (2 vias: cliente + fornecedor)
     • r.php       → página pública (link do WhatsApp), só a via do cliente */

require_once __DIR__ . '/functions.php';

/* Carrega movimento + cliente + itens agrupados por tipo.
   Se $userId for indicado, exige que o movimento pertença a esse utilizador
   (usado na área autenticada). Devolve null se não existir / não pertencer. */
function recibo_load(int $movementId, ?int $userId = null): ?array {
    $sql = '
        SELECT m.*, c.name AS c_name, c.nif AS c_nif, c.phone AS c_phone,
               c.email AS c_email, c.id AS c_id, c.user_id AS user_id
        FROM movements m
        JOIN clients c ON c.id = m.client_id
        WHERE m.id = ?' . ($userId !== null ? ' AND c.user_id = ?' : '');
    $st = db()->prepare($sql);
    $st->execute($userId !== null ? [$movementId, $userId] : [$movementId]);
    $m = $st->fetch();
    if (!$m) return null;

    $sti = db()->prepare('SELECT * FROM movement_items WHERE movement_id = ? ORDER BY id');
    $sti->execute([$m['id']]);
    $items = $sti->fetchAll();

    return [
        'm'          => $m,
        'vendidos'   => array_values(array_filter($items, fn($i) => $i['kind'] === 'vendido')),
        'devolvidos' => array_values(array_filter($items, fn($i) => $i['kind'] === 'devolvido')),
        'repostos'   => array_values(array_filter($items, fn($i) => $i['kind'] === 'reposto')),
        'stock'      => array_values(array_filter($items, fn($i) => $i['kind'] === 'stock')),
        'entregues'  => array_values(array_filter($items, fn($i) => $i['kind'] === 'entregue')),
        /* reavaliação de preços: 'antes'[i] emparelha com 'depois'[i] (gravados intercalados) */
        'antes'      => array_values(array_filter($items, fn($i) => $i['kind'] === 'antes')),
        'depois'     => array_values(array_filter($items, fn($i) => $i['kind'] === 'depois')),
        'errata'     => errata_list((int)$m['id']),
    ];
}

/* Carrega o utilizador (fornecedor) dono de um movimento — para a página pública,
   que não tem sessão iniciada. */
function recibo_user(int $userId): ?array {
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$userId]);
    $u = $st->fetch();
    return $u ?: null;
}

/* Corpo do recibo (tabelas e contas) — usado pelo recibo e pelo "recibo corrigido" da errata */
function recibo_corpo(array $m, float $rate, array $vendidos, array $devolvidos, array $repostos, array $stockItems, array $entregues, array $antes = [], array $depois = []): string {
    $isAcerto = $m['type'] === 'acerto';
    $isAjuste = $m['type'] === 'ajuste';
    $h = '';
    $table = function (array $rows, array $cols) {
        $t = '<table><tr><th>Produto</th><th class="num">Qtd</th><th class="num">Preço</th><th class="num">Total</th></tr>';
        foreach ($rows as $r) {
            $t .= '<tr><td>' . esc($r['name']) . '</td><td class="num">' . (int)$r['qty'] . '</td><td class="num">' . fmt($r['price']) . '</td><td class="num">' . fmt($r['qty'] * $r['price']) . '</td></tr>';
        }
        return $t . '</table>';
    };

    if ($isAcerto) {
        if ($vendidos) {
            $h .= '<div class="via-sectitle">Vendido nesta visita</div>' . $table($vendidos, []);
            $h .= '<div class="via-totals">' .
                '<div class="via-trow"><span>Total vendido</span><span>' . fmt($m['total_sold']) . '</span></div>' .
                '<div class="via-trow"><span>Comissão (' . comm_pct($rate) . '%)</span><span>− ' . fmt($m['commission_value']) . '</span></div>' .
                '<div class="via-trow big"><span>Recebido pelo fornecedor</span><span>' . fmt($m['net_value']) . '</span></div></div>';
        } else {
            $h .= '<div class="via-sectitle">Vendas</div><p>Sem vendas nesta visita.</p>';
        }
        if ($devolvidos) {
            $val = 0;
            foreach ($devolvidos as $i) $val += $i['qty'] * $i['price'];
            $h .= '<div class="via-sectitle">↩️ Devolvido ao fornecedor nesta visita</div>' . $table($devolvidos, []);
            $h .= '<div class="via-totals"><div class="via-trow big"><span>Valor devolvido</span><span>' . fmt($val) . '</span></div></div>';
        }
        if ($repostos) {
            $val = 0;
            foreach ($repostos as $i) $val += $i['qty'] * $i['price'];
            $h .= '<div class="via-sectitle">Reposição nesta visita (novos produtos deixados)</div>' . $table($repostos, []);
            $h .= '<div class="via-totals"><div class="via-trow big"><span>Valor da reposição</span><span>' . fmt($val) . '</span></div></div>';
        }
        if ($stockItems) {
            $val = 0;
            foreach ($stockItems as $i) $val += $i['qty'] * $i['price'];
            $h .= '<div class="via-sectitle">Stock total em consignação após esta visita</div>' . $table($stockItems, []);
            $h .= '<div class="via-totals"><div class="via-trow big"><span>Valor em loja</span><span>' . fmt($val) . '</span></div></div>';
        }
    } elseif ($isAjuste) {
        $valAntes = 0;
        $valDepois = 0;
        $t = '<table><tr><th>Produto</th><th class="num">Qtd</th><th class="num">Preço antes</th><th class="num">Preço agora</th></tr>';
        foreach ($antes as $k => $a) {
            $d = $depois[$k] ?? $a;                     // par gravado imediatamente após o 'antes'
            $valAntes  += $a['qty'] * $a['price'];
            $valDepois += $d['qty'] * $d['price'];
            $t .= '<tr><td>' . esc($a['name']) . '</td><td class="num">' . (int)$a['qty'] . '</td>' .
                '<td class="num">' . fmt($a['price']) . '</td><td class="num"><strong>' . fmt($d['price']) . '</strong></td></tr>';
        }
        $t .= '</table>';
        $h .= '<div class="via-sectitle">Novo preço de venda acordado nesta visita</div>' . $t;
        $h .= '<div class="via-totals">' .
            '<div class="via-trow"><span>Valor destes produtos antes</span><span>' . fmt($valAntes) . '</span></div>' .
            '<div class="via-trow"><span>Valor destes produtos agora</span><span>' . fmt($valDepois) . '</span></div>' .
            '<div class="via-trow big"><span>Diferença</span><span>' . ($valDepois >= $valAntes ? '+ ' : '− ') . fmt(abs($valDepois - $valAntes)) . '</span></div></div>';
        $h .= '<p style="font-size:11px;color:#666;margin:8px 0 0">A mercadoria mantém-se em consignação na loja do cliente — só o preço de venda foi alterado.</p>';
        if ($stockItems) {
            $val = 0;
            foreach ($stockItems as $i) $val += $i['qty'] * $i['price'];
            $h .= '<div class="via-sectitle">Stock em consignação após a reavaliação</div>' . $table($stockItems, []);
            $h .= '<div class="via-totals">' .
                '<div class="via-trow"><span>Valor total em loja</span><span>' . fmt($val) . '</span></div>' .
                '<div class="via-trow"><span>Comissão potencial (' . comm_pct($rate) . '%)</span><span>' . fmt($val * $rate) . '</span></div>' .
                '<div class="via-trow big"><span>A receber se tudo vender</span><span>' . fmt($val - $val * $rate) . '</span></div></div>';
        }
    } else {
        $val = 0;
        foreach ($entregues as $i) $val += $i['qty'] * $i['price'];
        $h .= '<div class="via-sectitle">Produtos entregues em consignação</div>' . $table($entregues, []);
        $h .= '<div class="via-totals">' .
            '<div class="via-trow"><span>Valor total em loja</span><span>' . fmt($val) . '</span></div>' .
            '<div class="via-trow"><span>Comissão potencial (' . comm_pct($rate) . '%)</span><span>' . fmt($val * $rate) . '</span></div>' .
            '<div class="via-trow big"><span>A receber se tudo vender</span><span>' . fmt($val - $val * $rate) . '</span></div></div>';
    }

    return $h;
}

/* Uma via do recibo (HTML). */
function via(array $m, array $u, array $vendidos, array $devolvidos, array $repostos, array $stockItems, array $entregues, float $rate, string $titulo, string $copyLabel, string $cls, array $antes = [], array $depois = [], array $errata = []): string {
    $isAcerto = $m['type'] === 'acerto';
    $isAjuste = $m['type'] === 'ajuste';
    $h = '<div class="via ' . esc($cls) . '">';
    if ($u['logo']) $h .= '<img class="via-logo" src="' . esc($u['logo']) . '" alt="logo">';
    $h .= '<span class="via-tag">' . esc($copyLabel) . '</span>';
    $h .= '<h1>' . esc($titulo) . '</h1>';
    $h .= '<div class="via-sub">Comissão de ' . comm_pct($rate) . '% sobre vendas</div>';
    $h .= '<div class="via-meta"><span>Nº ' . esc($m['rec_id']) . '</span><span>Data: ' . fmt_date($m['mov_date']) . '</span></div>';
    if ($errata) {
        $n = count($errata);
        $h .= '<div class="via-errata-banner">⚠️ Este recibo foi corrigido por ' . ($n === 1 ? 'uma errata' : $n . ' erratas') .
            ' — ver no fim do documento. Prevalece o que está na errata.</div>';
    }
    $h .= '<div class="via-parties">' .
        '<div class="via-party"><h2>Fornecedor</h2><p><strong>' . esc($u['name'] ?: '—') . '</strong></p><p>NIF: ' . esc($u['nif'] ?: '—') . '</p><p>Tel: ' . esc($u['phone'] ?: '—') . '</p></div>' .
        '<div class="via-party"><h2>Cliente</h2><p><strong>' . esc($m['c_name']) . '</strong></p><p>NIF: ' . esc($m['c_nif'] ?: '—') . '</p><p>Tel: ' . esc($m['c_phone'] ?: '—') . '</p></div></div>';

    $h .= recibo_corpo($m, $rate, $vendidos, $devolvidos, $repostos, $stockItems, $entregues, $antes, $depois);

    if ($m['signature']) {
        $h .= '<div class="via-sig"><img src="' . esc($m['signature']) . '" alt="assinatura">' .
            '<div class="via-sig-info">Assinatura do cliente<br>' . esc($m['c_name']) . '</div></div>' .
            '<div class="via-valid">✓ Documento validado por assinatura em ' . esc(date('d/m/Y H:i', strtotime($m['created_at']))) . '</div>';
    } else {
        $h .= '<div class="via-sig"><div class="via-sig-info">Sem assinatura registada.</div></div>';
    }
    $h .= errata_html($m, $errata);
    $h .= '<div class="via-foot">Documento gerado por ' . esc(APP_NAME) . ' · Nº ' . esc($m['rec_id']) . '</div></div>';
    return $h;
}


/* ══════════════════════════ ERRATA ══════════════════════════
   Quando um recibo sai com um erro, o recibo original NÃO é alterado (foi
   assinado assim). Em vez disso emite-se uma errata ligada a ele, no formato
   "Onde se lê / Deve ler-se", que passa a aparecer no próprio recibo.
   Cada errata guarda (em JSON) as alterações e o estado completo das linhas
   depois da correção — a errata seguinte parte desse estado. */

/* Cria a tabela das erratas se ainda não existir (migração automática) */
function ensure_errata_table(): void {
    static $done = false;
    if ($done) return;
    $pdo = db();
    if (DB_DRIVER === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS errata (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            movement_id INTEGER NOT NULL,
            num INTEGER NOT NULL DEFAULT 1,
            err_date TEXT NOT NULL,
            reason TEXT NOT NULL,
            data TEXT NOT NULL,
            stock_applied INTEGER NOT NULL DEFAULT 0,
            signature TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (movement_id) REFERENCES movements(id) ON DELETE CASCADE
        )");
    } elseif (DB_DRIVER === 'pgsql') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS errata (
            id SERIAL PRIMARY KEY,
            movement_id INTEGER NOT NULL REFERENCES movements(id) ON DELETE CASCADE,
            num INTEGER NOT NULL DEFAULT 1,
            err_date DATE NOT NULL,
            reason TEXT NOT NULL,
            data TEXT NOT NULL,
            stock_applied INTEGER NOT NULL DEFAULT 0,
            signature TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS errata (
            id INT AUTO_INCREMENT PRIMARY KEY,
            movement_id INT NOT NULL,
            num INT NOT NULL DEFAULT 1,
            err_date DATE NOT NULL,
            reason TEXT NOT NULL,
            data MEDIUMTEXT NOT NULL,
            stock_applied TINYINT NOT NULL DEFAULT 0,
            signature MEDIUMTEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX (movement_id),
            FOREIGN KEY (movement_id) REFERENCES movements(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $done = true;
}

/* Erratas de um recibo, da mais antiga para a mais recente (com 'data' já descodificado) */
function errata_list(int $movementId): array {
    ensure_errata_table();
    $st = db()->prepare('SELECT * FROM errata WHERE movement_id = ? ORDER BY num, id');
    $st->execute([$movementId]);
    $out = [];
    foreach ($st->fetchAll() as $e) {
        $e['data'] = json_decode($e['data'], true) ?: [];
        $out[] = $e;
    }
    return $out;
}

/* Linhas do recibo tal como foi emitido: [{kind, name, qty, price}] */
function errata_base_items(array $data): array {
    $out = [];
    foreach (['entregues', 'vendidos', 'devolvidos', 'repostos', 'antes', 'depois', 'stock'] as $g) {
        foreach ($data[$g] as $i) {
            $out[] = ['kind' => $i['kind'], 'name' => $i['name'], 'qty' => (int)$i['qty'], 'price' => (float)$i['price']];
        }
    }
    return $out;
}

/* Linhas em vigor = as da última errata, ou as do recibo original */
function errata_effective(array $data, array $errata): array {
    $last = end($errata);
    if ($last && !empty($last['data']['items'])) return $last['data']['items'];
    return errata_base_items($data);
}

/* Tipos de linha que podem ser corrigidos / acrescentados, por tipo de recibo */
function errata_kinds(string $type): array {
    if ($type === 'acerto') return ['vendido' => 'Vendido', 'devolvido' => 'Devolvido', 'reposto' => 'Reposição'];
    if ($type === 'ajuste') return ['antes' => 'Preço antes', 'depois' => 'Preço novo'];
    return ['entregue' => 'Entregue'];
}

function errata_kind_label(string $k): string {
    return [
        'vendido' => 'vendido', 'devolvido' => 'devolvido', 'reposto' => 'reposição',
        'entregue' => 'entregue', 'antes' => 'preço antes', 'depois' => 'preço novo', 'stock' => 'stock em loja',
    ][$k] ?? $k;
}

/* "3× Vela Lavanda a 12,00€" */
function errata_line_text(array $l): string {
    if ((int)$l['qty'] <= 0) return '— (sem esta linha)';
    return (int)$l['qty'] . '× ' . $l['name'] . ' a ' . fmt($l['price']);
}

/* Efeito de uma correção no stock em loja.
   Devolve [qtyDeltas, priceMoves]:
     qtyDeltas  = [{name, dq, price}]   (+ entra na loja, − sai da loja)
     priceMoves = [{name, from, to}]    (mudança do preço de venda do produto) */
function errata_stock_effects(array $changes): array {
    $sign = ['entregue' => 1, 'reposto' => 1, 'vendido' => -1, 'devolvido' => -1];
    $dq = [];
    $moves = [];
    foreach ($changes as $c) {
        $k = $c['kind'];
        $old = $c['old'];   // null quando a linha foi acrescentada
        $new = $c['new'];
        if (isset($sign[$k])) {
            $d = $sign[$k] * ((int)$new['qty'] - (int)($old['qty'] ?? 0));
            if ($d !== 0) $dq[] = ['name' => $new['name'], 'dq' => $d, 'price' => (float)$new['price']];
        }
        if ($old && in_array($k, ['entregue', 'reposto', 'depois'], true)
            && abs((float)$old['price'] - (float)$new['price']) >= 0.005) {
            $moves[] = ['name' => $new['name'], 'from' => (float)$old['price'], 'to' => (float)$new['price']];
        }
    }
    return [$dq, $moves];
}

/* Aplica os efeitos a uma lista de linhas de stock [{name, qty, price, ...}] */
function errata_apply_to_rows(array $rows, array $dq, array $moves): array {
    $same = fn($a, $b) => mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    foreach ($moves as $mv) {
        foreach ($rows as &$r) {
            if ($same($r['name'], $mv['name']) && abs((float)$r['price'] - $mv['from']) < 0.005) $r['price'] = $mv['to'];
        }
        unset($r);
    }
    foreach ($dq as $d) {
        $hit = null;
        foreach ($rows as $i => $r) {           // prefere o mesmo nome e preço; senão só o nome
            if ($same($r['name'], $d['name']) && abs((float)$r['price'] - $d['price']) < 0.005) { $hit = $i; break; }
        }
        if ($hit === null) {
            foreach ($rows as $i => $r) { if ($same($r['name'], $d['name'])) { $hit = $i; break; } }
        }
        if ($hit !== null) {
            $rows[$hit]['qty'] = (int)$rows[$hit]['qty'] + $d['dq'];
        } elseif ($d['dq'] > 0) {
            $rows[] = ['name' => $d['name'], 'qty' => $d['dq'], 'price' => $d['price']];
        }
    }
    return array_values(array_filter($rows, fn($r) => (int)$r['qty'] > 0));
}

/* % de comissão em vigor = a da última errata que a corrigiu, ou a do recibo */
function errata_rate(array $m, array $errata): float {
    $rate = (float)$m['comm_rate'];
    foreach ($errata as $e) {
        if (isset($e['data']['comm_rate'])) $rate = (float)$e['data']['comm_rate'];
    }
    return $rate;
}

/* Totais de um acerto a partir das linhas vendidas */
function errata_totals(array $items, float $rate): array {
    $sold = 0;
    foreach ($items as $i) if ($i['kind'] === 'vendido') $sold += $i['qty'] * $i['price'];
    return ['total_sold' => $sold, 'commission_value' => $sold * $rate, 'net_value' => $sold - $sold * $rate];
}

/* Bloco HTML das erratas dentro de uma via do recibo */
function errata_html(array $m, array $errata): string {
    if (!$errata) return '';
    $rate = (float)$m['comm_rate'];
    $h = '';
    foreach ($errata as $e) {
        $d = $e['data'];
        $prevRate = $rate;
        if (isset($d['comm_rate'])) $rate = (float)$d['comm_rate'];
        $h .= '<div class="via-errata">';
        $h .= '<div class="via-errata-head"><strong>Errata Nº ' . (int)$e['num'] . '</strong> ao recibo Nº ' . esc($m['rec_id']) .
            '<span>' . fmt_date($e['err_date']) . '</span></div>';
        $h .= '<p class="via-errata-reason"><strong>Motivo:</strong> ' . nl2br(esc($e['reason'])) . '</p>';

        $rows = '';
        if (!empty($d['rate_changed'])) {
            $rows .= '<tr><td>comissão</td><td>' . comm_pct($prevRate) . '% sobre vendas</td><td><strong>' . comm_pct($rate) . '% sobre vendas</strong></td></tr>';
        }
        foreach ($d['changes'] ?? [] as $c) {
            $rows .= '<tr><td>' . esc(errata_kind_label($c['kind'])) . '</td>' .
                '<td>' . esc($c['old'] ? errata_line_text($c['old']) : '— (linha em falta)') . '</td>' .
                '<td><strong>' . esc(errata_line_text($c['new'])) . '</strong></td></tr>';
        }
        foreach ($d['notes'] ?? [] as $n) {
            $rows .= '<tr><td>outro</td><td>' . nl2br(esc($n['onde'])) . '</td><td><strong>' . nl2br(esc($n['deve'])) . '</strong></td></tr>';
        }
        if ($rows) {
            $h .= '<div class="via-sectitle">O que foi corrigido</div>' .
                '<table><tr><th>Linha</th><th>Onde se lê</th><th>Deve ler-se</th></tr>' . $rows . '</table>';
        }

        /* recibo corrigido completo, tal como num acerto/entrega normal */
        $items = $d['items'] ?? [];
        $g = fn($k) => array_values(array_filter($items, fn($i) => $i['kind'] === $k));
        $mm = $m;
        if ($m['type'] === 'acerto') {
            $t = $d['totals'] ?? errata_totals($items, $rate);
            $mm['total_sold'] = $t['total_sold'];
            $mm['commission_value'] = $t['commission_value'];
            $mm['net_value'] = $t['net_value'];
        }
        $h .= '<div class="via-errata-title">Recibo corrigido · comissão de ' . comm_pct($rate) . '% sobre vendas</div>';
        $h .= recibo_corpo($mm, $rate, $g('vendido'), $g('devolvido'), $g('reposto'), $g('stock'), $g('entregue'), $g('antes'), $g('depois'));

        if ($m['type'] === 'acerto' && !empty($d['totals_before'])) {
            $diff = (float)$d['totals_before']['net_value'] - (float)$mm['net_value'];
            if (abs($diff) >= 0.005) {
                $h .= '<div class="via-totals via-errata-diff">' .
                    '<div class="via-trow"><span>Recebido pelo fornecedor no recibo anterior</span><span>' . fmt($d['totals_before']['net_value']) . '</span></div>' .
                    '<div class="via-trow"><span>Recebido pelo fornecedor (corrigido)</span><span>' . fmt($mm['net_value']) . '</span></div>' .
                    '<div class="via-trow big"><span>' . ($diff > 0
                        ? 'O fornecedor recebeu a mais — a devolver ao cliente'
                        : 'O fornecedor recebeu a menos — o cliente ainda paga') .
                    '</span><span>' . fmt(abs($diff)) . '</span></div></div>';
            }
        }

        if ($e['signature']) {
            $h .= '<div class="via-sig"><img src="' . esc($e['signature']) . '" alt="assinatura">' .
                '<div class="via-sig-info">Assinatura do cliente<br>' . esc($m['c_name']) . '</div></div>' .
                '<div class="via-valid">✓ Errata validada por assinatura em ' . esc(date('d/m/Y H:i', strtotime($e['created_at']))) . '</div>';
        } else {
            $h .= '<div class="via-errata-nosig">Errata emitida pelo fornecedor sem assinatura do cliente.</div>';
        }
        $h .= '</div>';
    }
    return $h;
}

/* Texto simples das erratas (para o corpo do email) */
function errata_text(array $m, array $errata): string {
    $out = [];
    $r = (float)$m['comm_rate'];   // % em vigor, errata a errata
    foreach ($errata as $e) {
        $d = $e['data'];
        if (isset($d['comm_rate'])) $r = (float)$d['comm_rate'];
        $out[] = '';
        $out[] = 'ERRATA Nº ' . (int)$e['num'] . ' (' . fmt_date($e['err_date']) . ')';
        $out[] = 'Motivo: ' . $e['reason'];
        if (!empty($d['rate_changed'])) {
            $out[] = '  Comissão corrigida para ' . comm_pct((float)$d['comm_rate']) . '%';
        }
        foreach ($d['changes'] ?? [] as $c) {
            $out[] = '  Onde se lê: ' . ($c['old'] ? errata_line_text($c['old']) : '—') . ' (' . errata_kind_label($c['kind']) . ')';
            $out[] = '  Deve ler-se: ' . errata_line_text($c['new']);
        }
        foreach ($d['notes'] ?? [] as $n) {
            $out[] = '  Onde se lê: ' . $n['onde'];
            $out[] = '  Deve ler-se: ' . $n['deve'];
        }
        /* recibo corrigido completo */
        $items = $d['items'] ?? [];
        $g = fn($k) => array_values(array_filter($items, fn($i) => $i['kind'] === $k));
        $lst = function (string $titulo, array $rows) use (&$out) {
            if (!$rows) return;
            $out[] = '  ' . $titulo;
            foreach ($rows as $i) $out[] = '    ' . (int)$i['qty'] . '× ' . $i['name'] . ' a ' . fmt($i['price']) . ' = ' . fmt($i['qty'] * $i['price']);
        };
        $out[] = '  RECIBO CORRIGIDO';
        if ($m['type'] === 'acerto') {
            $t = $d['totals'] ?? errata_totals($items, $r);
            $lst('Vendido nesta visita:', $g('vendido'));
            $out[] = '  Total vendido: ' . fmt($t['total_sold']);
            $out[] = '  Comissão (' . comm_pct($r) . '%): ' . fmt($t['commission_value']);
            $out[] = '  Recebido pelo fornecedor: ' . fmt($t['net_value']);
            if (!empty($d['totals_before'])) {
                $diff = (float)$d['totals_before']['net_value'] - (float)$t['net_value'];
                if (abs($diff) >= 0.005) {
                    $out[] = '  ' . ($diff > 0 ? 'Recebido a mais, a devolver ao cliente: ' : 'Recebido a menos, o cliente ainda paga: ') . fmt(abs($diff));
                }
            }
            $lst('Devolvido ao fornecedor:', $g('devolvido'));
            $lst('Reposição:', $g('reposto'));
            $lst('Stock que permanece em consignação:', $g('stock'));
        } elseif ($m['type'] === 'ajuste') {
            $lst('Preços novos:', $g('depois'));
            $lst('Stock em consignação:', $g('stock'));
        } else {
            $lst('Produtos entregues:', $g('entregue'));
        }
    }
    return implode("\n", $out);
}
