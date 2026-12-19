<?php
declare(strict_types=1);
/**
 * Painel do Otimizador — F3. Núcleo: configuração, bancos, administradores, sessão, CSRF, permissões.
 *
 * Bancos:
 *  - feedback.sqlite (API v2): feedbacks, respostas, histórico e auditoria_admin (toda ação do painel é auditada
 *    NA MESMA transação da própria ação, com evento e backup como o resto);
 *  - otimizador.sqlite (v1, pelo _base.php original): contagem anônima de uso e "Meus PCs" (preservados);
 *  - painel.sqlite (novo, operacional, fora de evento e de backup): contas da equipe (separadas das contas de
 *    quem avalia), sessões do painel, cópias do pacote externo. Perdido, o dono recria pelo PRIMEIRO-ACESSO.txt.
 * Tentativas de entrada erradas são contadas por ORIGEM (HMAC do IP com chave diária, 48 h, limites.sqlite):
 * quem erra a senha de uma rede não bloqueia o dono em outra (proteção contra bloqueio global).
 */
namespace Otz\Painel;

use Otz\Feedback\{Banco, Cifra, Configuracao, ErroFeedback, ErroHttp, Feedback, Limites, Relogio, U};
use PDO;

require_once dirname(__DIR__) . '/api/v2/_tudo.php';

final class Painel {
    public const INATIVIDADE = 'PT2H';      // sai depois de 2 h sem uso
    public const MAXIMO = 'PT12H';          // sessão nunca passa de 12 h
    public const REAUT = 'PT10M';           // senha de novo vale 10 min para ações sensíveis
    public const PAPEIS = ['dono' => 'Dono', 'moderador' => 'Moderação'];
    /** O que cada papel pode fazer. O dono pode tudo. */
    public const PERMISSOES = [
        'moderador' => ['ver', 'moderar', 'responder', 'atendimento', 'anotar', 'marcar_teste', 'propria_sessao'],
    ];
    public const LIMITES = [
        // progressivo por origem: 5 erros em 15 min, 10 em 1 h, 20 no dia
        'painel_login' => [['origem', 5, 900, 'limite_origem'], ['origem', 10, 3600, 'limite_origem'], ['origem', 20, 86400, 'limite_origem']],
        'painel_reaut' => [['origem', 5, 900, 'limite_origem'], ['origem', 10, 3600, 'limite_origem']],
    ];

    public readonly Configuracao $cfg;
    public readonly Relogio $relogio;
    private ?Feedback $fb = null;
    private ?PDO $p = null;
    private ?PDO $v1 = null;
    private ?Limites $lim = null;
    public ?array $admin = null;
    public ?array $sessao = null;
    public array $novosCookies = [];

    public function __construct(?Configuracao $cfg = null) {
        $this->cfg = $cfg ?? Configuracao::doAmbiente();
        $this->relogio = $this->cfg->relogio();
    }

    public function agora(): string { return U::agora($this->relogio); }
    public function fb(): Feedback {
        if ($this->fb) return $this->fb;
        $cifra = new Cifra($this->cfg->dados . '/chaves');
        $db = Banco::abrir($this->cfg->feedbackSqlite(), $this->cfg->ambiente);
        $tok = (string)$db->valor("SELECT valor FROM config WHERE chave = 'conferencia_chave'");
        if (!$tok || !Cifra::conferirToken($cifra, $tok)) throw new ErroFeedback('chave_errada', 'As chaves não são as deste banco');
        return $this->fb = new Feedback($db, $cifra, $this->relogio);
    }
    public function limites(): Limites { return $this->lim ??= new Limites($this->cfg->dados, $this->relogio, self::LIMITES + (array)($this->cfg->c['limites'] ?? [])); }

    /** otimizador.sqlite pelo _base.php ORIGINAL (mesmo banco, mesmas funções da 2.2.9). */
    public function v1(): PDO {
        if ($this->v1) return $this->v1;
        if (!function_exists('banco')) {
            if (!getenv('OTIMIZADOR_DADOS')) putenv('OTIMIZADOR_DADOS=' . $this->cfg->dados);
            require_once dirname(__DIR__) . '/api/_base.php';
        }
        return $this->v1 = \banco();
    }

    /** painel.sqlite: criado na primeira vez, sempre sob a trava de caminho do ambiente. */
    public function p(): PDO {
        if ($this->p) return $this->p;
        $arq = $this->cfg->dados . '/painel.sqlite';
        Banco::validarCaminho($arq, $this->cfg->ambiente);
        $p = new PDO('sqlite:' . $arq, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5]);
        $p->exec('PRAGMA busy_timeout = 5000'); $p->exec('PRAGMA journal_mode = WAL'); $p->exec('PRAGMA foreign_keys = ON'); $p->exec('PRAGMA secure_delete = ON');
        $p->exec("CREATE TABLE IF NOT EXISTS admins (id INTEGER PRIMARY KEY, login TEXT NOT NULL UNIQUE, nome TEXT NOT NULL,
            papel TEXT NOT NULL CHECK (papel IN ('dono','moderador')), hash TEXT NOT NULL, ativo INTEGER NOT NULL DEFAULT 1 CHECK (ativo IN (0,1)),
            criado_em TEXT NOT NULL, senha_em TEXT NOT NULL)");
        $p->exec("CREATE TABLE IF NOT EXISTS sessoes (id_hash TEXT PRIMARY KEY, admin_id INTEGER NOT NULL REFERENCES admins(id) ON DELETE CASCADE,
            csrf TEXT NOT NULL, criada_em TEXT NOT NULL, ultimo_uso TEXT NOT NULL, expira_em TEXT NOT NULL, reaut_em TEXT, aviso TEXT)");
        $p->exec("CREATE TABLE IF NOT EXISTS copias (id INTEGER PRIMARY KEY, pacote_sha TEXT NOT NULL, local TEXT NOT NULL, marcado_em TEXT NOT NULL, admin TEXT NOT NULL)");
        $p->exec("CREATE TABLE IF NOT EXISTS estado (chave TEXT PRIMARY KEY, valor TEXT NOT NULL)");
        @chmod($arq, 0600);
        return $this->p = $p;
    }
    public function estado(string $k): ?string { $st = $this->p()->prepare('SELECT valor FROM estado WHERE chave = ?'); $st->execute([$k]); $v = $st->fetchColumn(); return $v === false ? null : $v; }
    public function definirEstado(string $k, string $v): void { $this->p()->prepare('INSERT INTO estado (chave, valor) VALUES (?,?) ON CONFLICT(chave) DO UPDATE SET valor = excluded.valor')->execute([$k, $v]); }

    // ------------------------------------------------------------------ pedido

    public function ip(): string {
        if ($this->cfg->ambiente !== 'producao' && !empty($this->cfg->c['ip_de_teste']) && isset($_SERVER['HTTP_X_TESTE_IP'])) return (string)$_SERVER['HTTP_X_TESTE_IP'];
        return (string)($_SERVER['REMOTE_ADDR'] ?? '');
    }
    public function origemPermitida(): bool {
        $o = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($o !== null) return in_array($o, $this->cfg->origens(), true);
        return ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin';
    }

    // ------------------------------------------------------------------ administradores

    public function temAdmins(): bool { return (bool)$this->p()->query('SELECT 1 FROM admins LIMIT 1')->fetchColumn(); }
    public static function validarSenha(string $s): void {
        if (mb_strlen($s) < 12) throw new ErroFeedback('senha_fraca', 'A senha precisa ter pelo menos 12 caracteres.');
        if (mb_strlen($s) > 200) throw new ErroFeedback('senha_fraca', 'Senha longa demais.');
    }
    public static function validarLogin(string $l): string {
        $l = strtolower(trim($l));
        if (!preg_match('/^[a-z][a-z0-9._-]{2,31}$/', $l)) throw new ErroFeedback('login_invalido', 'Use de 3 a 32 letras minúsculas, números, ponto, hífen ou sublinhado.');
        return $l;
    }
    public static function hashSenha(string $s): string { return password_hash($s, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT); }

    public function criarAdmin(string $login, string $nome, string $papel, ?string $senha, ?string $hashPronto = null): int {
        $login = self::validarLogin($login);
        $nome = trim($nome);
        if ($nome === '' || mb_strlen($nome) > 60 || preg_match('/[\x00-\x1F]/u', $nome)) throw new ErroFeedback('nome_invalido', 'Nome de 1 a 60 caracteres.');
        if (!isset(self::PAPEIS[$papel])) throw new ErroFeedback('valor_invalido', 'papel');
        if ($hashPronto === null) { self::validarSenha((string)$senha); $hashPronto = self::hashSenha((string)$senha); }
        try {
            $this->p()->prepare('INSERT INTO admins (login, nome, papel, hash, criado_em, senha_em) VALUES (?,?,?,?,?,?)')
                ->execute([$login, $nome, $papel, $hashPronto, $this->agora(), $this->agora()]);
        } catch (\PDOException $e) { if (str_contains($e->getMessage(), 'UNIQUE')) throw new ErroFeedback('login_existente', 'Este usuário já existe.'); throw $e; }
        return (int)$this->p()->lastInsertId();
    }
    public function adminPorLogin(string $login): ?array { $st = $this->p()->prepare('SELECT * FROM admins WHERE login = ?'); $st->execute([strtolower(trim($login))]); return $st->fetch() ?: null; }
    public function admins(): array { return $this->p()->query('SELECT id, login, nome, papel, ativo, criado_em, senha_em FROM admins ORDER BY papel, login')->fetchAll(); }

    /** O dono ativo nunca fica sem acesso: não dá para desativar nem rebaixar o último dono. */
    public function mudarAdmin(int $id, array $campos): void {
        $a = $this->p()->query('SELECT * FROM admins WHERE id = ' . $id)->fetch() ?: throw new ErroFeedback('nao_encontrado');
        $ficaDono = ($campos['papel'] ?? $a['papel']) === 'dono' && ($campos['ativo'] ?? (int)$a['ativo']) === 1;
        if ($a['papel'] === 'dono' && (int)$a['ativo'] === 1 && !$ficaDono) {
            $outros = (int)$this->p()->query("SELECT count(*) FROM admins WHERE papel = 'dono' AND ativo = 1 AND id <> $id")->fetchColumn();
            if ($outros === 0) throw new ErroFeedback('ultimo_dono', 'Não dá para desativar ou rebaixar o único dono.');
        }
        $sets = []; $vals = [];
        foreach ($campos as $k => $v) { if (!in_array($k, ['papel', 'ativo', 'hash', 'senha_em', 'nome'], true)) continue; $sets[] = "$k = ?"; $vals[] = $v; }
        $vals[] = $id;
        $this->p()->prepare('UPDATE admins SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
        if (isset($campos['ativo']) && $campos['ativo'] === 0 || isset($campos['hash'])) $this->p()->prepare('DELETE FROM sessoes WHERE admin_id = ?')->execute([$id]);
    }

    public function pode(string $acao): bool {
        if (!$this->admin) return false;
        if ($this->admin['papel'] === 'dono') return true;
        return in_array($acao, self::PERMISSOES[$this->admin['papel']] ?? [], true);
    }
    public function exigir(string $acao): void { if (!$this->pode($acao)) throw new ErroFeedback('sem_permissao', 'Seu perfil não pode fazer isso.'); }
    public function auditoria(array $mais = []): array { return ['admin' => $this->admin['login'] ?? '?'] + $mais; }

    // ------------------------------------------------------------------ sessão

    public function nomeCookie(): string { return $this->cfg->cookieSeguro() ? '__Host-otz_painel' : 'otz_painel'; }
    private function cookie(string $valor, int $maxAge): string {
        return $this->nomeCookie() . '=' . $valor . '; Path=/; ' . ($this->cfg->cookieSeguro() ? 'Secure; ' : '') . 'HttpOnly; SameSite=Strict' . ($maxAge >= 0 ? "; Max-Age=$maxAge" : '');
    }
    public static function hashId(string $id): string { return hash('sha256', 'painel|' . $id); }

    /** Carrega a sessão do cookie. Inatividade de 2 h ou 12 h no total = sai (e registra). */
    public function carregarSessao(): void {
        $v = $_COOKIE[$this->nomeCookie()] ?? null;
        if (!is_string($v) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $v)) return;
        $st = $this->p()->prepare('SELECT s.*, a.login, a.nome, a.papel, a.ativo FROM sessoes s JOIN admins a ON a.id = s.admin_id WHERE s.id_hash = ?');
        $st->execute([self::hashId($v)]);
        $s = $st->fetch();
        if (!$s) { $this->novosCookies[] = $this->cookie('', 0); return; }
        $agora = $this->relogio->agora();
        $inativa = (new \DateTimeImmutable($s['ultimo_uso']))->add(new \DateInterval(self::INATIVIDADE)) <= $agora;
        $vencida = new \DateTimeImmutable($s['expira_em']) <= $agora;
        if ($inativa || $vencida || (int)$s['ativo'] !== 1) {
            $this->p()->prepare('DELETE FROM sessoes WHERE id_hash = ?')->execute([$s['id_hash']]);
            $this->novosCookies[] = $this->cookie('', 0);
            try { $this->fb()->auditar($s['login'], 'sessao_expirada', null, ['motivo' => $inativa ? 'inatividade' : ((int)$s['ativo'] !== 1 ? 'conta_desativada' : 'limite_total')]); } catch (\Throwable) {}
            $this->avisoSaida = $inativa ? 'Sua sessão terminou depois de 2 horas sem uso. Entre de novo.' : 'Sua sessão terminou. Entre de novo.';
            return;
        }
        $this->p()->prepare('UPDATE sessoes SET ultimo_uso = ? WHERE id_hash = ?')->execute([U::data($agora), $s['id_hash']]);
        $this->sessao = $s; $this->sessao['id_cookie'] = $v;
        $this->admin = ['id' => (int)$s['admin_id'], 'login' => $s['login'], 'nome' => $s['nome'], 'papel' => $s['papel']];
    }
    public ?string $avisoSaida = null;

    public function iniciarSessao(array $admin): void {
        $id = U::b64url(random_bytes(32));
        $agora = $this->relogio->agora();
        $this->p()->prepare('INSERT INTO sessoes (id_hash, admin_id, csrf, criada_em, ultimo_uso, expira_em, reaut_em) VALUES (?,?,?,?,?,?,?)')
            ->execute([self::hashId($id), (int)$admin['id'], U::b64url(random_bytes(24)), U::data($agora), U::data($agora),
                U::data($agora->add(new \DateInterval(self::MAXIMO))), U::data($agora)]);
        $this->novosCookies[] = $this->cookie($id, -1);   // cookie de sessão do navegador (some ao fechar)
    }
    public function encerrarSessao(): void {
        if ($this->sessao) $this->p()->prepare('DELETE FROM sessoes WHERE id_hash = ?')->execute([$this->sessao['id_hash']]);
        $this->novosCookies[] = $this->cookie('', 0);
        $this->sessao = null; $this->admin = null;
    }
    public function encerrarOutras(): int {
        $st = $this->p()->prepare('DELETE FROM sessoes WHERE admin_id = ? AND id_hash <> ?'); $st->execute([$this->admin['id'], $this->sessao['id_hash']]);
        return $st->rowCount();
    }
    public function sessoesDoAdmin(): array {
        $st = $this->p()->prepare('SELECT id_hash, criada_em, ultimo_uso, expira_em FROM sessoes WHERE admin_id = ? ORDER BY ultimo_uso DESC');
        $st->execute([$this->admin['id']]); return $st->fetchAll();
    }
    public function csrf(): string { return (string)($this->sessao['csrf'] ?? ''); }
    /** CSRF antes de entrar (duplo envio: cookie próprio + campo do formulário) e conferência de origem. */
    public function csrfEntrada(): string {
        $n = $this->nomeCookie() . '_pre';
        $v = $_COOKIE[$n] ?? null;
        if (!is_string($v) || !preg_match('/^[A-Za-z0-9_-]{32}$/', $v)) {
            $v = U::b64url(random_bytes(24));
            $this->novosCookies[] = $n . '=' . $v . '; Path=/; ' . ($this->cfg->cookieSeguro() ? 'Secure; ' : '') . 'HttpOnly; SameSite=Strict';
            $_COOKIE[$n] = $v;
        }
        return $v;
    }
    public function csrfEntradaOk(): bool {
        $v = $_COOKIE[$this->nomeCookie() . '_pre'] ?? null;
        return is_string($v) && is_string($_POST['csrf'] ?? null) && hash_equals($v, $_POST['csrf']) && $this->origemPermitida();
    }
    public function csrfOk(): bool { return $this->sessao && is_string($_POST['csrf'] ?? null) && hash_equals($this->sessao['csrf'], $_POST['csrf']); }
    public function reautRecente(): bool {
        return $this->sessao && $this->sessao['reaut_em'] && (new \DateTimeImmutable($this->sessao['reaut_em']))->add(new \DateInterval(self::REAUT)) > $this->relogio->agora();
    }
    public function marcarReaut(): void {
        $this->p()->prepare('UPDATE sessoes SET reaut_em = ? WHERE id_hash = ?')->execute([$this->agora(), $this->sessao['id_hash']]);
        $this->sessao['reaut_em'] = $this->agora();
    }
    /** Aviso de uma vez só (padrão: grava, redireciona, mostra). */
    public function avisar(string $tipo, string $texto): void {
        if (!$this->sessao) return;
        $this->p()->prepare('UPDATE sessoes SET aviso = ? WHERE id_hash = ?')->execute([json_encode([$tipo, $texto], JSON_UNESCAPED_UNICODE), $this->sessao['id_hash']]);
    }
    public function tirarAviso(): ?array {
        if (!$this->sessao || !$this->sessao['aviso']) return null;
        $this->p()->prepare('UPDATE sessoes SET aviso = NULL WHERE id_hash = ?')->execute([$this->sessao['id_hash']]);
        $a = json_decode($this->sessao['aviso'], true); $this->sessao['aviso'] = null; return $a;
    }

    // ------------------------------------------------------------------ entrar (com limite progressivo por origem)

    /**
     * Confere usuário e senha. Erro conta no limite da ORIGEM (nunca bloqueia a conta para todo mundo).
     * O tempo da resposta é parecido com usuário existente ou não (password_verify sempre roda).
     */
    public function entrar(string $login, string $senha, string $op = 'painel_login'): array {
        $this->limites()->registrar($op, ['origem' => $this->ip()], true);   // só confere: já passou do limite?
        $a = $this->adminPorLogin($login);
        $hash = $a['hash'] ?? self::hashSenha(random_bytes(16));   // mesmo custo com usuário inexistente
        $ok = password_verify($senha, $hash) && $a !== null && (int)$a['ativo'] === 1;
        if (!$ok) {
            $this->limites()->registrar($op, ['origem' => $this->ip()]);
            try { $this->fb()->auditar($a ? $a['login'] : '(desconhecido)', $op === 'painel_login' ? 'login_falhou' : 'reautenticacao_falhou', null); } catch (\Throwable) {}
            throw new ErroFeedback('senha_errada', 'Usuário ou senha incorretos.');
        }
        if (password_needs_rehash($a['hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT))
            $this->p()->prepare('UPDATE admins SET hash = ? WHERE id = ?')->execute([self::hashSenha($senha), (int)$a['id']]);
        return $a;
    }
}

// ------------------------------------------------------------------ utilidades de tela

function h(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function local(?string $utc, string $fmt = 'd/m/Y H:i'): string {
    if (!$utc) return '—';
    return (new \DateTimeImmutable($utc))->setTimezone(new \DateTimeZone('America/Bahia'))->format($fmt);
}
function estrelas(?int $n): string {
    if ($n === null) return '<span class="suave">—</span>';
    return '<span class="estrelas" aria-label="' . $n . ' de 5">' . str_repeat('★', $n) . '<span class="vazia">' . str_repeat('★', 5 - $n) . '</span></span>';
}
function trecho(string $t, int $n = 90): string { $t = trim(preg_replace('/\s+/u', ' ', $t) ?? ''); return mb_strlen($t) > $n ? mb_substr($t, 0, $n - 1) . '…' : $t; }
/** Classe de largura/altura em passos de 5% (o CSP não deixa estilo embutido na página). */
function pct(float|int $n, float|int $max): string { return 'v-' . (int)(round(100 * $n / max(1, $max) / 5) * 5); }
function num(float|int|null $v, int $casas = 0): string { return $v === null ? '—' : number_format((float)$v, $casas, ',', '.'); }

const NOMES = [
    'tipo' => ['avaliacao' => 'Avaliação', 'sugestao' => 'Sugestão', 'problema' => 'Problema', 'reclamacao' => 'Reclamação', 'elogio' => 'Elogio'],
    'publicacao' => ['privada' => 'Privada', 'pendente' => 'Aguardando moderação', 'publicada' => 'Publicada', 'publicada_sem_texto' => 'Publicada sem texto',
        'oculta' => 'Oculta', 'substituida' => 'Substituída', 'retirada' => 'Retirada'],
    'atendimento' => ['recebido' => 'Recebido', 'em_analise' => 'Em análise', 'planejado' => 'Planejado', 'em_desenvolvimento' => 'Em desenvolvimento',
        'implementado' => 'Implementado', 'respondido' => 'Respondido', 'resolvido' => 'Resolvido', 'encerrado' => 'Encerrado'],
    'origem' => ['app' => 'App', 'app_v1' => 'App 2.2.x', 'site' => 'Site'],
    'motivo' => ['spam' => 'Propaganda ou spam', 'ofensa' => 'Linguagem ofensiva', 'dados_pessoais' => 'Dados pessoais', 'ilegal' => 'Conteúdo ilegal',
        'fora_do_tema' => 'Não fala do Otimizador', 'duplicada' => 'Avaliação repetida', 'conflito_de_interesse' => 'Conflito de interesse'],
    'exclusao' => ['pedido_do_titular' => 'Pedido da pessoa', 'spam' => 'Spam', 'dados_pessoais' => 'Dados pessoais no texto', 'registro_de_teste' => 'Registro de teste',
        'duplicado' => 'Duplicado', 'ilegal' => 'Conteúdo ilegal'],
];
function nome(string $grupo, ?string $v): string { return $v === null ? '—' : (NOMES[$grupo][$v] ?? $v); }
