<?php
// Pix automático (Mercado Pago). POST ?pedido=ID cria o QR Code; GET ?pedido=ID diz quanto já foi pago.
// O valor sai do pedido salvo no banco e o "pago" sai do Mercado Pago: nada disso é aceito de quem chama.
const BANCO = 'https://newredline-e7cdb-default-rtdb.firebaseio.com';
const MP = 'https://api.mercadopago.com/v1/payments';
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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $r = chamar(MP . "/search?external_reference=$pedido&status=approved", $auth);
    responder(200, ['pago' => round(array_sum(array_column($r['results'] ?? [], 'transaction_amount')), 2)]);
}

$o = chamar(BANCO . "/orders/$pedido.json");
$total = round((float) ($o['total'] ?? 0), 2);
if (($o['paymentMethod'] ?? '') !== 'pix' || ($o['status'] ?? '') !== 'pendente' || $total <= 0) responder(409, ['erro' => 'Este pedido não aceita Pix.']);

$p = chamar(MP, [...$auth, 'X-Idempotency-Key: ' . "$pedido-" . round($total * 100)], [
    'transaction_amount' => $total,
    'description' => 'Pedido RedLine Delivery',
    'payment_method_id' => 'pix',
    'external_reference' => $pedido,
    'payer' => ['email' => 'pedidos@redlinedelivery.com.br'], // o cadastro do site não pede e-mail
]);
$qr = $p['point_of_interaction']['transaction_data'] ?? [];
if (empty($qr['qr_code'])) responder(502, ['erro' => 'Pix automático indisponível.']);
responder(200, ['codigo' => $qr['qr_code'], 'imagem' => $qr['qr_code_base64'] ?? '', 'total' => $total]);
