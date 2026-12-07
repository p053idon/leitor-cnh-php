<?php

declare(strict_types=1);

namespace LeitorCnh\Ocr;

use LeitorCnh\Exception\ExtracaoException;
use LeitorCnh\Support\Processo;

/**
 * OCR local com o Tesseract (gratuito, roda no próprio servidor).
 *
 * Instalação (Debian/Ubuntu): apt-get install tesseract-ocr tesseract-ocr-por
 */
final class TesseractOcr implements OcrEngine
{
    /**
     * @param list<int> $modosSegmentacao modos --psm testados (6 = bloco único,
     *                                    4 = colunas, 11 = texto esparso)
     */
    public function __construct(
        private readonly string $binario = 'tesseract',
        private readonly string $idioma = 'por',
        private readonly array $modosSegmentacao = [6, 4, 11],
        private readonly int $timeoutSegundos = 60,
    ) {
    }

    public function disponivel(): bool
    {
        return Processo::existe($this->binario);
    }

    public function reconhecer(string $caminhoImagem): array
    {
        if (!$this->disponivel()) {
            throw new ExtracaoException('Tesseract não encontrado. Instale com: apt-get install tesseract-ocr tesseract-ocr-por');
        }

        $leituras = [];
        $ultimoErro = null;
        foreach ($this->modosSegmentacao as $psm) {
            try {
                $leituras[] = Processo::executar([
                    $this->binario,
                    $caminhoImagem,
                    'stdout',
                    '-l', $this->idioma,
                    '--psm', (string) $psm,
                    '-c', 'preserve_interword_spaces=1',
                ], $this->timeoutSegundos);
            } catch (ExtracaoException $e) {
                $ultimoErro = $e;
            }
        }

        if ($leituras === [] && $ultimoErro !== null) {
            throw $ultimoErro;
        }

        return $leituras;
    }
}
