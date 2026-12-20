<?php
/**
 * Notas por aluno e disciplina do integrado importadas do SIGAA (tabela notas_disciplina).
 * Cada trimestre vale a maior nota entre a do trimestre e a da recuperação; com exame, a média
 * final é 60% da média dos trimestres e 40% do exame. A média final vem pronta do SIGAA.
 */
class NotaDisciplina {
    public const MEDIA_APROVACAO = 7;

    private $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * Notas do aluno no ano, indexadas pelo código da disciplina.
     * Sem a tabela (coleta ainda não rodou), devolve [].
     */
    public function getPorAluno($aluno_id, $ano) {
        $query = "SELECT nd.*
                  FROM notas_disciplina nd
                  INNER JOIN alunos a ON a.id = nd.aluno_id
                  WHERE nd.aluno_id = :aluno_id
                    AND nd.ano = :ano
                    AND COALESCE(a.desistente, 0) = 0
                  ORDER BY nd.disciplina_nome ASC";
        try {
            $stmt = $this->conn->prepare($query);
            $stmt->bindValue(':aluno_id', (int) $aluno_id, PDO::PARAM_INT);
            $stmt->bindValue(':ano', (int) $ano, PDO::PARAM_INT);
            $stmt->execute();
            $por_codigo = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
                $por_codigo[$linha['cod_disciplina']] = $linha;
            }
            return $por_codigo;
        } catch (PDOException $e) {
            return [];
        }
    }

    /**
     * Notas de vários alunos no ano, numa única consulta.
     * @return array aluno_id => (cod_disciplina => linha)
     */
    public function getPorAlunos(array $aluno_ids, $ano) {
        $aluno_ids = array_values(array_unique(array_filter(array_map('intval', $aluno_ids))));
        if (empty($aluno_ids)) {
            return [];
        }
        $query = "SELECT nd.*
                  FROM notas_disciplina nd
                  WHERE nd.ano = ?
                    AND nd.aluno_id IN (" . implode(',', array_fill(0, count($aluno_ids), '?')) . ")";
        try {
            $stmt = $this->conn->prepare($query);
            $stmt->execute(array_merge([(int) $ano], $aluno_ids));
            $por_aluno = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
                $por_aluno[(int) $linha['aluno_id']][$linha['cod_disciplina']] = $linha;
            }
            return $por_aluno;
        } catch (PDOException $e) {
            return [];
        }
    }

    /**
     * Resumo de uma linha de getPorAluno() para exibição.
     * @return array{trimestres: array, exame: ?float, media_trimestres: ?float, media_final: ?float, situacao: ?string}
     */
    public static function resumo(array $linha) {
        $trimestres = [];
        $notas_trimestres = [];
        for ($t = 1; $t <= 3; $t++) {
            $nota = self::numero($linha['nota_t' . $t] ?? null);
            $recuperacao = self::numero($linha['recuperacao_t' . $t] ?? null);
            $vale = $nota === null ? $recuperacao : ($recuperacao === null ? $nota : max($nota, $recuperacao));
            $trimestres[] = ['nota' => $nota, 'recuperacao' => $recuperacao];
            if ($vale !== null) {
                $notas_trimestres[] = $vale;
            }
        }
        return [
            'trimestres' => $trimestres,
            'exame' => self::numero($linha['exame'] ?? null),
            'media_trimestres' => count($notas_trimestres) === 3 ? round(array_sum($notas_trimestres) / 3, 2) : null,
            'media_final' => self::numero($linha['media_final'] ?? null),
            'situacao' => $linha['situacao'] ?? null,
        ];
    }

    /** 7 → "7,0"; 5.77 → "5,77". */
    public static function formatar($valor) {
        $texto = number_format((float) $valor, 2, ',', '');
        return substr($texto, -1) === '0' ? substr($texto, 0, -1) : $texto;
    }

    private static function numero($valor) {
        return $valor === null || $valor === '' ? null : (float) $valor;
    }
}
