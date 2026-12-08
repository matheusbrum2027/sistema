<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

/**
 * Três ângulos obrigatórios e três opcionais.
 * A foto mostra o carro deste motorista no local de embarque.
 *
 * @return array<string, array{titulo: string, texto: string, obrigatoria: bool}>
 */
function embarque_angulos(): array
{
    return [
        'frente' => [
            'titulo' => 'Frente e placa',
            'texto' => 'O carro de frente, parado no embarque, com a placa legível.',
            'obrigatoria' => true,
        ],
        'lateral' => [
            'titulo' => 'Lateral inteira',
            'texto' => 'A lateral do carro inteiro, com o ponto de embarque aparecendo atrás.',
            'obrigatoria' => true,
        ],
        'porta' => [
            'titulo' => 'Porta do passageiro',
            'texto' => 'A porta por onde a pessoa entra, no ponto de embarque.',
            'obrigatoria' => true,
        ],
        'painel' => [
            'titulo' => 'Painel',
            'texto' => 'O painel ligado, com o hodômetro visível.',
            'obrigatoria' => false,
        ],
        'bagagem' => [
            'titulo' => 'Porta-malas',
            'texto' => 'O porta-malas aberto, se houver bagagem.',
            'obrigatoria' => false,
        ],
        'referencia' => [
            'titulo' => 'Referência do local',
            'texto' => 'Fachada, placa de rua ou outro ponto que identifique o embarque.',
            'obrigatoria' => false,
        ],
    ];
}

function embarque_exige_foto(string $papel, string $antigo, string $novo): bool
{
    return $papel === 'motorista' && $novo === 'andamento' && $antigo !== 'andamento';
}

function embarque_pode_ver(string $papel, int $sessaoMotorista, int $fotoMotorista): bool
{
    if ($fotoMotorista <= 0) {
        return false;
    }
    if ($papel === 'admin') {
        return true;
    }
    return $papel === 'motorista' && $sessaoMotorista > 0 && $sessaoMotorista === $fotoMotorista;
}

/**
 * @param list<array<string, mixed>> $fotos
 * @return list<array<string, mixed>>
 */
function embarque_filtrar_para_sessao(array $fotos, string $papel, int $motoristaId): array
{
    $saida = [];
    foreach ($fotos as $foto) {
        if (!is_array($foto)) {
            continue;
        }
        $dono = (int) ($foto['motorista_id'] ?? 0);
        if (!embarque_pode_ver($papel, $motoristaId, $dono)) {
            continue;
        }
        $angulo = (string) ($foto['angulo'] ?? '');
        if (!isset(embarque_angulos()[$angulo]) || (int) ($foto['id'] ?? 0) <= 0) {
            continue;
        }
        $saida[] = $foto;
    }
    return $saida;
}

function embarque_normalizar(string $tmp): ?string
{
    if ($tmp === '' || !is_file($tmp)) {
        return null;
    }
    $tamanho = filesize($tmp);
    if ($tamanho === false || $tamanho < 8000 || $tamanho > 12 * 1024 * 1024) {
        return null;
    }
    $info = @getimagesize($tmp);
    if (!is_array($info)) {
        return null;
    }
    $mime = (string) ($info['mime'] ?? '');
    $src = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($tmp),
        'image/png' => @imagecreatefrompng($tmp),
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp) : false,
        default => false,
    };
    if (!$src instanceof GdImage) {
        return null;
    }
    $w = imagesx($src);
    $h = imagesy($src);
    if ($w < 320 || $h < 320) {
        imagedestroy($src);
        return null;
    }
    $escala = min(1, 1600 / max($w, $h));
    $nw = max(1, (int) round($w * $escala));
    $nh = max(1, (int) round($h * $escala));
    $dst = imagecreatetruecolor($nw, $nh);
    if (!$dst instanceof GdImage) {
        imagedestroy($src);
        return null;
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($src);
    ob_start();
    imagejpeg($dst, null, 74);
    imagedestroy($dst);
    $bin = ob_get_clean();
    if (!is_string($bin) || strlen($bin) < 8000 || strlen($bin) > 700000) {
        return null;
    }
    return $bin;
}

/** @return list<string> */
function embarque_angulos_salvos(int $reservaId, int $motoristaId): array
{
    $angulos = [];
    foreach (embarque_da_reserva($reservaId, $motoristaId) as $foto) {
        $angulos[] = (string) ($foto['angulo'] ?? '');
    }
    return $angulos;
}

/**
 * @return list<array<string, mixed>>
 */
function embarque_da_reserva(int $reservaId, ?int $soMotorista = null): array
{
    static $memo = [];
    if ($reservaId <= 0 || !store_remoto()) {
        return [];
    }
    $papel = (string) ($_SESSION['role'] ?? '');
    $sessao = (int) ($_SESSION['motorista_id'] ?? 0);
    if ($papel === 'motorista') {
        $soMotorista = $sessao;
        if ($sessao <= 0) {
            return [];
        }
    } elseif ($papel !== 'admin') {
        return [];
    } else {
        $soMotorista = $soMotorista ?? 0;
    }
    $chave = $reservaId . ':' . (int) $soMotorista . ':' . $papel;
    if (isset($memo[$chave])) {
        return $memo[$chave];
    }
    try {
        $r = store_rpc('fln_embarque_lista', [
            'p_base' => store_base(),
            'p_reserva' => $reservaId,
            'p_motorista' => (int) $soMotorista,
        ], 8);
    } catch (Throwable) {
        $memo[$chave] = [];
        return [];
    }
    $itens = is_array($r) && !empty($r['ok']) && is_array($r['itens'] ?? null) ? $r['itens'] : [];
    $limpos = [];
    foreach ($itens as $foto) {
        if (!is_array($foto)) {
            continue;
        }
        if ((int) ($foto['reserva_id'] ?? 0) !== $reservaId) {
            continue;
        }
        $limpos[] = $foto;
    }
    $memo[$chave] = embarque_filtrar_para_sessao($limpos, $papel, $sessao);
    return $memo[$chave];
}

function embarque_tem_obrigatorias(int $reservaId, int $motoristaId): bool
{
    $salvos = embarque_angulos_salvos($reservaId, $motoristaId);
    foreach (embarque_angulos() as $angulo => $meta) {
        if (!empty($meta['obrigatoria']) && !in_array($angulo, $salvos, true)) {
            return false;
        }
    }
    return true;
}

/** Grava as fotos deste motorista. Não altera o status. Devolve a mensagem de erro, ou null. */
function embarque_guardar(array $trip, int $motoristaId): ?string
{
    if (!viagem_do_motorista($trip, $motoristaId)) {
        return 'Esta reserva não está atribuída a você.';
    }
    $reservaId = (int) ($trip['id'] ?? 0);
    if ($reservaId <= 0) {
        return 'Reserva inválida.';
    }
    $enviados = [];
    foreach (embarque_angulos() as $angulo => $meta) {
        $arquivo = $_FILES['foto_' . $angulo] ?? null;
        if (!is_array($arquivo)) {
            continue;
        }
        $erroEnvio = (int) ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($erroEnvio === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($erroEnvio !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($arquivo['tmp_name'] ?? ''))) {
            return 'A foto "' . $meta['titulo'] . '" não chegou. Tente de novo.';
        }
        $bin = embarque_normalizar((string) $arquivo['tmp_name']);
        if ($bin === null) {
            return 'A foto "' . $meta['titulo'] . '" precisa ser uma imagem nítida do carro no embarque.';
        }
        $enviados[$angulo] = $bin;
    }
    $ja = embarque_angulos_salvos($reservaId, $motoristaId);
    foreach (embarque_angulos() as $angulo => $meta) {
        if (empty($meta['obrigatoria'])) {
            continue;
        }
        if (!isset($enviados[$angulo]) && !in_array($angulo, $ja, true)) {
            return 'Para colocar em andamento, fotografe a frente com a placa, a lateral inteira e a porta do passageiro.';
        }
    }
    foreach ($enviados as $angulo => $bin) {
        try {
            $r = store_rpc('fln_embarque_gravar', [
                'p_base' => store_base(),
                'p_reserva' => $reservaId,
                'p_motorista' => $motoristaId,
                'p_angulo' => $angulo,
                'p_foto' => base64_encode($bin),
            ], 20);
        } catch (Throwable) {
            return 'Não foi possível guardar as fotos. O status não foi alterado.';
        }
        if (!is_array($r) || empty($r['ok'])) {
            return 'Não foi possível guardar as fotos. O status não foi alterado.';
        }
    }
    return null;
}

function embarque_url(int $id): string
{
    return 'index.php?p=embarque_foto&id=' . $id;
}

function embarque_galeria(array $db, array $trip): void
{
    $reservaId = (int) ($trip['id'] ?? 0);
    $fotos = embarque_da_reserva($reservaId);
    if ($fotos === []) {
        return;
    }
    $angulos = embarque_angulos();
    $grupos = [];
    foreach ($fotos as $foto) {
        $grupos[(int) ($foto['motorista_id'] ?? 0)][] = $foto;
    }
    echo '<section class="ficha-card embarque-galeria"><h3>Fotos do embarque</h3>';
    foreach ($grupos as $mid => $itens) {
        if (!usuario_e_motorista() && count($grupos) > 1) {
            echo '<p class="embarque-quem">' . e(nome_motorista($db, $mid)) . '</p>';
        }
        echo '<div class="embarque-galeria-grade">';
        foreach ($itens as $foto) {
            $angulo = (string) ($foto['angulo'] ?? '');
            $titulo = (string) ($angulos[$angulo]['titulo'] ?? 'Foto');
            $id = (int) ($foto['id'] ?? 0);
            echo '<figure><img src="' . e(embarque_url($id)) . '" alt="' . e($titulo) . '"><figcaption>' . e($titulo) . '</figcaption></figure>';
        }
        echo '</div>';
    }
    echo '</section>';
}

function embarque_painel(array $trip): void
{
    $reservaId = (int) ($trip['id'] ?? 0);
    $mid = (int) ($_SESSION['motorista_id'] ?? 0);
    $salvos = [];
    foreach (embarque_da_reserva($reservaId, $mid) as $foto) {
        $salvos[(string) ($foto['angulo'] ?? '')] = (int) ($foto['id'] ?? 0);
    }
    $pronto = true;
    foreach (embarque_angulos() as $angulo => $meta) {
        if (!empty($meta['obrigatoria']) && empty($salvos[$angulo])) {
            $pronto = false;
            break;
        }
    }
    echo '<div class="embarque-fotos" data-embarque' . ($pronto ? ' data-embarque-pronto="1"' : '') . ' hidden>';
    echo '<strong>Fotos do carro no embarque</strong>';
    echo '<p>As três primeiras são obrigatórias. As outras três são opcionais. A foto fica só nesta reserva e neste motorista.</p>';
    if ($pronto) {
        echo '<p class="embarque-ok">As fotos obrigatórias deste embarque já estão salvas. Você pode substituir se quiser.</p>';
    }
    echo '<p class="embarque-aviso" data-embarque-aviso hidden></p>';
    echo '<div class="embarque-grade">';
    foreach (embarque_angulos() as $angulo => $meta) {
        $obrigatoria = !empty($meta['obrigatoria']);
        echo '<label class="embarque-card' . ($obrigatoria ? ' is-obrigatoria' : '') . '"' . ($obrigatoria ? ' data-embarque-obrigatoria' : '') . '>';
        echo '<input class="embarque-input" type="file" name="foto_' . e($angulo) . '" accept="image/jpeg,image/png,image/webp" capture="environment">';
        if (!empty($salvos[$angulo])) {
            echo '<img src="' . e(embarque_url((int) $salvos[$angulo])) . '" alt="">';
        }
        echo '<span class="embarque-tag">' . ($obrigatoria ? 'Obrigatória' : 'Opcional') . '</span>';
        echo '<b>' . e((string) $meta['titulo']) . '</b>';
        echo '<small>' . e((string) $meta['texto']) . '</small>';
        echo '</label>';
    }
    echo '</div></div>';
}

function embarque_responder(): never
{
    $papel = (string) ($_SESSION['role'] ?? '');
    $sessao = (int) ($_SESSION['motorista_id'] ?? 0);
    if (empty($_SESSION['auth']) || !in_array($papel, ['admin', 'motorista'], true)) {
        http_response_code(401);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Entre para ver esta foto.';
        exit;
    }
    if ($papel === 'motorista' && $sessao <= 0) {
        http_response_code(403);
        exit;
    }
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(404);
        exit;
    }
    try {
        $r = store_rpc('fln_embarque_arquivo', [
            'p_base' => store_base(),
            'p_id' => $id,
            'p_motorista' => $papel === 'motorista' ? $sessao : 0,
        ], 15);
    } catch (Throwable) {
        http_response_code(503);
        exit;
    }
    if (!is_array($r) || empty($r['ok']) || !embarque_pode_ver($papel, $sessao, (int) ($r['motorista_id'] ?? 0))) {
        http_response_code(404);
        exit;
    }
    $angulo = (string) ($r['angulo'] ?? '');
    if (!isset(embarque_angulos()[$angulo])) {
        http_response_code(404);
        exit;
    }
    $bin = base64_decode((string) ($r['foto'] ?? ''), true);
    if (!is_string($bin) || $bin === '' || !str_starts_with($bin, "\xFF\xD8")) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . strlen($bin));
    header('Content-Disposition: inline; filename="embarque-' . $angulo . '.jpg"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $bin;
    exit;
}
