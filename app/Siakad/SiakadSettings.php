<?php

namespace App\Siakad;

use App\Models\AppSetting;
use App\Models\IntegrationLog;
use App\Support\QueueHealth;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The SIAKAD connection as set on the admin "Integrasi SIAKAD" page. Saved
 * values override config/siakad.php (the .env values), which stay the
 * fallback for anything not saved.
 */
class SiakadSettings
{
    /**
     * Plain and encrypted settings, by config key under "siakad.".
     */
    public const PLAIN = ['base_url', 'site', 'media_hosts'];

    public const SECRET = ['api_key', 'webhook_secret'];

    public const MIN_SECRET_LENGTH = 32;

    /**
     * Copy the saved settings into the config (called at boot).
     */
    public static function apply(): void
    {
        $values = AppSetting::values();

        if ($values === []) {
            return;
        }

        if (array_key_exists('siakad.enabled', $values)) {
            config(['siakad.driver' => $values['siakad.enabled'] === '1' ? 'http' : 'fake']);
        }

        foreach (self::PLAIN as $key) {
            if (($values["siakad.{$key}"] ?? null) !== null) {
                $value = (string) $values["siakad.{$key}"];
                config(["siakad.{$key}" => match ($key) {
                    'base_url' => rtrim($value, '/'),
                    'media_hosts' => array_values(array_filter(array_map('trim', explode(',', $value)))),
                    default => $value,
                }]);
            }
        }

        foreach (self::SECRET as $key) {
            if (($secret = AppSetting::readSecret("siakad.{$key}")) !== null) {
                config(["siakad.{$key}" => $secret]);
            }
        }
    }

    public static function enabled(): bool
    {
        return config('siakad.driver') === 'http';
    }

    /**
     * The address SIAKAD calls (its CMS_WEBHOOK_URL).
     */
    public static function webhookUrl(): string
    {
        return Str::beforeLast(route('webhooks.siakad.articles'), '/articles');
    }

    /**
     * Check the connection with a signed, empty question: SIAKAD checks the
     * API key and signature first, then refuses the empty question (422)
     * without saving anything. So 422 means the key, the secret and the
     * clocks are right.
     *
     * @return array{ok: bool, message: string}
     */
    public static function testConnection(): array
    {
        $baseUrl = (string) config('siakad.base_url');
        $apiKey = (string) config('siakad.api_key');
        $secret = (string) config('siakad.webhook_secret');

        if ($baseUrl === '' || $apiKey === '' || $secret === '') {
            return ['ok' => false, 'message' => __('Fill in the SIAKAD address, the API key and the shared secret first, and save.')];
        }

        $body = '{}';
        $started = hrtime(true);

        try {
            $response = Http::withToken($apiKey)
                ->withHeaders(Signature::headers($body, $secret))
                ->timeout((int) config('siakad.timeout'))
                ->acceptJson()
                ->withBody($body, 'application/json')
                ->post($baseUrl.'/legal-questions');
        } catch (ConnectionException $exception) {
            IntegrationLogger::log(IntegrationLog::OUTBOUND, 'connection_test', IntegrationLog::FAILED, error: $exception->getMessage());

            return ['ok' => false, 'message' => __('SIAKAD could not be reached: :reason', ['reason' => Str::limit($exception->getMessage(), 200)])];
        }

        $status = $response->status();
        $reason = (string) ($response->json('message') ?? '');
        $result = match (true) {
            $status === 422 => ['ok' => true, 'message' => __('Connected: SIAKAD accepted the API key and the signature.')],
            $status === 401 && str_contains($reason, 'API key') => ['ok' => false, 'message' => __('SIAKAD refused the API key (401). It must be the same as SIAKAD_API_KEY in SIAKAD\'s .env.')],
            $status === 401 => ['ok' => false, 'message' => __('SIAKAD refused the signature (401). The shared secret must be the same as CMS_WEBHOOK_SECRET in SIAKAD\'s .env, and both servers\' clocks must be right.')],
            $status === 403 => ['ok' => false, 'message' => __('SIAKAD says the CMS integration is not set up there (403): set CMS_WEBHOOK_SECRET and SIAKAD_API_KEY in SIAKAD\'s .env.')],
            $status === 404 => ['ok' => false, 'message' => __('Not found (404): check the SIAKAD address. It should end with /api/cms.')],
            default => ['ok' => false, 'message' => __('Unexpected answer :status: :body', ['status' => $status, 'body' => Str::limit($response->body(), 200)])],
        };

        IntegrationLogger::log(
            IntegrationLog::OUTBOUND,
            'connection_test',
            $result['ok'] ? IntegrationLog::SUCCESS : IntegrationLog::FAILED,
            httpStatus: $status,
            error: $result['ok'] ? null : (string) $result['message'],
            durationMs: (int) ((hrtime(true) - $started) / 1_000_000),
        );

        return $result;
    }

    /**
     * What the integration needs, each with whether it is fine.
     *
     * @return list<array{label: string, ok: bool, detail: string}>
     */
    public static function checks(): array
    {
        $baseUrl = (string) config('siakad.base_url');
        $secret = (string) config('siakad.webhook_secret');
        $queue = QueueHealth::check();
        $failed = IntegrationLog::query()
            ->where('system', 'siakad')
            ->whereIn('status', [IntegrationLog::FAILED, IntegrationLog::REJECTED])
            ->where('created_at', '>=', now()->subDays(7))
            ->count();

        return [
            [
                'label' => __('Connection'),
                'ok' => self::enabled(),
                'detail' => self::enabled() ? __('Active: the CMS talks to the real SIAKAD.') : __('Off: questions are not sent to SIAKAD (simulation).'),
            ],
            [
                'label' => __('SIAKAD address'),
                'ok' => str_starts_with($baseUrl, 'https://') && str_ends_with($baseUrl, '/api/cms'),
                'detail' => $baseUrl === '' ? __('Not set.') : ($baseUrl.(str_ends_with($baseUrl, '/api/cms') ? '' : ' · '.__('It usually ends with /api/cms.'))),
            ],
            [
                'label' => __('API key'),
                'ok' => filled(config('siakad.api_key')),
                'detail' => filled(config('siakad.api_key')) ? __('Set') : __('Not set: questions cannot be sent to SIAKAD.'),
            ],
            [
                'label' => __('Shared secret'),
                'ok' => mb_strlen($secret) >= self::MIN_SECRET_LENGTH,
                'detail' => match (true) {
                    $secret === '' => __('Not set: SIAKAD cannot send articles or answers.'),
                    mb_strlen($secret) < self::MIN_SECRET_LENGTH => __('Too short: use at least :count random characters.', ['count' => self::MIN_SECRET_LENGTH]),
                    default => __(':count characters', ['count' => mb_strlen($secret)]),
                },
            ],
            ['label' => __('Queue worker'), 'ok' => $queue['ok'], 'detail' => $queue['message']],
            [
                'label' => __('Failed calls (7 days)'),
                'ok' => $failed === 0,
                'detail' => trans_choice(':count failed or refused call|:count failed or refused calls', $failed),
            ],
        ];
    }
}
