<?php

declare(strict_types=1);

use Daily\Service\Application;
use Daily\Shared\Runtime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class DailyPassTest extends TestCase
{
    private const PHONE = 'tel:1000000002';
    private const DAY = '2030-10-10';
    private Connection $db;
    private Connection $mockDb;
    private Application $app;
    private MockClock $clock;
    private string $phone = self::PHONE;

    protected function setUp(): void
    {
        $this->db = Runtime::database();
        if (getenv('APP_ENV') !== 'test' || $this->db->fetchOne('SELECT current_database()') !== 'daily_pass_test') {
            self::fail('Run with compose.test.yaml against the isolated test database');
        }
        $this->db->executeStatement('TRUNCATE subscribers,subscription_events,payments,payment_attempts,sms_outbox RESTART IDENTITY CASCADE');
        $this->db->executeStatement("UPDATE platform_limits SET pause_until='-infinity'");
        $this->mockDb = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => 'db', 'dbname' => 'daily_pass_test', 'user' => 'mock', 'password' => trim(file_get_contents('/run/test-mock/db'))]);
        $this->mockDb->executeStatement('TRUNCATE subscriptions,scenarios,debits,attempts,sms,events,subscription_actions RESTART IDENTITY');
        $this->clock = new MockClock(self::DAY.' 10:00:00 UTC');
        $this->app = new Application($this->db);
    }

    private function http(int $port, string $path, ?array $body = null): ResponseInterface
    {
        return Runtime::http("http://nginx:$port")->request($body === null ? 'GET' : 'POST', $path, $body === null ? [] : ['json' => $body]);
    }

    private function register(): int
    {
        self::assertSame(201, $this->http(8080, '/subscriptions', ['msisdn' => $this->phone])->getStatusCode());
        return (int)$this->db->fetchOne('SELECT id FROM subscribers WHERE msisdn=?', [$this->phone]);
    }

    private function scenario(array $codes, ?string $address = null): void
    {
        $this->http(8081, '/demo/scenarios', ['subscriberId' => $address ?? $this->phone, 'results' => $codes])->toArray();
    }

    private function runPass(): void
    {
        $billing = $this->app->billing($this->clock);
        foreach ($billing->candidates() as $id) {
            $billing->process((int)$id);
        }
        $this->app->sms->drain();
    }

    private function audit(string $date = self::DAY): array
    {
        return $this->http(8080, '/billing/payments?'.http_build_query(['msisdn' => $this->phone, 'date' => $date]))->toArray();
    }

    private function journal(string $name, ?string $address = null): array
    {
        return $this->http(8081, "/demo/$name?".http_build_query(['subscriberId' => $address ?? $this->phone]))->toArray();
    }

    private function subscriptionStatus(): string
    {
        return $this->http(8080, '/subscriptions?msisdn='.urlencode($this->phone))->toArray()['status'];
    }

    private function stop(): void
    {
        self::assertSame('S1000', $this->http(8081, '/demo/mo', ['sourceAddress' => $this->phone, 'message' => ' stop '])->toArray()['statusCode']);
    }

    public function testParallelCliAndReceipt(): void
    {
        $this->register();
        self::assertSame(200, $this->http(8080, '/subscriptions', ['msisdn' => $this->phone])->getStatusCode());
        $first = $this->spawn(['php', 'bin/console', 'app:billing:run']);
        $second = $this->spawn(['php', 'bin/console', 'app:billing:run']);
        $this->finish($first);
        $this->finish($second);
        $this->finish($this->spawn(['php', 'bin/console', 'app:billing:run']));
        self::assertCount(1, $this->journal('debits'));
        self::assertCount(1, $this->journal('attempts'));
        $p = $this->audit(gmdate('Y-m-d'))[0];
        self::assertSame('PAID', $p['status']);
        self::assertSame($this->journal('debits')[0]['reference_id'], $p['referenceId']);
        self::assertCount(2, $this->journal('sms'));
        self::assertStringContainsString($p['referenceId'], $this->journal('sms')[1]['message']);
    }

    public function testInsufficientFundsScheduleAndNoFourthAttempt(): void
    {
        $this->register();
        $this->scenario(['E1326', 'E1326', 'E1326']);
        $this->runPass();
        $this->clock->modify('+59 minutes');
        $this->runPass();
        self::assertCount(1, $this->journal('attempts'));
        $this->clock->modify('+1 minute');
        $this->runPass();
        $this->clock->modify('+239 minutes');
        $this->runPass();
        self::assertCount(2, $this->journal('attempts'));
        $this->clock->modify('+1 minute');
        $this->runPass();
        $this->runPass();
        $p = $this->audit()[0];
        self::assertSame('UNPAID', $p['status']);
        self::assertSame('ACTIVE', $this->subscriptionStatus());
        self::assertSame(['10:00', '11:00', '15:00'], array_map(static fn ($v) => substr($v, 11, 5), array_column($p['attempts'], 'started_at')));
        self::assertCount(1, array_unique(array_column($this->journal('attempts'), 'external_key')));
        self::assertCount(0, $this->journal('debits'));
    }

    public function testRecoveryAfterTopUpAndExpiryAtMidnight(): void
    {
        $this->register();
        $this->scenario(['E1326', 'S1000', 'E1326']);
        $this->runPass();
        $this->clock->modify('+1 hour');
        $this->runPass();
        self::assertSame('PAID', $this->audit()[0]['status']);
        self::assertCount(1, array_unique(array_column($this->journal('attempts'), 'external_key')));
        $this->clock->modify('+1 day');
        $this->clock->modify('+12 hours 30 minutes');
        $this->runPass();
        $this->clock->modify('+30 minutes');
        $this->runPass();
        self::assertSame('UNPAID', $this->audit('2030-10-11')[0]['status']);
        self::assertCount(1, $this->audit('2030-10-11')[0]['attempts']);
        self::assertSame('PAID', $this->audit('2030-10-12')[0]['status']);
    }

    public function testRateLimitPausesOtherSubscribers(): void
    {
        $this->register();
        $this->scenario(['E1318', 'E1318', 'S1000']);
        $other = 'tel:123456';
        $this->http(8080, '/subscriptions', ['msisdn' => $other])->toArray();
        $this->runPass();
        self::assertCount(0, $this->journal('attempts', $other));
        $this->clock->modify('+1 minute');
        $this->runPass();
        $this->clock->modify('+4 minutes');
        $this->runPass();
        self::assertCount(2, $this->journal('attempts'));
        self::assertCount(0, $this->journal('attempts', $other));
        $this->clock->modify('+1 minute');
        $this->runPass();
        self::assertCount(1, $this->journal('debits', $other));
        self::assertSame('PAID', $this->audit()[0]['status']);
    }

    public function testPermanentDeclineAndExplicitReactivation(): void
    {
        $this->register();
        $this->scenario(['E1308']);
        $this->runPass();
        $this->runPass();
        self::assertSame('SUSPENDED', $this->subscriptionStatus());
        self::assertSame('FAILED', $this->audit()[0]['status']);
        $this->http(8081, '/demo/events', ['subscriberId' => $this->phone, 'status' => 'REGISTERED'])->toArray();
        self::assertSame('SUSPENDED', $this->subscriptionStatus());
        $this->register();
        $this->runPass();
        self::assertCount(1, $this->journal('attempts'));
    }

    public function testDuplicateDoesNotProvePayment(): void
    {
        $this->register();
        $this->scenario(['E1337']);
        $this->runPass();
        $this->runPass();
        self::assertSame('REVIEW', $this->audit()[0]['status']);
        self::assertNull($this->audit()[0]['referenceId']);
        self::assertCount(0, $this->journal('debits'));
        self::assertCount(1, $this->journal('attempts'));
        self::assertCount(1, $this->journal('sms'));
    }

    public function testLostReplyAndSameKeyReplay(): void
    {
        $this->register();
        $this->scenario(['LOST_RESPONSE']);
        $this->runPass();
        self::assertSame('RETRY_WAIT', $this->audit()[0]['status']);
        $this->clock->modify('+1 minute');
        $this->runPass();
        $this->runPass();
        $p = $this->audit()[0];
        self::assertSame(['NO_RESPONSE', 'E1337'], array_column($p['attempts'], 'code'));
        self::assertSame('REVIEW', $p['status']);
        self::assertNull($p['referenceId']);
        self::assertCount(1, array_unique(array_column($this->journal('attempts'), 'external_key')));
        self::assertCount(1, $this->journal('debits'));
        self::assertCount(1, $this->journal('sms'));
    }

    public function testWebhookReplayAndStaleRegister(): void
    {
        $event = $this->http(8081, '/demo/events', ['subscriberId' => $this->phone, 'status' => 'REGISTERED'])->toArray();
        $this->http(8081, '/demo/events/'.$event['id'].'/replay', ['ack' => true])->toArray();
        $this->runPass();
        $this->http(8081, '/demo/events', ['subscriberId' => $this->phone, 'status' => 'UNREGISTERED'])->toArray();
        $this->http(8081, '/demo/events/'.$event['id'].'/replay', ['ack' => true])->toArray();
        self::assertSame('INACTIVE', $this->subscriptionStatus());
        self::assertEquals(2, $this->db->fetchOne('SELECT count(*) FROM subscription_events'));
        $this->register();
        $this->runPass();
        self::assertCount(1, $this->journal('debits'));
        self::assertCount(4, $this->journal('sms'));
    }

    public function testStopCancelsScheduledRetry(): void
    {
        $this->register();
        $this->scenario(['E1326']);
        $this->runPass();
        $this->stop();
        $this->stop();
        $this->clock->modify('+1 day');
        $this->runPass();
        self::assertSame('INACTIVE', $this->subscriptionStatus());
        self::assertCount(1, $this->journal('attempts'));
        self::assertCount(2, $this->journal('sms'));
    }

    public function testStopBetweenSelectionAndDebit(): void
    {
        $worker = $this->worker('after-selection', $this->register());
        $this->atBarrier($worker);
        $this->stop();
        $this->release($worker);
        $this->finish($worker);
        self::assertCount(0, $this->journal('attempts'));
        self::assertSame('INACTIVE', $this->subscriptionStatus());
    }

    public function testStopWaitsForSentDebit(): void
    {
        $id = $this->register();
        $worker = $this->worker('after-http', $id);
        $this->atBarrier($worker);
        self::assertCount(1, $this->journal('debits'));
        $stop = $this->worker('stop', $this->phone);
        $deadline = microtime(true) + 4;
        do {
            $waiting = $this->db->fetchOne("SELECT 1 FROM pg_locks WHERE locktype='advisory' AND objid=? AND NOT granted", [$id]);
            if ($waiting) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::assertNotFalse($waiting, 'Expected STOP to wait on the subscriber advisory lock');
        $this->release($worker);
        $this->finish($worker);
        $this->finish($stop);
        $this->clock->modify('+1 day');
        $this->runPass();
        self::assertSame('INACTIVE', $this->subscriptionStatus());
        self::assertCount(1, $this->journal('attempts'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('crashPoints')]
    public function testProcessCrashAroundHttp(string $point, string $expected): void
    {
        $worker = $this->worker($point, $this->register());
        $this->atBarrier($worker);
        self::assertSame('STARTED', $this->audit()[0]['status']);
        proc_terminate($worker[0], 9);
        proc_close($worker[0]);
        $this->clock->modify('+1 minute');
        $this->runPass();
        $p = $this->audit()[0];
        self::assertSame($expected, $p['status']);
        self::assertSame('INTERRUPTED', $p['attempts'][0]['code']);
        self::assertCount(1, array_unique(array_column($p['attempts'], 'externalTrxId')));
        self::assertCount(1, $this->journal('debits'));
    }

    public static function crashPoints(): array
    {
        return [['before-http', 'PAID'], ['after-http', 'REVIEW']];
    }

    public function testOutboxRecovery(): void
    {
        $id = $this->register();
        $this->app->billing($this->clock)->process($id);
        self::assertCount(1, $this->journal('sms'));
        self::assertSame('PAID', $this->audit()[0]['status']);
        (new Application(Runtime::database()))->sms->drain();
        self::assertCount(2, $this->journal('sms'));
        $this->db->executeStatement("UPDATE sms_outbox SET state='SENDING',started_at=now()-interval '10 minutes' WHERE cause LIKE 'payment/%'");
        $this->runPass();
        self::assertSame('REVIEW', $this->db->fetchOne("SELECT state FROM sms_outbox WHERE cause LIKE 'payment/%'"));
        self::assertCount(2, $this->journal('sms'));
        self::assertCount(1, $this->journal('debits'));
    }

    public function testMaskedSubscriberAndKnownSmsAddress(): void
    {
        $this->db->insert('subscribers', ['msisdn' => $this->phone, 'platform_id' => 'alias-K7']);
        $this->register();
        $this->runPass();
        self::assertCount(1, $this->journal('debits', 'alias-K7'));
        self::assertCount(2, $this->journal('sms'));
        self::assertSame($this->audit()[0]['referenceId'], $this->journal('debits', 'alias-K7')[0]['reference_id']);
        $this->http(8081, '/demo/mo', ['sourceAddress' => 'alias-K7', 'message' => 'STOP'])->toArray();
        self::assertSame('INACTIVE', $this->subscriptionStatus());
    }

    public function testInvalidInputsAndCredentials(): void
    {
        self::assertSame(422, $this->http(8080, '/subscriptions', ['msisdn' => '123'])->getStatusCode());
        self::assertSame(404, $this->http(8080, '/subscriptions?msisdn=tel:123')->getStatusCode());
        self::assertSame(403, $this->http(8080, '/webhooks/sms/mo', ['applicationId' => 'wrong'])->getStatusCode());
        $request = ['applicationId' => Runtime::secret('application'), 'password' => Runtime::secret('password'), 'subscriberId' => $this->phone,
            'externalTrxId' => 'test', 'paymentInstrumentName' => 'Mobile Account', 'currency' => 'XTS'];
        foreach (['5.0', '5.001', 5, '0.00', '-5.00'] as $amount) {
            self::assertSame(422, $this->http(8081, '/caas/direct/debit', $request + ['amount' => $amount])->getStatusCode());
        }
        self::assertCount(0, $this->journal('attempts'));
    }


    public function testStopPersistsDuringCarrierOutage(): void
    {
        $this->register();
        $unavailable = new \Symfony\Component\HttpClient\MockHttpClient(
            new \Symfony\Component\HttpClient\Response\MockResponse('', ['http_code' => 503])
        );
        $offlineCarrier = new \Daily\Service\Platform\Carrier($unavailable, Runtime::secret('application'), Runtime::secret('password'));
        $subscriptions = new \Daily\Service\Subscription\Subscriptions($this->db, $this->app->lock, $offlineCarrier, $this->app->sms);
        try {
            $subscriptions->stop($this->phone);
            self::fail('Expected unconfirmed unsubscribe');
        } catch (\Daily\Shared\ApiError $error) {
            self::assertSame(503, $error->getCode());
        }
        self::assertSame('INACTIVE', $this->subscriptionStatus());
        self::assertSame('UNREGISTER', $this->db->fetchOne('SELECT pending FROM subscribers'));
        $this->runPass();
        self::assertCount(0, $this->journal('attempts'));
        $this->app->subscriptions->retryStops();
        $this->stop();
        self::assertNull($this->db->fetchOne('SELECT pending FROM subscribers'));
        self::assertSame(['1', '0'], $this->mockDb->fetchFirstColumn('SELECT action FROM subscription_actions ORDER BY id'));
        self::assertCount(2, $this->journal('sms'));
    }

    public function testOutOfOrderEventsAndStopThenReconnect(): void
    {
        $event = fn (string $kind, string $time) => $this->http(8081, '/demo/events', [
            'subscriberId' => $this->phone, 'status' => $kind, 'timeStamp' => $time,
        ])->toArray();
        $event('REGISTERED', '2024-01-01T10:00:00Z');
        $this->runPass();
        $event('UNREGISTERED', '2024-01-01T12:00:00Z');
        $event('REGISTERED', '2024-01-01T11:00:00Z');
        $event('REGISTERED', '2024-01-01T12:00:00Z');
        self::assertSame('INACTIVE', $this->subscriptionStatus());
        $this->register();
        $this->stop();
        $event('REGISTERED', '2028-01-01T12:00:00Z');
        self::assertSame('INACTIVE', $this->subscriptionStatus());
        $this->register();
        $this->runPass();
        self::assertCount(1, $this->journal('debits'));
    }

    public function testUnknownMtResponseNeverRepeatsDebitOrSms(): void
    {
        $id = $this->register();
        $this->app->billing($this->clock)->process($id);
        $client = new \Symfony\Component\HttpClient\MockHttpClient(function (string $method, string $url, array $options) {
            $payload = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            $this->http(8081, '/sms/send', $payload)->toArray();
            return new \Symfony\Component\HttpClient\Response\MockResponse('', ['http_code' => 503]);
        });
        $carrier = new \Daily\Service\Platform\Carrier($client, Runtime::secret('application'), Runtime::secret('password'));
        (new \Daily\Service\Sms\Outbox($this->db, $carrier))->drain();
        $this->runPass();
        self::assertSame('PAID', $this->audit()[0]['status']);
        self::assertSame('REVIEW', $this->db->fetchOne("SELECT state FROM sms_outbox WHERE cause LIKE 'payment/%'"));
        self::assertCount(2, $this->journal('sms'));
        self::assertCount(1, $this->journal('attempts'));
    }

    public function testReceiptMustMatchTheOriginalPayment(): void
    {
        $id = $this->register();
        $gateway = new class () implements \Daily\Service\Billing\DebitGateway {
            public function debit(array $payment, string $address): array
            {
                return ['statusCode' => 'S1000', 'externalTrxId' => 'different-payment', 'referenceId' => 'foreign-receipt'];
            }
        };
        $this->app->billing($this->clock, $gateway)->process($id);
        $this->runPass();
        self::assertSame('REVIEW', $this->audit()[0]['status']);
        self::assertNull($this->audit()[0]['referenceId']);
        self::assertCount(1, $this->journal('sms'));
    }

    private function worker(string $point, string|int $id): array
    {
        return $this->spawn(['php', __DIR__.'/worker.php', $point, (string)$id, $this->clock->now()->format(DATE_ATOM)]);
    }

    private function spawn(array $args): array
    {
        $proc = proc_open($args, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        stream_set_timeout($pipes[1], 12);
        return [$proc, $pipes];
    }

    private function atBarrier(array $worker): void
    {
        self::assertSame("READY\n", fgets($worker[1][1]));
    }

    private function release(array $worker): void
    {
        fwrite($worker[1][0], "GO\n");
        fflush($worker[1][0]);
    }

    private function finish(array $worker): void
    {
        fclose($worker[1][0]);
        $output = stream_get_contents($worker[1][1]);
        $errors = stream_get_contents($worker[1][2]);
        self::assertSame(0, proc_close($worker[0]), $output.$errors);
    }
}
