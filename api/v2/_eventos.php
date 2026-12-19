<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * Caixa de saída transacional (Arquitetura 5.7, ajustada pela auditoria do Codex na F2A).
 *
 * Sequência: NÃO usa AUTOINCREMENT. Um contador próprio (eventos_contador, linha única) é lido e
 * incrementado dentro da mesma transação da alteração. Se a transação for desfeita por qualquer motivo
 * (erro, restrição, gatilho, falha simulada), o contador volta junto: a sequência é contínua por construção.
 * A limpeza de eventos antigos não mexe no contador, que guarda o último número e o último hash.
 *
 * Hash: SHA-256 de "OTZ-EVENTO-1\n" + forma canônica (U::canonico) de TODOS os metadados e do texto
 * cifrado: {v, seq, criado_em, tipo, alvo, chave_versao, hash_anterior, dados(base64)}.
 * O texto cifrado usa como contexto (AAD) os mesmos metadados, então trocar qualquer um invalida os dois.
 */
final class Eventos {
    public const GENESE = '0000000000000000000000000000000000000000000000000000000000000000';
    public const POR_ARQUIVO = 1000;

    public static function meta(array $e): array {
        return ['v' => 1, 'seq' => (int)$e['seq'], 'criado_em' => $e['criado_em'], 'tipo' => $e['tipo'],
                'alvo' => $e['alvo'], 'chave_versao' => (int)$e['chave_versao'], 'hash_anterior' => $e['hash_anterior']];
    }
    public static function aad(array $e): string { return 'evento|' . U::canonico(self::meta($e)); }
    public static function calcularHash(array $e, string $dadosBinarios): string {
        return U::sha256("OTZ-EVENTO-1\n" . U::canonico(self::meta($e) + ['dados' => base64_encode($dadosBinarios)]));
    }

    /**
     * Chamado por Banco::escrever DENTRO da transação. Uma transação grande pode gerar várias PARTES
     * (correção 8): $parte começa em 0 e só a final leva as contagens das tabelas.
     */
    public static function registrar(Banco $db, Cifra $cifra, Relogio $relogio, string $tipo, string $alvo, array $ops, int $parte = 0, bool $final = true): int {
        $c = $db->linha('SELECT ultimo_seq, ultimo_hash FROM eventos_contador WHERE id = 1');
        if ($c === null) throw new ErroFeedback('contador_ausente', 'eventos_contador sem a linha 1');
        $e = ['seq' => (int)$c['ultimo_seq'] + 1, 'criado_em' => U::agora($relogio), 'tipo' => $tipo, 'alvo' => $alvo,
              'chave_versao' => $cifra->versaoAtual(), 'hash_anterior' => $c['ultimo_hash']];
        $claro = U::canonico(['ops' => $ops, 'contagens' => $final ? $db->contagens() : null, 'parte' => $parte, 'final' => $final]);
        [$v2, $blob] = $cifra->cifrar($claro, self::aad($e));   // cifra sempre com versaoAtual()
        unset($claro);
        if ($v2 !== $e['chave_versao']) throw new ErroFeedback('chave_mudou', 'Versão da chave mudou no meio');
        $h = self::calcularHash($e, $blob);
        $st = $db->pdo->prepare('INSERT INTO eventos (seq, criado_em, tipo, alvo, chave_versao, hash_anterior, dados, hash) VALUES (?,?,?,?,?,?,?,?)');
        $st->bindValue(1, $e['seq'], \PDO::PARAM_INT); $st->bindValue(2, $e['criado_em']); $st->bindValue(3, $tipo);
        $st->bindValue(4, $alvo); $st->bindValue(5, $v2, \PDO::PARAM_INT); $st->bindValue(6, $e['hash_anterior']);
        $st->bindValue(7, $blob, \PDO::PARAM_LOB); $st->bindValue(8, $h);
        $st->execute();
        $u = $db->pdo->prepare('UPDATE eventos_contador SET ultimo_seq = ?, ultimo_hash = ? WHERE id = 1 AND ultimo_seq = ?');
        $u->execute([$e['seq'], $h, (int)$c['ultimo_seq']]);
        if ($u->rowCount() !== 1) throw new ErroFeedback('contador_mudou', 'Contador mudou durante a transação');
        return $e['seq'];
    }

    /** Linha exportável (texto canônico) de um evento lido do banco. */
    public static function paraLinha(array $e): string {
        return U::canonico(self::meta($e) + ['dados' => base64_encode($e['dados']), 'hash' => $e['hash']]);
    }

    /** Lê e confere uma linha exportada: o hash precisa bater com os metadados e os dados. */
    public static function deLinha(string $linha): array {
        $j = json_decode($linha, true, 8, JSON_THROW_ON_ERROR);
        foreach (['v', 'seq', 'criado_em', 'tipo', 'alvo', 'chave_versao', 'hash_anterior', 'dados', 'hash'] as $k)
            if (!array_key_exists($k, $j)) throw new ErroFeedback('evento_invalido', "Falta $k");
        $dados = base64_decode($j['dados'], true);
        if ($dados === false) throw new ErroFeedback('evento_invalido', 'dados não é base64');
        $e = $j; $e['dados'] = $dados;
        if (U::canonico(self::meta($e) + ['dados' => $j['dados'], 'hash' => $j['hash']]) !== $linha)
            throw new ErroFeedback('evento_invalido', 'Linha não está na forma canônica', ['seq' => $j['seq']]);
        if (!hash_equals(self::calcularHash($e, $dados), $j['hash']))
            throw new ErroFeedback('evento_adulterado', 'Hash do evento não confere', ['seq' => $j['seq']]);
        return $e;
    }

    /** Conteúdo decifrado: {ops, contagens|null, parte, final}. Eventos da F2A (sem parte/final) contam como finais. */
    public static function decifrar(Cifra $cifra, array $e): array {
        $d = json_decode($cifra->decifrar($e['dados'], (int)$e['chave_versao'], self::aad($e)), true, 512, JSON_THROW_ON_ERROR);
        $d += ['parte' => 0, 'final' => true];
        return $d;
    }

    /**
     * Confere uma corrente: começa em $seqInicial com $hashAnterior e não pode pular número.
     * Aceita eventos completos (recalcula o hash) ou entradas de índice já conferidas na leitura
     * (só seq, hash_anterior, hash), que é o que a recuperação usa para não carregar tudo na memória.
     * @param array<int,array> $porSeq
     */
    public static function conferirCorrente(array $porSeq, int $seqInicial, string $hashAnterior, ?int $seqMinimoFinal = null): array {
        $s = $seqInicial; $h = $hashAnterior;
        $max = $porSeq ? max(array_keys($porSeq)) : $seqInicial - 1;
        while ($s <= $max) {
            if (!isset($porSeq[$s])) return ['ok' => false, 'problema' => 'lacuna', 'seq' => $s, 'ultimo_seq' => $s - 1, 'ultimo_hash' => $h];
            $e = $porSeq[$s];
            if (!hash_equals($h, $e['hash_anterior'])) return ['ok' => false, 'problema' => 'corrente_quebrada', 'seq' => $s, 'ultimo_seq' => $s - 1, 'ultimo_hash' => $h];
            if (array_key_exists('dados', $e) && !hash_equals(self::calcularHash($e, $e['dados']), $e['hash']))
                return ['ok' => false, 'problema' => 'evento_adulterado', 'seq' => $s, 'ultimo_seq' => $s - 1, 'ultimo_hash' => $h];
            $h = $e['hash']; $s++;
        }
        if ($seqMinimoFinal !== null && $s - 1 < $seqMinimoFinal)
            return ['ok' => false, 'problema' => 'faltam_eventos_finais', 'seq' => $s, 'ultimo_seq' => $s - 1, 'ultimo_hash' => $h, 'esperado_ate' => $seqMinimoFinal];
        return ['ok' => true, 'ultimo_seq' => $s - 1, 'ultimo_hash' => $h];
    }

    public static function nomeArquivo(int $de, int $ate): string { return sprintf('eventos-%012d-%012d.jsonl', $de, $ate); }

    /** Limite de bytes por arquivo exportado (além do limite de POR_ARQUIVO eventos). */
    public static int $bytesPorArquivo = 8 * 1024 * 1024;

    /**
     * Exporta eventos ainda não exportados (correção 3 do Codex):
     *  - SERIALIZADA por destino: trava de arquivo exclusiva; duas exportações nunca correm juntas;
     *  - em FLUXO: lê um evento por vez e grava direto no temporário (memória limitada, correção 8);
     *  - ordem: arquivo (fsync, rename, releitura do SHA-256) → REFERÊNCIA assinada → CHECKPOINT;
     *  - a referência nunca volta (uma gravação atrasada não substitui uma mais nova);
     *  - o checkpoint só avança por UPDATE condicional (WHERE ultimo_seq = o lido) e um gatilho impede que volte;
     *  - interrupção entre a referência e o checkpoint: na próxima exportação o checkpoint é SANADO a partir
     *    da referência, depois de conferir que o arquivo citado nela existe e bate com o SHA-256.
     * $falha (testes): 'meio_da_gravacao', 'antes_do_rename', 'antes_da_referencia', 'antes_do_checkpoint'.
     */
    public static function exportar(Banco $db, Cifra $cifra, Relogio $relogio, string $destino, string $dir, string $dirReferencia, ?callable $falha = null): array {
        if (!preg_match('/^[a-z0-9_]{1,40}$/', $destino)) throw new ErroFeedback('destino_invalido', $destino);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new ErroFeedback('gravar', "Não criou $dir");
        if (!is_dir($dirReferencia) && !mkdir($dirReferencia, 0700, true) && !is_dir($dirReferencia)) throw new ErroFeedback('gravar', "Não criou $dirReferencia");
        $trava = fopen("$dirReferencia/.exportacao-$destino.lock", 'c');
        if ($trava === false || !flock($trava, LOCK_EX)) throw new ErroFeedback('ocupado', 'Trava da exportação indisponível');
        try {
            $sanado = self::sanarCheckpoint($db, $cifra, $relogio, $destino, $dir, $dirReferencia);
            $arquivos = 0; $eventos = 0;
            while (($r = self::exportarUmArquivo($db, $cifra, $relogio, $destino, $dir, $dirReferencia, $falha)) !== null) { $arquivos++; $eventos += $r; }
            return ['arquivos' => $arquivos, 'eventos' => $eventos] + ($sanado ? ['checkpoint_sanado' => $sanado] : []);
        } finally { flock($trava, LOCK_UN); fclose($trava); }
    }

    private static function lerCheckpoint(Banco $db, string $destino): ?array {
        return $db->linha('SELECT ultimo_seq, ultimo_hash, arquivo, sha256_arquivo FROM exportacao WHERE destino = ?', [$destino]);
    }

    /** Avança o checkpoint só a partir do valor lido (compare-and-set). Nunca volta. */
    private static function avancarCheckpoint(Banco $db, string $destino, ?array $lido, int $seq, string $hash, string $arquivo, string $sha, string $agora): void {
        $db->transacao(function (Banco $b) use ($destino, $lido, $seq, $hash, $arquivo, $sha, $agora) {
            if ($lido === null) {
                $st = $b->pdo->prepare('INSERT INTO exportacao (destino, ultimo_seq, ultimo_hash, arquivo, sha256_arquivo, confirmado_em) VALUES (?,?,?,?,?,?) ON CONFLICT(destino) DO NOTHING');
                $st->execute([$destino, $seq, $hash, $arquivo, $sha, $agora]);
            } else {
                $st = $b->pdo->prepare('UPDATE exportacao SET ultimo_seq = ?, ultimo_hash = ?, arquivo = ?, sha256_arquivo = ?, confirmado_em = ?
                    WHERE destino = ? AND ultimo_seq = ? AND ultimo_hash = ? AND ? > ultimo_seq');
                $st->execute([$seq, $hash, $arquivo, $sha, $agora, $destino, (int)$lido['ultimo_seq'], $lido['ultimo_hash'], $seq]);
            }
            if ($st->rowCount() !== 1) throw new ErroFeedback('exportacao_concorrente', 'O checkpoint mudou por outra exportação', ['destino' => $destino]);
        });
    }

    /** Referência ficou à frente do checkpoint (queda entre os dois passos): confere o arquivo e avança o checkpoint. */
    private static function sanarCheckpoint(Banco $db, Cifra $cifra, Relogio $relogio, string $destino, string $dir, string $dirRef): ?array {
        $arqRef = "$dirRef/referencia-$destino.json";
        if (!is_file($arqRef)) return null;
        $ref = self::lerReferencia($cifra, $arqRef);
        $cp = self::lerCheckpoint($db, $destino);
        $cpSeq = $cp ? (int)$cp['ultimo_seq'] : 0;
        if ((int)$ref['ultimo_seq'] <= $cpSeq) return null;
        $arq = "$dir/" . basename((string)$ref['arquivo']);
        if (!is_file($arq) || !hash_equals((string)$ref['sha256_arquivo'], (string)hash_file('sha256', $arq)))
            throw new ErroFeedback('referencia_sem_arquivo', 'A referência aponta para um arquivo ausente ou diferente', ['arquivo' => basename($arq)]);
        // a última linha do arquivo precisa ser exatamente o evento da referência
        $ult = null; $f = fopen($arq, 'rb'); while (($l = fgets($f)) !== false) if (trim($l) !== '') $ult = rtrim($l, "\n"); fclose($f);
        $e = self::deLinha((string)$ult);
        if ((int)$e['seq'] !== (int)$ref['ultimo_seq'] || !hash_equals($e['hash'], (string)$ref['ultimo_hash']))
            throw new ErroFeedback('referencia_nao_confere', 'Último evento do arquivo difere da referência');
        self::avancarCheckpoint($db, $destino, $cp, (int)$ref['ultimo_seq'], (string)$ref['ultimo_hash'], basename($arq), (string)$ref['sha256_arquivo'], U::agora($relogio));
        return ['de' => $cpSeq, 'para' => (int)$ref['ultimo_seq']];
    }

    /** Exporta o próximo arquivo. Devolve quantos eventos foram exportados, ou null se não havia nada. */
    private static function exportarUmArquivo(Banco $db, Cifra $cifra, Relogio $relogio, string $destino, string $dir, string $dirRef, ?callable $falha): ?int {
        $cp = self::lerCheckpoint($db, $destino);
        $de = $cp ? (int)$cp['ultimo_seq'] + 1 : self::primeiroSeq($db);
        if ($de === null) return null;
        $esperado = $cp ? $cp['ultimo_hash'] : null;
        $st = $db->pdo->prepare('SELECT seq, criado_em, tipo, alvo, chave_versao, hash_anterior, dados, hash FROM eventos WHERE seq >= ? ORDER BY seq');
        $st->execute([$de]);
        $tmp = null; $f = null; $ctx = hash_init('sha256'); $n = 0; $bytes = 0; $primeiro = null; $ultimo = null;
        try {
            while (($e = $st->fetch(\PDO::FETCH_ASSOC)) !== false) {
                $s = (int)$e['seq'];
                if ($primeiro === null) {
                    if ($s !== $de) {
                        // Só é aceitável se a faixa sumiu pelo limite duro de 30 dias (registrada em pendencias).
                        $pulo = $db->valor("SELECT 1 FROM pendencias WHERE tipo = 'eventos_descartados_sem_exportar'
                            AND CAST(json_extract(detalhe, '$.de') AS INTEGER) <= ? AND CAST(json_extract(detalhe, '$.ate') AS INTEGER) >= ?", [$de, $s - 1]);
                        if (!$pulo) throw new ErroFeedback('lacuna_na_exportacao', "Evento $de não está mais no banco", ['seq' => $de]);
                        $de = $s; $esperado = null;
                    }
                    $esperado ??= $e['hash_anterior'];
                    $primeiro = $s;
                    $tmp = "$dir/." . self::nomeArquivo($de, $de) . '.tmp-' . bin2hex(random_bytes(4));
                    $f = fopen($tmp, 'xb');
                    if ($f === false) throw new ErroFeedback('gravar', 'Não abriu o temporário');
                } elseif ($s !== $ultimo + 1) {
                    throw new ErroFeedback('corrente_no_banco', 'Lacuna no próprio banco', ['seq' => $ultimo + 1]);
                }
                if (!hash_equals($esperado, $e['hash_anterior']) || !hash_equals(self::calcularHash($e, $e['dados']), $e['hash']))
                    throw new ErroFeedback('corrente_no_banco', 'Corrente quebrada no próprio banco', ['seq' => $s]);
                $linha = self::paraLinha($e) . "\n";
                if (fwrite($f, $linha) !== strlen($linha)) throw new ErroFeedback('gravar', 'Gravação incompleta');
                hash_update($ctx, $linha); $bytes += strlen($linha); $n++;
                $esperado = $e['hash']; $ultimo = $s; $ultimoHash = $e['hash'];
                unset($e, $linha);
                if ($n === 1 && $falha) $falha('meio_da_gravacao');
                if ($n >= self::POR_ARQUIVO || $bytes >= self::$bytesPorArquivo) break;
            }
            $st->closeCursor();
            if ($n === 0) return null;
            if (!fflush($f) || !fsync($f)) throw new ErroFeedback('gravar', 'fsync falhou');
            fclose($f); $f = null;
            $sha = hash_final($ctx);
            $nome = self::nomeArquivo($primeiro, $ultimo); $final = "$dir/$nome";
            if ($falha) $falha('antes_do_rename');
            if (is_file($final)) {
                if (!hash_equals($sha, (string)hash_file('sha256', $final))) throw new ErroFeedback('exportacao_divergente', "Arquivo existente difere: $nome");
                unlink($tmp);
            } elseif (!rename($tmp, $final)) throw new ErroFeedback('gravar', "Não renomeou para $nome");
            $tmp = null;
            if (!hash_equals($sha, (string)hash_file('sha256', $final))) throw new ErroFeedback('exportacao_releitura', 'Releitura não confere');
            $agora = U::agora($relogio);
            if ($falha) $falha('antes_da_referencia');
            self::gravarReferencia($cifra, $dirRef, $destino, $ultimo, $ultimoHash, $nome, $sha, $agora);
            if ($falha) $falha('antes_do_checkpoint');
            self::avancarCheckpoint($db, $destino, $cp, $ultimo, $ultimoHash, $nome, $sha, $agora);
            return $n;
        } catch (\Throwable $t) {
            $st->closeCursor();
            if ($f) fclose($f);
            if ($tmp !== null && is_file($tmp)) @unlink($tmp);
            throw $t;
        }
    }

    private static function primeiroSeq(Banco $db): ?int {
        $v = $db->valor('SELECT MIN(seq) FROM eventos');
        return $v === null || $v === false ? null : (int)$v;
    }

    /**
     * Referência independente do último evento exportado e verificado (fora do banco, com MAC).
     * Monotônica: se já existe uma referência válida com número igual ou maior, nada muda (devolve false).
     * Referência existente que não confere (MAC errado) NÃO é sobrescrita em silêncio: erro.
     */
    public static function gravarReferencia(Cifra $cifra, string $dir, string $destino, int $seq, string $hash, string $arquivo, string $sha, string $quando): bool {
        $alvo = "$dir/referencia-$destino.json";
        if (is_file($alvo)) {
            $atual = self::lerReferencia($cifra, $alvo);
            if ((int)$atual['ultimo_seq'] >= $seq) return false;
        }
        $r = ['destino' => $destino, 'ultimo_seq' => $seq, 'ultimo_hash' => $hash, 'arquivo' => $arquivo, 'sha256_arquivo' => $sha, 'confirmado_em' => $quando];
        $r['mac'] = $cifra->macReferencia(U::canonico($r));
        $tmp = "$dir/.referencia-$destino.json." . bin2hex(random_bytes(4));
        U::gravarDuravel($tmp, U::canonico($r));
        if (!rename($tmp, $alvo)) { @unlink($tmp); throw new ErroFeedback('gravar', 'Não renomeou a referência'); }
        return true;
    }

    public static function lerReferencia(Cifra $cifra, string $arquivo): array {
        $txt = file_get_contents($arquivo);
        if ($txt === false) throw new ErroFeedback('referencia_ilegivel', basename($arquivo));
        try { $r = json_decode($txt, true, 4, JSON_THROW_ON_ERROR); } catch (\JsonException) { throw new ErroFeedback('referencia_adulterada', 'Referência não é JSON'); }
        $mac = $r['mac'] ?? ''; unset($r['mac']);
        if (!is_string($mac) || !hash_equals($cifra->macReferencia(U::canonico($r)), $mac)) throw new ErroFeedback('referencia_adulterada', 'MAC da referência não confere');
        return $r;
    }

    /**
     * Índice de uma pasta de exportação SEM carregar os eventos (correção 8): cada linha é conferida
     * (forma canônica e hash) e só ficam seq, hash_anterior, hash, arquivo e posição.
     * Mesmo número com conteúdo diferente = erro. $indice pode já ter entradas de outra fonte.
     */
    public static function indexarPasta(string $dir, array &$indice, string $rotulo): int {
        $n = 0;
        $arqs = glob($dir . '/eventos-*.jsonl') ?: []; sort($arqs);
        foreach ($arqs as $arq) {
            $f = fopen($arq, 'rb');
            while (true) {
                $pos = ftell($f); $l = fgets($f);
                if ($l === false) break;
                $l = rtrim($l, "\n"); if ($l === '') continue;
                $e = self::deLinha($l);
                $s = (int)$e['seq'];
                if (isset($indice[$s])) {
                    if (!hash_equals($indice[$s]['hash'], $e['hash'])) { fclose($f); throw new ErroFeedback('eventos_conflitantes', "Dois eventos $s diferentes", ['seq' => $s]); }
                } else { $indice[$s] = ['seq' => $s, 'hash_anterior' => $e['hash_anterior'], 'hash' => $e['hash'], 'fonte' => $rotulo, 'arquivo' => $arq, 'pos' => $pos]; $n++; }
                unset($e, $l);
            }
            fclose($f);
        }
        return $n;
    }

    /** Lê um evento completo a partir de uma entrada do índice de pasta. */
    public static function lerDoIndice(array $ent): array {
        $f = fopen($ent['arquivo'], 'rb'); fseek($f, $ent['pos']); $l = fgets($f); fclose($f);
        $e = self::deLinha(rtrim((string)$l, "\n"));
        if ((int)$e['seq'] !== $ent['seq'] || !hash_equals($e['hash'], $ent['hash'])) throw new ErroFeedback('evento_mudou', 'Arquivo mudou durante a recuperação', ['seq' => $ent['seq']]);
        return $e;
    }

    /** Todos os eventos de uma pasta (carrega na memória; para pastas pequenas e testes). */
    public static function lerPasta(string $dir): array {
        $ind = []; self::indexarPasta($dir, $ind, basename($dir)); ksort($ind);
        $out = []; foreach ($ind as $s => $ent) $out[$s] = self::lerDoIndice($ent);
        return $out;
    }

    /**
     * Conferência em fluxo da corrente de uma pasta exportada (correção 8), sem carregar tudo:
     * linha a linha, em ordem de arquivo, sem lacuna e com o hash anterior certo.
     */
    public static function conferirPasta(string $dir, ?int $seqInicial = null, ?string $hashAnterior = null): array {
        $arqs = glob($dir . '/eventos-*.jsonl') ?: []; sort($arqs);
        $s = $seqInicial; $h = $hashAnterior; $n = 0;
        foreach ($arqs as $arq) {
            $f = fopen($arq, 'rb');
            while (($l = fgets($f)) !== false) {
                $l = rtrim($l, "\n"); if ($l === '') continue;
                try { $e = self::deLinha($l); } catch (ErroFeedback $x) { fclose($f); return ['ok' => false, 'problema' => $x->codigo, 'seq' => $x->dados['seq'] ?? null, 'eventos' => $n]; }
                if ($s === null) { $s = (int)$e['seq']; $h = $e['hash_anterior']; }
                if ((int)$e['seq'] !== $s) { fclose($f); return ['ok' => false, 'problema' => 'lacuna', 'seq' => $s, 'eventos' => $n]; }
                if (!hash_equals($h, $e['hash_anterior'])) { fclose($f); return ['ok' => false, 'problema' => 'corrente_quebrada', 'seq' => $s, 'eventos' => $n]; }
                $h = $e['hash']; $s++; $n++;
                unset($e, $l);
            }
            fclose($f);
        }
        return ['ok' => true, 'eventos' => $n, 'ultimo_seq' => $s === null ? null : $s - 1, 'ultimo_hash' => $h];
    }

    /**
     * Retenção (Arquitetura 5.7 e 12.1, ajustada na F2A):
     *  - apaga do banco eventos já exportados para o disco local e com mais de $dias dias;
     *  - limite duro: eventos com mais de $diasMaximo dias são apagados MESMO sem exportação, para nenhum dado
     *    pessoal ficar indefinidamente; a faixa descartada fica registrada em pendencias;
     *  - o pacote externo (manual) NÃO segura a retenção: se o Eduardo não baixar, os eventos saem no prazo igual.
     *  - eventos_contador não é tocado (último número e último hash continuam).
     */
    public static function limpar(Banco $db, Relogio $relogio, int $dias = 14, int $diasMaximo = 30): array {
        $corte = U::data($relogio->agora()->sub(new \DateInterval("P{$dias}D")));
        $corteMax = U::data($relogio->agora()->sub(new \DateInterval("P{$diasMaximo}D")));
        return $db->transacao(function (Banco $b) use ($corte, $corteMax, $relogio) {
            // [F3] achado da F3: apaga SÓ um prefixo contínuo da sequência. Se o relógio do servidor voltar (ajuste de
            // hora) ou houver eventos com data anterior a outros mais novos, apagar "por data" abriria um buraco no
            // meio da corrente e a recuperação recusaria o backup. O prefixo termina antes do primeiro evento recente.
            $ateRecente = fn(string $c) => ($x = $b->valor('SELECT MIN(seq) FROM eventos WHERE criado_em >= ?', [$c])) === null ? PHP_INT_MAX : (int)$x - 1;
            // o checkpoint é lido DENTRO da transação (não pode mudar entre a leitura e o DELETE)
            $cp = (int)($b->valor("SELECT ultimo_seq FROM exportacao WHERE destino = 'disco_local'") ?: 0);
            $st = $b->pdo->prepare('DELETE FROM eventos WHERE seq <= ?'); $st->execute([min($cp, $ateRecente($corte))]);
            $normal = $st->rowCount();
            $limiteMax = $ateRecente($corteMax);
            $faixa = $limiteMax === PHP_INT_MAX ? $b->linha('SELECT MIN(seq) AS de, MAX(seq) AS ate, COUNT(*) AS n FROM eventos')
                : $b->linha('SELECT MIN(seq) AS de, MAX(seq) AS ate, COUNT(*) AS n FROM eventos WHERE seq <= ?', [$limiteMax]);
            $forcado = 0;
            if ($faixa && (int)$faixa['n'] > 0 && $b->valor('SELECT 1 FROM eventos WHERE seq <= ? AND criado_em < ? LIMIT 1', [(int)$faixa['ate'], $corteMax])) {
                $b->pdo->prepare('DELETE FROM eventos WHERE seq <= ?')->execute([(int)$faixa['ate']]);
                $forcado = (int)$faixa['n'];
                $b->pdo->prepare('INSERT INTO pendencias (tipo, detalhe, criado_em) VALUES (?,?,?)')
                    ->execute(['eventos_descartados_sem_exportar', U::canonico(['de' => (int)$faixa['de'], 'ate' => (int)$faixa['ate']]), U::agora($relogio)]);
            }
            return ['apagados' => $normal, 'apagados_sem_exportar' => $forcado];
        });
    }

    /** Apaga arquivos exportados cujo último evento tem mais de $dias dias. */
    public static function limparArquivos(string $dir, Relogio $relogio, int $dias = 14): int {
        $corte = U::data($relogio->agora()->sub(new \DateInterval("P{$dias}D"))); $n = 0;
        foreach (glob($dir . '/eventos-*.jsonl') ?: [] as $arq) {
            $ultL = ''; $f = fopen($arq, 'rb'); while (($l = fgets($f)) !== false) if (trim($l) !== '') $ultL = $l; fclose($f);
            $ult = json_decode($ultL, true);
            if (($ult['criado_em'] ?? '9999') < $corte) { unlink($arq); $n++; }
        }
        return $n;
    }
}
