<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * Ponte app → site (Arquitetura 7, Contrato 8). Rascunho:
 *   criado ──(navegador abre por #r= OU digita o código)──► pareamento_pendente
 *   pareamento_pendente ──(app aprova o número daquela sessão)──► aberto
 *   pareamento_pendente ──(app recusa ou número errado)──► criado (o navegador perde o acesso)
 *   aberto ──(login + nome + autorização no site)──► autorizado_no_site
 *   autorizado_no_site ──(app confirma)──► confirmado (liga à conta, vira pendente) — D15: confirmação no app obrigatória
 *   qualquer não terminal ──(cancelar)──► cancelado;  ──(prazo)──► expirado
 * Prazos: 15 min para sair de 'criado'; 30 min no total. Toda mudança confere 'versao' (409 se mudou).
 * Antes do pareamento aprovado o navegador não vê NADA da avaliação (nem nota, texto, tipo, nem se a conta já
 * tem avaliação). Só a sessão exata que pediu o número (pareado_sessao_hash) vê o conteúdo e autoriza.
 */
final class Ponte {
    public const ALFABETO = 'ACDEFGHJKMNPQRTUVWXY34679';   // sem letras/dígitos parecidos (0 O 1 I L 2 Z 5 S 8 B)
    public const TERMINAIS = ['confirmado', 'cancelado', 'expirado'];
    /** Campos da autorização no site (zerados quando o pareamento recomeça ou a autorização perde a validade). */
    public const SEM_AUTORIZACAO = ['usuario_id' => null, 'nome_escolhido' => null, 'acao' => null, 'substitui_publico_id' => null, 'substitui_versao' => null,
        'nome_conta' => null, 'resumo_confirmacao' => null, 'feedback_versao' => null, 'versao_termo' => null, 'consentido_em' => null];

    public function __construct(private readonly Feedback $fb) {}

    public static function hashSegredo(string $b64): string {
        $b = U::deb64url($b64);
        if ($b === null || strlen($b) !== 32) throw new ErroFeedback('valor_invalido', 'Identificador precisa ter 32 bytes em base64url (43 caracteres)');
        return hash('sha256', 'ponte|' . $b);
    }
    public static function normalizarCodigo(string $c): string { return strtoupper(preg_replace('/[\s-]+/', '', $c) ?? ''); }
    private static function novoCodigo(): string {
        $s = ''; for ($i = 0; $i < 6; $i++) $s .= self::ALFABETO[random_int(0, strlen(self::ALFABETO) - 1)];
        return $s;
    }
    public static function formatarCodigo(string $c): string { return substr($c, 0, 3) . '-' . substr($c, 3); }

    /** Estado efetivo: um rascunho vencido conta como expirado mesmo antes de alguém gravar isso. */
    public function estadoEfetivo(array $r): string {
        if (in_array($r['estado'], self::TERMINAIS, true)) return $r['estado'];
        $agora = $this->fb->agora();
        if ($agora >= $r['expira_em']) return 'expirado';
        if ($r['estado'] === 'criado' && $agora >= Prazos::somar($r['criado_em'], 'PT15M')) return 'expirado';
        return $r['estado'];
    }

    /** Chamado dentro da transação de POST /feedbacks com quer_publicar (feedback + rascunho atômicos). */
    public function criarNaTx(Tx $tx, int $fid, string $rascunhoId, string $segredo): array {
        $idH = self::hashSegredo($rascunhoId); $segH = self::hashSegredo($segredo);
        if ($idH === $segH) throw new ErroFeedback('valor_invalido', 'Identificador e segredo do rascunho precisam ser diferentes');
        if ($tx->db->valor('SELECT 1 FROM rascunhos WHERE id_hash = ? OR segredo_hash = ?', [$idH, $segH])) throw new ErroFeedback('valor_invalido', 'Rascunho já existe');
        do { $codigo = self::novoCodigo(); } while ($tx->db->valor('SELECT 1 FROM rascunhos WHERE codigo = ?', [$codigo]));
        $agora = $this->fb->agora(); $expira = Prazos::somar($agora, 'PT30M');
        $tx->ins('rascunhos', ['id_hash' => $idH, 'segredo_hash' => $segH, 'feedback_id' => $fid, 'codigo' => $codigo, 'estado' => 'criado',
            'versao' => 1, 'criado_em' => $agora, 'expira_em' => $expira]);
        return ['codigo' => self::formatarCodigo($codigo), 'expira_em' => $expira];
    }

    private function porSegredo(string $segredo): array {
        return $this->fb->db->linha('SELECT * FROM rascunhos WHERE segredo_hash = ?', [self::hashSegredo($segredo)]) ?? throw new ErroFeedback('nao_encontrado', 'Rascunho não encontrado');
    }

    /** Muda o rascunho dentro da transação, conferindo versão e estado efetivo. Terminado ou vencido → 410. */
    private function mudar(Tx $tx, array $r, ?int $versao, array $aceitos, array $campos): array {
        $r = $this->conferir($tx, $r, $versao, $aceitos);
        $campos['versao'] = (int)$r['versao'] + 1;
        $tx->upd('rascunhos', ['id_hash' => $r['id_hash']], $campos, ['versao' => (int)$r['versao']]);
        return array_merge($r, $campos);
    }

    /** Confere versão e estado efetivo sem mudar nada (relê a linha dentro da transação). */
    private function conferir(Tx $tx, array $r, ?int $versao, array $aceitos): array {
        $r = $tx->db->linha('SELECT * FROM rascunhos WHERE id_hash = ?', [$r['id_hash']]) ?? throw new ErroFeedback('nao_encontrado');
        $ef = $this->estadoEfetivo($r);
        // vencido conta como expirado já na leitura (a limpeza apaga a linha 24 h depois do prazo)
        if (in_array($ef, self::TERMINAIS, true)) {
            // Arquitetura 7.6: confirmar × confirmar e confirmar × cancelar ao mesmo tempo — o primeiro COMMIT vence e o
            // outro recebe 409 com o estado vencedor (o app trata 'confirmado' como sucesso). Expirado continua 410.
            if (in_array($ef, ['confirmado', 'cancelado'], true) && in_array('autorizado_no_site', $aceitos, true))
                throw new ErroFeedback('estado_mudou', "Já $ef", ['estado' => $ef]);
            throw new ErroFeedback('rascunho_expirado', 'Este pedido terminou', ['estado' => $ef]);
        }
        if ($versao !== null && (int)$r['versao'] !== $versao) throw new ErroFeedback('estado_mudou', 'O rascunho mudou', ['estado' => $ef, 'versao' => (int)$r['versao']]);
        if (!in_array($ef, $aceitos, true)) throw new ErroFeedback('estado_mudou', "Estado atual: $ef", ['estado' => $ef, 'versao' => (int)$r['versao']]);
        return $r;
    }

    // ---------------------------------------------------------------- navegador

    /** Sessão "pareada" morta (apagada ou vencida) libera o rascunho para outro pareamento. */
    private function sessaoViva(?string $h): bool {
        if ($h === null) return false;
        return (bool)$this->fb->db->valor('SELECT 1 FROM sessoes WHERE id_hash = ? AND expira_em > ?', [$h, $this->fb->agora()]);
    }

    /** POST /rascunhos/abrir (pelo fragmento #r=) e POST /rascunhos/parear (pelo código). Sorteia um número novo a cada tentativa. */
    public function pedirPareamento(array $sessao, ?string $rascunhoId, ?string $codigo): array {
        return $this->fb->escrever('rascunho_pareamento', 'r', function (Tx $tx) use ($sessao, $rascunhoId, $codigo) {
            $r = $rascunhoId !== null
                ? $tx->db->linha('SELECT * FROM rascunhos WHERE id_hash = ?', [self::hashSegredo($rascunhoId)])
                : $tx->db->linha('SELECT * FROM rascunhos WHERE codigo = ?', [self::normalizarCodigo((string)$codigo)]);
            if ($r === null) throw new ErroFeedback($rascunhoId !== null ? 'nao_encontrado' : 'codigo_invalido', 'Código ou pedido não encontrado');
            $ef = $this->estadoEfetivo($r);
            if (in_array($ef, ['aberto', 'autorizado_no_site', 'pareamento_pendente'], true) && $r['pareado_sessao_hash'] !== $sessao['id_hash'] && $this->sessaoViva($r['pareado_sessao_hash']))
                throw new ErroFeedback('rascunho_em_uso', 'Aberto em outro navegador');
            if ($r['pareado_sessao_hash'] === $sessao['id_hash'] && in_array($ef, ['aberto', 'autorizado_no_site'], true)) return $r;   // já pareado: nada muda
            $numero = (string)random_int(10, 99);
            return $this->mudar($tx, $r, null, ['criado', 'pareamento_pendente', 'aberto', 'autorizado_no_site'], [
                'estado' => 'pareamento_pendente', 'numero_pareamento' => $numero, 'pareado_sessao_hash' => $sessao['id_hash'], 'sessao_hash' => $sessao['id_hash'],
                ] + self::SEM_AUTORIZACAO);
        });
    }

    /** Rascunho desta sessão (GET /rascunhos/atual), ou null. Só a sessão pareada vê. */
    public function daSessao(array $sessao): ?array {
        $idH = $sessao['dados']['rascunho'] ?? null;
        if (!is_string($idH)) return null;
        $r = $this->fb->db->linha('SELECT * FROM rascunhos WHERE id_hash = ?', [$idH]);
        if ($r === null || $r['sessao_hash'] !== $sessao['id_hash'] || $r['pareado_sessao_hash'] !== $sessao['id_hash']) return null;
        return $r;
    }

    /** POST /rascunhos/atual/autorizar: login + nome + autorizo_publicar (consentimento guardado no rascunho). */
    public function autorizarNoSite(array $sessao, int $versao, string $nome): array {
        if (empty($sessao['usuario_id'])) throw new ErroFeedback('nao_autenticado', 'Entre com sua conta para autorizar');
        $nome = Feedback::validarNome($nome);
        return $this->fb->escrever('rascunho_autorizado', 'r', function (Tx $tx) use ($sessao, $versao, $nome) {
            $r = $this->daSessao($sessao) ?? throw new ErroFeedback('nao_encontrado');
            $f = $tx->db->linha('SELECT * FROM feedbacks WHERE id = ?', [(int)$r['feedback_id']]) ?? throw new ErroFeedback('nao_encontrado');
            $u = $tx->db->linha('SELECT * FROM usuarios WHERE id = ? AND excluido_em IS NULL', [(int)$sessao['usuario_id']]) ?? throw new ErroFeedback('nao_autenticado');
            $a = self::ativa($tx->db, (int)$u['id']);
            $ativa = $a['publico_id'] ?? null; $ativaV = $a ? (int)$a['versao'] : null;
            if ($ativa === $f['publico_id']) throw new ErroFeedback('estado_mudou', 'Esta avaliação já está publicada');
            $acao = $ativa ? 'substituir' : 'publicar_nova';
            $termo = (string)$tx->db->valor('SELECT valor FROM config WHERE chave = ?', [Feedback::TERMO]);
            $resumo = self::resumo($u['publico_id'], (int)$f['versao'], $acao, $ativa, $nome, $ativaV, $u['nome_exibicao']);
            return $this->mudar($tx, $r, $versao, ['aberto', 'autorizado_no_site'], ['estado' => 'autorizado_no_site', 'usuario_id' => (int)$u['id'],
                'nome_escolhido' => $nome, 'acao' => $acao, 'substitui_publico_id' => $ativa, 'substitui_versao' => $ativaV, 'nome_conta' => $u['nome_exibicao'],
                'feedback_versao' => (int)$f['versao'], 'resumo_confirmacao' => $resumo, 'versao_termo' => $termo, 'consentido_em' => $this->fb->agora()]);
        });
    }

    /**
     * resumo_confirmacao = SHA-256 de conta + revisão da avaliação + ação (+ qual substitui) + nome (Arquitetura 7.4).
     * [F4] Correção 3: também a VERSÃO da avaliação que será substituída e o nome público da conta no momento da
     * autorização. Qualquer mudança nelas (edição, moderação, retirada, renomeação) invalida a confirmação.
     */
    public static function resumo(string $contaPid, int $revisao, string $acao, ?string $substitui, string $nome, ?int $substituiVersao = null, ?string $nomeConta = null): string {
        return hash('sha256', U::canonico(['conta' => $contaPid, 'revisao' => $revisao, 'acao' => $acao, 'substitui' => $substitui, 'substitui_versao' => $substituiVersao,
            'nome' => $nome, 'nome_conta' => $nomeConta]));
    }
    private static function ativa(Banco $db, int $uid): ?array {
        return $db->linha("SELECT publico_id, versao FROM feedbacks WHERE usuario_id = ? AND tipo = 'avaliacao' AND estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta')", [$uid]);
    }

    public function cancelarNoSite(array $sessao, int $versao): array {
        return $this->fb->escrever('rascunho_cancelado', 'r', function (Tx $tx) use ($sessao, $versao) {
            $r = $this->daSessao($sessao) ?? throw new ErroFeedback('nao_encontrado');
            return $this->mudar($tx, $r, $versao, ['criado', 'pareamento_pendente', 'aberto', 'autorizado_no_site'], ['estado' => 'cancelado', 'terminado_em' => $this->fb->agora()]);
        });
    }

    // ---------------------------------------------------------------- app (segredo no corpo)

    public function estadoParaApp(string $segredo): array { return $this->porSegredo($segredo); }

    public function aprovarPareamento(string $segredo, int $versao, string $numero): array {
        $r = $this->porSegredo($segredo);
        return $this->fb->escrever('rascunho_aprovado', 'r', function (Tx $tx) use ($r, $versao, $numero) {
            $atual = $tx->db->linha('SELECT * FROM rascunhos WHERE id_hash = ?', [$r['id_hash']]);
            if ($this->estadoEfetivo($atual) === 'pareamento_pendente' && (int)$atual['versao'] === $versao && !hash_equals((string)$atual['numero_pareamento'], $numero)) {
                // número errado: o pareamento é desfeito (o navegador perde o acesso) e a resposta é 400 depois do COMMIT
                $this->mudar($tx, $atual, $versao, ['pareamento_pendente'], ['estado' => 'criado', 'numero_pareamento' => null, 'pareado_sessao_hash' => null, 'sessao_hash' => null]);
                return ['erro' => 'codigo_invalido'];
            }
            return $this->mudar($tx, $atual, $versao, ['pareamento_pendente'], ['estado' => 'aberto', 'numero_pareamento' => null]);
        });
    }

    public function recusarPareamento(string $segredo, int $versao): array {
        $r = $this->porSegredo($segredo);
        return $this->fb->escrever('rascunho_recusado', 'r', fn(Tx $tx) => $this->mudar($tx, $r, $versao, ['pareamento_pendente'],
            ['estado' => 'criado', 'numero_pareamento' => null, 'pareado_sessao_hash' => null, 'sessao_hash' => null]));
    }

    public function cancelarNoApp(string $segredo, int $versao): array {
        $r = $this->porSegredo($segredo);
        return $this->fb->escrever('rascunho_cancelado', 'r', fn(Tx $tx) => $this->mudar($tx, $r, $versao, ['criado', 'pareamento_pendente', 'aberto', 'autorizado_no_site'],
            ['estado' => 'cancelado', 'terminado_em' => $this->fb->agora()]));
    }

    /**
     * POST /rascunhos/confirmar ⓘ (D15): o app confirma com o resumo que mostrou. Na MESMA transação: confere o
     * rascunho e recalcula o resumo com o estado ATUAL (conta, revisão, ação/avaliação ativa, nome); se mudou, 409.
     * Depois confirmarNaTx (ordem do ajuste 3.4) e o rascunho vira confirmado. Idempotente pela chave.
     */
    public function confirmar(string $segredo, int $versao, string $resumo, string $chaveIdem): array {
        $segH = self::hashSegredo($segredo);
        $ch = Idempotencia::chaveHash('POST /rascunhos/confirmar', 'rascunho:' . $segH, $chaveIdem);
        $cc = Idempotencia::corpoHash(['versao' => $versao, 'resumo' => $resumo]);
        $r = $this->fb->escrever('rascunho_confirmado', 'r', function (Tx $tx) use ($segH, $versao, $resumo, $ch, $cc) {
            $rep = Idempotencia::procurar($tx, $this->fb->cifra, $this->fb->relogio, $ch, $cc);
            if ($rep !== null) return $rep;
            $r = $tx->db->linha('SELECT * FROM rascunhos WHERE segredo_hash = ?', [$segH]) ?? throw new ErroFeedback('nao_encontrado');
            // confere estado e versão ANTES de qualquer mudança (mesmas regras de mudar(): 409 com o estado vencedor, 410 vencido)
            $r = $this->conferir($tx, $r, $versao, ['autorizado_no_site']);
            $f = $tx->db->linha('SELECT * FROM feedbacks WHERE id = ?', [(int)$r['feedback_id']]) ?? throw new ErroFeedback('nao_encontrado');
            $u = $tx->db->linha('SELECT * FROM usuarios WHERE id = ? AND excluido_em IS NULL', [(int)$r['usuario_id']]);
            $a = $u ? self::ativa($tx->db, (int)$u['id']) : null;
            $atual = $u ? self::resumo($u['publico_id'], (int)$f['versao'], $a ? 'substituir' : 'publicar_nova', $a['publico_id'] ?? null, (string)$r['nome_escolhido'],
                $a ? (int)$a['versao'] : null, $u['nome_exibicao']) : '';
            // resumo diferente do que o site gravou: o app mandou outra coisa — 409 e nada muda
            if (!hash_equals((string)$r['resumo_confirmacao'], $resumo)) throw new ErroFeedback('estado_mudou', 'O resumo não confere', ['estado' => 'autorizado_no_site']);
            if ($u === null || !hash_equals($atual, $resumo)) {
                // [F4] Correção 3: algo mudou (conta, nome, avaliação nova ou a que seria substituída). NADA é publicado
                // nem substituído; a autorização perde a validade e o rascunho volta para "aberto" (nova conferência no site).
                $this->mudar($tx, $r, null, ['autorizado_no_site'], ['estado' => 'aberto'] + self::SEM_AUTORIZACAO);
                return ['conflito' => true];
            }
            $this->mudar($tx, $r, null, ['autorizado_no_site'], ['estado' => 'confirmado', 'terminado_em' => $this->fb->agora()]);
            $res = $this->fb->confirmarNaTx($tx, $f['publico_id'], ['usuario_id' => (int)$u['id'], 'nome' => $r['nome_escolhido'],
                'versao_feedback' => (int)$r['feedback_versao'], 'substitui_publico_id' => $r['substitui_publico_id'],
                'substitui_versao' => $r['substitui_versao'] === null ? null : (int)$r['substitui_versao'], 'versao_termo' => $r['versao_termo']]);
            Idempotencia::gravar($tx, $this->fb->cifra, $this->fb->relogio, $ch, $cc, 200, $res);
            return ['status' => 200, 'dados' => $res, 'repetido' => false];
        });
        if (!empty($r['conflito']))
            throw new ErroFeedback('estado_mudou', 'A conta, o nome ou a avaliação mudaram: confira de novo no site', ['estado' => 'aberto', 'reconferir' => true]);
        return $r;
    }
}
