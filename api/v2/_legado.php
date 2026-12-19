<?php
declare(strict_types=1);
namespace Otz\Feedback;

use PDO;

/**
 * Opiniões da 2.2.9 (tabela opinioes em otimizador.sqlite) → feedback.sqlite (Arquitetura 5.6, F1.2 + F2A).
 *
 * Regras (ajuste 3.3 do Codex):
 *  - a identidade de uma opinião legada é (origem, id, criado_em). O mesmo id com outra data é OUTRA opinião
 *    (pode acontecer se otimizador.sqlite for restaurado e o contador AUTOINCREMENT voltar atrás);
 *  - importa só se NÃO existir registro em NENHUM estado; excluída ou expirada nunca volta;
 *  - nada de ON CONFLICT DO NOTHING: um conflito inesperado vira divergência registrada, nunca é escondido;
 *  - o registro não guarda conteúdo (só origem, id, data, estado e datas).
 */
final class Legado {
    public const ORIGEM = 'otimizador.opinioes';
    public const MESES = 'P13M';
    public const FOLGA_REGISTRO = 'P13M30D';

    /** [F2B] Opiniões que chegam pela v1 (api/opiniao.php adaptada) DEPOIS da migração: mesma forma de legado. */
    public const ORIGEM_V1 = 'api_v1.opiniao';

    public static function chave(int $id, string $criadoEm, string $origem = self::ORIGEM): string { return $origem . '|' . $id . '|' . $criadoEm; }

    /**
     * Abre otimizador.sqlite. Correção 9: a mesma trava de ambiente e pasta do feedback.sqlite vale aqui
     * (principalmente para escrita): em teste/homologação só um arquivo dentro de <temp>/otz-teste-… ou
     * <temp>/otz-homolog-…; um caminho de produção nunca é aceito fora da produção.
     */
    public static function abrirOrigem(string $caminho, string $ambiente, bool $escrita = false): PDO {
        Banco::validarCaminho($caminho, $ambiente);
        if (!is_file($caminho)) throw new ErroFeedback('origem_ausente', 'otimizador.sqlite não encontrado');
        $op = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5];
        if (!$escrita) $op[PDO::SQLITE_ATTR_OPEN_FLAGS] = PDO::SQLITE_OPEN_READONLY;
        $p = new PDO('sqlite:' . $caminho, null, null, $op);
        $p->exec('PRAGMA busy_timeout = 5000');
        return $p;
    }

    private static function prazo(string $criadoEm, string $intervalo): string {
        // criado_em da 2.2.9 é horário local de São Paulo sem fuso (Y-m-d\TH:i:s)
        $d = new \DateTimeImmutable($criadoEm, new \DateTimeZone('America/Sao_Paulo'));
        return U::data($d->add(new \DateInterval($intervalo)));
    }

    /** Converte uma linha de opinioes em operações dentro de $tx. */
    public static function importarLinha(Tx $tx, Cifra $cifra, Relogio $relogio, array $o, string $origem = self::ORIGEM): string {
        $pid = U::id('fb');
        $agora = U::agora($relogio);
        $fid = $tx->ins('feedbacks', [
            'publico_id' => $pid, 'tipo' => 'avaliacao', 'origem' => 'app_v1', 'legado' => 1,
            'legado_chave' => self::chave((int)$o['id'], $o['criado_em'], $origem), 'legado_opiniao_id' => (int)$o['id'],
            'nota' => (int)$o['nota'], 'texto' => (string)$o['texto'], 'versao_app' => $o['versao'], 'windows' => $o['windows'],
            'quer_resposta' => $o['contato'] !== null && $o['contato'] !== '' ? 1 : 0,
            'criado_em' => self::prazo($o['criado_em'], 'PT0S'), 'atualizado_em' => $agora,
            'apagar_em' => self::prazo($o['criado_em'], self::MESES),
        ]);
        if ($o['contato'] !== null && $o['contato'] !== '') {
            [$v, $blob] = $cifra->cifrar($o['contato'], 'contato|' . $pid);
            $tx->ins('contatos', ['feedback_id' => $fid, 'cifrado' => $blob, 'chave_versao' => $v, 'criado_em' => $agora,
                'apagar_em' => self::prazo($o['criado_em'], self::MESES)]);
        }
        $tx->ins('legado_registro', ['origem' => $origem, 'legado_id' => (int)$o['id'], 'legado_criado_em' => $o['criado_em'],
            'estado' => 'importado', 'feedback_publico_id' => $pid, 'importado_em' => $agora,
            'manter_ate' => self::prazo($o['criado_em'], self::FOLGA_REGISTRO)]);
        return $pid;
    }

    /**
     * [F2B] Opinião recebida pela v1 (contrato da 2.2.9 preservado, Contrato 12.1): gravada direto em
     * feedback.sqlite como avaliação LEGADA, privada, sem dono e sem credencial (o CHECK de legado garante que
     * nunca é publicada nem ligada a conta). Numeração própria (config v1_seq) e data local de São Paulo,
     * no mesmo formato da 2.2.9. Nada vai para otimizador.sqlite.
     */
    public static function registrarV1(Feedback $fb, int $nota, string $texto, ?string $contato, string $versao, string $windows): void {
        $fb->escrever('opiniao_v1', self::ORIGEM_V1, function (Tx $tx) use ($fb, $nota, $texto, $contato, $versao, $windows) {
            $seq = (int)($tx->db->valor("SELECT valor FROM config WHERE chave = 'v1_seq'") ?: 0) + 1;
            if ($seq === 1) $tx->ins('config', ['chave' => 'v1_seq', 'valor' => '1']); else $tx->upd('config', ['chave' => 'v1_seq'], ['valor' => (string)$seq]);
            $local = $fb->relogio->agora()->setTimezone(new \DateTimeZone('America/Sao_Paulo'))->format('Y-m-d\TH:i:s');
            self::importarLinha($tx, $fb->cifra, $fb->relogio, ['id' => $seq, 'criado_em' => $local, 'nota' => $nota, 'texto' => $texto,
                'contato' => $contato, 'versao' => $versao, 'windows' => $windows], self::ORIGEM_V1);
        });
    }

    /**
     * Decide o que fazer com uma opinião de origem. Devolve 'importar', 'ja_importada', 'encerrada'
     * ou 'divergente' (o registro diz importada mas o feedback sumiu ou tem conteúdo diferente).
     */
    public static function classificar(Banco $db, array $o): array {
        $r = $db->linha('SELECT * FROM legado_registro WHERE origem = ? AND legado_id = ? AND legado_criado_em = ?', [self::ORIGEM, (int)$o['id'], $o['criado_em']]);
        if ($r === null) return ['importar', null];
        if ($r['estado'] !== 'importado') return ['encerrada', $r['estado']];
        $f = $db->linha('SELECT nota, texto, versao_app, windows FROM feedbacks WHERE legado_chave = ?', [self::chave((int)$o['id'], $o['criado_em'])]);
        if ($f === null) return ['divergente', 'feedback_ausente'];
        if ((int)$f['nota'] !== (int)$o['nota'] || $f['texto'] !== (string)$o['texto'] || $f['versao_app'] !== $o['versao'] || $f['windows'] !== $o['windows'])
            return ['divergente', 'conteudo_diferente'];
        return ['ja_importada', null];
    }

    /** Usado pela migração 0002 (tudo numa transação) e pela reconciliação (em lotes). */
    public static function importarLote(Tx $tx, Cifra $cifra, Relogio $relogio, array $linhas, array &$est): void {
        foreach ($linhas as $o) {
            [$acao, $det] = self::classificar($tx->db, $o);
            if ($acao === 'importar') { self::importarLinha($tx, $cifra, $relogio, $o); $est['importadas']++; }
            elseif ($acao === 'ja_importada') $est['ja_importadas']++;
            elseif ($acao === 'encerrada') $est['ignoradas_' . $det]++;
            else { $est['divergencias'][] = ['legado_id' => (int)$o['id'], 'motivo' => $det]; }
        }
    }

    public static function novasEstatisticas(): array {
        return ['importadas' => 0, 'ja_importadas' => 0, 'ignoradas_excluido' => 0, 'ignoradas_expirado' => 0, 'divergencias' => []];
    }

    /** Reconciliação idempotente em lotes; cada lote = uma transação com evento. */
    public static function reconciliar(Banco $db, Cifra $cifra, Relogio $relogio, string $caminhoOrigem, int $tamanhoLote = 500, ?callable $falha = null): array {
        $src = self::abrirOrigem($caminhoOrigem, $db->ambiente);
        $est = self::novasEstatisticas();
        $ultimo = 0;
        while (true) {
            $st = $src->prepare('SELECT id, criado_em, nota, texto, contato, versao, windows FROM opinioes WHERE id > ? ORDER BY id LIMIT ' . $tamanhoLote);
            $st->execute([$ultimo]); $lote = $st->fetchAll();
            if (!$lote) break;
            $db->escrever('legado_reconciliado', self::ORIGEM, $cifra, $relogio, function (Tx $tx) use ($cifra, $relogio, $lote, &$est, $falha) {
                self::importarLote($tx, $cifra, $relogio, $lote, $est);
                if ($falha) $falha('meio_da_reconciliacao');
            });
            $ultimo = (int)end($lote)['id'];
        }
        if ($est['divergencias']) {
            $db->transacao(fn(Banco $b) => $b->pdo->prepare('INSERT INTO pendencias (tipo, detalhe, criado_em) VALUES (?,?,?)')
                ->execute(['legado_divergente', U::canonico($est['divergencias']), U::agora($relogio)]));
        }
        return $est;
    }

    /**
     * Varredura idempotente na origem (arquivo diferente, por isso fora da transação do feedback):
     *  - apaga em opinioes as linhas cujo registro está excluido/expirado;
     *  - se a 0003 já rodou, troca por NULO o contato em texto puro das linhas importadas, depois de conferir
     *    que a cópia cifrada decifra igual (cobre opiniões gravadas pelo código antigo num rollback após a 0003).
     */
    public static function varrerOrigem(Banco $db, Cifra $cifra, string $caminhoOrigem): array {
        $src = self::abrirOrigem($caminhoOrigem, $db->ambiente, true);
        $apagadas = 0; $contatosLimpos = 0; $recusados = 0;
        $enc = $db->linhas("SELECT legado_id, legado_criado_em FROM legado_registro WHERE origem = ? AND estado IN ('excluido','expirado')", [self::ORIGEM]);
        $del = $src->prepare('DELETE FROM opinioes WHERE id = ? AND criado_em = ?');
        $src->exec('BEGIN IMMEDIATE');
        foreach ($enc as $r) { $del->execute([(int)$r['legado_id'], $r['legado_criado_em']]); $apagadas += $del->rowCount(); }
        if ($db->versaoEsquema() >= 3) {
            $com = $src->query("SELECT id, criado_em, contato FROM opinioes WHERE contato IS NOT NULL AND contato <> ''")->fetchAll();
            $upd = $src->prepare('UPDATE opinioes SET contato = NULL WHERE id = ? AND criado_em = ? AND contato = ?');
            foreach ($com as $o) {
                $f = $db->linha('SELECT f.publico_id, c.cifrado, c.chave_versao FROM feedbacks f JOIN contatos c ON c.feedback_id = f.id WHERE f.legado_chave = ?',
                    [self::chave((int)$o['id'], $o['criado_em'])]);
                if ($f === null) { $recusados++; continue; }   // ainda não importada: a próxima reconciliação importa e depois limpa
                if ($cifra->decifrar($f['cifrado'], (int)$f['chave_versao'], 'contato|' . $f['publico_id']) !== $o['contato']) { $recusados++; continue; }
                $upd->execute([(int)$o['id'], $o['criado_em'], $o['contato']]); $contatosLimpos += $upd->rowCount();
            }
        }
        $src->exec('COMMIT');
        return ['apagadas_na_origem' => $apagadas, 'contatos_limpos' => $contatosLimpos, 'contatos_nao_conferidos' => $recusados];
    }

    /**
     * Depois de restaurar otimizador.sqlite: o contador de opinioes nunca pode ficar abaixo do maior id já
     * registrado, para uma opinião nova não reaproveitar o id de uma antiga.
     */
    public static function ajustarContador(Banco $db, string $caminhoOrigem): array {
        $max = (int)($db->valor('SELECT MAX(legado_id) FROM legado_registro WHERE origem = ?', [self::ORIGEM]) ?: 0);
        $src = self::abrirOrigem($caminhoOrigem, $db->ambiente, true);
        $atual = (int)($src->query("SELECT seq FROM sqlite_sequence WHERE name = 'opinioes'")->fetchColumn() ?: 0);
        if ($atual < $max) {
            $n = $src->prepare("UPDATE sqlite_sequence SET seq = ? WHERE name = 'opinioes'"); $n->execute([$max]);
            if ($n->rowCount() === 0) $src->prepare("INSERT INTO sqlite_sequence (name, seq) VALUES ('opinioes', ?)")->execute([$max]);
        }
        return ['antes' => $atual, 'depois' => max($atual, $max)];
    }
}
