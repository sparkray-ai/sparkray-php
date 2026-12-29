<?php

/**
 * Tests for the v2 contract: both error dialects, the retry policy, the unified task endpoints,
 * the spend guard and streamed text (webhook verification is in unit.php). Offline: every response comes from a scripted
 * transport, and every fixture is shaped like the contract's own examples.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/SparkRayClient.php';

use SparkRay\HttpResponse;
use SparkRay\SparkRayAuthenticationError;
use SparkRay\SparkRayBudgetExceededError;
use SparkRay\SparkRayQuoteUnusableError;
use SparkRay\SparkRaySpendGuardError;
use SparkRay\SparkRayTaskFailedError;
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
check('a Retry-After of 30 s is honoured with positive jitter (+0..20%)',
    count($slept) === 1 && $slept[0] >= 30.0 && $slept[0] <= 36.0, json_encode($slept));
[$e, $calls] = failure([v1Error(429, 'rate_limit_error', 'rate_limit_exceeded', 'slow', ['retry-after' => '61']), bare([])]);
check('a Retry-After above 60 s is surfaced, not slept through', $e instanceof SparkRayRateLimitError && $calls === 1 && $e->retryAfterSeconds === 61.0);
$slept = [];
$t = new ScriptedTransport(array_merge(array_fill(0, 6, envError(503, 503, 'busy')), [env([])]));
call(new SparkRayClient(transport: $t, sleeper: $recordSleep, maxRetries: 6, requestTimeoutSeconds: 600.0), 'GET', '/api/v1/usage');
check('backoff grows and caps base at 8 s with jitter applied after capping',
    count($slept) === 6 && $slept[5] >= 6.0 && $slept[5] <= 10.0 && $slept[0] < 1.0, json_encode($slept));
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

/* -- Money ---------------------------------------------------------------- */
echo "money\n";
foreach ([
    ['0.050000000', 50_000_000], ['1', 1_000_000_000], ['0.000000001', 1], [' 2.5 ', 2_500_000_000],
    ['0.1000000000000', 100_000_000], ['-0.5', -500_000_000], [3, 3_000_000_000],
] as [$input, $nanos]) {
    check('parseUsd(' . json_encode($input) . ') is exact', SparkRayClient::parseUsd($input) === $nanos, var_export(SparkRayClient::parseUsd($input), true));
}
foreach ([null, '', '  ', 'abc', '1e-3', '.5', '0.0000000001', 0.05, true, '1,5', '1000000000.0', ['1']] as $bad) {
    check('parseUsd(' . json_encode($bad) . ') is null', SparkRayClient::parseUsd($bad) === null);
}
check('formatUsd round-trips nine decimals', SparkRayClient::formatUsd(50_000_000) === '0.050000000' && SparkRayClient::formatUsd(-1) === '-0.000000001');

/* -- Spend guard ---------------------------------------------------------- */
echo "spend guard\n";
$usable = ['serverTime' => '2026-12-12T10:00:00Z', 'model' => 'm', 'amountUsd' => '0.050000000', 'amount' => '0.050000000',
    'currency' => 'USD', 'unit' => 'image', 'quantity' => '1', 'priceType' => 'estimate'];
$check = SparkRayClient::checkQuote($usable, '0.10');
check('a usable quote passes', $check->amountNanos === 50_000_000 && $check->worstCaseNanos === 50_000_000);
check('expectedCost is the quoted amount exactly as sent', $check->expectedCost === '0.050000000');
check('the ceiling is kept in nano-dollars', $check->maxCostNanos === 100_000_000);
$fallback = $usable;
unset($fallback['amountUsd']);
check('amount is the fallback when amountUsd is absent', SparkRayClient::checkQuote($fallback)->expectedCost === '0.050000000');
$fallback['amountUsd'] = '';
check('... and when amountUsd is empty', SparkRayClient::checkQuote($fallback)->amountNanos === 50_000_000);
foreach ([
    'missing amount' => ['model' => 'm', 'currency' => 'USD'],
    'empty amounts' => ['amountUsd' => '', 'amount' => ''],
    'a malformed amount' => ['amountUsd' => 'n/a', 'amount' => '0.05'],
    'a zero amount' => ['amountUsd' => '0.000000000'],
    'a negative amount' => ['amountUsd' => '-0.01'],
    'a float amount' => ['amountUsd' => 0.05],
    'a null amount' => ['amountUsd' => null, 'amount' => null],
] as $label => $quote) {
    try { SparkRayClient::checkQuote($quote, '1'); check("$label fails closed", false); }
    catch (SparkRayQuoteUnusableError $e) { check("$label fails closed", $e->quote === $quote && $e instanceof SparkRaySpendGuardError); }
}
$worst = $usable + ['maxAmountUsd' => '0.200000000'];
check('the worst case is maxAmountUsd when it is higher', SparkRayClient::checkQuote($worst)->worstCaseNanos === 200_000_000);
check('an unparseable maxAmountUsd falls back to amountUsd',
    SparkRayClient::checkQuote($usable + ['maxAmountUsd' => 'soon'])->worstCaseNanos === 50_000_000);
try { SparkRayClient::checkQuote($worst, '0.10'); check('a worst case above the ceiling is refused', false); }
catch (SparkRayBudgetExceededError $e) {
    check('a worst case above the ceiling is refused', $e->worstCaseUsd === '0.200000000' && $e->maxCostUsd === '0.100000000');
}
check('a worst case equal to the ceiling is allowed', SparkRayClient::checkQuote($usable, '0.05')->worstCaseNanos === 50_000_000);
try { SparkRayClient::checkQuote(['amountUsd' => '0.050000001'], '0.05'); check('one nano-dollar above the ceiling is refused', false); }
catch (SparkRayBudgetExceededError) { check('one nano-dollar above the ceiling is refused', true); }
foreach (['0', '-1', 'abc', ''] as $badCeiling) {
    try { SparkRayClient::checkQuote($usable, $badCeiling); check("a ceiling of '$badCeiling' is refused", false); }
    catch (InvalidArgumentException) { check("a ceiling of '$badCeiling' is refused", true); }
}

/* -- The guarded run ------------------------------------------------------ */
echo "guarded run\n";
$accepted = ['taskId' => 'sr_1', 'id' => 'sr_1', 'model' => 'm', 'state' => 'queued', 'estimatedCost' => '0.050000000',
    'createdAt' => '2026-12-12T10:00:00Z'];
$done = ['taskId' => 'sr_1', 'model' => 'm', 'state' => 'succeeded', 'cost' => '0.050000000', 'settled' => true,
    'createdAt' => '2026-12-12T10:00:00Z', 'deadlineAt' => '2099-01-01T00:00:00Z', 'contentState' => 'present',
    'retention' => ['outputsExpireAt' => '2099-01-01T00:00:00Z', 'promptsExpireAt' => '2099-01-01T00:00:00Z', 'source' => 'platform'],
    'output' => ['images' => ['https://cdn.example.com/a.png']]];
$t = new ScriptedTransport([env($usable), bare($accepted, 202), bare($done)]);
$result = (new SparkRayClient(transport: $t, sleeper: $noSleep))->run('m', ['prompt' => 'p'], maxCostUsd: '0.10');
check('run quotes, creates and waits', $result['state'] === 'succeeded' && count($t->calls) === 3);
check('run quotes first, at the job surface', $t->calls[0]['url'] === 'https://api.sparkray.ai/api/v1/jobs/quote');
check('run creates at /v1/tasks with expectedCost = the quoted amountUsd',
    $t->calls[1]['url'] === 'https://api.sparkray.ai/v1/tasks'
    && json_decode((string) $t->calls[1]['body'], true)['expectedCost'] === '0.050000000');
check('run sends an Idempotency-Key on the create', str_starts_with($t->calls[1]['headers']['Idempotency-Key'] ?? '', 'sparkray-'));

foreach ([
    'an unusable quote' => [env(['model' => 'm', 'currency' => 'USD']), SparkRayQuoteUnusableError::class],
    'a zero quote' => [env(['amountUsd' => '0', 'amount' => '0']), SparkRayQuoteUnusableError::class],
    'a quote over the ceiling' => [env($usable + ['maxAmountUsd' => '5.000000000']), SparkRayBudgetExceededError::class],
] as $label => [$response, $class]) {
    $t = new ScriptedTransport([$response]);
    try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->run('m', [], maxCostUsd: '1'); check("$label creates nothing", false); }
    catch (SparkRayError $e) { check("$label creates nothing", $e instanceof $class && count($t->calls) === 1, get_class($e)); }
}
$t = new ScriptedTransport(array_fill(0, 3, envError(503, 503, 'pricing is temporarily unavailable')));
try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->run('m', [], maxCostUsd: '1'); check('pricing unavailable creates nothing', false); }
catch (SparkRayPricingUnavailableError $e) {
    check('pricing unavailable creates nothing', count($t->calls) === 3
        && count(array_filter($t->calls, static fn (array $c): bool => str_contains($c['url'], '/v1/tasks'))) === 0);
}
$t = new ScriptedTransport([env($usable), v1Error(409, 'api_error', 'task_creation_failed', 'review the updated price'), bare($accepted, 202)]);
try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->run('m', [], maxCostUsd: '1'); check('a price change stops the run', false); }
catch (SparkRayPriceChangedError $e) { check('a price change stops the run without resubmitting', count($t->calls) === 2 && $e->status === 409); }
$t = new ScriptedTransport([]);
try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->run('m', [], maxCostUsd: '0'); check('a bad ceiling is refused before any call', false); }
catch (InvalidArgumentException) { check('a bad ceiling is refused before any call', $t->calls === []); }

// A duplicate submit with the same key creates once: the first attempt's outcome is unknown (the
// connection dropped), the retry carries the same key, and the server answers with the original task.
$t = new ScriptedTransport([env($usable), new \SparkRay\SparkRayTransportError('connection reset'), bare($accepted, 202)]);
$created = (new SparkRayClient(transport: $t, sleeper: $noSleep))->run('m', [], maxCostUsd: '1', idempotencyKey: 'order-42', wait: false);
$createCalls = array_values(array_filter($t->calls, static fn (array $c): bool => $c['url'] === 'https://api.sparkray.ai/v1/tasks'));
check('an ambiguous create is retried under the same key and yields the original task',
    $created['taskId'] === 'sr_1' && count($createCalls) === 2
    && $createCalls[0]['headers']['Idempotency-Key'] === 'order-42' && $createCalls[1]['headers']['Idempotency-Key'] === 'order-42'
    && $createCalls[0]['body'] === $createCalls[1]['body']);

/* -- Waiting -------------------------------------------------------------- */
echo "waiting\n";
$failedTask = ['taskId' => 'sr_1', 'model' => 'm', 'state' => 'failed', 'cost' => '0', 'settled' => true,
    'createdAt' => '2026-12-12T10:00:00Z', 'deadlineAt' => '2099-01-01T00:00:00Z', 'errorCode' => 'submission_rejected',
    'errorMessage' => 'rejected before running'];
$t = new ScriptedTransport([env($usable), bare($accepted, 202), bare($failedTask)]);
try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->run('m', [], maxCostUsd: '1'); check('a failed task raises', false); }
catch (SparkRayTaskFailedError $e) {
    check('a failed task raises SparkRayTaskFailedError with its details',
        $e->taskId === 'sr_1' && $e->state === 'failed' && $e->errorCode === 'submission_rejected'
        && $e->errorMessage === 'rejected before running' && $e->settled === true && $e->cost === '0');
}
$t = new ScriptedTransport([bare($failedTask)]);
$returned = (new SparkRayClient(transport: $t, sleeper: $noSleep))->waitForTerminal('sr_1');
check('waitForTerminal returns a failed task unless asked to raise', $returned['state'] === 'failed');

$reviewing = ['taskId' => 'sr_1', 'model' => 'm', 'state' => 'queued', 'cost' => '0.05', 'settled' => false,
    'createdAt' => '2026-12-12T10:00:00Z', 'deadlineAt' => '2099-01-01T00:00:00Z', 'errorCode' => 'review_pending'];
$t = new ScriptedTransport([bare($reviewing), bare($reviewing), bare($done)]);
$final = (new SparkRayClient(transport: $t, sleeper: $noSleep))->waitForTerminal('sr_1', raiseOnFailure: true);
check('review_pending keeps polling and is not a failure', $final['state'] === 'succeeded' && count($t->calls) === 3);

$slept = [];
$runningPast = ['taskId' => 'sr_1', 'model' => 'm', 'state' => 'running', 'cost' => '0.05', 'settled' => false,
    'createdAt' => '2000-01-01T00:00:00Z', 'deadlineAt' => '2000-01-01T00:20:00Z'];
$t = new ScriptedTransport(array_fill(0, 5, bare($runningPast)));
try { (new SparkRayClient(transport: $t, sleeper: $recordSleep))->waitForTerminal('sr_1'); check('the default wait ends at deadlineAt + 60 s', false); }
catch (\SparkRay\SparkRayWaitTimeoutError $e) {
    check('the default wait ends at deadlineAt + 60 s and the error carries the task ID',
        $e->taskId === 'sr_1' && count($t->calls) === 1, 'calls=' . count($t->calls));
}

$slept = [];
$running = $runningPast;
$running['deadlineAt'] = '2099-01-01T00:00:00Z';
$t = new ScriptedTransport([
    bare($running), bare($running), bare($running), bare($running),
    bare($running), bare($running), bare($running), bare($running),
    bare($done),
]);
(new SparkRayClient(transport: $t, sleeper: $recordSleep, randomizer: static fn (): float => 0.5))->waitForTerminal('sr_1');
check('polling stays snappy for first 15 s (2 -> 3 -> 4.5) and backs off progressively to 20 s',
    $slept === [2.0, 3.0, 4.5, 6.75, 10.125, 15.1875, 20.0, 20.0], json_encode($slept));

// Jitter must NOT be flattened to a flat cap at 20 s.
foreach ([[0.0, 15.0], [1.0, 25.0]] as [$randVal, $expectedCap]) {
    $slept = [];
    $t = new ScriptedTransport([
        bare($running), bare($running), bare($running), bare($running),
        bare($running), bare($running), bare($running), bare($done),
    ]);
    (new SparkRayClient(transport: $t, sleeper: $recordSleep, randomizer: static fn (): float => $randVal))->waitForTerminal('sr_1');
    check("jitter at 20 s cap is not flattened (rand=$randVal -> $expectedCap)",
        abs($slept[count($slept) - 1] - $expectedCap) < 1e-6, json_encode($slept));
}

// Zero inner 3x getTask retry amplification during waitForTerminal, plus Retry-After > 60s with positive jitter.
$slept = [];
$t = new ScriptedTransport([
    v1Error(429, 'rate_limit_error', 'rate_limit_exceeded', 'slow down', ['retry-after' => '120']),
    envError(503, 503, 'busy'),
    bare($done),
]);
$final = (new SparkRayClient(transport: $t, sleeper: $recordSleep, maxRetries: 2, randomizer: static fn (): float => 0.5))
    ->waitForTerminal('sr_1', timeoutSeconds: 600.0);
check('waitForTerminal disables inner getTask 3x retries on 429/503',
    $final['state'] === 'succeeded' && count($t->calls) === 3, 'calls=' . count($t->calls));
check('waitForTerminal honours Retry-After: 120 with positive jitter (+0..20%)',
    count($slept) === 2 && abs($slept[0] - 132.0) < 1e-6 && abs($slept[1] - 6.0) < 1e-6, json_encode($slept));

// HTTP-date Retry-After is also honoured with positive jitter inside waitForTerminal.
$slept = [];
$futureDate = gmdate('D, d M Y H:i:s', time() + 90) . ' GMT';
$t = new ScriptedTransport([
    v1Error(429, 'rate_limit_error', 'rate_limit_exceeded', 'slow', ['retry-after' => $futureDate]),
    bare($done),
]);
$final = (new SparkRayClient(transport: $t, sleeper: $recordSleep, maxRetries: 2, randomizer: static fn (): float => 1.0))
    ->waitForTerminal('sr_1', timeoutSeconds: 600.0);
check('waitForTerminal honours HTTP-date Retry-After with positive jitter',
    $final['state'] === 'succeeded' && count($t->calls) === 2 && count($slept) === 1 && $slept[0] >= 100.0 && $slept[0] <= 112.0,
    json_encode($slept));

// Retry-After longer than remaining wait budget stops without violating Retry-After.
$slept = [];
$t = new ScriptedTransport([
    v1Error(429, 'rate_limit_error', 'rate_limit_exceeded', 'slow', ['retry-after' => '120']),
    bare($done),
]);
try {
    (new SparkRayClient(transport: $t, sleeper: $recordSleep, randomizer: static fn (): float => 0.5))
        ->waitForTerminal('sr_budget', timeoutSeconds: 30.0);
    check('Retry-After beyond wait deadline stops cleanly with SparkRayWaitTimeoutError', false);
} catch (\SparkRay\SparkRayWaitTimeoutError $e) {
    check('Retry-After beyond wait deadline stops cleanly with SparkRayWaitTimeoutError',
        $e->taskId === 'sr_budget' && count($t->calls) === 1 && $slept === [],
        'calls=' . count($t->calls) . ' slept=' . json_encode($slept));
}

// Custom caller intervals are strictly honoured, including overriding server hint when intervalSeconds is set.
$slept = [];
$t = new ScriptedTransport([
    bare($running), bare($running), bare($running), bare($running), bare($running), bare($done),
]);
(new SparkRayClient(transport: $t, sleeper: $recordSleep, randomizer: static fn (): float => 0.5))
    ->waitForTerminal('sr_1', timeoutSeconds: 600.0, intervalSeconds: 1.0, maxIntervalSeconds: 3.0);
check('custom intervalSeconds and maxIntervalSeconds are strictly honoured',
    $slept === [1.0, 1.5, 2.25, 3.0, 3.0], json_encode($slept));

$slept = [];
$t = new ScriptedTransport([
    bare($running, 200, ['x-sparkray-poll-after-ms' => '15000']),
    bare($running, 200, ['x-sparkray-poll-after-ms' => '15000']),
    bare($done),
]);
(new SparkRayClient(transport: $t, sleeper: $recordSleep, randomizer: static fn (): float => 0.5))
    ->waitForTerminal('sr_1', timeoutSeconds: 60.0, intervalSeconds: 0.5, maxIntervalSeconds: 0.5);
check('explicit intervalSeconds overrides server poll hint', $slept === [0.5, 0.5], json_encode($slept));

// Explicit maxIntervalSeconds also ignores X-SparkRay-Poll-After-Ms, while 429 Retry-After is STILL obeyed!
$slept = [];
$t = new ScriptedTransport([
    bare($running, 200, ['x-sparkray-poll-after-ms' => '15000']),
    v1Error(429, 'rate_limit_error', 'rate_limit_exceeded', 'slow', ['retry-after' => '10']),
    bare($done),
]);
(new SparkRayClient(transport: $t, sleeper: $recordSleep, randomizer: static fn (): float => 0.5))
    ->waitForTerminal('sr_1', timeoutSeconds: 120.0, maxIntervalSeconds: 4.0);
check('explicit maxIntervalSeconds ignores server poll hint while still obeying Retry-After',
    count($slept) === 2 && abs($slept[0] - 2.0) < 1e-6 && abs($slept[1] - 11.0) < 1e-6, json_encode($slept));

// Transient non-JSON HTML 502/503/504 gateway responses during waitForTerminal are retried cleanly.
$slept = [];
$t = new ScriptedTransport([
    new HttpResponse(502, ['content-type' => 'text/html'], '<html>Bad Gateway</html>'),
    new HttpResponse(503, ['content-type' => 'text/html', 'retry-after' => '12'], '<html>Unavailable</html>'),
    new HttpResponse(504, ['content-type' => 'text/html'], '<html>Gateway Timeout</html>'),
    bare($done),
]);
$final = (new SparkRayClient(transport: $t, sleeper: $recordSleep, maxRetries: 2, randomizer: static fn (): float => 0.5))
    ->waitForTerminal('sr_html', timeoutSeconds: 300.0);
check('HTML 502/503/504 during waitForTerminal are retried and honour Retry-After',
    $final['state'] === 'succeeded' && count($t->calls) === 4
    && count($slept) === 3 && abs($slept[0] - 3.0) < 1e-6 && abs($slept[1] - 13.2) < 1e-6 && abs($slept[2] - 12.0) < 1e-6,
    'calls=' . count($t->calls) . ' slept=' . json_encode($slept));

// Huge numeric Retry-After and X-SparkRay-Poll-After-Ms clamp cleanly without overflow.
$hugeDigits = str_repeat('9', 400);
$parseRetry = new ReflectionMethod(SparkRayClient::class, 'parseRetryAfter');
$parseHint = new ReflectionMethod(SparkRayClient::class, 'parsePollAfterMs');
$hugeRetry = $parseRetry->invoke(null, $hugeDigits);
$hugeHint = $parseHint->invoke(null, $hugeDigits);
check('huge numeric Retry-After and X-SparkRay-Poll-After-Ms clamp without overflow',
    is_float($hugeRetry) && is_finite($hugeRetry) && $hugeRetry === 31536000.0 && $hugeHint === 30.0,
    var_export([$hugeRetry, $hugeHint], true));

// X-SparkRay-Poll-After-Ms hint header is honoured and safely clamped to [0.5s, 30s].
$slept = [];
$t = new ScriptedTransport([
    bare($running, 200, ['x-sparkray-poll-after-ms' => '12000']),
    bare($running, 200, ['x-sparkray-poll-after-ms' => '100']),
    bare($running, 200, ['x-sparkray-poll-after-ms' => '999999']),
    bare($running, 200, ['x-sparkray-poll-after-ms' => 'invalid']),
    bare($done),
]);
(new SparkRayClient(transport: $t, sleeper: $recordSleep, randomizer: static fn (): float => 0.5))
    ->waitForTerminal('sr_1', timeoutSeconds: 600.0);
check('X-SparkRay-Poll-After-Ms hint is honoured and clamped safely',
    count($slept) === 4 && $slept[0] === 12.0 && $slept[1] === 0.5 && $slept[2] === 30.0 && abs($slept[3] - 6.75) < 1e-6,
    json_encode($slept));

// Validation rejects non-positive or inverted custom poll intervals.
foreach ([
    ['intervalSeconds' => 0.0, 'maxIntervalSeconds' => null],
    ['intervalSeconds' => 5.0, 'maxIntervalSeconds' => 2.0],
] as $badIntervals) {
    $t = new ScriptedTransport([]);
    try {
        (new SparkRayClient(transport: $t, sleeper: $noSleep))->waitForTerminal(
            'sr_1',
            intervalSeconds: $badIntervals['intervalSeconds'],
            maxIntervalSeconds: $badIntervals['maxIntervalSeconds'],
        );
        check('invalid poll intervals are refused locally', false);
    } catch (InvalidArgumentException) {
        check('invalid poll intervals are refused locally', $t->calls === []);
    }
}

$t = new ScriptedTransport([envError(503, 503, 'busy'), envError(503, 503, 'busy'), envError(503, 503, 'busy'), bare($done)]);
$final = (new SparkRayClient(transport: $t, sleeper: $noSleep))->waitForTerminal('sr_1', timeoutSeconds: 60.0);
check('transient poll errors are retried inside the wait', $final['state'] === 'succeeded' && count($t->calls) === 4);

/* -- Streamed text -------------------------------------------------------- */
echo "streamed text\n";
/** A `text/event-stream` answer: the given lines, newline-separated, as the server writes them. */
function sse(array $lines, int $status = 200, string $eol = "\n", array $headers = []): HttpResponse
{
    return new HttpResponse($status, $headers + [
        'content-type' => 'text/event-stream; charset=utf-8',
        'x-sparkray-task-id' => 'sr_stream',
        'x-sparkray-model' => 'pub/text-model/chat',
        'x-sparkray-request-id' => 'req_stream',
    ], implode($eol, $lines) . $eol);
}
$chunk = static fn (string $content): string => 'data: ' . json_encode(
    ['id' => 'c1', 'object' => 'chat.completion.chunk', 'choices' => [['index' => 0, 'delta' => ['content' => $content]]]],
    JSON_THROW_ON_ERROR,
);
$roleChunk = 'data: {"id":"c1","object":"chat.completion.chunk","choices":[{"index":0,"delta":{"role":"assistant"}}]}';
$complete = [': keep-alive', '', $roleChunk, '', $chunk('Hel'), '', 'data:' . substr($chunk('lo'), 6), '', 'data: [DONE]', ''];
$streamInput = ['messages' => [['role' => 'user', 'content' => 'hi']]];

$t = new ScriptedTransport([sse($complete)]);
$result = (new SparkRayClient(transport: $t, sleeper: $noSleep))->collectStream('pub/text-model/chat', $streamInput);
check('a complete stream returns the concatenated text', $result->text === 'Hello', $result->text);
check('... every chunk as decoded', count($result->chunks) === 3 && $result->chunks[1]['choices'][0]['delta']['content'] === 'Hel');
check('... and the task, model and request IDs from the headers',
    $result->taskId === 'sr_stream' && $result->model === 'pub/text-model/chat' && $result->requestId === 'req_stream');
check('the stream is one POST to /api/v1/jobs/stream',
    count($t->calls) === 1 && $t->calls[0]['method'] === 'POST' && $t->calls[0]['url'] === 'https://api.sparkray.ai/api/v1/jobs/stream');
check('the stream asks for text/event-stream', ($t->calls[0]['headers']['Accept'] ?? '') === 'text/event-stream');
check('the stream sends exactly model and input',
    json_decode((string) $t->calls[0]['body'], true) === ['model' => 'pub/text-model/chat', 'input' => $streamInput]);
check('no Idempotency-Key unless one is given', !isset($t->calls[0]['headers']['Idempotency-Key']));
check('the stream gets its own, longer timeout', $t->calls[0]['timeout'] === SparkRayClient::STREAM_TIMEOUT_SECONDS);

$t = new ScriptedTransport([sse($complete, eol: "\r\n")]);
$result = (new SparkRayClient(transport: $t, sleeper: $noSleep))->collectStream('m', idempotencyKey: 'chat-42', timeoutSeconds: 12.5);
check('CRLF line endings parse the same', $result->text === 'Hello', $result->text);
check('a given Idempotency-Key and timeout are used', ($t->calls[0]['headers']['Idempotency-Key'] ?? '') === 'chat-42' && $t->calls[0]['timeout'] === 12.5);
check('an empty input is sent as an object', str_contains((string) $t->calls[0]['body'], '"input":{}'), (string) $t->calls[0]['body']);

/** What collectStream throws for these responses, plus how many requests it made. */
function streamFailure(array $responses): array
{
    global $noSleep;
    $t = new ScriptedTransport($responses);
    try {
        (new SparkRayClient(transport: $t, sleeper: $noSleep))->collectStream('m', ['messages' => []]);
    } catch (SparkRayError $e) {
        return [$e, count($t->calls)];
    }

    return [null, count($t->calls)];
}

// Failures before the stream starts are ordinary typed errors, and none is retried.
[$e, $calls] = streamFailure(array_fill(0, 3, envError(402, 40201, 'insufficient balance')));
check('a 402 envelope before the stream is an insufficient-balance error, sent once',
    $e instanceof SparkRayInsufficientBalanceError && $calls === 1, $e === null ? 'nothing thrown' : get_class($e));
[$e, $calls] = streamFailure(array_fill(0, 3, envError(503, 503, 'this model is temporarily unavailable; please retry shortly')));
check('a 503 before the stream is a server error and is never retried', $e instanceof SparkRayServerError && $calls === 1, (string) $calls);
[$e, $calls] = streamFailure(array_fill(0, 3, envError(429, 429, 'rate limited', headers: ['retry-after' => '1'])));
check('a 429 before the stream is never retried', $e instanceof SparkRayRateLimitError && $calls === 1, (string) $calls);
[$e] = streamFailure([envError(403, 403, 'forbidden')]);
check('a plain 403 names the run_models permission', $e instanceof SparkRayPermissionError && str_contains($e->getMessage(), 'run_models'));
[$e] = streamFailure([new HttpResponse(200, ['content-type' => 'application/json'], json_encode(['code' => 40301, 'msg' => 'model not allowed']))]);
check('a JSON error envelope under HTTP 200 becomes its typed error', $e instanceof SparkRayModelNotAllowedError && $e->status === 403);
[$e] = streamFailure([new HttpResponse(502, ['content-type' => 'text/html'], '<html>bad gateway</html>')]);
check('an HTML 502 is a server error, not a parse crash', $e instanceof SparkRayServerError && $e->status === 502);
[$e] = streamFailure([new HttpResponse(200, ['content-type' => 'text/html', 'x-sparkray-task-id' => 'sr_x'], '<html>portal</html>')]);
check('a 2xx that is not an event stream is a stream error',
    $e instanceof \SparkRay\SparkRayStreamError && !$e instanceof \SparkRay\SparkRayStreamInterruptedError
    && str_contains($e->getMessage(), 'text/html') && $e->taskId === 'sr_x');
[$e, $calls] = streamFailure([new \SparkRay\SparkRayTimeoutError('slow'), sse($complete)]);
check('a local timeout propagates and the stream is not resent', $e instanceof \SparkRay\SparkRayTimeoutError && $calls === 1);

// Failures inside the stream keep the text that already arrived.
[$e] = streamFailure([sse([$chunk('Par'), '', 'data: {"error":{"message":"upstream failed","type":"api_error","code":"upstream_error"}}', '', 'data: [DONE]', ''])]);
check('an error object in a data line is a stream error with the partial text',
    $e instanceof \SparkRay\SparkRayStreamError && !$e instanceof \SparkRay\SparkRayStreamInterruptedError
    && $e->getMessage() === 'upstream failed' && $e->partialText === 'Par'
    && $e->errorType === 'api_error' && $e->errorCode === 'upstream_error' && $e->taskId === 'sr_stream');
check('a stream error is never retryable', $e !== null && !$e->isRetryable() && str_contains($e->guidance(), 'second paid request'));
[$e] = streamFailure([sse([$chunk('Par'), '', $chunk('tial'), ''])]);
check('an end without [DONE] is an interrupted stream with the partial text and task ID',
    $e instanceof \SparkRay\SparkRayStreamInterruptedError && $e->partialText === 'Partial' && $e->taskId === 'sr_stream'
    && $e->requestId === 'req_stream', $e === null ? 'nothing thrown' : get_class($e));
[$e] = streamFailure([sse([])]);
check('an empty event stream is interrupted, not a success', $e instanceof \SparkRay\SparkRayStreamInterruptedError && $e->partialText === '');
[$e] = streamFailure([sse([$chunk('ok'), '', 'data: not json', '', 'data: [DONE]', ''])]);
check('a data line that is not JSON is a stream error, not a crash',
    $e instanceof \SparkRay\SparkRayStreamError && !$e instanceof \SparkRay\SparkRayStreamInterruptedError && $e->partialText === 'ok');
check('the stream errors are SparkRayErrors',
    is_subclass_of(\SparkRay\SparkRayStreamInterruptedError::class, \SparkRay\SparkRayStreamError::class)
    && is_subclass_of(\SparkRay\SparkRayStreamError::class, SparkRayError::class));
$t = new ScriptedTransport([]);
try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->collectStream('m', timeoutSeconds: 0.0); check('a non-positive stream timeout is refused', false); }
catch (InvalidArgumentException) { check('a non-positive stream timeout is refused before any call', $t->calls === []); }

// A >8 MiB SSE stream completes without hitting the JSON body ceiling.
$bigChunkText = str_repeat('token ', 2048); // ~12 KiB per SSE event
$bigLines = [];
for ($i = 0; $i < 750; $i++) { // ~9 MiB total SSE payload
    $bigLines[] = $chunk($bigChunkText);
    $bigLines[] = '';
}
$bigLines[] = 'data: [DONE]';
$bigSse = sse($bigLines);
check('test SSE fixture really exceeds 8 MiB', strlen($bigSse->body) > SparkRayClient::MAX_RESPONSE_BYTES,
    'bytes=' . strlen($bigSse->body));
$t = new ScriptedTransport([$bigSse]);
$bigResult = (new SparkRayClient(transport: $t, sleeper: $noSleep))->collectStream('pub/text-model/chat', $streamInput);
check('a >8 MiB SSE stream completes in full without truncation',
    strlen($bigResult->text) === 750 * strlen($bigChunkText) && count($bigResult->chunks) === 750 && $bigResult->taskId === 'sr_stream',
    'len=' . strlen($bigResult->text) . ' chunks=' . count($bigResult->chunks));

// A single SSE line exceeding 8 MiB throws SparkRayStreamError carrying taskId and partialText.
$hugeLine = 'data: {"choices":[{"delta":{"content":"' . str_repeat('a', SparkRayClient::MAX_RESPONSE_BYTES + 64) . '"}}]}';
[$e] = streamFailure([sse([$chunk('BeforeOverflow'), '', $hugeLine, '', 'data: [DONE]'])]);
check('an oversized single SSE line raises SparkRayStreamError with taskId and partialText',
    $e instanceof \SparkRay\SparkRayStreamError && !$e instanceof \SparkRay\SparkRayStreamInterruptedError
    && $e->taskId === 'sr_stream' && $e->partialText === 'BeforeOverflow',
    $e === null ? 'nothing thrown' : get_class($e) . ': ' . $e->getMessage());

// Non-retryable SparkRayTransportError (e.g. response ceiling exceeded) is never retried in request() or waitForTerminal().
$nonRetryable = new \SparkRay\SparkRayTransportError('response body exceeded ceiling', retryable: false);
$t = new ScriptedTransport([$nonRetryable, bare($done)]);
try {
    (new SparkRayClient(transport: $t, sleeper: $noSleep, maxRetries: 2))->getTask('sr_1');
    check('non-retryable transport error is not retried by getTask', false);
} catch (\SparkRay\SparkRayTransportError $e) {
    check('non-retryable transport error is not retried by getTask', count($t->calls) === 1 && !$e->isRetryable());
}
$t = new ScriptedTransport([$nonRetryable, bare($done)]);
try {
    (new SparkRayClient(transport: $t, sleeper: $noSleep, maxRetries: 2))->waitForTerminal('sr_1', timeoutSeconds: 60.0);
    check('non-retryable transport error aborts waitForTerminal immediately', false);
} catch (\SparkRay\SparkRayTransportError $e) {
    check('non-retryable transport error aborts waitForTerminal immediately', count($t->calls) === 1);
}

$t = new ScriptedTransport([
    bare(['object' => 'list', 'data' => [['id' => 'model-1']]]),
    env(['bytes' => 12]), env(['items' => [], 'nextCursor' => 'b']),
    env(['assets' => [['uri' => 'sparkray://a/ast_1']]]),
    env(['prompt' => 'Sunrise', 'costUsd' => '0.001']),
]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
check('model IDs use the bare endpoint', $client->listModelIds()['data'][0]['id'] === 'model-1'
    && $t->calls[0]['url'] === 'https://api.sparkray.ai/v1/models');
check('storage usage', $client->getAssetsUsage()['bytes'] === 12
    && str_ends_with($t->calls[1]['url'], '/api/v1/assets/usage'));
check('entity cursor and kind', $client->listAssetEntities('character', 'a+b', 3)['nextCursor'] === 'b'
    && str_ends_with($t->calls[2]['url'], '/api/v1/assets/entities?kind=character&cursor=a%2Bb&limit=3'));
check('encoded ID and references', $client->getAssetEntity('a/b')['assets'][0]['uri'] === 'sparkray://a/ast_1'
    && str_ends_with($t->calls[3]['url'], '/api/v1/assets/entities/a%2Fb'));
$result = $client->enhancePrompt('sun', 'text-to-image', 'expand', 'anime', 'rewrite-1');
check('paid rewrite payload and replay key', $result['costUsd'] === '0.001'
    && $t->calls[4]['method'] === 'POST' && str_ends_with($t->calls[4]['url'], '/api/v1/prompts/enhance')
    && $t->calls[4]['headers']['Idempotency-Key'] === 'rewrite-1'
    && json_decode($t->calls[4]['body'], true) === [
        'prompt' => 'sun', 'task' => 'text-to-image', 'approach' => 'expand', 'look' => 'anime',
    ]);

/* -- Transport edge cases ------------------------------------------------ */
echo "transport edge cases\n";
$t = new ScriptedTransport([bare(['taskId' => 't', 'state' => 'running'])]);
$client = new SparkRayClient(baseUrl: 'https://example.test/proxy/api/v1///', transport: $t);
$client->getTask('a/b +%?#');
check('a task identifier stays in one segment behind a proxy prefix',
    $t->calls[0]['url'] === 'https://example.test/proxy/v1/tasks/a%2Fb%20%2B%25%3F%23');

$slept = [];
$t = new ScriptedTransport([
    envError(429, 429, 'slow', headers: ['retry-after' => '2']),
    new HttpResponse(502, [], '<html>busy</html>'),
    env(['taskId' => 'next', 'state' => 'queued']),
]);
$client = new SparkRayClient(transport: $t, sleeper: $recordSleep, randomizer: static fn (): float => 0.5);
$task = $client->retryTask('source', expectedCost: '0.050000000');
$keys = array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'] ?? '', $t->calls);
check('retryTask carries one generated key across a 429 and an ambiguous gateway response',
    $task['taskId'] === 'next' && count($keys) === 3 && $keys[0] !== '' && count(array_unique($keys)) === 1);
check('retryTask replays the exact body with the quoted decimal intact',
    count(array_unique(array_column($t->calls, 'body'))) === 1
    && json_decode($t->calls[0]['body'], true) === ['taskId' => 'source', 'expectedCost' => '0.050000000']);
check('the first delay follows Retry-After and the second follows exponential backoff', $slept === [2.2, 1.0]);

$slept = [];
$t = new ScriptedTransport([
    v1Error(429, 'rate_limit_error', 'limit', 'slow down', ['retry-after' => '10']),
    bare(['taskId' => 'should-not-run']),
]);
$client = new SparkRayClient(
    transport: $t, requestTimeoutSeconds: 11.0, sleeper: $recordSleep, randomizer: static fn (): float => 1.0,
);
$rejected = null;
try {
    $client->getTask('t');
} catch (SparkRayRateLimitError $error) {
    $rejected = $error;
}
check('a jittered delay beyond the deadline preserves the rate limit without a second request',
    $rejected?->retryAfterSeconds === 10.0 && $slept === [] && count($t->calls) === 1);

// The fixture above sets the environment variable to a synthetic value.
$marker = (string) getenv('SPARKRAY_API_KEY');
[$e] = failure([v1Error(401, 'auth', 'invalid_key', 'denied Bearer ' . $marker)]);
check('an HTTP refusal redacts echoed authorization and keeps the request ID',
    $e instanceof SparkRayAuthenticationError && $e->requestId === 'req_v1'
    && str_contains($e->getMessage(), 'denied') && !str_contains($e->describe(), $marker));
[$e] = failure([envError(403, 403, 'denied ' . $marker, ['reason' => $marker],
    headers: ['x-request-id' => $marker], withRequestId: false)], '/api/v1/jobs/quote');
check('a job refusal also redacts echoed reason and correlation fields',
    $e instanceof SparkRayPermissionError && !str_contains($e->describe(), $marker));
[$e, $calls] = streamFailure([sse([$chunk('first'), 'data: ' . json_encode([
    'error' => ['message' => 'denied ' . $marker, 'code' => $marker],
], JSON_THROW_ON_ERROR)])]);
check('a stream failure keeps the partial output without echoing the key',
    $e instanceof \SparkRay\SparkRayStreamError && $e->partialText === 'first' && $calls === 1
    && str_contains($e->getMessage(), 'denied') && !str_contains($e->describe(), $marker));
[$e, $calls] = streamFailure([sse([$chunk('partial'), 'data: []', 'data: [DONE]'])]);
check('an empty JSON array cannot complete a partial event stream',
    $e instanceof \SparkRay\SparkRayStreamError && $e->partialText === 'partial' && $calls === 1);
[$e] = failure([new HttpResponse(200, [], ' [] ')]);
check('a bare array cannot be mistaken for a successful task object', $e instanceof SparkRayError);

$failedTask = [
    'taskId' => 't', 'state' => 'failed', 'errorCode' => 'rejected', 'errorMessage' => 'denied ' . $marker,
];
$t = new ScriptedTransport([bare($failedTask)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$taskFailure = null;
try {
    $client->waitForTerminal('t', raiseOnFailure: true);
} catch (SparkRayTaskFailedError $error) {
    $taskFailure = $error;
}
check('a terminal refusal keeps its task ID without exposing the echoed key',
    $taskFailure?->taskId === 't' && !str_contains($taskFailure->describe(), $marker) && count($t->calls) === 1);
check('debugging the client omits the key and transport history', !str_contains(print_r($client, true), $marker));
[$e] = failure([bare(['code' => 200, 'request_id' => $marker])], '/api/v1/jobs/quote');
check('a malformed success envelope redacts its request ID', $e !== null && !str_contains($e->describe(), $marker));
[$e] = streamFailure([new HttpResponse(200, [
    'content-type' => 'text/event-stream', 'x-request-id' => $marker,
], $chunk('partial') . "\n")]);
check('an interrupted stream redacts its request ID in diagnostics',
    $e instanceof \SparkRay\SparkRayStreamInterruptedError && !str_contains($e->describe(), $marker));

$incremental = new class implements \SparkRay\StreamingTransport {
    public int $attempts = 0;

    public function send(string $method, string $url, array $headers, $body, float $timeoutSeconds): HttpResponse
    {
        throw new LogicException('streaming transport must not fall back to buffered reads');
    }

    public function sendStream(
        string $method, string $url, array $headers, $body, float $timeoutSeconds, callable $onChunk,
    ): array {
        $this->attempts++;
        $response = ['content-type' => 'text/event-stream; charset=utf-8', 'x-sparkray-task-id' => 'stream-9'];
        $wire = ": keep-alive\r\ndata: {\"choices\":[{\"delta\":{\"content\":\"\u{2605}\"}}]}\r\n\r\ndata: [DONE]";
        foreach (str_split($wire) as $byte) {
            if (!$onChunk($byte, 200, $response)) {
                break;
            }
        }

        return [200, $response];
    }
};
$result = (new SparkRayClient(transport: $incremental))->collectStream('m');
check('split UTF-8 and CRLF bytes and a final DONE without newline survive incremental delivery',
    $result->text === "\u{2605}" && $result->taskId === 'stream-9' && $incremental->attempts === 1);

echo "\npassed {$passed}, failed {$failed}\n";
exit($failed === 0 ? 0 : 1);
