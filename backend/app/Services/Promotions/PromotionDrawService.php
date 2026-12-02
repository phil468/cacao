<?php

namespace App\Services\Promotions;

use App\Models\PromoParticipant;
use App\Models\Promotion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PromotionDrawService
{
    public const PRIZES = [3 => 'Café molido + prensa francesa', 2 => 'Polvo de cacao + café molido', 1 => 'Caja de 10 chocolates Miskicha'];

    public function authorize(User $actor): void
    {
        abort_unless($actor->is_active && $actor->can('promotions.manage'), 403);
    }

    /** @return array{first_name:string, masked_phone:string} */
    public function identity(PromoParticipant $participant): array
    {
        $name = preg_split('/\s+/u', trim((string) $participant->getAttribute('full_name')))[0] ?? '';
        $digits = preg_replace('/\D/', '', (string) $participant->getAttribute('phone')) ?? '';

        return ['first_name' => $name ?: 'Participante', 'masked_phone' => strlen($digits) >= 3 ? '******'.substr($digits, -3) : '*********'];
    }

    /** @return array<string, mixed> */
    public function control(Promotion $promotion, User $actor): array
    {
        $this->authorize($actor);
        $draw = DB::table('promotion_draws')->where('promotion_id', $promotion->id)->first();
        $exclusions = DB::table('promotion_draw_exclusions')->where('promotion_id', $promotion->id)->get()->keyBy('participant_id');
        $entries = app(PromotionParticipationQuery::class)->forPromotion($promotion)
            ->whereHas('participant', fn ($query) => $query->whereNull('anonymized_at')->where('promotion_id', $promotion->id))
            ->with('participant')->orderBy('id')->get();
        $participants = $entries->groupBy('participant_id')->map(function ($codes) use ($exclusions): array {
            $participant = $codes->first()->participant;

            return ['id' => $participant->id, ...$this->identity($participant), 'tickets' => $codes->pluck('code')->all(),
                'excluded' => $exclusions->has($participant->id), 'reason' => $exclusions->get($participant->id)?->reason];
        })->values()->all();

        return ['promotion' => $promotion, 'draw' => $draw, 'participants' => $participants,
            'state' => $draw ? $this->publicState($draw->public_id) : null, 'prizes' => self::PRIZES];
    }

    public function participantsCsv(Promotion $promotion, User $actor): StreamedResponse
    {
        $this->authorize($actor);
        // Share the freeze/exclusion lock so each export represents one consistent list.
        [$rows, $definitive] = DB::transaction(function () use ($promotion, $actor): array {
            Promotion::whereKey($promotion->id)->lockForUpdate()->firstOrFail();
            $draw = DB::table('promotion_draws')->where('promotion_id', $promotion->id)->first();
            $rows = [];
            if ($draw !== null) {
                foreach (DB::table('promotion_draw_entries')->where('draw_id', $draw->id)->orderBy('ticket')->get(['ticket', 'first_name', 'masked_phone']) as $entry) {
                    $rows[] = [$entry->ticket, $entry->first_name, $entry->masked_phone];
                }
            } else {
                foreach ($this->control($promotion, $actor)['participants'] as $person) {
                    if (! $person['excluded']) {
                        foreach ($person['tickets'] as $ticket) {
                            $rows[] = [$ticket, $person['first_name'], $person['masked_phone']];
                        }
                    }
                }
                usort($rows, fn (array $left, array $right): int => strcmp($left[0], $right[0]));
            }

            return [$rows, $draw !== null];
        }, 5);

        return response()->streamDownload(static function () use ($rows): void {
            $stream = fopen('php://output', 'w');
            if ($stream === false) {
                return;
            }
            fwrite($stream, "\xEF\xBB\xBF"); // UTF-8 names open correctly in Excel.
            fputcsv($stream, ['Ticket', 'Nombre protegido', 'Celular protegido'], ',', '"', '');
            foreach ($rows as $row) {
                // Participant-supplied names must be text, never spreadsheet formulas.
                $safe = array_map(static fn (string $value): string => preg_match('/^[\s\x{FEFF}]*[=+@\-]/u', $value) ? "'".$value : $value, $row);
                fputcsv($stream, $safe, ',', '"', '');
            }
            fclose($stream);
        }, 'participantes-sorteo-'.$promotion->id.($definitive ? '-definitiva' : '-provisional').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function exclude(Promotion $promotion, User $actor, int $participantId, bool $excluded, string $reason): void
    {
        $this->authorize($actor);
        validator(['reason' => $reason], ['reason' => 'required|string|min:5|max:1000'])->validate();
        DB::transaction(function () use ($promotion, $actor, $participantId, $excluded, $reason): void {
            Promotion::whereKey($promotion->id)->lockForUpdate()->firstOrFail();
            $this->assertNotFrozen($promotion);
            PromoParticipant::where('promotion_id', $promotion->id)->findOrFail($participantId);
            $query = DB::table('promotion_draw_exclusions')->where('promotion_id', $promotion->id)->where('participant_id', $participantId);
            if ($excluded) {
                $query->updateOrInsert(['promotion_id' => $promotion->id, 'participant_id' => $participantId], ['actor_id' => $actor->id, 'reason' => $reason, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $query->delete();
            }
            app(PromotionService::class)->audit($promotion->id, $actor, $excluded ? 'draw.participant.excluded' : 'draw.participant.included', ['participant_id' => $participantId, 'reason' => $reason]);
        }, 5);
    }

    public function freeze(Promotion $promotion, User $actor): string
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($promotion, $actor): string {
            $current = Promotion::whereKey($promotion->id)->lockForUpdate()->firstOrFail();
            $saved = DB::table('promotion_draws')->where('promotion_id', $promotion->id)->first();
            if ($saved) {
                return $saved->public_id;
            }
            if (! $current->legal_reviewed || ! $current->ends_at || now()->lte($current->ends_at)) {
                throw ValidationException::withMessages(['draw' => 'Primero debe finalizar el plazo de registro y estar aprobadas las bases.']);
            }
            $excluded = DB::table('promotion_draw_exclusions')->where('promotion_id', $promotion->id)->pluck('participant_id');
            $codes = app(PromotionParticipationQuery::class)->forPromotion($current)->whereNotIn('participant_id', $excluded)
                ->whereHas('participant', fn ($query) => $query->whereNull('anonymized_at')->where('promotion_id', $current->id))
                ->with('participant')->orderBy('id')->get();
            if ($codes->count() < 3) {
                throw ValidationException::withMessages(['draw' => 'Se requieren al menos tres tickets válidos para los tres premios.']);
            }
            $publicId = (string) Str::uuid();
            $hash = hash('sha256', $codes->map(fn ($code): string => $code->id.':'.$code->code.':'.$code->participant_id)->implode("\n"));
            $drawId = DB::table('promotion_draws')->insertGetId(['promotion_id' => $current->id, 'public_id' => $publicId, 'actor_id' => $actor->id,
                'entry_count' => $codes->count(), 'entries_hash' => $hash, 'frozen_at' => now()]);
            foreach ($codes->chunk(250) as $chunk) {
                DB::table('promotion_draw_entries')->insert($chunk->map(fn ($code): array => ['draw_id' => $drawId, 'code_id' => $code->id,
                    'participant_id' => $code->participant_id, 'ticket' => $code->code, ...$this->identity($code->participant)])->all());
            }
            app(PromotionService::class)->audit($current->id, $actor, 'draw.frozen', ['draw_id' => $drawId, 'entry_count' => $codes->count(), 'entries_hash' => $hash]);

            return $publicId;
        }, 5);
    }

    public function select(Promotion $promotion, User $actor, int $rank, int $seconds): void
    {
        $this->authorize($actor);
        validator(['rank' => $rank, 'seconds' => $seconds], ['rank' => 'required|integer|in:1,2,3', 'seconds' => 'required|integer|between:3,60'])->validate();
        DB::transaction(function () use ($promotion, $actor, $rank, $seconds): void {
            // All draw mutations serialize on the same promotion row, including retries.
            $current = Promotion::whereKey($promotion->id)->lockForUpdate()->firstOrFail();
            $draw = DB::table('promotion_draws')->where('promotion_id', $current->id)->first();
            abort_unless($draw !== null, 422, 'Primero confirma la lista definitiva.');
            if (! $current->draw_at || now()->lt($current->draw_at)) {
                throw ValidationException::withMessages(['draw' => 'Todavía no llega la fecha y hora programada del sorteo.']);
            }
            $results = DB::table('promotion_draw_results')->where('draw_id', $draw->id)->orderByDesc('prize_rank')->get();
            if ($results->contains('prize_rank', $rank)) {
                return; // A lost response or double click never selects another winner.
            }
            if ($rank !== 3 - $results->count() || $results->contains(fn ($row): bool => Carbon::parse($row->reveal_at)->isFuture())) {
                throw ValidationException::withMessages(['draw' => 'Sigue el orden del tercer premio al primero y espera la revelación anterior.']);
            }
            $pool = DB::table('promotion_draw_entries')->where('draw_id', $draw->id)->whereNotIn('id', $results->pluck('entry_id'))->orderBy('id');
            $count = $pool->count();
            abort_if($count < 1, 422, 'No quedan tickets para sortear.');
            $entry = $pool->offset(random_int(0, $count - 1))->first();
            $resultId = DB::table('promotion_draw_results')->insertGetId(['draw_id' => $draw->id, 'entry_id' => $entry->id, 'actor_id' => $actor->id,
                'prize_rank' => $rank, 'countdown_seconds' => $seconds, 'created_at' => now(), 'reveal_at' => now()->addSeconds($seconds)]);
            app(PromotionService::class)->audit($current->id, $actor, 'draw.prize.selected', ['result_id' => $resultId, 'prize_rank' => $rank, 'eligible_count' => $count, 'algorithm' => 'random_int_uniform_index_v1']);
        }, 5);
    }

    /**
     * Explicit public allowlist: never serialize a participant, exclusion or pending winner.
     *
     * @return array<string, mixed>
     */
    public function publicState(string $publicId): array
    {
        $draw = DB::table('promotion_draws')->where('public_id', $publicId)->first();
        abort_unless($draw !== null, 404);
        $promotion = Promotion::findOrFail($draw->promotion_id);
        $results = DB::table('promotion_draw_results')->where('draw_id', $draw->id)->orderByDesc('prize_rank')->get();
        $revealed = [];
        $pending = null;
        foreach ($results as $result) {
            if (Carbon::parse($result->reveal_at)->isFuture()) {
                $pending = ['rank' => (int) $result->prize_rank, 'seconds' => (int) $result->countdown_seconds, 'reveal_at' => Carbon::parse($result->reveal_at)->toIso8601String()];
            } else {
                $entry = DB::table('promotion_draw_entries')->where('id', $result->entry_id)->first();
                $revealed[] = ['rank' => (int) $result->prize_rank, 'prize' => self::PRIZES[$result->prize_rank], 'ticket' => $entry->ticket, 'first_name' => $entry->first_name, 'masked_phone' => $entry->masked_phone];
            }
        }

        return ['name' => $promotion->name, 'server_time' => now()->toIso8601String(), 'entry_count' => (int) $draw->entry_count,
            'entries_hash' => $draw->entries_hash, 'results' => $revealed, 'pending' => $pending, 'next_rank' => $results->count() < 3 ? 3 - $results->count() : null,
            'prizes' => self::PRIZES, 'participants' => DB::table('promotion_draw_entries')->where('draw_id', $draw->id)->orderBy('id')->get(['ticket', 'first_name', 'masked_phone'])->all()];
    }

    private function assertNotFrozen(Promotion $promotion): void
    {
        if (DB::table('promotion_draws')->where('promotion_id', $promotion->id)->exists()) {
            throw ValidationException::withMessages(['draw' => 'La lista ya es definitiva. No se pueden cambiar participantes ni repetir el sorteo.']);
        }
    }
}
