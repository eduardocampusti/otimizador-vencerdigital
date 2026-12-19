<?php
declare(strict_types=1);
/**
 * Painel F3 — backup e manutenção (D18). Usado pelo painel (botões do dono) e pela tarefa agendada
 * ferramentas/manutencao.php. Nada aqui restaura por cima do banco em uso: o ensaio de recuperação trabalha
 * numa pasta própria, confere tudo e é apagado no fim (promover continua manual e fora do painel).
 */
namespace Otz\Painel;

use Otz\Feedback\{Backup, Eventos, Limites, Pacote, Recuperacao, Retencao, U};

final class Manutencao {
    public function __construct(private readonly Painel $pn) {}
    private function d(): string { return $this->pn->cfg->dados; }

    /** Backup local consistente (VACUUM INTO) + conferência contra o manifesto. */
    public function backup(string $rotulo = 'painel'): array {
        $m = Backup::fazer($this->pn->fb()->db, $this->d() . '/backups', $this->pn->relogio, $rotulo);
        return $this->registrarVerificacao($this->d() . '/backups/' . $m['arquivo']);
    }

    public function verificarUltimo(): array {
        $l = glob($this->d() . '/backups/feedback-*.sqlite') ?: [];
        usort($l, fn($a, $b) => filemtime($b) <=> filemtime($a) ?: strcmp($b, $a));
        if (!$l) throw new \Otz\Feedback\ErroFeedback('sem_backup', 'Nenhum backup local para conferir.');
        return $this->registrarVerificacao($l[0]);
    }

    private function registrarVerificacao(string $arq): array {
        try { $m = Backup::verificar($arq); $r = ['ok' => true, 'arquivo' => basename($arq), 'sha256' => $m['sha256'], 'ultimo_seq' => $m['ultimo_seq'], 'feito_em' => $m['feito_em']]; }
        catch (\Throwable $t) { $r = ['ok' => false, 'arquivo' => basename($arq), 'erro' => $t instanceof \Otz\Feedback\ErroFeedback ? $t->codigo : 'falha']; }
        $r['verificado_em'] = $this->pn->agora();
        $this->pn->definirEstado('backup_verificado', json_encode($r, JSON_UNESCAPED_SLASHES));
        return $r;
    }

    /**
     * Pacote externo semanal (D18): backup novo + eventos + referências, cifrado para a CHAVE PÚBLICA do dono
     * (dados/chaves/backup-publica.key). O servidor gera mas não abre. Recomendação: 4 cópias em lugares diferentes.
     */
    public function pacote(string $admin): array {
        $pub = $this->d() . '/chaves/backup-publica.key';
        if (!is_file($pub)) throw new \Otz\Feedback\ErroFeedback('sem_chave_publica', 'Falta a chave pública do pacote (dados/chaves/backup-publica.key).');
        $chave = (string)file_get_contents($pub);
        if (strlen($chave) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) $chave = (string)base64_decode(trim($chave), true);
        if (strlen($chave) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) throw new \Otz\Feedback\ErroFeedback('sem_chave_publica', 'Chave pública inválida.');
        $v = $this->backup('pacote');
        if (!$v['ok']) throw new \Otz\Feedback\ErroFeedback('backup_invalido', 'O backup novo não passou na conferência; pacote não gerado.');
        $dir = $this->d() . '/backups/externos';
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        $nome = 'pacote-' . $this->pn->relogio->agora()->format('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.otzpack';
        $g = Pacote::gerar($this->d() . '/backups/' . $v['arquivo'], $this->d() . '/eventos', $this->d() . '/referencias', $chave, "$dir/$nome");
        $r = ['arquivo' => $nome, 'sha256' => hash_file('sha256', "$dir/$nome"), 'bytes' => $g['bytes'], 'arquivos' => $g['arquivos'],
            'gerado_em' => $this->pn->agora(), 'admin' => $admin, 'backup' => $v['arquivo']];
        $this->pn->definirEstado('pacote_ultimo', json_encode($r, JSON_UNESCAPED_SLASHES));
        // mantém só os 3 pacotes mais recentes no servidor (o lugar deles é fora daqui)
        $l = glob("$dir/pacote-*.otzpack") ?: []; rsort($l);
        foreach (array_slice($l, 3) as $velho) @unlink($velho);
        return $r;
    }

    public function caminhoPacote(string $nome): ?string {
        if (!preg_match('/^pacote-\d{8}-\d{6}-[0-9a-f]{6}\.otzpack$/', $nome)) return null;
        $c = $this->d() . "/backups/externos/$nome";
        return is_file($c) ? $c : null;
    }

    /** Ensaio de recuperação: usa o último backup + eventos exportados numa pasta descartável; nunca substitui nada. */
    public function ensaio(): array {
        $l = glob($this->d() . '/backups/feedback-*.sqlite') ?: [];
        usort($l, fn($a, $b) => filemtime($b) <=> filemtime($a) ?: strcmp($b, $a));
        $tr = $this->d() . '/ensaio-' . bin2hex(random_bytes(4));
        try {
            if (!$l) { $r = ['situacao' => 'interrompido', 'motivo' => 'sem_backup']; }
            else {
                $x = Recuperacao::recuperar(['original' => $this->pn->cfg->feedbackSqlite(), 'trabalho' => $tr, 'backup' => $l[0],
                    'fontes' => [$this->d() . '/eventos'], 'referencias' => glob($this->d() . '/referencias/referencia-*.json') ?: [],
                    'cifra' => $this->pn->fb()->cifra, 'relogio' => $this->pn->relogio, 'ambiente' => $this->pn->cfg->ambiente]);
                $r = ["situacao" => $x["situacao"], "motivo" => $x["motivo"] ?? null, "detalhe" => $x["detalhe"] ?? null, 'ultimo_seq' => $x['ultimo_seq'] ?? null,
                    'backup' => basename($l[0]), 'eventos_atual' => (int)$this->pn->fb()->db->valor('SELECT ultimo_seq FROM eventos_contador WHERE id = 1')];
            }
        } finally { self::rmrf($tr); }
        $r['feito_em'] = $this->pn->agora();
        $this->pn->definirEstado('recuperacao_ensaio', json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $r;
    }

    /** Rotina (tarefa agendada diária e botão do dono): exporta eventos, limpa prazos, limites e backups antigos, faz backup. */
    public function rodar(): array {
        $fb = $this->pn->fb(); $r = [];
        $r['exportacao'] = Eventos::exportar($fb->db, $fb->cifra, $this->pn->relogio, 'disco_local', $this->d() . '/eventos', $this->d() . '/referencias');
        $r['retencao'] = Retencao::limpar($fb, ['otimizador' => $this->d() . '/otimizador.sqlite']);
        $this->pn->definirEstado('retencao_ultima', $this->pn->agora());
        $r['limites'] = $this->pn->limites()->limpar();
        $r['backup'] = $this->backup('diario');
        // Só descartar o histórico antigo após uma nova cópia conferida.
        $r['retencao']['arquivos_eventos'] = 0;
        $r['backups_antigos'] = 0;
        if ($r['backup']['ok']) {
            $r['retencao']['arquivos_eventos'] = Eventos::limparArquivos($this->d() . '/eventos', $this->pn->relogio);
            $r['backups_antigos'] = Backup::limpar($this->d() . '/backups', $this->pn->relogio);
        }
        return $r;
    }

    public static function rmrf(string $d): void {
        if (!is_dir($d)) return;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f)
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        rmdir($d);
    }
}
