<?php
// Confere se o servidor está no ar. Não mostra nenhum dado.
declare(strict_types=1);
require __DIR__ . '/_base.php';
try { banco()->query('SELECT 1'); $ok = true; } catch (Throwable) { $ok = false; }
responder($ok ? 200 : 500, ['ok' => $ok, 'api' => API_VERSAO]);
