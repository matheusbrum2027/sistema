<?php
declare(strict_types=1);

/**
 * Arquivo: leitura do arquivo .env e acesso a variáveis de ambiente do servidor.
 * Liga com: bootstrap.php chama carregar_env(); store.php e supabase.php usam env_valor().
 * Por que existe: URLs do Supabase, segredos e chaves de API ficam fora do código versionado.
 */

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

/**
 * Para que serve: lê o arquivo .env linha a linha e define variáveis no processo PHP.
 * Onde entra: bootstrap.php chama logo no início, antes de qualquer configuração sensível.
 * Por que existe: o painel precisa de SUPABASE_URL, FLN_SEGREDO etc. sem hardcode no repositório.
 */
function carregar_env(string $arquivo): void
{
    if (!is_file($arquivo) || !is_readable($arquivo)) {
        return;
    }
    $linhas = file($arquivo, FILE_IGNORE_NEW_LINES);
    if ($linhas === false) {
        return;
    }
    foreach ($linhas as $linha) {
        $linha = trim($linha);
        if ($linha === '' || str_starts_with($linha, '#') || !str_contains($linha, '=')) {
            continue;
        }
        [$nome, $valor] = explode('=', $linha, 2);
        $nome = trim($nome);
        $valor = trim($valor);
        if ($nome === '' || getenv($nome) !== false) {
            continue;
        }
        if ((str_starts_with($valor, '"') && str_ends_with($valor, '"')) || (str_starts_with($valor, "'") && str_ends_with($valor, "'"))) {
            $valor = substr($valor, 1, -1);
        }
        putenv($nome . '=' . $valor);
        $_ENV[$nome] = $valor;
    }
}

/**
 * Para que serve: devolve o valor de uma variável de ambiente pelo nome, com fallback opcional.
 * Onde entra: quase todo o projeto (store_rpc, login cron, Google, WhatsApp) via getenv/$_ENV.
 * Por que existe: um único jeito de ler config sem repetir getenv em cada arquivo.
 */
function env_valor(string $nome, string $padrao = ''): string
{
    $valor = getenv($nome);
    if ($valor === false || $valor === '') {
        $valor = (string) ($_ENV[$nome] ?? $padrao);
    }
    return trim($valor);
}

/**
 * Para que serve: devolve a chave GOOGLE_API_KEY para APIs Google só no servidor.
 * Onde entra: google_url_com_key e integrações Drive/Maps em includes como drive.php.
 * Por que existe: a chave não pode ir ao HTML do navegador.
 * Chave de API Google (só servidor). Nunca enviar ao browser.
 */
function google_api_key(): string
{
    return trim(env_valor('GOOGLE_API_KEY'));
}

/**
 * Para que serve: diz se existe chave Google configurada no .env.
 * Onde entra: telas de configuração e drive.php antes de tentar OAuth ou backup.
 * Por que existe: evita chamar Google sem credencial e mostrar erro confuso ao usuário.
 */
function google_api_configurada(): bool
{
    return google_api_key() !== '';
}

/**
 * Para que serve: acrescenta o parâmetro key= na URL de uma API Google se ainda não tiver.
 * Onde entra: requisições server-side a Geocoding, Drive etc. montadas em outros includes.
 * Por que existe: as URLs montadas no código não precisam repetir a chave em todo lugar.
 * Acrescenta key=API_KEY na URL das APIs Google no servidor.
 */
function google_url_com_key(string $url): string
{
    $key = google_api_key();
    if ($key === '' || str_contains($url, 'key=')) {
        return $url;
    }
    $sep = str_contains($url, '?') ? '&' : '?';
    return $url . $sep . 'key=' . rawurlencode($key);
}

/**
 * Para que serve: diz se este servidor mostra o site público (seja motorista e download do APK).
 * Onde entra: index.php antes de abrir essas telas, e o link na tela de entrar.
 * Por que existe: o projeto FLN tem landing; a cópia zerada só tem o painel.
 */
function painel_tem_landing(): bool
{
    $valor = strtolower(env_valor('FLN_LANDING', '1'));
    return !in_array($valor, ['0', 'nao', 'não', 'off', 'false'], true);
}

/**
 * Para que serve: diz se a primeira abertura deve nascer sem reservas, motoristas nem clientes.
 * Onde entra: seed_data, só quando ainda não existe documento no banco.
 * Por que existe: a cópia do EasyPanel começa vazia, sem a frota de demonstração.
 */
function painel_zerado(): bool
{
    $valor = strtolower(env_valor('FLN_ZERADO', '0'));
    return in_array($valor, ['1', 'sim', 'true', 'on'], true);
}
