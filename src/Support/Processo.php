<?php

declare(strict_types=1);

namespace LeitorCnh\Support;

use LeitorCnh\Exception\ExtracaoException;

/**
 * Executa programas externos (pdftotext, pdftoppm, tesseract) sem passar pelo
 * shell: os argumentos vão como array para o proc_open, o que elimina o risco
 * de injeção de comandos via nome de arquivo.
 */
final class Processo
{
    /**
     * @param list<string> $comando
     * @return string saída padrão (stdout)
     */
    public static function executar(array $comando, int $timeoutSegundos = 60): string
    {
        $descritores = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $processo = @proc_open($comando, $descritores, $pipes);
        if (!\is_resource($processo)) {
            throw new ExtracaoException(sprintf('Não foi possível executar "%s".', $comando[0]));
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $inicio = microtime(true);

        while (true) {
            $leitura = [$pipes[1], $pipes[2]];
            $escrita = null;
            $excecao = null;
            if (@stream_select($leitura, $escrita, $excecao, 0, 200000) === false) {
                break;
            }
            foreach ($leitura as $pipe) {
                $trecho = fread($pipe, 65536);
                if ($trecho === false) {
                    continue;
                }
                if ($pipe === $pipes[1]) {
                    $stdout .= $trecho;
                } else {
                    $stderr .= $trecho;
                }
            }

            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }

            if ((microtime(true) - $inicio) > $timeoutSegundos) {
                proc_terminate($processo, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($processo);
                throw new ExtracaoException(sprintf('Tempo esgotado executando "%s".', $comando[0]));
            }
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $codigo = proc_close($processo);

        if ($codigo !== 0) {
            throw new ExtracaoException(sprintf(
                '"%s" terminou com código %d: %s',
                $comando[0],
                $codigo,
                trim($stderr)
            ));
        }

        return $stdout;
    }

    /**
     * Informa se um executável está disponível no PATH (ou no caminho absoluto dado).
     */
    public static function existe(string $executavel): bool
    {
        if (str_contains($executavel, DIRECTORY_SEPARATOR)) {
            return is_file($executavel) && is_executable($executavel);
        }

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $caminho = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $executavel;
            if (is_file($caminho) && is_executable($caminho)) {
                return true;
            }
        }

        return false;
    }
}
