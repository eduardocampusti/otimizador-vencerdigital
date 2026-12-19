<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * Prazos de retenção (Arquitetura 12.1). Configuráveis por linha em config ('prazo.<nome>' = duração ISO 8601).
 * Os padrões abaixo são PROVISÓRIOS de homologação (correção 6); D4 e D14 continuam pendentes.
 */
final class Prazos {
    public const PADRAO = [
        'avaliacao_privada' => 'P13M',          // 13 meses do recebimento (promessa da 2.2.9)
        'privado_apos_atendimento' => 'P13M',   // sugestão, problema, reclamação, elogio: da última atualização do atendimento
        'contato_apos_encerramento' => 'P90D',  // 90 dias depois de encerrado...
        'contato_maximo' => 'P13M',             // ...nunca mais de 13 meses do recebimento
        'prova_consentimento' => 'P2Y',         // autorização revogada (D14: valor sintético nos testes)
        'substituida' => 'P90D', 'retirada' => 'P30D', 'revisao' => 'P90D', 'lapide' => 'P60D',
        'auditoria' => 'P2Y',                   // [F3] registro das ações do painel
    ];
    public const SEM_PRAZO = '9999-12-31T23:59:59Z';

    public static function de(Banco $db, string $nome): string {
        if (!isset(self::PADRAO[$nome])) throw new ErroFeedback('prazo_desconhecido', $nome);
        $v = $db->valor('SELECT valor FROM config WHERE chave = ?', ['prazo.' . $nome]);
        if (is_string($v) && $v !== '') { try { new \DateInterval($v); return $v; } catch (\Throwable) { throw new ErroFeedback('prazo_invalido', $nome); } }
        return self::PADRAO[$nome];
    }
    public static function somar(string $baseUtc, string $intervalo): string {
        return U::data((new \DateTimeImmutable($baseUtc))->add(new \DateInterval($intervalo)));
    }
}

/**
 * Operações de domínio. Todas passam por Banco::escrever: cada uma é UMA transação (com o(s) evento(s) dela).
 * As versões "NaTx" existem para a API compor operações na MESMA transação (ex.: feedback + rascunho,
 * confirmação + mudança do rascunho).
 */
final class Feedback {
    public const TIPOS = ['avaliacao', 'sugestao', 'problema', 'reclamacao', 'elogio'];
    public const ATIVOS = ['pendente', 'publicada', 'publicada_sem_texto', 'oculta'];
    public const NO_AR = ['publicada', 'publicada_sem_texto'];
    public const TERMO = 'termo_publicacao_v1';
    public const MOTIVOS = ['spam', 'ofensa', 'dados_pessoais', 'ilegal', 'fora_do_tema', 'duplicada', 'conflito_de_interesse'];

    public function __construct(public readonly Banco $db, public readonly Cifra $cifra, public readonly Relogio $relogio) {}

    public function escrever(string $tipo, string $alvo, callable $fn): mixed { return $this->db->escrever($tipo, $alvo, $this->cifra, $this->relogio, $fn); }
    public function agora(): string { return U::agora($this->relogio); }

    // ------------------------------------------------------------------ utilidades internas

    /** Próximo valor do cursor de mudanças (correção 5): sobe a cada mudança que o dono do feedback vê. */
    public function proximoCursor(Tx $tx): int {
        $v = (int)$tx->db->valor("SELECT valor FROM config WHERE chave = 'cursor_mudancas'") + 1;
        $tx->upd('config', ['chave' => 'cursor_mudancas'], ['valor' => (string)$v]);
        return $v;
    }

    /** Atualiza um feedback: versão +1, atualizado_em, cursor. Condição de versão = 409 se mudou antes. */
    public function tocar(Tx $tx, array $f, array $campos): array {
        $campos += ['atualizado_em' => $this->agora()];
        $campos['versao'] = (int)$f['versao'] + 1;
        $campos['mudanca'] = $this->proximoCursor($tx);
        $tx->upd('feedbacks', ['id' => (int)$f['id']], $campos, ['versao' => (int)$f['versao']]);
        return array_merge($f, $campos);
    }

    /** Credenciais acompanham o prazo do feedback (Arquitetura 8.3). Avaliação ativa (apagar_em nulo) = sem prazo. */
    private function ajustarCredenciais(Tx $tx, int $fid, ?string $apagarEm): void {
        foreach ($tx->db->linhas('SELECT hash, expira_em FROM credenciais WHERE feedback_id = ?', [$fid]) as $c) {
            $novo = $apagarEm ?? Prazos::SEM_PRAZO;
            if ($c['expira_em'] !== $novo) $tx->upd('credenciais', ['hash' => $c['hash']], ['expira_em' => $novo]);
        }
    }

    /** Contador que muda a cada alteração do que é público (vira o ETag das leituras públicas). */
    public function revisaoPublica(Tx $tx): void {
        $v = (int)($tx->db->valor("SELECT valor FROM config WHERE chave = 'revisao_publica'") ?: 0);
        $tx->upd('config', ['chave' => 'revisao_publica'], ['valor' => (string)($v + 1)]);
        if ($tx->db->valor("SELECT 1 FROM config WHERE chave = 'revisao_publica_em'")) $tx->upd('config', ['chave' => 'revisao_publica_em'], ['valor' => $this->agora()]);
        else $tx->ins('config', ['chave' => 'revisao_publica_em', 'valor' => $this->agora()]);
    }

    public function definirPrazo(string $nome, string $intervalo): void {
        Prazos::PADRAO[$nome] ?? throw new ErroFeedback('prazo_desconhecido', $nome);
        new \DateInterval($intervalo);
        $this->escrever('config_prazo', $nome, function (Tx $tx) use ($nome, $intervalo) {
            $k = 'prazo.' . $nome;
            if ($tx->db->valor('SELECT 1 FROM config WHERE chave = ?', [$k])) $tx->upd('config', ['chave' => $k], ['valor' => $intervalo]);
            else $tx->ins('config', ['chave' => $k, 'valor' => $intervalo]);
        });
    }

    // ------------------------------------------------------------------ contas

    public function criarUsuario(?string $nome = null, bool $equipe = false): array {
        $pid = U::id('u');
        $id = $this->escrever('usuario_criado', $pid, fn(Tx $tx) => $this->criarUsuarioNaTx($tx, $pid, $nome, $equipe));
        return ['id' => $id, 'publico_id' => $pid];
    }
    public function criarUsuarioNaTx(Tx $tx, string $pid, ?string $nome = null, bool $equipe = false): int {
        return $tx->ins('usuarios', ['publico_id' => $pid, 'nome_exibicao' => $nome, 'equipe' => $equipe ? 1 : 0,
            'criado_em' => $this->agora(), 'ultimo_acesso' => $this->agora()]);
    }

    /** Nome público (Contrato 5): 2 a 40 caracteres, sem @, sem link, sem 8 ou mais dígitos seguidos (separadores não contam). */
    public static function validarNome(mixed $nome): string {
        $erro = new ErroFeedback('nome_invalido', 'O nome precisa ter de 2 a 40 caracteres, sem @, sem link e sem números longos.');
        if (!is_string($nome) || !mb_check_encoding($nome, 'UTF-8')) throw $erro;
        if (preg_match('/[\x00-\x1F\x7F]/u', $nome)) throw $erro;
        $n = trim(preg_replace('/\s+/u', ' ', $nome) ?? '');
        $len = mb_strlen($n);
        if ($len < 2 || $len > 40 || str_contains($n, '@')) throw $erro;
        if (preg_match('/\d{8,}/', preg_replace('/[\s.\-()\/]/', '', $n) ?? '')) throw $erro;
        if (preg_match('#(https?:|www\.|[a-z0-9-]\.(com|br|net|org|io|me|app|dev|xyz|info)\b)#i', $n)) throw $erro;
        return $n;
    }

    // ------------------------------------------------------------------ criação

    public static function validar(array $d): void {
        if (!in_array($d['tipo'] ?? null, self::TIPOS, true)) throw new ErroFeedback('tipo_invalido', 'Tipo inválido.');
        $nota = $d['nota'] ?? null;
        if ($d['tipo'] === 'avaliacao' && $nota === null) throw new ErroFeedback('nota_invalida', 'A nota precisa ser de 1 a 5.');
        if ($nota !== null && (!is_int($nota) || $nota < 1 || $nota > 5)) throw new ErroFeedback('nota_invalida', 'A nota precisa ser de 1 a 5.');
        $t = $d['texto'] ?? '';
        if (!is_string($t) || mb_strlen($t) > 1000 || !mb_check_encoding($t, 'UTF-8')) throw new ErroFeedback('texto_invalido', 'O texto pode ter até 1.000 caracteres.');
        if ($d['tipo'] !== 'avaliacao' && trim($t) === '') throw new ErroFeedback('texto_invalido', 'Escreva a mensagem.');
        if (!empty($d['quer_resposta'])) {
            $c = $d['contato'] ?? '';
            if (!is_string($c) || mb_strlen(trim($c)) < 5 || mb_strlen($c) > 120) throw new ErroFeedback('contato_invalido', 'O contato precisa ter de 5 a 120 caracteres.');
        }
        if (isset($d['windows']) && !in_array($d['windows'], ['10', '11'], true)) throw new ErroFeedback('valor_invalido', 'windows');
        if (isset($d['versao']) && (!is_string($d['versao']) || !preg_match('/^\d{1,2}\.\d{1,2}\.\d{1,3}$/', $d['versao']))) throw new ErroFeedback('valor_invalido', 'versao');
        if (!in_array($d['origem'] ?? null, ['app', 'site'], true)) throw new ErroFeedback('valor_invalido', 'origem');
    }

    private static function limparTexto(string $t): string { return trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $t) ?? ''); }

    /**
     * Cria um feedback privado com idempotência.
     * $d: tipo, nota?, texto, quer_resposta?, contato?, versao?, windows?, origem ('app'|'site'), usuario_id?
     * $credencial: os 32 bytes sorteados pelo cliente (ou null no site logado). $contexto: 'conta:<publico_id>' ou
     * null (usa a credencial). $extra(Tx, fid, pid): array — composto na MESMA transação (ex.: rascunho da ponte);
     * o que devolve entra na resposta guardada.
     */
    public function criar(array $d, ?string $credencial, string $chaveIdem, ?string $contexto = null, string $rota = 'POST /feedbacks', ?callable $extra = null, array $corpoExtra = []): array {
        self::validar($d);
        if ($credencial !== null && strlen($credencial) !== 32) throw new ErroFeedback('credencial_invalida', 'Credencial inválida.');
        if ($credencial === null && empty($d['usuario_id'])) throw new ErroFeedback('credencial_invalida', 'Credencial obrigatória sem login.');
        $hashCred = $credencial !== null ? Comprovante::hash($credencial) : null;
        $contexto ??= 'cred:' . $hashCred;
        $corpo = $d + $corpoExtra; $corpo['credencial_hash'] = $hashCred; if (empty($d['quer_resposta'])) unset($corpo['contato']);
        $ch = Idempotencia::chaveHash($rota, $contexto, $chaveIdem);
        $cc = Idempotencia::corpoHash($corpo);
        $pid = U::id('fb');
        return $this->escrever('feedback_criado', $pid, function (Tx $tx) use ($d, $hashCred, $ch, $cc, $pid, $extra) {
            $rep = Idempotencia::procurar($tx, $this->cifra, $this->relogio, $ch, $cc);
            if ($rep !== null) return $rep;
            if ($hashCred !== null && $tx->db->valor('SELECT 1 FROM credenciais WHERE hash = ?', [$hashCred]))
                throw new ErroFeedback('credencial_repetida', 'Credencial já usada por outra submissão');
            $fid = $this->criarNaTx($tx, $pid, $d, $hashCred);
            $resp = ['id' => $pid] + ($extra ? $extra($tx, $fid, $pid) : []);
            Idempotencia::gravar($tx, $this->cifra, $this->relogio, $ch, $cc, 201, $resp);
            return ['status' => 201, 'dados' => $resp, 'repetido' => false];
        });
    }

    public function criarNaTx(Tx $tx, string $pid, array $d, ?string $hashCred): int {
        $agora = $this->agora();
        $prazo = Prazos::de($tx->db, $d['tipo'] === 'avaliacao' ? 'avaliacao_privada' : 'privado_apos_atendimento');
        $apagar = Prazos::somar($agora, $prazo);
        $fid = $tx->ins('feedbacks', [
            'publico_id' => $pid, 'tipo' => $d['tipo'], 'origem' => $d['origem'], 'nota' => $d['nota'] ?? null,
            'texto' => self::limparTexto($d['texto'] ?? ''), 'versao_app' => $d['versao'] ?? null, 'windows' => $d['windows'] ?? null,
            'usuario_id' => $d['usuario_id'] ?? null, 'quer_resposta' => empty($d['quer_resposta']) ? 0 : 1,
            'criado_em' => $agora, 'atualizado_em' => $agora, 'apagar_em' => $apagar, 'mudanca' => $this->proximoCursor($tx)]);
        if ($hashCred !== null)
            $tx->ins('credenciais', ['hash' => $hashCred, 'feedback_id' => $fid,
                'permissao' => empty($d['usuario_id']) ? 'total' : 'somente_leitura', 'criada_em' => $agora, 'expira_em' => $apagar]);
        if (!empty($d['quer_resposta'])) {
            [$v, $blob] = $this->cifra->cifrar(trim($d['contato']), 'contato|' . $pid);
            $tx->ins('contatos', ['feedback_id' => $fid, 'cifrado' => $blob, 'chave_versao' => $v, 'criado_em' => $agora,
                'apagar_em' => Prazos::somar($agora, Prazos::de($tx->db, 'contato_maximo'))]);
        }
        return $fid;
    }

    // ------------------------------------------------------------------ leitura

    public function porPublico(string $pid): ?array { return $this->db->linha('SELECT * FROM feedbacks WHERE publico_id = ?', [$pid]); }

    /** Acompanhamento: o comprovante sozinho encontra o feedback. Vencido ou revogado = não encontrado. */
    public function consultar(string $comprovante): ?array {
        $b = Comprovante::ler($comprovante);
        return $this->db->linha('SELECT f.*, c.permissao FROM credenciais c JOIN feedbacks f ON f.id = c.feedback_id
            WHERE c.hash = ? AND c.revogada_em IS NULL AND c.expira_em > ?', [Comprovante::hash($b), $this->agora()]);
    }

    public function contato(string $pid): ?string {
        $l = $this->db->linha('SELECT c.cifrado, c.chave_versao FROM contatos c JOIN feedbacks f ON f.id = c.feedback_id WHERE f.publico_id = ? AND c.apagar_em > ?',
            [$pid, $this->agora()]);
        return $l ? $this->cifra->decifrar($l['cifrado'], (int)$l['chave_versao'], 'contato|' . $pid) : null;
    }

    // ------------------------------------------------------------------ publicação

    /**
     * Confirma a publicação de uma avaliação (ajuste 3.4 da F2A). Tudo numa transação, nesta ordem:
     *  1. confere conta, termo, revisão esperada da avaliação e (se houver) a avaliação que será substituída;
     *  2. liga a avaliação à conta e grava a autorização (prova do consentimento) e confere que está vigente;
     *  3. marca a avaliação antiga como substituída (sai do índice único);
     *  4. coloca a nova em pendente;
     *  5. passa as credenciais da avaliação para somente_leitura;
     *  6. o evento é gravado por Banco::escrever; 7. COMMIT.
     * Correção 4: se a antiga estava NO AR, revisao_publica sobe na mesma transação (média, lista e ETag mudam).
     * $consent: ['usuario_id', 'nome', 'versao_feedback', 'substitui_publico_id' (ou null), 'versao_termo']
     */
    public function confirmarPublicacao(string $pid, array $consent, ?callable $falha = null): array {
        return $this->escrever('publicacao_confirmada', $pid, fn(Tx $tx) => $this->confirmarNaTx($tx, $pid, $consent, $falha));
    }

    public function confirmarNaTx(Tx $tx, string $pid, array $consent, ?callable $falha = null): array {
        $db = $tx->db; $agora = $this->agora();
        $f = $db->linha('SELECT * FROM feedbacks WHERE publico_id = ?', [$pid]);
        if ($f === null) throw new ErroFeedback('nao_encontrado', 'Avaliação não encontrada.');
        if ($f['tipo'] !== 'avaliacao' || (int)$f['legado'] === 1) throw new ErroFeedback('sem_permissao', 'Só avaliação nova pode ser publicada');
        if ((int)$f['versao'] !== (int)$consent['versao_feedback']) throw new ErroFeedback('estado_mudou', 'Revisão da avaliação mudou', ['versao' => (int)$f['versao']]);
        if (!in_array($f['estado_publicacao'], ['privada', 'retirada'], true)) throw new ErroFeedback('estado_mudou', 'Avaliação já está em publicação');
        $u = $db->linha('SELECT * FROM usuarios WHERE id = ?', [(int)$consent['usuario_id']]);
        if ($u === null || $u['excluido_em'] !== null) throw new ErroFeedback('sem_permissao', 'Conta inexistente ou apagada');
        if ($f['usuario_id'] !== null && (int)$f['usuario_id'] !== (int)$u['id']) throw new ErroFeedback('sem_permissao', 'Avaliação de outra conta');
        if (($consent['versao_termo'] ?? '') !== $db->valor("SELECT valor FROM config WHERE chave = ?", [self::TERMO]))
            throw new ErroFeedback('estado_mudou', 'Termo de publicação mudou');
        $ativa = $db->linha("SELECT * FROM feedbacks WHERE usuario_id = ? AND tipo = 'avaliacao' AND estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta')", [(int)$u['id']]);
        if (($ativa['publico_id'] ?? null) !== ($consent['substitui_publico_id'] ?? null))
            throw new ErroFeedback('estado_mudou', 'A avaliação ativa da conta mudou', ['ativa' => $ativa['publico_id'] ?? null]);
        // [F4] Correção 3: a substituição vale só para a VERSÃO da avaliação ativa que a pessoa conferiu
        if ($ativa !== null && array_key_exists('substitui_versao', $consent) && (int)$ativa['versao'] !== (int)$consent['substitui_versao'])
            throw new ErroFeedback('estado_mudou', 'A avaliação que seria substituída mudou', ['ativa' => $ativa['publico_id']]);
        if ($falha) $falha('passo1');

        if ($f['usuario_id'] === null) $f = $this->tocar($tx, $f, ['usuario_id' => (int)$u['id']]);
        $tx->ins('autorizacoes', ['feedback_id' => (int)$f['id'], 'feedback_publico_id' => $pid, 'usuario_publico_id' => $u['publico_id'],
            'versao_termo' => $consent['versao_termo'], 'concedida_em' => $agora]);
        $vig = $db->valor('SELECT COUNT(*) FROM autorizacoes WHERE feedback_id = ? AND usuario_publico_id = ? AND revogada_em IS NULL', [(int)$f['id'], $u['publico_id']]);
        if ((int)$vig < 1) throw new ErroFeedback('sem_autorizacao');
        if ($falha) $falha('passo2');

        if ($ativa !== null) {
            $apagar = Prazos::somar($agora, Prazos::de($db, 'substituida'));
            $this->tocar($tx, $ativa, ['estado_publicacao' => 'substituida', 'apagar_em' => $apagar]);
            $this->ajustarCredenciais($tx, (int)$ativa['id'], $apagar);
            if (in_array($ativa['estado_publicacao'], self::NO_AR, true)) $this->revisaoPublica($tx);   // correção 4
        }
        if ($falha) $falha('passo3');
        $f = $this->tocar($tx, $f, ['estado_publicacao' => 'pendente', 'motivo_publico' => null, 'apagar_em' => null]);
        $this->ajustarCredenciais($tx, (int)$f['id'], null);
        if ($falha) $falha('passo4');
        foreach ($db->linhas("SELECT hash FROM credenciais WHERE feedback_id = ? AND permissao = 'total'", [(int)$f['id']]) as $c)
            $tx->upd('credenciais', ['hash' => $c['hash']], ['permissao' => 'somente_leitura']);
        if ($u['nome_exibicao'] !== $consent['nome']) $tx->upd('usuarios', ['id' => (int)$u['id']], ['nome_exibicao' => $consent['nome']]);
        if ($falha) $falha('passo5');
        return ['id' => $pid, 'estado_publicacao' => 'pendente', 'substituiu_anterior' => $ativa !== null];
    }

    /**
     * Avaliação feita direto no site, logado (Contrato 5, POST /avaliacoes): nasce privada, ganha a autorização
     * e vai a pendente na mesma transação. Já existe ativa → 409 avaliacao_existente com dados.id.
     */
    public function avaliarPeloSite(int $usuarioId, int $nota, string $texto, string $nome, string $chaveIdem): array {
        $u = $this->db->linha('SELECT * FROM usuarios WHERE id = ?', [$usuarioId]) ?? throw new ErroFeedback('nao_autenticado');
        $d = ['tipo' => 'avaliacao', 'nota' => $nota, 'texto' => $texto, 'origem' => 'site', 'usuario_id' => $usuarioId];
        self::validar($d); $nome = self::validarNome($nome);
        $ch = Idempotencia::chaveHash('POST /avaliacoes', 'conta:' . $u['publico_id'], $chaveIdem);
        $cc = Idempotencia::corpoHash(['nota' => $nota, 'texto' => $texto, 'nome' => $nome]);
        $pid = U::id('fb');
        return $this->escrever('avaliacao_site', $pid, function (Tx $tx) use ($d, $u, $nome, $ch, $cc, $pid) {
            $rep = Idempotencia::procurar($tx, $this->cifra, $this->relogio, $ch, $cc);
            if ($rep !== null) return $rep;
            $ativa = $tx->db->valor("SELECT publico_id FROM feedbacks WHERE usuario_id = ? AND tipo = 'avaliacao' AND estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta')", [(int)$u['id']]);
            if ($ativa) throw new ErroFeedback('avaliacao_existente', 'Você já tem uma avaliação. Edite a sua.', ['id' => $ativa]);
            $this->criarNaTx($tx, $pid, $d, null);
            $f = $tx->db->linha('SELECT * FROM feedbacks WHERE publico_id = ?', [$pid]);
            $r = $this->confirmarNaTx($tx, $pid, ['usuario_id' => (int)$u['id'], 'nome' => $nome, 'versao_feedback' => (int)$f['versao'],
                'substitui_publico_id' => null, 'versao_termo' => $tx->db->valor('SELECT valor FROM config WHERE chave = ?', [self::TERMO])]);
            $resp = ['id' => $pid, 'estado_publicacao' => $r['estado_publicacao']];
            Idempotencia::gravar($tx, $this->cifra, $this->relogio, $ch, $cc, 201, $resp);
            return ['status' => 201, 'dados' => $resp, 'repetido' => false];
        });
    }

    /** PUT /avaliacoes/minha: mesma avaliação, versão antiga guardada em revisoes (90 dias), volta a pendente. */
    public function editarAvaliacao(int $usuarioId, int $nota, string $texto, string $nome): array {
        $d = ['tipo' => 'avaliacao', 'nota' => $nota, 'texto' => $texto, 'origem' => 'site'];
        self::validar($d); $nome = self::validarNome($nome);
        return $this->escrever('avaliacao_editada', 'u:' . $usuarioId, function (Tx $tx) use ($usuarioId, $nota, $texto, $nome) {
            $f = $tx->db->linha("SELECT * FROM feedbacks WHERE usuario_id = ? AND tipo = 'avaliacao' AND estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta')", [$usuarioId])
                ?? throw new ErroFeedback('nao_encontrado', 'Você não tem avaliação ativa.');
            $agora = $this->agora();
            $tx->ins('revisoes', ['feedback_id' => (int)$f['id'], 'nota' => (int)$f['nota'], 'texto' => $f['texto'], 'criada_em' => $agora,
                'apagar_em' => Prazos::somar($agora, Prazos::de($tx->db, 'revisao'))]);
            $estavaNoAr = in_array($f['estado_publicacao'], self::NO_AR, true);
            $this->tocar($tx, $f, ['nota' => $nota, 'texto' => self::limparTexto($texto), 'estado_publicacao' => 'pendente', 'motivo_publico' => null, 'editada_em' => $agora]);
            $u = $tx->db->linha('SELECT nome_exibicao FROM usuarios WHERE id = ?', [$usuarioId]);
            if ($u['nome_exibicao'] !== $nome) $tx->upd('usuarios', ['id' => $usuarioId], ['nome_exibicao' => $nome]);
            if ($estavaNoAr) $this->revisaoPublica($tx);
            return ['id' => $f['publico_id'], 'estado_publicacao' => 'pendente'];
        });
    }

    /** PUT /conta: muda o nome público; a avaliação ativa volta a pendente (o nome novo precisa de conferência). */
    public function renomear(int $usuarioId, string $nome): void {
        $nome = self::validarNome($nome);
        $this->escrever('conta_renomeada', 'u:' . $usuarioId, function (Tx $tx) use ($usuarioId, $nome) {
            $u = $tx->db->linha('SELECT * FROM usuarios WHERE id = ? AND excluido_em IS NULL', [$usuarioId]) ?? throw new ErroFeedback('nao_autenticado');
            if ($u['nome_exibicao'] === $nome) return;
            $tx->upd('usuarios', ['id' => $usuarioId], ['nome_exibicao' => $nome]);
            // [F4] Correção 2: a avaliação ativa (inclusive a PENDENTE) ganha versão nova; uma aprovação feita com a
            // versão anterior recebe 409 estado_mudou e precisa conferir o nome novo.
            $f = $tx->db->linha("SELECT * FROM feedbacks WHERE usuario_id = ? AND tipo = 'avaliacao' AND estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta')", [$usuarioId]);
            if ($f) {
                $noAr = in_array($f['estado_publicacao'], self::NO_AR, true);
                $this->tocar($tx, $f, $f['estado_publicacao'] === 'pendente' ? [] : ['estado_publicacao' => 'pendente', 'motivo_publico' => null]);
                if ($noAr) $this->revisaoPublica($tx);
            }
        });
    }

    /** Motivos que permitem publicar a nota SEM o texto (os que têm mensagem pública nas regras). */
    public const MOTIVOS_SEM_TEXTO = ['dados_pessoais', 'ofensa', 'fora_do_tema'];
    public const DESTINOS_MODERACAO = ['publicada', 'publicada_sem_texto', 'oculta'];

    /**
     * Moderação pela equipe (F3, correção A). Exige a VERSÃO que o moderador viu: se a pessoa editou, retirou ou
     * outra pessoa da equipe mudou algo depois, a operação falha com 409 estado_mudou (e a versão atual) e
     * precisa de nova conferência. Regras: aprovar (publicada, sem motivo); publicar sem o texto (só com motivo
     * de MOTIVOS_SEM_TEXTO); ocultar (motivo obrigatório). Nota baixa nunca é motivo (não existe na lista).
     * $auditoria: ['admin' => login, 'detalhe' => array] grava em auditoria_admin NA MESMA transação.
     */
    public function moderar(string $pid, int $versaoVista, string $para, ?string $motivo = null, ?array $auditoria = null): void {
        if (!in_array($para, self::DESTINOS_MODERACAO, true)) throw new ErroFeedback('valor_invalido', 'para');
        if ($para === 'publicada') $motivo = null;
        elseif ($motivo === null) throw new ErroFeedback('motivo_obrigatorio', 'Escolha o motivo.');
        elseif (!in_array($motivo, $para === 'publicada_sem_texto' ? self::MOTIVOS_SEM_TEXTO : self::MOTIVOS, true)) throw new ErroFeedback('valor_invalido', 'motivo');
        $this->escrever('moderacao', $pid, function (Tx $tx) use ($pid, $versaoVista, $para, $motivo, $auditoria) {
            $f = $tx->db->linha('SELECT * FROM feedbacks WHERE publico_id = ?', [$pid]) ?? throw new ErroFeedback('nao_encontrado');
            $this->conferirVersao($f, $versaoVista);
            $antes = $f['estado_publicacao'];
            if ($f['tipo'] !== 'avaliacao' || !in_array($antes, self::ATIVOS, true))
                throw new ErroFeedback('estado_mudou', 'A avaliação não está mais em moderação.', ['versao' => (int)$f['versao'], 'estado' => $antes]);
            $this->tocar($tx, $f, ['estado_publicacao' => $para, 'motivo_publico' => $motivo]);
            if (in_array($antes, self::NO_AR, true) || in_array($para, self::NO_AR, true)) $this->revisaoPublica($tx);
            if ($auditoria) $this->auditarNaTx($tx, $auditoria['admin'], 'moderacao', $pid, ['de' => $antes, 'para' => $para, 'motivo' => $motivo, 'versao' => $versaoVista] + ($auditoria['detalhe'] ?? []));
        });
    }

    /** Correção A: a versão vista precisa ser a atual. */
    private function conferirVersao(array $f, ?int $versaoVista): void {
        if ($versaoVista !== null && (int)$f['versao'] !== $versaoVista)
            throw new ErroFeedback('estado_mudou', 'Este feedback mudou depois que você abriu. Confira de novo.', ['versao' => (int)$f['versao'], 'estado' => $f['estado_publicacao']]);
    }

    /** Registro da auditoria do painel, sempre dentro da transação da própria ação. Sem dado pessoal no detalhe. */
    public function auditarNaTx(Tx $tx, string $admin, string $acao, ?string $alvo, array $detalhe = []): void {
        $agora = $this->agora();
        $tx->ins('auditoria_admin', ['criado_em' => $agora, 'acao' => $acao, 'alvo' => $alvo,
            'detalhe' => json_encode(['admin' => $admin] + $detalhe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'apagar_em' => Prazos::somar($agora, Prazos::de($tx->db, 'auditoria'))]);
    }
    public function auditar(string $admin, string $acao, ?string $alvo, array $detalhe = []): void {
        $this->escrever('auditoria', (string)$alvo, fn(Tx $tx) => $this->auditarNaTx($tx, $admin, $acao, $alvo, $detalhe));
    }

    /** Retirada pelo autor: primeiro retira (sai do ar), depois revoga a autorização (prova guardada pelo prazo). */
    public function retirar(string $pid, int $usuarioId): void {
        $this->escrever('avaliacao_retirada', $pid, function (Tx $tx) use ($pid, $usuarioId) { $this->retirarNaTx($tx, $pid, $usuarioId); });
    }
    public function retirarNaTx(Tx $tx, string $pid, int $usuarioId): void {
        $f = $tx->db->linha('SELECT * FROM feedbacks WHERE publico_id = ? AND usuario_id = ?', [$pid, $usuarioId]) ?? throw new ErroFeedback('nao_encontrado');
        if (!in_array($f['estado_publicacao'], self::ATIVOS, true)) throw new ErroFeedback('estado_mudou', 'A avaliação não está ativa');
        $agora = $this->agora();
        $apagar = Prazos::somar($agora, Prazos::de($tx->db, 'retirada'));
        $this->tocar($tx, $f, ['estado_publicacao' => 'retirada', 'apagar_em' => $apagar]);
        $this->ajustarCredenciais($tx, (int)$f['id'], $apagar);
        $this->revogarAutorizacoes($tx, (int)$f['id']);
        if (in_array($f['estado_publicacao'], self::NO_AR, true)) $this->revisaoPublica($tx);
    }

    private function revogarAutorizacoes(Tx $tx, int $fid): void {
        $agora = $this->agora(); $prova = Prazos::de($tx->db, 'prova_consentimento');
        foreach ($tx->db->linhas('SELECT id FROM autorizacoes WHERE feedback_id = ? AND revogada_em IS NULL', [$fid]) as $a)
            $tx->upd('autorizacoes', ['id' => (int)$a['id']], ['revogada_em' => $agora, 'apagar_em' => Prazos::somar($agora, $prova)]);
    }

    // ------------------------------------------------------------------ atendimento e respostas

    public const ATENDIMENTO = ['recebido', 'em_analise', 'planejado', 'em_desenvolvimento', 'implementado', 'respondido', 'resolvido', 'encerrado'];

    /**
     * Mudança de atendimento (correção 6): sugestão/problema/reclamação/elogio ganham 13 meses a partir desta
     * atualização; o contato passa a vencer 90 dias depois de 'encerrado' (nunca depois de 13 meses do
     * recebimento) e volta ao prazo máximo se o atendimento reabrir.
     */
    public function mudarAtendimento(string $pid, string $para, ?string $nota = null, ?string $versaoImpl = null, ?int $versaoVista = null, ?array $auditoria = null): void {
        if (!in_array($para, self::ATENDIMENTO, true)) throw new ErroFeedback('valor_invalido', 'estado_atendimento');
        if ($para === 'implementado' && ($versaoImpl === null || !preg_match('/^\d{1,2}\.\d{1,2}\.\d{1,3}$/', $versaoImpl)))
            throw new ErroFeedback('versao_implementada', 'Informe a versão em que foi implementado (ex.: 2.3.1).');
        $nota = $nota === null ? null : self::textoEquipe($nota, 2000, true);
        $this->escrever('atendimento', $pid, function (Tx $tx) use ($pid, $para, $nota, $versaoImpl, $versaoVista, $auditoria) {
            $f = $tx->db->linha('SELECT * FROM feedbacks WHERE publico_id = ?', [$pid]) ?? throw new ErroFeedback('nao_encontrado');
            $this->conferirVersao($f, $versaoVista);
            $agora = $this->agora();
            // [F3] a versão implementada fica registrada depois de 'implementado' (respondido/resolvido/encerrado
            // continuam mostrando); volta a nulo só se o atendimento reabrir antes da implementação
            $vi = match (true) { $para === 'implementado' => $versaoImpl, in_array($para, ['respondido', 'resolvido', 'encerrado'], true) => $f['versao_implementada'], default => null };
            $campos = ['estado_atendimento' => $para, 'versao_implementada' => $vi];
            if ($f['tipo'] !== 'avaliacao' && $f['estado_publicacao'] === 'privada') {
                $campos['apagar_em'] = Prazos::somar($agora, Prazos::de($tx->db, 'privado_apos_atendimento'));
            }
            $this->tocar($tx, $f, $campos);
            if (array_key_exists('apagar_em', $campos)) $this->ajustarCredenciais($tx, (int)$f['id'], $campos['apagar_em']);
            $tx->ins('historico_atendimento', ['feedback_id' => (int)$f['id'], 'de' => $f['estado_atendimento'], 'para' => $para, 'nota_interna' => $nota, 'criado_em' => $agora]);
            $c = $tx->db->linha('SELECT * FROM contatos WHERE feedback_id = ?', [(int)$f['id']]);
            if ($c) {
                $max = Prazos::somar($f['criado_em'], Prazos::de($tx->db, 'contato_maximo'));
                $novo = $para === 'encerrado' ? min($max, Prazos::somar($agora, Prazos::de($tx->db, 'contato_apos_encerramento'))) : $max;
                if ($novo !== $c['apagar_em']) $tx->upd('contatos', ['feedback_id' => (int)$f['id']], ['apagar_em' => $novo]);
            }
            if ($auditoria) $this->auditarNaTx($tx, $auditoria['admin'], 'atendimento', $pid, ['de' => $f['estado_atendimento'], 'para' => $para, 'versao_implementada' => $vi, 'com_nota' => $nota !== null]);
        });
    }

    /** Texto escrito pela equipe: sem caracteres de controle, 1 a $max caracteres. */
    public static function textoEquipe(mixed $t, int $max, bool $nuloSeVazio = false): ?string {
        if (!is_string($t) || !mb_check_encoding($t, 'UTF-8')) throw new ErroFeedback('texto_invalido', 'Texto inválido.');
        $t = self::limparTexto($t);
        if ($t === '') { if ($nuloSeVazio) return null; throw new ErroFeedback('texto_invalido', 'Escreva o texto.'); }
        if (mb_strlen($t) > $max) throw new ErroFeedback('texto_invalido', "O texto pode ter até $max caracteres.");
        return $t;
    }

    /**
     * Nota interna (F3): fica só no histórico do atendimento (historico_atendimento.nota_interna), NUNCA em
     * respostas; não muda o que a pessoa vê (nem versão nem cursor). Separação absoluta entre nota e resposta.
     */
    public function anotar(string $pid, string $texto, ?array $auditoria = null): void {
        $texto = self::textoEquipe($texto, 2000);
        $this->escrever('nota_interna', $pid, function (Tx $tx) use ($pid, $texto, $auditoria) {
            $f = $tx->db->linha('SELECT id, estado_atendimento FROM feedbacks WHERE publico_id = ?', [$pid]) ?? throw new ErroFeedback('nao_encontrado');
            $tx->ins('historico_atendimento', ['feedback_id' => (int)$f['id'], 'de' => $f['estado_atendimento'], 'para' => $f['estado_atendimento'], 'nota_interna' => $texto, 'criado_em' => $this->agora()]);
            if ($auditoria) $this->auditarNaTx($tx, $auditoria['admin'], 'nota_interna', $pid);
        });
    }

    /** D7: a resposta pública só sai com a confirmação do texto exato, da avaliação e da versão vistos. */
    public static function confirmacaoResposta(string $pid, int $versao, string $texto): string {
        return hash('sha256', U::canonico(['acao' => 'resposta_publica', 'id' => $pid, 'versao' => $versao, 'texto' => self::limparTexto($texto)]));
    }

    /**
     * Resposta da equipe (correção 5 da F2A): o feedback é "tocado" (versão, atualizado_em e cursor) também em
     * resposta privada, para as consultas incrementais acharem toda resposta nova. Só a PÚBLICA muda o ETag.
     * [F3] Correção A: com $versaoVista, falha com 409 se o feedback mudou. D7: resposta pública exige a versão
     * vista e a confirmação explícita (confirmacaoResposta) — sem ela nada é publicado.
     */
    public function responder(string $pid, string $texto, bool $publica, ?int $versaoVista = null, ?string $confirmacao = null, ?array $auditoria = null): string {
        $texto = self::textoEquipe($texto, 2000);
        if ($publica && ($versaoVista === null || $confirmacao === null || !hash_equals(self::confirmacaoResposta($pid, $versaoVista, $texto), $confirmacao)))
            throw new ErroFeedback('confirmacao_necessaria', 'Confirme o texto antes de publicar a resposta.');
        return $this->escrever('resposta', $pid, function (Tx $tx) use ($pid, $texto, $publica, $versaoVista, $auditoria) {
            $f = $tx->db->linha('SELECT * FROM feedbacks WHERE publico_id = ?', [$pid]) ?? throw new ErroFeedback('nao_encontrado');
            $this->conferirVersao($f, $versaoVista);
            if ($publica && ($f['tipo'] !== 'avaliacao' || !in_array($f['estado_publicacao'], self::NO_AR, true)))
                throw new ErroFeedback('estado_mudou', 'Resposta pública só em avaliação publicada.', ['versao' => (int)$f['versao'], 'estado' => $f['estado_publicacao']]);
            $rid = U::id('rs');
            $tx->ins('respostas', ['publico_id' => $rid, 'feedback_id' => (int)$f['id'], 'texto' => $texto, 'publica' => $publica ? 1 : 0, 'criada_em' => $this->agora()]);
            $this->tocar($tx, $f, []);
            if ($publica) $this->revisaoPublica($tx);
            if ($auditoria) $this->auditarNaTx($tx, $auditoria['admin'], $publica ? 'resposta_publica' : 'resposta_privada', $pid, ['resposta' => $rid]);
            return $rid;
        });
    }

    /** Marca/desmarca registro de teste (sai/volta da média pública). */
    public function marcarTeste(string $pid, int $versaoVista, bool $teste, ?array $auditoria = null): void {
        $this->escrever('marcar_teste', $pid, function (Tx $tx) use ($pid, $versaoVista, $teste, $auditoria) {
            $f = $tx->db->linha('SELECT * FROM feedbacks WHERE publico_id = ?', [$pid]) ?? throw new ErroFeedback('nao_encontrado');
            $this->conferirVersao($f, $versaoVista);
            if ((int)$f['teste'] === ($teste ? 1 : 0)) return;
            $this->tocar($tx, $f, ['teste' => $teste ? 1 : 0]);
            if (in_array($f['estado_publicacao'], self::NO_AR, true)) $this->revisaoPublica($tx);
            if ($auditoria) $this->auditarNaTx($tx, $auditoria['admin'], 'marcar_teste', $pid, ['teste' => $teste]);
        });
    }

    /** Marca/desmarca conta da equipe (a VencerDigital não entra na média pública). */
    public function marcarEquipe(string $usuarioPid, bool $equipe, ?array $auditoria = null): void {
        $this->escrever('marcar_equipe', $usuarioPid, function (Tx $tx) use ($usuarioPid, $equipe, $auditoria) {
            $u = $tx->db->linha('SELECT * FROM usuarios WHERE publico_id = ?', [$usuarioPid]) ?? throw new ErroFeedback('nao_encontrado');
            if ((int)$u['equipe'] === ($equipe ? 1 : 0)) return;
            $tx->upd('usuarios', ['id' => (int)$u['id']], ['equipe' => $equipe ? 1 : 0]);
            if ($tx->db->valor("SELECT 1 FROM feedbacks WHERE usuario_id = ? AND tipo = 'avaliacao' AND estado_publicacao IN ('publicada','publicada_sem_texto')", [(int)$u['id']])) $this->revisaoPublica($tx);
            if ($auditoria) $this->auditarNaTx($tx, $auditoria['admin'], 'marcar_equipe', $usuarioPid, ['equipe' => $equipe]);
        });
    }

    /** Contato revelado no painel: a auditoria é gravada ANTES de decifrar (se não gravar, não revela). */
    public function revelarContato(string $pid, string $admin): ?string {
        $this->auditar($admin, 'contato_revelado', $pid);
        return $this->contato($pid);
    }

    /** Exclusão pelo painel (procedimento autorizado): versão vista, motivo e auditoria na mesma transação. */
    public const MOTIVOS_EXCLUSAO = ['pedido_do_titular', 'spam', 'dados_pessoais', 'registro_de_teste', 'duplicado', 'ilegal'];
    public function excluirPeloPainel(string $pid, int $versaoVista, string $motivo, array $auditoria): void {
        if (!in_array($motivo, self::MOTIVOS_EXCLUSAO, true)) throw new ErroFeedback('motivo_obrigatorio', 'Escolha o motivo da exclusão.');
        $this->escrever('exclusao', $pid, function (Tx $tx) use ($pid, $versaoVista, $motivo, $auditoria) {
            $f = $tx->db->linha('SELECT * FROM feedbacks WHERE publico_id = ?', [$pid]) ?? throw new ErroFeedback('nao_encontrado');
            $this->conferirVersao($f, $versaoVista);
            $this->excluirNaTx($tx, $pid, 'painel', false);
            $this->auditarNaTx($tx, $auditoria['admin'], 'exclusao', $pid, ['motivo' => $motivo, 'tipo' => $f['tipo']]);
        });
    }

    // ------------------------------------------------------------------ exclusão

    /**
     * Exclusão definitiva (pedido do titular, comprovante ou prazo). Se for legado, o registro é encerrado
     * ANTES de apagar (o gatilho exige), e uma lápide fica em exclusoes.
     */
    public function excluir(string $pid, string $motivo, bool $porPrazo = false): void {
        $this->escrever($porPrazo ? 'expiracao' : 'exclusao', $pid, function (Tx $tx) use ($pid, $motivo, $porPrazo) {
            if (!$this->excluirNaTx($tx, $pid, $motivo, $porPrazo)) throw new ErroFeedback('nao_vencido', 'O prazo deste feedback ainda não passou');
        });
    }

    /**
     * @return bool false quando $porPrazo e o feedback deixou de estar vencido (revalidação dentro da transação,
     *              correção 2: nada é apagado se, por exemplo, a avaliação voltou a ficar ativa).
     */
    public function excluirNaTx(Tx $tx, string $pid, string $motivo, bool $porPrazo): bool {
        $f = $tx->db->linha('SELECT * FROM feedbacks WHERE publico_id = ?', [$pid]);
        if ($f === null) { if ($porPrazo) return false; throw new ErroFeedback('nao_encontrado'); }
        $agora = $this->agora();
        if ($porPrazo && ($f['apagar_em'] === null || $f['apagar_em'] > $agora)) return false;
        if ($f['legado_chave'] !== null) {
            $r = $tx->db->linha('SELECT * FROM legado_registro WHERE (origem || \'|\' || legado_id || \'|\' || legado_criado_em) = ?', [$f['legado_chave']]);
            if ($r === null) throw new ErroFeedback('legado_sem_registro', $f['legado_chave']);
            $tx->upd('legado_registro', ['origem' => $r['origem'], 'legado_id' => (int)$r['legado_id'], 'legado_criado_em' => $r['legado_criado_em']],
                ['estado' => $porPrazo ? 'expirado' : 'excluido', 'feedback_publico_id' => null, 'encerrado_em' => $agora]);
        }
        $estado = $f['estado_publicacao'];
        if (in_array($estado, self::ATIVOS, true)) {
            $f = $this->tocar($tx, $f, ['estado_publicacao' => 'retirada', 'apagar_em' => $agora]);
        }
        $this->revogarAutorizacoes($tx, (int)$f['id']);
        // rascunhos da ponte deste feedback deixam de valer (cascata apagaria sem evento)
        foreach ($tx->db->linhas('SELECT id_hash FROM rascunhos WHERE feedback_id = ?', [(int)$f['id']]) as $r) $tx->del('rascunhos', ['id_hash' => $r['id_hash']]);
        $tx->ins('exclusoes', ['tipo' => 'feedback', 'alvo_publico_id' => $pid, 'motivo' => $motivo, 'pedido_em' => $agora, 'aplicado_em' => $agora,
            'apagar_em' => Prazos::somar($agora, Prazos::de($tx->db, 'lapide'))]);
        $tx->del('feedbacks', ['id' => (int)$f['id']]);
        if (in_array($estado, self::NO_AR, true)) $this->revisaoPublica($tx);
        return true;
    }

    /**
     * Exclusão pelo comprovante (correção 1): procurar a credencial, conferir validade, revogação, permissão
     * TOTAL e ausência de dono, e apagar acontecem na MESMA transação de escrita (BEGIN IMMEDIATE). Uma
     * credencial que passou a somente_leitura (o feedback ganhou dono) nunca exclui. Com $chaveIdem, a
     * resposta fica guardada (reenvio devolve o mesmo resultado).
     */
    public function excluirPorComprovante(string $comprovante, ?string $chaveIdem = null, string $rota = 'POST /acompanhamento/excluir', ?callable $falha = null): array {
        $b = Comprovante::ler($comprovante); $h = Comprovante::hash($b);
        $ch = $chaveIdem !== null ? Idempotencia::chaveHash($rota, 'cred:' . $h, $chaveIdem) : null;
        $cc = Idempotencia::corpoHash(['comprovante_hash' => $h]);
        return $this->escrever('exclusao', 'cred', function (Tx $tx) use ($h, $ch, $cc, $falha) {
            if ($ch !== null && ($rep = Idempotencia::procurar($tx, $this->cifra, $this->relogio, $ch, $cc)) !== null) return $rep;
            $c = $tx->db->linha('SELECT c.permissao, c.revogada_em, c.expira_em, f.publico_id, f.usuario_id FROM credenciais c JOIN feedbacks f ON f.id = c.feedback_id WHERE c.hash = ?', [$h]);
            if ($c === null || $c['revogada_em'] !== null || $c['expira_em'] <= $this->agora()) throw new ErroFeedback('nao_encontrado', 'Não encontrado.');
            if ($c['permissao'] !== 'total' || $c['usuario_id'] !== null) throw new ErroFeedback('gerenciado_pela_conta', 'Este feedback agora pertence a uma conta: apague pelo site, logado.');
            if ($falha) $falha('antes_de_apagar');
            $this->excluirNaTx($tx, $c['publico_id'], 'pedido_por_comprovante', false);
            $resp = ['excluido' => true];
            if ($ch !== null) Idempotencia::gravar($tx, $this->cifra, $this->relogio, $ch, $cc, 200, $resp);
            return ['status' => 200, 'dados' => $resp, 'repetido' => false];
        });
    }

    /**
     * Conta apagada (Arquitetura 12.2, correção 6): nome apagado, identidades e sessões apagadas, avaliação
     * ativa retirada, autorizações revogadas, credenciais revogadas, rascunhos cancelados.
     *  - $apagarMensagens = true: tudo o que era da conta é excluído (com lápide);
     *  - false: feedbacks privados e avaliações retiradas ficam DESVINCULADOS (usuario_id nulo) e com as
     *    credenciais revogadas; avaliações substituídas (que exigem dono) são excluídas.
     */
    public function apagarConta(int $usuarioId, bool $apagarMensagens = true): void {
        $this->escrever('conta_apagada', 'u:' . $usuarioId, function (Tx $tx) use ($usuarioId, $apagarMensagens) {
            $u = $tx->db->linha('SELECT * FROM usuarios WHERE id = ?', [$usuarioId]) ?? throw new ErroFeedback('nao_encontrado');
            if ($u['excluido_em'] !== null) throw new ErroFeedback('nao_encontrado');
            $agora = $this->agora(); $publico = false;
            foreach ($tx->db->linhas("SELECT id_hash, estado FROM rascunhos WHERE usuario_id = ?", [$usuarioId]) as $r) {
                if (in_array($r['estado'], ['confirmado', 'cancelado', 'expirado'], true)) $tx->upd('rascunhos', ['id_hash' => $r['id_hash']], ['usuario_id' => null]);
                else $tx->upd('rascunhos', ['id_hash' => $r['id_hash']], ['estado' => 'cancelado', 'usuario_id' => null, 'terminado_em' => $agora, 'versao' => (int)$tx->db->valor('SELECT versao FROM rascunhos WHERE id_hash = ?', [$r['id_hash']]) + 1]);
            }
            foreach ($tx->db->linhas('SELECT * FROM feedbacks WHERE usuario_id = ?', [$usuarioId]) as $f) {
                if (in_array($f['estado_publicacao'], self::NO_AR, true)) $publico = true;
                if (in_array($f['estado_publicacao'], self::ATIVOS, true)) {
                    $apagar = Prazos::somar($agora, Prazos::de($tx->db, 'retirada'));
                    $f = $this->tocar($tx, $f, ['estado_publicacao' => 'retirada', 'apagar_em' => $apagar]);
                    $this->ajustarCredenciais($tx, (int)$f['id'], $apagar);
                }
                $this->revogarAutorizacoes($tx, (int)$f['id']);
                foreach ($tx->db->linhas('SELECT hash FROM credenciais WHERE feedback_id = ? AND revogada_em IS NULL', [(int)$f['id']]) as $c)
                    $tx->upd('credenciais', ['hash' => $c['hash']], ['revogada_em' => $agora]);
                if ($apagarMensagens || $f['estado_publicacao'] === 'substituida') { $this->excluirNaTx($tx, $f['publico_id'], 'conta_apagada', false); continue; }
                $this->tocar($tx, $f, ['usuario_id' => null]);
            }
            foreach ($tx->db->linhas('SELECT id FROM identidades WHERE usuario_id = ?', [$usuarioId]) as $i) $tx->del('identidades', ['id' => (int)$i['id']]);
            foreach ($tx->db->linhas('SELECT id_hash FROM sessoes WHERE usuario_id = ?', [$usuarioId]) as $s) $tx->del('sessoes', ['id_hash' => $s['id_hash']]);
            $tx->upd('usuarios', ['id' => $usuarioId], ['nome_exibicao' => null, 'excluido_em' => $agora]);
            $tx->ins('exclusoes', ['tipo' => 'conta', 'alvo_publico_id' => $u['publico_id'], 'motivo' => 'pedido_do_titular', 'pedido_em' => $agora,
                'aplicado_em' => $agora, 'apagar_em' => Prazos::somar($agora, Prazos::de($tx->db, 'lapide'))]);
            if ($publico) $this->revisaoPublica($tx);
        });
    }

    // ------------------------------------------------------------------ leituras públicas e do dono

    /**
     * [F4] Correção 1: UM critério de visibilidade pública para tudo (lista, detalhe, média, distribuição, contagem,
     * indicadores "No site" do painel): avaliação publicada (com ou sem texto), não é teste, não é legado, conta
     * existente (não excluída) e que NÃO é da equipe. Antes, a lista e o detalhe não excluíam a equipe.
     */
    public const SQL_PUBLICA = "FROM feedbacks f JOIN usuarios u ON u.id = f.usuario_id
            WHERE f.tipo = 'avaliacao' AND f.estado_publicacao IN ('publicada','publicada_sem_texto') AND f.teste = 0 AND f.legado = 0
              AND u.excluido_em IS NULL AND u.equipe = 0";

    /** Média pública (Arquitetura 10.3), com o critério único. */
    public function resumoPublico(): array {
        $l = $this->db->linhas('SELECT f.nota, COUNT(*) n ' . self::SQL_PUBLICA . ' GROUP BY f.nota');
        $dist = ['1' => 0, '2' => 0, '3' => 0, '4' => 0, '5' => 0]; $tot = 0; $soma = 0;
        foreach ($l as $r) { $dist[(string)$r['nota']] = (int)$r['n']; $tot += (int)$r['n']; $soma += (int)$r['nota'] * (int)$r['n']; }
        return ['media' => $tot ? round($soma / $tot, 1) : null, 'total' => $tot, 'distribuicao' => $dist, 'poucas' => $tot < 5,
            'revisao' => (int)$this->db->valor("SELECT valor FROM config WHERE chave = 'revisao_publica'")];
    }

    /** Lista pública com filtros (Contrato 3). Devolve linhas internas; a API monta AvaliacaoPublica. */
    public function listaPublica(int $pagina = 1, int $porPagina = 10, string $ordem = 'recentes', ?int $nota = null, bool $comTexto = false): array {
        $w = ''; $p = [];
        if ($nota !== null) { $w .= ' AND f.nota = ?'; $p[] = $nota; }
        if ($comTexto) $w .= " AND f.estado_publicacao = 'publicada' AND f.texto <> ''";
        $ord = match ($ordem) { 'antigas' => 'f.criado_em ASC, f.id ASC', 'nota_alta' => 'f.nota DESC, f.criado_em DESC, f.id DESC',
            'nota_baixa' => 'f.nota ASC, f.criado_em DESC, f.id DESC', default => 'f.criado_em DESC, f.id DESC' };
        $total = (int)$this->db->valor('SELECT COUNT(*) ' . self::SQL_PUBLICA . $w, $p);
        $off = max(0, ($pagina - 1) * $porPagina);
        $itens = $this->db->linhas('SELECT f.*, u.nome_exibicao ' . self::SQL_PUBLICA . $w . " ORDER BY $ord LIMIT $porPagina OFFSET $off", $p);
        return ['itens' => $itens, 'total' => $total];
    }

    public function umaPublica(string $pid): ?array {
        return $this->db->linha('SELECT f.*, u.nome_exibicao ' . self::SQL_PUBLICA . ' AND f.publico_id = ?', [$pid]);
    }

    public function respostaPublica(int $fid): ?array {
        return $this->db->linha('SELECT * FROM respostas WHERE feedback_id = ? AND publica = 1 ORDER BY criada_em DESC, id DESC LIMIT 1', [$fid]);
    }
    public function respostas(int $fid): array {
        return $this->db->linhas('SELECT * FROM respostas WHERE feedback_id = ? ORDER BY criada_em, id', [$fid]);
    }
    /**
     * Acompanhamento de vários comprovantes (Contrato 7, correção 5). Filtro incremental:
     *  - $cursor (preferido): só o que mudou com feedbacks.mudanca > cursor. É um contador gravado na mesma
     *    transação de cada mudança, então duas respostas no mesmo segundo nunca se perdem;
     *  - $desde (compatível com o contrato F1.2): atualizado_em > desde (resolução de 1 s).
     * Devolve o cursor atual LIDO ANTES das linhas (uma mudança que chegue no meio aparece na próxima consulta).
     * Comprovante inválido, vencido, revogado ou de feedback apagado: vai para nao_encontrados.
     */
    public function consultarVarios(array $comprovantes, ?string $desde = null, ?int $cursor = null): array {
        $cursorAgora = $this->cursorAtual();
        $itens = []; $nao = [];
        foreach (array_values($comprovantes) as $i => $c) {
            try { $f = is_string($c) ? $this->consultar($c) : null; } catch (ErroFeedback) { $f = null; }
            if ($f === null) { $nao[] = $i; continue; }
            if ($cursor !== null && (int)$f['mudanca'] <= $cursor) continue;
            if ($desde !== null && $f['atualizado_em'] <= $desde) continue;
            $itens[] = ['posicao' => $i, 'feedback' => $f];
        }
        return ['itens' => $itens, 'nao_encontrados' => $nao, 'cursor' => $cursorAgora];
    }

    public function cursorAtual(): int { return (int)$this->db->valor("SELECT valor FROM config WHERE chave = 'cursor_mudancas'"); }
}
