# Leitor de CNH (PHP)

Extrai os dados da Carteira Nacional de Habilitação para preencher automaticamente
um formulário de cadastro. Aceita:

- **PDF com texto** (gerado por sistema): o texto é lido direto do PDF, sem OCR — rápido e exato;
- **CNH-e oficial** (PDF exportado da Carteira Digital de Trânsito): nesse PDF a camada de texto só tem o cabeçalho e o aviso do Serpro;
  a CNH em si (frente, verso e legenda/MRZ) são imagens embutidas, que o leitor extrai na resolução original e passa pelo OCR;
- **PDF escaneado** (só imagem): as imagens/páginas passam por OCR;
- **Foto da CNH** (JPG, PNG, WEBP): OCR com correção de orientação (EXIF e tentativas de 90°/180°/270°), ampliação e contraste.

Funciona com o **modelo antigo (2017, verde)** e o **modelo novo (2022)**, inclusive lendo a MRZ do verso.

## Requisitos

- PHP 8.1+ (extensões `mbstring`, `json`; recomendadas `gd`, `exif`, `intl`, `fileinfo`, `curl`)
- `poppler-utils` (pdftotext/pdftoppm) para PDFs
- `tesseract-ocr` + `tesseract-ocr-por` para fotos (ou Google Cloud Vision, ver abaixo)

```bash
sudo apt-get install poppler-utils tesseract-ocr tesseract-ocr-por php-gd php-intl php-mbstring php-xml
```

```bash
composer install
```

## Uso no código

```php
use LeitorCnh\LeitorCnh;

$leitor = LeitorCnh::criarPadrao();

// Arquivo em disco
$cnh = $leitor->ler('/caminho/cnh.pdf');

// Ou direto de um upload ($_FILES)
$cnh = $leitor->lerUpload($_FILES['cnh']);

$cnh->nome;            // "JOAO CARLOS DA SILVA PEREIRA"
$cnh->cpf;             // "529.982.247-25"
$cnh->dataNascimento;  // "1985-03-15"  (datas sempre AAAA-MM-DD)
$cnh->avisos;          // itens que o operador deve conferir
$cnh->toArray();       // array pronto para JSON / preencher o formulário
```

### Campos devolvidos (`toArray()`)

| Chave | Exemplo |
|---|---|
| `nome` | JOAO CARLOS DA SILVA PEREIRA |
| `cpf` | 529.982.247-25 |
| `data_nascimento` | 1985-03-15 |
| `local_nascimento`, `uf_nascimento` | BELO HORIZONTE, MG (modelo 2022) |
| `nacionalidade` | BRASILEIRO(A) |
| `rg_numero`, `rg_orgao_emissor`, `rg_uf` | 12.345.678-9, SSP, SP |
| `nome_pai`, `nome_mae` | |
| `cnh_numero_registro` | 01234567807 |
| `cnh_categoria` | AB |
| `cnh_permissao`, `cnh_acc` | |
| `cnh_data_primeira_habilitacao`, `cnh_data_emissao`, `cnh_data_validade` | 2005-05-10 … |
| `cnh_observacoes` | EAR |
| `cnh_local_emissao`, `cnh_uf_emissao` | SAO PAULO, SP |
| `cnh_modelo` | 2017 ou 2022 |
| `origem` | `pdf_texto` ou `ocr` |
| `completude` | 0 a 1 — fração dos 10 campos principais encontrados |
| `avisos` | ex.: "CPF com dígito verificador inválido…", "CNH vencida." |

Campos não encontrados vêm como `null`. Nomes saem em maiúsculas e sem acento, como impressos na CNH.

## Integração com o formulário

- `public/api/ler-cnh.php` — endpoint `POST` (multipart, campo `cnh`) que devolve `{"ok": true, "dados": {...}}`.
- `public/index.php` — exemplo de formulário: ao escolher o arquivo, chama a API e preenche os campos
  marcados com `data-cnh="<chave>"`. No formulário existente basta adicionar esse atributo aos inputs
  e copiar o trecho `<script>`.

Para testar localmente:

```bash
php -S localhost:8000 -t public
```

Antes de publicar, proteja o endpoint com a autenticação/CSRF do sistema e ajuste `upload_max_filesize`/`post_max_size` (o leitor aceita até 15 MB por padrão).

## Linha de comando

```bash
bin/ler-cnh caminho/da/cnh.jpg
```

Use `--texto` para incluir o texto bruto extraído (útil para depurar leituras ruins).

## Motor de OCR

Configurado por variáveis de ambiente em `LeitorCnh::criarPadrao()`, todas opcionais:

| Variável | Valor |
|---|---|
| `GOOGLE_VISION_ACTIVE` | `true` usa o Google Cloud Vision; `false` (padrão) usa o Tesseract, local e gratuito. Aceita também `1`/`0`, `sim`/`nao`, `on`/`off` e o nome em minúsculas (`google_vision_active`) |
| `GOOGLE_VISION_API_KEY` | chave da Cloud Vision API; obrigatória quando `GOOGLE_VISION_ACTIVE=true` |
| `TESSERACT_BIN` | caminho do executável, se não estiver no PATH |

```bash
GOOGLE_VISION_ACTIVE=true GOOGLE_VISION_API_KEY=sua_chave php bin/ler-cnh foto.jpg
```

Com `GOOGLE_VISION_ACTIVE=true` e sem a chave, ou com um valor que não seja verdadeiro/falso, o leitor falha logo
na criação, com uma mensagem dizendo o que falta. Isso evita cair no Tesseract sem perceber.

Para obter a chave: no console do Google Cloud, crie um projeto, ative o faturamento e a **Cloud Vision API**, e
crie uma chave em *APIs e serviços → Credenciais*. Restrinja a chave à Cloud Vision API (e, se possível, ao IP do
servidor). Não coloque a chave no código nem no repositório: defina a variável no ambiente do servidor.

O Tesseract vai bem com fotos nítidas e bem enquadradas. Para fotos de celular com reflexo, sombra ou
perspectiva, o Google Vision é bem mais preciso — mas a imagem da CNH sai do seu servidor; avalie isso à luz da LGPD.
Outro motor pode ser plugado implementando `LeitorCnh\Ocr\OcrEngine` e passando ao construtor de `LeitorCnh`.

## Como funciona

1. **Extração de texto** — `pdftotext -layout` para PDFs (preserva as colunas); OCR para fotos e para as imagens
   embutidas no PDF (`pdfimages`), ou para a página renderizada (`pdftoppm`) quando não há imagens.
   No OCR, a imagem é tratada (escala de cinza, contraste, ampliação), lida com 3 modos de segmentação do Tesseract
   e, se a leitura vier fraca, girada. Cada modo acerta campos diferentes, então os resultados são combinados
   **por votação campo a campo**: vence o valor em que mais leituras concordam.
2. **Interpretação** (`src/Parser/CnhParser.php`), do mais para o menos confiável:
   - descarta a legenda trilíngue da CNH-e ("Nome e Sobrenome / Name and Surname / Nombre y Apellidos…") e as linhas da MRZ;
   - rótulo + coluna: localiza `NOME`, `CPF`, `VALIDADE`… e lê o valor que está logo abaixo, na mesma coluna (`Grade.php`);
   - padrões validados: CPF e nº de registro com dígito verificador, datas reais;
   - MRZ do verso (modelo 2022) para nome, nascimento e validade;
   - ordem cronológica das datas quando o rótulo não foi lido (gera aviso).
3. **Validação** — dígitos verificadores, CNH vencida, datas incoerentes e campos ausentes viram `avisos`.

O resultado é para **pré-preencher** o cadastro: mantenha o operador/usuário conferindo os dados antes de salvar.

## Testes

```bash
composer test
```

Os testes usam apenas CNHs **fictícias**: as de `tests/fixtures/` e PDFs/imagens gerados na hora a partir delas
(`tests/Support/GeradorCnhFicticia.php`). Os testes de integração são pulados se poppler/tesseract não estiverem
instalados. Para melhorar a precisão com documentos reais, rode `bin/ler-cnh --texto` em amostras e acrescente o
texto (anonimizado) como novas fixtures.
