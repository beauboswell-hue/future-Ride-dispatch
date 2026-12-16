<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        // A2A partners: keyed by partner (set by VerifyA2AApiKey), not IP: every request reaches
        // the app from the httpd container's address, so an IP key would be one global bucket.
        RateLimiter::for('a2a', function (Request $request) {
            return Limit::perMinute(30)->by('a2a:' . ($request->attributes->get('a2a_partner') ?: $request->ip()));
        });

        // MCP clients: per key owner, for the same reason.
        RateLimiter::for('mcp', function (Request $request) {
            $scope = $request->attributes->get('mcp_internal') ? 'team' : 'partner';

            return Limit::perMinute(60)->by("mcp:{$scope}:" . ($request->attributes->get('mcp_caller') ?: $request->ip()));
        });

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

                // A2A (Agent2Agent) v1.0: public agent card + partner JSON-RPC endpoint (X-A2A-API-Key).
                // Served on console.futurelimo.website via the host Caddyfile (see docker/httpd/a2a-snippets.md).
                Route::get(
                    '.well-known/agent-card.json',
                    [\App\Http\Controllers\A2AController::class, 'agentCard']
                );
                Route::post(
                    'api/a2a',
                    [\App\Http\Controllers\A2AController::class, 'rpc']
                )->middleware([\App\Http\Middleware\VerifyA2AApiKey::class, 'throttle:a2a']);

                // MCP (Model Context Protocol) server for Grok and other AI clients. No SSE, so GET and
                // DELETE answer 405 as the Streamable HTTP spec asks.
                Route::post(
                    'mcp',
                    [\App\Http\Controllers\McpController::class, 'rpc']
                )->middleware([\App\Http\Middleware\VerifyMcpKey::class, 'throttle:mcp']);
                Route::match(['GET', 'DELETE'], 'mcp', fn () => response('', 405, ['Allow' => 'POST']));

                // A2A quotes from dispatch (console session); a Dispatch Grid action will call these.
                Route::prefix('int/v1/a2a/orders/{id}')
                    ->middleware(['api', 'fleetbase.protected', 'throttle:30,1'])
                    ->controller(\App\Http\Controllers\A2AQuoteController::class)
                    ->group(function () {
                        Route::get('/', 'show');
                        Route::post('quote', 'quote');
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
