<?php

namespace App\Http\Middleware;

use App\Services\A2A\A2ABookingService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Authenticates A2A partner agents by the X-A2A-API-Key header against A2A_API_KEYS
 * ("partner:key,…"). Sets request attribute `a2a_partner` (used by the `a2a` rate limiter and
 * the controller) and puts the A2A company in session('company') for this request only:
 * Fleetbase model hooks (places, internal ids, orders) read it. The previous value is restored
 * afterwards because Octane workers are reused across requests.
 */
class VerifyA2AApiKey
{
    public function handle(Request $request, Closure $next)
    {
        $given   = (string) $request->header('X-A2A-API-Key', '');
        $partner = null;

        if ($given !== '') {
            foreach (A2ABookingService::partnerKeys() as $name => $key) {
                // Check every key (no early exit) so timing does not reveal which partner matched.
                if (hash_equals($key, $given) && $partner === null) {
                    $partner = $name;
                }
            }
        }

        if ($partner === null) {
            Log::notice('[a2a] rejected request: ' . ($given === '' ? 'missing' : 'invalid') . ' API key', ['ip' => $request->ip()]);

            return response()->json([
                'jsonrpc' => '2.0',
                'id'      => $this->rpcId($request),
                'error'   => ['code' => -32000, 'message' => 'Unauthorized: missing or invalid X-A2A-API-Key header.'],
            ], 401, ['WWW-Authenticate' => 'ApiKey header="X-A2A-API-Key"']);
        }

        $request->attributes->set('a2a_partner', $partner);

        return $this->withCompanySession($request, $next);
    }

    /** Run the request with the A2A company in session('company'), then restore the previous value. */
    protected function withCompanySession(Request $request, Closure $next)
    {
        $session     = app('session.store');
        $hadCompany  = $session->has('company');
        $prevCompany = $session->get('company');
        $session->put('company', A2ABookingService::companyUuid());

        try {
            return $next($request);
        } finally {
            $hadCompany ? $session->put('company', $prevCompany) : $session->forget('company');
        }
    }

    protected function rpcId(Request $request)
    {
        $body = json_decode($request->getContent(), true);

        return is_array($body) && isset($body['id']) && (is_string($body['id']) || is_int($body['id'])) ? $body['id'] : null;
    }
}
