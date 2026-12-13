<?php
declare(strict_types=1);

// Ajudas dos testes da e-POD: uma imagem PNG mínima válida e uma pasta temporária para os ficheiros.

function testPod(string $type = 'signature'): array
{
    // PNG de 1x1 píxel
    $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    return ['type' => $type, 'image' => 'data:image/png;base64,' . $png];
}

function testProofRoot(): string
{
    static $dir = null;
    if ($dir === null) {
        $dir = sys_get_temp_dir() . '/couriercms_pod_' . getmypid();
        @mkdir($dir . '/uploads/pod', 0775, true);
    }
    return $dir;
}

function testProofStorage(): \App\Service\ProofStorage
{
    return new \App\Service\ProofStorage(testProofRoot());
}
