<?php
require_once 'config/init.php';

$database = new Database();
$db = $database->getConnection();
$user = new User($db);
$autorizacao = new AutorizacaoResponsavel($db);
$configuracao = new Configuracao($db);
$tipo_evento = new TipoEvento($db);

if (!$user->isLoggedIn() || !($user->isAdmin() || $user->isNivel0() || $user->isNivel1() || $user->isNivel2())) {
    header('Location: index.php');
    exit;
}

$tipos = AutorizacaoResponsavel::tiposLabels();
$meios = AutorizacaoResponsavel::meiosLabels();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'salvar_vinculo_tipos' && $user->isAdmin()) {
        $entrada = $_POST['tipo_entrada'] ?? '';
        $saida = $_POST['tipo_saida'] ?? '';
        $configuracao->setAutorizacaoTipoEventoId('entrada_fora_horario', $entrada);
        $configuracao->setAutorizacaoTipoEventoId('saida_fora_horario', $saida);
        $_SESSION['success'] = 'Vínculo com tipos de evento atualizado.';
        header('Location: autorizacoes.php');
        exit;
    }

    if ($action === 'marcar_ocorrido') {
        $id = (int) ($_POST['id'] ?? 0);
        $auth_row = $id ? $autorizacao->getById($id) : null;
        if ($auth_row && !usuarioPodeAcessarAluno($user, $db, (int) ($auth_row['aluno_id'] ?? 0))) {
            $_SESSION['error'] = 'Você não tem permissão para esta autorização.';
            header('Location: autorizacoes.php' . (!empty($_POST['return_query']) ? '?' . ltrim($_POST['return_query'], '?') : ''));
            exit;
        }
        $result = $id ? $autorizacao->marcarOcorrido($id, $_SESSION['user_id']) : false;
        if ($result === true) {
            $_SESSION['success'] = 'Marcado como ocorrido e evento criado.';
        } elseif ($result === 'sem_tipo_evento') {
            $_SESSION['error'] = 'Configure o tipo de evento correspondente (admin) antes de marcar como ocorrido.';
        } else {
            $_SESSION['error'] = 'Não foi possível marcar (já resolvido ou inexistente).';
        }
        header('Location: autorizacoes.php' . (!empty($_POST['return_query']) ? '?' . ltrim($_POST['return_query'], '?') : ''));
        exit;
    }

    if ($action === 'marcar_nao_ocorrido') {
        $id = (int) ($_POST['id'] ?? 0);
        $auth_row = $id ? $autorizacao->getById($id) : null;
        if ($auth_row && !usuarioPodeAcessarAluno($user, $db, (int) ($auth_row['aluno_id'] ?? 0))) {
            $_SESSION['error'] = 'Você não tem permissão para esta autorização.';
            header('Location: autorizacoes.php' . (!empty($_POST['return_query']) ? '?' . ltrim($_POST['return_query'], '?') : ''));
            exit;
        }
        if ($id && $autorizacao->marcarNaoOcorrido($id, $_SESSION['user_id'])) {
            $_SESSION['success'] = 'Marcado como não ocorrido.';
        } else {
            $_SESSION['error'] = 'Não foi possível marcar (já resolvido ou inexistente).';
        }
        header('Location: autorizacoes.php' . (!empty($_POST['return_query']) ? '?' . ltrim($_POST['return_query'], '?') : ''));
        exit;
    }

    if ($action === 'excluir') {
        $id = (int) ($_POST['id'] ?? 0);
        if (!$user->isAdmin()) {
            $_SESSION['error'] = 'Apenas o administrador pode excluir uma autorização.';
        } elseif ($id && $autorizacao->excluirByAdmin($id)) {
            $_SESSION['success'] = 'Autorização excluída.';
        } else {
            $_SESSION['error'] = 'Não foi possível excluir.';
        }
        header('Location: autorizacoes.php' . (!empty($_POST['return_query']) ? '?' . ltrim($_POST['return_query'], '?') : ''));
        exit;
    }
}

$filtro_status = $_GET['status'] ?? '';
$filtro_tipo = $_GET['tipo'] ?? '';
$filtro_data = $_GET['data'] ?? '';
$filtro_nome = trim($_GET['nome'] ?? '');

$filtros = [];
if ($filtro_status !== '') {
    $filtros['status'] = $filtro_status;
}
if ($filtro_tipo !== '') {
    $filtros['tipo'] = $filtro_tipo;
}
if ($filtro_data !== '') {
    $filtros['data'] = $filtro_data;
}
if ($filtro_nome !== '') {
    $filtros['nome'] = $filtro_nome;
}

$lista = $autorizacao->listForStaff($filtros);
$escopo_turmas = escopoTurmaIdsDoUsuario($user, $db);
if (is_array($escopo_turmas)) {
    $lista = array_values(array_filter($lista, function ($item) use ($user, $db) {
        return usuarioPodeAcessarAluno($user, $db, (int) ($item['aluno_id'] ?? 0));
    }));
}
$status_labels = AutorizacaoResponsavel::statusLabels();
$tipos_eventos = $tipo_evento->getAll(false);
$tipo_entrada_cfg = $configuracao->getAutorizacaoTipoEventoId('entrada_fora_horario');
$tipo_saida_cfg = $configuracao->getAutorizacaoTipoEventoId('saida_fora_horario');

$success = $_SESSION['success'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$return_query = http_build_query(array_filter([
    'status' => $filtro_status,
    'tipo' => $filtro_tipo,
    'data' => $filtro_data,
    'nome' => $filtro_nome,
], function ($v) { return $v !== '' && $v !== null; }));

$page_title = 'Autorizações — Entrada e saída';
require_once 'includes/header.php';
?>

<style>
    tr.autorizacao-rede-ifrs > td {
        background-color: #ffc9c9 !important;
    }
    tr.autorizacao-rede-ifrs:hover > td {
        background-color: #ffb3b3 !important;
    }
</style>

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

<?php if ($user->isAdmin()): ?>
<div class="card mb-3">
    <div class="card-header">
        <h5 class="mb-0"><i class="bi bi-link-45deg"></i> Relacionar com tipos de evento</h5>
    </div>
    <div class="card-body">
        <p class="text-muted small">
            Ao marcar uma autorização como <strong>ocorrida</strong>, o sistema cria automaticamente um evento
            do tipo escolhido, com as observações, quem autorizou e como autorizou.
        </p>
        <form method="POST" class="row g-3 align-items-end">
            <input type="hidden" name="action" value="salvar_vinculo_tipos">
            <div class="col-md-5">
                <label class="form-label" for="tipo_entrada">Entrada fora do horário → tipo de evento</label>
                <select class="form-select form-select-sm" id="tipo_entrada" name="tipo_entrada" required>
                    <option value="">Selecione…</option>
                    <?php foreach ($tipos_eventos as $te): ?>
                    <option value="<?php echo (int) $te['id']; ?>" <?php echo ((int)$tipo_entrada_cfg === (int)$te['id']) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($te['nome']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-5">
                <label class="form-label" for="tipo_saida">Saída fora do horário → tipo de evento</label>
                <select class="form-select form-select-sm" id="tipo_saida" name="tipo_saida" required>
                    <option value="">Selecione…</option>
                    <?php foreach ($tipos_eventos as $te): ?>
                    <option value="<?php echo (int) $te['id']; ?>" <?php echo ((int)$tipo_saida_cfg === (int)$te['id']) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($te['nome']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary btn-sm w-100">Salvar</button>
            </div>
        </form>
        <?php if (!$tipo_entrada_cfg || !$tipo_saida_cfg): ?>
        <div class="alert alert-warning mt-3 mb-0 py-2 small">
            Configure os dois tipos acima para que servidores possam marcar autorizações como ocorridas.
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-header">
        <h5 class="mb-0"><i class="bi bi-door-open"></i> Entrada e saída</h5>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-0">
            Autorizações feitas pelos responsáveis no portal ou registradas pela escola
            (telefone, e-mail etc.). Para registrar um aviso recebido, abra o aluno na lista de
            <a href="alunos.php">Alunos</a> e use o menu
            <strong>Registrar autorização</strong>.
            Marque com <i class="bi bi-check-lg"></i> se ocorreu (cria o evento) ou com
            <i class="bi bi-x-lg text-danger"></i> se não ocorreu.
        </p>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header">
        <h5 class="mb-0"><i class="bi bi-list-ul"></i> Autorizações</h5>
    </div>
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end mb-3">
            <div class="col-md-2">
                <label class="form-label" for="status">Status</label>
                <select class="form-select form-select-sm" id="status" name="status" onchange="this.form.submit()">
                    <option value="">Todos</option>
                    <?php foreach ($status_labels as $k => $label): ?>
                    <option value="<?php echo htmlspecialchars($k); ?>" <?php echo $filtro_status === $k ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($label); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="filtro_tipo">Tipo</label>
                <select class="form-select form-select-sm" id="filtro_tipo" name="tipo" onchange="this.form.submit()">
                    <option value="">Todos</option>
                    <?php foreach ($tipos as $k => $label): ?>
                    <option value="<?php echo htmlspecialchars($k); ?>" <?php echo $filtro_tipo === $k ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($label); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="data">Data</label>
                <input type="date" class="form-control form-control-sm" id="data" name="data"
                       value="<?php echo htmlspecialchars($filtro_data); ?>" onchange="this.form.submit()">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="nome">Aluno / quem autorizou</label>
                <input type="text" class="form-control form-control-sm" id="nome" name="nome"
                       value="<?php echo htmlspecialchars($filtro_nome); ?>" placeholder="Buscar…">
            </div>
            <div class="col-md-2 d-flex gap-1">
                <button type="submit" class="btn btn-primary btn-sm flex-grow-1">Filtrar</button>
                <a href="autorizacoes_entrada_saida_pdf.php?<?php echo htmlspecialchars($return_query); ?>"
                   class="btn btn-outline-primary btn-sm" target="_blank" rel="noopener" title="Gerar PDF">
                    <i class="bi bi-printer"></i>
                </a>
            </div>
        </form>

        <?php if (empty($lista)): ?>
        <p class="text-muted text-center mb-0">Nenhuma autorização encontrada.</p>
        <?php else: ?>
        <p class="small text-muted mb-2">
            <span class="d-inline-block align-middle me-1"
                  style="width:1rem;height:1rem;background:#ffc9c9;border:1px solid #e53935;border-radius:2px;"></span>
            Fundo vermelho: pedido do responsável feito de dentro da rede IFRS
            <?php if ($user->isAdmin()): ?>
            (<a href="rede_ifrs_config.php">configurar intervalos</a>).
            <?php else: ?>.
            <?php endif; ?>
        </p>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Data e horário</th>
                        <th>Tipo</th>
                        <th>Aluno</th>
                        <th>Quem autorizou</th>
                        <th>Observações</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lista as $item): ?>
                    <?php
                    $nome_aluno = !empty($item['aluno_nome_social']) ? $item['aluno_nome_social'] : $item['aluno_nome'];
                    $st = $item['status'] ?? 'pendente';
                    $badge = AutorizacaoResponsavel::statusBadgeClass($st);
                    $escola = AutorizacaoResponsavel::ehRegistroEscola($item);
                    $quem = AutorizacaoResponsavel::nomeQuemAutorizou($item);
                    $meio_label = $meios[$item['meio_autorizacao'] ?? ''] ?? '';
                    $hora_prev = substr((string) ($item['hora'] ?? ''), 0, 5);
                    $alerta_rede = !$escola
                        && ipNaRedeIfrs($item['ip_origem'] ?? '', $configuracao);
                    ?>
                    <tr class="<?php echo $alerta_rede ? 'autorizacao-rede-ifrs' : ''; ?>"
                        <?php if ($alerta_rede): ?>title="Pedido do responsável feito de dentro da rede IFRS"<?php endif; ?>>
                        <td class="text-nowrap">
                            <?php if (!empty($item['data_autorizacao'])): ?>
                            <div><?php echo date('d/m/Y', strtotime($item['data_autorizacao'])); ?></div>
                            <div class="small text-muted"><?php echo $hora_prev !== '' ? htmlspecialchars($hora_prev) : '—'; ?></div>
                            <?php else: ?>
                            —
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($tipos[$item['tipo']] ?? $item['tipo']); ?></td>
                        <td>
                            <?php echo htmlspecialchars($nome_aluno); ?>
                            <?php if (!empty($item['numero_matricula'])): ?>
                            <div class="small text-muted"><?php echo htmlspecialchars($item['numero_matricula']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php echo htmlspecialchars($quem); ?>
                            <?php if ($escola): ?>
                            <div class="small text-muted">
                                <?php echo htmlspecialchars($meio_label); ?>
                                <?php if (!empty($item['registrado_por_nome'])): ?>
                                · registrado por <?php echo htmlspecialchars($item['registrado_por_nome']); ?>
                                <?php endif; ?>
                            </div>
                            <?php else: ?>
                            <div class="small text-muted">Portal</div>
                            <?php endif; ?>
                            <?php if (!empty($item['created_at'])): ?>
                            <div class="small text-muted mt-1">
                                Criado em <?php echo date('d/m/Y H:i', strtotime($item['created_at'])); ?>
                            </div>
                            <?php endif; ?>
                            <?php if (!empty($item['ip_origem'])): ?>
                            <div class="small text-muted">
                                IP <?php echo htmlspecialchars($item['ip_origem']); ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td style="max-width: 280px;"><?php echo nl2br(htmlspecialchars($item['justificativa'])); ?></td>
                        <td>
                            <span class="badge bg-<?php echo $badge; ?>"><?php echo htmlspecialchars($status_labels[$st] ?? $st); ?></span>
                            <?php if (($st === 'ocorrido' || $st === 'nao_ocorrido') && !empty($item['confirmado_por_nome'])): ?>
                            <div class="small text-muted mt-1">
                                <?php echo htmlspecialchars($item['confirmado_por_nome']); ?>
                                <?php if (!empty($item['confirmado_em'])): ?>
                                <br><?php echo date('d/m/Y H:i', strtotime($item['confirmado_em'])); ?>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap">
                            <?php if ($st === 'pendente'): ?>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="action" value="marcar_ocorrido">
                                <input type="hidden" name="id" value="<?php echo (int) $item['id']; ?>">
                                <input type="hidden" name="return_query" value="<?php echo htmlspecialchars($return_query); ?>">
                                <button type="submit" class="btn btn-success btn-sm"
                                        title="Marcar como ocorrido e criar evento"
                                        onclick="return confirm('Marcar que a entrada/saída ocorreu e criar o evento?');">
                                    <i class="bi bi-check-lg"></i>
                                </button>
                            </form>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="action" value="marcar_nao_ocorrido">
                                <input type="hidden" name="id" value="<?php echo (int) $item['id']; ?>">
                                <input type="hidden" name="return_query" value="<?php echo htmlspecialchars($return_query); ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm"
                                        title="Marcar como não ocorrido"
                                        onclick="return confirm('Marcar que a entrada/saída NÃO ocorreu?');">
                                    <i class="bi bi-x-lg"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                            <?php if ($user->isAdmin()): ?>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="action" value="excluir">
                                <input type="hidden" name="id" value="<?php echo (int) $item['id']; ?>">
                                <input type="hidden" name="return_query" value="<?php echo htmlspecialchars($return_query); ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm"
                                        title="Excluir autorização"
                                        onclick="return confirm('Excluir este registro de autorização? Esta ação não pode ser desfeita.');">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
