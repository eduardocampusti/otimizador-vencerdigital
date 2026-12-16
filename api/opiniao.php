<?php
// Opinião: { "nota": 1-5, "texto": "...", "contato": "..." (só com Quero resposta), "versao": "2.2.9", "windows": "11" }.
declare(strict_types=1);
require __DIR__ . '/_base.php';
$d = ler_envio(['nota', 'versao', 'windows'], ['texto', 'contato'], 6144);
[$status, $corpo] = registrar_opiniao(banco(), $d);
responder($status, $corpo);
