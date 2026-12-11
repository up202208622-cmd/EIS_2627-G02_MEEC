<?php
declare(strict_types=1);

namespace App\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Service\ProductService;

// Camada de apresentação: lê o pedido, chama o serviço e devolve JSON.
final class ProductController
{
    public function __construct(private readonly ProductService $products = new ProductService())
    {
    }

    // GET /api/products
    public function index(Request $request): void
    {
        Response::json($this->products->listForClient((int) $request->user['id']));
    }

    // POST /api/products  { description, category, weight_kg, volume_m3 }
    public function store(Request $request): void
    {
        Response::json($this->products->create((int) $request->user['id'], self::body($request)), 201);
    }

    // PUT /api/products/{id}  (mesmo corpo)
    public function update(Request $request): void
    {
        Response::json($this->products->update($request->intParam('id'), (int) $request->user['id'], self::body($request)));
    }

    // DELETE /api/products/{id}
    public function destroy(Request $request): void
    {
        $this->products->delete($request->intParam('id'), (int) $request->user['id']);
        Response::json(['deleted' => true]);
    }

    private static function body(Request $request): array
    {
        return [
            'description' => $request->input('description', ''),
            'category'    => $request->input('category', ''),
            'weight_kg'   => $request->input('weight_kg'),
            'volume_m3'   => $request->input('volume_m3'),
        ];
    }
}
