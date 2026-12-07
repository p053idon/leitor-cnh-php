<?php

declare(strict_types=1);

namespace LeitorCnh\Validator;

use LeitorCnh\Support\Texto;

final class Cpf
{
    public static function valido(string $cpf): bool
    {
        $cpf = Texto::digitos($cpf);
        if (\strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        for ($t = 9; $t < 11; $t++) {
            $soma = 0;
            for ($i = 0; $i < $t; $i++) {
                $soma += (int) $cpf[$i] * (($t + 1) - $i);
            }
            $dv = ((10 * $soma) % 11) % 10;
            if ((int) $cpf[$t] !== $dv) {
                return false;
            }
        }

        return true;
    }

    public static function formatar(string $cpf): string
    {
        $d = Texto::digitos($cpf);
        if (\strlen($d) !== 11) {
            return $cpf;
        }

        return sprintf('%s.%s.%s-%s', substr($d, 0, 3), substr($d, 3, 3), substr($d, 6, 3), substr($d, 9, 2));
    }
}
