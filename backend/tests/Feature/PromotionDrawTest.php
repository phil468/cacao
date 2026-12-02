<?php

use App\Models\PromoCode;
use App\Models\PromoParticipant;
use App\Models\Promotion;
use App\Models\PromotionAuditLog;
use App\Models\User;
use App\Services\Promotions\PromotionDrawService;
use App\Services\Promotions\PromotionDrawSimulationService;
use App\Services\Promotions\PromotionRegistrationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->withoutVite();
    Permission::findOrCreate('promotions.manage', 'web');
    $this->admin = User::create(['name' => 'Draw manager', 'email' => 'draw-admin@example.test', 'password' => 'secretsecret', 'is_active' => true]);
    $this->admin->givePermissionTo('promotions.manage');
    $this->promotion = Promotion::create(['name' => 'Aniversario', 'slug' => 'draw-fixture', 'starts_at' => now()->subDays(3), 'ends_at' => now()->subDay(),
        'draw_at' => now()->subHour(), 'minimum_amount' => 2000, 'amount_per_code' => 2000, 'is_active' => false, 'legal_reviewed' => true,
        'terms_content' => 'Bases revisadas', 'privacy_content' => 'Datos protegidos']);
    $this->person = PromoParticipant::create(['promotion_id' => $this->promotion->id, 'full_name' => 'Ángela Apellido Privado', 'email' => 'angela-private@example.test', 'phone' => '+51 999 888 123', 'terms_accepted_at' => now()->subDays(2)]);
    $this->testPerson = PromoParticipant::create(['promotion_id' => $this->promotion->id, 'full_name' => 'Prueba Exclusiva', 'email' => 'test-private@example.test', 'phone' => '988777456', 'terms_accepted_at' => now()->subDays(2)]);
    foreach (['AAAAA2', 'AAAAA3', 'AAAAA4', 'AAAAA5'] as $ticket) {
        PromoCode::create(['promotion_id' => $this->promotion->id, 'code' => $ticket, 'participant_id' => $this->person->id, 'status' => 'registered', 'activation_mode' => 'courtesy', 'activated_at' => now()->subDays(2), 'generated_at' => now()->subDays(3), 'registered_at' => now()->subDays(2)]);
    }
    PromoCode::create(['promotion_id' => $this->promotion->id, 'code' => 'TEST22', 'participant_id' => $this->testPerson->id, 'status' => 'registered', 'activation_mode' => 'courtesy', 'generated_at' => now()->subDays(3), 'registered_at' => now()->subDays(2)]);
    $this->drawService = app(PromotionDrawService::class);
});

it('freezes only included eligible tickets and keeps exclusion reasons private', function () {
    $this->drawService->exclude($this->promotion, $this->admin, $this->testPerson->id, true, 'Registro interno de ensayo privado');
    PromoCode::create(['promotion_id' => $this->promotion->id, 'code' => 'AVAIL2', 'status' => 'available', 'activation_mode' => 'reserve', 'generated_at' => now()]);
    $publicId = $this->drawService->freeze($this->promotion, $this->admin);
    expect($this->drawService->freeze($this->promotion, $this->admin))->toBe($publicId);
    $state = $this->drawService->publicState($publicId);
    expect($state['entry_count'])->toBe(4)->and($state['results'])->toBe([])->and($state['next_rank'])->toBe(3);
    $json = json_encode($state, JSON_UNESCAPED_UNICODE);
    foreach (['Prueba', 'TEST22', 'AVAIL2', 'Apellido', 'angela-private', '999888123', '999 888 123', 'Registro interno', 'participant_id', 'actor_id'] as $private) {
        expect($json)->not->toContain($private);
    }
    expect($json)->toContain('Ángela')->toContain('******123');
    expect(DB::table('promotion_draws')->count())->toBe(1)->and(DB::table('promotion_draw_entries')->count())->toBe(4);
    expect(fn () => $this->drawService->exclude($this->promotion, $this->admin, $this->person->id, true, 'No se puede cambiar'))->toThrow(ValidationException::class);
    $response = $this->get(route('promo.draw.state', $publicId))->assertOk()->assertJsonPath('entry_count', 4);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    expect($response->headers->get('X-Robots-Tag'))->toContain('noindex');
    $this->get(route('promo.draw.show', $publicId))->assertOk()->assertDontSee('Prueba')->assertDontSee('Apellido')->assertSee('******123')->assertSee('Pantalla completa');
});

it('reveals prizes one by one after the countdown and never repeats a winning ticket', function () {
    $this->drawService->exclude($this->promotion, $this->admin, $this->testPerson->id, true, 'Registro de prueba');
    $publicId = $this->drawService->freeze($this->promotion, $this->admin);
    expect(fn () => $this->drawService->select($this->promotion, $this->admin, 1, 10))->toThrow(ValidationException::class);
    $this->drawService->select($this->promotion, $this->admin, 3, 10);
    $this->drawService->select($this->promotion, $this->admin, 3, 10);
    expect(DB::table('promotion_draw_results')->count())->toBe(1);
    $state = $this->drawService->publicState($publicId);
    expect($state['results'])->toBe([])->and($state['pending']['seconds'])->toBe(10)->and($state['pending'])->not->toHaveKey('ticket');
    expect(fn () => $this->drawService->select($this->promotion, $this->admin, 2, 3))->toThrow(ValidationException::class);
    $this->travel(9)->seconds();
    expect($this->drawService->publicState($publicId)['results'])->toBe([]);
    $this->travel(2)->seconds();
    expect($this->drawService->publicState($publicId)['results'])->toHaveCount(1);
    $this->drawService->select($this->promotion, $this->admin, 2, 3);
    $this->travel(4)->seconds();
    $this->drawService->select($this->promotion, $this->admin, 1, 4);
    $this->travel(5)->seconds();
    $state = $this->drawService->publicState($publicId);
    expect($state['next_rank'])->toBeNull()->and($state['pending'])->toBeNull()->and(array_column($state['results'], 'rank'))->toBe([3, 2, 1]);
    expect(array_unique(array_column($state['results'], 'ticket')))->toHaveCount(3);
    // Tickets, not persons: another ticket of the same person remains eligible.
    expect(array_unique(array_column($state['results'], 'first_name')))->toBe(['Ángela']);
    expect(PromotionAuditLog::where('event', 'draw.prize.selected')->count())->toBe(3);
    $this->drawService->select($this->promotion, $this->admin, 1, 30);
    expect(DB::table('promotion_draw_results')->count())->toBe(3);
});

it('rejects freezing open registrations and selecting before the scheduled draw', function () {
    $this->promotion->update(['ends_at' => now()->addHour(), 'draw_at' => now()->addHours(2)]);
    expect(fn () => $this->drawService->freeze($this->promotion, $this->admin))->toThrow(ValidationException::class);
    expect(DB::table('promotion_draws')->count())->toBe(0);
    $this->promotion->update(['ends_at' => now()->subHour()]);
    $this->drawService->freeze($this->promotion, $this->admin);
    expect(fn () => $this->drawService->select($this->promotion, $this->admin, 3, 10))->toThrow(ValidationException::class);
    expect(DB::table('promotion_draw_results')->count())->toBe(0);
});

it('never resumes registration on a frozen campaign even if dates are edited', function () {
    $this->drawService->freeze($this->promotion, $this->admin);
    $this->promotion->update(['is_active' => true, 'ends_at' => now()->addHour(), 'draw_at' => now()->addHours(2)]);
    expect(fn () => app(PromotionRegistrationService::class)->register($this->promotion, 'AAAAA2', []))->toThrow(ValidationException::class);
});

it('requires active promotion managers for every private endpoint and mutation', function () {
    $this->get(route('promo.draw.control', $this->promotion))->assertRedirect();
    $outsider = User::create(['name' => 'Outsider', 'email' => 'outsider@example.test', 'password' => 'secretsecret', 'is_active' => true]);
    $this->actingAs($outsider)->get(route('promo.draw.control', $this->promotion))->assertForbidden();
    $this->post(route('promo.draw.control.freeze', $this->promotion), ['confirmed' => 1])->assertForbidden();
    $this->post(route('promo.draw.control.select', $this->promotion), ['rank' => 3, 'seconds' => 10, 'confirmed' => 1])->assertForbidden();
    $this->post(route('promo.draw.control.exclude', $this->promotion), ['participant_id' => $this->person->id, 'excluded' => 1, 'reason' => 'Registro de prueba'])->assertForbidden();
    $this->admin->update(['is_active' => false]);
    expect(fn () => $this->drawService->freeze($this->promotion, $this->admin))->toThrow(HttpException::class);
    $this->actingAs($this->admin)->get(route('promo.draw.control', $this->promotion))->assertForbidden();
});

it('validates countdown values confirmation and unknown public identifiers', function (int $seconds) {
    $this->drawService->freeze($this->promotion, $this->admin);
    expect(fn () => $this->drawService->select($this->promotion, $this->admin, 3, $seconds))->toThrow(ValidationException::class);
    $this->actingAs($this->admin)->post(route('promo.draw.control.select', $this->promotion), ['rank' => 3, 'seconds' => 10])->assertSessionHasErrors('confirmed');
    $this->get('/promo/sorteo/00000000-0000-4000-8000-000000000000/estado')->assertNotFound();
    expect(DB::table('promotion_draw_results')->count())->toBe(0);
})->with([0, 2, 61, -1]);

it('requires enough eligible tickets and prevents cross-campaign exclusions', function () {
    $this->drawService->exclude($this->promotion, $this->admin, $this->person->id, true, 'Ensayo privado');
    expect(fn () => $this->drawService->freeze($this->promotion, $this->admin))->toThrow(ValidationException::class);
    $this->drawService->exclude($this->promotion, $this->admin, $this->person->id, false, 'Incluir de nuevo');
    expect(DB::table('promotion_draw_exclusions')->where('participant_id', $this->person->id)->count())->toBe(0);
    $other = Promotion::create(['name' => 'Other', 'slug' => 'other-draw', 'minimum_amount' => 2000, 'amount_per_code' => 2000]);
    $this->actingAs($this->admin)->post(route('promo.draw.control.exclude', $other), ['participant_id' => $this->person->id, 'excluded' => 1, 'reason' => 'Ensayo privado'])->assertNotFound();
});

it('shows the private control and performs the confirmed HTTP workflow', function () {
    $this->actingAs($this->admin)->get(route('promo.draw.control', $this->promotion))->assertOk()->assertSee('Control privado', false);
    $this->from(route('promo.draw.control', $this->promotion))->post(route('promo.draw.control.freeze', $this->promotion), ['confirmed' => 1])->assertRedirect();
    $this->get(route('promo.draw.control', $this->promotion))->assertOk()->assertSee('Abrir pantalla de transmisión');
    $this->post(route('promo.draw.control.select', $this->promotion), ['rank' => 3, 'seconds' => 7, 'confirmed' => 1])->assertRedirect();
    expect(DB::table('promotion_draw_results')->value('countdown_seconds'))->toBe(7);
    $this->get(route('promo.draw.control', $this->promotion))->assertOk()->assertSee('en curso');
});

it('does not charge live state polling against the prize selection limit', function () {
    $publicId = $this->drawService->freeze($this->promotion, $this->admin);
    $this->actingAs($this->admin);
    for ($poll = 0; $poll < 12; $poll++) {
        $this->getJson(route('promo.draw.state', $publicId))->assertOk();
    }
    $this->post(route('promo.draw.control.select', $this->promotion), ['rank' => 3, 'seconds' => 10, 'confirmed' => 1])
        ->assertRedirect(route('promo.draw.control', $this->promotion));
    expect(DB::table('promotion_draw_results')->count())->toBe(1);
});

it('redirects a refreshed prize action to the safe control page without selecting', function () {
    $this->drawService->freeze($this->promotion, $this->admin);
    $this->actingAs($this->admin)->get(route('promo.draw.control.select', $this->promotion))
        ->assertRedirect(route('promo.draw.control', $this->promotion));
    expect(DB::table('promotion_draw_results')->count())->toBe(0);
});

it('downloads only three protected columns and respects exclusions before freezing', function () {
    $this->actingAs($this->admin)->get(route('promo.draw.control', $this->promotion))->assertOk()
        ->assertSee('Descargar participantes (CSV)')->assertSee(route('promo.draw.control.participants', $this->promotion), false);
    $this->drawService->exclude($this->promotion, $this->admin, $this->testPerson->id, true, 'Motivo privado de exclusión');
    $response = $this->actingAs($this->admin)->get(route('promo.draw.control.participants', $this->promotion))->assertOk()
        ->assertDownload('participantes-sorteo-'.$this->promotion->id.'-provisional.csv');
    $csv = $response->streamedContent();
    expect($csv)->toStartWith("\xEF\xBB\xBF")->toContain('Ángela')->toContain('******123');
    $lines = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim(substr($csv, 3))));
    expect($lines)->toHaveCount(5)->and($lines[0])->toBe(['Ticket', 'Nombre protegido', 'Celular protegido']);
    foreach ($lines as $line) {
        expect($line)->toHaveCount(3);
    }
    foreach (['TEST22', 'Prueba', 'Apellido', '@example.test', '999 888 123', 'Motivo privado'] as $private) {
        expect($csv)->not->toContain($private);
    }
    expect(DB::table('promotion_draws')->count())->toBe(0)->and(DB::table('promotion_draw_results')->count())->toBe(0);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('downloads the original frozen list even after a prize and participant changes', function () {
    $this->drawService->exclude($this->promotion, $this->admin, $this->testPerson->id, true, 'Registro de prueba');
    $this->drawService->freeze($this->promotion, $this->admin);
    $url = route('promo.draw.control.participants', $this->promotion);
    $before = $this->actingAs($this->admin)->get($url)->assertOk()->assertDownload('participantes-sorteo-'.$this->promotion->id.'-definitiva.csv')->streamedContent();
    $this->drawService->select($this->promotion, $this->admin, 3, 10);
    $this->person->update(['full_name' => 'Nombre Cambiado', 'phone' => '988000777']);
    $after = $this->get($url)->assertOk()->streamedContent();
    expect($after)->toBe($before)->and(DB::table('promotion_draw_results')->count())->toBe(1);
});

it('restricts participant downloads to active managers and neutralizes spreadsheet formulas', function () {
    $url = route('promo.draw.control.participants', $this->promotion);
    $this->get($url)->assertRedirect();
    $outsider = User::create(['name' => 'Visitor', 'email' => 'download-visitor@example.test', 'password' => 'secretsecret', 'is_active' => true]);
    $this->actingAs($outsider)->get($url)->assertForbidden();
    $this->person->update(['full_name' => '=1+1 Apellido']);
    $csv = $this->actingAs($this->admin)->get($url)->assertOk()->streamedContent();
    expect($csv)->toContain("'=1+1")->not->toContain('Apellido');
    $this->admin->update(['is_active' => false]);
    $this->get($url)->assertForbidden();
});

it('starts an independent labeled simulation without freezing or closing real registrations', function () {
    $this->promotion->update(['is_active' => true, 'ends_at' => now()->addDay(), 'draw_at' => now()->addDays(2)]);
    $this->drawService->exclude($this->promotion, $this->admin, $this->testPerson->id, true, 'Registro de prueba');
    $service = app(PromotionDrawSimulationService::class);
    $publicId = $service->start($this->promotion, $this->admin, 'Ensayo antes del evento', (string) Str::uuid());
    $state = $service->publicState($publicId);
    expect($state['simulation'])->toBeTrue()->and($state['next_rank'])->toBe(3)->and($state['entry_count'])->toBe(4);
    expect(json_encode($state))->not->toContain('TEST22')->not->toContain('Apellido')->not->toContain('@example.test');
    expect(DB::table('promotion_draws')->count())->toBe(0)->and(DB::table('promotion_draw_results')->count())->toBe(0);
    PromoCode::create(['promotion_id' => $this->promotion->id, 'code' => 'NEW222', 'status' => 'available', 'activation_mode' => 'courtesy', 'activated_at' => now(), 'generated_at' => now()]);
    app(PromotionRegistrationService::class)->register($this->promotion, 'NEW222', [], $this->person->id);
    expect(PromoCode::where('code', 'NEW222')->value('status'))->toBe('registered');
    $this->get(route('promo.draw.simulation.show', $publicId))->assertOk()->assertSee('data-simulation-banner', false)->assertSee('ENSAYO SIN PREMIOS REALES')->assertDontSee('Nos comunicaremos contigo');
});

it('allows simulations in production without changing real results or participant records', function () {
    $realId = $this->drawService->freeze($this->promotion, $this->admin);
    $this->drawService->select($this->promotion, $this->admin, 3, 3);
    $before = [];
    foreach (['promotions', 'promo_participants', 'promo_codes', 'promotion_draws', 'promotion_draw_entries', 'promotion_draw_results', 'promotion_draw_exclusions'] as $table) {
        $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }
    $this->app->instance('env', 'production');
    $service = app(PromotionDrawSimulationService::class);
    $simulation = $service->start($this->promotion, $this->admin, 'Ensayo en producción', (string) Str::uuid());
    foreach ([3, 2, 1] as $rank) {
        $service->select($this->promotion, $this->admin, $simulation, $rank, 3);
        $this->travel(4)->seconds();
    }
    foreach ($before as $table => $snapshot) {
        expect(DB::table($table)->orderBy('id')->get()->toJson())->toBe($snapshot);
    }
    expect($this->drawService->publicState($realId)['results'])->toHaveCount(1);
    $this->app->instance('env', 'testing');
    $this->get(route('promo.draw.show', $realId))->assertOk()->assertDontSee('data-simulation-banner', false);
});

it('archives a completed simulation and starts a fresh pool without erasing history', function () {
    $service = app(PromotionDrawSimulationService::class);
    $id = $service->start($this->promotion, $this->admin, 'Primer ensayo', (string) Str::uuid());
    foreach ([3, 2, 1] as $rank) {
        $service->select($this->promotion, $this->admin, $id, $rank, 3);
        $this->travel(4)->seconds();
    }
    $before = DB::table('promotion_draw_simulations')->where('public_id', $id)->value('results');
    $state = $service->publicState($id);
    expect(array_unique(array_column($state['results'], 'ticket')))->toHaveCount(3);
    $submission = (string) Str::uuid();
    $next = $service->start($this->promotion, $this->admin, 'Segundo ensayo', $submission, $id);
    expect($service->start($this->promotion, $this->admin, 'Segundo ensayo', $submission, $id))->toBe($next);
    expect($service->start($this->promotion, $this->admin, 'Reintento de reinicio', (string) Str::uuid(), $id))->toBe($next);
    expect(DB::table('promotion_draw_simulations')->count())->toBe(2)
        ->and(DB::table('promotion_draw_simulations')->where('public_id', $id)->value('results'))->toBe($before)
        ->and($service->publicState($next)['results'])->toBe([])->and($service->publicState($next)['next_rank'])->toBe(3)
        ->and($service->publicState($next)['entry_count'])->toBe(5)->and($service->publicState($id)['archived'])->toBeTrue()
        ->and($service->publicState($id)['results'])->toBe([])->and($service->publicState($id)['participants'])->toBe([]);
    expect(fn () => $service->select($this->promotion, $this->admin, $id, 1, 3))->toThrow(HttpException::class);
    expect(DB::table('promotion_draws')->count())->toBe(0);
});

it('keeps simulated countdowns and selection retries idempotent and ordered', function () {
    $service = app(PromotionDrawSimulationService::class);
    $submission = (string) Str::uuid();
    $id = $service->start($this->promotion, $this->admin, 'Ensayo de cuenta regresiva', $submission);
    expect($service->start($this->promotion, $this->admin, 'Ensayo de cuenta regresiva', $submission))->toBe($id);
    expect(fn () => $service->start($this->promotion, $this->admin, 'Motivo diferente', $submission))->toThrow(HttpException::class);
    expect(fn () => $service->select($this->promotion, $this->admin, $id, 1, 3))->toThrow(ValidationException::class);
    $service->select($this->promotion, $this->admin, $id, 3, 10);
    $service->select($this->promotion, $this->admin, $id, 3, 10);
    expect(json_decode(DB::table('promotion_draw_simulations')->value('results'), true))->toHaveCount(1);
    $state = $service->publicState($id);
    expect($state['results'])->toBe([])->and($state['pending'])->not->toHaveKey('ticket');
    expect(fn () => $service->select($this->promotion, $this->admin, $id, 2, 3))->toThrow(ValidationException::class);
    $this->travel(11)->seconds();
    expect($service->publicState($id)['results'])->toHaveCount(1);
    $service->select($this->promotion, $this->admin, $id, 2, 30);
    $next = $service->start($this->promotion, $this->admin, 'Reiniciar antes del final', (string) Str::uuid(), $id);
    expect($next)->not->toBe($id)->and($service->publicState($next)['results'])->toBe([])
        ->and($service->publicState($id)['pending'])->toBeNull();
});

it('never accepts a real draw identifier as a simulation to reset or select', function () {
    $realId = $this->drawService->freeze($this->promotion, $this->admin);
    $service = app(PromotionDrawSimulationService::class);
    expect(fn () => $service->start($this->promotion, $this->admin, 'Intento con sorteo real', (string) Str::uuid(), $realId))->toThrow(HttpException::class);
    expect(fn () => $service->select($this->promotion, $this->admin, $realId, 3, 3))->toThrow(HttpException::class);
    expect(DB::table('promotion_draw_simulations')->count())->toBe(0)->and(DB::table('promotion_draws')->count())->toBe(1);
});

it('requires confirmation and active managers for simulation actions and scopes them to the campaign', function () {
    $url = route('promo.draw.control.simulation.start', $this->promotion);
    $this->post($url)->assertRedirect();
    $this->actingAs($this->admin)->post($url, ['reason' => 'Ensayo de transmisión', 'submission_id' => (string) Str::uuid()])->assertSessionHasErrors('confirmed');
    $this->from(route('promo.draw.control', $this->promotion))->post($url, ['reason' => 'Ensayo de transmisión', 'submission_id' => (string) Str::uuid(), 'confirmed' => 1])->assertRedirect();
    $id = DB::table('promotion_draw_simulations')->value('public_id');
    $this->get(route('promo.draw.control.simulation', [$this->promotion, $id]))->assertOk()->assertSee('Reiniciar simulación desde cero');
    $other = Promotion::create(['name' => 'Other', 'slug' => 'simulation-other', 'minimum_amount' => 2000, 'amount_per_code' => 2000]);
    $this->get(route('promo.draw.control.simulation', [$other, $id]))->assertNotFound();
    $this->post(route('promo.draw.control.simulation.select', [$this->promotion, $id]), ['rank' => 3, 'seconds' => 3, 'confirmed' => 1])->assertRedirect();
    $this->post(route('promo.draw.control.simulation.restart', [$this->promotion, $id]), ['reason' => 'Nuevo ensayo HTTP', 'submission_id' => (string) Str::uuid(), 'confirmed' => 1])->assertRedirect();
    expect(DB::table('promotion_draw_simulations')->count())->toBe(2);
    $this->admin->update(['is_active' => false]);
    $this->get(route('promo.draw.control.simulation', [$this->promotion, $id]))->assertForbidden();
    expect(DB::table('promotion_draw_results')->count())->toBe(0);
});

it('compiles all production routes without duplicate draw route names', function () {
    $compiled = app('router')->getRoutes()->compile();
    expect($compiled)->toHaveKeys(['compiled', 'attributes']);
    expect(route('promo.draw.control', $this->promotion))->toEndWith('/promo/sorteo/control/'.$this->promotion->id);
});
