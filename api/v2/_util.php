<?php
declare(strict_types=1);
/**
 * Utilidades comuns da camada de dados do feedback (F2A).
 * Sem dependência externa. PHP 8.1+.
 */

namespace Otz\Feedback;

final class ErroFeedback extends \RuntimeException {
    public function __construct(public readonly string $codigo, string $mensagem = '', public readonly array $dados = []) {
        parent::__construct($mensagem !== '' ? $mensagem : $codigo);
    }
}

/** Relógio injetável: o código nunca chama time() direto, para os testes poderem avançar o tempo. */
interface Relogio { public function agora(): \DateTimeImmutable; }

final class RelogioSistema implements Relogio {
    public function agora(): \DateTimeImmutable { return new \DateTimeImmutable('now', new \DateTimeZone('UTC')); }
}

final class RelogioFixo implements Relogio {
    private \DateTimeImmutable $t;
    public function __construct(string $inicio = '2027-01-10T12:00:00Z') { $this->t = new \DateTimeImmutable($inicio); $this->t = $this->t->setTimezone(new \DateTimeZone('UTC')); }
    public function agora(): \DateTimeImmutable { return $this->t; }
    public function avancar(string $intervalo): void { $this->t = $this->t->add(new \DateInterval($intervalo)); }
    public function definir(string $quando): void { $this->t = (new \DateTimeImmutable($quando))->setTimezone(new \DateTimeZone('UTC')); }
}

final class U {
    /** Data em UTC, formato fixo e comparável como texto. */
    public static function data(\DateTimeImmutable $d): string { return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'); }
    public static function mais(Relogio $r, string $intervalo): string { return self::data($r->agora()->add(new \DateInterval($intervalo))); }
    public static function agora(Relogio $r): string { return self::data($r->agora()); }

    public static function b64url(string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }
    public static function deb64url(string $texto): ?string {
        if (!preg_match('/^[A-Za-z0-9_-]*$/', $texto)) return null;
        $b = base64_decode(strtr($texto, '-_', '+/') . str_repeat('=', (4 - strlen($texto) % 4) % 4), true);
        if ($b === false) return null;
        return self::b64url($b) === $texto ? $b : null;   // só a forma canônica
    }

    /** Base32 RFC 4648, alfabeto A–Z 2–7, sem preenchimento. */
    public static function base32(string $bytes): string {
        $alf = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = ''; $out = '';
        foreach (str_split($bytes) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        foreach (str_split($bits, 5) as $grupo) $out .= $alf[bindec(str_pad($grupo, 5, '0'))];
        return $out;
    }

    public static function id(string $prefixo, int $bytes = 9): string { return $prefixo . '_' . self::b64url(random_bytes($bytes)); }

    /**
     * Representação canônica para hash: objetos com chaves em ordem de bytes, listas na ordem,
     * sem espaços, UTF-8 sem escape, barras sem escape. Números de ponto flutuante são proibidos.
     */
    public static function canonico(mixed $v): string {
        if ($v === null) return 'null';
        if (is_bool($v)) return $v ? 'true' : 'false';
        if (is_int($v)) return (string)$v;
        if (is_float($v)) throw new ErroFeedback('canonico_float', 'Número não inteiro não é aceito na forma canônica');
        if (is_string($v)) {
            if (!mb_check_encoding($v, 'UTF-8')) throw new ErroFeedback('canonico_utf8', 'Texto não é UTF-8 válido');
            return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        if (is_array($v)) {
            if (array_is_list($v)) return '[' . implode(',', array_map([self::class, 'canonico'], $v)) . ']';
            $ks = array_map('strval', array_keys($v)); sort($ks, SORT_STRING);
            $p = [];
            foreach ($ks as $k) $p[] = self::canonico($k) . ':' . self::canonico($v[$k]);
            return '{' . implode(',', $p) . '}';
        }
        throw new ErroFeedback('canonico_tipo', 'Tipo não suportado: ' . get_debug_type($v));
    }

    public static function sha256(string $s): string { return hash('sha256', $s); }

    /** Escrita durável: arquivo temporário, fsync, rename. */
    public static function gravarDuravel(string $caminho, string $conteudo, ?callable $falha = null): void {
        $tmp = $caminho . '.tmp-' . bin2hex(random_bytes(4));
        $f = fopen($tmp, 'xb');
        if ($f === false) throw new ErroFeedback('gravar', "Não abriu $tmp");
        try {
            $meio = intdiv(strlen($conteudo), 2);
            fwrite($f, substr($conteudo, 0, $meio));
            if ($falha) $falha('meio_da_gravacao');
            fwrite($f, substr($conteudo, $meio));
            fflush($f); fsync($f); fclose($f); $f = null;
            if ($falha) $falha('antes_do_rename');
            if (!rename($tmp, $caminho)) throw new ErroFeedback('gravar', "Não renomeou $tmp");
        } catch (\Throwable $t) {
            // erro tratável: não deixa o .tmp para trás (numa queda real ele fica, e nunca é lido: o nome não termina em .jsonl)
            if ($f) fclose($f);
            @unlink($tmp);
            throw $t;
        }
    }
}
