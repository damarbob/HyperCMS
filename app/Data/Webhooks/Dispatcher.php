<?php

namespace App\Data\Webhooks;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Sends the pending deliveries, which `hyper:tick` asks it to do and the test button asks for one webhook.
 *
 * A delivery is a POST of a JSON body with the headers `X-Hyper-Event`, `X-Hyper-Delivery`, `X-Hyper-Timestamp` and
 * `X-Hyper-Signature`. A 2xx answer is a success. Anything else, or no answer, is tried again after a growing wait, and after
 * the last try the delivery is marked failed and left in the log. Nothing is followed to another address, and the address is
 * checked again before every send, so a name that now leads somewhere private is not called.
 */
class Dispatcher
{
    /**
     * How many seconds to wait after each failed try, so the tries are one after the other for a minute, five minutes,
     * half an hour, two hours and six hours. A delivery that has failed this many times plus one is given up.
     */
    public const BACKOFF = [60, 300, 1800, 7200, 21600];

    public const MAX_ATTEMPTS = 6;

    public const TIMEOUT_SECONDS = 10;

    /**
     * @param (Closure(string, array{scheme: string, host: string, port: int, ip: string}, string, list<string>): array{0: int|null, 1: string|null})|null $send
     *        Sends one body and answers the status of the reply and an error, for a test to replace.
     * @param (Closure(string, bool): array{scheme: string, host: string, port: int, ip: string})|null $check Checks an address, for a test to replace.
     */
    public function __construct(
        private ?BaseConnection $db = null,
        private ?Closure $send = null,
        private ?Closure $check = null,
    ) {
    }

    /**
     * The wait after the failed try with this number, or null when it was the last one.
     */
    public static function delay(int $attempt): ?int
    {
        return $attempt >= self::MAX_ATTEMPTS ? null : (self::BACKOFF[$attempt - 1] ?? end(self::BACKOFF));
    }

    /**
     * Send the deliveries that are due, oldest first.
     *
     * @param int      $limit   The most deliveries to send in one call.
     * @param int|null $seconds No send is started after this many seconds, so slow receivers cannot use up the whole tick.
     *                          One that has started runs to its own timeout. Null sets no such limit.
     *
     * @return array{sent: int, delivered: int, retrying: int, failed: int}
     */
    public function run(int $limit = 25, ?int $seconds = null): array
    {
        $until  = $seconds === null ? null : microtime(true) + $seconds;
        $report = ['sent' => 0, 'delivered' => 0, 'retrying' => 0, 'failed' => 0];
        $due    = $this->db()->table('hyper_webhook_deliveries')
            ->where('status', 'pending')->where('next_attempt_at <=', $this->now())
            ->orderBy('id')->limit(max(1, $limit))->get()->getResultArray();

        foreach ($due as $delivery) {
            if ($until !== null && microtime(true) >= $until) {
                break;
            }

            $outcome = $this->attempt($delivery);
            $report['sent']++;
            $report[$outcome]++;
        }

        return $report;
    }

    /**
     * Send one pending delivery now, wherever its time stands.
     *
     * @return string One of `delivered`, `retrying` and `failed`.
     */
    public function attempt(array $delivery): string
    {
        $webhook = $this->db()->table('hyper_webhooks')->where('id', (int) $delivery['webhook_id'])->get()->getRowArray();
        $try     = (int) $delivery['attempts'] + 1;

        if ($webhook === null || empty($webhook['active'])) {
            return $this->finish($delivery, $try, null, lang('Webhooks.errorPaused'), true);
        }

        try {
            $target = ($this->check ?? Target::check(...))((string) $webhook['url'], Webhooks::allowPrivate());
        } catch (InvalidArgumentException $e) {
            // An address that is refused now stays refused, so it is not tried again.
            return $this->finish($delivery, $try, null, $e->getMessage(), true);
        }

        $stamp = time();
        $body  = (string) json_encode([
            'id'         => (int) $delivery['id'],
            'event'      => (string) $delivery['event'],
            'created_at' => str_replace(' ', 'T', (string) $delivery['created_at']) . 'Z',
            'data'       => json_decode((string) $delivery['payload']) ?? new \stdClass(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $headers = [
            'Content-Type: application/json',
            'User-Agent: HyperCMS-Webhooks',
            'X-Hyper-Event: ' . $delivery['event'],
            'X-Hyper-Delivery: ' . (int) $delivery['id'],
            'X-Hyper-Timestamp: ' . $stamp,
            'X-Hyper-Signature: ' . Signature::sign((string) $webhook['secret'], $stamp, $body),
        ];

        try {
            [$status, $error] = ($this->send ?? self::post(...))((string) $webhook['url'], $target, $body, $headers);
        } catch (Throwable $e) {
            [$status, $error] = [null, $e->getMessage()];
        }

        if ($status !== null && $status >= 200 && $status < 300) {
            return $this->finish($delivery, $try, $status, null, false, true);
        }

        // A test is not tried again, because the person who asked for it is told the result.
        return $this->finish($delivery, $try, $status, $error ?? ($status !== null ? lang('Webhooks.errorStatus', ['status' => $status]) : lang('Webhooks.errorNoReply')), $delivery['event'] === Events::PING);
    }

    /**
     * Send one notification to one webhook now, which is what the test button does.
     *
     * @return array<string, mixed> The delivery as it stands after the try.
     */
    public function ping(int $webhookId): array
    {
        $ids = (new Webhooks($this->db()))->record(Events::PING, ['message' => 'This is a test from HyperCMS.'], $webhookId);
        if ($ids === []) {
            throw new InvalidArgumentException(lang('Webhooks.pingPaused'));
        }

        $delivery = $this->db()->table('hyper_webhook_deliveries')->where('id', $ids[0])->get()->getRowArray();
        $this->attempt($delivery);

        return $this->db()->table('hyper_webhook_deliveries')->where('id', $ids[0])->get()->getRowArray();
    }

    /**
     * Record the result of a try, and decide whether there is another.
     *
     * @return string `delivered`, `retrying` or `failed`.
     */
    private function finish(array $delivery, int $try, ?int $status, ?string $error, bool $final, bool $delivered = false): string
    {
        $now     = $this->now();
        $columns = ['attempts' => $try, 'response_status' => $status, 'error' => $error === null ? null : mb_substr($error, 0, 255)];

        if ($delivered) {
            $columns += ['status' => 'delivered', 'delivered_at' => $now, 'next_attempt_at' => null];
            $outcome = 'delivered';
        } elseif ($final || self::delay($try) === null) {
            $columns += ['status' => 'failed', 'next_attempt_at' => null];
            $outcome = 'failed';
        } else {
            $columns += ['status' => 'pending', 'next_attempt_at' => Time::now()->addSeconds((int) self::delay($try))->format('Y-m-d H:i:s')];
            $outcome = 'retrying';
        }

        $this->db()->table('hyper_webhook_deliveries')->where('id', (int) $delivery['id'])->update($columns);

        return $outcome;
    }

    /**
     * Send the body with cURL, to the address that was checked. The name is not looked up again, so it cannot lead somewhere
     * else between the check and the call, and a redirect is not followed.
     *
     * @param array{scheme: string, host: string, port: int, ip: string, url: string} $target
     * @param list<string>                                                           $headers
     *
     * @return array{0: int|null, 1: string|null} The status of the reply and an error.
     */
    private static function post(string $url, array $target, string $body, array $headers): array
    {
        // The address that was checked is the one called, rebuilt from its parts, and the connection is made to the IP that was
        // checked whatever host cURL reads, since the empty host and port of CONNECT_TO match every request on the handle.
        $curl = curl_init($target['url']);
        if ($curl === false) {
            return [null, 'cURL could not start.'];
        }

        $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
        curl_setopt_array($curl, [
            CURLOPT_CONNECT_TO     => ['::' . $ip . ':' . $target['port']],
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE        => [$target['host'] . ':' . $target['port'] . ':' . $ip],
            // The reply is not kept, only its status, so a receiver cannot fill the memory of the tick.
            CURLOPT_WRITEFUNCTION  => static fn ($handle, string $data): int => strlen($data),
        ]);

        curl_exec($curl);
        $error  = curl_errno($curl) !== 0 ? curl_error($curl) : null;
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $used   = (string) curl_getinfo($curl, CURLINFO_PRIMARY_IP);
        curl_close($curl);

        // The body holds ids only, but a connection to any other IP than the checked one is a failure all the same.
        if ($used !== '' && @inet_pton($used) !== @inet_pton($target['ip'])) {
            log_message('error', 'A webhook connected to {used}, not to the checked {ip}.', ['used' => $used, 'ip' => $target['ip']]);

            return [null, 'The connection went to an address that was not checked.'];
        }

        return [$status > 0 ? $status : null, $error];
    }

    private function now(): string
    {
        return Time::now()->format('Y-m-d H:i:s');
    }

    private function db(): BaseConnection
    {
        return $this->db ??= db_connect();
    }
}
