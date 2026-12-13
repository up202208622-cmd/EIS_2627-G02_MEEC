# API – Rotas (WP2) – Rafael

Todos os endpoints exigem sessão de estafeta (`Auth::role('courier')`). Erros: `{"error":{"code","message","fields?"}}`.

| Método | Caminho | O que faz |
|---|---|---|
| GET | `/api/courier/routes/available` | Encomendas aceites e pagas, ainda sem rota |
| POST | `/api/courier/routes/preview` | Valida capacidade e devolve paragens + trajeto (não grava) |
| POST | `/api/courier/routes` | Cria a rota (201) |
| GET | `/api/courier/routes` | Lista as minhas rotas |
| GET | `/api/courier/routes/{id}` | Detalhe com paragens e geometria |
| POST | `/api/courier/routes/{id}/start` | Inicia (encomendas passam a In Progress) |
| DELETE | `/api/courier/routes/{id}` | Cancela (só rotas planeadas) |

Corpo de `preview` e de criação: `{"vehicle_id": 1, "order_ids": [101,102]}`.

## Códigos de erro
- 422 `VALIDATION_ERROR` (vehicle_id / order_ids)
- 422 `ROUTE_OVER_CAPACITY` (peso ou volume acima do tipo de veículo; `fields.order_ids`)
- 404 `VEHICLE_NOT_FOUND`, `ROUTE_NOT_FOUND`
- 409 `VEHICLE_NOT_USABLE` (não aprovado ou seguro/inspeção caducados)
- 422 `VALIDATION_ERROR` com `fields.order_ids` quando uma encomenda não pode entrar (não é tua, não está paga/aceite ou já está noutra rota)
- 409 `ORDER_NOT_AVAILABLE` (só se outra rota a apanhar entretanto), `ROUTE_NOT_PLANNED`, `ROUTE_ALREADY_ACTIVE`
- Nota: `preview` devolve 200 com `capacity.fits=false` quando excede a capacidade; só a criação devolve 422 `ROUTE_OVER_CAPACITY`

## OSRM
URL e timeout em `config.php` (`osrm.url`, `osrm.timeout`). Se o OSRM não responder, a rota usa uma estimativa em linha reta ×1,3 (`source: "estimate"`, 35 km/h) e a página avisa.

## Como testar
- Sem MySQL: `php tests/run_routes.php` (80 testes, OSRM simulado).
- Com XAMPP: importar `sql/schema.sql` e depois `sql/seed_wp2_demo.sql` (encomendas 101–103 do Rui, `courier@demo.com`); abrir `courier.html#routes`.
- Com o Kangoo cabem as 3 encomendas; com a mota NMAX cabem 101+102 mas a 103 excede o volume.

## Integração na Courier page (alterações mínimas)
1. `courier.html`: `<link rel="stylesheet" href="css/courier-routes.css">`, entrada "Route planner" no menu (`href="#routes" data-section="routes"`), `<section class="courier-section" id="routes" hidden><div id="routes-root"></div></section>` e `<script src="js/courier-routes.js"></script>` depois de `courier.js`.
2. `js/courier.js` linha `SECTIONS`: acrescentar `'routes'`.

## Atualizações (integração final)

- `GET /courier/routes` devolve também `distance_km` e `duration_min` por rota. São aproximados (linha reta x1.3, sem chamar o OSRM); o traçado exato vem em `GET /courier/routes/{id}`.
- `GET /courier/orders/completed` (só estafeta): histórico das encomendas entregues, com `id`, `route_id`, `trip_km`, `weight_kg`, `volume_m3`, `price_total`, `delivered_at`.
- Sem internet ou sem a extensão cURL do PHP, o OSRM falha em silêncio e usa-se a estimativa (`source: "estimate"`). O preço faz o mesmo (distância em linha reta).

## Staff: encomendas, rotas e e-POD (só leitura)

- `GET /staff/overview` (staff/admin): `{ origin, orders[], routes[], proofs[] }`. Cada rota traz as encomendas pela ordem de entrega; cada encomenda traz cliente, estafeta, estado, coordenadas e peso.
- `GET /staff/orders/{id}/epod` (staff/admin): a imagem da prova de entrega (PNG/JPG). `404 POD_NOT_FOUND` se não existir. Os clientes e estafetas recebem `403`.

## Seguir encomenda (página inicial, sem login)

- `GET /track/{id}` (público): `{ id, status, message }`, onde `status` é Pending, Initiated, In Progress, RTO, Completed ou Cancelled e `message` é uma frase simples para o cliente. Não devolve moradas, nomes nem preços. `404 ORDER_NOT_FOUND` se o número não existir. Usado pelo formulário "Track an order" do `index.html` (`js/home.js`).
