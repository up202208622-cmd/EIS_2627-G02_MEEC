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

    // ===== Pagamentos (WP1) - MockGateway (https://mockgateway.com) =====
    // O MockGateway e um servico externo que simula um banco.
    //
    // MODO ATUAL: 'local' -> os pagamentos sao simulados no proprio servidor
    //             (aparece o ecra "Payment succeeds / Payment fails"). Nao precisa de internet nem de chave.
    //
    // NO DIA DA APRESENTACAO (para usar o MockGateway real):
    //   1. Trocar 'mode' para 'remote'.
    //   2. Preencher 'slug' e 'key' com os dados que o professor der.
    //   3. Gravar o ficheiro (nao e preciso reiniciar o Apache).
    // Se a chave estiver errada, o pagamento falha com PAYMENT_GATEWAY_ERROR.
    // Para voltar a simulacao: 'mode' => 'local'.
    'mockgateway' => [
        'mode'     => 'local',             // 'local' = simulacao | 'remote' = MockGateway real
        'slug'     => '',                  // ex.: 'o-meu-gateway'          (dado pelo professor)
        'key'      => '',                  // ex.: 'sk_test_XXXXXXXX'       (secreta: nunca vai para o Git)
        'currency' => 'EUR',
    ],

    'session' => [
        'name' => 'COURIERSESSID',
    ],
];
