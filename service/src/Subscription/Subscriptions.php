<?php

declare(strict_types=1);

namespace Daily\Service\Subscription;

use Daily\Service\Platform\Carrier;
use Daily\Service\Sms\Outbox;
use Daily\Shared\ApiError;
use Daily\Shared\Input;
use Doctrine\DBAL\Connection;

final readonly class Subscriptions
{
    public function __construct(private Connection $db, private SubscriberLock $lock, private Carrier $carrier, private Outbox $sms)
    {
    }

    private function identify(string $address): ?int
    {
        $id = $this->db->fetchOne('SELECT id FROM subscribers WHERE platform_id=? OR msisdn=?', [$address, $address]);
        if ($id !== false) {
            return (int)$id;
        }
        if (! str_starts_with($address, 'tel:')) {
            return null;
        }
        Input::phone($address);
        $this->db->executeStatement('INSERT INTO subscribers(msisdn,platform_id) VALUES (?,?) ON CONFLICT DO NOTHING', [$address, $address]);
        return (int)$this->db->fetchOne('SELECT id FROM subscribers WHERE msisdn=?', [$address]);
    }

    public function register(string $phone): bool
    {
        $id = $this->identify($phone);
        $changed = $this->lock->run($id, function ($subscriber) {
            if ($subscriber['status'] === 'ACTIVE') {
                return false;
            }
            $this->db->executeStatement("UPDATE subscribers SET pending='REGISTER', stopped=false WHERE id=?", [$subscriber['id']]);
            $this->carrier->subscription($subscriber['platform_id'], true);
            $this->db->transactional(fn () => $this->transition($subscriber, 'ACTIVE'));
            return true;
        });
        $this->sms->drain();
        return $changed;
    }

    public function stop(string $address): void
    {
        $id = $this->identify($address);
        if ($id === null) {
            throw new ApiError('Unknown subscriber address', 404);
        }
        $this->lock->run($id, function ($subscriber) {
            if ($subscriber['stopped'] && ! $subscriber['pending']) {
                return;
            }
            $this->db->transactional(function () use ($subscriber) {
                // Сначала запрещаем списания в БД. Даже если оператор недоступен, следующий проход увидит отключение.
                $this->transition($subscriber, 'INACTIVE');
                $this->db->executeStatement("UPDATE subscribers SET stopped=true,pending='UNREGISTER' WHERE id=?", [$subscriber['id']]);
                $this->cancelPayments($subscriber['id']);
            });
            $this->finishStop($subscriber);
        });
        $this->sms->drain();
    }

    public function retryStops(): void
    {
        foreach ($this->db->fetchFirstColumn("SELECT id FROM subscribers WHERE pending='UNREGISTER'") as $id) {
            $this->lock->run((int)$id, function ($subscriber) {
                if ($subscriber['pending'] === 'UNREGISTER') {
                    try {
                        $this->finishStop($subscriber);
                    } catch (ApiError) {
                        // Подписка уже отключена локально. Следующий проход повторит запрос оператору.
                    }
                }
            });
        }
    }

    private function finishStop(array $subscriber): void
    {
        $this->carrier->subscription($subscriber['platform_id'], false);
        $this->db->executeStatement('UPDATE subscribers SET pending=NULL WHERE id=?', [$subscriber['id']]);
    }

    private function cancelPayments(int $id): void
    {
        $this->db->executeStatement("UPDATE payments SET status=CASE WHEN uncertain OR status='STARTED' THEN 'REVIEW' ELSE 'UNPAID' END,next_attempt_at=NULL WHERE subscriber_id=? AND status IN ('STARTED','RETRY_WAIT')", [$id]);
    }

    public function notify(string $address, string $kind, string $eventTime): void
    {
        $id = $this->identify($address);
        $apply = function (?array $subscriber) use ($address, $kind, $eventTime) {
            $this->db->transactional(function () use ($subscriber, $address, $kind, $eventTime) {
                $event = $this->db->fetchOne('INSERT INTO subscription_events(platform_id,kind,event_at) VALUES (?,?,?) ON CONFLICT DO NOTHING RETURNING id', [$address, $kind, $eventTime]);
                if (! $event || ! $subscriber || ! in_array($kind, ['REGISTERED', 'UNREGISTERED'], true)) {
                    return;
                }
                // Сравниваем время события с последним изменением. При равных метках приоритет у отключения.
                $order = $this->db->fetchOne('SELECT CASE WHEN ?::timestamptz < greatest(changed_at,last_event_at) THEN -1 WHEN ?::timestamptz = greatest(changed_at,last_event_at) THEN 0 ELSE 1 END FROM subscribers WHERE id=?', [$eventTime, $eventTime, $subscriber['id']]);
                if ($order < 0 || ($order == 0 && $kind === 'REGISTERED' && $subscriber['status'] === 'INACTIVE')) {
                    return;
                }
                $this->db->executeStatement('UPDATE subscribers SET last_event_at=? WHERE id=?', [$eventTime, $subscriber['id']]);
                if ($kind === 'REGISTERED' && ($subscriber['stopped'] || ($subscriber['status'] === 'SUSPENDED' && $subscriber['pending'] !== 'REGISTER'))) {
                    return;
                }
                $this->transition($subscriber, $kind === 'REGISTERED' ? 'ACTIVE' : 'INACTIVE', $eventTime);
                if ($kind === 'UNREGISTERED') {
                    $this->cancelPayments($subscriber['id']);
                }
                $this->db->update('subscription_events', ['outcome' => 'APPLIED'], ['id' => $event]);
            });
        };
        if ($id === null) {
            $apply(null);
        } else {
            $this->lock->run($id, $apply);
        }
        $this->sms->drain();
    }

    private function transition(array $subscriber, string $status, ?string $time = null): void
    {
        if ($subscriber['status'] !== $status) {
            $revision = $this->db->fetchOne('UPDATE subscribers SET status=?,revision=revision+1,changed_at=COALESCE(?::timestamptz,now()),pending=NULL WHERE id=? RETURNING revision', [$status, $time, $subscriber['id']]);
            $message = $status === 'ACTIVE' ? 'Добро пожаловать в Daily Pass!' : 'Подписка Daily Pass отключена.';
            $this->sms->enqueue('subscription/'.$subscriber['id'].'/'.$revision, $subscriber['msisdn'], $message);
        } else {
            $this->db->executeStatement('UPDATE subscribers SET pending=NULL WHERE id=?', [$subscriber['id']]);
        }
    }
}
