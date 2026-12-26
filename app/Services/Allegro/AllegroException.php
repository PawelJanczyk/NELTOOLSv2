<?php

namespace App\Services\Allegro;

use RuntimeException;

/** Błąd zwrócony przez Allegro; kod wyjątku = status HTTP. */
class AllegroException extends RuntimeException {}
