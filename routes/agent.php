<?php

use App\Http\Controllers\Api\Agent\CashbackController;
use App\Http\Controllers\Api\Agent\CreditCardController;
use App\Http\Controllers\Api\Agent\LinkController;
use App\Http\Controllers\Api\Agent\LinkCreateController;
use Illuminate\Support\Facades\Route;

/*
| Agent API Gateway — /api/agent/v1. Mặc định tắt (config/agent.php); khi tắt mọi route trả 404.
| Xác thực bằng middleware `agent.auth:<feature>` (HMAC), không dùng session.
| `api/*` đã được miễn CSRF trong bootstrap/app.php.
*/
// Bot đăng comment Reels (tools/reel-bot): xác thực bằng mã bot trong ReelBotController, luôn bật.
Route::prefix('api/reel-bot')->name('reel-bot.')->middleware('throttle:60,1')->group(function () {
    Route::post('ping', [\App\Http\Controllers\Api\ReelBotController::class, 'ping'])->name('ping');
    Route::post('next', [\App\Http\Controllers\Api\ReelBotController::class, 'next'])->name('next');
    Route::post('report', [\App\Http\Controllers\Api\ReelBotController::class, 'report'])->name('report');
    Route::post('command', [\App\Http\Controllers\Api\ReelBotController::class, 'command'])->name('command');
});

Route::prefix('api/agent/v1')->name('agent.')->group(function () {
    Route::middleware('agent.auth:link')->prefix('link')->group(function () {
        Route::post('claim', [LinkController::class, 'claim'])->name('link.claim');
        Route::get('status', [LinkController::class, 'status'])->name('link.status');
        Route::post('revoke', [LinkController::class, 'revoke'])->name('link.revoke');
    });

    Route::middleware('agent.auth:links')->prefix('links')->group(function () {
        Route::post('/', [LinkCreateController::class, 'store'])->name('links.store');
        Route::get('{id}', [LinkCreateController::class, 'show'])->whereNumber('id')->name('links.show');
    });

    Route::middleware('agent.auth:cashback')->prefix('cashback')->group(function () {
        Route::get('wallet', [CashbackController::class, 'wallet'])->name('cashback.wallet');
        Route::get('orders', [CashbackController::class, 'orders'])->name('cashback.orders');
        Route::get('orders/{orderId}', [CashbackController::class, 'order'])->name('cashback.order');
        Route::get('bank', [CashbackController::class, 'bank'])->name('cashback.bank');
    });

    Route::middleware('agent.auth:credit_card')->prefix('credit-card')->group(function () {
        Route::get('overview', [CreditCardController::class, 'overview'])->name('credit_card.overview');
        Route::get('categories', [CreditCardController::class, 'categories'])->name('credit_card.categories');
        Route::post('recommend', [CreditCardController::class, 'recommend'])->name('credit_card.recommend');
    });
});
