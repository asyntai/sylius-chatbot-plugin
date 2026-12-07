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

namespace Asyntai\SyliusChatbotPlugin\Controller\Admin;

use Asyntai\SyliusChatbotPlugin\Service\AsyntaiHttp;
use Asyntai\SyliusChatbotPlugin\Service\ConfigService;
use Asyntai\SyliusChatbotPlugin\Service\StoreFeed;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The settings screen and the connect handshake behind it.
 *
 * Every call needs a signed-in administrator and this screen's CSRF token.
 * Asyntai is only called from this server; the admin page never loads code
 * from Asyntai.
 */
#[Route('/admin/asyntai')]
class SettingsController extends AbstractController
{
    private const CSRF_ID = 'asyntai_admin';
    /** How long a sign-in may take, in seconds. */
    private const STATE_TTL = 900;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly StoreFeed $feed,
    ) {
    }

    #[Route('/settings', name: 'asyntai_admin_settings', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessAdmin();
        $config = $this->configService;
        $channel = $this->feed->channel($config->get(ConfigService::KEY_CHANNEL));

        return $this->render('@AsyntaiSyliusChatbotPlugin/Admin/settings.html.twig', [
            'siteId' => $config->getSiteId(),
            'accountEmail' => $config->getAccountEmail(),
            'scriptUrl' => $config->getScriptUrl(),
            'isConnected' => $config->isConnected(),
            'sharing' => $config->shareWanted(),
            'needsReconnect' => $config->isConnected() && $config->shareWanted() && $config->get(ConfigService::KEY_FEED_TOKEN) === '',
            'channels' => $this->feed->channelChoices(),
            'channelCode' => $channel !== null ? (string) $channel->getCode() : '',
        ]);
    }

    /** Start a sign-in. With sharing on, a fresh feed token is parked at Asyntai first. */
    #[Route('/api/prepare', name: 'asyntai_admin_api_prepare', methods: ['POST'])]
    public function prepare(Request $request): JsonResponse
    {
        $denied = $this->check($request);
        if ($denied !== null) {
            return $denied;
        }
        $config = $this->configService;
        $state = ConfigService::PLATFORM . '_' . bin2hex(random_bytes(12));
        $siteUrl = $request->getSchemeAndHttpHost() . $request->getBasePath();

        if ($config->shareWanted()) {
            $token = bin2hex(random_bytes(24));
            $body = AsyntaiHttp::postJson(ConfigService::apiOrigin() . '/api/v1/wp-search/stage/', [
                'state' => $state,
                'platform' => ConfigService::PLATFORM,
                'feed_protocol' => 'store_feed_v1',
                // A chatbot install never unlocks the paid search bar.
                'product' => 'chat',
                'site_url' => $siteUrl,
                'feed_url' => $this->generateUrl('asyntai_feed_products', [], UrlGeneratorInterface::ABSOLUTE_URL),
                'feed_token' => $token,
            ]);
            if ($body === null) {
                return $this->json(['ok' => false, 'error' => 'unreachable']);
            }
            // Asyntai starts reading at sign-in, so the feed accepts this
            // token while the sign-in is still open.
            $config->set(ConfigService::KEY_PENDING_TOKEN, $token);
        } else {
            $config->forget(ConfigService::KEY_PENDING_TOKEN);
        }
        $config->set(ConfigService::KEY_STATE, $state);
        $config->set(ConfigService::KEY_STATE_AT, (string) time());

        $user = $this->getUser();
        $email = $user !== null && method_exists($user, 'getEmail') ? (string) $user->getEmail() : '';
        $url = ConfigService::origin() . '/wp-auth?' . http_build_query([
            'state' => $state,
            'platform' => ConfigService::PLATFORM,
            'product' => 'chat',
            'site_url' => $siteUrl,
            'wp_email' => $email,
            'lang' => substr($request->getLocale(), 0, 2),
        ]);

        return $this->json(['ok' => true, 'state' => $state, 'url' => $url]);
    }

    /** Has the owner finished signing in? The result is stored here, server side. */
    #[Route('/api/poll', name: 'asyntai_admin_api_poll', methods: ['POST'])]
    public function poll(Request $request): JsonResponse
    {
        $denied = $this->check($request);
        if ($denied !== null) {
            return $denied;
        }
        $config = $this->configService;
        $state = trim((string) ($this->payload($request)['state'] ?? ''));
        if ($state === '' || $state !== $config->get(ConfigService::KEY_STATE)) {
            return $this->json(['ok' => false, 'error' => 'unknown']);
        }
        if (time() - (int) $config->get(ConfigService::KEY_STATE_AT) > self::STATE_TTL) {
            return $this->json(['ok' => false, 'error' => 'expired']);
        }

        $body = AsyntaiHttp::get(ConfigService::apiOrigin() . '/api/v1/wp-search/connect-status/?state=' . rawurlencode($state), 10);
        $decoded = $body === null ? null : json_decode($body, true);
        $data = is_array($decoded) && !empty($decoded['ready']) && is_array($decoded['data'] ?? null) ? $decoded['data'] : null;
        $siteId = trim((string) ($data['site_id'] ?? ''));
        if ($data === null || !preg_match('/^[A-Za-z0-9_-]{6,64}$/', $siteId)) {
            return $this->json(['ok' => true, 'ready' => false]);
        }

        $scriptUrl = trim((string) ($data['script_url'] ?? ''));
        $config->saveSettings(
            $siteId,
            preg_match('#^https://#i', $scriptUrl) ? $scriptUrl : null,
            mb_substr(trim((string) ($data['account_email'] ?? '')), 0, 255)
        );
        $pending = $config->get(ConfigService::KEY_PENDING_TOKEN);
        if ($pending !== '') {
            $config->set(ConfigService::KEY_FEED_TOKEN, $pending);
            $config->set(ConfigService::KEY_SHARE, '1');
            $config->forget(ConfigService::KEY_PENDING_TOKEN);
        }
        $config->forget(ConfigService::KEY_STATE);
        $config->forget(ConfigService::KEY_STATE_AT);

        return $this->json(['ok' => true, 'ready' => true]);
    }

    /** Switch sharing on or off, and choose the channel. */
    #[Route('/api/share', name: 'asyntai_admin_api_share', methods: ['POST'])]
    public function share(Request $request): JsonResponse
    {
        $denied = $this->check($request);
        if ($denied !== null) {
            return $denied;
        }
        $data = $this->payload($request);
        $on = !empty($data['enabled']);
        $this->configService->set(ConfigService::KEY_SHARE, $on ? '1' : '0');

        $code = (string) ($data['channel'] ?? '');
        if ($code !== '' && array_key_exists($code, $this->feed->channelChoices())) {
            $this->configService->set(ConfigService::KEY_CHANNEL, $code);
        }

        return $this->json([
            'ok' => true,
            'enabled' => $on,
            // Connected before sharing existed: Asyntai has no token yet.
            'needs_connect' => $on && $this->configService->isConnected() && $this->configService->get(ConfigService::KEY_FEED_TOKEN) === '',
        ]);
    }

    /** What Asyntai says about its last read of the shared catalogue. */
    #[Route('/api/status', name: 'asyntai_admin_api_status', methods: ['POST'])]
    public function status(Request $request): JsonResponse
    {
        $denied = $this->check($request);
        if ($denied !== null) {
            return $denied;
        }
        $siteId = (string) $this->configService->getSiteId();
        if ($siteId === '' || !$this->configService->isSharing()) {
            return $this->json(['ok' => true, 'sync' => null]);
        }
        $body = AsyntaiHttp::get(ConfigService::apiOrigin() . '/api/v1/search-widget/status/?widget_id=' . rawurlencode($siteId), 8);
        $decoded = $body === null ? null : json_decode($body, true);
        $sync = is_array($decoded) && is_array($decoded['sync'] ?? null) ? $decoded['sync'] : null;

        return $this->json(['ok' => true, 'sync' => $sync === null ? null : [
            'status' => (string) ($sync['status'] ?? ''),
            'count' => (int) ($sync['count'] ?? 0),
        ]]);
    }

    /** Forget the connection. The feed token goes with it. */
    #[Route('/api/reset', name: 'asyntai_admin_api_reset', methods: ['POST'])]
    public function reset(Request $request): JsonResponse
    {
        $denied = $this->check($request);
        if ($denied !== null) {
            return $denied;
        }
        $this->configService->resetSettings();

        return $this->json(['ok' => true, 'success' => true]);
    }

    // ------------------------------------------------------------------

    private function denyUnlessAdmin(): void
    {
        if (!$this->isGranted('ROLE_ADMINISTRATION_ACCESS')) {
            throw $this->createAccessDeniedException();
        }
    }

    /** Admin session and this screen's CSRF token, or a 403 answer. */
    private function check(Request $request): ?JsonResponse
    {
        if (!$this->isGranted('ROLE_ADMINISTRATION_ACCESS')) {
            return $this->json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $token = (string) $request->headers->get('X-Asyntai-Csrf', '');
        if (!$this->isCsrfTokenValid(self::CSRF_ID, $token)) {
            return $this->json(['ok' => false, 'error' => 'csrf'], 403);
        }

        return null;
    }

    private function payload(Request $request): array
    {
        $data = json_decode((string) $request->getContent(), true);

        return is_array($data) ? $data : [];
    }
}
