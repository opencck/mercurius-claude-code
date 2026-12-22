<?php

declare(strict_types=1);

namespace Mercurius\ClaudeCode\Test;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\ClaudeCode\CallFailed;
use Mercurius\ClaudeCode\Limits;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

/** Calls that wait for the state of the plan share one question to the CLI. */
final class LimitsTest extends AsyncTestCase {
    public function testCallsWaitingForTheStateShareOneQuestion(): void {
        $asked = 0;
        $limits = new Limits(static function () use (&$asked): array {
            $asked++;
            delay(0.2);
            return [['limits' => [['kind' => 'session', 'percent' => 10]], 'extra_usage' => ['is_enabled' => false]], ''];
        });

        await([
            async(static fn() => $limits->admit(null, Limits::STOP, 100.0)),
            async(static fn() => $limits->admit(null, Limits::STOP, 100.0)),
            async(static fn() => $limits->admit(null, Limits::STOP, 100.0)),
        ]);

        self::assertSame(1, $asked);
    }

    public function testWhatACallSaidWhileTheCliWasAskedIsNewerThanTheAnswer(): void {
        $limits = new Limits(static function (): array {
            delay(0.2);
            return [['limits' => [['kind' => 'session', 'percent' => 99]], 'extra_usage' => ['is_enabled' => true]], ''];
        });
        $asking = async(static fn() => $limits->admit(null, Limits::STOP, 100.0));
        delay(0.05);
        self::assertFalse($limits->settled(null, Limits::STOP));
        $limits->observeEvent(null, ['rate_limit_info' => ['isUsingOverage' => true]], Limits::STOP, 100.0);

        try {
            $asking->await();
            self::fail('paid use has begun: the call must not go');
        } catch (CallFailed $e) {
            self::assertSame(429, $e->status);
        }
        self::assertTrue($limits->known(null)['using'] ?? false);
    }
}
