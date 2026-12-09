-- Vínculo turma EduCuidar ↔ oferta SIGAA (curso + série)
-- A "turma" do SIGAA, para o integrado, é identificada por cod_curso + serie
-- (opcionalmente turma_entrada, quando houver paralelas A/B).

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
