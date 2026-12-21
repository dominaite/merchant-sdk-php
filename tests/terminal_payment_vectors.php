<?php
// Dependency-free tests for register payments (terminal payments): the signed create, the
// read with its long poll, the wait helper, the error mapping and the pinned constants.
// Run: php tests/terminal_payment_vectors.php - exits non-zero on any mismatch.
//
// tests/terminal-payments-contract.json is the terminalPayments block of the gateway's
// integration contract. The constants are pinned to it: when a check fails the gateway moved,
// so fix the SDK and release, never the fixture.

require __DIR__ . '/../src/DominaiteClient.php';
require __DIR__ . '/../src/Exception/ApiException.php';
require __DIR__ . '/../src/Exception/AuthenticationException.php';
require __DIR__ . '/../src/Exception/RateLimitException.php';
require __DIR__ . '/../src/Exception/RefundException.php';
require __DIR__ . '/../src/Exception/TerminalPaymentException.php';
require __DIR__ . '/../src/Exception/TransportException.php';

use Dominaite\DominaiteClient;
use Dominaite\Exception\ApiException;
use Dominaite\Exception\AuthenticationException;
use Dominaite\Exception\TerminalPaymentException;
use Dominaite\Exception\TransportException;

$failures = 0;

set_exception_handler(static function (\Throwable $e): void {
    echo 'FAIL uncaught ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    exit(1);
});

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

const KEY_ID = 'dmk_0123456789abcdef';
const SECRET = 'dms_0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
const PAYMENT_ID = '3f2b8c1e-9a4d-4e6f-8b7a-1c2d3e4f5a6b';
const SALE_KEY = 'terminal-receipt-1042-10100-EUR';

/** @var array<string,mixed> $contract */
$contract = json_decode((string) file_get_contents(__DIR__ . '/terminal-payments-contract.json'), true);

$pending = ['id' => PAYMENT_ID, 'status' => 'pending', 'tid' => 'T0001234', 'amount' => 10100, 'currency' => 'EUR',
    'reference' => 'receipt-1042', 'terminalReference' => 'TP0123456789ABCDEF',
    'createdAt' => '2026-12-01T10:00:00Z', 'expiresAt' => '2026-12-01T10:01:30Z'];
$createParams = ['tid' => 'T0001234', 'amount' => 10100, 'currency' => 'EUR', 'reference' => 'receipt-1042',
    'idempotencyKey' => SALE_KEY];

/**
 * Stands in for the network below send(): each attempt takes the next canned answer (the
 * last one repeats when $repeatLast is set) and records what went on the wire. The clock is
 * fake: an attempt takes $attemptMs, a pause moves it on, and nothing really sleeps.
 */
final class WireClient extends DominaiteClient
{
    /** @var list<array{status:int,body:string,headers:array<string,string>,error:?string,oversized:bool}> */
    public array $answers = [];
    public bool $repeatLast = false;
    /** @var list<array{method:string,url:string,headers:array<string,string>,payload:?string,timeoutMs:int}> */
    public array $sent = [];
    /** @var list<int> */
    public array $slept = [];
    public int $clock = 0;
    public int $attemptMs = 0;

    /** @param array<string,mixed> $options */
    public function __construct(array $options = [])
    {
        parent::__construct(KEY_ID, SECRET, DominaiteClient::SANDBOX_BASE_URL, $options);
    }

    protected function exchange(string $method, string $url, array $headers, ?string $payload): array
    {
        $named = [];
        foreach ($headers as $header) {
            [$name, $value] = explode(': ', $header, 2);
            $named[$name] = $value;
        }
        $this->sent[] = ['method' => $method, 'url' => $url, 'headers' => $named, 'payload' => $payload,
            'timeoutMs' => $this->attemptTimeoutMs()];
        $this->clock += $this->attemptMs;
        // With repeatLast the final canned answer answers every later attempt too.
        $answer = $this->repeatLast && count($this->answers) === 1 ? $this->answers[0] : array_shift($this->answers);
        if ($answer === null) {
            throw new \LogicException('no canned answer left for attempt ' . count($this->sent));
        }

        return $answer;
    }

    protected function sleepMs(int $milliseconds): void
    {
        $this->slept[] = $milliseconds;
        $this->clock += $milliseconds;
    }

    protected function randomMs(int $max): int
    {
        return $max;
    }

    protected function nowMs(): int
    {
        return $this->clock;
    }
}

/** @return array{status:int,body:string,headers:array<string,string>,error:?string,oversized:bool} */
function answer(int $status, string $body): array
{
    return ['status' => $status, 'body' => $body, 'headers' => [], 'error' => null, 'oversized' => false];
}

/** @param array<string,mixed> $data */
function ok(array $data, int $status = 200): array
{
    return answer($status, (string) json_encode(['success' => true, 'data' => $data, 'metadata' => ['requestId' => 'req_ok']]));
}

function refused(int $status, string $code, string $message = 'refused'): array
{
    return answer($status, (string) json_encode(['success' => false, 'error' => ['code' => $code, 'message' => $message],
        'metadata' => ['requestId' => 'req_err']]));
}

/** @return array{status:int,body:string,headers:array<string,string>,error:?string,oversized:bool} */
function noAnswer(): array
{
    return ['status' => 0, 'body' => '', 'headers' => [], 'error' => 'Operation timed out', 'oversized' => false];
}

/** @param list<array<string,mixed>> $answers */
function wire(array $answers, array $options = [], bool $repeatLast = false): WireClient
{
    $client = new WireClient($options);
    $client->answers = $answers;
    $client->repeatLast = $repeatLast;

    return $client;
}

/** The thrown exception, or null. */
function caught(callable $fn): ?\Throwable
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return $e;
    }

    return null;
}

function classOf(?\Throwable $e): string
{
    return $e === null ? 'returned' : get_class($e);
}

// --- create ----------------------------------------------------------------------------
$client = wire([ok($pending, 201)]);
$payment = $client->createTerminalPayment($createParams);
$sent = $client->sent[0];
check('create is a POST on the terminal payments path',
    $sent['method'] . ' ' . $sent['url'], 'POST ' . DominaiteClient::SANDBOX_BASE_URL . $contract['createPath']);
check('the path constant is the contract path', DominaiteClient::TERMINAL_PAYMENTS_PATH, $contract['createPath']);
check('create sends the known fields in the contract order and no key in the body',
    (string) $sent['payload'], '{"tid":"T0001234","amount":10100,"currency":"EUR","reference":"receipt-1042"}');
check('create sends the caller key as the Idempotency-Key header', $sent['headers']['Idempotency-Key'] ?? '', SALE_KEY);
check('create signs the path, the key and the body',
    $sent['headers']['X-Signature'] ?? '',
    DominaiteClient::signRequest(SECRET, $sent['headers']['X-Timestamp'], 'POST', $contract['createPath'], SALE_KEY, (string) $sent['payload']));
check('the key is readable afterwards', (string) $client->getLastIdempotencyKey(), SALE_KEY);
check('the 201 is returned as the payment in status pending', $payment['id'] . ' ' . $payment['status'], PAYMENT_ID . ' pending');
check('fields the API leaves out read as null',
    json_encode([$payment['claimedAt'], $payment['completedAt'], $payment['result'], $payment['transaction']]), '[null,null,null,null]');

$client = wire([ok($pending, 201), ok($pending, 200)]);
$first = $client->createTerminalPayment($createParams);
$replay = $client->createTerminalPayment($createParams);
check('a replay answers the same payment', $replay['id'], $first['id']);
check('a replay sends the same bytes and key',
    json_encode([$client->sent[0]['payload'], $client->sent[0]['headers']['Idempotency-Key']]),
    json_encode([$client->sent[1]['payload'], $client->sent[1]['headers']['Idempotency-Key']]));

$noReference = $createParams;
unset($noReference['reference']);
$client = wire([ok($pending, 201)]);
$client->createTerminalPayment($noReference + ['extraField' => 'x']);
check('no reference sends none, and another key is sent as it is',
    (string) $client->sent[0]['payload'], '{"tid":"T0001234","amount":10100,"currency":"EUR","extraField":"x"}');

foreach ([
    'no key' => ['idempotencyKey' => null],
    'empty tid' => ['tid' => ''],
    'long tid' => ['tid' => str_repeat('T', 51)],
    'zero amount' => ['amount' => 0],
    'float amount' => ['amount' => 10.5],
    'lowercase currency' => ['currency' => 'eur'],
    'long reference' => ['reference' => str_repeat('r', 65)],
] as $name => $change) {
    $client = wire([ok($pending, 201)]);
    $bad = array_merge($createParams, $change);
    check("create refuses $name before it sends",
        classOf(caught(static function () use ($client, $bad): void { $client->createTerminalPayment($bad); })) . ' ' . count($client->sent),
        'InvalidArgumentException 0');
}

// --- retries ---------------------------------------------------------------------------
$client = wire([noAnswer(), refused(503, 'SERVICE_UNAVAILABLE'), ok($pending, 201)]);
$retried = $client->createTerminalPayment($createParams);
check('a create is sent again after no answer and after a 503 SERVICE_UNAVAILABLE', count($client->sent) . ' ' . $retried['id'], '3 ' . PAYMENT_ID);
check('every attempt carries the same key and body', (string) count(array_unique(array_map(static function (array $a): string {
    return $a['headers']['Idempotency-Key'] . '|' . $a['payload'];
}, $client->sent))), '1');

$client = wire([refused(503, 'IDENTITY_UNAVAILABLE')]);
$e = caught(static function () use ($client, $createParams): void { $client->createTerminalPayment($createParams); });
check('503 IDENTITY_UNAVAILABLE is a TerminalPaymentException sent once',
    classOf($e) . ' ' . count($client->sent) . ' ' . ($e instanceof ApiException ? $e->getErrorCode() : ''),
    TerminalPaymentException::class . ' 1 IDENTITY_UNAVAILABLE');

$client = wire([refused(409, 'TERMINAL_BUSY', 'Another request is on this terminal.')]);
$e = caught(static function () use ($client, $createParams): void { $client->createTerminalPayment($createParams); });
check('409 TERMINAL_BUSY surfaces with its code, retryable, sent once',
    classOf($e) . ' ' . count($client->sent) . ' ' . $e->getErrorCode() . ' ' . $e->getHttpStatus() . ' ' . var_export($e->isRetryable(), true),
    TerminalPaymentException::class . ' 1 TERMINAL_BUSY 409 true');
check('the busy message is the gateway message', $e->getMessage(), 'Another request is on this terminal.');
check('it is still an ApiException', $e instanceof ApiException ? 'yes' : 'no', 'yes');

// Every outcome of the contract, in the class the README promises.
foreach ($contract['outcomes'] as $outcome) {
    $client = wire([refused($outcome['httpStatus'], $outcome['code'])], ['maxRetries' => 1], true);
    $e = caught(static function () use ($client, $createParams): void { $client->createTerminalPayment($createParams); });
    $label = $outcome['code'] . ' (' . $outcome['httpStatus'] . ')';
    if ($outcome['httpStatus'] === 403) {
        check("$label is an AuthenticationException", classOf($e) . ' ' . $e->getErrorCode() . ' ' . count($client->sent),
            AuthenticationException::class . ' ' . $outcome['code'] . ' 1');
    } elseif ($outcome['code'] === 'SERVICE_UNAVAILABLE') {
        check("$label is a TransportException, retried with the same key", classOf($e) . ' ' . $e->getErrorCode() . ' ' . count($client->sent),
            TransportException::class . ' ' . $outcome['code'] . ' 2');
    } else {
        check("$label is a TerminalPaymentException, retry flag as in the contract",
            classOf($e) . ' ' . $e->getErrorCode() . ' ' . $e->getHttpStatus() . ' ' . var_export($e->isRetryable(), true) . ' ' . count($client->sent),
            TerminalPaymentException::class . ' ' . $outcome['code'] . ' ' . $outcome['httpStatus'] . ' ' . var_export($outcome['retry'], true)
            . ' 1');
        check("$label retryWithNewKey as in the contract", var_export($e->retryWithNewKey(), true), var_export($outcome['retryWithNewKey'] ?? false, true));
    }
}

// cancelReason: typed on a cancelled payment, on the create replay and on a read; null without it.
$cancelled = ['status' => 'cancelled', 'cancelReason' => 'TERMINAL_PAYMENT_DEVICE_OFFLINE'] + $pending;
$client = wire([ok($cancelled), ok($cancelled), ok($pending)]);
$replay = $client->createTerminalPayment($createParams);
$read = $client->getTerminalPayment(PAYMENT_ID);
check('a cancelled create replay and a read expose cancelReason',
    $replay['status'] . ' ' . $replay['cancelReason'] . ' ' . $read['cancelReason'],
    'cancelled TERMINAL_PAYMENT_DEVICE_OFFLINE TERMINAL_PAYMENT_DEVICE_OFFLINE');
check('a payment without cancelReason reads null', var_export($client->getTerminalPayment(PAYMENT_ID)['cancelReason'], true), 'NULL');
$client = wire([ok(['cancelReason' => 7] + $cancelled), ok(['cancelReason' => 'SOMETHING_NEW'] + $cancelled)]);
check('an unexpected cancelReason never fails: a non-string is null, a new code is kept',
    var_export($client->getTerminalPayment(PAYMENT_ID)['cancelReason'], true) . ' ' . $client->getTerminalPayment(PAYMENT_ID)['cancelReason'],
    'NULL SOMETHING_NEW');

$client = wire([refused(403, 'TERMINAL_PAYMENTS_NOT_ENABLED')]);
$e = caught(static function () use ($client, $createParams): void { $client->createTerminalPayment($createParams); });
check('403 TERMINAL_PAYMENTS_NOT_ENABLED says where to switch it on',
    preg_match('/location/', $e->getMessage()) === 1 ? 'names the location' : $e->getMessage(), 'names the location');

$client = wire([answer(404, (string) json_encode(['success' => false, 'error' => ['message' => 'Not found']]))]);
check('a plain 404 with no code stays the generic ApiException',
    classOf(caught(static function () use ($client, $createParams): void { $client->createTerminalPayment($createParams); })), ApiException::class);

// --- read ------------------------------------------------------------------------------
$path = $contract['createPath'] . '/' . PAYMENT_ID;
check('the contract read template builds the path', str_replace('{id}', PAYMENT_ID, $contract['statusPathTemplate']), $path);

$client = wire([ok(['status' => 'claimed'] + $pending), ok($pending)]);
$read = $client->getTerminalPayment(strtoupper(PAYMENT_ID), ['waitSeconds' => 25]);
$client->getTerminalPayment(PAYMENT_ID);
$sent = $client->sent[0];
check('read puts waitSeconds in the query', $sent['method'] . ' ' . $sent['url'],
    'GET ' . DominaiteClient::SANDBOX_BASE_URL . $path . '?waitSeconds=25');
check('read without waitSeconds has no query', $client->sent[1]['url'], DominaiteClient::SANDBOX_BASE_URL . $path);
check('read signs the lowercase path without the query, an empty key and an empty body',
    $sent['headers']['X-Signature'] ?? '',
    DominaiteClient::signRequest(SECRET, $sent['headers']['X-Timestamp'], 'GET', $path, '', ''));
check('read sends no Idempotency-Key header', array_key_exists('Idempotency-Key', $sent['headers']) ? 'sent' : 'none', 'none');
check('read returns the status', $read['status'], 'claimed');

$client = wire([ok($pending)]);
foreach ([26, -1, '5', 1.5] as $bad) {
    check('waitSeconds ' . json_encode($bad) . ' is refused before it sends',
        classOf(caught(static function () use ($client, $bad): void { $client->getTerminalPayment(PAYMENT_ID, ['waitSeconds' => $bad]); })),
        'InvalidArgumentException');
}
check('an id that is not a UUID is refused',
    classOf(caught(static function () use ($client): void { $client->getTerminalPayment('not-a-uuid'); })), 'InvalidArgumentException');
check('an unknown read option is refused',
    classOf(caught(static function () use ($client): void { $client->getTerminalPayment(PAYMENT_ID, ['wait' => 5]); })), 'InvalidArgumentException');
check('nothing was sent for them', (string) count($client->sent), '0');
$client->getTerminalPayment(PAYMENT_ID, ['waitSeconds' => 0]);
check('waitSeconds 0 is allowed and sent', substr($client->sent[0]['url'], -14), '?waitSeconds=0');

$withTransaction = ['status' => 'approved', 'result' => [], 'transaction' => ['id' => 'txn-1', 'status' => 'succeeded', 'linkedAt' => '2026-12-01T10:00:09Z']] + $pending;
$client = wire([ok($withTransaction)]);
$read = $client->getTerminalPayment(PAYMENT_ID);
check('a read carries the linked transaction and an empty result stays an empty array',
    $read['transaction']['id'] . ' ' . json_encode($read['result']), 'txn-1 []');

check('transaction.status is the payment record status, passed on as sent', $read['transaction']['status'], 'succeeded');

$client = wire([refused(404, 'TERMINAL_PAYMENT_NOT_FOUND')]);
$e = caught(static function () use ($client): void { $client->getTerminalPayment(PAYMENT_ID); });
check('a missing payment on a read is a TerminalPaymentException, not retryable',
    classOf($e) . ' ' . $e->getErrorCode() . ' ' . var_export($e->isRetryable(), true), TerminalPaymentException::class . ' TERMINAL_PAYMENT_NOT_FOUND false');

// The long poll is not cut by a small client timeout; a plain read still uses it.
$client = wire([ok($pending), ok($pending), ok($pending)], ['timeout' => 2]);
$client->getTerminalPayment(PAYMENT_ID, ['waitSeconds' => 25]);
$client->getTerminalPayment(PAYMENT_ID);
$client->getTerminalPayment(PAYMENT_ID, ['waitSeconds' => 0]);
check('a long poll gets waitSeconds + 10 s, a plain read the client timeout, and the override ends with the call',
    json_encode(array_column($client->sent, 'timeoutMs')), '[35000,2000,10000]');
$client = wire([noAnswer(), refused(503, 'SERVICE_UNAVAILABLE'), ok($pending)], ['timeout' => 2]);
$client->getTerminalPayment(PAYMENT_ID, ['waitSeconds' => 25]);
check('a retried long poll attempt keeps the larger timeout on every attempt',
    json_encode(array_column($client->sent, 'timeoutMs')), '[35000,35000,35000]');
$client = wire([refused(409, 'TERMINAL_PAYMENT_NOT_FOUND'), ok($pending)], ['timeout' => 2]);
caught(static function () use ($client): void { $client->getTerminalPayment(PAYMENT_ID, ['waitSeconds' => 5]); });
$client->getTerminalPayment(PAYMENT_ID);
check('the override ends when a long poll throws', json_encode(array_column($client->sent, 'timeoutMs')), '[15000,2000]');
$client = wire([ok($pending)], ['timeout' => 60]);
$client->getTerminalPayment(PAYMENT_ID, ['waitSeconds' => 25]);
check('a client timeout above waitSeconds + 10 s is kept', (string) $client->sent[0]['timeoutMs'], '60000');

// --- malformed and open answers -----------------------------------------------------------
$noStatus = $pending;
unset($noStatus['status']);
$noId = $pending;
unset($noId['id']);
foreach (['no status' => $noStatus, 'no id' => $noId, 'status not a string' => ['status' => 7] + $pending] as $name => $data) {
    $client = wire([ok($data)]);
    $e = caught(static function () use ($client): void { $client->getTerminalPayment(PAYMENT_ID); });
    check("a 2xx with $name is an ApiException UNEXPECTED_RESPONSE",
        classOf($e) . ' ' . ($e instanceof ApiException ? $e->getErrorCode() : ''), ApiException::class . ' UNEXPECTED_RESPONSE');
    $client = wire([ok($data)]);
    check("the wait helper treats $name the same way",
        classOf(caught(static function () use ($client): void { $client->waitForTerminalPayment(PAYMENT_ID); })), ApiException::class);
}

$future = ['status' => 'on_hold', 'futureField' => ['nested' => true], 'result' => ['resultCode' => '00', 'futureMember' => 1]] + $pending;
$client = wire([ok($future, 201), ok($future), ok($future), ok(['status' => 'approved'] + $future)]);
$created = $client->createTerminalPayment($createParams);
check('an unrecognised status comes back as sent', $created['status'], 'on_hold');
check('unknown fields survive', json_encode([$created['futureField'], $created['result']['futureMember']]), '[{"nested":true},1]');
check('an unrecognised status is not in the final list', in_array('on_hold', DominaiteClient::TERMINAL_PAYMENT_FINAL_STATUSES, true) ? 'final' : 'open', 'open');
$client->getTerminalPayment(PAYMENT_ID);
$waited = $client->waitForTerminalPayment(PAYMENT_ID);
check('the wait goes on past an unrecognised status', $waited['status'] . ' ' . count($client->sent), 'approved 4');

// --- wait helper -------------------------------------------------------------------------
$client = wire([ok($pending), ok(['status' => 'claimed'] + $pending), ok(['status' => 'claimed'] + $pending), ok($withTransaction)]);
$result = $client->waitForTerminalPayment(PAYMENT_ID);
check('the wait loops until the status is final', $result['status'] . ' ' . count($client->sent), 'approved 4');
check('every read is a 25 second long poll, signed on the path alone', json_encode(array_values(array_unique(array_map(static function (array $a): string {
    return $a['url'];
}, $client->sent)))), json_encode([DominaiteClient::SANDBOX_BASE_URL . $path . '?waitSeconds=25']));
check('the linked transaction comes back', $result['transaction']['id'], 'txn-1');

foreach ($contract['finalStatuses'] as $status) {
    $client = wire([ok(['status' => 'claimed'] + $pending), ok(['status' => $status, 'result' => []] + $pending)]);
    $result = $client->waitForTerminalPayment(PAYMENT_ID);
    check("the wait returns on $status without an exception", $result['status'] . ' ' . count($client->sent), "$status 2");
}

// A read that returns at once without a final status is followed by a pause of up to 1 s.
$client = wire([ok(['status' => 'claimed'] + $pending), ok(['status' => 'approved'] + $pending)]);
$client->attemptMs = 100;
$client->waitForTerminalPayment(PAYMENT_ID);
check('a quick read without a final status is followed by one pause of at most 1 s', json_encode($client->slept), '[1000]');
$client = wire([ok(['status' => 'claimed'] + $pending), ok(['status' => 'approved'] + $pending)]);
$client->attemptMs = 25000;
$client->waitForTerminalPayment(PAYMENT_ID);
check('a read that took its time needs no pause', json_encode($client->slept), '[]');

// The overall limit: checked between reads, the last payment read comes back.
$client = wire([ok(['status' => 'claimed'] + $pending)], [], true);
$client->attemptMs = 10;
$result = $client->waitForTerminalPayment(PAYMENT_ID, ['giveUpAfterMs' => 100]);
check('the wait stops at its limit and returns the last payment, not final', $result['status'] . ' ' . count($client->sent), 'claimed 2');
check('a poll never holds longer than the time that is left',
    implode(',', array_map(static function (array $a): string { return substr($a['url'], -14); }, $client->sent)), '?waitSeconds=1,?waitSeconds=0');
$client = wire([ok(['status' => 'claimed'] + $pending)], [], true);
$result = $client->waitForTerminalPayment(PAYMENT_ID, ['giveUpAfterMs' => 0]);
check('a limit of 0 reads once', $result['status'] . ' ' . count($client->sent) . ' ' . substr($client->sent[0]['url'], -14), 'claimed 1 ?waitSeconds=0');

// One read can run past the limit: the limit is checked between reads.
$client = wire([ok(['status' => 'claimed'] + $pending)], [], true);
$client->attemptMs = 25000;
$client->waitForTerminalPayment(PAYMENT_ID, ['giveUpAfterMs' => 5000]);
check('one read can run past the limit, and then it stops', (string) count($client->sent), '1');

$client = wire([ok($pending), ok(['status' => 'approved'] + $pending)]);
$client->waitForTerminalPayment(PAYMENT_ID);
check('the default limit leaves room for a full long poll', substr($client->sent[0]['url'], -15), '?waitSeconds=25');
check('and sits above the claim plus result windows', ($contract['claimWindowSeconds'] + $contract['resultWindowSeconds'] < 400) ? 'above' : 'below', 'above');

foreach ([-1, 'x', NAN, INF] as $bad) {
    $client = wire([ok($pending)]);
    check('giveUpAfterMs ' . json_encode(is_float($bad) ? (string) $bad : $bad) . ' is refused',
        classOf(caught(static function () use ($client, $bad): void { $client->waitForTerminalPayment(PAYMENT_ID, ['giveUpAfterMs' => $bad]); })) . ' ' . count($client->sent),
        'InvalidArgumentException 0');
}

// A read that fails in the middle propagates its error.
$client = wire([ok(['status' => 'claimed'] + $pending), refused(404, 'TERMINAL_PAYMENT_NOT_FOUND')]);
check('an error in the middle of the wait propagates',
    classOf(caught(static function () use ($client): void { $client->waitForTerminalPayment(PAYMENT_ID); })), TerminalPaymentException::class);
$client = wire([ok(['status' => 'claimed'] + $pending), noAnswer(), noAnswer(), noAnswer()]);
check('a transport failure after the client retries propagates',
    classOf(caught(static function () use ($client): void { $client->waitForTerminalPayment(PAYMENT_ID); })), TransportException::class);

// --- constants ---------------------------------------------------------------------------
check('the statuses are the contract statuses, in order',
    json_encode(DominaiteClient::TERMINAL_PAYMENT_STATUSES), json_encode(array_column($contract['statuses'], 'value')));
check('the final statuses are the contract final statuses, in order',
    json_encode(DominaiteClient::TERMINAL_PAYMENT_FINAL_STATUSES), json_encode($contract['finalStatuses']));
check('the error codes are the contract outcome codes, in order',
    json_encode(DominaiteClient::TERMINAL_PAYMENT_ERROR_CODES), json_encode(array_column($contract['outcomes'], 'code')));
check('every final status is a status',
    json_encode(array_values(array_diff(DominaiteClient::TERMINAL_PAYMENT_FINAL_STATUSES, DominaiteClient::TERMINAL_PAYMENT_STATUSES))), '[]');
check('the max wait is the contract max wait',
    (string) (new ReflectionClassConstant(DominaiteClient::class, 'TERMINAL_PAYMENT_MAX_WAIT_SECONDS'))->getValue(), (string) $contract['maxWaitSeconds']);

// The online lists are untouched, and cancelled is in both lists with another meaning.
check('the online status list is unchanged', json_encode(DominaiteClient::STATUS_VOCABULARY),
    '["pending","processing","succeeded","failed","refunded","partially_refunded","cancelled","disputed","requires_capture","abandoned"]');
check('the online terminal list is unchanged', json_encode(DominaiteClient::TERMINAL_STATUSES),
    '["succeeded","failed","cancelled","abandoned","refunded","partially_refunded"]');
check('no terminal payment status was added to the online helpers',
    json_encode(array_map(static function (string $s): bool {
        return DominaiteClient::isTerminal($s) || DominaiteClient::isPaid($s);
    }, ['claimed', 'approved', 'declined', 'unknown', 'expired'])), '[false,false,false,false,false]');
check('cancelled is final in both lists', json_encode([
    in_array('cancelled', DominaiteClient::TERMINAL_PAYMENT_FINAL_STATUSES, true), DominaiteClient::isTerminal('cancelled')]), '[true,true]');
check('the refund error list is unchanged', json_encode(DominaiteClient::REFUND_ERROR_CODES),
    '["PAYMENT_NOT_FOUND","REFUND_NOT_FOUND","PAYMENT_NOT_REFUNDABLE","REFUND_AMOUNT_EXCEEDED","IDEMPOTENCY_KEY_REUSED","DUPLICATE_REQUEST","IDEMPOTENCY_KEY_REQUIRED"]');

exit($failures === 0 ? 0 : 1);
