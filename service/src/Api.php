<?php

declare(strict_types=1);

namespace Daily\Service;

use Daily\Service\Subscription\Subscriptions;
use Daily\Shared\ApiError;
use Daily\Shared\Input;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;

final readonly class Api
{
    public function __construct(private Connection $db, private Subscriptions $subscriptions)
    {
    }

    public function handle(string $method, string $path, array $data): JsonResponse
    {
        if ($method === 'POST' && str_starts_with($path, '/webhooks/')) {
            Input::authenticate($data, false);
            Input::oneOf($data, 'version', ['1.0']);
            match ($path) {
                '/webhooks/subscription' => $this->notify($data),
                '/webhooks/sms/mo' => $this->mo($data),
                default => throw new ApiError('Unknown webhook', 404),
            };
            return new JsonResponse(['statusCode' => 'S1000', 'statusDetail' => 'Success']);
        }
        $phone = match ("$method $path") {
            'POST /subscriptions','GET /subscriptions','GET /billing/payments' => Input::phone(Input::text($data, 'msisdn')),
            default => throw new ApiError('Unknown route', 404),
        };
        if ($path === '/billing/payments') {
            return new JsonResponse($this->audit($phone, $data));
        }
        $created = $method === 'POST' && $this->subscriptions->register($phone);
        $row = $this->db->fetchAssociative('SELECT msisdn,status,changed_at,pending FROM subscribers WHERE msisdn=?', [$phone]);
        if (! $row) {
            throw new ApiError('Unknown subscriber', 404);
        }
        return new JsonResponse($row, $created ? 201 : 200);
    }

    private function notify(array $data): void
    {
        Input::text($data, 'frequency');
        $this->subscriptions->notify(Input::address($data), Input::oneOf($data, 'status', ['REGISTERED', 'UNREGISTERED', 'PENDING', 'CHARGE']), Input::timestamp($data));
    }

    private function mo(array $data): void
    {
        Input::oneOf($data, 'encoding', ['0']);
        $address = Input::address($data, 'sourceAddress');
        if (strtoupper(trim(Input::text($data, 'message'))) === 'STOP') {
            $this->subscriptions->stop($address);
        }
    }

    private function audit(string $phone, array $data): array
    {
        $date = $data['date'] ?? gmdate('Y-m-d');
        if (!is_string($date) || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            throw new ApiError('Invalid date', 422);
        }
        // Один SQL-запрос читает платёж и его попытки из одного снимка БД, даже если биллинг сейчас обновляет их.
        $payment = $this->db->fetchAssociative(<<<'SQL'
            SELECT p.billing_date, p.amount, p.currency, p.status, p.external_key AS "externalTrxId",
                   p.reference_id AS "referenceId", p.next_attempt_at,
                   (SELECT json_agg(json_build_object(
                       'sequence', a.sequence, 'code', a.code, 'started_at', a.started_at,
                       'finished_at', a.finished_at, 'externalTrxId', a.external_key, 'referenceId', a.reference_id
                   ) ORDER BY a.sequence) FROM payment_attempts a WHERE a.payment_id=p.id) AS attempts
            FROM payments p JOIN subscribers s ON s.id=p.subscriber_id
            WHERE s.msisdn=? AND p.billing_date=?
            SQL, [$phone, $date]);
        if (!$payment) {
            return [];
        }
        $payment['attempts'] = json_decode($payment['attempts'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        return [$payment];
    }
}
