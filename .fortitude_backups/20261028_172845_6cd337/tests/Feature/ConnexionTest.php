<?php
declare(strict_types=1);
it('affiche le formulaire de connexion',function(): void {
    $this->get('/connexion')->assertOk()->assertSee('Accès sécurisé');
});
it('refuse une connexion invalide',function(): void {
    $this->post('/connexion',['email'=>'absent@example.test','password'=>'invalid'])
        ->assertSessionHasErrors('email');
});
