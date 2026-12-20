<?php
declare(strict_types=1);

namespace Kidonest\Shipping;

use PDO;

final class ShippingRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function list(array $filters): array
    {
        $where = ['1 = 1'];
        $parameters = [];
        if ($filters['search'] !== '') {
            $where[] = '(z.`name` LIKE :search_name OR EXISTS '
                . '(SELECT 1 FROM `shipping_zone_areas` a '
                . 'WHERE a.`zone_id` = z.`id` AND a.`area_name` LIKE :search_area))';
            $parameters['search_name'] = '%' . $filters['search'] . '%';
            $parameters['search_area'] = '%' . $filters['search'] . '%';
        }
        if ($filters['status'] !== '') {
            $where[] = 'z.`status` = :status';
            $parameters['status'] = $filters['status'];
        }
        $sorts = [
            'name-asc' => 'z.`name` ASC',
            'name-desc' => 'z.`name` DESC',
            'charge-asc' => 'z.`delivery_charge` ASC',
            'charge-desc' => 'z.`delivery_charge` DESC',
            'delivery-asc' => 'z.`min_delivery_days` ASC',
            'delivery-desc' => 'z.`max_delivery_days` DESC',
            'threshold-asc' => 'z.`free_shipping_threshold` ASC',
        ];
        $count = $this->connection->prepare(
            'SELECT COUNT(*) FROM `shipping_zones` z WHERE ' . implode(' AND ', $where)
        );
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $statement = $this->connection->prepare(
            'SELECT z.* FROM `shipping_zones` z WHERE ' . implode(' AND ', $where)
            . ' ORDER BY ' . $sorts[$filters['sort']]
            . ' LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $statement->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', $filters['limit'], PDO::PARAM_INT);
        $statement->bindValue(':offset', ($filters['page'] - 1) * $filters['limit'], PDO::PARAM_INT);
        $statement->execute();
        $zones = array_map(fn (array $row): array => $this->hydrate($row), $statement->fetchAll(PDO::FETCH_ASSOC));

        $summary = $this->connection->query(
            'SELECT COUNT(*) AS `total`, '
            . 'SUM(CASE WHEN `status` = \'active\' THEN 1 ELSE 0 END) AS `active`, '
            . 'SUM(CASE WHEN `free_shipping_threshold` > 0 THEN 1 ELSE 0 END) AS `threshold`, '
            . 'AVG(`delivery_charge`) AS `average_charge` FROM `shipping_zones`'
        )->fetch(PDO::FETCH_ASSOC);
        return [
            'zones' => $zones,
            'pagination' => [
                'page' => $filters['page'],
                'limit' => $filters['limit'],
                'total' => $total,
                'totalPages' => (int) ceil($total / $filters['limit']),
            ],
            'summary' => [
                'total' => (int) ($summary['total'] ?? 0),
                'active' => (int) ($summary['active'] ?? 0),
                'threshold' => (int) ($summary['threshold'] ?? 0),
                'averageCharge' => (float) ($summary['average_charge'] ?? 0),
            ],
        ];
    }

    public function find(int $id): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM `shipping_zones` WHERE `id` = :id LIMIT 1'
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function create(array $input): array
    {
        $this->connection->beginTransaction();
        try {
            $this->assertNameAvailable($input['name']);
            $this->insert($input);
            $id = (int) $this->connection->lastInsertId();
            $this->replaceAreas($id, $input['areas']);
            $zone = $this->find($id);
            $this->connection->commit();
            return $zone;
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    public function update(int $id, array $input): ?array
    {
        $this->connection->beginTransaction();
        try {
            $this->assertNameAvailable($input['name'], $id);
            $statement = $this->connection->prepare(
                'UPDATE `shipping_zones` SET `name` = :name, `delivery_charge` = :charge, '
                . '`free_shipping_threshold` = :threshold, `min_delivery_days` = :min_days, '
                . '`max_delivery_days` = :max_days, `status` = :status WHERE `id` = :id'
            );
            $statement->execute([
                'name' => $input['name'], 'charge' => $input['charge'],
                'threshold' => $input['threshold'], 'min_days' => $input['minDays'],
                'max_days' => $input['maxDays'], 'status' => $input['status'], 'id' => $id,
            ]);
            if ($statement->rowCount() === 0 && $this->find($id) === null) {
                $this->connection->rollBack();
                return null;
            }
            $this->replaceAreas($id, $input['areas']);
            $zone = $this->find($id);
            $this->connection->commit();
            return $zone;
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    public function setStatus(int $id, string $status): ?array
    {
        $statement = $this->connection->prepare(
            'UPDATE `shipping_zones` SET `status` = :status WHERE `id` = :id'
        );
        $statement->execute(['status' => $status, 'id' => $id]);
        if ($statement->rowCount() === 0) return $this->find($id);
        return $this->find($id);
    }

    public function delete(int $id): bool
    {
        $statement = $this->connection->prepare('DELETE FROM `shipping_zones` WHERE `id` = :id');
        $statement->execute(['id' => $id]);
        return $statement->rowCount() > 0;
    }

    public function quote(string $district, string $area, string $subtotal): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT z.* FROM `shipping_zones` z '
            . 'INNER JOIN `shipping_zone_areas` a ON a.`zone_id` = z.`id` '
            . 'WHERE z.`status` = \'active\' '
            . 'AND LOWER(z.`name`) = LOWER(:district) '
            . 'AND LOWER(a.`area_name`) = LOWER(:area) LIMIT 1'
        );
        $statement->execute(['area' => $area, 'district' => $district]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return null;
        $zone = $this->hydrate($row);
        $subtotalAmount = (float) $subtotal;
        $charge = $subtotalAmount > 0
            && (float) $zone['threshold'] > 0
            && $subtotalAmount >= (float) $zone['threshold']
            ? 0.0
            : (float) $zone['charge'];
        return [
            'zoneId' => $zone['id'],
            'zoneName' => $zone['name'],
            'deliveryTotal' => number_format($charge, 2, '.', ''),
            'minDays' => $zone['minDays'],
            'maxDays' => $zone['maxDays'],
        ];
    }

    private function insert(array $input): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO `shipping_zones` '
            . '(`name`, `delivery_charge`, `free_shipping_threshold`, `min_delivery_days`, `max_delivery_days`, `status`) '
            . 'VALUES (:name, :charge, :threshold, :min_days, :max_days, :status)'
        );
        $statement->execute([
            'name' => $input['name'], 'charge' => $input['charge'],
            'threshold' => $input['threshold'], 'min_days' => $input['minDays'],
            'max_days' => $input['maxDays'], 'status' => $input['status'],
        ]);
    }

    private function assertNameAvailable(string $name, ?int $excludeId = null): void
    {
        $sql = 'SELECT COUNT(*) FROM `shipping_zones` WHERE LOWER(`name`) = LOWER(:name)';
        $parameters = ['name' => $name];
        if ($excludeId !== null) {
            $sql .= ' AND `id` <> :id';
            $parameters['id'] = $excludeId;
        }
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        if ((int) $statement->fetchColumn() > 0) throw new \DomainException('A shipping zone with that name already exists.');
    }

    private function replaceAreas(int $zoneId, array $areas): void
    {
        $delete = $this->connection->prepare('DELETE FROM `shipping_zone_areas` WHERE `zone_id` = :zone_id');
        $delete->execute(['zone_id' => $zoneId]);
        $insert = $this->connection->prepare(
            'INSERT INTO `shipping_zone_areas` (`zone_id`, `area_name`) VALUES (:zone_id, :area_name)'
        );
        foreach ($areas as $area) {
            $insert->execute(['zone_id' => $zoneId, 'area_name' => $area]);
        }
    }

    private function hydrate(array $row): array
    {
        $areaStatement = $this->connection->prepare(
            'SELECT `area_name` FROM `shipping_zone_areas` WHERE `zone_id` = :zone_id ORDER BY `area_name`'
        );
        $areaStatement->execute(['zone_id' => (int) $row['id']]);
        $areas = $areaStatement->fetchAll(\PDO::FETCH_COLUMN);
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'areas' => array_values($areas),
            'charge' => (float) $row['delivery_charge'],
            'threshold' => (float) $row['free_shipping_threshold'],
            'minDays' => (int) $row['min_delivery_days'],
            'maxDays' => (int) $row['max_delivery_days'],
            'status' => ucfirst((string) $row['status']),
        ];
    }
}
