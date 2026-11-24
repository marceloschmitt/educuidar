<?php
/**
 * Consultas agregadas para os gráficos do dashboard.
 *
 * Filtros aceitos: ano, curso_id, turma_id, tipo_evento_id, registrado_por, incluir_sabados.
 * faltasPorDisciplina() e topAlunosPorPercentualFaltas() leem frequencia_disciplina (SIGAA) e
 * ignoram tipo, registrado_por e sábados.
 */
class DashboardEstatisticas {
    private $conn;
    private $filtros;

    public function __construct($db, array $filtros) {
        $this->conn = $db;
        $this->filtros = $filtros;
    }

    private function montarWhere(array $condicoes_extras = []) {
        $where = [
            "(a.id IS NULL OR COALESCE(a.desistente, 0) = 0)",
            "t.ano_civil = :ano",
            "YEAR(e.data_evento) = :ano_data",
        ];
        $params = [
            ':ano' => (int) $this->filtros['ano'],
            ':ano_data' => (int) $this->filtros['ano'],
        ];

        if (!empty($this->filtros['curso_id'])) {
            $where[] = "c.id = :curso_id";
            $params[':curso_id'] = (int) $this->filtros['curso_id'];
        }
        if (!empty($this->filtros['turma_id'])) {
            $where[] = "e.turma_id = :turma_id";
            $params[':turma_id'] = (int) $this->filtros['turma_id'];
        } else {
            $this->aplicarTurmaIdsEscopo($where, $params, 'e.turma_id');
        }
        if (!empty($this->filtros['tipo_evento_id'])) {
            $where[] = "e.tipo_evento_id = :tipo_evento_id";
            $params[':tipo_evento_id'] = (int) $this->filtros['tipo_evento_id'];
        }
        if (!empty($this->filtros['registrado_por'])) {
            $where[] = "e.registrado_por = :registrado_por";
            $params[':registrado_por'] = (int) $this->filtros['registrado_por'];
        } elseif (!empty($this->filtros['visibilidade_nivel2'])) {
            $where[] = sqlCondicaoVisibilidadeEventosNivel2('e');
        }
        if (empty($this->filtros['incluir_sabados'])) {
            $where[] = "DAYOFWEEK(e.data_evento) != 7";
        }

        foreach ($condicoes_extras as $condicao) {
            $where[] = $condicao;
        }

        return [implode(' AND ', $where), $params];
    }

    /** Restringe a turmas do escopo do professor (grade), se informado. */
    private function aplicarTurmaIdsEscopo(array &$where, array &$params, $coluna, $prefixo = 'escopo') {
        if (empty($this->filtros['turma_ids']) || !is_array($this->filtros['turma_ids'])) {
            return;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $this->filtros['turma_ids']))));
        if (empty($ids)) {
            $where[] = '0 = 1';
            return;
        }
        $placeholders = [];
        foreach ($ids as $i => $id) {
            $chave = ':' . $prefixo . $i;
            $placeholders[] = $chave;
            $params[$chave] = $id;
        }
        $where[] = $coluna . ' IN (' . implode(',', $placeholders) . ')';
    }

    /**
     * $params_select: parâmetros usados em expressões do SELECT (placeholders com nomes únicos).
     */
    private function consultar($select, $group_order = '', array $condicoes_extras = [], array $params_select = []) {
        [$where, $params] = $this->montarWhere($condicoes_extras);
        $params = array_merge($params_select, $params);
        $query = "SELECT $select
                  FROM eventos e
                  LEFT JOIN alunos a ON e.aluno_id = a.id
                  LEFT JOIN tipos_eventos te ON e.tipo_evento_id = te.id
                  LEFT JOIN turmas t ON e.turma_id = t.id
                  LEFT JOIN cursos c ON t.curso_id = c.id
                  WHERE $where
                  $group_order";
        $stmt = $this->conn->prepare($query);
        foreach ($params as $chave => $valor) {
            $stmt->bindValue($chave, $valor, is_int($valor) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Tipo de evento com mais faltas gravadas pela coleta automática (observações com prefixo [AUTO]).
     */
    public function tipoDoRegistroAutomatico() {
        $stmt = $this->conn->query(
            "SELECT tipo_evento_id FROM eventos
             WHERE observacoes LIKE '[AUTO]%' AND tipo_evento_id IS NOT NULL
             GROUP BY tipo_evento_id
             ORDER BY COUNT(*) DESC
             LIMIT 1"
        );
        $id = $stmt ? $stmt->fetchColumn() : false;
        return $id ? (int) $id : null;
    }

    public function totaisPorTipo() {
        return $this->consultar(
            "te.id AS tipo_id, COALESCE(te.nome, 'Sem tipo') AS tipo_nome, COUNT(*) AS total",
            "GROUP BY te.id, te.nome ORDER BY total DESC, tipo_nome ASC"
        );
    }

    public function porTurma() {
        return $this->consultar(
            "t.id AS id, COALESCE(c.nome, '') AS curso_nome, t.ano_curso AS ano_curso, COUNT(*) AS total",
            "GROUP BY t.id, c.nome, t.ano_curso ORDER BY curso_nome ASC, ano_curso ASC"
        );
    }

    public function porMesETurma() {
        return $this->consultar(
            "MONTH(e.data_evento) AS mes, t.id AS turma_id, COUNT(*) AS total",
            "GROUP BY MONTH(e.data_evento), t.id"
        );
    }

    public function porDiaETurma() {
        return $this->consultar(
            "WEEKDAY(e.data_evento) AS dia, t.id AS turma_id, COUNT(*) AS total",
            "GROUP BY WEEKDAY(e.data_evento), t.id"
        );
    }

    /** Disciplinas cursadas por menos alunos da turma (dependências) distorcem o percentual. */
    public const MIN_ALUNOS_DISCIPLINA = 5;

    /**
     * Percentual de faltas (faltas / aulas do SIGAA) por turma e disciplina, maior primeiro.
     * Usa só ano, curso_id e turma_id; sem a tabela frequencia_disciplina, devolve [].
     * @return array{linhas: list<array>, atualizado_em: ?string}
     */
    public function faltasPorDisciplina() {
        $where = ["fd.ano = :ano_freq", "t.ano_civil = :ano", "COALESCE(a.desistente, 0) = 0"];
        $params = [
            ':ano_freq' => (int) $this->filtros['ano'],
            ':ano' => (int) $this->filtros['ano'],
            ':min_alunos' => self::MIN_ALUNOS_DISCIPLINA,
        ];
        if (!empty($this->filtros['curso_id'])) {
            $where[] = "t.curso_id = :curso_id";
            $params[':curso_id'] = (int) $this->filtros['curso_id'];
        }
        if (!empty($this->filtros['turma_id'])) {
            $where[] = "t.id = :turma_id";
            $params[':turma_id'] = (int) $this->filtros['turma_id'];
        } else {
            $this->aplicarTurmaIdsEscopo($where, $params, 't.id', 'escopo_fd');
        }

        $query = "SELECT t.id AS turma_id, COALESCE(c.nome, '') AS curso_nome, t.ano_curso,
                         fd.cod_disciplina, MAX(fd.disciplina_nome) AS disciplina_nome,
                         SUM(fd.aulas) AS aulas, SUM(fd.faltas) AS faltas,
                         COUNT(DISTINCT fd.aluno_id) AS alunos, MAX(fd.atualizado_em) AS atualizado_em
                  FROM frequencia_disciplina fd
                  INNER JOIN alunos a ON a.id = fd.aluno_id
                  INNER JOIN aluno_turmas at ON at.aluno_id = fd.aluno_id
                  INNER JOIN turmas t ON t.id = at.turma_id
                  LEFT JOIN cursos c ON c.id = t.curso_id
                  WHERE " . implode(' AND ', $where) . "
                  GROUP BY t.id, c.nome, t.ano_curso, fd.cod_disciplina
                  HAVING SUM(fd.aulas) > 0 AND COUNT(DISTINCT fd.aluno_id) >= :min_alunos
                  ORDER BY SUM(fd.faltas) / SUM(fd.aulas) DESC, disciplina_nome ASC";

        try {
            $stmt = $this->conn->prepare($query);
            foreach ($params as $chave => $valor) {
                $stmt->bindValue($chave, $valor, PDO::PARAM_INT);
            }
            $stmt->execute();
            $linhas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return ['linhas' => [], 'atualizado_em' => null];
        }

        $atualizado_em = null;
        foreach ($linhas as &$linha) {
            $linha['percentual'] = round(((int) $linha['faltas'] / (int) $linha['aulas']) * 100, 1);
            if ($linha['atualizado_em'] !== null && ($atualizado_em === null || $linha['atualizado_em'] > $atualizado_em)) {
                $atualizado_em = $linha['atualizado_em'];
            }
        }
        unset($linha);

        return ['linhas' => $linhas, 'atualizado_em' => $atualizado_em];
    }

    /**
     * Frequência de cada aluno (não desistente) da turma em uma disciplina, maior percentual de faltas primeiro.
     */
    public function faltasAlunosDisciplina($turma_id, $cod_disciplina) {
        $query = "SELECT a.id, COALESCE(NULLIF(a.nome_social, ''), a.nome) AS nome,
                         fd.disciplina_nome, fd.aulas, fd.faltas, fd.presencas, fd.ultima_aula,
                         ROUND(fd.faltas * 100 / fd.aulas, 1) AS percentual
                  FROM frequencia_disciplina fd
                  INNER JOIN alunos a ON a.id = fd.aluno_id
                  INNER JOIN aluno_turmas at ON at.aluno_id = fd.aluno_id AND at.turma_id = :turma_id
                  INNER JOIN turmas t ON t.id = at.turma_id AND t.ano_civil = :ano
                  WHERE fd.ano = :ano_freq
                    AND fd.cod_disciplina = :cod
                    AND fd.aulas > 0
                    AND COALESCE(a.desistente, 0) = 0
                  ORDER BY fd.faltas / fd.aulas DESC, nome ASC";
        try {
            $stmt = $this->conn->prepare($query);
            $stmt->bindValue(':turma_id', (int) $turma_id, PDO::PARAM_INT);
            $stmt->bindValue(':ano', (int) $this->filtros['ano'], PDO::PARAM_INT);
            $stmt->bindValue(':ano_freq', (int) $this->filtros['ano'], PDO::PARAM_INT);
            $stmt->bindValue(':cod', (string) $cod_disciplina, PDO::PARAM_STR);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return [];
        }
    }

    /**
     * Os $limite alunos com maior percentual de faltas no SIGAA (soma das faltas / soma dos
     * períodos das disciplinas) em cada turma, agrupados por turma_id. Usa só ano, curso_id e turma_id.
     */
    public function topAlunosPorPercentualFaltas($limite = 5) {
        $limite = max(1, (int) $limite);
        $where = ["fd.ano = :ano_freq", "t.ano_civil = :ano", "COALESCE(a.desistente, 0) = 0"];
        $params = [
            ':ano_freq' => (int) $this->filtros['ano'],
            ':ano' => (int) $this->filtros['ano'],
        ];
        if (!empty($this->filtros['curso_id'])) {
            $where[] = "t.curso_id = :curso_id";
            $params[':curso_id'] = (int) $this->filtros['curso_id'];
        }
        if (!empty($this->filtros['turma_id'])) {
            $where[] = "t.id = :turma_id";
            $params[':turma_id'] = (int) $this->filtros['turma_id'];
        } else {
            $this->aplicarTurmaIdsEscopo($where, $params, 't.id', 'escopo_top');
        }

        $query = "SELECT t.id AS turma_id, a.id AS id, MAX(COALESCE(NULLIF(a.nome_social, ''), a.nome)) AS nome,
                         SUM(fd.faltas) AS faltas, SUM(fd.aulas) AS aulas
                  FROM frequencia_disciplina fd
                  INNER JOIN alunos a ON a.id = fd.aluno_id
                  INNER JOIN aluno_turmas at ON at.aluno_id = fd.aluno_id
                  INNER JOIN turmas t ON t.id = at.turma_id
                  WHERE " . implode(' AND ', $where) . "
                  GROUP BY t.id, a.id
                  HAVING SUM(fd.aulas) > 0
                  ORDER BY t.id, SUM(fd.faltas) / SUM(fd.aulas) DESC, nome ASC";
        try {
            $stmt = $this->conn->prepare($query);
            foreach ($params as $chave => $valor) {
                $stmt->bindValue($chave, $valor, PDO::PARAM_INT);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return [];
        }

        $por_turma = [];
        foreach ($rows as $row) {
            $tid = (int) $row['turma_id'];
            if (count($por_turma[$tid] ?? []) < $limite) {
                $row['percentual'] = round(((int) $row['faltas'] / (int) $row['aulas']) * 100, 1);
                $por_turma[$tid][] = $row;
            }
        }
        return $por_turma;
    }

    /**
     * Os $limite alunos com mais registros em cada turma, agrupados por turma_id.
     */
    public function topAlunosPorTurma($limite = 5) {
        $limite = max(1, (int) $limite);
        $rows = $this->consultar(
            "t.id AS turma_id, a.id AS id, MAX(a.nome) AS nome, COUNT(*) AS total, MAX(e.data_evento) AS ultimo_evento",
            "GROUP BY t.id, a.id ORDER BY t.id, total DESC, nome ASC",
            ['e.aluno_id IS NOT NULL']
        );
        $por_turma = [];
        foreach ($rows as $row) {
            $tid = (int) $row['turma_id'];
            if (count($por_turma[$tid] ?? []) < $limite) {
                $por_turma[$tid][] = $row;
            }
        }
        return $por_turma;
    }
}
