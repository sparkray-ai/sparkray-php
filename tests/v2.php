<?php

/**
 * Tests for the v2 contract: both error dialects, the retry policy, the unified task endpoints,
 * the spend guard and webhook verification. Offline: every response comes from a scripted
 * transport, and every fixture is shaped like the contract's own examples.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/SparkRayClient.php';

use SparkRay\HttpResponse;
use SparkRay\SparkRayAuthenticationError;
use SparkRay\SparkRayBillingError;
use SparkRay\SparkRayClient;
use SparkRay\SparkRayConcurrencyLimitError;
use SparkRay\SparkRayConflictError;
use SparkRay\SparkRayError;
use SparkRay\SparkRayGoneError;
use SparkRay\SparkRayIdempotencyConflictError;
use SparkRay\SparkRayInsufficientBalanceError;
use SparkRay\SparkRayInvalidRequestError;
use SparkRay\SparkRayIpNotAllowedError;
use SparkRay\SparkRayModelNotAllowedError;
use SparkRay\SparkRayNotFoundError;
use SparkRay\SparkRayPermissionError;
use SparkRay\SparkRayPriceChangedError;
use SparkRay\SparkRayPricingUnavailableError;
use SparkRay\SparkRayRateLimitError;
use SparkRay\SparkRayServerError;
use SparkRay\SparkRaySpendCapExceededError;
use SparkRay\Transport;

$passed = 0;
$failed = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "  ok   $label\n"; }
    else { $failed++; echo "  FAIL $label" . ($detail === '' ? '' : " -- $detail") . "\n"; }
}

/** Records every call and replays scripted responses. */
final class ScriptedTransport implements Transport
{
    public array $calls = [];
    /** @var list<HttpResponse|Throwable> */
    private array $queue;

    public function __construct(array $queue) { $this->queue = $queue; }

    public function send(string $method, string $url, array $headers, $body, float $timeoutSeconds): HttpResponse
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeoutSeconds];
        if ($this->queue === []) { throw new RuntimeException("unexpected call $method $url"); }
        $next = array_shift($this->queue);
        if ($next instanceof Throwable) { throw $next; }
        return $next;
    }

    public function drained(): bool { return $this->queue === []; }
}

/** A `/v1/*` success: a bare JSON object. */
function bare(array $body, int $status = 200, array $headers = []): HttpResponse
{
    return new HttpResponse($status, $headers + ['x-sparkray-request-id' => 'req_bare'], json_encode($body, JSON_THROW_ON_ERROR));
}

/** A `/v1/*` failure: `{"error": {"message", "type", "code", "param": null}}`. */
function v1Error(int $status, string $type, string $code, string $message, array $headers = []): HttpResponse
{
    return new HttpResponse($status, $headers + ['x-sparkray-request-id' => 'req_v1'], json_encode(
        ['error' => ['message' => $message, 'type' => $type, 'code' => $code, 'param' => null]],
        JSON_THROW_ON_ERROR,
    ));
}

/** An `/api/v1/*` envelope. */
function env(mixed $data, int $status = 200, string $msg = 'success'): HttpResponse
{
    return new HttpResponse($status, ['x-sparkray-request-id' => 'req_env'], json_encode(
        ['code' => 200, 'msg' => $msg, 'data' => $data, 'request_id' => 'req_env'],
        JSON_THROW_ON_ERROR,
    ));
}

/** An `/api/v1/*` failure envelope. */
function envError(int $status, int $code, string $msg, ?array $data = null, array $headers = [], bool $withRequestId = true): HttpResponse
{
    $body = ['code' => $code, 'msg' => $msg];
    if ($data !== null) { $body['data'] = $data; }
    if ($withRequestId) { $body['request_id'] = 'req_envelope'; }

    return new HttpResponse($status, $headers, json_encode($body, JSON_THROW_ON_ERROR));
}

putenv('SPARKRAY_API_KEY=sk-sr-test_0000');
$slept = [];
$recordSleep = static function (float $s) use (&$slept): void { $slept[] = $s; };
$noSleep = static function (float $s): void {};

/** Call the client's private request() directly, the way loopback.php does. */
function call(SparkRayClient $client, string $method, string $path, bool $retryable = true, bool $pricing = false, ?string $capability = null): mixed
{
    return (new ReflectionMethod($client, 'request'))->invokeArgs($client, [$method, $path, null, [], $retryable, null, $pricing, $capability]);
}

/** What a single call against these responses throws, plus how many requests it made. */
function failure(array $responses, string $path = '/v1/tasks/sr_1', bool $retryable = true, bool $pricing = false, ?string $capability = null): array
{
    global $noSleep;
    $t = new ScriptedTransport($responses);
    $client = new SparkRayClient(transport: $t, sleeper: $noSleep);
    try {
        call($client, 'GET', $path, $retryable, $pricing, $capability);
    } catch (SparkRayError $e) {
        return [$e, count($t->calls)];
    }

    return [null, count($t->calls)];
}

/* -- Base URL ------------------------------------------------------------- */
echo "base URL\n";
$t = new ScriptedTransport([bare(['taskId' => 'sr_1']), env(['balance' => '1'])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$record = call($client, 'GET', '/v1/tasks/sr_1');
call($client, 'GET', '/api/v1/chat/credit');
check('a /v1 path goes to the origin', $t->calls[0]['url'] === 'https://api.sparkray.ai/v1/tasks/sr_1', $t->calls[0]['url']);
check('a job-surface path keeps its /api/v1 prefix', $t->calls[1]['url'] === 'https://api.sparkray.ai/api/v1/chat/credit');
check('a /v1 success is the bare object', $record === ['taskId' => 'sr_1']);
$t = new ScriptedTransport([bare(['taskId' => 'sr_1'])]);
call(new SparkRayClient(baseUrl: 'https://api.sparkray.ai/api/v1/', transport: $t, sleeper: $noSleep), 'GET', '/v1/tasks/sr_1');
check('a 0.1-style base URL ending in /api/v1 is not doubled', $t->calls[0]['url'] === 'https://api.sparkray.ai/v1/tasks/sr_1', $t->calls[0]['url']);

/* -- The /v1 error dialect ------------------------------------------------ */
echo "/v1 error dialect\n";
[$e, $calls] = failure([v1Error(401, 'authentication_error', 'invalid_api_key', 'invalid API key')]);
check('401 invalid_api_key is an authentication error', $e instanceof SparkRayAuthenticationError && $calls === 1);
check('the /v1 error exposes status, type, code, message and request id',
    $e?->status === 401 && $e->errorType === 'authentication_error' && $e->errorCode === 'invalid_api_key'
    && $e->getMessage() === 'invalid API key' && $e->requestId === 'req_v1' && $e->businessCode === null);
check('describe() names the string code', str_contains((string) $e?->describe(), 'code=invalid_api_key'), (string) $e?->describe());

[$e] = failure([v1Error(403, 'permission_error', 'forbidden', 'forbidden')], capability: 'read_tasks');
check('a plain 403 is a permission error naming the missing permission',
    $e instanceof SparkRayPermissionError && !$e instanceof SparkRayModelNotAllowedError
    && str_contains($e->getMessage(), 'lacks the read_tasks permission'), (string) $e?->getMessage());
check('the 403 guidance does not suggest topping up', stripos((string) $e?->guidance(), 'top up,') === false, (string) $e?->guidance());

[$e] = failure([v1Error(402, 'insufficient_quota', 'spend_cap_exceeded', 'key spend cap exceeded')]);
check('402 spend_cap_exceeded is a spend-cap error', $e instanceof SparkRaySpendCapExceededError && $e instanceof SparkRayBillingError);

[$e, $calls] = failure([v1Error(404, 'invalid_request_error', 'not_found', 'task not found')]);
check('404 not_found is a not-found error, not retried', $e instanceof SparkRayNotFoundError && $calls === 1);
[$e] = failure([v1Error(400, 'invalid_request_error', 'invalid_request', 'model is required')]);
check('400 invalid_request is an invalid-request error', $e instanceof SparkRayInvalidRequestError);

// POST /v1/tasks carries only `task_creation_failed`; the stable messages refine the class.
foreach ([
    [402, 'insufficient balance', SparkRayInsufficientBalanceError::class],
    [402, 'workspace monthly spend cap exceeded', SparkRaySpendCapExceededError::class],
    [403, 'model not allowed for this API key', SparkRayModelNotAllowedError::class],
    [409, 'review the updated price', SparkRayPriceChangedError::class],
    [409, 'use a new idempotency key for a different request', SparkRayIdempotencyConflictError::class],
    [429, 'too many active tasks, wait for a running task to finish', SparkRayConcurrencyLimitError::class],
    [503, 'pricing is temporarily unavailable; please retry shortly', SparkRayPricingUnavailableError::class],
] as [$status, $message, $class]) {
    [$e, $calls] = failure([v1Error($status, 'api_error', 'task_creation_failed', $message),
        v1Error($status, 'api_error', 'task_creation_failed', $message), v1Error($status, 'api_error', 'task_creation_failed', $message)]);
    check("$status \"$message\" becomes " . substr(strrchr($class, '\\'), 1), $e instanceof $class, $e === null ? 'nothing thrown' : get_class($e));
    check("$status \"$message\" keeps the HTTP status", $e?->status === $status && $e->errorCode === 'task_creation_failed');
}
[$e, $calls] = failure(array_fill(0, 3, v1Error(503, 'api_error', 'task_creation_failed', 'this model is temporarily unavailable; please retry shortly')));
check('a 503 that is not about pricing stays a server error', $e instanceof SparkRayServerError && !$e instanceof SparkRayPricingUnavailableError);
check('... and is retried to the limit', $calls === 3, (string) $calls);
[$e] = failure([v1Error(409, 'api_error', 'task_creation_failed', 'something new')]);
check('an unrecognised 409 message falls back to the generic conflict class',
    $e instanceof SparkRayConflictError && !$e instanceof SparkRayPriceChangedError);

/* -- The /api/v1 envelope dialect ----------------------------------------- */
echo "envelope dialect\n";
foreach ([
    [402, 40201, SparkRayInsufficientBalanceError::class],
    [402, 40202, SparkRaySpendCapExceededError::class],
    [403, 40301, SparkRayModelNotAllowedError::class],
    [403, 40302, SparkRayIpNotAllowedError::class],
    [409, 40901, SparkRayPriceChangedError::class],
    [429, 42901, SparkRayConcurrencyLimitError::class],
    [401, 401, SparkRayAuthenticationError::class],
    [404, 404, SparkRayNotFoundError::class],
    [410, 410, SparkRayGoneError::class],
    [400, 40004, SparkRayInvalidRequestError::class],
] as [$status, $code, $class]) {
    [$e, $calls] = failure(array_fill(0, 3, envError($status, $code, 'refused')), '/api/v1/jobs/quote');
    check("envelope $code becomes " . substr(strrchr($class, '\\'), 1), $e instanceof $class, $e === null ? 'nothing thrown' : get_class($e));
    check("envelope $code is never retried", $calls === 1, (string) $calls);
    check("envelope $code exposes status, business code and request id",
        $e?->status === $status && $e->businessCode === $code && $e->requestId === 'req_envelope');
}
[$e, $calls] = failure([envError(409, 409, 'retry unavailable', ['reason' => 'RETRY_UNAVAILABLE'])], '/api/v1/jobs/retry');
check('a 409 with a reason is a conflict exposing the reason', $e instanceof SparkRayConflictError && $e->reason === 'RETRY_UNAVAILABLE' && $calls === 1);
[$e, $calls] = failure(array_fill(0, 3, envError(503, 503, 'unavailable')), '/api/v1/jobs/quote', pricing: true);
check('a 503 on a quote is pricing unavailable', $e instanceof SparkRayPricingUnavailableError && $calls === 3);
[$e] = failure([envError(404, 404, 'not found', withRequestId: false, headers: ['x-sparkray-request-id' => 'req_hdr'])], '/api/v1/jobs/recordInfo');
check('the request id falls back to the X-SparkRay-Request-Id header', $e?->requestId === 'req_hdr', (string) $e?->requestId);
[$e] = failure([envError(404, 404, 'not found', withRequestId: false, headers: ['x-request-id' => 'req_plain'])], '/api/v1/jobs/recordInfo');
check('... and then to X-Request-Id', $e?->requestId === 'req_plain', (string) $e?->requestId);
[$e] = failure([new HttpResponse(200, [], json_encode(['code' => 40201, 'msg' => 'insufficient balance']))], '/api/v1/chat/credit');
check('an envelope error under HTTP 200 takes the status class of its code',
    $e instanceof SparkRayInsufficientBalanceError && $e->status === 402);
[$e, $calls] = failure(array_fill(0, 3, new HttpResponse(502, [], '<html>bad gateway</html>')), '/api/v1/chat/credit');
check('a non-JSON 502 is a retried server error', $e instanceof SparkRayServerError && $e->status === 502 && $calls === 3);
[$e] = failure([new HttpResponse(200, [], '<html>portal</html>')], '/v1/tasks/sr_1');
check('a non-JSON 200 is an error, not a crash', $e !== null && str_contains($e->getMessage(), 'not a JSON object'));
foreach ([SparkRayAuthenticationError::class, SparkRayPermissionError::class, SparkRayBillingError::class,
    SparkRayNotFoundError::class, SparkRayConflictError::class, SparkRayGoneError::class, SparkRayRateLimitError::class,
    SparkRayServerError::class, SparkRayInvalidRequestError::class] as $class) {
    check(substr(strrchr($class, '\\'), 1) . ' is a SparkRayError', is_subclass_of($class, SparkRayError::class));
}

/* -- Retry policy --------------------------------------------------------- */
echo "retry policy\n";
$slept = [];
$t = new ScriptedTransport([v1Error(429, 'rate_limit_error', 'rate_limit_exceeded', 'slow down'), bare(['ok' => true])]);
call(new SparkRayClient(transport: $t, sleeper: $recordSleep), 'GET', '/v1/tasks');
check('a 429 without Retry-After is retried after a jittered 0.5 s backoff',
    count($t->calls) === 2 && count($slept) === 1 && $slept[0] >= 0.375 && $slept[0] <= 0.625, json_encode($slept));
$slept = [];
$t = new ScriptedTransport([v1Error(429, 'rate_limit_error', 'rate_limit_exceeded', 'slow', ['retry-after' => '30']), bare(['ok' => true])]);
call(new SparkRayClient(transport: $t, sleeper: $recordSleep, requestTimeoutSeconds: 120.0), 'GET', '/v1/tasks');
check('a Retry-After of 30 s is honoured exactly', $slept === [30.0], json_encode($slept));
[$e, $calls] = failure([v1Error(429, 'rate_limit_error', 'rate_limit_exceeded', 'slow', ['retry-after' => '61']), bare([])]);
check('a Retry-After above 60 s is surfaced, not slept through', $e instanceof SparkRayRateLimitError && $calls === 1 && $e->retryAfterSeconds === 61.0);
$slept = [];
$t = new ScriptedTransport(array_merge(array_fill(0, 6, envError(503, 503, 'busy')), [env([])]));
call(new SparkRayClient(transport: $t, sleeper: $recordSleep, maxRetries: 6, requestTimeoutSeconds: 600.0), 'GET', '/api/v1/usage');
check('backoff grows and is capped at 8 s', count($slept) === 6 && max($slept) <= 8.0 && $slept[5] === 8.0 && $slept[0] < 1.0, json_encode($slept));
$t = new ScriptedTransport(array_fill(0, 3, envError(503, 503, 'busy')));
try { call(new SparkRayClient(transport: $t, sleeper: $noSleep), 'GET', '/api/v1/usage'); } catch (SparkRayError) {}
check('the default is two retries', count($t->calls) === 3);
foreach ([400, 402, 403, 404, 408, 409, 410] as $status) {
    [, $calls] = failure(array_fill(0, 3, envError($status, $status, 'no')), '/api/v1/usage');
    check("HTTP $status is never retried", $calls === 1, (string) $calls);
}
[, $calls] = failure(array_fill(0, 3, envError(503, 503, 'busy')), '/api/v1/usage', retryable: false);
check('a call not declared retryable is not retried', $calls === 1);
[$e, $calls] = failure(array_fill(0, 3, envError(429, 42901, 'too many active tasks')), '/api/v1/jobs/createTask');
check('a concurrency 429 is surfaced at once', $e instanceof SparkRayConcurrencyLimitError && $calls === 1 && !$e->isRetryable());
$t = new ScriptedTransport([new \SparkRay\SparkRayTransportError('reset'), new \SparkRay\SparkRayTimeoutError('slow'), bare(['ok' => true])]);
call(new SparkRayClient(transport: $t, sleeper: $noSleep), 'GET', '/v1/tasks');
check('network errors and timeouts are retried on a retryable call', count($t->calls) === 3);

/* @@ more sections are appended below @@ */

echo "\npassed {$passed}, failed {$failed}\n";
exit($failed === 0 ? 0 : 1);
