<?php

namespace Tests\Fakes;

use App\Services\Sms\Contracts\SmsGateway;

/**
 * Stands in for EgoSMS: takes $latencyMs per call (EgoSMS answers each send synchronously),
 * and fails every $failEvery-th call the way EgoSMS reports a failure. Records every number
 * it was asked to send to, so a test can spot duplicates (a duplicate is a double charge).
 */
final class FakeSmsGateway implements SmsGateway
{
    public const string FAILURE = 'EgoSMS: Insufficient balance (simulated)';

    public int $calls = 0;

    public int $failures = 0;

    /** @var array<string, int> phone => times sent */
    public array $sent = [];

    public function __construct(
        public readonly int $latencyMs = 0,
        public readonly int $failEvery = 0,
    ) {}

    public function send(string $to, string $message, ?string $senderId = null): bool
    {
        return $this->deliver($to, $message, $senderId) === null;
    }

    public function deliver(string $to, string $message, ?string $senderId = null): ?string
    {
        $this->calls++;
        $this->sent[$to] = ($this->sent[$to] ?? 0) + 1;

        if ($this->latencyMs > 0) {
            usleep($this->latencyMs * 1000);
        }

        if ($this->failEvery > 0 && $this->calls % $this->failEvery === 0) {
            $this->failures++;

            return self::FAILURE;
        }

        return null;
    }

    /**
     * @return array<string, int> numbers sent to more than once
     */
    public function duplicates(): array
    {
        return array_filter($this->sent, fn (int $times): bool => $times > 1);
    }
}
