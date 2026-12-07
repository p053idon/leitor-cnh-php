<?php

declare(strict_types=1);

namespace LeitorCnh\Tests\Integration;

use LeitorCnh\Exception\ArquivoInvalidoException;
use LeitorCnh\LeitorCnh;
use LeitorCnh\Ocr\TesseractOcr;
use LeitorCnh\Support\ArquivoTemporario;
use LeitorCnh\Support\Processo;
use LeitorCnh\Tests\Support\GeradorCnhFicticia;
use PHPUnit\Framework\TestCase;

/**
 * Fluxo completo com arquivos gerados na hora (CNHs fictícias).
 * Requer poppler-utils e tesseract-ocr(-por); os testes são pulados se faltarem.
 */
final class LeitorCnhTest extends TestCase
{
    /** @var list<string> */
    private array $temporarios = [];

    protected function tearDown(): void
    {
        foreach ($this->temporarios as $arquivo) {
            ArquivoTemporario::remover($arquivo);
        }
    }

    public function testPdfNativo(): void
    {
        if (!Processo::existe('pdftotext')) {
            self::markTestSkipped('pdftotext (poppler-utils) não instalado.');
        }
        $pdf = $this->temporario('pdf');
        GeradorCnhFicticia::pdf((string) file_get_contents(__DIR__ . '/../fixtures/cnh_2017_pdftotext.txt'), $pdf);

        $cnh = (new LeitorCnh())->ler($pdf);

        self::assertSame('pdf_texto', $cnh->origem);
        self::assertSame('JOAO CARLOS DA SILVA PEREIRA', $cnh->nome);
        self::assertSame('529.982.247-25', $cnh->cpf);
        self::assertSame('01234567807', $cnh->numeroRegistro);
        self::assertSame('2031-08-20', $cnh->dataValidade);
        self::assertSame('MARIA APARECIDA DA SILVA PEREIRA', $cnh->nomeMae);
    }

    public function testFotoGiradaComOcr(): void
    {
        $this->exigirOcr();
        $foto = $this->temporario('jpg');
        if (!GeradorCnhFicticia::imagem((string) file_get_contents(__DIR__ . '/../fixtures/cnh_2022_pdftotext.txt'), $foto, 90)) {
            self::markTestSkipped('GD/FreeType ou fonte DejaVu indisponível.');
        }

        $cnh = (new LeitorCnh())->ler($foto);

        self::assertSame('ocr', $cnh->origem);
        self::assertSame('ANA BEATRIZ SOUZA LIMA', $cnh->nome);
        self::assertSame('111.444.777-35', $cnh->cpf);
        self::assertSame('1993-07-22', $cnh->dataNascimento);
        self::assertSame('98765432109', $cnh->numeroRegistro);
        self::assertSame('B', $cnh->categoria);
        self::assertSame('2034-02-04', $cnh->dataValidade);
    }

    public function testPdfEscaneadoCaiNoOcr(): void
    {
        $this->exigirOcr();
        if (!Processo::existe('pdftoppm') || !\extension_loaded('gd')) {
            self::markTestSkipped('pdftoppm ou GD indisponível.');
        }
        // PDF contendo apenas uma imagem (sem camada de texto).
        $png = $this->temporario('png');
        if (!GeradorCnhFicticia::imagem((string) file_get_contents(__DIR__ . '/../fixtures/cnh_2017_pdftotext.txt'), $png)) {
            self::markTestSkipped('Fonte indisponível.');
        }
        $pdf = $this->temporario('pdf');
        self::pdfComImagem($png, $pdf);

        $cnh = (new LeitorCnh())->ler($pdf);

        self::assertSame('ocr', $cnh->origem);
        self::assertSame('529.982.247-25', $cnh->cpf);
        self::assertSame('01234567807', $cnh->numeroRegistro);
    }

    /**
     * Como a CNH-e oficial: a camada de texto do PDF só tem o cabeçalho e o
     * aviso do Serpro; a CNH em si é imagem embutida.
     */
    public function testCnhDigitalComTextoSoNoCabecalho(): void
    {
        $this->exigirOcr();
        if (!\extension_loaded('gd')) {
            self::markTestSkipped('GD indisponível.');
        }
        $png = $this->temporario('png');
        if (!GeradorCnhFicticia::imagem((string) file_get_contents(__DIR__ . '/../fixtures/cnh_2022_pdftotext.txt'), $png)) {
            self::markTestSkipped('Fonte indisponível.');
        }
        $pdf = $this->temporario('pdf');
        self::pdfComImagem($png, $pdf, [
            'REPUBLICA FEDERATIVA DO BRASIL - SECRETARIA NACIONAL DE TRANSITO - SENATRAN',
            'Documento assinado com certificado digital em conformidade com a Medida Provisoria',
            'Sua validade podera ser confirmada por meio do programa Assinador Serpro.',
        ]);

        $cnh = (new LeitorCnh())->ler($pdf);

        self::assertSame('ocr', $cnh->origem);
        self::assertSame('ANA BEATRIZ SOUZA LIMA', $cnh->nome);
        self::assertSame('111.444.777-35', $cnh->cpf);
        self::assertSame('98765432109', $cnh->numeroRegistro);
        self::assertSame('FERNANDA SOUZA LIMA', $cnh->nomeMae);
    }

    public function testRejeitaFormatoNaoSuportado(): void
    {
        $txt = $this->temporario('txt');
        file_put_contents($txt, 'apenas texto');

        $this->expectException(ArquivoInvalidoException::class);
        (new LeitorCnh())->ler($txt);
    }

    public function testRejeitaArquivoGrande(): void
    {
        $arquivo = $this->temporario('pdf');
        file_put_contents($arquivo, '%PDF-1.4' . str_repeat('x', 2048));

        $this->expectException(ArquivoInvalidoException::class);
        (new LeitorCnh(tamanhoMaximoBytes: 1024))->ler($arquivo);
    }

    private function exigirOcr(): void
    {
        if (!(new TesseractOcr())->disponivel()) {
            self::markTestSkipped('tesseract não instalado.');
        }
    }

    private function temporario(string $extensao): string
    {
        return $this->temporarios[] = ArquivoTemporario::criar($extensao);
    }

    /**
     * Monta um PDF de uma página com a imagem JPEG embutida (simula um scan).
     */
    /**
     * @param list<string> $linhasDeTexto texto opcional (camada de texto) no topo da página
     */
    private static function pdfComImagem(string $png, string $destino, array $linhasDeTexto = []): void
    {
        $img = imagecreatefrompng($png);
        ob_start();
        imagejpeg($img, null, 90);
        $jpeg = (string) ob_get_clean();
        $l = imagesx($img);
        $a = imagesy($img);
        $alturaTexto = \count($linhasDeTexto) * 20;
        $conteudo = "q {$l} 0 0 {$a} 0 0 cm /Im1 Do Q\n";
        if ($linhasDeTexto !== []) {
            $conteudo .= "BT /F1 12 Tf\n";
            foreach ($linhasDeTexto as $i => $linha) {
                $y = $a + $alturaTexto - 16 - $i * 20;
                $conteudo .= "1 0 0 1 20 {$y} Tm (" . str_replace(['(', ')'], ['\\(', '\\)'], $linha) . ") Tj\n";
            }
            $conteudo .= "ET\n";
        }
        $a2 = $a + $alturaTexto;

        $objetos = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$l} {$a2}] /Contents 4 0 R /Resources << /XObject << /Im1 5 0 R >> /Font << /F1 6 0 R >> >> >>",
            '<< /Length ' . \strlen($conteudo) . " >>\nstream\n{$conteudo}endstream",
            "<< /Type /XObject /Subtype /Image /Width {$l} /Height {$a} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . \strlen($jpeg) . " >>\nstream\n{$jpeg}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objetos as $i => $obj) {
            $offsets[] = \strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n{$obj}\nendobj\n";
        }
        $xref = \strlen($pdf);
        $pdf .= "xref\n0 " . (\count($objetos) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }
        $pdf .= 'trailer << /Size ' . (\count($objetos) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
        file_put_contents($destino, $pdf);
    }
}
