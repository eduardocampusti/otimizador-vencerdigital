<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * [F4] Dependências PHP (Composer), SEMPRE fora da pasta pública.
 * Ordem de procura do autoload:
 *   1. variável OTIMIZADOR_VENDOR (pasta vendor);
 *   2. config.php 'vendor';
 *   3. produção: <pasta acima de public_html>/dependencias/vendor (ao lado de dados/);
 *   4. só fora da produção: <raiz do pacote>/dependencias/vendor (o pacote de testes tem api/ e dependencias/ lado a lado).
 * Em produção, um vendor dentro da pasta pública é recusado. Sem as dependências, o login fica DESLIGADO (falha fechada).
 */
final class Dependencias {
    private static ?bool $carregadas = null;
    public static ?string $erro = null;

    public static function pasta(Configuracao $cfg): ?string {
        $publica = dirname(__DIR__, 2);                                     // public_html (ou a raiz do pacote)
        $cands = [];
        if ($v = getenv('OTIMIZADOR_VENDOR')) $cands[] = $v;
        if (!empty($cfg->c['vendor'])) $cands[] = (string)$cfg->c['vendor'];
        $cands[] = dirname(__DIR__, 3) . '/dependencias/vendor';
        if ($cfg->ambiente !== 'producao') $cands[] = $publica . '/dependencias/vendor';
        foreach ($cands as $c) {
            $r = realpath($c);
            if ($r === false || !is_file("$r/autoload.php")) continue;
            // F7. No Windows, realpath usa barras invertidas e caminhos sem distinção de caixa.
            $norm = static function(string $path): string {
                $p = PHP_OS_FAMILY === 'Windows' ? strtolower(str_replace('\\', '/', $path)) : $path;
                return rtrim($p, '/') . '/';
            };
            $publicRoot = realpath($publica);
            if ($cfg->ambiente === 'producao' && ($publicRoot === false || str_starts_with($norm($r), $norm($publicRoot)))) { self::$erro = 'vendor_na_pasta_publica'; continue; }
            return $r;
        }
        return null;
    }

    /** Carrega o autoload uma vez. false = login desligado. */
    public static function carregar(Configuracao $cfg): bool {
        if (self::$carregadas !== null) return self::$carregadas;
        $p = self::pasta($cfg);
        if ($p === null) { self::$erro ??= 'dependencias_ausentes'; return self::$carregadas = false; }
        require_once "$p/autoload.php";
        $ok = class_exists(\League\OAuth2\Client\Provider\GenericProvider::class) && class_exists(\Firebase\JWT\JWT::class) && class_exists(\GuzzleHttp\Client::class);
        if (!$ok) self::$erro = 'dependencias_incompletas';
        return self::$carregadas = $ok;
    }
}
