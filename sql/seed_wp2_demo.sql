-- =====================================================================
--  CourierCMS - dados extra para DEMONSTRAR o WP2 (rotas agrupadas)
--  Correr DEPOIS do schema.sql (phpMyAdmin > base couriercms > Importar).
--
--  Junta 3 encomendas ja pagas e aceites pelo Rui Martins (courier@demo.com),
--  ainda sem rota:
--    101  livros       12.5 kg / 0.04 m3   Foz -> Boavista
--    102  portatil      2.2 kg / 0.01 m3   Bolhao -> Gaia
--    103  cadeira      14.0 kg / 0.35 m3   Maia -> FEUP
--  Com a Renault Kangoo (carrinha: 1000 kg / 8 m3) cabem as tres.
--  Com a Yamaha NMAX (mota: 30 kg / 0.18 m3) cabem a 101 e a 102,
--  mas a 103 faz passar o volume (0.40 m3) e a rota e recusada.
-- =====================================================================
USE couriercms;

INSERT INTO orders (id, client_id, courier_id, route_id, route_sequence, origin_lat, origin_long, dest_lat, dest_long,
                    distance_km, declared_weight_kg, declared_vol_m3, actual_weight_kg, price_total, status, attempt, created_at, delivered_at) VALUES
  (101, 1, 2, NULL, NULL, 41.152,  -8.676,  41.158,  -8.629,  5.4, 12.5, 0.04, NULL,  8.41, 'Initiated', 1, '2026-11-16 10:00:00', NULL),
  (102, 8, 2, NULL, NULL, 41.1495, -8.6065, 41.1239, -8.6118, 3.1,  2.2, 0.01, NULL,  4.40, 'Initiated', 1, '2026-11-16 11:00:00', NULL),
  (103, 1, 2, NULL, NULL, 41.2357, -8.6199, 41.178,  -8.596, 12.6, 14.0, 0.35, NULL, 28.54, 'Initiated', 1, '2026-11-16 12:00:00', NULL);

INSERT INTO order_products (order_id, product_id, quantity) VALUES (101, 1, 1), (102, 5, 1), (103, 4, 1);

INSERT INTO payments (order_id, kind, amount, gateway_ref, status, created_at, paid_at) VALUES
  (101, 'order',  8.41, 'MG-1101', 'paid', '2026-11-16 10:00:00', '2026-11-16 10:01:00'),
  (102, 'order',  4.40, 'MG-1102', 'paid', '2026-11-16 11:00:00', '2026-11-16 11:01:00'),
  (103, 'order', 28.54, 'MG-1103', 'paid', '2026-11-16 12:00:00', '2026-11-16 12:01:00');

INSERT INTO dispatch_offers (order_id, courier_id, distance_km, offered_at, expires_at, status) VALUES
  (101, 2, 1.8, '2026-11-16 10:02:00', '2026-11-16 10:03:00', 'accepted'),
  (102, 2, 2.4, '2026-11-16 11:02:00', '2026-11-16 11:03:00', 'accepted'),
  (103, 2, 3.0, '2026-11-16 12:02:00', '2026-11-16 12:03:00', 'accepted');

INSERT INTO delivery_codes (order_id, code, generated_at) VALUES
  (101, '573142', '2026-11-16 10:02:30'),
  (102, '690218', '2026-11-16 11:02:30'),
  (103, '841305', '2026-11-16 12:02:30');
