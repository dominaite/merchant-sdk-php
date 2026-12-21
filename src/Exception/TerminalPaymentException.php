<?php

declare(strict_types=1);

namespace Dominaite\Exception;

/**
 * A terminal payment route answered createTerminalPayment(), getTerminalPayment() or
 * waitForTerminalPayment() with one of the terminal payment error codes
 * (DominaiteClient::TERMINAL_PAYMENT_ERROR_CODES) instead of a payment. Branch on
 * getErrorCode():
 * - TERMINAL_BUSY (409, retryable): another request on this terminal is pending or claimed.
 *   Nothing was created. Read your own earlier attempt instead of sending again, or retry
 *   with the SAME key once the other request ended, for at most 390 seconds.
 * - TERMINAL_NOT_FOUND (404), TERMINAL_NOT_IN_POS_MODE (409),
 *   TERMINAL_PAYMENT_CURRENCY_MISMATCH (422), INVALID_CURRENCY (400): fix the request.
 *   Nothing was created.
 * - TERMINAL_PAYMENT_NO_DEVICE (no POS app activated), TERMINAL_PAYMENT_MULTIPLE_DEVICES (more
 *   than one), TERMINAL_PAYMENT_DEVICE_OFFLINE (409; the app showed no sign of life for 2
 *   minutes, so wake the terminal if it only slept and retry at once with a NEW key) and
 *   IDENTITY_UNAVAILABLE (503; the terminal could not be reached on our side): the request was
 *   created and at once cancelled. The same key answers that cancelled request. Fix the
 *   cause, then use a NEW key. The client does not retry IDENTITY_UNAVAILABLE.
 * - IDEMPOTENCY_KEY_REUSED (422): the key was first used for another tid, amount, currency
 *   or reference. IDEMPOTENCY_KEY_REQUIRED (400): the key was missing or too long.
 * - TERMINAL_PAYMENT_NOT_FOUND (404, read): no request with this id under your account.
 *
 * Three codes of the list never arrive here. The 403 codes INSUFFICIENT_SCOPE and
 * TERMINAL_PAYMENTS_NOT_ENABLED are an AuthenticationException, as on every route. A 503
 * SERVICE_UNAVAILABLE is a TransportException that the client already retried with the
 * same key. While terminal payments are off for the platform, the create answers a plain
 * ApiException with HTTP 404 and no code.
 *
 * Extends ApiException, so an existing `catch (ApiException $e)` still catches it.
 */
class TerminalPaymentException extends ApiException
{
    /** The codes where the same request can succeed later: TERMINAL_BUSY, with the SAME key. */
    private const RETRYABLE_CODES = ['TERMINAL_BUSY'];

    /** The codes of a cancelled request where the cause may be gone within seconds: try again with a NEW key. */
    private const RETRY_WITH_NEW_KEY_CODES = ['TERMINAL_PAYMENT_DEVICE_OFFLINE', 'IDENTITY_UNAVAILABLE'];

    /** @param array<string,mixed> $result The full envelope. */
    public function __construct(int $httpStatus, string $message, string $errorCode, array $result = [], ?string $requestId = null)
    {
        parent::__construct($httpStatus, $message, $errorCode, $result, $requestId);
    }

    /**
     * True for TERMINAL_BUSY: retry the create with the SAME key once the other request on
     * the terminal ended, for at most 390 seconds. False for every other code.
     */
    public function isRetryable(): bool
    {
        return in_array($this->getErrorCode(), self::RETRYABLE_CODES, true);
    }

    /**
     * True for TERMINAL_PAYMENT_DEVICE_OFFLINE and IDENTITY_UNAVAILABLE: the request was
     * cancelled and the cause may be gone within seconds, so start again with a NEW
     * idempotency key. False for every other code. The same key answers the cancelled request.
     */
    public function retryWithNewKey(): bool
    {
        return in_array($this->getErrorCode(), self::RETRY_WITH_NEW_KEY_CODES, true);
    }
}
