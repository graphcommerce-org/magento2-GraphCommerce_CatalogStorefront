<?php
/**
 * The HTTP cache gate. Run from the Magento root with Serve GraphQL on, the
 * storefront key set and the prices feed indexer on schedule; exits 1 on a
 * failure.
 *
 * A public catalog GET is cacheable on the document path; a keyed request
 * never is. Then a price change goes through the scheduled feed view, as the
 * indexer cron runs it, and the next public GET must answer what the core path
 * answers: the feed write waits for the index refresh before it purges the
 * product's cache tags, so no request between the purge and the refresh can
 * put the old price back into the page cache.
 */
declare(strict_types=1);

use GraphCommerce\CatalogStorefront\Model\Config;
use GraphCommerce\CatalogStorefront\Model\Mode;
use GraphCommerce\CatalogStorefront\Model\StorefrontKey;
use GraphCommerce\CatalogStorefrontGraphQl\Model\Parity\Picks;
use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Mview\ProcessorInterface;
use Magento\Store\Model\StoreManagerInterface;

require getcwd() . '/app/bootstrap.php';
$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$objectManager->get(State::class)->setAreaCode(FrontNameResolver::AREA_CODE);
$store = $objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
$config = $objectManager->get(Config::class);
if (!$config->serveGraphQl() || $config->key() === '') {
    throw new RuntimeException('Enable Serve GraphQL and configure the storefront key.');
}
$picks = $objectManager->get(Picks::class);
$sku = $picks->skus('simple', 1)[0] ?? null;
$category = $picks->categoryId('any');
if ($sku === null || $category === null) {
    throw new RuntimeException('The HTTP cache gate requires a visible simple product and a category.');
}
$endpoint = $argv[1] ?? 'http://127.0.0.1:8080/graphql';

$request = static function (string $query, ?string $mode) use ($endpoint, $store, $config, $argv): array {
    $headers = [];
    $curl = curl_init($endpoint . '?' . http_build_query(['query' => $query]));
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => !in_array('--insecure', $argv, true),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Store: ' . $store->getCode(),
            ...($mode === null ? [] : [StorefrontKey::HEADER . ': ' . $config->key(), Mode::HEADER . ': ' . $mode]),
        ],
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($key))] = trim($value);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($curl);
    $response = is_string($body) ? json_decode($body, true) : null;
    if (curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200 || !empty($response['errors']) || !isset($response['data'])) {
        throw new RuntimeException("$query: expected a successful catalog response.");
    }

    return [$headers, $response];
};
// The built-in page cache sends no-store to the client and the policy Magento set in
// X-Magento-Cache-Control (developer mode).
$policy = static fn(array $headers): string => $headers['x-magento-cache-control'] ?? $headers['cache-control'] ?? '';
$cacheable = static fn(array $headers): bool => !str_contains($policy($headers), 'no-store')
    && str_contains($policy($headers), 'public');

$queries = [
    'products' => '{products(filter:{sku:{eq:' . json_encode($sku) . '}}){items{sku}}}',
    'categories' => '{categories(filters:{ids:{eq:"' . $category . '"}}){items{uid}}}',
];
foreach ($queries as $name => $query) {
    foreach (['public' => null, 'keyed documents' => Mode::DOCUMENTS, 'keyed core' => Mode::CORE] as $context => $mode) {
        foreach ([1, 2] as $attempt) {
            [$headers, $response] = $request($query, $mode);
            $label = "$name $context $attempt";
            if (empty($response['data'][$name]['items'])) {
                throw new RuntimeException("$label: expected catalog items.");
            }
            if ($cacheable($headers) !== ($mode === null)) {
                throw new RuntimeException("$label: unexpected cache policy ({$policy($headers)}): " . json_encode($headers));
            }
            if ($mode === null && $attempt === 2 && ($headers['x-magento-cache-debug'] ?? 'HIT') !== 'HIT') {
                throw new RuntimeException("$label: the repeated request missed the page cache.");
            }
            if ($mode !== null && ($response['extensions']['catalogStorefront']['mode'] ?? null) !== $mode) {
                throw new RuntimeException("$label: response uses the wrong catalog mode.");
            }
            echo "PASS $label\n";
        }
    }
}

$price = '{products(filter:{sku:{eq:' . json_encode($sku) . '}}){items{price_range{minimum_price{final_price{value}}}}}}';
$products = $objectManager->get(ProductRepositoryInterface::class);
$product = $products->get($sku);
$original = (float)$product->getPrice();
$change = static function (float $value) use ($objectManager, $products, $sku): void {
    $products->save($products->get($sku, true)->setPrice($value));
    $objectManager->get(ProcessorInterface::class)->update();
};
try {
    $request($price, null);
    $request($price, null);
    $change(round($original + 1, 2));
    [, $public] = $request($price, null);
    [, $core] = $request($price, Mode::CORE);
    if ($public['data'] !== $core['data']) {
        throw new RuntimeException('price change: the public response is stale: '
            . json_encode($public['data']) . ' against ' . json_encode($core['data']));
    }
    echo "PASS price change\n";
} finally {
    $change($original);
}
