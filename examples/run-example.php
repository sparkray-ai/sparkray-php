<?php

/**
 * Quote, check, and - only when asked to - run one task for real.
 *
 * Usage:
 *   export SPARKRAY_API_KEY="sk-sr-..."
 *   php examples/run-example.php <model-id> "<prompt>"                       # free: quote only
 *   php examples/run-example.php <model-id> "<prompt>" --max-cost=0.50 --pay # paid
 *
 * Without `--pay` nothing is created and nothing is spent. With it, the task is
 * created only when the quote carries a usable price whose worst case is within
 * `--max-cost`, and it is created with `expectedCost` set to the quoted amount,
 * so the server refuses (409) instead of reserving more if the price rose in
 * between. A price change is reported, never resubmitted.
 *
 * Pick <model-id> from `php examples/check-connection.php`, and the input field
 * names from that model's inputSchema; `prompt` is the most common one.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/SparkRayClient.php';

use SparkRay\SparkRayClient;
use SparkRay\SparkRayError;
use SparkRay\SparkRayPriceChangedError;
use SparkRay\SparkRaySpendGuardError;
use SparkRay\SparkRayTaskFailedError;
use SparkRay\SparkRayWaitTimeoutError;

const USAGE = "Usage: php examples/run-example.php <model-id> \"<prompt>\" [--max-cost=USD --pay]\n";

$positional = [];
$maxCostUsd = null;
$pay = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--pay') {
        $pay = true;
    } elseif (str_starts_with($argument, '--max-cost=')) {
        $maxCostUsd = substr($argument, strlen('--max-cost='));
    } elseif (str_starts_with($argument, '--')) {
        fwrite(STDERR, 'unknown option ' . $argument . "\n" . USAGE);
        exit(2);
    } else {
        $positional[] = $argument;
    }
}
$model = $positional[0] ?? '';
$prompt = $positional[1] ?? '';
if ($model === '' || $prompt === '' || count($positional) > 2) {
    fwrite(STDERR, USAGE);
    exit(2);
}
if ($pay && $maxCostUsd === null) {
    // A paid run always has a ceiling; there is no way to skip the price check.
    fwrite(STDERR, "--pay needs --max-cost=USD, the most this one task may cost\n");
    exit(2);
}

$input = ['prompt' => $prompt];
$taskId = null;

try {
    $client = new SparkRayClient();

    // 1. Quote: free and read-only.
    $quote = $client->quote($model, $input);
    printf("quote: %s USD (an estimate; nothing is reserved yet)\n", $quote['amountUsd'] ?? '(none)');

    // 2. Check: no usable price, or a worst case above the ceiling, stops here.
    $check = SparkRayClient::checkQuote($quote, $maxCostUsd);
    if (!$pay) {
        printf("Nothing was created. To run it for real (paid):\n  php examples/run-example.php %s %s --max-cost=%s --pay\n",
            escapeshellarg($model), escapeshellarg($prompt), $maxCostUsd ?? '<USD>');
        exit(0);
    }

    // 3. Create (paid), guarded by the quoted amount. Keep the idempotency key with the request: resending
    //    after an uncertain outcome under the same key returns the original task instead of a second one.
    $idempotencyKey = SparkRayClient::idempotencyKey();
    $accepted = $client->createTask(
        model: $model,
        input: $input,
        idempotencyKey: $idempotencyKey,
        expectedCost: $check->expectedCost,
    );
    $createdId = $accepted['taskId'] ?? null;
    if (!is_string($createdId) || $createdId === '') {
        throw new SparkRayError('the create response carried no taskId', status: 202);
    }
    $taskId = $createdId;
    printf("task %s accepted, %s USD reserved (not the final charge)\n", $taskId, $accepted['estimatedCost'] ?? '?');

    // 4. Wait. A webhook is the better tool for long jobs; see examples/webhook-receiver.php.
    $task = $client->waitForTerminal(
        $taskId,
        onUpdate: static function (array $update): void {
            printf("  ... %s\n", $update['state'] ?? '?');
        },
        raiseOnFailure: true,
    );

    // 5. Result. `cost` is the final charge only once `settled` is true.
    printf("succeeded; %s %s USD\n", ($task['settled'] ?? false) === true ? 'charged' : 'reserved (not settled yet)', $task['cost'] ?? '?');
    $text = SparkRayClient::outputText($task);
    if ($text !== null) {
        printf("text output:\n%s\n", $text);
    }
    foreach (SparkRayClient::readyAssets($task) as $index => $asset) {
        // Signed and short-lived: open it now, never store or log it.
        printf("asset %d: %s\n", $index, $asset['url']);
    }
    if ($text === null && SparkRayClient::readyAssets($task) === []) {
        // The output shape is model-specific; results often sit under a key such as images or videos.
        printf("output: %s\n", json_encode($task['output'] ?? null, JSON_UNESCAPED_SLASHES));
    }
    exit(0);
} catch (SparkRaySpendGuardError $error) {
    // No usable price, or over the ceiling: nothing was created and nothing was spent.
    fwrite(STDERR, 'not created: ' . $error->getMessage() . "\n");
    exit(1);
} catch (SparkRayPriceChangedError $error) {
    fwrite(STDERR, "not created: the price rose after the quote. Quote again and decide; this example never resubmits.\n");
    exit(1);
} catch (SparkRayTaskFailedError $error) {
    fwrite(STDERR, sprintf(
        "task %s ended %s (%s: %s); %s %s USD\n",
        $error->taskId,
        $error->state,
        $error->errorCode ?? '-',
        $error->errorMessage ?? '-',
        $error->settled === true ? 'charged' : 'reserved',
        $error->cost ?? '?',
    ));
    exit(1);
} catch (SparkRayWaitTimeoutError $error) {
    // The task is still running and will be billed normally. Resume polling with its ID; never resubmit.
    fwrite(STDERR, sprintf("still running: task %s. Resume with waitForTerminal('%s').\n", $error->taskId, $error->taskId));
    exit(1);
} catch (SparkRayError $error) {
    fwrite(STDERR, $error->describe() . "\n" . $error->guidance() . "\n");
    if ($taskId !== null) {
        fwrite(STDERR, "task {$taskId} exists; look it up with getTask() before creating another\n");
    }
    exit(1);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(2);
}
