<?php
// ===== Configuração (exemplo) =====
// Copia este ficheiro para config.php e põe lá os teus dados.
// O config.php está no .gitignore: passwords nunca vão para o Git.
// No XAMPP, por defeito, o MySQL tem utilizador "root" sem password.

return [
    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'name'     => 'couriercms',
        'user'     => 'root',
        'password' => '',
    ],

    // true só no teu PC: as respostas de erro 500 trazem a mensagem técnica.
    // Na entrega fica false, para não mostrar detalhes internos a quem usa a API.
    'debug' => true,

    // Servico de rotas (OSRM). O servidor publico serve para a demonstracao;
    // se nao responder, as rotas usam uma estimativa em linha reta.
    'osrm' => [
        'url'     => 'https://router.project-osrm.org',
        'timeout' => 5,
    ],

    // Pagamentos (WP1). O MockGateway (mockgateway.com) e um servico externo que simula um banco.
    // Cria la um gateway e copia o "slug" e a chave secreta (sk_test_...) para aqui.
    // Sem slug/key, ou com 'mode' => 'local', os pagamentos sao simulados no proprio servidor.
    // Para trocar de chave basta mudar este ficheiro (nao ha codigo a alterar).
    'mockgateway' => [
        'mode'     => 'remote',            // 'remote' = MockGateway real; 'local' = simulacao
        'slug'     => '',                  // ex.: 'o-meu-gateway'
        'key'      => '',                  // ex.: 'sk_test_XXXXXXXX'  (secreta: nunca vai para o Git)
        'currency' => 'EUR',
    ],

    'session' => [
        'name' => 'COURIERSESSID',
    ],
];
