<?php
declare(strict_types=1);
defined('APP') || exit;
/**
 * Tela: o que o painel registra para a operação de transfer.
 * Quem abre: administrador master em index.php?p=conformidade.
 * Liga com: cadastros de motorista e veículo, PDF da reserva, acessos e configurações da empresa.
 */
$s = is_array($db['settings'] ?? null) ? $db['settings'] : [];
$motPend = [];
foreach ($db['motoristas'] ?? [] as $mot) {
    if (!is_array($mot)) {
        continue;
    }
    $erro = conformidade_motorista_erro($mot);
    if ($erro !== '') {
        $motPend[] = (string) ($mot['nome'] ?? 'Motorista') . ': ' . $erro;
    }
}
$veiPend = [];
foreach ($db['veiculos'] ?? [] as $vei) {
    if (!is_array($vei)) {
        continue;
    }
    $erro = conformidade_veiculo_erro($vei);
    if ($erro !== '') {
        $veiPend[] = (string) ($vei['placa'] ?? 'Veículo') . ': ' . $erro;
    }
}
$acessos = is_array($db['acessos'] ?? null) ? $db['acessos'] : [];
$acessos = array_reverse($acessos);
view_head('', 'O painel guarda o cadastro, a reserva, o recibo e o acesso. Isto não substitui a conferência da regra municipal, estadual ou do contador.');
?>
<section class="card">
  <header class="card-h">
    <div>
      <h2>O que esta operação registra</h2>
      <p class="cfg-lead">Transfer turístico segue regra diferente da corrida pedida só por aplicativo. Em Florianópolis o município regulamenta e fiscaliza. O ano mínimo de fabricação agora é <?= (int) conformidade_ano_minimo() ?>.</p>
    </div>
  </header>
  <div class="conf-lista">
    <article class="conf-item">
      <h3>Motorista</h3>
      <p>A Lei 12.587/2012, alterada pela Lei 13.640/2018, pede motorista com CNH e atividade remunerada. Cadastro obrigatório: nome, CPF, telefone, nascimento, CNH categoria B ou superior, validade da CNH, anotação de atividade remunerada (EAR), certidão negativa criminal com validade e inscrição no INSS como contribuinte individual. Sem isso o motorista não entra na reserva.</p>
      <p class="hint"><?= $motPend === [] ? 'Todos os motoristas cadastrados estão com o dossiê completo e válido.' : count($motPend) . ' cadastro(s) ainda incompleto(s) ou vencido(s).' ?></p>
      <?php foreach (array_slice($motPend, 0, 12) as $linha): ?><p class="hint"><?= e($linha) ?></p><?php endforeach; ?>
    </article>
    <article class="conf-item">
      <h3>Veículo</h3>
      <p>Cadastro obrigatório: apelido, placa, marca, modelo, cor, lugares, ano dentro do limite de 8 anos de Florianópolis, CRLV com validade e seguro APP de passageiros com validade. O DPVAT não está sendo cobrado e não é pedido no cadastro. A reserva exige o veículo de cada trecho, e o PDF de confirmação mostra esse veículo.</p>
      <p class="hint"><?= $veiPend === [] ? 'Todos os veículos cadastrados estão com documento válido.' : count($veiPend) . ' veículo(s) ainda incompleto(s), vencido(s) ou fora do limite de idade.' ?></p>
      <?php foreach (array_slice($veiPend, 0, 12) as $linha): ?><p class="hint"><?= e($linha) ?></p><?php endforeach; ?>
    </article>
    <article class="conf-item">
      <h3>Reserva e recibo</h3>
      <p>A nova reserva pede cliente com nome, CPF ou CNPJ, telefone e e-mail. Ao colocar o motorista, o trecho pede o repasse e o veículo. O PDF de confirmação é o recibo: serviço, motorista, veículo, preço e forma de pagamento. O CDC (Lei 8.078/1990) e o Decreto 7.962/2013 pedem preço claro; o valor cobrado sai no PDF, salvo quando a reserva esconde os valores do cliente.</p>
    </article>
    <article class="conf-item">
      <h3>Empresa e tributos</h3>
      <p>Razão social: <?= e(trim((string) ($s['razao'] ?? '')) !== '' ? (string) $s['razao'] : 'não informada') ?>. CNPJ: <?= e(trim((string) ($s['cnpj'] ?? '')) !== '' ? (string) $s['cnpj'] : 'não informado') ?>. Inscrição municipal: <?= e(trim((string) ($s['inscricao_municipal'] ?? '')) !== '' ? (string) $s['inscricao_municipal'] : 'não informada') ?>. Regime: <?= e(trim((string) ($s['regime_tributario'] ?? '')) !== '' ? (string) $s['regime_tributario'] : 'não informado') ?>.</p>
      <p>ISS e nota fiscal continuam com a empresa e o contador. A LC 214/2025 trata da transição para IBS e CBS; o regime fica anotado nas configurações. O painel não emite a nota.</p>
    </article>
    <article class="conf-item">
      <h3>Dados pessoais e acesso</h3>
      <p>A <a href="<?= e(href('privacidade')) ?>">política de privacidade</a> diz quais dados a operação usa. Encarregado: <?= e(trim((string) ($s['encarregado_nome'] ?? '')) !== '' ? (string) $s['encarregado_nome'] : 'não informado') ?><?php $mailEnc = trim((string) ($s['encarregado_email'] ?? '')); if ($mailEnc !== ''): ?> · <?= e($mailEnc) ?><?php endif; ?>.</p>
      <p>Cada entrada no painel fica registrada com data, quem entrou e IP. O Marco Civil (Lei 12.965/2014) pede esse registro por 6 meses; o que passa disso é apagado. Há <?= count($acessos) ?> acesso(s) guardado(s).</p>
    </article>
    <article class="conf-item">
      <h3>Pagamento</h3>
      <p>A reserva registra o valor e a forma de pagamento. O painel não guarda saldo do cliente nem repassa dinheiro de corrida por conta própria. Se isso mudar, a Lei 12.865/2013 passa a valer para essa guarda ou repasse.</p>
    </article>
    <article class="conf-item">
      <h3>Fora de Florianópolis</h3>
      <p>Viagem para outra cidade, como Balneário Camboriú, também envolve regra estadual de fretamento, inclusive o Decreto 1.342/2021. Quando o endereço cita outra cidade, o PDF da reserva avisa esse trecho.</p>
    </article>
    <article class="conf-item">
      <h3>Acessibilidade</h3>
      <p>A Lei 13.146/2015 pede acessibilidade e proíbe discriminar. O painel usa idioma português, link para o conteúdo, foco visível e rótulo nos botões de fechar. Pedido de viagem acessível deve ser anotado na observação da reserva.</p>
    </article>
    <article class="conf-item">
      <h3>O que ainda não está fechado fora do painel</h3>
      <p>O vínculo de emprego de motorista de aplicativo depende do Tema 1.291 no STF. O PLP 152/2025 trata do autônomo de plataforma. Transfer turístico não se confunde com essa corrida de aplicativo. A regra municipal em vigor precisa ser confirmada na Câmara ou na Secretaria de Mobilidade.</p>
    </article>
  </div>
</section>
<?php if ($acessos !== []): ?>
<section class="card">
  <header class="card-h"><div><h2>Últimos acessos</h2><p class="cfg-lead">Guardados por 6 meses.</p></div></header>
  <div class="table-wrap">
    <table class="table-lista">
      <thead><tr><th>Quando</th><th>Quem</th><th>IP</th></tr></thead>
      <tbody>
        <?php foreach (array_slice($acessos, 0, 40) as $acesso): if (!is_array($acesso)) { continue; } ?>
          <tr>
            <td><?= e((string) ($acesso['em'] ?? '')) ?></td>
            <td><?= e((string) ($acesso['quem'] ?? '')) ?></td>
            <td><?= e((string) ($acesso['ip'] ?? '')) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>
