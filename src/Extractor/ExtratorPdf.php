<?php

declare(strict_types=1);

namespace LeitorCnh\Extractor;

use LeitorCnh\Exception\ExtracaoException;
use LeitorCnh\Support\ArquivoTemporario;
use LeitorCnh\Support\Processo;

/**
 * Extrai o texto nativo de um PDF (ex.: CNH Digital exportada da Carteira
 * Digital de Trânsito) com o "pdftotext -layout" do Poppler, que mantém as
 * colunas. Se o PDF for só imagem (escaneado), converte as páginas em PNG
 * para o OCR.
 *
 * Instalação (Debian/Ubuntu): apt-get install poppler-utils
 */
final class ExtratorPdf
{
    public function __construct(
        private readonly string $pdftotext = 'pdftotext',
        private readonly string $pdftoppm = 'pdftoppm',
        private readonly string $pdfimages = 'pdfimages',
        private readonly int $dpi = 300,
    ) {
    }

    public function texto(string $caminhoPdf): string
    {
        if (Processo::existe($this->pdftotext)) {
            return Processo::executar([$this->pdftotext, '-layout', '-enc', 'UTF-8', $caminhoPdf, '-']);
        }

        // Alternativa em PHP puro, se instalada (composer require smalot/pdfparser).
        if (class_exists(\Smalot\PdfParser\Parser::class)) {
            return (new \Smalot\PdfParser\Parser())->parseFile($caminhoPdf)->getText();
        }

        throw new ExtracaoException('pdftotext não encontrado. Instale com: apt-get install poppler-utils');
    }

    /**
     * Extrai as imagens embutidas no PDF (com "pdfimages"), na resolução
     * original. A CNH-e oficial é um PDF cujo texto só tem o cabeçalho: a
     * frente, o verso e a legenda/MRZ são imagens. Ler essas imagens direto é
     * mais preciso do que fazer OCR da página inteira renderizada.
     *
     * Imagens pequenas (brasão, foto 3x4, QR-code) são ignoradas.
     *
     * @return array{pasta: string, imagens: list<string>} remova a pasta ao terminar
     */
    public function imagensEmbutidas(string $caminhoPdf, int $larguraMinima = 500, int $maxPaginas = 4): array
    {
        $pasta = ArquivoTemporario::criarPasta();
        if (!Processo::existe($this->pdfimages)) {
            return ['pasta' => $pasta, 'imagens' => []];
        }

        try {
            Processo::executar([$this->pdfimages, '-png', '-l', (string) $maxPaginas, $caminhoPdf, $pasta . DIRECTORY_SEPARATOR . 'img'], 120);
        } catch (ExtracaoException) {
            return ['pasta' => $pasta, 'imagens' => []];
        }

        $imagens = [];
        foreach (glob($pasta . DIRECTORY_SEPARATOR . 'img-*.png') ?: [] as $imagem) {
            $tamanho = @getimagesize($imagem);
            if ($tamanho !== false && $tamanho[0] >= $larguraMinima && $tamanho[1] >= $larguraMinima / 3) {
                $imagens[] = $imagem;
            }
        }
        sort($imagens);

        return ['pasta' => $pasta, 'imagens' => $imagens];
    }

    /**
     * Converte as páginas do PDF em imagens PNG.
     *
     * @return array{pasta: string, imagens: list<string>} remova a pasta ao terminar
     */
    public function paginasComoImagens(string $caminhoPdf, int $maxPaginas = 4): array
    {
        if (!Processo::existe($this->pdftoppm)) {
            throw new ExtracaoException('O PDF não tem texto e o pdftoppm (poppler-utils) não está instalado para convertê-lo em imagem.');
        }

        $pasta = ArquivoTemporario::criarPasta();
        Processo::executar([
            $this->pdftoppm,
            '-r', (string) $this->dpi,
            '-png',
            '-l', (string) $maxPaginas,
            $caminhoPdf,
            $pasta . DIRECTORY_SEPARATOR . 'pagina',
        ], 120);

        $imagens = glob($pasta . DIRECTORY_SEPARATOR . 'pagina*.png') ?: [];
        sort($imagens);

        return ['pasta' => $pasta, 'imagens' => $imagens];
    }
}
