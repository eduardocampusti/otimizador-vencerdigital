<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * Limpeza diária (Arquitetura 12.1 e 12.3, ajuste 3.6 do Codex). Cada categoria é uma transação com evento,
 * então uma recuperação também reaplica as remoções. No fim: retenção dos eventos, dos arquivos exportados
 * e dos backups, e o checkpoint do WAL com o RESULTADO conferido.
 */
final class Retencao {
    /**
     * Correção 2 do Codex: em TODAS as categorias, os candidatos são escolhidos DENTRO da transação que apaga
     * (BEGIN IMMEDIATE: nenhuma outra escrita entra entre a escolha e o DELETE), e cada DELETE ainda repete a
     * condição de vencimento. Um item que deixou de estar vencido (avaliação republicada, sessão renovada,
     * atendimento reaberto, credencial prorrogada) nunca é apagado.
     * $falha (testes): chamado como $falha('antes_do_lote', categoria) ANTES de cada transação de lote.
     */
    public static function limpar(Feedback $fb, array $pastas = [], int $tamanhoLote = 500, ?callable $falha = null): array {
        $db = $fb->db; $res = [];
        $lote = function (string $cat, callable $corpo) use ($fb, $db, $falha, $tamanhoLote, &$res) {
            $res[$cat] = 0;
            while (true) {
                if ($falha) $falha('antes_do_lote', $cat);
                [$apagados, $vistos] = $db->escrever('retencao_' . $cat, 'lote', $fb->cifra, $fb->relogio, $corpo);
                $res[$cat] += $apagados;
                if ($vistos < $tamanhoLote) break;
            }
        };

        // F7: a conta continua existindo. A retirada só afeta a avaliação ativa.
        // A seleção e a revogação usam a mesma transação de escrita.
        $lote('inativas', function (Tx $tx) use ($fb, $tamanhoLote) {
            $limite = U::data($fb->relogio->agora()->sub(new \DateInterval('P24M')));
            $rows = $tx->db->linhas("SELECT f.publico_id,f.usuario_id FROM feedbacks f
                JOIN usuarios u ON u.id=f.usuario_id WHERE u.excluido_em IS NULL
                AND u.ultimo_acesso <= ? AND f.tipo='avaliacao'
                AND f.estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta')
                ORDER BY f.id LIMIT " . (int)$tamanhoLote, [$limite]);
            foreach ($rows as $row) $fb->retirarNaTx($tx, $row['publico_id'], (int)$row['usuario_id']);
            return [count($rows), count($rows)];
        });
        // Feedbacks vencidos (legado: registro marcado como expirado antes de apagar)
        $lote('feedbacks', function (Tx $tx) use ($fb, $tamanhoLote) {
            $ids = $tx->db->linhas('SELECT publico_id FROM feedbacks WHERE apagar_em IS NOT NULL AND apagar_em <= ? ORDER BY apagar_em LIMIT ' . $tamanhoLote, [$fb->agora()]);
            $n = 0; foreach ($ids as $l) if ($fb->excluirNaTx($tx, $l['publico_id'], 'prazo', true)) $n++;
            return [$n, count($ids)];
        });
        $simples = [
            'contatos' => ['feedback_id', 'apagar_em <= ?'],
            'revisoes' => ['id', 'apagar_em <= ?'],
            'autorizacoes' => ['id', 'revogada_em IS NOT NULL AND apagar_em IS NOT NULL AND apagar_em <= ?'],
            'auditoria_admin' => ['id', 'apagar_em <= ?'],
            'idempotencia' => ['chave_hash', 'expira_em <= ?'],
            'sessoes' => ['id_hash', 'expira_em <= ?'],
            'credenciais' => ['hash', 'expira_em <= ?'],
            'exclusoes' => ['id', 'apagar_em <= ?'],
        ];
        foreach ($simples as $tab => [$pk, $cond]) {
            $lote($tab, function (Tx $tx) use ($fb, $tab, $pk, $cond, $tamanhoLote) {
                $agora = $fb->agora();
                $rows = $tx->db->linhas("SELECT $pk AS k FROM $tab WHERE $cond LIMIT $tamanhoLote", [$agora]);
                $n = 0; foreach ($rows as $r) if ($tx->del($tab, [$pk => $r['k']], $cond, [$agora])) $n++;
                return [$n, count($rows)];
            });
        }
        // Rascunhos: 24 h depois de terminar ou vencer
        $lote('rascunhos', function (Tx $tx) use ($fb, $tamanhoLote) {
            $lim = U::data($fb->relogio->agora()->sub(new \DateInterval('PT24H')));
            $cond = 'COALESCE(terminado_em, expira_em) <= ?';
            $rows = $tx->db->linhas("SELECT id_hash FROM rascunhos WHERE $cond LIMIT $tamanhoLote", [$lim]);
            $n = 0; foreach ($rows as $r) if ($tx->del('rascunhos', ['id_hash' => $r['id_hash']], $cond, [$lim])) $n++;
            return [$n, count($rows)];
        });

        // Registro de legado encerrado: só sai depois da folga E se a linha já não existe na origem
        // (senão a reconciliação reimportaria uma opinião excluída). Sem o caminho da origem, não sai nada.
        $res['legado_registro_retido'] = 0;
        if (isset($pastas['otimizador']) && is_file($pastas['otimizador'])) {
            $src = Legado::abrirOrigem($pastas['otimizador'], $db->ambiente);
            $existe = $src->prepare('SELECT 1 FROM opinioes WHERE id = ? AND criado_em = ?');
            $retidos = [];
            $lote('legado_registro', function (Tx $tx) use ($fb, $existe, $tamanhoLote, &$retidos) {
                $cond = "manter_ate <= ? AND estado <> 'importado'";
                $rows = $tx->db->linhas("SELECT origem, legado_id, legado_criado_em FROM legado_registro WHERE $cond ORDER BY legado_id LIMIT $tamanhoLote OFFSET " . count($retidos), [$fb->agora()]);
                $n = 0;
                foreach ($rows as $r) {
                    $existe->execute([(int)$r['legado_id'], $r['legado_criado_em']]); $tem = $existe->fetchColumn(); $existe->closeCursor();
                    if ($tem) { $retidos[] = 1; continue; }
                    if ($tx->del('legado_registro', $r, $cond, [$fb->agora()])) $n++;
                }
                return [$n, count($rows)];
            });
            $res['legado_registro_retido'] = count($retidos);
        } else {
            $res['legado_registro'] = 0;
            $res['legado_registro_retido'] = (int)$db->valor("SELECT COUNT(*) FROM legado_registro WHERE manter_ate <= ? AND estado <> 'importado'", [$fb->agora()]);
        }

        // Eventos e arquivos
        $res['eventos'] = Eventos::limpar($db, $fb->relogio);
        if (isset($pastas['eventos'])) $res['arquivos_eventos'] = Eventos::limparArquivos($pastas['eventos'], $fb->relogio);
        if (isset($pastas['backups'])) $res['backups'] = Backup::limpar($pastas['backups'], $fb->relogio);

        $res['checkpoint'] = self::checkpoint($db, $fb->relogio);
        return $res;
    }

    /**
     * wal_checkpoint(TRUNCATE) devolve (busy, páginas no WAL, páginas copiadas). Só é "concluído" com busy = 0
     * e todas as páginas copiadas; senão fica uma pendência para repetir, e NUNCA se declara eliminação física.
     */
    public static function checkpoint(Banco $db, Relogio $relogio, int $esperaMs = 1000): array {
        // TRUNCATE espera leitores pelo busy_timeout; aqui a espera é curta e conhecida, e o resultado é conferido.
        $db->pdo->exec('PRAGMA busy_timeout = ' . $esperaMs);
        try { $r = $db->pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch(\PDO::FETCH_NUM); }
        finally { $db->pdo->exec('PRAGMA busy_timeout = 5000'); }
        [$busy, $log, $cp] = array_map('intval', $r);
        $ok = $busy === 0 && ($log === $cp) ;
        $tamWal = is_file($db->caminho . '-wal') ? filesize($db->caminho . '-wal') : 0;
        $db->transacao(function (Banco $b) use ($ok, $busy, $log, $cp, $relogio) {
            if ($ok) $b->pdo->prepare("UPDATE pendencias SET resolvida_em = ? WHERE tipo = 'checkpoint_bloqueado' AND resolvida_em IS NULL")->execute([U::agora($relogio)]);
            else $b->pdo->prepare('INSERT INTO pendencias (tipo, detalhe, criado_em) VALUES (?,?,?)')
                ->execute(['checkpoint_bloqueado', U::canonico(['busy' => $busy, 'log' => $log, 'copiadas' => $cp]), U::agora($relogio)]);
        });
        if ($ok) $db->pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll(); // tira do WAL a própria anotação da pendência
        return ['concluido' => $ok, 'busy' => $busy, 'paginas_wal' => $log, 'paginas_copiadas' => $cp, 'bytes_wal_depois' => $tamWal,
            'eliminacao_fisica' => $ok ? 'concluída (secure_delete + WAL truncado)' : 'NÃO concluída: há leitor ativo; repetir'];
    }
}
