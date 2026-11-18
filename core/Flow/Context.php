<?php
namespace Radiance\Flow;

/**
 * What a handler gets while Flow's job runs inside the web request (PROTOCOL §2): it logs, checkpoints and sets outputs,
 * and every call becomes one NDJSON line, flushed at once by the writer. Outputs are strings (a map<string,string>).
 */
final class Context
{
    /** a checkpoint is at most this many bytes (PROTOCOL §2) */
    public const CHECKPOINT_MAX = 65536;

    /** @var array<string, string> */
    private array $outputs = [];

    /**
     * @param array<string, string> $params the job's declared parameters
     * @param callable(array<string, mixed>): void $emit writes one NDJSON object
     */
    public function __construct(
        private readonly array $params,
        private readonly string $payload,
        private readonly string $checkpoint,
        private readonly int $deadline,
        private $emit,
        private readonly string $shop = '',
        private readonly string $jobId = '',
        private readonly string $lease = ''
    ) {
    }

    public function log(string $text): void
    {
        ($this->emit)(['type' => 'log', 'data' => $text]);
    }

    public function heartbeat(): void
    {
        ($this->emit)(['type' => 'heartbeat']);
    }

    /** Keeps $bytes (at most 64 KB) for a retry: it comes back as previousCheckpoint() */
    public function checkpoint(string $bytes): void
    {
        if (strlen($bytes) > self::CHECKPOINT_MAX) {
            throw new \InvalidArgumentException('a checkpoint is at most ' . self::CHECKPOINT_MAX . ' bytes');
        }
        ($this->emit)(['type' => 'checkpoint', 'data' => base64_encode($bytes)]);
    }

    public function output(string $key, string|int|float|bool $value): void
    {
        $this->outputs[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        ($this->emit)(['type' => 'output', 'outputs' => [$key => $this->outputs[$key]]]);
    }

    /** @return array<string, string> */
    public function outputs(): array
    {
        return $this->outputs;
    }

    /** @return array<string, string> */
    public function params(): array
    {
        return $this->params;
    }

    /** The job's payload, JSON decoded (null when there is none or it is not JSON) */
    public function payload(): mixed
    {
        return $this->payload === '' ? null : json_decode($this->payload, true);
    }

    public function previousCheckpoint(): string
    {
        return $this->checkpoint;
    }

    /** The attempt's deadline, unix seconds */
    public function deadline(): int
    {
        return $this->deadline;
    }

    /** The job's id (Flow's), for a detached job's late Work/Complete */
    public function jobId(): string
    {
        return $this->jobId;
    }

    /** The attempt's lease (Flow's), for a detached job's late Work/Complete */
    public function lease(): string
    {
        return $this->lease;
    }

    public function shop(): string
    {
        return $this->shop;
    }
}
