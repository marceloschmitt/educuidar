<?php
require_once __DIR__ . '/config/init.php';

$database = new Database();
$db = $database->getConnection();
$user = new User($db);

if (!$user->isLoggedIn()) {
    header('Location: login.php');
    exit;
}
$user->ensureUserTypeSession();
if (!($user->isAdmin() || $user->isNivel0() || $user->isNivel1() || $user->isNivel2())) {
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'atualizar_notas') {
    $_SESSION['boletim_atualizacao'] = boletimAtualizarNotas();
    header('Location: boletim.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''));
    exit;
}
$atualizacao = $_SESSION['boletim_atualizacao'] ?? null;
unset($_SESSION['boletim_atualizacao']);

$ano = (int) (new Configuracao($db))->getAnoCorrente();
$escopo_turmas = escopoTurmaIdsDoUsuario($user, $db);
$turmas = (new Turma($db))->getTurmasPorAnoCorrente($ano, $escopo_turmas);

$cursos = [];
foreach ($turmas as $t) {
    $cursos[(int) $t['curso_id']] = $t['curso_nome'];
}
asort($cursos);

$filtro_curso = (int) ($_GET['curso_id'] ?? 0);
$filtro_turma = (int) ($_GET['turma_id'] ?? 0);
$agrupar = ($_GET['agrupar'] ?? 'turma') === 'curso' ? 'curso' : 'turma';

$alunos = (new Aluno($db))->getAlunosTurmasAnoCorrente(
    $ano,
    $filtro_turma ?: null,
    $filtro_curso ?: null,
    $escopo_turmas
);

$aluno_ids = array_column($alunos, 'id');
$frequencias = (new FrequenciaDisciplina($db))->getPorAlunos($aluno_ids, $ano);
$notas = (new NotaDisciplina($db))->getPorAlunos($aluno_ids, $ano);

$grupos = [];
$nao_consolidados = [];
$atualizado_em = null;
$notas_atualizadas_em = null;
foreach ($alunos as $a) {
    $chave = $agrupar === 'curso' ? 'c' . $a['curso_id'] : 't' . $a['turma_id'];
    if (!isset($grupos[$chave])) {
        $grupos[$chave] = [
            'titulo' => $agrupar === 'curso' ? $a['curso_nome'] : $a['curso_nome'] . ' - ' . (int) $a['ano_curso'] . 'º ano',
            'alunos' => [],
        ];
    }

    $freq_aluno = $frequencias[(int) $a['id']] ?? [];
    $notas_aluno = $notas[(int) $a['id']] ?? [];
    $disciplinas = [];
    foreach (array_unique(array_merge(array_keys($freq_aluno), array_keys($notas_aluno))) as $codigo) {
        $f = $freq_aluno[$codigo] ?? null;
        $n = $notas_aluno[$codigo] ?? null;
        if ($f && ($atualizado_em === null || $f['atualizado_em'] > $atualizado_em)) {
            $atualizado_em = $f['atualizado_em'];
        }
        if ($n && ($notas_atualizadas_em === null || $n['atualizado_em'] > $notas_atualizadas_em)) {
            $notas_atualizadas_em = $n['atualizado_em'];
        }
        $disciplinas[] = [
            'nome' => FrequenciaDisciplina::nomeLegivel($f['disciplina_nome'] ?? $n['disciplina_nome']),
            'frequencia' => $f,
            'notas' => $n ? NotaDisciplina::resumo($n) : null,
        ];
    }
    usort($disciplinas, function ($x, $y) {
        return strcmp(boletimChaveOrdem($x['nome']), boletimChaveOrdem($y['nome']));
    });
    foreach ($disciplinas as $d) {
        if (!$d['notas'] || !$d['notas']['trimestres_completos']) {
            continue;
        }
        $chave_diario = $a['turma_id'] . '|' . $d['nome'];
        if (!isset($nao_consolidados[$chave_diario])) {
            $nao_consolidados[$chave_diario] = [
                'disciplina' => $d['nome'],
                'turma' => $a['curso_nome'] . ' - ' . (int) $a['ano_curso'] . 'º ano',
                'abertos' => 0,
                'total' => 0,
            ];
        }
        $nao_consolidados[$chave_diario]['total']++;
        if ($d['notas']['nao_consolidada']) {
            $nao_consolidados[$chave_diario]['abertos']++;
        }
    }

    $nome = trim((string) ($a['nome_social'] ?? '')) !== '' ? $a['nome_social'] : $a['nome'];
    $geral = FrequenciaDisciplina::resumoGeral(array_values($freq_aluno));
    $grupos[$chave]['alunos'][] = [
        'nome' => $nome,
        'matricula' => $a['numero_matricula'] ?? '',
        'turma' => $agrupar === 'curso' ? (int) $a['ano_curso'] . 'º ano' : null,
        'geral' => $geral,
        'disciplinas' => $disciplinas,
    ] + NotaDisciplina::situacaoAluno(array_column($disciplinas, 'notas'), $geral);
}
foreach ($grupos as &$grupo) {
    usort($grupo['alunos'], function ($x, $y) {
        return strcmp(boletimChaveOrdem($x['nome']), boletimChaveOrdem($y['nome']));
    });
}
unset($grupo);

$nao_consolidados = array_filter($nao_consolidados, function ($diario) {
    return $diario['abertos'] > 0;
});
usort($nao_consolidados, function ($x, $y) {
    return strcmp(boletimChaveOrdem($x['turma'] . ' ' . $x['disciplina']), boletimChaveOrdem($y['turma'] . ' ' . $y['disciplina']));
});

$media = NotaDisciplina::MEDIA_APROVACAO;
$media_exame = NotaDisciplina::MEDIA_APROVACAO_EXAME;
$limite_faltas = FrequenciaDisciplina::LIMITE_FALTAS;

/**
 * Roda python/notas_disciplinas.py (uma consulta ao SIGAA para todos os alunos).
 * @return array{ok: bool, mensagem: string, detalhe: string}
 */
function boletimAtualizarNotas() {
    if (!function_exists('proc_open')) {
        return ['ok' => false, 'mensagem' => 'O PHP deste servidor não permite executar scripts (proc_open desabilitado).', 'detalhe' => ''];
    }
    $python = 'python3';
    // No macOS, /usr/bin/python3 é o atalho do Xcode, sem as bibliotecas da coleta.
    $candidatos = PHP_OS_FAMILY === 'Darwin'
        ? ['/opt/homebrew/bin/python3', '/usr/local/bin/python3', '/usr/bin/python3']
        : ['/usr/bin/python3', '/usr/local/bin/python3'];
    foreach ($candidatos as $caminho) {
        if (is_executable($caminho)) {
            $python = $caminho;
            break;
        }
    }
    $dir_python = realpath(__DIR__ . '/python');
    set_time_limit(300);
    $processo = proc_open(
        [$python, $dir_python . '/notas_disciplinas.py'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $dir_python,
        array_merge(getenv() ?: [], ['PYTHONIOENCODING' => 'utf-8'])
    );
    if (!is_resource($processo)) {
        return ['ok' => false, 'mensagem' => 'Não foi possível iniciar notas_disciplinas.py.', 'detalhe' => ''];
    }
    $saida = trim((string) stream_get_contents($pipes[1]));
    $erros = trim((string) stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($processo) === 0) {
        return ['ok' => true, 'mensagem' => 'Notas atualizadas com o SIGAA.', 'detalhe' => $saida];
    }
    $linhas = preg_split('/\R/', $erros !== '' ? $erros : $saida);
    return ['ok' => false, 'mensagem' => 'Não foi possível atualizar as notas; o boletim continua com os dados anteriores.', 'detalhe' => (string) end($linhas)];
}

/** Minúsculas e sem acento, para "Ágata" ficar entre "Adriana" e "Bruno". */
function boletimChaveOrdem($texto) {
    $texto = mb_strtolower(trim((string) $texto), 'UTF-8');
    if (class_exists('Normalizer')) {
        $texto = preg_replace('/\p{Mn}/u', '', Normalizer::normalize($texto, Normalizer::FORM_D));
    }
    return $texto;
}

function boletimNota($valor, $classe = '', $title = '', $peso = 'fw-semibold') {
    if ($valor === null) {
        return '<span class="text-muted">—</span>';
    }
    return '<span class="' . trim($peso . ' ' . $classe) . '"'
        . ($title !== '' ? ' title="' . htmlspecialchars($title) . '"' : '') . '>'
        . NotaDisciplina::formatar($valor) . '</span>';
}

/** Verde se passou, vermelho se não; sem cor enquanto não dá para saber. */
function boletimClasseResultado($aprovado) {
    return $aprovado === null ? '' : ($aprovado ? 'text-success' : 'text-danger');
}

function boletimClasseSituacao($situacao) {
    $classes = ['Aprovado' => 'text-success', 'Reprovado' => 'text-danger', 'Retido' => 'text-warning-emphasis', 'Exame' => 'text-danger'];
    return $classes[$situacao] ?? '';
}

/**
 * Nota que vale no trimestre; "R" quando a recuperação foi maior. Abaixo da média fica em âmbar:
 * sozinha não reprova, mas puxa a média dos trimestres para baixo.
 */
function boletimTrimestre(array $t, $media) {
    $vale = $t['nota'] === null ? $t['recuperacao'] : ($t['recuperacao'] === null ? $t['nota'] : max($t['nota'], $t['recuperacao']));
    $classe = $vale !== null && $vale < $media ? 'text-warning-emphasis' : '';
    if ($t['recuperacao'] === null) {
        return boletimNota($vale, $classe);
    }
    $title = 'Nota ' . ($t['nota'] === null ? '—' : NotaDisciplina::formatar($t['nota']))
        . ' · recuperação ' . NotaDisciplina::formatar($t['recuperacao']);
    return boletimNota($vale, $classe, $title) . ($vale === $t['recuperacao'] && $vale !== $t['nota'] ? '<sup class="text-muted">R</sup>' : '');
}

/** Nota do exame e, entre parênteses, quanto precisava (ou ainda precisa) tirar para passar. */
function boletimExame(array $n) {
    $html = boletimNota($n['exame']);
    if ($n['exame_necessario'] === null) {
        return $html;
    }
    $title = ($n['resultado'] === 'exame' ? 'Precisa tirar ' : 'Precisava tirar ')
        . NotaDisciplina::formatar($n['exame_necessario']) . ' no exame para passar';
    return $html . ' <span class="small text-muted" title="' . htmlspecialchars($title) . '">('
        . NotaDisciplina::formatar($n['exame_necessario']) . ')</span>';
}

function boletimMediaTrimestres(array $n, $media) {
    if ($n['media_trimestres'] === null) {
        return '<span class="text-muted">—</span>';
    }
    if (!$n['trimestres_completos']) {
        $lancados = count(array_filter($n['trimestres'], function ($t) {
            return $t['nota'] !== null || $t['recuperacao'] !== null;
        }));
        return boletimNota($n['media_trimestres'], 'text-muted', 'Parcial: ' . $lancados . ' de 3 trimestres');
    }
    $passou = $n['media_trimestres'] >= $media;
    return boletimNota(
        $n['media_trimestres'],
        $passou ? 'text-success' : 'text-danger',
        $passou ? 'Aprovado sem exame' : 'Abaixo de ' . $media . ': exame final'
    );
}

$page_title = 'Boletim';
require __DIR__ . '/includes/header.php';
?>

<div class="card mb-3 no-print">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h5 class="mb-0"><i class="bi bi-journal-text"></i> Boletim <?php echo $ano; ?></h5>
        <div class="d-flex gap-2">
            <form method="POST" id="boletimAtualizar">
                <input type="hidden" name="action" value="atualizar_notas">
                <button type="submit" class="btn btn-outline-primary btn-sm"
                        title="Busca agora no SIGAA as notas, os exames e a situação dos diários. A frequência é atualizada pela coleta automática.">
                    <i class="bi bi-arrow-repeat"></i> Atualizar notas
                </button>
            </form>
            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()">
                <i class="bi bi-printer"></i> Imprimir
            </button>
        </div>
    </div>
    <div class="card-body">
        <?php if ($atualizacao): ?>
        <div class="alert <?php echo $atualizacao['ok'] ? 'alert-success' : 'alert-danger'; ?> alert-dismissible fade show small" role="alert">
            <i class="bi <?php echo $atualizacao['ok'] ? 'bi-check-circle' : 'bi-exclamation-triangle'; ?>"></i>
            <?php echo htmlspecialchars($atualizacao['mensagem']); ?>
            <?php if ($atualizacao['detalhe'] !== ''): ?>
            <div class="text-muted mt-1"><?php echo htmlspecialchars($atualizacao['detalhe']); ?></div>
            <?php endif; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
        </div>
        <?php endif; ?>
        <form method="GET" class="row g-2 align-items-end" id="boletimFiltros">
            <div class="col-md-4">
                <label for="curso_id" class="form-label small mb-1">Curso</label>
                <select class="form-select form-select-sm" id="curso_id" name="curso_id">
                    <option value="">Todos</option>
                    <?php foreach ($cursos as $id => $nome): ?>
                    <option value="<?php echo $id; ?>" <?php echo $filtro_curso === $id ? 'selected' : ''; ?>><?php echo htmlspecialchars($nome); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label for="turma_id" class="form-label small mb-1">Turma</label>
                <select class="form-select form-select-sm" id="turma_id" name="turma_id">
                    <option value="">Todas</option>
                    <?php foreach ($turmas as $t): ?>
                    <option value="<?php echo (int) $t['id']; ?>" data-curso="<?php echo (int) $t['curso_id']; ?>"
                        <?php echo $filtro_turma === (int) $t['id'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($t['curso_nome'] . ' - ' . (int) $t['ano_curso'] . 'º ano'); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="agrupar" class="form-label small mb-1">Separar por</label>
                <select class="form-select form-select-sm" id="agrupar" name="agrupar">
                    <option value="turma" <?php echo $agrupar === 'turma' ? 'selected' : ''; ?>>Turma</option>
                    <option value="curso" <?php echo $agrupar === 'curso' ? 'selected' : ''; ?>>Curso</option>
                </select>
            </div>
            <?php if ($filtro_curso || $filtro_turma || $agrupar !== 'turma'): ?>
            <div class="col-md-2">
                <a href="boletim.php" class="btn btn-outline-secondary btn-sm w-100">Limpar</a>
            </div>
            <?php endif; ?>
        </form>
        <div class="mt-3">
            <input type="search" class="form-control form-control-sm" id="boletimBusca" placeholder="Buscar aluno pelo nome">
        </div>
        <p class="small text-muted mb-0 mt-2">
            Notas e frequência segundo o SIGAA<?php
            $datas = array_filter([
                $notas_atualizadas_em ? 'notas em ' . date('d/m/Y \à\s H:i', strtotime($notas_atualizadas_em)) : '',
                $atualizado_em ? 'frequência em ' . date('d/m/Y', strtotime($atualizado_em)) : '',
            ]);
            echo $datas ? ' (atualizadas: ' . implode('; ', $datas) . ')' : ''; ?>.
            Em cada trimestre vale a maior nota entre a do trimestre e a da recuperação (<sup>R</sup> quando a recuperação
            foi maior; passe o mouse para ver as duas).
            Passa sem exame com média dos trimestres a partir de <?php echo $media; ?>; abaixo disso vai para o exame, e a média
            final passa a ser 60% da média dos trimestres e 40% do exame, aprovando a partir de <?php echo $media_exame; ?>
            (entre parênteses, ao lado do exame, a nota que o aluno precisava ou precisa tirar).
            Cores: <span class="text-warning-emphasis fw-semibold">trimestre abaixo de <?php echo $media; ?></span>,
            <span class="text-success fw-semibold">aprovado</span>, <span class="text-danger fw-semibold">reprovado ou exame</span>,
            frequência abaixo de <?php echo 100 - $limite_faltas; ?>% em vermelho. Média dos trimestres em cinza enquanto faltar trimestre.
            A situação de cada disciplina sai das notas; a falta conta só na frequência geral: abaixo de
            <?php echo 100 - $limite_faltas; ?>% ao fim do ano, o aluno é reprovado por falta (aparece ao lado do nome).
            <span class="boletim-repete-ano-legenda">Fundo vermelho</span>: reprovado por falta ou em mais de
            <?php echo NotaDisciplina::MAXIMO_REPROVACOES; ?> disciplinas, repete o ano inteiro; as disciplinas em que
            passou aparecem como "Retido".
        </p>
    </div>
</div>

<?php if ($nao_consolidados): ?>
<div class="alert alert-warning small no-print">
    <strong><i class="bi bi-exclamation-triangle"></i> Diários ainda não consolidados no SIGAA</strong>
    <span class="text-muted">(as três notas lançadas, mas alunos ainda com matrícula "Matriculado"; a situação final pode mudar
        e aparece com <span class="boletim-nao-consolidado-legenda">fundo amarelo</span>)</span>
    <ul class="mb-0 mt-1">
        <?php foreach ($nao_consolidados as $diario): ?>
        <li>
            <?php echo htmlspecialchars($diario['disciplina']); ?> · <?php echo htmlspecialchars($diario['turma']); ?>
            <span class="text-muted">—
                <?php echo $diario['abertos'] === $diario['total']
                    ? 'nenhum aluno consolidado'
                    : $diario['abertos'] . ' de ' . $diario['total'] . ' alunos em aberto (consolidação parcial)'; ?>
            </span>
        </li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<div class="printable-header d-none">
    <h4>Boletim <?php echo $ano; ?></h4>
    <p>Notas e frequência segundo o SIGAA<?php echo $atualizado_em ? ', atualizado em ' . date('d/m/Y', strtotime($atualizado_em)) : ''; ?>.</p>
</div>

<?php if (empty($grupos)): ?>
<div class="card"><div class="card-body">
    <p class="text-muted text-center my-4">Nenhum aluno ativo nas turmas de <?php echo $ano; ?> com os filtros escolhidos.</p>
</div></div>
<?php endif; ?>

<?php foreach ($grupos as $grupo): ?>
<section class="boletim-grupo mb-4">
    <?php $repetem = count(array_filter(array_column($grupo['alunos'], 'repete_ano'))); ?>
    <h5 class="boletim-grupo-titulo"><?php echo htmlspecialchars($grupo['titulo']); ?>
        <span class="small text-muted fw-normal">(<?php echo count($grupo['alunos']) === 1 ? '1 aluno' : count($grupo['alunos']) . ' alunos'; ?><?php
            echo $repetem ? ', <span class="text-danger">' . ($repetem === 1 ? '1 repete' : $repetem . ' repetem') . ' o ano</span>' : ''; ?>)</span></h5>

    <?php foreach ($grupo['alunos'] as $aluno): ?>
    <div class="card boletim-aluno mb-2<?php echo $aluno['repete_ano'] ? ' boletim-repete-ano' : ''; ?>" data-nome="<?php echo htmlspecialchars(mb_strtolower($aluno['nome'], 'UTF-8')); ?>">
        <div class="card-header py-2 d-flex justify-content-between align-items-baseline flex-wrap gap-2">
            <span>
                <strong><?php echo htmlspecialchars($aluno['nome']); ?></strong>
                <?php if ($aluno['turma']): ?>
                <span class="small text-muted">· <?php echo htmlspecialchars($aluno['turma']); ?></span>
                <?php endif; ?>
                <?php if ($aluno['matricula'] !== ''): ?>
                <span class="small text-muted">· matrícula <?php echo htmlspecialchars($aluno['matricula']); ?></span>
                <?php endif; ?>
                <?php if ($aluno['repete_ano']): ?>
                <span class="badge text-bg-danger ms-1">Repete o ano</span>
                <?php endif; ?>
                <?php if ($aluno['reprovado_falta']): ?>
                <span class="badge text-bg-danger ms-1">Reprovado por falta</span>
                <?php elseif ($aluno['frequencia_baixa']): ?>
                <span class="badge text-bg-warning ms-1" title="Abaixo de <?php echo 100 - $limite_faltas; ?>% reprova por falta ao fim do ano">Frequência abaixo de <?php echo 100 - $limite_faltas; ?>%</span>
                <?php endif; ?>
                <?php if ($aluno['reprovacoes']): ?>
                <span class="small text-danger ms-1">
                    reprovado em <?php echo $aluno['reprovacoes'] === 1 ? '1 disciplina' : $aluno['reprovacoes'] . ' disciplinas'; ?>
                </span>
                <?php endif; ?>
            </span>
            <?php if ($aluno['geral']): ?>
            <span class="small">Frequência geral
                <strong class="<?php echo $aluno['geral']['frequencia'] < 100 - $limite_faltas ? 'text-danger' : ''; ?>">
                    <?php echo number_format($aluno['geral']['frequencia'], 1, ',', ''); ?>%
                </strong>
                <span class="text-muted" title="<?php echo $aluno['geral']['faltas']; ?> faltas em <?php echo $aluno['geral']['aulas']; ?> períodos">(<?php echo $aluno['geral']['faltas']; ?>/<?php echo $aluno['geral']['aulas']; ?>)</span>
            </span>
            <?php endif; ?>
        </div>
        <?php if (empty($aluno['disciplinas'])): ?>
        <div class="card-body py-2 small text-muted">Sem notas ou frequência do SIGAA em <?php echo $ano; ?>.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm boletim-tabela mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Disciplina</th>
                        <th class="text-center">1º tri</th>
                        <th class="text-center">2º tri</th>
                        <th class="text-center">3º tri</th>
                        <th class="text-center">Média tri</th>
                        <th class="text-center">Exame</th>
                        <th class="text-center">Média final</th>
                        <th class="text-end">Frequência</th>
                        <th class="pe-3">Situação</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($aluno['disciplinas'] as $d): ?>
                    <?php
                    $n = $d['notas'];
                    $f = $d['frequencia'];
                    $situacao = $n ? NotaDisciplina::situacaoDisciplina($n, $aluno['repete_ano']) : '';
                    ?>
                    <tr>
                        <td class="ps-3"><?php echo htmlspecialchars($d['nome']); ?></td>
                        <?php for ($i = 0; $i < 3; $i++): ?>
                        <td class="text-center text-nowrap"><?php echo $n ? boletimTrimestre($n['trimestres'][$i], $media) : '<span class="text-muted">—</span>'; ?></td>
                        <?php endfor; ?>
                        <td class="text-center text-nowrap"><?php echo $n ? boletimMediaTrimestres($n, $media) : '<span class="text-muted">—</span>'; ?></td>
                        <td class="text-center text-nowrap"><?php echo $n ? boletimExame($n) : '<span class="text-muted">—</span>'; ?></td>
                        <td class="text-center">
                            <?php echo boletimNota($n['media_final'] ?? null, boletimClasseResultado($n['aprovado'] ?? null), '', 'fw-bold'); ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <?php if ($f):
                            $frequencia = $f['percentual_frequencia'] !== null ? (float) $f['percentual_frequencia'] : 100 - (float) $f['percentual'];
                            ?>
                            <span class="<?php echo $frequencia < 100 - $limite_faltas ? 'text-danger fw-semibold' : ''; ?>">
                                <?php echo number_format($frequencia, 1, ',', ''); ?>%
                            </span>
                            <span class="small text-muted" title="<?php echo (int) $f['faltas']; ?> faltas em <?php echo (int) $f['aulas']; ?> períodos">
                                (<?php echo (int) $f['faltas']; ?>/<?php echo (int) $f['aulas']; ?>)
                            </span>
                            <?php else: ?>
                            <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <?php
                        $explicacoes = [
                            'Retido' => 'Passou nesta disciplina, mas repete o ano' . ($aluno['reprovado_falta'] ? ' por falta.' : ' pelas reprovações nas outras.'),
                            'Exame' => 'Aguardando o exame final.',
                        ];
                        $nao_consolidada = $n && $n['nao_consolidada'];
                        $explicacao = trim(($explicacoes[$situacao] ?? '')
                            . ($nao_consolidada ? ' Diário ainda não consolidado no SIGAA: a situação final pode mudar.' : ''));
                        ?>
                        <td class="pe-3 small <?php echo boletimClasseSituacao($situacao); ?><?php echo $nao_consolidada ? ' boletim-nao-consolidado' : ''; ?>">
                            <?php if ($situacao === ''): ?>
                            <span class="text-muted">—</span>
                            <?php elseif ($explicacao !== ''): ?>
                            <span title="<?php echo htmlspecialchars($explicacao); ?>"><?php echo $situacao; ?></span>
                            <?php else: ?>
                            <?php echo $situacao; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</section>
<?php endforeach; ?>

<script>
(function () {
    var curso = document.getElementById('curso_id');
    var turma = document.getElementById('turma_id');
    function filtrarTurmas() {
        Array.prototype.forEach.call(turma.options, function (opcao) {
            if (!opcao.value) return;
            var visivel = !curso.value || opcao.getAttribute('data-curso') === curso.value;
            opcao.hidden = !visivel;
            if (!visivel && opcao.selected) turma.value = '';
        });
    }
    filtrarTurmas();

    var form = document.getElementById('boletimFiltros');
    curso.addEventListener('change', function () {
        filtrarTurmas();
        form.submit();
    });
    turma.addEventListener('change', function () { form.submit(); });
    document.getElementById('agrupar').addEventListener('change', function () { form.submit(); });

    document.addEventListener('DOMContentLoaded', function () {
        if (typeof bootstrap === 'undefined' || !bootstrap.Tooltip) return;
        document.querySelectorAll('.boletim-grupo [title]').forEach(function (el) {
            el.classList.add('boletim-dica');
            bootstrap.Tooltip.getOrCreateInstance(el, { container: 'body', delay: { show: 80, hide: 50 } });
        });
        bootstrap.Tooltip.getOrCreateInstance(document.querySelector('#boletimAtualizar button'), { container: 'body' });
    });

    document.getElementById('boletimAtualizar').addEventListener('submit', function (e) {
        var botao = e.target.querySelector('button');
        var dica = window.bootstrap && bootstrap.Tooltip.getInstance(botao);
        if (dica) dica.hide();
        botao.disabled = true;
        botao.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Atualizando…';
    });

    var busca = document.getElementById('boletimBusca');
    busca.addEventListener('input', function () {
        var termo = busca.value.trim().toLowerCase();
        document.querySelectorAll('.boletim-grupo').forEach(function (grupo) {
            var algum = false;
            grupo.querySelectorAll('.boletim-aluno').forEach(function (card) {
                var mostra = !termo || card.getAttribute('data-nome').indexOf(termo) !== -1;
                card.classList.toggle('d-none', !mostra);
                algum = algum || mostra;
            });
            grupo.classList.toggle('d-none', !algum);
        });
    });
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
