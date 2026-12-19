<?php
declare(strict_types=1);
namespace Otz\Feedback;

use PDO;

/**
 * Backup consistente com WAL (Arquitetura 5.7): VACUUM INTO gera uma cópia transacional mesmo com o banco em uso.
 * Cada backup tem um manifesto com contagens, SHA-256, versão do esquema e o último evento contido nele
 * (lido de DENTRO da cópia). Backup sem manifesto válido não conta.
 */
final class Backup {
    public static function fazer(Banco $db, string $dir, Relogio $relogio, string $rotulo = 'diario'): array {
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        $nome = 'feedback-' . $relogio->agora()->format('Ymd-His') . '-' . $rotulo . '-' . bin2hex(random_bytes(3)) . '.sqlite';
        $destino = "$dir/$nome";
        $t0 = hrtime(true);
        $db->pdo->exec('VACUUM INTO ' . $db->pdo->quote($destino));
        $ms = (hrtime(true) - $t0) / 1e6;
        $man = self::inspecionar($destino);
        $man += ['arquivo' => $nome, 'feito_em' => U::agora($relogio), 'rotulo' => $rotulo, 'ms_copia' => round($ms, 1)];
        U::gravarDuravel("$destino.manifesto.json", json_encode($man, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $man;
    }

    /** Abre a cópia só para leitura e confere tudo. Lança se não estiver íntegra. */
    public static function inspecionar(string $arquivo): array {
        $p = new PDO('sqlite:' . $arquivo, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        $ic = $p->query('PRAGMA integrity_check')->fetchColumn();
        $fk = $p->query('PRAGMA foreign_key_check')->fetchAll();
        if ($ic !== 'ok' || $fk) throw new ErroFeedback('backup_invalido', 'Cópia não íntegra', ['integrity' => $ic, 'fk' => count($fk)]);
        $cont = [];
        foreach (array_keys(Banco::TABELAS) as $t) $cont[$t] = (int)$p->query("SELECT count(*) FROM $t")->fetchColumn();
        $c = $p->query('SELECT ultimo_seq, ultimo_hash FROM eventos_contador WHERE id = 1')->fetch();
        $amb = $p->query("SELECT valor FROM config WHERE chave = 'ambiente'")->fetchColumn();
        $ver = (int)$p->query('SELECT MAX(versao) FROM esquema')->fetchColumn();
        unset($p);
        return ['sha256' => hash_file('sha256', $arquivo), 'bytes' => filesize($arquivo), 'integrity_check' => $ic,
            'foreign_key_check' => 0, 'contagens' => $cont, 'ultimo_seq' => (int)$c['ultimo_seq'], 'ultimo_hash' => $c['ultimo_hash'],
            'ambiente' => $amb, 'versao_esquema' => $ver];
    }

    /** Confere um backup contra o próprio manifesto (SHA-256 e conteúdo). */
    public static function verificar(string $arquivo): array {
        $m = json_decode((string)file_get_contents("$arquivo.manifesto.json"), true, 16, JSON_THROW_ON_ERROR);
        if (!hash_equals($m['sha256'], hash_file('sha256', $arquivo))) throw new ErroFeedback('backup_alterado', 'SHA-256 do backup não confere');
        $agora = self::inspecionar($arquivo);
        if ($agora['contagens'] !== $m['contagens'] || $agora['ultimo_seq'] !== $m['ultimo_seq']) throw new ErroFeedback('backup_alterado', 'Conteúdo difere do manifesto');
        return $m;
    }

    /** Remove backups com mais de $dias dias (arquivo e manifesto). */
    public static function limpar(string $dir, Relogio $relogio, int $dias = 14): int {
        $corte = U::data($relogio->agora()->sub(new \DateInterval("P{$dias}D"))); $n = 0;
        foreach (glob("$dir/feedback-*.sqlite") ?: [] as $a) {
            $m = @json_decode((string)@file_get_contents("$a.manifesto.json"), true);
            if (($m['feito_em'] ?? '0') < $corte) { @unlink($a); @unlink("$a.manifesto.json"); $n++; }
        }
        return $n;
    }
}

/**
 * Pacote externo (D18 recomendado): backup + eventos + referências, cifrado para a CHAVE PÚBLICA do Eduardo:
 * o servidor consegue gerar, mas não consegue abrir. Na F2A/F2B, só com par de chaves de teste.
 *
 * Formato 2 (correção 8, em fluxo, memória constante):
 *   "OTZPACOTE2\n" | u32 tamanho + crypto_box_seal(chave simétrica de 32 bytes, chave pública)
 *   | cabeçalho do crypto_secretstream_xchacha20poly1305 (24 bytes)
 *   | blocos: u32 tamanho + bloco cifrado (até 64 KiB de texto claro cada; o último com TAG_FINAL)
 * O texto claro é uma sequência de registros: u32 tamanho + JSON {nome, bytes, sha256} + conteúdo do arquivo,
 * terminando com o registro {fim: true, arquivos: N}. Ao abrir, cada arquivo é conferido pelo SHA-256 e um
 * pacote truncado (sem TAG_FINAL ou sem o registro final) é recusado.
 */
final class Pacote {
    private const MAGICO = "OTZPACOTE2\n";
    private const BLOCO = 65536;

    public static function gerar(string $arquivoBackup, string $dirEventos, string $dirReferencia, string $chavePublica, string $saida): array {
        $arquivos = [['backup/' . basename($arquivoBackup), $arquivoBackup], ['backup/' . basename($arquivoBackup) . '.manifesto.json', "$arquivoBackup.manifesto.json"]];
        $ev = glob("$dirEventos/eventos-*.jsonl") ?: []; sort($ev);
        foreach ($ev as $a) $arquivos[] = ['eventos/' . basename($a), $a];
        foreach (glob("$dirReferencia/referencia-*.json") ?: [] as $a) $arquivos[] = ['referencias/' . basename($a), $a];
        $tmp = $saida . '.tmp-' . bin2hex(random_bytes(4));
        $out = fopen($tmp, 'xb'); if ($out === false) throw new ErroFeedback('gravar', 'Não criou o pacote');
        try {
            $k = sodium_crypto_secretstream_xchacha20poly1305_keygen();
            $sel = sodium_crypto_box_seal($k, $chavePublica);
            fwrite($out, self::MAGICO . pack('N', strlen($sel)) . $sel);
            [$estado, $cab] = sodium_crypto_secretstream_xchacha20poly1305_init_push($k);
            sodium_memzero($k);
            fwrite($out, $cab);
            $buf = '';
            $emitir = function (bool $final) use (&$buf, &$estado, $out) {
                while (strlen($buf) >= self::BLOCO || ($final && $buf !== '')) {
                    $pedaco = substr($buf, 0, self::BLOCO); $buf = (string)substr($buf, strlen($pedaco));
                    $ult = $final && $buf === '';
                    $c = sodium_crypto_secretstream_xchacha20poly1305_push($estado, $pedaco, '',
                        $ult ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                    fwrite($out, pack('N', strlen($c)) . $c);
                }
            };
            $n = 0;
            foreach ($arquivos as [$nome, $arq]) {
                if (!is_file($arq)) continue;
                $meta = json_encode(['nome' => $nome, 'bytes' => filesize($arq), 'sha256' => hash_file('sha256', $arq)], JSON_UNESCAPED_SLASHES);
                $buf .= pack('N', strlen($meta)) . $meta; $emitir(false);
                $f = fopen($arq, 'rb');
                while (!feof($f)) { $buf .= (string)fread($f, self::BLOCO); $emitir(false); }
                fclose($f); $n++;
            }
            $fim = json_encode(['fim' => true, 'arquivos' => $n]);
            $buf .= pack('N', strlen($fim)) . $fim;
            $emitir(true);
            if (!fflush($out) || !fsync($out)) throw new ErroFeedback('gravar', 'fsync do pacote falhou');
            fclose($out); $out = null;
            if (!rename($tmp, $saida)) throw new ErroFeedback('gravar', 'Não renomeou o pacote');
            return ['bytes' => filesize($saida), 'arquivos' => $n, 'arquivos_eventos' => count($ev)];
        } catch (\Throwable $t) { if ($out) fclose($out); @unlink($tmp); throw $t; }
    }

    /** Abre um pacote com o par de chaves (só no computador do Eduardo) e desempacota numa pasta. */
    public static function abrir(string $arquivo, string $parDeChaves, string $pasta): array {
        $f = fopen($arquivo, 'rb'); if ($f === false) throw new ErroFeedback('pacote_invalido', 'Pacote ilegível');
        $erro = fn(string $m) => new ErroFeedback('pacote_invalido', $m);
        try {
            if (fread($f, strlen(self::MAGICO)) !== self::MAGICO) throw $erro('Formato desconhecido');
            $ler = function (int $n) use ($f, $erro): string { $d = $n > 0 ? fread($f, $n) : ''; if ($d === false || strlen($d) !== $n) throw $erro('Pacote truncado'); return $d; };
            $u32 = fn() => unpack('N', $ler(4))[1];
            $sel = $ler($u32());
            $k = sodium_crypto_box_seal_open($sel, $parDeChaves);
            if ($k === false) throw $erro('Não abriu o pacote (chave errada ou arquivo alterado)');
            $estado = sodium_crypto_secretstream_xchacha20poly1305_init_pull($ler(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $k);
            sodium_memzero($k);
            foreach (['eventos', 'referencias', 'backup'] as $d) if (!is_dir("$pasta/$d") && !mkdir("$pasta/$d", 0700, true) && !is_dir("$pasta/$d")) throw new ErroFeedback('gravar', $d);
            $buf = ''; $final = false;
            $mais = function () use (&$buf, &$final, &$estado, $f, $ler, $u32, $erro): bool {
                if ($final) return false;
                $tam = $u32();
                $r = sodium_crypto_secretstream_xchacha20poly1305_pull($estado, $ler($tam));
                if ($r === false) throw $erro('Bloco adulterado');
                [$claro, $tag] = $r; $buf .= $claro;
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) $final = true;
                return true;
            };
            $pegar = function (int $n) use (&$buf, $mais, $erro): string {
                while (strlen($buf) < $n) if (!$mais()) throw $erro('Pacote terminou no meio de um arquivo');
                $d = substr($buf, 0, $n); $buf = (string)substr($buf, $n); return $d;
            };
            $saida = ['backup' => null, 'eventos' => "$pasta/eventos", 'referencias' => "$pasta/referencias", 'arquivos' => 0];
            while (true) {
                $meta = json_decode($pegar(unpack('N', $pegar(4))[1]), true, 4, JSON_THROW_ON_ERROR);
                if (!empty($meta['fim'])) { if ($meta['arquivos'] !== $saida['arquivos'] || $buf !== '' || $mais()) throw $erro('Registro final não confere'); break; }
                $nome = (string)$meta['nome'];
                if (!preg_match('#^(backup|eventos|referencias)/[A-Za-z0-9._-]+$#', $nome)) throw $erro('Nome de arquivo inválido no pacote');
                $dst = "$pasta/$nome"; $o = fopen($dst, 'xb'); if ($o === false) throw new ErroFeedback('gravar', $nome);
                $ctx = hash_init('sha256'); $falta = (int)$meta['bytes'];
                while ($falta > 0) { $p = $pegar(min($falta, self::BLOCO)); fwrite($o, $p); hash_update($ctx, $p); $falta -= strlen($p); }
                fclose($o);
                if (!hash_equals((string)$meta['sha256'], hash_final($ctx))) throw $erro("SHA-256 não confere: $nome");
                if (str_starts_with($nome, 'backup/') && str_ends_with($nome, '.sqlite')) $saida['backup'] = $dst;
                $saida['arquivos']++;
            }
            if (!$final) throw $erro('Pacote sem o bloco final');
            return $saida;
        } finally { fclose($f); }
    }
}
