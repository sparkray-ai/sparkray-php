<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/SparkRayClient.php';

use SparkRay\AssetErrorReason;
use SparkRay\AssetSort;
use SparkRay\AssetSource;
use SparkRay\CurlTransport;
use SparkRay\HttpResponse;
use SparkRay\SparkRayError;
use SparkRay\SparkRayPriceChangedError;
use SparkRay\SparkRayWaitTimeoutError;
use SparkRay\SparkRayAssets;
use SparkRay\SparkRayClient;
use SparkRay\SparkRayTimeoutError;
use SparkRay\SparkRayTransportError;
use SparkRay\SparkRayUploadError;
use SparkRay\SparkRayWebhook;
use SparkRay\SparkRayWebhookError;
use SparkRay\StreamTransport;
use SparkRay\TaskErrorCode;
use SparkRay\TaskState;
use SparkRay\Transport;
use SparkRay\UploadContentType;

$passed = 0;
$failed = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "  ok   $label\n"; }
    else { $failed++; echo "  FAIL $label" . ($detail === '' ? '' : " -- $detail") . "\n"; }
}

/**
 * Every tracked text file in the repository, resolved through git.
 *
 * git is asked rather than glob because it already knows what is published: it skips vendor/, the
 * build output and anything ignored, so the scan cannot be fooled into passing by a directory that
 * happens to be empty on this machine.
 *
 * @return list<string>
 */
function sparkray_tracked_text_files(string $root): array
{
    static $cached = null;
    if ($cached !== null) { return $cached; }

    $output = [];
    $status = 0;
    exec('git -C ' . escapeshellarg($root) . ' ls-files 2>/dev/null', $output, $status);
    if ($status !== 0 || $output === []) {
        // Not a checkout, or git is unavailable. Returning an empty list here would make the scan
        // pass by reading nothing, so say so loudly instead.
        fwrite(STDERR, "sparkray_tracked_text_files: git ls-files returned nothing\n");
        return $cached = [];
    }

    $binary = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'mp4', 'mov', 'ico', 'zip', 'gz', 'bin'];
    $files = [];
    foreach ($output as $relative) {
        $path = $root . '/' . $relative;
        if (!is_file($path)) { continue; }
        if (in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), $binary, true)) { continue; }
        $files[] = $path;
    }

    return $cached = $files;
}

/** Records every call and replays scripted responses. */
final class FakeTransport implements Transport
{
    public array $calls = [];
    /** @var list<HttpResponse|Throwable> */
    private array $queue;

    public function __construct(array $queue) { $this->queue = $queue; }

    public function send(string $method, string $url, array $headers, $body, float $timeoutSeconds): HttpResponse
    {
        $this->calls[] = [
            'method' => $method, 'url' => $url, 'headers' => $headers,
            'body' => is_resource($body) ? '<stream:' . stream_get_contents($body) . '>' : $body,
            'timeout' => $timeoutSeconds,
        ];
        if ($this->queue === []) { throw new RuntimeException("unexpected call $method $url"); }
        $next = array_shift($this->queue);
        if ($next instanceof Throwable) { throw $next; }
        return $next;
    }
    public function drained(): bool { return $this->queue === []; }
}

function envelope(mixed $data, int $code = 200, int $status = 200, array $headers = [], string $msg = 'success'): HttpResponse
{
    return new HttpResponse($status, $headers, json_encode(
        ['code' => $code, 'msg' => $msg, 'data' => $data, 'request_id' => 'req_test'],
        JSON_THROW_ON_ERROR,
    ));
}

function errorEnvelope(int $status, int $code, string $msg, array $headers = []): HttpResponse
{
    return new HttpResponse($status, $headers, json_encode(
        ['code' => $code, 'msg' => $msg, 'request_id' => 'req_err'],
        JSON_THROW_ON_ERROR,
    ));
}

putenv('SPARKRAY_API_KEY=sk-sr-' . str_repeat('a', 48));
$noSleep = static function (float $s): void {};

/* -- 1. Construction and authentication ------------------------------ */
echo "construction and authentication\n";
$t = new FakeTransport([envelope(['total' => 0, 'items' => []])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->listModels();
check('Authorization header is a bearer key', ($t->calls[0]['headers']['Authorization'] ?? '') === 'Bearer sk-sr-' . str_repeat('a', 48));
check('Accept header set', ($t->calls[0]['headers']['Accept'] ?? '') === 'application/json');
check('no Content-Type on GET', !isset($t->calls[0]['headers']['Content-Type']));
check('base URL is /api/v1', $t->calls[0]['url'] === 'https://api.sparkray.ai/api/v1/models');

putenv('SPARKRAY_API_KEY');
unset($_SERVER['SPARKRAY_API_KEY']);
try { new SparkRayClient(transport: new FakeTransport([])); check('missing key throws', false); }
catch (InvalidArgumentException $e) { check('missing key throws', str_contains($e->getMessage(), 'SPARKRAY_API_KEY')); }
$_SERVER['SPARKRAY_API_KEY'] = 'sk-sr-fromserver';
try { new SparkRayClient(transport: new FakeTransport([])); check('falls back to $_SERVER (php-fpm)', true); }
catch (Throwable $e) { check('falls back to $_SERVER (php-fpm)', false, $e->getMessage()); }
unset($_SERVER['SPARKRAY_API_KEY']);
putenv('SPARKRAY_API_KEY=sk-sr-' . str_repeat('a', 48));

/* -- 2. Catalogue ---------------------------------------------------- */
echo "catalogue\n";
$t = new FakeTransport([envelope(['model' => 'x/y/text-to-image'])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->getModel('family/1.0/text-to-image');
check('a model ID is sent as path segments, each encoded on its own',
    $t->calls[0]['url'] === 'https://api.sparkray.ai/api/v1/models/family/1.0/text-to-image',
    $t->calls[0]['url']);
$t = new FakeTransport([envelope(['model' => 'x'])]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->getModel('a b/c?d');
check('each model ID segment is percent-encoded',
    $t->calls[0]['url'] === 'https://api.sparkray.ai/api/v1/models/a%20b/c%3Fd', $t->calls[0]['url']);

$t = new FakeTransport([envelope(['total' => 1, 'items' => []])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->listModels(modality: 'video', task: 'image-to-video', includeSchema: true, includeExamples: false);
check('query params encoded',
    str_contains($t->calls[0]['url'], 'modality=video')
    && str_contains($t->calls[0]['url'], 'task=image-to-video')
    && str_contains($t->calls[0]['url'], 'includeSchema=1')
    && str_contains($t->calls[0]['url'], 'includeExamples=0'),
    $t->calls[0]['url']);

/* -- 3. Quotes ------------------------------------------------------- */
echo "quotes\n";
// Shaped like the contract's TaskQuoteResponse: amounts and quantity are decimal strings, and there
// is no quote ID, no locked price and no expiry.
$quoteData = ['serverTime' => '2026-12-12T10:00:00Z', 'model' => 'm', 'amountUsd' => '0.043200000', 'amount' => '0.043200000',
    'currency' => 'USD', 'unit' => 'image', 'quantity' => '1', 'priceType' => 'estimate'];
$t = new FakeTransport([envelope($quoteData)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$quote = $client->quote('m', ['prompt' => 'p']);
check('quote returns data unwrapped', $quote['amountUsd'] === '0.043200000' && $quote['priceType'] === 'estimate');
check('quote posts to /api/v1/jobs/quote', $t->calls[0]['url'] === 'https://api.sparkray.ai/api/v1/jobs/quote' && $t->calls[0]['method'] === 'POST');
check('quote sends exactly model and input', json_decode($t->calls[0]['body'], true) === ['model' => 'm', 'input' => ['prompt' => 'p']]);
check('quote sends no Idempotency-Key', !isset($t->calls[0]['headers']['Idempotency-Key']));

/* -- 4. Task creation ------------------------------------------------ */
echo "task creation\n";
/** A `/v1/*` success: a bare JSON object, no envelope. */
function bareJson(array $body, int $status = 200): HttpResponse
{
    return new HttpResponse($status, ['x-sparkray-request-id' => 'req_bare'], json_encode($body, JSON_THROW_ON_ERROR));
}
$created = ['taskId' => 'sr_1', 'id' => 'sr_1', 'model' => 'm', 'state' => 'queued', 'estimatedCost' => '0.043200000',
    'createdAt' => '2026-12-12T10:00:00Z'];
$t = new FakeTransport([bareJson($created, 202)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$task = $client->createTask(model: 'm', input: ['prompt' => 'p'], idempotencyKey: 'k-1',
    expectedCost: '0.043200000', webhookUrl: 'https://example.com/hook');
check('HTTP 202 with a top-level taskId is success', $task['taskId'] === 'sr_1');
check('createTask posts to /v1/tasks', $t->calls[0]['method'] === 'POST' && $t->calls[0]['url'] === 'https://api.sparkray.ai/v1/tasks',
    $t->calls[0]['url']);
$sent = json_decode($t->calls[0]['body'], true);
check('body carries model/input/expectedCost/webhookUrl and nothing else',
    $sent === ['model' => 'm', 'input' => ['prompt' => 'p'], 'expectedCost' => '0.043200000', 'webhookUrl' => 'https://example.com/hook'],
    (string) $t->calls[0]['body']);
check('Idempotency-Key header sent', ($t->calls[0]['headers']['Idempotency-Key'] ?? '') === 'k-1');
check('no retention header and no wait parameter any more',
    !isset($t->calls[0]['headers']['X-SparkRay-Retention']) && !str_contains($t->calls[0]['url'], 'wait='));
$t = new FakeTransport([bareJson(['id' => 'sr_2', 'state' => 'queued', 'estimatedCost' => '0.1'], 202)]);
$task = (new SparkRayClient(transport: $t, sleeper: $noSleep))->createTask(model: 'm', callBackUrl: 'https://example.com/old');
check('taskId is filled from id when only id is present', $task['taskId'] === 'sr_2');
check('callBackUrl is sent as webhookUrl', json_decode($t->calls[0]['body'], true)['webhookUrl'] === 'https://example.com/old');
$generated = $t->calls[0]['headers']['Idempotency-Key'] ?? '';
check('a create without a key still sends a generated Idempotency-Key', str_starts_with($generated, 'sparkray-') && strlen($generated) > 20, $generated);

// An empty input must encode as {} rather than [].
$t = new FakeTransport([bareJson($created, 202)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->createTask(model: 'm', input: [], idempotencyKey: 'k-2');
check('empty input encodes as {} not []', str_contains($t->calls[0]['body'], '"input":{}'), $t->calls[0]['body']);

foreach ([
    'an idempotencyKey over 255 characters' => static fn (SparkRayClient $c) => $c->createTask(model: 'm', idempotencyKey: str_repeat('x', 256)),
    'an expectedCost of zero' => static fn (SparkRayClient $c) => $c->createTask(model: 'm', expectedCost: '0'),
    'a malformed expectedCost' => static fn (SparkRayClient $c) => $c->createTask(model: 'm', expectedCost: '1e-3'),
    'two different webhook URLs' => static fn (SparkRayClient $c) => $c->createTask(model: 'm', webhookUrl: 'https://a.example.com', callBackUrl: 'https://b.example.com'),
] as $label => $call) {
    $t = new FakeTransport([]);
    try { $call(new SparkRayClient(transport: $t, sleeper: $noSleep)); check("createTask refuses $label locally", false); }
    catch (InvalidArgumentException) { check("createTask refuses $label locally", $t->calls === []); }
}
$t = new FakeTransport([bareJson($created, 202)]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->createTask(model: 'm', idempotencyKey: str_repeat('x', 255));
check('an idempotencyKey of exactly 255 characters is accepted', count($t->calls) === 1);

// An oversized body is stopped locally.
try {
    (new SparkRayClient(transport: new FakeTransport([]), sleeper: $noSleep))
        ->createTask(model: 'm', input: ['prompt' => str_repeat('x', 2_200_000)], idempotencyKey: 'k');
    check('oversized request rejected locally', false);
} catch (SparkRayError $e) {
    check('oversized request rejected locally', $e->status === 413 && str_contains($e->getMessage(), '2097152'));
}

// Invalid UTF-8 must throw rather than silently send an empty body.
try {
    (new SparkRayClient(transport: new FakeTransport([]), sleeper: $noSleep))
        ->createTask(model: 'm', input: ['prompt' => "\xB1\x31"], idempotencyKey: 'k');
    check('invalid UTF-8 throws instead of sending an empty body', false);
} catch (JsonException $e) { check('invalid UTF-8 throws instead of sending an empty body', true); }

/* -- 5. Retry semantics ---------------------------------------------- */
echo "retry semantics\n";
/** A `/v1/*` failure body. */
function v1Failure(int $status, string $type, string $code, string $message, array $headers = []): HttpResponse
{
    return new HttpResponse($status, $headers, json_encode(['error' => ['message' => $message, 'type' => $type, 'code' => $code, 'param' => null]]));
}
// A 500 on a create is retried under the SAME key: the server returns the original task, never a second one.
$t = new FakeTransport([v1Failure(500, 'api_error', 'task_creation_failed', 'boom'), bareJson($created, 202)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$task = $client->createTask(model: 'm', input: ['a' => 1]);
check('a create retries a 500', $task['taskId'] === 'sr_1' && count($t->calls) === 2);
check('... with the same generated key on both attempts',
    $t->calls[0]['headers']['Idempotency-Key'] === $t->calls[1]['headers']['Idempotency-Key']);
$t = new FakeTransport([new SparkRayTransportError('connection reset'), bareJson($created, 202)]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->createTask(model: 'm', idempotencyKey: 'order-42');
check('a connection reset on a create is retried under the caller\'s key',
    count($t->calls) === 2 && $t->calls[1]['headers']['Idempotency-Key'] === 'order-42');
// Two logical creates never share a key.
$t = new FakeTransport([bareJson($created, 202), bareJson($created, 202)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->createTask(model: 'm');
$client->createTask(model: 'm');
check('two logical creates get two different keys',
    $t->calls[0]['headers']['Idempotency-Key'] !== $t->calls[1]['headers']['Idempotency-Key']);
// Price changed (409): raised at once, never resubmitted.
$t = new FakeTransport([v1Failure(409, 'api_error', 'task_creation_failed', 'review the updated price'), bareJson($created, 202)]);
try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->createTask(model: 'm', expectedCost: '0.04'); check('a price change is raised, not retried', false); }
catch (SparkRayPriceChangedError $e) { check('a price change is raised, not retried', count($t->calls) === 1 && $e->status === 409); }

// A 400 is never retried, not even for a call declared retryable.
$t = new FakeTransport([errorEnvelope(400, 40004, 'change resolution'), envelope([])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
try { $client->listModels(); check('40004 is not retried', false); }
catch (SparkRayError $e) {
    check('40004 is not retried', count($t->calls) === 1);
    check('40004 guidance says change the parameter, do not retry',
        str_contains($e->guidance(), 'Change the parameter') && str_contains($e->guidance(), 'Do not retry'));
    check('business code surfaced', $e->businessCode === 40004 && $e->getCode() === 40004);
    check('request_id surfaced', $e->requestId === 'req_err');
    check('msg surfaced', $e->getMessage() === 'change resolution');
}

// A Retry-After beyond the ceiling is handed straight back.
$t = new FakeTransport([errorEnvelope(429, 429, 'slow down', ['retry-after' => '600']), envelope([])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
try { $client->listModels(); check('Retry-After beyond ceiling is handed back', false); }
catch (SparkRayError $e) {
    check('Retry-After beyond ceiling is handed back', count($t->calls) === 1);
    check('retryAfterSeconds parsed', $e->retryAfterSeconds === 600.0);
}

// A Retry-After within the ceiling is honoured, then retried.
$t = new FakeTransport([errorEnvelope(429, 429, 'slow', ['retry-after' => '2']), envelope(['total' => 0, 'items' => []])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->listModels();
check('Retry-After within ceiling is honoured then retried', count($t->calls) === 2);

// Transport failure on a read.
$t = new FakeTransport([new SparkRayTransportError('net down'), envelope(['total' => 0, 'items' => []])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->listModels();
check('transport error retried on a retryable call', count($t->calls) === 2);

// Malformed JSON.
$t = new FakeTransport([new HttpResponse(200, [], '<html>gateway</html>')]);
try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->getTask('sr_1'); check('non-JSON body raises', false); }
catch (SparkRayError $e) { check('non-JSON body raises', str_contains($e->getMessage(), 'not a JSON object')); }

// HTTP 200 with a business code other than 200.
$t = new FakeTransport([new HttpResponse(200, [], json_encode(['code' => 40301, 'msg' => 'nope', 'request_id' => 'r']))]);
try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->getBalance(); check('HTTP 200 with code!=200 raises', false); }
catch (SparkRayError $e) { check('HTTP 200 with code!=200 raises', $e->businessCode === 40301 && $e->status === 403); }

/* -- 6. Polling ------------------------------------------------------ */
echo "polling\n";
$running = ['taskId' => 't', 'model' => 'm', 'state' => 'running', 'cost' => '0.04', 'settled' => false, 'createdAt' => 'x'];
$succeeded = ['taskId' => 't', 'model' => 'm', 'state' => 'succeeded', 'cost' => '0.04', 'settled' => true,
    'createdAt' => 'x', 'output' => ['assets' => [['key' => 'a', 'url' => 'https://cdn/x.png', 'mime' => 'image/png']]]];
$pending = $succeeded; $pending['output']['assets'][0] = ['key' => 'a', 'pending' => true];

$t = new FakeTransport([bareJson($running), bareJson($running), bareJson($succeeded)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$seen = [];
$final = $client->waitForTerminal('t', onUpdate: function (array $task) use (&$seen): void { $seen[] = $task['state']; });
check('waitForTerminal polls GET /v1/tasks/{id} to a terminal state',
    $final['state'] === 'succeeded' && count($t->calls) === 3 && $t->calls[0]['url'] === 'https://api.sparkray.ai/v1/tasks/t');
check('onUpdate fires per poll', $seen === ['running', 'running', 'succeeded']);

$t = new FakeTransport([bareJson($pending), bareJson($succeeded)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$final = $client->waitForTerminal('t');
check('succeeded-with-pending-assets keeps polling', count($t->calls) === 2 && SparkRayClient::readyAssets($final) !== []);

$t = new FakeTransport(array_fill(0, 200, bareJson($running)));
$realSleep = static function (float $s): void { usleep(20000); };
$client = new SparkRayClient(transport: $t, sleeper: $realSleep);
try { $client->waitForTerminal('t', timeoutSeconds: 0.05); check('wait timeout raises SparkRayWaitTimeoutError', false); }
catch (SparkRayWaitTimeoutError $e) {
    check('wait timeout raises SparkRayWaitTimeoutError carrying the task ID', $e->taskId === 't');
    check('wait timeout message says remote state is unknown', str_contains($e->getMessage(), 'remote state is')
        && str_contains($e->getMessage(), 'never resubmit'));
    check('SparkRayWaitTimeoutError is a SparkRayTimeoutError and a SparkRayError', $e instanceof SparkRayTimeoutError && $e instanceof SparkRayError);
}

$t = new FakeTransport([bareJson(['taskId' => 't', 'state' => 'teleported', 'model' => 'm', 'cost' => '0', 'settled' => false, 'createdAt' => 'x'])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
try { $client->waitForTerminal('t'); check('unknown state is not treated as terminal', false); }
catch (SparkRayError $e) { check('unknown state is not treated as terminal', str_contains($e->getMessage(), 'unknown task state')); }

/* ── 7. retry / purge ──────────────────────────────────────────── */
echo "retry / purge\n";
$t = new FakeTransport([envelope(['taskId' => 'sr_2', 'sourceTaskId' => 'sr_1', 'state' => 'queued', 'estimatedCost' => '0.04'])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$r = $client->retryTask('sr_1', 'k', expectedCost: '0.04');
check('retryTask returns sourceTaskId', $r['sourceTaskId'] === 'sr_1' && $r['taskId'] === 'sr_2');
check('retryTask posts taskId and expectedCost to /api/v1/jobs/retry',
    json_decode($t->calls[0]['body'], true) === ['taskId' => 'sr_1', 'expectedCost' => '0.04']
    && $t->calls[0]['url'] === 'https://api.sparkray.ai/api/v1/jobs/retry');
check('retryTask sends the given Idempotency-Key', ($t->calls[0]['headers']['Idempotency-Key'] ?? '') === 'k');
$t = new FakeTransport([errorEnvelope(503, 503, 'busy'), envelope(['taskId' => 'sr_3', 'sourceTaskId' => 'sr_1', 'state' => 'queued', 'estimatedCost' => '0.04'])]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->retryTask('sr_1');
check('retryTask without a key generates one and retries under it',
    count($t->calls) === 2 && str_starts_with($t->calls[0]['headers']['Idempotency-Key'] ?? '', 'sparkray-')
    && $t->calls[0]['headers']['Idempotency-Key'] === $t->calls[1]['headers']['Idempotency-Key']);

$purged = ['taskId' => 't', 'contentState' => 'purged', 'contentRemovedBy' => 'user', 'purgedAt' => '2026-12-12T10:00:00Z',
    'billingRetained' => true, 'mediaDeletionPending' => false];
$t = new FakeTransport([v1Failure(503, 'api_error', 'purge_failed', 'try again'), bareJson($purged)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$p = $client->purgeTask('t');
check('purge is DELETE /v1/tasks/{id}/content', $t->calls[0]['method'] === 'DELETE'
    && $t->calls[0]['url'] === 'https://api.sparkray.ai/v1/tasks/t/content' && $t->calls[0]['body'] === null);
check('purge retries without any Idempotency-Key', count($t->calls) === 2 && !isset($t->calls[0]['headers']['Idempotency-Key']));
check('purge reports billingRetained', $p['billingRetained'] === true && $p['contentState'] === 'purged');
check('there is no cancel method', !method_exists(SparkRayClient::class, 'cancelTask') && !method_exists(SparkRayClient::class, 'cancel'));

/* -- 8. The three upload steps --------------------------------------- */
echo "upload steps\n";
$tmp = tempnam(sys_get_temp_dir(), 'sparkray') . '.png';
file_put_contents($tmp, str_repeat("\x89PNG", 10));
$bytes = filesize($tmp);
$ticket = ['fileId' => 'fil_abc', 'key' => 'sparkray://f/fil_abc', 'uploadUrl' => 'https://storage.example/obj?sig=1',
    'method' => 'PUT', 'headers' => ['Content-Type' => 'image/png', 'x-amz-meta-owner' => 'acct_1'],
    'expiresAt' => 'x', 'maxBytes' => 10485760];
$commit = ['fileId' => 'fil_abc', 'status' => 'ready', 'bytes' => $bytes, 'contentType' => 'image/png',
    'sha256' => str_repeat('a', 64), 'uri' => 'sparkray://f/fil_abc', 'expiresAt' => 'x'];
$t = new FakeTransport([envelope($ticket), new HttpResponse(200, [], ''), envelope($commit)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$file = $client->uploadFile($tmp);
check('uploadFile returns the sparkray:// URI', $file['uri'] === 'sparkray://f/fil_abc');
check('step 1 posts contentType + exact bytes',
    json_decode($t->calls[0]['body'], true) === ['contentType' => 'image/png', 'bytes' => $bytes]);
check('step 2 PUTs to the signed URL', $t->calls[1]['method'] === 'PUT' && $t->calls[1]['url'] === 'https://storage.example/obj?sig=1');
check('step 2 forwards every ticket header verbatim',
    $t->calls[1]['headers'] === ['Content-Type' => 'image/png', 'x-amz-meta-owner' => 'acct_1'],
    json_encode($t->calls[1]['headers']));
check('step 2 sends NO Authorization header', !isset($t->calls[1]['headers']['Authorization']));
check('step 2 streams the file', $t->calls[1]['body'] === '<stream:' . str_repeat("\x89PNG", 10) . '>');
check('step 2 uses the long upload timeout', $t->calls[1]['timeout'] === 600.0);
check('step 3 commits by fileId', $t->calls[2]['url'] === 'https://api.sparkray.ai/api/v1/files/fil_abc/commit');
check('step 3 sends no body', $t->calls[2]['body'] === null);

// A failed PUT is not retried.
$t = new FakeTransport([envelope($ticket), new HttpResponse(403, [], '<Error>SignatureDoesNotMatch</Error>')]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
try { $client->uploadFile($tmp); check('failed PUT raises SparkRayUploadError and is not retried', false); }
catch (SparkRayUploadError $e) {
    check('failed PUT raises SparkRayUploadError and is not retried', count($t->calls) === 2 && $e->status === 403);
    check('storage body is not leaked into the message', !str_contains($e->getMessage(), 'SignatureDoesNotMatch'));
}

// Over the ticket's maxBytes.
$smallTicket = $ticket; $smallTicket['maxBytes'] = 4;
$t = new FakeTransport([envelope($smallTicket)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
try { $client->uploadFile($tmp); check('oversize vs ticket maxBytes rejected before PUT', false); }
catch (SparkRayUploadError $e) { check('oversize vs ticket maxBytes rejected before PUT', count($t->calls) === 1); }

// uploadBytes
$t = new FakeTransport([envelope($ticket), new HttpResponse(200, [], ''), envelope($commit)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->uploadBytes('abcd', UploadContentType::Png);
check('uploadBytes sends the in-memory body', $t->calls[1]['body'] === 'abcd');

// The local size gate.
try {
    (new SparkRayClient(transport: new FakeTransport([]), sleeper: $noSleep))
        ->createUploadUrl(UploadContentType::Png, 11 * 1024 * 1024);
    check('image over 10 MiB rejected locally', false);
} catch (SparkRayUploadError $e) { check('image over 10 MiB rejected locally', $e->status === 413); }
check('video ceiling is 90 MiB', UploadContentType::Mp4->maxBytes() === 94371840);
check('contentType inferred from extension', UploadContentType::forPath('/a/b/c.MP4') === UploadContentType::Mp4);
try { UploadContentType::forPath('/a/b/c.mov'); check('unknown extension rejected', false); }
catch (InvalidArgumentException $e) { check('unknown extension rejected', str_contains($e->getMessage(), 'mp4')); }
unlink($tmp);

// Reference documents. Without these cases there is no way to upload one at all: createUploadUrl
// takes the enum, not a free string.
// forPath throws on an unknown extension; caught here so a missing mapping fails one check instead
// of ending the suite.
$inferred = static function (string $path): ?UploadContentType {
    try { return UploadContentType::forPath($path); } catch (InvalidArgumentException) { return null; }
};
check('PDF inferred from extension', $inferred('/a/brief.PDF') === UploadContentType::Pdf);
foreach (['a.doc' => 'application/msword', 'a.docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
          'a.xls' => 'application/vnd.ms-excel', 'a.xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
          'a.ppt' => 'application/vnd.ms-powerpoint', 'a.pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
          'a.key' => 'application/vnd.apple.keynote', 'a.pages' => 'application/vnd.apple.pages',
          'a.numbers' => 'application/vnd.apple.numbers', 'a.txt' => 'text/plain',
          'a.md' => 'text/markdown'] as $documentPath => $expectedType) {
    check("$documentPath inferred as $expectedType", $inferred($documentPath)?->value === $expectedType);
}
check('documents are documents, media is not',
    UploadContentType::Pdf->isDocument() && UploadContentType::Markdown->isDocument()
    && !UploadContentType::Png->isDocument() && !UploadContentType::Mp4->isDocument()
    && !UploadContentType::Wav->isDocument());
check('a document gets the 90 MiB ceiling, not the image one', UploadContentType::Pdf->maxBytes() === 94371840);
$docTicket = ['fileId' => 'fil_doc', 'key' => 'sparkray://f/fil_doc', 'uploadUrl' => 'https://storage.example/doc?sig=1',
    'method' => 'PUT', 'headers' => ['Content-Type' => 'application/pdf'], 'expiresAt' => 'x', 'maxBytes' => 94371840];
$t = new FakeTransport([envelope($docTicket)]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->createUploadUrl(UploadContentType::Pdf, 20 * 1024 * 1024);
check('a 20 MiB PDF is not refused locally and is declared as application/pdf',
    json_decode($t->calls[0]['body'], true) === ['contentType' => 'application/pdf', 'bytes' => 20 * 1024 * 1024]);

// The contract does not restrict the upload type, so neither does the client: a type outside the
// enum is sent as given.
$pinnedUpload = (string) file_get_contents(__DIR__ . '/../contracts/openapi.yaml');
$uploadAnchor = strpos($pinnedUpload, '    UploadURLRequest:');
check('the pinned contract carries no upload type enum',
    $uploadAnchor !== false && preg_match('/contentType:[^\n]*\n(?:\s{10,}[^\n]*\n)*?\s*enum:/', substr($pinnedUpload, $uploadAnchor, 600)) !== 1);
$t = new FakeTransport([envelope($docTicket)]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->createUploadUrl('image/avif', 1024);
check('a media type outside the enum is sent as given',
    json_decode($t->calls[0]['body'], true) === ['contentType' => 'image/avif', 'bytes' => 1024]);
check('a blank media type is refused locally',
    refusedLocallyUpload(static fn (SparkRayClient $c) => $c->createUploadUrl(' ', 10)));

/** Whether $call throws InvalidArgumentException without sending anything. */
function refusedLocallyUpload(callable $call): bool
{
    global $noSleep;
    $t = new FakeTransport([]);
    try { $call(new SparkRayClient(transport: $t, sleeper: $noSleep)); }
    catch (InvalidArgumentException) { return $t->calls === []; }
    catch (Throwable) { return false; }

    return false;
}

/* ── 9. download-url ───────────────────────────────────────────── */
echo "download-url\n";
$t = new FakeTransport([envelope(['key' => 'a', 'url' => 'https://cdn/x?sig=2', 'expiresAt' => 'x'])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$d = $client->createDownloadUrl('t', 'a');
check('createDownloadUrl posts taskId + key', json_decode($t->calls[0]['body'], true) === ['taskId' => 't', 'key' => 'a']);
check('createDownloadUrl returns a url', $d['url'] === 'https://cdn/x?sig=2');
$t = new FakeTransport([envelope(['key' => 'a', 'url' => 'u', 'expiresAt' => 'x'])]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->createDownloadUrl('t');
check('key omitted when not given', json_decode($t->calls[0]['body'], true) === ['taskId' => 't']);

/* -- 10. An output is not always a file ------------------------------ */
echo "outputs\n";
$textOnly = ['taskId' => 't', 'state' => 'succeeded', 'output' => ['text' => 'transcribed lyrics']];
check('outputText reads text', SparkRayClient::outputText($textOnly) === 'transcribed lyrics');
check('outputAssets is [] when there is no assets key', SparkRayClient::outputAssets($textOnly) === []);
check('readyAssets is [] when there is no assets key', SparkRayClient::readyAssets($textOnly) === []);
check('outputText null when absent', SparkRayClient::outputText($succeeded) === null);
// An empty string means "the field is there and it is empty", which is not the same as "the field
// is absent". The other clients all return the empty string as-is; folding the two into null would
// make a task that handed in a blank look like one that produced a file.
check('outputText keeps an empty string as an empty string',
    SparkRayClient::outputText(['output' => ['text' => '']]) === '');
check('outputText is null only when the field is absent or not a string',
    SparkRayClient::outputText(['output' => ['text' => 123]]) === null
    && SparkRayClient::outputText(['output' => []]) === null);
check('no output key at all is safe', SparkRayClient::outputAssets(['taskId' => 't']) === [] && SparkRayClient::outputText(['taskId' => 't']) === null);
$mixed = ['state' => 'succeeded', 'output' => ['assets' => [
    ['key' => 'a', 'url' => 'https://cdn/1'], ['key' => 'b', 'pending' => true], ['key' => 'c', 'unavailable' => true],
]]];
check('readyAssets filters pending and unavailable', count(SparkRayClient::readyAssets($mixed)) === 1);
check('outputAssets keeps all three', count(SparkRayClient::outputAssets($mixed)) === 3);

/* -- 11. Enums ------------------------------------------------------- */
echo "enums\n";
check('terminal states', TaskState::Succeeded->isTerminal() && TaskState::Failed->isTerminal()
    && TaskState::Canceled->isTerminal() && TaskState::Expired->isTerminal());
check('active states', !TaskState::Queued->isTerminal() && !TaskState::Running->isTerminal());
check('unknown errorCode folds into upstream_failed',
    TaskErrorCode::fromTask(['errorCode' => 'brand_new_code']) === TaskErrorCode::UpstreamFailed);
check('known errorCode maps', TaskErrorCode::fromTask(['errorCode' => 'content_rejected']) === TaskErrorCode::ContentRejected);
check('absent errorCode is null', TaskErrorCode::fromTask(['state' => 'succeeded']) === null);
check('content_rejected is not worth retrying', !TaskErrorCode::ContentRejected->isWorthRetrying());
check('upstream_unavailable is worth retrying', TaskErrorCode::UpstreamUnavailable->isWorthRetrying());

/* -- 12. USD string comparison --------------------------------------- */
echo "USD\n";
check('compareUsd equal', SparkRayClient::compareUsd('0.0432', '0.04320') === 0);
check('compareUsd nine decimals', SparkRayClient::compareUsd('0.000000001', '0.000000002') === -1);
check('compareUsd magnitude', SparkRayClient::compareUsd('10.0', '9.99') === 1);
check('compareUsd negative', SparkRayClient::compareUsd('-1.5', '0.5') === -1);
check('compareUsd zero forms', SparkRayClient::compareUsd('0', '0.000') === 0);
check('compareUsd survives float-lossy values', SparkRayClient::compareUsd('0.1', '0.3') === -1);

/* ── 13. Webhook ───────────────────────────────────────────────── */
echo "Webhook\n";
$secret = 'whsec_test_key';
$now = 1_758_000_000;
$ts = (string) $now;
// A task delivery shaped like the contract's body, as the bytes the sender's encoder wrote them.
$taskBody = '{"event":"task.succeeded","taskId":"sr_9","model":"m","state":"succeeded","settled":true,'
    . '"cost":"0.040000000","createdAt":"2026-12-12T10:00:00Z","completedAt":"2026-12-12T10:01:00Z",'
    . '"output":{"images":["https://cdn.example.com/a.png?x=1&y=2"]}}';
$sig = SparkRayWebhook::computeSignature($ts, $taskBody, $secret);
$sign = static fn (string $body, string $key = 'whsec_test_key', ?string $at = null): string
    => SparkRayWebhook::computeSignature($at ?? $ts, $body, $key);

/** The reason a verification was refused with, or 'accepted'. */
function webhookRefusal(callable $verify): string
{
    try {
        $verify();

        return 'accepted';
    } catch (SparkRayWebhookError $e) {
        return $e->reason;
    }
}

// The scheme itself, spelled out independently of computeSignature.
check('the signature is v1= and the lower-case hex HMAC-SHA256 of "<timestamp>.<raw body>"',
    $sig === 'v1=' . hash_hmac('sha256', $ts . '.' . $taskBody, $secret), $sig);
check('the signature is v1= and 64 lower-case hex digits', preg_match('/^v1=[0-9a-f]{64}$/', $sig) === 1, $sig);
check('the header names are the contract\'s',
    SparkRayWebhook::SIGNATURE_HEADER === 'X-SparkRay-Signature'
    && SparkRayWebhook::PREVIOUS_SIGNATURE_HEADER === 'X-SparkRay-Previous-Signature'
    && SparkRayWebhook::TIMESTAMP_HEADER === 'X-SparkRay-Timestamp'
    && SparkRayWebhook::DELIVERY_HEADER === 'X-SparkRay-Delivery'
    && SparkRayWebhook::EVENT_HEADER === 'X-SparkRay-Event');
check('the events are the contract\'s',
    SparkRayWebhook::EVENT_TASK_SUCCEEDED === 'task.succeeded' && SparkRayWebhook::EVENT_TASK_FAILED === 'task.failed'
    && SparkRayWebhook::EVENT_TEST === 'webhook.test');
check('the default tolerance is 300 s', SparkRayWebhook::DEFAULT_TOLERANCE_SECONDS === 300);
check('the payload-version concept is gone',
    !defined(SparkRayWebhook::class . '::PAYLOAD_VERSION_HEADER') && !property_exists('SparkRay\\VerifiedWebhook', 'payloadVersion'));

// Valid.
$v = SparkRayWebhook::verify($taskBody, $ts, $sig, $secret, now: $now, deliveryId: 'dlv_1');
check('a valid delivery verifies', $v->event === 'task.succeeded' && $v->taskId === 'sr_9' && $v->timestamp === $now);
check('the delivery ID is kept for deduplication', $v->deliveryId === 'dlv_1');
check('state() reads the reported state', $v->state() === TaskState::Succeeded);
check('a task delivery is not a test', !$v->isTest());
check('the payload is passed through as delivered', $v->payload === json_decode($taskBody, true));
$failedBody = '{"event":"task.failed","taskId":"sr_8","model":"m","state":"expired","settled":true,"cost":"0",'
    . '"createdAt":"2026-12-12T10:00:00Z","errorCode":"timeout"}';
$v = SparkRayWebhook::verify($failedBody, $ts, $sign($failedBody), $secret, now: $now);
check('task.failed reports which terminal state it covers',
    $v->event === SparkRayWebhook::EVENT_TASK_FAILED && $v->state() === TaskState::Expired);

// Previous signature only: during a rotation, the receiver may still hold the old secret.
$v = SparkRayWebhook::verify($taskBody, $ts, $sign($taskBody, 'whsec_new_key'), 'whsec_old_key',
    previousSignature: $sign($taskBody, 'whsec_old_key'), now: $now);
check('a delivery matching only the previous signature is accepted', $v->taskId === 'sr_9');
check('a delivery matching only the current signature is accepted', webhookRefusal(
    fn () => SparkRayWebhook::verify($taskBody, $ts, $sig, $secret, previousSignature: $sign($taskBody, 'whsec_old_key'), now: $now),
) === 'accepted');
check('a delivery matching neither header is refused', webhookRefusal(
    fn () => SparkRayWebhook::verify($taskBody, $ts, $sign($taskBody, 'a'), $secret, previousSignature: $sign($taskBody, 'b'), now: $now),
) === 'invalid_signature');

// Wrong signature.
check('a signature made with another secret is refused', webhookRefusal(
    fn () => SparkRayWebhook::verify($taskBody, $ts, $sign($taskBody, 'other'), $secret, now: $now),
) === 'invalid_signature');
check('the wrong secret on our side is refused', webhookRefusal(
    fn () => SparkRayWebhook::verify($taskBody, $ts, $sig, 'other', now: $now),
) === 'invalid_signature');
check('a signature does not carry over to another timestamp', webhookRefusal(
    fn () => SparkRayWebhook::verify($taskBody, (string) ($now + 1), $sig, $secret, now: $now),
) === 'invalid_signature');

// Stale timestamp: 300 s either way is the edge.
foreach ([[-301, 'stale_timestamp'], [-300, 'accepted'], [300, 'accepted'], [301, 'stale_timestamp'], [-4000, 'stale_timestamp']] as [$offset, $expected]) {
    $at = (string) ($now + $offset);
    check("a timestamp {$offset} s from now is $expected", webhookRefusal(
        fn () => SparkRayWebhook::verify($taskBody, $at, $sign($taskBody, 'whsec_test_key', $at), $secret, now: $now),
    ) === $expected);
}
$at = (string) ($now - 4000);
check('a wider tolerance accepts an older delivery', webhookRefusal(
    fn () => SparkRayWebhook::verify($taskBody, $at, $sign($taskBody, 'whsec_test_key', $at), $secret, toleranceSeconds: 5000, now: $now),
) === 'accepted');
try {
    SparkRayWebhook::verify($taskBody, $ts, $sig, $secret, toleranceSeconds: -1, now: $now);
    check('a negative tolerance is refused as a programming error', false);
} catch (InvalidArgumentException) {
    check('a negative tolerance is refused as a programming error', true);
}

// Missing header: verifyRequest reads the X-SparkRay-* headers from $_SERVER.
$server = [
    'HTTP_X_SPARKRAY_SIGNATURE' => $sig,
    'HTTP_X_SPARKRAY_TIMESTAMP' => $ts,
    'HTTP_X_SPARKRAY_DELIVERY' => 'dlv_2',
    'HTTP_X_SPARKRAY_EVENT' => 'task.succeeded',
];
$v = SparkRayWebhook::verifyRequest($secret, $server, $taskBody, now: $now);
check('verifyRequest reads the X-SparkRay-* headers from $_SERVER', $v->taskId === 'sr_9' && $v->deliveryId === 'dlv_2');
$rotating = $server;
$rotating['HTTP_X_SPARKRAY_SIGNATURE'] = $sign($taskBody, 'whsec_new_key');
$rotating['HTTP_X_SPARKRAY_PREVIOUS_SIGNATURE'] = $sig;
check('verifyRequest reads X-SparkRay-Previous-Signature', webhookRefusal(
    fn () => SparkRayWebhook::verifyRequest($secret, $rotating, $taskBody, now: $now),
) === 'accepted');
foreach (['HTTP_X_SPARKRAY_SIGNATURE', 'HTTP_X_SPARKRAY_TIMESTAMP'] as $missing) {
    $partial = $server;
    unset($partial[$missing]);
    check("a delivery without $missing is refused", webhookRefusal(
        fn () => SparkRayWebhook::verifyRequest($secret, $partial, $taskBody, now: $now),
    ) === 'missing_header');
}
$onlyPrevious = $server;
unset($onlyPrevious['HTTP_X_SPARKRAY_SIGNATURE']);
$onlyPrevious['HTTP_X_SPARKRAY_PREVIOUS_SIGNATURE'] = $sig;
check('a previous signature without the current header is refused', webhookRefusal(
    fn () => SparkRayWebhook::verifyRequest($secret, $onlyPrevious, $taskBody, now: $now),
) === 'missing_header');

// Malformed header.
$hex = substr($sig, 3);
foreach (['sha256=' . $hex, $hex, 'v1=xyz', 'v1=' . substr($hex, 1), 'v2=' . $hex, 'v1=' . $hex . 'aa', ' '] as $malformed) {
    check('a malformed signature header is refused: ' . json_encode($malformed), webhookRefusal(
        fn () => SparkRayWebhook::verify($taskBody, $ts, $malformed, $secret, now: $now),
    ) === 'malformed_signature');
}
check('upper-case hex is accepted', webhookRefusal(
    fn () => SparkRayWebhook::verify($taskBody, $ts, 'v1=' . strtoupper($hex), $secret, now: $now),
) === 'accepted');
check('surrounding whitespace in the headers is tolerated', webhookRefusal(
    fn () => SparkRayWebhook::verify($taskBody, " $ts ", "  $sig  ", $secret, now: $now),
) === 'accepted');
foreach (['not-a-number', '', '-5', '1.5', '17580000000000'] as $badTimestamp) {
    check('timestamp ' . json_encode($badTimestamp) . ' is refused', webhookRefusal(
        fn () => SparkRayWebhook::verify($taskBody, $badTimestamp, $sig, $secret, now: $now),
    ) === 'invalid_timestamp');
}

// Raw-body sensitivity: the most common PHP mistake is verifying a re-encoded copy. Re-encoding in
// PHP escapes "/" as "\/", so the bytes change and the signature stops matching.
$reencoded = json_encode(json_decode($taskBody, true));
check('re-encoding really does change the bytes', $reencoded !== $taskBody);
check('a re-encoded body is refused', webhookRefusal(
    fn () => SparkRayWebhook::verify((string) $reencoded, $ts, $sig, $secret, now: $now),
) === 'invalid_signature');
check('one changed byte is refused', webhookRefusal(
    fn () => SparkRayWebhook::verify(str_replace('"sr_9"', '"sr_7"', $taskBody), $ts, $sig, $secret, now: $now),
) === 'invalid_signature');
check('a trailing newline is refused', webhookRefusal(
    fn () => SparkRayWebhook::verify($taskBody . "\n", $ts, $sig, $secret, now: $now),
) === 'invalid_signature');

// Test event.
$testBody = '{"event":"webhook.test","test":true,"version":1}';
$v = SparkRayWebhook::verify($testBody, $ts, $sign($testBody), $secret, now: $now);
check('the webhook.test delivery verifies', $v->isTest() && $v->event === 'webhook.test' && $v->taskId === null);
check('the test delivery has no task state', $v->state() === null);
check('the test body is passed through as delivered', $v->payload === ['event' => 'webhook.test', 'test' => true, 'version' => 1]);

// Bodies that are signed but unusable, and the remaining guards.
foreach ([
    'a body that is not JSON' => ['not json', 'invalid_json'],
    'a JSON array' => ['[1,2,3]', 'invalid_json'],
    'a body without an event' => ['{"taskId":"sr_1","state":"succeeded"}', 'invalid_payload'],
    'a task event without a taskId' => ['{"event":"task.succeeded","state":"succeeded"}', 'invalid_payload'],
] as $label => [$body, $expected]) {
    check("$label is refused as $expected", webhookRefusal(
        fn () => SparkRayWebhook::verify($body, $ts, $sign($body), $secret, now: $now),
    ) === $expected);
}
$noEventBody = '{"taskId":"sr_1","state":"succeeded"}';
$v = SparkRayWebhook::verify($noEventBody, $ts, $sign($noEventBody), $secret, now: $now, event: 'task.succeeded');
check('the X-SparkRay-Event header fills in an event the body lacks', $v->event === 'task.succeeded');
check('a blank secret is refused', webhookRefusal(
    fn () => SparkRayWebhook::verify($taskBody, $ts, $sig, '  ', now: $now),
) === 'invalid_secret');
check('an oversized body is refused before any HMAC', webhookRefusal(
    fn () => SparkRayWebhook::verify(str_repeat('x', 2_000_000), $ts, $sig, $secret, now: $now),
) === 'body_too_large');

/* -- 13.5 Account, usage and task history ---------------------------- */
echo "account and history\n";
$balanceData = ['balance' => '12.340000000', 'available' => '12.340000000', 'held' => '0.043200000', 'currency' => 'USD'];
$t = new FakeTransport([envelope($balanceData)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$balance = $client->getBalance();
check('getBalance reads GET /api/v1/chat/credit',
    $t->calls[0]['method'] === 'GET' && $t->calls[0]['url'] === 'https://api.sparkray.ai/api/v1/chat/credit',
    $t->calls[0]['url']);
check('getBalance unwraps the envelope data', $balance['available'] === '12.340000000' && $balance['currency'] === 'USD');
check('getBalance sends no body', $t->calls[0]['body'] === null);

$usageData = ['from' => '2026-09-01', 'to' => '2026-09-08', 'timeZone' => 'UTC', 'totalCalls' => 12,
    'totalSpend' => '1.234000000', 'pendingCalls' => 0, 'heldUsd' => '0', 'days' => [], 'models' => [], 'origins' => [], 'keys' => []];
$t = new FakeTransport([envelope($usageData)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$usage = $client->getUsage('2026-09-01', '2026-09-08', model: 'm/a');
check('getUsage encodes from/to/model',
    str_contains($t->calls[0]['url'], '/api/v1/usage?') && str_contains($t->calls[0]['url'], 'from=2026-09-01')
    && str_contains($t->calls[0]['url'], 'to=2026-09-08') && str_contains($t->calls[0]['url'], 'model=m%2Fa'), $t->calls[0]['url']);
check('getUsage unwraps the envelope data', $usage['totalSpend'] === '1.234000000');

// With no parameters at all, not even a question mark goes out.
$t = new FakeTransport([envelope($usageData)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->getUsage();
check('getUsage with no bounds sends no query string at all',
    $t->calls[0]['url'] === 'https://api.sparkray.ai/api/v1/usage', $t->calls[0]['url']);

// Usage bounds are calendar dates, not instants.
try { (new SparkRayClient(transport: new FakeTransport([]), sleeper: $noSleep))->getUsage('2026-09-01T00:00:00Z');
    check('getUsage rejects a timestamp where a date belongs', false); }
catch (InvalidArgumentException $e) {
    check('getUsage rejects a timestamp where a date belongs', str_contains($e->getMessage(), 'YYYY-MM-DD'), $e->getMessage());
}

// GET /v1/tasks: {object: "list", data, has_more, next_cursor}.
$page1 = ['object' => 'list', 'data' => [['taskId' => 't1'], ['taskId' => 't2']], 'has_more' => true, 'next_cursor' => 'cur_2'];
$page2 = ['object' => 'list', 'data' => [['taskId' => 't3']], 'has_more' => false, 'next_cursor' => ''];
$t = new FakeTransport([bareJson($page1)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$list = $client->listTasks(from: '2026-09-01', to: '2026-09-08T00:00:00Z', state: ['succeeded', 'failed'],
    model: ['demo/1.0/text-to-image', 'demo/2.0/text-to-image'], limit: 50, cursor: 'cur_1', id: 'sr_9', q: 'req_1');
check('listTasks returns data/has_more/next_cursor',
    count($list['data']) === 2 && $list['has_more'] === true && $list['next_cursor'] === 'cur_2');
check('listTasks reads GET /v1/tasks', str_starts_with($t->calls[0]['url'], 'https://api.sparkray.ai/v1/tasks?'), $t->calls[0]['url']);
foreach (['from=2026-09-01', 'to=2026-09-08T00%3A00%3A00Z', 'state=succeeded%2Cfailed', 'model=demo%2F1.0%2Ftext-to-image',
    'model=demo%2F2.0%2Ftext-to-image', 'limit=50', 'cursor=cur_1', 'id=sr_9', 'q=req_1'] as $fragment) {
    check("listTasks encodes $fragment", str_contains($t->calls[0]['url'], $fragment), $t->calls[0]['url']);
}

$t = new FakeTransport([bareJson($page2)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->listTasks();
check('listTasks with no filters sends no query string at all',
    $t->calls[0]['url'] === 'https://api.sparkray.ai/v1/tasks', $t->calls[0]['url']);

foreach ([0, -1] as $badLimit) {
    try { (new SparkRayClient(transport: new FakeTransport([]), sleeper: $noSleep))->listTasks(limit: $badLimit);
        check("listTasks rejects limit=$badLimit", false); }
    catch (InvalidArgumentException $e) { check("listTasks rejects limit=$badLimit", true); }
}
foreach (['an empty state' => static fn (SparkRayClient $c) => $c->listTasks(state: ''),
    'a malformed date' => static fn (SparkRayClient $c) => $c->listTasks(from: '12/01/2026'),
    'a blank model in a list' => static fn (SparkRayClient $c) => $c->listTasks(model: ['a', ' ']),
    'an empty cursor' => static fn (SparkRayClient $c) => $c->listTasks(cursor: ''),
] as $label => $call) {
    $t = new FakeTransport([]);
    try { $call(new SparkRayClient(transport: $t, sleeper: $noSleep)); check("listTasks refuses $label", false); }
    catch (InvalidArgumentException) { check("listTasks refuses $label", $t->calls === []); }
}

// Paging: every page repeats all the filters and moves only the cursor.
$t = new FakeTransport([bareJson($page1), bareJson($page2)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$walked = iterator_to_array($client->iterTasks(from: '2026-09-01', state: 'succeeded'), false);
check('iterTasks yields every item across pages',
    array_column($walked, 'taskId') === ['t1', 't2', 't3'], json_encode(array_column($walked, 'taskId')));
check('iterTasks repeats every filter on the second page',
    str_contains($t->calls[1]['url'], 'from=2026-09-01') && str_contains($t->calls[1]['url'], 'state=succeeded'),
    $t->calls[1]['url']);
check('iterTasks carries the server cursor through unchanged',
    str_contains($t->calls[1]['url'], 'cursor=cur_2') && !str_contains($t->calls[0]['url'], 'cursor='),
    $t->calls[1]['url']);
check('iterTasks stops when has_more is false', count($t->calls) === 2);
$t = new FakeTransport([]);
try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->iterTasks(state: ''); check('iterTasks checks its arguments when called', false); }
catch (InvalidArgumentException) { check('iterTasks checks its arguments when called', $t->calls === []); }

// Trusting has_more alone turns has_more:true with no cursor into endless paging.
foreach ([['has_more' => true], ['has_more' => true, 'next_cursor' => '']] as $index => $brokenTail) {
    $t = new FakeTransport(array_fill(0, 20, bareJson(['object' => 'list', 'data' => [['taskId' => 'x']]] + $brokenTail)));
    $client = new SparkRayClient(transport: $t, sleeper: $noSleep);
    $walked = iterator_to_array($client->iterTasks(), false);
    check('iterTasks stops on has_more=true with no usable cursor #' . ($index + 1),
        count($t->calls) === 1 && count($walked) === 1, 'calls=' . count($t->calls));
}
$t = new FakeTransport(array_fill(0, 3, bareJson(['object' => 'list', 'data' => [['taskId' => 'x']], 'has_more' => true, 'next_cursor' => 'same'])));
try { iterator_to_array((new SparkRayClient(transport: $t, sleeper: $noSleep))->iterTasks(), false); check('iterTasks refuses a repeated cursor', false); }
catch (SparkRayError $e) { check('iterTasks refuses a repeated cursor', count($t->calls) === 2 && str_contains($e->getMessage(), 'cursor')); }

// An HTTP 200 with a business code other than 200 must never be read as success.
$blankCases = [
    'getBalance' => static fn (SparkRayClient $c): array => $c->getBalance(),
    'getUsage' => static fn (SparkRayClient $c): array => $c->getUsage(),
];
foreach ($blankCases as $label => $call) {
    $t = new FakeTransport([new HttpResponse(200, [], json_encode(
        ['code' => 40201, 'msg' => 'insufficient balance', 'request_id' => 'r9'], JSON_THROW_ON_ERROR))]);
    $client = new SparkRayClient(transport: $t, sleeper: $noSleep);
    try { $call($client); check("$label does not treat HTTP 200 with code 40201 as success", false); }
    catch (SparkRayError $e) {
        check("$label does not treat HTTP 200 with code 40201 as success",
            $e->businessCode === 40201 && $e->requestId === 'r9');
    }
}
// The other half of the same concern: an envelope without even a data key must not read as an empty
// result either.
foreach ($blankCases as $label => $call) {
    $t = new FakeTransport([new HttpResponse(200, [], json_encode(
        ['code' => 200, 'msg' => 'success', 'request_id' => 'r8'], JSON_THROW_ON_ERROR))]);
    $client = new SparkRayClient(transport: $t, sleeper: $noSleep);
    try { $call($client); check("$label does not treat a missing data field as an empty result", false); }
    catch (SparkRayError $e) {
        check("$label does not treat a missing data field as an empty result",
            str_contains($e->getMessage(), 'omitted data'), $e->getMessage());
    }
}
$t = new FakeTransport([errorEnvelope(500, 500, 'boom'), envelope($balanceData)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->getBalance();
check('a read-only account call retries a 500', count($t->calls) === 2);

/* -- 13.6 isTerminal and review_pending ------------------------------ */
echo "isTerminal and review_pending\n";
check('an accepted response is not terminal', SparkRayClient::isTerminal($created) === false);
check('a finished record is terminal', SparkRayClient::isTerminal($succeeded) === true);
foreach (['failed', 'canceled', 'expired'] as $terminalState) {
    check("isTerminal accepts $terminalState", SparkRayClient::isTerminal(['state' => $terminalState]) === true);
}
foreach (['queued', 'running'] as $activeState) {
    check("isTerminal rejects $activeState", SparkRayClient::isTerminal(['state' => $activeState]) === false);
}
check('isTerminal treats an unknown state as not terminal',
    SparkRayClient::isTerminal(['state' => 'teleported']) === false);
check('isTerminal is safe on a record with no state at all',
    SparkRayClient::isTerminal(['taskId' => 't']) === false && SparkRayClient::isTerminal([]) === false);
check('review_pending on a queued task is pending verification',
    SparkRayClient::isReviewPending(['state' => 'queued', 'errorCode' => 'review_pending']));
check('review_pending on a terminal task is not',
    !SparkRayClient::isReviewPending(['state' => 'failed', 'errorCode' => 'review_pending']));

/* -- 14. User-Agent and idempotency-key prefixes --------------------- */
echo "User-Agent\n";
$t = new FakeTransport([envelope(['total' => 0, 'items' => []])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->listModels();
$ua = $t->calls[0]['headers']['User-Agent'] ?? '';
check('User-Agent does not call itself an example', stripos($ua, 'example') === false, $ua);
check('User-Agent is the product token, optionally with a version',
    preg_match('#^sparkray-php(/[A-Za-z0-9._+-]+)?$#', $ua) === 1, $ua);
// There can only be one source for the version: the one Composer records from the git tag. Without
// that metadata, no version is sent at all, rather than a hard-coded number bound to disagree with
// the tag eventually.
check('with no Composer metadata the UA carries no version at all',
    class_exists(\Composer\InstalledVersions::class) || $ua === SparkRayClient::USER_AGENT_PRODUCT, $ua);
$composerJson = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);
check('composer.json still declares no version (the tag is the single source)',
    is_array($composerJson) && !array_key_exists('version', $composerJson));
check('the client source hard-codes no release number for the UA',
    preg_match('/USER_AGENT[A-Z_]*\s*=\s*\'[^\']*\d+\.\d+/', (string) file_get_contents(__DIR__ . '/../src/SparkRayClient.php')) !== 1);

$generatedKey = SparkRayClient::idempotencyKey();
check('generated idempotency keys are not labelled example', stripos($generatedKey, 'example') === false, $generatedKey);
check('generated idempotency keys carry a product prefix', str_starts_with($generatedKey, 'sparkray-'), $generatedKey);
check('idempotencyKey still honours an explicit prefix',
    str_starts_with(SparkRayClient::idempotencyKey('order-42'), 'order-42-'));

/* -- 15. Business-code guidance matches the contract ------------------ */
echo "business-code guidance\n";
$advice = static fn (int $code): string => (new SparkRayError('m', status: 409, businessCode: $code))->guidance();
// In the contract 409 and 40901 are different things, and the advice for them is opposite.
check('409 and 40901 do not share one piece of advice', $advice(409) !== $advice(40901));
check('409 explains the idempotency conflict', stripos($advice(409), 'idempotency key') !== false, $advice(409));
check('40901 is the price change', stripos($advice(40901), 'price changed') !== false, $advice(40901));
check('40901 never suggests resubmitting at a higher price automatically',
    stripos($advice(40901), 'never resubmit') !== false, $advice(40901));
check('40901 no longer mentions a quote ID', stripos($advice(40901), 'quoteId') === false, $advice(40901));
check('42901 says to wait for a running task', stripos($advice(42901), 'running task') !== false, $advice(42901));
check('a 403 never suggests topping up',
    stripos((new SparkRayError('m', status: 403))->guidance(), 'does not help') !== false);
foreach ([40003, 40303, 40310, 50301, 50302] as $goneCode) {
    check("$goneCode is not a code of the contract any more and gets no special advice",
        $advice($goneCode) === $advice(40399), $advice($goneCode));
}

/* -- 16. A poll's timeout is clamped to the remaining budget ---------- */
echo "polling timeout semantics\n";
// One polling attempt timing out is not this wait failing. While budget remains, keep polling.
$t = new FakeTransport([new SparkRayTimeoutError('poll timed out'), bareJson($succeeded)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep, maxRetries: 0);
// Wrapped in a try because the way this guard fails is by letting an exception escape. Uncaught,
// the whole suite would fatal here and the dozens of assertions after it would never run - a guard
// that can kill the suite mid-way goes red in a shape unlike any other failure, and whoever
// investigates starts by suspecting the test itself.
try {
    $final = $client->waitForTerminal('t', timeoutSeconds: 30.0);
    check('a single poll timing out does not end the wait',
        $final['state'] === 'succeeded' && count($t->calls) === 2, 'calls=' . count($t->calls));
} catch (Throwable $e) {
    check('a single poll timing out does not end the wait', false, get_class($e) . ': ' . $e->getMessage());
}

// When the budget genuinely runs out, the exception thrown must carry the taskId - it is the only
// thread back for reconciliation afterwards.
$t = new FakeTransport(array_fill(0, 5, new SparkRayTimeoutError('poll timed out')));
$realSleeper = static function (float $s): void { usleep((int) round($s * 1_000_000)); };
$client = new SparkRayClient(transport: $t, sleeper: $realSleeper, maxRetries: 0);
try {
    $client->waitForTerminal('task_77', timeoutSeconds: 1.1);
    check('a wait killed by poll timeouts still names the task', false);
} catch (SparkRayTimeoutError $e) {
    check('a wait killed by poll timeouts still names the task', $e->taskId === 'task_77', var_export($e->taskId, true));
    check('... and still says the remote state is unknown', str_contains($e->getMessage(), 'remote state is unknown'));
}

// A single poll never gets a timeout longer than the whole wait.
$t = new FakeTransport([bareJson($succeeded)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->waitForTerminal('t', timeoutSeconds: 5.0);
check('a poll is never given more time than the wait has left',
    $t->calls[0]['timeout'] <= 5.0, (string) $t->calls[0]['timeout']);

// A call's budget covers its own retries too, or the caller's 5 seconds becomes 3 x 30.
$t = new FakeTransport(array_fill(0, 5, new SparkRayTimeoutError('slow')));
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
try { $client->getTask('t', 4.0); check('getTask enforces its own timeout', false); }
catch (SparkRayTimeoutError $e) {
    check('getTask enforces its own timeout', true);
    check('every retry of a call is clamped to that call\'s budget',
        max(array_column($t->calls, 'timeout')) <= 4.0,
        implode(',', array_column($t->calls, 'timeout')));
}

/* -- 17. The transport tells a timeout from a refused connection ------ */
echo "transport timeouts\n";
// Bind a loopback socket without serving on it: the kernel completes the handshake while user space
// never accepts, so the request really did go out and the response never comes. That is exactly the
// "timed out locally, outcome unknown" class, and its remedy is the opposite of "connection refused,
// the request never went out" - only the latter is safe to resend without an idempotency key.
putenv('NO_PROXY=127.0.0.1,localhost');
putenv('no_proxy=127.0.0.1,localhost');
$blackhole = @stream_socket_server('tcp://127.0.0.1:0', $bindErrno, $bindError);
if ($blackhole === false) {
    check('a loopback socket can be bound for the timeout test', false, (string) $bindError);
} else {
    $hangUrl = 'http://' . stream_socket_get_name($blackhole, false) . '/hang';
    foreach (['CurlTransport' => new CurlTransport(), 'StreamTransport' => new StreamTransport()] as $name => $transport) {
        try {
            $transport->send('GET', $hangUrl, [], null, 0.4);
            check("$name reports a hung response as a timeout", false, 'nothing was thrown');
        } catch (SparkRayTimeoutError $e) {
            check("$name reports a hung response as a timeout", true);
        } catch (SparkRayTransportError $e) {
            check("$name reports a hung response as a timeout", false, $e->getMessage());
        }
    }
    fclose($blackhole);
    foreach (['CurlTransport' => new CurlTransport(), 'StreamTransport' => new StreamTransport()] as $name => $transport) {
        try {
            $transport->send('GET', $hangUrl, [], null, 5.0);
            check("$name does not call a refused connection a timeout", false, 'nothing was thrown');
        } catch (SparkRayTimeoutError $e) {
            check("$name does not call a refused connection a timeout", false, 'it was reported as a timeout');
        } catch (SparkRayTransportError $e) {
            check("$name does not call a refused connection a timeout", true);
        }
    }
}

/* -- 17.5 LoRA weights --------------------------------------------------- */
echo "LoRA weights\n";
check('.safetensors is inferred as LoRA weights', UploadContentType::forPath('/w/style.SafeTensors') === UploadContentType::Lora);
check('LoRA weights travel as application/octet-stream', UploadContentType::Lora->value === 'application/octet-stream');
check('LoRA weights are neither a document nor an image',
    UploadContentType::Lora->isLora() && !UploadContentType::Lora->isDocument() && !UploadContentType::Lora->isImage());
check('LoRA weights get their own 2 GiB ceiling', UploadContentType::Lora->maxBytes() === 2147483648);
check('no other type gets the LoRA ceiling', UploadContentType::Mp4->maxBytes() === 94371840 && !UploadContentType::Pdf->isLora());
$loraTicket = ['fileId' => 'fil_lora', 'key' => 'sparkray://f/fil_lora', 'uploadUrl' => 'https://storage.example/l?sig=1',
    'method' => 'PUT', 'headers' => ['Content-Type' => 'application/octet-stream'], 'expiresAt' => 'x', 'maxBytes' => 2147483648];
$t = new FakeTransport([envelope($loraTicket)]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->createUploadUrl(UploadContentType::Lora, 1536 * 1024 * 1024);
check('a 1.5 GiB LoRA file is not refused locally',
    json_decode($t->calls[0]['body'], true) === ['contentType' => 'application/octet-stream', 'bytes' => 1536 * 1024 * 1024]);
try {
    (new SparkRayClient(transport: new FakeTransport([]), sleeper: $noSleep))
        ->createUploadUrl(UploadContentType::Lora, 2147483648 + 1);
    check('a LoRA file over 2 GiB is refused locally', false);
} catch (SparkRayUploadError $e) { check('a LoRA file over 2 GiB is refused locally', $e->status === 413); }

/* -- 17.6 Failure reasons ------------------------------------------------ */
echo "failure reasons\n";

function reasonEnvelope(int $status, int $code, mixed $data, array $headers = []): HttpResponse
{
    return new HttpResponse($status, $headers, json_encode(
        ['code' => $code, 'msg' => 'refused', 'data' => $data, 'request_id' => 'req_reason'],
        JSON_THROW_ON_ERROR,
    ));
}

/** Run $call against one scripted response and return what it threw. */
function failureOf(HttpResponse $response, ?callable $call = null): ?SparkRayError
{
    global $noSleep;
    $client = new SparkRayClient(transport: new FakeTransport([$response, $response, $response]), sleeper: $noSleep);
    try {
        ($call ?? static fn (SparkRayClient $c) => $c->assets->list())($client);
    } catch (SparkRayError $e) {
        return $e;
    }

    return null;
}

$e = failureOf(reasonEnvelope(409, 409, ['reason' => 'LIBRARY_FULL']));
check('data.reason reaches the exception', $e?->reason === 'LIBRARY_FULL', (string) $e?->reason);
check('a known reason maps to its enum case', $e?->assetErrorReason() === AssetErrorReason::LibraryFull);
check('a known reason drives the guidance', str_contains((string) $e?->guidance(), 'library is full'), (string) $e?->guidance());
check('describe() names the reason', str_contains((string) $e?->describe(), 'reason=LIBRARY_FULL'), (string) $e?->describe());
check('the business code survives next to the reason', $e?->businessCode === 409 && $e?->status === 409);

$e = failureOf(reasonEnvelope(409, 409, ['reason' => 'SOME_FUTURE_REASON']));
check('an unknown reason is passed through unchanged', $e?->reason === 'SOME_FUTURE_REASON');
check('an unknown reason maps to no enum case', $e !== null && $e->assetErrorReason() === null);
check('an unknown reason falls back to code guidance', $e !== null && !str_contains($e->guidance(), 'library is full'));

foreach (['absent' => null, 'empty' => ['reason' => ''], 'not a string' => ['reason' => 42], 'a list' => ['x']] as $label => $data) {
    $e = failureOf(reasonEnvelope(400, 400, $data));
    check("a reason that is $label reads as null", $e !== null && $e->reason === null);
}
$e = failureOf(errorEnvelope(400, 40004, 'change resolution'));
check('describe() without a reason is unchanged',
    $e?->describe() === 'change resolution (http=400 code=40004 request_id=req_err)', (string) $e?->describe());

// A 429 whose Retry-After is far beyond the client's ceiling comes back at once with everything the
// server said, rather than being slept through.
$t = new FakeTransport([reasonEnvelope(429, 429, null, ['retry-after' => '36000']), envelope([])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
try { $client->assets->create(source: 'upload', fileId: 'fil_1'); check('a very long Retry-After is raised at once', false); }
catch (SparkRayError $e) {
    check('a very long Retry-After is raised at once', count($t->calls) === 1);
    check('that error keeps its Retry-After and request id', $e->retryAfterSeconds === 36000.0 && $e->requestId === 'req_reason');
}

// A Retry-After inside the retry ceiling but longer than the call has left is not slept out into a
// local timeout either.
$t = new FakeTransport([reasonEnvelope(503, 503, ['reason' => 'SOME_FUTURE_REASON'], ['retry-after' => '20']), envelope([])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep, requestTimeoutSeconds: 5.0);
try { $client->assets->list(); check('a Retry-After longer than the budget is raised at once', false); }
catch (SparkRayTimeoutError $e) { check('a Retry-After longer than the budget is raised at once', false, 'a local timeout was raised'); }
catch (SparkRayError $e) {
    check('a Retry-After longer than the budget is raised at once', count($t->calls) === 1);
    check('that error is the server\'s, reason included', $e->status === 503 && $e->reason === 'SOME_FUTURE_REASON');
}

// waitForTerminal treats such a poll like one that timed out: it waits as asked and polls again.
$doneTask = ['taskId' => 't', 'model' => 'm', 'state' => 'succeeded', 'cost' => '0', 'settled' => true, 'createdAt' => 'x'];
$t = new FakeTransport([errorEnvelope(429, 429, 'slow', ['retry-after' => '3']), bareJson($doneTask)]);
$slept = [];
$client = new SparkRayClient(transport: $t, requestTimeoutSeconds: 2.0,
    sleeper: static function (float $s) use (&$slept): void { $slept[] = $s; });
$final = $client->waitForTerminal('t');
check('a wait survives a Retry-After longer than one poll', $final['state'] === 'succeeded' && count($t->calls) === 2);
check('the wait honoured that Retry-After with positive jitter',
    count($slept) === 1 && $slept[0] >= 3.0 && $slept[0] <= 3.6, json_encode($slept));
$t = new FakeTransport([errorEnvelope(404, 404, 'not found')]);
try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->waitForTerminal('t'); check('a 404 still ends the wait', false); }
catch (SparkRayTimeoutError $e) { check('a 404 still ends the wait', false, 'it became a timeout'); }
catch (SparkRayError $e) { check('a 404 still ends the wait', $e->status === 404 && count($t->calls) === 1); }

/* -- 17.7 Asset library -------------------------------------------------- */
echo "asset library\n";
$asset = ['id' => 'ast_1', 'uri' => 'sparkray://a/ast_1', 'name' => 'Hero', 'kind' => 'image', 'favorite' => false];
$api = 'https://api.sparkray.ai/api/v1';

/** The query parameters of a recorded call, decoded. */
function queryOf(array $call): array
{
    parse_str((string) parse_url($call['url'], PHP_URL_QUERY), $query);

    return $query;
}

/** Whether $call throws InvalidArgumentException without sending anything. */
function refusedLocally(callable $call): bool
{
    global $noSleep;
    $t = new FakeTransport([]);
    try {
        $result = $call(new SparkRayClient(transport: $t, sleeper: $noSleep));
        if ($result instanceof Generator) { $result->current(); }
    } catch (InvalidArgumentException) {
        return $t->calls === [];
    } catch (Throwable) {
        return false;
    }

    return false;
}

$t = new FakeTransport([envelope(['uri' => 'sparkray://f/fil_1']), envelope(['uri' => 'sparkray://f/fil_2'])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$url = 'https://huggingface.co/example/model/resolve/main/model.safetensors';
check('import returns the temporary file URI', $client->importFile($url)['uri'] === 'sparkray://f/fil_1'
    && $t->calls[0]['method'] === 'POST' && str_ends_with($t->calls[0]['url'], '/api/v1/files/import')
    && json_decode($t->calls[0]['body'], true) === ['url' => $url]);
$client->importFile($url, 'test-only');
check('import includes the optional token only when supplied',
    json_decode($t->calls[1]['body'], true) === ['url' => $url, 'token' => 'test-only']);
check('blank import URL refused locally', refusedLocally(static fn (SparkRayClient $c) => $c->importFile(' ')));
check('blank entity ID refused locally', refusedLocally(static fn (SparkRayClient $c) => $c->getAssetEntity(' ')));

// create: a task output.
$t = new FakeTransport([envelope($asset)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$saved = $client->assets->create(source: AssetSource::TaskOutput, taskId: ' sr_1 ', key: 'out-0', name: 'Hero');
check('create returns the saved asset', $saved['uri'] === 'sparkray://a/ast_1');
check('create posts to /assets', $t->calls[0]['method'] === 'POST' && $t->calls[0]['url'] === "$api/assets");
check('create sends exactly the chosen source',
    json_decode($t->calls[0]['body'], true) === ['source' => 'task_output', 'taskId' => 'sr_1', 'key' => 'out-0', 'name' => 'Hero'],
    (string) $t->calls[0]['body']);
$sentKey = $t->calls[0]['headers']['Idempotency-Key'] ?? '';
check('create adds an Idempotency-Key by itself', str_starts_with($sentKey, 'sparkray-') && strlen($sentKey) > 20, $sentKey);

// The generated key is the same on every attempt, which is what makes the retry safe.
$t = new FakeTransport([errorEnvelope(500, 500, 'boom'), errorEnvelope(503, 503, 'busy'), envelope($asset)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->assets->create(source: 'task_output', taskId: 'sr_1');
check('create is retried', count($t->calls) === 3);
check('every attempt of one create carries the same key',
    count(array_unique(array_map(static fn (array $c): string => $c['headers']['Idempotency-Key'] ?? '', $t->calls))) === 1);
check('a task output without key sends no key', !array_key_exists('key', json_decode($t->calls[0]['body'], true)));
$t = new FakeTransport([envelope($asset), envelope($asset)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->assets->create(source: 'upload', fileId: 'fil_1');
$client->assets->create(source: 'upload', fileId: 'fil_1');
check('two separate creates get two different keys',
    $t->calls[0]['headers']['Idempotency-Key'] !== $t->calls[1]['headers']['Idempotency-Key']);

// A caller-supplied key replays the same save.
$t = new FakeTransport([envelope($asset)]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->assets->create(source: 'upload', fileId: 'sparkray://f/fil_9', idempotencyKey: 'save-order-42');
check('a passed idempotencyKey is used verbatim', ($t->calls[0]['headers']['Idempotency-Key'] ?? '') === 'save-order-42');
check('an upload save sends the fileId', json_decode($t->calls[0]['body'], true) === ['source' => 'upload', 'fileId' => 'sparkray://f/fil_9']);

foreach ([
    'an unknown source' => static fn (SparkRayClient $c) => $c->assets->create(source: 'disk', fileId: 'x'),
    'the removed url source' => static fn (SparkRayClient $c) => $c->assets->create(source: 'url'),
    'a field of another source' => static fn (SparkRayClient $c) => $c->assets->create(source: 'upload', fileId: 'fil_1', taskId: 'sr_1'),
    'an upload without fileId' => static fn (SparkRayClient $c) => $c->assets->create(source: 'upload'),
    'a task output without taskId' => static fn (SparkRayClient $c) => $c->assets->create(source: 'task_output', key: 'a'),
    'a blank output key' => static fn (SparkRayClient $c) => $c->assets->create(source: 'task_output', taskId: 'sr_1', key: ' '),
    'a blank idempotencyKey' => static fn (SparkRayClient $c) => $c->assets->create(source: 'upload', fileId: 'fil_1', idempotencyKey: ' '),
    'an idempotencyKey over 255 characters' => static fn (SparkRayClient $c) => $c->assets->create(source: 'upload', fileId: 'fil_1', idempotencyKey: str_repeat('k', 256)),
    'an idempotencyKey with a line break' => static fn (SparkRayClient $c) => $c->assets->create(source: 'upload', fileId: 'fil_1', idempotencyKey: "a\r\nX-Evil: 1"),
] as $label => $call) {
    check("create refuses $label before sending", refusedLocally($call));
}

// list: every filter, as the contract spells it.
$t = new FakeTransport([envelope(['items' => [$asset], 'nextCursor' => null])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$page = $client->assets->list(kind: 'image', source: AssetSource::TaskOutput, q: 'hero shot', favorite: false,
    model: ['m/a', 'm/b'], tag: 'hero', sort: AssetSort::Name);
check('list returns the page', $page['items'][0]['id'] === 'ast_1');
check('list sends every filter', queryOf($t->calls[0]) === ['kind' => 'image', 'source' => 'task_output', 'q' => 'hero shot',
    'favorite' => 'false', 'model' => 'm/b', 'tag' => 'hero', 'sort' => 'name'], $t->calls[0]['url']);
check('a repeatable filter goes out as repeated parameters',
    substr_count($t->calls[0]['url'], 'model=') === 2 && !str_contains($t->calls[0]['url'], 'model%5B'), $t->calls[0]['url']);
check('favorite: false is sent, not dropped', str_contains($t->calls[0]['url'], 'favorite=false'));
$t = new FakeTransport([envelope(['items' => []]), envelope(['items' => []]), envelope(['items' => []])]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->assets->list();
$client->assets->list(favorite: true, sort: 'size', source: 'upload');
$client->assets->list(model: []);
check('list with no filters sends no query at all', $t->calls[0]['url'] === "$api/assets");
check('favorite: true and a string sort are sent', queryOf($t->calls[1]) === ['source' => 'upload', 'favorite' => 'true', 'sort' => 'size']);
check('an empty model list leaves the filter off', $t->calls[2]['url'] === "$api/assets");
check('list sends no Idempotency-Key', !isset($t->calls[0]['headers']['Idempotency-Key']));

foreach ([
    'a blank q' => static fn (SparkRayClient $c) => $c->assets->list(q: ' '),
    'an empty kind' => static fn (SparkRayClient $c) => $c->assets->list(kind: ''),
    'an unknown sort' => static fn (SparkRayClient $c) => $c->assets->list(sort: 'newest'),
    'an unknown source' => static fn (SparkRayClient $c) => $c->assets->list(source: 'disk'),
    'a blank tag' => static fn (SparkRayClient $c) => $c->assets->list(tag: ['a', ' ']),
    'an unknown sort, in iterAll at call time' => static fn (SparkRayClient $c) => $c->assets->iterAll(sort: 'bogus'),
] as $label => $call) {
    check("list refuses $label before sending", refusedLocally($call));
}

// iterAll: the listing is one response today; a cursor, should one appear, is followed.
$t = new FakeTransport([
    envelope(['items' => [['id' => 'ast_1'], ['id' => 'ast_2']], 'nextCursor' => 'p2']),
    envelope(['items' => [['id' => 'ast_3']], 'nextCursor' => null]),
]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$iterator = $client->assets->iterAll(kind: 'video', favorite: true, sort: 'oldest');
check('iterAll sends nothing until iterated', $t->calls === []);
$ids = array_map(static fn (array $a): string => $a['id'], iterator_to_array($iterator, false));
check('iterAll yields every asset', $ids === ['ast_1', 'ast_2', 'ast_3'], implode(',', $ids));
check('iterAll stops on a null nextCursor', $t->drained() && count($t->calls) === 2);
check('a later page repeats the filters and moves only the cursor',
    queryOf($t->calls[1]) === ['kind' => 'video', 'favorite' => 'true', 'sort' => 'oldest', 'cursor' => 'p2'],
    $t->calls[1]['url']);
$t = new FakeTransport([
    envelope(['items' => [['id' => 'ast_1']], 'nextCursor' => 'same']),
    envelope(['items' => [['id' => 'ast_2']], 'nextCursor' => 'same']),
]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
try { iterator_to_array($client->assets->iterAll(), false); check('a repeated cursor is refused instead of looping', false); }
catch (SparkRayError $e) { check('a repeated cursor is refused instead of looping', count($t->calls) === 2 && str_contains($e->getMessage(), 'cursor')); }

// get / update / delete.
$t = new FakeTransport([envelope($asset), envelope($asset), envelope($asset), envelope($asset)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$client->assets->get('ast_1');
$client->assets->get(' sparkray://a/ast_1 ');
$client->assets->get('ast_a/b?c');
$client->assets->update('sparkray://a/ast_1', favorite: false);
check('get reads one asset', $t->calls[0]['method'] === 'GET' && $t->calls[0]['url'] === "$api/assets/ast_1");
check('get accepts the sparkray://a/ reference', $t->calls[1]['url'] === "$api/assets/ast_1");
check('an asset id is encoded into one path segment', $t->calls[2]['url'] === "$api/assets/ast_a%2Fb%3Fc", $t->calls[2]['url']);
check('update is a PATCH of only the passed fields',
    $t->calls[3]['method'] === 'PATCH' && $t->calls[3]['url'] === "$api/assets/ast_1"
    && json_decode($t->calls[3]['body'], true) === ['favorite' => false], (string) $t->calls[3]['body']);
$t = new FakeTransport([envelope($asset)]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->assets->update('ast_1', name: 'Renamed', favorite: true, tags: ['a', 'b']);
check('update can rename, favorite and tag at once',
    json_decode($t->calls[0]['body'], true) === ['name' => 'Renamed', 'favorite' => true, 'tags' => ['a', 'b']]);
check('update sends no Idempotency-Key', !isset($t->calls[0]['headers']['Idempotency-Key']));
$t = new FakeTransport([envelope($asset)]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->assets->update('ast_1', tags: []);
check('an empty tag list clears the tags', ($t->calls[0]['body'] ?? '') === '{"tags":[]}', (string) $t->calls[0]['body']);
$t = new FakeTransport([errorEnvelope(502, 502, 'bad gateway'), envelope(['id' => 'ast_1', 'deleted' => true])]);
$deleted = (new SparkRayClient(transport: $t, sleeper: $noSleep))->assets->delete('sparkray://a/ast_1');
check('delete is a DELETE with no body', $t->calls[0]['method'] === 'DELETE' && $t->calls[0]['body'] === null
    && $t->calls[0]['url'] === "$api/assets/ast_1");
check('delete is retried without an Idempotency-Key', count($t->calls) === 2 && $deleted['deleted'] === true
    && !isset($t->calls[0]['headers']['Idempotency-Key']));

foreach ([
    'an empty asset id' => static fn (SparkRayClient $c) => $c->assets->get('  '),
    'a bare sparkray://a/ prefix' => static fn (SparkRayClient $c) => $c->assets->get('sparkray://a/'),
    'an asset id with a line break' => static fn (SparkRayClient $c) => $c->assets->delete("ast_1\nX-Evil: 1"),
    'an update with nothing to change' => static fn (SparkRayClient $c) => $c->assets->update('ast_1'),
    'a tag that is not a string' => static fn (SparkRayClient $c) => $c->assets->update('ast_1', tags: [1]),
] as $label => $call) {
    check("the asset calls refuse $label before sending", refusedLocally($call));
}
check('routes the contract does not have are gone',
    !method_exists(SparkRayAssets::class, 'usage') && !class_exists('SparkRay\\SparkRayAssetCharacters')
    && !property_exists(SparkRayAssets::class, 'characters'));

// uploadFile: the three upload steps, then one save of the committed file.
$tmpDir = sys_get_temp_dir() . '/sparkray-assets-' . bin2hex(random_bytes(4));
mkdir($tmpDir);
$voice = $tmpDir . '/voice-sample.wav';
file_put_contents($voice, 'RIFF....WAVE');
$wavTicket = ['fileId' => 'fil_w', 'key' => 'sparkray://f/fil_w', 'uploadUrl' => 'https://storage.example/w?sig=1',
    'method' => 'PUT', 'headers' => ['Content-Type' => 'audio/wav'], 'expiresAt' => 'x', 'maxBytes' => 94371840];
$wavCommit = ['fileId' => 'fil_w', 'status' => 'ready', 'uri' => 'sparkray://f/fil_w'];
$t = new FakeTransport([envelope($wavTicket), new HttpResponse(200, [], ''), envelope($wavCommit), envelope($asset)]);
$client = new SparkRayClient(transport: $t, sleeper: $noSleep);
$saved = $client->assets->uploadFile($voice);
check('uploadFile uploads, commits and saves', count($t->calls) === 4 && $saved['id'] === 'ast_1');
check('uploadFile infers the type from the extension', json_decode($t->calls[0]['body'], true)['contentType'] === 'audio/wav');
check('uploadFile saves the committed file under its base name',
    json_decode($t->calls[3]['body'], true) === ['source' => 'upload', 'fileId' => 'fil_w', 'name' => 'voice-sample.wav'],
    (string) $t->calls[3]['body']);
check('uploadFile saves with an Idempotency-Key', isset($t->calls[3]['headers']['Idempotency-Key']));
$longName = $tmpDir . '/' . str_repeat("\u{3b1}", 90) . '.png';
file_put_contents($longName, str_repeat("\x89PNG", 4));
$t = new FakeTransport([envelope($ticket), new HttpResponse(200, [], ''), envelope($commit), envelope($asset)]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->assets->uploadFile($longName);
$cutName = json_decode($t->calls[3]['body'], true)['name'] ?? '';
check('a long default name is cut to 80 characters, not bytes', $cutName === str_repeat("\u{3b1}", 80), $cutName);
$t = new FakeTransport([envelope($ticket), new HttpResponse(200, [], ''), envelope($commit), envelope($asset)]);
(new SparkRayClient(transport: $t, sleeper: $noSleep))->assets->uploadFile($longName, name: 'Logo', contentType: UploadContentType::Png);
check('an explicit name wins', json_decode($t->calls[3]['body'], true)['name'] === 'Logo');
$t = new FakeTransport([envelope($ticket), new HttpResponse(403, [], '')]);
try { (new SparkRayClient(transport: $t, sleeper: $noSleep))->assets->uploadFile($longName); check('a failed upload saves nothing', false); }
catch (SparkRayUploadError $e) { check('a failed upload saves nothing', count($t->calls) === 2); }
array_map('unlink', glob($tmpDir . '/*'));
rmdir($tmpDir);

// The enums must equal the pinned contract's lists; scripts/check_contract.php does the same.
$pinned = (string) file_get_contents(__DIR__ . '/../contracts/openapi.yaml');
/** The values of the first inline enum found after $anchor and then $field in the pinned contract. */
function pinnedEnum(string $contract, string $anchor, string $field, int $window = 8000): array
{
    $start = strpos($contract, $anchor);
    if ($start === false) { return []; }
    $section = substr($contract, $start, $window);
    $at = strpos($section, $field);
    if ($at === false || preg_match('/enum:\s*\[([^\]]+)\]/', substr($section, $at, 600), $m) !== 1) { return []; }
    $values = array_map(static fn (string $v): string => trim(trim($v), "'\""), explode(',', $m[1]));
    sort($values);

    return $values;
}
$enumValues = static function (string $enum): array {
    $values = array_map(static fn (BackedEnum $case): string => (string) $case->value, $enum::cases());
    sort($values);

    return $values;
};
foreach ([
    'TaskState' => [TaskState::class, '    TaskRecord:', '        state:'],
    'AssetErrorReason' => [AssetErrorReason::class, '    ErrorEnvelope:', '                reason:'],
    'AssetSort' => [AssetSort::class, 'operationId: listAssets', 'name: sort'],
    'AssetSource' => [AssetSource::class, '    AssetCreateRequest:', 'source:'],
] as $label => [$enum, $anchor, $field]) {
    $fromContract = pinnedEnum($pinned, $anchor, $field);
    check("$label equals the pinned contract enum", $fromContract !== [] && $enumValues($enum) === $fromContract,
        implode(',', $fromContract) . ' | ' . implode(',', $enumValues($enum)));
}
check('every reason has its own guidance',
    count(array_unique(array_map(static fn (AssetErrorReason $r): string => $r->guidance(), AssetErrorReason::cases())))
    === count(AssetErrorReason::cases()));

/* -- 18. The README lines up with the code --------------------------- */
echo "README\n";
$readme = (string) file_get_contents(__DIR__ . '/../README.md');
preg_match_all('/^```php\R(.*?)^```/ms', $readme, $readmeBlocks);
check('the README has php examples to check', count($readmeBlocks[1]) > 0);
$readmePhp = implode("\n", $readmeBlocks[1]);
// Every client method returns an associative array. Writing ->prop is, in PHP 8, merely a warning
// plus a null, and that null only blows up at the next call site - so the error points there rather
// than at this line.
check('the README reads client results as arrays, not objects',
    preg_match('/\$(quote|task|final|uploaded|accepted|file)\s*->/', $readmePhp) !== 1, $readmePhp);
foreach ($readmeBlocks[1] as $blockIndex => $blockCode) {
    $blockFile = tempnam(sys_get_temp_dir(), 'readme') . '.php';
    file_put_contents($blockFile, "<?php\n" . $blockCode);
    $lintOutput = [];
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($blockFile) . ' 2>&1', $lintOutput, $lintStatus);
    check('README php block #' . ($blockIndex + 1) . ' parses', $lintStatus === 0, implode(' ', $lintOutput));
    unlink($blockFile);
}
// verifyRequest takes the secret first. Passing the body as the secret and the secret as the body
// raises no type error - both are strings - and merely makes every genuine delivery fail
// verification, reported as invalid_json, which points at "the body is not JSON" rather than "the
// arguments are the wrong way round".
preg_match_all('/verifyRequest\(\s*([^,)\n]+)/', $readmePhp, $verifyArgs);
check('the README passes the secret as verifyRequest\'s first argument',
    $verifyArgs[1] !== [] && array_filter(
        $verifyArgs[1],
        static fn (string $argument): bool => stripos($argument, 'secret') === false,
    ) === [],
    implode(' | ', $verifyArgs[1]));
// Every exception property the README names must really exist on the class.
preg_match('/carrying (.+?)\./', $readme, $carrying);
preg_match_all('/`\$([A-Za-z]+)`/', $carrying[1] ?? '', $namedProperties);
$realProperties = array_map(
    static fn (ReflectionProperty $property): string => $property->getName(),
    (new ReflectionClass(SparkRayError::class))->getProperties(ReflectionProperty::IS_PUBLIC),
);
check('every exception property the README names really exists',
    ($namedProperties[1] ?? []) !== [] && array_diff($namedProperties[1], $realProperties) === [],
    'README: ' . implode(',', $namedProperties[1] ?? []) . ' - actual: ' . implode(',', $realProperties));
// The business codes of the contract's envelope dialect; the retired 0.1 codes are covered by section 15.
foreach ([40004, 40201, 40202, 40301, 40302, 40901, 42901] as $documentedCode) {
    check("the README error table lists $documentedCode", str_contains($readme, '| `' . $documentedCode . '` |'));
}
// Every asset library call in the README examples and the method table must name a real method and
// real parameters. Named arguments are checked too: a misspelt one is a fatal error in PHP, but only
// when that line runs, and nobody runs a README.
$assetCalls = [];
preg_match_all('/assets->([A-Za-z]+)\(([^()]*(?:\([^()]*\)[^()]*)*)\)/', $readme, $assetMatches, PREG_SET_ORDER);
foreach ($assetMatches as [, $method, $arguments]) {
    $assetCalls[] = [SparkRayAssets::class, $method, $arguments];
}
check('the README shows the asset library at all', count($assetCalls) >= 10, (string) count($assetCalls));
foreach ($assetCalls as [$class, $method, $arguments]) {
    $label = basename(str_replace('\\', '/', $class)) . "::$method";
    if (!method_exists($class, $method)) {
        check("the README's $label exists", false);
        continue;
    }
    $parameters = array_map(
        static fn (ReflectionParameter $p): string => $p->getName(),
        (new ReflectionMethod($class, $method))->getParameters(),
    );
    preg_match_all('/(?<![\w$>\'"])([a-zA-Z]+):(?!:)/', $arguments, $named);
    $unknown = array_diff($named[1], $parameters);
    check("the README's $label uses real argument names", $unknown === [], implode(',', $unknown) . " not in " . implode(',', $parameters));
}
foreach (AssetErrorReason::cases() as $documentedReason) {
    check("the README names the reason {$documentedReason->value}", str_contains($readme, '`' . $documentedReason->value . '`'));
}

/* -- 14. Redline scan ------------------------------------------------- */
echo "redlines\n";
// This used to read a stale copy living in another repository (sparkray-docs/public/examples/php/), so
// the whole section scanned something other than the file this package publishes - permanently green
// locally, while in CI that path did not exist at all, file_get_contents returned '', and all
// sixteen banned-word checks passed because nothing can be found in an empty string.
$sourcePath = __DIR__ . '/../src/SparkRayClient.php';
$source = (string) file_get_contents($sourcePath);
// Assert something was actually read first: an empty string would satisfy every banned-word check
// below, which is the worst part of the bug above - the guard was green while switched off.
check('the redline scan reads the published client source', strlen($source) > 10000, $sourcePath . ' read ' . strlen($source) . ' bytes');
// Third-party names are not listed here on purpose: a ban-list spelled out in a test is itself a copy
// of every name it bans. The workspace brand scanner covers names and pricing words across the whole
// tree and the git history. What this test pins down is structural and needs no list of names: every
// host the published source, README and examples link to is one this package means to send people to.
$allowedHosts = ['sparkray.ai', 'api.sparkray.ai', 'status.sparkray.ai', 'github.com', 'example.com', 'getcomposer.org'];
$linkedHosts = [];
$published = [$sourcePath, __DIR__ . '/../README.md', ...glob(__DIR__ . '/../examples/*.php')];
foreach ($published as $publishedFile) {
    preg_match_all('#https?://([A-Za-z0-9.-]+)#', (string) file_get_contents($publishedFile), $hostMatches);
    foreach ($hostMatches[1] as $host) {
        $linkedHosts[strtolower($host)] = basename($publishedFile);
    }
}
$foreignHosts = array_diff(array_keys($linkedHosts), $allowedHosts);
check('the published files link only to SparkRay, GitHub and placeholder hosts', $foreignHosts === [],
    implode(', ', $foreignHosts));
// Nothing in a public repository may be written in Chinese - not the code, not the comments, not the
// docblocks. This repository is read by developers worldwide, and a comment they cannot read is
// worse than no comment: it looks like documentation while explaining nothing.
//
// The scan covers every tracked text file rather than just the client, because the earlier version
// of this check only looked at one file and would have stayed green while the tests, the workflows
// and the examples drifted back.
$chineseHits = [];
foreach (sparkray_tracked_text_files(__DIR__ . '/..') as $trackedFile) {
    $contents = (string) file_get_contents($trackedFile);
    foreach (explode("\n", $contents) as $index => $line) {
        if (preg_match('/[\x{4e00}-\x{9fff}]/u', $line) === 1) {
            $chineseHits[] = basename($trackedFile) . ':' . ($index + 1) . ': ' . trim($line);
        }
    }
}
check('no Chinese anywhere in the repository', $chineseHits === [], implode(' | ', array_slice($chineseHits, 0, 3)));
// The counter-proof: a scan that reads nothing would pass the assertion above. This one fails if the
// file list ever comes back suspiciously short.
check('the Chinese scan actually reads the repository',
    count(sparkray_tracked_text_files(__DIR__ . '/..')) >= 8,
    (string) count(sparkray_tracked_text_files(__DIR__ . '/..')));

echo "\npassed {$passed}, failed {$failed}\n";
exit($failed === 0 ? 0 : 1);
