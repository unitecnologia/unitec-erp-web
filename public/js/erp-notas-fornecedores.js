document.addEventListener('DOMContentLoaded', initErpNotasFornecedores);
document.addEventListener('livewire:navigated', initErpNotasFornecedores);

let nfFornProgressTimer = null;
let nfFornProgressStepIndex = 0;
let nfFornProgressActive = false;
let nfFornLerXmlAtivo = false;
let nfFornLerXmlSemCommitTimer = null;

window.ErpNotasFornecedores = {
    startConsultaProgress: startNfFornConsultaLoteProgress,
    hideConsultaProgress: hideNfFornConsultaLoteProgress,
};

function initErpNotasFornecedores() {
    bindNotasFornecedoresConsultaTriggers();

    if (window.Livewire) {
        bindNotasFornecedoresLivewireEvents();
    } else {
        document.addEventListener('livewire:init', bindNotasFornecedoresLivewireEvents, { once: true });
    }
}

function nfFornOverlayAberto() {
    return document.querySelector(
        '.erp-notas-fornecedores-page .erp-nf-forn-danfe-modal, .erp-notas-fornecedores-page .erp-nf-forn-import-xml-modal, .erp-notas-fornecedores-page .erp-nf-forn-consulta-chave-modal, .erp-notas-fornecedores-page .erp-nfe-fiscal-overlay',
    );
}

function consultaLoteHabilitada() {
    const button = document.querySelector('.erp-notas-fornecedores-page [data-erp-key="F3"]');

    return button instanceof HTMLButtonElement && ! button.disabled;
}

function bindNotasFornecedoresConsultaTriggers() {
    if (window.__erpNfFornConsultaTriggersBound) {
        return;
    }

    window.__erpNfFornConsultaTriggersBound = true;

    document.addEventListener('keydown', (event) => {
        if (! document.querySelector('.erp-notas-fornecedores-page') || ! nfFornOverlayAberto()) {
            return;
        }

        if (! ['F2', 'F3', 'F4', 'F5', 'F6', 'F12', 'Delete'].includes(event.key)) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[wire\\:click="consultarLote"], [wire\\:click\\.prevent="consultarLote"]');

        if (! button || button.disabled || ! consultaLoteHabilitada()) {
            return;
        }

        window.setTimeout(startNfFornConsultaLoteProgress, 30);
    }, true);

    document.addEventListener('keydown', (event) => {
        if (! ['F4', 'F5'].includes(event.key) || ! document.querySelector('.erp-notas-fornecedores-page')) {
            return;
        }

        const acao = document.querySelector('.erp-notas-fornecedores-page [data-erp-key="' + event.key + '"]');

        if (! (acao instanceof HTMLButtonElement) || ! acao.disabled) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);

    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element
            ? event.target.closest('.erp-notas-fornecedores-page [data-nf-forn-btn="f4"]')
            : null;

        if (! button) {
            return;
        }

        if (nfFornLerXmlAtivo) {
            event.preventDefault();
            event.stopImmediatePropagation();

            return;
        }

        if (nfFornF4LerXmlDisponivel()) {
            startNfFornLerXmlProgress();
        }
    }, true);

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'F4' || event.defaultPrevented || ! document.querySelector('.erp-notas-fornecedores-page')) {
            return;
        }

        if (nfFornLerXmlAtivo) {
            event.preventDefault();
            event.stopImmediatePropagation();

            return;
        }

        if (event.target instanceof Element && event.target.matches('input, textarea, select, [contenteditable="true"]')) {
            return;
        }

        if (nfFornF4LerXmlDisponivel()) {
            startNfFornLerXmlProgress();
        }
    }, true);

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'F3' || event.defaultPrevented) {
            return;
        }

        if (! document.querySelector('.erp-notas-fornecedores-page')) {
            return;
        }

        if (event.target.matches('input, textarea, select, [contenteditable="true"]')) {
            return;
        }

        if (! consultaLoteHabilitada()) {
            return;
        }

        window.setTimeout(startNfFornConsultaLoteProgress, 30);
    }, true);
}

function bindNotasFornecedoresLivewireEvents() {
    if (window.__erpNfFornLivewireBound || ! window.Livewire) {
        return;
    }

    window.__erpNfFornLivewireBound = true;

    window.Livewire.on('erp-nf-forn-focus-fiscal-overlay', () => {
        hideNfFornConsultaLoteProgress();

        window.setTimeout(() => {
            document.getElementById('erp-nf-forn-fiscal-overlay-entendido')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-nf-forn-focus-consulta-chave', () => {
        window.setTimeout(() => {
            const input = document.querySelector('[data-erp-nf-forn-consulta-chave-input]');

            if (input instanceof HTMLInputElement) {
                input.focus();
                input.select();
            }
        }, 50);
    });

    window.Livewire.on('erp-nf-forn-hide-consulta-progress', () => {
        hideNfFornConsultaLoteProgress();
    });

    window.Livewire.on('erp-nf-forn-selecao', (payload) => {
        aplicarSelecaoNfForn(Array.isArray(payload) ? payload[0] : payload);
    });

    bindNfFornSingleFlightSefaz();

    window.Livewire.hook('message.processed', () => {
        if (nfFornProgressActive) {
            window.setTimeout(hideNfFornConsultaLoteProgress, 150);
        }
    });
}

/**
 * Single-flight das chamadas à SEFAZ (F3, F4, Consultar por chave): enquanto uma está em andamento,
 * F3/F4 ficam desabilitados (clique e atalho). O servidor também trava o CNPJ; aqui só se evita
 * disparar a segunda chamada. Vale para clique e teclado, pois observa o envio do Livewire.
 */
const NF_FORN_SEFAZ_METHODS = ['consultarLote', 'acaoF4', 'confirmarNota', 'confirmarConsultaChave'];

function setNfFornSefazBusy(ocupado) {
    document.querySelectorAll('.erp-notas-fornecedores-page [data-erp-key="F3"], .erp-notas-fornecedores-page [data-erp-key="F4"]').forEach((botao) => {
        if (! (botao instanceof HTMLButtonElement)) {
            return;
        }

        if (ocupado) {
            botao.dataset.nfBusyPrev = botao.disabled ? '1' : '0';
            botao.disabled = true;

            return;
        }

        // Se a tela foi renderizada pelo servidor no meio do caminho, o atributo some e vale o estado do servidor.
        if (botao.dataset.nfBusyPrev !== undefined) {
            botao.disabled = botao.dataset.nfBusyPrev === '1';
            delete botao.dataset.nfBusyPrev;
        }
    });
}

function bindNfFornSingleFlightSefaz() {
    if (window.__erpNfFornSingleFlightBound || ! window.Livewire?.hook) {
        return;
    }

    window.__erpNfFornSingleFlightBound = true;

    window.Livewire.hook('commit', ({ commit, respond, succeed, fail }) => {
        const chamadas = Array.isArray(commit?.calls) ? commit.calls : [];

        if (! chamadas.some((chamada) => NF_FORN_SEFAZ_METHODS.includes(chamada?.method))) {
            return;
        }

        const lerXml = chamadas.some((chamada) => chamada?.method === 'acaoF4');

        if (lerXml) {
            nfFornLerXmlCommitIniciado();
        }

        setNfFornSefazBusy(true);

        let liberado = false;
        const liberar = () => {
            if (liberado) {
                return;
            }

            liberado = true;
            window.setTimeout(() => setNfFornSefazBusy(false), 0);

            if (lerXml) {
                hideNfFornLerXmlProgress();
            }
        };

        respond(liberar);
        succeed(liberar);
        fail(liberar);
    });
}

/**
 * Seleção pela flag sem renderizar a grade: o servidor valida a nota (empresa) e manda o quadro
 * pronto (flag, linha, chave e estado dos botões F4/F5/DANFE). Aqui só se aplica no DOM.
 */
function aplicarSelecaoNfForn(dados) {
    const page = document.querySelector('.erp-notas-fornecedores-page');

    if (! page || ! dados) {
        return;
    }

    const id = dados.id ? String(dados.id) : '';

    page.querySelectorAll('input.erp-nf-forn__check').forEach((check) => {
        const marcado = id !== '' && check.getAttribute('data-nf-forn-id') === id;
        const linha = check.closest('tr');

        if (check.checked !== marcado) {
            check.checked = marcado;
        }

        const titulo = marcado ? 'Desmarcar nota' : 'Marcar nota';
        check.setAttribute('title', titulo);
        check.setAttribute('aria-label', titulo);

        if (linha) {
            linha.classList.toggle('erp-row-selected', marcado);
        }
    });

    const chave = page.querySelector('[data-nf-forn-chave]');

    if (chave instanceof HTMLInputElement) {
        chave.value = dados.chave || '';
    }

    const botoes = dados.botoes || {};

    ['f4', 'f5', 'danfe'].forEach((nome) => {
        const botao = page.querySelector('[data-nf-forn-btn="' + nome + '"]');
        const estado = botoes[nome];

        if (! (botao instanceof HTMLButtonElement) || ! estado) {
            return;
        }

        botao.disabled = !! estado.disabled;
        botao.setAttribute('title', estado.title || '');
    });

    const modo = botoes.f4 ? botoes.f4.mode : null;

    if (modo) {
        const xml = page.querySelector('[data-nf-forn-f4="xml"]');
        const confirmar = page.querySelector('[data-nf-forn-f4="confirmar"]');

        if (xml) {
            xml.style.display = modo === 'xml' ? 'contents' : 'none';
        }

        if (confirmar) {
            confirmar.style.display = modo === 'xml' ? 'none' : 'contents';
        }
    }
}

function getNfFornConsultaLoteProgressOverlay() {
    return document.querySelector('[data-erp-nf-forn-fiscal-progress]');
}

function resetNfFornConsultaLoteProgressUi(overlay) {
    if (! overlay) {
        return;
    }

    nfFornProgressStepIndex = 0;

    const panel = overlay.querySelector('[data-erp-nf-forn-fiscal-progress-panel]') ?? overlay;
    const steps = Array.from(panel.querySelectorAll('[data-erp-nf-forn-fiscal-step]'));
    const statusEl = panel.querySelector('[data-erp-nf-forn-fiscal-step-status]');
    const barEl = panel.querySelector('[data-erp-nf-forn-fiscal-step-bar]');

    steps.forEach((step, index) => {
        step.classList.toggle('is-active', index === 0);
        step.classList.toggle('is-done', false);
    });

    if (statusEl && steps[0]) {
        statusEl.textContent = `${steps[0].textContent.trim()}…`;
    }

    if (barEl) {
        barEl.style.width = '12%';
    }
}

function advanceNfFornConsultaLoteProgress(overlay) {
    const panel = overlay.querySelector('[data-erp-nf-forn-fiscal-progress-panel]') ?? overlay;
    const steps = Array.from(panel.querySelectorAll('[data-erp-nf-forn-fiscal-step]'));
    const statusEl = panel.querySelector('[data-erp-nf-forn-fiscal-step-status]');
    const barEl = panel.querySelector('[data-erp-nf-forn-fiscal-step-bar]');

    if (steps.length === 0) {
        return;
    }

    if (nfFornProgressStepIndex < steps.length - 1) {
        steps[nfFornProgressStepIndex].classList.remove('is-active');
        steps[nfFornProgressStepIndex].classList.add('is-done');
        nfFornProgressStepIndex += 1;
        steps[nfFornProgressStepIndex].classList.add('is-active');
    }

    if (statusEl && steps[nfFornProgressStepIndex]) {
        statusEl.textContent = `${steps[nfFornProgressStepIndex].textContent.trim()}…`;
    }

    if (barEl) {
        const percent = Math.min(100, Math.round(((nfFornProgressStepIndex + 1) / steps.length) * 100));
        barEl.style.width = `${percent}%`;
    }
}

function stopNfFornConsultaLoteProgress() {
    nfFornProgressActive = false;

    if (nfFornProgressTimer) {
        window.clearInterval(nfFornProgressTimer);
        nfFornProgressTimer = null;
    }
}

function startNfFornConsultaLoteProgress() {
    const overlay = getNfFornConsultaLoteProgressOverlay();

    if (! overlay) {
        return;
    }

    stopNfFornConsultaLoteProgress();
    nfFornProgressActive = true;
    overlay.classList.add('is-visible');
    overlay.setAttribute('aria-busy', 'true');
    resetNfFornConsultaLoteProgressUi(overlay);

    window.setTimeout(() => {
        if (! nfFornProgressActive) {
            return;
        }

        advanceNfFornConsultaLoteProgress(overlay);
    }, 700);

    nfFornProgressTimer = window.setInterval(() => {
        const currentOverlay = getNfFornConsultaLoteProgressOverlay();

        if (! nfFornProgressActive || ! currentOverlay) {
            stopNfFornConsultaLoteProgress();

            return;
        }

        advanceNfFornConsultaLoteProgress(currentOverlay);
    }, 850);
}

function hideNfFornConsultaLoteProgress() {
    stopNfFornConsultaLoteProgress();

    document.querySelectorAll('[data-erp-nf-forn-fiscal-progress]').forEach((overlay) => {
        overlay.classList.remove('is-visible');
        overlay.setAttribute('aria-busy', 'false');
    });

    resetNfFornConsultaLoteProgressUi(getNfFornConsultaLoteProgressOverlay());
}

/**
 * F4 só mostra "Lendo XML" quando o botão está habilitado e no modo Ler XML (nota aceita).
 */
function nfFornF4LerXmlDisponivel() {
    if (nfFornOverlayAberto()) {
        return false;
    }

    const botao = document.querySelector('.erp-notas-fornecedores-page [data-nf-forn-btn="f4"]');
    const rotuloXml = botao?.querySelector('[data-nf-forn-f4="xml"]');

    return botao instanceof HTMLButtonElement
        && ! botao.disabled
        && rotuloXml instanceof HTMLElement
        && rotuloXml.style.display !== 'none';
}

function startNfFornLerXmlProgress() {
    const overlay = document.querySelector('[data-erp-nf-forn-ler-xml-progress]');

    if (! overlay) {
        return;
    }

    nfFornLerXmlAtivo = true;
    overlay.classList.add('is-visible');
    overlay.setAttribute('aria-busy', 'true');

    // Se o Livewire não chegar a enviar o acaoF4 (atalho barrado), não deixa a tela travada.
    window.clearTimeout(nfFornLerXmlSemCommitTimer);
    nfFornLerXmlSemCommitTimer = window.setTimeout(hideNfFornLerXmlProgress, 3000);
}

function nfFornLerXmlCommitIniciado() {
    window.clearTimeout(nfFornLerXmlSemCommitTimer);
    nfFornLerXmlSemCommitTimer = null;
}

function hideNfFornLerXmlProgress() {
    nfFornLerXmlCommitIniciado();
    nfFornLerXmlAtivo = false;

    document.querySelectorAll('[data-erp-nf-forn-ler-xml-progress]').forEach((overlay) => {
        overlay.classList.remove('is-visible');
        overlay.setAttribute('aria-busy', 'false');
    });
}
