<?php
declare(strict_types=1);
namespace Otz\Feedback;

/**
 * Cifra com XChaCha20-Poly1305 (AEAD da libsodium). O "contexto" (AAD) prende o texto cifrado ao lugar
 * onde ele mora: um contato copiado para outro feedback, ou um evento trocado de número, não decifra.
 *
 * Chaves: arquivos `dados-v<N>.key` (32 bytes) e `referencia-v1.key` (32 bytes) numa pasta FORA do banco
 * e fora de qualquer backup. A versão mais alta de "dados" cifra; todas as versões presentes decifram.
 */
final class Cifra {
    /** @var array<int,string> */ private array $dados = [];
    private ?string $referencia = null;

    public function __construct(private readonly string $pasta) {
        if (!is_dir($pasta)) throw new ErroFeedback('chave_ausente', 'Pasta de chaves não existe');
        foreach (glob($pasta . '/dados-v*.key') ?: [] as $arq) {
            if (!preg_match('/dados-v(\d+)\.key$/', $arq, $m)) continue;
            $k = file_get_contents($arq);
            if ($k === false || strlen($k) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES)
                throw new ErroFeedback('chave_invalida', 'Chave de dados com tamanho errado: v' . $m[1]);
            $this->dados[(int)$m[1]] = $k;
        }
        if (!$this->dados) throw new ErroFeedback('chave_ausente', 'Nenhuma chave de dados');
        ksort($this->dados);
        $r = $pasta . '/referencia-v1.key';
        if (is_file($r)) {
            $k = file_get_contents($r);
            if ($k === false || strlen($k) !== 32) throw new ErroFeedback('chave_invalida', 'Chave de referência com tamanho errado');
            $this->referencia = $k;
        }
    }

    /** Gera chaves FICTÍCIAS para teste ou homologação. Nunca usar para produção sem cópia guardada fora do servidor. */
    public static function gerarChaves(string $pasta, int $versao = 1): void {
        if (!is_dir($pasta)) mkdir($pasta, 0700, true);
        $a = "$pasta/dados-v$versao.key";
        if (!is_file($a)) { file_put_contents($a, sodium_crypto_aead_xchacha20poly1305_ietf_keygen()); chmod($a, 0600); }
        $r = "$pasta/referencia-v1.key";
        if (!is_file($r)) { file_put_contents($r, random_bytes(32)); chmod($r, 0600); }
    }

    public function versaoAtual(): int { return array_key_last($this->dados); }

    /** @return array{0:int,1:string} [versão da chave, nonce||texto cifrado] */
    public function cifrar(string $texto, string $contexto): array {
        $v = $this->versaoAtual();
        $n = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return [$v, $n . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($texto, $contexto, $n, $this->dados[$v])];
    }

    public function decifrar(string $blob, int $versao, string $contexto): string {
        if (!isset($this->dados[$versao])) throw new ErroFeedback('chave_ausente', "Chave de dados v$versao ausente");
        $nl = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (strlen($blob) <= $nl) throw new ErroFeedback('decifrar', 'Texto cifrado curto demais');
        $t = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($blob, $nl), $contexto, substr($blob, 0, $nl), $this->dados[$versao]);
        if ($t === false) throw new ErroFeedback('decifrar', 'Não decifrou (chave errada, contexto errado ou dado alterado)');
        return $t;
    }

    /**
     * Token de conferência da chave (correção 7): gravado em config na migração 0001. Se as chaves dadas
     * não decifrarem o token, elas não são as deste banco (recuperação não validada; API não sobe).
     */
    public static function criarToken(Cifra $c): string {
        [$v, $blob] = $c->cifrar('otz-chave-ok', 'conferencia_chave');
        return $v . ':' . base64_encode($blob);
    }
    public static function conferirToken(Cifra $c, string $token): bool {
        [$v, $b] = explode(':', $token, 2) + [1 => ''];
        $blob = base64_decode($b, true);
        if ($blob === false) return false;
        try { return $c->decifrar($blob, (int)$v, 'conferencia_chave') === 'otz-chave-ok'; }
        catch (ErroFeedback) { return false; }   // chave errada ou ausente: simplesmente não confere
    }

    public function macReferencia(string $texto): string {
        if ($this->referencia === null) throw new ErroFeedback('chave_ausente', 'Chave de referência ausente');
        return hash_hmac('sha256', $texto, $this->referencia);
    }
}

/**
 * Comprovante de acompanhamento (Contrato 1.3, F1.2; padronizado na F2A):
 *   credencial  = 32 bytes aleatórios (random_bytes)
 *   texto       = base64url da credencial, sem "=" (43 caracteres, forma canônica)
 *   conferência = 4 primeiros caracteres do Base32 RFC 4648 (maiúsculo, sem "=") do SHA-256
 *                 calculado sobre OS 32 BYTES da credencial (não sobre o texto)
 *   comprovante = "OTZ1-" + texto + "-" + conferência
 *   hash no banco = SHA-256 hexadecimal minúsculo dos 32 bytes
 */
final class Comprovante {
    public const PADRAO = '/^OTZ1-([A-Za-z0-9_-]{43})-([A-Z2-7]{4})$/';

    public static function novaCredencial(): string { return random_bytes(32); }

    public static function conferencia(string $bytes): string { return substr(U::base32(hash('sha256', $bytes, true)), 0, 4); }

    public static function montar(string $bytes): string {
        if (strlen($bytes) !== 32) throw new ErroFeedback('credencial_invalida', 'Credencial precisa ter 32 bytes');
        return 'OTZ1-' . U::b64url($bytes) . '-' . self::conferencia($bytes);
    }

    /** @return string os 32 bytes; lança comprovante_invalido em qualquer problema */
    public static function ler(string $comprovante): string {
        if (!preg_match(self::PADRAO, $comprovante, $m)) throw new ErroFeedback('comprovante_invalido', 'Formato inválido');
        $b = U::deb64url($m[1]);
        if ($b === null || strlen($b) !== 32) throw new ErroFeedback('comprovante_invalido', 'Credencial não canônica');
        if (!hash_equals(self::conferencia($b), $m[2])) throw new ErroFeedback('comprovante_invalido', 'Conferência não bate');
        return $b;
    }

    public static function hash(string $bytes): string { return hash('sha256', $bytes); }
}
