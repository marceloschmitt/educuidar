#!/usr/bin/env python3
"""Insere usuários a partir dos docentes retornados pelo SIGAA.

Consulta o SIGAA por matrícula (mesmo formato da grade: com disciplinas e
docentes), deduplica os docentes e cria em `users` (LDAP) os que ainda não
existem, no tipo de usuário informado. Quem já existe pode ser atualizado
quando houver diferença de nome, e-mail, CPF ou usuário (--atualizar).

Uso:
    python3 inserir_professores.py
    python3 inserir_professores.py --dry-run
    python3 inserir_professores.py --tipo-usuario Professor
    python3 inserir_professores.py --atualizar
    python3 inserir_professores.py --atualizar --ids 12,34
"""

from __future__ import annotations

import argparse
import json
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
RESULT_MARKER = "__EDUCUIDAR_JSON__"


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


def users_tem_cpf(conn) -> bool:
    with conn.cursor() as cur:
        cur.execute(
            """
            SELECT COUNT(*) AS n FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'cpf'
            """
        )
        row = cur.fetchone()
        return int(row["n"] if isinstance(row, dict) else row[0]) > 0


def carregar_usuarios(conn) -> list[dict[str, Any]]:
    with conn.cursor() as cur:
        cols = "id, username, email, full_name"
        if users_tem_cpf(conn):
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


def diff_campos(professor: dict[str, Any], usuario: dict[str, Any]) -> list[dict[str, str]]:
    """Campos do SIGAA que diferem do usuário já cadastrado."""
    diffs: list[dict[str, str]] = []

    nome_sigaa = str(professor.get("nome") or "").strip()
    nome_atual = str(usuario.get("full_name") or "").strip()
    if chave_nome(nome_sigaa) != chave_nome(nome_atual) or (
        nome_sigaa and nome_sigaa != nome_atual
    ):
        if nome_sigaa and chave_nome(nome_sigaa) != chave_nome(nome_atual):
            diffs.append(
                {"campo": "nome", "atual": nome_atual, "novo": nome_sigaa}
            )
        elif nome_sigaa and nome_sigaa != nome_atual:
            # mesma chave, capitalização/acentos diferentes → oferece atualizar exibição
            diffs.append(
                {"campo": "nome", "atual": nome_atual, "novo": nome_sigaa}
            )

    email_sigaa = str(professor.get("email") or "").strip().lower()
    email_atual = str(usuario.get("email") or "").strip().lower()
    if email_sigaa and email_sigaa != email_atual:
        diffs.append(
            {"campo": "email", "atual": email_atual, "novo": email_sigaa}
        )

    user_sigaa = str(professor.get("username") or "").strip().lower()
    user_atual = str(usuario.get("username") or "").strip().lower()
    if user_sigaa and user_sigaa != user_atual:
        diffs.append(
            {
                "campo": "username",
                "atual": str(usuario.get("username") or ""),
                "novo": str(professor.get("username") or ""),
            }
        )

    cpf_sigaa = re.sub(r"\D", "", str(professor.get("cpf") or ""))
    cpf_atual = re.sub(r"\D", "", str(usuario.get("cpf") or ""))
    if cpf_sigaa and cpf_sigaa != cpf_atual:
        diffs.append({"campo": "cpf", "atual": cpf_atual, "novo": cpf_sigaa})

    return diffs


def _ocupado_por_outro(
    mapa: dict[str, dict[str, Any]], chave: str, user_id: int
) -> bool:
    if not chave:
        return False
    outro = mapa.get(chave)
    return bool(outro and int(outro.get("id") or 0) != user_id)


def atualizar_usuario_existente(
    cur,
    usuario: dict[str, Any],
    professor: dict[str, Any],
    diffs: list[dict[str, str]],
    *,
    tem_cpf: bool,
    por_username: dict[str, dict[str, Any]],
    por_email: dict[str, dict[str, Any]],
    por_cpf: dict[str, dict[str, Any]],
    por_nome: dict[str, dict[str, Any]],
) -> list[str]:
    """Aplica diffs seguros; devolve nomes dos campos gravados."""
    user_id = int(usuario["id"])
    sets: list[str] = []
    params: list[Any] = []
    aplicados: list[str] = []
    campos = {d["campo"] for d in diffs}

    if "nome" in campos:
        novo_nome = str(professor.get("nome") or "").strip()
        if novo_nome:
            sets.append("full_name = %s")
            params.append(novo_nome)
            aplicados.append("nome")

    if "email" in campos:
        novo_email = str(professor.get("email") or "").strip().lower()
        if novo_email and not _ocupado_por_outro(por_email, novo_email, user_id):
            sets.append("email = %s")
            params.append(novo_email)
            aplicados.append("email")

    if "username" in campos:
        novo_user = str(professor.get("username") or "").strip().lower()
        if novo_user and not _ocupado_por_outro(por_username, novo_user, user_id):
            sets.append("username = %s")
            params.append(novo_user)
            aplicados.append("username")

    if tem_cpf and "cpf" in campos:
        novo_cpf = re.sub(r"\D", "", str(professor.get("cpf") or ""))
        if novo_cpf and not _ocupado_por_outro(por_cpf, novo_cpf, user_id):
            sets.append("cpf = %s")
            params.append(novo_cpf)
            aplicados.append("cpf")

    if not sets:
        return []

    params.append(user_id)
    cur.execute(
        f"UPDATE users SET {', '.join(sets)} WHERE id = %s",
        params,
    )

    # Atualiza caches locais
    if "nome" in aplicados:
        antigo = chave_nome(str(usuario.get("full_name") or ""))
        if antigo in por_nome and int(por_nome[antigo].get("id") or 0) == user_id:
            del por_nome[antigo]
        usuario["full_name"] = professor["nome"]
        por_nome[chave_nome(professor["nome"])] = usuario
    if "email" in aplicados:
        antigo_e = str(usuario.get("email") or "").strip().lower()
        if antigo_e in por_email and int(por_email[antigo_e].get("id") or 0) == user_id:
            del por_email[antigo_e]
        usuario["email"] = professor["email"]
        por_email[str(professor["email"]).lower()] = usuario
    if "username" in aplicados:
        antigo_u = str(usuario.get("username") or "").strip().lower()
        if antigo_u in por_username and int(por_username[antigo_u].get("id") or 0) == user_id:
            del por_username[antigo_u]
        usuario["username"] = professor["username"]
        por_username[str(professor["username"]).lower()] = usuario
    if "cpf" in aplicados:
        antigo_c = re.sub(r"\D", "", str(usuario.get("cpf") or ""))
        if antigo_c in por_cpf and int(por_cpf[antigo_c].get("id") or 0) == user_id:
            del por_cpf[antigo_c]
        usuario["cpf"] = professor.get("cpf") or ""
        cpf_novo = re.sub(r"\D", "", str(professor.get("cpf") or ""))
        if cpf_novo:
            por_cpf[cpf_novo] = usuario

    return aplicados


def inserir_professores(
    conn,
    professores: list[dict[str, Any]],
    tipo_id: int,
    dry_run: bool,
    *,
    atualizar: bool = False,
    ids_atualizar: set[int] | None = None,
) -> dict[str, Any]:
    from importar_grade import garantir_usuario_docente

    tem_cpf = users_tem_cpf(conn)
    usuarios = carregar_usuarios(conn)
    por_cpf: dict[str, dict[str, Any]] = {}
    por_username = {str(u["username"] or "").lower(): u for u in usuarios if u.get("username")}
    por_email = {str(u["email"] or "").lower(): u for u in usuarios if u.get("email")}
    por_nome = {
        chave_nome(str(u["full_name"] or "")): u
        for u in usuarios
        if str(u.get("full_name") or "").strip()
    }
    for u in usuarios:
        cpf = re.sub(r"\D", "", str(u.get("cpf") or ""))
        if cpf:
            por_cpf[cpf] = u

    adicionados: list[dict[str, Any]] = []
    iguais: list[dict[str, Any]] = []
    divergentes: list[dict[str, Any]] = []
    atualizados: list[dict[str, Any]] = []

    with conn.cursor() as cur:
        cache: dict[str, dict[str, int]] = {
            "cpf": {c: int(u["id"]) for c, u in por_cpf.items()},
            "email": {e: int(u["id"]) for e, u in por_email.items() if u.get("id")},
            "nome": {
                chave_nome(str(u.get("full_name") or "")): int(u["id"])
                for u in usuarios
                if u.get("id") and str(u.get("full_name") or "").strip()
            },
            "username": {
                u: int(row["id"]) for u, row in por_username.items() if row.get("id")
            },
        }

        for professor in professores:
            if not professor.get("username"):
                continue
            encontrado = encontrar_existente(
                professor, por_cpf, por_username, por_email, por_nome
            )
            if encontrado:
                motivo, usuario = encontrado
                diffs = diff_campos(professor, usuario)
                item = {
                    "user_id": int(usuario["id"]),
                    "motivo": motivo,
                    "sigaa": {
                        "nome": professor.get("nome") or "",
                        "username": professor.get("username") or "",
                        "email": professor.get("email") or "",
                        "cpf": professor.get("cpf") or "",
                    },
                    "atual": {
                        "nome": usuario.get("full_name") or "",
                        "username": usuario.get("username") or "",
                        "email": usuario.get("email") or "",
                        "cpf": re.sub(r"\D", "", str(usuario.get("cpf") or "")),
                    },
                    "campos": [d["campo"] for d in diffs],
                    "diffs": diffs,
                }
                if not diffs:
                    iguais.append(item)
                    if not dry_run and usuario.get("id"):
                        garantir_tipo_usuario(cur, int(usuario["id"]), tipo_id)
                    continue

                deve_atualizar = atualizar and (
                    ids_atualizar is None or int(usuario["id"]) in ids_atualizar
                )
                if deve_atualizar and not dry_run:
                    aplicados = atualizar_usuario_existente(
                        cur,
                        usuario,
                        professor,
                        diffs,
                        tem_cpf=tem_cpf,
                        por_username=por_username,
                        por_email=por_email,
                        por_cpf=por_cpf,
                        por_nome=por_nome,
                    )
                    garantir_tipo_usuario(cur, int(usuario["id"]), tipo_id)
                    if aplicados:
                        item["campos_atualizados"] = aplicados
                        atualizados.append(item)
                    else:
                        divergentes.append(item)
                else:
                    if not dry_run and usuario.get("id"):
                        garantir_tipo_usuario(cur, int(usuario["id"]), tipo_id)
                    divergentes.append(item)
                continue

            if dry_run:
                adicionados.append(
                    {
                        "nome": professor["nome"],
                        "username": professor["username"],
                        "email": professor["email"],
                        "cpf": professor.get("cpf") or "",
                    }
                )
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
                "cpf": professor.get("cpf") or "",
            }
            por_username[professor["username"].lower()] = novo
            por_email[professor["email"].lower()] = novo
            por_nome[chave_nome(professor["nome"])] = novo
            cpf = re.sub(r"\D", "", str(professor.get("cpf") or ""))
            if cpf:
                por_cpf[cpf] = novo
            adicionados.append(
                {
                    "nome": professor["nome"],
                    "username": professor["username"],
                    "email": professor["email"],
                    "cpf": professor.get("cpf") or "",
                }
            )

    if dry_run:
        conn.rollback()
    else:
        conn.commit()

    return {
        "encontrados": len(professores),
        "adicionados": adicionados,
        "iguais": len(iguais),
        "divergentes": divergentes,
        "atualizados": atualizados,
    }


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


def imprimir_divergentes(divergentes: list[dict[str, Any]], *, titulo: str) -> None:
    if not divergentes:
        return
    print()
    print(titulo)
    for item in divergentes:
        sigaa = item["sigaa"]
        atual = item["atual"]
        print(
            f"  • {atual.get('nome') or '(sem nome)'}  [id {item['user_id']}, "
            f"match por {item['motivo']}]"
        )
        for d in item.get("diffs") or []:
            print(
                f"      {d['campo']}: \"{d['atual'] or '(vazio)'}\" → \"{d['novo']}\""
            )
        if item.get("campos_atualizados"):
            print(
                f"      atualizado: {', '.join(item['campos_atualizados'])}"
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
        help="Mostra quem seria adicionado/atualizado, sem gravar no banco.",
    )
    parser.add_argument(
        "--atualizar",
        action="store_true",
        help="Atualiza nome/e-mail/CPF/usuário quando o cadastro diverge do SIGAA.",
    )
    parser.add_argument(
        "--ids",
        default="",
        help="Com --atualizar, limita aos user_id informados (separados por vírgula).",
    )
    args = parser.parse_args()

    ids_atualizar: set[int] | None = None
    if args.ids.strip():
        ids_atualizar = set()
        for parte in args.ids.split(","):
            parte = parte.strip()
            if parte.isdigit():
                ids_atualizar.add(int(parte))
        if not ids_atualizar:
            print("Erro: --ids sem identificadores válidos.", file=sys.stderr)
            return 1

    conn = None
    professores: list[dict[str, Any]] = []
    tipo: dict[str, Any] | None = None
    resultado: dict[str, Any] = {
        "encontrados": 0,
        "adicionados": [],
        "iguais": 0,
        "divergentes": [],
        "atualizados": [],
    }
    try:
        conn = pymysql.connect(**carregar_config_mysql())
        tipo = buscar_tipo_usuario(conn, args.tipo_usuario.strip())
        professores = coletar_docentes_sigaa(conn, args.periodo.strip(), args.dominio)
        resultado = inserir_professores(
            conn,
            professores,
            int(tipo["id"]),
            args.dry_run,
            atualizar=args.atualizar,
            ids_atualizar=ids_atualizar,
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
    adicionados = resultado["adicionados"]
    divergentes = resultado["divergentes"]
    atualizados = resultado["atualizados"]
    acao = "seriam adicionados" if args.dry_run else "adicionados"

    print()
    print(f"Docentes encontrados no SIGAA: {resultado['encontrados']}")
    print(f"Tipo de usuário: {tipo['nome']} | Autenticação: LDAP")
    print()
    if not professores:
        print("Nenhum docente retornado pelo SIGAA para as turmas consultadas.")
    elif adicionados:
        print(f"Usuários {acao} ({len(adicionados)}):")
        imprimir_tabela(adicionados)
    else:
        print("Nenhum usuário novo: todos os docentes do SIGAA já estão cadastrados.")

    print()
    print(
        f"Já cadastrados iguais: {resultado['iguais']} | "
        f"com diferença: {len(divergentes)} | "
        f"atualizados: {len(atualizados)}"
    )

    if args.dry_run and args.atualizar:
        imprimir_divergentes(
            divergentes,
            titulo="Seriam atualizados (diferença SIGAA × cadastro):",
        )
    else:
        imprimir_divergentes(
            divergentes,
            titulo="Com diferença de dados (não atualizados):",
        )
        imprimir_divergentes(
            atualizados,
            titulo="Atualizados com dados do SIGAA:",
        )

    if args.dry_run:
        print()
        print("Dry-run: nada foi gravado no banco.")

    payload = {
        "simulacao": bool(args.dry_run),
        "atualizar": bool(args.atualizar),
        "tipo_usuario_id": int(tipo["id"]),
        "tipo_usuario_nome": tipo["nome"],
        "encontrados": resultado["encontrados"],
        "adicionados": adicionados,
        "iguais": resultado["iguais"],
        "divergentes": divergentes,
        "atualizados": atualizados,
    }
    print()
    print(RESULT_MARKER)
    print(json.dumps(payload, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
