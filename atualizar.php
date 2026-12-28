<?php
// Troca o index.html pelo da main do GitHub. Não aceita nenhum parâmetro: quem abrir esta página só repete a mesma atualização.
const REPO = 'hkGamesstudios/redline-delivery';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

function sair(int $codigo, string $texto): never { http_response_code($codigo); exit($texto . "\n"); }

function baixar(string $url): string {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FAILONERROR => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'git/2.0 redline']);
    $r = curl_exec($c);
    if ($r === false) sair(502, 'GitHub não respondeu; site mantido.');
    return $r;
}

$trava = fopen(__FILE__, 'r');
if (!flock($trava, LOCK_EX | LOCK_NB)) sair(429, 'Já está atualizando.');

// a lista de branches não tem cache; o endereço raw por branch atrasa até 5 minutos
$refs = baixar('https://github.com/' . REPO . '.git/info/refs?service=git-upload-pack');
if (!preg_match('~([0-9a-f]{40}) refs/heads/main\n~', $refs, $m)) sair(502, 'Branch main não encontrada; site mantido.');
$novo = baixar('https://raw.githubusercontent.com/' . REPO . "/$m[1]/index.html");
if (strlen($novo) < 100000 || !str_ends_with(rtrim($novo), '</html>')) sair(422, 'Arquivo incompleto; site mantido.');

$destino = __DIR__ . '/index.html';
$atual = (string) @file_get_contents($destino);
// a chave do Supabase não pode ir para o GitHub: reaproveita a que já está na página publicada
if (str_contains($novo, '__CHAVE_SUPABASE__')) {
    if (!preg_match('~sb_secret_[\w-]+~', $atual, $chave)) sair(500, 'Chave não encontrada na página atual; site mantido.');
    $novo = str_replace('__CHAVE_SUPABASE__', $chave[0], $novo);
}
if ($novo === $atual) sair(200, 'Já estava atualizado.');
$tmp = "$destino.novo";
if (file_put_contents($tmp, $novo) !== strlen($novo) || !rename($tmp, $destino)) sair(500, 'Falha ao gravar; site mantido.');
sair(200, 'Site atualizado.');
