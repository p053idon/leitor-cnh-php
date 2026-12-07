<?php

declare(strict_types=1);

namespace LeitorCnh\Tests\Unit;

use LeitorCnh\Parser\CnhParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CnhParserTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array<string, string|null>}>
     */
    public static function fixtures(): iterable
    {
        yield 'modelo 2017 (pdftotext -layout)' => ['cnh_2017_pdftotext.txt', [
            'nome' => 'JOAO CARLOS DA SILVA PEREIRA',
            'cpf' => '529.982.247-25',
            'data_nascimento' => '1985-03-15',
            'rg_numero' => '12.345.678-9',
            'rg_orgao_emissor' => 'SSP',
            'rg_uf' => 'SP',
            'nome_pai' => 'JOSE ANTONIO PEREIRA',
            'nome_mae' => 'MARIA APARECIDA DA SILVA PEREIRA',
            'cnh_numero_registro' => '01234567807',
            'cnh_categoria' => 'AB',
            'cnh_data_primeira_habilitacao' => '2005-05-10',
            'cnh_data_emissao' => '2021-08-20',
            'cnh_data_validade' => '2031-08-20',
            'cnh_observacoes' => 'EAR',
            'cnh_local_emissao' => 'SAO PAULO',
            'cnh_uf_emissao' => 'SP',
            'cnh_modelo' => '2017',
        ]];

        yield 'modelo 2022 com MRZ' => ['cnh_2022_pdftotext.txt', [
            'nome' => 'ANA BEATRIZ SOUZA LIMA',
            'cpf' => '111.444.777-35',
            'data_nascimento' => '1993-07-22',
            'local_nascimento' => 'BELO HORIZONTE',
            'uf_nascimento' => 'MG',
            'nacionalidade' => 'BRASILEIRO(A)',
            'rg_numero' => 'MG12345678',
            'rg_orgao_emissor' => 'SSP',
            'rg_uf' => 'MG',
            'nome_pai' => 'CARLOS EDUARDO LIMA',
            'nome_mae' => 'FERNANDA SOUZA LIMA',
            'cnh_numero_registro' => '98765432109',
            'cnh_categoria' => 'B',
            'cnh_data_primeira_habilitacao' => '2012-01-12',
            'cnh_data_emissao' => '2024-02-05',
            'cnh_data_validade' => '2034-02-04',
            'cnh_modelo' => '2022',
        ]];

        yield 'OCR sem colunas e com erro O/0' => ['cnh_ocr_sem_colunas.txt', [
            'nome' => 'PEDRO HENRIQUE ALVES',
            'cpf' => '123.123.123-87',
            'data_nascimento' => '1990-11-02',
            'rg_numero' => '4567890',
            'rg_orgao_emissor' => 'SSP',
            'rg_uf' => 'RJ',
            'nome_pai' => 'ROBERTO ALVES',
            'nome_mae' => 'SANDRA MARIA ALVES',
            'cnh_numero_registro' => '12312312378',
            'cnh_categoria' => 'B',
            'cnh_permissao' => null,
            'cnh_data_primeira_habilitacao' => '2010-03-01',
            'cnh_data_emissao' => '2020-06-15',
            'cnh_data_validade' => '2030-06-15',
            'cnh_local_emissao' => 'RIO DE JANEIRO',
            'cnh_uf_emissao' => 'RJ',
        ]];
    }

    /**
     * @param array<string, string|null> $esperado
     */
    #[DataProvider('fixtures')]
    public function testExtraiCampos(string $arquivo, array $esperado): void
    {
        $dados = (new CnhParser())->parse((string) file_get_contents(__DIR__ . '/../fixtures/' . $arquivo))->toArray();

        foreach ($esperado as $campo => $valor) {
            self::assertSame($valor, $dados[$campo], "Campo {$campo}");
        }
        self::assertSame([], $dados['avisos']);
        self::assertSame(1.0, (float) $dados['completude']);
    }

    /**
     * Texto real do OCR de uma CNH-e (PDF oficial), com os dados trocados por
     * fictícios: legenda trilíngue, ruído da foto, linha de rótulos perdida e
     * data de emissão mal lida ("1/3/2024").
     */
    public function testCnhDigitalComLegendaTrilingueERuido(): void
    {
        $cnh = (new CnhParser())->parse((string) file_get_contents(__DIR__ . '/../fixtures/cnh_e_2022_ocr.txt'));
        $dados = $cnh->toArray();

        $esperado = [
            'nome' => 'MARCOS ANTONIO RIBEIRO',
            'cpf' => '529.982.247-25',
            'data_nascimento' => '1985-07-10',
            'local_nascimento' => 'JOINVILLE',
            'uf_nascimento' => 'SC',
            'nacionalidade' => 'BRASILEIRO(A)',
            'rg_numero' => '00007654321',
            'rg_orgao_emissor' => 'SSP',
            'rg_uf' => 'SC',
            'nome_pai' => 'PAULO RIBEIRO',
            'nome_mae' => 'SANDRA LUCIA ANTONIO RIBEIRO',
            'cnh_numero_registro' => '04567891230',
            'cnh_categoria' => 'AE',
            'cnh_acc' => null,
            'cnh_data_primeira_habilitacao' => '2005-09-22',
            'cnh_data_emissao' => null, // mal lida pelo OCR: melhor vazio do que errado
            'cnh_data_validade' => '2034-03-14',
            'cnh_observacoes' => 'EAR',
            'cnh_local_emissao' => 'BLUMENAU',
            'cnh_uf_emissao' => 'SC',
            'cnh_modelo' => '2022',
        ];
        foreach ($esperado as $campo => $valor) {
            self::assertSame($valor, $dados[$campo], "Campo {$campo}");
        }

        // Nada da legenda em inglês/espanhol pode vazar para os campos.
        self::assertDoesNotMatchRegularExpression('/SURNAME|FILIATION|OBSERVATIONS|NATIONALITY|LUGAR/', json_encode($dados));
    }

    public function testUsaMrzQuandoFaltamRotulos(): void
    {
        $texto = "I<BRA0987654321<<<<<<<<<<<<<<<\n9307224F3402044BRA<<<<<<<<<<<6\nANA<<BEATRIZ<SOUZA<LIMA<<<<<<<\n";
        $cnh = (new CnhParser())->parse($texto);

        self::assertSame('ANA BEATRIZ SOUZA LIMA', $cnh->nome);
        self::assertSame('1993-07-22', $cnh->dataNascimento);
        self::assertSame('2034-02-04', $cnh->dataValidade);
        self::assertSame('2022', $cnh->modelo);
        self::assertStringContainsString('MRZ', implode(' ', $cnh->avisos));
    }

    public function testAvisaCpfInvalidoECnhVencida(): void
    {
        $texto = "NOME\nFULANO DE TAL\nCPF                 DATA NASCIMENTO\n529.982.247-26      01/01/1980\n"
            . "Nº REGISTRO      VALIDADE\n01234567807      01/01/2015\n";
        $cnh = (new CnhParser())->parse($texto);

        self::assertSame('FULANO DE TAL', $cnh->nome);
        self::assertSame('529.982.247-26', $cnh->cpf);
        self::assertSame('2015-01-01', $cnh->dataValidade);
        $avisos = implode(' | ', $cnh->avisos);
        self::assertStringContainsString('CPF com dígito verificador inválido', $avisos);
        self::assertStringContainsString('CNH vencida', $avisos);
    }

    public function testTextoSemRotulosUsaPadroesEOrdemDasDatas(): void
    {
        $texto = "MARIA JOSE\n529.982.247-25\n10/10/1970  01/02/1995  05/05/2020  05/05/2030\n01234567807\n";
        $cnh = (new CnhParser())->parse($texto);

        self::assertSame('529.982.247-25', $cnh->cpf);
        self::assertSame('01234567807', $cnh->numeroRegistro);
        self::assertSame('1970-10-10', $cnh->dataNascimento);
        self::assertSame('1995-02-01', $cnh->dataPrimeiraHabilitacao);
        self::assertSame('2020-05-05', $cnh->dataEmissao);
        self::assertSame('2030-05-05', $cnh->dataValidade);
        self::assertStringContainsString('ordem cronológica', implode(' ', $cnh->avisos));
    }
}
