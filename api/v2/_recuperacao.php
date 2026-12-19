<?php
declare(strict_types=1);
namespace Otz\Feedback;

use PDO;

/**
 * Recuperação segura (Arquitetura 5.7, ajuste 3.2 do Codex na F2A, correções 7 e 8 da auditoria F2A).
 *
 *  1. PRESERVA o original e os arquivos -wal e -shm (cópia byte a byte, retorno do copy conferido, SHA-256).
 *     Nada no lugar original é apagado ou alterado por este código.
 *  2. Tenta SALVAR eventos do próprio original, abrindo uma CÓPIA do trio (o SQLite reaplica o WAL na cópia).
 *  3. Monta um ÍNDICE dos eventos de todas as fontes (salvamento e pastas exportadas) sem carregá-los na
 *     memória: cada linha é conferida ao indexar; o mesmo número com conteúdo diferente interrompe.
 *  4. Confere a corrente a partir do último evento do backup e as REFERÊNCIAS assinadas (correção 7):
 *     referência com o mesmo número do backup precisa ter o mesmo hash do backup; referência mais nova
 *     precisa existir nas fontes com o mesmo hash; o arquivo citado na referência, se estiver nas fontes,
 *     precisa bater com o SHA-256; faltando eventos finais já verificados, interrompe.
 *  5. Reaplica numa cópia do backup, numa transação, em ordem de seq, lendo um evento por vez.
 *  6. Só considera válido depois de: integrity_check, foreign_key_check, corrente da tabela eventos,
 *     contador = último evento, transação final completa, contagens, exclusões, autorizações, legado
 *     encerrado E de conseguir DECIFRAR com as chaves dadas tudo o que é cifrado (conferência da chave,
 *     contatos, respostas da idempotência e o último evento). Chave errada = não validado (correção 7).
 *  7. NÃO substitui o original. Promover é um passo separado, que só aceita um relatório validado.
 */
final class Recuperacao {
    /**
     * @param array $p original, trabalho, backup (arquivo), fontes (pastas de eventos),
     *                 referencias (arquivos referencia-*.json), cifra, relogio, ambiente
     */
    public static function recuperar(array $p): array {
        $r = ['situacao' => 'em_andamento', 'etapas' => []];
        $tr = $p['trabalho'];
        foreach (['preservado', 'salvamento', 'recuperado'] as $d)
            if (!is_dir("$tr/$d") && !mkdir("$tr/$d", 0700, true) && !is_dir("$tr/$d")) return self::parar($r, 'pasta_de_trabalho', ['pasta' => $d]);

        // 1. Preservar
        $pres = [];
        foreach (['', '-wal', '-shm'] as $suf) {
            $o = $p['original'] . $suf;
            if (!is_file($o)) continue;
            $dst = "$tr/preservado/" . basename($o);
            $hOrig = hash_file('sha256', $o);
            if (!copy($o, $dst) || !hash_equals((string)$hOrig, (string)hash_file('sha256', $dst)))
                return self::parar($r, 'preservacao_falhou', ['arquivo' => basename($o)]);
            $pres[basename($o)] = $hOrig;
        }
        $r['etapas']['preservado'] = $pres;

        // 2. Salvamento a partir de uma cópia (só índice; os dados são lidos de novo na reaplicação)
        $indice = []; $erroSalv = null; $salvos = 0; $copiaSalv = null;
        if ($pres) {
            foreach (array_keys($pres) as $n) if (!copy("$tr/preservado/$n", "$tr/salvamento/$n")) return self::parar($r, 'preservacao_falhou', ['arquivo' => $n]);
            $copiaSalv = "$tr/salvamento/" . basename($p['original']);
            try {
                $s = new PDO('sqlite:' . $copiaSalv, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
                $s->exec('PRAGMA busy_timeout = 2000');
                foreach ($s->query('SELECT seq, criado_em, tipo, alvo, chave_versao, hash_anterior, dados, hash FROM eventos ORDER BY seq') as $e) {
                    if (hash_equals(Eventos::calcularHash($e, $e['dados']), $e['hash'])) {
                        $indice[(int)$e['seq']] = ['seq' => (int)$e['seq'], 'hash_anterior' => $e['hash_anterior'], 'hash' => $e['hash'], 'fonte' => 'salvamento'];
                        $salvos++;
                    }
                    unset($e);
                }
                unset($s);
            } catch (\Throwable $t) { $erroSalv = $t->getMessage(); }
        }
        $r['etapas']['salvamento'] = ['eventos_validos' => $salvos, 'erro' => $erroSalv];

        // 3. Índice das fontes exportadas
        foreach ($p['fontes'] as $dir) {
            try { Eventos::indexarPasta($dir, $indice, basename($dir)); }
            catch (ErroFeedback $x) { return self::parar($r, $x->codigo, $x->dados + ['pasta' => basename($dir), 'mensagem' => $x->getMessage()]); }
        }
        ksort($indice);

        // 4. Backup, referências e corrente
        $refMax = null; $refs = [];
        try {
            $man = Backup::verificar($p['backup']);
            foreach ($p['referencias'] as $ra) {
                if (!is_file($ra)) continue;
                $ref = Eventos::lerReferencia($p['cifra'], $ra);
                $refs[] = $ref; $refMax = max($refMax ?? 0, (int)$ref['ultimo_seq']);
            }
        } catch (ErroFeedback $x) { return self::parar($r, $x->codigo, $x->dados + ['mensagem' => $x->getMessage()]); }
        foreach ($refs as $ref) {
            $s = (int)$ref['ultimo_seq'];
            if ($s === (int)$man['ultimo_seq'] && !hash_equals((string)$man['ultimo_hash'], (string)$ref['ultimo_hash']))
                return self::parar($r, 'referencia_nao_confere', ['seq' => $s, 'motivo' => 'mesmo número do backup com hash diferente']);
            if (isset($indice[$s]) && !hash_equals($indice[$s]['hash'], (string)$ref['ultimo_hash']))
                return self::parar($r, 'referencia_nao_confere', ['seq' => $s, 'motivo' => 'hash difere do evento nas fontes']);
            foreach ($p['fontes'] as $dir) {
                $a = $dir . '/' . basename((string)$ref['arquivo']);
                if (is_file($a) && !hash_equals((string)$ref['sha256_arquivo'], (string)hash_file('sha256', $a)))
                    return self::parar($r, 'referencia_nao_confere', ['seq' => $s, 'motivo' => 'arquivo citado na referência foi alterado']);
            }
            if ($s > (int)$man['ultimo_seq'] && !isset($indice[$s])) {
                // tratado abaixo como faltam_eventos_finais pela conferência da corrente
            }
        }
        $aplicar = array_filter($indice, fn($s) => $s > $man['ultimo_seq'], ARRAY_FILTER_USE_KEY);
        $cor = Eventos::conferirCorrente($aplicar, $man['ultimo_seq'] + 1, $man['ultimo_hash'], $refMax);
        $r['etapas']['corrente'] = $cor + ['backup_ultimo_seq' => $man['ultimo_seq'], 'referencia_ultimo_seq' => $refMax, 'eventos_disponiveis' => count($aplicar)];
        if (!$cor['ok']) return self::parar($r, $cor['problema'], $cor);
        $r['completude'] = $refMax === null
            ? 'sem_referencia: não dá para afirmar que nenhum evento confirmado depois da última exportação se perdeu'
            : ($cor['ultimo_seq'] > $refMax
                ? "completo até a referência ($refMax); eventos " . ($refMax + 1) . '–' . $cor['ultimo_seq'] . ' vieram do salvamento e não têm confirmação independente'
                : "completo até a referência ($refMax); eventos confirmados depois da última exportação, se existiram e não foram salvos, não são detectáveis");

        // 5. Reaplicar numa cópia do backup, lendo um evento por vez
        $dest = "$tr/recuperado/" . basename($p['original']);
        if (is_file($dest)) return self::parar($r, 'destino_ja_existe', ['arquivo' => $dest]);
        if (!copy($p['backup'], $dest) || !hash_equals((string)$man['sha256'], (string)hash_file('sha256', $dest)))
            return self::parar($r, 'copia_do_backup_falhou', []);
        $db = Banco::abrir($dest, $p['ambiente']);
        $t0 = hrtime(true);
        $ultimaContagem = null; $ultimoFinal = true;
        $salv = null; $porSeq = null;
        if ($copiaSalv && array_filter($aplicar, fn($x) => $x['fonte'] === 'salvamento')) {
            $salv = new PDO('sqlite:' . $copiaSalv, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            $porSeq = $salv->prepare('SELECT seq, criado_em, tipo, alvo, chave_versao, hash_anterior, dados, hash FROM eventos WHERE seq = ?');
        }
        try {
            $db->transacao(function (Banco $b) use ($aplicar, $p, &$ultimaContagem, &$ultimoFinal, $porSeq) {
                $ins = $b->pdo->prepare('INSERT INTO eventos (seq, criado_em, tipo, alvo, chave_versao, hash_anterior, dados, hash) VALUES (?,?,?,?,?,?,?,?)');
                $cont = $b->pdo->prepare('UPDATE eventos_contador SET ultimo_seq = ?, ultimo_hash = ? WHERE id = 1');
                foreach ($aplicar as $ent) {
                    if ($ent['fonte'] === 'salvamento') {
                        $porSeq->execute([$ent['seq']]); $e = $porSeq->fetch(); $porSeq->closeCursor();
                        if (!$e || !hash_equals($e['hash'], $ent['hash'])) throw new ErroFeedback('evento_mudou', 'Salvamento mudou', ['seq' => $ent['seq']]);
                    } else $e = Eventos::lerDoIndice($ent);
                    $claro = Eventos::decifrar($p['cifra'], $e);
                    foreach ($claro['ops'] as $op) Tx::reaplicar($b, $op);
                    $ins->bindValue(1, (int)$e['seq'], PDO::PARAM_INT); $ins->bindValue(2, $e['criado_em']); $ins->bindValue(3, $e['tipo']); $ins->bindValue(4, $e['alvo']);
                    $ins->bindValue(5, (int)$e['chave_versao'], PDO::PARAM_INT); $ins->bindValue(6, $e['hash_anterior']); $ins->bindValue(7, $e['dados'], PDO::PARAM_LOB); $ins->bindValue(8, $e['hash']);
                    $ins->execute();
                    $cont->execute([(int)$e['seq'], $e['hash']]);
                    $ultimoFinal = (bool)$claro['final'];
                    if ($claro['final']) $ultimaContagem = $claro['contagens'];
                    unset($e, $claro);
                }
            });
        } catch (\Throwable $t) {
            unset($db, $salv, $porSeq);
            return self::parar($r, 'reaplicacao_falhou', ['erro' => $t->getMessage()]);
        }
        unset($porSeq, $salv);
        $r['etapas']['reaplicacao'] = ['eventos' => count($aplicar), 'ms' => round((hrtime(true) - $t0) / 1e6, 1)];
        if (!$ultimoFinal) { unset($db); return self::parar($r, 'transacao_incompleta', ['motivo' => 'o último evento reaplicado é uma parte intermediária']); }

        // 6. Verificações (incluindo decifrar tudo com as chaves dadas)
        $v = self::verificar($db, $ultimaContagem ?? $man['contagens'], $cor, $p['cifra']);
        $r['etapas']['verificacao'] = $v;
        if (!$v['ok']) { unset($db); return self::parar($r, $v['decifragem']['falhas'] > 0 ? 'dados_nao_decifraveis' : 'verificacao_falhou', $v); }
        // fecha limpo (sem WAL pendente) e registra o SHA-256: promover só aceita este arquivo exatamente
        $db->pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
        $db->pdo->exec('PRAGMA journal_mode = DELETE');
        unset($db);
        $r['situacao'] = 'recuperado';
        $r['banco_recuperado'] = $dest;
        $r['sha256_recuperado'] = hash_file('sha256', $dest);
        $r['ultimo_seq'] = $cor['ultimo_seq'];
        $r['ultimo_hash'] = $cor['ultimo_hash'];
        $r['origem_dos_eventos'] = array_count_values(array_column($aplicar, 'fonte'));
        U::gravarDuravel("$tr/recuperacao.json", json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $r;
    }

    public static function verificar(Banco $db, array $contagensEsperadas, array $cor, ?Cifra $cifra = null): array {
        $o = ['integrity_check' => $db->valor('PRAGMA integrity_check'), 'foreign_key_check' => count($db->linhas('PRAGMA foreign_key_check'))];
        $c = $db->linha('SELECT ultimo_seq, ultimo_hash FROM eventos_contador WHERE id = 1');
        $o['contador'] = ['seq' => (int)$c['ultimo_seq'], 'ok' => (int)$c['ultimo_seq'] === $cor['ultimo_seq'] && hash_equals($c['ultimo_hash'], $cor['ultimo_hash'])];
        // corrente da própria tabela eventos, em fluxo
        $ant = null; $okCor = true; $ult = null;
        foreach ($db->pdo->query('SELECT seq, criado_em, tipo, alvo, chave_versao, hash_anterior, dados, hash FROM eventos ORDER BY seq') as $e) {
            if ($ant !== null && ((int)$e['seq'] !== $ant['seq'] + 1 || !hash_equals($ant['hash'], $e['hash_anterior']))) $okCor = false;
            if (!hash_equals(Eventos::calcularHash($e, $e['dados']), $e['hash'])) $okCor = false;
            $ant = ['seq' => (int)$e['seq'], 'hash' => $e['hash']]; $ult = $e;
        }
        $o['corrente_tabela'] = $okCor && ($ant === null || $ant['seq'] === (int)$c['ultimo_seq']);
        $o['contagens'] = ['esperado' => $contagensEsperadas, 'obtido' => $db->contagens()];
        $o['contagens_ok'] = $o['contagens']['esperado'] == $o['contagens']['obtido'];
        $o['exclusoes_ressuscitadas'] = (int)$db->valor("SELECT COUNT(*) FROM exclusoes x JOIN feedbacks f ON f.publico_id = x.alvo_publico_id WHERE x.tipo = 'feedback'");
        $o['ativas_sem_autorizacao'] = (int)$db->valor("SELECT COUNT(*) FROM feedbacks f WHERE f.estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta')
            AND NOT EXISTS (SELECT 1 FROM autorizacoes a JOIN usuarios u ON u.publico_id = a.usuario_publico_id WHERE a.feedback_id = f.id AND u.id = f.usuario_id AND a.revogada_em IS NULL)");
        $o['legado_encerrado_presente'] = (int)$db->valor("SELECT COUNT(*) FROM legado_registro r JOIN feedbacks f ON f.legado_chave = (r.origem || '|' || r.legado_id || '|' || r.legado_criado_em) WHERE r.estado <> 'importado'");
        $o['decifragem'] = $cifra ? self::conferirDecifragem($db, $cifra, $ult) : ['conferido' => false, 'falhas' => 0];
        $o['ok'] = $o['integrity_check'] === 'ok' && $o['foreign_key_check'] === 0 && $o['contador']['ok'] && $o['corrente_tabela']
            && $o['contagens_ok'] && $o['exclusoes_ressuscitadas'] === 0 && $o['ativas_sem_autorizacao'] === 0 && $o['legado_encerrado_presente'] === 0
            && ($cifra === null || ($o['decifragem']['conferido'] && $o['decifragem']['falhas'] === 0));
        return $o;
    }

    /** Tenta decifrar a conferência da chave, todos os contatos, todas as respostas guardadas e o último evento. */
    public static function conferirDecifragem(Banco $db, Cifra $cifra, ?array $ultimoEvento): array {
        $r = ['conferencia_chave' => false, 'contatos' => 0, 'respostas_idempotencia' => 0, 'ultimo_evento' => null, 'falhas' => 0, 'conferido' => false];
        $tok = $db->valor("SELECT valor FROM config WHERE chave = 'conferencia_chave'");
        if ($tok) { try { $r['conferencia_chave'] = Cifra::conferirToken($cifra, (string)$tok); } catch (\Throwable) { $r['conferencia_chave'] = false; } }
        if (!$r['conferencia_chave']) $r['falhas']++;
        foreach ($db->pdo->query('SELECT f.publico_id, c.cifrado, c.chave_versao FROM contatos c JOIN feedbacks f ON f.id = c.feedback_id') as $l) {
            try { $cifra->decifrar($l['cifrado'], (int)$l['chave_versao'], 'contato|' . $l['publico_id']); $r['contatos']++; } catch (\Throwable) { $r['falhas']++; }
        }
        foreach ($db->pdo->query('SELECT chave_hash, resposta, chave_versao FROM idempotencia') as $l) {
            try { $cifra->decifrar($l['resposta'], (int)$l['chave_versao'], 'idem|' . $l['chave_hash']); $r['respostas_idempotencia']++; } catch (\Throwable) { $r['falhas']++; }
        }
        if ($ultimoEvento) { try { Eventos::decifrar($cifra, $ultimoEvento); $r['ultimo_evento'] = true; } catch (\Throwable) { $r['ultimo_evento'] = false; $r['falhas']++; } }
        $r['conferido'] = true;
        return $r;
    }

    private static function parar(array $r, string $motivo, array $det): array {
        $r['situacao'] = 'interrompido'; $r['motivo'] = $motivo; $r['detalhe'] = $det;
        return $r;
    }

    /**
     * Promoção (correção 7): passo separado e explícito, com diário para retomar depois de uma queda.
     * Só aceita o RELATÓRIO de uma recuperação validada, e só o arquivo exatamente como foi validado (SHA-256).
     * Fases: 1 guardar o trio original (cópia conferida) → 2 copiar o recuperado para um temporário ao lado do
     * original (fsync, SHA-256) → 3 tirar o -wal/-shm antigos do lugar (já guardados) → 4 rename atômico →
     * 5 abrir e conferir. Repetir a chamada depois de uma falha continua da fase registrada; o original
     * guardado nunca é apagado. $falha (testes): 'fase1'..'fase5'.
     */
    public static function promover(array $relatorio, string $original, string $guardarEm, string $ambiente, ?callable $falha = null): array {
        if (($relatorio['situacao'] ?? '') !== 'recuperado' || ($relatorio['etapas']['verificacao']['ok'] ?? false) !== true)
            throw new ErroFeedback('recuperacao_nao_validada', 'Só uma recuperação concluída e validada pode ser promovida');
        $rec = (string)($relatorio['banco_recuperado'] ?? '');
        if (!is_file($rec) || !hash_equals((string)($relatorio['sha256_recuperado'] ?? ''), (string)hash_file('sha256', $rec)))
            throw new ErroFeedback('recuperado_alterado', 'O banco recuperado mudou depois da validação');
        if (!is_dir($guardarEm) && !mkdir($guardarEm, 0700, true) && !is_dir($guardarEm)) throw new ErroFeedback('gravar', 'Não criou a pasta de guarda');
        $diario = "$guardarEm/promocao.json";
        $d = is_file($diario) ? json_decode((string)file_get_contents($diario), true) : null;
        if ($d !== null && ($d['sha256_recuperado'] ?? '') !== $relatorio['sha256_recuperado']) throw new ErroFeedback('promocao_diferente', 'Já existe outra promoção em andamento nesta pasta');
        $d ??= ['fase' => 0, 'sha256_recuperado' => $relatorio['sha256_recuperado'], 'guardados' => []];
        $salvar = function () use (&$d, $diario) { U::gravarDuravel($diario, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); };
        if ($d['fase'] === 0) $salvar();   // o diário existe desde o início: uma queda em qualquer fase deixa rastro
        $tmp = $original . '.promover-tmp';
        if ($d['fase'] < 1) {
            foreach (['', '-wal', '-shm'] as $s) {
                $o = $original . $s; if (!is_file($o)) continue;
                $g = "$guardarEm/" . basename($o);
                $h = hash_file('sha256', $o);
                if (!copy($o, $g) || !hash_equals((string)$h, (string)hash_file('sha256', $g))) throw new ErroFeedback('promocao_guarda', 'Cópia do original não confere: ' . basename($o));
                $d['guardados'][basename($o)] = $h;
            }
            if ($falha) $falha('fase1');
            $d['fase'] = 1; $salvar();
        }
        if ($d['fase'] < 2) {
            @unlink($tmp);
            if (!copy($rec, $tmp)) throw new ErroFeedback('promocao_copia', 'Não copiou o recuperado');
            $f = fopen($tmp, 'r+b'); if ($f === false || !fsync($f)) throw new ErroFeedback('promocao_copia', 'fsync falhou'); fclose($f);
            if (!hash_equals($relatorio['sha256_recuperado'], (string)hash_file('sha256', $tmp))) throw new ErroFeedback('promocao_copia', 'Temporário não confere');
            if ($falha) $falha('fase2');
            $d['fase'] = 2; $salvar();
        }
        if ($d['fase'] < 3) {
            foreach (['-wal', '-shm'] as $s) if (is_file($original . $s) && !unlink($original . $s)) throw new ErroFeedback('promocao_wal', "Não tirou $s antigo");
            if ($falha) $falha('fase3');
            $d['fase'] = 3; $salvar();
        }
        if ($d['fase'] < 4) {
            $jaTrocado = !is_file($tmp) && is_file($original) && hash_equals($relatorio['sha256_recuperado'], (string)hash_file('sha256', $original));
            if (!$jaTrocado) {   // (queda logo depois do rename: o original já é o recuperado, exatamente)
                if (!is_file($tmp) || !hash_equals($relatorio['sha256_recuperado'], (string)hash_file('sha256', $tmp))) throw new ErroFeedback('promocao_copia', 'Temporário sumiu ou mudou');
                if (!rename($tmp, $original)) throw new ErroFeedback('promocao_rename', 'rename falhou');
            }
            if ($falha) $falha('fase4');
            $d['fase'] = 4; $salvar();
        }
        $db = Banco::abrir($original, $ambiente);
        $ic = $db->valor('PRAGMA integrity_check');
        $c = $db->linha('SELECT ultimo_seq, ultimo_hash FROM eventos_contador WHERE id = 1');
        unset($db);
        if ($ic !== 'ok' || (int)$c['ultimo_seq'] !== (int)$relatorio['ultimo_seq'] || !hash_equals((string)$relatorio['ultimo_hash'], (string)$c['ultimo_hash']))
            throw new ErroFeedback('promocao_conferencia', 'Banco promovido não confere');
        if ($falha) $falha('fase5');
        $d['fase'] = 5; $d['concluida'] = true; $salvar();
        return ['situacao' => 'promovido', 'guardados' => $d['guardados']];
    }
}
