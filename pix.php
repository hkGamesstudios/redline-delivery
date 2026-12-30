<?php
// Pix automático (Mercado Pago). POST ?pedido=ID cria o QR Code; GET ?pedido=ID diz quanto já foi pago e confirma o pedido.
// O valor sai do pedido salvo no banco e o "pago" sai do Mercado Pago: nada disso é aceito de quem chama.
const BANCO = 'https://newredline-e7cdb-default-rtdb.firebaseio.com';
const MP = 'https://api.mercadopago.com/v1/orders';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *'); // o gerenciador abre do computador (file://)

function responder(int $codigo, array $dados): never { http_response_code($codigo); exit(json_encode($dados)); }

function chamar(string $url, array $cabecalhos = [], ?array $corpo = null): array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $cabecalhos]);
    if ($corpo !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($corpo));
    $r = curl_exec($c);
    $codigo = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if ($r === false || $codigo >= 300) {
        error_log("pix.php: HTTP $codigo em " . strtok($url, '?') . ' ' . substr((string) $r, 0, 300));
        responder(502, ['erro' => 'Pix automático indisponível.']);
    }
    return json_decode($r, true) ?? [];
}

// o token fica fora da pasta do site, onde ninguém consegue abrir pela internet
$token = trim((string) @file_get_contents(dirname(__DIR__) . '/mercadopago-token.txt'));
if ($token === '') responder(503, ['erro' => 'Pix automático desligado.']);
$auth = ["Authorization: Bearer $token", 'Content-Type: application/json'];

$pedido = $_GET['pedido'] ?? '';
if (!is_string($pedido) || !preg_match('/^[\w-]{20}$/', $pedido)) responder(400, ['erro' => 'Pedido inválido.']);

$busca = chamar(MP . '?' . http_build_query([
    'begin_date' => gmdate('Y-m-d\TH:i:s\Z', time() - 3 * 86400),
    'end_date' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
    'external_reference' => $pedido,
]), $auth);
// confere a referência de novo para nunca contar o Pix de outro pedido
$cobrancas = array_filter($busca['data'] ?? [], fn($c) => ($c['external_reference'] ?? '') === $pedido);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $pagas = array_filter($cobrancas, fn($c) => $c['status'] === 'processed' && $c['status_detail'] === 'accredited');
    $pago = round(array_sum(array_column($pagas, 'total_amount')), 2);
    if ($pago > 0) {
        $o = chamar(BANCO . "/orders/$pedido.json");
        // confirma aqui para não depender do gerenciador estar aberto
        if (($o['paymentMethod'] ?? '') === 'pix' && ($o['status'] ?? '') === 'pendente' && $pago >= round((float) ($o['total'] ?? INF), 2)) {
            $patch = ['X-HTTP-Method-Override: PATCH', 'Content-Type: application/json'];
            // o banco só deixa marcar como pago depois desta prova, que só este servidor sabe gravar
            chamar(BANCO . "/pix_confirmados/$pedido.json", $patch, ['chave' => trim((string) @file_get_contents(dirname(__DIR__) . '/redline-pix-chave.txt')), 'valor' => $pago]);
            chamar(BANCO . "/orders/$pedido.json", $patch, ['status' => 'pago_confirmado', 'pixPago' => $pago]);
        }
    }
    responder(200, ['pago' => $pago]);
}

$o = chamar(BANCO . "/orders/$pedido.json");
$total = round((float) ($o['total'] ?? 0), 2);
if (($o['paymentMethod'] ?? '') !== 'pix' || ($o['status'] ?? '') !== 'pendente' || $total <= 0) responder(409, ['erro' => 'Este pedido não aceita Pix.']);

// quem reabre a tela recebe o mesmo QR Code, para não pagar duas vezes
$atual = array_filter($cobrancas, fn($c) => in_array($c['status'], ['action_required', 'processed'], true) && (float) $c['total_amount'] === $total);
if ($atual) {
    $p = chamar(MP . '/' . reset($atual)['id'], $auth);
} else {
    $valor = number_format($total, 2, '.', '');
    $p = chamar(MP, [...$auth, 'X-Idempotency-Key: ' . "$pedido-$valor-" . count($cobrancas)], [
        'type' => 'online',
        'processing_mode' => 'automatic',
        'external_reference' => $pedido,
        'total_amount' => $valor,
        'payer' => ['email' => 'pedidos@redlinedelivery.com.br'], // o cadastro do site não pede e-mail
        'transactions' => ['payments' => [['amount' => $valor, 'payment_method' => ['id' => 'pix', 'type' => 'bank_transfer']]]],
    ]);
}
$qr = $p['transactions']['payments'][0]['payment_method'] ?? [];
if (empty($qr['qr_code'])) responder(502, ['erro' => 'Pix automático indisponível.']);
responder(200, ['codigo' => $qr['qr_code'], 'imagem' => $qr['qr_code_base64'] ?? '', 'total' => $total]);
