<?php
declare(strict_types=1);

/**
 * Confere as regras de cadastro, veículo da reserva, PDF e registro de acesso.
 * Não grava no banco.
 */

function today(): DateTimeImmutable
{
    return (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->setTime(0, 0, 0);
}

function clip(string $value, int $max): string
{
    return mb_substr($value, 0, $max);
}

function index_of(array $list, int $id): ?int
{
    foreach ($list as $i => $row) {
        if (is_array($row) && (int) ($row['id'] ?? 0) === $id) {
            return (int) $i;
        }
    }
    return null;
}

require dirname(__DIR__) . '/includes/conformidade.php';

$falhas = 0;
$ok = static function (bool $cond, string $nome) use (&$falhas): void {
    if ($cond) {
        echo "ok  $nome\n";
        return;
    }
    $falhas++;
    echo "falhou  $nome\n";
};

$anoMin = conformidade_ano_minimo();
$ok($anoMin === ((int) today()->format('Y') - 8), 'ano minimo e o ano atual menos 8');
$ok(conformidade_categoria_ok('B') && conformidade_categoria_ok('D') && !conformidade_categoria_ok('A'), 'categoria B ou superior');
$ok(conformidade_fora_floripa('Hotel em Balneário Camboriú'), 'detecta viagem para Balneario Camboriu');
$ok(!conformidade_fora_floripa('Aeroporto de Florianópolis'), 'nao marca trecho local');

$mot = [
    'nome' => 'Ana Souza',
    'cpf' => '39211060900',
    'telefone' => '48988001001',
    'nascimento' => '1990-01-02',
    'cnh' => '12345678900',
    'categoria' => 'B',
    'cnh_validade' => today()->modify('+1 year')->format('Y-m-d'),
    'ear' => true,
    'certidao' => 'CERT-1',
    'certidao_validade' => today()->modify('+6 months')->format('Y-m-d'),
    'inss' => '12345678901',
];
$ok(conformidade_motorista_erro($mot) === '', 'motorista completo passa');
$semEar = $mot;
$semEar['ear'] = false;
$ok(conformidade_motorista_erro($semEar) !== '', 'motorista sem EAR e recusado');

$vei = [
    'id' => 7,
    'apelido' => 'Spin 01',
    'placa' => 'ABC1D23',
    'marca' => 'Chevrolet',
    'modelo' => 'Spin',
    'cor' => 'Branco',
    'ano' => (int) today()->format('Y'),
    'lugares' => 6,
    'status' => 'ativo',
    'crlv' => '998877',
    'crlv_validade' => today()->modify('+1 year')->format('Y-m-d'),
    'seguro_app' => 'Apolice 10',
    'seguro_validade' => today()->modify('+1 year')->format('Y-m-d'),
];
$ok(conformidade_veiculo_erro($vei) === '', 'veiculo completo passa');
$velho = $vei;
$velho['ano'] = $anoMin - 1;
$ok(conformidade_veiculo_erro($velho) !== '', 'veiculo com mais de 8 anos e recusado');

$db = [
    'motoristas' => [$mot + ['id' => 3]],
    'veiculos' => [$vei],
];
$ok(str_contains(conformidade_veiculo_rotulo($db, 7), 'ABC1D23'), 'rotulo do veiculo leva a placa');

$_POST = ['veiculo_equipe' => ['ida' => '7']];
$trip = [
    'tipo' => 'ida',
    'conjunto' => '',
    'quem' => 'motorista',
    'motorista_id' => 3,
    'pax' => 2,
    'veiculo_id' => null,
];
[$erro, $seladas] = conformidade_selar_viagens($db, [$trip], true);
$ok($erro === null && (int) ($seladas[0]['veiculo_id'] ?? 0) === 7, 'reserva nova grava o veiculo do trecho');

$_POST = [];
[$erroSem] = conformidade_selar_viagens($db, [$trip], true);
$ok(is_string($erroSem) && str_contains($erroSem, 'veículo'), 'reserva sem veiculo e recusada');

$muitos = $trip;
$muitos['pax'] = 9;
$_POST = ['veiculo_equipe' => ['ida' => '7']];
[$erroPax] = conformidade_selar_viagens($db, [$muitos], true);
$ok(is_string($erroPax) && str_contains($erroPax, 'lugares'), 'veiculo sem lugares suficientes e recusado');

$_POST = ['veiculo_equipe' => ['ida' => '7', 'volta' => '7']];
$volta = $trip;
$volta['tipo'] = 'volta';
[$erroVolta, $duas] = conformidade_selar_viagens($db, [$trip, $volta], true);
$ok($erroVolta === null && count($duas) === 2 && (int) $duas[1]['veiculo_id'] === 7, 'ida e volta gravam veiculo em cada trecho');

$dbLog = ['acessos' => [['dia' => today()->modify('-7 months')->format('Y-m-d'), 'em' => 'x', 'quem' => 'velho', 'ip' => '1']]];
conformidade_registrar_acesso($dbLog, 'admin');
$ok(count($dbLog['acessos']) === 1 && ($dbLog['acessos'][0]['quem'] ?? '') === 'admin', 'acesso com mais de 6 meses sai do registro');

if ($falhas > 0) {
    fwrite(STDERR, $falhas . " falha(s)\n");
    exit(1);
}
echo "tudo certo\n";
