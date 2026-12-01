<?php

declare(strict_types=1);

namespace Daily\Service\Platform;

use Daily\Shared\ApiError;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class Carrier implements \Daily\Service\Billing\DebitGateway
{
    public function __construct(private HttpClientInterface $http, private string $application, private string $password)
    {
    }

    private function post(string $path, array $data): array
    {
        try {
            $response = $this->http->request('POST', $path, [
                'json' => $data + ['applicationId' => $this->application, 'password' => $this->password],
            ]);
            $status = $response->getStatusCode();
            if ($status >= 400 && $status < 500) {
                // Ответ 4xx требует проверки запроса и учётных данных. Код ответа сохраняем для разбора.
                return ['statusCode' => 'HTTP_'.$status];
            }
            return $response->toArray();
        } catch (\Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface) {
            return [];
        } catch (\Symfony\Contracts\HttpClient\Exception\ExceptionInterface) {
            throw new ApiError('Carrier response unavailable', 503);
        }
    }

    public function subscription(string $address, bool $enabled): void
    {
        $r = $this->post('/subscription/send', ['subscriberId' => $address, 'action' => $enabled ? '1' : '0', 'version' => '1.0']);
        if (($r['statusCode'] ?? null) !== 'S1000' || ($r['subscriptionStatus'] ?? null) !== ($enabled ? 'REGISTERED' : 'UNREGISTERED')) {
            throw new ApiError('Subscription change unconfirmed', 503);
        }
    }

    public function debit(array $payment, string $address): array
    {
        return $this->post('/caas/direct/debit', [
            'subscriberId' => $address, 'externalTrxId' => $payment['external_key'],
            'paymentInstrumentName' => 'Mobile Account', 'currency' => $payment['currency'], 'amount' => $payment['amount'],
        ]);
    }

    public function sms(string $address, string $message): void
    {
        $response = $this->post('/sms/send', ['destinationAddresses' => [$address], 'message' => $message, 'version' => '1.0', 'sourceAddress' => '1234', 'encoding' => '0']);
        if (($response['statusCode'] ?? null) !== 'S1000') {
            throw new ApiError('SMS delivery unconfirmed', 503);
        }
    }
}
