<?php

declare(strict_types=1);

namespace LeitorCnh\Extractor;

use LeitorCnh\Support\ArquivoTemporario;

/**
 * Prepara fotos para o OCR usando a extensão GD: corrige a orientação EXIF,
 * amplia imagens pequenas, converte para tons de cinza e aumenta o contraste.
 * Sem GD, a imagem original é usada.
 */
final class PreProcessadorImagem
{
    public function __construct(
        private readonly int $larguraMinima = 2000,
        private readonly int $larguraMaxima = 3500,
    ) {
    }

    public function disponivel(): bool
    {
        return \extension_loaded('gd');
    }

    /**
     * Gera uma versão tratada da imagem, opcionalmente girada.
     * Retorna o caminho de um PNG temporário (o chamador deve removê-lo).
     */
    public function preparar(string $caminho, int $rotacaoGraus = 0): string
    {
        $imagem = @imagecreatefromstring((string) file_get_contents($caminho));
        if ($imagem === false) {
            return $caminho;
        }

        $imagem = $this->corrigirOrientacao($imagem, $caminho);

        if ($rotacaoGraus !== 0) {
            $girada = imagerotate($imagem, -$rotacaoGraus, 0xFFFFFF);
            if ($girada !== false) {
                $imagem = $girada;
            }
        }

        $largura = imagesx($imagem);
        $altura = imagesy($imagem);
        $maior = max($largura, $altura);
        $escala = 1.0;
        if ($maior < $this->larguraMinima) {
            $escala = $this->larguraMinima / $maior;
        } elseif ($maior > $this->larguraMaxima) {
            $escala = $this->larguraMaxima / $maior;
        }
        if ($escala !== 1.0) {
            $redimensionada = imagescale($imagem, (int) round($largura * $escala), (int) round($altura * $escala), IMG_BICUBIC);
            if ($redimensionada !== false) {
                $imagem = $redimensionada;
            }
        }

        imagefilter($imagem, IMG_FILTER_GRAYSCALE);
        imagefilter($imagem, IMG_FILTER_CONTRAST, -25);

        $destino = ArquivoTemporario::criar('png');
        imagepng($imagem, $destino);

        return $destino;
    }

    private function corrigirOrientacao(\GdImage $imagem, string $caminho): \GdImage
    {
        if (!\function_exists('exif_read_data')) {
            return $imagem;
        }
        $exif = @exif_read_data($caminho);
        $graus = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($graus === 0) {
            return $imagem;
        }
        $girada = imagerotate($imagem, $graus, 0);

        return $girada !== false ? $girada : $imagem;
    }
}
