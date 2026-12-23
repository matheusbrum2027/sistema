<?php
declare(strict_types=1);
defined('APP') || exit;
/**
 * Tela pública: política de privacidade da operação.
 * Quem abre: index.php?p=privacidade, a partir do login, da inscrição e do painel.
 * Liga com: dados da empresa em Configurações.
 */
$s = is_array($db['settings'] ?? null) ? $db['settings'] : [];
$nome = trim((string) ($s['nome'] ?? '')) !== '' ? (string) $s['nome'] : 'FLN Transfer';
$razao = trim((string) ($s['razao'] ?? ''));
$cnpj = trim((string) ($s['cnpj'] ?? ''));
$endereco = trim((string) ($s['endereco'] ?? ''));
$encNome = trim((string) ($s['encarregado_nome'] ?? ''));
$encEmail = trim((string) ($s['encarregado_email'] ?? ''));
$email = trim((string) ($s['email'] ?? ''));
?>
<article class="card" style="max-width:760px;margin:24px auto;padding:24px">
  <h1>Privacidade · <?= e($nome) ?></h1>
  <p>Esta página diz quais dados a operação usa para reserva, cadastro e acesso ao painel. A base é a Lei 13.709/2018.</p>
  <h2>Quem trata os dados</h2>
  <p><?= e($razao !== '' ? $razao : $nome) ?><?php if ($cnpj !== ''): ?>, CNPJ <?= e($cnpj) ?><?php endif; ?><?php if ($endereco !== ''): ?>, <?= e($endereco) ?><?php endif; ?>.</p>
  <h2>Para que os dados entram</h2>
  <p>Nome, CPF ou CNPJ, telefone e e-mail do cliente entram para criar a reserva, emitir o recibo e falar sobre a viagem. Dados do motorista e do veículo entram para escalar a viagem e conferir CNH, EAR, certidão, INSS, CRLV e seguro. O login guarda data, identificação de quem entrou e IP por 6 meses.</p>
  <h2>Com quem os dados circulam</h2>
  <p>A equipe da operação vê o necessário para a viagem. O motorista vê a reserva atribuída a ele. O PDF de confirmação leva os dados daquela reserva para o cliente.</p>
  <h2>Pedido do titular</h2>
  <p>Para acessar, corrigir ou pedir exclusão, fale com o encarregado<?php if ($encNome !== ''): ?> <?= e($encNome) ?><?php endif; ?><?php if ($encEmail !== ''): ?> pelo e-mail <?= e($encEmail) ?><?php elseif ($email !== ''): ?> pelo e-mail <?= e($email) ?><?php endif; ?>.</p>
  <p><a href="<?= e(href('entrar')) ?>">Voltar ao login</a></p>
</article>
