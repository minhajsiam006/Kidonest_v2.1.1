<?php
declare(strict_types=1);

namespace Kidonest\Category;

use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\JsonResponse;

final class StoreCategoryController
{
    public function index(): void
    {
        $categories = (new CategoryRepository(ConnectionFactory::create()))->listActive();
        JsonResponse::success(['categories' => $categories]);
    }
}
