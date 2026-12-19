<?php
declare(strict_types=1);
/** Painel F3 — telas. Todo texto vindo de usuário passa por h() (sempre texto, nunca HTML). */
namespace Otz\Painel;

use Otz\Feedback\Feedback;

final class Telas {
    public function __construct(private readonly Painel $pn, private readonly Consultas $q) {}

    private function csrf(): string { return '<input type="hidden" name="csrf" value="' . h($this->pn->csrf()) . '">'; }
    private function form(string $acao, string $corpo, string $classe = '', array $ocultos = []): string {
        $o = ''; foreach ($ocultos as $k => $v) $o .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
        return '<form method="post" action="./" class="' . h($classe) . '">' . $this->csrf() . '<input type="hidden" name="acao" value="' . h($acao) . '">' . $o . $corpo . '</form>';
    }
    private static function selecao(string $nome, array $opcoes, ?string $atual, string $vazio = '', string $extra = ''): string {
        $s = '<select name="' . h($nome) . '"' . $extra . '>' . ($vazio !== '' ? '<option value="">' . h($vazio) . '</option>' : '');
        foreach ($opcoes as $v => $r) $s .= '<option value="' . h($v) . '"' . ((string)$atual === (string)$v ? ' selected' : '') . '>' . h($r) . '</option>';
        return $s . '</select>';
    }
    private static function selo(string $grupo, ?string $v): string { return '<span class="selo selo-' . h($grupo) . '-' . h((string)$v) . '">' . h(nome($grupo, $v)) . '</span>'; }

    // ------------------------------------------------------------------ moldura

    public function pagina(string $titulo, string $ativa, string $corpo, array $alertas = []): string {
        $nav = '';
        if ($this->pn->admin) {
            $itens = ['visao' => 'Visão geral', 'caixa' => 'Caixa de entrada', 'moderacao' => 'Moderação', 'atendimento' => 'Sugestões e atendimento', 'seguranca' => 'Segurança'];
            if ($this->pn->pode('backup')) $itens['backup'] = 'Backup e manutenção';
            $nav = '<nav class="abas" aria-label="Seções">';
            foreach ($itens as $k => $r) $nav .= '<a href="?p=' . $k . '"' . ($k === $ativa ? ' aria-current="page"' : '') . '>' . h($r) . '</a>';
            $nav .= '</nav>';
            $quem = '<div class="quem"><span>' . h($this->pn->admin['nome']) . ' · ' . h(Painel::PAPEIS[$this->pn->admin['papel']]) . '</span>'
                . $this->form('sair', '<button class="link-claro">Sair</button>') . '</div>';
        } else $quem = '';
        $aviso = $this->pn->tirarAviso();
        $msgs = '';
        if ($aviso) $msgs .= '<p class="aviso aviso-' . h($aviso[0]) . '" role="status">' . h($aviso[1]) . '</p>';
        foreach ($alertas as [$t, $m]) $msgs .= '<p class="aviso aviso-' . h($t) . '">' . h($m) . '</p>';
        return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . h($titulo) . ' · Painel do Otimizador</title>'
            . '<link rel="icon" href="recursos/logo-vd.svg" type="image/svg+xml"><link rel="stylesheet" href="recursos/painel.css"><script src="recursos/painel.js" defer></script></head><body>'
            . '<header class="topo"><div class="topo-linha"><a class="marca" href="?p=visao"><img src="recursos/logo-vd.svg" alt="" width="34" height="34"><span>Painel do Otimizador</span></a>' . $quem . '</div>' . $nav . '</header>'
            . '<main id="conteudo">' . $msgs . $corpo . '</main></body></html>';
    }

    // ------------------------------------------------------------------ entrar

    public function entrar(?string $erro, bool $primeiro, bool $podePrimeiro, bool $temSenhaAntiga, ?string $info = null): string {
        if ($primeiro) {
            $c = '<section class="cartao-entrada"><h1>Primeiro acesso</h1>';
            if (!$podePrimeiro && !$temSenhaAntiga) return $this->pagina('Primeiro acesso', '', $c . '<p>O painel ainda não tem conta do dono e o primeiro acesso está fechado. Coloque o arquivo PRIMEIRO-ACESSO.txt na pasta de dados do servidor.</p></section>');
            $c .= ($erro ? '<p class="aviso aviso-erro">' . h($erro) . '</p>' : '')
                . '<p>Crie a conta do dono. ' . ($temSenhaAntiga ? 'Você pode usar a mesma senha do painel atual.' : 'Guarde a senha num lugar seguro.') . '</p>'
                . '<form method="post" action="./"><input type="hidden" name="acao" value="primeiro_acesso"><input type="hidden" name="csrf" value="' . h($this->pn->csrfEntrada()) . '">'
                . '<label>Usuário<input name="login" required minlength="3" maxlength="32" autocomplete="username" value="dono"></label>'
                . '<label>Seu nome<input name="nome" required maxlength="60" value="Eduardo"></label>'
                . ($temSenhaAntiga ? '<label class="marcar"><input type="checkbox" name="usar_antiga" value="1"> Usar a senha atual do painel (digite abaixo)</label>' : '')
                . '<label>Senha<input type="password" name="senha" required autocomplete="new-password"></label>'
                . '<label>Repita a senha<input type="password" name="senha2" autocomplete="new-password"></label>'
                . '<button class="principal">Criar e entrar</button></form></section>';
            return $this->pagina('Primeiro acesso', '', $c);
        }
        $c = '<section class="cartao-entrada"><h1>Entrar no painel</h1>' . ($info ? '<p class="aviso aviso-ok">' . h($info) . '</p>' : '') . ($erro ? '<p class="aviso aviso-erro">' . h($erro) . '</p>' : '')
            . '<form method="post" action="./"><input type="hidden" name="acao" value="entrar"><input type="hidden" name="csrf" value="' . h($this->pn->csrfEntrada()) . '">'
            . '<label>Usuário<input name="login" required autocomplete="username" autofocus></label>'
            . '<label>Senha<input type="password" name="senha" required autocomplete="current-password"></label>'
            . '<button class="principal">Entrar</button></form>'
            . '<p class="suave pequeno">Acesso só da equipe. Depois de 2 horas sem uso, o painel pede a senha de novo.</p></section>';
        return $this->pagina('Entrar', '', $c);
    }

    public function reautenticar(string $voltar, string $motivo): string {
        return $this->pagina('Confirmar senha', '', '<section class="cartao-entrada"><h1>Confirme sua senha</h1><p>Para ' . h($motivo) . ', digite sua senha de novo. Ela vale por 10 minutos.</p>'
            . $this->form('reautenticar', '<label>Senha<input type="password" name="senha" required autocomplete="current-password" autofocus></label><button class="principal">Confirmar</button>'
            . ' <a href="' . h($voltar) . '">Cancelar</a>', '', ['voltar' => $voltar]) . '</section>');
    }

    // ------------------------------------------------------------------ visão geral

    public function visao(): string {
        $u = $this->q->uso(); $v = $this->q->visao();
        $c = '<div class="cabeca"><h1>Visão geral</h1><p class="suave">Atualizado em ' . h(local($this->pn->agora())) . ' (horário da Bahia).</p></div>';
        // ---------- feedback: números principais
        $pub = $v['publica']; $int = $v['interna']; $ind = $v['ind'];
        $c .= '<section class="numeros">'
            . '<div class="numero"><span class="rotulo">Média pública</span><b>' . ($pub['media'] === null ? '—' : num($pub['media'], 1)) . '</b><span class="suave">' . num($pub['total']) . ' avaliações no site' . ($pub['poucas'] ? ' · poucas ainda' : '') . '</span></div>'
            . '<div class="numero"><span class="rotulo">Média interna</span><b>' . ($int['media'] === null ? '—' : num($int['media'], 1)) . '</b><span class="suave">todas as ' . num($int['total']) . ' recebidas, sem teste e equipe</span></div>'
            . '<div class="numero"><span class="rotulo">Aguardando moderação</span><b>' . num($ind['pendentes']) . '</b><a href="?p=moderacao">Moderar</a></div>'
            . '<div class="numero"><span class="rotulo">Aguardando resposta</span><b>' . num($ind['aguardando_resposta']) . '</b><a href="?p=caixa&amp;aguardando=1">Ver mensagens</a></div>'
            . '</section>';
        $c .= '<section class="grade-2">';
        // distribuição 1–5 (interna e pública)
        $max = max(1, ...array_values($int['distribuicao']));
        $d = '<div class="painel-bloco"><h2>Notas de 1 a 5</h2><table class="dist"><thead><tr><th>Nota</th><th>Recebidas</th><th class="barra-col"></th><th>No site</th></tr></thead><tbody>';
        foreach (['5', '4', '3', '2', '1'] as $n) {
            $x = $int['distribuicao'][$n];
            $d .= '<tr><td>' . estrelas((int)$n) . '</td><td class="nr">' . num($x) . '</td><td class="barra-col"><span class="barra ' . pct($x, $max) . '"></span></td><td class="nr">' . num($pub['distribuicao'][$n]) . '</td></tr>';
        }
        $c .= $d . '</tbody></table><p class="suave pequeno">"No site" usa exatamente a conta da página pública (publicadas, sem teste, sem equipe e sem 2.2.x).</p></div>';
        // situação do atendimento
        $c .= '<div class="painel-bloco"><h2>Atendimento</h2><dl class="lista-num">'
            . '<div><dt>Sugestões em desenvolvimento</dt><dd><a href="?p=atendimento&amp;tipo=sugestao&amp;estado=em_desenvolvimento">' . num($ind['sugestoes_dev']) . '</a></dd></div>'
            . '<div><dt>Sugestões planejadas</dt><dd><a href="?p=atendimento&amp;tipo=sugestao&amp;estado=planejado">' . num($ind['sugestoes_planejadas']) . '</a></dd></div>'
            . '<div><dt>Problemas e reclamações em aberto</dt><dd><a href="?p=caixa&amp;tipo=problema">' . num($ind['problemas_abertos']) . '</a></dd></div>'
            . '<div><dt>Total recebido (sem testes)</dt><dd>' . num($ind['recebidos']) . '</dd></div></dl>';
        $t = '<table class="compacta"><thead><tr><th>Tipo</th><th class="nr">Quantidade</th></tr></thead><tbody>';
        foreach ($v['por_tipo'] as $r) $t .= '<tr><td><a href="?p=caixa&amp;tipo=' . h($r['tipo']) . '">' . h(nome('tipo', $r['tipo'])) . '</a></td><td class="nr">' . num((int)$r['n']) . '</td></tr>';
        $c .= $t . '</tbody></table></div></section>';
        // período
        $pa = $v['periodo']['atual']; $pp = $v['periodo']['anterior'];
        $temAnterior = $pp['n'] > 0;
        $var = function ($a, $b, int $casas = 0) use ($temAnterior) {
            if (!$temAnterior || $a === null || $b === null) return '<span class="suave">—</span>';
            $d = $a - $b; return '<span class="' . ($d > 0 ? 'sobe' : ($d < 0 ? 'desce' : 'suave')) . '">' . ($d > 0 ? '+' : '') . num($d, $casas) . '</span>';
        };
        $c .= '<section class="grade-2"><div class="painel-bloco"><h2>Últimos 30 dias</h2><table class="compacta"><thead><tr><th></th><th class="nr">30 dias</th><th class="nr">30 anteriores</th><th class="nr">Diferença</th></tr></thead><tbody>'
            . '<tr><td>Recebidos</td><td class="nr">' . num($pa['n']) . '</td><td class="nr">' . ($temAnterior ? num($pp['n']) : '—') . '</td><td class="nr">' . $var($pa['n'], $pp['n']) . '</td></tr>'
            . '<tr><td>Avaliações</td><td class="nr">' . num($pa['av']) . '</td><td class="nr">' . ($temAnterior ? num($pp['av']) : '—') . '</td><td class="nr">' . $var($pa['av'], $pp['av']) . '</td></tr>'
            . '<tr><td>Média das avaliações</td><td class="nr">' . num($pa['media'], 1) . '</td><td class="nr">' . ($temAnterior ? num($pp['media'], 1) : '—') . '</td><td class="nr">' . $var($pa['media'], $pp['media'], 1) . '</td></tr>'
            . '<tr><td>Problemas e reclamações</td><td class="nr">' . num($pa['prob']) . '</td><td class="nr">' . ($temAnterior ? num($pp['prob']) : '—') . '</td><td class="nr">' . $var($pa['prob'], $pp['prob']) . '</td></tr>'
            . '</tbody></table>' . ($temAnterior ? '' : '<p class="suave pequeno">Ainda sem dados do período anterior para comparar.</p>') . '</div>';
        $max = max(1, ...array_values($v['semanas']));
        $b = '<div class="painel-bloco"><h2>Recebidos por semana</h2><div class="colunas" role="img" aria-label="Feedbacks recebidos nas últimas 8 semanas">';
        foreach ($v['semanas'] as $r => $n) $b .= '<div class="coluna"><b>' . num($n) . '</b><i class="' . pct($n, $max) . '"></i><span>' . h($r) . '</span></div>';
        $c .= $b . '</div></div></section>';
        // por versão e origem
        $tv = '<div class="painel-bloco"><h2>Por versão do app</h2><table class="compacta"><thead><tr><th>Versão</th><th class="nr">Recebidos</th><th class="nr">Avaliações</th><th class="nr">Média</th></tr></thead><tbody>';
        foreach ($v['por_versao'] as $r) $tv .= '<tr><td>' . h($r['v']) . '</td><td class="nr">' . num((int)$r['n']) . '</td><td class="nr">' . num((int)$r['av']) . '</td><td class="nr">' . ($r['media'] === null ? '—' : num((float)$r['media'], 1)) . '</td></tr>';
        if (!$v['por_versao']) $tv .= '<tr><td colspan="4" class="suave">Ainda sem dados.</td></tr>';
        $to = '<div class="painel-bloco"><h2>Por origem</h2><table class="compacta"><thead><tr><th>Origem</th><th class="nr">Recebidos</th><th class="nr">Avaliações</th><th class="nr">Média</th></tr></thead><tbody>';
        foreach ($v['por_origem'] as $r) $to .= '<tr><td>' . h(nome('origem', $r['origem'])) . '</td><td class="nr">' . num((int)$r['n']) . '</td><td class="nr">' . num((int)$r['av']) . '</td><td class="nr">' . ($r['media'] === null ? '—' : num((float)$r['media'], 1)) . '</td></tr>';
        $c .= '<section class="grade-2">' . $tv . '</tbody></table></div>' . $to . '</tbody></table></div></section>';

        // ---------- uso do aplicativo (preservado do painel 2.2.9)
        $c .= '<h2 class="secao">Uso do aplicativo</h2><p class="suave">Contagem anônima, sem os seus PCs marcados abaixo.</p><section class="numeros">';
        foreach ($u['ativos'] as $r => $n) $c .= '<div class="numero"><span class="rotulo">PCs ativos · ' . h($r) . '</span><b>' . num($n) . '</b></div>';
        $c .= '<div class="numero"><span class="rotulo">Continuam usando 30 dias depois</span><b>' . ($u['coorte'] ? num(round(100 * $u['voltaram'] / $u['coorte'])) . '%' : '—') . '</b><span class="suave">'
            . ($u['coorte'] ? num($u['voltaram']) . ' de ' . num($u['coorte']) : 'ainda sem dados') . '</span></div></section>';
        $max = max(1, ...array_column($u['semanas'], 'n'));
        $b = '<section class="grade-2"><div class="painel-bloco"><h2>PCs novos por semana</h2><div class="colunas" role="img" aria-label="PCs novos nas últimas 8 semanas">';
        foreach ($u['semanas'] as $r => $s) $b .= '<div class="coluna"><b>' . num($s['n']) . '</b><i class="' . pct($s['n'], $max) . '"></i><span>' . h($r) . '</span></div>';
        $c .= $b . '</div></div><div class="painel-bloco"><h2>Versão e Windows (30 dias)</h2><div class="duas">';
        $tab = function (array $l, string $col, string $tit, string $pre = '') {
            if (!$l) return '<div><h3>' . h($tit) . '</h3><p class="suave">Ainda sem dados.</p></div>';
            $t = '<div><h3>' . h($tit) . '</h3><table class="compacta"><thead><tr><th>' . h($tit) . '</th><th class="nr">PCs</th></tr></thead><tbody>';
            foreach ($l as $x) $t .= '<tr><td>' . h($pre . $x[$col]) . '</td><td class="nr">' . num((int)$x['n']) . '</td></tr>';
            return $t . '</tbody></table></div>';
        };
        $c .= $tab($u['versoes'], 'versao', 'Versão') . $tab($u['windows'], 'windows', 'Windows', 'Windows ') . '</div></div></section>';
        // ---------- meus PCs (preservado)
        $c .= '<section class="painel-bloco" id="meus-pcs"><h2>Meus PCs (fora da contagem)</h2><p class="suave">Cole o código que aparece em Sobre, no app de cada PC seu.</p>';
        if ($u['meus']) {
            $c .= '<table class="compacta"><thead><tr><th>Apelido</th><th>Código</th><th>Último uso</th><th></th></tr></thead><tbody>';
            foreach ($u['meus'] as $m) $c .= '<tr><td>' . h($m['apelido']) . '</td><td><code>' . h($m['codigo']) . '</code></td><td>' . h($m['visto'] ? (new \DateTimeImmutable($m['visto']))->format('d/m/Y') : '—') . '</td><td>'
                . ($this->pn->pode('meus_pcs') ? $this->form('pc_desmarcar', '<button class="link">Tirar</button>', '', ['codigo' => $m['codigo']]) : '') . '</td></tr>';
            $c .= '</tbody></table>';
        }
        if ($this->pn->pode('meus_pcs')) $c .= $this->form('pc_marcar', '<input name="apelido" placeholder="Apelido, como PC gamer" maxlength="40" required aria-label="Apelido">'
            . '<input name="codigo" placeholder="Código do PC" required aria-label="Código do PC"><button>Marcar como meu</button>', 'linha');
        return $this->pagina('Visão geral', 'visao', $c . '</section>', $this->pn->pode('backup') ? $this->q->alertas() : []);
    }

    // ------------------------------------------------------------------ caixa de entrada

    public function caixa(array $f): string {
        $r = $this->q->caixa($f);
        $sel = fn(string $n, array $o, string $vazio) => self::selecao($n, $o, $f[$n] ?? null, $vazio);
        $c = '<div class="cabeca"><h1>Caixa de entrada</h1><p class="suave">' . num($r['total']) . ' ' . ($r['total'] === 1 ? 'mensagem' : 'mensagens') . ' com estes filtros.</p></div>'
            . $this->resumoFiltros($f, $r['versoes'])
            . '<form method="get" action="./" class="filtros"><input type="hidden" name="p" value="caixa">'
            . '<label class="largo">Buscar<input type="search" name="q" value="' . h($f['q'] ?? '') . '" placeholder="Texto ou código fb_…"></label>'
            . '<label>Tipo' . $sel('tipo', NOMES['tipo'], 'Todos') . '</label>'
            . '<label>Publicação' . $sel('publicacao', NOMES['publicacao'], 'Todas') . '</label>'
            . '<label>Atendimento' . $sel('atendimento', NOMES['atendimento'], 'Todos') . '</label>'
            . '<label>Nota' . $sel('nota', ['5' => '5', '4' => '4', '3' => '3', '2' => '2', '1' => '1'], 'Todas') . '</label>'
            . '<label>Versão' . $sel('versao', array_combine($r['versoes'], $r['versoes']) ?: [], 'Todas') . '</label>'
            . '<label>Origem' . $sel('origem', NOMES['origem'], 'Todas') . '</label>'
            . '<label>De<input type="date" name="de" value="' . h($f['de'] ?? '') . '"></label>'
            . '<label>Até<input type="date" name="ate" value="' . h($f['ate'] ?? '') . '"></label>'
            . '<label>Ordem' . $sel('ordem', ['recentes' => 'Mais recentes', 'antigos' => 'Mais antigos', 'atualizados' => 'Atualizados', 'nota_alta' => 'Nota alta', 'nota_baixa' => 'Nota baixa'], '') . '</label>'
            . '<label class="marcar"><input type="checkbox" name="aguardando" value="1"' . (($f['aguardando'] ?? '') === '1' ? ' checked' : '') . '> Aguardando resposta</label>'
            . '<label class="marcar"><input type="checkbox" name="teste" value="1"' . (($f['teste'] ?? '') === '1' ? ' checked' : '') . '> Incluir testes</label>'
            . '<div class="acoes-filtro"><button>Filtrar</button> <a href="?p=caixa">Limpar</a></div></form></details>';
        $c .= '<div class="rolagem"><table class="lista"><thead><tr><th>Recebido</th><th>Tipo</th><th>Nota</th><th class="col-texto">Mensagem</th><th>Origem</th><th>Publicação</th><th>Atendimento</th></tr></thead><tbody>';
        foreach ($r['itens'] as $i) {
            $aguarda = (int)$i['quer_resposta'] === 1 && (int)$i['n_respostas'] === 0 && !in_array($i['estado_atendimento'], ['resolvido', 'encerrado'], true);
            $c .= '<tr><td class="data">' . h(local($i['criado_em'])) . '</td><td>' . h(nome('tipo', $i['tipo'])) . '</td><td>' . estrelas($i['nota'] === null ? null : (int)$i['nota']) . '</td>'
                . '<td class="col-texto"><a href="?p=item&amp;id=' . h($i['publico_id']) . '">' . ($i['texto'] !== '' ? h(trecho($i['texto'])) : '<span class="suave">(sem texto)</span>') . '</a>'
                . ($aguarda ? ' <span class="marca-espera">quer resposta</span>' : '') . ((int)$i['teste'] ? ' <span class="selo">teste</span>' : '') . '</td>'
                . '<td>' . h(nome('origem', $i['origem'])) . ($i['versao_app'] ? ' <span class="suave">' . h($i['versao_app']) . '</span>' : '') . '</td>'
                . '<td>' . self::selo('publicacao', $i['estado_publicacao']) . '</td><td>' . self::selo('atendimento', $i['estado_atendimento']) . '</td></tr>';
        }
        if (!$r['itens']) $c .= '<tr><td colspan="7" class="vazio">Nada com estes filtros.</td></tr>';
        $c .= '</tbody></table></div>' . $this->paginacao('caixa', $f, $r['pagina'], $r['paginas']);
        return $this->pagina('Caixa de entrada', 'caixa', $c);
    }

    /**
     * [F4] Correção 4: no celular os filtros ficam recolhidos atrás do botão "Filtros", que mostra quantos estão
     * ativos e quais. Sem JavaScript (ou na tela larga) o bloco fica sempre aberto.
     */
    private function resumoFiltros(array $f, array $versoes): string {
        $rot = ['q' => 'Busca', 'tipo' => 'Tipo', 'publicacao' => 'Publicação', 'atendimento' => 'Atendimento', 'nota' => 'Nota', 'versao' => 'Versão',
            'origem' => 'Origem', 'de' => 'De', 'ate' => 'Até', 'aguardando' => 'Aguardando resposta', 'teste' => 'Com testes'];
        $grupo = ['tipo' => 'tipo', 'publicacao' => 'publicacao', 'atendimento' => 'atendimento', 'origem' => 'origem'];
        $ativos = [];
        foreach ($rot as $k => $r) {
            $v = $f[$k] ?? ''; if (!is_string($v) || $v === '') continue;
            $ativos[] = in_array($k, ['aguardando', 'teste'], true) ? $r : $r . ': ' . (isset($grupo[$k]) ? nome($grupo[$k], $v) : (in_array($k, ['de', 'ate'], true) ? local($v . 'T12:00:00Z', 'd/m/Y') : trecho($v, 24)));
        }
        $n = count($ativos);
        return '<details class="filtros-caixa" open data-recolher-celular><summary><span class="botao-filtros">Filtros</span>'
            . ($n ? ' <span class="contador-filtros">' . $n . ' ' . ($n === 1 ? 'ativo' : 'ativos') . '</span><span class="chips">' . implode('', array_map(fn($a) => '<span class="chip">' . h($a) . '</span>', $ativos)) . '</span>'
                : ' <span class="suave pequeno">nenhum ativo</span>') . '</summary>';
    }

    private function paginacao(string $p, array $f, int $pg, int $paginas): string {
        if ($paginas <= 1) return '';
        $q = array_filter(array_intersect_key($f, array_flip(Consultas::FILTROS)), fn($v) => is_string($v) && $v !== ''); unset($q['pagina']);
        $url = fn(int $n) => '?' . http_build_query(['p' => $p] + $q + ['pagina' => $n]);
        return '<nav class="paginas" aria-label="Páginas">' . ($pg > 1 ? '<a href="' . h($url($pg - 1)) . '">← Anterior</a>' : '<span></span>')
            . '<span>Página ' . $pg . ' de ' . $paginas . '</span>' . ($pg < $paginas ? '<a href="' . h($url($pg + 1)) . '">Próxima →</a>' : '<span></span>') . '</nav>';
    }

    // ------------------------------------------------------------------ detalhe

    public function item(string $pid, ?string $contato = null): string {
        $d = $this->q->detalhe($pid);
        if (!$d) return $this->pagina('Não encontrado', 'caixa', '<h1>Feedback não encontrado</h1><p>Ele pode ter sido excluído. <a href="?p=caixa">Voltar à caixa de entrada</a></p>');
        $f = $d['f']; $v = (string)$f['versao']; $ocultos = ['id' => $pid, 'versao' => $v];
        $c = '<p class="trilha"><a href="?p=caixa">Caixa de entrada</a> / ' . h($pid) . '</p>'
            . '<div class="cabeca"><h1>' . h(nome('tipo', $f['tipo'])) . ' ' . ($f['nota'] !== null ? estrelas((int)$f['nota']) : '') . '</h1>'
            . '<p class="suave">Recebido em ' . h(local($f['criado_em'])) . ($f['editada_em'] ? ' · editado em ' . h(local($f['editada_em'])) : '') . ' · versão do registro ' . h($v) . '</p></div>';
        $c .= '<section class="detalhe"><div class="principal-col">';
        $c .= '<div class="painel-bloco"><h2>Mensagem</h2>' . ($f['texto'] !== '' ? '<p class="texto-usuario">' . h($f['texto']) . '</p>' : '<p class="suave">(sem texto)</p>') . '</div>';
        // moderação
        if ($f['tipo'] === 'avaliacao' && in_array($f['estado_publicacao'], Feedback::ATIVOS, true) && $this->pn->pode('moderar')) $c .= $this->blocoModeracao($f, $ocultos, '?p=item&id=' . rawurlencode($pid));
        // respostas
        $r = '<div class="painel-bloco"><h2>Respostas da equipe</h2>';
        foreach ($d['respostas'] as $x) $r .= '<div class="resposta"><p class="meta">' . ((int)$x['publica'] ? '<span class="selo selo-publica">Pública · no site</span>' : '<span class="selo">Privada · só a pessoa vê</span>')
            . ' ' . h(local($x['criada_em'])) . '</p><p class="texto-usuario">' . h($x['texto']) . '</p></div>';
        if (!$d['respostas']) $r .= '<p class="suave">Nenhuma resposta ainda.</p>';
        if ($this->pn->pode('responder')) {
            $podePublica = $f['tipo'] === 'avaliacao' && in_array($f['estado_publicacao'], Feedback::NO_AR, true);
            $r .= $this->form('resposta_previa', '<label>Nova resposta<textarea name="texto" rows="4" maxlength="2000" required></textarea></label>'
                . '<fieldset class="opcoes"><legend>Quem vê</legend><label class="marcar"><input type="radio" name="publica" value="0" checked> Privada: só a pessoa, no acompanhamento</label>'
                . ($podePublica ? '<label class="marcar"><input type="radio" name="publica" value="1"> Pública: aparece no site, abaixo da avaliação (pede confirmação)</label>' : '<p class="suave pequeno">Resposta pública só em avaliação publicada.</p>')
                . '</fieldset><button>Continuar</button>', 'bloco-form', $ocultos);
        }
        $c .= $r . '</div>';
        // atendimento
        if ($this->pn->pode('atendimento')) {
            $c .= '<div class="painel-bloco"><h2>Atendimento</h2>' . $this->form('atendimento',
                '<div class="linha"><label>Situação' . self::selecao('para', NOMES['atendimento'], $f['estado_atendimento']) . '</label>'
                . '<label>Versão implementada<input name="versao_implementada" placeholder="2.3.1" pattern="\d{1,2}\.\d{1,2}\.\d{1,3}" value="' . h($f['versao_implementada'] ?? '') . '"></label></div>'
                . '<label>Nota interna (opcional, nunca aparece para a pessoa)<textarea name="nota" rows="2" maxlength="2000"></textarea></label><button>Salvar atendimento</button>', 'bloco-form', $ocultos) . '</div>';
        }
        // notas internas e histórico
        $hst = '<div class="painel-bloco"><h2>Histórico e notas internas</h2><ol class="historico">';
        foreach ($d['historico'] as $x) {
            $muda = $x['de'] !== $x['para'];
            $hst .= '<li><span class="data">' . h(local($x['criado_em'])) . '</span> ' . ($muda ? h(nome('atendimento', $x['de'])) . ' → <b>' . h(nome('atendimento', $x['para'])) . '</b>' : '<span class="suave">nota</span>')
                . ($x['nota_interna'] !== null ? '<p class="nota-interna"><span>Nota interna</span>' . h($x['nota_interna']) . '</p>' : '') . '</li>';
        }
        if (!$d['historico']) $hst .= '<li class="suave">Sem mudanças de atendimento ainda.</li>';
        $hst .= '</ol>';
        if ($this->pn->pode('anotar')) $hst .= $this->form('anotar', '<label>Nova nota interna<textarea name="texto" rows="2" maxlength="2000" required></textarea></label><button class="secundario">Guardar nota</button>', 'bloco-form nota-form', ['id' => $pid]);
        $c .= $hst . '</div>';
        if ($d['revisoes']) {
            $rv = '<div class="painel-bloco"><h2>Versões anteriores</h2>';
            foreach ($d['revisoes'] as $x) $rv .= '<div class="resposta"><p class="meta">' . estrelas($x['nota'] === null ? null : (int)$x['nota']) . ' até ' . h(local($x['criada_em'])) . '</p><p class="texto-usuario">' . h($x['texto']) . '</p></div>';
            $c .= $rv . '</div>';
        }
        $c .= '</div><aside class="lateral">';
        // dados
        $c .= '<div class="painel-bloco"><h2>Dados</h2><dl class="dados">'
            . '<div><dt>Código</dt><dd><code>' . h($pid) . '</code></dd></div>'
            . '<div><dt>Origem</dt><dd>' . h(nome('origem', $f['origem'])) . ((int)$f['legado'] ? ' (importado da 2.2.x)' : '') . '</dd></div>'
            . '<div><dt>Versão do app</dt><dd>' . h($f['versao_app'] ?? '—') . ($f['windows'] ? ' · Windows ' . h($f['windows']) : '') . '</dd></div>'
            . '<div><dt>Publicação</dt><dd>' . self::selo('publicacao', $f['estado_publicacao']) . ($f['motivo_publico'] ? ' <span class="suave">' . h(nome('motivo', $f['motivo_publico'])) . '</span>' : '') . '</dd></div>'
            . '<div><dt>Atendimento</dt><dd>' . self::selo('atendimento', $f['estado_atendimento']) . ($f['versao_implementada'] ? ' na ' . h($f['versao_implementada']) : '') . '</dd></div>'
            . '<div><dt>Conta</dt><dd>' . ($f['usuario_pid'] ? h($f['nome_exibicao'] ?? '(sem nome)') . ((int)$f['equipe'] ? ' <span class="selo">equipe</span>' : '') : '<span class="suave">sem conta (comprovante)</span>') . '</dd></div>'
            . '<div><dt>Quer resposta</dt><dd>' . ((int)$f['quer_resposta'] ? 'Sim' : 'Não') . '</dd></div>'
            . '<div><dt>Apagar em</dt><dd>' . h($f['apagar_em'] ? local($f['apagar_em'], 'd/m/Y') : 'enquanto estiver ativa') . '</dd></div>'
            . ($d['autorizacao'] ? '<div><dt>Autorização</dt><dd>' . h(local($d['autorizacao']['concedida_em'], 'd/m/Y')) . ($d['autorizacao']['revogada_em'] ? ' · revogada' : '') . '</dd></div>' : '')
            . '</dl></div>';
        // contato
        $ct = '<div class="painel-bloco"><h2>Contato</h2>';
        if ($contato !== null) $ct .= '<p class="contato-revelado">' . h($contato) . '</p><p class="suave pequeno">Mostrado só nesta tela e registrado na auditoria.</p>';
        elseif ($d['tem_contato']) $ct .= '<p class="suave">Oculto por padrão.</p>' . ($this->pn->pode('revelar_contato') ? $this->form('revelar_contato', '<button class="secundario">Mostrar contato</button>', '', ['id' => $pid]) . '<p class="suave pequeno">Pede sua senha e fica registrado.</p>' : '<p class="suave pequeno">Só o dono pode ver.</p>');
        else $ct .= '<p class="suave">Sem contato.</p>';
        $c .= $ct . '</div>';
        // marcações
        $mk = '<div class="painel-bloco"><h2>Marcações</h2>';
        if ($this->pn->pode('marcar_teste')) $mk .= $this->form('marcar_teste', '<input type="hidden" name="teste" value="' . ((int)$f['teste'] ? '0' : '1') . '"><button class="secundario">' . ((int)$f['teste'] ? 'Desmarcar registro de teste' : 'Marcar como registro de teste') . '</button>', '', $ocultos);
        if ($f['usuario_pid'] && $this->pn->pode('marcar_equipe')) $mk .= $this->form('marcar_equipe', '<input type="hidden" name="equipe" value="' . ((int)$f['equipe'] ? '0' : '1') . '"><button class="secundario">' . ((int)$f['equipe'] ? 'Desmarcar conta da equipe' : 'Marcar conta como da equipe') . '</button>', '', ['id' => $pid, 'usuario' => $f['usuario_pid']]);
        $mk .= '<p class="suave pequeno">Teste e equipe não entram na média pública.</p>';
        if ($this->pn->pode('excluir')) $mk .= '<p><a class="perigo" href="?p=excluir&amp;id=' . h($pid) . '">Excluir definitivamente…</a></p>';
        $c .= $mk . '</div>';
        if ($d['auditoria']) {
            $au = '<div class="painel-bloco"><h2>Registro da equipe</h2><ul class="auditoria-curta">';
            foreach ($d['auditoria'] as $x) { $det = json_decode((string)$x['detalhe'], true) ?: []; $au .= '<li><span class="data">' . h(local($x['criado_em'])) . '</span> ' . h($x['acao']) . ' · ' . h($det['admin'] ?? '?') . '</li>'; }
            $c .= $au . '</ul></div>';
        }
        $c .= '</aside></section>';
        return $this->pagina(nome('tipo', $f['tipo']) . ' ' . $pid, 'caixa', $c);
    }

    private function blocoModeracao(array $f, array $ocultos, string $voltar): string {
        $o = $ocultos + ['voltar' => $voltar];
        $est = $f['estado_publicacao'];
        $semTexto = array_intersect_key(NOMES['motivo'], array_flip(Feedback::MOTIVOS_SEM_TEXTO));
        $b = '<div class="painel-bloco moderacao"><h2>Moderação</h2><p class="suave pequeno">Nota baixa ou crítica nunca é motivo para ocultar. Situação atual: ' . self::selo('publicacao', $est) . '</p><div class="acoes-moderacao">';
        if ($est !== 'publicada') $b .= $this->form('moderar', '<input type="hidden" name="para" value="publicada"><button class="principal">' . ($est === 'oculta' ? 'Mostrar de novo' : 'Aprovar e publicar') . '</button>', '', $o);
        if ($f['texto'] !== '' && $est !== 'publicada_sem_texto') $b .= $this->form('moderar', '<input type="hidden" name="para" value="publicada_sem_texto">' . self::selecao('motivo', $semTexto, null, 'Motivo para tirar o texto…', ' required aria-label="Motivo para publicar sem texto"') . '<button>Publicar só a nota</button>', 'inline', $o);
        if ($est !== 'oculta') $b .= $this->form('moderar', '<input type="hidden" name="para" value="oculta">' . self::selecao('motivo', NOMES['motivo'], null, 'Motivo para ocultar…', ' required aria-label="Motivo para ocultar"') . '<button class="secundario">Ocultar</button>', 'inline', $o);
        return $b . '</div></div>';
    }

    public function confirmarResposta(array $t): string {
        $f = $this->pn->fb()->porPublico($t['id']);
        $u = $f && $f['usuario_id'] ? $this->pn->fb()->db->valor('SELECT nome_exibicao FROM usuarios WHERE id = ?', [(int)$f['usuario_id']]) : null;
        $c = '<p class="trilha"><a href="?p=item&amp;id=' . h($t['id']) . '">Voltar ao feedback</a></p><div class="cabeca"><h1>Confirmar resposta pública</h1></div>'
            . '<div class="painel-bloco confirmar"><p>Esta resposta vai aparecer <b>no site, para qualquer pessoa</b>, abaixo da avaliação de <b>' . h($u ?? 'quem avaliou') . '</b>. Confira o texto exato:</p>'
            . '<blockquote class="texto-usuario">' . h($t['texto']) . '</blockquote>'
            . $this->form('responder', '<label class="marcar"><input type="checkbox" name="confirmo" value="1" required> Confirmo que este texto pode ser público</label>'
                . '<div class="linha"><button class="principal">Publicar resposta</button> <a href="?p=item&amp;id=' . h($t['id']) . '">Cancelar</a></div>', '',
                ['id' => $t['id'], 'versao' => (string)$t['versao'], 'texto' => $t['texto'], 'publica' => '1', 'confirmacao' => $t['confirmacao']])
            . '<p class="suave pequeno">Se a avaliação mudar antes de você confirmar, nada é publicado e você confere de novo.</p></div>';
        return $this->pagina('Confirmar resposta pública', 'caixa', $c);
    }

    public function excluir(string $pid): string {
        $f = $this->pn->fb()->porPublico($pid);
        if (!$f) return $this->pagina('Não encontrado', 'caixa', '<h1>Feedback não encontrado</h1>');
        $c = '<p class="trilha"><a href="?p=item&amp;id=' . h($pid) . '">Voltar ao feedback</a></p><div class="cabeca"><h1>Excluir definitivamente</h1></div>'
            . '<div class="painel-bloco confirmar perigo-bloco"><p>A exclusão apaga o feedback, as respostas, o histórico e o contato. <b>Não dá para desfazer</b> (os backups antigos vencem no prazo normal).</p>'
            . '<blockquote class="texto-usuario">' . h(trecho($f['texto'] !== '' ? $f['texto'] : '(sem texto)', 300)) . '</blockquote>'
            . $this->form('excluir', '<label>Motivo' . self::selecao('motivo', NOMES['exclusao'], null, 'Escolha…', ' required') . '</label>'
                . '<label>Para confirmar, digite o código <code>' . h($pid) . '</code><input name="confirmar_id" required autocomplete="off"></label>'
                . '<div class="linha"><button class="perigo">Excluir definitivamente</button> <a href="?p=item&amp;id=' . h($pid) . '">Cancelar</a></div>', '', ['id' => $pid, 'versao' => (string)$f['versao']]) . '</div>';
        return $this->pagina('Excluir', 'caixa', $c);
    }

    // ------------------------------------------------------------------ moderação

    public function moderacao(string $aba): string {
        $aba = in_array($aba, ['fila', 'no_ar', 'fora', 'ocultas'], true) ? $aba : 'fila';
        $r = $this->q->moderacao($aba);
        $c = '<div class="cabeca"><h1>Moderação</h1><p class="suave">Confira e publique. Nota baixa ou crítica nunca é motivo para ocultar; a equipe da VencerDigital não avalia o próprio produto.</p></div>'
            . '<nav class="sub-abas">';
        foreach (['fila' => 'Aguardando', 'no_ar' => 'No site', 'fora' => 'Publicadas fora do site', 'ocultas' => 'Ocultas'] as $k => $n) $c .= '<a href="?p=moderacao&amp;aba=' . $k . '"' . ($k === $aba ? ' aria-current="page"' : '') . '>' . h($n) . ' <span class="contador">' . num($r['contagem'][$k]) . '</span></a>';
        $c .= '</nav>';
        foreach ($r['itens'] as $f) {
            $o = ['id' => $f['publico_id'], 'versao' => (string)$f['versao']];
            $c .= '<article class="cartao-mod"><header><div>' . estrelas((int)$f['nota']) . ' <b>' . h($f['nome_exibicao'] ?? '(sem nome)') . '</b>' . ((int)$f['equipe'] ? ' <span class="selo">equipe</span>' : '') . ((int)$f['teste'] ? ' <span class="selo">teste</span>' : '') . '</div>'
                . '<span class="suave">' . h(nome('origem', $f['origem'])) . ($f['versao_app'] ? ' ' . h($f['versao_app']) : '') . ' · ' . h(local($f['atualizado_em'])) . ($f['editada_em'] ? ' · editada' : '') . '</span></header>'
                . ($f['texto'] !== '' ? '<p class="texto-usuario">' . h($f['texto']) . '</p>' : '<p class="suave">(sem texto)</p>')
                . $this->blocoModeracaoCompacto($f, $o, '?p=moderacao&aba=' . $aba) . '<p class="pequeno"><a href="?p=item&amp;id=' . h($f['publico_id']) . '">Abrir detalhes</a></p></article>';
        }
        if (!$r['itens']) $c .= '<p class="vazio">Nada aqui agora.</p>';
        if ($aba === 'fora') $c = str_replace('<nav class="sub-abas">', '<p class="suave pequeno">Publicadas por conta da equipe ou marcadas como teste: não aparecem no site nem entram na média.</p><nav class="sub-abas">', $c);
        return $this->pagina('Moderação', 'moderacao', $c);
    }
    private function blocoModeracaoCompacto(array $f, array $o, string $voltar): string {
        if (!$this->pn->pode('moderar')) return '';
        $x = $this->blocoModeracao($f, $o, $voltar);
        return preg_replace('#<h2>Moderação</h2><p class="suave pequeno">.*?</p>#s', '', $x) ?? $x;
    }

    // ------------------------------------------------------------------ atendimento

    public function atendimento(string $tipo, string $estado): string {
        $estado = $estado === '' ? 'abertos' : $estado;
        $r = $this->q->atendimento($tipo, $estado);
        $tipos = ['' => 'Todos', 'sugestao' => 'Sugestões', 'problema' => 'Problemas', 'reclamacao' => 'Reclamações', 'elogio' => 'Elogios'];
        $c = '<div class="cabeca"><h1>Sugestões e atendimento</h1><p class="suave">Cada mudança aparece no acompanhamento da pessoa (Minhas mensagens).</p></div><nav class="sub-abas">';
        foreach ($tipos as $k => $n) $c .= '<a href="?p=atendimento&amp;tipo=' . $k . '"' . ($k === $tipo ? ' aria-current="page"' : '') . '>' . h($n) . '</a>';
        $c .= '</nav><div class="faixa-estados">';
        $c .= '<a href="?p=atendimento&amp;tipo=' . h($tipo) . '&amp;estado=abertos"' . ($estado === 'abertos' ? ' aria-current="page"' : '') . '>Em aberto</a>';
        foreach (NOMES['atendimento'] as $k => $n) $c .= '<a href="?p=atendimento&amp;tipo=' . h($tipo) . '&amp;estado=' . $k . '"' . ($estado === $k ? ' aria-current="page"' : '') . '>' . h($n) . ' <span class="contador">' . num($r['contagem'][$k] ?? 0) . '</span></a>';
        $c .= '<a href="?p=atendimento&amp;tipo=' . h($tipo) . '&amp;estado=todos"' . ($estado === 'todos' ? ' aria-current="page"' : '') . '>Todos <span class="contador">' . num($r['contagem']['todos']) . '</span></a></div>';
        $c .= '<div class="rolagem"><table class="lista"><thead><tr><th>Atualizado</th><th>Tipo</th><th class="col-texto">Mensagem</th><th>Situação</th><th>Mudar para</th></tr></thead><tbody>';
        foreach ($r['itens'] as $f) {
            $form = $this->pn->pode('atendimento') ? $this->form('atendimento', self::selecao('para', NOMES['atendimento'], $f['estado_atendimento'], '', ' aria-label="Nova situação"')
                . '<input name="versao_implementada" placeholder="versão" size="6" aria-label="Versão implementada" value="' . h($f['versao_implementada'] ?? '') . '"><button class="pequeno-btn">Salvar</button>', 'inline',
                ['id' => $f['publico_id'], 'versao' => (string)$f['versao'], 'voltar' => '?p=atendimento&tipo=' . $tipo . '&estado=' . $estado]) : '';
            $c .= '<tr><td class="data">' . h(local($f['atualizado_em'])) . '</td><td>' . h(nome('tipo', $f['tipo'])) . '</td><td class="col-texto"><a href="?p=item&amp;id=' . h($f['publico_id']) . '">' . h(trecho($f['texto'], 110)) . '</a>'
                . ((int)$f['n_respostas'] ? ' <span class="suave">· ' . (int)$f['n_respostas'] . ' resp.</span>' : '') . '</td><td>' . self::selo('atendimento', $f['estado_atendimento'])
                . ($f['versao_implementada'] ? ' <span class="suave">' . h($f['versao_implementada']) . '</span>' : '') . '</td><td>' . $form . '</td></tr>';
        }
        if (!$r['itens']) $c .= '<tr><td colspan="5" class="vazio">Nada nesta situação.</td></tr>';
        return $this->pagina('Sugestões e atendimento', 'atendimento', $c . '</tbody></table></div>');
    }

    // ------------------------------------------------------------------ segurança e auditoria

    public function seguranca(string $acao, int $pg, bool $senhaOk): string {
        $c = '<div class="cabeca"><h1>Segurança e auditoria</h1><p class="suave">Contas do painel são separadas das contas de quem avalia. Sessão termina depois de 2 h sem uso (máximo 12 h). Senha errada conta por rede: quem erra em outra rede não bloqueia você.</p></div>';
        if ($senhaOk) $c .= '<p class="aviso aviso-ok">Senha trocada. As outras sessões foram encerradas.</p>';
        $c .= '<section class="grade-2"><div class="painel-bloco"><h2>Suas sessões</h2><table class="compacta"><thead><tr><th>Início</th><th>Último uso</th><th></th></tr></thead><tbody>';
        foreach ($this->pn->sessoesDoAdmin() as $s) $c .= '<tr><td>' . h(local($s['criada_em'])) . '</td><td>' . h(local($s['ultimo_uso'])) . '</td><td>' . ($s['id_hash'] === $this->pn->sessao['id_hash'] ? '<span class="selo">esta</span>' : '') . '</td></tr>';
        $c .= '</tbody></table>' . $this->form('encerrar_outras', '<button class="secundario">Encerrar as outras sessões</button>') . '</div>';
        $c .= '<div class="painel-bloco"><h2>Trocar sua senha</h2>' . $this->form('minha_senha', '<label>Senha atual<input type="password" name="atual" required autocomplete="current-password"></label>'
            . '<label>Nova senha (mínimo 12)<input type="password" name="nova" required minlength="12" autocomplete="new-password"></label><label>Repita<input type="password" name="nova2" required minlength="12" autocomplete="new-password"></label><button>Trocar senha</button>') . '</div></section>';
        if ($this->pn->pode('admins')) {
            $t = '<section class="painel-bloco"><h2>Equipe do painel</h2><div class="rolagem"><table class="lista"><thead><tr><th>Usuário</th><th>Nome</th><th>Perfil</th><th>Situação</th><th>Senha desde</th><th>Ações</th></tr></thead><tbody>';
            foreach ($this->pn->admins() as $a) {
                $eu = (int)$a['id'] === $this->pn->admin['id'];
                $t .= '<tr><td><code>' . h($a['login']) . '</code></td><td>' . h($a['nome']) . '</td><td>' . h(Painel::PAPEIS[$a['papel']]) . '</td><td>' . ((int)$a['ativo'] ? 'Ativo' : '<span class="suave">Desativado</span>') . '</td><td>' . h(local($a['senha_em'], 'd/m/Y')) . '</td><td>'
                    . ($eu ? '<span class="suave">você</span>' : $this->form('admin_ativo', '<input type="hidden" name="ativo" value="' . ((int)$a['ativo'] ? '0' : '1') . '"><button class="link">' . ((int)$a['ativo'] ? 'Desativar' : 'Reativar') . '</button>', 'inline', ['admin' => (string)$a['id']])
                    . $this->form('admin_senha', '<input type="password" name="senha" placeholder="nova senha" minlength="12" required aria-label="Nova senha"><button class="link">Redefinir</button>', 'inline', ['admin' => (string)$a['id']])) . '</td></tr>';
            }
            $c .= $t . '</tbody></table></div>' . $this->form('admin_criar', '<h3>Adicionar pessoa</h3><div class="linha"><label>Usuário<input name="login" required minlength="3" maxlength="32"></label><label>Nome<input name="nome" required maxlength="60"></label>'
                . '<label>Perfil' . self::selecao('papel', ['moderador' => 'Moderação (sem contato, exclusão e backup)', 'dono' => 'Dono'], 'moderador') . '</label><label>Senha inicial<input type="password" name="senha" required minlength="12" autocomplete="new-password"></label></div><button>Adicionar</button>', 'bloco-form') . '</section>';
            $a = $this->q->auditoria($acao, $pg);
            $c .= '<section class="painel-bloco"><h2>Registro de ações (auditoria)</h2><p class="suave">' . num($a['falhas_48h']) . ' tentativas de senha errada nas últimas 48 h. O registro não guarda texto de mensagens nem contatos.</p>'
                . '<form method="get" action="./" class="linha filtro-curto"><input type="hidden" name="p" value="seguranca"><label>Ação' . self::selecao('acao', array_combine($a['acoes'], $a['acoes']) ?: [], $acao, 'Todas') . '</label><button>Filtrar</button></form>'
                . '<div class="rolagem"><table class="lista"><thead><tr><th>Quando</th><th>Quem</th><th>Ação</th><th>Alvo</th><th>Detalhe</th></tr></thead><tbody>';
            foreach ($a['itens'] as $x) {
                $det = json_decode((string)$x['detalhe'], true) ?: []; $quem = $det['admin'] ?? '?'; unset($det['admin']);
                $c .= '<tr><td class="data">' . h(local($x['criado_em'])) . '</td><td>' . h($quem) . '</td><td>' . h($x['acao']) . '</td><td>' . ($x['alvo'] && str_starts_with($x['alvo'], 'fb_') ? '<a href="?p=item&amp;id=' . h($x['alvo']) . '">' . h($x['alvo']) . '</a>' : h($x['alvo'] ?? '')) . '</td><td class="pequeno detalhe-tecnico"><code>' . h($det ? json_encode($det, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '') . '</code></td></tr>';
            }
            if (!$a['itens']) $c .= '<tr><td colspan="5" class="vazio">Sem registros.</td></tr>';
            $c .= '</tbody></table></div>' . $this->paginacao('seguranca', ['acao' => $acao], $pg, max(1, (int)ceil($a['total'] / 50))) . '</section>';
        }
        return $this->pagina('Segurança e auditoria', 'seguranca', $c);
    }

    // ------------------------------------------------------------------ backup e manutenção

    public function backup(): string {
        $m = $this->q->manutencao(); $ok = fn(bool $b) => $b ? '<span class="estado-ok">em dia</span>' : '<span class="estado-erro">atenção</span>';
        $c = '<div class="cabeca"><h1>Backup e manutenção</h1><p class="suave">Restauração nunca é automática: o painel só faz backup, confere e ensaia a recuperação numa pasta separada.</p></div>';
        $c .= '<section class="grade-2"><div class="painel-bloco"><h2>Backup local</h2>';
        $vf = $m['verificado'];
        $c .= '<dl class="dados"><div><dt>Último backup</dt><dd>' . ($m['backups'] ? h(local($m['backups'][0]['feito_em'])) . ' <span class="suave">' . h(num((int)($m['backups'][0]['bytes'] / 1024))) . ' KB</span>' : '<span class="estado-erro">nenhum</span>') . '</dd></div>'
            . '<div><dt>Última conferência</dt><dd>' . ($vf ? ($vf['ok'] ? '<span class="estado-ok">íntegro</span> ' : '<span class="estado-erro">falhou</span> ') . h(local($vf['verificado_em'])) . ' · ' . h($vf['arquivo']) : '<span class="suave">nunca</span>') . '</dd></div></dl>'
            . '<div class="linha">' . $this->form('backup_agora', '<button>Fazer backup agora</button>') . $this->form('backup_verificar', '<button class="secundario">Conferir o último</button>') . '</div></div>';
        $c .= '<div class="painel-bloco"><h2>Cópia dos eventos</h2><dl class="dados"><div><dt>Último evento gravado</dt><dd>' . num($m['eventos_seq']) . '</dd></div>';
        foreach ($m['exportacao'] as $e) $c .= '<div><dt>Destino ' . h($e['destino']) . '</dt><dd>até ' . num((int)$e['ultimo_seq']) . ' · ' . h(local($e['confirmado_em'])) . ' ' . $ok(!in_array($e['destino'], $m['exportacao_atrasada'], true)) . '</dd></div>';
        if (!$m['exportacao']) $c .= '<div><dt>Destinos</dt><dd><span class="suave">nenhuma cópia ainda</span></dd></div>';
        $c .= '<div><dt>Checkpoint</dt><dd>' . ($m['travas'] ? '<span class="estado-erro">exportação em andamento ou travada: ' . h(implode(', ', $m['travas'])) . '</span>' : '<span class="estado-ok">livre</span>') . '</dd></div></dl>'
            . $this->form('manutencao_rodar', '<button class="secundario">Rodar a rotina diária agora</button>') . '<p class="suave pequeno">A rotina copia os eventos, aplica os prazos, limpa os limites e faz o backup diário.</p></div></section>';
        // pacote externo (D18)
        $p = $m['pacote'];
        $c .= '<section class="painel-bloco"><h2>Pacote externo cifrado (semanal)</h2>'
            . ($m['lembrete_semanal'] ? '<p class="aviso aviso-aviso">' . ($p ? 'O último pacote tem mais de 7 dias.' : 'Ainda não há pacote externo.') . ' Gere um novo e guarde fora do servidor.</p>' : '')
            . '<p>O pacote leva o backup, os eventos e as referências, cifrado para a sua chave pública: o servidor gera, mas não consegue abrir. <b>Recomendação: 4 cópias</b> em lugares diferentes (por exemplo: PC, HD externo, nuvem pessoal e pen drive guardado em outra casa).</p>';
        if ($p) {
            $c .= '<dl class="dados"><div><dt>Último pacote</dt><dd>' . h(local($p['gerado_em'])) . ' · ' . h(num((int)($p['bytes'] / 1024))) . ' KB · por ' . h($p['admin']) . '</dd></div>'
                . '<div><dt>SHA-256</dt><dd><code class="quebra">' . h($p['sha256']) . '</code></dd></div></dl>'
                . '<p><a class="botao" href="?p=baixar&amp;arq=' . h(rawurlencode($p['arquivo'])) . '">Baixar o pacote</a></p>'
                . '<h3>Cópias guardadas: ' . count($m['copias']) . ' de 4</h3><ol class="copias">';
            foreach ($m['copias'] as $x) $c .= '<li>' . h($x['local']) . ' <span class="suave">· ' . h(local($x['marcado_em'], 'd/m/Y')) . ' · ' . h($x['admin']) . '</span></li>';
            $c .= '</ol>' . (count($m['copias']) < 4 ? $this->form('copia_registrar', '<input name="local" maxlength="60" required placeholder="Onde guardou (ex.: HD externo)" aria-label="Onde guardou"><button class="secundario">Registrar cópia</button>', 'linha') : '<p class="estado-ok">4 cópias registradas.</p>');
        }
        $c .= $m['chave_publica'] ? $this->form('pacote_gerar', '<button class="principal">Gerar pacote agora</button>', 'espaco') : '<p class="aviso aviso-erro">Falta a chave pública do pacote em dados/chaves/backup-publica.key.</p>';
        $c .= '</section>';
        // saúde
        $rec = $m['recuperacao'];
        $c .= '<section class="grade-2"><div class="painel-bloco"><h2>Recuperação</h2><dl class="dados"><div><dt>Último ensaio</dt><dd>'
            . ($rec ? ($rec['situacao'] === 'recuperado' ? '<span class="estado-ok">validado</span>' : '<span class="estado-erro">não validou: ' . h($rec['motivo'] ?? '?') . '</span>') . ' ' . h(local($rec['feito_em'])) : '<span class="suave">nunca</span>') . '</dd></div></dl>'
            . $this->form('ensaio_recuperacao', '<button class="secundario">Ensaiar recuperação (não altera nada)</button>')
            . '<p class="suave pequeno">O ensaio recupera numa pasta separada, confere tudo e apaga a pasta. Restaurar de verdade é um passo manual, fora do painel.</p></div>';
        $r = $m['retencao'];
        $c .= '<div class="painel-bloco"><h2>Prazos, limpeza e migrações</h2><dl class="dados">'
            . '<div><dt>Vencidos ainda não apagados</dt><dd>' . ($m['retencao_atrasada'] ? '<span class="estado-erro">' : '<span>') . num($r['feedbacks']) . ' feedbacks · ' . num($r['contatos']) . ' contatos · ' . num($r['revisoes']) . ' versões · ' . num($r['auditoria']) . ' registros</span></dd></div>'
            . '<div><dt>Última limpeza</dt><dd>' . h(local($m['retencao_ultima'])) . '</dd></div>'
            . '<div><dt>Limpeza de dados de rede</dt><dd>' . ($m['limpeza_pendente'] ? '<span class="estado-erro">pendente: ' . h(implode(', ', array_merge(...array_values(array_map(fn($x) => $x['arquivos'], $m['limpeza_pendente']))))) . '</span>' : '<span class="estado-ok">sem pendência</span>') . '</dd></div>'
            . '<div><dt>Esquema do banco</dt><dd>versão ' . num($m['esquema']) . ' de ' . num($m['migracoes']) . ($m['migracao_pendente'] ? ' · <span class="estado-aviso">pendente: ' . h($m['migracao_pendente']['descricao']) . '</span>' : '') . '</dd></div>'
            . '<div><dt>Modo de manutenção</dt><dd>' . ($m['manutencao_ligada'] ? '<span class="estado-erro">ligado</span>' : 'desligado') . '</dd></div>';
        foreach ($r['pendencias'] as $x) $c .= '<div><dt>Pendência</dt><dd>' . h($x['tipo']) . ' · ' . h(local($x['criado_em'])) . '</dd></div>';
        $c .= '</dl></div></section>';
        return $this->pagina('Backup e manutenção', 'backup', $c, $this->q->alertas());
    }

    public function negado(string $msg): string { return $this->pagina('Sem permissão', '', '<h1>Sem permissão</h1><p>' . h($msg) . '</p><p><a href="?p=visao">Voltar</a></p>'); }
}
