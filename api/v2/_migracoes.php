<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * Executor de migrações (Arquitetura 5.6): manutenção ligada, trava de arquivo, backup verificado antes,
 * uma transação por migração, versão gravada na mesma transação, verificação de integridade no fim.
 * Rodar de novo é seguro: migração aplicada não roda outra vez; migração que falhou não deixa nada.
 */
final class Migracoes {
    /** @param array $ctx cifra, relogio, otimizador (caminho), dados (pasta), backups (pasta), falha?, forcar_0003? */
    public static function aplicar(string $caminhoFeedback, string $ambiente, array $ctx, ?int $ate = null): array {
        $dados = $ctx['dados'];
        if (!is_dir($dados)) mkdir($dados, 0700, true);
        // [F3] correção F: antes de qualquer coisa (manutenção, backup), confere SÓ LENDO o esquema do banco existente.
        // A 0001 revisada só é aplicada direto em banco NOVO (arquivo inexistente ou sem tabelas).
        if (is_file($caminhoFeedback) && filesize($caminhoFeedback) > 0) {
            $ro = new \PDO('sqlite:' . $caminhoFeedback, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY]);
            $esq = Banco::detectarEsquema($ro); $ro = null;
            if ($esq !== 'vazio' && $esq !== Banco::REVISAO_ESQUEMA) return ['situacao' => 'recusado', 'motivo' => 'esquema_incompativel', 'detectado' => $esq];
        }
        $trava = fopen("$dados/migracao.lock", 'c');
        if (!flock($trava, LOCK_EX | LOCK_NB)) return ['situacao' => 'ocupado'];
        $manut = "$dados/MANUTENCAO";
        touch($manut);
        $feitas = [];
        try {
            $novo = !is_file($caminhoFeedback);
            $db = Banco::abrir($caminhoFeedback, $ambiente, true);
            if (!$novo && $db->versaoEsquema() > 0) $feitas['backup_antes'] = Backup::fazer($db, $ctx['backups'], $ctx['relogio'], 'pre-migracao');
            foreach (self::lista() as $arq) {
                $m = require $arq;
                if ($ate !== null && $m['versao'] > $ate) break;
                if ($m['versao'] <= $db->versaoEsquema()) continue;
                if (isset($m['pronta']) && ($motivo = ($m['pronta'])($db, $ctx)) !== null) { $feitas['aguardando'] = [$m['versao'] => $motivo]; break; }
                $feitas[$m['versao']] = self::uma($db, $m, $ambiente, $ctx);
                if ($m['versao'] === 1) $db = Banco::abrir($caminhoFeedback, $ambiente); // reabre com a conferência do ambiente
            }
            $ic = $db->valor('PRAGMA integrity_check');
            $fk = $db->linhas('PRAGMA foreign_key_check');
            if ($ic !== 'ok' || $fk) throw new ErroFeedback('integridade', 'Banco inconsistente depois da migração', ['integrity' => $ic, 'fk' => $fk]);
            unlink($manut);
            return ['situacao' => 'ok', 'versao' => $db->versaoEsquema(), 'feitas' => $feitas];
        } finally {
            flock($trava, LOCK_UN); fclose($trava);   // MANUTENCAO fica se houve erro
        }
    }

    public static function lista(): array { $l = glob(__DIR__ . '/migracoes/[0-9][0-9][0-9][0-9]-*.php') ?: []; sort($l); return $l; }

    private static function uma(Banco $db, array $m, string $ambiente, array $ctx): array {
        $agora = U::agora($ctx['relogio']);
        if ($m['versao'] === 1) {
            return $db->transacao(function (Banco $b) use ($m, $ambiente, $agora, $ctx) {
                $b->pdo->exec($m['sql']);
                $b->pdo->prepare('INSERT INTO config (chave, valor) VALUES (?,?),(?,?),(?,?),(?,?),(?,?),(?,?)')
                    ->execute(['ambiente', $ambiente, 'revisao_publica', '0', Feedback::TERMO, 'v1',
                        'cursor_mudancas', '0', 'conferencia_chave', Cifra::criarToken($ctx['cifra']), 'esquema_revisao', Banco::REVISAO_ESQUEMA]);
                $b->pdo->prepare('INSERT INTO eventos_contador (id, ultimo_seq, ultimo_hash) VALUES (1, 0, ?)')->execute([Eventos::GENESE]);
                $b->pdo->prepare('INSERT INTO esquema (versao, aplicada_em, descricao) VALUES (?,?,?)')->execute([1, $agora, $m['descricao']]);
                return ['tabelas' => (int)$b->valor("SELECT count(*) FROM sqlite_master WHERE type='table'")];
            });
        }
        $antes = isset($m['antes']) ? ($m['antes'])($db, $ctx) : [];
        $r = $db->escrever('migracao_' . str_pad((string)$m['versao'], 4, '0', STR_PAD_LEFT), 'esquema', $ctx['cifra'], $ctx['relogio'],
            function (Tx $tx) use ($m, $ctx, $agora) {
                $r = isset($m['aplicar']) ? ($m['aplicar'])($tx, $ctx) : [];
                $tx->ins('esquema', ['versao' => $m['versao'], 'aplicada_em' => $agora, 'descricao' => $m['descricao']]);
                return $r;
            });
        return $antes + (array)$r;
    }
}
