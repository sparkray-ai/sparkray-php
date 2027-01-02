<?php

/**
 * Official SparkRay client for PHP 8.1+.
 *
 * SparkRay serves image, video and audio generation models behind one API. This
 * package covers the asynchronous media workflow end to end: discover a model and its
 * input schema, upload local reference material, quote a request, submit it,
 * wait for a terminal state, and collect the result. Files worth keeping go into
 * the asset library ({@see SparkRayClient::$assets}), where they get a stable
 * `sparkray://a/` reference that does not expire.
 *
 * It depends on no library: ext-json, ext-hash and either ext-curl or the
 * `https://` stream wrapper, all of which ship with a default PHP build.
 *
 * Everything here follows the OpenAPI contract pinned in this repository at
 * `contracts/openapi.yaml`. Field names, error codes and limits are quoted from
 * it in the comments so a reader can check them against the source instead of
 * trusting this file.
 *
 * Scope: SparkRay is mostly image, video and audio generation, which is
 * asynchronous — create a task, then poll or receive a webhook. That is what this
 * client wraps, plus the streamed text endpoint `/api/v1/jobs/stream`, whose
 * whole answer {@see SparkRayClient::collectStream()} returns. The
 * OpenAI-compatible endpoints under `/v1` (chat completions, responses,
 * messages, embeddings, speech, images, videos) are not wrapped here: point an
 * OpenAI-compatible client at `https://api.sparkray.ai/v1` for those. A local
 * image, video or audio file goes to a chat model as the `sparkray://f/...` URI
 * that {@see SparkRayClient::uploadFile()} returns.
 *
 * Usage (every optional argument is a named argument):
 *
 *   require_once __DIR__ . '/SparkRayClient.php';
 *   use SparkRay\SparkRayClient;
 *
 *   $client = new SparkRayClient();                       // reads SPARKRAY_API_KEY
 *   $file   = $client->uploadFile('/tmp/reference.png');
 *   $input  = ['prompt' => 'a paper-cut city at dusk', 'image_url' => $file['uri']];
 *   $quote  = $client->quote('MODEL_ID_FROM_CATALOG', $input);      // free
 *   $done   = $client->run('MODEL_ID_FROM_CATALOG', $input, maxCostUsd: '0.50'); // paid
 *
 * PSR-4 note: one file holds the client, its enums and its exceptions so that
 * copying a single file is enough. In a real project, split it per class.
 *
 * @license The same terms as the repository this file ships in.
 */

declare(strict_types=1);

namespace SparkRay;

/* -- Task state ----------------------------------------------------------- */

/**
 * Task lifecycle states.
 *
 * openapi.yaml `TaskRecord.state`: queued, running, succeeded, failed,
 * canceled, expired. Four of the six are terminal.
 */
enum TaskState: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';
    case Expired = 'expired';

    /** A terminal task never changes state again; stop polling. */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed, self::Canceled, self::Expired => true,
            self::Queued, self::Running => false,
        };
    }
}

/* -- Failure classification ----------------------------------------------- */

/**
 * The closed set of public task failure identifiers.
 *
 * openapi.yaml `TaskRecord.errorCode`. The contract states the set is closed
 * and that any other value "should be handled as `upstream_failed`", which is
 * what {@see self::fromTask()} does — a new platform code must never make a
 * client crash on an unknown enum value.
 *
 * Branch on this, never on `errorMessage`: the message is localized and the
 * upstream half of it is passed through verbatim, so its text is not stable.
 */
enum TaskErrorCode: string
{
    case InvalidRequest = 'invalid_request';
    case UnsupportedCombination = 'unsupported_combination';
    case ContentRejected = 'content_rejected';
    case RateLimited = 'rate_limited';
    case UpstreamUnavailable = 'upstream_unavailable';
    case GenerationFailed = 'generation_failed';
    case Timeout = 'timeout';
    case InvalidAsset = 'invalid_asset';
    case UpstreamFailed = 'upstream_failed';

    /**
     * Read `errorCode` off a task record, folding unknown values into
     * `upstream_failed` as the contract requires.
     *
     * @param array<string,mixed> $task
     */
    public static function fromTask(array $task): ?self
    {
        $raw = $task['errorCode'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        return self::tryFrom($raw) ?? self::UpstreamFailed;
    }

    /**
     * Whether resubmitting the identical request could plausibly succeed.
     *
     * `content_rejected` and `invalid_request` are decisions about this exact
     * request, so a retry only spends money to reach the same answer.
     */
    public function isWorthRetrying(): bool
    {
        return match ($this) {
            self::InvalidRequest,
            self::UnsupportedCombination,
            self::ContentRejected,
            self::InvalidAsset => false,
            default => true,
        };
    }
}

/* -- Upload media types ---------------------------------------------------- */

/**
 * Media types this client can name and infer from a file extension.
 *
 * openapi.yaml `UploadURLRequest.contentType` carries no enum: the server takes
 * the type as given, and whether a model accepts the file is decided when the
 * task input is validated. So this list is a convenience, not a whitelist —
 * {@see SparkRayClient::createUploadUrl()} also accepts any other media type
 * as a plain string.
 *
 * Documents (PDF, Office, iWork, plain text and Markdown) are reference files
 * for the models whose schema asks for one. The server checks only that the
 * bytes belong to the declared family; it does not read the content.
 *
 * LoRA weights travel as `application/octet-stream` ({@see self::Lora}): a
 * `.safetensors` file, which commit checks is complete. The committed URI goes
 * into `loras[].path`. The contract names no narrower type for it.
 */
enum UploadContentType: string
{
    case Jpeg = 'image/jpeg';
    case Png = 'image/png';
    case Webp = 'image/webp';
    case Gif = 'image/gif';
    case Mp4 = 'video/mp4';
    case Webm = 'video/webm';
    case Mp3 = 'audio/mpeg';
    case Wav = 'audio/wav';
    case Pdf = 'application/pdf';
    case Doc = 'application/msword';
    case Docx = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    case Xls = 'application/vnd.ms-excel';
    case Xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    case Ppt = 'application/vnd.ms-powerpoint';
    case Pptx = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
    case Keynote = 'application/vnd.apple.keynote';
    case Pages = 'application/vnd.apple.pages';
    case Numbers = 'application/vnd.apple.numbers';
    case Text = 'text/plain';
    case Markdown = 'text/markdown';
    case Lora = 'application/octet-stream';

    /** The local sanity ceiling for LoRA weights, 2 GiB. The ticket's `maxBytes` is what the server enforces. */
    public const MAX_LORA_BYTES = 2 * 1024 * 1024 * 1024;

    /** File extensions this client can map on its own. */
    private const EXTENSIONS = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'key' => 'application/vnd.apple.keynote',
        'pages' => 'application/vnd.apple.pages',
        'numbers' => 'application/vnd.apple.numbers',
        'txt' => 'text/plain',
        'md' => 'text/markdown',
        'markdown' => 'text/markdown',
        'safetensors' => 'application/octet-stream',
    ];

    public function isImage(): bool
    {
        return str_starts_with($this->value, 'image/');
    }

    /** True for LoRA weights, the upload type for `loras[].path`. */
    public function isLora(): bool
    {
        return $this === self::Lora;
    }

    /** True for the reference document types: neither image, audio, video nor LoRA weights. */
    public function isDocument(): bool
    {
        return !$this->isImage()
            && !$this->isLora()
            && !str_starts_with($this->value, 'video/')
            && !str_starts_with($this->value, 'audio/');
    }

    /**
     * Per-type local ceiling, carried over from 0.1: 10 MiB for images, 90 MiB
     * for audio, video and documents, and 2 GiB for LoRA weights. The pinned
     * contract states no per-type limit (its request schema caps `bytes` at
     * 104857600), so these only catch an obviously oversized file early.
     *
     * A LoRA file that size can outlast the default ten-minute upload timeout
     * on an ordinary uplink; raise `uploadTimeoutSeconds` on the client for big
     * ones. The ticket's `expiresAt` says when the upload URL stops working.
     *
     * This is a local sanity check. The ticket's own `maxBytes` is what the
     * server will enforce, and {@see SparkRayClient::uploadBytes()} checks that too.
     */
    public function maxBytes(): int
    {
        if ($this->isLora()) {
            return self::MAX_LORA_BYTES;
        }

        return $this->isImage() ? 10 * 1024 * 1024 : 90 * 1024 * 1024;
    }

    /**
     * Guess the media type from a file extension.
     *
     * Deliberately not `mime_content_type()` / ext-fileinfo: that reads the
     * file's magic bytes, which is better, but it is an optional extension and
     * this client promises to run on a default build. Pass `contentType`
     * explicitly whenever the extension may lie.
     */
    public static function forPath(string $path): self
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $value = self::EXTENSIONS[$extension] ?? null;
        if ($value === null) {
            throw new \InvalidArgumentException(sprintf(
                'cannot infer contentType from "%s"; pass it explicitly. Known extensions: %s',
                $path,
                implode(', ', array_keys(self::EXTENSIONS)),
            ));
        }

        return self::from($value);
    }
}

/* -- Asset library enums --------------------------------------------------- */

/**
 * Where a saved asset came from, and the `source` of a save.
 *
 * openapi.yaml `AssetCreateRequest.source`; the same values filter a listing.
 * `scripts/check_contract.php` keeps this list equal to the contract's.
 */
enum AssetSource: string
{
    case TaskOutput = 'task_output';
    case Upload = 'upload';
}

/**
 * Orders of an asset listing.
 *
 * openapi.yaml `listAssets` `sort`. An unknown sort is refused locally rather
 * than spending a request, and a slice of the per-minute read limit, on a 400.
 * `scripts/check_contract.php` keeps this list equal to the contract's.
 */
enum AssetSort: string
{
    /** Newest first; the server's default. */
    case Recent = 'recent';
    case Oldest = 'oldest';
    /** A to Z, ignoring case. */
    case Name = 'name';
    /** Largest first. */
    case Size = 'size';
}

/**
 * Machine-readable causes a job-surface error envelope carries as
 * `data.reason`.
 *
 * openapi.yaml `ErrorEnvelope.data.reason`. Despite the historical name, the
 * set covers every job-surface endpoint, not only the asset library. The
 * server may add values later, so {@see SparkRayError::$reason} carries any
 * string it sends, unchanged, and an unknown one is best handled like an
 * absent reason. Read a known one with {@see SparkRayError::assetErrorReason()},
 * which returns null for anything outside this list.
 * `scripts/check_contract.php` keeps this list equal to the contract's.
 */
enum AssetErrorReason: string
{
    /** 400 on quote, 410 on download or assets: a referenced upload, asset or output is not available. */
    case AssetUnavailable = 'ASSET_UNAVAILABLE';
    /** 409: the request does not match a saved operation. */
    case Conflict = 'CONFLICT';
    /** 400: a time range, filter or cursor was not accepted. */
    case InvalidFilter = 'INVALID_FILTER';
    /** 409: the asset library is full. */
    case LibraryFull = 'LIBRARY_FULL';
    /** 400: a retry's `expectedCost` is not a positive decimal. */
    case QuoteRequired = 'QUOTE_REQUIRED';
    /** 409: the task belongs to a batch; retry the batch line instead. */
    case RetryInBatch = 'RETRY_IN_BATCH';
    /** 409: the source task cannot be retried. */
    case RetryUnavailable = 'RETRY_UNAVAILABLE';

    /** What to do about it. */
    public function guidance(): string
    {
        return match ($this) {
            self::AssetUnavailable => 'A referenced upload, saved asset or task output is not available any more. '
                . 'Upload the file again, or pick another asset or output.',
            self::Conflict => 'The request does not match the operation saved under this idempotency key. Resend '
                . 'the original request unchanged, or send the changed one under a new key.',
            self::InvalidFilter => 'A time range, filter or cursor was not accepted. Fix the filter, and restart '
                . 'paging without a cursor.',
            self::LibraryFull => 'The asset library is full. Delete assets that are no longer needed, then save again.',
            self::QuoteRequired => 'expectedCost must be a positive decimal USD string. Quote again and send the '
                . 'quoted amount.',
            self::RetryInBatch => 'This task belongs to a batch. Retry the batch line instead of the task.',
            self::RetryUnavailable => 'This task cannot be retried: it is still being verified, its content was '
                . 'purged, or it was never accepted. Create a new task instead.',
        };
    }
}

/* -- Exceptions ------------------------------------------------------------ */

/**
 * Any failure of a SparkRay call, carrying everything support needs.
 *
 * Catch this one type to catch every error this client raises for an API call.
 * The API answers in two dialects and both end up here:
 *
 *  - `/v1/*` (tasks, models): `{"error": {"message", "type", "code"}}`. The
 *    string `code` and the `type` are on `$errorCode` and `$errorType`;
 *    `$businessCode` is null.
 *  - `/api/v1/*` (quote, retry, balance, uploads, assets …): the
 *    `{code, msg, data?, request_id?}` envelope. The numeric business code is
 *    on `$businessCode` (it is not the HTTP status: `40201` arrives with HTTP
 *    402) and `data.reason` on `$reason`.
 *
 * `$status` is always the HTTP status and `$requestId` the request ID from the
 * body or the `X-SparkRay-Request-Id` header. Branch on the subclass (see the
 * classes below) or on the codes, never on the message.
 *
 * A failure of a paid call also carries what it takes to recover without
 * paying twice: `taskId()` once a task exists, `idempotencyKey()` from the
 * moment a create is sent, and `outcomeUnknown()` when the create got no clear
 * answer.
 */
class SparkRayError extends \RuntimeException
{
    /** HTTP statuses a call that is safe to repeat may be retried on. */
    public const RETRYABLE_STATUSES = [429, 500, 502, 503, 504];

    private ?string $acceptedTaskId = null;
    private ?string $submissionKey = null;
    private ?string $submittedExpectedCost = null;
    private bool $unclearOutcome = false;
    /** What to do next, appended to the message. */
    private ?string $recovery = null;

    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?int $businessCode = null,
        public readonly string $requestId = '',
        public readonly ?float $retryAfterSeconds = null,
        ?\Throwable $previous = null,
        public readonly ?string $reason = null,
        public readonly ?string $errorType = null,
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($message, $businessCode ?? 0, $previous);
    }

    /**
     * The task this failure belongs to, or null when none is known.
     *
     * Every failure {@see SparkRayClient::run()} raises after the task was
     * accepted carries it, as does a create whose success response could not be
     * read but named the task. The task is billed normally: read it with this
     * ID, and never resubmit the request.
     */
    public function taskId(): ?string
    {
        return $this->acceptedTaskId;
    }

    /**
     * The `Idempotency-Key` the create was sent under, including one this
     * client generated, or null when the failure does not concern a create.
     *
     * Set by `createTask()`, `retryTask()` and `run()`. Sending the identical
     * request under this key again never creates a second task. A failed
     * {@see SparkRayClient::enhancePrompt()} carries its key too.
     */
    public function idempotencyKey(): ?string
    {
        return $this->submissionKey;
    }

    /**
     * Whether the task may exist although the create failed.
     *
     * True when at least one attempt ended without a clear answer: a timeout, a
     * dropped connection, a 408, a 5xx or an unreadable success response. It
     * stays true when a later attempt was refused, because that refusal says
     * nothing about the earlier one. Send the identical request again,
     * `expectedCost()` included, under `idempotencyKey()`: the server answers
     * with the original task instead of creating a second one.
     */
    public function outcomeUnknown(): bool
    {
        return $this->unclearOutcome;
    }

    /**
     * The `expectedCost` the create was sent with, or null. It is part of the
     * request a key belongs to, so pass it to {@see SparkRayClient::createTask()}
     * when you send the request again after {@see SparkRayClient::run()}.
     */
    public function expectedCost(): ?string
    {
        return $this->submittedExpectedCost;
    }

    /**
     * Marks a failure of a create that was sent.
     *
     * @internal
     */
    public function duringCreate(string $idempotencyKey, ?string $expectedCost, ?string $taskId, bool $outcomeUnknown): static
    {
        $this->submissionKey = $idempotencyKey;
        $this->submittedExpectedCost = $expectedCost;
        $this->unclearOutcome = $outcomeUnknown;
        $this->acceptedTaskId = $taskId;
        if ($taskId !== null) {
            $this->advise(self::billedTask($taskId));
        } elseif ($outcomeUnknown) {
            $this->advise(sprintf(
                'the task may have been created: send the identical request%s again with idempotency key %s to get '
                . 'the original task back without paying twice',
                $expectedCost === null ? '' : ' (expectedCost ' . $expectedCost . ')',
                $idempotencyKey,
            ));
        }

        return $this;
    }

    /**
     * Marks a failure of a prompt rewrite that was sent.
     *
     * @internal
     */
    public function duringRewrite(string $idempotencyKey, bool $outcomeUnknown): static
    {
        $this->submissionKey = $idempotencyKey;
        $this->unclearOutcome = $outcomeUnknown;
        if ($outcomeUnknown) {
            $this->advise(sprintf(
                'the rewrite may have been charged: send the identical request again with idempotency key %s to get '
                . 'its result without paying again; a 409 means it is still running or failed without a charge, so '
                . 'if that lasts longer than a minute use a new key',
                $idempotencyKey,
            ));
        } elseif ($this->reason === 'ENHANCEMENT_FAILED') {
            $this->advise('the rewrite failed without a charge, and its idempotency key only gives a 409 from now on: '
                . 'back off, then send the request again with a new key');
        }

        return $this;
    }

    /**
     * Marks a failure raised after the task was accepted.
     *
     * @internal
     */
    public function afterAcceptance(string $taskId, string $idempotencyKey): static
    {
        $this->acceptedTaskId = $taskId;
        $this->submissionKey = $idempotencyKey;
        // The wait timeout already says so, and a task that ended has nothing left to wait for.
        if (!$this instanceof SparkRayWaitTimeoutError && !$this instanceof SparkRayTaskFailedError) {
            $this->advise(self::billedTask($taskId));
        }

        return $this;
    }

    private function advise(string $recovery): void
    {
        if ($this->recovery === null) {
            $this->message .= '; ' . $recovery;
            $this->recovery = $recovery;
        }
    }

    private static function billedTask(string $taskId): string
    {
        return 'task ' . $taskId . ' was created and is billed normally: read the result with this ID, do not resubmit';
    }

    /**
     * `$reason` as one of the causes the contract lists today, or null when it
     * is absent or a value this package does not know yet.
     */
    public function assetErrorReason(): ?AssetErrorReason
    {
        return $this->reason === null ? null : AssetErrorReason::tryFrom($this->reason);
    }

    /**
     * Whether resending the same request may succeed: 429 and 5xx.
     *
     * This answers "is the failure transient", not "is this request safe to
     * repeat". A task create is only safe to repeat under the same
     * `Idempotency-Key`; this client always sends one and reuses it for its
     * own retries. A 429 for too many active tasks is not transient (see
     * {@see SparkRayConcurrencyLimitError}).
     */
    public function isRetryable(): bool
    {
        return in_array($this->status, self::RETRYABLE_STATUSES, true);
    }

    /**
     * What to actually do about this error.
     *
     * A known `$reason` is more specific than the code it arrives with, so it
     * is answered first; then the business code; then the class, which the
     * `/v1/*` dialect (no numeric code) is classified into. When a create left a
     * task behind, or may have, that comes before all of them.
     */
    public function guidance(): string
    {
        if ($this->recovery === null) {
            return $this->guidanceByCause();
        }

        // Advice such as "nothing was created" or "resubmit" does not hold while the task may exist.
        return ucfirst($this->recovery) . '.' . ($this->acceptedTaskId === null ? '' : ' ' . $this->guidanceByCause());
    }

    private function guidanceByCause(): string
    {
        $byReason = $this->assetErrorReason();
        if ($byReason !== null) {
            return $byReason->guidance();
        }

        $code = $this->businessCode ?? match (true) {
            $this instanceof SparkRayInsufficientBalanceError => 40201,
            $this instanceof SparkRaySpendCapExceededError => 40202,
            $this instanceof SparkRayModelNotAllowedError => 40301,
            $this instanceof SparkRayIpNotAllowedError => 40302,
            $this instanceof SparkRayModelUnavailableError => 40303,
            $this instanceof SparkRayEmailNotVerifiedError => 40310,
            $this instanceof SparkRayPriceChangedError => 40901,
            $this instanceof SparkRayIdempotencyConflictError => 409,
            $this instanceof SparkRayConcurrencyLimitError => 42901,
            $this instanceof SparkRayPricingUnavailableError => 503,
            default => $this->status,
        };

        return match ($code) {
            401 => 'The API key is missing, malformed, unknown, revoked or expired, or the account is inactive. '
                . 'Check SPARKRAY_API_KEY.',
            403 => 'This API key lacks the permission this call needs, or the caller IP is not allowed. Adjust the '
                . 'key\'s permissions in the console; topping up does not help.',
            404 => 'Not found. A key only sees the tasks it created itself; another key\'s task ID answers 404.',
            40004 => 'The request is valid but this exact parameter combination is not supported. Change the '
                . 'parameter named in the message, then resubmit. Do not retry unchanged.',
            40201 => 'Insufficient balance. Top up, then resubmit.',
            40202 => 'A spend cap was reached. Raise the cap or wait for the window to roll over.',
            40301 => 'This API key is not allowed to call this model. Widen the key\'s model scope.',
            40302 => 'The caller IP is outside this API key\'s allow list. Retrying from the same '
                . 'address will keep failing.',
            40303 => 'This model is not available on this account. Use another model; changing the key\'s permissions '
                . 'does not help.',
            40310 => 'The account\'s email address is not verified, which blocks uploads, file imports and creating '
                . 'API keys; running models is not affected. Verify the address, then send the request again with '
                . 'the same key.',
            409 => 'Conflict. If an idempotency key was reused for a different request, resend the original '
                . 'request under the original key (that returns the first task) or send the changed request '
                . 'under a new key.',
            40901 => 'The price changed: the amount the server would reserve is higher than expectedCost, and '
                . 'nothing was created. Quote again and decide; never resubmit at a higher price automatically.',
            410 => 'The output is no longer available.',
            413 => 'The request body exceeds the accepted size. Upload large media instead of inlining it.',
            429 => 'Rate limit exceeded. Back off, honouring Retry-After when present.',
            42901 => 'Too many active tasks. Wait for a running task to finish; retrying sooner does not help.',
            503 => $this instanceof SparkRayPricingUnavailableError
                ? 'Pricing is temporarily unavailable. Nothing was created; quote again shortly.'
                : 'Temporarily unavailable. Back off, honouring Retry-After when present.',
            default => $this->isRetryable()
                ? 'Transient failure; retry with backoff.'
                : 'Not retryable as sent. Fix the request, then resubmit.',
        };
    }

    /** One line safe to log. It never contains the API key. */
    public function describe(): string
    {
        $code = $this->businessCode === null ? ($this->errorCode ?? '-') : (string) $this->businessCode;

        return sprintf(
            '%s (http=%d code=%s request_id=%s%s)',
            $this->getMessage(),
            $this->status,
            $code,
            $this->requestId === '' ? '-' : $this->requestId,
            $this->reason === null ? '' : ' reason=' . $this->reason,
        );
    }
}

/** 400 / 413: the request was refused as sent. */
class SparkRayInvalidRequestError extends SparkRayError
{
}

/** 401: missing, malformed, unknown, revoked or expired key, or an inactive account. */
class SparkRayAuthenticationError extends SparkRayError
{
}

/** 402: a billing refusal. Nothing was created. */
class SparkRayBillingError extends SparkRayError
{
}

/** 402, code `40201` / `insufficient_balance`: top up, then resubmit. */
final class SparkRayInsufficientBalanceError extends SparkRayBillingError
{
}

/** 402, code `40202` / `spend_cap_exceeded`: a key or workspace spend cap is reached. */
final class SparkRaySpendCapExceededError extends SparkRayBillingError
{
}

/**
 * 403: the key lacks the capability for this route. The subclasses name the
 * other causes. Topping up does not help.
 */
class SparkRayPermissionError extends SparkRayError
{
}

/** 403, code `40301`: this key may not call this model. */
final class SparkRayModelNotAllowedError extends SparkRayPermissionError
{
}

/** 403, code `40302`: the caller IP is not in this key's allow list. */
final class SparkRayIpNotAllowedError extends SparkRayPermissionError
{
}

/** 403, code `40303`: the model is not available on this account, whichever key is used. */
final class SparkRayModelUnavailableError extends SparkRayPermissionError
{
}

/**
 * 403, code `40310`: the account's email address is not verified. Blocks
 * uploads, file imports and creating API keys; running models is not affected.
 */
final class SparkRayEmailNotVerifiedError extends SparkRayPermissionError
{
}

/** 404: unknown, or created by another key (a key only sees its own tasks). */
class SparkRayNotFoundError extends SparkRayError
{
}

/** 409: the request conflicts with the current state. Never retried automatically. */
class SparkRayConflictError extends SparkRayError
{
}

/**
 * 409, code `40901` or "review the updated price": the reservation would exceed
 * `expectedCost`. Nothing was created. Quote again and decide; never resubmit
 * at a higher price automatically.
 */
final class SparkRayPriceChangedError extends SparkRayConflictError
{
}

/**
 * 409, "use a new idempotency key for a different request": the key was already
 * used for a different request. Resend the original request under the original
 * key, or the changed one under a new key.
 */
final class SparkRayIdempotencyConflictError extends SparkRayConflictError
{
}

/** 410: the output is no longer available. */
class SparkRayGoneError extends SparkRayError
{
}

/** 429: rate limited. `Retry-After` is honoured when present, but it is not guaranteed. */
class SparkRayRateLimitError extends SparkRayError
{
}

/**
 * 429, code `42901` or "too many active tasks": clears only when a running task
 * finishes, so it is surfaced immediately and never retried automatically.
 */
final class SparkRayConcurrencyLimitError extends SparkRayRateLimitError
{
    public function isRetryable(): bool
    {
        return false;
    }
}

/** 5xx: a server-side failure. */
class SparkRayServerError extends SparkRayError
{
}

/** 503 from a quote or create: pricing is temporarily unavailable. Nothing was created. */
final class SparkRayPricingUnavailableError extends SparkRayServerError
{
}

/**
 * The network call never produced an HTTP response: DNS, TLS, connection reset.
 *
 * Distinct from an API error because the request may or may not have reached
 * the server. For a create, treat it as "unknown", not "failed": resend under
 * the same idempotency key or look the task up; never create under a new key.
 */
final class SparkRayTransportError extends SparkRayError
{
    public function __construct(
        string $message,
        int $status = 0,
        ?int $businessCode = null,
        string $requestId = '',
        ?float $retryAfterSeconds = null,
        ?\Throwable $previous = null,
        ?string $reason = null,
        ?string $errorType = null,
        ?string $errorCode = null,
        private readonly bool $retryable = true,
    ) {
        parent::__construct(
            $message,
            $status,
            $businessCode,
            $requestId,
            $retryAfterSeconds,
            $previous,
            $reason,
            $errorType,
            $errorCode,
        );
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}

/**
 * A local deadline elapsed. This says nothing about the remote task.
 *
 * A wait timeout is not a failure of the generation: the task is probably still
 * running and will still be billed. Persist `taskId` and reconcile it later, or
 * use a webhook.
 */
class SparkRayTimeoutError extends SparkRayError
{
    public function __construct(
        string $message,
        public readonly ?string $taskId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

    public function taskId(): ?string
    {
        return $this->taskId ?? parent::taskId();
    }
}

/**
 * {@see SparkRayClient::waitForTerminal()} ran out of time. `$taskId` is always
 * set: the task keeps running and is billed normally, so resume polling with
 * it — never resubmit.
 */
final class SparkRayWaitTimeoutError extends SparkRayTimeoutError
{
}

/**
 * A task reached `failed`, `expired` or `canceled`.
 *
 * `$errorCode` (inherited) is the task's `errorCode`; `$settled` and `$cost`
 * say what was charged: `cost` is the final charge once `settled` is true, and
 * only the reservation before that.
 */
final class SparkRayTaskFailedError extends SparkRayError
{
    public readonly string $taskId;
    public readonly string $state;
    public readonly ?string $errorMessage;
    public readonly ?bool $settled;
    public readonly ?string $cost;

    /** @param array<string,mixed> $task */
    public function __construct(public readonly array $task)
    {
        $this->taskId = is_string($task['taskId'] ?? null) ? $task['taskId'] : '';
        $this->state = is_string($task['state'] ?? null) ? $task['state'] : '';
        $this->errorMessage = is_string($task['errorMessage'] ?? null) ? $task['errorMessage'] : null;
        $this->settled = is_bool($task['settled'] ?? null) ? $task['settled'] : null;
        $this->cost = is_string($task['cost'] ?? null) ? $task['cost'] : null;
        $errorCode = is_string($task['errorCode'] ?? null) ? $task['errorCode'] : null;
        parent::__construct(
            sprintf(
                'task %s ended %s%s',
                $this->taskId === '' ? '?' : $this->taskId,
                $this->state === '' ? 'without a state' : $this->state,
                $errorCode === null ? '' : ' (' . $errorCode . ($this->errorMessage === null ? '' : ': ' . $this->errorMessage) . ')',
            ),
            errorCode: $errorCode,
        );
    }

    public function taskId(): ?string
    {
        return $this->taskId === '' ? parent::taskId() : $this->taskId;
    }
}

/**
 * The spend guard refused to create a task. Nothing was created and nothing
 * was spent. `$quote` is the quote that was judged, when there was one.
 */
class SparkRaySpendGuardError extends SparkRayError
{
    /** @param array<string,mixed>|null $quote */
    public function __construct(string $message, public readonly ?array $quote = null)
    {
        parent::__construct($message);
    }
}

/**
 * The quote carries no usable price: `amountUsd` (or `amount`) is missing,
 * empty, malformed, zero or negative. Treated as "no price", so the guard fails
 * closed: no task is created.
 */
final class SparkRayQuoteUnusableError extends SparkRaySpendGuardError
{
}

/**
 * The quote's worst case is above the caller's ceiling. Amounts are decimal
 * USD strings.
 */
final class SparkRayBudgetExceededError extends SparkRaySpendGuardError
{
    /** @param array<string,mixed> $quote */
    public function __construct(
        string $message,
        array $quote,
        public readonly string $worstCaseUsd,
        public readonly string $maxCostUsd,
    ) {
        parent::__construct($message, $quote);
    }
}

/** The direct-to-storage PUT leg failed. The SparkRay call around it did not. */
final class SparkRayUploadError extends SparkRayError
{
}

/**
 * A streamed answer failed after the stream had started, or the response was
 * not an event stream at all.
 *
 * `$partialText` holds the text that arrived before the failure and `$taskId`
 * the task that holds the charge (`X-SparkRay-Task-Id`), when the server sent
 * it. For an `error` object inside the stream, `$errorType` and `$errorCode`
 * carry its `type` and `code`. Never retried automatically: sending the
 * request again is a second paid request.
 */
class SparkRayStreamError extends SparkRayError
{
    public function __construct(
        string $message,
        public readonly ?string $taskId = null,
        public readonly string $partialText = '',
        int $status = 0,
        string $requestId = '',
        ?string $errorType = null,
        ?string $errorCode = null,
    ) {
        parent::__construct(
            $message,
            status: $status,
            requestId: $requestId,
            errorType: $errorType,
            errorCode: $errorCode,
        );
    }

    public function taskId(): ?string
    {
        return $this->taskId;
    }

    public function isRetryable(): bool
    {
        return false;
    }

    public function guidance(): string
    {
        return 'The streamed answer did not complete. partialText holds what arrived and taskId names the task '
            . 'that holds the charge. Streams are never retried automatically: sending the request again is a '
            . 'second paid request.';
    }
}

/** The stream ended without `data: [DONE]`: the answer in `$partialText` is incomplete. */
final class SparkRayStreamInterruptedError extends SparkRayStreamError
{
}

/** A webhook delivery failed verification and must be discarded, not processed. */
final class SparkRayWebhookError extends \RuntimeException
{
    /**
     * @param string $reason One of: body_too_large, invalid_json, invalid_payload,
     *                       invalid_secret, invalid_signature, malformed_signature,
     *                       invalid_timestamp, stale_timestamp, missing_header.
     */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}

/* -- Spend guard result ---------------------------------------------------- */

/**
 * A quote that passed the spend guard ({@see SparkRayClient::checkQuote()}).
 *
 * Amounts are integer nano-dollars (9 fractional digits); format them with
 * {@see SparkRayClient::formatUsd()}. `$expectedCost` is the quoted amount
 * exactly as the server sent it: a guarded create sends it as `expectedCost`,
 * so the server refuses (409) instead of reserving more.
 */
final class QuoteCheck
{
    /** @param array<string,mixed> $quote */
    public function __construct(
        public readonly int $amountNanos,
        public readonly int $worstCaseNanos,
        public readonly string $expectedCost,
        public readonly ?int $maxCostNanos,
        public readonly array $quote,
    ) {
    }
}

/* -- Streamed text result -------------------------------------------------- */

/**
 * A complete streamed answer ({@see SparkRayClient::collectStream()}): the
 * stream ended with `data: [DONE]`.
 *
 * `$text` is the `choices[].delta.content` of every chunk, concatenated;
 * `$chunks` are the decoded chat-completion chunks as received. `$taskId` is
 * `X-SparkRay-Task-Id`, the task that holds the charge.
 */
final class StreamResult
{
    /** @param list<array<string,mixed>> $chunks */
    public function __construct(
        public readonly string $text,
        public readonly array $chunks,
        public readonly ?string $taskId,
        public readonly ?string $model,
        public readonly string $requestId,
    ) {
    }
}

/* -- Transport ------------------------------------------------------------- */

/** One HTTP response. Header names are lower-cased. */
final class HttpResponse
{
    /** @param array<string,string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}

/**
 * The seam between this client and the network.
 *
 * Swapping it is how the client is tested without a network, and how a host
 * application routes calls through its own egress proxy or instrumentation.
 */
interface Transport
{
    /**
     * @param array<string,string> $headers
     * @param string|resource|null $body Resource bodies are streamed where the
     *                                   implementation can; see the note in
     *                                   {@see StreamTransport}.
     *
     * @throws SparkRayTimeoutError   when the local deadline elapsed. Separate from
     *                               a transport failure because the request may
     *                               already have reached the server.
     * @throws SparkRayTransportError when no HTTP response was produced at all and
     *                               the deadline was not the reason.
     */
    public function send(
        string $method,
        string $url,
        array $headers,
        $body,
        float $timeoutSeconds,
    ): HttpResponse;
}

/**
 * Optional incremental streaming extension of {@see Transport} implemented by
 * built-in transports so {@see SparkRayClient::collectStream()} can parse SSE
 * streams line by line without applying the 8 MiB JSON body ceiling to the
 * whole stream.
 */
interface StreamingTransport extends Transport
{
    /**
     * @param array<string,string>                             $headers
     * @param string|resource|null                             $body
     * @param callable(string, int, array<string,string>):bool $onChunk Called for each received
     *                                                                  chunk; return false to
     *                                                                  abort early.
     *
     * @return array{0: int, 1: array<string,string>} Final HTTP status and lower-cased headers.
     *
     * @throws SparkRayTimeoutError
     * @throws SparkRayTransportError
     */
    public function sendStream(
        string $method,
        string $url,
        array $headers,
        $body,
        float $timeoutSeconds,
        callable $onChunk,
    ): array;
}

/**
 * ext-curl transport with persistent CurlHandle pooling, HTTP/2 negotiation,
 * transparent gzip/deflate decoding and a bounded response body ceiling.
 *
 * Preferred transport: it streams request bodies without buffering and reuses
 * TCP/TLS/HTTP2 connections across requests via a pool of idle handles.
 */
final class CurlTransport implements StreamingTransport
{
    /** Default local ceiling on buffered response bodies (8 MiB). */
    public const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

    /** Maximum idle cURL handles kept ready for reuse per transport instance. */
    public const DEFAULT_MAX_IDLE_HANDLES = 8;

    /** @var list<\CurlHandle> */
    private array $idleHandles = [];

    private int $pid;

    private static ?bool $http2Supported = null;

    public function __construct(
        private readonly float $connectTimeoutSeconds = 10.0,
        private readonly int $maxResponseBytes = self::MAX_RESPONSE_BYTES,
        private readonly int $maxIdleHandles = self::DEFAULT_MAX_IDLE_HANDLES,
    ) {
        if (!extension_loaded('curl')) {
            throw new \RuntimeException('ext-curl is not loaded; use StreamTransport instead');
        }
        if ($this->maxResponseBytes < 0) {
            throw new \InvalidArgumentException('maxResponseBytes must not be negative');
        }
        if ($this->maxIdleHandles < 0) {
            throw new \InvalidArgumentException('maxIdleHandles must not be negative');
        }
        $this->pid = function_exists('getmypid') ? (int) getmypid() : 0;
    }

    public function __destruct()
    {
        $this->close();
    }

    /** Release every idle cURL handle held by this transport. */
    public function close(): void
    {
        // Since PHP 8.0 a CurlHandle is an object freed when dropped; curl_close() is a no-op
        // and deprecated from PHP 8.5, so clearing the pool releases every handle cleanly.
        $this->idleHandles = [];
    }

    /** Number of idle handles currently pooled for connection reuse. */
    public function idleHandleCount(): int
    {
        $this->resetIfForked();

        return count($this->idleHandles);
    }

    private function resetIfForked(): void
    {
        $current = function_exists('getmypid') ? (int) getmypid() : 0;
        if ($current !== $this->pid) {
            $this->idleHandles = [];
            $this->pid = $current;
        }
    }

    private static function supportsHttp2(): bool
    {
        if (self::$http2Supported !== null) {
            return self::$http2Supported;
        }
        if (!defined('CURL_HTTP_VERSION_2TLS') || !defined('CURL_VERSION_HTTP2')) {
            return self::$http2Supported = false;
        }
        $version = curl_version();
        $features = is_array($version) && is_int($version['features'] ?? null) ? $version['features'] : 0;

        return self::$http2Supported = ($features & CURL_VERSION_HTTP2) !== 0;
    }

    /**
     * Non-idempotent requests (POST/PATCH without an Idempotency-Key) must never
     * reuse an idle keep-alive socket where libcurl's Curl_retry_request could
     * silently resend the request after an early server disconnect.
     *
     * @param array<string,string> $lowerHeaders
     */
    private static function isNonIdempotentRequest(string $method, array $lowerHeaders): bool
    {
        $upper = strtoupper($method);
        if (in_array($upper, ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE'], true)) {
            return false;
        }

        return !array_key_exists('idempotency-key', $lowerHeaders);
    }

    private function checkoutHandle(): \CurlHandle
    {
        $this->resetIfForked();
        // Popping removes the handle from the idle pool before use so re-entrant callers
        // (such as concurrent Fibers) never share a live CurlHandle.
        if ($this->idleHandles !== []) {
            $handle = array_pop($this->idleHandles);
            curl_reset($handle);

            return $handle;
        }

        $handle = curl_init();
        if ($handle === false) {
            throw new SparkRayTransportError('could not initialise a cURL handle');
        }

        return $handle;
    }

    /**
     * @param array<string,string> $headers
     * @param string|resource|null $body
     * @param array<string,string> $responseHeaders
     *
     * @return array<int,mixed>
     */
    private function baseOptions(
        string $method,
        string $url,
        array $headers,
        $body,
        float $timeoutSeconds,
        array &$responseHeaders,
    ): array {
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT_MS => max(1, (int) round($timeoutSeconds * 1000)),
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) round($this->connectTimeoutSeconds * 1000)),
            // Never follow redirects: the API does not send 3xx, and a signed URL's redirect
            // target is outside what the signature covers, so following one would send the bytes,
            // headers and all, somewhere unverified.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($_handle, string $line) use (&$responseHeaders): int {
                if (preg_match('#^HTTP/\d(?:\.\d)?\s+\d{3}#i', $line) === 1) {
                    // Reset on each status line so 1xx or proxy CONNECT headers do not leak.
                    $responseHeaders = [];

                    return strlen($line);
                }
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ];

        if (self::supportsHttp2()) {
            $options[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
        }

        $lowerHeaders = array_change_key_case($headers, CASE_LOWER);
        if (!array_key_exists('accept-encoding', $lowerHeaders)) {
            // Negotiate gzip/deflate automatically; libcurl decompresses before invoking
            // CURLOPT_WRITEFUNCTION, so the response ceiling protects against zip bombs too.
            $options[CURLOPT_ENCODING] = '';
        }
        if (self::isNonIdempotentRequest($method, $lowerHeaders)) {
            // Prevent libcurl from reusing a potentially stale keep-alive socket and
            // auto-resending a non-idempotent paid POST if the server disconnects early.
            $options[CURLOPT_FRESH_CONNECT] = true;
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        // Disable 100-continue. curl sends Expect: 100-continue automatically for large bodies,
        // and a good many object-storage endpoints never answer it, costing a wasted second on
        // every upload. An empty value after the colon is curl's convention for "remove this
        // header", not for sending an empty one.
        if (!array_key_exists('expect', $lowerHeaders)) {
            $headerLines[] = 'Expect:';
        }
        $options[CURLOPT_HTTPHEADER] = $headerLines;

        if (is_resource($body)) {
            // Streaming upload: a 90 MiB video never enters memory.
            $stat = fstat($body);
            $options[CURLOPT_UPLOAD] = true;
            $options[CURLOPT_INFILE] = $body;
            $options[CURLOPT_INFILESIZE] = is_array($stat) ? (int) $stat['size'] : -1;
        } elseif (is_string($body)) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        return $options;
    }

    public function send(
        string $method,
        string $url,
        array $headers,
        $body,
        float $timeoutSeconds,
    ): HttpResponse {
        $handle = $this->checkoutHandle();
        $reusable = false;

        try {
            $responseHeaders = [];
            $chunks = [];
            $receivedBytes = 0;
            $bodyOverflow = false;
            $maxBytes = $this->maxResponseBytes;

            $options = $this->baseOptions($method, $url, $headers, $body, $timeoutSeconds, $responseHeaders);
            $options[CURLOPT_WRITEFUNCTION] = static function ($_handle, string $chunk) use (
                &$chunks,
                &$receivedBytes,
                &$bodyOverflow,
                $maxBytes,
            ): int {
                $length = strlen($chunk);
                $receivedBytes += $length;
                if ($maxBytes > 0 && $receivedBytes > $maxBytes) {
                    $bodyOverflow = true;

                    // Returning 0 aborts the transfer immediately with CURLE_WRITE_ERROR (23)
                    // before buffering unbounded bytes in memory.
                    return 0;
                }
                $chunks[] = $chunk;

                return $length;
            };

            curl_setopt_array($handle, $options);
            $ok = curl_exec($handle);
            $errorNumber = curl_errno($handle);
            $errorMessage = curl_error($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

            if ($bodyOverflow) {
                throw new SparkRayTransportError(
                    sprintf(
                        'response body exceeded the local %d-byte ceiling; refusing to buffer an unbounded response',
                        $maxBytes,
                    ),
                    retryable: false,
                );
            }

            if ($ok === false || $errorNumber !== 0) {
                // 28 is CURLE_OPERATION_TIMEOUTED. It has to be thrown separately from other
                // transport failures because the two mean opposite things to a caller: a timeout means
                // the request may well have arrived and the outcome is unknown, whereas a refused
                // connection (7) or a failed TLS handshake (35) means it never went out at all - and
                // only the latter is safe to resend without an idempotency key. The literal is used
                // rather than the constant name: the number is stable in libcurl, while the constant
                // has two spellings across PHP versions.
                if ($errorNumber === 28) {
                    throw new SparkRayTimeoutError(sprintf(
                        'the request exceeded the local %.1fs timeout (curl error 28: %s)',
                        $timeoutSeconds,
                        $errorMessage === '' ? 'unknown' : $errorMessage,
                    ));
                }
                // The curl error number goes into the message to tell the remaining failures apart.
                // The URL does not: a signed URL contains credentials.
                throw new SparkRayTransportError(sprintf(
                    'network request failed (curl error %d: %s)',
                    $errorNumber,
                    $errorMessage === '' ? 'unknown' : $errorMessage,
                ));
            }

            $reusable = true;

            return new HttpResponse($status, $responseHeaders, implode('', $chunks));
        } finally {
            // Reset immediately so CURLOPT_INFILE, CURLOPT_WRITEFUNCTION, CURLOPT_HEADERFUNCTION
            // and header lists are detached right away while libcurl keeps its connection cache.
            curl_reset($handle);
            $this->resetIfForked();
            if ($reusable && count($this->idleHandles) < $this->maxIdleHandles) {
                $this->idleHandles[] = $handle;
            }
        }
    }

    public function sendStream(
        string $method,
        string $url,
        array $headers,
        $body,
        float $timeoutSeconds,
        callable $onChunk,
    ): array {
        $handle = $this->checkoutHandle();
        $reusable = false;

        try {
            $responseHeaders = [];
            $abortedByCallback = false;

            $options = $this->baseOptions($method, $url, $headers, $body, $timeoutSeconds, $responseHeaders);
            $options[CURLOPT_WRITEFUNCTION] = static function ($ch, string $chunk) use (
                &$responseHeaders,
                &$abortedByCallback,
                $onChunk,
            ): int {
                if ($abortedByCallback) {
                    return 0;
                }
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                if ($onChunk($chunk, $status, $responseHeaders) === false) {
                    $abortedByCallback = true;

                    return 0;
                }

                return strlen($chunk);
            };

            curl_setopt_array($handle, $options);
            $ok = curl_exec($handle);
            $errorNumber = curl_errno($handle);
            $errorMessage = curl_error($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

            if ($abortedByCallback) {
                return [$status, $responseHeaders];
            }

            if ($ok === false || $errorNumber !== 0) {
                if ($errorNumber === 28) {
                    throw new SparkRayTimeoutError(sprintf(
                        'the request exceeded the local %.1fs timeout (curl error 28: %s)',
                        $timeoutSeconds,
                        $errorMessage === '' ? 'unknown' : $errorMessage,
                    ));
                }
                throw new SparkRayTransportError(sprintf(
                    'network request failed (curl error %d: %s)',
                    $errorNumber,
                    $errorMessage === '' ? 'unknown' : $errorMessage,
                ));
            }

            $reusable = true;

            return [$status, $responseHeaders];
        } finally {
            curl_reset($handle);
            $this->resetIfForked();
            if ($reusable && count($this->idleHandles) < $this->maxIdleHandles) {
                $this->idleHandles[] = $handle;
            }
        }
    }
}

/**
 * Stream-wrapper transport for builds without ext-curl.
 *
 * Two ways it differs from {@see CurlTransport}, both of which can take a
 * process or a deployment down quietly:
 *
 *  - the `http://` wrapper has no streaming request body, so a resource body is
 *    read into memory in full. A 90 MiB upload then needs a `memory_limit`
 *    above 90 MiB. Use cURL for uploads whenever ext-curl exists.
 *  - it ignores the `http_proxy` / `https_proxy` environment variables that
 *    libcurl honours. Behind an egress proxy, cURL works and this does not; set
 *    the `proxy` context option below if that is where you are.
 */
final class StreamTransport implements StreamingTransport
{
    /** Default local ceiling on buffered response bodies (8 MiB). */
    public const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

    public function __construct(private readonly int $maxResponseBytes = self::MAX_RESPONSE_BYTES)
    {
        if ($this->maxResponseBytes < 0) {
            throw new \InvalidArgumentException('maxResponseBytes must not be negative');
        }
    }

    /**
     * @param list<string> $responseHeaderLines
     *
     * @return array{0: int, 1: array<string,string>}
     */
    private static function parseResponseHeaders(array $responseHeaderLines): array
    {
        $status = 0;
        $responseHeaders = [];
        foreach ($responseHeaderLines as $line) {
            if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#i', $line, $matches) === 1) {
                // Take the last status line: through a proxy there may be a 1xx or CONNECT line
                // ahead of it.
                $status = (int) $matches[1];
                $responseHeaders = [];
                continue;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }

        return [$status, $responseHeaders];
    }

    /**
     * @param resource $stream
     */
    private static function applyRemainingTimeout($stream, float $deadline): bool
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0.0) {
            return false;
        }
        $seconds = (int) floor($remaining);
        $micros = (int) round(($remaining - $seconds) * 1_000_000);
        if ($seconds === 0 && $micros === 0) {
            $micros = 1;
        }
        @stream_set_timeout($stream, $seconds, $micros);

        return true;
    }

    /**
     * Read from an HTTP stream while strictly enforcing a total wall-clock
     * deadline, even against slow-drip chunked responses where PHP's dechunk
     * stream filter would otherwise keep resetting per-read socket timeouts
     * inside a single blocking fread().
     *
     * @param resource                      $stream
     * @param callable(string): (bool|void) $onChunk Return false to stop early.
     *
     * @return array{timedOut: bool, readFailed: bool}
     */
    private static function readStreamLoop($stream, float $deadline, callable $onChunk): array
    {
        $nonBlocking = @stream_set_blocking($stream, false);
        $canSelect = $nonBlocking;
        $sleepUs = 1000;
        $timedOut = false;
        $readFailed = false;

        try {
            while (!feof($stream)) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0.0) {
                    $timedOut = true;
                    break;
                }
                if (!$nonBlocking && !self::applyRemainingTimeout($stream, $deadline)) {
                    $timedOut = true;
                    break;
                }
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    $readFailed = true;
                    break;
                }
                if ($chunk !== '') {
                    $sleepUs = 1000;
                    if ($onChunk($chunk) === false) {
                        break;
                    }
                    continue;
                }
                if (feof($stream)) {
                    break;
                }
                if (!$nonBlocking) {
                    if (stream_get_meta_data($stream)['timed_out'] || microtime(true) >= $deadline) {
                        $timedOut = true;
                        break;
                    }
                    continue;
                }
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0.0) {
                    $timedOut = true;
                    break;
                }
                if ($canSelect) {
                    $read = [$stream];
                    $write = null;
                    $except = null;
                    $seconds = (int) floor($remaining);
                    $micros = max(1, (int) round(($remaining - $seconds) * 1_000_000));
                    try {
                        $ready = @stream_select($read, $write, $except, $seconds, $micros);
                        if ($ready === false) {
                            $canSelect = false;
                        } else {
                            continue;
                        }
                    } catch (\ValueError) {
                        // Filtered HTTP streams (e.g. Transfer-Encoding: chunked with the
                        // built-in dechunk filter) cannot be passed to stream_select().
                        $canSelect = false;
                    }
                }
                $remUs = (int) floor(($deadline - microtime(true)) * 1_000_000);
                if ($remUs <= 0) {
                    $timedOut = true;
                    break;
                }
                usleep(min($sleepUs, $remUs));
                $sleepUs = min($sleepUs * 2, 10000);
            }
        } finally {
            fclose($stream);
        }

        return ['timedOut' => $timedOut, 'readFailed' => $readFailed];
    }

    public function send(
        string $method,
        string $url,
        array $headers,
        $body,
        float $timeoutSeconds,
    ): HttpResponse {
        if (is_resource($body)) {
            $body = stream_get_contents($body);
            if ($body === false) {
                throw new SparkRayTransportError('could not read the request body stream');
            }
        }

        $lowerHeaders = array_change_key_case($headers, CASE_LOWER);
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        if (function_exists('gzdecode') && !array_key_exists('accept-encoding', $lowerHeaders)) {
            $headerLines[] = 'Accept-Encoding: gzip';
        }
        if (is_string($body)) {
            $headerLines[] = 'Content-Length: ' . strlen($body);
        }

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headerLines),
                'content' => is_string($body) ? $body : '',
                'timeout' => $timeoutSeconds,
                // Without this, a 4xx or 5xx makes file_get_contents return false and emit a
                // warning, and the error body - code and request_id included - is lost entirely.
                'ignore_errors' => true,
                'follow_location' => 0,
                'protocol_version' => 1.1,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $responseHeaderLines = [];
        $startedAt = microtime(true);
        $deadline = $startedAt + $timeoutSeconds;
        // Warnings are suppressed with @ and the return value is used instead: a warning would
        // write the upstream address into the log.
        //
        // fopen plus stream_get_meta_data is used rather than file_get_contents in order to obtain
        // the response headers: the magic local $http_response_header is deprecated from PHP 8.5,
        // and its deprecation notice is emitted at compile time - `php -l` alone produces it, so no
        // runtime branch such as function_exists can hold it back. Switching to
        // http_get_last_response_headers() would cut support down to 8.5 and above.
        $stream = @fopen($url, 'rb', false, $context);
        $raw = false;
        $overflow = false;
        $timedOut = false;
        $readFailed = false;
        if ($stream !== false) {
            $wrapperData = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            if (is_array($wrapperData)) {
                $responseHeaderLines = $wrapperData;
            }
            $chunks = [];
            $receivedBytes = 0;
            $maxBytes = $this->maxResponseBytes;
            $outcome = self::readStreamLoop(
                $stream,
                $deadline,
                static function (string $chunk) use (&$chunks, &$receivedBytes, &$overflow, $maxBytes): bool {
                    $receivedBytes += strlen($chunk);
                    if ($maxBytes > 0 && $receivedBytes > $maxBytes) {
                        $overflow = true;

                        return false;
                    }
                    $chunks[] = $chunk;

                    return true;
                },
            );
            $timedOut = $outcome['timedOut'];
            $readFailed = $outcome['readFailed'];
            if (!$readFailed && !$overflow && !$timedOut) {
                $raw = implode('', $chunks);
            }
        }
        if ($overflow) {
            throw new SparkRayTransportError(
                sprintf(
                    'response body exceeded the local %d-byte ceiling; refusing to buffer an unbounded response',
                    $this->maxResponseBytes,
                ),
                retryable: false,
            );
        }
        if ($timedOut) {
            throw new SparkRayTimeoutError(sprintf(
                'the request exceeded the local %.1fs timeout (stream wrapper)',
                $timeoutSeconds,
            ));
        }
        if ($readFailed) {
            throw new SparkRayTransportError('network request failed while reading response (stream wrapper)');
        }
        if ($raw === false && $responseHeaderLines === []) {
            // The stream wrapper reports no error number, so the only usable signal is "no
            // response at all, yet the entire timeout budget was consumed". This is best effort
            // rather than a precise determination, and the cost of being wrong is asymmetric, so
            // borderline cases are counted as timeouts: mistaking a timeout for a connection
            // failure would let a caller believe the request never went out and resend it without
            // a key, whereas the opposite merely costs one automatic retry.
            if (microtime(true) - $startedAt >= $timeoutSeconds) {
                throw new SparkRayTimeoutError(sprintf(
                    'the request exceeded the local %.1fs timeout (stream wrapper)',
                    $timeoutSeconds,
                ));
            }
            throw new SparkRayTransportError('network request failed (stream wrapper)');
        }

        [$status, $responseHeaders] = self::parseResponseHeaders($responseHeaderLines);

        $bodyText = is_string($raw) ? $raw : '';
        $encoding = strtolower(trim($responseHeaders['content-encoding'] ?? ''));
        if ($bodyText !== '' && ($encoding === 'gzip' || $encoding === 'x-gzip') && function_exists('gzdecode')) {
            $maxBytes = $this->maxResponseBytes;
            $decoded = $maxBytes > 0 ? @gzdecode($bodyText, $maxBytes + 1) : @gzdecode($bodyText);
            if ($decoded === false) {
                if ($status >= 400) {
                    // Preserve upstream HTTP error status (e.g. a 502 proxy page with a
                    // mismatched Content-Encoding header) so the caller can classify/retry it.
                    return new HttpResponse($status, $responseHeaders, '');
                }
                throw new SparkRayTransportError(
                    sprintf(
                        'response body could not be decoded or exceeded the local %d-byte ceiling',
                        $maxBytes,
                    ),
                    retryable: false,
                );
            }
            if ($maxBytes > 0 && strlen($decoded) > $maxBytes) {
                throw new SparkRayTransportError(
                    sprintf(
                        'response body exceeded the local %d-byte ceiling; refusing to buffer an unbounded response',
                        $maxBytes,
                    ),
                    retryable: false,
                );
            }
            $bodyText = $decoded;
        }

        return new HttpResponse($status, $responseHeaders, $bodyText);
    }

    public function sendStream(
        string $method,
        string $url,
        array $headers,
        $body,
        float $timeoutSeconds,
        callable $onChunk,
    ): array {
        if (is_resource($body)) {
            $body = stream_get_contents($body);
            if ($body === false) {
                throw new SparkRayTransportError('could not read the request body stream');
            }
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        if (is_string($body)) {
            $headerLines[] = 'Content-Length: ' . strlen($body);
        }

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headerLines),
                'content' => is_string($body) ? $body : '',
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
                'follow_location' => 0,
                'protocol_version' => 1.1,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $startedAt = microtime(true);
        $deadline = $startedAt + $timeoutSeconds;
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            if (microtime(true) - $startedAt >= $timeoutSeconds) {
                throw new SparkRayTimeoutError(sprintf(
                    'the request exceeded the local %.1fs timeout (stream wrapper)',
                    $timeoutSeconds,
                ));
            }
            throw new SparkRayTransportError('network request failed (stream wrapper)');
        }

        $wrapperData = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $responseHeaderLines = is_array($wrapperData) ? $wrapperData : [];
        [$status, $responseHeaders] = self::parseResponseHeaders($responseHeaderLines);

        $outcome = self::readStreamLoop(
            $stream,
            $deadline,
            static fn (string $chunk) => $onChunk($chunk, $status, $responseHeaders),
        );

        if ($outcome['readFailed']) {
            throw new SparkRayTransportError('network request failed while reading stream (stream wrapper)');
        }
        if ($outcome['timedOut']) {
            throw new SparkRayTimeoutError(sprintf(
                'the request exceeded the local %.1fs timeout (stream wrapper)',
                $timeoutSeconds,
            ));
        }

        return [$status, $responseHeaders];
    }
}

/* -- Client ---------------------------------------------------------------- */

/**
 * What the attempts of one paid call leave behind for its error to report.
 *
 * @internal
 */
final class CreateOutcome
{
    /**
     * Reasons of a 503 from a prompt rewrite that settle the matter: it failed
     * and was not charged, or was never started.
     */
    private const REWRITE_NOT_CHARGED = ['ENHANCEMENT_FAILED', 'ENHANCEMENT_UNAVAILABLE'];

    /** Some attempt may have created the task without telling us. */
    public bool $unknown = false;

    /** Read from a success whose body could not be used. */
    public ?string $taskId = null;

    /** @param bool $rewrite The call is a prompt rewrite, which has no task header and its own rules. */
    public function __construct(private readonly bool $rewrite = false)
    {
    }

    public function unanswered(): void
    {
        $this->unknown = true;
    }

    /** An answer that did not yield a usable result, by the HTTP status it amounts to. */
    public function answered(HttpResponse $response, int $status, ?string $reason = null): void
    {
        if ($this->rewrite) {
            // 409: an earlier request under this key has no result yet. It may still get one, and be charged.
            if (!in_array($reason, self::REWRITE_NOT_CHARGED, true)
                && ($status < 300 || $status === 408 || $status === 409 || $status >= 500)) {
                $this->unknown = true;
            }
        } elseif ($status >= 200 && $status < 300) {
            $this->unknown = true;
            // Only on a success: the server names the task before it knows whether it will be
            // accepted, so a refusal can carry the ID of a task that was never charged.
            $taskId = trim($response->header('X-SparkRay-Task-Id') ?? '');
            $this->taskId = $taskId === '' ? null : $taskId;
        } elseif ($status === 408 || $status >= 500) {
            $this->unknown = true;
        }
    }
}

final class SparkRayClient
{
    /**
     * The API origin. Paths are absolute: `/v1/...` for the task and model
     * surface, `/api/v1/...` for the job surface. A base URL that still ends
     * in `/api/v1` (the 0.1 form) is accepted and that suffix is dropped.
     */
    public const API_BASE_URL = 'https://api.sparkray.ai';

    /** Job-surface prefix. */
    private const JOBS = '/api/v1';

    /** Per-API-call ceiling. JSON requests have no reason to take longer. */
    public const REQUEST_TIMEOUT_SECONDS = 30.0;

    /**
     * The ceiling for a create (`createTask()`, `retryTask()` and the one inside
     * `run()`) when the constructor got no `requestTimeoutSeconds`. The server
     * can take almost 30 seconds to accept a task, and hanging up early loses
     * its answer.
     */
    public const CREATE_TIMEOUT_SECONDS = 40.0;

    /**
     * The ceiling for `enhancePrompt()` when the constructor got no
     * `requestTimeoutSeconds`. The server rewrites while the call waits and can
     * try for 40 seconds before it gives up; hanging up early loses a result it
     * may charge.
     */
    public const ENHANCE_TIMEOUT_SECONDS = 50.0;

    /**
     * The direct-to-storage PUT gets its own, much longer ceiling.
     *
     * 30 seconds is right for a JSON call and wrong for bytes: the audio/video
     * limit is 90 MiB, which 30 seconds would demand be pushed at ~25 Mbps.
     * Real uploads would be cut off half-way and report a timeout, which reads
     * like a network fault but is this client hanging up on itself. Ten minutes
     * covers 90 MiB at ~1.2 Mbps.
     */
    public const UPLOAD_TIMEOUT_SECONDS = 600.0;

    /**
     * Local ceiling for one whole streamed answer in
     * {@see self::collectStream()}, which returns only when the stream ends.
     * A local default, not a platform limit; pass `timeoutSeconds` to change it.
     */
    public const STREAM_TIMEOUT_SECONDS = 300.0;

    /**
     * Local polling deadline until a task record with a readable `deadlineAt`
     * has been seen; from then on the wait ends at `deadlineAt` plus
     * {@see self::WAIT_GRACE_SECONDS}. Not a platform SLA.
     */
    public const WAIT_TIMEOUT_SECONDS = 600.0;

    /** Added to a task's `deadlineAt` to form the default wait deadline. */
    public const WAIT_GRACE_SECONDS = 60.0;

    public const WAIT_INTERVAL_SECONDS = 2.0;
    public const MAX_WAIT_INTERVAL_SECONDS = 20.0;
    public const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;
    public const POLL_HINT_HEADER = 'X-SparkRay-Poll-After-Ms';

    private const POLL_HINT_MIN_SECONDS = 0.5;
    private const POLL_HINT_MAX_SECONDS = 30.0;
    private const POLL_ERROR_BASE_SECONDS = 3.0;
    private const POLL_ERROR_CAP_SECONDS = 30.0;
    private const MAX_PARSED_RETRY_AFTER_SECONDS = 31536000.0;

    /**
     * Below this much budget left, {@see self::waitForTerminal()} stops polling.
     *
     * A poll fired with a near-zero timeout is a poll that will time out, and
     * that timeout comes from the request layer, which does not know which task
     * it was polling for. Stopping here instead means the caller gets the wait
     * timeout, which carries the task ID — the one thing needed to reconcile a
     * task that is still running and still billable.
     */
    public const MIN_POLL_BUDGET_SECONDS = 1.0;

    /**
     * Ceiling on the encoded request body, from the `CreateTaskRequest.input`
     * description: "The complete JSON request must fit within 2097152 bytes."
     * Checked locally so an oversized prompt fails with a clear message instead
     * of a 413.
     */
    public const MAX_REQUEST_BYTES = 2097152;

    /** Longest `Idempotency-Key` the API accepts. */
    public const MAX_IDEMPOTENCY_KEY_LENGTH = 255;

    /**
     * The Composer package this client ships as.
     *
     * The **single source of the version** is the git tag Composer resolved this
     * package to, which Composer records in its own install metadata and
     * {@see self::installedVersion()} reads back. There is deliberately no
     * version constant here and none in composer.json: a second copy of the
     * number is a copy that drifts, and a User-Agent that misreports the version
     * is worse than one that omits it.
     */
    public const PACKAGE_NAME = 'sparkray/sparkray-php';

    /**
     * The product token of the `User-Agent`.
     *
     * Sent bare, with no version, whenever Composer's metadata is not there to
     * read — which is the case for the single-file copy this client is
     * deliberately still usable as.
     */
    public const USER_AGENT_PRODUCT = 'sparkray-php';

    /** Resolved once per process by {@see self::userAgent()}. */
    private static ?string $userAgent = null;

    private readonly string $apiKey;
    private readonly string $baseUrl;
    private readonly Transport $transport;
    private readonly float $requestTimeoutSeconds;
    private readonly float $createTimeoutSeconds;
    private readonly float $enhanceTimeoutSeconds;

    /**
     * The asset library the key reaches: the personal library for a personal
     * key, or the team's shared library for a team key.
     *
     * Save files once and reference them as `sparkray://a/<id>` in any media field
     * of model inputs sent with keys of the same workspace, until they are
     * deleted.
     */
    public readonly SparkRayAssets $assets;

    /**
     * The API key is read from the environment and from nowhere else.
     *
     * There is intentionally no way to pass a key as an argument: a key in an
     * argument is a key in a stack trace, in a `var_dump`, and eventually in a
     * commit. If the key lives in a secret manager, export it into the process
     * environment at boot — that is the one place this client looks.
     *
     * Under php-fpm, `getenv()` may be empty while the value is present in
     * `$_SERVER`, so both are checked.
     *
     * Automatic retries follow one policy: reads, quotes, the content purge and
     * every create or retry (which always carry an `Idempotency-Key`, reused on
     * each attempt) are retried on network errors, 429 and 500/502/503/504.
     * Other 4xx answers, a 429 for too many active tasks, and streams are never
     * retried. All attempts share the call's time budget, so an attempt that
     * times out having used all of it is not repeated.
     *
     * @param float|null $requestTimeoutSeconds Time budget of one API call, retries included. Without it,
     *                                      creates get {@see self::CREATE_TIMEOUT_SECONDS}, prompt
     *                                      rewrites {@see self::ENHANCE_TIMEOUT_SECONDS} and every other
     *                                      call {@see self::REQUEST_TIMEOUT_SECONDS}.
     * @param int   $maxRetries             Automatic retries per call, on top of the first attempt.
     * @param float $retryBaseDelaySeconds  First backoff step; doubles per attempt with jitter.
     * @param float $maxRetryDelaySeconds   Ceiling of the computed backoff.
     * @param float $maxRetryAfterSeconds   A `Retry-After` up to this long is honoured; a longer one is
     *                                      not slept through: the error goes back to the caller.
     */
    public function __construct(
        string $apiKeyEnvVar = 'SPARKRAY_API_KEY',
        string $baseUrl = self::API_BASE_URL,
        ?Transport $transport = null,
        ?float $requestTimeoutSeconds = null,
        private readonly float $uploadTimeoutSeconds = self::UPLOAD_TIMEOUT_SECONDS,
        private readonly int $maxRetries = 2,
        private readonly float $retryBaseDelaySeconds = 0.5,
        private readonly float $maxRetryDelaySeconds = 8.0,
        private readonly ?\Closure $sleeper = null,
        private readonly float $maxRetryAfterSeconds = 60.0,
        private readonly ?\Closure $randomizer = null,
    ) {
        $key = getenv($apiKeyEnvVar);
        if (!is_string($key) || trim($key) === '') {
            $key = is_string($_SERVER[$apiKeyEnvVar] ?? null) ? $_SERVER[$apiKeyEnvVar] : '';
        }
        $key = trim($key);
        if ($key === '') {
            throw new \InvalidArgumentException(sprintf(
                '%s is not set. Export the API key into the environment; never hard-code it.',
                $apiKeyEnvVar,
            ));
        }
        // A line break would turn this value into a second header injected into the request.
        if (strpbrk($key, "\r\n") !== false) {
            throw new \InvalidArgumentException(sprintf('%s must not contain line breaks', $apiKeyEnvVar));
        }
        $this->apiKey = $key;
        $this->requestTimeoutSeconds = $requestTimeoutSeconds ?? self::REQUEST_TIMEOUT_SECONDS;
        $this->createTimeoutSeconds = $requestTimeoutSeconds ?? self::CREATE_TIMEOUT_SECONDS;
        $this->enhanceTimeoutSeconds = $requestTimeoutSeconds ?? self::ENHANCE_TIMEOUT_SECONDS;
        $this->baseUrl = self::normalizeBaseUrl($baseUrl);
        $this->transport = $transport ?? (extension_loaded('curl') ? new CurlTransport() : new StreamTransport());
        // Every asset library call is safe to repeat: reads, a rename and a delete are idempotent
        // by contract, and a save always carries an Idempotency-Key, the same one on every attempt.
        $this->assets = new SparkRayAssets(
            $this,
            fn (string $method, string $path, ?array $body = null, array $headers = []): array => $this->requireArray(
                $this->request(
                    $method,
                    self::JOBS . $path,
                    body: $body,
                    headers: $headers,
                    retryable: true,
                    capability: $method === 'GET' ? 'read_assets' : 'manage_assets',
                ),
            ),
        );
    }

    /** Release pooled transport handles early when done with this client. */
    public function close(): void
    {
        if ($this->transport instanceof CurlTransport) {
            $this->transport->close();
        }
    }

    /**
     * The API key travels on every call, so the base URL must be HTTPS.
     *
     * Loopback `http://` is the one exception, for a developer pointing this at
     * a local stub. Credentials, queries and fragments in a base URL are
     * rejected rather than silently dropped when paths are appended to it.
     */
    private static function normalizeBaseUrl(string $value): string
    {
        $parts = parse_url($value);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException('baseUrl must be an absolute URL');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('baseUrl must not contain credentials');
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('baseUrl must not contain a query or fragment');
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $isLoopback = $host === 'localhost' || $host === '::1' || str_starts_with($host, '127.');
        if (strtolower($parts['scheme']) !== 'https' && !($isLoopback && strtolower($parts['scheme']) === 'http')) {
            throw new \InvalidArgumentException(
                'baseUrl must use HTTPS; plain HTTP is allowed only for loopback development',
            );
        }

        $origin = rtrim($value, '/');
        // 0.1 took the job-surface root as its base URL. Paths are absolute now, so that suffix
        // would be doubled; drop it rather than break every existing configuration.
        if (str_ends_with($origin, self::JOBS)) {
            $origin = substr($origin, 0, -strlen(self::JOBS));
        }

        return $origin;
    }

    /** Limit debug output to configuration that cannot include authorization headers. */
    public function __debugInfo(): array
    {
        return [
            'requestTimeoutSeconds' => $this->requestTimeoutSeconds,
            'uploadTimeoutSeconds' => $this->uploadTimeoutSeconds,
            'maxRetries' => $this->maxRetries,
        ];
    }

    private function redact(string $value): string
    {
        return str_replace($this->apiKey, '[redacted]', $value);
    }

    /* -- Catalogue --------------------------------------------------------- */

    /**
     * List every callable model with this account's prices.
     *
     * `GET /api/v1/models`. Returns `{total, items}`. The catalogue is the only
     * contractual source of `model` values for `createTask`; do not hard-code
     * identifiers, and do not read them off a web page.
     *
     * @param string|null $modality image, video, audio or text.
     * @param string|null $task     Exact task, e.g. `text-to-image`. Image editing
     *                              accepts both `edit` and `image-to-image`.
     *
     * @return array<string,mixed>
     */
    public function listModels(
        ?string $modality = null,
        ?string $provider = null,
        ?string $task = null,
        ?string $search = null,
        ?bool $includeSchema = null,
        ?bool $includeExamples = null,
    ): array {
        $suffix = self::queryString([
            'modality' => $modality,
            'provider' => $provider,
            'task' => $task,
            'search' => $search,
            'includeSchema' => $includeSchema === null ? null : ($includeSchema ? '1' : '0'),
            'includeExamples' => $includeExamples === null ? null : ($includeExamples ? '1' : '0'),
        ]);

        return $this->requireArray($this->request('GET', self::JOBS . '/models' . $suffix, retryable: true));
    }

    /**
     * Fetch one model, including its input JSON Schema.
     *
     * `GET /api/v1/models/{model}`. Model identifiers contain slashes and are
     * sent as path segments (`/api/v1/models/<publisher>/<model>/<task>`), each
     * segment encoded on its own, as the contract's `getModel` describes. Needs
     * no key permission, which makes it a free read-only connectivity check.
     *
     * The returned schema is what the request `input` is validated against;
     * render forms from it rather than from any static copy.
     *
     * @return array<string,mixed>
     */
    public function getModel(string $model): array
    {
        $segments = explode('/', $this->requireIdentifier($model, 'model'));
        $encoded = implode('/', array_map('rawurlencode', $segments));

        return $this->requireArray($this->request('GET', self::JOBS . '/models/' . $encoded, retryable: true));
    }

    /** @return array{object:string,data:list<array{id:string,object:string}>} */
    public function listModelIds(): array
    {
        return $this->requireArray($this->request('GET', '/v1/models', retryable: true));
    }

    /** @return array{tier:array<string,mixed>,bytes:int,count:int,limitBytes:int,maxCount:int,full:bool,usage:array{count:int,bytes:int},limits:array<string,mixed>} */
    public function getAssetsUsage(): array
    {
        return $this->requireArray($this->request(
            'GET', self::JOBS . '/assets/usage', retryable: true, capability: 'read_assets',
        ));
    }

    /** @return array{items:list<array<string,mixed>>,nextCursor?:string} */
    public function listAssetEntities(?string $kind = null, ?string $cursor = null, ?int $limit = null): array
    {
        $query = self::queryString(['kind' => $kind, 'cursor' => $cursor, 'limit' => $limit]);

        return $this->requireArray($this->request(
            'GET', self::JOBS . '/assets/entities' . $query, retryable: true, capability: 'read_assets',
        ));
    }

    /** @return array{id:string,uri:string,kind:string,name:string,count:int,assets:list<array<string,mixed>>} */
    public function getAssetEntity(string $entityId): array
    {
        $id = $this->requireIdentifier($entityId, 'entityId');
        if ($id === '.' || $id === '..') {
            throw new \InvalidArgumentException('invalid entityId');
        }

        return $this->requireArray($this->request(
            'GET', self::JOBS . '/assets/entities/' . rawurlencode($id), retryable: true, capability: 'read_assets',
        ));
    }

    /**
     * Rewrite a prompt and wait for the result. **Paid**, and sent once.
     *
     * A key that already produced a rewrite returns that one, with `replayed`
     * set and at no extra cost, whatever the new prompt says: use a key for one
     * request only. A rewrite that fails is not charged, and its key stays used
     * (409), so try again with a new one.
     *
     * Every {@see SparkRayError} raised here answers `idempotencyKey()`,
     * generated or not. When `outcomeUnknown()` is true the rewrite may have
     * been charged; the identical request under that key then returns it. A 409
     * means it is still running or failed without a charge.
     *
     * @return array{prompt:string,costUsd:string,taskId:string,settled:bool,replayed:bool}
     */
    public function enhancePrompt(
        string $prompt,
        ?string $taskType = null,
        ?string $approach = null,
        ?string $look = null,
        ?string $idempotencyKey = null,
        ?string $model = null,
        ?string $locale = null,
        ?string $language = null,
        ?string $direction = null,
    ): array {
        if (trim($prompt) === '') {
            throw new \InvalidArgumentException('prompt is required');
        }
        $body = array_filter([
            'prompt' => $prompt, 'task' => $taskType, 'approach' => $approach, 'look' => $look,
            'model' => $model, 'locale' => $locale, 'language' => $language, 'direction' => $direction,
        ], static fn (?string $value): bool => $value !== null);

        $key = $this->idempotencyHeader($idempotencyKey);
        $outcome = new CreateOutcome(rewrite: true);
        try {
            [$data] = $this->sendApiRequest(
                'POST', self::JOBS . '/prompts/enhance', $body, ['Idempotency-Key' => $key],
                timeoutSeconds: $this->enhanceTimeoutSeconds, capability: 'run_models', outcome: $outcome,
            );

            return $this->requireArray($data);
        } catch (SparkRayError $error) {
            throw $error->duringRewrite($key, $outcome->unknown);
        }
    }

    /** Import a direct public URL. A token is accepted only for huggingface.co.
     * @return array<string,mixed>
     */
    public function importFile(string $url, ?string $token = null): array
    {
        $body = ['url' => $this->requireIdentifier($url, 'url')];
        if ($token !== null) {
            $body['token'] = $this->requireIdentifier($token, 'token');
        }

        return $this->requireArray($this->request(
            'POST', self::JOBS . '/files/import', $body, capability: 'run_models',
        ));
    }

    /* -- Quotes and the spend guard ---------------------------------------- */

    /**
     * Price a task without creating it. Free and read-only.
     *
     * `POST /api/v1/jobs/quote`. Returns `{serverTime, model, amountUsd, amount,
     * currency, unit, quantity, priceType, …}`. `amountUsd` is the amount that
     * would be reserved for this exact input, as a decimal USD **string**;
     * some models add `maxAmountUsd` (the worst case) and `expectedAmountUsd`.
     *
     * A quote is an estimate, not a locked price: it reserves nothing, creates
     * nothing and does not expire into anything. Check it with
     * {@see self::checkQuote()} before creating, or let {@see self::run()} do
     * quote, check and create in one call. A 503 raises
     * {@see SparkRayPricingUnavailableError}: retry later.
     *
     * @param array<string,mixed> $input
     *
     * @return array<string,mixed>
     */
    public function quote(string $model, array $input = []): array
    {
        $body = ['model' => $this->requireIdentifier($model, 'model'), 'input' => self::jsonObject($input)];

        // A quote moves no money and creates no task, so retrying is safe.
        return $this->requireArray($this->request(
            'POST',
            self::JOBS . '/jobs/quote',
            body: $body,
            retryable: true,
            pricing: true,
            capability: 'run_models',
        ));
    }

    /**
     * The spend guard: decide whether a quote allows creating the task.
     *
     * Identical in every SparkRay SDK:
     *
     *  1. The quote is usable only when `amountUsd` (or, when that is absent or
     *     empty, `amount`) parses as a decimal above zero. Missing, empty,
     *     malformed, zero or negative means "no price":
     *     {@see SparkRayQuoteUnusableError}, and no task may be created. A
     *     missing amount is never read as zero.
     *  2. The worst case is `max(amountUsd, maxAmountUsd)` when `maxAmountUsd`
     *     parses, else `amountUsd`.
     *  3. With a ceiling, a worst case above it raises
     *     {@see SparkRayBudgetExceededError}.
     *
     * The returned {@see QuoteCheck::$expectedCost} is the quoted amount
     * exactly as sent; pass it as `expectedCost` to {@see self::createTask()}
     * so the server refuses (409) instead of reserving more. All comparisons
     * use integer nano-dollars, never floats.
     *
     * @param array<string,mixed> $quote      What {@see self::quote()} returned.
     * @param string|int|null     $maxCostUsd Decimal USD ceiling, such as `'0.50'`.
     */
    public static function checkQuote(array $quote, string|int|null $maxCostUsd = null): QuoteCheck
    {
        $ceiling = $maxCostUsd === null ? null : self::positiveUsd($maxCostUsd, 'maxCostUsd');
        $raw = $quote['amountUsd'] ?? null;
        if ($raw === null || $raw === '') {
            $raw = $quote['amount'] ?? null;
        }
        $amount = self::parseUsd($raw);
        if ($amount === null) {
            throw new SparkRayQuoteUnusableError(
                sprintf('the quote carries no usable amount (%s); refusing to spend', (string) json_encode($raw)),
                $quote,
            );
        }
        if ($amount <= 0) {
            throw new SparkRayQuoteUnusableError(
                sprintf('the quoted amount %s is not above zero; refusing to spend', (string) json_encode($raw)),
                $quote,
            );
        }
        $worst = $amount;
        $maxAmount = self::parseUsd($quote['maxAmountUsd'] ?? null);
        if ($maxAmount !== null && $maxAmount > $worst) {
            $worst = $maxAmount;
        }
        if ($ceiling !== null && $worst > $ceiling) {
            throw new SparkRayBudgetExceededError(
                sprintf(
                    'the worst case of %s USD is above maxCostUsd %s USD; nothing was created',
                    self::formatUsd($worst),
                    self::formatUsd($ceiling),
                ),
                $quote,
                self::formatUsd($worst),
                self::formatUsd($ceiling),
            );
        }

        return new QuoteCheck(
            amountNanos: $amount,
            worstCaseNanos: $worst,
            expectedCost: is_string($raw) ? trim($raw) : self::formatUsd($amount),
            maxCostNanos: $ceiling,
            quote: $quote,
        );
    }

    /**
     * Quote, check, create and (by default) wait: the guarded paid run.
     *
     *  1. Quotes the exact request (free). A failed quote raises its own error
     *     and a quote without a usable price raises
     *     {@see SparkRayQuoteUnusableError}: either way nothing is created.
     *  2. A worst case above `$maxCostUsd` raises {@see SparkRayBudgetExceededError}.
     *  3. Creates the task with `expectedCost` = the quoted `amountUsd`. If the
     *     price rose in between, {@see SparkRayPriceChangedError} is raised and
     *     nothing is resubmitted.
     *  4. With `$wait` (the default) returns the terminal record, raising
     *     {@see SparkRayTaskFailedError} for `failed` / `expired` / `canceled`
     *     and {@see SparkRayWaitTimeoutError} (with `taskId`) on timeout.
     *
     * Once the task is accepted, every {@see SparkRayError} raised here answers
     * `taskId()`, a rejected poll included: the task is billed normally, so read
     * it with that ID and never call `run()` again for the same work. A failure
     * of the create itself answers `idempotencyKey()` and `outcomeUnknown()`.
     *
     * There is no way to skip the price check: a price that cannot be verified
     * never turns into a submitted task.
     *
     * @param array<string,mixed> $input
     * @param string|int          $maxCostUsd Decimal USD ceiling for this one task, such as `'0.50'`.
     *
     * @return array<string,mixed>
     */
    public function run(
        string $model,
        array $input,
        string|int $maxCostUsd,
        ?string $idempotencyKey = null,
        ?string $webhookUrl = null,
        bool $wait = true,
        ?float $timeoutSeconds = null,
    ): array {
        // Refuse a bad ceiling or key before any call is made.
        self::positiveUsd($maxCostUsd, 'maxCostUsd');
        $key = $this->idempotencyHeader($idempotencyKey);
        $check = self::checkQuote($this->quote($model, $input), $maxCostUsd);
        $created = $this->createTask(
            model: $model,
            input: $input,
            idempotencyKey: $key,
            webhookUrl: $webhookUrl,
            expectedCost: $check->expectedCost,
        );
        if (!$wait) {
            return $created;
        }
        try {
            return $this->waitForTerminal($created['taskId'], timeoutSeconds: $timeoutSeconds, raiseOnFailure: true);
        } catch (SparkRayError $error) {
            throw $error->afterAcceptance($created['taskId'], $key);
        }
    }

    /* -- Tasks -------------------------------------------------------------- */

    /**
     * Create one asynchronous task. **Paid.**
     *
     * `POST /v1/tasks` → HTTP 202 with `{taskId, id, model, state,
     * estimatedCost, createdAt}`. Accepted is not finished: wait with
     * {@see self::waitForTerminal()}. `estimatedCost` is the amount reserved
     * (held), not the final charge.
     *
     * An `Idempotency-Key` goes out on every create: `$idempotencyKey` when
     * given, otherwise a fresh random one, and this client's own retries of
     * the call reuse it. Keep it when you resend after an uncertain outcome
     * (timeout, connection reset): the same key with the same request returns
     * the original task instead of creating and billing a second one, while
     * the same key with a different request answers 409
     * ({@see SparkRayIdempotencyConflictError}). A changed request always needs
     * a new key. Every {@see SparkRayError} raised here answers
     * `idempotencyKey()`, generated or not, and `outcomeUnknown()`.
     *
     * Prefer {@see self::run()}, which quotes and checks the price first.
     *
     * @param array<string,mixed> $input        Model-specific parameters.
     * @param string|null         $webhookUrl   Public HTTPS endpoint that receives `task.succeeded` /
     *                                          `task.failed`; see {@see SparkRayWebhook}.
     * @param string|null         $expectedCost Decimal USD string, normally the quote's `amountUsd`.
     *                                          A higher reservation is refused with
     *                                          {@see SparkRayPriceChangedError}; nothing is created.
     * @param string|null         $callBackUrl  Older name for `$webhookUrl`.
     *
     * @return array<string,mixed>
     */
    public function createTask(
        string $model,
        array $input = [],
        ?string $idempotencyKey = null,
        ?string $webhookUrl = null,
        ?string $expectedCost = null,
        ?string $callBackUrl = null,
    ): array {
        $body = ['model' => $this->requireIdentifier($model, 'model'), 'input' => self::jsonObject($input)];
        if ($expectedCost !== null) {
            self::positiveUsd($expectedCost, 'expectedCost');
            $body['expectedCost'] = trim($expectedCost);
        }
        if ($webhookUrl !== null && $callBackUrl !== null && $webhookUrl !== $callBackUrl) {
            throw new \InvalidArgumentException('pass webhookUrl or callBackUrl, not two different URLs');
        }
        $hook = $webhookUrl ?? $callBackUrl;
        if ($hook !== null) {
            $body['webhookUrl'] = $this->requireIdentifier($hook, 'webhookUrl');
        }

        return $this->submit('/v1/tasks', $body, $idempotencyKey);
    }

    /**
     * One paid create. Every failure leaves here carrying its key and what the
     * attempts say about whether the task exists: a generated key that is not
     * handed back turns a resend into a second charge.
     *
     * @param array<string,mixed> $body
     *
     * @return array<string,mixed>
     */
    private function submit(string $path, array $body, ?string $idempotencyKey): array
    {
        $key = $this->idempotencyHeader($idempotencyKey);
        $outcome = new CreateOutcome();
        try {
            [$data] = $this->sendApiRequest(
                'POST',
                $path,
                body: $body,
                headers: ['Idempotency-Key' => $key],
                // Safe to retry: every attempt carries the same key, so the server returns the
                // original task rather than creating a second one.
                retryable: true,
                timeoutSeconds: $this->createTimeoutSeconds,
                pricing: true,
                capability: 'run_models',
                outcome: $outcome,
            );
            $created = self::normalizeTask($data);
            if (!is_string($created['taskId'] ?? null) || trim($created['taskId']) === '') {
                if ($outcome->taskId === null) {
                    throw new SparkRayError('the create response carried no taskId', status: 202);
                }
                $created['taskId'] = $this->redact($outcome->taskId);
            }

            return $created;
        } catch (SparkRayError $error) {
            throw $error->duringCreate(
                $key,
                $body['expectedCost'] ?? null,
                $outcome->taskId === null ? null : $this->redact($outcome->taskId),
                $outcome->unknown,
            );
        }
    }

    /**
     * Read one task: the `TaskRecord`.
     *
     * `GET /v1/tasks/{taskId}`. `cost` is the reservation while `settled` is
     * false and the final charge once it is true. `output` is present only
     * while outputs are retained (see `contentState`); its shape is
     * model-specific. `errorCode: review_pending` on a non-terminal task means
     * the submission is being verified — see {@see self::isReviewPending()}.
     *
     * A key only sees the tasks it created itself: another key's task ID
     * answers 404.
     *
     * @param float|null $timeoutSeconds Ceiling for this one call including its
     *                                   automatic retries.
     *
     * @return array<string,mixed>
     */
    public function getTask(string $taskId, ?float $timeoutSeconds = null): array
    {
        return self::normalizeTask($this->request(
            'GET',
            $this->taskPath($taskId),
            retryable: true,
            timeoutSeconds: $timeoutSeconds,
            capability: 'read_tasks',
        ));
    }

    /**
     * Single non-retried task poll used by {@see self::waitForTerminal()}.
     *
     * @return array{0: array<string,mixed>, 1: ?float}
     */
    private function pollTask(string $taskId, float $timeoutSeconds): array
    {
        [$data, $response] = $this->sendApiRequest(
            'GET',
            $this->taskPath($taskId),
            retryable: false,
            timeoutSeconds: $timeoutSeconds,
            capability: 'read_tasks',
        );

        return [
            self::normalizeTask($data),
            self::parsePollAfterMs($response->header(self::POLL_HINT_HEADER)),
        ];
    }

    /**
     * Poll until the task is terminal, and return the record.
     *
     * Polls starting at two seconds (2s -> 3s -> 4.5s in the first 15s),
     * progressively backing off with jitter to 20 seconds, and honours server
     * `Retry-After` and `X-SparkRay-Poll-After-Ms` headers. Pass
     * `$intervalSeconds` / `$maxIntervalSeconds` to override the polling
     * cadence. Transient poll errors (network, 429, 5xx) are retried inside
     * the same deadline without nested inner `getTask()` retries; anything
     * else is raised. A `succeeded` task whose assets are still `pending`
     * keeps being polled.
     *
     * The deadline is `$timeoutSeconds` when given; otherwise the task's own
     * `deadlineAt` plus 60 seconds of grace, read from the first poll (ten
     * minutes until a record with a readable `deadlineAt` arrives). Running out
     * raises {@see SparkRayWaitTimeoutError} carrying the task ID: the task
     * keeps running and is billed normally, so resume polling with that ID —
     * never resubmit.
     *
     * `errorCode: review_pending` on a queued task is not a failure: polling
     * simply continues.
     *
     * For anything longer than a request-response cycle, prefer `webhookUrl`
     * plus {@see SparkRayWebhook}: a PHP-FPM worker blocked on a video is a
     * worker that is not serving traffic.
     *
     * @param callable(array<string,mixed>):void|null $onUpdate           Called with each poll result.
     * @param bool                                    $raiseOnFailure     Raise {@see SparkRayTaskFailedError}
     *                                                                    for `failed`, `expired` and
     *                                                                    `canceled` instead of returning them.
     * @param float|null                              $intervalSeconds    Custom initial poll interval in seconds.
     * @param float|null                              $maxIntervalSeconds Custom maximum poll interval in seconds.
     *
     * @return array<string,mixed>
     */
    public function waitForTerminal(
        string $taskId,
        ?float $timeoutSeconds = null,
        ?callable $onUpdate = null,
        bool $raiseOnFailure = false,
        ?float $intervalSeconds = null,
        ?float $maxIntervalSeconds = null,
    ): array {
        $id = $this->requireIdentifier($taskId, 'taskId');
        if ($intervalSeconds !== null && (!is_finite($intervalSeconds) || $intervalSeconds <= 0.0)) {
            throw new \InvalidArgumentException('intervalSeconds must be positive');
        }
        if ($maxIntervalSeconds !== null && (!is_finite($maxIntervalSeconds) || $maxIntervalSeconds <= 0.0)) {
            throw new \InvalidArgumentException('maxIntervalSeconds must be positive');
        }
        if ($intervalSeconds !== null && $maxIntervalSeconds !== null && $maxIntervalSeconds < $intervalSeconds) {
            throw new \InvalidArgumentException('maxIntervalSeconds must be at least intervalSeconds');
        }

        $customInterval = $intervalSeconds !== null;
        $customMaxInterval = $maxIntervalSeconds !== null;
        $effectiveMax = $maxIntervalSeconds ?? ($intervalSeconds !== null
            ? max(self::MAX_WAIT_INTERVAL_SECONDS, $intervalSeconds)
            : self::MAX_WAIT_INTERVAL_SECONDS);
        $interval = $intervalSeconds ?? min(self::WAIT_INTERVAL_SECONDS, $effectiveMax);

        $deadline = $this->now() + ($timeoutSeconds ?? self::WAIT_TIMEOUT_SECONDS);
        $deadlineFromRecord = $timeoutSeconds !== null;
        $consecutiveErrors = 0;

        while (true) {
            $remaining = $deadline - $this->now();
            // When the remaining budget cannot fund a meaningful request, stop and throw the
            // timeout below - the one that carries the task ID. A request with a near-zero budget
            // would only fail inside request(), which does not know which task it was polling.
            if ($remaining < self::MIN_POLL_BUDGET_SECONDS) {
                break;
            }

            $task = null;
            $pollHint = null;
            try {
                // Single non-retried poll: waitForTerminal owns backoff and Retry-After directly,
                // avoiding 3x inner retry amplification during 429/503 storms.
                [$task, $pollHint] = $this->pollTask($id, min($this->requestTimeoutSeconds, $remaining));
            } catch (SparkRayTimeoutError $error) {
                // One poll timing out is not this wait failing: back off while budget remains.
                $consecutiveErrors++;
                $remainingAfter = max(0.0, $deadline - $this->now());
                $errorBase = min(self::POLL_ERROR_CAP_SECONDS, self::POLL_ERROR_BASE_SECONDS * (2 ** ($consecutiveErrors - 1)));
                $pause = max($this->jitter(min($interval, $effectiveMax)), $this->jitter($errorBase));
                $delay = min($pause, $remainingAfter);
                if ($delay > 0.0) {
                    $this->sleep($delay);
                }
                $interval = min($interval * 1.5, $effectiveMax);
                continue;
            } catch (SparkRayError $error) {
                $transient = $error->isRetryable();
                if (!$transient) {
                    throw $error;
                }
                $consecutiveErrors++;
                $remainingAfter = max(0.0, $deadline - $this->now());
                $errorBase = min(self::POLL_ERROR_CAP_SECONDS, self::POLL_ERROR_BASE_SECONDS * (2 ** ($consecutiveErrors - 1)));
                $errorDelay = $this->jitter($errorBase);
                $pollDelay = $this->jitter(min($interval, $effectiveMax));
                $retryAfter = $error->retryAfterSeconds;

                if ($retryAfter !== null) {
                    // Never violate Retry-After. If waiting it out leaves no budget for another
                    // poll, stop immediately and raise SparkRayWaitTimeoutError with the task ID.
                    if ($retryAfter > $remainingAfter - self::MIN_POLL_BUDGET_SECONDS) {
                        break;
                    }
                    $retryWait = min(
                        $this->retryAfterWithJitter($retryAfter),
                        max($retryAfter, $remainingAfter - self::MIN_POLL_BUDGET_SECONDS),
                    );
                    if ($consecutiveErrors >= 2) {
                        $pause = max($retryWait, $errorDelay);
                    } elseif ($retryAfter > 0.0) {
                        $pause = $retryWait;
                    } else {
                        $pause = max($pollDelay, $errorDelay);
                    }
                } else {
                    $pause = max($pollDelay, $errorDelay);
                }

                $delay = min($pause, $remainingAfter);
                if ($delay > 0.0) {
                    $this->sleep($delay);
                }
                $interval = min($interval * 1.5, $effectiveMax);
                continue;
            }

            $consecutiveErrors = 0;
            if (!$deadlineFromRecord) {
                $recordDeadline = self::parseTime($task['deadlineAt'] ?? null);
                if ($recordDeadline !== null) {
                    $deadline = $recordDeadline + self::WAIT_GRACE_SECONDS;
                    $deadlineFromRecord = true;
                }
            }
            if ($onUpdate !== null) {
                $onUpdate($task);
            }

            $raw = is_string($task['state'] ?? null) ? $task['state'] : '';
            $state = TaskState::tryFrom($raw);
            if ($state === null) {
                // An unknown state is not treated as terminal: calling it finished would
                // silently discard a task that is still running.
                throw new SparkRayError(sprintf('unknown task state "%s"', $this->redact($raw)), status: 200);
            }
            if ($state->isTerminal() && !self::hasPendingAssets($task)) {
                if ($raiseOnFailure && $state !== TaskState::Succeeded) {
                    foreach (['taskId', 'errorMessage', 'errorCode'] as $field) {
                        if (is_string($task[$field] ?? null)) {
                            $task[$field] = $this->redact($task[$field]);
                        }
                    }
                    throw new SparkRayTaskFailedError($task);
                }

                return $task;
            }

            $remainingAfter = max(0.0, $deadline - $this->now());
            if ($pollHint !== null && !$customInterval && !$customMaxInterval) {
                $rawDelay = $this->hintJitter($pollHint);
            } else {
                // Clamp before jittering so polling at the ceiling still spreads across workers.
                $rawDelay = $this->jitter(min($interval, $effectiveMax));
            }
            // Avoid a long final blind spot: if sleeping $rawDelay would push remaining budget
            // below 1 s while > 2 s remain, wake ~1.5 s before the deadline for one final poll.
            if ($remainingAfter > 2.0 && $rawDelay > $remainingAfter - 1.5) {
                $delay = max(0.0, $remainingAfter - 1.5);
            } else {
                $delay = min($rawDelay, $remainingAfter);
            }
            if ($delay > 0.0) {
                $this->sleep($delay);
            }
            $interval = min($interval * 1.5, $effectiveMax);
        }

        throw new SparkRayWaitTimeoutError(
            sprintf(
                'task %s did not reach a terminal state before the local deadline; its remote state is '
                . 'unknown and it may still be running (and billed). Resume polling with this task ID; '
                . 'never resubmit.',
                $id,
            ),
            taskId: $id,
        );
    }

    /**
     * Whether the submission is still being verified: `errorCode:
     * review_pending` on a task that is not terminal.
     *
     * The task exists. Keep the ID and keep polling; never resubmit. It is not
     * a failure.
     *
     * @param array<string,mixed> $task
     */
    public static function isReviewPending(array $task): bool
    {
        return ($task['errorCode'] ?? null) === 'review_pending' && !self::isTerminal($task);
    }

    /**
     * Create a NEW paid task from a task's retained request. **Paid.**
     *
     * `POST /api/v1/jobs/retry` → `{taskId, sourceTaskId, state,
     * estimatedCost}`. The source task is never modified; price, permissions
     * and balance are evaluated again. As with {@see self::createTask()}, an
     * `Idempotency-Key` is always sent (generated when omitted), reused for this
     * call's own retries and reported by a failure. `$expectedCost`, when given, must be a positive
     * decimal; a higher reservation is refused with
     * {@see SparkRayPriceChangedError}.
     *
     * 409 with reason `RETRY_UNAVAILABLE` (being verified, purged, never
     * accepted) or `RETRY_IN_BATCH` is a {@see SparkRayConflictError}.
     *
     * @return array<string,mixed>
     */
    public function retryTask(string $taskId, ?string $idempotencyKey = null, ?string $expectedCost = null): array
    {
        $body = ['taskId' => $this->requireIdentifier($taskId, 'taskId')];
        if ($expectedCost !== null) {
            self::positiveUsd($expectedCost, 'expectedCost');
            $body['expectedCost'] = trim($expectedCost);
        }

        return $this->submit(self::JOBS . '/jobs/retry', $body, $idempotencyKey);
    }

    /**
     * Permanently remove a settled task's inputs and outputs.
     *
     * `DELETE /v1/tasks/{taskId}/content` → `{taskId, contentState: "purged",
     * contentRemovedBy, purgedAt, billingRetained: true, mediaDeletionPending}`.
     * **Billing records stay.** Idempotent, so it is retried like a read.
     * Needs the key's `purge_tasks` permission.
     *
     * This is not a cancel — there is no cancel endpoint. A task that is
     * queued, running, being verified or not yet settled answers 409.
     *
     * @return array<string,mixed>
     */
    public function purgeTask(string $taskId): array
    {
        return $this->requireArray($this->request(
            'DELETE',
            $this->taskPath($taskId) . '/content',
            retryable: true,
            capability: 'purge_tasks',
        ));
    }

    /* -- Streamed text ------------------------------------------------------ */

    /**
     * Run a text model and return its whole streamed answer. **Paid.**
     *
     * `POST /api/v1/jobs/stream` with `{model, input}` answers `text/event-stream`:
     * chat-completion chunks as `data: {…}` lines, terminated by `data: [DONE]`.
     * This method reads the response to its end and then returns it, so the
     * tokens are not delivered one by one; for that, use an OpenAI-compatible
     * client against `/v1/chat/completions`.
     *
     * Exactly one request is sent: a stream is never retried, because a retry
     * is a second paid request. In order:
     *
     *  - a non-2xx answer, or a JSON error body, raises the same typed
     *    {@see SparkRayError} as any other call (402, 403, 429, 502, 503 …);
     *    nothing was streamed;
     *  - a 2xx answer that is not `text/event-stream` raises
     *    {@see SparkRayStreamError};
     *  - an `error` object inside a `data:` line, or a line that is not a JSON
     *    object, raises {@see SparkRayStreamError} with the text so far;
     *  - an end of stream without `data: [DONE]` raises
     *    {@see SparkRayStreamInterruptedError} with the text so far.
     *
     * Each of those carries `$taskId` (`X-SparkRay-Task-Id`) when the server
     * sent it. A local timeout or a network failure raises
     * {@see SparkRayTimeoutError} or {@see SparkRayTransportError}, and then
     * the partial text is not available.
     *
     * @param array<string,mixed> $input          Chat-completion parameters such as `messages` and `max_tokens`.
     * @param string|null         $idempotencyKey Sent as `Idempotency-Key` when given.
     * @param float|null          $timeoutSeconds Ceiling for the whole stream; defaults to
     *                                            {@see self::STREAM_TIMEOUT_SECONDS}.
     */
    public function collectStream(
        string $model,
        array $input = [],
        ?string $idempotencyKey = null,
        ?float $timeoutSeconds = null,
    ): StreamResult {
        $timeout = $timeoutSeconds ?? self::STREAM_TIMEOUT_SECONDS;
        if ($timeout <= 0) {
            throw new \InvalidArgumentException('timeoutSeconds must be positive');
        }
        $headers = [
            'Accept' => 'text/event-stream',
            'Authorization' => 'Bearer ' . $this->apiKey,
            'User-Agent' => self::userAgent(),
            'Content-Type' => 'application/json',
        ];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $this->idempotencyHeader($idempotencyKey);
        }
        $encoded = json_encode(
            ['model' => $this->requireIdentifier($model, 'model'), 'input' => self::jsonObject($input)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        if (strlen($encoded) > self::MAX_REQUEST_BYTES) {
            throw new SparkRayInvalidRequestError(sprintf(
                'the encoded request is %d bytes; the limit is %d',
                strlen($encoded),
                self::MAX_REQUEST_BYTES,
            ), status: 413, businessCode: 413);
        }

        // One attempt only. Timeouts and transport failures propagate unchanged.
        $text = '';
        $chunks = [];
        $done = false;
        $streamError = null;
        $processLine = function (
            string $line,
            int $status,
            ?string $taskId,
            string $requestId,
        ) use (&$text, &$chunks, &$done, &$streamError): bool {
            if (strlen($line) > self::MAX_RESPONSE_BYTES) {
                $streamError = new SparkRayStreamError(
                    sprintf('a stream line exceeded the local %d-byte ceiling', self::MAX_RESPONSE_BYTES),
                    taskId: $taskId,
                    partialText: $text,
                    status: $status,
                    requestId: $this->redact($requestId),
                );

                return false;
            }
            // Blank separators, comments (":" keep-alives) and event:, id: or retry: fields carry no
            // payload here.
            if (!str_starts_with($line, 'data:')) {
                return true;
            }
            $data = trim(substr($line, 5));
            if ($data === '') {
                return true;
            }
            if ($data === '[DONE]') {
                $done = true;

                return false;
            }
            $event = json_decode($data, true);
            // Associative decoding maps both [] and {} to the same empty PHP array.
            if (!is_array($event) || !str_starts_with($data, '{')) {
                $streamError = new SparkRayStreamError(
                    'the stream carried an event that is not a JSON object',
                    taskId: $taskId,
                    partialText: $text,
                    status: $status,
                    requestId: $this->redact($requestId),
                );

                return false;
            }
            if (array_key_exists('error', $event) && $event['error'] !== null) {
                $detail = $event['error'];
                $message = is_array($detail) && is_string($detail['message'] ?? null) && $detail['message'] !== ''
                    ? $detail['message']
                    : (is_string($detail) && $detail !== '' ? $detail : 'the stream reported an error');
                $type = is_array($detail) && is_string($detail['type'] ?? null) ? $detail['type'] : null;
                $code = is_array($detail) ? ($detail['code'] ?? null) : null;
                $streamError = new SparkRayStreamError(
                    $this->redact($message),
                    taskId: $taskId,
                    partialText: $text,
                    status: $status,
                    requestId: $this->redact($requestId),
                    errorType: $type === null ? null : $this->redact($type),
                    errorCode: is_string($code) || is_int($code) ? $this->redact((string) $code) : null,
                );

                return false;
            }
            $chunks[] = $event;
            foreach (is_array($event['choices'] ?? null) ? $event['choices'] : [] as $choice) {
                $delta = is_array($choice) ? ($choice['delta'] ?? null) : null;
                if (is_array($delta) && is_string($delta['content'] ?? null)) {
                    $text .= $delta['content'];
                }
            }

            return true;
        };

        $url = $this->baseUrl . self::JOBS . '/jobs/stream';
        if ($this->transport instanceof StreamingTransport) {
            $isEventStream = null;
            $errorBody = '';
            $lineBuffer = '';
            $streamTaskId = null;
            $streamRequestId = '';

            [$status, $responseHeaders] = $this->transport->sendStream(
                'POST',
                $url,
                $headers,
                $encoded,
                $timeout,
                function (string $chunk, int $chunkStatus, array $chunkHeaders) use (
                    &$isEventStream,
                    &$errorBody,
                    &$lineBuffer,
                    &$streamTaskId,
                    &$streamRequestId,
                    &$streamError,
                    &$text,
                    $processLine,
                ): bool {
                    if ($isEventStream === null) {
                        $ct = strtolower($chunkHeaders['content-type'] ?? '');
                        $isEventStream = $chunkStatus >= 200 && $chunkStatus < 300 && str_contains($ct, 'text/event-stream');
                        $tid = $chunkHeaders['x-sparkray-task-id'] ?? null;
                        $streamTaskId = ($tid === null || $tid === '') ? null : $tid;
                        $streamRequestId = $chunkHeaders['x-sparkray-request-id'] ?? $chunkHeaders['x-request-id'] ?? '';
                    }
                    if (!$isEventStream) {
                        if (strlen($errorBody) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                            $errorBody .= substr($chunk, 0, max(0, self::MAX_RESPONSE_BYTES - strlen($errorBody)));

                            return false;
                        }
                        $errorBody .= $chunk;

                        return true;
                    }

                    $lineBuffer .= $chunk;
                    while (($newlinePos = strpos($lineBuffer, "\n")) !== false) {
                        $line = rtrim(substr($lineBuffer, 0, $newlinePos), "\r");
                        $lineBuffer = substr($lineBuffer, $newlinePos + 1);
                        if (!$processLine($line, $chunkStatus, $streamTaskId, $streamRequestId)) {
                            return false;
                        }
                    }
                    if (strlen($lineBuffer) > self::MAX_RESPONSE_BYTES) {
                        $streamError = new SparkRayStreamError(
                            sprintf('a stream line exceeded the local %d-byte ceiling', self::MAX_RESPONSE_BYTES),
                            taskId: $streamTaskId,
                            partialText: $text,
                            status: $chunkStatus,
                            requestId: $this->redact($streamRequestId),
                        );

                        return false;
                    }

                    return true;
                },
            );

            $response = new HttpResponse($status, $responseHeaders, $errorBody);
            $taskId = $response->header('X-SparkRay-Task-Id');
            $taskId = $taskId === null || $taskId === '' ? null : $taskId;
            $requestId = $response->header('X-SparkRay-Request-Id') ?? $response->header('X-Request-Id') ?? '';
            $contentType = strtolower($response->header('Content-Type') ?? '');
            $httpOk = $response->status >= 200 && $response->status < 300;

            if ($streamError !== null) {
                throw $streamError;
            }
            if (!$httpOk || !str_contains($contentType, 'text/event-stream')) {
                $decoded = json_decode($response->body, true);
                $isObject = is_array($decoded) && str_starts_with(ltrim($response->body), '{');
                $reportsError = $isObject && (isset($decoded['error']) || ($decoded['code'] ?? 200) !== 200);
                if (!$httpOk || $reportsError) {
                    throw $this->errorFor($response, $isObject ? $decoded : null, false, 'run_models');
                }
                throw new SparkRayStreamError(
                    sprintf(
                        'expected text/event-stream, got %s',
                        $contentType === '' ? 'no content type' : $this->redact($contentType),
                    ),
                    taskId: $taskId,
                    status: $response->status,
                    requestId: $this->redact($requestId),
                );
            }
            if (!$done && $lineBuffer !== '') {
                $processLine(rtrim($lineBuffer, "\r"), $status, $taskId, $requestId);
                if ($streamError !== null) {
                    throw $streamError;
                }
            }
        } else {
            $response = $this->transport->send('POST', $url, $headers, $encoded, $timeout);

            $taskId = $response->header('X-SparkRay-Task-Id');
            $taskId = $taskId === null || $taskId === '' ? null : $taskId;
            $requestId = $response->header('X-SparkRay-Request-Id') ?? $response->header('X-Request-Id') ?? '';
            $contentType = strtolower($response->header('Content-Type') ?? '');
            $httpOk = $response->status >= 200 && $response->status < 300;

            // Status and content type are checked before anything is parsed as a stream.
            if (!$httpOk || !str_contains($contentType, 'text/event-stream')) {
                $decoded = json_decode($response->body, true);
                $isObject = is_array($decoded) && str_starts_with(ltrim($response->body), '{');
                $reportsError = $isObject && (isset($decoded['error']) || ($decoded['code'] ?? 200) !== 200);
                if (!$httpOk || $reportsError) {
                    throw $this->errorFor($response, $isObject ? $decoded : null, false, 'run_models');
                }
                throw new SparkRayStreamError(
                    sprintf(
                        'expected text/event-stream, got %s',
                        $contentType === '' ? 'no content type' : $this->redact($contentType),
                    ),
                    taskId: $taskId,
                    status: $response->status,
                    requestId: $this->redact($requestId),
                );
            }

            foreach (preg_split('/\r\n|\r|\n/', $response->body) ?: [] as $line) {
                if (!$processLine($line, $response->status, $taskId, $requestId)) {
                    break;
                }
            }
            if ($streamError !== null) {
                throw $streamError;
            }
        }

        if (!$done) {
            throw new SparkRayStreamInterruptedError(
                'the stream ended without [DONE], so the answer is incomplete. It is not retried automatically: '
                . 'sending the request again is a second paid request.',
                taskId: $taskId,
                partialText: $text,
                status: $response->status,
                requestId: $this->redact($requestId),
            );
        }

        $servedModel = $response->header('X-SparkRay-Model');

        return new StreamResult(
            text: $text,
            chunks: $chunks,
            taskId: $taskId,
            model: $servedModel === null || $servedModel === '' ? null : $servedModel,
            requestId: $requestId,
        );
    }

    /* -- Account and history ----------------------------------------------- */

    /**
     * This API key's balance in USD.
     *
     * `GET /api/v1/chat/credit` → `{balance, available, held, currency: "USD"}`,
     * all decimal USD **strings** (`balance` equals `available`). Compare them
     * with {@see self::compareUsd()}, never by casting to float. `held` is
     * money reserved by tasks that have not settled yet. Needs the key's
     * `read_balance` permission.
     *
     * @return array<string,mixed>
     */
    public function getBalance(): array
    {
        return $this->requireArray($this->request('GET', self::JOBS . '/chat/credit', retryable: true, capability: 'read_balance'));
    }

    /**
     * Spend and call counts for this API key.
     *
     * `GET /api/v1/usage` → `{from, to, timeZone: "UTC", totalCalls,
     * totalSpend, pendingCalls, heldUsd, days, models, origins, keys}`. `from`
     * and `to` are UTC dates, both inclusive; the server defaults to the last
     * 30 days. Needs the key's `read_usage` permission.
     *
     * @param string|null $from Inclusive UTC date, `YYYY-MM-DD`.
     * @param string|null $to   Inclusive UTC date, `YYYY-MM-DD`.
     *
     * @return array<string,mixed>
     */
    public function getUsage(
        ?string $from = null,
        ?string $to = null,
        ?string $model = null,
        ?string $state = null,
        ?string $origin = null,
    ): array {
        $suffix = self::queryString([
            'from' => self::requireDate($from, 'from'),
            'to' => self::requireDate($to, 'to'),
            'model' => $model,
            'state' => $state,
            'origin' => $origin,
        ]);

        return $this->requireArray($this->request('GET', self::JOBS . '/usage' . $suffix, retryable: true, capability: 'read_usage'));
    }

    /**
     * One page of this key's tasks, newest first.
     *
     * `GET /v1/tasks` → `{object: "list", data, has_more, next_cursor}`;
     * `next_cursor` is `""` on the last page. {@see self::iterTasks()} walks
     * every page.
     *
     * @param string|null              $from   Inclusive bound: RFC 3339 or `YYYY-MM-DD` (UTC).
     * @param string|null              $to     Exclusive bound, same forms.
     * @param string|list<string>|null $state  One state or several (sent comma-separated).
     * @param string|list<string>|null $model  One model ID or several (sent as repeated parameters).
     * @param int|null                 $limit  Page size, 1 to 100; the server defaults to 50.
     * @param string|null              $cursor The previous page's `next_cursor`, unchanged.
     * @param string|null              $id     Exactly this task ID.
     * @param string|null              $q      Exactly this task or request ID.
     *
     * @return array<string,mixed>
     */
    public function listTasks(
        ?string $from = null,
        ?string $to = null,
        string|array|null $state = null,
        string|array|null $model = null,
        ?int $limit = null,
        ?string $cursor = null,
        ?string $id = null,
        ?string $q = null,
    ): array {
        $query = self::taskListQuery($from, $to, $state, $model, $limit, $id, $q);
        $query['cursor'] = $cursor;
        $page = $this->requireArray($this->request(
            'GET',
            '/v1/tasks' . self::queryString($query),
            retryable: true,
            capability: 'read_tasks',
        ));
        $items = [];
        foreach (is_array($page['data'] ?? null) ? $page['data'] : [] as $item) {
            if (is_array($item)) {
                $items[] = self::normalizeTask($item);
            }
        }
        $page['data'] = $items;

        return $page;
    }

    /**
     * Every matching task, following `next_cursor` page by page.
     *
     * Every filter is repeated unchanged on each request and only the cursor
     * moves. The walk stops when `has_more` is false **or** `next_cursor` is
     * empty, and a cursor the server repeats is refused rather than looped on.
     * The arguments are checked when this is called, not when iteration
     * starts.
     *
     * @param string|list<string>|null $state
     * @param string|list<string>|null $model
     *
     * @return \Generator<int, array<string,mixed>>
     */
    public function iterTasks(
        ?string $from = null,
        ?string $to = null,
        string|array|null $state = null,
        string|array|null $model = null,
        ?int $limit = null,
        ?string $id = null,
        ?string $q = null,
        ?string $cursor = null,
    ): \Generator {
        // Validate now; the generator below starts sending only when iterated.
        self::taskListQuery($from, $to, $state, $model, $limit, $id, $q);

        return (function () use ($from, $to, $state, $model, $limit, $id, $q, $cursor): \Generator {
            $seen = [];
            $next = $cursor;
            while (true) {
                $page = $this->listTasks(
                    from: $from,
                    to: $to,
                    state: $state,
                    model: $model,
                    limit: $limit,
                    cursor: $next,
                    id: $id,
                    q: $q,
                );
                foreach ($page['data'] as $task) {
                    yield $task;
                }
                $next = $page['next_cursor'] ?? null;
                if (($page['has_more'] ?? false) !== true || !is_string($next) || $next === '') {
                    return;
                }
                if (isset($seen[$next])) {
                    throw new SparkRayError('the task listing returned a cursor it had already returned', status: 200);
                }
                $seen[$next] = true;
            }
        })();
    }

    /* -- The three upload steps -------------------------------------------- */

    /**
     * Step 1 of 3: ask for a presigned upload ticket.
     *
     * `POST /api/v1/common/upload-url`, body `{contentType, bytes}`. The server
     * picks the object key. The response is `{fileId, key, uploadUrl, method,
     * headers, expiresAt, maxBytes}`.
     *
     * `bytes` must be the exact length that will be PUT. The commit step
     * compares it, and a mismatch answers 409.
     *
     * LoRA weights ({@see UploadContentType::Lora}) get a local ceiling of
     * their own; the ticket's `maxBytes` is what the server enforces.
     *
     * Not marked retryable: each call issues a new ticket, so a blind retry
     * quietly leaves an abandoned one behind.
     *
     * @return array<string,mixed>
     */
    public function createUploadUrl(UploadContentType|string $contentType, int $bytes): array
    {
        if ($bytes < 1) {
            throw new \InvalidArgumentException('bytes must be at least 1');
        }
        // A plain string is sent as given (the contract does not restrict the type); a known one
        // still gets the local size sanity check below.
        $typeValue = $contentType instanceof UploadContentType
            ? $contentType->value
            : $this->requireIdentifier($contentType, 'contentType');
        $known = $contentType instanceof UploadContentType ? $contentType : UploadContentType::tryFrom($typeValue);
        if ($known !== null && $bytes > $known->maxBytes()) {
            throw new SparkRayUploadError(sprintf(
                '%s uploads are limited to %d bytes; this file is %d',
                $known->value,
                $known->maxBytes(),
                $bytes,
            ), status: 413);
        }

        return $this->requireArray($this->request(
            'POST',
            self::JOBS . '/common/upload-url',
            body: ['contentType' => $typeValue, 'bytes' => $bytes],
        ));
    }

    /**
     * Step 3 of 3: commit the uploaded object.
     *
     * `POST /api/v1/files/{fileId}/commit`, no request body. The server compares
     * the stored byte count and media type against the ticket, checks the file
     * signature, hashes it, and copies it to an immutable private key.
     *
     * The returned `uri` — `sparkray://f/fil_...` — is the value to put in a model
     * input field; for LoRA weights, in `loras[].path`. The ticket's `key` is
     * only a compatibility alias and is not usable before this call succeeds.
     *
     * Uploads are temporary, at most 24 hours. To keep a file longer, save it
     * to the asset library with `$client->assets->create(source: 'upload', fileId: ...)`,
     * or upload and save in one call with `$client->assets->uploadFile()`.
     *
     * A 409 here means the uploaded bytes did not match the ticket (size or
     * content type); request a new ticket and upload again rather than
     * retrying the commit.
     * Repeating a successful commit is idempotent, so this call is retryable.
     *
     * @return array<string,mixed>
     */
    public function commitUploadedFile(string $fileId): array
    {
        $id = rawurlencode($this->requireIdentifier($fileId, 'fileId'));

        return $this->requireArray($this->request('POST', self::JOBS . '/files/' . $id . '/commit', retryable: true));
    }

    /**
     * All three upload steps for a local file, streaming the bytes.
     *
     * With {@see CurlTransport} the file is never loaded into memory, so a
     * 90 MiB video works under a default `memory_limit`.
     *
     * @return array<string,mixed> The committed file; `['uri']` goes into model input.
     */
    public function uploadFile(string $path, UploadContentType|string|null $contentType = null): array
    {
        $resolved = $contentType ?? UploadContentType::forPath($path);
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size < 1) {
            throw new SparkRayUploadError(sprintf('"%s" is not a readable, non-empty file', $path));
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new SparkRayUploadError(sprintf('could not open "%s" for reading', $path));
        }

        try {
            $ticket = $this->createUploadUrl($resolved, $size);
            $this->putToStorage($ticket, $handle, $size);
        } finally {
            fclose($handle);
        }

        return $this->commitUploadedFile((string) $ticket['fileId']);
    }

    /**
     * All three upload steps for bytes already in memory.
     *
     * @return array<string,mixed>
     */
    public function uploadBytes(string $data, UploadContentType|string $contentType): array
    {
        $length = strlen($data);
        $ticket = $this->createUploadUrl($contentType, $length);
        $this->putToStorage($ticket, $data, $length);

        return $this->commitUploadedFile((string) $ticket['fileId']);
    }

    /**
     * Step 2 of 3: PUT the bytes straight to object storage.
     *
     * Three rules, all of which have a failure mode attached:
     *
     *  1. **Forward the ticket's `headers` one for one, unchanged.** They are
     *     part of what the URL's signature covers. Dropping, renaming or
     *     re-casing one produces a 403 from the storage host that says nothing
     *     about which header was wrong.
     *  2. **Do not send the SparkRay `Authorization` header.** The URL is
     *     already signed; the storage host is a different origin, and attaching
     *     the key hands it to a third party for no benefit. This is why the PUT
     *     goes through the raw transport instead of {@see self::request()}.
     *  3. **No automatic retry.** The body stream has been consumed by the time
     *     a failure is visible; retrying would upload zero bytes and turn a
     *     clear storage error into a 409 at commit time. Retry the whole
     *     three-step flow from a fresh ticket instead.
     *
     * @param array<string,mixed> $ticket
     * @param string|resource     $body
     */
    private function putToStorage(array $ticket, $body, int $length): void
    {
        $maxBytes = is_int($ticket['maxBytes'] ?? null) ? $ticket['maxBytes'] : 0;
        if ($maxBytes > 0 && $length > $maxBytes) {
            throw new SparkRayUploadError(
                sprintf('file is %d bytes; the ticket allows %d', $length, $maxBytes),
                status: 413,
            );
        }

        $uploadUrl = is_string($ticket['uploadUrl'] ?? null) ? $ticket['uploadUrl'] : '';
        if ($uploadUrl === '') {
            throw new SparkRayUploadError('the upload ticket did not contain an uploadUrl');
        }

        $headers = [];
        foreach ((array) ($ticket['headers'] ?? []) as $name => $value) {
            $headers[(string) $name] = (string) $value;
        }
        $method = strtoupper(is_string($ticket['method'] ?? null) ? $ticket['method'] : 'PUT');

        $response = $this->transport->send($method, $uploadUrl, $headers, $body, $this->uploadTimeoutSeconds);
        if ($response->status < 200 || $response->status >= 300) {
            // The storage side's body is its own XML and is not part of the platform error
            // contract, so it is not passed on.
            throw new SparkRayUploadError(
                sprintf('the presigned upload failed with HTTP %d', $response->status),
                status: $response->status,
            );
        }
    }

    /**
     * Mint a fresh download URL for a finished task's output.
     *
     * `POST /api/v1/common/download-url`, body `{taskId, key?}`. Leave `key`
     * empty to select the first output.
     *
     * Usually unnecessary: a ready asset in `output.assets` already carries a
     * usable `url`, and polling the task again refreshes an expired one. This
     * endpoint is for the case where a link was stored and outlived its ~20
     * minute validity while the result itself is still within retention.
     *
     * The URL it returns is a bearer grant. Fetch it with no Authorization
     * header, and do not log it.
     *
     * @return array<string,mixed> `{key, url, expiresAt}`
     */
    public function createDownloadUrl(string $taskId, ?string $key = null): array
    {
        $body = ['taskId' => $this->requireIdentifier($taskId, 'taskId')];
        if ($key !== null) {
            $body['key'] = $key;
        }

        return $this->requireArray($this->request('POST', self::JOBS . '/common/download-url', body: $body, retryable: true, capability: 'read_tasks'));
    }

    /* -- Reading outputs ---------------------------------------------------- */

    /**
     * Whether this task has reached a state it will never leave.
     *
     * Terminal states are `succeeded`, `failed`, `expired` and `canceled`.
     * Terminal and "files downloadable" are separate facts: check `output` and
     * `contentState` (`present` or `purged`) as well.
     *
     * An unknown state reads as false. A state this client has never heard of is
     * not one it can call final, and treating it as terminal would drop a task
     * that is still running and still being billed.
     *
     * Terminal is not the same as ready: a `succeeded` task can still have
     * assets that have not landed. {@see self::waitForTerminal()} waits for both,
     * and {@see self::readyAssets()} filters to the ones with a usable URL.
     *
     * @param array<string,mixed> $task
     */
    public static function isTerminal(array $task): bool
    {
        $state = $task['state'] ?? null;

        return is_string($state) && (TaskState::tryFrom($state)?->isTerminal() ?? false);
    }

    /**
     * The text answer of a task, when it has one.
     *
     * **Not every successful task produces a file.** `TaskOutput` has an
     * optional `text` and an optional `assets` array, and some endpoints — a
     * transcription, for instance — answer purely in `text` and carry no
     * `assets` key at all. Code that reaches straight for `output.assets[0]`
     * throws on those. Check both.
     *
     * Null means the field was absent. An empty string means the field was
     * there and empty, which is a different fact and is returned as such — the
     * other clients for this API do the same, and folding the two together
     * would make a task that answered with nothing indistinguishable from one
     * that answered with files.
     *
     * A speech-to-text task that reports timing also carries
     * `output.transcript` — the detected language, per-word `start` / `end`
     * seconds and, for multichannel audio, one entry per channel. It is part of
     * the returned array as delivered; this method returns only the plain text.
     *
     * @param array<string,mixed> $task
     */
    public static function outputText(array $task): ?string
    {
        $output = $task['output'] ?? null;
        if (!is_array($output)) {
            return null;
        }
        $text = $output['text'] ?? null;

        return is_string($text) ? $text : null;
    }

    /**
     * The asset list of a task, always an array — empty when there is none.
     *
     * Assets may be `pending` (still being stored) or `unavailable` (gone), and
     * both of those lack a `url`. {@see self::readyAssets()} filters them out.
     *
     * Order matters on a layer decomposition: the first asset is the base image
     * and each later one is a transparent layer whose `layer` object holds its
     * `zIndex` and, when the model reports it, the `boundingBox` that places it
     * on the base. Stack by ascending `zIndex` to rebuild the picture.
     *
     * @param array<string,mixed> $task
     *
     * @return list<array<string,mixed>>
     */
    public static function outputAssets(array $task): array
    {
        $output = $task['output'] ?? null;
        if (!is_array($output) || !is_array($output['assets'] ?? null)) {
            return [];
        }

        return array_values(array_filter($output['assets'], 'is_array'));
    }

    /**
     * Assets that have a usable URL right now.
     *
     * The URLs are first-party signed GETs, normally valid for about 20 minutes
     * and never beyond the result retention window. They are bearer grants:
     * fetch them without the API key, and do not put them in logs or emails.
     *
     * @param array<string,mixed> $task
     *
     * @return list<array<string,mixed>>
     */
    public static function readyAssets(array $task): array
    {
        return array_values(array_filter(
            self::outputAssets($task),
            static fn (array $asset): bool => is_string($asset['url'] ?? null)
                && ($asset['pending'] ?? false) !== true
                && ($asset['unavailable'] ?? false) !== true,
        ));
    }

    /** True when the task succeeded but at least one asset has not landed yet. */
    private static function hasPendingAssets(array $task): bool
    {
        if (($task['state'] ?? null) !== TaskState::Succeeded->value) {
            return false;
        }
        foreach (self::outputAssets($task) as $asset) {
            if (($asset['pending'] ?? false) === true && ($asset['unavailable'] ?? false) !== true) {
                return true;
            }
        }

        return false;
    }

    /* -- Helpers ------------------------------------------------------------ */

    /**
     * A random idempotency key.
     *
     * Random is right for "submit this once" and wrong for "submit this order
     * once": if the key is regenerated on retry it deduplicates nothing. Derive
     * it from something stable in your own domain — an order ID, a row ID —
     * whenever one exists.
     */
    public static function idempotencyKey(string $prefix = 'sparkray'): string
    {
        return $prefix . '-' . bin2hex(random_bytes(16));
    }

    /**
     * A USD amount as integer nano-dollars (9 fractional digits), or null when
     * it is missing or not an exact decimal.
     *
     * Accepts decimal strings (what the API sends, such as `"0.050000000"`) and
     * integers. Floats are refused — a binary float is not a price — as are
     * booleans, empty strings, exponents, more than nine significant
     * fractional digits and amounts of a billion dollars or more. Pure string
     * and integer arithmetic; no bcmath or gmp needed.
     */
    public static function parseUsd(mixed $value): ?int
    {
        if (is_int($value)) {
            $limit = intdiv(PHP_INT_MAX, 1_000_000_000);
            if ($value > $limit || $value < -$limit) {
                return null;
            }

            return $value * 1_000_000_000;
        }
        if (!is_string($value)) {
            return null;
        }
        if (preg_match('/^([+-]?)(\d{1,9})(?:\.(\d{1,30}))?$/', trim($value), $match) !== 1) {
            return null;
        }
        $fraction = $match[3] ?? '';
        if (strlen($fraction) > 9) {
            if (trim(substr($fraction, 9), '0') !== '') {
                return null;
            }
            $fraction = substr($fraction, 0, 9);
        }
        $nanos = (int) $match[2] * 1_000_000_000 + (int) str_pad($fraction, 9, '0');

        return $match[1] === '-' ? -$nanos : $nanos;
    }

    /** Nano-dollars back to a decimal USD string with nine fractional digits, such as `"0.050000000"`. */
    public static function formatUsd(int $nanos): string
    {
        $sign = $nanos < 0 ? '-' : '';
        $absolute = abs($nanos);

        return sprintf('%s%d.%09d', $sign, intdiv($absolute, 1_000_000_000), $absolute % 1_000_000_000);
    }

    /** A caller-supplied amount that must be a positive decimal, in nano-dollars. */
    private static function positiveUsd(string|int $value, string $label): int
    {
        $nanos = self::parseUsd($value);
        if ($nanos === null || $nanos <= 0) {
            throw new \InvalidArgumentException(sprintf(
                '%s must be a positive decimal USD amount such as "0.50", not %s',
                $label,
                (string) json_encode($value),
            ));
        }

        return $nanos;
    }

    /**
     * A task response as an array with a top-level `taskId`. `POST /v1/tasks`
     * also sends `id`; either one fills the other's absence.
     *
     * @return array<string,mixed>
     */
    private static function normalizeTask(mixed $record): array
    {
        if (!is_array($record)) {
            throw new SparkRayError('the response data was not an object', status: 200);
        }
        if (!is_string($record['taskId'] ?? null) && is_string($record['id'] ?? null)) {
            $record['taskId'] = $record['id'];
        }

        return $record;
    }

    private function taskPath(string $taskId): string
    {
        return '/v1/tasks/' . rawurlencode($this->requireIdentifier($taskId, 'taskId'));
    }

    /** The caller's key, checked, or a fresh one for this logical create. */
    private function idempotencyHeader(?string $idempotencyKey): string
    {
        if ($idempotencyKey === null) {
            return self::idempotencyKey();
        }
        $key = $this->requireIdentifier($idempotencyKey, 'idempotencyKey');
        if (strlen($key) > self::MAX_IDEMPOTENCY_KEY_LENGTH) {
            throw new \InvalidArgumentException(sprintf(
                'idempotencyKey must be at most %d characters',
                self::MAX_IDEMPOTENCY_KEY_LENGTH,
            ));
        }

        return $key;
    }

    /**
     * The filters of a task listing, checked before anything is sent.
     *
     * @param string|list<string>|null $state
     * @param string|list<string>|null $model
     *
     * @return array<string,string|int|list<string>|null>
     */
    private static function taskListQuery(
        ?string $from,
        ?string $to,
        string|array|null $state,
        string|array|null $model,
        ?int $limit,
        ?string $id,
        ?string $q,
    ): array {
        // Only a non-positive limit is refused here; the upper bound belongs to the server.
        if ($limit !== null && $limit < 1) {
            throw new \InvalidArgumentException('limit must be a positive integer');
        }
        $states = self::manyValues($state, 'state');

        return [
            'from' => self::requireDateOrTime($from, 'from'),
            'to' => self::requireDateOrTime($to, 'to'),
            'state' => $states === null ? null : implode(',', $states),
            'model' => self::manyValues($model, 'model'),
            'limit' => $limit,
            'id' => $id,
            'q' => $q,
        ];
    }

    /**
     * Null, one non-blank string, or a list of them; an empty list is null.
     *
     * @param string|list<string>|null $value
     *
     * @return list<string>|null
     */
    private static function manyValues(string|array|null $value, string $label): ?array
    {
        if ($value === null) {
            return null;
        }
        $values = [];
        foreach (is_array($value) ? $value : [$value] as $item) {
            if (!is_string($item) || trim($item) === '') {
                throw new \InvalidArgumentException(sprintf(
                    '%s must be a non-empty string or a list of them; pass null to leave it unset',
                    $label,
                ));
            }
            $values[] = trim($item);
        }

        return $values === [] ? null : $values;
    }

    /** A Unix timestamp from an RFC 3339 string, or null. */
    private static function parseTime(mixed $value): ?float
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? null : (float) $timestamp;
    }

    /**
     * Compare two USD amounts from the API.
     *
     * Every amount in this API is a decimal string, deliberately: `estimatedCost`
     * carries up to nine decimal places, and `(float) '0.000000001'` is already
     * lossy. Casting them to float to compare or sum is how a billing
     * reconciliation ends up off by a cent.
     *
     * Uses ext-bcmath when present and falls back to a string comparison that is
     * exact for the API's fixed `^-?[0-9]+(\.[0-9]+)?$` shape.
     *
     * @return int -1, 0 or 1, like the spaceship operator.
     */
    public static function compareUsd(string $left, string $right): int
    {
        if (function_exists('bccomp')) {
            return bccomp($left, $right, 12);
        }

        $normalize = static function (string $value): array {
            $negative = str_starts_with($value, '-');
            $digits = ltrim($value, '+-');
            [$whole, $fraction] = array_pad(explode('.', $digits, 2), 2, '');

            return [$negative, ltrim($whole, '0'), rtrim($fraction, '0')];
        };

        [$leftNegative, $leftWhole, $leftFraction] = $normalize($left);
        [$rightNegative, $rightWhole, $rightFraction] = $normalize($right);
        if ($leftNegative !== $rightNegative) {
            return $leftNegative ? -1 : 1;
        }

        $sign = $leftNegative ? -1 : 1;
        if (strlen($leftWhole) !== strlen($rightWhole)) {
            return strlen($leftWhole) < strlen($rightWhole) ? -$sign : $sign;
        }
        if ($leftWhole !== $rightWhole) {
            return ($leftWhole < $rightWhole ? -1 : 1) * $sign;
        }

        $width = max(strlen($leftFraction), strlen($rightFraction));
        $leftFraction = str_pad($leftFraction, $width, '0');
        $rightFraction = str_pad($rightFraction, $width, '0');
        if ($leftFraction === $rightFraction) {
            return 0;
        }

        return ($leftFraction < $rightFraction ? -1 : 1) * $sign;
    }

    /* -- Request core -------------------------------------------------------- */

    /**
     * The `User-Agent` this client sends, resolved once per process.
     *
     * `sparkray-php/v0.2.0` when Composer installed the package from that tag
     * (a branch install reports its branch, such as `dev-main`), and a bare
     * `sparkray-php` when it did not. The version is never written down twice:
     * it is read from the install metadata Composer derives from the git tag,
     * so it either reports the release the caller actually has or says nothing.
     */
    private static function userAgent(): string
    {
        if (self::$userAgent !== null) {
            return self::$userAgent;
        }
        $version = self::installedVersion();

        return self::$userAgent = $version === null
            ? self::USER_AGENT_PRODUCT
            : self::USER_AGENT_PRODUCT . '/' . $version;
    }

    /**
     * This package's installed version, straight from Composer, or null.
     *
     * Null covers every case where there is no honest answer: no Composer
     * autoloader at all, a single file copied out of the package, or a path
     * repository that carries no version. The caller then sends the product
     * token alone rather than an invented number.
     */
    private static function installedVersion(): ?string
    {
        try {
            if (!class_exists(\Composer\InstalledVersions::class)) {
                return null;
            }
            if (!\Composer\InstalledVersions::isInstalled(self::PACKAGE_NAME)) {
                return null;
            }
            $version = \Composer\InstalledVersions::getPrettyVersion(self::PACKAGE_NAME);
        } catch (\Throwable) {
            return null;
        }
        if (!is_string($version) || $version === '') {
            return null;
        }
        // Header fields carry safe characters only: a version string derived on a dev branch may
        // contain slashes, spaces or even line breaks, and a line break here means a second header
        // injected into the request.
        $safe = preg_replace('/[^A-Za-z0-9._+-]/', '-', $version);

        return is_string($safe) && $safe !== '' ? $safe : null;
    }

    /**
     * One authenticated API call, with retries and response unwrapping.
     *
     * Two dialects, told apart by the path:
     *
     *  - `/v1/*` answers with a bare JSON object, which is returned whole;
     *  - everything else answers with the `{code, msg, data, request_id}`
     *    envelope, where both the HTTP status **and** `code: 200` mean success,
     *    and only `data` is returned.
     *
     * Errors of either shape, on either surface, become a typed
     * {@see SparkRayError}; see {@see self::errorFor()}.
     *
     * @param array<string,mixed>|null $body
     * @param array<string,string>     $headers
     * @param bool                     $retryable Whether repeating this exact call is safe. True for
     *                                            reads, quotes, the content purge and creates that
     *                                            carry an Idempotency-Key; never for a stream.
     * @param float|null               $timeoutSeconds Ceiling for the whole call, **retries
     *                                            included**. Without it, `maxRetries` attempts of
     *                                            `requestTimeoutSeconds` each stack up.
     * @param bool                     $pricing   A 503 here means pricing is unavailable (quote and
     *                                            create).
     * @param string|null              $capability The key permission this route needs, named in the
     *                                            error a plain 403 raises.
     */
    private function request(
        string $method,
        string $path,
        ?array $body = null,
        array $headers = [],
        bool $retryable = false,
        ?float $timeoutSeconds = null,
        bool $pricing = false,
        ?string $capability = null,
    ): mixed {
        return $this->sendApiRequest(
            $method,
            $path,
            $body,
            $headers,
            $retryable,
            $timeoutSeconds,
            $pricing,
            $capability,
        )[0];
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<string,string>     $headers
     * @param CreateOutcome|null       $outcome Told what each attempt of a paid call says about the task.
     *
     * @return array{0: mixed, 1: HttpResponse}
     */
    private function sendApiRequest(
        string $method,
        string $path,
        ?array $body = null,
        array $headers = [],
        bool $retryable = false,
        ?float $timeoutSeconds = null,
        bool $pricing = false,
        ?string $capability = null,
        ?CreateOutcome $outcome = null,
    ): array {
        $requestHeaders = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $this->apiKey,
            'User-Agent' => self::userAgent(),
        ];
        if ($body !== null) {
            $requestHeaders['Content-Type'] = 'application/json';
        }
        foreach ($headers as $name => $value) {
            $requestHeaders[$name] = $value;
        }

        $encoded = null;
        if ($body !== null) {
            // JSON_THROW_ON_ERROR is not optional: without it, a prompt containing invalid UTF-8
            // makes json_encode return false silently, so an empty body goes out and an
            // inexplicable 400 comes back. JSON_UNESCAPED_UNICODE keeps the prompt as written and
            // costs fewer bytes.
            $encoded = json_encode(
                $body,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
            if (strlen($encoded) > self::MAX_REQUEST_BYTES) {
                throw new SparkRayInvalidRequestError(sprintf(
                    'the encoded request is %d bytes; the limit is %d. Upload large media and '
                    . 'reference its sparkray:// URI instead of inlining it.',
                    strlen($encoded),
                    self::MAX_REQUEST_BYTES,
                ), status: 413, businessCode: 413);
            }
        }

        $url = $this->baseUrl . $path;
        $bare = str_starts_with($path, '/v1/');
        $lastError = null;
        $budget = $timeoutSeconds ?? $this->requestTimeoutSeconds;
        $deadline = $this->now() + $budget;

        for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
            $remaining = $deadline - $this->now();
            if ($remaining <= 0) {
                throw new SparkRayTimeoutError(sprintf(
                    'the request exceeded the local %.1fs timeout; whether it reached the '
                    . 'server is unknown',
                    $budget,
                ));
            }
            try {
                $response = $this->transport->send(
                    $method,
                    $url,
                    $requestHeaders,
                    $encoded,
                    // Every attempt is clamped to the remaining budget, or retries would multiply
                    // the caller's ceiling by the number of attempts.
                    $remaining,
                );
            } catch (SparkRayTimeoutError $error) {
                $outcome?->unanswered();
                // A timeout means the request may have arrived and the outcome is unknown, so the
                // decision rests solely on $retryable. The type must propagate unchanged -
                // waitForTerminal relies on it to tell "one polling attempt timed out" from "the
                // whole wait failed".
                if (!$retryable || $attempt === $this->maxRetries) {
                    throw $error;
                }
                $lastError = $error;
                $this->sleep(min($this->retryDelay($attempt, null), max(0.0, $deadline - $this->now())));
                continue;
            } catch (SparkRayTransportError $error) {
                $outcome?->unanswered();
                // No response, so whether the request reached the server is unknown. Only calls
                // declared retryable are resent - a create only ever under the same key.
                // Non-retryable transport errors (such as an oversized response ceiling) abort at once.
                if (!$retryable || !$error->isRetryable() || $attempt === $this->maxRetries) {
                    throw $error;
                }
                $lastError = $error;
                $this->sleep(min($this->retryDelay($attempt, null), max(0.0, $deadline - $this->now())));
                continue;
            }

            $decoded = json_decode($response->body, true);
            $isObject = is_array($decoded) && str_starts_with(ltrim($response->body), '{');
            $httpOk = $response->status >= 200 && $response->status < 300;
            if ($httpOk && $isObject && !isset($decoded['error'])) {
                // Noted before the body is used: what follows can still find it unusable.
                if ($bare) {
                    $outcome?->answered($response, $response->status);

                    return [$decoded, $response];
                }
                if (($decoded['code'] ?? null) === 200) {
                    $outcome?->answered($response, $response->status);

                    return [$this->envelopeData($response, $decoded), $response];
                }
            }
            $error = $this->errorFor($response, $isObject ? $decoded : null, $pricing, $capability);
            $outcome?->answered($response, $error->status, $error->reason);

            $canRetry = $retryable && $attempt < $this->maxRetries && $error->isRetryable();
            if (!$canRetry) {
                throw $error;
            }
            // A Retry-After beyond the client's ceiling is not slept through: the error goes back
            // to the caller, who can schedule the retry, rather than holding a PHP process asleep.
            // The same goes for a wait longer than this call has left: sleeping out the budget
            // would end in a local timeout in place of what the server actually said.
            $left = $deadline - $this->now();
            $delay = $this->retryDelay($attempt, $error->retryAfterSeconds);
            // Check the actual jittered delay before sleeping away the caller's budget.
            if ($error->retryAfterSeconds !== null && ($delay > $this->maxRetryAfterSeconds || $delay >= $left)) {
                throw $error;
            }
            $lastError = $error;
            $this->sleep(min($delay, max(0.0, $left)));
        }

        throw $lastError ?? new SparkRayError('the request failed after all retries');
    }

    /**
     * The typed error for a response that is not a success, in either dialect.
     *
     * Classification, most specific first: the envelope's numeric business
     * code (`40201`, `40901`, `42901` …); then the `/v1` string codes that name
     * one cause; then the stable English messages, for the many causes whose
     * string code is only `forbidden`, `invalid_request` or (from an older
     * server) `task_creation_failed`; then the other string codes; then the HTTP
     * status.
     *
     * @param array<string,mixed>|null $decoded The body when it is a JSON object.
     */
    private function errorFor(
        HttpResponse $response,
        ?array $decoded,
        bool $pricing = false,
        ?string $capability = null,
    ): SparkRayError {
        $status = $response->status;
        $message = '';
        $code = null;
        $type = null;
        $reason = null;
        $requestId = '';

        if ($decoded !== null && is_array($decoded['error'] ?? null)) {
            // `/v1/*`: {"error": {"message", "type", "code"}}.
            $inner = $decoded['error'];
            $message = is_string($inner['message'] ?? null) ? $inner['message'] : '';
            $type = is_string($inner['type'] ?? null) ? $inner['type'] : null;
            $code = is_string($inner['code'] ?? null) && $inner['code'] !== '' ? $inner['code'] : null;
        } elseif ($decoded !== null) {
            // `/api/v1/*`: {code, msg, data?, request_id?}.
            $code = is_int($decoded['code'] ?? null) ? $decoded['code'] : null;
            $message = is_string($decoded['msg'] ?? null) ? $decoded['msg'] : '';
            // Any non-empty string is kept verbatim, so a reason added on the server later still
            // reaches the caller; anything else (absent, empty, not a string) reads as no reason.
            $data = $decoded['data'] ?? null;
            $reason = is_array($data) && is_string($data['reason'] ?? null) && $data['reason'] !== ''
                ? $data['reason']
                : null;
            // An envelope that reports a failure under HTTP 2xx still has a status class: the
            // business code's (40201 -> 402).
            if ($status >= 200 && $status < 300 && $code !== null && $code !== 200) {
                $status = $code >= 10000 && $code < 60000 ? intdiv($code, 100) : ($code >= 100 && $code < 600 ? $code : $status);
            }
        }
        if ($decoded !== null && is_string($decoded['request_id'] ?? null)) {
            $requestId = $decoded['request_id'];
        }
        if ($requestId === '') {
            $requestId = $response->header('X-SparkRay-Request-Id') ?? $response->header('X-Request-Id') ?? '';
        }
        if ($message === '') {
            $message = $decoded === null && $status >= 200 && $status < 300
                ? sprintf('the response was not a JSON object (HTTP %d)', $status)
                : sprintf('the request failed with HTTP %d', $status);
        }

        $class = self::errorClass($status, $code, $message, $pricing);
        if ($class === SparkRayPermissionError::class && $capability !== null) {
            $message = sprintf('this key lacks the %s permission: %s', $capability, $message);
        }

        return new $class(
            $this->redact($message),
            status: $status,
            businessCode: is_int($code) ? $code : null,
            requestId: $this->redact($requestId),
            retryAfterSeconds: self::parseRetryAfter($response->header('Retry-After')),
            reason: $reason === null ? null : $this->redact($reason),
            errorType: $type === null ? null : $this->redact($type),
            errorCode: is_string($code) ? $this->redact($code) : null,
        );
    }

    /** @return class-string<SparkRayError> */
    private static function errorClass(int $status, int|string|null $code, string $message, bool $pricing): string
    {
        $byBusinessCode = [
            40201 => SparkRayInsufficientBalanceError::class,
            40202 => SparkRaySpendCapExceededError::class,
            40301 => SparkRayModelNotAllowedError::class,
            40302 => SparkRayIpNotAllowedError::class,
            40303 => SparkRayModelUnavailableError::class,
            40310 => SparkRayEmailNotVerifiedError::class,
            40901 => SparkRayPriceChangedError::class,
            42901 => SparkRayConcurrencyLimitError::class,
        ];
        if (is_int($code) && isset($byBusinessCode[$code])) {
            return $byBusinessCode[$code];
        }

        $byExactCode = [
            'insufficient_balance' => SparkRayInsufficientBalanceError::class,
            'spend_cap_exceeded' => SparkRaySpendCapExceededError::class,
            'model_not_allowed' => SparkRayModelNotAllowedError::class,
        ];
        if (is_string($code) && isset($byExactCode[$code])) {
            return $byExactCode[$code];
        }

        $lowered = strtolower($message);
        foreach ([
            [402, 'insufficient balance', SparkRayInsufficientBalanceError::class],
            [402, 'spend cap exceeded', SparkRaySpendCapExceededError::class],
            [403, 'model not allowed', SparkRayModelNotAllowedError::class],
            [403, 'ip not allowed', SparkRayIpNotAllowedError::class],
            [403, "isn't available on this account", SparkRayModelUnavailableError::class],
            [409, 'review the updated price', SparkRayPriceChangedError::class],
            [409, 'new idempotency key', SparkRayIdempotencyConflictError::class],
            [429, 'too many active tasks', SparkRayConcurrencyLimitError::class],
            [503, 'pricing is temporarily unavailable', SparkRayPricingUnavailableError::class],
        ] as [$expectedStatus, $fragment, $class]) {
            if ($status === $expectedStatus && str_contains($lowered, $fragment)) {
                return $class;
            }
        }

        $byStringCode = [
            'invalid_api_key' => SparkRayAuthenticationError::class,
            'rate_limit_exceeded' => SparkRayRateLimitError::class,
            'not_found' => SparkRayNotFoundError::class,
            'model_not_found' => SparkRayNotFoundError::class,
        ];
        if (is_string($code) && isset($byStringCode[$code])) {
            return $byStringCode[$code];
        }
        if ($status === 503 && $pricing) {
            return SparkRayPricingUnavailableError::class;
        }

        return match (true) {
            $status === 400, $status === 413 => SparkRayInvalidRequestError::class,
            $status === 401 => SparkRayAuthenticationError::class,
            $status === 402 => SparkRayBillingError::class,
            $status === 403 => SparkRayPermissionError::class,
            $status === 404 => SparkRayNotFoundError::class,
            $status === 409 => SparkRayConflictError::class,
            $status === 410 => SparkRayGoneError::class,
            $status === 429 => SparkRayRateLimitError::class,
            $status >= 500 => SparkRayServerError::class,
            default => SparkRayError::class,
        };
    }

    /**
     * The envelope's `data`, which is the only part a caller ever wants.
     *
     * @param array<string,mixed> $decoded
     */
    private function envelopeData(HttpResponse $response, array $decoded): mixed
    {
        if (!array_key_exists('data', $decoded)) {
            throw new SparkRayError(
                'a successful envelope omitted data',
                status: $response->status,
                businessCode: 200,
                requestId: is_string($decoded['request_id'] ?? null) ? $this->redact($decoded['request_id']) : '',
            );
        }

        return $decoded['data'];
    }

    /**
     * `Retry-After` in seconds, accepting both forms RFC 9110 allows.
     *
     * A CDN or proxy in front of the API may rewrite it as an HTTP-date, so
     * both are parsed. It is not guaranteed on a 429: without it, the client
     * backs off on its own.
     */
    private static function parseRetryAfter(?string $value): ?float
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^\d+(?:\.\d+)?$/', $trimmed) === 1) {
            $whole = ltrim(explode('.', $trimmed, 2)[0], '0');
            if (strlen($whole) > 9) {
                return self::MAX_PARSED_RETRY_AFTER_SECONDS;
            }

            return min(self::MAX_PARSED_RETRY_AFTER_SECONDS, max(0.0, (float) $trimmed));
        }
        $timestamp = strtotime($trimmed);

        return $timestamp === false
            ? null
            : min(self::MAX_PARSED_RETRY_AFTER_SECONDS, max(0.0, (float) ($timestamp - time())));
    }

    /**
     * Parse `X-SparkRay-Poll-After-Ms` into safely clamped seconds, or null.
     */
    private static function parsePollAfterMs(?string $value): ?float
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || preg_match('/^\d+(?:\.\d+)?$/', $trimmed) !== 1) {
            return null;
        }
        $whole = ltrim(explode('.', $trimmed, 2)[0], '0');
        if (strlen($whole) > 9) {
            return self::POLL_HINT_MAX_SECONDS;
        }
        $ms = (float) $trimmed;
        if (!is_finite($ms) || $ms <= 0.0) {
            return null;
        }
        if ($ms >= self::POLL_HINT_MAX_SECONDS * 1000.0) {
            return self::POLL_HINT_MAX_SECONDS;
        }

        return max(self::POLL_HINT_MIN_SECONDS, $ms / 1000.0);
    }

    /**
     * Exponential backoff with jitter (base 0.5 s, cap 8 s by default), or the
     * server's `Retry-After` with positive jitter (+0..20%) when it sent one.
     * The caller checks the resulting delay against the request budget.
     */
    private function retryDelay(int $attempt, ?float $retryAfterSeconds): float
    {
        if ($retryAfterSeconds !== null) {
            return $this->retryAfterWithJitter($retryAfterSeconds);
        }

        $base = min($this->retryBaseDelaySeconds * (2 ** $attempt), $this->maxRetryDelaySeconds);

        return $this->jitter($base);
    }

    /** Positive jitter (+0..20%) on `Retry-After` so a fleet does not stampede together. */
    private function retryAfterWithJitter(float $retryAfterSeconds): float
    {
        if ($retryAfterSeconds <= 0.0) {
            return 0.0;
        }

        $clamped = min($retryAfterSeconds, self::MAX_PARSED_RETRY_AFTER_SECONDS);

        return $clamped * (1.0 + $this->randomFraction() * 0.2);
    }

    /** ±25% so a fleet of workers does not retry in lockstep. */
    private function jitter(float $seconds): float
    {
        return $seconds * (0.75 + $this->randomFraction() * 0.5);
    }

    /** ±10% small jitter applied to server poll-after hints. */
    private function hintJitter(float $seconds): float
    {
        return $seconds * (0.9 + $this->randomFraction() * 0.2);
    }

    private function randomFraction(): float
    {
        if ($this->randomizer !== null) {
            return max(0.0, min(1.0, (float) ($this->randomizer)()));
        }

        return mt_rand() / mt_getrandmax();
    }

    private function now(): float
    {
        return microtime(true);
    }

    private function sleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        if ($this->sleeper !== null) {
            ($this->sleeper)($seconds);

            return;
        }
        usleep((int) round($seconds * 1_000_000));
    }

    /**
     * An empty PHP array encodes as `[]`, and the contract wants an object.
     *
     * `json_encode([])` is `[]`, not `{}`, so a task with no input would be
     * rejected as a type error on `input`. Non-empty associative arrays encode
     * as objects already, so only the empty case needs help. The same trap
     * applies to empty arrays nested inside `input`; that part is the caller's.
     *
     * @param array<string,mixed> $value
     */
    private static function jsonObject(array $value): array|\stdClass
    {
        return $value === [] ? new \stdClass() : $value;
    }

    /**
     * Build a query suffix from the parameters that actually have a value.
     *
     * Two rules, both from the contract, which rejects unknown, duplicate **and
     * empty** query parameters:
     *
     *  - null means "not set" and is simply left out;
     *  - an empty or blank string is refused here rather than sent. It is a 400
     *    at the server, and dropping it silently would be worse than either:
     *    a caller who computed a filter and got nothing back would receive the
     *    unfiltered list and have no way to tell.
     *
     * A list value goes out as a repeated parameter (`model=a&model=b`), not in
     * PHP's `model[0]=` form, which the API does not read.
     *
     * @param array<string,string|int|list<string>|null> $values
     */
    private static function queryString(array $values): string
    {
        $parts = [];
        foreach ($values as $name => $value) {
            if ($value === null) {
                continue;
            }
            foreach (is_array($value) ? $value : [$value] as $item) {
                $text = is_int($item) ? (string) $item : trim((string) $item);
                if ($text === '') {
                    throw new \InvalidArgumentException(sprintf(
                        '%s was given an empty value; pass null to leave it unset',
                        $name,
                    ));
                }
                $parts[] = rawurlencode((string) $name) . '=' . rawurlencode($text);
            }
        }

        return $parts === [] ? '' : '?' . implode('&', $parts);
    }

    /** A task-listing bound: `YYYY-MM-DD` or an RFC 3339 timestamp, both read as UTC. */
    private static function requireDateOrTime(?string $value, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        $rfc3339 = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/i';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1 && preg_match($rfc3339, $trimmed) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                '%s must be YYYY-MM-DD or an RFC 3339 timestamp, not "%s"',
                $label,
                $value,
            ));
        }

        return $trimmed;
    }

    /**
     * A `YYYY-MM-DD` UTC date, as `format: date` in the contract spells it.
     *
     * Deliberately a string and not a `DateTimeInterface`: these bounds name a
     * calendar day in UTC, and widening them to a moment type would attach a
     * time zone the interval does not have.
     */
    private static function requireDate(?string $value, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                '%s must be a UTC date as YYYY-MM-DD, not "%s"',
                $label,
                $value,
            ));
        }

        return $trimmed;
    }

    private function requireIdentifier(string $value, string $label): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new \InvalidArgumentException($label . ' is required');
        }
        if (strpbrk($trimmed, "\r\n") !== false) {
            throw new \InvalidArgumentException($label . ' must not contain line breaks');
        }

        return $trimmed;
    }

    /**
     * @param mixed $data
     *
     * @return array<string,mixed>
     */
    private function requireArray(mixed $data): array
    {
        if (!is_array($data)) {
            throw new SparkRayError('the response data was not an object', status: 200, businessCode: 200);
        }

        return $data;
    }
}

/* -- Asset library --------------------------------------------------------- */

/**
 * Argument checks and pagination for {@see SparkRayAssets}.
 *
 * Every check runs before a request is sent: an empty id would otherwise
 * address the collection (`/assets/` lists instead of reading one asset), and
 * a line break has no business in a URL or a header.
 *
 * @internal
 */
trait AssetArguments
{
    /** @var \Closure(string, string, array<string,mixed>|null=, array<string,string>=): array<string,mixed> */
    private readonly \Closure $send;

    private static function identifier(string $value, string $label): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new \InvalidArgumentException($label . ' is required');
        }
        if (strpbrk($trimmed, "\r\n") !== false) {
            throw new \InvalidArgumentException($label . ' must not contain line breaks');
        }

        return $trimmed;
    }

    /**
     * Accept either the bare id (`ast_...`) or the reference used in model
     * inputs (`sparkray://a/ast_...`), so a value copied from either place works.
     */
    private static function bareAssetId(string $value, string $label = 'assetId'): string
    {
        $trimmed = self::identifier($value, $label);
        if (str_starts_with($trimmed, SparkRayAssets::URI_PREFIX)) {
            return self::identifier(substr($trimmed, strlen(SparkRayAssets::URI_PREFIX)), $label);
        }

        return $trimmed;
    }

    /**
     * A filter that is either left off (null) or a non-blank string, sent unchanged.
     *
     * A blank string is not "unset": the caller computed a filter and it came
     * out empty. Dropping it silently would hand back the unfiltered list;
     * sending it earns a 400 that does not name the parameter.
     */
    private static function optionalText(?string $value, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        if (trim($value) === '') {
            throw new \InvalidArgumentException(sprintf(
                '%s was given an empty value; pass null to leave that filter off',
                $label,
            ));
        }

        return $value;
    }

    /**
     * A repeatable filter: null, one non-blank string, or a list of them. An
     * empty list filters nothing, so it is the same as leaving the filter off.
     *
     * @param string|list<string>|null $value
     *
     * @return list<string>|null
     */
    private static function optionalMany(string|array|null $value, string $label): ?array
    {
        if ($value === null) {
            return null;
        }
        $values = [];
        foreach (is_array($value) ? $value : [$value] as $item) {
            if (!is_string($item)) {
                throw new \InvalidArgumentException($label . ' must be a string or a list of strings');
            }
            $values[] = (string) self::optionalText($item, $label);
        }

        return $values === [] ? null : $values;
    }

    /**
     * A list value is sent as a repeated parameter (`model=a&model=b`), not in
     * PHP's `model[0]=` form, which the API does not read.
     *
     * @param array<string,string|list<string>|null> $values
     */
    private static function withQuery(string $path, array $values): string
    {
        $parts = [];
        foreach ($values as $name => $value) {
            if ($value === null) {
                continue;
            }
            foreach (is_array($value) ? $value : [$value] as $item) {
                $parts[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $item);
            }
        }

        return $parts === [] ? $path : $path . '?' . implode('&', $parts);
    }

    /**
     * Follow `nextCursor` until the last page, where it is absent, repeating
     * every other parameter unchanged.
     *
     * A cursor that comes back twice would loop forever and burn the rate
     * limit for nothing, so it is refused.
     *
     * @param array<string,string|null> $query
     *
     * @return \Generator<int, array<string,mixed>>
     */
    private function pages(string $path, array $query, string $what): \Generator
    {
        $seen = [];
        while (true) {
            $page = ($this->send)('GET', self::withQuery($path, $query));
            foreach ($page['items'] ?? [] as $item) {
                if (is_array($item)) {
                    yield $item;
                }
            }

            $next = $page['nextCursor'] ?? null;
            if (!is_string($next) || $next === '') {
                return;
            }
            if (isset($seen[$next])) {
                throw new SparkRayError(sprintf('the %s returned a cursor it had already returned', $what), status: 200);
            }
            $seen[$next] = true;
            $query['cursor'] = $next;
        }
    }
}

/**
 * The asset library the key reaches.
 *
 * That is the personal library for a personal key, and the team's shared
 * library for a team key. Files are kept until they are deleted, each with a
 * stable `sparkray://a/<id>` reference that works in any media field of model
 * inputs sent with keys of the same workspace. Reading needs the key's
 * `read_assets` permission and changing needs `manage_assets`.
 *
 * Reach it as `$client->assets`; it is not meant to be constructed directly.
 * Responses never contain a public or permanent link: `previewUrl` is a
 * private preview signed for at most 20 minutes, so store `uri`, never
 * `previewUrl`.
 *
 * Asset ids are accepted as `ast_...` or as the `sparkray://a/ast_...`
 * reference. Invalid arguments throw \InvalidArgumentException before any
 * request is sent; a refusal from the server throws {@see SparkRayError} with
 * its `$reason` (see {@see AssetErrorReason}).
 */
final class SparkRayAssets
{
    use AssetArguments;

    /** Prefix of a saved asset's stable reference, as in `sparkray://a/ast_...`. */
    public const URI_PREFIX = 'sparkray://a/';

    /**
     * Only used to cut the default name of an uploaded file; a name passed
     * explicitly is the server's to judge.
     */
    public const NAME_MAX_CHARS = 80;

    /** @internal */
    public function __construct(private readonly SparkRayClient $client, \Closure $send)
    {
        $this->send = $send;
    }

    /**
     * Save a file to the library and return the saved asset.
     *
     * `POST /api/v1/assets`. Exactly one source per call:
     *
     *  - `source: 'task_output'` with `taskId` (a task created by this key) and,
     *    when the task has more than one output, the output `key`.
     *  - `source: 'upload'` with `fileId`, a committed upload (`fil_...` or
     *    `sparkray://f/fil_...`).
     *
     * `name` is optional. An `Idempotency-Key` goes out on every save: one is
     * generated when `$idempotencyKey` is null, and every automatic retry of
     * this call reuses it, so a retry cannot save twice. Pass your own to replay
     * the same save safely after an uncertain response, for example across a
     * process restart.
     *
     * @return array<string,mixed>
     */
    public function create(
        AssetSource|string $source,
        ?string $taskId = null,
        ?string $key = null,
        ?string $fileId = null,
        ?string $name = null,
        ?string $idempotencyKey = null,
    ): array {
        $resolved = $source instanceof AssetSource ? $source : AssetSource::tryFrom($source);
        if ($resolved === null) {
            throw new \InvalidArgumentException(sprintf(
                'source must be one of %s, not "%s"',
                implode(', ', array_map(static fn (AssetSource $case): string => $case->value, AssetSource::cases())),
                $source,
            ));
        }

        // A save has exactly one source, so a field that belongs to another one is a caller
        // mistake rather than something to drop quietly.
        $given = ['taskId' => $taskId, 'key' => $key, 'fileId' => $fileId];
        $allowed = match ($resolved) {
            AssetSource::TaskOutput => ['taskId', 'key'],
            AssetSource::Upload => ['fileId'],
        };
        $foreign = array_keys(array_filter(
            $given,
            static fn (mixed $value, string $field): bool => $value !== null && !in_array($field, $allowed, true),
            ARRAY_FILTER_USE_BOTH,
        ));
        if ($foreign !== []) {
            throw new \InvalidArgumentException(sprintf(
                '%s does not apply to source "%s"; send exactly one source per save',
                implode(', ', $foreign),
                $resolved->value,
            ));
        }

        $body = ['source' => $resolved->value];
        if ($resolved === AssetSource::TaskOutput) {
            $body['taskId'] = self::identifier($taskId ?? '', 'taskId');
            if ($key !== null) {
                // Not trimmed: an output key is the server's to judge, whitespace included.
                if (trim($key) === '') {
                    throw new \InvalidArgumentException('key must not be blank');
                }
                $body['key'] = $key;
            }
        } else {
            $body['fileId'] = self::identifier($fileId ?? '', 'fileId');
        }
        if ($name !== null) {
            $body['name'] = $name;
        }

        if ($idempotencyKey === null) {
            $headerKey = SparkRayClient::idempotencyKey();
        } else {
            $headerKey = self::identifier($idempotencyKey, 'idempotencyKey');
            if (strlen($headerKey) > SparkRayClient::MAX_IDEMPOTENCY_KEY_LENGTH) {
                throw new \InvalidArgumentException(sprintf(
                    'idempotencyKey must be at most %d characters',
                    SparkRayClient::MAX_IDEMPOTENCY_KEY_LENGTH,
                ));
            }
        }

        return ($this->send)('POST', '/assets', $body, ['Idempotency-Key' => $headerKey]);
    }

    /**
     * The saved assets that match, in one response: `items`, `usage`, `limits`
     * and `nextCursor` (always null today).
     *
     * `GET /api/v1/assets`. Each item carries a stable `uri` and a short-lived
     * signed `url`; persist the `uri`, never the `url`.
     *
     * @param string|null               $kind     `image`, `video` or `audio`.
     * @param AssetSource|string|null   $source   `task_output` or `upload`.
     * @param string|null               $q        Case-insensitive substring of the name, model or tags.
     * @param bool|null                 $favorite True lists only favorites, false only the assets
     *                                            that are not favorites; null leaves the filter off.
     * @param string|list<string>|null  $model    One model ID or several (sent as repeated parameters).
     * @param string|list<string>|null  $tag      One tag or several; every tag must match.
     * @param AssetSort|string|null     $sort     `recent` (the default, newest first), `oldest`,
     *                                            `name` or `size`.
     *
     * @return array<string,mixed>
     */
    public function list(
        ?string $kind = null,
        AssetSource|string|null $source = null,
        ?string $q = null,
        ?bool $favorite = null,
        string|array|null $model = null,
        string|array|null $tag = null,
        AssetSort|string|null $sort = null,
    ): array {
        $query = $this->listQuery($kind, $source, $q, $favorite, $model, $tag, $sort);

        return ($this->send)('GET', self::withQuery('/assets', $query));
    }

    /**
     * Every matching asset, one at a time.
     *
     * The listing answers in one response today; this still follows a
     * `nextCursor` should the server ever send one, repeating every filter
     * unchanged. The arguments are checked when this is called, not when
     * iteration starts.
     *
     * @param string|list<string>|null $model
     * @param string|list<string>|null $tag
     *
     * @return \Generator<int, array<string,mixed>>
     */
    public function iterAll(
        ?string $kind = null,
        AssetSource|string|null $source = null,
        ?string $q = null,
        ?bool $favorite = null,
        string|array|null $model = null,
        string|array|null $tag = null,
        AssetSort|string|null $sort = null,
    ): \Generator {
        $query = $this->listQuery($kind, $source, $q, $favorite, $model, $tag, $sort);

        return $this->pages('/assets', $query, 'asset listing');
    }

    /**
     * One asset with a fresh short-lived signed `url`.
     *
     * `GET /api/v1/assets/{assetId}`. An unknown asset and one in a library this
     * key does not reach are answered with the same 404.
     *
     * @return array<string,mixed>
     */
    public function get(string $assetId): array
    {
        return ($this->send)('GET', self::assetPath($assetId));
    }

    /**
     * Rename an asset, mark or unmark it as a favorite, replace its tags, or
     * any combination; returns the updated asset.
     *
     * `PATCH /api/v1/assets/{assetId}`. Only the fields you pass change, and
     * the `uri` stays the same. Repeating the request is safe, so no
     * Idempotency-Key is sent.
     *
     * @param list<string>|null $tags Replaces every tag; an empty list clears them.
     *
     * @return array<string,mixed>
     */
    public function update(string $assetId, ?string $name = null, ?bool $favorite = null, ?array $tags = null): array
    {
        $body = [];
        if ($name !== null) {
            $body['name'] = $name;
        }
        if ($favorite !== null) {
            $body['favorite'] = $favorite;
        }
        if ($tags !== null) {
            foreach ($tags as $tag) {
                if (!is_string($tag)) {
                    throw new \InvalidArgumentException('tags must be a list of strings');
                }
            }
            $body['tags'] = array_values($tags);
        }
        if ($body === []) {
            throw new \InvalidArgumentException('update needs a name, a favorite flag, tags, or a combination');
        }

        return ($this->send)('PATCH', self::assetPath($assetId), $body);
    }

    /**
     * Delete an asset; returns `['id' => ..., 'deleted' => true]`.
     *
     * `DELETE /api/v1/assets/{assetId}`. Its `uri` stops working in new
     * requests. Repeating the call is safe, so no Idempotency-Key is sent.
     *
     * @return array<string,mixed>
     */
    public function delete(string $assetId): array
    {
        return ($this->send)('DELETE', self::assetPath($assetId));
    }

    /**
     * Upload a local file and save it to the library in one call; returns the
     * saved asset.
     *
     * The upload goes through {@see SparkRayClient::uploadFile()}, so its type
     * inference and size limits apply. `$name` defaults to the file's base
     * name, cut to 80 characters. Every call uploads again, so there is no
     * idempotency key to pass: the save step uses a fresh one for its own
     * retries. Nothing is saved when the upload fails.
     *
     * @return array<string,mixed>
     */
    public function uploadFile(string $path, ?string $name = null, UploadContentType|string|null $contentType = null): array
    {
        $uploaded = $this->client->uploadFile($path, $contentType);
        $fileId = $uploaded['fileId'] ?? $uploaded['uri'] ?? null;
        if (!is_string($fileId) || $fileId === '') {
            throw new SparkRayError('the committed upload carried no fileId', status: 200, businessCode: 200);
        }
        if ($name === null) {
            $name = self::defaultName($path);
        }

        return $this->create(source: AssetSource::Upload, fileId: $fileId, name: $name);
    }

    /**
     * The file's base name, cut to {@see self::NAME_MAX_CHARS} characters, or
     * null to let the server choose. Cut by character, not by byte, without
     * relying on ext-mbstring, so a multi-byte name is never split mid-character.
     */
    private static function defaultName(string $path): ?string
    {
        $base = trim(basename($path));
        if ($base === '') {
            return null;
        }
        if (preg_match('/^.{1,' . self::NAME_MAX_CHARS . '}/us', $base, $match) === 1) {
            return $match[0];
        }

        // Not valid UTF-8: fall back to bytes and let the server judge the result.
        return substr($base, 0, self::NAME_MAX_CHARS);
    }

    private static function assetPath(string $assetId): string
    {
        return '/assets/' . rawurlencode(self::bareAssetId($assetId));
    }

    /**
     * @param string|list<string>|null $model
     * @param string|list<string>|null $tag
     *
     * @return array<string,string|list<string>|null>
     */
    private function listQuery(
        ?string $kind,
        AssetSource|string|null $source,
        ?string $q,
        ?bool $favorite,
        string|array|null $model,
        string|array|null $tag,
        AssetSort|string|null $sort,
    ): array {
        $sortValue = null;
        if ($sort !== null) {
            $resolved = $sort instanceof AssetSort ? $sort : AssetSort::tryFrom($sort);
            if ($resolved === null) {
                throw new \InvalidArgumentException(sprintf(
                    'sort must be one of %s, not "%s"',
                    implode(', ', array_map(static fn (AssetSort $case): string => $case->value, AssetSort::cases())),
                    $sort,
                ));
            }
            $sortValue = $resolved->value;
        }

        return [
            'kind' => self::optionalText($kind, 'kind'),
            'source' => $source === null ? null : self::sourceValue($source),
            'q' => self::optionalText($q, 'q'),
            // False is a filter of its own ("not favorites"), so it is sent rather than dropped;
            // only null leaves the filter off.
            'favorite' => $favorite === null ? null : ($favorite ? 'true' : 'false'),
            'model' => self::optionalMany($model, 'model'),
            'tag' => self::optionalMany($tag, 'tag'),
            'sort' => $sortValue,
        ];
    }

    private static function sourceValue(mixed $item): string
    {
        if ($item instanceof AssetSource) {
            return $item->value;
        }
        $resolved = is_string($item) ? AssetSource::tryFrom(trim($item)) : null;
        if ($resolved === null) {
            throw new \InvalidArgumentException(sprintf(
                'source must be one of %s',
                implode(', ', array_map(static fn (AssetSource $case): string => $case->value, AssetSource::cases())),
            ));
        }

        return $resolved->value;
    }
}

/* -- Webhook verification -------------------------------------------------- */

/**
 * A delivery that passed every check: a signature matched and the timestamp is
 * fresh.
 *
 * Treat it as a hint, not as the record. Answer 2xx quickly, deduplicate on
 * `$deliveryId`, and re-read the task with {@see SparkRayClient::getTask()}
 * before acting on money or files: the task record is authoritative, and a
 * repeated delivery never re-runs or re-bills a task.
 */
final class VerifiedWebhook
{
    /**
     * @param array<string,mixed> $payload    The decoded body, exactly as delivered.
     * @param string              $event      `task.succeeded`, `task.failed` or `webhook.test`. Any
     *                                        other value is passed through unchanged; ignore what
     *                                        you do not handle.
     * @param string|null         $taskId     The task the delivery is about; null for `webhook.test`.
     * @param int                 $timestamp  Unix seconds from `X-SparkRay-Timestamp`.
     * @param string|null         $deliveryId `X-SparkRay-Delivery` when it was passed in. Deduplicate on it.
     */
    public function __construct(
        public readonly array $payload,
        public readonly string $event,
        public readonly ?string $taskId,
        public readonly int $timestamp,
        public readonly ?string $deliveryId = null,
    ) {
    }

    /** True for the `webhook.test` delivery, whose body is `{"event":"webhook.test","test":true,"version":1}`. */
    public function isTest(): bool
    {
        return $this->event === SparkRayWebhook::EVENT_TEST;
    }

    /**
     * The task state the delivery reports, or null for a test delivery or a
     * state this package does not know.
     *
     * `task.failed` covers `failed`, `expired` and `canceled`; this tells them
     * apart.
     */
    public function state(): ?TaskState
    {
        $state = $this->payload['state'] ?? null;

        return is_string($state) ? TaskState::tryFrom($state) : null;
    }
}

/**
 * Verify a signed webhook delivery.
 *
 * The scheme: `X-SparkRay-Signature: v1=<hex>`, where `<hex>` is the
 * lower-case hex HMAC-SHA256, keyed with the webhook secret, of the
 * `X-SparkRay-Timestamp` value, a dot, and the raw request body. While a
 * secret is being rotated, `X-SparkRay-Previous-Signature` carries the same
 * signature made with the other secret; a delivery is accepted when either
 * header matches. The secret is the account webhook signing key for a task's
 * `webhookUrl`, or the endpoint's own secret for a registered endpoint.
 *
 * Three ways PHP code gets this wrong, all of which are silent until someone
 * looks for them:
 *
 *  1. **Re-serializing the body.** The signature covers the bytes that
 *     arrived. `json_encode(json_decode($body))` changes spacing and escaping,
 *     and the signature stops matching — or, if a framework already parsed the
 *     body, the raw bytes are gone entirely. Read `php://input`, keep the
 *     string, and hand that exact string here.
 *  2. **Comparing with `==` or `===`.** String comparison short-circuits on the
 *     first differing byte, which leaks the signature one byte at a time to
 *     anyone who can time the endpoint. {@see hash_equals} is the only correct
 *     tool here.
 *  3. **Skipping the timestamp.** A valid signature stays valid forever.
 *     Without a freshness window, a delivery captured once can be replayed for
 *     good.
 *
 * Deliveries may be repeated, so the handler must be idempotent: deduplicate
 * on the `X-SparkRay-Delivery` ID.
 */
final class SparkRayWebhook
{
    public const SIGNATURE_HEADER = 'X-SparkRay-Signature';
    public const PREVIOUS_SIGNATURE_HEADER = 'X-SparkRay-Previous-Signature';
    public const TIMESTAMP_HEADER = 'X-SparkRay-Timestamp';
    public const DELIVERY_HEADER = 'X-SparkRay-Delivery';
    public const EVENT_HEADER = 'X-SparkRay-Event';

    public const EVENT_TASK_SUCCEEDED = 'task.succeeded';
    /** Covers the `failed`, `expired` and `canceled` states; read {@see VerifiedWebhook::state()}. */
    public const EVENT_TASK_FAILED = 'task.failed';
    public const EVENT_TEST = 'webhook.test';

    /** A delivery whose timestamp is further than this from now, either way, is refused. */
    public const DEFAULT_TOLERANCE_SECONDS = 300;
    public const DEFAULT_MAX_BODY_BYTES = 1048576;

    /**
     * The `X-SparkRay-Signature` value for a body: `v1=` and the lower-case
     * hex HMAC-SHA256 of `"<timestamp>.<raw body>"`. Exposed so tests can forge
     * a valid delivery.
     *
     * @param string $timestamp The header value verbatim. It is signed as text,
     *                          so re-formatting it as a number breaks the match.
     */
    public static function computeSignature(string $timestamp, string $rawBody, string $secret): string
    {
        return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    }

    /**
     * Verify a delivery whose parts have already been pulled out of the request.
     *
     * Checks, in order: body size, secret, timestamp format, signature header
     * format, signature (either header), timestamp freshness, then the body
     * as a JSON object with an `event` (and a `taskId` for `task.*` events).
     *
     * @param string      $rawBody           The body exactly as received. Never a re-encoded copy.
     * @param string      $timestamp         `X-SparkRay-Timestamp`.
     * @param string      $signature         `X-SparkRay-Signature`.
     * @param string|null $previousSignature `X-SparkRay-Previous-Signature`, sent only during a secret rotation.
     * @param string|null $deliveryId        `X-SparkRay-Delivery`, passed through for deduplication.
     * @param string|null $event             `X-SparkRay-Event`, used only when the body names no event.
     *
     * @throws SparkRayWebhookError on any failure. Respond 400 and do not process.
     */
    public static function verify(
        string $rawBody,
        string $timestamp,
        string $signature,
        string $secret,
        ?string $previousSignature = null,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $now = null,
        int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES,
        ?string $deliveryId = null,
        ?string $event = null,
    ): VerifiedWebhook {
        if ($toleranceSeconds < 0) {
            throw new \InvalidArgumentException('toleranceSeconds must not be negative');
        }
        if (strlen($rawBody) > $maxBodyBytes) {
            // Measure the length before computing the HMAC, or an oversized body becomes free CPU
            // for whoever sent it.
            throw new SparkRayWebhookError(
                'body_too_large',
                sprintf('the webhook body exceeds %d bytes', $maxBodyBytes),
            );
        }
        if (trim($secret) === '') {
            throw new SparkRayWebhookError('invalid_secret', 'a webhook secret is required');
        }

        $timestamp = trim($timestamp);
        if (preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            throw new SparkRayWebhookError('invalid_timestamp', 'the webhook timestamp must be Unix seconds');
        }

        $candidates = self::parseSignatures($signature);
        if ($previousSignature !== null) {
            $candidates = array_merge($candidates, self::parseSignatures($previousSignature));
        }
        if ($candidates === []) {
            throw new SparkRayWebhookError(
                'malformed_signature',
                'the webhook signature header does not carry a v1=<64 hex digits> signature',
            );
        }

        $expected = self::computeSignature($timestamp, $rawBody, $secret);
        $matched = false;
        foreach ($candidates as $candidate) {
            // Every candidate is compared, without stopping at the first match, so the time taken
            // does not depend on which header matched.
            if (hash_equals($expected, $candidate)) {
                $matched = true;
            }
        }
        if (!$matched) {
            throw new SparkRayWebhookError('invalid_signature', 'the webhook signature does not match');
        }

        // The timestamp is checked after the signature: verifying first means never interpreting
        // a timestamp of unknown origin.
        $seconds = (int) $timestamp;
        $reference = $now ?? time();
        if (abs($reference - $seconds) > $toleranceSeconds) {
            throw new SparkRayWebhookError('stale_timestamp', sprintf(
                'the webhook timestamp is outside the %d second tolerance window',
                $toleranceSeconds,
            ));
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || array_is_list($payload)) {
            throw new SparkRayWebhookError('invalid_json', 'the webhook body is not a JSON object');
        }

        $bodyEvent = $payload['event'] ?? null;
        $resolvedEvent = is_string($bodyEvent) && $bodyEvent !== ''
            ? $bodyEvent
            : ($event !== null && trim($event) !== '' ? trim($event) : null);
        if ($resolvedEvent === null) {
            throw new SparkRayWebhookError('invalid_payload', 'the webhook body names no event');
        }
        $taskId = is_string($payload['taskId'] ?? null) && $payload['taskId'] !== '' ? $payload['taskId'] : null;
        if ($taskId === null && str_starts_with($resolvedEvent, 'task.')) {
            throw new SparkRayWebhookError(
                'invalid_payload',
                sprintf('a %s body must carry a taskId', $resolvedEvent),
            );
        }
        $delivery = $deliveryId !== null && trim($deliveryId) !== '' ? trim($deliveryId) : null;

        return new VerifiedWebhook($payload, $resolvedEvent, $taskId, $seconds, $delivery);
    }

    /**
     * Verify the delivery currently being served, reading the raw body and the
     * `X-SparkRay-*` headers from the request itself.
     *
     * The body is read from `php://input`, which is the only place the exact
     * delivered bytes exist. It is empty when something upstream already
     * consumed the stream — a framework's body parser, or a
     * `multipart/form-data` request — so pass `$rawBody` yourself when running
     * inside a framework that buffers it.
     *
     * Usage in a plain endpoint:
     *
     *   $secret = getenv('SPARKRAY_WEBHOOK_SECRET') ?: '';
     *   try {
     *       $delivery = SparkRayWebhook::verifyRequest($secret);
     *   } catch (SparkRayWebhookError $error) {
     *       http_response_code(400);
     *       exit;
     *   }
     *   // Acknowledge first, then do the slow work.
     *   http_response_code(200);
     *
     * @param array<string,mixed>|null $server Defaults to `$_SERVER`.
     */
    public static function verifyRequest(
        string $secret,
        ?array $server = null,
        ?string $rawBody = null,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES,
        ?int $now = null,
    ): VerifiedWebhook {
        $server ??= $_SERVER;
        $body = $rawBody ?? (string) file_get_contents('php://input');

        $signature = self::serverHeader($server, self::SIGNATURE_HEADER);
        $timestamp = self::serverHeader($server, self::TIMESTAMP_HEADER);
        foreach ([self::SIGNATURE_HEADER => $signature, self::TIMESTAMP_HEADER => $timestamp] as $name => $value) {
            if ($value === null) {
                throw new SparkRayWebhookError('missing_header', sprintf('%s is missing', $name));
            }
        }

        return self::verify(
            rawBody: $body,
            timestamp: (string) $timestamp,
            signature: (string) $signature,
            secret: $secret,
            previousSignature: self::serverHeader($server, self::PREVIOUS_SIGNATURE_HEADER),
            toleranceSeconds: $toleranceSeconds,
            now: $now,
            maxBodyBytes: $maxBodyBytes,
            deliveryId: self::serverHeader($server, self::DELIVERY_HEADER),
            event: self::serverHeader($server, self::EVENT_HEADER),
        );
    }

    /**
     * The `v1=` signatures in one header value, hex lower-cased. Entries that
     * are not `v1=` followed by 64 hex digits are skipped.
     *
     * @return list<string>
     */
    private static function parseSignatures(string $header): array
    {
        $found = [];
        foreach (preg_split('/[\s,]+/', trim($header)) ?: [] as $part) {
            if (preg_match('/^v1=([0-9a-fA-F]{64})$/', $part, $match) === 1) {
                $found[] = 'v1=' . strtolower($match[1]);
            }
        }

        return $found;
    }

    /**
     * `X-SparkRay-Signature` arrives in `$_SERVER` as `HTTP_X_SPARKRAY_SIGNATURE`.
     *
     * @param array<string,mixed> $server
     */
    private static function serverHeader(array $server, string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $server[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
