# API – Admin (tarifas, dashboard, CSV) e WP4 repesagem/RTO (Guilherme)

Para o Rafael juntar ao `API.md`. Todas as rotas começam em `/api` e respondem em JSON
(exceto a exportação, que devolve um `.csv`). Erros no formato comum do núcleo do Gonçalo.

Depende do módulo do João (`PricingService`, `PaymentService`, `PricingRepository`): este PR entra
**depois** do PR do João.

## Ficheiros (todos novos ou só meus)

```
api/routes/admin.php            rotas do Admin
api/routes/reweigh.php          rotas do WP4
src/Controller/                 AdminController, ReweighController
src/Service/                    RateService, DashboardService, CsvService, ReweighService
src/Repository/                 RateRepository, DashboardRepository, CsvRepository, ReweighRepository
admin.html, js/admin.js, css/admin.css      Admin page ligada à API
js/courier-reweigh.js, js/client-rto.js, css/reweigh.css   blocos do WP4 para as páginas do Courier e do Client
tests/run_admin.php, tests/run_reweigh.php  testes (SQLite, como os do Miguel)
```

Usa o `schema.sql` do Rafael **sem alterações** (tabelas `pricing_rates`, `reweigh_events`,
`payments.kind = 'rto_fee'`, `orders.status = 'RTO'` e as vistas do dashboard).

## Admin – tarifas (enunciado, secção 5)

| Método | Rota | Acesso | Corpo | Resposta |
|---|---|---|---|---|
| GET | `/admin/rates` | admin | – | `{current, history, example}` |
| PUT | `/admin/rates` | admin | `{base_fee, rate_km, rate_kg}` | igual ao GET · 422 por campo |

- Cada alteração é uma **linha nova** em `pricing_rates` (a ativa é a de maior id). Fica o histórico e as
  encomendas já criadas mantêm o preço. O `PricingService` do João lê sempre a linha ativa.
- Validação: números de 0 a 1000 €, no máximo 2 casas decimais. Aceita `"0,40"`.
- `example` é o exemplo do enunciado (15 km, 3 kg, 0,02 m³) calculado com as tarifas ativas: 9,70 € com as iniciais.

## Admin – dashboard (enunciado, secção 6)

| Método | Rota | Acesso | Resposta |
|---|---|---|---|
| GET | `/admin/dashboard` | admin | ver abaixo |

```json
{ "accounts": {"clients": 2, "couriers_active": 4, "couriers_pending": 3, "staff_active": 1, "staff_pending": 0},
  "orders": {"by_status": {"Pending": 2, "Initiated": 1, "In Progress": 2, "Completed": 4, "Cancelled": 1, "RTO": 1},
             "total": 11, "completed": 4, "in_transit": 3, "pending": 2, "on_hold": 1},
  "orders_last_days": [{"date": "2026-12-04", "total": 0}, ...],
  "vehicles_by_type": [{"type": "Van", "total": 5}, ...],
  "couriers_by_type": [{"type": "Van", "total": 2}, ...],
  "monthly_gains": [{"month": "2026-10", "gains": 13.72}, ...],
  "revenue": {"total": 87.23, "orders": 87.23, "rto_fees": 0, "payments": 9},
  "delivery": {"delivered": 4, "average_hours": 22.4},
  "rto": {"orders_with_rto": 1, "orders_handled": 8, "rate_percent": 12.5, "by_status": {"awaiting_payment": 1, "paid": 0, "returned": 0}} }
```

## Admin – importação/exportação CSV (enunciado, secção 6)

| Método | Rota | Acesso | Corpo | Resposta |
|---|---|---|---|---|
| GET | `/admin/export/{entity}` | admin | – | ficheiro `.csv` |
| POST | `/admin/import/{entity}` | admin | `{csv: "conteúdo do ficheiro"}` | 201 `{entity, imported}` · 422 |

`entity` = `users` (clientes e estafetas), `staff`, `vehicles` ou `orders`.

| Importar | Colunas obrigatórias | Opcionais |
|---|---|---|
| users | name, username, email, phone, nif, role (`client`/`courier`), password | employee_number (`CRR-0000`), status |
| staff | name, username, email, phone, nif, employee_number (`STF-0000`), password | status |
| vehicles | courier_email, vehicle_type, license_plate, model, insurance_expiry_date, inspection_expiry_date | approval_status (`pending`/`approved`) |
| orders | client_email, origin_lat, origin_long, dest_lat, dest_long, declared_weight_kg, declared_vol_m3 | – |

- **Tudo ou nada:** todas as linhas são validadas primeiro (mesmas regras do registo e dos veículos). Se houver
  erros, nada é gravado e a resposta é `422 IMPORT_INVALID` com `fields.rows = [{line, field, message}, ...]`.
  Problemas no ficheiro (colunas em falta, vazio, > 1 MB) vêm em `fields.file`.
- Separador `,` ou `;` (o Excel em português grava com `;`); aceita o BOM do Excel.
- As passwords importadas são guardadas com `password_hash` (bcrypt). A exportação **nunca** inclui passwords.
- Encomendas importadas ficam `Pending` e **não pagas** (só aparecem aos estafetas depois de pagas, WP1). O preço
  vem da fórmula do `PricingService`, com a distância em linha reta.
- Proteção contra *CSV injection*: um texto exportado começado por `= + - @` leva um apóstrofo à frente
  (números negativos, como as longitudes, não).

## Admin – aprovações de staff e perfil

Não há rotas novas: a Admin page usa as do Miguel (`GET /staff/accounts?role=staff&status=…`,
`POST /staff/accounts/{id}/approve|reject`) e o `GET/PUT /me` do Gonçalo (formulário comum `profile.js`).

## WP4 – repesagem e RTO (enunciado, secção 4.4)

| Método | Rota | Acesso | Corpo | Resposta |
|---|---|---|---|---|
| GET | `/courier/parcels` | estafeta | – | encomendas `Initiated`/`In Progress`/`RTO` do estafeta |
| POST | `/courier/parcels/{id}/reweigh` | estafeta da encomenda | `{actual_weight_kg}` | ver abaixo · 404 · 409 · 422 |
| GET | `/orders/{id}/rto` | cliente dono | – | explicação e valores · 404 `NO_RTO` |
| POST | `/orders/{id}/rto/pay` | cliente dono | – | 201 cobrança `rto_fee` (`payment_id`, `checkout_url`, `mode`) |
| POST | `/orders/{id}/rto/release` | cliente dono | – | depois de pago, a encomenda volta à entrega · 409 `RTO_NOT_PAID` |
| POST | `/orders/{id}/rto/return` | cliente dono | – | sem pagar, volta à origem (`Cancelled`) |

Fluxo:

1. O estafeta pesa a encomenda (só em `Initiated` ou `In Progress`).
2. Peso real ≤ declarado: guarda `orders.actual_weight_kg` e a entrega continua (`{"rto": false}`).
3. Peso real > declarado: `PricingService::recalculate()` (João) calcula
   `extra_fee = (peso cobrável novo − antigo) × Rate_kg` e `return_fee = distância × Rate_km`.
   Numa transação: a encomenda passa a `RTO` e cria-se uma linha em `reweigh_events` (`awaiting_payment`).
   Resposta `{"rto": true, "pricing": {..., "total_due": 3.78}}`.
4. O cliente vê a explicação e paga com o `PaymentService::createCharge($id, $total, 'rto_fee')` do João
   (MockGateway ou modo local). Depois de `verify`/`simulate` darem `paid`, `release` fecha o evento
   (`paid`), soma o valor ao `price_total` e devolve a encomenda a `In Progress` (se a rota já arrancou,
   WP2) ou a `Initiated`.
5. Se o cliente não quiser pagar, `return` fecha o evento (`returned`), a encomenda fica `Cancelled` e a
   cobrança pendente passa a `failed`.

Regras:

- O valor a pagar vem sempre da BD (evento), nunca do browser.
- Uma encomenda em `RTO` não pode ser entregue: o e-POD do Gonçalo (WP5) só aceita `In Progress`.
- Depois de o cliente pagar um RTO, pesar de novo dá `409 WEIGHT_SETTLED` (não se cobra o mesmo excesso duas vezes).
- Para saber se o evento em aberto está pago, compara-se o número de pagamentos `rto_fee` pagos com o
  número de eventos já resolvidos como `paid` (não depende de datas do MySQL vs PHP).

## Ligar os blocos do WP4 às páginas dos colegas (3 linhas em cada)

**Courier page (Rafael)** – `courier.html`:

1. No `<head>`, depois do `courier-routes.css`: `<link rel="stylesheet" href="css/reweigh.css">`
2. Na secção "My deliveries", logo a seguir ao painel `<section class="panel" id="active">…</section>`:
   `<div id="reweigh-panel"></div>`
3. Depois do `courier-routes.js`: `<script src="js/courier-reweigh.js"></script>`

**Client page (João)** – `client.html`:

1. No `<head>`, depois do `client.css`: `<link rel="stylesheet" href="css/reweigh.css">`
2. Na vista "Active orders", logo a seguir ao `<h1 id="t-active">`: `<div id="rto-panel"></div>`
3. Depois do `client.js`: `<script src="js/client-rto.js"></script>`

O bloco do cliente só aparece quando há encomendas em RTO. Usa o `GET /orders` do João para as encontrar e o
mesmo fluxo de pagamento (`verify` no MockGateway ou `simulate` no modo local).

## Testar

```
php tests/run_reweigh.php      54 testes (WP4)
php tests/run_admin.php        59 testes (tarifas, dashboard, CSV)
php tests/check_sql_params.php
```

No XAMPP, depois de importar o `schema.sql`:

- **Admin:** `admin@demo.com / Admin1234`.
- **WP4:** entrar como `courier@demo.com / Courier123` e pesar a encomenda #5 com 3 kg. Depois entrar como
  `client2@demo.com / Demo1234` e, em "Active orders", pagar os 3,78 €.
- A encomenda #9 do `schema.sql` já está em RTO (4,34 €) para mostrar a devolução.

## Prazo de pagamento do RTO (extra aceite pelo professor)

- `GET /admin/rto-deadline` -> `{ "days": 5 }`; `PUT /admin/rto-deadline` `{ "days": 7 }` (1 a 365). Só o admin. O valor fica na tabela `settings` (`rto_deadline_days`).
- Passados X dias sem pagamento, o RTO fecha-se sozinho (`returnToOrigin`): a encomenda passa a `Cancelled`, deixa de aparecer ao estafeta e **não há reembolso**. Não há tarefa agendada: a verificação corre quando se lê a página do estafeta, a rota, o RTO do cliente, o dashboard ou o Staff (`RtoDeadlineService::closeOverdue`).
- `GET /orders/{id}/rto` devolve também `deadline_days` e `deadline_at`. Depois do prazo, `rto/pay` responde `409 NOT_ON_HOLD`.
- O RTO do seed (encomenda 9) tem a data relativa a "agora - 1 dia", para não expirar antes da demonstração.
