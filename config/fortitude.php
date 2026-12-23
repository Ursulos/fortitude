<?php

return [
    /*
     | Comptes de test (commande « fortitude:donnees-test »). Quand FORTITUDE_TEST_SANS_MFA=true, les comptes du domaine de test
     | ne sont pas soumis à la double authentification, UNIQUEMENT en environnement local (APP_ENV=local) : pratique pour essayer
     | tous les rôles sans configurer une application d'authentification par compte. Laisser à false (défaut) en toute autre situation.
     */
    'test_sans_mfa' => env('FORTITUDE_TEST_SANS_MFA', false),
    'domaine_test' => 'fortitude.test',
];
