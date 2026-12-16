<?php

namespace App\Http\Controllers;

use App\Models\A2ATask;
use App\Services\A2A\A2ABookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A2A (Agent2Agent) v1.0 endpoint for partner agents: JSON-RPC 2.0 over POST /api/a2a.
 *
 *   SendMessage  (v0.3: message/send)  trip-quote request → Task (submitted / input-required / rejected)
 *   GetTask      (v0.3: tasks/get)     current state; COMPLETED with a `trip_quote` artifact once quoted
 *   CancelTask   (v0.3: tasks/cancel)  cancel a non-terminal task; flags the order and texts dispatch
 *
 * v1.0 method names get v1.0 JSON (TASK_STATE_*, ROLE_AGENT, parts without "kind", SendMessage
 * result wrapped as {"task": …}); v0.3 names get the v0.3 shapes, so older SDKs keep working.
 *
 * Business rules are NOT here: service area, minimums and automated pricing are the
 * A2ABookingPolicy hooks (App\Services\A2A), so they can change without touching this contract.
 */
class A2AController extends Controller
{
    /** JSON-RPC method → [operation, legacy v0.3 rendering]. */
    protected const METHODS = [
        'SendMessage'  => ['send', false],
        'message/send' => ['send', true],
        'GetTask'      => ['get', false],
        'tasks/get'    => ['get', true],
        'CancelTask'   => ['cancel', false],
        'tasks/cancel' => ['cancel', true],
    ];

    /** Known A2A methods this agent does not offer (no streaming, no push notifications). */
    protected const UNSUPPORTED = [
        'SendStreamingMessage', 'message/stream', 'SubscribeToTask', 'tasks/resubscribe', 'ListTasks', 'tasks/list',
        'GetExtendedAgentCard', 'agent/getAuthenticatedExtendedCard',
    ];

    protected const PUSH_METHODS = '/^(Create|Get|List|Delete)TaskPushNotificationConfigs?$|^tasks\/pushNotificationConfig\//';

    protected const SUPPORTED_VERSIONS = ['0.3', '1.0'];

    protected const MAX_BODY_BYTES = 65536;

    public function __construct(protected A2ABookingService $service)
    {
    }

    // ================================================================ agent card

    /** GET /.well-known/agent-card.json (public, CORS-open). */
    public function agentCard(): JsonResponse
    {
        $base = A2ABookingService::publicUrl();

        $card = [
            'name'                => 'Future Limo',
            'description'         => 'Chauffeured car service in the New York / New Jersey area (airport transfers, point-to-point and hourly service). '
                . 'Partner agents can request a trip quote and availability; every request is reviewed by Future Limo dispatch and the quote is returned asynchronously.',
            'supportedInterfaces' => [[
                'url'             => "{$base}/api/a2a",
                'protocolBinding' => 'JSONRPC',
                'protocolVersion' => '1.0',
            ]],
            'provider'            => ['organization' => 'Future Limo', 'url' => 'https://future.limo'],
            'version'             => '1.0.0',
            'capabilities'        => ['streaming' => false, 'pushNotifications' => false, 'extendedAgentCard' => false],
            'securitySchemes'     => [
                'futureLimoApiKey' => ['apiKeySecurityScheme' => [
                    'location'    => 'header',
                    'name'        => 'X-A2A-API-Key',
                    'description' => 'Partner API key issued by Future Limo.',
                ]],
            ],
            'securityRequirements' => [['schemes' => ['futureLimoApiKey' => ['list' => []]]]],
            'defaultInputModes'    => ['application/json', 'text/plain'],
            'defaultOutputModes'   => ['application/json', 'text/plain'],
            'skills'               => [[
                'id'          => 'request_trip_quote',
                'name'        => 'Request Chauffeur Trip Quote & Availability',
                'description' => 'Request a chauffeured trip quote and availability check. Send a DataPart (preferred) or a TextPart with: '
                    . 'pickup_location; dropoff_location OR hourly_duration_hours (hourly service); pickup_datetime (ISO-8601 with offset, e.g. 2026-12-20T15:30:00-05:00; without an offset it is read as local time at the pickup); '
                    . 'passenger_count; luggage_count; vehicle_preference (e.g. Sedan, SUV, Sprinter); contact_phone and/or contact_email; '
                    . 'optional passenger_name, flight_number, notes. The task is returned as SUBMITTED (or INPUT_REQUIRED listing missing fields). '
                    . 'Quotes are reviewed by Future Limo dispatch and returned asynchronously: poll GetTask until the task is COMPLETED, '
                    . 'when a `trip_quote` artifact carries amount_cents and currency. A quote is not a confirmed booking; dispatch confirms with the passenger.',
                'tags'        => ['chauffeur', 'limousine', 'car service', 'airport transfer', 'hourly', 'quote', 'availability', 'new york', 'new jersey'],
                'examples'    => [
                    'Quote an SUV from JFK Terminal 4 to 30 Rockefeller Plaza on 2026-12-20T15:30:00-05:00 for 3 passengers with 4 bags. Contact +12125550100.',
                    '{"pickup_location":"Newark Liberty International Airport (EWR)","dropoff_location":"The Plaza Hotel, New York, NY","pickup_datetime":"2026-12-20T15:30:00-05:00","passenger_count":2,"luggage_count":2,"vehicle_preference":"Sedan","contact_phone":"+12125550100","contact_email":"traveler@example.com"}',
                    '{"pickup_location":"Midtown Manhattan","hourly_duration_hours":4,"pickup_datetime":"2026-12-31T19:00:00-05:00","passenger_count":6,"vehicle_preference":"Sprinter","contact_email":"events@example.com"}',
                ],
                'inputModes'  => ['application/json', 'text/plain'],
                'outputModes' => ['application/json', 'text/plain'],
            ]],
        ];

        return response()->json($card, 200, [
            'Access-Control-Allow-Origin'  => '*',
            'Access-Control-Allow-Methods' => 'GET, OPTIONS',
            'Cache-Control'                => 'public, max-age=300',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // ================================================================ JSON-RPC

    /** POST /api/a2a (X-A2A-API-Key; see VerifyA2AApiKey). */
    public function rpc(Request $request): JsonResponse
    {
        $partner = (string) $request->attributes->get('a2a_partner');
        $raw     = $request->getContent();

        if (strlen($raw) > self::MAX_BODY_BYTES) {
            return $this->error(null, -32600, 'Invalid Request: body larger than 64 KB.');
        }
        $body = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->error(null, -32700, 'Parse error: body is not valid JSON.');
        }
        if (!is_array($body) || array_is_list($body)) {
            return $this->error(null, -32600, 'Invalid Request: send one JSON-RPC 2.0 request object (batches are not supported).');
        }

        $id = $body['id'] ?? null;
        if (!is_null($id) && !is_string($id) && !is_int($id)) {
            return $this->error(null, -32600, 'Invalid Request: id must be a string or integer.');
        }
        if (($body['jsonrpc'] ?? null) !== '2.0' || !is_string($body['method'] ?? null)) {
            return $this->error($id, -32600, 'Invalid Request: jsonrpc must be "2.0" and method a string.');
        }

        $version = trim((string) ($request->header('A2A-Version') ?? $request->query('A2A-Version', '')));
        if ($version !== '' && !in_array(implode('.', array_slice(explode('.', $version), 0, 2)), self::SUPPORTED_VERSIONS, true)) {
            return $this->error($id, -32009, "A2A version {$version} is not supported.", ['supportedVersions' => self::SUPPORTED_VERSIONS]);
        }

        $method = $body['method'];
        $params = $body['params'] ?? [];
        if (!is_array($params)) {
            return $this->error($id, -32602, 'Invalid params: params must be an object.');
        }

        if (!isset(self::METHODS[$method])) {
            if (preg_match(self::PUSH_METHODS, $method)) {
                return $this->error($id, -32003, 'Push notifications are not supported; poll GetTask instead.');
            }
            if (in_array($method, self::UNSUPPORTED, true)) {
                return $this->error($id, -32004, "{$method} is not supported by this agent.");
            }

            return $this->error($id, -32601, "Method not found: {$method}.");
        }

        [$op, $legacy] = self::METHODS[$method];

        try {
            return match ($op) {
                'send'   => $this->sendMessage($id, $partner, $params, $legacy),
                'get'    => $this->getTask($id, $partner, $params, $legacy),
                'cancel' => $this->cancelTask($id, $partner, $params, $legacy),
            };
        } catch (\Throwable $e) {
            Log::error('[a2a] internal error', ['partner' => $partner, 'method' => $method, 'error' => $e->getMessage(), 'exception' => $e]);

            return $this->error($id, -32603, 'Internal error.');
        }
    }

    protected function sendMessage($id, string $partner, array $params, bool $legacy): JsonResponse
    {
        $message = $params['message'] ?? null;
        if (!is_array($message) || empty($message['parts']) || !is_array($message['parts']) || !array_is_list($message['parts'])) {
            return $this->error($id, -32602, 'Invalid params: message with a non-empty parts array is required.');
        }
        if (!is_string($message['messageId'] ?? null) || trim($message['messageId']) === '' || strlen($message['messageId']) > 200) {
            return $this->error($id, -32602, 'Invalid params: message.messageId is required.');
        }
        if (isset($message['role']) && !in_array($message['role'], ['ROLE_USER', 'user'], true)) {
            return $this->error($id, -32602, 'Invalid params: message.role must be ROLE_USER.');
        }
        if (isset($message['contextId']) && !Str::isUuid((string) $message['contextId'])) {
            return $this->error($id, -32602, 'Invalid params: contextId must be a UUID issued by this agent (or omitted).');
        }

        // A retried message (same messageId) returns the task it already created: no duplicate orders.
        if ($existing = $this->service->findByMessageId($partner, $message['messageId'])) {
            return $this->sendResult($id, $this->service->refresh($existing), $legacy);
        }

        $task = null;
        if (!empty($message['taskId'])) {
            $task = $this->findTask($partner, $message['taskId']);
            if (!$task) {
                return $this->error($id, -32001, 'Task not found.');
            }
            if ($task->isTerminal()) {
                return $this->error($id, -32004, "Task is {$task->status}; start a new request without taskId.");
            }
            if ($task->status !== A2ATask::INPUT_REQUIRED) {
                return $this->error($id, -32602, 'This task is already with dispatch; use GetTask to follow it, or CancelTask and send a new request.');
            }
            if (isset($message['contextId']) && $message['contextId'] !== $task->context_id) {
                return $this->error($id, -32602, 'Invalid params: contextId does not match the task.');
            }
        }

        return $this->sendResult($id, $this->service->submit($partner, $message, $task), $legacy);
    }

    protected function getTask($id, string $partner, array $params, bool $legacy): JsonResponse
    {
        $task = $this->findTask($partner, $params['id'] ?? null);
        if (!$task) {
            return $this->error($id, -32001, 'Task not found.');
        }

        return $this->result($id, $this->service->toA2A($this->service->refresh($task), $legacy));
    }

    protected function cancelTask($id, string $partner, array $params, bool $legacy): JsonResponse
    {
        $task = $this->findTask($partner, $params['id'] ?? null);
        if (!$task) {
            return $this->error($id, -32001, 'Task not found.');
        }
        $task = $this->service->refresh($task); // a task quoted or declined meanwhile is terminal
        if ($task->isTerminal()) {
            return $this->error($id, -32002, "Task cannot be canceled: it is already {$task->status}.");
        }

        return $this->result($id, $this->service->toA2A($this->service->cancel($task), $legacy));
    }

    // ================================================================ helpers

    /** Partners only ever see their own tasks; anything else is "not found". */
    protected function findTask(string $partner, $taskId): ?A2ATask
    {
        if (!is_string($taskId) || !Str::isUuid($taskId)) {
            return null;
        }

        return A2ATask::where('id', $taskId)->where('caller_name', $partner)->first();
    }

    protected function sendResult($id, A2ATask $task, bool $legacy): JsonResponse
    {
        $json = $this->service->toA2A($task, $legacy);

        return $this->result($id, $legacy ? $json : ['task' => $json]);
    }

    protected function result($id, array $result): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    protected function error($id, int $code, string $message, ?array $data = null): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }

        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => $error], 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
