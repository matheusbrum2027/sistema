<?php
declare(strict_types=1);

/**
 * Arquivo: núcleo do painel — carrega includes, sessão, helpers globais, WhatsApp, POST e load_db.
 * Liga com: index.php (require), store.php/supabase.php (banco), ops.php e dezenas de includes de telas.
 * Por que existe: centraliza o que todas as páginas e ações compartilham sem repetir em cada view.
 */

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/env.php';
carregar_env(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/charts.php';
require_once __DIR__ . '/metrics.php';
require_once __DIR__ . '/nav.php';
require_once __DIR__ . '/uazapi.php';
require_once __DIR__ . '/chat.php';
require_once __DIR__ . '/ops.php';
require_once __DIR__ . '/conformidade.php';
require_once __DIR__ . '/push.php';
require_once __DIR__ . '/reserva_doc.php';
require_once __DIR__ . '/reserva_ficha.php';
require_once __DIR__ . '/pdf_simples.php';
require_once __DIR__ . '/qr_codigo.php';
require_once __DIR__ . '/ficha.php';
require_once __DIR__ . '/dossie_pdf.php';
require_once __DIR__ . '/reserva_pdf.php';
require_once __DIR__ . '/relatorio_pdf.php';
require_once __DIR__ . '/atendimento.php';
require_once __DIR__ . '/captcha.php';
require_once __DIR__ . '/senha.php';
require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/campanha.php';
require_once __DIR__ . '/mapa.php';
require_once __DIR__ . '/painel_clima.php';
require_once __DIR__ . '/analise.php';
require_once __DIR__ . '/supabase.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/funcionarios.php';
require_once __DIR__ . '/app_versao.php';
require_once __DIR__ . '/integridade.php';
require_once __DIR__ . '/sheets.php';
require_once __DIR__ . '/drive.php';
require_once __DIR__ . '/traccar.php';
require_once __DIR__ . '/rastreio.php';
require_once __DIR__ . '/integrador.php';
require_once __DIR__ . '/r2.php';
require_once __DIR__ . '/embarque.php';

date_default_timezone_set('America/Sao_Paulo');

/**
 * Para que serve: soma tempo e bytes gastos em uma etapa para diagnóstico de performance.
 * Onde entra: store_rpc, load_db, normalize_db quando FLN_PERF_LOG está ativo.
 * Por que existe: medir gargalos sem ferramenta externa em produção.
 */
function perf_add(string $key, float $milliseconds, int $bytes = 0): void
{
    $GLOBALS['fln_perf'][$key] = ($GLOBALS['fln_perf'][$key] ?? 0.0) + $milliseconds;
    if ($bytes > 0) {
        $GLOBALS['fln_perf'][$key . '_bytes'] = ($GLOBALS['fln_perf'][$key . '_bytes'] ?? 0) + $bytes;
    }
}

/**
 * Para que serve: incrementa contador de eventos (ex.: cache hit, RPC).
 * Onde entra: load_db e store_rpc junto com perf_add.
 * Por que existe: saber quantas vezes cada caminho rodou na mesma requisição.
 */
function perf_count(string $key): void
{
    $GLOBALS['fln_perf'][$key] = ($GLOBALS['fln_perf'][$key] ?? 0) + 1;
}

/**
 * Para que serve: diz se métricas FLN_PERF devem ser logadas neste ambiente.
 * Onde entra: código de perf no fim do request (se existir) consulta antes de gravar log.
 * Por que existe: ligar profiling só no .env sem mudar código.
 */
function perf_enabled(): bool
{
    return env_valor('FLN_PERF_LOG', '0') === '1';
}

/**
 * Para que serve: lembra se o cache da requisição já tem dump completo do banco.
 * Onde entra: load_db ao decidir se pode servir db_request_cache para leituras completas.
 * Por que existe: cache parcial (casca) não pode responder quem pediu transfers completos.
 */
function db_cache_completo(?bool $marcar = null): bool
{
    static $completo = false;
    if ($marcar !== null) {
        $completo = $marcar;
    }
    return $completo;
}

/**
 * Para que serve: guarda cópia do $db já carregado durante a mesma requisição HTTP.
 * Onde entra: load_db, save_db e com_db ao invalidar após conflito.
 * Por que existe: várias funções na mesma página não repetem store_ler.
 */
function db_request_cache(?array $nova = null, bool $limpar = false): ?array
{
    static $db = null;
    if ($limpar) {
        $db = null;
        db_cache_completo(false);
    } elseif ($nova !== null) {
        $db = $nova;
    }
    return $db;
}

/**
 * Para que serve: resolve URL e MIME do favicon para a tag <link> do layout.
 * Onde entra: layout-top.php ao montar <head> com settings do banco.
 * Por que existe: favicon pode ser asset fixo, URL externa ou ?p=marca servida do banco.
 * Ícone da aba do navegador. Só a imagem enviada como favicon; a logo da empresa não entra aqui.
 */
function brand_favicon(array $db): array
{
    $s = is_array($db['settings'] ?? null) ? $db['settings'] : [];
    $marcaV = (int) ($s['marca_v'] ?? 1);
    $href = trim((string) ($s['favicon'] ?? ''));
    if ($href === '' && !empty($s['tem_favicon'])) {
        return ['index.php?p=marca&k=favicon&v=' . $marcaV, 'image/png'];
    }
    if ($href === '') {
        return ['assets/brand/logo-fln.jpg', 'image/jpeg'];
    }
    $mime = 'image/png';
    if (preg_match('#^data:(image/[a-z0-9.+-]+)#i', $href, $m)) {
        $mime = strtolower($m[1]);
    } elseif (preg_match('/\.jpe?g($|\?)/i', $href)) {
        $mime = 'image/jpeg';
    } elseif (preg_match('/\.webp($|\?)/i', $href)) {
        $mime = 'image/webp';
    } elseif (preg_match('/\.gif($|\?)/i', $href)) {
        $mime = 'image/gif';
    } elseif (preg_match('/\.svg($|\?)/i', $href)) {
        $mime = 'image/svg+xml';
    }
    return [$href, $mime];
}

/**
 * Para que serve: escapa texto para HTML seguro (anti-XSS em views).
 * Onde entra: todas as views e helpers que ecoam dados do usuário ou do banco.
 * Por que existe: atalho único para htmlspecialchars com UTF-8.
 */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Para que serve: lê e trimma um campo $_POST com valor padrão.
 * Onde entra: handle_post, executar_acao e formulários em todo o painel.
 * Por que existe: evita repetir trim e cast em centenas de ações.
 */
function post(string $key, string $default = ''): string
{
    return trim((string) ($_POST[$key] ?? $default));
}

/**
 * Para que serve: corta string em N caracteres Unicode sem estourar coluna ou RPC.
 * Onde entra: validação de campos em save_settings, motoristas, reservas etc.
 * Por que existe: limites de tamanho consistentes antes de gravar no banco.
 */
function clip(string $value, int $max): string
{
    if (mb_strlen($value) <= $max) {
        return $value;
    }
    return mb_substr($value, 0, $max);
}

/**
 * Para que serve: devolve $value só se estiver na lista permitida; senão o padrão.
 * Onde entra: filtros de status, períodos e enums vindos de $_GET/$_POST.
 * Por que existe: bloqueia valores inventados na URL sem if espalhado.
 */
function one_of(string $value, array $allowed, string $default): string
{
    return in_array($value, $allowed, true) ? $value : $default;
}

/**
 * Para que serve: valida data Y-m-d vinda do formulário ou devolve vazio.
 * Onde entra: ações de reserva, relatórios e lançamentos em ops.php.
 * Por que existe: datas inválidas não entram no banco nem no RPC.
 */
function post_date(string $key): string
{
    $s = post($key);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) {
        return '';
    }
    return $s;
}

/**
 * Para que serve: valida hora HH:MM do POST ou devolve string vazia.
 * Onde entra: formulários de reserva e agendamento de viagens.
 * Por que existe: formato único de hora em todo o painel.
 */
function post_time(string $key): string
{
    $s = post($key);
    return preg_match('/^\d{2}:\d{2}$/', $s) ? $s : '';
}

/**
 * Para que serve: converte valor monetário brasileiro do formulário em float.
 * Onde entra: campos valor, taxas e lançamentos financeiros no POST.
 * Por que existe: aceita "1.234,56" e "1234.56" sem erro de locale.
 */
function post_money(string $key): float
{
    $s = post($key);
    $s = str_replace(['R$', ' '], '', $s);
    if (str_contains($s, ',') && str_contains($s, '.')) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } else {
        $s = str_replace(',', '.', $s);
    }
    return round((float) $s, 2);
}

/**
 * Para que serve: formata número como Real brasileiro para exibir nas views.
 * Onde entra: listas de reservas, PDFs e templates WhatsApp com {valor}.
 * Por que existe: esconde valores para perfil sem financeiro com traço "—".
 */
function brl(float $n): string
{
    if (function_exists('funcionario_sem_financeiro') && funcionario_sem_financeiro()) {
        return '—';
    }
    return 'R$ ' . number_format($n, 2, ',', '.');
}

/**
 * Para que serve: formata Real sem centavos quando o valor é inteiro.
 * Onde entra: cards e resumos onde o espaço na tela é curto.
 * Por que existe: legibilidade em KPIs sem ".00" desnecessário.
 */
function brl_compact(float $n): string
{
    if (abs($n - round($n)) < 0.001) {
        return 'R$ ' . number_format($n, 0, ',', '.');
    }
    return brl($n);
}

/**
 * Para que serve: converte data ISO yyyy-mm-dd para dd/mm/yyyy na interface.
 * Onde entra: tabelas, apply_template e mensagens ao cliente.
 * Por que existe: padrão visual brasileiro a partir do armazenamento ISO no banco.
 */
function br_date(string $iso): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($iso, 0, 10));
    return $d ? $d->format('d/m/Y') : '—';
}

/**
 * Para que serve: mostra senhas e tokens mascarados na tela de configuração.
 * Onde entra: views de settings ao exibir se API key já está cadastrada.
 * Por que existe: confirmar “há valor” sem vazar o segredo no HTML.
 * Nunca renderize o valor real de senha/token no HTML — só status mascarado.
 */
function mascara_segredo(string $valor): string
{
    $valor = trim($valor);
    if ($valor === '') {
        return '';
    }
    $len = strlen($valor);
    if ($len <= 8) {
        return str_repeat('•', max(4, $len));
    }
    return substr($valor, 0, 2) . str_repeat('•', max(8, $len - 4)) . substr($valor, -2);
}

/**
 * Para que serve: indica se um campo de segredo no formulário já tem valor salvo.
 * Onde entra: configuracoes e integrações ao decidir placeholder “já configurado”.
 * Por que existe: evita apagar chave quando o admin envia formulário sem re-preencher.
 */
function segredo_cadastrado(string $valor): bool
{
    return trim($valor) !== '';
}

/**
 * Para que serve: monta frase “N item(s)” com singular/plural em português.
 * Onde entra: mensagens de sucesso e contadores nas views.
 * Por que existe: texto natural sem ternário repetido em cada tela.
 */
function plural(int $n, string $one, string $many): string
{
    return $n . ' ' . ($n === 1 ? $one : $many);
}

/**
 * Para que serve: gera URL interna index.php?p=pagina&… com query string.
 * Onde entra: redirects, links no menu (nav.php) e formulários com back.
 * Por que existe: todas as rotas do painel usam o mesmo parâmetro p.
 */
function href(string $page, array $query = []): string
{
    return 'index.php?' . http_build_query(array_merge(['p' => $page], $query));
}

/**
 * Para que serve: devolve a URL atual do painel (path + query) para redirects.
 * Onde entra: csrf_back_url, safe_back e breadcrumbs de formulário.
 * Por que existe: reutilizar a mesma query após POST sem hardcode de página.
 */
function current_url(): string
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/index.php');
    $parts = parse_url($uri);
    $query = $parts['query'] ?? '';
    return 'index.php' . ($query !== '' ? '?' . $query : '');
}

/**
 * Para que serve: URL do hidden “back” nos formulários, sem fragmentos que quebram tela.
 * Onde entra: csrf_fields em todo POST do painel autenticado.
 * Por que existe: voltar para lista após salvar sem reabrir modal via fetch.
 * URL segura para voltar após POST (nunca aponta para fragmento de diálogo).
 */
function csrf_back_url(): string
{
    if ((string) ($_GET['fragment'] ?? '') === 'reserva') {
        $id = (int) ($_GET['id'] ?? 0);
        if ((string) ($_GET['contexto'] ?? '') === 'reservas') {
            return href('reservas');
        }
        return $id > 0 ? href('agenda', ['ver' => $id]) : href('agenda');
    }
    $url = current_url();
    $q = [];
    parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $q);
    if (isset($q['fragment'])) {
        unset($q['fragment']);
        $page = (string) ($q['p'] ?? 'agenda');
        unset($q['p']);
        return href($page, $q);
    }
    return $url;
}

/**
 * Para que serve: valida $_POST['back'] e evita redirect aberto ou fragmento inválido.
 * Onde entra: handle_post ao redirecionar após erro ou sucesso de ação.
 * Por que existe: só permite voltar para index.php interno, não site externo.
 */
function safe_back(string $fallback): string
{
    $back = (string) ($_POST['back'] ?? '');
    if (!preg_match('/^index\.php(\?[A-Za-z0-9&=_.%\-]+)?$/', $back)) {
        return $fallback;
    }
    $q = [];
    parse_str((string) (parse_url($back, PHP_URL_QUERY) ?? ''), $q);
    // Fragmento de diálogo não é página completa — evita tela branca após Comunicar etc.
    if (($q['fragment'] ?? '') !== '') {
        $id = (int) ($q['id'] ?? 0);
        if (($q['contexto'] ?? '') === 'reservas') {
            return href('reservas');
        }
        return $id > 0 ? href('agenda', ['ver' => $id]) : href('agenda');
    }
    return $back;
}

/**
 * Para que serve: remove parâmetros de diálogo/edição da URL de retorno após salvar.
 * Onde entra: redirect final de handle_post após ação bem-sucedida.
 * Por que existe: usuário volta à lista limpa sem modal de reserva reaberto.
 * Depois de gravar, volta para a lista sem reabrir o formulário.
 */
function url_sem_dialogo(string $url): string
{
    if (!preg_match('/^index\.php(\?[A-Za-z0-9&=_.%\-]+)?$/', $url)) {
        return href('agenda');
    }
    $q = [];
    parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $q);
    unset($q['edit'], $q['ver'], $q['rascunho'], $q['fragment'], $q['solicitacao'], $q['baixar']);
    $page = (string) ($q['p'] ?? 'agenda');
    unset($q['p']);
    return href($page, $q);
}

/**
 * Para que serve: envia header Location e encerra o script (redirect HTTP).
 * Onde entra: login, logout, handle_post e guards de permissão no index.php.
 * Por que existe: padrão único de navegação pós-ação no painel.
 */
function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/**
 * Para que serve: guarda mensagem de feedback (ok/erro) na sessão para a próxima tela.
 * Onde entra: quase todo handle_post e validações que redirecionam.
 * Por que existe: POST/redirect/GET evita reenviar formulário e mostra aviso uma vez.
 */
function flash(string $message, string $type = 'ok'): void
{
    $_SESSION['flash'] = [$message, $type === 'err' ? 'err' : 'ok'];
}

/**
 * Para que serve: gera HTML do banner verde/vermelho da mensagem flash.
 * Onde entra: layout-top.php no início do corpo da página.
 * Por que existe: consumir flash da sessão ou de $GLOBALS após sessão fechada.
 */
function render_flash(): string
{
    if (isset($GLOBALS['fln_flash']) && is_array($GLOBALS['fln_flash'])) {
        [$message, $type] = $GLOBALS['fln_flash'];
        unset($GLOBALS['fln_flash']);
    } elseif (!empty($_SESSION['flash']) && is_array($_SESSION['flash'])) {
        [$message, $type] = $_SESSION['flash'];
        unset($_SESSION['flash']);
    } else {
        return '';
    }
    return '<div class="flash flash-' . e($type) . '" role="status">' . e((string) $message) . '</div>';
}

/**
 * Para que serve: prepara dados da faixa “senha temporária” após criar motorista.
 * Onde entra: ações add_motorista / reset em ops antes do redirect.
 * Por que existe: admin copia senha uma vez sem ficar no histórico do flash verde.
 * A senha do motorista fica numa faixa fixa, não no aviso verde. Vale só na próxima tela.
 */
function senha_gerada_marcar(string $nome, string $login, string $senha, string $link, string $extra = ''): void
{
    $senha = trim($senha);
    if ($senha === '') {
        return;
    }
    $GLOBALS['fln_senha_pronta'] = [
        'nome' => clip($nome, 80),
        'login' => clip($login, 120),
        'senha' => clip($senha, 72),
        'link' => clip($link, 240),
        'extra' => clip($extra, 180),
    ];
}

/**
 * Para que serve: monta HTML da barra fixa com login/senha e botão copiar.
 * Onde entra: layout-top.php quando $_SESSION['senha_gerada'] foi definida.
 * Por que existe: UX segura para credencial que não deve reaparecer depois.
 */
function render_senha_gerada(): string
{
    $item = $GLOBALS['fln_senha_gerada'] ?? null;
    unset($GLOBALS['fln_senha_gerada']);
    if (!is_array($item)) {
        return '';
    }
    $senha = trim((string) ($item['senha'] ?? ''));
    $login = trim((string) ($item['login'] ?? ''));
    if ($senha === '' || $login === '') {
        return '';
    }
    $nome = trim((string) ($item['nome'] ?? ''));
    $extra = trim((string) ($item['extra'] ?? ''));
    $link = trim((string) ($item['link'] ?? ''));
    $html = '<div class="senha-barra" data-senha-barra data-segundos="60" role="status" aria-live="polite">';
    $html .= '<div class="senha-barra-topo"><strong>Senha temporária</strong><span data-senha-tempo>1:00</span></div>';
    $html .= '<p>' . ($nome !== '' ? e($nome) . ' · ' : '') . 'Copie o acesso agora. Esta faixa fica fixa por 1 minuto e não volta.</p>';
    $html .= '<div class="senha-barra-grade">';
    $html .= '<label>Login <input readonly value="' . e($login) . '" autocomplete="off" spellcheck="false"></label>';
    $html .= '<label>Senha <input readonly data-senha-valor value="' . e($senha) . '" autocomplete="off" spellcheck="false"></label>';
    $html .= '<button type="button" data-senha-copiar>Copiar senha</button>';
    $html .= '</div>';
    if ($extra !== '') {
        $html .= '<p class="senha-barra-extra">' . e($extra) . '</p>';
    }
    $base = rtrim(base_url(), '/');
    if ($link !== '' && str_starts_with($link, $base . '/')) {
        $html .= '<a href="' . e($link) . '">Abrir o portal do motorista</a>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Para que serve: define $_SESSION auth, papel, ids e regenera id de sessão após login.
 * Onde entra: login, login_2fa e supabase_entrar bem-sucedido.
 * Por que existe: estado de sessão consistente para guards do index.php e load_db.
 */
function login_aplicar_sessao(string $role, int $motoristaId = 0, int $funcionarioId = 0, bool $verFinanceiro = true): void
{
    $_SESSION['auth'] = true;
    $_SESSION['role'] = $role;
    $_SESSION['motorista_id'] = $motoristaId;
    $_SESSION['funcionario_id'] = $role === 'admin' ? $funcionarioId : 0;
    $_SESSION['ver_financeiro'] = $role === 'admin' && $funcionarioId <= 0 ? true : $verFinanceiro;
    unset($_SESSION['pending_2fa']);
    login_liberar();
    session_regenerate_id(true);
}

/**
 * Para que serve: guarda ou lê estado intermediário entre senha e código TOTP.
 * Onde entra: login admin com 2FA e ação login_2fa em handle_post.
 * Por que existe: não marcar auth=true antes de validar o segundo fator.
 */
function login_pendente_2fa(?array $pendente = null): ?array
{
    if ($pendente !== null) {
        $_SESSION['pending_2fa'] = $pendente;
        return $pendente;
    }
    $atual = $_SESSION['pending_2fa'] ?? null;
    if (!is_array($atual) || (int) ($atual['expira'] ?? 0) < time()) {
        unset($_SESSION['pending_2fa']);
        return null;
    }
    return $atual;
}

/**
 * Para que serve: gera CSRF, captcha e flash na sessão antes de session_write_close.
 * Onde entra: index.php em GET autenticado e telas públicas de login.
 * Por que existe: soltar lock da sessão cedo sem perder tokens para o próximo POST.
 * Grava na sessão o que a tela GET ainda precisa antes de liberar o lock.
 */
function sessao_preparar_get(string $pagina, array $db): void
{
    csrf_token();
    if ($pagina === 'entrar') {
        // Bloqueio antigo de tentativas não pode travar a tela para sempre.
        if ((int) ($_SESSION['login_bloqueio'] ?? 0) > 0 && (int) $_SESSION['login_bloqueio'] <= time()) {
            unset($_SESSION['login_bloqueio'], $_SESSION['login_falhas']);
        }
        $etapa = (string) ($_GET['etapa'] ?? '');
        if ($etapa !== '2fa') {
            captcha_garantir();
        }
    }
    if (!empty($_SESSION['flash']) && is_array($_SESSION['flash'])) {
        $GLOBALS['fln_flash'] = $_SESSION['flash'];
        unset($_SESSION['flash']);
    }
    if (!empty($_SESSION['senha_gerada']) && is_array($_SESSION['senha_gerada'])) {
        $GLOBALS['fln_senha_gerada'] = $_SESSION['senha_gerada'];
        unset($_SESSION['senha_gerada']);
    }
    // Renova o prazo da sessão no banco no máximo a cada 30 minutos.
    $agora = time();
    if ($agora - (int) ($_SESSION['fln_renova'] ?? 0) >= 1800) {
        $_SESSION['fln_renova'] = $agora;
    }
}

/**
 * Para que serve: cria ou reutiliza token anti-CSRF na sessão.
 * Onde entra: csrf_fields e validação csrf_ok em POSTs.
 * Por que existe: impedir que outro site submeta formulário com cookie do admin.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return (string) $_SESSION['csrf'];
}

/**
 * Para que serve: compara token do POST com o da sessão com hash_equals.
 * Onde entra: início de handle_post e rotas JSON que exigem POST seguro.
 * Por que existe: rejeitar ação sem formulário legítimo do painel.
 */
function csrf_ok(): bool
{
    $sent = (string) ($_POST['csrf'] ?? '');
    $real = (string) ($_SESSION['csrf'] ?? '');
    return $real !== '' && hash_equals($real, $sent);
}

/**
 * Para que serve: devolve inputs hidden csrf, action e back para formulários.
 * Onde entra: views com <form method="post"> em todo o painel.
 * Por que existe: padronizar três campos obrigatórios em cada envio.
 */
function csrf_fields(string $action): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'
        . '<input type="hidden" name="action" value="' . e($action) . '">'
        . '<input type="hidden" name="back" value="' . e(csrf_back_url()) . '">';
}

/**
 * Para que serve: retorna ' selected' para <option> quando valores coincidem.
 * Onde entra: selects de status, motorista e filtros nas views PHP.
 * Por que existe: evitar echo manual de selected em cada option.
 */
function sel(mixed $a, mixed $b): string
{
    return (string) $a === (string) $b ? ' selected' : '';
}

/**
 * Para que serve: traduz código interno de status para rótulo em português.
 * Onde entra: tabelas, badges e PDFs que mostram estado da reserva ou cadastro.
 * Por que existe: um mapa central de status para UI e relatórios.
 */
function status_label(string $status): string
{
    return match ($status) {
        'pendente' => 'Pendente',
        'reserva' => 'Reserva',
        'andamento' => 'Em andamento',
        'concluida' => 'Concluída',
        'noshow' => 'No-show',
        'cancelada' => 'Cancelada',
        'ativo' => 'Ativo',
        'inativo' => 'Inativo',
        'manutencao' => 'Manutenção',
        'pago' => 'Pago',
        'aberto' => 'Em aberto',
        'recebido' => 'Recebido',
        'previsto' => 'Previsto',
        'aprovada' => 'Aprovada',
        'recusada' => 'Recusada',
        'nova' => 'Nova',
        default => $status,
    };
}

/**
 * Para que serve: gera <span class="badge"> com classe e texto do status.
 * Onde entra: colunas de status em reservas, motoristas e financeiro.
 * Por que existe: HTML consistente de chips coloridos por estado.
 */
function status_badge(string $status): string
{
    return '<span class="badge badge-' . e($status) . '">' . e(status_label($status)) . '</span>';
}

/**
 * Para que serve: lista códigos e rótulos de status usados em filtros de reservas.
 * Onde entra: tela reservas, lixo e index.php ao montar filtro estado.
 * Por que existe: opções do select alinhadas aos status reais das viagens.
 * @return array<string, string>
 */
function status_reserva_lista(): array
{
    return [
        'pendente' => 'Pendente',
        'reserva' => 'Reserva',
        'andamento' => 'Em andamento',
        'concluida' => 'Concluída',
        'noshow' => 'No-show',
        'cancelada' => 'Cancelada',
    ];
}

/**
 * Para que serve: formata variação percentual como pill HTML (↑ verde / ↓ vermelho).
 * Onde entra: dashboards de métricas e financeiro em views/charts.
 * Por que existe: comparativo visual rápido entre períodos.
 */
function delta_pill(float $pct): string
{
    if (abs($pct) < 0.05) {
        return '<span class="pill">0.0%</span>';
    }
    $up = $pct > 0;
    $cls = $up ? 'pill-up' : 'pill-down';
    $sign = $up ? '+' : '-';
    return '<span class="pill ' . $cls . '">' . $sign . number_format(abs($pct), 1, '.', '') . '%</span>';
}

/**
 * Para que serve: imprime cabeçalho padrão da página (título, ícone, ações).
 * Onde entra: início das views listadas em route_map / nav.php.
 * Por que existe: layout uniforme sem copiar HTML do page-head em cada arquivo.
 */
function view_head(string $actionsHtml = '', string $subtitleHtml = ''): void
{
    global $route;
    $sub = $subtitleHtml !== '' ? $subtitleHtml : e((string) ($route['subtitle'] ?? ''));
    echo '<div class="page-head">';
    echo '<div class="page-title"><span class="page-ico">' . icon((string) $route['icon']) . '</span><div>';
    echo '<h1>' . e((string) $route['title']) . '</h1>';
    if ($sub !== '') {
        echo '<p class="lead">' . $sub . '</p>';
    }
    echo '</div></div>';
    if ($actionsHtml !== '') {
        echo '<div class="page-actions">' . $actionsHtml . '</div>';
    }
    echo '</div>';
}

/**
 * Para que serve: HTML de estado vazio (lista sem registros).
 * Onde entra: views quando array de dados veio vazio após load_db.
 * Por que existe: mensagem amigável padronizada em vez de tabela vazia.
 */
function empty_box(string $iconName, string $title, string $text): string
{
    return '<p class="empty-box"><strong>' . e($title) . '.</strong> ' . e($text) . '</p>';
}

/**
 * Para que serve: delega para operation_seed() o array inicial de demonstração.
 * Onde entra: normalize_db quando banco ilegível, reset_demo e primeiro store_gravar.
 * Por que existe: ponto único em bootstrap para falar com ops/operation_seed.
 */
function seed_data(): array
{
    $db = operation_seed();
    if (!painel_zerado()) {
        return $db;
    }
    foreach (['transfers', 'lixo_reservas', 'motoristas', 'clientes', 'veiculos', 'lancamentos', 'grupos', 'notas', 'mot_solic', 'inbox', 'mensagens', 'zonas', 'whatsapp_envios', 'campanhas'] as $lista) {
        $db[$lista] = [];
    }
    foreach ($db['seq'] as $chave => $valor) {
        $db['seq'][$chave] = 1;
    }
    foreach (['nome', 'razao', 'cnpj', 'telefone', 'whatsapp', 'email', 'endereco', 'rep_legal', 'pix', 'dono_nome', 'dono_email', 'dono_telefone', 'assinatura_nome', 'atendente_nome', 'atendente_fone', 'comp_principal', 'comp_rodape'] as $campo) {
        if (array_key_exists($campo, $db['settings'])) {
            $db['settings'][$campo] = $campo === 'nome' ? 'Painel' : '';
        }
    }
    return $db;
}

/**
 * Para que serve: transforma nome em login slug (a.z sem acentos) para motorista.
 * Onde entra: credenciais_motorista e cadastro de funcionários.
 * Por que existe: login legível quando não há e-mail cadastrado.
 */
function slug_usuario(string $nome): string
{
    $map = [
        'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a',
        'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c',
    ];
    $s = strtr(mb_strtolower($nome), $map);
    $s = preg_replace('/[^a-z0-9]+/', '.', $s) ?? '';
    $s = trim($s, '.');
    return $s !== '' ? $s : 'motorista';
}

/**
 * Para que serve: garante login único entre admin, motoristas e e-mails.
 * Onde entra: credenciais_motorista ao sugerir usuário novo.
 * Por que existe: evitar colisão de login no portal do motorista.
 */
function unique_usuario(array $db, string $base, int $ignoreId): string
{
    $taken = [mb_strtolower((string) ($db['settings']['usuario'] ?? 'admin')) => true];
    foreach ($db['motoristas'] as $m) {
        if ((int) ($m['id'] ?? 0) === $ignoreId || empty($m['usuario'])) {
            continue;
        }
        $taken[mb_strtolower((string) $m['usuario'])] = true;
        $email = mb_strtolower(trim((string) ($m['email'] ?? '')));
        if ($email !== '') {
            $taken[$email] = true;
        }
    }
    $candidate = $base !== '' ? $base : 'motorista';
    $n = 2;
    while (isset($taken[mb_strtolower($candidate)])) {
        $candidate = $base . $n;
        $n++;
    }
    return $candidate;
}

/**
 * Para que serve: verifica se e-mail ou login já pertence a outro motorista.
 * Onde entra: validação em update_motorista / add_motorista no ops.
 * Por que existe: um e-mail não pode logar em duas fichas diferentes.
 */
function email_motorista_em_uso(array $db, string $email, int $ignoreId = 0): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '') {
        return false;
    }
    foreach ($db['motoristas'] as $m) {
        if ((int) ($m['id'] ?? 0) === $ignoreId) {
            continue;
        }
        if (mb_strtolower(trim((string) ($m['email'] ?? ''))) === $email) {
            return true;
        }
        if (mb_strtolower(trim((string) ($m['usuario'] ?? ''))) === $email) {
            return true;
        }
    }
    return false;
}

/**
 * Para que serve: gera senha aleatória curta para novo motorista.
 * Onde entra: credenciais_motorista quando o admin não digitou senha manual.
 * Por que existe: credencial inicial forte sem depender do admin inventar na hora.
 * Token de senha do motorista — o admin vê só uma vez, na faixa fixa do topo.
 */
function token_senha_motorista(): string
{
    $alfa = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = '';
    $max = strlen($alfa) - 1;
    for ($i = 0; $i < 10; $i++) {
        $out .= $alfa[random_int(0, $max)];
    }
    return $out;
}

/**
 * Para que serve: define usuario, senha e link de acesso único do motorista.
 * Onde entra: normalize_db e ações de salvar motorista.
 * Por que existe: todo motorista ativo precisa portal e token acesso de 32 hex.
 */
function credenciais_motorista(array &$db, array $mot, string $usuario = '', string $senha = ''): array
{
    $email = mb_strtolower(trim((string) ($mot['email'] ?? '')));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $mot['email'] = $email;
        // Login do portal = e-mail cadastrado.
        $mot['usuario'] = $email;
    } else {
        $base = $usuario !== '' ? $usuario : (string) ($mot['nome'] ?? 'motorista');
        if (str_contains($base, '@') && filter_var(mb_strtolower(trim($base)), FILTER_VALIDATE_EMAIL)) {
            $mot['usuario'] = mb_strtolower(trim($base));
            $mot['email'] = $mot['usuario'];
        } else {
            $mot['usuario'] = unique_usuario($db, slug_usuario($base), (int) ($mot['id'] ?? 0));
        }
    }
    if ($senha === '') {
        $senha = token_senha_motorista();
    }
    $mot['senha'] = $senha;
    if (!preg_match('/^[a-f0-9]{32}$/', strtolower((string) ($mot['acesso'] ?? '')))) {
        $mot['acesso'] = bin2hex(random_bytes(16));
    }
    return $mot;
}

/**
 * Para que serve: calcula datas de/até para load_db da agenda mensal (grade + folga).
 * Onde entra: index.php quando current=agenda e há ?mes=YYYY-MM.
 * Por que existe: buscar no banco só viagens do calendário visível, não o ano inteiro.
 */
function agenda_intervalo(string $mes = ''): array
{
    if (!preg_match('/^\d{4}-\d{2}$/', $mes)) {
        $mes = today()->format('Y-m');
    }
    $cursor = DateTimeImmutable::createFromFormat('!Y-m-d', $mes . '-01', new DateTimeZone('America/Sao_Paulo'));
    if (!$cursor) {
        $cursor = today()->modify('first day of this month');
    }
    $gridStart = $cursor->modify('-' . (int) $cursor->format('w') . ' days');
    $gridFim = $gridStart->modify('+41 days');
    $hoje = today();
    $limite = $hoje->modify('+30 days');
    $de = $gridStart < $hoje ? $gridStart : $hoje;
    $ate = $gridFim > $limite ? $gridFim : $limite;
    return [$de->format('Y-m-d'), $ate->format('Y-m-d')];
}

/**
 * Para que serve: lê ou grava cookie da vista agenda (calendário, kanban, lista).
 * Onde entra: index.php ao renderizar página agenda sem fragmento PDF/reserva.
 * Por que existe: preferência de visualização persiste entre visitas no mesmo browser.
 * Modelo da agenda: mês, quadro ou lista. Fica salvo neste navegador até trocar.
 */
function agenda_vista_fixar(): string
{
    $permitidas = ['calendario', 'kanban', 'lista'];
    $pedida = (string) ($_GET['vista'] ?? '');
    if (in_array($pedida, $permitidas, true)) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        setcookie('fln_agenda_vista', $pedida, [
            'expires' => time() + 400 * 86400,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE['fln_agenda_vista'] = $pedida;
        return $pedida;
    }
    $salva = (string) ($_COOKIE['fln_agenda_vista'] ?? '');
    return in_array($salva, $permitidas, true) ? $salva : 'calendario';
}

/**
 * Para que serve: saneia estrutura do JSON (transfers, settings, seeds, motoristas).
 * Onde entra: load_db após store_ler e modo local $_SESSION['db'].
 * Por que existe: versões antigas do schema e RPC compacto viram formato das views.
 */
function normalize_db(array $db): array
{
    $inicio = microtime(true);
    $menu = (string) ($db['_menu'] ?? '');
    unset($db['_menu']);
    if ($menu !== '') {
        $GLOBALS['fln_menu'] = true;
    }
    if (isset($db['_lista']) && is_array($db['_lista'])) {
        $GLOBALS['fln_lista'] = $db['_lista'];
    }
    unset($db['_lista']);
    if (isset($db['transfers']['c'], $db['transfers']['r']) && is_array($db['transfers']['c']) && is_array($db['transfers']['r'])) {
        $db['transfers'] = transfers_expandir($db['transfers']);
    }
    if (!isset($db['transfers']) || !is_array($db['transfers'])) {
        $db['transfers'] = [];
    }
    if (!isset($db['lancamentos']) || !is_array($db['lancamentos'])) {
        $db['lancamentos'] = [];
    }
    $legivel = isset($db['transfers'], $db['settings'], $db['motoristas'])
        && is_array($db['transfers'])
        && is_array($db['settings'])
        && is_array($db['motoristas']);
    if (!$legivel) {
        $normalizado = seed_data();
        perf_add('normalize_ms', (microtime(true) - $inicio) * 1000);
        return $normalizado;
    }
    $db['schema'] = max(2, (int) ($db['schema'] ?? 0));
    $tplIds = array_column($db['templates'] ?? [], 'id');
    $autoIds = array_column($db['automacoes'] ?? [], 'id');
    $precisaSeed = !array_key_exists('contrato_modelo', $db['settings'])
        || !array_key_exists('wa_status', $db['settings'])
        || array_diff(['confirmacao', 'lembrete', 'caminho', 'mot_d1', 'mot_dia'], $tplIds) !== []
        || array_diff(['confirmacao', 'lembrete', 'caminho', 'resumo', 'whatsapp_criacao', 'whatsapp_d1', 'whatsapp_dia'], $autoIds) !== [];
    if ($precisaSeed) {
        $seed = seed_data();
        foreach ($seed['settings'] as $key => $value) {
            if (!array_key_exists($key, $db['settings'])) {
                $db['settings'][$key] = $value;
            }
        }
        foreach ($seed['templates'] as $tpl) {
            if (!in_array($tpl['id'], $tplIds, true)) {
                $db['templates'][] = $tpl;
            }
        }
        foreach ($seed['automacoes'] as $row) {
            if (!in_array($row['id'], $autoIds, true)) {
                $db['automacoes'][] = $row;
            }
        }
    }
    if (($db['settings']['nome'] ?? '') === 'E-Transporte.pro') {
        $db['settings']['nome'] = 'Transfer FLN';
    }
    if (trim((string) ($db['settings']['uazapi_admin_token'] ?? '')) === '') {
        $envAdmin = trim(env_valor('UAZAPI_ADMIN_TOKEN', ''));
        if ($envAdmin !== '') {
            $db['settings']['uazapi_admin_token'] = $envAdmin;
        }
    }
    if (!isset($db['whatsapp_envios']) || !is_array($db['whatsapp_envios'])) {
        $db['whatsapp_envios'] = [];
    }
    if (!isset($db['mensagens']) || !is_array($db['mensagens'])) {
        $db['mensagens'] = [];
    }
    campanha_store_garantir($db);
    $GLOBALS['fln_acesso_novo'] = false;
    $GLOBALS['fln_vapid_novo'] = false;
    $GLOBALS['fln_chat_novo'] = false;
    $GLOBALS['fln_lixo_novo'] = false;
    $GLOBALS['fln_ia_operador_novo'] = false;
    foreach ([
        'notif_reserva' => true,
        'notif_solicitacao' => true,
        'notif_cancelamento' => true,
        'notif_status' => false,
        'notif_som' => true,
        'notif_vibrar' => true,
        'ia_voz_ativa' => false,
        'ia_modelo' => 'gpt-4.1-nano',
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
        'webhook_dominios' => [],
        'atendente_nome' => 'Matheus Brum',
        'atendente_fone' => '(48) 99967-2557',
        'dono_nome' => 'Matheus Brum',
        'dono_email' => 'matheusbrumds@gmail.com',
        'dono_telefone' => '(48) 99967-2557',
    ] as $chaveNotif => $valorNotif) {
        if (!array_key_exists($chaveNotif, $db['settings'])) {
            $db['settings'][$chaveNotif] = $valorNotif;
        }
    }
    if (empty($db['settings']['wa_cfg_v2'])) {
        $db['settings']['wa_mostrar_digitando'] = true;
        $db['settings']['wa_online_ativo'] = true;
        $db['settings']['wa_online_inicio'] = (string) ($db['settings']['wa_online_inicio'] ?? '06:00') ?: '06:00';
        $db['settings']['wa_online_fim'] = (string) ($db['settings']['wa_online_fim'] ?? '22:00') ?: '22:00';
        $db['settings']['wa_avaliacao_auto'] = true;
        $db['settings']['chat_ia_ativa'] = true;
        $db['settings']['wa_cfg_reserva_ok'] = true;
        $db['settings']['wa_cfg_v2'] = true;
    }
    if (function_exists('atendimento_store_garantir')) {
        atendimento_store_garantir($db);
    }
    // Normaliza chaves antigas de telefone (com/sem 9) uma vez.
    if (empty($db['settings']['wa_atend_norm_v1']) && function_exists('atendimento_fone_chave') && isset($db['atendimento']['por_fone']) && is_array($db['atendimento']['por_fone'])) {
        $novo = [];
        foreach ($db['atendimento']['por_fone'] as $foneAntigo => $ctx) {
            if (!is_array($ctx)) {
                continue;
            }
            $chave = atendimento_fone_chave((string) $foneAntigo);
            if ($chave === '') {
                continue;
            }
            $novo[$chave] = isset($novo[$chave]) && is_array($novo[$chave])
                ? array_merge($novo[$chave], $ctx)
                : $ctx;
        }
        $db['atendimento']['por_fone'] = $novo;
        $db['settings']['wa_atend_norm_v1'] = true;
    }
    if (function_exists('ia_operador_garantir')) {
        ia_operador_garantir($db);
    }
    if (!isset($db['push']) || !is_array($db['push'])) {
        $db['push'] = [];
    }
    if (!isset($db['avisos']) || !is_array($db['avisos'])) {
        $db['avisos'] = [];
    }
    if (!isset($db['grupos']) || !is_array($db['grupos'])) {
        $db['grupos'] = [];
    }
    if (!isset($db['inbox']) || !is_array($db['inbox'])) {
        $db['inbox'] = [];
    }
    if (!isset($db['mot_solic']) || !is_array($db['mot_solic'])) {
        $db['mot_solic'] = [];
    } else {
        $db['mot_solic'] = array_values(array_filter($db['mot_solic'], 'is_array'));
    }
    if (!isset($db['veiculos']) || !is_array($db['veiculos'])) {
        $db['veiculos'] = [];
    }
    if (!isset($db['acessos']) || !is_array($db['acessos'])) {
        $db['acessos'] = [];
    }
    lixo_reservas_garantir($db);
    chat_store_garantir($db);
    if (!isset($db['seq']) || !is_array($db['seq'])) {
        $db['seq'] = [];
    }
    if (!isset($db['seq']['aviso'])) {
        $db['seq']['aviso'] = 1;
    }
    if (!isset($db['seq']['mot_solic'])) {
        $maiorSolic = 0;
        foreach ($db['mot_solic'] as $solic) {
            $maiorSolic = max($maiorSolic, (int) ($solic['id'] ?? 0));
        }
        $db['seq']['mot_solic'] = $maiorSolic + 1;
    }
    if (!isset($db['notas']) || !is_array($db['notas'])) {
        $db['notas'] = [];
    }
    $db['notas'] = array_values(array_filter($db['notas'], 'is_array'));
    if (!isset($db['seq']['nota'])) {
        $maxNota = 0;
        foreach ($db['notas'] as $nota) {
            $maxNota = max($maxNota, (int) ($nota['id'] ?? 0));
        }
        $db['seq']['nota'] = $maxNota + 1;
    }
    push_vapid_garantir($db);
    foreach ($db['motoristas'] as &$mot) {
        if (empty($mot['usuario'])) {
            $mot = credenciais_motorista($db, $mot, '', (string) ($mot['senha'] ?? ''));
            $GLOBALS['fln_acesso_novo'] = true;
        } elseif (!preg_match('/^[a-f0-9]{32}$/', strtolower((string) ($mot['acesso'] ?? '')))) {
            $mot['acesso'] = bin2hex(random_bytes(16));
            $GLOBALS['fln_acesso_novo'] = true;
        }
    }
    unset($mot);
    perf_add('normalize_ms', (microtime(true) - $inicio) * 1000);
    return $db;
}

/**
 * Para que serve: grava no banco acessos/tokens gerados na normalização, só em POST.
 * Onde entra: fim de normalize_db quando fln_acesso_novo ou similares estão setados.
 * Por que existe: abrir tela GET não pode disparar save_db lento só por normalizar.
 */
function persistir_acesso_motorista(array $db): array
{
    if (empty($GLOBALS['fln_acesso_novo']) && empty($GLOBALS['fln_vapid_novo']) && empty($GLOBALS['fln_chat_novo']) && empty($GLOBALS['fln_lixo_novo']) && empty($GLOBALS['fln_ia_operador_novo'])) {
        return $db;
    }
    // Abrir a tela não pode gravar: a gravação segura o banco e a página fica carregando.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        return $db;
    }
    $gravar = $db;
    if (!empty($GLOBALS['fln_menu'])) {
        unset($gravar['transfers'], $gravar['lancamentos']);
    }
    $GLOBALS['fln_acesso_novo'] = false;
    $GLOBALS['fln_vapid_novo'] = false;
    $GLOBALS['fln_chat_novo'] = false;
    $GLOBALS['fln_lixo_novo'] = false;
    $GLOBALS['fln_ia_operador_novo'] = false;
    try {
        save_db($gravar, 'acesso_motorista');
    } catch (Throwable $e) {
        error_log('fln acesso: ' . $e->getMessage());
    }
    return $db;
}

/**
 * Para que serve: rate limit por IP/sessão em arquivo temp (ex.: rastreio público).
 * Onde entra: index.php em ?p=rastrear POST e outros endpoints sem login.
 * Por que existe: proteção leve contra abuso sem consultar Supabase.
 * Limite local por sessão. Não consulta o banco.
 */
function fln_ritmo(string $acao, int $limite, int $janela): bool
{
    $limite = max(1, $limite);
    $janela = max(1, $janela);
    $quem = session_id();
    if ($quem === '') {
        $quem = (string) ($_SERVER['REMOTE_ADDR'] ?? 'sem');
    }
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fln-ritmo';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $path = $dir . DIRECTORY_SEPARATOR . hash('sha256', $acao . '|' . $quem) . '.json';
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
        $cortes = array_values(array_filter($cortes, static fn(mixed $t): bool => is_int($t) && $t > $agora - $janela));
        if (count($cortes) >= $limite) {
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

/**
 * Para que serve: rate limit por usuário logado guardado em $_SESSION['fln_ritmo'].
 * Onde entra: index.php em bursts de PDF, POSTs e fragment reserva.
 * Por que existe: frear cliques repetidos sem bloquear outros usuários no mesmo servidor.
 * Limite na sessão de quem está logado. Vale entre servidores; o arquivo temporário não.
 */
function fln_ritmo_usuario(string $acao, int $limite, int $janela, int $intervalo = 0): bool
{
    $limite = max(1, $limite);
    $janela = max(1, $janela);
    $intervalo = max(0, $intervalo);
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return false;
    }
    $agora = time();
    $tudo = $_SESSION['fln_ritmo'] ?? [];
    if (!is_array($tudo)) {
        $tudo = [];
    }
    $lista = $tudo[$acao] ?? [];
    if (!is_array($lista)) {
        $lista = [];
    }
    $lista = array_values(array_filter($lista, static fn (mixed $t): bool => is_int($t) && $t > $agora - $janela));
    $ultimo = 0;
    foreach ($lista as $t) {
        if ($t > $ultimo) {
            $ultimo = $t;
        }
    }
    if (($intervalo > 0 && $ultimo > 0 && ($agora - $ultimo) < $intervalo) || count($lista) >= $limite) {
        $tudo[$acao] = array_slice($lista, -20);
        $_SESSION['fln_ritmo'] = $tudo;
        return false;
    }
    $lista[] = $agora;
    $tudo[$acao] = array_slice($lista, -20);
    $_SESSION['fln_ritmo'] = $tudo;
    return true;
}

/**
 * Para que serve: ponto principal de leitura do “banco” (Supabase ou sessão demo).
 * Onde entra: index.php antes de renderizar view e handle_post antes de com_db.
 * Por que existe: escolhe remoto/local, cache da requisição e modo casca/corridas/financeiro.
 */
function load_db(bool $fresh = false, bool $completo = false, string $modo = '', string $de = '', string $ate = '', int $idTrip = 0, array $lista = []): array
{
    if (!$fresh && $modo === '' && empty($GLOBALS['fln_menu']) && ($cache = db_request_cache()) !== null && (!$completo || db_cache_completo())) {
        perf_count('db_cache_hits');
        return $cache;
    }
    $inicio = microtime(true);
    if (store_remoto()) {
        $dados = store_ler($completo, $modo, $de, $ate, $idTrip, true, $lista);
        if ($dados === null) {
            $inicial = normalize_db(seed_data());
            try {
                store_gravar($inicial, 'inicializar');
            } catch (BancoConflito) {
                return load_db();
            }
            db_request_cache($inicial);
            db_cache_completo(true);
            perf_add('load_db_ms', (microtime(true) - $inicio) * 1000);
            return $inicial;
        }
        $normalizado = persistir_acesso_motorista(normalize_db($dados));
        db_request_cache($normalizado);
        db_cache_completo($completo);
        perf_add('load_db_ms', (microtime(true) - $inicio) * 1000);
        return $normalizado;
    }
    if (!isset($_SESSION['db']) || !is_array($_SESSION['db'])) {
        $_SESSION['db'] = seed_data();
    }
    $_SESSION['db'] = persistir_acesso_motorista(normalize_db($_SESSION['db']));
    db_request_cache($_SESSION['db']);
    db_cache_completo(true);
    perf_add('load_db_ms', (microtime(true) - $inicio) * 1000);
    return $_SESSION['db'];
}

/**
 * Para que serve: normaliza telefone brasileiro para dígitos com DDI 55 e 9º dígito.
 * Onde entra: fila WhatsApp, comunicar reserva e uazapi antes de enviar.
 * Por que existe: UAZAPI exige número único; formulários vêm em formatos variados.
 */
function wa_number(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
    }
    if ($digits !== '' && !str_starts_with($digits, '55') && strlen($digits) <= 11) {
        $digits = '55' . $digits;
    }
    // Celular BR sem o 9º dígito → padroniza (mesmo critério do atendimento).
    if (strlen($digits) === 12 && str_starts_with($digits, '55')) {
        $resto = substr($digits, 4);
        if (strlen($resto) === 8 && $resto !== '' && $resto[0] >= '6') {
            $digits = substr($digits, 0, 4) . '9' . $resto;
        }
    }
    return $digits;
}

/**
 * Para que serve: envia mensagem de texto via API UAZAPI.
 * Onde entra: whatsapp_enviar_manual e chat quando não é documento.
 * Por que existe: encapsula path /send/text e validação de texto vazio.
 */
function uazapi_send_text(string $base, string $token, string $number, string $text, int $timeout = 20): array
{
    return uazapi_send_json($base, $token, '/send/text', [
        'number' => $number,
        'text' => $text,
    ], $timeout, $text === '');
}

/**
 * Para que serve: envia PDF da reserva como documento WhatsApp em base64.
 * Onde entra: botão PDF nos cards de comunicação ao motorista.
 * Por que existe: roteiro em PDF sem expor URL pública do arquivo.
 */
function uazapi_send_document(string $base, string $token, string $number, string $pdfBytes, string $docName, string $caption = '', int $timeout = 25): array
{
    if ($pdfBytes === '') {
        return [false, 'PDF vazio.'];
    }
    $file = 'data:application/pdf;base64,' . base64_encode($pdfBytes);
    return uazapi_send_json($base, $token, '/send/media', [
        'number' => $number,
        'type' => 'document',
        'file' => $file,
        'docName' => $docName !== '' ? $docName : 'reserva.pdf',
        'mimetype' => 'application/pdf',
        'text' => $caption,
    ], $timeout, false);
}

/**
 * Para que serve: POST JSON genérico à instância UAZAPI com tratamento de erro HTTP.
 * Onde entra: uazapi_send_text, uazapi_send_document e includes/uazapi.php.
 * Por que existe: um só lugar para SSL, token header e mensagens de falha.
 */
function uazapi_send_json(string $base, string $token, string $path, array $payload, int $timeout = 20, bool $bloquearTextoVazio = false): array
{
    $base = rtrim(trim($base), '/');
    if (!preg_match('#^https://#i', $base)) {
        return [false, 'Informe a URL da instância começando com https://'];
    }
    if ($token === '' || ($payload['number'] ?? '') === '') {
        return [false, 'Token ou número em branco.'];
    }
    if ($bloquearTextoVazio && trim((string) ($payload['text'] ?? '')) === '') {
        return [false, 'Texto em branco.'];
    }
    if (!function_exists('curl_init')) {
        return [false, 'O PHP deste computador não tem cURL.'];
    }
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'token: ' . $token],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => max(2, $timeout),
        CURLOPT_CONNECTTIMEOUT => min(5, max(1, $timeout)),
    ]);
    uazapi_curl_apply_ssl($ch);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) {
        return [false, $err !== '' ? $err : 'Sem resposta da UAZAPI.'];
    }
    if ($code < 200 || $code >= 300) {
        $snippet = trim(strip_tags((string) $body));
        if (strlen($snippet) > 140) {
            $snippet = substr($snippet, 0, 140);
        }
        return [false, 'UAZAPI respondeu HTTP ' . $code . ($snippet !== '' ? ' — ' . $snippet : '')];
    }
    return [true, 'Enviado'];
}

/**
 * Para que serve: verifica se URL e token da instância UAZAPI estão preenchidos.
 * Onde entra: whatsapp_configurado antes de enfileirar ou enviar.
 * Por que existe: não tentar cURL sem credencial nas settings.
 */
function whatsapp_pronto(array $db): bool
{
    return trim((string) ($db['settings']['uazapi_url'] ?? '')) !== ''
        && trim((string) ($db['settings']['uazapi_token'] ?? '')) !== '';
}

/**
 * Para que serve: indica se WhatsApp automático está ligado nas settings e pronto.
 * Onde entra: disparar_pendentes, cron e botão comunicar.
 * Por que existe: flag whatsapp_ativo separada da mera presença de token.
 */
function whatsapp_configurado(array $db): bool
{
    return !empty($db['settings']['whatsapp_ativo']) && whatsapp_pronto($db);
}

/**
 * Para que serve: monta itens pendentes de lembrete D-1 e dia da viagem aos motoristas.
 * Onde entra: disparar_pendentes e painel comunicador ao simular envios.
 * Por que existe: respeita automações, duplicatas do dia e telefone válido.
 */
function whatsapp_fila(array $db, bool $manual): array
{
    $now = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
    $hoje = $now->format('Y-m-d');
    $amanha = $now->modify('+1 day')->format('Y-m-d');
    $cfgOk = whatsapp_configurado($db);
    $alvos = [
        'd1' => [$amanha, 'whatsapp_d1', 'mot_d1', 'WhatsApp · 1 dia antes'],
        'dia' => [$hoje, 'whatsapp_dia', 'mot_dia', 'WhatsApp · no dia'],
    ];
    $motPorId = [];
    foreach ($db['motoristas'] as $row) {
        $motPorId[(int) $row['id']] = $row;
    }
    $fila = [];
    foreach ($db['transfers'] as $trip) {
        if (!in_array((string) $trip['status'], ['pendente', 'reserva', 'andamento'], true)) {
            continue;
        }
        foreach (agenda_legs($trip) as $leg) {
            foreach ($alvos as $tipo => $alvo) {
                if ((string) $leg['data'] !== $alvo[0] || !auto_on($db, $alvo[1]) || ($tipo === 'dia' && !empty($leg['passou']))) {
                    continue;
                }
                foreach (motoristas_do_trecho($trip, (string) $leg['kind']) as $mid) {
                    if (isset($motPorId[$mid]) && (string) ($motPorId[$mid]['status'] ?? 'ativo') === 'ativo') {
                        $fila[] = [$trip, $leg, $tipo, $motPorId[$mid]];
                    }
                }
            }
        }
    }
    $itens = [];
    $jaHoje = whatsapp_cards_enviados_hoje($db);
    foreach ($fila as [$trip, $leg, $tipo, $mot]) {
        [, , $tplId, $titulo] = $alvos[$tipo];
        $mid = (int) $mot['id'];
        if (isset($jaHoje[(int) $trip['id'] . '|' . $mid . '|' . $leg['label']])) {
            continue;
        }
        $key = (int) $trip['id'] . '|' . $tipo . '|' . $mid . '|' . $leg['data'] . ' ' . $leg['hora'] . '|' . $leg['label'];
        $prev = $db['whatsapp_envios'][$key] ?? null;
        if (is_array($prev) && !empty($prev['ok'])) {
            continue;
        }
        if (is_array($prev)) {
            $tentou = strtotime((string) ($prev['em'] ?? '')) ?: 0;
            $esperar = !empty($prev['enviando']) ? 180 : 600;
            if (!$manual && (!$cfgOk || ($tentou > 0 && (time() - $tentou) < $esperar))) {
                continue;
            }
            if ($manual && !empty($prev['enviando']) && (time() - $tentou) < 180) {
                continue;
            }
        }
        $tripLeg = $trip;
        $tripLeg['data'] = $leg['data'];
        $tripLeg['hora'] = $leg['hora'];
        if ($leg['kind'] === 'volta' && (string) ($trip['tipo'] ?? '') === 'ida_volta') {
            $tripLeg['origem'] = (string) $trip['destino'];
            $tripLeg['destino'] = (string) $trip['origem'];
        }
        $tripLeg['motorista_id'] = $mid;
        $tripLeg['esconder_valores'] = true;
        $itens[$key] = [
            'key' => $key,
            'tipo' => $tipo,
            'papel' => 'motorista',
            'titulo' => $titulo,
            'viagem' => (int) $trip['id'],
            'trecho' => (string) $leg['label'],
            'motorista' => (string) $mot['nome'],
            'nome' => (string) $mot['nome'],
            'telefone' => (string) ($mot['telefone'] ?? ''),
            'numero' => wa_number((string) ($mot['telefone'] ?? '')),
            'texto' => reserva_texto_motorista($db, $tripLeg, (string) $leg['label'], (string) $mot['nome']),
            'pdf' => true,
            'pdf_nome' => 'reserva-' . (int) $trip['id'] . '-' . preg_replace('/[^A-Za-z0-9_-]+/', '', (string) $leg['label']) . '.pdf',
            'trip_leg' => $tripLeg,
        ];
    }
    return array_values($itens);
}

/**
 * Para que serve: envia um item da fila automática (delega ao card manual).
 * Onde entra: disparar_pendentes dentro de com_db no cron.
 * Por que existe: mesma lógica de card interativo para lembretes agendados.
 */
function whatsapp_enviar(array &$db, array $item, int $timeout): array
{
    if (!whatsapp_configurado($db)) {
        return [false, 'WhatsApp não enviado: configure a URL e o token da UAZAPI em Configurações e ligue o envio.'];
    }
    if (strlen($item['numero']) < 12) {
        return [false, 'Telefone do motorista incompleto.'];
    }
    // Card interativo (botões + IA só desta reserva); PDF sob demanda no botão.
    return whatsapp_enviar_manual($db, $item + ['papel' => $item['papel'] ?? 'motorista'], $timeout);
}

/**
 * Para que serve: índice de envios WhatsApp já OK hoje por reserva/motorista/trecho.
 * Onde entra: whatsapp_fila e comunicar para pular duplicata no mesmo dia.
 * Por que existe: cron e botão manual não devem spammar o mesmo card.
 * Cards já entregues hoje para a mesma reserva, motorista e trecho (criação ou lembrete).
 */
function whatsapp_cards_enviados_hoje(array $db): array
{
    $hoje = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
    $idx = [];
    foreach ($db['whatsapp_envios'] ?? [] as $key => $prev) {
        if (!is_array($prev) || empty($prev['ok'])) {
            continue;
        }
        if (!str_starts_with((string) ($prev['em'] ?? ''), $hoje)) {
            continue;
        }
        $key = (string) $key;
        if (str_starts_with($key, 'mot:')) {
            $p = explode(':', $key);
            if (count($p) >= 4) {
                $tripId = (int) array_pop($p);
                $mid = (int) ($p[1] ?? 0);
                $label = implode(':', array_slice($p, 2));
                $idx[$tripId . '|' . $mid . '|' . $label] = true;
            }
            continue;
        }
        $partes = explode('|', $key);
        if (count($partes) >= 5) {
            $idx[(int) $partes[0] . '|' . (int) $partes[2] . '|' . $partes[4]] = true;
        }
    }
    return $idx;
}

/**
 * Para que serve: grava resultado do envio em whatsapp_envios e histórico mensagens.
 * Onde entra: após uazapi em disparar_pendentes e comunicar_reserva.
 * Por que existe: auditoria no painel e backoff em falhas na fila.
 */
function whatsapp_registrar(array &$db, array $item, bool $ok, string $detalhe): void
{
    $agora = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i');
    $db['whatsapp_envios'][$item['key']] = ['ok' => $ok, 'em' => $agora];
    $db['mensagens'][] = [
        'id' => $db['seq']['mensagem']++,
        'quando' => $agora,
        'titulo' => $item['titulo'],
        'para' => ($item['nome'] ?? $item['motorista']) . ' · ' . ($item['numero'] !== '' ? $item['numero'] : $item['telefone']),
        'texto' => $item['texto'],
        'viagem' => $item['viagem'],
        'canal' => 'whatsapp',
        'status' => $ok ? 'enviado' : 'falha',
        'detalhe' => $detalhe,
    ];
}

/**
 * Para que serve: acha o primeiro telefone não vazio em chaves comuns do cadastro.
 * Onde entra: montagem de itens comunicar motorista/cliente.
 * Por que existe: formulários usam nomes de campo diferentes (telefone, whatsapp…).
 */
function fone_pessoa(array $pessoa): string
{
    foreach (['telefone', 'whatsapp', 'celular', 'fone'] as $chave) {
        $valor = trim((string) ($pessoa[$chave] ?? ''));
        if ($valor !== '') {
            return $valor;
        }
    }
    return '';
}

/**
 * Para que serve: monta estrutura de um card WhatsApp para um motorista e trecho.
 * Onde entra: itens_comunicar_reserva e destinatarios_comunicar.
 * Por que existe: payload uniforme para envio manual e fila (texto, PDF, key).
 */
function item_comunicar_motorista(array $db, array $trip, array $mot, string $trecho, bool $opcional): array
{
    $mid = (int) ($mot['id'] ?? 0);
    $nomeMot = (string) ($mot['nome'] ?? '');
    $fone = fone_pessoa($mot);
    $tripLeg = $trip;
    $tripLeg['motorista_id'] = $mid;
    $tripLeg['esconder_valores'] = true;
    $rotulo = $trecho !== '' ? $trecho : 'Reserva';
    return [
        'key' => 'mot:' . $mid . ':' . $rotulo . ':' . (int) $trip['id'],
        'papel' => 'motorista',
        'tipo' => 'manual',
        'titulo' => 'WhatsApp · roteiro da reserva',
        'viagem' => (int) $trip['id'],
        'trecho' => $rotulo,
        'motorista' => $nomeMot,
        'nome' => $nomeMot,
        'telefone' => $fone,
        'numero' => wa_number($fone),
        'texto' => reserva_texto_motorista($db, $tripLeg, $rotulo, $nomeMot),
        'pdf' => true,
        'pdf_nome' => 'reserva-' . (int) $trip['id'] . '-' . preg_replace('/[^A-Za-z0-9_-]+/', '', $rotulo) . '.pdf',
        'trip_leg' => $tripLeg,
        'opcional' => $opcional,
    ];
}

/**
 * Para que serve: lista todos os cards de motoristas por trecho da reserva.
 * Onde entra: comunicar_reserva e UI de escolha de destinatários.
 * Por que existe: ida/volta e extras podem ter motoristas diferentes por perna.
 */
function itens_comunicar_reserva(array $db, array $trip): array
{
    $motPorId = [];
    foreach ($db['motoristas'] as $row) {
        $motPorId[(int) $row['id']] = $row;
    }
    $itens = [];
    $vistos = [];
    $legs = agenda_legs($trip);
    foreach ($legs as $i => $leg) {
        $ids = motoristas_do_trecho($trip, (string) $leg['kind']);
        $trechos = $trip['trajetos'] ?? [];
        if (is_array($trechos) && isset($trechos[$i]) && is_array($trechos[$i])) {
            foreach ($trechos[$i]['motoristas'] ?? [] as $extraId) {
                $eid = is_array($extraId) ? (int) ($extraId['id'] ?? $extraId['motorista_id'] ?? 0) : (int) $extraId;
                if ($eid > 0) {
                    $ids[] = $eid;
                }
            }
        }
        if ($ids === []) {
            $principal = (int) ($trip['motorista_id'] ?? 0);
            if (($leg['kind'] ?? '') === 'volta' && (int) ($trip['motorista_volta_id'] ?? 0) > 0) {
                $principal = (int) $trip['motorista_volta_id'];
            }
            if ($principal > 0) {
                $ids[] = $principal;
            }
            foreach ($trip['extras'] ?? [] as $extra) {
                $eid = is_array($extra) ? (int) ($extra['id'] ?? $extra['motorista_id'] ?? 0) : (int) $extra;
                if ($eid > 0) {
                    $ids[] = $eid;
                }
            }
        }
        $ids = array_values(array_unique($ids));
        foreach ($ids as $mid) {
            if (!isset($motPorId[$mid])) {
                continue;
            }
            $chaveUnica = $mid . '|' . $leg['label'];
            if (isset($vistos[$chaveUnica])) {
                continue;
            }
            $vistos[$chaveUnica] = true;
            $mot = $motPorId[$mid];
            $tripLeg = $trip;
            $tripLeg['data'] = $leg['data'];
            $tripLeg['hora'] = $leg['hora'];
            if ($leg['kind'] === 'volta' && (string) ($trip['tipo'] ?? '') === 'ida_volta') {
                $tripLeg['origem'] = (string) $trip['destino'];
                $tripLeg['destino'] = (string) $trip['origem'];
            } elseif ($leg['kind'] === 'volta' && (string) ($trip['tipo'] ?? '') === 'volta') {
                // Registro já é a volta: origem/destino já estão corretos.
            }
            $tripLeg['motorista_id'] = $mid;
            // Nunca incluir valores no texto ao motorista.
            $tripLeg['esconder_valores'] = true;
            $itens[] = item_comunicar_motorista($db, $tripLeg, $mot, (string) $leg['label'], false);
        }
    }
    return $itens;
}

/**
 * Para que serve: monta card opcional de confirmação WhatsApp ao passageiro.
 * Onde entra: destinatarios_comunicar na ação comunicar_reserva.
 * Por que existe: template confirmacao com placeholders sem valores ao motorista.
 */
function item_comunicar_cliente(array $db, array $trip): array
{
    $fone = (string) ($trip['telefone'] ?? '');
    $tpl = template_text($db, 'confirmacao');
    if ($tpl === '') {
        $tpl = 'Olá {cliente}, sua viagem {codigo} está confirmada para {data} às {hora}. Origem: {origem}. Destino: {destino}. Valor {valor}.';
    }
    return [
        'key' => 'cliente:' . (int) $trip['id'],
        'papel' => 'cliente',
        'tipo' => 'cliente',
        'titulo' => 'WhatsApp · confirmação ao cliente',
        'viagem' => (int) $trip['id'],
        'trecho' => 'Cliente',
        'motorista' => (string) ($trip['cliente'] ?? 'Cliente'),
        'nome' => (string) ($trip['cliente'] ?? 'Cliente'),
        'telefone' => $fone,
        'numero' => wa_number($fone),
        'texto' => apply_template($tpl, $trip, $db),
        // Cliente só entra se o admin marcar o card.
        'opcional' => true,
    ];
}

/**
 * Para que serve: combina motoristas da reserva, fallback ativos e cliente opcional.
 * Onde entra: tela/modal Comunicar antes do admin marcar quem recebe.
 * Por que existe: oferecer alternativas quando falta motorista ou telefone na reserva.
 * Destinatários possíveis (motoristas + cliente) para os cards de comunicação.
 */
function destinatarios_comunicar(array $db, array $trip, string $perna = ''): array
{
    $todos = itens_comunicar_reserva($db, $trip);
    $itens = $todos;
    if ($perna !== '') {
        $filtrados = array_values(array_filter($todos, static fn (array $item): bool => (string) $item['trecho'] === $perna));
        if ($filtrados !== []) {
            $itens = $filtrados;
        }
    }
    $comFoneOk = static fn (array $item): bool => strlen((string) ($item['numero'] ?? '')) >= 12;
    $motorsComFone = array_values(array_filter($itens, static fn (array $it): bool => ($it['papel'] ?? '') === 'motorista' && $comFoneOk($it)));
    // Sem motorista atribuído (ou telefone inválido): oferece escolher entre os ativos.
    if ($motorsComFone === []) {
        $rotulo = $perna !== '' ? $perna : 'Reserva';
        $ja = [];
        foreach ($itens as $it) {
            if (($it['papel'] ?? '') === 'motorista' && preg_match('/^mot:(\d+):/', (string) ($it['key'] ?? ''), $m)) {
                $ja[(int) $m[1]] = true;
            }
        }
        $extras = [];
        foreach ($db['motoristas'] as $mot) {
            if ((string) ($mot['status'] ?? 'ativo') !== 'ativo') {
                continue;
            }
            $mid = (int) ($mot['id'] ?? 0);
            if ($mid <= 0 || isset($ja[$mid])) {
                continue;
            }
            $cand = item_comunicar_motorista($db, $trip, $mot, $rotulo, true);
            if ($comFoneOk($cand)) {
                $extras[] = $cand;
            }
        }
        // Um único motorista com telefone: já deixa marcado (é o destino óbvio).
        if (count($extras) === 1) {
            $extras[0]['opcional'] = false;
        }
        $itens = array_merge(
            array_values(array_filter($itens, static fn (array $it): bool => ($it['papel'] ?? '') === 'motorista')),
            $extras
        );
    }
    $itens[] = item_comunicar_cliente($db, $trip);
    return $itens;
}

/**
 * Para que serve: envia card interativo UAZAPI (motorista ou cliente) ou texto legado.
 * Onde entra: comunicar_reserva, whatsapp_enviar e botões do comunicador.
 * Por que existe: centraliza validação de telefone e atendimento_enviar_card_*.
 */
function whatsapp_enviar_manual(array &$db, array $item, int $timeout): array
{
    if (!whatsapp_pronto($db)) {
        return [false, 'Configure a URL e o token do WhatsApp em Configurações.'];
    }
    if (strlen($item['numero']) < 12) {
        $quem = (($item['papel'] ?? '') === 'cliente') ? 'cliente' : 'motorista';
        return [false, 'Telefone do ' . $quem . ' incompleto.'];
    }
    $papel = (($item['papel'] ?? '') === 'cliente') ? 'cliente' : 'motorista';
    $reservaId = (int) ($item['viagem'] ?? 0);
    $trip = null;
    if (is_array($item['trip_leg'] ?? null)) {
        $trip = $item['trip_leg'];
    } elseif ($reservaId > 0 && function_exists('atendimento_trip')) {
        $trip = atendimento_trip($db, $reservaId);
    }
    if ($trip === null || !function_exists('atendimento_enviar_card_cliente')) {
        // Fallback legado se o módulo de atendimento não estiver carregado.
        return uazapi_send_text(
            (string) $db['settings']['uazapi_url'],
            (string) $db['settings']['uazapi_token'],
            $item['numero'],
            (string) $item['texto'],
            $timeout
        );
    }
    $trip['esconder_valores'] = true;
    if ($papel === 'cliente') {
        [$ok, $det] = atendimento_enviar_card_cliente($db, $trip, (string) $item['numero']);
        return [$ok, $ok ? 'Card interativo enviado ao cliente (confirmar / PDF / atendente)' : $det];
    }
    [$ok, $det] = atendimento_enviar_card_motorista(
        $db,
        $trip,
        (string) $item['numero'],
        (string) ($item['nome'] ?? $item['motorista'] ?? ''),
        (string) ($item['trecho'] ?? '')
    );
    return [$ok, $ok ? 'Card interativo enviado ao motorista (ciência / PDF / atendente)' : $det];
}

/**
 * Para que serve: envia WhatsApp a todos os motoristas com telefone da reserva.
 * Onde entra: criação automática (whatsapp_criacao) e fluxo forçado do Comunicar.
 * Por que existe: notificar roteiro sem valores em um loop com anti-duplicata.
 * Comunica TODOS os motoristas ativos desta reserva (todos os trechos),
 * com card interativo (PDF sob demanda). Usado na criação e no Comunicar.
 * $forcar=false evita reenvio se já houve envio OK (anti-duplicata na criação).
 */
function comunicar_motoristas_da_reserva(array &$db, array $trip, bool $forcar = false): array
{
    if ((string) ($trip['status'] ?? '') === 'cancelada') {
        return [0, 0, ['Reserva cancelada não é comunicada.']];
    }
    $itens = itens_comunicar_reserva($db, $trip);
    if ($itens === []) {
        return [0, 0, ['Nenhum motorista ativo com telefone nesta reserva.']];
    }
    $okN = 0;
    $falhaN = 0;
    $linhas = [];
    $fones = [];
    foreach ($itens as $item) {
        $chave = (string) ($item['key'] ?? '');
        $tripId = (int) ($item['viagem'] ?? 0);
        $mid = 0;
        if (preg_match('/^mot:(\d+):/', $chave, $mMot)) {
            $mid = (int) $mMot[1];
        }
        $marca = $tripId . '|' . $mid . '|' . (string) ($item['trecho'] ?? '');
        $fone = (string) ($item['numero'] ?? '');
        $prev = $chave !== '' ? ($db['whatsapp_envios'][$chave] ?? null) : null;
        $ja = !$forcar && (
            (is_array($prev) && !empty($prev['ok']))
            || !empty($GLOBALS['fln_card_enviado'][$marca])
            || ($fone !== '' && isset($fones[$fone . '|' . $tripId . '|' . (string) ($item['trecho'] ?? '')]))
        );
        if ($ja) {
            if ($chave !== '' && !(is_array($prev) && !empty($prev['ok']))) {
                whatsapp_registrar($db, $item, true, 'Card já enviado nesta gravação.');
            }
            $linhas[] = 'JÁ ENVIADO ' . ($item['nome'] ?? '') . ' · ' . ($item['trecho'] ?? '') . ' · #' . $tripId;
            $okN++;
            continue;
        }
        $GLOBALS['fln_card_enviado'][$marca] = true;
        [$ok, $detalhe] = whatsapp_enviar_manual($db, $item, 18);
        if (!$ok) {
            unset($GLOBALS['fln_card_enviado'][$marca]);
        } elseif ($fone !== '') {
            $fones[$fone . '|' . $tripId . '|' . (string) ($item['trecho'] ?? '')] = true;
        }
        whatsapp_registrar($db, $item, $ok, $detalhe);
        if ($ok) {
            $okN++;
        } else {
            $falhaN++;
        }
        $linhas[] = ($ok ? 'OK' : 'FALHA') . ' ' . ($item['nome'] ?? '') . ' · ' . ($item['trecho'] ?? '') . ' · #' . (int) $item['viagem'] . ' — ' . $detalhe;
    }
    return [$okN, $falhaN, $linhas];
}

/**
 * Para que serve: após add_transfer em lote, comunica cada reserva nova aos motoristas.
 * Onde entra: executar_acao/ops ao finalizar criação de viagens.
 * Por que existe: resumo em texto para o flash sem o admin clicar Comunicar uma a uma.
 * Após criar reserva(s): avisa cada motorista de cada trecho, sem valores, com PDF.
 */
function comunicar_reservas_novas_motoristas(array &$db, array $novas): string
{
    if ($novas === [] || !whatsapp_pronto($db)) {
        return '';
    }
    if (!auto_on($db, 'whatsapp_criacao')) {
        return '';
    }
    $okTotal = 0;
    $falhaTotal = 0;
    $detalhes = [];
    foreach ($novas as $trip) {
        if (!is_array($trip)) {
            continue;
        }
        [$okN, $falhaN, $linhas] = comunicar_motoristas_da_reserva($db, $trip);
        $okTotal += $okN;
        $falhaTotal += $falhaN;
        foreach ($linhas as $linha) {
            $detalhes[] = $linha;
        }
    }
    if ($okTotal === 0 && $falhaTotal === 0) {
        return '';
    }
    $resumo = 'Comunicado aos motoristas: ' . $okTotal . ' ok';
    if ($falhaTotal > 0) {
        $resumo .= ', ' . $falhaTotal . ' falha(s)';
    }
    $resumo .= '. ' . implode(' | ', $detalhes);
    return $resumo;
}

/**
 * Para que serve: envia cards selecionados pelo admin para uma reserva (motoristas/cliente).
 * Onde entra: ação comunicar_reserva via handle_post e POST do modal Comunicar.
 * Por que existe: respeita checkboxes de destinatários e registra cada envio.
 */
function comunicar_reserva(array &$db, int $id): array
{
    $i = index_of($db['transfers'], $id);
    if ($i === null) {
        return ['Reserva não encontrada.', ''];
    }
    $trip = $db['transfers'][$i];
    if ((string) ($trip['status'] ?? '') === 'cancelada') {
        return ['Reserva cancelada não é comunicada.', ''];
    }
    $perna = post('perna');
    $todos = destinatarios_comunicar($db, $trip, $perna);
    $porKey = [];
    foreach ($todos as $item) {
        $porKey[(string) $item['key']] = $item;
    }
    $escolhidos = $_POST['destino'] ?? [];
    if (!is_array($escolhidos)) {
        $escolhidos = $escolhidos !== '' ? [(string) $escolhidos] : [];
    }
    $escolhidos = array_values(array_filter(array_map('strval', $escolhidos)));
    // Sem cards (POST antigo): mantém só motoristas.
    if ($escolhidos === []) {
        $itens = array_values(array_filter($todos, static fn (array $it): bool => ($it['papel'] ?? '') === 'motorista'));
    } else {
        $itens = [];
        foreach ($escolhidos as $chave) {
            if (isset($porKey[$chave])) {
                $itens[] = $porKey[$chave];
            }
        }
    }
    if ($itens === []) {
        return ['Selecione pelo menos um destinatário (motorista ou cliente) nos cards.', ''];
    }
    $linhas = [];
    foreach ($itens as $item) {
        // Manual: sempre força reenvio (admin escolheu conscientemente).
        [$ok, $detalhe] = whatsapp_enviar_manual($db, $item, 18);
        whatsapp_registrar($db, $item, $ok, $detalhe);
        $papel = (($item['papel'] ?? '') === 'cliente') ? 'cliente' : 'motorista';
        $linhas[] = ($ok ? 'Enviado' : 'Falhou') . ' para ' . ($item['nome'] ?? $item['motorista']) . ' (' . $papel . ', reserva #' . $item['viagem'] . '). ' . $detalhe;
    }
    return [null, 'Comunicado da reserva #' . $id . ': ' . implode(' ', $linhas)];
}

/**
 * Para que serve: processa fila automática até o limite de tempo/itens e grava estado.
 * Onde entra: save_db ocasional e rotinas que pedem envio manual=true na UI.
 * Por que existe: fatiar envios longos sem estourar timeout do PHP.
 */
function dispatch_whatsapp(array &$db, bool $manual): bool
{
    $inicio = microtime(true);
    $itens = whatsapp_fila($db, $manual);
    foreach ($itens as $item) {
        if (microtime(true) - $inicio >= 20.0) {
            break;
        }
        [$ok, $detalhe] = whatsapp_enviar($db, $item, 12);
        whatsapp_registrar($db, $item, $ok, $detalhe);
        $_SESSION['wa_resumo'][] = ($ok ? 'Enviado' : 'Falhou') . ' para ' . $item['motorista'] . ' (viagem #' . $item['viagem'] . ', ' . ($item['tipo'] === 'd1' ? 'véspera' : 'no dia') . '). ' . $detalhe;
    }
    return $itens !== [];
}

/**
 * Para que serve: cron e botões disparam lembretes WhatsApp pendentes com com_db.
 * Onde entra: index.php ?cron=… e tarefas agendadas externas.
 * Por que existe: marca envio no banco antes do cURL para evitar duplicata paralela.
 * Disparo automático: reserva os envios no banco antes de mandar, para que o painel
 * e a rotina agendada rodando juntos não enviem a mesma mensagem duas vezes.
 */
function disparar_pendentes(float $limite): int
{
    $agoraDt = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
    $agora = $agoraDt->format('Y-m-d H:i');
    $amostra = load_db(true, false, 'corridas', $agoraDt->modify('-1 day')->format('Y-m-d'), $agoraDt->modify('+1 day')->format('Y-m-d'));
    $GLOBALS['fln_menu'] = false;
    if (whatsapp_fila($amostra, false) === []) {
        return 0;
    }
    $reservados = com_db('whatsapp_reservar', static function (array &$db) use ($agora): mixed {
        $itens = whatsapp_fila($db, false);
        if ($itens === []) {
            return false;
        }
        foreach ($itens as $item) {
            $db['whatsapp_envios'][$item['key']] = ['ok' => false, 'em' => $agora, 'enviando' => true];
        }
        return ['itens' => $itens, 'db' => $db];
    });
    if (!is_array($reservados)) {
        return 0;
    }
    $inicio = microtime(true);
    $resultados = [];
    foreach ($reservados['itens'] as $item) {
        if (microtime(true) - $inicio >= $limite) {
            break;
        }
        $resultados[] = [$item, ...whatsapp_enviar($reservados['db'], $item, 8)];
    }
    if ($resultados === []) {
        return 0;
    }
    $atendimentoSnap = $reservados['db']['atendimento'] ?? null;
    com_db('whatsapp_resultado', static function (array &$db) use ($resultados, $atendimentoSnap): bool {
        foreach ($resultados as [$item, $ok, $detalhe]) {
            whatsapp_registrar($db, $item, (bool) $ok, (string) $detalhe);
        }
        if (is_array($atendimentoSnap)) {
            $db['atendimento'] = $atendimentoSnap;
        }
        return true;
    });
    return count($resultados);
}

/**
 * Para que serve: busca corpo de texto de um template por id (confirmacao, lembrete…).
 * Onde entra: item_comunicar_cliente e queue_message.
 * Por que existe: templates editáveis nas settings sem hardcode na fila.
 */
function template_text(array $db, string $id): string
{
    foreach ($db['templates'] as $row) {
        if ($row['id'] === $id) {
            return (string) $row['texto'];
        }
    }
    return '';
}

/**
 * Para que serve: persiste alterações (remoto store_gravar ou $_SESSION) e dispara push.
 * Onde entra: com_db após callback e persistir_acesso_motorista.
 * Por que existe: marca sync Sheets, protege senhas e atualiza cache da requisição.
 */
function save_db(array $db, string $acao = ''): void
{
    senhas_proteger_documento($db);
    $acaoNorm = strtolower(trim($acao));
    $semSheets = $acaoNorm === ''
        || str_starts_with($acaoNorm, 'chat_')
        || str_starts_with($acaoNorm, 'push_')
        || str_starts_with($acaoNorm, 'drive_')
        || in_array($acaoNorm, ['acesso_motorista', 'aviso_apk', 'candidatura_motorista'], true);
    if (empty($GLOBALS['fln_sheets_skip']) && sheets_ativo() && !$semSheets) {
        $db['settings']['sheets_sync_pendente'] = true;
        $db['settings']['sheets_sync_pendente_em'] = date('Y-m-d H:i');
    }
    $gravar = $db;
    if (str_starts_with($acaoNorm, 'chat_') || str_starts_with($acaoNorm, 'push_') || $acaoNorm === 'acesso_motorista') {
        unset($gravar['transfers'], $gravar['lancamentos'], $gravar['_menu']);
    }
    if (store_remoto()) {
        store_gravar($gravar, $acao);
    } else {
        $_SESSION['db'] = $db;
    }
    if (in_array($acaoNorm, ['save_entrada', 'save_conta', 'remove_logo'], true)) {
        entrada_cache_esquecer();
    }
    db_request_cache($db);
    if (!empty($GLOBALS['fln_push_dentro'])) {
        return;
    }
    $fila = $GLOBALS['fln_avisos_enviar'] ?? [];
    $GLOBALS['fln_avisos_enviar'] = [];
    if (is_array($fila) && $fila !== []) {
        push_enviar_lista($db, $fila);
    }
}

/**
 * Para que serve: lista ids de reservas ligadas a motorista, cliente ou veículo.
 * Onde entra: confirmação antes de excluir cadastro em ops.
 * Por que existe: aviso “ainda usado em #123” evita apagar referência órfã.
 */
function reservas_que_usam(array $db, string $tipo, int $id): array
{
    $saida = [];
    foreach ($db['transfers'] as $t) {
        $usa = match ($tipo) {
            'motorista' => viagem_do_motorista($t, $id),
            'cliente' => (int) ($t['cliente_id'] ?? 0) === $id,
            'veiculo' => (int) ($t['veiculo_id'] ?? 0) === $id,
            default => false,
        };
        if ($usa) {
            $saida[] = '#' . (int) $t['id'];
        }
    }
    if (count($saida) > 6) {
        $saida = array_merge(array_slice($saida, 0, 6), ['e outras ' . (count($saida) - 6)]);
    }
    return $saida;
}

/**
 * Para que serve: acha índice numérico de um item em lista pelo campo id.
 * Onde entra: acao_legada e ops ao atualizar/apagar registros em arrays.
 * Por que existe: evitar foreach duplicado em centenas de cases.
 */
function index_of(array $list, int $id): ?int
{
    foreach ($list as $i => $row) {
        if ((int) ($row['id'] ?? 0) === $id) {
            return (int) $i;
        }
    }
    return null;
}

/**
 * Para que serve: lê se automação (confirmacao, whatsapp_d1…) está ativa no $db.
 * Onde entra: whatsapp_fila, apply_status_side_effects e toggles em configuracoes.
 * Por que existe: comportamento padrão whatsapp_criacao ligado até existir registro.
 */
function auto_on(array $db, string $id): bool
{
    foreach ($db['automacoes'] as $row) {
        if ((string) ($row['id'] ?? '') === $id) {
            return !empty($row['ativo']);
        }
    }
    // Comunicação na criação fica ligada por padrão até o registro existir no banco.
    return $id === 'whatsapp_criacao';
}

/**
 * Para que serve: substitui {cliente}, {data}, {valor}… no texto do template.
 * Onde entra: mensagens agendadas, WhatsApp ao cliente e previews.
 * Por que existe: mesmas variáveis em templates e fila interna mensagens.
 */
function apply_template(string $text, array $trip, array $db): string
{
    $motorista = 'a definir';
    if (!empty($trip['motorista_id'])) {
        foreach ($db['motoristas'] as $m) {
            if ((int) $m['id'] === (int) $trip['motorista_id']) {
                $motorista = $m['nome'];
                break;
            }
        }
    }
    return strtr($text, [
        '{cliente}' => (string) $trip['cliente'],
        '{origem}' => (string) $trip['origem'],
        '{destino}' => (string) $trip['destino'],
        '{data}' => br_date((string) $trip['data']),
        '{hora}' => (string) ($trip['hora'] ?: '--:--'),
        '{valor}' => !empty($trip['esconder_valores']) ? '—' : brl((float) $trip['valor']),
        '{motorista}' => $motorista,
        '{codigo}' => '#' . $trip['id'],
    ]);
}

/**
 * Para que serve: adiciona linha em $db['mensagens'] com template aplicado.
 * Onde entra: apply_status_side_effects ao mudar status da reserva.
 * Por que existe: histórico interno de comunicações planejadas (não só WhatsApp).
 */
function queue_message(array &$db, string $templateId, array $trip, string $quando, string $prefix = ''): void
{
    $tpl = null;
    foreach ($db['templates'] as $row) {
        if ($row['id'] === $templateId) {
            $tpl = $row;
            break;
        }
    }
    if ($tpl === null) {
        return;
    }
    $db['mensagens'][] = [
        'id' => $db['seq']['mensagem']++,
        'quando' => $quando,
        'titulo' => $prefix . $tpl['titulo'],
        'para' => $trip['cliente'],
        'texto' => apply_template($tpl['texto'], $trip, $db),
        'viagem' => (int) $trip['id'],
    ];
}

/**
 * Para que serve: dispara templates e atendimento ao mudar status da viagem.
 * Onde entra: set_transfer_status e update_transfer no ops.
 * Por que existe: confirmacao/lembrete automáticos conforme automacoes ligadas.
 */
function apply_status_side_effects(array &$db, array $trip, string $old, string $new): void
{
    $now = today()->format('Y-m-d') . ' ' . (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('H:i');
    if ($old !== 'reserva' && $new === 'reserva' && auto_on($db, 'confirmacao')) {
        queue_message($db, 'confirmacao', $trip, $now);
    }
    if ($old !== 'reserva' && $new === 'reserva' && auto_on($db, 'lembrete')) {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $trip['data']);
        $quando = $d ? $d->modify('-1 day')->format('Y-m-d') . ' 09:00' : (string) $trip['data'];
        queue_message($db, 'lembrete', $trip, $quando, 'Agendado · ');
    }
    if ($old !== 'andamento' && $new === 'andamento' && auto_on($db, 'caminho')) {
        queue_message($db, 'caminho', $trip, $now);
    }
    if ($old !== 'concluida' && $new === 'concluida' && function_exists('atendimento_marcar_concluida')) {
        atendimento_marcar_concluida($db, $trip);
    }
}

/**
 * Para que serve: processa todo POST do painel (login, logout, ações com_db).
 * Onde entra: bootstrap após includes, exceto quando index trata chat/campanha à parte.
 * Por que existe: um funil CSRF + permissões antes de executar_acao gravar no banco.
 */
function handle_post(): void
{
    if ((string) ($_GET['p'] ?? '') === 'chat') {
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    $action = post('action');
    if ($action === '') {
        return;
    }
    if (!empty($_SESSION['auth']) && in_array((string) ($_SESSION['role'] ?? ''), ['admin', 'motorista'], true)) {
        app_versao_publicar();
    }
    if ($action === 'baixar_app') {
        app_versao_baixar();
    }
    if (in_array($action, ['criar_rastreio', 'encerrar_rastreio', 'comunicar_rastreio'], true)) {
        rastreio_post_admin();
    }

    if ($action === 'drive_oauth_start') {
        $volta = href('configuracoes') . '#google-drive';
        if (empty($_SESSION['auth']) || (($_SESSION['role'] ?? '') !== 'admin')) {
            redirect(href('entrar'));
        }
        if (!csrf_ok()) {
            flash('Atualize a página e tente de novo.', 'err');
            redirect($volta);
        }
        if (!drive_oauth_configurado()) {
            flash('Falta configurar GOOGLE_OAUTH_CLIENT_ID e GOOGLE_OAUTH_CLIENT_SECRET no servidor.', 'err');
            redirect($volta);
        }
        redirect(drive_oauth_url());
    }

    if ($action === 'candidatura_motorista') {
        $volta = href('seja-motorista') . '#inscricao';
        if (!csrf_ok()) {
            flash('Não foi possível enviar. Atualize a página e tente de novo.', 'err');
            redirect($volta);
        }
        $ult = (int) ($_SESSION['mot_solic_ts'] ?? 0);
        if ($ult > 0 && (time() - $ult) < 45) {
            flash('Aguarde alguns segundos antes de enviar outra inscrição.', 'err');
            redirect($volta);
        }
        try {
            com_db('candidatura_motorista', static function (array &$db): bool {
                [$err] = executar_acao($db, 'candidatura_motorista');
                if (is_string($err) && $err !== '') {
                    throw new RuntimeException($err);
                }
                return true;
            });
            $_SESSION['mot_solic_ts'] = time();
            flash('Inscrição recebida. Em breve o Matheus entra em contato para marcar a reunião.');
            redirect(href('seja-motorista', ['ok' => '1']) . '#inscricao');
        } catch (Throwable $e) {
            $falha = trim($e->getMessage());
            flash($falha !== '' ? $falha : 'Não foi possível enviar a inscrição.', 'err');
            redirect($volta);
        }
    }

    if ($action === 'login_2fa') {
        $volta = href('entrar', ['etapa' => '2fa']);
        if (!csrf_ok()) {
            flash('Não foi possível continuar. Atualize a página.', 'err');
            redirect(href('entrar'));
        }
        if (login_bloqueado()) {
            flash('Muitas tentativas. Aguarde alguns minutos e tente de novo.', 'err');
            redirect(href('entrar'));
        }
        $pendente = login_pendente_2fa();
        if ($pendente === null) {
            flash('A etapa 2FA expirou. Entre de novo com usuário, senha e código visual.', 'err');
            redirect(href('entrar'));
        }
        $db = load_db(true, false, 'casca');
        if (!autenticacao_2fa_pronta($db)) {
            unset($_SESSION['pending_2fa']);
            flash('A verificação em 2 passos está desligada. Entre com usuário, senha e o código visual.', 'err');
            redirect(href('entrar'));
        }
        $secret = strtoupper((string) ($db['settings']['totp_secret'] ?? ''));
        $codigo = preg_replace('/\D+/', '', post('codigo_2fa')) ?? '';
        if (!totp_confere($secret, $codigo)) {
            login_falhou();
            flash('Código incorreto. Use o número de 6 dígitos que aparece agora no autenticador.', 'err');
            redirect($volta);
        }
        login_aplicar_sessao((string) ($pendente['role'] ?? 'admin'), (int) ($pendente['motorista_id'] ?? 0));
        try {
            com_db('acesso_login', static function (array &$db): bool {
                conformidade_registrar_acesso($db, (string) ($_SESSION['role'] ?? 'admin'));
                return true;
            });
        } catch (Throwable) {
        }
        redirect(href('agenda'));
    }

    if ($action === 'login' || $action === 'recuperar') {
        $volta = $action === 'recuperar' ? href('entrar', ['recuperar' => '1']) : href('entrar');
        if (!csrf_ok()) {
            flash('Não foi possível continuar. Atualize a página.', 'err');
            redirect($volta);
        }
        if (login_bloqueado()) {
            flash('Muitas tentativas. Aguarde alguns minutos e tente de novo.', 'err');
            redirect($volta);
        }
        $db = load_db(true, false, 'casca');
        if (!captcha_confere(post('captcha'))) {
            login_falhou();
            flash('O código de verificação visual está incorreto ou expirou.', 'err');
            redirect($volta);
        }
        if ($action === 'recuperar') {
            $email = clip(post('usuario'), 80);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) && supabase_configurado()) {
                supabase_recuperar($email);
            }
            flash('Se houver um cadastro para este e-mail, as instruções serão enviadas.');
            redirect(href('entrar'));
        }
        $usuario = mb_strtolower(clip(post('usuario'), 80));
        $senha = post('senha');
        $entrou = false;
        $role = '';
        $motoristaId = 0;
        $adminUser = mb_strtolower((string) ($db['settings']['usuario'] ?? 'admin'));
        if ($usuario !== '' && $senha !== '' && $usuario === $adminUser && senha_confere((string) $db['settings']['senha'], $senha)) {
            $role = 'admin';
            $motoristaId = 0;
            $entrou = true;
        }
        if (!$entrou && $usuario !== '' && $senha !== '' && $usuario !== $adminUser) {
            $func = funcionario_entrar($usuario, $senha);
            if (is_array($func)) {
                $role = 'admin';
                $motoristaId = 0;
                $entrou = true;
                $_SESSION['funcionario_login'] = [
                    'id' => (int) ($func['id'] ?? 0),
                    'ver_financeiro' => !empty($func['ver_financeiro']),
                ];
            }
        }
        if (!$entrou && $usuario !== '' && $senha !== '') {
            foreach ($db['motoristas'] as $mot) {
                if ((string) ($mot['status'] ?? '') !== 'ativo') {
                    continue;
                }
                $login = mb_strtolower(trim((string) ($mot['usuario'] ?? '')));
                $email = mb_strtolower(trim((string) ($mot['email'] ?? '')));
                $bate = $usuario === $login || ($email !== '' && $usuario === $email);
                if ($bate && senha_confere((string) ($mot['senha'] ?? ''), $senha)) {
                    $role = 'motorista';
                    $motoristaId = (int) $mot['id'];
                    $entrou = true;
                    break;
                }
            }
        }
        // E-mail de motorista tem prioridade sobre Auth do Supabase.
        if (!$entrou && $usuario !== '' && str_contains($usuario, '@') && supabase_configurado() && supabase_entrar($usuario, $senha)) {
            $role = (string) ($_SESSION['role'] ?? 'admin');
            $motoristaId = (int) ($_SESSION['motorista_id'] ?? 0);
            $entrou = true;
        }
        if ($entrou) {
            $funcLogin = $_SESSION['funcionario_login'] ?? null;
            unset($_SESSION['funcionario_login']);
            $funcId = is_array($funcLogin) ? (int) ($funcLogin['id'] ?? 0) : 0;
            $verFinanceiro = !is_array($funcLogin) || !empty($funcLogin['ver_financeiro']);
            if ($role === 'admin' && $funcId <= 0 && autenticacao_2fa_pronta($db)) {
                $_SESSION['auth'] = false;
                $_SESSION['role'] = '';
                $_SESSION['motorista_id'] = 0;
                login_pendente_2fa([
                    'role' => 'admin',
                    'motorista_id' => 0,
                    'expira' => time() + 600,
                ]);
                session_regenerate_id(true);
                redirect(href('entrar', ['etapa' => '2fa']));
            }
            login_aplicar_sessao($role !== '' ? $role : 'admin', $motoristaId, $funcId, $verFinanceiro);
            try {
                com_db('acesso_login', static function (array &$db) use ($role, $motoristaId): bool {
                    $quem = $role === 'motorista' ? 'motorista#' . $motoristaId : ($role !== '' ? $role : 'admin');
                    conformidade_registrar_acesso($db, $quem);
                    return true;
                });
            } catch (Throwable) {
            }
            redirect(href('agenda'));
        }
        login_falhou();
        $resto = max(0, (int) ($_SESSION['login_bloqueio'] ?? 0) - time());
        if ($resto > 0) {
            flash('Muitas tentativas. Aguarde ' . (int) ceil($resto / 60) . ' min e tente de novo.', 'err');
        } else {
            flash('Usuário ou senha incorretos.', 'err');
        }
        redirect(href('entrar'));
    }
    if ($action === 'logout') {
        supabase_encerrar();
        $_SESSION['auth'] = false;
        $_SESSION['role'] = '';
        $_SESSION['motorista_id'] = 0;
        $_SESSION['funcionario_id'] = 0;
        $_SESSION['ver_financeiro'] = false;
        unset($_SESSION['funcionario_login']);
        flash('Você saiu do painel.');
        redirect(href('entrar'));
    }
    if (empty($_SESSION['auth'])) {
        redirect(href('entrar'));
    }
    if (in_array($action, ['push_inscrever', 'push_remover', 'push_testar'], true)) {
        header('Content-Type: application/json; charset=utf-8');
        if (!csrf_ok()) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'erro' => 'Atualize a página e tente de novo.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        try {
            $saida = com_db($action, static function (array &$db) use ($action): array {
                return push_acao($db, $action);
            }, true);
            if (!is_array($saida)) {
                $saida = ['ok' => false, 'erro' => 'Não foi possível atualizar as notificações.'];
            }
            echo json_encode($saida, JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            error_log('fln push acao: ' . $e->getMessage());
            http_response_code(503);
            echo json_encode(['ok' => false, 'erro' => 'Não foi possível atualizar as notificações.'], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }
    if (($_SESSION['role'] ?? 'admin') === 'motorista' && $action !== 'set_transfer_status') {
        flash('Seu acesso mostra apenas as suas viagens. Você pode alterar o status das reservas atribuídas a você.', 'err');
        redirect(href('agenda'));
    }
    if (!csrf_ok()) {
        flash('A sessão expirou. Tente de novo.', 'err');
        redirect(safe_back(href('agenda')));
    }

    if ($action === 'inbox_abrir_conversao') {
        if (post('confirmar') !== 'sim') {
            flash('A conversão só começa depois das duas confirmações.', 'err');
            redirect(href('solicitacoes'));
        }
        $idSol = (int) post('id');
        $achou = false;
        try {
            foreach (load_db()['inbox'] ?? [] as $linha) {
                if (is_array($linha) && (int) ($linha['id'] ?? 0) === $idSol) {
                    $achou = true;
                    break;
                }
            }
        } catch (Throwable) {
            flash('Não foi possível abrir a solicitação.', 'err');
            redirect(href('solicitacoes'));
        }
        if (!$achou) {
            flash('Solicitação não encontrada.', 'err');
            redirect(href('solicitacoes'));
        }
        $_SESSION['solicitacao_liberada'] = $idSol;
        redirect(href('reservas', ['solicitacao' => $idSol]));
    }

    $acoesExcluir = ['delete_veiculo', 'delete_motorista', 'delete_cliente', 'delete_lancamento', 'delete_grupo', 'delete_nota', 'delete_automacao', 'delete_inbox', 'delete_transfer', 'delete_webhook_dominio', 'apagar_lixo', 'reset_demo', 'remove_logo', 'drive_desconectar'];
    if (in_array($action, $acoesExcluir, true) && post('confirmar') !== 'sim') {
        flash('A exclusão só é concluída depois do Sim na tela de confirmação.', 'err');
        redirect(safe_back(href('agenda')));
    }

    $falha = null;
    $msg = 'Ação concluída com sucesso.';
    if (in_array($action, ['funcionario_salvar', 'funcionario_apagar'], true)) {
        if (!eh_master()) {
            flash('Só o administrador master gerencia funcionários.', 'err');
            redirect(href('agenda'));
        }
        try {
            $casca = load_db(false, false, 'casca');
            $master = mb_strtolower((string) ($casca['settings']['usuario'] ?? 'admin'));
            if ($action === 'funcionario_apagar') {
                if (post('confirmar') !== 'sim') {
                    flash('A exclusão só é concluída depois do Sim.', 'err');
                    redirect(href('funcionarios'));
                }
                funcionario_apagar((int) post('id'));
                flash('Funcionário removido. O administrador master continua intacto.');
                redirect(href('funcionarios'));
            }
            $idFunc = (int) post('id');
            $usuarioFunc = mb_strtolower(slug_usuario(clip(post('usuario'), 40)));
            $erroUsuario = funcionario_usuario_erro($usuarioFunc, $master);
            if ($erroUsuario !== '') {
                flash($erroUsuario, 'err');
                redirect(href('funcionarios'));
            }
            foreach ($casca['motoristas'] ?? [] as $mot) {
                if (!is_array($mot)) {
                    continue;
                }
                if (mb_strtolower((string) ($mot['usuario'] ?? '')) === $usuarioFunc) {
                    flash('Este usuário já pertence a um motorista.', 'err');
                    redirect(href('funcionarios'));
                }
            }
            $nomeFunc = clip(post('nome'), 80);
            if (mb_strlen($nomeFunc) < 2) {
                flash('Informe o nome do funcionário.', 'err');
                redirect(href('funcionarios'));
            }
            $senhaFunc = clip(post('senha'), 80);
            if ($idFunc <= 0 && $senhaFunc === '') {
                flash('Defina uma senha de pelo menos 10 caracteres.', 'err');
                redirect(href('funcionarios'));
            }
            $erroSenhaFunc = senha_nova_erro($senhaFunc, 'funcionario');
            if ($erroSenhaFunc !== '') {
                flash(str_replace('do administrador', 'do funcionário', $erroSenhaFunc), 'err');
                redirect(href('funcionarios'));
            }
            $hashFunc = $senhaFunc === '' ? '' : senha_proteger($senhaFunc);
            funcionario_salvar(
                $idFunc,
                $usuarioFunc,
                $nomeFunc,
                $hashFunc,
                post('ativo') === '1',
                post('ver_financeiro') === '1'
            );
            flash($idFunc > 0 ? 'Funcionário atualizado.' : 'Funcionário criado. Ele entra com o usuário e a senha definidos aqui.');
        } catch (Throwable $e) {
            $texto = $e->getMessage();
            flash(str_contains($texto, 'usuario') ? 'Já existe um funcionário com este usuário.' : 'Não foi possível gravar o funcionário.', 'err');
        }
        redirect(href('funcionarios'));
    }
    $precisaRascunho = in_array($action, ['add_transfer', 'update_transfer'], true);
    $postSnap = $precisaRascunho ? $_POST : null;
    // Libera o lock da sessão durante a gravação longa no banco (evita travar outras abas).
    session_write_close();
    try {
        com_db($action, static function (array &$db) use ($action, &$falha, &$msg): bool {
            $antes = $db;
            [$err, $texto] = executar_acao($db, $action);
            if ($err === null) {
                $err = integridade_violada($antes, $db);
            }
            if ($err !== null) {
                $falha = $err;
                return false;
            }
            $msg = $texto !== '' ? $texto : 'Ação concluída com sucesso.';
            return true;
        });
    } catch (BancoIndisponivel $e) {
        $falha = 'Nada foi salvo: ' . $e->getMessage();
    }
    session_start();
    if ($falha !== null) {
        flash($falha, 'err');
        if ($precisaRascunho && is_array($postSnap)) {
            $_SESSION['reserva_draft'] = $postSnap;
            $_SESSION['reserva_draft_erro'] = $falha;
            $params = ['rascunho' => '1'];
            $idRascunho = (int) ($postSnap['id'] ?? 0);
            if ($idRascunho > 0) {
                $params['edit'] = $idRascunho;
            }
            $solRascunho = (int) ($postSnap['solicitacao_id'] ?? 0);
            if ($solRascunho > 0) {
                $params['solicitacao'] = $solRascunho;
            }
            redirect(href('reservas', $params));
        }
        redirect(safe_back(href('agenda')));
    }
    if ($precisaRascunho) {
        unset($_SESSION['reserva_draft'], $_SESSION['reserva_draft_erro']);
        if ((int) post('solicitacao_id') > 0) {
            unset($_SESSION['solicitacao_liberada']);
        }
    }
    if (!empty($GLOBALS['fln_senha_pronta']) && is_array($GLOBALS['fln_senha_pronta'])) {
        $_SESSION['senha_gerada'] = $GLOBALS['fln_senha_pronta'];
        unset($GLOBALS['fln_senha_pronta']);
    } else {
        flash($msg);
    }
    redirect(url_sem_dialogo(safe_back(href('agenda'))));
}

/**
 * Para que serve: roteia action para ops_dispatch ou acao_legada com checagem de papel.
 * Onde entra: callback de com_db chamado por handle_post.
 * Por que existe: separar ações novas em ops.php do switch grande legado.
 */
function executar_acao(array &$db, string $action): array
{
    if (!eh_master() && acao_somente_master($action)) {
        return ['Só o administrador master pode fazer isso.', ''];
    }
    if (!pode_ver_financeiro() && acao_financeira($action)) {
        return ['A parte financeira não está liberada para este acesso.', ''];
    }
    $ops = ops_dispatch($db, $action);
    if (is_array($ops)) {
        return [$ops[0], $ops[1]];
    }
    return acao_legada($db, $action);
}

/**
 * Para que serve: switch com dezenas de ações antigas ainda não migradas para ops.
 * Onde entra: executar_acao quando ops_dispatch não reconhece a action.
 * Por que existe: compatibilidade gradual sem um único arquivo gigante só em ops.
 */
function acao_legada(array &$db, string $action): array
{
    $err = null;
    $msg = '';
    switch ($action) {
        case 'reset_demo':
            if (store_remoto()) {
                $err = 'A restauração de demonstração está desativada: os dados reais ficam no banco e não são apagados.';
                break;
            }
            uazapi_delete_instance($db['settings']);
            $db = seed_data();
            if (trim((string) ($db['settings']['uazapi_admin_token'] ?? '')) === '') {
                $envAdmin = trim(env_valor('UAZAPI_ADMIN_TOKEN', ''));
                if ($envAdmin !== '') {
                    $db['settings']['uazapi_admin_token'] = $envAdmin;
                }
            }
            $msg = 'Dados de demonstração restaurados.';
            break;

        case 'save_settings':
            $db['settings']['nome'] = clip(post('nome'), 80) ?: 'Transfer FLN';
            $db['settings']['razao'] = clip(post('razao'), 120);
            $db['settings']['cnpj'] = clip(post('cnpj'), 20);
            $db['settings']['telefone'] = clip(post('telefone'), 30);
            $db['settings']['email'] = clip(post('email'), 80);
            $db['settings']['cidade'] = clip(post('cidade'), 60);
            $db['settings']['uf'] = strtoupper(clip(post('uf'), 2));
            $db['settings']['endereco'] = clip(post('endereco'), 160);
            $db['settings']['pix'] = clip(post('pix'), 80);
            $horas = (int) post('antecedencia');
            $db['settings']['antecedencia'] = (string) max(0, min(72, $horas));
            $adminUser = slug_usuario(clip(post('usuario'), 40));
            if ($adminUser === '' || $adminUser === 'motorista') {
                $err = 'Informe o usuário do administrador.';
                break;
            }
            $db['settings']['usuario'] = $adminUser;
            $adminSenha = clip(post('senha'), 80);
            $erroSenha = senha_nova_erro($adminSenha);
            if ($erroSenha !== '') {
                $err = $erroSenha;
                break;
            }
            if ($adminSenha !== '') {
                $db['settings']['senha'] = $adminSenha;
            }
            $adminTok = clip(post('uazapi_admin_token'), 512);
            if ($adminTok !== '') {
                $db['settings']['uazapi_admin_token'] = $adminTok;
            }
            $createUrl = rtrim(clip(post('uazapi_create_url'), 220), '/');
            if ($createUrl !== '' && !preg_match('#^https://#i', $createUrl)) {
                $err = 'A URL de criação de instância precisa começar com https://';
                break;
            }
            $db['settings']['uazapi_create_url'] = $createUrl;
            $apiUrl = rtrim(clip(post('uazapi_url'), 160), '/');
            if ($apiUrl !== '') {
                if (!preg_match('#^https://#i', $apiUrl)) {
                    $err = 'A URL da UAZAPI precisa começar com https://';
                    break;
                }
                $db['settings']['uazapi_url'] = $apiUrl;
            }
            $instTok = clip(post('uazapi_token'), 4096);
            if ($instTok !== '') {
                $db['settings']['uazapi_token'] = $instTok;
            }
            $db['settings']['whatsapp_ativo'] = post('whatsapp_ativo') === '1';
            $msg = 'Configurações salvas.';
            break;

        case 'add_veiculo':
            $apelido = clip(post('apelido'), 40);
            $placa = strtoupper(clip(post('placa'), 8));
            $modelo = clip(post('modelo'), 40);
            $ano = (int) post('ano');
            $lugares = (int) post('lugares');
            if ($apelido === '' || strlen($placa) < 7 || $modelo === '' || $ano < 1990 || $ano > (int) today()->format('Y') + 1 || $lugares < 1 || $lugares > 60) {
                $err = 'Preencha apelido, placa, modelo, ano e lugares.';
                break;
            }
            $db['veiculos'][] = [
                'id' => $db['seq']['veiculo']++,
                'apelido' => $apelido,
                'placa' => $placa,
                'modelo' => $modelo,
                'ano' => $ano,
                'cor' => clip(post('cor'), 20),
                'lugares' => $lugares,
                'status' => one_of(post('status'), ['ativo', 'manutencao', 'inativo'], 'ativo'),
            ];
            $msg = 'Veículo cadastrado.';
            break;

        case 'delete_veiculo':
            $id = (int) post('id');
            $i = index_of($db['veiculos'], $id);
            if ($i === null) {
                $err = 'Veículo não encontrado.';
                break;
            }
            $usos = reservas_que_usam($db, 'veiculo', $id);
            if ($usos !== []) {
                $err = 'Este veículo está nas reservas ' . implode(', ', $usos) . ' e não pode ser excluído. Marque-o como inativo.';
                break;
            }
            array_splice($db['veiculos'], $i, 1);
            $msg = 'Veículo removido.';
            break;

        case 'set_veiculo_status':
            $i = index_of($db['veiculos'], (int) post('id'));
            if ($i === null) {
                $err = 'Veículo não encontrado.';
                break;
            }
            $db['veiculos'][$i]['status'] = one_of(post('status'), ['ativo', 'manutencao', 'inativo'], 'ativo');
            $msg = 'Status do veículo atualizado.';
            break;

        case 'add_motorista':
            $nome = clip(post('nome'), 80);
            $telefone = clip(post('telefone'), 30);
            if ($nome === '' || $telefone === '') {
                $err = 'Informe nome e telefone do motorista.';
                break;
            }
            $mot = credenciais_motorista($db, [
                'id' => $db['seq']['motorista']++,
                'nome' => $nome,
                'telefone' => $telefone,
                'cnh' => clip(post('cnh'), 20),
                'categoria' => one_of(post('categoria'), ['B', 'C', 'D', 'E'], 'B'),
                'cidade' => clip(post('cidade'), 60),
                'status' => 'ativo',
            ], clip(post('usuario'), 40), clip(post('senha'), 40));
            $db['motoristas'][] = $mot;
            $msg = 'Motorista cadastrado. Acesso: ' . $mot['usuario'] . ' / senha ' . $mot['senha'];
            break;

        case 'delete_motorista':
            $id = (int) post('id');
            $i = index_of($db['motoristas'], $id);
            if ($i === null) {
                $err = 'Motorista não encontrado.';
                break;
            }
            $usos = reservas_que_usam($db, 'motorista', $id);
            if ($usos !== []) {
                $err = 'Este motorista está nas reservas ' . implode(', ', $usos) . ' e não pode ser excluído. Marque-o como inativo ou troque o motorista dessas reservas antes.';
                break;
            }
            array_splice($db['motoristas'], $i, 1);
            $msg = 'Motorista removido.';
            break;

        case 'set_motorista_status':
            $i = index_of($db['motoristas'], (int) post('id'));
            if ($i === null) {
                $err = 'Motorista não encontrado.';
                break;
            }
            $db['motoristas'][$i]['status'] = one_of(post('status'), ['ativo', 'inativo'], 'ativo');
            $msg = 'Status do motorista atualizado.';
            break;

        case 'add_cliente':
            $nome = clip(post('nome'), 80);
            if ($nome === '') {
                $err = 'Informe o nome do cliente.';
                break;
            }
            $db['clientes'][] = [
                'id' => $db['seq']['cliente']++,
                'nome' => $nome,
                'telefone' => clip(post('telefone'), 30),
                'email' => clip(post('email'), 80),
                'documento' => clip(post('documento'), 20),
                'cidade' => clip(post('cidade'), 60),
                'empresa' => clip(post('empresa'), 80),
            ];
            $msg = 'Cliente cadastrado.';
            break;

        case 'delete_cliente':
            $i = index_of($db['clientes'], (int) post('id'));
            if ($i === null) {
                $err = 'Cliente não encontrado.';
                break;
            }
            $usos = reservas_que_usam($db, 'cliente', (int) $db['clientes'][$i]['id']);
            if ($usos !== []) {
                $err = 'Este cliente está nas reservas ' . implode(', ', $usos) . ' e não pode ser excluído.';
                break;
            }
            array_splice($db['clientes'], $i, 1);
            $msg = 'Cliente removido.';
            break;

        case 'add_transfer':
            $cliente = clip(post('cliente'), 80);
            $origem = clip(post('origem'), 180);
            $destino = clip(post('destino'), 180);
            $data = post_date('data');
            $hora = post_time('hora');
            $valor = post_money('valor');
            $pax = (int) post('pax');
            if ($cliente === '' || $origem === '' || $destino === '' || $data === '' || $hora === '' || $valor <= 0 || $pax < 1 || $pax > 40) {
                $err = 'Preencha cliente, origem, destino, data, hora, passageiros e valor.';
                break;
            }
            $db['transfers'][] = [
                'id' => proximo_id_transfer($db),
                'cliente' => $cliente,
                'telefone' => clip(post('telefone'), 30),
                'origem' => $origem,
                'destino' => $destino,
                'data' => $data,
                'hora' => $hora,
                'valor' => $valor,
                'status' => 'pendente',
                'canal' => one_of(post('canal'), ['transfer', 'grupos', 'motoristas'], 'transfer'),
                'pax' => $pax,
                'motorista_id' => null,
                'veiculo_id' => null,
                'pago' => false,
                'pago_em' => null,
                'faturado' => false,
                'fatura' => null,
                'faturado_em' => null,
                'contrato' => null,
                'contrato_em' => null,
                'no_funil' => true,
                'obs' => clip(post('obs'), 300),
                'criado_em' => today()->format('Y-m-d'),
            ];
            $msg = 'Solicitação registrada.';
            break;

        case 'set_transfer_status':
            $i = index_of($db['transfers'], (int) post('id'));
            $new = one_of(post('status'), array_keys(status_reserva_lista()), '');
            if ($i === null || $new === '') {
                $err = 'Não foi possível atualizar a viagem.';
                break;
            }
            $old = (string) $db['transfers'][$i]['status'];
            $db['transfers'][$i]['status'] = $new;
            apply_status_side_effects($db, $db['transfers'][$i], $old, $new);
            $msg = 'Status da viagem atualizado.';
            break;

        case 'assign_transfer':
            $i = index_of($db['transfers'], (int) post('id'));
            if ($i === null) {
                $err = 'Viagem não encontrada.';
                break;
            }
            $mid = (int) post('motorista_id');
            $vid = (int) post('veiculo_id');
            $db['transfers'][$i]['motorista_id'] = ($mid > 0 && index_of($db['motoristas'], $mid) !== null) ? $mid : null;
            $db['transfers'][$i]['veiculo_id'] = ($vid > 0 && index_of($db['veiculos'], $vid) !== null) ? $vid : null;
            $msg = 'Atribuição salva.';
            break;

        case 'receber_transfer':
            $i = index_of($db['transfers'], (int) post('id'));
            if ($i === null) {
                $err = 'Viagem não encontrada.';
                break;
            }
            $old = (string) $db['transfers'][$i]['status'];
            $db['transfers'][$i]['pago'] = true;
            $db['transfers'][$i]['pago_em'] = today()->format('Y-m-d');
            if (in_array($old, ['pendente', 'reserva', 'andamento'], true)) {
                $db['transfers'][$i]['status'] = 'concluida';
                apply_status_side_effects($db, $db['transfers'][$i], $old, 'concluida');
            }
            $msg = 'Recebimento registrado.';
            break;

        case 'faturar_transfer':
            $i = index_of($db['transfers'], (int) post('id'));
            if ($i === null) {
                $err = 'Viagem não encontrada.';
                break;
            }
            if (!empty($db['transfers'][$i]['faturado'])) {
                $err = 'Esta viagem já está faturada.';
                break;
            }
            $num = $db['seq']['fatura']++;
            $db['transfers'][$i]['faturado'] = true;
            $db['transfers'][$i]['fatura'] = 'FAT-' . today()->format('Y') . '-' . str_pad((string) $num, 3, '0', STR_PAD_LEFT);
            $db['transfers'][$i]['faturado_em'] = today()->format('Y-m-d');
            $msg = 'Fatura ' . $db['transfers'][$i]['fatura'] . ' emitida.';
            break;

        case 'emitir_contrato':
            $i = index_of($db['transfers'], (int) post('id'));
            if ($i === null) {
                $err = 'Viagem não encontrada.';
                break;
            }
            if (empty($db['transfers'][$i]['contrato'])) {
                $num = $db['seq']['contrato']++;
                $db['transfers'][$i]['contrato'] = 'CT-' . today()->format('Y') . '-' . str_pad((string) $num, 3, '0', STR_PAD_LEFT);
                $db['transfers'][$i]['contrato_em'] = today()->format('Y-m-d');
            }
            $msg = 'Contrato ' . $db['transfers'][$i]['contrato'] . ' disponível.';
            break;

        case 'add_lancamento':
            $descricao = clip(post('descricao'), 120);
            $valor = post_money('valor');
            $data = post_date('data');
            $tipo = one_of(post('tipo'), ['entrada', 'saida'], '');
            if ($descricao === '' || $valor <= 0 || $data === '' || $tipo === '') {
                $err = 'Informe tipo, descrição, data e valor do lançamento.';
                break;
            }
            $db['lancamentos'][] = [
                'id' => proximo_id_lancamento($db),
                'tipo' => $tipo,
                'descricao' => $descricao,
                'categoria' => clip(post('categoria'), 40) ?: ($tipo === 'entrada' ? 'Receita' : 'Despesa'),
                'valor' => $valor,
                'data' => $data,
                'vencimento' => post_date('vencimento') ?: $data,
                'status' => $tipo === 'entrada' ? 'recebido' : one_of(post('status'), ['aberto', 'pago'], 'aberto'),
            ];
            $msg = 'Lançamento registrado.';
            break;

        case 'delete_lancamento':
            $i = index_of($db['lancamentos'], (int) post('id'));
            if ($i === null) {
                $err = 'Lançamento não encontrado.';
                break;
            }
            array_splice($db['lancamentos'], $i, 1);
            $msg = 'Lançamento removido.';
            break;

        case 'baixar_lancamento':
            $i = index_of($db['lancamentos'], (int) post('id'));
            if ($i === null) {
                $err = 'Conta não encontrada.';
                break;
            }
            $db['lancamentos'][$i]['status'] = 'pago';
            $db['lancamentos'][$i]['data'] = today()->format('Y-m-d');
            $msg = 'Pagamento baixado.';
            break;

        case 'add_grupo':
            $nome = clip(post('nome'), 80);
            $data = post_date('data');
            $destino = clip(post('destino'), 180);
            $pax = (int) post('pax');
            $valor = post_money('valor');
            if ($nome === '' || $data === '' || $destino === '' || $pax < 1) {
                $err = 'Informe nome, data, destino e passageiros do grupo.';
                break;
            }
            $db['grupos'][] = [
                'id' => $db['seq']['grupo']++,
                'nome' => $nome,
                'data' => $data,
                'destino' => $destino,
                'pax' => $pax,
                'valor' => max(0, $valor),
                'status' => 'aberto',
            ];
            $msg = 'Grupo cadastrado.';
            break;

        case 'delete_grupo':
            $i = index_of($db['grupos'], (int) post('id'));
            if ($i === null) {
                $err = 'Grupo não encontrado.';
                break;
            }
            array_splice($db['grupos'], $i, 1);
            $msg = 'Grupo removido.';
            break;

        case 'add_nota':
            $titulo = clip(post('titulo'), 80);
            $texto = clip(post('texto'), 500);
            if ($titulo === '' || $texto === '') {
                $err = 'Informe título e texto da anotação.';
                break;
            }
            $db['notas'][] = [
                'id' => $db['seq']['nota']++,
                'titulo' => $titulo,
                'texto' => $texto,
                'criado_em' => (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i'),
            ];
            $msg = 'Anotação salva.';
            break;

        case 'delete_nota':
            $i = index_of($db['notas'], (int) post('id'));
            if ($i === null) {
                $err = 'Anotação não encontrada.';
                break;
            }
            array_splice($db['notas'], $i, 1);
            $msg = 'Anotação removida.';
            break;

        case 'toggle_automacao':
            $found = false;
            foreach ($db['automacoes'] as &$row) {
                if ((string) $row['id'] === post('id')) {
                    $row['ativo'] = empty($row['ativo']);
                    $found = true;
                    $msg = $row['ativo'] ? 'Automação ligada.' : 'Automação desligada.';
                    break;
                }
            }
            unset($row);
            if (!$found) {
                $err = 'Automação não encontrada.';
            }
            break;

        case 'save_template':
            $found = false;
            $texto = clip(post('texto'), 600);
            if ($texto === '') {
                $err = 'O modelo não pode ficar vazio.';
                break;
            }
            foreach ($db['templates'] as &$row) {
                if ($row['id'] === post('id')) {
                    $row['texto'] = $texto;
                    $found = true;
                    break;
                }
            }
            unset($row);
            if (!$found) {
                $err = 'Modelo não encontrado.';
                break;
            }
            $msg = 'Modelo atualizado.';
            break;

        case 'disparar_whatsapp':
            $_SESSION['wa_resumo'] = [];
            dispatch_whatsapp($db, true);
            $linhas = $_SESSION['wa_resumo'] ?? [];
            unset($_SESSION['wa_resumo']);
            $msg = $linhas === []
                ? 'Nenhum agendamento de hoje ou de amanhã com motorista para enviar.'
                : implode(' ', $linhas);
            break;

        case 'toggle_zona':
            $i = index_of($db['zonas'], (int) post('id'));
            if ($i === null) {
                $err = 'Cidade não encontrada.';
                break;
            }
            $db['zonas'][$i]['ativo'] = empty($db['zonas'][$i]['ativo']);
            $msg = $db['zonas'][$i]['ativo'] ? 'Cidade incluída na abrangência.' : 'Cidade removida da abrangência.';
            break;

        case 'add_mot_solic':
        case 'candidatura_motorista':
            $nome = clip(post('nome'), 80);
            $telefone = clip(post('telefone'), 30);
            if ($nome === '' || $telefone === '') {
                $err = 'Informe nome e telefone.';
                break;
            }
            $email = clip(post('email'), 80);
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $err = 'Informe um e-mail válido.';
                break;
            }
            if ($action === 'candidatura_motorista') {
                $cpfCand = preg_replace('/\D+/', '', clip(post('cpf'), 20)) ?? '';
                $cnhCand = clip(post('cnh'), 20);
                $placaCand = mb_strtoupper(clip(post('veiculo_placa'), 12));
                $anoCand = (int) clip(post('veiculo_ano'), 4);
                if (strlen($cpfCand) !== 11 || $cnhCand === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $err = 'A inscrição pede CPF, CNH e e-mail.';
                    break;
                }
                if (clip(post('veiculo_modelo'), 60) === '' || strlen(preg_replace('/\s+/', '', $placaCand) ?? '') < 7 || $anoCand < conformidade_ano_minimo()) {
                    $err = 'Informe modelo, placa e ano do veículo. Em Florianópolis o carro de turismo pode ter no máximo 8 anos.';
                    break;
                }
            }
            $veiculoModelo = clip(post('veiculo_modelo'), 60);
            $veiculoPlaca = mb_strtoupper(clip(post('veiculo_placa'), 12));
            $veiculoAno = clip(post('veiculo_ano'), 4);
            $veiculoCor = clip(post('veiculo_cor'), 30);
            $veiculoLugares = (int) post('veiculo_lugares');
            if ($veiculoLugares < 0 || $veiculoLugares > 20) {
                $veiculoLugares = 0;
            }
            $db['mot_solic'][] = [
                'id' => $db['seq']['mot_solic']++,
                'nome' => $nome,
                'telefone' => $telefone,
                'email' => $email,
                'cidade' => clip(post('cidade'), 60),
                'cpf' => clip(post('cpf'), 20),
                'cnh' => clip(post('cnh'), 20),
                'categoria' => one_of(post('categoria'), ['B', 'C', 'D', 'E'], 'B'),
                'parceria' => one_of(post('parceria'), ['proprio', 'terceirizado', 'ambos'], 'proprio'),
                'veiculo_modelo' => $veiculoModelo,
                'veiculo_placa' => $veiculoPlaca,
                'veiculo_ano' => $veiculoAno,
                'veiculo_cor' => $veiculoCor,
                'veiculo_lugares' => $veiculoLugares,
                'reuniao_pref' => clip(post('reuniao_pref'), 120),
                'mensagem' => clip(post('mensagem'), 500),
                'origem' => $action === 'candidatura_motorista' ? 'site' : 'manual',
                'status' => 'nova',
                'criado_em' => today()->format('Y-m-d'),
            ];
            $msg = $action === 'candidatura_motorista'
                ? 'Inscrição recebida pelo site.'
                : 'Solicitação de motorista registrada.';
            break;

        case 'set_mot_solic':
            $i = index_of($db['mot_solic'], (int) post('id'));
            $new = one_of(post('status'), ['aprovada', 'recusada'], '');
            if ($i === null || $new === '' || $db['mot_solic'][$i]['status'] !== 'nova') {
                $err = 'Esta solicitação já foi decidida.';
                break;
            }
            $db['mot_solic'][$i]['status'] = $new;
            if ($new === 'aprovada') {
                $s = $db['mot_solic'][$i];
                $mot = credenciais_motorista($db, [
                    'id' => $db['seq']['motorista']++,
                    'nome' => $s['nome'],
                    'telefone' => $s['telefone'],
                    'email' => (string) ($s['email'] ?? ''),
                    'cnh' => (string) ($s['cnh'] ?? ''),
                    'categoria' => (string) ($s['categoria'] ?? 'B'),
                    'cidade' => (string) ($s['cidade'] ?? ''),
                    'uf' => 'SC',
                    'cpf' => (string) ($s['cpf'] ?? ''),
                    'criado_em' => today()->format('Y-m-d'),
                    'status' => 'ativo',
                ]);
                $db['motoristas'][] = $mot;
                $placa = preg_replace('/\s+/', '', (string) ($s['veiculo_placa'] ?? '')) ?? '';
                $modelo = (string) ($s['veiculo_modelo'] ?? '');
                if (strlen($placa) >= 7 && $modelo !== '') {
                    $ano = (int) ($s['veiculo_ano'] ?? 0);
                    $lugares = (int) ($s['veiculo_lugares'] ?? 4);
                    if ($ano < 1990) {
                        $ano = (int) today()->format('Y');
                    }
                    if ($lugares < 1) {
                        $lugares = 4;
                    }
                    $db['veiculos'][] = [
                        'id' => $db['seq']['veiculo']++,
                        'apelido' => $modelo,
                        'placa' => mb_strtoupper($placa),
                        'modelo' => $modelo,
                        'ano' => $ano,
                        'cor' => (string) ($s['veiculo_cor'] ?? ''),
                        'lugares' => $lugares,
                        'motorista_id' => (int) $mot['id'],
                        'status' => 'ativo',
                        'criado_em' => today()->format('Y-m-d'),
                    ];
                }
                $msg = 'Motorista aprovado. Login: ' . $mot['usuario'] . ' · Senha-token (só esta vez): ' . $mot['senha'] . ' · Link: ' . link_motorista($mot);
            } else {
                $msg = 'Solicitação recusada.';
            }
            break;

        default:
            $err = 'Ação desconhecida.';
    }
    return [$err, $msg];
}

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
ini_set('session.gc_maxlifetime', '43200');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params([
    'lifetime' => 43200,
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => $https,
]);
if (store_remoto() && getenv('VERCEL') !== false) {
    session_set_save_handler(new SessaoBanco(), true);
}
$sessionInicio = microtime(true);
session_start();
perf_add('session_ms', (microtime(true) - $sessionInicio) * 1000);

if (store_remoto()) {
    unset($_SESSION['db']);
}

if (perf_enabled()) {
    register_shutdown_function(static function (): void {
        $perf = $GLOBALS['fln_perf'] ?? [];
        $perf['total_ms'] = (microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000;
        $perf['route'] = (string) ($_GET['p'] ?? (isset($_GET['cron']) ? 'cron' : 'agenda'));
        $perf['method'] = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        error_log('fln_perf ' . json_encode($perf, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    });
}
if (!isset($_SESSION['auth'])) {
    $_SESSION['auth'] = false;
}
if (empty($_SESSION['auth'])) {
    $_SESSION['role'] = '';
    $_SESSION['motorista_id'] = 0;
}

try {
    handle_post();
} catch (Throwable $e) {
    error_log('fln post: ' . $e->getMessage());
    flash('Não foi possível concluir esta ação. Tente novamente.', 'err');
    if (!headers_sent()) {
        header('Location: index.php?p=agenda');
        exit;
    }
}
