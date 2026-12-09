#!/usr/bin/env python3
"""Insere usuários a partir dos docentes retornados pelo SIGAA.

Consulta o SIGAA por matrícula (mesmo formato da grade: com disciplinas e
docentes), deduplica os docentes e cria em `users` (LDAP) os que ainda não
existem, no tipo de usuário informado. Quem já existe não é alterado (só
recebe o tipo, se ainda não tiver).

Uso:
    python3 inserir_professores.py
    python3 inserir_professores.py --dry-run
    python3 inserir_professores.py --tipo-usuario Professor
"""

from __future__ import annotations

import argparse
import re
import sys
import unicodedata
from typing import Any
from urllib.error import HTTPError, URLError

try:
    import pymysql
except ImportError:
    print("Instale o pacote pymysql: pip install pymysql", file=sys.stderr)
    sys.exit(1)

from api_auth import carregar_config_api, carregar_config_mysql

TIPO_USUARIO_PADRAO = "Professor"
DOMINIO_EMAIL_PADRAO = "poa.ifrs.edu.br"
PARTICULAS = {"de", "da", "do", "das", "dos", "e"}


def formatar_nome(nome: str) -> str:
    palavras = nome.strip().lower().split()
    formatadas = []
    for i, palavra in enumerate(palavras):
        if i > 0 and palavra in PARTICULAS:
            formatadas.append(palavra)
        else:
            formatadas.append(
                re.sub(r"(^|[-'’])(\w)", lambda m: m.group(1) + m.group(2).upper(), palavra)
            )
    return " ".join(formatadas)


def chave_ordenacao(nome: str) -> str:
    sem_acento = unicodedata.normalize("NFKD", nome)
    return "".join(c for c in sem_acento if not unicodedata.combining(c)).lower()


def chave_nome(nome: str) -> str:
    return " ".join(chave_ordenacao(nome).split())


def primeiro_e_ultimo(nome: str) -> tuple[str, str]:
    palavras = [
        re.sub(r"[^a-z]", "", chave_ordenacao(p))
        for p in nome.split()
        if p.lower() not in PARTICULAS
    ]
    palavras = [p for p in palavras if p]
    if not palavras:
        return "", ""
    return palavras[0], palavras[-1]


def montar_professor(nome_api: str, email_api: str, dominio: str) -> dict[str, str]:
    """Usado também por importar_grade ao criar usuários a partir do SIGAA."""
    nome = formatar_nome(nome_api)
    primeiro, ultimo = primeiro_e_ultimo(nome)
    email = email_api.strip().lower()
    if not email.endswith(f"@{dominio.lower()}"):
        email = f"{primeiro}.{ultimo}@{dominio}" if primeiro and ultimo else email
    return {
        "nome": nome,
        "username": f"{primeiro}{ultimo}",
        "email": email,
    }


def buscar_tipo_usuario(conn, tipo: str) -> dict[str, Any]:
    with conn.cursor() as cur:
        if tipo.isdigit():
            cur.execute("SELECT id, nome FROM user_types WHERE id = %s", (int(tipo),))
        else:
            cur.execute("SELECT id, nome FROM user_types WHERE nome = %s", (tipo,))
        row = cur.fetchone()
        if row:
            return row
        cur.execute("SELECT id, nome FROM user_types ORDER BY nome")
        disponiveis = ", ".join(f"{r['id']} = {r['nome']}" for r in cur.fetchall())
    raise ValueError(
        f"Tipo de usuário '{tipo}' não encontrado. Disponíveis: {disponiveis or 'nenhum'}."
    )


def coletar_docentes_sigaa(conn, periodo: str, dominio: str) -> list[dict[str, Any]]:
    """Consulta o SIGAA (por matrícula representante) e devolve docentes únicos."""
    # Import tardio evita ciclo com importar_grade (que importa montar_professor daqui).
    from importar_grade import (
        _ano_corrente,
        consultar_representantes,
        extrair_docentes_do_registro,
        turmas_com_representante,
    )

    env = carregar_config_api()
    if not periodo:
        periodo = (env.get("API_PERIODO_LETIVO") or "").strip()
    if not periodo:
        raise ValueError(
            "Período letivo não configurado (Configurações → API SIGAA)."
        )

    ano = _ano_corrente(conn)
    representantes = turmas_com_representante(conn, ano)
    if not representantes:
        raise ValueError(
            f"Nenhuma turma EduCuidar com aluno matriculado no ano {ano}."
        )

    print(
        f"Consultando SIGAA: {len(representantes)} turma(s), período {periodo}..."
    )
    resultados = consultar_representantes(env, representantes, periodo)
    ok = sum(1 for r in resultados if r.get("registro"))
    print(f"Respostas com docentes/disciplinas: {ok}/{len(resultados)}")

    por_chave: dict[str, dict[str, Any]] = {}
    for item in resultados:
        registro = item.get("registro")
        if not isinstance(registro, dict):
            continue
        turma_id = int((item.get("representante") or {}).get("turma_id") or 0)
        for doc in extrair_docentes_do_registro(registro, turma_id):
            nome = str(doc.get("docente_nome") or "").strip()
            if nome == "":
                continue
            cpf = re.sub(r"\D", "", str(doc.get("docente_cpf") or ""))
            chave = cpf or chave_ordenacao(nome)
            if chave in por_chave:
                continue
            email = str(doc.get("docente_email") or "")
            dados = montar_professor(nome, email, dominio)
            por_chave[chave] = {
                "nome": dados["nome"],
                "username": dados["username"],
                "email": dados["email"],
                "cpf": cpf,
                "email_api": email,
            }
    return sorted(por_chave.values(), key=lambda p: chave_ordenacao(p["nome"]))


def carregar_usuarios(conn) -> list[dict[str, Any]]:
    with conn.cursor() as cur:
        cols = "id, username, email, full_name"
        cur.execute(
            """
            SELECT COUNT(*) AS n FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'cpf'
            """
        )
        row = cur.fetchone()
        if int(row["n"] if isinstance(row, dict) else row[0]) > 0:
            cols += ", cpf"
        cur.execute(f"SELECT {cols} FROM users")
        return list(cur.fetchall())


def encontrar_existente(
    professor: dict[str, Any],
    por_cpf: dict[str, dict[str, Any]],
    por_username: dict[str, dict[str, Any]],
    por_email: dict[str, dict[str, Any]],
    por_nome: dict[str, dict[str, Any]],
) -> tuple[str, dict[str, Any]] | None:
    cpf = re.sub(r"\D", "", str(professor.get("cpf") or ""))
    candidatos = (
        ("cpf", por_cpf.get(cpf) if cpf else None),
        ("username", por_username.get(str(professor["username"]).lower())),
        ("e-mail", por_email.get(str(professor["email"]).lower())),
        ("nome", por_nome.get(chave_nome(str(professor["nome"])))),
    )
    for motivo, usuario in candidatos:
        if usuario:
            return motivo, usuario
    return None


def garantir_tipo_usuario(cur, user_id: int, tipo_id: int) -> None:
    cur.execute(
        """
        INSERT IGNORE INTO user_user_types (user_id, user_type_id)
        VALUES (%s, %s)
        """,
        (user_id, tipo_id),
    )


def inserir_professores(
    conn,
    professores: list[dict[str, Any]],
    tipo_id: int,
    dry_run: bool,
) -> tuple[list[dict[str, Any]], list[tuple[dict[str, Any], str, dict[str, Any]]]]:
    from importar_grade import garantir_usuario_docente

    usuarios = carregar_usuarios(conn)
    por_cpf: dict[str, dict[str, Any]] = {}
    por_username = {str(u["username"] or "").lower(): u for u in usuarios}
    por_email = {str(u["email"] or "").lower(): u for u in usuarios}
    por_nome = {chave_nome(str(u["full_name"] or "")): u for u in usuarios}
    for u in usuarios:
        cpf = re.sub(r"\D", "", str(u.get("cpf") or ""))
        if cpf:
            por_cpf[cpf] = u

    adicionados: list[dict[str, Any]] = []
    existentes: list[tuple[dict[str, Any], str, dict[str, Any]]] = []

    with conn.cursor() as cur:
        cache: dict[str, dict[str, int]] = {
            "cpf": {c: int(u["id"]) for c, u in por_cpf.items()},
            "email": {e: int(u["id"]) for e, u in por_email.items() if u.get("id")},
            "nome": {
                chave_nome(str(u.get("full_name") or "")): int(u["id"])
                for u in usuarios
                if u.get("id") and str(u.get("full_name") or "").strip()
            },
            "username": {u: int(row["id"]) for u, row in por_username.items() if row.get("id")},
        }

        for professor in professores:
            if not professor.get("username"):
                continue
            encontrado = encontrar_existente(
                professor, por_cpf, por_username, por_email, por_nome
            )
            if encontrado:
                motivo, usuario = encontrado
                existentes.append((professor, motivo, usuario))
                if not dry_run and usuario.get("id"):
                    garantir_tipo_usuario(cur, int(usuario["id"]), tipo_id)
                continue

            if dry_run:
                adicionados.append(professor)
                continue

            user_id = garantir_usuario_docente(
                cur,
                nome=professor["nome"],
                email=str(professor.get("email_api") or professor.get("email") or ""),
                cpf=str(professor.get("cpf") or ""),
                tipo_usuario_id=tipo_id,
                cache=cache,
            )
            if not user_id:
                continue
            garantir_tipo_usuario(cur, user_id, tipo_id)
            novo = {
                "id": user_id,
                "username": professor["username"],
                "email": professor["email"],
                "full_name": professor["nome"],
            }
            por_username[professor["username"].lower()] = novo
            por_email[professor["email"].lower()] = novo
            por_nome[chave_nome(professor["nome"])] = novo
            cpf = re.sub(r"\D", "", str(professor.get("cpf") or ""))
            if cpf:
                por_cpf[cpf] = novo
            adicionados.append(professor)

    if dry_run:
        conn.rollback()
    else:
        conn.commit()
    return adicionados, existentes


def imprimir_tabela(professores: list[dict[str, Any]]) -> None:
    colunas = ("nome", "username", "email")
    larguras = {
        c: max([len(c)] + [len(str(p.get(c) or "")) for p in professores]) for c in colunas
    }
    print("  ".join(c.capitalize().ljust(larguras[c]) for c in colunas).rstrip())
    print("  ".join("-" * larguras[c] for c in colunas))
    for professor in professores:
        print(
            "  ".join(str(professor.get(c) or "").ljust(larguras[c]) for c in colunas).rstrip()
        )


def main() -> int:
    parser = argparse.ArgumentParser(
        description="Consulta o SIGAA e cadastra docentes que ainda não existem como usuários."
    )
    parser.add_argument(
        "--tipo-usuario",
        default=TIPO_USUARIO_PADRAO,
        help=f"Nome ou id do tipo dos novos usuários (padrão: {TIPO_USUARIO_PADRAO}).",
    )
    parser.add_argument(
        "--periodo",
        default="",
        help="Período letivo AAAA/S (padrão: configuracoes.api_sigaa_periodo_letivo).",
    )
    parser.add_argument(
        "--dominio",
        default=DOMINIO_EMAIL_PADRAO,
        help=(
            "Domínio do e-mail: usa o e-mail do SIGAA quando for deste domínio, "
            f"senão gera primeiro.ultimo@dominio (padrão: {DOMINIO_EMAIL_PADRAO})."
        ),
    )
    parser.add_argument(
        "--dry-run",
        action="store_true",
        help="Mostra quem seria adicionado, sem gravar no banco.",
    )
    args = parser.parse_args()

    conn = None
    professores: list[dict[str, Any]] = []
    tipo: dict[str, Any] | None = None
    try:
        conn = pymysql.connect(**carregar_config_mysql())
        tipo = buscar_tipo_usuario(conn, args.tipo_usuario.strip())
        professores = coletar_docentes_sigaa(conn, args.periodo.strip(), args.dominio)
        adicionados, existentes = inserir_professores(
            conn, professores, int(tipo["id"]), args.dry_run
        )
    except HTTPError as error:
        detalhe = error.read().decode("utf-8", errors="replace")
        print(f"Erro HTTP {error.code}: {detalhe}", file=sys.stderr)
        return 1
    except URLError as error:
        print(f"Erro de conexão: {error.reason}", file=sys.stderr)
        return 1
    except TimeoutError:
        print("Erro: tempo limite excedido.", file=sys.stderr)
        return 1
    except pymysql.MySQLError as error:
        if conn:
            conn.rollback()
        print(f"Erro no banco de dados: {error}", file=sys.stderr)
        return 1
    except (OSError, ValueError, RuntimeError) as error:
        print(f"Erro: {error}", file=sys.stderr)
        return 1
    finally:
        if conn:
            conn.close()

    assert tipo is not None
    acao = "seriam adicionados" if args.dry_run else "adicionados"
    print()
    print(f"Docentes encontrados no SIGAA: {len(professores)}")
    print(f"Tipo de usuário: {tipo['nome']} | Autenticação: LDAP")
    print()
    if not professores:
        print("Nenhum docente retornado pelo SIGAA para as turmas consultadas.")
    elif adicionados:
        print(f"Usuários {acao} ({len(adicionados)}):")
        imprimir_tabela(adicionados)
    else:
        print("Nenhum usuário novo: todos os docentes do SIGAA já estão cadastrados.")

    diferentes = [
        (p, motivo, u)
        for p, motivo, u in existentes
        if chave_nome(str(u.get("full_name") or p["nome"])) != chave_nome(p["nome"])
    ]
    print()
    print(f"Já cadastrados (não alterados): {len(existentes)}")
    if diferentes:
        print()
        print("Atenção: username, e-mail ou CPF já usados por um usuário com outro nome:")
        for professor, motivo, usuario in diferentes:
            valor = (
                professor.get("cpf")
                if motivo == "cpf"
                else professor["username"]
                if motivo == "username"
                else professor["email"]
            )
            print(
                f"  {professor['nome']} ({motivo} {valor})"
                f" -> usuário existente: {usuario.get('full_name')}"
            )
    if args.dry_run:
        print()
        print("Dry-run: nada foi gravado no banco.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
