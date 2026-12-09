<?php
/**
 * Alunos Controller
 */

class AlunosController extends Controller {
    private $aluno;
    private $turma;
    private $curso;
    private $evento;
    private $configuracao;
    
    public function __construct() {
        parent::__construct();
        $this->aluno = new Aluno($this->db);
        $this->turma = new Turma($this->db);
        $this->curso = new Curso($this->db);
        $this->evento = new Evento($this->db);
        $this->configuracao = new Configuracao($this->db);
    }

    /**
     * Lista de alunos
     */
    public function index() {
        $this->requirePermission();
        
        // Process POST requests
        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            $this->handlePost();
            return; // Redirect will happen in handlePost
        }
        
        // Get filters
        $filtro_curso = $_GET['filtro_curso'] ?? '';
        $filtro_turma = $_GET['filtro_turma'] ?? '';
        $filtro_nome = $_GET['filtro_nome'] ?? '';
        $is_desistentes_page = isset($_GET['desistentes']) && $_GET['desistentes'] == '1';
        
        // Get data: lista normal = apenas ativos; tela desistentes = apenas desistentes
        $alunos = $is_desistentes_page
            ? $this->aluno->getDesistentes()
            : $this->aluno->getAll(true);
        $turmas = $this->turma->getAll();
        $cursos = $this->curso->getAll();
        $ano_corrente = $this->configuracao->getAnoCorrente();
        $escopo_turmas = escopoTurmaIdsDoUsuario($this->user, $this->db);
        $turmas_ano_corrente_lista = $this->turma->getTurmasPorAnoCorrente($ano_corrente, $escopo_turmas);
        
        $user_id = $_SESSION['user_id'] ?? null;
        $filtro_autor = resolverFiltroAutorEventos($this->user, $user_id);
        $registrado_por = $filtro_autor['registrado_por'];
        $visibilidade_nivel2 = $filtro_autor['visibilidade_nivel2'];
        
        // Process alunos data
        foreach ($alunos as &$a) {
            $turmas_aluno = $this->aluno->getTurmasAluno($a['id']);
            
            // Incluir todas as turmas com informações completas
            $a['todas_turmas'] = [];
            foreach ($turmas_aluno as $ta) {
                if (is_array($escopo_turmas) && !in_array((int) $ta['id'], $escopo_turmas, true)) {
                    continue;
                }
                $turma_completa = $this->turma->getById($ta['id']);
                if ($turma_completa) {
                    $a['todas_turmas'][] = [
                        'id' => $ta['id'],
                        'curso_nome' => $turma_completa['curso_nome'] ?? '',
                        'curso_id' => $turma_completa['curso_id'] ?? '',
                        'ano_curso' => $ta['ano_curso'],
                        'ano_civil' => $ta['ano_civil'],
                        'is_ano_corrente' => ($ta['ano_civil'] == $ano_corrente)
                    ];
                }
            }
            
            // Buscar primeira turma do ano corrente (dentro do escopo, se houver)
            $turma_ano_corrente_aluno = null;
            foreach ($turmas_aluno as $ta) {
                if (is_array($escopo_turmas) && !in_array((int) $ta['id'], $escopo_turmas, true)) {
                    continue;
                }
                if ($ta['ano_civil'] == $ano_corrente) {
                    $turma_ano_corrente_aluno = $ta;
                    break;
                }
            }
            // Se não encontrou do ano corrente, pega a primeira do escopo
            if (!$turma_ano_corrente_aluno) {
                foreach ($turmas_aluno as $ta) {
                    if (is_array($escopo_turmas) && !in_array((int) $ta['id'], $escopo_turmas, true)) {
                        continue;
                    }
                    $turma_ano_corrente_aluno = $ta;
                    break;
                }
            }
            
            if ($turma_ano_corrente_aluno) {
                $a['turma_info'] = $turma_ano_corrente_aluno;
                $a['turma_id'] = $turma_ano_corrente_aluno['id'];
                // Buscar informações do curso
                $turma_completa = $this->turma->getById($turma_ano_corrente_aluno['id']);
                if ($turma_completa) {
                    $a['curso_nome'] = $turma_completa['curso_nome'] ?? '';
                    $a['curso_id'] = $turma_completa['curso_id'] ?? '';
                    $a['ano_curso'] = $turma_ano_corrente_aluno['ano_curso'];
                    $a['ano_civil'] = $turma_ano_corrente_aluno['ano_civil'];
                    $a['is_ano_corrente'] = ($turma_ano_corrente_aluno['ano_civil'] == $ano_corrente);
                }
            }
            
            // Contar eventos do aluno
            $a['total_eventos'] = $this->evento->countByAluno($a['id'], $registrado_por, $ano_corrente, $visibilidade_nivel2);
        }
        unset($a); // Limpar referência

        // Professor: só alunos das turmas em que dá aula (grade)
        if (is_array($escopo_turmas)) {
            $alunos = array_values(array_filter($alunos, function ($a) use ($escopo_turmas) {
                return !empty($a['turma_id']) && in_array((int) $a['turma_id'], $escopo_turmas, true);
            }));
            if (!empty($escopo_turmas)) {
                $cursos_ids = [];
                foreach ($turmas_ano_corrente_lista as $t) {
                    if (!empty($t['curso_id'])) {
                        $cursos_ids[(int) $t['curso_id']] = true;
                    }
                }
                $cursos = array_values(array_filter($cursos, function ($c) use ($cursos_ids) {
                    return isset($cursos_ids[(int) ($c['id'] ?? 0)]);
                }));
            } else {
                $cursos = [];
            }
        }
        
        // Apply filters
        if ($filtro_curso) {
            $alunos = array_filter($alunos, function($a) use ($filtro_curso) {
                return !empty($a['curso_id']) && $a['curso_id'] == $filtro_curso;
            });
        }
        
        if ($filtro_turma) {
            $alunos = array_filter($alunos, function($a) use ($filtro_turma) {
                return !empty($a['turma_id']) && $a['turma_id'] == $filtro_turma;
            });
        }
        
        if ($filtro_nome) {
            $filtro_nome_normalizado = normalizeSearchText($filtro_nome);
            $alunos = array_filter($alunos, function($a) use ($filtro_nome_normalizado) {
                $nome_lower = normalizeSearchText($a['nome'] ?? '');
                $nome_social_lower = normalizeSearchText($a['nome_social'] ?? '');
                $nome_exibicao_lower = !empty($a['nome_social']) ? $nome_social_lower : $nome_lower;
                return mb_strpos($nome_lower, $filtro_nome_normalizado) !== false ||
                       mb_strpos($nome_social_lower, $filtro_nome_normalizado) !== false ||
                       mb_strpos($nome_exibicao_lower, $filtro_nome_normalizado) !== false;
            });
        }
        
        // Re-index array after filtering
        $alunos = array_values($alunos);
        
        // Sort by nome_social if exists, otherwise by nome
        usort($alunos, function($a, $b) {
            $nome_a = !empty($a['nome_social']) ? $a['nome_social'] : $a['nome'];
            $nome_b = !empty($b['nome_social']) ? $b['nome_social'] : $b['nome'];
            return strcasecmp($nome_a, $nome_b);
        });
        
        // Get aluno for editing if requested
        $aluno_edit = null;
        if (isset($_GET['edit'])) {
            $edit_id = (int) $_GET['edit'];
            if (!usuarioPodeAcessarAluno($this->user, $this->db, $edit_id)) {
                $this->setError('Você não tem permissão para acessar este aluno.');
            } else {
                $aluno_edit = $this->aluno->getById($edit_id);
                if (!$aluno_edit) {
                    $this->setError('Aluno não encontrado!');
                }
            }
        }
        
        // Filter turmas by curso for dropdown
        $turmas_filtradas = $turmas_ano_corrente_lista;
        if ($filtro_curso) {
            $turmas_filtradas = array_filter($turmas_ano_corrente_lista, function($t) use ($filtro_curso) {
                return $t['curso_id'] == $filtro_curso;
            });
        }
        
        $return_to = $_GET['return_to'] ?? '';
        $desistentes_param = $is_desistentes_page ? '&desistentes=1' : '';

        $turmas_sigaa_import = [];
        $sigaa_json_atualizado = null;
        if ($this->user->isAdmin() && !$is_desistentes_page) {
            $jsonSigaa = new SigaaAlunosJson();
            $sigaa_json_atualizado = $jsonSigaa->atualizadoEm();
            $vinculoMap = (new TurmaSigaaVinculo($this->db))->mapaPorChaveSigaa();
            foreach ($jsonSigaa->listarTurmas(true) as $ts) {
                $chave = $ts['chave'] ?? TurmaSigaaVinculo::chaveSigaa($ts['cod_curso'], $ts['serie'], '');
                $v = $vinculoMap[$chave] ?? null;
                // Só importa quem já tem turma EduCuidar vinculada
                if (empty($v['turma_id'])) {
                    continue;
                }
                $ts['vinculo'] = $v;
                $turmas_sigaa_import[] = $ts;
            }
        }

        // Prepare view data
        $data = [
            'page_title' => $is_desistentes_page ? 'Alunos desistentes' : 'Alunos',
            'is_desistentes_page' => $is_desistentes_page,
            'desistentes_param' => $desistentes_param,
            'success' => $this->getSuccess(),
            'error' => $this->getError(),
            'alunos' => $alunos,
            'cursos' => $cursos,
            'turmas_ano_corrente_lista' => $turmas_ano_corrente_lista,
            'turmas_filtradas' => $turmas_filtradas,
            'ano_corrente' => $ano_corrente,
            'filtro_curso' => $filtro_curso,
            'filtro_turma' => $filtro_turma,
            'filtro_nome' => $filtro_nome,
            'return_to' => $return_to,
            'aluno_edit' => $aluno_edit,
            'user' => $this->user,
            'alunos_limite_faltas' => $is_desistentes_page ? [] : (new FrequenciaDisciplina($this->db))->alunosNoLimite($ano_corrente),
            'turmas_sigaa_import' => $turmas_sigaa_import,
            'sigaa_json_atualizado' => $sigaa_json_atualizado,
        ];
        
        // Include header
        $page_title = $data['page_title'];
        require_once __DIR__ . '/../includes/header.php';
        
        // Render view
        $this->render('alunos/index', $data);
        
        // Include footer
        require_once __DIR__ . '/../includes/footer.php';
    }
    
    /**
     * Handle POST requests
     */
    private function handlePost() {
        // Only admin and nivel0 can create/update/delete alunos
        if (!$this->user->isAdmin() && !$this->user->isNivel0()) {
            $this->setError('Apenas administradores e usuários nível 0 podem criar, editar ou excluir alunos.');
            $this->redirect('alunos.php');
            return;
        }
        
        if (!isset($_POST['action'])) {
            return;
        }
        
        $action = $_POST['action'];
        
        if ($action == 'create') {
            $this->create();
        } elseif ($action == 'update' && isset($_POST['id'])) {
            $this->update();
        } elseif ($action == 'delete' && isset($_POST['id'])) {
            $this->delete();
        } elseif ($action == 'importar_sigaa') {
            $this->importarSigaa();
        }
    }

    /**
     * Cria no EduCuidar os alunos do JSON SIGAA de uma turma (curso+série) que ainda não existem.
     */
    private function importarSigaa() {
        if (!$this->user->isAdmin()) {
            $this->setError('Apenas administradores podem importar alunos do SIGAA.');
            $this->redirect('alunos.php');
            return;
        }

        $cod = trim((string) ($_POST['cod_curso'] ?? ''));
        $serie = (int) ($_POST['serie'] ?? 0);
        if ($cod === '' || $serie < 1) {
            $this->setError('Selecione a turma SIGAA (curso e série) para importar.');
            $this->redirect('alunos.php');
            return;
        }

        $json = new SigaaAlunosJson();
        if ($json->erro()) {
            $this->setError($json->erro());
            $this->redirect('alunos.php');
            return;
        }

        $vinculo = new TurmaSigaaVinculo($this->db);
        $v = $vinculo->porSigaa($cod, $serie, '');
        $turma_destino = $v && !empty($v['turma_id']) ? (int) $v['turma_id'] : 0;
        $turma_post = (int) ($_POST['turma_id'] ?? 0);
        if ($turma_post > 0 && $turma_destino > 0 && $turma_post === $turma_destino) {
            // ok — turma do formulário confere com o vínculo
        } elseif ($turma_destino < 1) {
            $this->setError('Essa turma SIGAA ainda não está vinculada a uma turma EduCuidar. Faça o mapeamento em Turmas SIGAA.');
            $this->redirect('alunos.php');
            return;
        }

        $candidatos = $json->alunosDaTurma($cod, $serie);
        if (empty($candidatos)) {
            $this->setError('Nenhum aluno encontrado no JSON para essa turma SIGAA.');
            $this->redirect('alunos.php');
            return;
        }

        $criados = 0;
        $vinculados = 0;
        $ja_existiam = 0;
        $falhas = 0;

        foreach ($candidatos as $dados) {
            $existente = $this->aluno->findByCpf($dados['cpf']);
            if ($existente) {
                $ja_existiam++;
                continue;
            }
            if (!$this->aluno->createBasicoSigaa($dados)) {
                $falhas++;
                continue;
            }
            $criados++;
            $aluno_id = (int) $this->aluno->id;
            if ($turma_destino > 0) {
                if ($this->aluno->adicionarTurmaAluno($aluno_id, $turma_destino)) {
                    $vinculados++;
                }
            }
        }

        $rotulo = trim((string) ($candidatos[0]['nome_curso'] ?? $cod)) . ' — ' . $serie . 'º';
        $msg = "Importação SIGAA ({$rotulo}): {$criados} aluno(s) novo(s)";
        if ($vinculados > 0) {
            $msg .= ", {$vinculados} vinculado(s) à turma";
        }
        $msg .= ", {$ja_existiam} já existiam no cadastro";
        if ($falhas > 0) {
            $msg .= ", {$falhas} falha(s)";
        }
        if ($json->atualizadoEm()) {
            $msg .= ' (JSON de ' . $json->atualizadoEm() . ')';
        }
        $this->setSuccess($msg);
        $this->redirect('alunos.php');
    }
    
    /**
     * Retorna a URL base para redirect após ação (lista normal ou desistentes).
     */
    private function getRedirectBase() {
        return !empty($_POST['desistentes']) ? 'alunos.php?desistentes=1' : 'alunos.php';
    }
    
    /**
     * Handle photo upload
     */
    private function uploadFoto($aluno_id = null) {
        if (!isset($_FILES['foto']) || $_FILES['foto']['error'] !== UPLOAD_ERR_OK) {
            return null;
        }
        
        $upload_dir = __DIR__ . '/../uploads/fotos/';
        if (!is_dir($upload_dir)) {
            if (!mkdir($upload_dir, 0755, true)) {
                error_log("Erro ao criar diretório de uploads: " . $upload_dir);
                return null;
            }
        }
        
        $file = $_FILES['foto'];
        $allowed_types = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif'];
        $max_size = 5 * 1024 * 1024; // 5MB
        
        if (!in_array($file['type'], $allowed_types)) {
            $this->setError('Tipo de arquivo não permitido. Use apenas imagens (JPG, PNG, GIF).');
            return null;
        }
        
        if ($file['size'] > $max_size) {
            $this->setError('Arquivo muito grande. Tamanho máximo: 5MB.');
            return null;
        }
        
        // Generate unique filename
        $extension = pathinfo($file['name'], PATHINFO_EXTENSION);
        $filename = 'aluno_' . ($aluno_id ?? time()) . '_' . uniqid() . '.' . $extension;
        $filepath = $upload_dir . $filename;
        
        if (move_uploaded_file($file['tmp_name'], $filepath)) {
            return 'uploads/fotos/' . $filename;
        }
        
        return null;
    }
    
    /**
     * Delete old photo if exists
     */
    private function deleteFoto($foto_path) {
        if (!empty($foto_path)) {
            $filepath = __DIR__ . '/../' . $foto_path;
            if (file_exists($filepath)) {
                @unlink($filepath);
            }
        }
    }
    
    /**
     * Create aluno
     */
    private function create() {
        $this->aluno->nome = $_POST['nome'] ?? '';
        $this->aluno->nome_social = $_POST['nome_social'] ?? '';
        $this->aluno->email = $_POST['email'] ?? '';
        $this->aluno->telefone_celular = $_POST['telefone_celular'] ?? '';
        $this->aluno->data_nascimento = $_POST['data_nascimento'] ?? '';
        $this->aluno->numero_matricula = $_POST['numero_matricula'] ?? '';
        $this->aluno->cpf = normalizeCpf($_POST['cpf'] ?? '');
        $this->aluno->endereco = $_POST['endereco'] ?? '';
        $this->aluno->pessoa_referencia = $_POST['pessoa_referencia'] ?? '';
        $this->aluno->telefone_pessoa_referencia = $_POST['telefone_pessoa_referencia'] ?? '';
        $this->aluno->rede_atendimento = $_POST['rede_atendimento'] ?? '';
        $this->aluno->auxilio_estudantil = isset($_POST['auxilio_estudantil']) ? ($_POST['auxilio_estudantil'] == '1') : false;
        $this->aluno->nee = $_POST['nee'] ?? '';
        $this->aluno->indigena = isset($_POST['indigena']) ? ($_POST['indigena'] == '1') : false;
        $this->aluno->pei = isset($_POST['pei']) ? ($_POST['pei'] == '1') : false;
        $this->aluno->profissionais_referencia = $_POST['profissionais_referencia'] ?? '';
        $this->aluno->outras_observacoes = $_POST['outras_observacoes'] ?? '';
        if ($this->user->isNivel0()) {
            $this->aluno->identidade_genero = $_POST['identidade_genero'] ?? '';
            $this->aluno->grupo_familiar = $_POST['grupo_familiar'] ?? '';
            $this->aluno->guarda_legal = $_POST['guarda_legal'] ?? '';
            $this->aluno->escolaridade_pais_responsaveis = $_POST['escolaridade_pais_responsaveis'] ?? '';
            $this->aluno->necessidade_mudanca = $_POST['necessidade_mudanca'] ?? '';
            $this->aluno->meio_transporte = $_POST['meio_transporte'] ?? '';
            $this->aluno->razao_escolha_ifrs = $_POST['razao_escolha_ifrs'] ?? '';
            $this->aluno->expectativa_estudante_familia = $_POST['expectativa_estudante_familia'] ?? '';
            $this->aluno->conhecimento_curso_tecnico = $_POST['conhecimento_curso_tecnico'] ?? '';
            $this->aluno->rede_atendimento_familia = $_POST['rede_atendimento_familia'] ?? '';
            $this->aluno->estabelecimento_ensino_fundamental = $_POST['estabelecimento_ensino_fundamental'] ?? '';
            $this->aluno->monitoria_atendimento_reprovacao_fundamental = $_POST['monitoria_atendimento_reprovacao_fundamental'] ?? '';
            $this->aluno->deficiencia_necessidade_especifica = $_POST['deficiencia_necessidade_especifica'] ?? '';
            $this->aluno->necessidade_adequacao_aprendizagem = $_POST['necessidade_adequacao_aprendizagem'] ?? '';
            $this->aluno->medidas_disciplinares = $_POST['medidas_disciplinares'] ?? '';
            $this->aluno->bullying = $_POST['bullying'] ?? '';
            $this->aluno->maiores_dificuldades = $_POST['maiores_dificuldades'] ?? '';
            $this->aluno->acesso_internet_casa = $_POST['acesso_internet_casa'] ?? '';
            $this->aluno->local_estudo = $_POST['local_estudo'] ?? '';
            $this->aluno->rotina_estudo_casa = $_POST['rotina_estudo_casa'] ?? '';
            $this->aluno->habito_leitura = $_POST['habito_leitura'] ?? '';
            $this->aluno->atividades_extracurriculares = $_POST['atividades_extracurriculares'] ?? '';
            $this->aluno->acompanhamento_tratamento_especializado = $_POST['acompanhamento_tratamento_especializado'] ?? '';
            $this->aluno->alergias = $_POST['alergias'] ?? '';
            $this->aluno->medicacao_uso_continuo = $_POST['medicacao_uso_continuo'] ?? '';
            $this->aluno->situacao_marcante_vida = $_POST['situacao_marcante_vida'] ?? '';
            $this->aluno->auxilios_direitos_estudantis = $_POST['auxilios_direitos_estudantis'] ?? '';
            $this->aluno->observacoes_assistencia_estudantil = $_POST['observacoes_assistencia_estudantil'] ?? '';
        } else {
            $this->aluno->identidade_genero = null;
            $this->aluno->grupo_familiar = null;
            $this->aluno->guarda_legal = null;
            $this->aluno->escolaridade_pais_responsaveis = null;
            $this->aluno->necessidade_mudanca = null;
            $this->aluno->meio_transporte = null;
            $this->aluno->razao_escolha_ifrs = null;
            $this->aluno->expectativa_estudante_familia = null;
            $this->aluno->conhecimento_curso_tecnico = null;
            $this->aluno->rede_atendimento_familia = null;
            $this->aluno->estabelecimento_ensino_fundamental = null;
            $this->aluno->monitoria_atendimento_reprovacao_fundamental = null;
            $this->aluno->deficiencia_necessidade_especifica = null;
            $this->aluno->necessidade_adequacao_aprendizagem = null;
            $this->aluno->medidas_disciplinares = null;
            $this->aluno->bullying = null;
            $this->aluno->maiores_dificuldades = null;
            $this->aluno->acesso_internet_casa = null;
            $this->aluno->local_estudo = null;
            $this->aluno->rotina_estudo_casa = null;
            $this->aluno->habito_leitura = null;
            $this->aluno->atividades_extracurriculares = null;
            $this->aluno->acompanhamento_tratamento_especializado = null;
            $this->aluno->alergias = null;
            $this->aluno->medicacao_uso_continuo = null;
            $this->aluno->situacao_marcante_vida = null;
            $this->aluno->auxilios_direitos_estudantis = null;
            $this->aluno->observacoes_assistencia_estudantil = null;
        }
        $this->aluno->desistente = isset($_POST['desistente']) && $_POST['desistente'] == '1';
        
        if (empty($this->aluno->nome)) {
            $this->setError('Por favor, preencha o nome do aluno!');
            $this->redirect($this->getRedirectBase());
            return;
        }
        if (!empty($this->aluno->telefone_pessoa_referencia) && strlen($this->aluno->telefone_pessoa_referencia) > 100) {
            $this->setError('Telefone da pessoa de referência muito longo (máx. 100 caracteres).');
            $this->redirect($this->getRedirectBase());
            return;
        }
        
        try {
            // Upload foto antes de criar o aluno
            $foto_path = $this->uploadFoto();
            if ($foto_path === null && isset($_FILES['foto']) && $_FILES['foto']['error'] !== UPLOAD_ERR_NO_FILE) {
                // Se houve erro no upload e não foi "arquivo não enviado", já foi setado o erro
                $this->redirect($this->getRedirectBase());
                return;
            }
            $this->aluno->foto = $foto_path;
            
            if ($this->aluno->create()) {
                $this->setSuccess('Aluno criado com sucesso!');
                $base = $this->getRedirectBase();
                $this->redirect($base . (strpos($base, '?') !== false ? '&' : '?') . 'success=created');
            } else {
                // Se falhou ao criar, deletar foto enviada
                if ($foto_path) {
                    $this->deleteFoto($foto_path);
                }
                $errorInfo = $this->db->errorInfo();
                $errorMsg = 'Erro ao criar aluno.';
                if (!empty($errorInfo[2])) {
                    $errorMsg .= ' Detalhes: ' . $errorInfo[2];
                }
                $this->setError($errorMsg);
                $this->redirect($this->getRedirectBase());
            }
        } catch (PDOException $e) {
            // Se falhou, deletar foto enviada
            if (isset($foto_path) && $foto_path) {
                $this->deleteFoto($foto_path);
            }
            $this->setError('Erro ao criar aluno: ' . $e->getMessage());
            error_log("PDO Error ao criar aluno: " . $e->getMessage());
            $this->redirect($this->getRedirectBase());
        } catch (Exception $e) {
            // Se falhou, deletar foto enviada
            if (isset($foto_path) && $foto_path) {
                $this->deleteFoto($foto_path);
            }
            $this->setError('Erro ao criar aluno: ' . $e->getMessage());
            error_log("Error ao criar aluno: " . $e->getMessage());
            $this->redirect($this->getRedirectBase());
        }
    }
    
    /**
     * Update aluno
     */
    private function update() {
        $return_to = $_POST['return_to'] ?? '';
        $return_to = trim($return_to);
        if ($return_to !== '') {
            if (preg_match('/[\r\n]/', $return_to) || strpos($return_to, '://') !== false || strpos($return_to, '//') === 0) {
                $return_to = '';
            }
        }

        $this->aluno->id = $_POST['id'];
        $this->aluno->nome = $_POST['nome'] ?? '';
        $this->aluno->nome_social = $_POST['nome_social'] ?? '';
        $this->aluno->email = $_POST['email'] ?? '';
        $this->aluno->telefone_celular = $_POST['telefone_celular'] ?? '';
        $this->aluno->data_nascimento = $_POST['data_nascimento'] ?? '';
        $this->aluno->numero_matricula = $_POST['numero_matricula'] ?? '';
        $this->aluno->cpf = normalizeCpf($_POST['cpf'] ?? '');
        $this->aluno->endereco = $_POST['endereco'] ?? '';
        $this->aluno->pessoa_referencia = $_POST['pessoa_referencia'] ?? '';
        $this->aluno->telefone_pessoa_referencia = $_POST['telefone_pessoa_referencia'] ?? '';
        $this->aluno->rede_atendimento = $_POST['rede_atendimento'] ?? '';
        $this->aluno->auxilio_estudantil = isset($_POST['auxilio_estudantil']) ? ($_POST['auxilio_estudantil'] == '1') : false;
        $this->aluno->nee = $_POST['nee'] ?? '';
        $this->aluno->indigena = isset($_POST['indigena']) ? ($_POST['indigena'] == '1') : false;
        $this->aluno->pei = isset($_POST['pei']) ? ($_POST['pei'] == '1') : false;
        $this->aluno->profissionais_referencia = $_POST['profissionais_referencia'] ?? '';
        $this->aluno->outras_observacoes = $_POST['outras_observacoes'] ?? '';
        $this->aluno->desistente = isset($_POST['desistente']) && $_POST['desistente'] == '1';
        
        if (empty($this->aluno->nome)) {
            $this->setError('Por favor, preencha o nome do aluno!');
            $this->redirect($return_to !== '' ? $return_to : $this->getRedirectBase());
            return;
        }
        if (!empty($this->aluno->telefone_pessoa_referencia) && strlen($this->aluno->telefone_pessoa_referencia) > 100) {
            $this->setError('Telefone da pessoa de referência muito longo (máx. 100 caracteres).');
            $this->redirect($return_to !== '' ? $return_to : $this->getRedirectBase());
            return;
        }
        
        $is_assistencia = $this->user->isNivel0();

        // Get current aluno data to check for existing photo
        $aluno_atual = $this->aluno->getById($this->aluno->id);
        $foto_antiga = $aluno_atual['foto'] ?? null;

        if ($is_assistencia) {
            $this->aluno->identidade_genero = $_POST['identidade_genero'] ?? '';
            $this->aluno->grupo_familiar = $_POST['grupo_familiar'] ?? '';
            $this->aluno->guarda_legal = $_POST['guarda_legal'] ?? '';
            $this->aluno->escolaridade_pais_responsaveis = $_POST['escolaridade_pais_responsaveis'] ?? '';
            $this->aluno->necessidade_mudanca = $_POST['necessidade_mudanca'] ?? '';
            $this->aluno->meio_transporte = $_POST['meio_transporte'] ?? '';
            $this->aluno->razao_escolha_ifrs = $_POST['razao_escolha_ifrs'] ?? '';
            $this->aluno->expectativa_estudante_familia = $_POST['expectativa_estudante_familia'] ?? '';
            $this->aluno->conhecimento_curso_tecnico = $_POST['conhecimento_curso_tecnico'] ?? '';
            $this->aluno->rede_atendimento_familia = $_POST['rede_atendimento_familia'] ?? '';
            $this->aluno->estabelecimento_ensino_fundamental = $_POST['estabelecimento_ensino_fundamental'] ?? '';
            $this->aluno->monitoria_atendimento_reprovacao_fundamental = $_POST['monitoria_atendimento_reprovacao_fundamental'] ?? '';
            $this->aluno->deficiencia_necessidade_especifica = $_POST['deficiencia_necessidade_especifica'] ?? '';
            $this->aluno->necessidade_adequacao_aprendizagem = $_POST['necessidade_adequacao_aprendizagem'] ?? '';
            $this->aluno->medidas_disciplinares = $_POST['medidas_disciplinares'] ?? '';
            $this->aluno->bullying = $_POST['bullying'] ?? '';
            $this->aluno->maiores_dificuldades = $_POST['maiores_dificuldades'] ?? '';
            $this->aluno->acesso_internet_casa = $_POST['acesso_internet_casa'] ?? '';
            $this->aluno->local_estudo = $_POST['local_estudo'] ?? '';
            $this->aluno->rotina_estudo_casa = $_POST['rotina_estudo_casa'] ?? '';
            $this->aluno->habito_leitura = $_POST['habito_leitura'] ?? '';
            $this->aluno->atividades_extracurriculares = $_POST['atividades_extracurriculares'] ?? '';
            $this->aluno->acompanhamento_tratamento_especializado = $_POST['acompanhamento_tratamento_especializado'] ?? '';
            $this->aluno->alergias = $_POST['alergias'] ?? '';
            $this->aluno->medicacao_uso_continuo = $_POST['medicacao_uso_continuo'] ?? '';
            $this->aluno->situacao_marcante_vida = $_POST['situacao_marcante_vida'] ?? '';
            $this->aluno->auxilios_direitos_estudantis = $_POST['auxilios_direitos_estudantis'] ?? '';
            $this->aluno->observacoes_assistencia_estudantil = $_POST['observacoes_assistencia_estudantil'] ?? '';
        } else {
            $this->aluno->identidade_genero = $aluno_atual['identidade_genero'] ?? null;
            $this->aluno->grupo_familiar = $aluno_atual['grupo_familiar'] ?? null;
            $this->aluno->guarda_legal = $aluno_atual['guarda_legal'] ?? null;
            $this->aluno->escolaridade_pais_responsaveis = $aluno_atual['escolaridade_pais_responsaveis'] ?? null;
            $this->aluno->necessidade_mudanca = $aluno_atual['necessidade_mudanca'] ?? null;
            $this->aluno->meio_transporte = $aluno_atual['meio_transporte'] ?? null;
            $this->aluno->razao_escolha_ifrs = $aluno_atual['razao_escolha_ifrs'] ?? null;
            $this->aluno->expectativa_estudante_familia = $aluno_atual['expectativa_estudante_familia'] ?? null;
            $this->aluno->conhecimento_curso_tecnico = $aluno_atual['conhecimento_curso_tecnico'] ?? null;
            $this->aluno->rede_atendimento_familia = $aluno_atual['rede_atendimento_familia'] ?? null;
            $this->aluno->estabelecimento_ensino_fundamental = $aluno_atual['estabelecimento_ensino_fundamental'] ?? null;
            $this->aluno->monitoria_atendimento_reprovacao_fundamental = $aluno_atual['monitoria_atendimento_reprovacao_fundamental'] ?? null;
            $this->aluno->deficiencia_necessidade_especifica = $aluno_atual['deficiencia_necessidade_especifica'] ?? null;
            $this->aluno->necessidade_adequacao_aprendizagem = $aluno_atual['necessidade_adequacao_aprendizagem'] ?? null;
            $this->aluno->medidas_disciplinares = $aluno_atual['medidas_disciplinares'] ?? null;
            $this->aluno->bullying = $aluno_atual['bullying'] ?? null;
            $this->aluno->maiores_dificuldades = $aluno_atual['maiores_dificuldades'] ?? null;
            $this->aluno->acesso_internet_casa = $aluno_atual['acesso_internet_casa'] ?? null;
            $this->aluno->local_estudo = $aluno_atual['local_estudo'] ?? null;
            $this->aluno->rotina_estudo_casa = $aluno_atual['rotina_estudo_casa'] ?? null;
            $this->aluno->habito_leitura = $aluno_atual['habito_leitura'] ?? null;
            $this->aluno->atividades_extracurriculares = $aluno_atual['atividades_extracurriculares'] ?? null;
            $this->aluno->acompanhamento_tratamento_especializado = $aluno_atual['acompanhamento_tratamento_especializado'] ?? null;
            $this->aluno->alergias = $aluno_atual['alergias'] ?? null;
            $this->aluno->medicacao_uso_continuo = $aluno_atual['medicacao_uso_continuo'] ?? null;
            $this->aluno->situacao_marcante_vida = $aluno_atual['situacao_marcante_vida'] ?? null;
            $this->aluno->auxilios_direitos_estudantis = $aluno_atual['auxilios_direitos_estudantis'] ?? null;
            $this->aluno->observacoes_assistencia_estudantil = $aluno_atual['observacoes_assistencia_estudantil'] ?? null;
        }
        
        // Handle photo upload
        $foto_path = $this->uploadFoto($this->aluno->id);
        if ($foto_path === null && isset($_FILES['foto']) && $_FILES['foto']['error'] !== UPLOAD_ERR_NO_FILE) {
            // Se houve erro no upload e não foi "arquivo não enviado", já foi setado o erro
            $this->redirect($return_to !== '' ? $return_to : $this->getRedirectBase());
            return;
        }
        
        // Se nova foto foi enviada, usar ela; senão, manter a antiga
        if ($foto_path) {
            $this->aluno->foto = $foto_path;
            // Delete old photo if exists
            if ($foto_antiga) {
                $this->deleteFoto($foto_antiga);
            }
        } else {
            // Keep existing photo
            $this->aluno->foto = $foto_antiga;
        }
        
        // Check if user wants to delete photo
        if (isset($_POST['remover_foto']) && $_POST['remover_foto'] == '1') {
            if ($foto_antiga) {
                $this->deleteFoto($foto_antiga);
            }
            $this->aluno->foto = null;
        }
        
        if ($this->aluno->update()) {
            $this->setSuccess('Aluno atualizado com sucesso!');
            $target = $return_to !== '' ? $return_to : $this->getRedirectBase();
            $this->redirect($target . (strpos($target, '?') !== false ? '&' : '?') . 'success=updated');
        } else {
            // Se falhou ao atualizar, deletar nova foto se foi enviada
            if ($foto_path && $foto_path !== $foto_antiga) {
                $this->deleteFoto($foto_path);
            }
            $this->setError('Erro ao atualizar aluno.');
            $this->redirect($return_to !== '' ? $return_to : $this->getRedirectBase());
        }
    }
    
    /**
     * Delete aluno
     */
    private function delete() {
        $this->aluno->id = $_POST['id'];
        
        // Get aluno data to delete photo
        $aluno_data = $this->aluno->getById($this->aluno->id);
        if ($aluno_data && !empty($aluno_data['foto'])) {
            $this->deleteFoto($aluno_data['foto']);
        }
        
        if ($this->aluno->delete()) {
            $this->setSuccess('Aluno excluído com sucesso!');
            $base = $this->getRedirectBase();
            $this->redirect($base . (strpos($base, '?') !== false ? '&' : '?') . 'success=deleted');
        } else {
            $this->setError('Erro ao excluir aluno.');
            $this->redirect($this->getRedirectBase());
        }
    }
}

