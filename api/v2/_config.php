<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * Configuração da API (Arquitetura 13.3 e 14). Segredos e dados ficam FORA da pasta pública:
 *  - produção: OTIMIZADOR_AMBIENTE ausente = 'producao'; dados em dirname(public_html)/dados;
 *  - homologação/teste: OTIMIZADOR_AMBIENTE + OTIMIZADOR_DADOS (pasta temporária com o marcador; a trava do
 *    Banco::validarCaminho recusa qualquer outra).
 * dados/config.php (opcional) devolve um array com: origens, site_url, oidc, limites, e — só fora da
 * produção — ip_de_teste e relogio_arquivo (relógio controlável para os testes de expiração por HTTP).
 */
final class Configuracao {
    public function __construct(public readonly string $ambiente, public readonly string $dados, public readonly array $c) {}

    public static function doAmbiente(): self {
        $amb = getenv('OTIMIZADOR_AMBIENTE') ?: 'producao';
        if (!in_array($amb, Banco::AMBIENTES, true)) throw new ErroFeedback('ambiente_invalido', $amb);
        $dados = getenv('OTIMIZADOR_DADOS') ?: dirname(__DIR__, 3) . '/dados';
        $c = is_file("$dados/config.php") ? (require "$dados/config.php") : [];
        if (!is_array($c)) $c = [];
        if ($amb === 'producao') self::recusarRecursosDeTeste($c);
        return new self($amb, rtrim($dados, '/'), $c);
    }

    /**
     * [F3] Correção F: em produção, qualquer recurso de teste na configuração IMPEDE a API de subir (antes era
     * ignorado em silêncio): IP de teste, relógio controlável, cookie sem Secure, provedor OIDC que não seja o
     * Google real por HTTPS (o OIDC falso da homologação), cliente de homologação, painel de teste.
     */
    public static function recusarRecursosDeTeste(array $c): void {
        $erros = [];
        foreach (['ip_de_teste', 'relogio_arquivo', 'painel_teste'] as $k) if (array_key_exists($k, $c)) $erros[] = $k;
        if (array_key_exists('cookie_seguro', $c) && $c['cookie_seguro'] !== true) $erros[] = 'cookie_seguro';
        if (isset($c['oidc'])) {
            $o = (array)$c['oidc'];
            if (($o['emissor'] ?? '') !== 'https://accounts.google.com') $erros[] = 'oidc.emissor';
            if (!str_starts_with((string)($o['descoberta'] ?? ''), 'https://accounts.google.com/')) $erros[] = 'oidc.descoberta';
            if (str_contains((string)($o['client_id'] ?? ''), 'homolog')) $erros[] = 'oidc.client_id';
            if (!str_starts_with((string)($o['redirect_uri'] ?? ''), 'https://')) $erros[] = 'oidc.redirect_uri';
        }
        foreach ((array)($c['origens'] ?? []) as $o) if (!str_starts_with((string)$o, 'https://') || preg_match('#//(localhost|127\.|\[::1\])#', (string)$o)) $erros[] = 'origens';
        if (isset($c['site_url']) && !str_starts_with((string)$c['site_url'], 'https://')) $erros[] = 'site_url';
        if ($erros) throw new ErroFeedback('configuracao_de_teste', 'Configuração de teste em produção: ' . implode(', ', array_unique($erros)));
    }

    public function relogio(): Relogio {
        $arq = $this->c['relogio_arquivo'] ?? null;
        if ($this->ambiente !== 'producao' && is_string($arq) && is_file($arq)) return new RelogioFixo(trim((string)file_get_contents($arq)));
        return new RelogioSistema();
    }

    public function origens(): array { return (array)($this->c['origens'] ?? ['https://otimizador.vencerdigital.com.br']); }
    public function siteUrl(): string { return rtrim((string)($this->c['site_url'] ?? 'https://otimizador.vencerdigital.com.br'), '/'); }
    public function cookieSeguro(): bool { return (bool)($this->c['cookie_seguro'] ?? true); }
    public function feedbackSqlite(): string { return $this->dados . '/feedback.sqlite'; }
    public function flags(): array { $f = @json_decode((string)@file_get_contents($this->dados . '/flags.json'), true); return is_array($f) ? $f : []; }
    public function v2Ligada(): bool { return ($this->flags()['v2'] ?? true) !== false; }
    public function manutencao(): bool { return is_file($this->dados . '/MANUTENCAO'); }
}
