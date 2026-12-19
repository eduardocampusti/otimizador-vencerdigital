<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * Idempotência por submissão (Arquitetura 5.5, F1.2): chave UUID v4 do cliente, escopo
 * rota + contexto autorizado + chave, 8 dias no servidor. A linha é gravada NA MESMA transação
 * que cria o feedback (por isso também vira evento e é reconstruída numa recuperação).
 * A resposta guardada vai cifrada e nunca contém segredo (credenciais são sorteadas pelo cliente).
 */
final class Idempotencia {
    public const DIAS = 8;
    public const UUID4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    public static function chaveHash(string $rota, string $contexto, string $chave): string {
        if (!preg_match(self::UUID4, $chave)) throw new ErroFeedback('chave_idempotencia_invalida', 'Idempotency-Key precisa ser UUID v4 minúsculo');
        if ($contexto === '') throw new ErroFeedback('contexto_ausente', 'Contexto obrigatório');
        return U::sha256('idem|' . $rota . '|' . $contexto . '|' . $chave);
    }

    public static function corpoHash(array $corpo): string { return U::sha256('corpo|' . U::canonico($corpo)); }

    /**
     * Procura dentro da transação. Devolve a resposta guardada (repetição), null (nova) ou lança
     * chave_reutilizada (mesma chave, corpo diferente). Vencida = apagada aqui (vira operação do evento).
     */
    public static function procurar(Tx $tx, Cifra $cifra, Relogio $relogio, string $chaveHash, string $corpoHash): ?array {
        $l = $tx->db->linha('SELECT * FROM idempotencia WHERE chave_hash = ?', [$chaveHash]);
        if ($l === null) return null;
        if ($l['expira_em'] <= U::agora($relogio)) { $tx->del('idempotencia', ['chave_hash' => $chaveHash]); return null; }
        if (!hash_equals($l['corpo_hash'], $corpoHash)) throw new ErroFeedback('chave_reutilizada', 'Mesma chave com corpo diferente');
        $r = json_decode($cifra->decifrar($l['resposta'], (int)$l['chave_versao'], 'idem|' . $chaveHash), true, 16, JSON_THROW_ON_ERROR);
        return ['status' => (int)$l['status'], 'dados' => $r, 'repetido' => true];
    }

    public static function gravar(Tx $tx, Cifra $cifra, Relogio $relogio, string $chaveHash, string $corpoHash, int $status, array $resposta): void {
        [$v, $blob] = $cifra->cifrar(U::canonico($resposta), 'idem|' . $chaveHash);
        $tx->ins('idempotencia', ['chave_hash' => $chaveHash, 'corpo_hash' => $corpoHash, 'status' => $status,
            'resposta' => $blob, 'chave_versao' => $v, 'criado_em' => U::agora($relogio), 'expira_em' => U::mais($relogio, 'P' . self::DIAS . 'D')]);
    }
}
