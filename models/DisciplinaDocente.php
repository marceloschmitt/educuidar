<?php
/**
 * Vínculo disciplina/turma SIGAA → usuário docente (dados em users).
 */

class DisciplinaDocente {
    private $conn;
    private $table = 'disciplina_docentes';
    private $schema_ok = false;
    private $users_tem_cpf = null;

    public function __construct($db) {
        $this->conn = $db;
    }

    public function garantirSchema() {
        if ($this->schema_ok) {
            return;
        }
        try {
            $sql = @file_get_contents(__DIR__ . '/../sql/disciplina_docentes.sql');
            if ($sql !== false) {
                $sql = preg_replace('/,\s*FOREIGN KEY\s*\([^)]+\)\s*REFERENCES[^,)]+/i', '', $sql);
                $sql = preg_replace('/^\s*--.*$/m', '', $sql);
                foreach (array_filter(array_map('trim', explode(';', $sql))) as $comando) {
                    $this->conn->exec($comando);
                }
            }
        } catch (Throwable $e) {
            // sem permissão CREATE
        }
        // Independente do CREATE: horários/grade quebram sem users.cpf
        $this->garantirColunaUsersCpf();
        $this->garantirColunaTurmaId();
        $this->schema_ok = true;
    }

    private function usersTemCpf() {
        if ($this->users_tem_cpf !== null) {
            return $this->users_tem_cpf;
        }
        try {
            $stmt = $this->conn->prepare(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'users'
                   AND COLUMN_NAME = 'cpf'"
            );
            $stmt->execute();
            $this->users_tem_cpf = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable $e) {
            $this->users_tem_cpf = false;
        }
        return $this->users_tem_cpf;
    }

    private function selectComUsuario() {
        $cpfExpr = $this->usersTemCpf()
            ? 'u.cpf AS docente_cpf'
            : 'NULL AS docente_cpf';
        return "SELECT dd.*,
                       u.full_name AS docente_nome,
                       u.email AS docente_email,
                       {$cpfExpr},
                       u.username AS docente_username
                FROM {$this->table} dd
                INNER JOIN users u ON u.id = dd.user_id";
    }

    /**
     * Docentes de um curso + turma SIGAA.
     * @return list<array>
     */
    public function porCursoTurma($curso_nome, $id_turma_sigaa) {
        $this->garantirSchema();
        $stmt = $this->conn->prepare(
            $this->selectComUsuario() . "
             WHERE dd.curso_nome = :curso AND dd.id_turma_sigaa = :id_turma
             ORDER BY dd.codigo_disciplina ASC, u.full_name ASC"
        );
        $stmt->bindValue(':curso', (string) $curso_nome);
        $stmt->bindValue(':id_turma', (int) $id_turma_sigaa, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Docentes de todas as turmas SIGAA de um curso.
     * @return list<array>
     */
    public function porCurso($curso_nome) {
        $this->garantirSchema();
        $stmt = $this->conn->prepare(
            $this->selectComUsuario() . "
             WHERE dd.curso_nome = :curso
             ORDER BY dd.codigo_disciplina ASC, u.full_name ASC"
        );
        $stmt->bindValue(':curso', (string) $curso_nome);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Docentes importados para uma turma EduCuidar.
     * @return list<array>
     */
    public function porTurmaEducuidar($turma_id) {
        $this->garantirSchema();
        $stmt = $this->conn->prepare(
            $this->selectComUsuario() . "
             WHERE dd.turma_id = :turma_id
             ORDER BY dd.codigo_disciplina ASC, u.full_name ASC"
        );
        $stmt->bindValue(':turma_id', (int) $turma_id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /**
     * IDs das turmas EduCuidar em que o usuário aparece como docente na grade.
     * @return list<int>
     */
    public function turmaIdsPorUserId($user_id) {
        $this->garantirSchema();
        $user_id = (int) $user_id;
        if ($user_id < 1) {
            return [];
        }
        $stmt = $this->conn->prepare(
            "SELECT DISTINCT turma_id
             FROM {$this->table}
             WHERE user_id = :user_id
               AND turma_id IS NOT NULL
               AND turma_id > 0
             ORDER BY turma_id ASC"
        );
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $ids = [];
        foreach ($stmt->fetchAll() ?: [] as $row) {
            $ids[] = (int) $row['turma_id'];
        }
        return $ids;
    }

    private function garantirColunaTurmaId() {
        try {
            $stmt = $this->conn->prepare(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = :tabela
                   AND COLUMN_NAME = 'turma_id'"
            );
            $stmt->execute([':tabela' => $this->table]);
            if ((int) $stmt->fetchColumn() === 0) {
                $this->conn->exec("ALTER TABLE {$this->table} ADD COLUMN turma_id INT NULL");
            }
        } catch (Throwable $e) {
            // ignore
        }
    }

    private function garantirColunaUsersCpf() {
        if ($this->usersTemCpf()) {
            return;
        }
        try {
            $this->conn->exec("ALTER TABLE users ADD COLUMN cpf VARCHAR(14) NULL");
            $this->users_tem_cpf = true;
        } catch (Throwable $e) {
            $this->users_tem_cpf = false;
        }
    }

    /**
     * Docentes das turmas SIGAA informadas.
     * @param list<array{codigo_disciplina:string,id_turma_sigaa:int}> $turmas
     * @return list<array>
     */
    public function porTurmas(array $turmas) {
        $this->garantirSchema();
        if (empty($turmas)) {
            return [];
        }

        $conds = [];
        $params = [];
        foreach ($turmas as $i => $t) {
            $conds[] = "(dd.codigo_disciplina = ? AND dd.id_turma_sigaa = ?)";
            $params[] = (string) ($t['codigo_disciplina'] ?? '');
            $params[] = (int) ($t['id_turma_sigaa'] ?? 0);
        }
        $sql = $this->selectComUsuario() . ' WHERE ' . implode(' OR ', $conds);
        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll() ?: [];
    }

    public function resumo() {
        $this->garantirSchema();
        try {
            $stmt = $this->conn->query(
                "SELECT COUNT(*) AS total,
                        COUNT(DISTINCT codigo_disciplina) AS disciplinas,
                        COUNT(DISTINCT user_id) AS vinculados
                 FROM {$this->table}"
            );
            $row = $stmt ? $stmt->fetch() : null;
        } catch (Throwable $e) {
            return null;
        }
        if (!$row || (int) ($row['total'] ?? 0) === 0) {
            return null;
        }
        return [
            'total' => (int) $row['total'],
            'disciplinas' => (int) $row['disciplinas'],
            'vinculados' => (int) $row['vinculados'],
        ];
    }
}
