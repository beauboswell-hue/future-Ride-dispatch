<?php

namespace App\Services\AiDispatch;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Runs the tool-calling loop against Anthropic (Claude) or Google Gemini.
 *
 * API keys are read from the server environment only and never leave the API.
 */
class DispatchAssistant
{
    /** Max model round-trips per user message. */
    protected const MAX_STEPS = 6;

    protected string $provider;
    protected string $apiKey;
    protected string $model;
    protected float $deadline;

    public function __construct(protected DispatchTools $tools, float $timeBudgetSeconds = 80.0)
    {
        [$this->provider, $this->apiKey, $this->model] = static::resolveProvider();
        $this->deadline                                  = microtime(true) + $timeBudgetSeconds;
    }

    /**
     * Pick the configured provider. AI_DISPATCH_PROVIDER forces one; otherwise
     * Anthropic is preferred when both keys are present.
     *
     * @return array{0:string,1:string,2:string}|null
     */
    public static function resolveProvider(): ?array
    {
        $forced    = strtolower((string) env('AI_DISPATCH_PROVIDER', ''));
        $anthropic = (string) env('ANTHROPIC_API_KEY', '');
        $gemini    = (string) env('GEMINI_API_KEY', '');

        if (($forced === '' || $forced === 'anthropic') && $anthropic !== '') {
            return ['anthropic', $anthropic, (string) env('AI_DISPATCH_MODEL', 'claude-opus-5-5')];
        }
        if (($forced === '' || $forced === 'gemini') && $gemini !== '') {
            return ['gemini', $gemini, (string) env('AI_DISPATCH_MODEL', 'gemini-2.5-flash')];
        }

        return null;
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * @param array<int, array{role:string, content:string}> $history prior plain-text turns
     */
    public function chat(string $message, array $history, string $systemPrompt): string
    {
        return $this->provider === 'gemini'
            ? $this->runGemini($message, $history, $systemPrompt)
            : $this->runAnthropic($message, $history, $systemPrompt);
    }

    // -------------------------------------------------------------- Anthropic

    protected function runAnthropic(string $message, array $history, string $system): string
    {
        $tools = array_map(fn ($t) => [
            'name'         => $t['name'],
            'description'  => $t['description'],
            'input_schema' => $t['parameters'],
        ], $this->tools->definitions());

        $messages = [];
        foreach ($history as $turn) {
            $messages[] = ['role' => $turn['role'] === 'assistant' ? 'assistant' : 'user', 'content' => $turn['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $message];

        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $response = $this->post('https://api.anthropic.com/v1/messages', [
                'x-api-key'         => $this->apiKey,
                'anthropic-version' => '2026-10-21',
                // Server-side refusal fallback: re-runs a declined request on a fallback model.
                'anthropic-beta'    => 'server-side-fallback-2026-07-01',
            ], [
                'model'         => $this->model,
                'max_tokens'    => 16000,
                'system'        => $system,
                'tools'         => $tools,
                'messages'      => $messages,
                // Chat-style dispatch lookups: low effort keeps replies fast and cheap.
                'output_config' => ['effort' => (string) env('AI_DISPATCH_EFFORT', 'low')],
                'fallbacks'     => 'default',
            ]);

            $content    = $response['content'] ?? [];
            $stopReason = $response['stop_reason'] ?? null;

            if ($stopReason === 'refusal') {
                return 'Sorry — I can\'t help with that request.';
            }

            if ($stopReason !== 'tool_use') {
                return $this->joinText($content, 'text', 'text');
            }

            // Replay the assistant turn unchanged (keeps thinking blocks valid), then answer every tool call in one user turn.
            $messages[] = ['role' => 'assistant', 'content' => array_map(fn ($block) => $this->keepObject($block, 'input'), $content)];
            $results    = [];
            foreach ($content as $block) {
                if (($block['type'] ?? null) !== 'tool_use') {
                    continue;
                }
                $output    = $this->tools->execute($block['name'], (array) ($block['input'] ?? []));
                $results[] = [
                    'type'        => 'tool_result',
                    'tool_use_id' => $block['id'],
                    'content'     => json_encode($output, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'is_error'    => isset($output['error']),
                ];
            }
            $messages[] = ['role' => 'user', 'content' => $results];

            if ($this->outOfTime()) {
                break;
            }
        }

        return $this->joinText($content ?? [], 'text', 'text')
            ?: 'I ran out of time gathering that information. Try a narrower question (e.g. a specific date or confirmation number).';
    }

    // ----------------------------------------------------------------- Gemini

    protected function runGemini(string $message, array $history, string $system): string
    {
        $declarations = array_map(fn ($t) => [
            'name'        => $t['name'],
            'description' => $t['description'],
            'parameters'  => $t['parameters'],
        ], $this->tools->definitions());

        $contents = [];
        foreach ($history as $turn) {
            $contents[] = ['role' => $turn['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $turn['content']]]];
        }
        $contents[] = ['role' => 'user', 'parts' => [['text' => $message]]];

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($this->model) . ':generateContent';

        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $response = $this->post($url, ['x-goog-api-key' => $this->apiKey], [
                'systemInstruction' => ['parts' => [['text' => $system]]],
                'contents'          => $contents,
                'tools'             => [['functionDeclarations' => $declarations]],
            ]);

            $parts = data_get($response, 'candidates.0.content.parts', []);
            $calls = array_values(array_filter($parts, fn ($p) => isset($p['functionCall'])));

            if (!$calls) {
                return $this->joinText($parts, null, 'text');
            }

            // Replay the model turn unchanged (preserves thought signatures).
            $contents[] = ['role' => 'model', 'parts' => array_map(
                fn ($part) => isset($part['functionCall']) ? ['functionCall' => $this->keepObject($part['functionCall'], 'args')] + $part : $part,
                $parts
            )];
            $responses  = [];
            foreach ($calls as $part) {
                $call        = $part['functionCall'];
                $output      = $this->tools->execute($call['name'], (array) ($call['args'] ?? []));
                $responses[] = ['functionResponse' => ['name' => $call['name'], 'response' => $output]];
            }
            $contents[] = ['role' => 'user', 'parts' => $responses];

            if ($this->outOfTime()) {
                break;
            }
        }

        return 'I ran out of time gathering that information. Try a narrower question (e.g. a specific date or confirmation number).';
    }

    // ---------------------------------------------------------------- helpers

    protected function post(string $url, array $headers, array $body): array
    {
        $remaining = max(5, (int) floor($this->deadline - microtime(true)));

        try {
            return Http::withHeaders($headers)
                ->acceptJson()
                ->timeout(min(60, $remaining))
                ->connectTimeout(10)
                ->post($url, $body)
                ->throw()
                ->json() ?? [];
        } catch (RequestException $e) {
            // Log status + provider error type only; never the request (contains the key header).
            Log::warning('[ai-dispatch] provider error', [
                'provider' => $this->provider,
                'status'   => $e->response?->status(),
                'error'    => data_get($e->response?->json(), 'error.type') ?? data_get($e->response?->json(), 'error.status'),
                'message'  => data_get($e->response?->json(), 'error.message'),
            ]);
            throw new AssistantException('The AI provider returned an error (' . ($e->response?->status() ?? 'n/a') . ').', 502, $e);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new AssistantException('Could not reach the AI provider.', 504, $e);
        }
    }

    /**
     * A tool call without arguments arrives as {} but PHP decodes it to [], which would be sent
     * back as a JSON array and rejected with a 400. Turn the empty value back into an object.
     */
    protected function keepObject(array $block, string $key): array
    {
        if (array_key_exists($key, $block) && $block[$key] === []) {
            $block[$key] = new \stdClass();
        }

        return $block;
    }

    protected function outOfTime(): bool
    {
        return microtime(true) > $this->deadline - 8;
    }

    protected function joinText(array $blocks, ?string $type, string $field): string
    {
        $text = [];
        foreach ($blocks as $block) {
            if ($type !== null && ($block['type'] ?? null) !== $type) {
                continue;
            }
            if (isset($block['thought']) && $block['thought']) {
                continue; // Gemini thought summaries
            }
            if (isset($block[$field]) && is_string($block[$field])) {
                $text[] = $block[$field];
            }
        }

        return trim(implode("\n\n", $text));
    }
}
