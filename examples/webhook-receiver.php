<?php

/**
 * Webhook receiver: verify a SparkRay delivery before trusting any of it.
 *
 * Check it offline first - no key, no secret, no network:
 *   php examples/webhook-receiver.php --self-test
 *
 * Then serve it:
 *   export SPARKRAY_WEBHOOK_SECRET="..."   # the webhook signing secret from the console
 *   php -S 127.0.0.1:8080 examples/webhook-receiver.php
 *
 * Deliveries are sent to public HTTPS URLs only, so a real delivery needs a
 * deployed endpoint (or a tunnel) in front of this script.
 *
 * A verified delivery is a hint, not the record: answer 2xx quickly,
 * deduplicate on the delivery ID, and re-read the task with getTask() before
 * acting on money or files.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/SparkRayClient.php';

use SparkRay\SparkRayWebhook;
use SparkRay\SparkRayWebhookError;
use SparkRay\VerifiedWebhook;

function describeDelivery(VerifiedWebhook $delivery): string
{
    if ($delivery->isTest()) {
        return 'webhook.test delivery ' . ($delivery->deliveryId ?? '-');
    }

    // task.failed covers failed, expired and canceled; state() tells them apart.
    return sprintf(
        '%s for task %s (state %s, delivery %s)',
        $delivery->event,
        $delivery->taskId ?? '?',
        $delivery->state()?->value ?? 'unknown',
        $delivery->deliveryId ?? '-',
    );
}

if (PHP_SAPI === 'cli') {
    if (!in_array('--self-test', $argv, true)) {
        fwrite(STDERR, "Usage: php examples/webhook-receiver.php --self-test\n"
            . "   or: php -S 127.0.0.1:8080 examples/webhook-receiver.php\n");
        exit(2);
    }

    // Sign the contract's test body the way the sender does, then verify it as a request.
    $secret = 'whsec_self_test_only';
    $timestamp = (string) time();
    $body = '{"event":"webhook.test","test":true,"version":1}';
    $server = [
        'HTTP_X_SPARKRAY_EVENT' => 'webhook.test',
        'HTTP_X_SPARKRAY_DELIVERY' => 'dlv_self_test',
        'HTTP_X_SPARKRAY_TIMESTAMP' => $timestamp,
        'HTTP_X_SPARKRAY_SIGNATURE' => SparkRayWebhook::computeSignature($timestamp, $body, $secret),
    ];
    try {
        echo 'verified: ', describeDelivery(SparkRayWebhook::verifyRequest($secret, $server, $body)), "\n";
    } catch (SparkRayWebhookError $error) {
        fwrite(STDERR, 'FAIL: a correctly signed delivery was refused: ' . $error->reason . "\n");
        exit(1);
    }
    try {
        SparkRayWebhook::verifyRequest($secret, $server, $body . ' ');
        fwrite(STDERR, "FAIL: a changed body was accepted\n");
        exit(1);
    } catch (SparkRayWebhookError $error) {
        echo 'refused a changed body as expected: ', $error->reason, "\n";
    }
    exit(0);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

$secret = getenv('SPARKRAY_WEBHOOK_SECRET');
if (!is_string($secret) || trim($secret) === '') {
    error_log('SPARKRAY_WEBHOOK_SECRET is not set; refusing every delivery');
    http_response_code(500);
    exit;
}

try {
    // Reads the raw body from php://input and the X-SparkRay-* headers from $_SERVER.
    $delivery = SparkRayWebhook::verifyRequest($secret);
} catch (SparkRayWebhookError $error) {
    // Not from SparkRay, altered, or too old: discard it unprocessed.
    error_log('webhook refused: ' . $error->reason);
    http_response_code(400);
    exit;
}

// Acknowledge first; do slow work (getTask(), downloads) after answering or in a queue.
http_response_code(200);
header('Content-Type: text/plain');
echo "ok\n";
error_log('webhook accepted: ' . describeDelivery($delivery));
