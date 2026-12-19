<?php
declare(strict_types=1);
/**
 * Painel do Otimizador VencerDigital — F3. Só para a equipe, com conta e senha próprias do painel.
 * Entrada única: ?p=<tela> (GET) e acao=<ação> (POST). Respostas sem cache, sem robôs e sem quadro.
 */
ini_set('display_errors', '0');
require __DIR__ . '/_nucleo.php';
require __DIR__ . '/_consultas.php';
require __DIR__ . '/_acoes.php';
require __DIR__ . '/_manutencao.php';
require __DIR__ . '/_telas.php';

use Otz\Painel\{Acoes, Consultas, Manutencao, Painel, Telas};
use Otz\Feedback\{ErroFeedback, ErroHttp};

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cross-Origin-Opener-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

function enviar(Painel $pn, int $status, string $html): never {
    http_response_code($status);
    foreach ($pn->novosCookies as $c) header('Set-Cookie: ' . $c, false);
    header('Content-Type: text/html; charset=utf-8');
    echo $html; exit;
}
function redirecionar(Painel $pn, string $para): never {
    http_response_code(303);
    foreach ($pn->novosCookies as $c) header('Set-Cookie: ' . $c, false);
    header('Location: ' . $para); exit;   // só a consulta (?p=…): fica na mesma pasta do painel
}

try { $pn = new Painel(); }
catch (Throwable) { http_response_code(503); header('Content-Type: text/plain; charset=utf-8'); echo 'Painel indisponível (configuração).'; exit; }

try {
    $q = new Consultas($pn); $t = new Telas($pn, $q);
    $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD', 'POST'], true)) { http_response_code(405); exit; }
    $acao = $post ? (string)($_POST['acao'] ?? '') : '';
    $p = (string)($_GET['p'] ?? 'visao');
    $pn->carregarSessao();

    // ------------------------------------------------------------ sem sessão: primeiro acesso ou entrar
    if (!$pn->admin) {
        $temAdmins = $pn->temAdmins();
        $arqPrimeiro = $pn->cfg->dados . '/PRIMEIRO-ACESSO.txt';
        $hashAntigo = null;
        if (!$temAdmins) { try { $hashAntigo = $pn->v1()->query("SELECT valor FROM config WHERE chave = 'painel_hash'")->fetchColumn() ?: null; } catch (Throwable) {} }
        $erro = null;
        if ($post && in_array($acao, ['entrar', 'primeiro_acesso'], true)) {
            if (!$pn->csrfEntradaOk()) $erro = 'A página ficou desatualizada. Tente de novo.';
            elseif ($acao === 'entrar' && $temAdmins) {
                try {
                    $a = $pn->entrar((string)($_POST['login'] ?? ''), (string)($_POST['senha'] ?? ''));
                    $pn->iniciarSessao($a);
                    $pn->fb()->auditar($a['login'], 'login', null);
                    redirecionar($pn, '?p=visao');
                } catch (ErroHttp) { $erro = 'Muitas tentativas erradas desta rede. Espere alguns minutos e tente de novo.'; }
                catch (ErroFeedback $e) { $erro = $e->codigo === 'senha_errada' ? $e->getMessage() : 'Não foi possível entrar.'; }
            } elseif ($acao === 'primeiro_acesso' && !$temAdmins) {
                try {
                    $s1 = (string)($_POST['senha'] ?? ''); $usarAntiga = ($_POST['usar_antiga'] ?? '') === '1' && $hashAntigo;
                    if ($usarAntiga) {
                        $pn->limites()->registrar('painel_login', ['origem' => $pn->ip()], true);
                        if (!password_verify($s1, $hashAntigo)) { $pn->limites()->registrar('painel_login', ['origem' => $pn->ip()]); throw new ErroFeedback('senha_errada', 'Essa não é a senha atual do painel.'); }
                        $id = $pn->criarAdmin((string)($_POST['login'] ?? ''), (string)($_POST['nome'] ?? ''), 'dono', null, $hashAntigo);
                    } else {
                        if (!is_file($arqPrimeiro)) throw new ErroFeedback('fechado', 'O primeiro acesso está fechado.');
                        if ($s1 !== (string)($_POST['senha2'] ?? '')) throw new ErroFeedback('senha_fraca', 'As duas senhas não são iguais.');
                        $id = $pn->criarAdmin((string)($_POST['login'] ?? ''), (string)($_POST['nome'] ?? ''), 'dono', $s1);
                    }
                    if (is_file($arqPrimeiro)) @unlink($arqPrimeiro);
                    $a = $pn->adminPorLogin((string)$_POST['login']);
                    $pn->iniciarSessao($a);
                    $pn->fb()->auditar($a['login'], 'primeiro_acesso', null, ['senha_anterior' => (bool)$usarAntiga]);
                    redirecionar($pn, '?p=visao');
                } catch (ErroHttp) { $erro = 'Muitas tentativas erradas desta rede. Espere alguns minutos.'; }
                catch (ErroFeedback $e) { $erro = $e->getMessage(); }
            }
            enviar($pn, $erro ? 400 : 200, $t->entrar($erro, !$temAdmins, is_file($arqPrimeiro), (bool)$hashAntigo));
        }
        if ($post) enviar($pn, 401, $t->entrar('Sua sessão terminou. Entre de novo.', !$temAdmins, is_file($arqPrimeiro), (bool)$hashAntigo));
        enviar($pn, 200, $t->entrar($pn->avisoSaida, !$temAdmins, is_file($arqPrimeiro), (bool)$hashAntigo, isset($_GET['saiu']) ? 'Você saiu do painel.' : null));
    }

    // ------------------------------------------------------------ com sessão
    if ($post) {
        [$para, $tela] = (new Acoes($pn))->executar($acao);
        if ($para !== null) redirecionar($pn, $para);
        $html = match ($tela['tela']) {
            'confirmar_resposta' => $t->confirmarResposta($tela),
            'reautenticar' => $t->reautenticar($tela['voltar'], $tela['motivo']),
            'item' => $t->item($tela['id'], $tela['contato'] ?? null),
        };
        enviar($pn, 200, $html);
    }
    $pn->exigir('ver');
    switch ($p) {
        case 'caixa': enviar($pn, 200, $t->caixa(array_map(fn($v) => is_string($v) ? $v : '', array_intersect_key($_GET, array_flip(Consultas::FILTROS)))));
        case 'item': enviar($pn, 200, $t->item((string)($_GET['id'] ?? '')));
        case 'excluir': $pn->exigir('excluir'); enviar($pn, 200, $t->excluir((string)($_GET['id'] ?? '')));
        case 'moderacao': enviar($pn, 200, $t->moderacao((string)($_GET['aba'] ?? 'fila')));
        case 'atendimento': enviar($pn, 200, $t->atendimento((string)($_GET['tipo'] ?? ''), (string)($_GET['estado'] ?? '')));
        case 'seguranca': enviar($pn, 200, $t->seguranca((string)($_GET['acao'] ?? ''), max(1, (int)($_GET['pagina'] ?? 1)), isset($_GET['senha'])));
        case 'backup': $pn->exigir('backup'); enviar($pn, 200, $t->backup());
        case 'baixar':
            $pn->exigir('backup');
            $arq = (new Manutencao($pn))->caminhoPacote((string)($_GET['arq'] ?? '')) ?? throw new ErroFeedback('nao_encontrado', 'Pacote não encontrado.');
            $pn->fb()->auditar($pn->admin['login'], 'pacote_baixado', null, ['arquivo' => basename($arq)]);
            foreach ($pn->novosCookies as $c) header('Set-Cookie: ' . $c, false);
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . basename($arq) . '"');
            header('Content-Length: ' . filesize($arq));
            readfile($arq); exit;
        case 'entrar': redirecionar($pn, '?p=visao');
        default: enviar($pn, 200, $t->visao());
    }
} catch (ErroFeedback $e) {
    if ($e->codigo === 'sem_permissao') enviar($pn, 403, (new Telas($pn, new Consultas($pn)))->negado($e->getMessage()));
    if ($e->codigo === 'csrf_invalido') enviar($pn, 403, (new Telas($pn, new Consultas($pn)))->negado($e->getMessage()));
    if ($e->codigo === 'nao_encontrado') enviar($pn, 404, (new Telas($pn, new Consultas($pn)))->negado($e->getMessage() ?: 'Não encontrado.'));
    error_log('painel: ' . $e->codigo);
    http_response_code(500); header('Content-Type: text/plain; charset=utf-8'); echo 'Falha no painel; nada foi alterado.';
} catch (Throwable $t) {
    error_log('painel: ' . get_class($t) . ' ' . $t->getMessage());
    http_response_code(500); header('Content-Type: text/plain; charset=utf-8'); echo 'Falha no painel; nada foi alterado.';
}
