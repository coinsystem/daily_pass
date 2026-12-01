<?php

namespace Daily\Service\Billing;

interface DebitGateway
{
    public function debit(array $payment, string $address): array;
}
