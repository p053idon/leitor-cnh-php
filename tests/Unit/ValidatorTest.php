<?php

declare(strict_types=1);

namespace LeitorCnh\Tests\Unit;

use LeitorCnh\Validator\Cpf;
use LeitorCnh\Validator\RegistroCnh;
use LeitorCnh\Validator\Uf;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    public function testCpf(): void
    {
        self::assertTrue(Cpf::valido('529.982.247-25'));
        self::assertTrue(Cpf::valido('11144477735'));
        self::assertFalse(Cpf::valido('529.982.247-26'));
        self::assertFalse(Cpf::valido('111.111.111-11'));
        self::assertFalse(Cpf::valido('123'));
        self::assertSame('529.982.247-25', Cpf::formatar('52998224725'));
    }

    public function testRegistroCnh(): void
    {
        self::assertTrue(RegistroCnh::valido('01234567807'));
        self::assertTrue(RegistroCnh::valido('98765432109'));
        self::assertFalse(RegistroCnh::valido('01234567808'));
        self::assertFalse(RegistroCnh::valido('00000000000'));
        self::assertFalse(RegistroCnh::valido('1234'));
    }

    public function testUf(): void
    {
        self::assertTrue(Uf::valida('sp'));
        self::assertFalse(Uf::valida('XX'));
    }
}
