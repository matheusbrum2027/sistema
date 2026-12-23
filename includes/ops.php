<?php
declare(strict_types=1);

function base_url(): string
{
    $cfg = rtrim(env_valor('APP_URL', ''), '/');
    if ($cfg !== '' && preg_match('#^https?://#i', $cfg)) {
        return $cfg;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8090');
    $dir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
    $dir = rtrim($dir, '/');
    if ($dir === '/' || $dir === '.') {
        $dir = '';
    }
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

function hook_url(string $secret): string
{
    return base_url() . '/index.php?hook=' . rawurlencode($secret);
}

function link_motorista(array $mot): string
{
    $token = strtolower((string) ($mot['acesso'] ?? ''));
    $url = rtrim(base_url(), '/') . '/index.php?p=entrar';
    if (preg_match('/^[a-f0-9]{32}$/', $token)) {
        $url .= '&acesso=' . rawurlencode($token);
    }
    return $url;
}

function short_place(string $place): string
{
    $place = trim($place);
    if (mb_strlen($place) <= 42) {
        return $place;
    }
    return mb_substr($place, 0, 40) . '…';
}

/** Embarque e desembarque do trecho que o motorista vê no cartão. */
function rota_do_trecho(array $trip, string $kind): array
{
    $tipo = (string) ($trip['tipo'] ?? '');
    if ($kind === 'volta' && $tipo === 'ida_volta') {
        $de = trim((string) ($trip['volta_origem'] ?? ''));
        $para = trim((string) ($trip['volta_destino'] ?? ''));
        if ($de === '') {
            $de = trim((string) ($trip['destino'] ?? ''));
        }
        if ($para === '') {
            $para = trim((string) ($trip['origem'] ?? ''));
        }
    } else {
        $de = trim((string) ($trip['origem'] ?? ''));
        $para = trim((string) ($trip['destino'] ?? ''));
        if ($kind === 'volta') {
            $voltaDe = trim((string) ($trip['volta_origem'] ?? ''));
            $voltaPara = trim((string) ($trip['volta_destino'] ?? ''));
            if ($voltaDe !== '') {
                $de = $voltaDe;
            }
            if ($voltaPara !== '') {
                $para = $voltaPara;
            }
        }
    }
    return ['de' => $de, 'para' => $para];
}

function rotulo_trecho(array $leg): string
{
    $label = trim((string) ($leg['label'] ?? ''));
    if ((string) ($leg['conjunto'] ?? '') === 'ida_volta' && $label !== '') {
        return 'IDA E VOLTA · ' . $label;
    }
    return $label;
}

function rota_titulo_html(string $de, string $para): string
{
    $de = trim($de);
    $para = trim($para);
    if ($de === '' && $para === '') {
        return '';
    }
    $html = '<span class="rota-titulo">';
    if ($de !== '') {
        $html .= '<span class="rota-embarque">' . e($de) . '</span>';
    }
    if ($para !== '') {
        $html .= '<span class="rota-desembarque">' . e($para) . '</span>';
    }
    return $html . '</span>';
}

function momento_passou(string $data, string $hora): bool
{
    $hora = $hora !== '' ? $hora : '00:00';
    $quando = DateTimeImmutable::createFromFormat('Y-m-d H:i', $data . ' ' . $hora, new DateTimeZone('America/Sao_Paulo'));
    if (!$quando) {
        return false;
    }
    $agora = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
    return $quando < $agora;
}

function lixo_reservas_garantir(array &$db): void
{
    if (!isset($db['lixo_reservas']) || !is_array($db['lixo_reservas'])) {
        $db['lixo_reservas'] = [];
        $GLOBALS['fln_lixo_novo'] = true;
    }
}

/** O cancelamento fica em Cancelados sem prazo. Nada sai da lista sozinho. */
function lixo_reservas_expirar(array &$db): int
{
    lixo_reservas_garantir($db);
    return 0;
}

function agenda_legs(array $trip): array
{
    $tipo = (string) ($trip['tipo'] ?? 'ida');
    $legs = [];
    if ($tipo === 'trajetos' && is_array($trip['trajetos'] ?? null) && $trip['trajetos'] !== []) {
        foreach ($trip['trajetos'] as $i => $trecho) {
            $legs[] = [
                'data' => (string) ($trecho['data'] ?? $trip['data']),
                'hora' => (string) ($trecho['hora'] ?? ''),
                'kind' => 'ida',
                'label' => 'T' . ($i + 1),
                'place' => short_place((string) ($trecho['desembarque'] ?? $trecho['embarque'] ?? '')),
            ];
        }
    } elseif ($tipo === 'hora' || $tipo === 'por_hora') {
        $legs[] = [
            'data' => (string) $trip['data'],
            'hora' => (string) ($trip['hora'] ?? ''),
            'kind' => 'ida',
            'label' => 'HORA',
            'place' => short_place((string) $trip['destino']),
        ];
    } elseif ($tipo !== 'volta') {
        $legs[] = [
            'data' => (string) $trip['data'],
            'hora' => (string) ($trip['hora'] ?? ''),
            'kind' => 'ida',
            'label' => ($trip['conjunto'] ?? '') === 'trajetos' ? 'T' . max(1, (int) ($trip['ordem'] ?? 1)) : 'IDA',
            'place' => short_place((string) $trip['destino']),
        ];
    }
    if ($tipo === 'volta' || $tipo === 'ida_volta') {
        $data = (string) ($trip['data_volta'] ?? '');
        if ($data === '') {
            $data = (string) $trip['data'];
        }
        $hora = (string) ($trip['hora_volta'] ?? '');
        if ($hora === '') {
            $hora = (string) ($trip['hora'] ?? '');
        }
        $lugarVolta = trim((string) ($trip['volta_destino'] ?? ''));
        if ($lugarVolta === '') {
            $lugarVolta = (string) ($trip['origem'] ?? '');
        }
        $legs[] = [
            'data' => $data,
            'hora' => $hora,
            'kind' => 'volta',
            'label' => 'VOLTA',
            'place' => short_place($lugarVolta),
        ];
    }
    $conjunto = (string) ($trip['conjunto'] ?? '');
    foreach ($legs as &$leg) {
        $rota = rota_do_trecho($trip, (string) ($leg['kind'] ?? ''));
        $leg['de'] = $rota['de'];
        $leg['para'] = $rota['para'];
        $leg['place'] = $rota['para'] !== '' ? $rota['de'] . ' → ' . $rota['para'] : $rota['de'];
        $leg['conjunto'] = $conjunto;
        $leg['passou'] = momento_passou($leg['data'], $leg['hora']);
        $leg['id'] = (int) $trip['id'];
    }
    unset($leg);
    return $legs;
}

function tipo_badges(array $trip): string
{
    $tipo = (string) ($trip['tipo'] ?? 'ida');
    $conjunto = (string) ($trip['conjunto'] ?? '');
    $html = match (true) {
        $tipo === 'hora' => '<span class="tag tag-ida">Por hora</span>',
        $tipo === 'trajetos' => '<span class="tag tag-ida">Trajetos</span>',
        $tipo === 'volta' && $conjunto === 'ida_volta' => '<span class="tag tag-volta">Ida e Volta · Volta</span>',
        $tipo === 'volta' => '<span class="tag tag-volta">Volta</span>',
        $tipo === 'ida' && $conjunto === 'trajetos' => '<span class="tag tag-ida">Destino ' . max(1, (int) ($trip['ordem'] ?? 1)) . '</span>',
        $tipo === 'ida' && $conjunto === 'ida_volta' => '<span class="tag tag-ida">Ida e Volta · Ida</span>',
        $tipo === 'ida_volta' => '<span class="tag tag-ida">Ida e Volta · Ida</span> <span class="tag tag-volta">Volta</span>',
        default => '<span class="tag tag-ida">Somente Ida</span>',
    };
    if (!empty($trip['faturado'])) {
        $html .= ' <span class="tag tag-fat">Faturado</span>';
    }
    return $html;
}

function perfil_cliente(array $c): int
{
    $campos = ['nome', 'tipo', 'email', 'telefone', 'documento', 'cidade', 'endereco'];
    $ok = 0;
    foreach ($campos as $campo) {
        if (trim((string) ($c[$campo] ?? '')) !== '') {
            $ok++;
        }
    }
    return (int) round($ok / count($campos) * 100);
}

/**
 * Espelha nome/telefone do cadastro do motorista no que depende dele:
 * lançamentos de repasse + vínculo de atendimento WhatsApp (se o telefone mudou).
 * As reservas já usam motorista_id; nome/telefone vêm ao vivo do cadastro.
 */
function sincronizar_motorista_nas_reservas(array &$db, array $antes, array $depois): int
{
    $mid = (int) ($depois['id'] ?? 0);
    if ($mid <= 0) {
        return 0;
    }
    $n = 0;
    foreach ($db['transfers'] as $t) {
        if (viagem_do_motorista($t, $mid)) {
            $n++;
        }
    }
    $nomeNovo = (string) ($depois['nome'] ?? '');
    foreach ($db['lancamentos'] as &$lanc) {
        if ((int) ($lanc['motorista_id'] ?? 0) !== $mid) {
            continue;
        }
        if (($lanc['papel'] ?? '') === 'repasse' && $nomeNovo !== '') {
            $lanc['cliente'] = $nomeNovo;
        }
    }
    unset($lanc);

    $foneAntes = function_exists('wa_number')
        ? wa_number((string) ($antes['telefone'] ?? ''))
        : preg_replace('/\D+/', '', (string) ($antes['telefone'] ?? ''));
    $foneDepois = function_exists('wa_number')
        ? wa_number((string) ($depois['telefone'] ?? ''))
        : preg_replace('/\D+/', '', (string) ($depois['telefone'] ?? ''));
    if (
        $foneAntes !== ''
        && $foneDepois !== ''
        && $foneAntes !== $foneDepois
        && function_exists('atendimento_store_garantir')
        && function_exists('atendimento_fone_chave')
    ) {
        atendimento_store_garantir($db);
        $chaveAntiga = atendimento_fone_chave($foneAntes);
        $chaveNova = atendimento_fone_chave($foneDepois);
        if ($chaveAntiga !== '' && $chaveNova !== '' && isset($db['atendimento']['por_fone'][$chaveAntiga])) {
            $ctx = $db['atendimento']['por_fone'][$chaveAntiga];
            $papel = (string) ($ctx['papel'] ?? '');
            // Só move se o vínculo era do motorista (não do cliente no mesmo número antigo).
            if ($papel === 'motorista' || $papel === '') {
                unset($db['atendimento']['por_fone'][$chaveAntiga]);
                if (!isset($db['atendimento']['por_fone'][$chaveNova])) {
                    $ctx['papel'] = 'motorista';
                    $db['atendimento']['por_fone'][$chaveNova] = $ctx;
                }
            }
        }
    }
    return $n;
}

/**
 * Espelha nome/telefone/e-mail/documento do cadastro do cliente em todas as reservas ligadas.
 * Também recupera reservas antigas sem cliente_id que batem com o nome + telefone anterior.
 */
function sincronizar_cliente_nas_reservas(array &$db, array $antes, array $depois): int
{
    $clienteId = (int) ($depois['id'] ?? 0);
    if ($clienteId <= 0) {
        return 0;
    }
    $nomeAntes = mb_strtolower(trim((string) ($antes['nome'] ?? '')));
    $foneAntes = function_exists('wa_number')
        ? wa_number((string) ($antes['telefone'] ?? ''))
        : preg_replace('/\D+/', '', (string) ($antes['telefone'] ?? ''));
    $foneDepois = function_exists('wa_number')
        ? wa_number((string) ($depois['telefone'] ?? ''))
        : preg_replace('/\D+/', '', (string) ($depois['telefone'] ?? ''));
    $n = 0;
    foreach ($db['transfers'] as &$tc) {
        $tid = (int) ($tc['cliente_id'] ?? 0);
        $mesmoId = $tid === $clienteId;
        $orfao = false;
        if (!$mesmoId && $tid <= 0 && $nomeAntes !== '') {
            $nomeTrip = mb_strtolower(trim((string) ($tc['cliente'] ?? '')));
            $foneTrip = function_exists('wa_number')
                ? wa_number((string) ($tc['telefone'] ?? ''))
                : preg_replace('/\D+/', '', (string) ($tc['telefone'] ?? ''));
            $orfao = $nomeTrip === $nomeAntes && $foneAntes !== '' && $foneTrip === $foneAntes;
        }
        if (!$mesmoId && !$orfao) {
            continue;
        }
        $tc['cliente_id'] = $clienteId;
        $tc['cliente'] = (string) ($depois['nome'] ?? '');
        $tc['telefone'] = (string) ($depois['telefone'] ?? '');
        $tc['email'] = (string) ($depois['email'] ?? '');
        $tc['documento'] = (string) ($depois['documento'] ?? '');
        $n++;
    }
    unset($tc);

    // Atendimento WhatsApp: se o telefone mudou, move o vínculo da reserva para o número novo.
    if (
        $foneAntes !== ''
        && $foneDepois !== ''
        && $foneAntes !== $foneDepois
        && function_exists('atendimento_store_garantir')
        && function_exists('atendimento_fone_chave')
    ) {
        atendimento_store_garantir($db);
        $chaveAntiga = atendimento_fone_chave($foneAntes);
        $chaveNova = atendimento_fone_chave($foneDepois);
        if ($chaveAntiga !== '' && $chaveNova !== '' && isset($db['atendimento']['por_fone'][$chaveAntiga])) {
            $ctx = $db['atendimento']['por_fone'][$chaveAntiga];
            unset($db['atendimento']['por_fone'][$chaveAntiga]);
            if (!isset($db['atendimento']['por_fone'][$chaveNova])) {
                $db['atendimento']['por_fone'][$chaveNova] = $ctx;
            }
        }
    }
    return $n;
}

function portal_label(array $mot): string
{
    $email = mb_strtolower(trim((string) ($mot['email'] ?? $mot['usuario'] ?? '')));
    $temLogin = $email !== '';
    $temSenha = trim((string) ($mot['senha'] ?? '')) !== '';
    $temLink = (bool) preg_match('/^[a-f0-9]{32}$/', strtolower((string) ($mot['acesso'] ?? '')));
    if ($temLogin && $temSenha && $temLink) {
        return 'Portal OK';
    }
    return $temSenha ? 'Senha OK' : 'Pendente';
}

function slice_page(array $rows, int $per = 10): array
{
    $total = count($rows);
    $pages = max(1, (int) ceil($total / $per));
    $page = max(1, (int) ($_GET['pag'] ?? 1));
    if ($page > $pages) {
        $page = $pages;
    }
    $offset = ($page - 1) * $per;
    return [
        'rows' => array_slice($rows, $offset, $per),
        'page' => $page,
        'pages' => $pages,
        'total' => $total,
        'from' => $total === 0 ? 0 : $offset + 1,
        'to' => min($total, $offset + $per),
    ];
}

function pager(string $page, array $pg, array $query = []): string
{
    $query['p'] = $page;
    $mk = static function (int $n) use ($query): string {
        $query['pag'] = $n;
        return 'index.php?' . http_build_query($query);
    };
    $prev = $pg['page'] > 1 ? '<a class="btn btn-sm" href="' . e($mk($pg['page'] - 1)) . '">Anterior</a>' : '<span class="btn btn-sm" aria-disabled="true">Anterior</span>';
    $next = $pg['page'] < $pg['pages'] ? '<a class="btn btn-sm" href="' . e($mk($pg['page'] + 1)) . '">Próxima</a>' : '<span class="btn btn-sm" aria-disabled="true">Próxima</span>';
    return '<div class="pager"><span>Mostrando ' . (int) $pg['from'] . ' a ' . (int) $pg['to'] . ' de ' . (int) $pg['total'] . ' · Página ' . (int) $pg['page'] . ' de ' . (int) $pg['pages'] . '</span><span class="pager-nav">' . $prev . $next . '</span></div>';
}

/** Meses, do mais novo ao mais antigo, em que o motorista tem reserva ativa. */
function meses_do_motorista(int $mot): array
{
    if ($mot <= 0 || !function_exists('store_remoto') || !store_remoto()) {
        return [];
    }
    try {
        $lista = store_rpc('fln_meses_motorista', ['p_base' => store_base(), 'p_mot' => $mot], 15);
    } catch (BancoIndisponivel) {
        return [];
    }
    if (!is_array($lista)) {
        return [];
    }
    $meses = [];
    foreach ($lista as $mes) {
        if (is_string($mes) && preg_match('/^\d{4}-\d{2}$/', $mes) === 1) {
            $meses[] = $mes;
        }
    }
    return $meses;
}

function fim_do_mes(string $data): string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', substr($data, 0, 10));
    if (!$dt) {
        return $data;
    }
    return $dt->modify('last day of this month')->format('Y-m-d');
}

function repasse_esta_pago(array $db, int $tripId): bool
{
    $i = find_lanc($db, $tripId, 'repasse');
    return $i !== null && (string) ($db['lancamentos'][$i]['status'] ?? '') === 'pago';
}

function resumo_prolabore(array $db, string $de, string $ate): array
{
    $por = [];
    foreach ($db['transfers'] as $t) {
        if ((string) ($t['status'] ?? '') === 'cancelada') {
            continue;
        }
        $data = (string) ($t['data'] ?? '');
        if ($de !== '' && $data < $de) {
            continue;
        }
        if ($ate !== '' && $data > $ate) {
            continue;
        }
        $mid = (int) ($t['motorista_id'] ?? 0);
        if (!isset($por[$mid])) {
            $por[$mid] = [
                'id' => $mid,
                'nome' => $mid > 0 ? nome_motorista($db, $mid) : 'Sem motorista',
                'viagens' => 0,
                'concluidas' => 0,
                'valor' => 0.0,
                'vista' => 0.0,
                'boleto' => 0.0,
                'recebido' => 0.0,
                'prolabore' => 0.0,
                'prolabore_pago' => 0.0,
                'prolabore_aberto' => 0.0,
                'itens' => [],
            ];
        }
        $valor = (float) ($t['valor'] ?? 0);
        $por[$mid]['viagens']++;
        $por[$mid]['valor'] += $valor;
        $caixa = 'vista';
        if (!empty($t['pago'])) {
            $por[$mid]['recebido'] += $valor;
            $caixa = 'recebido';
        } elseif (!empty($t['faturado'])) {
            $por[$mid]['boleto'] += $valor;
            $caixa = 'boleto';
        } else {
            $por[$mid]['vista'] += $valor;
        }
        $repasse = (float) ($t['repasse'] ?? 0);
        $repassePago = false;
        if ((string) ($t['status'] ?? '') === 'concluida') {
            $por[$mid]['concluidas']++;
        }
        if ($repasse > 0) {
            $por[$mid]['prolabore'] += $repasse;
            $repassePago = repasse_esta_pago($db, (int) $t['id']);
            if ($repassePago) {
                $por[$mid]['prolabore_pago'] += $repasse;
            } else {
                $por[$mid]['prolabore_aberto'] += $repasse;
            }
        }
        $por[$mid]['itens'][] = [
            'id' => (int) ($t['id'] ?? 0),
            'data' => $data,
            'cliente' => (string) ($t['cliente'] ?? ''),
            'status' => (string) ($t['status'] ?? ''),
            'valor' => $valor,
            'caixa' => $caixa,
            'repasse' => $repasse,
            'repasse_pago' => $repassePago,
        ];
    }
    foreach ($por as &$grupo) {
        usort($grupo['itens'], static function (array $a, array $b): int {
            return strcmp((string) $b['data'], (string) $a['data']) ?: ((int) $b['id'] <=> (int) $a['id']);
        });
    }
    unset($grupo);
    uasort($por, static fn(array $a, array $b): int => $b['prolabore'] <=> $a['prolabore']);
    return array_values($por);
}

function nome_motorista(array $db, mixed $id): string
{
    foreach ($db['motoristas'] as $mot) {
        if ((int) $mot['id'] === (int) $id) {
            return (string) $mot['nome'];
        }
    }
    return '—';
}

function find_lanc(array $db, int $tripId, string $papel): ?int
{
    foreach ($db['lancamentos'] as $i => $row) {
        if ((int) ($row['transfer_id'] ?? 0) === $tripId && (string) ($row['papel'] ?? '') === $papel) {
            return (int) $i;
        }
    }
    return null;
}

/** Próximo número livre, acima das reservas, do lixo e dos lançamentos já existentes. */
function proximo_id(array &$db, string $chave, callable $maior): int
{
    $seq = (int) ($db['seq'][$chave] ?? 1);
    $livre = $maior($db);
    if ($livre < 1) {
        $livre = 1;
    }
    // Lista completa: o próximo é o maior número que existe + 1.
    // Uma sequência antiga, de cadastro já apagado, não pode pular esse número.
    $id = empty($GLOBALS['fln_menu']) ? $livre : max($seq, $livre);
    $db['seq'][$chave] = $id + 1;
    return $id;
}

function proximo_id_transfer(array &$db): int
{
    return proximo_id($db, 'transfer', static function (array $db): int {
        $max = 0;
        foreach ($db['transfers'] as $t) {
            $max = max($max, (int) ($t['id'] ?? 0));
        }
        foreach ($db['lixo_reservas'] ?? [] as $item) {
            $max = max($max, (int) ($item['id'] ?? 0));
            if (is_array($item['transfer'] ?? null)) {
                $max = max($max, (int) ($item['transfer']['id'] ?? 0));
            }
        }
        foreach ($db['lancamentos'] as $l) {
            $max = max($max, (int) ($l['transfer_id'] ?? 0));
        }
        return $max + 1;
    });
}

function proximo_id_lancamento(array &$db): int
{
    return proximo_id($db, 'lancamento', static function (array $db): int {
        $max = 0;
        foreach ($db['lancamentos'] as $l) {
            $max = max($max, (int) ($l['id'] ?? 0));
        }
        return $max + 1;
    });
}

function sync_trip_finance(array &$db, int $tripId): void
{
    $ti = index_of($db['transfers'], $tripId);
    if ($ti === null) {
        return;
    }
    $t = $db['transfers'][$ti];
    $recI = find_lanc($db, $tripId, 'receita');
    if ((string) $t['status'] === 'cancelada') {
        if ($recI !== null && ($db['lancamentos'][$recI]['status'] ?? '') !== 'pago') {
            $db['lancamentos'][$recI]['status'] = 'cancelado';
        }
        $repI = find_lanc($db, $tripId, 'repasse');
        if ($repI !== null && ($db['lancamentos'][$repI]['status'] ?? '') !== 'pago') {
            $db['lancamentos'][$repI]['status'] = 'cancelado';
        }
        return;
    }
    $receita = [
        'tipo' => 'entrada',
        'descricao' => 'Reserva transfer #' . $t['id'],
        'categoria' => 'reserva_transfer',
        'valor' => (float) $t['valor'],
        'data' => (string) $t['data'],
        'status' => !empty($t['pago']) ? 'pago' : 'pendente',
        'linha' => 'Principal',
        'origem' => 'transfer',
        'meio' => (string) ($t['meio'] ?? ''),
        'baixa' => !empty($t['pago']) ? (string) ($t['pago_em'] ?: $t['data']) : '',
        'vencimento' => !empty($t['faturado']) ? fim_do_mes((string) $t['data']) : (string) $t['data'],
        'transfer_id' => (int) $t['id'],
        'papel' => 'receita',
        'cliente' => (string) $t['cliente'],
        'motorista_id' => (int) ($t['motorista_id'] ?? 0),
        'faturado' => !empty($t['faturado']),
    ];
    if ($recI === null) {
        $receita['id'] = proximo_id_lancamento($db);
        $db['lancamentos'][] = $receita;
    } else {
        $receita['id'] = $db['lancamentos'][$recI]['id'];
        if (($db['lancamentos'][$recI]['status'] ?? '') === 'pago' && empty($t['pago'])) {
            $receita['status'] = 'pago';
            $receita['baixa'] = (string) ($db['lancamentos'][$recI]['baixa'] ?? '');
            $receita['meio'] = (string) ($db['lancamentos'][$recI]['meio'] ?? '');
        }
        $db['lancamentos'][$recI] = $receita;
    }
    $repI = find_lanc($db, $tripId, 'repasse');
    $quer = in_array((string) $t['status'], ['concluida', 'noshow'], true) && (float) ($t['repasse'] ?? 0) > 0;
    if ($quer) {
        $repasse = [
            'tipo' => 'saida',
            'descricao' => 'Repasse motorista · Reserva #' . $t['id'],
            'categoria' => 'repasse_motorista',
            'valor' => (float) $t['repasse'],
            'data' => (string) $t['data'],
            'vencimento' => (string) $t['data'],
            'status' => 'pendente',
            'linha' => 'Principal',
            'origem' => 'repasse',
            'meio' => '',
            'baixa' => '',
            'transfer_id' => (int) $t['id'],
            'papel' => 'repasse',
            'cliente' => nome_motorista($db, $t['motorista_id'] ?? 0),
            'motorista_id' => (int) ($t['motorista_id'] ?? 0),
        ];
        if ($repI === null) {
            $repasse['id'] = proximo_id_lancamento($db);
            $db['lancamentos'][] = $repasse;
        } else {
            $repasse['id'] = $db['lancamentos'][$repI]['id'];
            if (($db['lancamentos'][$repI]['status'] ?? '') === 'pago') {
                $repasse['status'] = 'pago';
                $repasse['baixa'] = (string) ($db['lancamentos'][$repI]['baixa'] ?? $t['data']);
                $repasse['meio'] = (string) ($db['lancamentos'][$repI]['meio'] ?? '');
            }
            $db['lancamentos'][$repI] = $repasse;
        }
    } elseif ($repI !== null && ($db['lancamentos'][$repI]['status'] ?? '') !== 'pago') {
        $db['lancamentos'][$repI]['status'] = 'cancelado';
    }
}

function blank_trip(int $id): array
{
    static $hoje = null;
    if ($hoje === null) {
        $hoje = today()->format('Y-m-d');
    }
    return [
        'id' => $id,
        'cliente_id' => null,
        'cliente' => '',
        'telefone' => '',
        'email' => '',
        'tipo' => 'ida',
        'categoria' => '',
        'origem' => '',
        'destino' => '',
        'data' => '',
        'hora' => '',
        'data_volta' => '',
        'hora_volta' => '',
        'valor' => 0.0,
        'repasse' => 0.0,
        'status' => 'pendente',
        'canal' => 'transfer',
        'pax' => 1,
        'motorista_id' => null,
        'veiculo_id' => null,
        'pago' => false,
        'pago_em' => null,
        'meio' => '',
        'faturado' => false,
        'fatura' => null,
        'faturado_em' => null,
        'contrato' => null,
        'contrato_em' => null,
        'no_funil' => true,
        'obs' => '',
        'obs_interna' => '',
        'mensagem' => '',
        'mensagem_volta' => '',
        'itinerario' => '',
        'criado_em' => $hoje,
        'linha' => 'Principal',
        'documento' => '',
        'cupom' => '',
        'quem' => 'motorista',
        'motorista_volta_id' => null,
        'extras' => [],
        'repasses' => [],
        'pagamentos' => [],
        'esconder_valores' => false,
        'trajetos' => [],
        'qtd_horas' => '',
        'conjunto' => '',
    ];
}

function categorias_veiculo(): array
{
    return [
        'VAN' => 'VAN (VAN)',
        'MIC.VAN' => 'MICRO-ÔNIBUS (MIC.VAN)',
        '07LUG.' => 'VEÍCULOS 07 LUGARES (07LUG.)',
        'MINIVAN' => 'MINI VAN (MINIVAN)',
        'SED' => 'SEDAN (SED)',
        'HAT' => 'HATCH (HAT)',
        'ONIBUS' => 'ÔNIBUS (ONIBUS)',
    ];
}

function meios_pagamento(): array
{
    return [
        'sinal' => 'Sinal',
        'pix' => 'PIX',
        'credito' => 'Cartão de Crédito',
        'debito' => 'Cartão de Débito',
        'dinheiro' => 'Dinheiro',
        'transferencia' => 'Transferência Bancária',
        'boleto' => 'Boleto',
        'cortesia' => 'Cortesia',
        'permuta' => 'Permuta',
        'faturado_empresa' => 'Faturado Empresa',
        'outros' => 'Outros',
    ];
}

function chave_meio_pagamento(string $meio): string
{
    $meio = strtolower(trim($meio));
    return match ($meio) {
        'ted' => 'transferencia',
        'faturado' => 'faturado_empresa',
        default => $meio,
    };
}

/** A lista não traz o mapa de pagamentos. Sem isto a edição abre em branco e o salvamento apaga o PIX. */
function pagamentos_da_reserva(array $trip): array
{
    $meios = meios_pagamento();
    $limpo = [];
    $bruto = $trip['pagamentos'] ?? null;
    if (is_array($bruto)) {
        foreach ($bruto as $chave => $parte) {
            $nome = chave_meio_pagamento((string) $chave);
            if (!isset($meios[$nome])) {
                continue;
            }
            $limpo[$nome] = round((float) $parte, 2);
        }
    }
    if ($limpo !== []) {
        return $limpo;
    }
    $valor = round(max(0, (float) ($trip['valor'] ?? 0)), 2);
    $meio = chave_meio_pagamento((string) ($trip['meio'] ?? ''));
    if ($meio === '' && !empty($trip['faturado']) && $valor > 0) {
        $meio = 'faturado_empresa';
    }
    if ($meio === '' || $meio === 'misto' || !isset($meios[$meio]) || $valor <= 0) {
        return [];
    }
    return [$meio => $valor];
}

function rotulo_forma_pgto(array $trip): string
{
    $meio = strtolower(trim((string) ($trip['meio'] ?? '')));
    $curtos = [
        'pix' => 'PIX',
        'ted' => 'TED',
        'transferencia' => 'TED',
        'credito' => 'CRÉD.',
        'debito' => 'DÉB.',
        'dinheiro' => 'DIN.',
        'boleto' => 'BOL.',
        'sinal' => 'SINAL',
        'cortesia' => 'CORT.',
        'permuta' => 'PERM.',
        'outros' => 'OUTROS',
        'misto' => 'MISTO',
        'faturado' => 'FAT.',
        'faturado_empresa' => 'FAT.',
    ];
    if (isset($curtos[$meio]) && $meio !== 'faturado' && $meio !== 'faturado_empresa') {
        return $curtos[$meio];
    }
    if (!empty($trip['faturado']) || $meio === 'faturado' || $meio === 'faturado_empresa') {
        return 'FAT.';
    }
    return $curtos[$meio] ?? ($meio !== '' ? mb_strtoupper($meio) : '');
}

function perna_do_motorista(array $trip, string $kind, int $motoristaId): bool
{
    return $motoristaId > 0 && in_array($motoristaId, motoristas_do_trecho($trip, $kind), true);
}

function viagem_do_motorista(array $trip, int $motoristaId): bool
{
    if ($motoristaId <= 0) {
        return false;
    }
    if ((string) ($trip['quem'] ?? 'motorista') === 'parceiro') {
        return false;
    }
    foreach (agenda_legs($trip) as $leg) {
        if (perna_do_motorista($trip, (string) $leg['kind'], $motoristaId)) {
            return true;
        }
    }
    // Fallback para registro sem pernas resolvidas.
    return perna_do_motorista($trip, 'ida', $motoristaId) || perna_do_motorista($trip, 'volta', $motoristaId);
}

function ids_equipe(string $chave): array
{
    $lista = $_POST['equipe'][$chave] ?? null;
    if (!is_array($lista)) {
        return [];
    }
    $ids = [];
    foreach ($lista as $id) {
        $n = (int) $id;
        if ($n > 0 && !in_array($n, $ids, true)) {
            $ids[] = $n;
        }
    }
    return $ids;
}

function aplicar_equipe(array &$db, array &$item, array $ids): void
{
    $validos = [];
    foreach ($ids as $id) {
        $id = (int) $id;
        if ($id > 0 && index_of($db['motoristas'], $id) !== null && !in_array($id, $validos, true)) {
            $validos[] = $id;
        }
    }
    $item['motorista_id'] = $validos[0] ?? null;
    $item['motorista_volta_id'] = null;
    $item['extras'] = array_values(array_slice($validos, 1));
}

function texto_dinheiro(string $s): float
{
    $s = str_replace(['R$', ' '], '', trim($s));
    if (str_contains($s, ',') && str_contains($s, '.')) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } else {
        $s = str_replace(',', '.', $s);
    }
    return round(max(0, (float) $s), 2);
}

/** null = o formulário antigo não enviou a divisão. array = valor de cada motorista daquele trecho. */
function repasses_post_chave(string $chave): ?array
{
    if (!isset($_POST['repasse_equipe']) || !is_array($_POST['repasse_equipe'])) {
        return null;
    }
    $bruto = $_POST['repasse_equipe'][$chave] ?? [];
    if (!is_array($bruto)) {
        return [];
    }
    $out = [];
    foreach ($bruto as $id => $valor) {
        $id = (int) $id;
        if ($id <= 0) {
            continue;
        }
        $out[$id] = texto_dinheiro((string) $valor);
    }
    return $out;
}

/**
 * Repasse de cada motorista desta reserva.
 * Sem o mapa salvo, o total fica só com o motorista principal — nunca é copiado para os extras.
 *
 * @return array<int, float>
 */
function repasses_da_reserva(array $trip): array
{
    $mapa = [];
    $bruto = $trip['repasses'] ?? null;
    if (is_array($bruto)) {
        foreach ($bruto as $id => $valor) {
            $id = (int) $id;
            if ($id <= 0) {
                continue;
            }
            $mapa[$id] = round(max(0, (float) $valor), 2);
        }
    }
    if ($mapa !== []) {
        return $mapa;
    }
    $principal = (int) ($trip['motorista_id'] ?? 0);
    $total = round(max(0, (float) ($trip['repasse'] ?? 0)), 2);
    if ($principal > 0 && $total > 0) {
        $mapa[$principal] = $total;
    }
    return $mapa;
}

function repasse_do_motorista(array $trip, int $motoristaId, string $perna = ''): float
{
    if ($motoristaId <= 0) {
        return 0.0;
    }
    $bruto = $trip['repasses'] ?? null;
    if (is_array($bruto) && $bruto !== []) {
        foreach ($bruto as $id => $valor) {
            if ((int) $id === $motoristaId) {
                return round(max(0, (float) $valor), 2);
            }
        }
        return 0.0;
    }
    if ($perna !== '' && !perna_do_motorista($trip, $perna, $motoristaId)) {
        return 0.0;
    }
    $principal = (int) ($trip['motorista_id'] ?? 0);
    if ($perna === 'volta' && (string) ($trip['tipo'] ?? '') === 'ida_volta' && (int) ($trip['motorista_volta_id'] ?? 0) > 0) {
        $principal = (int) $trip['motorista_volta_id'];
    }
    if ($motoristaId !== $principal) {
        return 0.0;
    }
    return round(max(0, (float) ($trip['repasse'] ?? 0)), 2);
}

/** Grava o valor de cada motorista do trecho. O campo repasse continua sendo a soma, para o financeiro. */
function gravar_repasses_item(array &$item, ?array $mapa, float $totalLegado): void
{
    $ids = [];
    $principal = (int) ($item['motorista_id'] ?? 0);
    if ($principal > 0) {
        $ids[] = $principal;
    }
    foreach ($item['extras'] ?? [] as $extra) {
        $eid = is_array($extra) ? (int) ($extra['id'] ?? $extra['motorista_id'] ?? 0) : (int) $extra;
        if ($eid > 0 && !in_array($eid, $ids, true)) {
            $ids[] = $eid;
        }
    }
    $limpo = [];
    if ($mapa === null) {
        if ($principal > 0) {
            $limpo[(string) $principal] = round(max(0, $totalLegado), 2);
        }
        $item['repasses'] = $limpo;
        $item['repasse'] = round(max(0, $totalLegado), 2);
        return;
    }
    foreach ($ids as $id) {
        $valor = $mapa[$id] ?? $mapa[(string) $id] ?? 0;
        $limpo[(string) $id] = round(max(0, (float) $valor), 2);
    }
    $item['repasses'] = $limpo;
    $item['repasse'] = round((float) array_sum($limpo), 2);
}

function montar_reservas(array &$db, ?array $current): array
{
    $nome = clip(post('cliente'), 80);
    $email = clip(post('email'), 80);
    $telefone = clip(post('telefone'), 30);
    $documento = clip(post('documento'), 20);
    if ($nome === '' || $email === '' || $telefone === '' || $documento === '') {
        return ['Preencha nome, CPF/CNPJ, e-mail e telefone do cliente.', []];
    }
    $cid = (int) post('cliente_id');
    $escolheu = post('origem_cliente') !== 'novo' && $cid > 0 && index_of($db['clientes'], $cid) !== null;
    if ($escolheu) {
        $clienteId = $cid;
    } else {
        $clienteId = null;
        foreach ($db['clientes'] as $c) {
            if ($documento !== '' && (string) ($c['documento'] ?? '') === $documento) {
                $clienteId = (int) $c['id'];
                break;
            }
        }
        if ($clienteId === null && post('origem_cliente') !== 'novo') {
            foreach ($db['clientes'] as $c) {
                if (mb_strtolower((string) $c['nome']) === mb_strtolower($nome)) {
                    $clienteId = (int) $c['id'];
                    break;
                }
            }
        }
        if ($clienteId === null) {
            $clienteId = $db['seq']['cliente']++;
            $db['clientes'][] = [
                'id' => $clienteId,
                'nome' => $nome,
                'tipo' => strlen(preg_replace('/\D+/', '', $documento) ?? '') > 11 ? 'PJ' : 'PF',
                'email' => $email,
                'telefone' => $telefone,
                'documento' => $documento,
                'cidade' => '',
                'uf' => '',
                'empresa' => '',
                'endereco' => '',
            ];
        }
    }
    $tipo = one_of(post('tipo_viagem'), ['ida', 'ida_volta', 'trajetos', 'hora'], 'ida');
    $categoria = one_of(post('categoria'), array_merge(array_keys(categorias_veiculo()), ['']), '');
    $pagamentos = [];
    $soma = 0.0;
    $guardaValor = function_exists('funcionario_sem_financeiro') && funcionario_sem_financeiro();
    if ($guardaValor) {
        $pagamentos = is_array($current) ? pagamentos_da_reserva($current) : [];
        $valor = is_array($current) ? (float) ($current['valor'] ?? 0) : 0.0;
    } elseif (post('pagamentos_informados') !== '1' && is_array($current)) {
        $pagamentos = pagamentos_da_reserva($current);
        $valor = (float) ($current['valor'] ?? 0);
    } else {
        foreach (meios_pagamento() as $chave => $rotulo) {
            if (post('pag_' . $chave) === '1') {
                $parte = max(0, post_money('pag_valor_' . $chave));
                $pagamentos[$chave] = $parte;
                $soma += $parte;
            }
        }
        $manual = max(0, post_money('valor_manual'));
        if (count($pagamentos) === 1 && $soma <= 0 && $manual > 0) {
            $pagamentos[array_key_first($pagamentos)] = $manual;
            $soma = $manual;
        }
        $valor = $manual > 0 ? $manual : $soma;
        if (is_array($current)) {
            $guardados = pagamentos_da_reserva($current);
            if ($pagamentos === [] && $guardados !== []) {
                $pagamentos = $guardados;
            }
            if ($valor <= 0 && (float) ($current['valor'] ?? 0) > 0) {
                $valor = (float) ($current['valor'] ?? 0);
            }
        }
        if ($valor <= 0 && $pagamentos === [] && !is_array($current)) {
            return ['Informe o valor total ou o valor de cada meio de pagamento.', []];
        }
    }
    $quem = one_of(post('quem'), ['motorista', 'parceiro'], 'motorista');
    $mid = (int) post('motorista_id');
    $motorista = ($quem === 'motorista' && $mid > 0 && index_of($db['motoristas'], $mid) !== null) ? $mid : null;
    $mvolta = (int) post('motorista_volta_id');
    $motoristaVolta = ($mvolta > 0 && index_of($db['motoristas'], $mvolta) !== null) ? $mvolta : $motorista;
    $extras = [];
    foreach ((array) ($_POST['extras'] ?? []) as $extra) {
        $eid = (int) $extra;
        if ($eid > 0 && $eid !== (int) $motorista && index_of($db['motoristas'], $eid) !== null) {
            $extras[] = $eid;
        }
    }
    $status = one_of(post('status'), array_keys(status_reserva_lista()), (string) ($current['status'] ?? 'pendente'));
    if (is_array($current) && (string) ($current['status'] ?? '') === 'cancelada' && $status !== 'cancelada' && post('status_visto') !== 'cancelada') {
        $status = 'cancelada';
    }
    $repasse = $guardaValor && is_array($current) ? (float) ($current['repasse'] ?? 0) : max(0, post_money('repasse'));
    $faturado = $guardaValor && is_array($current) ? !empty($current['faturado']) : post('faturado') === 'sim';
    $pax = max(1, min(40, (int) post('pax') ?: 1));
    $base = $current ?? blank_trip(0);
    $base['cliente_id'] = $clienteId;
    $base['cliente'] = $nome;
    $base['email'] = $email;
    $base['telefone'] = $telefone;
    $base['documento'] = $documento;
    $base['categoria'] = $categoria;
    $base['quem'] = $quem;
    $base['motorista_id'] = $motorista;
    $base['motorista_volta_id'] = null;
    $base['extras'] = $extras;
    $base['pagamentos'] = $pagamentos;
    $base['valor'] = $valor;
    $base['repasse'] = $repasse;
    $base['status'] = $status;
    $base['pax'] = $pax;
    $obsPublica = clip(post('obs'), 8000);
    $obsInterna = $tipo === 'hora' ? clip(post('obs_interna_hora'), 8000) : clip(post('obs_interna'), 8000);
    $preservaObs = is_array($current) && post('obs_ok') !== '1';
    $preservaInterna = is_array($current) && post('obs_interna_ok') !== '1';
    $fixarObs = static function (array &$item) use ($preservaObs, $preservaInterna, $obsPublica, $obsInterna): void {
        if ($preservaObs) {
            unset($item['obs']);
        } else {
            $item['obs'] = $obsPublica;
        }
        if ($preservaInterna) {
            unset($item['obs_interna']);
        } else {
            $item['obs_interna'] = $obsInterna;
        }
        if ($preservaObs && $preservaInterna) {
            unset($item['obs_tocada']);
        } else {
            $item['obs_tocada'] = true;
        }
    };
    $base['cupom'] = clip(post('cupom'), 40);
    $fixarObs($base);
    $base['esconder_valores'] = $guardaValor && is_array($current) ? !empty($current['esconder_valores']) : post('esconder') === '1';
    $usaEquipe = post('equipe_modo') === '1';
    if ($usaEquipe) {
        $base['motorista_id'] = null;
        $base['motorista_volta_id'] = null;
        $base['extras'] = [];
    }
    $base['faturado'] = $faturado;
    $base['faturado_em'] = $faturado ? (string) ($base['faturado_em'] ?: today()->format('Y-m-d')) : null;
    $base['meio'] = $pagamentos === [] ? '' : (count($pagamentos) === 1 ? (string) array_key_first($pagamentos) : 'misto');
    $preservaRepasse = $guardaValor && is_array($current);
    $selarRepasse = static function (array &$item, string $chave, ?array $mapaPronto = null, ?float $totalLegado = null) use ($preservaRepasse, $repasse, $usaEquipe): void {
        if ($preservaRepasse) {
            return;
        }
        if ((string) ($item['quem'] ?? '') === 'parceiro') {
            $item['repasses'] = [];
            return;
        }
        $mapa = $mapaPronto;
        if ($mapa === null && $usaEquipe) {
            $mapa = repasses_post_chave($chave);
        }
        gravar_repasses_item($item, $mapa, $totalLegado ?? $repasse);
    };
    $embarque = clip(post('embarque'), 180);
    $desembarque = clip(post('desembarque'), 180);
    $data = post_date('data');
    $hora = post_time('hora');
    if ($tipo === 'hora') {
        $inicio = clip(post('inicio'), 180);
        $fim = clip(post('encerramento'), 180);
        $dataHora = post_date('data_hora') ?: $data;
        $horaHora = post_time('hora_servico') ?: $hora;
        if ($inicio === '' || $dataHora === '') {
            return ['Informe o endereço de início e a data da hora.', []];
        }
        $paxHora = (int) post('pax_hora');
        $base['tipo'] = 'hora';
        $base['conjunto'] = '';
        $base['origem'] = $inicio;
        $base['destino'] = $fim !== '' ? $fim : $inicio;
        $base['data'] = $dataHora;
        $base['hora'] = $horaHora !== '' ? $horaHora : '00:00';
        $base['pax'] = $paxHora > 0 ? max(1, min(40, $paxHora)) : $base['pax'];
        $base['cupom'] = clip(post('cupom_hora'), 40) ?: $base['cupom'];
        $base['qtd_horas'] = clip(post('qtd_horas'), 10);
        $base['trajetos'] = [];
        $base['mensagem'] = clip(post('mensagem_hora'), 8000);
        $base['mensagem_volta'] = '';
        $base['itinerario'] = clip(post('itinerario'), 8000);
        if ($usaEquipe) {
            aplicar_equipe($db, $base, ids_equipe('hora'));
        }
        $selarRepasse($base, 'hora');
        return [null, [$base]];
    }
    if ($tipo === 'trajetos') {
        $base['mensagem'] = '';
        $base['mensagem_volta'] = '';
        $base['itinerario'] = '';
        $trechos = [];
        foreach ((array) ($_POST['trajetos'] ?? []) as $idx => $bruto) {
            if (!is_array($bruto)) {
                continue;
            }
            $de = clip((string) ($bruto['embarque'] ?? ''), 180);
            $para = clip((string) ($bruto['desembarque'] ?? ''), 180);
            $dia = (string) ($bruto['data'] ?? '');
            $diaOk = DateTimeImmutable::createFromFormat('!Y-m-d', $dia);
            if ($de === '' && $para === '' && $dia === '') {
                continue;
            }
            if ($de === '' || $para === '' || !$diaOk || $diaOk->format('Y-m-d') !== $dia) {
                return ['Cada trajeto precisa de embarque, desembarque e data.', []];
            }
            $horaTrecho = (string) ($bruto['hora'] ?? '');
            $trechos[] = [
                'embarque' => $de,
                'desembarque' => $para,
                'data' => $dia,
                'hora' => preg_match('/^\d{2}:\d{2}$/', $horaTrecho) ? $horaTrecho : '00:00',
                'pax' => max(1, min(40, (int) ($bruto['pax'] ?? 1))),
                'motoristas' => $usaEquipe ? ids_equipe('t' . (string) $idx) : null,
                'repasses_mapa' => repasses_post_chave('t' . (string) $idx),
            ];
        }
        if ($trechos === []) {
            return ['Cada destino precisa de embarque, desembarque e data.', []];
        }
        if ($current === null && count($trechos) < 2) {
            return ['Inclua pelo menos dois destinos.', []];
        }
        $montarTrecho = static function (array $base, array $trecho, int $ordem, float $valorParte, float $repasseParte) use ($db, $usaEquipe, $selarRepasse): array {
            $item = $base;
            $item['tipo'] = 'ida';
            $item['conjunto'] = 'trajetos';
            $item['ordem'] = $ordem;
            $item['origem'] = $trecho['embarque'];
            $item['destino'] = $trecho['desembarque'];
            $item['data'] = $trecho['data'];
            $item['hora'] = $trecho['hora'];
            $item['pax'] = $trecho['pax'];
            $item['trajetos'] = [];
            $item['qtd_horas'] = '';
            $item['valor'] = $valorParte;
            $item['repasse'] = $repasseParte;
            if ($usaEquipe) {
                aplicar_equipe($db, $item, is_array($trecho['motoristas'] ?? null) ? $trecho['motoristas'] : ids_equipe('t0'));
            }
            $mapa = $trecho['repasses_mapa'] ?? null;
            if (is_array($mapa)) {
                $selarRepasse($item, 't0', $mapa, 0.0);
            } else {
                $selarRepasse($item, 't0', null, $repasseParte);
            }
            return $item;
        };
        if ($current !== null && (string) ($current['tipo'] ?? '') === 'trajetos') {
            $base['tipo'] = 'trajetos';
            $base['conjunto'] = '';
            $base['ordem'] = 1;
            $mapaLegado = $trechos[0]['repasses_mapa'] ?? repasses_post_chave('t0');
            $idsLegado = is_array($trechos[0]['motoristas'] ?? null) ? $trechos[0]['motoristas'] : ids_equipe('t0');
            foreach ($trechos as &$trechoLimpo) {
                unset($trechoLimpo['repasses_mapa'], $trechoLimpo['motoristas']);
            }
            unset($trechoLimpo);
            $base['trajetos'] = $trechos;
            $base['origem'] = $trechos[0]['embarque'];
            $base['destino'] = $trechos[0]['desembarque'];
            $base['data'] = $trechos[0]['data'];
            $base['hora'] = $trechos[0]['hora'];
            $base['pax'] = $trechos[0]['pax'];
            $base['qtd_horas'] = '';
            if ($usaEquipe) {
                aplicar_equipe($db, $base, $idsLegado);
            }
            if (is_array($mapaLegado)) {
                $selarRepasse($base, 't0', $mapaLegado, 0.0);
            } else {
                $selarRepasse($base, 't0');
            }
            return [null, [$base]];
        }
        if ($current !== null) {
            return [null, [$montarTrecho($base, $trechos[0], max(1, (int) ($current['ordem'] ?? 1)), $valor, $repasse)]];
        }
        $n = count($trechos);
        $restoValor = $valor;
        $temMapaTrecho = false;
        foreach ($trechos as $trechoMapa) {
            if (is_array($trechoMapa['repasses_mapa'] ?? null)) {
                $temMapaTrecho = true;
                break;
            }
        }
        $restoRepasse = $repasse;
        $saida = [];
        foreach ($trechos as $i => $trecho) {
            $ultimo = $i === $n - 1;
            $parteValor = $ultimo ? round($restoValor, 2) : round($valor / $n, 2);
            $parteRepasse = $temMapaTrecho ? 0.0 : ($ultimo ? round($restoRepasse, 2) : round($repasse / $n, 2));
            $restoValor = round($restoValor - $parteValor, 2);
            if (!$temMapaTrecho) {
                $restoRepasse = round($restoRepasse - $parteRepasse, 2);
            }
            $saida[] = $montarTrecho($base, $trecho, $i + 1, $parteValor, $parteRepasse);
        }
        return [null, $saida];
    }
    if ($embarque === '' || $desembarque === '' || $data === '') {
        return ['Preencha embarque, desembarque e data da ida.', []];
    }
    $base['origem'] = $embarque;
    $base['destino'] = $desembarque;
    $base['data'] = $data;
    $base['hora'] = $hora !== '' ? $hora : '00:00';
    $base['trajetos'] = [];
    $base['qtd_horas'] = '';
    $jaDupla = $current !== null && (string) ($current['conjunto'] ?? '') === 'ida_volta';
    $voltaUnica = $current !== null
        && (string) ($current['tipo'] ?? '') === 'ida_volta'
        && (string) ($current['conjunto'] ?? '') !== 'ida_volta';
    if ($voltaUnica && $tipo === 'ida_volta') {
        $base['tipo'] = 'ida_volta';
        $base['conjunto'] = '';
        $base['origem'] = $embarque;
        $base['destino'] = $desembarque;
        $base['data'] = $data;
        $base['hora'] = $hora !== '' ? $hora : '00:00';
        $voltaDe = clip(post('volta_embarque'), 180);
        $voltaPara = clip(post('volta_desembarque'), 180);
        $base['volta_origem'] = $voltaDe !== '' ? $voltaDe : (string) ($current['volta_origem'] ?? '');
        $base['volta_destino'] = $voltaPara !== '' ? $voltaPara : (string) ($current['volta_destino'] ?? '');
        $base['data_volta'] = post_date('data_volta') ?: (string) ($current['data_volta'] ?? $data);
        $base['hora_volta'] = post_time('hora_volta') ?: (string) ($current['hora_volta'] ?? $base['hora']);
        $base['trajetos'] = [];
        $base['qtd_horas'] = '';
        $base['mensagem'] = clip(post('mensagem'), 8000);
        $base['mensagem_volta'] = clip(post('mensagem_volta'), 8000);
        $base['itinerario'] = '';
        if ($usaEquipe) {
            aplicar_equipe($db, $base, ids_equipe('ida'));
        }
        $selarRepasse($base, 'ida');
        return [null, [$base]];
    }
    if ($tipo !== 'ida_volta' || $jaDupla) {
        $base['tipo'] = $current !== null && (string) ($current['tipo'] ?? '') === 'volta' ? 'volta' : 'ida';
        $base['conjunto'] = $tipo === 'ida_volta' ? 'ida_volta' : '';
        $base['mensagem'] = clip(post('mensagem'), 8000);
        $base['mensagem_volta'] = '';
        $base['itinerario'] = '';
        if (trim((string) ($base['obs'] ?? '')) !== '') {
            unset($base['obs_de']);
        }
        $chave = 'ida';
        if ($current !== null && (string) ($current['tipo'] ?? '') === 'volta') {
            $chave = 'volta';
        } elseif ($current !== null && (string) ($current['conjunto'] ?? '') === 'trajetos') {
            $chave = 't0';
        }
        if ($usaEquipe) {
            aplicar_equipe($db, $base, ids_equipe($chave));
        }
        $selarRepasse($base, $chave);
        return [null, [$base]];
    }
    $voltaDe = clip(post('volta_embarque'), 180) ?: $desembarque;
    $voltaPara = clip(post('volta_desembarque'), 180) ?: $embarque;
    $dataVolta = post_date('data_volta') ?: $data;
    $horaVolta = post_time('hora_volta') ?: $base['hora'];
    $paxVolta = (int) post('pax_volta');
    $ida = $base;
    $ida['tipo'] = 'ida';
    $ida['conjunto'] = 'ida_volta';
    $ida['valor'] = round($valor / 2, 2);
    $volta = $base;
    $volta['tipo'] = 'volta';
    $volta['conjunto'] = 'ida_volta';
    $volta['origem'] = $voltaDe;
    $volta['destino'] = $voltaPara;
    $volta['data'] = $dataVolta;
    $volta['hora'] = $horaVolta;
    $volta['pax'] = $paxVolta > 0 ? max(1, min(40, $paxVolta)) : $pax;
    $volta['cupom'] = clip(post('cupom_volta'), 40);
    $ida['mensagem'] = clip(post('mensagem'), 8000);
    $ida['mensagem_volta'] = '';
    $ida['itinerario'] = '';
    $volta['mensagem'] = clip(post('mensagem_volta'), 8000);
    $volta['mensagem_volta'] = '';
    $volta['itinerario'] = '';
    $fixarObs($ida);
    $fixarObs($volta);
    if (!$preservaInterna) {
        $volta['obs_interna'] = clip(post('obs_interna_volta'), 8000);
        $volta['obs_tocada'] = true;
    }
    unset($ida['obs_de'], $volta['obs_de']);
    $volta['motorista_id'] = $motoristaVolta;
    if ($usaEquipe) {
        aplicar_equipe($db, $ida, ids_equipe('ida'));
        aplicar_equipe($db, $volta, ids_equipe('volta'));
    }
    $volta['valor'] = round($valor - $ida['valor'], 2);
    $mapaIda = repasses_post_chave('ida');
    $mapaVolta = repasses_post_chave('volta');
    if ($preservaRepasse || ($mapaIda === null && $mapaVolta === null)) {
        $ida['repasse'] = round($repasse / 2, 2);
        $volta['repasse'] = round($repasse - $ida['repasse'], 2);
        if ($preservaRepasse) {
            $principalIda = (int) ($ida['motorista_id'] ?? 0);
            $principalVolta = (int) ($volta['motorista_id'] ?? 0);
            $ida['repasses'] = $principalIda > 0 ? [(string) $principalIda => round((float) $ida['repasse'], 2)] : [];
            $volta['repasses'] = $principalVolta > 0 ? [(string) $principalVolta => round((float) $volta['repasse'], 2)] : [];
        } else {
            $selarRepasse($ida, 'ida', null, (float) $ida['repasse']);
            $selarRepasse($volta, 'volta', null, (float) $volta['repasse']);
        }
    } else {
        $selarRepasse($ida, 'ida', $mapaIda ?? [], 0.0);
        $selarRepasse($volta, 'volta', $mapaVolta ?? [], 0.0);
    }
    return [null, [$ida, $volta]];
}

/**
 * Grava login e senha do motorista.
 * E-mail vazio mantém o login que já existe (ou gera um a partir do nome).
 * Senha digitada vazia mantém a atual; se ainda não houver, gera um token.
 * O terceiro valor é a senha em texto puro só quando ela acabou de ser criada.
 *
 * @return array{0:?string,1:?array,2:string}
 */
function acesso_motorista_aplicar(array &$db, array $mot, string $senhaAtual): array
{
    $email = mb_strtolower(trim((string) ($mot['email'] ?? '')));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return ['Informe um e-mail válido. Quando preenchido, ele é o login do portal.', null, ''];
    }
    if ($email !== '' && email_motorista_em_uso($db, $email, (int) ($mot['id'] ?? 0))) {
        return ['Este e-mail já está em uso por outro motorista.', null, ''];
    }
    $digitada = post('nova_senha');
    if (strlen($digitada) > 72) {
        $digitada = substr($digitada, 0, 72);
    }
    if ($digitada !== '') {
        $erroSenha = senha_nova_erro($digitada, 'motorista');
        if ($erroSenha !== '') {
            return [$erroSenha, null, ''];
        }
    }
    $mot['email'] = $email;
    $login = $email !== '' ? $email : (string) ($mot['usuario'] ?? '');
    $guardar = $digitada !== '' ? $digitada : $senhaAtual;
    $geradaAgora = $digitada === '' && $senhaAtual === '';
    $mot = credenciais_motorista($db, $mot, $login, $guardar);
    $exibir = '';
    if ($digitada !== '') {
        $exibir = $digitada;
    } elseif ($geradaAgora) {
        $exibir = (string) ($mot['senha'] ?? '');
    }
    if ($exibir !== '' && senha_e_hash($exibir)) {
        $exibir = '';
    }
    return [null, $mot, $exibir];
}

function motorista_campos(): array
{
    return [
        'cpf' => clip(post('cpf'), 20),
        'rg' => clip(post('rg'), 20),
        'nascimento' => post_date('nascimento'),
        'email' => clip(post('email'), 80),
        'uf' => strtoupper(clip(post('uf'), 2)),
        'cidade' => clip(post('cidade'), 60),
        'cep' => clip(post('cep'), 12),
        'logradouro' => clip(post('logradouro'), 120),
        'numero' => clip(post('numero'), 12),
        'complemento' => clip(post('complemento'), 40),
        'bairro' => clip(post('bairro'), 60),
        'cnh' => clip(post('cnh'), 20),
        'categoria' => one_of(post('categoria'), ['A', 'B', 'C', 'D', 'E', 'AB', 'AC', 'AD', 'AE'], 'B'),
        'cnh_validade' => post_date('cnh_validade'),
        'ear' => post('ear') === '1',
        'certidao' => clip(post('certidao'), 40),
        'certidao_validade' => post_date('certidao_validade'),
        'inss' => clip(post('inss'), 20),
        'obs' => clip(post('obs'), 800),
        'pix' => clip(post('pix'), 80),
        'banco' => clip(post('banco'), 40),
        'agencia' => clip(post('agencia'), 12),
        'conta' => clip(post('conta'), 20),
    ];
}

function cliente_from_post(): array
{
    $nome = clip(post('nome'), 80);
    if ($nome === '') {
        return ['Informe o nome do cliente.', null];
    }
    $emailCli = clip(post('email'), 80);
    $telefoneCli = clip(post('telefone'), 30);
    $documentoCli = clip(post('documento'), 20);
    if ($documentoCli === '' || $telefoneCli === '' || $emailCli === '' || !filter_var($emailCli, FILTER_VALIDATE_EMAIL)) {
        return ['Informe CPF/CNPJ, telefone e um e-mail válido do cliente.', null];
    }
    return [null, [
        'nome' => $nome,
        'tipo' => one_of(post('tipo'), ['PF', 'PJ'], 'PF'),
        'email' => $emailCli,
        'telefone' => $telefoneCli,
        'documento' => $documentoCli,
        'rg' => clip(post('rg'), 20),
        'nascimento' => post_date('nascimento'),
        'cidade' => clip(post('cidade'), 60),
        'uf' => strtoupper(clip(post('uf'), 2)),
        'cep' => clip(post('cep'), 12),
        'logradouro' => clip(post('logradouro'), 120),
        'numero' => clip(post('numero'), 12),
        'complemento' => clip(post('complemento'), 40),
        'bairro' => clip(post('bairro'), 60),
        'empresa' => clip(post('empresa'), 80),
        'endereco' => clip(post('endereco'), 160),
        'obs' => clip(post('obs'), 800),
    ]];
}

function save_image_setting(array &$db, string $fileKey, string $settingKey): ?string
{
    if (!isset($_FILES[$fileKey]) || !is_array($_FILES[$fileKey])) {
        return null;
    }
    $erroEnvio = (int) ($_FILES[$fileKey]['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($erroEnvio === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($erroEnvio !== UPLOAD_ERR_OK || empty($_FILES[$fileKey]['tmp_name']) || !is_uploaded_file((string) $_FILES[$fileKey]['tmp_name'])) {
        return 'A imagem não foi enviada. Use PNG, JPG ou WEBP de até 400 KB.';
    }
    $size = (int) ($_FILES[$fileKey]['size'] ?? 0);
    if ($size <= 0 || $size > 400000) {
        return 'A imagem precisa ter até 400 KB.';
    }
    $info = @getimagesize((string) $_FILES[$fileKey]['tmp_name']);
    $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
        return 'Envie uma imagem PNG, JPG, WEBP ou GIF.';
    }
    $bin = file_get_contents((string) $_FILES[$fileKey]['tmp_name']);
    if ($bin === false) {
        return 'Não foi possível ler a imagem.';
    }
    $encoded = 'data:' . $mime . ';base64,' . base64_encode($bin);
    $ocupado = strlen($encoded);
    foreach (['logo', 'logo_entrada', 'logo_lateral', 'favicon', 'assinatura'] as $chave) {
        if ($chave === $settingKey) {
            continue;
        }
        $ocupado += strlen((string) ($db['settings'][$chave] ?? ''));
    }
    if ($ocupado > 1200000) {
        return 'A imagem não foi salva. Remova outra logo ou a assinatura antes de enviar um arquivo deste tamanho.';
    }
    $db['settings'][$settingKey] = $encoded;
    return null;
}

function ops_dispatch(array &$db, string $action): ?array
{
    switch ($action) {
        case 'add_transfer':
        case 'update_transfer':
            $current = null;
            if ($action === 'update_transfer') {
                $i = index_of($db['transfers'], (int) post('id'));
                if ($i === null) {
                    return ['Viagem não encontrada.', ''];
                }
                $current = $db['transfers'][$i];
            }
            [$err, $trips] = montar_reservas($db, $current);
            if ($err !== null) {
                return [$err, ''];
            }
            [$erroViagem, $trips] = conformidade_selar_viagens($db, $trips, $current === null);
            if ($erroViagem !== null) {
                return [$erroViagem, ''];
            }
            if ($current !== null && (string) ($current['status'] ?? '') !== (string) ($trips[0]['status'] ?? '') && post('confirmar') !== 'sim') {
                return ['Confirme a mudança de status para continuar.', ''];
            }
            $solId = (int) post('solicitacao_id');
            if ($current === null && $solId > 0) {
                if ((int) ($_SESSION['solicitacao_liberada'] ?? 0) !== $solId) {
                    return ['Confirme a conversão na lista de solicitações antes de salvar.', ''];
                }
                if (index_of($db['inbox'] ?? [], $solId) === null) {
                    return ['Solicitação não encontrada.', ''];
                }
                if (post('quem') === 'parceiro') {
                    return ['A conversão exige um motorista da frota. Parceiro não substitui o motorista.', ''];
                }
                foreach ($trips as $tripSol) {
                    if ((int) ($tripSol['motorista_id'] ?? 0) <= 0) {
                        return ['Atribua um motorista em cada trecho para concluir a conversão.', ''];
                    }
                }
                $marca = 'Solicitação #' . $solId;
                foreach ($trips as $nSol => $tripSol) {
                    if (!str_contains((string) ($tripSol['obs'] ?? ''), $marca)) {
                        $trips[$nSol]['obs'] = trim($marca . (trim((string) ($tripSol['obs'] ?? '')) !== '' ? "\n" . $tripSol['obs'] : ''));
                    }
                }
            }
            $ids = [];
            $novas = [];
            foreach ($trips as $n => $trip) {
                if ($current !== null && $n === 0) {
                    $db['transfers'][index_of($db['transfers'], (int) $trip['id'])] = $trip;
                    $statusAntigo = (string) $current['status'];
                    if ($statusAntigo !== (string) $trip['status']) {
                        apply_status_side_effects($db, $trip, $statusAntigo, (string) $trip['status']);
                        aviso_mudanca_status($db, $trip, $statusAntigo, (string) $trip['status']);
                    }
                    aviso_motoristas_atribuidos($db, $current, $trip);
                } else {
                    $trip['id'] = proximo_id_transfer($db);
                    $trip['criado_em'] = today()->format('Y-m-d');
                    $db['transfers'][] = $trip;
                    $novas[] = $trip;
                }
                $ids[] = (int) $trip['id'];
                sync_trip_finance($db, (int) $trip['id']);
            }
            if ($current !== null) {
                return [null, 'Reserva #' . $ids[0] . ' atualizada.'];
            }
            if ($solId > 0) {
                $idxSol = index_of($db['inbox'] ?? [], $solId);
                if ($idxSol !== null) {
                    array_splice($db['inbox'], $idxSol, 1);
                }
            }
            aviso_reservas_novas($db, $novas);
            $waMot = comunicar_reservas_novas_motoristas($db, $novas);
            $sufixoWa = $waMot !== '' ? ' ' . $waMot : '';
            if ($solId > 0) {
                $sufixoWa = ' A solicitação #' . $solId . ' foi convertida.' . $sufixoWa;
            }
            if (count($ids) > 1) {
                $nums = array_map(static fn(int $id): string => '#' . $id, $ids);
                $lista = implode(', ', $nums);
                $conjunto = (string) ($trips[0]['conjunto'] ?? '');
                if ($conjunto === 'trajetos') {
                    return [null, 'Reservas ' . $lista . ' criadas. Cada destino entrou com um número próprio.' . $sufixoWa];
                }
                return [null, 'Reservas ' . $lista . ' criadas. Ida e volta ficaram em números distintos e o valor foi dividido entre elas.' . $sufixoWa];
            }
            return [null, 'Reserva #' . $ids[0] . ' criada.' . $sufixoWa];

        case 'set_transfer_status':
            $i = index_of($db['transfers'], (int) post('id'));
            $new = one_of(post('status'), array_keys(status_reserva_lista()), '');
            if ($i === null || $new === '') {
                return ['Não foi possível atualizar a viagem.', ''];
            }
            if (post('confirmar') !== 'sim') {
                return ['Confirme a mudança de status para continuar.', ''];
            }
            $old = (string) $db['transfers'][$i]['status'];
            if (($_SESSION['role'] ?? 'admin') === 'motorista') {
                $meu = (int) ($_SESSION['motorista_id'] ?? 0);
                if (!viagem_do_motorista($db['transfers'][$i], $meu)) {
                    return ['Esta reserva não está atribuída a você.', ''];
                }
                if (embarque_exige_foto('motorista', $old, $new)) {
                    $fotoErro = embarque_guardar($db['transfers'][$i], $meu, $db);
                    if ($fotoErro !== null) {
                        return [$fotoErro, ''];
                    }
                }
            }
            $db['transfers'][$i]['status'] = $new;
            apply_status_side_effects($db, $db['transfers'][$i], $old, $new);
            aviso_mudanca_status($db, $db['transfers'][$i], $old, $new);
            sync_trip_finance($db, (int) $db['transfers'][$i]['id']);
            $avisoStatus = match ($new) {
                'cancelada' => 'Reserva cancelada. A receita em aberto foi cancelada no financeiro.',
                'noshow' => 'No-show registrado. A receita desta reserva continua igual.',
                default => 'Status da viagem atualizado.',
            };
            return [null, $avisoStatus];

        case 'comunicar_reserva':
            return comunicar_reserva($db, (int) post('id'));

        case 'receber_transfer':
            $i = index_of($db['transfers'], (int) post('id'));
            if ($i === null) {
                return ['Viagem não encontrada.', ''];
            }
            $db['transfers'][$i]['pago'] = true;
            $db['transfers'][$i]['pago_em'] = today()->format('Y-m-d');
            $db['transfers'][$i]['meio'] = clip(post('meio'), 30) ?: 'pix';
            if (in_array((string) $db['transfers'][$i]['status'], ['pendente', 'reserva', 'andamento'], true)) {
                $old = (string) $db['transfers'][$i]['status'];
                $db['transfers'][$i]['status'] = 'concluida';
                apply_status_side_effects($db, $db['transfers'][$i], $old, 'concluida');
                aviso_mudanca_status($db, $db['transfers'][$i], $old, 'concluida');
            }
            sync_trip_finance($db, (int) $db['transfers'][$i]['id']);
            return [null, 'Recebimento registrado.'];

        case 'save_comunicador_autos':
            if (post('editando') !== '1') {
                return ['Clique em Editar antes de alterar as automações do Comunicador.', ''];
            }
            $mapa = [
                'whatsapp_criacao' => post('whatsapp_criacao') === '1',
                'whatsapp_d1' => post('whatsapp_d1') === '1',
                'whatsapp_dia' => post('whatsapp_dia') === '1',
            ];
            $db['settings']['whatsapp_ativo'] = !empty($mapa['whatsapp_d1']) || !empty($mapa['whatsapp_dia']);
            foreach ($db['automacoes'] as &$row) {
                $id = (string) ($row['id'] ?? '');
                if (array_key_exists($id, $mapa)) {
                    $row['ativo'] = $mapa[$id];
                }
            }
            unset($row);
            // Garante que os registros existam mesmo em bases antigas.
            foreach ($mapa as $id => $ativo) {
                $tem = false;
                foreach ($db['automacoes'] as $row) {
                    if ((string) ($row['id'] ?? '') === $id) {
                        $tem = true;
                        break;
                    }
                }
                if (!$tem) {
                    $titulos = [
                        'whatsapp_criacao' => 'WhatsApp ao motorista ao criar reserva',
                        'whatsapp_d1' => 'WhatsApp ao motorista 1 dia antes',
                        'whatsapp_dia' => 'WhatsApp ao motorista no dia',
                    ];
                    $db['automacoes'][] = [
                        'id' => $id,
                        'titulo' => $titulos[$id] ?? $id,
                        'descricao' => '',
                        'ativo' => $ativo,
                    ];
                }
            }
            return [null, 'Automações do Comunicador salvas.'];

        case 'faturar_transfer':
            $i = index_of($db['transfers'], (int) post('id'));
            if ($i === null) {
                return ['Viagem não encontrada.', ''];
            }
            if (post('confirmar') !== 'sim') {
                return ['Confirme o faturamento para continuar.', ''];
            }
            $on = empty($db['transfers'][$i]['faturado']);
            $db['transfers'][$i]['faturado'] = $on;
            $db['transfers'][$i]['faturado_em'] = $on ? today()->format('Y-m-d') : null;
            if ($on && empty($db['transfers'][$i]['fatura'])) {
                $num = $db['seq']['fatura']++;
                $db['transfers'][$i]['fatura'] = 'FAT-' . today()->format('Y') . '-' . str_pad((string) $num, 3, '0', STR_PAD_LEFT);
            }
            return [null, $on ? 'Reserva marcada como faturada.' : 'Faturamento removido.'];

        case 'add_cliente':
        case 'update_cliente':
            [$err, $row] = cliente_from_post();
            if ($err !== null) {
                return [$err, ''];
            }
            if ($action === 'update_cliente') {
                $i = index_of($db['clientes'], (int) post('id'));
                if ($i === null) {
                    return ['Cliente não encontrado.', ''];
                }
                $antes = $db['clientes'][$i];
                $enviados = array_intersect_key($row, $_POST);
                $db['clientes'][$i] = array_merge($db['clientes'][$i], $enviados);
                $sync = sincronizar_cliente_nas_reservas($db, $antes, $db['clientes'][$i]);
                $msg = 'Cliente atualizado.';
                if ($sync > 0) {
                    $msg .= ' ' . $sync . ' reserva' . ($sync === 1 ? '' : 's') . ' sincronizada' . ($sync === 1 ? '' : 's') . ' (telefone, e-mail e documento).';
                }
                return [null, $msg];
            }
            $row['id'] = $db['seq']['cliente']++;
            $db['clientes'][] = $row;
            return [null, 'Cliente cadastrado.'];

        case 'add_veiculo':
        case 'update_veiculo':
            $apelido = clip(post('apelido'), 40);
            $placa = strtoupper(clip(post('placa'), 8));
            $modelo = clip(post('modelo'), 40);
            $ano = (int) post('ano');
            $lugares = (int) post('lugares');
            if ($apelido === '' || strlen($placa) < 7 || $modelo === '' || $ano < 1990 || $lugares < 1) {
                return ['Preencha apelido, placa, modelo, ano e lugares.', ''];
            }
            $row = [
                'apelido' => $apelido,
                'placa' => $placa,
                'marca' => clip(post('marca'), 40),
                'modelo' => $modelo,
                'tipo' => one_of(post('tipo'), array_merge(array_keys(categorias_veiculo()), ['SED', 'VAN', 'EXEC', 'BUS']), ''),
                'ano' => $ano,
                'cor' => clip(post('cor'), 20),
                'lugares' => $lugares,
                'status' => one_of(post('status'), ['ativo', 'manutencao', 'inativo'], 'ativo'),
                'precificacao' => post('precificacao') === '1',
                'valor_base' => max(0, post_money('valor_base')),
                'crlv' => clip(post('crlv'), 20),
                'crlv_validade' => post_date('crlv_validade'),
                'seguro_app' => clip(post('seguro_app'), 80),
                'seguro_validade' => post_date('seguro_validade'),
            ];
            $erroVeiculo = conformidade_veiculo_erro($row);
            if ($erroVeiculo !== '') {
                return [$erroVeiculo, ''];
            }
            if ($action === 'update_veiculo') {
                $i = index_of($db['veiculos'], (int) post('id'));
                if ($i === null) {
                    return ['Veículo não encontrado.', ''];
                }
                $row['id'] = $db['veiculos'][$i]['id'];
                $db['veiculos'][$i] = $row;
                return [null, 'Veículo atualizado.'];
            }
            $row['id'] = $db['seq']['veiculo']++;
            $db['veiculos'][] = $row;
            return [null, 'Veículo cadastrado.'];

        case 'add_motorista':
            $nome = clip(post('nome'), 80);
            $telefone = clip(post('telefone'), 30);
            $campos = motorista_campos();
            if ($nome === '' || $telefone === '') {
                return ['Informe nome completo e telefone do motorista.', ''];
            }
            $erroCadastro = conformidade_motorista_erro(array_merge($campos, ['nome' => $nome, 'telefone' => $telefone]));
            if ($erroCadastro !== '') {
                return [$erroCadastro, ''];
            }
            $id = $db['seq']['motorista']++;
            [$erroAcesso, $mot, $senhaClara] = acesso_motorista_aplicar($db, array_merge($campos, [
                'id' => $id,
                'nome' => $nome,
                'telefone' => $telefone,
                'status' => one_of(post('status'), ['ativo', 'inativo'], 'ativo'),
                'criado_em' => today()->format('Y-m-d'),
            ]), '');
            if ($erroAcesso !== null || $mot === null) {
                $db['seq']['motorista'] = $id;
                return [$erroAcesso ?? 'Não foi possível criar o login.', ''];
            }
            $db['motoristas'][] = $mot;
            $avisoSenha = $senhaClara !== ''
                ? $senhaClara
                : (senha_e_hash((string) ($mot['senha'] ?? '')) ? '' : (string) $mot['senha']);
            if ($avisoSenha !== '') {
                senha_gerada_marcar((string) $mot['nome'], (string) $mot['usuario'], $avisoSenha, link_motorista($mot), 'Cadastro gravado.');
            }
            return [null, 'Motorista cadastrado. Login: ' . $mot['usuario'] . '.'];

        case 'update_motorista':
            $i = index_of($db['motoristas'], (int) post('id'));
            if ($i === null) {
                return ['Motorista não encontrado.', ''];
            }
            $antes = $db['motoristas'][$i];
            $nome = clip(post('nome'), 80);
            $telefone = clip(post('telefone'), 30);
            $campos = motorista_campos();
            if ($nome === '' || $telefone === '') {
                return ['Informe nome completo e telefone do motorista.', ''];
            }
            $erroCadastro = conformidade_motorista_erro(array_merge($campos, ['nome' => $nome, 'telefone' => $telefone]));
            if ($erroCadastro !== '') {
                return [$erroCadastro, ''];
            }
            $senhaAtual = (string) ($db['motoristas'][$i]['senha'] ?? '');
            $acessoAtual = (string) ($db['motoristas'][$i]['acesso'] ?? '');
            $base = array_merge($db['motoristas'][$i], $campos, [
                'nome' => $nome,
                'telefone' => $telefone,
                'status' => one_of(post('status'), ['ativo', 'inativo'], (string) ($db['motoristas'][$i]['status'] ?? 'ativo')),
            ]);
            [$erroAcesso, $mot, $senhaClara] = acesso_motorista_aplicar($db, $base, $senhaAtual);
            if ($erroAcesso !== null || $mot === null) {
                return [$erroAcesso ?? 'Não foi possível atualizar o login.', ''];
            }
            if ($acessoAtual !== '' && preg_match('/^[a-f0-9]{32}$/', strtolower($acessoAtual))) {
                $mot['acesso'] = strtolower($acessoAtual);
            }
            $db['motoristas'][$i] = $mot;
            $sync = sincronizar_motorista_nas_reservas($db, $antes, $db['motoristas'][$i]);
            $extra = '';
            if ($sync > 0) {
                $extra = $sync . ' reserva' . ($sync === 1 ? '' : 's') . ' atribuída' . ($sync === 1 ? '' : 's') . ' já refletem o nome e o telefone novos.';
            }
            if ($senhaClara !== '') {
                senha_gerada_marcar(
                    (string) $db['motoristas'][$i]['nome'],
                    (string) $db['motoristas'][$i]['usuario'],
                    $senhaClara,
                    link_motorista($db['motoristas'][$i]),
                    $extra !== '' ? 'Cadastro atualizado. ' . $extra : 'Cadastro atualizado.'
                );
            }
            $msg = 'Motorista atualizado. Login: ' . $db['motoristas'][$i]['usuario'] . '. Link do portal: ' . link_motorista($db['motoristas'][$i]);
            if ($extra !== '') {
                $msg .= ' ' . $extra;
            }
            return [null, $msg];

        case 'reset_senha_motorista':
            $i = index_of($db['motoristas'], (int) post('id'));
            if ($i === null) {
                return ['Motorista não encontrado.', ''];
            }
            $mot = $db['motoristas'][$i];
            $email = mb_strtolower(trim((string) ($mot['email'] ?? '')));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $email = '';
            }
            $mot['email'] = $email;
            $login = $email !== '' ? $email : (string) ($mot['usuario'] ?? '');
            $mot = credenciais_motorista($db, $mot, $login, '');
            $clara = (string) ($mot['senha'] ?? '');
            if ($clara === '' || senha_e_hash($clara)) {
                return ['A senha não foi gerada. Tente de novo.', ''];
            }
            $db['motoristas'][$i] = $mot;
            senha_gerada_marcar((string) $mot['nome'], (string) $mot['usuario'], $clara, link_motorista($mot), 'A senha anterior deixou de valer.');
            return [null, 'Senha temporária gerada.'];

        case 'add_lancamento':
        case 'edit_lancamento':
            $descricao = clip(post('descricao'), 120);
            $valor = post_money('valor');
            $data = post_date('data');
            $tipo = one_of(post('tipo'), ['entrada', 'saida'], '');
            if ($descricao === '' || $valor <= 0 || $data === '' || $tipo === '') {
                return ['Informe tipo, descrição, data e valor do lançamento.', ''];
            }
            $row = [
                'tipo' => $tipo,
                'descricao' => $descricao,
                'categoria' => clip(post('categoria'), 40) ?: ($tipo === 'entrada' ? 'Receita' : 'Despesa'),
                'valor' => $valor,
                'data' => $data,
                'vencimento' => post_date('vencimento') ?: $data,
                'status' => $tipo === 'entrada' ? one_of(post('status'), ['pendente', 'pago'], 'pendente') : one_of(post('status'), ['pendente', 'pago'], 'pendente'),
                'linha' => 'Principal',
                'origem' => 'manual',
                'meio' => clip(post('meio'), 30),
                'baixa' => post('status') === 'pago' ? today()->format('Y-m-d') : '',
                'transfer_id' => 0,
                'papel' => 'manual',
                'cliente' => clip(post('cliente'), 80),
            ];
            if ($action === 'edit_lancamento') {
                $i = index_of($db['lancamentos'], (int) post('id'));
                if ($i === null) {
                    return ['Lançamento não encontrado.', ''];
                }
                $anterior = $db['lancamentos'][$i];
                $row['id'] = $anterior['id'];
                $row['transfer_id'] = (int) ($anterior['transfer_id'] ?? 0);
                $row['papel'] = (string) ($anterior['papel'] ?? 'manual');
                if ($row['transfer_id'] > 0 && index_of($db['transfers'], $row['transfer_id']) !== null) {
                    foreach (['tipo', 'categoria', 'valor', 'data', 'vencimento', 'origem', 'cliente', 'linha'] as $fixo) {
                        $row[$fixo] = $anterior[$fixo] ?? $row[$fixo];
                    }
                    if (($anterior['status'] ?? '') === 'pago') {
                        $row['status'] = 'pago';
                        $row['baixa'] = (string) ($anterior['baixa'] ?? '');
                    } elseif ($row['status'] === 'pago') {
                        $row['baixa'] = today()->format('Y-m-d');
                    }
                    if ($row['papel'] === 'receita' && $row['status'] === 'pago') {
                        $ti = index_of($db['transfers'], $row['transfer_id']);
                        $db['transfers'][$ti]['pago'] = true;
                        $db['transfers'][$ti]['pago_em'] = $db['transfers'][$ti]['pago_em'] ?: today()->format('Y-m-d');
                        $db['transfers'][$ti]['meio'] = $row['meio'] !== '' ? $row['meio'] : (string) ($db['transfers'][$ti]['meio'] ?? '');
                    }
                    $db['lancamentos'][$i] = $row;
                    return [null, 'Lançamento atualizado. Valor e data seguem a reserva #' . $row['transfer_id'] . '; para mudá-los, edite a reserva.'];
                }
                $db['lancamentos'][$i] = $row;
                return [null, 'Lançamento atualizado.'];
            }
            $row['id'] = proximo_id_lancamento($db);
            $db['lancamentos'][] = $row;
            return [null, 'Lançamento registrado.'];

        case 'baixar_lancamento':
            $i = index_of($db['lancamentos'], (int) post('id'));
            if ($i === null) {
                return ['Lançamento não encontrado.', ''];
            }
            if (post('confirmar') !== 'sim') {
                return ['Confirme a baixa para continuar.', ''];
            }
            $db['lancamentos'][$i]['status'] = 'pago';
            $db['lancamentos'][$i]['baixa'] = today()->format('Y-m-d');
            $db['lancamentos'][$i]['meio'] = clip(post('meio'), 30) ?: 'dinheiro';
            $tid = (int) ($db['lancamentos'][$i]['transfer_id'] ?? 0);
            if ($tid > 0 && ($db['lancamentos'][$i]['papel'] ?? '') === 'receita') {
                $ti = index_of($db['transfers'], $tid);
                if ($ti !== null) {
                    $db['transfers'][$ti]['pago'] = true;
                    $db['transfers'][$ti]['pago_em'] = today()->format('Y-m-d');
                    $db['transfers'][$ti]['meio'] = $db['lancamentos'][$i]['meio'];
                }
            }
            return [null, 'Baixa registrada.'];

        case 'delete_transfer':
            $i = index_of($db['transfers'], (int) post('id'));
            if ($i === null) {
                return ['Reserva não encontrada.', ''];
            }
            $id = (int) $db['transfers'][$i]['id'];
            if (!empty($db['transfers'][$i]['pago'])) {
                return ['A reserva #' . $id . ' já foi paga e não pode ser excluída. Use Cancelar.', ''];
            }
            foreach ($db['lancamentos'] as $l) {
                if ((int) ($l['transfer_id'] ?? 0) === $id && ($l['status'] ?? '') === 'pago') {
                    return ['A reserva #' . $id . ' tem o lançamento #' . (int) $l['id'] . ' pago e não pode ser excluída. Use Cancelar.', ''];
                }
            }
            lixo_reservas_garantir($db);
            $trip = $db['transfers'][$i];
            $lancs = [];
            $db['lancamentos'] = array_values(array_filter(
                $db['lancamentos'],
                static function (array $row) use ($id, &$lancs): bool {
                    if ((int) ($row['transfer_id'] ?? 0) !== $id) {
                        return true;
                    }
                    if (($row['status'] ?? '') === 'pago') {
                        return true;
                    }
                    $lancs[] = $row;
                    return false;
                }
            ));
            array_splice($db['transfers'], $i, 1);
            $db['lixo_reservas'][] = [
                'id' => $id,
                'excluida_em' => (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i'),
                'transfer' => $trip,
                'lancamentos' => $lancs,
            ];
            return [null, 'Reserva #' . $id . ' foi cancelada. Ela fica em Cancelados, sem prazo.'];

        case 'restaurar_lixo':
            lixo_reservas_garantir($db);
            $id = (int) post('id');
            $pos = null;
            foreach ($db['lixo_reservas'] as $k => $item) {
                if (is_array($item) && (int) ($item['id'] ?? 0) === $id) {
                    $pos = $k;
                    break;
                }
            }
            if ($pos === null) {
                return ['Essa reserva não está mais no lixo.', ''];
            }
            $item = $db['lixo_reservas'][$pos];
            $trip = is_array($item['transfer'] ?? null) ? $item['transfer'] : null;
            if ($trip === null) {
                return ['Item do lixo inválido.', ''];
            }
            if (index_of($db['transfers'], $id) !== null) {
                return ['Já existe uma reserva #' . $id . ' ativa. Não dá para restaurar com o mesmo número.', ''];
            }
            $lancs = is_array($item['lancamentos'] ?? null) ? $item['lancamentos'] : [];
            foreach ($lancs as $l) {
                if (!is_array($l)) {
                    continue;
                }
                $lid = (int) ($l['id'] ?? 0);
                if ($lid > 0 && index_of($db['lancamentos'], $lid) !== null) {
                    return ['O lançamento #' . $lid . ' dessa reserva já existe de novo no financeiro. Não dá para restaurar agora.', ''];
                }
            }
            $db['transfers'][] = $trip;
            foreach ($lancs as $l) {
                if (is_array($l)) {
                    $db['lancamentos'][] = $l;
                }
            }
            array_splice($db['lixo_reservas'], $pos, 1);
            return [null, 'Reserva #' . $id . ' restaurada.'];

        case 'apagar_lixo':
            lixo_reservas_garantir($db);
            $id = (int) post('id');
            $pos = null;
            foreach ($db['lixo_reservas'] as $k => $item) {
                if (is_array($item) && (int) ($item['id'] ?? 0) === $id) {
                    $pos = $k;
                    break;
                }
            }
            if ($pos === null) {
                return ['Essa reserva não está mais no lixo.', ''];
            }
            array_splice($db['lixo_reservas'], $pos, 1);
            return [null, 'Reserva #' . $id . ' apagada de vez do lixo.'];

        case 'delete_lancamento':
            $i = index_of($db['lancamentos'], (int) post('id'));
            if ($i === null) {
                return ['Lançamento não encontrado.', ''];
            }
            if (($db['lancamentos'][$i]['status'] ?? '') === 'pago') {
                return ['Este lançamento já foi pago e não pode ser excluído.', ''];
            }
            $tid = (int) ($db['lancamentos'][$i]['transfer_id'] ?? 0);
            if ($tid > 0 && index_of($db['transfers'], $tid) !== null) {
                return ['Este lançamento é da reserva #' . $tid . '. Para tirá-lo do financeiro, cancele a reserva.', ''];
            }
            array_splice($db['lancamentos'], $i, 1);
            return [null, 'Lançamento excluído.'];

        case 'save_contrato':
            if (post('editando') !== '1') {
                return ['Clique em Editar antes de alterar o contrato.', ''];
            }
            $db['settings']['contrato_pdf'] = post('contrato_pdf') === '1';
            $db['settings']['contrato_modelo'] = clip(post('contrato_modelo'), 4000);
            $db['settings']['contrato_cancelamento'] = clip(post('contrato_cancelamento'), 4000);
            $db['settings']['contrato_clausulas'] = clip(post('contrato_clausulas'), 4000);
            return [null, 'Contrato salvo.'];

        case 'save_conta':
            if (post('editando') !== '1') {
                return ['Clique em Editar antes de alterar estes dados.', ''];
            }
            foreach ([
                'nome' => 80, 'razao' => 120, 'cnpj' => 20, 'telefone' => 30, 'email' => 80,
                'cidade' => 60, 'endereco' => 160, 'pix' => 80, 'rep_legal' => 80, 'whatsapp' => 30,
                'inscricao_municipal' => 30, 'regime_tributario' => 40, 'encarregado_nome' => 80, 'encarregado_email' => 80,
            ] as $key => $max) {
                if (array_key_exists($key, $_POST)) {
                    $db['settings'][$key] = clip(post($key), $max);
                }
            }
            if (array_key_exists('uf', $_POST)) {
                $db['settings']['uf'] = strtoupper(clip(post('uf'), 2));
            }
            $cnpjDigitos = preg_replace('/\D+/', '', (string) ($db['settings']['cnpj'] ?? '')) ?? '';
            $emailEmpresa = trim((string) ($db['settings']['email'] ?? ''));
            $emailEnc = trim((string) ($db['settings']['encarregado_email'] ?? ''));
            if (trim((string) ($db['settings']['razao'] ?? '')) === '' || strlen($cnpjDigitos) !== 14 || trim((string) ($db['settings']['telefone'] ?? '')) === '' || !filter_var($emailEmpresa, FILTER_VALIDATE_EMAIL) || trim((string) ($db['settings']['endereco'] ?? '')) === '' || trim((string) ($db['settings']['cidade'] ?? '')) === '') {
                return ['Informe razão social, CNPJ, telefone, e-mail, cidade e endereço da empresa.', ''];
            }
            if (trim((string) ($db['settings']['inscricao_municipal'] ?? '')) === '' || trim((string) ($db['settings']['encarregado_nome'] ?? '')) === '' || !filter_var($emailEnc, FILTER_VALIDATE_EMAIL)) {
                return ['Informe a inscrição municipal, o nome do encarregado de dados e o e-mail do encarregado.', ''];
            }
            $img = save_image_setting($db, 'logo', 'logo');
            if ($img !== null) {
                return [$img, ''];
            }
            $img = save_image_setting($db, 'logo_lateral', 'logo_lateral');
            if ($img !== null) {
                return [$img, ''];
            }
            // Favicon do sistema usa a logo; se só o favicon for enviado e não houver logo, vira a logo.
            $img = save_image_setting($db, 'favicon', 'favicon');
            if ($img !== null) {
                return [$img, ''];
            }
            return [null, 'Dados da conta salvos.'];

        case 'save_entrada':
            if (post('editando') !== '1') {
                return ['Clique em Editar antes de alterar a página de entrada.', ''];
            }
            $db['settings']['entrada_frase'] = clip(post('entrada_frase'), 180);
            $db['settings']['entrada_convite'] = clip(post('entrada_convite'), 80);
            $img = save_image_setting($db, 'logo_entrada', 'logo_entrada');
            if ($img !== null) {
                return [$img, ''];
            }
            return [null, 'Página de entrada salva.'];

        case 'integracao_salvar':
            return integrador_salvar($db);

        case 'save_comprovante':
            if (post('editando') !== '1') {
                return ['Clique em Editar antes de alterar estes dados.', ''];
            }
            $db['settings']['comp_principal'] = clip(post('comp_principal'), 2000);
            $db['settings']['comp_rodape'] = clip(post('comp_rodape'), 2000);
            return [null, 'Comprovante salvo.'];

        case 'save_assinatura':
            if (post('editando') !== '1') {
                return ['Clique em Editar antes de alterar estes dados.', ''];
            }
            $img = save_image_setting($db, 'assinatura', 'assinatura');
            if ($img !== null) {
                return [$img, ''];
            }
            $db['settings']['assinatura_nome'] = clip(post('assinatura_nome'), 80);
            return [null, 'Assinatura salva.'];

        case 'save_atendente':
            if (post('editando') !== '1') {
                return ['Clique em Editar antes de alterar estes dados.', ''];
            }
            $db['settings']['atendente_nome'] = clip(post('atendente_nome'), 80);
            $db['settings']['atendente_fone'] = clip(post('atendente_fone'), 30);
            return [null, 'Atendente do WhatsApp salvo.'];

        case 'save_pagamentos':
            if (post('editando') !== '1') {
                return ['Clique em Editar antes de alterar estes dados.', ''];
            }
            $db['settings']['pix'] = clip(post('pix'), 80);
            $db['settings']['pix_cidade'] = clip(post('pix_cidade'), 60);
            $pagTok = clip(post('pagbank_token'), 200);
            if ($pagTok !== '') {
                $db['settings']['pagbank_token'] = $pagTok;
            }
            $db['settings']['pagbank_ativo'] = post('pagbank_ativo') === '1';
            return [null, 'Pagamentos salvos.'];

        case '2fa_iniciar':
            $db['settings']['totp_secret'] = totp_secret_novo();
            $db['settings']['totp_confirmado'] = false;
            $db['settings']['verificacao_2fa'] = false;
            return [null, 'Chave 2FA criada. Escaneie o QR e confirme com o código de 6 dígitos.'];

        case '2fa_confirmar':
            $secret = totp_secret_limpo((string) ($db['settings']['totp_secret'] ?? ''));
            if (!totp_secret_valido($secret)) {
                return ['Gere a chave 2FA antes de confirmar.', ''];
            }
            if (!totp_confere($secret, post('codigo_2fa'))) {
                return ['Código inválido. Abra o autenticador e digite o código atual de 6 dígitos.', ''];
            }
            $db['settings']['totp_confirmado'] = true;
            $db['settings']['verificacao_2fa'] = true;
            return [null, '2FA ativa. No próximo login do admin será pedido o código do autenticador.'];

        case '2fa_desligar':
            $db['settings']['totp_secret'] = '';
            $db['settings']['totp_confirmado'] = false;
            $db['settings']['verificacao_2fa'] = false;
            return [null, '2FA desligada. O login volta a ser usuário, senha e código visual.'];

        case 'save_operacao':
            if (post('editando') !== '1') {
                return ['Clique em Editar antes de alterar estes dados.', ''];
            }
            $db['settings']['antecedencia'] = (string) max(0, min(72, (int) post('antecedencia')));
            if (array_key_exists('intervalo_motorista', $_POST)) {
                $db['settings']['intervalo_motorista'] = (string) max(0, min(720, (int) post('intervalo_motorista')));
            }
            $db['settings']['modo_simples'] = post('modo_simples') === '1';
            $adminRaw = clip(post('usuario'), 80);
            $adminUser = str_contains($adminRaw, '@')
                ? mb_strtolower($adminRaw)
                : slug_usuario($adminRaw);
            if ($adminUser === '' || $adminUser === 'motorista') {
                return ['Informe o usuário do administrador.', ''];
            }
            $db['settings']['usuario'] = $adminUser;
            $senha = clip(post('senha'), 80);
            $erroSenha = senha_nova_erro($senha);
            if ($erroSenha !== '') {
                return [$erroSenha, ''];
            }
            if ($senha !== '') {
                $db['settings']['senha'] = $senha;
            }
            $adminTok = clip(post('uazapi_admin_token'), 512);
            if ($adminTok !== '') {
                $db['settings']['uazapi_admin_token'] = $adminTok;
            }
            $createUrl = rtrim(clip(post('uazapi_create_url'), 220), '/');
            if ($createUrl !== '' && !preg_match('#^https://#i', $createUrl)) {
                return ['A URL de criação de instância precisa começar com https://', ''];
            }
            $db['settings']['uazapi_create_url'] = $createUrl;
            // URL/token da instância são gerados pelo Comunicador — não sobrescrever com vazio.
            $apiUrl = rtrim(clip(post('uazapi_url'), 160), '/');
            if ($apiUrl !== '') {
                if (!preg_match('#^https://#i', $apiUrl)) {
                    return ['A URL da UAZAPI precisa começar com https://', ''];
                }
                $db['settings']['uazapi_url'] = $apiUrl;
            }
            $instTok = clip(post('uazapi_token'), 4096);
            if ($instTok !== '') {
                $db['settings']['uazapi_token'] = $instTok;
            }
            $db['settings']['whatsapp_ativo'] = post('whatsapp_ativo') === '1';
            return [null, 'Operação salva.'];

        case 'save_ia_voz':
            if (post('editando') !== '1') {
                return ['Clique em Editar antes de alterar a IA de voz.', ''];
            }
            $db['settings']['ia_voz_ativa'] = post('ia_voz_ativa') === '1';
            $modelo = one_of(post('ia_modelo'), ['gpt-4.1-nano', 'gpt-4o-mini'], 'gpt-4.1-nano');
            $db['settings']['ia_modelo'] = $modelo;
            $chaveNova = trim(post('openai_key'));
            if ($chaveNova !== '') {
                if (!preg_match('/^sk-[A-Za-z0-9_\-]{16,}$/', $chaveNova) || strlen($chaveNova) > 512) {
                    return ['A chave da OpenAI não foi reconhecida. Ela não foi trocada.', ''];
                }
                $db['settings']['chat_openai_key'] = $chaveNova;
            }
            if (!empty($db['settings']['ia_voz_ativa']) && trim((string) ($db['settings']['chat_openai_key'] ?? '')) === '') {
                return ['Cole a chave da OpenAI neste card. Sem ela a IA não ouve o áudio.', ''];
            }
            $avisoChave = $chaveNova !== '' ? ' A chave nova ficou salva e oculta.' : (trim((string) ($db['settings']['chat_openai_key'] ?? '')) !== '' ? ' A chave que já estava aqui continua oculta.' : '');
            return [null, (!empty($db['settings']['ia_voz_ativa']) ? 'IA de voz salva. Ela só fala de reserva e de relatório.' : 'IA de voz desligada. O botão saiu do painel.') . $avisoChave];

        case 'save_notificacoes':
            if (post('editando') !== '1') {
                return ['Clique em Editar antes de alterar estes dados.', ''];
            }
            foreach (['notif_reserva', 'notif_solicitacao', 'notif_cancelamento', 'notif_status', 'notif_som', 'notif_vibrar'] as $chave) {
                $db['settings'][$chave] = post($chave) === '1';
            }
            return [null, 'Notificações salvas.'];

        case 'remove_logo':
            $key = one_of(post('qual'), ['logo', 'logo_entrada', 'logo_lateral', 'favicon', 'assinatura'], '');
            if ($key === '') {
                return ['Imagem não encontrada.', ''];
            }
            $db['settings'][$key] = '';
            return [null, 'Imagem removida.'];

        case 'add_automacao':
        case 'update_automacao':
            $nome = clip(post('nome'), 60);
            if ($nome === '') {
                return ['Informe o nome da automação.', ''];
            }
            $tipo = one_of(post('tipo_hook'), ['Transfer Executivo', 'Motorista'], 'Transfer Executivo');
            if ($action === 'update_automacao') {
                $i = index_of($db['automacoes'], (int) post('id'));
                if ($i === null || empty($db['automacoes'][$i]['secret'])) {
                    return ['Automação não encontrada.', ''];
                }
                $db['automacoes'][$i]['nome'] = $nome;
                $db['automacoes'][$i]['tipo_hook'] = $tipo;
                return [null, 'Automação atualizada.'];
            }
            $db['automacoes'][] = [
                'id' => $db['seq']['automacao']++,
                'nome' => $nome,
                'tipo_hook' => $tipo,
                'secret' => bin2hex(random_bytes(8)),
                'ativo' => true,
            ];
            return [null, 'Automação criada. A URL do webhook está na lista.'];

        case 'delete_automacao':
            $i = index_of($db['automacoes'], (int) post('id'));
            if ($i === null || empty($db['automacoes'][$i]['secret'])) {
                return ['Automação não encontrada.', ''];
            }
            array_splice($db['automacoes'], $i, 1);
            return [null, 'Automação excluída.'];

        case 'inbox_to_reserva':
            return ['A conversão abre o cadastro da reserva depois de duas confirmações e só conclui com um motorista atribuído.', ''];

        case 'add_webhook_dominio':
            $host = webhook_dominio_normalizar(post('dominio'));
            if ($host === '') {
                return ['Informe um domínio válido, como www.cliente.com.br.', ''];
            }
            $lista = webhook_dominios($db);
            if (count($lista) >= 20) {
                return ['A lista aceita no máximo 20 domínios.', ''];
            }
            foreach ($lista as $item) {
                if ((string) $item['host'] === $host) {
                    return ['Este domínio já está autorizado.', ''];
                }
            }
            $prox = 1;
            foreach ($lista as $item) {
                $prox = max($prox, (int) $item['id'] + 1);
            }
            $lista[] = [
                'id' => $prox,
                'host' => $host,
                'criado_em' => today()->format('Y-m-d H:i'),
            ];
            $db['settings']['webhook_dominios'] = $lista;
            return [null, 'Domínio autorizado: ' . $host . '.'];

        case 'update_webhook_dominio':
            $host = webhook_dominio_normalizar(post('dominio'));
            if ($host === '') {
                return ['Informe um domínio válido, como www.cliente.com.br.', ''];
            }
            $lista = webhook_dominios($db);
            $i = null;
            foreach ($lista as $n => $item) {
                if ((int) $item['id'] === (int) post('id')) {
                    $i = $n;
                } elseif ((string) $item['host'] === $host) {
                    return ['Este domínio já está autorizado.', ''];
                }
            }
            if ($i === null) {
                return ['Domínio não encontrado.', ''];
            }
            $lista[$i]['host'] = $host;
            $db['settings']['webhook_dominios'] = array_values($lista);
            return [null, 'Domínio atualizado: ' . $host . '.'];

        case 'delete_webhook_dominio':
            if (post('confirmar') !== 'sim') {
                return ['Confirme a remoção do domínio.', ''];
            }
            $lista = webhook_dominios($db);
            $antes = count($lista);
            $lista = array_values(array_filter($lista, static fn(array $item): bool => (int) $item['id'] !== (int) post('id')));
            if (count($lista) === $antes) {
                return ['Domínio não encontrado.', ''];
            }
            $db['settings']['webhook_dominios'] = $lista;
            return [null, 'Domínio removido. Esse site deixa de poder enviar solicitações.'];

        case 'delete_inbox':
            $i = index_of($db['inbox'], (int) post('id'));
            if ($i === null) {
                return ['Solicitação não encontrada.', ''];
            }
            array_splice($db['inbox'], $i, 1);
            return [null, 'Solicitação removida.'];

        case 'conectar_whatsapp':
            if (!uazapi_admin_ready($db['settings'])) {
                return ['Configure o token permanente da API (Seus Tokens) em Configurações antes de gerar o QR Code.', ''];
            }
            [$ok, $detalhe, $state] = uazapi_begin_whatsapp_qr($db['settings']);
            if (!$ok) {
                $db['settings']['wa_status'] = 'desconectado';
                $db['settings']['wa_erro'] = $detalhe;
                return [$detalhe, ''];
            }
            uazapi_apply_whatsapp_state($db['settings'], $state);
            // Novo QR: corta o histórico a partir de agora; conversas locais já salvas ficam.
            chat_ao_conectar($db, true);
            return [null, $detalhe];

        case 'excluir_instancia_whatsapp':
            if (!uazapi_admin_ready($db['settings']) && !uazapi_settings_ready($db['settings'])) {
                return ['Não há instância configurada para excluir.', ''];
            }
            $erro = uazapi_delete_instance($db['settings']);
            uazapi_clear_instance_local($db['settings']);
            chat_apagar_local($db);
            if ($erro !== null) {
                return [null, 'Instância e conversas antigas saíram deste painel. O token já não valia na API, então remova o aparelho em WhatsApp → Aparelhos conectados se ele ainda aparecer no celular.'];
            }
            return [null, 'Instância removida e conversas antigas apagadas.'];

        case 'status_whatsapp':
            if (!uazapi_settings_ready($db['settings'])) {
                return ['Gere o QR Code primeiro para criar a instância.', ''];
            }
            [$ok, $detalhe, $state] = uazapi_refresh_status($db['settings']);
            if (!$ok) {
                $db['settings']['wa_erro'] = $detalhe;
                return [$detalhe, ''];
            }
            uazapi_apply_whatsapp_state($db['settings'], $state);
            if (($db['settings']['wa_status'] ?? '') === 'conectado') {
                chat_ao_conectar($db, false);
            }
            return [null, $detalhe];

        case 'sheets_sync_now':
            if (!sheets_ativo()) {
                return ['Ative GOOGLE_SHEETS_ENABLED=1 e configure a conta de serviço no servidor.', ''];
            }
            sheets_sync($db, 'manual');
            $erro = (string) ($db['settings']['sheets_sync_erro'] ?? '');
            if ($erro !== '') {
                return [$erro, ''];
            }
            return [null, 'Planilhas Google atualizadas.'];

        case 'drive_backup_now':
            if (!drive_conectado($db)) {
                return ['Conecte o Google Drive antes de enviar o backup.', ''];
            }
            $out = drive_backup_executar($db, 'manual');
            if (empty($out['ok'])) {
                return [(string) ($out['erro'] ?? 'Falha no backup.'), ''];
            }
            return [null, 'Backup enviado para a pasta "' . (string) ($out['pasta'] ?? '') . '" no Google Drive.'];

        case 'drive_desconectar':
            if (!drive_conectado($db)) {
                return ['O Google Drive já está desconectado.', ''];
            }
            if (strtoupper(trim(post('confirmar_texto'))) !== 'DESCONECTAR') {
                return ['Digite DESCONECTAR para confirmar a remoção da integração.', ''];
            }
            drive_desconectar($db);
            return [null, 'Google Drive desconectado. Os backups diários pararam.'];

        default:
            return null;
    }
}

function webhook_dominios(array $db): array
{
    $bruto = $db['settings']['webhook_dominios'] ?? [];
    if (!is_array($bruto)) {
        return [];
    }
    $lista = [];
    foreach ($bruto as $item) {
        if (!is_array($item)) {
            continue;
        }
        $host = webhook_dominio_normalizar((string) ($item['host'] ?? ''));
        $id = (int) ($item['id'] ?? 0);
        if ($host === '' || $id <= 0) {
            continue;
        }
        $lista[] = [
            'id' => $id,
            'host' => $host,
            'criado_em' => clip((string) ($item['criado_em'] ?? ''), 20),
        ];
    }
    return $lista;
}

function webhook_dominio_normalizar(string $bruto): string
{
    $bruto = strtolower(trim($bruto));
    if ($bruto === '' || preg_match('/[\s\*@\\\\%\x00-\x1f]/', $bruto) === 1) {
        return '';
    }
    if (!str_contains($bruto, '://')) {
        $bruto = 'https://' . $bruto;
    }
    $partes = parse_url($bruto);
    if (!is_array($partes)) {
        return '';
    }
    $scheme = strtolower((string) ($partes['scheme'] ?? ''));
    if ($scheme !== 'https' && $scheme !== 'http') {
        return '';
    }
    if (isset($partes['user']) || isset($partes['pass'])) {
        return '';
    }
    $porta = $partes['port'] ?? null;
    if ($porta !== null && (int) $porta !== 443) {
        return '';
    }
    $host = strtolower(rtrim((string) ($partes['host'] ?? ''), '.'));
    if ($host === '' || str_contains($host, ':')) {
        return '';
    }
    if (function_exists('idn_to_ascii')) {
        $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if (is_string($ascii) && $ascii !== '') {
            $host = strtolower($ascii);
        }
    }
    if (preg_match('/[^\x21-\x7e]/', $host) === 1 || strlen($host) > 253) {
        return '';
    }
    if (
        $host === 'localhost'
        || str_ends_with($host, '.localhost')
        || str_ends_with($host, '.local')
        || str_ends_with($host, '.internal')
        || str_ends_with($host, '.localdomain')
        || filter_var($host, FILTER_VALIDATE_IP)
    ) {
        return '';
    }
    if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $host)) {
        return '';
    }
    return $host;
}

function webhook_host_requisicao(): string
{
    $origem = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if (strtolower($origem) === 'null') {
        return '';
    }
    if ($origem === '') {
        $origem = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
    }
    if ($origem === '' || strtolower($origem) === 'null' || preg_match('#^https://#i', $origem) !== 1) {
        return '';
    }
    return webhook_dominio_normalizar($origem);
}

function webhook_cors_valor(array $db): string
{
    if (!webhook_origem_autorizada($db)) {
        return '';
    }
    $host = webhook_host_requisicao();
    if ($host === '' || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $host) !== 1) {
        return '';
    }
    return 'https://' . $host;
}

function webhook_cors_autorizada(array $db): void
{
    $origem = webhook_cors_valor($db);
    if ($origem === '') {
        return;
    }
    header('Access-Control-Allow-Origin: ' . $origem);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}

function webhook_origem_autorizada(array $db): bool
{
    $host = webhook_host_requisicao();
    if ($host === '') {
        return false;
    }
    foreach (webhook_dominios($db) as $item) {
        if (hash_equals((string) $item['host'], $host)) {
            return true;
        }
    }
    return false;
}

function webhook_dados_limpos(array $data): array
{
    $saida = [];
    foreach ($data as $chave => $valor) {
        if (count($saida) >= 40) {
            break;
        }
        $nome = strtolower(clip((string) $chave, 40));
        if ($nome === '' || !preg_match('/^[a-z0-9_.-]{1,40}$/', $nome)) {
            continue;
        }
        if (in_array($nome, ['senha', 'password', 'token', 'secret', 'authorization', 'csrf'], true)) {
            continue;
        }
        if (is_array($valor)) {
            $valor = json_encode($valor, JSON_UNESCAPED_UNICODE);
        }
        if (!is_scalar($valor)) {
            continue;
        }
        $limite = $nome === 'trajetos' ? 8000 : 500;
        $saida[$nome] = clip(trim((string) $valor), $limite);
    }
    return $saida;
}

function webhook_data_iso(string $bruta): string
{
    $bruta = trim($bruta);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $bruta)) {
        return $bruta;
    }
    if (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})$/', $bruta, $m)) {
        $dia = (int) $m[1];
        $mes = (int) $m[2];
        $ano = (int) $m[3];
        if (checkdate($mes, $dia, $ano)) {
            return sprintf('%04d-%02d-%02d', $ano, $mes, $dia);
        }
    }
    return '';
}

function webhook_hora(string $bruta): string
{
    if (preg_match('/^(\d{1,2})[:h](\d{2})/', trim($bruta), $m)) {
        $h = (int) $m[1];
        $i = (int) $m[2];
        if ($h >= 0 && $h <= 23 && $i >= 0 && $i <= 59) {
            return sprintf('%02d:%02d', $h, $i);
        }
    }
    return '';
}

function solicitacao_como_reserva(array $row): array
{
    $dados = is_array($row['dados'] ?? null) ? $row['dados'] : [];
    $pegar = static function (array $src, array $chaves): string {
        foreach ($chaves as $chave) {
            if (isset($src[$chave]) && trim((string) $src[$chave]) !== '') {
                return trim((string) $src[$chave]);
            }
        }
        return '';
    };
    $tipoBruto = strtolower($pegar($dados, ['tipo', 'type']) ?: (string) ($row['tipo'] ?? 'ida'));
    $tipo = match ($tipoBruto) {
        'hora', 'por hora', 'por_hora' => 'hora',
        'trajetos', 'multi' => 'trajetos',
        'ida_volta', 'ida e volta', 'idavolta' => 'ida_volta',
        default => 'ida',
    };
    $data = webhook_data_iso((string) ($row['data'] ?? ''));
    if ($data === '') {
        $data = webhook_data_iso($pegar($dados, ['data', 'date']));
    }
    $hora = webhook_hora((string) ($row['hora'] ?? ''));
    if ($hora === '') {
        $hora = webhook_hora($pegar($dados, ['hora', 'time']));
    }
    $pax = (int) $pegar($dados, ['pax', 'passageiros', 'pessoas']);
    $cat = strtoupper($pegar($dados, ['categoria']));
    if (!in_array($cat, array_keys(categorias_veiculo()), true)) {
        $cat = '';
    }
    $obsExtra = $pegar($dados, ['obs', 'mensagem', 'message', 'observacao', 'observacoes']);
    $obs = trim('Solicitação #' . (int) ($row['id'] ?? 0) . ($obsExtra !== '' ? "\n" . $obsExtra : ''));
    return [
        'cliente' => (string) ($row['cliente'] ?? ''),
        'telefone' => (string) ($row['telefone'] ?? ''),
        'email' => (string) ($row['email'] ?? ''),
        'documento' => $pegar($dados, ['documento', 'cpf', 'cnpj', 'doc']),
        'origem' => (string) ($row['origem'] ?? ''),
        'destino' => (string) ($row['destino'] ?? ''),
        'data' => $data,
        'hora' => $hora,
        'pax' => $pax > 0 ? min(40, $pax) : 1,
        'valor' => (float) ($row['valor'] ?? 0),
        'tipo' => $tipo,
        'categoria' => $cat,
        'obs' => $obs,
        'cupom' => $pegar($dados, ['cupom', 'coupon']),
        'volta_embarque' => $pegar($dados, ['volta_embarque', 'volta_origem', 'return_pickup']),
        'volta_desembarque' => $pegar($dados, ['volta_desembarque', 'volta_destino', 'return_dropoff']),
        'data_volta' => webhook_data_iso($pegar($dados, ['data_volta', 'return_date'])),
        'hora_volta' => webhook_hora($pegar($dados, ['hora_volta', 'return_time'])),
        'pax_volta' => max(0, (int) $pegar($dados, ['pax_volta'])),
        'obs_volta' => $pegar($dados, ['obs_volta']),
        'qtd_horas' => $pegar($dados, ['qtd_horas', 'horas']),
        'trajetos' => webhook_trajetos($dados),
    ];
}

/** @return list<array{embarque:string,desembarque:string,data:string,hora:string,pax:int}> */
function webhook_trajetos(array $dados): array
{
    $bruto = $dados['trajetos'] ?? '';
    if (is_string($bruto)) {
        $dec = json_decode($bruto, true);
        $bruto = is_array($dec) ? $dec : [];
    }
    if (!is_array($bruto)) {
        return [];
    }
    $saida = [];
    foreach ($bruto as $trecho) {
        if (!is_array($trecho) || count($saida) >= 12) {
            continue;
        }
        $embarque = clip(trim((string) ($trecho['embarque'] ?? $trecho['origem'] ?? '')), 180);
        $desembarque = clip(trim((string) ($trecho['desembarque'] ?? $trecho['destino'] ?? '')), 180);
        $data = webhook_data_iso((string) ($trecho['data'] ?? ''));
        if ($embarque === '' || $desembarque === '' || $data === '') {
            continue;
        }
        $saida[] = [
            'embarque' => $embarque,
            'desembarque' => $desembarque,
            'data' => $data,
            'hora' => webhook_hora((string) ($trecho['hora'] ?? '')) ?: '00:00',
            'pax' => max(1, min(40, (int) ($trecho['pax'] ?? 1))),
        ];
    }
    return $saida;
}

/** Contrato público do webhook de reservas: todos os campos de cada categoria. */
function webhook_contrato(): array
{
    $comum = [
        ['cliente', 'Sim', 'Nome do passageiro ou da empresa. Também aceita nome ou name.'],
        ['telefone', 'Não', 'WhatsApp ou telefone. Também aceita phone ou whatsapp.'],
        ['email', 'Não', 'E-mail do contratante.'],
        ['documento', 'Não', 'CPF ou CNPJ. Também aceita cpf, cnpj ou doc.'],
        ['tipo', 'Sim', 'ida, ida_volta, trajetos ou hora. Sem este campo o sistema trata como ida.'],
        ['data', 'Não', 'Data da ida, no formato AAAA-MM-DD ou DD/MM/AAAA. Também aceita date.'],
        ['hora', 'Não', 'Hora da ida, HH:MM. Também aceita time.'],
        ['pax', 'Não', 'Passageiros, de 1 a 40. Também aceita passageiros ou pessoas.'],
        ['valor', 'Não', 'Valor cobrado do cliente, com ponto ou vírgula. Também aceita value.'],
        ['categoria', 'Não', 'VAN, MIC.VAN, 07LUG., MINIVAN, SED, HAT ou ONIBUS.'],
        ['obs', 'Não', 'Observação livre. Também aceita mensagem, message ou observacao.'],
        ['cupom', 'Não', 'Cupom, se houver.'],
    ];
    return [
        'envio' => 'POST com JSON. O domínio do site precisa estar autorizado em Configurações. Abrir a URL no navegador (GET) devolve este contrato, sem gravar nada.',
        'comum' => $comum,
        'categorias' => [
            [
                'id' => 'ida',
                'titulo' => 'Ida',
                'resumo' => 'Um embarque e um desembarque.',
                'campos' => [
                    ['origem', 'Sim', 'Endereço completo de embarque. Também aceita pickup.'],
                    ['destino', 'Sim', 'Endereço completo de desembarque. Também aceita dropoff.'],
                ],
                'exemplo' => [
                    'tipo' => 'ida',
                    'cliente' => 'Paulo Henrique',
                    'telefone' => '48988222534',
                    'email' => 'financeiroflnsc@gmail.com',
                    'documento' => '00000000000',
                    'origem' => 'Aeroporto de Florianópolis',
                    'destino' => 'Hotel Porto Sol',
                    'data' => '2026-11-22',
                    'hora' => '14:30',
                    'pax' => 2,
                    'valor' => '210.90',
                    'categoria' => 'SED',
                    'obs' => 'Voo G3 1234',
                ],
            ],
            [
                'id' => 'ida_volta',
                'titulo' => 'Ida e volta',
                'resumo' => 'A ida usa origem, destino, data e hora. A volta usa os campos próprios.',
                'campos' => [
                    ['origem', 'Sim', 'Embarque da ida.'],
                    ['destino', 'Sim', 'Desembarque da ida.'],
                    ['volta_embarque', 'Não', 'Embarque da volta. Também aceita return_pickup.'],
                    ['volta_desembarque', 'Não', 'Desembarque da volta. Também aceita return_dropoff.'],
                    ['data_volta', 'Não', 'Data da volta. Também aceita return_date.'],
                    ['hora_volta', 'Não', 'Hora da volta. Também aceita return_time.'],
                    ['pax_volta', 'Não', 'Passageiros da volta.'],
                    ['obs_volta', 'Não', 'Observação só da volta.'],
                ],
                'exemplo' => [
                    'tipo' => 'ida_volta',
                    'cliente' => 'MZ Turismo',
                    'origem' => 'Aeroporto de Florianópolis',
                    'destino' => 'Jurerê Beach Village',
                    'data' => '2026-11-22',
                    'hora' => '10:00',
                    'volta_embarque' => 'Jurerê Beach Village',
                    'volta_desembarque' => 'Aeroporto de Florianópolis',
                    'data_volta' => '2026-11-28',
                    'hora_volta' => '16:40',
                    'pax' => 3,
                    'pax_volta' => 3,
                    'valor' => '420.00',
                    'categoria' => 'VAN',
                ],
            ],
            [
                'id' => 'trajetos',
                'titulo' => 'Vários trajetos',
                'resumo' => 'Pelo menos dois trechos. origem e destino podem ficar de fora: o sistema usa o primeiro trecho.',
                'campos' => [
                    ['trajetos', 'Sim', 'Lista. Cada item precisa de embarque, desembarque e data. Hora e pax são opcionais.'],
                ],
                'exemplo' => [
                    'tipo' => 'trajetos',
                    'cliente' => 'Grupo Serra',
                    'valor' => '640.00',
                    'categoria' => 'VAN',
                    'trajetos' => [
                        ['embarque' => 'Aeroporto de Florianópolis', 'desembarque' => 'Hotel Porto Sol', 'data' => '2026-11-22', 'hora' => '09:00', 'pax' => 4],
                        ['embarque' => 'Hotel Porto Sol', 'desembarque' => 'Praia dos Ingleses', 'data' => '2026-11-23', 'hora' => '08:30', 'pax' => 4],
                    ],
                ],
            ],
            [
                'id' => 'hora',
                'titulo' => 'Por hora',
                'resumo' => 'O início vai em origem (ou inicio). O encerramento vai em destino (ou encerramento).',
                'campos' => [
                    ['origem', 'Sim', 'Endereço de início. Também aceita inicio.'],
                    ['destino', 'Não', 'Endereço de encerramento. Também aceita encerramento. Se vier vazio, repete o início.'],
                    ['qtd_horas', 'Não', 'Quantidade de horas contratadas. Também aceita horas.'],
                    ['obs', 'Não', 'Roteiro do dia, paradas e horários.'],
                ],
                'exemplo' => [
                    'tipo' => 'hora',
                    'cliente' => 'Ana Souza',
                    'origem' => 'Hotel Maria do Mar',
                    'destino' => 'Aeroporto de Florianópolis',
                    'data' => '2026-11-22',
                    'hora' => '08:00',
                    'qtd_horas' => '4',
                    'pax' => 2,
                    'valor' => '480.00',
                    'categoria' => 'SED',
                    'obs' => 'Parada no centro às 10h',
                ],
            ],
        ],
    ];
}

function solicitacao_linhas(array $row): array
{
    $rotulos = [
        'id' => 'Número',
        'criado_em' => 'Recebida em',
        'cliente' => 'Cliente',
        'telefone' => 'Telefone',
        'email' => 'E-mail',
        'origem' => 'Embarque',
        'destino' => 'Desembarque',
        'data' => 'Data',
        'hora' => 'Hora',
        'valor' => 'Valor',
        'tipo' => 'Tipo',
    ];
    $linhas = [];
    foreach ($rotulos as $chave => $rotulo) {
        if (!array_key_exists($chave, $row) || is_array($row[$chave])) {
            continue;
        }
        $texto = trim((string) $row[$chave]);
        if ($chave === 'valor' && $texto !== '') {
            $texto = brl((float) $texto);
        }
        $linhas[] = [$rotulo, $texto !== '' ? $texto : '—'];
    }
    return $linhas;
}

function handle_public_hook(string $secret): never
{
    $db = load_db();
    chat_store_garantir($db);
    header('Content-Type: application/json; charset=utf-8');
    if (($db['chat']['secret'] ?? '') !== '' && hash_equals((string) $db['chat']['secret'], $secret)) {
        $raw = file_get_contents('php://input') ?: '';
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $data = $_POST;
        }
        chat_webhook_recebido(is_array($data) ? $data : []);
        echo '{"ok":true}';
        exit;
    }
    $auto = null;
    foreach ($db['automacoes'] as $row) {
        if (($row['secret'] ?? '') !== '' && hash_equals((string) $row['secret'], $secret)) {
            $auto = $row;
            break;
        }
    }
    if ($auto === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'erro' => 'Webhook não encontrado.']);
        exit;
    }
    if (empty($auto['ativo'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Automação inativa.']);
        exit;
    }
    $raw = file_get_contents('php://input') ?: '';
    if (strlen($raw) > 65536) {
        http_response_code(413);
        echo json_encode(['ok' => false, 'erro' => 'Pedido grande demais.']);
        exit;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        $data = $_POST;
    }
    $pick = static function (array $src, array $keys): string {
        foreach ($keys as $key) {
            if (isset($src[$key]) && trim((string) $src[$key]) !== '') {
                return clip((string) $src[$key], 180);
            }
        }
        return '';
    };
    $tipoHook = (string) ($auto['tipo_hook'] ?? 'Transfer Executivo');
    if ($tipoHook === 'Motorista') {
        if (!webhook_origem_autorizada($db)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'erro' => 'Origem não autorizada.']);
            exit;
        }
        if (!fln_ritmo('hook_motorista', 20, 600)) {
            http_response_code(429);
            header('Retry-After: 60');
            echo json_encode(['ok' => false, 'erro' => 'Muitos pedidos agora. Espere um instante.']);
            exit;
        }
        webhook_cors_autorizada($db);
        $nome = $pick($data, ['nome', 'name']);
        $telefone = $pick($data, ['telefone', 'phone', 'whatsapp']);
        if ($nome === '' || $telefone === '') {
            http_response_code(422);
            echo json_encode(['ok' => false, 'erro' => 'Informe nome e telefone.']);
            exit;
        }
        $registro = [
            'nome' => $nome,
            'telefone' => $telefone,
            'email' => $pick($data, ['email', 'e-mail']),
            'cidade' => $pick($data, ['cidade', 'city']),
            'cnh' => $pick($data, ['cnh']),
            'cpf' => $pick($data, ['cpf', 'documento']),
            'categoria' => 'B',
            'parceria' => $pick($data, ['parceria', 'tipo']) ?: 'proprio',
            'veiculo_modelo' => $pick($data, ['veiculo_modelo', 'modelo', 'veiculo']),
            'veiculo_placa' => mb_strtoupper($pick($data, ['veiculo_placa', 'placa'])),
            'veiculo_ano' => $pick($data, ['veiculo_ano', 'ano']),
            'veiculo_cor' => $pick($data, ['veiculo_cor', 'cor']),
            'veiculo_lugares' => (int) $pick($data, ['veiculo_lugares', 'lugares']),
            'reuniao_pref' => $pick($data, ['reuniao_pref', 'reuniao', 'horario']),
            'mensagem' => $pick($data, ['mensagem', 'message', 'obs']),
            'origem' => 'webhook',
            'status' => 'nova',
            'criado_em' => today()->format('Y-m-d'),
        ];
        $id = hook_gravar('mot_solic', $registro);
        echo json_encode(['ok' => true, 'id' => $id]);
        exit;
    }
    $metodo = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($metodo === 'OPTIONS') {
        if (!webhook_origem_autorizada($db)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'erro' => 'Origem não autorizada.']);
            exit;
        }
        webhook_cors_autorizada($db);
        http_response_code(204);
        exit;
    }
    if ($metodo === 'GET') {
        echo json_encode(['ok' => true, 'contrato' => webhook_contrato()], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }
    if ($metodo !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'erro' => 'Envie a solicitação com POST.']);
        exit;
    }
    if (!webhook_origem_autorizada($db)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Origem não autorizada.']);
        exit;
    }
    if (!fln_ritmo('hook_reserva', 30, 600)) {
        http_response_code(429);
        header('Retry-After: 60');
        echo json_encode(['ok' => false, 'erro' => 'Muitos pedidos agora. Espere um instante.']);
        exit;
    }
    webhook_cors_autorizada($db);
    $cliente = $pick($data, ['cliente', 'nome', 'name']);
    $tipoBruto = strtolower($pick($data, ['tipo', 'type']) ?: 'ida');
    $tipoHookViagem = match ($tipoBruto) {
        'hora', 'por hora', 'por_hora' => 'hora',
        'trajetos', 'multi' => 'trajetos',
        'ida_volta', 'ida e volta', 'idavolta' => 'ida_volta',
        default => 'ida',
    };
    $origem = $pick($data, ['origem', 'pickup', 'inicio']);
    $destino = $pick($data, ['destino', 'dropoff', 'encerramento']);
    $trajetosHook = webhook_trajetos(['trajetos' => $data['trajetos'] ?? '']);
    if ($tipoHookViagem === 'trajetos' && $trajetosHook !== []) {
        $origem = $origem !== '' ? $origem : $trajetosHook[0]['embarque'];
        $destino = $destino !== '' ? $destino : $trajetosHook[0]['desembarque'];
    }
    if ($tipoHookViagem === 'hora' && $destino === '') {
        $destino = $origem;
    }
    if ($cliente === '' || $origem === '' || $destino === '') {
        http_response_code(422);
        echo json_encode(['ok' => false, 'erro' => 'Informe cliente, origem e destino. Em trajetos, envie a lista trajetos.']);
        exit;
    }
    if (is_array($data['trajetos'] ?? null)) {
        $data['trajetos'] = json_encode($trajetosHook, JSON_UNESCAPED_UNICODE);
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
        'tipo' => $tipoHookViagem,
        'criado_em' => today()->format('Y-m-d H:i'),
        'dados' => webhook_dados_limpos(is_array($data) ? $data : []),
    ];
    $id = hook_gravar('inbox', $registro);
    echo json_encode(['ok' => true, 'id' => $id]);
    exit;
}

function hook_gravar(string $lista, array $registro): int
{
    try {
        return (int) com_db('webhook_' . $lista, static function (array &$db) use ($lista, $registro): int {
            $registro = ['id' => $db['seq'][$lista]++] + $registro;
            $db[$lista][] = $registro;
            if ($lista === 'inbox') {
                aviso_solicitacao($db, $registro);
            }
            return (int) $registro['id'];
        });
    } catch (Throwable $e) {
        error_log('fln hook: ' . $e->getMessage());
        http_response_code(503);
        echo json_encode(['ok' => false, 'erro' => 'Não foi possível gravar agora. Tente de novo.']);
        exit;
    }
}

function contrato_textos_padrao(): array
{
    return [
        'contrato_modelo' => "1. DAS PARTES\n1.1. O presente contrato é celebrado entre as partes abaixo qualificadas.\n1.2. O CONTRATANTE declara ter conhecimento de todas as condições do serviço contratado.\n\n2. DO SERVIÇO\n2.1. O serviço de transfer será realizado conforme trajeto, data e horário especificados neste instrumento.\n2.2. O veículo será disponibilizado com motorista profissional habilitado.\n2.3. O serviço inclui busca e transporte do grupo até o destino indicado.\n\n3. DO VALOR\n3.1. O valor do serviço será aquele especificado neste contrato.\n3.2. O pagamento deverá ser efetuado na forma acordada entre as partes.",
        'contrato_cancelamento' => "POLÍTICA DE CANCELAMENTO\n- Cancelamentos com mais de 72 horas de antecedência: reembolso integral.\n- Cancelamentos entre 48 e 72 horas: reembolso de 50%.\n- Cancelamentos com menos de 48 horas: sem reembolso.\n- No-show (não comparecimento): sem reembolso.\nA empresa reserva-se o direito de cancelar o serviço em casos de força maior, oferecendo reagendamento ou reembolso integral.",
        'contrato_clausulas' => "CLÁUSULAS ADICIONAIS\n8.1. Este contrato é regido pelas leis da República Federativa do Brasil.\n8.2. Fica eleito o foro da comarca local para dirimir quaisquer dúvidas oriundas deste contrato.\n8.3. As partes declaram ter lido e concordado com todos os termos deste contrato.\n8.4. Alterações de trajeto durante o serviço poderão acarretar cobrança adicional.\n8.5. É proibido o consumo de bebidas alcoólicas e alimentos que possam danificar o veículo.",
    ];
}

function operation_seed(): array
{
    $contrato = contrato_textos_padrao();
    $contratoModelo = $contrato['contrato_modelo'];
    $contratoCancela = $contrato['contrato_cancelamento'];
    $contratoClausulas = $contrato['contrato_clausulas'];

    $db = [
        'schema' => 2,
        'seq' => [
            'transfer' => 3784,
            'lancamento' => 1,
            'motorista' => 6,
            'cliente' => 7,
            'veiculo' => 1,
            'grupo' => 1,
            'nota' => 2,
            'mot_solic' => 1,
            'mensagem' => 1,
            'zona' => 1,
            'fatura' => 1,
            'contrato' => 1,
            'automacao' => 3,
            'inbox' => 1,
            'campanha' => 1,
        ],
        'settings' => [
            'nome' => 'Transfer FLN',
            'razao' => 'Fln Transfer Executivo e Turismo',
            'cnpj' => '41.581.147/0001-08',
            'telefone' => '(48) 98822-2934',
            'whatsapp' => '(48) 98822-2934',
            'email' => 'flnexecutivoads@gmail.com',
            'cidade' => 'Florianópolis',
            'uf' => 'SC',
            'endereco' => 'Servidão Estação Lua Clara, Rio Vermelho, Florianópolis - SC, 88060',
            'rep_legal' => 'Matheus Brum',
            'pix' => 'flnexecutivoads@gmail.com',
            'pix_cidade' => 'Florianópolis',
            'dono_nome' => 'Matheus Brum',
            'dono_email' => 'matheusbrumds@gmail.com',
            'dono_telefone' => '(48) 99967-2557',
            'pagbank_token' => '',
            'pagbank_ativo' => false,
            'antecedencia' => '2',
            'intervalo_motorista' => '120',
            'modo_simples' => false,
            'ia_voz_ativa' => false,
            'usuario' => 'admin',
            'senha' => 'admin123',
            'verificacao_2fa' => false,
            'totp_secret' => '',
            'totp_confirmado' => false,
            'notif_reserva' => true,
            'notif_solicitacao' => true,
            'notif_cancelamento' => true,
            'notif_status' => false,
            'notif_som' => true,
            'notif_vibrar' => true,
            'uazapi_admin_token' => '',
            'uazapi_create_url' => '',
            'uazapi_url' => '',
            'uazapi_token' => '',
            'uazapi_instance_name' => '',
            'whatsapp_ativo' => true,
            'logo' => '',
            'logo_lateral' => '',
            'favicon' => '',
            'assinatura' => '',
            'assinatura_nome' => 'Matheus Brum',
            'comp_principal' => "Fln Transfer Executivo e Turismo\nCNPJ 41.581.147/0001-08\nServidão Estação Lua Clara, Rio Vermelho, Florianópolis - SC\nTel +55 48 98822-2934 · flnexecutivoads@gmail.com\nRep. legal: Matheus Brum",
            'comp_rodape' => 'Obrigado por viajar com a Fln Transfer Executivo e Turismo. Guarde este comprovante.',
            'contrato_pdf' => true,
            'contrato_modelo' => $contratoModelo,
            'contrato_cancelamento' => $contratoCancela,
            'contrato_clausulas' => $contratoClausulas,
            'wa_status' => 'desconectado',
            'wa_instance_status' => 'disconnected',
            'wa_qr' => '',
            'wa_paircode' => '',
            'wa_request_id' => '',
            'wa_profile_name' => '',
            'wa_erro' => '',
            'chat_ignorar_grupos' => true,
            'chat_ia_ativa' => true,
            'wa_mostrar_digitando' => true,
            'wa_online_ativo' => true,
            'wa_online_inicio' => '06:00',
            'wa_online_fim' => '22:00',
            'wa_avaliacao_auto' => true,
            'chat_ia_parar' => 'parar',
            'chat_ia_parar_min' => 30,
            'chat_ia_pausar_manual' => 5,
            'chat_openai_key' => '',
            'atendente_nome' => 'Matheus Brum',
            'atendente_fone' => '(48) 99967-2557',
        ],
        'atendimento' => ['por_fone' => []],
        'veiculos' => [],
        'motoristas' => [
            ['id' => 1, 'nome' => 'Fábio Luiz de Oliveira', 'cpf' => '810.877.930-01', 'telefone' => '(47) 98463-0303', 'cnh' => 'SC3019281', 'categoria' => 'D', 'cidade' => 'Florianópolis', 'uf' => 'SC', 'status' => 'ativo', 'usuario' => 'fabio.oliveira', 'senha' => 'floripa2001', 'criado_em' => '2026-10-25'],
            ['id' => 2, 'nome' => 'Felipe Goulart', 'cpf' => '064.462.899-17', 'telefone' => '(47) 99125-7643', 'cnh' => '', 'categoria' => 'B', 'cidade' => 'Balneário Camboriú', 'uf' => 'SC', 'status' => 'ativo', 'usuario' => 'felipe.goulart', 'senha' => '', 'criado_em' => '2026-10-24'],
            ['id' => 3, 'nome' => 'Marcelo José Coelho', 'cpf' => '005.461.849-52', 'telefone' => '(48) 98803-0714', 'cnh' => 'SC4481200', 'categoria' => 'B', 'cidade' => 'São José', 'uf' => 'SC', 'status' => 'ativo', 'usuario' => 'marcelo.coelho', 'senha' => 'floripa2003', 'criado_em' => '2026-10-21'],
            ['id' => 4, 'nome' => 'Ricardo Nunes', 'cpf' => '392.110.609-00', 'telefone' => '(48) 98800-1001', 'cnh' => 'SC1000001', 'categoria' => 'D', 'cidade' => 'Florianópolis', 'uf' => 'SC', 'status' => 'ativo', 'usuario' => 'ricardo.nunes', 'senha' => 'floripa1001', 'criado_em' => '2026-10-20'],
            ['id' => 5, 'nome' => 'Marina Costa', 'cpf' => '281.554.908-61', 'telefone' => '(47) 98800-1002', 'cnh' => 'SC1000002', 'categoria' => 'B', 'cidade' => 'Itajaí', 'uf' => 'SC', 'status' => 'ativo', 'usuario' => 'marina.costa', 'senha' => 'floripa1002', 'criado_em' => '2026-10-18'],
        ],
        'clientes' => [
            ['id' => 1, 'nome' => 'Paulo Henrique Correa de Macedo', 'tipo' => 'PF', 'email' => 'naoinformado7@gmail.com', 'telefone' => '(51) 99288-7593', 'documento' => '392.110.609-00', 'cidade' => 'Florianópolis', 'uf' => 'SC', 'empresa' => '', 'endereco' => ''],
            ['id' => 2, 'nome' => 'MZ', 'tipo' => 'PJ', 'email' => 'sememail@gmail.com', 'telefone' => '(48) 99999-0000', 'documento' => '45.827.819/0001-08', 'cidade' => 'Florianópolis', 'uf' => 'SC', 'empresa' => 'MZ Turismo', 'endereco' => 'Centro, Florianópolis - SC'],
            ['id' => 3, 'nome' => 'Alejandra Soto Barría', 'tipo' => 'PF', 'email' => 'naoinformado7@gmail.com', 'telefone' => '(56) 9 6812-0107', 'documento' => '', 'cidade' => '', 'uf' => '', 'empresa' => '', 'endereco' => ''],
            ['id' => 4, 'nome' => 'Alex Britto', 'tipo' => 'PF', 'email' => 'naoinformado7@gmail.com', 'telefone' => '', 'documento' => '', 'cidade' => 'Florianópolis', 'uf' => 'SC', 'empresa' => '', 'endereco' => ''],
            ['id' => 5, 'nome' => 'Ana Carolina Carvalho de Farias', 'tipo' => 'PF', 'email' => 'naoinformado7@gmail.com', 'telefone' => '(49) 9923-7751', 'documento' => '123.456.789-00', 'cidade' => 'Florianópolis', 'uf' => 'SC', 'empresa' => '', 'endereco' => 'Canasvieiras, Florianópolis - SC'],
            ['id' => 6, 'nome' => 'Felipe Goulart', 'tipo' => 'PF', 'email' => 'felipe.goulart@email.com', 'telefone' => '(47) 99125-7643', 'documento' => '064.462.899-17', 'cidade' => 'Balneário Camboriú', 'uf' => 'SC', 'empresa' => '', 'endereco' => ''],
        ],
        'transfers' => [],
        'lixo_reservas' => [],
        'lancamentos' => [],
        'grupos' => [],
        'notas' => [
            ['id' => 1, 'titulo' => 'Embarque no aeroporto', 'texto' => 'Conferir o voo e aguardar o passageiro no desembarque de Florianópolis.', 'criado_em' => '2026-10-26 09:10'],
        ],
        'mot_solic' => [],
        'inbox' => [],
        'mensagens' => [],
        'zonas' => [],
        'whatsapp_envios' => [],
        'campanhas' => [],
        'automacoes' => [
            ['id' => 1, 'nome' => 'Site da frota', 'tipo_hook' => 'Transfer Executivo', 'secret' => 'flnsitehook0001', 'ativo' => false],
            ['id' => 2, 'nome' => 'Operação', 'tipo_hook' => 'Transfer Executivo', 'secret' => 'flnoperacao0002', 'ativo' => true],
            ['id' => 'confirmacao', 'titulo' => 'Enviar confirmação ao reservar', 'descricao' => 'Registra a mensagem de confirmação quando uma solicitação vira reserva.', 'ativo' => true],
            ['id' => 'lembrete', 'titulo' => 'Lembrete 24 horas antes', 'descricao' => 'Agenda um lembrete para o dia anterior à viagem.', 'ativo' => true],
            ['id' => 'caminho', 'titulo' => 'Aviso de motorista a caminho', 'descricao' => 'Registra o aviso quando a viagem entra em andamento.', 'ativo' => false],
            ['id' => 'resumo', 'titulo' => 'Resumo diário de métricas', 'descricao' => 'O painel de métricas recarrega sozinho a cada 60 segundos.', 'ativo' => true],
            ['id' => 'whatsapp_criacao', 'titulo' => 'WhatsApp ao motorista ao criar reserva', 'descricao' => 'Assim que a reserva é criada, envia o card (ciência / PDF / atendente) a todos os motoristas daquela reserva. Cliente só no Comunicar manual.', 'ativo' => true],
            ['id' => 'whatsapp_d1', 'titulo' => 'WhatsApp ao motorista, 1 dia antes', 'descricao' => 'Envia o agendamento pelo WhatsApp (UAZAPI) no dia anterior à viagem.', 'ativo' => true],
            ['id' => 'whatsapp_dia', 'titulo' => 'WhatsApp ao motorista, no dia', 'descricao' => 'Envia o agendamento pelo WhatsApp (UAZAPI) no dia da viagem.', 'ativo' => true],
        ],
        'templates' => [
            ['id' => 'confirmacao', 'titulo' => 'Confirmação de embarque', 'texto' => 'Olá {cliente}, sua viagem {codigo} está confirmada para {data} às {hora}. Origem: {origem}. Destino: {destino}. Valor {valor}.'],
            ['id' => 'lembrete', 'titulo' => 'Lembrete da viagem', 'texto' => 'Olá {cliente}, lembrete da viagem {codigo} em {data} às {hora}. Saída de {origem} com destino a {destino}.'],
            ['id' => 'caminho', 'titulo' => 'Motorista a caminho', 'texto' => 'Olá {cliente}, o motorista {motorista} está a caminho do embarque em {origem}. Viagem {codigo}.'],
            ['id' => 'mot_d1', 'titulo' => 'Agenda do motorista — véspera', 'texto' => 'Olá {motorista}, amanhã você tem a viagem {codigo} às {hora}. Cliente: {cliente}. Origem: {origem}. Destino: {destino}.'],
            ['id' => 'mot_dia', 'titulo' => 'Agenda do motorista — no dia', 'texto' => 'Olá {motorista}, hoje você tem a viagem {codigo} às {hora}. Cliente: {cliente}. Embarque em {origem}, destino {destino}.'],
        ],
    ];

    $specs = [
        [3783, 1, 'ida', '2026-11-07', '10:30', '', '', 'Aeroporto de Florianópolis', 'Costão do Santinho Resort', 330.00, 'pendente', null, false, false, 0, '2026-10-26'],
        [3782, 2, 'ida', '2026-10-27', '14:10', '', '', 'FLN - Aeroporto Hercílio Luz', 'Jurerê Internacional', 102.70, 'pendente', null, true, false, 0, '2026-10-26'],
        [3781, 4, 'ida', '2026-10-27', '08:40', '', '', 'Canasvieiras', 'Aeroporto Hercílio Luz', 126.60, 'concluida', 1, false, true, 90, '2026-10-26'],
        [3780, 2, 'ida_volta', '2026-10-27', '07:15', '18:40', '', 'Centro de Florianópolis', 'Ingleses', 180.00, 'pendente', 3, false, false, 0, '2026-10-25'],
        [3779, 1, 'ida', '2026-10-26', '09:20', '', '', 'Aeroporto Hercílio Luz', 'Costão do Santinho Resort', 330.00, 'pendente', null, true, false, 0, '2026-10-20'],
        [3778, 2, 'ida', '2026-10-26', '16:00', '', '', 'FLN - Aeroporto Hercílio Luz', 'Jurerê Internacional', 102.70, 'pendente', null, true, false, 0, '2026-10-20'],
        [3777, 5, 'volta', '2026-10-25', '19:10', '', '', 'Costão do Santinho Resort', 'FLN - Aeroporto Hercílio Luz', 102.70, 'concluida', 3, true, false, 90, '2026-10-18'],
        [3776, 6, 'ida', '2026-10-20', '11:00', '', '', 'Hotel Mercure', 'Aeroporto Hercílio Luz', 140.00, 'reserva', 4, false, false, 0, '2026-10-15'],
        [3775, 2, 'ida', '2026-10-14', '08:30', '', '', 'Centro de Florianópolis', 'Aeroporto Hercílio Luz', 126.60, 'pendente', null, true, false, 0, '2026-10-10'],
        [3774, 1, 'ida_volta', '2026-10-08', '06:50', '17:20', '', 'Ingleses', 'FLN - Aeroporto Hercílio Luz', 150.00, 'pendente', null, true, false, 0, '2026-10-02'],
        [3773, 2, 'ida', '2026-10-07', '09:00', '', '', 'FLN - Aeroporto Hercílio Luz', 'Canasvieiras', 126.60, 'andamento', 1, true, false, 0, '2026-10-01'],
        [3772, 4, 'ida', '2026-10-06', '13:40', '', '', 'Aeroporto Hercílio Luz', 'Jurerê Internacional', 180.00, 'pendente', null, false, false, 0, '2026-09-30'],
        [3771, 2, 'ida_volta', '2026-10-05', '08:00', '19:00', '', 'Centro de Florianópolis', 'Ingleses', 200.00, 'concluida', 1, true, true, 80, '2026-09-28'],
        [3770, 5, 'ida', '2026-10-04', '15:10', '', '', 'Canasvieiras', 'Centro de Florianópolis', 99.30, 'pendente', null, false, false, 0, '2026-09-28'],
        [3769, 6, 'ida', '2026-09-18', '16:40', '', '', 'Rua Felipe Schmidt, 100, Centro, Florianópolis', 'Aeroporto Hercílio Luz', 160.00, 'concluida', 5, true, true, 70, '2026-09-10'],
        [3768, 6, 'ida', '2026-08-12', '16:40', '', '', 'Rua Bernardo Turnes Neto, Palhoça - SC', 'Aeroporto Hercílio Luz', 180.00, 'concluida', 4, true, true, 0, '2026-08-01'],
        [3767, 1, 'ida', '2026-05-17', '09:15', '', '', 'Rua Pedro Pinto Felipe, 87, Balneário Camboriú', 'Aeroporto Hercílio Luz', 90.00, 'concluida', 5, true, true, 0, '2026-05-10'],
    ];
    foreach ($specs as $s) {
        [$id, $cid, $tipo, $data, $hora, $horaVolta, $dataVolta, $origem, $destino, $valor, $status, $mot, $fat, $pago, $repasse, $criado] = $s;
        $cliente = $db['clientes'][$cid - 1];
        $trip = blank_trip($id);
        $trip['cliente_id'] = $cid;
        $trip['cliente'] = $cliente['nome'];
        $trip['telefone'] = $cliente['telefone'];
        $trip['email'] = $cliente['email'];
        $trip['tipo'] = $tipo;
        $trip['origem'] = $origem;
        $trip['destino'] = $destino;
        $trip['data'] = $data;
        $trip['hora'] = $hora;
        $trip['hora_volta'] = $horaVolta;
        $trip['data_volta'] = $tipo === 'ida_volta' ? ($dataVolta !== '' ? $dataVolta : $data) : '';
        $trip['valor'] = $valor;
        $trip['status'] = $status;
        $trip['motorista_id'] = $mot;
        $trip['faturado'] = $fat;
        $trip['faturado_em'] = $fat ? $criado : null;
        $trip['pago'] = $pago;
        $trip['pago_em'] = $pago ? $data : null;
        $trip['meio'] = $pago ? 'pix' : '';
        $trip['repasse'] = $repasse;
        $trip['criado_em'] = $criado;
        $trip['no_funil'] = true;
        $db['transfers'][] = $trip;
    }
    foreach ($db['transfers'] as $trip) {
        sync_trip_finance($db, (int) $trip['id']);
    }
    return $db;
}
