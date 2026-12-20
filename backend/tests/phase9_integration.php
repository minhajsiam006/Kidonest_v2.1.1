<?php
declare(strict_types=1);

use Kidonest\Database\ConnectionFactory;
use Kidonest\Shipping\ShippingInput;
use Kidonest\Shipping\ShippingRepository;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$passed = 0;
$failed = 0;
$zoneId = null;

$check = static function (bool $condition, string $message) use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        fwrite(STDOUT, 'PASS: ' . $message . "\n");
    } else {
        $failed++;
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
    }
};

try {
    $connection = ConnectionFactory::create();
    $repository = new ShippingRepository($connection);
    $input = [
        'name' => 'Phase 9 Temporary Zone',
        'areas' => ['Phase 9 Temporary Area'],
        'charge' => '6.25',
        'threshold' => '80.00',
        'minDays' => 2,
        'maxDays' => 4,
        'status' => 'active',
    ];
    $zone = $repository->create($input);
    $zoneId = (int) $zone['id'];

    $check($zone['charge'] === 6.25, 'shipping zone create persists the configured charge');
    $check($repository->quote('Other District', 'Phase 9 Temporary Area', '50.00')['deliveryTotal'] === '6.25',
        'active area quote calculates the server charge');
    $check($repository->quote('Other District', 'Phase 9 Temporary Area', '80.00')['deliveryTotal'] === '0.00',
        'free-shipping threshold is applied server-side');

    $input['name'] = 'Phase 9 Temporary Zone Updated';
    $input['charge'] = '9.50';
    $updated = $repository->update($zoneId, $input);
    $check($updated['charge'] === 9.5, 'shipping zone update persists changes');

    $inactive = $repository->setStatus($zoneId, 'inactive');
    $check($inactive['status'] === 'Inactive', 'shipping zone can be deactivated');
    $check($repository->quote('Other District', 'Phase 9 Temporary Area', '50.00') === null,
        'inactive delivery area is rejected');

    $invalidRejected = false;
    try {
        ShippingInput::fromPayload([
            'name' => 'Invalid Zone',
            'areas' => ['Invalid Area'],
            'charge' => '-1',
            'threshold' => '0',
            'minDays' => 1,
            'maxDays' => 2,
            'status' => 'active',
        ]);
    } catch (InvalidArgumentException $exception) {
        $invalidRejected = str_contains($exception->getMessage(), 'greater');
    }
    $check($invalidRejected, 'negative delivery charge is rejected');

    $check($repository->quote('Other District', 'Phase 9 Temporary Area', '50.00') === null,
        'client cannot receive a charge for an inactive area');
} finally {
    if ($zoneId !== null) {
        $statement = $connection->prepare(
            'DELETE FROM `shipping_zones` WHERE `id` = :id'
        );
        $statement->execute(['id' => $zoneId]);
    }
}

fwrite(STDOUT, 'Phase 9 integration assertions passed: ' . $passed . "\n");
if ($failed > 0) {
    fwrite(STDERR, 'Phase 9 integration failures: ' . $failed . "\n");
    exit(1);
}
