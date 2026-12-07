<?php

declare(strict_types=1);

namespace LeitorCnh\Tests\Unit;

use LeitorCnh\CnhData;
use PHPUnit\Framework\TestCase;

final class CnhDataTest extends TestCase
{
    public function testVotacaoEntreLeituras(): void
    {
        $a = new CnhData();
        $a->nome = 'JOAO DA SILVA';
        $a->categoria = 'A';          // ruído em uma leitura só
        $a->rgNumero = '1234567';
        $a->rgOrgaoEmissor = 'SSP';
        $a->rgUf = 'SP';

        $b = new CnhData();
        $b->nome = 'JOAO DA SILVA';
        $b->categoria = 'AB';
        $b->dataEmissao = '2024-01-10'; // só esta leitura achou

        $c = new CnhData();
        $c->categoria = 'AB';
        $c->rgNumero = '9999999';      // RG incompleto não se mistura com o completo
        $c->rgUf = null;

        $resultado = CnhData::votar([$a, $b, $c]);

        self::assertSame('JOAO DA SILVA', $resultado->nome);
        self::assertSame('AB', $resultado->categoria);
        self::assertSame('2024-01-10', $resultado->dataEmissao);
        // Empate 1x1: vale a primeira leitura (a de maior pontuação), com o grupo inteiro.
        self::assertSame(['1234567', 'SSP', 'SP'], [$resultado->rgNumero, $resultado->rgOrgaoEmissor, $resultado->rgUf]);
    }
}
