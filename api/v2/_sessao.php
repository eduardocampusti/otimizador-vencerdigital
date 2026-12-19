<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * Sessões do site (Arquitetura 6.3). O cookie leva 32 bytes aleatórios; o banco guarda só o SHA-256.
 *  - __Host-otz_sessao: Secure, HttpOnly, SameSite=Lax, Path=/, sem Domain;
 *  - validade: 30 dias no máximo e 7 dias sem uso; a renovação (ultimo_uso, expira_em) é gravada no máximo
 *    uma vez por hora, para não gerar uma escrita por pedido; vencida = inexistente mesmo antes da limpeza;
 *  - login troca o identificador (sessão nova, antiga apagada) na MESMA transação, levando o rascunho;
 *  - csrf: 32 bytes por sessão, exigido no corpo de todo POST/PUT/DELETE que chega com o cookie.
 */
final class Sessoes {
    public const COOKIE = '__Host-otz_sessao';
    public const MAX = 'P30D';
    public const OCIOSA = 'P7D';

    public function __construct(private readonly Feedback $fb) {}

    public static function hashId(string $id): string { return hash('sha256', 'sessao|' . $id); }

    /** Sessão válida do cookie (ou null). Renova se o último uso tem mais de 1 h. */
    public function doCookie(?string $valor): ?array {
        if ($valor === null || !preg_match('/^[A-Za-z0-9_-]{43}$/', $valor)) return null;
        $h = self::hashId($valor);
        $s = $this->fb->db->linha('SELECT * FROM sessoes WHERE id_hash = ?', [$h]);
        if ($s === null || $s['expira_em'] <= $this->fb->agora()) return null;
        $s['dados'] = json_decode($s['dados'], true) ?: [];
        $s['id'] = $valor;
        if ($s['ultimo_uso'] < U::data($this->fb->relogio->agora()->sub(new \DateInterval('PT1H')))) {
            $novo = min(Prazos::somar($s['criada_em'], self::MAX), U::mais($this->fb->relogio, self::OCIOSA));
            $this->fb->escrever('sessao_renovada', 's', function (Tx $tx) use ($h, $novo) {
                // F7: renovar uma sessão autenticada também atualiza a atividade da conta.
                $id = $tx->db->valor('SELECT usuario_id FROM sessoes WHERE id_hash = ? AND expira_em > ?', [$h, $this->fb->agora()]);
                if ($id) $tx->upd('usuarios', ['id' => (int)$id], ['ultimo_acesso' => $this->fb->agora()]);
                $tx->upd('sessoes', ['id_hash' => $h], ['ultimo_uso' => $this->fb->agora(), 'expira_em' => $novo]);
            });
            $s['ultimo_uso'] = $this->fb->agora(); $s['expira_em'] = $novo;
        }
        return $s;
    }

    public function criar(?int $usuarioId = null, array $dados = []): array {
        $id = U::b64url(random_bytes(32));
        $dados += ['csrf' => U::b64url(random_bytes(32))];
        $agora = $this->fb->agora();
        $s = ['id_hash' => self::hashId($id), 'usuario_id' => $usuarioId, 'dados' => json_encode($dados), 'criada_em' => $agora, 'ultimo_uso' => $agora,
            'expira_em' => U::mais($this->fb->relogio, self::OCIOSA), 'autenticada_em' => $usuarioId ? $agora : null];
        $this->fb->escrever('sessao_criada', 's', fn(Tx $tx) => $tx->ins('sessoes', $s));
        return array_merge($s, ['id' => $id, 'dados' => $dados]);
    }

    public function salvarDados(array $s): void {
        $this->fb->escrever('sessao_dados', 's', function (Tx $tx) use ($s) {
            $tx->upd('sessoes', ['id_hash' => $s['id_hash']], ['dados' => json_encode($s['dados'])]);
        });
    }

    public function apagar(array $s): void {
        $this->fb->escrever('sessao_apagada', 's', function (Tx $tx) use ($s) { $tx->del('sessoes', ['id_hash' => $s['id_hash']], '1 = 1'); });
    }

    /**
     * Fim do login: sessão nova com a conta, antiga apagada, rascunho levado junto (Arquitetura 7.5), tudo numa
     * transação. Se o rascunho já estava autorizado por OUTRA conta, a autorização deixa de valer (volta a aberto).
     */
    public function trocarNoLogin(array $antiga, int $usuarioId, bool $reautenticada = false): array {
        $id = U::b64url(random_bytes(32)); $hNovo = self::hashId($id);
        $dados = ['csrf' => U::b64url(random_bytes(32))];
        if (!empty($antiga['dados']['rascunho'])) $dados['rascunho'] = $antiga['dados']['rascunho'];
        if (!empty($antiga['dados']['vista_em'])) $dados['vista_em'] = $antiga['dados']['vista_em'];
        $agora = $this->fb->agora();
        if ($reautenticada) $dados['reautenticada_em'] = $agora;
        $this->fb->escrever('login', 's', function (Tx $tx) use ($antiga, $usuarioId, $hNovo, $dados, $agora) {
            $tx->ins('sessoes', ['id_hash' => $hNovo, 'usuario_id' => $usuarioId, 'dados' => json_encode($dados), 'criada_em' => $agora, 'ultimo_uso' => $agora,
                'expira_em' => U::mais($this->fb->relogio, self::OCIOSA), 'autenticada_em' => $agora]);
            foreach ($tx->db->linhas('SELECT * FROM rascunhos WHERE sessao_hash = ? OR pareado_sessao_hash = ?', [$antiga['id_hash'], $antiga['id_hash']]) as $r) {
                $m = ['sessao_hash' => $hNovo, 'pareado_sessao_hash' => $r['pareado_sessao_hash'] === $antiga['id_hash'] ? $hNovo : $r['pareado_sessao_hash']];
                if ($r['estado'] === 'autorizado_no_site' && (int)$r['usuario_id'] !== $usuarioId)
                    $m += ['estado' => 'aberto', 'versao' => (int)$r['versao'] + 1] + Ponte::SEM_AUTORIZACAO;
                $tx->upd('rascunhos', ['id_hash' => $r['id_hash']], $m);
            }
            $tx->del('sessoes', ['id_hash' => $antiga['id_hash']], '1 = 1');
            $tx->upd('usuarios', ['id' => $usuarioId], ['ultimo_acesso' => $agora]);
        });
        return array_merge($this->fb->db->linha('SELECT * FROM sessoes WHERE id_hash = ?', [$hNovo]), ['id' => $id, 'dados' => $dados]);
    }

    public static function cookie(string $id, bool $seguro, int $maxAge): string {
        return self::COOKIE . '=' . $id . '; Path=/; ' . ($seguro ? 'Secure; ' : '') . 'HttpOnly; SameSite=Lax; Max-Age=' . $maxAge;
    }
    public static function cookieApagar(bool $seguro): string { return self::COOKIE . '=; Path=/; ' . ($seguro ? 'Secure; ' : '') . 'HttpOnly; SameSite=Lax; Max-Age=0'; }
}
