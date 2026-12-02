<?php

namespace App\Http\Controllers;

use App\Models\Promotion;
use App\Services\Promotions\PromotionDrawService;
use App\Services\Promotions\PromotionDrawSimulationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PromotionDrawController extends Controller
{
    public function control(Promotion $promotion, Request $request, PromotionDrawService $service): View
    {
        return view('promo.draw.control', [...$service->control($promotion, $request->user()),
            'simulations' => app(PromotionDrawSimulationService::class)->history($promotion, $request->user())]);
    }

    public function participants(Promotion $promotion, Request $request, PromotionDrawService $service): StreamedResponse
    {
        return $service->participantsCsv($promotion, $request->user());
    }

    public function exclude(Promotion $promotion, Request $request, PromotionDrawService $service): RedirectResponse
    {
        $data = $request->validate(['participant_id' => 'required|integer', 'excluded' => 'required|boolean', 'reason' => 'required|string|min:5|max:1000']);
        $service->exclude($promotion, $request->user(), (int) $data['participant_id'], (bool) $data['excluded'], trim($data['reason']));

        return redirect()->route('promo.draw.control', $promotion, 303)->with('status', 'Lista actualizada. Este cambio es privado.');
    }

    public function freeze(Promotion $promotion, Request $request, PromotionDrawService $service): RedirectResponse
    {
        $request->validate(['confirmed' => 'accepted']);
        $service->freeze($promotion, $request->user());

        return redirect()->route('promo.draw.control', $promotion, 303)->with('status', 'Lista definitiva guardada. Ya puedes abrir la pantalla de transmisión.');
    }

    public function select(Promotion $promotion, Request $request, PromotionDrawService $service): RedirectResponse
    {
        $data = $request->validate(['rank' => 'required|integer|in:1,2,3', 'seconds' => 'required|integer|between:3,60', 'confirmed' => 'accepted']);
        $service->select($promotion, $request->user(), (int) $data['rank'], (int) $data['seconds']);

        return redirect()->route('promo.draw.control', $promotion, 303)->with('status', 'Resultado guardado. La pantalla pública lo revelará al terminar la cuenta regresiva. No repitas la operación para cambiarlo.');
    }

    public function show(string $publicId, PromotionDrawService $service): View
    {
        return view('promo.draw.show', ['state' => $service->publicState($publicId), 'publicId' => $publicId]);
    }

    public function state(string $publicId, PromotionDrawService $service): JsonResponse
    {
        return response()->json($service->publicState($publicId));
    }
}
