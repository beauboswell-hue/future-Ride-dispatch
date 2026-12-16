<?php

namespace App\Http\Middleware;

use App\Services\A2A\A2ABookingService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Authenticates MCP clients (POST /mcp). The key may arrive as `Authorization: Bearer <key>`,
 * `X-A2A-API-Key: <key>` or `?key=<key>` (for connector UIs without custom header fields; Caddy
 * moves that one into the header so it never reaches the httpd access log).
 *
 * Keys come from MCP_DISPATCH_KEYS (internal team) and A2A_API_KEYS (external partners). Sets
 * request attributes `mcp_caller` (key owner's name) and `mcp_internal` (bool).
 */
class VerifyMcpKey extends VerifyA2AApiKey
{
    public function handle(Request $request, Closure $next)
    {
        $given = array_filter([
            (string) $request->bearerToken(),
            (string) $request->header('X-A2A-API-Key', ''),
            is_string($request->query('key')) ? $request->query('key') : '',
        ], fn ($k) => $k !== '');

        $internal = $this->match(A2ABookingService::dispatchKeys(), $given);
        $partner  = $this->match(A2ABookingService::partnerKeys(), $given);
        $caller   = $internal ?? $partner;

        if ($caller === null) {
            Log::notice('[mcp] rejected request: ' . ($given ? 'invalid' : 'missing') . ' API key', ['ip' => $request->ip()]);

            return response()->json([
                'jsonrpc' => '2.0',
                'id'      => $this->rpcId($request),
                'error'   => ['code' => -32000, 'message' => 'Unauthorized: missing or invalid API key.'],
            ], 401, ['WWW-Authenticate' => 'Bearer realm="Future Limo MCP"']);
        }

        $request->attributes->set('mcp_caller', $caller);
        $request->attributes->set('mcp_internal', $internal !== null);

        return $this->withCompanySession($request, $next);
    }

    /** Owner of the first matching key. Every key is checked so timing does not reveal which matched. */
    protected function match(array $keys, array $given): ?string
    {
        $owner = null;
        foreach ($keys as $name => $key) {
            foreach ($given as $candidate) {
                if (hash_equals($key, $candidate) && $owner === null) {
                    $owner = (string) $name;
                }
            }
        }

        return $owner;
    }
}
