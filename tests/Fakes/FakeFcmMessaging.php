<?php

namespace Tests\Fakes;

use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use Mockery;
use Mockery\MockInterface;

/**
 * Replaces only Firebase's network call (Messaging::sendMulticast), so the real FcmGateway
 * still runs end to end: device lookup, badge count, reading FCM's report and deactivating
 * dead tokens. Each call takes $latencyMs; tokens in $deadTokens come back "not found",
 * as FCM answers for an uninstalled app.
 */
final class FakeFcmMessaging
{
    public int $calls = 0;

    /** @var array<string, int> token => times sent */
    public array $sent = [];

    /**
     * @param  list<string>  $deadTokens
     */
    public function __construct(
        public readonly int $latencyMs = 0,
        public readonly array $deadTokens = [],
    ) {}

    public function messaging(): Messaging&MockInterface
    {
        $messaging = Mockery::mock(Messaging::class);

        $messaging->shouldReceive('sendMulticast')->andReturnUsing(function (mixed $message, array $tokens): MulticastSendReport {
            $this->calls++;

            if ($this->latencyMs > 0) {
                usleep($this->latencyMs * 1000);
            }

            return MulticastSendReport::withItems(array_map(function (string $token): SendReport {
                $this->sent[$token] = ($this->sent[$token] ?? 0) + 1;
                $target = MessageTarget::with(MessageTarget::TOKEN, $token);

                return in_array($token, $this->deadTokens, true)
                    ? SendReport::failure($target, NotFound::becauseTokenNotFound($token))
                    : SendReport::success($target, ['name' => 'projects/fake/messages/'.$this->calls]);
            }, $tokens));
        });

        return $messaging;
    }

    /**
     * @return array<string, int> tokens pushed to more than once
     */
    public function duplicates(): array
    {
        return array_filter($this->sent, fn (int $times): bool => $times > 1);
    }
}
