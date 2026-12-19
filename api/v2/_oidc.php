<?php
declare(strict_types=1);
namespace Otz\Feedback;

use Firebase\JWT\{BeforeValidException, ExpiredException, JWK, JWT, SignatureInvalidException};
use GuzzleHttp\Client as Guzzle;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\GenericProvider;

/**
 * [F4] Login com Google (OpenID Connect), fluxo de código com PKCE S256 (Arquitetura 6.1 e 6.2).
 * Bibliotecas mantidas, pelo Composer (fora da pasta pública): league/oauth2-client (fluxo, PKCE, troca do
 * código), guzzlehttp/guzzle (HTTPS com verificação de certificado), firebase/php-jwt (assinatura RS256 e
 * chaves JWKS). Nenhuma criptografia feita à mão. Na homologação, as MESMAS bibliotecas falam com o provedor
 * simulado local (ferramentas/oidc-falso), que a produção recusa (Configuracao::recusarRecursosDeTeste).
 *
 * Validação do id_token: assinatura RS256 (lista fechada; chave pelo kid do JWKS do provedor, em cache pelo
 * Cache-Control; kid novo → busca de novo, no máximo a cada 5 min), iss, aud, azp, exp e iat (±60 s), nbf,
 * nonce de uso único, sub; na reautenticação, auth_time recente. Só (iss, sub) saem daqui: nome, foto e e-mail
 * do Google são descartados; os tokens do Google nunca são guardados nem enviados a ninguém (nem ao app).
 *
 * Config (dados/config.php 'oidc'): emissor, descoberta, client_id, client_secret, redirect_uri.
 */
final class Oidc {
    public const ESCOPO = 'openid profile';
    public const GOOGLE = 'https://accounts.google.com';

    public function __construct(private readonly array $c, private readonly string $cache, private readonly Relogio $relogio, private readonly ?Guzzle $http = null) {}

    /** Login configurado? (tudo preenchido; em produção, só o Google real por HTTPS). */
    public static function configurado(Configuracao $cfg): bool {
        $o = $cfg->c['oidc'] ?? null;
        if (!is_array($o)) return false;
        foreach (['emissor', 'descoberta', 'client_id', 'client_secret', 'redirect_uri'] as $k) if (!is_string($o[$k] ?? null) || $o[$k] === '') return false;
        if ($cfg->ambiente === 'producao' && ($o['emissor'] !== self::GOOGLE || !str_starts_with($o['descoberta'], self::GOOGLE . '/') || !str_starts_with($o['redirect_uri'], 'https://'))) return false;
        return true;
    }

    /** Disponível agora? Configurado, bibliotecas carregadas e sem falha recente do provedor (5 min). */
    public static function disponivel(Configuracao $cfg, Relogio $r): bool {
        if (!self::configurado($cfg) || !Dependencias::carregar($cfg)) return false;
        $e = @json_decode((string)@file_get_contents($cfg->dados . '/cache/oidc-estado.json'), true);
        return !(is_array($e) && ($e['falhou_em'] ?? 0) > $r->agora()->getTimestamp() - 300);
    }
    private function marcarEstado(bool $ok): void {
        if (!is_dir($this->cache)) @mkdir($this->cache, 0700, true);
        $arq = $this->cache . '/oidc-estado.json';
        if ($ok) { if (is_file($arq)) @unlink($arq); return; }
        @file_put_contents($arq, json_encode(['falhou_em' => $this->relogio->agora()->getTimestamp()]));
    }

    private function http(): Guzzle {
        return $this->http ?? new Guzzle(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false, 'http_errors' => false, 'verify' => true]);
    }

    /** GET JSON com cache em arquivo pelo Cache-Control (máx. 24 h). $forcar = ignora o cache. */
    private function jsonDe(string $url, string $nome, bool $forcar = false): array {
        $arq = $this->cache . '/' . $nome . '-' . substr(hash('sha256', $url), 0, 16) . '.json';
        $agora = $this->relogio->agora()->getTimestamp();
        $c = is_file($arq) ? json_decode((string)file_get_contents($arq), true) : null;
        if (!$forcar && is_array($c) && ($c['valido_ate'] ?? 0) > $agora) return $c + ['de_cache' => true];
        try { $r = $this->http()->request('GET', $url, ['headers' => ['Accept' => 'application/json']]); }
        catch (\Throwable) { $this->marcarEstado(false); throw new ErroFeedback('oidc_rede', 'Provedor de login inacessível'); }
        if ($r->getStatusCode() !== 200) { $this->marcarEstado(false); throw new ErroFeedback('oidc_descoberta', 'HTTP ' . $r->getStatusCode() . " em $nome"); }
        $j = json_decode((string)$r->getBody(), true);
        if (!is_array($j)) { $this->marcarEstado(false); throw new ErroFeedback('oidc_descoberta', 'Resposta não é JSON'); }
        $max = preg_match('/max-age=(\d+)/', $r->getHeaderLine('Cache-Control'), $m) ? min((int)$m[1], 86400) : 3600;
        $c = ['json' => $j, 'buscado_em' => $agora, 'valido_ate' => $agora + $max];
        if (!is_dir($this->cache)) mkdir($this->cache, 0700, true);
        $tmp = $arq . '.' . bin2hex(random_bytes(3));
        U::gravarDuravel($tmp, json_encode($c, JSON_UNESCAPED_SLASHES)); @rename($tmp, $arq);
        return $c;
    }

    /** Descoberta. Falha fechada: issuer diferente, sem S256 ou sem os endpoints = login desligado. */
    public function descoberta(): array {
        $d = $this->jsonDe($this->c['descoberta'], 'descoberta')['json'];
        if (($d['issuer'] ?? null) !== $this->c['emissor']) { $this->marcarEstado(false); throw new ErroFeedback('oidc_descoberta', 'issuer da descoberta difere do configurado'); }
        if (!in_array('S256', (array)($d['code_challenge_methods_supported'] ?? []), true)) { $this->marcarEstado(false); throw new ErroFeedback('oidc_sem_pkce', 'Provedor sem PKCE S256: login desligado'); }
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $k) if (!is_string($d[$k] ?? null) || $d[$k] === '') { $this->marcarEstado(false); throw new ErroFeedback('oidc_descoberta', "Falta $k"); }
        return $d;
    }

    private function provedor(array $d): ProvedorOidc {
        require_once __DIR__ . '/_provedor_oidc.php';   // só depois do autoload do Composer (a classe estende a da biblioteca)
        return new ProvedorOidc(['clientId' => $this->c['client_id'], 'clientSecret' => $this->c['client_secret'], 'redirectUri' => $this->c['redirect_uri'],
            'urlAuthorize' => $d['authorization_endpoint'], 'urlAccessToken' => $d['token_endpoint'], 'urlResourceOwnerDetails' => $d['userinfo_endpoint'] ?? $d['token_endpoint'],
            'scopes' => explode(' ', self::ESCOPO), 'scopeSeparator' => ' ', 'pkceMethod' => GenericProvider::PKCE_METHOD_S256], ['httpClient' => $this->http()]);
    }

    /**
     * Começo do login: URL do provedor e o que guardar na sessão (state só como hash; nonce e verificador PKCE).
     * $reautenticar = solicita autenticação recente ao provedor e exige auth_time recente na volta.
     */
    public function inicio(bool $reautenticar = false): array {
        $d = $this->descoberta();
        $state = U::b64url(random_bytes(32)); $nonce = U::b64url(random_bytes(32));
        $p = $this->provedor($d);
        $extra = ['state' => $state, 'nonce' => $nonce] + ($reautenticar ? ['prompt' => 'login', 'max_age' => 0] : []);
        if ($reautenticar && $this->c['emissor'] === self::GOOGLE) {
            // O Google documenta select_account e exige pedir auth_time nas claims do ID token.
            // A seleção de conta sozinha nunca autoriza uma exclusão. Validar o horário na volta.
            $extra['prompt'] = 'select_account';
            $extra['claims'] = '{"id_token":{"auth_time":{"essential":true}}}';
        }
        $url = $p->getAuthorizationUrl($extra);
        $verif = $p->getPkceCode();
        if (!is_string($verif) || strlen($verif) < 43) throw new ErroFeedback('oidc_pkce', 'PKCE não gerado');
        $this->marcarEstado(true);
        return ['url' => $url, 'guardar' => ['state_hash' => hash('sha256', $state), 'nonce' => $nonce, 'verificador' => $verif,
            'criado_em' => U::agora($this->relogio), 'reautenticar' => $reautenticar]];
    }

    /**
     * Retorno: state (hash_equals, 10 min, uso único — quem chama apaga da sessão), troca do código com o
     * verificador PKCE e validação do id_token. Devolve SÓ (emissor, sujeito); o resto é descartado aqui.
     */
    public function retorno(array $guardado, string $state, string $code): array {
        if (!hash_equals((string)($guardado['state_hash'] ?? ''), hash('sha256', $state))) throw new ErroFeedback('oidc_state', 'state não confere');
        if (U::data($this->relogio->agora()->sub(new \DateInterval('PT10M'))) > ($guardado['criado_em'] ?? '')) throw new ErroFeedback('oidc_state', 'state expirado');
        $d = $this->descoberta();
        $p = $this->provedor($d);
        $p->setPkceCode((string)$guardado['verificador']);
        try { $tok = $p->getAccessToken('authorization_code', ['code' => $code]); }
        catch (IdentityProviderException) { throw new ErroFeedback('oidc_token', 'Troca do código recusada pelo provedor'); }
        catch (\Throwable) { $this->marcarEstado(false); throw new ErroFeedback('oidc_token', 'Troca do código falhou'); }
        $idToken = $tok->getValues()['id_token'] ?? null;
        unset($tok);                                                   // access_token: nunca guardado
        if (!is_string($idToken)) throw new ErroFeedback('oidc_token', 'Resposta sem id_token');
        $cl = $this->validarIdToken($idToken, $d, (string)$guardado['nonce'], !empty($guardado['reautenticar']) ? (string)$guardado['criado_em'] : null);
        return ['emissor' => $cl['iss'] === 'accounts.google.com' ? self::GOOGLE : $cl['iss'], 'sujeito' => $cl['sub']];
    }

    /** id_token pela firebase/php-jwt (assinatura, exp, nbf, iat) + as regras do OpenID Connect. */
    public function validarIdToken(string $jwt, array $desc, string $nonce, ?string $reautDesde = null): array {
        $agora = $this->relogio->agora()->getTimestamp();
        $decodificar = function (bool $forcar) use ($jwt, $desc, $agora): object {
            $jwks = $this->jsonDe($desc['jwks_uri'], 'jwks', $forcar)['json'];
            try { $chaves = JWK::parseKeySet($jwks, 'RS256'); }
            catch (\Throwable) { throw new ErroFeedback('oidc_jwk', 'JWKS inválido'); }
            $velho = [JWT::$leeway, JWT::$timestamp];
            JWT::$leeway = 60; JWT::$timestamp = $agora;
            try { $cab = new \stdClass(); $cl = JWT::decode($jwt, $chaves, $cab); }   // a biblioteca só preenche um objeto já criado
            finally { [JWT::$leeway, JWT::$timestamp] = $velho; }
            if (($cab->alg ?? null) !== 'RS256') throw new ErroFeedback('oidc_alg', 'Algoritmo fora da lista (só RS256)');
            return $cl;
        };
        try {
            try { $cl = $decodificar(false); }
            catch (\UnexpectedValueException $e) {
                // kid desconhecido: o provedor pode ter girado as chaves — busca o JWKS de novo (no máximo a cada 5 min)
                if (!str_contains($e->getMessage(), 'kid')) throw $e;
                $c = @json_decode((string)@file_get_contents($this->cache . '/jwks-' . substr(hash('sha256', $desc['jwks_uri']), 0, 16) . '.json'), true);
                if (is_array($c) && ($c['buscado_em'] ?? 0) > $agora - 300) throw new ErroFeedback('oidc_kid', 'kid desconhecido');
                $cl = $decodificar(true);
            }
        }
        catch (ErroFeedback $e) { throw $e; }
        catch (SignatureInvalidException) { throw new ErroFeedback('oidc_assinatura', 'Assinatura do id_token inválida'); }
        catch (ExpiredException) { throw new ErroFeedback('oidc_exp', 'id_token vencido'); }
        catch (BeforeValidException) { throw new ErroFeedback('oidc_iat', 'id_token emitido no futuro'); }
        catch (\UnexpectedValueException $e) {
            $m = $e->getMessage();
            throw str_contains($m, 'kid') ? new ErroFeedback('oidc_kid', 'kid desconhecido')
                : (str_contains($m, 'lgorithm') || str_contains($m, 'alg') ? new ErroFeedback('oidc_alg', 'Algoritmo fora da lista (só RS256)') : new ErroFeedback('oidc_jwt', 'id_token malformado'));
        }
        catch (\Throwable) { throw new ErroFeedback('oidc_jwt', 'id_token malformado'); }
        $cl = (array)$cl;
        $iss = (string)($cl['iss'] ?? '');
        $aceitos = [$this->c['emissor']]; if ($this->c['emissor'] === self::GOOGLE) $aceitos[] = 'accounts.google.com';
        if (!in_array($iss, $aceitos, true)) throw new ErroFeedback('oidc_iss', 'Emissor inesperado');
        $aud = $cl['aud'] ?? null; $auds = is_array($aud) ? $aud : [$aud];
        if (!in_array($this->c['client_id'], $auds, true)) throw new ErroFeedback('oidc_aud', 'Audiência não é este cliente');
        if (isset($cl['azp']) && $cl['azp'] !== $this->c['client_id']) throw new ErroFeedback('oidc_azp', 'azp não é este cliente');
        if (count($auds) > 1 && !isset($cl['azp'])) throw new ErroFeedback('oidc_azp', 'Várias audiências sem azp');
        if (!is_int($cl['exp'] ?? null)) throw new ErroFeedback('oidc_exp', 'id_token sem exp');
        if (!is_int($cl['iat'] ?? null)) throw new ErroFeedback('oidc_iat', 'id_token sem iat');
        if (!is_string($cl['nonce'] ?? null) || !hash_equals($nonce, $cl['nonce'])) throw new ErroFeedback('oidc_nonce', 'nonce não confere');
        if (!is_string($cl['sub'] ?? null) || $cl['sub'] === '' || strlen($cl['sub']) > 255) throw new ErroFeedback('oidc_sub', 'sub ausente');
        if ($reautDesde !== null) {
            $desde = (new \DateTimeImmutable($reautDesde))->getTimestamp();
            if (!is_int($cl['auth_time'] ?? null) || $cl['auth_time'] < $desde - 60) throw new ErroFeedback('oidc_reautenticacao', 'O provedor não pediu a senha de novo');
        }
        return ['iss' => $iss, 'sub' => $cl['sub']];   // nome, foto, e-mail e o resto: descartados
    }
}

