<?php

declare(strict_types=1);

namespace Mercurius\ClaudeCode;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * The log of the service: a line to stderr for what the service says itself. What its libraries say is dropped: they
 * may quote a header or an address of a request.
 *
 * spec: services/claude-code/BRIEF.md#время-вызова
 */
final class StderrLogger extends AbstractLogger {
    /** @var \Closure(string): void */
    private readonly \Closure $write;

    /** @param ?\Closure(string): void $write */
    public function __construct(?\Closure $write = null) {
        $this->write = $write ?? static function (string $line): void {
            fwrite(STDERR, $line);
        };
    }

    /**
     * @param mixed $level
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void {
        $message = (string) $message;
        if (!str_starts_with($message, 'claude-code')) {
            return;
        }
        $data = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        ($this->write)(sprintf("%s %s %s\n", is_string($level) ? $level : 'info', $message, $data === false ? '{}' : $data));
    }
}
