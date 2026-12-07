<?php

declare(strict_types=1);

namespace LeitorCnh\Parser;

use LeitorCnh\CnhData;
use LeitorCnh\Support\Texto;
use LeitorCnh\Validator\Cpf;
use LeitorCnh\Validator\RegistroCnh;
use LeitorCnh\Validator\Uf;

/**
 * Converte o texto de uma CNH (vindo do PDF ou do OCR) em CnhData.
 *
 * Estratégia, do mais confiável para o menos:
 *  1. rótulo + coluna (Grade): o valor está logo abaixo/ao lado do rótulo;
 *  2. padrão do dado (CPF, datas, nº de registro) validado por dígito verificador;
 *  3. MRZ do verso (modelo 2022);
 *  4. heurísticas de posição (ex.: a data mais antiga é o nascimento) — gera aviso.
 */
final class CnhParser
{
    /**
     * Rótulos da CNH (texto já normalizado: maiúsculo, sem acento), em ordem de
     * prioridade. Os que começam com "_" apenas delimitam colunas.
     */
    private const ROTULOS = [
        '_cabecalho' => 'REPUBLICA\s+FEDERATIVA[A-Z ]*|MINISTERIO[A-Z ]*|(?:DEPARTAMENTO|SECRETARIA)\s+NACIONAL[A-Z ]*|CARTEIRA\s+NACIONAL\s+DE\s+HABILITACAO|DRIVER\'?S?\s+LICEN[CS]E|PERMISO\s+DE\s+CONDUCCION|\b(?:SENATRAN|DENATRAN|CONTRAN)\b',
        '_assinatura' => 'ASSINATURA\s+DO\s+(?:PORTADOR|EMISSOR)|VALIDA\s+EM\s+TODO\s+O\s+TERRITORIO\s+NACIONAL|DOCUMENTO\s+ASSINADO[A-Z ]*|ASSINADO\s+DIGITALMENTE|DEPARTAMENTO\s+ESTADUAL\s+DE\s+TRANSITO|QR\s*-?\s*CODE',
        'nascimento_local' => 'DATA\s*,?\s*LOCAL\s+E\s+UF\s+DE\s+NASC(?:IMENTO)?',
        'data_nascimento' => 'DATA\s*(?:DE\s*)?NASC(?:IMENTO|\.)?',
        'data_emissao' => 'DATA\s*(?:DE\s*)?EMISS(?:AO|\.)?',
        'doc_identidade' => 'DOC(?:UMENTO|\.)?\s*(?:DE\s*)?IDENTIDADE(?:\s*\/?\s*ORG(?:AO|\.)?\s*EMISSOR(?:\s*\/?\s*UF)?)?',
        'primeira_habilitacao' => '(?:\b1\s*[AO2]?\s*\.?\s*|PRIMEIRA\s+)HABILITACAO',
        'categoria' => '\bCAT(?:EGORIA|\.)?\s*(?:DE\s*)?HAB(?:ILITACAO|\.)?',
        'registro' => '\bN\s*[O0]?\s*\.?\s*(?:DO\s+|DE\s+)?REGISTRO\b|\bREGISTRO\b',
        'nome' => '\bNOME(?:\s+E\s+SOBRENOME)?\b(?!\s*SOCIAL)',
        'filiacao' => '\bFILIACAO\b',
        'permissao' => '\bPERMISSAO\b',
        'acc' => '\bACC\b',
        'validade' => '\bVALIDADE\b',
        'observacoes' => '\bOBSERVACO?ES\b|\bOBS\b\.?',
        'local' => '\bLOCAL\b',
        'cpf' => '\bCPF\b',
        'nacionalidade' => '\bNACIONALIDADE\b',
    ];

    /**
     * Palavras dos rótulos em inglês/espanhol. A CNH-e traz uma legenda em
     * letra miúda com todos os rótulos nas três línguas; essas linhas não têm
     * dados e confundem a leitura, então são descartadas.
     */
    private const LEGENDA = '\\b(?:SURNAME|APELLIDOS|FIRST\\s+DRIVER|PRIMERA\\s+LICENCIA|DATE\\s+AND\\s+PLACE|PLACE\\s+OF\\s+BIRTH|FECHA|ISSUING|EXPIRATION|VALIDO\\s+HASTA|IDENTITY\\s+DOCUMENT|IDENTIFICACION|EXPEDIDORA|AUTHORITY|LICENSE\\s+(?:NUMBER|CLASS)|NUMERO\\s+DE\\s+PERMISO|PERMISOS|NATIONALITY|NACIONALIDAD|F[IL]{1,2}[IL]?ATION|FILIACION|OBSE[RN]VATIONS?|OBSERVACIONES|LUGAR)\\b';

    private const CATEGORIAS = ['AB', 'AC', 'AD', 'AE', 'A', 'B', 'C', 'D', 'E'];

    private const REGEX_DATA = '(?<!\d)([0-3]\d)\s?[\/.\-]\s?([01]\d)\s?[\/.\-]\s?((?:19|20)\d{2})(?!\d)';

    private Grade $grade;
    private string $texto;
    private CnhData $cnh;

    /** @var list<string> datas (ISO) já atribuídas a algum campo */
    private array $datasUsadas = [];

    public function parse(string $textoOriginal): CnhData
    {
        $normalizado = Texto::normalizar($textoOriginal);
        $mrz = (new MrzParser())->parse($normalizado);

        $this->texto = self::removerRuido($normalizado);
        $this->grade = new Grade($this->texto, self::ROTULOS);
        $this->cnh = new CnhData();
        $this->cnh->textoBruto = $textoOriginal;
        $this->datasUsadas = [];

        $this->extrairNome($mrz);
        $this->extrairCpf();
        $this->extrairRg();
        $this->extrairNascimento();
        $this->extrairFiliacao();
        $this->extrairRegistro();
        $this->extrairCategoria();
        $this->extrairCurtos();
        $this->cnh->dataValidade = $this->extrairData('validade');
        $this->cnh->dataPrimeiraHabilitacao = $this->extrairData('primeira_habilitacao');
        $this->cnh->dataEmissao = $this->extrairData('data_emissao');
        $this->extrairLocalEmissao();
        $this->extrairNacionalidade($mrz);

        $this->aplicarMrz($mrz);
        $this->verificarCoerenciaDatas();
        $this->inferirDatasFaltantes();
        $this->detectarModelo($mrz);
        $this->revalidar($this->cnh);

        return $this->cnh;
    }

    // ------------------------------------------------------------------ campos

    /**
     * @param array<string, string> $mrz
     */
    private function extrairNome(array $mrz): void
    {
        foreach ($this->candidatos('nome') as $candidato) {
            $nome = self::comoNome($candidato);
            if ($nome !== null) {
                $this->cnh->nome = $nome;

                return;
            }
        }
        foreach ($this->grade->linhasSeguintes('nome', 1) as $linha) {
            $nome = self::comoNome($linha);
            if ($nome !== null) {
                $this->cnh->nome = $nome;

                return;
            }
        }
        if (isset($mrz['nome'])) {
            $this->cnh->nome = $mrz['nome'];
            $this->cnh->avisos[] = 'Nome lido da MRZ (verso); pode estar abreviado. Confira.';
        }
    }

    private function extrairCpf(): void
    {
        $regex = '/(?<![\dA-Z])(\d{3}\s?\.?\s?\d{3}\s?\.?\s?\d{3}\s?[-.]?\s?\d{2})(?!\d)/';

        foreach ($this->candidatos('cpf') as $candidato) {
            if (preg_match($regex, self::corrigirDigitosOcr($candidato), $m)) {
                $this->cnh->cpf = Cpf::formatar($m[1]);

                return;
            }
        }

        // Sem rótulo: procura qualquer CPF com dígito verificador válido.
        if (preg_match_all($regex, $this->texto, $todos)) {
            foreach ($todos[1] as $possivel) {
                if (Cpf::valido($possivel)) {
                    $this->cnh->cpf = Cpf::formatar($possivel);

                    return;
                }
            }
        }
        // Formatado como CPF (com pontos e traço) mesmo sem DV válido.
        if (preg_match('/(?<!\d)\d{3}\.\d{3}\.\d{3}-\d{2}(?!\d)/', $this->texto, $m)) {
            $this->cnh->cpf = $m[0];
        }
    }

    private function extrairRg(): void
    {
        // Fica com o primeiro candidato completo (número + órgão + UF); se
        // nenhum for completo, com o primeiro que tiver número.
        $escolhido = null;
        foreach ($this->candidatos('doc_identidade') as $candidato) {
            $rg = self::comoRg($candidato);
            if ($rg === null) {
                continue;
            }
            if ($rg[1] !== null && $rg[2] !== null) {
                $escolhido = $rg;
                break;
            }
            $escolhido ??= $rg;
        }
        if ($escolhido !== null) {
            [$this->cnh->rgNumero, $this->cnh->rgOrgaoEmissor, $this->cnh->rgUf] = $escolhido;
        }
    }

    private function extrairNascimento(): void
    {
        // Modelo 2022: "DATA, LOCAL E UF DE NASCIMENTO" -> "01/01/1990, SAO PAULO, SP"
        foreach ($this->candidatos('nascimento_local') as $candidato) {
            $data = self::primeiraData($candidato);
            if ($data === null) {
                continue;
            }
            $this->cnh->dataNascimento = $data;
            $this->datasUsadas[] = $data;

            $resto = preg_replace('/^.*?' . self::REGEX_DATA . '/', '', self::corrigirDigitosOcr($candidato)) ?? '';
            [$cidade, $uf] = self::cidadeUf($resto);
            $this->cnh->localNascimento = $cidade;
            $this->cnh->ufNascimento = $uf;

            return;
        }

        $this->cnh->dataNascimento = $this->extrairData('data_nascimento');
    }

    private function extrairFiliacao(): void
    {
        $nomes = [];
        foreach ($this->grade->valores('filiacao', 4, 6) as $ocorrencia) {
            $linhas = $ocorrencia['abaixo'];
            if ($ocorrencia['mesmaLinha'] !== '') {
                array_unshift($linhas, $ocorrencia['mesmaLinha']);
            }
            foreach ($linhas as $linha) {
                $nome = self::comoNome($linha);
                if ($nome !== null) {
                    $nomes[] = $nome;
                }
            }
            if ($nomes !== []) {
                break;
            }
        }

        if ($nomes === []) {
            foreach ($this->grade->linhasSeguintes('filiacao', 2) as $linha) {
                $nome = self::comoNome($linha);
                if ($nome !== null) {
                    $nomes[] = $nome;
                }
            }
        }

        $nomes = \array_slice($nomes, 0, 2);
        if (\count($nomes) === 2) {
            // Na CNH o pai vem primeiro e a mãe em seguida.
            [$this->cnh->nomePai, $this->cnh->nomeMae] = $nomes;
        } elseif (\count($nomes) === 1) {
            $this->cnh->nomeMae = $nomes[0];
            $this->cnh->avisos[] = 'Apenas um nome encontrado em FILIAÇÃO; foi considerado como nome da mãe. Confira.';
        }
    }

    private function extrairRegistro(): void
    {
        foreach ($this->candidatos('registro') as $candidato) {
            if (preg_match('/(?<![\d\/])(\d{9,11})(?![\d\/])/', str_replace(['.', '-'], '', self::corrigirDigitosOcr($candidato)), $m)) {
                $this->cnh->numeroRegistro = str_pad($m[1], 11, '0', STR_PAD_LEFT);

                return;
            }
        }

        // Sem rótulo: sequência de 11 dígitos com DV de CNH válido e que não seja o CPF.
        $cpf = $this->cnh->cpf !== null ? Texto::digitos($this->cnh->cpf) : null;
        if (preg_match_all('/(?<![\d.\-\/])(\d{11})(?![\d.\-\/])/', $this->texto, $m)) {
            foreach ($m[1] as $possivel) {
                if ($possivel !== $cpf && RegistroCnh::valido($possivel)) {
                    $this->cnh->numeroRegistro = $possivel;
                    $this->cnh->avisos[] = 'Nº de registro identificado sem o rótulo, pelo dígito verificador. Confira.';

                    return;
                }
            }
        }
    }

    private function extrairCategoria(): void
    {
        $categorias = implode('|', self::CATEGORIAS);

        // Modelo 2022: CPF, nº de registro e categoria ficam na mesma linha. É o
        // padrão mais seguro, e o OCR às vezes perde a linha dos rótulos.
        if ($this->cnh->cpf !== null) {
            $cpfRegex = implode('\\D?', str_split(Texto::digitos($this->cnh->cpf), 3));
            if (preg_match('/' . $cpfRegex . '\\s+\\W?\\d{9,11}\\W?\\s+\\W?(' . $categorias . ')(?![A-Z])/', $this->texto, $m)) {
                $this->cnh->categoria = $m[1];

                return;
            }
        }

        // Letra solta, nunca dentro de parênteses ("BRASILEIRO(A)").
        $regex = '/(?<![A-Z(])(' . $categorias . ')(?![A-Z)])/';
        foreach ($this->candidatos('categoria') as $candidato) {
            $candidato = preg_replace('/\\bACC\\b/', ' ', $candidato) ?? $candidato;
            if (preg_match($regex, $candidato, $m)) {
                $this->cnh->categoria = $m[1];

                return;
            }
        }

        // OCR sem colunas: categoria logo depois do rótulo "CAT. HAB.".
        if (preg_match('/CAT(?:EGORIA|\\.)?\\s*(?:DE\\s*)?HAB(?:ILITACAO|\\.)?[^A-Z0-9(]{0,40}?(?:ACC\\s+)?(' . $categorias . ')(?![A-Z)])/s', $this->texto, $m)) {
            $this->cnh->categoria = $m[1];
        }
    }

    private function extrairCurtos(): void
    {
        foreach (['permissao' => 'permissao', 'acc' => 'acc', 'observacoes' => 'observacoes'] as $rotulo => $propriedade) {
            $maxLinhas = $rotulo === 'observacoes' ? 3 : 1;
            foreach ($this->grade->valores($rotulo, $maxLinhas, 2) as $ocorrencia) {
                $partes = $ocorrencia['abaixo'];
                if ($ocorrencia['mesmaLinha'] !== '') {
                    array_unshift($partes, $ocorrencia['mesmaLinha']);
                }
                // Linhas só com letras soltas ("E Y") são ruído do OCR.
                $partes = array_filter($partes, static fn (string $p): bool => preg_match('/[A-Z0-9]{2,}/', $p) === 1);
                $valor = Texto::limpar(implode(' ', $partes));
                if ($valor === '' || ($rotulo !== 'observacoes'
                    && (\strlen($valor) > 12 || \in_array($valor, self::CATEGORIAS, true) || preg_match('/\\d/', $valor)))) {
                    continue;
                }
                $this->cnh->{$propriedade} = $valor;
                break;
            }
        }
    }

    private function extrairData(string $rotulo): ?string
    {
        foreach ($this->candidatos($rotulo) as $candidato) {
            $data = self::primeiraData($candidato);
            if ($data !== null) {
                $this->datasUsadas[] = $data;

                return $data;
            }
        }

        return null;
    }

    private function extrairLocalEmissao(): void
    {
        foreach ($this->candidatos('local') as $candidato) {
            if (preg_match('/HTTP|WWW|\.(?:GOV|COM|BR)\b/', $candidato)) {
                continue;
            }
            // Descarta números da mesma linha (no verso da CNH-e o nº do formulário fica ao lado).
            $candidato = preg_replace('/\S*\d\S*/', ' ', $candidato) ?? $candidato;
            [$cidade, $uf] = self::cidadeUf($candidato);
            if ($uf !== null) { // impresso sempre como "CIDADE, UF"
                $this->cnh->localEmissao = $cidade;
                $this->cnh->ufEmissao = $uf;

                return;
            }
        }
    }

    /**
     * @param array<string, string> $mrz
     */
    private function extrairNacionalidade(array $mrz): void
    {
        foreach ($this->candidatos('nacionalidade') as $candidato) {
            $valor = Texto::limpar(preg_replace('/[^A-Z() ]/', '', $candidato));
            $valor = preg_replace('/\s*\(\s*/', '(', $valor) ?? $valor;
            $valor = preg_replace('/\s*\)/', ')', $valor) ?? $valor;
            if (preg_match('/BRASILEIR|ESTRANGEIR|NATURALIZAD/', $valor)) {
                $this->cnh->nacionalidade = $valor;

                return;
            }
        }
        if (($mrz['nacionalidade'] ?? null) === 'BRA') {
            $this->cnh->nacionalidade = 'BRASILEIRO(A)';
        }
    }

    /**
     * @param array<string, string> $mrz
     */
    private function aplicarMrz(array $mrz): void
    {
        if ($this->cnh->dataNascimento === null && isset($mrz['dataNascimento'])) {
            $this->cnh->dataNascimento = $mrz['dataNascimento'];
            $this->datasUsadas[] = $mrz['dataNascimento'];
        }
        if ($this->cnh->dataValidade === null && isset($mrz['dataValidade'])) {
            $this->cnh->dataValidade = $mrz['dataValidade'];
            $this->datasUsadas[] = $mrz['dataValidade'];
        }
    }

    /**
     * Quando o OCR perde os rótulos, distribui as datas restantes pela ordem
     * cronológica natural: nascimento < 1ª habilitação <= emissão < validade.
     */
    private function inferirDatasFaltantes(): void
    {
        $faltantes = [];
        foreach (['dataNascimento', 'dataPrimeiraHabilitacao', 'dataEmissao', 'dataValidade'] as $campo) {
            if ($this->cnh->{$campo} === null) {
                $faltantes[] = $campo;
            }
        }
        if ($faltantes === []) {
            return;
        }

        $restantes = array_values(array_diff(self::todasDatas($this->texto), $this->datasUsadas));
        sort($restantes);
        if ($restantes === []) {
            return;
        }

        $inferidos = [];
        $preencher = function (string $campo, string $data) use (&$restantes, &$inferidos): void {
            $this->cnh->{$campo} = $data;
            $inferidos[] = $campo;
            $restantes = array_values(array_diff($restantes, [$data]));
        };

        if (\in_array('dataNascimento', $faltantes, true) && $restantes !== []) {
            $preencher('dataNascimento', $restantes[0]);
        }
        if (\in_array('dataValidade', $faltantes, true) && $restantes !== []) {
            $ultima = end($restantes);
            if ($this->cnh->dataEmissao === null || $ultima > $this->cnh->dataEmissao) {
                $preencher('dataValidade', $ultima);
            }
        }
        if (\in_array('dataPrimeiraHabilitacao', $faltantes, true) && \in_array('dataEmissao', $faltantes, true) && \count($restantes) >= 2) {
            $preencher('dataPrimeiraHabilitacao', $restantes[0]);
            $preencher('dataEmissao', end($restantes));
        } elseif (\in_array('dataEmissao', $faltantes, true) && \count($restantes) === 1 && $this->cnh->dataPrimeiraHabilitacao !== null) {
            $preencher('dataEmissao', $restantes[0]);
        } elseif (\in_array('dataPrimeiraHabilitacao', $faltantes, true) && \count($restantes) === 1 && $this->cnh->dataEmissao !== null) {
            $preencher('dataPrimeiraHabilitacao', $restantes[0]);
        } elseif (\in_array('dataPrimeiraHabilitacao', $faltantes, true) && \count($restantes) === 1 && $this->cnh->dataValidade !== null) {
            // A CNH vale no máximo 10 anos a partir da emissão: uma data mais
            // antiga que isso só pode ser a 1ª habilitação.
            $limite = (new \DateTimeImmutable($this->cnh->dataValidade))->modify('-10 years -1 month')->format('Y-m-d');
            if ($restantes[0] < $limite) {
                $preencher('dataPrimeiraHabilitacao', $restantes[0]);
            }
        }

        if ($inferidos !== []) {
            $nomes = [
                'dataNascimento' => 'data de nascimento',
                'dataPrimeiraHabilitacao' => '1ª habilitação',
                'dataEmissao' => 'data de emissão',
                'dataValidade' => 'validade',
            ];
            $this->cnh->avisos[] = 'Datas deduzidas pela ordem cronológica (rótulo não lido): '
                . implode(', ', array_map(static fn (string $c): string => $nomes[$c], $inferidos)) . '. Confira.';
        }
    }

    /**
     * @param array<string, string> $mrz
     */
    private function detectarModelo(array $mrz): void
    {
        if ($mrz !== [] || $this->grade->possuiRotulo('nascimento_local') || preg_match('/NOME\s+E\s+SOBRENOME/', $this->texto)) {
            $this->cnh->modelo = '2022';
        } elseif ($this->grade->possuiRotulo('data_nascimento') || $this->grade->possuiRotulo('doc_identidade')) {
            $this->cnh->modelo = '2017';
        }
    }

    /**
     * (Re)gera os avisos de validação. Pode ser chamado de novo depois que o
     * CnhData for completado com outras leituras.
     */
    public function revalidar(CnhData $cnh): void
    {
        $cnh->avisos = array_values(array_filter(
            $cnh->avisos,
            static function (string $aviso): bool {
                foreach (self::AVISOS_VALIDACAO as $prefixo) {
                    if (str_starts_with($aviso, $prefixo)) {
                        return false;
                    }
                }

                return true;
            }
        ));

        $anterior = $this->cnh ?? null;
        $this->cnh = $cnh;
        $this->validar();
        if ($anterior !== null) {
            $this->cnh = $anterior;
        }
    }

    private const AVISOS_VALIDACAO = ['CPF com dígito', 'Nº de registro da CNH com', 'CNH vencida', 'Data da 1ª habilitação anterior', 'Não encontrado'];

    private function validar(): void
    {
        if ($this->cnh->cpf !== null && !Cpf::valido($this->cnh->cpf)) {
            $this->cnh->avisos[] = 'CPF com dígito verificador inválido (possível erro de leitura). Confira.';
        }
        if ($this->cnh->numeroRegistro !== null && !RegistroCnh::valido($this->cnh->numeroRegistro)) {
            $this->cnh->avisos[] = 'Nº de registro da CNH com dígito verificador inválido (possível erro de leitura). Confira.';
        }
        if ($this->cnh->vencida()) {
            $this->cnh->avisos[] = 'CNH vencida.';
        }
        if ($this->cnh->dataNascimento !== null && $this->cnh->dataPrimeiraHabilitacao !== null
            && $this->cnh->dataPrimeiraHabilitacao <= $this->cnh->dataNascimento) {
            $this->cnh->avisos[] = 'Data da 1ª habilitação anterior ao nascimento: datas provavelmente trocadas. Confira.';
        }

        $faltando = [];
        foreach (['nome' => 'nome', 'cpf' => 'CPF', 'dataNascimento' => 'data de nascimento', 'numeroRegistro' => 'nº de registro', 'dataValidade' => 'validade'] as $campo => $rotulo) {
            if ($this->cnh->{$campo} === null) {
                $faltando[] = $rotulo;
            }
        }
        if ($faltando !== []) {
            $this->cnh->avisos[] = 'Não encontrado: ' . implode(', ', $faltando) . '.';
        }
    }

    /**
     * Datas incoerentes (emissão depois da validade, emissão no futuro…) são
     * descartadas para que a dedução cronológica tente de novo.
     */
    private function verificarCoerenciaDatas(): void
    {
        $hoje = date('Y-m-d');
        $c = $this->cnh;
        $descartadas = [];

        if ($c->dataEmissao !== null && ($c->dataEmissao > $hoje || ($c->dataValidade !== null && $c->dataEmissao >= $c->dataValidade))) {
            $descartadas[] = $c->dataEmissao;
            $c->dataEmissao = null;
        }
        if ($c->dataPrimeiraHabilitacao !== null && ($c->dataPrimeiraHabilitacao > $hoje
            || ($c->dataNascimento !== null && $c->dataPrimeiraHabilitacao <= $c->dataNascimento))) {
            $descartadas[] = $c->dataPrimeiraHabilitacao;
            $c->dataPrimeiraHabilitacao = null;
        }
        if ($descartadas !== []) {
            // A data descartada pode ser de outro campo: libera para a dedução.
            $this->datasUsadas = array_values(array_diff($this->datasUsadas, $descartadas));
            foreach (['dataNascimento', 'dataValidade', 'dataEmissao', 'dataPrimeiraHabilitacao'] as $campo) {
                if ($c->{$campo} !== null) {
                    $this->datasUsadas[] = $c->{$campo};
                }
            }
        }
    }

    // ------------------------------------------------------------- utilidades

    /**
     * Apaga (mantendo a numeração das linhas) a legenda trilíngue da CNH-e e
     * as linhas da MRZ, que só servem ao MrzParser.
     */
    private static function removerRuido(string $texto): string
    {
        $linhas = explode("\n", $texto);
        foreach ($linhas as $i => $linha) {
            $compacta = str_replace(' ', '', $linha);
            if (preg_match('/' . self::LEGENDA . '/', $linha) || str_contains($compacta, '<<')) {
                $linhas[$i] = '';
            }
        }

        return implode("\n", $linhas);
    }

    /**
     * Valores candidatos de um rótulo: primeiro o texto ao lado, depois o de baixo.
     *
     * @return list<string>
     */
    private function candidatos(string $rotulo): array
    {
        $saida = [];
        foreach ($this->grade->valores($rotulo) as $ocorrencia) {
            if ($ocorrencia['mesmaLinha'] !== '') {
                $saida[] = $ocorrencia['mesmaLinha'];
            }
            foreach ($ocorrencia['abaixo'] as $valor) {
                $saida[] = $valor;
            }
        }
        // Texto sem colunas preservadas: a linha inteira seguinte também vale.
        foreach ($this->grade->linhasSeguintes($rotulo, 1) as $linha) {
            $saida[] = $linha;
        }

        return array_values(array_unique($saida));
    }

    private static function comoNome(string $texto): ?string
    {
        $texto = preg_replace("/[^A-Z' ]+/", ' ', $texto) ?? '';
        $texto = Texto::limpar($texto);
        // Descarta letras soltas no início/fim (ruído do OCR), mas mantém "E", "D'".
        $texto = preg_replace('/^(?:[B-DF-Z] )+|(?: [B-DF-Z])+$/', '', $texto) ?? $texto;

        if (\strlen($texto) < 5 || substr_count($texto, ' ') < 1) {
            return null;
        }
        // Cada palavra é um conector (DA, DE, DOS, E…) ou tem 3+ letras;
        // isso descarta ruído do OCR como "CA TO TO TOM".
        foreach (explode(' ', $texto) as $palavra) {
            if (\strlen($palavra) < 3 && !\in_array($palavra, ['DA', 'DE', 'DI', 'DO', 'DU', 'E', 'D\'', 'LA', 'EL', 'DEL', 'VAN', 'VON'], true)) {
                return null;
            }
        }
        foreach (array_keys(self::ROTULOS) as $rotulo) {
            if (preg_match('/^(?:' . self::ROTULOS[$rotulo] . ')$/', $texto)) {
                return null;
            }
        }

        return $texto;
    }

    /**
     * "12.345.678-9 SSP SP", "MG-12.345.678 PC MG", "1234567 SSP/SP"...
     *
     * @return array{0: string, 1: ?string, 2: ?string}|null [número, órgão, UF]
     */
    private static function comoRg(string $texto): ?array
    {
        $tokens = preg_split('/[\s\/]+/', trim($texto), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === []) {
            return null;
        }

        $uf = null;
        $orgao = null;
        $ultimo = end($tokens);
        if (Uf::valida($ultimo)) {
            $uf = array_pop($tokens);
        } elseif (preg_match('/^([A-Z]{2,8})(' . Uf::regex() . ')$/', $ultimo, $m)) {
            // "SSPSP" grudado
            array_pop($tokens);
            $tokens[] = $m[1];
            $uf = $m[2];
        }

        $ultimo = end($tokens);
        if ($ultimo !== false && preg_match('/^[A-Z]{2,10}$/', $ultimo) && \count($tokens) > 1) {
            $orgao = array_pop($tokens);
        }

        // Ruído antes do número (letras soltas vindas da foto, por exemplo).
        while (\count($tokens) > 1 && !preg_match('/\\d/', $tokens[0])) {
            array_shift($tokens);
        }
        $numero = preg_replace("/^[^A-Z0-9]+|[^A-Z0-9]+$/", '', implode('', $tokens)) ?? '';
        if (preg_match('/\d{3,}/', self::corrigirDigitosOcr($numero)) !== 1) {
            return null;
        }

        return [trim($numero, '.-'), $orgao, $uf];
    }

    /**
     * @return array{0: ?string, 1: ?string} [cidade, UF]
     */
    private static function cidadeUf(string $texto): array
    {
        $texto = Texto::limpar(preg_replace('/[^A-Z\' ,\/\-]/', ' ', $texto));
        $texto = preg_replace('/^(?:[A-Z]{1,2}\)? )+/', '', $texto) ?? $texto; // ruído do OCR na margem
        if ($texto === '') {
            return [null, null];
        }
        if (preg_match('/^([A-Z\' ]+?)\s*[,\/\-]\s*(' . Uf::regex() . ')(?![A-Z])/', $texto, $m)
            || preg_match('/^(.*?)[\s,\/\-]+(' . Uf::regex() . ')$/', $texto, $m)) {
            $cidade = Texto::limpar($m[1]);

            return [$cidade !== '' ? $cidade : null, $m[2]];
        }
        if (Uf::valida($texto)) {
            return [null, $texto];
        }

        return [$texto, null];
    }

    private static function primeiraData(string $texto): ?string
    {
        $datas = self::todasDatas($texto);

        return $datas[0] ?? null;
    }

    /**
     * @return list<string> datas válidas no formato ISO, na ordem em que aparecem
     */
    private static function todasDatas(string $texto): array
    {
        $datas = [];
        if (preg_match_all('/' . self::REGEX_DATA . '/', self::corrigirDigitosOcr($texto), $m, PREG_SET_ORDER)) {
            foreach ($m as [, $dia, $mes, $ano]) {
                if (checkdate((int) $mes, (int) $dia, (int) $ano)) {
                    $datas[] = sprintf('%04d-%02d-%02d', $ano, $mes, $dia);
                }
            }
        }

        return array_values(array_unique($datas));
    }

    /**
     * Corrige letras que o OCR costuma confundir com dígitos, mas apenas
     * dentro de sequências que já são majoritariamente numéricas.
     */
    private static function corrigirDigitosOcr(string $texto): string
    {
        return preg_replace_callback('/[0-9OQDILSBZ][0-9OQDILSBZ.\/\-]{3,}/', static function (array $m): string {
            $trecho = $m[0];
            $digitos = preg_match_all('/\d/', $trecho);
            $letras = preg_match_all('/[A-Z]/', $trecho);
            if ($digitos < 3 || $letras > $digitos / 2) {
                return $trecho;
            }

            return strtr($trecho, ['O' => '0', 'Q' => '0', 'D' => '0', 'I' => '1', 'L' => '1', 'S' => '5', 'B' => '8', 'Z' => '2']);
        }, $texto) ?? $texto;
    }
}
