<?php

declare(strict_types=1);
// Тест ждёт READY и сам выбирает момент продолжения: посылает GO или завершает процесс, имитируя сбой.
use Daily\Service\Application;
use Daily\Service\Billing\DebitGateway;
use Daily\Shared\Runtime;
use Symfony\Component\Clock\MockClock;

require '/app/vendor/autoload.php';
function barrier(): void
{
    echo "READY\n";
    flush();
    stream_set_timeout(STDIN, 10);
    if (trim((string)fgets(STDIN)) !== 'GO') {
        exit(12);
    }
}
[$script,$point,$id,$time] = $argv;
if ($point === 'stop') {
    Runtime::http('http://nginx:8081')->request('POST', '/demo/mo', ['json' => ['sourceAddress' => $id, 'message' => 'STOP']])->toArray();
    exit(0);
}
$app = new Application(Runtime::database());
$gateway = new class ($app->carrier, $point) implements DebitGateway {
    public function __construct(private DebitGateway $real, private string $point)
    {
    }
    public function debit(array $payment, string $address): array
    {
        if ($this->point === 'before-http') {
            barrier();
        }
        $reply = $this->real->debit($payment, $address);
        if ($this->point === 'after-http') {
            barrier();
        }
        return $reply;
    }
};
$billing = $app->billing(new MockClock($time), $gateway);
if ($point === 'after-selection') {
    if (! in_array($id, $billing->candidates())) {
        exit(13);
    }
    barrier();
}
$billing->process((int)$id);
$app->sms->drain();
