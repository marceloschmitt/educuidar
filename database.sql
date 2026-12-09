-- Database schema for IFRS Control System
-- Improved version with better indexes, constraints, and audit fields

CREATE DATABASE IF NOT EXISTS educuidar CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE educuidar;

-- Cursos table
CREATE TABLE IF NOT EXISTS cursos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(200) NOT NULL,
    ativo TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_nome (nome),
    INDEX idx_ativo (ativo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Turmas table
CREATE TABLE IF NOT EXISTS turmas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    curso_id INT NOT NULL,
    ano_civil INT NOT NULL CHECK (ano_civil >= 2000 AND ano_civil <= 2100),
    ano_curso TINYINT NOT NULL CHECK (ano_curso IN (1, 2, 3)),
    ativo TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE,
    UNIQUE KEY unique_turma (curso_id, ano_civil, ano_curso),
    INDEX idx_curso (curso_id),
    INDEX idx_ano_civil (ano_civil),
    INDEX idx_ano_curso (ano_curso),
    INDEX idx_ativo (ativo),
    INDEX idx_curso_ano (curso_id, ano_civil)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Configurações do sistema
CREATE TABLE IF NOT EXISTS configuracoes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    chave VARCHAR(50) UNIQUE NOT NULL,
    valor VARCHAR(500) NOT NULL,
    descricao TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_chave (chave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Inserir configurações iniciais
INSERT INTO configuracoes (chave, valor, descricao) VALUES
('ano_corrente', YEAR(CURDATE()), 'Ano civil corrente para controle de eventos'),
('sistema_instalado', '0', 'Indica se o sistema foi instalado e configurado (0 = não instalado, 1 = instalado)');

-- Alunos table
CREATE TABLE IF NOT EXISTS alunos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(200) NOT NULL,
    nome_social VARCHAR(200) NULL,
    email VARCHAR(100) NULL,
    telefone_celular VARCHAR(20) NULL,
    data_nascimento DATE NULL,
    numero_matricula VARCHAR(50) NULL,
    cpf VARCHAR(14) NULL,
    endereco TEXT NULL,
    foto VARCHAR(255) NULL,
    pessoa_referencia VARCHAR(200) NULL,
    telefone_pessoa_referencia VARCHAR(100) NULL,
    rede_atendimento TEXT NULL,
    auxilio_estudantil TINYINT(1) DEFAULT 0,
    nee TEXT NULL,
    indigena TINYINT(1) DEFAULT 0,
    pei TINYINT(1) DEFAULT 0,
    profissionais_referencia TEXT NULL,
    outras_observacoes TEXT NULL,
    identidade_genero TEXT NULL,
    grupo_familiar TEXT NULL,
    guarda_legal TEXT NULL,
    escolaridade_pais_responsaveis TEXT NULL,
    necessidade_mudanca TEXT NULL,
    meio_transporte TEXT NULL,
    razao_escolha_ifrs TEXT NULL,
    expectativa_estudante_familia TEXT NULL,
    conhecimento_curso_tecnico TEXT NULL,
    rede_atendimento_familia TEXT NULL,
    estabelecimento_ensino_fundamental TEXT NULL,
    monitoria_atendimento_reprovacao_fundamental TEXT NULL,
    deficiencia_necessidade_especifica TEXT NULL,
    necessidade_adequacao_aprendizagem TEXT NULL,
    medidas_disciplinares TEXT NULL,
    bullying TEXT NULL,
    maiores_dificuldades TEXT NULL,
    acesso_internet_casa TEXT NULL,
    local_estudo TEXT NULL,
    rotina_estudo_casa TEXT NULL,
    habito_leitura TEXT NULL,
    atividades_extracurriculares TEXT NULL,
    acompanhamento_tratamento_especializado TEXT NULL,
    alergias TEXT NULL,
    medicacao_uso_continuo TEXT NULL,
    situacao_marcante_vida TEXT NULL,
    auxilios_direitos_estudantis TEXT NULL,
    observacoes_assistencia_estudantil TEXT NULL,
    desistente TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_nome (nome),
    INDEX idx_email (email),
    INDEX idx_nome_email (nome, email),
    INDEX idx_numero_matricula (numero_matricula),
    INDEX idx_cpf (cpf),
    INDEX idx_desistente (desistente)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Users table
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    password VARCHAR(255) NULL,
    full_name VARCHAR(200) NOT NULL,
    cpf VARCHAR(14) NULL,
    auth_type ENUM('local', 'ldap') NOT NULL DEFAULT 'local',
    ativo TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_username (username),
    INDEX idx_email (email),
    INDEX idx_cpf (cpf),
    INDEX idx_auth_type (auth_type),
    INDEX idx_ativo (ativo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- User Types table
CREATE TABLE IF NOT EXISTS user_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(100) NOT NULL,
    nivel ENUM('administrador', 'nivel0', 'nivel1', 'nivel2') NOT NULL DEFAULT 'nivel0',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY unique_nome (nome),
    INDEX idx_nivel (nivel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- User x User Types relationship table
CREATE TABLE IF NOT EXISTS user_user_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    user_type_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY unique_user_type (user_id),
    INDEX idx_user (user_id),
    INDEX idx_user_type (user_type_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (user_type_id) REFERENCES user_types(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Coordenadores de curso (many-to-many users x cursos)
CREATE TABLE IF NOT EXISTS user_cursos_coordenacao (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    curso_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY unique_user_curso (user_id, curso_id),
    INDEX idx_user (user_id),
    INDEX idx_curso (curso_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO user_types (nome, nivel) VALUES
('Administrador', 'administrador'),
('Professor', 'nivel0'),
('Nível 1', 'nivel1'),
('Nível 2', 'nivel2'),
('Assistência Estudantil', 'nivel0'),
('NAPNE', 'nivel0')
ON DUPLICATE KEY UPDATE nivel = VALUES(nivel);

-- Create initial admin user (password will be set on first login)
INSERT INTO users (username, email, password, full_name, auth_type) VALUES
('admin', 'admin@educuidar.local', NULL, 'Administrador', 'local');

INSERT INTO user_user_types (user_id, user_type_id)
SELECT u.id, ut.id
FROM users u
INNER JOIN user_types ut ON ut.nome = 'Administrador'
WHERE u.username = 'admin'
ON DUPLICATE KEY UPDATE user_type_id = VALUES(user_type_id);

-- Aluno-Turma relationship table (many-to-many)
CREATE TABLE IF NOT EXISTS aluno_turmas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    aluno_id INT NOT NULL,
    turma_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (turma_id) REFERENCES turmas(id) ON DELETE CASCADE,
    UNIQUE KEY unique_aluno_turma (aluno_id, turma_id),
    INDEX idx_aluno (aluno_id),
    INDEX idx_turma (turma_id),
    INDEX idx_aluno_turma (aluno_id, turma_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tipos de Eventos table
CREATE TABLE IF NOT EXISTS tipos_eventos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(100) NOT NULL,
    cor VARCHAR(20) DEFAULT 'secondary',
    gera_prontuario TINYINT(1) DEFAULT 0,
    prontuario_user_type_id INT NULL,
    ativo TINYINT(1) DEFAULT 1,
    visivel_responsaveis TINYINT(1) DEFAULT 0,
    observacoes_visiveis_responsaveis TINYINT(1) DEFAULT 0,
    notificar_email_responsaveis TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ativo (ativo),
    INDEX idx_visivel_responsaveis (visivel_responsaveis),
    INDEX idx_notificar_email_responsaveis (notificar_email_responsaveis),
    INDEX idx_nome (nome),
    INDEX idx_prontuario_user_type (prontuario_user_type_id),
    FOREIGN KEY (prontuario_user_type_id) REFERENCES user_types(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Events table
CREATE TABLE IF NOT EXISTS eventos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    aluno_id INT NOT NULL,
    turma_id INT NULL,
    tipo_evento_id INT NOT NULL,
    data_evento DATE NOT NULL,
    hora_evento TIME NULL,
    observacoes TEXT NULL,
    prontuario TEXT NULL,
    registrado_por INT NOT NULL,
    sem_notificacao TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (turma_id) REFERENCES turmas(id) ON DELETE SET NULL,
    FOREIGN KEY (tipo_evento_id) REFERENCES tipos_eventos(id) ON DELETE RESTRICT,
    FOREIGN KEY (registrado_por) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_aluno (aluno_id),
    INDEX idx_turma (turma_id),
    INDEX idx_tipo (tipo_evento_id),
    INDEX idx_data (data_evento),
    INDEX idx_registrado_por (registrado_por),
    -- Composite indexes for common queries
    INDEX idx_aluno_data (aluno_id, data_evento),
    INDEX idx_turma_data (turma_id, data_evento),
    INDEX idx_registrado_data (registrado_por, data_evento),
    INDEX idx_data_tipo (data_evento, tipo_evento_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Anexos de Eventos
CREATE TABLE IF NOT EXISTS eventos_anexos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    evento_id INT NOT NULL,
    nome_original VARCHAR(255) NOT NULL,
    caminho VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NULL,
    tamanho INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (evento_id) REFERENCES eventos(id) ON DELETE CASCADE,
    INDEX idx_evento (evento_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Insert default event types
INSERT INTO tipos_eventos (nome, cor, ativo) VALUES
('Entrada atrasada (1º período)', 'danger', 1),
('Ausência da aula', 'danger', 1),
('Atendimento (outro)', 'warning', 1),
('Ausência de atendimento no NAPNE', 'danger', 1),
('Atendimento na CAE', 'warning', 1),
('Entrada atrasada autorizada', 'info', 1),
('Saída antecipada autorizada', 'info', 1),
('Saída antecipada', 'danger', 1),
('Entrada atrasada (após recreio)', 'danger', 1),
('Atendimento no NAPNE', 'primary', 1),
('Ausência na aula estando no campus', 'danger', 1),
('Falta (registro automático)', 'danger', 0);

-- Regras de alerta (configuráveis)
CREATE TABLE IF NOT EXISTS alertas_regras (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(150) NOT NULL,
    descricao TEXT NULL,
    tipo_criterio ENUM('dias_consecutivos', 'intervalo_dias', 'mesmo_dia', 'faltas_todas_disciplinas') NOT NULL,
    quantidade INT NOT NULL,
    intervalo_dias INT NULL,
    ignorar_domingos TINYINT(1) DEFAULT 1,
    ignorar_sabados TINYINT(1) DEFAULT 0,
    ativo TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ativo (ativo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alertas_regras_tipos_evento (
    id INT AUTO_INCREMENT PRIMARY KEY,
    regra_id INT NOT NULL,
    tipo_evento_id INT NOT NULL,
    UNIQUE KEY unique_regra_tipo (regra_id, tipo_evento_id),
    INDEX idx_regra (regra_id),
    INDEX idx_tipo (tipo_evento_id),
    FOREIGN KEY (regra_id) REFERENCES alertas_regras(id) ON DELETE CASCADE,
    FOREIGN KEY (tipo_evento_id) REFERENCES tipos_eventos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alertas_gerados (
    id INT AUTO_INCREMENT PRIMARY KEY,
    aluno_id INT NOT NULL,
    regra_id INT NOT NULL,
    data_inicio DATE NULL,
    data_fim DATE NULL,
    quantidade_contada INT NOT NULL,
    detalhe JSON NULL,
    notificado_em TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (regra_id) REFERENCES alertas_regras(id) ON DELETE CASCADE,
    INDEX idx_aluno_regra (aluno_id, regra_id),
    INDEX idx_notificado (notificado_em),
    INDEX idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migração (banco já existente): execute no MySQL:
-- ALTER TABLE alunos ADD COLUMN cpf VARCHAR(14) NULL AFTER numero_matricula;
-- ALTER TABLE alunos ADD INDEX idx_cpf (cpf);
-- INSERT INTO tipos_eventos (nome, cor, ativo)
-- SELECT 'Falta (registro automático)', 'danger', 1
-- FROM DUAL
-- WHERE NOT EXISTS (
--     SELECT 1 FROM tipos_eventos WHERE nome = 'Falta (registro automático)'
-- );
-- ALTER TABLE alunos ADD COLUMN desistente TINYINT(1) DEFAULT 0 AFTER auxilios_direitos_estudantis;
-- ALTER TABLE alunos ADD INDEX idx_desistente (desistente);
-- ALTER TABLE alunos ADD COLUMN observacoes_assistencia_estudantil TEXT NULL AFTER auxilios_direitos_estudantis;
-- CREATE TABLE IF NOT EXISTS user_cursos_coordenacao (
--     id INT AUTO_INCREMENT PRIMARY KEY,
--     user_id INT NOT NULL,
--     curso_id INT NOT NULL,
--     created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
--     UNIQUE KEY unique_user_curso (user_id, curso_id),
--     INDEX idx_user (user_id),
--     INDEX idx_curso (curso_id),
--     FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
--     FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE CASCADE
-- ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- CREATE TABLE IF NOT EXISTS alertas_regras (
--     id INT AUTO_INCREMENT PRIMARY KEY,
--     nome VARCHAR(150) NOT NULL,
--     descricao TEXT NULL,
--     tipo_criterio ENUM('dias_consecutivos', 'intervalo_dias', 'mesmo_dia', 'faltas_todas_disciplinas') NOT NULL,
--     quantidade INT NOT NULL,
--     intervalo_dias INT NULL,
--     ignorar_domingos TINYINT(1) DEFAULT 1,
--     ignorar_sabados TINYINT(1) DEFAULT 0,
--     ativo TINYINT(1) DEFAULT 1,
--     created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
--     updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
--     INDEX idx_ativo (ativo)
-- ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- CREATE TABLE IF NOT EXISTS alertas_regras_tipos_evento (
--     id INT AUTO_INCREMENT PRIMARY KEY,
--     regra_id INT NOT NULL,
--     tipo_evento_id INT NOT NULL,
--     UNIQUE KEY unique_regra_tipo (regra_id, tipo_evento_id),
--     INDEX idx_regra (regra_id),
--     INDEX idx_tipo (tipo_evento_id),
--     FOREIGN KEY (regra_id) REFERENCES alertas_regras(id) ON DELETE CASCADE,
--     FOREIGN KEY (tipo_evento_id) REFERENCES tipos_eventos(id) ON DELETE CASCADE
-- ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- ALTER TABLE alertas_gerados ADD COLUMN notificado_em TIMESTAMP NULL AFTER detalhe;
-- ALTER TABLE alertas_gerados ADD INDEX idx_notificado (notificado_em);
-- (Opcional) marcar alertas antigos como já visualizados, para o popup não listar o histórico de uma vez:
-- UPDATE alertas_gerados SET notificado_em = created_at WHERE notificado_em IS NULL;

-- Responsáveis (portal separado)
CREATE TABLE IF NOT EXISTS responsaveis (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(200) NOT NULL,
    cpf VARCHAR(11) NOT NULL,
    email VARCHAR(100) NOT NULL,
    password VARCHAR(255) NOT NULL,
    reset_token_hash VARCHAR(64) NULL DEFAULT NULL,
    reset_token_expires DATETIME NULL DEFAULT NULL,
    ativo TINYINT(1) DEFAULT 0,
    status ENUM('pendente', 'aprovado', 'rejeitado', 'suspendido') NOT NULL DEFAULT 'pendente',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY unique_cpf (cpf),
    UNIQUE KEY unique_email (email),
    INDEX idx_status (status),
    INDEX idx_ativo (ativo),
    INDEX idx_reset_token_hash (reset_token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS responsavel_alunos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    responsavel_id INT NOT NULL,
    aluno_id INT NOT NULL,
    parentesco VARCHAR(50) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY unique_responsavel_aluno (responsavel_id, aluno_id),
    INDEX idx_responsavel (responsavel_id),
    INDEX idx_aluno (aluno_id),
    FOREIGN KEY (responsavel_id) REFERENCES responsaveis(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO configuracoes (chave, valor, descricao)
VALUES ('cadastro_responsaveis_habilitado', '0', 'Permite cadastro público de responsáveis (1=aberto, 0=fechado)')
ON DUPLICATE KEY UPDATE chave = chave;

CREATE TABLE IF NOT EXISTS autorizacoes_responsavel (
    id INT AUTO_INCREMENT PRIMARY KEY,
    responsavel_id INT NULL,
    origem ENUM('portal', 'escola') NOT NULL DEFAULT 'portal',
    aluno_id INT NOT NULL,
    tipo ENUM('entrada_fora_horario', 'saida_fora_horario') NOT NULL,
    data_autorizacao DATE NOT NULL,
    hora TIME NOT NULL,
    justificativa TEXT NOT NULL,
    autorizado_por_nome VARCHAR(200) NULL,
    meio_autorizacao VARCHAR(50) NULL,
    registrado_por INT NULL,
    status ENUM('pendente', 'ocorrido', 'nao_ocorrido') NOT NULL DEFAULT 'pendente',
    confirmado_por INT NULL,
    confirmado_em TIMESTAMP NULL,
    evento_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_aluno (aluno_id),
    INDEX idx_responsavel (responsavel_id),
    INDEX idx_origem (origem),
    INDEX idx_registrado_por (registrado_por),
    INDEX idx_data (data_autorizacao),
    INDEX idx_status (status),
    INDEX idx_tipo (tipo),
    INDEX idx_evento (evento_id),
    FOREIGN KEY (responsavel_id) REFERENCES responsaveis(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (registrado_por) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (confirmado_por) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (evento_id) REFERENCES eventos(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Resumos diários por e-mail (após 19:30)
CREATE TABLE IF NOT EXISTS email_resumo_responsavel (
    id INT AUTO_INCREMENT PRIMARY KEY,
    responsavel_id INT NOT NULL,
    data_ref DATE NOT NULL,
    email VARCHAR(100) NOT NULL,
    total_eventos INT NOT NULL DEFAULT 0,
    enviado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY unique_responsavel_data (responsavel_id, data_ref),
    INDEX idx_data_ref (data_ref),
    FOREIGN KEY (responsavel_id) REFERENCES responsaveis(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_resumo_coordenador (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    data_ref DATE NOT NULL,
    email VARCHAR(100) NOT NULL,
    total_eventos INT NOT NULL DEFAULT 0,
    enviado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY unique_user_data (user_id, data_ref),
    INDEX idx_data_ref (data_ref),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Frequência por aluno e disciplina vinda do SIGAA (atualizada a cada coleta)
CREATE TABLE IF NOT EXISTS frequencia_disciplina (
    id INT AUTO_INCREMENT PRIMARY KEY,
    aluno_id INT NOT NULL,
    ano INT NOT NULL,
    cod_disciplina VARCHAR(50) NOT NULL,
    disciplina_nome VARCHAR(255) NOT NULL,
    carga_horaria INT NULL,
    aulas INT NOT NULL DEFAULT 0,
    faltas INT NOT NULL DEFAULT 0,
    presencas INT NOT NULL DEFAULT 0,
    percentual_frequencia DECIMAL(5,2) NULL,
    ultima_aula DATE NULL,
    atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY unique_aluno_ano_disciplina (aluno_id, ano, cod_disciplina),
    INDEX idx_ano_disciplina (ano, cod_disciplina),
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Grade de aulas (turno_turma do SIGAA expandido) para alertas de dia completo
CREATE TABLE IF NOT EXISTS disciplina_aulas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    turma_id INT NULL,
    codigo_disciplina VARCHAR(50) NOT NULL,
    disciplina_nome VARCHAR(255) NULL,
    curso_nome VARCHAR(255) NULL,
    id_turma_sigaa INT NOT NULL DEFAULT 0,
    data_aula DATE NOT NULL,
    periodos INT NOT NULL DEFAULT 1,
    turno CHAR(1) NULL,
    periodos_nums VARCHAR(64) NULL,
    periodo_letivo VARCHAR(10) NULL,
    UNIQUE KEY uq_disciplina_aula_turma (
        turma_id, codigo_disciplina, id_turma_sigaa, data_aula
    ),
    INDEX idx_data_aula (data_aula),
    INDEX idx_codigo_data (codigo_disciplina, data_aula),
    INDEX idx_turma_id (turma_id),
    INDEX idx_periodo_letivo (periodo_letivo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mapa único do campus: período SIGAA → horário de relógio
CREATE TABLE IF NOT EXISTS periodos_horario (
    id INT AUTO_INCREMENT PRIMARY KEY,
    turno CHAR(1) NOT NULL,
    periodo TINYINT UNSIGNED NOT NULL,
    hora_inicio TIME NOT NULL,
    hora_fim TIME NOT NULL,
    UNIQUE KEY uq_turno_periodo (turno, periodo),
    INDEX idx_turno (turno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Vínculo turma EduCuidar ↔ curso+série do SIGAA (integrados)
CREATE TABLE IF NOT EXISTS turma_sigaa_vinculos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    turma_id INT NOT NULL,
    cod_curso VARCHAR(64) NOT NULL,
    nome_curso VARCHAR(255) NULL,
    serie TINYINT NOT NULL,
    id_curso INT NULL,
    turma_entrada VARCHAR(64) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_turma_educuidar (turma_id),
    UNIQUE KEY uq_sigaa_curso_serie_entrada (cod_curso, serie, turma_entrada),
    INDEX idx_cod_serie (cod_curso, serie),
    FOREIGN KEY (turma_id) REFERENCES turmas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Vínculo disciplina/turma SIGAA → usuário docente (dados da pessoa em users)
CREATE TABLE IF NOT EXISTS disciplina_docentes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    turma_id INT NULL,
    codigo_disciplina VARCHAR(50) NOT NULL,
    disciplina_nome VARCHAR(255) NULL,
    curso_nome VARCHAR(255) NULL,
    id_turma_sigaa INT NOT NULL DEFAULT 0,
    user_id INT NOT NULL,
    periodo_letivo VARCHAR(10) NULL,
    UNIQUE KEY uq_disciplina_docente_turma (
        turma_id, codigo_disciplina, id_turma_sigaa, user_id, periodo_letivo
    ),
    INDEX idx_codigo_turma (codigo_disciplina, id_turma_sigaa),
    INDEX idx_turma_id (turma_id),
    INDEX idx_user_id (user_id),
    INDEX idx_periodo_letivo (periodo_letivo),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registros feitos direto no prontuário de um tipo de usuário, sem criar evento
CREATE TABLE IF NOT EXISTS prontuario_registros (
    id INT AUTO_INCREMENT PRIMARY KEY,
    aluno_id INT NOT NULL,
    user_type_id INT NOT NULL,
    data_registro DATE NOT NULL,
    hora_registro TIME NULL,
    descricao TEXT NOT NULL,
    registrado_por INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_aluno_tipo_data (aluno_id, user_type_id, data_registro),
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (user_type_id) REFERENCES user_types(id) ON DELETE RESTRICT,
    FOREIGN KEY (registrado_por) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS prontuario_registros_anexos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    registro_id INT NOT NULL,
    nome_original VARCHAR(255) NOT NULL,
    caminho VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NULL,
    tamanho INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (registro_id) REFERENCES prontuario_registros(id) ON DELETE CASCADE,
    INDEX idx_registro (registro_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Participações (autorizações de passeios e eventos escolares)
CREATE TABLE IF NOT EXISTS termo_autorizacao (
    id INT AUTO_INCREMENT PRIMARY KEY,
    titulo VARCHAR(200) NOT NULL,
    objetivo TEXT NOT NULL,
    data_evento DATE NOT NULL,
    hora TIME NULL,
    texto_autorizacao TEXT NULL,
    pdf_caminho VARCHAR(255) NULL,
    pdf_nome_original VARCHAR(255) NULL,
    pdf_mime VARCHAR(100) NULL,
    pdf_tamanho INT NULL,
    status ENUM('ativo', 'suspenso') NOT NULL DEFAULT 'ativo',
    visivel_pais TINYINT(1) NOT NULL DEFAULT 1,
    criado_por INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_data_evento (data_evento),
    INDEX idx_status (status),
    INDEX idx_visivel_pais (visivel_pais),
    FOREIGN KEY (criado_por) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS termo_autorizacao_turma (
    termo_id INT NOT NULL,
    turma_id INT NOT NULL,
    PRIMARY KEY (termo_id, turma_id),
    INDEX idx_turma (turma_id),
    FOREIGN KEY (termo_id) REFERENCES termo_autorizacao(id) ON DELETE CASCADE,
    FOREIGN KEY (turma_id) REFERENCES turmas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS termo_autorizacao_resposta (
    id INT AUTO_INCREMENT PRIMARY KEY,
    termo_id INT NOT NULL,
    responsavel_id INT NOT NULL,
    aluno_id INT NOT NULL,
    decisao ENUM('concordou', 'discordou') NOT NULL,
    decidido_em DATETIME NOT NULL,
    pode_alterar TINYINT(1) NOT NULL DEFAULT 0,
    liberado_por INT NULL,
    liberado_em DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY unique_termo_responsavel_aluno (termo_id, responsavel_id, aluno_id),
    INDEX idx_termo_aluno (termo_id, aluno_id),
    INDEX idx_responsavel (responsavel_id),
    FOREIGN KEY (termo_id) REFERENCES termo_autorizacao(id) ON DELETE CASCADE,
    FOREIGN KEY (responsavel_id) REFERENCES responsaveis(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (liberado_por) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS termo_autorizacao_historico (
    id INT AUTO_INCREMENT PRIMARY KEY,
    termo_id INT NOT NULL,
    responsavel_id INT NOT NULL,
    aluno_id INT NOT NULL,
    decisao_anterior ENUM('concordou', 'discordou') NOT NULL,
    decidido_em_anterior DATETIME NOT NULL,
    liberado_por INT NULL,
    liberado_em DATETIME NULL,
    nova_decisao ENUM('concordou', 'discordou') NOT NULL,
    novo_decidido_em DATETIME NOT NULL,
    registrado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_termo_aluno (termo_id, aluno_id),
    INDEX idx_responsavel (responsavel_id),
    FOREIGN KEY (termo_id) REFERENCES termo_autorizacao(id) ON DELETE CASCADE,
    FOREIGN KEY (responsavel_id) REFERENCES responsaveis(id) ON DELETE CASCADE,
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE,
    FOREIGN KEY (liberado_por) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

