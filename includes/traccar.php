<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

function traccar_ativo(): bool
{
    return env_valor('TRACCAR_URL') !== '' && env_valor('TRACCAR_TOKEN') !== '';
}

function traccar_base(): string
{
    return rtrim(env_valor('TRACCAR_URL'), '/');
}

/** @return array{ok:bool,status:int,dados:?array,texto:string} */
function traccar_http(string $metodo, string $caminho, ?array $corpo = null, int $timeout = 5, string $formato = 'json'): array
{
    $vazio = ['ok' => false, 'status' => 0, 'dados' => null, 'texto' => ''];
    if (!traccar_ativo() || !function_exists('curl_init')) {
        return $vazio;
    }
    $metodo = strtoupper($metodo);
    if (!in_array($metodo, ['GET', 'POST', 'PUT', 'DELETE'], true)) {
        return $vazio;
    }
    if ($caminho === '' || $caminho[0] !== '/') {
        $caminho = '/' . ltrim($caminho, '/');
    }
    $formato = $formato === 'form' ? 'form' : 'json';
    $timeout = max(1, $timeout);
    $url = traccar_base() . '/api' . $caminho;
    $ch = curl_init($url);
    if ($ch === false) {
        traccar_log($metodo, $caminho, 0);
        return $vazio;
    }
    $opcoes = [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . env_valor('TRACCAR_TOKEN'),
            'Content-Type: ' . ($formato === 'form' ? 'application/x-www-form-urlencoded' : 'application/json'),
            'Accept: ' . ($formato === 'form' ? 'application/json, text/plain' : 'application/json'),
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    if ($corpo !== null) {
        if ($formato === 'form') {
            $opcoes[CURLOPT_POSTFIELDS] = http_build_query($corpo);
        } else {
            $json = json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                curl_close($ch);
                return $vazio;
            }
            $opcoes[CURLOPT_POSTFIELDS] = $json;
        }
    }
    curl_setopt_array($ch, $opcoes);
    if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    }
    $bruto = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($bruto === false || $status === 0 || $status >= 400) {
        traccar_log($metodo, $caminho, $status);
        return ['ok' => false, 'status' => $status, 'dados' => null, 'texto' => ''];
    }
    if ($formato === 'form') {
        return ['ok' => true, 'status' => $status, 'dados' => null, 'texto' => is_string($bruto) ? trim($bruto) : ''];
    }
    $dados = null;
    if (is_string($bruto) && $bruto !== '') {
        $json = json_decode($bruto, true);
        $dados = is_array($json) ? $json : null;
    }
    return ['ok' => true, 'status' => $status, 'dados' => $dados, 'texto' => ''];
}

function traccar_log(string $metodo, string $caminho, int $status): void
{
    $rota = parse_url($caminho, PHP_URL_PATH);
    $rota = is_string($rota) && $rota !== '' ? $rota : $caminho;
    error_log('fln traccar ' . $metodo . ' ' . $rota . ' http=' . $status);
}

function traccar_uid_gerar(): string
{
    return 'trk' . bin2hex(random_bytes(16));
}

function traccar_device_criar(string $nome, string $uid): ?int
{
    if (!traccar_ativo() || $nome === '' || $uid === '') {
        return null;
    }
    $resp = traccar_http('POST', '/devices', [
        'name' => $nome,
        'uniqueId' => $uid,
    ]);
    if (!$resp['ok'] || !is_array($resp['dados'])) {
        return null;
    }
    $id = (int) ($resp['dados']['id'] ?? 0);
    return $id > 0 ? $id : null;
}

function traccar_device_desativar(int $deviceId): bool
{
    if (!traccar_ativo() || $deviceId <= 0) {
        return false;
    }
    $lido = traccar_http('GET', '/devices/' . $deviceId);
    if (!$lido['ok'] || !is_array($lido['dados']) || !isset($lido['dados']['id'])) {
        return false;
    }
    $objeto = $lido['dados'];
    $objeto['disabled'] = true;
    $gravado = traccar_http('PUT', '/devices/' . $deviceId, $objeto);
    return $gravado['ok'];
}

function traccar_device_compartilhar(int $deviceId, DateTimeInterface $expira): ?string
{
    if (!traccar_ativo() || $deviceId <= 0) {
        return null;
    }
    try {
        $utc = DateTimeImmutable::createFromInterface($expira)->setTimezone(new DateTimeZone('UTC'));
    } catch (Throwable) {
        error_log('fln traccar POST /devices/share http=0');
        return null;
    }
    $corpo = [
        'deviceId' => $deviceId,
        'expiration' => $utc->format('Y-m-d\TH:i:s\Z'),
    ];
    $resp = traccar_http('POST', '/share/device', $corpo, 5, 'form');
    if (!$resp['ok'] && in_array($resp['status'], [404, 405], true)) {
        $resp = traccar_http('POST', '/devices/share', $corpo, 5, 'form');
    }
    if (!$resp['ok']) {
        return null;
    }
    $token = traccar_share_ler($resp['texto']);
    if ($token === null) {
        error_log('fln traccar POST /share/device http=' . (int) $resp['status']);
        return null;
    }
    return $token;
}

function traccar_share_ler(string $texto): ?string
{
    $texto = trim($texto);
    $json = json_decode($texto, true);
    if (is_string($json)) {
        $texto = trim($json);
    } elseif (is_array($json) && isset($json['token']) && is_string($json['token'])) {
        $texto = trim($json['token']);
    }
    if ($texto === '' || strlen($texto) > 512 || preg_match('/\s/', $texto) === 1 || str_starts_with($texto, '{') || str_starts_with($texto, '<') || str_starts_with($texto, '"')) {
        return null;
    }
    return $texto;
}

function traccar_link_acompanhar(string $shareToken): string
{
    $base = traccar_base();
    if ($base === '' || $shareToken === '') {
        return '';
    }
    return $base . '/?token=' . urlencode($shareToken);
}

function traccar_device_apagar(int $deviceId): bool
{
    if (!traccar_ativo() || $deviceId <= 0) {
        return false;
    }
    return traccar_http('DELETE', '/devices/' . $deviceId)['ok'];
}

function traccar_posicao_enviar(string $uid, float $lat, float $lng, ?float $precisao = null, ?int $timestamp = null): bool
{
    if (!traccar_ativo() || $uid === '' || !function_exists('curl_init')) {
        return false;
    }
    if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        return false;
    }
    $base = rtrim(env_valor('TRACCAR_GEO_URL'), '/');
    if ($base === '') {
        return false;
    }
    $consulta = 'id=' . urlencode($uid)
        . '&lat=' . urlencode((string) $lat)
        . '&lon=' . urlencode((string) $lng);
    if ($precisao !== null) {
        $consulta .= '&accuracy=' . urlencode((string) $precisao);
    }
    if ($timestamp !== null) {
        $consulta .= '&timestamp=' . $timestamp;
    }
    $destinos = [$base . '/?' . $consulta];
    if (!str_contains($base, 'felipe_traccar')) {
        $destinos[] = 'http://felipe_traccar:5055/?' . $consulta;
    }
    $ultimo = 0;
    foreach ($destinos as $url) {
        $ultimo = traccar_geo_http($url);
        if ($ultimo === 200) {
            return true;
        }
    }
    error_log('fln traccar GET geo http=' . $ultimo);
    return false;
}

function traccar_geo_http(string $url): int
{
    try {
        $ch = curl_init($url);
        if ($ch === false) {
            return 0;
        }
        $https = str_starts_with($url, 'https://');
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => $https,
            CURLOPT_SSL_VERIFYHOST => $https ? 2 : 0,
        ]);
        if ($https && PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        $bruto = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($bruto === false) {
            return 0;
        }
        return $status;
    } catch (Throwable) {
        return 0;
    }
}

/** @return array{lat:float,lng:float,velocidade:float,hora:string}|null */
function traccar_ultima_posicao(int $deviceId): ?array
{
    if (!traccar_ativo() || $deviceId <= 0) {
        return null;
    }
    $resp = traccar_http('GET', '/positions?deviceId=' . $deviceId);
    if (!$resp['ok'] || !is_array($resp['dados'])) {
        return null;
    }
    $lista = isset($resp['dados']['latitude']) ? [$resp['dados']] : $resp['dados'];
    $melhor = null;
    $melhorHora = '';
    foreach ($lista as $item) {
        if (!is_array($item) || !isset($item['latitude'], $item['longitude'])) {
            continue;
        }
        $hora = (string) ($item['fixTime'] ?? $item['deviceTime'] ?? $item['serverTime'] ?? '');
        if ($melhor === null || strcmp($hora, $melhorHora) > 0) {
            $melhor = $item;
            $melhorHora = $hora;
        }
    }
    if ($melhor === null) {
        return null;
    }
    return [
        'lat' => (float) $melhor['latitude'],
        'lng' => (float) $melhor['longitude'],
        'velocidade' => (float) ($melhor['speed'] ?? 0),
        'hora' => $melhorHora,
    ];
}
