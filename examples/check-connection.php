<?php

/**
 * Free, read-only connectivity check: list the models this key can call.
 *
 * Usage:
 *   export SPARKRAY_API_KEY="sk-sr-..."
 *   php examples/check-connection.php [image|video|audio|text]
 *
 * Reading the model catalogue needs no key permission and costs nothing, so
 * this is the first thing to run with a new key. A 401 here means the key
 * itself is wrong. Pick a model ID from this list for the other examples;
 * never hard-code one copied from elsewhere.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/SparkRayClient.php';

use SparkRay\SparkRayClient;
use SparkRay\SparkRayError;

$modality = $argv[1] ?? null;

try {
    $client = new SparkRayClient();
    $catalogue = $client->listModels(modality: $modality);
} catch (SparkRayError $error) {
    fwrite(STDERR, $error->describe() . "\n" . $error->guidance() . "\n");
    exit(1);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(2);
}

$items = is_array($catalogue['items'] ?? null) ? $catalogue['items'] : [];
printf("connected: %d model(s)%s\n", count($items), $modality === null ? '' : ' for modality ' . $modality);

$shown = 0;
foreach ($items as $item) {
    if (!is_array($item) || !is_string($item['model'] ?? null)) {
        continue;
    }
    if ($shown === 20) {
        printf("  ... and more; pass a modality to narrow the list\n");
        break;
    }
    $modalityLabel = is_string($item['modality'] ?? null) ? '  (' . $item['modality'] . ')' : '';
    printf("  %s%s\n", $item['model'], $modalityLabel);
    $shown++;
}
