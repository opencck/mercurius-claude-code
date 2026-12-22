<?php

declare(strict_types=1);

namespace Mercurius\ClaudeCode;

/**
 * When a call passed each of its steps, in milliseconds from its start: where the time of a call goes is told by its
 * line in the log. Numbers and names of steps only, nothing of the request.
 *
 * spec: services/claude-code/BRIEF.md#время-вызова
 */
final class CallTimes {
    /** steps in the order they come */
    public const STEPS = ['signed', 'read', 'place', 'limits', 'spawned', 'ready', 'taken', 'request', 'sent', 'status', 'first', 'end', 'exit'];

    private readonly float $start;
    /** @var array<string, int> */
    private array $marks = [];

    /** @param ?\Closure(): float $clock seconds */
    public function __construct(private readonly ?\Closure $clock = null) {
        $this->start = $this->now();
    }

    private function now(): float {
        return $this->clock === null ? (float) hrtime(true) / 1e9 : ($this->clock)();
    }

    /** The first time a step is passed counts. */
    public function mark(string $step): void {
        $this->marks[$step] ??= max(0, (int) round(($this->now() - $this->start) * 1000.0));
    }

    /** @return array<string, int> */
    public function all(): array {
        $all = [];
        foreach (self::STEPS as $step) {
            if (isset($this->marks[$step])) {
                $all[$step] = $this->marks[$step];
            }
        }
        return $all;
    }
}
