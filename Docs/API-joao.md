# API – Produtos, encomendas, preço e pagamento WP1 (João)

Rotas em `api/routes/orders.php`. Todas devolvem JSON. Erros no formato do núcleo
(422 com erros por campo, 404, 409, 502 quando o MockGateway não responde).

## Produtos (cliente)

| Método | Rota | Corpo | Resposta |
| --- | --- | --- | --- |
| GET | `/api/products` | – | `[{id, description, category, weight_kg, volume_m3, created_at, in_active_order, in_any_order}]` |
| POST | `/api/products` | `{description, category, weight_kg, volume_m3}` | o produto criado (201) |
| PUT | `/api/products/{id}` | igual ao POST | o produto atualizado |
| DELETE | `/api/products/{id}` | – | `{deleted: true}`; 409 se o produto estiver numa encomenda |

Categorias: `Electronics`, `Food`, `Furniture`, `Clothes`, `Other`.

## Encomendas (cliente)

| Método | Rota | Corpo | Resposta |
| --- | --- | --- | --- |
| GET | `/api/orders` | – | todas as encomendas do cliente; o campo `active` separa ativas e histórico |
| POST | `/api/orders/estimate` | ver abaixo | parcelas do preço, sem gravar |
| POST | `/api/orders` | ver abaixo | a encomenda criada, em estado `Pending` (201) |
| POST | `/api/orders/{id}/cancel` | – | a encomenda; só se estiver `Pending` e não paga |

Corpo de `estimate` e de `orders`:

```json
{ "origin_lat": 41.178, "origin_long": -8.598, "dest_lat": 41.1496, "dest_long": -8.6109,
  "products": [ { "id": 3, "quantity": 2 }, { "id": 7 } ] }
```

Resposta de `estimate`:

```json
{ "distance_km": 3.34, "weight_kg": 6.4, "volume_m3": 0.06, "volumetric_weight_kg": 12,
  "chargeable_weight_kg": 12, "base_fee": 2.5, "distance_fee": 1.34, "weight_fee": 3.6,
  "total": 7.44, "distance_source": "osrm" }
```

`distance_source` é `osrm` (distância por estrada, `src/Gateway/OsrmDistance.php`) ou `straight_line` quando o OSRM não responde (usa-se a distância em linha reta).

## Pagamento WP1 (cliente)

| Método | Rota | Corpo | Resposta |
| --- | --- | --- | --- |
| POST | `/api/orders/{id}/pay` | – | `{payment_id, order_id, kind, amount, status, checkout_url, mode}` (201) |
| POST | `/api/payments/{id}/verify` | – | `{payment_id, order_id, kind, amount, status, paid_at}` |
| POST | `/api/payments/{id}/simulate` | `{"result": "paid" \| "failed"}` | igual ao verify; só no modo `local` |

`mode` é `remote` (há chave do MockGateway no `config.php`) ou `local` (pagamento simulado).

## Para os estafetas

| Método | Rota | Resposta |
| --- | --- | --- |
| GET | `/api/orders/available` | encomendas **pagas**, `Pending`, sem estafeta e sem rota, com peso e volume |

## Funções PHP para os outros módulos

| Quem | Chamada | O que faz |
| --- | --- | --- |
| Guilherme (WP4) | `(new PricingService())->recalculate($orderId, $pesoReal)` | devolve `extra_fee`, `return_fee`, `total_due`, `new_price`; não grava nada |
| Guilherme (WP4) | `(new PaymentService())->createCharge($orderId, $valor, 'rto_fee')` | cria a cobrança e devolve `checkout_url` |
| Todos | `(new PaymentService())->isPaid($orderId)` | `true` se a encomenda já foi paga |
| Rafael (WP2) / Miguel (WP3) | `(new OrderService())->availableForCouriers()` | o mesmo que `GET /api/orders/available` |
| SQL | `OrderRepository::PAID` | condição SQL "encomenda paga", para usar nas queries dos estafetas |
| Rafael (WP2) | `(new OsrmDistance())->km($lat1, $long1, $lat2, $long2)` | distância por estrada entre dois pontos (km); lança `RuntimeException` sem rede |

## Configuração do MockGateway

Sem esta secção no `config.php`, os pagamentos funcionam em modo `local` (simulados na página).
Para usar o MockGateway a sério, acrescentar ao array do `config.php` (e ao `config.example.php`, sem a chave):

```php
'mockgateway' => [
    'mode'     => 'remote',        // 'local' para simular sem rede
    'slug'     => 'o-slug-do-gateway',
    'key'      => 'sk_test_...',
    'currency' => 'EUR',
],
```

## Testado com

Os branches `feat/core-auth`, `feat/home-stats`, `feat/delivery-code` e `feat/veiculos-despacho` juntos,
com o `sql/schema.sql`: login real, produtos, encomenda, pagamento e, depois de paga, a proposta do
despacho do Miguel (`GET /courier/offers/current`) aparece ao estafeta.
