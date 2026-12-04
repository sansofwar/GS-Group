// Tema: "auto" (segue o sistema), "light" ou "dark". Salvo no navegador.
(function () {
    var modos = ['auto', 'light', 'dark'];
    var rotulos = { auto: '🖥️ Automático', light: '☀️ Claro', dark: '🌙 Escuro' };

    function aplicar(modo) {
        if (modo === 'auto') {
            document.documentElement.removeAttribute('data-theme');
        } else {
            document.documentElement.setAttribute('data-theme', modo);
        }
    }

    // Aplica já no <head> para não "piscar" o tema errado
    var atual = localStorage.getItem('tema') || 'auto';
    aplicar(atual);

    document.addEventListener('DOMContentLoaded', function () {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'tema-btn';
        btn.title = 'Alternar tema';
        btn.textContent = rotulos[atual];

        btn.addEventListener('click', function () {
            atual = modos[(modos.indexOf(atual) + 1) % modos.length];
            localStorage.setItem('tema', atual);
            aplicar(atual);
            btn.textContent = rotulos[atual];
        });

        // Nas páginas internas o botão fica na barra superior
        var slot = document.getElementById('tema-slot');
        if (slot) {
            btn.classList.add('inline');
            slot.appendChild(btn);
        } else {
            document.body.appendChild(btn);
        }
    });
})();
