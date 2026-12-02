<!doctype html>
<html lang="es">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Control privado del sorteo · Cacao del Perú</title>@vite('resources/js/promotion-draw.js')</head>
<body class="draw-control">
<main class="control-shell">
 <header><a href="{{ url('/admin/promotions') }}">Volver a promociones</a><p class="eyebrow">CACAO DEL PERÚ · CONTROL PRIVADO</p><h1>{{ $promotion->name }}</h1><p class="private-warning">No compartas esta pantalla. Comparte únicamente la vista de transmisión.</p></header>
 @if(session('status'))<p class="notice" role="status">{{ session('status') }}</p>@endif
 @if($errors->any())<div class="error" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
 <section class="control-card"><h2>Ensayar sin afectar el sorteo real</h2><p>La simulación tiene su propia pantalla y puede reiniciarse. Usa los tickets incluidos con los datos protegidos. No cambia registros, exclusiones, lista definitiva ni ganadores reales.</p>
  <form method="post" action="{{ route('promo.draw.control.simulation.start', $promotion) }}" data-confirm="¿Crear una simulación separada? No entregará premios ni modificará el sorteo real.">@csrf
   <input type="hidden" name="submission_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
   <label>Motivo del ensayo<input name="reason" minlength="5" maxlength="1000" required placeholder="Ej.: probar transmisión y cuenta regresiva"></label>
   <label class="check"><input type="checkbox" name="confirmed" value="1" required> Entiendo que es una simulación, sin premios reales.</label><button>Iniciar simulación</button>
  </form>
  @if(count($simulations ?? []))<details><summary>Historial de simulaciones (últimas 20)</summary>@foreach($simulations as $trial)<p><a href="{{ route('promo.draw.control.simulation', [$promotion, $trial->public_id]) }}">Ensayo #{{ $trial->id }} · {{ $trial->created_at }} · {{ $trial->archived_at ? 'Archivado' : 'Activo' }}</a></p>@endforeach</details>@endif
 </section>
 <h2>Sorteo real — no se reinicia</h2>
 <div class="control-grid">
 <section class="control-card"><h2>La mecánica</h2><ol><li>3.er premio: Café molido + prensa francesa.</li><li>2.º premio: Polvo de cacao + café molido.</li><li>1.er premio: Caja de 10 chocolates Miskicha.</li></ol><p>Cada ticket tiene una oportunidad. No hay suplentes. El ticket ganador no vuelve a participar; los otros tickets de la misma persona sí.</p><p>Primero revisa las exclusiones, luego confirma la lista definitiva. La selección usa aleatoriedad segura en el servidor. La animación no elige al ganador.</p><p>Cierre de registros: {{ $promotion->ends_at?->format('d/m/Y H:i:s') ?? 'Sin configurar' }} · Sorteo: {{ $promotion->draw_at?->format('d/m/Y H:i:s') ?? 'Sin configurar' }} (hora de Perú).</p></section>
 <section class="control-card">
 @if(!$draw)
  <h2>Confirmar la lista definitiva</h2><p>Revisa abajo los tickets y excluye manualmente los registros de prueba. No se excluye a nadie automáticamente.</p>
  <p>Tickets incluidos: <strong>{{ collect($participants)->reject(fn($person) => $person['excluded'])->sum(fn($person) => count($person['tickets'])) }}</strong></p>
  <form method="post" action="{{ route('promo.draw.control.freeze', $promotion) }}" data-confirm="¿Confirmas la lista definitiva? Después no podrás agregar ni excluir participantes ni reiniciar el sorteo.">@csrf
   <label class="check"><input type="checkbox" name="confirmed" value="1" required> Revisé los tickets, las exclusiones, el orden de premios y las bases vigentes. Entiendo que la lista no se podrá modificar.</label>
   <button class="gold-button">Confirmar lista definitiva</button>
  </form>
 @else
  <h2>Lista definitiva · {{ $draw->entry_count }} tickets</h2><p>Guardada: {{ $draw->frozen_at }} (Perú).</p>
  <a class="gold-button" href="{{ route('promo.draw.show', $draw->public_id) }}" target="_blank" rel="noopener noreferrer">Abrir pantalla de transmisión</a>
  <p>Captura esa pestaña o ventana en tu transmisión, nunca este panel privado.</p>
  <div data-draw-control data-state-url="{{ route('promo.draw.state', $draw->public_id) }}" data-state-key="{{ count($state['results']).':'.($state['pending']['rank'] ?? 'none') }}">
  @if($state['pending'])
   <p class="notice">Cuenta regresiva del premio {{ $state['pending']['rank'] }} en curso. El resultado ya está guardado. Espera su revelación; no es necesario volver a pulsar.</p><p>El panel se actualizará automáticamente.</p>
  @elseif($state['next_rank'])
   <form method="post" action="{{ route('promo.draw.control.select', $promotion) }}" data-confirm="¿Iniciar este premio real? El ticket quedará seleccionado y no podrá cambiarse.">@csrf
    <input type="hidden" name="rank" value="{{ $state['next_rank'] }}">
    <h3>Siguiente: {{ $state['next_rank'] }}.º premio</h3><p>{{ $prizes[$state['next_rank']] }}</p>
    <label>Cuenta regresiva antes de revelar (segundos)<input name="seconds" type="number" min="3" max="60" step="1" value="{{ old('seconds', 10) }}" required></label>
    <label class="check"><input type="checkbox" name="confirmed" value="1" required> Confirmo que este es el sorteo real de este premio.</label>
    <button class="gold-button">Sortear {{ $state['next_rank'] }}.º premio</button>
   </form>
  @else
   <h3>Sorteo finalizado</h3><p>Los tres ganadores están guardados. No hay reinicios ni suplentes.</p>
  @endif
  </div>
  <h3>Ganadores revelados</h3>@forelse($state['results'] as $result)<p><strong>{{ $result['rank'] }}.º · {{ $result['ticket'] }}</strong> · {{ $result['first_name'] }} · {{ $result['masked_phone'] }}</p>@empty<p>Aún no se han revelado ganadores.</p>@endforelse
  <details><summary>Verificación de la lista</summary><p>SHA-256 de los identificadores ordenados de tickets incluidos. Permite comprobar que la lista congelada no cambia; no demuestra por sí solo la aleatoriedad.</p><code class="hash">{{ $draw->entries_hash }}</code></details>
 @endif
 </section>
 </div>
 <section class="control-card"><h2>Revisión privada de participantes</h2><p>Las exclusiones y sus motivos nunca se envían a la transmisión. Excluir una persona retira todos sus tickets de esta lista, sin borrar su registro original.</p>
 <a class="gold-button" href="{{ route('promo.draw.control.participants', $promotion) }}">Descargar participantes (CSV)</a>
 <p>Una fila por ticket incluido: ticket, primer nombre y celular protegido. {{ $draw ? 'Descarga la lista inicial definitiva, incluidos los tickets ya premiados para su revisión. Los tickets ganadores no vuelven a sortearse.' : 'Es una lista provisional: aplica las exclusiones actuales y puede cambiar hasta que confirmes la lista definitiva.' }}</p>
 <label>Buscar por primer nombre, ticket o últimos dígitos<input type="search" data-private-search placeholder="Buscar en la revisión"></label>
 <div class="review-list">
 @foreach($participants as $person)
  <article class="review-person" data-review-person><div><strong>{{ $person['first_name'] }} · {{ $person['masked_phone'] }}</strong><p>Tickets: {{ implode(' · ', $person['tickets']) }}</p><p class="{{ $person['excluded'] ? 'excluded' : '' }}">{{ $person['excluded'] ? 'Excluido de este sorteo' : 'Incluido' }}</p>@if($person['excluded'])<p>Motivo privado: {{ $person['reason'] }}</p>@endif</div>
   @if(!$draw)<form method="post" action="{{ route('promo.draw.control.exclude', $promotion) }}">@csrf<input type="hidden" name="participant_id" value="{{ $person['id'] }}"><input type="hidden" name="excluded" value="{{ $person['excluded'] ? '0' : '1' }}"><label>Motivo privado<input name="reason" required minlength="5" maxlength="1000" placeholder="Ej.: registro de prueba"></label><button>{{ $person['excluded'] ? 'Volver a incluir' : 'Excluir del sorteo' }}</button></form>@endif
  </article>
 @endforeach
 </div>
 </section>
</main></body></html>
