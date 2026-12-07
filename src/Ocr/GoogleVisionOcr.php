<?php

declare(strict_types=1);

namespace LeitorCnh\Ocr;

use LeitorCnh\Exception\ExtracaoException;

/**
 * OCR em nuvem com o Google Cloud Vision (DOCUMENT_TEXT_DETECTION).
 * Bem mais preciso que o Tesseract para fotos tiradas com celular.
 *
 * Requer uma chave de API com a Cloud Vision API habilitada.
 * Atenção: a imagem da CNH (dado pessoal) é enviada ao Google — avalie a LGPD.
 */
final class GoogleVisionOcr implements OcrEngine
{
    private const URL = 'https://vision.googleapis.com/v1/images:annotate';

    public function __construct(
        private readonly string $apiKey,
        private readonly int $timeoutSegundos = 30,
    ) {
    }

    public function reconhecer(string $caminhoImagem): array
    {
        if (!\function_exists('curl_init')) {
            throw new ExtracaoException('A extensão cURL do PHP é necessária para o Google Vision.');
        }

        $conteudo = file_get_contents($caminhoImagem);
        if ($conteudo === false) {
            throw new ExtracaoException('Não foi possível ler a imagem.');
        }

        $corpo = json_encode([
            'requests' => [[
                'image' => ['content' => base64_encode($conteudo)],
                'features' => [['type' => 'DOCUMENT_TEXT_DETECTION']],
                'imageContext' => ['languageHints' => ['pt']],
            ]],
        ], JSON_THROW_ON_ERROR);

        $ch = curl_init(self::URL . '?key=' . rawurlencode($this->apiKey));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $corpo,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSegundos,
        ]);
        $resposta = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $erro = curl_error($ch);
        curl_close($ch);

        if ($resposta === false || $status !== 200) {
            throw new ExtracaoException(sprintf('Falha no Google Vision (HTTP %d): %s', $status, $erro !== '' ? $erro : (string) $resposta));
        }

        $json = json_decode((string) $resposta, true);
        $texto = $json['responses'][0]['fullTextAnnotation']['text'] ?? null;
        if (isset($json['responses'][0]['error']['message'])) {
            throw new ExtracaoException('Google Vision: ' . $json['responses'][0]['error']['message']);
        }

        return \is_string($texto) && $texto !== '' ? [$texto] : [];
    }
}
