<!-- Modal: frequência e notas por disciplina do aluno (dados do SIGAA) -->
<div class="modal fade" id="modalFrequenciaAluno" tabindex="-1" aria-labelledby="modalFrequenciaAlunoLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modalFrequenciaAlunoLabel">
                    <i class="bi bi-calendar-check"></i> Frequência e notas — <span id="freqAlunoNome"></span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body p-0">
                <div class="px-3 py-2 small text-muted border-bottom" id="freqAlunoInfo"></div>
                <div id="freqAlunoConteudo"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var requisicaoAtual = 0;

    function escapar(texto) {
        var div = document.createElement('div');
        div.textContent = texto == null ? '' : String(texto);
        return div.innerHTML;
    }

    function decimal(valor) {
        return Number(valor).toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
    }

    function plural(n, singular, pluralTexto) {
        return n.toLocaleString('pt-BR') + ' ' + (n === 1 ? singular : pluralTexto);
    }

    function numeroNota(valor) {
        return Number(valor).toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 2 });
    }

    function nota(valor, classe, title) {
        return '<span class="fw-bold' + (classe ? ' ' + classe : '') + '"' + (title ? ' title="' + escapar(title) + '"' : '') + '>'
            + numeroNota(valor) + '</span>';
    }

    /** Trimestre abaixo da média em âmbar: sozinho não reprova, mas puxa a média para baixo. */
    function notaTrimestre(valor, media) {
        return nota(valor, valor < media ? 'text-warning-emphasis' : '');
    }

    function classeResultado(aprovado) {
        return aprovado === null ? '' : (aprovado ? 'text-success' : 'text-danger');
    }

    function notaDescartada(valor) {
        return '<span class="text-muted text-decoration-line-through">' + (valor === null ? '–' : numeroNota(valor)) + '</span>';
    }

    function montarNotas(n, media) {
        var partes = [];
        n.trimestres.forEach(function (t, i) {
            if (t.nota === null && t.recuperacao === null) return;
            var rotulo = '<span class="text-muted">' + (i + 1) + 'º tri</span> ';
            var rec = ' <span class="text-muted">rec.</span> ';
            if (t.recuperacao === null) {
                partes.push(rotulo + notaTrimestre(t.nota, media));
            } else if (t.nota === null || t.recuperacao > t.nota) {
                partes.push(rotulo + notaDescartada(t.nota) + rec + notaTrimestre(t.recuperacao, media));
            } else {
                partes.push(rotulo + notaTrimestre(t.nota, media) + rec + notaDescartada(t.recuperacao));
            }
        });
        if (n.media_trimestres !== null) {
            var mediaTri = n.trimestres_completos
                ? nota(n.media_trimestres, n.media_trimestres >= media ? 'text-success' : 'text-danger',
                    n.media_trimestres >= media ? 'Aprovado sem exame' : 'Abaixo de ' + media + ': exame final')
                : nota(n.media_trimestres, 'text-muted', 'Parcial: faltam trimestres');
            partes.push('<span class="text-muted">Média tri</span> ' + mediaTri);
        }
        var precisa = '';
        if (n.exame_necessario !== null) {
            precisa = ' <span class="text-muted" title="' + (n.resultado === 'exame' ? 'Precisa' : 'Precisava') + ' tirar '
                + numeroNota(n.exame_necessario) + ' no exame para passar">(' + numeroNota(n.exame_necessario) + ')</span>';
        }
        if (n.exame !== null || precisa) {
            partes.push('<span class="text-muted">Exame</span> ' + (n.exame !== null ? nota(n.exame) : '–') + precisa);
        }
        if (!partes.length && n.media_final === null) return '';

        var final = '';
        if (n.media_final !== null) {
            final = '<span class="text-nowrap"><span class="text-muted">Média final</span> '
                + nota(n.media_final, classeResultado(n.aprovado)) + '</span>';
        }
        var badges = {
            Aprovado: ['text-bg-success', ''],
            Reprovado: ['text-bg-danger', ''],
            Retido: ['text-bg-warning', 'Passou nesta disciplina, mas repete o ano'],
            Exame: ['text-bg-danger', 'Aguardando o exame final']
        };
        var naoConsolidado = {
            Aprovado: 'text-success-emphasis', Reprovado: 'text-danger-emphasis',
            Retido: 'text-warning-emphasis', Exame: 'text-danger-emphasis'
        };
        var badge = badges[n.situacao_texto];
        if (badge) {
            var classe = badge[0];
            var title = badge[1];
            if (n.nao_consolidada) {
                classe = 'freq-nao-consolidado ' + naoConsolidado[n.situacao_texto];
                title = (title ? title + '. ' : '') + 'Diário ainda não consolidado no SIGAA: a situação final pode mudar';
            }
            final += ' <span class="badge ' + classe + '"' + (title ? ' title="' + title + '"' : '') + '>'
                + escapar(n.situacao_texto) + '</span>';
        }
        return '<div class="freq-notas small d-flex flex-wrap align-items-center column-gap-3 row-gap-1 mt-1">'
            + partes.map(function (p) { return '<span class="text-nowrap">' + p + '</span>'; }).join('')
            + (final ? '<span class="ms-auto">' + final + '</span>' : '')
            + '</div>';
    }

    function montar(dados) {
        var limite = dados.limite_faltas;
        var html = '';
        var sa = dados.situacao_aluno || {};
        var situacaoGeral = '';
        if (sa.reprovado_falta) {
            situacaoGeral = ' <span class="badge text-bg-danger">Reprovado por falta</span>';
        } else if (sa.frequencia_baixa) {
            situacaoGeral = ' <span class="badge text-bg-warning">Abaixo de ' + (100 - limite) + '%</span>';
        }
        if (sa.repete_ano) {
            situacaoGeral += ' <span class="badge text-bg-danger">Repete o ano</span>';
        }
        if (dados.geral) {
            var critica = dados.geral.frequencia < 100 - limite;
            html += '<div class="freq-linha freq-geral">'
                + '<div class="d-flex justify-content-between align-items-baseline gap-2">'
                + '<span class="fw-bold">Frequência geral' + situacaoGeral + '</span>'
                + '<span class="fs-5 fw-bold' + (critica ? ' text-danger' : '') + '">' + decimal(dados.geral.frequencia) + '</span></div>'
                + '<div class="small text-muted">' + plural(dados.geral.faltas, 'falta', 'faltas') + ' em '
                + plural(dados.geral.aulas, 'período', 'períodos') + ', somando todas as disciplinas</div></div>';
        } else if (situacaoGeral) {
            html += '<div class="freq-linha freq-geral">' + situacaoGeral + '</div>';
        }
        dados.disciplinas.forEach(function (d) {
            var notasHtml = d.notas ? montarNotas(d.notas, dados.media_aprovacao) : '';
            if (d.aulas === null) {
                html += '<div class="freq-linha"><span class="fw-semibold">' + escapar(d.nome) + '</span>'
                    + '<div class="small text-muted">Sem controle de frequência no SIGAA</div>' + notasHtml + '</div>';
                return;
            }
            var critico = d.percentual > limite;
            var cor = critico ? 'var(--bs-danger)' : 'var(--bs-success)';
            html += '<div class="freq-linha">'
                + '<div class="d-flex justify-content-between align-items-baseline gap-2">'
                + '<span class="fw-semibold">' + escapar(d.nome) + '</span>'
                + '<span class="fw-bold text-nowrap' + (critico ? ' text-danger' : '') + '">' + decimal(d.percentual) + ' faltas</span></div>'
                + '<div class="progress my-1" style="height: 6px;"><div class="progress-bar" style="width: '
                + Math.min(100, d.percentual) + '%; background-color: ' + cor + ';"></div></div>'
                + '<div class="small text-muted">' + plural(d.faltas, 'falta', 'faltas') + ' em '
                + plural(d.aulas, 'período', 'períodos') + ' · frequência ' + decimal(d.frequencia) + '</div>'
                + notasHtml + '</div>';
        });
        return html;
    }

    window.viewFrequenciaAluno = function (aluno) {
        var modalEl = document.getElementById('modalFrequenciaAluno');
        if (!modalEl || !aluno || typeof bootstrap === 'undefined') return;
        var info = document.getElementById('freqAlunoInfo');
        var conteudo = document.getElementById('freqAlunoConteudo');
        var requisicao = ++requisicaoAtual;

        document.getElementById('freqAlunoNome').textContent = aluno.nome_social || aluno.nome || '';
        if (bootstrap.Tooltip) {
            conteudo.querySelectorAll('.freq-dica').forEach(function (el) {
                var dica = bootstrap.Tooltip.getInstance(el);
                if (dica) dica.dispose();
            });
        }
        info.textContent = '';
        conteudo.innerHTML = '<p class="text-muted text-center my-4">Carregando...</p>';
        bootstrap.Modal.getOrCreateInstance(modalEl).show();

        fetch('api/get_frequencia_aluno.php?id=' + encodeURIComponent(aluno.id))
            .then(function (res) { return res.json(); })
            .then(function (dados) {
                if (requisicao !== requisicaoAtual) return;
                if (dados.error) {
                    conteudo.innerHTML = '<p class="text-danger text-center my-4">' + escapar(dados.error) + '</p>';
                    return;
                }
                if (!dados.disciplinas.length) {
                    conteudo.innerHTML = '<p class="text-muted text-center my-4">Nenhuma frequência ou nota do SIGAA para este aluno em '
                        + dados.ano + '.</p>';
                    return;
                }
                var temNotas = dados.disciplinas.some(function (d) { return d.notas; });
                info.textContent = 'Percentual de faltas em cada disciplina em ' + dados.ano + ', segundo o SIGAA'
                    + (dados.atualizado_em ? ' (atualizado em ' + dados.atualizado_em + ')' : '')
                    + '. Em vermelho, acima de ' + dados.limite_faltas + '% de faltas (frequência abaixo de '
                    + (100 - dados.limite_faltas) + '%). Reprovação por falta só pela frequência geral, ao fim do ano.'
                    + (temNotas ? ' Notas: com recuperação vale a maior nota do trimestre. Passa sem exame com média dos'
                        + ' trimestres a partir de ' + dados.media_aprovacao + '; com exame, a média final (60% da média dos'
                        + ' trimestres e 40% do exame) aprova a partir de ' + dados.media_aprovacao_exame + '. Trimestres abaixo de '
                        + dados.media_aprovacao + ' em âmbar; aprovado em verde e reprovado ou exame em vermelho.' : '');
                conteudo.innerHTML = montar(dados);
                if (bootstrap.Tooltip) {
                    conteudo.querySelectorAll('[title]').forEach(function (el) {
                        el.classList.add('freq-dica');
                        bootstrap.Tooltip.getOrCreateInstance(el, { container: 'body', delay: { show: 80, hide: 50 } });
                    });
                }
            })
            .catch(function () {
                if (requisicao !== requisicaoAtual) return;
                conteudo.innerHTML = '<p class="text-danger text-center my-4">Erro ao carregar a frequência.</p>';
            });
    };
})();
</script>
