<?php

declare(strict_types=1);

namespace LeitorCnh\Tests\Support;

/**
 * Gera CNHs FICTÍCIAS (PDF e imagem) a partir das fixtures de texto, para
 * testar o fluxo completo sem usar documentos reais de ninguém.
 */
final class GeradorCnhFicticia
{
    /**
     * PDF mínimo com fonte Courier (monoespaçada), uma linha de texto por linha da fixture.
     */
    public static function pdf(string $texto, string $destino): void
    {
        $linhas = explode("\n", rtrim($texto));
        $tamanho = 9;
        $altura = 20 + \count($linhas) * 12;

        $conteudo = "BT\n/F1 {$tamanho} Tf\n";
        foreach ($linhas as $i => $linha) {
            $y = $altura - 15 - $i * 12;
            $linha = self::paraWinAnsi($linha);
            $linha = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $linha);
            $conteudo .= "1 0 0 1 20 {$y} Tm ({$linha}) Tj\n";
        }
        $conteudo .= "ET\n";

        $objetos = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 {$altura}] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>",
            '<< /Length ' . \strlen($conteudo) . " >>\nstream\n" . $conteudo . 'endstream',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objetos as $i => $obj) {
            $offsets[] = \strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $obj . "\nendobj\n";
        }
        $xref = \strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (\count($objetos) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }
        $pdf .= 'trailer << /Size ' . (\count($objetos) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        file_put_contents($destino, $pdf);
    }

    /**
     * Desenha o texto numa imagem (simula foto/scan). Retorna false se não houver GD/fonte.
     */
    public static function imagem(string $texto, string $destino, int $rotacao = 0, ?string $fonte = null): bool
    {
        $fonte ??= self::fonte();
        if ($fonte === null || !\function_exists('imagettftext')) {
            return false;
        }

        $linhas = explode("\n", rtrim($texto));
        $tamanho = 22;
        $larguraChar = 18;
        $alturaLinha = 42;
        $largura = 60 + max(array_map('mb_strlen', $linhas)) * $larguraChar;
        $altura = 60 + \count($linhas) * $alturaLinha;

        $img = imagecreatetruecolor($largura, $altura);
        $fundo = imagecolorallocate($img, 236, 242, 228); // verde-claro da CNH
        $tinta = imagecolorallocate($img, 25, 25, 25);
        imagefill($img, 0, 0, $fundo);

        foreach ($linhas as $i => $linha) {
            imagettftext($img, $tamanho, 0, 30, 50 + $i * $alturaLinha, $tinta, $fonte, $linha);
        }

        if ($rotacao !== 0) {
            $img = imagerotate($img, $rotacao, $fundo);
        }

        return str_ends_with($destino, '.png') ? imagepng($img, $destino) : imagejpeg($img, $destino, 85);
    }

    public static function fonte(): ?string
    {
        foreach ([
            '/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf',
            '/usr/share/fonts/dejavu/DejaVuSansMono.ttf',
            '/usr/share/fonts/TTF/DejaVuSansMono.ttf',
            '/Library/Fonts/Courier New.ttf',
            'C:\\Windows\\Fonts\\cour.ttf',
        ] as $caminho) {
            if (is_file($caminho)) {
                return $caminho;
            }
        }

        return null;
    }

    private static function paraWinAnsi(string $texto): string
    {
        $convertido = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $texto);

        return $convertido !== false ? $convertido : $texto;
    }
}
