<?php

namespace App\Services;

class PluginLicenseService
{
    /**
     * Generate a new Ed25519 keypair encoded in base64.
     *
     * @return array{public_key: string, private_key: string}
     */
    public function generateKeypair(): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keypair);
        $secretKey = sodium_crypto_sign_secretkey($keypair);

        return [
            'public_key'  => base64_encode($publicKey),
            'private_key' => base64_encode($secretKey),
        ];
    }

    /**
     * Sign a domain-locked plugin license key using Ed25519 private key.
     *
     * Format: CP-{SLUG_UPPER}-{BASE64URL_PAYLOAD}.{BASE64URL_SIGNATURE}
     */
    public function signLicense(
        string $pluginId,
        string $domain,
        string $email,
        ?int $expiresAt,
        string $privateKeyBase64,
        string $tier = 'pro'
    ): string {
        $privateKey = base64_decode($privateKeyBase64, true);
        if ($privateKey === false || strlen($privateKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new \InvalidArgumentException('Invalid Ed25519 private key.');
        }

        $normalizedDomain = $this->normalizeDomain($domain);
        $normalizedPlugin = strtolower(trim($pluginId));

        $payload = [
            'plugin'     => $normalizedPlugin,
            'domain'     => $normalizedDomain,
            'email'      => strtolower(trim($email)),
            'issued_at'  => time(),
            'expires_at' => $expiresAt,
            'tier'       => $tier,
        ];

        $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $payloadB64  = $this->base64UrlEncode($payloadJson);
        $signature   = sodium_crypto_sign_detached($payloadB64, $privateKey);
        $sigB64      = $this->base64UrlEncode($signature);

        $slugPrefix = strtoupper(str_replace('-', '', preg_replace('/[^a-zA-Z0-9\-]/', '', $normalizedPlugin)));

        return "CP-{$slugPrefix}-{$payloadB64}.{$sigB64}";
    }

    /**
     * Verify a signed domain-locked plugin license key using Ed25519 public key.
     *
     * @return array{valid: bool, reason: string, domain: string, payload: ?array}
     */
    public function verifySignedKey(
        ?string $licenseKey,
        string $expectedPluginId,
        ?string $publicKeyBase64,
        ?string $currentDomain = null
    ): array {
        $activeDomain = $this->normalizeDomain($currentDomain ?? $this->getCurrentDomain());

        if (empty($licenseKey)) {
            return [
                'valid'   => false,
                'reason'  => 'No license key configured. Please activate your plugin license.',
                'domain'  => $activeDomain,
                'payload' => null,
            ];
        }

        if (empty($publicKeyBase64)) {
            return [
                'valid'   => false,
                'reason'  => 'Plugin public verification key is missing.',
                'domain'  => $activeDomain,
                'payload' => null,
            ];
        }

        $publicKey = base64_decode($publicKeyBase64, true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return [
                'valid'   => false,
                'reason'  => 'Plugin public verification key is corrupted.',
                'domain'  => $activeDomain,
                'payload' => null,
            ];
        }

        $trimmed = trim($licenseKey);
        if (! preg_match('/^CP-[A-Z0-9]+-([A-Za-z0-9\-_]+)\.([A-Za-z0-9\-_]+)$/', $trimmed, $matches)) {
            return [
                'valid'   => false,
                'reason'  => 'Invalid license key format.',
                'domain'  => $activeDomain,
                'payload' => null,
            ];
        }

        $payloadB64 = $matches[1];
        $sigB64     = $matches[2];
        $signature  = $this->base64UrlDecode($sigB64);

        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return [
                'valid'   => false,
                'reason'  => 'Invalid license signature encoding.',
                'domain'  => $activeDomain,
                'payload' => null,
            ];
        }

        if (! sodium_crypto_sign_verify_detached($signature, $payloadB64, $publicKey)) {
            return [
                'valid'   => false,
                'reason'  => 'Invalid license signature. The key may be tampered or forged.',
                'domain'  => $activeDomain,
                'payload' => null,
            ];
        }

        $payloadJson = $this->base64UrlDecode($payloadB64);
        $payload     = $payloadJson !== false ? json_decode($payloadJson, true) : null;

        if (! is_array($payload)) {
            return [
                'valid'   => false,
                'reason'  => 'License payload could not be decoded.',
                'domain'  => $activeDomain,
                'payload' => null,
            ];
        }

        // Plugin ID match check
        $licensedPlugin = strtolower(trim((string) ($payload['plugin'] ?? '')));
        if ($licensedPlugin !== strtolower(trim($expectedPluginId))) {
            return [
                'valid'   => false,
                'reason'  => "This license key is issued for [{$licensedPlugin}], not [{$expectedPluginId}].",
                'domain'  => $activeDomain,
                'payload' => $payload,
            ];
        }

        // Expiry check (null = lifetime)
        $expiresAt = $payload['expires_at'] ?? null;
        if ($expiresAt !== null && is_numeric($expiresAt) && time() > (int) $expiresAt) {
            $expiredDate = date('Y-m-d', (int) $expiresAt);
            return [
                'valid'   => false,
                'reason'  => "License expired on {$expiredDate}. Please renew to continue.",
                'domain'  => $activeDomain,
                'payload' => $payload,
            ];
        }

        // Domain lock check
        $licensedDomain = $this->normalizeDomain((string) ($payload['domain'] ?? ''));
        if (! $this->domainMatches($activeDomain, $licensedDomain)) {
            return [
                'valid'   => false,
                'reason'  => "Domain mismatch! This license is locked to [{$licensedDomain}], cannot run on [{$activeDomain}].",
                'domain'  => $activeDomain,
                'payload' => $payload,
            ];
        }

        return [
            'valid'   => true,
            'reason'  => 'License is valid and active.',
            'domain'  => $activeDomain,
            'payload' => $payload,
        ];
    }

    /**
     * Resolve current application host/domain.
     */
    public function getCurrentDomain(): string
    {
        if (! app()->runningInConsole() && app()->bound('request')) {
            try {
                $host = request()->getHost();
                if (! empty($host)) {
                    return $this->normalizeDomain($host);
                }
            } catch (\Throwable $e) {
                // Fallback to app.url
            }
        }

        $appUrlHost = parse_url((string) config('app.url', 'http://localhost'), PHP_URL_HOST);

        return $this->normalizeDomain($appUrlHost ?: 'localhost');
    }

    /**
     * Normalize domain by lowercasing, stripping scheme/path/port and leading www.
     */
    public function normalizeDomain(string $domain): string
    {
        $domain = trim(strtolower($domain));

        if (str_contains($domain, '://')) {
            $domain = (string) parse_url($domain, PHP_URL_HOST);
        }

        // Strip trailing path or port
        $domain = explode('/', $domain)[0];
        $domain = preg_replace('/:\d+$/', '', $domain);

        if (str_starts_with($domain, 'www.')) {
            $domain = substr($domain, 4);
        }

        return trim($domain, '. ');
    }

    /**
     * Check whether the current domain matches the licensed domain pattern.
     * Supports exact match and wildcard (*.example.com).
     */
    protected function domainMatches(string $currentDomain, string $licensedDomain): bool
    {
        if (empty($licensedDomain) || empty($currentDomain)) {
            return false;
        }

        if ($licensedDomain === $currentDomain) {
            return true;
        }

        // Allow wildcard match like *.example.com
        if (str_starts_with($licensedDomain, '*.')) {
            $base = substr($licensedDomain, 2);
            if ($currentDomain === $base || str_ends_with($currentDomain, '.' . $base)) {
                return true;
            }
        }

        return false;
    }

    protected function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    protected function base64UrlDecode(string $data): string|false
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($data, '-_', '+/'), true);
    }
}
