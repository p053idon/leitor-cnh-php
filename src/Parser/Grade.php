<?php

declare(strict_types=1);

namespace LeitorCnh\Parser;

/**
 * Representa o texto da CNH como uma grade de linhas e colunas.
 *
 * O "pdftotext -layout" e o Tesseract (com preserve_interword_spaces) mantêm o
 * alinhamento horizontal do documento. Na CNH cada rótulo (NOME, CPF,
 * VALIDADE...) fica acima do seu valor, na mesma coluna. A grade localiza os
 * rótulos e devolve o texto que está logo abaixo (ou ao lado) de cada um.
 */
final class Grade
{
    /** Tolerância, em caracteres, para valores um pouco deslocados à esquerda do rótulo. */
    private const TOLERANCIA = 4;

    /** @var list<string> */
    private array $linhas;

    /** @var list<list<array{campo: string, inicio: int, fim: int}>> rótulos encontrados em cada linha */
    private array $rotulos = [];

    /**
     * @param array<string, string> $padroes campo => regex (sem delimitadores), em ordem de prioridade
     */
    public function __construct(string $textoNormalizado, array $padroes)
    {
        $this->linhas = array_map('rtrim', explode("\n", $textoNormalizado));

        foreach ($this->linhas as $linha) {
            $encontrados = [];
            foreach ($padroes as $campo => $regex) {
                // O modelo 2022 numera os rótulos ("4a DATA EMISSÃO", "5 Nº REGISTRO"):
                // o número faz parte do rótulo para alinhar a coluna corretamente.
                $regex = '(?:(?<![\w\/.\-])\d{1,2}[A-D]?\s{1,2})?(?:' . $regex . ')';
                if (!preg_match_all('/' . $regex . '/', $linha, $m, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                foreach ($m[0] as [$texto, $inicio]) {
                    $fim = $inicio + \strlen($texto);
                    foreach ($encontrados as $outro) {
                        if ($inicio < $outro['fim'] && $fim > $outro['inicio']) {
                            continue 2; // sobreposto a um rótulo de maior prioridade
                        }
                    }
                    $encontrados[] = ['campo' => $campo, 'inicio' => $inicio, 'fim' => $fim];
                }
            }
            usort($encontrados, static fn (array $a, array $b): int => $a['inicio'] <=> $b['inicio']);
            $this->rotulos[] = $encontrados;
        }
    }

    /**
     * @return list<string>
     */
    public function linhas(): array
    {
        return $this->linhas;
    }

    public function possuiRotulo(string $campo): bool
    {
        foreach ($this->rotulos as $daLinha) {
            foreach ($daLinha as $r) {
                if ($r['campo'] === $campo) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Procura os valores de um campo.
     *
     * @return list<array{mesmaLinha: string, abaixo: list<string>, linha: int}>
     *         uma entrada por ocorrência do rótulo no texto
     */
    public function valores(string $campo, int $maxLinhas = 1, int $alcance = 4): array
    {
        $resultado = [];

        foreach ($this->rotulos as $i => $daLinha) {
            foreach ($daLinha as $k => $rotulo) {
                if ($rotulo['campo'] !== $campo) {
                    continue;
                }

                $proximo = $daLinha[$k + 1]['inicio'] ?? PHP_INT_MAX;
                $mesmaLinha = substr($this->linhas[$i], $rotulo['fim'], $proximo === PHP_INT_MAX ? null : $proximo - $rotulo['fim']);

                // Ao lado do rótulo só vale o que vem logo depois dele; o que está
                // além de um espaço grande é de outra coluna (ou ruído).
                $mesmaLinha = preg_match('/^\s{0,3}[:\-]?\s{0,3}(\S.*?)(?:\s{4,}|$)/', (string) $mesmaLinha, $m) ? $m[1] : '';

                $resultado[] = [
                    'mesmaLinha' => self::limparTrecho($mesmaLinha),
                    'abaixo' => $this->valoresAbaixo($i, $k, $maxLinhas, $alcance),
                    'linha' => $i,
                ];
            }
        }

        return $resultado;
    }

    /**
     * Linhas inteiras (sem rótulos) logo abaixo da primeira ocorrência de um
     * rótulo que está sozinho na linha. Usado quando o texto não preserva as
     * colunas (OCR em nuvem, por exemplo).
     *
     * @return list<string>
     */
    public function linhasSeguintes(string $campo, int $quantidade): array
    {
        foreach ($this->rotulos as $i => $daLinha) {
            foreach ($daLinha as $rotulo) {
                if ($rotulo['campo'] !== $campo) {
                    continue;
                }
                $outros = array_filter($daLinha, static fn (array $r): bool => $r['campo'][0] !== '_' && $r !== $rotulo);
                if ($outros !== []) {
                    return []; // a linha seguinte pode ser de outro rótulo
                }
                $saida = [];
                for ($j = $i + 1; $j < \count($this->linhas) && \count($saida) < $quantidade; $j++) {
                    if ($this->rotulos[$j] !== []) {
                        break;
                    }
                    $texto = self::limparTrecho($this->linhas[$j]);
                    if ($texto !== '') {
                        $saida[] = $texto;
                    }
                }

                return $saida;
            }
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function valoresAbaixo(int $i, int $k, int $maxLinhas, int $alcance): array
    {
        $rotulosDaLinha = $this->rotulos[$i];
        $inicio = $rotulosDaLinha[$k]['inicio'];
        $fimRegiao = $rotulosDaLinha[$k + 1]['inicio'] ?? PHP_INT_MAX;

        $valores = [];
        $linhasVistas = 0;

        for ($j = $i + 1; $j < \count($this->linhas); $j++) {
            $linha = $this->linhas[$j];
            if (trim($linha) === '') {
                continue;
            }
            if (++$linhasVistas > $alcance) {
                break;
            }

            // Um novo rótulo na mesma coluna encerra o campo atual.
            foreach ($this->rotulos[$j] as $r) {
                if ($r['inicio'] < $fimRegiao && $r['fim'] > $inicio - self::TOLERANCIA) {
                    break 2;
                }
            }

            // Apaga os rótulos de outras colunas presentes nesta linha.
            foreach ($this->rotulos[$j] as $r) {
                $linha = substr_replace($linha, str_repeat(' ', $r['fim'] - $r['inicio']), $r['inicio'], $r['fim'] - $r['inicio']);
            }

            $pedacos = [];
            // Números soltos ("4c", "9", "12") são numeração de rótulos, não valores.
            $celulas = array_values(array_filter(
                self::celulas($linha),
                static fn (array $c): bool => preg_match('/^\d{1,2}[A-D]?$/', $c[0]) !== 1
            ));
            if (\count($celulas) === 1 && \count($rotulosDaLinha) > 1
                && $this->quantasColunas($rotulosDaLinha, $celulas[0][1], $celulas[0][2]) > 1) {
                // Texto sem alinhamento (OCR com espaço simples): uma única célula
                // cobre várias colunas. Se o número de partes bate com o número de
                // rótulos, distribui pela ordem; senão não arrisca.
                $partes = self::partes($celulas[0][0]);
                if (\count($partes) === \count($rotulosDaLinha)) {
                    $pedacos[] = $partes[$k];
                }
            } elseif (\count($rotulosDaLinha) > 1 && \count($celulas) === \count($rotulosDaLinha)) {
                // Um valor por rótulo: a ordem resolve, mesmo que o OCR tenha
                // deslocado as colunas.
                $pedacos[] = $celulas[$k][0];
            } else {
                foreach ($celulas as [$texto, $cIni, $cFim]) {
                    if ($this->colunaDaCelula($rotulosDaLinha, $cIni, $cFim) === $k) {
                        $pedacos[] = $texto;
                    }
                }
            }

            $valor = self::limparTrecho(implode(' ', $pedacos));
            if ($valor !== '') {
                $valores[] = $valor;
                if (\count($valores) >= $maxLinhas) {
                    break;
                }
            }
        }

        return $valores;
    }

    /**
     * Decide a qual rótulo (coluna) uma célula de texto pertence: aquele cuja
     * região horizontal tem maior sobreposição com a célula.
     *
     * @param list<array{campo: string, inicio: int, fim: int}> $rotulos
     */
    private function colunaDaCelula(array $rotulos, int $cIni, int $cFim): ?int
    {
        $melhor = null;
        $melhorSobreposicao = 0;

        foreach ($rotulos as $k => $r) {
            $rIni = $r['inicio'] - ($k === 0 ? self::TOLERANCIA : 0);
            $rFim = $rotulos[$k + 1]['inicio'] ?? PHP_INT_MAX;
            $sobreposicao = min($cFim, $rFim) - max($cIni, $rIni);
            if ($sobreposicao > $melhorSobreposicao) {
                $melhorSobreposicao = $sobreposicao;
                $melhor = $k;
            }
        }

        return $melhor;
    }

    /**
     * @param list<array{campo: string, inicio: int, fim: int}> $rotulos
     */
    private function quantasColunas(array $rotulos, int $cIni, int $cFim): int
    {
        $total = 0;
        foreach ($rotulos as $k => $r) {
            $rFim = $rotulos[$k + 1]['inicio'] ?? PHP_INT_MAX;
            if (min($cFim, $rFim) - max($cIni, $r['inicio']) > 0) {
                $total++;
            }
        }

        return $total;
    }

    /**
     * Separa uma linha sem alinhamento em partes: cada número/data/documento é
     * uma parte; palavras seguidas formam uma parte só ("RIO DE JANEIRO, RJ").
     *
     * @return list<string>
     */
    private static function partes(string $texto): array
    {
        $partes = [];
        $palavras = [];
        foreach (preg_split('/\s+/', trim($texto), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (preg_match_all('/\d/', $token) >= 2) {
                if ($palavras !== []) {
                    $partes[] = implode(' ', $palavras);
                    $palavras = [];
                }
                $partes[] = $token;
            } else {
                $palavras[] = $token;
            }
        }
        if ($palavras !== []) {
            $partes[] = implode(' ', $palavras);
        }

        return $partes;
    }

    /**
     * Divide a linha em células separadas por 2 ou mais espaços.
     *
     * @return list<array{0: string, 1: int, 2: int}> [texto, início, fim]
     */
    private static function celulas(string $linha): array
    {
        $celulas = [];
        if (preg_match_all('/\S+(?: \S+)*/', $linha, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$texto, $inicio]) {
                $celulas[] = [$texto, $inicio, $inicio + \strlen($texto)];
            }
        }

        return $celulas;
    }

    private static function limparTrecho(string $texto): string
    {
        $texto = preg_replace('/\s+/', ' ', $texto) ?? $texto;

        return trim($texto, " :;|_");
    }
}
