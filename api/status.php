<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$banco = __DIR__ . '/../dados/saae.db';
if (!is_file($banco)) {
    http_response_code(503);
    echo json_encode(['sucesso' => false, 'mensagem' => 'Banco SQLite não encontrado'], JSON_UNESCAPED_UNICODE);
    exit;
}

$tabelas = [
    'estacao-heartbeat' => 'estacao_heartbeat',
    'bombacorrego' => 'bombacorrego',
    'estadorele' => 'estadorele',
    'nivelalta' => 'nivelalta',
    'nivelquadrada' => 'nivelquadrada',
    'sirene' => 'sirene',
    'statussirene' => 'statussirene'
];

try {
    $pdo = new PDO('sqlite:file:' . realpath($banco) . '?mode=ro', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);

    $dados = [];
    foreach ($tabelas as $feed => $tabela) {
        // Os nomes das tabelas são constantes definidas neste arquivo.
        // O heartbeat do Córrego é identificado exclusivamente pelo valor 1.
        // Outros valores (ex.: 2, de outra estação) não alteram seu estado.
        $filtro = $feed === 'estacao-heartbeat' ? " WHERE TRIM(valor) = '1'" : '';
        $resultado = $pdo->query("SELECT id, valor, data_hora FROM {$tabela}{$filtro} ORDER BY id DESC LIMIT 1")->fetch();
        if ($resultado) {
            $dados[$feed] = [
                'id' => (int)$resultado['id'],
                'valor' => $resultado['valor'],
                'recebido_em' => $resultado['data_hora']
            ];
        }
    }

    $ultimoHeartbeat = $pdo->query("
        SELECT data_hora FROM estacao_heartbeat
        WHERE origem = 'MQTT' AND TRIM(valor) = '1'
        ORDER BY id DESC LIMIT 1
    ")->fetchColumn();

    // Caixa Alta: somente heartbeat MQTT com valor 2.
    // O valor 1 permanece exclusivo do Córrego.
    $ultimoHeartbeatCaixaAlta = $pdo->query("
        SELECT data_hora FROM estacao_heartbeat
        WHERE origem = 'MQTT' AND TRIM(valor) = '2'
        ORDER BY id DESC LIMIT 1
    ")->fetchColumn();

    // Reconstitui os estados em ordem temporal. Registros INICIALIZACAO
    // são observações recebidas na inicialização, não mudanças físicas confirmadas.
    $consulta = $pdo->query("
        SELECT valor, data_hora, origem, 'botao' AS equipamento, id FROM bombacorrego
        UNION ALL
        SELECT valor, data_hora, origem, 'rele' AS equipamento, id FROM estadorele
        ORDER BY data_hora ASC, equipamento ASC, id ASC
    ");

    $estadoBotao = null;
    $estadoRele = null;
    $inicioDivergencia = null;
    $inicioInferido = false;

    while ($evento = $consulta->fetch()) {
        if ($evento['equipamento'] === 'botao') {
            $estadoBotao = strtoupper(trim((string)$evento['valor']));
        } else {
            $estadoRele = strtolower(trim((string)$evento['valor']));
        }

        $divergente = $estadoBotao === 'HIGH' && $estadoRele === 'desligado';
        if ($divergente && $inicioDivergencia === null) {
            $inicioDivergencia = $evento['data_hora'];
            $inicioInferido = $evento['origem'] === 'INICIALIZACAO';
        } elseif (!$divergente) {
            $inicioDivergencia = null;
            $inicioInferido = false;
        }
    }

    $divergenciaAtiva = $estadoBotao === 'HIGH' && $estadoRele === 'desligado';
    $segundosDivergencia = 0;
    if ($divergenciaAtiva && $inicioDivergencia !== null) {
        $inicioTimestamp = strtotime((string)$inicioDivergencia);
        if ($inicioTimestamp !== false) {
            $segundosDivergencia = max(0, time() - $inicioTimestamp);
        }
    }

    $alertaBomba = [
        'divergencia' => $divergenciaAtiva,
        'inicio' => $inicioDivergencia,
        'inicio_inferido' => $inicioInferido,
        'segundos' => $segundosDivergencia,
        'limite_segundos' => 120,
        'critico' => $divergenciaAtiva && $segundosDivergencia > 120
    ];

    // FUNCIONAMENTO DO DIA — reconstrução usando as tabelas originais.
    // O primeiro comando HIGH inicia a jornada; o estado do rele determina os tempos.
    $fuso = new DateTimeZone('America/Sao_Paulo');
    $agora = new DateTimeImmutable('now', $fuso);
    $hoje = $agora->format('Y-m-d');
    $comecoDia = $agora->setTime(0, 0, 0)->getTimestamp();
    $fim = $agora->getTimestamp();
    $funcionamento = [
        'data' => $hoje,
        'horario_inicio' => null,
        'tempo_trabalho_segundos' => null,
        'tempo_ligada_segundos' => null,
        'tempo_desligada_segundos' => null,
        'primeiro_alta_100' => null,
        'primeiro_quadrada_100' => null,
        'calculado_em' => $agora->format(DateTimeInterface::ATOM),
        'completo' => false,
        'estado_atual' => null,
        'inicio_inferido' => false,
        'intervalos_desconhecidos_segundos' => 0,
        'tempos_parciais' => false,
        'observacao_tempos' => null
    ];

    $dataEvento = static function (string $texto): ?int {
        try { return (new DateTimeImmutable($texto))->getTimestamp(); }
        catch (Throwable $e) { return null; }
    };
    $fmt = static function (int $segundos) use ($fuso): string {
        return (new DateTimeImmutable('@' . $segundos))->setTimezone($fuso)->format('H:i:s');
    };
    $eventos = [];
    $existeEventos = (bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='funcionamento_eventos'")->fetchColumn();
    if ($existeEventos) {
        $consultaDiario = $pdo->prepare('SELECT id, tipo, valor, timestamp FROM funcionamento_eventos WHERE dia=? ORDER BY timestamp, id');
        $consultaDiario->execute([$hoje]);
        $eventos = $consultaDiario->fetchAll();
    }

    $inicio = null;
    foreach ($eventos as $evento) {
        $t = (int)$evento['timestamp'];
        if ($t < $comecoDia || $t > $fim) continue;
        if ($evento['tipo'] === 'primeiro_high' && $inicio === null) $inicio = $t;
        if ($evento['tipo'] === 'primeiro_alta_100' && $funcionamento['primeiro_alta_100'] === null) $funcionamento['primeiro_alta_100'] = $fmt($t);
        if ($evento['tipo'] === 'primeiro_quadrada_100' && $funcionamento['primeiro_quadrada_100'] === null) $funcionamento['primeiro_quadrada_100'] = $fmt($t);
    }

    // Recuperar primeiro HIGH diretamente dos comandos, caso o evento-resumo
    // ainda não existisse (ex.: quando a nova versão foi instalada no meio do dia).
    if ($inicio === null) {
        $anterior = null;
        $cmd = $pdo->query('SELECT valor, origem, data_hora FROM bombacorrego ORDER BY id ASC');
        while ($registro = $cmd->fetch()) {
            $t = $dataEvento((string)$registro['data_hora']);
            if ($t === null || $t > $fim) continue;
            $valor = strtoupper(trim((string)$registro['valor']));
            if (!in_array($valor, ['HIGH','LOW'], true)) continue;
            $inicializacao = $registro['origem'] === 'INICIALIZACAO';
            if ($t >= $comecoDia && $valor === 'HIGH' && $anterior !== 'HIGH' && !$inicializacao) {
                $inicio = $t;
                $funcionamento['inicio_inferido'] = true;
                break;
            }
            $anterior = $valor;
        }
    }

    // Recupera transições do nível das caixas, respeitando a primeira chegada
    // a 100% por dia e sem contar a primeira leitura isolada como transição.
    foreach (['nivelalta' => 'primeiro_alta_100', 'nivelquadrada' => 'primeiro_quadrada_100'] as $tabela => $chave) {
        if ($funcionamento[$chave] !== null) continue;
        $anterior = null;
        $consultaNivel = $pdo->query("SELECT valor, origem, data_hora FROM {$tabela} ORDER BY id ASC");
        while ($registro = $consultaNivel->fetch()) {
            $t = $dataEvento((string)$registro['data_hora']);
            if ($t === null || $t > $fim) continue;
            $n = str_replace(',', '.', trim((string)$registro['valor']));
            if (!is_numeric($n)) continue;
            $atual = (float)$n;
            if ($t >= $comecoDia && $anterior !== null && $anterior < 100 && $atual >= 100 && $registro['origem'] !== 'INICIALIZACAO') {
                $funcionamento[$chave] = $fmt($t);
                break;
            }
            $anterior = $atual;
        }
    }

    if ($inicio !== null) {
        $funcionamento['horario_inicio'] = $fmt($inicio);
        $funcionamento['tempo_trabalho_segundos'] = max(0, $fim - $inicio);

        // Pré-estado do relé: última leitura conhecida ANTES ou NO instante do
        // primeiro HIGH. Sem essa busca, o primeiro intervalo fica desconhecido,
        // embora a informação já exista no banco.
        $estado = null;
        $marcas = [];
        $releHistorico = $pdo->query('SELECT id, valor, origem, data_hora FROM estadorele ORDER BY id ASC');
        while ($registro = $releHistorico->fetch()) {
            $t = $dataEvento((string)$registro['data_hora']);
            if ($t === null || $t > $fim) continue;
            $valor = strtolower(trim((string)$registro['valor']));
            if (!in_array($valor, ['ligado','desligado'], true)) continue;
            if ($t <= $inicio) {
                $estado = $valor;
            } else {
                $marcas[] = ['t' => $t, 'estado' => $valor, 'origem' => $registro['origem'], 'ordem' => (int)$registro['id']];
            }
        }
        // Transições adicionais do histórico diário. Úteis se houver uma
        // escrita em uma tabela e falha temporária ao escrever na outra.
        foreach ($eventos as $evento) {
            if ($evento['tipo'] !== 'rele_estado') continue;
            $t = (int)$evento['timestamp'];
            $v = strtolower(trim((string)$evento['valor']));
            if (!in_array($v, ['ligado','desligado'], true)) continue;
            if ($t <= $inicio) { if ($t === $inicio) $estado = $v; continue; }
            if ($t > $fim) continue;
            $marcas[] = ['t' => $t, 'estado' => $v, 'origem' => 'EVENTO_DIARIO', 'ordem' => 0];
        }
        usort($marcas, static fn($a,$b) => ($a['t'] <=> $b['t']) ?: ($a['ordem'] <=> $b['ordem']));
        $ultima = $inicio;
        $ligada = 0;
        $desligada = 0;
        $desconhecido = 0;
        foreach ($marcas as $marca) {
            $delta = max(0, $marca['t'] - $ultima);
            if ($estado === 'ligado') $ligada += $delta;
            elseif ($estado === 'desligado') $desligada += $delta;
            else $desconhecido += $delta;
            // Uma leitura de inicialização que contradiz o último estado conhecido
            // indica mudança durante a desconexão; o intervalo exato não é sabido.
            if ($marca['origem'] === 'INICIALIZACAO' && $estado !== null && $estado !== $marca['estado']) {
                if ($estado === 'ligado') $ligada -= $delta;
                elseif ($estado === 'desligado') $desligada -= $delta;
                $desconhecido += $delta;
            }
            $estado = $marca['estado'];
            $ultima = $marca['t'];
        }
        $delta = max(0, $fim - $ultima);
        if ($estado === 'ligado') $ligada += $delta;
        elseif ($estado === 'desligado') $desligada += $delta;
        else $desconhecido += $delta;
        $funcionamento['estado_atual'] = $estado;
        $funcionamento['intervalos_desconhecidos_segundos'] = $desconhecido;
        // Sempre expor o tempo dos trechos observados. Quando existe uma lacuna,
        // esses são acumulados PARCIAIS (mínimos conhecidos), não o total exato.
        // A interface pode exibir o valor e sinalizar a incerteza pelo campo
        // tempos_parciais/observacao_tempos, sem inventar os trechos ausentes.
        $funcionamento['tempo_ligada_segundos'] = $ligada;
        $funcionamento['tempo_desligada_segundos'] = $desligada;
        $funcionamento['completo'] = ($desconhecido === 0);
        $funcionamento['tempos_parciais'] = ($desconhecido > 0);
        if ($desconhecido > 0) {
            $funcionamento['observacao_tempos'] =
                'Totais parciais: existem intervalos sem estado confirmado do relé.';
        }
    }

    echo json_encode([
        'sucesso' => true,
        'feeds' => $dados,
        'funcionamento_dia' => $funcionamento,
        'comunicacao' => [
            'corrego' => [
                'ultimo_heartbeat' => $ultimoHeartbeat ?: null,
                'limite_segundos' => 180
            ],
            'caixa_alta' => [
                'ultimo_heartbeat' => $ultimoHeartbeatCaixaAlta ?: null,
                'limite_segundos' => 180
            ]
        ],
        'alertas' => ['bomba_corrego' => $alertaBomba],
        'controle' => ['bomba_configurada' => (static function (): bool {
            $arquivo = __DIR__ . '/../config/comandos.php';
            if (!is_file($arquivo)) return false;
            $c = require $arquivo;
            return is_array($c) && !empty($c['usuario']) && !empty($c['chave']) &&
                $c['usuario'] !== 'PREENCHA_USUARIO' && $c['chave'] !== 'PREENCHA_CHAVE';
        })()]
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

} catch (Throwable $erro) {
    error_log('SAAE status.php: ' . $erro->getMessage());
    http_response_code(503);
    echo json_encode([
        'sucesso' => false,
        'mensagem' => 'Erro ao consultar o banco SQLite'
    ], JSON_UNESCAPED_UNICODE);
}
