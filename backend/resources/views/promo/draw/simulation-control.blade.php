<!doctype html>
<html lang="es">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>SIMULACIÓN · Control privado · Cacao del Perú</title>@vite('resources/js/promotion-draw.js')</head>
<body class="draw-control"><main class="control-shell">
 <header><a href="{{ route('promo.draw.control', $promotion) }}">Volver al portal del sorteo real</a><p class="eyebrow">CONTROL PRIVADO · SOLO ENSAYO</p><h1>SIMULACIÓN #{{ $simulation->id }}</h1><p>{{ $promotion->name }}</p><p class="private-warning">SIMULACIÓN SIN PREMIOS REALES. Ningún resultado de esta pantalla cuenta para el sorteo real.</p></header>
 @if(session('status'))<p class="notice" role="status">{{ session('status') }}</p>@endif
 @if($errors->any())<div class="error" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
 <div class="control-grid"><section class="control-card"><h2>Ensayo de transmisión</h2><p>{{ $state['entry_count'] }} tickets. La selección sigue el orden 3.º, 2.º y 1.º, sin repetir tickets dentro de este ensayo.</p><p>Si hay lista real definitiva, se usa una copia de ella; de lo contrario, los tickets elegibles con las exclusiones actuales. No se modifica la lista real y no es necesario esperar la fecha del evento para ensayar.</p><p>Creado: {{ $simulation->created_at }} (Perú). Motivo privado: {{ $simulation->reason }}</p>
 @if(!$simulation->archived_at)<a class="gold-button" href="{{ route('promo.draw.simulation.show', $simulation->public_id) }}" target="_blank" rel="noopener noreferrer">Abrir pantalla de SIMULACIÓN</a>@else<p class="notice">Ensayo archivado: {{ $simulation->archived_at }}. La ventana anterior ya no revela resultados ni permite nuevas selecciones.</p>@endif
 </section><section class="control-card">
 @if(!$simulation->archived_at)
 <div data-draw-control data-state-url="{{ route('promo.draw.simulation.state', $simulation->public_id) }}" data-state-key="{{ count($state['results']).':'.($state['pending']['rank'] ?? 'none') }}">
 @if($state['pending'])<p class="notice">Cuenta regresiva del ensayo en curso. Espera la revelación.</p>
 @elseif($state['next_rank'])
 <form method="post" action="{{ route('promo.draw.control.simulation.select', [$promotion, $simulation->public_id]) }}" data-confirm="¿Simular este premio? No es un ganador real.">@csrf<input type="hidden" name="rank" value="{{ $state['next_rank'] }}"><h2>Simular {{ $state['next_rank'] }}.º premio</h2><p>{{ $state['prizes'][$state['next_rank']] }}</p><label>Cuenta regresiva (segundos)<input type="number" name="seconds" min="3" max="60" step="1" value="10" required></label><label class="check"><input type="checkbox" name="confirmed" value="1" required> Confirmo que es un ensayo sin premios reales.</label><button class="gold-button">Simular {{ $state['next_rank'] }}.º premio</button></form>
 @else<h2>Simulación finalizada</h2><p>Puedes reiniciar el ensayo con el formulario inferior. El sorteo real sigue intacto.</p>@endif
 </div>
 @endif
 <h3>Resultados de ensayo{{ $simulation->archived_at ? ' archivados' : ' revelados' }}</h3>
 @forelse(($simulation->archived_at ? $history_results : $state['results']) as $result)<p>{{ $result['rank'] }}.º · {{ $result['ticket'] }} · {{ $result['first_name'] }} · {{ $result['masked_phone'] }} — SIN PREMIO REAL</p>@empty<p>Sin resultados revelados.</p>@endforelse
 </section></div>
 @if(!$simulation->archived_at)<section class="control-card"><h2>Reiniciar simulación desde cero</h2><p>Archiva este ensayo y abre otro con una URL nueva, sin resultados y con todos los tickets de la lista copiada disponibles otra vez. Se conserva el historial; no se reinicia el sorteo real. Si tienes abierta la pantalla anterior, abre después la del nuevo ensayo.</p>
 <form method="post" action="{{ route('promo.draw.control.simulation.restart', [$promotion, $simulation->public_id]) }}" data-confirm="¿Archivar este ensayo y empezar otra simulación desde cero? El sorteo real no cambiará.">@csrf<input type="hidden" name="submission_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}"><label>Motivo del reinicio<input name="reason" minlength="5" maxlength="1000" required></label><label class="check"><input type="checkbox" name="confirmed" value="1" required> Entiendo que solo reinicio esta simulación.</label><button>Reiniciar simulación desde cero</button></form></section>@endif
</main></body></html>
