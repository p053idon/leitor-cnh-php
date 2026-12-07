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
     * Configuração por variáveis de ambiente:
     *   CNH_OCR=tesseract (padrão) | google
     *   GOOGLE_VISION_API_KEY=...      (quando CNH_OCR=google)
     *   TESSERACT_BIN=/usr/bin/tesseract
     */
    public static function criarPadrao(): self
    {
        $motor = strtolower((string) (getenv('CNH_OCR') ?: 'tesseract'));
        if ($motor === 'google') {
            $chave = (string) getenv('GOOGLE_VISION_API_KEY');
            if ($chave === '') {
                throw new \InvalidArgumentException('Defina GOOGLE_VISION_API_KEY para usar CNH_OCR=google.');
            }

            return new self(new GoogleVisionOcr($chave));
        }

        return new self(new TesseractOcr((string) (getenv('TESSERACT_BIN') ?: 'tesseract')));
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
        $melhor = null;

        $texto = '';
        try {
            $texto = $this->pdf->texto($caminho);
        } catch (ExtracaoException) {
            // PDF sem texto extraível: segue para o OCR.
        }

        if (preg_match_all('/[A-Za-z]/', $texto) >= 40) {
            $melhor = $this->parser->parse($texto);
            $melhor->origem = 'pdf_texto';
            if ($melhor->completude() >= self::COMPLETUDE_MINIMA) {
                return $melhor;
            }
        }

        // PDF escaneado (ou texto insuficiente): OCR de cada página.
        $paginas = $this->pdf->paginasComoImagens($caminho);
        try {
            $textos = [];
            foreach ($paginas['imagens'] as $imagem) {
                [$textoPagina] = $this->melhorLeituraImagem($imagem);
                if ($textoPagina !== null) {
                    $textos[] = $textoPagina;
                }
            }
        } finally {
            ArquivoTemporario::remover($paginas['pasta']);
        }

        if ($textos !== []) {
            // Frente e verso podem estar em páginas diferentes: interpreta tudo junto.
            $porOcr = $this->parser->parse(implode("\n\n", $textos));
            $porOcr->origem = 'ocr';
            if ($melhor === null || self::pontuacao($porOcr) > self::pontuacao($melhor)) {
                $melhor = $porOcr;
            }
        }

        if ($melhor === null) {
            throw new ExtracaoException('Não foi possível ler texto do PDF.');
        }

        return $melhor;
    }

    private function lerImagem(string $caminho): CnhData
    {
        [$texto, $cnh] = $this->melhorLeituraImagem($caminho);
        if ($cnh === null || $texto === null) {
            throw new ExtracaoException('O OCR não reconheceu texto na imagem.');
        }
        $cnh->origem = 'ocr';

        return $cnh;
    }

    /**
     * Roda o OCR (com variações de configuração e rotação) e fica com a
     * leitura que gerou mais campos válidos.
     *
     * @return array{0: ?string, 1: ?CnhData}
     */
    private function melhorLeituraImagem(string $caminho): array
    {
        $melhorTexto = null;
        $melhorCnh = null;
        $melhorPontos = -1.0;

        $rotacoes = $this->preProcessador->disponivel() ? [0, 90, 270, 180] : [0];
        foreach ($rotacoes as $rotacao) {
            $preparada = $this->preProcessador->disponivel()
                ? $this->preProcessador->preparar($caminho, $rotacao)
                : $caminho;

            try {
                foreach ($this->ocr->reconhecer($preparada) as $texto) {
                    $cnh = $this->parser->parse($texto);
                    $pontos = self::pontuacao($cnh);
                    if ($pontos > $melhorPontos) {
                        [$melhorTexto, $melhorCnh, $melhorPontos] = [$texto, $cnh, $pontos];
                    }
                }
            } finally {
                if ($preparada !== $caminho) {
                    ArquivoTemporario::remover($preparada);
                }
            }

            if ($melhorCnh !== null && $melhorCnh->completude() >= self::COMPLETUDE_MINIMA) {
                break; // orientação correta encontrada
            }
        }

        return [$melhorTexto, $melhorCnh];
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
