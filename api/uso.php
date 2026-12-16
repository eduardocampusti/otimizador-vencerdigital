<?php
// Contagem anônima de uso: { "codigo": "<uuid v4>", "versao": "2.2.9", "windows": "11" }, no máximo uma linha por código por dia.
declare(strict_types=1);
require __DIR__ . '/_base.php';
$d = ler_envio(['codigo', 'versao', 'windows']);
[$status, $corpo] = registrar_uso(banco(), $d);
responder($status, $corpo);
