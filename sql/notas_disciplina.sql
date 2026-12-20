-- Notas de cada aluno do integrado por disciplina, como o SIGAA informa (endpoint desempenho).
-- Etapas do SIGAA: 1/3/5 = trimestres, 2/4/6 = recuperação de cada trimestre (vale a maior), 7 = exame final.
-- Atualizada a cada coleta; aparece no modal de frequência do aluno.
CREATE TABLE IF NOT EXISTS notas_disciplina (
    id INT AUTO_INCREMENT PRIMARY KEY,
    aluno_id INT NOT NULL,
    ano INT NOT NULL,
    cod_disciplina VARCHAR(50) NOT NULL,
    disciplina_nome VARCHAR(255) NOT NULL,
    situacao VARCHAR(100) NULL,
    nota_t1 DECIMAL(4,2) NULL,
    recuperacao_t1 DECIMAL(4,2) NULL,
    nota_t2 DECIMAL(4,2) NULL,
    recuperacao_t2 DECIMAL(4,2) NULL,
    nota_t3 DECIMAL(4,2) NULL,
    recuperacao_t3 DECIMAL(4,2) NULL,
    exame DECIMAL(4,2) NULL,
    media_final DECIMAL(4,2) NULL,
    atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY unique_aluno_ano_disciplina (aluno_id, ano, cod_disciplina),
    FOREIGN KEY (aluno_id) REFERENCES alunos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
