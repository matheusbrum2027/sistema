<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

function app_versao_rotulo(): string
{
    return '1.8';
}

/** Identidade da publicação que está no ar. A VPS preenche FLN_COMMIT a cada envio ao GitHub. */
function app_versao_sha(): string
{
    foreach (['FLN_COMMIT', 'VERCEL_GIT_COMMIT_SHA'] as $chave) {
        $sha = getenv($chave);
        if (!is_string($sha) || $sha === '') {
            $sha = (string) ($_SERVER[$chave] ?? $_ENV[$chave] ?? '');
        }
        $sha = strtolower(trim($sha));
        if (preg_match('/^[a-f0-9]{7,64}$/', $sha) === 1) {
            return $sha;
        }
    }
    return '';
}

function app_quem(): string
{
    if (empty($_SESSION['auth'])) {
        return '';
    }
    $papel = (string) ($_SESSION['role'] ?? '');
    if ($papel === 'motorista') {
        $id = (int) ($_SESSION['motorista_id'] ?? 0);
        return $id > 0 ? 'm' . $id : '';
    }
    if ($papel === 'admin') {
        return 'a' . max(0, (int) ($_SESSION['funcionario_id'] ?? 0));
    }
    return '';
}

/** Avisa o master uma vez por publicação e guarda se esta pessoa ainda pode baixar. */
function app_versao_publicar(): void
{
    static $feito = false;
    if ($feito) {
        return;
    }
    $feito = true;
    $sha = app_versao_sha();
    $quem = app_quem();
    if ($sha === '' || $quem === '') {
        return;
    }
    if ((string) ($_SESSION['fln_app_sync'] ?? '') === $sha) {
        return;
    }
    try {
        $r = store_rpc('fln_app_versao', [
            'p_quem' => $quem,
            'p_sha' => $sha,
            'p_avisar' => true,
            'p_base' => store_base(),
        ], 8);
    } catch (Throwable) {
        return;
    }
    if (!is_array($r) || empty($r['ok'])) {
        return;
    }
    $_SESSION['fln_app_sync'] = $sha;
    $_SESSION['fln_app_pode'] = !empty($r['pode']) ? 1 : 0;
}

/** @return array{sha: string, curta: string, pode: bool} */
function app_versao_oferta(): array
{
    $sha = app_versao_sha();
    if ($sha === '' || app_quem() === '') {
        return ['sha' => '', 'curta' => '', 'pode' => false];
    }
    app_versao_publicar();
    return [
        'sha' => $sha,
        'curta' => substr($sha, 0, 7),
        'pode' => (string) ($_SESSION['fln_app_sync'] ?? '') === $sha && !empty($_SESSION['fln_app_pode']),
    ];
}

function app_versao_baixar(): never
{
    $papel = (string) ($_SESSION['role'] ?? '');
    $volta = $papel === 'motorista' ? href('agenda') : href('configuracoes');
    if (empty($_SESSION['auth']) || !in_array($papel, ['admin', 'motorista'], true)) {
        redirect(href('entrar'));
    }
    if (!csrf_ok()) {
        flash('Atualize a página e tente de novo.', 'err');
        redirect($volta);
    }
    $sha = app_versao_sha();
    $quem = app_quem();
    if ($sha === '' || $quem === '') {
        flash('Ainda não há uma publicação nova para baixar.', 'err');
        redirect($volta);
    }
    try {
        $r = store_rpc('fln_app_baixar', [
            'p_quem' => $quem,
            'p_sha' => $sha,
            'p_base' => store_base(),
        ], 8);
    } catch (Throwable) {
        flash('Não foi possível liberar o download agora. Tente de novo.', 'err');
        redirect($volta);
    }
    $_SESSION['fln_app_sync'] = $sha;
    $_SESSION['fln_app_pode'] = 0;
    if (!is_array($r) || empty($r['ok'])) {
        flash('Esta versão já foi baixada. A próxima aparece quando houver outra publicação.', 'err');
        redirect($volta);
    }
    $arquivo = $papel === 'motorista' ? 'fln-transfer.apk' : 'fln-painel.apk';
    redirect('assets/app/' . $arquivo . '?v=' . substr($sha, 0, 7));
}

function app_versao_card(): string
{
    $oferta = app_versao_oferta();
    if ($oferta['curta'] === '') {
        return '';
    }
    $rotulo = app_versao_rotulo();
    $html = '<div class="app-atualizacao"><div><strong>Aplicativo ' . e($rotulo) . '</strong>';
    if ($oferta['pode']) {
        $html .= '<small>Versão ' . e($rotulo) . ' no ar. Este download vale uma vez e some até a próxima publicação.</small></div>';
        $html .= '<form method="post" action="index.php">' . csrf_fields('baixar_app');
        $html .= '<button class="btn btn-primary" type="submit">Baixar atualização</button></form>';
    } else {
        $html .= '<small>A versão ' . e($rotulo) . ' já foi baixada neste acesso. A próxima aparece quando houver outra publicação.</small></div>';
    }
    return $html . '</div>';
}
