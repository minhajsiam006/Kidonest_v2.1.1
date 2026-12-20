<?php
declare(strict_types=1);

use Kidonest\Database\ConnectionFactory;

$backendDirectory = dirname(__DIR__);
require $backendDirectory . DIRECTORY_SEPARATOR
    . 'config' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$baseUrl = rtrim(getenv('PHASE6_TEST_BASE_URL') ?: 'http://127.0.0.1:8000', '/');
$connection = ConnectionFactory::create();
$tag = strtoupper(bin2hex(random_bytes(5)));
$prefix = 'P6-' . $tag . '-';
$email = 'phase6-' . strtolower($tag) . '@example.invalid';
$password = 'Fixture-' . bin2hex(random_bytes(18));
$adminId = null;
$session = null;
$csrfToken = null;
$testCount = 0;

function assertPhase6(bool $condition, string $message): void
{
    global $testCount;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }

    $testCount++;
    fwrite(STDOUT, 'PASS: ' . $message . PHP_EOL);
}

function phase6Request(
    string $baseUrl,
    string $method,
    string $path,
    ?array $payload = null,
    ?string $cookie = null,
    ?string $csrf = null,
    array $extraHeaders = []
): array {
    $headers = ['Accept: application/json'];
    if ($cookie !== null) {
        $headers[] = 'Cookie: KIDONEST_ADMIN_SESSION=' . $cookie;
    }
    if ($csrf !== null) {
        $headers[] = 'X-CSRF-Token: ' . $csrf;
    }
    foreach ($extraHeaders as $name => $value) {
        $headers[] = $name . ': ' . $value;
    }
    $body = null;
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
    }

    $handle = curl_init($baseUrl . $path);
    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
    ]);
    $response = curl_exec($handle);
    if (!is_string($response)) {
        $message = curl_error($handle);
        curl_close($handle);
        throw new RuntimeException('Phase 6 API request failed: ' . $message);
    }
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    curl_close($handle);
    $headersText = substr($response, 0, $headerSize);
    $bodyText = substr($response, $headerSize);
    $decoded = json_decode($bodyText, true);

    return [
        'status' => $status,
        'headers' => $headersText,
        'json' => is_array($decoded) ? $decoded : null,
    ];
}

function phase6Cookie(array $response): ?string
{
    return preg_match(
        '/^Set-Cookie:\s*KIDONEST_ADMIN_SESSION=([^;\r\n]*)/mi',
        $response['headers'],
        $matches
    ) === 1 && $matches[1] !== ''
        ? $matches[1]
        : null;
}

function phase6ConcurrentOut(
    string $baseUrl,
    int $variantId,
    string $session,
    string $csrf,
    string $tag
): array {
    $multi = curl_multi_init();
    $handles = [];
    for ($index = 1; $index <= 2; $index++) {
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'Cookie: KIDONEST_ADMIN_SESSION=' . $session,
            'X-CSRF-Token: ' . $csrf,
            'Idempotency-Key: ' . sprintf(
                'a7d29e4a-0e22-4cfb-a1%02d-%012d',
                $index,
                (int) hexdec(substr($tag, 0, 8)) + $index
            ),
        ];
        $handle = curl_init($baseUrl . '/api/v1/admin/inventory/adjustments');
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode([
                'itemType' => 'variant',
                'itemId' => $variantId,
                'type' => 'OUT',
                'quantity' => 4,
                'reason' => 'Concurrent stock test',
            ], JSON_THROW_ON_ERROR),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
        ]);
        curl_multi_add_handle($multi, $handle);
        $handles[] = $handle;
    }

    do {
        $status = curl_multi_exec($multi, $active);
        if ($status > CURLM_OK) {
            throw new RuntimeException('Concurrent stock requests could not be executed.');
        }
        if ($active > 0) {
            curl_multi_select($multi, 1.0);
        }
    } while ($active > 0);

    $responses = [];
    foreach ($handles as $handle) {
        $responses[] = [
            'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'body' => json_decode((string) curl_multi_getcontent($handle), true),
        ];
        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
    }
    curl_multi_close($multi);

    return $responses;
}

try {
    if (!class_exists('CURLFile') || !function_exists('curl_multi_init')) {
        throw new RuntimeException('The PHP cURL extension is required for Phase 6 integration tests.');
    }
    $tables = $connection->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    assertPhase6(
        in_array('product_variants', $tables, true)
            && in_array('product_skus', $tables, true)
            && in_array('inventory_movements', $tables, true),
        'variant and inventory migration tables exist'
    );

    $category = $connection->query(
        'SELECT `slug` FROM `categories` WHERE `status` = \'active\' ORDER BY `id` LIMIT 1'
    )->fetchColumn();
    if (!is_string($category)) {
        throw new RuntimeException('An active category is required for the integration fixture.');
    }

    $insertAdmin = $connection->prepare(
        'INSERT INTO `admin_users` (`name`, `email`, `password_hash`, `role`, `status`) '
        . 'VALUES (:name, :email, :password_hash, \'admin\', \'active\')'
    );
    $insertAdmin->execute([
        'name' => 'Phase 6 Test Admin',
        'email' => $email,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    ]);
    $adminId = (int) $connection->lastInsertId();

    $unauthenticated = phase6Request(
        $baseUrl,
        'GET',
        '/api/v1/admin/inventory'
    );
    assertPhase6($unauthenticated['status'] === 401, 'unauthenticated inventory access is rejected');
    $session = phase6Cookie($unauthenticated);
    if (!is_string($session)) {
        throw new RuntimeException('The test session cookie was not initialized.');
    }

    $login = phase6Request(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/login',
        ['email' => $email, 'password' => $password],
        $session
    );
    assertPhase6($login['status'] === 200, 'temporary Admin can authenticate');
    $session = phase6Cookie($login) ?? $session;
    $csrfToken = $login['json']['data']['csrfToken'] ?? null;
    if (!is_string($csrfToken)) {
        throw new RuntimeException('The test session did not receive a CSRF token.');
    }

    $product = phase6Request(
        $baseUrl,
        'POST',
        '/api/v1/admin/products',
        [
            'name' => 'Phase6 ' . $tag . ' Variant fixture',
            'sku' => $prefix . 'BASE',
            'category' => $category,
            'regularPrice' => 35,
            'salePrice' => null,
            'stock' => 2,
            'status' => 'draft',
            'shortDescription' => 'Temporary Phase 6 integration fixture.',
            'description' => 'Test product that is removed after verification.',
            'featured' => false,
        ],
        $session,
        $csrfToken
    );
    assertPhase6($product['status'] === 201, 'Admin can create a product with an opening-stock ledger entry');
    $productData = $product['json']['data']['product'] ?? [];
    $productId = (int) ($productData['id'] ?? 0);
    $slug = (string) ($productData['slug'] ?? '');
    assertPhase6($productId > 0 && $slug !== '', 'created product exposes its public identifier');

    $variantSku = $prefix . 'VAR1';
    $variant = phase6Request(
        $baseUrl,
        'POST',
        '/api/v1/admin/products/' . $productId . '/variants',
        [
            'sku' => $variantSku,
            'sizeLabel' => '2Y',
            'colorName' => 'Sage',
            'optionValues' => ['Material' => 'Cotton'],
            'price' => 32,
            'salePrice' => 29,
            'stock' => 4,
            'status' => 'active',
        ],
        $session,
        $csrfToken
    );
    assertPhase6($variant['status'] === 201, 'Admin can create a size/color/option variant');
    $variantData = $variant['json']['data']['variant'] ?? [];
    $variantId = (int) ($variantData['id'] ?? 0);
    $publicVariantId = (string) ($variantData['publicId'] ?? '');
    assertPhase6(
        $variantId > 0 && preg_match('/^[a-f0-9]{32}$/D', $publicVariantId) === 1,
        'variant has a stable public ID for Storefront compatibility'
    );
    assertPhase6(
        ($variantData['inStock'] ?? false) === true
            && (float) ($variantData['price'] ?? 0) === 32.0
            && (float) ($variantData['salePrice'] ?? 0) === 29.0,
        'variant stock and effective prices are returned'
    );

    $duplicateSku = phase6Request(
        $baseUrl,
        'POST',
        '/api/v1/admin/products/' . $productId . '/variants',
        [
            'sku' => $prefix . 'BASE',
            'sizeLabel' => '3Y',
            'stock' => 0,
        ],
        $session,
        $csrfToken
    );
    assertPhase6($duplicateSku['status'] === 409, 'variant SKU is unique across products and variants');

    $duplicateOptions = phase6Request(
        $baseUrl,
        'POST',
        '/api/v1/admin/products/' . $productId . '/variants',
        [
            'sku' => $prefix . 'VAR2',
            'sizeLabel' => '2y',
            'colorName' => 'sage',
            'optionValues' => ['material' => 'cotton'],
        ],
        $session,
        $csrfToken
    );
    assertPhase6($duplicateOptions['status'] === 409, 'duplicate option combinations are rejected case-insensitively');

    $invalidOptions = phase6Request(
        $baseUrl,
        'POST',
        '/api/v1/admin/products/' . $productId . '/variants',
        [
            'sku' => $prefix . 'BAD',
            'optionValues' => [],
        ],
        $session,
        $csrfToken
    );
    assertPhase6($invalidOptions['status'] === 422, 'invalid variant option shapes are rejected');

    $stockThroughVariantEdit = phase6Request(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/products/' . $productId . '/variants/' . $variantId,
        ['stock' => 9],
        $session,
        $csrfToken
    );
    assertPhase6(
        $stockThroughVariantEdit['status'] === 422,
        'variant edits cannot bypass inventory movement history'
    );

    $publish = phase6Request(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/products/' . $productId,
        ['status' => 'published'],
        $session,
        $csrfToken
    );
    assertPhase6($publish['status'] === 200, 'product status update remains compatible with variants');
    $storefront = phase6Request(
        $baseUrl,
        'GET',
        '/api/v1/store/products/' . rawurlencode($slug)
    );
    $publicVariants = $storefront['json']['data']['product']['variants'] ?? [];
    assertPhase6(
        $storefront['status'] === 200
            && count($publicVariants) === 1
            && ($publicVariants[0]['publicId'] ?? '') === $publicVariantId
            && ($publicVariants[0]['sizeLabel'] ?? '') === '2Y'
            && ($publicVariants[0]['colorName'] ?? '') === 'Sage'
            && ($publicVariants[0]['optionValues']['Material'] ?? '') === 'Cotton'
            && ($publicVariants[0]['inStock'] ?? false) === true,
        'published Storefront detail includes active variant option and availability data'
    );
    assertPhase6(
        !array_key_exists('sku', $publicVariants[0])
            && !array_key_exists('stock', $publicVariants[0]),
        'public variant response omits internal SKU and exact stock quantity'
    );

    $missingCsrf = phase6Request(
        $baseUrl,
        'POST',
        '/api/v1/admin/inventory/adjustments',
        [],
        $session
    );
    assertPhase6($missingCsrf['status'] === 403, 'inventory writes enforce CSRF protection');

    $inventorySearch = phase6Request(
        $baseUrl,
        'GET',
        '/api/v1/admin/inventory?q=' . rawurlencode($tag),
        null,
        $session
    );
    $inventoryItems = $inventorySearch['json']['data']['items'] ?? [];
    assertPhase6(
        $inventorySearch['status'] === 200
            && count($inventoryItems) === 1
            && ($inventoryItems[0]['itemType'] ?? '') === 'variant',
        'inventory listing returns variant stock records for products with variants'
    );

    $adjustmentPath = '/api/v1/admin/inventory/adjustments';
    $increasePayload = [
        'itemType' => 'variant',
        'itemId' => $variantId,
        'type' => 'IN',
        'quantity' => 3,
        'reason' => 'Received shipment',
        'reference' => 'P6-' . $tag,
        'note' => 'Integration fixture restock',
        'lowStockThreshold' => 10,
    ];
    $idempotencyKey = 'a7d29e4a-0e22-4cfb-a1a1-'
        . str_pad(substr(strtolower($tag), 0, 12), 12, '0');
    $increase = phase6Request(
        $baseUrl,
        'POST',
        $adjustmentPath,
        $increasePayload,
        $session,
        $csrfToken,
        ['Idempotency-Key' => $idempotencyKey]
    );
    assertPhase6(
        $increase['status'] === 200
            && ($increase['json']['data']['stock'] ?? 0) === 7,
        'stock IN updates variant inventory transactionally'
    );
    $replay = phase6Request(
        $baseUrl,
        'POST',
        $adjustmentPath,
        $increasePayload,
        $session,
        $csrfToken,
        ['Idempotency-Key' => $idempotencyKey]
    );
    assertPhase6(
        $replay['status'] === 200
            && ($replay['json']['data']['replayed'] ?? false) === true
            && ($replay['json']['data']['stock'] ?? 0) === 7,
        'repeated stock requests with the same idempotency key do not double-apply'
    );
    $conflictingReplay = phase6Request(
        $baseUrl,
        'POST',
        $adjustmentPath,
        array_replace($increasePayload, ['quantity' => 2]),
        $session,
        $csrfToken,
        ['Idempotency-Key' => $idempotencyKey]
    );
    assertPhase6($conflictingReplay['status'] === 422, 'idempotency keys cannot be reused for a different request');

    $negative = phase6Request(
        $baseUrl,
        'POST',
        $adjustmentPath,
        [
            'itemType' => 'variant',
            'itemId' => $variantId,
            'type' => 'OUT',
            'quantity' => 8,
            'reason' => 'Damaged stock',
        ],
        $session,
        $csrfToken,
        ['Idempotency-Key' => 'a7d29e4a-0e22-4cfb-a1a2-000000000001']
    );
    assertPhase6($negative['status'] === 422, 'stock OUT cannot make inventory negative');

    $adjustToZero = phase6Request(
        $baseUrl,
        'POST',
        $adjustmentPath,
        [
            'itemType' => 'variant',
            'itemId' => $variantId,
            'type' => 'ADJUSTMENT',
            'quantity' => 0,
            'reason' => 'Cycle count correction',
        ],
        $session,
        $csrfToken,
        ['Idempotency-Key' => 'a7d29e4a-0e22-4cfb-a1a3-000000000002']
    );
    assertPhase6(
        $adjustToZero['status'] === 200
            && ($adjustToZero['json']['data']['stock'] ?? -1) === 0,
        'stock ADJUSTMENT can correctly set stock to zero'
    );

    $adjustToFive = phase6Request(
        $baseUrl,
        'POST',
        $adjustmentPath,
        [
            'itemType' => 'variant',
            'itemId' => $variantId,
            'type' => 'ADJUSTMENT',
            'quantity' => 5,
            'reason' => 'Cycle count correction',
        ],
        $session,
        $csrfToken,
        ['Idempotency-Key' => 'a7d29e4a-0e22-4cfb-a1a4-000000000003']
    );
    assertPhase6(
        $adjustToFive['status'] === 200
            && ($adjustToFive['json']['data']['stock'] ?? 0) === 5,
        'stock ADJUSTMENT can set a positive target quantity'
    );

    $concurrent = phase6ConcurrentOut($baseUrl, $variantId, $session, $csrfToken, $tag);
    $concurrentStatuses = array_column($concurrent, 'status');
    sort($concurrentStatuses);
    assertPhase6(
        $concurrentStatuses === [200, 422],
        'concurrent stock OUT requests serialize and reject the overdraw'
    );
    $itemDetails = phase6Request(
        $baseUrl,
        'GET',
        '/api/v1/admin/inventory/variant/' . $variantId,
        null,
        $session
    );
    assertPhase6(
        $itemDetails['status'] === 200
            && ($itemDetails['json']['data']['item']['stock'] ?? -1) === 1,
        'inventory details reflect the serialized final stock'
    );

    $history = phase6Request(
        $baseUrl,
        'GET',
        '/api/v1/admin/inventory/movements?itemType=variant&itemId=' . $variantId
            . '&page=1&limit=100',
        null,
        $session
    );
    $historyRows = $history['json']['data']['movements'] ?? [];
    assertPhase6(
        $history['status'] === 200
            && count($historyRows) === 5
            && ($historyRows[0]['actorName'] ?? '') === 'Phase 6 Test Admin',
        'movement history records stock operations, actor, and timestamps'
    );

    $lowStock = phase6Request(
        $baseUrl,
        'GET',
        '/api/v1/admin/inventory?q=' . rawurlencode($tag) . '&status=low-stock',
        null,
        $session
    );
    assertPhase6(
        $lowStock['status'] === 200
            && count($lowStock['json']['data']['items'] ?? []) === 1
            && ($lowStock['json']['data']['items'][0]['stockStatus'] ?? '') === 'low-stock',
        'inventory low-stock filtering uses the configured per-item threshold'
    );

    $inactive = phase6Request(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/products/' . $productId . '/variants/' . $variantId,
        ['status' => 'inactive'],
        $session,
        $csrfToken
    );
    assertPhase6($inactive['status'] === 200, 'variant status can be deactivated');
    $hiddenVariant = phase6Request(
        $baseUrl,
        'GET',
        '/api/v1/store/products/' . rawurlencode($slug)
    );
    assertPhase6(
        $hiddenVariant['status'] === 200
            && ($hiddenVariant['json']['data']['product']['variants'] ?? null) === [],
        'inactive variants are not exposed as purchasable Storefront options'
    );

    $reactivate = phase6Request(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/products/' . $productId . '/variants/' . $variantId,
        ['status' => 'active'],
        $session,
        $csrfToken
    );
    assertPhase6($reactivate['status'] === 200, 'variant status can be reactivated');
    $deletedVariant = phase6Request(
        $baseUrl,
        'DELETE',
        '/api/v1/admin/products/' . $productId . '/variants/' . $variantId,
        null,
        $session,
        $csrfToken
    );
    $preservedHistory = phase6Request(
        $baseUrl,
        'GET',
        '/api/v1/admin/inventory/movements?itemType=variant&itemId=' . $variantId,
        null,
        $session
    );
    assertPhase6(
        $deletedVariant['status'] === 200
            && count($preservedHistory['json']['data']['movements'] ?? []) === 5
            && ($preservedHistory['json']['data']['movements'][0]['sku'] ?? '') === $variantSku,
        'deleting a variant preserves its movement snapshots'
    );

    $simpleProduct = phase6Request(
        $baseUrl,
        'POST',
        '/api/v1/admin/products',
        [
            'name' => 'Phase6 ' . $tag . ' Simple fixture',
            'sku' => $prefix . 'SIMPLE',
            'category' => $category,
            'regularPrice' => 15,
            'salePrice' => null,
            'stock' => 2,
            'status' => 'published',
            'shortDescription' => 'Temporary simple product fixture.',
            'description' => '',
            'featured' => false,
        ],
        $session,
        $csrfToken
    );
    assertPhase6($simpleProduct['status'] === 201, 'simple products continue to work without variant rows');
    $simpleData = $simpleProduct['json']['data']['product'] ?? [];
    $simpleStorefront = phase6Request(
        $baseUrl,
        'GET',
        '/api/v1/store/products/' . rawurlencode((string) ($simpleData['slug'] ?? ''))
    );
    $simpleVariants = $simpleStorefront['json']['data']['product']['variants'] ?? [];
    assertPhase6(
        $simpleStorefront['status'] === 200
            && count($simpleVariants) === 1
            && ($simpleVariants[0]['publicId'] ?? '') === 'simple-' . ($simpleData['id'] ?? 0)
            && ($simpleVariants[0]['inStock'] ?? false) === true,
        'published simple product uses the compatible single-option Storefront contract'
    );

    $logout = phase6Request(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/logout',
        [],
        $session,
        $csrfToken
    );
    assertPhase6($logout['status'] === 200, 'temporary Admin session can log out');
    $session = null;
} finally {
    if (is_string($session) && is_string($csrfToken)) {
        try {
            phase6Request(
                $baseUrl,
                'POST',
                '/api/v1/admin/auth/logout',
                [],
                $session,
                $csrfToken
            );
        } catch (\Throwable) {
        }
    }

    $deleteMovements = $connection->prepare(
        'DELETE FROM `inventory_movements` WHERE `sku` LIKE :prefix'
    );
    $deleteMovements->execute(['prefix' => $prefix . '%']);
    $deleteProducts = $connection->prepare(
        'DELETE FROM `products` WHERE `sku` LIKE :prefix'
    );
    $deleteProducts->execute(['prefix' => $prefix . '%']);
    if ($adminId !== null) {
        $deleteAdmin = $connection->prepare(
            'DELETE FROM `admin_users` WHERE `id` = :id AND `email` = :email'
        );
        $deleteAdmin->execute(['id' => $adminId, 'email' => $email]);
    }
}

fwrite(STDOUT, 'Phase 6 integration tests passed: ' . $testCount . PHP_EOL);
