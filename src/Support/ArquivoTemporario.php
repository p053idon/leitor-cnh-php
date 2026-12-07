<?php

declare(strict_types=1);

namespace LeitorCnh\Support;

/**
 * Cria arquivos e pastas temporários e garante a remoção ao final.
 */
final class ArquivoTemporario
{
    public static function criar(string $extensao = ''): string
    {
        $base = tempnam(sys_get_temp_dir(), 'cnh_');
        if ($base === false) {
            throw new \RuntimeException('Não foi possível criar arquivo temporário.');
        }
        if ($extensao === '') {
            return $base;
        }
        $caminho = $base . '.' . ltrim($extensao, '.');
        rename($base, $caminho);

        return $caminho;
    }

    public static function criarPasta(): string
    {
        $pasta = self::criar();
        unlink($pasta);
        mkdir($pasta, 0700);

        return $pasta;
    }

    public static function remover(string $caminho): void
    {
        if (is_dir($caminho)) {
            foreach (scandir($caminho) ?: [] as $item) {
                if ($item !== '.' && $item !== '..') {
                    self::remover($caminho . DIRECTORY_SEPARATOR . $item);
                }
            }
            @rmdir($caminho);

            return;
        }
        if (is_file($caminho)) {
            @unlink($caminho);
        }
    }
}
