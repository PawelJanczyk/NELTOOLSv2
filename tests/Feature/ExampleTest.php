<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_root_redirects_guests_to_login(): void
    {
        // Panel jest chroniony — niezalogowany użytkownik trafia na /login.
        $this->get('/')->assertRedirect('/login');
    }
}
