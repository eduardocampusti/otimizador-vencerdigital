<?php
// Painel do Otimizador VencerDigital: quantos PCs usam o app e as opiniões. Só para o responsável, com senha.
declare(strict_types=1);
require dirname(__DIR__) . '/api/_base.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");

session_name('otz_painel');
session_set_cookie_params(['lifetime' => 0, 'path' => '/painel/', 'secure' => !getenv('OTIMIZADOR_DADOS'), 'httponly' => true, 'samesite' => 'Strict']);
session_start();

$pdo = banco();
function cfg(PDO $pdo, string $chave): ?string
{
    $st = $pdo->prepare('SELECT valor FROM config WHERE chave = ?');
    $st->execute([$chave]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}
function cfg_set(PDO $pdo, string $chave, string $valor): void
{
    $pdo->prepare('INSERT INTO config (chave, valor) VALUES (?, ?) ON CONFLICT(chave) DO UPDATE SET valor = excluded.valor')->execute([$chave, $valor]);
}
function h(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function token(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function token_ok(): bool { return is_string($_POST['csrf'] ?? null) && hash_equals(token(), $_POST['csrf']); }

$hash = cfg($pdo, 'painel_hash');
$arquivoPrimeiro = pasta_dados() . '/PRIMEIRO-ACESSO.txt';
$aviso = '';
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

// ---------- primeiro acesso: só com o arquivo PRIMEIRO-ACESSO.txt no servidor ----------
if ($hash === null) {
    if ($post && token_ok() && is_file($arquivoPrimeiro)) {
        $s1 = (string)($_POST['senha'] ?? '');
        $s2 = (string)($_POST['senha2'] ?? '');
        if (mb_strlen($s1) < 10) $aviso = 'A senha precisa de pelo menos 10 caracteres.';
        elseif ($s1 !== $s2) $aviso = 'As duas senhas não são iguais.';
        else {
            cfg_set($pdo, 'painel_hash', password_hash($s1, PASSWORD_DEFAULT));
            @unlink($arquivoPrimeiro);
            session_regenerate_id(true);
            $_SESSION['entrou'] = true;
            header('Location: ./');
            exit;
        }
    }
    pagina('Criar a senha do painel', is_file($arquivoPrimeiro)
        ? '<p>Primeiro acesso. Crie a senha que vai proteger o painel. Guarde-a num lugar seguro: ela não aparece em nenhum outro lugar.</p>'
          . ($aviso ? '<p class="erro">' . h($aviso) . '</p>' : '')
          . '<form method="post"><input type="hidden" name="csrf" value="' . h(token()) . '">'
          . '<label>Senha<input type="password" name="senha" autocomplete="new-password" required minlength="10"></label>'
          . '<label>Repita a senha<input type="password" name="senha2" autocomplete="new-password" required minlength="10"></label>'
          . '<button>Criar senha e entrar</button></form>'
        : '<p>O painel ainda não tem senha e o primeiro acesso está fechado. Peça para liberar o primeiro acesso.</p>');
}

// ---------- entrar e sair ----------
if ($post && ($_POST['acao'] ?? '') === 'sair' && token_ok()) {
    $_SESSION = [];
    session_destroy();
    header('Location: ./');
    exit;
}
if (empty($_SESSION['entrou'])) {
    $bloqueio = (int)(cfg($pdo, 'bloqueado_ate') ?? '0');
    if ($post && token_ok()) {
        if (time() < $bloqueio) $aviso = 'Muitas tentativas. Tente de novo em alguns minutos.';
        elseif (password_verify((string)($_POST['senha'] ?? ''), $hash)) {
            cfg_set($pdo, 'falhas', '0');
            session_regenerate_id(true);
            $_SESSION['entrou'] = true;
            header('Location: ./');
            exit;
        } else {
            sleep(1);
            $falhas = (int)(cfg($pdo, 'falhas') ?? '0') + 1;
            cfg_set($pdo, 'falhas', (string)$falhas);
            if ($falhas >= 5) { cfg_set($pdo, 'bloqueado_ate', (string)(time() + 900)); cfg_set($pdo, 'falhas', '0'); }
            $aviso = 'Senha errada.';
        }
    }
    pagina('Entrar no painel', ($aviso ? '<p class="erro">' . h($aviso) . '</p>' : '')
        . '<form method="post"><input type="hidden" name="csrf" value="' . h(token()) . '">'
        . '<label>Senha<input type="password" name="senha" autocomplete="current-password" required autofocus></label>'
        . '<button>Entrar</button></form>');
}

// ---------- meus PCs ----------
if ($post && token_ok()) {
    $acao = $_POST['acao'] ?? '';
    if ($acao === 'marcar') {
        $codigo = strtolower(trim((string)($_POST['codigo'] ?? '')));
        $apelido = trim((string)($_POST['apelido'] ?? ''));
        if (!codigo_valido($codigo)) $aviso = 'Esse código não tem o formato certo. Copie o código da tela Sobre do app.';
        elseif ($apelido === '' || mb_strlen($apelido) > 40) $aviso = 'Dê um apelido de até 40 letras, como "PC gamer".';
        else {
            $pdo->prepare('INSERT INTO meus_pcs (codigo, apelido) VALUES (?, ?) ON CONFLICT(codigo) DO UPDATE SET apelido = excluded.apelido')->execute([$codigo, $apelido]);
            header('Location: ./');
            exit;
        }
    } elseif ($acao === 'desmarcar' && codigo_valido($_POST['codigo'] ?? null)) {
        $pdo->prepare('DELETE FROM meus_pcs WHERE codigo = ?')->execute([$_POST['codigo']]);
        header('Location: ./');
        exit;
    }
}

// ---------- números ----------
apagar_antigos($pdo);
$hoje = new DateTimeImmutable('today');
$desde = fn(int $dias) => $hoje->modify('-' . ($dias - 1) . ' days')->format('Y-m-d');
$fora = 'codigo NOT IN (SELECT codigo FROM meus_pcs)';
$conta = function (string $sql, array $p = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); return (int)$st->fetchColumn(); };

$ativos = [
    'Hoje' => $conta("SELECT COUNT(DISTINCT codigo) FROM uso_diario WHERE dia >= ? AND $fora", [$desde(1)]),
    'Últimos 7 dias' => $conta("SELECT COUNT(DISTINCT codigo) FROM uso_diario WHERE dia >= ? AND $fora", [$desde(7)]),
    'Últimos 30 dias' => $conta("SELECT COUNT(DISTINCT codigo) FROM uso_diario WHERE dia >= ? AND $fora", [$desde(30)]),
];

$primeiros = $pdo->query("SELECT codigo, MIN(dia) AS primeiro FROM uso_diario WHERE $fora GROUP BY codigo")->fetchAll();
$semanas = [];
for ($i = 7; $i >= 0; $i--) {
    $ini = $hoje->modify('monday this week')->modify("-$i weeks");
    $semanas[$ini->format('d/m')] = ['ini' => $ini->format('Y-m-d'), 'fim' => $ini->modify('+6 days')->format('Y-m-d'), 'n' => 0];
}
foreach ($primeiros as $p)
    foreach ($semanas as &$s) if ($p['primeiro'] >= $s['ini'] && $p['primeiro'] <= $s['fim']) $s['n']++;
unset($s);

$coorte = $conta("SELECT COUNT(*) FROM (SELECT codigo, MIN(dia) AS p FROM uso_diario WHERE $fora GROUP BY codigo) WHERE p BETWEEN ? AND ?",
    [$hoje->modify('-60 days')->format('Y-m-d'), $hoje->modify('-30 days')->format('Y-m-d')]);
$voltaram = $conta("SELECT COUNT(*) FROM (SELECT codigo, MIN(dia) AS p, MAX(dia) AS u FROM uso_diario WHERE $fora GROUP BY codigo) WHERE p BETWEEN ? AND ? AND u >= ?",
    [$hoje->modify('-60 days')->format('Y-m-d'), $hoje->modify('-30 days')->format('Y-m-d'), $desde(7)]);

$ultimo = "SELECT u.codigo, u.versao, u.windows FROM uso_diario u
           JOIN (SELECT codigo, MAX(dia) AS d FROM uso_diario WHERE dia >= ? AND $fora GROUP BY codigo) m
             ON m.codigo = u.codigo AND m.d = u.dia";
$st = $pdo->prepare("SELECT versao, COUNT(*) AS n FROM ($ultimo) GROUP BY versao ORDER BY n DESC");
$st->execute([$desde(30)]);
$versoes = $st->fetchAll();
$st = $pdo->prepare("SELECT windows, COUNT(*) AS n FROM ($ultimo) GROUP BY windows ORDER BY windows DESC");
$st->execute([$desde(30)]);
$windows = $st->fetchAll();

$media = $pdo->query('SELECT AVG(nota) AS m, COUNT(*) AS n FROM opinioes')->fetch();
$opinioes = $pdo->query('SELECT * FROM opinioes ORDER BY criado_em DESC LIMIT 100')->fetchAll();
$meus = $pdo->query('SELECT m.codigo, m.apelido, MAX(u.dia) AS visto FROM meus_pcs m LEFT JOIN uso_diario u ON u.codigo = m.codigo GROUP BY m.codigo ORDER BY m.apelido')->fetchAll();

$html = '<p class="sub">Números sem os seus PCs marcados abaixo. Atualizado em ' . h(date('d/m/Y H:i')) . '.</p>';
$html .= '<section class="cards">';
foreach ($ativos as $rotulo => $n) $html .= '<div class="card"><b>' . h($n) . '</b><span>PCs ativos · ' . h($rotulo) . '</span></div>';
$html .= '<div class="card"><b>' . ($coorte ? h(round(100 * $voltaram / $coorte)) . '%' : '—') . '</b><span>continuam usando 30 dias depois' . ($coorte ? ' (' . h($voltaram) . ' de ' . h($coorte) . ')' : ' · ainda sem dados') . '</span></div>';
$html .= '</section>';

$max = max(1, ...array_column($semanas, 'n'));
$html .= '<h2>PCs novos por semana</h2><div class="barras">';
foreach ($semanas as $rotulo => $s)
    $html .= '<div class="barra"><i style="height:' . h(round(100 * $s['n'] / $max)) . '%"></i><b>' . h($s['n']) . '</b><span>' . h($rotulo) . '</span></div>';
$html .= '</div>';

$tabela = function (array $linhas, string $col, string $titulo) {
    if (!$linhas) return '<div><h2>' . h($titulo) . '</h2><p class="sub">Ainda sem dados.</p></div>';
    $t = '<div><h2>' . h($titulo) . '</h2><table><tr><th>' . h($titulo) . '</th><th>PCs (30 dias)</th></tr>';
    foreach ($linhas as $l) $t .= '<tr><td>' . h($l[$col]) . '</td><td>' . h($l['n']) . '</td></tr>';
    return $t . '</table></div>';
};
$html .= '<div class="duas">' . $tabela($versoes, 'versao', 'Versão') . $tabela(array_map(fn($w) => ['windows' => 'Windows ' . $w['windows'], 'n' => $w['n']], $windows), 'windows', 'Windows') . '</div>';

$html .= '<h2>Opiniões</h2><p class="sub">' . ($media['n'] ? 'Nota média ' . h(number_format((float)$media['m'], 1, ',', '')) . ' de 5, em ' . h($media['n']) . ' opiniões.' : 'Nenhuma opinião ainda.') . '</p>';
foreach ($opinioes as $o) {
    $html .= '<article class="op"><div class="op-topo"><b>' . str_repeat('★', (int)$o['nota']) . '<span class="vazia">' . str_repeat('★', 5 - (int)$o['nota']) . '</span></b>'
        . '<span>' . h((new DateTimeImmutable($o['criado_em']))->format('d/m/Y H:i')) . ' · versão ' . h($o['versao']) . ' · Windows ' . h($o['windows']) . '</span></div>'
        . ($o['texto'] !== '' ? '<p>' . nl2br(h($o['texto'])) . '</p>' : '')
        . ($o['contato'] ? '<p class="contato">Quer resposta: ' . h($o['contato']) . '</p>' : '') . '</article>';
}

$html .= '<h2>Meus PCs (fora da contagem)</h2><p class="sub">Cole o código que aparece em Sobre, no app de cada PC seu.</p>';
if ($aviso) $html .= '<p class="erro">' . h($aviso) . '</p>';
if ($meus) {
    $html .= '<table><tr><th>Apelido</th><th>Código</th><th>Último uso</th><th></th></tr>';
    foreach ($meus as $m)
        $html .= '<tr><td>' . h($m['apelido']) . '</td><td><code>' . h($m['codigo']) . '</code></td><td>' . h($m['visto'] ? (new DateTimeImmutable($m['visto']))->format('d/m/Y') : '—') . '</td>'
            . '<td><form method="post"><input type="hidden" name="csrf" value="' . h(token()) . '"><input type="hidden" name="acao" value="desmarcar"><input type="hidden" name="codigo" value="' . h($m['codigo']) . '"><button class="fino">Tirar</button></form></td></tr>';
    $html .= '</table>';
}
$html .= '<form method="post" class="linha"><input type="hidden" name="csrf" value="' . h(token()) . '"><input type="hidden" name="acao" value="marcar">'
    . '<input name="apelido" placeholder="Apelido, como PC gamer" maxlength="40" required><input name="codigo" placeholder="Código do PC" required><button>Marcar como meu</button></form>';
$html .= '<form method="post" class="sair"><input type="hidden" name="csrf" value="' . h(token()) . '"><input type="hidden" name="acao" value="sair"><button class="fino">Sair do painel</button></form>';
pagina('Painel do Otimizador', $html);

function pagina(string $titulo, string $corpo): never
{
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . h($titulo) . '</title><style>'
        . ':root{--escuro:#0C1E44;--tinta:#0B1E44;--suave:#5A6A8F;--claro:#F4F7FC;--linha:#E6EDF8;--acento:#22D3EE;--azul:#123C8C}'
        . '*{box-sizing:border-box}body{margin:0;font:16px/1.5 system-ui,"Segoe UI",sans-serif;color:var(--tinta);background:var(--claro)}'
        . 'header{background:var(--escuro);color:#fff;padding:22px clamp(16px,5vw,48px)}header h1{margin:0;font:italic 900 26px/1.1 "Arial Black",sans-serif;text-transform:uppercase}'
        . 'main{max-width:1000px;margin:0 auto;padding:24px clamp(16px,5vw,48px) 60px}h2{font-size:19px;margin:34px 0 8px}.sub{color:var(--suave);margin:4px 0 12px}'
        . '.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px}.card{background:#fff;border-radius:16px;padding:18px;box-shadow:0 6px 20px rgba(11,30,68,.06)}'
        . '.card b{display:block;font-size:36px;line-height:1.1;color:var(--azul)}.card span{color:var(--suave);font-size:14px}'
        . '.barras{display:flex;gap:10px;align-items:flex-end;height:180px;background:#fff;border-radius:16px;padding:16px}.barra{flex:1;display:flex;flex-direction:column;justify-content:flex-end;align-items:center;height:100%;font-size:12px;color:var(--suave)}'
        . '.barra i{display:block;width:100%;min-height:2px;background:var(--azul);border-radius:6px 6px 0 0}.barra b{color:var(--tinta);margin-top:4px}'
        . '.duas{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:0 24px}table{width:100%;border-collapse:collapse;background:#fff;border-radius:12px;overflow:hidden}'
        . 'th,td{text-align:left;padding:10px 12px;border-bottom:1px solid var(--linha);font-size:14px;vertical-align:middle}th{background:#E9F1FC}code{font-size:12px;word-break:break-all}'
        . '.op{background:#fff;border-radius:14px;padding:14px 16px;margin-top:10px}.op-topo{display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;color:var(--suave);font-size:13px}'
        . '.op-topo b{color:#F5A524;font-size:16px;letter-spacing:2px}.vazia{color:#D5DCEA}.op p{margin:8px 0 0}.contato{font-weight:700;color:var(--azul)}'
        . 'form{margin:0}label{display:block;margin:12px 0;font-weight:600}input{display:block;width:100%;max-width:380px;margin-top:4px;padding:10px 12px;border:1px solid #C9D4E8;border-radius:10px;font:inherit}'
        . '.linha{display:flex;flex-wrap:wrap;gap:10px;margin-top:12px}.linha input{margin:0;max-width:300px}'
        . 'button{background:var(--acento);color:#052233;border:0;border-radius:999px;padding:10px 20px;font:700 15px system-ui;cursor:pointer;margin-top:6px}button.fino{background:none;color:var(--azul);padding:4px 0;margin:0}'
        . '.sair{margin-top:30px}.erro{background:#FDE8E8;color:#8A1C1C;border-radius:10px;padding:10px 12px}'
        . '</style></head><body><header><h1>' . h($titulo) . '</h1></header><main>' . $corpo . '</main></body></html>';
    exit;
}
