<?php

use App\Models\PromoCode;
use App\Models\PromoParticipant;
use App\Models\Promotion;
use App\Models\PromotionAuditLog;
use App\Models\User;
use App\Services\Promotions\PromotionDrawService;
use App\Services\Promotions\PromotionRegistrationService;
use Illuminate\Support\Facades\DB;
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
