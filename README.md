<div align="center">

# sparkray/sparkray-php

**Official PHP SDK for [SparkRay](https://sparkray.ai)** — image, video, audio and text models behind one API.

[Get a key](https://sparkray.ai) · [Models](https://sparkray.ai/models) · [Docs](https://sparkray.ai/docs) · [Status](https://status.sparkray.ai)

</div>

---

SparkRay is direct USD pay-as-you-go: every request is metered and billed in US dollars. Media
generation is asynchronous — you quote a request for free, create the task (this is the paid step),
then wait for it or receive a webhook, and read the result.

This package wraps that workflow for PHP 8.1+: model catalogue, free quotes with a fail-closed spend
guard, task creation and polling, uploads, the asset library, balance and usage, streamed text
answers, typed errors with a bounded retry policy, and webhook signature verification. It is a single file with no library
dependencies.

## Install

Install from Packagist with Composer.

```bash
composer require sparkray/sparkray-php
```

Or skip Composer entirely — the client is one file:

```bash
git clone https://github.com/sparkray-ai/sparkray-php
```

```php
require_once __DIR__ . '/sparkray-php/src/SparkRayClient.php';
```

Requires PHP 8.1+, `ext-json` and `ext-hash`. `ext-curl` is used when present; otherwise the client
falls back to the `https://` stream wrapper.

The client reads the API key from the environment and from nowhere else:

```bash
export SPARKRAY_API_KEY="sk-sr-..."
```

## 1. Check the connection (free, read-only)

```php
use SparkRay\SparkRayClient;

$client = new SparkRayClient();                      // reads SPARKRAY_API_KEY

$catalogue = $client->listModels(modality: 'image');
foreach ($catalogue['items'] as $model) {
    echo $model['model'], "\n";
}

$detail = $client->getModel('MODEL_ID_FROM_CATALOG'); // includes its inputSchema
```

Reading the catalogue needs no key permission and costs nothing, so it is the first call to make with
a new key. Take model IDs from it rather than hard-coding them, and build each request's `input` from
that model's `inputSchema` — every model has its own fields.

Every call returns the decoded response as a plain associative array: `$quote['amountUsd']`, never
`$quote->amountUsd`.

## 2. Quote (free)

```php
use SparkRay\SparkRayClient;

$input = ['prompt' => 'a lantern in fog'];
$quote = $client->quote('MODEL_ID_FROM_CATALOG', $input);
echo $quote['amountUsd'], " USD\n";                  // what this exact input would reserve

// The spend guard every paid run applies; throws when the run would not be allowed.
$check = SparkRayClient::checkQuote($quote, maxCostUsd: '0.50');
echo $check->expectedCost, "\n";
```

A quote is an estimate, not a locked price. It reserves nothing and creates nothing. `amountUsd` is a
decimal USD string; some models add `maxAmountUsd`, the worst case. `checkQuote()` is the spend guard:

- a quote is usable only when `amountUsd` (or `amount`) parses as a decimal above zero — anything else
  throws `SparkRayQuoteUnusableError`, and a missing amount is never read as zero;
- the worst case is `max(amountUsd, maxAmountUsd)`, and a worst case above your ceiling throws
  `SparkRayBudgetExceededError`;
- the returned `expectedCost` is the quoted amount exactly as sent, ready for the create.

## 3. Run it (paid, opt-in)

```php
$task = $client->run('MODEL_ID_FROM_CATALOG', $input, maxCostUsd: '0.50');
```

`run()` quotes, applies the spend guard, creates the task with `expectedCost` set to the quoted
amount, and waits for the result. There is no parameter that skips the price check. If the price rose
between the quote and the create, the server refuses with 409 and `run()` throws
`SparkRayPriceChangedError` — nothing was created, and nothing is resubmitted for you. Pass
`wait: false` to get the accepted task back instead of waiting.

The same flow, step by step:

```php
use SparkRay\SparkRayClient;

$idempotencyKey = SparkRayClient::idempotencyKey();  // keep it with the request
$check = SparkRayClient::checkQuote($client->quote($model, $input), maxCostUsd: '0.50');

$accepted = $client->createTask(
    model: $model,
    input: $input,
    idempotencyKey: $idempotencyKey,
    expectedCost: $check->expectedCost,
    webhookUrl: 'https://example.com/hooks/sparkray',  // optional, public HTTPS only
);
$task = $client->waitForTerminal($accepted['taskId'], raiseOnFailure: true);
```

`createTask()` answers HTTP 202 with a top-level `taskId`; its `estimatedCost` is the amount reserved,
not the final charge. Every create carries an `Idempotency-Key` (one is generated when you pass none),
and the client's own retries reuse it. If you resend after an uncertain outcome, resend under the same
key: the same key with the same request returns the original task instead of creating a second one.
A changed request needs a new key.

When `run()`, `createTask()` or `retryTask()` fails, the error says what is left to recover:

```php
use SparkRay\SparkRayError;

try {
    $task = $client->run($model, $input, maxCostUsd: '0.50');
} catch (SparkRayError $error) {
    if ($error->taskId() !== null) {
        // The task exists and is billed normally. Read it with this ID; do not run it again.
        $task = $client->waitForTerminal($error->taskId(), raiseOnFailure: true);
    } elseif ($error->outcomeUnknown()) {
        // It may exist. The identical request under the same key returns it, or creates it once.
        $accepted = $client->createTask(
            $model,
            $input,
            idempotencyKey: $error->idempotencyKey(),
            expectedCost: $error->expectedCost(),
        );
    } else {
        throw $error;                                // a clear refusal: nothing was created
    }
}
```

`examples/run-example.php` is this flow as a script; it only quotes unless you pass both `--max-cost`
and `--pay`.

## 4. Read the result

```php
use SparkRay\SparkRayClient;

$text = SparkRayClient::outputText($task);           // null when the task produced no text
foreach (SparkRayClient::readyAssets($task) as $asset) {
    echo $asset['url'], "\n";                        // signed and short-lived: use it, never store or log it
}
$output = $task['output'] ?? null;                   // the full, model-specific output
```

The task record carries `state`, `cost`, `settled`, `contentState` and, while outputs are retained,
`output`. The shape of `output` is model-specific: result lists commonly sit under a key such as
`assets`, `images`, `videos` or `audios`. `readyAssets()` reads `output.assets`; for any other shape,
read `$task['output']` directly. `createDownloadUrl($taskId, $key)` mints a fresh short-lived link for
an output that is still retained.

`cost` is the amount reserved while `settled` is false, and the final charge once `settled` is true.
Terminal and downloadable are separate facts: a finished task whose content was purged has
`contentState: purged` and no `output`.

### Waiting

`waitForTerminal()` polls `GET /v1/tasks/{id}` from about two seconds, backing off progressively to twenty, until the
state is `succeeded`, `failed`, `expired` or `canceled`. Without `timeoutSeconds` it waits until the
task's `deadlineAt` plus 60 seconds. Transient poll errors are retried inside that budget.

- Running out of time throws `SparkRayWaitTimeoutError`, whose `$taskId` names the task. The task keeps
  running and is billed normally: resume polling with that ID, never resubmit.
- `errorCode: review_pending` on a task that is not terminal means the submission is being verified.
  The task exists; keep polling. `SparkRayClient::isReviewPending($task)` tells you when that is the case.
- With `raiseOnFailure: true`, `failed`, `expired` and `canceled` throw `SparkRayTaskFailedError`
  exposing `$taskId`, `$state`, `$errorCode`, `$errorMessage`, `$settled` and `$cost`. Without it the
  record is returned and you branch on `state`.

For anything long, prefer a webhook to a PHP worker blocked in a polling loop.

## Errors and retries

Every failure of an API call is a `SparkRayError` carrying `$status`, `$errorCode`, `$errorType`, `$businessCode`, `$reason`, `$requestId` and `$retryAfterSeconds`.

The API answers in two dialects and both end up there: `/v1/*` errors carry a string `$errorCode`
and `$errorType`; `/api/v1/*` envelopes carry a numeric `$businessCode` (which is not the HTTP status)
and, sometimes, a machine-readable `$reason`. `$requestId` is what support needs. Branch on the class
or the codes, never on the message.

| Code | Class | What to do |
| --- | --- | --- |
| `40004` | `SparkRayInvalidRequestError` | this parameter combination is not supported; change the named parameter |
| `40201` | `SparkRayInsufficientBalanceError` | top up, then resubmit |
| `40202` | `SparkRaySpendCapExceededError` | a key or workspace spend cap is reached; raise it or wait for the window |
| `40301` | `SparkRayModelNotAllowedError` | widen the key's model scope |
| `40302` | `SparkRayIpNotAllowedError` | call from an allowed address |
| `40303` | `SparkRayModelUnavailableError` | the model is not available on this account; use another one |
| `40310` | `SparkRayEmailNotVerifiedError` | verify the account's email address; uploads, imports and new keys need it |
| `40901` | `SparkRayPriceChangedError` | nothing was created; quote again and decide |
| `42901` | `SparkRayConcurrencyLimitError` | too many active tasks; wait for a running one to finish |

The same classes are used for the `/v1/*` dialect, where they are recognised from `$errorCode` or, when
it is not specific enough, the message. By HTTP status: 401 `SparkRayAuthenticationError`, 403
`SparkRayPermissionError` (the key lacks a permission for the route — topping up does not help; the four
403 classes above extend it), 404 `SparkRayNotFoundError`, 409
`SparkRayConflictError` (or `SparkRayIdempotencyConflictError` when a key was reused for a different
request), 410 `SparkRayGoneError`, 429 `SparkRayRateLimitError`, 5xx `SparkRayServerError` (or
`SparkRayPricingUnavailableError` when a quote or create answers 503). No HTTP response at all is a
`SparkRayTransportError`; a local deadline is a `SparkRayTimeoutError`.

Envelope errors may carry one of these `$reason` values: `ASSET_UNAVAILABLE`, `CONFLICT`,
`INVALID_FILTER`, `LIBRARY_FULL`, `QUOTE_REQUIRED`, `RETRY_IN_BATCH` and `RETRY_UNAVAILABLE`. The
`AssetErrorReason` enum lists them; `$reason` keeps any other value the server sends unchanged, so keep
a default branch.

```php
use SparkRay\SparkRayError;
use SparkRay\SparkRayInsufficientBalanceError;
use SparkRay\SparkRayPriceChangedError;

try {
    $task = $client->run($model, $input, maxCostUsd: '0.50');
} catch (SparkRayPriceChangedError $error) {
    // Nothing was created. Quote again and decide.
} catch (SparkRayInsufficientBalanceError $error) {
    // Top up, then resubmit.
} catch (SparkRayError $error) {
    error_log($error->describe());                   // one line, never contains the API key
    echo $error->guidance(), "\n";                   // what to do about it
}
```

**Automatic retries** are bounded: two by default (`maxRetries`), with exponential backoff and jitter
from 0.5 seconds, capped at 8 seconds. A `Retry-After` is honoured when present; one longer than 60
seconds (`maxRetryAfterSeconds`) is not slept through — the error comes back with its
`$retryAfterSeconds`. Reads, quotes, the content purge, and creates or retries (which always carry an
idempotency key, reused on every attempt) are retried on network errors, 429 and
500/502/503/504. 402, 403, 404 and 409 are never retried, nor is a 429 for too many active tasks,
nor is a stream.

All attempts share one **time budget**: 30 seconds per call, 40 for a create
(`CREATE_TIMEOUT_SECONDS`), 50 for a prompt rewrite, or `requestTimeoutSeconds` for all when you set it. An attempt that uses
the whole budget is not repeated; the call ends in a `SparkRayTimeoutError`, and for a create
`outcomeUnknown()` is then true.

## Webhooks

Pass `webhookUrl` (public HTTPS) to `createTask()` or `run()`, then verify every delivery before
trusting it:

```php
use SparkRay\SparkRayWebhook;
use SparkRay\SparkRayWebhookError;

$secret = getenv('SPARKRAY_WEBHOOK_SECRET') ?: '';
try {
    $delivery = SparkRayWebhook::verifyRequest($secret);  // raw php://input + X-SparkRay-* headers
} catch (SparkRayWebhookError $error) {
    http_response_code(400);                         // $error->reason says why; do not process it
    exit;
}
http_response_code(200);                             // acknowledge first, then do the slow work

if ($delivery->isTest()) {
    exit;
}
$state = $delivery->state();                         // task.failed covers failed, expired and canceled
```

Inside a framework that has already read the body, hand over the exact bytes it received:

```php
$delivery = SparkRayWebhook::verifyRequest(
    secret: $secret,
    server: $_SERVER,
    rawBody: $rawBody,
);
```

- Events are `task.succeeded`, `task.failed` and `webhook.test`. A delivery exposes `$event`,
  `$taskId`, `$deliveryId`, `$timestamp` and the decoded `$payload`.
- The signature is `X-SparkRay-Signature: v1=<hex>`, the HMAC-SHA256 of `"<timestamp>.<raw body>"`
  keyed with your webhook secret. During a secret rotation `X-SparkRay-Previous-Signature` is sent
  too; a delivery is accepted when either matches. Timestamps more than 300 seconds away are refused
  (`toleranceSeconds` changes that).
- Deliveries may be repeated: deduplicate on `$delivery->deliveryId`. Treat a delivery as a hint and
  re-read the task with `$client->getTask($taskId)` before acting on money or files.
- Three mistakes this class avoids: verifying a re-encoded body (`json_encode(json_decode(...))`
  changes the bytes), comparing signatures with `==` (it uses `hash_equals`), and skipping the
  timestamp check (a captured delivery could be replayed forever).

`examples/webhook-receiver.php` is a complete receiver; `php examples/webhook-receiver.php --self-test`
checks it offline.

## Spend safety

- **Quote first; it is free.** `checkQuote()` and `run()` refuse to spend when the quote has no usable
  price or its worst case is above your ceiling. Nothing is created in either case.
- **Guard the create.** A create sent with `expectedCost` is refused (409, `SparkRayPriceChangedError`)
  rather than reserving more. Neither `run()` nor anything else in this package resubmits at a higher
  price.
- **Keep one idempotency key per submission** and reuse it for every resend; a lost response does not
  prove the task was not created.
- **A task that succeeds is charged**, even when the result disappoints. `retryTask($taskId,
  expectedCost: ...)` creates a new paid task from a retained request.
- **Money is a decimal string.** Compare amounts with `SparkRayClient::compareUsd()`, or convert them
  to integer nano-dollars with `SparkRayClient::parseUsd()`; never cast them to float.
- `purgeTask($taskId)` permanently removes a settled task's inputs and outputs; billing records stay.
  It is not a cancel — there is no cancel endpoint.

## Uploads

```php
$uploaded = $client->uploadFile('/path/to/reference.png');
$input = ['prompt' => 'slow dolly in', 'image_url' => $uploaded['uri']];  // field name from inputSchema
```

`uploadFile()` asks for an upload ticket, PUTs the bytes straight to storage (streamed with
`ext-curl`, without the API key) and commits them. The committed `sparkray://f/…` URI is what goes into
the input. Uploads are temporary — at most 24 hours; save a file to the asset library to keep it. The
type is inferred from the extension, or pass `UploadContentType::Pdf` and friends (or any media type
string) explicitly. The ticket's `maxBytes` is the limit the server enforces. LoRA weights
(`.safetensors`, `UploadContentType::Lora`) go into `loras[].path`; raise `uploadTimeoutSeconds` on the
client for large files.

## Asset library

Use `listModelIds()` for the bare model list and `importFile($url)` to import a direct file URL.
Check storage with `getAssetsUsage()`, page through Cast with
`listAssetEntities(kind: 'character', cursor: $cursor)` and fetch references with `getAssetEntity($id)`.
For a paid rewrite use `enhancePrompt($prompt, taskType: 'text-to-image', approach: 'expand', look: 'anime')`.
Before rewriting, check `GET /console/v1/catalog/prompt-enhance` and approve the current
`maxCostUsd` reservation. Generation is a separate paid request. When a rewrite fails with
`outcomeUnknown()`, it may have been charged: send the identical request with
`idempotencyKey: $error->idempotencyKey()`, and a finished rewrite comes back at no extra cost. A 409
means it is still running or failed; a failed rewrite is not charged, and needs a new key.

Saved files get a stable `sparkray://a/<id>` URI that works in any media field of model inputs sent
with keys of the same workspace, until the asset is deleted. Reading needs the key's `read_assets`
permission and changing needs `manage_assets`.

```php
use SparkRay\AssetSource;

$hero = $client->assets->create(source: AssetSource::TaskOutput, taskId: 'sr_...', key: 'out-0', name: 'Hero portrait');
$voice = $client->assets->uploadFile('/path/to/voice-sample.wav');

foreach ($client->assets->iterAll(kind: 'image', q: 'portrait') as $saved) {
    echo $saved['uri'], ' ', $saved['name'], "\n";
}

$client->assets->update($hero['uri'], favorite: true, tags: ['hero']);
$favorites = $client->assets->list(favorite: true, sort: 'name');
$fresh = $client->assets->get($hero['uri']);
$client->assets->delete($voice['uri']);
```

| Method | Returns |
| --- | --- |
| `assets->create(source:, taskId:, key:, fileId:, name:, idempotencyKey:)` | The saved asset. `source` is `task_output` (with `taskId`, and `key` when the task has several outputs) or `upload` (with `fileId`) |
| `assets->uploadFile($path, name:, contentType:)` | Uploads with `uploadFile()`, then saves; the saved asset |
| `assets->list(kind:, source:, q:, favorite:, model:, tag:, sort:)` | Every match in one response: `items`, `usage`, `limits`, `nextCursor` |
| `assets->iterAll(...)` | A generator over every match, with the same filters as `list` |
| `assets->get($assetId)` | One asset with a fresh `previewUrl` |
| `assets->update($assetId, name:, favorite:, tags:)` | The updated asset; only what you pass changes, the `uri` stays |
| `assets->delete($assetId)` | `['id' => ..., 'deleted' => true]`; the `uri` stops working in new requests |

- `$assetId` may be the bare `ast_…` ID or the `sparkray://a/…` URI. An empty ID, a blank filter, an
  unknown `sort` or `source`, or a save that mixes two sources throws `InvalidArgumentException`
  before anything is sent.
- `sort` is `AssetSort::Recent` (the default, newest first), `Oldest`, `Name` or `Size`, or the same
  values as strings. `favorite: false` lists only the assets that are not favorites.
- Every save carries an `Idempotency-Key`; pass your own `idempotencyKey` to replay a save safely
  after an uncertain response.
- `previewUrl` is a private, short-lived preview. Show it; store `uri`.
- A full library is refused with reason `LIBRARY_FULL`; an output or upload that is gone with
  `ASSET_UNAVAILABLE`.

## Balance, usage and history

```php
$balance = $client->getBalance();                    // balance, available, held: USD strings
$usage = $client->getUsage('2026-12-01', '2026-12-07');  // UTC dates, both inclusive

foreach ($client->iterTasks(state: 'succeeded', from: '2026-12-01') as $record) {
    echo $record['taskId'], ' ', $record['cost'], "\n";
}
```

- `getBalance()` needs the key's `read_balance` permission. `held` is reserved by tasks that have not
  settled; it is neither spent nor available.
- `getUsage()` needs `read_usage`. Without dates it covers the last 30 days; `totalSpend` sums settled
  charges only.
- `listTasks()` returns one page as `{object, data, has_more, next_cursor}`; `iterTasks()` follows
  `next_cursor` for you, repeating every filter (`state`, `model`, `from`, `to`, `id`, `q`, `limit`).
  Both need `read_tasks`.
- A key only sees the tasks it created itself; another key's task ID answers 404.

## Text models

```php
use SparkRay\SparkRayStreamError;

try {
    $answer = $client->collectStream('TEXT_MODEL_ID_FROM_CATALOG', [
        'messages' => [['role' => 'user', 'content' => 'Name three uses for a lantern.']],
    ]);
    echo $answer->text, "\n";
} catch (SparkRayStreamError $error) {
    // The answer did not complete: $error->partialText arrived, $error->taskId holds the charge.
}
```

`collectStream()` runs a text model through the streamed endpoint (paid) and returns once the stream
has ended: `$answer->text` is the whole answer, `$answer->chunks` the chat-completion chunks as
received, and `$answer->taskId` the task that holds the charge. It does not hand you tokens one by one.
It is never retried — a retry is a second paid request. A failure before the stream starts is the same
typed error as any other call; an `error` event inside the stream, or a response that is not an event
stream, throws `SparkRayStreamError`; a stream that ends without its `[DONE]` marker throws
`SparkRayStreamInterruptedError`. Both keep `$partialText` and `$taskId`.

For token-by-token output and the other OpenAI-compatible endpoints under `https://api.sparkray.ai/v1`
(chat completions, responses, messages, embeddings, speech, images, videos), point an
OpenAI-compatible PHP client at that base URL. To show a chat model a local image, video or audio
file, upload it with this package and put the returned `sparkray://f/…` URI into the content part.

## Troubleshooting

- **`SPARKRAY_API_KEY is not set`** — export it in the environment of the PHP process. Under PHP-FPM,
  pass it through the pool configuration; the client also reads `$_SERVER`.
- **401** — the key is missing, malformed, revoked or expired. Run `php examples/check-connection.php`.
- **403 "this key lacks the … permission"** — change the key's permissions in the console; topping up
  does not help.
- **403 `SparkRayEmailNotVerifiedError`** — uploads, file imports and new keys need a verified email
  address. Running models is not affected, and the same key works once the address is verified.
- **404 for a task you just created** — it was created with another key.
- **409 `SparkRayPriceChangedError`** — quote again. **409 `SparkRayIdempotencyConflictError`** — the
  key was used for a different request; resend the original request, or the new one under a new key.
- **`SparkRayWaitTimeoutError`**, or any error with a `taskId()` — the task is still running. Call
  `waitForTerminal()` again with that ID.
- **Webhook `invalid_signature`** — the body was re-encoded before verification, or the secret is not
  the one that signed it. **`stale_timestamp`** — the server clock is off; sync it.
- **Behind an egress proxy** — `ext-curl` honours `https_proxy`; the stream-wrapper fallback does not.

## Examples

| Script | What it does |
| --- | --- |
| `php examples/check-connection.php` | Lists the models the key can call. Free. |
| `php examples/quote.php <model-id> "<prompt>" [max-cost]` | Quotes one request and applies the spend guard. Free. |
| `php examples/run-example.php <model-id> "<prompt>"` | Quotes; with `--max-cost=USD --pay` it creates the task (paid) and waits. |
| `php examples/webhook-receiver.php --self-test` | Verifies a signed test delivery offline; serve it with `php -S` for real ones. |

## Links

- [Documentation](https://sparkray.ai/docs)
- [API reference](https://sparkray.ai/docs/api-reference)
- The API contract this package follows is pinned at `contracts/openapi.yaml`.

---

<div align="center">
<sub>

Also available in [TypeScript](https://github.com/sparkray-ai/sparkray-sdk) · [Python](https://github.com/sparkray-ai/sparkray-python) · [Go](https://github.com/sparkray-ai/sparkray-go) · **PHP** · [Java](https://github.com/sparkray-ai/sparkray-java)

</sub>
</div>
