<?php
/**
 * Aluno model
 */

class Aluno {
    private $conn;
    private $table = 'alunos';

    public $id;
    public $nome;
    public $nome_social;
    public $email;
    public $telefone_celular;
    public $data_nascimento;
    public $numero_matricula;
    public $cpf;
    public $endereco;
    public $foto;
    public $pessoa_referencia;
    public $telefone_pessoa_referencia;
    public $rede_atendimento;
    public $auxilio_estudantil;
    public $nee;
    public $indigena;
    public $pei;
    public $profissionais_referencia;
    public $outras_observacoes;
    public $identidade_genero;
    public $grupo_familiar;
    public $guarda_legal;
    public $escolaridade_pais_responsaveis;
    public $necessidade_mudanca;
    public $meio_transporte;
    public $razao_escolha_ifrs;
    public $expectativa_estudante_familia;
    public $conhecimento_curso_tecnico;
    public $rede_atendimento_familia;
    public $estabelecimento_ensino_fundamental;
    public $monitoria_atendimento_reprovacao_fundamental;
    public $deficiencia_necessidade_especifica;
    public $necessidade_adequacao_aprendizagem;
    public $medidas_disciplinares;
    public $bullying;
    public $maiores_dificuldades;
    public $acesso_internet_casa;
    public $local_estudo;
    public $rotina_estudo_casa;
    public $habito_leitura;
    public $atividades_extracurriculares;
    public $acompanhamento_tratamento_especializado;
    public $alergias;
    public $medicacao_uso_continuo;
    public $situacao_marcante_vida;
    public $auxilios_direitos_estudantis;
    public $observacoes_assistencia_estudantil;
    public $desistente;
    /** Maior de idade em educação especial (continua precisando de autorização dos responsáveis). */
    public $educacao_especial;
    public $created_at;

    private $coluna_educacao_especial_ok = false;

    public function __construct($db) {
        $this->conn = $db;
    }

    public function garantirColunaEducacaoEspecial() {
        if ($this->coluna_educacao_especial_ok) {
            return;
        }
        try {
            $cols = $this->conn->query("SHOW COLUMNS FROM {$this->table}")->fetchAll(PDO::FETCH_COLUMN);
            if ($cols && in_array('dependente_responsaveis', $cols, true) && !in_array('educacao_especial', $cols, true)) {
                $this->conn->exec(
                    "ALTER TABLE {$this->table}
                     CHANGE COLUMN dependente_responsaveis educacao_especial TINYINT(1) NOT NULL DEFAULT 0"
                );
                $cols = $this->conn->query("SHOW COLUMNS FROM {$this->table}")->fetchAll(PDO::FETCH_COLUMN);
            }
            if ($cols && !in_array('educacao_especial', $cols, true)) {
                $this->conn->exec(
                    "ALTER TABLE {$this->table}
                     ADD COLUMN educacao_especial TINYINT(1) NOT NULL DEFAULT 0
                     AFTER data_nascimento"
                );
            }
        } catch (Throwable $e) {
            // sem permissão ALTER — falha nas queries que usam a coluna
        }
        $this->coluna_educacao_especial_ok = true;
    }

    /** @deprecated Use garantirColunaEducacaoEspecial() */
    public function garantirColunaDependenteResponsaveis() {
        $this->garantirColunaEducacaoEspecial();
    }

    public function setEducacaoEspecial($aluno_id, $educacao_especial) {
        $this->garantirColunaEducacaoEspecial();
        $stmt = $this->conn->prepare(
            "UPDATE {$this->table}
             SET educacao_especial = :flag
             WHERE id = :id"
        );
        $stmt->bindValue(':flag', $educacao_especial ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':id', (int) $aluno_id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() > 0 || $this->getById($aluno_id) !== null;
    }

    /** @deprecated Use setEducacaoEspecial() */
    public function setDependenteResponsaveis($aluno_id, $dependente) {
        return $this->setEducacaoEspecial($aluno_id, $dependente);
    }

    public function create() {
        $query = "INSERT INTO " . $this->table . " 
                  (nome, nome_social, email, telefone_celular, data_nascimento, numero_matricula, cpf, endereco, foto, 
                   pessoa_referencia, telefone_pessoa_referencia, rede_atendimento, auxilio_estudantil, nee, 
                   indigena, pei, profissionais_referencia, outras_observacoes,
                   identidade_genero, grupo_familiar, guarda_legal, escolaridade_pais_responsaveis, necessidade_mudanca,
                   meio_transporte, razao_escolha_ifrs, expectativa_estudante_familia, conhecimento_curso_tecnico, rede_atendimento_familia,
                   estabelecimento_ensino_fundamental, monitoria_atendimento_reprovacao_fundamental, deficiencia_necessidade_especifica, necessidade_adequacao_aprendizagem,
                   medidas_disciplinares, bullying, maiores_dificuldades, acesso_internet_casa, local_estudo, rotina_estudo_casa, habito_leitura, atividades_extracurriculares,
                   acompanhamento_tratamento_especializado, alergias, medicacao_uso_continuo, situacao_marcante_vida, auxilios_direitos_estudantis, observacoes_assistencia_estudantil, desistente) 
                  VALUES (:nome, :nome_social, :email, :telefone_celular, :data_nascimento, :numero_matricula, :cpf, :endereco, :foto, 
                          :pessoa_referencia, :telefone_pessoa_referencia, :rede_atendimento, :auxilio_estudantil, :nee, 
                          :indigena, :pei, :profissionais_referencia, :outras_observacoes,
                          :identidade_genero, :grupo_familiar, :guarda_legal, :escolaridade_pais_responsaveis, :necessidade_mudanca,
                          :meio_transporte, :razao_escolha_ifrs, :expectativa_estudante_familia, :conhecimento_curso_tecnico, :rede_atendimento_familia,
                          :estabelecimento_ensino_fundamental, :monitoria_atendimento_reprovacao_fundamental, :deficiencia_necessidade_especifica, :necessidade_adequacao_aprendizagem,
                          :medidas_disciplinares, :bullying, :maiores_dificuldades, :acesso_internet_casa, :local_estudo, :rotina_estudo_casa, :habito_leitura, :atividades_extracurriculares,
                          :acompanhamento_tratamento_especializado, :alergias, :medicacao_uso_continuo, :situacao_marcante_vida, :auxilios_direitos_estudantis, :observacoes_assistencia_estudantil, :desistente)";

        $stmt = $this->conn->prepare($query);

        $stmt->bindParam(':nome', $this->nome);
        $nome_social = !empty($this->nome_social) ? $this->nome_social : null;
        $stmt->bindParam(':nome_social', $nome_social);
        $email = !empty($this->email) ? $this->email : null;
        $stmt->bindParam(':email', $email);
        $telefone = !empty($this->telefone_celular) ? $this->telefone_celular : null;
        $stmt->bindParam(':telefone_celular', $telefone);
        $data_nascimento = !empty($this->data_nascimento) ? $this->data_nascimento : null;
        $stmt->bindParam(':data_nascimento', $data_nascimento);
        $numero_matricula = !empty($this->numero_matricula) ? $this->numero_matricula : null;
        $stmt->bindParam(':numero_matricula', $numero_matricula);
        $cpf = !empty($this->cpf) ? $this->cpf : null;
        $stmt->bindParam(':cpf', $cpf);
        $endereco = !empty($this->endereco) ? $this->endereco : null;
        $stmt->bindParam(':endereco', $endereco);
        $foto = !empty($this->foto) ? $this->foto : null;
        $stmt->bindParam(':foto', $foto);
        
        $pessoa_referencia = !empty($this->pessoa_referencia) ? $this->pessoa_referencia : null;
        $stmt->bindParam(':pessoa_referencia', $pessoa_referencia);
        $telefone_pessoa_referencia = !empty($this->telefone_pessoa_referencia) ? $this->telefone_pessoa_referencia : null;
        $stmt->bindParam(':telefone_pessoa_referencia', $telefone_pessoa_referencia);
        $rede_atendimento = !empty($this->rede_atendimento) ? $this->rede_atendimento : null;
        $stmt->bindParam(':rede_atendimento', $rede_atendimento);
        $auxilio_estudantil = isset($this->auxilio_estudantil) ? ($this->auxilio_estudantil ? 1 : 0) : 0;
        $stmt->bindParam(':auxilio_estudantil', $auxilio_estudantil, PDO::PARAM_INT);
        $nee = !empty($this->nee) ? $this->nee : null;
        $stmt->bindParam(':nee', $nee);
        $indigena = isset($this->indigena) ? ($this->indigena ? 1 : 0) : 0;
        $stmt->bindParam(':indigena', $indigena, PDO::PARAM_INT);
        $pei = isset($this->pei) ? ($this->pei ? 1 : 0) : 0;
        $stmt->bindParam(':pei', $pei, PDO::PARAM_INT);
        $profissionais_referencia = !empty($this->profissionais_referencia) ? $this->profissionais_referencia : null;
        $stmt->bindParam(':profissionais_referencia', $profissionais_referencia);
        $outras_observacoes = !empty($this->outras_observacoes) ? $this->outras_observacoes : null;
        $stmt->bindParam(':outras_observacoes', $outras_observacoes);
        $identidade_genero = !empty($this->identidade_genero) ? $this->identidade_genero : null;
        $stmt->bindParam(':identidade_genero', $identidade_genero);
        $grupo_familiar = !empty($this->grupo_familiar) ? $this->grupo_familiar : null;
        $stmt->bindParam(':grupo_familiar', $grupo_familiar);
        $guarda_legal = !empty($this->guarda_legal) ? $this->guarda_legal : null;
        $stmt->bindParam(':guarda_legal', $guarda_legal);
        $escolaridade_pais_responsaveis = !empty($this->escolaridade_pais_responsaveis) ? $this->escolaridade_pais_responsaveis : null;
        $stmt->bindParam(':escolaridade_pais_responsaveis', $escolaridade_pais_responsaveis);
        $necessidade_mudanca = !empty($this->necessidade_mudanca) ? $this->necessidade_mudanca : null;
        $stmt->bindParam(':necessidade_mudanca', $necessidade_mudanca);
        $meio_transporte = !empty($this->meio_transporte) ? $this->meio_transporte : null;
        $stmt->bindParam(':meio_transporte', $meio_transporte);
        $razao_escolha_ifrs = !empty($this->razao_escolha_ifrs) ? $this->razao_escolha_ifrs : null;
        $stmt->bindParam(':razao_escolha_ifrs', $razao_escolha_ifrs);
        $expectativa_estudante_familia = !empty($this->expectativa_estudante_familia) ? $this->expectativa_estudante_familia : null;
        $stmt->bindParam(':expectativa_estudante_familia', $expectativa_estudante_familia);
        $conhecimento_curso_tecnico = !empty($this->conhecimento_curso_tecnico) ? $this->conhecimento_curso_tecnico : null;
        $stmt->bindParam(':conhecimento_curso_tecnico', $conhecimento_curso_tecnico);
        $rede_atendimento_familia = !empty($this->rede_atendimento_familia) ? $this->rede_atendimento_familia : null;
        $stmt->bindParam(':rede_atendimento_familia', $rede_atendimento_familia);
        $estabelecimento_ensino_fundamental = !empty($this->estabelecimento_ensino_fundamental) ? $this->estabelecimento_ensino_fundamental : null;
        $stmt->bindParam(':estabelecimento_ensino_fundamental', $estabelecimento_ensino_fundamental);
        $monitoria_atendimento_reprovacao_fundamental = !empty($this->monitoria_atendimento_reprovacao_fundamental) ? $this->monitoria_atendimento_reprovacao_fundamental : null;
        $stmt->bindParam(':monitoria_atendimento_reprovacao_fundamental', $monitoria_atendimento_reprovacao_fundamental);
        $deficiencia_necessidade_especifica = !empty($this->deficiencia_necessidade_especifica) ? $this->deficiencia_necessidade_especifica : null;
        $stmt->bindParam(':deficiencia_necessidade_especifica', $deficiencia_necessidade_especifica);
        $necessidade_adequacao_aprendizagem = !empty($this->necessidade_adequacao_aprendizagem) ? $this->necessidade_adequacao_aprendizagem : null;
        $stmt->bindParam(':necessidade_adequacao_aprendizagem', $necessidade_adequacao_aprendizagem);
        $medidas_disciplinares = !empty($this->medidas_disciplinares) ? $this->medidas_disciplinares : null;
        $stmt->bindParam(':medidas_disciplinares', $medidas_disciplinares);
        $bullying = !empty($this->bullying) ? $this->bullying : null;
        $stmt->bindParam(':bullying', $bullying);
        $maiores_dificuldades = !empty($this->maiores_dificuldades) ? $this->maiores_dificuldades : null;
        $stmt->bindParam(':maiores_dificuldades', $maiores_dificuldades);
        $acesso_internet_casa = !empty($this->acesso_internet_casa) ? $this->acesso_internet_casa : null;
        $stmt->bindParam(':acesso_internet_casa', $acesso_internet_casa);
        $local_estudo = !empty($this->local_estudo) ? $this->local_estudo : null;
        $stmt->bindParam(':local_estudo', $local_estudo);
        $rotina_estudo_casa = !empty($this->rotina_estudo_casa) ? $this->rotina_estudo_casa : null;
        $stmt->bindParam(':rotina_estudo_casa', $rotina_estudo_casa);
        $habito_leitura = !empty($this->habito_leitura) ? $this->habito_leitura : null;
        $stmt->bindParam(':habito_leitura', $habito_leitura);
        $atividades_extracurriculares = !empty($this->atividades_extracurriculares) ? $this->atividades_extracurriculares : null;
        $stmt->bindParam(':atividades_extracurriculares', $atividades_extracurriculares);
        $acompanhamento_tratamento_especializado = !empty($this->acompanhamento_tratamento_especializado) ? $this->acompanhamento_tratamento_especializado : null;
        $stmt->bindParam(':acompanhamento_tratamento_especializado', $acompanhamento_tratamento_especializado);
        $alergias = !empty($this->alergias) ? $this->alergias : null;
        $stmt->bindParam(':alergias', $alergias);
        $medicacao_uso_continuo = !empty($this->medicacao_uso_continuo) ? $this->medicacao_uso_continuo : null;
        $stmt->bindParam(':medicacao_uso_continuo', $medicacao_uso_continuo);
        $situacao_marcante_vida = !empty($this->situacao_marcante_vida) ? $this->situacao_marcante_vida : null;
        $stmt->bindParam(':situacao_marcante_vida', $situacao_marcante_vida);
        $auxilios_direitos_estudantis = !empty($this->auxilios_direitos_estudantis) ? $this->auxilios_direitos_estudantis : null;
        $stmt->bindParam(':auxilios_direitos_estudantis', $auxilios_direitos_estudantis);
        $observacoes_assistencia_estudantil = !empty($this->observacoes_assistencia_estudantil) ? $this->observacoes_assistencia_estudantil : null;
        $stmt->bindParam(':observacoes_assistencia_estudantil', $observacoes_assistencia_estudantil);
        $desistente = isset($this->desistente) ? ($this->desistente ? 1 : 0) : 0;
        $stmt->bindParam(':desistente', $desistente, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $this->id = $this->conn->lastInsertId();
            return true;
        }
        return false;
    }

    public function getAll($apenas_ativos = true) {
        $query = "SELECT a.* FROM " . $this->table . " a";
        if ($apenas_ativos) {
            $query .= " WHERE COALESCE(a.desistente, 0) = 0";
        }
        $query .= " ORDER BY COALESCE(NULLIF(a.nome_social, ''), a.nome) ASC";

        $stmt = $this->conn->prepare($query);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * Retorna apenas alunos marcados como desistentes.
     */
    public function getDesistentes() {
        $query = "SELECT a.* FROM " . $this->table . " a
                  WHERE a.desistente = 1
                  ORDER BY COALESCE(NULLIF(a.nome_social, ''), a.nome) ASC";

        $stmt = $this->conn->prepare($query);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function getById($id) {
        $query = "SELECT a.* FROM " . $this->table . " a
                  WHERE a.id = :id LIMIT 1";

        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id);
        $stmt->execute();

        return $stmt->fetch();
    }

    public function findByCpf($cpf) {
        $cpf = normalizeCpf($cpf);
        if (strlen($cpf) !== 11) {
            return null;
        }
        $stmt = $this->conn->prepare(
            "SELECT a.* FROM {$this->table} a
             WHERE REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(a.cpf, ''), '.', ''), '-', ''), ' ', ''), '/', '') = :cpf
             LIMIT 1"
        );
        $stmt->bindValue(':cpf', $cpf);
        $stmt->execute();
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Cria aluno mínimo a partir do snapshot SIGAA (nome, CPF, e-mail, matrícula, nascimento).
     */
    public function createBasicoSigaa(array $dados) {
        $nome = trim((string) ($dados['nome'] ?? ''));
        $cpf = normalizeCpf($dados['cpf'] ?? '');
        if ($nome === '' || strlen($cpf) !== 11) {
            return false;
        }
        $nome_social = trim((string) ($dados['nome_social'] ?? ''));
        $email = trim((string) ($dados['email'] ?? ''));
        $matricula = trim((string) ($dados['matricula'] ?? $dados['numero_matricula'] ?? ''));
        $nasc = trim((string) ($dados['data_nascimento'] ?? ''));
        if ($nasc !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $nasc)) {
            $nasc = '';
        }

        $stmt = $this->conn->prepare(
            "INSERT INTO {$this->table}
                (nome, nome_social, email, data_nascimento, numero_matricula, cpf, desistente)
             VALUES
                (:nome, :nome_social, :email, :nasc, :matricula, :cpf, 0)"
        );
        $stmt->bindValue(':nome', $nome);
        $stmt->bindValue(':nome_social', $nome_social !== '' ? $nome_social : null);
        $stmt->bindValue(':email', $email !== '' ? $email : null);
        $stmt->bindValue(':nasc', $nasc !== '' ? $nasc : null);
        $stmt->bindValue(':matricula', $matricula !== '' ? $matricula : null);
        $stmt->bindValue(':cpf', $cpf);
        if (!$stmt->execute()) {
            return false;
        }
        $this->id = (int) $this->conn->lastInsertId();
        return true;
    }

    /**
     * Atualiza campos básicos quando diferem do SIGAA (não apaga dados locais extras).
     * @return list<string> campos alterados
     */
    public function atualizarBasicoSigaa($aluno_id, array $dados) {
        $atual = $this->getById($aluno_id);
        if (!$atual) {
            return [];
        }
        $sets = [];
        $params = [':id' => (int) $aluno_id];
        $alterados = [];

        $nome = trim((string) ($dados['nome'] ?? ''));
        if ($nome !== '' && mb_strtolower(trim((string) $atual['nome'])) !== mb_strtolower($nome)) {
            $sets[] = 'nome = :nome';
            $params[':nome'] = $nome;
            $alterados[] = 'nome';
        }
        $nome_social = trim((string) ($dados['nome_social'] ?? ''));
        if ($nome_social !== '' && trim((string) ($atual['nome_social'] ?? '')) !== $nome_social) {
            $sets[] = 'nome_social = :nome_social';
            $params[':nome_social'] = $nome_social;
            $alterados[] = 'nome_social';
        }
        $email = trim((string) ($dados['email'] ?? ''));
        if ($email !== '' && mb_strtolower(trim((string) ($atual['email'] ?? ''))) !== mb_strtolower($email)) {
            $sets[] = 'email = :email';
            $params[':email'] = $email;
            $alterados[] = 'email';
        }
        $matricula = trim((string) ($dados['matricula'] ?? $dados['numero_matricula'] ?? ''));
        if ($matricula !== '' && trim((string) ($atual['numero_matricula'] ?? '')) !== $matricula) {
            $sets[] = 'numero_matricula = :matricula';
            $params[':matricula'] = $matricula;
            $alterados[] = 'matricula';
        }
        $nasc = trim((string) ($dados['data_nascimento'] ?? ''));
        if ($nasc !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $nasc)
            && substr((string) ($atual['data_nascimento'] ?? ''), 0, 10) !== $nasc) {
            $sets[] = 'data_nascimento = :nasc';
            $params[':nasc'] = $nasc;
            $alterados[] = 'data_nascimento';
        }
        $cpf = normalizeCpf($dados['cpf'] ?? '');
        if (strlen($cpf) === 11 && normalizeCpf($atual['cpf'] ?? '') !== $cpf) {
            $sets[] = 'cpf = :cpf';
            $params[':cpf'] = $cpf;
            $alterados[] = 'cpf';
        }

        if (empty($sets)) {
            return [];
        }
        $stmt = $this->conn->prepare(
            "UPDATE {$this->table} SET " . implode(', ', $sets) . " WHERE id = :id"
        );
        $stmt->execute($params);
        return $alterados;
    }

    public function update() {
        $query = "UPDATE " . $this->table . " 
                  SET nome = :nome, 
                      nome_social = :nome_social,
                      email = :email,
                      telefone_celular = :telefone_celular,
                      data_nascimento = :data_nascimento,
                      numero_matricula = :numero_matricula,
                      cpf = :cpf,
                      endereco = :endereco,
                      foto = :foto,
                      pessoa_referencia = :pessoa_referencia,
                      telefone_pessoa_referencia = :telefone_pessoa_referencia,
                      rede_atendimento = :rede_atendimento,
                      auxilio_estudantil = :auxilio_estudantil,
                      nee = :nee,
                      indigena = :indigena,
                      pei = :pei,
                      profissionais_referencia = :profissionais_referencia,
                      outras_observacoes = :outras_observacoes,
                      identidade_genero = :identidade_genero,
                      grupo_familiar = :grupo_familiar,
                      guarda_legal = :guarda_legal,
                      escolaridade_pais_responsaveis = :escolaridade_pais_responsaveis,
                      necessidade_mudanca = :necessidade_mudanca,
                      meio_transporte = :meio_transporte,
                      razao_escolha_ifrs = :razao_escolha_ifrs,
                      expectativa_estudante_familia = :expectativa_estudante_familia,
                      conhecimento_curso_tecnico = :conhecimento_curso_tecnico,
                      rede_atendimento_familia = :rede_atendimento_familia,
                      estabelecimento_ensino_fundamental = :estabelecimento_ensino_fundamental,
                      monitoria_atendimento_reprovacao_fundamental = :monitoria_atendimento_reprovacao_fundamental,
                      deficiencia_necessidade_especifica = :deficiencia_necessidade_especifica,
                      necessidade_adequacao_aprendizagem = :necessidade_adequacao_aprendizagem,
                      medidas_disciplinares = :medidas_disciplinares,
                      bullying = :bullying,
                      maiores_dificuldades = :maiores_dificuldades,
                      acesso_internet_casa = :acesso_internet_casa,
                      local_estudo = :local_estudo,
                      rotina_estudo_casa = :rotina_estudo_casa,
                      habito_leitura = :habito_leitura,
                      atividades_extracurriculares = :atividades_extracurriculares,
                      acompanhamento_tratamento_especializado = :acompanhamento_tratamento_especializado,
                      alergias = :alergias,
                      medicacao_uso_continuo = :medicacao_uso_continuo,
                      situacao_marcante_vida = :situacao_marcante_vida,
                      auxilios_direitos_estudantis = :auxilios_direitos_estudantis,
                      observacoes_assistencia_estudantil = :observacoes_assistencia_estudantil,
                      desistente = :desistente
                  WHERE id = :id";

        $stmt = $this->conn->prepare($query);

        $stmt->bindParam(':id', $this->id);
        $stmt->bindParam(':nome', $this->nome);
        $nome_social = !empty($this->nome_social) ? $this->nome_social : null;
        $stmt->bindParam(':nome_social', $nome_social);
        $email = !empty($this->email) ? $this->email : null;
        $stmt->bindParam(':email', $email);
        $telefone = !empty($this->telefone_celular) ? $this->telefone_celular : null;
        $stmt->bindParam(':telefone_celular', $telefone);
        $data_nascimento = !empty($this->data_nascimento) ? $this->data_nascimento : null;
        $stmt->bindParam(':data_nascimento', $data_nascimento);
        $numero_matricula = !empty($this->numero_matricula) ? $this->numero_matricula : null;
        $stmt->bindParam(':numero_matricula', $numero_matricula);
        $cpf = !empty($this->cpf) ? $this->cpf : null;
        $stmt->bindParam(':cpf', $cpf);
        $endereco = !empty($this->endereco) ? $this->endereco : null;
        $stmt->bindParam(':endereco', $endereco);
        $foto = !empty($this->foto) ? $this->foto : null;
        $stmt->bindParam(':foto', $foto);
        
        $pessoa_referencia = !empty($this->pessoa_referencia) ? $this->pessoa_referencia : null;
        $stmt->bindParam(':pessoa_referencia', $pessoa_referencia);
        $telefone_pessoa_referencia = !empty($this->telefone_pessoa_referencia) ? $this->telefone_pessoa_referencia : null;
        $stmt->bindParam(':telefone_pessoa_referencia', $telefone_pessoa_referencia);
        $rede_atendimento = !empty($this->rede_atendimento) ? $this->rede_atendimento : null;
        $stmt->bindParam(':rede_atendimento', $rede_atendimento);
        $auxilio_estudantil = isset($this->auxilio_estudantil) ? ($this->auxilio_estudantil ? 1 : 0) : 0;
        $stmt->bindParam(':auxilio_estudantil', $auxilio_estudantil, PDO::PARAM_INT);
        $nee = !empty($this->nee) ? $this->nee : null;
        $stmt->bindParam(':nee', $nee);
        $indigena = isset($this->indigena) ? ($this->indigena ? 1 : 0) : 0;
        $stmt->bindParam(':indigena', $indigena, PDO::PARAM_INT);
        $pei = isset($this->pei) ? ($this->pei ? 1 : 0) : 0;
        $stmt->bindParam(':pei', $pei, PDO::PARAM_INT);
        $profissionais_referencia = !empty($this->profissionais_referencia) ? $this->profissionais_referencia : null;
        $stmt->bindParam(':profissionais_referencia', $profissionais_referencia);
        $outras_observacoes = !empty($this->outras_observacoes) ? $this->outras_observacoes : null;
        $stmt->bindParam(':outras_observacoes', $outras_observacoes);
        $identidade_genero = !empty($this->identidade_genero) ? $this->identidade_genero : null;
        $stmt->bindParam(':identidade_genero', $identidade_genero);
        $grupo_familiar = !empty($this->grupo_familiar) ? $this->grupo_familiar : null;
        $stmt->bindParam(':grupo_familiar', $grupo_familiar);
        $guarda_legal = !empty($this->guarda_legal) ? $this->guarda_legal : null;
        $stmt->bindParam(':guarda_legal', $guarda_legal);
        $escolaridade_pais_responsaveis = !empty($this->escolaridade_pais_responsaveis) ? $this->escolaridade_pais_responsaveis : null;
        $stmt->bindParam(':escolaridade_pais_responsaveis', $escolaridade_pais_responsaveis);
        $necessidade_mudanca = !empty($this->necessidade_mudanca) ? $this->necessidade_mudanca : null;
        $stmt->bindParam(':necessidade_mudanca', $necessidade_mudanca);
        $meio_transporte = !empty($this->meio_transporte) ? $this->meio_transporte : null;
        $stmt->bindParam(':meio_transporte', $meio_transporte);
        $razao_escolha_ifrs = !empty($this->razao_escolha_ifrs) ? $this->razao_escolha_ifrs : null;
        $stmt->bindParam(':razao_escolha_ifrs', $razao_escolha_ifrs);
        $expectativa_estudante_familia = !empty($this->expectativa_estudante_familia) ? $this->expectativa_estudante_familia : null;
        $stmt->bindParam(':expectativa_estudante_familia', $expectativa_estudante_familia);
        $conhecimento_curso_tecnico = !empty($this->conhecimento_curso_tecnico) ? $this->conhecimento_curso_tecnico : null;
        $stmt->bindParam(':conhecimento_curso_tecnico', $conhecimento_curso_tecnico);
        $rede_atendimento_familia = !empty($this->rede_atendimento_familia) ? $this->rede_atendimento_familia : null;
        $stmt->bindParam(':rede_atendimento_familia', $rede_atendimento_familia);
        $estabelecimento_ensino_fundamental = !empty($this->estabelecimento_ensino_fundamental) ? $this->estabelecimento_ensino_fundamental : null;
        $stmt->bindParam(':estabelecimento_ensino_fundamental', $estabelecimento_ensino_fundamental);
        $monitoria_atendimento_reprovacao_fundamental = !empty($this->monitoria_atendimento_reprovacao_fundamental) ? $this->monitoria_atendimento_reprovacao_fundamental : null;
        $stmt->bindParam(':monitoria_atendimento_reprovacao_fundamental', $monitoria_atendimento_reprovacao_fundamental);
        $deficiencia_necessidade_especifica = !empty($this->deficiencia_necessidade_especifica) ? $this->deficiencia_necessidade_especifica : null;
        $stmt->bindParam(':deficiencia_necessidade_especifica', $deficiencia_necessidade_especifica);
        $necessidade_adequacao_aprendizagem = !empty($this->necessidade_adequacao_aprendizagem) ? $this->necessidade_adequacao_aprendizagem : null;
        $stmt->bindParam(':necessidade_adequacao_aprendizagem', $necessidade_adequacao_aprendizagem);
        $medidas_disciplinares = !empty($this->medidas_disciplinares) ? $this->medidas_disciplinares : null;
        $stmt->bindParam(':medidas_disciplinares', $medidas_disciplinares);
        $bullying = !empty($this->bullying) ? $this->bullying : null;
        $stmt->bindParam(':bullying', $bullying);
        $maiores_dificuldades = !empty($this->maiores_dificuldades) ? $this->maiores_dificuldades : null;
        $stmt->bindParam(':maiores_dificuldades', $maiores_dificuldades);
        $acesso_internet_casa = !empty($this->acesso_internet_casa) ? $this->acesso_internet_casa : null;
        $stmt->bindParam(':acesso_internet_casa', $acesso_internet_casa);
        $local_estudo = !empty($this->local_estudo) ? $this->local_estudo : null;
        $stmt->bindParam(':local_estudo', $local_estudo);
        $rotina_estudo_casa = !empty($this->rotina_estudo_casa) ? $this->rotina_estudo_casa : null;
        $stmt->bindParam(':rotina_estudo_casa', $rotina_estudo_casa);
        $habito_leitura = !empty($this->habito_leitura) ? $this->habito_leitura : null;
        $stmt->bindParam(':habito_leitura', $habito_leitura);
        $atividades_extracurriculares = !empty($this->atividades_extracurriculares) ? $this->atividades_extracurriculares : null;
        $stmt->bindParam(':atividades_extracurriculares', $atividades_extracurriculares);
        $acompanhamento_tratamento_especializado = !empty($this->acompanhamento_tratamento_especializado) ? $this->acompanhamento_tratamento_especializado : null;
        $stmt->bindParam(':acompanhamento_tratamento_especializado', $acompanhamento_tratamento_especializado);
        $alergias = !empty($this->alergias) ? $this->alergias : null;
        $stmt->bindParam(':alergias', $alergias);
        $medicacao_uso_continuo = !empty($this->medicacao_uso_continuo) ? $this->medicacao_uso_continuo : null;
        $stmt->bindParam(':medicacao_uso_continuo', $medicacao_uso_continuo);
        $situacao_marcante_vida = !empty($this->situacao_marcante_vida) ? $this->situacao_marcante_vida : null;
        $stmt->bindParam(':situacao_marcante_vida', $situacao_marcante_vida);
        $auxilios_direitos_estudantis = !empty($this->auxilios_direitos_estudantis) ? $this->auxilios_direitos_estudantis : null;
        $stmt->bindParam(':auxilios_direitos_estudantis', $auxilios_direitos_estudantis);
        $observacoes_assistencia_estudantil = !empty($this->observacoes_assistencia_estudantil) ? $this->observacoes_assistencia_estudantil : null;
        $stmt->bindParam(':observacoes_assistencia_estudantil', $observacoes_assistencia_estudantil);
        $desistente = isset($this->desistente) ? ($this->desistente ? 1 : 0) : 0;
        $stmt->bindParam(':desistente', $desistente, PDO::PARAM_INT);

        if ($stmt->execute()) {
            return true;
        }
        return false;
    }

    public function delete() {
        $query = "DELETE FROM " . $this->table . " WHERE id = :id";

        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $this->id);

        if ($stmt->execute()) {
            return true;
        }
        return false;
    }

    public function getTurmasAluno($aluno_id) {
        $query = "SELECT t.*, at.created_at as associado_em
                  FROM aluno_turmas at
                  INNER JOIN turmas t ON at.turma_id = t.id
                  WHERE at.aluno_id = :aluno_id
                  ORDER BY t.ano_civil DESC, t.ano_curso ASC";

        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':aluno_id', $aluno_id);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function adicionarTurmaAluno($aluno_id, $turma_id) {
        $query = "INSERT INTO aluno_turmas (aluno_id, turma_id) 
                  VALUES (:aluno_id, :turma_id)
                  ON DUPLICATE KEY UPDATE aluno_id = aluno_id";

        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':aluno_id', $aluno_id);
        $stmt->bindParam(':turma_id', $turma_id);

        return $stmt->execute();
    }

    public function removerTurmaAluno($aluno_id, $turma_id) {
        $query = "DELETE FROM aluno_turmas WHERE aluno_id = :aluno_id AND turma_id = :turma_id";

        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':aluno_id', $aluno_id);
        $stmt->bindParam(':turma_id', $turma_id);

        return $stmt->execute();
    }

    /**
     * Alunos ativos com 18 anos ou mais na data de referência (padrão: hoje),
     * com turma do ano civil informado quando houver.
     */
    public function listMaioresIdade($ano_civil = null, $referencia = null) {
        $this->garantirColunaEducacaoEspecial();
        $ref = $referencia ? substr((string) $referencia, 0, 10) : date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ref)) {
            $ref = date('Y-m-d');
        }
        $ref_sql = $this->conn->quote($ref);

        // Subconsulta evita duplicar aluno quando há vínculo com turmas de outros anos.
        $select_turma = 'NULL AS turma_id, NULL AS ano_curso, NULL AS curso_nome';
        $params = [];
        if ($ano_civil !== null) {
            $select_turma = "(
                    SELECT t.id
                    FROM aluno_turmas at
                    INNER JOIN turmas t ON t.id = at.turma_id AND t.ano_civil = :ano_civil_id
                    WHERE at.aluno_id = a.id
                    ORDER BY t.id ASC
                    LIMIT 1
                 ) AS turma_id,
                 (
                    SELECT t.ano_curso
                    FROM aluno_turmas at
                    INNER JOIN turmas t ON t.id = at.turma_id AND t.ano_civil = :ano_civil_ano
                    WHERE at.aluno_id = a.id
                    ORDER BY t.id ASC
                    LIMIT 1
                 ) AS ano_curso,
                 (
                    SELECT c.nome
                    FROM aluno_turmas at
                    INNER JOIN turmas t ON t.id = at.turma_id AND t.ano_civil = :ano_civil_curso
                    INNER JOIN cursos c ON c.id = t.curso_id
                    WHERE at.aluno_id = a.id
                    ORDER BY t.id ASC
                    LIMIT 1
                 ) AS curso_nome";
            $params[':ano_civil_id'] = (int) $ano_civil;
            $params[':ano_civil_ano'] = (int) $ano_civil;
            $params[':ano_civil_curso'] = (int) $ano_civil;
        }

        $query = "SELECT a.id,
                         COALESCE(NULLIF(a.nome_social, ''), a.nome) AS nome,
                         a.nome AS nome_civil,
                         a.numero_matricula,
                         a.data_nascimento,
                         COALESCE(a.educacao_especial, 0) AS educacao_especial,
                         TIMESTAMPDIFF(YEAR, a.data_nascimento, {$ref_sql}) AS idade,
                         {$select_turma}
                  FROM " . $this->table . " a
                  WHERE COALESCE(a.desistente, 0) = 0
                    AND a.data_nascimento IS NOT NULL
                    AND a.data_nascimento > '1900-01-01'
                    AND TIMESTAMPDIFF(YEAR, a.data_nascimento, {$ref_sql}) >= 18
                  ORDER BY COALESCE(a.educacao_especial, 0) DESC, nome ASC";

        $stmt = $this->conn->prepare($query);
        foreach ($params as $chave => $valor) {
            $stmt->bindValue($chave, $valor, PDO::PARAM_INT);
        }
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @param list<int>|null $turma_ids_escopo Se array, só alunos dessas turmas.
     */
    public function getAlunosTurmasAnoCorrente($ano_corrente, $turma_id = null, $curso_id = null, $turma_ids_escopo = null) {
        $query = "SELECT DISTINCT a.*, 
                  t.id as turma_id, t.ano_civil, t.ano_curso,
                  c.id as curso_id, c.nome as curso_nome
                  FROM " . $this->table . " a
                  INNER JOIN aluno_turmas at ON a.id = at.aluno_id
                  INNER JOIN turmas t ON at.turma_id = t.id
                  INNER JOIN cursos c ON t.curso_id = c.id
                  WHERE t.ano_civil = :ano_corrente
                    AND COALESCE(a.desistente, 0) = 0";
        
        $params = [':ano_corrente' => $ano_corrente];
        
        if ($turma_id) {
            $query .= " AND t.id = :turma_id";
            $params[':turma_id'] = $turma_id;
        }
        
        if ($curso_id) {
            $query .= " AND c.id = :curso_id";
            $params[':curso_id'] = $curso_id;
        }

        if (is_array($turma_ids_escopo)) {
            $turma_ids_escopo = array_values(array_unique(array_filter(array_map('intval', $turma_ids_escopo))));
            if (empty($turma_ids_escopo)) {
                return [];
            }
            $placeholders = [];
            foreach ($turma_ids_escopo as $i => $id) {
                $chave = ':escopo' . $i;
                $placeholders[] = $chave;
                $params[$chave] = $id;
            }
            $query .= ' AND t.id IN (' . implode(',', $placeholders) . ')';
        }
        
        $query .= " ORDER BY c.nome ASC, t.ano_curso ASC, COALESCE(NULLIF(a.nome_social, ''), a.nome) ASC";

        $stmt = $this->conn->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /** True se o aluno está em ao menos uma das turmas informadas. */
    public function pertenceAsTurmas($aluno_id, array $turma_ids) {
        $aluno_id = (int) $aluno_id;
        $turma_ids = array_values(array_unique(array_filter(array_map('intval', $turma_ids))));
        if ($aluno_id < 1 || empty($turma_ids)) {
            return false;
        }
        $placeholders = implode(',', array_fill(0, count($turma_ids), '?'));
        $stmt = $this->conn->prepare(
            "SELECT 1 FROM aluno_turmas
             WHERE aluno_id = ?
               AND turma_id IN ($placeholders)
             LIMIT 1"
        );
        $stmt->execute(array_merge([$aluno_id], $turma_ids));
        return (bool) $stmt->fetchColumn();
    }
}
?>

