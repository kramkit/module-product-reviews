<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Migration;

use InvalidArgumentException;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use RuntimeException;
use XMLWriter;

class GoogleFeed
{
    private const SCHEMA = 'https://www.google.com/shopping/reviews/schema/product/2.5/product_reviews.xsd';

    public function __construct(
        private readonly Catalog $catalog,
        private readonly Export $export,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductHelper $productHelper,
        private readonly ScopeConfigInterface $config,
        private readonly ResourceConnection $resource,
        private readonly UrlInterface $url,
        private readonly Normalize $normalize,
        private readonly PrivateFiles $files
    ) {
    }

    public function write(string $storeCode, string $publisher, ?string $ratingCode, $output): array
    {
        if (!class_exists(XMLWriter::class)) {
            throw new RuntimeException('Enable the PHP XMLWriter extension for Google feed export.');
        }
        if (mb_strlen($publisher) > 160 || !$this->xmlText($publisher)) {
            throw new InvalidArgumentException('Provide the enrolled publisher name.');
        }
        $store = $this->catalog->store($storeCode);
        $storeId = (int)$store->getId();
        if (!$store->getIsActive() || !$this->config->isSetFlag('catalog/review/active', ScopeInterface::SCOPE_STORE, $storeCode)) {
            throw new InvalidArgumentException('The store view and Magento product reviews must both be active.');
        }
        $baseUrl = (string)$this->config->getValue('web/secure/base_url', ScopeInterface::SCOPE_STORE, $storeCode);
        if (!$this->normalize->httpsUrl($baseUrl)) {
            throw new InvalidArgumentException('The store view requires a public HTTPS base URL.');
        }
        $host = (string)parse_url($baseUrl, PHP_URL_HOST);
        $counts = ['exported' => 0, 'excluded_imported' => 0, 'excluded_rating' => 0, 'excluded_product' => 0, 'excluded_text' => 0];
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('feed');
        $xml->writeAttributeNs('xsi', 'noNamespaceSchemaLocation', 'http://www.w3.org/2001/XMLSchema-instance', self::SCHEMA);
        $xml->writeElement('version', '2.5');
        $xml->startElement('publisher');
        $xml->writeElement('name', $publisher);
        $xml->endElement();

        foreach ($this->export->rows($store, 'magento-native', approvedOnly: true) as $row) {
            if ($row['provenance'] !== 'magento_native') {
                $counts['excluded_imported']++;
                continue;
            }
            $votes = $row['public_votes'];
            if ($ratingCode !== null) {
                $votes = array_values(array_filter($votes, static fn(array $vote): bool => $vote['code'] === $ratingCode));
            }
            if (count($votes) !== 1) {
                $counts['excluded_rating']++;
                continue;
            }
            if (!$this->xmlText($row['detail']) || !$this->xmlText($row['nickname'])
                || ($row['title'] !== '' && !$this->xmlText($row['title']))) {
                $counts['excluded_text']++;
                continue;
            }
            $links = $this->links($row, $storeId, (int)$store->getWebsiteId(), $host);
            if ($links === null) {
                $counts['excluded_product']++;
                continue;
            }
            if ($counts['exported'] === 0) {
                $xml->startElement('reviews');
            }
            $this->review($xml, $row, $votes[0]['value'], $links, $this->incentivized($row['native_review_id']));
            $this->files->write($output, $xml->flush());
            $counts['exported']++;
        }

        if ($counts['exported'] === 0) {
            throw new RuntimeException('The store view contains no eligible product reviews.');
        }
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();
        $this->files->write($output, $xml->flush());
        return $counts;
    }

    private function links(array $row, int $store, int $website, string $host): ?array
    {
        try {
            $product = $this->products->getById($row['product_id'], false, $store);
        } catch (NoSuchEntityException) {
            return null;
        }
        if (!$product instanceof Product || !$this->productHelper->canShow($product)
            || !in_array($website, array_map('intval', $product->getWebsiteIds()), true)
            || $row['sku'] === null || !$this->xmlText($row['sku'])) {
            return null;
        }
        $productUrl = $product->getUrlModel()->getUrl($product, ['_secure' => true, '_nosid' => true, '_ignore_category' => true]);
        $reviewUrl = $this->url->getUrl('review/product/view', [
            '_scope' => $store, '_secure' => true, '_nosid' => true, 'id' => $row['native_review_id'],
        ]);
        foreach ([$productUrl, $reviewUrl] as $url) {
            if (!$this->normalize->httpsUrl($url) || strcasecmp((string)parse_url($url, PHP_URL_HOST), $host) !== 0) {
                return null;
            }
        }
        return [$productUrl, $reviewUrl];
    }

    private function review(XMLWriter $xml, array $row, int $rating, array $links, bool $incentivized): void
    {
        [$productUrl, $reviewUrl] = $links;
        $xml->startElement('review');
        $xml->writeElement('review_id', $row['native_review_id']);
        $xml->startElement('reviewer');
        $xml->writeElement('name', $row['nickname']);
        $xml->endElement();
        $xml->writeElement('review_language', $row['language']);
        $xml->writeElement('review_timestamp', $row['created_at']);
        if ($row['title'] !== '') {
            $xml->writeElement('title', $row['title']);
        }
        $xml->writeElement('content', $row['detail']);
        $xml->startElement('review_url');
        $xml->writeAttribute('type', 'singleton');
        $xml->text($reviewUrl);
        $xml->endElement();
        $xml->startElement('ratings');
        $xml->startElement('overall');
        $xml->writeAttribute('min', '1');
        $xml->writeAttribute('max', '5');
        $xml->text((string)$rating);
        $xml->endElement();
        $xml->endElement();
        $xml->startElement('products');
        $xml->startElement('product');
        $xml->startElement('product_ids');
        $xml->startElement('offer_ids');
        $xml->writeElement('offer_id', $row['sku']);
        $xml->endElement();
        $xml->endElement();
        $xml->writeElement('product_url', $productUrl);
        $xml->endElement();
        $xml->endElement();
        if ($incentivized) {
            $xml->writeElement('is_incentivized_review', 'true');
        }
        $xml->endElement();
    }

    private function incentivized(string $id): bool
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_review_invitation_proof');
        if (!$connection->isTableExists($table)) {
            return false;
        }
        return trim((string)$connection->fetchOne(
            $connection->select()->from($table, 'incentive_disclosure')->where('review_id = ?', $id)
        )) !== '';
    }

    private function xmlText(string $value): bool
    {
        return trim($value) !== ''
            && preg_match('/\A[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]+\z/u', $value) === 1;
    }
}
