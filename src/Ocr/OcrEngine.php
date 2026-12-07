<?php

declare(strict_types=1);

namespace LeitorCnh\Ocr;

/**
 * Motor de OCR: recebe o caminho de uma imagem e devolve o texto reconhecido.
 */
interface OcrEngine
{
    /**
     * @return list<string> uma ou mais leituras do mesmo arquivo (ex.: com
     *                      configurações diferentes); o leitor escolhe a melhor
     */
    public function reconhecer(string $caminhoImagem): array;
}
