<?php

declare(strict_types=1);

namespace LeitorCnh;

use LeitorCnh\Exception\ArquivoInvalidoException;
use LeitorCnh\Exception\ExtracaoException;
use LeitorCnh\Extractor\ExtratorPdf;
use LeitorCnh\Extractor\PreProcessadorImagem;
use LeitorCnh\Ocr\GoogleVisionOcr;
use LeitorCnh\Ocr\OcrEngine;
use LeitorCnh\Ocr\TesseractOcr;
use LeitorCnh\Parser\CnhParser;
use LeitorCnh\Support\ArquivoTemporario;
use LeitorCnh\Validator\Cpf;
use LeitorCnh\Validator\RegistroCnh;

/**
 * Ponto de entrada: lê uma CNH em PDF (nativo ou escaneado) ou foto e devolve
 * os dados para preencher o cadastro.
 *
 *     $cnh = LeitorCnh::criarPadrao()->ler('/caminho/cnh.pdf');
 *     echo $cnh->nome, $cnh->cpf, $cnh->dataNascimento;
 */
final class LeitorCnh
{
    public const TIPOS_IMAGEM = ['image/jpeg', 'image/png', 'image/webp', 'image/bmp', 'image/tiff', 'image/gif'];

    /** Abaixo disso (fração dos campos principais) tenta girar a foto. */
    private const COMPLETUDE_MINIMA = 0.5;

    private readonly ExtratorPdf $pdf;
    private readonly CnhParser $parser;
    private readonly PreProcessadorImagem $preProcessador;

    public function __construct(
        private readonly OcrEngine $ocr = new TesseractOcr(),
        ?ExtratorPdf $pdf = null,
        ?CnhParser $parser = null,
        ?PreProcessadorImagem $preProcessador = null,
        private readonly int $tamanhoMaximoBytes = 15 * 1024 * 1024,
    ) {
        $this->pdf = $pdf ?? new ExtratorPdf();
        $this->parser = $parser ?? new CnhParser();
        $this->preProcessador = $preProcessador ?? new PreProcessadorImagem();
    }

    /**
     * Configuração por variáveis de ambiente (todas opcionais):
     *   GOOGLE_VISION_ACTIVE=true|false  usa o Google Cloud Vision no OCR (padrão: false = Tesseract)
     *   GOOGLE_VISION_API_KEY=...        obrigatória quando GOOGLE_VISION_ACTIVE=true
     *   TESSERACT_BIN=/usr/bin/tesseract caminho do Tesseract, se não estiver no PATH
     *
     * @param array<string, string>|null $ambiente variáveis a usar no lugar de getenv() (útil em testes)
     */
    public static function criarPadrao(?array $ambiente = null): self
    {
        $ler = static function (string $nome) use ($ambiente): string {
            if ($ambiente !== null) {
                return trim((string) ($ambiente[$nome] ?? $ambiente[strtolower($nome)] ?? ''));
            }
            $valor = getenv($nome);
            if ($valor === false) {
                $valor = getenv(strtolower($nome)); // aceita também google_vision_active
            }

            return trim((string) $valor);
        };

        if (self::booleano($ler('GOOGLE_VISION_ACTIVE'), 'GOOGLE_VISION_ACTIVE')) {
            $chave = $ler('GOOGLE_VISION_API_KEY');
            if ($chave === '') {
                throw new \InvalidArgumentException('GOOGLE_VISION_ACTIVE=true exige a variável GOOGLE_VISION_API_KEY.');
            }

            return new self(new GoogleVisionOcr($chave));
        }

        $tesseract = $ler('TESSERACT_BIN');

        return new self(new TesseractOcr($tesseract !== '' ? $tesseract : 'tesseract'));
    }

    /**
     * Motor de OCR em uso (TesseractOcr, GoogleVisionOcr…).
     */
    public function motorOcr(): OcrEngine
    {
        return $this->ocr;
    }

    private static function booleano(string $valor, string $nome): bool
    {
        return match (strtolower($valor)) {
            '', '0', 'false', 'no', 'nao', 'não', 'off' => false,
            '1', 'true', 'yes', 'sim', 'on' => true,
            default => throw new \InvalidArgumentException(sprintf('Valor inválido para %s: "%s". Use true ou false.', $nome, $valor)),
        };
    }

    /**
     * Lê um arquivo vindo de um formulário (um item de $_FILES).
     *
     * @param array{tmp_name?: string, error?: int, size?: int, name?: string} $arquivo
     */
    public function lerUpload(array $arquivo): CnhData
    {
        $erro = $arquivo['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($erro !== UPLOAD_ERR_OK) {
            throw new ArquivoInvalidoException(match ($erro) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Arquivo maior que o permitido pelo servidor.',
                UPLOAD_ERR_NO_FILE => 'Nenhum arquivo enviado.',
                default => 'Falha no envio do arquivo (código ' . $erro . ').',
            });
        }

        $tmp = (string) ($arquivo['tmp_name'] ?? '');
        if (!is_uploaded_file($tmp)) {
            throw new ArquivoInvalidoException('Arquivo de upload inválido.');
        }

        return $this->ler($tmp);
    }

    public function ler(string $caminho): CnhData
    {
        if (!is_file($caminho) || !is_readable($caminho)) {
            throw new ArquivoInvalidoException('Arquivo não encontrado ou sem permissão de leitura.');
        }
        $tamanho = filesize($caminho);
        if ($tamanho === 0 || $tamanho === false) {
            throw new ArquivoInvalidoException('Arquivo vazio.');
        }
        if ($tamanho > $this->tamanhoMaximoBytes) {
            throw new ArquivoInvalidoException(sprintf('Arquivo maior que %d MB.', intdiv($this->tamanhoMaximoBytes, 1024 * 1024)));
        }

        $tipo = self::tipoArquivo($caminho);
        if ($tipo === 'application/pdf') {
            return $this->lerPdf($caminho);
        }
        if (\in_array($tipo, self::TIPOS_IMAGEM, true)) {
            return $this->lerImagem($caminho);
        }

        throw new ArquivoInvalidoException('Formato não suportado (' . $tipo . '). Envie PDF, JPG ou PNG.');
    }

    /**
     * Interpreta um texto já extraído (útil se o texto vier de outra fonte).
     */
    public function lerTexto(string $texto): CnhData
    {
        return $this->parser->parse($texto);
    }

    private function lerPdf(string $caminho): CnhData
    {
        $doTexto = null;

        $texto = '';
        try {
            $texto = $this->pdf->texto($caminho);
        } catch (ExtracaoException) {
            // PDF sem texto extraível: segue para o OCR.
        }

        if (preg_match_all('/[A-Za-z]/', $texto) >= 40) {
            $doTexto = $this->parser->parse($texto);
            $doTexto->origem = 'pdf_texto';
            if ($doTexto->completude() >= self::COMPLETUDE_MINIMA) {
                return $doTexto;
            }
        }

        // Texto insuficiente (CNH-e oficial, PDF escaneado): OCR das imagens.
        // Primeiro as imagens embutidas (resolução original, já na posição
        // certa); se não houver, a página renderizada.
        $pastas = [];
        try {
            $extraidas = $this->pdf->imagensEmbutidas($caminho);
            $pastas[] = $extraidas['pasta'];
            $imagens = $extraidas['imagens'];
            $girar = false;
            if ($imagens === []) {
                $paginas = $this->pdf->paginasComoImagens($caminho);
                $pastas[] = $paginas['pasta'];
                $imagens = $paginas['imagens'];
                $girar = true;
            }

            $leiturasPorImagem = [];
            foreach ($imagens as $imagem) {
                $leituras = $this->ocrImagem($imagem, $girar);
                if ($leituras !== []) {
                    $leiturasPorImagem[] = $leituras;
                }
            }
        } finally {
            foreach ($pastas as $pasta) {
                ArquivoTemporario::remover($pasta);
            }
        }

        if ($leiturasPorImagem === []) {
            if ($doTexto !== null) {
                return $doTexto;
            }
            throw new ExtracaoException('Não foi possível ler texto do PDF.');
        }

        // Frente, verso e legenda/MRZ são imagens diferentes: cada leitura
        // completa junta a mesma variação de OCR de todas as imagens.
        $textos = [];
        $variacoes = max(array_map('count', $leiturasPorImagem));
        for ($i = 0; $i < $variacoes; $i++) {
            $partes = [];
            foreach ($leiturasPorImagem as $leituras) {
                $partes[] = $leituras[min($i, \count($leituras) - 1)];
            }
            $textos[] = implode("\n\n", $partes);
        }

        $cnh = $this->combinar($textos);
        if ($doTexto !== null && self::pontuacao($doTexto) > self::pontuacao($cnh)) {
            return $doTexto;
        }

        return $cnh;
    }

    private function lerImagem(string $caminho): CnhData
    {
        $textos = $this->ocrImagem($caminho, true);
        if ($textos === []) {
            throw new ExtracaoException('O OCR não reconheceu texto na imagem.');
        }

        return $this->combinar($textos);
    }

    /**
     * Roda o OCR na imagem e devolve as leituras (uma por configuração do
     * motor). Com $girar, testa rotações até achar a orientação que gera
     * campos válidos.
     *
     * @return list<string>
     */
    private function ocrImagem(string $caminho, bool $girar): array
    {
        $usarGd = $this->preProcessador->disponivel();
        $rotacoes = $girar && $usarGd ? [0, 90, 270, 180] : [0];

        $melhores = [];
        $melhorPontos = -1.0;
        foreach ($rotacoes as $rotacao) {
            $preparada = $usarGd ? $this->preProcessador->preparar($caminho, $rotacao) : $caminho;
            try {
                $textos = array_values(array_filter(
                    $this->ocr->reconhecer($preparada),
                    static fn (string $t): bool => trim($t) !== ''
                ));
            } finally {
                if ($preparada !== $caminho) {
                    ArquivoTemporario::remover($preparada);
                }
            }

            $pontos = -1.0;
            $completude = 0.0;
            foreach ($textos as $texto) {
                $cnh = $this->parser->parse($texto);
                $pontos = max($pontos, self::pontuacao($cnh));
                $completude = max($completude, $cnh->completude());
            }
            if ($pontos > $melhorPontos) {
                [$melhores, $melhorPontos] = [$textos, $pontos];
            }
            if ($completude >= self::COMPLETUDE_MINIMA) {
                break; // orientação correta encontrada
            }
        }

        return $melhores;
    }

    /**
     * Interpreta cada leitura e junta os resultados por votação campo a campo
     * (cada modo do OCR acerta coisas diferentes).
     *
     * @param list<string> $textos
     */
    private function combinar(array $textos): CnhData
    {
        $resultados = array_map(fn (string $t): CnhData => $this->parser->parse($t), $textos);
        usort($resultados, static fn (CnhData $a, CnhData $b): int => self::pontuacao($b) <=> self::pontuacao($a));

        $base = CnhData::votar($resultados);
        $this->parser->revalidar($base);
        $base->origem = 'ocr';
        $base->textoBruto = implode("\n\n----- outra leitura do OCR -----\n\n", $textos);

        return $base;
    }

    private static function pontuacao(CnhData $cnh): float
    {
        $pontos = $cnh->completude();
        if ($cnh->cpf !== null && Cpf::valido($cnh->cpf)) {
            $pontos += 0.2;
        }
        if ($cnh->numeroRegistro !== null && RegistroCnh::valido($cnh->numeroRegistro)) {
            $pontos += 0.2;
        }

        return $pontos;
    }

    private static function tipoArquivo(string $caminho): string
    {
        if (\function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $tipo = $finfo !== false ? finfo_file($finfo, $caminho) : false;
            if (\is_string($tipo) && $tipo !== 'application/octet-stream') {
                return $tipo;
            }
        }

        $inicio = (string) file_get_contents($caminho, false, null, 0, 12);

        return match (true) {
            str_starts_with($inicio, '%PDF') => 'application/pdf',
            str_starts_with($inicio, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($inicio, "\x89PNG") => 'image/png',
            str_starts_with($inicio, 'RIFF') && substr($inicio, 8, 4) === 'WEBP' => 'image/webp',
            default => 'application/octet-stream',
        };
    }
}
