<?php
declare(strict_types=1);

/**
 * Arquivo: regras de cadastro e de viagem exigidas para a operação de transfer.
 * Liga com: ops.php, bootstrap.php, views de motorista, veículo, reserva e conformidade.
 * Por que existe: reserva, PDF e cadastro passam a exigir veículo, documentos e registros.
 */

/** Ano mínimo de fabricação aceito em Florianópolis: 8 anos, com o ano atual contando. */
function conformidade_ano_minimo(): int
{
    return (int) today()->format('Y') - 8;
}

/** Diz se a data ISO ainda vale hoje, inclusive no dia do vencimento. */
function conformidade_data_valida(string $data): bool
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) !== 1) {
        return false;
    }
    return $data >= today()->format('Y-m-d');
}

/** Categoria de CNH que cobre transporte de passageiros em automóvel. */
function conformidade_categoria_ok(string $categoria): bool
{
    $categoria = strtoupper(trim($categoria));
    foreach (['B', 'C', 'D', 'E', 'AB', 'AC', 'AD', 'AE'] as $ok) {
        if ($categoria === $ok) {
            return true;
        }
    }
    return false;
}

/**
 * Confere o cadastro do motorista.
 * Devolve a mensagem do que falta, ou texto vazio quando está completo e válido.
 */
function conformidade_motorista_erro(array $mot): string
{
    $nome = trim((string) ($mot['nome'] ?? ''));
    $cpf = preg_replace('/\D+/', '', (string) ($mot['cpf'] ?? '')) ?? '';
    $telefone = preg_replace('/\D+/', '', (string) ($mot['telefone'] ?? '')) ?? '';
    if ($nome === '' || strlen($cpf) !== 11 || strlen($telefone) < 10) {
        return 'O motorista precisa de nome, CPF e telefone.';
    }
    if (trim((string) ($mot['nascimento'] ?? '')) === '') {
        return 'Informe a data de nascimento do motorista.';
    }
    if (trim((string) ($mot['cnh'] ?? '')) === '') {
        return 'Informe o número da CNH.';
    }
    if (!conformidade_categoria_ok((string) ($mot['categoria'] ?? ''))) {
        return 'A CNH precisa ser categoria B ou superior.';
    }
    if (!conformidade_data_valida((string) ($mot['cnh_validade'] ?? ''))) {
        return 'A CNH está sem validade ou vencida.';
    }
    if (empty($mot['ear'])) {
        return 'A CNH precisa da anotação de atividade remunerada (EAR).';
    }
    if (trim((string) ($mot['certidao'] ?? '')) === '' || !conformidade_data_valida((string) ($mot['certidao_validade'] ?? ''))) {
        return 'Informe a certidão negativa criminal e a validade.';
    }
    if (trim((string) ($mot['inss'] ?? '')) === '') {
        return 'Informe a inscrição do motorista no INSS como contribuinte individual.';
    }
    return '';
}

/**
 * Confere o cadastro do veículo.
 * Devolve a mensagem do que falta, ou texto vazio quando está completo e válido.
 */
function conformidade_veiculo_erro(array $vei): string
{
    $placa = strtoupper(preg_replace('/\s+/', '', (string) ($vei['placa'] ?? '')) ?? '');
    $ano = (int) ($vei['ano'] ?? 0);
    if (trim((string) ($vei['apelido'] ?? '')) === '' || strlen($placa) < 7 || trim((string) ($vei['modelo'] ?? '')) === '') {
        return 'O veículo precisa de apelido, placa e modelo.';
    }
    if (trim((string) ($vei['marca'] ?? '')) === '' || trim((string) ($vei['cor'] ?? '')) === '') {
        return 'Informe marca e cor do veículo.';
    }
    if ($ano < conformidade_ano_minimo()) {
        return 'Em Florianópolis o veículo de turismo pode ter no máximo 8 anos. O ano mínimo agora é ' . conformidade_ano_minimo() . '.';
    }
    if ((int) ($vei['lugares'] ?? 0) < 1) {
        return 'Informe os lugares do veículo.';
    }
    if (trim((string) ($vei['crlv'] ?? '')) === '' || !conformidade_data_valida((string) ($vei['crlv_validade'] ?? ''))) {
        return 'Informe o CRLV e a validade.';
    }
    if (trim((string) ($vei['seguro_app'] ?? '')) === '' || !conformidade_data_valida((string) ($vei['seguro_validade'] ?? ''))) {
        return 'Informe o seguro APP de passageiros e a validade.';
    }
    return '';
}

/** Texto curto do veículo para lista, agenda e PDF. */
function conformidade_veiculo_rotulo(array $db, mixed $veiculoId): string
{
    $id = (int) $veiculoId;
    if ($id <= 0) {
        return '';
    }
    $i = index_of($db['veiculos'] ?? [], $id);
    if ($i === null) {
        return '';
    }
    $v = $db['veiculos'][$i];
    $partes = array_filter([
        trim((string) ($v['apelido'] ?? '')),
        trim(((string) ($v['marca'] ?? '')) . ' ' . ((string) ($v['modelo'] ?? ''))),
        strtoupper((string) ($v['placa'] ?? '')),
        ((int) ($v['ano'] ?? 0) > 0) ? (string) (int) $v['ano'] : '',
        trim((string) ($v['cor'] ?? '')),
    ], static fn(string $p): bool => $p !== '');
    return implode(' · ', $partes);
}

/** Chave do POST do veículo conforme o trecho gravado. */
function conformidade_chave_veiculo(array $trip, int $indice, bool $criando): string
{
    if ((string) ($trip['tipo'] ?? '') === 'hora') {
        return 'hora';
    }
    if ((string) ($trip['tipo'] ?? '') === 'volta') {
        return 'volta';
    }
    if ($criando && (string) ($trip['conjunto'] ?? '') === 'trajetos') {
        $ordem = (int) ($trip['ordem'] ?? 0);
        return 't' . ($ordem > 0 ? $ordem - 1 : $indice);
    }
    if ((string) ($trip['conjunto'] ?? '') === 'trajetos' || (string) ($trip['tipo'] ?? '') === 'trajetos') {
        return 't0';
    }
    return 'ida';
}

/**
 * Grava o veículo de cada trecho e recusa reserva sem veículo apto.
 * Também recusa motorista com cadastro incompleto ou documento vencido.
 */
function conformidade_selar_viagens(array $db, array $trips, bool $criando): array
{
    $saida = [];
    foreach ($trips as $i => $trip) {
        if (!is_array($trip)) {
            continue;
        }
        $chave = conformidade_chave_veiculo($trip, (int) $i, $criando);
        $vid = (int) (($_POST['veiculo_equipe'][$chave] ?? 0));
        if ($vid <= 0) {
            $vid = (int) ($trip['veiculo_id'] ?? 0);
        }
        $quem = (string) ($trip['quem'] ?? 'motorista');
        if ($quem !== 'parceiro' && (int) ($trip['motorista_id'] ?? 0) <= 0 && $criando) {
            return ['Escolha o motorista e o veículo de cada trecho.', []];
        }
        if ($vid <= 0) {
            return ['Selecione o veículo de cada trecho. A reserva não é criada sem o carro da viagem.', []];
        }
        $iv = index_of($db['veiculos'] ?? [], $vid);
        if ($iv === null) {
            return ['O veículo selecionado não está na frota.', []];
        }
        $vei = $db['veiculos'][$iv];
        if ((string) ($vei['status'] ?? '') !== 'ativo') {
            return ['O veículo ' . (string) ($vei['placa'] ?? '') . ' não está ativo.', []];
        }
        $erroVei = conformidade_veiculo_erro($vei);
        if ($erroVei !== '') {
            return [$erroVei . ' Complete o cadastro do veículo antes de usar na reserva.', []];
        }
        if ((int) ($trip['pax'] ?? 1) > (int) ($vei['lugares'] ?? 0)) {
            return ['O veículo escolhido não tem lugares para todos os passageiros.', []];
        }
        if ($quem !== 'parceiro') {
            $ids = [];
            $principal = (int) ($trip['motorista_id'] ?? 0);
            if ($principal > 0) {
                $ids[] = $principal;
            }
            foreach (is_array($trip['extras'] ?? null) ? $trip['extras'] : [] as $extra) {
                $eid = is_array($extra) ? (int) ($extra['id'] ?? $extra['motorista_id'] ?? 0) : (int) $extra;
                if ($eid > 0) {
                    $ids[] = $eid;
                }
            }
            if ($ids === []) {
                return ['Escolha o motorista de cada trecho.', []];
            }
            foreach ($ids as $mid) {
                $im = index_of($db['motoristas'] ?? [], $mid);
                if ($im === null) {
                    return ['Motorista não encontrado.', []];
                }
                $erroMot = conformidade_motorista_erro($db['motoristas'][$im]);
                if ($erroMot !== '') {
                    return [$erroMot . ' Complete o cadastro de ' . (string) ($db['motoristas'][$im]['nome'] ?? 'motorista') . '.', []];
                }
            }
        }
        $trip['veiculo_id'] = $vid;
        $saida[] = $trip;
    }
    return [null, $saida];
}

/** Diz se o endereço parece sair de Florianópolis e entrar em regra de outra cidade ou do estado. */
function conformidade_fora_floripa(string $texto): bool
{
    $t = mb_strtolower($texto);
    foreach (['balneário', 'balneario', 'camboriú', 'camboriu', 'itajaí', 'itajai', 'joinville', 'blumenau', 'curitiba', 'porto alegre', 'são paulo', 'sao paulo'] as $cidade) {
        if (str_contains($t, $cidade)) {
            return true;
        }
    }
    return false;
}

/** Guarda o acesso por 6 meses, como pede o Marco Civil. */
function conformidade_registrar_acesso(array &$db, string $quem): void
{
    $lista = is_array($db['acessos'] ?? null) ? $db['acessos'] : [];
    $corte = today()->modify('-6 months')->format('Y-m-d');
    $lista = array_values(array_filter($lista, static function ($item) use ($corte): bool {
        return is_array($item) && (string) ($item['dia'] ?? '') >= $corte;
    }));
    $lista[] = [
        'em' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
        'dia' => today()->format('Y-m-d'),
        'quem' => clip($quem, 80),
        'ip' => clip((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 45),
    ];
    if (count($lista) > 4000) {
        $lista = array_slice($lista, -4000);
    }
    $db['acessos'] = $lista;
}
