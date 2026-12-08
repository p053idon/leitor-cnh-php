<?php

declare(strict_types=1);

namespace LeitorCnh\Tests\Unit;

use LeitorCnh\LeitorCnh;
use LeitorCnh\Ocr\GoogleVisionOcr;
use LeitorCnh\Ocr\TesseractOcr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfiguracaoTest extends TestCase
{
    public function testSemVariaveisUsaTesseract(): void
    {
        self::assertInstanceOf(TesseractOcr::class, LeitorCnh::criarPadrao([])->motorOcr());
    }

    /**
     * @return iterable<array{string, class-string}>
     */
    public static function valores(): iterable
    {
        yield ['true', GoogleVisionOcr::class];
        yield ['TRUE', GoogleVisionOcr::class];
        yield ['1', GoogleVisionOcr::class];
        yield ['false', TesseractOcr::class];
        yield ['0', TesseractOcr::class];
        yield ['', TesseractOcr::class];
    }

    #[DataProvider('valores')]
    public function testGoogleVisionActive(string $valor, string $classe): void
    {
        $leitor = LeitorCnh::criarPadrao(['GOOGLE_VISION_ACTIVE' => $valor, 'GOOGLE_VISION_API_KEY' => 'chave-teste']);

        self::assertInstanceOf($classe, $leitor->motorOcr());
    }

    public function testAceitaNomeEmMinusculas(): void
    {
        $leitor = LeitorCnh::criarPadrao(['google_vision_active' => 'true', 'GOOGLE_VISION_API_KEY' => 'chave-teste']);

        self::assertInstanceOf(GoogleVisionOcr::class, $leitor->motorOcr());
    }

    public function testAtivoSemChaveFalha(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('GOOGLE_VISION_API_KEY');
        LeitorCnh::criarPadrao(['GOOGLE_VISION_ACTIVE' => 'true']);
    }

    public function testValorInvalidoFalha(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LeitorCnh::criarPadrao(['GOOGLE_VISION_ACTIVE' => 'talvez']);
    }

    public function testDesativadoIgnoraChave(): void
    {
        $leitor = LeitorCnh::criarPadrao(['GOOGLE_VISION_ACTIVE' => 'false', 'GOOGLE_VISION_API_KEY' => 'chave-teste']);

        self::assertInstanceOf(TesseractOcr::class, $leitor->motorOcr());
    }
}
