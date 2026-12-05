<?php
declare(strict_types=1);
defined('APP') || exit;

lixo_reservas_garantir($db);
$de = (string) ($_GET['de'] ?? '');
$ate = (string) ($_GET['ate'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $de)) {
    $de = '';
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ate)) {
    $ate = '';
}
if ($de !== '' && $ate !== '' && $de > $ate) {
    [$de, $ate] = [$ate, $de];
}
$naData = static function (string $data) use ($de, $ate): bool {
    if ($de === '' && $ate === '') {
        return true;
    }
    if ($data === '') {
        return false;
    }
    if ($de !== '' && $data < $de) {
        return false;
    }
    if ($ate !== '' && $data > $ate) {
        return false;
    }
    return true;
};

$listaPronta = is_array($GLOBALS['fln_lista'] ?? null) ? $GLOBALS['fln_lista'] : null;
if ($listaPronta) {
    $rows = [];
    foreach ($db['transfers'] as $t) {
        if (!is_array($t) || (string) ($t['status'] ?? '') !== 'cancelada') {
            continue;
        }
        $rows[] = $t;
    }
    $totalLista = (int) ($listaPronta['total'] ?? count($rows));
    $porLista = max(1, (int) ($listaPronta['por'] ?? 20));
    $pageLista = max(1, (int) ($listaPronta['page'] ?? 1));
    $pagesLista = max(1, (int) ceil($totalLista / $porLista));
    $offsetLista = ($pageLista - 1) * $porLista;
    $pg = [
        'rows' => $rows,
        'page' => min($pageLista, $pagesLista),
        'pages' => $pagesLista,
        'total' => $totalLista,
        'from' => $totalLista === 0 ? 0 : $offsetLista + 1,
        'to' => min($totalLista, $offsetLista + count($rows)),
    ];
} else {
    $rows = array_values(array_filter($db['transfers'], static function (array $t) use ($naData): bool {
        return (string) ($t['status'] ?? '') === 'cancelada' && $naData((string) ($t['data'] ?? ''));
    }));
    usort($rows, static fn(array $a, array $b): int => ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0)));
    $pg = slice_page($rows, 20);
    $rows = $pg['rows'];
}

$removidas = [];
foreach ($db['lixo_reservas'] as $item) {
    if (!is_array($item)) {
        continue;
    }
    $trip = is_array($item['transfer'] ?? null) ? $item['transfer'] : [];
    if (!$naData((string) ($trip['data'] ?? ''))) {
        continue;
    }
    $removidas[] = $item;
}
usort($removidas, static function (array $a, array $b): int {
    return strcmp((string) ($b['excluida_em'] ?? ''), (string) ($a['excluida_em'] ?? ''));
});

$fmtQuando = static function (string $em): string {
    if ($em === '') {
        return '—';
    }
    $dtEm = DateTimeImmutable::createFromFormat('Y-m-d H:i', $em)
        ?: DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $em);
    return $dtEm ? $dtEm->format('d/m/Y H:i') : $em;
};
$consulta = array_filter(['de' => $de, 'ate' => $ate]);
view_head('', 'Canceladas (' . (int) $pg['total'] . ')');
?>
<form class="filters" method="get" action="index.php">
  <input type="hidden" name="p" value="lixo">
  <label>Data (de) <input type="date" name="de" value="<?= e($de) ?>"></label>
  <label>Data (até) <input type="date" name="ate" value="<?= e($ate) ?>"></label>
  <button class="btn btn-sm" type="submit">Filtrar</button>
  <a class="btn btn-sm" href="<?= e(href('lixo')) ?>">Limpar</a>
</form>
<section class="card">
  <?php if ($pg['total'] === 0): ?>
    <?= empty_box('trash', 'Nenhuma reserva cancelada neste período', 'O filtro usa a data da corrida. Sem datas, entram todas as reservas com status cancelada.') ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table-lista">
        <thead>
          <tr>
            <th>Nº</th>
            <th>Cliente</th>
            <th>Trajeto</th>
            <th>Data</th>
            <th>Valor</th>
            <th>Cancelada em</th>
            <th>Ações</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $trip): ?>
            <?php $id = (int) ($trip['id'] ?? 0); ?>
            <tr>
              <td data-label="Nº">#<?= $id ?></td>
              <td data-label="Cliente"><span class="clip" title="<?= e((string) ($trip['cliente'] ?? '')) ?>"><?= e((string) ($trip['cliente'] ?? '—')) ?></span></td>
              <td data-label="Trajeto"><span class="clip" title="<?= e(($trip['origem'] ?? '') . ' → ' . ($trip['destino'] ?? '')) ?>"><?= e(short_place((string) ($trip['origem'] ?? ''))) ?> → <?= e(short_place((string) ($trip['destino'] ?? ''))) ?></span></td>
              <td data-label="Data"><?= e(br_date((string) ($trip['data'] ?? ''))) ?> <span class="hint"><?= e((string) ($trip['hora'] ?? '')) ?></span></td>
              <td data-label="Valor"><?= e(brl((float) ($trip['valor'] ?? 0))) ?></td>
              <td data-label="Cancelada em">—</td>
              <td class="actions">
                <form method="post" action="index.php" data-confirm="Restaurar a reserva #<?= $id ?>? Ela volta para a lista como pendente e a receita em aberto é reaberta.">
                  <?= csrf_fields('set_transfer_status') ?>
                  <input type="hidden" name="id" value="<?= $id ?>">
                  <input type="hidden" name="status" value="pendente">
                  <button class="btn btn-sm btn-primary" type="submit">Restaurar</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?= pager('lixo', $pg, $consulta) ?>
  <?php endif; ?>
</section>
<?php if ($removidas !== []): ?>
<section class="card">
  <div class="card-h"><h2>Removidas do painel</h2></div>
  <p class="hint">Estas saíram da lista de reservas. Não entram na contagem de canceladas acima.</p>
  <div class="table-wrap">
    <table class="table-lista">
      <thead>
        <tr>
          <th>Nº</th>
          <th>Cliente</th>
          <th>Trajeto</th>
          <th>Data</th>
          <th>Valor</th>
          <th>Cancelada em</th>
          <th>Ações</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($removidas as $item): ?>
          <?php
            $trip = is_array($item['transfer'] ?? null) ? $item['transfer'] : [];
            $id = (int) ($item['id'] ?? $trip['id'] ?? 0);
          ?>
          <tr>
            <td data-label="Nº">#<?= $id ?></td>
            <td data-label="Cliente"><span class="clip" title="<?= e((string) ($trip['cliente'] ?? '')) ?>"><?= e((string) ($trip['cliente'] ?? '—')) ?></span></td>
            <td data-label="Trajeto"><span class="clip" title="<?= e(($trip['origem'] ?? '') . ' → ' . ($trip['destino'] ?? '')) ?>"><?= e(short_place((string) ($trip['origem'] ?? ''))) ?> → <?= e(short_place((string) ($trip['destino'] ?? ''))) ?></span></td>
            <td data-label="Data"><?= e(br_date((string) ($trip['data'] ?? ''))) ?> <span class="hint"><?= e((string) ($trip['hora'] ?? '')) ?></span></td>
            <td data-label="Valor"><?= e(brl((float) ($trip['valor'] ?? 0))) ?></td>
            <td data-label="Cancelada em"><?= e($fmtQuando((string) ($item['excluida_em'] ?? ''))) ?></td>
            <td class="actions">
              <form method="post" action="index.php" data-confirm="Restaurar a reserva #<?= $id ?>? Ela volta para a agenda e o financeiro.">
                <?= csrf_fields('restaurar_lixo') ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <button class="btn btn-sm btn-primary" type="submit">Restaurar</button>
              </form>
              <form method="post" action="index.php" data-confirm="Apagar de vez a reserva #<?= $id ?>? Isso não tem volta.">
                <?= csrf_fields('apagar_lixo') ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <button class="btn btn-sm btn-danger" type="submit">Apagar</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>
