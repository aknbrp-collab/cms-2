<?php

namespace App\Support;

use App\Enums\SiteKey;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/**
 * Standby mode (CMS_STANDBY=true): this server is a copy of the live one,
 * replaced every night from its backup (cms:standby-sync). The copy holds
 * the live accounts and tokens, so nothing may leave it: no social posts,
 * WhatsApp messages, SIAKAD calls or email.
 */
final class Standby
{
    public static function enabled(): bool
    {
        return (bool) config('cms.standby.enabled');
    }

    /**
     * Block everything outgoing (called at boot). Every integration uses the
     * Http client and handles a failed connection, so that is what they see.
     */
    public static function apply(): void
    {
        if (! self::enabled()) {
            return;
        }

        config(['mail.default' => 'array']);

        Http::globalMiddleware(fn (callable $handler) => fn (RequestInterface $request, array $options): PromiseInterface => Create::rejectionFor(
            new ConnectException('Blocked: this server is a standby copy (CMS_STANDBY=true).', $request),
        ));
    }

    /**
     * The site this server's .env gives the host to. The database says the
     * live domains; a copy is opened under its own (SITE_*_DOMAIN).
     */
    public static function siteForHost(string $host): ?SiteKey
    {
        if (! self::enabled()) {
            return null;
        }

        foreach (SiteKey::cases() as $key) {
            if (config("cms.sites.{$key->value}.domain") === $host) {
                return $key;
            }
        }

        return null;
    }
}
