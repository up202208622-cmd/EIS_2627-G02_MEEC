<?php
declare(strict_types=1);

namespace App\Service;

// ===== Ficheiros da prova de entrega (e-POD) =====
// O estafeta envia a assinatura desenhada no ecrã ou uma foto, como imagem em "data URL"
// (data:image/png;base64,....). Aqui verifica-se, descodifica-se e guarda-se em uploads/pod/
// com um nome aleatório. O tipo é confirmado pelo conteúdo (finfo), não pelo que o cliente diz.
// O uploads/.htaccess impede o Apache de servir estes ficheiros: só saem pela API, ao Staff/Admin.
final class ProofStorage
{
    public const FOLDER = 'uploads/pod';
    public const MAX_BYTES = 1536 * 1024;   // 1,5 MB já descodificado
    public const TYPES = ['signature', 'photo'];

    private const ALLOWED = ['image/png' => 'png', 'image/jpeg' => 'jpg'];

    public function __construct(private ?string $projectRoot = null)
    {
        $this->projectRoot ??= dirname(__DIR__, 2);
    }

    /**
     * Valida o campo "pod" do pedido. Devolve [tipo, bytes, extensão] ou lança a mensagem de erro (string)
     * através do array ['error' => '...'].
     *
     * @return array{type?: string, bytes?: string, ext?: string, error?: string}
     */
    public function parse(mixed $pod): array
    {
        if (!is_array($pod) || !is_string($pod['type'] ?? null) || !is_string($pod['image'] ?? null)) {
            return ['error' => 'Add the proof of delivery (signature or photo).'];
        }
        if (!in_array($pod['type'], self::TYPES, true)) {
            return ['error' => 'The proof must be a signature or a photo.'];
        }
        if (!preg_match('#^data:image/(?:png|jpeg);base64,([A-Za-z0-9+/=\s]+)$#', $pod['image'], $m)) {
            return ['error' => 'The proof must be a PNG or JPG image.'];
        }
        if (strlen($m[1]) > (int) (self::MAX_BYTES * 4 / 3) + 16) {
            return ['error' => 'The image is larger than 1.5 MB.'];
        }
        $bytes = base64_decode(preg_replace('/\s+/', '', $m[1]), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return ['error' => 'The image is not valid or is larger than 1.5 MB.'];
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!isset(self::ALLOWED[$mime])) {
            return ['error' => 'The proof must be a PNG or JPG image.'];
        }
        return ['type' => $pod['type'], 'bytes' => $bytes, 'ext' => self::ALLOWED[$mime]];
    }

    /** Guarda os bytes e devolve o caminho relativo para a base de dados. */
    public function store(string $bytes, string $ext): string
    {
        $relative = self::FOLDER . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
        $target = $this->projectRoot . '/' . $relative;
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0775, true)) {
            throw new \RuntimeException('Cannot create the uploads/pod folder.');
        }
        if (file_put_contents($target, $bytes) === false) {
            throw new \RuntimeException('Could not save the proof of delivery.');
        }
        return $relative;
    }

    public function delete(string $relative): void
    {
        $path = $this->absolutePath($relative);
        if ($path !== null && is_file($path)) {
            unlink($path);
        }
    }

    /** Caminho no disco, só se estiver mesmo dentro de uploads/pod (nada de "../"). */
    public function absolutePath(?string $relative): ?string
    {
        if ($relative === null || !str_starts_with($relative, self::FOLDER . '/') || str_contains($relative, '..')) {
            return null;
        }
        return $this->projectRoot . '/' . $relative;
    }
}
