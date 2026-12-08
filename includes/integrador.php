<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

/** Catálogo do que realmente existe para uma operação de transfer. Nada aqui liga sozinho. */
function integrador_catalogo(): array
{
    $webhook = 'A plataforma, ou um canal no meio, envia a reserva em POST para a URL deste painel. Sem o segredo e sem o interruptor ligado, o painel recusa.';
    $contrato = 'Não há uma chave pública para ligar daqui. A reserva só chega depois do contrato com a plataforma, pela URL abaixo ou por um canal que encaminhe o pedido. O painel não consulta o site deles.';
    return [
        ['id' => 'gettransfer', 'nome' => 'GetTransfer', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'holidaytaxis', 'nome' => 'HolidayTaxis', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'mozio', 'nome' => 'Mozio', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'jayride', 'nome' => 'Jayride', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'suntransfers', 'nome' => 'Suntransfers', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'hotelbeds', 'nome' => 'Hotelbeds', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'civitatis', 'nome' => 'Civitatis', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'viator', 'nome' => 'Viator', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'klook', 'nome' => 'Klook', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'getyourguide', 'nome' => 'GetYourGuide', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'welcome', 'nome' => 'Welcome Pickups', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'hoppa', 'nome' => 'Hoppa', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'talixo', 'nome' => 'Talixo', 'modo' => 'webhook', 'nota' => $webhook],
        ['id' => 'blacklane', 'nome' => 'Blacklane', 'modo' => 'contrato', 'nota' => $contrato],
        ['id' => 'booking', 'nome' => 'Booking.com', 'modo' => 'contrato', 'nota' => $contrato . ' A Booking entrega reserva pelo programa Connectivity, não por um formulário aberto.'],
        ['id' => 'expedia', 'nome' => 'Expedia', 'modo' => 'contrato', 'nota' => $contrato],
        ['id' => 'decolar', 'nome' => 'Decolar', 'modo' => 'contrato', 'nota' => $contrato . ' A Decolar (Despegar) usa o extranet ou um channel manager.'],
        ['id' => 'cvc', 'nome' => 'CVC', 'modo' => 'contrato', 'nota' => $contrato . ' A CVC costuma mandar a reserva pelo B2B ou por e-mail, não por uma API aberta.'],
        ['id' => 'airbnb', 'nome' => 'Airbnb', 'modo' => 'contrato', 'nota' => $contrato],
        ['id' => 'maxmilhas', 'nome' => 'MaxMilhas', 'modo' => 'contrato', 'nota' => 'Não há API pública de transfer. Se um parceiro encaminhar o pedido, use a URL e o segredo desta linha.'],
        ['id' => 'milhas123', 'nome' => '123milhas', 'modo' => 'contrato', 'nota' => 'Não há API pública de reserva de transfer. A linha fica pronta caso um encaminhador envie o pedido.'],
    ];
}

function integrador_por_id(string $id): ?array
{
    foreach (integrador_catalogo() as $item) {
        if ($item['id'] === $id) {
            return $item;
        }
    }
    return null;
}

function integrador_gravados(array $db): array
{
    $bruto = $db['settings']['integracoes'] ?? [];
    return is_array($bruto) ? $bruto : [];
}

function integrador_item(array $db, string $id): array
{
    $gravado = integrador_gravados($db)[$id] ?? [];
    if (!is_array($gravado)) {
        $gravado = [];
    }
    return [
        'ativo' => !empty($gravado['ativo']),
        'conta' => clip((string) ($gravado['conta'] ?? ''), 80),
        'segredo' => (string) ($gravado['segredo'] ?? ''),
    ];
}

function integrador_url(string $id): string
{
    return rtrim(base_url(), '/') . '/index.php?integracao=' . rawurlencode($id);
}

function integrador_salvar(array &$db): array
{
    if (post('editando') !== '1') {
        return ['Clique em Editar antes de alterar a integração.', ''];
    }
    $id = (string) post('id');
    if (integrador_por_id($id) === null) {
        return ['Plataforma não encontrada.', ''];
    }
    $atual = integrador_item($db, $id);
    $segredo = trim((string) post('segredo'));
    if ($segredo === '') {
        $segredo = $atual['segredo'];
    } elseif (strlen($segredo) < 16 || strlen($segredo) > 128 || preg_match('/\s/', $segredo) === 1) {
        return ['O segredo precisa ter entre 16 e 128 caracteres, sem espaço.', ''];
    }
    $ativo = post('ativo') === '1';
    if ($ativo && strlen($segredo) < 16) {
        return ['Cole o segredo antes de ligar esta plataforma.', ''];
    }
    $lista = integrador_gravados($db);
    $lista[$id] = [
        'ativo' => $ativo,
        'conta' => clip(post('conta'), 80),
        'segredo' => $segredo,
    ];
    $db['settings']['integracoes'] = $lista;
    return [null, 'Integração salva. O segredo não aparece de novo.'];
}

function integrador_receber(string $id): never
{
    header('Content-Type: application/json; charset=utf-8');
    $plataforma = integrador_por_id($id);
    if ($plataforma === null) {
        http_response_code(404);
        echo '{"ok":false}';
        exit;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        http_response_code(405);
        echo '{"ok":false,"erro":"Envie a reserva com POST."}';
        exit;
    }
    $raw = file_get_contents('php://input') ?: '';
    if (strlen($raw) > 65536) {
        http_response_code(413);
        echo '{"ok":false}';
        exit;
    }
    if (!integrador_ritmo_ip($id)) {
        http_response_code(429);
        echo '{"ok":false}';
        exit;
    }
    session_write_close();
    try {
        $db = load_db();
    } catch (Throwable) {
        http_response_code(503);
        echo '{"ok":false}';
        exit;
    }
    $item = integrador_item($db, $id);
    if (!$item['ativo'] || strlen($item['segredo']) < 16) {
        http_response_code(403);
        echo '{"ok":false,"erro":"Integração desligada."}';
        exit;
    }
    $assinatura = trim((string) ($_SERVER['HTTP_X_FLN_ASSINATURA'] ?? ''));
    if (preg_match('/^[0-9a-f]{64}$/i', $assinatura) === 1) {
        $assinatura = strtolower($assinatura);
    }
    $esperado = hash_hmac('sha256', $raw, $item['segredo']);
    $headerSegredo = trim((string) ($_SERVER['HTTP_X_FLN_SEGREDO'] ?? ''));
    $ok = ($assinatura !== '' && hash_equals($esperado, $assinatura))
        || ($headerSegredo !== '' && hash_equals($item['segredo'], $headerSegredo));
    if (!$ok) {
        http_response_code(401);
        echo '{"ok":false}';
        exit;
    }
    if (!fln_ritmo('integracao_' . $id, 30, 600)) {
        http_response_code(429);
        echo '{"ok":false}';
        exit;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        $data = $_POST;
    }
    if (!is_array($data)) {
        http_response_code(422);
        echo '{"ok":false}';
        exit;
    }
    $data['plataforma'] = (string) $plataforma['nome'];
    $pick = static function (array $src, array $keys): string {
        foreach ($keys as $key) {
            if (isset($src[$key]) && trim((string) $src[$key]) !== '') {
                return clip((string) $src[$key], 180);
            }
        }
        return '';
    };
    $cliente = $pick($data, ['cliente', 'nome', 'name', 'passenger']);
    $origem = $pick($data, ['origem', 'pickup', 'inicio']);
    $destino = $pick($data, ['destino', 'dropoff', 'encerramento']);
    if ($cliente === '' || $origem === '' || $destino === '') {
        http_response_code(422);
        echo '{"ok":false,"erro":"Informe cliente, origem e destino."}';
        exit;
    }
    $registro = [
        'cliente' => $cliente,
        'telefone' => $pick($data, ['telefone', 'phone', 'whatsapp']),
        'email' => $pick($data, ['email', 'e-mail']),
        'origem' => $origem,
        'destino' => $destino,
        'data' => $pick($data, ['data', 'date']),
        'hora' => $pick($data, ['hora', 'time']),
        'valor' => (float) str_replace(',', '.', $pick($data, ['valor', 'value'])),
        'tipo' => 'ida',
        'criado_em' => today()->format('Y-m-d H:i'),
        'dados' => webhook_dados_limpos($data),
    ];
    $novo = hook_gravar('inbox', $registro);
    echo json_encode(['ok' => true, 'id' => $novo]);
    exit;
}

function integrador_ritmo_ip(string $id): bool
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'sem');
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fln-ritmo';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $path = $dir . DIRECTORY_SEPARATOR . hash('sha256', 'integracao-ip|' . $id . '|' . $ip) . '.json';
    $fp = fopen($path, 'c+');
    if ($fp === false) {
        return true;
    }
    $ok = true;
    try {
        if (!flock($fp, LOCK_EX)) {
            return true;
        }
        $bruto = stream_get_contents($fp);
        $cortes = json_decode($bruto === false ? '' : $bruto, true);
        if (!is_array($cortes)) {
            $cortes = [];
        }
        $agora = time();
        $cortes = array_values(array_filter($cortes, static fn(mixed $t): bool => is_int($t) && $t > $agora - 60));
        if (count($cortes) >= 20) {
            $ok = false;
        } else {
            $cortes[] = $agora;
            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, json_encode($cortes) ?: '[]');
            fflush($fp);
        }
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
    return $ok;
}
