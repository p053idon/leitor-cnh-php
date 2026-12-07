<?php

declare(strict_types=1);

namespace LeitorCnh\Support;

/**
 * Utilidades de normalização de texto.
 */
final class Texto
{
    /**
     * Converte o texto para ASCII maiúsculo sem acentos, mantendo exatamente um
     * caractere de saída para cada caractere de entrada. Isso preserva o
     * alinhamento das colunas gerado pelo "pdftotext -layout" e pelo Tesseract.
     */
    public static function normalizar(string $texto): string
    {
        $texto = str_replace(["\r\n", "\r", "\t", "\f"], ["\n", "\n", '    ', "\n"], $texto);
        $texto = strtr($texto, ['º' => 'O', 'ª' => 'A', '°' => 'O', '“' => '"', '”' => '"', '‘' => "'", '’' => "'", '–' => '-', '—' => '-']);

        $saida = '';
        foreach (preg_split('//u', $texto, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $caractere) {
            if (\strlen($caractere) === 1) {
                $saida .= $caractere;
                continue;
            }
            $saida .= self::semAcento($caractere);
        }

        return strtoupper($saida);
    }

    private static function semAcento(string $caractere): string
    {
        if (class_exists(\Normalizer::class)) {
            $decomposto = \Normalizer::normalize($caractere, \Normalizer::FORM_D);
            if (\is_string($decomposto)) {
                $base = preg_replace('/\p{Mn}+/u', '', $decomposto) ?? '';
                if (\strlen($base) === 1 && \ord($base) < 128) {
                    return $base;
                }
            }
        }

        $mapa = [
            'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'Ó' => 'O', 'Ò' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'Ç' => 'C', 'ç' => 'c', 'Ñ' => 'N', 'ñ' => 'n',
        ];

        return $mapa[$caractere] ?? ' ';
    }

    /**
     * Remove espaços repetidos e pontuação solta nas pontas.
     */
    public static function limpar(?string $valor): string
    {
        if ($valor === null) {
            return '';
        }
        $valor = preg_replace('/\s+/', ' ', $valor) ?? $valor;

        return trim($valor, " \t\n:;,.-|_/\\");
    }

    /**
     * Mantém apenas dígitos.
     */
    public static function digitos(string $valor): string
    {
        return preg_replace('/\D+/', '', $valor) ?? '';
    }
}
