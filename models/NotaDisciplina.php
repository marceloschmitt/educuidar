<?php
/**
 * Notas por aluno e disciplina do integrado importadas do SIGAA (tabela notas_disciplina).
 * Cada trimestre vale a maior nota entre a do trimestre e a da recuperação. Sem exame, passa com média
 * dos trimestres a partir de MEDIA_APROVACAO; com exame, a média final é 60% da média dos trimestres
 * (arredondada a uma casa, como no SIGAA) e 40% do exame, e passa a partir de MEDIA_APROVACAO_EXAME.
 * A média final vem pronta do SIGAA.
 */
class NotaDisciplina {
    public const MEDIA_APROVACAO = 7;
    public const MEDIA_APROVACAO_EXAME = 5;
    /** Com mais reprovações que isso no ano, o aluno repete o ano inteiro. */
    public const MAXIMO_REPROVACOES = 2;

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
     * media_trimestres usa os trimestres já lançados (trimestres_completos indica se são os três).
     * exame_necessario: menor nota no exame para passar, quando a média dos trimestres ficou abaixo de 7
     * (acima de 10 quando não dá mais para passar).
     * resultado vem só das notas, sem a situação do SIGAA: no integrado a reprovação por falta é pela
     * frequência geral (situacaoAluno), não por disciplina. 'aprovado', 'reprovado', 'exame' (aguardando
     * o exame) ou null enquanto faltam trimestres. Sem exame com a disciplina já fechada no SIGAA, reprovado.
     * nao_consolidada: três trimestres lançados e a matrícula ainda MATRICULADO, sinal de que o diário não foi
     * consolidado (o SIGAA não informa a consolidação diretamente).
     * @return array{trimestres: array, exame: ?float, exame_necessario: ?float, media_trimestres: ?float, trimestres_completos: bool, media_final: ?float, situacao: ?string, nao_consolidada: bool, resultado: ?string, reprovado: bool, aprovado: ?bool}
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
        $exame = self::numero($linha['exame'] ?? null);
        $media_final = self::numero($linha['media_final'] ?? null);
        $completos = count($notas_trimestres) === 3;
        $media_trimestres = $notas_trimestres ? round(array_sum($notas_trimestres) / count($notas_trimestres), 1) : null;
        $situacao = strtoupper(trim((string) ($linha['situacao'] ?? '')));
        $fechada = $situacao !== '' && $situacao !== 'MATRICULADO';

        $resultado = null;
        if ($exame !== null && $media_final !== null) {
            $resultado = $media_final >= self::MEDIA_APROVACAO_EXAME ? 'aprovado' : 'reprovado';
        } elseif ($completos) {
            if ($media_trimestres >= self::MEDIA_APROVACAO) {
                $resultado = 'aprovado';
            } else {
                $resultado = $fechada ? 'reprovado' : 'exame';
            }
        }

        return [
            'trimestres' => $trimestres,
            'exame' => $exame,
            'exame_necessario' => $completos && $media_trimestres < self::MEDIA_APROVACAO
                ? self::exameNecessario($media_trimestres)
                : null,
            'media_trimestres' => $media_trimestres,
            'trimestres_completos' => $completos,
            'media_final' => $media_final,
            'situacao' => $linha['situacao'] ?? null,
            'nao_consolidada' => $completos && !$fechada,
            'resultado' => $resultado,
            'reprovado' => $resultado === 'reprovado',
            'aprovado' => $resultado === 'aprovado' ? true : ($resultado === 'reprovado' ? false : null),
        ];
    }

    /**
     * Situação do aluno no ano a partir dos resumos das disciplinas e da frequência geral
     * (FrequenciaDisciplina::resumoGeral). Reprova por falta com frequência geral abaixo de
     * 100 − LIMITE_FALTAS, mas só depois de lançados todos os trimestres; antes disso é frequencia_baixa.
     * Repete o ano com reprovação por falta ou mais de MAXIMO_REPROVACOES disciplinas reprovadas.
     * @return array{reprovacoes: int, frequencia_baixa: bool, reprovado_falta: bool, repete_ano: bool}
     */
    public static function situacaoAluno(array $resumos, $geral) {
        $resumos = array_filter($resumos);
        $reprovacoes = count(array_filter(array_column($resumos, 'reprovado')));
        $com_notas = array_filter($resumos, function ($r) {
            return $r['media_trimestres'] !== null;
        });
        $ano_fechado = $com_notas && !in_array(false, array_column($com_notas, 'trimestres_completos'), true);
        $frequencia_baixa = $geral !== null && $geral['frequencia'] < 100 - FrequenciaDisciplina::LIMITE_FALTAS;
        $reprovado_falta = $frequencia_baixa && $ano_fechado;
        return [
            'reprovacoes' => $reprovacoes,
            'frequencia_baixa' => $frequencia_baixa && !$ano_fechado,
            'reprovado_falta' => $reprovado_falta,
            'repete_ano' => $reprovado_falta || $reprovacoes > self::MAXIMO_REPROVACOES,
        ];
    }

    /**
     * Texto da situação na disciplina: Aprovado, Reprovado, Exame ou Retido (passou na disciplina,
     * mas repete o ano). Vazio enquanto faltam trimestres.
     */
    public static function situacaoDisciplina($resumo, $repete_ano) {
        switch ($resumo['resultado'] ?? null) {
            case 'aprovado':
                return $repete_ano ? 'Retido' : 'Aprovado';
            case 'reprovado':
                return 'Reprovado';
            case 'exame':
                return 'Exame';
            default:
                return '';
        }
    }

    /**
     * Menor nota de exame (múltipla de 0,1) com que 60% da média dos trimestres + 40% do exame,
     * arredondado a uma casa como no SIGAA, chega a MEDIA_APROVACAO_EXAME.
     * Em décimos: 6 × média + 4 × exame ≥ 100 × (5 − 0,05).
     */
    public static function exameNecessario($media_trimestres) {
        $media_decimos = (int) round($media_trimestres * 10);
        $minimo_centesimos = self::MEDIA_APROVACAO_EXAME * 100 - 5;
        $exame_decimos = (int) ceil(($minimo_centesimos - 6 * $media_decimos) / 4);
        return max(0, $exame_decimos) / 10;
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
