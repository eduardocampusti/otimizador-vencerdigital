<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * API v2 (Contrato de integração F1.2 + ajustes F2A/F2B). Uma classe com a tabela de rotas e os tratadores.
 * Regras de todas as rotas:
 *  - respostas JSON com objetos públicos FECHADOS (montados campo a campo; nunca uma linha do banco);
 *  - corpo estrito: campo desconhecido recusa o envio inteiro; limites de corpo e de texto;
 *  - POST/PUT/DELETE com o cookie de sessão: csrf no corpo + Origin (ou Sec-Fetch-Site: same-origin);
 *  - privadas com Cache-Control: no-store; públicas com no-cache + ETag (304 quando nada mudou);
 *  - ⓘ = Idempotency-Key obrigatória; reenvio devolve a mesma resposta com Idempotent-Replayed: true.
 */
final class Api {
    private ?Feedback $fb = null;
    private ?Limites $limites = null;
    private Relogio $relogio;
    private ?array $sessao = null;
    private array $novosCookies = [];
    private string $rota = '?';

    public function __construct(private readonly Configuracao $cfg) { $this->relogio = $cfg->relogio(); }

    private function fb(): Feedback {
        if ($this->fb) return $this->fb;
        $cifra = new Cifra($this->cfg->dados . '/chaves');
        $db = Banco::abrir($this->cfg->feedbackSqlite(), $this->cfg->ambiente);
        $tok = (string)$db->valor("SELECT valor FROM config WHERE chave = 'conferencia_chave'");
        if (!$tok || !Cifra::conferirToken($cifra, $tok)) throw new ErroFeedback('chave_errada', 'As chaves não são as deste banco');
        return $this->fb = new Feedback($db, $cifra, $this->relogio);
    }
    private function limites(): Limites {
        return $this->limites ??= new Limites($this->cfg->dados, $this->relogio, (array)($this->cfg->c['limites'] ?? []));
    }

    /** IP usado nos limites. Só fora da produção, e só se a configuração permitir, aceita X-Teste-IP (dados sintéticos). */
    private function ip(Pedido $p): string {
        if ($this->cfg->ambiente !== 'producao' && !empty($this->cfg->c['ip_de_teste']) && ($t = $p->cab('x-teste-ip')) !== null) return $t;
        return $p->ip;
    }

    // ================================================================ rotas

    private function rotas(): array {
        $fb = '(fb_[A-Za-z0-9_-]{12})';
        return [
            ['GET', '#^/avaliacoes$#', 'avaliacoes', '/avaliacoes'],
            ['GET', '#^/avaliacoes/resumo$#', 'resumo', '/avaliacoes/resumo'],
            ['GET', '#^/avaliacoes/minha$#', 'minhaVer', '/avaliacoes/minha'],
            ['PUT', '#^/avaliacoes/minha$#', 'minhaEditar', '/avaliacoes/minha'],
            ['DELETE', '#^/avaliacoes/minha$#', 'minhaRetirar', '/avaliacoes/minha'],
            ['GET', "#^/avaliacoes/$fb$#", 'avaliacao', '/avaliacoes/{id}'],
            ['POST', '#^/avaliacoes$#', 'avaliar', '/avaliacoes'],
            ['GET', '#^/saude$#', 'saude', '/saude'],
            ['GET', '#^/regras$#', 'regras', '/regras'],
            ['GET', '#^/provedores$#', 'provedores', '/provedores'],
            ['GET', '#^/sessao$#', 'sessaoVer', '/sessao'],
            ['GET', '#^/entrar/google$#', 'entrar', '/entrar/google'],
            ['GET', '#^/entrar/google/retorno$#', 'retorno', '/entrar/google/retorno'],
            ['POST', '#^/sair$#', 'sair', '/sair'],
            ['GET', '#^/conta$#', 'contaVer', '/conta'],
            ['PUT', '#^/conta$#', 'contaNome', '/conta'],
            ['DELETE', '#^/conta$#', 'contaApagar', '/conta'],
            ['POST', '#^/feedbacks$#', 'feedbackCriar', '/feedbacks'],
            ['GET', '#^/meus-feedbacks$#', 'meusFeedbacks', '/meus-feedbacks'],
            ['GET', "#^/meus-feedbacks/$fb$#", 'meuFeedback', '/meus-feedbacks/{id}'],
            ['POST', '#^/acompanhamento/consultar$#', 'acompConsultar', '/acompanhamento/consultar'],
            ['POST', '#^/acompanhamento/excluir$#', 'acompExcluir', '/acompanhamento/excluir'],
            ['POST', '#^/rascunhos/estado$#', 'rascEstado', '/rascunhos/estado'],
            ['POST', '#^/rascunhos/aprovar-pareamento$#', 'rascAprovar', '/rascunhos/aprovar-pareamento'],
            ['POST', '#^/rascunhos/recusar-pareamento$#', 'rascRecusar', '/rascunhos/recusar-pareamento'],
            ['POST', '#^/rascunhos/confirmar$#', 'rascConfirmar', '/rascunhos/confirmar'],
            ['POST', '#^/rascunhos/cancelar$#', 'rascCancelarApp', '/rascunhos/cancelar'],
            ['POST', '#^/rascunhos/abrir$#', 'rascAbrir', '/rascunhos/abrir'],
            ['POST', '#^/rascunhos/parear$#', 'rascParear', '/rascunhos/parear'],
            ['GET', '#^/rascunhos/atual$#', 'rascAtual', '/rascunhos/atual'],
            ['POST', '#^/rascunhos/atual/autorizar$#', 'rascAutorizar', '/rascunhos/atual/autorizar'],
            ['POST', '#^/rascunhos/atual/cancelar$#', 'rascCancelarSite', '/rascunhos/atual/cancelar'],
        ];
    }

    public function processar(Pedido $p): Resposta {
        $t0 = hrtime(true); $codigo = null;
        try {
            $r = $this->despachar($p);
        } catch (ErroHttp $e) {
            $codigo = $e->codigo; $r = Erros::resposta($e->codigo, $e->campo, $e->dados);
            foreach ($e->cabecalhos as $k => $v) $r->cabecalhos[$k] = $v;
        } catch (ErroFeedback $e) {
            $codigo = isset(Erros::MAPA[$e->codigo]) ? $e->codigo : 'erro_interno';
            $campo = ['nota_invalida' => 'nota', 'texto_invalido' => 'texto', 'tipo_invalido' => 'tipo', 'contato_invalido' => 'contato', 'nome_invalido' => 'nome',
                'credencial_invalida' => 'credencial', 'comprovante_invalido' => 'comprovante'][$codigo] ?? ($codigo === 'valor_invalido' && preg_match('/^[a-z_]{2,30}$/', $e->getMessage()) ? $e->getMessage() : null);
            $r = Erros::resposta($codigo, $campo, isset(Erros::MAPA[$e->codigo]) ? $this->dadosPublicosDoErro($e) : []);
            if ($codigo === 'erro_interno') $codigo = 'erro_interno:' . $e->codigo;
        } catch (\PDOException $e) {
            $ocupado = str_contains($e->getMessage(), 'locked') || str_contains($e->getMessage(), 'busy');
            $codigo = $ocupado ? 'ocupado' : 'erro_interno:pdo';
            $r = Erros::resposta($ocupado ? 'ocupado' : 'erro_interno');
        } catch (\Throwable $e) {
            $codigo = 'erro_interno:' . (new \ReflectionClass($e))->getShortName();
            $r = Erros::resposta('erro_interno');
        }
        if (!isset($r->cabecalhos['Cache-Control'])) $r->cabecalhos['Cache-Control'] = 'no-store';
        $r->cabecalhos += ['X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer', 'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'", 'Cross-Origin-Resource-Policy' => 'same-origin', 'X-Robots-Tag' => 'noindex'];
        foreach ($this->novosCookies as $c) $r->cookies[] = $c;
        Log::gravar($this->cfg->dados . '/logs', $this->relogio, $p->metodo, $this->rota, $r->status, (hrtime(true) - $t0) / 1e6, $codigo);
        return $r;
    }

    /** Dados que podem acompanhar um erro de domínio (estado atual, id da avaliação existente). Nunca segredo. */
    private function dadosPublicosDoErro(ErroFeedback $e): array {
        $d = [];
        foreach (['estado', 'versao', 'id'] as $k) if (isset($e->dados[$k]) && (is_string($e->dados[$k]) || is_int($e->dados[$k]))) $d[$k] = $e->dados[$k];
        return $d;
    }

    private function despachar(Pedido $p): Resposta {
        if (!$this->cfg->v2Ligada()) throw new ErroHttp('v2_desligada');
        if ($this->cfg->manutencao()) throw new ErroHttp('manutencao', null, [], ['Retry-After' => '30']);
        $metodoOk = false;
        foreach ($this->rotas() as [$m, $re, $h, $nome]) {
            if (!preg_match($re, $p->caminho, $mm)) continue;
            $metodoOk = true;
            if ($m !== $p->metodo) continue;
            $this->rota = $nome;
            $this->sessao = (new Sessoes($this->fb()))->doCookie($p->cookie(Sessoes::COOKIE));
            return $this->$h($p, $mm[1] ?? null);
        }
        if ($metodoOk) { $this->rota = 'metodo'; throw new ErroHttp('metodo_nao_permitido'); }
        $this->rota = '404';
        throw new ErroHttp('nao_encontrado');
    }

    // ================================================================ utilidades de rota

    private function temCookie(Pedido $p): bool { return $p->cookie(Sessoes::COOKIE) !== null; }

    /** Corpo estrito; se veio com o cookie de sessão, exige csrf certo e origem conferida. */
    private function corpo(Pedido $p, array $regras, int $max = 8192): array {
        $d = Corpo::ler($p, $regras, $max);
        if ($this->temCookie($p)) {
            $origem = $p->cab('origin');
            $ok = $origem !== null ? in_array($origem, $this->cfg->origens(), true) : ($p->cab('sec-fetch-site') === 'same-origin');
            if (!$ok || $this->sessao === null || !is_string($d['csrf'] ?? null) || !hash_equals((string)$this->sessao['dados']['csrf'], $d['csrf']))
                throw new ErroHttp('csrf_invalido');
        }
        unset($d['csrf']);
        return $d;
    }

    private function chaveIdem(Pedido $p): string {
        $k = $p->cab('idempotency-key');
        if ($k === null || !preg_match(Idempotencia::UUID4, $k)) throw new ErroHttp('chave_idempotencia_invalida');
        return $k;
    }

    private function logado(): array {
        if ($this->sessao === null || empty($this->sessao['usuario_id'])) throw new ErroHttp('nao_autenticado');
        $u = $this->fb()->db->linha('SELECT * FROM usuarios WHERE id = ? AND excluido_em IS NULL', [(int)$this->sessao['usuario_id']]);
        if ($u === null) throw new ErroHttp('nao_autenticado');
        return $u;
    }
    private function exigirLoginRecente(): void {
        $em = $this->sessao['dados']['reautenticada_em'] ?? null;
        if (!is_string($em) || $em > U::agora($this->relogio)
            || $em <= U::data($this->relogio->agora()->sub(new \DateInterval('PT10M')))) throw new ErroHttp('reautenticar');
    }

    private function limite(string $op, Pedido $p, array $ids = [], bool $soConferir = false): void {
        $this->limites()->registrar($op, $ids + ['origem' => $this->ip($p)], $soConferir);
    }

    private static function data(?string $utc): ?string {
        return $utc === null ? null : (new \DateTimeImmutable($utc))->setTimezone(new \DateTimeZone('America/Sao_Paulo'))->format('Y-m-d\TH:i:sP');
    }
    private static function dataEntrada(mixed $v, string $campo): string {
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/', $v)) throw new ErroHttp('valor_invalido', $campo);
        try { return U::data(new \DateTimeImmutable($v)); } catch (\Throwable) { throw new ErroHttp('valor_invalido', $campo); }
    }

    private function pagina(Pedido $p): array {
        $pg = $p->consulta['pagina'] ?? '1'; $pp = $p->consulta['por_pagina'] ?? '10';
        if (!is_string($pg) || !ctype_digit($pg) || (int)$pg < 1 || (int)$pg > 1000) throw new ErroHttp('valor_invalido', 'pagina');
        if (!is_string($pp) || !ctype_digit($pp) || (int)$pp < 1 || (int)$pp > 50) throw new ErroHttp('valor_invalido', 'por_pagina');
        return [(int)$pg, (int)$pp];
    }

    /**
     * [F3] Correção B: dados e revisão (ETag) lidos na MESMA transação de leitura ($montar roda dentro dela).
     * Antes a revisão era lida depois, em consulta separada, e podia pertencer a outro estado do banco.
     */
    private function publicaComEtag(Pedido $p, callable $montar, string $variante): Resposta {
        [$dados, $rev] = $this->fb()->db->ler(function (Banco $db) use ($montar) {
            $d = $montar();
            $db->gancho('meio_da_leitura');
            return [$d, (int)$db->valor("SELECT valor FROM config WHERE chave = 'revisao_publica'")];
        });
        $etag = '"r' . $rev . '-' . substr(hash('sha256', $variante), 0, 12) . '"';
        $inm = $p->cab('if-none-match');
        if ($inm !== null && in_array($etag, array_map('trim', explode(',', $inm)), true)) { $r = new Resposta(304, null); }
        else $r = Resposta::ok($dados);
        $r->cabecalhos['ETag'] = $etag; $r->cabecalhos['Cache-Control'] = 'no-cache';
        return $r;
    }

    // ================================================================ objetos públicos (fechados)

    private function avaliacaoPublica(array $f): array {
        $semTexto = $f['estado_publicacao'] === 'publicada_sem_texto';
        $resp = $this->fb()->respostaPublica((int)$f['id']);
        return ['id' => $f['publico_id'], 'nota' => (int)$f['nota'], 'texto' => ($semTexto || $f['texto'] === '') ? null : $f['texto'],
            'texto_removido' => $semTexto ? $f['motivo_publico'] : null, 'autor' => ['nome' => $f['nome_exibicao']],
            'origem' => in_array($f['origem'], ['app', 'site'], true) ? $f['origem'] : 'site', 'versao_app' => $f['origem'] === 'app' ? $f['versao_app'] : null,
            'criada_em' => self::data($f['criado_em']), 'editada_em' => self::data($f['editada_em']),
            'resposta' => $resp ? ['texto' => $resp['texto'], 'criada_em' => self::data($resp['criada_em']), 'editada_em' => self::data($resp['editada_em'])] : null];
    }

    private function meuFeedbackObj(array $f): array {
        return ['id' => $f['publico_id'], 'tipo' => $f['tipo'], 'nota' => $f['nota'] === null ? null : (int)$f['nota'], 'texto' => $f['texto'],
            'estado_publicacao' => $f['estado_publicacao'], 'motivo_publico' => $f['motivo_publico'], 'estado_atendimento' => $f['estado_atendimento'],
            'versao_implementada' => $f['versao_implementada'], 'gerenciado_pela_conta' => $f['usuario_id'] !== null,
            'criado_em' => self::data($f['criado_em']), 'atualizado_em' => self::data($f['atualizado_em']),
            'respostas' => array_map(fn($r) => ['id' => $r['publico_id'], 'texto' => $r['texto'], 'publica' => (bool)$r['publica'],
                'criada_em' => self::data($r['criada_em']), 'editada_em' => self::data($r['editada_em'])], $this->fb()->respostas((int)$f['id']))];
    }

    private function ativaDe(int $usuarioId): ?array {
        return $this->fb()->db->linha("SELECT * FROM feedbacks WHERE usuario_id = ? AND tipo = 'avaliacao' AND estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta')", [$usuarioId]);
    }

    /** Rascunho visto pelo NAVEGADOR (Contrato 2.6): sem conteúdo antes de 'aberto'. */
    private function rascunhoSite(array $r): array {
        $pt = new Ponte($this->fb()); $ef = $pt->estadoEfetivo($r);
        $abre = in_array($ef, ['aberto', 'autorizado_no_site', 'confirmado'], true);
        $f = $abre ? $this->fb()->db->linha('SELECT * FROM feedbacks WHERE id = ?', [(int)$r['feedback_id']]) : null;
        $sub = null;
        if ($abre && $f && !empty($this->sessao['usuario_id']) && $ef !== 'confirmado') {
            $a = $this->ativaDe((int)$this->sessao['usuario_id']);
            if ($a && $a['publico_id'] !== $f['publico_id']) $sub = ['nota' => (int)$a['nota'], 'criada_em' => self::data($a['criado_em'])];
        }
        return ['estado' => $ef, 'versao' => (int)$r['versao'], 'codigo' => Ponte::formatarCodigo($r['codigo']),
            'nota' => $f ? (int)$f['nota'] : null, 'texto' => $f ? $f['texto'] : null,
            'numero_pareamento' => $ef === 'pareamento_pendente' ? $r['numero_pareamento'] : null,
            'nome_escolhido' => $abre ? $r['nome_escolhido'] : null, 'vai_substituir' => $sub, 'expira_em' => self::data($r['expira_em'])];
    }

    /** Rascunho visto pelo APP (Contrato 8.1). */
    private function rascunhoApp(array $r): array {
        $pt = new Ponte($this->fb()); $ef = $pt->estadoEfetivo($r);
        $aut = $ef === 'autorizado_no_site';
        $sub = null; $texto = null;
        if ($aut) {
            if ($r['substitui_publico_id']) { $a = $this->fb()->porPublico($r['substitui_publico_id']); if ($a) $sub = ['nota' => (int)$a['nota'], 'criada_em' => self::data($a['criado_em'])]; }
            $texto = 'Publicar como ' . $r['nome_escolhido'] . ' (conta Google)' . ($sub ? ', substituindo a sua avaliação de ' . $sub['nota'] . ' estrela' . ($sub['nota'] > 1 ? 's' : '') . ' de '
                . (new \DateTimeImmutable($sub['criada_em']))->format('d/m') : '') . '?';
        }
        return ['estado' => $ef, 'versao' => (int)$r['versao'], 'numero_pareamento' => $ef === 'pareamento_pendente' ? $r['numero_pareamento'] : null,
            'nome_escolhido' => $aut ? $r['nome_escolhido'] : null, 'provedor' => $aut ? 'google' : null, 'acao' => $aut ? $r['acao'] : null,
            'vai_substituir' => $sub, 'texto_confirmacao' => $texto, 'resumo_confirmacao' => $aut ? $r['resumo_confirmacao'] : null, 'expira_em' => self::data($r['expira_em'])];
    }

    // ================================================================ leitura pública

    private function avaliacoes(Pedido $p): Resposta {
        $this->limite('leitura_publica', $p);
        [$pg, $pp] = $this->pagina($p);
        $ordem = $p->consulta['ordem'] ?? 'recentes';
        if (!in_array($ordem, ['recentes', 'antigas', 'nota_alta', 'nota_baixa'], true)) throw new ErroHttp('valor_invalido', 'ordem');
        $nota = $p->consulta['nota'] ?? null;
        if ($nota !== null && (!is_string($nota) || !preg_match('/^[1-5]$/', $nota))) throw new ErroHttp('valor_invalido', 'nota');
        $ct = $p->consulta['com_texto'] ?? null;
        if ($ct !== null && !in_array($ct, ['0', '1'], true)) throw new ErroHttp('valor_invalido', 'com_texto');
        return $this->publicaComEtag($p, function () use ($pg, $pp, $ordem, $nota, $ct) {
            $l = $this->fb()->listaPublica($pg, $pp, $ordem, $nota === null ? null : (int)$nota, $ct === '1');
            return ['itens' => array_map(fn($f) => $this->avaliacaoPublica($f), $l['itens']), 'pagina' => $pg, 'por_pagina' => $pp,
                'total' => $l['total'], 'paginas' => (int)ceil($l['total'] / $pp)];
        }, "lista|$pg|$pp|$ordem|$nota|$ct");
    }

    private function resumo(Pedido $p): Resposta {
        $this->limite('leitura_publica', $p);
        return $this->publicaComEtag($p, function () {
            $r = $this->fb()->resumoPublico();
            $em = $this->fb()->db->valor("SELECT valor FROM config WHERE chave = 'revisao_publica_em'") ?: null;
            return ['media' => $r['media'], 'total' => $r['total'], 'distribuicao' => $r['distribuicao'], 'poucas' => $r['poucas'], 'atualizado_em' => self::data($em)];
        }, 'resumo');
    }

    private function avaliacao(Pedido $p, string $id): Resposta {
        $this->limite('leitura_publica', $p);
        return $this->publicaComEtag($p, function () use ($id) {
            $f = $this->fb()->umaPublica($id) ?? throw new ErroHttp('nao_encontrado');
            return $this->avaliacaoPublica($f);
        }, "uma|$id");
    }

    private function saude(): Resposta {
        return Resposta::ok(['api' => 2]);
    }

    private function regras(Pedido $p): Resposta {
        $m = [['dados_pessoais', 'continha dados pessoais', 'Comentário removido: continha dados pessoais.'], ['ofensa', 'linguagem ofensiva', 'Comentário removido: linguagem ofensiva.'],
            ['fora_do_tema', 'não fala do Otimizador', 'Comentário removido: não fala do Otimizador.'], ['ilegal', 'conteúdo ilegal', null], ['spam', 'propaganda ou spam', null],
            ['duplicada', 'avaliação repetida', null], ['conflito_de_interesse', 'conflito de interesse', null]];
        $r = Resposta::ok(['motivos' => array_map(fn($x) => ['codigo' => $x[0], 'nome' => $x[1], 'mensagem_publica' => $x[2]], $m), 'conferencia_dias_uteis' => 3,
            'texto_regras' => 'Uma avaliação por conta. A equipe confere antes de publicar. Nota baixa ou crítica nunca é motivo para esconder uma avaliação. A equipe da VencerDigital não avalia o próprio produto. "Enviada pelo aplicativo" quer dizer que a avaliação começou no Otimizador, não que a instalação foi verificada.']);
        $r->cabecalhos['Cache-Control'] = 'public, max-age=3600';
        return $r;
    }
    /** [F4] Reflete a disponibilidade REAL do login: configurado, bibliotecas carregadas e provedor respondendo. */
    private function provedores(Pedido $p): Resposta {
        $r = Resposta::ok(['provedores' => Oidc::disponivel($this->cfg, $this->relogio) ? ['google'] : []]);
        $r->cabecalhos['Cache-Control'] = 'public, max-age=60';
        return $r;
    }

    // ================================================================ sessão e login

    private function garantirSessao(): array {
        if ($this->sessao) return $this->sessao;
        $s = (new Sessoes($this->fb()))->criar();
        $this->novosCookies[] = Sessoes::cookie($s['id'], $this->cfg->cookieSeguro(), 30 * 86400);
        return $this->sessao = $s;
    }

    private function sessaoVer(Pedido $p): Resposta {
        $s = $this->garantirSessao();
        $vista = $s['dados']['vista_em'] ?? null;
        if ($vista === null || $vista < U::data($this->relogio->agora()->sub(new \DateInterval('PT30M')))) {
            $s['dados']['vista_em'] = U::agora($this->relogio);
            (new Sessoes($this->fb()))->salvarDados($s); $this->sessao = $s;
        }
        $u = !empty($s['usuario_id']) ? $this->fb()->db->linha('SELECT * FROM usuarios WHERE id = ? AND excluido_em IS NULL', [(int)$s['usuario_id']]) : null;
        $pt = new Ponte($this->fb());
        return Resposta::ok(['logado' => $u !== null, 'usuario' => $u ? ['nome' => $u['nome_exibicao'], 'provedor' => 'google'] : null, 'csrf' => $s['dados']['csrf'],
            'tem_avaliacao' => $u ? $this->ativaDe((int)$u['id']) !== null : false, 'rascunho' => $pt->daSessao($s) !== null,
            'autenticada_ha_segundos' => $u && $s['autenticada_em'] ? $this->relogio->agora()->getTimestamp() - (new \DateTimeImmutable($s['autenticada_em']))->getTimestamp() : null]);
    }

    private const VOLTAR = ['/avaliacoes/', '/avaliacoes/confirmar/', '/minha-conta/', '/acompanhar/'];
    private static function voltar(mixed $v): string { return is_string($v) && in_array($v, self::VOLTAR, true) ? $v : '/avaliacoes/'; }

    /** [F4] Login desligado com segurança: sem configuração completa ou sem as bibliotecas, nada é tentado. */
    private function oidc(): Oidc {
        if (!Oidc::configurado($this->cfg)) throw new ErroFeedback('oidc_desligado', 'Login não configurado');
        if (!Dependencias::carregar($this->cfg)) throw new ErroFeedback('oidc_desligado', 'Bibliotecas do login ausentes: ' . Dependencias::$erro);
        return new Oidc($this->cfg->c['oidc'], $this->cfg->dados . '/cache', $this->relogio);
    }

    private function entrar(Pedido $p): Resposta {
        $voltar = self::voltar($p->consulta['voltar'] ?? null);
        $this->limite('login', $p);
        $reaut = ($p->consulta['reautenticar'] ?? null) === '1';
        if ($reaut && empty($this->sessao['usuario_id'])) return Resposta::redirecionar($this->cfg->siteUrl() . $voltar . '#login=erro');
        $s = $this->garantirSessao();
        try { $i = $this->oidc()->inicio($reaut); }
        catch (ErroFeedback $e) {
            Log::gravar($this->cfg->dados . '/logs', $this->relogio, 'GET', '/entrar/google', 302, 0, $e->codigo);
            return Resposta::redirecionar($this->cfg->siteUrl() . $voltar . '#login=' . ($e->codigo === 'oidc_desligado' ? 'indisponivel' : 'erro'));
        }
        $s['dados']['oidc'] = $i['guardar'] + ['voltar' => $voltar];
        (new Sessoes($this->fb()))->salvarDados($s);
        return Resposta::redirecionar($i['url']);
    }

    private function retorno(Pedido $p): Resposta {
        $s = $this->sessao;
        $g = $s['dados']['oidc'] ?? null;
        $voltar = self::voltar($g['voltar'] ?? null);
        $erro = fn(string $q) => Resposta::redirecionar($this->cfg->siteUrl() . $voltar . '#login=' . $q);
        if ($s === null || !is_array($g)) return $erro('erro');
        unset($s['dados']['oidc']);                                   // uso único: apaga ANTES de validar
        (new Sessoes($this->fb()))->salvarDados($s);
        if (isset($p->consulta['error'])) return $erro($p->consulta['error'] === 'access_denied' ? 'cancelado' : 'erro');
        $state = $p->consulta['state'] ?? null; $code = $p->consulta['code'] ?? null;
        if (!is_string($state) || !is_string($code) || $code === '') return $erro('erro');
        try { $id = $this->oidc()->retorno($g, $state, $code); }
        catch (ErroFeedback $e) {
            Log::gravar($this->cfg->dados . '/logs', $this->relogio, 'GET', '/entrar/google/retorno', 302, 0, $e->codigo);
            return $erro($e->codigo === 'oidc_reautenticacao' ? 'reautenticacao' : 'erro');
        }
        $fb = $this->fb();
        $reautenticada = ($g['reautenticar'] ?? false) === true;
        if ($reautenticada) {
            // reautenticação: precisa ser a MESMA conta da sessão; senão nada muda
            $atual = $fb->db->valor('SELECT usuario_id FROM identidades WHERE emissor = ? AND sujeito = ?', [$id['emissor'], $id['sujeito']]);
            if ((int)$atual !== (int)($s['usuario_id'] ?? 0)) { Log::gravar($this->cfg->dados . '/logs', $this->relogio, 'GET', '/entrar/google/retorno', 302, 0, 'oidc_outra_conta'); return $erro('outra_conta'); }
        }
        $uid = $fb->escrever('identidade', 'u', function (Tx $tx) use ($fb, $id) {
            $i = $tx->db->linha('SELECT i.usuario_id FROM identidades i JOIN usuarios u ON u.id = i.usuario_id WHERE i.emissor = ? AND i.sujeito = ? AND u.excluido_em IS NULL', [$id['emissor'], $id['sujeito']]);
            if ($i) return (int)$i['usuario_id'];
            $uid = $fb->criarUsuarioNaTx($tx, U::id('u'));
            $tx->ins('identidades', ['usuario_id' => $uid, 'provedor' => 'google', 'emissor' => $id['emissor'], 'sujeito' => $id['sujeito'], 'criado_em' => $fb->agora()]);
            return $uid;
        });
        $novo = (new Sessoes($fb))->trocarNoLogin($s, $uid, $reautenticada);
        $this->novosCookies[] = Sessoes::cookie($novo['id'], $this->cfg->cookieSeguro(), 30 * 86400);
        return Resposta::redirecionar($this->cfg->siteUrl() . $voltar);
    }

    private function sair(Pedido $p): Resposta {
        $this->corpo($p, ['csrf' => [true, ['string']]]);
        if ($this->sessao) (new Sessoes($this->fb()))->apagar($this->sessao);
        $this->novosCookies[] = Sessoes::cookieApagar($this->cfg->cookieSeguro());
        return Resposta::ok((object)[]);
    }

    // ================================================================ conta

    private function contaVer(Pedido $p): Resposta {
        $u = $this->logado();
        return Resposta::ok(['nome' => $u['nome_exibicao'], 'provedores' => ['google'], 'criada_em' => self::data($u['criado_em']), 'tem_avaliacao' => $this->ativaDe((int)$u['id']) !== null]);
    }
    private function contaNome(Pedido $p): Resposta {
        $u = $this->logado();
        $d = $this->corpo($p, ['csrf' => [true, ['string']], 'nome' => [true, ['string']]]);
        Feedback::validarNome($d['nome']);
        $this->limite('conta', $p, ['conta' => $u['publico_id']]);
        $this->fb()->renomear((int)$u['id'], $d['nome']);
        return Resposta::ok((object)[]);
    }
    private function contaApagar(Pedido $p): Resposta {
        $u = $this->logado();
        $d = $this->corpo($p, ['csrf' => [true, ['string']], 'apagar_mensagens' => [true, ['bool']]]);
        $this->exigirLoginRecente();
        $this->fb()->apagarConta((int)$u['id'], $d['apagar_mensagens']);
        $this->novosCookies[] = Sessoes::cookieApagar($this->cfg->cookieSeguro());
        return Resposta::ok((object)[]);
    }

    // ================================================================ avaliar pelo site

    private function avaliar(Pedido $p): Resposta {
        $u = $this->logado();
        $d = $this->corpo($p, ['csrf' => [true, ['string']], 'nota' => [true, ['int']], 'texto' => [true, ['string']], 'nome' => [true, ['string']], 'autorizo_publicar' => [true, ['bool']]]);
        $k = $this->chaveIdem($p);
        if ($d['autorizo_publicar'] !== true) throw new ErroHttp('valor_invalido', 'autorizo_publicar');
        Feedback::validar(['tipo' => 'avaliacao', 'nota' => $d['nota'], 'texto' => $d['texto'], 'origem' => 'site']); Feedback::validarNome($d['nome']);
        $this->limite('avaliacao_site', $p, ['conta' => $u['publico_id']]);
        $r = $this->fb()->avaliarPeloSite((int)$u['id'], $d['nota'], $d['texto'], $d['nome'], $k);
        return $this->idem($r);
    }
    private function idem(array $r): Resposta { $x = Resposta::ok($r['dados'], $r['status']); if ($r['repetido']) $x->cabecalhos['Idempotent-Replayed'] = 'true'; return $x; }

    private function minhaVer(Pedido $p): Resposta {
        $u = $this->logado(); $a = $this->ativaDe((int)$u['id']) ?? throw new ErroHttp('nao_encontrado');
        return Resposta::ok($this->meuFeedbackObj($a));
    }
    private function minhaEditar(Pedido $p): Resposta {
        $u = $this->logado();
        $d = $this->corpo($p, ['csrf' => [true, ['string']], 'nota' => [true, ['int']], 'texto' => [true, ['string']], 'nome' => [true, ['string']]]);
        Feedback::validar(['tipo' => 'avaliacao', 'nota' => $d['nota'], 'texto' => $d['texto'], 'origem' => 'site']); Feedback::validarNome($d['nome']);
        if ($this->ativaDe((int)$u['id']) === null) throw new ErroHttp('nao_encontrado');
        $this->limite('editar_avaliacao', $p, ['conta' => $u['publico_id']]);
        return Resposta::ok($this->fb()->editarAvaliacao((int)$u['id'], $d['nota'], $d['texto'], $d['nome']));
    }
    /** Tirar do ar revoga a autorização: ação sensível (Arquitetura 6.3), exige login há menos de 10 min. */
    private function minhaRetirar(Pedido $p): Resposta {
        $u = $this->logado();
        $this->corpo($p, ['csrf' => [true, ['string']]]);
        $this->exigirLoginRecente();
        $a = $this->ativaDe((int)$u['id']) ?? throw new ErroHttp('nao_encontrado');
        $this->fb()->retirar($a['publico_id'], (int)$u['id']);
        return Resposta::ok(['id' => $a['publico_id'], 'estado_publicacao' => 'retirada']);
    }

    // ================================================================ feedback privado

    private function feedbackCriar(Pedido $p): Resposta {
        $d = $this->corpo($p, ['tipo' => [true, ['string']], 'nota' => [false, ['int', 'null']], 'texto' => [false, ['string']], 'quer_resposta' => [false, ['bool']],
            'contato' => [false, ['string', 'null']], 'credencial' => [false, ['string', 'null']], 'quer_publicar' => [false, ['bool']], 'rascunho_id' => [false, ['string', 'null']],
            'segredo_rascunho' => [false, ['string', 'null']], 'versao' => [false, ['string', 'null']], 'windows' => [false, ['string', 'null']],
            'csrf' => [false, ['string', 'null']], '_hp' => [false, ['string', 'null']]]);
        $k = $this->chaveIdem($p);
        if (($d['_hp'] ?? null) !== null && $d['_hp'] !== '') throw new ErroHttp('valor_invalido', '_hp');
        $u = null;
        if ($this->temCookie($p)) {
            $vista = $this->sessao['dados']['vista_em'] ?? null;
            if ($vista === null || $this->relogio->agora()->getTimestamp() - (new \DateTimeImmutable($vista))->getTimestamp() < 3) throw new ErroHttp('envio_rapido');
            if (!empty($this->sessao['usuario_id'])) $u = $this->logado();
        }
        $origem = !$this->temCookie($p) && $p->cab('x-otimizador') === 'app' ? 'app' : 'site';
        $cred = null;
        if (($d['credencial'] ?? null) !== null) { $cred = U::deb64url($d['credencial']); if ($cred === null || strlen($cred) !== 32) throw new ErroHttp('credencial_invalida', 'credencial'); }
        elseif ($u === null) throw new ErroHttp('campo_faltando', 'credencial');
        $quer = ($d['quer_publicar'] ?? false) === true;
        if ($quer && ($this->temCookie($p) || $d['tipo'] !== 'avaliacao')) throw new ErroHttp('valor_invalido', 'quer_publicar');
        if ($quer && (!is_string($d['rascunho_id'] ?? null) || !is_string($d['segredo_rascunho'] ?? null))) throw new ErroHttp('campo_faltando', 'rascunho_id');
        if (!$quer && (($d['rascunho_id'] ?? null) !== null || ($d['segredo_rascunho'] ?? null) !== null)) throw new ErroHttp('valor_invalido', 'rascunho_id');
        $dom = ['tipo' => $d['tipo'], 'nota' => $d['nota'] ?? null, 'texto' => $d['texto'] ?? '', 'quer_resposta' => ($d['quer_resposta'] ?? false) === true,
            'origem' => $origem, 'usuario_id' => $u ? (int)$u['id'] : null];
        if ($dom['quer_resposta']) $dom['contato'] = $d['contato'] ?? '';
        if (($d['versao'] ?? null) !== null) $dom['versao'] = $d['versao'];
        if (($d['windows'] ?? null) !== null) $dom['windows'] = $d['windows'];
        Feedback::validar($dom);   // envio inválido não gasta o limite de quem errou um campo
        if ($quer) { Ponte::hashSegredo($d['rascunho_id']); Ponte::hashSegredo($d['segredo_rascunho']); }
        $this->limite($u ? 'feedback_logado' : 'feedback', $p, $u ? ['conta' => $u['publico_id']] : []);
        $extra = null; $corpoExtra = [];
        if ($quer) {
            $rid = $d['rascunho_id']; $seg = $d['segredo_rascunho'];
            $corpoExtra = ['rascunho' => Ponte::hashSegredo($rid), 'segredo' => Ponte::hashSegredo($seg)];
            $pt = new Ponte($this->fb());
            $extra = fn(Tx $tx, int $fid) => ['rascunho' => $pt->criarNaTx($tx, $fid, $rid, $seg)];
        } else $extra = fn() => ['rascunho' => null];
        $r = $this->fb()->criar($dom, $cred, $k, $u ? 'conta:' . $u['publico_id'] : null, 'POST /feedbacks', $extra, $corpoExtra);
        if (isset($r['dados']['rascunho']['expira_em'])) $r['dados']['rascunho']['expira_em'] = self::data($r['dados']['rascunho']['expira_em']);
        return $this->idem($r);
    }

    private function meusFeedbacks(Pedido $p): Resposta {
        $u = $this->logado(); [$pg, $pp] = $this->pagina($p);
        $tipo = $p->consulta['tipo'] ?? null;
        if ($tipo !== null && !in_array($tipo, Feedback::TIPOS, true)) throw new ErroHttp('valor_invalido', 'tipo');
        $w = 'usuario_id = ?' . ($tipo ? ' AND tipo = ?' : ''); $par = $tipo ? [(int)$u['id'], $tipo] : [(int)$u['id']];
        $tot = (int)$this->fb()->db->valor("SELECT COUNT(*) FROM feedbacks WHERE $w", $par);
        $l = $this->fb()->db->linhas("SELECT * FROM feedbacks WHERE $w ORDER BY criado_em DESC, id DESC LIMIT $pp OFFSET " . (($pg - 1) * $pp), $par);
        return Resposta::ok(['itens' => array_map(fn($f) => $this->meuFeedbackObj($f), $l), 'pagina' => $pg, 'por_pagina' => $pp, 'total' => $tot, 'paginas' => (int)ceil($tot / $pp)]);
    }
    private function meuFeedback(Pedido $p, string $id): Resposta {
        $u = $this->logado();
        $f = $this->fb()->db->linha('SELECT * FROM feedbacks WHERE publico_id = ? AND usuario_id = ?', [$id, (int)$u['id']]) ?? throw new ErroHttp('nao_encontrado');
        return Resposta::ok($this->meuFeedbackObj($f));
    }

    // ================================================================ acompanhamento

    private function acompConsultar(Pedido $p): Resposta {
        $d = $this->corpo($p, ['comprovantes' => [true, ['array']], 'desde' => [false, ['string', 'null']], 'cursor' => [false, ['int', 'null']], 'csrf' => [false, ['string', 'null']]], 16384);
        $l = $d['comprovantes'];
        if (!array_is_list($l) || count($l) < 1 || count($l) > 50) throw new ErroHttp('valor_invalido', 'comprovantes');
        foreach ($l as $c) if (!is_string($c) || strlen($c) > 60) throw new ErroHttp('comprovante_invalido', 'comprovantes');
        $desde = ($d['desde'] ?? null) !== null ? self::dataEntrada($d['desde'], 'desde') : null;
        $cursor = $d['cursor'] ?? null; if ($cursor !== null && $cursor < 0) throw new ErroHttp('valor_invalido', 'cursor');
        $this->limite('consultar', $p);
        foreach ($l as $c) { try { $this->limite('consultar_credencial', $p, ['credencial' => Comprovante::hash(Comprovante::ler($c))]); } catch (ErroFeedback) {} }
        $r = $this->fb()->consultarVarios($l, $desde, $cursor);
        return Resposta::ok(['itens' => array_map(fn($i) => ['posicao' => $i['posicao'], 'feedback' => $this->meuFeedbackObj($i['feedback'])], $r['itens']),
            'nao_encontrados' => $r['nao_encontrados'], 'consultado_em' => self::data(U::agora($this->relogio)), 'cursor' => $r['cursor']]);
    }

    private function acompExcluir(Pedido $p): Resposta {
        $d = $this->corpo($p, ['comprovante' => [true, ['string']], 'csrf' => [false, ['string', 'null']]]);
        $k = $this->chaveIdem($p);
        try { Comprovante::ler($d['comprovante']); } catch (ErroFeedback) { throw new ErroHttp('comprovante_invalido', 'comprovante'); }
        $this->limite('excluir', $p);
        return $this->idem($this->fb()->excluirPorComprovante($d['comprovante'], $k));
    }

    // ================================================================ ponte: chamadas do app

    private function segredo(Pedido $p, array $mais = []): array {
        $d = $this->corpo($p, ['segredo' => [true, ['string']]] + $mais);
        try { $h = Ponte::hashSegredo($d['segredo']); } catch (ErroFeedback) { throw new ErroHttp('valor_invalido', 'segredo'); }
        $this->limite('rascunho_app', $p, ['credencial' => $h]);
        return $d;
    }
    private function erroRascunhoApp(ErroFeedback $e, string $segredo): never {
        if (in_array($e->codigo, ['estado_mudou', 'rascunho_expirado'], true)) {
            try { $r = (new Ponte($this->fb()))->estadoParaApp($segredo); throw new ErroHttp($e->codigo, null, $this->rascunhoApp($r)); } catch (ErroFeedback) {}
        }
        throw $e;
    }

    private function rascEstado(Pedido $p): Resposta {
        $d = $this->segredo($p);
        return Resposta::ok($this->rascunhoApp((new Ponte($this->fb()))->estadoParaApp($d['segredo'])));
    }
    private function rascAprovar(Pedido $p): Resposta {
        $d = $this->segredo($p, ['versao' => [true, ['int']], 'numero' => [true, ['string']]]);
        if (!preg_match('/^\d{2}$/', $d['numero'])) throw new ErroHttp('codigo_invalido', 'numero');
        try { $r = (new Ponte($this->fb()))->aprovarPareamento($d['segredo'], $d['versao'], $d['numero']); } catch (ErroFeedback $e) { $this->erroRascunhoApp($e, $d['segredo']); }
        if (($r['erro'] ?? null) === 'codigo_invalido') throw new ErroHttp('codigo_invalido', 'numero', $this->rascunhoApp((new Ponte($this->fb()))->estadoParaApp($d['segredo'])));
        return Resposta::ok($this->rascunhoApp($r));
    }
    private function rascRecusar(Pedido $p): Resposta {
        $d = $this->segredo($p, ['versao' => [true, ['int']]]);
        try { return Resposta::ok($this->rascunhoApp((new Ponte($this->fb()))->recusarPareamento($d['segredo'], $d['versao']))); } catch (ErroFeedback $e) { $this->erroRascunhoApp($e, $d['segredo']); }
    }
    private function rascCancelarApp(Pedido $p): Resposta {
        $d = $this->segredo($p, ['versao' => [true, ['int']]]);
        try { return Resposta::ok($this->rascunhoApp((new Ponte($this->fb()))->cancelarNoApp($d['segredo'], $d['versao']))); } catch (ErroFeedback $e) { $this->erroRascunhoApp($e, $d['segredo']); }
    }
    private function rascConfirmar(Pedido $p): Resposta {
        $d = $this->segredo($p, ['versao' => [true, ['int']], 'resumo_confirmacao' => [true, ['string']]]);
        $k = $this->chaveIdem($p);
        try { return $this->idem((new Ponte($this->fb()))->confirmar($d['segredo'], $d['versao'], $d['resumo_confirmacao'], $k)); }
        catch (ErroFeedback $e) { $this->erroRascunhoApp($e, $d['segredo']); }
    }

    // ================================================================ ponte: chamadas do navegador

    private function sessaoDoNavegador(): array {
        if ($this->sessao === null) throw new ErroHttp('nao_autenticado');   // o navegador precisa ter chamado GET /sessao
        return $this->sessao;
    }
    private function erroRascunhoSite(ErroFeedback $e): never {
        if (in_array($e->codigo, ['estado_mudou', 'rascunho_expirado'], true) && $this->sessao && ($r = (new Ponte($this->fb()))->daSessao($this->sessao)))
            throw new ErroHttp($e->codigo, null, $this->rascunhoSite($r));
        throw $e;
    }
    private function prenderNaSessao(array $r): void {
        $s = $this->sessao; $s['dados']['rascunho'] = $r['id_hash'];
        (new Sessoes($this->fb()))->salvarDados($s); $this->sessao = $s;
    }

    private function rascAbrir(Pedido $p): Resposta {
        $d = $this->corpo($p, ['csrf' => [true, ['string']], 'rascunho' => [true, ['string']]]);
        $s = $this->sessaoDoNavegador(); $this->limite('rascunho_site', $p);
        if (U::deb64url($d['rascunho']) === null || strlen((string)U::deb64url($d['rascunho'])) !== 32) throw new ErroHttp('valor_invalido', 'rascunho');
        try { $r = (new Ponte($this->fb()))->pedirPareamento($s, $d['rascunho'], null); } catch (ErroFeedback $e) { $this->erroRascunhoSite($e); }
        $this->prenderNaSessao($r);
        return Resposta::ok($this->rascunhoSite($r));
    }
    private function rascParear(Pedido $p): Resposta {
        $d = $this->corpo($p, ['csrf' => [true, ['string']], 'codigo' => [true, ['string']]]);
        $s = $this->sessaoDoNavegador();
        $this->limite('parear_erro', $p, [], true);       // 5 códigos errados por hora por origem → 429
        try { $r = (new Ponte($this->fb()))->pedirPareamento($s, null, $d['codigo']); }
        catch (ErroFeedback $e) { if ($e->codigo === 'codigo_invalido') { $this->limite('parear_erro', $p); throw new ErroHttp('codigo_invalido', 'codigo'); } $this->erroRascunhoSite($e); }
        $this->prenderNaSessao($r);
        return Resposta::ok($this->rascunhoSite($r));
    }
    private function rascAtual(Pedido $p): Resposta {
        $s = $this->sessao ?? throw new ErroHttp('nao_encontrado');
        $r = (new Ponte($this->fb()))->daSessao($s) ?? throw new ErroHttp('nao_encontrado');
        return Resposta::ok($this->rascunhoSite($r));
    }
    private function rascAutorizar(Pedido $p): Resposta {
        $d = $this->corpo($p, ['csrf' => [true, ['string']], 'versao' => [true, ['int']], 'nome' => [true, ['string']], 'autorizo_publicar' => [true, ['bool']]]);
        $s = $this->sessaoDoNavegador();
        if (empty($s['usuario_id'])) throw new ErroHttp('nao_autenticado');
        if ($d['autorizo_publicar'] !== true) throw new ErroHttp('valor_invalido', 'autorizo_publicar');
        try { $r = (new Ponte($this->fb()))->autorizarNoSite($s, $d['versao'], $d['nome']); } catch (ErroFeedback $e) { $this->erroRascunhoSite($e); }
        return Resposta::ok($this->rascunhoSite($r));
    }
    private function rascCancelarSite(Pedido $p): Resposta {
        $d = $this->corpo($p, ['csrf' => [true, ['string']], 'versao' => [true, ['int']]]);
        $s = $this->sessaoDoNavegador();
        try { $r = (new Ponte($this->fb()))->cancelarNoSite($s, $d['versao']); } catch (ErroFeedback $e) { $this->erroRascunhoSite($e); }
        return Resposta::ok($this->rascunhoSite($r));
    }
}
