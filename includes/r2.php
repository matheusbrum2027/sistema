<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

function r2_configurado(): bool
{
    return str_starts_with(env_valor('R2_ENDPOINT'), 'https://')
        && env_valor('R2_BUCKET') !== ''
        && strlen(env_valor('R2_ACCESS_KEY_ID')) >= 16
        && strlen(env_valor('R2_SECRET_ACCESS_KEY')) >= 32
        && str_starts_with(env_valor('R2_PUBLIC_URL'), 'https://');
}

function r2_publico(string $chave): string
{
    $base = rtrim(env_valor('R2_PUBLIC_URL'), '/');
    $partes = array_map('rawurlencode', explode('/', $chave));
    return $base . '/' . implode('/', $partes);
}

/** @param array<string, string> $extras
 *  @return array{0: int, 1: string}
 */
function r2_pedido(string $metodo, string $chave, string $corpo = '', string $tipo = '', array $extras = []): array
{
    if (!r2_configurado() || !function_exists('curl_init')) {
        return [0, ''];
    }
    $endpoint = rtrim(env_valor('R2_ENDPOINT'), '/');
    $host = (string) parse_url($endpoint, PHP_URL_HOST);
    $bucket = env_valor('R2_BUCKET');
    $caminho = '/' . rawurlencode($bucket);
    if ($chave !== '') {
        $caminho .= '/' . implode('/', array_map('rawurlencode', explode('/', $chave)));
    }
    $agora = gmdate('Ymd\THis\Z');
    $dia = gmdate('Ymd');
    $hash = hash('sha256', $corpo);
    $cabecalhos = [
        'host' => $host,
        'x-amz-content-sha256' => $hash,
        'x-amz-date' => $agora,
    ];
    if ($tipo !== '') {
        $cabecalhos['content-type'] = $tipo;
    }
    foreach ($extras as $nome => $valor) {
        $nome = strtolower((string) $nome);
        if ($nome === '' || !preg_match('/^[a-z0-9-]+$/', $nome)) {
            continue;
        }
        $cabecalhos[$nome] = trim((string) $valor);
    }
    ksort($cabecalhos);
    $canonCab = '';
    $nomes = [];
    foreach ($cabecalhos as $nome => $valor) {
        $canonCab .= $nome . ':' . $valor . "\n";
        $nomes[] = $nome;
    }
    $assinados = implode(';', $nomes);
    $canonical = $metodo . "\n" . $caminho . "\n\n" . $canonCab . "\n" . $assinados . "\n" . $hash;
    $escopo = $dia . '/auto/s3/aws4_request';
    $texto = "AWS4-HMAC-SHA256\n" . $agora . "\n" . $escopo . "\n" . hash('sha256', $canonical);
    $chaveData = hash_hmac('sha256', $dia, 'AWS4' . env_valor('R2_SECRET_ACCESS_KEY'), true);
    $chaveRegiao = hash_hmac('sha256', 'auto', $chaveData, true);
    $chaveServico = hash_hmac('sha256', 's3', $chaveRegiao, true);
    $chaveAssinatura = hash_hmac('sha256', 'aws4_request', $chaveServico, true);
    $assinatura = hash_hmac('sha256', $texto, $chaveAssinatura);
    $autorizacao = 'AWS4-HMAC-SHA256 Credential=' . env_valor('R2_ACCESS_KEY_ID') . '/' . $escopo
        . ', SignedHeaders=' . $assinados . ', Signature=' . $assinatura;
    $http = [];
    foreach ($cabecalhos as $nome => $valor) {
        $http[] = $nome . ': ' . $valor;
    }
    $http[] = 'Authorization: ' . $autorizacao;
    $ch = curl_init($endpoint . $caminho);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_HTTPHEADER => $http,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    curl_ca_nativo($ch);
    if ($corpo !== '' || $metodo === 'PUT') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $corpo);
    }
    $resposta = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $resposta === false ? '' : (string) $resposta];
}

function r2_enviar(string $chave, string $corpo, string $tipo): bool
{
    if ($chave === '' || $corpo === '') {
        return false;
    }
    [$code] = r2_pedido('PUT', $chave, $corpo, $tipo, [
        'cache-control' => 'public, max-age=31536000, immutable',
    ]);
    return $code >= 200 && $code < 300;
}

function r2_apagar(string $chave): void
{
    if ($chave === '') {
        return;
    }
    r2_pedido('DELETE', $chave);
}
