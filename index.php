<?php
require_once __DIR__ . '/config/init.php';

$database = new Database();
$db = $database->getConnection();
$user = new User($db);
$user->ensureUserTypeSession();

if ($user->isLoggedIn() && !($user->isAdmin() || $user->isNivel0() || $user->isNivel1() || $user->isNivel2())) {
    header('Location: eventos_por_tipo.php');
    exit;
}

$page_title = 'Dashboard';
require_once 'includes/header.php';

$curso = new Curso($db);
$turma = new Turma($db);
$configuracao = new Configuracao($db);
$tipo_evento_model = new TipoEvento($db);

$user_id = $_SESSION['user_id'];
$incluir_sabados = resolveIncluirSabadosSession();

$ano_corrente = (int) $configuracao->getAnoCorrente();
$escopo_turmas = escopoTurmaIdsDoUsuario($user, $db);
$cursos = $curso->getAll();
$turmas_ano_corrente_lista = $turma->getTurmasPorAnoCorrente($ano_corrente, $escopo_turmas);
if (is_array($escopo_turmas)) {
    $cursos_ids = [];
    foreach ($turmas_ano_corrente_lista as $t) {
        if (!empty($t['curso_id'])) {
            $cursos_ids[(int) $t['curso_id']] = true;
        }
    }
    $cursos = array_values(array_filter($cursos, function ($c) use ($cursos_ids) {
        return isset($cursos_ids[(int) ($c['id'] ?? 0)]);
    }));
}
$todos_tipos = $tipo_evento_model->getAll(false);

$tipos_por_id = [];
foreach ($todos_tipos as $t) {
    $tipos_por_id[(int) $t['id']] = $t['nome'];
}

$tipo_sigaa_id = $configuracao->getApiSigaaTipoEventoFaltaId();
if ($tipo_sigaa_id !== null && !isset($tipos_por_id[(int) $tipo_sigaa_id])) {
    $tipo_sigaa_id = null;
}
if ($tipo_sigaa_id === null) {
    $tipo_detectado = (new DashboardEstatisticas($db, []))->tipoDoRegistroAutomatico();
    if ($tipo_detectado !== null && isset($tipos_por_id[$tipo_detectado])) {
        $tipo_sigaa_id = $tipo_detectado;
    }
}

$filtro_curso = $_GET['filtro_curso'] ?? '';
$filtro_turma = $_GET['filtro_turma'] ?? '';
$apenas_meus_eventos = ($_GET['apenas_meus_eventos'] ?? '') === '1';
$filtro_autor = resolverFiltroAutorEventos($user, $user_id, $apenas_meus_eventos);

// Sem parâmetro, o filtro de tipo começa no tipo configurado em Configurações; "todos" remove o filtro.
$tipo_padrao_id = $configuracao->getDashboardTipoEventoPadraoId();
if ($tipo_padrao_id !== null && !isset($tipos_por_id[$tipo_padrao_id])) {
    $tipo_padrao_id = null;
}

$filtro_tipo_param = $_GET['filtro_tipo_evento'] ?? '';
if ($filtro_tipo_param === 'todos') {
    $tipo_selecionado_id = null;
} elseif ($filtro_tipo_param !== '' && isset($tipos_por_id[(int) $filtro_tipo_param])) {
    $tipo_selecionado_id = (int) $filtro_tipo_param;
} else {
    $tipo_selecionado_id = $tipo_padrao_id;
}
$tipo_e_padrao = $tipo_selecionado_id === $tipo_padrao_id;
$tipo_selecionado_nome = $tipo_selecionado_id !== null ? $tipos_por_id[$tipo_selecionado_id] : 'Todos os tipos';
$rotulo_ocorrencias = 'Eventos';

if (is_array($escopo_turmas) && $filtro_turma !== '' && !in_array((int) $filtro_turma, $escopo_turmas, true)) {
    $filtro_turma = '';
}

$filtros_base = [
    'ano' => $ano_corrente,
    'curso_id' => $filtro_curso,
    'turma_id' => $filtro_turma,
    'turma_ids' => is_array($escopo_turmas) ? $escopo_turmas : null,
    'registrado_por' => $filtro_autor['registrado_por'],
    'visibilidade_nivel2' => $filtro_autor['visibilidade_nivel2'],
    'incluir_sabados' => $incluir_sabados,
];
$stats = new DashboardEstatisticas($db, $filtros_base + ['tipo_evento_id' => $tipo_selecionado_id]);
$stats_todos_tipos = new DashboardEstatisticas($db, $filtros_base);

$por_turma = $stats->porTurma();
$por_mes_turma = $stats->porMesETurma();
$por_dia_turma = $stats->porDiaETurma();
// Para a falta do SIGAA, a contagem de marcações não é proporcional (um dia pode valer 1 ou 3 períodos):
// o ranking usa o percentual de faltas sobre os períodos dados.
$top_por_percentual = false;
if ($tipo_sigaa_id !== null && $tipo_selecionado_id === (int) $tipo_sigaa_id) {
    $top_alunos_por_turma = $stats->topAlunosPorPercentualFaltas(5);
    $top_por_percentual = !empty($top_alunos_por_turma);
}
if (!$top_por_percentual) {
    $top_alunos_por_turma = $stats->topAlunosPorTurma(5);
}
$totais_por_tipo = $stats_todos_tipos->totaisPorTipo();
$freq_disciplinas = $stats_todos_tipos->faltasPorDisciplina();

$meses_nomes = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
// Sempre o ano marcado como corrente nas Configurações — inteiro, mesmo depois
// que o calendário civil já virou. Não corta pelo mês atual.
$ultimo_mes = 12;
$labels_meses = $meses_nomes;

// Paleta categórica: a mesma cor identifica a turma em todos os gráficos.
$paleta = [
    '#4e79a7', '#f28e2b', '#e15759', '#76b7b2', '#59a14f', '#edc948', '#b07aa1', '#ff9da7', '#9c755f', '#17becf',
    '#8c564b', '#bcbd22', '#1f77b4', '#d62728', '#9467bd', '#2ca02c', '#ff7f0e', '#7f7f7f', '#e377c2', '#393b79',
];

$series_turma = [];
$total_selecionado = 0;
foreach ($por_turma as $i => $row) {
    $tid = (int) $row['id'];
    $series_turma[$tid] = [
        'id' => $tid,
        'label' => trim($row['curso_nome'] . ' ' . (int) $row['ano_curso'] . 'º'),
        'cor' => $paleta[$i % count($paleta)],
        'total' => (int) $row['total'],
        'mensal' => array_fill(0, $ultimo_mes, 0),
        'dias' => array_fill(0, 7, 0),
    ];
    $total_selecionado += (int) $row['total'];
}
foreach ($por_mes_turma as $row) {
    $tid = (int) $row['turma_id'];
    $mes_idx = (int) $row['mes'] - 1;
    if (isset($series_turma[$tid]) && $mes_idx >= 0 && $mes_idx < $ultimo_mes) {
        $series_turma[$tid]['mensal'][$mes_idx] = (int) $row['total'];
    }
}
$tem_domingo = false;
foreach ($por_dia_turma as $row) {
    $tid = (int) $row['turma_id'];
    $dia = (int) $row['dia'];
    if (isset($series_turma[$tid])) {
        $series_turma[$tid]['dias'][$dia] = (int) $row['total'];
        if ($dia === 6 && (int) $row['total'] > 0) {
            $tem_domingo = true;
        }
    }
}

// Top 5 por % do SIGAA não depende de haver eventos do tipo filtrado: monta as
// turmas a partir do ranking (e da lista do ano), reaproveitando cor quando já existe.
$series_top = $series_turma;
if ($top_por_percentual) {
    $turmas_por_id = [];
    foreach ($turmas_ano_corrente_lista as $t) {
        $turmas_por_id[(int) $t['id']] = $t;
    }
    $idx_cor = count($series_turma);
    $ordenadas = [];
    foreach ($turmas_ano_corrente_lista as $t) {
        $tid = (int) $t['id'];
        if (empty($top_alunos_por_turma[$tid])) {
            continue;
        }
        if (!isset($series_top[$tid])) {
            $series_top[$tid] = [
                'id' => $tid,
                'label' => trim(($t['curso_nome'] ?? '') . ' ' . (int) $t['ano_curso'] . 'º'),
                'cor' => $paleta[$idx_cor % count($paleta)],
                'total' => 0,
                'mensal' => array_fill(0, $ultimo_mes, 0),
                'dias' => array_fill(0, 7, 0),
            ];
            $idx_cor++;
        }
        $ordenadas[$tid] = $series_top[$tid];
    }
    foreach ($top_alunos_por_turma as $tid => $_) {
        $tid = (int) $tid;
        if (isset($ordenadas[$tid])) {
            continue;
        }
        if (!isset($series_top[$tid])) {
            $t = $turmas_por_id[$tid] ?? null;
            $series_top[$tid] = [
                'id' => $tid,
                'label' => $t
                    ? trim(($t['curso_nome'] ?? '') . ' ' . (int) $t['ano_curso'] . 'º')
                    : ('Turma #' . $tid),
                'cor' => $paleta[$idx_cor % count($paleta)],
                'total' => 0,
                'mensal' => array_fill(0, $ultimo_mes, 0),
                'dias' => array_fill(0, 7, 0),
            ];
            $idx_cor++;
        }
        $ordenadas[$tid] = $series_top[$tid];
    }
    $series_top = $ordenadas;
}
$mostrar_top5 = $top_por_percentual
    ? !empty($series_top)
    : ($total_selecionado > 0 && !empty($series_turma));

$dias_nomes = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
$indices_dias = [0, 1, 2, 3, 4];
if ($incluir_sabados) $indices_dias[] = 5;
if ($tem_domingo) $indices_dias[] = 6;
$labels_dias = array_map(function ($i) use ($dias_nomes) { return $dias_nomes[$i]; }, $indices_dias);

$params_base = [];
if ($filtro_curso) $params_base['filtro_curso'] = $filtro_curso;
if ($filtro_turma) $params_base['filtro_turma'] = $filtro_turma;
if (!$tipo_e_padrao) $params_base['filtro_tipo_evento'] = $tipo_selecionado_id ?? 'todos';
if (!$incluir_sabados) $params_base['incluir_sabados'] = '0';
if ($apenas_meus_eventos) $params_base['apenas_meus_eventos'] = '1';

$url_dashboard = function (array $sobrescrever) use ($params_base) {
    $p = array_filter(array_merge($params_base, $sobrescrever), function ($v) {
        return $v !== '' && $v !== null;
    });
    return 'index.php' . ($p ? '?' . http_build_query($p) : '');
};
$url_eventos_por_tipo = function ($tipo_id) use ($params_base) {
    $p = $params_base;
    $p['filtro_tipo_evento'] = $tipo_id;
    return 'eventos_por_tipo.php?' . http_build_query($p);
};

$distribuicao = [];
foreach ($totais_por_tipo as $row) {
    $tid = $row['tipo_id'] !== null ? (int) $row['tipo_id'] : null;
    if ($tid !== null && $tid === $tipo_sigaa_id) {
        continue;
    }
    $distribuicao[] = [
        'label' => $row['tipo_nome'],
        'total' => (int) $row['total'],
        'selecionado' => $tid !== null && $tid === $tipo_selecionado_id,
        'url' => $tid !== null ? $url_dashboard(['filtro_tipo_evento' => $tid === $tipo_padrao_id ? '' : $tid]) : null,
    ];
}

$limite_disciplinas = 15;
$total_disciplinas_freq = count($freq_disciplinas['linhas']);
$linhas_freq = $filtro_turma ? $freq_disciplinas['linhas'] : array_slice($freq_disciplinas['linhas'], 0, $limite_disciplinas);
$cores_extras = [];
$disciplinas_chart = [];
foreach ($linhas_freq as $row) {
    $tid = (int) $row['turma_id'];
    if (isset($series_turma[$tid])) {
        $cor = $series_turma[$tid]['cor'];
    } else {
        if (!isset($cores_extras[$tid])) {
            $cores_extras[$tid] = $paleta[(count($series_turma) + count($cores_extras)) % count($paleta)];
        }
        $cor = $cores_extras[$tid];
    }
    $nome = FrequenciaDisciplina::nomeLegivel($row['disciplina_nome']);
    $nome_turma = trim($row['curso_nome'] . ' ' . (int) $row['ano_curso'] . 'º');
    $disciplinas_chart[] = [
        'label' => $filtro_turma ? $nome : $nome . ' · ' . $nome_turma,
        'titulo' => $nome . ' · ' . $nome_turma,
        'turma' => $nome_turma,
        'turma_id' => $tid,
        'cod' => $row['cod_disciplina'],
        'cor' => $cor,
        'percentual' => (float) $row['percentual'],
        'faltas' => (int) $row['faltas'],
        'aulas' => (int) $row['aulas'],
        'alunos' => (int) $row['alunos'],
    ];
}

$filtros_alterados = $filtro_curso || $filtro_turma || !$tipo_e_padrao || !$incluir_sabados || $apenas_meus_eventos;

$chart_data = [
    'rotulo' => $rotulo_ocorrencias,
    'meses' => $labels_meses,
    'dias' => $labels_dias,
    'distribuicao' => $distribuicao,
    'disciplinas' => $disciplinas_chart,
    'turmas' => array_values(array_map(function ($s) use ($indices_dias, $url_dashboard) {
        return [
            'label' => $s['label'],
            'cor' => $s['cor'],
            'total' => $s['total'],
            'mensal' => $s['mensal'],
            'dias' => array_map(function ($i) use ($s) { return $s['dias'][$i]; }, $indices_dias),
            'url' => $url_dashboard(['filtro_turma' => $s['id']]),
        ];
    }, $series_turma)),
];

$sufixo_titulo = ' — ' . htmlspecialchars($tipo_selecionado_nome);

$filtros_descricao = [$tipo_selecionado_nome];
if ($filtro_curso) {
    foreach ($cursos as $c) {
        if ((string) $c['id'] === (string) $filtro_curso) {
            $filtros_descricao[] = $c['nome'];
            break;
        }
    }
} else {
    $filtros_descricao[] = 'Todos os cursos';
}
if ($filtro_turma) {
    foreach ($turmas_ano_corrente_lista as $t) {
        if ((string) $t['id'] === (string) $filtro_turma) {
            $filtros_descricao[] = ($filtro_curso ? '' : ($t['curso_nome'] ?? '') . ' ') . $t['ano_curso'] . 'º Ano';
            break;
        }
    }
}
$titulo_escopo = htmlspecialchars(implode(' · ', array_map('trim', array_slice($filtros_descricao, 1))));
$filtros_descricao[] = $incluir_sabados ? 'com sábados' : 'sem sábados';
if ($apenas_meus_eventos) {
    $filtros_descricao[] = 'apenas meus eventos';
}
$titulo_filtros = htmlspecialchars(implode(' · ', array_map('trim', $filtros_descricao)));
// Espaço extra para a legenda de cores, que quebra em linhas de cerca de quatro turmas.
$altura_legenda = function ($turmas) { return 16 + (int) ceil($turmas / 4) * 24; };
$altura_barras_turma = max(120, count($series_turma) * 30 + 30) + $altura_legenda(count($series_turma));
?>

<div class="card mb-4">
    <div class="card-body">
        <form method="GET" action="" class="row g-3 align-items-end">
            <input type="hidden" name="incluir_sabados" id="incluir_sabados_value" value="<?php echo $incluir_sabados ? '1' : '0'; ?>">
            <input type="hidden" name="apenas_meus_eventos" id="apenas_meus_eventos_value" value="<?php echo $apenas_meus_eventos ? '1' : '0'; ?>">
            <div class="col-md-3">
                <label for="filtro_tipo_evento" class="form-label">Tipo de evento</label>
                <select class="form-select form-select-sm" id="filtro_tipo_evento" name="filtro_tipo_evento" onchange="this.form.submit();">
                    <option value="todos" <?php echo $tipo_selecionado_id === null ? 'selected' : ''; ?>>Todos os tipos</option>
                    <?php foreach ($todos_tipos as $t): ?>
                    <option value="<?php echo (int) $t['id']; ?>" <?php echo $tipo_selecionado_id === (int) $t['id'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($t['nome']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label for="filtro_curso" class="form-label">Curso</label>
                <select class="form-select form-select-sm" id="filtro_curso" name="filtro_curso" onchange="document.getElementById('filtro_turma').value=''; this.form.submit();">
                    <option value="">Todos os cursos</option>
                    <?php foreach ($cursos as $c): ?>
                    <option value="<?php echo (int) $c['id']; ?>" <?php echo ((string) $filtro_curso === (string) $c['id']) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($c['nome']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label for="filtro_turma" class="form-label">Turma (Ano <?php echo $ano_corrente; ?>)</label>
                <select class="form-select form-select-sm" id="filtro_turma" name="filtro_turma" onchange="this.form.submit();">
                    <option value="">Todas as turmas</option>
                    <?php foreach ($turmas_ano_corrente_lista as $t): ?>
                    <?php if ($filtro_curso && (string) $t['curso_id'] !== (string) $filtro_curso) continue; ?>
                    <option value="<?php echo (int) $t['id']; ?>" <?php echo ((string) $filtro_turma === (string) $t['id']) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars(($t['curso_nome'] ?? '') . ' - ' . $t['ano_curso'] . 'º Ano'); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 d-flex flex-column gap-1">
                <div class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" id="incluir_sabados_cb" <?php echo $incluir_sabados ? 'checked' : ''; ?>
                           onchange="document.getElementById('incluir_sabados_value').value = this.checked ? '1' : '0'; this.form.submit();">
                    <label class="form-check-label" for="incluir_sabados_cb">Incluir sábados</label>
                </div>
                <div class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" id="apenas_meus_eventos_cb" <?php echo $apenas_meus_eventos ? 'checked' : ''; ?>
                           onchange="document.getElementById('apenas_meus_eventos_value').value = this.checked ? '1' : '0'; this.form.submit();">
                    <label class="form-check-label" for="apenas_meus_eventos_cb">Apenas meus eventos</label>
                </div>
            </div>
            <?php if ($filtros_alterados): ?>
            <div class="col-12">
                <a href="index.php?limpar_filtros=1" class="btn btn-secondary btn-sm">
                    <i class="bi bi-x-circle"></i> Filtros padrão
                </a>
            </div>
            <?php endif; ?>
        </form>
    </div>
</div>

<?php if ($total_selecionado === 0): ?>
<div class="alert alert-info">
    <i class="bi bi-info-circle"></i> Nenhum evento de <strong><?php echo htmlspecialchars($tipo_selecionado_nome); ?></strong> em <?php echo $ano_corrente; ?> com os filtros selecionados.
</div>
<?php else: ?>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h6 class="mb-0">Evolução mensal por turma em <?php echo $ano_corrente; ?> <span class="text-muted fw-normal">— <?php echo $titulo_filtros; ?></span></h6>
        <?php if ($tipo_selecionado_id !== null): ?>
        <a href="<?php echo htmlspecialchars($url_eventos_por_tipo($tipo_selecionado_id)); ?>" class="btn btn-sm btn-outline-secondary">
            <?php echo number_format($total_selecionado, 0, ',', '.'); ?> no ano <i class="bi bi-box-arrow-up-right"></i>
        </a>
        <?php else: ?>
        <span class="text-muted small"><?php echo number_format($total_selecionado, 0, ',', '.'); ?> no ano</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <div class="dashboard-chart" style="height: 280px;"><canvas id="chartMensal"></canvas></div>
        <div class="small text-muted mt-2">Clique na legenda para ligar ou desligar uma linha.</div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header">
        <h6 class="mb-0">Total de <?php echo strtolower($rotulo_ocorrencias); ?> por turma<?php echo $sufixo_titulo; ?></h6>
    </div>
    <div class="card-body">
        <div class="dashboard-chart" style="height: <?php echo $altura_barras_turma; ?>px;"><canvas id="chartTurmas"></canvas></div>
        <div class="small text-muted mt-2">Clique em uma barra para filtrar o dashboard pela turma.</div>
    </div>
</div>

<?php endif; ?>

<?php if ($mostrar_top5): ?>
<h6 class="mb-3">Top 5 alunos por turma<?php echo $top_por_percentual ? '' : $sufixo_titulo; ?><?php if ($top_por_percentual): ?> <span class="text-muted fw-normal">— por percentual de faltas no SIGAA</span><?php endif; ?></h6>
<div class="row g-3 mb-4">
    <?php foreach ($series_top as $tid => $serie): ?>
    <?php $top = $top_alunos_por_turma[$tid] ?? []; ?>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center gap-2">
                <h6 class="mb-0 d-flex align-items-center gap-2">
                    <span class="dashboard-turma-cor" style="background-color: <?php echo $serie['cor']; ?>;"></span>
                    <?php echo htmlspecialchars($serie['label']); ?>
                </h6>
                <?php if (!$top_por_percentual): ?>
                <span class="text-muted small"><?php echo number_format($serie['total'], 0, ',', '.'); ?> <?php echo strtolower($rotulo_ocorrencias); ?></span>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <?php if (empty($top)): ?>
                <p class="text-muted text-center my-3">Nenhum aluno encontrado.</p>
                <?php else: ?>
                <table class="table table-hover table-sm mb-0 align-middle">
                    <tbody>
                        <?php $max_top = $top_por_percentual ? max(0.1, (float) $top[0]['percentual']) : max(1, (int) $top[0]['total']); ?>
                        <?php foreach ($top as $pos => $al): ?>
                        <?php
                        if ($top_por_percentual) {
                            $valor_top = (float) $al['percentual'];
                            $critico_top = $valor_top > FrequenciaDisciplina::LIMITE_FALTAS;
                            $texto_top = number_format($valor_top, 1, ',', '.') . '%';
                            $detalhe_top = (int) $al['faltas'] . ' faltas em ' . number_format((int) $al['aulas'], 0, ',', '.') . ' períodos';
                        } else {
                            $valor_top = (int) $al['total'];
                            $critico_top = false;
                            $texto_top = (string) $valor_top;
                            $detalhe_top = 'Último: ' . (!empty($al['ultimo_evento']) ? date('d/m/Y', strtotime($al['ultimo_evento'])) : '-');
                        }
                        ?>
                        <tr class="dashboard-top-aluno" data-aluno-id="<?php echo (int) $al['id']; ?>" data-aluno-nome="<?php echo htmlspecialchars($al['nome'] ?? ''); ?>" style="cursor: pointer;" title="Ver ficha ou frequência do aluno">
                            <td class="text-muted ps-3" style="width: 2rem;"><?php echo $pos + 1; ?></td>
                            <td>
                                <div><?php echo htmlspecialchars($al['nome'] ?? '-'); ?></div>
                                <div class="small text-muted"><?php echo htmlspecialchars($detalhe_top); ?></div>
                            </td>
                            <td class="text-end pe-3" style="width: 150px;">
                                <div class="d-flex align-items-center gap-2 justify-content-end">
                                    <div class="progress flex-grow-1" style="height: 6px; max-width: 90px;">
                                        <div class="progress-bar" style="width: <?php echo round(($valor_top / $max_top) * 100); ?>%; background-color: <?php echo $critico_top ? '#dc3545' : $serie['cor']; ?>;"></div>
                                    </div>
                                    <strong class="<?php echo $critico_top ? 'text-danger' : ''; ?>"><?php echo $texto_top; ?></strong>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($total_selecionado > 0): ?>
<div class="card mb-4">
    <div class="card-header">
        <h6 class="mb-0"><?php echo $rotulo_ocorrencias; ?> por dia da semana e turma<?php echo $sufixo_titulo; ?></h6>
    </div>
    <div class="card-body">
        <div class="dashboard-chart dashboard-chart-lg"><canvas id="chartDias"></canvas></div>
        <div class="small text-muted mt-2">Clique na legenda para ligar ou desligar uma turma.</div>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($disciplinas_chart)): ?>
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h6 class="mb-0">Percentual de faltas por disciplina em <?php echo $ano_corrente; ?> <span class="text-muted fw-normal">— <?php echo $titulo_escopo; ?></span></h6>
        <?php if (!empty($freq_disciplinas['atualizado_em'])): ?>
        <span class="text-muted small">SIGAA, atualizado em <?php echo date('d/m/Y H:i', strtotime($freq_disciplinas['atualizado_em'])); ?></span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <div class="dashboard-chart" style="height: <?php echo max(120, count($disciplinas_chart) * 28 + 40) + $altura_legenda(count(array_unique(array_column($disciplinas_chart, 'turma_id')))); ?>px;"><canvas id="chartDisciplinas"></canvas></div>
        <div class="small text-muted mt-2">
            Faltas divididas pelos períodos dados no ano, somando os alunos da turma.
            Disciplinas com menos de <?php echo DashboardEstatisticas::MIN_ALUNOS_DISCIPLINA; ?> alunos na turma (dependências) ficam de fora.
            <?php if (!$filtro_turma && $total_disciplinas_freq > count($disciplinas_chart)): ?>
            Mostrando as <?php echo count($disciplinas_chart); ?> maiores de <?php echo $total_disciplinas_freq; ?>; filtre por turma para ver todas.
            <?php endif; ?>
            Clique em uma barra para ver o percentual de cada aluno.
        </div>
    </div>
</div>

<div class="modal fade" id="modalFrequenciaDisciplina" tabindex="-1" aria-labelledby="modalFrequenciaDisciplinaLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title d-flex align-items-center gap-2" id="modalFrequenciaDisciplinaLabel">
                    <span class="dashboard-turma-cor" id="freqDisciplinaCor"></span>
                    <span id="freqDisciplinaTitulo"></span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body p-0">
                <div class="px-3 py-2 small text-muted border-bottom" id="freqDisciplinaResumo"></div>
                <div id="freqDisciplinaConteudo"></div>
            </div>
            <div class="modal-footer justify-content-between">
                <span class="small text-muted">
                    Em vermelho, acima de <?php echo FrequenciaDisciplina::LIMITE_FALTAS; ?>% de faltas (frequência abaixo de <?php echo 100 - FrequenciaDisciplina::LIMITE_FALTAS; ?>%). Clique em um aluno para ver a ficha ou a frequência.
                </span>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($distribuicao)): ?>
<div class="card mb-4">
    <div class="card-header">
        <h6 class="mb-0">Distribuição dos demais eventos</h6>
    </div>
    <div class="card-body">
        <div class="dashboard-chart" style="height: <?php echo max(120, count($distribuicao) * 30 + 30); ?>px;"><canvas id="chartTipos"></canvas></div>
        <div class="small text-muted mt-2">Clique em uma barra para ver a evolução daquele tipo no dashboard.</div>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/views/eventos/view_modal.php'; ?>
<?php require_once __DIR__ . '/views/alunos/ficha_modal.php'; ?>
<?php require_once __DIR__ . '/views/alunos/frequencia_modal.php'; ?>

<div class="dropdown-menu" id="dashboardAlunoMenu" style="position: fixed; z-index: 1070;">
    <h6 class="dropdown-header text-truncate" id="dashboardAlunoMenuNome" style="max-width: 280px;"></h6>
    <button class="dropdown-item" type="button" data-acao="ficha">
        <i class="bi bi-file-text text-info"></i> Ver Ficha
    </button>
    <button class="dropdown-item" type="button" data-acao="frequencia">
        <i class="bi bi-calendar-check text-success"></i> Ver Frequência e Notas
    </button>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
(function () {
    var dados = <?php echo json_encode($chart_data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

    function abrirFichaAluno(alunoId) {
        fetch('api/get_aluno_ficha.php?id=' + encodeURIComponent(alunoId))
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (data.error) {
                    alert(data.error);
                    return;
                }
                viewFichaAluno(data);
            })
            .catch(function () {
                alert('Erro ao carregar dados do aluno.');
            });
    }

    var menuAluno = document.getElementById('dashboardAlunoMenu');
    var alunoDoMenu = null;

    function fecharMenuAluno() {
        if (!alunoDoMenu) return;
        menuAluno.classList.remove('show');
        alunoDoMenu = null;
    }

    function abrirMenuAluno(evento, aluno, modalOrigem) {
        evento.preventDefault();
        evento.stopPropagation();
        alunoDoMenu = { aluno: aluno, modalOrigem: modalOrigem || null };
        document.getElementById('dashboardAlunoMenuNome').textContent = aluno.nome;
        menuAluno.classList.add('show');
        menuAluno.style.left = Math.max(8, Math.min(evento.clientX, window.innerWidth - menuAluno.offsetWidth - 8)) + 'px';
        menuAluno.style.top = Math.max(8, Math.min(evento.clientY, window.innerHeight - menuAluno.offsetHeight - 8)) + 'px';
    }

    menuAluno.addEventListener('click', function (e) {
        var botao = e.target.closest('[data-acao]');
        if (!botao || !alunoDoMenu) return;
        var aluno = alunoDoMenu.aluno;
        var modalOrigem = alunoDoMenu.modalOrigem;
        var abrir = botao.getAttribute('data-acao') === 'frequencia'
            ? function () { window.viewFrequenciaAluno(aluno); }
            : function () { abrirFichaAluno(aluno.id); };
        fecharMenuAluno();
        var instancia = modalOrigem && typeof bootstrap !== 'undefined' ? bootstrap.Modal.getInstance(modalOrigem) : null;
        if (instancia && modalOrigem.classList.contains('show')) {
            // O Bootstrap não empilha modais: fecha a janela de origem antes de abrir a do aluno.
            modalOrigem.addEventListener('hidden.bs.modal', abrir, { once: true });
            instancia.hide();
        } else {
            abrir();
        }
    });

    document.addEventListener('click', function (e) {
        if (!menuAluno.contains(e.target)) fecharMenuAluno();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') fecharMenuAluno();
    });
    window.addEventListener('scroll', fecharMenuAluno, true);
    window.addEventListener('resize', fecharMenuAluno);

    document.querySelectorAll('.dashboard-top-aluno').forEach(function (tr) {
        tr.addEventListener('click', function (e) {
            abrirMenuAluno(e, { id: tr.getAttribute('data-aluno-id'), nome: tr.getAttribute('data-aluno-nome') });
        });
    });

    if (typeof Chart === 'undefined') {
        return;
    }

    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
    Chart.defaults.color = '#6c757d';
    Chart.defaults.plugins.legend.labels.boxWidth = 12;

    var eixoInteiro = { beginAtZero: true, ticks: { precision: 0 } };
    var urlsTurmas = dados.turmas.map(function (t) { return t.url; });

    function criarGrafico(id, config) {
        var canvas = document.getElementById(id);
        return canvas ? new Chart(canvas, config) : null;
    }

    function transparente(hex, alfa) {
        var n = parseInt(hex.slice(1), 16);
        return 'rgba(' + ((n >> 16) & 255) + ', ' + ((n >> 8) & 255) + ', ' + (n & 255) + ', ' + alfa + ')';
    }

    function cursorLink(urls) {
        return function (evt, elementos) {
            var url = elementos.length ? urls[elementos[0].index] : null;
            evt.native.target.style.cursor = url ? 'pointer' : 'default';
        };
    }

    function cliqueLink(urls) {
        return function (evt, elementos) {
            if (!elementos.length) return;
            var url = urls[elementos[0].index];
            if (url) window.location.href = url;
        };
    }

    function somar(valores) {
        return valores.reduce(function (acc, v) { return acc + v; }, 0);
    }

    function formatarPercentual(valor, soma) {
        var pct = soma ? (valor / soma) * 100 : 0;
        return pct.toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
    }

    function formatarDecimal(valor) {
        return valor.toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
    }

    // Escreve "valor (percentual)" na ponta de cada barra horizontal; sem soma, apenas o valor.
    function rotulosBarras(soma, formatar) {
        return {
            id: 'rotulosBarras',
            afterDatasetsDraw: function (chart) {
                var ctx = chart.ctx;
                ctx.save();
                ctx.font = '600 12px ' + Chart.defaults.font.family;
                ctx.fillStyle = '#495057';
                ctx.textBaseline = 'middle';
                chart.getDatasetMeta(0).data.forEach(function (barra, idx) {
                    var valor = chart.data.datasets[0].data[idx];
                    var texto = formatar ? formatar(valor)
                        : (soma ? valor + '  (' + formatarPercentual(valor, soma) + ')' : String(valor));
                    ctx.fillText(texto, barra.x + 6, barra.y);
                });
                ctx.restore();
            }
        };
    }

    // Mesma marca de cor nos gráficos de linha e de barra: bloco sólido, sem a borda que só as linhas desenham.
    var legendaTurmas = {
        position: 'bottom',
        labels: {
            boxWidth: 28,
            boxHeight: 8,
            padding: 14,
            generateLabels: function (chart) {
                return Chart.defaults.plugins.legend.labels.generateLabels(chart).map(function (item) {
                    var ds = chart.data.datasets[item.datasetIndex];
                    var corTurma = ds.borderColor || ds.backgroundColor;
                    item.fillStyle = corTurma;
                    item.strokeStyle = corTurma;
                    item.lineWidth = 0;
                    item.lineDash = [];
                    return item;
                });
            }
        }
    };

    // Legenda das cores de turma para gráficos de uma só série, em que cada barra tem a cor da sua turma.
    function legendaCoresTurmas(itens) {
        var ordemTurmas = dados.turmas.map(function (t) { return t.label; });
        var unicos = [];
        itens.forEach(function (item) {
            if (!unicos.some(function (u) { return u.label === item.label; })) unicos.push(item);
        });
        unicos.sort(function (a, b) {
            var ia = ordemTurmas.indexOf(a.label), ib = ordemTurmas.indexOf(b.label);
            return (ia < 0 ? Infinity : ia) - (ib < 0 ? Infinity : ib);
        });
        return {
            position: 'bottom',
            onClick: function () {},
            labels: {
                boxWidth: 28,
                boxHeight: 8,
                padding: 14,
                generateLabels: function () {
                    return unicos.map(function (item) {
                        return { text: item.label, fillStyle: item.cor, strokeStyle: item.cor, lineWidth: 0, hidden: false };
                    });
                }
            }
        };
    }

    criarGrafico('chartMensal', {
        type: 'line',
        data: {
            labels: dados.meses,
            datasets: dados.turmas.map(function (t) {
                return {
                    label: t.label,
                    data: t.mensal,
                    borderColor: t.cor,
                    backgroundColor: t.cor,
                    fill: false,
                    tension: 0.3,
                    pointRadius: 3,
                    pointHoverRadius: 5,
                    borderWidth: 2
                };
            })
        },
        options: {
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: { x: { grid: { display: false } }, y: eixoInteiro },
            plugins: {
                legend: legendaTurmas,
                tooltip: {
                    itemSort: function (a, b) { return b.parsed.y - a.parsed.y; }
                }
            }
        }
    });

    var totaisTurmas = dados.turmas.map(function (t) { return t.total; });
    criarGrafico('chartTurmas', {
        type: 'bar',
        data: {
            labels: dados.turmas.map(function (t) { return t.label; }),
            datasets: [{
                label: dados.rotulo,
                data: totaisTurmas,
                backgroundColor: dados.turmas.map(function (t) { return t.cor; }),
                borderRadius: 3,
                maxBarThickness: 22
            }]
        },
        plugins: [rotulosBarras(null)],
        options: {
            indexAxis: 'y',
            maintainAspectRatio: false,
            layout: { padding: { right: 50 } },
            scales: {
                x: Object.assign({ grid: { color: '#f1f3f5' } }, eixoInteiro),
                y: { grid: { display: false } }
            },
            plugins: {
                legend: legendaCoresTurmas(dados.turmas),
                tooltip: {
                    callbacks: {
                        label: function (ctx) {
                            return ' ' + ctx.parsed.x;
                        }
                    }
                }
            },
            onClick: cliqueLink(urlsTurmas),
            onHover: cursorLink(urlsTurmas)
        }
    });

    criarGrafico('chartDias', {
        type: 'bar',
        data: {
            labels: dados.dias,
            datasets: dados.turmas.map(function (t) {
                return { label: t.label, data: t.dias, backgroundColor: t.cor, borderRadius: 2 };
            })
        },
        options: {
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: { x: { grid: { display: false } }, y: eixoInteiro },
            plugins: {
                legend: legendaTurmas,
                tooltip: {
                    itemSort: function (a, b) { return b.parsed.y - a.parsed.y; }
                }
            }
        }
    });

    var disciplinas = dados.disciplinas || [];
    var modalFreq = document.getElementById('modalFrequenciaDisciplina');
    var requisicaoFreq = 0;

    function periodos(n) {
        return n.toLocaleString('pt-BR') + (n === 1 ? ' período' : ' períodos');
    }

    function escaparHtml(texto) {
        var div = document.createElement('div');
        div.textContent = texto == null ? '' : String(texto);
        return div.innerHTML;
    }

    function linhaAlunoFrequencia(aluno, posicao, maximo, cor) {
        var critico = aluno.percentual > <?php echo FrequenciaDisciplina::LIMITE_FALTAS; ?>;
        var corBarra = critico ? '#dc3545' : cor;
        return '<tr class="freq-aluno" data-aluno-id="' + aluno.id + '" style="cursor: pointer;" title="Ver ficha ou frequência do aluno">'
            + '<td class="text-muted ps-3" style="width: 2.5rem;">' + posicao + '</td>'
            + '<td>' + escaparHtml(aluno.nome) + '</td>'
            + '<td class="text-end text-nowrap small text-muted">' + aluno.faltas + ' de ' + periodos(aluno.aulas) + '</td>'
            + '<td class="pe-3" style="width: 190px;"><div class="d-flex align-items-center gap-2 justify-content-end">'
            + '<div class="progress flex-grow-1" style="height: 6px; max-width: 100px;">'
            + '<div class="progress-bar" style="width: ' + Math.round((aluno.percentual / maximo) * 100) + '%; background-color: ' + corBarra + ';"></div>'
            + '</div><strong class="text-end' + (critico ? ' text-danger' : '') + '" style="min-width: 3.5rem;">'
            + formatarDecimal(aluno.percentual) + '</strong></div></td></tr>';
    }

    function abrirFrequenciaDisciplina(d) {
        if (!modalFreq || typeof bootstrap === 'undefined') return;
        var conteudo = document.getElementById('freqDisciplinaConteudo');
        var requisicao = ++requisicaoFreq;

        document.getElementById('freqDisciplinaTitulo').textContent = d.titulo;
        document.getElementById('freqDisciplinaCor').style.backgroundColor = d.cor;
        document.getElementById('freqDisciplinaResumo').textContent = 'Turma: ' + formatarDecimal(d.percentual)
            + ' de faltas (' + d.faltas.toLocaleString('pt-BR') + ' em ' + periodos(d.aulas) + ', '
            + d.alunos + ' alunos). Do pior para o melhor.';
        conteudo.innerHTML = '<p class="text-muted text-center my-4">Carregando...</p>';
        bootstrap.Modal.getOrCreateInstance(modalFreq).show();

        fetch('api/get_frequencia_disciplina.php?turma_id=' + encodeURIComponent(d.turma_id)
            + '&cod_disciplina=' + encodeURIComponent(d.cod))
            .then(function (res) { return res.json(); })
            .then(function (alunos) {
                if (requisicao !== requisicaoFreq) return;
                if (alunos.error || !alunos.length) {
                    conteudo.innerHTML = '<p class="text-muted text-center my-4">'
                        + escaparHtml(alunos.error || 'Nenhum aluno encontrado.') + '</p>';
                    return;
                }
                var maximo = Math.max.apply(null, alunos.map(function (a) { return a.percentual; })) || 1;
                conteudo.innerHTML = '<table class="table table-hover table-sm mb-0 align-middle">'
                    + '<thead><tr><th class="ps-3">#</th><th>Aluno</th><th class="text-end">Faltas</th>'
                    + '<th class="text-end pe-3">% de faltas</th></tr></thead><tbody>'
                    + alunos.map(function (a, i) { return linhaAlunoFrequencia(a, i + 1, maximo, d.cor); }).join('')
                    + '</tbody></table>';
                conteudo.querySelectorAll('.freq-aluno').forEach(function (tr, i) {
                    tr.addEventListener('click', function (e) {
                        abrirMenuAluno(e, { id: alunos[i].id, nome: alunos[i].nome }, modalFreq);
                    });
                });
            })
            .catch(function () {
                if (requisicao !== requisicaoFreq) return;
                conteudo.innerHTML = '<p class="text-danger text-center my-4">Erro ao carregar os alunos.</p>';
            });
    }

    criarGrafico('chartDisciplinas', {
        type: 'bar',
        data: {
            labels: disciplinas.map(function (d) { return d.label; }),
            datasets: [{
                label: '% de faltas',
                data: disciplinas.map(function (d) { return d.percentual; }),
                backgroundColor: disciplinas.map(function (d) { return d.cor; }),
                borderRadius: 3,
                maxBarThickness: 20
            }]
        },
        plugins: [rotulosBarras(null, formatarDecimal)],
        options: {
            indexAxis: 'y',
            maintainAspectRatio: false,
            layout: { padding: { right: 60 } },
            scales: {
                x: {
                    beginAtZero: true,
                    grid: { color: '#f1f3f5' },
                    ticks: { callback: function (v) { return v + '%'; } }
                },
                y: { grid: { display: false } }
            },
            plugins: {
                legend: legendaCoresTurmas(disciplinas.map(function (d) { return { label: d.turma, cor: d.cor }; })),
                tooltip: {
                    callbacks: {
                        label: function (ctx) {
                            var d = disciplinas[ctx.dataIndex];
                            return ' ' + formatarDecimal(d.percentual) + ' — ' + d.faltas.toLocaleString('pt-BR')
                                + ' faltas em ' + periodos(d.aulas) + ' · ' + d.alunos + ' alunos';
                        }
                    }
                }
            },
            onClick: function (evt, elementos) {
                if (elementos.length) abrirFrequenciaDisciplina(disciplinas[elementos[0].index]);
            },
            onHover: function (evt, elementos) {
                evt.native.target.style.cursor = elementos.length ? 'pointer' : 'default';
            }
        }
    });

    var somaDistribuicao = somar(dados.distribuicao.map(function (d) { return d.total; }));
    var algumSelecionado = dados.distribuicao.some(function (d) { return d.selecionado; });
    function percentual(valor) {
        return formatarPercentual(valor, somaDistribuicao);
    }

    var urlsDistribuicao = dados.distribuicao.map(function (d) { return d.url; });
    criarGrafico('chartTipos', {
        type: 'bar',
        data: {
            labels: dados.distribuicao.map(function (d) { return d.label; }),
            datasets: [{
                label: 'Eventos',
                data: dados.distribuicao.map(function (d) { return d.total; }),
                backgroundColor: dados.distribuicao.map(function (d) {
                    if (d.selecionado) return '#f28e2b';
                    return algumSelecionado ? transparente('#4e79a7', 0.45) : '#4e79a7';
                }),
                borderRadius: 3,
                maxBarThickness: 22
            }]
        },
        plugins: [rotulosBarras(somaDistribuicao)],
        options: {
            indexAxis: 'y',
            maintainAspectRatio: false,
            layout: { padding: { right: 110 } },
            scales: {
                x: Object.assign({ grid: { color: '#f1f3f5' } }, eixoInteiro),
                y: { grid: { display: false } }
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: function (ctx) {
                            return ' ' + ctx.parsed.x + ' evento(s) — ' + percentual(ctx.parsed.x);
                        }
                    }
                }
            },
            onClick: cliqueLink(urlsDistribuicao),
            onHover: cursorLink(urlsDistribuicao)
        }
    });
})();
</script>

<?php require_once 'includes/footer.php'; ?>
