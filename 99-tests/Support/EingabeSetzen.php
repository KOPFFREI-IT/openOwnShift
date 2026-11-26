<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Für Controller-Tests: setzt die Eingabe, die sonst aus dem Anfragekörper kommt.
 *
 *   $controller = new class($this->db) extends \UserController { use EingabeSetzen; };
 */
trait EingabeSetzen
{
    public function setInput(array $input): void
    {
        $this->input = $input;
    }
}
