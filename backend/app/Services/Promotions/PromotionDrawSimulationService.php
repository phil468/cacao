<?php

namespace App\Services\Promotions;

use App\Models\Promotion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

class PromotionDrawSimulationService
{
    /** @return array<int, stdClass> */
    public function history(Promotion $promotion, User $actor): array
    {
        app(PromotionDrawService::class)->authorize($actor);

        return DB::table('promotion_draw_simulations')->where('promotion_id', $promotion->id)->orderByDesc('id')
            ->limit(20)->get(['id', 'public_id', 'created_at', 'archived_at'])->all();
    }

    /** Creates an independent rehearsal. Never writes to real draws, tickets or exclusions. */
    public function start(Promotion $promotion, User $actor, string $reason, string $submissionId, ?string $previousPublicId = null): string
    {
        app(PromotionDrawService::class)->authorize($actor);
        validator(['reason' => $reason, 'submission_id' => $submissionId], ['reason' => 'required|string|min:5|max:1000', 'submission_id' => 'required|uuid'])->validate();

        return DB::transaction(function () use ($promotion, $actor, $reason, $submissionId, $previousPublicId): string {
            Promotion::whereKey($promotion->id)->lockForUpdate()->firstOrFail();
            $previous = $previousPublicId === null ? null : $this->find($promotion, $previousPublicId);
            $saved = DB::table('promotion_draw_simulations')->where('submission_id', $submissionId)->first();
            if ($saved) {
                abort_unless((int) $saved->promotion_id === $promotion->id && (int) $saved->actor_id === $actor->id
                    && $saved->reason === $reason && $saved->previous_id === $previous?->id, 409, 'Este identificador ya se usó para otro ensayo.');

                return $saved->public_id;
            }
            if ($previous) {
                $replacement = DB::table('promotion_draw_simulations')->where('previous_id', $previous->id)->first();
                if ($replacement) {
                    return $replacement->public_id; // A retried reset cannot create another replacement.
                }
            }
            $draw = DB::table('promotion_draws')->where('promotion_id', $promotion->id)->first();
            $entries = [];
            if ($draw) {
                foreach (DB::table('promotion_draw_entries')->where('draw_id', $draw->id)->orderBy('id')->get(['ticket', 'first_name', 'masked_phone']) as $entry) {
                    $entries[] = (array) $entry;
                }
            } else {
                $control = app(PromotionDrawService::class)->control($promotion, $actor);
                foreach ($control['participants'] as $person) {
                    if (! $person['excluded']) {
                        foreach ($person['tickets'] as $ticket) {
                            $entries[] = ['ticket' => $ticket, 'first_name' => $person['first_name'], 'masked_phone' => $person['masked_phone']];
                        }
                    }
                }
            }
            if (count($entries) < 3) {
                throw ValidationException::withMessages(['simulation' => 'Se requieren al menos tres tickets incluidos para ensayar los tres premios.']);
            }
            $publicId = (string) Str::uuid();
            $id = DB::table('promotion_draw_simulations')->insertGetId(['promotion_id' => $promotion->id, 'actor_id' => $actor->id,
                'public_id' => $publicId, 'submission_id' => $submissionId, 'previous_id' => $previous?->id, 'reason' => $reason,
                'entries' => json_encode($entries, JSON_THROW_ON_ERROR), 'entries_hash' => hash('sha256', json_encode($entries, JSON_THROW_ON_ERROR)),
                'results' => '[]', 'created_at' => now()]);
            if ($previous) {
                DB::table('promotion_draw_simulations')->where('id', $previous->id)->update(['archived_at' => now(), 'archived_by' => $actor->id]);
            }
            app(PromotionService::class)->audit($promotion->id, $actor, $previous ? 'draw.simulation.restarted' : 'draw.simulation.started',
                ['simulation_id' => $id, 'previous_id' => $previous?->id, 'reason' => $reason]);

            return $publicId;
        }, 5);
    }

    /** @return array<string, mixed> */
    public function control(Promotion $promotion, User $actor, string $publicId): array
    {
        app(PromotionDrawService::class)->authorize($actor);
        $simulation = $this->find($promotion, $publicId);

        return ['promotion' => $promotion, 'simulation' => $simulation, 'state' => $this->publicState($publicId),
            'history_results' => $this->records($simulation->results)];
    }

    public function select(Promotion $promotion, User $actor, string $publicId, int $rank, int $seconds): void
    {
        app(PromotionDrawService::class)->authorize($actor);
        validator(['rank' => $rank, 'seconds' => $seconds], ['rank' => 'required|integer|in:1,2,3', 'seconds' => 'required|integer|between:3,60'])->validate();
        DB::transaction(function () use ($promotion, $actor, $publicId, $rank, $seconds): void {
            Promotion::whereKey($promotion->id)->lockForUpdate()->firstOrFail();
            $simulation = $this->find($promotion, $publicId);
            abort_if($simulation->archived_at !== null, 409, 'El ensayo está archivado. Abre la nueva simulación.');
            $results = collect($this->records($simulation->results));
            if ($results->contains('rank', $rank)) {
                return;
            }
            if ($rank !== 3 - $results->count() || $results->contains(fn (array $result): bool => Carbon::parse($result['reveal_at'])->isFuture())) {
                throw ValidationException::withMessages(['simulation' => 'Espera la revelación anterior y sigue el orden del tercero al primero.']);
            }
            $entries = collect($this->records($simulation->entries));
            $pool = $entries->whereNotIn('ticket', $results->pluck('ticket'))->values();
            abort_if($pool->isEmpty(), 422, 'No quedan tickets en este ensayo.');
            $entry = $pool[random_int(0, $pool->count() - 1)];
            $results->push([...$entry, 'rank' => $rank, 'prize' => PromotionDrawService::PRIZES[$rank], 'seconds' => $seconds,
                'reveal_at' => now()->addSeconds($seconds)->toIso8601String(), 'actor_id' => $actor->id]);
            DB::table('promotion_draw_simulations')->where('id', $simulation->id)->update(['results' => json_encode($results->all(), JSON_THROW_ON_ERROR)]);
            app(PromotionService::class)->audit($promotion->id, $actor, 'draw.simulation.prize.selected', ['simulation_id' => $simulation->id, 'prize_rank' => $rank]);
        }, 5);
    }

    /** @return array<string, mixed> */
    public function publicState(string $publicId): array
    {
        $simulation = DB::table('promotion_draw_simulations')->where('public_id', $publicId)->first();
        abort_unless($simulation !== null, 404);
        $archived = $simulation->archived_at !== null;
        $results = collect($this->records($simulation->results));
        $entries = $this->records($simulation->entries);
        $revealed = [];
        $pending = null;
        if (! $archived) {
            foreach ($results as $result) {
                if (Carbon::parse($result['reveal_at'])->isFuture()) {
                    $pending = ['rank' => $result['rank'], 'seconds' => $result['seconds'], 'reveal_at' => $result['reveal_at']];
                } else {
                    $revealed[] = array_intersect_key($result, array_flip(['rank', 'prize', 'ticket', 'first_name', 'masked_phone']));
                }
            }
        }

        return ['name' => Promotion::findOrFail($simulation->promotion_id)->name, 'simulation' => true, 'archived' => $archived,
            'server_time' => now()->toIso8601String(), 'entry_count' => count($entries), 'entries_hash' => $simulation->entries_hash,
            'results' => $revealed, 'pending' => $pending, 'next_rank' => ! $archived && $results->count() < 3 ? 3 - $results->count() : null,
            'prizes' => PromotionDrawService::PRIZES, 'participants' => $archived ? [] : array_map(static fn (array $entry): object => (object) $entry, $entries)];
    }

    /** @return list<array<string, mixed>> */
    private function records(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new \RuntimeException('Invalid simulation snapshot.');
        }
        $records = [];
        foreach ($decoded as $item) {
            if (! is_array($item)) {
                throw new \RuntimeException('Invalid simulation record.');
            }
            $record = [];
            foreach ($item as $key => $value) {
                if (! is_string($key)) {
                    throw new \RuntimeException('Invalid simulation field.');
                }
                $record[$key] = $value;
            }
            $records[] = $record;
        }

        return $records;
    }

    private function find(Promotion $promotion, string $publicId): stdClass
    {
        $simulation = DB::table('promotion_draw_simulations')->where('promotion_id', $promotion->id)->where('public_id', $publicId)->first();
        abort_unless($simulation !== null, 404);

        return $simulation;
    }
}
