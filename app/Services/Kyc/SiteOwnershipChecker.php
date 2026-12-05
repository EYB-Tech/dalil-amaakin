<?php

namespace App\Services\Kyc;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Gold criterion 6: proof that the owner controls the website (or social page) the place lists. Either is enough:
 * a DNS TXT record on the domain holding the submission token, or the token somewhere on the page itself.
 *
 * Only http and https are fetched, the body is capped, and anything that goes wrong is a failed check, never a pass.
 * The check never stores the page, only the outcome, and it reports a short code (`error`) instead of prose so the
 * reviewer screens can show Arabic: not_found, bad_url, no_token, fetch_failed.
 */
class SiteOwnershipChecker
{
    public const DNS_PREFIX = 'dalil-verify=';

    public const MAX_BYTES = 500_000;

    public const TIMEOUT_SECONDS = 6;

    /** @return array{ok: bool, method: ?string, error: ?string} error is a short code, never prose */
    public function check(?string $website, string $token): array
    {
        $url = $this->normalise($website);
        if ($url === null) {
            return ['ok' => false, 'method' => null, 'error' => 'bad_url'];
        }
        if (trim($token) === '') {
            return ['ok' => false, 'method' => null, 'error' => 'no_token'];
        }

        try {
            if ($this->inDns($url, $token)) {
                return ['ok' => true, 'method' => 'dns_txt', 'error' => null];
            }
            if ($this->onPage($url, $token)) {
                return ['ok' => true, 'method' => 'page', 'error' => null];
            }

            return ['ok' => false, 'method' => null, 'error' => 'not_found'];
        } catch (Throwable $e) {
            return ['ok' => false, 'method' => null, 'error' => 'fetch_failed'];
        }
    }

    /** The code as the owner has to publish it. Shown in the queue and on the owner's request. */
    public static function dnsValue(string $token): string
    {
        return self::DNS_PREFIX.$token;
    }

    private function normalise(?string $website): ?string
    {
        $website = trim((string) $website);
        if ($website === '') {
            return null;
        }
        if (! preg_match('~^https?://~i', $website)) {
            $website = 'https://'.$website;
        }
        $parts = parse_url($website);
        if (! is_array($parts) || blank($parts['host'] ?? null) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        return $website;
    }

    private function host(string $url): string
    {
        return (string) parse_url($url, PHP_URL_HOST);
    }

    /** A TXT record on the domain (or the exact host) holding dalil-verify=<token>. */
    private function inDns(string $url, string $token): bool
    {
        $host = $this->host($url);
        if ($host === '') {
            return false;
        }
        foreach ([$host, preg_replace('~^www\.~i', '', $host)] as $name) {
            $records = @dns_get_record((string) $name, DNS_TXT) ?: [];
            foreach ($records as $record) {
                $value = (string) ($record['txt'] ?? '');
                if ($value !== '' && str_contains($value, self::DNS_PREFIX.$token)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The token in the page itself, which covers a social page with a bio field. */
    private function onPage(string $url, string $token): bool
    {
        $response = Http::timeout(self::TIMEOUT_SECONDS)->withOptions(['allow_redirects' => ['max' => 3]])->get($url);
        if (! $response->successful()) {
            return false;
        }

        return str_contains(mb_substr($response->body(), 0, self::MAX_BYTES), $token);
    }
}
