# Changelog

## Unreleased

### Added

- `SparkRayError::taskId()`, `idempotencyKey()`, `outcomeUnknown()` and `expectedCost()`. Every error
  `run()` raises after the task was accepted names the task, and every error of a create (`createTask()`,
  `retryTask()`, `run()`) reports the key it used, generated or not. `outcomeUnknown()` says the task may
  exist; resending the identical request under that key returns it instead of paying twice.
  `enhancePrompt()` errors carry the key and `outcomeUnknown()` too, so a rewrite that may have been charged
  can be fetched under its key instead of paid again.
- `SparkRayModelUnavailableError` (40303) and `SparkRayEmailNotVerifiedError` (40310), both
  `SparkRayPermissionError`s.
- `SparkRayClient::CREATE_TIMEOUT_SECONDS` and `ENHANCE_TIMEOUT_SECONDS`.

### Changed

- Creates get 40 seconds by default instead of 30, because the server can take almost 30 to accept a
  task. `requestTimeoutSeconds` is now nullable and still applies to every call when given, creates included.
- `enhancePrompt()` gets 50 seconds by default instead of 30, because the server can work on a rewrite for 40.
- The message and `guidance()` of these errors say how to recover when a task exists or may exist, and
  that a failed rewrite needs a new key.
- A create whose success response carries no task ID throws with the key, also from `createTask()` and
  `run(wait: false)`; the ID is read from `X-SparkRay-Task-Id` first.
- `run()` refuses a malformed idempotency key before the quote.

### Fixed

- `run()` no longer drops the ID of a paid task when a poll is refused or the record is unreadable.
- A 402 with `insufficient_balance` is a `SparkRayInsufficientBalanceError` whatever its message says.
- An unverified email address and a model that is not available on the account are no longer reported as
  a missing key permission.
- The documentation no longer claims that a create is retried after a timeout that used its whole budget.

## 0.2.1 — 2026-12-26

### Added

- Incremental line-by-line SSE streaming via `StreamingTransport::sendStream()` on `CurlTransport` and `StreamTransport` so the 8 MiB response cap applies per SSE line rather than total stream size, preserving `taskId` and `partialText` on line overflow.

### Changed

- Hardened `waitForTerminal()` polling: disabled nested `getTask()` retries, raised progressive backoff cap to 20 s with post-clamp jitter, honored `Retry-After` (seconds and HTTP-date, +0..20% jitter) and `X-SparkRay-Poll-After-Ms` hints while respecting custom intervals, retried transient HTML 502/503/504 responses, and capped final wait sleep before deadline.
- Pooled persistent `CurlHandle` instances in `CurlTransport` with `curl_reset()`, Fiber/re-entrancy safety, HTTP/2 negotiation, automatic gzip/deflate decoding, bounded 8 MiB response cap, fork-safe pool reset, and clean `close()` / `__destruct()` teardown.

### Fixed

- Forced `CURLOPT_FRESH_CONNECT` on non-idempotent `POST`/`PATCH` calls without an `Idempotency-Key` so libcurl never auto-retries paid requests on stale keep-alive sockets.
- Marked oversized response `SparkRayTransportError` non-retryable, enforced wall-clock deadlines on `StreamTransport`, and preserved non-2xx HTTP status codes on corrupt gzip responses.

## 0.2.0 — 2026-12-21

Aligns the client with the v2 API contract pinned in `contracts/openapi.yaml`. Several changes break
0.1 callers; each is listed below.

### Added

- `importFile`, `listModelIds`, `getAssetsUsage`, `listAssetEntities`, `getAssetEntity` and paid `enhancePrompt`.
- `SparkRayClient::checkQuote()` and `QuoteCheck`: the spend guard. A quote is usable only when
  `amountUsd` (or `amount`) is a decimal above zero; the worst case is `max(amountUsd, maxAmountUsd)`;
  a worst case above the caller's ceiling is refused. Missing, malformed or zero amounts fail closed.
- `SparkRayClient::run()`: quote, guard, create with `expectedCost` set to the quoted amount, and wait.
  It never resubmits after a price change.
- `SparkRayClient::parseUsd()` and `formatUsd()`: exact decimal-string and integer nano-dollar
  conversion, with no floats and no extension required.
- `SparkRayClient::isReviewPending()`, and `waitForTerminal(raiseOnFailure: true)`, which throws
  `SparkRayTaskFailedError` (`$taskId`, `$state`, `$errorCode`, `$errorMessage`, `$settled`, `$cost`).
- `listTasks()` and `iterTasks()` accept several states and models, `id` and `q`.
- `retryTask(expectedCost: ...)`, `createTask(webhookUrl: ...)` and `getUsage(model:, state:, origin:)`.
- Typed errors for both response dialects: `SparkRayAuthenticationError`, `SparkRayPermissionError`
  (with `SparkRayModelNotAllowedError`, `SparkRayIpNotAllowedError`), `SparkRayBillingError` (with
  `SparkRayInsufficientBalanceError`, `SparkRaySpendCapExceededError`), `SparkRayNotFoundError`,
  `SparkRayConflictError` (with `SparkRayPriceChangedError`, `SparkRayIdempotencyConflictError`),
  `SparkRayGoneError`, `SparkRayRateLimitError` (with `SparkRayConcurrencyLimitError`),
  `SparkRayServerError` (with `SparkRayPricingUnavailableError`), `SparkRayInvalidRequestError`, and
  the client-side `SparkRaySpendGuardError` (with `SparkRayQuoteUnusableError`,
  `SparkRayBudgetExceededError`), `SparkRayWaitTimeoutError` and `SparkRayTaskFailedError`. Every
  `SparkRayError` now also exposes `$errorType` and `$errorCode`.
- `SparkRayClient::collectStream()` and `StreamResult`: runs a text model through
  `POST /api/v1/jobs/stream` and returns the whole answer once the stream has ended. It is never
  retried. An `error` event, or a response that is not an event stream, throws `SparkRayStreamError`;
  an end without `[DONE]` throws `SparkRayStreamInterruptedError`. Both carry `$partialText` and
  `$taskId`.
- Webhook deliveries expose `$deliveryId`, `isTest()` and `state()`; `verify()` accepts
  `previousSignature`, `deliveryId` and `event`.
- Examples: `check-connection.php` (read-only), `quote.php` (quote only), `run-example.php` (paid only
  with `--max-cost` and `--pay`) and `webhook-receiver.php` (with an offline `--self-test`).

### Changed

- Tasks use the unified endpoints: `createTask()` posts to `POST /v1/tasks` (HTTP 202, top-level
  `taskId`), `getTask()` reads `GET /v1/tasks/{taskId}`, `listTasks()` reads `GET /v1/tasks` and
  returns `{object, data, has_more, next_cursor}`, and `purgeTask()` is
  `DELETE /v1/tasks/{taskId}/content`.
- The base URL is the API origin, `https://api.sparkray.ai`. A 0.1 base URL ending in `/api/v1` is
  still accepted and that suffix is dropped.
- `quote()` returns the contract's fields (`amountUsd`, `amount`, `maxAmountUsd`, …). A quote is an
  estimate; it reserves nothing.
- Every create and retry sends an `Idempotency-Key` (generated when not given) and reuses it on the
  client's own retries, so they are retried on network errors, timeouts, 429 and 5xx.
- Retry policy: two retries by default, exponential backoff with jitter from 0.5 s capped at 8 s, and
  a `Retry-After` above 60 s is returned to the caller instead of slept through. 402, 403, 404, 409
  and a 429 for too many active tasks are never retried. HTTP 408 is no longer retried.
- `waitForTerminal()` waits by default until the task's `deadlineAt` plus 60 seconds, and its timeout
  error is `SparkRayWaitTimeoutError`, carrying the task ID. `SparkRayTimeoutError` is no longer
  final.
- `getUsage()` dates are UTC days, both inclusive.
- Webhooks are verified with the `X-SparkRay-Signature: v1=<hex>` scheme: lower-case hex
  HMAC-SHA256 of `"<timestamp>.<raw body>"`, accepted when it or `X-SparkRay-Previous-Signature`
  matches, with a 300-second timestamp tolerance. `verify()` no longer takes `$payloadVersion`.
- The asset library follows the contract: `source` is `task_output` or `upload`, the listing filters
  are `kind`, `source`, `q`, `favorite`, `model`, `tag` and `sort`, `update()` accepts `tags`, and the
  failure reasons are the contract's seven `AssetErrorReason` values.
- `scripts/check_contract.php` compares against the pinned contract offline by default; `--live`
  opts into comparing with the published copy.

### Removed

- Quote IDs and locked prices: `createTask(quoteId:)` and the 0.1 quote fields.
- `createTask(retentionSeconds:, waitSeconds:)` and `quote(callBackUrl:)`.
- `SparkRayAssets::usage()`, `SparkRayAssets::$characters` and `SparkRayAssetCharacters`. Use the new client methods above.
- Asset saves from a URL (`source: 'url'`, `url:`) and by output `index:`; the `collectionId`,
  `entityId`, `cursor` and `limit` listing filters.
- The 0.1 webhook scheme: `X-Webhook-*` headers, the payload-version concept,
  `SparkRayWebhook::PAYLOAD_VERSION_HEADER` and `VerifiedWebhook::taskRecord()`.

### Fixed

- A missing or zero quote amount can no longer be read as a price of zero.
- Errors of the `/v1/*` dialect (`{"error": {...}}`) are parsed instead of being reported as an
  unreadable response, and every error carries the request ID from the body or the
  `X-SparkRay-Request-Id` / `X-Request-Id` header.
- Model IDs are sent as path segments, each encoded on its own.

## 0.1.0 - 2026-12-09

- Initial public release of `sparkray/sparkray-php`.
- Zero-dependency PHP 8.1+ client covering model catalog, USD quotes, task lifecycle, uploads, asset library, balance/usage, and HMAC webhook verification.
