<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/SparkRayClient.php';

use SparkRay\CurlTransport;
use SparkRay\SparkRayError;
use SparkRay\SparkRayClient;
use SparkRay\StreamTransport;
use SparkRay\Transport;
use SparkRay\UploadContentType;

// Loopback tests: bypass the proxy, or libcurl sends even 127.0.0.1 through port 7890.
putenv('NO_PROXY=127.0.0.1,localhost');
putenv('no_proxy=127.0.0.1,localhost');
putenv('SPARKRAY_API_KEY=sk-sr-' . str_repeat('b', 48));

/**
 * Starts a real PHP built-in server and returns the port it listens on.
 *
 * This suite used not to run at all: it assumed somebody had already started a server on 8731,
 * while the repository contained neither the code to start one nor a tests/srv/ directory, so
 * `composer test` - the Tests step in CI - would fatal on the second suite.
 *
 * The kernel picks the port rather than hard-coding one: several sessions often run things on this
 * machine at once, a fixed port eventually collides, and a collision shows up as "connection
 * refused" - a phrase that points at the code under test rather than at the port.
 */
function sparkray_start_stub_server(): int
{
    $router = __DIR__ . '/srv/router.php';
    if (!is_file($router)) {
        fwrite(STDERR, "missing {$router}\n");
        exit(1);
    }

    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) {
        fwrite(STDERR, "could not probe for a free port: {$errstr}\n");
        exit(1);
    }
    $name = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    fclose($probe);

    $process = proc_open(
        escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg($router),
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        fwrite(STDERR, "the stub server would not start\n");
        exit(1);
    }
    register_shutdown_function(static function () use ($process): void {
        @proc_terminate($process);
        @proc_close($process);
    });

    // proc_open returning does not mean the port is listening yet; wait until it truly connects.
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $ready = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($ready !== false) {
            fclose($ready);
            return $port;
        }
        usleep(50_000);
    }
    fwrite(STDERR, "the stub server did not begin listening within 5 seconds\n");
    exit(1);
}

$port = sparkray_start_stub_server();
$base = "http://127.0.0.1:{$port}/api/v1";
$passed = 0;
$failed = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "  ok   $label\n"; }
    else { $failed++; echo "  FAIL $label" . ($detail === '' ? '' : " -- $detail") . "\n"; }
}

foreach (['CurlTransport' => new CurlTransport(), 'StreamTransport' => new StreamTransport()] as $name => $transport) {
    echo "$name\n";
    @unlink(__DIR__ . '/srv/flaky.count');
    $client = new SparkRayClient(baseUrl: $base, transport: $transport, sleeper: static fn (float $s) => usleep(1000));

    // A GET with an auth header genuinely crossed the network.
    $echo = $client->getTask('task_live');
    check("$name: GET reaches the server", $echo['method'] === 'GET');
    check("$name: the task is read from the unified endpoint", $echo['path'] === '/v1/tasks/task_live', (string) $echo['path']);
    check("$name: Authorization arrives", ($echo['headers']['authorization'] ?? '') === 'Bearer sk-sr-' . str_repeat('b', 48));
    check("$name: User-Agent arrives", str_starts_with($echo['headers']['user-agent'] ?? '', SparkRayClient::USER_AGENT_PRODUCT));

    // A POST with a JSON body.
    // The prompt deliberately mixes two-, three- and four-byte UTF-8 so that any re-encoding along
    // the way shows up here rather than in somebody's error message.
    $prompt = "a paper-cut city at dusk \u{2014} caf\u{e9}, \u{3c3}\u{3c6}\u{3ac}\u{3bb}\u{3bc}\u{3b1}, \u{1f6a7}";
    $echo = $client->quote('my/model/text-to-image', ['prompt' => $prompt]);
    check("$name: POST body round-trips", $echo['method'] === 'POST'
        && json_decode($echo['body'], true)['input']['prompt'] === $prompt);
    check("$name: Content-Type arrives", ($echo['headers']['content-type'] ?? '') === 'application/json');
    check("$name: UTF-8 is not escaped", str_contains($echo['body'], "caf\u{e9}"), $echo['body']);

    // The asset library uses two methods nothing else here does, PATCH and DELETE, and the only
    // header the client generates by itself. All three must survive a real socket on both transports.
    $echo = $client->assets->create(source: 'upload', fileId: 'fil_live', name: $prompt);
    check("$name: an asset save is a POST to /assets", $echo['method'] === 'POST' && str_ends_with($echo['path'], '/api/v1/assets'));
    check("$name: the generated Idempotency-Key arrives",
        str_starts_with($echo['headers']['idempotency-key'] ?? '', 'sparkray-'), json_encode($echo['headers']));
    check("$name: the save body round-trips", json_decode($echo['body'], true)['name'] === $prompt);
    $echo = $client->assets->update('sparkray://a/ast_live', favorite: true);
    check("$name: PATCH arrives with its body", $echo['method'] === 'PATCH'
        && str_ends_with($echo['path'], '/assets/ast_live') && json_decode($echo['body'], true) === ['favorite' => true],
        json_encode($echo));
    $echo = $client->assets->delete('ast_live');
    check("$name: DELETE arrives with no body", $echo['method'] === 'DELETE' && $echo['body'] === '', json_encode($echo));
    $echo = $client->assets->list(q: 'hero shot', favorite: false, source: 'upload', model: ['m/a', 'm/b']);
    parse_str((string) parse_url($echo['path'], PHP_URL_QUERY), $received);
    check("$name: the listing filters arrive decoded as sent",
        $received === ['source' => 'upload', 'q' => 'hero shot', 'favorite' => 'false', 'model' => 'm/b'], $echo['path']);
    check("$name: a repeatable filter arrives repeated", substr_count($echo['path'], 'model=') === 2, $echo['path']);

    // Retry: a 503 with Retry-After.
    $t0 = microtime(true);
    $result = (new ReflectionClass($client)) instanceof ReflectionClass ? null : null;
    $flaky = (function () use ($client) {
        $method = new ReflectionMethod($client, 'request');
        $method->setAccessible(true);
        return $method->invoke($client, 'GET', '/flaky', null, [], true);
    })();
    check("$name: a 503 with Retry-After is retried and then succeeds", $flaky['attempts'] === 2, json_encode($flaky));

    // Business codes.
    try {
        (function () use ($client) {
            $method = new ReflectionMethod($client, 'request');
            $method->setAccessible(true);
            return $method->invoke($client, 'GET', '/boom', null, [], true);
        })();
        check("$name: 40004 raises", false);
    } catch (SparkRayError $e) {
        check("$name: 40004 raises with code, msg and request_id",
            $e->businessCode === 40004 && $e->getMessage() === 'change aspect_ratio' && $e->requestId === 'r3');
    }

    // Transparent gzip response negotiation and decoding.
    $gz = (function () use ($client) {
        $method = new ReflectionMethod($client, 'request');
        $method->setAccessible(true);
        return $method->invoke($client, 'GET', '/gzip', null, [], false);
    })();
    check("$name: transparent gzip decoding works",
        ($gz['compressed'] ?? false) === true && str_contains(strtolower((string) ($gz['accept_encoding'] ?? '')), 'gzip'),
        json_encode($gz));

    // Bounded 8 MiB response ceiling aborts oversized bodies before OOM.
    try {
        $transport->send('GET', "http://127.0.0.1:{$port}/oversized", [], null, 10.0);
        check("$name: 8 MiB response body ceiling aborts oversized body", false, 'nothing was thrown');
    } catch (\SparkRay\SparkRayTransportError $e) {
        check("$name: 8 MiB response body ceiling aborts oversized body",
            str_contains($e->getMessage(), 'ceiling'), $e->getMessage());
    }
}

/* Persistent CurlHandle reuse, clean curl_reset after upload, and Fiber/re-entrancy safety. */
echo "CurlTransport pooling and re-entrancy\n";
$pooled = new CurlTransport();
$poolClient = new SparkRayClient(baseUrl: $base, transport: $pooled, sleeper: static fn (float $s) => usleep(1000));
$poolClient->getTask('pool_1');
check('CurlTransport pools 1 idle handle after first request', $pooled->idleHandleCount() === 1);
$idleProp = new ReflectionProperty(CurlTransport::class, 'idleHandles');
$firstHandleId = spl_object_id($idleProp->getValue($pooled)[0]);
$poolClient->getTask('pool_2');
$secondHandleId = spl_object_id($idleProp->getValue($pooled)[0]);
check('CurlTransport reuses the exact same CurlHandle across sequential calls',
    $firstHandleId === $secondHandleId && $pooled->idleHandleCount() === 1);

// Re-entrancy / Fiber safety: concurrent checkouts must never share the same CurlHandle.
$checkout = new ReflectionMethod(CurlTransport::class, 'checkoutHandle');
$h1 = $checkout->invoke($pooled);
check('checkout removes handle from idle pool while in flight', $pooled->idleHandleCount() === 0);
$h2 = $checkout->invoke($pooled);
check('concurrent checkout allocates a distinct CurlHandle (re-entrancy safe)',
    spl_object_id($h1) !== spl_object_id($h2));
unset($h1, $h2);

if (class_exists(Fiber::class)) {
    $fiberResults = [];
    $f1 = new Fiber(static function () use ($poolClient, &$fiberResults): void {
        Fiber::suspend();
        $fiberResults[] = $poolClient->getTask('fiber_1')['path'];
    });
    $f2 = new Fiber(static function () use ($poolClient, &$fiberResults): void {
        Fiber::suspend();
        $fiberResults[] = $poolClient->getTask('fiber_2')['path'];
    });
    $f1->start();
    $f2->start();
    $f1->resume();
    $f2->resume();
    check('CurlTransport works cleanly across PHP Fibers without corrupting handles',
        $fiberResults === ['/v1/tasks/fiber_1', '/v1/tasks/fiber_2'] && $pooled->idleHandleCount() === 1,
        json_encode($fiberResults));
}

// Oversized abort discards the dirty handle instead of returning it to the pool.
$pooled->close();
check('close() releases every idle CurlHandle', $pooled->idleHandleCount() === 0);
try {
    $pooled->send('GET', "http://127.0.0.1:{$port}/oversized?bytes=" . (8 * 1024 * 1024 + 65536), [], null, 10.0);
} catch (\SparkRay\SparkRayTransportError $e) {
    check('oversized abort marks SparkRayTransportError as non-retryable', !$e->isRetryable());
}
check('aborted oversized transfer does not return handle to idle pool', $pooled->idleHandleCount() === 0);

// Large (>8 MiB) SSE stream via collectStream completes in full on both CurlTransport and StreamTransport.
foreach (['CurlTransport' => new CurlTransport(), 'StreamTransport' => new StreamTransport()] as $name => $tr) {
    $streamClient = new SparkRayClient(baseUrl: $base, transport: $tr, sleeper: static fn (float $s) => usleep(1000));
    $streamRes = $streamClient->collectStream('pub/text-model/chat', ['messages' => [['role' => 'user', 'content' => 'hi']]]);
    check("$name: collectStream completes >8 MiB SSE stream without truncation",
        strlen($streamRes->text) === 750 * 12000 && $streamRes->taskId === 'sr_stream_big',
        'len=' . strlen($streamRes->text));
}

// Non-idempotent POST without Idempotency-Key must NOT be silently resent by libcurl when the
// server reads the full POST and closes the socket with zero bytes after a warm keep-alive GET.
echo "non-idempotent POST disconnect guard\n";
$postCountFile = tempnam(sys_get_temp_dir(), 'srpost');
file_put_contents($postCountFile, '0');
$kaScript = tempnam(sys_get_temp_dir(), 'srkasrv') . '.php';
file_put_contents($kaScript, <<<'PHPSRV'
<?php
$port = (int) $argv[1];
$countFile = $argv[2];
$srv = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if ($srv === false) { exit(1); }
$deadline = microtime(true) + 5.0;
while (microtime(true) < $deadline) {
    $conn = @stream_socket_accept($srv, 0.5);
    if ($conn === false) { continue; }
    stream_set_timeout($conn, 2);
    while (!feof($conn)) {
        $reqLine = fgets($conn);
        if ($reqLine === false || trim($reqLine) === '') { break; }
        $contentLength = 0;
        while (($hdr = fgets($conn)) !== false) {
            if ($hdr === "\r\n" || $hdr === "\n") { break; }
            if (stripos($hdr, 'content-length:') === 0) {
                $contentLength = (int) trim(substr($hdr, 15));
            }
        }
        $read = 0;
        while ($read < $contentLength && !feof($conn)) {
            $buf = fread($conn, $contentLength - $read);
            if ($buf === false || $buf === '') { break; }
            $read += strlen($buf);
        }
        if (str_starts_with($reqLine, 'GET ')) {
            $body = '{"taskId":"warm","state":"succeeded"}';
            fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: keep-alive\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
            fflush($conn);
            continue;
        }
        if (str_starts_with($reqLine, 'POST ')) {
            $n = ((int) @file_get_contents($countFile)) + 1;
            file_put_contents($countFile, (string) $n);
            // Close immediately after reading full POST with zero response bytes.
            fclose($conn);
            break;
        }
        fclose($conn);
        break;
    }
}
fclose($srv);
PHPSRV
);
$kaProbe = @stream_socket_server('tcp://127.0.0.1:0', $kaErrno, $kaErrstr);
if ($kaProbe !== false) {
    $kaName = (string) stream_socket_get_name($kaProbe, false);
    $kaPort = (int) substr($kaName, strrpos($kaName, ':') + 1);
    fclose($kaProbe);
    $kaProc = proc_open(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($kaScript) . ' ' . $kaPort . ' ' . escapeshellarg($postCountFile),
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $kaPipes,
    );
    if (is_resource($kaProc)) {
        for ($i = 0; $i < 40; $i++) {
            $ready = @fsockopen('127.0.0.1', $kaPort, $e1, $e2, 0.1);
            if ($ready !== false) { fclose($ready); break; }
            usleep(50_000);
        }
        $kaCurl = new CurlTransport();
        $kaClient = new SparkRayClient(baseUrl: "http://127.0.0.1:{$kaPort}", transport: $kaCurl, maxRetries: 0);
        $warm = $kaClient->getTask('warm');
        check('warm keep-alive GET succeeds before non-idempotent POST', ($warm['taskId'] ?? '') === 'warm');
        try {
            $kaClient->collectStream('m/chat', ['messages' => [['role' => 'user', 'content' => 'hi']]]);
            check('early disconnect on non-idempotent collectStream raises transport error', false);
        } catch (\SparkRay\SparkRayTransportError) {
            check('early disconnect on non-idempotent collectStream raises transport error', true);
        }
        $postCount = (int) trim((string) file_get_contents($postCountFile));
        check('libcurl sends non-idempotent POST without Idempotency-Key strictly ONCE', $postCount === 1, 'posts=' . $postCount);
        @proc_terminate($kaProc);
        @proc_close($kaProc);
    }
}
@unlink($postCountFile);
@unlink($kaScript);

/* The upload leg: really PUT bytes at the loopback "storage", checking streaming and header
   forwarding one by one. */
echo "upload (CurlTransport, streaming)\n";
$payload = random_bytes(300_000);
$tmp = tempnam(sys_get_temp_dir(), 'sparkrayup') . '.mp4';
file_put_contents($tmp, $payload);

final class TicketTransport implements Transport
{
    public array $calls = [];
    public function __construct(private Transport $inner, private string $storageUrl) {}
    public function send(string $method, string $url, array $headers, $body, float $timeoutSeconds): \SparkRay\HttpResponse
    {
        $this->calls[] = $url;
        if (str_ends_with($url, '/common/upload-url')) {
            return new \SparkRay\HttpResponse(200, [], json_encode(['code' => 200, 'msg' => 'success', 'request_id' => 'r',
                'data' => ['fileId' => 'fil_live', 'key' => 'sparkray://f/fil_live', 'uploadUrl' => $this->storageUrl,
                    'method' => 'PUT', 'headers' => ['Content-Type' => 'video/mp4', 'x-amz-checksum-mode' => 'ENABLED'],
                    'expiresAt' => 'x', 'maxBytes' => 94371840]]));
        }
        if (str_ends_with($url, '/commit')) {
            return new \SparkRay\HttpResponse(200, [], json_encode(['code' => 200, 'msg' => 'success', 'request_id' => 'r',
                'data' => ['fileId' => 'fil_live', 'status' => 'ready', 'bytes' => 300000, 'contentType' => 'video/mp4',
                    'sha256' => str_repeat('a', 64), 'uri' => 'sparkray://f/fil_live', 'expiresAt' => 'x']]));
        }
        return $this->inner->send($method, $url, $headers, $body, $timeoutSeconds);
    }
}

@unlink(__DIR__ . '/srv/received.bin');
$uploadCurl = new CurlTransport();
$transport = new TicketTransport($uploadCurl, "http://127.0.0.1:{$port}/storage/put");
$client = new SparkRayClient(baseUrl: $base, transport: $transport, sleeper: static fn (float $s) => usleep(1000));
$file = $client->uploadFile($tmp);
check('uploadFile commits and returns the URI', $file['uri'] === 'sparkray://f/fil_live');
$received = (string) @file_get_contents(__DIR__ . '/srv/received.bin');
check('every byte arrived intact over a real PUT', $received === $payload,
    sprintf('sent=%d received=%d', strlen($payload), strlen($received)));
$sentHeaders = json_decode((string) @file_get_contents(__DIR__ . '/srv/received-headers.json'), true) ?: [];
check('ticket headers arrived verbatim',
    ($sentHeaders['content-type'] ?? '') === 'video/mp4' && ($sentHeaders['x-amz-checksum-mode'] ?? '') === 'ENABLED',
    json_encode($sentHeaders));
check('no Authorization reached the storage host', !isset($sentHeaders['authorization']), json_encode(array_keys($sentHeaders)));
check('Content-Length was set from the stream', (string) ($sentHeaders['content-length'] ?? '') === (string) strlen($payload));
check('Expect: 100-continue suppressed', !isset($sentHeaders['expect']));
unlink($tmp);

// Verify curl_reset() cleanly clears CURLOPT_UPLOAD / CURLOPT_INFILE before a subsequent GET reuses the handle.
$afterUpload = $uploadCurl->send('GET', "http://127.0.0.1:{$port}/v1/tasks/after_upload", [], null, 5.0);
$afterJson = json_decode($afterUpload->body, true);
check('reusing CurlTransport after streaming upload cleanly resets CURLOPT_INFILE/UPLOAD',
    $afterUpload->status === 200 && ($afterJson['method'] ?? '') === 'GET' && ($afterJson['body'] ?? '') === ''
    && $uploadCurl->idleHandleCount() === 1,
    $afterUpload->body);

/* baseUrl validation */
echo "baseUrl validation\n";
foreach ([
    'http://api.sparkray.ai/api/v1' => 'HTTPS',
    'https://user:pw@api.sparkray.ai/api/v1' => 'credentials',
    'https://api.sparkray.ai/api/v1?x=1' => 'query',
    'not-a-url' => 'absolute',
] as $bad => $needle) {
    try { new SparkRayClient(baseUrl: $bad, transport: new CurlTransport()); check("rejects $bad", false); }
    catch (InvalidArgumentException $e) { check("rejects $bad", str_contains($e->getMessage(), $needle), $e->getMessage()); }
}
try { new SparkRayClient(baseUrl: 'http://localhost:8731/api/v1', transport: new CurlTransport()); check('allows http on loopback', true); }
catch (Throwable $e) { check('allows http on loopback', false, $e->getMessage()); }

echo "\npassed {$passed}, failed {$failed}\n";
exit($failed === 0 ? 0 : 1);
