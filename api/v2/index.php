<?php
declare(strict_types=1);
/**
 * Entrada única da API v2 (F2B). O servidor manda para cá todo pedido em /api/v2/* (ver .htaccess e, na
 * homologação, homologacao/roteador.php). Nenhum outro arquivo desta pasta responde direto.
 */
ini_set('display_errors', '0');
ini_set('log_errors', '0');
require __DIR__ . '/_tudo.php';
use Otz\Feedback\{Api, Configuracao, Pedido, Erros, Log, RelogioSistema};
try {
    $cfg = Configuracao::doAmbiente();
} catch (Throwable) {
    Erros::resposta('erro_interno')->enviar();
    exit;
}
(new Api($cfg))->processar(Pedido::doAmbiente(16384))->enviar();
