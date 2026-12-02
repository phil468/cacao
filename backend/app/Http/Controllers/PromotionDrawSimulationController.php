<?php

namespace App\Http\Controllers;

use App\Models\Promotion;
use App\Services\Promotions\PromotionDrawSimulationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PromotionDrawSimulationController extends Controller
{
    public function start(Promotion $promotion, Request $request, PromotionDrawSimulationService $service): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:5|max:1000', 'submission_id' => 'required|uuid', 'confirmed' => 'accepted']);
        $publicId = $service->start($promotion, $request->user(), trim($data['reason']), $data['submission_id']);

        return redirect()->route('promo.draw.control.simulation', [$promotion, $publicId], 303);
    }

    public function control(Promotion $promotion, string $publicId, Request $request, PromotionDrawSimulationService $service): View
    {
        return view('promo.draw.simulation-control', $service->control($promotion, $request->user(), $publicId));
    }

    public function restart(Promotion $promotion, string $publicId, Request $request, PromotionDrawSimulationService $service): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:5|max:1000', 'submission_id' => 'required|uuid', 'confirmed' => 'accepted']);
        $next = $service->start($promotion, $request->user(), trim($data['reason']), $data['submission_id'], $publicId);

        return redirect()->route('promo.draw.control.simulation', [$promotion, $next], 303)->with('status', 'Ensayo anterior archivado. Nueva simulación desde cero. El sorteo real no cambió.');
    }

    public function select(Promotion $promotion, string $publicId, Request $request, PromotionDrawSimulationService $service): RedirectResponse
    {
        $data = $request->validate(['rank' => 'required|integer|in:1,2,3', 'seconds' => 'required|integer|between:3,60', 'confirmed' => 'accepted']);
        $service->select($promotion, $request->user(), $publicId, (int) $data['rank'], (int) $data['seconds']);

        return redirect()->route('promo.draw.control.simulation', [$promotion, $publicId], 303);
    }

    public function show(string $publicId, PromotionDrawSimulationService $service): View
    {
        return view('promo.draw.show', ['state' => $service->publicState($publicId), 'publicId' => $publicId]);
    }

    public function state(string $publicId, PromotionDrawSimulationService $service): JsonResponse
    {
        return response()->json($service->publicState($publicId));
    }
}
