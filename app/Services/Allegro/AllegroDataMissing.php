<?php

namespace App\Services\Allegro;

use RuntimeException;

/** Brakuje danych, które musi uzupełnić człowiek; ponowienie samo nic nie da. */
class AllegroDataMissing extends RuntimeException {}
