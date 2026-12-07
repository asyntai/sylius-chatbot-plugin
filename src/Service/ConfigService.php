<?php

declare(strict_types=1);

/**
 * Asyntai - AI Chatbot for Sylius
 *
 * @category  Asyntai
 * @package   AsyntaiSyliusChatbotPlugin
 * @author    Asyntai <hello@asyntai.com>
 * @copyright Copyright (c) Asyntai
 * @license   MIT License
 */

namespace Asyntai\SyliusChatbotPlugin\Service;

use Asyntai\SyliusChatbotPlugin\Repository\AsyntaiConfigRepository;

class ConfigService
{
    private const KEY_SITE_ID = 'site_id';
    private const KEY_SCRIPT_URL = 'script_url';
    private const KEY_ACCOUNT_EMAIL = 'account_email';

    /** Signing secret of the store feed. Never printed into a page. */
    public const KEY_FEED_TOKEN = 'feed_token';
    /** A token parked at Asyntai while the owner is still signing in. */
    public const KEY_PENDING_TOKEN = 'pending_token';
    /** '1' or '0': share the catalogue and shop information. */
    public const KEY_SHARE = 'share';
    /** Which channel's catalogue, prices and texts are shared. */
    public const KEY_CHANNEL = 'channel_code';
    public const KEY_STATE = 'state';
    public const KEY_STATE_AT = 'state_at';

    private const DEFAULT_SCRIPT_URL = 'https://asyntai.com/static/js/chat-widget.js';
    private const DEFAULT_ORIGIN = 'https://asyntai.com';

    /** The name Asyntai shows for this connection. */
    public const PLATFORM = 'sylius';

    public function __construct(
        private readonly AsyntaiConfigRepository $configRepository
    ) {
    }

    public function getSiteId(): ?string
    {
        return $this->configRepository->getValue(self::KEY_SITE_ID);
    }

    public function getScriptUrl(): string
    {
        return $this->configRepository->getValue(self::KEY_SCRIPT_URL) ?? self::DEFAULT_SCRIPT_URL;
    }

    public function getAccountEmail(): ?string
    {
        return $this->configRepository->getValue(self::KEY_ACCOUNT_EMAIL);
    }

    public function isConnected(): bool
    {
        $siteId = $this->getSiteId();
        return $siteId !== null && $siteId !== '';
    }

    public function saveSettings(string $siteId, ?string $scriptUrl = null, ?string $accountEmail = null): void
    {
        $this->configRepository->setValue(self::KEY_SITE_ID, $siteId);

        if ($scriptUrl !== null && $scriptUrl !== '') {
            $this->configRepository->setValue(self::KEY_SCRIPT_URL, $scriptUrl);
        }

        if ($accountEmail !== null) {
            $this->configRepository->setValue(self::KEY_ACCOUNT_EMAIL, $accountEmail);
        }
    }

    /**
     * Forget the connection and the feed token. The widget stops showing and
     * the feed refuses every request. The sharing choices stay, so connecting
     * again shares the same things.
     */
    public function resetSettings(): void
    {
        foreach ([
            self::KEY_SITE_ID, self::KEY_SCRIPT_URL, self::KEY_ACCOUNT_EMAIL,
            self::KEY_FEED_TOKEN, self::KEY_PENDING_TOKEN, self::KEY_STATE, self::KEY_STATE_AT,
        ] as $key) {
            $this->configRepository->deleteByKey($key);
        }
    }

    public function get(string $key): string
    {
        return (string) $this->configRepository->getValue($key);
    }

    public function set(string $key, string $value): void
    {
        $this->configRepository->setValue($key, $value);
    }

    public function forget(string $key): void
    {
        $this->configRepository->deleteByKey($key);
    }

    /** Sharing is on unless the owner switched it off. */
    public function shareWanted(): bool
    {
        return $this->get(self::KEY_SHARE) !== '0';
    }

    public function isSharing(): bool
    {
        return $this->shareWanted() && $this->get(self::KEY_FEED_TOKEN) !== '';
    }

    /** @return string[] the live token, plus the parked one during a sign-in */
    public function acceptedTokens(): array
    {
        return array_values(array_filter([
            $this->get(self::KEY_FEED_TOKEN),
            $this->get(self::KEY_PENDING_TOKEN),
        ], static fn (string $token): bool => $token !== ''));
    }

    /** Where the sign-in window opens. A test system may point elsewhere. */
    public static function origin(): string
    {
        return self::cleanOrigin(self::env('ASYNTAI_CHATBOT_ORIGIN'), self::DEFAULT_ORIGIN);
    }

    /** Where this server sends its own requests. Normally the same as origin(). */
    public static function apiOrigin(): string
    {
        return self::cleanOrigin(self::env('ASYNTAI_CHATBOT_API_ORIGIN'), self::origin());
    }

    private static function env(string $name): string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value) ? $value : '';
    }

    private static function cleanOrigin(string $raw, string $fallback): string
    {
        $value = rtrim(trim($raw), '/');

        return preg_match('#^https?://[^/\s]+$#i', $value) ? $value : $fallback;
    }
}
