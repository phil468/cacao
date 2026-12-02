import '../css/promotion-draw.css';
import '../css/promotion-simulation.css';

// Never choose winners here. Only the server may select and reveal a result.
let controlSubmission = false;
for (const form of document.querySelectorAll('form[data-confirm]')) {
    form.addEventListener('submit', event => {
        if (!window.confirm(form.dataset.confirm)) { event.preventDefault(); return; }
        controlSubmission = true;
        for (const button of form.querySelectorAll('button')) button.disabled = true;
    });
}
document.querySelector('[data-private-search]')?.addEventListener('input', event => {
    const search = event.target.value.trim().toLocaleLowerCase();
    for (const row of document.querySelectorAll('[data-review-person]')) row.hidden = !row.textContent.toLocaleLowerCase().includes(search);
});

const control = document.querySelector('[data-draw-control]');
if (control) {
    let checking = false;
    setInterval(async () => {
        if (checking || controlSubmission) return;
        checking = true;
        try {
            const response = await fetch(control.dataset.stateUrl, {cache:'no-store', headers:{Accept:'application/json'}});
            if (!response.ok) throw new Error('state');
            const state = await response.json();
            if (controlSubmission) return;
            if (state.archived) { window.location.reload(); return; }
            const key = `${state.results.length}:${state.pending?.rank ?? 'none'}`;
            if (key !== control.dataset.stateKey) window.location.reload();
        } catch { /* A failed poll never retries a draw mutation. */ }
        finally { checking = false; }
    }, 2500);
}

const stage = document.querySelector('[data-draw-stage]');
if (stage) {
    const element = name => stage.querySelector(`[data-${name}]`);
    const arena = stage.querySelector('.draw-arena');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    let state = null, synchronizedAt = 0, serverTime = 0, fetching = false, lastSuccess = 0;
    let lastTicketFrame = 0, lastWinner = null, frameMode = null;
    function setText(name, text) { element(name).textContent = text; }
    function celebrate() {
        element('confetti').replaceChildren();
        if (reducedMotion.matches) return;
        for (let index=0; index<46; index++) {
            const particle = document.createElement('i');
            particle.style.left = `${Math.random()*100}%`;
            particle.style.setProperty('--drift', `${Math.random()*160-80}px`);
            particle.style.animationDelay = `${Math.random()*.8}s`;
            particle.style.background = index%3 === 0 ? '#fff1cb' : '#c79a4c';
            element('confetti').append(particle);
        }
        setTimeout(()=>element('confetti').replaceChildren(), 4200);
    }
    function updatePrizes() {
        for (const card of stage.querySelectorAll('[data-prize-rank]')) {
            const rank = Number(card.dataset.prizeRank);
            const winner = state.results.find(result=>result.rank===rank);
            card.classList.toggle('active', (state.pending?.rank ?? state.next_rank) === rank);
            card.classList.toggle('won', Boolean(winner));
            card.querySelector('[data-prize-winner]').textContent = winner ? `${winner.ticket} · ${winner.first_name} · ${winner.masked_phone}` : 'Un ticket, una oportunidad de celebrar.';
        }
    }
    async function poll() {
        if (fetching) return;
        fetching = true;
        try {
            const response = await fetch(stage.dataset.stateUrl, {cache:'no-store', credentials:'omit', headers:{Accept:'application/json'}});
            if (!response.ok) throw new Error('state');
            const next = await response.json();
            state = next;
            synchronizedAt = performance.now();
            serverTime = Date.parse(next.server_time);
            lastSuccess = performance.now();
            element('connection').textContent = 'Conectado · actualización en directo';
            updatePrizes();
        } catch {
            element('connection').textContent = 'Reconectando… No se realizará otro sorteo.';
        } finally { fetching = false; }
    }
    function renderFrame(now) {
        if (state?.archived) {
            frameMode = 'archived';
            arena.classList.remove('drawing', 'revealed');
            element('winner').hidden = true; element('countdown-dial').hidden = true; element('animation-label').hidden = true;
            element('confetti').replaceChildren();
            setText('stage-kicker', 'ENSAYO SIN PREMIOS REALES');
            setText('stage-title', 'Simulación archivada');
            setText('stage-prize', 'Abre la pantalla del nuevo ensayo desde el control privado.');
            setText('ticket', '✦ ✦ ✦ ✦ ✦ ✦');
            setText('stage-status', 'Este ensayo terminó. Sus resultados no son ganadores reales.');
            element('simulation-banner').textContent = 'SIMULACIÓN ARCHIVADA · ENSAYO SIN PREMIOS REALES';
        } else if (state?.pending) {
            const rank = state.pending.rank;
            const remaining = Math.max(0, Math.ceil((Date.parse(state.pending.reveal_at) - (serverTime + now - synchronizedAt))/1000));
            if (frameMode !== `pending:${rank}`) {
                frameMode = `pending:${rank}`;
                arena.classList.remove('revealed'); arena.classList.add('drawing');
                setText('stage-kicker', state.simulation ? 'SIMULACIÓN · ENSAYO SIN PREMIOS REALES' : 'EL GRAN MOMENTO ESTÁ POR LLEGAR');
                setText('stage-title', `${rank}.º premio`);
                setText('stage-prize', state.prizes[rank]);
                element('winner').hidden = true;
                element('countdown-dial').hidden = false;
                element('animation-label').hidden = false;
            }
            setText('countdown', remaining > 0 ? String(remaining).padStart(2, '0') : '✦');
            setText('stage-status', remaining > 0 ? 'Un ticket está a punto de vivir un momento especial.' : 'Esperando la confirmación del servidor…');
            if (now-lastTicketFrame > 110) {
                lastTicketFrame = now;
                // Decorative characters are not participant tickets and never determine a result.
                setText('ticket', reducedMotion.matches ? '✦ ✦ ✦ ✦ ✦ ✦' : Array.from({length:6},()=>alphabet[Math.floor(Math.random()*alphabet.length)]).join(''));
            }
        } else if (state?.results.length) {
            const winner = state.results[state.results.length-1];
            if (lastWinner !== winner.ticket) {
                const initialLoad = lastWinner === null && frameMode === null;
                lastWinner = winner.ticket; frameMode = `winner:${winner.rank}`;
                arena.classList.remove('drawing'); arena.classList.add('revealed');
                element('countdown-dial').hidden = true; element('animation-label').hidden = true;
                setText('stage-kicker', state.simulation ? 'RESULTADO DE ENSAYO · SIN PREMIO REAL' : 'UN TICKET. UNA HISTORIA PARA CELEBRAR.');
                setText('stage-title', state.simulation ? `Ensayo del ${winner.rank}.º premio` : `¡Ganador del ${winner.rank}.º premio!`);
                setText('stage-prize', winner.prize);
                setText('ticket', winner.ticket);
                setText('winner-name', winner.first_name);
                setText('winner-phone', winner.masked_phone);
                element('winner').hidden = false;
                if (!initialLoad) celebrate();
            }
            setText('stage-status', state.next_rank ? `Próximo: ${state.next_rank}.º premio · Esperando la indicación del organizador` : (state.simulation ? 'Simulación finalizada. No hay premios ni ganadores reales.' : 'Gracias por celebrar con Cacao del Perú. ¡Felicitaciones a nuestros ganadores!'));
        } else if (state?.simulation) {
            setText('stage-kicker', 'SIMULACIÓN · ENSAYO SIN PREMIOS REALES');
            setText('stage-title', 'Probemos este gran momento');
            setText('stage-status', 'Esperando el inicio del ensayo del tercer premio');
        }
        if (lastSuccess && now-lastSuccess > 10000) element('connection').textContent = 'Conexión interrumpida · esperando actualización';
        requestAnimationFrame(renderFrame);
    }
    element('fullscreen').addEventListener('click', async () => {
        try { if (document.fullscreenElement) await document.exitFullscreen(); else await document.documentElement.requestFullscreen(); }
        catch { element('connection').textContent = 'Usa F11 o la opción de pantalla completa del navegador.'; }
    });
    element('hide-tools').addEventListener('click', ()=>stage.querySelector('.broadcast-tools').hidden=true);
    // A reload resumes the saved countdown; it never starts a new draw.
    poll(); setInterval(poll, 1500); requestAnimationFrame(renderFrame);
}
