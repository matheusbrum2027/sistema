<?php
declare(strict_types=1);
defined('APP') || exit;
/**
 * Tela: login do painel (admin, funcionário ou motorista), recuperação de senha, captcha e 2FA.
 * Quem abre: público via index.php?p=entrar (bare); ?acesso=token pré-preenche motorista; autenticado redireciona à agenda.
 * Liga com: captcha_* em bootstrap; POST login, login_2fa e recuperar; sem layout-top do painel.
 */
// Controla fluxo 2FA, recuperação e limpeza de sessão pendente antes de montar o formulário.
$recuperar = isset($_GET['recuperar']);
$cancelar2fa = isset($_GET['cancelar']);
$etapa2fa = !$recuperar && (string) ($_GET['etapa'] ?? '') === '2fa';
if ($cancelar2fa || (!$etapa2fa && !$recuperar && isset($_GET['limpar_2fa']))) {
    unset($_SESSION['pending_2fa']);
}
if ($cancelar2fa) {
    redirect(href('entrar'));
}
$pendente2fa = $etapa2fa ? login_pendente_2fa() : null;
if ($etapa2fa && $pendente2fa === null) {
    flash('A verificação expirou. Entre de novo.', 'err');
    redirect(href('entrar'));
}
$exigeCodigo = !$etapa2fa;
if ($exigeCodigo) {
    captcha_garantir();
    $cap = $_SESSION['captcha'];
    $ver = (int) ($cap['ver'] ?? 1);
}
$acao = $recuperar ? 'recuperar' : ($etapa2fa ? 'login_2fa' : 'login');
$marca = trim((string) ($db['settings']['nome'] ?? ''));
if ($marca === '') {
    $marca = 'Operação';
}
$fraseEntrada = trim((string) ($db['settings']['entrada_frase'] ?? ''));
if ($fraseEntrada === '') {
    $fraseEntrada = 'Reservas, motoristas, veículos e financeiro no mesmo painel.';
}
$conviteEntrada = trim((string) ($db['settings']['entrada_convite'] ?? ''));
if ($conviteEntrada === '') {
    $conviteEntrada = 'Quero ser motorista';
}
$logoEntrada = trim((string) ($db['settings']['logo_entrada'] ?? ''));
if ($logoEntrada === '' && !empty($db['settings']['tem_logo_entrada'])) {
    $logoEntrada = 'index.php?p=marca&k=logo_entrada&v=' . (int) ($db['settings']['marca_v'] ?? 1);
}
if ($logoEntrada === '') {
    $logoEntrada = 'assets/brand/logo-fln.jpg';
}
$acessoNome = '';
$acessoUsuario = '';
$acessoToken = strtolower((string) ($_GET['acesso'] ?? ''));
// Link único do motorista: localiza cadastro pelo hash e preenche usuário na tela de entrada.
if (!$etapa2fa && preg_match('/^[a-f0-9]{32}$/', $acessoToken)) {
    foreach ($db['motoristas'] as $mot) {
        $gravado = strtolower((string) ($mot['acesso'] ?? ''));
        if ($gravado !== '' && hash_equals($gravado, $acessoToken)) {
            $acessoNome = (string) ($mot['nome'] ?? '');
            $emailMot = mb_strtolower(trim((string) ($mot['email'] ?? '')));
            $acessoUsuario = $emailMot !== '' ? $emailMot : (string) ($mot['usuario'] ?? '');
            break;
        }
    }
}
$leadLogin = 'Admin: usuário e senha da operação. Motorista: e-mail cadastrado e a senha-token recebida do administrador.';
if ($acessoNome !== '') {
    $leadLogin = 'Portal de ' . $acessoNome . '. Entre com o e-mail cadastrado e a senha-token. Depois do login, aparecem só as reservas atribuídas a você.';
} elseif ($acessoToken !== '') {
    $leadLogin = 'Este link de motorista não foi encontrado. Peça um novo link ao administrador.';
}
$titulo = $recuperar ? 'Recuperar acesso' : ($etapa2fa ? 'Código do autenticador' : 'Acesse sua operação');
$segRestantes = 30 - (time() % 30);
?>
<section class="auth-screen">
  <aside class="auth-hero">
    <img src="<?= e($logoEntrada) ?>" width="640" height="640" alt="<?= e($marca) ?>">
    <p><?= e($fraseEntrada) ?></p>
  </aside>
  <div class="auth-card">
    <div class="auth-card-top">
      <div>
        <h1><?= e($titulo) ?></h1>
        <?php if (!$etapa2fa): ?>
        <p class="lead"><?= $recuperar ? 'Informe o e-mail da conta. A resposta não indica se o cadastro existe.' : e($leadLogin) ?></p>
        <?php if (!$recuperar && painel_tem_landing()): ?><p class="auth-entrada"><a href="<?= e(href('seja-motorista')) ?>"><?= e($conviteEntrada) ?></a></p><?php endif; ?>
        <?php endif; ?>
      </div>
      <button class="btn theme-btn" type="button" data-theme-toggle><span data-theme-label>Modo escuro</span></button>
    </div>
    <?= render_flash() ?>
    <form method="post" action="index.php" class="form-grid auth-form<?= $etapa2fa ? ' auth-form-2fa' : '' ?>" autocomplete="<?= $etapa2fa ? 'off' : 'on' ?>">
      <?= csrf_fields($acao) ?>
      <?php if ($etapa2fa): ?>
      <div class="auth-2fa full">
        <p class="auth-2fa-passo">Passo 2 de 2</p>
        <p class="auth-2fa-titulo">Abra o Google Authenticator (ou Authy) e digite o código de 6 dígitos</p>
        <label class="field auth-2fa-campo" for="codigo_2fa">
          <span class="auth-2fa-rotulo">Código</span>
          <input id="codigo_2fa" class="auth-2fa-input" name="codigo_2fa" required maxlength="6" minlength="6" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" placeholder="000000" autofocus>
        </label>
        <p class="auth-2fa-timer">O código muda a cada 30s · faltam ~<?= (int) $segRestantes ?>s neste ciclo</p>
      </div>
      <?php else: ?>
      <label class="field full" for="usuario"><?= $recuperar ? 'E-mail' : ($acessoNome !== '' ? 'E-mail do motorista' : 'Usuário ou e-mail') ?>
        <input id="usuario" name="usuario" required maxlength="80" autocomplete="<?= $recuperar || $acessoNome !== '' ? 'email' : 'username' ?>" inputmode="<?= $recuperar || $acessoNome !== '' ? 'email' : 'text' ?>" placeholder="<?= $recuperar || $acessoNome !== '' ? 'nome@email.com' : 'admin ou e-mail do motorista' ?>" value="<?= e($recuperar ? '' : $acessoUsuario) ?>">
      </label>
      <?php if (!$recuperar): ?>
      <label class="field full" for="senha"><?= $acessoNome !== '' ? 'Senha-token' : 'Senha' ?>
        <span class="senha-linha">
          <input id="senha" type="password" name="senha" required maxlength="80" autocomplete="current-password" placeholder="<?= $acessoNome !== '' ? 'token recebido do administrador' : 'senha da operação' ?>">
          <button class="btn" type="button" data-toggle-senha aria-pressed="false" aria-controls="senha">Mostrar</button>
        </span>
      </label>
      <?php endif; ?>
      <?php if ($exigeCodigo): ?>
      <div class="captcha-box full">
        <div class="captcha-head">
          <span id="captcha-rotulo">Código visual anti-bot</span>
          <a class="btn" href="index.php?captcha_novo=1<?= $recuperar ? '&amp;recuperar=1' : '' ?>">Atualizar código</a>
        </div>
        <img src="index.php?captcha=img&amp;v=<?= $ver ?>" width="228" height="76" alt="Imagem do código de verificação. Use o áudio se não conseguir ler.">
        <p class="captcha-ajuda">Cinco caracteres. Espaços são ignorados.</p>
        <a href="index.php?captcha=audio&amp;v=<?= $ver ?>">Ouvir alternativa em áudio</a>
        <label class="field" for="captcha">Digite o código visual
          <input id="captcha" name="captcha" required maxlength="8" autocomplete="off" spellcheck="false" aria-describedby="captcha-rotulo">
        </label>
      </div>
      <?php endif; ?>
      <?php endif; ?>
      <div class="form-actions full">
        <button class="btn btn-primary" type="submit"><?= $recuperar ? 'Enviar instruções' : ($etapa2fa ? 'Entrar' : 'Entrar') ?></button>
        <?php if ($recuperar): ?>
          <a class="btn" href="index.php?p=entrar">Voltar ao login</a>
        <?php elseif ($etapa2fa): ?>
          <a class="btn" href="index.php?p=entrar&amp;cancelar=1">Voltar</a>
        <?php else: ?>
          <a class="btn" href="index.php?p=entrar&amp;recuperar=1">Esqueci a senha</a>
        <?php endif; ?>
      </div>
    </form>
    <?php if (!$etapa2fa && !$recuperar): ?>
    <p class="auth-seguro">Login com usuário, senha e código visual. Se a 2FA estiver ativa, o autenticador pede o código depois. <a href="<?= e(href('privacidade')) ?>">Privacidade</a></p>
    <?php endif; ?>
  </div>
</section>
<?php if ($etapa2fa): ?>
<script>
(function () {
  var input = document.getElementById('codigo_2fa');
  if (!input) return;
  input.addEventListener('input', function () {
    input.value = input.value.replace(/\D+/g, '').slice(0, 6);
    if (input.value.length === 6 && input.form) {
      input.form.requestSubmit ? input.form.requestSubmit() : input.form.submit();
    }
  });
})();
</script>
<?php endif; ?>
