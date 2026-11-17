<?php
namespace Radiance\Flow;

/**
 * Radiance Flow's Connect JSON, from PHP with no Composer (radiance-flow docs/PROTOCOL.md §1):
 *   POST <url>/radiance.flow.v1.<Service>/<Method>, Authorization: Bearer <app token>, proto3 JSON (lowerCamelCase,
 *   bytes as base64, int64 as strings). curl when the host has it, else file_get_contents with a stream context.
 * Errors are FlowException with the Connect code. 5 s timeouts.
 */
final class Client
{
    public const TIMEOUT = 5;

    /** @var callable(string, string, list<string>, int): array{0: int, 1: string|false} url, body, header lines, timeout => status (0: none), answer */
    private $transport;

    /** @param callable|null $transport a stand-in for the tests: (url, body, header lines, timeout) => [status, body] */
    public function __construct(private readonly string $url, private readonly string $token, ?callable $transport = null)
    {
        $this->transport = $transport ?? [self::class, 'send'];
    }

    /**
     * Events/PublishBatch
     * @param list<array<string, mixed>> $events topic, key, offset, type, audience, payload (raw bytes; this encodes them)
     * @return array<string, mixed> {"taken": n, "offsets": [...]}
     */
    public function publishBatch(array $events): array
    {
        $out = [];
        foreach ($events as $e) {
            $out[] = [
                'topic' => (string) $e['topic'],
                'key' => (string) $e['key'],
                'offset' => (string) $e['offset'],
                'type' => (string) $e['type'],
                'audience' => (string) ($e['audience'] ?? ''),
                'payload' => base64_encode((string) ($e['payload'] ?? '')),
            ];
        }

        return $this->call('Events', 'PublishBatch', ['events' => $out]);
    }

    /**
     * Jobs/Dispatch
     * @param array<string, mixed> $spec a JobSpec; a "payload" is raw bytes (this encodes it), "params" a string map
     * @return array<string, mixed> {"job": {...}, "deduplicated": bool}
     */
    public function dispatch(array $spec, ?string $requestId = null): array
    {
        if (isset($spec['payload'])) {
            $spec['payload'] = base64_encode((string) $spec['payload']);
        }
        if (isset($spec['params'])) {
            $spec['params'] = (object) array_map('strval', (array) $spec['params']);
        }
        $body = ['spec' => $spec];
        if ($requestId !== null && $requestId !== '') {
            $body['requestId'] = $requestId;
        }

        return $this->call('Jobs', 'Dispatch', $body);
    }

    /**
     * Work/Complete: the late answer of a job whose connection dropped
     * @param array<string, string> $outputs
     * @return array<string, mixed> {"accepted": bool, "reason": "fenced"?}
     */
    public function complete(string $jobId, string $lease, bool $ok, array $outputs = [], string $error = '', bool $noRetry = false): array
    {
        $body = ['jobId' => $jobId, 'lease' => $lease, 'ok' => $ok, 'outputs' => (object) array_map('strval', $outputs)];
        if ($error !== '') {
            $body['error'] = $error;
        }
        if ($noRetry) {
            $body['noRetry'] = true;
        }

        return $this->call('Work', 'Complete', $body);
    }

    /**
     * One unary call
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function call(string $service, string $method, array $body): array
    {
        $url = $this->url . '/radiance.flow.v1.' . $service . '/' . $method;
        $json = json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        [$status, $answer] = ($this->transport)($url, (string) $json, [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $this->token,
        ], self::TIMEOUT);
        if ($status === 0 || $answer === false) {
            throw new FlowException('transport', 'Flow did not answer', 0);
        }
        $data = json_decode($answer, true);
        if ($status >= 200 && $status < 300) {
            return is_array($data) ? $data : [];
        }
        throw new FlowException(is_array($data) && isset($data['code']) ? (string) $data['code'] : 'http_' . $status,
            is_array($data) ? (string) ($data['message'] ?? '') : '', $status);
    }

    /** @return array{0: int, 1: string|false} */
    public static function send(string $url, string $body, array $headers, int $timeout): array
    {
        if (\Radiance\Staging::refuse('flow ' . $url)) {
            return [0, false];
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $timeout,
                CURLOPT_TIMEOUT => $timeout,
            ]);
            $answer = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            return [$answer === false ? 0 : $status, $answer];
        }
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => $timeout, 'ignore_errors' => true]]);
        $answer = @file_get_contents($url, false, $ctx);
        $status = isset($http_response_header[0]) && preg_match('#\s(\d{3})(\s|$)#', $http_response_header[0], $m) ? (int) $m[1] : 0;

        return [$answer === false ? 0 : $status, $answer];
    }
}
