<?php
namespace Andmarruda\Lpb\Http\Controllers;

use Andmarruda\Lpb\Live\LiveSessions;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Live build sessions (ADR 16): the editor starts and ends them; viewers
 * follow one through a signed URL, as Server-Sent Events or by polling.
 */
class LiveController extends Controller
{
    private const HEARTBEAT_SECONDS = 10;

    public function __construct(private LiveSessions $live)
    {
    }

    public function start(Request $request, string $page): JsonResponse
    {
        $this->authorizeEdit();
        $session = $this->live->start($page, $this->actor($request));
        if ($session === null) {
            return $this->notFound('Page not found.');
        }
        return new JsonResponse(['id' => (string) $session['id']] + $this->live->url((string) $session['id']), 201);
    }

    public function end(string $page): JsonResponse
    {
        $this->authorizeEdit();
        return $this->live->end($page) ? new JsonResponse(null, 204) : $this->notFound('No live session.');
    }

    /**
     * Narration without a save, e.g. what the AI is about to do.
     */
    public function say(Request $request, string $page): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate(['text' => ['required', 'string', 'max:280']]);
        return $this->live->say($page, $data['text']) ? new JsonResponse(null, 204) : $this->notFound('No live session.');
    }

    /**
     * The session for viewers: an event stream when asked for one, else JSON
     * with the operations after ?after= (the starting tree when it is 0).
     */
    public function show(Request $request, Encrypter $encrypter, string $token): Response
    {
        if (!$request->hasValidSignatureWhileIgnoring(['after'])) {
            return new JsonResponse(['message' => 'Invalid signature.'], 403);
        }
        try {
            $id = $encrypter->decryptString($token);
        } catch (DecryptException) {
            return $this->notFound('Invalid live token.');
        }

        $after = max(0, (int) ($request->header('Last-Event-ID') ?? $request->query('after', 0)));
        $first = $this->live->read($id, $after);
        if ($first === null) {
            return $this->notFound('Live session not found.');
        }

        if (!str_contains((string) $request->header('Accept'), 'text/event-stream')) {
            return (new JsonResponse($first))->header('Cache-Control', 'no-store, private');
        }

        return new StreamedResponse(fn () => $this->stream($id, $first), 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store, private',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * One bounded stream; the browser reconnects with Last-Event-ID.
     */
    private function stream(string $id, array $read): void
    {
        $send = function (string $text): void {
            echo $text;
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
        };

        $send("retry: 1000\nevent: ping\ndata: {}\n\n");
        if ($read['tree'] !== null) {
            $send(self::event('start', ['session_id' => $read['session_id'], 'page_id' => $read['page_id'], 'tree' => $read['tree']]));
        }

        $until = microtime(true) + (int) config('laravel-page-builder.live.stream_seconds', 25);
        $pause = max(50, (int) config('laravel-page-builder.live.poll_ms', 500)) * 1000;
        $beat = microtime(true);
        while (true) {
            foreach ($read['ops'] as $op) {
                $send(self::event('op', $op, $op['seq']));
            }
            if ($read['ops'] === [] && $read['next'] > 0) {
                // Left-out operations still advance the position
                $send("id: {$read['next']}\n\n");
            }
            if ($read['ended']) {
                $send(self::event('end', ['next' => $read['next']]));
                return;
            }
            if (microtime(true) >= $until || connection_aborted()) {
                return;
            }
            if (microtime(true) - $beat >= self::HEARTBEAT_SECONDS) {
                // An event, not a comment: clients tell a quiet stream from a stalled one
                $send("event: ping\ndata: {}\n\n");
                $beat = microtime(true);
            }
            usleep($pause);
            $read = $this->live->read($id, $read['next']) ?? ['ops' => [], 'next' => $read['next'], 'ended' => true];
        }
    }

    private static function event(string $name, array $data, ?int $id = null): string
    {
        $line = $id === null ? '' : "id: {$id}\n";
        return $line . "event: {$name}\ndata: " . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n\n";
    }
}
