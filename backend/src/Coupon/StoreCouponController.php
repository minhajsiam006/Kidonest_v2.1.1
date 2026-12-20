<?php
declare(strict_types=1);

namespace Kidonest\Coupon;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;
use Kidonest\Shipping\ShippingRepository;
use Kidonest\Store\StoreCartController;
use Kidonest\Store\StoreSession;
use PDO;
use PDOException;

final class StoreCouponController
{
    public function preview(): void
    {
        StoreSession::start();
        try {
            $payload = $this->readPayload();
            $code = CouponInput::normalizeCode($payload['code'] ?? null);
            foreach (array_keys($payload) as $key) {
                if (!in_array($key, ['code', 'district', 'area'], true)) {
                    throw new InvalidArgumentException('The coupon preview request contains an unsupported field.');
                }
            }
            if ((array_key_exists('district', $payload) && !is_string($payload['district']))
                || (array_key_exists('area', $payload) && !is_string($payload['area']))
            ) {
                throw new InvalidArgumentException('District and delivery area must be text.');
            }
            $district = trim(is_string($payload['district'] ?? null) ? $payload['district'] : '');
            $area = trim(is_string($payload['area'] ?? null) ? $payload['area'] : '');
            if (($district === '') !== ($area === '')) {
                throw new InvalidArgumentException('Provide both district and delivery area for a delivery quote.');
            }
        } catch (InvalidArgumentException $exception) {
            JsonResponse::error('invalid_coupon_preview', $exception->getMessage(), 422);
            return;
        }

        try {
            $connection = ConnectionFactory::create();
            $cartStatement = $connection->prepare(
                'SELECT `variant_id`, `quantity` FROM `storefront_carts` '
                . 'WHERE `session_key` = :session_key ORDER BY `id`'
            );
            $cartStatement->execute(['session_key' => StoreSession::key()]);
            $cartController = new StoreCartController();
            $subtotalCents = 0;
            foreach ($cartStatement->fetchAll(PDO::FETCH_ASSOC) as $line) {
                $item = $cartController->resolveVariant((string) $line['variant_id'], $connection);
                $quantity = (int) $line['quantity'];
                if ($item === null || !$item['available'] || !$item['productAvailable']) {
                    JsonResponse::error('cart_unavailable', 'One or more items are unavailable or out of stock.', 422);
                    return;
                }
                $subtotalCents += CouponMoney::toMinorUnits($item['unitPrice'], 'Product price') * $quantity;
            }
            if ($subtotalCents < 1) {
                JsonResponse::error('empty_cart', 'Add available items to your bag before applying a coupon.', 422);
                return;
            }

            $deliveryCents = null;
            if ($district !== '') {
                $quote = (new ShippingRepository($connection))->quote(
                    $district,
                    $area,
                    CouponMoney::fromMinorUnits($subtotalCents)
                );
                if ($quote === null) {
                    JsonResponse::error('delivery_area_inactive', 'Delivery is not available for this area.', 422);
                    return;
                }
                $deliveryCents = CouponMoney::toMinorUnits($quote['deliveryTotal'], 'Delivery charge');
            }
            $coupon = (new CouponRepository($connection))->findByCode($code);
            JsonResponse::success([
                'preview' => CouponPreview::calculate(
                    $coupon,
                    $code,
                    $subtotalCents,
                    $deliveryCents,
                    new DateTimeImmutable('now', new DateTimeZone('Asia/Dhaka'))
                ),
            ]);
        } catch (PDOException) {
            JsonResponse::error('coupon_preview_unavailable', 'Coupon validation is temporarily unavailable.', 503);
        }
    }

    private function readPayload(): array
    {
        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') {
            throw new InvalidArgumentException('Content-Type must be application/json.');
        }
        $body = file_get_contents('php://input', false, null, 0, 2049);
        if ($body === false || strlen($body) > 2048) {
            throw new InvalidArgumentException('The request body is invalid.');
        }
        try {
            $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('The request body is invalid.');
        }
        return is_array($payload) ? $payload : [];
    }
}
