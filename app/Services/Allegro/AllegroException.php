<?php

namespace App\Services\Allegro;

use RuntimeException;

/** Błąd zwrócony przez Allegro; kod wyjątku = status HTTP. */
class AllegroException extends RuntimeException
{
    public function __construct(string $message, int $code = 0, public readonly array $errors = [])
    {
        parent::__construct($message, $code);
    }

    /** Numer istniejącego produktu z katalogu, gdy Allegro rozpoznało w „nowym” produkcie już znany. */
    public function knownProductId(): ?string
    {
        foreach ($this->errors as $e) {
            if (! empty($e['metadata']['productId'])) {
                return (string) $e['metadata']['productId'];
            }
        }

        return null;
    }
}
