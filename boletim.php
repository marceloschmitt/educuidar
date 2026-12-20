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
$atualizado_em = null;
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
        $disciplinas[] = [
            'nome' => FrequenciaDisciplina::nomeLegivel($f['disciplina_nome'] ?? $n['disciplina_nome']),
            'frequencia' => $f,
            'notas' => $n ? NotaDisciplina::resumo($n) : null,
        ];
    }
    usort($disciplinas, function ($x, $y) {
        return strcmp(boletimChaveOrdem($x['nome']), boletimChaveOrdem($y['nome']));
    });

    $nome = trim((string) ($a['nome_social'] ?? '')) !== '' ? $a['nome_social'] : $a['nome'];
    $grupos[$chave]['alunos'][] = [
        'nome' => $nome,
        'matricula' => $a['numero_matricula'] ?? '',
        'turma' => $agrupar === 'curso' ? (int) $a['ano_curso'] . 'º ano' : null,
        'geral' => FrequenciaDisciplina::resumoGeral(array_values($freq_aluno)),
        'disciplinas' => $disciplinas,
    ];
}
foreach ($grupos as &$grupo) {
    usort($grupo['alunos'], function ($x, $y) {
        return strcmp(boletimChaveOrdem($x['nome']), boletimChaveOrdem($y['nome']));
    });
}
unset($grupo);

$media = NotaDisciplina::MEDIA_APROVACAO;
$limite_faltas = FrequenciaDisciplina::LIMITE_FALTAS;

/** Minúsculas e sem acento, para "Ágata" ficar entre "Adriana" e "Bruno". */
function boletimChaveOrdem($texto) {
    $texto = mb_strtolower(trim((string) $texto), 'UTF-8');
    if (class_exists('Normalizer')) {
        $texto = preg_replace('/\p{Mn}/u', '', Normalizer::normalize($texto, Normalizer::FORM_D));
    }
    return $texto;
}

function boletimNota($valor, $media, $title = '') {
    if ($valor === null) {
        return '<span class="text-muted">—</span>';
    }
    return '<span class="fw-semibold' . ($valor < $media ? ' text-danger' : '') . '"'
        . ($title !== '' ? ' title="' . htmlspecialchars($title) . '"' : '') . '>'
        . NotaDisciplina::formatar($valor) . '</span>';
}

/** Mostra a nota que vale no trimestre; "R" quando a recuperação foi maior. */
function boletimTrimestre(array $t, $media) {
    if ($t['recuperacao'] === null) {
        return boletimNota($t['nota'], $media);
    }
    $title = 'Nota ' . ($t['nota'] === null ? '—' : NotaDisciplina::formatar($t['nota']))
        . ' · recuperação ' . NotaDisciplina::formatar($t['recuperacao']);
    if ($t['nota'] === null || $t['recuperacao'] > $t['nota']) {
        return boletimNota($t['recuperacao'], $media, $title) . '<sup class="text-muted">R</sup>';
    }
    return boletimNota($t['nota'], $media, $title);
}

$page_title = 'Boletim';
require __DIR__ . '/includes/header.php';
?>

<div class="card mb-3 no-print">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h5 class="mb-0"><i class="bi bi-journal-text"></i> Boletim <?php echo $ano; ?></h5>
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()">
            <i class="bi bi-printer"></i> Imprimir
        </button>
    </div>
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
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
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm flex-fill">Filtrar</button>
                <?php if ($filtro_curso || $filtro_turma || $agrupar !== 'turma'): ?>
                <a href="boletim.php" class="btn btn-outline-secondary btn-sm">Limpar</a>
                <?php endif; ?>
            </div>
        </form>
        <div class="mt-3">
            <input type="search" class="form-control form-control-sm" id="boletimBusca" placeholder="Buscar aluno pelo nome">
        </div>
        <p class="small text-muted mb-0 mt-2">
            Notas e frequência segundo o SIGAA<?php echo $atualizado_em ? ' (atualizado em ' . date('d/m/Y', strtotime($atualizado_em)) . ')' : ''; ?>.
            Em cada trimestre vale a maior nota entre a do trimestre e a da recuperação (<sup>R</sup> quando a recuperação
            foi maior; passe o mouse para ver as duas). Com exame, a média final é 60% da média dos trimestres e 40% do exame.
            Em vermelho, notas abaixo de <?php echo $media; ?> e faltas acima de <?php echo $limite_faltas; ?>%.
        </p>
    </div>
</div>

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
    <h5 class="boletim-grupo-titulo"><?php echo htmlspecialchars($grupo['titulo']); ?>
        <span class="small text-muted fw-normal">(<?php echo count($grupo['alunos']) === 1 ? '1 aluno' : count($grupo['alunos']) . ' alunos'; ?>)</span></h5>

    <?php foreach ($grupo['alunos'] as $aluno): ?>
    <div class="card boletim-aluno mb-2" data-nome="<?php echo htmlspecialchars(mb_strtolower($aluno['nome'], 'UTF-8')); ?>">
        <div class="card-header py-2 d-flex justify-content-between align-items-baseline flex-wrap gap-2">
            <span>
                <strong><?php echo htmlspecialchars($aluno['nome']); ?></strong>
                <?php if ($aluno['turma']): ?>
                <span class="small text-muted">· <?php echo htmlspecialchars($aluno['turma']); ?></span>
                <?php endif; ?>
                <?php if ($aluno['matricula'] !== ''): ?>
                <span class="small text-muted">· matrícula <?php echo htmlspecialchars($aluno['matricula']); ?></span>
                <?php endif; ?>
            </span>
            <?php if ($aluno['geral']): ?>
            <span class="small">Frequência geral
                <strong class="<?php echo $aluno['geral']['frequencia'] < 100 - $limite_faltas ? 'text-danger' : ''; ?>">
                    <?php echo number_format($aluno['geral']['frequencia'], 1, ',', ''); ?>%
                </strong>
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
                        <th class="text-center">Exame</th>
                        <th class="text-center">Média final</th>
                        <th class="text-end">Faltas</th>
                        <th class="pe-3">Situação</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($aluno['disciplinas'] as $d): ?>
                    <?php
                    $n = $d['notas'];
                    $f = $d['frequencia'];
                    $reprovado = $n && preg_match('/REPROVADO/i', (string) $n['situacao']);
                    ?>
                    <tr>
                        <td class="ps-3"><?php echo htmlspecialchars($d['nome']); ?></td>
                        <?php for ($i = 0; $i < 3; $i++): ?>
                        <td class="text-center text-nowrap"><?php echo $n ? boletimTrimestre($n['trimestres'][$i], $media) : '<span class="text-muted">—</span>'; ?></td>
                        <?php endfor; ?>
                        <td class="text-center"><?php echo boletimNota($n['exame'] ?? null, $media); ?></td>
                        <td class="text-center">
                            <?php if ($n && $n['media_final'] !== null): ?>
                            <span class="fw-bold<?php echo $reprovado ? ' text-danger' : ''; ?>"><?php echo NotaDisciplina::formatar($n['media_final']); ?></span>
                            <?php else: ?>
                            <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <?php if ($f): ?>
                            <span class="<?php echo (float) $f['percentual'] > $limite_faltas ? 'text-danger fw-semibold' : ''; ?>">
                                <?php echo number_format((float) $f['percentual'], 1, ',', ''); ?>%
                            </span>
                            <span class="small text-muted">(<?php echo (int) $f['faltas']; ?>/<?php echo (int) $f['aulas']; ?>)</span>
                            <?php else: ?>
                            <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="pe-3 small<?php echo $reprovado ? ' text-danger' : ''; ?>">
                            <?php
                            $situacao = mb_strtolower((string) ($n['situacao'] ?? ''), 'UTF-8');
                            echo $situacao !== '' && $situacao !== 'matriculado'
                                ? htmlspecialchars(mb_strtoupper(mb_substr($situacao, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($situacao, 1, null, 'UTF-8'))
                                : '<span class="text-muted">—</span>';
                            ?>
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
    curso.addEventListener('change', filtrarTurmas);
    filtrarTurmas();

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
