<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\ApiException;
use App\Repository\ProductRepository;

// ===== Produtos do cliente: registar, editar, remover (RF-09) =====
final class ProductService
{
    // As mesmas categorias do <select> da página do cliente.
    public const CATEGORIES = ['Electronics', 'Food', 'Furniture', 'Clothes', 'Other'];
    private const MAX_WEIGHT_KG = 10000;
    private const MAX_VOLUME_M3 = 100;

    public function __construct(private readonly ProductRepository $products = new ProductRepository())
    {
    }

    public function listForClient(int $clientId): array
    {
        return array_map([self::class, 'toJson'], $this->products->findByClient($clientId));
    }

    public function create(int $clientId, array $input): array
    {
        $data = self::validate($input);
        $id = $this->products->create($clientId, $data);
        return self::toJson($this->products->findForClient($id, $clientId));
    }

    public function update(int $productId, int $clientId, array $input): array
    {
        $this->mustOwn($productId, $clientId);
        $data = self::validate($input);
        $this->products->update($productId, $clientId, $data);
        return self::toJson($this->products->findForClient($productId, $clientId));
    }

    public function delete(int $productId, int $clientId): void
    {
        $product = $this->mustOwn($productId, $clientId);
        if ((int) $product['in_active_order'] === 1) {
            throw ApiException::conflict('This product is in an active order and cannot be removed.', 'PRODUCT_IN_ACTIVE_ORDER');
        }
        // As encomendas antigas apontam para o produto (chave estrangeira em order_products):
        // apagá-lo estragava o histórico, por isso também não deixamos.
        if ((int) $product['in_any_order'] === 1) {
            throw ApiException::conflict('This product is in your order history and cannot be removed.', 'PRODUCT_IN_HISTORY');
        }
        $this->products->delete($productId, $clientId);
    }

    // Produto de outro cliente: 404 (não confirmamos que existe).
    private function mustOwn(int $productId, int $clientId): array
    {
        $product = $this->products->findForClient($productId, $clientId);
        if ($product === null) {
            throw ApiException::notFound('Product not found.', 'PRODUCT_NOT_FOUND');
        }
        return $product;
    }

    // Valida o corpo do pedido. Junta todos os erros, um por campo,
    // para a página os mostrar ao lado de cada campo.
    private static function validate(array $input): array
    {
        $errors = [];

        $description = trim((string) ($input['description'] ?? ''));
        if ($description === '') {
            $errors['description'] = 'This field is required.';
        } elseif (mb_strlen($description) > 120) {
            $errors['description'] = 'Use at most 120 characters.';
        }

        $category = (string) ($input['category'] ?? '');
        if (!in_array($category, self::CATEGORIES, true)) {
            $errors['category'] = 'Choose a category.';
        }

        $weight = self::number($input['weight_kg'] ?? null);
        if ($weight === null || $weight <= 0 || $weight > self::MAX_WEIGHT_KG) {
            $errors['weight_kg'] = 'Enter a weight between 0 and ' . self::MAX_WEIGHT_KG . ' kg.';
        }

        $volume = self::number($input['volume_m3'] ?? null);
        if ($volume === null || $volume <= 0 || $volume > self::MAX_VOLUME_M3) {
            $errors['volume_m3'] = 'Enter a volume between 0 and ' . self::MAX_VOLUME_M3 . ' m³.';
        }

        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        return [
            'description' => $description,
            'category'    => $category,
            'weight_kg'   => round($weight, 2),
            'volume_m3'   => round($volume, 3),
        ];
    }

    // Aceita 12.5, "12.5" e "12,5". Devolve null se não for um número.
    public static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $text = str_replace(',', '.', trim((string) $value));
        return is_numeric($text) ? (float) $text : null;
    }

    // A BD devolve DECIMAL como texto: aqui passa a número para o JSON.
    private static function toJson(array $row): array
    {
        return [
            'id'              => (int) $row['id'],
            'description'     => $row['description'],
            'category'        => $row['category'],
            'weight_kg'       => (float) $row['weight_kg'],
            'volume_m3'       => (float) $row['volume_m3'],
            'created_at'      => $row['created_at'],
            'in_active_order' => (int) $row['in_active_order'] === 1,
            'in_any_order'    => (int) $row['in_any_order'] === 1,
        ];
    }
}
