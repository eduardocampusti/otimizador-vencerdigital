<?php
declare(strict_types=1);
/**
 * Painel F3 — ações (POST). Todas: sessão válida, CSRF + origem, permissão do perfil, versão vista quando o
 * alvo é um feedback (correção A), auditoria na mesma transação. Nada aqui confia em texto de usuário como
 * HTML ou SQL. Devolve para onde redirecionar (padrão post/redirect/get) ou uma tela para mostrar direto
 * (confirmação de resposta pública, contato revelado).
 */
namespace Otz\Painel;

use Otz\Feedback\{ErroFeedback, ErroHttp, Feedback};

final class Acoes {
    public function __construct(private readonly Painel $pn) {}

    private static function pid(mixed $v): string {
        if (!is_string($v) || !preg_match('/^fb_[A-Za-z0-9_-]{12}$/', $v)) throw new ErroFeedback('nao_encontrado', 'Feedback não encontrado.');
        return $v;
    }
    private static function versao(mixed $v): int {
        if (!is_string($v) || !ctype_digit($v) || (int)$v < 1) throw new ErroFeedback('versao_ausente', 'Recarregue a página: falta a versão que você viu.');
        return (int)$v;
    }
    private static function txt(string $k, int $max = 2000): string { $v = $_POST[$k] ?? ''; return is_string($v) ? mb_substr($v, 0, $max + 1) : ''; }
    private function voltarItem(string $pid): string { return '?p=item&id=' . rawurlencode($pid); }

    /** @return array{0: string|null, 1: array|null} [redirecionar, tela] */
    public function executar(string $acao): array {
        if (!$this->pn->origemPermitida()) throw new ErroFeedback('csrf_invalido', 'Pedido de outra origem recusado.');
        if (!$this->pn->csrfOk()) throw new ErroFeedback('csrf_invalido', 'A página ficou desatualizada. Recarregue e tente de novo.');
        $pn = $this->pn; $fb = $pn->fb();
        $voltar = is_string($_POST['voltar'] ?? null) && preg_match('/^\?p=[a-z_]+(&[A-Za-z0-9_=%.\-]*)*$/', $_POST['voltar']) ? $_POST['voltar'] : null;
        try {
            switch ($acao) {
                case 'sair':
                    $fb->auditar($pn->admin['login'], 'logout', null); $pn->encerrarSessao(); return ['?p=entrar&saiu=1', null];

                case 'reautenticar':
                    try { $pn->entrar($pn->admin['login'], (string)($_POST['senha'] ?? ''), 'painel_reaut'); }
                    catch (ErroFeedback $e) { $pn->avisar('erro', $e->getMessage()); return [$voltar ?? '?p=visao', null]; }
                    catch (ErroHttp $e) { $pn->avisar('erro', 'Muitas tentativas desta rede. Espere alguns minutos.'); return [$voltar ?? '?p=visao', null]; }
                    $pn->marcarReaut(); $fb->auditar($pn->admin['login'], 'reautenticacao', null);
                    $pn->avisar('ok', 'Senha confirmada por 10 minutos.'); return [$voltar ?? '?p=visao', null];

                // ---------------------------------------------------------- moderação
                case 'moderar':
                    $pn->exigir('moderar'); $id = self::pid($_POST['id'] ?? null);
                    $para = (string)($_POST['para'] ?? ''); $motivo = ($_POST['motivo'] ?? '') === '' ? null : (string)$_POST['motivo'];
                    $fb->moderar($id, self::versao($_POST['versao'] ?? null), $para, $motivo, $pn->auditoria());
                    $pn->avisar('ok', match ($para) { 'publicada' => 'Avaliação publicada.', 'publicada_sem_texto' => 'Publicada só a nota (texto removido).', default => 'Avaliação ocultada.' });
                    return [$voltar ?? $this->voltarItem($id), null];

                // ---------------------------------------------------------- respostas (D7)
                case 'resposta_previa':
                    $pn->exigir('responder'); $id = self::pid($_POST['id'] ?? null); $v = self::versao($_POST['versao'] ?? null);
                    $texto = Feedback::textoEquipe(self::txt('texto'), 2000);
                    if (($_POST['publica'] ?? '0') !== '1') {   // privada: grava direto
                        $fb->responder($id, $texto, false, $v, null, $pn->auditoria());
                        $pn->avisar('ok', 'Resposta privada enviada. Só a pessoa vê, no acompanhamento.'); return [$this->voltarItem($id), null];
                    }
                    $f = $fb->porPublico($id) ?? throw new ErroFeedback('nao_encontrado');
                    if ((int)$f['versao'] !== $v) throw new ErroFeedback('estado_mudou', '', ['versao' => (int)$f['versao']]);
                    return [null, ['tela' => 'confirmar_resposta', 'id' => $id, 'versao' => $v, 'texto' => $texto, 'confirmacao' => Feedback::confirmacaoResposta($id, $v, $texto)]];

                case 'responder':
                    $pn->exigir('responder'); $id = self::pid($_POST['id'] ?? null); $v = self::versao($_POST['versao'] ?? null);
                    if (($_POST['publica'] ?? '') !== '1' || ($_POST['confirmo'] ?? '') !== '1') throw new ErroFeedback('confirmacao_necessaria', 'Marque a confirmação para publicar.');
                    $fb->responder($id, self::txt('texto'), true, $v, (string)($_POST['confirmacao'] ?? ''), $pn->auditoria());
                    $pn->avisar('ok', 'Resposta pública publicada no site.'); return [$this->voltarItem($id), null];

                // ---------------------------------------------------------- atendimento e notas
                case 'atendimento':
                    $pn->exigir('atendimento'); $id = self::pid($_POST['id'] ?? null);
                    $vi = trim((string)($_POST['versao_implementada'] ?? '')); $nota = self::txt('nota');
                    $fb->mudarAtendimento($id, (string)($_POST['para'] ?? ''), trim($nota) === '' ? null : $nota, $vi === '' ? null : $vi, self::versao($_POST['versao'] ?? null), $pn->auditoria());
                    $pn->avisar('ok', 'Atendimento atualizado. A pessoa vê a mudança no acompanhamento.'); return [$voltar ?? $this->voltarItem($id), null];

                case 'anotar':
                    $pn->exigir('anotar'); $id = self::pid($_POST['id'] ?? null);
                    $fb->anotar($id, self::txt('texto'), $pn->auditoria());
                    $pn->avisar('ok', 'Nota interna guardada (nunca aparece para a pessoa).'); return [$this->voltarItem($id), null];

                case 'marcar_teste':
                    $pn->exigir('marcar_teste'); $id = self::pid($_POST['id'] ?? null);
                    $fb->marcarTeste($id, self::versao($_POST['versao'] ?? null), ($_POST['teste'] ?? '') === '1', $pn->auditoria());
                    $pn->avisar('ok', 'Marcação de teste atualizada.'); return [$this->voltarItem($id), null];

                case 'marcar_equipe':
                    $pn->exigir('marcar_equipe'); $id = self::pid($_POST['id'] ?? null);
                    $u = (string)($_POST['usuario'] ?? '');
                    if (!preg_match('/^u_[A-Za-z0-9_-]{12}$/', $u)) throw new ErroFeedback('nao_encontrado');
                    $fb->marcarEquipe($u, ($_POST['equipe'] ?? '') === '1', $pn->auditoria());
                    $pn->avisar('ok', 'Conta atualizada.'); return [$this->voltarItem($id), null];

                // ---------------------------------------------------------- contato (oculto por padrão)
                case 'revelar_contato':
                    $pn->exigir('revelar_contato'); $id = self::pid($_POST['id'] ?? null);
                    if (!$pn->reautRecente()) return [null, ['tela' => 'reautenticar', 'voltar' => $this->voltarItem($id), 'motivo' => 'ver o contato']];
                    return [null, ['tela' => 'item', 'id' => $id, 'contato' => $fb->revelarContato($id, $pn->admin['login']) ?? '(o contato já venceu e foi apagado)']];

                // ---------------------------------------------------------- exclusão (procedimento autorizado)
                case 'excluir':
                    $pn->exigir('excluir'); $id = self::pid($_POST['id'] ?? null);
                    if (!$pn->reautRecente()) return [null, ['tela' => 'reautenticar', 'voltar' => '?p=excluir&id=' . rawurlencode($id), 'motivo' => 'excluir um feedback']];
                    if (($_POST['confirmar_id'] ?? '') !== $id) throw new ErroFeedback('confirmacao_necessaria', 'Digite o código do feedback para confirmar.');
                    $fb->excluirPeloPainel($id, self::versao($_POST['versao'] ?? null), (string)($_POST['motivo'] ?? ''), $pn->auditoria());
                    $pn->avisar('ok', 'Feedback excluído definitivamente.'); return ['?p=caixa', null];

                // ---------------------------------------------------------- meus PCs (preservado)
                case 'pc_marcar':
                    $pn->exigir('meus_pcs');
                    $codigo = strtolower(trim((string)($_POST['codigo'] ?? ''))); $apelido = trim((string)($_POST['apelido'] ?? ''));
                    $v1 = $pn->v1();
                    if (!\codigo_valido($codigo)) throw new ErroFeedback('valor_invalido', 'Esse código não tem o formato certo. Copie o código da tela Sobre do app.');
                    if ($apelido === '' || mb_strlen($apelido) > 40) throw new ErroFeedback('valor_invalido', 'Dê um apelido de até 40 letras, como "PC gamer".');
                    $v1->prepare('INSERT INTO meus_pcs (codigo, apelido) VALUES (?, ?) ON CONFLICT(codigo) DO UPDATE SET apelido = excluded.apelido')->execute([$codigo, $apelido]);
                    $fb->auditar($pn->admin['login'], 'meus_pcs_marcar', null);
                    $pn->avisar('ok', 'PC marcado como seu (fora da contagem).'); return ['?p=visao#meus-pcs', null];
                case 'pc_desmarcar':
                    $pn->exigir('meus_pcs'); $v1 = $pn->v1();
                    if (\codigo_valido($_POST['codigo'] ?? null)) $v1->prepare('DELETE FROM meus_pcs WHERE codigo = ?')->execute([$_POST['codigo']]);
                    $fb->auditar($pn->admin['login'], 'meus_pcs_tirar', null);
                    return ['?p=visao#meus-pcs', null];

                // ---------------------------------------------------------- equipe do painel
                case 'admin_criar':
                    $pn->exigir('admins');
                    if (!$pn->reautRecente()) return [null, ['tela' => 'reautenticar', 'voltar' => '?p=seguranca', 'motivo' => 'gerenciar a equipe']];
                    $l = $pn->criarAdmin((string)($_POST['login'] ?? ''), (string)($_POST['nome'] ?? ''), (string)($_POST['papel'] ?? 'moderador'), (string)($_POST['senha'] ?? ''));
                    $fb->auditar($pn->admin['login'], 'admin_criado', null, ['login' => strtolower(trim((string)$_POST['login'])), 'papel' => $_POST['papel'] ?? 'moderador']);
                    $pn->avisar('ok', 'Pessoa adicionada à equipe do painel.'); return ['?p=seguranca', null];
                case 'admin_ativo':
                    $pn->exigir('admins');
                    if (!$pn->reautRecente()) return [null, ['tela' => 'reautenticar', 'voltar' => '?p=seguranca', 'motivo' => 'gerenciar a equipe']];
                    $id = (int)($_POST['admin'] ?? 0); $ativo = ($_POST['ativo'] ?? '') === '1' ? 1 : 0;
                    $pn->mudarAdmin($id, ['ativo' => $ativo]);
                    $fb->auditar($pn->admin['login'], $ativo ? 'admin_reativado' : 'admin_desativado', null, ['admin_id' => $id]);
                    $pn->avisar('ok', $ativo ? 'Acesso reativado.' : 'Acesso desativado e sessões encerradas.'); return ['?p=seguranca', null];
                case 'admin_senha':
                    $pn->exigir('admins');
                    if (!$pn->reautRecente()) return [null, ['tela' => 'reautenticar', 'voltar' => '?p=seguranca', 'motivo' => 'gerenciar a equipe']];
                    $s = (string)($_POST['senha'] ?? ''); Painel::validarSenha($s);
                    $id = (int)($_POST['admin'] ?? 0);
                    $pn->mudarAdmin($id, ['hash' => Painel::hashSenha($s), 'senha_em' => $pn->agora()]);
                    $fb->auditar($pn->admin['login'], 'admin_senha_redefinida', null, ['admin_id' => $id]);
                    $pn->avisar('ok', 'Senha redefinida; as sessões dessa pessoa foram encerradas.'); return ['?p=seguranca', null];
                case 'minha_senha':
                    $pn->exigir('propria_sessao');
                    try { $pn->entrar($pn->admin['login'], (string)($_POST['atual'] ?? ''), 'painel_reaut'); }
                    catch (ErroHttp) { throw new ErroFeedback('senha_errada', 'Muitas tentativas desta rede. Espere alguns minutos.'); }
                    $s = (string)($_POST['nova'] ?? ''); Painel::validarSenha($s);
                    if ($s !== (string)($_POST['nova2'] ?? '')) throw new ErroFeedback('senha_fraca', 'As duas senhas novas não são iguais.');
                    $pn->mudarAdmin($pn->admin['id'], ['hash' => Painel::hashSenha($s), 'senha_em' => $pn->agora()]);
                    $fb->auditar($pn->admin['login'], 'senha_trocada', null);
                    $pn->iniciarSessao($pn->admin);   // as outras (e esta) foram encerradas; abre uma nova
                    return ['?p=seguranca&senha=ok', null];
                case 'encerrar_outras':
                    $pn->exigir('propria_sessao'); $n = $pn->encerrarOutras();
                    $fb->auditar($pn->admin['login'], 'sessoes_encerradas', null, ['quantas' => $n]);
                    $pn->avisar('ok', "Sessões encerradas: $n."); return ['?p=seguranca', null];

                // ---------------------------------------------------------- backup e manutenção (D18)
                case 'backup_agora':
                    $pn->exigir('backup'); $r = (new Manutencao($pn))->backup('painel');
                    $fb->auditar($pn->admin['login'], 'backup_local', null, ['ok' => $r['ok']]);
                    $pn->avisar($r['ok'] ? 'ok' : 'erro', $r['ok'] ? 'Backup feito e conferido.' : 'O backup não passou na conferência.'); return ['?p=backup', null];
                case 'backup_verificar':
                    $pn->exigir('backup'); $r = (new Manutencao($pn))->verificarUltimo();
                    $fb->auditar($pn->admin['login'], 'backup_verificado', null, ['ok' => $r['ok']]);
                    $pn->avisar($r['ok'] ? 'ok' : 'erro', $r['ok'] ? 'Último backup conferido: íntegro.' : 'O último backup NÃO confere com o manifesto.'); return ['?p=backup', null];
                case 'pacote_gerar':
                    $pn->exigir('backup');
                    if (!$pn->reautRecente()) return [null, ['tela' => 'reautenticar', 'voltar' => '?p=backup', 'motivo' => 'gerar o pacote externo']];
                    $r = (new Manutencao($pn))->pacote($pn->admin['login']);
                    $fb->auditar($pn->admin['login'], 'pacote_gerado', null, ['sha256' => $r['sha256'], 'bytes' => $r['bytes']]);
                    $pn->avisar('ok', 'Pacote cifrado gerado. Baixe e guarde 4 cópias em lugares diferentes.'); return ['?p=backup', null];
                case 'copia_registrar':
                    $pn->exigir('backup');
                    $pac = json_decode((string)$pn->estado('pacote_ultimo'), true) ?: throw new ErroFeedback('sem_pacote', 'Gere um pacote primeiro.');
                    $local = trim(preg_replace('/[\x00-\x1F]/u', '', self::txt('local', 60)) ?? '');
                    if ($local === '' || mb_strlen($local) > 60) throw new ErroFeedback('valor_invalido', 'Descreva o lugar em até 60 caracteres (ex.: HD externo).');
                    $pn->p()->prepare('INSERT INTO copias (pacote_sha, local, marcado_em, admin) VALUES (?,?,?,?)')->execute([$pac['sha256'], $local, $pn->agora(), $pn->admin['login']]);
                    $fb->auditar($pn->admin['login'], 'copia_registrada', null, ['sha256' => $pac['sha256']]);
                    return ['?p=backup', null];
                case 'ensaio_recuperacao':
                    $pn->exigir('backup'); $r = (new Manutencao($pn))->ensaio();
                    $fb->auditar($pn->admin['login'], 'ensaio_recuperacao', null, ['situacao' => $r['situacao']]);
                    $pn->avisar($r['situacao'] === 'recuperado' ? 'ok' : 'erro', $r['situacao'] === 'recuperado' ? 'Ensaio validado: o backup e os eventos recuperam o banco. Nada foi alterado.'
                        : 'O ensaio não validou (' . ($r['motivo'] ?? '?') . '). Nada foi alterado.');
                    return ['?p=backup', null];
                case 'manutencao_rodar':
                    $pn->exigir('backup'); $r = (new Manutencao($pn))->rodar();
                    $fb->auditar($pn->admin['login'], 'manutencao_rodada', null, ['backup_ok' => $r['backup']['ok'], 'limites_falhas' => count($r['limites']['falhas'])]);
                    $pn->avisar('ok', 'Rotina feita: eventos copiados, prazos aplicados, limites limpos e backup conferido.'); return ['?p=backup', null];
            }
        } catch (ErroFeedback $e) {
            if ($e->codigo === 'sem_permissao') throw $e;
            $pn->avisar('erro', $this->mensagem($e));
            $alvo = isset($_POST['id']) && is_string($_POST['id']) && preg_match('/^fb_[A-Za-z0-9_-]{12}$/', $_POST['id']) ? $this->voltarItem($_POST['id']) : null;
            return [$e->codigo === 'estado_mudou' && $alvo ? $alvo : ($voltar ?? $alvo ?? '?p=visao'), null];
        }
        throw new ErroFeedback('nao_encontrado', 'Ação desconhecida.');
    }

    private function mensagem(ErroFeedback $e): string {
        return match ($e->codigo) {
            'estado_mudou' => 'Este feedback mudou depois que você abriu a página (a pessoa editou, retirou ou alguém da equipe agiu). Nada foi feito: confira de novo antes de decidir.',
            'nao_encontrado' => 'Feedback não encontrado (pode ter sido excluído).',
            'valor_invalido' => 'Opção inválida (' . $e->getMessage() . '). Nada foi feito.',
            'texto_invalido', 'motivo_obrigatorio', 'versao_implementada', 'confirmacao_necessaria' => $e->getMessage(),
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Não foi possível concluir.',
        };
    }
}
