<!doctype html>
<html lang="es">
@php($isSimulation = (bool) ($state['simulation'] ?? false))
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Sorteo de aniversario · Cacao del Perú</title>@vite('resources/js/promotion-draw.js')</head>
<body class="draw-broadcast">
<main class="broadcast-shell" data-draw-stage data-state-url="{{ route($isSimulation ? 'promo.draw.simulation.state' : 'promo.draw.state', $publicId) }}">
 @if($isSimulation)<div class="simulation-banner" data-simulation-banner>SIMULACIÓN{{ $state['archived'] ? ' ARCHIVADA' : '' }} · ENSAYO SIN PREMIOS REALES</div>@endif
 <header class="broadcast-header"><div class="wordmark">CACAO<span>DEL PERÚ</span></div><div class="broadcast-title"><span class="eyebrow">UNA CELEBRACIÓN PARA COMPARTIR</span><p>{{ $state['name'] }}</p></div><div class="event-seal">SORTEO<br>DE ANIVERSARIO</div></header>
 <section class="draw-arena" aria-label="Revelación del ticket ganador">
  <div class="arena-grain" aria-hidden="true"></div><div class="orbit orbit-one" aria-hidden="true"></div><div class="orbit orbit-two" aria-hidden="true"></div>
  <div class="arena-content"><p class="eyebrow" data-stage-kicker>LA SUERTE TIENE SABOR A CACAO</p><h1 data-stage-title>Tu ticket. Tu momento.</h1><p class="stage-prize" data-stage-prize>Hoy celebramos contigo.</p>
   <div class="countdown-dial" data-countdown-dial hidden><span data-countdown>10</span><small>SEGUNDOS PARA LA REVELACIÓN</small></div>
   <div class="ticket-display" data-ticket aria-label="Ticket">✦ ✦ ✦ ✦ ✦ ✦</div><p class="animation-label" data-animation-label hidden>ANIMACIÓN · EL RESULTADO ESTÁ GUARDADO</p>
   <div class="winner-identity" data-winner hidden><p data-winner-name></p><p data-winner-phone></p><span>{{ $isSimulation ? 'Resultado de ensayo. No corresponde entregar ningún premio.' : 'Nos comunicaremos contigo para coordinar la entrega.' }}</span></div>
   <p class="stage-status" data-stage-status role="status" aria-live="polite">Esperando el inicio del tercer premio</p>
  </div><div class="confetti-field" data-confetti aria-hidden="true"></div>
 </section>
 <section class="prize-rail" aria-label="Nuestros tres premios">
 @foreach($state['prizes'] as $rank => $prize)<article class="prize-card" data-prize-rank="{{ $rank }}"><span class="prize-number">{{ $rank }}.º</span><div><p>PREMIO</p><h2>{{ $prize }}</h2><p data-prize-winner>Un ticket, una oportunidad de celebrar.</p></div></article>@endforeach
 </section>
 <footer class="broadcast-footer"><p><strong>{{ $state['entry_count'] }}</strong> tickets {{ $isSimulation ? 'en este ensayo' : 'en la lista definitiva' }} · Sin suplentes · Cada ticket ganador sale del siguiente sorteo.</p><p>{{ $isSimulation ? 'SIMULACIÓN. No hay ganadores reales ni entrega de premios. El sorteo real no se modifica.' : 'No es necesario estar presente. Para reclamar el premio, se verificará la identidad del ganador con su documento.' }}</p></footer>
 <div class="broadcast-tools"><button type="button" data-fullscreen>Pantalla completa</button><button type="button" data-hide-tools>Ocultar controles</button><span data-connection role="status">Conectando…</span></div>
 <details class="public-participants"><summary>Ver tickets participantes con datos protegidos</summary><p>Solo mostramos el primer nombre y los tres últimos dígitos del celular.</p><div class="participant-table"><table><thead><tr><th>Ticket</th><th>Primer nombre</th><th>Celular protegido</th></tr></thead><tbody>@foreach($state['participants'] as $person)<tr><td>{{ $person->ticket }}</td><td>{{ $person->first_name }}</td><td>{{ $person->masked_phone }}</td></tr>@endforeach</tbody></table></div><details><summary>Huella de la lista definitiva</summary><code class="hash">{{ $state['entries_hash'] }}</code></details></details>
 <noscript>Activa JavaScript para ver la cuenta regresiva y recibir los resultados en directo.</noscript>
</main></body></html>
