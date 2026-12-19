<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * Camada HTTP da API v2 (F2B): pedido, resposta, envelope, erros e validação estrita do corpo.
 * Nada aqui conhece o banco; as rotas ficam em _api.php.
 */
final class Pedido {
    public function __construct(
        public readonly string $metodo,
        public readonly string $caminho,          // sem o prefixo /api/v2, sempre começando com /
        public readonly array $consulta,
        public readonly array $cabecalhos,        // nomes em minúsculas
        public readonly string $corpo,
        public readonly string $ip,
        public readonly bool $corpoGrande = false,
    ) {}

    public static function doAmbiente(int $maxBytes = 16384): self {
        $cab = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) $cab[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
        }
        if (isset($_SERVER['CONTENT_TYPE'])) $cab['content-type'] = (string)$_SERVER['CONTENT_TYPE'];
        if (isset($_SERVER['CONTENT_LENGTH'])) $cab['content-length'] = (string)$_SERVER['CONTENT_LENGTH'];
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $caminho = (string)parse_url($uri, PHP_URL_PATH);
        $caminho = preg_replace('#^/api/v2#', '', $caminho) ?: '/';
        $corpo = (string)file_get_contents('php://input', false, null, 0, $maxBytes + 1);
        return new self(strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')), $caminho, $_GET, $cab,
            strlen($corpo) > $maxBytes ? '' : $corpo, (string)($_SERVER['REMOTE_ADDR'] ?? ''), strlen($corpo) > $maxBytes);
    }

    public function cab(string $nome): ?string { return $this->cabecalhos[strtolower($nome)] ?? null; }

    public function cookie(string $nome): ?string {
        $c = $this->cab('cookie'); if ($c === null) return null;
        foreach (explode(';', $c) as $par) {
            [$k, $v] = array_map('trim', explode('=', $par, 2) + [1 => '']);
            if ($k === $nome) return $v;
        }
        return null;
    }
}

final class Resposta {
    public array $cabecalhos = [];
    public array $cookies = [];
    public function __construct(public int $status = 200, public ?string $corpo = null) {}

    public static function json(int $status, array $envelope): self {
        $r = new self($status, json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $r->cabecalhos['Content-Type'] = 'application/json; charset=utf-8';
        return $r;
    }
    public static function ok(array|object $dados, int $status = 200): self { return self::json($status, ['ok' => true, 'dados' => $dados]); }
    public static function redirecionar(string $para): self { $r = new self(302, ''); $r->cabecalhos['Location'] = $para; $r->cabecalhos['Cache-Control'] = 'no-store'; return $r; }

    public function enviar(): void {
        http_response_code($this->status);
        foreach ($this->cabecalhos as $k => $v) header("$k: $v");
        foreach ($this->cookies as $c) header('Set-Cookie: ' . $c, false);
        if ($this->corpo !== null && $this->status !== 304) echo $this->corpo;
    }
}

/** Códigos de erro do contrato (seção 1.4) → HTTP e mensagem em português simples. */
final class Erros {
    public const MAPA = [
        'json_invalido' => [400, 'O corpo precisa ser um objeto JSON.'],
        'campo_desconhecido' => [400, 'Há um campo que este endereço não aceita.'],
        'campo_faltando' => [400, 'Falta um campo obrigatório.'],
        'nota_invalida' => [400, 'A nota precisa ser de 1 a 5.'],
        'texto_invalido' => [400, 'O texto pode ter até 1.000 caracteres.'],
        'tipo_invalido' => [400, 'Tipo de mensagem inválido.'],
        'contato_invalido' => [400, 'O contato precisa ter de 5 a 120 caracteres.'],
        'nome_invalido' => [400, 'O nome precisa ter de 2 a 40 caracteres, sem @, sem link e sem números longos.'],
        'credencial_invalida' => [400, 'Credencial inválida.'],
        'comprovante_invalido' => [400, 'Este código não está no formato certo. Confira se copiou inteiro.'],
        'credencial_repetida' => [400, 'Esta credencial já foi usada. Gere outra para um envio novo.'],
        'codigo_invalido' => [400, 'Código inválido.'],
        'valor_invalido' => [400, 'Valor inválido.'],
        'envio_rapido' => [400, 'Espere alguns segundos e envie de novo.'],
        'chave_idempotencia_invalida' => [400, 'Idempotency-Key ausente ou fora do formato (UUID v4).'],
        'nao_autenticado' => [401, 'Entre com sua conta para continuar.'],
        'reautenticar' => [401, 'Por segurança, entre de novo para fazer isso.'],
        'csrf_invalido' => [403, 'A página ficou desatualizada. Recarregue e tente de novo.'],
        'sem_permissao' => [403, 'Você não pode fazer isso.'],
        'gerenciado_pela_conta' => [403, 'Este feedback agora pertence a uma conta: edite ou apague pelo site, logado.'],
        'nao_encontrado' => [404, 'Não encontrado.'],
        'v2_desligada' => [404, 'Este serviço está desligado no momento.'],
        'metodo_nao_permitido' => [405, 'Método não permitido.'],
        'avaliacao_existente' => [409, 'Você já tem uma avaliação. Edite a sua.'],
        'estado_mudou' => [409, 'O estado mudou desde a última leitura. Atualize e tente de novo.'],
        'rascunho_em_uso' => [409, 'Este pedido já foi aberto em outro navegador.'],
        'rascunho_expirado' => [410, 'Este pedido expirou.'],
        'corpo_grande' => [413, 'O envio é grande demais.'],
        'tipo_de_conteudo' => [415, 'Envie como JSON (Content-Type: application/json).'],
        'chave_reutilizada' => [422, 'Esta chave de envio já foi usada com outro conteúdo. Nada foi gravado.'],
        'limite_origem' => [429, 'Muitos envios desta rede agora. Tente em alguns minutos.'],
        'limite_conta' => [429, 'Muitas tentativas agora. Tente de novo em alguns minutos.'],
        'limite_geral' => [429, 'O servidor está recebendo envios demais. Tente em alguns minutos.'],
        'erro_interno' => [500, 'Falha no servidor; nada foi gravado.'],
        'manutencao' => [503, 'Em manutenção. Tente de novo em alguns segundos.'],
        'ocupado' => [503, 'Servidor ocupado. Reenvie (a mesma chave de envio garante que não duplica).'],
    ];

    public static function resposta(string $codigo, ?string $campo = null, array $dados = [], ?string $mensagem = null): Resposta {
        [$st, $msg] = self::MAPA[$codigo] ?? self::MAPA['erro_interno'];
        if (!isset(self::MAPA[$codigo])) $codigo = 'erro_interno';
        $e = ['codigo' => $codigo, 'mensagem' => $mensagem ?? $msg];
        if ($campo !== null) $e['campo'] = $campo;
        $env = ['ok' => false, 'erro' => $e];
        if ($dados) $env['dados'] = $dados;
        $r = Resposta::json($st, $env);
        if ($st === 503) $r->cabecalhos['Retry-After'] = '5';
        return $r;
    }
}

/** Exceção da camada HTTP: já carrega o código do contrato, o campo e dados opcionais. */
final class ErroHttp extends \RuntimeException {
    public function __construct(public readonly string $codigo, public readonly ?string $campo = null, public readonly array $dados = [], public readonly array $cabecalhos = []) {
        parent::__construct($codigo);
    }
}

/**
 * Corpo estrito (Contrato 1.1 e 1.4): JSON objeto, nenhum campo desconhecido (o envio inteiro é recusado),
 * obrigatórios presentes, tipos conferidos. $regras: campo => [obrigatorio, tipos aceitos ('string','int','bool','null','array')].
 */
final class Corpo {
    public static function ler(Pedido $p, array $regras, int $maxBytes = 8192): array {
        if ($p->corpoGrande || strlen($p->corpo) > $maxBytes || (int)($p->cab('content-length') ?? 0) > $maxBytes) throw new ErroHttp('corpo_grande');
        $tipo = strtolower((string)$p->cab('content-type'));
        if (!str_starts_with($tipo, 'application/json')) throw new ErroHttp('tipo_de_conteudo');
        try { $d = json_decode($p->corpo, true, 6, JSON_THROW_ON_ERROR); } catch (\JsonException) { throw new ErroHttp('json_invalido'); }
        if (!is_array($d) || ($d !== [] && array_is_list($d)) || (trim($p->corpo) !== '' && trim($p->corpo)[0] !== '{')) throw new ErroHttp('json_invalido');
        foreach (array_keys($d) as $k) if (!isset($regras[$k])) throw new ErroHttp('campo_desconhecido', (string)$k);
        foreach ($regras as $k => [$obrig, $tipos]) {
            if (!array_key_exists($k, $d)) { if ($obrig) throw new ErroHttp('campo_faltando', $k); continue; }
            $v = $d[$k]; $t = match (true) { $v === null => 'null', is_string($v) => 'string', is_int($v) => 'int', is_bool($v) => 'bool', is_array($v) => 'array', default => 'outro' };
            if (!in_array($t, $tipos, true)) throw new ErroHttp(self::codigoDoCampo($k), $k);
        }
        return $d;
    }
    public static function codigoDoCampo(string $k): string {
        return match ($k) { 'nota' => 'nota_invalida', 'texto' => 'texto_invalido', 'tipo' => 'tipo_invalido', 'contato' => 'contato_invalido',
            'nome' => 'nome_invalido', 'credencial' => 'credencial_invalida', 'comprovante' => 'comprovante_invalido', 'codigo', 'numero' => 'codigo_invalido', default => 'valor_invalido' };
    }
}

/**
 * Log de acesso SEM dados pessoais: data, método, rota (o modelo, ex.: /avaliacoes/{id}), status, tempo e
 * o código de erro. Nunca: IP, consulta, corpo, cookies, cabeçalhos, credenciais ou identificadores.
 */
final class Log {
    public static function gravar(string $pasta, Relogio $r, string $metodo, string $rota, int $status, float $ms, ?string $codigo): void {
        if (!is_dir($pasta) && !@mkdir($pasta, 0700, true) && !is_dir($pasta)) return;
        $l = json_encode(['t' => U::agora($r), 'm' => $metodo, 'r' => $rota, 's' => $status, 'ms' => round($ms, 1), 'e' => $codigo], JSON_UNESCAPED_SLASHES) . "\n";
        @file_put_contents($pasta . '/api-' . $r->agora()->format('Y-m-d') . '.log', $l, FILE_APPEND | LOCK_EX);
    }
}
