<?php
// Dependency-free known-answer tests for webhook signature verification.
// Run: php tests/webhook_vectors.php - exits non-zero on any mismatch.
// The vector below is the canonical cross-SDK one: the same body, secret, timestamp
// and header are pinned by every Dominaite SDK. Do not reformat the body string.

require __DIR__ . '/../src/DominaiteClient.php';

use Dominaite\DominaiteClient;

$secret = 'whsec_abababababababababababababababababababababababababababababababab';
$timestamp = 1755700000;
$body = '{"id":"7f9c24e5-1d1f-4c0a-9b6c-2f3a4d5e6f70","type":"payment.succeeded","createdAt":"2026-08-20T14:00:00Z","data":{"transactionId":"0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0","status":"succeeded","previousStatus":"pending","kind":"sale","amount":8440,"grossAmount":8701,"surchargeAmount":261,"currency":"EUR","originalTransactionId":null,"idempotencyKey":"order-123"}}';
$header = 't=1755700000,v1=5305bcf1302fdaba8f8c19a20c899e916fb4d2a7d8d547c62529ff87c4697b72';

$failures = 0;

function check(string $name, string $actual, string $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "ok  $name\n";
    } else {
        echo "FAIL $name\n  expected $expected\n  actual   $actual\n";
        $failures++;
    }
}

/** Reports the verdict, or the exception type when one escapes - both are outcomes we pin. */
function verdict(string $payload, string $header, string $secret, int $tolerance = 300, ?int $now = null): string
{
    try {
        return DominaiteClient::verifyWebhook($payload, $header, $secret, $tolerance, $now) ? 'true' : 'false';
    } catch (\Throwable $e) {
        return 'threw ' . get_class($e);
    }
}

// 1. The canonical vector verifies.
check('canonical mac', hash_hmac('sha256', $timestamp . '.' . $body, $secret),
    '5305bcf1302fdaba8f8c19a20c899e916fb4d2a7d8d547c62529ff87c4697b72');
check('canonical vector verifies', verdict($body, $header, $secret, 300, $timestamp), 'true');
check('verifies at the tolerance edge', verdict($body, $header, $secret, 300, $timestamp + 300), 'true');

// 2. A single-byte body tamper fails: 8440 -> 8441, nothing else touched.
$tampered = str_replace('"amount":8440', '"amount":8441', $body);
check('tampered body is a different string', $tampered === $body ? 'same' : 'different', 'different');
check('single-byte tamper fails', verdict($tampered, $header, $secret, 300, $timestamp), 'false');

// 3. A wrong secret fails - same body, same header.
check('wrong secret fails',
    verdict($body, $header, 'whsec_cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd', 300, $timestamp),
    'false');

// 4. A valid MAC outside the tolerance window fails, in both directions.
check('stale delivery fails', verdict($body, $header, $secret, 300, $timestamp + 301), 'false');
check('future delivery fails', verdict($body, $header, $secret, 300, $timestamp - 301), 'false');

// 5. Malformed headers fail with a plain false, never an exception.
$mac = '5305bcf1302fdaba8f8c19a20c899e916fb4d2a7d8d547c62529ff87c4697b72';
$malformed = [
    'missing t'          => 'v1=' . $mac,
    'missing v1'         => 't=1755700000',
    'empty header'       => '',
    'garbage'            => 'not-a-signature',
    'no separator'       => 't1755700000v1' . $mac,
    'non-numeric t'      => 't=yesterday,v1=' . $mac,
    'non-hex v1'         => 't=1755700000,v1=zzzz',
    'truncated v1'       => 't=1755700000,v1=' . substr($mac, 0, 32),
    'uppercase v1'       => 't=1755700000,v1=' . strtoupper($mac),
    'v1 with whitespace' => 't=1755700000,v1= ' . $mac,
];
foreach ($malformed as $name => $bad) {
    check("malformed header rejected: $name", verdict($body, $bad, $secret, 300, $timestamp), 'false');
}

// 6. The ten shared header-grammar vectors from WEBHOOKS-CONTRACT.md. Every Dominaite SDK
// pins this same list; nine reject, the last one verifies. The grammar is deliberately
// narrow - the platform only ever emits "t={digits},v1={64 lowercase hex}", so anything
// wider is accept-set we gain nothing from and an attacker gets to aim at.
$grammarRejects = [
    'g1 missing v1'        => 't=1755700000',
    'g2 missing t'         => 'v1=' . $mac,
    'g3 uppercase hex'     => 't=1755700000,v1=' . strtoupper($mac),
    'g4 repeated v1'       => 't=1755700000,v1=' . $mac . ',v1=' . $mac,
    'g5 repeated t'        => 't=1755700000,t=1755700000,v1=' . $mac,
    'g6 empty t + repeat'  => 't=,v1=garbage,v1=' . $mac,
    'g7 space after comma' => 't=1755700000, v1=' . $mac,
    'g8 non-digit in t'    => 't=+1755700000,v1=' . $mac,
    'g9 element without =' => 'garbage',
];
foreach ($grammarRejects as $name => $bad) {
    check("grammar vector rejected: $name", verdict($body, $bad, $secret, 300, $timestamp), 'false');
}

// g4/g5/g6 are the audit A7 shapes: a repeat must sink the header even when one of the
// candidates carries the real MAC. The platform never rotates secrets on the wire, so a
// second candidate is never something we are meant to fall back to.
check('grammar vector verifies: g10 unknown key ignored',
    verdict($body, 't=1755700000,v1=' . $mac . ',v9=deadbeef', $secret, 300, $timestamp), 'true');

// The raw digit substring is what gets signed, not a number we parsed and printed back.
// A parser that reformats "01755700000" to "1755700000" would accept the first of these.
check('leading-zero t does not match the reformatted MAC',
    verdict($body, 't=01755700000,v1=' . $mac, $secret, 300, $timestamp), 'false');
check('leading-zero t matches the MAC over the raw digits',
    verdict($body, 't=01755700000,v1=' . hash_hmac('sha256', '01755700000.' . $body, $secret), $secret, 300, $timestamp),
    'true');

// Caller-side mistakes are the caller's bug, and must be loud rather than a silent false.
check('empty secret throws', verdict($body, $header, '', 300, $timestamp), 'threw InvalidArgumentException');
check('negative tolerance throws', verdict($body, $header, $secret, -1, $timestamp), 'threw InvalidArgumentException');

// 7. Envelope fields added under apiVersion 2026-09-25 (gateway PR #3507). The signature
// covers the raw bytes whatever fields they carry, so these verify with the unchanged
// verifier. Bodies are shaped exactly as the gateway emits them (field order included)
// and the MACs were computed with openssl, not with this SDK, so the verifier is checked
// against an independent implementation of the recipe.
$eventTimestamp = 1790328600; // 2026-09-25T09:30:00Z
$agreementBody = '{"id":"2b7e1d9a-4c3f-4e8b-9a61-5d0c7f2e8b14","type":"agreement.past_due","apiVersion":"2026-09-25","createdAt":"2026-09-25T09:30:00Z","data":{"id":"agr_5f0c2a9e7d1b4c3a8e6f9d2b1a0c7e4f","planId":"plan_monthly_basic","customerReference":"cust-8817","storedPaymentMethodId":"pm_0a1b2c3d4e5f60718293a4b5c6d7e8f9","status":"past_due","previousStatus":"active","amount":2500,"currency":"EUR","intervalUnit":"month","intervalCount":1,"periodCount":null,"trialDays":0,"nextChargeAt":"2026-09-24T00:00:00Z","activatedAt":"2026-06-24T10:12:00Z","cancelledAt":null,"version":7,"sequence":4}}';
$agreementMac = '223198f3c1ee8f20c83e32f3431cf84765b55eb2c3de4e71b3ba8eff7c2e24ca';
$chargeBody = '{"id":"9d4a6c21-7e3b-4f58-b0c2-1e8f5a3d7c96","type":"charge.retrying","apiVersion":"2026-09-25","createdAt":"2026-09-25T09:30:00Z","data":{"chargeId":"ch_3e9a7c1d5b2f4a6e8c0d2f4b6a8e0c1d","transactionId":"6c2e8a4f-1b3d-4f5a-9c7e-0d2b4f6a8c1e","storedPaymentMethodId":"pm_0a1b2c3d4e5f60718293a4b5c6d7e8f9","agreementId":"agr_5f0c2a9e7d1b4c3a8e6f9d2b1a0c7e4f","customerReference":"cust-8817","outcome":"failed","periodNumber":4,"attemptNumber":2,"amount":2500,"currency":"EUR","paymentMethod":{"brand":"visa","last4":"4242"},"orderReference":"sub-8817-2026-09","description":"Monthly plan, September","declineClass":"soft_funds","declineCode":"51","nextAttemptAt":"2026-09-27T09:30:00Z","nextChargeAt":null,"sequence":3}}';
$chargeMac = '546ef98d31d18ef9a3d792fb6dbabbe75a6169bf0a1b5961e813f911d1e81e5e';
// Recorded before apiVersion and sequence existed: no apiVersion, no data.sequence. A
// retry resends the stored bytes, so this shape keeps arriving after the upgrade.
$legacyChargeBody = '{"id":"5e3f8b20-6a1d-4c97-8e2b-3f7a9c1d0e45","type":"charge.succeeded","createdAt":"2026-09-20T08:00:00Z","data":{"chargeId":"ch_7b1d3f5a9c2e4b6d8f0a1c3e5b7d9f2a","transactionId":"1a3c5e7b-9d2f-4b6a-8c0e-2d4f6b8a0c3e","storedPaymentMethodId":"pm_0a1b2c3d4e5f60718293a4b5c6d7e8f9","agreementId":null,"customerReference":"cust-8817","outcome":"succeeded","periodNumber":null,"attemptNumber":1,"amount":1200,"currency":"EUR","paymentMethod":{"brand":"visa","last4":"4242"},"orderReference":"order-9921","description":"One-off top-up","declineClass":null,"declineCode":null,"nextAttemptAt":null,"nextChargeAt":null}}';
$legacyChargeMac = 'b03c4e2a402ce0a81191342d4855be64fba804e1c6491f4e0e9ca76096ab14d8';

check('agreement event with apiVersion and sequence verifies',
    verdict($agreementBody, 't=' . $eventTimestamp . ',v1=' . $agreementMac, $secret, 300, $eventTimestamp), 'true');
check('charge event with apiVersion and sequence verifies',
    verdict($chargeBody, 't=' . $eventTimestamp . ',v1=' . $chargeMac, $secret, 300, $eventTimestamp), 'true');
check('legacy charge event without apiVersion or sequence verifies',
    verdict($legacyChargeBody, 't=' . $eventTimestamp . ',v1=' . $legacyChargeMac, $secret, 300, $eventTimestamp), 'true');
check('sequence is inside the MAC: 4 -> 5 fails',
    verdict(str_replace('"sequence":4', '"sequence":5', $agreementBody), 't=' . $eventTimestamp . ',v1=' . $agreementMac, $secret, 300, $eventTimestamp),
    'false');
check('apiVersion is inside the MAC: a changed version fails',
    verdict(str_replace('"apiVersion":"2026-09-25"', '"apiVersion":"2026-09-26"', $chargeBody), 't=' . $eventTimestamp . ',v1=' . $chargeMac, $secret, 300, $eventTimestamp),
    'false');

// The documented read: json_decode the verified bytes and take the new fields with ?? so
// an older delivery reads as absent instead of raising a notice.
$agreementEvent = json_decode($agreementBody, true);
check('agreement envelope apiVersion', (string) ($agreementEvent['apiVersion'] ?? 'absent'), '2026-09-25');
check('agreement envelope createdAt', (string) $agreementEvent['createdAt'], '2026-09-25T09:30:00Z');
check('agreement data.sequence is an integer', var_export($agreementEvent['data']['sequence'] ?? null, true), '4');
check('agreement object key is data.id', (string) $agreementEvent['data']['id'], 'agr_5f0c2a9e7d1b4c3a8e6f9d2b1a0c7e4f');

$chargeEvent = json_decode($chargeBody, true);
check('charge envelope apiVersion', (string) ($chargeEvent['apiVersion'] ?? 'absent'), '2026-09-25');
check('charge envelope createdAt', (string) $chargeEvent['createdAt'], '2026-09-25T09:30:00Z');
check('charge data.sequence is an integer', var_export($chargeEvent['data']['sequence'] ?? null, true), '3');
check('platform charge object key is agreementId + periodNumber',
    $chargeEvent['data']['agreementId'] . '/' . var_export($chargeEvent['data']['periodNumber'], true),
    'agr_5f0c2a9e7d1b4c3a8e6f9d2b1a0c7e4f/4');

$legacyEvent = json_decode($legacyChargeBody, true);
check('legacy envelope has no apiVersion', var_export($legacyEvent['apiVersion'] ?? null, true), 'NULL');
check('legacy data has no sequence', var_export($legacyEvent['data']['sequence'] ?? null, true), 'NULL');
check('legacy one-off charge keeps chargeId and createdAt',
    $legacyEvent['data']['chargeId'] . ' ' . $legacyEvent['createdAt'],
    'ch_7b1d3f5a9c2e4b6d8f0a1c3e5b7d9f2a 2026-09-20T08:00:00Z');

// 8. data.storedPaymentMethod on payment.* events: the same object getStatus() returns as
// storedPaymentMethod, the card kept on file by a saveCard session. Null or absent when no
// card was saved, and it can be null even when one was: the status read is the source of
// truth. MACs computed with openssl, like section 7.
$activeCardBody = '{"id":"3c1f7a2e-8b4d-4e6a-9c0f-1d2e3f4a5b6c","type":"payment.succeeded","apiVersion":"2026-09-25","createdAt":"2026-09-25T09:30:00Z","data":{"transactionId":"0f1e2d3c-4b5a-4978-8796-a5b4c3d2e1f0","status":"succeeded","previousStatus":"pending","kind":"sale","amount":8440,"grossAmount":8440,"surchargeAmount":0,"currency":"EUR","originalTransactionId":null,"idempotencyKey":"checkout-order-1042-8440-EUR","storedPaymentMethod":{"id":"pm_0a1b2c3d4e5f60718293a4b5c6d7e8f9","brand":"visa","last4":"4242","expiryMonth":12,"expiryYear":2030,"status":"active","retiredReason":null}}}';
$activeCardMac = 'ff325de2572d6a50cc383b98a9fb892e81cf169891a1cde3ff6905a54f01face';
$nullCardBody = '{"id":"4d2a8b3f-9c5e-4f7b-8d1a-2e3f4a5b6c7d","type":"payment.succeeded","apiVersion":"2026-09-25","createdAt":"2026-09-25T09:30:00Z","data":{"transactionId":"1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d","status":"succeeded","previousStatus":"pending","kind":"sale","amount":8440,"grossAmount":8440,"surchargeAmount":0,"currency":"EUR","originalTransactionId":null,"idempotencyKey":"checkout-order-1042-8440-EUR","storedPaymentMethod":null}}';
$nullCardMac = 'f905dcd6a0eb124854de3c68d9bb356b6a54180376a9d74a16322639f4d4bfd4';
$absentCardBody = '{"id":"5e3b9c4a-0d6f-4a8c-9e2b-3f4a5b6c7d8e","type":"payment.succeeded","apiVersion":"2026-09-25","createdAt":"2026-09-25T09:30:00Z","data":{"transactionId":"2b3c4d5e-6f7a-4b8c-9d0e-1f2a3b4c5d6e","status":"succeeded","previousStatus":"pending","kind":"sale","amount":8440,"grossAmount":8440,"surchargeAmount":0,"currency":"EUR","originalTransactionId":null,"idempotencyKey":"checkout-order-1042-8440-EUR"}}';
$absentCardMac = 'c647b963f2d3309dc15b0edf85c5af5cdf3f0f6a940c22747a6ae3762c8acdde';
$retiredCardBody = '{"id":"6f4c0d5b-1e7a-4b9d-8f3c-4a5b6c7d8e9f","type":"payment.requires_capture","apiVersion":"2026-09-25","createdAt":"2026-09-25T09:30:00Z","data":{"transactionId":"3c4d5e6f-7a8b-4c9d-8e0f-2a3b4c5d6e7f","status":"requires_capture","previousStatus":"pending","kind":"sale","amount":8440,"grossAmount":8440,"surchargeAmount":0,"currency":"EUR","originalTransactionId":null,"idempotencyKey":"checkout-order-1042-8440-EUR","storedPaymentMethod":{"id":"pm_1b2c3d4e5f60718293a4b5c6d7e8f90a","brand":"mastercard","last4":"5454","expiryMonth":3,"expiryYear":2028,"status":"retired","retiredReason":"hard_decline"}}}';
$retiredCardMac = 'aed216a0e5a07e6252fd3081abddf2946875ef113b89bf23cb85b0a92f261d2f';

$cardFixture = json_decode((string) file_get_contents(__DIR__ . '/merchant-api-contract.json'), true);
$cardFields = $cardFixture['endpoints']['getStatus']['storedPaymentMethodFields'];
sort($cardFields);

foreach ([
    'active card' => [$activeCardBody, $activeCardMac],
    'null card' => [$nullCardBody, $nullCardMac],
    'absent card' => [$absentCardBody, $absentCardMac],
    'retired card' => [$retiredCardBody, $retiredCardMac],
] as $label => [$cardBody, $cardMac]) {
    check("payment event with $label verifies",
        verdict($cardBody, 't=' . $eventTimestamp . ',v1=' . $cardMac, $secret, 300, $eventTimestamp), 'true');
}
check('storedPaymentMethod is inside the MAC: a changed card id fails',
    verdict(str_replace('pm_0a1b', 'pm_ffff', $activeCardBody), 't=' . $eventTimestamp . ',v1=' . $activeCardMac, $secret, 300, $eventTimestamp),
    'false');

// The documented read: $event['data']['storedPaymentMethod'] ?? null.
$activeCard = json_decode($activeCardBody, true)['data']['storedPaymentMethod'] ?? null;
$activeKeys = is_array($activeCard) ? array_keys($activeCard) : [];
sort($activeKeys);
check('an active card has the same fields as getStatus() storedPaymentMethod', implode(',', $activeKeys), implode(',', $cardFields));
check('an active card carries its pm_ id', (string) ($activeCard['id'] ?? ''), 'pm_0a1b2c3d4e5f60718293a4b5c6d7e8f9');
check('an active card is chargeable', (string) ($activeCard['status'] ?? ''), 'active');
check('an active card has no retiredReason', var_export($activeCard['retiredReason'] ?? null, true), 'NULL');
check('an active card expiry stays an int', var_export($activeCard['expiryMonth'] ?? null, true) . '/' . var_export($activeCard['expiryYear'] ?? null, true), '12/2030');
check('an active card status is in the vocabulary',
    in_array($activeCard['status'] ?? null, DominaiteClient::STORED_PAYMENT_METHOD_STATUS_VOCABULARY, true) ? 'in vocabulary' : 'not', 'in vocabulary');

check('a null card reads as null', var_export(json_decode($nullCardBody, true)['data']['storedPaymentMethod'] ?? null, true), 'NULL');
check('an absent card reads as null', var_export(json_decode($absentCardBody, true)['data']['storedPaymentMethod'] ?? null, true), 'NULL');

$retiredCard = json_decode($retiredCardBody, true)['data']['storedPaymentMethod'] ?? null;
$retiredKeys = is_array($retiredCard) ? array_keys($retiredCard) : [];
sort($retiredKeys);
check('a retired card has the same fields as getStatus() storedPaymentMethod', implode(',', $retiredKeys), implode(',', $cardFields));
check('a retired card reads as retired', (string) ($retiredCard['status'] ?? ''), 'retired');
check('a retired card carries hard_decline', (string) ($retiredCard['retiredReason'] ?? ''), 'hard_decline');
check('hard_decline is in the retired reason vocabulary',
    in_array($retiredCard['retiredReason'] ?? null, DominaiteClient::STORED_PAYMENT_METHOD_RETIRED_REASON_VOCABULARY, true) ? 'in vocabulary' : 'not', 'in vocabulary');

// A payment taken on a terminal that the register started carries data.terminalPayment
// (id, terminalReference, optional reference). Every other event leaves it out.
$terminalBody = '{"id":"4b1d7e2a-6c3f-4a8e-9d05-7e2f1a3b5c60","type":"payment.succeeded","apiVersion":"2026-09-25","createdAt":"2026-12-01T10:00:20Z","data":{"transactionId":"6c2e8a4f-1b3d-4f5a-9c7e-0d2b4f6a8c1e","status":"succeeded","amount":10100,"currency":"EUR","terminalPayment":{"id":"3f2b8c1e-9a4d-4e6f-8b7a-1c2d3e4f5a6b","terminalReference":"TP0123456789ABCDEF","reference":"receipt-1042"}}}';
$terminalHeader = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $terminalBody, $secret);
check('a terminal payment delivery verifies', verdict($terminalBody, $terminalHeader, $secret, 300, $timestamp), 'true');
$terminalEvent = json_decode($terminalBody, true);
$terminalPayment = $terminalEvent['data']['terminalPayment'] ?? null;
check('data.terminalPayment carries the payment id, the terminal reference and the reference',
    json_encode([$terminalPayment['id'] ?? null, $terminalPayment['terminalReference'] ?? null, $terminalPayment['reference'] ?? null]),
    '["3f2b8c1e-9a4d-4e6f-8b7a-1c2d3e4f5a6b","TP0123456789ABCDEF","receipt-1042"]');
check('an event without it reads as null', var_export(json_decode($body, true)['data']['terminalPayment'] ?? null, true), 'NULL');

exit($failures === 0 ? 0 : 1);
