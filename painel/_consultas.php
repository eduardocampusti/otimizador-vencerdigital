<?php
declare(strict_types=1);
/** Painel F3 — leituras (nada aqui escreve, exceto a limpeza de uso antigo que o painel original já fazia). */
namespace Otz\Painel;

use Otz\Feedback\{Backup, Banco, Feedback, Limites, Migracoes, Prazos, U};

final class Consultas {
    public function __construct(private readonly Painel $pn) {}
    private function db(): Banco { return $this->pn->fb()->db; }

    // ------------------------------------------------------------------ uso do aplicativo (preservado do painel 2.2.9)

    /** Mesmas contas do painel original, sobre o mesmo otimizador.sqlite. "Hoje" vem do relógio do ambiente. */
    public function uso(): array {
        $pdo = $this->pn->v1();
        \apagar_antigos($pdo);
        $hoje = $this->pn->relogio->agora()->setTimezone(new \DateTimeZone('America/Sao_Paulo'))->setTime(0, 0);
        $desde = fn(int $dias) => $hoje->modify('-' . ($dias - 1) . ' days')->format('Y-m-d');
        $fora = 'codigo NOT IN (SELECT codigo FROM meus_pcs)';
        $conta = function (string $sql, array $p = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); return (int)$st->fetchColumn(); };
        $ativos = [];
        foreach (['Hoje' => 1, 'Últimos 7 dias' => 7, 'Últimos 30 dias' => 30] as $r => $d)
            $ativos[$r] = $conta("SELECT COUNT(DISTINCT codigo) FROM uso_diario WHERE dia >= ? AND $fora", [$desde($d)]);
        $primeiros = $pdo->query("SELECT codigo, MIN(dia) AS primeiro FROM uso_diario WHERE $fora GROUP BY codigo")->fetchAll(\PDO::FETCH_ASSOC);
        $semanas = [];
        for ($i = 7; $i >= 0; $i--) {
            $ini = $hoje->modify('monday this week')->modify("-$i weeks");
            $semanas[$ini->format('d/m')] = ['ini' => $ini->format('Y-m-d'), 'fim' => $ini->modify('+6 days')->format('Y-m-d'), 'n' => 0];
        }
        foreach ($primeiros as $p) foreach ($semanas as &$s) if ($p['primeiro'] >= $s['ini'] && $p['primeiro'] <= $s['fim']) $s['n']++;
        unset($s);
        $a60 = $hoje->modify('-60 days')->format('Y-m-d'); $a30 = $hoje->modify('-30 days')->format('Y-m-d');
        $coorte = $conta("SELECT COUNT(*) FROM (SELECT codigo, MIN(dia) AS p FROM uso_diario WHERE $fora GROUP BY codigo) WHERE p BETWEEN ? AND ?", [$a60, $a30]);
        $voltaram = $conta("SELECT COUNT(*) FROM (SELECT codigo, MIN(dia) AS p, MAX(dia) AS u FROM uso_diario WHERE $fora GROUP BY codigo) WHERE p BETWEEN ? AND ? AND u >= ?", [$a60, $a30, $desde(7)]);
        $ultimo = "SELECT u.codigo, u.versao, u.windows FROM uso_diario u
                   JOIN (SELECT codigo, MAX(dia) AS d FROM uso_diario WHERE dia >= ? AND $fora GROUP BY codigo) m ON m.codigo = u.codigo AND m.d = u.dia";
        $st = $pdo->prepare("SELECT versao, COUNT(*) AS n FROM ($ultimo) GROUP BY versao ORDER BY n DESC"); $st->execute([$desde(30)]); $versoes = $st->fetchAll(\PDO::FETCH_ASSOC);
        $st = $pdo->prepare("SELECT windows, COUNT(*) AS n FROM ($ultimo) GROUP BY windows ORDER BY windows DESC"); $st->execute([$desde(30)]); $windows = $st->fetchAll(\PDO::FETCH_ASSOC);
        $meus = $pdo->query('SELECT m.codigo, m.apelido, MAX(u.dia) AS visto FROM meus_pcs m LEFT JOIN uso_diario u ON u.codigo = m.codigo GROUP BY m.codigo ORDER BY m.apelido')->fetchAll(\PDO::FETCH_ASSOC);
        return compact('ativos', 'semanas', 'coorte', 'voltaram', 'versoes', 'windows', 'meus');
    }

    // ------------------------------------------------------------------ visão geral do feedback

    /** Média pública: a MESMA função da API pública (Feedback::resumoPublico), para os números baterem. */
    public function visao(): array {
        return $this->db()->ler(function (Banco $db) {
            $pub = $this->pn->fb()->resumoPublico();
            // média interna: toda avaliação recebida (privadas, legado, publicadas, ocultas), sem teste e sem conta da equipe
            $int = $db->linhas("SELECT f.nota, COUNT(*) n FROM feedbacks f LEFT JOIN usuarios u ON u.id = f.usuario_id
                WHERE f.tipo = 'avaliacao' AND f.teste = 0 AND COALESCE(u.equipe, 0) = 0 AND f.estado_publicacao <> 'substituida' GROUP BY f.nota");
            $dist = ['1' => 0, '2' => 0, '3' => 0, '4' => 0, '5' => 0]; $tot = 0; $soma = 0;
            foreach ($int as $r) { $dist[(string)$r['nota']] = (int)$r['n']; $tot += (int)$r['n']; $soma += (int)$r['nota'] * (int)$r['n']; }
            $c = fn(string $sql, array $p = []) => (int)$db->valor($sql, $p);
            $ind = [
                'pendentes' => $c("SELECT count(*) FROM feedbacks WHERE tipo = 'avaliacao' AND estado_publicacao = 'pendente'"),
                'sugestoes_dev' => $c("SELECT count(*) FROM feedbacks WHERE tipo = 'sugestao' AND estado_atendimento = 'em_desenvolvimento'"),
                'sugestoes_planejadas' => $c("SELECT count(*) FROM feedbacks WHERE tipo = 'sugestao' AND estado_atendimento = 'planejado'"),
                'problemas_abertos' => $c("SELECT count(*) FROM feedbacks WHERE tipo IN ('problema','reclamacao') AND estado_atendimento NOT IN ('resolvido','encerrado')"),
                'aguardando_resposta' => $c("SELECT count(*) FROM feedbacks f WHERE f.quer_resposta = 1 AND f.teste = 0 AND f.estado_atendimento NOT IN ('resolvido','encerrado')
                    AND NOT EXISTS (SELECT 1 FROM respostas r WHERE r.feedback_id = f.id)"),
                'recebidos' => $c('SELECT count(*) FROM feedbacks WHERE teste = 0'),
            ];
            $porVersao = $db->linhas("SELECT COALESCE(versao_app, '—') v, count(*) n, SUM(tipo = 'avaliacao') av, ROUND(AVG(CASE WHEN tipo = 'avaliacao' THEN nota END), 1) media
                FROM feedbacks WHERE teste = 0 GROUP BY v ORDER BY n DESC LIMIT 12");
            $porOrigem = $db->linhas("SELECT origem, count(*) n, SUM(tipo = 'avaliacao') av, ROUND(AVG(CASE WHEN tipo = 'avaliacao' THEN nota END), 1) media
                FROM feedbacks WHERE teste = 0 GROUP BY origem ORDER BY n DESC");
            $porTipo = $db->linhas("SELECT tipo, count(*) n FROM feedbacks WHERE teste = 0 GROUP BY tipo ORDER BY n DESC");
            // período: 30 dias contra os 30 anteriores (só compara quando há dados nos dois)
            $agora = $this->pn->relogio->agora();
            $p = [U::data($agora->sub(new \DateInterval('P60D'))), U::data($agora->sub(new \DateInterval('P30D'))), U::data($agora)];
            $per = function (string $de, string $ate) use ($db) {
                $l = $db->linha("SELECT count(*) n, SUM(tipo = 'avaliacao') av, AVG(CASE WHEN tipo = 'avaliacao' THEN nota END) media,
                    SUM(tipo IN ('problema','reclamacao')) prob FROM feedbacks WHERE teste = 0 AND criado_em > ? AND criado_em <= ?", [$de, $ate]);
                return ['n' => (int)$l['n'], 'av' => (int)$l['av'], 'media' => $l['media'] === null ? null : round((float)$l['media'], 1), 'prob' => (int)$l['prob']];
            };
            $periodo = ['atual' => $per($p[1], $p[2]), 'anterior' => $per($p[0], $p[1])];
            // recebidos por semana (8 semanas, segunda a domingo, horário da Bahia)
            $hoje = $agora->setTimezone(new \DateTimeZone('America/Bahia'))->setTime(0, 0);
            $semanas = [];
            for ($i = 7; $i >= 0; $i--) {
                $ini = $hoje->modify('monday this week')->modify("-$i weeks"); $fim = $ini->modify('+7 days');
                $semanas[$ini->format('d/m')] = $c('SELECT count(*) FROM feedbacks WHERE teste = 0 AND criado_em >= ? AND criado_em < ?', [U::data($ini), U::data($fim)]);
            }
            return ['publica' => $pub, 'interna' => ['media' => $tot ? round($soma / $tot, 1) : null, 'total' => $tot, 'distribuicao' => $dist],
                'ind' => $ind, 'por_versao' => $porVersao, 'por_origem' => $porOrigem, 'por_tipo' => $porTipo, 'periodo' => $periodo, 'semanas' => $semanas];
        });
    }

    // ------------------------------------------------------------------ caixa de entrada

    public const FILTROS = ['q', 'tipo', 'publicacao', 'atendimento', 'nota', 'versao', 'origem', 'de', 'ate', 'aguardando', 'teste', 'ordem', 'pagina'];
    public const POR_PAGINA = 25;

    /** Filtros combináveis; tudo por parâmetro (nada de texto do usuário vira SQL). */
    public function caixa(array $f): array {
        $w = ['1 = 1']; $p = [];
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            if (preg_match('/^fb_[A-Za-z0-9_-]{12}$/', $q)) { $w[] = 'f.publico_id = ?'; $p[] = $q; }
            else { $w[] = "f.texto LIKE ? ESCAPE '\\'"; $p[] = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%'; }
        }
        foreach (['tipo' => Feedback::TIPOS, 'atendimento' => Feedback::ATENDIMENTO, 'origem' => ['app', 'app_v1', 'site']] as $k => $ok)
            if (in_array($f[$k] ?? '', $ok, true)) { $w[] = ($k === 'atendimento' ? 'f.estado_atendimento' : "f.$k") . ' = ?'; $p[] = $f[$k]; }
        if (in_array($f['publicacao'] ?? '', array_keys(NOMES['publicacao']), true)) { $w[] = 'f.estado_publicacao = ?'; $p[] = $f['publicacao']; }
        if (preg_match('/^[1-5]$/', (string)($f['nota'] ?? ''))) { $w[] = 'f.nota = ?'; $p[] = (int)$f['nota']; }
        if (preg_match('/^\d{1,2}\.\d{1,2}\.\d{1,3}$/', (string)($f['versao'] ?? ''))) { $w[] = 'f.versao_app = ?'; $p[] = $f['versao']; }
        foreach (['de' => '>=', 'ate' => '<'] as $k => $op) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f[$k] ?? ''))) continue;
            $d = new \DateTimeImmutable($f[$k] . 'T00:00:00', new \DateTimeZone('America/Bahia'));
            if ($k === 'ate') $d = $d->modify('+1 day');
            $w[] = "f.criado_em $op ?"; $p[] = U::data($d);
        }
        if (($f['aguardando'] ?? '') === '1') $w[] = "f.quer_resposta = 1 AND f.estado_atendimento NOT IN ('resolvido','encerrado') AND NOT EXISTS (SELECT 1 FROM respostas r WHERE r.feedback_id = f.id)";
        if (($f['teste'] ?? '') !== '1') $w[] = 'f.teste = 0';
        $ordem = match ($f['ordem'] ?? '') {
            'antigos' => 'f.criado_em ASC, f.id ASC', 'atualizados' => 'f.atualizado_em DESC, f.id DESC',
            'nota_alta' => 'f.nota DESC NULLS LAST, f.criado_em DESC', 'nota_baixa' => 'f.nota ASC NULLS LAST, f.criado_em DESC', default => 'f.criado_em DESC, f.id DESC' };
        $where = implode(' AND ', $w);
        $pg = max(1, min(10000, (int)($f['pagina'] ?? 1)));
        return $this->db()->ler(function (Banco $db) use ($where, $p, $ordem, $pg) {
            $total = (int)$db->valor("SELECT count(*) FROM feedbacks f WHERE $where", $p);
            $off = ($pg - 1) * self::POR_PAGINA;
            $itens = $db->linhas("SELECT f.*, u.nome_exibicao, u.equipe,
                    (SELECT count(*) FROM respostas r WHERE r.feedback_id = f.id) n_respostas,
                    EXISTS (SELECT 1 FROM contatos c WHERE c.feedback_id = f.id) tem_contato
                FROM feedbacks f LEFT JOIN usuarios u ON u.id = f.usuario_id WHERE $where ORDER BY $ordem LIMIT " . self::POR_PAGINA . " OFFSET $off", $p);
            $versoes = array_column($db->linhas("SELECT DISTINCT versao_app FROM feedbacks WHERE versao_app IS NOT NULL ORDER BY versao_app DESC LIMIT 30"), 'versao_app');
            return ['itens' => $itens, 'total' => $total, 'pagina' => $pg, 'paginas' => max(1, (int)ceil($total / self::POR_PAGINA)), 'versoes' => $versoes];
        });
    }

    // ------------------------------------------------------------------ detalhe

    public function detalhe(string $pid): ?array {
        return $this->db()->ler(function (Banco $db) use ($pid) {
            $f = $db->linha('SELECT f.*, u.publico_id usuario_pid, u.nome_exibicao, u.equipe, u.excluido_em usuario_excluido FROM feedbacks f LEFT JOIN usuarios u ON u.id = f.usuario_id WHERE f.publico_id = ?', [$pid]);
            if (!$f) return null;
            $fid = (int)$f['id'];
            return ['f' => $f,
                'historico' => $db->linhas('SELECT * FROM historico_atendimento WHERE feedback_id = ? ORDER BY criado_em, id', [$fid]),
                'revisoes' => $db->linhas('SELECT nota, texto, criada_em FROM revisoes WHERE feedback_id = ? ORDER BY criada_em DESC, id DESC', [$fid]),
                'respostas' => $db->linhas('SELECT * FROM respostas WHERE feedback_id = ? ORDER BY criada_em, id', [$fid]),
                'tem_contato' => (bool)$db->valor('SELECT 1 FROM contatos WHERE feedback_id = ? AND apagar_em > ?', [$fid, $this->pn->agora()]),
                'auditoria' => $db->linhas('SELECT criado_em, acao, detalhe FROM auditoria_admin WHERE alvo = ? ORDER BY id DESC LIMIT 30', [$pid]),
                'autorizacao' => $db->linha('SELECT versao_termo, concedida_em, revogada_em FROM autorizacoes WHERE feedback_id = ? ORDER BY id DESC LIMIT 1', [$fid]),
            ];
        });
    }

    // ------------------------------------------------------------------ moderação e atendimento

    /**
     * [F4] Correção 1: "No site" usa EXATAMENTE o critério público da API (Feedback::SQL_PUBLICA). Publicadas que
     * não aparecem no site (conta da equipe, teste) ficam numa aba própria, para não confundir as contagens.
     */
    public function moderacao(string $aba): array {
        $pub = Feedback::SQL_PUBLICA;
        $fora = "FROM feedbacks f JOIN usuarios u ON u.id = f.usuario_id WHERE f.tipo = 'avaliacao' AND f.estado_publicacao IN ('publicada','publicada_sem_texto')
            AND f.id NOT IN (SELECT f.id $pub)";
        $base = match ($aba) {
            'no_ar' => $pub, 'fora' => $fora,
            'ocultas' => "FROM feedbacks f JOIN usuarios u ON u.id = f.usuario_id WHERE f.tipo = 'avaliacao' AND f.estado_publicacao = 'oculta'",
            default => "FROM feedbacks f JOIN usuarios u ON u.id = f.usuario_id WHERE f.tipo = 'avaliacao' AND f.estado_publicacao = 'pendente'" };
        $ordem = $aba === 'fila' ? 'f.atualizado_em ASC, f.id ASC' : 'f.atualizado_em DESC, f.id DESC';
        return $this->db()->ler(fn(Banco $db) => [
            'itens' => $db->linhas("SELECT f.*, u.nome_exibicao, u.equipe $base ORDER BY $ordem LIMIT 100"),
            'contagem' => [
                'fila' => (int)$db->valor("SELECT count(*) FROM feedbacks WHERE tipo = 'avaliacao' AND estado_publicacao = 'pendente'"),
                'no_ar' => (int)$db->valor("SELECT count(*) $pub"),
                'fora' => (int)$db->valor("SELECT count(*) $fora"),
                'ocultas' => (int)$db->valor("SELECT count(*) FROM feedbacks WHERE tipo = 'avaliacao' AND estado_publicacao = 'oculta'")]]);
    }

    public function atendimento(string $tipo, string $estado): array {
        $tipos = in_array($tipo, ['sugestao', 'problema', 'reclamacao', 'elogio'], true) ? [$tipo] : ['sugestao', 'problema', 'reclamacao', 'elogio'];
        $in = "('" . implode("','", $tipos) . "')";
        return $this->db()->ler(function (Banco $db) use ($in, $estado) {
            $cont = ['todos' => 0];
            foreach ($db->linhas("SELECT estado_atendimento e, count(*) n FROM feedbacks WHERE tipo IN $in AND teste = 0 GROUP BY e") as $r) { $cont[$r['e']] = (int)$r['n']; $cont['todos'] += (int)$r['n']; }
            $w = in_array($estado, Feedback::ATENDIMENTO, true) ? 'AND f.estado_atendimento = ' . $db->pdo->quote($estado) : "AND f.estado_atendimento NOT IN ('resolvido','encerrado')";
            if ($estado === 'todos') $w = '';
            $itens = $db->linhas("SELECT f.*, (SELECT count(*) FROM respostas r WHERE r.feedback_id = f.id) n_respostas FROM feedbacks f
                WHERE f.tipo IN $in AND f.teste = 0 $w ORDER BY f.atualizado_em DESC, f.id DESC LIMIT 200");
            return ['contagem' => $cont, 'itens' => $itens];
        });
    }

    // ------------------------------------------------------------------ auditoria

    public function auditoria(string $acao, int $pg): array {
        $w = preg_match('/^[a-z_]{2,40}$/', $acao) ? 'WHERE acao = ' . $this->db()->pdo->quote($acao) : '';
        return $this->db()->ler(fn(Banco $db) => [
            'itens' => $db->linhas("SELECT * FROM auditoria_admin $w ORDER BY id DESC LIMIT 50 OFFSET " . (max(1, $pg) - 1) * 50),
            'total' => (int)$db->valor("SELECT count(*) FROM auditoria_admin $w"),
            'acoes' => array_column($db->linhas('SELECT DISTINCT acao FROM auditoria_admin ORDER BY acao'), 'acao'),
            'falhas_48h' => (int)$db->valor("SELECT count(*) FROM auditoria_admin WHERE acao IN ('login_falhou','reautenticacao_falhou') AND criado_em > ?",
                [U::data($this->pn->relogio->agora()->sub(new \DateInterval('PT48H')))])]);
    }

    // ------------------------------------------------------------------ backup e manutenção

    public function manutencao(): array {
        $d = $this->pn->cfg->dados; $agora = $this->pn->relogio->agora(); $db = $this->db();
        // backups locais (com manifesto)
        $bks = [];
        foreach (glob("$d/backups/feedback-*.sqlite") ?: [] as $a) {
            $m = @json_decode((string)@file_get_contents("$a.manifesto.json"), true);
            if (is_array($m)) $bks[] = $m + ['caminho' => $a];
        }
        usort($bks, fn($x, $y) => strcmp($y['feito_em'], $x['feito_em']));
        $verif = json_decode((string)$this->pn->estado('backup_verificado'), true) ?: null;
        // exportação de eventos
        $cont = $db->linha('SELECT ultimo_seq FROM eventos_contador WHERE id = 1');
        $exp = $db->linhas('SELECT destino, ultimo_seq, confirmado_em FROM exportacao ORDER BY destino');
        $atrasos = [];
        foreach ($exp as $e) {
            $lag = (int)$cont['ultimo_seq'] - (int)$e['ultimo_seq'];
            $velho = (new \DateTimeImmutable($e['confirmado_em']))->add(new \DateInterval('PT24H')) < $agora;
            if ($lag > 0 && $velho) $atrasos[] = $e['destino'];
        }
        $travas = [];
        foreach (glob("$d/referencias/.exportacao-*.lock") ?: [] as $t) {
            $f = fopen($t, 'c'); if ($f && !flock($f, LOCK_EX | LOCK_NB)) $travas[] = basename($t); if ($f) { flock($f, LOCK_UN); fclose($f); }
        }
        // pacote externo (D18)
        $pac = json_decode((string)$this->pn->estado('pacote_ultimo'), true) ?: null;
        $copias = $pac ? $this->pn->p()->query('SELECT local, marcado_em, admin FROM copias WHERE pacote_sha = ' . $this->pn->p()->quote($pac['sha256']) . ' ORDER BY id')->fetchAll() : [];
        $lembrete = !$pac || (new \DateTimeImmutable($pac['gerado_em']))->add(new \DateInterval('P7D')) <= $agora;
        // retenção atrasada (algo que já devia ter sido apagado)
        $a = U::data($agora);
        $ret = $db->ler(fn(Banco $b) => [
            'feedbacks' => (int)$b->valor('SELECT count(*) FROM feedbacks WHERE apagar_em IS NOT NULL AND apagar_em <= ?', [$a]),
            'contatos' => (int)$b->valor('SELECT count(*) FROM contatos WHERE apagar_em <= ?', [$a]),
            'revisoes' => (int)$b->valor('SELECT count(*) FROM revisoes WHERE apagar_em <= ?', [$a]),
            'auditoria' => (int)$b->valor('SELECT count(*) FROM auditoria_admin WHERE apagar_em <= ?', [$a]),
            'pendencias' => $b->linhas('SELECT tipo, detalhe, criado_em FROM pendencias WHERE resolvida_em IS NULL ORDER BY id DESC LIMIT 20')]);
        $ultimaLimpeza = $this->pn->estado('retencao_ultima');
        $retAtrasada = array_sum(array_filter($ret, 'is_int')) > 0 && (!$ultimaLimpeza || (new \DateTimeImmutable($ultimaLimpeza))->add(new \DateInterval('PT26H')) < $agora);
        // migrações
        $versao = $db->versaoEsquema(); $todas = count(Migracoes::lista());
        $aguardando = null;
        if ($versao < $todas) {
            foreach (Migracoes::lista() as $arq) { $m = require $arq; if ($m['versao'] <= $versao) continue;
                $aguardando = ['versao' => $m['versao'], 'descricao' => $m['descricao']]; break; }
        }
        $rec = json_decode((string)$this->pn->estado('recuperacao_ensaio'), true) ?: null;
        return ['backups' => array_slice($bks, 0, 5), 'verificado' => $verif, 'eventos_seq' => (int)$cont['ultimo_seq'], 'exportacao' => $exp,
            'exportacao_atrasada' => $atrasos, 'travas' => $travas, 'pacote' => $pac, 'copias' => $copias, 'lembrete_semanal' => $lembrete,
            'retencao' => $ret, 'retencao_atrasada' => $retAtrasada, 'retencao_ultima' => $ultimaLimpeza, 'esquema' => $versao, 'migracoes' => $todas,
            'migracao_pendente' => $aguardando, 'manutencao_ligada' => $this->pn->cfg->manutencao(), 'limpeza_pendente' => Limites::pendencias($d),
            'recuperacao' => $rec, 'chave_publica' => is_file("$d/chaves/backup-publica.key")];
    }

    /** Alertas que aparecem no topo de todas as telas do dono. */
    public function alertas(): array {
        $m = $this->manutencao(); $a = [];
        if ($m['lembrete_semanal']) $a[] = ['aviso', 'Hora do pacote externo semanal (cifrado). Gere em Backup e manutenção e guarde 4 cópias.'];
        if ($m['exportacao_atrasada']) $a[] = ['erro', 'A cópia dos eventos está atrasada há mais de 24 h: ' . implode(', ', $m['exportacao_atrasada']) . '.'];
        if ($m['retencao_atrasada']) $a[] = ['erro', 'Há dados que já passaram do prazo e ainda não foram apagados. Rode a limpeza.'];
        if ($m['limpeza_pendente']) $a[] = ['erro', 'Uma limpeza de dados de rede falhou e está pendente.'];
        if ($m['recuperacao'] && $m['recuperacao']['situacao'] !== 'recuperado') $a[] = ['erro', 'O último ensaio de recuperação não validou: ' . ($m['recuperacao']['motivo'] ?? 'motivo desconhecido') . '.'];
        if (!$m['backups']) $a[] = ['erro', 'Nenhum backup local encontrado.'];
        if ($m['manutencao_ligada']) $a[] = ['erro', 'O modo de manutenção está ligado: a API não aceita envios.'];
        return $a;
    }
}
