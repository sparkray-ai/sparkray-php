<?php

/**
 * Free quote: what one request would reserve, without creating anything.
 *
 * Usage:
 *   export SPARKRAY_API_KEY="sk-sr-..."
 *   php examples/quote.php <model-id> "<prompt>" [max-cost-usd]
 *
 * A quote is an estimate, not a locked price: it reserves nothing and creates
 * nothing. With the optional third argument the spend guard of a paid run is
 * evaluated against it too, so you can see whether that run would be allowed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/SparkRayClient.php';

use SparkRay\SparkRayBudgetExceededError;
use SparkRay\SparkRayClient;
use SparkRay\SparkRayError;
use SparkRay\SparkRayQuoteUnusableError;

$model = $argv[1] ?? '';
$prompt = $argv[2] ?? '';
$maxCostUsd = $argv[3] ?? null;
if ($model === '' || $prompt === '') {
    fwrite(STDERR, "Usage: php examples/quote.php <model-id> \"<prompt>\" [max-cost-usd]\n");
    exit(2);
}

try {
    $client = new SparkRayClient();

    // The field names of `input` come from the model's inputSchema (see getModel()); `prompt` is the
    // most common one.
    $quote = $client->quote($model, ['prompt' => $prompt]);
    printf("model:      %s\n", $quote['model'] ?? $model);
    printf("amount:     %s USD for %s %s\n", $quote['amountUsd'] ?? '(none)', $quote['quantity'] ?? '?', $quote['unit'] ?? '?');
    if (isset($quote['maxAmountUsd'])) {
        printf("worst case: %s USD\n", $quote['maxAmountUsd']);
    }

    // The same check a paid run makes before it creates anything.
    $check = SparkRayClient::checkQuote($quote, $maxCostUsd);
    printf("usable:     yes; a guarded run sends expectedCost %s\n", $check->expectedCost);
    if ($check->maxCostNanos !== null) {
        printf("ceiling:    the worst case %s USD is within %s USD\n",
            SparkRayClient::formatUsd($check->worstCaseNanos), SparkRayClient::formatUsd($check->maxCostNanos));
    }
    print("Nothing was created and nothing was spent.\n");
} catch (SparkRayQuoteUnusableError $error) {
    // Fail closed: a quote without a usable price never turns into a task.
    fwrite(STDERR, 'no usable price: ' . $error->getMessage() . "\n");
    exit(1);
} catch (SparkRayBudgetExceededError $error) {
    fwrite(STDERR, sprintf("over budget: worst case %s USD, ceiling %s USD\n", $error->worstCaseUsd, $error->maxCostUsd));
    exit(1);
} catch (SparkRayError $error) {
    fwrite(STDERR, $error->describe() . "\n" . $error->guidance() . "\n");
    exit(1);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(2);
}
