<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

/**
 * Arquivo: includes/rastreio.php
 * Liga com: traccar.php, store_rpc, uazapi, views/rastreio.php e rastrear.php
 * Por que existe: Ciclo de vida do link de rastreio (criar, ping GPS, comunicar WhatsApp, histórico).
 */
function rastreio_url(string $token): string
{
    return rtrim(base_url(), '/') . '/' . href('rastrear', ['t' => $token]);
}

/**
 * Para que serve: Mensagem amigável por código de exceção.
 * Onde entra: Flash após POST admin.
 * Por que existe: Usuário entende regra de negócio.
 */
function rastreio_erro(string $codigo): string
{
    return match ($codigo) {
        'reserva_obrigatoria' => 'Selecione uma reserva. O link não abre sem ela.',
        'reserva_ausente' => 'Essa reserva não está no painel.',
        'reserva_passada' => 'Só entra reserva com data e hora ainda por ocorrer.',
        'link_aberto' => 'Essa reserva já tem um link aberto para essa pessoa. Encerre o atual antes de criar outro.',
        'link_fechado' => 'Esse link já foi encerrado.',
        'papel_invalido' => 'Escolha cliente ou motorista.',
        default => 'Não foi possível concluir o rastreio.',
    };
}

/**
 * Para que serve: Extrai código conhecido da mensagem Throwable.
 * Onde entra: Catch em rastreio_post_admin.
 * Por que existe: Mapeia erro técnico para rastreio_erro.
 */
function rastreio_codigo(Throwable $e): string
{
    $msg = $e->getMessage();
    foreach (['reserva_obrigatoria', 'reserva_ausente', 'reserva_passada', 'link_aberto', 'link_fechado', 'papel_invalido'] as $codigo) {
        if (str_contains($msg, $codigo)) {
            return $codigo;
        }
    }
    return '';
}

/**
 * Para que serve: Confere sessão admin.
 * Onde entra: POST e JSON do painel.
 * Por que existe: Só staff gerencia links.
 */
function rastreio_admin(): bool
{
    return !empty($_SESSION['auth']) && (($_SESSION['role'] ?? '') === 'admin');
}

/**
 * Para que serve: Carrega futuras/ativos/histórico via RPC.
 * Onde entra: views/rastreio.php.
 * Por que existe: Dados vêm do Supabase/store.
 */
function rastreio_painel(): array
{
    $vazio = ['ok' => false, 'futuras' => [], 'ativos' => [], 'historico' => []];
    try {
        $resp = store_rpc('fln_rastreio_painel', ['p_base' => store_base()], 18);
    } catch (Throwable) {
        return $vazio;
    }
    if (!is_array($resp)) {
        return $vazio;
    }
    foreach (['futuras', 'ativos', 'historico'] as $chave) {
        if (!is_array($resp[$chave] ?? null)) {
            $resp[$chave] = [];
        }
    }
    $resp['ok'] = true;
    return $resp;
}

/**
 * Para que serve: Duração em minutos entre dois ISO.
 * Onde entra: Colunas do histórico.
 * Por que existe: Mostra tempo de viagem.
 */
function rastreio_minutos(?string $inicio, ?string $fim): int
{
    if ($inicio === null || trim($inicio) === '') {
        return 0;
    }
    try {
        $a = new DateTimeImmutable($inicio);
        $b = ($fim !== null && trim($fim) !== '') ? new DateTimeImmutable($fim) : new DateTimeImmutable('now');
    } catch (Throwable) {
        return 0;
    }
    $seg = $b->getTimestamp() - $a->getTimestamp();
    return $seg > 0 ? (int) floor($seg / 60) : 0;
}

/**
 * Para que serve: Formata quilometragem pt-BR.
 * Onde entra: Tabela de histórico.
 * Por que existe: Consistência visual.
 */
function rastreio_km_txt(mixed $km): string
{
    return number_format((float) $km, 2, ',', '.');
}

/**
 * Para que serve: Data/hora SP a partir de ISO.
 * Onde entra: Lista de links.
 * Por que existe: Legível no painel.
 */
function rastreio_quando_curto(?string $iso): string
{
    if ($iso === null || trim($iso) === '') {
        return '';
    }
    try {
        $d = new DateTimeImmutable($iso);
        $d = $d->setTimezone(new DateTimeZone('America/Sao_Paulo'));
    } catch (Throwable) {
        return '';
    }
    return $d->format('d/m/Y, H:i');
}

/**
 * Para que serve: Converte Y-m-d H:i legado para d/m.
 * Onde entra: Dados antigos do store.
 * Por que existe: Compatibilidade de formato.
 */
function rastreio_quando_legivel(string $iso): string
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}:\d{2}))?$/', trim($iso), $m)) {
        return '';
    }
    return $m[3] . '/' . $m[2] . '/' . $m[1] . (isset($m[4]) ? ' ' . $m[4] : '');
}

/**
 * Para que serve: Próxima perna ida/volta futura.
 * Onde entra: Seleção de reserva.
 * Por que existe: Saber qual horário manda no Traccar.
 */
function rastreio_proxima(array $item): array
{
    $agora = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i');
    $ida = trim((string) ($item['ida'] ?? ''));
    $volta = trim((string) ($item['volta'] ?? ''));
    $idaOk = $ida !== '' && $ida > $agora;
    $voltaOk = $volta !== '' && $volta > $agora;
    if ($idaOk && $voltaOk) {
        return $ida <= $volta
            ? ['quando' => $ida, 'perna' => 'ida']
            : ['quando' => $volta, 'perna' => 'volta'];
    }
    if ($voltaOk) {
        return ['quando' => $volta, 'perna' => 'volta'];
    }
    return ['quando' => $ida, 'perna' => 'ida'];
}

/**
 * Para que serve: Status humano (ao vivo, aguardando…).
 * Onde entra: Cards de links ativos.
 * Por que existe: Leitura rápida da operação.
 */
function rastreio_frase(array $row): string
{
    $status = (string) ($row['status'] ?? '');
    if ($status === 'ao_vivo') {
        return 'Em deslocamento';
    }
    if ($status === 'aguardando') {
        return trim((string) ($row['comunicado_em'] ?? '')) !== ''
            ? 'Link enviado · aguardando iniciar'
            : 'Ainda não comunicado · aguardando iniciar';
    }
    if ($status === 'concluido') {
        return 'Concluído';
    }
    return 'Encerrado';
}

/**
 * Para que serve: Enriquece reservas futuras com motoristas.
 * Onde entra: Formulário criar link.
 * Por que existe: Dropdown com contexto.
 */
function rastreio_catalogo(array $db, array $futuras): array
{
    $mots = [];
    foreach ($db['motoristas'] ?? [] as $mot) {
        if (!is_array($mot)) {
            continue;
        }
        $mots[(int) ($mot['id'] ?? 0)] = $mot;
    }
    $saida = [];
    foreach ($futuras as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $idaId = (int) ($row['motorista_id'] ?? 0);
        $voltaId = (int) ($row['motorista_volta_id'] ?? 0);
        $ida = $mots[$idaId] ?? null;
        $volta = $mots[$voltaId] ?? null;
        $saida[] = [
            'id' => $id,
            'cliente' => (string) ($row['cliente'] ?? ''),
            'telefone' => (string) ($row['telefone'] ?? ''),
            'origem' => (string) ($row['origem'] ?? ''),
            'destino' => (string) ($row['destino'] ?? ''),
            'tipo' => (string) ($row['tipo'] ?? ''),
            'ida' => (string) ($row['ida'] ?? ''),
            'volta' => (string) ($row['volta'] ?? ''),
            'mot_nome' => is_array($ida) ? (string) ($ida['nome'] ?? '') : '',
            'mot_tel' => is_array($ida) ? (string) ($ida['telefone'] ?? '') : '',
            'mot_volta_nome' => is_array($volta) ? (string) ($volta['nome'] ?? '') : '',
            'mot_volta_tel' => is_array($volta) ? (string) ($volta['telefone'] ?? '') : '',
        ];
    }
    return $saida;
}

/**
 * Para que serve: Expiração share (+6h viagem ou +24h fallback).
 * Onde entra: traccar_device_compartilhar.
 * Por que existe: Token não fica aberto eternamente.
 */
function rastreio_traccar_expira(string $quando): DateTimeImmutable
{
    $tz = new DateTimeZone('America/Sao_Paulo');
    $viagem = DateTimeImmutable::createFromFormat('!d/m/Y H:i', trim($quando), $tz);
    $erros = DateTimeImmutable::getLastErrors();
    $limpo = $viagem instanceof DateTimeImmutable
        && ($erros === false || ((int) ($erros['warning_count'] ?? 0) === 0 && (int) ($erros['error_count'] ?? 0) === 0));
    if ($limpo) {
        return $viagem->modify('+6 hours');
    }
    return (new DateTimeImmutable('now', $tz))->modify('+24 hours');
}

/**
 * Para que serve: Link Traccar a partir do token salvo.
 * Onde entra: Botão abrir mapa no painel.
 * Por que existe: Valida token antes de montar URL.
 */
function rastreio_mapa_url(array $row): string
{
    $token = trim((string) ($row['traccar'] ?? ''));
    if ($token === '' || strlen($token) > 512 || preg_match('/\s/', $token) === 1) {
        return '';
    }
    return traccar_link_acompanhar($token);
}

/**
 * Para que serve: Cria device+share e grava no store.
 * Onde entra: Após fln_rastreio_criar.
 * Por que existe: Amarra GPS Traccar ao registro local.
 */
function rastreio_traccar_anexar(int $id, int $reserva, string $quando): void
{
    if ($id <= 0 || $reserva <= 0 || !traccar_ativo()) {
        return;
    }
    try {
        $uid = traccar_uid_gerar();
        $deviceId = traccar_device_criar('Reserva #' . $reserva, $uid);
        if ($deviceId === null) {
            return;
        }
        $expira = rastreio_traccar_expira($quando);
        $share = traccar_device_compartilhar($deviceId, $expira);
        store_rpc('fln_rastreio_traccar', [
            'p_id' => $id,
            'p_device_id' => $deviceId,
            'p_uid' => $uid,
            'p_share' => $share ?? '',
            'p_expira' => $share !== null
                ? $expira->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')
                : null,
        ], 12);
    } catch (Throwable) {
        error_log('fln traccar gravar falhou');
    }
}

/**
 * Para que serve: Trata criar/encerrar/comunicar com CSRF.
 * Onde entra: index.php antes da view.
 * Por que existe: Mutations centralizadas.
 */
function rastreio_post_admin(): void
{
    $acao = (string) post('action');
    if (!in_array($acao, ['criar_rastreio', 'encerrar_rastreio', 'comunicar_rastreio'], true)) {
        return;
    }
    $volta = href('rastreio');
    if (!rastreio_admin()) {
        redirect(href('entrar'));
    }
    if (!csrf_ok()) {
        flash('Atualize a página e tente de novo.', 'err');
        redirect($volta);
    }
    try {
        if ($acao === 'criar_rastreio') {
            if (!fln_ritmo('rastreio_criar', 30, 3600)) {
                flash('Muitos links agora. Espere um pouco e crie de novo.', 'err');
                redirect($volta);
            }
            $empresa = 'Transfer FLN';
            try {
                $casca = load_db(true, false, 'casca');
                $nome = trim((string) ($casca['settings']['nome'] ?? ''));
                if ($nome !== '') {
                    $empresa = $nome;
                }
            } catch (Throwable) {
                $empresa = 'Transfer FLN';
            }
            $criado = store_rpc('fln_rastreio_criar', [
                'p_base' => store_base(),
                'p_reserva' => (int) post('reserva'),
                'p_papel' => (string) post('papel'),
                'p_nome' => (string) post('nome'),
                'p_telefone' => (string) post('telefone'),
                'p_obs' => (string) post('obs'),
                'p_empresa' => $empresa,
            ], 18);
            if (is_array($criado)) {
                rastreio_traccar_anexar(
                    (int) ($criado['id'] ?? 0),
                    (int) post('reserva'),
                    (string) ($criado['quando'] ?? '')
                );
            }
            flash('Link criado. Ele está em Links ativos e já pode ser copiado.');
            redirect(href('rastreio', ['criado' => '1']));
        }
        if ($acao === 'encerrar_rastreio') {
            store_rpc('fln_rastreio_encerrar', ['p_id' => (int) post('id')], 12);
            flash('Link encerrado. O histórico guarda o trajeto.');
            redirect($volta);
        }
        $id = (int) post('id');
        $info = store_rpc('fln_rastreio_comunicar', ['p_id' => $id], 12);
        if (!is_array($info)) {
            flash('Não foi possível ler o link.', 'err');
            redirect($volta);
        }
        $numero = wa_number((string) ($info['telefone'] ?? ''));
        if ($numero === '') {
            flash('Informe o telefone no link antes de comunicar.', 'err');
            redirect($volta);
        }
        $casca = load_db(true, false, 'casca');
        $ajustes = is_array($casca['settings'] ?? null) ? $casca['settings'] : [];
        if (!uazapi_settings_ready($ajustes)) {
            flash('O WhatsApp da operação não está conectado. Use Copiar e envie o link manualmente.', 'err');
            redirect($volta);
        }
        $url = rastreio_url((string) ($info['token'] ?? ''));
        $quem = (string) ($info['nome'] ?? '');
        $empresaMsg = trim((string) ($ajustes['nome'] ?? ''));
        if ($empresaMsg === '') {
            $empresaMsg = 'Transfer';
        }
        $texto = $empresaMsg . "\n";
        if ($quem !== '') {
            $texto .= $quem . "\n";
        }
        $texto .= 'Reserva #' . (int) ($info['reserva_id'] ?? 0);
        $quando = trim((string) ($info['quando'] ?? ''));
        if ($quando !== '') {
            $texto .= ' · ' . $quando;
        }
        $texto .= "\nAbra o link e toque em Iniciar viagem para compartilhar a localização:\n" . $url;
        [$ok, $detalhe] = uazapi_send_text(
            (string) ($ajustes['uazapi_url'] ?? ''),
            (string) ($ajustes['uazapi_token'] ?? ''),
            $numero,
            $texto,
            18
        );
        if (!$ok) {
            flash('O WhatsApp não enviou. ' . (is_string($detalhe) ? $detalhe : 'Tente de novo.'), 'err');
            redirect($volta);
        }
        store_rpc('fln_rastreio_marcar', ['p_id' => $id], 8);
        flash('Link enviado no WhatsApp.');
        redirect($volta);
    } catch (Throwable $e) {
        $codigo = rastreio_codigo($e);
        flash($codigo !== '' ? rastreio_erro($codigo) : 'Não foi possível concluir o rastreio.', 'err');
        redirect($volta);
    }
}

/**
 * Para que serve: JSON ping/fim do celular.
 * Onde entra: Rota AJAX rastrear.
 * Por que existe: Envia posição ao store e Traccar.
 */
function rastreio_publico_responder(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    $token = strtolower(trim((string) ($_POST['token'] ?? '')));
    $acao = (string) ($_POST['acao'] ?? '');
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
        http_response_code(404);
        echo '{"ok":false}';
        return;
    }
    try {
        if ($acao === 'ping') {
            $lat = (float) ($_POST['lat'] ?? 0);
            $lng = (float) ($_POST['lng'] ?? 0);
            $precisao = (float) ($_POST['precisao'] ?? 0);
            $ms = isset($_POST['velocidade']) ? (float) $_POST['velocidade'] : -1.0;
            $rumo = isset($_POST['rumo']) ? (float) $_POST['rumo'] : -1.0;
            $nos = $ms >= 0 ? $ms * 1.943844 : null;
            $resp = store_rpc('fln_rastreio_ping', [
                'p_token' => $token,
                'p_lat' => $lat,
                'p_lng' => $lng,
                'p_precisao' => $precisao,
            ], 8);
            $uid = '';
            if (is_array($resp)) {
                $uid = trim((string) ($resp['traccar_uid'] ?? ''));
                unset($resp['traccar_uid']);
            }
            if ($uid !== '' && is_array($resp) && !empty($resp['ok']) && !isset($resp['erro'])) {
                traccar_posicao_enviar(
                    $uid,
                    $lat,
                    $lng,
                    $precisao > 0 ? $precisao : null,
                    time(),
                    $nos,
                    $rumo >= 0 ? $rumo : null
                );
            }
        } elseif ($acao === 'fim') {
            $resp = store_rpc('fln_rastreio_fim', ['p_token' => $token], 8);
        } else {
            http_response_code(400);
            echo '{"ok":false}';
            return;
        }
        echo json_encode(is_array($resp) ? $resp : ['ok' => false], JSON_UNESCAPED_UNICODE);
    } catch (Throwable) {
        http_response_code(503);
        echo '{"ok":false}';
    }
}

/**
 * Para que serve: JSON trajeto para admin.
 * Onde entra: Gráfico/mapa do histórico.
 * Por que existe: Só admin vê pontos.
 */
function rastreio_json_pontos(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    if (!rastreio_admin()) {
        http_response_code(401);
        echo '{"ok":false}';
        return;
    }
    try {
        $resp = store_rpc('fln_rastreio_pontos', ['p_id' => (int) ($_GET['id'] ?? 0)], 10);
        echo json_encode(is_array($resp) ? $resp : ['ok' => false], JSON_UNESCAPED_UNICODE);
    } catch (Throwable) {
        http_response_code(404);
        echo '{"ok":false}';
    }
}

/**
 * Para que serve: Carrega estado do link pelo token.
 * Onde entra: views/rastrear.php.
 * Por que existe: Página pública sem login.
 */
function rastreio_publico(string $token): array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
        return ['ok' => false];
    }
    try {
        $resp = store_rpc('fln_rastreio_publico', ['p_token' => $token], 8);
    } catch (Throwable) {
        return ['ok' => false, 'erro' => true];
    }
    return is_array($resp) ? $resp : ['ok' => false];
}
