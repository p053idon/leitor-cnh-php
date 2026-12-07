<?php

declare(strict_types=1);

namespace LeitorCnh\Validator;

final class Uf
{
    public const SIGLAS = [
        'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA',
        'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
    ];

    public static function valida(string $uf): bool
    {
        return \in_array(strtoupper(trim($uf)), self::SIGLAS, true);
    }

    public static function regex(): string
    {
        return '(?:' . implode('|', self::SIGLAS) . ')';
    }
}
