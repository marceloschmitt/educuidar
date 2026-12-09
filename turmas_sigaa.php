<?php
/**
 * Descobre turmas SIGAA (curso + série) em resposta_alunos.json,
 * vincula a turmas EduCuidar e importa/compara alunos.
 */
require_once __DIR__ . '/config/init.php';

$database = new Database();
$db = $database->getConnection();
$user = new User($db);
$turmaModel = new Turma($db);
$cursoModel = new Curso($db);
$configuracao = new Configuracao($db);
$vinculoModel = new TurmaSigaaVinculo($db);
$jsonModel = new SigaaAlunosJson();
$alunoModel = new Aluno($db);

if (!$user->isLoggedIn() || !$user->isAdmin()) {
    header('Location: index.php');
    exit;
}

$success = '';
$error = '';
$diff = null;
$diff_chave = '';
$ano_corrente = (int) $configuracao->getAnoCorrente();

function turmas_sigaa_diff_campos(array $sigaa, array $local) {
    $diffs = [];
    $nome_s = trim((string) ($sigaa['nome'] ?? ''));
    $nome_l = trim((string) ($local['nome'] ?? ''));
    if ($nome_s !== '' && mb_strtolower($nome_s) !== mb_strtolower($nome_l)) {
        $diffs[] = ['campo' => 'nome', 'atual' => $nome_l, 'novo' => $nome_s];
    }
    $email_s = mb_strtolower(trim((string) ($sigaa['email'] ?? '')));
    $email_l = mb_strtolower(trim((string) ($local['email'] ?? '')));
    if ($email_s !== '' && $email_s !== $email_l) {
        $diffs[] = ['campo' => 'email', 'atual' => $local['email'] ?? '', 'novo' => $sigaa['email'] ?? ''];
    }
    $mat_s = trim((string) ($sigaa['matricula'] ?? ''));
    $mat_l = trim((string) ($local['numero_matricula'] ?? ''));
    if ($mat_s !== '' && $mat_s !== $mat_l) {
        $diffs[] = ['campo' => 'matricula', 'atual' => $mat_l, 'novo' => $mat_s];
    }
    $nasc_s = substr((string) ($sigaa['data_nascimento'] ?? ''), 0, 10);
    $nasc_l = substr((string) ($local['data_nascimento'] ?? ''), 0, 10);
    if ($nasc_s !== '' && $nasc_s !== $nasc_l) {
        $diffs[] = ['campo' => 'nascimento', 'atual' => $nasc_l, 'novo' => $nasc_s];
    }
    return $diffs;
}

function turmas_sigaa_montar_diff(SigaaAlunosJson $json, Turma $turmaModel, Aluno $alunoModel, $cod, $serie, $turma_id) {
    $sigaa_alunos = $json->alunosDaTurma($cod, $serie);
    $locais = $turmaModel->getAlunos($turma_id);
    $por_cpf_local = [];
    foreach ($locais as $a) {
        $cpf = normalizeCpf($a['cpf'] ?? '');
        if (strlen($cpf) === 11) {
            $por_cpf_local[$cpf] = $a;
        }
    }
    $por_cpf_sigaa = [];
    foreach ($sigaa_alunos as $a) {
        $por_cpf_sigaa[$a['cpf']] = $a;
    }

    $so_sigaa = [];
    $diferentes = [];
    $iguais = 0;
    foreach ($por_cpf_sigaa as $cpf => $s) {
        if (!isset($por_cpf_local[$cpf])) {
            // pode existir no BD sem estar na turma
            $existente = $alunoModel->findByCpf($cpf);
            $so_sigaa[] = [
                'sigaa' => $s,
                'aluno_id' => $existente ? (int) $existente['id'] : null,
                'ja_cadastrado' => (bool) $existente,
            ];
            continue;
        }
        $campos = turmas_sigaa_diff_campos($s, $por_cpf_local[$cpf]);
        if ($campos) {
            $diferentes[] = [
                'aluno_id' => (int) $por_cpf_local[$cpf]['id'],
                'sigaa' => $s,
                'local' => $por_cpf_local[$cpf],
                'campos' => $campos,
            ];
        } else {
            $iguais++;
        }
    }

    $so_educuidar = [];
    foreach ($por_cpf_local as $cpf => $l) {
        if (!isset($por_cpf_sigaa[$cpf])) {
            $so_educuidar[] = $l;
        }
    }
    // Locais sem CPF não batem com SIGAA
    foreach ($locais as $l) {
        if (strlen(normalizeCpf($l['cpf'] ?? '')) !== 11) {
            $so_educuidar[] = $l;
        }
    }

    return [
        'so_sigaa' => $so_sigaa,
        'so_educuidar' => $so_educuidar,
        'diferentes' => $diferentes,
        'iguais' => $iguais,
        'total_sigaa' => count($por_cpf_sigaa),
        'total_local' => count($locais),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'vincular') {
            $turma_id = (int) ($_POST['turma_id'] ?? 0);
            $cod = trim((string) ($_POST['cod_curso'] ?? ''));
            $serie = (int) ($_POST['serie'] ?? 0);
            $nome_curso = trim((string) ($_POST['nome_curso'] ?? ''));
            $id_curso = (int) ($_POST['id_curso'] ?? 0);
            if ($turma_id < 1 || $cod === '' || $serie < 1) {
                $error = 'Selecione a turma EduCuidar e a turma SIGAA.';
            } elseif ($vinculoModel->vincular($turma_id, [
                'cod_curso' => $cod,
                'serie' => $serie,
                'nome_curso' => $nome_curso,
                'id_curso' => $id_curso,
                'turma_entrada' => '',
            ])) {
                $success = 'Vínculo salvo: turma EduCuidar ↔ ' . $nome_curso . ' — ' . $serie . 'º ano.';
            } else {
                $error = 'Não foi possível salvar o vínculo.';
            }
        } elseif ($action === 'desvincular') {
            $turma_id = (int) ($_POST['turma_id'] ?? 0);
            if ($turma_id > 0 && $vinculoModel->desvincular($turma_id)) {
                $success = 'Vínculo removido.';
            } else {
                $error = 'Não foi possível remover o vínculo.';
            }
        } elseif ($action === 'comparar' || $action === 'importar') {
            $cod = trim((string) ($_POST['cod_curso'] ?? ''));
            $serie = (int) ($_POST['serie'] ?? 0);
            $vinculo = $vinculoModel->porSigaa($cod, $serie, '');
            if (!$vinculo) {
                $error = 'Vincule esta turma SIGAA a uma turma EduCuidar antes.';
            } else {
                $turma_id = (int) $vinculo['turma_id'];
                $diff = turmas_sigaa_montar_diff($jsonModel, $turmaModel, $alunoModel, $cod, $serie, $turma_id);
                $diff_chave = TurmaSigaaVinculo::chaveSigaa($cod, $serie, '');
                $diff['turma_id'] = $turma_id;
                $diff['cod_curso'] = $cod;
                $diff['serie'] = $serie;
                $diff['nome_curso'] = $vinculo['nome_curso'] ?? $cod;

                if ($action === 'importar') {
                    $criar = !empty($_POST['criar_novos']);
                    $vincular_existentes = !empty($_POST['vincular_existentes']);
                    $atualizar = !empty($_POST['atualizar_diferentes']);
                    $criados = 0;
                    $vinculados = 0;
                    $atualizados = 0;

                    if ($criar || $vincular_existentes) {
                        foreach ($diff['so_sigaa'] as $row) {
                            $s = $row['sigaa'];
                            $aluno_id = $row['aluno_id'];
                            if (!$aluno_id && $criar) {
                                if ($alunoModel->createBasicoSigaa($s)) {
                                    $aluno_id = (int) $alunoModel->id;
                                    $criados++;
                                }
                            }
                            if ($aluno_id && ($vincular_existentes || $criar)) {
                                if ($alunoModel->adicionarTurmaAluno($aluno_id, $turma_id)) {
                                    $vinculados++;
                                }
                            }
                        }
                    }
                    if ($atualizar) {
                        foreach ($diff['diferentes'] as $row) {
                            $alt = $alunoModel->atualizarBasicoSigaa($row['aluno_id'], $row['sigaa']);
                            if ($alt) {
                                $atualizados++;
                            }
                        }
                    }
                    $diff = turmas_sigaa_montar_diff($jsonModel, $turmaModel, $alunoModel, $cod, $serie, $turma_id);
                    $diff['turma_id'] = $turma_id;
                    $diff['cod_curso'] = $cod;
                    $diff['serie'] = $serie;
                    $diff['nome_curso'] = $vinculo['nome_curso'] ?? $cod;
                    $success = "Importação: {$criados} criado(s), {$vinculados} vínculo(s) na turma, {$atualizados} atualizado(s).";
                }
            }
        }
    } catch (Throwable $e) {
        $error = 'Erro: ' . $e->getMessage();
    }
}

$turmas_sigaa = $jsonModel->listarTurmas(true);
$mapa_vinculos = $vinculoModel->mapaPorChaveSigaa();
$turmas_edu = $turmaModel->getAll();
usort($turmas_edu, static function ($a, $b) use ($ano_corrente) {
    $ac = ((int) $a['ano_civil'] === $ano_corrente) ? 0 : 1;
    $bc = ((int) $b['ano_civil'] === $ano_corrente) ? 0 : 1;
    if ($ac !== $bc) {
        return $ac - $bc;
    }
    if ((int) $a['ano_civil'] !== (int) $b['ano_civil']) {
        return (int) $b['ano_civil'] - (int) $a['ano_civil'];
    }
    $c = strcasecmp($a['curso_nome'] ?? '', $b['curso_nome'] ?? '');
    if ($c !== 0) {
        return $c;
    }
    return (int) $a['ano_curso'] - (int) $b['ano_curso'];
});

$page_title = 'Turmas SIGAA';
require_once __DIR__ . '/includes/header.php';
?>

<?php if ($success): ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <i class="bi bi-check-circle"></i> <?php echo htmlspecialchars($success); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if ($error): ?>
<div class="alert alert-danger alert-dismissible fade show" role="alert">
    <i class="bi bi-exclamation-triangle"></i> <?php echo htmlspecialchars($error); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h1 class="h4 mb-1"><i class="bi bi-diagram-3"></i> Turmas SIGAA ↔ EduCuidar</h1>
        <p class="text-muted small mb-0">
            Fonte: <code>python/resposta_alunos.json</code>
            <?php if ($jsonModel->atualizadoEm()): ?>
                — atualizado em <?php echo htmlspecialchars($jsonModel->atualizadoEm()); ?>
            <?php endif; ?>
            (coleta periódica; sem consulta à API nesta tela).
        </p>
    </div>
    <a href="turmas.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-collection"></i> Turmas EduCuidar</a>
</div>

<?php if ($jsonModel->erro()): ?>
<div class="alert alert-warning"><?php echo htmlspecialchars($jsonModel->erro()); ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0"><i class="bi bi-list-ul"></i> Turmas no JSON (curso + série, integrados ativos)</h5>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Curso SIGAA</th>
                        <th>Série</th>
                        <th>Alunos no JSON</th>
                        <th>Turma EduCuidar</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($turmas_sigaa)): ?>
                    <tr><td colspan="5" class="text-muted p-3">Nenhuma turma integrada ativa encontrada no JSON.</td></tr>
                <?php endif; ?>
                <?php foreach ($turmas_sigaa as $ts): ?>
                    <?php
                    $chave = $ts['chave'];
                    $vinculo = $mapa_vinculos[$chave] ?? null;
                    ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?php echo htmlspecialchars($ts['nome_curso']); ?></div>
                            <div class="small text-muted"><?php echo htmlspecialchars($ts['cod_curso']); ?></div>
                        </td>
                        <td><?php echo (int) $ts['serie']; ?>º</td>
                        <td><?php echo (int) $ts['alunos']; ?></td>
                        <td style="min-width: 280px;">
                            <?php if ($vinculo): ?>
                                <div class="small">
                                    <?php echo htmlspecialchars(($vinculo['turma_curso_nome'] ?? '') . ' — ' . (int) $vinculo['ano_curso'] . 'º/' . (int) $vinculo['ano_civil']); ?>
                                </div>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Remover vínculo?');">
                                    <input type="hidden" name="action" value="desvincular">
                                    <input type="hidden" name="turma_id" value="<?php echo (int) $vinculo['turma_id']; ?>">
                                    <button type="submit" class="btn btn-link btn-sm text-danger p-0">Desvincular</button>
                                </form>
                            <?php else: ?>
                                <form method="POST" class="d-flex gap-1 flex-wrap">
                                    <input type="hidden" name="action" value="vincular">
                                    <input type="hidden" name="cod_curso" value="<?php echo htmlspecialchars($ts['cod_curso']); ?>">
                                    <input type="hidden" name="serie" value="<?php echo (int) $ts['serie']; ?>">
                                    <input type="hidden" name="nome_curso" value="<?php echo htmlspecialchars($ts['nome_curso']); ?>">
                                    <input type="hidden" name="id_curso" value="<?php echo (int) ($ts['id_curso'] ?? 0); ?>">
                                    <select name="turma_id" class="form-select form-select-sm" required style="min-width: 200px;">
                                        <option value="">Vincular a…</option>
                                        <?php foreach ($turmas_edu as $te): ?>
                                            <option value="<?php echo (int) $te['id']; ?>">
                                                <?php echo htmlspecialchars(($te['curso_nome'] ?? '') . ' — ' . (int) $te['ano_curso'] . 'º/' . (int) $te['ano_civil']); ?>
                                                (<?php echo (int) ($te['total_alunos'] ?? 0); ?> al.)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-outline-primary btn-sm">Vincular</button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap">
                            <?php if ($vinculo): ?>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="action" value="comparar">
                                <input type="hidden" name="cod_curso" value="<?php echo htmlspecialchars($ts['cod_curso']); ?>">
                                <input type="hidden" name="serie" value="<?php echo (int) $ts['serie']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-secondary">
                                    <i class="bi bi-arrow-left-right"></i> Comparar
                                </button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if (is_array($diff)): ?>
<div class="card border-info mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h5 class="mb-0">
            <i class="bi bi-arrow-left-right"></i>
            Diff:
            <?php echo htmlspecialchars(($diff['nome_curso'] ?? '') . ' — ' . (int) $diff['serie'] . 'º'); ?>
        </h5>
        <span class="small text-muted">
            SIGAA <?php echo (int) $diff['total_sigaa']; ?> ·
            EduCuidar <?php echo (int) $diff['total_local']; ?> ·
            iguais <?php echo (int) $diff['iguais']; ?>
        </span>
    </div>
    <div class="card-body">
        <form method="POST" class="mb-3" onsubmit="return confirm('Aplicar as opções marcadas nesta turma?');">
            <input type="hidden" name="action" value="importar">
            <input type="hidden" name="cod_curso" value="<?php echo htmlspecialchars($diff['cod_curso']); ?>">
            <input type="hidden" name="serie" value="<?php echo (int) $diff['serie']; ?>">
            <div class="d-flex flex-wrap gap-3 align-items-center">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="criar_novos" value="1" id="criar_novos" checked>
                    <?php
                    $qtd_novos = 0;
                    foreach ($diff['so_sigaa'] as $row_so) {
                        if (empty($row_so['ja_cadastrado'])) {
                            $qtd_novos++;
                        }
                    }
                    ?>
                    <label class="form-check-label" for="criar_novos">Criar alunos novos (<?php echo (int) $qtd_novos; ?>)</label>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="vincular_existentes" value="1" id="vincular_existentes" checked>
                    <label class="form-check-label" for="vincular_existentes">Vincular à turma quem já existe no cadastro</label>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="atualizar_diferentes" value="1" id="atualizar_diferentes">
                    <label class="form-check-label" for="atualizar_diferentes">Atualizar dados diferentes (<?php echo count($diff['diferentes']); ?>)</label>
                </div>
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="bi bi-cloud-download"></i> Aplicar
                </button>
            </div>
        </form>

        <?php if (!empty($diff['so_sigaa'])): ?>
        <h6 class="mt-3">Só no SIGAA / fora da turma EduCuidar</h6>
        <div class="table-responsive mb-3" style="max-height: 280px; overflow: auto;">
            <table class="table table-sm mb-0">
                <thead><tr><th>Nome</th><th>CPF</th><th>Matrícula</th><th>Situação</th></tr></thead>
                <tbody>
                <?php foreach ($diff['so_sigaa'] as $row): $s = $row['sigaa']; ?>
                    <tr>
                        <td><?php echo htmlspecialchars($s['nome']); ?></td>
                        <td class="small"><?php echo htmlspecialchars(formatCpf($s['cpf'])); ?></td>
                        <td class="small"><?php echo htmlspecialchars($s['matricula']); ?></td>
                        <td class="small"><?php echo $row['ja_cadastrado'] ? 'Já cadastrado (fora da turma)' : 'Novo'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if (!empty($diff['diferentes'])): ?>
        <h6>Dados diferentes</h6>
        <div class="table-responsive mb-3" style="max-height: 280px; overflow: auto;">
            <table class="table table-sm mb-0">
                <thead><tr><th>Aluno</th><th>Campos</th></tr></thead>
                <tbody>
                <?php foreach ($diff['diferentes'] as $row): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($row['sigaa']['nome'] ?? ''); ?></td>
                        <td class="small">
                            <?php foreach ($row['campos'] as $c): ?>
                                <div>
                                    <span class="badge bg-secondary"><?php echo htmlspecialchars($c['campo']); ?></span>
                                    "<?php echo htmlspecialchars((string) $c['atual']); ?>"
                                    →
                                    "<?php echo htmlspecialchars((string) $c['novo']); ?>"
                                </div>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if (!empty($diff['so_educuidar'])): ?>
        <h6>Só no EduCuidar (não aparecem no JSON desta turma)</h6>
        <div class="table-responsive" style="max-height: 220px; overflow: auto;">
            <table class="table table-sm mb-0">
                <thead><tr><th>Nome</th><th>CPF</th><th>Matrícula</th></tr></thead>
                <tbody>
                <?php foreach ($diff['so_educuidar'] as $l): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($l['nome'] ?? ''); ?></td>
                        <td class="small"><?php echo htmlspecialchars(formatCpf($l['cpf'] ?? '') ?: '—'); ?></td>
                        <td class="small"><?php echo htmlspecialchars($l['numero_matricula'] ?? '—'); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="small text-muted mb-0 mt-2">Estes não são removidos automaticamente.</p>
        <?php endif; ?>

        <?php if (empty($diff['so_sigaa']) && empty($diff['diferentes']) && empty($diff['so_educuidar'])): ?>
            <p class="text-success mb-0"><i class="bi bi-check-circle"></i> Turma alinhada com o JSON.</p>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
