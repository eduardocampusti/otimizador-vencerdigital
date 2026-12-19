<?php
// [F2B] Cópia ADAPTADA, só para homologação, de api/opiniao.php (o arquivo original não foi alterado).
// Mesmo contrato da 2.2.9 (Contrato 12.1): mesmo endereço, mesmos campos, tamanhos, formatos, status e corpos.
// O que muda por dentro: a opinião vai para feedback.sqlite como avaliação LEGADA (privada, sem dono, sem
// credencial, nunca publicada: o CHECK de legado do banco garante), e o limite passa a ser por origem (HMAC do IP
// com chave diária) com um teto global mais alto. Manutenção do banco do feedback responde 503 (a 2.2.9 trata
// como falha comum e a pessoa reenvia). A contagem anônima (uso.php, apagar.php) continua em otimizador.sqlite.
declare(strict_types=1);
require __DIR__ . '/_base.php';          // o _base.php ORIGINAL: mesma leitura e validação do envio
require __DIR__ . '/v2/_tudo.php';
use Otz\Feedback\{Configuracao, Banco, Cifra, Feedback, Legado, Limites, ErroHttp, ErroFeedback};

$d = ler_envio(['nota', 'versao', 'windows'], ['texto', 'contato'], 6144);

// Mesmas validações e a mesma limpeza de registrar_opiniao() do _base.php original, na mesma ordem.
$nota = $d['nota'];
$texto = $d['texto'] ?? '';
$contato = $d['contato'] ?? null;
if (!is_int($nota) || $nota < 1 || $nota > 5) responder(400, ['ok' => false, 'erro' => 'nota']);
if (!is_string($texto) || mb_strlen($texto) > LIMITE_TEXTO) responder(400, ['ok' => false, 'erro' => 'texto']);
if ($contato !== null && (!is_string($contato) || mb_strlen($contato) > LIMITE_CONTATO)) responder(400, ['ok' => false, 'erro' => 'contato']);
if (!versao_valida($d['versao']) || !windows_valido($d['windows'])) responder(400, ['ok' => false, 'erro' => 'valor']);
$texto = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $texto) ?? '');
$contato = $contato === null ? null : (trim($contato) === '' ? null : trim($contato));

try {
    $cfg = Configuracao::doAmbiente();
    if ($cfg->manutencao()) { header('Retry-After: 30'); responder(503, ['ok' => false, 'erro' => 'manutencao']); }
    $rel = $cfg->relogio();
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($cfg->ambiente !== 'producao' && !empty($cfg->c['ip_de_teste']) && isset($_SERVER['HTTP_X_TESTE_IP'])) $ip = (string)$_SERVER['HTTP_X_TESTE_IP'];
    (new Limites($cfg->dados, $rel, (array)($cfg->c['limites'] ?? [])))->registrar('v1_opiniao', ['origem' => $ip]);
    $cifra = new Cifra($cfg->dados . '/chaves');
    $db = Banco::abrir($cfg->feedbackSqlite(), $cfg->ambiente);
    $tok = (string)$db->valor("SELECT valor FROM config WHERE chave = 'conferencia_chave'");
    if (!$tok || !Cifra::conferirToken($cifra, $tok)) { http_response_code(500); exit; }
    Legado::registrarV1(new Feedback($db, $cifra, $rel), $nota, $texto, $contato, $d['versao'], $d['windows']);
} catch (ErroHttp $e) {
    if (str_starts_with($e->codigo, 'limite_')) responder(429, ['ok' => false, 'erro' => 'muitas']);
    http_response_code(500); exit;
} catch (ErroFeedback $e) {
    if ($e->codigo === 'ocupado') { header('Retry-After: 5'); responder(503, ['ok' => false, 'erro' => 'ocupado']); }
    http_response_code(500); exit;
} catch (PDOException $e) {
    if (str_contains($e->getMessage(), 'locked') || str_contains($e->getMessage(), 'busy')) { header('Retry-After: 5'); responder(503, ['ok' => false, 'erro' => 'ocupado']); }
    http_response_code(500); exit;
}
responder(200, ['ok' => true]);
