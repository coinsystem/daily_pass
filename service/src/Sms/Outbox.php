<?php

declare(strict_types=1);

namespace Daily\Service\Sms;

use Daily\Service\Platform\Carrier;
use Daily\Shared\ApiError;
use Doctrine\DBAL\Connection;

final readonly class Outbox
{
    public function __construct(private Connection $db, private Carrier $carrier)
    {
    }

    public function enqueue(string $cause, string $address, string $message): void
    {
        $this->db->executeStatement('INSERT INTO sms_outbox(cause,address,message) VALUES (?,?,?) ON CONFLICT(cause) DO NOTHING', [$cause, $address, $message]);
    }

    public function drain(): void
    {
        // При потере ответа SMS могла дойти. У оператора нет ключа для повтора MT, поэтому нужна сверка.
        $this->db->executeStatement("UPDATE sms_outbox SET state='REVIEW' WHERE state='SENDING' AND started_at < now()-interval '2 minutes'");
        // Каждый отправитель забирает одну свободную запись. SKIP LOCKED позволяет другим обрабатывать следующие SMS.
        while ($row = $this->db->fetchAssociative(<<<'SQL'
            UPDATE sms_outbox SET state='SENDING', started_at=now()
            WHERE id=(SELECT id FROM sms_outbox WHERE state='PENDING' ORDER BY id FOR UPDATE SKIP LOCKED LIMIT 1)
            RETURNING id,address,message
            SQL)) {
            try {
                $this->carrier->sms($row['address'], $row['message']);
                $state = 'SENT';
            } catch (ApiError) {
                $state = 'REVIEW';
            }
            $this->db->executeStatement('UPDATE sms_outbox SET state=?,completed_at=now() WHERE id=?', [$state, $row['id']]);
        }
    }
}
