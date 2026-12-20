<?php
declare(strict_types=1);

use Kidonest\Database\ConnectionFactory;

$backendDirectory = dirname(__DIR__);
require $backendDirectory . DIRECTORY_SEPARATOR
    . 'config' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$baseUrl = rtrim(getenv('CATEGORY_TEST_BASE_URL') ?: 'http://127.0.0.1:8000', '/');
$connection = null;
$tag = bin2hex(random_bytes(6));
$slugPrefix = 'phase5-' . $tag;
$sku = strtoupper('P5-' . $tag . '-ITEM');
$email = 'phase5-' . $tag . '@example.invalid';
$password = 'Fixture-' . bin2hex(random_bytes(18));
$adminId = null;
$session = null;
$csrfToken = null;
$testCount = 0;
$exitCode = 0;

function assertCategoryTest(bool $condition, string $message): void
{
    global $testCount;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }

    $testCount++;
    fwrite(STDOUT, 'PASS: ' . $message . PHP_EOL);
}

function categoryRequest(
    string $baseUrl,
    string $method,
    string $path,
    ?array $payload = null,
    ?string $cookie = null,
    ?string $csrfToken = null
): array {
    $headers = ['Accept: application/json'];
    if ($cookie !== null) {
        $headers[] = 'Cookie: KIDONEST_ADMIN_SESSION=' . $cookie;
    }
    if ($csrfToken !== null) {
        $headers[] = 'X-CSRF-Token: ' . $csrfToken;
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
        throw new RuntimeException('Category API request failed: ' . $message);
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

function categorySessionCookie(array $response): ?string
{
    return preg_match(
        '/^Set-Cookie:\s*KIDONEST_ADMIN_SESSION=([^;\r\n]*)/mi',
        $response['headers'],
        $matches
    ) === 1 && $matches[1] !== ''
        ? $matches[1]
        : null;
}

function categoryFixture(string $name, string $slug, string $status = 'active'): array
{
    return [
        'name' => $name,
        'slug' => $slug,
        'description' => 'Temporary Phase 5 integration fixture.',
        'status' => $status,
        'parentId' => null,
    ];
}

try {
    if (!class_exists('CURLFile') || !function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required for category integration tests.');
    }
    $connection = ConnectionFactory::create();
    $tables = $connection->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('categories', $tables, true)) {
        throw new RuntimeException('Apply the categories migration before running this test.');
    }

    $insertAdmin = $connection->prepare(
        'INSERT INTO `admin_users` (`name`, `email`, `password_hash`, `role`, `status`) '
        . 'VALUES (:name, :email, :password_hash, \'admin\', \'active\')'
    );
    $insertAdmin->execute([
        'name' => 'Phase 5 Test Fixture',
        'email' => $email,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    ]);
    $adminId = (int) $connection->lastInsertId();

    $unauthenticated = categoryRequest($baseUrl, 'GET', '/api/v1/admin/categories');
    assertCategoryTest(
        $unauthenticated['status'] === 401,
        'unauthenticated category list is rejected'
    );
    $session = categorySessionCookie($unauthenticated);
    assertCategoryTest(is_string($session), 'unauthenticated request initializes a session cookie');

    $login = categoryRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/login',
        ['email' => $email, 'password' => $password],
        $session
    );
    assertCategoryTest($login['status'] === 200, 'temporary Admin fixture can authenticate');
    $session = categorySessionCookie($login) ?? $session;
    $csrfToken = $login['json']['data']['csrfToken'] ?? null;
    assertCategoryTest(
        is_string($csrfToken) && strlen($csrfToken) === 64,
        'login returns a CSRF token for category writes'
    );

    $withoutCsrf = categoryRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/categories',
        categoryFixture('No CSRF ' . $tag, $slugPrefix . '-no-csrf'),
        $session
    );
    assertCategoryTest($withoutCsrf['status'] === 403, 'category writes require CSRF protection');

    $parentPayload = categoryFixture('Phase5 ' . $tag . ' Parent', $slugPrefix . '-parent');
    $created = categoryRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/categories',
        $parentPayload,
        $session,
        $csrfToken
    );
    assertCategoryTest($created['status'] === 201, 'Admin can create a category');
    $parent = $created['json']['data']['category'] ?? null;
    if (!is_array($parent)) {
        throw new RuntimeException('Category creation response was incomplete.');
    }
    $parentId = (int) $parent['id'];
    assertCategoryTest(
        $parent['slug'] === $slugPrefix . '-parent'
            && $parent['status'] === 'active'
            && !array_key_exists('password_hash', $parent),
        'category response contains persisted data but no credentials'
    );
    $parentDetails = categoryRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/categories/' . $parentId,
        null,
        $session
    );
    assertCategoryTest(
        $parentDetails['status'] === 200
            && ($parentDetails['json']['data']['category']['id'] ?? 0) === $parentId,
        'Admin can retrieve category details'
    );

    $duplicateName = categoryRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/categories',
        categoryFixture($parentPayload['name'], $slugPrefix . '-other'),
        $session,
        $csrfToken
    );
    assertCategoryTest($duplicateName['status'] === 409, 'duplicate category names are rejected');
    $duplicateSlug = categoryRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/categories',
        categoryFixture('Different ' . $tag, $parentPayload['slug']),
        $session,
        $csrfToken
    );
    assertCategoryTest($duplicateSlug['status'] === 409, 'duplicate category slugs are rejected');
    $invalidSlug = categoryRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/categories',
        categoryFixture('Invalid ' . $tag, 'Bad_Slug'),
        $session,
        $csrfToken
    );
    assertCategoryTest($invalidSlug['status'] === 422, 'invalid category slugs are rejected');

    $childPayload = categoryFixture(
        'Phase5 ' . $tag . ' Child',
        $slugPrefix . '-child'
    );
    $childPayload['parentId'] = $parentId;
    $createdChild = categoryRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/categories',
        $childPayload,
        $session,
        $csrfToken
    );
    assertCategoryTest(
        $createdChild['status'] === 201
            && ($createdChild['json']['data']['category']['parentId'] ?? null) === $parentId,
        'Admin can create a subcategory under a main category'
    );
    $childId = (int) $createdChild['json']['data']['category']['id'];

    $invalidParentChange = categoryRequest(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/categories/' . $parentId,
        ['parentId' => $childId],
        $session,
        $csrfToken
    );
    assertCategoryTest(
        $invalidParentChange['status'] === 422,
        'a main category with children cannot become a subcategory'
    );
    $activeCategoryList = categoryRequest(
        $baseUrl,
        'GET',
        '/api/v1/store/categories'
    );
    $activeSlugs = array_column(
        $activeCategoryList['json']['data']['categories'] ?? [],
        'slug'
    );
    assertCategoryTest(
        $activeCategoryList['status'] === 200
            && in_array($parentPayload['slug'], $activeSlugs, true)
            && in_array($childPayload['slug'], $activeSlugs, true),
        'Storefront category API exposes active categories'
    );

    $inactivePayload = categoryFixture(
        'Phase5 ' . $tag . ' Inactive',
        $slugPrefix . '-inactive',
        'inactive'
    );
    $inactive = categoryRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/categories',
        $inactivePayload,
        $session,
        $csrfToken
    );
    assertCategoryTest($inactive['status'] === 201, 'Admin can create an inactive category');
    $inactiveProduct = categoryRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/products',
        [
            'name' => 'Phase5 ' . $tag . ' Inactive Product',
            'sku' => strtoupper('P5-' . $tag . '-BAD'),
            'category' => $inactivePayload['slug'],
            'regularPrice' => 28.5,
            'salePrice' => null,
            'stock' => 3,
            'status' => 'draft',
            'shortDescription' => 'Temporary invalid category fixture.',
            'description' => '',
            'featured' => false,
        ],
        $session,
        $csrfToken
    );
    assertCategoryTest(
        $inactiveProduct['status'] === 422,
        'products cannot be assigned to inactive categories'
    );
    $activeCategoryList = categoryRequest($baseUrl, 'GET', '/api/v1/store/categories');
    $activeSlugs = array_column(
        $activeCategoryList['json']['data']['categories'] ?? [],
        'slug'
    );
    assertCategoryTest(
        !in_array($inactivePayload['slug'], $activeSlugs, true),
        'Storefront category API excludes inactive categories'
    );

    $listed = categoryRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/categories?q=' . rawurlencode($tag) . '&page=1&limit=2&sort=name-asc',
        null,
        $session
    );
    assertCategoryTest(
        $listed['status'] === 200
            && count($listed['json']['data']['categories'] ?? []) === 2
            && ($listed['json']['data']['pagination']['total'] ?? 0) === 3,
        'Admin category search, sorting, and pagination return the expected page'
    );

    $update = categoryRequest(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/categories/' . $parentId,
        ['description' => 'Updated Phase 5 category description.'],
        $session,
        $csrfToken
    );
    assertCategoryTest(
        $update['status'] === 200
            && ($update['json']['data']['category']['description'] ?? '') ===
                'Updated Phase 5 category description.',
        'Admin can update persisted category details'
    );
    $parentDelete = categoryRequest(
        $baseUrl,
        'DELETE',
        '/api/v1/admin/categories/' . $parentId,
        null,
        $session,
        $csrfToken
    );
    assertCategoryTest(
        $parentDelete['status'] === 409,
        'a category with subcategories cannot be deleted'
    );

    $product = categoryRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/products',
        [
            'name' => 'Phase5 ' . $tag . ' Product',
            'sku' => $sku,
            'category' => $childPayload['slug'],
            'regularPrice' => 28.5,
            'salePrice' => null,
            'stock' => 3,
            'status' => 'published',
            'shortDescription' => 'Temporary Phase 5 product fixture.',
            'description' => '',
            'featured' => false,
        ],
        $session,
        $csrfToken
    );
    assertCategoryTest($product['status'] === 201, 'product can reference a database-backed category');
    $productSlug = $product['json']['data']['product']['slug'] ?? '';
    $adminCategoryFilter = categoryRequest(
        $baseUrl,
        'GET',
        '/api/v1/admin/products?category=' . rawurlencode($childPayload['slug'])
            . '&q=' . rawurlencode($tag),
        null,
        $session
    );
    assertCategoryTest(
        $adminCategoryFilter['status'] === 200
            && ($adminCategoryFilter['json']['data']['pagination']['total'] ?? 0) === 1,
        'Admin product category filtering accepts database-backed category slugs'
    );
    $publicCategoryFilter = categoryRequest(
        $baseUrl,
        'GET',
        '/api/v1/store/products?category=' . rawurlencode($childPayload['slug'])
            . '&q=' . rawurlencode($tag)
    );
    assertCategoryTest(
        $publicCategoryFilter['status'] === 200
            && in_array(
                $productSlug,
                array_column($publicCategoryFilter['json']['data']['products'] ?? [], 'slug'),
                true
            ),
        'Storefront product filtering accepts database-backed category slugs'
    );
    $protectedDelete = categoryRequest(
        $baseUrl,
        'DELETE',
        '/api/v1/admin/categories/' . $childId,
        null,
        $session,
        $csrfToken
    );
    assertCategoryTest(
        $protectedDelete['status'] === 409,
        'a category assigned to a product cannot be deleted'
    );

    $deactivateParent = categoryRequest(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/categories/' . $parentId,
        ['status' => 'inactive'],
        $session,
        $csrfToken
    );
    assertCategoryTest(
        $deactivateParent['status'] === 409,
        'an active parent with active subcategories cannot be deactivated'
    );

    $deactivateChild = categoryRequest(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/categories/' . $childId,
        ['status' => 'inactive'],
        $session,
        $csrfToken
    );
    assertCategoryTest($deactivateChild['status'] === 200, 'subcategory status can be changed');

    $deactivateParent = categoryRequest(
        $baseUrl,
        'PATCH',
        '/api/v1/admin/categories/' . $parentId,
        ['status' => 'inactive'],
        $session,
        $csrfToken
    );
    assertCategoryTest($deactivateParent['status'] === 200, 'parent can be deactivated after its child');
    $hiddenProduct = categoryRequest(
        $baseUrl,
        'GET',
        '/api/v1/store/products/' . rawurlencode((string) $productSlug)
    );
    assertCategoryTest(
        $hiddenProduct['status'] === 404,
        'published products assigned to inactive categories are hidden from the Storefront'
    );

    $logout = categoryRequest(
        $baseUrl,
        'POST',
        '/api/v1/admin/auth/logout',
        [],
        $session,
        $csrfToken
    );
    assertCategoryTest($logout['status'] === 200, 'temporary Admin fixture session can be logged out');
    $session = null;
    fwrite(STDOUT, 'Category integration assertions passed: ' . $testCount . PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Category integration test failed: ' . $exception->getMessage() . PHP_EOL);
    $exitCode = 1;
} finally {
    if (is_string($session) && is_string($csrfToken)) {
        try {
            categoryRequest(
                $baseUrl,
                'POST',
                '/api/v1/admin/auth/logout',
                [],
                $session,
                $csrfToken
            );
        } catch (Throwable) {
        }
    }

    if ($adminId !== null && $connection instanceof PDO) {
        $deleteMovements = $connection->prepare(
            'DELETE FROM `inventory_movements` WHERE `sku` = :sku '
            . 'AND `actor_name` = :actor_name'
        );
        $deleteMovements->execute([
            'sku' => $sku,
            'actor_name' => 'Phase 5 Test Fixture',
        ]);
        $deleteProducts = $connection->prepare(
            'DELETE FROM `products` WHERE `sku` = :sku'
        );
        $deleteProducts->execute(['sku' => $sku]);

        $findCategories = $connection->prepare(
            'SELECT `id` FROM `categories` WHERE `slug` LIKE :prefix '
            . 'ORDER BY `parent_id` IS NOT NULL DESC, `id` DESC'
        );
        $findCategories->execute(['prefix' => $slugPrefix . '-%']);
        foreach ($findCategories->fetchAll(PDO::FETCH_COLUMN) as $categoryId) {
            $deleteCategory = $connection->prepare(
                'DELETE FROM `categories` WHERE `id` = :id'
            );
            $deleteCategory->execute(['id' => (int) $categoryId]);
        }

        $deleteAdmin = $connection->prepare(
            'DELETE FROM `admin_users` WHERE `id` = :id'
        );
        $deleteAdmin->execute(['id' => $adminId]);
    }
}

if (isset($exitCode)) {
    exit($exitCode);
}
