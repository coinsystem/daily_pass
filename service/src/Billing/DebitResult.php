<?php

declare(strict_types=1);

namespace Daily\Service\Billing;

/** Оплату подтверждает S1000 с ключом исходного платежа и непустым referenceId. */
final readonly class DebitResult
{
    private function __construct(public string $code, public ?string $referenceId = null)
    {
    }

    public static function fromReply(array $reply, string $expectedKey): self
    {
        $code = $reply['statusCode'] ?? null;
        if (!is_string($code) || (isset($reply['externalTrxId']) && $reply['externalTrxId'] !== $expectedKey)) {
            return new self('INVALID');
        }
        if ($code !== 'S1000') {
            return new self($code);
        }
        $reference = $reply['referenceId'] ?? null;
        if (($reply['externalTrxId'] ?? null) !== $expectedKey || !is_string($reference) || trim($reference) === '') {
            return new self('INVALID');
        }
        return new self($code, $reference);
    }
}
