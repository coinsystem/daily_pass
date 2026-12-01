<?php

declare(strict_types=1);

namespace Daily\Service\Billing;

use Daily\Service\Sms\Outbox;
use Daily\Service\Subscription\SubscriberLock;
use Daily\Shared\ApiError;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

final readonly class Billing
{
    public function __construct(
        private Connection $db,
        private SubscriberLock $lock,
        private DebitGateway $carrier,
        private Outbox $sms,
        private ClockInterface $clock,
        private RetryPolicy $policy
    ) {
    }

    public function candidates(): array
    {
        $now = $this->clock->now()->setTimezone($this->policy->timezone);
        return $this->db->fetchFirstColumn(<<<'SQL'
            SELECT s.id FROM subscribers s LEFT JOIN payments p ON p.subscriber_id=s.id AND p.billing_date=?
            WHERE s.status='ACTIVE' AND (p.id IS NULL OR (p.status IN ('STARTED','RETRY_WAIT') AND p.next_attempt_at<=?))
               OR EXISTS (SELECT 1 FROM payments old WHERE old.subscriber_id=s.id AND old.billing_date<?
                          AND old.status IN ('STARTED','RETRY_WAIT'))
            ORDER BY s.id
            SQL, [$now->format('Y-m-d'), $now->format(DATE_ATOM), $now->format('Y-m-d')]);
    }

    public function process(int $id): void
    {
        $this->lock->run($id, function ($subscriber) {
            $now = $this->clock->now()->setTimezone($this->policy->timezone);
            $day = $now->format('Y-m-d');
            $this->db->executeStatement("UPDATE payments SET status=CASE WHEN uncertain OR status='STARTED' THEN 'REVIEW' ELSE 'UNPAID' END,next_attempt_at=NULL WHERE subscriber_id=? AND billing_date<? AND status IN ('STARTED','RETRY_WAIT')", [$subscriber['id'], $day]);
            // После выборки кандидатов мог прийти STOP. Проверяем статус под той же блокировкой, что и при отключении.
            if ($subscriber['status'] !== 'ACTIVE' || $this->db->fetchOne('SELECT 1 FROM platform_limits WHERE pause_until>?', [$now->format(DATE_ATOM)])) {
                return;
            }
            // Фиксируем попытку до вызова оператора. После сбоя повтор возьмёт тот же externalTrxId.
            $payment = $this->db->transactional(fn () => $this->start($subscriber['id'], $day, $now));
            if (! $payment) {
                return;
            }
            try {
                $reply = $this->carrier->debit($payment, $subscriber['platform_id']);
            } catch (ApiError) {
                $reply = ['statusCode' => 'NO_RESPONSE'];
            }
            $this->db->transactional(fn () => $this->finish($subscriber, $payment, $reply));
        });
    }

    private function start(int $subscriber, string $day, \DateTimeImmutable $now): ?array
    {
        $this->db->executeStatement('INSERT INTO payments(subscriber_id,billing_date,amount,currency) VALUES (?,?,?,?) ON CONFLICT(subscriber_id,billing_date) DO NOTHING', [$subscriber, $day, $this->policy->amount, $this->policy->currency]);
        $payment = $this->db->fetchAssociative('SELECT * FROM payments WHERE subscriber_id=? AND billing_date=?', [$subscriber, $day]);
        if (! in_array($payment['status'], ['READY', 'STARTED', 'RETRY_WAIT'], true) ||
            ($payment['next_attempt_at'] && new \DateTimeImmutable($payment['next_attempt_at']) > $now)) {
            return null;
        }
        // Блокировка уже у нас. Оставшийся STARTED означает, что предыдущий процесс не сохранил результат.
        if ($payment['status'] === 'STARTED') {
            $payment['uncertain'] = true;
            $this->db->executeStatement("UPDATE payment_attempts SET code='INTERRUPTED',finished_at=? WHERE payment_id=? AND code='STARTED'", [$now->format(DATE_ATOM), $payment['id']]);
        }
        if ($payment['attempts'] >= $this->policy->maxAttempts) {
            $this->db->executeStatement("UPDATE payments SET status='REVIEW',uncertain=true,next_attempt_at=NULL WHERE id=?", [$payment['id']]);
            return null;
        }
        $payment['attempts']++;
        $this->db->executeStatement("UPDATE payments SET status='STARTED',attempts=?,uncertain=?,next_attempt_at=? WHERE id=?", [
            $payment['attempts'], $payment['uncertain'] ? 'true' : 'false', $this->policy->next($now, $payment['attempts'], 'NO_RESPONSE')->format(DATE_ATOM), $payment['id'],
        ]);
        $this->db->insert('payment_attempts', ['payment_id' => $payment['id'], 'sequence' => $payment['attempts'], 'external_key' => $payment['external_key'], 'started_at' => $now->format(DATE_ATOM)]);
        return $payment;
    }

    private function finish(array $subscriber, array $payment, array $reply): void
    {
        $now = $this->clock->now()->setTimezone($this->policy->timezone);
        $result = DebitResult::fromReply($reply, $payment['external_key']);
        $code = $result->code;
        $ref = $result->referenceId;
        $next = null;
        $uncertain = (bool)$payment['uncertain'];
        switch ($code) {
            case 'S1000':
                $status = 'PAID';
                $uncertain = false;
                // Квитанция и статус PAID сохраняются одной транзакцией. Отправить SMS можно после коммита.
                $this->sms->enqueue('payment/'.$payment['id'], $subscriber['msisdn'], "Оплата Daily Pass за {$payment['billing_date']}: {$payment['amount']} {$payment['currency']}. Подтверждение $ref.");
                break;
            case 'E1308':
                $status = $uncertain ? 'REVIEW' : 'FAILED';
                $this->db->executeStatement("UPDATE subscribers SET status='SUSPENDED',changed_at=now(),revision=revision+1 WHERE id=?", [$subscriber['id']]);
                break;
            case 'NO_RESPONSE':
            case 'E1326':
            case 'E1318':
                // Отказ в текущей попытке не проясняет, успел ли оператор списать деньги в предыдущей.
                $uncertain = $uncertain || $code === 'NO_RESPONSE';
                $due = $this->policy->next($now, $payment['attempts'], $code);
                if ($code === 'E1318') {
                    $this->db->executeStatement('UPDATE platform_limits SET pause_until=greatest(pause_until,?::timestamptz) WHERE id=1', [$due->format(DATE_ATOM)]);
                }
                $status = $uncertain ? 'REVIEW' : 'UNPAID';
                if ($payment['attempts'] < $this->policy->maxAttempts && $now->format('Y-m-d') === $payment['billing_date']) {
                    $next = $due->format(DATE_ATOM);
                    $status = 'RETRY_WAIT';
                }
                break;
            default:
                // E1337 сообщает о повторе запроса. Без подтверждения оператора исход платежа остаётся неизвестным.
                $status = 'REVIEW';
                $uncertain = true;
        }
        $this->db->executeStatement('UPDATE payment_attempts SET code=?,finished_at=?,reference_id=? WHERE payment_id=? AND sequence=?', [$code, $now->format(DATE_ATOM), $ref, $payment['id'], $payment['attempts']]);
        $this->db->executeStatement('UPDATE payments SET status=?,uncertain=?,reference_id=?,next_attempt_at=? WHERE id=?', [$status, $uncertain ? 'true' : 'false', $ref, $next, $payment['id']]);
    }
}
