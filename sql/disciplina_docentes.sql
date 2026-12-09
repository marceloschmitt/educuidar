-- Vínculo disciplina/turma SIGAA → usuário docente (dados da pessoa ficam em users)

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
