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
CREATE TABLE subscriptions (address text PRIMARY KEY, status text NOT NULL)
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE scenarios (address text PRIMARY KEY, results jsonb NOT NULL)
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE debits (external_key text PRIMARY KEY, address text NOT NULL, amount numeric(12,2) NOT NULL, currency text NOT NULL, reference_id uuid UNIQUE NOT NULL DEFAULT gen_random_uuid(), created_at timestamptz NOT NULL DEFAULT now())
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE attempts (id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, address text NOT NULL, external_key text NOT NULL, code text NOT NULL, created_at timestamptz NOT NULL DEFAULT now())
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE sms (id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, address text NOT NULL, message text NOT NULL, created_at timestamptz NOT NULL DEFAULT now())
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE events (id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, payload jsonb NOT NULL)
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE subscription_actions (id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, address text NOT NULL, action text NOT NULL)
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
