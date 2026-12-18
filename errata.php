<?php
/* Errata de um recibo emitido com erro.
   O recibo original não é alterado (foi assinado assim): a errata fica ligada a
   ele, no formato "Onde se lê / Deve ler-se", e passa a aparecer no recibo.
   Opcionalmente corrige também o stock atual do cliente. */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/recibo_view.php';
$u = require_login();
csrf_check();

$data = recibo_load((int)($_GET['id'] ?? $_POST['id'] ?? 0), (int)$u['id']);
if (!$data) redirect('index.php');
$m      = $data['m'];
$errata = $data['errata'];
$eff    = errata_effective($data, $errata);
$kinds  = errata_kinds($m['type']);
$rate   = errata_rate($m, $errata);   // % em vigor (pode já ter sido corrigida)
$c      = get_client((int)$m['c_id'], (int)$u['id']);
$products = get_client_products((int)$c['id']);
$catalog  = get_catalog((int)$u['id']);
$priceOnly = ['antes' => true, 'depois' => true];   // na reavaliação só o preço é corrigível

$error = '';
$stale = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $reason = trim((string)($_POST['reason'] ?? ''));
    $date   = ($_POST['date'] ?? '') ?: date('Y-m-d');
    $sig    = (string)($_POST['signature'] ?? '');
    $lines  = json_decode($_POST['lines'] ?? '[]', true) ?: [];
    $added  = json_decode($_POST['added'] ?? '[]', true) ?: [];
    $notesRaw = json_decode($_POST['notes'] ?? '[]', true) ?: [];

    /* % de comissão certa (campo em %, ex.: 20 ou 12,5) */
    $newRate = $rate;
    $commP = str_replace(',', '.', trim((string)($_POST['comm'] ?? '')));
    $rateInvalid = $commP !== '' && (!is_numeric($commP) || $commP < 0 || $commP > 100);
    if ($commP !== '' && !$rateInvalid) $newRate = round((float)$commP / 100, 4);
    $rateChanged = abs($newRate - $rate) >= 0.00005;

    /* 1) correções às linhas existentes */
    $changes = [];
    $new = $eff;
    foreach ($lines as $l) {
        $idx = (int)($l['idx'] ?? -1);
        if (!isset($eff[$idx]) || !isset($kinds[$eff[$idx]['kind']])) continue;
        $old = $eff[$idx];
        $qty   = isset($priceOnly[$old['kind']]) ? (int)$old['qty'] : max(0, (int)($l['qty'] ?? $old['qty']));
        $price = round(max(0, (float)($l['price'] ?? $old['price'])), 2);
        if ($qty === (int)$old['qty'] && abs($price - (float)$old['price']) < 0.005) continue;
        $upd = ['kind' => $old['kind'], 'name' => $old['name'], 'qty' => $qty, 'price' => $price];
        $changes[] = ['kind' => $old['kind'], 'old' => $old, 'new' => $upd];
        $new[$idx] = $upd;
    }
    /* 2) linhas que faltavam no recibo */
    foreach ($added as $a) {
        $kind = (string)($a['kind'] ?? '');
        $name = trim((string)($a['name'] ?? ''));
        $qty  = (int)($a['qty'] ?? 0);
        $price = round(max(0, (float)($a['price'] ?? 0)), 2);
        if (!isset($kinds[$kind]) || isset($priceOnly[$kind]) || $name === '' || $qty <= 0) continue;
        $line = ['kind' => $kind, 'name' => $name, 'qty' => $qty, 'price' => $price];
        $changes[] = ['kind' => $kind, 'old' => null, 'new' => $line];
        $new[] = $line;
    }
    /* 3) outras correções em texto livre (data, NIF, nome…) */
    $notes = [];
    foreach ($notesRaw as $n) {
        $onde = trim((string)($n['onde'] ?? ''));
        $deve = trim((string)($n['deve'] ?? ''));
        if ($deve !== '') $notes[] = ['onde' => $onde !== '' ? $onde : '—', 'deve' => $deve];
    }

    /* efeito no stock: recalcula o "stock em loja" do recibo e, se pedido, o stock atual */
    [$dq, $moves] = errata_stock_effects($changes);
    $hasEffect = (bool)($dq || $moves);
    $stockChanged = false;
    if ($hasEffect && in_array($m['type'], ['acerto', 'ajuste'], true)) {
        $snap = array_values(array_filter($new, fn($i) => $i['kind'] === 'stock'));
        $snapNew = errata_apply_to_rows($snap, $dq, $moves);
        $stockChanged = $snap != $snapNew;
        $new = array_merge(
            array_values(array_filter($new, fn($i) => $i['kind'] !== 'stock')),
            array_map(fn($s) => ['kind' => 'stock', 'name' => $s['name'], 'qty' => (int)$s['qty'], 'price' => (float)$s['price']], $snapNew)
        );
    }
    $new = array_values(array_filter($new, fn($i) => (int)$i['qty'] > 0));

    $totals = null;
    $totalsChanged = false;
    if ($m['type'] === 'acerto') {
        $before = errata_totals($eff, $rate);
        $totals = errata_totals($new, $newRate);
        $totalsChanged = abs($before['total_sold'] - $totals['total_sold']) >= 0.005
            || abs($before['net_value'] - $totals['net_value']) >= 0.005;
    }

    $applyStock = $hasEffect && !empty($_POST['apply_stock']);
    $fpForm = (string)($_POST['stock_fp'] ?? '');
    if ($applyStock && $fpForm !== '' && !hash_equals(stock_fingerprint($products), $fpForm)) $stale = true;

    if ($reason === '') {
        $error = 'Indique o motivo da errata.';
    } elseif ($rateInvalid) {
        $error = 'A comissão tem de ser uma percentagem entre 0 e 100.';
    } elseif (!$changes && !$notes && !$rateChanged) {
        $error = 'Não há nada a corrigir: altere pelo menos uma linha, a comissão ou escreva uma correção em texto.';
    } elseif ($sig !== '' && !valid_signature($sig)) {
        $error = 'Assinatura inválida. Tente de novo.';
    } elseif ($stale) {
        $error = 'O stock deste cliente foi alterado noutro dispositivo depois de esta página abrir. Nada foi gravado — recarregue e faça a errata outra vez.';
    } else {
        $payload = [
            'changes' => $changes, 'notes' => $notes, 'items' => $new,
            'totals' => $totals, 'totals_before' => $before ?? null, 'totals_changed' => $totalsChanged, 'stock_changed' => $stockChanged,
        ];
        if ($rateChanged) {
            $payload['comm_rate'] = $newRate;
            $payload['rate_changed'] = true;
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO errata (movement_id, num, err_date, reason, data, stock_applied, signature) VALUES (?,?,?,?,?,?,?)')
                ->execute([$m['id'], count($errata) + 1, $date, $reason, json_encode($payload, JSON_UNESCAPED_UNICODE),
                           $applyStock ? 1 : 0, $sig !== '' ? $sig : null]);
            if ($applyStock) {
                $rows = errata_apply_to_rows($products, $dq, $moves);
                $pdo->prepare('DELETE FROM products WHERE client_id = ?')->execute([$c['id']]);
                $stp = $pdo->prepare('INSERT INTO products (client_id, name, qty, price) VALUES (?,?,?,?)');
                foreach ($rows as $p) $stp->execute([$c['id'], $p['name'], (int)$p['qty'], (float)$p['price']]);
            }
            if ($rateChanged && !empty($_POST['comm_client'])) {
                $pdo->prepare('UPDATE clients SET commission = ? WHERE id = ? AND user_id = ?')
                    ->execute([$newRate, $c['id'], $u['id']]);
            }
            $pdo->commit();
            redirect('recibo.php?id=' . (int)$m['id']);
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = 'Erro ao guardar: ' . $e->getMessage();
        }
    }
}

/* linhas editáveis (o "stock em loja" do recibo é recalculado sozinho) */
$editable = [];
foreach ($eff as $idx => $l) {
    if (isset($kinds[$l['kind']])) $editable[] = $l + ['idx' => $idx];
}

$pageTitle = 'Errata ao recibo';
$backUrl = 'recibo.php?id=' . (int)$m['id'];
$backLabel = 'Recibo';
require __DIR__ . '/includes/layout_header.php';
?>
<?php if ($error): ?><div class="alert alert-error"><?= esc($error) ?><?php if ($stale): ?> <a href="errata.php?id=<?= (int)$m['id'] ?>" style="color:inherit;font-weight:600;text-decoration:underline">↻ Recarregar</a><?php endif; ?></div><?php endif; ?>

<p class="hint">Recibo <strong>Nº <?= esc($m['rec_id']) ?></strong> · <?= fmt_date($m['mov_date']) ?> · <?= esc($m['c_name']) ?>.
O recibo original fica como foi assinado; a errata é acrescentada ao documento<?= $errata ? ' (já tem ' . count($errata) . ')' : '' ?> e prevalece sobre ele.</p>

<form method="post" id="er-form" action="errata.php?id=<?= (int)$m['id'] ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
  <input type="hidden" name="stock_fp" value="<?= esc(stock_fingerprint($products)) ?>">
  <input type="hidden" name="lines" id="er-lines">
  <input type="hidden" name="added" id="er-added">
  <input type="hidden" name="notes" id="er-notes">
  <input type="hidden" name="signature" id="er-signature">

  <div class="field"><label>Data da errata</label><input type="date" name="date" value="<?= date('Y-m-d') ?>"></div>
  <div class="field"><label>Motivo da errata *</label>
    <textarea class="er-reason" name="reason" id="er-reason" placeholder="Ex.: registei 3 velas vendidas mas foram 2"><?= esc($_POST['reason'] ?? '') ?></textarea>
  </div>

  <?php if ($editable): ?>
  <div class="section-title">① Corrigir linhas do recibo</div>
  <p class="hint">Mude a quantidade ou o preço que estão errados. Quantidade 0 = a linha não devia existir.</p>
  <div class="panel" id="er-list">
    <?php foreach ($editable as $l): $po = isset($priceOnly[$l['kind']]); ?>
      <div class="prod-row er-line" data-idx="<?= (int)$l['idx'] ?>" data-qty="<?= (int)$l['qty'] ?>" data-price="<?= esc(number_format((float)$l['price'], 2, '.', '')) ?>" data-kind="<?= esc($l['kind']) ?>" data-name="<?= esc($l['name']) ?>">
        <div style="display:flex;justify-content:space-between;gap:8px;align-items:baseline">
          <span style="font-weight:600"><?= esc($l['name']) ?></span>
          <span class="hint" style="margin:0;white-space:nowrap"><?= esc(errata_kind_label($l['kind'])) ?> · <?= (int)$l['qty'] ?> × <?= fmt($l['price']) ?></span>
        </div>
        <div class="row2" style="margin-top:8px">
          <div class="field" style="margin:0"><label>Qtd certa</label>
            <input type="number" class="er-qty" min="0" step="1" inputmode="numeric" value="<?= (int)$l['qty'] ?>" <?= $po ? 'disabled' : '' ?> oninput="markChanged()">
          </div>
          <div class="field" style="margin:0"><label>Preço certo €</label>
            <input type="number" class="er-price" min="0" step="0.01" inputmode="decimal" value="<?= esc(number_format((float)$l['price'], 2, '.', '')) ?>" oninput="markChanged()">
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php $addKinds = array_diff_key($kinds, $priceOnly); if ($addKinds): ?>
  <div class="section-title">② Linha que faltou no recibo</div>
  <div id="er-added-list"></div>
  <div class="add-box">
    <div class="field" style="margin:0 0 10px"><label>Tipo</label>
      <select id="er-akind"><?php foreach ($addKinds as $k => $lbl): ?><option value="<?= esc($k) ?>"><?= esc($lbl) ?></option><?php endforeach; ?></select>
    </div>
    <div class="field" style="margin:0 0 10px"><label>Produto</label>
      <input type="text" id="er-aname" list="er-catalog" placeholder="Nome do produto" oninput="fillPrice()">
      <datalist id="er-catalog"><?php foreach ($catalog as $cp): ?><option value="<?= esc($cp['name']) ?>" data-price="<?= esc(number_format((float)$cp['price'], 2, '.', '')) ?>"></option><?php endforeach; ?></datalist>
    </div>
    <div class="row2">
      <div class="field" style="margin:0"><label>Qtd</label><input type="number" id="er-aqty" min="1" step="1" inputmode="numeric" value="1"></div>
      <div class="field" style="margin:0"><label>Preço €</label><input type="number" id="er-aprice" min="0" step="0.01" inputmode="decimal"></div>
    </div>
    <button type="button" class="btn btn-secondary" style="margin-top:10px" onclick="addLine()">＋ Acrescentar linha</button>
  </div>
  <?php endif; ?>

  <div class="section-title">③ Comissão</div>
  <div class="field" style="margin-bottom:8px"><label>% de comissão certa<?= $m['type'] === 'acerto' ? ' (recalcula a comissão e o valor recebido)' : '' ?></label>
    <input type="number" name="comm" id="er-comm" min="0" max="100" step="0.5" inputmode="decimal"
           data-old="<?= esc(rtrim(rtrim(number_format($rate * 100, 2, '.', ''), '0'), '.')) ?>"
           value="<?= esc(rtrim(rtrim(number_format($rate * 100, 2, '.', ''), '0'), '.')) ?>">
  </div>
  <label class="hint" style="display:flex;gap:8px;align-items:flex-start;margin:0 0 8px">
    <input type="checkbox" name="comm_client" value="1" style="margin-top:2px">
    <span>Usar também esta % nas próximas visitas de <?= esc($c['name']) ?> (hoje: <?= comm_pct(comm_rate($c, $u)) ?>%).</span>
  </label>

  <div class="section-title">④ Outras correções (data, nome, NIF…)</div>
  <div id="er-notes-list"></div>
  <button type="button" class="btn btn-ghost" onclick="addNote()">＋ Outra correção em texto</button>

  <label class="hint" style="display:flex;gap:8px;align-items:flex-start;margin:16px 0 0">
    <input type="checkbox" name="apply_stock" value="1" checked style="margin-top:2px">
    <span>Corrigir também o <strong>stock atual</strong> de <?= esc($c['name']) ?> (quantidades/preços que o erro deixou errados na ficha).</span>
  </label>

  <button type="button" class="btn btn-primary" style="margin-top:20px" onclick="goSig()">✍️ Cliente assina a errata</button>
  <button type="button" class="btn btn-secondary" onclick="saveNoSig()">Gravar errata sem assinatura</button>
  <a class="btn btn-ghost" href="recibo.php?id=<?= (int)$m['id'] ?>">Cancelar</a>
</form>

<?php require __DIR__ . '/includes/sig_overlay.php'; ?>
<script>
const CLIENT_NAME = <?= json_encode($m['c_name']) ?>;
const REC_ID      = <?= json_encode($m['rec_id']) ?>;
const KIND_LABEL  = <?= json_encode(array_map('errata_kind_label', array_combine(array_keys($kinds), array_keys($kinds)))) ?>;
let added = [];

function lineState(el) {
  const oq = parseInt(el.dataset.qty, 10), op = parseFloat(el.dataset.price);
  const qi = el.querySelector('.er-qty'), pi = el.querySelector('.er-price');
  let q = parseInt(qi.value, 10); if (qi.disabled || isNaN(q) || q < 0) q = oq;
  let p = parseFloat(String(pi.value).replace(',', '.')); if (isNaN(p) || p < 0) p = op;
  return { idx: parseInt(el.dataset.idx, 10), name: el.dataset.name, kind: el.dataset.kind,
           oq, op, qty: q, price: p, changed: q !== oq || Math.abs(p - op) >= 0.005 };
}
function lines() { return Array.from(document.querySelectorAll('.er-line')).map(lineState); }
function markChanged() {
  document.querySelectorAll('.er-line').forEach(el => el.classList.toggle('er-changed', lineState(el).changed));
}

function fillPrice() {
  const v = document.getElementById('er-aname').value.trim().toLowerCase();
  const opt = Array.from(document.querySelectorAll('#er-catalog option')).find(o => o.value.toLowerCase() === v);
  if (opt) document.getElementById('er-aprice').value = opt.dataset.price;
}
function addLine() {
  const name = document.getElementById('er-aname').value.trim();
  const qty = parseInt(document.getElementById('er-aqty').value, 10);
  const price = parseFloat(String(document.getElementById('er-aprice').value).replace(',', '.')) || 0;
  if (!name || !(qty > 0)) { alert('Indique o produto e a quantidade.'); return; }
  added.push({ kind: document.getElementById('er-akind').value, name, qty, price });
  document.getElementById('er-aname').value = ''; document.getElementById('er-aprice').value = '';
  document.getElementById('er-aqty').value = 1;
  renderAdded();
}
function renderAdded() {
  const box = document.getElementById('er-added-list');
  if (!box) return;
  box.innerHTML = added.map((a, i) =>
    '<div class="prod-row er-line-added" style="display:flex;justify-content:space-between;gap:8px">' +
    '<span>' + escHtml(KIND_LABEL[a.kind] || a.kind) + ': ' + a.qty + '× ' + escHtml(a.name) + ' a ' + fmtEUR(a.price) + '</span>' +
    '<button type="button" class="topbar-back" style="color:var(--red)" onclick="added.splice(' + i + ',1);renderAdded()">✕</button></div>'
  ).join('');
}

function addNote() {
  const d = document.createElement('div');
  d.className = 'er-note';
  d.innerHTML = '<textarea class="er-onde" placeholder="Onde se lê… (ex.: Data 12/03)"></textarea>' +
                '<textarea class="er-deve" placeholder="Deve ler-se… (ex.: Data 13/03)"></textarea>';
  document.getElementById('er-notes-list').appendChild(d);
}
function notes() {
  return Array.from(document.querySelectorAll('.er-note'))
    .map(n => ({ onde: n.querySelector('.er-onde').value.trim(), deve: n.querySelector('.er-deve').value.trim() }))
    .filter(n => n.deve);
}

function line(l) { return l.qty > 0 ? l.qty + '× ' + escHtml(l.name) + ' a ' + fmtEUR(l.price) : '— (sem esta linha)'; }

/* valida e prepara o envio; devolve o resumo para o ecrã de assinatura ou null */
function prepare() {
  if (!document.getElementById('er-reason').value.trim()) { alert('Indique o motivo da errata.'); document.getElementById('er-reason').focus(); return null; }
  const ch = lines().filter(l => l.changed), ns = notes();
  const ci = document.getElementById('er-comm');
  const cNew = parseFloat(String(ci.value).replace(',', '.')), cOld = parseFloat(ci.dataset.old);
  if (ci.value.trim() !== '' && (isNaN(cNew) || cNew < 0 || cNew > 100)) { alert('A comissão tem de ser uma percentagem entre 0 e 100.'); ci.focus(); return null; }
  const rateChanged = ci.value.trim() !== '' && Math.abs(cNew - cOld) >= 0.005;
  if (!ch.length && !added.length && !ns.length && !rateChanged) { alert('Não há nada a corrigir: altere uma linha, a comissão ou escreva uma correção.'); return null; }
  document.getElementById('er-lines').value = JSON.stringify(ch.map(l => ({ idx: l.idx, qty: l.qty, price: l.price })));
  document.getElementById('er-added').value = JSON.stringify(added);
  document.getElementById('er-notes').value = JSON.stringify(ns);
  const row = (a, b) => '<div class="sig-resumo-row"><span>' + a + '</span><span><strong>' + b + '</strong></span></div>';
  const fmtPct = v => String(Math.round(v * 100) / 100).replace('.', ',') + '%';
  return (rateChanged ? row('Comissão ' + fmtPct(cOld), 'Comissão ' + fmtPct(cNew)) : '') +
         ch.map(l => row(line({ qty: l.oq, price: l.op, name: l.name }), line(l))).join('') +
         added.map(a => row('— (em falta)', line(a))).join('') +
         ns.map(n => row(escHtml(n.onde || '—'), escHtml(n.deve))).join('');
}

function goSig() {
  const resumo = prepare();
  if (resumo === null) return;
  Sig.open({
    title: 'Assinar errata',
    instructionHtml: 'Mostre este ecrã ao cliente <strong>' + escHtml(CLIENT_NAME) + '</strong>.<br>' +
      'Assine para confirmar a correção ao recibo Nº ' + escHtml(REC_ID) + '.',
    resumoHtml: '<div class="sig-resumo-head">Onde se lê → Deve ler-se</div>' + resumo,
    onConfirm(dataUrl) {
      document.getElementById('er-signature').value = dataUrl;
      document.getElementById('er-form').submit();
    }
  });
}
function saveNoSig() {
  if (prepare() === null) return;
  if (!confirm('Gravar a errata sem assinatura do cliente?')) return;
  document.getElementById('er-signature').value = '';
  document.getElementById('er-form').submit();
}

addNote();
</script>
<?php require __DIR__ . '/includes/layout_footer.php'; ?>
