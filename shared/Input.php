<?php

declare(strict_types=1);

namespace Daily\Shared;

use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Validation;

final class Input
{
    public static function text(array $data, string $key, int $max = 256): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value) || trim($value) === '' || strlen($value) > $max || str_contains($value, "\0")) {
            throw new ApiError("Invalid $key", 422);
        }
        return $value;
    }

    public static function phone(string $value): string
    {
        if (! preg_match('/^tel:[0-9]+$/D', $value)) {
            throw new ApiError('Invalid MSISDN', 422);
        }
        return $value;
    }

    public static function address(array $data, string $key = 'subscriberId'): string
    {
        $value = self::text($data, $key);
        return str_starts_with($value, 'tel:') ? self::phone($value) : $value;
    }

    public static function amount(array $data): string
    {
        $s = self::text($data, 'amount', 13);
        $constraint = new Regex(pattern: '/^(0|[1-9][0-9]{0,9})\.[0-9]{2}$/D');
        if (count(Validation::createValidator()->validate($s, $constraint)) || $s === '0.00') {
            throw new ApiError('Invalid amount', 422);
        }
        return $s;
    }

    public static function oneOf(array $data, string $key, array $values): string
    {
        $value = self::text($data, $key);
        if (! in_array($value, $values, true)) {
            throw new ApiError("Invalid $key", 422);
        }
        return $value;
    }

    public static function timestamp(array $data): string
    {
        $value = self::text($data, 'timeStamp');
        if (! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)$/D', $value)) {
            throw new ApiError('Invalid timeStamp', 422);
        }
        try {
            $date = new \DateTimeImmutable($value);
            if (\DateTimeImmutable::getLastErrors() !== false) {
                throw new \Exception();
            }
            return $date->format('Y-m-d H:i:s.uP');
        } catch (\Exception) {
            throw new ApiError('Invalid timeStamp', 422);
        }
    }

    public static function authenticate(array $data, bool $password): void
    {
        foreach ($password ? ['applicationId' => 'application', 'password' => 'password'] : ['applicationId' => 'application'] as $field => $file) {
            if (! hash_equals(Runtime::secret($file), self::text($data, $field))) {
                throw new ApiError('Invalid credentials', 403);
            }
        }
    }
}
