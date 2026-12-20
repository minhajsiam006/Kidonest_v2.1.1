<?php
declare(strict_types=1);

namespace Kidonest\Shipping;

use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;

final class StoreShippingController
{
    public function quote(): void
    {
        $district = $_GET['district'] ?? '';
        $area = $_GET['area'] ?? '';
        $subtotal = $_GET['subtotal'] ?? '';
        if (!is_string($district) || mb_strlen(trim($district)) < 1 || mb_strlen(trim($district)) > 100
            || !is_string($area) || mb_strlen(trim($area)) < 1 || mb_strlen(trim($area)) > 100
            || !is_string($subtotal) || !preg_match('/^(?:0|[0-9]+)(?:\.[0-9]{1,2})?$/D', $subtotal)
        ) {
            JsonResponse::error('invalid_quote', 'Enter a valid district, area, and subtotal.', 422);
            return;
        }
        $quote = (new ShippingRepository(ConnectionFactory::create()))
            ->quote(trim($district), trim($area), $subtotal);
        if ($quote === null) {
            JsonResponse::error('delivery_area_inactive', 'Delivery is not available for this area.', 422);
            return;
        }
        JsonResponse::success(['quote' => $quote]);
    }
}
