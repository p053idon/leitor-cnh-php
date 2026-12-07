<?php

declare(strict_types=1);

/*
 * Endpoint: POST multipart/form-data com o campo "cnh" (PDF, JPG ou PNG).
 * Resposta JSON:
 *   200 {"ok": true, "dados": {...}}
 *   4xx/5xx {"ok": false, "erro": "mensagem"}
 *
 * Integre com a autenticação/CSRF do sistema de cadastro antes de publicar.
 */

use LeitorCnh\Exception\ArquivoInvalidoException;
use LeitorCnh\LeitorCnh;

require __DIR__ . '/../../vendor/autoload.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function responder(int $status, array $corpo): never
{
    http_response_code($status);
    echo json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    responder(405, ['ok' => false, 'erro' => 'Use POST.']);
}

if (!isset($_FILES['cnh'])) {
    responder(400, ['ok' => false, 'erro' => 'Envie o arquivo no campo "cnh".']);
}

try {
    $cnh = LeitorCnh::criarPadrao()->lerUpload($_FILES['cnh']);
    responder(200, ['ok' => true, 'dados' => $cnh->toArray()]);
} catch (ArquivoInvalidoException $e) {
    responder(422, ['ok' => false, 'erro' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[leitor-cnh] ' . $e->getMessage());
    responder(500, ['ok' => false, 'erro' => 'Não foi possível ler a CNH. Tente uma foto mais nítida ou preencha manualmente.']);
}
