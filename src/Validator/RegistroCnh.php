<?php

declare(strict_types=1);

namespace LeitorCnh\Validator;

use LeitorCnh\Support\Texto;

/**
 * Valida o número de registro da CNH (11 dígitos, 2 dígitos verificadores).
 */
final class RegistroCnh
{
    public static function valido(string $registro): bool
    {
        $r = Texto::digitos($registro);
        if (\strlen($r) !== 11 || preg_match('/^(\d)\1{10}$/', $r)) {
            return false;
        }

        $soma = 0;
        for ($i = 0, $peso = 9; $i < 9; $i++, $peso--) {
            $soma += (int) $r[$i] * $peso;
        }
        $dv1 = $soma % 11;
        $desconto = 0;
        if ($dv1 >= 10) {
            $dv1 = 0;
            $desconto = 2;
        }

        $soma = 0;
        for ($i = 0, $peso = 1; $i < 9; $i++, $peso++) {
            $soma += (int) $r[$i] * $peso;
        }
        $resto = $soma % 11;
        $dv2 = $resto >= 10 ? 0 : $resto - $desconto;
        if ($dv2 < 0) {
            $dv2 += 11;
        }
        if ($dv2 >= 10) {
            $dv2 = 0;
        }

        return $r[9] === (string) $dv1 && $r[10] === (string) $dv2;
    }
}
