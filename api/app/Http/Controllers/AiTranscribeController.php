<?php

namespace App\Http\Controllers;

use Fleetbase\Models\Permission;
use Fleetbase\Support\Auth;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/v1/ai/transcribe  (multipart, field `audio`)
 *
 * Speech-to-text fallback for the Ask AI drawer in browsers without a working
 * Web Speech API (open-source Chromium, Brave, Firefox). The clip goes to the
 * self-hosted whisper.cpp container on the compose network. Nothing leaves
 * this server, and no external speech API is involved.
 *
 * whisper-server runs with `--convert`, so its bundled ffmpeg turns every
 * upload (webm/ogg/mp4/wav) into 16 kHz mono WAV before inference.
 *
 * Auth: `fleetbase.protected` (console Sanctum token + session company), and
 * the same order-permission rule as the Ask AI chat endpoint.
 */
class AiTranscribeController extends Controller
{
    /** Containers finfo reports for MediaRecorder output, plus plain WAV/MP3. */
    private const ALLOWED_MIME = [
        'audio/webm', 'video/webm', 'video/x-matroska', 'audio/x-matroska',
        'audio/ogg', 'application/ogg', 'video/ogg',
        'audio/mp4', 'video/mp4', 'audio/x-m4a', 'audio/aac',
        'audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave',
        'audio/mpeg',
    ];

    public function transcribe(Request $request): JsonResponse
    {
        $user = Auth::getUserFromSession($request);
        if (!$user || !session('company')) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $required = Permission::findByNames(['fleet-ops list order', 'fleet-ops * order', 'fleet-ops *']);
        if ($user->isNotAdmin() && $required->isNotEmpty() && $user->doesntHavePermissions($required)) {
            return response()->json(['error' => 'You do not have permission to use the assistant.'], 403);
        }

        // 10 MB is far more than a 30 s Opus clip (~150 KB) needs.
        $request->validate(['audio' => ['required', 'file', 'max:10240']]);

        $file = $request->file('audio');
        $path = $file->getRealPath();

        try {
            $mime = (string) $file->getMimeType();
            if (!in_array($mime, self::ALLOWED_MIME, true)) {
                return response()->json(['error' => 'Unsupported audio format.'], 422);
            }

            $ext = $file->guessExtension() ?: 'webm';

            // Read the clip into memory and delete the temp upload before calling out.
            $bytes = file_get_contents($path);
        } finally {
            if ($path && is_file($path)) {
                @unlink($path);
            }
        }

        if ($bytes === false || strlen($bytes) === 0) {
            return response()->json(['error' => 'The recording was empty.'], 422);
        }

        @set_time_limit(75);

        try {
            $response = Http::timeout(60)
                ->connectTimeout(3)
                ->attach('file', $bytes, 'clip.' . $ext)
                ->post(rtrim(env('WHISPER_URL') ?: 'http://whisper:8080', '/') . '/inference', [
                    'response_format' => 'json',
                    'temperature'     => '0.0',
                    'language'        => 'en',
                ]);
        } catch (ConnectionException $e) {
            Log::warning('[ai-transcribe] whisper unreachable', ['exception' => $e->getMessage()]);

            return response()->json(['error' => 'Voice transcription is unavailable right now.'], 503);
        } finally {
            unset($bytes);
        }

        if (!$response->successful()) {
            Log::warning('[ai-transcribe] whisper error', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);

            return response()->json(['error' => 'Could not transcribe that recording.'], 502);
        }

        return response()->json(['text' => self::clean((string) $response->json('text', ''))]);
    }

    /** Drop whisper's non-speech markers ([BLANK_AUDIO], (music), …) and tidy whitespace. */
    public static function clean(string $text): string
    {
        $text = preg_replace('/\[[^\]]*\]|\((?:[^)]*)\)/u', ' ', $text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
