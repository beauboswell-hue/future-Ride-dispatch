<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->routes(
            function () {
                Route::get(
                    '/health',
                    function (Request $request) {
                        return response()->json(
                            [
                                'status' => 'ok',
                                'time' => microtime(true) - $request->attributes->get('request_start_time')
                            ]
                        );
                    }
                );

                Route::get(
                    'int/v1/installer/initialize',
                    function () {
                        return response()->json([
                            'shouldInstall' => false,
                            'shouldOnboard' => false,
                            'defaultTheme' => null
                        ]);
                    }
                );

                Route::get(
                    'int/v1/onboard/should-onboard',
                    function () {
                        return response()->json([
                            'should_onboard' => false
                        ]);
                    }
                );

                Route::post(
                    'int/v1/onboard/create-account',
                    function () {
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Registration is disabled on this instance.'
                        ], 403);
                    }
                );

                Route::post(
                    'api/v1/webhooks/twilio/sms',
                    [\App\Http\Controllers\WebhookController::class, 'handleTwilioSms']
                );

                Route::post(
                    'api/v1/webhooks/booking',
                    [\App\Http\Controllers\WebhookController::class, 'handleWebBooking']
                );

                // AI dispatch assistant: authenticated console session, company-scoped, rate-limited.
                Route::post(
                    'int/v1/ai-dispatch/chat',
                    [\App\Http\Controllers\AiDispatchController::class, 'chat']
                )->middleware(['fleetbase.protected', 'throttle:30,1']);

                // AI dispatch assistant: approve / cancel a prepared ("pending") write action.
                Route::post(
                    'int/v1/ai/dispatch-assistant/confirm',
                    [\App\Http\Controllers\AiDispatchController::class, 'confirm']
                )->middleware(['fleetbase.protected', 'throttle:20,1']);

                // Ask AI voice fallback: self-hosted whisper.cpp speech-to-text (multipart `audio`).
                Route::post(
                    'api/v1/ai/transcribe',
                    [\App\Http\Controllers\AiTranscribeController::class, 'transcribe']
                )->middleware(['fleetbase.protected', 'throttle:20,1']);

                // Dispatch Grid right-click menu, Phase 2 (Email, App Dispatch, Settle Payment, Fax).
                Route::prefix('int/v1/dispatch-grid')
                    ->middleware(['api', 'fleetbase.protected'])
                    ->controller(\App\Http\Controllers\DispatchGridActionsController::class)
                    ->group(function () {
                        Route::get('capabilities', 'capabilities');
                        Route::post('orders/{id}/email', 'email');
                        Route::post('orders/{id}/app-dispatch', 'appDispatch');
                        Route::post('orders/{id}/settle-payment', 'settlePayment');
                        Route::post('orders/{id}/fax', 'fax');
                    });

                // Ride Series (repeat a ride; meta.series_id). Bulk create/cancel send one summary SMS.
                Route::prefix('int/v1/orders/{id}')
                    ->middleware(['api', 'fleetbase.protected', 'throttle:30,1'])
                    ->controller(\App\Http\Controllers\RideSeriesController::class)
                    ->group(function () {
                        Route::get('series', 'show');
                        Route::post('make-series', 'makeSeries');
                        Route::post('cancel-series', 'cancelSeries');
                        Route::post('skip', 'skip');
                    });
            }
        );
    }
}
