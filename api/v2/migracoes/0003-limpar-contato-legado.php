<?php
declare(strict_types=1);
/**
 * Migração 0003: no mínimo 7 dias depois da 0002, troca por NULO o contato em texto puro das opiniões já
 * importadas em otimizador.opinioes, depois de conferir que a cópia cifrada decifra igual.
 * Mexe em OUTRO arquivo: primeiro limpa a origem (transação própria, idempotente), depois registra a versão.
 */
use Otz\Feedback\{Banco, Legado, Tx, U, ErroFeedback};
return [
    'versao' => 3,
    'descricao' => 'Apagar contatos em texto puro já copiados',
    // Só fica pronta 7 dias depois da 0002 (janela de rollback). Antes disso o executor para aqui, sem erro.
    'pronta' => function (Banco $db, array $ctx): ?string {
        $q = $db->valor('SELECT aplicada_em FROM esquema WHERE versao = 2');
        if (!$q) return '0002 ainda não aplicada';
        $limite = U::data((new \DateTimeImmutable($q))->add(new \DateInterval('P7D')));
        return (U::agora($ctx['relogio']) < $limite && empty($ctx['forcar_0003'])) ? "aguardando até $limite" : null;
    },
    'antes' => function (Banco $db, array $ctx): array {
        // [F2B, correção 7] backup consistente de otimizador.sqlite ANTES de mexer nele (VACUUM INTO + manifesto,
        // conferido: integridade e mesma quantidade de opiniões). Sem backup válido, a 0003 não continua.
        $ler = Legado::abrirOrigem($ctx['otimizador'], $db->ambiente);
        $n0 = (int)$ler->query('SELECT COUNT(*) FROM opinioes')->fetchColumn();
        if (!is_dir($ctx['backups']) && !mkdir($ctx['backups'], 0700, true) && !is_dir($ctx['backups'])) throw new ErroFeedback('gravar', 'Sem pasta de backups');
        $bk = $ctx['backups'] . '/otimizador-pre-0003-' . $ctx['relogio']->agora()->format('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sqlite';
        $ler->exec('VACUUM INTO ' . $ler->quote($bk));
        unset($ler);
        $c = new \PDO('sqlite:' . $bk, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY]);
        $ic = $c->query('PRAGMA integrity_check')->fetchColumn(); $n1 = (int)$c->query('SELECT COUNT(*) FROM opinioes')->fetchColumn();
        $nc = (int)$c->query("SELECT COUNT(*) FROM opinioes WHERE contato IS NOT NULL AND contato <> ''")->fetchColumn();
        unset($c);
        if ($ic !== 'ok' || $n1 !== $n0) throw new ErroFeedback('backup_legado_invalido', 'Backup de otimizador.sqlite não confere', ['integrity' => $ic, 'antes' => $n0, 'copia' => $n1]);
        $man = ['arquivo' => basename($bk), 'sha256' => hash_file('sha256', $bk), 'bytes' => filesize($bk), 'opinioes' => $n1, 'com_contato' => $nc,
            'integrity_check' => $ic, 'feito_em' => U::agora($ctx['relogio']), 'motivo' => 'antes da migração 0003'];
        U::gravarDuravel("$bk.manifesto.json", json_encode($man, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $src = Legado::abrirOrigem($ctx['otimizador'], $db->ambiente, true);
        $com = $src->query("SELECT id, criado_em, contato FROM opinioes WHERE contato IS NOT NULL AND contato <> ''")->fetchAll();
        $conferidos = [];
        foreach ($com as $o) {
            $f = $db->linha('SELECT f.publico_id, c.cifrado, c.chave_versao FROM feedbacks f JOIN contatos c ON c.feedback_id = f.id WHERE f.legado_chave = ?',
                [Legado::chave((int)$o['id'], $o['criado_em'])]);
            if ($f === null) continue; // ainda não importada; a reconciliação cuida depois
            if ($ctx['cifra']->decifrar($f['cifrado'], (int)$f['chave_versao'], 'contato|' . $f['publico_id']) !== $o['contato'])
                throw new ErroFeedback('contato_nao_confere', 'Cópia cifrada difere do original', ['legado_id' => (int)$o['id']]);
            $conferidos[] = $o;
        }
        $src->exec('BEGIN IMMEDIATE');
        $u = $src->prepare('UPDATE opinioes SET contato = NULL WHERE id = ? AND criado_em = ? AND contato = ?');
        $n = 0; foreach ($conferidos as $o) { $u->execute([(int)$o['id'], $o['criado_em'], $o['contato']]); $n += $u->rowCount(); }
        if (!empty($ctx['falha'])) ($ctx['falha'])('meio_da_0003');
        $src->exec('COMMIT');
        return ['contatos_limpos' => $n, 'backup_legado' => $man];
    },
];
