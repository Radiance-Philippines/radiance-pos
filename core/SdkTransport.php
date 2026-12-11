<?php
namespace Radiance;

use Radiance\Sdk\Http\CurlTransport;
use Radiance\Sdk\Http\Response;
use Radiance\Sdk\Http\Transport;
use Radiance\Sdk\Http\TransportException;

/**
 * How this app's calls to Radiance Flow and the live hub go out through the Radiance SDK (core/lib/radiance-sdk):
 * a staging copy refuses every one (fail closed, Staging::refuse), then the SDK's own transport (cURL when the host
 * has it, else PHP streams; TLS checked, no redirects followed, no header injection).
 *
 * The tests give the older stand-in instead: a callable (url, body, header lines, timeout) => [status (0: none),
 * answer|false], as core/Flow/Client and core/LiveHubPush have always taken.
 */
final class SdkTransport implements Transport
{
    /** @var callable|null */
    private $standIn;

    public function __construct(private readonly string $what, ?callable $standIn = null, private readonly ?Transport $real = null)
    {
        $this->standIn = $standIn;
    }

    public function send(string $method, string $url, array $headers = [], ?string $body = null, float $timeout = 10.0): Response
    {
        if ($this->standIn !== null) {
            $lines = [];
            foreach ($headers as $k => $v) {
                $lines[] = $k . ': ' . $v;
            }
            [$status, $answer] = ($this->standIn)($url, (string) $body, $lines, (int) ceil($timeout));
            if ($status === 0 || $answer === false) {
                throw new TransportException('no answer');
            }

            return new Response((int) $status, (string) $answer);
        }
        if (Staging::refuse($this->what . ' ' . $url)) {
            throw new TransportException('staging: outbound calls are off');
        }

        return ($this->real ?? CurlTransport::orStreams())->send($method, $url, $headers, $body, $timeout);
    }

    /**
     * The older shape, for the callers that post one body and want [status, answer]: [0, false] when nothing answered
     * (or staging refused)
     * @param list<string> $lines "Name: value"
     * @return array{0: int, 1: string|false}
     */
    public static function post(string $what, string $url, string $body, array $lines, int $timeout): array
    {
        $headers = [];
        foreach ($lines as $line) {
            [$k, $v] = array_map('trim', explode(':', $line, 2) + [1 => '']);
            $headers[$k] = $v;
        }
        try {
            $r = (new self($what))->send('POST', $url, $headers, $body, (float) $timeout);
        } catch (TransportException | \InvalidArgumentException) {
            return [0, false];
        }

        return [$r->status, $r->body];
    }
}
