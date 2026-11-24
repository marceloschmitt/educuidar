<?php
require_once 'config/init.php';

$database = new Database();
$db = $database->getConnection();
$user = new User($db);
$evento = new Evento($db);
$aluno = new Aluno($db);
$turma = new Turma($db);
$configuracao = new Configuracao($db);

// Apenas usuários logados podem acessar
if (!$user->isLoggedIn()) {
    header('Location: index.php');
    exit;
}

$user_type_id = $user->getUserTypeId();
if (empty($user_type_id)) {
    $stmt = $db->prepare("SELECT user_type_id FROM user_user_types WHERE user_id = :user_id LIMIT 1");
    $stmt->bindParam(':user_id', $_SESSION['user_id']);
    $stmt->execute();
    $row = $stmt->fetch();
    $user_type_id = $row['user_type_id'] ?? null;
}
$prontuario_titulo = $_SESSION['user_type_nome'] ?? 'Usuário';
$page_title = 'Prontuário - ' . $prontuario_titulo;

$aluno_id = $_GET['aluno_id'] ?? '';

if (empty($aluno_id)) {
    header('Location: alunos.php');
    exit;
}

$aluno_data = $aluno->getById($aluno_id);
if (!$aluno_data || !usuarioPodeAcessarAluno($user, $db, $aluno_id)) {
    header('Location: alunos.php');
    exit;
}

$filtro_curso = $_GET['filtro_curso'] ?? '';
$filtro_turma = $_GET['filtro_turma'] ?? '';
$filtro_nome = $_GET['filtro_nome'] ?? '';
$voltar_params = [];
if ((string)$filtro_curso !== '') $voltar_params[] = 'filtro_curso=' . urlencode($filtro_curso);
if ((string)$filtro_turma !== '') $voltar_params[] = 'filtro_turma=' . urlencode($filtro_turma);
if ((string)$filtro_nome !== '') $voltar_params[] = 'filtro_nome=' . urlencode($filtro_nome);
$voltar_alunos_url = 'alunos.php';
if (!empty($voltar_params)) $voltar_alunos_url .= '?' . implode('&', $voltar_params);
$voltar_registrar_url = 'registrar_evento.php?aluno_id=' . urlencode($aluno_id);
if (!empty($voltar_params)) $voltar_registrar_url .= '&' . implode('&', $voltar_params);

$registro_prontuario = new ProntuarioRegistro($db);
$pode_registrar = ($user->isAdmin() || $user->isNivel0() || $user->isNivel1() || $user->isNivel2())
    && $registro_prontuario->tipoUsuarioTemProntuario($user_type_id);

$redirProntuario = static function ($aluno_id, $ano, $voltar_params) {
    $url = 'prontuario.php?aluno_id=' . urlencode($aluno_id)
        . '&filtro_ano=' . urlencode($ano !== null && $ano !== '' ? $ano : ($_GET['filtro_ano'] ?? ''));
    if (!empty($voltar_params)) {
        $url .= '&' . implode('&', $voltar_params);
    }
    header('Location: ' . $url);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'novo_registro') {
    $data_registro = $_POST['data_registro'] ?? '';
    $hora_registro = $_POST['hora_registro'] ?? '';
    $descricao = trim($_POST['descricao'] ?? '');
    $data_valida = DateTime::createFromFormat('!Y-m-d', $data_registro);
    $hora_valida = $hora_registro === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora_registro);
    $ano_redirecionar = null;

    if (!$pode_registrar) {
        $_SESSION['error'] = 'Você não tem permissão para registrar neste prontuário.';
    } elseif (!$data_valida || $data_valida->format('Y-m-d') !== $data_registro || !$hora_valida || $descricao === '') {
        $_SESSION['error'] = 'Informe uma data válida e a descrição do registro.';
    } else {
        $registro_id = $registro_prontuario->criar($aluno_id, $user_type_id, $data_registro, $hora_registro, $descricao, $_SESSION['user_id']);
        if ($registro_id) {
            $erros_anexos = [];
            if (!empty($_FILES['anexos'])) {
                $registro_prontuario->salvarAnexos($registro_id, $_FILES['anexos'], $erros_anexos);
            }
            $_SESSION['success'] = 'Registro adicionado ao prontuário.';
            if (!empty($erros_anexos)) {
                $_SESSION['error'] = implode(' ', $erros_anexos);
            }
            $ano_redirecionar = $data_valida->format('Y');
        } else {
            $_SESSION['error'] = 'Erro ao salvar o registro. Tente novamente.';
        }
    }

    $redirProntuario($aluno_id, $ano_redirecionar ?? ($_GET['filtro_ano'] ?? ''), $voltar_params);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'editar_registro') {
    $registro_id = (int) ($_POST['registro_id'] ?? 0);
    $data_registro = $_POST['data_registro'] ?? '';
    $hora_registro = $_POST['hora_registro'] ?? '';
    $descricao = trim($_POST['descricao'] ?? '');
    $data_valida = DateTime::createFromFormat('!Y-m-d', $data_registro);
    $hora_valida = $hora_registro === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora_registro);
    $ano_redirecionar = null;

    if (!$pode_registrar) {
        $_SESSION['error'] = 'Você não tem permissão para corrigir este prontuário.';
    } elseif ($registro_id < 1 || !$data_valida || $data_valida->format('Y-m-d') !== $data_registro || !$hora_valida || $descricao === '') {
        $_SESSION['error'] = 'Informe uma data válida e a descrição do registro.';
    } elseif ($registro_prontuario->atualizar($registro_id, $aluno_id, $user_type_id, $data_registro, $hora_registro, $descricao)) {
        $erros_anexos = [];
        if (!empty($_FILES['anexos'])) {
            $registro_prontuario->salvarAnexos($registro_id, $_FILES['anexos'], $erros_anexos);
        }
        $_SESSION['success'] = 'Registro do prontuário corrigido.';
        if (!empty($erros_anexos)) {
            $_SESSION['error'] = implode(' ', $erros_anexos);
        }
        $ano_redirecionar = $data_valida->format('Y');
    } else {
        $_SESSION['error'] = 'Não foi possível corrigir o registro.';
    }

    $redirProntuario($aluno_id, $ano_redirecionar ?? ($_GET['filtro_ano'] ?? ''), $voltar_params);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'editar_prontuario_evento') {
    $evento_id = (int) ($_POST['evento_id'] ?? 0);
    $texto_prontuario = trim($_POST['prontuario'] ?? '');
    $ano_redirecionar = $_GET['filtro_ano'] ?? '';

    if (!$pode_registrar) {
        $_SESSION['error'] = 'Você não tem permissão para corrigir este prontuário.';
    } elseif ($evento_id < 1) {
        $_SESSION['error'] = 'Evento inválido.';
    } else {
        $stmt = $db->prepare(
            "SELECT e.id, e.data_evento, e.aluno_id, te.prontuario_user_type_id
             FROM eventos e
             INNER JOIN tipos_eventos te ON te.id = e.tipo_evento_id
             WHERE e.id = :id
             LIMIT 1"
        );
        $stmt->bindValue(':id', $evento_id, PDO::PARAM_INT);
        $stmt->execute();
        $ev_row = $stmt->fetch();
        $tipo_ok = $ev_row
            && (int) $ev_row['aluno_id'] === (int) $aluno_id
            && !empty($ev_row['prontuario_user_type_id'])
            && (string) $ev_row['prontuario_user_type_id'] === (string) $user_type_id;

        if (!$tipo_ok) {
            $_SESSION['error'] = 'Não foi possível corrigir a descrição deste atendimento.';
        } else {
            $upd = $db->prepare("UPDATE eventos SET prontuario = :prontuario WHERE id = :id AND aluno_id = :aluno_id");
            $upd->bindValue(':prontuario', $texto_prontuario);
            $upd->bindValue(':id', $evento_id, PDO::PARAM_INT);
            $upd->bindValue(':aluno_id', (int) $aluno_id, PDO::PARAM_INT);
            if ($upd->execute()) {
                $_SESSION['success'] = 'Descrição do prontuário corrigida.';
                $ano_redirecionar = date('Y', strtotime($ev_row['data_evento']));
            } else {
                $_SESSION['error'] = 'Erro ao salvar a correção.';
            }
        }
    }

    $redirProntuario($aluno_id, $ano_redirecionar, $voltar_params);
}

$mensagem_sucesso = $_SESSION['success'] ?? '';
$mensagem_erro = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

// Get ano corrente e filtro de ano
$ano_corrente = $configuracao->getAnoCorrente();
$filtro_ano = $_GET['filtro_ano'] ?? $ano_corrente;
if (!is_numeric($filtro_ano)) {
    $filtro_ano = $ano_corrente;
} else {
    $filtro_ano = (int)$filtro_ano;
}

// Anos disponíveis para o aluno
$turmas_aluno = $aluno->getTurmasAluno($aluno_id);
$anos_disponiveis = [];
foreach ($turmas_aluno as $ta) {
    if (!in_array($ta['ano_civil'], $anos_disponiveis, true)) {
        $anos_disponiveis[] = $ta['ano_civil'];
    }
}
rsort($anos_disponiveis);
if (empty($anos_disponiveis)) {
    $anos_disponiveis = [$filtro_ano];
} elseif (!in_array($filtro_ano, $anos_disponiveis, true)) {
    array_unshift($anos_disponiveis, $filtro_ano);
}

// Buscar todos os eventos do prontuário do tipo de usuário corrente
$query = "SELECT e.id, e.aluno_id, e.turma_id, e.tipo_evento_id, 
          e.data_evento, e.hora_evento, e.observacoes, e.prontuario, e.registrado_por, e.created_at,
          te.nome as tipo_evento_nome, te.cor as tipo_evento_cor,
          u.full_name as registrado_por_nome
          FROM eventos e
          LEFT JOIN tipos_eventos te ON e.tipo_evento_id = te.id
          LEFT JOIN user_types ut ON te.prontuario_user_type_id = ut.id
          LEFT JOIN turmas t ON e.turma_id = t.id
          LEFT JOIN users u ON e.registrado_por = u.id
          WHERE e.aluno_id = :aluno_id
            AND te.prontuario_user_type_id = :user_type_id
            AND t.ano_civil = :filtro_ano
          ORDER BY e.data_evento ASC, e.hora_evento ASC";

$stmt = $db->prepare($query);
$stmt->bindParam(':aluno_id', $aluno_id);
$stmt->bindParam(':user_type_id', $user_type_id);
$stmt->bindParam(':filtro_ano', $filtro_ano);
$stmt->execute();
$eventos_prontuario = $stmt->fetchAll();
// No prontuário do próprio grupo, todos os membros veem e podem corrigir
// descrições/anexos (não se aplica a ocultação de detalhes entre colegas).
$anexos_por_evento = [];
if (!empty($eventos_prontuario)) {
    $evento_ids = array_column($eventos_prontuario, 'id');
    $placeholders = implode(',', array_fill(0, count($evento_ids), '?'));
    $stmt = $db->prepare("SELECT id, evento_id, nome_original, caminho 
                          FROM eventos_anexos 
                          WHERE evento_id IN ($placeholders)
                          ORDER BY id ASC");
    $stmt->execute($evento_ids);
    $rows = $stmt->fetchAll();
    foreach ($rows as $row) {
        $anexos_por_evento[$row['evento_id']][] = $row;
    }
}

$registros_diretos = $registro_prontuario->getPorAluno($aluno_id, $user_type_id, $filtro_ano);
$anexos_por_registro = $registro_prontuario->getAnexosPorRegistros(array_column($registros_diretos, 'id'));

$itens_prontuario = [];
foreach ($eventos_prontuario as $ev) {
    $itens_prontuario[] = ['origem' => 'evento', 'data' => $ev['data_evento'], 'hora' => $ev['hora_evento'], 'criado' => $ev['created_at'], 'dados' => $ev];
}
foreach ($registros_diretos as $reg) {
    $itens_prontuario[] = ['origem' => 'registro', 'data' => $reg['data_registro'], 'hora' => $reg['hora_registro'], 'criado' => $reg['created_at'], 'dados' => $reg];
}
usort($itens_prontuario, function ($a, $b) {
    return [$a['data'], (string) $a['hora'], $a['criado']] <=> [$b['data'], (string) $b['hora'], $b['criado']];
});

$aluno_ficha = $aluno_data;
$aluno_ficha['todas_turmas'] = [];
foreach ($turmas_aluno as $ta) {
    $turma_completa = $turma->getById($ta['id']);
    if ($turma_completa) {
        $aluno_ficha['todas_turmas'][] = [
            'id' => $ta['id'],
            'curso_nome' => $turma_completa['curso_nome'] ?? '',
            'curso_id' => $turma_completa['curso_id'] ?? '',
            'ano_curso' => $ta['ano_curso'],
            'ano_civil' => $ta['ano_civil'],
            'is_ano_corrente' => ($ta['ano_civil'] == $ano_corrente)
        ];
    }
}
if (!empty($turmas_aluno)) {
    $turma_base = $turmas_aluno[0];
    $turma_base_completa = $turma->getById($turma_base['id']);
    if ($turma_base_completa) {
        $aluno_ficha['curso_nome'] = $turma_base_completa['curso_nome'] ?? '';
        $aluno_ficha['curso_id'] = $turma_base_completa['curso_id'] ?? '';
        $aluno_ficha['ano_curso'] = $turma_base['ano_curso'];
        $aluno_ficha['ano_civil'] = $turma_base['ano_civil'];
        $aluno_ficha['is_ano_corrente'] = ($turma_base['ano_civil'] == $ano_corrente);
    }
}
$aluno_ficha['total_eventos'] = $evento->countByAluno($aluno_id);
$aluno_ficha_json = htmlspecialchars(json_encode($aluno_ficha));


require_once 'includes/header.php';
?>

<?php if ($mensagem_sucesso): ?>
<div class="alert alert-success alert-dismissible fade show no-print" role="alert">
    <i class="bi bi-check-circle"></i> <?php echo htmlspecialchars($mensagem_sucesso); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if ($mensagem_erro): ?>
<div class="alert alert-danger alert-dismissible fade show no-print" role="alert">
    <i class="bi bi-exclamation-triangle"></i> <?php echo htmlspecialchars($mensagem_erro); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<div class="row">
    <div class="col-md-12">
        <div class="card mb-3 printable-area">
            <div class="card-header d-flex justify-content-between align-items-center no-print">
                <h5 class="mb-0">
                    <i class="bi bi-file-text"></i> Prontuário <?php echo htmlspecialchars($prontuario_titulo); ?> - 
                    <?php echo htmlspecialchars(!empty($aluno_data['nome_social']) ? $aluno_data['nome_social'] : ($aluno_data['nome'] ?? '')); ?>
                </h5>
                <div class="d-flex gap-2">
                    <?php if ($pode_registrar): ?>
                    <button type="button" class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#modalNovoRegistroProntuario">
                        <i class="bi bi-plus-circle"></i> Novo Registro
                    </button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-sm btn-secondary btn-view-ficha" data-aluno='<?php echo $aluno_ficha_json; ?>'>
                        <i class="bi bi-file-text"></i> Ver Ficha
                    </button>
                    <?php if (!$user->isNivel2()): ?>
                    <button type="button" class="btn btn-sm btn-primary" onclick="window.print()">
                        <i class="bi bi-printer"></i> Imprimir
                    </button>
                    <?php endif; ?>
                    <a href="<?php echo htmlspecialchars($voltar_registrar_url); ?>" class="btn btn-sm btn-secondary">
                        <i class="bi bi-arrow-left"></i> Voltar para Aluno
                    </a>
                </div>
            </div>
            <div class="card-header printable-header" style="display: none;">
                <div class="row">
                    <div class="col-md-2 text-center mb-2">
                        <?php if (!empty($aluno_data['foto'])): ?>
                            <img src="<?php echo htmlspecialchars($aluno_data['foto']); ?>" 
                                 alt="Foto de <?php echo htmlspecialchars($aluno_data['nome'] ?? ''); ?>" 
                                 class="img-thumbnail" 
                                 style="width: 100px; height: 100px; object-fit: cover;">
                        <?php else: ?>
                            <div class="bg-secondary text-white rounded d-flex align-items-center justify-content-center mx-auto" 
                                 style="width: 100px; height: 100px;">
                                <i class="bi bi-person" style="font-size: 2.5rem;"></i>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-10">
                        <h4 class="mb-2"><?php echo htmlspecialchars(!empty($aluno_data['nome_social']) ? $aluno_data['nome_social'] : ($aluno_data['nome'] ?? '')); ?></h4>
                        <?php if (!empty($aluno_data['email'])): ?>
                        <p class="mb-1"><strong>E-mail:</strong> <?php echo htmlspecialchars($aluno_data['email']); ?></p>
                        <?php endif; ?>
                        <?php if (!empty($aluno_data['telefone_celular'])): ?>
                        <p class="mb-1"><strong>Telefone:</strong> <?php echo htmlspecialchars($aluno_data['telefone_celular']); ?></p>
                        <?php endif; ?>
                        <?php if (!empty($aluno_data['numero_matricula'])): ?>
                        <p class="mb-1"><strong>Matrícula:</strong> <?php echo htmlspecialchars($aluno_data['numero_matricula']); ?></p>
                        <?php endif; ?>
                        <p class="mb-0"><strong>Data de impressão:</strong> <?php echo date('d/m/Y H:i'); ?></p>
                    </div>
                </div>
            </div>
            <div class="card-body">
                <form method="GET" action="" class="row g-3 mb-3 no-print">
                    <input type="hidden" name="aluno_id" value="<?php echo htmlspecialchars($aluno_id); ?>">
                    <div class="col-md-3">
                        <label for="filtro_ano" class="form-label">Filtrar por Ano</label>
                        <select class="form-select form-select-sm" id="filtro_ano" name="filtro_ano">
                            <?php foreach ($anos_disponiveis as $ano): ?>
                            <option value="<?php echo htmlspecialchars($ano); ?>" <?php echo ((string)$filtro_ano === (string)$ano) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($ano); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </form>
                <div class="row mb-4 no-print">
                    <div class="col-md-3 text-center mb-3">
                        <?php if (!empty($aluno_data['foto'])): ?>
                            <img src="<?php echo htmlspecialchars($aluno_data['foto']); ?>" 
                                 alt="Foto de <?php echo htmlspecialchars($aluno_data['nome'] ?? ''); ?>" 
                                 class="img-thumbnail" 
                                 style="width: 150px; height: 150px; object-fit: cover;">
                        <?php else: ?>
                            <div class="bg-secondary text-white rounded d-flex align-items-center justify-content-center mx-auto" 
                                 style="width: 150px; height: 150px;">
                                <i class="bi bi-person" style="font-size: 4rem;"></i>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-9">
                        <h4><?php echo htmlspecialchars(!empty($aluno_data['nome_social']) ? $aluno_data['nome_social'] : ($aluno_data['nome'] ?? '')); ?></h4>
                        <?php if (!empty($aluno_data['email'])): ?>
                        <p class="mb-1"><strong>E-mail:</strong> <?php echo htmlspecialchars($aluno_data['email']); ?></p>
                        <?php endif; ?>
                        <?php if (!empty($aluno_data['telefone_celular'])): ?>
                        <p class="mb-1"><strong>Telefone:</strong> <?php echo htmlspecialchars($aluno_data['telefone_celular']); ?></p>
                        <?php endif; ?>
                        <?php if (!empty($aluno_data['numero_matricula'])): ?>
                        <p class="mb-0"><strong>Matrícula:</strong> <?php echo htmlspecialchars($aluno_data['numero_matricula']); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
                
                <hr>
                
            <h5 class="mb-3"><i class="bi bi-journal-text"></i> Histórico de Atendimentos - <?php echo htmlspecialchars($prontuario_titulo); ?></h5>
                
                <?php if (empty($itens_prontuario)): ?>
                <div class="alert alert-info">
                    <i class="bi bi-info-circle"></i> Nenhum atendimento encontrado para este aluno no ano <?php echo htmlspecialchars($filtro_ano); ?>.
                </div>
                <?php else: ?>
                <div class="timeline">
                    <?php foreach ($itens_prontuario as $item): ?>
                    <?php $ev = $item['dados']; ?>
                    <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center printable-event-header">
                            <div>
                                <strong>
                                    <?php echo date('d/m/Y', strtotime($item['data'])); ?>
                                    <?php if (!empty($item['hora'])): ?>
                                        às <?php echo date('H:i', strtotime($item['hora'])); ?>
                                    <?php endif; ?>
                                </strong>
                                <?php if ($item['origem'] === 'registro'): ?>
                                    <span class="badge bg-secondary ms-2">Registro no prontuário</span>
                                <?php elseif (!empty($ev['tipo_evento_nome'])): ?>
                                    <span class="badge bg-<?php echo htmlspecialchars($ev['tipo_evento_cor']); ?> ms-2">
                                        <?php echo htmlspecialchars($ev['tipo_evento_nome']); ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <small class="text-muted">
                                    Registrado por: <?php echo htmlspecialchars($ev['registrado_por_nome'] ?? '-'); ?>
                                </small>
                                <?php if ($pode_registrar && $item['origem'] === 'registro'): ?>
                                <?php
                                $payload_registro = htmlspecialchars(json_encode([
                                    'id' => (int) $ev['id'],
                                    'data' => $ev['data_registro'] ?? $item['data'],
                                    'hora' => !empty($ev['hora_registro']) ? substr((string) $ev['hora_registro'], 0, 5) : '',
                                    'descricao' => $ev['descricao'] ?? '',
                                ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                ?>
                                <button type="button"
                                        class="btn btn-sm btn-outline-primary no-print btn-editar-registro-prontuario"
                                        title="Corrigir registro"
                                        data-bs-toggle="modal"
                                        data-bs-target="#modalEditarRegistroProntuario"
                                        data-payload="<?php echo $payload_registro; ?>">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <?php elseif ($pode_registrar && $item['origem'] === 'evento'): ?>
                                <?php
                                $payload_evento = htmlspecialchars(json_encode([
                                    'id' => (int) $ev['id'],
                                    'prontuario' => $ev['prontuario'] ?? '',
                                ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                ?>
                                <button type="button"
                                        class="btn btn-sm btn-outline-primary no-print btn-editar-prontuario-evento"
                                        title="Corrigir descrição do prontuário"
                                        data-bs-toggle="modal"
                                        data-bs-target="#modalEditarProntuarioEvento"
                                        data-payload="<?php echo $payload_evento; ?>">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="card-body">
                            <?php if ($item['origem'] === 'registro'): ?>
                            <div class="p-3 bg-light rounded">
                                <?php echo nl2br(htmlspecialchars($ev['descricao'])); ?>
                            </div>
                            <?php if (!empty($anexos_por_registro[$ev['id']])): ?>
                            <div class="mt-3">
                                <strong>Anexos:</strong>
                                <ul class="list-unstyled mb-0">
                                    <?php foreach ($anexos_por_registro[$ev['id']] as $anexo): ?>
                                    <li>
                                        <a href="prontuario_anexo.php?id=<?php echo (int) $anexo['id']; ?>" target="_blank" rel="noopener">
                                            <?php echo htmlspecialchars($anexo['nome_original']); ?>
                                        </a>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                            <?php endif; ?>
                            <?php else: ?>
                            <?php if (!empty($ev['observacoes'])): ?>
                            <div class="mb-3">
                                <strong>Observações Gerais:</strong>
                                <div class="text-muted mt-1">
                                    <?php echo nl2br(htmlspecialchars($ev['observacoes'])); ?>
                                </div>
                            </div>
                            <?php endif; ?>
                            <?php if (!empty($ev['prontuario'])): ?>
                            <div class="mb-2">
                                <strong>Descrição do Prontuário:</strong>
                            </div>
                            <div class="p-3 bg-light rounded">
                                <?php echo nl2br(htmlspecialchars($ev['prontuario'])); ?>
                            </div>
                            <?php elseif ($pode_registrar): ?>
                            <div class="text-muted small">Sem descrição de prontuário.</div>
                            <?php endif; ?>
                            <?php if (!empty($anexos_por_evento[$ev['id']])): ?>
                            <div class="mt-3">
                                <strong>Anexos:</strong>
                                <ul class="list-unstyled mb-0">
                                    <?php foreach ($anexos_por_evento[$ev['id']] as $anexo): ?>
                                    <li>
                                        <a href="<?php echo htmlspecialchars($anexo['caminho']); ?>" target="_blank" rel="noopener">
                                            <?php echo htmlspecialchars($anexo['nome_original']); ?>
                                        </a>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                            <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if ($pode_registrar): ?>
<div class="modal fade" id="modalNovoRegistroProntuario" tabindex="-1" aria-labelledby="modalNovoRegistroProntuarioLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form method="POST" action="" enctype="multipart/form-data" class="modal-content">
            <input type="hidden" name="action" value="novo_registro">
            <div class="modal-header">
                <h5 class="modal-title" id="modalNovoRegistroProntuarioLabel">
                    <i class="bi bi-journal-plus"></i> Novo registro no prontuário <?php echo htmlspecialchars($prontuario_titulo); ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted">
                    O registro fica apenas neste prontuário: não cria evento e não aparece na lista de eventos,
                    no dashboard, nos alertas nem para os responsáveis.
                </p>
                <div class="row g-3 mb-3">
                    <div class="col-sm-6">
                        <label for="registro_data" class="form-label">Data *</label>
                        <input type="date" class="form-control" id="registro_data" name="data_registro" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                    <div class="col-sm-6">
                        <label for="registro_hora" class="form-label">Hora</label>
                        <input type="time" class="form-control" id="registro_hora" name="hora_registro" value="<?php echo date('H:i'); ?>">
                    </div>
                </div>
                <div class="mb-3">
                    <label for="registro_descricao" class="form-label">Descrição *</label>
                    <textarea class="form-control" id="registro_descricao" name="descricao" rows="8" required></textarea>
                </div>
                <div>
                    <label for="registro_anexos" class="form-label">Anexos</label>
                    <input type="file" class="form-control" id="registro_anexos" name="anexos[]" multiple
                           accept=".pdf,.jpg,.jpeg,.png,.gif,.doc,.docx,.xls,.xlsx,.txt">
                    <div class="form-text">PDF, imagens, Word, Excel ou texto, até 10 MB cada.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-success"><i class="bi bi-check-lg"></i> Salvar registro</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="modalEditarRegistroProntuario" tabindex="-1" aria-labelledby="modalEditarRegistroProntuarioLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form method="POST" action="" enctype="multipart/form-data" class="modal-content">
            <input type="hidden" name="action" value="editar_registro">
            <input type="hidden" name="registro_id" id="editar_registro_id" value="">
            <div class="modal-header">
                <h5 class="modal-title" id="modalEditarRegistroProntuarioLabel">
                    <i class="bi bi-pencil"></i> Corrigir registro do prontuário
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3 mb-3">
                    <div class="col-sm-6">
                        <label for="editar_registro_data" class="form-label">Data *</label>
                        <input type="date" class="form-control" id="editar_registro_data" name="data_registro" required>
                    </div>
                    <div class="col-sm-6">
                        <label for="editar_registro_hora" class="form-label">Hora</label>
                        <input type="time" class="form-control" id="editar_registro_hora" name="hora_registro">
                    </div>
                </div>
                <div class="mb-3">
                    <label for="editar_registro_descricao" class="form-label">Descrição *</label>
                    <textarea class="form-control" id="editar_registro_descricao" name="descricao" rows="8" required></textarea>
                </div>
                <div>
                    <label for="editar_registro_anexos" class="form-label">Anexar arquivos (opcional)</label>
                    <input type="file" class="form-control" id="editar_registro_anexos" name="anexos[]" multiple
                           accept=".pdf,.jpg,.jpeg,.png,.gif,.doc,.docx,.xls,.xlsx,.txt">
                    <div class="form-text">Os anexos atuais permanecem; estes serão adicionados.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Salvar correção</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="modalEditarProntuarioEvento" tabindex="-1" aria-labelledby="modalEditarProntuarioEventoLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form method="POST" action="" class="modal-content">
            <input type="hidden" name="action" value="editar_prontuario_evento">
            <input type="hidden" name="evento_id" id="editar_evento_id" value="">
            <div class="modal-header">
                <h5 class="modal-title" id="modalEditarProntuarioEventoLabel">
                    <i class="bi bi-pencil"></i> Corrigir descrição do prontuário
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-3">
                    Altera apenas a descrição do prontuário deste atendimento. Data, tipo e observações gerais
                    continuam no evento.
                </p>
                <div class="mb-0">
                    <label for="editar_evento_prontuario" class="form-label">Descrição do prontuário</label>
                    <textarea class="form-control" id="editar_evento_prontuario" name="prontuario" rows="8"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Salvar correção</button>
            </div>
        </form>
    </div>
</div>
<script>
function lerPayload(btn) {
    try {
        return JSON.parse(btn.getAttribute('data-payload') || '{}');
    } catch (e) {
        return {};
    }
}
document.querySelectorAll('.btn-editar-registro-prontuario').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var d = lerPayload(btn);
        document.getElementById('editar_registro_id').value = d.id || '';
        document.getElementById('editar_registro_data').value = d.data || '';
        document.getElementById('editar_registro_hora').value = d.hora || '';
        document.getElementById('editar_registro_descricao').value = d.descricao || '';
    });
});
document.querySelectorAll('.btn-editar-prontuario-evento').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var d = lerPayload(btn);
        document.getElementById('editar_evento_id').value = d.id || '';
        document.getElementById('editar_evento_prontuario').value = d.prontuario || '';
    });
});
</script>
<?php endif; ?>

<!-- Modal para Ver Ficha do Aluno -->
<div class="modal fade" id="modalFichaAluno" tabindex="-1" aria-labelledby="modalFichaAlunoLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modalFichaAlunoLabel">
                    <i class="bi bi-file-text"></i> Ficha do Aluno
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row">
                    <div class="col-md-3 text-center mb-3">
                        <div id="ficha_foto" class="mb-3"></div>
                    </div>
                    <div class="col-md-9">
                        <h4 id="ficha_nome" class="mb-3"></h4>
                        <p id="ficha_nome_social" class="text-muted mb-3"></p>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <h6 class="mb-3"><i class="bi bi-person-badge"></i> Dados de Identificação</h6>
                                <table class="table table-sm table-borderless">
                                    <tr>
                                        <th width="40%">E-mail:</th>
                                        <td id="ficha_email">-</td>
                                    </tr>
                                    <tr>
                                        <th>Telefone Celular:</th>
                                        <td id="ficha_telefone_celular">-</td>
                                    </tr>
                                    <tr>
                                        <th>Data de Nascimento:</th>
                                        <td id="ficha_data_nascimento">-</td>
                                    </tr>
                                    <tr>
                                        <th>Número de Matrícula:</th>
                                        <td id="ficha_numero_matricula">-</td>
                                    </tr>
                                    <tr>
                                        <th>CPF:</th>
                                        <td id="ficha_cpf">-</td>
                                    </tr>
                                    <tr>
                                        <th>Endereço:</th>
                                        <td id="ficha_endereco">-</td>
                                    </tr>
                                </table>
                            </div>
                            <div class="col-md-6">
                                <h6 class="mb-3"><i class="bi bi-book"></i> Informações Acadêmicas</h6>
                                <table class="table table-sm table-borderless">
                                    <tr>
                                        <th width="40%">Curso:</th>
                                        <td id="ficha_curso">-</td>
                                    </tr>
                                    <tr>
                                        <th>Turmas:</th>
                                        <td id="ficha_turmas">-</td>
                                    </tr>
                                    <tr>
                                        <th>Total de Eventos:</th>
                                        <td id="ficha_total_eventos">-</td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
                
                <hr>
                
                <div class="row">
                    <div class="col-md-6">
                        <h6 class="mb-3"><i class="bi bi-people"></i> Pessoa de Referência</h6>
                        <table class="table table-sm table-borderless">
                            <tr>
                                <th width="40%">Nome:</th>
                                <td id="ficha_pessoa_referencia">-</td>
                            </tr>
                            <tr>
                                <th>Telefone:</th>
                                <td id="ficha_telefone_pessoa_referencia">-</td>
                            </tr>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <h6 class="mb-3"><i class="bi bi-diagram-3"></i> Rede de Atendimento</h6>
                        <div id="ficha_rede_atendimento" class="text-muted ficha-text">-</div>
                    </div>
                </div>
                
                <hr>
                
                <div class="row">
                    <div class="col-md-12">
                        <h6 class="mb-3"><i class="bi bi-info-circle"></i> Informações Adicionais</h6>
                        <div class="row mb-3">
                            <div class="col-md-4">
                                <strong>Auxílio Estudantil:</strong> <span id="ficha_auxilio_estudantil">-</span>
                            </div>
                            <div class="col-md-4">
                                <strong>Indígena:</strong> <span id="ficha_indigena">-</span>
                            </div>
                            <div class="col-md-4">
                                <strong>PEI:</strong> <span id="ficha_pei">-</span>
                            </div>
                        </div>
                        <div class="mb-3">
                            <strong>Necessidades Educacionais Especiais (NEE):</strong>
                            <div id="ficha_nee" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Profissionais de Referência na Assistência Estudantil:</strong>
                            <div id="ficha_profissionais_referencia" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Outras Observações:</strong>
                            <div id="ficha_outras_observacoes" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                    </div>
                </div>

                <hr>
                <div class="row">
                    <div class="col-md-12">
                        <h6 class="mb-3"><i class="bi bi-people"></i> Dados da Assistência Estudantil</h6>
                        <h6 class="mt-2 mb-3">Geral</h6>
                        <div class="mb-3">
                            <strong>Identidade de gênero:</strong>
                            <div id="ficha_identidade_genero" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Grupo familiar:</strong>
                            <div id="ficha_grupo_familiar" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Guarda legal do estudante:</strong>
                            <div id="ficha_guarda_legal" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Escolaridade dos pais ou responsáveis:</strong>
                            <div id="ficha_escolaridade_pais_responsaveis" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Necessidade de mudança:</strong>
                            <div id="ficha_necessidade_mudanca" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Razão para escolha do IFRS, Campus e Curso:</strong>
                            <div id="ficha_razao_escolha_ifrs" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Expectativa do estudante e da família:</strong>
                            <div id="ficha_expectativa_estudante_familia" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Conhecimento sobre curso técnico:</strong>
                            <div id="ficha_conhecimento_curso_tecnico" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <hr>
                        <h6 class="mt-2 mb-3">Percurso Formativo</h6>
                        <div class="mb-3">
                            <strong>Estabelecimento onde cursou o Ensino Fundamental:</strong>
                            <div id="ficha_estabelecimento_ensino_fundamental" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Monitoria, atendimento especializado ou reprovação no Ensino Fundamental:</strong>
                            <div id="ficha_monitoria_atendimento_reprovacao_fundamental" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Deficiência ou necessidade específica:</strong>
                            <div id="ficha_deficiencia_necessidade_especifica" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Necessidade de adequação física ou de metodologia para aprendizagem:</strong>
                            <div id="ficha_necessidade_adequacao_aprendizagem" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Situações envolvendo medidas disciplinares:</strong>
                            <div id="ficha_medidas_disciplinares" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Bullying, sofrido ou praticado:</strong>
                            <div id="ficha_bullying" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Maiores dificuldades:</strong>
                            <div id="ficha_maiores_dificuldades" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Acesso à internet em casa (qual equipamento):</strong>
                            <div id="ficha_acesso_internet_casa" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Local de estudo:</strong>
                            <div id="ficha_local_estudo" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Rotina de estudo em casa:</strong>
                            <div id="ficha_rotina_estudo_casa" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Hábito de leitura:</strong>
                            <div id="ficha_habito_leitura" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Atividades extra-curriculares:</strong>
                            <div id="ficha_atividades_extracurriculares" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <hr>
                        <h6 class="mt-2 mb-3">Saúde e outras redes de atenção</h6>
                        <div class="mb-3">
                            <strong>Rede de atendimento da família:</strong>
                            <div id="ficha_rede_atendimento_familia" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Acompanhamento/tratamento especializado:</strong>
                            <div id="ficha_acompanhamento_tratamento_especializado" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Alergias:</strong>
                            <div id="ficha_alergias" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Medicação de uso contínuo:</strong>
                            <div id="ficha_medicacao_uso_continuo" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Situação marcante na vida:</strong>
                            <div id="ficha_situacao_marcante_vida" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <hr>
                        <h6 class="mt-2 mb-3">Auxílio e direitos estudantis</h6>
                        <div class="mb-3">
                            <strong>Meio de transporte:</strong>
                            <div id="ficha_meio_transporte" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                        <div class="mb-3">
                            <strong>Auxílios:</strong>
                            <div id="ficha_auxilios_direitos_estudantis" class="text-muted mt-1 ficha-text">-</div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <?php if ($user->isNivel0()): ?>
                <a href="alunos.php?edit=<?php echo htmlspecialchars($aluno_id); ?>&return_to=<?php echo urlencode('prontuario.php?aluno_id=' . $aluno_id . (empty($voltar_params) ? '' : '&' . implode('&', $voltar_params))); ?><?php echo empty($voltar_params) ? '' : '&' . implode('&', $voltar_params); ?>" class="btn btn-primary">
                    <i class="bi bi-pencil"></i> Editar Aluno
                </a>
                <?php endif; ?>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>

<?php
require_once 'includes/footer.php';
?>
