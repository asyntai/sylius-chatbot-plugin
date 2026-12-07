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

namespace Asyntai\SyliusChatbotPlugin\Controller;

use Asyntai\SyliusChatbotPlugin\Service\ConfigService;
use Asyntai\SyliusChatbotPlugin\Service\StoreFeed;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The store feed Asyntai reads (store feed v1). The only public address of
 * this plugin: it answers signed requests only and refuses every other one.
 */
final class FeedController
{
    private const CLOCK_SKEW = 300;

    public function __construct(
        private readonly ConfigService $config,
        private readonly StoreFeed $feed,
    ) {
    }

    #[Route('/asyntai/feed', name: 'asyntai_feed_products', methods: ['GET'])]
    public function products(Request $request): JsonResponse
    {
        $refused = $this->refuse($request);
        if ($refused !== null) {
            return $refused;
        }
        $channel = $this->feed->channel($this->config->get(ConfigService::KEY_CHANNEL));
        $base = $request->getSchemeAndHttpHost() . $request->getBasePath();
        $pagesUrl = $request->getSchemeAndHttpHost() . $request->getBaseUrl() . '/asyntai/feed/pages';

        $store = [
            'name' => $channel !== null ? (string) $channel->getName() : 'Sylius',
            'url' => $base,
            'currency' => $channel !== null ? (string) $channel->getBaseCurrency()?->getCode() : '',
            'version' => 'Sylius',
            'pages_url' => $pagesUrl,
        ];

        if ($channel === null || !$this->config->shareWanted()) {
            // Switched off: an empty catalogue, so Asyntai removes what it read before.
            return $this->answer(['ok' => true, 'store' => $store, 'page' => 1, 'pages' => 0, 'total' => 0, 'categories' => [], 'products' => []]);
        }

        $ids = trim((string) $request->query->get('ids', ''));
        if ($ids !== '') {
            $wanted = array_slice(array_filter(array_map('trim', explode(',', $ids)), 'strlen'), 0, StoreFeed::MAX_IDS);
            $found = $this->feed->productsById($channel, $base, $wanted);

            return $this->answer(['ok' => true, 'store' => $store, 'page' => 1, 'pages' => 1, 'total' => count($found), 'products' => $found]);
        }

        [$page, $size] = $this->paging($request);
        $total = $this->feed->countProducts($channel);
        $answer = [
            'ok' => true,
            'store' => $store,
            'page' => $page,
            'pages' => (int) ceil($total / $size),
            'total' => $total,
            'products' => $this->feed->products($channel, $base, ($page - 1) * $size, $size),
        ];
        if ($page === 1) {
            $answer['categories'] = $this->feed->categories($channel);
        }

        return $this->answer($answer);
    }

    #[Route('/asyntai/feed/pages', name: 'asyntai_feed_pages', methods: ['GET'])]
    public function pages(Request $request): JsonResponse
    {
        $refused = $this->refuse($request);
        if ($refused !== null) {
            return $refused;
        }
        $channel = $this->feed->channel($this->config->get(ConfigService::KEY_CHANNEL));
        $base = $request->getSchemeAndHttpHost() . $request->getBasePath();
        $all = ($channel !== null && $this->config->shareWanted()) ? $this->feed->pages($channel, $base) : [];
        [$page, $size] = $this->paging($request);

        return $this->answer([
            'ok' => true,
            'page' => $page,
            'pages' => (int) ceil(count($all) / $size),
            'total' => count($all),
            'items' => array_values(array_slice($all, ($page - 1) * $size, $size)),
        ]);
    }

    /** A 403 answer for anything that is not a fresh, correctly signed request. */
    private function refuse(Request $request): ?JsonResponse
    {
        $tokens = $this->config->acceptedTokens();
        if ($tokens === []) {
            return $this->answer(['ok' => false, 'error' => 'This shop is not connected.'], 403);
        }
        $query = $request->query;
        $page = (string) $query->get('page', '');
        $limit = (string) $query->get('limit', '');
        $ids = (string) $query->get('ids', '');
        $ts = (string) $query->get('ts', '');
        $sig = strtolower((string) $query->get('sig', ''));

        if ($ts === '' || !ctype_digit($ts)) {
            return $this->answer(['ok' => false, 'error' => 'Missing timestamp.'], 403);
        }
        if (abs(time() - (int) $ts) > self::CLOCK_SKEW) {
            return $this->answer(['ok' => false, 'error' => 'The request has expired.'], 403);
        }
        // Signed over the raw values, in this order, before any defaults.
        $signed = 'page=' . $page . '&limit=' . $limit . '&ids=' . $ids . '&ts=' . $ts;
        foreach ($tokens as $token) {
            if ($sig !== '' && hash_equals(hash_hmac('sha256', $signed, $token), $sig)) {
                return null;
            }
        }

        return $this->answer(['ok' => false, 'error' => 'Bad signature.'], 403);
    }

    /** @return array{0:int,1:int} */
    private function paging(Request $request): array
    {
        $page = max(1, (int) $request->query->get('page', '1'));
        $size = (int) $request->query->get('limit', '0');
        if ($size < 1 || $size > StoreFeed::MAX_PAGE_SIZE) {
            $size = StoreFeed::PAGE_SIZE;
        }

        return [$page, $size];
    }

    private function answer(array $body, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($body, $status);
        $response->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
