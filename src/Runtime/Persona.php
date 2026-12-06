<?php

declare(strict_types=1);

namespace Nucleo\Runtime;

defined('ABSPATH') || exit;

/**
 * Punto di vista di un'anteprima: visitatore anonimo, utente con un ruolo (senza dati) o utente di prova reale.
 * Valore immutabile; il vocabolario è quello di visibility.when. Vedi docs/22-anteprima-come-visitatore.md.
 */
final class Persona
{
    public const ANONYMOUS = 'anonymous';
    public const ROLE = 'role';
    public const USER = 'user';

    /** Schema dell'input viewAs. */
    public const PATTERN = '^(anonymous|role:[a-z0-9_-]+|user:[1-9][0-9]*)$';

    private function __construct(
        public readonly string $as,
        public readonly string $role = '',
        public readonly int $userId = 0,
    ) {
    }

    public static function anonymous(): self
    {
        return new self(self::ANONYMOUS);
    }

    public static function role(string $slug): self
    {
        return new self(self::ROLE, $slug);
    }

    public static function user(int $id): self
    {
        return new self(self::USER, '', $id);
    }

    /** "anonymous", "role:<slug>", "user:<id>" (PATTERN); null se non valido. */
    public static function parse(string $value): ?self
    {
        if (preg_match('/' . self::PATTERN . '/D', $value) !== 1) {
            return null;
        }
        if ($value === self::ANONYMOUS) {
            return self::anonymous();
        }
        if (str_starts_with($value, 'role:')) {
            return self::role(substr($value, 5));
        }

        return self::user((int) substr($value, 5));
    }

    /** Inverso di parse. */
    public function toString(): string
    {
        return match ($this->as) {
            self::ROLE => 'role:' . $this->role,
            self::USER => 'user:' . $this->userId,
            default => self::ANONYMOUS,
        };
    }

    /** Forma compatta nel token firmato: "a", "r:<slug>", "u:<id>". */
    public function tokenPart(): string
    {
        return match ($this->as) {
            self::ROLE => 'r:' . $this->role,
            self::USER => 'u:' . $this->userId,
            default => 'a',
        };
    }

    /** Inverso di tokenPart; null se non valido. */
    public static function fromTokenPart(string $part): ?self
    {
        if ($part === 'a') {
            return self::anonymous();
        }
        if (preg_match('/^r:([a-z0-9_-]+)$/D', $part, $m) === 1) {
            return self::role($m[1]);
        }
        if (preg_match('/^u:([1-9][0-9]*)$/D', $part, $m) === 1) {
            return self::user((int) $m[1]);
        }

        return null;
    }

    /** @return array{as:string,role:string,loggedIn:bool,userId:int} */
    public function describe(): array
    {
        return match ($this->as) {
            self::ROLE => ['as' => self::ROLE, 'role' => $this->role, 'loggedIn' => true, 'userId' => 0],
            self::USER => ['as' => self::USER, 'role' => '', 'loggedIn' => true, 'userId' => $this->userId],
            default => ['as' => self::ANONYMOUS, 'role' => '', 'loggedIn' => false, 'userId' => 0],
        };
    }
}
