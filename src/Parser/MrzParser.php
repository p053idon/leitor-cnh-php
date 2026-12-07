<?php

declare(strict_types=1);

namespace LeitorCnh\Parser;

/**
 * Lê a zona de leitura mecânica (MRZ, padrão ICAO TD1 com 3 linhas de 30
 * caracteres) presente no verso da CNH modelo 2022.
 *
 * Linha 2: AAMMDD nascimento + DV + sexo + AAMMDD validade + DV + nacionalidade
 * Linha 3: PRENOME<<DEMAIS<NOMES (na CNH, na ordem normal do nome)
 */
final class MrzParser
{
    /**
     * @return array{nome?: string, dataNascimento?: string, dataValidade?: string, sexo?: string, nacionalidade?: string}
     */
    public function parse(string $textoNormalizado): array
    {
        $linhas = [];
        foreach (explode("\n", $textoNormalizado) as $linha) {
            $compacta = str_replace([' ', '«', '‹'], ['', '<', '<'], trim($linha));
            if (\strlen($compacta) >= 25 && \strlen($compacta) <= 34 && preg_match('/^[A-Z0-9<]+$/', $compacta) && str_contains($compacta, '<')) {
                $linhas[] = $compacta;
            }
        }

        $dados = [];
        foreach ($linhas as $idx => $linha) {
            $digitos = self::corrigirDigitos(substr($linha, 0, 15));
            if (!preg_match('/^(\d{6})\d([MF<X])(\d{6})\d/', $digitos, $m)) {
                continue;
            }

            $nascimento = self::data($m[1], true);
            $validade = self::data($m[3], false);
            if ($nascimento !== null) {
                $dados['dataNascimento'] = $nascimento;
            }
            if ($validade !== null) {
                $dados['dataValidade'] = $validade;
            }
            if ($m[2] === 'M' || $m[2] === 'F') {
                $dados['sexo'] = $m[2];
            }
            $nacionalidade = substr($linha, 15, 3);
            if (preg_match('/^[A-Z]{3}$/', $nacionalidade)) {
                $dados['nacionalidade'] = $nacionalidade;
            }

            $linhaNome = $linhas[$idx + 1] ?? null;
            if ($linhaNome !== null && preg_match('/^([A-Z<]+?)<<([A-Z<]+)$/', rtrim($linhaNome, '<'), $n)) {
                // Na CNH a MRZ traz o nome na ordem normal: "DIEGO<<BERNARDO<COSTA"
                // (prenome << demais nomes), ao contrário do passaporte.
                $nome = trim(preg_replace('/\s+/', ' ', str_replace('<', ' ', $n[1] . ' ' . $n[2])) ?? '');
                if ($nome !== '') {
                    $dados['nome'] = $nome;
                }
            }
            break;
        }

        return $dados;
    }

    private static function corrigirDigitos(string $trecho): string
    {
        // Confusões típicas do OCR nas posições numéricas (o sexo fica na posição 7).
        $saida = '';
        for ($i = 0, $n = \strlen($trecho); $i < $n; $i++) {
            $c = $trecho[$i];
            if ($i !== 7) {
                $c = strtr($c, ['O' => '0', 'D' => '0', 'Q' => '0', 'I' => '1', 'L' => '1', 'Z' => '2', 'S' => '5', 'B' => '8', 'G' => '6']);
            }
            $saida .= $c;
        }

        return $saida;
    }

    private static function data(string $aammdd, bool $passado): ?string
    {
        $aa = (int) substr($aammdd, 0, 2);
        $mm = (int) substr($aammdd, 2, 2);
        $dd = (int) substr($aammdd, 4, 2);
        $anoAtual = (int) date('Y');
        $seculo = intdiv($anoAtual, 100) * 100;

        $ano = $seculo + $aa;
        if ($passado && $ano > $anoAtual) {
            $ano -= 100;
        }
        if (!$passado && $ano < $anoAtual - 50) {
            $ano += 100;
        }

        return checkdate($mm, $dd, $ano) ? sprintf('%04d-%02d-%02d', $ano, $mm, $dd) : null;
    }
}
