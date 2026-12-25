<?php

declare(strict_types=1);

namespace CampusCart\Controllers;

use CampusCart\Core\Request;
use CampusCart\Core\Response;
use CampusCart\Core\Session;
use CampusCart\Core\Validator;
use CampusCart\Services\ProductService;

final class ProductController
{
    public function __construct(private readonly ProductService $productService)
    {
    }

    public function index(Request $request): void
    {
        Session::close();
        $q = $request->queryString('q');
        $category = $request->queryString('category');
        $pg = Validator::pagination($request, 20, 100);

        $data = $this->productService->listPublic($q, $category, $pg['page'], $pg['limit']);
        Response::success($data);
    }

    /**
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): void
    {
        Session::close();
        $id = Validator::positiveIdParam($params, 'id');
        Response::success($this->productService->getPublic($id));
    }

    public function categories(Request $request): void
    {
        Session::close();
        Response::success($this->productService->listCategories());
    }
}
