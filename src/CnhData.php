<?php

declare(strict_types=1);

namespace LeitorCnh;

/**
 * Dados extraídos de uma CNH.
 *
 * Datas estão no formato ISO (AAAA-MM-DD), prontas para <input type="date">
 * e para gravação em banco. Campos não encontrados ficam null.
 */
final class CnhData
{
    public ?string $nome = null;
    public ?string $cpf = null;
    public ?string $dataNascimento = null;
    public ?string $localNascimento = null;
    public ?string $ufNascimento = null;
    public ?string $nacionalidade = null;

    public ?string $rgNumero = null;
    public ?string $rgOrgaoEmissor = null;
    public ?string $rgUf = null;

    public ?string $nomePai = null;
    public ?string $nomeMae = null;

    public ?string $numeroRegistro = null;
    public ?string $categoria = null;
    public ?string $permissao = null;
    public ?string $acc = null;
    public ?string $dataPrimeiraHabilitacao = null;
    public ?string $dataEmissao = null;
    public ?string $dataValidade = null;
    public ?string $observacoes = null;
    public ?string $localEmissao = null;
    public ?string $ufEmissao = null;

    /** "pdf_texto" (texto nativo do PDF) ou "ocr" (foto ou PDF escaneado). */
    public ?string $origem = null;

    /** "2017" (modelo antigo, verde) ou "2022" (modelo novo, com MRZ). */
    public ?string $modelo = null;

    /** @var list<string> Alertas para o operador conferir (dígito verificador inválido, CNH vencida...). */
    public array $avisos = [];

    /** Texto bruto de onde os dados foram extraídos (útil para depuração). */
    public ?string $textoBruto = null;

    /** Campos considerados para medir quão completa foi a leitura. */
    private const CAMPOS_PRINCIPAIS = [
        'nome', 'cpf', 'dataNascimento', 'rgNumero', 'nomeMae', 'numeroRegistro',
        'categoria', 'dataPrimeiraHabilitacao', 'dataEmissao', 'dataValidade',
    ];

    /**
     * Fração (0 a 1) dos campos principais que foram preenchidos.
     */
    public function completude(): float
    {
        $preenchidos = 0;
        foreach (self::CAMPOS_PRINCIPAIS as $campo) {
            if ($this->{$campo} !== null && $this->{$campo} !== '') {
                $preenchidos++;
            }
        }

        return $preenchidos / \count(self::CAMPOS_PRINCIPAIS);
    }

    /** Campos relacionados (RG + órgão + UF…) sempre vêm juntos, da mesma leitura. */
    private const GRUPOS = [
        ['nome'], ['cpf'], ['dataNascimento'], ['nacionalidade'],
        ['localNascimento', 'ufNascimento'],
        ['rgNumero', 'rgOrgaoEmissor', 'rgUf'],
        ['nomePai', 'nomeMae'],
        ['numeroRegistro'], ['categoria'], ['permissao'], ['acc'],
        ['dataPrimeiraHabilitacao'], ['dataEmissao'], ['dataValidade'], ['observacoes'],
        ['localEmissao', 'ufEmissao'], ['modelo'],
    ];

    /**
     * Junta várias leituras do mesmo documento (ex.: modos diferentes do OCR).
     * Em cada campo vence o valor em que mais leituras concordam; no empate,
     * vale a ordem recebida (passe a melhor leitura primeiro). Uma leitura que
     * não achou o campo não vota.
     *
     * @param non-empty-list<self> $leituras
     */
    public static function votar(array $leituras): self
    {
        $resultado = clone $leituras[0];

        foreach (self::GRUPOS as $grupo) {
            $votos = [];
            $valores = [];
            foreach ($leituras as $leitura) {
                $valor = [];
                foreach ($grupo as $campo) {
                    $valor[$campo] = $leitura->{$campo};
                }
                if (array_filter($valor, static fn (?string $v): bool => $v !== null) === []) {
                    continue;
                }
                $chave = json_encode($valor);
                $votos[$chave] = ($votos[$chave] ?? 0) + 1;
                $valores[$chave] ??= $valor;
            }
            if ($votos === []) {
                continue;
            }
            // arsort mantém a ordem de chegada entre empatados.
            arsort($votos);
            foreach ($valores[array_key_first($votos)] as $campo => $valor) {
                $resultado->{$campo} = $valor;
            }
        }

        return $resultado;
    }

    public function vencida(?\DateTimeInterface $hoje = null): bool
    {
        if ($this->dataValidade === null) {
            return false;
        }
        $hoje ??= new \DateTimeImmutable('today');

        return $this->dataValidade < $hoje->format('Y-m-d');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $incluirTextoBruto = false): array
    {
        $dados = [
            'nome' => $this->nome,
            'cpf' => $this->cpf,
            'data_nascimento' => $this->dataNascimento,
            'local_nascimento' => $this->localNascimento,
            'uf_nascimento' => $this->ufNascimento,
            'nacionalidade' => $this->nacionalidade,
            'rg_numero' => $this->rgNumero,
            'rg_orgao_emissor' => $this->rgOrgaoEmissor,
            'rg_uf' => $this->rgUf,
            'nome_pai' => $this->nomePai,
            'nome_mae' => $this->nomeMae,
            'cnh_numero_registro' => $this->numeroRegistro,
            'cnh_categoria' => $this->categoria,
            'cnh_permissao' => $this->permissao,
            'cnh_acc' => $this->acc,
            'cnh_data_primeira_habilitacao' => $this->dataPrimeiraHabilitacao,
            'cnh_data_emissao' => $this->dataEmissao,
            'cnh_data_validade' => $this->dataValidade,
            'cnh_observacoes' => $this->observacoes,
            'cnh_local_emissao' => $this->localEmissao,
            'cnh_uf_emissao' => $this->ufEmissao,
            'cnh_modelo' => $this->modelo,
            'origem' => $this->origem,
            'completude' => round($this->completude(), 2),
            'avisos' => $this->avisos,
        ];

        if ($incluirTextoBruto) {
            $dados['texto_bruto'] = $this->textoBruto;
        }

        return $dados;
    }

    public function toJson(bool $incluirTextoBruto = false): string
    {
        return json_encode(
            $this->toArray($incluirTextoBruto),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
        );
    }
}
