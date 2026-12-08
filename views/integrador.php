<?php
declare(strict_types=1);
defined('APP') || exit;
$catalogo = integrador_catalogo();
$grupos = [
    'webhook' => 'Recebem pela URL deste painel',
    'contrato' => 'Só entram com contrato da plataforma',
];
view_head('', 'Cada plataforma fica desligada até você colar o segredo e ligar o interruptor.');
?>
<div class="cfg-page">
<section class="card cfg-card">
  <header class="card-h">
    <div>
      <h2>Como a reserva entra</h2>
      <p class="cfg-lead">O site que você já usa continua no webhook de Transfer. Aqui ficam as outras plataformas. Nenhuma delas é consultada daqui: a reserva só aparece em Solicitações quando a plataforma, ou um canal no meio, envia um POST para a URL da linha.</p>
    </div>
  </header>
  <p class="hint">10.com não é um canal de transfer conhecido, por isso não está na lista. 123milhas e MaxMilhas não têm API pública; a linha existe só se alguém encaminhar o pedido.</p>
  <p class="hint">Corpo em JSON: <code>cliente</code>, <code>origem</code>, <code>destino</code>, e se tiver <code>data</code>, <code>hora</code>, <code>telefone</code>, <code>email</code>, <code>valor</code>. O segredo vai no cabeçalho <code>X-FLN-Segredo</code>, ou a assinatura HMAC-SHA256 do corpo vai em <code>X-FLN-Assinatura</code>. O segredo não entra na URL.</p>
  <p class="hint">A leitura da caixa de e-mail fica para a próxima etapa. Esta tela ainda não conecta e-mail.</p>
</section>
<?php foreach ($grupos as $modo => $titulo): ?>
  <h2 class="sec-title"><?= e($titulo) ?></h2>
  <?php foreach ($catalogo as $plataforma): ?>
    <?php if ($plataforma['modo'] !== $modo) { continue; } ?>
    <?php
      $item = integrador_item($db, $plataforma['id']);
      $temSegredo = strlen($item['segredo']) >= 16;
      $ligada = $item['ativo'] && $temSegredo;
    ?>
    <section class="card cfg-card" id="int-<?= e($plataforma['id']) ?>">
      <header class="card-h">
        <div>
          <h2><?= e($plataforma['nome']) ?></h2>
          <p class="cfg-lead"><?= $ligada ? 'Ligada. A reserva cai em Solicitações.' : 'Desligada.' ?> <?= $temSegredo ? 'Segredo salvo.' : 'Sem segredo.' ?></p>
        </div>
        <button class="btn btn-sm" type="button" data-cfg-edit>Editar</button>
      </header>
      <p class="hint"><?= e($plataforma['nota']) ?></p>
      <label class="field full">URL que a plataforma deve chamar
        <input readonly value="<?= e(integrador_url($plataforma['id'])) ?>">
      </label>
      <form method="post" action="index.php" class="form-grid">
        <?= csrf_fields('integracao_salvar') ?>
        <input type="hidden" name="id" value="<?= e($plataforma['id']) ?>">
        <input type="hidden" name="editando" value="0">
        <fieldset class="cfg-lock" disabled>
          <label class="field">Identificador da conta
            <input name="conta" maxlength="80" value="<?= e($item['conta']) ?>" placeholder="código do fornecedor, se a plataforma pedir" autocomplete="off">
          </label>
          <label class="field">Segredo
            <input type="password" name="segredo" maxlength="128" value="" placeholder="<?= $temSegredo ? 'salvo — deixe em branco para manter' : 'mínimo de 16 caracteres' ?>" autocomplete="new-password">
          </label>
          <label class="field"><input type="checkbox" name="ativo" value="1" <?= $item['ativo'] ? 'checked' : '' ?>> Receber reservas desta plataforma</label>
          <div class="form-actions full">
            <button class="btn btn-sm" type="button" data-gerar-segredo>Gerar segredo</button>
            <button class="btn btn-primary" type="submit">Salvar</button>
          </div>
          <p class="hint full">Copie o segredo antes de salvar. Depois desta tela ele não aparece de novo.</p>
        </fieldset>
      </form>
    </section>
  <?php endforeach; ?>
<?php endforeach; ?>
</div>
<script>
document.querySelectorAll('[data-gerar-segredo]').forEach((botao) => {
  botao.addEventListener('click', () => {
    const campo = botao.closest('form')?.querySelector('input[name="segredo"]');
    if (!campo) return;
    const bytes = new Uint8Array(24);
    crypto.getRandomValues(bytes);
    campo.type = 'text';
    campo.value = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
    campo.focus();
    campo.select();
  });
});
</script>
