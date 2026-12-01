<?php

declare(strict_types=1);

namespace Daily\Service\Billing;

use Daily\Shared\Input;
use Symfony\Component\Yaml\Yaml;

final readonly class RetryPolicy
{
    public function __construct(
        public int $maxAttempts,
        public array $fundsMinutes,
        public array $technicalMinutes,
        public string $amount,
        public string $currency,
        public \DateTimeZone $timezone
    ) {
    }

    public static function fromFile(string $file): self
    {
        $p = Yaml::parseFile($file)['parameters'];
        return new self(
            $p['billing.max_attempts_per_payment'],
            $p['billing.insufficient_funds_retry_minutes'],
            $p['billing.technical_retry_minutes'],
            Input::amount(['amount' => $p['billing.amount']]),
            $p['billing.currency'],
            new \DateTimeZone($p['billing.timezone'])
        );
    }

    public function next(\DateTimeImmutable $now, int $sequence, string $code): \DateTimeImmutable
    {
        $intervals = $code === 'E1326' ? $this->fundsMinutes : $this->technicalMinutes;
        $minutes = $intervals[min($sequence - 1, count($intervals) - 1)];
        return $now->modify("+$minutes minutes");
    }
}
