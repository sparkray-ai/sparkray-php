<?php

/**
 * Contract drift check: the contract facts hard-coded in this package must match the contract.
 *
 * Why it has to exist: the enums in an SDK are constants copied from the contract. When the
 * contract changes and these do not, nothing raises an error - requests still go out, responses
 * still parse, it is only that some new option gets rejected locally as an illegal value. This kind
 * of failure emits no signal.
 *
 * Default mode is offline: it compares the package against the pinned copy in
 * contracts/openapi.yaml, needs no network, and is what CI and `composer test` rely on.
 *
 * `--live` additionally downloads the published contract and fails when the pinned copy differs
 * from it. It is opt-in because the published URL does not serve the contract yet; until it does,
 * `--live` reports the download failure and exits non-zero.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/SparkRayClient.php';

const LIVE_URL = 'https://sparkray.ai/docs/openapi.yaml';
const LOCAL = __DIR__ . '/../contracts/openapi.yaml';

/**
 * Retrieves the published contract.
 *
 * A User-Agent is sent because edge protection on the docs host may refuse requests without one,
 * which would make this check fail for a reason that has nothing to do with the contract.
 */
function fetchLive(): string
{
    $context = stream_context_create([
        'http' => ['header' => "User-Agent: sparkray-contract-check\r\n", 'timeout' => 30],
    ]);
    $body = @file_get_contents(LIVE_URL, false, $context);
    if ($body === false) {
        fwrite(STDERR, "[contract] the published contract is unreachable at " . LIVE_URL . "\n");
        exit(1);
    }
    return $body;
}

/** Returns the enum values of $field in the section following $anchor. */
function enumAfter(string $contract, string $anchor, string $field, int $windowChars = 4000): array
{
    $start = strpos($contract, $anchor);
    if ($start === false) {
        fwrite(STDERR, "[contract] the contract has no {$anchor} section\n");
        exit(1);
    }
    $window = substr($contract, $start, $windowChars);
    $at = strpos($window, $field);
    if ($at === false) {
        fwrite(STDERR, "[contract] {$anchor} has no {$field}\n");
        exit(1);
    }
    if (!preg_match('/enum:\s*\[([^\]]+)\]/', substr($window, $at, 600), $m)) {
        fwrite(STDERR, "[contract] {$anchor}{$field} has no enum\n");
        exit(1);
    }
    $values = array_map(
        static fn (string $v): string => trim(trim($v), "'\""),
        explode(',', $m[1]),
    );
    sort($values);
    return $values;
}

/**
 * The sorted values of a backed enum.
 *
 * @param class-string<\BackedEnum> $enum
 *
 * @return list<string>
 */
function enumValues(string $enum): array
{
    $values = array_map(static fn (\BackedEnum $case): string => (string) $case->value, $enum::cases());
    sort($values);
    return $values;
}

$live = in_array('--live', array_slice($argv, 1), true);
if (!is_file(LOCAL)) {
    fwrite(STDERR, "[contract] contracts/openapi.yaml is missing\n");
    exit(1);
}
$contract = (string) file_get_contents(LOCAL);
if ($live) {
    $published = fetchLive();
    if ($published !== $contract) {
        fwrite(STDERR,
            "[contract] contracts/openapi.yaml differs from the published contract.\n" .
            "[contract] refresh it:  curl -sH 'User-Agent: sparkray-contract-check' " . LIVE_URL . " -o contracts/openapi.yaml\n" .
            "[contract] then re-check every constant this package hard-codes against that diff.\n");
        exit(1);
    }
}

// Each set below is a complete list both here and in the contract, which is what makes a
// value-by-value comparison meaningful; an enum's cases() guarantees a newly added member cannot be
// missed.
$checks = [
    // An unknown state is never treated as terminal, so a state the contract gains would make
    // waitForTerminal() raise instead of finishing.
    'task states' => [enumValues(\SparkRay\TaskState::class), enumAfter($contract, '    TaskRecord:', '        state:')],
    // Machine-readable causes: an unknown one still reaches the caller verbatim, but
    // assetErrorReason() would call it unknown and guidance() would not cover it.
    'error reasons' => [enumValues(\SparkRay\AssetErrorReason::class), enumAfter($contract, '    ErrorEnvelope:', '                reason:', 8000)],
    // Sorts and sources are refused locally when unknown.
    'asset list sorts' => [enumValues(\SparkRay\AssetSort::class), enumAfter($contract, 'operationId: listAssets', 'name: sort', 8000)],
    'asset sources' => [enumValues(\SparkRay\AssetSource::class), enumAfter($contract, '    AssetCreateRequest:', 'source:')],
];

$failed = false;
foreach ([
    '/api/v1/assets/usage' => 'get',
    '/api/v1/assets/entities' => 'get',
    '/api/v1/assets/entities/{id}' => 'get',
    '/api/v1/prompts/enhance' => 'post',
    '/api/v1/files/import' => 'post',
    '/v1/models' => 'get',
] as $path => $method) {
    if (!str_contains($contract, "\n  {$path}:\n    {$method}:")) {
        fwrite(STDERR, "[contract] missing {$method} {$path}\n");
        $failed = true;
    }
}
foreach ($checks as $label => [$ours, $theirs]) {
    if ($ours !== $theirs) {
        fwrite(STDERR, sprintf(
            "[contract] %s drifted:\n  package:  %s\n  contract: %s\n",
            $label,
            implode(', ', $ours),
            implode(', ', $theirs),
        ));
        $failed = true;
    }
}
if ($failed) {
    exit(1);
}

printf(
    "[contract] matches %s (%d constant sets verified).\n",
    $live ? 'the pinned and the published contract' : 'the pinned contract (offline)',
    count($checks),
);
