<?php
namespace Radiance\Flow;

/**
 * Radiance Flow's Connect JSON, from PHP with no Composer (radiance-flow docs/PROTOCOL.md §1):
 *   POST <url>/radiance.flow.v1.<Service>/<Method>, Authorization: Bearer <app token>, proto3 JSON (lowerCamelCase,
 *   bytes as base64, int64 as strings). The call itself is the Radiance SDK's (core/lib/radiance-sdk, Radiance\Sdk\Flow);
 *   this class keeps this app's shapes: raw payloads (encoded here), string maps, the array answers.
 * Errors are FlowException with the Connect code. 5 s timeouts.
 */
final class Client
{
    public const TIMEOUT = 5;

    /** @var callable(string, string, list<string>, int): array{0: int, 1: string|false}|null url, body, header lines, timeout => status (0: none), answer */
    private $transport;

    /** @param callable|null $transport a stand-in for the tests: (url, body, header lines, timeout) => [status, body]; none = the SDK's transport */
    public function __construct(private readonly string $url, private readonly string $token, ?callable $transport = null)
    {
        $this->transport = $transport;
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
     * One unary call, through the Radiance SDK's Connect client (core/lib/radiance-sdk): the same POST, Bearer token and
     * proto3 JSON. Errors keep this app's codes: Flow's own code, "transport" when nothing answered, "http_<status>"
     * when the answer had no Connect code.
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function call(string $service, string $method, array $body): array
    {
        try {
            $sdk = new \Radiance\Sdk\Flow\Client($this->url, $this->token, self::TIMEOUT, new \Radiance\SdkTransport('flow', $this->transport));

            return $sdk->call($service . '/' . $method, $body);
        } catch (\InvalidArgumentException) {
            // no usable Flow address or token in run/flow.json: nothing could be sent
            throw new FlowException('transport', 'Flow is not set up', 0);
        } catch (\Radiance\Sdk\Flow\FlowException $e) {
            if ($e->status === 0) {
                throw new FlowException('transport', 'Flow did not answer', 0);
            }
            $prefix = 'flow ' . $e->flowCode . ': ';
            $message = str_starts_with($e->getMessage(), $prefix) ? substr($e->getMessage(), strlen($prefix)) : $e->getMessage();

            throw new FlowException($e->fromFlow ? $e->flowCode : 'http_' . $e->status, $e->fromFlow ? $message : '', $e->status);
        }
    }

    /**
     * One POST with the older stand-in shape (tests, tools): [status, answer], [0, false] when nothing answered or a
     * staging copy refused it
     * @return array{0: int, 1: string|false}
     */
    public static function send(string $url, string $body, array $headers, int $timeout): array
    {
        return \Radiance\SdkTransport::post('flow', $url, $body, $headers, $timeout);
    }
}
