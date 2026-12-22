<?php

declare(strict_types=1);

namespace Mercurius\ClaudeCode;

use Amp\ByteStream\ReadableIterableStream;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Http\HttpStatus;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Amp\Socket\InternetAddress;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

use function Amp\async;

/**
 * The HTTP side, behind the token of the module. GET /health is open and says what works: the CLI is found and new
 * enough (else 503), and how a request would sign in. The rest needs the token of the module, as
 * `Authorization: Bearer <token>` or as `x-api-key` — the header a client of the Messages API sends its key in:
 * GET /auth/status, POST /auth/login (a link), POST /auth/login/code, POST /auth/logout; POST /v1/messages is one
 * model call by the subscription, answered as the Messages API answers (a stream of events, or one message);
 * GET /v1/models lists the models the service knows by name; GET /usage is the usage of the plan, asked from the
 * CLI without a model call.
 *
 * spec: brief/models.md#сервис-claude-code-и-шлюз-допуска
 * spec: brief/skills-mcp.md#здоровье-сервиса — health is a check of the work, not of the port
 */
final class Server {
    /** the application sends the token of `claude setup-token` with a request; the service never keeps it */
    public const OAUTH_HEADER = 'x-claude-oauth-token';
    /** the owner's word about paid use beyond the plan, sent with a call: stop (the default), allow or notify */
    public const EXTRA_USAGE_HEADER = 'x-claude-extra-usage';
    /** the percent of a window of the plan at which `stop` refuses */
    public const RESERVE_HEADER = 'x-claude-extra-usage-reserve';
    /** seconds an answer of the CLI about itself is reused: a probe starts a process */
    private const STATUS_SECONDS = 30.0;
    /** seconds a good answer serves a model call while the next one is being asked */
    private const CALL_STATUS_SECONDS = 600.0;
    private const MAX_BODY = 4096;
    /** a history with images is large; the API itself takes no more than this */
    private const MAX_REQUEST = 32 * 1024 * 1024;

    /** @var array<string, array{float, CliStatus}> */
    private array $statuses = [];
    /** @var array<string, true> the sign-ins being asked about beside a call */
    private array $probing = [];
    /** how many times the sign-in changed: an answer asked for before a change is not kept */
    private int $changes = 0;

    public function __construct(
        private readonly ClaudeCli $cli,
        private readonly Login $login,
        private readonly ModelCall $calls,
        private readonly Usage $usage,
        private readonly Limits $limits,
        #[SensitiveParameter] private readonly string $token,
        private readonly LoggerInterface $logger,
        private readonly string $route = 'direct',
    ) {}

    public function respond(Request $request): Response {
        $path = $request->getUri()->getPath();
        $method = $request->getMethod();
        if ($path === '/health' && $method === 'GET') {
            $status = $this->status(null);
            return self::json($status->usable() ? HttpStatus::OK : HttpStatus::SERVICE_UNAVAILABLE, [
                'status' => $status->usable() ? 'ok' : 'unavailable',
                'module' => 'claude-code',
                'cli' => $status->version,
                'auth' => $status->auth,
                'route' => $this->route,
                'detail' => $status->detail,
            ]);
        }
        $route = $method . ' ' . $path;
        if (!in_array($route, ['GET /auth/status', 'POST /auth/login', 'POST /auth/login/code', 'POST /auth/logout', 'POST /v1/messages', 'GET /v1/models', 'GET /usage'], true)) {
            return new Response(HttpStatus::NOT_FOUND, [], '');
        }
        $bearer = hash_equals('Bearer ' . $this->token, trim($request->getHeader('authorization') ?? ''));
        $key = hash_equals($this->token, trim($request->getHeader('x-api-key') ?? ''));
        if (!$bearer && !$key) {
            return new Response(HttpStatus::UNAUTHORIZED, [], '');
        }
        try {
            return match ($route) {
                'GET /auth/status' => $this->authStatus($request),
                'POST /auth/login' => $this->loginStart(),
                'POST /auth/login/code' => $this->loginCode($request),
                'POST /auth/logout' => $this->logout(),
                'POST /v1/messages' => $this->messages($request),
                'GET /usage' => $this->usage($request),
                default => self::json(HttpStatus::OK, [
                    'data' => array_map(static fn(array $model): array => ['type' => 'model', 'id' => $model['id'], 'display_name' => $model['id'], 'context_window' => $model['context_window']], Models::offered()),
                    'has_more' => false,
                ]),
            };
        } catch (Throwable $e) {
            $this->logger->error('claude-code failed', ['route' => $route, 'error' => $e::class]);
            return self::error(HttpStatus::INTERNAL_SERVER_ERROR, 'api_error', 'internal error');
        }
    }

    /**
     * One model call. Without a sign-in nothing is started: the answer says to sign in. A sign-in by an API key or a
     * cloud backend is refused the same way — it would bill API usage under the name of the subscription.
     */
    private function messages(Request $request): Response {
        $token = trim($request->getHeader(self::OAUTH_HEADER) ?? '');
        $token = $token === '' ? null : $token;
        $times = new CallTimes();
        $status = $this->status($token, true);
        $times->mark('signed');
        if (!$status->usable()) {
            return self::error(HttpStatus::SERVICE_UNAVAILABLE, 'api_error', $status->detail);
        }
        if (!$status->signedIn()) {
            return self::error(HttpStatus::UNAUTHORIZED, 'authentication_error', $status->detail);
        }
        $request->getBody()->increaseSizeLimit(self::MAX_REQUEST);
        try {
            $call = MessagesRequest::parse($request->getBody()->buffer(limit: self::MAX_REQUEST));
        } catch (RequestRejected $e) {
            return self::error(HttpStatus::BAD_REQUEST, 'invalid_request_error', $e->getMessage());
        }
        $times->mark('read');
        // the application went away: the CLI of its call is stopped, the request is not paid for nothing
        $gone = new DeferredCancellation();
        $request->getClient()->onClose($gone->cancel(...));
        try {
            $answer = $this->calls->run($call, $token, $gone->getCancellation(), Limits::policy($request->getHeader(self::EXTRA_USAGE_HEADER)), Limits::reserve($request->getHeader(self::RESERVE_HEADER)), $times);
            $headers = $answer->requestId === null ? [] : ['request-id' => $answer->requestId];
            if ($call->stream) {
                // the source of the cancellation lives as long as the stream: destroyed, it would cancel the call
                $events = (static function () use ($answer, $gone): \Generator {
                    try {
                        yield from $answer->stream();
                    } finally {
                        unset($gone);
                    }
                })();
                return new Response(HttpStatus::OK, ['content-type' => 'text/event-stream', 'cache-control' => 'no-cache', ...$headers], new ReadableIterableStream($events));
            }
            return new Response(HttpStatus::OK, ['content-type' => 'application/json', ...$headers], json_encode($answer->message(), MessagesRequest::JSON));
        } catch (CallFailed $e) {
            if ($e->status === HttpStatus::UNAUTHORIZED) {
                // the sign-in is gone: the next status must not come from the cache
                $this->forget();
            }
            $headers = ['content-type' => 'application/json', ...$e->headers];
            if ($e->body !== null) {
                return new Response($e->status, $headers, $e->body);
            }
            $error = ['type' => $e->type, 'message' => $e->getMessage()];
            if (isset($e->headers['anthropic-ratelimit-unified-reset'])) {
                // when the window of the plan reopens: the application takes the model off its choice until then
                $error['resets_at'] = (int) $e->headers['anthropic-ratelimit-unified-reset'];
            }
            return new Response($e->status, $headers, json_encode(['type' => 'error', 'error' => $error], MessagesRequest::JSON));
        } catch (CancelledException) {
            return self::error(HttpStatus::BAD_REQUEST, 'invalid_request_error', 'The request was cancelled.');
        }
    }

    /**
     * The usage of the plan, asked from the CLI without a model call; what it says also renews what the service
     * knows about paid use beyond the plan.
     */
    private function usage(Request $request): Response {
        $token = trim($request->getHeader(self::OAUTH_HEADER) ?? '');
        $token = $token === '' ? null : $token;
        [$limits, $reason] = $this->usage->fetch($token);
        if ($limits === null) {
            return self::error(HttpStatus::SERVICE_UNAVAILABLE, 'api_error', $reason);
        }
        $state = $this->limits->observeUsage(Limits::key($token), $limits);
        return self::json(HttpStatus::OK, [
            'rate_limits' => $limits,
            'extra_usage' => ['using' => $state['using'], 'resets_at' => $state['resetsAt'] === null ? null : (int) round($state['resetsAt'])],
        ]);
    }

    private function authStatus(Request $request): Response {
        $token = trim($request->getHeader(self::OAUTH_HEADER) ?? '');
        $status = $this->status($token === '' ? null : $token);
        return self::json(HttpStatus::OK, [
            'cli' => $status->version,
            'usable' => $status->usable(),
            'auth' => $status->auth,
            'plan' => $status->plan,
            'detail' => $status->detail,
            'login_pending' => $this->login->pending(),
        ]);
    }

    /** The sign-in changed: what was known about it, and what is being asked, is not true any more. */
    private function forget(): void {
        $this->statuses = [];
        $this->changes++;
    }

    private function loginStart(): Response {
        try {
            return self::json(HttpStatus::OK, ['url' => $this->login->start(), 'wait_seconds' => (int) Login::WAIT]);
        } catch (LoginFailed $e) {
            return self::error(HttpStatus::SERVICE_UNAVAILABLE, 'api_error', $e->getMessage());
        }
    }

    private function loginCode(Request $request): Response {
        /** @var mixed $body */
        $body = json_decode($request->getBody()->buffer(limit: self::MAX_BODY), true);
        /** @var mixed $given */
        $given = is_array($body) ? ($body['code'] ?? null) : null;
        $code = is_string($given) ? trim($given) : '';
        if ($code === '') {
            return self::error(HttpStatus::BAD_REQUEST, 'invalid_request_error', 'code is required');
        }
        try {
            $taken = $this->login->code($code);
        } catch (LoginFailed $e) {
            return self::error(HttpStatus::CONFLICT, 'invalid_request_error', $e->getMessage());
        }
        $this->forget();
        if (!$taken) {
            return self::error(HttpStatus::UNPROCESSABLE_ENTITY, 'authentication_error', 'Claude Code did not take the code: start the sign-in again.');
        }
        $status = $this->status(null);
        return self::json(HttpStatus::OK, ['auth' => $status->auth, 'plan' => $status->plan]);
    }

    private function logout(): Response {
        $this->login->cancel();
        $this->cli->logout();
        $this->forget();
        return self::json(HttpStatus::OK, ['auth' => $this->status(null)->auth]);
    }

    /**
     * How a request would sign in. A probe starts a process twice, so a call takes what was known up to ten minutes ago
     * and the probe goes on beside it: a sign-in that is gone is refused by the API, and that forgets what was known.
     *
     * @param bool $call for a model call: a good answer may be older
     */
    private function status(#[SensitiveParameter] ?string $oauthToken, bool $call = false): CliStatus {
        $key = $oauthToken === null ? '' : hash('sha256', $oauthToken);
        $now = microtime(true);
        $known = $this->statuses[$key] ?? null;
        if ($call && $known !== null && $now - $known[0] >= self::STATUS_SECONDS && $now - $known[0] < self::CALL_STATUS_SECONDS && $known[1]->usable() && $known[1]->signedIn()) {
            if (!isset($this->probing[$key])) {
                $this->probing[$key] = true;
                async(function () use ($oauthToken, $key): void {
                    try {
                        $this->status($oauthToken);
                    } finally {
                        unset($this->probing[$key]);
                    }
                })->ignore();
            }
            return $known[1];
        }
        if (isset($this->statuses[$key]) && $now - $this->statuses[$key][0] < self::STATUS_SECONDS) {
            return $this->statuses[$key][1];
        }
        $changes = $this->changes;
        $status = $this->cli->status($oauthToken);
        if ($changes !== $this->changes) {
            // a sign-in or a sign-out came meanwhile: this answer is about what was before it
            return $status;
        }
        if (count($this->statuses) > 16) {
            $this->statuses = [];
        }
        $this->statuses[$key] = [$now, $status];
        return $status;
    }

    /** @param int<1, 65535> $port */
    public function start(string $host, int $port): SocketHttpServer {
        // a model may be silent for minutes while it thinks, and a stream must not be held back for compression
        $server = SocketHttpServer::createForDirectAccess(
            $this->logger,
            enableCompression: false,
            connectionLimit: 64,
            connectionLimitPerIp: 64,
            httpDriverFactory: new DefaultHttpDriverFactory($this->logger, streamTimeout: 900, connectionTimeout: 900, bodySizeLimit: self::MAX_REQUEST),
        );
        // an event of an answer goes on as it comes, not held back for the acknowledgment of the one before
        $server->expose(new InternetAddress($host, $port), (new BindContext())->withTcpNoDelay());
        $server->start(new ClosureRequestHandler($this->respond(...)), new DefaultErrorHandler());
        return $server;
    }

    /** An error in the form of the Messages API, so the application reads it as it reads Anthropic's. */
    private static function error(int $status, string $type, string $message): Response {
        return self::json($status, ['type' => 'error', 'error' => ['type' => $type, 'message' => $message]]);
    }

    /** @param array<string, mixed> $data */
    private static function json(int $status, array $data): Response {
        return new Response($status, ['content-type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
