<?php

declare(strict_types=1);

namespace DailyMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612020001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE subscribers (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
 msisdn text NOT NULL UNIQUE,
 platform_id text NOT NULL UNIQUE,
 status text NOT NULL DEFAULT 'INACTIVE' CHECK (status IN ('INACTIVE','ACTIVE','SUSPENDED')),
 revision integer NOT NULL DEFAULT 0,
 stopped boolean NOT NULL DEFAULT false,
 pending text CHECK (pending IN ('REGISTER','UNREGISTER')),
 changed_at timestamptz NOT NULL DEFAULT '-infinity',
 last_event_at timestamptz NOT NULL DEFAULT '-infinity'
)
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE subscription_events (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, platform_id text NOT NULL, kind text NOT NULL,
 event_at timestamptz NOT NULL, received_at timestamptz NOT NULL DEFAULT now(),
 outcome text NOT NULL DEFAULT 'IGNORED', UNIQUE(platform_id,kind,event_at)
)
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE payments (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
 subscriber_id bigint NOT NULL REFERENCES subscribers, billing_date date NOT NULL,
 external_key uuid UNIQUE NOT NULL DEFAULT gen_random_uuid(),
 amount numeric(12,2) NOT NULL CHECK (amount>0), currency text NOT NULL,
 status text NOT NULL DEFAULT 'READY', attempts int NOT NULL DEFAULT 0,
 uncertain boolean NOT NULL DEFAULT false, next_attempt_at timestamptz, reference_id text,
 UNIQUE(subscriber_id,billing_date)
)
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE payment_attempts (
 payment_id bigint NOT NULL REFERENCES payments, sequence int NOT NULL,
 external_key uuid NOT NULL, code text NOT NULL DEFAULT 'STARTED',
 started_at timestamptz NOT NULL, finished_at timestamptz, reference_id text,
 PRIMARY KEY(payment_id,sequence)
)
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE sms_outbox (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, cause text NOT NULL UNIQUE,
 address text NOT NULL, message text NOT NULL, state text NOT NULL DEFAULT 'PENDING',
 started_at timestamptz, completed_at timestamptz
)
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE platform_limits (id integer PRIMARY KEY CHECK(id=1), pause_until timestamptz NOT NULL)
SQL);
        $this->addSql(<<<'SQL'
INSERT INTO platform_limits VALUES (1,'-infinity')
SQL);
        $this->addSql(<<<'SQL'
CREATE INDEX billing_due ON payments(billing_date,next_attempt_at) WHERE status IN ('STARTED','RETRY_WAIT')
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
