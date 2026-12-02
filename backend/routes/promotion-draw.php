<?php

use App\Http\Controllers\PromotionDrawController;
use App\Models\Promotion;
use Illuminate\Support\Facades\Route;

Route::prefix('promo/sorteo/control/{promotion}')->name('promo.draw.control')->middleware(['auth', 'can:promotions.manage'])->group(function (): void {
    Route::get('/', [PromotionDrawController::class, 'control']);
    Route::get('/participantes.csv', [PromotionDrawController::class, 'participants'])->middleware('throttle:30,1,draw-export:')->name('.participants');
    // Numeric limiters otherwise share the same signature across all routes.
    // Broadcast polling must never consume the budget for a prize mutation.
    Route::post('/exclusion', [PromotionDrawController::class, 'exclude'])->middleware('throttle:30,1,draw-exclusion:')->name('.exclude');
    Route::post('/confirmar-lista', [PromotionDrawController::class, 'freeze'])->middleware('throttle:10,1,draw-freeze:')->name('.freeze');
    Route::post('/sortear', [PromotionDrawController::class, 'select'])->middleware('throttle:10,1,draw-select:')->name('.select');
    Route::get('/sortear', fn (Promotion $promotion) => redirect()->route('promo.draw.control', $promotion))->name('.select.return');
});
Route::get('/promo/sorteo/{publicId}', [PromotionDrawController::class, 'show'])->whereUuid('publicId')->name('promo.draw.show');
Route::get('/promo/sorteo/{publicId}/estado', [PromotionDrawController::class, 'state'])->whereUuid('publicId')->middleware('throttle:120,1,draw-state:')->name('promo.draw.state');
