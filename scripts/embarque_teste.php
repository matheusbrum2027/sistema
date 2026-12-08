<?php
declare(strict_types=1);

define('APP', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

$falhas = 0;
$checar = static function (bool $ok, string $nome) use (&$falhas): void {
    if ($ok) {
        echo "ok  {$nome}\n";
        return;
    }
    $falhas++;
    echo "FALHOU  {$nome}\n";
};

$checar(embarque_exige_foto('motorista', 'reserva', 'andamento'), 'motorista reserva -> andamento exige foto');
$checar(embarque_exige_foto('motorista', 'pendente', 'andamento'), 'motorista pendente -> andamento exige foto');
$checar(!embarque_exige_foto('motorista', 'andamento', 'andamento'), 'ja em andamento nao exige de novo');
$checar(!embarque_exige_foto('motorista', 'andamento', 'concluida'), 'concluir nao exige foto');
$checar(!embarque_exige_foto('motorista', 'reserva', 'cancelada'), 'cancelar nao exige foto');
$checar(!embarque_exige_foto('admin', 'reserva', 'andamento'), 'admin muda status sem foto');

$checar(embarque_pode_ver('motorista', 7, 7), 'motorista ve a propria foto');
$checar(!embarque_pode_ver('motorista', 7, 8), 'motorista nao ve foto de outro');
$checar(!embarque_pode_ver('motorista', 0, 7), 'sessao sem motorista nao ve foto');
$checar(embarque_pode_ver('admin', 0, 7), 'admin ve a foto do motorista');
$checar(!embarque_pode_ver('admin', 0, 0), 'foto sem dono nao aparece');
$checar(!embarque_pode_ver('', 7, 7), 'visitante nao ve foto');

$fotos = [
    ['id' => 1, 'reserva_id' => 10, 'motorista_id' => 7, 'angulo' => 'frente'],
    ['id' => 2, 'reserva_id' => 10, 'motorista_id' => 8, 'angulo' => 'frente'],
    ['id' => 3, 'reserva_id' => 11, 'motorista_id' => 7, 'angulo' => 'lateral'],
    ['id' => 0, 'reserva_id' => 10, 'motorista_id' => 7, 'angulo' => 'porta'],
    ['id' => 4, 'reserva_id' => 10, 'motorista_id' => 7, 'angulo' => 'invasao'],
];
$soSete = embarque_filtrar_para_sessao($fotos, 'motorista', 7);
$checar(count($soSete) === 2, 'filtro do motorista 7 fica com duas fotos validas');
$checar(array_values(array_map(static fn(array $f): int => (int) $f['motorista_id'], $soSete)) === [7, 7], 'nenhuma foto do motorista 8 passou');
$todas = embarque_filtrar_para_sessao($fotos, 'admin', 0);
$checar(count($todas) === 3, 'admin recebe as tres fotos validas e descarta angulo desconhecido');

$tripSete = [
    'id' => 10,
    'tipo' => 'ida',
    'quem' => 'motorista',
    'motorista_id' => 7,
    'extras' => [8],
    'data' => '2026-12-08',
    'hora' => '10:00',
    'destino' => 'Aeroporto',
    'status' => 'reserva',
];
$tripOito = $tripSete;
$tripOito['motorista_id'] = 8;
$tripOito['extras'] = [];
$checar(viagem_do_motorista($tripSete, 7), 'reserva 10 e do motorista 7');
$checar(viagem_do_motorista($tripSete, 8), 'extra 8 tambem esta nesta reserva');
$checar(!viagem_do_motorista($tripSete, 9), 'motorista 9 nao esta na reserva 10');
$checar(!viagem_do_motorista($tripOito, 7), 'reserva do motorista 8 nao e do 7');
$checar(embarque_guardar($tripOito, 7) === 'Esta reserva não está atribuída a você.', 'guardar recusa reserva de outro motorista');
$checar(embarque_slug('João da Silva') === 'joao-da-silva', 'nome do motorista vira pasta');
$chave = embarque_chave(7, 'João da Silva', 1042, 'frente', 'foto-de-teste');
$checar(embarque_objeto_valido($chave, 7, 1042, 'frente'), 'caminho fica na pasta do motorista 7');
$checar(!embarque_objeto_valido($chave, 8, 1042, 'frente'), 'o mesmo caminho nao vale para o motorista 8');
$checar(!embarque_objeto_valido('motoristas/7-joao/../8-outro/reservas/1042/frente-aaaaaaaa.jpg', 7, 1042, 'frente'), 'caminho com saida de pasta e recusado');

$tmp = tempnam(sys_get_temp_dir(), 'flnjpg');
$img = imagecreatetruecolor(640, 480);
for ($y = 0; $y < 480; $y += 2) {
    for ($x = 0; $x < 640; $x += 2) {
        imagesetpixel($img, $x, $y, imagecolorallocate($img, ($x * 3) % 256, ($y * 5) % 256, ($x + $y) % 256));
    }
}
imagejpeg($img, $tmp, 90);
imagedestroy($img);
$jpeg = embarque_normalizar($tmp);
$checar(is_string($jpeg) && str_starts_with($jpeg, "\xFF\xD8"), 'foto nitida vira JPEG');
@unlink($tmp);

$miudo = tempnam(sys_get_temp_dir(), 'flnpeq');
$pequena = imagecreatetruecolor(40, 40);
imagejpeg($pequena, $miudo, 80);
imagedestroy($pequena);
$checar(embarque_normalizar($miudo) === null, 'imagem pequena e recusada');
@unlink($miudo);

$lixo = tempnam(sys_get_temp_dir(), 'flnlixo');
file_put_contents($lixo, str_repeat('nao-e-imagem', 2000));
$checar(embarque_normalizar($lixo) === null, 'arquivo que nao e foto e recusado');
@unlink($lixo);

if ($falhas > 0) {
    fwrite(STDERR, $falhas . " falha(s)\n");
    exit(1);
}
echo "tudo certo\n";
