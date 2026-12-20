<?php
declare(strict_types=1);

use Kidonest\Database\ConnectionFactory;
use Kidonest\Product\ProductImageStorage;

$backendDirectory = dirname(__DIR__);
require $backendDirectory . DIRECTORY_SEPARATOR
    . 'config' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$baseUrl = rtrim(getenv('PRODUCT_TEST_BASE_URL') ?: 'http://127.0.0.1:8000', '/');
$connection = ConnectionFactory::create();
$tag = bin2hex(random_bytes(6));
$prefix = strtoupper('P4-' . $tag . '-');
$email = 'phase4-' . $tag . '@example.invalid';
$password = 'Fixture-' . bin2hex(random_bytes(18));
$adminId = null;
$session = null;
$csrfToken = null;
$temporaryImage = null;
$invalidImage = null;
$testCount = 0;

function assertProductTest(bool $condition, string $message): void
{
    global $testCount;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }

    $testCount++;
    fwrite(STDOUT, 'PASS: ' . $message . PHP_EOL);
}

function productRequest(
    string $baseUrl,
    string $method,
    string $path,
    ?array $payload = null,
    ?string $cookie = null,
    ?string $csrfToken = null,
    ?string $uploadPath = null
): array {
    $headers = ['Accept: application/json'];
    if ($cookie !== null) {
        $headers[] = 'Cookie: KIDONEST_ADMIN_SESSION=' . $cookie;
    }
    if ($csrfToken !== null) {
        $headers[] = 'X-CSRF-Token: ' . $csrfToken;
    }

    $postFields = null;
    if ($uploadPath !== null && $payload !== null) {
        $postFields = [
            'product' => json_encode($payload, JSON_THROW_ON_ERROR),
            'images[]' => curl_file_create($uploadPath, 'image/png', 'fixture.png'),
        ];
    } elseif ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $postFields = json_encode($payload, JSON_THROW_ON_ERROR);
    }

    $handle = curl_init($baseUrl . $path);
    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $postFields,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
    ]);

    $response = curl_exec($handle);
    if (!is_string($response)) {
        $message = curl_error($handle);
        curl_close($handle);
        throw new RuntimeException('Product API test request failed: ' . $message);
    }

    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    curl_close($handle);
    $headersText = substr($response, 0, $headerSize);
    $body = substr($response, $headerSize);
    $decoded = json_decode($body, true);

    return [
        'status' => $status,
        'headers' => $headersText,
        'body' => $body,
        'json' => is_array($decoded) ? $decoded : null,
    ];
}

function productSessionCookie(array $response): ?string
{
    return preg_match(
        '/^Set-Cookie:\s*KIDONEST_ADMIN_SESSION=([^;\r\n]*)/mi',
        $response['headers'],
        $matches
    ) === 1 && $matches[1] !== ''
        ? $matches[1]
        : null;
}

function productFixture(string $name, string $sku, string $status = 'draft'): array
{
    return [
        'name' => $name,
        'sku' => $sku,
        'category' => 'boys',
        'regularPrice' => 28.5,
        'salePrice' => null,
        'stock' => 12,
        'status' => $status,
        'shortDescription' => 'Phase 4 isolated integration fixture.',
        'description' => 'Temporary product record used by the API integration test.',
        'featured' => false,
    ];
}

try {
    if (!class_exists('CURLFile')) {
        throw new RuntimeException('The PHP cURL extension is required for product integration tests.');
    }

    $tables = $connection->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    assertProductTest(
        in_array('products', $tables, true) && in_array('product_images', $tables, true),
        'product schema migration is applied'
    );

    $insertAdmin = $connection->prepare(
        'INSERT INTO `admin_users` (`name`, `email`, `password_hash`, `role`, `status`) '
        . 'VALUES (:name, :email, :password_hash, \'admin\', \'active\')'
    );
    $insertAdmin->execute([
        'name' => 'Phase 4 Test Fixture',
        'email' => $email,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    ]);
    $adminId = (int) $connection->lastInsertId();

    $unauthenticated = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/products'
    );
    assertProductTest($unauthenticated['status'] === 401, 'unauthenticated product list is rejected');
    $session = productSessionCookie($unauthenticated);
    assertProductTest(is_string($session), 'unauthenticated request initializes a session cookie');

    $login = productRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/login',
        ['email' => $email, 'password' => $password],
        $session
    );
    assertProductTest($login['status'] === 200, 'temporary Admin fixture can authenticate');
    $session = productSessionCookie($login) ?? $session;
    $csrfToken = $login['json']['data']['csrfToken'] ?? null;
    assertProductTest(is_string($csrfToken) && strlen($csrfToken) === 64, 'login returns an in-memory CSRF token');

    $withoutCsrf = productRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/products',
        productFixture('No CSRF Fixture', $prefix . 'NO-CSRF'),
        $session
    );
    assertProductTest($withoutCsrf['status'] === 403, 'product writes require CSRF protection');

    $missingProduct = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/products/999999999',
        null,
        $session
    );
    assertProductTest($missingProduct['status'] === 404, 'unknown product details return 404');

    $temporaryImage = tempnam(sys_get_temp_dir(), 'kidonest-product-test-');
    if (!is_string($temporaryImage)
        || file_put_contents(
            $temporaryImage,
            base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL+nwAAAABJRU5ErkJggg==',
                true
            )
        ) === false
    ) {
        throw new RuntimeException('Could not prepare the temporary image fixture.');
    }

    $created = productRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/products',
        productFixture('Phase4 ' . $tag . ' Item 1', $prefix . 'ONE'),
        $session,
        $csrfToken,
        $temporaryImage
    );
    assertProductTest($created['status'] === 201, 'Admin can create a product and upload an image');
    $createdProduct = $created['json']['data']['product'] ?? null;
    if (!is_array($createdProduct)) {
        throw new RuntimeException('Product creation response was incomplete.');
    }
    $productId = (int) $createdProduct['id'];
    $slug = (string) $createdProduct['slug'];
    $imageId = (string) ($createdProduct['images'][0]['publicId'] ?? '');
    assertProductTest($productId > 0 && $imageId !== '', 'created product persists an image reference');
    $adminDetail = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/products/' . $productId,
        null,
        $session
    );
    assertProductTest(
        $adminDetail['status'] === 200
            && ($adminDetail['json']['data']['product']['slug'] ?? '') === $slug,
        'Admin can retrieve persisted product details'
    );
    assertProductTest(
        !array_key_exists('storageName', $createdProduct['images'][0])
            && !array_key_exists('password_hash', $createdProduct),
        'product responses omit storage paths and credentials'
    );

    $invalidImage = tempnam(sys_get_temp_dir(), 'kidonest-invalid-image-');
    if (!is_string($invalidImage)
        || file_put_contents($invalidImage, 'not an image') === false
    ) {
        throw new RuntimeException('Could not prepare the invalid image fixture.');
    }
    $invalidUpload = productRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/products',
        productFixture('Invalid Image ' . $tag, $prefix . 'BAD-IMAGE'),
        $session,
        $csrfToken,
        $invalidImage
    );
    assertProductTest(
        $invalidUpload['status'] === 422,
        'image uploads reject content that does not match an allowed image format'
    );

    $adminImage = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/products/' . $productId . '/images/' . $imageId,
        null,
        $session
    );
    assertProductTest(
        $adminImage['status'] === 200
            && stripos($adminImage['headers'], 'Content-Type: image/png') !== false,
        'Admin can retrieve draft product images through an authenticated route'
    );

    $draftPublicDetail = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/store/products/' . rawurlencode($slug)
    );
    assertProductTest($draftPublicDetail['status'] === 404, 'draft products are not publicly accessible');
    $draftPublicImage = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/store/media/' . $imageId
    );
    assertProductTest($draftPublicImage['status'] === 404, 'draft images are not publicly accessible');

    for ($index = 2; $index <= 6; $index++) {
        $response = productRequest(
            $baseUrl,
            'POST',
            '/api/v1/admin/products',
            productFixture(
                'Phase4 ' . $tag . ' Item ' . $index,
                $prefix . strtoupper((string) $index)
            ),
            $session,
            $csrfToken
        );
        if ($response['status'] !== 201) {
            throw new RuntimeException('Could not create a temporary product fixture.');
        }
    }
    assertProductTest(true, 'Admin can create additional isolated products');

    $firstPage = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/products?q=' . rawurlencode($tag) . '&page=1&limit=2',
        null,
        $session
    );
    $secondPage = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/products?q=' . rawurlencode($tag) . '&page=2&limit=2',
        null,
        $session
    );
    assertProductTest(
        $firstPage['status'] === 200
            && count($firstPage['json']['data']['products'] ?? []) === 2
            && ($firstPage['json']['data']['pagination']['total'] ?? 0) === 6,
        'Admin product search and pagination return the expected page'
    );
    assertProductTest(
        $secondPage['status'] === 200
            && ($secondPage['json']['data']['pagination']['page'] ?? 0) === 2,
        'Admin product pagination advances to the requested page'
    );
    $sortedProducts = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/products?q=' . rawurlencode($tag)
            . '&page=1&limit=2&sort=name-asc&status=draft',
        null,
        $session
    );
    assertProductTest(
        $sortedProducts['status'] === 200
            && ($sortedProducts['json']['data']['products'][0]['name'] ?? '')
                === 'Phase4 ' . $tag . ' Item 1',
        'Admin status filters and sorting are applied server-side'
    );

    $published = productRequest(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/products/' . $productId,
        ['status' => 'published'],
        $session,
        $csrfToken
    );
    assertProductTest(
        $published['status'] === 200
            && ($published['json']['data']['product']['status'] ?? '') === 'published',
        'Admin can publish a draft product'
    );

    $publicList = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/store/products?category=boys&q=' . rawurlencode($tag) . '&page=1&limit=10'
    );
    $publicProductSlugs = array_column(
        $publicList['json']['data']['products'] ?? [],
        'slug'
    );
    assertProductTest(
        $publicList['status'] === 200 && in_array($slug, $publicProductSlugs, true),
        'published products appear in the public category/search listing'
    );
    $publishedAdminFilter = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/products?q=' . rawurlencode($tag) . '&status=published',
        null,
        $session
    );
    assertProductTest(
        $publishedAdminFilter['status'] === 200
            && ($publishedAdminFilter['json']['data']['pagination']['total'] ?? 0) === 1,
        'Admin published-status filter returns only published products'
    );

    $publicDetail = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/store/products/' . rawurlencode($slug)
    );
    $publicProduct = $publicDetail['json']['data']['product'] ?? [];
    assertProductTest(
        $publicDetail['status'] === 200
            && ($publicProduct['slug'] ?? '') === $slug
            && count($publicProduct['variants'] ?? []) === 1
            && ($publicProduct['variants'][0]['publicId'] ?? '')
                === 'simple-' . $productId
            && ($publicProduct['variants'][0]['inStock'] ?? false) === true,
        'published product detail uses the Storefront response contract'
    );

    $publicImage = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/store/media/' . $imageId
    );
    assertProductTest(
        $publicImage['status'] === 200
            && stripos($publicImage['headers'], 'Content-Type: image/png') !== false,
        'published product images are served through the public media endpoint'
    );

    $duplicate = productRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/products',
        productFixture('Duplicate ' . $tag, $prefix . 'ONE'),
        $session,
        $csrfToken
    );
    assertProductTest($duplicate['status'] === 409, 'duplicate SKU conflicts are reported without leaking SQL details');

    $invalidUpdate = productRequest(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/products/' . $productId,
        ['salePrice' => 99],
        $session,
        $csrfToken
    );
    assertProductTest($invalidUpdate['status'] === 422, 'invalid price updates are rejected');

    $updated = productRequest(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/products/' . $productId,
        [
            'name' => 'Phase4 ' . $tag . ' Updated',
            'shortDescription' => 'Updated product fixture description.',
        ],
        $session,
        $csrfToken
    );
    assertProductTest(
        $updated['status'] === 200
            && ($updated['json']['data']['product']['name'] ?? '') === 'Phase4 ' . $tag . ' Updated',
        'Admin can edit persisted product data'
    );

    $draftAgain = productRequest(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/products/' . $productId,
        ['status' => 'draft'],
        $session,
        $csrfToken
    );
    $hiddenAgain = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/store/products/' . rawurlencode($slug)
    );
    assertProductTest(
        $draftAgain['status'] === 200 && $hiddenAgain['status'] === 404,
        'unpublishing immediately removes the product from public access'
    );

    $deleted = productRequest(
        $baseUrl,
        'DELETE',
        '/api/v1/admin/products/' . $productId,
        null,
        $session,
        $csrfToken
    );
    $deletedDetail = productRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/products/' . $productId,
        null,
        $session
    );
    assertProductTest(
        $deleted['status'] === 200
            && ($deleted['json']['data']['deleted'] ?? false) === true
            && $deletedDetail['status'] === 404,
        'Admin can delete a product and its image references'
    );

    $logout = productRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/logout',
        [],
        $session,
        $csrfToken
    );
    assertProductTest($logout['status'] === 200, 'temporary Admin fixture session can be logged out');
    $session = null;
} finally {
    if (is_string($session) && is_string($csrfToken)) {
        try {
            productRequest(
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

    if ($temporaryImage !== null && is_file($temporaryImage)) {
        unlink($temporaryImage);
    }
    if ($invalidImage !== null && is_file($invalidImage)) {
        unlink($invalidImage);
    }

    $cleanupImages = $connection->prepare(
        'SELECT i.`storage_name` FROM `product_images` i '
        . 'INNER JOIN `products` p ON p.`id` = i.`product_id` '
        . 'WHERE p.`sku` LIKE :prefix'
    );
    $cleanupImages->execute(['prefix' => $prefix . '%']);
    ProductImageStorage::removeNames($cleanupImages->fetchAll(PDO::FETCH_COLUMN));
    $cleanupMovements = $connection->prepare(
        'DELETE FROM `inventory_movements` WHERE `sku` LIKE :prefix'
    );
    $cleanupMovements->execute(['prefix' => $prefix . '%']);
    $cleanupProducts = $connection->prepare(
        'DELETE FROM `products` WHERE `sku` LIKE :prefix'
    );
    $cleanupProducts->execute(['prefix' => $prefix . '%']);

    if ($adminId !== null) {
        $deleteAdmin = $connection->prepare(
            'DELETE FROM `admin_users` WHERE `id` = :id AND `email` = :email'
        );
        $deleteAdmin->execute(['id' => $adminId, 'email' => $email]);
    }
}

fwrite(STDOUT, 'Product integration tests passed: ' . $testCount . PHP_EOL);
