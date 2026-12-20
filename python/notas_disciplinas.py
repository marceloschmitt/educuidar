#!/usr/bin/env python3
"""Grava as notas por disciplina dos alunos do integrado informadas pelo SIGAA.

O endpoint desempenho devolve numa só chamada todos os alunos do período
letivo (ignora o parâmetro login). Os integrados são anuais, então o período
é {ano_corrente}/0. Etapas do SIGAA: 1, 3 e 5 são os trimestres; 2, 4 e 6 as
recuperações de cada trimestre (vale a maior nota); 7 é o exame final, e com
ele a média final passa a ser 60% da média dos trimestres e 40% do exame. A
média final já vem calculada pelo SIGAA. Chamado ao final de consulta_alunos.py.

    python3 notas_disciplinas.py
    python3 notas_disciplinas.py --dry-run
    python3 notas_disciplinas.py --arquivo resposta_desempenho.json   # sem chamar a API
"""

from __future__ import annotations

import argparse
import json
import sys
from datetime import datetime
from pathlib import Path
from typing import Any
from urllib.parse import quote
from urllib.request import Request, urlopen

import pymysql

from api_auth import USER_AGENT, carregar_env, env_ou_padrao, obter_access_token, ssl_context
from faltas_automaticas import carregar_config_mysql, ler_configuracao, mapear_alunos_por_cpf, normalizar_cpf
from paths import JSON_RESPOSTA_DESEMPENHO, ROOT, garantir_diretorios

ARQUIVO_DDL = ROOT / "sql" / "notas_disciplina.sql"
CAMINHO_DESEMPENHO = "/api/v1/sig/sigaa/alunos/desempenho"
TIMEOUT_SEGUNDOS = 300

COLUNAS_ETAPA = {
    1: "nota_t1",
    2: "recuperacao_t1",
    3: "nota_t2",
    4: "recuperacao_t2",
    5: "nota_t3",
    6: "recuperacao_t3",
    7: "exame",
}
SITUACOES_IGNORADAS = ("CANCELADO", "EXCLUIDA", "TRANCADO")


def _nota(valor: Any) -> float | None:
    try:
        return round(float(valor), 2)
    except (TypeError, ValueError):
        return None


def periodo_integrado(ano: int) -> str:
    return f"{ano}/0"


def consultar_desempenho(env: dict[str, str], token: str, periodo: str) -> list[dict[str, Any]]:
    base = env_ou_padrao(env, "API_BASE_URL", "https://app.ifrs.edu.br").rstrip("/")
    url = f"{base}{CAMINHO_DESEMPENHO}?periodo_letivo={quote(periodo, safe='')}"
    request = Request(
        url,
        headers={
            "Accept": "application/json",
            "Authorization": f"Bearer {token}",
            "User-Agent": USER_AGENT,
        },
        method="GET",
    )
    with urlopen(request, timeout=TIMEOUT_SEGUNDOS, context=ssl_context(env)) as response:
        dados = json.loads(response.read().decode("utf-8"))
    if not isinstance(dados, list):
        raise ValueError(f"Resposta inesperada do desempenho: {str(dados)[:200]}")
    return dados


def extrair_notas(alunos: list[dict[str, Any]]) -> dict[str, dict[str, dict[str, Any]]]:
    """Disciplinas de cada aluno (login = CPF), indexadas pelo código."""
    por_login: dict[str, dict[str, dict[str, Any]]] = {}
    for aluno in alunos:
        if not isinstance(aluno, dict):
            continue
        login = normalizar_cpf(aluno.get("login"))
        if len(login) != 11:
            continue
        disciplinas = por_login.setdefault(login, {})
        for disc in aluno.get("disciplinas") or []:
            if not isinstance(disc, dict):
                continue
            situacao = str(disc.get("situacao_matricula") or "").strip()
            codigo = str(disc.get("cod_disciplina") or "").strip()
            if not codigo or situacao.upper() in SITUACOES_IGNORADAS:
                continue
            linha: dict[str, Any] = {coluna: None for coluna in COLUNAS_ETAPA.values()}
            for item in disc.get("notas") or []:
                coluna = COLUNAS_ETAPA.get(item.get("etapa")) if isinstance(item, dict) else None
                if coluna:
                    linha[coluna] = _nota(item.get("nota"))
            linha.update(
                {
                    "cod_disciplina": codigo[:50],
                    "disciplina_nome": str(disc.get("disciplina") or codigo).strip()[:255],
                    "situacao": situacao[:100] or None,
                    "media_final": _nota(disc.get("media_final")),
                }
            )
            atual = disciplinas.get(codigo)
            # Mesma disciplina duas vezes no período: fica o registro com mais notas lançadas.
            if atual is None or _quantas_notas(linha) > _quantas_notas(atual):
                disciplinas[codigo] = linha
    return por_login


def _quantas_notas(linha: dict[str, Any]) -> int:
    return sum(1 for coluna in COLUNAS_ETAPA.values() if linha[coluna] is not None)


def garantir_tabela(conn) -> None:
    ddl = "\n".join(
        linha for linha in ARQUIVO_DDL.read_text(encoding="utf-8").splitlines()
        if not linha.strip().startswith("--")
    ).strip().rstrip(";")
    with conn.cursor() as cur:
        cur.execute(ddl)


def gravar_notas(
    alunos_api: list[dict[str, Any]] | None = None,
    *,
    env: dict[str, str] | None = None,
    token: str | None = None,
    arquivo_resposta: Path | None = None,
    dry_run: bool = False,
) -> dict[str, Any]:
    """Consulta o desempenho (ou lê arquivo_resposta) e grava notas_disciplina."""
    resumo = {
        "periodo": "",
        "alunos": 0,
        "disciplinas": 0,
        "removidas": 0,
        "fora_do_educuidar": 0,
        "sem_disciplinas": 0,
        "dry_run": dry_run,
    }

    conn = pymysql.connect(**carregar_config_mysql())
    try:
        garantir_tabela(conn)
        ano_corrente = ler_configuracao(conn, "ano_corrente")
        ano = int(ano_corrente) if ano_corrente.isdigit() else datetime.now().year
        resumo["periodo"] = periodo_integrado(ano)

        if alunos_api is None and arquivo_resposta is not None:
            alunos_api = json.loads(arquivo_resposta.read_text(encoding="utf-8"))
        if alunos_api is None:
            env = env if env is not None else carregar_env()
            token = token or obter_access_token(env)
            alunos_api = consultar_desempenho(env, token, resumo["periodo"])
            garantir_diretorios()
            JSON_RESPOSTA_DESEMPENHO.write_text(
                json.dumps(alunos_api, ensure_ascii=False, indent=2), encoding="utf-8"
            )
        if not isinstance(alunos_api, list):
            raise ValueError("A resposta do desempenho deve ser uma lista")

        alunos_cpf = mapear_alunos_por_cpf(conn)

        with conn.cursor() as cur:
            for login, disciplinas in extrair_notas(alunos_api).items():
                aluno = alunos_cpf.get(login)
                if not aluno:
                    resumo["fora_do_educuidar"] += 1
                    continue
                # Resposta sem disciplinas é tratada como falha: mantém o que já está gravado.
                if not disciplinas:
                    resumo["sem_disciplinas"] += 1
                    continue
                aluno_id = int(aluno["id"])
                resumo["alunos"] += 1

                for linha in disciplinas.values():
                    cur.execute(
                        """
                        INSERT INTO notas_disciplina
                            (aluno_id, ano, cod_disciplina, disciplina_nome, situacao,
                             nota_t1, recuperacao_t1, nota_t2, recuperacao_t2,
                             nota_t3, recuperacao_t3, exame, media_final)
                        VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)
                        ON DUPLICATE KEY UPDATE
                            disciplina_nome = VALUES(disciplina_nome),
                            situacao = VALUES(situacao),
                            nota_t1 = VALUES(nota_t1),
                            recuperacao_t1 = VALUES(recuperacao_t1),
                            nota_t2 = VALUES(nota_t2),
                            recuperacao_t2 = VALUES(recuperacao_t2),
                            nota_t3 = VALUES(nota_t3),
                            recuperacao_t3 = VALUES(recuperacao_t3),
                            exame = VALUES(exame),
                            media_final = VALUES(media_final),
                            atualizado_em = CURRENT_TIMESTAMP
                        """,
                        (
                            aluno_id, ano, linha["cod_disciplina"], linha["disciplina_nome"], linha["situacao"],
                            linha["nota_t1"], linha["recuperacao_t1"], linha["nota_t2"], linha["recuperacao_t2"],
                            linha["nota_t3"], linha["recuperacao_t3"], linha["exame"], linha["media_final"],
                        ),
                    )
                    resumo["disciplinas"] += 1

                # Disciplinas que o SIGAA deixou de informar ou cancelou para o aluno.
                sql_remover = "DELETE FROM notas_disciplina WHERE aluno_id = %s AND ano = %s"
                params: list[Any] = [aluno_id, ano]
                if disciplinas:
                    sql_remover += f" AND cod_disciplina NOT IN ({','.join(['%s'] * len(disciplinas))})"
                    params.extend(disciplinas.keys())
                cur.execute(sql_remover, params)
                resumo["removidas"] += int(cur.rowcount)

            cur.execute(
                """
                DELETE nd FROM notas_disciplina nd
                INNER JOIN alunos a ON a.id = nd.aluno_id
                WHERE COALESCE(a.desistente, 0) <> 0
                """
            )
            resumo["removidas"] += int(cur.rowcount)

        if dry_run:
            conn.rollback()
        else:
            conn.commit()
    except Exception:
        conn.rollback()
        raise
    finally:
        conn.close()

    return resumo


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--arquivo", type=Path, default=None, help="Usa uma resposta salva em vez de chamar a API")
    parser.add_argument("--dry-run", action="store_true", help="Calcula sem gravar no banco")
    args = parser.parse_args()

    if args.arquivo is not None and not args.arquivo.exists():
        print(f"Arquivo não encontrado: {args.arquivo}", file=sys.stderr)
        return 1

    resumo = gravar_notas(arquivo_resposta=args.arquivo, dry_run=args.dry_run)
    prefixo = "[dry-run] " if args.dry_run else ""
    print(
        f"{prefixo}Notas por disciplina ({resumo['periodo']}): {resumo['alunos']} aluno(s), "
        f"{resumo['disciplinas']} disciplina(s) gravada(s), {resumo['removidas']} removida(s), "
        f"{resumo['fora_do_educuidar']} aluno(s) do SIGAA sem cadastro ativo no EduCuidar, "
        f"{resumo['sem_disciplinas']} sem disciplinas na resposta (mantidos como estavam)."
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
