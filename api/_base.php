<?php
// Otimizador VencerDigital — servidor da contagem anônima de uso e das opiniões.
// Regras (ver a política em /privacidade.html):
// - Só aceita os campos combinados. Qualquer campo a mais recusa o envio inteiro.
// - Nunca grava IP, nome do PC, usuário ou qualquer outro dado.
// - Apaga o que tiver mais de 13 meses.
// - O banco é um arquivo SQLite fora da pasta pública do site.

declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) { http_response_code(404); exit; }

ini_set('display_errors', '0');
ini_set('log_errors', '0');
date_default_timezone_set('America/Sao_Paulo');

const API_VERSAO = 1;
const LIMITE_TEXTO = 1000;
const LIMITE_CONTATO = 120;
const OPINIOES_POR_HORA = 60;

function pasta_dados(): string
{
    $pasta = getenv('OTIMIZADOR_DADOS') ?: dirname(__DIR__, 2) . '/dados';
    if (!is_dir($pasta)) {
        @mkdir($pasta, 0700, true);
        @file_put_contents($pasta . '/.htaccess', "Require all denied\n");
    }
    return $pasta;
}

function banco(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . pasta_dados() . '/otimizador.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 3000;');
    $pdo->exec('CREATE TABLE IF NOT EXISTS uso_diario (
        codigo TEXT NOT NULL, dia TEXT NOT NULL, versao TEXT NOT NULL, windows TEXT NOT NULL,
        PRIMARY KEY (codigo, dia))');
    $pdo->exec('CREATE INDEX IF NOT EXISTS uso_dia ON uso_diario (dia)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS opinioes (
        id INTEGER PRIMARY KEY AUTOINCREMENT, criado_em TEXT NOT NULL, nota INTEGER NOT NULL,
        texto TEXT NOT NULL DEFAULT \'\', contato TEXT, versao TEXT NOT NULL, windows TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS meus_pcs (codigo TEXT PRIMARY KEY, apelido TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS config (chave TEXT PRIMARY KEY, valor TEXT NOT NULL)');
    return $pdo;
}

function apagar_antigos(PDO $pdo): void
{
    $limite = (new DateTimeImmutable('today'))->modify('-13 months');
    $pdo->prepare('DELETE FROM uso_diario WHERE dia < ?')->execute([$limite->format('Y-m-d')]);
    $pdo->prepare('DELETE FROM opinioes WHERE criado_em < ?')->execute([$limite->format('Y-m-d') . 'T00:00:00']);
}

function responder(int $status, array $corpo): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo json_encode($corpo, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Lê o corpo JSON de um POST e confere que só tem os campos permitidos. */
function ler_envio(array $obrigatorios, array $opcionais = [], int $maxBytes = 2048): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') responder(405, ['ok' => false, 'erro' => 'metodo']);
    $tipo = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    if (!str_starts_with($tipo, 'application/json')) responder(415, ['ok' => false, 'erro' => 'tipo']);
    $bruto = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($bruto === false || strlen($bruto) > $maxBytes) responder(413, ['ok' => false, 'erro' => 'tamanho']);
    return validar_campos($bruto, $obrigatorios, $opcionais);
}

function validar_campos(string $bruto, array $obrigatorios, array $opcionais): array
{
    try { $dados = json_decode($bruto, true, 4, JSON_THROW_ON_ERROR); }
    catch (JsonException) { responder(400, ['ok' => false, 'erro' => 'json']); }
    if (!is_array($dados) || array_is_list($dados)) responder(400, ['ok' => false, 'erro' => 'json']);
    $permitidos = array_merge($obrigatorios, $opcionais);
    foreach (array_keys($dados) as $campo)
        if (!in_array($campo, $permitidos, true)) responder(400, ['ok' => false, 'erro' => 'campo', 'campo' => (string)$campo]);
    foreach ($obrigatorios as $campo)
        if (!array_key_exists($campo, $dados)) responder(400, ['ok' => false, 'erro' => 'falta', 'campo' => $campo]);
    return $dados;
}

function codigo_valido(mixed $v): bool
{
    return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $v) === 1;
}

function versao_valida(mixed $v): bool
{
    return is_string($v) && preg_match('/^\d{1,2}\.\d{1,2}\.\d{1,3}$/', $v) === 1;
}

function windows_valido(mixed $v): bool
{
    return $v === '10' || $v === '11';
}

// ---------- as três ações (funções puras sobre o banco, testáveis) ----------

function registrar_uso(PDO $pdo, array $d): array
{
    if (!codigo_valido($d['codigo']) || !versao_valida($d['versao']) || !windows_valido($d['windows']))
        return [400, ['ok' => false, 'erro' => 'valor']];
    apagar_antigos($pdo);
    $st = $pdo->prepare('INSERT OR IGNORE INTO uso_diario (codigo, dia, versao, windows) VALUES (?, ?, ?, ?)');
    $st->execute([$d['codigo'], date('Y-m-d'), $d['versao'], $d['windows']]);
    return [200, ['ok' => true, 'novo' => $st->rowCount() === 1]];
}

function apagar_codigo(PDO $pdo, array $d): array
{
    if (!codigo_valido($d['codigo'])) return [400, ['ok' => false, 'erro' => 'valor']];
    $st = $pdo->prepare('DELETE FROM uso_diario WHERE codigo = ?');
    $st->execute([$d['codigo']]);
    return [200, ['ok' => true, 'apagados' => $st->rowCount()]];
}

function registrar_opiniao(PDO $pdo, array $d): array
{
    $nota = $d['nota'];
    $texto = $d['texto'] ?? '';
    $contato = $d['contato'] ?? null;
    if (!is_int($nota) || $nota < 1 || $nota > 5) return [400, ['ok' => false, 'erro' => 'nota']];
    if (!is_string($texto) || mb_strlen($texto) > LIMITE_TEXTO) return [400, ['ok' => false, 'erro' => 'texto']];
    if ($contato !== null && (!is_string($contato) || mb_strlen($contato) > LIMITE_CONTATO)) return [400, ['ok' => false, 'erro' => 'contato']];
    if (!versao_valida($d['versao']) || !windows_valido($d['windows'])) return [400, ['ok' => false, 'erro' => 'valor']];
    $texto = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $texto) ?? '');
    $contato = $contato === null ? null : (trim($contato) === '' ? null : trim($contato));

    $hora = (new DateTimeImmutable('-1 hour'))->format('Y-m-d\TH:i:s');
    $recentes = (int)$pdo->query('SELECT COUNT(*) FROM opinioes WHERE criado_em >= ' . $pdo->quote($hora))->fetchColumn();
    if ($recentes >= OPINIOES_POR_HORA) return [429, ['ok' => false, 'erro' => 'muitas']];

    apagar_antigos($pdo);
    $pdo->prepare('INSERT INTO opinioes (criado_em, nota, texto, contato, versao, windows) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([date('Y-m-d\TH:i:s'), $nota, $texto, $contato, $d['versao'], $d['windows']]);
    return [200, ['ok' => true]];
}
