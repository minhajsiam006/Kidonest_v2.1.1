<?php
declare(strict_types=1);

namespace Kidonest\Store;

use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;
use PDO;

final class StoreCartController
{
    public function index(): void
    {
        StoreSession::start();
        JsonResponse::success([
            'items' => $this->items(),
            'csrfToken' => $_SESSION['store_csrf_token'],
        ]);
    }

    public function add(): void
    {
        StoreSession::start();
        if (!StoreSession::csrfValid()) {
            JsonResponse::error('csrf_token_invalid', 'A valid CSRF token is required.', 403);
            return;
        }
        $payload = $this->payload();
        $variantId = is_string($payload['variantId'] ?? null) ? trim($payload['variantId']) : '';
        $quantity = filter_var($payload['quantity'] ?? null, FILTER_VALIDATE_INT);
        $item = $this->resolveVariant($variantId);
        if ($item === null || $quantity === false || $quantity < 1 || $quantity > 99) {
            JsonResponse::error('invalid_cart_item', 'The cart item is invalid or unavailable.', 422);
            return;
        }
        $connection = ConnectionFactory::create();
        $statement = $connection->prepare(
            'SELECT `quantity` FROM `storefront_carts` '
            . 'WHERE `session_key` = :session_key AND `variant_id` = :variant_id LIMIT 1'
        );
        $statement->execute(['session_key' => StoreSession::key(), 'variant_id' => $variantId]);
        $existing = $statement->fetchColumn();
        $nextQuantity = (int) ($existing === false ? 0 : $existing) + $quantity;
        if ($nextQuantity > 99) $nextQuantity = 99;
        $statement = $connection->prepare(
            'INSERT INTO `storefront_carts` (`session_key`, `variant_id`, `quantity`) '
            . 'VALUES (:session_key, :variant_id, :quantity) '
            . 'ON DUPLICATE KEY UPDATE `quantity` = VALUES(`quantity`)'
        );
        $statement->execute([
            'session_key' => StoreSession::key(),
            'variant_id' => $variantId,
            'quantity' => $nextQuantity,
        ]);
        JsonResponse::success(['items' => $this->items(), 'csrfToken' => $_SESSION['store_csrf_token']]);
    }

    public function update(string $itemId): void
    {
        StoreSession::start();
        if (!StoreSession::csrfValid()) {
            JsonResponse::error('csrf_token_invalid', 'A valid CSRF token is required.', 403);
            return;
        }
        $payload = $this->payload();
        $quantity = filter_var($payload['quantity'] ?? null, FILTER_VALIDATE_INT);
        if ($quantity === false || $quantity < 1 || $quantity > 99) {
            JsonResponse::error('invalid_cart_item', 'Quantity must be between 1 and 99.', 422);
            return;
        }
        $connection = ConnectionFactory::create();
        $statement = $connection->prepare(
            'UPDATE `storefront_carts` SET `quantity` = :quantity '
            . 'WHERE `id` = :id AND `session_key` = :session_key'
        );
        $statement->execute([
            'quantity' => $quantity,
            'id' => (int) $itemId,
            'session_key' => StoreSession::key(),
        ]);
        JsonResponse::success(['items' => $this->items(), 'csrfToken' => $_SESSION['store_csrf_token']]);
    }

    public function delete(string $itemId): void
    {
        StoreSession::start();
        if (!StoreSession::csrfValid()) {
            JsonResponse::error('csrf_token_invalid', 'A valid CSRF token is required.', 403);
            return;
        }
        $connection = ConnectionFactory::create();
        $statement = $connection->prepare(
            'DELETE FROM `storefront_carts` WHERE `id` = :id AND `session_key` = :session_key'
        );
        $statement->execute(['id' => (int) $itemId, 'session_key' => StoreSession::key()]);
        JsonResponse::success(['items' => $this->items(), 'csrfToken' => $_SESSION['store_csrf_token']]);
    }

    private function items(): array
    {
        StoreSession::start();
        $connection = ConnectionFactory::create();
        $statement = $connection->prepare(
            'SELECT `id`, `variant_id`, `quantity` FROM `storefront_carts` '
            . 'WHERE `session_key` = :session_key ORDER BY `id`'
        );
        $statement->execute(['session_key' => StoreSession::key()]);
        $items = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $resolved = $this->resolveVariant((string) $line['variant_id']);
            $items[] = [
                'itemId' => (string) $line['id'],
                'variantId' => (string) $line['variant_id'],
                'quantity' => (int) $line['quantity'],
                'productName' => $resolved['productName'] ?? 'Unavailable product',
                'sizeLabel' => $resolved['sizeLabel'] ?? '',
                'colorName' => $resolved['colorName'] ?? '',
                'unitPrice' => $resolved['unitPrice'] ?? null,
                'available' => $resolved['available'] ?? false,
                'productAvailable' => $resolved['productAvailable'] ?? false,
            ];
        }
        return $items;
    }

    public function resolveVariant(
        string $publicId,
        ?PDO $connection = null,
        bool $forUpdate = false
    ): ?array
    {
        $connection ??= ConnectionFactory::create();
        if (str_starts_with($publicId, 'simple-')) {
            $productId = (int) substr($publicId, 7);
            $statement = $connection->prepare(
                'SELECT `id`, `name`, `sku`, `regular_price`, `sale_price`, `stock`, `status` '
                . 'FROM `products` WHERE `id` = :id LIMIT 1'
                . ($forUpdate ? ' FOR UPDATE' : '')
            );
            $statement->execute(['id' => $productId]);
            $product = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($product) || (string) $product['status'] !== 'published') return null;
            $price = $product['sale_price'] !== null ? $product['sale_price'] : $product['regular_price'];
            return [
                'productId' => (int) $product['id'],
                'variantId' => null,
                'publicVariantId' => $publicId,
                'sku' => (string) $product['sku'],
                'productName' => (string) $product['name'],
                'sizeLabel' => '',
                'colorName' => '',
                'unitPrice' => number_format((float) $price, 2, '.', ''),
                'available' => (int) $product['stock'] > 0,
                'productAvailable' => true,
                'stock' => (int) $product['stock'],
            ];
        }
        $statement = $connection->prepare(
            'SELECT v.`id`, v.`public_id`, v.`product_id`, v.`sku`, v.`size_label`, v.`color_name`, '
            . 'v.`price`, v.`sale_price`, v.`stock`, v.`status`, p.`name`, p.`status` AS `product_status`, '
            . 'p.`regular_price`, p.`sale_price` AS `product_sale_price` '
            . 'FROM `product_variants` v '
            . 'INNER JOIN `products` p ON p.`id` = v.`product_id` '
            . 'WHERE v.`public_id` = :public_id LIMIT 1'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute(['public_id' => $publicId]);
        $variant = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($variant) || (string) $variant['status'] !== 'active'
            || (string) $variant['product_status'] !== 'published'
        ) return null;
        $price = $variant['sale_price'] !== null
            ? $variant['sale_price']
            : ($variant['price'] !== null ? $variant['price'] : ($variant['product_sale_price'] !== null ? $variant['product_sale_price'] : $variant['regular_price']));
        return [
            'productId' => (int) $variant['product_id'],
            'variantId' => (int) $variant['id'],
            'publicVariantId' => (string) $variant['public_id'],
            'sku' => (string) $variant['sku'],
            'productName' => (string) $variant['name'],
            'sizeLabel' => (string) $variant['size_label'],
            'colorName' => (string) $variant['color_name'],
            'unitPrice' => number_format((float) $price, 2, '.', ''),
            'available' => (int) $variant['stock'] > 0,
            'productAvailable' => true,
            'stock' => (int) $variant['stock'],
        ];
    }

    private function payload(): array
    {
        $body = file_get_contents('php://input');
        if (!is_string($body) || $body === '') return [];
        try {
            $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            return is_array($payload) ? $payload : [];
        } catch (\JsonException $exception) {
            return [];
        }
    }
}
