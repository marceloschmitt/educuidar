<?php
$page_title = 'Eventos de Aluno';
require_once 'config/init.php';

$database = new Database();
$db = $database->getConnection();
$user = new User($db);
$evento = new Evento($db);
$tipo_evento = new TipoEvento($db);
$aluno = new Aluno($db);
$turma = new Turma($db);
$curso = new Curso($db);
$configuracao = new Configuracao($db);

function saveEventAttachments($db, $evento_id, $files, &$errors) {
    if (empty($evento_id) || empty($files) || !isset($files['name']) || !is_array($files['name'])) {
        return;
    }

    $upload_dir = __DIR__ . '/uploads/eventos/' . $evento_id;
    if (!is_dir($upload_dir)) {
        if (!mkdir($upload_dir, 0755, true) && !is_dir($upload_dir)) {
            $errors[] = 'Não foi possível criar o diretório de anexos.';
            return;
        }
    }

    $allowed_types = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/gif',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'text/plain'
    ];

    $max_size = 10 * 1024 * 1024;

    foreach ($files['name'] as $i => $name) {
        if ($files['error'][$i] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($files['error'][$i] !== UPLOAD_ERR_OK) {
            $errors[] = "Erro ao enviar o arquivo: {$name}.";
            continue;
        }
        if ($files['size'][$i] > $max_size) {
            $errors[] = "Arquivo muito grande: {$name}.";
            continue;
        }

        $tmp_name = $files['tmp_name'][$i];
        $mime_type = mime_content_type($tmp_name) ?: ($files['type'][$i] ?? '');
        if (!in_array($mime_type, $allowed_types, true)) {
            $errors[] = "Tipo de arquivo não permitido: {$name}.";
            continue;
        }

        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $safe_ext = $ext ? preg_replace('/[^a-zA-Z0-9]/', '', $ext) : '';
        $stored_name = uniqid('anexo_', true) . ($safe_ext ? '.' . strtolower($safe_ext) : '');
        $dest_path = $upload_dir . '/' . $stored_name;

        if (!move_uploaded_file($tmp_name, $dest_path)) {
            $errors[] = "Falha ao salvar o arquivo: {$name}.";
            continue;
        }

        $relative_path = 'uploads/eventos/' . $evento_id . '/' . $stored_name;
        $stmt = $db->prepare("INSERT INTO eventos_anexos (evento_id, nome_original, caminho, mime_type, tamanho) 
                              VALUES (:evento_id, :nome_original, :caminho, :mime_type, :tamanho)");
        $stmt->bindParam(':evento_id', $evento_id);
        $stmt->bindParam(':nome_original', $name);
        $stmt->bindParam(':caminho', $relative_path);
        $stmt->bindParam(':mime_type', $mime_type);
        $stmt->bindParam(':tamanho', $files['size'][$i], PDO::PARAM_INT);
        $stmt->execute();
    }
}

function deleteEventAttachments($db, $evento_id) {
    $stmt = $db->prepare("SELECT caminho FROM eventos_anexos WHERE evento_id = :evento_id");
    $stmt->bindParam(':evento_id', $evento_id);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    foreach ($rows as $row) {
        $path = __DIR__ . '/' . ltrim($row['caminho'], '/');
        if (is_file($path)) {
            @unlink($path);
        }
    }

    $dir = __DIR__ . '/uploads/eventos/' . $evento_id;
    if (is_dir($dir)) {
        @rmdir($dir);
    }
}

function canModifyEvent($db, $evento_id, $user) {
    if ($user->isAdmin()) {
        return true;
    }
    $user_id = $_SESSION['user_id'] ?? null;
    if (!$user_id) {
        return false;
    }
    if (!$user->isNivel0() && !$user->isNivel1() && !$user->isNivel2()) {
        return false;
    }

    $stmt = $db->prepare("SELECT registrado_por, created_at FROM eventos WHERE id = :id LIMIT 1");
    $stmt->bindParam(':id', $evento_id);
    $stmt->execute();
    $event = $stmt->fetch();
    if (!$event || $event['registrado_por'] != $user_id) {
        return false;
    }

    $created_at = strtotime($event['created_at'] ?? '');
    if (!$created_at) {
        return false;
    }
    return (time() - $created_at) <= 3600;
}

function getUserTypeIdByUserId($db, $user_id) {
    if (empty($user_id)) {
        return null;
    }
    $stmt = $db->prepare("SELECT user_type_id FROM user_user_types WHERE user_id = :user_id LIMIT 1");
    $stmt->bindParam(':user_id', $user_id);
    $stmt->execute();
    $row = $stmt->fetch();
    return $row['user_type_id'] ?? null;
}

function canUseProntuario($db, $tipo_evento_id, $user_type) {
    if (empty($tipo_evento_id) || empty($user_type)) {
        return false;
    }
    $stmt = $db->prepare("SELECT te.prontuario_user_type_id
                          FROM tipos_eventos te
                          WHERE te.id = :id LIMIT 1");
    $stmt->bindParam(':id', $tipo_evento_id);
    $stmt->execute();
    $tipo = $stmt->fetch();
    if (!$tipo) {
        return false;
    }
    $prontuario_tipo_id = $tipo['prontuario_user_type_id'] ?? null;
    return !empty($prontuario_tipo_id) && (string)$prontuario_tipo_id === (string)$user_type;
}

function deleteAttachmentById($db, $anexo_id) {
    $stmt = $db->prepare("SELECT id, evento_id, caminho FROM eventos_anexos WHERE id = :id LIMIT 1");
    $stmt->bindParam(':id', $anexo_id);
    $stmt->execute();
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    $path = __DIR__ . '/' . ltrim($row['caminho'], '/');
    if (is_file($path)) {
        @unlink($path);
    }

    $delete = $db->prepare("DELETE FROM eventos_anexos WHERE id = :id");
    $delete->bindParam(':id', $anexo_id);
    $delete->execute();

    return $row['evento_id'];
}

// Only admin, nivel1, nivel2, assistencia_estudantil and napne can register events
if (!$user->isAdmin() && !$user->isNivel0() && !$user->isNivel1() && !$user->isNivel2()) {
    header('Location: index.php');
    exit;
}

$success = '';
$error = '';

// Get aluno_id early for delete/update redirect
$aluno_id = $_GET['aluno_id'] ?? '';

// Preserve filter params for redirects (from current request URL)
$preserve_filtros = [];
if (!empty($_GET['filtro_curso'])) $preserve_filtros[] = 'filtro_curso=' . urlencode($_GET['filtro_curso']);
if (!empty($_GET['filtro_turma'])) $preserve_filtros[] = 'filtro_turma=' . urlencode($_GET['filtro_turma']);
if (!empty($_GET['filtro_nome'])) $preserve_filtros[] = 'filtro_nome=' . urlencode($_GET['filtro_nome']);
$preserve_query = empty($preserve_filtros) ? '' : '&' . implode('&', $preserve_filtros);

// Handle update
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'update') {
    $evento->id = $_POST['id'] ?? '';
    $evento->aluno_id = $_POST['aluno_id'] ?? '';
    $evento->turma_id = $_POST['turma_id'] ?? '';
    $evento->tipo_evento_id = $_POST['tipo_evento_id'] ?? '';
    $evento->data_evento = $_POST['data_evento'] ?? '';
    $evento->hora_evento = $_POST['hora_evento'] ?? '';
    $evento->observacoes = $_POST['observacoes'] ?? '';
    $evento->prontuario = $_POST['prontuario'] ?? '';
    $current_user_type_id = $_SESSION['user_type_id'] ?? '';
    if (empty($current_user_type_id)) {
        $current_user_type_id = getUserTypeIdByUserId($db, $_SESSION['user_id'] ?? null);
    }
    if (!canUseProntuario($db, $evento->tipo_evento_id, $current_user_type_id)) {
        $evento->prontuario = '';
    }
    $user_id = $_SESSION['user_id'] ?? null;

    if (!usuarioPodeAcessarAluno($user, $db, $evento->aluno_id)) {
        $_SESSION['error'] = 'Você não tem permissão para editar eventos deste aluno.';
        header('Location: registrar_evento.php' . $preserve_query);
        exit;
    }
    
    if (empty($evento->id) || empty($evento->aluno_id) || empty($evento->tipo_evento_id) || empty($evento->data_evento)) {
        $_SESSION['error'] = 'Por favor, preencha todos os campos obrigatórios!';
    } else {
        if ($user->isAdmin()) {
            // Admin pode editar qualquer evento
            if ($evento->update()) {
                processarAlertasAluno($db, $evento->aluno_id);
                $upload_errors = [];
                if (!empty($_FILES['anexos'])) {
                    saveEventAttachments($db, $evento->id, $_FILES['anexos'], $upload_errors);
                }
                if (!empty($_POST['delete_anexos']) && is_array($_POST['delete_anexos'])) {
                    foreach ($_POST['delete_anexos'] as $anexo_id) {
                        if (canModifyEvent($db, $evento->id, $user)) {
                            deleteAttachmentById($db, $anexo_id);
                        }
                    }
                }
                if (!empty($upload_errors)) {
                    $_SESSION['error'] = implode(' ', $upload_errors);
                }
                $_SESSION['success'] = 'Evento atualizado com sucesso!';
            } else {
                $_SESSION['error'] = 'Erro ao atualizar evento.';
            }
        } elseif (($user->isNivel0() || $user->isNivel1() || $user->isNivel2()) && $user_id) {
            // Nivel1 e Nivel2 podem editar apenas seus próprios eventos criados há menos de 1 hora
            if ($evento->update($user_id, true)) {
                processarAlertasAluno($db, $evento->aluno_id);
                $upload_errors = [];
                if (!empty($_FILES['anexos'])) {
                    saveEventAttachments($db, $evento->id, $_FILES['anexos'], $upload_errors);
                }
                if (!empty($_POST['delete_anexos']) && is_array($_POST['delete_anexos'])) {
                    foreach ($_POST['delete_anexos'] as $anexo_id) {
                        if (canModifyEvent($db, $evento->id, $user)) {
                            deleteAttachmentById($db, $anexo_id);
                        }
                    }
                }
                if (!empty($upload_errors)) {
                    $_SESSION['error'] = implode(' ', $upload_errors);
                }
                $_SESSION['success'] = 'Evento atualizado com sucesso!';
            } else {
                $_SESSION['error'] = 'Não é possível editar este evento. Você só pode editar eventos criados por você há menos de 1 hora.';
            }
        }
    }
    
    header('Location: registrar_evento.php?aluno_id=' . urlencode($evento->aluno_id) . $preserve_query);
    exit;
}

// Handle delete attachment
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'delete_anexo') {
    $anexo_id = $_POST['anexo_id'] ?? '';
    $aluno_id = $_POST['aluno_id'] ?? $aluno_id;
    if (!empty($anexo_id)) {
        $stmt = $db->prepare("SELECT evento_id FROM eventos_anexos WHERE id = :id LIMIT 1");
        $stmt->bindParam(':id', $anexo_id);
        $stmt->execute();
        $row = $stmt->fetch();

        if ($row && canModifyEvent($db, $row['evento_id'], $user)) {
            deleteAttachmentById($db, $anexo_id);
            $_SESSION['success'] = 'Anexo removido com sucesso!';
        } else {
            $_SESSION['error'] = 'Não é possível remover este anexo.';
        }
    }
    header('Location: registrar_evento.php?aluno_id=' . urlencode($aluno_id) . $preserve_query);
    exit;
}

// Handle delete
if (isset($_GET['delete'])) {
    $evento->id = $_GET['delete'];
    $user_id = $_SESSION['user_id'] ?? null;
    $delete_aluno_id = $_GET['aluno_id'] ?? $aluno_id;
    $evento_existente = $evento->getById($evento->id);
    $aluno_reprocessar = $evento_existente['aluno_id'] ?? $delete_aluno_id;
    
    if ($user->isAdmin()) {
        // Admin pode deletar qualquer evento
        if ($evento->delete()) {
            deleteEventAttachments($db, $evento->id);
            processarAlertasAluno($db, $aluno_reprocessar);
            $_SESSION['success'] = 'Evento excluído com sucesso!';
            header('Location: registrar_evento.php?aluno_id=' . urlencode($delete_aluno_id) . $preserve_query);
            exit;
        }
    } elseif (($user->isNivel0() || $user->isNivel1() || $user->isNivel2()) && $user_id) {
                            // Níveis não-admin só podem deletar seus próprios eventos criados há menos de 1 hora
        if ($evento->delete($user_id, true)) {
            deleteEventAttachments($db, $evento->id);
            processarAlertasAluno($db, $aluno_reprocessar);
            $_SESSION['success'] = 'Evento excluído com sucesso!';
            header('Location: registrar_evento.php?aluno_id=' . urlencode($delete_aluno_id) . $preserve_query);
            exit;
        } else {
            $_SESSION['error'] = 'Não é possível excluir este evento. Você só pode excluir eventos criados por você há menos de 1 hora.';
            header('Location: registrar_evento.php?aluno_id=' . urlencode($delete_aluno_id) . $preserve_query);
            exit;
        }
    }
}

// Process POST request (register new event)
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $evento->aluno_id = $_POST['aluno_id'] ?? '';
    $evento->turma_id = $_POST['turma_id'] ?? '';
    $evento->tipo_evento_id = $_POST['tipo_evento_id'] ?? '';
    $evento->data_evento = $_POST['data_evento'] ?? '';
    $evento->hora_evento = $_POST['hora_evento'] ?? '';
    $evento->observacoes = $_POST['observacoes'] ?? '';
    $evento->prontuario = $_POST['prontuario'] ?? '';
    $current_user_type_id = $_SESSION['user_type_id'] ?? '';
    if (empty($current_user_type_id)) {
        $current_user_type_id = getUserTypeIdByUserId($db, $_SESSION['user_id'] ?? null);
    }
    if (!canUseProntuario($db, $evento->tipo_evento_id, $current_user_type_id)) {
        $evento->prontuario = '';
    }
    $evento->registrado_por = $_SESSION['user_id'];

    if (!usuarioPodeAcessarAluno($user, $db, $evento->aluno_id)) {
        $_SESSION['error'] = 'Você não tem permissão para registrar eventos deste aluno.';
        header('Location: registrar_evento.php' . $preserve_query);
        exit;
    }
    
    if (empty($evento->aluno_id) || empty($evento->tipo_evento_id) || empty($evento->data_evento)) {
        $_SESSION['error'] = 'Por favor, preencha todos os campos obrigatórios!';
    } else {
        if ($evento->create()) {
            processarAlertasAluno($db, $evento->aluno_id);
            $upload_errors = [];
            if (!empty($_FILES['anexos'])) {
                saveEventAttachments($db, $evento->id, $_FILES['anexos'], $upload_errors);
            }
            if (!empty($upload_errors)) {
                $_SESSION['error'] = implode(' ', $upload_errors);
            }
            $_SESSION['success'] = 'Evento registrado com sucesso!';
            // Redirecionar de volta para a tela de registrar evento do mesmo aluno
            header('Location: registrar_evento.php?aluno_id=' . urlencode($evento->aluno_id) . $preserve_query);
            exit;
        } else {
            $_SESSION['error'] = 'Erro ao registrar evento. Tente novamente.';
        }
    }
}

// Get success/error messages from session
if (isset($_SESSION['success'])) {
    $success = $_SESSION['success'];
    unset($_SESSION['success']);
}
if (isset($_SESSION['error'])) {
    $error = $_SESSION['error'];
    unset($_SESSION['error']);
}

require_once 'includes/header.php';
?>
<?php
// Get filters
$filtro_turma = $_GET['filtro_turma'] ?? '';
$filtro_curso = $_GET['filtro_curso'] ?? '';
$filtro_nome = $_GET['filtro_nome'] ?? '';
$aluno_id = $_GET['aluno_id'] ?? '';

$voltar_params = [];
if ((string)$filtro_curso !== '') $voltar_params[] = 'filtro_curso=' . urlencode($filtro_curso);
if ((string)$filtro_turma !== '') $voltar_params[] = 'filtro_turma=' . urlencode($filtro_turma);
if ((string)$filtro_nome !== '') $voltar_params[] = 'filtro_nome=' . urlencode($filtro_nome);
$voltar_alunos_url = 'alunos.php';
if (!empty($voltar_params)) $voltar_alunos_url .= '?' . implode('&', $voltar_params);

// Get ano corrente
$ano_corrente = $configuracao->getAnoCorrente();
$filtro_ano = $_GET['filtro_ano'] ?? $ano_corrente;
if (!is_numeric($filtro_ano)) {
    $filtro_ano = $ano_corrente;
} else {
    $filtro_ano = (int)$filtro_ano;
}
$incluir_sabados = resolveIncluirSabadosSession();

// Get all classes from selected year and courses for filters
$escopo_turmas = escopoTurmaIdsDoUsuario($user, $db);
$cursos = $curso->getAll();
$turmas_ano_lista = $turma->getTurmasPorAnoCorrente($filtro_ano, $escopo_turmas);
if (is_array($escopo_turmas)) {
    $cursos_ids = [];
    foreach ($turmas_ano_lista as $t) {
        if (!empty($t['curso_id'])) {
            $cursos_ids[(int) $t['curso_id']] = true;
        }
    }
    $cursos = array_values(array_filter($cursos, function ($c) use ($cursos_ids) {
        return isset($cursos_ids[(int) ($c['id'] ?? 0)]);
    }));
    if ($filtro_turma !== '' && !in_array((int) $filtro_turma, $escopo_turmas, true)) {
        $filtro_turma = '';
    }
}
$stmt_anos = $db->prepare("SELECT DISTINCT ano_civil FROM turmas ORDER BY ano_civil DESC");
$stmt_anos->execute();
$anos_disponiveis = $stmt_anos->fetchAll(PDO::FETCH_COLUMN);
if (empty($anos_disponiveis)) {
    $anos_disponiveis = [$filtro_ano];
} elseif (!in_array($filtro_ano, $anos_disponiveis, true)) {
    array_unshift($anos_disponiveis, $filtro_ano);
}

// If aluno_id is provided, show student's events
if ($aluno_id) {
    $aluno_data = $aluno->getById($aluno_id);
    if (!$aluno_data || !usuarioPodeAcessarAluno($user, $db, $aluno_id)) {
        header('Location: registrar_evento.php');
        exit;
    }
    
    // Buscar primeira turma do ano selecionado do aluno
    $ano_corrente = $configuracao->getAnoCorrente();
    $turmas_aluno = $aluno->getTurmasAluno($aluno_id);
    $anos_disponiveis_aluno = [];
    foreach ($turmas_aluno as $ta) {
        if (!in_array($ta['ano_civil'], $anos_disponiveis_aluno, true)) {
            $anos_disponiveis_aluno[] = $ta['ano_civil'];
        }
    }
    rsort($anos_disponiveis_aluno);
    if (empty($anos_disponiveis_aluno)) {
        $anos_disponiveis_aluno = [$filtro_ano];
    } elseif (!in_array($filtro_ano, $anos_disponiveis_aluno, true)) {
        array_unshift($anos_disponiveis_aluno, $filtro_ano);
    }

    $turma_corrente = null;
    foreach ($turmas_aluno as $ta) {
        if ($ta['ano_civil'] == $filtro_ano) {
            $turma_corrente = $ta;
            break;
        }
    }
    
    if (!$turma_corrente) {
        echo '<div class="alert alert-warning">Este aluno não está associado a nenhuma turma do ano (' . $filtro_ano . ').</div>';
        echo '<a href="' . htmlspecialchars($voltar_alunos_url) . '" class="btn btn-secondary">Voltar para Alunos</a>';
        require_once 'includes/footer.php';
        exit;
    }
    
    $user_id = $_SESSION['user_id'] ?? null;
    $filtro_autor = resolverFiltroAutorEventos($user, $user_id);
    $registrado_por = $filtro_autor['registrado_por'];
    $visibilidade_nivel2 = $filtro_autor['visibilidade_nivel2'];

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
    $turma_corrente_completa = $turma_corrente ? $turma->getById($turma_corrente['id']) : null;
    if ($turma_corrente_completa) {
        $aluno_ficha['curso_nome'] = $turma_corrente_completa['curso_nome'] ?? '';
        $aluno_ficha['curso_id'] = $turma_corrente_completa['curso_id'] ?? '';
        $aluno_ficha['ano_curso'] = $turma_corrente['ano_curso'];
        $aluno_ficha['ano_civil'] = $turma_corrente['ano_civil'];
        $aluno_ficha['is_ano_corrente'] = true;
    }
    $eventos_aluno = $evento->getByAlunoETurma($aluno_id, $turma_corrente['id'], $registrado_por, $visibilidade_nivel2, $user_id);
    $eventos_aluno = filterEventosPorSabado($eventos_aluno, $incluir_sabados);
    $aluno_ficha['total_eventos'] = count($eventos_aluno);
    $aluno_ficha_json = htmlspecialchars(json_encode($aluno_ficha));
    $current_user_type_id = $_SESSION['user_type_id'] ?? '';
    if (empty($current_user_type_id)) {
        $current_user_type_id = getUserTypeIdByUserId($db, $_SESSION['user_id'] ?? null);
    }
    $anexos_por_evento = [];
    if (!empty($eventos_aluno)) {
        $evento_ids = array_column($eventos_aluno, 'id');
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
    $tipos_eventos = $tipo_evento->getAll(true); // Apenas visíveis para usuários
    $tipos_eventos_criacao = array_filter($tipos_eventos, function($te) use ($current_user_type_id) {
        $prontuario_tipo_id = $te['prontuario_user_type_id'] ?? '';
        return empty($prontuario_tipo_id) || (string)$prontuario_tipo_id === (string)$current_user_type_id;
    });
    ?>

<div class="row">
    <div class="col-md-12">
        <div class="card mb-3 no-print">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0">
                    <i class="bi bi-person"></i> <?php echo htmlspecialchars(!empty($aluno_data['nome_social']) ? $aluno_data['nome_social'] : ($aluno_data['nome'] ?? '')); ?>
                </h5>
                <a href="<?php echo htmlspecialchars($voltar_alunos_url); ?>" class="btn btn-sm btn-secondary">
                    <i class="bi bi-arrow-left"></i> Voltar para Alunos
                </a>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-2 text-center mb-3">
                        <?php if (!empty($aluno_data['foto'])): ?>
                            <img src="<?php echo htmlspecialchars($aluno_data['foto']); ?>" 
                                 alt="Foto de <?php echo htmlspecialchars($aluno_data['nome'] ?? ''); ?>" 
                                 class="img-thumbnail" 
                                 style="width: 120px; height: 120px; object-fit: cover;">
                        <?php else: ?>
                            <div class="bg-secondary text-white rounded d-flex align-items-center justify-content-center mx-auto" 
                                 style="width: 120px; height: 120px;">
                                <i class="bi bi-person" style="font-size: 3rem;"></i>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-10">
                        <p class="mb-2">
                            <strong>Turma:</strong> 
                            <?php echo htmlspecialchars($turma_corrente['curso_nome'] ?? ''); ?> - 
                            <?php echo htmlspecialchars($turma_corrente['ano_curso'] ?? ''); ?>º Ano - 
                            <?php echo htmlspecialchars($turma_corrente['ano_civil'] ?? ''); ?>
                        </p>
                        <?php if (!empty($aluno_data['email'])): ?>
                        <p class="mb-2"><strong>Email:</strong> <?php echo htmlspecialchars($aluno_data['email'] ?? ''); ?></p>
                        <?php endif; ?>
                        <?php if (!empty($aluno_data['telefone_celular'])): ?>
                        <p class="mb-0"><strong>Telefone:</strong> <?php echo htmlspecialchars($aluno_data['telefone_celular'] ?? ''); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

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

        <!-- List of student's events -->
        <div class="card printable-area">
            <div class="card-header d-flex justify-content-between align-items-center no-print">
                <h5 class="mb-0"><i class="bi bi-list-ul"></i> Eventos Registrados</h5>
                <div>
                    <button type="button" class="btn btn-secondary btn-sm me-2 btn-view-ficha" data-aluno='<?php echo $aluno_ficha_json; ?>'>
                        <i class="bi bi-file-text"></i> Ver Ficha
                    </button>
                    <a href="autorizacao_registrar.php?aluno_id=<?php echo (int) $aluno_id; ?>" class="btn btn-outline-primary btn-sm me-2">
                        <i class="bi bi-telephone"></i> Registrar autorização
                    </a>
                    <a href="prontuario.php?aluno_id=<?php echo htmlspecialchars($aluno_id); ?><?php echo empty($voltar_params) ? '' : '&' . implode('&', $voltar_params); ?>" class="btn btn-info btn-sm me-2">
                        <i class="bi bi-file-text"></i> Ver Prontuário
                    </a>
                    <?php if (!$user->isNivel2()): ?>
                    <button type="button" class="btn btn-secondary btn-sm me-2" id="btnImprimir">
                        <i class="bi bi-printer"></i> Imprimir
                    </button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalRegistrarEvento">
                        <i class="bi bi-plus-circle"></i> Registrar Novo Evento
                    </button>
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
                        <h4 class="mb-2">Eventos de <?php echo htmlspecialchars(!empty($aluno_data['nome_social']) ? $aluno_data['nome_social'] : ($aluno_data['nome'] ?? '')); ?></h4>
                        <p class="mb-1"><strong>Turma:</strong> <?php echo htmlspecialchars($turma_corrente['curso_nome'] ?? ''); ?> - <?php echo htmlspecialchars($turma_corrente['ano_curso'] ?? ''); ?>º Ano - Ano <?php echo htmlspecialchars($turma_corrente['ano_civil'] ?? ''); ?></p>
                        <?php if (!empty($aluno_data['email'])): ?>
                        <p class="mb-1"><strong>E-mail:</strong> <?php echo htmlspecialchars($aluno_data['email']); ?></p>
                        <?php endif; ?>
                        <?php if (!empty($aluno_data['telefone_celular'])): ?>
                        <p class="mb-1"><strong>Telefone:</strong> <?php echo htmlspecialchars($aluno_data['telefone_celular']); ?></p>
                        <?php endif; ?>
                        <p class="mb-0"><strong>Data de impressão:</strong> <?php echo date('d/m/Y H:i'); ?></p>
                    </div>
                </div>
            </div>
            <div class="card-body">
                <form method="GET" action="" class="row g-3 mb-3 no-print">
                    <input type="hidden" name="aluno_id" value="<?php echo htmlspecialchars($aluno_id); ?>">
                    <input type="hidden" name="incluir_sabados" id="incluir_sabados_value" value="<?php echo $incluir_sabados ? '1' : '0'; ?>">
                    <div class="col-md-3">
                        <label for="filtro_ano" class="form-label">Filtrar por Ano</label>
                        <select class="form-select form-select-sm" id="filtro_ano" name="filtro_ano">
                            <?php foreach ($anos_disponiveis_aluno as $ano): ?>
                            <option value="<?php echo htmlspecialchars($ano); ?>" <?php echo ((string)$filtro_ano === (string)$ano) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($ano); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 d-flex align-items-center">
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="incluir_sabados_cb" <?php echo $incluir_sabados ? 'checked' : ''; ?>
                                   onchange="document.getElementById('incluir_sabados_value').value = this.checked ? '1' : '0'; this.form.submit();">
                            <label class="form-check-label" for="incluir_sabados_cb">Incluir eventos de sábado</label>
                        </div>
                    </div>
                </form>
                <?php if (empty($eventos_aluno)): ?>
                <p class="text-muted">Nenhum evento registrado para este aluno nesta turma.</p>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Data / Hora</th>
                                <th style="max-width: 280px;">Tipo</th>
                                <th>Observações</th>
                                <th>Registrado por</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($eventos_aluno as $ev): ?>
                            <?php
                            // Verificar permissões para editar/excluir
                            $user_id = $_SESSION['user_id'] ?? null;
                            $can_edit = false;
                            $can_delete = false;
                            
                            if ($user->isAdmin()) {
                                // Admin pode editar e deletar qualquer evento
                                $can_edit = true;
                                $can_delete = true;
                            } elseif (($user->isNivel0() || $user->isNivel1() || $user->isNivel2()) && $user_id) {
                                // Nivel1 e Nivel2 só podem editar/deletar seus próprios eventos criados há menos de 1 hora
                                if ($ev['registrado_por'] == $user_id) {
                                    $created_at = strtotime($ev['created_at'] ?? '');
                                    $now = time();
                                    $diff_seconds = $now - $created_at;
                                    $can_edit = ($diff_seconds <= 3600); // 1 hora = 3600 segundos
                                    $can_delete = ($diff_seconds <= 3600);
                                }
                            }
                            $pode_ver_detalhes = usuarioPodeVerDetalhesEvento($user, $ev['registrado_por'] ?? null, $user_id);
                            $obs_visivel = $pode_ver_detalhes ? ($ev['observacoes'] ?? '') : '';
                            $prontuario_tipo_id = $ev['tipo_evento_prontuario_user_type_id'] ?? '';
                            $can_view_prontuario = $pode_ver_detalhes
                                && !empty($prontuario_tipo_id)
                                && (string)$current_user_type_id === (string)$prontuario_tipo_id;
                            $can_view_anexos = $pode_ver_detalhes
                                && (empty($prontuario_tipo_id) || (string)$current_user_type_id === (string)$prontuario_tipo_id);
                            $anexos_visiveis = $can_view_anexos ? ($anexos_por_evento[$ev['id']] ?? []) : [];
                            ?>
                            <tr class="evento-row" data-evento='<?php echo htmlspecialchars(json_encode([
                                'id' => $ev['id'],
                                'data' => date('d/m/Y', strtotime($ev['data_evento'])),
                                'hora' => $ev['hora_evento'] ? date('H:i', strtotime($ev['hora_evento'])) : '-',
                                'aluno' => $aluno_data['nome'] ?? 'N/A',
                                'tipo' => $ev['tipo_evento_nome'] ?? 'N/A',
                                'registrado_por' => $ev['registrado_por_nome'] ?? '-',
                                'observacoes' => $obs_visivel,
                                'prontuario' => $can_view_prontuario ? ($ev['prontuario'] ?? '') : '',
                                'prontuario_user_type_id' => $prontuario_tipo_id,
                                'aluno_id' => $ev['aluno_id'] ?? '',
                                'turma_id' => $ev['turma_id'] ?? '',
                                'tipo_evento_id' => $ev['tipo_evento_id'] ?? '',
                                'data_evento' => $ev['data_evento'] ?? '',
                                'hora_evento' => $ev['hora_evento'] ?? '',
                                'registrado_por_id' => $ev['registrado_por'] ?? '',
                                'created_at' => $ev['created_at'] ?? '',
                                'can_edit' => $can_edit,
                                'can_delete' => $can_delete,
                                'anexos' => $anexos_visiveis,
                                'can_view_anexos' => $can_view_anexos,
                                'can_view_prontuario' => $can_view_prontuario,
                                'can_view_detalhes' => $pode_ver_detalhes,
                            ])); ?>'>
                                <td><div><?php echo date('d/m/Y', strtotime($ev['data_evento'])); ?></div><div class="small text-muted"><?php echo $ev['hora_evento'] ? date('H:i', strtotime($ev['hora_evento'])) : '-'; ?></div></td>
                                <td style="max-width: 280px; overflow-wrap: break-word;">
                                    <?php if (!empty($ev['tipo_evento_nome'])): ?>
                                        <?php 
                                        $cor = $ev['tipo_evento_cor'] ?? 'secondary';
                                        // Se a cor começa com #, usar style, senão usar classe Bootstrap
                                        if (strpos($cor, '#') === 0) {
                                            echo '<span class="badge" style="background-color: ' . htmlspecialchars($cor) . '; white-space: normal;">';
                                        } else {
                                            echo '<span class="badge bg-' . htmlspecialchars($cor) . '" style="white-space: normal;">';
                                        }
                                        ?>
                                            <?php echo htmlspecialchars($ev['tipo_evento_nome']); ?>
                                        </span>
                                        <?php if (!empty($anexos_visiveis)): ?>
                                            <i class="bi bi-paperclip ms-2 text-muted" title="Possui anexos"></i>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">N/A</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo $pode_ver_detalhes ? htmlspecialchars($ev['observacoes'] ?? '-') : '<span class="text-muted">—</span>'; ?></td>
                                <td><?php echo htmlspecialchars($ev['registrado_por_nome'] ?? '-'); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <!-- Espaço no final para permitir que o menu contextual apareça completamente -->
                    <div style="height: 150px;"></div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Menu contextual para ações do evento (dinâmico) -->
        <div class="dropdown-menu" id="eventoContextMenu" style="position: absolute; display: none;">
            <button class="dropdown-item" type="button" id="contextMenuVerEvento">
                <i class="bi bi-info-circle text-info"></i> Ver Evento
            </button>
            <div id="contextMenuEventoActions" style="display: none;">
                <button class="dropdown-item" type="button" id="contextMenuEditarEvento">
                    <i class="bi bi-pencil text-primary"></i> Editar
                </button>
                <hr class="dropdown-divider">
                <a class="dropdown-item text-danger" href="#" id="contextMenuExcluirEvento">
                    <i class="bi bi-trash"></i> Excluir
                </a>
            </div>
        </div>

        <?php $tipos_eventos_para_edicao = $tipos_eventos_criacao; ?>
        <?php require_once __DIR__ . '/views/eventos/edit_modal.php'; ?>
        <?php require_once __DIR__ . '/views/eventos/view_modal.php'; ?>

        <!-- Modal para Registrar Novo Evento -->
        <div class="modal fade" id="modalRegistrarEvento" tabindex="-1" aria-labelledby="modalRegistrarEventoLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="modalRegistrarEventoLabel">
                            <i class="bi bi-plus-circle"></i> Registrar Novo Evento
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form method="POST" action="" enctype="multipart/form-data">
                        <div class="modal-body">
                            <input type="hidden" name="aluno_id" value="<?php echo htmlspecialchars($aluno_id); ?>">
                            <input type="hidden" name="turma_id" value="<?php echo htmlspecialchars($turma_corrente['id'] ?? ''); ?>">
                            
                            <div class="row">
                                <div class="col-12 col-md-6 mb-3">
                                    <label for="modal_tipo_evento_id" class="form-label">Tipo de Evento <span class="text-danger">*</span></label>
                                    <select class="form-select" id="modal_tipo_evento_id" name="tipo_evento_id" required>
                                        <option value="">Selecione o tipo...</option>
                                        <?php foreach ($tipos_eventos_criacao as $te): ?>
                                        <?php $prontuario_tipo = $te['prontuario_user_type_id'] ?? ''; ?>
                                        <option value="<?php echo $te['id']; ?>" data-prontuario-user-type-id="<?php echo htmlspecialchars($prontuario_tipo); ?>">
                                            <?php echo htmlspecialchars($te['nome']); ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12 col-md-3 mb-3">
                                    <label for="modal_data_evento" class="form-label">Data <span class="text-danger">*</span></label>
                                    <input type="date" class="form-control" id="modal_data_evento" name="data_evento" value="<?php echo date('Y-m-d'); ?>" required>
                                </div>
                                <div class="col-12 col-md-3 mb-3">
                                    <label for="modal_hora_evento" class="form-label">Hora</label>
                                    <input type="time" class="form-control" id="modal_hora_evento" name="hora_evento" value="<?php echo date('H:i'); ?>">
                                </div>
                            </div>
                            
                            <div class="mb-3">
                                <label for="modal_observacoes" class="form-label">Observações</label>
                                <textarea class="form-control" id="modal_observacoes" name="observacoes" rows="3"></textarea>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Anexos</label>
                                <div id="modal_anexos_container">
                                    <div class="input-group mb-2">
                                        <input type="file" class="form-control" name="anexos[]">
                                        <button type="button" class="btn btn-outline-danger btn-remove-anexo-input" title="Remover arquivo">
                                            <i class="bi bi-x-lg"></i>
                                        </button>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnAddModalAnexo">
                                    <i class="bi bi-plus-circle"></i> Adicionar outro arquivo
                                </button>
                                <small class="text-muted d-block mt-1">PDF, imagens, DOC/DOCX, XLS/XLSX ou TXT (até 10MB cada).</small>
                            </div>
                            
                            <div class="mb-3" id="prontuario_container" style="display: none;">
                                <label for="modal_prontuario" class="form-label">
                                    <i class="bi bi-file-text"></i> Prontuário (uso exclusivo)
                                </label>
                                <textarea class="form-control" id="modal_prontuario" name="prontuario" rows="5" 
                                          placeholder="Descrição do atendimento para o prontuário (visível apenas para o tipo de usuário definido no tipo de evento)"></textarea>
                                <small class="text-muted">Este campo é visível apenas para o tipo de usuário definido no tipo de evento.</small>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-save"></i> Registrar Evento
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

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

                        <?php if ($user->isNivel0()): ?>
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
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer">
                        <?php if ($user->isNivel0()): ?>
                        <a href="alunos.php?edit=<?php echo htmlspecialchars($aluno_id); ?>&return_to=<?php echo urlencode('registrar_evento.php?aluno_id=' . $aluno_id . (empty($voltar_params) ? '' : '&' . implode('&', $voltar_params))); ?><?php echo empty($voltar_params) ? '' : '&' . implode('&', $voltar_params); ?>" class="btn btn-primary">
                            <i class="bi bi-pencil"></i> Editar Aluno
                        </a>
                        <?php endif; ?>
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fechar</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
} else {
    // Show list of students from ano corrente classes
    $ano_corrente = $configuracao->getAnoCorrente();
    $alunos_raw = $aluno->getAlunosTurmasAnoCorrente(
        $filtro_ano,
        $filtro_turma ?: null,
        $filtro_curso ?: null,
        $escopo_turmas
    );
    
    // Process students data and apply nome filter
    $alunos = [];
    foreach ($alunos_raw as $a) {
        // Apply nome filter if set
        if ($filtro_nome) {
            $filtro_nome_lower = normalizeSearchText($filtro_nome);
            $nome_lower = normalizeSearchText($a['nome'] ?? '');
            if (mb_strpos($nome_lower, $filtro_nome_lower) === false) {
                continue;
            }
        }
        
        $alunos[] = [
            'id' => $a['id'],
            'nome' => $a['nome'] ?? '',
            'email' => $a['email'] ?? '',
            'telefone_celular' => $a['telefone_celular'] ?? '',
            'curso_nome' => $a['curso_nome'] ?? '',
            'curso_id' => $a['curso_id'] ?? '',
            'ano_curso' => $a['ano_curso'] ?? '',
            'ano_civil' => $a['ano_civil'] ?? '',
            'is_ano_corrente' => ($a['ano_civil'] == $ano_corrente)
        ];
    }
    ?>

<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0"><i class="bi bi-calendar-event"></i> Eventos de Aluno</h5>
            </div>
            <div class="card-body">
                <!-- Filters -->
                <form method="GET" action="" class="row g-3 mb-4">
                    <div class="col-md-3">
                        <label for="filtro_curso" class="form-label">Filtrar por Curso</label>
                        <select class="form-select form-select-sm" id="filtro_curso" name="filtro_curso">
                            <option value="">Todos os cursos</option>
                            <?php foreach ($cursos as $c): ?>
                            <option value="<?php echo $c['id']; ?>" <?php echo ($filtro_curso == $c['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($c['nome']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="filtro_turma" class="form-label">Filtrar por Turma (Ano <?php echo $filtro_ano; ?>)</label>
                        <select class="form-select form-select-sm" id="filtro_turma" name="filtro_turma">
                            <option value="">Todas as turmas</option>
                            <?php 
                            $turmas_filtradas = $turmas_ano_lista;
                            if ($filtro_curso) {
                                $turmas_filtradas = array_filter($turmas_ano_lista, function($t) use ($filtro_curso) {
                                    return $t['curso_id'] == $filtro_curso;
                                });
                            }
                            foreach ($turmas_filtradas as $t): 
                            ?>
                            <option value="<?php echo $t['id']; ?>" <?php echo ($filtro_turma == $t['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($t['curso_nome'] ?? ''); ?> - 
                                <?php echo htmlspecialchars($t['ano_curso']); ?>º Ano
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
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
                    <div class="col-md-3">
                        <label for="filtro_nome" class="form-label">Filtrar por Nome</label>
                        <div class="input-group input-group-sm">
                            <input type="text" class="form-control" id="filtro_nome" name="filtro_nome" 
                                   value="<?php echo htmlspecialchars($filtro_nome); ?>" 
                                   placeholder="Digite o nome do aluno..."
                                   onkeypress="if(event.key === 'Enter') { this.form.submit(); }">
                            <button class="btn btn-outline-secondary" type="submit" title="Buscar">
                                <i class="bi bi-search"></i>
                            </button>
                        </div>
                    </div>
                    <div class="col-md-3 d-flex align-items-end">
                        <?php if ($filtro_curso || $filtro_turma || $filtro_nome || ($filtro_ano != $ano_corrente)): ?>
                        <a href="registrar_evento.php" class="btn btn-secondary btn-sm w-100">
                            <i class="bi bi-x-circle"></i> Limpar Filtros
                        </a>
                        <?php endif; ?>
                    </div>
                </form>

                <?php if (empty($alunos)): ?>
                <p class="text-muted text-center">Nenhum aluno encontrado<?php echo ($filtro_curso || $filtro_turma || $filtro_nome || ($filtro_ano != $ano_corrente)) ? ' com os filtros selecionados' : ' nas turmas do ano (' . $filtro_ano . ')'; ?>.</p>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Nome</th>
                                <th>E-mail</th>
                                <th>Telefone</th>
                                <th>Curso</th>
                                <th>Turma</th>
                                <th>Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($alunos as $a): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($a['nome']); ?></td>
                                <td><?php echo htmlspecialchars($a['email'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($a['telefone_celular'] ?? '-'); ?></td>
                                <td>
                                    <?php if (!empty($a['curso_nome'])): ?>
                                        <span class="badge bg-primary">
                                            <?php echo htmlspecialchars($a['curso_nome']); ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($a['ano_curso'])): ?>
                                        <span class="badge bg-info">
                                            <?php echo htmlspecialchars($a['ano_curso']); ?>º Ano - 
                                            <?php echo htmlspecialchars($a['ano_civil']); ?>
                                            <?php if (!empty($a['is_ano_corrente'])): ?>
                                                <span class="badge bg-success ms-1">Corrente</span>
                                            <?php endif; ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="registrar_evento.php?aluno_id=<?php echo $a['id']; ?>" class="btn btn-primary btn-sm">
                                        <i class="bi bi-eye"></i> Ver Eventos
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>


<?php
}
?>

<?php
require_once 'includes/footer.php';
?>
