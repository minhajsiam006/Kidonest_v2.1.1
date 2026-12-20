<?php
declare(strict_types=1);

namespace Kidonest\Product;

use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;
use PDO;

final class StoreCatalogController
{
    public function index(): void
    {
        $filters = $this->filters();
        if ($filters === null) {
            return;
        }

        $result = (new ProductRepository(ConnectionFactory::create()))->listPublished($filters);
        JsonResponse::success($result);
    }

    public function show(string $slug): void
    {
        $repository = new ProductRepository(ConnectionFactory::create());
        $product = $repository->findPublishedBySlug($slug);
        if ($product === null) {
            JsonResponse::error('not_found', 'The product was not found.', 404);
            return;
        }

        JsonResponse::success([
            'product' => $repository->toStorefront($product),
        ]);
    }

    public function image(string $publicId): void
    {
        $image = (new ProductRepository(ConnectionFactory::create()))
            ->findPublishedImage($publicId);
        if ($image === null) {
            JsonResponse::error('not_found', 'The product image was not found.', 404);
            return;
        }
        $path = ProductImageStorage::path((string) $image['storage_name']);
        if (!is_file($path) || !is_readable($path)) {
            JsonResponse::error('not_found', 'The product image was not found.', 404);
            return;
        }

        header('Content-Type: ' . $image['mime_type']);
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
    }

    private function filters(): ?array
    {
        $query = $_GET;
        $page = $this->integerQuery($query['page'] ?? '1', 'page', 1, 100000);
        if ($page === null) {
            return null;
        }
        $limit = $this->integerQuery($query['limit'] ?? '24', 'limit', 1, 100);
        if ($limit === null) {
            return null;
        }
        $search = $query['q'] ?? '';
        $category = $query['category'] ?? '';
        if (!is_string($search)
            || strlen($search) > 100
            || !is_string($category)
            || ($category !== ''
                && (strlen($category) > 70
                    || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $category) !== 1))
        ) {
            JsonResponse::error('invalid_query', 'The catalog query is invalid.', 400);
            return null;
        }

        return [
            'page' => $page,
            'limit' => $limit,
            'search' => trim($search),
            'category' => $category,
            'status' => '',
            'stock' => '',
            'sort' => 'created-desc',
        ];
    }

    private function integerQuery(
        mixed $value,
        string $label,
        int $minimum,
        int $maximum
    ): ?int
    {
        $parsed = is_string($value) || is_int($value)
            ? filter_var($value, FILTER_VALIDATE_INT)
            : false;
        if ($parsed === false || $parsed < $minimum || $parsed > $maximum) {
            JsonResponse::error(
                'invalid_query',
                'The ' . $label . ' parameter is invalid.',
                400
            );
            return null;
        }

        return $parsed;
    }

}
