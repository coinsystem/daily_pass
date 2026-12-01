<?php

declare(strict_types=1);

namespace Daily\Mock;

use Daily\Shared\ApiError;
use Daily\Shared\Input;
use Daily\Shared\Runtime;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class Platform
{
    private const OK = ['statusCode' => 'S1000', 'statusDetail' => 'Success'];
    private const RESULTS = ['S1000', 'E1326', 'E1308', 'E1318', 'E1337', 'LOST_RESPONSE'];

    public function __construct(private Connection $db, private HttpClientInterface $callback)
    {
    }

    public function handle(string $method, string $path, array $data): JsonResponse
    {
        if (! str_starts_with($path, '/demo/')) {
            Input::authenticate($data, true);
        }
        if ($method === 'POST' && preg_match('~^/demo/events/([1-9][0-9]*)/replay$~D', $path, $match)) {
            return new JsonResponse($this->deliverEvent((int)$match[1]));
        }
        $result = match ("$method $path") {
            'POST /subscription/send' => $this->subscribe($data),
            'POST /caas/direct/debit' => $this->debit($data),
            'POST /sms/send' => $this->sms($data),
            'POST /demo/scenarios' => $this->scenario($data),
            'POST /demo/events' => $this->event($data),
            'POST /demo/mo' => $this->sendCallback('/webhooks/sms/mo', [
                'sourceAddress' => Input::address($data, 'sourceAddress'),
                'message' => Input::text($data, 'message'), 'encoding' => '0', 'version' => '1.0',
            ]),
            'GET /demo/debits' => $this->journal('debits', $data),
            'GET /demo/sms' => $this->journal('sms', $data),
            'GET /demo/attempts' => $this->journal('attempts', $data),
            default => throw new ApiError('Unknown route', 404),
        };
        return new JsonResponse($result);
    }

    private function journal(string $table, array $data): array
    {
        $filter = isset($data['subscriberId']);
        return $this->db->fetchAllAssociative(
            "SELECT * FROM $table ".($filter ? 'WHERE address=? ' : '').'ORDER BY created_at',
            $filter ? [Input::address($data)] : []
        );
    }

    private function subscribe(array $data): array
    {
        $address = Input::address($data);
        Input::oneOf($data, 'version', ['1.0']);
        $action = Input::oneOf($data, 'action', ['1', '0']);
        $status = $action === '1' ? 'REGISTERED' : 'UNREGISTERED';
        $id = $this->db->transactional(function () use ($address, $status, $action) {
            $this->setSubscription($address, $status);
            return $this->db->fetchOne('INSERT INTO subscription_actions(address,action) VALUES (?,?) RETURNING id', [$address, $action]);
        });
        return self::OK + ['version' => '1.0', 'requestId' => (string)$id, 'subscriptionStatus' => $status];
    }

    private function setSubscription(string $address, string $status): void
    {
        $this->db->executeStatement('INSERT INTO subscriptions VALUES (?,?) ON CONFLICT(address) DO UPDATE SET status=EXCLUDED.status', [$address, $status]);
    }

    private function scenario(array $data): array
    {
        $address = Input::address($data);
        $results = $data['results'] ?? null;
        if (! is_array($results) || ! array_is_list($results) || count($results) > 100) {
            throw new ApiError('Invalid results', 422);
        }
        foreach ($results as $result) {
            if (! in_array($result, self::RESULTS, true)) {
                throw new ApiError('Invalid result code', 422);
            }
        }
        $this->db->executeStatement('INSERT INTO scenarios VALUES (?,?::jsonb) ON CONFLICT(address) DO UPDATE SET results=EXCLUDED.results', [$address, json_encode($results)]);
        return self::OK;
    }

    private function debit(array $data): array
    {
        $address = Input::address($data);
        $key = Input::text($data, 'externalTrxId');
        $amount = Input::amount($data);
        Input::oneOf($data, 'currency', ['XTS']);
        Input::oneOf($data, 'paymentInstrumentName', ['Mobile Account']);
        $response = $this->db->transactional(function () use ($address, $key, $amount) {
            // Запросы с одним ключом проверяют журнал по очереди, чтобы создать не более одной проводки.
            $this->db->fetchOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
            $code = 'E1337';
            $extra = [];
            if (! $this->db->fetchOne('SELECT 1 FROM debits WHERE external_key=?', [$key])) {
                $code = $this->nextResult($address);
                if (in_array($code, ['S1000', 'LOST_RESPONSE'], true)) {
                    $ref = $this->db->fetchOne("INSERT INTO debits(external_key,address,amount,currency) VALUES (?,?,?,'XTS') RETURNING reference_id", [$key, $address, $amount]);
                    $extra = ['referenceId' => $ref, 'internalTrxId' => $ref, 'timeStamp' => gmdate(DATE_ATOM)];
                }
            }
            $this->db->insert('attempts', ['address' => $address, 'external_key' => $key, 'code' => $code]);
            return ['statusCode' => $code, 'statusDetail' => $code === 'S1000' ? 'Success' : $code, 'externalTrxId' => $key] + $extra;
        });
        if ($response['statusCode'] === 'LOST_RESPONSE') {
            // Имитируем потерю ответа после списания: проводка уже сохранена, а сервис не получит квитанцию.
            throw new ApiError('Upstream response unavailable', 503);
        }
        return $response;
    }

    private function nextResult(string $address): string
    {
        $raw = $this->db->fetchOne('SELECT results FROM scenarios WHERE address=? FOR UPDATE', [$address]);
        $queue = $raw ? json_decode($raw, true, flags:JSON_THROW_ON_ERROR) : [];
        if (! $queue) {
            return 'S1000';
        }
        $code = array_shift($queue);
        $this->db->update('scenarios', ['results' => json_encode($queue)], ['address' => $address]);
        return $code;
    }

    private function sms(array $data): array
    {
        Input::oneOf($data, 'version', ['1.0']);
        Input::oneOf($data, 'encoding', ['0']);
        Input::text($data, 'sourceAddress');
        $message = Input::text($data, 'message', 1024);
        $addresses = $data['destinationAddresses'] ?? [];
        if (! is_array($addresses) || ! array_is_list($addresses) || ! $addresses) {
            throw new ApiError('Invalid destinationAddresses', 422);
        }
        $this->db->transactional(function () use ($addresses, $message) {
            foreach ($addresses as $address) {
                $this->db->insert('sms', ['address' => Input::address(['to' => $address], 'to'), 'message' => $message]);
            }
        });
        return self::OK;
    }

    private function event(array $data): array
    {
        $address = Input::address($data);
        $kind = Input::oneOf($data, 'status', ['REGISTERED', 'UNREGISTERED', 'PENDING', 'CHARGE']);
        $payload = ['subscriberId' => $address, 'status' => $kind, 'frequency' => 'DAILY', 'version' => '1.0',
            'timeStamp' => isset($data['timeStamp']) ? (new \DateTimeImmutable(Input::timestamp($data)))->format('Y-m-d\TH:i:s.uP') : (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.uP')];
        $id = $this->db->transactional(function () use ($address, $kind, $payload) {
            if (in_array($kind, ['REGISTERED', 'UNREGISTERED'], true)) {
                $this->setSubscription($address, $kind);
            }
            return $this->db->fetchOne('INSERT INTO events(payload) VALUES (?::jsonb) RETURNING id', [json_encode($payload)]);
        });
        return $this->deliverEvent((int)$id);
    }

    private function deliverEvent(int $id): array
    {
        $payload = $this->db->fetchOne('SELECT payload FROM events WHERE id=?', [$id]);
        if (! $payload) {
            throw new ApiError('Unknown event', 404);
        }
        return ['id' => $id] + $this->sendCallback('/webhooks/subscription', json_decode($payload, true, flags:JSON_THROW_ON_ERROR));
    }

    private function sendCallback(string $path, array $payload): array
    {
        $payload['applicationId'] = Runtime::secret('application');
        return $this->callback->request('POST', $path, ['json' => $payload])->toArray();
    }
}
