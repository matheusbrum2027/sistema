<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Use apenas pelo terminal: php scripts/testar_traccar.php\n");
    exit(1);
}

require dirname(__DIR__) . '/includes/env.php';
carregar_env(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');
require dirname(__DIR__) . '/includes/traccar.php';

if (!traccar_ativo()) {
    fwrite(STDERR, "Traccar desligado. Preencha TRACCAR_URL e TRACCAR_TOKEN no .env e rode de novo.\n");
    exit(1);
}

$uid = traccar_uid_gerar();
echo "uid gerado: " . strlen($uid) . " caracteres\n";

$id = traccar_device_criar('teste-integracao', $uid);
echo 'criar device: ' . ($id !== null ? 'OK id=' . $id : 'FALHOU') . "\n";
if ($id === null) {
    exit(1);
}

$enviou = traccar_posicao_enviar($uid, -27.6706, -48.5525, 15.0, time());
echo 'enviar posicao: ' . ($enviou ? 'OK' : 'FALHOU') . "\n";

sleep(2);

$pos = traccar_ultima_posicao($id);
if ($pos === null) {
    echo "ler posicao: FALHOU\n";
} else {
    echo 'ler posicao: OK lat=' . $pos['lat'] . ' lng=' . $pos['lng'] . ' hora=' . $pos['hora'] . "\n";
}

$apagou = traccar_device_apagar($id);
echo 'apagar device: ' . ($apagou ? 'OK' : 'FALHOU') . "\n";
exit($enviou && $pos !== null && $apagou ? 0 : 1);
