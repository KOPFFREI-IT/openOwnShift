<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Antwort einer Controller-Aktion für Tests: Status und JSON-Daten
 * (siehe TestCase::antwort()).
 */
final class ControllerAntwort
{
    public function __construct(public readonly array $daten, public readonly int $status)
    {
    }

    public static function aus(\ApiResponse $antwort): self
    {
        return new self((array)$antwort->body, $antwort->status);
    }

    /** Nutzdaten der Form { data }; eine Antwort ohne data lässt den Test scheitern */
    public function nutzdaten(): mixed
    {
        if (!array_key_exists('data', $this->daten)) {
            throw new \UnexpectedValueException('Antwort ohne data (Status ' . $this->status . '): '
                . json_encode($this->daten, JSON_UNESCAPED_UNICODE));
        }
        return $this->daten['data'];
    }

    /** Fehlertext der Form { error: { message } } */
    public function fehler(): ?string
    {
        return $this->daten['error']['message'] ?? null;
    }

    /** Fehlercode der Form { error: { code } } */
    public function code(): ?string
    {
        $fehler = $this->daten['error'] ?? null;
        return is_array($fehler) ? ($fehler['code'] ?? null) : null;
    }
}
