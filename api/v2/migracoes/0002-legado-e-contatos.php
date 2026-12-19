<?php
declare(strict_types=1);
/**
 * Migração 0002: copia as opiniões da 2.2.9 (otimizador.opinioes) para feedback.sqlite, com o contato
 * cifrado e o registro de migração. Uma transação só (atômica); [F2B, correção 8] o evento é gravado em partes
 * de até Banco::$opsPorEvento operações, então a memória não cresce com o número de opiniões. Não altera otimizador.sqlite.
 */
use Otz\Feedback\{Legado, Tx};
return [
    'versao' => 2,
    'descricao' => 'Opiniões legadas e contatos cifrados',
    'aplicar' => function (Tx $tx, array $ctx): array {
        $src = Legado::abrirOrigem($ctx['otimizador'], $tx->db->ambiente);
        $est = Legado::novasEstatisticas();
        $st = $src->query('SELECT id, criado_em, nota, texto, contato, versao, windows FROM opinioes ORDER BY id');
        $lote = [];
        while ($o = $st->fetch()) {
            $lote[] = $o;
            if (count($lote) === 500) { Legado::importarLote($tx, $ctx['cifra'], $ctx['relogio'], $lote, $est); $lote = []; if (!empty($ctx['falha'])) ($ctx['falha'])('meio_da_0002'); }
        }
        if ($lote) Legado::importarLote($tx, $ctx['cifra'], $ctx['relogio'], $lote, $est);
        if ($est['divergencias']) throw new \Otz\Feedback\ErroFeedback('legado_divergente', 'Divergência na migração', $est);
        return $est;
    },
];
