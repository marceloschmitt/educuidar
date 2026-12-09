<?php
/**
 * Vínculo turma EduCuidar ↔ turma SIGAA (cod_curso + série).
 */

class TurmaSigaaVinculo {
    private $conn;
    private $table = 'turma_sigaa_vinculos';
    private $schema_ok = false;

    public function __construct($db) {
        $this->conn = $db;
    }

    public function garantirSchema() {
        if ($this->schema_ok) {
            return;
        }
        if ($this->tabelaExiste()) {
            $this->schema_ok = true;
            return;
        }
        // CREATE inline (sem FK): o .sql com FOREIGN KEY quebrava o strip e a tabela não nascia.
        try {
            $this->conn->exec(
                "CREATE TABLE IF NOT EXISTS {$this->table} (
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
                    INDEX idx_turma_id (turma_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
            // sem permissão CREATE
        }
        $this->schema_ok = $this->tabelaExiste();
    }

    private function tabelaExiste() {
        try {
            $stmt = $this->conn->query("SHOW TABLES LIKE " . $this->conn->quote($this->table));
            return $stmt && $stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    public function listar() {
        $this->garantirSchema();
        if (!$this->schema_ok) {
            return [];
        }
        try {
            $stmt = $this->conn->query(
                "SELECT v.*,
                        t.ano_civil, t.ano_curso, t.curso_id,
                        c.nome AS turma_curso_nome
                 FROM {$this->table} v
                 INNER JOIN turmas t ON t.id = v.turma_id
                 INNER JOIN cursos c ON c.id = t.curso_id
                 ORDER BY v.nome_curso ASC, v.serie ASC"
            );
            return $stmt ? ($stmt->fetchAll() ?: []) : [];
        } catch (Throwable $e) {
            return [];
        }
    }

    public function porTurmaId($turma_id) {
        $this->garantirSchema();
        if (!$this->schema_ok) {
            return null;
        }
        $stmt = $this->conn->prepare(
            "SELECT * FROM {$this->table} WHERE turma_id = :tid LIMIT 1"
        );
        $stmt->bindValue(':tid', (int) $turma_id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function porSigaa($cod_curso, $serie, $turma_entrada = '') {
        $this->garantirSchema();
        if (!$this->schema_ok) {
            return null;
        }
        $stmt = $this->conn->prepare(
            "SELECT * FROM {$this->table}
             WHERE cod_curso = :cod AND serie = :serie AND turma_entrada = :te
             LIMIT 1"
        );
        $stmt->bindValue(':cod', (string) $cod_curso);
        $stmt->bindValue(':serie', (int) $serie, PDO::PARAM_INT);
        $stmt->bindValue(':te', (string) $turma_entrada);
        $stmt->execute();
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Cria ou atualiza o vínculo 1:1 (uma turma EduCuidar ↔ um curso+série SIGAA).
     */
    public function vincular($turma_id, array $sigaa) {
        $this->garantirSchema();
        if (!$this->schema_ok) {
            return false;
        }
        $turma_id = (int) $turma_id;
        $cod = trim((string) ($sigaa['cod_curso'] ?? ''));
        $serie = (int) ($sigaa['serie'] ?? 0);
        $entrada = trim((string) ($sigaa['turma_entrada'] ?? ''));
        $nome = trim((string) ($sigaa['nome_curso'] ?? ''));
        $id_curso = isset($sigaa['id_curso']) ? (int) $sigaa['id_curso'] : null;

        if ($turma_id < 1 || $cod === '' || $serie < 1) {
            return false;
        }

        // Remove vínculo anterior desta turma ou deste par SIGAA
        $stmt = $this->conn->prepare(
            "DELETE FROM {$this->table}
             WHERE turma_id = :tid
                OR (cod_curso = :cod AND serie = :serie AND turma_entrada = :te)"
        );
        $stmt->execute([
            ':tid' => $turma_id,
            ':cod' => $cod,
            ':serie' => $serie,
            ':te' => $entrada,
        ]);

        $stmt = $this->conn->prepare(
            "INSERT INTO {$this->table}
                (turma_id, cod_curso, nome_curso, serie, id_curso, turma_entrada)
             VALUES
                (:tid, :cod, :nome, :serie, :id_curso, :te)"
        );
        return $stmt->execute([
            ':tid' => $turma_id,
            ':cod' => $cod,
            ':nome' => $nome !== '' ? $nome : null,
            ':serie' => $serie,
            ':id_curso' => $id_curso > 0 ? $id_curso : null,
            ':te' => $entrada,
        ]);
    }

    public function desvincular($turma_id) {
        $this->garantirSchema();
        if (!$this->schema_ok) {
            return false;
        }
        $stmt = $this->conn->prepare(
            "DELETE FROM {$this->table} WHERE turma_id = :tid"
        );
        return $stmt->execute([':tid' => (int) $turma_id]);
    }

    public function mapaPorChaveSigaa() {
        $mapa = [];
        foreach ($this->listar() as $row) {
            $chave = self::chaveSigaa($row['cod_curso'], $row['serie'], $row['turma_entrada'] ?? '');
            $mapa[$chave] = $row;
        }
        return $mapa;
    }

    public static function chaveSigaa($cod_curso, $serie, $turma_entrada = '') {
        return strtoupper(trim((string) $cod_curso))
            . '|' . (int) $serie
            . '|' . trim((string) $turma_entrada);
    }
}
