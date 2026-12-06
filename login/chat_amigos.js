(function () {
    'use strict';

    var dock = document.getElementById('fb-dock');
    if (!dock) return;

    var csrf       = dock.dataset.csrf || '';
    var chatsWrap  = document.getElementById('fb-chats-wrap');
    var amigosBox  = document.getElementById('fb-amigos-box');
    var toggleBtn  = document.getElementById('fb-amigos-toggle');
    var corpoEl    = document.getElementById('fb-amigos-corpo');
    var setaEl     = document.getElementById('fb-amigos-seta');
    var listaEl    = document.getElementById('fb-amigos-lista');
    var buscaEl    = document.getElementById('fb-busca-input');
    var onlinePill = document.getElementById('fb-online-pill');
    var onlineQtd  = document.getElementById('fb-online-qtd');
    var unreadEl   = document.getElementById('fb-unread-badge');
    var pedEl      = document.getElementById('fb-ped-badge');

    var KEY_LISTA  = 'gs_fb_amigos_aberto_v1';
    var KEY_CHATS  = 'gs_fb_chats_abertos_v1';

    var amigosCache = [];
    var amigosById  = {};
    var chatsAbertos = []; // [{ id, minimizado, ultimoId, carregado, enviando }]
    var listaAberta = false;
    var timerLista = null;
    var timerChats = null;

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function maxChats() {
        var w = window.innerWidth || 1280;
        if (w < 820) return 1;
        if (w < 1220) return 2;
        return 3;
    }

    function salvarEstado() {
        try {
            sessionStorage.setItem(KEY_LISTA, listaAberta ? '1' : '0');
            var slim = chatsAbertos.map(function (c) {
                return { id: c.id, minimizado: !!c.minimizado };
            });
            sessionStorage.setItem(KEY_CHATS, JSON.stringify(slim));
        } catch (e) {}
    }

    function restaurarEstado() {
        try {
            listaAberta = sessionStorage.getItem(KEY_LISTA) === '1';
            var raw = sessionStorage.getItem(KEY_CHATS);
            if (raw) {
                var parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) {
                    chatsAbertos = parsed
                        .filter(function (x) { return x && Number(x.id) > 0; })
                        .slice(-maxChats())
                        .map(function (x) {
                            return {
                                id: Number(x.id),
                                minimizado: !!x.minimizado,
                                ultimoId: 0,
                                carregado: false,
                                enviando: false
                            };
                        });
                }
            }
        } catch (e) {}
    }

    function avatarHtml(a, pequeno) {
        var cls = 'fb-avatar' + (pequeno ? ' fb-avatar-sm' : '');
        var inner = a && a.foto
            ? '<img src="' + esc(a.foto) + '" alt="' + esc(a.nome) + '">'
            : esc(a ? a.inicial : '?');
        var cor = a && a.cor ? a.cor : '#4f46e5';
        var onCls = a && a.online ? 'online' : 'offline';
        return '<span class="' + cls + '" style="background:' + esc(cor) + '">'
             + inner
             + '<span class="fb-status-dot ' + onCls + '"></span>'
             + '</span>';
    }

    function aplicarEstadoLista() {
        if (!corpoEl || !toggleBtn || !amigosBox) return;
        corpoEl.hidden = !listaAberta;
        amigosBox.classList.toggle('aberto', listaAberta);
        toggleBtn.setAttribute('aria-expanded', listaAberta ? 'true' : 'false');
        if (setaEl) setaEl.textContent = listaAberta ? '▾' : '▴';
    }

    function setListaAberta(abrir) {
        listaAberta = !!abrir;
        aplicarEstadoLista();
        salvarEstado();
        if (listaAberta) {
            carregarLista();
        }
    }

    function renderListaAmigos() {
        if (!listaEl) return;
        var q = buscaEl ? buscaEl.value.trim().toLowerCase() : '';
        var filtrados = amigosCache.filter(function (a) {
            return q === '' || a.nome.toLowerCase().indexOf(q) !== -1;
        });

        if (!amigosCache.length) {
            listaEl.innerHTML = '<div class="fb-vazio">'
                + 'Você ainda não adicionou amigos.<br>'
                + '<a href="amigos.php" class="fb-vazio-link">Adicionar amigos →</a>'
                + '</div>';
            return;
        }
        if (!filtrados.length) {
            listaEl.innerHTML = '<div class="fb-vazio">Nenhum amigo encontrado.</div>';
            return;
        }

        var html = '';
        filtrados.forEach(function (a) {
            var sub = a.ultima_msg
                ? a.ultima_msg
                : (a.online ? 'Disponível online' : a.status_txt);
            html += '<button type="button" class="fb-amigo-row' + (a.nao_lidas > 0 ? ' tem-nova' : '') + '" data-id="' + a.id + '">'
                  + avatarHtml(a, false)
                  + '<span class="fb-amigo-info">'
                  +   '<span class="fb-amigo-nome-row">'
                  +     '<span class="fb-amigo-nome">' + esc(a.nome) + '</span>'
                  +     (a.ultima_hora ? '<span class="fb-amigo-hora">' + esc(a.ultima_hora) + '</span>' : '')
                  +   '</span>'
                  +   '<span class="fb-amigo-sub">' + esc(sub) + '</span>'
                  + '</span>'
                  + (a.nao_lidas > 0 ? '<span class="fb-row-badge">' + a.nao_lidas + '</span>' : '')
                  + '</button>';
        });
        listaEl.innerHTML = html;
    }

    function atualizarBadgesTopo(d) {
        var on = Number(d.online || 0);
        if (onlineQtd) {
            onlineQtd.textContent = on > 0 ? String(on) : '';
        }
        if (onlinePill) {
            onlinePill.hidden = on <= 0;
        }
        if (unreadEl) {
            var nl = Number(d.nao_lidas_total || 0);
            unreadEl.textContent = nl > 0 ? (nl > 99 ? '99+' : String(nl)) : '';
            unreadEl.hidden = nl <= 0;
        }
        if (pedEl) {
            var ped = Number(d.ped_amizade || 0);
            pedEl.textContent = ped > 0 ? String(ped) : '';
            pedEl.hidden = ped <= 0;
        }
    }

    function carregarLista() {
        return fetch('api_chat_amigos.php?acao=lista', { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || !Array.isArray(d.amigos)) return;
                amigosCache = d.amigos;
                amigosById = {};
                amigosCache.forEach(function (a) { amigosById[a.id] = a; });
                atualizarBadgesTopo(d);
                renderListaAmigos();
                sincronizarCabecalhosChats();
            })
            .catch(function () {});
    }

    function obterChatEl(amigoId) {
        return chatsWrap ? chatsWrap.querySelector('.fb-chat-win[data-amigo-id="' + amigoId + '"]') : null;
    }

    function sincronizarCabecalhosChats() {
        chatsAbertos.forEach(function (c) {
            var a = amigosById[c.id];
            if (!a) return;
            var el = obterChatEl(c.id);
            if (!el) return;
            var av = el.querySelector('.fb-chat-av-slot');
            var nm = el.querySelector('.fb-chat-nome');
            var st = el.querySelector('.fb-chat-status');
            var bd = el.querySelector('.fb-chat-min-badge');
            if (av) av.innerHTML = avatarHtml(a, true);
            if (nm) nm.textContent = a.nome;
            if (st) st.textContent = a.online ? 'Online' : a.status_txt;
            if (bd) {
                var nl = c.minimizado ? Number(a.nao_lidas || 0) : 0;
                bd.textContent = nl > 0 ? (nl > 9 ? '9+' : String(nl)) : '';
                bd.hidden = nl <= 0;
            }
        });
    }

    function criarJanelaChat(chat) {
        var a = amigosById[chat.id] || {
            id: chat.id,
            nome: 'Carregando...',
            cor: '#4f46e5',
            foto: '',
            inicial: '?',
            online: false,
            status_txt: ''
        };

        var win = document.createElement('section');
        win.className = 'fb-chat-win' + (chat.minimizado ? ' minimizado' : '');
        win.dataset.amigoId = String(chat.id);
        win.innerHTML = ''
            + '<div class="fb-chat-topo" role="button" tabindex="0" title="Minimizar ou restaurar conversa">'
            +   '<span class="fb-chat-av-slot">' + avatarHtml(a, true) + '</span>'
            +   '<div class="fb-chat-titulo">'
            +     '<a class="fb-chat-nome" href="perfil.php?id=' + chat.id + '" title="Ver perfil">' + esc(a.nome) + '</a>'
            +     '<span class="fb-chat-status">' + esc(a.online ? 'Online' : a.status_txt) + '</span>'
            +   '</div>'
            +   '<span class="fb-chat-min-badge" hidden></span>'
            +   '<div class="fb-chat-ctrls">'
            +     '<button type="button" class="fb-chat-btn fb-btn-min" title="Minimizar/Restaurar">' + (chat.minimizado ? '▴' : '—') + '</button>'
            +     '<button type="button" class="fb-chat-btn fb-btn-fechar" title="Fechar conversa">✕</button>'
            +   '</div>'
            + '</div>'
            + '<div class="fb-chat-corpo"' + (chat.minimizado ? ' hidden' : '') + '>'
            +   '<div class="fb-chat-msgs"><p class="fb-vazio">Carregando mensagens...</p></div>'
            +   '<form class="fb-chat-form" autocomplete="off">'
            +     '<input type="text" class="fb-chat-input" maxlength="2000" placeholder="Escreva uma mensagem..." required>'
            +     '<button type="submit" class="fb-chat-enviar" title="Enviar">➤</button>'
            +   '</form>'
            + '</div>';

        var topo = win.querySelector('.fb-chat-topo');
        var btnMin = win.querySelector('.fb-btn-min');
        var btnFechar = win.querySelector('.fb-btn-fechar');
        var linkNome = win.querySelector('.fb-chat-nome');
        var form = win.querySelector('.fb-chat-form');
        var input = win.querySelector('.fb-chat-input');

        linkNome.addEventListener('click', function (e) {
            e.stopPropagation();
        });

        function toggleMin(e) {
            if (e) e.stopPropagation();
            chat.minimizado = !chat.minimizado;
            win.classList.toggle('minimizado', chat.minimizado);
            var corpo = win.querySelector('.fb-chat-corpo');
            if (corpo) corpo.hidden = chat.minimizado;
            btnMin.textContent = chat.minimizado ? '▴' : '—';
            salvarEstado();
            if (!chat.minimizado) {
                carregarMensagens(chat, true);
                if (input) setTimeout(function () { input.focus(); }, 40);
            }
            sincronizarCabecalhosChats();
        }

        topo.addEventListener('click', toggleMin);
        btnMin.addEventListener('click', toggleMin);

        btnFechar.addEventListener('click', function (e) {
            e.stopPropagation();
            fecharChat(chat.id);
        });

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var txt = input.value.trim();
            if (!txt || chat.enviando) return;
            chat.enviando = true;
            input.disabled = true;

            var body = new URLSearchParams();
            body.set('csrf', csrf);
            body.set('acao', 'enviar');
            body.set('amigo_id', String(chat.id));
            body.set('mensagem', txt);

            fetch('api_chat_amigos.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString()
            })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d && d.ok && d.mensagem) {
                    input.value = '';
                    anexarMensagens(chat, [d.mensagem], true);
                    carregarLista();
                } else if (d && d.erro) {
                    alert(d.erro);
                }
            })
            .catch(function () {})
            .finally(function () {
                chat.enviando = false;
                input.disabled = false;
                input.focus();
            });
        });

        return win;
    }

    function anexarMensagens(chat, msgs, forcarScroll) {
        var win = obterChatEl(chat.id);
        if (!win) return;
        var box = win.querySelector('.fb-chat-msgs');
        if (!box) return;

        var estavaNoFim = (box.scrollHeight - box.scrollTop - box.clientHeight) < 48;

        if (!chat.carregado) {
            box.innerHTML = '';
            chat.carregado = true;
        }

        if (msgs.length === 0 && box.children.length === 0) {
            box.innerHTML = '<p class="fb-vazio">Nenhuma mensagem ainda. Diga olá! 👋</p>';
            return;
        }

        if (msgs.length > 0) {
            var vazio = box.querySelector('.fb-vazio');
            if (vazio) vazio.remove();

            msgs.forEach(function (m) {
                if (m.id <= chat.ultimoId) return;
                chat.ultimoId = m.id;
                var row = document.createElement('div');
                row.className = 'fb-msg ' + (m.minha ? 'minha' : 'deles');
                row.innerHTML = '<div class="fb-msg-bolha">'
                    + '<span class="fb-msg-txt">' + esc(m.mensagem).replace(/\n/g, '<br>') + '</span>'
                    + '<span class="fb-msg-hora">' + esc(m.hora) + '</span>'
                    + '</div>';
                box.appendChild(row);
            });
        }

        if (forcarScroll || estavaNoFim) {
            box.scrollTop = box.scrollHeight;
        }
    }

    function carregarMensagens(chat, forcarScroll) {
        var url = 'api_chat_amigos.php?acao=mensagens&amigo_id=' + encodeURIComponent(chat.id)
                + '&depois=' + encodeURIComponent(chat.ultimoId || 0);
        return fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d) return;
                if (d.amigo) {
                    amigosById[d.amigo.id] = Object.assign({}, amigosById[d.amigo.id] || {}, d.amigo, { nao_lidas: 0 });
                    sincronizarCabecalhosChats();
                }
                var novas = Array.isArray(d.mensagens) ? d.mensagens : [];
                anexarMensagens(chat, novas, !!forcarScroll);
                if (novas.length > 0) {
                    // Atualiza badge geral de não lidas
                    var aLocal = amigosCache.find(function (x) { return x.id === chat.id; });
                    if (aLocal && aLocal.nao_lidas > 0) {
                        aLocal.nao_lidas = 0;
                        renderListaAmigos();
                        carregarLista();
                    }
                }
            })
            .catch(function () {});
    }

    function abrirChat(amigoId) {
        amigoId = Number(amigoId);
        if (!amigoId || !chatsWrap) return;

        var existente = chatsAbertos.find(function (c) { return c.id === amigoId; });
        if (existente) {
            existente.minimizado = false;
            var el = obterChatEl(amigoId);
            if (el) {
                el.classList.remove('minimizado');
                var corpo = el.querySelector('.fb-chat-corpo');
                if (corpo) corpo.hidden = false;
                var bMin = el.querySelector('.fb-btn-min');
                if (bMin) bMin.textContent = '—';
                var inp = el.querySelector('.fb-chat-input');
                if (inp) setTimeout(function () { inp.focus(); }, 40);
            }
            salvarEstado();
            carregarMensagens(existente, true);
            sincronizarCabecalhosChats();
            return;
        }

        // Limite de janelas simultâneas conforme largura da tela
        var lim = maxChats();
        while (chatsAbertos.length >= lim) {
            var removido = chatsAbertos.shift();
            var elRem = obterChatEl(removido.id);
            if (elRem) elRem.remove();
        }

        var novo = {
            id: amigoId,
            minimizado: false,
            ultimoId: 0,
            carregado: false,
            enviando: false
        };
        chatsAbertos.push(novo);
        var win = criarJanelaChat(novo);
        chatsWrap.appendChild(win);
        salvarEstado();
        carregarMensagens(novo, true);

        var input = win.querySelector('.fb-chat-input');
        if (input) setTimeout(function () { input.focus(); }, 60);
    }

    function fecharChat(amigoId) {
        chatsAbertos = chatsAbertos.filter(function (c) { return c.id !== amigoId; });
        var el = obterChatEl(amigoId);
        if (el) el.remove();
        salvarEstado();
    }

    // Eventos da barra de amigos
    if (toggleBtn) {
        toggleBtn.addEventListener('click', function () {
            setListaAberta(!listaAberta);
        });
    }

    if (buscaEl) {
        buscaEl.addEventListener('input', renderListaAmigos);
    }

    if (listaEl) {
        listaEl.addEventListener('click', function (e) {
            var row = e.target.closest('.fb-amigo-row');
            if (!row) return;
            var id = Number(row.dataset.id || 0);
            if (id > 0) abrirChat(id);
        });
    }

    // Polling inteligente (pausa quando aba não está visível)
    function iniciarPolling() {
        if (timerLista) clearInterval(timerLista);
        if (timerChats) clearInterval(timerChats);

        timerLista = setInterval(function () {
            if (document.hidden) return;
            carregarLista();
        }, 12000);

        timerChats = setInterval(function () {
            if (document.hidden || !chatsAbertos.length) return;
            chatsAbertos.forEach(function (c) {
                if (!c.minimizado) carregarMensagens(c, false);
            });
        }, 3500);
    }

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            carregarLista();
            chatsAbertos.forEach(function (c) {
                if (!c.minimizado) carregarMensagens(c, false);
            });
        }
    });

    // Expõe função global para abrir chat a partir de qualquer página (ex: amigos.php / perfil.php)
    window.gsAbrirChatAmigo = abrirChat;

    // Inicialização
    restaurarEstado();
    aplicarEstadoLista();

    // Recria janelas de chat salvas na sessão
    if (chatsWrap && chatsAbertos.length) {
        chatsAbertos.forEach(function (c) {
            var win = criarJanelaChat(c);
            chatsWrap.appendChild(win);
            if (!c.minimizado) {
                carregarMensagens(c, true);
            }
        });
    }

    carregarLista();
    iniciarPolling();
})();
