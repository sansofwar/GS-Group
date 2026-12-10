// Motor de notificações nativas + barra retrátil de convites — GS Group
(function () {
    var swReg = null;
    var timer = null;
    var instalacaoEvento = null;
    var verificandoEmCurso = false;
    var audioCtx = null;

    if ('serviceWorker' in navigator && !window.gsNotif) {
        navigator.serviceWorker.register('sw.js').then(function (reg) {
            swReg = reg;
        }).catch(function () { });
    }

    window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault();
        instalacaoEvento = e;
        var btnInst = document.getElementById('btn-instalar-app');
        if (btnInst) btnInst.hidden = false;
    });

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : s;
        return d.innerHTML;
    }

    function tocarSom() {
        try {
            var Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            if (!audioCtx) audioCtx = new Ctx();
            if (audioCtx.state === 'suspended') audioCtx.resume();
            var ctx = audioCtx;
            var osc = ctx.createOscillator();
            var gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(880, ctx.currentTime);
            osc.frequency.exponentialRampToValueAtTime(1174.66, ctx.currentTime + 0.12);
            gain.gain.setValueAtTime(0.08, ctx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.35);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + 0.36);
        } catch (e) { }
    }

    function obterToastStack() {
        var stack = document.getElementById('gs-toast-stack');
        if (!stack) {
            stack = document.createElement('div');
            stack.id = 'gs-toast-stack';
            stack.className = 'gs-toast-stack';
            stack.setAttribute('aria-live', 'polite');
            document.body.appendChild(stack);
        }
        return stack;
    }

    function mostrarToast(titulo, corpo, url) {
        if (!document.body) return;
        var stack = obterToastStack();
        var item = document.createElement('div');
        item.className = 'gs-toast';
        item.innerHTML = '<div class="gs-toast-corpo">'
            + '<div class="gs-toast-titulo">' + esc(titulo) + '</div>'
            + (corpo ? '<div class="gs-toast-msg">' + esc(corpo) + '</div>' : '')
            + '</div>'
            + '<button type="button" class="gs-toast-fechar" title="Fechar">✕</button>';

        function remover() {
            if (item.parentNode) item.parentNode.removeChild(item);
        }

        item.querySelector('.gs-toast-fechar').addEventListener('click', function (e) {
            e.stopPropagation();
            remover();
        });
        item.addEventListener('click', function () {
            remover();
            if (url) location.href = url;
        });

        stack.appendChild(item);
        setTimeout(remover, 7000);
    }

    function mostrarNotificacao(titulo, corpo, url, tag) {
        tocarSom();
        mostrarToast(titulo, corpo, url);

        // No App Desktop (Electron), usa notificação nativa do processo principal
        if (window.gsNotif && typeof window.gsNotif.mostrar === 'function') {
            try {
                window.gsNotif.mostrar({
                    titulo: titulo,
                    corpo: corpo || '',
                    url: url || 'lembretes.php'
                });
                return;
            } catch (e) { }
        }

        if (!('Notification' in window) || Notification.permission !== 'granted') return;
        var opcoes = {
            body: corpo,
            icon: 'icon.svg',
            badge: 'icon.svg',
            tag: tag || 'gs-group',
            data: { url: url || 'lembretes.php' }
        };
        try {
            var n = new Notification(titulo, opcoes);
            n.onclick = function () {
                window.focus();
                if (url) location.href = url;
            };
        } catch (err) {
            if (swReg && swReg.showNotification) {
                swReg.showNotification(titulo, opcoes).catch(function () { });
            }
        }
    }

    function atualizarUI() {
        var statusTxt = document.getElementById('notif-status-texto');
        var btnAtivar = document.getElementById('btn-ativar-notif');
        var btnTestar = document.getElementById('btn-testar-notif');
        var pcEstado = document.getElementById('notif-pc-estado');
        var pcBtn = document.getElementById('notif-pc-btn');

        if (window.gsNotif && typeof window.gsNotif.mostrar === 'function') {
            if (statusTxt) statusTxt.innerHTML = '<strong>Notificações nativas do App Desktop ativadas!</strong> Você será avisado automaticamente quando um lembrete vencer ou receber um convite.';
            if (btnAtivar) btnAtivar.hidden = true;
            if (btnTestar) btnTestar.hidden = false;
            if (pcEstado) pcEstado.textContent = '🔔 Alertas nativos ativos';
            if (pcBtn) { pcBtn.textContent = 'Testar'; pcBtn.hidden = false; }
            return;
        }

        if (!('Notification' in window)) {
            if (statusTxt) statusTxt.innerHTML = 'Alertas visuais dentro do app estão ativos. (Notificações nativas exigem HTTPS ou App Desktop.)';
            if (btnAtivar) btnAtivar.hidden = true;
            if (btnTestar) btnTestar.hidden = false;
            if (pcEstado) pcEstado.textContent = '🔔 Alertas no app ativos';
            if (pcBtn) { pcBtn.textContent = 'Testar'; pcBtn.hidden = false; }
            return;
        }

        var perm = Notification.permission;
        if (perm === 'granted') {
            if (statusTxt) statusTxt.innerHTML = '<strong>Notificações no computador ativadas!</strong> Você será avisado automaticamente quando um lembrete vencer ou receber um convite.';
            if (btnAtivar) btnAtivar.hidden = true;
            if (btnTestar) btnTestar.hidden = false;
            if (pcEstado) pcEstado.textContent = '🔔 Alertas no PC ativos';
            if (pcBtn) { pcBtn.textContent = 'Testar'; pcBtn.hidden = false; }
        } else if (perm === 'denied') {
            if (statusTxt) statusTxt.innerHTML = '<strong>Notificações bloqueadas.</strong> Libere a permissão clicando no ícone de cadeado ao lado da URL.';
            if (btnAtivar) btnAtivar.hidden = true;
            if (btnTestar) btnTestar.hidden = true;
            if (pcEstado) pcEstado.textContent = '🔕 Alertas bloqueados';
            if (pcBtn) pcBtn.hidden = true;
        } else {
            if (statusTxt) statusTxt.innerHTML = 'Ative as <strong>notificações no computador</strong> para receber alertas nativos quando seus lembretes vencerem ou receber convites.';
            if (btnAtivar) btnAtivar.hidden = false;
            if (btnTestar) btnTestar.hidden = true;
            if (pcEstado) pcEstado.textContent = '🔕 Alertas no PC inativos';
            if (pcBtn) { pcBtn.textContent = 'Ativar'; pcBtn.hidden = false; }
        }
    }

    // ===== Barra retrátil de notificações e convites =====
    function atualizarBadge(total) {
        var badge = document.getElementById('notif-count');
        if (!badge) return;
        total = Number(total || 0);
        badge.textContent = total > 0 ? (total > 99 ? '99+' : String(total)) : '';
        badge.hidden = total <= 0;
    }

    function carregarCentral(forcarRender) {
        var drawer = document.getElementById('notif-drawer');
        var corpo = document.getElementById('notif-drawer-corpo');
        var aberto = drawer && drawer.classList.contains('aberto');
        return fetch('api_convites.php', { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d) return;
                atualizarBadge(d.total || 0);
                if (!corpo || (!aberto && !forcarRender)) return;

                var html = '';

                if (d.convites && d.convites.length) {
                    html += '<div class="notif-secao"><p class="notif-secao-tit">✉️ Convites de projetos (' + d.convites.length + ')</p>';
                    d.convites.forEach(function (c) {
                        html += '<div class="conv-card" data-tipo="sala" data-id="' + c.sala_id + '">'
                            + '<div class="conv-topo">'
                            + '<span class="sala-dot" style="background:' + esc(c.sala_cor) + '"></span>'
                            + '<strong>' + esc(c.sala_nome) + '</strong>'
                            + '</div>'
                            + '<p class="conv-info"><strong>' + esc(c.remetente) + '</strong> convidou você como <span class="selo papel-' + esc(c.permissao) + '">' + esc(c.perm_nome) + '</span></p>'
                            + (c.sala_desc ? '<p class="conv-desc">' + esc(c.sala_desc) + '</p>' : '')
                            + '<div class="conv-acoes">'
                            + '<button type="button" class="btn-aceitar" data-conv-acao="aceitar" data-tipo="sala" data-id="' + c.sala_id + '">✅ Aceitar</button>'
                            + '<button type="button" class="botao secundario btn-recusar" data-conv-acao="recusar" data-tipo="sala" data-id="' + c.sala_id + '">✕ Recusar</button>'
                            + '</div>'
                            + '</div>';
                    });
                    html += '</div>';
                }

                if (d.convites_notas && d.convites_notas.length) {
                    html += '<div class="notif-secao"><p class="notif-secao-tit">📄 Convites de anotações (' + d.convites_notas.length + ')</p>';
                    d.convites_notas.forEach(function (n) {
                        html += '<div class="conv-card" data-tipo="nota" data-id="' + n.nota_id + '">'
                            + '<div class="conv-topo">'
                            + '<span>📄</span>'
                            + '<strong>' + esc(n.nota_titulo) + '</strong>'
                            + '</div>'
                            + '<p class="conv-info"><strong>' + esc(n.remetente) + '</strong> compartilhou esta anotação como <span class="selo papel-' + esc(n.permissao) + '">' + esc(n.perm_nome) + '</span></p>'
                            + '<div class="conv-acoes">'
                            + '<button type="button" class="btn-aceitar" data-conv-acao="aceitar" data-tipo="nota" data-id="' + n.nota_id + '">✅ Aceitar</button>'
                            + '<button type="button" class="botao secundario btn-recusar" data-conv-acao="recusar" data-tipo="nota" data-id="' + n.nota_id + '">✕ Recusar</button>'
                            + '</div>'
                            + '</div>';
                    });
                    html += '</div>';
                }

                if (d.convites_amizade && d.convites_amizade.length) {
                    html += '<div class="notif-secao"><p class="notif-secao-tit">👥 Pedidos de amizade (' + d.convites_amizade.length + ')</p>';
                    d.convites_amizade.forEach(function (a) {
                        html += '<div class="conv-card" data-tipo="amizade" data-id="' + a.amizade_id + '">'
                            + '<div class="conv-topo">'
                            + '<span class="sala-dot" style="background:' + esc(a.cor) + '"></span>'
                            + '<strong>' + esc(a.nome) + '</strong>'
                            + '</div>'
                            + '<p class="conv-info">Quer adicionar você à lista de amigos (' + esc(a.email) + ').</p>'
                            + '<div class="conv-acoes">'
                            + '<button type="button" class="btn-aceitar" data-conv-acao="aceitar" data-tipo="amizade" data-id="' + a.amizade_id + '">✅ Aceitar</button>'
                            + '<button type="button" class="botao secundario btn-recusar" data-conv-acao="recusar" data-tipo="amizade" data-id="' + a.amizade_id + '">✕ Recusar</button>'
                            + '</div>'
                            + '</div>';
                    });
                    html += '</div>';
                }

                if (d.mensagens_salas && d.mensagens_salas.length) {
                    html += '<div class="notif-secao"><p class="notif-secao-tit">💬 Mensagens não lidas nos projetos (' + d.mensagens_salas.length + ')</p>';
                    d.mensagens_salas.forEach(function (ms) {
                        html += '<a class="notif-lemb" href="projetos.php?projeto=' + ms.sala_id + '&amp;aba=chat">'
                            + '<span><span class="sala-dot" style="display:inline-block;margin-right:6px;background:' + esc(ms.sala_cor) + '"></span>' + esc(ms.sala_nome) + '</span>'
                            + '<small>' + ms.qtd + (ms.qtd === 1 ? ' nova' : ' novas') + '</small>'
                            + '</a>';
                    });
                    html += '</div>';
                }

                if (d.lembretes && d.lembretes.length) {
                    html += '<div class="notif-secao"><p class="notif-secao-tit">⏰ Lembretes de hoje / atrasados (' + d.lembretes.length + ')</p>';
                    d.lembretes.forEach(function (l) {
                        html += '<a class="notif-lemb' + (l.atrasado ? ' atrasado' : '') + '" href="lembretes.php">'
                            + '<span>' + esc(l.titulo) + '</span>'
                            + '<small>' + (l.atrasado ? '⚠️ ' : '🕒 ') + esc(l.hora) + '</small>'
                            + '</a>';
                    });
                    html += '</div>';
                }

                if (!html) {
                    html = '<div class="notif-vazio"><span>✨</span><strong>Tudo em dia!</strong><p class="suave">Nenhum convite pendente ou lembrete urgente no momento.</p></div>';
                }

                corpo.innerHTML = html;
            })
            .catch(function () { });
    }

    function responderConvite(tipo, id, acao, cardEl) {
        var drawer = document.getElementById('notif-drawer');
        var csrf = drawer ? drawer.dataset.csrf : '';
        var body = new URLSearchParams();
        body.set('csrf', csrf);
        body.set('tipo', tipo || 'sala');
        body.set('acao', acao);
        if (tipo === 'nota') body.set('nota_id', id);
        else if (tipo === 'amizade') body.set('amizade_id', id);
        else body.set('sala_id', id);

        if (cardEl) cardEl.style.opacity = '.5';

        fetch('api_convites.php', { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res && res.ok) {
                    if (acao === 'aceitar' && cardEl) {
                        cardEl.style.opacity = '1';
                        var linkHtml = '';
                        if (res.tipo === 'nota') {
                            linkHtml = '<a class="botao" href="anotacoes.php?nota=' + res.nota_id + '" style="padding:7px 12px;font-size:.84rem;margin-top:6px">Abrir anotação →</a>';
                        } else if (res.tipo === 'amizade') {
                            linkHtml = '<a class="botao" href="amigos.php" style="padding:7px 12px;font-size:.84rem;margin-top:6px">Ver amigos →</a>';
                        } else {
                            linkHtml = '<a class="botao" href="projetos.php?projeto=' + res.sala_id + '" style="padding:7px 12px;font-size:.84rem;margin-top:6px">Abrir projeto →</a>';
                        }
                        cardEl.innerHTML = '<p style="font-size:.88rem;color:var(--ok-txt);font-weight:600">✔ ' + esc(res.mensagem) + '</p>' + linkHtml;
                        // Atualiza contador sem apagar a mensagem de sucesso imediatamente
                        fetch('api_convites.php', { credentials: 'same-origin' })
                            .then(function (r) { return r.ok ? r.json() : null; })
                            .then(function (d) { if (d) atualizarBadge(d.total || 0); });
                    } else {
                        carregarCentral();
                    }
                } else {
                    carregarCentral();
                }
            })
            .catch(function () { carregarCentral(); });
    }

    function abrirDrawer(abrir) {
        var drawer = document.getElementById('notif-drawer');
        var overlay = document.getElementById('notif-overlay');
        var btn = document.getElementById('notif-btn');
        if (!drawer) return;
        var aberto = typeof abrir === 'boolean' ? abrir : !drawer.classList.contains('aberto');
        drawer.classList.toggle('aberto', aberto);
        if (overlay) overlay.hidden = !aberto;
        if (btn) btn.setAttribute('aria-expanded', aberto ? 'true' : 'false');
        if (aberto) carregarCentral(true);
    }

    // ===== Monitor de notificações nativas e dentro do app =====
    function verificar(forcar) {
        if (verificandoEmCurso) return;
        // Em abas ocultas do navegador (fora do App Desktop), pausa o polling até voltar à aba
        if (!forcar && document.hidden && !window.gsNotif) return;
        verificandoEmCurso = true;
        carregarCentral(false);
        fetch('api_notificacoes.php', { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (dados) {
                if (!dados) return;
                var ids = [];
                var salasMarc = [];
                var convMarc = [];
                var convNotasMarc = [];
                var convAmMarc = [];

                if (dados.lembretes && dados.lembretes.length) {
                    dados.lembretes.forEach(function (l) {
                        ids.push(l.id);
                        var corpo = l.descricao ? l.descricao : ('Horário: ' + l.data_hora);
                        if (l.nota_titulo) corpo += '\n📄 Nota: ' + l.nota_titulo;
                        var url = l.nota_id ? ('anotacoes.php?nota=' + l.nota_id) : 'lembretes.php';
                        mostrarNotificacao('⏰ GS Group · ' + l.titulo, corpo, url, 'lembrete-' + l.id);
                    });
                }

                if (dados.salas && dados.salas.length) {
                    var paramsAtuais = new URLSearchParams(location.search);
                    var naSalaChat = (location.pathname.indexOf('projetos.php') !== -1 || location.pathname.indexOf('salas.php') !== -1) && paramsAtuais.get('aba') === 'chat';
                    var salaAbertaId = naSalaChat ? parseInt(paramsAtuais.get('projeto') || paramsAtuais.get('sala') || '0', 10) : 0;

                    dados.salas.forEach(function (m) {
                        salasMarc.push(m.sala_id + ':' + m.id);
                        // Não dispara alerta se o usuário já estiver com o chat dessa mesma sala aberto e visível
                        if (naSalaChat && !document.hidden && salaAbertaId === parseInt(m.sala_id, 10)) return;
                        var tituloSala = m.mencionado
                            ? ('🔔 ' + m.autor_nome + ' marcou você em ' + m.sala_nome)
                            : ((m.tipo === 'evento' ? '⚡ ' : '💬 ') + m.sala_nome);
                        var corpo = m.tipo === 'evento'
                            ? (m.autor_nome + ' ' + m.mensagem)
                            : (m.autor_nome + ': ' + m.mensagem);
                        var url = 'projetos.php?projeto=' + m.sala_id + (m.tipo === 'chat' ? '&aba=chat' : '');
                        mostrarNotificacao(tituloSala, corpo, url, 'sala-' + m.id);
                    });
                }

                if (dados.convites && dados.convites.length) {
                    dados.convites.forEach(function (c) {
                        convMarc.push(c.sala_id);
                        mostrarNotificacao(
                            '✉️ Convite · ' + c.sala_nome,
                            c.remetente + ' convidou você para este projeto. Abra o sino 🔔 para aceitar ou recusar.',
                            'projetos.php',
                            'convite-' + c.sala_id
                        );
                    });
                }

                if (dados.convites_notas && dados.convites_notas.length) {
                    dados.convites_notas.forEach(function (n) {
                        convNotasMarc.push(n.nota_id);
                        mostrarNotificacao(
                            '📄 Anotação compartilhada · ' + (n.nota_titulo || 'Sem título'),
                            n.remetente + ' convidou você para acessar esta anotação. Abra o sino 🔔 para aceitar ou recusar.',
                            'anotacoes.php',
                            'convite-nota-' + n.nota_id
                        );
                    });
                }

                if (dados.convites_amizade && dados.convites_amizade.length) {
                    dados.convites_amizade.forEach(function (a) {
                        convAmMarc.push(a.amizade_id);
                        mostrarNotificacao(
                            '👥 Pedido de amizade · ' + a.remetente,
                            a.remetente + ' quer adicionar você como amigo. Abra o sino 🔔 ou a página Amigos.',
                            'amigos.php',
                            'convite-amizade-' + a.amizade_id
                        );
                    });
                }

                if (ids.length || salasMarc.length || convMarc.length || convNotasMarc.length || convAmMarc.length) {
                    var body = new URLSearchParams();
                    if (ids.length) body.set('ids', ids.join(','));
                    if (salasMarc.length) body.set('salas', salasMarc.join(','));
                    if (convMarc.length) body.set('convites', convMarc.join(','));
                    if (convNotasMarc.length) body.set('convites_notas', convNotasMarc.join(','));
                    if (convAmMarc.length) body.set('convites_amizade', convAmMarc.join(','));
                    fetch('api_notificacoes.php', { method: 'POST', credentials: 'same-origin', body: body });
                }
            })
            .catch(function () { })
            .finally(function () { verificandoEmCurso = false; });
    }

    function iniciarMonitoramento() {
        if (timer) clearInterval(timer);
        verificar(true);
        timer = setInterval(function () { verificar(false); }, 20000);
    }

    function ativar() {
        if (window.gsNotif && typeof window.gsNotif.mostrar === 'function') {
            testar();
            return;
        }
        if (!('Notification' in window)) {
            testar();
            return;
        }
        Notification.requestPermission().then(function (perm) {
            atualizarUI();
            if (perm === 'granted') {
                mostrarNotificacao('✦ GS Group', 'Notificações no computador ativadas com sucesso!', 'lembretes.php', 'gs-ativado');
                iniciarMonitoramento();
            }
        });
    }

    function testar() {
        if (!window.gsNotif && ('Notification' in window) && Notification.permission === 'default') {
            ativar();
            return;
        }
        mostrarNotificacao('⏰ GS Group · Teste de notificação', 'Tudo certo! Seus lembretes e convites aparecerão aqui.', 'lembretes.php', 'gs-teste-' + Date.now());
    }

    function instalar() {
        if (!instalacaoEvento) return;
        instalacaoEvento.prompt();
        instalacaoEvento.userChoice.then(function () {
            instalacaoEvento = null;
            var btnInst = document.getElementById('btn-instalar-app');
            if (btnInst) btnInst.hidden = true;
        });
    }

    window.GSNotif = { ativar: ativar, testar: testar, verificar: verificar, instalar: instalar, abrirDrawer: abrirDrawer };

    document.addEventListener('DOMContentLoaded', function () {
        atualizarUI();
        iniciarMonitoramento();

        var btnTop = document.getElementById('notif-btn');
        if (btnTop) btnTop.addEventListener('click', function () { abrirDrawer(); });

        var btnFechar = document.getElementById('notif-fechar');
        if (btnFechar) btnFechar.addEventListener('click', function () { abrirDrawer(false); });

        var overlay = document.getElementById('notif-overlay');
        if (overlay) overlay.addEventListener('click', function () { abrirDrawer(false); });

        var pcBtn = document.getElementById('notif-pc-btn');
        if (pcBtn) pcBtn.addEventListener('click', function () {
            if (window.gsNotif || !('Notification' in window) || Notification.permission === 'granted') testar();
            else ativar();
        });

        var corpo = document.getElementById('notif-drawer-corpo');
        if (corpo) {
            corpo.addEventListener('click', function (e) {
                var b = e.target.closest('[data-conv-acao]');
                if (!b) return;
                responderConvite(b.dataset.tipo || 'sala', b.dataset.id, b.dataset.convAcao, b.closest('.conv-card'));
            });
        }

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') abrirDrawer(false);
        });

        var btnAtivar = document.getElementById('btn-ativar-notif');
        if (btnAtivar) btnAtivar.addEventListener('click', ativar);

        var btnTestar = document.getElementById('btn-testar-notif');
        if (btnTestar) btnTestar.addEventListener('click', testar);

        var btnInst = document.getElementById('btn-instalar-app');
        if (btnInst) btnInst.addEventListener('click', instalar);

        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) verificar(true);
        });

        // ===== Botão de seleção de servidor (Localhost / Servidor Dedicado no App Desktop) =====
        var btnSrv = document.getElementById('btn-servidor-app');
        var txtSrv = document.getElementById('servidor-btn-txt');
        if (btnSrv && txtSrv && window.gsConfig && window.gsConfig.abrir) {
            window.gsConfig.carregar().then(function (cfg) {
                if (!cfg) return;
                var ehRemoto = cfg.modo === 'remoto';
                btnSrv.hidden = false;
                btnSrv.classList.toggle('dedicado', ehRemoto);
                txtSrv.textContent = ehRemoto ? '🌐 Dedicado' : '🖥️ Localhost';
                btnSrv.title = (ehRemoto ? 'Servidor Dedicado: ' : 'Localhost: ') + (cfg.urlAtual || '') + ' · Clique para trocar';
            }).catch(function () { });

            btnSrv.addEventListener('click', function () {
                window.gsConfig.abrir();
            });
        }

        // ===== Botão e barra visível de atualização (App Desktop Convencional e Offline) =====
        var btnUpd = document.getElementById('btn-update-app');
        var txtUpd = document.getElementById('update-btn-txt');
        if (btnUpd && txtUpd && window.gsUpdater) {
            var estadoUpd = { status: 'ocioso', versaoAtual: '' };
            var timerResetUpd = null;
            var barraUpd = null;

            function obterBarraUpdate() {
                if (barraUpd && document.body.contains(barraUpd)) return barraUpd;
                barraUpd = document.createElement('div');
                barraUpd.id = 'gs-update-bar';
                barraUpd.className = 'gs-update-bar';
                barraUpd.hidden = true;
                barraUpd.setAttribute('role', 'status');
                barraUpd.setAttribute('aria-live', 'polite');
                barraUpd.innerHTML =
                    '<div class="gs-upd-topo">'
                    + '<strong id="gs-upd-titulo">🔄 Atualizando GS Group</strong>'
                    + '<span id="gs-upd-pct" class="gs-upd-pct">0%</span>'
                    + '<button type="button" id="gs-upd-fechar" class="gs-toast-fechar" hidden title="Fechar aviso">✕</button>'
                    + '</div>'
                    + '<div id="gs-upd-track" class="gs-upd-track"><div id="gs-upd-fill" class="gs-upd-fill"></div></div>'
                    + '<p id="gs-upd-msg" class="gs-upd-msg"></p>'
                    + '<div id="gs-upd-acoes" class="gs-upd-acoes" hidden>'
                    + '<button type="button" id="gs-upd-reiniciar" class="botao" hidden style="padding:7px 14px;font-size:.82rem">🔄 Reiniciar programa para aplicar</button>'
                    + '<button type="button" id="gs-upd-retry" class="botao" style="padding:6px 12px;font-size:.8rem">🔄 Tentar novamente</button>'
                    + '<a id="gs-upd-manual" href="download.php" class="botao secundario" style="padding:6px 12px;font-size:.8rem">⬇️ Baixar instalador (.exe)</a>'
                    + '</div>';
                document.body.appendChild(barraUpd);

                barraUpd.querySelector('#gs-upd-fechar').addEventListener('click', function () {
                    barraUpd.hidden = true;
                    barraUpd.style.display = 'none';
                });
                barraUpd.querySelector('#gs-upd-reiniciar').addEventListener('click', function () {
                    if (window.gsUpdater && window.gsUpdater.reiniciar) {
                        window.gsUpdater.reiniciar();
                    }
                });
                barraUpd.querySelector('#gs-upd-retry').addEventListener('click', function () {
                    window.gsUpdater.verificar().then(function (r) {
                        renderUpdate(r);
                        if (r && r.status === 'disponivel') {
                            window.gsUpdater.instalar();
                        }
                    }).catch(function () { });
                });
                return barraUpd;
            }

            function atualizarBarraTela(d) {
                var mostrar = d.status === 'baixando' || d.status === 'pronto' || d.status === 'instalando' || d.status === 'erro';
                if (!mostrar) {
                    if (barraUpd) {
                        barraUpd.hidden = true;
                        barraUpd.style.display = 'none';
                    }
                    return;
                }

                var el = obterBarraUpdate();
                var tit = el.querySelector('#gs-upd-titulo');
                var pctEl = el.querySelector('#gs-upd-pct');
                var track = el.querySelector('#gs-upd-track');
                var fill = el.querySelector('#gs-upd-fill');
                var msg = el.querySelector('#gs-upd-msg');
                var acoes = el.querySelector('#gs-upd-acoes');
                var btnRei = el.querySelector('#gs-upd-reiniciar');
                var btnRet = el.querySelector('#gs-upd-retry');
                var lnkMan = el.querySelector('#gs-upd-manual');
                var fech = el.querySelector('#gs-upd-fechar');

                el.classList.remove('erro', 'ok', 'pronto');
                el.style.display = '';
                el.hidden = false;
                fech.hidden = false;

                if (d.status === 'baixando') {
                    var pct = Math.max(0, Math.min(100, parseInt(d.progresso || 0, 10)));
                    tit.textContent = '🔄 Atualizando GS Group' + (d.novaVersao ? (' para v' + d.novaVersao) : '');
                    pctEl.hidden = false;
                    pctEl.textContent = pct + '%';
                    track.hidden = false;
                    fill.style.width = pct + '%';
                    msg.textContent = 'Baixando atualização... Mantenha o aplicativo aberto.';
                    acoes.hidden = true;
                } else if (d.status === 'pronto') {
                    el.classList.add('pronto');
                    tit.textContent = '✅ Atualização pronta' + (d.novaVersao ? (' · v' + d.novaVersao) : '');
                    pctEl.hidden = false;
                    pctEl.textContent = '100%';
                    track.hidden = false;
                    fill.style.width = '100%';
                    msg.textContent = 'Download concluído sem erros! Clique no botão abaixo para reiniciar e aplicar a nova versão.';
                    acoes.hidden = false;
                    btnRei.hidden = false;
                    btnRet.hidden = true;
                    lnkMan.hidden = true;
                } else if (d.status === 'instalando') {
                    tit.textContent = '⚙️ Aplicando atualização' + (d.novaVersao ? (' v' + d.novaVersao) : '');
                    pctEl.hidden = false;
                    pctEl.textContent = '100%';
                    track.hidden = false;
                    fill.style.width = '100%';
                    msg.textContent = 'Reiniciando o GS Group para aplicar as atualizações...';
                    acoes.hidden = true;
                } else if (d.status === 'erro') {
                    el.classList.add('erro');
                    tit.textContent = '⚠️ Falha ao atualizar o GS Group';
                    pctEl.hidden = true;
                    track.hidden = true;
                    msg.textContent = d.erro || 'Não foi possível concluir a atualização automática. Verifique sua conexão ou baixe o instalador manualmente.';
                    acoes.hidden = false;
                    btnRei.hidden = true;
                    btnRet.hidden = false;
                    lnkMan.hidden = false;
                }
            }

            function renderUpdate(d) {
                if (!d) return;
                estadoUpd = d;
                btnUpd.hidden = false;
                btnUpd.classList.remove('disponivel', 'baixando', 'ok', 'erro');
                btnUpd.disabled = false;
                if (timerResetUpd) { clearTimeout(timerResetUpd); timerResetUpd = null; }

                atualizarBarraTela(d);

                var vAtual = d.versaoAtual ? ('v' + d.versaoAtual) : '';
                if (d.status === 'disponivel' && d.novaVersao) {
                    btnUpd.classList.add('disponivel');
                    txtUpd.textContent = '⬆️ Atualizar v' + d.novaVersao;
                    btnUpd.title = 'Nova versão v' + d.novaVersao + ' disponível!' + (d.notas ? ' ' + d.notas : '') + ' Clique para atualizar automaticamente.';
                } else if (d.status === 'verificando') {
                    btnUpd.disabled = true;
                    txtUpd.textContent = '⏳ Verificando...';
                    btnUpd.title = 'Verificando atualizações...';
                } else if (d.status === 'baixando') {
                    btnUpd.classList.add('baixando');
                    btnUpd.disabled = true;
                    txtUpd.textContent = '⬇️ ' + (d.progresso || 0) + '%';
                    btnUpd.title = 'Baixando atualização automática...';
                } else if (d.status === 'pronto') {
                    btnUpd.classList.add('disponivel');
                    txtUpd.textContent = '🔄 Reiniciar' + (d.novaVersao ? (' v' + d.novaVersao) : '');
                    btnUpd.title = 'Atualização baixada (100%). Clique para reiniciar e aplicar.';
                } else if (d.status === 'instalando') {
                    btnUpd.classList.add('baixando');
                    btnUpd.disabled = true;
                    txtUpd.textContent = '⚙️ Instalando...';
                    btnUpd.title = 'Instalando e reiniciando automaticamente...';
                } else if (d.status === 'atualizado') {
                    btnUpd.classList.add('ok');
                    txtUpd.textContent = '✔ Atualizado ' + vAtual;
                    btnUpd.title = 'Você já está na versão mais recente (' + vAtual + ').';
                    timerResetUpd = setTimeout(function () {
                        if (estadoUpd.status === 'atualizado') {
                            renderUpdate({ status: 'ocioso', versaoAtual: d.versaoAtual });
                        }
                    }, 3500);
                } else if (d.status === 'erro') {
                    btnUpd.classList.add('erro');
                    txtUpd.textContent = '⚠️ Erro ao atualizar';
                    btnUpd.title = d.erro || 'Clique para tentar verificar novamente.';
                } else {
                    txtUpd.textContent = '🔄 ' + (vAtual || 'Atualizar');
                    btnUpd.title = 'Versão atual: ' + (vAtual || 'Desktop') + '. Clique para verificar atualizações manualmente.';
                }
            }

            window.gsUpdater.aoMudar(renderUpdate);
            window.gsUpdater.estado().then(renderUpdate).catch(function () { });

            btnUpd.addEventListener('click', function () {
                if (estadoUpd.status === 'baixando' || estadoUpd.status === 'instalando' || estadoUpd.status === 'verificando') return;
                if (estadoUpd.status === 'pronto') {
                    atualizarBarraTela(estadoUpd);
                } else if (estadoUpd.status === 'disponivel') {
                    window.gsUpdater.instalar();
                } else {
                    window.gsUpdater.verificar().then(renderUpdate).catch(function () { });
                }
            });
        }

        // ===== Backup automático na virada de mês (salva em ~/GS Group Backups no App Desktop) =====
        if (window.gsBackup && window.gsBackup.existe && window.gsBackup.salvar) {
            function mesAnteriorStr() {
                var agora = new Date();
                var d = new Date(agora.getFullYear(), agora.getMonth() - 1, 1);
                var mm = String(d.getMonth() + 1).padStart(2, '0');
                return d.getFullYear() + '-' + mm;
            }

            function verificarBackupViradaMes() {
                var mesAnt = mesAnteriorStr();
                var chaveOk = 'gs_backup_mensal_v1';
                try {
                    if (localStorage.getItem(chaveOk) === mesAnt) return;
                } catch (e) {}

                window.gsBackup.existe(mesAnt).then(function (jaExiste) {
                    if (jaExiste) {
                        try { localStorage.setItem(chaveOk, mesAnt); } catch (e) {}
                        return;
                    }
                    return fetch('contabil.php?exportar=json&mes=' + encodeURIComponent(mesAnt), { credentials: 'same-origin' })
                        .then(function (r) {
                            var ct = (r.headers.get('content-type') || '').toLowerCase();
                            if (!r.ok || ct.indexOf('application/json') === -1) return null;
                            return r.text();
                        })
                        .then(function (jsonTxt) {
                            if (!jsonTxt) {
                                // Usuário sem permissão contábil: evita refazer a checagem neste mês
                                try { localStorage.setItem(chaveOk, mesAnt); } catch (e) {}
                                return;
                            }
                            return fetch('contabil.php?exportar=txt&mes=' + encodeURIComponent(mesAnt), { credentials: 'same-origin' })
                                .then(function (r2) { return r2.ok ? r2.text() : ''; })
                                .then(function (txtResumo) {
                                    return window.gsBackup.salvar({ mes: mesAnt, json: jsonTxt, txt: txtResumo || '' });
                                })
                                .then(function (res) {
                                    if (res && res.ok) {
                                        try { localStorage.setItem(chaveOk, mesAnt); } catch (e) {}
                                        if (typeof mostrarToast === 'function') {
                                            mostrarToast('💾 Backup mensal salvo', 'Resumo contábil de ' + mesAnt + ' salvo em ' + (res.pasta || 'GS Group Backups') + '.', 'contabil.php?mes=' + encodeURIComponent(mesAnt));
                                        }
                                    }
                                });
                        });
                }).catch(function () {});
            }

            setTimeout(verificarBackupViradaMes, 4000);
            setInterval(verificarBackupViradaMes, 60 * 60 * 1000);
        }
    });
})();
