<?php
declare(strict_types=1);
namespace Otz\Feedback;

use PDO;

/**
 * Conexão com feedback.sqlite (Arquitetura 5.2) e registro das operações de escrita.
 *
 * Toda escrita de dados passa por Banco::escrever(), que:
 *   1. abre BEGIN IMMEDIATE (com novas tentativas se o banco estiver ocupado);
 *   2. executa as operações por um objeto Tx, que anota cada INSERT/UPDATE/DELETE com a linha completa;
 *   3. grava UM evento na caixa de saída (Eventos::registrar) NA MESMA TRANSAÇÃO;
 *   4. faz COMMIT. Qualquer exceção desfaz tudo, inclusive o evento e o contador da sequência.
 */
final class Banco {
    /** Tabelas cujas mudanças viram evento, com a chave primária de cada uma. */
    public const TABELAS = [
        'esquema' => ['versao'], 'config' => ['chave'],
        'usuarios' => ['id'], 'identidades' => ['id'], 'feedbacks' => ['id'], 'credenciais' => ['hash'],
        'contatos' => ['feedback_id'], 'revisoes' => ['id'], 'respostas' => ['id'], 'autorizacoes' => ['id'],
        'historico_atendimento' => ['id'], 'auditoria_admin' => ['id'], 'idempotencia' => ['chave_hash'],
        'rascunhos' => ['id_hash'], 'sessoes' => ['id_hash'], 'exclusoes' => ['id'],
        'legado_registro' => ['origem', 'legado_id', 'legado_criado_em'],
    ];
    /** Colunas binárias (vão para o evento em base64). */
    public const BLOBS = ['contatos.cifrado' => 1, 'idempotencia.resposta' => 1];

    public const AMBIENTES = ['producao', 'homologacao', 'teste'];
    /**
     * Correção 8 (memória): uma transação grande (ex.: migração 0002 com milhares de linhas) não guarda todas
     * as operações na memória; a cada OPS_POR_EVENTO operações grava uma PARTE do evento, na mesma transação.
     * Todas as partes entram juntas no COMMIT ou somem juntas no ROLLBACK; só a última ("final") leva as contagens.
     */
    public static int $opsPorEvento = 500;

    private bool $emTransacao = false;
    /** Gancho de teste: chamado em pontos internos ("antes_do_evento", "antes_do_commit"). */
    public $falha = null;

    private function __construct(public readonly PDO $pdo, public readonly string $caminho, public readonly string $ambiente) {}

    /**
     * Trava contra usar o banco errado (Arquitetura 13.3), igual em Windows e Linux (correção 9 do Codex):
     *  - separadores "\\" e "/" são equivalentes; no Windows a comparação ignora maiúsculas;
     *  - "." e ".." no caminho são recusados (nada de sair da pasta temporária por um atalho);
     *  - teste e homologação: o PRIMEIRO nível abaixo da pasta temporária precisa começar com o marcador
     *    (otz-teste- / otz-homolog-); produção: nunca dentro da pasta temporária nem com marcador.
     * $tmp e $windows só são passados pelos testes (para conferir o comportamento do Windows no Linux).
     */
    public static function validarCaminho(string $caminho, string $ambiente, ?string $tmp = null, ?bool $windows = null): void {
        if (!in_array($ambiente, self::AMBIENTES, true)) throw new ErroFeedback('ambiente_invalido', $ambiente);
        $windows ??= PHP_OS_FAMILY === 'Windows';
        $norm = static function (string $p) use ($windows): string {
            $p = str_replace('\\', '/', $p);
            $p = preg_replace('#/{2,}#', '/', $p);
            return $windows ? strtolower($p) : $p;
        };
        $bruto = $norm($caminho);
        foreach (explode('/', $bruto) as $parte) if ($parte === '..' || $parte === '.') throw new ErroFeedback('ambiente_errado', 'Caminho com "." ou ".." não é aceito');
        $tmpReal = $tmp ?? (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir());
        $tmpN = rtrim($norm($tmpReal), '/');
        // diretório real (resolve ligações simbólicas) quando existe; senão o texto normalizado
        $dirTxt = (string)substr($bruto, 0, (int)strrpos($bruto, '/'));
        $dirReal = $tmp === null ? realpath(dirname($caminho)) : false;
        $dir = $dirReal !== false ? $norm($dirReal) : $dirTxt;
        $dentroTmp = str_starts_with($dir . '/', $tmpN . '/');
        $marcado = str_contains($bruto, $norm('otz-homolog-')) || str_contains($bruto, $norm('otz-teste-'));
        if ($ambiente === 'producao') {
            if ($marcado || $dentroTmp) throw new ErroFeedback('ambiente_errado', 'Caminho de homologação/teste (ou pasta temporária) usado como produção');
            return;
        }
        $marca = $norm($ambiente === 'teste' ? 'otz-teste-' : 'otz-homolog-');
        $resto = $dentroTmp ? substr($dir . '/', strlen($tmpN) + 1) : '';
        if (!$dentroTmp || !str_starts_with($resto, $marca))
            throw new ErroFeedback('ambiente_errado', "Banco de $ambiente precisa ficar em <temp>/{$marca}…");
    }

    public static function abrir(string $caminho, string $ambiente, bool $permitirSemEsquema = false): self {
        self::validarCaminho($caminho, $ambiente);
        $pdo = new PDO('sqlite:' . $caminho, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        // [F3] correção F: o esquema é conferido ANTES de qualquer PRAGMA que escreva (journal_mode=WAL muda o
        // cabeçalho do arquivo). Banco de outra revisão é recusado sem um byte alterado.
        $esq = self::detectarEsquema($pdo);
        if ($esq !== 'vazio' && $esq !== self::REVISAO_ESQUEMA) throw new ErroFeedback('esquema_incompativel',
            "Banco com esquema '$esq' (esperado '" . self::REVISAO_ESQUEMA . "'). Nada foi alterado: use um ambiente novo ou uma migração própria.", ['detectado' => $esq]);
        // Fora de qualquer transação, nesta ordem (Arquitetura 5.2).
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $modo = $pdo->query('PRAGMA journal_mode = WAL')->fetchColumn();
        $pdo->exec('PRAGMA synchronous = FULL');
        $pdo->exec('PRAGMA secure_delete = ON');
        $pdo->exec('PRAGMA trusted_schema = OFF');
        $conf = [
            'foreign_keys' => (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn(),
            'synchronous' => (int)$pdo->query('PRAGMA synchronous')->fetchColumn(),
            'secure_delete' => (int)$pdo->query('PRAGMA secure_delete')->fetchColumn(),
            'journal_mode' => strtolower((string)$modo),
        ];
        if ($conf['foreign_keys'] !== 1 || $conf['synchronous'] !== 2 || $conf['secure_delete'] !== 1 || $conf['journal_mode'] !== 'wal')
            throw new ErroFeedback('pragma', 'Configuração de conexão não aplicada', $conf);

        $db = new self($pdo, $caminho, $ambiente);
        $temConfig = (bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='config'")->fetchColumn();
        if (!$temConfig) {
            if (!$permitirSemEsquema) throw new ErroFeedback('sem_esquema', 'Banco sem esquema (rode as migrações)');
            return $db;
        }
        $amb = $pdo->query("SELECT valor FROM config WHERE chave='ambiente'")->fetchColumn();
        if ($amb !== $ambiente) throw new ErroFeedback('ambiente_errado', "Banco marcado como '$amb', esperado '$ambiente'");
        return $db;
    }

    /** [F3] Revisão do esquema criada pela 0001 atual (gravada em config.esquema_revisao). */
    public const REVISAO_ESQUEMA = 'f4-r1';   // F3 era 'f2b-r1' (recusado sem alteração)

    /**
     * [F3] Correção F: identifica o esquema SÓ LENDO. 'vazio' (sem tabelas), a revisão gravada pela 0001 atual,
     * 'f2a' (0001 antiga: sem feedbacks.mudanca, sem respostas.publico_id, sem rascunhos.versao_termo) ou
     * 'desconhecido'. Nunca altera o banco.
     */
    public static function detectarEsquema(PDO $pdo): string {
        $tabelas = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        if (!$tabelas) return 'vazio';
        if (in_array('config', $tabelas, true)) {
            $r = $pdo->query("SELECT valor FROM config WHERE chave='esquema_revisao'")->fetchColumn();
            if (is_string($r) && $r !== '') return $r;
        }
        $cols = fn(string $t) => in_array($t, $tabelas, true) ? array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
        $f = $cols('feedbacks'); $r = $cols('respostas'); $ra = $cols('rascunhos');
        if ($f && !in_array('mudanca', $f, true) && $r && !in_array('publico_id', $r, true) && !in_array('versao_termo', $ra, true)) return 'f2a';
        return 'desconhecido';
    }

    public function versaoEsquema(): int {
        $t = $this->pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='esquema'")->fetchColumn();
        return $t ? (int)$this->pdo->query('SELECT COALESCE(MAX(versao),0) FROM esquema')->fetchColumn() : 0;
    }

    /** [F3] Gancho de teste das leituras ("meio_da_leitura"): permite escrever por outra conexão no meio. */
    public $ganchoLeitura = null;

    /**
     * [F3] Correção B: leitura consistente. BEGIN (deferido) + todas as consultas + COMMIT: no modo WAL, a
     * primeira consulta fixa o retrato do banco e as seguintes enxergam o MESMO estado, mesmo que outra conexão
     * grave no meio. Assim conteúdo, contagens, respostas públicas e revisão (ETag) sempre combinam.
     */
    public function ler(callable $fn): mixed {
        if ($this->emTransacao) return $fn($this);   // dentro de uma escrita já é consistente
        $this->pdo->exec('BEGIN');
        $this->emTransacao = true;
        try { $r = $fn($this); $this->pdo->exec('COMMIT'); return $r; }
        catch (\Throwable $e) { try { $this->pdo->exec('ROLLBACK'); } catch (\Throwable) {} throw $e; }
        finally { $this->emTransacao = false; }
    }
    /** Mesmo gancho para objetos criados por dentro da API (testes em processo). Sempre nulo fora dos testes. */
    public static $ganchoLeituraGlobal = null;
    public function gancho(string $ponto): void {
        if ($this->ganchoLeitura) ($this->ganchoLeitura)($ponto);
        if (self::$ganchoLeituraGlobal) (self::$ganchoLeituraGlobal)($ponto, $this);
    }

    /** Transação de escrita simples (sem evento): migração 0001, metadados de exportação, pendências. */
    public function transacao(callable $fn): mixed {
        if ($this->emTransacao) throw new ErroFeedback('transacao_aninhada', 'Transação dentro de transação');
        $tentativas = 0;
        while (true) {
            try { $this->pdo->exec('BEGIN IMMEDIATE'); break; }
            catch (\PDOException $e) {
                if (!str_contains($e->getMessage(), 'locked') && !str_contains($e->getMessage(), 'busy')) throw $e;
                if (++$tentativas >= 20) throw new ErroFeedback('ocupado', 'Banco ocupado', ['tentativas' => $tentativas]);
                usleep(50000 * $tentativas);
            }
        }
        $this->emTransacao = true;
        try {
            $r = $fn($this);
            if ($this->falha) ($this->falha)('antes_do_commit');
            $this->pdo->exec('COMMIT');
            return $r;
        } catch (\Throwable $e) {
            try { $this->pdo->exec('ROLLBACK'); } catch (\Throwable) {}
            throw $e;
        } finally { $this->emTransacao = false; }
    }

    /**
     * Escrita com evento na mesma transação.
     * @param callable(Tx):mixed $fn
     */
    public function escrever(string $tipo, string $alvo, Cifra $cifra, Relogio $relogio, callable $fn): mixed {
        return $this->transacao(function () use ($tipo, $alvo, $cifra, $relogio, $fn) {
            $parte = 0;
            $tx = new Tx($this, function (array $ops) use ($cifra, $relogio, $tipo, $alvo, &$parte) {
                Eventos::registrar($this, $cifra, $relogio, $tipo, $alvo, $ops, $parte++, false);
            });
            $r = $fn($tx);
            if ($tx->ops || $parte > 0) {
                if ($this->falha) ($this->falha)('antes_do_evento');
                Eventos::registrar($this, $cifra, $relogio, $tipo, $alvo, $tx->ops, $parte, true);
                $tx->ops = [];
            }
            return $r;
        });
    }

    /** @return array<string,mixed>|null */
    public function linha(string $sql, array $p = []): ?array {
        $st = $this->pdo->prepare($sql); $st->execute($p);
        $r = $st->fetch(); return $r === false ? null : $r;
    }
    public function valor(string $sql, array $p = []): mixed {
        $st = $this->pdo->prepare($sql); $st->execute($p);
        return $st->fetchColumn();
    }
    /** @return list<array<string,mixed>> */
    public function linhas(string $sql, array $p = []): array {
        $st = $this->pdo->prepare($sql); $st->execute($p);
        return $st->fetchAll();
    }

    public function contagens(): array {
        $partes = []; foreach (array_keys(self::TABELAS) as $t) $partes[] = "(SELECT count(*) FROM $t) AS $t";
        return array_map('intval', $this->linha('SELECT ' . implode(',', $partes)));
    }

    public static function serializar(string $tabela, array $linha): array {
        foreach ($linha as $c => $v) if ($v !== null && isset(self::BLOBS["$tabela.$c"])) $linha[$c] = ['$b64' => base64_encode($v)];
        return $linha;
    }
    public static function desserializar(array $linha): array {
        foreach ($linha as $c => $v) if (is_array($v) && isset($v['$b64'])) $linha[$c] = base64_decode($v['$b64'], true);
        return $linha;
    }
}

/** Operações de uma transação, anotadas para o evento. */
final class Tx {
    /** @var list<array> */ public array $ops = [];
    public function __construct(public readonly Banco $db, private ?\Closure $descarregar = null) {}

    private function anotar(array $op): void {
        $this->ops[] = $op;
        if ($this->descarregar !== null && count($this->ops) >= Banco::$opsPorEvento) { ($this->descarregar)($this->ops); $this->ops = []; }
    }

    private static function pk(string $tabela): array {
        if (!isset(Banco::TABELAS[$tabela])) throw new ErroFeedback('tabela_desconhecida', $tabela);
        return Banco::TABELAS[$tabela];
    }

    private function ler(string $tabela, array $chave): array {
        $w = implode(' AND ', array_map(fn($c) => "$c = ?", array_keys($chave)));
        $l = $this->db->linha("SELECT * FROM $tabela WHERE $w", array_values($chave));
        if ($l === null) throw new ErroFeedback('linha_sumiu', "$tabela sem a linha depois da escrita");
        return $l;
    }

    public function ins(string $tabela, array $linha): int {
        $pk = self::pk($tabela);
        $cols = array_keys($linha);
        $st = $this->db->pdo->prepare("INSERT INTO $tabela (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        foreach (array_values($linha) as $i => $v) $st->bindValue($i + 1, $v, self::tipo($tabela, $cols[$i], $v));
        $st->execute();
        $id = (int)$this->db->pdo->lastInsertId();
        $chave = [];
        foreach ($pk as $c) $chave[$c] = array_key_exists($c, $linha) ? $linha[$c] : $id;
        $this->anotar(['op' => 'ins', 't' => $tabela, 'l' => Banco::serializar($tabela, $this->ler($tabela, $chave))]);
        return $id;
    }

    /** Atualiza exatamente UMA linha. $condicao extra (ex.: versao) vira 409 estado_mudou se não bater. */
    public function upd(string $tabela, array $chave, array $mudancas, array $condicao = []): void {
        self::pk($tabela);
        $set = implode(',', array_map(fn($c) => "$c = ?", array_keys($mudancas)));
        $onde = array_merge($chave, $condicao);
        $w = implode(' AND ', array_map(fn($c) => "$c = ?", array_keys($onde)));
        $st = $this->db->pdo->prepare("UPDATE $tabela SET $set WHERE $w");
        $i = 1;
        foreach ($mudancas as $c => $v) $st->bindValue($i++, $v, self::tipo($tabela, $c, $v));
        foreach ($onde as $v) $st->bindValue($i++, $v, is_int($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        $st->execute();
        if ($st->rowCount() !== 1) throw new ErroFeedback('estado_mudou', "$tabela não atualizada (mudou antes)", ['chave' => $chave]);
        $this->anotar(['op' => 'upd', 't' => $tabela, 'l' => Banco::serializar($tabela, $this->ler($tabela, $chave))]);
    }

    /**
     * Apaga exatamente UMA linha. $condicaoSql (opcional) é REVALIDADA no próprio DELETE, dentro da transação:
     * se a linha deixou de cumprir a condição (ex.: avaliação que voltou a ficar ativa), nada é apagado e
     * devolve false (correção 2 do Codex). Sem condição, linha ausente é erro.
     */
    public function del(string $tabela, array $chave, ?string $condicaoSql = null, array $parametros = []): bool {
        self::pk($tabela);
        $w = implode(' AND ', array_map(fn($c) => "$c = ?", array_keys($chave)));
        if ($condicaoSql !== null) $w .= " AND ($condicaoSql)";
        $st = $this->db->pdo->prepare("DELETE FROM $tabela WHERE $w");
        $st->execute(array_merge(array_values($chave), $parametros));
        $n = $st->rowCount();
        if ($n === 0 && $condicaoSql !== null) return false;
        if ($n !== 1) throw new ErroFeedback('estado_mudou', "$tabela: linha para apagar não existe", ['chave' => $chave]);
        $this->anotar(['op' => 'del', 't' => $tabela, 'k' => $chave]);
        return true;
    }

    private static function tipo(string $t, string $c, mixed $v): int {
        if ($v === null) return PDO::PARAM_NULL;
        if (isset(Banco::BLOBS["$t.$c"])) return PDO::PARAM_LOB;
        return is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR;
    }

    /** Reaplica uma operação de um evento (recuperação). Usa os mesmos comandos, então os gatilhos validam igual. */
    public static function reaplicar(Banco $db, array $op): void {
        $t = $op['t']; $pk = self::pk($t);
        if ($op['op'] === 'del') {
            $w = implode(' AND ', array_map(fn($c) => "$c = ?", array_keys($op['k'])));
            $st = $db->pdo->prepare("DELETE FROM $t WHERE $w"); $st->execute(array_values($op['k']));
            if ($st->rowCount() !== 1) throw new ErroFeedback('reaplicar', "del sem linha em $t");
            return;
        }
        $l = Banco::desserializar($op['l']);
        $cols = array_keys($l);
        if ($op['op'] === 'ins') {
            $st = $db->pdo->prepare("INSERT INTO $t (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
            foreach (array_values($l) as $i => $v) $st->bindValue($i + 1, $v, self::tipo($t, $cols[$i], $v));
            $st->execute();
            return;
        }
        $sem = array_values(array_diff($cols, $pk));
        $st = $db->pdo->prepare("UPDATE $t SET " . implode(',', array_map(fn($c) => "$c = ?", $sem)) . ' WHERE ' . implode(' AND ', array_map(fn($c) => "$c = ?", $pk)));
        $i = 1;
        foreach ($sem as $c) $st->bindValue($i++, $l[$c], self::tipo($t, $c, $l[$c]));
        foreach ($pk as $c) $st->bindValue($i++, $l[$c], is_int($l[$c]) ? PDO::PARAM_INT : PDO::PARAM_STR);
        $st->execute();
        if ($st->rowCount() !== 1) throw new ErroFeedback('reaplicar', "upd sem linha em $t");
    }
}
