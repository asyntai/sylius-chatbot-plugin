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

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;
use Sylius\Component\Core\Model\TaxonInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What the store feed shares (Asyntai store feed v1).
 *
 * Only what a visitor of the chosen channel can see: enabled products that
 * are in that channel, with the price that channel shows, and the shop's own
 * shipping, payment and contact details. No customer data, no orders, no
 * cost prices.
 */
final class StoreFeed
{
    public const PAGE_SIZE = 100;
    public const MAX_PAGE_SIZE = 250;
    public const MAX_IDS = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ChannelRepositoryInterface $channelRepository,
        private readonly UrlGeneratorInterface $router,
        private readonly string $productClass,
        private readonly string $productTaxonClass,
        private readonly string $shippingMethodClass,
        private readonly string $paymentMethodClass,
    ) {
    }

    /** The configured channel, or the first enabled one. */
    public function channel(string $code): ?ChannelInterface
    {
        if ($code !== '') {
            $channel = $this->channelRepository->findOneByCode($code);
            if ($channel instanceof ChannelInterface && $channel->isEnabled()) {
                return $channel;
            }
        }
        foreach ($this->channelRepository->findBy(['enabled' => true], ['id' => 'ASC']) as $channel) {
            if ($channel instanceof ChannelInterface) {
                return $channel;
            }
        }

        return null;
    }

    /** @return array<string,string> code => name, for the settings screen */
    public function channelChoices(): array
    {
        $out = [];
        foreach ($this->channelRepository->findBy(['enabled' => true], ['id' => 'ASC']) as $channel) {
            if ($channel instanceof ChannelInterface) {
                $out[(string) $channel->getCode()] = (string) $channel->getName();
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Products
    // ------------------------------------------------------------------

    private function productQuery(ChannelInterface $channel): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->select('p')
            ->from($this->productClass, 'p')
            ->innerJoin('p.channels', 'ch')
            ->andWhere('ch = :channel')
            ->andWhere('p.enabled = true')
            ->setParameter('channel', $channel)
            ->orderBy('p.id', 'ASC');
    }

    public function countProducts(ChannelInterface $channel): int
    {
        return (int) $this->productQuery($channel)
            ->select('COUNT(DISTINCT p.id)')
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return array<int,array<string,mixed>> */
    public function products(ChannelInterface $channel, string $base, int $offset, int $limit): array
    {
        $products = $this->productQuery($channel)
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $this->records($channel, $base, $products);
    }

    /** @param string[] $ids @return array<int,array<string,mixed>> */
    public function productsById(ChannelInterface $channel, string $base, array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }
        $products = $this->productQuery($channel)
            ->andWhere('p.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        return $this->records($channel, $base, $products);
    }

    /** @param ProductInterface[] $products */
    private function records(ChannelInterface $channel, string $base, array $products): array
    {
        $out = [];
        foreach ($products as $product) {
            if ($product instanceof ProductInterface) {
                $record = $this->record($channel, $base, $product);
                if ($record !== null) {
                    $out[] = $record;
                }
            }
        }
        $this->em->clear();

        return $out;
    }

    private function record(ChannelInterface $channel, string $base, ProductInterface $product): ?array
    {
        $locale = $this->locale($channel);
        $translation = $product->getTranslation($locale);
        $name = trim((string) $translation->getName());
        if ($name === '') {
            return null;
        }

        // Variants a visitor can buy in this channel, in the shop's own order.
        $variants = [];
        foreach ($product->getEnabledVariants() as $variant) {
            if ($variant instanceof ProductVariantInterface && $variant->getChannelPricingForChannel($channel) !== null) {
                $variants[] = $variant;
            }
        }

        $record = [
            'id' => (string) $product->getId(),
            'name' => $name,
            'url' => $this->productUrl($translation->getSlug(), $locale),
            'currency' => (string) $channel->getBaseCurrency()?->getCode(),
        ];

        $description = $this->plain((string) $translation->getDescription());
        $short = $this->plain((string) $translation->getShortDescription());
        if ($short !== '' && !str_contains($description, $short)) {
            $description = trim($short . "\n\n" . $description);
        }
        if (count($variants) > 1) {
            $description = trim($description . "\n\nVariants: " . implode('; ', array_map(
                fn (ProductVariantInterface $v): string => $this->variantLine($v, $channel, $locale),
                $variants
            )));
        }
        if ($description !== '') {
            $record['description'] = $description;
        }

        $first = $variants[0] ?? null;
        if ($first !== null) {
            $pricing = $first->getChannelPricingForChannel($channel);
            $price = $pricing?->getPrice();
            $original = $pricing?->getOriginalPrice();
            if ($price !== null) {
                // Sylius keeps the price a visitor pays in "price" and the
                // price before a catalogue promotion in "originalPrice".
                if ($original !== null && $original > $price) {
                    $record['price'] = $original / 100;
                    $record['special'] = $price / 100;
                } else {
                    $record['price'] = $price / 100;
                }
            }
            $record['sku'] = (string) $first->getCode();
        }

        $tracked = $variants !== [];
        $stock = 0;
        foreach ($variants as $variant) {
            if (!$variant->isTracked()) {
                $tracked = false;
                break;
            }
            $stock += max(0, (int) $variant->getOnHand() - (int) $variant->getOnHold());
        }
        if ($tracked) {
            $record['quantity'] = $stock;
            if ($stock <= 0) {
                $record['stock_status'] = 'Out of stock';
            }
        }

        $image = $product->getImages()->first();
        if ($image !== false && $image !== null && (string) $image->getPath() !== '') {
            $record['image_url'] = rtrim($base, '/') . '/media/image/' . ltrim((string) $image->getPath(), '/');
        }

        $categories = [];
        foreach ($product->getTaxons() as $taxon) {
            if ($taxon instanceof TaxonInterface && $taxon->isEnabled()) {
                $categories[] = (string) $taxon->getTranslation($locale)->getName();
            }
        }
        if ($categories !== []) {
            $record['categories'] = array_values(array_unique(array_filter($categories)));
        }

        return $record;
    }

    private function variantLine(ProductVariantInterface $variant, ChannelInterface $channel, string $locale): string
    {
        $name = trim((string) $variant->getTranslation($locale)->getName());
        if ($name === '') {
            $options = [];
            foreach ($variant->getOptionValues() as $value) {
                $options[] = (string) $value->getTranslation($locale)->getValue();
            }
            $name = implode(', ', array_filter($options));
        }
        if ($name === '') {
            $name = (string) $variant->getCode();
        }
        $line = $name;
        $price = $variant->getChannelPricingForChannel($channel)?->getPrice();
        if ($price !== null) {
            $line .= ' ' . number_format($price / 100, 2, '.', '') . ' ' . (string) $channel->getBaseCurrency()?->getCode();
        }
        if ($variant->isTracked() && ((int) $variant->getOnHand() - (int) $variant->getOnHold()) <= 0) {
            $line .= ' (out of stock)';
        }

        return $line;
    }

    /** @return array<int,array<string,mixed>> */
    public function categories(ChannelInterface $channel): array
    {
        $locale = $this->locale($channel);
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(pt.taxon) AS taxon_id, COUNT(DISTINCT p.id) AS products')
            ->from($this->productTaxonClass, 'pt')
            ->innerJoin('pt.product', 'p')
            ->innerJoin('p.channels', 'ch')
            ->andWhere('ch = :channel')
            ->andWhere('p.enabled = true')
            ->setParameter('channel', $channel)
            ->groupBy('pt.taxon')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['taxon_id']] = (int) $row['products'];
        }
        if ($counts === []) {
            return [];
        }

        $taxons = $this->em->createQueryBuilder()
            ->select('t')
            ->from($this->taxonClass(), 't')
            ->andWhere('t.id IN (:ids)')
            ->setParameter('ids', array_keys($counts))
            ->getQuery()
            ->getResult();

        $out = [];
        foreach ($taxons as $taxon) {
            if (!$taxon instanceof TaxonInterface || !$taxon->isEnabled()) {
                continue;
            }
            $translation = $taxon->getTranslation($locale);
            $entry = [
                'name' => (string) $translation->getName(),
                'products' => $counts[(int) $taxon->getId()] ?? 0,
            ];
            $slug = (string) $translation->getSlug();
            if ($slug !== '') {
                $entry['url'] = $this->url('sylius_shop_product_index', ['slug' => $slug, '_locale' => $locale]);
            }
            $description = $this->plain((string) $translation->getDescription());
            if ($description !== '') {
                $entry['description'] = $description;
            }
            $out[] = $entry;
        }
        $this->em->clear();

        return $out;
    }

    private function taxonClass(): string
    {
        return $this->em->getClassMetadata($this->productTaxonClass)->getAssociationTargetClass('taxon');
    }

    // ------------------------------------------------------------------
    // Shop information pages
    // ------------------------------------------------------------------

    /** @return array<int,array<string,string>> */
    public function pages(ChannelInterface $channel, string $base): array
    {
        $locale = $this->locale($channel);
        $currency = (string) $channel->getBaseCurrency()?->getCode();
        $code = (string) $channel->getCode();
        $items = [];

        $lines = [];
        foreach ($this->enabledMethods($this->shippingMethodClass, $channel) as $method) {
            $translation = $method->getTranslation($locale);
            $line = (string) $translation->getName();
            $config = (array) $method->getConfiguration();
            $amount = $config[$code]['amount'] ?? null;
            if (is_numeric($amount)) {
                $price = number_format(((int) $amount) / 100, 2, '.', '') . ' ' . $currency;
                $line .= ': ' . ($method->getCalculator() === 'per_unit_rate' ? $price . ' per item' : $price);
            }
            $zone = $method->getZone();
            if ($zone !== null && (string) $zone->getName() !== '') {
                $line .= ' (delivers to ' . $zone->getName() . ')';
            }
            $description = $this->plain((string) $translation->getDescription());
            if ($description !== '') {
                $line .= '. ' . $description;
            }
            $lines[] = '- ' . $line;
        }
        if ($lines !== []) {
            $items[] = $this->page('Shipping methods', $base, "Shipping methods in this shop:\n" . implode("\n", $lines));
        }

        $lines = [];
        foreach ($this->enabledMethods($this->paymentMethodClass, $channel) as $method) {
            $translation = $method->getTranslation($locale);
            $line = (string) $translation->getName();
            $description = $this->plain((string) $translation->getDescription());
            if ($description !== '') {
                $line .= ': ' . $description;
            }
            $instructions = $this->plain((string) $translation->getInstructions());
            if ($instructions !== '') {
                $line .= ' ' . $instructions;
            }
            $lines[] = '- ' . $line;
        }
        if ($lines !== []) {
            $items[] = $this->page('Payment methods', $base, "Payment methods in this shop:\n" . implode("\n", $lines));
        }

        $contact = [];
        if ((string) $channel->getContactEmail() !== '') {
            $contact[] = 'Email: ' . $channel->getContactEmail();
        }
        if (method_exists($channel, 'getContactPhoneNumber') && (string) $channel->getContactPhoneNumber() !== '') {
            $contact[] = 'Phone: ' . $channel->getContactPhoneNumber();
        }
        $billing = $channel->getShopBillingData();
        if ($billing !== null) {
            $address = array_filter([
                (string) $billing->getCompany(),
                (string) $billing->getStreet(),
                trim((string) $billing->getPostcode() . ' ' . (string) $billing->getCity()),
                (string) $billing->getCountryCode(),
            ]);
            if ($address !== []) {
                $contact[] = 'Address: ' . implode(', ', $address);
            }
        }
        if ($contact !== []) {
            $items[] = $this->page('Contact', $this->url('sylius_shop_contact_request', ['_locale' => $locale]) ?: $base,
                'Contact ' . $channel->getName() . ":\n" . implode("\n", $contact));
        }

        return $items;
    }

    /** @return iterable<object> enabled shipping or payment methods of the channel */
    private function enabledMethods(string $class, ChannelInterface $channel): iterable
    {
        return $this->em->createQueryBuilder()
            ->select('m')
            ->from($class, 'm')
            ->innerJoin('m.channels', 'ch')
            ->andWhere('ch = :channel')
            ->andWhere('m.enabled = true')
            ->setParameter('channel', $channel)
            ->orderBy('m.position', 'ASC')
            ->getQuery()
            ->getResult();
    }

    private function page(string $title, string $url, string $content): array
    {
        return ['type' => 'page', 'title' => $title, 'url' => $url, 'content' => $content];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function locale(ChannelInterface $channel): string
    {
        return (string) ($channel->getDefaultLocale()?->getCode() ?? 'en_US');
    }

    private function productUrl(?string $slug, string $locale): string
    {
        return $slug ? $this->url('sylius_shop_product_show', ['slug' => $slug, '_locale' => $locale]) : '';
    }

    private function url(string $route, array $params): string
    {
        try {
            return $this->router->generate($route, $params, UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (\Throwable) {
            return '';
        }
    }

    private function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text);
        $text = preg_replace("/ *\n */", "\n", (string) $text);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", (string) $text));
    }
}
