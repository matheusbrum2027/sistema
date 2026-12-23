<?php
declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

$db = [
    'settings' => [
        'nome' => 'FLN Transfer',
        'cnpj' => '41.581.147/0001-08',
        'telefone' => '(48) 98822-2934',
        'email' => 'ops@fln.test',
        'endereco' => 'Florianopolis',
    ],
    'motoristas' => [['id' => 3, 'nome' => 'Ana Souza']],
    'veiculos' => [[
        'id' => 7,
        'apelido' => 'Spin 01',
        'placa' => 'ABC1D23',
        'marca' => 'Chevrolet',
        'modelo' => 'Spin',
        'ano' => 2024,
        'cor' => 'Branco',
        'lugares' => 6,
    ]],
    'clientes' => [],
    'transfers' => [],
];
$trip = [
    'id' => 9001,
    'cliente' => 'Paulo',
    'documento' => '392.110.609-00',
    'telefone' => '48999990000',
    'email' => 'paulo@email.com',
    'tipo' => 'ida',
    'categoria' => 'SED',
    'origem' => 'Aeroporto de Florianopolis',
    'destino' => 'Balneario Camboriu',
    'data' => '2026-12-24',
    'hora' => '10:00',
    'pax' => 2,
    'valor' => 350,
    'status' => 'pendente',
    'motorista_id' => 3,
    'veiculo_id' => 7,
    'quem' => 'motorista',
    'pagamentos' => ['pix' => 350],
    'meio' => 'pix',
];
$pdf = reserva_pdf_folha($db, $trip);
$saida = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fln-pdf-teste.pdf';
file_put_contents($saida, $pdf);
echo 'bytes ' . strlen($pdf) . PHP_EOL;
echo (str_contains($pdf, 'ABC1D23') ? 'placa OK' : 'placa MISSING') . PHP_EOL;
echo (str_contains($pdf, 'Spin') ? 'modelo OK' : 'modelo MISSING') . PHP_EOL;
echo (str_contains($pdf, 'recibo') ? 'recibo OK' : 'recibo MISSING') . PHP_EOL;
echo (str_contains($pdf, '1.342') ? 'decreto OK' : 'decreto MISSING') . PHP_EOL;
echo (str_contains($pdf, 'Ana Souza') ? 'motorista OK' : 'motorista MISSING') . PHP_EOL;
