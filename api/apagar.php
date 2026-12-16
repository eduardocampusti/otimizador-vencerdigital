<?php
// Desligar a contagem: { "codigo": "<uuid v4>" } apaga todas as linhas desse código.
declare(strict_types=1);
require __DIR__ . '/_base.php';
$d = ler_envio(['codigo']);
[$status, $corpo] = apagar_codigo(banco(), $d);
responder($status, $corpo);
