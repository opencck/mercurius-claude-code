<?php

declare(strict_types=1);

namespace Mercurius\ClaudeCode;

use Amp\Future;
use Amp\Pipeline\ConcurrentIterator;
use Amp\Process\Process;
use Closure;
use RuntimeException;
use Throwable;

/**
 * A process of the CLI made for one model call: its files, its route of the relay and how much of the history it has
 * taken. The route is an address only: nothing it sends is let through until a call opens it.
 *
 * spec: services/claude-code/BRIEF.md#процесс-впрок
 */
final class Child {
    /** frames of the history the CLI has taken */
    public int $taken = 0;
    /** when the call this process serves passed its steps; null — no call yet */
    public ?CallTimes $times = null;
    /** @var ?Future<mixed> the history being given ahead of the call */
    public ?Future $feeding = null;
    /** the watch over a process that waits for its call */
    public string $watch = '';

    /**
     * @param Future<string> $stderr the first of what it wrote to stderr
     * @param ConcurrentIterator<array<array-key, mixed>> $events what it prints
     * @param list<string> $history the frames given ahead, as they were written
     */
    public function __construct(
        public readonly Process $process,
        public readonly string $dir,
        public readonly string $route,
        public readonly Future $stderr,
        public readonly ConcurrentIterator $events,
        public array $history = [],
    ) {}

    /** What decides whether a process started ahead fits a call, besides its history. */
    public static function key(MessagesRequest $request, #[\SensitiveParameter] ?string $oauthToken): string {
        return hash('sha256', json_encode([$oauthToken, $request->native, $request->system, $request->body, $request->manifest, $request->effort, $request->maxTokens, $request->sessionId()], MessagesRequest::JSON));
    }

    /**
     * The frames before the last one, as the CLI reads them: a reply of the user in the history is taken without
     * asking the model.
     *
     * @return list<string>
     */
    public static function lines(MessagesRequest $request): array {
        $lines = [];
        foreach (array_slice($request->frames, 0, -1) as $frame) {
            $lines[] = json_encode($frame['type'] === 'user' ? [...$frame, 'shouldQuery' => false] : $frame, MessagesRequest::JSON) . "\n";
        }
        return $lines;
    }

    /**
     * Gives the history from where the CLI is. Each reply of the user waits for its result of zero turns: written at
     * once, the CLI joins replies together and sends another history than the one it was given.
     *
     * @param list<string> $lines
     * @param Closure(): void $touch the CLI is not silent
     */
    public function give(array $lines, Closure $touch): void {
        $stdin = $this->process->getStdin();
        while ($this->taken < count($lines)) {
            $line = $lines[$this->taken];
            $stdin->write($line);
            $touch();
            while (str_ends_with($line, "\"shouldQuery\":false}\n")) {
                if (!$this->events->continue()) {
                    throw new RuntimeException('Claude Code exited before it took the history');
                }
                $touch();
                $event = $this->events->getValue();
                if (($event['type'] ?? null) === 'result') {
                    if (($event['num_turns'] ?? null) !== 0 || ($event['is_error'] ?? false) !== false) {
                        throw new RuntimeException('Claude Code did not take the history as a replay');
                    }
                    break;
                }
            }
            $this->taken++;
        }
    }

    public function kill(): void {
        try {
            if ($this->process->isRunning()) {
                $this->process->kill();
            }
        } catch (Throwable) {
            // it exited between the check and the signal
        }
    }
}
