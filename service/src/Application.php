<?php

declare(strict_types=1);

namespace Daily\Service;

use Daily\Service\Billing\Billing;
use Daily\Service\Billing\DebitGateway;
use Daily\Service\Billing\RetryPolicy;
use Daily\Service\Platform\Carrier;
use Daily\Service\Sms\Outbox;
use Daily\Service\Subscription\SubscriberLock;
use Daily\Service\Subscription\Subscriptions;
use Daily\Shared\Runtime;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

final readonly class Application
{
    public SubscriberLock $lock;
    public Carrier $carrier;
    public Outbox $sms;
    public Subscriptions $subscriptions;
    public function __construct(private Connection $db)
    {
        $this->lock = new SubscriberLock($db);
        $this->carrier = new Carrier(Runtime::http(getenv('CARRIER_BASE_URL') ?: 'http://nginx:8081'), Runtime::secret('application'), Runtime::secret('password'));
        $this->sms = new Outbox($db, $this->carrier);
        $this->subscriptions = new Subscriptions($db, $this->lock, $this->carrier, $this->sms);
    }

    public function billing(?ClockInterface $clock = null, ?DebitGateway $gateway = null): Billing
    {
        $policy = RetryPolicy::fromFile(dirname(__DIR__).'/config/packages/billing.yaml');
        return new Billing($this->db, $this->lock, $gateway ?? $this->carrier, $this->sms, $clock ?? new NativeClock($policy->timezone), $policy);
    }

    public function api(): Api
    {
        return new Api($this->db, $this->subscriptions);
    }
}
