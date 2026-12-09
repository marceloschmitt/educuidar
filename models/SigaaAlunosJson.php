<?php
/**
 * Lê python/resposta_alunos.json (coleta periódica) sem chamar a API.
 */

class SigaaAlunosJson {
    private $caminho;
    private $dados = null;
    private $erro = null;

    public function __construct($caminho = null) {
        $this->caminho = $caminho
            ?: (realpath(__DIR__ . '/../python/resposta_alunos.json')
                ?: (__DIR__ . '/../python/resposta_alunos.json'));
    }

    public function caminho() {
        return $this->caminho;
    }

    public function existe() {
        return is_readable($this->caminho);
    }

    public function atualizadoEm() {
        if (!$this->existe()) {
            return null;
        }
        $mtime = @filemtime($this->caminho);
        return $mtime ? date('Y-m-d H:i:s', $mtime) : null;
    }

    public function erro() {
        $this->carregar();
        return $this->erro;
    }

    private function carregar() {
        if ($this->dados !== null || $this->erro !== null) {
            return;
        }
        if (!$this->existe()) {
            $this->erro = 'Arquivo resposta_alunos.json não encontrado.';
            $this->dados = [];
            return;
        }
        $raw = @file_get_contents($this->caminho);
        if ($raw === false) {
            $this->erro = 'Não foi possível ler resposta_alunos.json.';
            $this->dados = [];
            return;
        }
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            $this->erro = 'JSON inválido em resposta_alunos.json.';
            $this->dados = [];
            return;
        }
        $this->dados = $json;
    }

    /**
     * Turmas SIGAA = curso + série (integrados ativos).
     * @return list<array>
     */
    public function listarTurmas($apenas_integrado = true) {
        $this->carregar();
        $agg = [];

        foreach ($this->iterarAlunosCurso() as $item) {
            $curso = $item['curso'];
            if ($apenas_integrado && !$this->ehIntegrado($curso)) {
                continue;
            }
            $status = strtoupper(trim((string) ($curso['status_discente'] ?? '')));
            if ($status !== '' && $status !== 'ATIVO') {
                continue;
            }
            $serie = $curso['serie'] ?? null;
            if ($serie === null || $serie === '' || (int) $serie < 1) {
                continue;
            }
            $cod = trim((string) ($curso['cod_curso'] ?? ''));
            if ($cod === '') {
                continue;
            }
            // Agrupa só por curso+série (sem letra A/B), como no EduCuidar
            $chave = TurmaSigaaVinculo::chaveSigaa($cod, (int) $serie, '');
            if (!isset($agg[$chave])) {
                $agg[$chave] = [
                    'chave' => $chave,
                    'cod_curso' => $cod,
                    'nome_curso' => (string) ($curso['nome_curso'] ?? $cod),
                    'serie' => (int) $serie,
                    'id_curso' => isset($curso['id_curso']) ? (int) $curso['id_curso'] : null,
                    'turma_entrada' => '',
                    'nivel_descricao' => (string) ($curso['nivel_descricao'] ?? ''),
                    'alunos' => 0,
                    'cpfs' => [],
                ];
            }
            $cpf = $item['cpf'];
            if ($cpf !== '' && !isset($agg[$chave]['cpfs'][$cpf])) {
                $agg[$chave]['cpfs'][$cpf] = true;
                $agg[$chave]['alunos']++;
            }
        }

        $lista = array_values($agg);
        usort($lista, static function ($a, $b) {
            $c = strcasecmp($a['nome_curso'], $b['nome_curso']);
            if ($c !== 0) {
                return $c;
            }
            return $a['serie'] <=> $b['serie'];
        });
        foreach ($lista as &$row) {
            unset($row['cpfs']);
        }
        unset($row);
        return $lista;
    }

    /**
     * Alunos do JSON para um curso+série SIGAA.
     * @return list<array{cpf:string,nome:string,nome_social:string,email:string,matricula:string,data_nascimento:?string,cod_curso:string,serie:int}>
     */
    public function alunosDaTurma($cod_curso, $serie) {
        $this->carregar();
        $cod = trim((string) $cod_curso);
        $serie = (int) $serie;
        $por_cpf = [];

        foreach ($this->iterarAlunosCurso() as $item) {
            $curso = $item['curso'];
            if (!$this->cursoIntegradoAtivo($curso)) {
                continue;
            }
            if (trim((string) ($curso['cod_curso'] ?? '')) !== $cod) {
                continue;
            }
            if ((int) ($curso['serie'] ?? 0) !== $serie) {
                continue;
            }
            $aluno = $this->montarAluno($item, $curso);
            if ($aluno === null || isset($por_cpf[$aluno['cpf']])) {
                continue;
            }
            $por_cpf[$aluno['cpf']] = $aluno;
        }

        return $this->ordenarPorNome(array_values($por_cpf));
    }

    /**
     * Todos os alunos de cursos integrados ativos no JSON (um por CPF).
     * Inclui cod_curso/serie do primeiro vínculo ativo encontrado.
     * @return list<array>
     */
    public function listarAlunosIntegradosAtivos() {
        $this->carregar();
        $por_cpf = [];
        foreach ($this->iterarAlunosCurso() as $item) {
            $curso = $item['curso'];
            if (!$this->cursoIntegradoAtivo($curso)) {
                continue;
            }
            if ((int) ($curso['serie'] ?? 0) < 1) {
                continue;
            }
            $aluno = $this->montarAluno($item, $curso);
            if ($aluno === null || isset($por_cpf[$aluno['cpf']])) {
                continue;
            }
            $por_cpf[$aluno['cpf']] = $aluno;
        }
        return $this->ordenarPorNome(array_values($por_cpf));
    }

    private function cursoIntegradoAtivo(array $curso) {
        if (!$this->ehIntegrado($curso)) {
            return false;
        }
        $status = strtoupper(trim((string) ($curso['status_discente'] ?? '')));
        return $status === '' || $status === 'ATIVO';
    }

    private function montarAluno(array $item, array $curso) {
        $cpf = $item['cpf'];
        if ($cpf === '' || strlen($cpf) !== 11) {
            return null;
        }
        $perfil = $item['perfil'];
        $nome_social = trim((string) ($perfil['nome_social'] ?? ''));
        $nome = trim((string) ($perfil['nome_completo'] ?? $perfil['nome_civil'] ?? $item['nome_item'] ?? ''));
        if ($nome === '') {
            return null;
        }
        $matricula = (string) ($curso['matricula'] ?? $item['matricula_item'] ?? '');
        $nasc = $perfil['data_nascimento'] ?? null;
        if (is_string($nasc) && preg_match('/^\d{4}-\d{2}-\d{2}/', $nasc)) {
            $nasc = substr($nasc, 0, 10);
        } else {
            $nasc = null;
        }
        return [
            'cpf' => $cpf,
            'nome' => $nome,
            'nome_social' => $nome_social,
            'email' => trim((string) ($perfil['email'] ?? '')),
            'matricula' => $matricula,
            'data_nascimento' => $nasc,
            'cod_curso' => trim((string) ($curso['cod_curso'] ?? '')),
            'serie' => (int) ($curso['serie'] ?? 0),
            'nome_curso' => (string) ($curso['nome_curso'] ?? ''),
        ];
    }

    private function ordenarPorNome(array $lista) {
        usort($lista, static function ($a, $b) {
            return strcasecmp($a['nome'], $b['nome']);
        });
        return $lista;
    }

    private function ehIntegrado(array $curso) {
        $nivel = strtoupper(trim((string) ($curso['nivel'] ?? '')));
        if ($nivel === 'N') {
            return true;
        }
        $desc = mb_strtolower((string) ($curso['nivel_descricao'] ?? ''));
        return strpos($desc, 'integrado') !== false;
    }

    /**
     * @return Generator<int, array{cpf:string,curso:array,perfil:array,nome_item:string,matricula_item:string}>
     */
    private function iterarAlunosCurso() {
        $this->carregar();
        foreach ($this->dados as $item) {
            if (!is_array($item) || (int) ($item['status'] ?? 0) !== 200) {
                continue;
            }
            $dados = $item['dados'] ?? null;
            if (!is_array($dados)) {
                continue;
            }
            $login_item = normalizeCpf($item['login'] ?? '');
            foreach ($dados as $login_key => $perfil) {
                if (!is_array($perfil)) {
                    continue;
                }
                $cpf = normalizeCpf($perfil['login'] ?? ($login_key ?: $login_item));
                if (strlen($cpf) !== 11) {
                    continue;
                }
                foreach ($perfil['cursos'] ?? [] as $curso) {
                    if (!is_array($curso)) {
                        continue;
                    }
                    yield [
                        'cpf' => $cpf,
                        'curso' => $curso,
                        'perfil' => $perfil,
                        'nome_item' => (string) ($item['nome'] ?? ''),
                        'matricula_item' => (string) ($item['matricula'] ?? ''),
                    ];
                }
            }
        }
    }
}
