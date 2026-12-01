<?php

declare(strict_types=1);

namespace Daily\Service\Subscription;

use Doctrine\DBAL\Connection;

final readonly class SubscriberLock
{
    public function __construct(private Connection $db)
    {
    }

    public function run(int $id, callable $operation): mixed
    {
        // Сессионная блокировка сохраняется между коммитами, пока сервис ждёт HTTP-ответ оператора.
        $this->db->fetchOne('SELECT pg_advisory_lock(?::bigint)', [$id]);
        try {
            return $operation($this->db->fetchAssociative('SELECT * FROM subscribers WHERE id=?', [$id]));
        } finally {
            $this->db->fetchOne('SELECT pg_advisory_unlock(?::bigint)', [$id]);
        }
    }
}
