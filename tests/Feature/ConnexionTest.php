<?php
declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class ConnexionTest extends TestCase
{
    public function test_la_page_de_connexion_est_accessible(): void
    {
        $this->get('/connexion')->assertOk()->assertSee('Accès sécurisé');
    }
}
