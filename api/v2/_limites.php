<?php
declare(strict_types=1);
namespace Otz\Feedback;

use PDO;

/**
 * Limites por origem, conta, credencial e global (Arquitetura 11.1; decisão D3 desta etapa: HMAC do IP com chave
 * diária e retenção máxima de 48 horas, só com dados sintéticos na homologação).
 *
 *  - Origem = HMAC-SHA256(chave do dia, prefixo do IP): IPv4 inteiro; IPv6 reduzido ao /64.
 *  - Chave do dia: 32 bytes em dados/chaves/limite-AAAA-MM-DD.key (0600), fora do banco e de qualquer backup.
 *    [F3] Correção C: o prazo da chave do dia D é D 00:00 UTC + 48 h (o começo do uso da chave), não mais o fim
 *    do dia + 48 h (que deixava a chave viver até 72 h). Assim nenhum registro fica associável por mais de 48 h.
 *    As linhas vencem em min(gravação + 48 h, prazo da chave). Sem a chave, as linhas não servem para nada.
 *  - Limpeza automática: no máximo a cada hora, no primeiro pedido que conta um limite (e pela tarefa agendada
 *    ferramentas/manutencao.php). Falha ao apagar não é silenciosa: tenta sobrescrever, registra em
 *    dados/logs/limpeza-pendente.json (só nomes de arquivo) e o painel mostra o alerta até resolver.
 *  - limites.sqlite: arquivo separado, sem nenhuma coluna de feedback ou contagem e sem eventos; linhas
 *    apagadas depois de 48 h; o arquivo é recriado do zero a cada 7 dias (descarte efetivo).
 *  - Redes compartilhadas (CGNAT, escola, lan house): com login, o limite principal é por CONTA e o da
 *    origem fica 10 vezes mais folgado; a mensagem nunca acusa a pessoa.
 */
final class Limites {
    /** operação => lista de [escopo, máximo, janela em segundos, código do erro] (configuráveis em config.php) */
    public const PADRAO = [
        'leitura_publica' => [['origem', 120, 60, 'limite_origem']],
        'feedback' => [['origem', 5, 3600, 'limite_origem'], ['origem', 15, 86400, 'limite_origem'], ['global', 300, 3600, 'limite_geral']],
        'feedback_logado' => [['conta', 5, 3600, 'limite_conta'], ['conta', 15, 86400, 'limite_conta'], ['origem', 50, 3600, 'limite_origem'], ['global', 300, 3600, 'limite_geral']],
        'avaliacao_site' => [['conta', 5, 3600, 'limite_conta'], ['origem', 50, 3600, 'limite_origem']],
        'editar_avaliacao' => [['conta', 5, 86400, 'limite_conta']],
        'consultar' => [['origem', 300, 3600, 'limite_origem']],
        'consultar_credencial' => [['credencial', 60, 3600, 'limite_conta']],
        'excluir' => [['origem', 10, 86400, 'limite_origem']],
        'parear_erro' => [['origem', 5, 3600, 'limite_origem']],
        'rascunho_app' => [['credencial', 30, 60, 'limite_conta'], ['origem', 600, 60, 'limite_origem']],
        'rascunho_site' => [['origem', 120, 60, 'limite_origem']],
        'login' => [['origem', 30, 3600, 'limite_origem']],
        'conta' => [['conta', 30, 3600, 'limite_conta']],
        'v1_opiniao' => [['origem', 10, 3600, 'limite_origem'], ['global', 120, 3600, 'limite_geral']],
    ];

    public const RETENCAO = 'PT48H';
    private ?PDO $pdo = null;
    private array $regras;
    private bool $limpezaConferida = false;
    /** Como apagar um arquivo (os testes trocam para simular falha). */
    public static $apagar = null;

    public function __construct(private readonly string $dados, private readonly Relogio $relogio, array $regras = []) {
        $this->regras = $regras + self::PADRAO;
    }

    private function pdo(): PDO {
        if ($this->pdo) return $this->pdo;
        $arq = $this->dados . '/limites.sqlite';
        // criar e recriar (descarte efetivo a cada 7 dias: o arquivo é apagado, não só esvaziado) sob trava,
        // para dois processos nunca criarem ou apagarem o arquivo ao mesmo tempo
        $tr = fopen("$arq.lock", 'c');
        if ($tr === false) throw new ErroFeedback('ocupado', 'Trava dos limites');
        try {
            if (!chmod("$arq.lock", 0600) || !flock($tr, LOCK_EX)) throw new ErroFeedback('ocupado', 'Trava dos limites');
            $criado = @file_get_contents("$arq.criado");
            if (is_file($arq) && ($criado === false || $criado < U::data($this->relogio->agora()->sub(new \DateInterval('P7D'))))) {
                $falhas = [];
                foreach (['', '-wal', '-shm', '.criado'] as $s) if (is_file($arq . $s) && !$this->apagarArquivo($arq . $s)) $falhas[] = basename($arq . $s);
                $this->registrarFalhas('recriar_limites', $falhas);
                if ($falhas) throw new ErroFeedback('limpeza_falhou', 'Não apagou limites.sqlite para recriar');
            }
            $novo = !is_file($arq);
            $p = new PDO('sqlite:' . $arq, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5]);
            $p->exec('PRAGMA busy_timeout = 5000');
            if ($novo) {
                $p->exec('PRAGMA journal_mode = WAL'); $p->exec('PRAGMA secure_delete = ON');
                $p->exec('CREATE TABLE limites (chave TEXT PRIMARY KEY, contagem INTEGER NOT NULL, fim_janela TEXT NOT NULL, apagar_em TEXT NOT NULL)');
                @chmod($arq, 0600);
                if (file_put_contents("$arq.criado", U::agora($this->relogio)) === false || !chmod("$arq.criado", 0600)) {
                    throw new ErroFeedback('erro_interno', 'Não gravou o marcador privado dos limites');
                }
            }
            $p->exec('PRAGMA secure_delete = ON');
        } finally { flock($tr, LOCK_UN); fclose($tr); }
        return $this->pdo = $p;
    }

    /** Prefixo do IP: IPv4 inteiro; IPv6 /64. Endereço inválido vira "desconhecido" (um balde só). */
    public static function prefixo(string $ip): string {
        $b = @inet_pton($ip);
        if ($b === false) return 'desconhecido';
        if (strlen($b) === 4) return 'v4:' . inet_ntop($b);
        if (str_starts_with($b, str_repeat("\0", 10) . "\xff\xff")) return 'v4:' . inet_ntop(substr($b, 12));  // IPv4 mapeado
        return 'v6:' . bin2hex(substr($b, 0, 8)) . '::/64';
    }

    /** [F3] Prazo da chave do dia: começo do dia (UTC) + 48 h. */
    public static function prazoDaChave(string $dia): \DateTimeImmutable {
        return (new \DateTimeImmutable($dia . 'T00:00:00Z'))->add(new \DateInterval(self::RETENCAO));
    }

    /** Chave do dia (criada se faltar). As vencidas saem na limpeza. */
    public function chaveDoDia(): string {
        $pasta = $this->dados . '/chaves';
        if (!is_dir($pasta)) mkdir($pasta, 0700, true);
        $dia = $this->relogio->agora()->format('Y-m-d');
        $arq = "$pasta/limite-$dia.key";
        if (!is_file($arq)) {
            // Revalida a existência sob trava. A troca de nome publica a chave completa.
            $trava = @fopen("$pasta/limites-criacao.lock", 'c');
            if ($trava === false) throw new ErroFeedback('chave_limite', 'Não abriu a trava de criação');
            try {
                if (!@chmod("$pasta/limites-criacao.lock", 0600) || !flock($trava, LOCK_EX)) {
                    throw new ErroFeedback('chave_limite', 'Não obteve a trava de criação');
                }
                clearstatcache(true, $arq);
                if (!is_file($arq)) {
                    $tmp = "$arq." . bin2hex(random_bytes(4));
                    try {
                        if (file_put_contents($tmp, random_bytes(32)) !== 32 ||
                            !chmod($tmp, 0600) || !rename($tmp, $arq)) {
                            throw new ErroFeedback('chave_limite', 'Não criou a chave do dia');
                        }
                    } finally {
                        if (is_file($tmp)) @unlink($tmp);
                    }
                }
            } finally {
                fclose($trava);
            }
        }
        $k = file_get_contents($arq);
        if (!is_string($k) || strlen($k) !== 32) throw new ErroFeedback('chave_limite', 'Chave do dia inválida');
        return $k;
    }

    public function origem(string $ip): string { return hash_hmac('sha256', self::prefixo($ip), $this->chaveDoDia()); }

    /**
     * Confere e conta UMA ocorrência da operação. $ids: ['origem' => ip, 'conta' => publico_id, 'credencial' => hash].
     * Excedeu → ErroHttp 429 com Retry-After. $soConferir = true não conta (usado antes de saber se a tentativa errou).
     */
    public function registrar(string $operacao, array $ids, bool $soConferir = false): void {
        $regras = $this->regras[$operacao] ?? throw new ErroFeedback('limite_desconhecido', $operacao);
        $this->limpezaAgendada();
        $p = $this->pdo(); $agora = $this->relogio->agora();
        $p->exec('BEGIN IMMEDIATE');
        try {
            foreach ($regras as [$escopo, $max, $janela, $codigo]) {
                if ($escopo === 'global') $val = 'global';
                elseif ($escopo === 'origem') $val = $this->origem((string)($ids['origem'] ?? ''));
                elseif (isset($ids[$escopo]) && $ids[$escopo] !== null) $val = hash('sha256', $escopo . '|' . $ids[$escopo]);
                else continue;
                $inicio = intdiv($agora->getTimestamp(), $janela) * $janela;
                $chave = hash('sha256', "$operacao|$escopo|$janela|$inicio|$val");
                $st = $p->prepare('SELECT contagem FROM limites WHERE chave = ?'); $st->execute([$chave]);
                $n = (int)$st->fetchColumn();
                if ($n >= $max) {
                    $p->exec('ROLLBACK');
                    throw new ErroHttp($codigo, null, [], ['Retry-After' => (string)max(1, $inicio + $janela - $agora->getTimestamp())]);
                }
                if (!$soConferir) {
                    $fim = U::data((new \DateTimeImmutable('@' . ($inicio + $janela))));
                    $apagar = min($agora->add(new \DateInterval(self::RETENCAO)), self::prazoDaChave($agora->format('Y-m-d')));
                    $p->prepare('INSERT INTO limites (chave, contagem, fim_janela, apagar_em) VALUES (?, 1, ?, ?) ON CONFLICT(chave) DO UPDATE SET contagem = contagem + 1')
                        ->execute([$chave, $fim, U::data($apagar)]);
                }
            }
            $p->exec('COMMIT');
        } catch (ErroHttp $e) { throw $e; }
        catch (\Throwable $t) { try { $p->exec('ROLLBACK'); } catch (\Throwable) {} throw $t; }
    }

    /**
     * Limpeza (correção C): linhas vencidas e chaves cujo prazo (dia 00:00 + 48 h) chegou. Exatamente no prazo
     * a chave já sai. Falha ao apagar: sobrescreve o conteúdo com zeros, tenta de novo e, se ainda existir,
     * registra a pendência (o painel mostra) e devolve em 'falhas'.
     */
    public function limpar(): array {
        $p = $this->pdo(); $agora = $this->relogio->agora();
        $st = $p->prepare('DELETE FROM limites WHERE apagar_em <= ?'); $st->execute([U::data($agora)]);
        $chaves = 0; $falhas = [];
        foreach (glob($this->dados . '/chaves/limite-*.key') ?: [] as $a) {
            if (!preg_match('/limite-(\d{4}-\d{2}-\d{2})\.key$/', $a, $m)) continue;
            if ($agora < self::prazoDaChave($m[1])) continue;
            if ($this->apagarArquivo($a)) $chaves++; else $falhas[] = basename($a);
        }
        $p->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
        $this->registrarFalhas('chaves_limite', $falhas);
        $marcador = $this->dados . '/limites.sqlite.limpeza';
        if (@file_put_contents($marcador, U::data($agora)) !== false) @chmod($marcador, 0600);
        return ['linhas' => $st->rowCount(), 'chaves' => $chaves, 'falhas' => $falhas];
    }

    /** Limpeza automática: no máximo uma vez por hora (marca em limites.sqlite.limpeza). */
    private function limpezaAgendada(): void {
        if ($this->limpezaConferida) return;
        $this->limpezaConferida = true;
        $ultima = @file_get_contents($this->dados . '/limites.sqlite.limpeza');
        if ($ultima === false || $ultima <= U::data($this->relogio->agora()->sub(new \DateInterval('PT1H')))) {
            try { $this->limpar(); } catch (\Throwable) { /* a pendência já foi registrada; o pedido segue */ }
        }
    }

    private function apagarArquivo(string $a): bool {
        $apagar = self::$apagar ?? static fn(string $x): bool => @unlink($x);
        clearstatcache(true, $a);
        if ($apagar($a) && !file_exists($a)) return true;
        $t = @filesize($a);
        if ($t) @file_put_contents($a, str_repeat("\0", $t));   // sem a chave verdadeira, o arquivo não serve
        return $apagar($a) && !file_exists($a);
    }

    /** Pendência de limpeza em dados/logs/limpeza-pendente.json (só nomes de arquivo, nenhum dado de rede). */
    private function registrarFalhas(string $tipo, array $falhas): void {
        $arq = $this->dados . '/logs/limpeza-pendente.json';
        $atual = @json_decode((string)@file_get_contents($arq), true) ?: [];
        if ($falhas) $atual[$tipo] = ['desde' => $atual[$tipo]['desde'] ?? U::agora($this->relogio), 'ultima_tentativa' => U::agora($this->relogio), 'arquivos' => $falhas];
        else unset($atual[$tipo]);
        if (!is_dir(dirname($arq))) @mkdir(dirname($arq), 0700, true);
        if ($atual) @file_put_contents($arq, json_encode($atual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); elseif (is_file($arq)) @unlink($arq);
    }
    public static function pendencias(string $dados): array { return @json_decode((string)@file_get_contents("$dados/logs/limpeza-pendente.json"), true) ?: []; }

    public function fechar(): void { $this->pdo = null; }
}
