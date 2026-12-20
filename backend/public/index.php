<?php
declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR
    . 'config' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if ((new \Kidonest\Http\Cors())->handle()) {
    return;
}

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($requestPath)) {
    $requestPath = '/';
}

$apiPrefix = '/api/v1';
if ($requestPath === $apiPrefix) {
    $routePath = '/';
} elseif (strncmp($requestPath, $apiPrefix . '/', strlen($apiPrefix) + 1) === 0) {
    $routePath = substr($requestPath, strlen($apiPrefix));
} else {
    \Kidonest\Http\JsonResponse::error(
        'not_found',
        'The requested endpoint was not found.',
        404
    );
    return;
}

$healthController = new \Kidonest\Health\HealthController();
$adminAuthController = new \Kidonest\Auth\AdminAuthController();
$adminProductController = new \Kidonest\Product\AdminProductController();
$storeCatalogController = new \Kidonest\Product\StoreCatalogController();
$adminCategoryController = new \Kidonest\Category\AdminCategoryController();
$storeCategoryController = new \Kidonest\Category\StoreCategoryController();
$adminVariantController = new \Kidonest\Product\AdminProductVariantController();
$adminInventoryController = new \Kidonest\Product\AdminInventoryController();
$adminShippingController = new \Kidonest\Shipping\AdminShippingController();
$storeShippingController = new \Kidonest\Shipping\StoreShippingController();
$storeCartController = new \Kidonest\Store\StoreCartController();
$storeOrderController = new \Kidonest\Store\StoreOrderController();
$adminOrderController = new \Kidonest\Order\AdminOrderController();
$adminCustomerController = new \Kidonest\Customer\AdminCustomerController();
$adminCouponController = new \Kidonest\Coupon\AdminCouponController();
$storeCouponController = new \Kidonest\Coupon\StoreCouponController();
$adminDashboardController = new \Kidonest\Dashboard\AdminDashboardController();
$router = new \Kidonest\Http\Router();
$router->get('/health/live', [$healthController, 'live']);
$router->get('/health/ready', [$healthController, 'ready']);
$router->post('/admin/auth/login', [$adminAuthController, 'login']);
$router->post('/admin/auth/logout', [$adminAuthController, 'logout']);
$router->get('/admin/auth/me', [$adminAuthController, 'me']);
$router->get('/admin/products', [$adminProductController, 'index']);
$router->post('/admin/products', [$adminProductController, 'create']);
$router->get('/admin/categories', [$adminCategoryController, 'index']);
$router->post('/admin/categories', [$adminCategoryController, 'create']);
$router->get('/admin/inventory', [$adminInventoryController, 'index']);
$router->get('/admin/inventory/movements', [$adminInventoryController, 'movements']);
$router->post('/admin/inventory/adjustments', [$adminInventoryController, 'adjust']);
$router->get('/admin/shipping-zones', [$adminShippingController, 'index']);
$router->post('/admin/shipping-zones', [$adminShippingController, 'create']);
$router->get('/admin/orders', [$adminOrderController, 'index']);
$router->get('/admin/customers', [$adminCustomerController, 'index']);
$router->get('/admin/coupons', [$adminCouponController, 'index']);
$router->post('/admin/coupons', [$adminCouponController, 'create']);
$router->get('/admin/dashboard', [$adminDashboardController, 'summary']);
$router->get('/store/products', [$storeCatalogController, 'index']);
$router->get('/store/categories', [$storeCategoryController, 'index']);
$router->get('/store/shipping/quote', [$storeShippingController, 'quote']);
$router->get('/store/cart', [$storeCartController, 'index']);
$router->post('/store/cart/items', [$storeCartController, 'add']);
$router->post('/store/orders', [$storeOrderController, 'create']);
$router->post('/store/coupons/preview', [$storeCouponController, 'preview']);

if (preg_match('/^\/admin\/coupons\/(\d+)\/status$/D', $routePath, $matches) === 1) {
    $couponId = (int) $matches[1];
    $router->patch($routePath, static fn () => $adminCouponController->setStatus($couponId));
} elseif (preg_match('/^\/admin\/coupons\/(\d+)$/D', $routePath, $matches) === 1) {
    $couponId = (int) $matches[1];
    $router->patch($routePath, static fn () => $adminCouponController->update($couponId));
    $router->delete($routePath, static fn () => $adminCouponController->delete($couponId));
} elseif (preg_match('/^\/admin\/customers\/(\d+)$/D', $routePath, $matches) === 1) {
    $customerId = (int) $matches[1];
    $router->get($routePath, static fn () => $adminCustomerController->show($customerId));
    $router->patch($routePath, static fn () => $adminCustomerController->updateStatus($customerId));
} elseif (preg_match('/^\/admin\/products\/(\d+)$/D', $routePath, $matches) === 1) {
    $productId = (int) $matches[1];
    $router->get($routePath, static fn () => $adminProductController->show($productId));
    $router->patch($routePath, static fn () => $adminProductController->update($productId));
    $router->delete($routePath, static fn () => $adminProductController->delete($productId));
} elseif (preg_match(
    '/^\/admin\/products\/(\d+)\/variants$/D',
    $routePath,
    $matches
) === 1) {
    $productId = (int) $matches[1];
    $router->get(
        $routePath,
        static fn () => $adminVariantController->index($productId)
    );
    $router->post(
        $routePath,
        static fn () => $adminVariantController->create($productId)
    );
} elseif (preg_match(
    '/^\/admin\/products\/(\d+)\/variants\/(\d+)$/D',
    $routePath,
    $matches
) === 1) {
    $productId = (int) $matches[1];
    $variantId = (int) $matches[2];
    $router->patch(
        $routePath,
        static fn () => $adminVariantController->update($productId, $variantId)
    );
    $router->delete(
        $routePath,
        static fn () => $adminVariantController->delete($productId, $variantId)
    );
} elseif (preg_match(
    '/^\/admin\/inventory\/(product|variant)\/(\d+)$/D',
    $routePath,
    $matches
) === 1) {
    $itemType = $matches[1];
    $itemId = (int) $matches[2];
    $router->get(
        $routePath,
        static fn () => $adminInventoryController->show($itemType, $itemId)
    );
} elseif (preg_match(
    '/^\/admin\/shipping-zones\/(\d+)$/D',
    $routePath,
    $matches
) === 1) {
    $zoneId = (int) $matches[1];
    $router->patch(
        $routePath,
        static fn () => $adminShippingController->update($zoneId)
    );
    $router->delete(
        $routePath,
        static fn () => $adminShippingController->delete($zoneId)
    );
} elseif (preg_match(
    '/^\/admin\/orders\/(\d+)\/payment$/D',
    $routePath,
    $matches
) === 1) {
    $orderId = (int) $matches[1];
    $router->patch(
        $routePath,
        static fn () => $adminOrderController->updatePaymentStatus($orderId)
    );
} elseif (preg_match(
    '/^\/admin\/orders\/(\d+)$/D',
    $routePath,
    $matches
) === 1) {
    $orderId = (int) $matches[1];
    $router->get(
        $routePath,
        static fn () => $adminOrderController->show($orderId)
    );
    $router->patch(
        $routePath,
        static fn () => $adminOrderController->updateStatus($orderId)
    );
} elseif (preg_match(
    '/^\/admin\/categories\/(\d+)$/D',
    $routePath,
    $matches
) === 1) {
    $categoryId = (int) $matches[1];
    $router->get(
        $routePath,
        static fn () => $adminCategoryController->show($categoryId)
    );
    $router->patch(
        $routePath,
        static fn () => $adminCategoryController->update($categoryId)
    );
    $router->delete(
        $routePath,
        static fn () => $adminCategoryController->delete($categoryId)
    );
} elseif (preg_match(
    '/^\/admin\/products\/(\d+)\/images\/([a-f0-9]{32})$/D',
    $routePath,
    $matches
) === 1) {
    $productId = (int) $matches[1];
    $imageId = $matches[2];
    $router->get(
        $routePath,
        static fn () => $adminProductController->image($productId, $imageId)
    );
} elseif (preg_match(
    '/^\/store\/products\/([a-z0-9][a-z0-9-]{0,159})$/D',
    $routePath,
    $matches
) === 1) {
    $slug = $matches[1];
    $router->get($routePath, static fn () => $storeCatalogController->show($slug));
} elseif (preg_match(
    '/^\/store\/media\/([a-f0-9]{32})$/D',
    $routePath,
    $matches
) === 1) {
    $imageId = $matches[1];
    $router->get($routePath, static fn () => $storeCatalogController->image($imageId));
} elseif (preg_match(
    '/^\/store\/cart\/items\/(\d+)$/D',
    $routePath,
    $matches
) === 1) {
    $itemId = $matches[1];
    $router->patch(
        $routePath,
        static fn () => $storeCartController->update($itemId)
    );
    $router->delete(
        $routePath,
        static fn () => $storeCartController->delete($itemId)
    );
} elseif (preg_match(
    '/^\/store\/orders\/([a-f0-9]{32})\/track$/D',
    $routePath,
    $matches
) === 1) {
    $publicId = $matches[1];
    $router->post(
        $routePath,
        static fn () => $storeOrderController->track($publicId)
    );
}

$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $routePath);
