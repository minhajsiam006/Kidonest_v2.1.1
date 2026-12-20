<?php
declare(strict_types=1);

namespace Kidonest\Store;

use Kidonest\Database\ConnectionFactory;
use Kidonest\Coupon\CouponEligibility;
use Kidonest\Coupon\CouponInput;
use Kidonest\Coupon\CouponMoney;
use Kidonest\Coupon\CouponRepository;
use Kidonest\Customer\CustomerRepository;
use Kidonest\Http\JsonResponse;
use Kidonest\Shipping\ShippingRepository;
use PDO;

final class StoreOrderController
{
    public function create(): void
    {
        StoreSession::start();
        if (!StoreSession::csrfValid()) {
            JsonResponse::error('csrf_token_invalid', 'A valid CSRF token is required.', 403);
            return;
        }
        $payload = $this->payload();
        $validation = $this->validate($payload);
        if ($validation !== null) {
            JsonResponse::error('invalid_order', $validation, 422);
            return;
        }
        $connection = ConnectionFactory::create();
        $trackingToken = (string) $payload['trackingToken'];
        $connection->beginTransaction();
        try {
            $statement = $connection->prepare(
                'SELECT `id`, `tracking_token_hash` FROM `orders` '
                . 'WHERE `idempotency_key` = :key LIMIT 1'
            );
            $statement->execute(['key' => $payload['idempotencyKey']]);
            $existingOrder = $statement->fetch(PDO::FETCH_ASSOC);
            if (is_array($existingOrder)) {
                if (!hash_equals(
                    (string) $existingOrder['tracking_token_hash'],
                    hash('sha256', $trackingToken)
                )) {
                    throw new \DomainException('This checkout attempt is invalid.');
                }
                $order = $this->loadOrder($connection, (int) $existingOrder['id']);
                $connection->commit();
                JsonResponse::success(['order' => $order, 'trackingToken' => $trackingToken]);
                return;
            }

            $cart = $this->cartLines($connection, true);
            if ($cart === []) {
                throw new \DomainException('Your bag is empty. Add an available item before checking out.');
            }
            $subtotalCents = 0;
            foreach ($cart as $line) {
                if (!$line['available'] || !$line['productAvailable']) {
                    throw new \DomainException('One or more items are unavailable or out of stock.');
                }
                $subtotalCents += CouponMoney::toMinorUnits($line['unitPrice'], 'Product price')
                    * (int) $line['quantity'];
            }
            $subtotal = CouponMoney::fromMinorUnits($subtotalCents);
            $quote = (new ShippingRepository($connection))->quote(
                $payload['district'],
                $payload['area'],
                $subtotal
            );
            if ($quote === null) {
                throw new \DomainException('Delivery is not available for this area.');
            }
            $deliveryCents = CouponMoney::toMinorUnits($quote['deliveryTotal'], 'Delivery charge');
            $coupon = null;
            $couponRepository = null;
            $discountCents = 0;
            $couponCode = isset($payload['couponCode']) && trim($payload['couponCode']) !== ''
                ? CouponInput::normalizeCode($payload['couponCode'])
                : null;
            if ($couponCode !== null) {
                $couponRepository = new CouponRepository($connection);
                $coupon = $couponRepository->findByCodeForUpdate($couponCode);
                if ($coupon === null) {
                    throw new \DomainException('The coupon is invalid or not available for this order.');
                }
                $discountCents = CouponEligibility::discountCents(
                    $coupon,
                    $subtotalCents,
                    new \DateTimeImmutable('now', new \DateTimeZone('Asia/Dhaka'))
                );
            }
            $grandTotal = CouponMoney::fromMinorUnits(
                $subtotalCents + $deliveryCents - $discountCents
            );
            $customerId = (new CustomerRepository($connection))->upsertFromCheckout($payload);
            $publicId = bin2hex(random_bytes(16));
            $orderNumber = 'KN-' . strtoupper(substr($publicId, 0, 8));
            $statement = $connection->prepare(
                'INSERT INTO `orders` '
                . '(`customer_id`, `public_id`, `order_number`, `currency_code`, `customer_name`, `customer_phone`, `customer_email`, '
                . '`shipping_address`, `shipping_district`, `shipping_area`, `shipping_postal_code`, `shipping_zone_id`, '
                . '`shipping_zone_name`, `delivery_charge`, `subtotal`, `discount_total`, `coupon_id`, `coupon_code_snapshot`, '
                . '`grand_total`, `payment_method`, `payment_status`, '
                . '`status`, `tracking_token_hash`, `idempotency_key`) VALUES '
                . '(:customer_id, :public_id, :order_number, \'BDT\', :customer_name, :customer_phone, :customer_email, '
                . ':address, :district, :area, :postal, :zone_id, :zone_name, :delivery, :subtotal, '
                . ':discount, :coupon_id, :coupon_code_snapshot, :grand_total, '
                . '\'cod\', \'pending\', \'pending\', :tracking_hash, :idempotency)'
            );
            $statement->execute([
                'customer_id' => $customerId,
                'public_id' => $publicId,
                'order_number' => $orderNumber,
                'customer_name' => $payload['customerName'],
                'customer_phone' => $payload['customerPhone'],
                'customer_email' => $payload['customerEmail'],
                'address' => $payload['addressLine1'],
                'district' => $payload['district'],
                'area' => $payload['area'],
                'postal' => $payload['postalCode'],
                'zone_id' => $quote['zoneId'],
                'zone_name' => $quote['zoneName'],
                'delivery' => $quote['deliveryTotal'],
                'subtotal' => $subtotal,
                'discount' => CouponMoney::fromMinorUnits($discountCents),
                'coupon_id' => $coupon?->id,
                'coupon_code_snapshot' => $coupon?->code ?? '',
                'grand_total' => $grandTotal,
                'tracking_hash' => hash('sha256', $trackingToken),
                'idempotency' => $payload['idempotencyKey'],
            ]);
            $orderId = (int) $connection->lastInsertId();
            if ($coupon !== null && $couponRepository !== null) {
                $couponRepository->recordRedemption(
                    $coupon,
                    $orderId,
                    $discountCents,
                    $subtotalCents
                );
            }
            $itemStatement = $connection->prepare(
                'INSERT INTO `order_items` '
                . '(`order_id`, `product_id`, `variant_id`, `public_variant_id`, `product_name`, `sku`, `size_label`, `color_name`, `unit_price`, `quantity`, `line_total`) '
                . 'VALUES (:order_id, :product_id, :variant_id, :public_variant_id, :product_name, :sku, :size_label, :color_name, :unit_price, :quantity, :line_total)'
            );
            foreach ($cart as $line) {
                $lineTotal = number_format((float) $line['unitPrice'] * $line['quantity'], 2, '.', '');
                $itemStatement->execute([
                    'order_id' => $orderId,
                    'product_id' => $line['productId'],
                    'variant_id' => $line['variantId'],
                    'public_variant_id' => $line['publicVariantId'],
                    'product_name' => $line['productName'],
                    'sku' => $line['sku'],
                    'size_label' => $line['sizeLabel'],
                    'color_name' => $line['colorName'],
                    'unit_price' => $line['unitPrice'],
                    'quantity' => $line['quantity'],
                    'line_total' => $lineTotal,
                ]);
                $this->decrementStock($connection, $line);
            }
            $history = $connection->prepare(
                'INSERT INTO `order_status_history` (`order_id`, `status`) VALUES (:order_id, \'pending\')'
            );
            $history->execute(['order_id' => $orderId]);
            $clear = $connection->prepare(
                'DELETE FROM `storefront_carts` WHERE `session_key` = :session_key'
            );
            $clear->execute(['session_key' => StoreSession::key()]);
            $connection->commit();
            $order = $this->loadOrder($connection, $orderId);
            JsonResponse::success(['order' => $order, 'trackingToken' => $trackingToken]);
        } catch (\DomainException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            JsonResponse::error('checkout_rejected', $exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }

    public function track(string $publicId): void
    {
        StoreSession::start();
        $payload = $this->payload();
        $trackingToken = is_string($payload['trackingToken'] ?? null) ? $payload['trackingToken'] : '';
        if ($trackingToken === '') {
            JsonResponse::error('invalid_tracking', 'The tracking token is required.', 422);
            return;
        }
        $connection = ConnectionFactory::create();
        $statement = $connection->prepare(
            'SELECT `id`, `tracking_token_hash` FROM `orders` WHERE `public_id` = :public_id LIMIT 1'
        );
        $statement->execute(['public_id' => $publicId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !hash_equals((string) $row['tracking_token_hash'], hash('sha256', $trackingToken))) {
            JsonResponse::error('invalid_tracking', 'The tracking link is invalid.', 404);
            return;
        }
        JsonResponse::success(['order' => $this->loadOrder($connection, (int) $row['id'])]);
    }

    private function validate(array $payload): ?string
    {
        $allowed = [
            'idempotencyKey', 'trackingToken', 'customerName', 'customerPhone',
            'customerEmail', 'addressLine1', 'district', 'area', 'postalCode', 'couponCode',
        ];
        if (array_diff(array_keys($payload), $allowed) !== []) {
            return 'The order request contains unsupported fields.';
        }
        foreach (['idempotencyKey' => 36, 'trackingToken' => 43, 'customerName' => 100, 'customerPhone' => 32,
                  'addressLine1' => 255, 'district' => 100, 'area' => 100] as $field => $length) {
            if (!is_string($payload[$field] ?? null) || trim((string) $payload[$field]) === ''
                || mb_strlen(trim((string) $payload[$field])) > $length
            ) return 'The ' . $field . ' field is invalid.';
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD',
            (string) $payload['idempotencyKey']) !== 1
        ) return 'The idempotencyKey field is invalid.';
        $email = trim((string) ($payload['customerEmail'] ?? ''));
        if ($email !== '' && (mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            return 'The customerEmail field is invalid.';
        }
        $phoneDigits = preg_replace('/\D+/', '', (string) $payload['customerPhone']);
        if (!is_string($phoneDigits) || strlen($phoneDigits) < 6 || strlen($phoneDigits) > 32) {
            return 'The customerPhone field is invalid.';
        }
        $postal = trim((string) ($payload['postalCode'] ?? ''));
        if (mb_strlen($postal) > 24) return 'The postalCode field is invalid.';
        $couponCode = $payload['couponCode'] ?? null;
        if ($couponCode !== null && $couponCode !== '') {
            if (!is_string($couponCode)) {
                return 'The couponCode field is invalid.';
            }
            try {
                CouponInput::normalizeCode($couponCode);
            } catch (\InvalidArgumentException $exception) {
                return $exception->getMessage();
            }
        }
        return null;
    }

    private function cartLines(PDO $connection, bool $forUpdate = false): array
    {
        $statement = $connection->prepare(
            'SELECT `variant_id`, `quantity` FROM `storefront_carts` WHERE `session_key` = :session_key'
        );
        $statement->execute(['session_key' => StoreSession::key()]);
        $controller = new StoreCartController();
        $lines = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $item = $controller->resolveVariant((string) $row['variant_id'], $connection, $forUpdate);
            if ($item === null) continue;
            $item['quantity'] = (int) $row['quantity'];
            $lines[] = $item;
        }
        return $lines;
    }

    private function decrementStock(PDO $connection, array $line): void
    {
        if ($line['variantId'] !== null) {
            $statement = $connection->prepare(
                'UPDATE `product_variants` SET `stock` = `stock` - :quantity '
                . 'WHERE `id` = :id AND `stock` >= :stock_required'
            );
            $statement->execute(['quantity' => $line['quantity'], 'id' => $line['variantId'], 'stock_required' => $line['quantity']]);
            if ($statement->rowCount() !== 1) throw new \RuntimeException('Stock changed before the order was confirmed.');
        } else {
            $statement = $connection->prepare(
                'UPDATE `products` SET `stock` = `stock` - :quantity '
                . 'WHERE `id` = :id AND `stock` >= :stock_required'
            );
            $statement->execute(['quantity' => $line['quantity'], 'id' => $line['productId'], 'stock_required' => $line['quantity']]);
            if ($statement->rowCount() !== 1) throw new \RuntimeException('Stock changed before the order was confirmed.');
        }
    }

    private function loadOrder(PDO $connection, int $orderId): array
    {
        $statement = $connection->prepare('SELECT * FROM `orders` WHERE `id` = :id LIMIT 1');
        $statement->execute(['id' => $orderId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new \RuntimeException('Order could not be loaded.');
        $items = $connection->prepare('SELECT * FROM `order_items` WHERE `order_id` = :id');
        $items->execute(['id' => $orderId]);
        $history = $connection->prepare('SELECT `status`, `created_at` FROM `order_status_history` WHERE `order_id` = :id ORDER BY `created_at`, `id`');
        $history->execute(['id' => $orderId]);
        return [
            'publicId' => (string) $row['public_id'],
            'orderNumber' => (string) $row['order_number'],
            'status' => ucfirst((string) $row['status']),
            'currencyCode' => (string) $row['currency_code'],
            'subtotal' => (string) $row['subtotal'],
            'deliveryCharge' => (string) $row['delivery_charge'],
            'discountTotal' => (string) $row['discount_total'],
            'couponCode' => (string) $row['coupon_code_snapshot'],
            'grandTotal' => (string) $row['grand_total'],
            'district' => (string) $row['shipping_district'],
            'area' => (string) $row['shipping_area'],
            'addressLine1' => (string) $row['shipping_address'],
            'postalCode' => (string) $row['shipping_postal_code'],
            'shippingZone' => (string) $row['shipping_zone_name'],
            'items' => array_map(static fn (array $item): array => [
                'productName' => (string) $item['product_name'],
                'sku' => (string) $item['sku'],
                'quantity' => (int) $item['quantity'],
                'unitPrice' => (string) $item['unit_price'],
                'lineTotal' => (string) $item['line_total'],
            ], $items->fetchAll(PDO::FETCH_ASSOC)),
            'history' => array_map(static fn (array $entry): array => [
                'status' => ucfirst((string) $entry['status']),
                'createdAt' => (string) $entry['created_at'],
            ], $history->fetchAll(PDO::FETCH_ASSOC)),
            'shipments' => [],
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
